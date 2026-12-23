<?php
declare(strict_types=1);

require_once __DIR__ . '/../PunchEventIntegrityService.php';
require_once __DIR__ . '/../WorkplacePhysicalStationResolver.php';
require_once __DIR__ . '/JourneyV11OperationalContext.php';

/** Versioned, append-only source evidence. This class has no HTTP or scheduler entry point. */
final class RemoteSourceCompletenessService
{
    public const VERSION = 'REMOTE-SOURCE-P01/V1.0';
    private mysqli $db;
    /** @var array<string,string> */
    private array $integrityKeyRing;

    public function __construct(mysqli $db, array $integrityKeyRing = [])
    {
        $this->db = $db;
        $this->integrityKeyRing = $integrityKeyRing;
    }

    /**
     * Evaluate and append evidence for one already materialized scheduled shift.
     * Persistence is CLI-only and requires a dedicated default-off gate.
     */
    public function evaluateAndPersist(int $shiftId, ?string $asOfUtc = null): array
    {
        return $this->evaluateInternal($shiftId, $asOfUtc, true);
    }

    /** Compute the identical evidence envelope inside a read-only snapshot. */
    public function preview(int $shiftId, ?string $asOfUtc = null): array
    {
        return $this->evaluateInternal($shiftId, $asOfUtc, false);
    }

    /** Read the current source mode for deciding whether Level 2 must run. */
    public function effectiveSourceModeForShift(int $shiftId): ?string
    {
        $shift = $this->shift($shiftId);
        if (!$shift || ($shift['tipo_jornada'] ?? null) !== 'SCHEDULED') throw new RuntimeException('REMOTE_SOURCE_SCHEDULE_UNAVAILABLE');
        $policy = $this->effectivePolicy((int)$shift['id_personal'], (int)$shift['id_estacion'], (string)$shift['fecha_jornada_local']);
        if ($policy === null || ($policy['policy_state'] ?? 'ACTIVE') === 'REVOKED') return null;
        $mode = (string)($policy['source_mode'] ?? '');
        return in_array($mode, ['BIOMETRIC_ONLY','REMOTE_ONLY','MIXED'], true) ? $mode : null;
    }

    private function evaluateInternal(int $shiftId, ?string $asOfUtc, bool $persist): array
    {
        if ($persist && (PHP_SAPI !== 'cli' || getenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED') !== '1'
            || getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED') !== '1')) {
            throw new RuntimeException('REMOTE_SOURCE_EVIDENCE_PERSISTENCE_DISABLED');
        }
        if (!$persist && PHP_SAPI !== 'cli') throw new RuntimeException('REMOTE_SOURCE_PREVIEW_CLI_ONLY');
        if ($shiftId < 1) throw new InvalidArgumentException('REMOTE_SOURCE_SHIFT_REQUIRED');
        // Resolve only the worker key before opening the transaction. The
        // authoritative shift and all evidence are reread after the worker
        // lock, so the REPEATABLE READ snapshot cannot predate a capture that
        // was waiting to commit on that same worker row.
        $initialShift = $this->shift($shiftId);
        if (!$initialShift || ($initialShift['tipo_jornada'] ?? null) !== 'SCHEDULED') throw new RuntimeException('REMOTE_SOURCE_SCHEDULE_UNAVAILABLE');
        $worker = (int)$initialShift['id_personal'];
        if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
            || !($persist ? $this->db->begin_transaction() : $this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY'))) {
            throw new RuntimeException('REMOTE_SOURCE_SNAPSHOT_UNAVAILABLE');
        }
        try {
            if ($persist) {
                // Capture writers use this canonical row lock before the RR snapshot.
                $lock = $this->db->prepare('SELECT id FROM op_rh_personal WHERE id=? FOR UPDATE');
                if (!$lock) throw new RuntimeException('REMOTE_SOURCE_WORKER_LOCK_UNAVAILABLE');
                $lock->bind_param('i', $worker);
                if (!$lock->execute() || !$lock->get_result()->fetch_assoc()) throw new RuntimeException('REMOTE_SOURCE_WORKER_LOCK_UNAVAILABLE');
                $lock->close();
            }

            // This first consistent read creates the transaction snapshot only
            // after any in-flight remote writer released the worker lock.
            $shift = $this->shift($shiftId);
            if (!$shift || ($shift['tipo_jornada'] ?? null) !== 'SCHEDULED'
                || (int)$shift['id_personal'] !== $worker
                || (int)$shift['id_estacion'] !== (int)$initialShift['id_estacion']
                || (string)$shift['fecha_jornada_local'] !== (string)$initialShift['fecha_jornada_local']) {
                throw new RuntimeException('REMOTE_SOURCE_SCHEDULE_CHANGED_DURING_LOCK');
            }
            $workplace = (int)$shift['id_estacion'];
            $date = (string)$shift['fecha_jornada_local'];

            $dbNow = $this->databaseNow();
            $asOf = $asOfUtc === null ? $dbNow : self::normalizeUtc($asOfUtc);
            if ($asOf > $dbNow && strtolower((string)(getenv('APP_ENV') ?: '')) !== 'testing') {
                throw new InvalidArgumentException('REMOTE_SOURCE_FUTURE_AS_OF_NOT_ALLOWED');
            }
            $policy = $this->effectivePolicy($worker, $workplace, $date);
            $mode = ($policy['policy_state'] ?? 'ACTIVE') === 'REVOKED' ? null : ($policy['source_mode'] ?? null);
            $applicable = match ($mode) {
                'REMOTE_ONLY' => ['PORTAL_TELEGRAM_VERIFIED'],
                'BIOMETRIC_ONLY' => ['BIOMETRIC_DEVICE'],
                'MIXED' => ['BIOMETRIC_DEVICE', 'PORTAL_TELEGRAM_VERIFIED'],
                default => [],
            };
            sort($applicable, SORT_STRING);

            $plan = (new JourneyV11OperationalContext($this->db))->preparePairingEvaluation($worker, $workplace, $date);
            $windowFrom = self::normalizeUtc((string)($plan['window_from_utc'] ?? ''));
            $windowTo = self::normalizeUtc((string)($plan['window_to_utc'] ?? ''));
            if ($windowFrom >= $windowTo) throw new RuntimeException('REMOTE_SOURCE_WINDOW_UNAVAILABLE');
            // PunchEvent occurred_at is stored to whole seconds. Hold the frontier beyond that precision.
            $closed = (new DateTimeImmutable($asOf, new DateTimeZone('UTC')))
                >= (new DateTimeImmutable($windowTo, new DateTimeZone('UTC')))->modify('+2 seconds');

            $reasons = [];
            $physicalStation = WorkplacePhysicalStationResolver::resolve($this->db, $workplace);
            $rawRows = $physicalStation === null ? [] : $this->rawEvents($worker, $physicalStation, $windowFrom, $windowTo);
            $remoteFacts = [];
            $physicalFacts = [];
            $unexpectedSource = false;
            $integrityIncomplete = false;
            $integrityUnknown = false;
            foreach ($rawRows as $raw) {
                $method = (string)($raw['metodo_captura'] ?? '');
                $isRemote = $method === 'PORTAL_TELEGRAM_VERIFIED' && $raw['id_dispositivo'] === null;
                $isPhysical = $method !== 'PORTAL_TELEGRAM_VERIFIED' && $raw['id_dispositivo'] !== null;
                $integrity = PunchEventIntegrityService::verify($raw, $this->integrityKeyRing);
                if ($integrity === PunchEventIntegrityService::RESULT_INVALID
                    || $integrity === PunchEventIntegrityService::RESULT_LEGACY_UNSEALED) {
                    $integrityIncomplete = true;
                    $reasons[] = 'RAW_INTEGRITY_INVALID';
                } elseif ($integrity === PunchEventIntegrityService::RESULT_UNVERIFIABLE) {
                    $integrityUnknown = true;
                    $reasons[] = 'RAW_INTEGRITY_UNVERIFIABLE';
                }
                if ($isRemote) {
                    $fact = $this->remoteEventFact($raw, $worker, $workplace, $integrity);
                    $remoteFacts[] = $fact;
                    if (($fact['result'] ?? null) === 'INVALID') {
                        $integrityIncomplete = true;
                        $reasons = array_merge($reasons, $fact['reasons'] ?? []);
                    } elseif (($fact['result'] ?? null) === 'UNKNOWN') {
                        $integrityUnknown = true;
                        $reasons = array_merge($reasons, $fact['reasons'] ?? []);
                    }
                    if ($mode !== null && !in_array('PORTAL_TELEGRAM_VERIFIED', $applicable, true)) {
                        $unexpectedSource = true;
                        $reasons[] = 'UNEXPECTED_REMOTE_SOURCE_EVENT';
                    }
                } elseif ($isPhysical) {
                    $physicalFacts[] = [
                        'raw_id'=>(int)$raw['id'],
                        'event_uuid'=>(string)$raw['event_uuid'],
                        'device_id'=>(int)$raw['id_dispositivo'],
                        'method'=>$method,
                        'occurred_at_utc'=>(string)$raw['ocurrido_at_utc'],
                        'integrity'=>$integrity,
                    ];
                    if ($mode !== null && !in_array('BIOMETRIC_DEVICE', $applicable, true)) {
                        $unexpectedSource = true;
                        $reasons[] = 'UNEXPECTED_PHYSICAL_SOURCE_EVENT';
                    }
                } else {
                    $integrityIncomplete = true;
                    $reasons[] = 'RAW_SOURCE_SHAPE_INVALID';
                }
            }

            $expired = $this->resolvedExpiredOperations($worker, $workplace, $windowFrom, $windowTo, $asOf);
            $pending = $this->pendingOperations($worker, $workplace, $windowTo, $asOf);
            if ($pending) $reasons[] = 'REMOTE_OPERATION_PENDING';
            $orphaned = $this->orphanedConfirmations($worker, $workplace, $windowFrom, $windowTo);
            if ($orphaned) {
                $integrityIncomplete = true;
                $reasons[] = 'CONFIRMATION_ORPHANED';
            }
            $rawWithoutOperation = $this->remoteRawWithoutOperation($worker, $physicalStation, $windowFrom, $windowTo);
            if ($rawWithoutOperation) {
                $integrityIncomplete = true;
                $reasons[] = 'REMOTE_RAW_WITHOUT_OPERATION';
            }

            $level2 = null;
            if (in_array('BIOMETRIC_DEVICE', $applicable, true)) {
                $level2 = $this->level2Evidence($physicalStation, $windowFrom, $windowTo);
                if (($level2['status'] ?? null) === 'INCOMPLETE') {
                    $integrityIncomplete = true;
                    $reasons[] = 'PHYSICAL_SOURCE_INCOMPLETE';
                } elseif (($level2['status'] ?? null) !== 'VERIFIED') {
                    $integrityUnknown = true;
                    $reasons[] = 'PHYSICAL_SOURCE_UNKNOWN';
                }
            }
            if ($mode === null) $reasons[] = 'EXPECTED_SOURCE_UNDETERMINED';
            if (!$closed) $reasons[] = 'WINDOW_OPEN';
            if ($pending) $reasons[] = 'OPERATION_PENDING_AT_EVALUATION';
            if ($physicalStation === null) {
                $integrityUnknown = true;
                $reasons[] = 'WORKPLACE_PHYSICAL_MAPPING_UNAVAILABLE';
            }

            $timeAttribution = 'UNKNOWN';
            if ($integrityIncomplete || $unexpectedSource) {
                $state = 'INCOMPLETE';
                $timeAttribution = 'INCOMPLETE';
            } elseif (!$closed || $pending || $mode === null || $integrityUnknown) {
                $state = 'UNKNOWN';
                $timeAttribution = 'UNKNOWN';
            } elseif (in_array('BIOMETRIC_DEVICE', $applicable, true)
                && (($level2['status'] ?? null) !== 'VERIFIED' || ($level2['time_window_attribution'] ?? null) !== 'VERIFIED')) {
                $state = 'UNKNOWN';
                $timeAttribution = 'UNKNOWN';
                $reasons[] = 'TIME_WINDOW_ATTRIBUTION_UNKNOWN';
            } else {
                $state = 'VERIFIED';
                $timeAttribution = 'VERIFIED';
            }

            $reasons = array_values(array_unique($reasons));
            sort($reasons, SORT_STRING);
            $evidence = [
                'contract_version'=>self::VERSION,
                'source_policy_ref'=>$policy['policy_ref'] ?? null,
                'source_policy_version'=>isset($policy['policy_version']) ? (int)$policy['policy_version'] : null,
                'source_mode'=>$mode,
                'applicable_sources'=>$applicable,
                'worker_id'=>$worker,
                'workplace_id'=>$workplace,
                'scheduled_shift_id'=>$shiftId,
                'work_date'=>$date,
                'window_from_utc'=>$windowFrom,
                'window_to_utc'=>$windowTo,
                'window_closed'=>$closed,
                'remote_events'=>$remoteFacts,
                'physical_events'=>$physicalFacts,
                'pending_operations'=>$pending,
                'resolved_expired_operations'=>$expired,
                'orphaned_confirmations'=>$orphaned,
                'remote_raw_without_operation'=>$rawWithoutOperation,
                'level2'=>$level2,
                'source_completeness_status'=>$state,
                'time_window_attribution'=>$timeAttribution,
                'reason_codes'=>$reasons,
            ];
            $canonical = self::canonicalJson($evidence);
            $fingerprint = hash('sha256', $canonical);
            $reference = hash('sha256', self::VERSION . "\0" . $fingerprint);
            $existing = $this->byFingerprint($fingerprint);
            if ($existing !== null) {
                $result = $this->hydrate($existing) + ['would_persist'=>false, 'idempotent_replay'=>true];
                if ($persist) { if (!$this->db->commit()) throw new RuntimeException('REMOTE_SOURCE_COMMIT_FAILED'); }
                else $this->db->rollback();
                return $result;
            }
            if (!$persist) {
                $this->db->rollback();
                return [
                    'source_completeness_ref'=>$reference, 'input_fingerprint'=>$fingerprint,
                    'source_completeness_status'=>$state, 'time_window_attribution'=>$timeAttribution,
                    'policy'=>$policy, 'evidence'=>$evidence, 'evidence_json'=>$canonical,
                    'would_persist'=>true, 'idempotent_replay'=>false,
                ];
            }
            $applicableJson = json_encode($applicable, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $reasonsJson = json_encode($reasons, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $stmt = $this->db->prepare('INSERT INTO op_rh_v2_source_completeness_evaluations (source_completeness_ref,input_fingerprint,source_policy_id,id_jornada_programada,id_personal,workplace_id,fecha_jornada_local,window_from_utc,window_to_utc,source_completeness_status,time_window_attribution,applicable_sources_json,reason_codes_json,source_evidence_json,manifest_digest,evaluated_at_utc) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_PERSISTENCE_FAILED');
            $policyId = $policy === null ? null : (int)$policy['id'];
            $status = $state;
            $stmt->bind_param('ssiiiissssssssss', $reference, $fingerprint, $policyId, $shiftId, $worker, $workplace, $date, $windowFrom, $windowTo, $status, $timeAttribution, $applicableJson, $reasonsJson, $canonical, $fingerprint, $asOf);
            if (!$stmt->execute()) throw new RuntimeException('REMOTE_SOURCE_PERSISTENCE_FAILED');
            $stmt->close();
            $row = $this->byReference($reference);
            if (!$row || !$this->db->commit()) throw new RuntimeException('REMOTE_SOURCE_COMMIT_FAILED');
            return $this->hydrate($row);
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
    }

    /** Load and recheck any immutable source-evidence record for J1/J2. */
    public static function loadEvidence(mysqli $db, string $reference, int $worker, int $workplace, string $date): ?array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $reference)) return null;
        $stmt = $db->prepare('SELECT e.*,p.policy_ref,p.source_mode FROM op_rh_v2_source_completeness_evaluations e LEFT JOIN op_rh_v2_attendance_source_policy_versions p ON p.id=e.source_policy_id WHERE e.source_completeness_ref=? LIMIT 1');
        if (!$stmt) return null;
        $stmt->bind_param('s', $reference);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!$row || (int)$row['id_personal'] !== $worker || (int)$row['workplace_id'] !== $workplace
            || (string)$row['fecha_jornada_local'] !== $date
            || !is_string($row['source_evidence_json'] ?? null)
            || !hash_equals((string)$row['manifest_digest'], hash('sha256', (string)$row['source_evidence_json']))) return null;
        $evidenceDigest = hash('sha256', (string)$row['source_evidence_json']);
        if (!hash_equals((string)$row['input_fingerprint'], $evidenceDigest)
            || !hash_equals($reference, hash('sha256', self::VERSION . "\0" . $evidenceDigest))) return null;
        $evidence = json_decode((string)$row['source_evidence_json'], true);
        if (!is_array($evidence)
            || ($evidence['contract_version'] ?? null) !== self::VERSION
            || !is_array($evidence['applicable_sources'] ?? null)
            || ($evidence['source_completeness_status'] ?? null) !== $row['source_completeness_status']
            || ($evidence['time_window_attribution'] ?? null) !== $row['time_window_attribution']) return null;
        return $row + ['evidence'=>$evidence];
    }

    /** Positive-evidence predicate for callers that require source closure. */
    public static function verifiedEvidence(mysqli $db, string $reference, int $worker, int $workplace, string $date): ?array
    {
        $row = self::loadEvidence($db, $reference, $worker, $workplace, $date);
        if (!$row || ($row['source_completeness_status'] ?? null) !== 'VERIFIED'
            || ($row['time_window_attribution'] ?? null) !== 'VERIFIED'
            || !in_array($row['evidence']['source_mode'] ?? null, ['REMOTE_ONLY','BIOMETRIC_ONLY','MIXED'], true)) return null;
        return $row;
    }

    private function shift(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id,id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc,payload_segmentos_json FROM op_rh_v2_jornadas_programadas WHERE id=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_SCHEDULE_READ_FAILED');
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) throw new RuntimeException('REMOTE_SOURCE_SCHEDULE_READ_FAILED');
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    }

    private function effectivePolicy(int $worker, int $workplace, string $date): ?array
    {
        $stateResult = $this->db->query("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_attendance_source_policy_versions' AND COLUMN_NAME='policy_state'");
        if (!$stateResult instanceof mysqli_result) throw new RuntimeException('REMOTE_SOURCE_POLICY_READ_FAILED');
        $stateColumn = (int)($stateResult->fetch_assoc()['n'] ?? 0) === 1 ? ',policy_state' : '';
        $stmt = $this->db->prepare('SELECT id,policy_ref,policy_version,source_mode' . $stateColumn . ' FROM op_rh_v2_attendance_source_policy_versions WHERE id_personal=? AND workplace_id=? AND effective_from_local_date<=? ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1');
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_POLICY_READ_FAILED');
        $stmt->bind_param('iis', $worker, $workplace, $date);
        if (!$stmt->execute()) throw new RuntimeException('REMOTE_SOURCE_POLICY_READ_FAILED');
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    }

    private function databaseNow(): string
    {
        $row = $this->db->query('SELECT UTC_TIMESTAMP(6) AS now_utc');
        if (!$row instanceof mysqli_result) throw new RuntimeException('REMOTE_SOURCE_CLOCK_UNAVAILABLE');
        return self::normalizeUtc((string)$row->fetch_assoc()['now_utc']);
    }

    private function rawEvents(int $worker, int $physicalStation, string $from, string $to): array
    {
        // The integrity verifier canonicalizes the complete frozen V1 envelope;
        // omitting nullable source/device fields would turn valid seals into
        // false INVALID results because the verifier correctly rejects missing keys.
        $stmt = $this->db->prepare('SELECT id,event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,processing_status,validation_flags,metadata_json,integrity_version,integrity_key_id,integrity_seal FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=? AND id_estacion_resuelta=? AND ocurrido_at_utc>=? AND ocurrido_at_utc<=? ORDER BY ocurrido_at_utc,id');
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_RAW_READ_FAILED');
        $stmt->bind_param('iiss', $worker, $physicalStation, $from, $to);
        if (!$stmt->execute()) throw new RuntimeException('REMOTE_SOURCE_RAW_READ_FAILED');
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as &$row) {
            $row['id_dispositivo'] = $row['id_dispositivo'] === null ? null : (int)$row['id_dispositivo'];
            $row['id'] = (int)$row['id'];
            $row['id_personal_resuelto'] = (int)$row['id_personal_resuelto'];
            $row['id_estacion_resuelta'] = (int)$row['id_estacion_resuelta'];
        }
        unset($row);
        return $rows;
    }

    private function remoteEventFact(array $raw, int $worker, int $workplace, string $integrity): array
    {
        $facts = ['raw_id'=>(int)$raw['id'],'event_uuid'=>(string)$raw['event_uuid'],'occurred_at_utc'=>(string)$raw['ocurrido_at_utc'],'integrity'=>$integrity,'result'=>'VALID','reasons'=>[]];
        $stmt = $this->db->prepare('SELECT id,operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,confirmed_at_utc,id_raw_punch,receipt_json FROM op_rh_v2_portal_capture_operations WHERE id_raw_punch=? LIMIT 2');
        if (!$stmt) return $this->invalidRemoteFact($facts, 'CAPTURE_OPERATION_LEDGER_UNAVAILABLE');
        $rawId = (int)$raw['id']; $stmt->bind_param('i', $rawId);
        if (!$stmt->execute()) { $stmt->close(); return $this->invalidRemoteFact($facts, 'CAPTURE_OPERATION_READ_FAILED'); }
        $operations = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        if (count($operations) !== 1) return $this->invalidRemoteFact($facts, 'REMOTE_RAW_OPERATION_LINK_INVALID');
        $operation = $operations[0];
        if ((string)$operation['estado'] !== 'CONFIRMED' || (int)$operation['id_personal'] !== $worker
            || (int)$operation['workplace_id'] !== $workplace || (int)$operation['id_raw_punch'] !== $rawId
            || !is_string($operation['confirmed_at_utc'])) return $this->invalidRemoteFact($facts, 'REMOTE_OPERATION_SNAPSHOT_MISMATCH');
        $metadata = json_decode((string)($raw['metadata_json'] ?? ''), true);
        $receipt = json_decode((string)($operation['receipt_json'] ?? ''), true);
        if (!is_array($metadata) || ($metadata['origin'] ?? null) !== 'PORTAL_TELEGRAM_VERIFIED'
            || ($metadata['operation_uuid'] ?? null) !== $operation['operation_uuid']
            || !is_array($receipt) || ($receipt['event_uuid'] ?? null) !== $raw['event_uuid']
            || ($receipt['occurred_at_utc'] ?? null) !== $raw['ocurrido_at_utc']) {
            return $this->invalidRemoteFact($facts, 'REMOTE_RAW_RECEIPT_MISMATCH');
        }
        if ($integrity === PunchEventIntegrityService::RESULT_INVALID || $integrity === PunchEventIntegrityService::RESULT_LEGACY_UNSEALED) {
            return $this->invalidRemoteFact($facts, 'RAW_INTEGRITY_INVALID');
        }
        if ($integrity === PunchEventIntegrityService::RESULT_UNVERIFIABLE) {
            $facts['result'] = 'UNKNOWN'; $facts['reasons'][] = 'RAW_INTEGRITY_UNVERIFIABLE'; return $facts;
        }
        $identity = $this->identityValidAt((int)$operation['identity_id'], (int)$operation['id_usuario'], $worker, (string)$raw['ocurrido_at_utc']);
        if ($identity === 'UNKNOWN') { $facts['result'] = 'UNKNOWN'; $facts['reasons'][] = 'REMOTE_IDENTITY_HISTORY_UNKNOWN'; return $facts; }
        if ($identity !== 'VERIFIED') return $this->invalidRemoteFact($facts, 'REMOTE_IDENTITY_INVALID_AT_CAPTURE');
        $authorization = $this->authorizationValidAt((int)$operation['identity_id'], $workplace, (string)$raw['ocurrido_at_utc']);
        if ($authorization === 'UNKNOWN') { $facts['result'] = 'UNKNOWN'; $facts['reasons'][] = 'REMOTE_AUTHORIZATION_HISTORY_UNKNOWN'; return $facts; }
        if ($authorization !== 'VERIFIED') return $this->invalidRemoteFact($facts, 'REMOTE_AUTHORIZATION_INVALID_AT_CAPTURE');

        $confirm = $this->confirmedRequestFact((int)$operation['id']);
        if ($confirm !== 'VERIFIED') return $this->invalidRemoteFact($facts, $confirm === 'UNKNOWN' ? 'REMOTE_CONFIRMATION_UNVERIFIABLE' : 'REMOTE_CONFIRMATION_LINK_INVALID');
        $facts['identity_id'] = (int)$operation['identity_id'];
        $facts['authorization_at_capture'] = 'VERIFIED';
        $facts['confirmation'] = 'VERIFIED';
        return $facts;
    }

    private function identityValidAt(int $identityId, int $user, int $worker, string $occurredAt): string
    {
        $stmt = $this->db->prepare('SELECT id_usuario,id_personal,valido_desde_utc,valido_hasta_utc FROM op_rh_v2_portal_worker_identity WHERE id=? LIMIT 1');
        if (!$stmt) return 'UNKNOWN';
        $stmt->bind_param('i', $identityId);
        if (!$stmt->execute()) { $stmt->close(); return 'UNKNOWN'; }
        $identity = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
        if (!$identity || (int)$identity['id_usuario'] !== $user || (int)$identity['id_personal'] !== $worker) return 'INVALID';
        $utc = new DateTimeZone('UTC');
        $occurred = new DateTimeImmutable($occurredAt, $utc);
        $validFrom = new DateTimeImmutable((string)$identity['valido_desde_utc'], $utc);
        $validUntil = $identity['valido_hasta_utc'] === null ? null : new DateTimeImmutable((string)$identity['valido_hasta_utc'], $utc);
        if ($validFrom > $occurred || ($validUntil !== null && $validUntil <= $occurred)) return 'INVALID';
        $stmt = $this->db->prepare('SELECT event_type FROM op_rh_v2_portal_worker_identity_audit WHERE identity_id=? AND created_at_utc<=? ORDER BY id');
        if (!$stmt) return 'UNKNOWN';
        $stmt->bind_param('is', $identityId, $occurredAt);
        if (!$stmt->execute()) { $stmt->close(); return 'UNKNOWN'; }
        $events = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        if (count($events) !== 1 || ($events[0]['event_type'] ?? null) !== 'LINK') return 'INVALID';
        return 'VERIFIED';
    }

    private function authorizationValidAt(int $identityId, int $workplace, string $occurredAt): string
    {
        $stmt = $this->db->prepare('SELECT id,valido_desde_utc,valido_hasta_utc FROM op_rh_v2_portal_remote_attendance_authorizations WHERE identity_id=? AND workplace_id=? AND permission_key=? AND valido_desde_utc<=? AND (valido_hasta_utc IS NULL OR valido_hasta_utc>?) ORDER BY id');
        if (!$stmt) return 'UNKNOWN';
        $permission = 'checador.asistencia.remota.administrar';
        $stmt->bind_param('iisss', $identityId, $workplace, $permission, $occurredAt, $occurredAt);
        if (!$stmt->execute()) { $stmt->close(); return 'UNKNOWN'; }
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        if (count($rows) !== 1) return 'INVALID';
        $authorizationId = (int)$rows[0]['id'];
        $stmt = $this->db->prepare('SELECT event_type FROM op_rh_v2_portal_remote_attendance_authorization_audit WHERE authorization_id=? AND created_at_utc<=? ORDER BY id');
        if (!$stmt) return 'UNKNOWN';
        $stmt->bind_param('is', $authorizationId, $occurredAt);
        if (!$stmt->execute()) { $stmt->close(); return 'UNKNOWN'; }
        $events = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        return count($events) === 1 && ($events[0]['event_type'] ?? null) === 'AUTHORIZE' ? 'VERIFIED' : 'INVALID';
    }

    private function confirmedRequestFact(int $operationId): string
    {
        $stmt = $this->db->prepare("SELECT r.id,r.challenge_id,c.operation_id,c.estado FROM op_rh_v2_portal_capture_confirm_requests r LEFT JOIN op_rh_v2_portal_capture_challenges c ON c.id=r.challenge_id WHERE r.operation_id=? AND r.outcome_code='CONFIRMED' ORDER BY r.id");
        if (!$stmt) return 'UNKNOWN';
        $stmt->bind_param('i', $operationId); $stmt->execute(); $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        if (count($rows) !== 1 || (int)$rows[0]['operation_id'] !== $operationId || ($rows[0]['estado'] ?? null) !== 'CONSUMED') return 'INVALID';
        return 'VERIFIED';
    }

    private function pendingOperations(int $worker, int $workplace, string $windowTo, string $asOf): array
    {
        $stmt = $this->db->prepare("SELECT o.id,o.operation_uuid,o.estado,o.created_at_utc,o.expires_at_utc,c.estado AS challenge_state,c.expires_at_utc AS challenge_expires_at_utc FROM op_rh_v2_portal_capture_operations o LEFT JOIN op_rh_v2_portal_capture_challenges c ON c.operation_id=o.id AND c.estado='ACTIVE' WHERE o.id_personal=? AND o.workplace_id=? AND o.estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING') AND o.created_at_utc<=? AND o.expires_at_utc>? ORDER BY o.id");
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_OPERATION_READ_FAILED');
        $stmt->bind_param('iiss', $worker, $workplace, $windowTo, $asOf);
        if (!$stmt->execute()) throw new RuntimeException('REMOTE_SOURCE_OPERATION_READ_FAILED');
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        return array_map(static fn(array $row): array => [
            'operation_id'=>(int)$row['id'],
            'state'=>(string)$row['estado'],
            'effective_state'=>(string)$row['estado'],
            'created_at_utc'=>(string)$row['created_at_utc'],
            'expires_at_utc'=>(string)$row['expires_at_utc'],
            'challenge_state'=>$row['challenge_state'] === null ? null : (string)$row['challenge_state'],
            'challenge_expires_at_utc'=>$row['challenge_expires_at_utc'] === null ? null : (string)$row['challenge_expires_at_utc'],
        ], $rows);
    }

    /**
     * A server deadline makes an operation incapable of confirming a RAW after
     * expiry. Record that positive terminal fact even if a request path has
     * not yet materialized the EXPIRED state transition. The read is covered
     * by the same worker lock and repeatable-read snapshot as all other facts.
     */
    private function resolvedExpiredOperations(int $worker, int $workplace, string $windowFrom, string $windowTo, string $asOf): array
    {
        $stmt = $this->db->prepare("SELECT o.id,o.estado,o.created_at_utc,o.expires_at_utc,c.estado AS challenge_state,c.expires_at_utc AS challenge_expires_at_utc FROM op_rh_v2_portal_capture_operations o LEFT JOIN op_rh_v2_portal_capture_challenges c ON c.operation_id=o.id AND c.estado='ACTIVE' WHERE o.id_personal=? AND o.workplace_id=? AND o.estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING','EXPIRED') AND o.created_at_utc<=? AND o.expires_at_utc>? AND o.expires_at_utc<=? AND o.id_raw_punch IS NULL ORDER BY o.id");
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_OPERATION_READ_FAILED');
        $stmt->bind_param('iisss', $worker, $workplace, $windowTo, $windowFrom, $asOf);
        if (!$stmt->execute()) throw new RuntimeException('REMOTE_SOURCE_OPERATION_READ_FAILED');
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return array_map(static fn(array $row): array => [
            'operation_id'=>(int)$row['id'],
            'state'=>(string)$row['estado'],
            'effective_state'=>'EXPIRED',
            'resolution'=>'OPERATION_DEADLINE_PASSED_WITHOUT_RAW',
            'created_at_utc'=>(string)$row['created_at_utc'],
            'expires_at_utc'=>(string)$row['expires_at_utc'],
            'challenge_state'=>$row['challenge_state'] === null ? null : (string)$row['challenge_state'],
            'challenge_expires_at_utc'=>$row['challenge_expires_at_utc'] === null ? null : (string)$row['challenge_expires_at_utc'],
        ], $rows);
    }

    private function orphanedConfirmations(int $worker, int $workplace, string $from, string $to): array
    {
        $stmt = $this->db->prepare("SELECT o.id operation_id,r.id confirmation_id,o.estado operation_state,o.id_raw_punch,c.estado challenge_state FROM op_rh_v2_portal_capture_operations o JOIN op_rh_v2_portal_capture_confirm_requests r ON r.operation_id=o.id LEFT JOIN op_rh_v2_portal_capture_challenges c ON c.id=r.challenge_id WHERE o.id_personal=? AND o.workplace_id=? AND r.outcome_code='CONFIRMED' AND r.created_at_utc>=? AND r.created_at_utc<=? AND (o.estado<>'CONFIRMED' OR o.id_raw_punch IS NULL OR c.id IS NULL OR c.operation_id<>o.id OR c.estado<>'CONSUMED') ORDER BY r.id");
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_CONFIRMATION_READ_FAILED');
        $stmt->bind_param('iiss', $worker, $workplace, $from, $to);
        if (!$stmt->execute()) throw new RuntimeException('REMOTE_SOURCE_CONFIRMATION_READ_FAILED');
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        return array_map(static fn(array $row): array => ['operation_id'=>(int)$row['operation_id'],'confirmation_id'=>(int)$row['confirmation_id']], $rows);
    }

    private function remoteRawWithoutOperation(int $worker, ?int $station, string $from, string $to): array
    {
        if ($station === null) return [];
        $stmt = $this->db->prepare("SELECT r.id,r.event_uuid,r.ocurrido_at_utc FROM op_rh_v2_marcaciones_crudas r LEFT JOIN op_rh_v2_portal_capture_operations o ON o.id_raw_punch=r.id WHERE r.id_personal_resuelto=? AND r.id_estacion_resuelta=? AND r.metodo_captura='PORTAL_TELEGRAM_VERIFIED' AND r.ocurrido_at_utc>=? AND r.ocurrido_at_utc<=? AND o.id IS NULL ORDER BY r.id");
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_RAW_LINK_READ_FAILED');
        $stmt->bind_param('iiss', $worker, $station, $from, $to); $stmt->execute(); $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        return array_map(static fn(array $row): array => ['raw_id'=>(int)$row['id'],'event_uuid'=>(string)$row['event_uuid'],'occurred_at_utc'=>(string)$row['ocurrido_at_utc']], $rows);
    }

    private function level2Evidence(?int $physicalStation, string $from, string $to): ?array
    {
        if ($physicalStation === null) return null;
        $stmt = $this->db->prepare('SELECT id AS level2_row_id,id_estacion,window_from_utc,window_to_utc,window_level2_status,evaluation_ref,coverage_policy_ref,delivery_completeness,operational_coverage,time_window_attribution,relevant_device_generations_json,has_zero_governed_events,canonical_evidence_json,manifest_digest FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=? AND window_from_utc<=? AND window_to_utc>=? ORDER BY id DESC LIMIT 1');
        if (!$stmt) return null;
        $stmt->bind_param('iss', $physicalStation, $from, $to); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
        if (!$row) return null;
        $status = (string)$row['window_level2_status'];
        $stable = $status === 'VERIFIED' ? JourneyV11OperationalContext::stablePositiveEvidence($row) : null;
        if ($status === 'VERIFIED' && $stable === null) $status = 'UNKNOWN';
        return ['status'=>$status,'time_window_attribution'=>(string)$row['time_window_attribution'],'evaluation_ref'=>(string)$row['evaluation_ref'],'stable_evidence'=>$stable];
    }

    private function byFingerprint(string $fingerprint): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM op_rh_v2_source_completeness_evaluations WHERE input_fingerprint=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_REPLAY_READ_FAILED');
        $stmt->bind_param('s', $fingerprint); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close(); return $row;
    }
    private function byReference(string $reference): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM op_rh_v2_source_completeness_evaluations WHERE source_completeness_ref=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('REMOTE_SOURCE_READBACK_FAILED');
        $stmt->bind_param('s', $reference); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc() ?: null; $stmt->close(); return $row;
    }
    private function hydrate(array $row): array
    {
        $row['applicable_sources'] = json_decode((string)$row['applicable_sources_json'], true) ?: [];
        $row['reason_codes'] = json_decode((string)$row['reason_codes_json'], true) ?: [];
        $row['source_evidence'] = json_decode((string)$row['source_evidence_json'], true) ?: [];
        return $row;
    }
    private function invalidRemoteFact(array $fact, string $reason): array
    {
        $fact['result'] = 'INVALID'; $fact['reasons'][] = $reason; return $fact;
    }
    private static function normalizeUtc(string $value): string
    {
        foreach (['!Y-m-d H:i:s.u','!Y-m-d H:i:s'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
            if ($date && $date->format(str_contains($format, '.u') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s') === $value) return $date->format('Y-m-d H:i:s');
        }
        throw new InvalidArgumentException('REMOTE_SOURCE_INVALID_UTC_TIMESTAMP');
    }
    private static function canonicalJson(array $value): string
    {
        $canonical = static function ($item) use (&$canonical) {
            if (!is_array($item)) return $item;
            if (!array_is_list($item)) ksort($item, SORT_STRING);
            foreach ($item as &$child) $child = $canonical($child);
            unset($child);
            return $item;
        };
        return json_encode($canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

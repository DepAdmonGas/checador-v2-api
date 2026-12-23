<?php
declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/shift/ScheduleResolutionService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyV11OperationalContext.php';
require_once __DIR__ . '/../modelo/v2/journey/RemoteSourceCompletenessService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyPairingService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyCalculationService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneySharedExecutionService.php';
require_once __DIR__ . '/RemoteJourneyLockRetry.php';

/** Explicit one-worker/day REMOTE-19 CLI plan and execution boundary. */
final class RemoteJourneyCliProcessor
{
    public function __construct(private mysqli $db, private ?array $coverageAuthorizationContext = null) {}

    public function dryRun(int $worker, int $workplace, string $date): array
    {
        $resolved = (new ScheduleResolutionService($this->db))->resolveSchedule($worker, $workplace, $date);
        $shift = $this->existingShift($worker, $workplace, $date);
        $base = [
            'mode'=>'remote-source-dry-run', 'operation'=>'READ_ONLY', 'persistence_authorized'=>false,
            'worker_id'=>$worker, 'workplace_id'=>$workplace, 'date'=>$date,
            'schedule_status'=>$resolved['estado_jornada'] ?? 'UNKNOWN', 'resolution'=>$resolved,
            'materialization'=>$shift === null ? ['would_materialize'=>($resolved['estado_jornada'] ?? null) === 'SCHEDULED','persisted'=>false] : ['would_materialize'=>false,'persisted'=>true,'shift_id'=>(int)$shift['id']],
            'j1_algorithm'=>'v2.5-p1-v12', 'j2_algorithm'=>'v2.4-p2.2',
            'execution_gates'=>self::gateSnapshot(),
        ];
        if (($resolved['estado_jornada'] ?? null) !== 'SCHEDULED') {
            return $base + ['source'=>['status'=>'UNKNOWN','reason'=>'SCHEDULE_NOT_EVALUABLE'],'j1'=>['status'=>'NOT_EVALUATED'],'j2'=>['status'=>'NOT_EVALUATED']];
        }
        if ($shift === null) {
            return $base + ['source'=>['status'=>'UNKNOWN','reason'=>'SHIFT_NOT_MATERIALIZED'],'j1'=>['status'=>'NOT_EVALUATED','reason'=>'DRY_RUN_DOES_NOT_MATERIALIZE'],'j2'=>['status'=>'NOT_EVALUATED']];
        }

        $keyRing = self::keyRing();
        $sourceService = new RemoteSourceCompletenessService($this->db, $keyRing);
        $source = $sourceService->preview((int)$shift['id']);
        $context = new JourneyV11OperationalContext($this->db,$this->coverageAuthorizationContext);
        if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
            || !$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) throw new RuntimeException('J1_SNAPSHOT_UNAVAILABLE');
        try {
            $plan = $context->preparePairingEvaluation($worker, $workplace, $date);
        } finally { $this->db->rollback(); }
        $classification = $this->previewV12($shift, $plan, $source);
        $j2 = $this->previewP2($shift, $classification, $source);
        $sourceMode = is_string($source['evidence']['source_mode'] ?? null) ? $source['evidence']['source_mode'] : null;
        $l2Required = self::level2RequirementForMode($sourceMode);
        $utcClose = (new DateTimeImmutable((string)$source['evidence']['window_to_utc'], new DateTimeZone('UTC')))->modify('+2 seconds');
        $localZone = new DateTimeZone((string)($shift['timezone_local'] ?? $resolved['timezone_local'] ?? 'UTC'));
        return $base + [
            'source'=>[
                'contract_version'=>RemoteSourceCompletenessService::VERSION,
                'status'=>$source['source_completeness_status'], 'time_window_attribution'=>$source['time_window_attribution'],
                'effective_policy'=>$source['policy'], 'reason_codes'=>$source['evidence']['reason_codes'],
                'window_from_utc'=>$source['evidence']['window_from_utc'], 'window_to_utc'=>$source['evidence']['window_to_utc'],
                'first_close_at_utc'=>$utcClose->format('Y-m-d H:i:s'),
                'first_close_at_local'=>$utcClose->setTimezone($localZone)->format('Y-m-d H:i:s T'),
                'evidence_would_be_new'=>$source['would_persist'],
            ],
            'level2'=>[
                'required'=>$l2Required,
                'requirement_status'=>$l2Required === null ? 'UNKNOWN_SOURCE_POLICY' : ($l2Required ? 'REQUIRED' : 'NOT_REQUIRED'),
                'status'=>$plan['level2_status'] ?? 'UNKNOWN', 'source'=>'EXISTING_READ_ONLY_EVIDENCE',
            ],
            'j1'=>$classification,
            'j2'=>$j2,
            'read_only'=>true,
        ];
    }

    public function execute(int $worker, int $workplace, string $date): array
    {
        $callback = function (int $id, int $station, string $day): array {
            require_once __DIR__ . '/JourneyBatchProcessor.php';
            require_once __DIR__ . '/journey_batch_runtime.php';
            $result = journeyBatchEvaluateLevel2($this->db, $id, $station, $day);
            return JourneyBatchProcessor::validateLevel2BeforeExecution($result);
        };
        $attempt = RemoteJourneyLockRetry::run(
            fn() => (new JourneySharedExecutionService($this->db))->evaluateRemoteSource($worker, $workplace, $date, $callback, $this->coverageAuthorizationContext)
        );
        if (!$attempt['ok']) {
            return [
                'mode'=>'remote-source-execute', 'operation'=>'NOT_PERSISTED', 'status'=>'BLOCKED',
                'worker_id'=>$worker, 'workplace_id'=>$workplace, 'date'=>$date,
                'reason_codes'=>[$attempt['reason']], 'retry_attempts'=>$attempt['attempts'], 'readback'=>'NOT_RUN',
            ];
        }
        $result = $attempt['result'];
        return [
            'mode'=>'remote-source-execute', 'operation'=>'PERSISTED', 'worker_id'=>$worker, 'workplace_id'=>$workplace, 'date'=>$date,
            'shift_id'=>(int)$result['shift']['id'], 'source'=>$result['source_evidence'], 'level2'=>$result['level2'],
            'j1'=>$result['pairing'], 'j2'=>$result['calculation'], 'retry_attempts'=>$attempt['attempts'], 'readback'=>'PASS',
        ];
    }

    private function previewV12(array $shift, array $plan, array $source): array
    {
        if (($plan['algorithm_version'] ?? null) !== 'v2.5-p1-v11') throw new RuntimeException('J1_V12_BASE_PLAN_UNAVAILABLE');
        $segments = json_decode((string)($shift['payload_segmentos_json'] ?? '[]'), true);
        if (!is_array($segments) || $segments === []) throw new RuntimeException('J1_V12_SEGMENTS_UNAVAILABLE');
        $blockers = array_values(array_diff($plan['blockers'] ?? [], ['J1_CROSS_SEGMENT_ALTERNATIVES']));
        $alternatives = array_values(array_unique(array_map('intval', $plan['cross_segment_alternative_ids'] ?? [])));
        $breakBoundaries = [];
        foreach ($segments as $segment) {
            if (strtoupper((string)($segment['tipo_segmento'] ?? $segment['tipo'] ?? 'WORK')) !== 'BREAK') continue;
            foreach (['scheduled_start_utc','scheduled_end_utc'] as $field) {
                foreach ($plan['raw_punches'] ?? [] as $punch) if (($punch['ocurrido_at_utc'] ?? null) === ($segment[$field] ?? null)) $breakBoundaries[(int)$punch['id']] = true;
            }
        }
        if (($plan['eligible_for_writer'] ?? false) !== true
            && !($alternatives !== [] && $blockers === [] && count(array_diff($alternatives, array_map('intval', array_keys($breakBoundaries)))) === 0)) {
            return ['status'=>'BLOCKED','reason_codes'=>$plan['blockers'] ?? ['J1_V12_EVALUATION_BLOCKED'],'would_persist'=>false];
        }
        $sourceVerified = ($source['source_completeness_status'] ?? null) === 'VERIFIED'
            && ($source['time_window_attribution'] ?? null) === 'VERIFIED';
        $closed = (bool)($plan['closed'] || (($plan['blockers'] ?? []) === ['J1_CROSS_SEGMENT_ALTERNATIVES'] && ($plan['level2_status'] ?? null) === 'VERIFIED'));
        $classified = JourneyPairingService::classifyV12($segments, $plan['raw_punches'], $plan['policy'], $closed, array_map('intval', $plan['possible_competition_ids'] ?? []));
        $status = $classified['overall_status'];
        if (!$sourceVerified && !in_array($status, ['AMBIGUOUS_PAIRING','WORKPLACE_MISMATCH'], true)) $status = 'PENDING_SYNC_COMPLETION';
        $reference = (string)$source['source_completeness_ref'];
        $fingerprint = hash('sha256', json_encode([
            'version'=>'v2.5-p1-v12', 'base_plan_fingerprint'=>$plan['fingerprint'],
            'source_completeness_ref'=>$reference,
            'source_completeness_status'=>$source['source_completeness_status'],
            'segments'=>$classified['segment_results'], 'unassigned'=>$classified['unassigned_punches'],
        ], JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $stmt = $this->db->prepare('SELECT id FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=? AND fingerprint_ejecucion=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('J1_READBACK_UNAVAILABLE');
        $shiftId=(int)$shift['id']; $stmt->bind_param('is',$shiftId,$fingerprint); $stmt->execute();
        $existing=$stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
        return [
            'status'=>$status, 'algorithm_version'=>'v2.5-p1-v12', 'source_completeness_ref'=>$reference,
            'source_completeness_status'=>$source['source_completeness_status'],
            'segments'=>$classified['segment_results'], 'unassigned'=>$classified['unassigned_punches'],
            'fingerprint'=>$fingerprint, 'existing_pairing_id'=>$existing === null ? null : (int)$existing['id'],
            'would_persist'=>$existing === null, 'blockers'=>$plan['blockers'] ?? [],
        ];
    }

    private function previewP2(array $shift, array $p1, array $source): array
    {
        if (($p1['status'] ?? null) === 'BLOCKED') return ['status'=>'BLOCKED','reason'=>'J1_BLOCKED','would_persist'=>false];
        $p1Status = (string)$p1['status']; $sourceStatus = (string)$source['source_completeness_status'];
        $estado = match (true) {
            $sourceStatus === 'UNKNOWN' => 'PENDING_SYNC',
            $sourceStatus === 'INCOMPLETE' => 'DATA_INCOMPLETE',
            $p1Status === 'PENDING_SYNC_COMPLETION' => 'PENDING_SYNC',
            $p1Status === 'AMBIGUOUS_PAIRING' => 'AMBIGUOUS',
            $p1Status === 'WORKPLACE_MISMATCH' => 'WORKPLACE_MISMATCH',
            $p1Status === 'UNMATCHED_NO_PUNCHES' => 'UNMATCHED_NO_PUNCHES',
            in_array($p1Status,['PARTIAL_MISSING_IN','PARTIAL_MISSING_OUT'],true) => 'PARTIAL_DATA',
            default => 'CALCULATED',
        };
        $finality = $sourceStatus === 'INCOMPLETE' ? 'DATA_INCOMPLETE'
            : (($sourceStatus !== 'VERIFIED' || ($source['time_window_attribution'] ?? null) !== 'VERIFIED'
                || in_array($p1Status,['AMBIGUOUS_PAIRING','WORKPLACE_MISMATCH','PENDING_SYNC_COMPLETION'],true)) ? 'REVIEW_REQUIRED'
                : ($p1Status !== 'EXACT_PAIR' || $estado !== 'CALCULATED' ? 'DATA_INCOMPLETE' : 'FINAL'));
        $worked = null;
        $scheduledWork = 0;
        $scheduledSegments = json_decode((string)($shift['payload_segmentos_json'] ?? '[]'), true);
        foreach (is_array($scheduledSegments) ? $scheduledSegments : [] as $segment) {
            if (strtoupper((string)($segment['tipo_segmento'] ?? $segment['tipo'] ?? 'WORK')) !== 'WORK') continue;
            if (!empty($segment['scheduled_start_utc']) && !empty($segment['scheduled_end_utc'])) {
                $scheduledWork += max(0, strtotime((string)$segment['scheduled_end_utc']) - strtotime((string)$segment['scheduled_start_utc']));
            }
        }
        if ($finality === 'FINAL') {
            $byId=[]; foreach ($source['evidence']['remote_events'] ?? [] as $event) $byId[(int)$event['raw_id']]=$event;
            foreach ($source['evidence']['physical_events'] ?? [] as $event) $byId[(int)$event['raw_id']]=$event;
            $worked=0;
            foreach ($p1['segments'] as $segment) {
                if (strtoupper((string)($segment['tipo_segmento'] ?? 'WORK')) !== 'WORK') continue;
                $start=$segment['entry_punch_id']??null; $end=$segment['exit_punch_id']??null;
                if ($start===null || $end===null) continue;
                $startUtc=$byId[(int)$start]['occurred_at_utc']??null; $endUtc=$byId[(int)$end]['occurred_at_utc']??null;
                if ($startUtc!==null && $endUtc!==null) $worked += max(0,strtotime((string)$endUtc)-strtotime((string)$startUtc));
            }
        }
        $latest = $this->latestP2($p1['existing_pairing_id'] ?? null);
        return [
            'status'=>$estado, 'algorithm_version'=>'v2.4-p2.2', 'source_completeness_status'=>$sourceStatus,
            'time_window_attribution'=>$source['time_window_attribution'], 'finality'=>$finality,
            'scheduled_work_seconds'=>$scheduledWork,
            'worked_seconds'=>$finality === 'FINAL' ? $worked : null,
            'existing_calculation_id'=>$latest, 'would_persist'=>$latest === null,
        ];
    }

    private function latestP2(mixed $pairingId): ?int
    {
        if (!is_numeric($pairingId) || (int)$pairingId < 1) return null;
        $stmt=$this->db->prepare("SELECT id FROM op_rh_v2_calculos_jornada WHERE id_pareo_jornada=? AND version_algoritmo_calculo='v2.4-p2.2' ORDER BY revision_numero DESC LIMIT 1");
        if (!$stmt) throw new RuntimeException('P2_READBACK_UNAVAILABLE');
        $pairingId=(int)$pairingId; $stmt->bind_param('i',$pairingId); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc() ?: null; $stmt->close();
        return $row===null?null:(int)$row['id'];
    }

    private function existingShift(int $worker, int $workplace, string $date): ?array
    {
        $stmt=$this->db->prepare('SELECT id,id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc,timezone_local,payload_segmentos_json FROM op_rh_v2_jornadas_programadas WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('JOURNEY_SCHEDULE_READ_FAILED');
        $stmt->bind_param('iis',$worker,$workplace,$date); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc() ?: null; $stmt->close(); return $row;
    }

    private static function keyRing(): array
    {
        $ring=json_decode((string)(getenv('RAW_PUNCH_KEY_RING')?:''),true);
        if (!is_array($ring)) throw new RuntimeException('REMOTE_SOURCE_KEY_RING_UNAVAILABLE');
        return $ring;
    }

    private static function gateSnapshot(): array
    {
        return [
            'journey_cli'=>getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED')==='1',
            'source_evidence'=>getenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED')==='1',
            'j1_v12'=>getenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED')==='1',
            'j2_source_aware'=>getenv('CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED')==='1',
        ];
    }

    /** Missing policy cannot be interpreted as permission to skip Level 2. */
    public static function level2RequirementForMode(?string $sourceMode): ?bool
    {
        if ($sourceMode === null) return null;
        if (!in_array($sourceMode, ['BIOMETRIC_ONLY','REMOTE_ONLY','MIXED'], true)) return null;
        return in_array($sourceMode, ['BIOMETRIC_ONLY','MIXED'], true);
    }
}

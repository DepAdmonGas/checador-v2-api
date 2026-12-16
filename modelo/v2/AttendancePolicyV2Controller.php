<?php

declare(strict_types=1);

require_once __DIR__ . '/../BD.php';
require_once __DIR__ . '/Portal3JwtAuthHelper.php';
require_once __DIR__ . '/shift/WorkplaceTimezoneAuthorityService.php';
require_once __DIR__ . '/AttendancePolicyAuthorizationService.php';
require_once __DIR__ . '/journey/JourneyPairingService.php';

/** M11 versioned attendance-policy read and append-only development writer. */
final class AttendancePolicyV2Controller
{
    public function handleRead(): void
    {
        $this->setSecurityHeaders();
        $workplaceId = self::positiveInt($_GET['workplace_id'] ?? null);
        $effectiveDate = is_string($_GET['effective_date'] ?? null) ? trim($_GET['effective_date']) : '';
        if ($workplaceId === null || !self::isCivilDate($effectiveDate)) {
            $this->sendError('INVALID_PAYLOAD', 'Se requieren workplace_id y effective_date válidos.', 400);
            return;
        }

        $bd = new BD();
        $connection = $bd->conectarBD();
        try {
            $auth = $this->authenticate($connection);
            if (!($auth['valid'] ?? false)) {
                $this->sendError((string) $auth['error'], (string) $auth['error'], (int) $auth['status']);
                return;
            }
            $authz = AttendancePolicyAuthorizationService::authorize($connection, $auth, AttendancePolicyAuthorizationService::READ);
            if (!($authz['success'] ?? false)) {
                $this->sendError((string) $authz['status'], (string) $authz['error'], (int) $authz['code']);
                return;
            }
            if (!in_array($workplaceId, $authz['authorized_workplaces'] ?? [], true)) {
                $this->sendError('STATION_SCOPE_DENIED', 'La localidad solicitada está fuera del alcance autorizado.', 403);
                return;
            }

            try {
                $timezone = (new WorkplaceTimezoneAuthorityService($connection))->resolve($workplaceId, $effectiveDate);
            } catch (Throwable) {
                $this->sendError('WORKPLACE_TIMEZONE_UNRESOLVED', 'No se pudo confirmar la zona horaria local.', 503);
                return;
            }

            $policy = $this->findEffectivePolicy($connection, $workplaceId, $effectiveDate);
            $latest = $this->findLatestPolicy($connection, $workplaceId);
            $data = [
                'workplace_id' => $workplaceId,
                'effective_date' => $effectiveDate,
                'timezone_id' => $timezone,
                'current_local_date' => (new DateTimeImmutable('now', new DateTimeZone($timezone)))->format('Y-m-d'),
                'status' => $policy === null ? 'LEGACY_UNVERSIONED' : 'VERSIONED',
                'policy' => $policy,
                'latest_scheduled_policy' => $latest,
            ];
            $this->sendJson(200, ['status' => 'success', 'data' => $data]);
        } catch (Throwable) {
            $this->sendError('SERVER_ERROR', 'No fue posible consultar la política de asistencia.', 503);
        } finally {
            $bd->desconectarBD($connection);
        }
    }

    public function handleCreate(): void
    {
        $this->setSecurityHeaders();
        // The M11 SQL writer has been transferred to Portal3. Keep the policy
        // reader available, but fail closed before parsing or touching the DB
        // whenever the coordinated cut is explicitly confirmed.
        if (self::m11WriterCutConfirmed()) {
            $this->sendError(
                'M11_WRITER_TRANSFERRED',
                'La escritura M11 fue transferida al escritor SQL institucional de Portal3.',
                410
            );
            return;
        }
        $idempotencyKey = $this->header('Idempotency-Key');
        if (preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $idempotencyKey) !== 1) {
            $this->sendError('INVALID_PAYLOAD', "Encabezado 'Idempotency-Key' requerido o inválido.", 400);
            return;
        }
        $raw = file_get_contents('php://input');
        $body = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($body)) {
            $this->sendError('INVALID_PAYLOAD', 'Cuerpo JSON inválido.', 400);
            return;
        }
        $workplaceId = self::positiveInt($body['workplace_id'] ?? null);
        $effectiveDate = is_string($body['effective_from_local_date'] ?? null)
            ? trim($body['effective_from_local_date']) : '';
        $tolerance = self::nonNegativeInt($body['retardo_tolerance_minutes'] ?? null);
        $deadlineDays = self::nonNegativeInt($body['incidence_deadline_days'] ?? null);
        $incidenceRulesProvided = array_key_exists('incidence_authorization_rules', $body);
        $incidenceRules = $incidenceRulesProvided
            ? self::normalizeIncidenceAuthorizationRules($body['incidence_authorization_rules']) : null;
        if ($incidenceRulesProvided && $incidenceRules === null) {
            $this->sendError('INVALID_INCIDENCE_AUTHORIZATION_RULES', 'Se requieren exactamente los seis tipos canónicos con una regla booleana por tipo.', 400);
            return;
        }
        $j1Fields = ['early_entry_allowed_minutes', 'duplicate_punch_window_minutes', 'exit_priority_window_minutes'];
        $j1Provided = array_filter($j1Fields, static fn(string $field): bool => array_key_exists($field, $body));
        $j1Explicit = count($j1Provided) === count($j1Fields);
        $j1Input = [];
        if ($j1Explicit) foreach ($j1Fields as $field) $j1Input[$field] = self::nonNegativeInt($body[$field]);
        if (($j1Provided !== [] && !$j1Explicit) || ($j1Explicit && (
            $j1Input['early_entry_allowed_minutes'] === null || $j1Input['early_entry_allowed_minutes'] > 10
            || $j1Input['duplicate_punch_window_minutes'] === null || $j1Input['duplicate_punch_window_minutes'] < 1 || $j1Input['duplicate_punch_window_minutes'] > 10
            || $j1Input['exit_priority_window_minutes'] === null || $j1Input['exit_priority_window_minutes'] < 30 || $j1Input['exit_priority_window_minutes'] > 120
        ))) {
            $this->sendError('INVALID_PAYLOAD', 'Los tres valores de marcaciones deben estar completos y dentro de los rangos autorizados.', 400);
            return;
        }
        $possibleAbsenceProvided = array_key_exists('possible_absence_threshold_minutes', $body);
        $possibleAbsence = $possibleAbsenceProvided
            ? self::nonNegativeInt($body['possible_absence_threshold_minutes']) : null;
        if ($workplaceId === null || !self::isCivilDate($effectiveDate)
            || $tolerance === null || $tolerance > 120
            || $deadlineDays === null || $deadlineDays > 30
            || ($possibleAbsenceProvided
                && ($possibleAbsence === null || !self::possibleAbsenceExceedsTolerance($possibleAbsence, $tolerance)))) {
            $this->sendError('INVALID_PAYLOAD', 'Localidad, vigencia y valores enteros dentro de los rangos autorizados son requeridos.', 400);
            return;
        }

        $bd = new BD();
        $connection = $bd->conectarBD();
        try {
            $auth = $this->authenticate($connection);
            if (!($auth['valid'] ?? false)) {
                $this->sendError((string) $auth['error'], (string) $auth['error'], (int) $auth['status']);
                return;
            }
            $authz = AttendancePolicyAuthorizationService::authorize($connection, $auth, AttendancePolicyAuthorizationService::EDIT);
            if (!($authz['success'] ?? false)) {
                $this->sendError((string) $authz['status'], (string) $authz['error'], (int) $authz['code']);
                return;
            }
            if (!in_array($workplaceId, $authz['authorized_workplaces'] ?? [], true)) {
                $this->sendError('STATION_SCOPE_DENIED', 'La localidad solicitada está fuera del alcance autorizado.', 403);
                return;
            }
            if ($incidenceRulesProvided) {
                $rulesAuthz = AttendancePolicyAuthorizationService::authorize($connection, $auth, AttendancePolicyAuthorizationService::INCIDENCE_RULES_EDIT);
                if (!($rulesAuthz['success'] ?? false)) {
                    $this->sendError((string) $rulesAuthz['status'], (string) $rulesAuthz['error'], (int) $rulesAuthz['code']);
                    return;
                }
                if (!in_array($workplaceId, $rulesAuthz['authorized_workplaces'] ?? [], true)) {
                    $this->sendError('STATION_SCOPE_DENIED', 'La localidad solicitada está fuera del alcance autorizado para configurar reglas.', 403);
                    return;
                }
            }

            $connection->begin_transaction();
            try {
                $lock = $connection->prepare('SELECT id FROM op_rh_localidades WHERE id = ? FOR UPDATE');
                if (!$lock) throw new RuntimeException('LOCALITY_LOCK_UNAVAILABLE');
                $lock->bind_param('i', $workplaceId);
                $lock->execute();
                if ($lock->get_result()->num_rows !== 1) {
                    throw new DomainException('WORKPLACE_NOT_FOUND');
                }

                $existing = $this->findByIdempotency($connection, $workplaceId, $idempotencyKey);
                if ($existing !== null) {
                    $requestedRulesJson = $incidenceRulesProvided
                        ? json_encode($incidenceRules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                        : $this->findPreviousRulesJson($connection, $workplaceId, (int) $existing['policy_version']);
                    $thresholdMatches = !$possibleAbsenceProvided
                        || (($existing['possible_absence_threshold_minutes'] === null ? null : (int) $existing['possible_absence_threshold_minutes']) === $possibleAbsence);
                    $samePayload = (int) $existing['actor_portal_user_id'] === (int) $auth['user_id']
                        && (string) $existing['effective_from_local_date'] === $effectiveDate
                        && (int) $existing['retardo_tolerance_minutes'] === $tolerance
                        && (int) $existing['incidence_deadline_days'] === $deadlineDays
                        && $this->canonicalStoredRulesJson($existing['incidence_authorization_rules_json'] ?? null) === $requestedRulesJson
                        && $thresholdMatches
                        && (!$j1Explicit || ((int) $existing['early_entry_allowed_minutes'] === $j1Input['early_entry_allowed_minutes']
                            && (int) $existing['duplicate_punch_window_minutes'] === $j1Input['duplicate_punch_window_minutes']
                            && (int) $existing['exit_priority_window_minutes'] === $j1Input['exit_priority_window_minutes']));
                    if (!$samePayload) throw new DomainException('IDEMPOTENCY_CONFLICT');
                    $connection->commit();
                    $this->sendJson(200, ['status' => 'success', 'data' => $this->normalizePolicy($existing) + ['idempotent_replay' => true]]);
                    return;
                }

                try {
                    $timezone = (new WorkplaceTimezoneAuthorityService($connection))->resolve($workplaceId, $effectiveDate);
                } catch (Throwable) {
                    throw new DomainException('WORKPLACE_TIMEZONE_UNRESOLVED');
                }
                $todayLocal = (new DateTimeImmutable('now', new DateTimeZone($timezone)))->format('Y-m-d');
                if ($effectiveDate <= $todayLocal) throw new DomainException('POLICY_MUST_BE_PROSPECTIVE');

                $latestStmt = $connection->prepare(
                    'SELECT id, policy_version, effective_from_local_date, possible_absence_threshold_minutes, '
                    . 'early_entry_allowed_minutes, duplicate_punch_window_minutes, exit_priority_window_minutes, '
                    . 'incidence_authorization_rules_json '
                    . 'FROM op_rh_v2_attendance_policy_versions '
                    . 'WHERE workplace_id = ? ORDER BY policy_version DESC LIMIT 1 FOR UPDATE'
                );
                if (!$latestStmt) throw new RuntimeException('POLICY_READ_UNAVAILABLE');
                $latestStmt->bind_param('i', $workplaceId);
                $latestStmt->execute();
                $latest = $latestStmt->get_result()->fetch_assoc();
                if ($latest !== null && $effectiveDate <= (string) $latest['effective_from_local_date']) {
                    throw new DomainException('POLICY_VERSION_DATE_CONFLICT');
                }
                if ($j1Explicit) {
                    $j1Policy = ['early_entry_minutes' => $j1Input['early_entry_allowed_minutes'],
                        'repeat_minutes' => $j1Input['duplicate_punch_window_minutes'],
                        'exit_priority_minutes' => $j1Input['exit_priority_window_minutes']];
                } else {
                    try {
                        $j1Policy = $latest === null ? null : JourneyPairingService::selectV11Policy($latest);
                    } catch (InvalidArgumentException $exception) {
                        if ($exception->getMessage() === 'J1_POLICY_SCHEMA_UNAVAILABLE') throw new DomainException('J1_POLICY_SCHEMA_UNAVAILABLE');
                        throw new DomainException('J1_POLICY_PARAMETERS_UNAVAILABLE');
                    }
                    if ($j1Policy === null) throw new DomainException('J1_POLICY_PARAMETERS_UNAVAILABLE');
                }
                $policyVersion = $latest === null ? 1 : ((int) $latest['policy_version'] + 1);
                if ($policyVersion < 1) throw new RuntimeException('POLICY_VERSION_OVERFLOW');
                $thresholdToPersist = $possibleAbsenceProvided
                    ? $possibleAbsence
                    : ($latest === null || $latest['possible_absence_threshold_minutes'] === null
                        ? null : (int) $latest['possible_absence_threshold_minutes']);
                if ($thresholdToPersist !== null && !self::possibleAbsenceExceedsTolerance($thresholdToPersist, $tolerance)) {
                    throw new DomainException('POLICY_THRESHOLD_INCOMPATIBLE');
                }
                $rulesToPersist = $incidenceRulesProvided
                    ? json_encode($incidenceRules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                    : ($latest === null ? null : $this->canonicalStoredRulesJson($latest['incidence_authorization_rules_json'] ?? null));

                $insert = $connection->prepare(
                    'INSERT INTO op_rh_v2_attendance_policy_versions '
                    . '(workplace_id, policy_version, effective_from_local_date, timezone_id, '
                    . 'retardo_tolerance_minutes, incidence_deadline_days, incidence_authorization_rules_json, possible_absence_threshold_minutes, '
                    . 'early_entry_allowed_minutes, duplicate_punch_window_minutes, exit_priority_window_minutes, '
                    . 'actor_portal_user_id, source, idempotency_key) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'PORTAL3_ADMIN\', ?)'
                );
                if (!$insert) throw new RuntimeException('POLICY_WRITE_UNAVAILABLE');
                $actorId = (int) $auth['user_id'];
                $earlyEntry = $j1Policy['early_entry_minutes'];
                $duplicateWindow = $j1Policy['repeat_minutes'];
                $exitPriority = $j1Policy['exit_priority_minutes'];
                $insert->bind_param('iissiisiiiiis', $workplaceId, $policyVersion, $effectiveDate, $timezone, $tolerance, $deadlineDays, $rulesToPersist, $thresholdToPersist, $earlyEntry, $duplicateWindow, $exitPriority, $actorId, $idempotencyKey);
                if (!$insert->execute()) {
                    if ((int) $insert->errno === 1062) throw new DomainException('POLICY_VERSION_DATE_CONFLICT');
                    throw new RuntimeException('POLICY_WRITE_UNAVAILABLE');
                }
                $id = (int) $connection->insert_id;
                $auditPermission = $incidenceRulesProvided
                    ? AttendancePolicyAuthorizationService::INCIDENCE_RULES_EDIT
                    : AttendancePolicyAuthorizationService::EDIT;
                $auditAction = $incidenceRulesProvided
                    ? 'INCIDENCE_RULES_VERSIONED' : 'POLICY_VERSION_CREATED';
                $audit = $connection->prepare('INSERT INTO op_rh_v2_m11_configuration_audit (actor_portal_user_id,permission_key,workplace_id,entity_type,entity_id,action,created_at_utc) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())');
                if (!$audit) throw new RuntimeException('POLICY_AUDIT_UNAVAILABLE');
                $entityType = 'ATTENDANCE_POLICY';
                $audit->bind_param('isisis', $actorId, $auditPermission, $workplaceId, $entityType, $id, $auditAction);
                if (!$audit->execute()) throw new RuntimeException('POLICY_AUDIT_WRITE_FAILED');
                $readbackStmt = $connection->prepare('SELECT * FROM op_rh_v2_attendance_policy_versions WHERE id = ? AND workplace_id = ? LIMIT 1');
                if (!$readbackStmt) throw new RuntimeException('POLICY_READBACK_UNAVAILABLE');
                $readbackStmt->bind_param('ii', $id, $workplaceId);
                $readbackStmt->execute();
                $created = $readbackStmt->get_result()->fetch_assoc();
                if ($created === null || (int) $created['policy_version'] !== $policyVersion
                    || (string) $created['effective_from_local_date'] !== $effectiveDate
                    || (string) $created['timezone_id'] !== $timezone
                    || (int) $created['retardo_tolerance_minutes'] !== $tolerance
                    || (int) $created['incidence_deadline_days'] !== $deadlineDays
                    || $this->canonicalStoredRulesJson($created['incidence_authorization_rules_json'] ?? null) !== $rulesToPersist
                    || (($created['possible_absence_threshold_minutes'] === null ? null : (int) $created['possible_absence_threshold_minutes']) !== $thresholdToPersist)
                    || (int) $created['early_entry_allowed_minutes'] !== $earlyEntry
                    || (int) $created['duplicate_punch_window_minutes'] !== $duplicateWindow
                    || (int) $created['exit_priority_window_minutes'] !== $exitPriority
                    || (int) $created['actor_portal_user_id'] !== $actorId
                    || (string) $created['idempotency_key'] !== $idempotencyKey) {
                    throw new RuntimeException('POLICY_READBACK_MISMATCH');
                }
                $connection->commit();
                $this->sendJson(201, ['status' => 'success', 'data' => $this->normalizePolicy($created) + ['idempotent_replay' => false]]);
            } catch (DomainException $exception) {
                $connection->rollback();
                $status = $exception->getMessage() === 'IDEMPOTENCY_CONFLICT' ? 409
                    : (in_array($exception->getMessage(), ['POLICY_MUST_BE_PROSPECTIVE', 'POLICY_VERSION_DATE_CONFLICT', 'POLICY_THRESHOLD_INCOMPATIBLE', 'J1_POLICY_PARAMETERS_UNAVAILABLE'], true) ? 422
                        : ($exception->getMessage() === 'WORKPLACE_NOT_FOUND' ? 404 : 503));
                $this->sendError($exception->getMessage(), $this->domainMessage($exception->getMessage()), $status);
            } catch (Throwable $exception) {
                $connection->rollback();
                error_log('M11 attendance policy write rolled back: ' . $exception->getMessage());
                $this->sendError('SERVER_ERROR', 'No fue posible guardar y verificar la nueva política.', 503);
            }
        } catch (Throwable) {
            $this->sendError('SERVER_ERROR', 'No fue posible procesar la política de asistencia.', 503);
        } finally {
            $bd->desconectarBD($connection);
        }
    }

    private function authenticate($connection): array
    {
        $authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $auth = Portal3JwtAuthHelper::validateToken($connection, $authHeader);
        if (!($auth['valid'] ?? false)) return $auth;
        return $auth;
    }

    private function findEffectivePolicy($connection, int $workplaceId, string $date): ?array
    {
        $stmt = $connection->prepare(
            'SELECT * FROM op_rh_v2_attendance_policy_versions '
            . 'WHERE workplace_id = ? AND effective_from_local_date <= ? '
            . 'ORDER BY effective_from_local_date DESC, policy_version DESC LIMIT 1'
        );
        if (!$stmt) throw new RuntimeException('POLICY_READ_UNAVAILABLE');
        $stmt->bind_param('is', $workplaceId, $date);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row === null ? null : $this->normalizePolicy($row);
    }

    private function findLatestPolicy($connection, int $workplaceId): ?array
    {
        $stmt = $connection->prepare(
            'SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id = ? '
            . 'ORDER BY policy_version DESC LIMIT 1'
        );
        if (!$stmt) throw new RuntimeException('POLICY_READ_UNAVAILABLE');
        $stmt->bind_param('i', $workplaceId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row === null ? null : $this->normalizePolicy($row);
    }

    private function findByIdempotency($connection, int $workplaceId, string $key): ?array
    {
        $stmt = $connection->prepare(
            'SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id = ? AND idempotency_key = ? LIMIT 1 FOR UPDATE'
        );
        if (!$stmt) throw new RuntimeException('POLICY_IDEMPOTENCY_READ_UNAVAILABLE');
        $stmt->bind_param('is', $workplaceId, $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row === null ? null : $row;
    }

    private function normalizePolicy(array $row): array
    {
        $incidenceRules = $this->decodeIncidenceAuthorizationRules($row['incidence_authorization_rules_json'] ?? null);
        return [
            'id' => (int) $row['id'],
            'workplace_id' => (int) $row['workplace_id'],
            'policy_version' => (int) $row['policy_version'],
            'effective_from_local_date' => (string) $row['effective_from_local_date'],
            'timezone_id' => (string) $row['timezone_id'],
            'retardo_tolerance_minutes' => (int) $row['retardo_tolerance_minutes'],
            'incidence_deadline_days' => (int) $row['incidence_deadline_days'],
            'incidence_authorization_rules' => $incidenceRules,
            'incidence_authorization_configured' => $incidenceRules !== null,
            'possible_absence_threshold_minutes' => $row['possible_absence_threshold_minutes'] === null ? null : (int) $row['possible_absence_threshold_minutes'],
            'early_entry_allowed_minutes' => !isset($row['early_entry_allowed_minutes']) ? null : (int) $row['early_entry_allowed_minutes'],
            'duplicate_punch_window_minutes' => !isset($row['duplicate_punch_window_minutes']) ? null : (int) $row['duplicate_punch_window_minutes'],
            'exit_priority_window_minutes' => !isset($row['exit_priority_window_minutes']) ? null : (int) $row['exit_priority_window_minutes'],
            'actor_portal_user_id' => (int) $row['actor_portal_user_id'],
            'source' => (string) $row['source'],
            'created_at_utc' => (string) $row['created_at_utc'],
        ];
    }

    /** @return array<string,bool>|null */
    private static function normalizeIncidenceAuthorizationRules(mixed $input): ?array
    {
        $types = ['AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION', 'PERMISSION', 'DISABILITY'];
        if (!is_array($input) || !array_is_list($input) || count($input) !== count($types)) return null;
        $result = [];
        foreach ($input as $entry) {
            if (!is_array($entry) || count($entry) !== 2 || !isset($entry['type']) || !is_string($entry['type'])
                || !array_key_exists('requires_direction_approval', $entry)
                || !is_bool($entry['requires_direction_approval'])
                || !in_array($entry['type'], $types, true) || array_key_exists($entry['type'], $result)) return null;
            $result[$entry['type']] = $entry['requires_direction_approval'];
        }
        foreach ($types as $type) if (!array_key_exists($type, $result)) return null;
        $ordered = [];
        foreach ($types as $type) $ordered[$type] = $result[$type];
        return $ordered;
    }

    /** @return array<string,bool>|null */
    private function decodeIncidenceAuthorizationRules(mixed $json): ?array
    {
        if (!is_string($json) || $json === '') return null;
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || array_is_list($decoded)) return null;
        $activeTypes = ['AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION', 'PERMISSION', 'DISABILITY'];
        $historicalTypes = ['AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION', 'PERMISSION', 'DISABILITY', 'OFFICIAL_MISSION'];
        $count = count($decoded);
        if ($count !== count($activeTypes) && $count !== count($historicalTypes)) return null;
        $ordered = [];
        foreach ($activeTypes as $type) {
            if (!array_key_exists($type, $decoded) || !is_bool($decoded[$type])) return null;
            $ordered[$type] = $decoded[$type];
        }
        if ($count === count($historicalTypes)) {
            if (!array_key_exists('OFFICIAL_MISSION', $decoded) || !is_bool($decoded['OFFICIAL_MISSION'])) return null;
            $ordered['OFFICIAL_MISSION'] = $decoded['OFFICIAL_MISSION'];
        }
        foreach ($decoded as $key => $_) if (!in_array($key, $historicalTypes, true)) return null;
        return $ordered;
    }

    private function canonicalStoredRulesJson(mixed $json): ?string
    {
        $rules = $this->decodeIncidenceAuthorizationRules($json);
        return $rules === null ? null : json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function findPreviousRulesJson($connection, int $workplaceId, int $policyVersion): ?string
    {
        if ($policyVersion <= 1) return null;
        $stmt = $connection->prepare('SELECT incidence_authorization_rules_json FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=? AND policy_version=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('POLICY_READ_UNAVAILABLE');
        $previousVersion = $policyVersion - 1;
        $stmt->bind_param('ii', $workplaceId, $previousVersion);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row === null ? null : $this->canonicalStoredRulesJson($row['incidence_authorization_rules_json'] ?? null);
    }

    private static function positiveInt(mixed $value): ?int
    {
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (int) $value < 1) return null;
        return (int) $value;
    }

    private static function nonNegativeInt(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) return null;
        if ((string) $value !== (string) (int) $value || (int) $value < 0 || (float) $value > 4294967295) return null;
        return (int) $value;
    }

    private static function possibleAbsenceExceedsTolerance(int $thresholdMinutes, int $toleranceMinutes): bool
    {
        return $thresholdMinutes > $toleranceMinutes;
    }

    private static function isCivilDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (!empty($_SERVER[$key])) return trim((string) $_SERVER[$key]);
        foreach (function_exists('getallheaders') ? (getallheaders() ?: []) : [] as $header => $value) {
            if (strcasecmp((string) $header, $name) === 0) return trim((string) $value);
        }
        return '';
    }

    private function domainMessage(string $code): string
    {
        return match ($code) {
            'IDEMPOTENCY_CONFLICT' => 'La clave de idempotencia ya fue usada con datos diferentes.',
            'POLICY_MUST_BE_PROSPECTIVE' => 'La vigencia debe iniciar después de la fecha local actual.',
            'POLICY_VERSION_DATE_CONFLICT' => 'La vigencia debe ser posterior a la última versión programada.',
            'POLICY_THRESHOLD_INCOMPATIBLE' => 'El umbral heredado debe superar la tolerancia de la nueva versión; envíe un umbral compatible explícitamente.',
            'J1_POLICY_PARAMETERS_UNAVAILABLE' => 'La estación no tiene una versión operativa J1 V1.1 válida que pueda conservarse; no se creó una nueva versión.',
            'J1_POLICY_SCHEMA_UNAVAILABLE' => 'No está disponible el esquema de parámetros J1 V1.1 requerido.',
            'WORKPLACE_NOT_FOUND' => 'La localidad canónica no existe.',
            'WORKPLACE_TIMEZONE_UNRESOLVED' => 'No se pudo confirmar la zona horaria local.',
            default => 'No se pudo guardar la política.',
        };
    }

    private function setSecurityHeaders(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
    }

    private function sendJson(int $status, array $payload): void
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function sendError(string $code, string $message, int $status): void
    {
        $this->sendJson($status, ['status' => 'error', 'error' => ['code' => $code, 'message' => $message]]);
    }

    private static function m11WriterCutConfirmed(): bool
    {
        return trim((string) getenv('CHECADOR_M11_API_WRITER_CUT_CONFIRMED')) === '1';
    }
}

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modelo/v2/PunchEventIntegrityService.php';

const VERIFY_EXIT_OK = 0;
const VERIFY_EXIT_FINDINGS = 10;
const VERIFY_EXIT_CONFIGURATION = 20;
const VERIFY_EXIT_SQL = 30;
const VERIFY_EXIT_INCOMPLETE = 40;

function verifyRawPunchKeyRing(): array
{
    $raw = getenv('RAW_PUNCH_KEY_RING');
    if ($raw === false || trim($raw) === '') {
        return ['status' => 'NOT_CONFIGURED', 'key_ring' => []];
    }

    try {
        $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['status' => 'INVALID', 'key_ring' => []];
    }
    if (!$decoded instanceof stdClass) {
        return ['status' => 'INVALID', 'key_ring' => []];
    }

    $keyRing = [];
    foreach ($decoded as $keyId => $secret) {
        if (!is_string($keyId) || trim($keyId) === '' || !is_string($secret) || $secret === '') {
            return ['status' => 'INVALID', 'key_ring' => []];
        }
        $keyRing[$keyId] = $secret;
    }
    if ($keyRing === []) {
        return ['status' => 'INVALID', 'key_ring' => []];
    }
    return ['status' => 'AVAILABLE', 'key_ring' => $keyRing];
}

function verifyRawPunchProfile(string $profile): array
{
    return match ($profile) {
        'preprod' => ['database' => 'bd_admongas_v2_preprod', 'account' => 'checador_motor_preprod'],
        'isolated-test' => ['database' => 'aud_a01_verify_fixture', 'account' => 'jlverify_test'],
        default => throw new InvalidArgumentException('PROFILE_INVALID'),
    };
}

function verifyRawPunchOutput(array $report): void
{
    foreach ([
        'VERIFICATION_TIMESTAMP_UTC', 'SNAPSHOT_SCOPE', 'DATABASE_NAME', 'DATABASE_ACCOUNT',
        'TRANSACTION_READ_ONLY', 'TOTAL_RAW_PUNCHES', 'EVALUATED_RAW_PUNCHES', 'VALID', 'INVALID',
        'UNVERIFIABLE', 'LEGACY_UNSEALED', 'COUNTS_RECONCILED', 'INTEGRITY_VERSION_COUNTS',
        'KEY_REFERENCE_COUNTS', 'HISTORICAL_KEY_REFERENCES_AVAILABLE',
        'HISTORICAL_KEY_REFERENCES_MISSING', 'KEYRING_STATUS',
        'CLI_MANDATORY_INTEGRITY_CONFIGURATION', 'DATABASE_WRITES', 'VERIFICATION_RESULT'
    ] as $field) {
        $value = $report[$field] ?? null;
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } elseif (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif ($value === null) {
            $value = 'UNAVAILABLE';
        }
        fwrite(STDOUT, $field . ': ' . $value . PHP_EOL);
    }
}

function verifyRawPunchCounts(array $counts): int
{
    return array_sum($counts);
}

function runRawPunchIntegrityVerification(array $argv): int
{
    $report = [
        'VERIFICATION_TIMESTAMP_UTC' => gmdate('Y-m-d\TH:i:s\Z'),
        'SNAPSHOT_SCOPE' => 'FULL_TABLE_AT_CONSISTENT_SNAPSHOT',
        'DATABASE_NAME' => null,
        'DATABASE_ACCOUNT' => null,
        'TRANSACTION_READ_ONLY' => null,
        'TOTAL_RAW_PUNCHES' => null,
        'EVALUATED_RAW_PUNCHES' => 0,
        'VALID' => 0,
        'INVALID' => 0,
        'UNVERIFIABLE' => 0,
        'LEGACY_UNSEALED' => 0,
        'COUNTS_RECONCILED' => false,
        'INTEGRITY_VERSION_COUNTS' => [],
        'KEY_REFERENCE_COUNTS' => [],
        'HISTORICAL_KEY_REFERENCES_AVAILABLE' => [],
        'HISTORICAL_KEY_REFERENCES_MISSING' => [],
        'KEYRING_STATUS' => 'NOT_EVALUATED',
        'CLI_MANDATORY_INTEGRITY_CONFIGURATION' => strtolower(trim((string)(getenv('RAW_PUNCH_INTEGRITY_MANDATORY') ?: ''))) === 'true',
        'DATABASE_WRITES' => null,
        'VERIFICATION_RESULT' => 'INCOMPLETE',
    ];
    $db = null;
    $connectionOpen = false;
    $transactionOpen = false;

    try {
        if (count($argv) !== 2 || !preg_match('/^--profile=(preprod|isolated-test)$/D', $argv[1], $match)) {
            throw new InvalidArgumentException('PROFILE_INVALID');
        }
        $profile = verifyRawPunchProfile($match[1]);
        $keyConfig = verifyRawPunchKeyRing();
        $report['KEYRING_STATUS'] = $keyConfig['status'];
        $keyRing = $keyConfig['key_ring'];
        $host = getenv('DB_HOST');
        $user = getenv('DB_USER');
        $password = getenv('DB_PASS');
        $database = getenv('DB_NAME');
        $portRaw = getenv('DB_PORT');
        $socketRaw = getenv('DB_SOCKET');
        $port = ($portRaw === false || trim($portRaw) === '') ? 3306 : filter_var($portRaw, FILTER_VALIDATE_INT);
        if (!is_string($host) || $host === '' || !is_string($user) || $user === '' ||
            $password === false || !is_string($database) || $database === '' ||
            $port === false || $port < 1 || $port > 65535) {
            throw new RuntimeException('DATABASE_CONFIGURATION_UNAVAILABLE');
        }

        mysqli_report(MYSQLI_REPORT_OFF);
        $socket = ($socketRaw === false || trim($socketRaw) === '') ? null : $socketRaw;
        $db = @new mysqli($host, $user, $password, $database, (int)$port, $socket);
        if ($db->connect_errno) {
            throw new RuntimeException('DATABASE_CONNECTION_FAILED');
        }
        $connectionOpen = true;
        if (!$db->set_charset('utf8mb4')) {
            throw new RuntimeException('DATABASE_CONNECTION_FAILED');
        }

        $identity = $db->query('SELECT DATABASE() AS db_name, CURRENT_USER() AS db_account, VERSION() AS server_version');
        if (!$identity) {
            throw new RuntimeException('DATABASE_IDENTITY_READ_FAILED');
        }
        $identityRow = $identity->fetch_assoc();
        $identity->free();
        $accountName = explode('@', (string)($identityRow['db_account'] ?? ''), 2)[0];
        $report['DATABASE_NAME'] = $identityRow['db_name'] ?? null;
        $report['DATABASE_ACCOUNT'] = ($identityRow['db_account'] ?? '') !== '' ? $identityRow['db_account'] : null;
        if (($identityRow['db_name'] ?? null) !== $profile['database'] || $database !== $profile['database'] || $accountName !== $profile['account']) {
            throw new RuntimeException('DATABASE_IDENTITY_NOT_AUTHORIZED');
        }
        $serverVersion = (string)$identityRow['server_version'];
        $versionSupported = version_compare($serverVersion, '10.11.0', '>=');
        if ($match[1] === 'preprod') {
            $versionSupported = preg_match('/^10\.11\./', $serverVersion) === 1;
        }
        if (!$versionSupported) {
            throw new RuntimeException('DATABASE_VERSION_UNSUPPORTED');
        }

        $engineResult = $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'op_rh_v2_marcaciones_crudas'");
        if (!$engineResult) {
            throw new RuntimeException('TABLE_METADATA_READ_FAILED');
        }
        $engineRow = $engineResult->fetch_assoc();
        $engineResult->free();
        if (($engineRow['ENGINE'] ?? null) !== 'InnoDB') {
            throw new RuntimeException('SNAPSHOT_ENGINE_UNSUPPORTED');
        }

        if (!$db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ')) {
            throw new RuntimeException('SNAPSHOT_SETUP_FAILED');
        }
        if (!$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) {
            throw new RuntimeException('SNAPSHOT_SETUP_FAILED');
        }
        $transactionOpen = true;
        $report['VERIFICATION_TIMESTAMP_UTC'] = gmdate('Y-m-d\TH:i:s\Z');
        $isolationResult = $db->query('SELECT @@tx_isolation AS isolation_level');
        if (!$isolationResult) {
            throw new RuntimeException('SNAPSHOT_VERIFICATION_FAILED');
        }
        $isolationRow = $isolationResult->fetch_assoc();
        $isolationResult->free();
        if (strtoupper((string)($isolationRow['isolation_level'] ?? '')) !== 'REPEATABLE-READ') {
            throw new RuntimeException('SNAPSHOT_VERIFICATION_FAILED');
        }
        // MariaDB confirms READ ONLY by accepting START TRANSACTION above; @@tx_read_only
        // reports the session default, not the mode of this explicit transaction.
        $report['TRANSACTION_READ_ONLY'] = true;
        $report['DATABASE_WRITES'] = 'NONE_CONFIRMED_BY_INNODB_READ_ONLY_TRANSACTION';

        $countResult = $db->query('SELECT COUNT(*) AS total FROM op_rh_v2_marcaciones_crudas');
        if (!$countResult) {
            throw new RuntimeException('RAW_TABLE_READ_FAILED');
        }
        $report['TOTAL_RAW_PUNCHES'] = (int)$countResult->fetch_assoc()['total'];
        $countResult->free();

        $statuses = [
            PunchEventIntegrityService::RESULT_VALID => 'VALID',
            PunchEventIntegrityService::RESULT_INVALID => 'INVALID',
            PunchEventIntegrityService::RESULT_UNVERIFIABLE => 'UNVERIFIABLE',
            PunchEventIntegrityService::RESULT_LEGACY_UNSEALED => 'LEGACY_UNSEALED',
        ];
        $versionCounts = [];
        $keyCounts = [];
        $seenKeys = [];
        $rowResult = $db->query('SELECT id, event_uuid, id_dispositivo, id_estacion_resuelta, referencia_externa_personal, id_personal_resuelto, source_timestamp_raw, source_timezone_reported, effective_timezone, timezone_fallback_applied, ocurrido_at_utc, recibido_at_utc, metodo_captura, external_event_id, secuencia_dispositivo, validation_flags, metadata_json, integrity_version, integrity_key_id, integrity_seal FROM op_rh_v2_marcaciones_crudas', MYSQLI_USE_RESULT);
        if (!$rowResult) {
            throw new RuntimeException('RAW_TABLE_READ_FAILED');
        }
        while (true) {
            $row = $rowResult->fetch_assoc();
            if ($row === null) {
                break;
            }
            if ($row === false) {
                throw new RuntimeException('RAW_TABLE_READ_FAILED');
            }
            $status = PunchEventIntegrityService::verify($row, $keyRing);
            if (!array_key_exists($status, $report)) {
                throw new RuntimeException('ROW_CLASSIFICATION_INVALID');
            }
            $report[$status]++;
            $report['EVALUATED_RAW_PUNCHES']++;
            $version = $row['integrity_version'] === null ? '<NULL>' : (string)$row['integrity_version'];
            $versionCounts[$version] = ($versionCounts[$version] ?? 0) + 1;
            $keyId = $row['integrity_key_id'] === null ? '<NULL>' : (string)$row['integrity_key_id'];
            $keyCounts[$keyId] = ($keyCounts[$keyId] ?? 0) + 1;
            if ($row['integrity_key_id'] !== null && $row['integrity_key_id'] !== '') {
                $seenKeys[(string)$row['integrity_key_id']] = true;
            }
        }
        $rowResult->free();
        if ($db->errno !== 0) {
            throw new RuntimeException('RAW_TABLE_READ_FAILED');
        }
        ksort($versionCounts, SORT_STRING);
        ksort($keyCounts, SORT_STRING);
        $report['INTEGRITY_VERSION_COUNTS'] = $versionCounts;
        $report['KEY_REFERENCE_COUNTS'] = $keyCounts;
        $available = [];
        $missing = [];
        foreach (array_keys($seenKeys) as $keyId) {
            if ($keyConfig['status'] === 'AVAILABLE' && array_key_exists($keyId, $keyRing)) {
                $available[] = $keyId;
            } else {
                $missing[] = $keyId;
            }
        }
        sort($available, SORT_STRING);
        sort($missing, SORT_STRING);
        $report['HISTORICAL_KEY_REFERENCES_AVAILABLE'] = $available;
        $report['HISTORICAL_KEY_REFERENCES_MISSING'] = $missing;
        if ($report['EVALUATED_RAW_PUNCHES'] !== $report['TOTAL_RAW_PUNCHES'] || verifyRawPunchCounts(array_intersect_key($report, $statuses)) !== $report['TOTAL_RAW_PUNCHES']) {
            throw new RuntimeException('COUNTS_NOT_RECONCILED');
        }
        $report['COUNTS_RECONCILED'] = true;
        if (!$db->query('COMMIT')) {
            throw new RuntimeException('SNAPSHOT_CLOSE_FAILED');
        }
        $transactionOpen = false;

        $configurationGood = $report['KEYRING_STATUS'] === 'AVAILABLE' &&
            $report['HISTORICAL_KEY_REFERENCES_MISSING'] === [] &&
            $report['CLI_MANDATORY_INTEGRITY_CONFIGURATION'];
        if (!$configurationGood) {
            $report['VERIFICATION_RESULT'] = 'CONFIGURATION_UNAVAILABLE_OR_INVALID';
            $code = VERIFY_EXIT_CONFIGURATION;
        } elseif ($report['INVALID'] > 0 || $report['UNVERIFIABLE'] > 0 || $report['LEGACY_UNSEALED'] > 0) {
            $report['VERIFICATION_RESULT'] = 'COMPLETE_WITH_FINDINGS';
            $code = VERIFY_EXIT_FINDINGS;
        } else {
            $report['VERIFICATION_RESULT'] = 'COMPLETE_ALL_VALID';
            $code = VERIFY_EXIT_OK;
        }
        verifyRawPunchOutput($report);
        return $code;
    } catch (InvalidArgumentException $e) {
        $report['VERIFICATION_RESULT'] = 'CONFIGURATION_INVALID';
        $report['KEYRING_STATUS'] = $report['KEYRING_STATUS'] ?? 'NOT_CONFIGURED';
        verifyRawPunchOutput($report);
        return VERIFY_EXIT_CONFIGURATION;
    } catch (Throwable $e) {
        if ($transactionOpen && $db instanceof mysqli) {
            @$db->query('ROLLBACK');
            $transactionOpen = false;
        }
        $message = $e->getMessage();
        $known = [
            'DATABASE_CONFIGURATION_UNAVAILABLE', 'DATABASE_CONNECTION_FAILED', 'DATABASE_IDENTITY_READ_FAILED',
            'DATABASE_IDENTITY_NOT_AUTHORIZED', 'DATABASE_VERSION_UNSUPPORTED', 'TABLE_METADATA_READ_FAILED',
            'SNAPSHOT_ENGINE_UNSUPPORTED', 'SNAPSHOT_SETUP_FAILED', 'SNAPSHOT_VERIFICATION_FAILED',
            'RAW_TABLE_READ_FAILED', 'ROW_CLASSIFICATION_INVALID', 'COUNTS_NOT_RECONCILED', 'SNAPSHOT_CLOSE_FAILED',
        ];
        $codeName = in_array($message, $known, true) ? $message : 'SQL_OR_VERIFICATION_ERROR';
        $report['VERIFICATION_RESULT'] = $codeName;
        $exit = str_starts_with($codeName, 'DATABASE_CONFIGURATION') || str_starts_with($codeName, 'DATABASE_IDENTITY') || str_starts_with($codeName, 'DATABASE_VERSION')
            ? VERIFY_EXIT_CONFIGURATION
            : (str_contains($codeName, 'SQL') || str_contains($codeName, 'DATABASE_CONNECTION') || str_contains($codeName, 'TABLE') || str_contains($codeName, 'RAW_TABLE')
                ? VERIFY_EXIT_SQL : VERIFY_EXIT_INCOMPLETE);
        verifyRawPunchOutput($report);
        return $exit;
    } finally {
        if ($connectionOpen && $db instanceof mysqli) {
            if ($transactionOpen) {
                @$db->query('ROLLBACK');
            }
            try {
                @$db->close();
            } catch (Throwable $ignored) {
            }
        }
    }
}

exit(runRawPunchIntegrityVerification($argv));

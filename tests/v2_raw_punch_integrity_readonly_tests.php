<?php
declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/PunchEventIntegrityService.php';

$passed = 0;
$failed = 0;
$dbHost = getenv('DB_HOST');
$dbUser = getenv('DB_USER');
$dbPass = getenv('DB_PASS');
$dbName = getenv('DB_NAME');
$dbSocket = getenv('DB_SOCKET');
if (!is_string($dbHost) || !is_string($dbUser) || !is_string($dbPass) || $dbName !== 'aud_a01_verify_fixture') {
    fwrite(STDERR, "TEST_FIXTURE_CONFIGURATION_INVALID\n");
    exit(2);
}

function testVerify(string $name, callable $test): void
{
    global $passed, $failed;
    try {
        $test();
        echo "PASS {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "FAIL {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function fixtureDb(): mysqli
{
    global $dbHost, $dbUser, $dbPass, $dbName, $dbSocket;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return new mysqli('localhost', $dbUser, $dbPass, $dbName, 0, $dbSocket ?: null);
}

function verifier(array $overrides = [], string $profile = 'isolated-test'): array
{
    $environment = getenv();
    $environment['DB_HOST'] = $GLOBALS['dbHost'];
    $environment['DB_SOCKET'] = $GLOBALS['dbSocket'];
    $environment['DB_USER'] = $GLOBALS['dbUser'];
    $environment['DB_PASS'] = $GLOBALS['dbPass'];
    $environment['DB_NAME'] = $GLOBALS['dbName'];
    $environment['DB_PORT'] = '3306';
    $environment['RAW_PUNCH_INTEGRITY_MANDATORY'] ??= 'true';
    foreach ($overrides as $key => $value) {
        $environment[$key] = $value;
    }
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../scripts/verify_raw_punch_integrity_readonly.php', '--profile=' . $profile],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        $environment
    );
    if (!is_resource($process)) {
        throw new RuntimeException('PROCESS_START_FAILED');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if (preg_match('/(?:SECRET|TEST_HMAC_KEY|SYNTHETIC_KEY_VALUE)/i', $stdout . $stderr)) {
        throw new RuntimeException('SECRET_MARKER_LEAKED');
    }
    $fields = [];
    foreach (preg_split('/\R/', trim($stdout)) as $line) {
        if (str_contains($line, ': ')) {
            [$key, $value] = explode(': ', $line, 2);
            $fields[$key] = $value;
        }
    }
    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'fields' => $fields];
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function resetFixture(): mysqli
{
    $db = fixtureDb();
    $db->query('DROP TABLE IF EXISTS op_rh_v2_marcaciones_crudas');
    $db->query("CREATE TABLE op_rh_v2_marcaciones_crudas (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        event_uuid VARCHAR(64) NOT NULL,
        id_dispositivo INT NOT NULL,
        id_estacion_resuelta INT NULL,
        referencia_externa_personal VARCHAR(64) NOT NULL,
        id_personal_resuelto INT NULL,
        source_timestamp_raw VARCHAR(64) NOT NULL,
        source_timezone_reported VARCHAR(50) NULL,
        effective_timezone VARCHAR(50) NULL,
        timezone_fallback_applied TINYINT(1) NOT NULL DEFAULT 0,
        ocurrido_at_utc DATETIME NULL,
        recibido_at_utc DATETIME NOT NULL,
        metodo_captura VARCHAR(32) NOT NULL,
        external_event_id VARCHAR(64) NULL,
        secuencia_dispositivo INT NULL,
        validation_flags TEXT NULL,
        metadata_json TEXT NULL,
        integrity_version VARCHAR(10) NULL,
        integrity_key_id VARCHAR(32) NULL,
        integrity_seal CHAR(64) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $db;
}

function fixtureEnvelope(string $uuid): array
{
    return [
        'event_uuid' => $uuid,
        'id_dispositivo' => 2,
        'id_estacion_resuelta' => 1,
        'referencia_externa_personal' => 'SYNTHETIC-WORKER',
        'id_personal_resuelto' => 9001,
        'source_timestamp_raw' => '2026-12-01T12:00:00Z',
        'source_timezone_reported' => 'UTC',
        'effective_timezone' => 'UTC',
        'timezone_fallback_applied' => 0,
        'ocurrido_at_utc' => '2026-12-01 12:00:00',
        'recibido_at_utc' => '2026-12-01 12:00:01',
        'metodo_captura' => 'BIOMETRIC',
        'external_event_id' => null,
        'secuencia_dispositivo' => 1,
        'validation_flags' => '[]',
        'metadata_json' => null,
    ];
}

function insertSealed(mysqli $db, string $uuid, string $keyId = 'synthetic-k1', string $secret = 'SYNTHETIC_KEY_VALUE'): void
{
    $row = fixtureEnvelope($uuid);
    $seal = PunchEventIntegrityService::seal($row, $keyId, $secret);
    $sql = 'INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,validation_flags,metadata_json,integrity_version,integrity_key_id,integrity_seal) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
    $stmt = $db->prepare($sql);
    $version = 'v1';
    $stmt->bind_param('siisisssissssisssss', $row['event_uuid'], $row['id_dispositivo'], $row['id_estacion_resuelta'], $row['referencia_externa_personal'], $row['id_personal_resuelto'], $row['source_timestamp_raw'], $row['source_timezone_reported'], $row['effective_timezone'], $row['timezone_fallback_applied'], $row['ocurrido_at_utc'], $row['recibido_at_utc'], $row['metodo_captura'], $row['external_event_id'], $row['secuencia_dispositivo'], $row['validation_flags'], $row['metadata_json'], $version, $keyId, $seal['integrity_seal']);
    $stmt->execute();
    $stmt->close();
}

$syntheticRing = json_encode(['synthetic-k1' => 'SYNTHETIC_KEY_VALUE'], JSON_THROW_ON_ERROR);
$db = resetFixture();
$db->close();

testVerify('valid seal uses existing verifier and read-only snapshot', function () use ($syntheticRing) {
    $db = fixtureDb(); insertSealed($db, 'synthetic-valid-1'); $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing]);
    expect($result['exit'] === 0, 'EXIT_NOT_OK ' . json_encode($result, JSON_UNESCAPED_SLASHES));
    expect(($result['fields']['VALID'] ?? '') === '1' && ($result['fields']['COUNTS_RECONCILED'] ?? '') === 'true', 'VALID_OR_COUNTS_MISMATCH');
    expect(($result['fields']['TRANSACTION_READ_ONLY'] ?? '') === 'true', 'TRANSACTION_NOT_READ_ONLY');
    expect(str_contains($result['stdout'], 'DATABASE_WRITES: NONE_CONFIRMED_BY_INNODB_READ_ONLY_TRANSACTION'), 'WRITE_EVIDENCE_MISSING');
    expect(str_contains($result['fields']['HISTORICAL_KEY_REFERENCES_AVAILABLE'] ?? '', 'synthetic-k1'), 'AVAILABLE_HISTORICAL_KEY_NOT_REPORTED');
    $db = fixtureDb();
    $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $blocked = false;
        try {
            $db->query("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,referencia_externa_personal,source_timestamp_raw,recibido_at_utc,metodo_captura) VALUES ('synthetic-readonly-probe',2,'SYNTHETIC-WORKER','probe','2026-12-01 12:00:00','BIOMETRIC')");
        } catch (mysqli_sql_exception $e) {
            $blocked = true;
        }
        expect($blocked, 'READ_ONLY_TRANSACTION_ALLOWED_INSERT');
    } finally {
        $db->rollback();
        $db->close();
    }
});

testVerify('invalid seal is a finding', function () use ($syntheticRing) {
    $db = resetFixture(); insertSealed($db, 'synthetic-invalid-1'); $db->query("UPDATE op_rh_v2_marcaciones_crudas SET source_timestamp_raw='tampered' WHERE event_uuid='synthetic-invalid-1'"); $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing]);
    expect($result['exit'] === 10 && ($result['fields']['INVALID'] ?? '') === '1', 'INVALID_SEAL_NOT_FOUND');
});

testVerify('unknown historical key is unverifiable and reported missing', function () use ($syntheticRing) {
    $db = resetFixture(); insertSealed($db, 'synthetic-unknown-key', 'synthetic-old-key', 'ANOTHER_SYNTHETIC_KEY'); $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing]);
    expect($result['exit'] === 20 && ($result['fields']['UNVERIFIABLE'] ?? '') === '1', 'UNKNOWN_KEY_CLASSIFICATION');
    expect(str_contains($result['fields']['HISTORICAL_KEY_REFERENCES_MISSING'] ?? '', 'synthetic-old-key'), 'MISSING_KEY_NOT_REPORTED');
});

testVerify('missing and invalid KeyRing fail closed', function () {
    $db = resetFixture(); insertSealed($db, 'synthetic-no-ring'); $db->close();
    $missing = verifier(['RAW_PUNCH_KEY_RING' => '']);
    $invalid = verifier(['RAW_PUNCH_KEY_RING' => '{bad-json']);
    expect($missing['exit'] === 20 && ($missing['fields']['KEYRING_STATUS'] ?? '') === 'NOT_CONFIGURED', 'MISSING_RING_NOT_REJECTED');
    expect($invalid['exit'] === 20 && ($invalid['fields']['KEYRING_STATUS'] ?? '') === 'INVALID', 'INVALID_RING_NOT_REJECTED');
});

testVerify('legacy and incomplete integrity metadata remain distinct', function () use ($syntheticRing) {
    $db = resetFixture();
    $db->query("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,referencia_externa_personal,source_timestamp_raw,recibido_at_utc,metodo_captura) VALUES ('synthetic-legacy',2,'SYNTHETIC-WORKER','legacy','2026-12-01 12:00:00','BIOMETRIC')");
    $db->query("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,referencia_externa_personal,source_timestamp_raw,recibido_at_utc,metodo_captura,integrity_version,integrity_key_id,integrity_seal) VALUES ('synthetic-partial',2,'SYNTHETIC-WORKER','partial','2026-12-01 12:00:00','BIOMETRIC','v1',NULL,'abc')");
    $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing]);
    expect($result['exit'] === 10 && ($result['fields']['LEGACY_UNSEALED'] ?? '') === '1' && ($result['fields']['UNVERIFIABLE'] ?? '') === '1', 'METADATA_CLASSIFICATION');
});

testVerify('empty table reconciles successfully', function () use ($syntheticRing) {
    $db = resetFixture(); $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing]);
    expect($result['exit'] === 0 && ($result['fields']['TOTAL_RAW_PUNCHES'] ?? '') === '0' && ($result['fields']['COUNTS_RECONCILED'] ?? '') === 'true', 'EMPTY_TABLE_RESULT');
});

testVerify('connection failure has SQL exit code and no exception detail', function () use ($syntheticRing) {
    $db = resetFixture(); $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing, 'DB_SOCKET' => '/tmp/aud-a01-socket-does-not-exist.sock']);
    expect($result['exit'] === 30 && str_contains($result['stdout'], 'DATABASE_CONNECTION_FAILED'), 'CONNECTION_ERROR_NOT_CLASSIFIED ' . json_encode($result, JSON_UNESCAPED_SLASHES));
});

testVerify('unauthorized SQL identity and wrong database are rejected', function () use ($syntheticRing) {
    $db = resetFixture();
    $db->close();
    $badIdentity = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing, 'DB_USER' => 'jlverify_other']);
    $badDatabase = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing, 'DB_NAME' => 'aud_a01_verify_wrong']);
    expect($badIdentity['exit'] === 20 && str_contains($badIdentity['stdout'], 'DATABASE_IDENTITY_NOT_AUTHORIZED'), 'IDENTITY_GUARD_FAILED ' . json_encode($badIdentity, JSON_UNESCAPED_SLASHES));
    expect($badDatabase['exit'] === 20 && str_contains($badDatabase['stdout'], 'DATABASE_IDENTITY_NOT_AUTHORIZED'), 'DATABASE_GUARD_FAILED ' . json_encode($badDatabase, JSON_UNESCAPED_SLASHES));
});

testVerify('traversal SQL error is incomplete and sanitized', function () use ($syntheticRing) {
    $db = resetFixture();
    $db->query('DROP TABLE op_rh_v2_marcaciones_crudas');
    $db->query('CREATE TABLE op_rh_v2_marcaciones_crudas (id INT PRIMARY KEY) ENGINE=InnoDB');
    $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing]);
    expect($result['exit'] === 30 && str_contains($result['stdout'], 'RAW_TABLE_READ_FAILED'), 'TRAVERSAL_ERROR_NOT_CLASSIFIED');
    $db = resetFixture(); $db->close();
});

testVerify('unsupported storage engine returns incomplete exit code', function () use ($syntheticRing) {
    $db = resetFixture();
    $db->query('ALTER TABLE op_rh_v2_marcaciones_crudas ENGINE=MyISAM');
    $db->close();
    $result = verifier(['RAW_PUNCH_KEY_RING' => $syntheticRing]);
    expect($result['exit'] === 40 && str_contains($result['stdout'], 'SNAPSHOT_ENGINE_UNSUPPORTED'), 'INCOMPLETE_EXIT_NOT_REPORTED');
    $db = resetFixture(); $db->close();
});

testVerify('HTTP request is rejected before database access', function () {
    $port = random_int(18000, 24000);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', __DIR__ . '/../scripts'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__));
    if (!is_resource($server)) throw new RuntimeException('HTTP_SERVER_START_FAILED');
    fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
    try {
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.05);
            if (is_resource($socket)) { fclose($socket); $ready = true; break; }
            usleep(20000);
        }
        expect($ready, 'HTTP_SERVER_NOT_READY');
        $response = @file_get_contents('http://127.0.0.1:' . $port . '/verify_raw_punch_integrity_readonly.php');
        $headers = $http_response_header ?? [];
        expect($response === '' || $response === false, 'HTTP_BODY_NOT_EMPTY');
        expect(isset($headers[0]) && str_contains($headers[0], '404'), 'HTTP_GUARD_NOT_404');
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
});

testVerify('snapshot count remains stable across concurrent insert', function () use ($syntheticRing) {
    $db = resetFixture();
    $insert = $db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,validation_flags,metadata_json,integrity_version,integrity_key_id,integrity_seal) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    $row = fixtureEnvelope('synthetic-bulk-0');
    $keyId = 'synthetic-k1'; $version = 'v1'; $secret = 'SYNTHETIC_KEY_VALUE'; $null = null; $fallback = 0;
    $types = 'siisisssissssisssss';
    $values = [];
    for ($i = 0; $i < 12000; $i++) {
        $row['event_uuid'] = 'synthetic-bulk-' . $i;
        $seal = PunchEventIntegrityService::seal($row, $keyId, $secret)['integrity_seal'];
        $values = [$row['event_uuid'],2,1,'SYNTHETIC-WORKER',9001,'2026-12-01T12:00:00Z','UTC','UTC',$fallback,'2026-12-01 12:00:00','2026-12-01 12:00:01','BIOMETRIC',$null,1,'[]',$null,$version,$keyId,$seal];
        $insert->bind_param($types, ...$values);
        $insert->execute();
    }
    $insert->close();
    $initialCount = 12000;
    $db->close();
    $environment = getenv();
    $environment += ['RAW_PUNCH_KEY_RING' => $syntheticRing, 'RAW_PUNCH_INTEGRITY_MANDATORY' => 'true'];
    $environment['DB_HOST'] = $GLOBALS['dbHost']; $environment['DB_USER'] = $GLOBALS['dbUser']; $environment['DB_PASS'] = $GLOBALS['dbPass']; $environment['DB_NAME'] = $GLOBALS['dbName']; $environment['DB_PORT'] = '3306';
    $process = proc_open([PHP_BINARY, __DIR__ . '/../scripts/verify_raw_punch_integrity_readonly.php', '--profile=isolated-test'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) throw new RuntimeException('PROCESS_START_FAILED');
    fclose($pipes[0]);
    $monitor = new mysqli('localhost', 'root', '', '', 0, $GLOBALS['dbSocket']);
    $detected = false;
    for ($i = 0; $i < 500; $i++) {
        $processes = $monitor->query('SHOW FULL PROCESSLIST');
        while ($proc = $processes->fetch_assoc()) {
            if (str_contains((string)($proc['Info'] ?? ''), 'SELECT COUNT(*) AS total FROM op_rh_v2_marcaciones_crudas')) { $detected = true; break 2; }
            if (str_contains((string)($proc['Info'] ?? ''), 'SELECT id, event_uuid, id_dispositivo')) { $detected = true; break 2; }
        }
        usleep(10000);
    }
    expect($detected, 'SNAPSHOT_QUERY_NOT_OBSERVED');
    $writer = fixtureDb();
    insertSealed($writer, 'synthetic-concurrent-insert');
    $writer->close();
    $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process); $monitor->close();
    $fields = [];
    foreach (preg_split('/\R/', trim($stdout)) as $line) if (str_contains($line, ': ')) { [$k,$v]=explode(': ',$line,2); $fields[$k]=$v; }
    expect($exit === 0 && ($fields['TOTAL_RAW_PUNCHES'] ?? '') === (string)$initialCount, 'SNAPSHOT_TOTAL_CHANGED');
    expect(($fields['EVALUATED_RAW_PUNCHES'] ?? '') === (string)$initialCount && ($fields['COUNTS_RECONCILED'] ?? '') === 'true', 'SNAPSHOT_EVALUATION_MISMATCH');
    expect(!str_contains($stdout . $stderr, 'SYNTHETIC_KEY_VALUE'), 'SECRET_OUTPUT');
    $check = fixtureDb(); $after = (int)$check->query('SELECT COUNT(*) AS c FROM op_rh_v2_marcaciones_crudas')->fetch_assoc()['c']; $check->close();
    expect($after === $initialCount + 1, 'CONCURRENT_INSERT_NOT_PRESERVED');
});

testVerify('connection loss during row traversal is incomplete and sanitized', function () use ($syntheticRing) {
    $environment = getenv();
    $environment['RAW_PUNCH_KEY_RING'] = $syntheticRing;
    $environment['RAW_PUNCH_INTEGRITY_MANDATORY'] = 'true';
    $environment['DB_HOST'] = $GLOBALS['dbHost']; $environment['DB_SOCKET'] = $GLOBALS['dbSocket'];
    $environment['DB_USER'] = $GLOBALS['dbUser']; $environment['DB_PASS'] = $GLOBALS['dbPass'];
    $environment['DB_NAME'] = $GLOBALS['dbName']; $environment['DB_PORT'] = '3306';
    $process = proc_open([PHP_BINARY, __DIR__ . '/../scripts/verify_raw_punch_integrity_readonly.php', '--profile=isolated-test'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) throw new RuntimeException('PROCESS_START_FAILED');
    fclose($pipes[0]);
    $monitor = new mysqli('localhost', 'root', '', '', 0, $GLOBALS['dbSocket']);
    $killed = false;
    for ($i = 0; $i < 500; $i++) {
        $processes = $monitor->query('SHOW FULL PROCESSLIST');
        while ($proc = $processes->fetch_assoc()) {
            if (str_contains((string)($proc['Info'] ?? ''), 'SELECT id, event_uuid, id_dispositivo')) {
                $monitor->query('KILL ' . (int)$proc['Id']);
                $killed = true;
                break 2;
            }
        }
        usleep(10000);
    }
    $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process); $monitor->close();
    expect($killed, 'TRAVERSAL_QUERY_NOT_OBSERVED');
    expect($exit === 30 && str_contains($stdout, 'RAW_TABLE_READ_FAILED'), 'TRAVERSAL_CONNECTION_LOSS_NOT_DETECTED');
    expect(!str_contains($stdout . $stderr, 'SYNTHETIC_KEY_VALUE'), 'SECRET_OUTPUT');
});

echo "RESULT: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

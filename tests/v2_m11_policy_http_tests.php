<?php

declare(strict_types=1);

require_once __DIR__ . '/test_mariadb_isolation_guard.php';
require_once __DIR__ . '/../modelo/v2/AttendancePolicyAuthorizationService.php';

$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
$db = new mysqli('localhost', (string) getenv('DB_USER'), (string) getenv('DB_PASS'), (string) getenv('DB_NAME'), (int) getenv('DB_PORT'), $socket);
$identity = TestMariaDbIsolationGuard::assertConnection($db, $socket);
$failures = [];
$assertions = 0;
$assert = static function (bool $condition, string $name) use (&$failures, &$assertions): void {
    $assertions++;
    if (!$condition) $failures[] = $name;
    echo ($condition ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
};

echo 'T11_DB_IDENTITY ' . json_encode($identity, JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'T11_MARIADB_VERSION ' . $db->query('SELECT VERSION() version')->fetch_assoc()['version'] . PHP_EOL;

$physicalA = 991101;
$physicalB = 991102;
$numlistaA = 998101;
$numlistaB = 998102;
$managerA = 991201;
$managerB = 991202;
$noPermissionActor = 991203;
$db->query("INSERT INTO tb_estaciones(id,numlista,nombre,estatus) VALUES($physicalA,$numlistaA,'T11 Station A',0),($physicalB,$numlistaB,'T11 Station B',0)");
$db->query("INSERT INTO op_rh_localidades(numlista,localidad) VALUES($numlistaA,'T11 Workplace A'),($numlistaB,'T11 Workplace B')");
$localityRows = $db->query("SELECT id,numlista FROM op_rh_localidades WHERE numlista IN ($numlistaA,$numlistaB) ORDER BY numlista")->fetch_all(MYSQLI_ASSOC);
if (count($localityRows) !== 2) throw new RuntimeException('T11_FIXTURE_LOCALITY_MAP_INVALID');
$localityA = (int) $localityRows[0]['id'];
$localityB = (int) $localityRows[1]['id'];
$timezone = 'UTC';
$from = '2020-01-01';
$tzStmt = $db->prepare('INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,?)');
foreach ([$localityA, $localityB] as $localityId) {
    $tzStmt->bind_param('iss', $localityId, $timezone, $from);
    $tzStmt->execute();
}
$tzStmt->close();

$users = [
    [$managerA, 't11_policy_manager_a', $physicalA, 6],
    [$managerB, 't11_policy_manager_b', $physicalB, 6],
    [$noPermissionActor, 't11_policy_no_edit', $physicalA, 6],
];
$userStmt = $db->prepare('INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(?,?,?,?,0)');
foreach ($users as [$userId, $username, $home, $position]) {
    $userStmt->bind_param('isii', $userId, $username, $home, $position);
    $userStmt->execute();
}
$userStmt->close();
$scopeJson = json_encode([$physicalA, $physicalB], JSON_THROW_ON_ERROR);
$moduleStmt = $db->prepare("INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('biometricos','stations_only',?,'localidades',0,1)");
$moduleStmt->bind_param('s', $scopeJson);
$moduleStmt->execute();
$moduleStmt->close();

$grantStmt = $db->prepare("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task) VALUES(?,'USER',?,1,1,'synthetic T11 HTTP policy test','T11_M11_POLICY_HTTP')");
foreach ([$managerA, $managerB] as $userId) {
    foreach (['checador.configuracion.retardo_incidencias.editar', 'checador.configuracion.leer'] as $permission) {
        $grantStmt->bind_param('si', $permission, $userId);
        $grantStmt->execute();
    }
}
$grantStmt->close();
$denyPermission = 'checador.configuracion.retardo_incidencias.editar';
$denyStmt = $db->prepare("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task) VALUES(?,'USER',?,0,1,'synthetic explicit permission denial','T11_M11_POLICY_HTTP')");
$denyStmt->bind_param('si', $denyPermission, $noPermissionActor);
$denyStmt->execute();
$denyStmt->close();

$insertPolicy = static function (mysqli $db, int $workplace, int $version, int $tolerance, int $deadline, ?int $threshold, int $actor, string $idem): void {
    $date = '2020-01-01';
    $timezone = 'UTC';
    $source = 'TEST';
    $stmt = $db->prepare('INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,actor_portal_user_id,source,idempotency_key) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $stmt->bind_param('iissiiiiss', $workplace, $version, $date, $timezone, $tolerance, $deadline, $threshold, $actor, $source, $idem);
    $stmt->execute();
    $stmt->close();
};
$insertPolicy($db, $localityA, 1, 20, 5, 60, $managerA, 't11-historical-a');
$insertPolicy($db, $localityB, 1, 7, 2, 45, $managerB, 't11-historical-b');
$historicalBefore = $db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,actor_portal_user_id,source,idempotency_key,created_at_utc FROM op_rh_v2_attendance_policy_versions WHERE policy_version=1 ORDER BY workplace_id")->fetch_all(MYSQLI_ASSOC);
$assert(count($historicalBefore) === 2 && (int)$historicalBefore[0]['possible_absence_threshold_minutes'] === 60 && (int)$historicalBefore[1]['possible_absence_threshold_minutes'] === 45, 'fixture has distinct station policy snapshots');
$directAuth = AttendancePolicyAuthorizationService::authorize($db, ['valid' => true, 'user_id' => $managerA, 'id_gas' => $physicalA, 'id_puesto' => 6], AttendancePolicyAuthorizationService::EDIT);
echo 'T11_FIXTURE_AUTHORIZATION ' . json_encode(['success' => $directAuth['success'] ?? false, 'status' => $directAuth['status'] ?? null, 'authorized_workplaces' => $directAuth['authorized_workplaces'] ?? []], JSON_UNESCAPED_SLASHES) . PHP_EOL;

$baseUrl = rtrim((string) getenv('CHECADOR_TEST_HTTP_BASE'), '/');
$secret = (string) getenv('JWT_SECRET');
$jwt = static function (int $userId) use ($secret): string {
    $b64 = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $body = $b64(json_encode(['iss' => 'portal3_auth', 'sub' => $userId, 'type' => 'access', 'exp' => time() + 3600], JSON_THROW_ON_ERROR));
    return $head . '.' . $body . '.' . $b64(hash_hmac('sha256', $head . '.' . $body, $secret, true));
};
$request = static function (string $method, string $uri, ?array $body, ?string $token, ?string $idempotency = null) use ($baseUrl): array {
    $headers = ['Accept: application/json'];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    if ($idempotency !== null) $headers[] = 'Idempotency-Key: ' . $idempotency;
    $options = ['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 8]];
    if ($body !== null) $options['http']['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    $raw = file_get_contents($baseUrl . $uri, false, stream_context_create($options));
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) $status = (int)$match[1];
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($decoded) ? $decoded : null, 'raw' => $raw];
};
$policyUri = '/api/v2/attendance-policies';
$effectiveA = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 days')->format('Y-m-d');
$effectiveB = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+4 days')->format('Y-m-d');
$tokenA = $jwt($managerA);
$tokenB = $jwt($managerB);
$tokenDenied = $jwt($noPermissionActor);

$bodyA = ['workplace_id' => $localityA, 'effective_from_local_date' => $effectiveA, 'retardo_tolerance_minutes' => 20, 'incidence_deadline_days' => 5, 'possible_absence_threshold_minutes' => 60];
$bodyB = ['workplace_id' => $localityB, 'effective_from_local_date' => $effectiveA, 'retardo_tolerance_minutes' => 7, 'incidence_deadline_days' => 2, 'possible_absence_threshold_minutes' => 45];
$createA = $request('POST', $policyUri, $bodyA, $tokenA, 't11-station-a-v2');
$createB = $request('POST', $policyUri, $bodyB, $tokenB, 't11-station-b-v2');
echo 'T11_CREATE_HTTP ' . json_encode(['A' => ['status' => $createA['status'], 'body' => $createA['json']], 'B' => ['status' => $createB['status'], 'body' => $createB['json']], 'locality_ids' => [$localityA, $localityB]], JSON_UNESCAPED_SLASHES) . PHP_EOL;
$assert($createA['status'] === 201 && (int)($createA['json']['data']['policy_version'] ?? 0) === 2 && ($createA['json']['data']['effective_from_local_date'] ?? '') === $effectiveA && (int)($createA['json']['data']['retardo_tolerance_minutes'] ?? -1) === 20 && (int)($createA['json']['data']['incidence_deadline_days'] ?? -1) === 5 && ($createA['json']['data']['possible_absence_threshold_minutes'] ?? null) === 60, 'HTTP JWT + M11 edit + station A write returns exact prospective version 2 values');
$assert($createB['status'] === 201 && (int)($createB['json']['data']['policy_version'] ?? 0) === 2 && ($createB['json']['data']['effective_from_local_date'] ?? '') === $effectiveA && (int)($createB['json']['data']['retardo_tolerance_minutes'] ?? -1) === 7 && (int)($createB['json']['data']['incidence_deadline_days'] ?? -1) === 2 && ($createB['json']['data']['possible_absence_threshold_minutes'] ?? null) === 45, 'HTTP JWT + M11 edit + station B write returns exact prospective version 2 values');
$sqlA = $db->query("SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityA AND policy_version=2")->fetch_assoc();
$sqlB = $db->query("SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityB AND policy_version=2")->fetch_assoc();
$assert($sqlA !== null && $sqlA['effective_from_local_date'] === $effectiveA && $sqlA['timezone_id'] === 'UTC' && (int)$sqlA['retardo_tolerance_minutes'] === 20 && (int)$sqlA['incidence_deadline_days'] === 5 && (int)$sqlA['possible_absence_threshold_minutes'] === 60, 'SQL readback confirms exact station A policy values');
$assert($sqlB !== null && $sqlB['effective_from_local_date'] === $effectiveA && $sqlB['timezone_id'] === 'UTC' && (int)$sqlB['retardo_tolerance_minutes'] === 7 && (int)$sqlB['incidence_deadline_days'] === 2 && (int)$sqlB['possible_absence_threshold_minutes'] === 45, 'SQL readback confirms exact station B policy values independently');

$readAOld = $request('GET', $policyUri . '?workplace_id=' . $localityA . '&effective_date=' . rawurlencode('2026-12-04'), null, $tokenA);
$readANew = $request('GET', $policyUri . '?workplace_id=' . $localityA . '&effective_date=' . rawurlencode($effectiveA), null, $tokenA);
$readBNew = $request('GET', $policyUri . '?workplace_id=' . $localityB . '&effective_date=' . rawurlencode($effectiveA), null, $tokenB);
$assert($readAOld['status'] === 200 && (int)($readAOld['json']['data']['policy']['policy_version'] ?? 0) === 1, 'HTTP effective-date lookup before prospective version selects historical version 1');
$assert($readANew['status'] === 200 && (int)($readANew['json']['data']['policy']['policy_version'] ?? 0) === 2 && (int)($readANew['json']['data']['policy']['possible_absence_threshold_minutes'] ?? -1) === 60, 'HTTP readback selects station A version 2 and threshold 60');
$assert($readBNew['status'] === 200 && (int)($readBNew['json']['data']['policy']['policy_version'] ?? 0) === 2 && (int)($readBNew['json']['data']['policy']['possible_absence_threshold_minutes'] ?? -1) === 45, 'HTTP readback selects station B version 2 and threshold 45');

$replayA = $request('POST', $policyUri, $bodyA, $tokenA, 't11-station-a-v2');
$replayB = $request('POST', $policyUri, $bodyB, $tokenB, 't11-station-b-v2');
$assert($replayA['status'] === 200 && ($replayA['json']['data']['idempotent_replay'] ?? false) === true, 'station A request idempotent replay');
$assert($replayB['status'] === 200 && ($replayB['json']['data']['idempotent_replay'] ?? false) === true, 'station B request idempotent replay');

$versionCountBeforeRejects = (int)$db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'];
$invalidThresholdResponses = [];
foreach ([20, 19] as $badThreshold) {
    $badBody = ['workplace_id' => $localityA, 'effective_from_local_date' => $effectiveB, 'retardo_tolerance_minutes' => 20, 'incidence_deadline_days' => 5, 'possible_absence_threshold_minutes' => $badThreshold];
    $response = $request('POST', $policyUri, $badBody, $tokenA, 't11-invalid-threshold-' . $badThreshold);
    $invalidThresholdResponses[] = ['threshold' => $badThreshold, 'status' => $response['status'], 'code' => $response['json']['error']['code'] ?? null];
    $assert($response['status'] === 400 && ($response['json']['error']['code'] ?? '') === 'INVALID_PAYLOAD', 'HTTP rejects threshold ' . $badThreshold . ' (must exceed tolerance)');
}
$invalidBody = ['workplace_id' => $localityA, 'effective_from_local_date' => $effectiveB, 'retardo_tolerance_minutes' => 20, 'incidence_deadline_days' => 5, 'possible_absence_threshold_minutes' => '60.0'];
$invalidParam = $request('POST', $policyUri, $invalidBody, $tokenA, 't11-invalid-threshold-format');
$invalidThresholdResponses[] = ['threshold' => '60.0', 'status' => $invalidParam['status'], 'code' => $invalidParam['json']['error']['code'] ?? null];
$assert($invalidParam['status'] === 400, 'HTTP rejects non-integer threshold');

$retroBody = ['workplace_id' => $localityA, 'effective_from_local_date' => '2020-01-01', 'retardo_tolerance_minutes' => 21, 'incidence_deadline_days' => 6, 'possible_absence_threshold_minutes' => 61];
$retro = $request('POST', $policyUri, $retroBody, $tokenA, 't11-retroactive');
$assert($retro['status'] === 422 && ($retro['json']['error']['code'] ?? '') === 'POLICY_MUST_BE_PROSPECTIVE', 'HTTP rejects retroactive effective date');

$deniedBody = ['workplace_id' => $localityA, 'effective_from_local_date' => $effectiveB, 'retardo_tolerance_minutes' => 20, 'incidence_deadline_days' => 5, 'possible_absence_threshold_minutes' => 60];
$denied = $request('POST', $policyUri, $deniedBody, $tokenDenied, 't11-no-permission');
$assert($denied['status'] === 403 && ($denied['json']['error']['code'] ?? '') === 'FUNCTION_PERMISSION_DENIED', 'authenticated user without M11 edit permission rejected');
$outOfScope = $request('POST', $policyUri, ['workplace_id' => $localityB, 'effective_from_local_date' => $effectiveB, 'retardo_tolerance_minutes' => 8, 'incidence_deadline_days' => 3, 'possible_absence_threshold_minutes' => 46], $tokenA, 't11-out-of-scope');
$assert($outOfScope['status'] === 403 && ($outOfScope['json']['error']['code'] ?? '') === 'STATION_SCOPE_DENIED', 'manager A cannot edit station B');

$legacyBody = ['workplace_id' => $localityB, 'effective_from_local_date' => $effectiveB, 'retardo_tolerance_minutes' => 8, 'incidence_deadline_days' => 3];
$legacyCreate = $request('POST', $policyUri, $legacyBody, $tokenB, 't11-legacy-client-omits-threshold');
$readBLater = $request('GET', $policyUri . '?workplace_id=' . $localityB . '&effective_date=' . rawurlencode($effectiveB), null, $tokenB);
$assert($readBLater['status'] === 200 && (int)($readBLater['json']['data']['policy']['policy_version'] ?? 0) === 3 && (int)($readBLater['json']['data']['policy']['possible_absence_threshold_minutes'] ?? -1) === 45, 'HTTP effective-date lookup selects the subsequent omitted-field version');
$legacyValue = $legacyCreate['json']['data']['possible_absence_threshold_minutes'] ?? null;
$assert($legacyCreate['status'] === 201 && $legacyValue === 45, 'legacy client omission carries forward station B threshold without global default');
$legacyReplay = $request('POST', $policyUri, $legacyBody, $tokenB, 't11-legacy-client-omits-threshold');
$assert($legacyReplay['status'] === 200 && ($legacyReplay['json']['data']['idempotent_replay'] ?? false) === true && ($legacyReplay['json']['data']['possible_absence_threshold_minutes'] ?? null) === 45, 'omitted-threshold idempotency replay preserves inherited station value');
$legacySql = $db->query("SELECT possible_absence_threshold_minutes FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityB AND policy_version=3")->fetch_assoc();
$assert($legacySql !== null && (int)$legacySql['possible_absence_threshold_minutes'] === 45, 'omitted HTTP field persists prior station value in SQL');
$countAfterLegacy = (int)$db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'];
$incompatibleLegacy = $request('POST', $policyUri, ['workplace_id' => $localityB, 'effective_from_local_date' => (new DateTimeImmutable($effectiveB))->modify('+2 days')->format('Y-m-d'), 'retardo_tolerance_minutes' => 50, 'incidence_deadline_days' => 3], $tokenB, 't11-legacy-incompatible-threshold');
$assert($incompatibleLegacy['status'] === 422 && ($incompatibleLegacy['json']['error']['code'] ?? '') === 'POLICY_THRESHOLD_INCOMPATIBLE', 'omitted value is not silently cleared when new tolerance would invalidate it');
$assert((int)$db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'] === $countAfterLegacy, 'incompatible omitted-field request leaves no policy version');

$historicalAfter = $db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,actor_portal_user_id,source,idempotency_key,created_at_utc FROM op_rh_v2_attendance_policy_versions WHERE policy_version=1 ORDER BY workplace_id")->fetch_all(MYSQLI_ASSOC);
$assert($historicalAfter === $historicalBefore, 'both historical policy rows preserved byte-for-byte at SQL value level');
$stationSql = $db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,actor_portal_user_id,source,idempotency_key,created_at_utc FROM op_rh_v2_attendance_policy_versions ORDER BY workplace_id,policy_version")->fetch_all(MYSQLI_ASSOC);
echo 'T11_SQL_READBACK ' . json_encode($stationSql, JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'T11_HTTP_RESULTS ' . json_encode([
    'create_A' => ['status' => $createA['status'], 'data' => $createA['json']['data'] ?? null],
    'create_B' => ['status' => $createB['status'], 'data' => $createB['json']['data'] ?? null],
    'legacy_create_B' => ['status' => $legacyCreate['status'], 'data' => $legacyCreate['json']['data'] ?? null],
    'invalid_threshold' => $invalidThresholdResponses,
], JSON_UNESCAPED_SLASHES) . PHP_EOL;
$countAfter = (int)$db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'];
$assert($countAfter === $versionCountBeforeRejects + 1, 'only the one allowed legacy-compatible version was appended after rejection checks');
$db->close();

echo 'T11_ASSERTIONS=' . $assertions . PHP_EOL;
echo 'T11_FAILURES=' . json_encode($failures, JSON_UNESCAPED_SLASHES) . PHP_EOL;
if ($failures !== []) exit(1);
echo 'T11_PASS' . PHP_EOL;

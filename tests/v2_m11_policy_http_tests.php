<?php

declare(strict_types=1);

require_once __DIR__ . '/test_mariadb_isolation_guard.php';
require_once __DIR__ . '/../modelo/v2/AttendancePolicyAuthorizationService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyV11OperationalContext.php';
require_once __DIR__ . '/../scripts/JourneyBatchProcessor.php';
require_once __DIR__ . '/../scripts/journey_batch_runtime.php';

$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
$db = new mysqli('localhost', (string) getenv('DB_USER'), (string) getenv('DB_PASS'), (string) getenv('DB_NAME'), (int) getenv('DB_PORT'), $socket);
$identity = TestMariaDbIsolationGuard::assertConnection($db, $socket);
$db->query("SET SESSION time_zone='+00:00'");
date_default_timezone_set('UTC');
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
$physicalC = 991103;
$numlistaA = 998101;
$numlistaB = 998102;
$numlistaC = 998103;
$managerA = 991201;
$managerB = 991202;
$noPermissionActor = 991203;
$managerC = 991204;
$director = 991205;
$db->query("INSERT INTO tb_estaciones(id,numlista,nombre,estatus) VALUES($physicalA,$numlistaA,'T11 Station A',0),($physicalB,$numlistaB,'T11 Station B',0),($physicalC,$numlistaC,'T11 Station C',0)");
$db->query("INSERT INTO op_rh_localidades(numlista,localidad) VALUES($numlistaA,'T11 Workplace A'),($numlistaB,'T11 Workplace B'),($numlistaC,'T11 Workplace C')");
$localityRows = $db->query("SELECT id,numlista FROM op_rh_localidades WHERE numlista IN ($numlistaA,$numlistaB,$numlistaC) ORDER BY numlista")->fetch_all(MYSQLI_ASSOC);
if (count($localityRows) !== 3) throw new RuntimeException('T11_FIXTURE_LOCALITY_MAP_INVALID');
$localityA = (int) $localityRows[0]['id'];
$localityB = (int) $localityRows[1]['id'];
$localityC = (int) $localityRows[2]['id'];
$timezone = 'UTC';
$from = '2020-01-01';
$tzStmt = $db->prepare('INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,?)');
foreach ([$localityA, $localityB, $localityC] as $localityId) {
    $tzStmt->bind_param('iss', $localityId, $timezone, $from);
    $tzStmt->execute();
}
$tzStmt->close();

$users = [
    [$managerA, 't11_policy_manager_a', $physicalA, 6],
    [$managerB, 't11_policy_manager_b', $physicalB, 6],
    [$noPermissionActor, 't11_policy_no_edit', $physicalA, 6],
    [$managerC, 't11_policy_manager_c', $physicalC, 6],
    [$director, 't11_policy_director', $physicalA, 13],
];
$userStmt = $db->prepare('INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(?,?,?,?,0)');
foreach ($users as [$userId, $username, $home, $position]) {
    $userStmt->bind_param('isii', $userId, $username, $home, $position);
    $userStmt->execute();
}
$userStmt->close();
$scopeJson = json_encode([$physicalA, $physicalB, $physicalC], JSON_THROW_ON_ERROR);
$moduleStmt = $db->prepare("INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('biometricos','stations_only',?,'localidades',0,1)");
$moduleStmt->bind_param('s', $scopeJson);
$moduleStmt->execute();
$moduleStmt->close();

$grantStmt = $db->prepare("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task) VALUES(?,'USER',?,1,1,'synthetic T11 HTTP policy test','T11_M11_POLICY_HTTP')");
foreach ([$managerA, $managerB, $managerC, $director] as $userId) {
    foreach (['checador.configuracion.retardo_incidencias.editar', 'checador.configuracion.leer'] as $permission) {
        $grantStmt->bind_param('si', $permission, $userId);
        $grantStmt->execute();
    }
}
$rulesPermission = 'checador.configuracion.incidencias_autorizacion.editar';
$rulesGrant = $db->prepare("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task) VALUES(?,'USER',?,1,1,'synthetic Direction-only M11 authorization rules','T11_M11_POLICY_HTTP')");
$rulesGrant->bind_param('si', $rulesPermission, $director);
$rulesGrant->execute();
$rulesGrant->close();
$grantStmt->close();
$denyPermission = 'checador.configuracion.retardo_incidencias.editar';
$denyStmt = $db->prepare("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task) VALUES(?,'USER',?,0,1,'synthetic explicit permission denial','T11_M11_POLICY_HTTP')");
$denyStmt->bind_param('si', $denyPermission, $noPermissionActor);
$denyStmt->execute();
$denyStmt->close();

$insertPolicy = static function (mysqli $db, int $workplace, int $version, int $tolerance, int $deadline, ?int $threshold, int $actor, string $idem, ?array $j1, ?array $rules = null): void {
    $date = '2020-01-01';
    $timezone = 'UTC';
    $source = 'TEST';
    $early = $j1[0] ?? null;
    $duplicate = $j1[1] ?? null;
    $exit = $j1[2] ?? null;
    $rulesJson = $rules === null ? null : json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $stmt = $db->prepare('INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,actor_portal_user_id,source,idempotency_key,incidence_authorization_rules_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->bind_param('iissiiiiiiisss', $workplace, $version, $date, $timezone, $tolerance, $deadline, $threshold, $early, $duplicate, $exit, $actor, $source, $idem, $rulesJson);
    $stmt->execute();
    $stmt->close();
};
$configuredRules = [
    'AUTHORIZED_LATENESS' => false,
    'AUTHORIZED_EARLY_DEPARTURE' => false,
    'VACATION' => true,
    'PERMISSION' => true,
    'DISABILITY' => true,
    'OFFICIAL_MISSION' => true,
];
$insertPolicy($db, $localityA, 1, 20, 5, 60, $managerA, 't11-historical-a', [10, 5, 60], $configuredRules);
$insertPolicy($db, $localityB, 1, 7, 2, 45, $managerB, 't11-historical-b', [8, 4, 90], $configuredRules);
$insertPolicy($db, $localityC, 1, 9, 3, null, $managerC, 't11-historical-c-legacy', null);
$historicalBefore = $db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,actor_portal_user_id,source,idempotency_key,created_at_utc FROM op_rh_v2_attendance_policy_versions WHERE policy_version=1 ORDER BY workplace_id")->fetch_all(MYSQLI_ASSOC);
$assert(count($historicalBefore) === 3 && (int)$historicalBefore[0]['possible_absence_threshold_minutes'] === 60 && (int)$historicalBefore[1]['possible_absence_threshold_minutes'] === 45 && $historicalBefore[2]['early_entry_allowed_minutes'] === null, 'fixture has distinct station policy snapshots and a legacy source without J1 V1.1 parameters');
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
$request = static function (string $method, string $uri, ?array $body, ?string $token, ?string $idempotency = null, ?string $baseOverride = null) use ($baseUrl): array {
    $headers = ['Accept: application/json'];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    if ($idempotency !== null) $headers[] = 'Idempotency-Key: ' . $idempotency;
    $options = ['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 8]];
    if ($body !== null) $options['http']['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    $raw = file_get_contents(rtrim($baseOverride ?? $baseUrl, '/') . $uri, false, stream_context_create($options));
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
$batchWorker = 991301;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($batchWorker,$batchWorker,$localityA,'T11 HTTP batch worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($batchWorker,$localityA,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$templateKey = 'T11-HTTP-' . bin2hex(random_bytes(4));
$templateName = 'T11 HTTP batch schedule';
$templateStmt = $db->prepare("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES(?,1,?,'REGULAR')");
$templateStmt->bind_param('ss', $templateKey, $templateName);
$templateStmt->execute();
$templateId = (int) $templateStmt->insert_id;
$templateStmt->close();
$segmentStmt = $db->prepare("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES(?,1,'WORK','06:00:00','14:00:00',0,0)");
$segmentStmt->bind_param('i', $templateId);
$segmentStmt->execute();
$segmentStmt->close();
$weekday = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'][(int) (new DateTimeImmutable($effectiveA, new DateTimeZone('UTC')))->format('N') - 1];
$assignmentStmt = $db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");
$assignmentStmt->bind_param('iiiss', $batchWorker, $localityA, $templateId, $weekday, $effectiveA);
$assignmentStmt->execute();
$assignmentStmt->close();
$tokenA = $jwt($managerA);
$tokenB = $jwt($managerB);
$tokenDenied = $jwt($noPermissionActor);
$tokenC = $jwt($managerC);

$bodyA = ['workplace_id' => $localityA, 'effective_from_local_date' => $effectiveA, 'retardo_tolerance_minutes' => 20, 'incidence_deadline_days' => 5, 'possible_absence_threshold_minutes' => 60];
$bodyB = ['workplace_id' => $localityB, 'effective_from_local_date' => $effectiveA, 'retardo_tolerance_minutes' => 7, 'incidence_deadline_days' => 2, 'possible_absence_threshold_minutes' => 45];
$createA = $request('POST', $policyUri, $bodyA, $tokenA, 't11-station-a-v2');
$createB = $request('POST', $policyUri, $bodyB, $tokenB, 't11-station-b-v2');
$reproduceOmission = getenv('CHECADOR_REPRODUCE_M11_J1_OMISSION') === '1';
echo 'T11_CREATE_HTTP ' . json_encode(['A' => ['status' => $createA['status'], 'body' => $createA['json']], 'B' => ['status' => $createB['status'], 'body' => $createB['json']], 'locality_ids' => [$localityA, $localityB]], JSON_UNESCAPED_SLASHES) . PHP_EOL;
$assert($createA['status'] === 201 && (int)($createA['json']['data']['policy_version'] ?? 0) === 2 && ($createA['json']['data']['effective_from_local_date'] ?? '') === $effectiveA && (int)($createA['json']['data']['retardo_tolerance_minutes'] ?? -1) === 20 && (int)($createA['json']['data']['incidence_deadline_days'] ?? -1) === 5 && ($createA['json']['data']['possible_absence_threshold_minutes'] ?? null) === 60 && ($reproduceOmission ? !array_key_exists('early_entry_allowed_minutes', $createA['json']['data'] ?? []) : ((int)($createA['json']['data']['early_entry_allowed_minutes'] ?? -1) === 10 && (int)($createA['json']['data']['duplicate_punch_window_minutes'] ?? -1) === 5 && (int)($createA['json']['data']['exit_priority_window_minutes'] ?? -1) === 60)), $reproduceOmission ? 'baseline HTTP writer omits all three J1 V1.1 fields' : 'HTTP M11 edit preserves station A J1 V1.1 parameters in the prospective version');
$assert($createB['status'] === 201 && (int)($createB['json']['data']['policy_version'] ?? 0) === 2 && ($createB['json']['data']['effective_from_local_date'] ?? '') === $effectiveA && (int)($createB['json']['data']['retardo_tolerance_minutes'] ?? -1) === 7 && (int)($createB['json']['data']['incidence_deadline_days'] ?? -1) === 2 && ($createB['json']['data']['possible_absence_threshold_minutes'] ?? null) === 45 && ($reproduceOmission ? !array_key_exists('early_entry_allowed_minutes', $createB['json']['data'] ?? []) : ((int)($createB['json']['data']['early_entry_allowed_minutes'] ?? -1) === 8 && (int)($createB['json']['data']['duplicate_punch_window_minutes'] ?? -1) === 4 && (int)($createB['json']['data']['exit_priority_window_minutes'] ?? -1) === 90)), $reproduceOmission ? 'baseline HTTP writer omits station B J1 V1.1 fields without cross-station fallback' : 'HTTP M11 edit preserves distinct station B J1 V1.1 parameters');
$sqlA = $db->query("SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityA AND policy_version=2")->fetch_assoc();
$sqlB = $db->query("SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityB AND policy_version=2")->fetch_assoc();
$assert($sqlA !== null && $sqlA['effective_from_local_date'] === $effectiveA && $sqlA['timezone_id'] === 'UTC' && (int)$sqlA['retardo_tolerance_minutes'] === 20 && (int)$sqlA['incidence_deadline_days'] === 5 && (int)$sqlA['possible_absence_threshold_minutes'] === 60 && ($reproduceOmission ? $sqlA['early_entry_allowed_minutes'] === null && $sqlA['duplicate_punch_window_minutes'] === null && $sqlA['exit_priority_window_minutes'] === null : ((int)$sqlA['early_entry_allowed_minutes'] === 10 && (int)$sqlA['duplicate_punch_window_minutes'] === 5 && (int)$sqlA['exit_priority_window_minutes'] === 60)), $reproduceOmission ? 'SQL readback confirms J1 fields were persisted NULL by baseline writer' : 'SQL readback confirms M11 and J1 parameters on station A');
$assert($sqlB !== null && $sqlB['effective_from_local_date'] === $effectiveA && $sqlB['timezone_id'] === 'UTC' && (int)$sqlB['retardo_tolerance_minutes'] === 7 && (int)$sqlB['incidence_deadline_days'] === 2 && (int)$sqlB['possible_absence_threshold_minutes'] === 45 && ($reproduceOmission ? $sqlB['early_entry_allowed_minutes'] === null && $sqlB['duplicate_punch_window_minutes'] === null && $sqlB['exit_priority_window_minutes'] === null : ((int)$sqlB['early_entry_allowed_minutes'] === 8 && (int)$sqlB['duplicate_punch_window_minutes'] === 4 && (int)$sqlB['exit_priority_window_minutes'] === 90)), $reproduceOmission ? 'SQL confirms baseline writer drops station B J1 parameters independently' : 'SQL readback confirms independent M11 and J1 parameters on station B');

$selectedA = (new JourneyV11OperationalContext($db))->policy($localityA, $effectiveA);
$selectedB = (new JourneyV11OperationalContext($db))->policy($localityB, $effectiveA);
$assert($reproduceOmission ? $selectedA === null : ($selectedA !== null && $selectedA['version'] === 2 && $selectedA['early_entry_minutes'] === 10 && $selectedA['repeat_minutes'] === 5 && $selectedA['exit_priority_minutes'] === 60), $reproduceOmission ? 'canonical J1 selector treats the baseline HTTP-created version as legacy V1.0' : 'canonical effective-date selector accepts station A version 2 for J1 V1.1');
$assert($reproduceOmission ? $selectedB === null : ($selectedB !== null && $selectedB['version'] === 2 && $selectedB['early_entry_minutes'] === 8 && $selectedB['repeat_minutes'] === 4 && $selectedB['exit_priority_minutes'] === 90), $reproduceOmission ? 'canonical J1 selector does not copy another station parameters' : 'canonical effective-date selector remains station-specific for J1 V1.1');

$j1Gate = putenv('CHECADOR_J1_V11_PERSISTENCE_ENABLED=1');
$cliGate = putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1');
$batchGate = putenv('CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED=1');
$coverageGate = putenv('CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=0');
$assert($j1Gate && $cliGate && $batchGate && $coverageGate, 'synthetic batch gates enabled only for this isolated CLI test');
$clockLibrary = (string) getenv('CHECADOR_TEST_CLOCK_LIB');
$runAt = static function (string $time, string $mode = 'run') use ($clockLibrary, $socket, $batchWorker, $localityA, $effectiveA, $physicalA): array {
    if (!is_file($clockLibrary)) throw new RuntimeException('T11_CONTROLLED_CLOCK_FIXTURE_UNAVAILABLE');
    $epoch = (new DateTimeImmutable($effectiveA . ' ' . $time, new DateTimeZone('UTC')))->getTimestamp();
    $environment = getenv();
    if (!is_array($environment)) $environment = [];
    $environment['LD_PRELOAD'] = $clockLibrary;
    $environment['CHECADOR_TEST_CLOCK_EPOCH'] = (string) $epoch;
    $command = [PHP_BINARY, '-d', 'mysqli.default_socket=' . $socket, __DIR__ . '/v2_m11_temporal_clock_worker.php', (string)$batchWorker, (string)$localityA, $effectiveA, $mode, '-', 'UTC', '1', (string)$physicalA];
    $process = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) throw new RuntimeException('T11_CONTROLLED_BATCH_SPAWN_FAILED');
    fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process); $decoded = json_decode(trim((string)$stdout), true);
    if ($exit !== 0 || !is_array($decoded)) throw new RuntimeException('T11_CONTROLLED_BATCH_FAILED ' . json_encode(['exit'=>$exit,'stderr'=>$stderr,'stdout'=>$stdout]));
    return $decoded;
};
$preflightAtStart = $runAt('05:59:59', 'preview');
$controlledPreview = $preflightAtStart['preview'] ?? [];
if ($reproduceOmission) {
    $assert(($controlledPreview['schedule_status'] ?? null) === 'SCHEDULED' && ($controlledPreview['reason'] ?? null) === 'SHIFT_NOT_MATERIALIZED' && !isset($controlledPreview['plan']), 'baseline J1 selector produces SHIFT_NOT_MATERIALIZED for the HTTP-created version');
    $batchFailure = null;
    try {
        journeyBatchProcessScope($db, ['worker'=>$batchWorker,'station'=>$localityA,'date'=>$effectiveA], true, null, $effectiveA);
    } catch (Throwable $exception) {
        $batchFailure = $exception;
    }
    $unmaterializedCount = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=$batchWorker AND id_estacion=$localityA AND fecha_jornada_local='" . $db->real_escape_string($effectiveA) . "'")->fetch_assoc()['n'];
    $level2Count = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_level2_window_evaluations")->fetch_assoc()['n'];
    $assert($batchFailure instanceof RuntimeException && $batchFailure->getMessage() === 'JOURNEY_EXECUTION_BATCH_PREFLIGHT' && $batchFailure->getPrevious()?->getMessage() === 'BATCH_PREFLIGHT_BLOCKED', 'HTTP-created policy reproduces JOURNEY_EXECUTION_BATCH_PREFLIGHT before any write');
    $assert($unmaterializedCount === 0 && $level2Count === 0, 'baseline preflight rejection creates no shift or Level 2 evaluation');
    echo 'T11_DEFECT_REPRODUCTION ' . json_encode(['http_status'=>$createA['status'],'sql_j1_fields'=>[$sqlA['early_entry_allowed_minutes'],$sqlA['duplicate_punch_window_minutes'],$sqlA['exit_priority_window_minutes']],'selector'=>$selectedA,'preview_reason'=>$controlledPreview['reason']??null,'batch_error'=>$batchFailure?->getMessage(),'cause'=>$batchFailure?->getPrevious()?->getMessage(),'shift_count'=>$unmaterializedCount,'level2_count'=>$level2Count],JSON_UNESCAPED_SLASHES) . PHP_EOL;
} else {
    $assert(($controlledPreview['schedule_status'] ?? null) === 'SCHEDULED' && ($controlledPreview['plan']['eligible_for_writer'] ?? false) === true, 'canonical J1 preflight accepts the HTTP-created policy at the controlled effective date');
    $atStart = $runAt('06:00:00');
    $shift = $db->query("SELECT * FROM op_rh_v2_jornadas_programadas WHERE id_personal=$batchWorker AND id_estacion=$localityA AND fecha_jornada_local='" . $db->real_escape_string($effectiveA) . "'")->fetch_assoc();
    $shiftId = (int)($shift['id'] ?? 0);
    $firstJ1Count = $shiftId > 0 ? (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'] : 0;
    $firstJ2Count = $shiftId > 0 ? (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'] : 0;
    $adminAtStart = $db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$batchWorker AND id_estacion=$localityA AND fecha_jornada_local='" . $db->real_escape_string($effectiveA) . "' ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
    $assert(($atStart['batch']['status'] ?? null) === 'EXECUTED' && ($atStart['batch']['j1_algorithm'] ?? null) === 'v2.5-p1-v11' && $shift !== null && $shift['tipo_jornada'] === 'SCHEDULED' && $firstJ1Count === 1 && $firstJ2Count === 1 && ($atStart['batch']['provisional'] ?? false) === true, 'real V1.1 batch materializes the HTTP-created schedule and persists one J1/J2 result while evidence remains open');
    $assert(($atStart['batch']['level2_reason'] ?? null) === 'WINDOW_OPEN' && $adminAtStart !== null && $adminAtStart['estado_entrada_temporal'] === 'ENTRADA_PENDIENTE' && $adminAtStart['estado_evaluacion'] !== 'FALTA', 'first batch keeps Level 2 open and does not create an administrative absence');
    $atTolerance = $runAt('06:20:01');
    $adminAtTolerance = $db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$batchWorker AND id_estacion=$localityA AND fecha_jornada_local='" . $db->real_escape_string($effectiveA) . "' ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
    $assert(($atTolerance['batch']['automatic_lateness']['estado_entrada_temporal'] ?? null) === 'ENTRADA_VENCIDA' && $adminAtTolerance !== null && $adminAtTolerance['estado_entrada_temporal'] === 'ENTRADA_VENCIDA', 'canonical batch transitions the no-entry state to ENTRADA_VENCIDA after tolerance');
    $atPossibleAbsence = $runAt('07:00:00');
    $adminAtPossibleAbsence = $db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$batchWorker AND id_estacion=$localityA AND fecha_jornada_local='" . $db->real_escape_string($effectiveA) . "' ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
    $shiftId = (int)($shift['id'] ?? 0);
    $j1Count = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'];
    $j2Count = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'];
    $absenceCount = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftId AND estado_evaluacion='FALTA'")->fetch_assoc()['n'];
    $firstCounts = [$j1Count, $j2Count, (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=$batchWorker AND id_estacion=$localityA AND fecha_jornada_local='" . $db->real_escape_string($effectiveA) . "'")->fetch_assoc()['n']];
    $atPossibleAbsenceReplay = $runAt('07:00:00');
    $secondCounts = [(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'], (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'], (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=$batchWorker AND id_estacion=$localityA AND fecha_jornada_local='" . $db->real_escape_string($effectiveA) . "'")->fetch_assoc()['n']];
    $assert(($atPossibleAbsence['batch']['automatic_lateness']['estado_entrada_temporal'] ?? null) === 'POSIBLE_FALTA' && $adminAtPossibleAbsence !== null && $adminAtPossibleAbsence['estado_entrada_temporal'] === 'POSIBLE_FALTA' && $absenceCount === 0, 'canonical batch reaches POSIBLE_FALTA without creating administrative FALTA');
    $assert(($atPossibleAbsenceReplay['batch']['automatic_lateness']['is_existing'] ?? false) === true && $firstCounts === $secondCounts && $firstCounts === [1,1,1], 'same-time batch replay is idempotent for shift, J1 and J2');
    $assert((int)($selectedA['policy_id'] ?? 0) === (int)($sqlA['id'] ?? 0) && ($selectedA['version'] ?? 0) === 2, 'materialized shift uses the same station policy selected by effective date');
    echo 'T11_BATCH_POLICY_READBACK ' . json_encode(['effective_date'=>$effectiveA,'selected_policy'=>$selectedA,'preflight'=>$controlledPreview['plan']['reason']??null,'first_batch'=>$atStart['batch'],'entry_expired'=>$atTolerance['batch']['automatic_lateness']??null,'possible_absence'=>$atPossibleAbsence['batch']['automatic_lateness']??null,'level2_reason'=>$atPossibleAbsence['batch']['level2_reason']??null,'shift_id'=>$shiftId,'counts_before_replay'=>$firstCounts,'counts_after_replay'=>$secondCounts,'administrative_falta_count'=>$absenceCount], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

if (!$reproduceOmission && isset($shiftId) && (int)$shiftId > 0) {
    require __DIR__ . '/v2_administrative_adjustment_write_http_tests.php';
} else {
    $assert(false, 'B03 authenticated HTTP fixture requires canonical shift materialization from the non-reproduction run');
}

$readAOld = $request('GET', $policyUri . '?workplace_id=' . $localityA . '&effective_date=' . rawurlencode('2026-12-04'), null, $tokenA);
$readANew = $request('GET', $policyUri . '?workplace_id=' . $localityA . '&effective_date=' . rawurlencode($effectiveA), null, $tokenA);
$readBNew = $request('GET', $policyUri . '?workplace_id=' . $localityB . '&effective_date=' . rawurlencode($effectiveA), null, $tokenB);
$assert($readAOld['status'] === 200 && (int)($readAOld['json']['data']['policy']['policy_version'] ?? 0) === 1, 'HTTP effective-date lookup before prospective version selects historical version 1');
$assert($readANew['status'] === 200 && (int)($readANew['json']['data']['policy']['policy_version'] ?? 0) === 2 && (int)($readANew['json']['data']['policy']['possible_absence_threshold_minutes'] ?? -1) === 60 && ($reproduceOmission ? !array_key_exists('early_entry_allowed_minutes', $readANew['json']['data']['policy'] ?? []) : ((int)($readANew['json']['data']['policy']['early_entry_allowed_minutes'] ?? -1) === 10 && (int)($readANew['json']['data']['policy']['duplicate_punch_window_minutes'] ?? -1) === 5 && (int)($readANew['json']['data']['policy']['exit_priority_window_minutes'] ?? -1) === 60)), 'HTTP effective-date readback exposes the expected versioned station A policy snapshot');
$assert($readBNew['status'] === 200 && (int)($readBNew['json']['data']['policy']['policy_version'] ?? 0) === 2 && (int)($readBNew['json']['data']['policy']['possible_absence_threshold_minutes'] ?? -1) === 45 && ($reproduceOmission ? !array_key_exists('early_entry_allowed_minutes', $readBNew['json']['data']['policy'] ?? []) : ((int)($readBNew['json']['data']['policy']['early_entry_allowed_minutes'] ?? -1) === 8 && (int)($readBNew['json']['data']['policy']['duplicate_punch_window_minutes'] ?? -1) === 4 && (int)($readBNew['json']['data']['policy']['exit_priority_window_minutes'] ?? -1) === 90)), 'HTTP effective-date readback preserves station B operational settings independently');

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
$legacySql = $db->query("SELECT possible_absence_threshold_minutes,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityB AND policy_version=3")->fetch_assoc();
$assert($legacySql !== null && (int)$legacySql['possible_absence_threshold_minutes'] === 45 && ($reproduceOmission ? $legacySql['early_entry_allowed_minutes'] === null && $legacySql['duplicate_punch_window_minutes'] === null && $legacySql['exit_priority_window_minutes'] === null : ((int)$legacySql['early_entry_allowed_minutes'] === 8 && (int)$legacySql['duplicate_punch_window_minutes'] === 4 && (int)$legacySql['exit_priority_window_minutes'] === 90)), 'legacy M11 request persists inherited same-station parameters in SQL');
$assert($reproduceOmission ? !array_key_exists('early_entry_allowed_minutes', $legacyCreate['json']['data'] ?? []) : ((int)($legacyCreate['json']['data']['early_entry_allowed_minutes'] ?? -1) === 8 && (int)($legacyCreate['json']['data']['duplicate_punch_window_minutes'] ?? -1) === 4 && (int)($legacyCreate['json']['data']['exit_priority_window_minutes'] ?? -1) === 90), 'legacy M11 HTTP response exposes the expected inherited J1 parameters');
$countAfterLegacy = (int)$db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'];
$incompatibleLegacy = $request('POST', $policyUri, ['workplace_id' => $localityB, 'effective_from_local_date' => (new DateTimeImmutable($effectiveB))->modify('+2 days')->format('Y-m-d'), 'retardo_tolerance_minutes' => 50, 'incidence_deadline_days' => 3], $tokenB, 't11-legacy-incompatible-threshold');
$assert($incompatibleLegacy['status'] === 422 && ($incompatibleLegacy['json']['error']['code'] ?? '') === 'POLICY_THRESHOLD_INCOMPATIBLE', 'omitted value is not silently cleared when new tolerance would invalidate it');
$assert((int)$db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'] === $countAfterLegacy, 'incompatible omitted-field request leaves no policy version');

$historicalAfter = $db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,actor_portal_user_id,source,idempotency_key,created_at_utc FROM op_rh_v2_attendance_policy_versions WHERE policy_version=1 ORDER BY workplace_id")->fetch_all(MYSQLI_ASSOC);
$assert($historicalAfter === $historicalBefore, 'all historical policy rows including J1 parameters preserved byte-for-byte at SQL value level');
$stationSql = $db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,actor_portal_user_id,source,idempotency_key,created_at_utc FROM op_rh_v2_attendance_policy_versions ORDER BY workplace_id,policy_version")->fetch_all(MYSQLI_ASSOC);
echo 'T11_SQL_READBACK ' . json_encode($stationSql, JSON_UNESCAPED_SLASHES) . PHP_EOL;
echo 'T11_HTTP_RESULTS ' . json_encode([
    'create_A' => ['status' => $createA['status'], 'data' => $createA['json']['data'] ?? null],
    'create_B' => ['status' => $createB['status'], 'data' => $createB['json']['data'] ?? null],
    'legacy_create_B' => ['status' => $legacyCreate['status'], 'data' => $legacyCreate['json']['data'] ?? null],
    'invalid_threshold' => $invalidThresholdResponses,
], JSON_UNESCAPED_SLASHES) . PHP_EOL;
$countAfter = (int)$db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'];
$assert($countAfter === $versionCountBeforeRejects + 1, 'only the one allowed legacy-compatible version was appended after rejection checks');
$beforeNoJ1Source = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityC")->fetch_assoc()['n'];
$noJ1Source = $request('POST', $policyUri, ['workplace_id'=>$localityC,'effective_from_local_date'=>$effectiveA,'retardo_tolerance_minutes'=>10,'incidence_deadline_days'=>3,'possible_absence_threshold_minutes'=>60], $tokenC, 't11-no-valid-j1-source');
$afterNoJ1Source = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityC")->fetch_assoc()['n'];
$assert($reproduceOmission ? ($noJ1Source['status'] === 201 && $afterNoJ1Source === $beforeNoJ1Source + 1) : ($noJ1Source['status'] === 422 && ($noJ1Source['json']['error']['code'] ?? '') === 'J1_POLICY_PARAMETERS_UNAVAILABLE' && $afterNoJ1Source === $beforeNoJ1Source), $reproduceOmission ? 'baseline writer also creates an unusable version when the station has no J1 source' : 'M11 writer rejects a station with no valid same-station J1 source without appending an unusable version');
$explicitDate=(new DateTimeImmutable($effectiveB))->modify('+3 days')->format('Y-m-d');
$explicitBody=['workplace_id'=>$localityA,'effective_from_local_date'=>$explicitDate,'retardo_tolerance_minutes'=>12,'incidence_deadline_days'=>4,'possible_absence_threshold_minutes'=>55,'early_entry_allowed_minutes'=>3,'duplicate_punch_window_minutes'=>6,'exit_priority_window_minutes'=>80];
$explicit=$request('POST',$policyUri,$explicitBody,$tokenA,'t11-explicit-j1');
$assert($explicit['status']===201 && ($explicit['json']['data']['early_entry_allowed_minutes']??null)===3 && ($explicit['json']['data']['duplicate_punch_window_minutes']??null)===6 && ($explicit['json']['data']['exit_priority_window_minutes']??null)===80,'explicit J1 parameters are persisted and returned for station A');
$explicitRead=$request('GET',$policyUri.'?workplace_id='.$localityA.'&effective_date='.rawurlencode($explicitDate),null,$tokenA);
$assert($explicitRead['status']===200 && ($explicitRead['json']['data']['policy']['early_entry_allowed_minutes']??null)===3 && ($explicitRead['json']['data']['policy']['duplicate_punch_window_minutes']??null)===6 && ($explicitRead['json']['data']['policy']['exit_priority_window_minutes']??null)===80,'explicit J1 parameters survive the effective-date readback');
$explicitRetry=$request('POST',$policyUri,$explicitBody,$tokenA,'t11-explicit-j1');
$assert($explicitRetry['status']===200 && ($explicitRetry['json']['data']['idempotent_replay']??false)===true,'explicit J1 request replays idempotently');
$conflictBody=$explicitBody;$conflictBody['early_entry_allowed_minutes']=4;
$conflict=$request('POST',$policyUri,$conflictBody,$tokenA,'t11-explicit-j1');
$assert($conflict['status']===409 && ($conflict['json']['error']['code']??'')==='IDEMPOTENCY_CONFLICT','changed J1 payload cannot reuse the same key');
foreach ([['early_entry_allowed_minutes',11],['duplicate_punch_window_minutes',0],['exit_priority_window_minutes',121]] as [$field,$value]) {
    $bad=$explicitBody;$bad[$field]=$value;$response=$request('POST',$policyUri,$bad,$tokenA,'t11-invalid-'.$field);
    $assert($response['status']===400,'out-of-range '.$field.' is rejected');
}
$partial=$explicitBody;unset($partial['duplicate_punch_window_minutes']);
$partialResponse=$request('POST',$policyUri,$partial,$tokenA,'t11-partial-j1');
$assert($partialResponse['status']===400,'partial J1 parameter set is rejected');
$defaultRules = [
    ['type'=>'AUTHORIZED_LATENESS','requires_direction_approval'=>false],
    ['type'=>'AUTHORIZED_EARLY_DEPARTURE','requires_direction_approval'=>false],
    ['type'=>'VACATION','requires_direction_approval'=>true],
    ['type'=>'PERMISSION','requires_direction_approval'=>true],
    ['type'=>'DISABILITY','requires_direction_approval'=>true],
];
$managerRulesBody=['workplace_id'=>$localityA,'effective_from_local_date'=>(new DateTimeImmutable($explicitDate))->modify('+1 day')->format('Y-m-d'),'retardo_tolerance_minutes'=>12,'incidence_deadline_days'=>4,'possible_absence_threshold_minutes'=>55,'early_entry_allowed_minutes'=>3,'duplicate_punch_window_minutes'=>6,'exit_priority_window_minutes'=>80,'incidence_authorization_rules'=>$defaultRules];
$managerRulesDenied=$request('POST',$policyUri,$managerRulesBody,$tokenA,'t11-manager-cannot-configure-rules');
$assert($managerRulesDenied['status']===403 && ($managerRulesDenied['json']['error']['code']??'')==='FUNCTION_PERMISSION_DENIED','position 6 cannot configure incidence authorization rules despite M11 edit permission');
$duplicateRules=$defaultRules;$duplicateRules[4]['type']='VACATION';
$invalidRulesBody=$managerRulesBody;$invalidRulesBody['incidence_authorization_rules']=$duplicateRules;
$invalidRules=$request('POST',$policyUri,$invalidRulesBody,$tokenA,'t11-invalid-duplicate-rules');
$assert($invalidRules['status']===400 && ($invalidRules['json']['error']['code']??'')==='INVALID_INCIDENCE_AUTHORIZATION_RULES','duplicate or incomplete canonical rule set is rejected before write');
$retiredRulesBody=$managerRulesBody;$retiredRulesBody['incidence_authorization_rules']=array_merge($defaultRules,[['type'=>'OFFICIAL_MISSION','requires_direction_approval'=>true]]);
$retiredRules=$request('POST',$policyUri,$retiredRulesBody,$jwt($director),'t11-retired-official-mission-rule');
$assert($retiredRules['status']===400 && ($retiredRules['json']['error']['code']??'')==='INVALID_INCIDENCE_AUTHORIZATION_RULES','retired OFFICIAL_MISSION rule is rejected on new M11 policy writes');
$directorBody=['workplace_id'=>$localityB,'effective_from_local_date'=>(new DateTimeImmutable($explicitDate))->modify('+1 day')->format('Y-m-d'),'retardo_tolerance_minutes'=>9,'incidence_deadline_days'=>3,'possible_absence_threshold_minutes'=>46,'early_entry_allowed_minutes'=>2,'duplicate_punch_window_minutes'=>4,'exit_priority_window_minutes'=>90,'incidence_authorization_rules'=>$defaultRules];
$directorResponse=$request('POST',$policyUri,$directorBody,$jwt($director),'t11-director-station-b');
$assert($directorResponse['status']===201 && ($directorResponse['json']['data']['workplace_id']??null)===$localityB && ($directorResponse['json']['data']['actor_portal_user_id']??null)===$director && ($directorResponse['json']['data']['incidence_authorization_rules']??null)===['AUTHORIZED_LATENESS'=>false,'AUTHORIZED_EARLY_DEPARTURE'=>false,'VACATION'=>true,'PERMISSION'=>true,'DISABILITY'=>true],'authorized Direccion actor writes versioned canonical active rules using its own grant and scope');
$directorRead=$request('GET',$policyUri.'?workplace_id='.$localityB.'&effective_date='.rawurlencode($directorBody['effective_from_local_date']),null,$jwt($director));
$assert($directorRead['status']===200 && ($directorRead['json']['data']['policy']['incidence_authorization_rules']['DISABILITY']??null)===true && !array_key_exists('OFFICIAL_MISSION',$directorRead['json']['data']['policy']['incidence_authorization_rules']??[]),'configured active rules are returned by effective-date policy readback without OFFICIAL_MISSION');
$auditCount=(int)$db->query("SELECT COUNT(*) total FROM op_rh_v2_m11_configuration_audit WHERE permission_key='checador.configuracion.incidencias_autorizacion.editar' AND action='INCIDENCE_RULES_VERSIONED'")->fetch_assoc()['total'];
$assert($auditCount===1,'rule configuration is recorded in existing M11 audit table');
$cutBaseUrl = rtrim((string) getenv('CHECADOR_TEST_HTTP_BASE_D'), '/');
$policyCountBeforeCut = (int) $db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'];
$cutRead = $request('GET', $policyUri . '?workplace_id=' . $localityA . '&effective_date=' . rawurlencode($effectiveA), null, $tokenA, null, $cutBaseUrl);
$cutPost = $request('POST', $policyUri, $explicitBody, $tokenA, 'cut-m11-post-must-not-write', $cutBaseUrl);
$policyCountAfterCut = (int) $db->query('SELECT COUNT(*) total FROM op_rh_v2_attendance_policy_versions')->fetch_assoc()['total'];
$assert($cutRead['status'] === 200 && (int) ($cutRead['json']['data']['policy']['workplace_id'] ?? 0) === $localityA,
    'coordinated API writer cut preserves the authenticated M11 GET consumer');
$assert($cutPost['status'] === 410 && ($cutPost['json']['error']['code'] ?? '') === 'M11_WRITER_TRANSFERRED'
    && $policyCountAfterCut === $policyCountBeforeCut,
    'coordinated API writer cut returns HTTP 410 before an M11 POST can create a policy version');
require __DIR__ . '/v2_b02_late_exit_http_integration_tests.php';
require __DIR__ . '/v2_prompt05_http_acceptance_tests.php';
require __DIR__ . '/v2_journey_v12_persistence_integration.php';
$db->close();

echo 'T11_ASSERTIONS=' . $assertions . PHP_EOL;
echo 'T11_FAILURES=' . json_encode($failures, JSON_UNESCAPED_SLASHES) . PHP_EOL;
if ($failures !== []) exit(1);
echo 'T11_PASS' . PHP_EOL;

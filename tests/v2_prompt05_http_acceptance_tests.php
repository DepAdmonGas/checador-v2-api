<?php

declare(strict_types=1);

// P03, P06 and P07 acceptance fixtures. Included by the isolated MariaDB
// 10.11 HTTP M11 runner after its synthetic identities and schedule exist.
$p05Base = rtrim((string)getenv('CHECADOR_TEST_HTTP_BASE'), '/');
$p05BaseReadOnly = rtrim((string)getenv('CHECADOR_TEST_HTTP_BASE_C'), '/');
$p05Call = static function (string $base, string $method, string $uri, ?array $body, ?string $token) use ($assert): array {
    $headers = ['Accept: application/json'];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
    $context = ['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 8]];
    if ($body !== null) $context['http']['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    $raw = file_get_contents($base . $uri, false, stream_context_create($context));
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) $status = (int)$match[1];
    }
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($decoded) ? $decoded : null, 'raw' => $raw];
};

// P03: authenticated schedule exception matrix using the existing M03 route.
$p05Today = (string)$db->query('SELECT DATE(UTC_TIMESTAMP()) date')->fetch_assoc()['date'];
$p05Yesterday = (new DateTimeImmutable($p05Today, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
$p05YesterdayEnd = $p05Today;
$p05Tomorrow = (new DateTimeImmutable($p05Today, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
$p05FutureFrom = (new DateTimeImmutable($effectiveA, new DateTimeZone('UTC')))->modify('+2 days')->format('Y-m-d');
$p05FutureTo = (new DateTimeImmutable($p05FutureFrom, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
$p05Weekday = static fn(string $d): string => ['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)(new DateTimeImmutable($d, new DateTimeZone('UTC')))->format('N') - 1];
$p05WorkerRest = 991302;
$p05WorkerFuture = 991303;
$p05WorkerMembership = $db->prepare('INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(?,?,?, ?,1)');
foreach ([[$p05WorkerRest, 'P05 rest exception worker'], [$p05WorkerFuture, 'P05 future schedule worker']] as [$workerId, $workerName]) {
    $p05WorkerMembership->bind_param('iisi', $workerId, $workerId, $localityA, $workerName);
    $p05WorkerMembership->execute();
    $membership = $db->prepare('INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(?,?,\'2026-01-01 00:00:00\',\'2026-01-01 00:00:00\')');
    $membership->bind_param('ii', $workerId, $localityA);
    $membership->execute();
    $membership->close();
}
$p05WorkerMembership->close();
$restBefore = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_turnos_asignaciones WHERE id_personal=$p05WorkerRest")->fetch_assoc()['n'];
$p05DirectionRest = $p05Call($p05Base, 'POST', '/api/v2/shift-assignments', [
    'id_personal' => $p05WorkerRest, 'id_estacion' => $localityA, 'id_plantilla' => null,
    'tipo_asignacion' => 'TEMPORAL', 'dia_semana' => $p05Weekday($p05Yesterday),
    'valido_desde' => $p05Yesterday, 'valido_hasta' => $p05YesterdayEnd, 'es_activo' => 1,
    'administrative_exception_reason' => 'Synthetic retrospective rest-day exception acceptance',
], $jwt($director));
$p05RestAssignmentId = (int)($p05DirectionRest['json']['data']['id'] ?? 0);
$p05DirectionAudit = $p05RestAssignmentId > 0 ? $db->query("SELECT id_usuario_actor,id_estacion,id_personal,operacion,detalle_json FROM op_rh_v2_turnos_audit_log WHERE entity_id=$p05RestAssignmentId ORDER BY id DESC LIMIT 1")->fetch_assoc() : null;
$assert($p05DirectionRest['status'] === 201 && $p05RestAssignmentId > 0
    && (int)($p05DirectionAudit['id_usuario_actor'] ?? 0) === $director
    && (int)($p05DirectionAudit['id_estacion'] ?? 0) === $localityA
    && (int)($p05DirectionAudit['id_personal'] ?? 0) === $p05WorkerRest
    && ($p05DirectionAudit['operacion'] ?? null) === 'CREATE'
    && str_contains((string)($p05DirectionAudit['detalle_json'] ?? ''), 'RETROSPECTIVE_SCHEDULE_CREATE')
    && str_contains((string)($p05DirectionAudit['detalle_json'] ?? ''), 'Synthetic retrospective rest-day exception acceptance'),
    'P03 Direction can create a retrospective rest-day exception with station, actor and reason audit readback');

$p05ManagerRest = $p05Call($p05Base, 'POST', '/api/v2/shift-assignments', [
    'id_personal' => $p05WorkerRest, 'id_estacion' => $localityA, 'id_plantilla' => null,
    'tipo_asignacion' => 'TEMPORAL', 'dia_semana' => $p05Weekday($p05Yesterday),
    'valido_desde' => $p05Yesterday, 'valido_hasta' => $p05YesterdayEnd, 'es_activo' => 1,
    'administrative_exception_reason' => 'Synthetic manager denial check',
], $tokenA);
$restAfterManager = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_turnos_asignaciones WHERE id_personal=$p05WorkerRest")->fetch_assoc()['n'];
$assert($p05ManagerRest['status'] === 403 && $restAfterManager === $restBefore + 1,
    'P03 station manager is denied retrospective exception and leaves no assignment');

$p05OutOfLocality = $p05Call($p05Base, 'POST', '/api/v2/shift-assignments', [
    'id_personal' => $p05WorkerRest, 'id_estacion' => $localityA, 'id_plantilla' => $templateId,
    'tipo_asignacion' => 'TEMPORAL', 'dia_semana' => $p05Weekday($p05FutureFrom),
    'valido_desde' => $p05FutureFrom, 'valido_hasta' => $p05FutureTo, 'es_activo' => 1,
], $tokenB);
$assert($p05OutOfLocality['status'] === 403
    && in_array(($p05OutOfLocality['json']['error']['code'] ?? ''), ['UNAUTHORIZED_STATION_ACCESS','STATION_SCOPE_DENIED'], true),
    'P03 manager outside the target locality is denied future scheduling');

$p05FutureAllowed = $p05Call($p05Base, 'POST', '/api/v2/shift-assignments', [
    'id_personal' => $p05WorkerFuture, 'id_estacion' => $localityA, 'id_plantilla' => $templateId,
    'tipo_asignacion' => 'TEMPORAL', 'dia_semana' => $p05Weekday($p05FutureFrom),
    'valido_desde' => $p05FutureFrom, 'valido_hasta' => $p05FutureTo, 'es_activo' => 1,
], $tokenA);
$p05FutureId = (int)($p05FutureAllowed['json']['data']['id'] ?? 0);
$assert($p05FutureAllowed['status'] === 201 && $p05FutureId > 0
    && (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_turnos_audit_log WHERE entity_id=$p05FutureId AND id_usuario_actor=$managerA AND id_estacion=$localityA")->fetch_assoc()['n'] === 1,
    'P03 manager retains ordinary prospective schedule creation in the authorized locality');
echo 'P03_HTTP_RESULTS ' . json_encode([
    'direction_retrospective_status'=>$p05DirectionRest['status'], 'direction_assignment_id'=>$p05RestAssignmentId,
    'direction_audit'=>$p05DirectionAudit, 'manager_retrospective_status'=>$p05ManagerRest['status'],
    'out_of_locality_status'=>$p05OutOfLocality['status'], 'manager_future_status'=>$p05FutureAllowed['status'],
], JSON_UNESCAPED_SLASHES) . PHP_EOL;

// P06/P07: daily and weekly persisted API reads through an account that has
// only SELECT on the exact tables traversed by authentication and projection.
$readGrant = $db->prepare("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task) VALUES('checador.jornadas.leer','USER',?,1,1,'Synthetic P05 persisted read authorization','P05_API_READ')");
$readGrant->bind_param('i', $managerA);
$readGrant->execute();
$readGrant->close();
$p05DailyFrom = rawurlencode($effectiveA);
$p05DailyUri = '/api/v2/journeys/persisted?workplace_id=' . $localityA . '&from=' . $p05DailyFrom . '&to=' . $p05DailyFrom . '&worker_id=' . $batchWorker;
$p05Daily = $p05Call($p05BaseReadOnly, 'GET', $p05DailyUri, null, $tokenA);
$p05RootDaily = $p05Call($p05Base, 'GET', $p05DailyUri, null, $tokenA);
$p05DailyRows = $p05Daily['json']['data']['journeys'] ?? [];
$p05DailyRow = $p05DailyRows[0] ?? null;
$assert($p05Daily['status'] === 200 && ($p05Daily['json']['status'] ?? null) === 'success'
    && is_array($p05DailyRow) && (int)($p05DailyRow['worker_id'] ?? 0) === $batchWorker
    && ($p05DailyRow['work_date'] ?? null) === $effectiveA
    && (int)($p05DailyRow['revision_number'] ?? 0) >= 1
    && array_key_exists('worked_seconds', $p05DailyRow)
    && array_key_exists('administrative_evaluation', $p05DailyRow)
    && array_key_exists('projection_state', $p05DailyRow),
    'P06/P07 authenticated least-privilege HTTP daily read returns the persisted worker/date/calculation projection');
$p05WeekFrom = (new DateTimeImmutable($effectiveA, new DateTimeZone('UTC')))->modify('-6 days')->format('Y-m-d');
$p05WeekUri = '/api/v2/journeys/persisted?workplace_id=' . $localityA . '&from=' . rawurlencode($p05WeekFrom)
    . '&to=' . $p05DailyFrom . '&worker_id=' . $batchWorker;
$p05Weekly = $p05Call($p05BaseReadOnly, 'GET', $p05WeekUri, null, $tokenA);
$p05WeeklyRows = $p05Weekly['json']['data']['journeys'] ?? [];
$p05WeeklyRow = null;
foreach ($p05WeeklyRows as $candidate) if ((int)($candidate['worker_id'] ?? 0) === $batchWorker && ($candidate['work_date'] ?? null) === $effectiveA) $p05WeeklyRow = $candidate;
$p05RoUser = (string)getenv('CHECADOR_P07_DB_USER');
$p05RoPass = (string)getenv('CHECADOR_P07_DB_PASS');
$p05RoDb = new mysqli('localhost', $p05RoUser, $p05RoPass, (string)getenv('DB_NAME'), 0, $socket);
require_once __DIR__ . '/../modelo/v2/Portal3JwtAuthHelper.php';
require_once __DIR__ . '/../modelo/v2/shift/JourneyReadAuthorizationService.php';
$p05ValidatedUser = Portal3JwtAuthHelper::validateToken($p05RoDb, 'Bearer '.$tokenA);
$p05ReadAuthorization = !empty($p05ValidatedUser['valid']) ? JourneyReadAuthorizationService::authorize($p05RoDb, $p05ValidatedUser) : $p05ValidatedUser;
$p05GrantProbeFailures = [];
foreach (['tb_usuarios','op_rh_v2_permission_grants','tb_modulos_config','tb_estaciones','op_rh_localidades','op_rh_personal',
    'tb_multiestacion_usuario','tb_multiestacion_puesto','op_rh_v2_localidades_zonas_horarias','op_rh_v2_calculos_jornada',
    'op_rh_v2_jornadas_programadas','op_rh_v2_turnos_plantillas','op_rh_v2_pareos_segmentos','op_rh_v2_marcaciones_crudas',
    'op_rh_v2_calculos_segmentos','op_rh_v2_pareos_marcaciones_asociadas','op_rh_v2_incidencias_aplicaciones',
    'op_rh_v2_incidencias_revisiones','op_rh_v2_incidencias_maestro','op_rh_v2_attendance_policy_versions',
    'op_rh_v2_evaluaciones_administrativas','op_rh_v2_evaluaciones_incidencias'] as $p05Table) {
    try { $p05RoDb->query('SELECT 1 FROM '.$p05Table.' LIMIT 0'); }
    catch (mysqli_sql_exception $exception) { $p05GrantProbeFailures[$p05Table] = $exception->getCode(); }
}
echo 'P07_AUTH_AND_GRANT_PROBE '.json_encode(['jwt_valid'=>(bool)($p05ValidatedUser['valid']??false),'authorization'=>$p05ReadAuthorization,'missing_select'=>$p05GrantProbeFailures,'daily'=>$p05Daily['json'],'weekly'=>$p05Weekly['json']],JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR).PHP_EOL;
if ($p05Daily['status'] !== 200) {
    require_once __DIR__ . '/../modelo/v2/journey/PersistedJourneyReadV2Controller.php';
    $p05PersistedController = new PersistedJourneyReadV2Controller();
    $p05StoredSource = $db->query("SELECT c.id calc_id,c.id_pareo_jornada,j.id shift_id FROM op_rh_v2_calculos_jornada c JOIN op_rh_v2_jornadas_programadas j ON j.id=c.id_jornada_programada WHERE c.id_personal=$batchWorker AND c.fecha_jornada_local='".$db->real_escape_string($effectiveA)."' ORDER BY c.id DESC LIMIT 1")->fetch_assoc();
    $p05Debug = ['root_http_status'=>$p05RootDaily['status'],'stored_source'=>$p05StoredSource];
    foreach ([['segments',[(int)($p05StoredSource['calc_id']??0),'UTC']],['punches',[(int)($p05StoredSource['id_pareo_jornada']??0)]],['appliedIncidences',[(int)($p05StoredSource['shift_id']??0),$effectiveA,$localityA,$batchWorker]]] as [$p05Method,$p05Args]) {
        try { $p05Reflection = new ReflectionMethod($p05PersistedController,$p05Method); $p05Reflection->setAccessible(true); $p05Debug[$p05Method]=$p05Reflection->invokeArgs($p05PersistedController,[$p05RoDb,...$p05Args]); }
        catch (Throwable $p05Error) { $p05Debug[$p05Method.'_exception']=['class'=>get_class($p05Error),'code'=>$p05Error->getCode(),'message'=>$p05Error->getMessage()]; }
    }
    try { $p05Reflection = new ReflectionMethod($p05PersistedController,'administrativeEvaluation'); $p05Reflection->setAccessible(true); $p05Debug['administrativeEvaluation']=$p05Reflection->invoke($p05PersistedController,$p05RoDb,(int)($p05StoredSource['shift_id']??0),(int)($p05StoredSource['calc_id']??0),$p05Debug['appliedIncidences']??[]); }
    catch (Throwable $p05Error) { $p05Debug['administrativeEvaluation_exception']=['class'=>get_class($p05Error),'code'=>$p05Error->getCode(),'message'=>$p05Error->getMessage()]; }
    echo 'P06_READ_DIAGNOSTIC '.json_encode($p05Debug,JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR).PHP_EOL;
}
$assert($p05Weekly['status'] === 200 && ($p05Weekly['json']['status'] ?? null) === 'success'
    && $p05WeeklyRow !== null && (int)($p05WeeklyRow['revision_number'] ?? 0) >= 1,
    'P06/P07 authenticated least-privilege HTTP weekly read contains the same persisted journey');

$p05RoIdentity = $p05RoDb->query('SELECT DATABASE() schema_name,VERSION() version')->fetch_assoc();
$p05RoSelect = (int)$p05RoDb->query('SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada')->fetch_assoc()['n'];
$p05InsertDenied = false;
try { $p05RoDb->query("INSERT INTO op_rh_v2_evaluaciones_administrativas(id_jornada_programada) VALUES(0)"); }
catch (mysqli_sql_exception $e) { $p05InsertDenied = $e->getCode() === 1142; }
$p05UpdateDenied = false;
try { $p05RoDb->query("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='ACTIVE' WHERE id=0"); }
catch (mysqli_sql_exception $e) { $p05UpdateDenied = $e->getCode() === 1142; }
$p05ShowGrants = $p05RoDb->query('SHOW GRANTS FOR CURRENT_USER()')->fetch_all(MYSQLI_NUM);
$p05GrantSummary = array_map(static function (array $grant): string {
    $statement = (string)($grant[0] ?? '');
    if (preg_match('/^GRANT\\s+(.+?)\\s+ON\\s+/i', $statement, $match) === 1) return $match[1];
    return 'USAGE (credential details redacted)';
}, $p05ShowGrants);
$assert(($p05RoIdentity['schema_name'] ?? null) === 'checador_batch_isolated_v1'
    && str_starts_with((string)($p05RoIdentity['version'] ?? ''), '10.11.19-MariaDB')
    && $p05RoSelect >= 1 && $p05InsertDenied && $p05UpdateDenied && $p05ShowGrants !== [],
    'P07 isolated MariaDB account reads required projections but cannot INSERT derived evaluation or UPDATE M06 master');
echo 'P06_HTTP_READBACK ' . json_encode([
    'daily_status'=>$p05Daily['status'], 'daily_projection'=>$p05Daily['json']['data']['projection_status']??null,
    'daily_record'=>$p05DailyRow, 'weekly_status'=>$p05Weekly['status'], 'weekly_record'=>$p05WeeklyRow,
    'read_only_account'=>$p05RoUser, 'read_only_schema'=>$p05RoIdentity['schema_name']??null,
    'read_only_select_count'=>$p05RoSelect, 'insert_denied'=>$p05InsertDenied, 'update_denied'=>$p05UpdateDenied,
], JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL;
echo 'P07_READ_ONLY_PRIVILEGES ' . json_encode($p05GrantSummary, JSON_UNESCAPED_SLASHES) . PHP_EOL;
$p05RoDb->close();

<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
$root = realpath(dirname($socket));
if ($root === false || $root !== dirname($socket)) throw new RuntimeException('ISOLATED_ROOT_REQUIRED');
$db = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
TestMariaDbIsolationGuard::assertConnection($db, $socket);
if ((int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas')->fetch_assoc()['n'] !== 0
    || (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_level2_window_evaluations')->fetch_assoc()['n'] !== 0) {
    throw new RuntimeException('LEGACY_SCOPE_FIXTURE_REQUIRES_EMPTY_JOURNEY_AND_LEVEL2_TABLES');
}

require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
require_once __DIR__.'/../scripts/journey_batch_runtime.php';
require_once __DIR__.'/../modelo/v2/shift/ScheduleResolutionService.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceCoverageFeatureGate.php';
require_once __DIR__.'/../modelo/v2/journey/JourneyExecutionCoordinator.php';
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';

$db->query("SET SESSION time_zone='+00:00'");
date_default_timezone_set('UTC');
$date = '2026-11-27';
$weekday = ['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('N') - 1];
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(992001,'Synthetic legacy-scope batch station',0)");
$physical = (int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(992001,'Synthetic legacy-scope batch locality','')");
$workplace = (int)$db->insert_id;
$db->query("INSERT INTO op_rh_personal(id,id_estacion,nombre_completo,estado) VALUES(992001,$workplace,'Synthetic legacy-scope worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(992001,$workplace,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES($workplace,'UTC','2026-01-01')");
$db->query("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES($workplace,1,'2026-01-01','UTC',5,1,1,'TEST','synthetic-legacy-scope',10,5,60)");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('LEGACY_SCOPE',1,'Synthetic legacy scope','REGULAR')");
$template = (int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($template,1,'WORK','08:00:00','09:00:00',0,0)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(992001,$workplace,$template,'HABITUAL','$weekday','2026-01-01',1)");

$uuid = 'SYNTH_LEGACY_SCOPE_DEVICE';
$generation = 'SYNTH_LEGACY_SCOPE_GENERATION';
$stmt = $db->prepare('INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES(?,?,?,\'UTC\',1)');
$deviceName = 'Synthetic legacy-scope device';
$stmt->bind_param('sis', $uuid, $physical, $deviceName);
$stmt->execute();
$device = (int)$stmt->insert_id;
$stmt->close();
$stmt = $db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc,cerrado_at_utc) VALUES(?,?,?,'ACTIVE','2026-01-01 00:00:00',NULL)");
$stmt->bind_param('iss', $device, $uuid, $generation);
$stmt->execute();
$stmt->close();
$stmt = $db->prepare("INSERT INTO op_rh_v2_dispositivo_estacion_historial(id_dispositivo,id_estacion,valido_desde_utc,valido_hasta_utc,creado_at_utc) VALUES(?,?, '2026-01-01 00:00:00',NULL,'2026-01-01 00:00:00')");
$stmt->bind_param('ii', $device, $physical);
$stmt->execute();
$stmt->close();

$from = "$date 04:00:00";
$to = "$date 13:00:00";
$policy = $db->query("SELECT max_heartbeat_gap_seconds FROM op_rh_v2_coverage_policies WHERE coverage_policy_ref='POLICY_V1.0_DEFAULT' AND es_activo=1")->fetch_assoc();
if (!$policy || (int)$policy['max_heartbeat_gap_seconds'] < 1) throw new RuntimeException('COVERAGE_POLICY_FIXTURE_MISSING');
$step = (int)$policy['max_heartbeat_gap_seconds'];
$payload = json_encode(['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true], JSON_THROW_ON_ERROR);
$sequence = 1;
$telemetryInsert = $db->prepare("INSERT INTO op_rh_v2_dispositivo_telemetria(id_dispositivo,device_generation,telemetry_sequence,observation_timestamp_raw,observado_at_utc,server_received_at_utc,battery_level,network_status,clock_status,payload_json) VALUES(?,?,?,?,?,?,100,'CONNECTED','SYNCED',?)");
for ($at = strtotime($from.' UTC'); $at <= strtotime($to.' UTC'); $at += $step) {
    $timestamp = gmdate('Y-m-d H:i:s', $at);
    $telemetryInsert->bind_param('isissss', $device, $generation, $sequence, $timestamp, $timestamp, $timestamp, $payload);
    $telemetryInsert->execute();
    $sequence++;
}
$telemetryInsert->close();
if ((strtotime($to.' UTC') - strtotime($from.' UTC')) % $step !== 0) throw new RuntimeException('TELEMETRY_FIXTURE_STEP_MUST_DIVIDE_WINDOW');

// Historical-format evaluation fixture: a flat generation list, exact window,
// and evaluated after all source receipt timestamps. Only the representation
// is stale; the record remains immutable and is never updated by this runner.
$legacyRef = 'legacy_scope_fixture_'.bin2hex(random_bytes(8));
$legacyGenerations = json_encode([['id_dispositivo'=>$device,'device_generation'=>$generation,'estado'=>'ACTIVE']], JSON_THROW_ON_ERROR);
$legacyEvidence = json_encode(['legacy_format'=>true,'evaluation_ref'=>$legacyRef,'id_estacion'=>$physical,'window_from_utc'=>$from,'window_to_utc'=>$to], JSON_THROW_ON_ERROR);
$legacyDigest = hash('sha256', $legacyEvidence);
$legacyEvaluatedAt = "$date 13:01:00";
$stmt = $db->prepare("INSERT INTO op_rh_v2_level2_window_evaluations(evaluation_ref,id_estacion,window_from_utc,window_to_utc,coverage_policy_ref,relevant_device_generations_json,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status,has_zero_governed_events,evaluated_at_utc,manifest_digest,canonical_evidence_json) VALUES(?,?,?,?,? ,?,'VERIFIED','VERIFIED','VERIFIED','VERIFIED',1,?,?,?)");
$policyRef = 'POLICY_V1.0_DEFAULT';
$stmt->bind_param('sisssssss', $legacyRef, $physical, $from, $to, $policyRef, $legacyGenerations, $legacyEvaluatedAt, $legacyDigest, $legacyEvidence);
$stmt->execute();
$legacyId = (int)$stmt->insert_id;
$stmt->close();
$legacySnapshot = $db->query("SELECT * FROM op_rh_v2_level2_window_evaluations WHERE id=$legacyId")->fetch_assoc();

$preview = journeyBatchProcessScope($db, ['worker'=>992001,'station'=>$workplace,'date'=>$date], false, null);
if (($preview['status'] ?? null) !== 'READY') throw new RuntimeException('BATCH_CANDIDATE_NOT_READY '.json_encode($preview));
putenv('CHECADOR_J1_V11_PERSISTENCE_ENABLED=1');
putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1');
$config = ['service_id'=>'journey-local'];
$checkpointKey = hash('sha256', 'legacy-interval-scope-batch');
$run = static function () use ($db, $config, $workplace, $date, $root, $checkpointKey): array {
    $checkpoint = new JourneyBatchCheckpoint($root, $checkpointKey);
    ob_start();
    $exit = journeyBatchRunCycle($db, $config, [$workplace], $date, true, false, $checkpoint);
    $json = ob_get_clean();
    return ['exit'=>$exit,'batch'=>json_decode($json, true, 512, JSON_THROW_ON_ERROR)];
};

$first = $run();
$evaluationsAfterFirst = $db->query("SELECT * FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$j1 = $db->query("SELECT * FROM op_rh_v2_pareos_jornada WHERE id_personal=992001 ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$j2 = $db->query("SELECT * FROM op_rh_v2_calculos_jornada WHERE id_personal=992001 ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$j1Id = (int)($j1[0]['id'] ?? 0);
$j2Linked = $j1Id > 0 ? $db->query("SELECT * FROM op_rh_v2_calculos_jornada WHERE id_pareo_jornada=$j1Id ORDER BY id")->fetch_all(MYSQLI_ASSOC) : [];
$shiftCount = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=992001 AND id_estacion=$workplace AND fecha_jornada_local='$date'")->fetch_assoc()['n'];
$checkpoint = new JourneyBatchCheckpoint($root, $checkpointKey);
$checkpointAfterFirst = $checkpoint->load();
$checkpoint->close();
$lockName = substr(JourneyExecutionCoordinator::lockName(992001, $workplace, $date), 0, 64);
$lockStmt = $db->prepare('SELECT IS_FREE_LOCK(?) free');
$lockStmt->bind_param('s', $lockName);
$lockStmt->execute();
$lockFreeAfterFirst = (int)$lockStmt->get_result()->fetch_assoc()['free'];
$lockStmt->close();

if ($first['exit'] !== 0 || count($evaluationsAfterFirst) !== 2 || $evaluationsAfterFirst[0] !== $legacySnapshot
    || ($evaluationsAfterFirst[1]['evaluation_ref'] ?? '') === $legacyRef
    || strlen((string)($evaluationsAfterFirst[1]['manifest_digest'] ?? '')) !== 64
    || json_decode((string)$evaluationsAfterFirst[1]['relevant_device_generations_json'], true)['generation_interval_basis'] !== 'API_REGISTRY_OBSERVED_NOT_DEVICE_CAPTURE_BOUNDARY'
    || ($first['batch']['results'][0]['level2_reused'] ?? true) !== false
    || ($first['batch']['results'][0]['level2_evaluation_ref'] ?? '') !== ($evaluationsAfterFirst[1]['evaluation_ref'] ?? null)
    || count($j1) !== 1 || count($j2) !== 1 || count($j2Linked) !== 1
    || (int)$j2Linked[0]['id_pareo_jornada'] !== $j1Id || $shiftCount !== 1
    || (int)($j1[0]['revision_numero'] ?? 0) !== 1 || (int)($j2Linked[0]['revision_numero'] ?? 0) !== 1
    || strlen((string)($j1[0]['fingerprint_ejecucion'] ?? '')) !== 64 || strlen((string)($j2Linked[0]['fingerprint_ejecucion'] ?? '')) !== 64
    || ($j1[0]['estado_completitud_l2'] ?? '') !== 'VERIFIED'
    || $checkpointAfterFirst === null || $lockFreeAfterFirst !== 1) {
    throw new RuntimeException('LEGACY_SCOPE_BATCH_FIRST_CYCLE_FAILED '.json_encode(['first'=>$first,'evaluation_count'=>count($evaluationsAfterFirst),'j1'=>count($j1),'j2'=>count($j2),'shift_count'=>$shiftCount,'checkpoint'=>$checkpointAfterFirst,'lock_free'=>$lockFreeAfterFirst]));
}

$tables = ['op_rh_v2_jornadas_programadas','op_rh_v2_pareos_jornada','op_rh_v2_pareos_segmentos','op_rh_v2_pareos_marcaciones_asociadas','op_rh_v2_calculos_jornada','op_rh_v2_calculos_segmentos','op_rh_v2_level2_window_evaluations'];
$snapshot = static function () use ($db, $tables): array { $result=[]; foreach ($tables as $table) $result[$table]=$db->query("SELECT * FROM `$table` ORDER BY id")->fetch_all(MYSQLI_ASSOC); return $result; };
$beforeSecond = $snapshot();
$second = $run();
$checkpoint = new JourneyBatchCheckpoint($root, $checkpointKey);
$checkpointAfterSecond = $checkpoint->load();
$checkpoint->close();
$lockStmt = $db->prepare('SELECT IS_FREE_LOCK(?) free');
$lockStmt->bind_param('s', $lockName);
$lockStmt->execute();
$lockFreeAfterSecond = (int)$lockStmt->get_result()->fetch_assoc()['free'];
$lockStmt->close();
if ($second['exit'] !== 0 || $snapshot() !== $beforeSecond || count($db->query("SELECT id FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical")->fetch_all(MYSQLI_ASSOC)) !== 2
    || !in_array(($second['batch']['results'][0]['status'] ?? ''), ['UP_TO_DATE','EXECUTED'], true)
    || ($second['batch']['results'][0]['level2_reused'] ?? false) !== true
    || $checkpointAfterSecond === null || (int)($checkpointAfterSecond['cycle'] ?? 0) !== 2 || $lockFreeAfterSecond !== 1) {
    throw new RuntimeException('LEGACY_SCOPE_BATCH_SECOND_CYCLE_NOT_IDEMPOTENT '.json_encode(['second'=>$second,'checkpoint'=>$checkpointAfterSecond,'lock_free'=>$lockFreeAfterSecond]));
}
$latestEvaluation = $evaluationsAfterFirst[1];
$readback = [
    'legacy_evaluation_id'=>$legacyId,
    'new_evaluation_ref'=>$latestEvaluation['evaluation_ref'],
    'new_status'=>$latestEvaluation['window_level2_status'],
    'new_scope'=>json_decode((string)$latestEvaluation['relevant_device_generations_json'], true),
    'shift_count'=>$shiftCount,
    'j1'=>['id'=>$j1Id,'revision'=>$j1[0]['revision_numero'],'l2_status'=>$j1[0]['estado_completitud_l2']],
    'j2'=>['id'=>$j2Linked[0]['id'],'revision'=>$j2Linked[0]['revision_numero'],'j1_id'=>$j2Linked[0]['id_pareo_jornada']],
    'checkpoint_cycle'=>$checkpointAfterSecond['cycle'],
    'lock_free_after_both_cycles'=>$lockFreeAfterSecond
];
echo 'LEGACY_SCOPE_BATCH_READBACK '.json_encode($readback, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
echo 'LEGACY_SCOPE_BATCH PASS (real journeyBatchRunCycle, isolated MariaDB)'.PHP_EOL;

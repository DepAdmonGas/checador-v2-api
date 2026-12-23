<?php
declare(strict_types=1);

// Included by the isolated M11 MariaDB HTTP harness after its synthetic
// identities, read grants and loopback API servers have been provisioned.
require_once __DIR__ . '/../modelo/v2/journey/JourneyPairingService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyMariaDbLock.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyExecutionCoordinator.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyCalculationService.php';

$remote18Worker = 997801;
$remote18Today = (string)$db->query('SELECT DATE(UTC_TIMESTAMP()) d')->fetch_assoc()['d'];
$remote18Date = (new DateTimeImmutable($remote18Today, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
$remote18Start = "$remote18Date 08:00:00";
$remote18BreakStart = "$remote18Date 14:00:00";
$remote18BreakEnd = "$remote18Date 15:00:00";
$remote18End = "$remote18Date 17:00:00";
$remote18Segments = [
    ['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>$remote18Start,'scheduled_end_utc'=>$remote18BreakStart],
    ['ordinal'=>2,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>$remote18BreakStart,'scheduled_end_utc'=>$remote18BreakEnd],
    ['ordinal'=>3,'tipo_segmento'=>'WORK','scheduled_start_utc'=>$remote18BreakEnd,'scheduled_end_utc'=>$remote18End],
];

$remote18WorkerStmt = $db->prepare('INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(?,?,?, ?,1)');
$remote18WorkerName = 'REMOTE18 V1.2 isolated four-punch worker';
$remote18WorkerStmt->bind_param('iisi', $remote18Worker, $remote18Worker, $localityA, $remote18WorkerName);
$remote18WorkerStmt->execute();
$remote18WorkerStmt->close();
$remote18Membership = $db->prepare("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(?,?, '2026-01-01 00:00:00','2026-01-01 00:00:00')");
$remote18Membership->bind_param('ii', $remote18Worker, $localityA);
$remote18Membership->execute();
$remote18Membership->close();

$remote18PolicyRow = $db->query("SELECT COALESCE(MAX(policy_version),0)+1 next_version FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$localityA")->fetch_assoc();
$remote18PolicyVersion = (int)$remote18PolicyRow['next_version'];
$remote18PolicyActor = $managerA;
$remote18PolicyZone = 'UTC';
$remote18PolicyTolerance = 30;
$remote18PolicyDeadline = 5;
$remote18PolicyThreshold = 60;
$remote18Early = 10;
$remote18Duplicate = 5;
$remote18ExitPriority = 60;
$remote18Source = 'SYNTHETIC_REMOTE18_V12_TEST';
$remote18Idempotency = 'remote18-v12-policy-' . $remote18Date;
$remote18Rules = null;
$remote18PolicyStmt = $db->prepare('INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,possible_absence_threshold_minutes,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,actor_portal_user_id,source,idempotency_key,incidence_authorization_rules_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$remote18PolicyStmt->bind_param('iissiiiiiiisss', $localityA, $remote18PolicyVersion, $remote18Date, $remote18PolicyZone, $remote18PolicyTolerance, $remote18PolicyDeadline, $remote18PolicyThreshold, $remote18Early, $remote18Duplicate, $remote18ExitPriority, $remote18PolicyActor, $remote18Source, $remote18Idempotency, $remote18Rules);
$remote18PolicyStmt->execute();
$remote18PolicyStmt->close();

$remote18Payload = json_encode($remote18Segments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$remote18ShiftStmt = $db->prepare('INSERT INTO op_rh_v2_jornadas_programadas(id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc,timezone_local,payload_segmentos_json) VALUES(?,?,?,\'SCHEDULED\',?,?,\'UTC\',?)');
$remote18ShiftStmt->bind_param('iissss', $remote18Worker, $localityA, $remote18Date, $remote18Start, $remote18End, $remote18Payload);
$remote18ShiftStmt->execute();
$remote18ShiftId = (int)$remote18ShiftStmt->insert_id;
$remote18ShiftStmt->close();

$remote18UnknownEvidence = json_encode(['fixture'=>'REMOTE18_V12_SYNTHETIC_UNKNOWN_COMPLETENESS'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
$remote18Digest = hash('sha256', $remote18UnknownEvidence);
$remote18EvalRef = 'remote18-v12-unknown-' . $remote18Date;
$remote18From = "$remote18Date 00:00:00";
$remote18To = "$remote18Date 23:59:59";
$remote18CoveragePolicy = 'POLICY_V1.0_DEFAULT';
$remote18Generations = json_encode([], JSON_THROW_ON_ERROR);
$remote18Unknown = 'UNKNOWN';
$remote18No = 0;
$remote18EvaluatedAt = "$remote18Today 12:00:00";
$remote18L2 = $db->prepare('INSERT INTO op_rh_v2_level2_window_evaluations(evaluation_ref,id_estacion,window_from_utc,window_to_utc,coverage_policy_ref,relevant_device_generations_json,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status,has_zero_governed_events,evaluated_at_utc,manifest_digest,canonical_evidence_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$remote18L2->bind_param('sissssssssisss', $remote18EvalRef, $physicalA, $remote18From, $remote18To, $remote18CoveragePolicy, $remote18Generations, $remote18Unknown, $remote18Unknown, $remote18Unknown, $remote18Unknown, $remote18No, $remote18EvaluatedAt, $remote18Digest, $remote18UnknownEvidence);
$remote18L2->execute();
$remote18L2->close();

$remote18PunchTimes = ["$remote18Date 08:07:31", $remote18BreakStart, $remote18BreakEnd, $remote18End];
$remote18Methods = ['BIOMETRIC_DEVICE','PORTAL_TELEGRAM_VERIFIED','PORTAL_TELEGRAM_VERIFIED','BIOMETRIC_DEVICE'];
$remote18RawIds = [];
$remote18RawInsert = $db->prepare('INSERT INTO op_rh_v2_marcaciones_crudas(event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,processing_status,validation_flags,metadata_json) VALUES(?,?,?,?,?,?,?,?,0,?,UTC_TIMESTAMP(),?,?,?,\'RECEIVED\',?,?)');
foreach ($remote18PunchTimes as $index => $remote18At) {
    $remote18Uuid = 'remote18-v12-' . $remote18Date . '-' . ($index + 1);
    $remote18Device = 991303;
    $remote18Physical = $physicalA;
    $remote18WorkerRef = (string)$remote18Worker;
    $remote18RawTimestamp = $remote18At;
    $remote18SourceTimezone = 'UTC';
    $remote18EffectiveTimezone = 'UTC';
    $remote18Method = $remote18Methods[$index];
    $remote18ExternalId = 'synthetic-' . ($index + 1);
    $remote18Sequence = $index + 1;
    $remote18Flags = 'PORTAL_SOURCE_COMPLETENESS_UNKNOWN;SYNTHETIC_FIXTURE';
    $remote18Metadata = json_encode(['fixture'=>'REMOTE18_V12','source'=>$remote18Method], JSON_THROW_ON_ERROR);
$remote18RawInsert->bind_param('siisissssssiss', $remote18Uuid, $remote18Device, $remote18Physical, $remote18WorkerRef, $remote18Worker, $remote18RawTimestamp, $remote18SourceTimezone, $remote18EffectiveTimezone, $remote18At, $remote18Method, $remote18ExternalId, $remote18Sequence, $remote18Flags, $remote18Metadata);
    $remote18RawInsert->execute();
    $remote18RawIds[] = (int)$remote18RawInsert->insert_id;
}
$remote18RawInsert->close();

$remote18BeforeRaw = $db->query('SELECT id,event_uuid,ocurrido_at_utc,metodo_captura,validation_flags FROM op_rh_v2_marcaciones_crudas WHERE id IN (' . implode(',', $remote18RawIds) . ') ORDER BY id')->fetch_all(MYSQLI_ASSOC);
$remote18LockName = substr(JourneyExecutionCoordinator::lockName($remote18Worker, $localityA, $remote18Date), 0, 64);
$remote18Lock = new JourneyMariaDbLock($db);
if (!$remote18Lock->acquire($remote18LockName)) throw new RuntimeException('REMOTE18_V12_TEST_LOCK_BUSY');
$remote18OldV12Gate = getenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED');
$remote18OldCliGate = getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED');
putenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED=1');
putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1');
try {
    $remote18P1Service = new JourneyPairingService($db, 'v2.5-p1-v12');
    $remote18P1 = $remote18P1Service->pairScheduledShift($remote18ShiftId);
    $remote18P1Replay = $remote18P1Service->pairScheduledShift($remote18ShiftId);
    $remote18P2Service = new \modelo\v2\journey\JourneyCalculationService($db);
    $remote18P2 = $remote18P2Service->calculatePairingRevision((int)$remote18P1['pairing_id']);
    $remote18P2Replay = $remote18P2Service->calculatePairingRevision((int)$remote18P1['pairing_id']);
} finally {
    if ($remote18OldV12Gate === false) putenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED'); else putenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED=' . $remote18OldV12Gate);
    if ($remote18OldCliGate === false) putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED'); else putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=' . $remote18OldCliGate);
    $remote18Lock->release($remote18LockName);
}

$remote18P1Header = $db->query('SELECT id,version_algoritmo,estado_completitud_l2,estado_pareo FROM op_rh_v2_pareos_jornada WHERE id=' . (int)$remote18P1['pairing_id'])->fetch_assoc();
$remote18P1Segments = $db->query('SELECT ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento FROM op_rh_v2_pareos_segmentos WHERE id_pareo_jornada=' . (int)$remote18P1['pairing_id'] . ' ORDER BY ordinal_segmento')->fetch_all(MYSQLI_ASSOC);
$remote18Associations = $db->query('SELECT id_marcacion_cruda,rol_marcacion FROM op_rh_v2_pareos_marcaciones_asociadas WHERE id_pareo_jornada=' . (int)$remote18P1['pairing_id'] . ' ORDER BY id_marcacion_cruda')->fetch_all(MYSQLI_ASSOC);
$remote18P1Count = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=' . $remote18ShiftId)->fetch_assoc()['n'];
$remote18P2Count = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=' . $remote18ShiftId)->fetch_assoc()['n'];
$remote18BreakStartId = (int)($remote18P1Segments[0]['id_marcacion_salida'] ?? 0);
$remote18BreakEndId = (int)($remote18P1Segments[2]['id_marcacion_entrada'] ?? 0);
$remote18AssociationsUnique = count(array_unique(array_column($remote18Associations, 'id_marcacion_cruda'))) === 4;
$assert(($remote18P1['algorithm_version'] ?? null) === 'v2.5-p1-v12'
    && ($remote18P1Header['estado_pareo'] ?? null) === 'PENDING_SYNC_COMPLETION'
    && ($remote18P1Header['estado_completitud_l2'] ?? null) === 'PENDING_SYNC_COMPLETION'
    && count($remote18P1Segments) === 3 && $remote18BreakStartId === (int)$remote18P1Segments[1]['id_marcacion_entrada']
    && $remote18BreakEndId === (int)$remote18P1Segments[1]['id_marcacion_salida']
    && $remote18P1Segments[1]['estado_segmento'] === 'EXACT_PAIR'
    && count($remote18Associations) === 4 && $remote18AssociationsUnique
    && (int)$remote18P1Replay['pairing_id'] === (int)$remote18P1['pairing_id'] && $remote18P1Count === 1,
    '31/20 persisted V1.2 stores four unique RAW associations, shared BREAK boundaries, UNKNOWN completeness and one idempotent P1 revision');

$remote18P2Segments = $remote18P2['segmentos'] ?? [];
$remote18P2Break = null;
foreach ($remote18P2Segments as $remote18P2Segment) if (($remote18P2Segment['tipo_segmento'] ?? null) === 'BREAK') $remote18P2Break = $remote18P2Segment;
$remote18Lateness = (int)($remote18P2Segments[0]['delta_llegada_segundos'] ?? -1);
$assert(($remote18P2['version_algoritmo_calculo'] ?? null) === 'v2.4-p2.1'
    && ($remote18P2['estado_calculo'] ?? null) === 'PENDING_SYNC'
    && (int)($remote18P2['segundos_programados_totales'] ?? -1) === 28800
    && (int)($remote18P2['segundos_trabajados_totales'] ?? -1) === 25709
    && $remote18P2Break !== null && $remote18P2Break['segundos_trabajados'] === null
    && $remote18Lateness === 3091 && $remote18Lateness - 1800 === 1291
    && (int)$remote18P2Replay['id'] === (int)$remote18P2['id'] && $remote18P2Count === 1,
    '32/34 P2 v2.4-p2.1 sums 07:08:29 WORK only, keeps BREAK non-work, preserves +00:51:31 factual arrival and idempotent replay');

$remote18MutationDenied = false;
try { $db->query("UPDATE op_rh_v2_marcaciones_crudas SET processing_status='TEST_MUTATION' WHERE id=" . (int)$remote18RawIds[0]); }
catch (mysqli_sql_exception) { $remote18MutationDenied = true; }
$remote18DeleteDenied = false;
try { $db->query('DELETE FROM op_rh_v2_marcaciones_crudas WHERE id=' . (int)$remote18RawIds[0]); }
catch (mysqli_sql_exception) { $remote18DeleteDenied = true; }
$remote18AfterRaw = $db->query('SELECT id,event_uuid,ocurrido_at_utc,metodo_captura,validation_flags FROM op_rh_v2_marcaciones_crudas WHERE id IN (' . implode(',', $remote18RawIds) . ') ORDER BY id')->fetch_all(MYSQLI_ASSOC);
$assert($remote18MutationDenied && $remote18DeleteDenied && $remote18AfterRaw === $remote18BeforeRaw,
    '33 append-only RAW UPDATE and DELETE are rejected and all four synthetic records remain unchanged');

$remote18ReadUri = '/api/v2/journeys/persisted?workplace_id=' . $localityA . '&from=' . rawurlencode($remote18Date)
    . '&to=' . rawurlencode($remote18Date) . '&worker_id=' . $remote18Worker;
$remote18Read = $p05Call($p05BaseReadOnly, 'GET', $remote18ReadUri, null, $tokenA);
$remote18ReadJourney = $remote18Read['json']['data']['journeys'][0] ?? null;
$remote18ReadBreak = null;
foreach (($remote18ReadJourney['segments'] ?? []) as $remote18ReadSegment) {
    if (($remote18ReadSegment['tipo_segmento'] ?? null) === 'BREAK') $remote18ReadBreak = $remote18ReadSegment;
}
$assert($remote18Read['status'] === 200 && is_array($remote18ReadJourney)
    && ($remote18ReadJourney['algorithm_version'] ?? null) === 'v2.4-p2.1'
    && count($remote18ReadJourney['raw_punches'] ?? []) === 4
    && $remote18ReadBreak !== null
    && ($remote18ReadBreak['seg_entry_utc'] ?? null) === $remote18BreakStart
    && ($remote18ReadBreak['seg_exit_utc'] ?? null) === $remote18BreakEnd,
    '35 authenticated persisted reader returns all four historical RAWs and both persisted observed BREAK boundary references');

echo 'REMOTE18_V12_PERSISTENCE ' . json_encode([
    'work_date'=>$remote18Date,
    'p1'=>$remote18P1Header,
    'segments'=>$remote18P1Segments,
    'association_count'=>count($remote18Associations),
    'p1_replay_same_id'=>(int)$remote18P1Replay['pairing_id']===(int)$remote18P1['pairing_id'],
    'p2'=>$remote18P2,
    'p2_replay_same_id'=>(int)$remote18P2Replay['id']===(int)$remote18P2['id'],
    'reader_status'=>$remote18Read['status'],
], JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL;

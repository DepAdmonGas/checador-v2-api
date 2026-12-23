<?php
declare(strict_types=1);

require_once __DIR__ . '/test_mariadb_isolation_guard.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyCalculationService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyExecutionCoordinator.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyMariaDbLock.php';

use modelo\v2\journey\JourneyCalculationService;

$socket = getenv('JOURNEY_BATCH_TEST_SOCKET') ?: '';
if ($socket === '') throw new RuntimeException('TEST_GUARD_SOCKET_REQUIRED');
$db = new mysqli('localhost', 'root', '', 'bd_admongas_v2_test_20261002', 3306, $socket);
TestMariaDbIsolationGuard::assertConnection($db, $socket, 'bd_admongas_v2_test_20261002');
$db->set_charset('utf8mb4');

$worker = 990001;
$station = 990002;
$date = '2026-10-20';
$segments = [
    ['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 08:00:00",'scheduled_end_utc'=>"$date 12:00:00"],
    ['ordinal'=>2,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>"$date 12:00:00",'scheduled_end_utc'=>"$date 13:00:00"],
    ['ordinal'=>3,'tipo_segmento'=>'WORK','scheduled_start_utc'=>"$date 13:00:00",'scheduled_end_utc'=>"$date 17:00:00"]
];
$payload = json_encode($segments, JSON_THROW_ON_ERROR);
$start = "$date 08:00:00";
$end = "$date 17:00:00";
$stmt = $db->prepare("INSERT INTO op_rh_v2_jornadas_programadas (id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc,timezone_local,payload_segmentos_json) VALUES (?,?,?,'SCHEDULED',?,?, 'UTC', ?)");
$stmt->bind_param('iissss', $worker, $station, $date, $start, $end, $payload);
$stmt->execute();
$shift = (int)$stmt->insert_id;
$stmt->close();

$times = ["$date 08:00:00","$date 12:00:00","$date 12:10:00","$date 12:50:00","$date 13:00:00","$date 17:00:00"];
$punches = [];
foreach ($times as $time) {
    $uuid = 'BREAK-' . bin2hex(random_bytes(8));
    $device = 1;
    $reference = (string)$worker;
    $stmt = $db->prepare('INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,id_estacion_resuelta,id_personal_resuelto,referencia_externa_personal,source_timestamp_raw,ocurrido_at_utc,recibido_at_utc) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())');
    $stmt->bind_param('siiisss', $uuid, $device, $station, $worker, $reference, $time, $time);
    $stmt->execute();
    $punches[] = (int)$stmt->insert_id;
    $stmt->close();
}

$pairFingerprint = hash('sha256', 'synthetic-break-pair');
$stmt = $db->prepare("INSERT INTO op_rh_v2_pareos_jornada (id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES (?,?,?,?,1,'v2.4-p1','VERIFIED','EXACT_PAIR',?)");
$stmt->bind_param('iiiss', $shift, $worker, $station, $date, $pairFingerprint);
$stmt->execute();
$pair = (int)$stmt->insert_id;
$stmt->close();

foreach ([1,2,3] as $index => $ordinal) {
    $entry = $punches[$index * 2];
    $exit = $punches[$index * 2 + 1];
    $stmt = $db->prepare("INSERT INTO op_rh_v2_pareos_segmentos (id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento) VALUES (?,?,?,?,'EXACT_PAIR')");
    $stmt->bind_param('iiii', $pair, $ordinal, $entry, $exit);
    $stmt->execute();
    $stmt->close();
}

// Reproduce the old incorrect result to prove the correction appends a new P2.
$oldFingerprint = hash('sha256', 'prior-break-calculation');
$oldRevision = 1;
$oldAlgorithm = 'v2.4-p2';
$oldStatus = 'CALCULATED';
$oldScheduled = 32400;
$oldWorked = 31200;
$oldOutside = 0;
$stmt = $db->prepare('INSERT INTO op_rh_v2_calculos_jornada (id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo_calculo,estado_calculo,segundos_programados_totales,segundos_trabajados_totales,segundos_candidatos_fuera_horario,fingerprint_ejecucion) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
$stmt->bind_param('iiiisissiiis', $shift, $pair, $worker, $station, $date, $oldRevision, $oldAlgorithm, $oldStatus, $oldScheduled, $oldWorked, $oldOutside, $oldFingerprint);
$stmt->execute();
$oldCalculation = (int)$stmt->insert_id;
$stmt->close();

$lockName = substr(JourneyExecutionCoordinator::lockName($worker, $station, $date), 0, 64);
$lock = new JourneyMariaDbLock($db);
if (!$lock->acquire($lockName)) throw new RuntimeException('TEST_LOCK_BUSY');
try {
    $service = new JourneyCalculationService($db);
    $calculation = $service->calculatePairingRevision($pair);
    $replay = $service->calculatePairingRevision($pair);
} finally {
    $lock->release($lockName);
}

$break = null;
foreach ($calculation['segmentos'] as $segment) {
    if ((int)$segment['ordinal_segmento'] === 2) $break = $segment;
}
$history = $db->query("SELECT version_algoritmo_calculo,segundos_programados_totales,segundos_trabajados_totales FROM op_rh_v2_calculos_jornada WHERE id=$oldCalculation")->fetch_assoc();
$calculationCount = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=$shift")->fetch_assoc()['n'];
$passed = (int)$calculation['id'] !== $oldCalculation
    && (int)$calculation['revision_numero'] === 2
    && $calculation['version_algoritmo_calculo'] === 'v2.4-p2.1'
    && (int)$calculation['segundos_programados_totales'] === 28800
    && (int)$calculation['segundos_trabajados_totales'] === 28800
    && $break !== null
    && $break['tipo_segmento'] === 'BREAK'
    && (int)$break['segundos_programados'] === 0
    && $break['segundos_trabajados'] === null
    && $break['delta_llegada_segundos'] === null
    && $break['delta_salida_segundos'] === null
    && $history['version_algoritmo_calculo'] === 'v2.4-p2'
    && (int)$history['segundos_programados_totales'] === 32400
    && (int)$history['segundos_trabajados_totales'] === 31200
    && (int)$replay['id'] === (int)$calculation['id']
    && $calculationCount === 2;

$db->close();
if (!$passed) throw new RuntimeException('MEAL_BREAK_WORK_ONLY_FAILED');
echo "PASS MEAL_BREAK_WORK_ONLY append_only=yes idempotent=yes planned=28800 worked=28800 break_worked=NULL\n";

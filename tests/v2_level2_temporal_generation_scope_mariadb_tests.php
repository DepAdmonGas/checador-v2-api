<?php
declare(strict_types=1);

require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
TestMariaDbIsolationGuard::assertConnection($db, $socket);
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
$service = new Level2ServerService();

$checks = 0;
function scopeCheck(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
    $checks++;
}

function scopeDevice(mysqli $db, string $name, array $assignments, array $generations): int
{
    static $suffix = 0;
    $suffix++;
    $uuid = 'scope-test-'.$name.'-'.$suffix;
    $stmt = $db->prepare('INSERT INTO op_rh_v2_dispositivos (uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES (?,1,?,\'UTC\',1)');
    $stmt->bind_param('ss', $uuid, $name);
    $stmt->execute();
    $id = (int)$stmt->insert_id;
    $stmt->close();
    foreach ($assignments as $assignment) {
        $station = (int)$assignment['station'];
        $from = (string)$assignment['from'];
        $until = $assignment['to'];
        $stmt = $db->prepare('INSERT INTO op_rh_v2_dispositivo_estacion_historial (id_dispositivo,id_estacion,valido_desde_utc,valido_hasta_utc,creado_at_utc) VALUES (?,?,?,?,UTC_TIMESTAMP())');
        $stmt->bind_param('iiss', $id, $station, $from, $until);
        $stmt->execute();
        $stmt->close();
    }
    foreach ($generations as $generation) scopeGeneration($db, $id, $generation['name'], $generation['from'], $generation['to']);
    return $id;
}

function scopeGeneration(mysqli $db, int $deviceId, string $name, string $from, ?string $to): void
{
    $uuid = 'scope-device-'.$deviceId;
    $state = $to === null ? 'ACTIVE' : 'CLOSED';
    $stmt = $db->prepare('INSERT INTO op_rh_v2_dispositivo_generaciones (id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc,cerrado_at_utc) VALUES (?,?,?,?,?,?)');
    $stmt->bind_param('isssss', $deviceId, $uuid, $name, $state, $from, $to);
    $stmt->execute();
    $stmt->close();
}

function scopeTelemetry(mysqli $db, Level2ServerService $service, int $deviceId, string $generation, array $samples): void
{
    $healthy = ['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];
    $sequence = 0;
    foreach ($samples as $sample) {
        $sequence++;
        $payload = array_replace($healthy, $sample['health'] ?? []);
        $at = (string)$sample['at'];
        $result = $service->registrarTelemetria($db, $deviceId, $generation, $sequence, $at, 100, 'CONNECTED', 'SYNCED', $payload, $at);
        if (($result['success'] ?? false) !== true) throw new RuntimeException('FIXTURE_TELEMETRY_INSERT_FAILED');
    }
}

function scopeResolve(Level2ServerService $service, mysqli $db, int $station, string $from, string $to): array
{
    return $service->obtenerGeneracionesYDispositivosRelevantes($db, $station, $from, $to);
}

function scopeEvaluate(Level2ServerService $service, mysqli $db, int $station, string $from, string $to): array
{
    return $service->evaluarVentanaNivel2($db, $station, $from, $to);
}

function scopeEvalRows(mysqli $db, int $station): array
{
    $stmt = $db->prepare('SELECT * FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=? ORDER BY id');
    $stmt->bind_param('i', $station);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    return $rows;
}

function scopeGenerationNames(array $scope): array
{
    return array_map(static fn(array $row): string => $row['device_generation'], $scope['generations'] ?? []);
}

try {
    $from = '2026-11-20 10:00:00';
    $to = '2026-11-20 11:00:00';

    // T01: a generation closed at the window start is outside its half-open interval.
    $id = scopeDevice($db, 'T01', [['station'=>101,'from'=>'2026-11-20 09:00:00','to'=>null]], [['name'=>'closed-before','from'=>'2026-11-20 08:00:00','to'=>$from]]);
    $scope = scopeResolve($service, $db, 101, $from, $to);
    scopeCheck(scopeGenerationNames($scope) === [] && in_array('GENERATION_SCOPE_GAP', array_column($scope['scope_issues'],'code'), true), 'T01 closed generation before window excluded and uncovered responsibility reported');
    scopeCheck(scopeEvaluate($service,$db,101,$from,$to)['window_level2_status'] === 'UNKNOWN', 'T01 excluded generation cannot produce VERIFIED');

    // T02: a generation first registered after the window is not back-attributed.
    $id = scopeDevice($db, 'T02', [['station'=>102,'from'=>'2026-11-20 09:00:00','to'=>null]], [['name'=>'registered-after','from'=>'2026-11-20 11:00:01','to'=>null]]);
    $scope = scopeResolve($service,$db,102,$from,$to);
    scopeCheck(scopeGenerationNames($scope) === [] && ($scope['scope_known'] ?? true) === false, 'T02 generation registered after window excluded without inventing prior responsibility');
    $id=scopeDevice($db,'T02-successor',[['station'=>115,'from'=>'2026-11-20 09:00:00','to'=>null]],[
        ['name'=>'predecessor','from'=>'2026-11-20 08:00:00','to'=>'2026-11-20 12:00:00'],
        ['name'=>'offline-successor','from'=>'2026-11-20 12:00:00','to'=>null]
    ]);
    scopeTelemetry($db,$service,$id,'predecessor',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:00:00','2026-11-20 10:15:00','2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    $scope=scopeResolve($service,$db,115,$from,$to);
    $result=scopeEvaluate($service,$db,115,$from,$to);
    scopeCheck(scopeGenerationNames($scope)===['predecessor'] && $result['window_level2_status']==='UNKNOWN' && in_array('GENERATION_REGISTERED_AFTER_WINDOW_UNRESOLVED',array_column($scope['scope_issues'],'code'),true), 'T02 successor registered later invalidates any unsupported predecessor completeness claim');

    // T03: a closed generation remains relevant only for its clipped responsibility interval.
    $id = scopeDevice($db, 'T03', [['station'=>103,'from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 12:00:00']], [['name'=>'historical-half','from'=>'2026-11-20 08:00:00','to'=>'2026-11-20 10:30:00']]);
    scopeTelemetry($db,$service,$id,'historical-half',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:00:00','2026-11-20 10:15:00','2026-11-20 10:29:00']));
    $scope = scopeResolve($service,$db,103,$from,$to);
    $t03 = $scope['generations'][0]['responsibility_intervals'][0] ?? [];
    $result = scopeEvaluate($service,$db,103,$from,$to);
    $t03Evidence=json_decode((string)(scopeEvalRows($db,103)[0]['relevant_device_generations_json']??''),true);
    scopeCheck(count($scope['generations'])===1 && $t03['from_utc']===$from && $t03['to_utc']==='2026-11-20 10:30:00' && $t03['to_inclusive']===false, 'T03 historical closed generation clipped to its half-open interval');
    scopeCheck($result['window_level2_status']==='UNKNOWN' && in_array('GENERATION_SCOPE_GAP',array_column($t03Evidence['scope_issues']??[],'code'),true), 'T03 uncovered remainder of assignment fails closed and is persisted');

    // T04: an exact generation handover is retained, but a window crossing a
    // queue-generation reset cannot claim VERIFIED without durable continuity proof.
    $id = scopeDevice($db, 'T04', [['station'=>104,'from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 12:00:00']], [
        ['name'=>'handover-a','from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 10:30:00'],
        ['name'=>'handover-b','from'=>'2026-11-20 10:30:00','to'=>null]
    ]);
    scopeTelemetry($db,$service,$id,'handover-a',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:00:00','2026-11-20 10:15:00','2026-11-20 10:29:00']));
    scopeTelemetry($db,$service,$id,'handover-b',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    $scope = scopeResolve($service,$db,104,$from,$to);
    $result = scopeEvaluate($service,$db,104,$from,$to);
    $t04Evidence=json_decode((string)(scopeEvalRows($db,104)[0]['relevant_device_generations_json']??''),true);
    scopeCheck(count($scope['generations'])===2 && count($scope['generation_transitions'])===1 && $scope['generation_transitions'][0]['reset_boundary']==='UNRESOLVED'
        && in_array('GENERATION_RESET_BOUNDARY_UNRESOLVED',array_column($scope['scope_issues'],'code'),true), 'T04 crossing a reset records an unresolved §5.4 frontier and keeps each generation interval');
    scopeCheck($result['window_level2_status']==='UNKNOWN' && in_array('GENERATION_RESET_BOUNDARY_UNRESOLVED',array_column($t04Evidence['scope_issues']??[],'code'),true), 'T04 complete telemetry cannot produce VERIFIED across an unproven reset boundary');

    $rows=[['station'=>119,'from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 10:30:00'],['station'=>119,'from'=>'2026-11-20 10:30:00','to'=>null]];
    $id=scopeDevice($db,'F01',$rows,[['name'=>'f01-a','from'=>'2026-11-20 08:00:00','to'=>'2026-11-20 10:30:00'],['name'=>'f01-b','from'=>'2026-11-20 10:30:00','to'=>null]]);
    scopeTelemetry($db,$service,$id,'f01-a',array_map(static fn($at)=>['at'=>$at],['2026-11-20 10:00:00','2026-11-20 10:15:00','2026-11-20 10:29:59']));
    scopeTelemetry($db,$service,$id,'f01-b',array_map(static fn($at)=>['at'=>$at],['2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    $scope=scopeResolve($service,$db,119,$from,$to);
    scopeCheck(in_array('GENERATION_RESET_BOUNDARY_UNRESOLVED',array_column($scope['scope_issues'],'code'),true) && scopeEvaluate($service,$db,119,$from,$to)['window_level2_status']!=='VERIFIED', 'F01 cross-assignment reset cannot verify');
    $rows[0]['station']=120; $rows[1]['station']=120;
    $id=scopeDevice($db,'F02',$rows,[['name'=>'f02-single','from'=>'2026-11-20 08:00:00','to'=>null]]);
    scopeTelemetry($db,$service,$id,'f02-single',array_map(static fn($at)=>['at'=>$at],['2026-11-20 10:00:00','2026-11-20 10:15:00','2026-11-20 10:29:59','2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    scopeCheck(scopeEvaluate($service,$db,120,$from,$to)['window_level2_status']==='VERIFIED', 'F02 contiguous assignments with one generation verify');
    $startScope=scopeResolve($service,$db,119,'2026-11-20 10:30:00',$to);
    $endScope=scopeResolve($service,$db,119,$from,'2026-11-20 10:30:00');
    scopeCheck(!in_array('GENERATION_RESET_BOUNDARY_UNRESOLVED',array_column($startScope['scope_issues'],'code'),true) && !in_array('GENERATION_RESET_BOUNDARY_UNRESOLVED',array_column($endScope['scope_issues'],'code'),true), 'F03 exact start and end retain existing strict interior boundary semantics');

    // T05: evidence is clipped at reassignment; overlapping assignment history is ambiguous.
    $id = scopeDevice($db, 'T05', [
        ['station'=>105,'from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 10:30:00'],
        ['station'=>106,'from'=>'2026-11-20 10:30:00','to'=>null]
    ], [['name'=>'reassigned','from'=>'2026-11-20 08:00:00','to'=>null]]);
    scopeTelemetry($db,$service,$id,'reassigned',[
        ['at'=>'2026-11-20 10:00:00'],['at'=>'2026-11-20 10:15:00'],
        ['at'=>'2026-11-20 10:30:00','health'=>['sdk_initialized'=>false]],
        ['at'=>'2026-11-20 10:45:00','health'=>['sensor_connected'=>false]],
        ['at'=>'2026-11-20 11:00:00','health'=>['capture_thread_alive'=>false]]
    ]);
    $stationOne = scopeEvaluate($service,$db,105,$from,$to);
    $stationTwo = scopeEvaluate($service,$db,106,$from,$to);
    scopeCheck($stationOne['window_level2_status']==='VERIFIED' && $stationTwo['window_level2_status']==='INCOMPLETE', 'T05 telemetry is attributed only during the station assignment interval');
    $stmt=$db->prepare('INSERT INTO op_rh_v2_dispositivo_estacion_historial (id_dispositivo,id_estacion,valido_desde_utc,valido_hasta_utc,creado_at_utc) VALUES (?,106,\'2026-11-20 10:20:00\',NULL,UTC_TIMESTAMP())');
    $stmt->bind_param('i',$id); $stmt->execute(); $stmt->close();
    $ambiguous=scopeResolve($service,$db,105,$from,$to);
    scopeCheck(($ambiguous['scope_known']??true)===false && in_array('ASSIGNMENT_HISTORY_OVERLAP',array_column($ambiguous['scope_issues'],'code'),true), 'T05 overlapping station assignments are explicitly ambiguous');

    // R02: an assignment history gap bracketed by two rows for the same
    // station/device is ambiguous even though neither individual row overlaps.
    $id=scopeDevice($db,'R02-GAP',[
        ['station'=>116,'from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 10:20:00'],
        ['station'=>116,'from'=>'2026-11-20 10:40:00','to'=>null]
    ],[['name'=>'r02-generation','from'=>'2026-11-20 08:00:00','to'=>null]]);
    $r02=scopeResolve($service,$db,116,$from,$to);
    $r02Result=scopeEvaluate($service,$db,116,$from,$to);
    $r02Persisted=json_decode((string)(scopeEvalRows($db,116)[0]['relevant_device_generations_json']??''),true);
    scopeCheck(($r02['scope_known']??true)===false && in_array('ASSIGNMENT_HISTORY_GAP',array_column($r02['scope_issues'],'code'),true)
        && $r02Result['window_level2_status']==='UNKNOWN', 'R02 ambiguous assignment gap across consecutive history rows blocks VERIFIED');
    scopeCheck(in_array('ASSIGNMENT_HISTORY_GAP',array_column($r02Persisted['scope_issues']??[],'code'),true), 'R02 assignment gap is retained in the persisted evidence manifest');

    // A contiguous station handoff is recorded as an assignment fact, never
    // relabeled as a formal device replacement.
    $id=scopeDevice($db,'R02-HANDOFF',[
        ['station'=>117,'from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 10:30:00'],
        ['station'=>118,'from'=>'2026-11-20 10:30:00','to'=>null]
    ],[['name'=>'handoff-generation','from'=>'2026-11-20 08:00:00','to'=>null]]);
    $handoff=scopeResolve($service,$db,117,$from,$to);
    scopeCheck(count($handoff['assignment_transitions']??[])===1
        && ($handoff['assignment_transitions'][0]['classification']??'')==='ASSIGNMENT_HANDOFF_OBSERVED_NOT_DEVICE_REPLACEMENT', 'R02 consecutive station assignment handoff is explicit without a replacement claim');

    // T06: registration after the responsibility window begins cannot fill its history.
    $id = scopeDevice($db, 'T06', [['station'=>107,'from'=>'2026-11-20 09:00:00','to'=>'2026-11-20 12:00:00']], [['name'=>'late-reg','from'=>'2026-11-20 10:30:00','to'=>null]]);
    scopeTelemetry($db,$service,$id,'late-reg',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    $result=scopeEvaluate($service,$db,107,$from,$to);
    $t06Evidence=json_decode((string)(scopeEvalRows($db,107)[0]['relevant_device_generations_json']??''),true);
    scopeCheck($result['window_level2_status']==='UNKNOWN' && in_array('GENERATION_SCOPE_GAP',array_column($t06Evidence['scope_issues']??[],'code'),true), 'T06 insufficient generation history remains UNKNOWN');

    // T07: known telemetry gaps over policy limit are INCOMPLETE.
    $id = scopeDevice($db, 'T07', [['station'=>108,'from'=>'2026-11-20 09:00:00','to'=>null]], [['name'=>'gapped','from'=>'2026-11-20 08:00:00','to'=>null]]);
    scopeTelemetry($db,$service,$id,'gapped',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:00:00','2026-11-20 10:16:00','2026-11-20 10:31:00','2026-11-20 10:46:00','2026-11-20 11:00:00']));
    $result=scopeEvaluate($service,$db,108,$from,$to);
    scopeCheck($result['operational_coverage']==='INCOMPLETE' && $result['window_level2_status']==='INCOMPLETE', 'T07 heartbeat gaps above 900 seconds remain INCOMPLETE');

    // T08: false SDK, sensor, and capture signals independently fail coverage.
    foreach ([['sdk_initialized'=>false],['sensor_connected'=>false],['capture_thread_alive'=>false]] as $index=>$health) {
        $station=109+$index;
        $id=scopeDevice($db,'T08-'.$index,[['station'=>$station,'from'=>'2026-11-20 09:00:00','to'=>null]],[['name'=>'health-'.$index,'from'=>'2026-11-20 08:00:00','to'=>null]]);
        scopeTelemetry($db,$service,$id,'health-'.$index,[['at'=>'2026-11-20 10:00:00','health'=>$health]]);
        $result=scopeEvaluate($service,$db,$station,$from,$to);
        scopeCheck($result['operational_coverage']==='INCOMPLETE' && $result['window_level2_status']==='INCOMPLETE', 'T08 unhealthy signal '.$index.' remains INCOMPLETE');
    }

    // T09: one registered, assigned generation with healthy full-interval telemetry verifies.
    $id=scopeDevice($db,'T09',[['station'=>112,'from'=>'2026-11-20 09:00:00','to'=>null]],[['name'=>'healthy','from'=>'2026-11-20 08:00:00','to'=>null]]);
    scopeTelemetry($db,$service,$id,'healthy',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:00:00','2026-11-20 10:15:00','2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    $result=scopeEvaluate($service,$db,112,$from,$to);
    scopeCheck($result['window_level2_status']==='VERIFIED' && $result['operational_coverage']==='VERIFIED' && $result['time_window_attribution']==='VERIFIED', 'T09 real evaluator verifies a complete healthy scoped fixture');

    // T10: changing the generation interval invalidates reuse; old evaluation remains append-only.
    $t10Station=113;
    $id=scopeDevice($db,'T10',[['station'=>$t10Station,'from'=>'2026-11-20 09:00:00','to'=>null]],[['name'=>'old-interval','from'=>'2026-11-20 08:00:00','to'=>null]]);
    scopeTelemetry($db,$service,$id,'old-interval',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:00:00','2026-11-20 10:15:00','2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    $oldResult=scopeEvaluate($service,$db,$t10Station,$from,$to);
    $t10Before=scopeEvalRows($db,$t10Station);
    $oldRow=$t10Before[count($t10Before)-1];
    $oldSnapshot=$oldRow;
    $db->query("UPDATE op_rh_v2_dispositivo_generaciones SET estado='CLOSED',cerrado_at_utc='2026-11-20 10:30:00' WHERE id_dispositivo=".$id." AND device_generation='old-interval'");
    scopeGeneration($db,$id,'new-interval','2026-11-20 10:30:00',null);
    scopeTelemetry($db,$service,$id,'new-interval',array_map(static fn(string $at): array => ['at'=>$at], ['2026-11-20 10:30:00','2026-11-20 10:45:00','2026-11-20 11:00:00']));
    $current=scopeResolve($service,$db,$t10Station,$from,$to);
    $shouldReevaluate=JourneyBatchProcessor::shouldEvaluateLevel2($oldRow,$t10Station,$from,$to,'POLICY_V1.0_DEFAULT',$current,null,'2026-11-28 12:00:00');
    $newResult=$shouldReevaluate?scopeEvaluate($service,$db,$t10Station,$from,$to):[];
    $rowsAfter=scopeEvalRows($db,$t10Station);
    scopeCheck($oldResult['window_level2_status']==='VERIFIED' && $shouldReevaluate && ($newResult['window_level2_status']??'')==='UNKNOWN'
        && in_array('GENERATION_RESET_BOUNDARY_UNRESOLVED',array_column((json_decode((string)$rowsAfter[count($rowsAfter)-1]['relevant_device_generations_json'],true)['scope_issues']??[]),'code'),true), 'T10 changed generation scope invalidates old evidence and appends UNKNOWN across reset');
    scopeCheck(count($rowsAfter)===count($t10Before)+1 && $rowsAfter[0]===$oldSnapshot, 'T10 prior Level 2 row is unchanged and the new evaluation is append-only');

    // T11: unchanged scope and source facts permit batch reuse without another evaluation.
    $latest=$rowsAfter[count($rowsAfter)-1];
    $current=scopeResolve($service,$db,$t10Station,$from,$to);
    $reuse=!JourneyBatchProcessor::shouldEvaluateLevel2($latest,$t10Station,$from,$to,'POLICY_V1.0_DEFAULT',$current,null,'2026-11-28 12:00:00');
    scopeCheck($reuse && count(scopeEvalRows($db,$t10Station))===count($rowsAfter), 'T11 unchanged temporal scope reuses the persisted evaluation without duplicates');

    // T12: synthetic Interlomas history excludes four closed generations; active generation stays incomplete.
    $t12Station=114;
    $id=scopeDevice($db,'T12-INTERLOMAS',[['station'=>$t12Station,'from'=>'2026-11-24 09:00:00','to'=>null]],[
        ['name'=>'old-1','from'=>'2026-11-24 10:00:00','to'=>'2026-11-24 23:20:28'],
        ['name'=>'old-2','from'=>'2026-11-24 23:20:28','to'=>'2026-11-25 18:31:40'],
        ['name'=>'old-3','from'=>'2026-11-25 18:31:40','to'=>'2026-11-26 16:36:38'],
        ['name'=>'GEN-TEST','from'=>'2026-11-26 16:36:38','to'=>'2026-11-26 17:00:00'],
        ['name'=>'current','from'=>'2026-11-26 17:00:00','to'=>null]
    ]);
    scopeTelemetry($db,$service,$id,'current',[
        ['at'=>'2026-11-27 08:00:00'],['at'=>'2026-11-27 08:15:00'],
        ['at'=>'2026-11-27 08:40:00','health'=>['sdk_initialized'=>false]],['at'=>'2026-11-27 09:00:00']
    ]);
    $scope=scopeResolve($service,$db,$t12Station,'2026-11-27 08:00:00','2026-11-27 09:00:00');
    $result=scopeEvaluate($service,$db,$t12Station,'2026-11-27 08:00:00','2026-11-27 09:00:00');
    scopeCheck(scopeGenerationNames($scope)===['current'], 'T12 Interlomas reproduction includes only the generation active in the evaluated window');
    scopeCheck($result['window_level2_status']==='INCOMPLETE' && $result['operational_coverage']==='INCOMPLETE', 'T12 current generation remains INCOMPLETE for real fixture gaps/health failure');

    echo "{$checks} PASS (T01-T12 Level 2 temporal generation scope; isolated MariaDB)".PHP_EOL;
} finally {
    $db->close();
}

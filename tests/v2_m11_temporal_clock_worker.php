<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$socket=(string)getenv('JOURNEY_BATCH_TEST_SOCKET');
require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket=TestMariaDbIsolationGuard::requireExplicitAuthorization();
if ($argc !== 9) throw new RuntimeException('TEMPORAL_CLOCK_ARGUMENTS_INVALID');
[$script,$workerArg,$stationArg,$date,$mode,$sourceLocal,$zone,$deviceArg,$physicalArg]=$argv;
$worker=filter_var($workerArg,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$station=filter_var($stationArg,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$device=filter_var($deviceArg,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$physical=filter_var($physicalArg,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$worker||!$station||!$device||!$physical||!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$date)
    || !in_array($mode,['run','ingest-and-run','preview'],true)) throw new RuntimeException('TEMPORAL_CLOCK_ARGUMENTS_INVALID');
$db=new mysqli('localhost','root','','checador_batch_isolated_v1',0,$socket);
TestMariaDbIsolationGuard::assertConnection($db,$socket);
$db->query("SET SESSION time_zone='+00:00'"); date_default_timezone_set('UTC');
if ($mode==='ingest-and-run') {
    $local=new DateTimeImmutable($sourceLocal,new DateTimeZone($zone));
    $now=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    $data=['event_uuid'=>'synthetic-temporal-late-entry','id_dispositivo'=>$device,
        'id_estacion_resuelta'=>$physical,'referencia_externa_personal'=>'m11-temporal',
        'id_personal_resuelto'=>$worker,'source_timestamp_raw'=>$local->format('Y-m-d H:i:s'),
        'source_timezone_reported'=>$zone,'effective_timezone'=>$zone,
        'ocurrido_at_utc'=>$local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'recibido_at_utc'=>$now,'processing_status'=>'RECEIVED','metodo_captura'=>'BIOMETRIC'];
    require_once __DIR__.'/../modelo/v2/PunchEventV2.php';
    $ingest=(new PunchEventV2())->registrarPunchEvent($db,$data);
    if (!in_array((int)($ingest['status_code']??0),[200,201],true)) throw new RuntimeException('TEMPORAL_LATE_PUNCH_INGEST_FAILED');
    $punchId=(int)($ingest['id_insertado']??0);
    if ($punchId<1) {
        $stmt=$db->prepare('SELECT id FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=? AND event_uuid=? LIMIT 1');
        $eventUuid=(string)$data['event_uuid'];$stmt->bind_param('is',$device,$eventUuid);$stmt->execute();
        $punchId=(int)($stmt->get_result()->fetch_assoc()['id']??0);$stmt->close();
    }
    if ($punchId<1) throw new RuntimeException('TEMPORAL_LATE_PUNCH_READBACK_MISSING');
}
require_once __DIR__.'/../modelo/v2/shift/ScheduleResolutionService.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
require_once __DIR__.'/../scripts/journey_batch_runtime.php';
$context=['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station]];
if ($mode==='preview') {
    $preview=journeyProcessorDryRun($db,$worker,$station,$date,$context);
    echo json_encode(['preview'=>$preview],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
    $db->close();
    exit(0);
}
$result=journeyBatchProcessScope($db,['worker'=>$worker,'station'=>$station,'date'=>$date],true,$context,$date);
echo json_encode(['batch'=>$result,'ingest'=>$ingest??null,'punch_id'=>$punchId??0],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
$db->close();

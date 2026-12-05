<?php
declare(strict_types=1);
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
require_once __DIR__.'/../modelo/v2/gatekeeper/DeviceAccessAuditV2Service.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$socket = getenv('F01_SOCKET');
if (!is_string($socket) || !preg_match('~^/tmp/checador-f01-env-[A-Za-z0-9]+/socket/mysql\\.sock$~D', $socket)) throw new RuntimeException('FIXTURE_SOCKET_REQUIRED');
$db = new mysqli('localhost', 'root', '', 'f01_environment_fixture', 0, $socket);
$identity = $db->query('SELECT DATABASE() db,@@socket socket,@@port port,@@skip_networking offline')->fetch_assoc();
if ($identity['db'] !== 'f01_environment_fixture' || $identity['socket'] !== '/fixture/mysql.sock' || (int)$identity['port'] !== 0 || (int)$identity['offline'] !== 1) throw new RuntimeException('FIXTURE_IDENTITY_INVALID');
$service = new Level2ServerService();
$pass = 0; $fail = 0;
function checkF01(bool $ok, string $name): void { global $pass, $fail; echo ($ok ? 'PASS ' : 'FAIL ').$name."\n"; $ok ? $pass++ : $fail++; }
function fixtureF01(mysqli $db, Level2ServerService $service, int $station): array {
    $uuid = 'f01-'.bin2hex(random_bytes(8)); $generation = 'gen-'.bin2hex(random_bytes(8));
    $stmt=$db->prepare('INSERT INTO op_rh_v2_dispositivos (uuid_dispositivo,id_estacion,nombre,estado) VALUES (?,?,?,1)');
    $name='synthetic'; $stmt->bind_param('sis',$uuid,$station,$name); $stmt->execute(); $id=(int)$stmt->insert_id; $stmt->close();
    $stmt=$db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones (id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES (?,?,?,'ACTIVE','2020-01-01 00:00:00')");
    $stmt->bind_param('iss',$id,$uuid,$generation); $stmt->execute(); $stmt->close();
    if (empty($service->registrarAsignacionEstacion($db,$id,$station,'2020-01-01 00:00:00')['success'])) throw new RuntimeException('ASSIGNMENT_FAILED');
    return [$id,$generation];
}
function punchF01(mysqli $db, array $fixture, int $station, int $seq, string $time): int {
    $uuid='f01-'.bin2hex(random_bytes(8)); $ref='synthetic'; $source=str_replace(' ','T',$time).'Z';
    $stmt=$db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,secuencia_dispositivo,processing_status,validation_flags,metadata_json) VALUES (?,?,?,?,?,'UTC','UTC',0,?,UTC_TIMESTAMP(),'BIOMETRIC',?,'RECEIVED','[]','{}')");
    $stmt->bind_param('siisssi',$uuid,$fixture[0],$station,$ref,$source,$time,$seq); $stmt->execute(); $id=(int)$stmt->insert_id; $stmt->close(); return $id;
}
function telemetryF01(Level2ServerService $service, mysqli $db, array $f, int $seq, string $at, ?int $boundary, string $clock='SYNCED'): array {
    $p=['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];
    if ($boundary !== null) {
        $p['captured_through_sequence']=$boundary;
        $q=$db->prepare('SELECT l.device_sequence,m.event_uuid FROM op_rh_v2_marcaciones_nivel2_metadata l JOIN op_rh_v2_marcaciones_crudas m ON m.id=l.id_raw_punch WHERE l.id_dispositivo=? AND l.device_generation=? AND l.device_sequence<=? ORDER BY l.device_sequence');
        $q->bind_param('isi',$f[0],$f[1],$boundary); $q->execute(); $lines='';
        foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $lines.=$r['device_sequence'].':'.$r['event_uuid']."\n";
        $q->close();
        $p['delivery_evidence']=['version'=>1,'acked_through_sequence'=>$boundary,'accepted_manifest_sha256'=>hash('sha256',$lines),'unresolved'=>[]];
    }
    return $service->registrarTelemetria($db,$f[0],$f[1],$seq,$at,100,'CONNECTED',$clock,$p,$at);
}
$now=time(); $from=gmdate('Y-m-d H:i:s',$now-7200); $to=gmdate('Y-m-d H:i:s',$now-3600); $after=gmdate('Y-m-d H:i:s',$now-3500);
$station=random_int(100000,900000); $f=fixtureF01($db,$service,$station);
$p1=punchF01($db,$f,$station,1,$from); $service->procesarSecuenciaNivel2($db,$p1,$f[0],$f[1],1);
telemetryF01($service,$db,$f,2,$after,1);
$eval=$service->evaluarVentanaNivel2($db,$station,$from,$to);
$stmt=$db->prepare('SELECT canonical_evidence_json,manifest_digest FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$eval['evaluation_ref']); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close(); $e=json_decode($row['canonical_evidence_json'],true); $front=$e['capture_frontiers'][0];
checkF01($front['status']==='VERIFIED','F01-01 frontier verified');
checkF01(hash('sha256',$row['canonical_evidence_json'])===$row['manifest_digest'] && $front['frontier']['captured_through_sequence']===1,'manifest SQL readback');
checkF01($eval['operational_coverage']!=='VERIFIED','F01-09 coverage not fabricated');
$retry=telemetryF01($service,$db,$f,2,$after,1); checkF01(($retry['status']??'')==='ALREADY_RECEIVED','F01-10 identical retry');
telemetryF01($service,$db,$f,1,gmdate('Y-m-d H:i:s',$now-3550),0); $e2=$service->evaluarVentanaNivel2($db,$station,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$e2['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='VERIFIED','F01-07 out of order');
$p3=punchF01($db,$f,$station,3,$after); $service->procesarSecuenciaNivel2($db,$p3,$f[0],$f[1],3); telemetryF01($service,$db,$f,3,gmdate('Y-m-d H:i:s',$now-3400),3);
$e3=$service->evaluarVentanaNivel2($db,$station,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$e3['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='INCOMPLETE','F01-02 and F01-05 missing sequence');
$p2=punchF01($db,$f,$station,2,$after); $service->procesarSecuenciaNivel2($db,$p2,$f[0],$f[1],2); checkF01($service->calcularAcceptedThrough($db,$f[0],$f[1])===3,'F01-06 missing sequence recovered');
telemetryF01($service,$db,$f,4,gmdate('Y-m-d H:i:s',$now-3300),3);
$e4=$service->evaluarVentanaNivel2($db,$station,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$e4['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='VERIFIED','recovered sequence enables frontier');
$later=punchF01($db,$f,$station,4,$after); $service->procesarSecuenciaNivel2($db,$later,$f[0],$f[1],4);
$e5=$service->evaluarVentanaNivel2($db,$station,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$e5['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='VERIFIED','later event outside window');
$inside=punchF01($db,$f,$station,5,$from); $service->procesarSecuenciaNivel2($db,$inside,$f[0],$f[1],5);
$e6=$service->evaluarVentanaNivel2($db,$station,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$e6['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='UNKNOWN','later event within window');
$collision=punchF01($db,$f,$station,1,$from); $result=$service->procesarSecuenciaNivel2($db,$collision,$f[0],$f[1],1); checkF01(($result['status']??'')==='SEQUENCE_COLLISION','different raw event sequence collision');
$collisionStation=$station+4; $collisionFixture=fixtureF01($db,$service,$collisionStation); $a=punchF01($db,$collisionFixture,$collisionStation,1,$from); $service->procesarSecuenciaNivel2($db,$a,$collisionFixture[0],$collisionFixture[1],1); telemetryF01($service,$db,$collisionFixture,1,$after,1); $b=punchF01($db,$collisionFixture,$collisionStation,1,$from); $service->procesarSecuenciaNivel2($db,$b,$collisionFixture[0],$collisionFixture[1],1);
$audit = new DeviceAccessAuditV2Service($db);
$db->begin_transaction(); $db->rollback();
$auditOk=$audit->recordSequenceCollision($collisionFixture[0],$collisionStation,null,'synthetic',$collisionFixture[1],1,'incoming-synthetic','accepted-synthetic',$from,gmdate('Y-m-d H:i:s'));
$auditRetry=$audit->recordSequenceCollision($collisionFixture[0],$collisionStation,null,'synthetic',$collisionFixture[1],1,'incoming-synthetic','accepted-synthetic',$from,gmdate('Y-m-d H:i:s'));
$stmt=$db->prepare("SELECT payload_json FROM op_rh_v2_marcaciones_intentos_auditoria WHERE id_dispositivo=? AND rejection_reason='SEQUENCE_COLLISION'"); $stmt->bind_param('i',$collisionFixture[0]); $stmt->execute(); $auditRows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
$auditPayload=json_decode($auditRows[0]['payload_json']??'',true);
checkF01($auditOk && $auditRetry && count($auditRows)===1 && ($auditPayload['device_generation']??null)===$collisionFixture[1] && ($auditPayload['device_sequence']??null)===1,'audit persists after rollback and replay is idempotent');
$postCollision=$service->evaluarVentanaNivel2($db,$collisionStation,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$postCollision['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']!=='VERIFIED','audited unresolved collision does not verify frontier');
$retryPunch=$service->procesarSecuenciaNivel2($db,$p1,$f[0],$f[1],1); checkF01(($retryPunch['status']??'')==='DUPLICATE_SEQUENCE_SAME_EVENT','same raw event retry');
$station2=$station+1; $old=fixtureF01($db,$service,$station2); telemetryF01($service,$db,$old,1,$from,0);
$oldEval=$service->evaluarVentanaNivel2($db,$station2,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$oldEval['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='UNKNOWN','F01-03 old frontier');
$station3=$station+2; $legacy=fixtureF01($db,$service,$station3); telemetryF01($service,$db,$legacy,1,$after,null);
$legacyEval=$service->evaluarVentanaNivel2($db,$station3,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$legacyEval['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='UNKNOWN' && $legacyEval['delivery_completeness']==='VERIFIED','F01-08 legacy delivery');
$station4=$station+3; $unsynced=fixtureF01($db,$service,$station4); telemetryF01($service,$db,$unsynced,1,$after,0,'UNSYNCED');
$badEval=$service->evaluarVentanaNivel2($db,$station4,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$badEval['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='UNKNOWN','untrusted clock');
$station5=$station+5; $delay=fixtureF01($db,$service,$station5);
$observed=gmdate('Y-m-d H:i:s',$now-3500); $received=gmdate('Y-m-d H:i:s',$now-50);
$delayedPayload=['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true,'captured_through_sequence'=>0];
$service->registrarTelemetria($db,$delay[0],$delay[1],1,$observed,100,'CONNECTED','SYNCED',$delayedPayload,$received);
$delayedEval=$service->evaluarVentanaNivel2($db,$station5,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$delayedEval['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='UNKNOWN','delayed observation without independent clock proof is conservative');
telemetryF01($service,$db,$delay,2,gmdate('Y-m-d H:i:s',$now-5),0);
$fresh=$service->evaluarVentanaNivel2($db,$station5,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$fresh['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='VERIFIED','fresh frontier after reconnect');
$malStation=$station+6; $mal=fixtureF01($db,$service,$malStation);
$invalid=$delayedPayload; $invalid['delivery_evidence']=['version'=>1,'acked_through_sequence'=>0,'accepted_manifest_sha256'=>hash('sha256',''),'unresolved'=>[['device_sequence'=>1,'event_uuid'=>'x','state'=>'PENDING','ack'=>'NONE']]];
$service->registrarTelemetria($db,$mal[0],$mal[1],1,$after,100,'CONNECTED','SYNCED',$invalid,$after);
$malEval=$service->evaluarVentanaNivel2($db,$malStation,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$malEval['evaluation_ref']); $stmt->execute(); $r=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($r['capture_frontiers'][0]['status']==='UNKNOWN','malformed pending beyond boundary rejected');
$badProofs=[
 'wrong manifest'=>['version'=>1,'acked_through_sequence'=>0,'accepted_manifest_sha256'=>str_repeat('0',64),'unresolved'=>[]],
 'invalid uuid'=>['version'=>1,'acked_through_sequence'=>0,'accepted_manifest_sha256'=>hash('sha256',''),'unresolved'=>[['device_sequence'=>1,'event_uuid'=>'','state'=>'PENDING','ack'=>'NONE']]],
 'invalid state'=>['version'=>1,'acked_through_sequence'=>0,'accepted_manifest_sha256'=>hash('sha256',''),'unresolved'=>[['device_sequence'=>1,'event_uuid'=>'x','state'=>'SYNCED','ack'=>'NONE']]],
 'too many entries'=>['version'=>1,'acked_through_sequence'=>0,'accepted_manifest_sha256'=>hash('sha256',''),'unresolved'=>array_fill(0,257,['device_sequence'=>1,'event_uuid'=>'x','state'=>'PENDING','ack'=>'NONE'])],
];
foreach ($badProofs as $label=>$proof) {
    $sid=random_int(1000000,900000000); $test=fixtureF01($db,$service,$sid); $p=$delayedPayload; $p['captured_through_sequence']=0; $p['delivery_evidence']=$proof;
    $service->registrarTelemetria($db,$test[0],$test[1],1,$after,100,'CONNECTED','SYNCED',$p,$after);
    $ev=$service->evaluarVentanaNivel2($db,$sid,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$ev['evaluation_ref']); $stmt->execute(); $snapshot=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close();
    checkF01($snapshot['capture_frontiers'][0]['status']==='UNKNOWN',$label.' fails closed');
}
$nextStation=$station+7; $next=fixtureF01($db,$service,$nextStation);
$day1From=gmdate('Y-m-d H:i:s',$now-172800); $day1To=gmdate('Y-m-d H:i:s',$now-86400);
$originalId=punchF01($db,$next,$nextStation,1,$day1From); $service->procesarSecuenciaNivel2($db,$originalId,$next[0],$next[1],1);
$before=$db->query('SELECT * FROM op_rh_v2_marcaciones_crudas WHERE id='.(int)$originalId)->fetch_assoc();
telemetryF01($service,$db,$next,1,$day1From,null);
telemetryF01($service,$db,$next,2,gmdate('Y-m-d H:i:s',$now-5),1);
$dayEval=$service->evaluarVentanaNivel2($db,$nextStation,$day1From,$day1To); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$dayEval['evaluation_ref']); $stmt->execute(); $snap=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close();
$afterRaw=$db->query('SELECT * FROM op_rh_v2_marcaciones_crudas WHERE id='.(int)$originalId)->fetch_assoc();
checkF01($before===$afterRaw && $snap['capture_frontiers'][0]['status']==='VERIFIED' && $dayEval['operational_coverage']==='INCOMPLETE','next-day fresh frontier preserves raw and incomplete coverage');
$wrongStation=$station+8; $wrong=fixtureF01($db,$service,$wrongStation); $wrongId=punchF01($db,$wrong,$wrongStation,1,$from); $service->procesarSecuenciaNivel2($db,$wrongId,$wrong[0],$wrong[1],1);
$p=$delayedPayload; $p['captured_through_sequence']=1; $p['delivery_evidence']=['version'=>1,'acked_through_sequence'=>1,'accepted_manifest_sha256'=>hash('sha256',"1:wrong-uuid\n"),'unresolved'=>[]];
$service->registrarTelemetria($db,$wrong[0],$wrong[1],1,$after,100,'CONNECTED','SYNCED',$p,$after);
$wrongEval=$service->evaluarVentanaNivel2($db,$wrongStation,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$wrongEval['evaluation_ref']); $stmt->execute(); $snap=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($snap['capture_frontiers'][0]['status']==='UNKNOWN','nonempty manifest with wrong UUID rejected');
$scopeStation=$station+9; $scope=fixtureF01($db,$service,$scopeStation); $scopeId=punchF01($db,$scope,$scopeStation,1,$after); $service->procesarSecuenciaNivel2($db,$scopeId,$scope[0],$scope[1],1); telemetryF01($service,$db,$scope,1,gmdate('Y-m-d H:i:s',$now-3300),1);
$acceptedUuid=$db->query('SELECT event_uuid FROM op_rh_v2_marcaciones_crudas WHERE id='.(int)$scopeId)->fetch_assoc()['event_uuid'];
$audit->recordSequenceCollision($scope[0],$scopeStation,null,'synthetic','another-generation',1,'other',$acceptedUuid,str_replace(' ','T',$from).'Z',gmdate('Y-m-d H:i:s'));
$scopeEval=$service->evaluarVentanaNivel2($db,$scopeStation,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$scopeEval['evaluation_ref']); $stmt->execute(); $snap=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($snap['capture_frontiers'][0]['status']==='VERIFIED','conflict in another generation ignored');
$audit->recordSequenceCollision($scope[0],$scopeStation,null,'synthetic',$scope[1],1,'future-conflict',$acceptedUuid,str_replace(' ','T',$after).'Z',gmdate('Y-m-d H:i:s'));
$scopeEval=$service->evaluarVentanaNivel2($db,$scopeStation,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$scopeEval['evaluation_ref']); $stmt->execute(); $snap=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($snap['capture_frontiers'][0]['status']==='VERIFIED','conflict with both events after window ignored');
$audit->recordSequenceCollision($scope[0],$scopeStation,null,'synthetic',$scope[1],1,'unknown-conflict',$acceptedUuid,'not-a-timestamp',gmdate('Y-m-d H:i:s'));
$scopeEval=$service->evaluarVentanaNivel2($db,$scopeStation,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$scopeEval['evaluation_ref']); $stmt->execute(); $snap=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($snap['capture_frontiers'][0]['status']==='UNKNOWN','conflict with untrusted timestamp remains blocked');
$invalidStation=$station+10; $incomplete=fixtureF01($db,$service,$invalidStation); $p=$delayedPayload; $p['captured_through_sequence']=2;
$duplicate=['device_sequence'=>1,'event_uuid'=>'duplicate','state'=>'PENDING','ack'=>'NONE'];
$p['delivery_evidence']=['version'=>1,'acked_through_sequence'=>0,'accepted_manifest_sha256'=>hash('sha256',''),'unresolved'=>[$duplicate,$duplicate]];
$service->registrarTelemetria($db,$incomplete[0],$incomplete[1],1,$after,100,'CONNECTED','SYNCED',$p,$after);
$invalidEval=$service->evaluarVentanaNivel2($db,$invalidStation,$from,$to); $stmt=$db->prepare('SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref=?'); $stmt->bind_param('s',$invalidEval['evaluation_ref']); $stmt->execute(); $snap=json_decode($stmt->get_result()->fetch_assoc()['canonical_evidence_json'],true); $stmt->close(); checkF01($snap['capture_frontiers'][0]['status']==='UNKNOWN','duplicate unresolved rejected before incomplete prefix');
echo "TOTAL_PASS=$pass TOTAL_FAIL=$fail\n"; exit($fail ? 1 : 0);

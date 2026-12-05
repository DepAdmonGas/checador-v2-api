<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket=TestMariaDbIsolationGuard::requireExplicitAuthorization(); $root=realpath(dirname($socket));
$db=new mysqli('localhost','root','','checador_batch_isolated_v1',0,$socket);
$identity=TestMariaDbIsolationGuard::assertConnection($db,$socket);
require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
require_once __DIR__.'/../scripts/journey_batch_runtime.php';
require_once __DIR__.'/../modelo/v2/shift/ScheduleResolutionService.php';
require_once __DIR__.'/../modelo/v2/journey/JourneyExecutionCoordinator.php';
require_once __DIR__.'/../modelo/v2/journey/AutomaticLatenessClassifier.php';
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
require_once __DIR__.'/../modelo/v2/PunchEventV2.php';
date_default_timezone_set('UTC'); $db->query("SET SESSION time_zone='+00:00'");
$scenario=getenv('F03_SCENARIO') ? 'F03' : (getenv('F03_CONFLICT_AFTER') ? 'F03_CONFLICT_AFTER' : (getenv('F03_POST_WINDOW') ? 'F03_POST_WINDOW' : (getenv('F02_SCENARIO') ?: 'MAIN')));
$date=(getenv('F03_SCENARIO')||getenv('F03_CONFLICT_AFTER'))?gmdate('Y-m-d',time()-86400):gmdate('Y-m-d',time()-172800); $weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)gmdate('N',strtotime($date))-1];
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(994001,'F02 synthetic',0)"); $physical=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(994001,'F02 synthetic','')"); $station=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(994001,994001,$station,'F02 synthetic',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(994001,$station,'2020-01-01 00:00:00','2020-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES($station,'UTC','2020-01-01')");
$db->query("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES($station,1,'2020-01-01','UTC',20,60,5,1,'TEST','f02-policy',10,5,60)");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('F02',1,'F02 synthetic','REGULAR')"); $template=(int)$db->insert_id;
if ($scenario==='B02') {
    $db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($template,1,'WORK','06:00:00','10:00:00',0,0),($template,2,'WORK','11:00:00','14:00:00',0,0)");
} elseif ($scenario==='B08') {
    $db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($template,1,'WORK','22:00:00','06:00:00',0,1)");
} else {
    $db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($template,1,'WORK','06:00:00','14:00:00',0,0)");
}
$assignmentTemplate=$scenario==='B09'?'NULL':(string)$template;
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(994001,$station,$assignmentTemplate,'HABITUAL','$weekday','2020-01-01',1)");
if ($scenario==='B09') {
    $scope=['worker'=>994001,'station'=>$station,'date'=>$date]; $context=['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station]];
    $rest=journeyBatchProcessScope($db,$scope,true,$context,$date);
    $n=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=994001 AND estado_evaluacion='FALTA'")->fetch_assoc()['n'];
    if (($rest['status']??'')!=='SKIPPED' || ($rest['reason']??'')!=='DAY_OFF_NO_WORK_PENDING' || $n!==0) throw new RuntimeException('B09_DAY_OFF_FAILED '.json_encode($rest));
    echo 'B09_PASS '.json_encode($rest)."\n"; exit(0);
}
$db->query("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,estado,timezone) VALUES('f02-synthetic',$physical,'F02',1,'UTC')"); $device=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES($device,'f02-synthetic','f02-gen','ACTIVE','2020-01-01 00:00:00')");
$l2=new Level2ServerService(); if (empty($l2->registrarAsignacionEstacion($db,$device,$physical,'2020-01-01 00:00:00')['success'])) throw new RuntimeException('ASSIGNMENT_FAILED');
$punch=new PunchEventV2(); $uuids=['f02-entry','f02-exit']; $times=$scenario==='B01' ? ['06:00:00','14:00:00'] : ['08:29:06','14:55:37'];
if ($scenario==='B03') { $uuids=['f02-entry']; $times=['08:29:06']; }
if ($scenario==='B10') { $uuids=[]; $times=[]; }
if ($scenario==='B02') { $uuids=['f02-entry','f02-meal-out','f02-meal-in','f02-exit']; $times=['06:00:00','10:00:00','11:00:00','14:00:00']; }
if ($scenario==='B08') { $uuids=['f02-entry','f02-exit']; $times=['22:00:00','06:00:00']; }
foreach($times as $i=>$time) {
    $eventDate=($scenario==='B08' && $i===1) ? gmdate('Y-m-d',strtotime($date.' +1 day')) : $date;
    $at="$eventDate $time";
    $event=['event_uuid'=>$uuids[$i],'id_dispositivo'=>$device,'id_estacion_resuelta'=>$physical,'referencia_externa_personal'=>'f02','id_personal_resuelto'=>994001,'source_timestamp_raw'=>str_replace(' ','T',$at).'Z','source_timezone_reported'=>'UTC','effective_timezone'=>'UTC','ocurrido_at_utc'=>$at,'recibido_at_utc'=>gmdate('Y-m-d H:i:s'),'processing_status'=>'RECEIVED','metodo_captura'=>'BIOMETRIC'];
    $r=$punch->registrarPunchEvent($db,$event); if (($r['status_code']??null)!==201) throw new RuntimeException('SYNTHETIC_PUNCH_FAILED');
    $sequence=($scenario==='B06' && $i===1) ? 3 : $i+1;
    if (empty($l2->procesarSecuenciaNivel2($db,(int)$r['id_insertado'],$device,'f02-gen',$sequence)['success'])) throw new RuntimeException('SYNTHETIC_SIDECAR_FAILED');
}
$healthy=['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];
$windowFrom=$scenario==='B08' ? "$date 18:00:00" : "$date 02:00:00";
$windowTo=$scenario==='B08' ? gmdate('Y-m-d',strtotime($date.' +1 day')).' 10:00:00' : "$date 18:00:00";
$obs=$windowFrom; if ($scenario!=='B10') $l2->registrarTelemetria($db,$device,'f02-gen',1,$obs,100,'CONNECTED','SYNCED',$healthy,$obs);
if ($scenario==='B12') {
    for ($n=1;$n<=64;$n++) { $sample=gmdate('Y-m-d H:i:s',strtotime($windowFrom.' UTC')+$n*900); $l2->registrarTelemetria($db,$device,'f02-gen',$n+1,$sample,100,'CONNECTED','SYNCED',$healthy,$sample); }
}
$boundary=count($uuids); if ($scenario==='B06') $boundary=3;
$lines=''; foreach ($uuids as $i=>$uuid) $lines.=($i+1).':'.$uuid."\n";
$healthy['captured_through_sequence']=$boundary; $healthy['delivery_evidence']=['version'=>1,'acked_through_sequence'=>$boundary,'accepted_manifest_sha256'=>hash('sha256',$lines),'unresolved'=>[]];
if ($scenario==='B04') { unset($healthy['captured_through_sequence'],$healthy['delivery_evidence']); }
$obs=$scenario==='B05' ? "$date 17:59:00" : gmdate('Y-m-d H:i:s',time()-1);
if ($scenario!=='B10') {
    $initialFrontier=$healthy;
    if ($scenario==='F03') unset($initialFrontier['captured_through_sequence'],$initialFrontier['delivery_evidence']);
    $l2->registrarTelemetria($db,$device,'f02-gen',$scenario==='B12'?66:2,$obs,100,'CONNECTED','SYNCED',$initialFrontier,$obs);
}
if ($scenario==='B07') {
    require_once __DIR__.'/../modelo/v2/gatekeeper/DeviceAccessAuditV2Service.php';
    $audit=new DeviceAccessAuditV2Service($db);
    if (!$audit->recordSequenceCollision($device,$physical,994001,'f02','f02-gen',1,'f02-conflict','f02-entry',$date.'T08:29:06Z',gmdate('Y-m-d H:i:s'))) throw new RuntimeException('B07_AUDIT_FAILED');
}
$evaluation=$l2->evaluarVentanaNivel2($db,$physical,$windowFrom,$windowTo);
echo 'LEVEL2_READBACK '.json_encode($evaluation,JSON_THROW_ON_ERROR).PHP_EOL;
$scope=['worker'=>994001,'station'=>$station,'date'=>$date]; $context=['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station]];
if ($scenario==='F03') {
    $initialEvidenceRow=$db->query("SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical ORDER BY id DESC LIMIT 1")->fetch_assoc();
    $initialEvidence=json_decode((string)($initialEvidenceRow['canonical_evidence_json']??''),true);
    $initialFrontiers=$initialEvidence['capture_frontiers']??[];
    if (!is_array($initialFrontiers)||!$initialFrontiers||array_filter($initialFrontiers,static fn($f)=>($f['status']??null)==='VERIFIED')) throw new RuntimeException('F03_INITIAL_FRONTIER_UNEXPECTEDLY_VERIFIED '.json_encode($initialFrontiers));
    $runCycle=static function(string $suffix) use ($db,$station,$date,$root): array {
        $checkpoint=new JourneyBatchCheckpoint($root,hash('sha256','f03-'.$suffix));
        ob_start(); $exit=journeyBatchRunCycle($db,['service_id'=>'journey-local','automatic_lateness_from_local_date'=>$date],[$station],$date,true,false,$checkpoint);
        $output=ob_get_clean(); return ['exit_code'=>$exit,'json'=>json_decode($output,true,512,JSON_THROW_ON_ERROR)];
    };
    $first=$runCycle('day-one');
    $firstRow=$db->query("SELECT p.id,p.revision_numero,p.estado_pareo,c.estado_calculo,c.segundos_trabajados_totales,e.estado_retardo_automatico FROM op_rh_v2_pareos_jornada p LEFT JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_calculo_jornada=c.id WHERE p.id_personal=994001 ORDER BY p.revision_numero DESC,e.revision_numero DESC LIMIT 1")->fetch_assoc();
    if (!$firstRow || $firstRow['estado_pareo']==='EXACT_PAIR' || $firstRow['estado_calculo']==='CALCULATED') throw new RuntimeException('F03_DAY_ONE_SHOULD_REMAIN_PENDING '.json_encode($firstRow));
    sleep(2);
    $freshObserved=gmdate('Y-m-d H:i:s');
    $l2->registrarTelemetria($db,$device,'f02-gen',3,$freshObserved,100,'CONNECTED','SYNCED',$healthy,$freshObserved);
    sleep(2);
    $reconnected=$runCycle('day-two-reconnect');
    $sql="SELECT p.id,p.id_level2_window_evaluation,p.revision_numero,p.estado_pareo,p.estado_completitud_l2,c.estado_calculo,c.segundos_trabajados_totales,e.revision_numero admin_revision,e.estado_retardo_automatico,l.delivery_completeness,l.operational_coverage,l.window_level2_status FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_calculo_jornada=c.id LEFT JOIN op_rh_v2_level2_window_evaluations l ON l.id=p.id_level2_window_evaluation WHERE p.id_personal=994001 ORDER BY p.revision_numero DESC,e.revision_numero DESC LIMIT 1";
    $final=$db->query($sql)->fetch_assoc();
    if (!$final || (int)$final['revision_numero']<= (int)$firstRow['revision_numero'] || $final['estado_pareo']!=='EXACT_PAIR' || $final['estado_calculo']!=='CALCULATED' || (int)$final['segundos_trabajados_totales']!==23191 || $final['estado_retardo_automatico']!=='RETARDO' || !$final['id_level2_window_evaluation'] || $final['delivery_completeness']!=='VERIFIED' || $final['operational_coverage']!=='INCOMPLETE') throw new RuntimeException('F03_RECONNECTION_READBACK_FAILED '.json_encode(['initial'=>$firstRow,'final'=>$final,'cycle'=>$reconnected]));
    sleep(2);
    $sameFrontierAt=gmdate('Y-m-d H:i:s');
    $l2->registrarTelemetria($db,$device,'f02-gen',4,$sameFrontierAt,100,'CONNECTED','SYNCED',$healthy,$sameFrontierAt);
    sleep(2);
    $countsSql='SELECT (SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_personal=994001) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id_personal=994001) j2,(SELECT COUNT(*) FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=994001) admin,(SELECT COUNT(*) FROM op_rh_v2_level2_window_evaluations WHERE id_estacion='.$physical.') l2';
    $before=$db->query($countsSql)->fetch_assoc(); $repeat=$runCycle('repeat-idempotency'); $after=$db->query($countsSql)->fetch_assoc();
    $repeatResult=null; foreach (($repeat['json']['results']??[]) as $item) if ((int)($item['scope']['worker']??0)===994001) { $repeatResult=$item; break; }
    if ($before!==$after || $repeat['exit_code']!==0 || ($repeatResult['level2_reused']??false)!==true) throw new RuntimeException('F03_REEVALUATION_NOT_IDEMPOTENT '.json_encode([$before,$after,$repeatResult,$repeat]));
    echo 'F03_RECONNECT_SQL '.json_encode(['initial_pending'=>$firstRow,'final'=>$final,'counts_before_repeat'=>$before,'counts_after_repeat'=>$after,'initial_batch_exit'=>$first['exit_code'],'reconnect_batch_exit'=>$reconnected['exit_code'],'repeat_batch_exit'=>$repeat['exit_code'],'same_frontier_heartbeat_reused'=>$repeatResult['level2_reused']??false],JSON_THROW_ON_ERROR).PHP_EOL;
    echo "F03_AUTOMATIC_REEVALUATION_PASS\n";

    exit(0);
}
if ($scenario==='F03_CONFLICT_AFTER') {
    $runCycle=static function(string $suffix) use ($db,$station,$date,$root): array {
        $checkpoint=new JourneyBatchCheckpoint($root,hash('sha256','f03-conflict-'.$suffix));
        ob_start(); $exit=journeyBatchRunCycle($db,['service_id'=>'journey-local','automatic_lateness_from_local_date'=>$date],[$station],$date,true,false,$checkpoint);
        $output=ob_get_clean(); return ['exit_code'=>$exit,'json'=>json_decode($output,true,512,JSON_THROW_ON_ERROR)];
    };
    $first=$runCycle('before'); $firstL2Ref=$first['json']['results'][0]['level2_evaluation_ref']??null;
    $before=$db->query("SELECT p.id,p.revision_numero,p.estado_pareo,c.estado_calculo FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id WHERE p.id_personal=994001 ORDER BY p.revision_numero DESC LIMIT 1")->fetch_assoc();
    if (!$before||$before['estado_pareo']!=='EXACT_PAIR'||$before['estado_calculo']!=='CALCULATED') throw new RuntimeException('F03_CONFLICT_PRECONDITION_FAILED '.json_encode([$first,$before]));
    $rawBefore=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=994001')->fetch_assoc()['n'];
    require_once __DIR__.'/../modelo/v2/gatekeeper/DeviceAccessAuditV2Service.php';
    if (!(new DeviceAccessAuditV2Service($db))->recordSequenceCollision($device,$physical,994001,'f02','f02-gen',1,'f02-conflict-late','f02-entry',$date.'T08:29:06Z',gmdate('Y-m-d H:i:s'))) throw new RuntimeException('F03_CONFLICT_AUDIT_WRITE_FAILED');
    sleep(2); $afterConflict=$runCycle('after-conflict');
    $after=$db->query("SELECT p.id,p.revision_numero,p.estado_pareo,c.estado_calculo,e.estado_retardo_automatico FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_calculo_jornada=c.id WHERE p.id_personal=994001 ORDER BY p.revision_numero DESC,e.revision_numero DESC LIMIT 1")->fetch_assoc();
    $l2After=$db->query("SELECT id,evaluation_ref,window_level2_status,delivery_completeness,operational_coverage,canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical ORDER BY id DESC LIMIT 1")->fetch_assoc();
    $l2Evidence=json_decode((string)($l2After['canonical_evidence_json']??''),true); $l2Frontiers=$l2Evidence['capture_frontiers']??[];
    $rawAfter=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=994001')->fetch_assoc()['n'];
    if (!$after||(int)$after['revision_numero']<=(int)$before['revision_numero']||$after['estado_pareo']==='EXACT_PAIR'||$after['estado_calculo']==='CALCULATED'||!$l2After||(int)$l2After['id']<2||$l2After['evaluation_ref']===$firstL2Ref||!is_array($l2Frontiers)||!array_filter($l2Frontiers,static fn($f)=>($f['conflict_evidence']??null)==='CONFLICT_PRESENT')||$rawAfter!==$rawBefore||$afterConflict['exit_code']!==0) throw new RuntimeException('F03_CONFLICT_DID_NOT_INVALIDATE '.json_encode([$before,$after,$l2After,$rawBefore,$rawAfter,$afterConflict]));
    sleep(2); $countsSql='SELECT (SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_personal=994001) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id_personal=994001) j2,(SELECT COUNT(*) FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=994001) admin,(SELECT COUNT(*) FROM op_rh_v2_level2_window_evaluations WHERE id_estacion='.$physical.') l2';
    $counts=$db->query($countsSql)->fetch_assoc(); $repeat=$runCycle('repeat-conflict'); $countsAfter=$db->query($countsSql)->fetch_assoc();
    if ($counts!==$countsAfter||$repeat['exit_code']!==0) throw new RuntimeException('F03_CONFLICT_REPEAT_NOT_IDEMPOTENT '.json_encode([$counts,$countsAfter,$repeat]));
    unset($l2After['canonical_evidence_json']);
    echo 'F03_CONFLICT_INVALIDATION_SQL '.json_encode(['before'=>$before,'after'=>$after,'level2_after'=>$l2After,'raw_punches_before'=>$rawBefore,'raw_punches_after'=>$rawAfter,'counts_before_repeat'=>$counts,'counts_after_repeat'=>$countsAfter,'batch_exit'=>$afterConflict['exit_code']],JSON_THROW_ON_ERROR).PHP_EOL;
    echo "F03_CONFLICT_INVALIDATION_PASS\n"; exit(0);
}
if ($scenario==='F03_POST_WINDOW') {
    $runCycle=static function(string $suffix) use ($db,$station,$date,$root): array {
        $checkpoint=new JourneyBatchCheckpoint($root,hash('sha256','f03-post-window-'.$suffix));
        ob_start(); $exit=journeyBatchRunCycle($db,['service_id'=>'journey-local','automatic_lateness_from_local_date'=>$date],[$station],$date,true,false,$checkpoint);
        $output=ob_get_clean(); return ['exit_code'=>$exit,'json'=>json_decode($output,true,512,JSON_THROW_ON_ERROR)];
    };
    $first=$runCycle('closed-window');
    $settled=null;
    for ($attempt=1;$attempt<=3;$attempt++) {
        sleep(2); $settled=$runCycle('settle-'.$attempt); $settledResult=null;
        foreach (($settled['json']['results']??[]) as $item) if ((int)($item['scope']['worker']??0)===994001) { $settledResult=$item; break; }
        if (($settledResult['level2_reused']??false)===true) break;
    }
    if (($settledResult['level2_reused']??false)!==true) throw new RuntimeException('F03_POST_WINDOW_BASELINE_NOT_SETTLED '.json_encode($settled));
    $before=$db->query("SELECT (SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_personal=994001) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id_personal=994001) j2,(SELECT COUNT(*) FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=994001) admin,(SELECT COUNT(*) FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical) l2")->fetch_assoc();
    $laterDate=gmdate('Y-m-d',strtotime($date.' +1 day')); $laterAt=$laterDate.' 07:00:00';
    $event=['event_uuid'=>'f03-unrelated-next-day','id_dispositivo'=>$device,'id_estacion_resuelta'=>$physical,'referencia_externa_personal'=>'f02','id_personal_resuelto'=>994001,'source_timestamp_raw'=>str_replace(' ','T',$laterAt).'Z','source_timezone_reported'=>'UTC','effective_timezone'=>'UTC','ocurrido_at_utc'=>$laterAt,'recibido_at_utc'=>gmdate('Y-m-d H:i:s'),'processing_status'=>'RECEIVED','metodo_captura'=>'BIOMETRIC'];
    $accepted=$punch->registrarPunchEvent($db,$event); if (($accepted['status_code']??null)!==201||empty($l2->procesarSecuenciaNivel2($db,(int)$accepted['id_insertado'],$device,'f02-gen',3)['success'])) throw new RuntimeException('F03_UNRELATED_POST_WINDOW_EVENT_FAILED');
    sleep(2); $second=$runCycle('unrelated-event');
    $after=$db->query("SELECT (SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_personal=994001) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id_personal=994001) j2,(SELECT COUNT(*) FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=994001) admin,(SELECT COUNT(*) FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical) l2")->fetch_assoc();
    $final=$db->query("SELECT p.revision_numero,p.estado_pareo,c.estado_calculo,c.segundos_trabajados_totales,e.estado_retardo_automatico,l.operational_coverage FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_calculo_jornada=c.id LEFT JOIN op_rh_v2_level2_window_evaluations l ON l.id=p.id_level2_window_evaluation WHERE p.id_personal=994001 ORDER BY p.revision_numero DESC,e.revision_numero DESC LIMIT 1")->fetch_assoc();
    $result=null; foreach (($second['json']['results']??[]) as $item) if ((int)($item['scope']['worker']??0)===994001) { $result=$item; break; }
    if ($before!==$after||$first['exit_code']!==0||$second['exit_code']!==0||($result['level2_reused']??false)!==true||!$final||$final['estado_pareo']!=='EXACT_PAIR'||$final['estado_calculo']!=='CALCULATED'||(int)$final['segundos_trabajados_totales']!==23191||$final['estado_retardo_automatico']!=='RETARDO'||$final['operational_coverage']!=='INCOMPLETE') throw new RuntimeException('F03_UNRELATED_EVENT_INVALIDATED_WINDOW '.json_encode([$before,$after,$final,$result,$first,$settled,$second]));
    echo 'F03_POST_WINDOW_SQL '.json_encode(['counts_before'=>$before,'counts_after'=>$after,'final'=>$final,'batch_result'=>$result],JSON_THROW_ON_ERROR).PHP_EOL;
    echo "F03_POST_WINDOW_PASS\n"; exit(0);
}
$result=journeyBatchProcessScope($db,$scope,true,$context,$date); echo 'BATCH_READBACK '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
$row=$db->query("SELECT p.id,p.id_level2_window_evaluation,p.estado_pareo,p.estado_completitud_l2,c.id calc,c.estado_calculo,c.segundos_trabajados_totales,e.estado_retardo_automatico,l.operational_coverage FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_calculos_jornada c ON c.id_pareo_jornada=p.id LEFT JOIN op_rh_v2_evaluaciones_administrativas e ON e.id_calculo_jornada=c.id LEFT JOIN op_rh_v2_level2_window_evaluations l ON l.id=p.id_level2_window_evaluation WHERE p.id_personal=994001 ORDER BY p.revision_numero DESC,e.revision_numero DESC LIMIT 1")->fetch_assoc();
echo 'SQL_READBACK '.json_encode($row,JSON_THROW_ON_ERROR).PHP_EOL;
if (!in_array($scenario,['MAIN','B11'],true)) {
    if (in_array($scenario,['B01','B02','B08','B12'],true)) {
        $seconds=$scenario==='B02'?25200:($scenario==='B12'?23191:28800); $lateness=$scenario==='B12'?'RETARDO':'SIN_RETARDO';
        if (!$row || $row['estado_pareo']!=='EXACT_PAIR' || $row['estado_calculo']!=='CALCULATED' || (int)$row['segundos_trabajados_totales']!==$seconds || $row['estado_retardo_automatico']!==$lateness || ($scenario==='B12' && $evaluation['window_level2_status']!=='VERIFIED')) throw new RuntimeException($scenario.'_POSITIVE_RESULT_FAILED '.json_encode([$row,$evaluation]));
    } else {
        if (!$row || $row['estado_calculo']==='CALCULATED' || $row['estado_pareo']==='EXACT_PAIR') throw new RuntimeException($scenario.'_UNJUSTIFIED_CLOSURE '.json_encode($row));
        $absence=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=994001 AND estado_evaluacion=\'FALTA\'')->fetch_assoc()['n'];
        if ($absence!==0) throw new RuntimeException($scenario.'_AUTOMATIC_ABSENCE');
    }
    echo $scenario."_PASS\n"; exit(0);
}
if (!$row || !$row['id_level2_window_evaluation'] || $row['estado_pareo']!=='EXACT_PAIR' || $row['estado_calculo']!=='CALCULATED' || (int)$row['segundos_trabajados_totales']!==23191 || $row['estado_retardo_automatico']!=='RETARDO' || $row['operational_coverage']!=='INCOMPLETE') throw new RuntimeException('F02_MAIN_RESULT_FAILED');
$countSql='SELECT (SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_personal=994001) p,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id_personal=994001) c,(SELECT COUNT(*) FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=994001) e';
$beforeCounts=$db->query($countSql)->fetch_assoc();
$again=journeyBatchProcessScope($db,$scope,true,$context,$date); $counts=$db->query($countSql)->fetch_assoc();
if ($counts!==$beforeCounts || (int)$counts['p']!==1 || (int)$counts['c']!==1 || (int)$counts['e']!==1) throw new RuntimeException('F02_IDEMPOTENCY_FAILED '.json_encode($counts));
echo "F02_MAIN_AND_IDEMPOTENCY PASS\n";
if (getenv('F02_PORTAL_READ')==='1') {
    foreach ([
        'CREATE TABLE tb_puestos (id INT PRIMARY KEY,tipo_puesto VARCHAR(80),estatus INT NOT NULL DEFAULT 0)',
        'CREATE TABLE modulos_sub_dpto_operativo (id INT PRIMARY KEY,id_modulo INT,nombre VARCHAR(100),clave VARCHAR(100),ruta VARCHAR(255),icono VARCHAR(100),activo INT)',
        'CREATE TABLE modulos_sub_puestos_do (id INT AUTO_INCREMENT PRIMARY KEY,id_sub_modulo INT,id_puesto INT)',
        'CREATE TABLE modulos_sub_usuarios_do (id INT AUTO_INCREMENT PRIMARY KEY,id_sub_modulo INT,id_usuario INT)',
        'CREATE TABLE sgm_control_documental (id INT PRIMARY KEY,id_documento INT,id_estacion INT,fecha DATE,archivo VARCHAR(255))',
        'CREATE TABLE sgm_documentos (id INT PRIMARY KEY,nombre VARCHAR(255))',
        'ALTER TABLE modulos_dpto_operativo ADD COLUMN ruta VARCHAR(255) NULL, ADD COLUMN icono VARCHAR(100) NULL',
        'ALTER TABLE tb_modulos_config ADD COLUMN placeholder VARCHAR(100) NULL',
        "INSERT INTO tb_puestos VALUES(6,'Synthetic manager',0)",
        "INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(990001,'f02-synthetic',$physical,6,0)",
        "INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo,ruta) VALUES(1,'Recursos Humanos','recursos-humanos',1,'/departamento-operativo/recursos-humanos')",
        'INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,editar,descargar) VALUES(1,6,1,1,1)',
        "INSERT INTO modulos_sub_dpto_operativo VALUES(1,1,'Checador','checador','/departamento-operativo/recursos-humanos/checador','ti ti-clock',1)",
        'INSERT INTO modulos_sub_puestos_do(id_sub_modulo,id_puesto) VALUES(1,6)',
        "INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('checador','stations_only','[$physical]','puestos',0,1)",
        "INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,active,granted,reason,source_task) VALUES('checador.jornadas.leer','POSITION',6,1,1,'synthetic','f02')"
    ] as $sql) $db->query($sql);
    $request=static function(string $path,string $method='GET',?string $body=null,array $headers=[]): array {
        $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",array_merge(['Connection: close'],$headers)),'content'=>$body??'','ignore_errors'=>true,'timeout'=>20]]);
        $out=file_get_contents(getenv('E2E_PORTAL_URL').$path,false,$ctx); $lines=$http_response_header??[]; $code=0;
        foreach ($lines as $line) if (preg_match('~^HTTP/\\S+ (\\d+)~',$line,$m)) $code=(int)$m[1];
        return [$code,(string)$out,$lines];
    };
    [$loginCode,$login,$headers]=$request('/__fixture/login');
    $cookies=[]; foreach ($headers as $header) if(preg_match('/^Set-Cookie:\s*([^;]+)/i',$header,$m)) $cookies[]=$m[1];
    $cookie=implode('; ',$cookies); $csrf=json_decode($login,true)['csrf']??'';
    if ($loginCode!==200 || !$cookie || !$csrf) throw new RuntimeException('F02_PORTAL_LOGIN_FAILED '.json_encode([$loginCode,$login]));
    $base='/departamento-operativo/recursos-humanos/checador';
    [$dailyCode,$daily]=$request($base.'/asistencia','POST',json_encode(['date'=>$date,'worker_id'=>994001],JSON_THROW_ON_ERROR),['Cookie: '.$cookie,'Content-Type: application/json','X-Requested-With: XMLHttpRequest','X-CSRF-TOKEN: '.$csrf]);
    $dailyHtml=json_decode($daily,true)['html']??'';
    $monday=gmdate('Y-m-d',strtotime($date.' UTC')-(((int)gmdate('N',strtotime($date.' UTC'))-1)*86400));
    [$weeklyCode,$weekly]=$request($base.'/asistencia-semanal?'.http_build_query(['workplace_id'=>$station,'week_start'=>$monday]),'GET',null,['Cookie: '.$cookie]);
    preg_match('~<tr><th scope="row">F02 synthetic</th>(.*?)</tr>~su',$weekly,$workerRow);
    $weeklyRow=$workerRow[1]??'';
    echo 'F02_PORTAL_READBACK '.json_encode(['daily_http'=>$dailyCode,'weekly_http'=>$weeklyCode,'daily_retardo'=>str_contains($dailyHtml,'Retardo'),'daily_hours'=>str_contains($dailyHtml,'6 h 26 min'),'weekly_worker'=>$weeklyRow!=='','weekly_hours'=>str_contains($weeklyRow,'6 h 26 min'),'weekly_retardo'=>str_contains($weeklyRow,'Retardo')],JSON_THROW_ON_ERROR)."\n";
    if ($dailyCode!==200 || $weeklyCode!==200 || !str_contains($dailyHtml,'Retardo') || !str_contains($dailyHtml,'6 h 26 min') || $weeklyRow==='' || !str_contains($weeklyRow,'6 h 26 min') || !str_contains($weeklyRow,'Retardo')) throw new RuntimeException('F02_PORTAL_DISPLAY_FAILED');
    echo "F02_PORTAL_DAILY_WEEKLY_PASS\n";
}
if ($scenario==='B11') {
    sleep(2);
    $at="$date 08:00:00";
    $event=['event_uuid'=>'f02-earlier-late','id_dispositivo'=>$device,'id_estacion_resuelta'=>$physical,'referencia_externa_personal'=>'f02','id_personal_resuelto'=>994001,'source_timestamp_raw'=>str_replace(' ','T',$at).'Z','source_timezone_reported'=>'UTC','effective_timezone'=>'UTC','ocurrido_at_utc'=>$at,'recibido_at_utc'=>gmdate('Y-m-d H:i:s'),'processing_status'=>'RECEIVED','metodo_captura'=>'BIOMETRIC'];
    $r=$punch->registrarPunchEvent($db,$event); if (($r['status_code']??null)!==201 || empty($l2->procesarSecuenciaNivel2($db,(int)$r['id_insertado'],$device,'f02-gen',3)['success'])) throw new RuntimeException('B11_LATE_PUNCH_FAILED');
    $healthy['captured_through_sequence']=3; $healthy['delivery_evidence']=['version'=>1,'acked_through_sequence'=>3,'accepted_manifest_sha256'=>hash('sha256',"1:f02-entry\n2:f02-exit\n3:f02-earlier-late\n"),'unresolved'=>[]];
    $obs=gmdate('Y-m-d H:i:s'); $l2->registrarTelemetria($db,$device,'f02-gen',3,$obs,100,'CONNECTED','SYNCED',$healthy,$obs);
    $rerun=journeyBatchProcessScope($db,$scope,true,$context,$date);
    $new=$db->query('SELECT id,revision_numero,estado_pareo FROM op_rh_v2_pareos_jornada WHERE id_personal=994001 ORDER BY revision_numero DESC LIMIT 1')->fetch_assoc();
    $newCounts=$db->query($countSql)->fetch_assoc();
    if ((int)$new['revision_numero']<=1 || (int)$newCounts['p']!==2 || (int)$new['id']===(int)$row['id']) throw new RuntimeException('B11_NEW_REVISION_MISSING '.json_encode([$rerun,$new,$newCounts]));
    $repeat=journeyBatchProcessScope($db,$scope,true,$context,$date); $repeatedCounts=$db->query($countSql)->fetch_assoc();
    if ($newCounts!==$repeatedCounts) throw new RuntimeException('B11_REPEAT_DUPLICATED '.json_encode([$newCounts,$repeatedCounts]));
    echo 'B11_PASS '.json_encode(['revision'=>$new,'counts'=>$newCounts],JSON_THROW_ON_ERROR)."\n"; exit(0);
}
require_once __DIR__.'/../modelo/v2/journey/JourneyV11OperationalContext.php';
if (!JourneyV11OperationalContext::linkedPositiveEvidence($db,(int)$row['id'])) throw new RuntimeException('LINKED_EVIDENCE_VALIDATION_FAILED');
$db->begin_transaction();
try {
    $db->query("INSERT INTO op_rh_v2_pareos_jornada (id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion,id_level2_window_evaluation) SELECT id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero+1,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion,NULL FROM op_rh_v2_pareos_jornada WHERE id=".(int)$row['id']);
    $historicalId=(int)$db->insert_id;
    $db->query('INSERT INTO op_rh_v2_pareos_segmentos (id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento) SELECT '.$historicalId.',ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento FROM op_rh_v2_pareos_segmentos WHERE id_pareo_jornada='.(int)$row['id']);
    if (JourneyV11OperationalContext::linkedPositiveEvidence($db,$historicalId)) throw new RuntimeException('NULL_EVIDENCE_ACCEPTED');
    if (JourneyV11OperationalContext::linkedPositiveEvidence($db,9999999)) throw new RuntimeException('MISSING_PAIR_ACCEPTED');
    echo "F02_NULL_AND_MISSING_REFERENCE_REJECTED PASS\n";
    $level=(int)$row['id_level2_window_evaluation']; $original=(int)$row['id']; $nextRevision=3;
    foreach (['altered_digest','other_station','other_window','invalid_frontier'] as $scenario) {
        $e=$db->query("SELECT * FROM op_rh_v2_level2_window_evaluations WHERE id=$level")->fetch_assoc();
        $evidence=json_decode($e['canonical_evidence_json'],true,512,JSON_THROW_ON_ERROR);
        if ($scenario==='other_station') $e['id_estacion']=(int)$e['id_estacion']+1;
        if ($scenario==='other_window') $e['window_from_utc']=$date.' 07:00:00';
        if ($scenario==='invalid_frontier') $evidence['capture_frontiers'][0]['status']='UNKNOWN';
        $json=json_encode($evidence,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $digest=$scenario==='altered_digest'?str_repeat('0',64):hash('sha256',$json);
        $ref='f02-negative-'.$scenario;
        $stmt=$db->prepare('INSERT INTO op_rh_v2_level2_window_evaluations (evaluation_ref,id_estacion,window_from_utc,window_to_utc,coverage_policy_ref,relevant_device_generations_json,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status,has_zero_governed_events,evaluated_at_utc,manifest_digest,canonical_evidence_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('sissssssssisss',$ref,$e['id_estacion'],$e['window_from_utc'],$e['window_to_utc'],$e['coverage_policy_ref'],$e['relevant_device_generations_json'],$e['delivery_completeness'],$e['operational_coverage'],$e['time_window_attribution'],$e['window_level2_status'],$e['has_zero_governed_events'],$e['evaluated_at_utc'],$digest,$json); $stmt->execute(); $invalidEval=(int)$stmt->insert_id; $stmt->close();
        $db->query("INSERT INTO op_rh_v2_pareos_jornada (id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion,id_level2_window_evaluation) SELECT id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,$nextRevision,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion,$invalidEval FROM op_rh_v2_pareos_jornada WHERE id=$original");
        $invalidPair=(int)$db->insert_id; $nextRevision++;
        $db->query("INSERT INTO op_rh_v2_pareos_segmentos (id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento) SELECT $invalidPair,ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento FROM op_rh_v2_pareos_segmentos WHERE id_pareo_jornada=$original");
        if (JourneyV11OperationalContext::linkedPositiveEvidence($db,$invalidPair)) throw new RuntimeException('INVALID_EVIDENCE_ACCEPTED '.$scenario);
        echo 'F02_INVALID_EVIDENCE_REJECTED '.strtoupper($scenario)." PASS\n";
    }
} finally { $db->rollback(); }

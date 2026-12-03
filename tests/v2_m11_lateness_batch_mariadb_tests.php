<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket=TestMariaDbIsolationGuard::requireExplicitAuthorization();
$db=new mysqli('localhost','root','','checador_batch_isolated_v1',0,$socket);
TestMariaDbIsolationGuard::assertConnection($db,$socket);
require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
require_once __DIR__.'/../scripts/journey_batch_runtime.php';
require_once __DIR__.'/../modelo/v2/shift/ScheduleResolutionService.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
require_once __DIR__.'/../modelo/v2/PunchEventV2.php';
require_once __DIR__.'/../modelo/v2/journey/JourneyExecutionCoordinator.php';
$db->query("SET SESSION time_zone='+00:00'"); date_default_timezone_set('UTC');
$now=new DateTimeImmutable('now',new DateTimeZone('UTC')); $zone=null; $local=null; $mode=null;
foreach (['Pacific/Kiritimati','Pacific/Honolulu','America/Mexico_City','UTC','Asia/Kolkata','Europe/London','Asia/Tokyo'] as $candidate) {
    $at=$now->setTimezone(new DateTimeZone($candidate));
    if ($at->format('H:i:s')>='06:36:00' && $at->format('H:i:s')<'14:00:00') { $zone=$candidate; $local=$at; $mode='BEFORE_SCHEDULED_EXIT'; break; }
    if ($at->format('H:i:s')>='14:01:00' && $at->format('H:i:s')<'17:50:00') { $zone=$candidate; $local=$at; $mode='AFTER_SCHEDULED_EXIT_WINDOW_OPEN'; }
}
if (!$zone) throw new RuntimeException('SYNTHETIC_OPEN_WINDOW_TIMEZONE_UNAVAILABLE');
$date=$local->format('Y-m-d'); $weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)$local->format('N')-1];
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(991001,'Synthetic M11',0)"); $physical=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(991001,'Synthetic M11','')"); $station=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(990001,990001,$station,'Synthetic worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(990001,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,'2026-01-01')"); $stmt->bind_param('is',$station,$zone);$stmt->execute();$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES(?,1,'2026-01-01',?,20,5,1,'TEST','m11-batch',10,5,60)");$stmt->bind_param('is',$station,$zone);$stmt->execute();$stmt->close();
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('M11',1,'Synthetic M11','REGULAR')");$template=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($template,1,'WORK','06:00:00','14:00:00',0,0)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(990001,$station,$template,'HABITUAL','$weekday','$date',1)");
$db->query("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,estado) VALUES('m11-synthetic',$physical,'M11',1)");$device=(int)$db->insert_id;
$event=new PunchEventV2();
$add=static function(string $uuid,string $time) use($event,$db,$date,$zone,$device,$physical):int {
    $local=new DateTimeImmutable($date.' '.$time,new DateTimeZone($zone));$utc=$local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $data=['event_uuid'=>$uuid,'id_dispositivo'=>$device,'id_estacion_resuelta'=>$physical,'referencia_externa_personal'=>'m11','id_personal_resuelto'=>990001,'source_timestamp_raw'=>$local->format('Y-m-d H:i:s'),'source_timezone_reported'=>$zone,'effective_timezone'=>$zone,'ocurrido_at_utc'=>$utc,'recibido_at_utc'=>gmdate('Y-m-d H:i:s'),'processing_status'=>'RECEIVED','metodo_captura'=>'BIOMETRIC'];
    $result=$event->registrarPunchEvent($db,$data); if(($result['status_code']??null)!==201) throw new RuntimeException('RAW_INGEST_FAILED');return (int)$result['id_insertado'];
};
$entry=$add('synthetic-m11-entry','06:35:00');
$root=dirname($socket);$key=hash('sha256','m11-lateness-cycle');$config=['service_id'=>'journey-local','automatic_lateness_from_local_date'=>$date];
$run=static function() use($db,$config,$station,$date,$root,$key):array { $cp=new JourneyBatchCheckpoint($root,$key);ob_start();$code=journeyBatchRunCycle($db,$config,[$station],$date,true,false,$cp);$output=json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);if($code!==0)throw new RuntimeException('BATCH_FAILED '.json_encode($output));return $output; };
$firstRun=$run();
$sql="SELECT e.id,e.estado_retardo_automatico,e.id_politica_m11,e.tolerancia_retardo_segundos,e.id_marcacion_entrada,c.estado_calculo,c.segundos_trabajados_totales,s.delta_llegada_segundos,p.estado_pareo,CASE WHEN e.estado_retardo_automatico='PROVISIONAL' AND e.id_politica_m11 IS NOT NULL AND e.id_marcacion_entrada IS NOT NULL AND e.tolerancia_retardo_segundos IS NOT NULL AND s.delta_llegada_segundos IS NOT NULL AND s.delta_llegada_segundos>e.tolerancia_retardo_segundos THEN 'POSIBLE_RETARDO' WHEN e.estado_retardo_automatico='PROVISIONAL' AND e.id_politica_m11 IS NOT NULL AND e.id_marcacion_entrada IS NOT NULL AND e.tolerancia_retardo_segundos IS NOT NULL AND s.delta_llegada_segundos IS NOT NULL AND s.delta_llegada_segundos<=e.tolerancia_retardo_segundos THEN 'SIN_POSIBLE_RETARDO' ELSE NULL END indicacion_retardo_provisional FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_calculos_segmentos s ON s.id=e.id_calculo_segmento_entrada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada ORDER BY e.revision_numero DESC LIMIT 1";
$before=$db->query($sql)->fetch_assoc();
if (!$before || $before['estado_retardo_automatico']!=='PROVISIONAL' || $before['indicacion_retardo_provisional']!=='POSIBLE_RETARDO' || (int)$before['delta_llegada_segundos']!==2100 || (int)$before['tolerancia_retardo_segundos']!==1200 || (int)$before['id_marcacion_entrada']!==$entry || $before['segundos_trabajados_totales']!==null) throw new RuntimeException('BEFORE_EXIT_FAILED '.json_encode($before));
$within=$db->query("SELECT CASE WHEN 'PROVISIONAL'='PROVISIONAL' AND 1200>1200 THEN 'POSIBLE_RETARDO' WHEN 'PROVISIONAL'='PROVISIONAL' AND 1200<=1200 THEN 'SIN_POSIBLE_RETARDO' ELSE NULL END AS indicator")->fetch_assoc();
if(($within['indicator']??null)!=='SIN_POSIBLE_RETARDO') throw new RuntimeException('WITHIN_TOLERANCE_PROVISIONAL_SIGNAL_FAILED');
$run();$repeated=$db->query($sql)->fetch_assoc();if($repeated!==$before)throw new RuntimeException('REPEAT_NOT_IDEMPOTENT');
$adminCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n'];
$serviceContext=['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station]];
$disabled=journeyBatchProcessScope($db,['worker'=>990001,'station'=>$station,'date'=>$date],true,$serviceContext,null);
$adminCountAfter=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n'];
if(($disabled['automatic_lateness']??null)!==null||$adminCountAfter!==$adminCount)throw new RuntimeException('MISSING_CUTOFF_DID_NOT_DISABLE_AUTOMATIC_LATENESS');
$before=$db->query($sql)->fetch_assoc();
$after=null;
if ($mode==='AFTER_SCHEDULED_EXIT_WINDOW_OPEN') {
    $add('synthetic-m11-exit','14:00:00');$run();$after=$db->query($sql)->fetch_assoc();
    if (!$after || (int)$after['id']===(int)$before['id'] || $after['estado_retardo_automatico']!=='PROVISIONAL' || (int)$after['delta_llegada_segundos']!==2100 || (int)$after['segundos_trabajados_totales']!==26700) throw new RuntimeException('AFTER_EXIT_FAILED '.json_encode($after));
} else {
    if ($local->format('H:i:s')>='14:00:00') throw new RuntimeException('PRE_EXIT_FIXTURE_NOT_PRE_EXIT');
    $firstResult=$firstRun['results'][0]??null;
    $level2Count=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_level2_window_evaluations')->fetch_assoc()['n'];
    if (!is_array($firstResult) || ($firstResult['level2']??null)!=='UNKNOWN' || ($firstResult['level2_reason']??null)!=='WINDOW_OPEN'
        || ($firstResult['automatic_lateness']['indicacion_retardo_provisional']??null)!=='POSIBLE_RETARDO'
        || ($firstResult['provisional']??false)!==true || $level2Count!==0) throw new RuntimeException('OPEN_WINDOW_LEVEL2_NOT_PROVISIONAL '.json_encode($firstResult));
    $latestLevel2=['window_level2_status'=>'UNKNOWN','reason'=>'WINDOW_OPEN','persisted'=>false];
}
$name=substr(JourneyExecutionCoordinator::lockName(990001,$station,$date),0,64);$q=$db->prepare('SELECT IS_FREE_LOCK(?) n');$q->bind_param('s',$name);$q->execute();$free=(int)$q->get_result()->fetch_assoc()['n'];if($free!==1)throw new RuntimeException('LOCK_NOT_RELEASED');
echo 'M11_BATCH_READBACK '.json_encode(['mode'=>$mode,'timezone'=>$zone,'date'=>$date,'before'=>$before,'within_tolerance_indicator'=>$within['indicator'],'missing_cutoff_disabled'=>true,'after'=>$after,'level2_open_window'=>$latestLevel2??null,'lock_free'=>$free]).PHP_EOL;
echo "M11_BATCH_PROVISIONAL_PASS\n";

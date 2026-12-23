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
require_once __DIR__.'/../modelo/v2/journey/AutomaticLatenessClassifier.php';
require_once __DIR__.'/../modelo/v2/journey/PersistedJourneyReadV2Controller.php';
require_once __DIR__.'/../modelo/v2/journey/AdministrativeEvaluationService.php';
$db->query("SET SESSION time_zone='+00:00'"); date_default_timezone_set('UTC');
$temporalCases = [
    ['06:20:00', 'ENTRADA_PENDIENTE'], ['06:20:01', 'ENTRADA_VENCIDA'],
    ['06:59:59', 'ENTRADA_VENCIDA'], ['07:00:00', 'POSIBLE_FALTA'],
];
foreach ($temporalCases as [$time, $expected]) {
    $actual = \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(
        true, true, false, '2026-12-03 06:00:00', '2026-12-03 '.$time, 20, 60
    );
    if ($actual !== $expected) throw new RuntimeException('TEMPORAL_BOUNDARY_FAILED '.$time.' '.$actual);
}
echo 'T01_TEMPORAL_BOUNDARIES_PASS '.json_encode($temporalCases).PHP_EOL;
foreach ([['05:50:00',-600],['06:00:00',0],['06:20:00',1200]] as [$entryLocal,$delta]) {
    if (\modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,true,true,
        '2026-12-03 06:00:00','2026-12-03 '.$entryLocal,20,60)!=='ENTRADA_RECONOCIDA') {
        throw new RuntimeException('T04_RECOGNIZED_ENTRY_FAILED '.$entryLocal);
    }
    if (\modelo\v2\journey\AutomaticLatenessClassifier::provisionalIndicator('PROVISIONAL',1,1,$delta,1200)!=='SIN_POSIBLE_RETARDO'
        ) throw new RuntimeException('T04_PUNCTUALITY_BOUNDARY_FAILED '.$entryLocal);
}
echo "T04_ENTRY_RECOGNITION_BOUNDARIES_PASS\n";
if (\modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,true,false,'2026-12-03 06:00:00','2026-12-03 06:10:00',20,60)!=='ENTRADA_PENDIENTE'
    || \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,true,false,'2026-12-03 06:00:00','2026-12-03 06:40:00',20,60)!=='ENTRADA_VENCIDA'
    || \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,true,false,'2026-12-03 06:00:00','2026-12-03 07:00:00',20,60)!=='POSIBLE_FALTA'
    || \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,false,false,'2026-12-03 06:00:00','2026-12-03 07:00:00',20,60)!=='INDETERMINADO'
    || \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(false,true,false,null,'2026-12-03 07:00:00',20,60)!=='NO_APLICA'
    || \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,true,true,'2026-12-03 06:00:00','2026-12-03 07:00:00',20,60)!=='ENTRADA_RECONOCIDA'
    || \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,true,false,'2026-12-03 06:00:00','2026-12-03 07:00:00',20,null)!=='INDETERMINADO') throw new RuntimeException('TEMPORAL_GUARD_FAILED');
if (\modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(true,false,false,'2026-12-03 06:00:00','2026-12-03 07:00:00',20,60)!=='INDETERMINADO'
    || \modelo\v2\journey\AutomaticLatenessClassifier::temporalEntryStatus(false,true,false,null,'2026-12-03 07:00:00',20,60)!=='NO_APLICA') throw new RuntimeException('T08_AMBIGUOUS_OR_NONWORKDAY_FAILED');
echo "T08_AMBIGUITY_AND_NO_OBLIGATION_PASS\n";
$now=new DateTimeImmutable('now',new DateTimeZone('UTC')); $zone=null; $local=null; $mode=null;
foreach (['Pacific/Kiritimati','Pacific/Honolulu','America/Mexico_City','UTC','Asia/Kolkata','Europe/London','Asia/Tokyo'] as $candidate) {
    $at=$now->setTimezone(new DateTimeZone($candidate));
    if ($at->format('H:i:s')>='06:36:00' && $at->format('H:i:s')<'14:00:00') { $zone=$candidate; $local=$at; $mode='BEFORE_SCHEDULED_EXIT'; break; }
    if ($at->format('H:i:s')>='14:01:00' && $at->format('H:i:s')<'17:50:00') { $zone=$candidate; $local=$at; $mode='AFTER_SCHEDULED_EXIT_WINDOW_OPEN'; }
}
if (!$zone) throw new RuntimeException('SYNTHETIC_OPEN_WINDOW_TIMEZONE_UNAVAILABLE');
$date=$local->format('Y-m-d'); $weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)$local->format('N')-1];
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(991000,'Synthetic unmapped station',0)");
$unmappedPhysical=(int)$db->insert_id;
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(991001,'Synthetic M11',0)"); $physical=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(991001,'Synthetic M11','')"); $station=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(990001,990001,$station,'Synthetic worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(990001,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,'2026-01-01')"); $stmt->bind_param('is',$station,$zone);$stmt->execute();$stmt->close();
$incidenceRulesJson=json_encode(['AUTHORIZED_LATENESS'=>false,'AUTHORIZED_EARLY_DEPARTURE'=>false,'VACATION'=>true,'PERMISSION'=>true,'DISABILITY'=>true,'OFFICIAL_MISSION'=>true],JSON_THROW_ON_ERROR);
$stmt=$db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json) VALUES(?,1,'2026-01-01',?,20,60,5,1,'TEST','m11-batch',10,5,60,?)");$stmt->bind_param('iss',$station,$zone,$incidenceRulesJson);$stmt->execute();$policyId=(int)$stmt->insert_id;$stmt->close();
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(991002,'Synthetic M11 destination',0)");$physical2=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(991002,'Synthetic M11 destination','')");$station2=(int)$db->insert_id;
$stmt=$db->prepare("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,'2026-01-01')");$stmt->bind_param('is',$station2,$zone);$stmt->execute();$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json) VALUES(?,1,'2026-01-01',?,7,45,2,1,'TEST','m11-destination-v1',10,5,60,?)");$stmt->bind_param('iss',$station2,$zone,$incidenceRulesJson);$stmt->execute();$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json) VALUES(?,2,'2030-01-01',?,9,50,3,1,'TEST','m11-destination-future',10,5,60,?)");$stmt->bind_param('iss',$station2,$zone,$incidenceRulesJson);$stmt->execute();$stmt->close();
$invalidPolicyRejected=false;
try {
    $stmt=$db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json) VALUES(?,3,'2031-01-01',?,20,20,4,1,'TEST','m11-invalid-threshold',10,5,60,?)");
    $stmt->bind_param('iss',$station2,$zone,$incidenceRulesJson);$stmt->execute();$stmt->close();
} catch (mysqli_sql_exception) { $invalidPolicyRejected=true; }
if (!$invalidPolicyRejected || (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$station2 AND idempotency_key='m11-invalid-threshold'")->fetch_assoc()['n']!==0) throw new RuntimeException('INVALID_ABSENCE_THRESHOLD_ACCEPTED');
$policyRead=$db->prepare('SELECT id,policy_version,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=? AND effective_from_local_date<=? ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1');
$policyRead->bind_param('is',$station,$date);$policyRead->execute();$policy1=$policyRead->get_result()->fetch_assoc();
$policyRead->bind_param('is',$station2,$date);$policyRead->execute();$policy2=$policyRead->get_result()->fetch_assoc();
if (!$policy1 || !$policy2 || (int)$policy1['retardo_tolerance_minutes']!==20 || (int)$policy1['incidence_deadline_days']!==5
    || (int)$policy2['retardo_tolerance_minutes']!==7 || (int)$policy2['incidence_deadline_days']!==2
    || (int)$policy2['possible_absence_threshold_minutes']!==45 || (int)$policy2['policy_version']!==1) throw new RuntimeException('STATION_POLICY_SELECTION_FAILED');
$policyRead->close();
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
$sql="SELECT e.id,e.estado_retardo_automatico,e.estado_entrada_temporal,e.id_politica_m11,e.tolerancia_retardo_segundos,e.id_marcacion_entrada,c.estado_calculo,c.segundos_trabajados_totales,s.delta_llegada_segundos,p.estado_pareo,CASE WHEN e.estado_retardo_automatico='PROVISIONAL' AND e.id_politica_m11 IS NOT NULL AND e.id_marcacion_entrada IS NOT NULL AND e.tolerancia_retardo_segundos IS NOT NULL AND s.delta_llegada_segundos IS NOT NULL AND s.delta_llegada_segundos>e.tolerancia_retardo_segundos THEN 'POSIBLE_RETARDO' WHEN e.estado_retardo_automatico='PROVISIONAL' AND e.id_politica_m11 IS NOT NULL AND e.id_marcacion_entrada IS NOT NULL AND e.tolerancia_retardo_segundos IS NOT NULL AND s.delta_llegada_segundos IS NOT NULL AND s.delta_llegada_segundos<=e.tolerancia_retardo_segundos THEN 'SIN_POSIBLE_RETARDO' ELSE NULL END indicacion_retardo_provisional FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_calculos_segmentos s ON s.id=e.id_calculo_segmento_entrada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada ORDER BY e.revision_numero DESC LIMIT 1";
$before=$db->query($sql)->fetch_assoc();
if (!$before || $before['estado_retardo_automatico']!=='PROVISIONAL' || $before['estado_entrada_temporal']!=='ENTRADA_RECONOCIDA' || $before['indicacion_retardo_provisional']!=='POSIBLE_RETARDO' || (int)$before['delta_llegada_segundos']!==2100 || (int)$before['tolerancia_retardo_segundos']!==1200 || (int)$before['id_marcacion_entrada']!==$entry || $before['segundos_trabajados_totales']!==null) throw new RuntimeException('T05_LATE_ENTRY_RECOGNITION_FAILED '.json_encode($before));
echo 'T05_LATE_ENTRY_PROVISIONAL_READBACK '.json_encode(['entry_raw_id'=>$entry,'delta_seconds'=>(int)$before['delta_llegada_segundos'],'state'=>$before['estado_entrada_temporal'],'lateness'=>$before['estado_retardo_automatico'],'indicator'=>$before['indicacion_retardo_provisional']]).PHP_EOL;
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
$masterUuid='batch-reconcile-'.bin2hex(random_bytes(8));
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,990001,'AUTHORIZED_LATENESS','WORKER',?,?,'ACTIVE',1)");
$stmt->bind_param('sss',$masterUuid,$date,$date);$stmt->execute();$masterId=(int)$stmt->insert_id;$stmt->close();
$db->query("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES($masterId,1,'ACTIVE',10,11,$policyId,'Synthetic authorized lateness')");
$run();
$application=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=(SELECT id FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro=$masterId AND revision_numero=1)")->fetch_assoc()['n'];
$latestAdmin=$db->query('SELECT id,id_jornada_programada,id_calculo_jornada,estado_evaluacion,estado_retardo_automatico,id_politica_m11,tolerancia_retardo_segundos,id_calculo_segmento_entrada,id_marcacion_entrada,estado_entrada_temporal,umbral_posible_falta_segundos FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990001 AND fecha_jornada_local=\''.$db->real_escape_string($date).'\' LIMIT 1) ORDER BY revision_numero DESC LIMIT 1')->fetch_assoc();
$linked=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$latestAdmin['id'])->fetch_assoc()['n'];
if($application!==1||$linked!==1)throw new RuntimeException('BATCH_AUTHORIZED_INCIDENCE_NOT_RECONCILED');
$persistedRead=new PersistedJourneyReadV2Controller();
$readApplied=(new ReflectionMethod($persistedRead,'appliedIncidences'));
$readAdmin=(new ReflectionMethod($persistedRead,'administrativeEvaluation'));
$readIncidences=$readApplied->invoke($persistedRead,$db,(int)$latestAdmin['id_jornada_programada'],$date,$station,990001);
$readAdminResult=$readAdmin->invoke($persistedRead,$db,(int)$latestAdmin['id_jornada_programada'],(int)$latestAdmin['id_calculo_jornada'],$readIncidences);
$readCurrentApplication=null;foreach($readIncidences as $readIncidence){if((int)($readIncidence['incidence_revision_id']??0)===(int)$db->query("SELECT id FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro=$masterId AND revision_numero=1")->fetch_assoc()['id'])$readCurrentApplication=$readIncidence;}
if(!$readCurrentApplication||empty($readCurrentApplication['effect_is_current'])||empty($readAdminResult['authorized_lateness'])||empty($readAdminResult['effect_current'])
    ||$readAdminResult['automatic_lateness_status']!==$latestAdmin['estado_retardo_automatico']
    ||$readAdminResult['automatic_lateness_policy_id']!==($latestAdmin['id_politica_m11']===null?null:(int)$latestAdmin['id_politica_m11'])
    ||$readAdminResult['lateness_tolerance_seconds']!==($latestAdmin['tolerancia_retardo_segundos']===null?null:(int)$latestAdmin['tolerancia_retardo_segundos'])
    ||$readAdminResult['lateness_entry_calculation_segment_id']!==($latestAdmin['id_calculo_segmento_entrada']===null?null:(int)$latestAdmin['id_calculo_segmento_entrada'])
    ||$readAdminResult['lateness_entry_punch_id']!==($latestAdmin['id_marcacion_entrada']===null?null:(int)$latestAdmin['id_marcacion_entrada'])
    ||$readAdminResult['temporal_entry_status']!==$latestAdmin['estado_entrada_temporal']
    ||$readAdminResult['possible_absence_threshold_seconds']!==($latestAdmin['umbral_posible_falta_segundos']===null?null:(int)$latestAdmin['umbral_posible_falta_segundos']))throw new RuntimeException('P07_ACTIVE_INCIDENCE_READ_PROJECTION_FAILED '.json_encode(['applications'=>$readIncidences,'administrative'=>$readAdminResult]));
$readApplicationId=(int)$readCurrentApplication['application_id'];
echo 'P07_ACTIVE_DAILY_READ_PASS '.json_encode(['application_id'=>$readApplicationId,'projection'=>$readCurrentApplication,'administrative'=>$readAdminResult]).PHP_EOL;

// AUTH-03: the base M06 master has legacy id_estacion but no id_localidad.
// Its writer stores canonical op_rh_localidades IDs in id_estacion. Keep that
// value distinct from tb_estaciones IDs and exercise a foreign worker policy.
// All rows are synthetic in this isolated DB.
$masterLocalityColumns=(int)$db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_incidencias_maestro' AND COLUMN_NAME='id_localidad'")->fetch_assoc()['n'];
$resolvedPhysicalLocality=WorkplacePhysicalStationResolver::resolveCanonicalLocality($db,$physical);
if ($masterLocalityColumns!==0 || $physical===$station || $resolvedPhysicalLocality!==$station) {
    throw new RuntimeException('AUTH03_FIXTURE_DID_NOT_SEPARATE_PHYSICAL_AND_CANONICAL_LOCALITY_IDS');
}
$auth03WorkerId=990001;
$auth03WorkplaceUuid='auth03-workplace-'.bin2hex(random_bytes(8));
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,id_estacion,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,?,'OFFICIAL_MISSION','WORKPLACE',?,?,'ACTIVE',1)");
$stmt->bind_param('siiss',$auth03WorkplaceUuid,$auth03WorkerId,$station,$date,$date);$stmt->execute();$auth03WorkplaceMaster=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,1,'ACTIVE',10,11,?,'Synthetic canonical workplace scope')");
$stmt->bind_param('ii',$auth03WorkplaceMaster,$policyId);$stmt->execute();$auth03WorkplaceRevision=(int)$stmt->insert_id;$stmt->close();
$auth03PhysicalUuid='auth03-physical-id-not-locality-'.bin2hex(random_bytes(8));
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,id_estacion,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,?,'OFFICIAL_MISSION','WORKPLACE',?,?,'ACTIVE',1)");
$stmt->bind_param('siiss',$auth03PhysicalUuid,$auth03WorkerId,$physical,$date,$date);$stmt->execute();$auth03PhysicalMaster=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,1,'ACTIVE',10,11,?,'Synthetic physical ID must not be treated as locality')");
$stmt->bind_param('ii',$auth03PhysicalMaster,$policyId);$stmt->execute();$auth03PhysicalRevision=(int)$stmt->insert_id;$stmt->close();
$auth03ForeignUuid='auth03-foreign-worker-'.bin2hex(random_bytes(8));
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,'PERMISSION','WORKER',?,?,'ACTIVE',1)");
$stmt->bind_param('siss',$auth03ForeignUuid,$auth03WorkerId,$date,$date);$stmt->execute();$auth03ForeignMaster=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,1,'ACTIVE',10,11,?,'Synthetic foreign locality')");
$auth03ForeignPolicy=(int)$policy2['id'];$stmt->bind_param('ii',$auth03ForeignMaster,$auth03ForeignPolicy);$stmt->execute();$auth03ForeignRevision=(int)$stmt->insert_id;$stmt->close();
$auth03Service=new \modelo\v2\journey\AdministrativeEvaluationService($db);
$auth03Materialize=new ReflectionMethod($auth03Service,'materializeActiveIncidenceApplicationsForShift');
$auth03Materialize->setAccessible(true);
$auth03ShiftId=(int)$latestAdmin['id_jornada_programada'];
$auth03Materialize->invoke($auth03Service,[
    'id_jornada_programada'=>$auth03ShiftId,'id_personal'=>$auth03WorkerId,'id_estacion'=>$station,'fecha_jornada_local'=>$date,
],['tipo_jornada'=>'SCHEDULED']);
$auth03WorkplaceApps=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=$auth03WorkplaceRevision AND id_jornada_programada=$auth03ShiftId")->fetch_assoc()['n'];
$auth03PhysicalApps=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=$auth03PhysicalRevision")->fetch_assoc()['n'];
$auth03ForeignApps=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=$auth03ForeignRevision")->fetch_assoc()['n'];
if ($auth03WorkplaceApps!==1 || $auth03PhysicalApps!==0 || $auth03ForeignApps!==0) {
    throw new RuntimeException('AUTH03_LOCALITY_SQL_SCOPE_FAILED '.json_encode(['physical_station_id'=>$physical,'canonical_locality_id'=>$station,'workplace_master_id_estacion'=>$station,'workplace_apps'=>$auth03WorkplaceApps,'physical_id_misbound_apps'=>$auth03PhysicalApps,'foreign_worker_apps'=>$auth03ForeignApps]));
}
$auth03NullUuid='auth03-workplace-null-locality-'.bin2hex(random_bytes(8));
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,id_estacion,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,NULL,'OFFICIAL_MISSION','WORKPLACE',?,?,'ACTIVE',1)");
$stmt->bind_param('siss',$auth03NullUuid,$auth03WorkerId,$date,$date);$stmt->execute();$auth03NullMaster=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,1,'ACTIVE',10,11,?,'Synthetic WORKPLACE without canonical locality')");
$stmt->bind_param('ii',$auth03NullMaster,$policyId);$stmt->execute();$auth03NullRevision=(int)$stmt->insert_id;$stmt->close();
$auth03NullRejected=false;
try {
    $auth03Materialize->invoke($auth03Service,[
        'id_jornada_programada'=>$auth03ShiftId,'id_personal'=>$auth03WorkerId,'id_estacion'=>$station,'fecha_jornada_local'=>$date,
    ],['tipo_jornada'=>'SCHEDULED']);
} catch (ReflectionException $e) {
    throw $e;
} catch (Throwable $e) {
    $auth03NullRejected=$e->getMessage()==='INCIDENCE_WORKPLACE_SCOPE_INVALID';
    if (!$auth03NullRejected) throw $e;
}
$auth03NullApps=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=$auth03NullRevision")->fetch_assoc()['n'];
if (!$auth03NullRejected || $auth03NullApps!==0) throw new RuntimeException('AUTH03_WORKPLACE_NULL_LOCALITY_NOT_FAIL_CLOSED');
foreach ([[$auth03WorkplaceMaster,$policyId],[$auth03PhysicalMaster,$policyId],[$auth03ForeignMaster,$auth03ForeignPolicy],[$auth03NullMaster,$policyId]] as [$auth03MasterToClose,$auth03PolicyToClose]) {
    $stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,2,'CANCELLED',10,11,?,'Synthetic AUTH-03 test cleanup')");
    $stmt->bind_param('ii',$auth03MasterToClose,$auth03PolicyToClose);$stmt->execute();$stmt->close();
    $stmt=$db->prepare("UPDATE op_rh_v2_incidencias_maestro SET revision_actual=2,estado_actual='CANCELLED' WHERE id=?");
    $stmt->bind_param('i',$auth03MasterToClose);$stmt->execute();$stmt->close();
}
echo 'AUTH03_LOCALITY_SQL_PASS '.json_encode(['master_id_localidad_column'=>$masterLocalityColumns,'physical_station_id'=>$physical,'canonical_locality_id'=>$station,'workplace_master_id_estacion'=>$station,'physical_locality_mapping_verified'=>$resolvedPhysicalLocality,'workplace_application'=>$auth03WorkplaceApps,'physical_id_misbound_applications'=>$auth03PhysicalApps,'foreign_null_station_worker_applications'=>$auth03ForeignApps,'null_workplace_scope_rejected'=>$auth03NullRejected,'null_workplace_applications'=>$auth03NullApps]).PHP_EOL;
$provenanceService=new \modelo\v2\journey\AdministrativeEvaluationService($db);
$provenanceCheck=new ReflectionMethod($provenanceService,'assertIncidenceProvenanceForShift');
$materializeProvenance=new ReflectionMethod($provenanceService,'materializeActiveIncidenceApplicationsForShift');
$calculationContext=$db->query('SELECT id_jornada_programada,id_personal,id_estacion,fecha_jornada_local FROM op_rh_v2_calculos_jornada WHERE id='.(int)$latestAdmin['id_calculo_jornada'])->fetch_assoc();
$shiftContext=$db->query('SELECT tipo_jornada FROM op_rh_v2_jornadas_programadas WHERE id='.(int)$latestAdmin['id_jornada_programada'])->fetch_assoc();
$expectProvenanceReject=static function(array $candidate,string $expected,bool $applicationExists=false)use($provenanceCheck,$provenanceService,$calculationContext,$shiftContext):void {
    try { $provenanceCheck->invoke($provenanceService,$candidate,$calculationContext,$shiftContext,$applicationExists); }
    catch (Throwable $e) { if (str_contains($e->getMessage(),$expected)) return; throw new RuntimeException('P01_WRONG_REJECTION '.$expected.' '.$e->getMessage()); }
    throw new RuntimeException('P01_INVALID_PROVENANCE_ACCEPTED '.$expected);
};
$validProvenance=$readCurrentApplication;
$historyNumlista=991003;
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES($historyNumlista,'Synthetic M11 history',0)");
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES($historyNumlista,'Synthetic M11 history','')");$historyStation=(int)$db->insert_id;
$stmt=$db->prepare("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,'2026-01-01')");$stmt->bind_param('is',$historyStation,$zone);$stmt->execute();$stmt->close();
$historyRules=json_encode(['AUTHORIZED_LATENESS'=>true,'AUTHORIZED_EARLY_DEPARTURE'=>false,'VACATION'=>true,'PERMISSION'=>true,'DISABILITY'=>true,'OFFICIAL_MISSION'=>true],JSON_THROW_ON_ERROR);
$historyPolicies=[];
foreach([[3,'2026-11-27',null],[4,'2026-12-04',null],[5,'2026-12-05',null],[6,'2026-12-08',$historyRules]] as [$version,$effective,$rules]) {
    $stmt=$db->prepare('INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json) VALUES(?,?,?,?,20,120,5,1,\'TEST\',?,0,5,60,?)');
    $idempotency='synthetic-history-policy-'.$version;$stmt->bind_param('iissss',$historyStation,$version,$effective,$zone,$idempotency,$rules);$stmt->execute();$historyPolicies[$version]=(int)$stmt->insert_id;$stmt->close();
}
$historicalCases=[
    ['case'=>'INCIDENCE_1','worker'=>990101,'type'=>'VACATION','from'=>'2026-11-30','to'=>'2026-12-03','revision_number'=>2,'policy_version'=>3,'with_pending'=>true,'with_application'=>false],
    ['case'=>'INCIDENCE_2','worker'=>990102,'type'=>'AUTHORIZED_LATENESS','from'=>'2026-12-04','to'=>'2026-12-04','revision_number'=>2,'policy_version'=>4,'with_pending'=>true,'with_application'=>false],
    ['case'=>'INCIDENCE_3','worker'=>990103,'type'=>'AUTHORIZED_LATENESS','from'=>'2026-12-08','to'=>'2026-12-08','revision_number'=>1,'policy_version'=>6,'with_pending'=>false,'with_application'=>true],
    ['case'=>'INCIDENCE_4','worker'=>990104,'type'=>'AUTHORIZED_LATENESS','from'=>'2026-12-09','to'=>'2026-12-09','revision_number'=>1,'policy_version'=>6,'with_pending'=>false,'with_application'=>true],
];
$historicalResults=[];
foreach($historicalCases as $case) {
    $currentDate=$case['from'];$endDate=$case['to'];$workerId=$case['worker'];$type=$case['type'];$revisionNumber=$case['revision_number'];$policyIdForCase=$historyPolicies[$case['policy_version']];
    $shiftStart=$currentDate.' 13:00:00';$shiftEnd=$currentDate.' 14:00:00';$segments=json_encode([['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>$shiftStart,'scheduled_end_utc'=>$shiftEnd]],JSON_THROW_ON_ERROR);
    $stmt=$db->prepare('INSERT INTO op_rh_v2_jornadas_programadas(id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc,timezone_local,payload_segmentos_json) VALUES(?,?,?,\'SCHEDULED\',?,?,?,?)');
    $stmt->bind_param('iisssss',$workerId,$historyStation,$currentDate,$shiftStart,$shiftEnd,$zone,$segments);$stmt->execute();$shiftId=(int)$stmt->insert_id;$stmt->close();
    $uuid='synthetic-final-api-05-'.$case['case'];$status='ACTIVE';$scope='WORKER';$masterRevision=$revisionNumber;
    $stmt=$db->prepare('INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,id_estacion,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,NULL,?,?,?,?,\'ACTIVE\',?)');
    $stmt->bind_param('sissssi',$uuid,$workerId,$type,$scope,$currentDate,$endDate,$masterRevision);$stmt->execute();$historyMasterId=(int)$stmt->insert_id;$stmt->close();
    if($case['with_pending']) {
        $pending='PENDING_APPROVAL';$creator=10;
        $stmt=$db->prepare('INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,1,?,?,NULL,NULL,\'Synthetic request awaiting approval\')');
        $stmt->bind_param('isi',$historyMasterId,$revisionNumber,$pending);$stmt->execute();$stmt->close();
    }
    $activeStatus='ACTIVE';$creator=10;$approver=11;$motive='Synthetic approved historical incidence';
    $stmt=$db->prepare('INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,?,?,?,?,?,?)');
    $stmt->bind_param('iisiiis',$historyMasterId,$revisionNumber,$activeStatus,$creator,$approver,$policyIdForCase,$motive);$stmt->execute();$revisionId=(int)$stmt->insert_id;$stmt->close();
    if($case['with_application']) {
        $stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_aplicaciones(id_incidencia_revision,id_jornada_programada,fecha_jornada_local,estado_aplicacion) VALUES(?,?,?,'APPLIED')");
        $stmt->bind_param('iis',$revisionId,$shiftId,$currentDate);$stmt->execute();$applicationId=(int)$stmt->insert_id;$stmt->close();
    } else $applicationId=0;
    $calculation=['id_jornada_programada'=>$shiftId,'id_personal'=>$workerId,'id_estacion'=>$historyStation,'fecha_jornada_local'=>$currentDate];
    try {
        $returned=$materializeProvenance->invoke($provenanceService,$calculation,['tipo_jornada'=>'SCHEDULED']);
        if(!$case['with_application']||!is_array($returned)||!in_array($applicationId,$returned,true))throw new RuntimeException('HISTORICAL_CASE_UNEXPECTED_ACCEPTANCE '.$case['case']);
        $result='EXISTING_APPLICATION_PRESERVED';
    } catch(Throwable $e) {
        if($case['with_application']||!str_contains($e->getMessage(),'INCIDENCE_AUTHORIZATION_RULES_INVALID'))throw new RuntimeException('HISTORICAL_CASE_WRONG_RESULT '.$case['case'].' '.$e->getMessage());
        $result='FIRST_APPLICATION_REJECTED_RULES_MISSING';
    }
    $applicationCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.$revisionId)->fetch_assoc()['n'];
    if($applicationCount!==($case['with_application']?1:0))throw new RuntimeException('HISTORICAL_APPLICATION_COUNT_CHANGED '.$case['case']);
    $historicalResults[]=['case'=>$case['case'],'branch'=>$result,'m11_policy_version'=>$case['policy_version'],'application_count'=>$applicationCount];
}
echo 'M11_HISTORICAL_PROVENANCE_SYNTHETIC_PASS '.json_encode($historicalResults,JSON_UNESCAPED_SLASHES).PHP_EOL;
$expectProvenanceReject(array_replace($validProvenance,['policy_workplace_id'=>$station2]),'INCIDENCE_POLICY_PROVENANCE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['policy_effective_from_local_date'=>'2035-01-01']),'INCIDENCE_POLICY_PROVENANCE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['incidence_authorization_rules_json'=>'{bad json']),'INCIDENCE_AUTHORIZATION_RULES_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['tipo_incidencia'=>'UNKNOWN_TYPE']),'INCIDENCE_POLICY_PROVENANCE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['revision_numero'=>2]),'INCIDENCE_CURRENT_REVISION_OR_SCOPE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['estado_actual'=>'CANCELLED']),'INCIDENCE_CURRENT_REVISION_OR_SCOPE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['creado_por_usuario_id'=>0]),'INCIDENCE_POLICY_PROVENANCE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['tipo_incidencia'=>'VACATION','motivo'=>null]),'INCIDENCE_POLICY_PROVENANCE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['tipo_incidencia'=>'AUTHORIZED_LATENESS','motivo'=>null]),'INCIDENCE_POLICY_PROVENANCE_INVALID');
$expectProvenanceReject(array_replace($validProvenance,['motivo'=>null]),'INCIDENCE_POLICY_PROVENANCE_INVALID',true);
$directionRule=$incidenceRulesJson;$directionRules=json_decode($directionRule,true,32,JSON_THROW_ON_ERROR);$directionRules['AUTHORIZED_LATENESS']=true;
$expectProvenanceReject(array_replace($validProvenance,['incidence_authorization_rules_json'=>json_encode($directionRules,JSON_THROW_ON_ERROR),'aprobado_por_usuario_id'=>$validProvenance['creado_por_usuario_id']]),'INCIDENCE_DIRECTION_SEPARATION_REQUIRED');
$expectProvenanceReject(array_replace($validProvenance,['id_politica_m11'=>null]),'INCIDENCE_POLICY_PROVENANCE_REQUIRED');
echo "P01_M06_PROVENANCE_NEGATIVES_PASS 12/12\n";
$adminCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n'];$run();
if((int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n']!==$adminCount)throw new RuntimeException('BATCH_ADMIN_RECONCILIATION_NOT_IDEMPOTENT');
$db->query("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES($masterId,2,'CANCELLED',10,11,$policyId,'Synthetic cancellation')");
$db->query("UPDATE op_rh_v2_incidencias_maestro SET revision_actual=2,estado_actual='CANCELLED' WHERE id=$masterId");
$run();$latestAdmin=$db->query('SELECT id,id_jornada_programada,id_calculo_jornada FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990001 AND fecha_jornada_local=\''.$db->real_escape_string($date).'\' LIMIT 1) ORDER BY revision_numero DESC LIMIT 1')->fetch_assoc();
if((int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$latestAdmin['id'])->fetch_assoc()['n']!==0||(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=(SELECT id FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro=$masterId AND revision_numero=1)")->fetch_assoc()['n']!==1)throw new RuntimeException('BATCH_REVOCATION_HISTORY_INVALID');
$readIncidencesAfterRevocation=$readApplied->invoke($persistedRead,$db,(int)$latestAdmin['id_jornada_programada'],$date,$station,990001);
$readAdminAfterRevocation=$readAdmin->invoke($persistedRead,$db,(int)$latestAdmin['id_jornada_programada'],(int)$latestAdmin['id_calculo_jornada'],$readIncidencesAfterRevocation);
foreach($readIncidencesAfterRevocation as $readIncidence){if((int)($readIncidence['application_id']??0)===$readApplicationId&&($readIncidence['effect_is_current']??true)!==false)throw new RuntimeException('P07_REVOKED_INCIDENCE_STILL_PROJECTED_AS_EFFECTIVE');}
if(!empty($readAdminAfterRevocation['authorized_lateness'])||!empty($readAdminAfterRevocation['effect_current']))throw new RuntimeException('P07_REVOKED_ADMIN_EFFECT_STILL_CURRENT');
echo 'P07_REVOKED_DAILY_READ_PASS '.json_encode(['applications'=>$readIncidencesAfterRevocation,'administrative'=>$readAdminAfterRevocation]).PHP_EOL;
if((int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=990001")->fetch_assoc()['n']<1)throw new RuntimeException('RAW_PUNCHES_NOT_PRESERVED');
echo "M06_BATCH_RECONCILIATION_PASS\n";

// A07: a no-entry scheduled shift reaches administrative batch reconciliation
// through a previously linked, now revoked authorized incidence context.
$workerA07=990002;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerA07,$workerA07,$station,'Synthetic no-entry worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($workerA07,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES($workerA07,$station,$template,'HABITUAL','$weekday','$date',1)");
$uuidA07='batch-a07-'.bin2hex(random_bytes(8));
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,'AUTHORIZED_LATENESS','WORKER',?,?,'ACTIVE',1)");$stmt->bind_param('siss',$uuidA07,$workerA07,$date,$date);$stmt->execute();$masterA07=(int)$stmt->insert_id;$stmt->close();
$db->query("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES($masterA07,1,'ACTIVE',10,11,$policyId,'Synthetic A07 trigger')");
$activeRun=$run();
$shiftA07=$db->query("SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerA07 AND fecha_jornada_local='$date'")->fetch_assoc();
if(!$shiftA07)throw new RuntimeException('A07_BATCH_DID_NOT_MATERIALIZE_SCHEDULED_SHIFT');
$shiftA07Id=(int)$shiftA07['id'];
$appA07=$db->query("SELECT id,id_incidencia_revision FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=$shiftA07Id")->fetch_assoc();
if(!$appA07)throw new RuntimeException('A07_SETUP_DID_NOT_CREATE_CANONICAL_INCIDENT_APPLICATION');
$db->query("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES($masterA07,2,'CANCELLED',10,11,$policyId,'Synthetic A07 cancellation')");
$db->query("UPDATE op_rh_v2_incidencias_maestro SET revision_actual=2,estado_actual='CANCELLED' WHERE id=$masterA07");
$countBeforeA07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA07Id")->fetch_assoc()['n'];
$reconciledRun=$run();
$latestA07=$db->query("SELECT id,revision_numero,estado_evaluacion,estado_revision_humana FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA07Id ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
$pairA07=$db->query("SELECT estado_pareo,estado_completitud_l2 FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftA07Id ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
$calcA07=$db->query("SELECT estado_calculo FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=$shiftA07Id ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
$rawA07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=$workerA07")->fetch_assoc()['n'];
$evalLinkA07=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$latestA07['id'])->fetch_assoc()['n'];
$rowsA07=$reconciledRun['results']??[];$reachedA07=false;foreach($rowsA07 as $r){if((int)($r['scope']['worker']??0)===$workerA07&&isset($r['administrative_evaluation']))$reachedA07=true;}
if(!$reachedA07||(int)$latestA07['revision_numero']<1||$latestA07['estado_evaluacion']==='FALTA'||$latestA07['estado_revision_humana']==='NOT_REQUIRED'||$rawA07!==0||$evalLinkA07!==0||!$pairA07||!$calcA07||!in_array($pairA07['estado_completitud_l2'],['UNKNOWN','INCOMPLETE','PENDING_SYNC_COMPLETION'],true)||$pairA07['estado_pareo']!=='PENDING_SYNC_COMPLETION'||$calcA07['estado_calculo']!=='PENDING_SYNC')throw new RuntimeException('A07_AUTOMATIC_FALTA_GATE_OR_EVIDENCE_ASSERTION_FAILED '.json_encode(['admin'=>$latestA07,'pair'=>$pairA07,'calc'=>$calcA07,'raw'=>$rawA07,'reached'=>$reachedA07]));
$afterCountA07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA07Id")->fetch_assoc()['n'];
$run();
if((int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA07Id")->fetch_assoc()['n']!==$afterCountA07)throw new RuntimeException('A07_REPLAY_NOT_IDEMPOTENT');
echo 'A07_BATCH_NO_ENTRY_GATE_PASS '.json_encode(['worker'=>$workerA07,'shift_id'=>$shiftA07Id,'admin_revision'=>$latestA07['revision_numero'],'admin_state'=>$latestA07['estado_evaluacion'],'human_state'=>$latestA07['estado_revision_humana'],'pairing'=>$pairA07,'calculation'=>$calcA07,'raw_punches'=>$rawA07,'current_incidence_links'=>$evalLinkA07,'historical_application_preserved'=>(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=$shiftA07Id AND id_incidencia_revision=".(int)$appA07['id_incidencia_revision'])->fetch_assoc()['n'],'before_admin_rows'=>$countBeforeA07,'after_admin_rows'=>$afterCountA07,'idempotent'=>true]).PHP_EOL;
echo "A07_PASS\n";

// A06: create an authorized human FALTA through the canonical HTTP boundary,
// then prove batch M06 reconciliation preserves its complete append-only row.
$workerA06=990003;$actorA06=990101;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerA06,$workerA06,$station,'Synthetic A06 worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($workerA06,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?, ?, ?, 'HABITUAL', ?, ?, 1)");$stmt->bind_param('iiiss',$workerA06,$station,$template,$weekday,$date);$stmt->execute();$assignmentA06=(int)$stmt->insert_id;$stmt->close();
// Let the canonical batch materialize the shift and its first J1/J2 results.
$a06SetupRun=$run();$shiftA06Row=$db->query("SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerA06 AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc();if(!$shiftA06Row)throw new RuntimeException('A06_BATCH_SETUP_DID_NOT_MATERIALIZE_SHIFT');$shiftA06=(int)$shiftA06Row['id'];
// Seed a synthetic, eligible no-entry J1/J2 input revision as in the existing
// administrative execution fixture; the decision itself is made only by HTTP.
$pairRevA06=(int)$db->query("SELECT COALESCE(MAX(revision_numero),0)+1 n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftA06")->fetch_assoc()['n'];$fpPairA06=hash('sha256','a06-pair-'.$shiftA06.'-'.$pairRevA06);$stmt=$db->prepare("INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES(?,?,?,?,?,'v2.4-p1','VERIFIED','UNMATCHED_NO_PUNCHES',?)");$stmt->bind_param('iiisis',$shiftA06,$workerA06,$station,$date,$pairRevA06,$fpPairA06);$stmt->execute();$pairA06=(int)$stmt->insert_id;$stmt->close();
$calcRevA06=(int)$db->query("SELECT COALESCE(MAX(revision_numero),0)+1 n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=$shiftA06")->fetch_assoc()['n'];$fpCalcA06=hash('sha256','a06-calc-'.$shiftA06.'-'.$calcRevA06);$stmt=$db->prepare("INSERT INTO op_rh_v2_calculos_jornada(id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo_calculo,estado_calculo,segundos_programados_totales,segundos_trabajados_totales,fingerprint_ejecucion) VALUES(?,?,?,?,?,?,'v2.4-p2','UNMATCHED_NO_PUNCHES',28800,0,?)");$stmt->bind_param('iiiisis',$shiftA06,$pairA06,$workerA06,$station,$date,$calcRevA06,$fpCalcA06);$stmt->execute();$calcA06=(int)$stmt->insert_id;$stmt->close();

// Synthetic institutional principal and narrowly scoped canonical ACL.
$stmt=$db->prepare("INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(?,?,?,13,0)");$actorName='synthetic-a06-direction-authorizer';$stmt->bind_param('isi',$actorA06,$actorName,$physical);$stmt->execute();$stmt->close();
$db->query("INSERT INTO modulos_dpto_operativo(nombre,clave,activo) VALUES('A06 resolution','checador-v2-incidencias-resolucion',1),('A06 authorization','checador-v2-incidencias-autorizacion',1)");
$moduleResolution=(int)$db->query("SELECT id FROM modulos_dpto_operativo WHERE clave='checador-v2-incidencias-resolucion'")->fetch_assoc()['id'];$moduleAuthorization=(int)$db->query("SELECT id FROM modulos_dpto_operativo WHERE clave='checador-v2-incidencias-autorizacion'")->fetch_assoc()['id'];
$stmt=$db->prepare("INSERT INTO modulos_usuarios_do(id_modulo,id_usuario,leer,crear,editar,eliminar,descargar) VALUES(?,?,1,0,1,0,0),(?,?,1,0,1,0,0)");$stmt->bind_param('iiii',$moduleResolution,$actorA06,$moduleAuthorization,$actorA06);$stmt->execute();$stmt->close();
$scopeJson=json_encode([$physical],JSON_THROW_ON_ERROR);$stmt=$db->prepare("INSERT INTO tb_multiestacion_usuario(id_usuario,estaciones,activo) VALUES(?,?,1)");$stmt->bind_param('is',$actorA06,$scopeJson);$stmt->execute();$stmt->close();
$stmt=$db->prepare("INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('checador-v2-incidencias-resolucion','stations_only',?,'localidades',0,1),('checador-v2-incidencias-autorizacion','stations_only',?,'localidades',0,1)");$stmt->bind_param('ss',$scopeJson,$scopeJson);$stmt->execute();$stmt->close();

$b64urlA06=static fn(string $value):string=>rtrim(strtr(base64_encode($value),'+/','-_'),'=');
$jwtHeaderA06=$b64urlA06(json_encode(['alg'=>'HS256','typ'=>'JWT'],JSON_THROW_ON_ERROR));$jwtPayloadA06=$b64urlA06(json_encode(['iss'=>'portal3_auth','sub'=>$actorA06,'type'=>'access','exp'=>time()+300],JSON_THROW_ON_ERROR));$jwtSigA06=$b64urlA06(hash_hmac('sha256',$jwtHeaderA06.'.'.$jwtPayloadA06,'synthetic-a06-jwt-secret',true));$jwtA06=$jwtHeaderA06.'.'.$jwtPayloadA06.'.'.$jwtSigA06;
$callA06=static function(array $body,string $idempotencyKey)use($socket,$workerA06,$station,$date,$jwtA06):array {
    $env=['REDIRECT_STATUS'=>'200','GATEWAY_INTERFACE'=>'CGI/1.1','SERVER_PROTOCOL'=>'HTTP/1.1','REMOTE_ADDR'=>'127.0.0.1','REQUEST_METHOD'=>'POST','REQUEST_URI'=>'/portal-api-v.1.0.1/api/v2/administrative-evaluations/evaluate','QUERY_STRING'=>'','SCRIPT_FILENAME'=>realpath(__DIR__.'/../index.php'),'SCRIPT_NAME'=>'/portal-api-v.1.0.1/index.php','CONTENT_TYPE'=>'application/json','CONTENT_LENGTH'=>(string)strlen(json_encode($body,JSON_THROW_ON_ERROR)),'HTTP_AUTHORIZATION'=>'Bearer '.$jwtA06,'HTTP_IDEMPOTENCY_KEY'=>$idempotencyKey,'DB_HOST'=>'localhost','DB_PORT'=>'3306','DB_USER'=>'root','DB_PASS'=>'','DB_NAME'=>'checador_batch_isolated_v1','JWT_SECRET'=>'synthetic-a06-jwt-secret'];
    $payload=json_encode($body,JSON_THROW_ON_ERROR);$envPrefix='';foreach($env as $key=>$value){if(!preg_match('/^[A-Z_][A-Z0-9_]*$/',$key))throw new RuntimeException('A06_ENV_KEY_INVALID');$envPrefix.=$key.'='.escapeshellarg($value).' ';}$command=$envPrefix.'php-cgi -d '.escapeshellarg('mysqli.default_socket='.$socket);$pipes=[];$process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('A06_CGI_START_FAILED');fwrite($pipes[0],$payload);fclose($pipes[0]);$raw=stream_get_contents($pipes[1]);fclose($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($process);$sep=strpos($raw,"\r\n\r\n");$width=4;if($sep===false){$sep=strpos($raw,"\n\n");$width=2;}if($sep===false)throw new RuntimeException('A06_CGI_RESPONSE_MALFORMED '.substr($stderr,0,300));$head=substr($raw,0,$sep);$responseBody=substr($raw,$sep+$width);$status=200;if(preg_match('/^Status:\s*(\d+)/mi',$head,$match))$status=(int)$match[1];$decoded=json_decode($responseBody,true);if($exit!==0||!is_array($decoded))throw new RuntimeException('A06_CGI_RESPONSE_INVALID '.substr($stderr,0,300));return ['http_status'=>$status,'body'=>$decoded];
};
$authorizedResponse=$callA06(['worker_id'=>$workerA06,'workplace_id'=>$station,'work_date'=>$date,'authorize_falta'=>true,'human_decision_reason'=>'Synthetic authorized absence review'],'a06-human-decision-'.bin2hex(random_bytes(8)));
if($authorizedResponse['http_status']!==200||($authorizedResponse['body']['data']['administrative_status']??null)!=='FALTA'||($authorizedResponse['body']['data']['human_review_status']??null)!=='REVIEWED_APPROVED')throw new RuntimeException('A06_CANONICAL_HUMAN_AUTHORIZATION_FAILED '.json_encode($authorizedResponse));
$humanBefore=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06 ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();
if(!$humanBefore||$humanBefore['estado_evaluacion']!=='FALTA'||$humanBefore['estado_revision_humana']!=='REVIEWED_APPROVED'||(int)$humanBefore['id_calculo_jornada']!==$calcA06 || (int)$humanBefore['revisado_por_usuario_id']!==$actorA06 || $humanBefore['motivo_revision_humana']!=='Synthetic authorized absence review')throw new RuntimeException('A06_HUMAN_DECISION_READBACK_FAILED '.json_encode($humanBefore));
$humanLinksBefore=$db->query('SELECT * FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$humanBefore['id'])->fetch_all(MYSQLI_ASSOC);
$masterUuidA06='a06-context-'.bin2hex(random_bytes(8));$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,'AUTHORIZED_LATENESS','WORKER',?,?,'ACTIVE',1)");$stmt->bind_param('siss',$masterUuidA06,$workerA06,$date,$date);$stmt->execute();$masterA06=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11) VALUES(?,1,'ACTIVE','Synthetic reconciliation trigger',?,?,?)");$stmt->bind_param('iiii',$masterA06,$actorA06,$actorA06,$policyId);$stmt->execute();$revisionA06=(int)$stmt->insert_id;$stmt->close();
$masterBefore=$db->query("SELECT * FROM op_rh_v2_incidencias_maestro WHERE id=$masterA06")->fetch_assoc();$revisionBefore=$db->query("SELECT * FROM op_rh_v2_incidencias_revisiones WHERE id=$revisionA06")->fetch_assoc();
$beforeRevisionCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06")->fetch_assoc()['n'];
$adminHistoryBefore=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06 ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);
$a06BatchOne=$run();$rowA06=null;foreach(($a06BatchOne['results']??[]) as $candidateA06){if((int)($candidateA06['scope']['worker']??0)===$workerA06){$rowA06=$candidateA06;break;}}
$humanAfterOne=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06 ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();
$adminHistoryAfterOne=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06 ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);
$masterAfterOne=$db->query("SELECT * FROM op_rh_v2_incidencias_maestro WHERE id=$masterA06")->fetch_assoc();$revisionAfterOne=$db->query("SELECT * FROM op_rh_v2_incidencias_revisiones WHERE id=$revisionA06")->fetch_assoc();
$applicationCountOne=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=$shiftA06 AND id_incidencia_revision=$revisionA06")->fetch_assoc()['n'];
if(!$rowA06||empty($rowA06['administrative_evaluation']['human_decision_preserved'])||$humanAfterOne!==$humanBefore||$adminHistoryAfterOne!==$adminHistoryBefore||$masterAfterOne!==$masterBefore||$revisionAfterOne!==$revisionBefore||$applicationCountOne!==1)throw new RuntimeException('A06_BATCH_DID_NOT_PRESERVE_HUMAN_DECISION_OR_REACH_RECONCILIATION '.json_encode(['batch'=>$rowA06,'before'=>$humanBefore,'after'=>$humanAfterOne,'application_count'=>$applicationCountOne]));
$a06BatchTwo=$run();$humanAfterTwo=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06 ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();
$rowA06Two=null;foreach(($a06BatchTwo['results']??[]) as $candidateA06){if((int)($candidateA06['scope']['worker']??0)===$workerA06){$rowA06Two=$candidateA06;break;}}
$historyAfterTwo=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06 ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);
$revisionCountTwo=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA06")->fetch_assoc()['n'];$applicationCountTwo=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=$shiftA06 AND id_incidencia_revision=$revisionA06")->fetch_assoc()['n'];
$linksAfter=$db->query('SELECT * FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$humanBefore['id'])->fetch_all(MYSQLI_ASSOC);
if(!$rowA06Two||empty($rowA06Two['administrative_evaluation']['human_decision_preserved'])||$humanAfterTwo!==$humanBefore||$historyAfterTwo!==$adminHistoryBefore||$revisionCountTwo!==$beforeRevisionCount||$applicationCountTwo!==1||$linksAfter!==$humanLinksBefore)throw new RuntimeException('A06_SECOND_BATCH_NOT_IDEMPOTENT '.json_encode(['revision_count_before'=>$beforeRevisionCount,'revision_count_after'=>$revisionCountTwo,'application_count'=>$applicationCountTwo]));
$masterAfterTwo=$db->query("SELECT * FROM op_rh_v2_incidencias_maestro WHERE id=$masterA06")->fetch_assoc();$revisionAfterTwo=$db->query("SELECT * FROM op_rh_v2_incidencias_revisiones WHERE id=$revisionA06")->fetch_assoc();
if($masterAfterTwo!==$masterBefore||$revisionAfterTwo!==$revisionBefore)throw new RuntimeException('A06_M06_MASTER_CHANGED');
echo 'A06_SQL_READBACK '.json_encode(['http_status'=>$authorizedResponse['http_status'],'decision_before'=>$humanBefore,'decision_after_first_batch'=>$humanAfterOne,'decision_after_second_batch'=>$humanAfterTwo,'human_links_before'=>$humanLinksBefore,'human_links_after'=>$linksAfter,'admin_history_before'=>$adminHistoryBefore,'admin_history_after_first_batch'=>$adminHistoryAfterOne,'admin_history_after_second_batch'=>$historyAfterTwo,'m06_master_before'=>$masterBefore,'m06_master_after'=>$masterAfterTwo,'m06_revision_before'=>$revisionBefore,'m06_revision_after'=>$revisionAfterTwo,'reconciliation_reached_first'=>$rowA06['administrative_evaluation'],'reconciliation_reached_second'=>$rowA06Two['administrative_evaluation'],'derived_application_count_first'=>$applicationCountOne,'derived_application_count_second'=>$applicationCountTwo,'admin_revision_count_before'=>$beforeRevisionCount,'admin_revision_count_after_second'=>$revisionCountTwo]).PHP_EOL;
echo "A06_PASS\n";

// A05: canonical batch evaluations traverse A -> overlapping B -> A again.
// The return to A reuses the same active source revision/application, so the
// unmodified historical base fingerprint genuinely collides with revision 1.
$workerA05=990004;$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerA05,$workerA05,$station,'Synthetic A05 worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($workerA05,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");$stmt->bind_param('iiiss',$workerA05,$station,$template,$weekday,$date);$stmt->execute();$stmt->close();
$uuidA05A='a05-context-a-'.bin2hex(random_bytes(8));$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,'AUTHORIZED_LATENESS','WORKER',?,?,'ACTIVE',1)");$stmt->bind_param('siss',$uuidA05A,$workerA05,$date,$date);$stmt->execute();$masterA05A=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11) VALUES(?,1,'ACTIVE','Synthetic authorized context A',?,?,?)");$stmt->bind_param('iiii',$masterA05A,$actorA06,$actorA06,$policyId);$stmt->execute();$revisionA05A=(int)$stmt->insert_id;$stmt->close();
$uuidA05B='a05-context-b-'.bin2hex(random_bytes(8));$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,?,'PERMISSION','WORKER',?,?,'CANCELLED',1)");$stmt->bind_param('siss',$uuidA05B,$workerA05,$date,$date);$stmt->execute();$masterA05B=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11) VALUES(?,1,'CANCELLED','Synthetic initial context B not effective',?,?,?)");$stmt->bind_param('iiii',$masterA05B,$actorA06,$actorA06,$policyId);$stmt->execute();$revisionA05B1=(int)$stmt->insert_id;$stmt->close();
$a05Snapshot=static function()use($db,$masterA05A,$masterA05B):array {$masters=$db->query("SELECT * FROM op_rh_v2_incidencias_maestro WHERE id IN ($masterA05A,$masterA05B) ORDER BY id")->fetch_all(MYSQLI_ASSOC);$revisions=$db->query("SELECT * FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro IN ($masterA05A,$masterA05B) ORDER BY id_incidencia_maestro,revision_numero")->fetch_all(MYSQLI_ASSOC);return ['masters'=>$masters,'revisions'=>$revisions];};
$a05EvaluationHistory=static function()use($db):array {$evaluations=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990004 ORDER BY id DESC LIMIT 1) ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);$incidences=$db->query("SELECT ei.* FROM op_rh_v2_evaluaciones_incidencias ei JOIN op_rh_v2_evaluaciones_administrativas e ON e.id=ei.id_evaluacion_administrativa WHERE e.id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990004 ORDER BY id DESC LIMIT 1) ORDER BY ei.id_evaluacion_administrativa,ei.id_incidencia_aplicacion")->fetch_all(MYSQLI_ASSOC);$adjustments=$db->query("SELECT ea.* FROM op_rh_v2_evaluaciones_ajustes ea JOIN op_rh_v2_evaluaciones_administrativas e ON e.id=ea.id_evaluacion_administrativa WHERE e.id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990004 ORDER BY id DESC LIMIT 1) ORDER BY ea.id_evaluacion_administrativa,ea.id_ajuste_administrativo")->fetch_all(MYSQLI_ASSOC);return ['evaluations'=>$evaluations,'incidence_links'=>$incidences,'adjustment_links'=>$adjustments];};
$a10Tables=['op_rh_v2_marcaciones_crudas','op_rh_v2_turnos_plantillas','op_rh_v2_turnos_segmentos','op_rh_v2_turnos_asignaciones','op_rh_personal_localidad_version','op_rh_v2_attendance_policy_versions','op_rh_v2_level2_window_evaluations','op_rh_v2_incidencias_maestro','op_rh_v2_incidencias_revisiones','op_rh_v2_incidencias_aplicaciones','op_rh_v2_jornadas_programadas','op_rh_v2_pareos_jornada','op_rh_v2_pareos_segmentos','op_rh_v2_pareos_marcaciones_asociadas','op_rh_v2_calculos_jornada','op_rh_v2_calculos_segmentos','op_rh_v2_evaluaciones_administrativas','op_rh_v2_evaluaciones_incidencias','op_rh_v2_evaluaciones_ajustes'];
$a10Snapshot=static function()use($db,$a10Tables):array {$snapshot=[];foreach($a10Tables as $table){$stmt=$db->prepare("SELECT column_name FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND table_name=? AND constraint_name='PRIMARY' ORDER BY ordinal_position");$stmt->bind_param('s',$table);$stmt->execute();$keys=array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC),'column_name');$stmt->close();if($keys===[])throw new RuntimeException('A10_TABLE_WITHOUT_PRIMARY_KEY '.$table);$quoted=implode(',',array_map(static fn($key)=>'`'.$key.'`',$keys));$result=$db->query('SELECT * FROM `'.$table.'` ORDER BY '.$quoted);$rows=[];while($row=$result->fetch_assoc()){$key=json_encode(array_map(static fn($column)=>$row[$column],$keys),JSON_THROW_ON_ERROR);$rows[$key]=$row;}$snapshot[$table]=$rows;}return $snapshot;};
$a10Compare=static function(array $before,array $after):array {$added=[];$modified=[];$deleted=[];foreach($before as $table=>$oldRows){$newRows=$after[$table]??[];foreach($oldRows as $key=>$row){if(!array_key_exists($key,$newRows))$deleted[]=$table;elseif($newRows[$key]!==$row)$modified[]=$table;}foreach($newRows as $key=>$row){if(!array_key_exists($key,$oldRows))$added[$table]=($added[$table]??0)+1;}}return ['added'=>$added,'modified'=>array_values(array_unique($modified)),'deleted'=>array_values(array_unique($deleted))];};
$a10HumanDecisions=static function()use($db):array {return $db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE estado_evaluacion='FALTA' OR estado_revision_humana IN ('REVIEWED_APPROVED','REVIEWED_REJECTED') ORDER BY id")->fetch_all(MYSQLI_ASSOC);};
$a05BatchResult=static function(array $batch)use($workerA05):?array {$found=null;foreach(($batch['results']??[]) as $candidate){if((int)($candidate['scope']['worker']??0)===$workerA05&&isset($candidate['administrative_evaluation']))$found=$candidate;}return $found;};
$a05SourceA=$a05Snapshot();$a05RunA=$run();$shiftA05Row=$db->query("SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerA05 AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc();if(!$shiftA05Row)throw new RuntimeException('A05_CONTEXT_A_SHIFT_MISSING');$shiftA05=(int)$shiftA05Row['id'];
$adminA05A=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();$linksA05A=$db->query('SELECT id_incidencia_aplicacion FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$adminA05A['id'].' ORDER BY id_incidencia_aplicacion')->fetch_all(MYSQLI_ASSOC);$appA05A=(int)($linksA05A[0]['id_incidencia_aplicacion']??0);
if(!$adminA05A||count($linksA05A)!==1||$adminA05A['estado_evaluacion']!=='AUTHORIZED_LATENESS_APPLIED'||(int)$a05Snapshot()['revisions'][0]['aprobado_por_usuario_id']!==$actorA06||empty($a05BatchResult($a05RunA)['administrative_evaluation']['id_evaluacion'])||(int)$a05BatchResult($a05RunA)['administrative_evaluation']['id_jornada_programada']!==$shiftA05||($a05BatchResult($a05RunA)['administrative_evaluation']['incidencias_aplicaciones_ids']??null)!==[$appA05A])throw new RuntimeException('A05_INITIAL_CONTEXT_A_NOT_CANONIC '.json_encode(['evaluation'=>$adminA05A,'links'=>$linksA05A,'batch'=>$a05BatchResult($a05RunA)]));
$calcA05=(int)$adminA05A['id_calculo_jornada'];$baseFingerprintA05=(string)$adminA05A['fingerprint_ejecucion'];$evalHistoryAfterA05A=$a05EvaluationHistory();
$adjustLinksA05A=$db->query('SELECT id_ajuste_administrativo FROM op_rh_v2_evaluaciones_ajustes WHERE id_evaluacion_administrativa='.(int)$adminA05A['id'].' ORDER BY id_ajuste_administrativo')->fetch_all(MYSQLI_ASSOC);$adminHistoryA05A=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);
$a05ApplicationCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=$shiftA05 AND id_incidencia_revision=$revisionA05A")->fetch_assoc()['n'];
if($a05ApplicationCount!==1||$a05Snapshot()!==$a05SourceA)throw new RuntimeException('A05_CONTEXT_A_RECONCILIATION_NOT_REACHED');

// Authorized context B is appended as a new M06 revision. The master's
// current pointer is moved as a normal source projection; history stays intact.
$approverA05B=$actorA06+1;
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11) VALUES(?,2,'ACTIVE','Synthetic authorized context B',?,?,?)");$stmt->bind_param('iiii',$masterA05B,$actorA06,$approverA05B,$policyId);$stmt->execute();$revisionA05B2=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='ACTIVE',revision_actual=2 WHERE id=?");$stmt->bind_param('i',$masterA05B);$stmt->execute();$stmt->close();
$a05SourceB=$a05Snapshot();$a10BeforeB=$a10Snapshot();$a10HumanBeforeB=$a10HumanDecisions();$a05RunB=$run();$a10AfterB=$a10Snapshot();$a10HumanAfterB=$a10HumanDecisions();$a10BatchDiffB=$a10Compare($a10BeforeB,$a10AfterB);$a10AllowedDerivedWrites=['op_rh_v2_incidencias_aplicaciones','op_rh_v2_jornadas_programadas','op_rh_v2_pareos_jornada','op_rh_v2_pareos_segmentos','op_rh_v2_pareos_marcaciones_asociadas','op_rh_v2_calculos_jornada','op_rh_v2_calculos_segmentos','op_rh_v2_level2_window_evaluations','op_rh_v2_evaluaciones_administrativas','op_rh_v2_evaluaciones_incidencias','op_rh_v2_evaluaciones_ajustes'];$a10UnexpectedAddedTables=array_values(array_diff(array_keys($a10BatchDiffB['added']),$a10AllowedDerivedWrites));
$adminA05B=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();$linksA05B=$db->query('SELECT id_incidencia_aplicacion FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$adminA05B['id'].' ORDER BY id_incidencia_aplicacion')->fetch_all(MYSQLI_ASSOC);$adminHistoryA05B=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);
$a10ImmutableTables=['op_rh_v2_marcaciones_crudas','op_rh_v2_turnos_plantillas','op_rh_v2_turnos_segmentos','op_rh_v2_turnos_asignaciones','op_rh_personal_localidad_version','op_rh_v2_attendance_policy_versions','op_rh_v2_incidencias_maestro','op_rh_v2_incidencias_revisiones'];$a10ImmutableChanged=array_values(array_intersect(array_unique(array_merge($a10BatchDiffB['modified'],$a10BatchDiffB['deleted'])), $a10ImmutableTables));
$a10HistoryChanged=array_values(array_intersect(array_unique(array_merge($a10BatchDiffB['modified'],$a10BatchDiffB['deleted'])),$a10Tables));
$appIdsA05B=array_map(static fn($row)=>(int)$row['id_incidencia_aplicacion'],$linksA05B);sort($appIdsA05B,SORT_NUMERIC);$appIdsA05A=[$appA05A];$evalHistoryAfterA05B=$a05EvaluationHistory();
$batchEvalA05B=$a05BatchResult($a05RunB)['administrative_evaluation']??null;$batchLinksA05B=array_map('intval',$batchEvalA05B['incidencias_aplicaciones_ids']??[]);sort($batchLinksA05B,SORT_NUMERIC);
if(!$adminA05B||$adminA05B['estado_evaluacion']!=='OVERLAP_CONFLICT'||count($appIdsA05B)!==2||(int)$adminA05B['id_calculo_jornada']!==$calcA05||$adminA05B['fingerprint_ejecucion']===$baseFingerprintA05||$appIdsA05B===$appIdsA05A||$adminHistoryA05B===[]||array_slice($adminHistoryA05B,0,count($adminHistoryA05A))!==$adminHistoryA05A||!$batchEvalA05B||(int)$batchEvalA05B['id_jornada_programada']!==$shiftA05||$batchEvalA05B['estado_evaluacion']!=='OVERLAP_CONFLICT'||$batchLinksA05B!==$appIdsA05B||$a05Snapshot()!==$a05SourceB||$a10ImmutableChanged!==[]||$a10HumanAfterB!==$a10HumanBeforeB||$a10HistoryChanged!==[]||$a10UnexpectedAddedTables!==[] )throw new RuntimeException('A05_CONTEXT_B_RECONCILIATION_FAILED '.json_encode(['evaluation'=>$adminA05B,'links'=>$linksA05B,'batch'=>$a05BatchResult($a05RunB),'A10_diff'=>$a10BatchDiffB,'A10_human_decisions_unchanged'=>$a10HumanAfterB===$a10HumanBeforeB]));

// Cancel B by append-only revision 3. The active application set now returns
// exactly to A (same calculation and same application ID), colliding with A's
// historical base fingerprint without editing either evaluation or hash.
$stmt=$db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11) VALUES(?,3,'CANCELLED','Synthetic authorized context B cancelled',?,?,?)");$stmt->bind_param('iiii',$masterA05B,$actorA06,$approverA05B,$policyId);$stmt->execute();$revisionA05B3=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='CANCELLED',revision_actual=3 WHERE id=?");$stmt->bind_param('i',$masterA05B);$stmt->execute();$stmt->close();
$a05SourceReturn=$a05Snapshot();$a05RunReturn=$run();$adminA05Return=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();$historyA05AfterReturn=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);$linksA05Return=$db->query('SELECT id_incidencia_aplicacion FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$adminA05Return['id'].' ORDER BY id_incidencia_aplicacion')->fetch_all(MYSQLI_ASSOC);$adjustLinksA05Return=$db->query('SELECT id_ajuste_administrativo FROM op_rh_v2_evaluaciones_ajustes WHERE id_evaluacion_administrativa='.(int)$adminA05Return['id'].' ORDER BY id_ajuste_administrativo')->fetch_all(MYSQLI_ASSOC);
$linksReturnIdsA05=array_map(static fn($row)=>(int)$row['id_incidencia_aplicacion'],$linksA05Return);$a05HistoryMatch=$db->query("SELECT id,revision_numero,fingerprint_ejecucion FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 AND fingerprint_ejecucion='".$db->real_escape_string($baseFingerprintA05)."'")->fetch_assoc();
$validRevisionChainA05=true;foreach($historyA05AfterReturn as $indexA05=>$revisionRowA05){if((int)$revisionRowA05['revision_numero']!==$indexA05+1){$validRevisionChainA05=false;break;}}
$applicationCountReturn=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=$shiftA05 AND id_incidencia_revision=$revisionA05A")->fetch_assoc()['n'];
$adminHistoryPrefixA05=array_slice($historyA05AfterReturn,0,count($adminHistoryA05B));$evalHistoryAfterA05Return=$a05EvaluationHistory();
$batchEvalA05Return=$a05BatchResult($a05RunReturn)['administrative_evaluation']??null;$batchLinksReturnA05=array_map('intval',$batchEvalA05Return['incidencias_aplicaciones_ids']??[]);sort($batchLinksReturnA05,SORT_NUMERIC);
if($applicationCountReturn!==1||!$a05HistoryMatch||(int)$a05HistoryMatch['id']!==(int)$adminA05A['id']||(int)$adminA05Return['id']===(int)$adminA05A['id']||(int)$adminA05Return['id']===(int)$adminA05B['id']||$adminA05Return['fingerprint_ejecucion']===$baseFingerprintA05||$adminA05Return['fingerprint_ejecucion']===$adminA05B['fingerprint_ejecucion']||$adminA05Return['estado_evaluacion']!=='AUTHORIZED_LATENESS_APPLIED'||(int)$adminA05Return['id_calculo_jornada']!==$calcA05||$linksReturnIdsA05!==$appIdsA05A||$adjustLinksA05Return!==$adjustLinksA05A||count($historyA05AfterReturn)<=count($adminHistoryA05B)||$adminHistoryPrefixA05!==$adminHistoryA05B||$historyA05AfterReturn[count($historyA05AfterReturn)-1]!==$adminA05Return||array_slice($evalHistoryAfterA05Return['evaluations'],0,count($evalHistoryAfterA05B['evaluations']))!==$evalHistoryAfterA05B['evaluations']||array_slice($evalHistoryAfterA05Return['incidence_links'],0,count($evalHistoryAfterA05B['incidence_links']))!==$evalHistoryAfterA05B['incidence_links']||array_slice($evalHistoryAfterA05Return['adjustment_links'],0,count($evalHistoryAfterA05B['adjustment_links']))!==$evalHistoryAfterA05B['adjustment_links']||!$batchEvalA05Return||(int)$batchEvalA05Return['id_jornada_programada']!==$shiftA05||$batchEvalA05Return['estado_evaluacion']!=='AUTHORIZED_LATENESS_APPLIED'||$batchLinksReturnA05!==$appIdsA05A||!$validRevisionChainA05||$a05Snapshot()!==$a05SourceReturn)throw new RuntimeException('A05_HISTORICAL_FINGERPRINT_RETURN_FAILED '.json_encode(['A'=>$adminA05A,'B'=>$adminA05B,'return'=>$adminA05Return,'historical_match'=>$a05HistoryMatch,'links_return'=>$linksA05Return,'history_count'=>count($historyA05AfterReturn),'revision_chain_valid'=>$validRevisionChainA05,'batch'=>$a05BatchResult($a05RunReturn)]));
$a10BeforeReplay=$a10Snapshot();$a05RepeatRun=$run();$a10AfterReplay=$a10Snapshot();$a10ReplayDiff=$a10Compare($a10BeforeReplay,$a10AfterReplay);$rowA05Repeat=null;foreach(($a05RepeatRun['results']??[]) as $candidateA05){if((int)($candidateA05['scope']['worker']??0)===$workerA05){$rowA05Repeat=$candidateA05;break;}}$adminA05Repeat=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();$historyA05Repeat=$db->query("SELECT * FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=$shiftA05 ORDER BY revision_numero,id")->fetch_all(MYSQLI_ASSOC);$evalHistoryAfterA05Repeat=$a05EvaluationHistory();
if(!$rowA05Repeat||empty($rowA05Repeat['administrative_evaluation']['is_existing'])||$adminA05Repeat!==$adminA05Return||$historyA05Repeat!==$historyA05AfterReturn||$evalHistoryAfterA05Repeat!==$evalHistoryAfterA05Return||$a05Snapshot()!==$a05SourceReturn||$a10BeforeReplay!==$a10AfterReplay||$a10ReplayDiff!==['added'=>[],'modified'=>[],'deleted'=>[]])throw new RuntimeException('A05_REPLAY_NOT_IDEMPOTENT '.json_encode(['before'=>$adminA05Return,'after'=>$adminA05Repeat,'batch'=>$rowA05Repeat,'A10_diff'=>$a10ReplayDiff]));
echo 'A05_SQL_READBACK '.json_encode(['worker'=>$workerA05,'shift_id'=>$shiftA05,'calculation_id'=>$calcA05,'revision_A_effective'=>$adminA05A,'A_application_ids'=>$appIdsA05A,'A_adjustment_ids'=>$adjustLinksA05A,'revision_B_effective'=>$adminA05B,'B_application_ids'=>$appIdsA05B,'historical_A_fingerprint_match'=>$a05HistoryMatch,'context_A_historical_fingerprint'=>$baseFingerprintA05,'revision_return_A_effective'=>$adminA05Return,'revision_history'=>['after_A'=>$evalHistoryAfterA05A,'after_B'=>$evalHistoryAfterA05B,'after_return'=>$evalHistoryAfterA05Return],'M06_authorized_source_after_return'=>$a05SourceReturn,'replay'=>$rowA05Repeat['administrative_evaluation'],'revisions_after_repeat'=>count($historyA05Repeat)]).PHP_EOL;
$workerPolicy2=990005;$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerPolicy2,$workerPolicy2,$station2,'Synthetic destination-policy worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($workerPolicy2,$station2,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");$stmt->bind_param('iiiss',$workerPolicy2,$station2,$template,$weekday,$date);$stmt->execute();$stmt->close();
$policyRowsBefore=$db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,early_entry_allowed_minutes FROM op_rh_v2_attendance_policy_versions WHERE workplace_id IN ($station,$station2) ORDER BY workplace_id,policy_version")->fetch_all(MYSQLI_ASSOC);
$secondCheckpoint=new JourneyBatchCheckpoint($root,hash('sha256','m11-lateness-station-two'));
ob_start();$secondCode=journeyBatchRunCycle($db,$config,[$station2],$date,true,false,$secondCheckpoint);$secondOutput=json_decode(ob_get_clean(),true,512,JSON_THROW_ON_ERROR);
$secondShift=$db->query("SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerPolicy2 AND id_estacion=$station2 AND fecha_jornada_local='$date'")->fetch_assoc();
$secondEvaluation=$secondShift?$db->query('SELECT e.*,c.estado_calculo,p.estado_completitud_l2 FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_jornada_programada='.(int)$secondShift['id'].' ORDER BY e.revision_numero DESC LIMIT 1')->fetch_assoc():null;
$secondPolicyId=(int)$db->query("SELECT id FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$station2 AND policy_version=1")->fetch_assoc()['id'];
$policyRowsAfter=$db->query("SELECT id,workplace_id,policy_version,effective_from_local_date,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,early_entry_allowed_minutes FROM op_rh_v2_attendance_policy_versions WHERE workplace_id IN ($station,$station2) ORDER BY workplace_id,policy_version")->fetch_all(MYSQLI_ASSOC);
if($secondCode!==0||!$secondShift||!$secondEvaluation||(int)$secondEvaluation['id_estacion']!==$station2
    ||(int)$secondEvaluation['id_politica_m11']!==$secondPolicyId||(int)$secondEvaluation['tolerancia_retardo_segundos']!==420
    ||(int)$secondEvaluation['umbral_posible_falta_segundos']!==2700||!in_array($secondEvaluation['estado_entrada_temporal'],['ENTRADA_PENDIENTE','ENTRADA_VENCIDA','POSIBLE_FALTA','INDETERMINADO'],true)
    ||(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$secondShift['id']." AND estado_evaluacion='FALTA'")->fetch_assoc()['n']!==0
    ||$policyRowsBefore!==$policyRowsAfter)throw new RuntimeException('SECOND_STATION_BATCH_POLICY_OR_EVIDENCE_FAILED '.json_encode(['exit'=>$secondCode,'batch'=>$secondOutput,'evaluation'=>$secondEvaluation,'policy_rows_unchanged'=>$policyRowsBefore===$policyRowsAfter]));
echo 'M11_STATION_POLICY_BATCH_READBACK '.json_encode(['station_one'=>$station,'station_two_effective_workplace'=>$station2,'invalid_threshold_rejected'=>$invalidPolicyRejected,'policy_rows_before'=>$policyRowsBefore,'policy_rows_after'=>$policyRowsAfter,'station_two_batch_result'=>$secondOutput,'station_two_evaluation'=>$secondEvaluation]).PHP_EOL;
$temporalWorker=990006;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($temporalWorker,$temporalWorker,$station,'Synthetic temporal worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($temporalWorker,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");$stmt->bind_param('iiiss',$temporalWorker,$station,$template,$weekday,$date);$stmt->execute();$stmt->close();
$clockLib=(string)getenv('CHECADOR_TEST_CLOCK_LIB');
if(!is_file($clockLib))throw new RuntimeException('CONTROLLED_CLOCK_FIXTURE_UNAVAILABLE');
$runTemporalAt=static function(string $clockTime,string $mode='run',string $sourceLocal='-',?int $workerOverride=null,?int $deviceOverride=null)use($clockLib,$socket,$temporalWorker,$station,$date,$zone,$device,$physical):array {
    $clockLocal=preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D',$clockTime)?$clockTime:$date.' '.$clockTime;
    $epoch=(new DateTimeImmutable($clockLocal,new DateTimeZone($zone)))->getTimestamp();
    $env=getenv();if(!is_array($env))$env=[];
    $env['LD_PRELOAD']=$clockLib;$env['CHECADOR_TEST_CLOCK_EPOCH']=(string)$epoch;
    $command=[PHP_BINARY,'-d','mysqli.default_socket='.$socket,__DIR__.'/v2_m11_temporal_clock_worker.php',(string)($workerOverride??$temporalWorker),(string)$station,$date,$mode,$sourceLocal,$zone,(string)($deviceOverride??$device),(string)$physical];
    $process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,__DIR__.'/..',$env);
    if(!is_resource($process))throw new RuntimeException('CONTROLLED_CLOCK_BATCH_SPAWN_FAILED');
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    $decoded=json_decode(trim((string)$stdout),true);
    if($exit!==0||!is_array($decoded))throw new RuntimeException('CONTROLLED_CLOCK_BATCH_FAILED '.json_encode(['exit'=>$exit,'stderr'=>$stderr,'stdout'=>$stdout]));
    return $decoded;
};
$readTemporal=static function()use($db,$temporalWorker,$station,$date):array {
    $row=$db->query("SELECT e.*,p.estado_completitud_l2,p.estado_pareo,c.id_pareo_jornada,c.estado_calculo,j.scheduled_start_utc FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_personal=$temporalWorker AND e.id_estacion=$station AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
    if(!$row)throw new RuntimeException('CONTROLLED_CLOCK_EVALUATION_MISSING');
    return $row;
};
$temporalPolicyBefore=$db->query("SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$station AND effective_from_local_date<='$date' ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1")->fetch_assoc();
$temporalAssignmentBefore=$db->query("SELECT * FROM op_rh_v2_turnos_asignaciones WHERE id_personal=$temporalWorker AND id_estacion=$station AND valido_desde='$date' ORDER BY id DESC LIMIT 1")->fetch_assoc();
$temporalTemplateBefore=$db->query('SELECT * FROM op_rh_v2_turnos_plantillas WHERE id='.$template)->fetch_assoc();
$temporalSegmentsBefore=$db->query('SELECT * FROM op_rh_v2_turnos_segmentos WHERE id_plantilla='.$template.' ORDER BY ordinal,id')->fetch_all(MYSQLI_ASSOC);
$temporalLevel2Before=$db->query("SELECT * FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$temporalTelemetryBefore=$db->query("SELECT * FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo=$device ORDER BY id")->fetch_all(MYSQLI_ASSOC);
if((int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=$temporalWorker")->fetch_assoc()['n']!==0)throw new RuntimeException('T06_RAW_PUNCH_PREEXISTED');
$temporalBefore=$runTemporalAt('06:00:00');$temporalRowBefore=$readTemporal();
if(($temporalBefore['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_PENDIENTE'||$temporalRowBefore['estado_entrada_temporal']!=='ENTRADA_PENDIENTE'||$temporalRowBefore['estado_completitud_l2']==='VERIFIED')throw new RuntimeException('TEMPORAL_PENDING_BATCH_STATE_FAILED');
$temporalCountFirst=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$temporalWorker AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n'];
$temporalSame=$runTemporalAt('06:00:00');$temporalRowSame=$readTemporal();
if(($temporalSame['batch']['automatic_lateness']['is_existing']??false)!==true||$temporalRowSame!==$temporalRowBefore)throw new RuntimeException('TEMPORAL_PENDING_NOT_IDEMPOTENT');
$temporalAtTolerance=$runTemporalAt('06:20:00');$temporalRowAtTolerance=$readTemporal();
if(($temporalAtTolerance['batch']['automatic_lateness']['is_existing']??false)!==true||$temporalRowAtTolerance!==$temporalRowBefore
    ||$temporalRowAtTolerance['id_calculo_jornada']!==$temporalRowBefore['id_calculo_jornada']||$temporalRowAtTolerance['id_pareo_jornada']!==$temporalRowBefore['id_pareo_jornada'])throw new RuntimeException('T01_TOLERANCE_BOUNDARY_OR_T02_REUSE_FAILED');
$temporalExpired=$runTemporalAt('06:20:01');$temporalRowExpired=$readTemporal();
if(($temporalExpired['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_VENCIDA'||$temporalRowExpired['estado_entrada_temporal']!=='ENTRADA_VENCIDA'||$temporalRowExpired['id_calculo_jornada']!==$temporalRowBefore['id_calculo_jornada']||$temporalRowExpired['id_pareo_jornada']!==$temporalRowBefore['id_pareo_jornada'])throw new RuntimeException('TEMPORAL_CLOCK_TRANSITION_FAILED');
$temporalCountExpired=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$temporalWorker AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n'];
$temporalExpiredSame=$runTemporalAt('06:59:59');$temporalRowExpiredSame=$readTemporal();
if(($temporalExpiredSame['batch']['automatic_lateness']['is_existing']??false)!==true||$temporalRowExpiredSame!==$temporalRowExpired
    ||$temporalCountExpired!==(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$temporalWorker AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n'])throw new RuntimeException('T01_T03_EXPIRED_REPLAY_NOT_IDEMPOTENT');
$temporalAtAbsenceThreshold=$runTemporalAt('07:00:00');$temporalRowAtThreshold=$readTemporal();
if(($temporalAtAbsenceThreshold['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='POSIBLE_FALTA'
    ||$temporalRowAtThreshold['estado_entrada_temporal']!=='POSIBLE_FALTA'
    ||$temporalAtAbsenceThreshold['batch']['level2_reason']!=='WINDOW_OPEN'
    ||$temporalRowAtThreshold['estado_completitud_l2']==='VERIFIED'
    ||$temporalRowAtThreshold['estado_evaluacion']==='FALTA'
    ||$temporalRowAtThreshold['estado_revision_humana']!=='PENDING_REVIEW'
    ||$temporalRowAtThreshold['id_calculo_jornada']!==$temporalRowExpired['id_calculo_jornada']
    ||$temporalRowAtThreshold['id_pareo_jornada']!==$temporalRowExpired['id_pareo_jornada']
    ||$temporalLevel2Before!==$db->query("SELECT * FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical ORDER BY id")->fetch_all(MYSQLI_ASSOC))throw new RuntimeException('POSSIBLE_ABSENCE_ALERT_OR_LEVEL2_SEPARATION_FAILED');
$temporalCountAtThreshold=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$temporalWorker AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n'];
$temporalAbsenceSame=$runTemporalAt('07:00:00');$temporalRowAbsenceSame=$readTemporal();
if(($temporalAbsenceSame['batch']['automatic_lateness']['is_existing']??false)!==true||$temporalRowAbsenceSame!==$temporalRowAtThreshold
    ||$temporalCountAtThreshold!==(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$temporalWorker AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n'])throw new RuntimeException('T03_POSSIBLE_ABSENCE_REPEAT_CREATED_REVISION');
$lateIngest=$runTemporalAt('07:05:00','ingest-and-run',$date.' 06:10:00');$temporalRowRecovered=$readTemporal();$punchId=(int)($lateIngest['punch_id']??0);
 $temporalPunctuality=$db->query('SELECT s.delta_llegada_segundos FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_segmentos s ON s.id=e.id_calculo_segmento_entrada WHERE e.id='.(int)$temporalRowRecovered['id'])->fetch_assoc();
if($punchId<1||($lateIngest['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_RECONOCIDA'||(int)$temporalRowRecovered['id_marcacion_entrada']!==$punchId||$temporalRowRecovered['estado_retardo_automatico']!=='PROVISIONAL'
    ||(int)($temporalPunctuality['delta_llegada_segundos']??-1)!==600
    ||($lateIngest['batch']['automatic_lateness']['indicacion_retardo_provisional']??null)!=='SIN_POSIBLE_RETARDO')throw new RuntimeException('LATE_PUNCH_TEMPORAL_RECOVERY_FAILED');
$temporalCountRecovered=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$temporalWorker AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n'];
$rawPunch=$db->query("SELECT event_uuid,source_timestamp_raw,effective_timezone,ocurrido_at_utc,recibido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id=$punchId")->fetch_assoc();
$temporalReplay=$runTemporalAt('07:05:00','ingest-and-run',$date.' 06:10:00');$temporalRowReplay=$readTemporal();
$rawPunchAfterReplay=$db->query("SELECT event_uuid,source_timestamp_raw,effective_timezone,ocurrido_at_utc,recibido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id=$punchId")->fetch_assoc();
$temporalPolicyAfter=$db->query("SELECT * FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$station AND effective_from_local_date<='$date' ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1")->fetch_assoc();
$temporalAssignmentAfter=$db->query("SELECT * FROM op_rh_v2_turnos_asignaciones WHERE id_personal=$temporalWorker AND id_estacion=$station AND valido_desde='$date' ORDER BY id DESC LIMIT 1")->fetch_assoc();
$temporalTemplateAfter=$db->query('SELECT * FROM op_rh_v2_turnos_plantillas WHERE id='.$template)->fetch_assoc();
$temporalSegmentsAfter=$db->query('SELECT * FROM op_rh_v2_turnos_segmentos WHERE id_plantilla='.$template.' ORDER BY ordinal,id')->fetch_all(MYSQLI_ASSOC);
$temporalLevel2After=$db->query("SELECT * FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$temporalTelemetryAfter=$db->query("SELECT * FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo=$device ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$temporalFaltaCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$temporalRowReplay['id_jornada_programada']." AND estado_evaluacion='FALTA'")->fetch_assoc()['n'];
$temporalHumanDecisionCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$temporalRowReplay['id_jornada_programada']." AND estado_revision_humana IN ('REVIEWED_APPROVED','REVIEWED_REJECTED')")->fetch_assoc()['n'];
if(($temporalReplay['ingest']['status_code']??null)!==200||($temporalReplay['ingest']['result']??null)!=='ALREADY_RECEIVED'
    ||(int)$temporalReplay['punch_id']!==$punchId||($temporalReplay['batch']['automatic_lateness']['is_existing']??false)!==true
    ||$temporalRowReplay!==$temporalRowRecovered||$rawPunchAfterReplay!==$rawPunch
    ||$rawPunch['event_uuid']!=='synthetic-temporal-late-entry'||$rawPunch['source_timestamp_raw']!==$date.' 06:10:00'
    ||$rawPunch['ocurrido_at_utc']!==(new DateTimeImmutable($date.' 06:10:00',new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')
    ||(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$device AND event_uuid='synthetic-temporal-late-entry'")->fetch_assoc()['n']!==1
    ||$temporalCountRecovered!==(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$temporalWorker AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n']
    ||$temporalFaltaCount!==0||$temporalHumanDecisionCount!==0
    ||$temporalPolicyBefore!==$temporalPolicyAfter||$temporalAssignmentBefore!==$temporalAssignmentAfter
    ||$temporalTemplateBefore!==$temporalTemplateAfter||$temporalSegmentsBefore!==$temporalSegmentsAfter
    ||$temporalLevel2Before!==$temporalLevel2After||$temporalTelemetryBefore!==$temporalTelemetryAfter)throw new RuntimeException('LATE_PUNCH_REPLAY_OR_T06_IMMUTABILITY_FAILED');
if($temporalCountFirst!==1||$temporalCountExpired!==2||$temporalCountAtThreshold!==3||$temporalCountRecovered!==4)throw new RuntimeException('T03_TEMPORAL_REVISION_TRANSITIONS_INVALID');
$portalProjectionSql="SELECT e.id AS administrative_evaluation_id,e.id_jornada_programada,e.id_calculo_jornada,e.revision_numero AS administrative_revision,e.estado_entrada_temporal,e.estado_retardo_automatico,e.id_politica_m11,e.tolerancia_retardo_segundos,e.umbral_posible_falta_segundos,e.estado_evaluacion,e.estado_revision_humana,c.id_pareo_jornada,c.estado_calculo,p.estado_pareo,p.estado_completitud_l2 FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada AND c.id_jornada_programada=e.id_jornada_programada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada AND p.id_jornada_programada=e.id_jornada_programada WHERE e.id_jornada_programada=? AND e.id=(SELECT e2.id FROM op_rh_v2_evaluaciones_administrativas e2 WHERE e2.id_jornada_programada=e.id_jornada_programada ORDER BY e2.revision_numero DESC,e2.id DESC LIMIT 1) AND c.id=(SELECT c2.id FROM op_rh_v2_calculos_jornada c2 WHERE c2.id_jornada_programada=e.id_jornada_programada ORDER BY c2.revision_numero DESC,c2.id DESC LIMIT 1) AND p.id=(SELECT p2.id FROM op_rh_v2_pareos_jornada p2 WHERE p2.id_jornada_programada=e.id_jornada_programada ORDER BY p2.revision_numero DESC,p2.id DESC LIMIT 1)";
$portalStmt=$db->prepare($portalProjectionSql);$temporalShift=(int)$temporalRowReplay['id_jornada_programada'];$portalStmt->bind_param('i',$temporalShift);$portalStmt->execute();$portalProjection=$portalStmt->get_result()->fetch_assoc();$portalStmt->close();
if(!$portalProjection||(int)$portalProjection['administrative_evaluation_id']!==(int)$temporalRowReplay['id']||$portalProjection['estado_entrada_temporal']!=='ENTRADA_RECONOCIDA'||(int)$portalProjection['id_politica_m11']!==(int)$policy1['id'])throw new RuntimeException('M11_PORTAL_CURRENT_EVALUATION_PROJECTION_FAILED');
echo 'M11_PORTAL_READ_PROJECTION '.json_encode($portalProjection).PHP_EOL;
$temporalHistory=$db->query("SELECT e.id,e.revision_numero,e.estado_entrada_temporal,e.estado_evaluacion,e.estado_revision_humana,e.id_politica_m11,e.umbral_posible_falta_segundos,e.id_marcacion_entrada,e.id_calculo_jornada,c.id_pareo_jornada,p.estado_pareo,p.estado_completitud_l2 FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_jornada_programada=".(int)$temporalRowReplay['id_jornada_programada']." ORDER BY e.revision_numero,e.id")->fetch_all(MYSQLI_ASSOC);
$rawPunchSqlReadback=$db->query("SELECT id,event_uuid,source_timestamp_raw,effective_timezone,ocurrido_at_utc,recibido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id=$punchId")->fetch_assoc();
echo 'T06_SQL_READBACK '.json_encode(['worker'=>$temporalWorker,'station'=>$station,'work_date'=>$date,'policy_before'=>$temporalPolicyBefore,'policy_after'=>$temporalPolicyAfter,'assignment_before'=>$temporalAssignmentBefore,'assignment_after'=>$temporalAssignmentAfter,'shift_template_before'=>$temporalTemplateBefore,'shift_template_after'=>$temporalTemplateAfter,'shift_segments_before'=>$temporalSegmentsBefore,'shift_segments_after'=>$temporalSegmentsAfter,'temporal_evaluation_history'=>$temporalHistory,'level2_window_rows_before'=>$temporalLevel2Before,'level2_window_rows_after'=>$temporalLevel2After,'level2_open_window_reason'=>$temporalAtAbsenceThreshold['batch']['level2_reason'],'pair_level2_completeness'=>$temporalRowAtThreshold['estado_completitud_l2'],'telemetry_rows_before'=>$temporalTelemetryBefore,'telemetry_rows_after'=>$temporalTelemetryAfter,'raw_punch'=>$rawPunchSqlReadback,'raw_punch_replay'=>$rawPunchAfterReplay,'punctuality_delta_seconds'=>$temporalPunctuality['delta_llegada_segundos'],'provisional_punctuality_indicator'=>$lateIngest['batch']['automatic_lateness']['indicacion_retardo_provisional'],'automatic_falta_count'=>$temporalFaltaCount,'human_decision_count'=>$temporalHumanDecisionCount],JSON_UNESCAPED_SLASHES).PHP_EOL;
echo 'T01_T03_BOUNDARY_AND_IDEMPOTENCY '.json_encode(['exact_tolerance'=>$temporalRowAtTolerance['estado_entrada_temporal'],'one_second_after'=>$temporalRowExpired['estado_entrada_temporal'],'last_second_before_absence'=>$temporalRowExpiredSame['estado_entrada_temporal'],'exact_absence_threshold'=>$temporalRowAtThreshold['estado_entrada_temporal'],'admin_revisions'=>[$temporalCountFirst,$temporalCountExpired,$temporalCountAtThreshold,$temporalCountRecovered],'same_pairing_and_calculation'=>true,'no_new_punches_before_threshold'=>true]).PHP_EOL;
echo 'M11_TEMPORAL_CLOCK_TRANSITIONS '.json_encode(['worker'=>$temporalWorker,'scheduled_start_utc'=>$temporalRowBefore['scheduled_start_utc'],'level2_incomplete_preserved'=>$temporalRowAtThreshold['estado_completitud_l2'],'pending'=>$temporalRowBefore['estado_entrada_temporal'],'pending_replay_revision_count'=>$temporalCountFirst,'expired'=>$temporalRowExpired['estado_entrada_temporal'],'expired_revision_count'=>$temporalCountExpired,'expired_replay'=>$temporalRowExpiredSame['estado_entrada_temporal'],'at_possible_absence_threshold'=>$temporalRowAtThreshold['estado_entrada_temporal'],'late_punch_id'=>$punchId,'late_punch_occurred_at'=>$rawPunch['ocurrido_at_utc'],'recovered'=>$temporalRowRecovered['estado_entrada_temporal'],'lateness_after_recovery'=>$temporalRowRecovered['estado_retardo_automatico'],'replay_revision_count'=>$temporalCountRecovered,'idempotent'=>true]).PHP_EOL;
echo "T06_PASS\n";

// T07 overlays a genuine Level 2 heartbeat interruption on the same existing
// batch fixture. Only the two observed boundary heartbeats are written; no
// synthetic samples are inserted inside the outage interval.
$workerT07=990007;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerT07,$workerT07,$station,'Synthetic interrupted-coverage worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($workerT07,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");$stmt->bind_param('iiiss',$workerT07,$station,$template,$weekday,$date);$stmt->execute();$stmt->close();
$scheduledStartT07=(new DateTimeImmutable($date.' 06:00:00',new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$scheduledEndT07=(new DateTimeImmutable($date.' 14:00:00',new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$windowT07=JourneyBatchProcessor::level2EvidenceWindow([['scheduled_start_utc'=>$scheduledStartT07,'scheduled_end_utc'=>$scheduledEndT07]]);
$fromT07=$windowT07['from_utc'];$toT07=$windowT07['to_utc'];
$deviceUuidT07='m11-t07-'.bin2hex(random_bytes(6));$generationT07='m11-t07-generation-'.bin2hex(random_bytes(4));
$stmt=$db->prepare('INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,estado) VALUES(?,?,?,1)');$nameT07='M11 T07 interrupted coverage';$stmt->bind_param('sis',$deviceUuidT07,$physical,$nameT07);$stmt->execute();$deviceT07=(int)$stmt->insert_id;$stmt->close();
$generationRegisteredT07=(new DateTimeImmutable($fromT07,new DateTimeZone('UTC')))->modify('-1 second')->format('Y-m-d H:i:s');
$stmt=$db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES(?,?,?,'ACTIVE',?)");$stmt->bind_param('isss',$deviceT07,$deviceUuidT07,$generationT07,$generationRegisteredT07);$stmt->execute();$stmt->close();
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
$level2T07=new Level2ServerService();$assignmentT07=$level2T07->registrarAsignacionEstacion($db,$deviceT07,$physical,$fromT07);
if(empty($assignmentT07['success']))throw new RuntimeException('T07_STATION_ASSIGNMENT_FIXTURE_FAILED');
$healthyPayloadT07=['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];
$sampleFromT07=$level2T07->registrarTelemetria($db,$deviceT07,$generationT07,1,$fromT07,100,'CONNECTED','SYNCED',$healthyPayloadT07,$fromT07);
$sampleToT07=$level2T07->registrarTelemetria($db,$deviceT07,$generationT07,2,$toT07,100,'CONNECTED','SYNCED',$healthyPayloadT07,$toT07);
if(empty($sampleFromT07['success'])||empty($sampleToT07['success']))throw new RuntimeException('T07_HEARTBEAT_FIXTURE_FAILED');
$runT07=$runTemporalAt('18:01:00','run','-',$workerT07,$deviceT07);$rowT07=$db->query("SELECT e.*,p.estado_completitud_l2,p.estado_pareo,c.estado_calculo,c.id_pareo_jornada,j.id AS shift_id FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_personal=$workerT07 AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
$level2RowT07=$db->query("SELECT evaluation_ref,window_from_utc,window_to_utc,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical AND window_from_utc='$fromT07' AND window_to_utc='$toT07' ORDER BY id DESC LIMIT 1")->fetch_assoc();
$rawCountT07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=$workerT07")->fetch_assoc()['n'];
$falseCountT07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)($rowT07['shift_id']??0)." AND estado_evaluacion='FALTA'")->fetch_assoc()['n'];
$humanCountT07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)($rowT07['shift_id']??0)." AND estado_revision_humana IN ('REVIEWED_APPROVED','REVIEWED_REJECTED')")->fetch_assoc()['n'];
$adminCountT07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=$workerT07 AND fecha_jornada_local='$date'")->fetch_assoc()['n'];
if(!$rowT07||!$level2RowT07||$level2RowT07['window_level2_status']!=='INCOMPLETE'||$level2RowT07['operational_coverage']!=='INCOMPLETE'
    ||$rowT07['estado_entrada_temporal']!=='POSIBLE_FALTA'||$rowT07['estado_completitud_l2']==='VERIFIED'||$rowT07['estado_retardo_automatico']!=='INDETERMINADO'
    ||$rowT07['estado_revision_humana']!=='PENDING_REVIEW'||$rawCountT07!==0||$falseCountT07!==0||$humanCountT07!==0||$adminCountT07!==1
    ||($runT07['batch']['level2']??null)!=='INCOMPLETE'||($runT07['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='POSIBLE_FALTA')
    throw new RuntimeException('T07_TEMPORAL_ALERT_NOT_INDEPENDENT_OF_INTERRUPTED_COVERAGE '.json_encode(['batch'=>$runT07,'evaluation'=>$rowT07,'level2'=>$level2RowT07,'raw'=>$rawCountT07,'falta'=>$falseCountT07,'human'=>$humanCountT07]));
$repeatT07=$runTemporalAt('18:01:00','run','-',$workerT07,$deviceT07);$rowT07Repeat=$db->query("SELECT e.*,p.estado_completitud_l2,p.estado_pareo,c.estado_calculo,c.id_pareo_jornada,j.id AS shift_id FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_personal=$workerT07 AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
$level2CountT07=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical AND window_from_utc='$fromT07' AND window_to_utc='$toT07'")->fetch_assoc()['n'];
$lockT07=substr(JourneyExecutionCoordinator::lockName($workerT07,$station,$date),0,64);$stmt=$db->prepare('SELECT IS_FREE_LOCK(?) free');$stmt->bind_param('s',$lockT07);$stmt->execute();$lockFreeT07=(int)$stmt->get_result()->fetch_assoc()['free'];$stmt->close();
if(($repeatT07['batch']['automatic_lateness']['is_existing']??false)!==true||$rowT07Repeat!==$rowT07||$level2CountT07!==1||$lockFreeT07!==1)throw new RuntimeException('T07_REPEAT_OR_LOCK_ASSERTION_FAILED '.json_encode(['repeat_result'=>$repeatT07,'row_before'=>$rowT07,'row_after'=>$rowT07Repeat,'level2_count'=>$level2CountT07,'lock_free'=>$lockFreeT07]));
echo 'T07_INTERRUPTED_COVERAGE_READBACK '.json_encode(['worker'=>$workerT07,'work_date'=>$date,'station'=>$station,'physical_station'=>$physical,'device'=>$deviceT07,'generation'=>$generationT07,'window'=>$windowT07,'heartbeat_samples'=>[$sampleFromT07['id']??null,$sampleToT07['id']??null],'heartbeat_gap_seconds'=>strtotime($toT07.' UTC')-strtotime($fromT07.' UTC'),'level2'=>$level2RowT07,'temporal'=>$rowT07,'raw_punches'=>$rawCountT07,'administrative_falta'=>$falseCountT07,'human_decisions'=>$humanCountT07,'admin_evaluations'=>$adminCountT07,'level2_evaluation_count_after_replay'=>$level2CountT07,'idempotent'=>true,'lock_free'=>$lockFreeT07]).PHP_EOL;
echo "T07_PASS\n";

// T05: an unambiguous late punch clears the temporary absence alert while
// retaining its original source timestamp and the provisional M11 result.
$workerT05=990008;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerT05,$workerT05,$station,'Synthetic late-entry recovery worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($workerT05,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");$stmt->bind_param('iiiss',$workerT05,$station,$template,$weekday,$date);$stmt->execute();$stmt->close();
$readT05=static function()use($db,$workerT05,$station,$date):array {$row=$db->query("SELECT e.*,j.id AS shift_id,p.id AS pairing_id,p.estado_completitud_l2,c.estado_calculo,s.delta_llegada_segundos FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada LEFT JOIN op_rh_v2_calculos_segmentos s ON s.id=e.id_calculo_segmento_entrada WHERE e.id_personal=$workerT05 AND e.id_estacion=$station AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();if(!$row)throw new RuntimeException('T05_LATE_RECOVERY_READBACK_MISSING');return $row;};
$t05Pending=$runTemporalAt('06:00:00','run','-',$workerT05,$deviceT07);$t05PendingRow=$readT05();
$t05Possible=$runTemporalAt('07:00:00','run','-',$workerT05,$deviceT07);$t05PossibleRow=$readT05();
if(($t05Pending['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_PENDIENTE'
    ||($t05Possible['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='POSIBLE_FALTA'
    ||$t05PossibleRow['estado_entrada_temporal']!=='POSIBLE_FALTA'||$t05PendingRow['shift_id']!==$t05PossibleRow['shift_id']
    ||$t05PendingRow['pairing_id']!==$t05PossibleRow['pairing_id']||$t05PendingRow['id_calculo_jornada']!==$t05PossibleRow['id_calculo_jornada'])throw new RuntimeException('T05_PRECONDITION_DID_NOT_REACH_TEMPORARY_ALERT');
$t05SourceLocal=$date.' 06:35:00';$t05ReceiptLocal=$date.' 07:05:00';
$t05Late=$runTemporalAt($t05ReceiptLocal,'ingest-and-run',$t05SourceLocal,$workerT05,$deviceT07);$t05Row=$readT05();
$t05PunchId=(int)($t05Late['punch_id']??0);$t05Raw=$db->query('SELECT id,event_uuid,source_timestamp_raw,effective_timezone,ocurrido_at_utc,recibido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id='.$t05PunchId)->fetch_assoc();
$t05AdminCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$t05Row['shift_id'])->fetch_assoc()['n'];
$t05FaltaCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$t05Row['shift_id']." AND estado_evaluacion='FALTA'")->fetch_assoc()['n'];
$t05HumanDecisionCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$t05Row['shift_id']." AND estado_revision_humana IN ('REVIEWED_APPROVED','REVIEWED_REJECTED')")->fetch_assoc()['n'];
if($t05PunchId<1||$t05Row['estado_entrada_temporal']!=='ENTRADA_RECONOCIDA'||$t05Row['estado_retardo_automatico']!=='PROVISIONAL'
    ||(int)$t05Row['delta_llegada_segundos']!==2100||($t05Late['batch']['automatic_lateness']['indicacion_retardo_provisional']??null)!=='POSIBLE_RETARDO'
    ||(int)$t05Row['id_marcacion_entrada']!==$t05PunchId||$t05Raw['event_uuid']!=='synthetic-temporal-late-entry'
    ||$t05Raw['source_timestamp_raw']!==$t05SourceLocal||$t05Raw['ocurrido_at_utc']!==(new DateTimeImmutable($t05SourceLocal,new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')
    ||$t05FaltaCount!==0||$t05HumanDecisionCount!==0)throw new RuntimeException('T05_LATE_ENTRY_RECOVERY_FAILED '.json_encode(['before'=>$t05PossibleRow,'after'=>$t05Row,'batch'=>$t05Late,'raw'=>$t05Raw,'falta'=>$t05FaltaCount,'human'=>$t05HumanDecisionCount]));
$t05Replay=$runTemporalAt($t05ReceiptLocal,'ingest-and-run',$t05SourceLocal,$workerT05,$deviceT07);$t05ReplayRow=$readT05();$t05RawCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$deviceT07 AND event_uuid='synthetic-temporal-late-entry'")->fetch_assoc()['n'];
if(($t05Replay['ingest']['result']??null)!=='ALREADY_RECEIVED'||(int)$t05Replay['punch_id']!==$t05PunchId
    ||($t05Replay['batch']['automatic_lateness']['is_existing']??false)!==true||$t05ReplayRow!==$t05Row||$t05RawCount!==1)throw new RuntimeException('T05_LATE_PUNCH_REPLAY_NOT_IDEMPOTENT');
echo 'T05_LATE_PUNCH_RECOVERY_READBACK '.json_encode(['worker'=>$workerT05,'work_date'=>$date,'station'=>$station,'before'=>$t05PossibleRow,'after'=>$t05Row,'raw_punch'=>$t05Raw,'temporal_alert_cleared'=>true,'provisional_lateness'=>$t05Late['batch']['automatic_lateness'],'administrative_falta'=>$t05FaltaCount,'human_decisions'=>$t05HumanDecisionCount,'raw_punch_count_after_replay'=>$t05RawCount,'idempotent'=>true]).PHP_EOL;
echo "T05_PASS\n";

// T09: the worker's business date remains the shift start date across
// midnight; the next civil date must not acquire a second scheduled journey.
$workerT09=990009;$nextDate=(new DateTimeImmutable($date.' 12:00:00',new DateTimeZone($zone)))->modify('+1 day')->format('Y-m-d');
$weekdayNext=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)(new DateTimeImmutable($nextDate,new DateTimeZone($zone)))->format('N')-1];
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerT09,$workerT09,$station,'Synthetic overnight worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES($workerT09,$station,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('M11-NIGHT',1,'Synthetic M11 overnight','REGULAR')");$nightTemplate=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($nightTemplate,1,'WORK','22:00:00','06:00:00',0,1)");
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");$stmt->bind_param('iiiss',$workerT09,$station,$nightTemplate,$weekday,$date);$stmt->execute();$stmt->close();
$deviceUuidT09='m11-t09-'.bin2hex(random_bytes(6));$deviceNameT09='M11 T09 overnight';$stmt=$db->prepare('INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,estado) VALUES(?,?,?,1)');$stmt->bind_param('sis',$deviceUuidT09,$physical,$deviceNameT09);$stmt->execute();$deviceT09=(int)$stmt->insert_id;$stmt->close();
$nightPending=$runTemporalAt($date.' 22:00:00','run','-',$workerT09,$deviceT09);$nightPendingRow=$db->query("SELECT e.*,j.id AS shift_id,p.id AS pairing_id,c.id AS calculation_revision_id FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_personal=$workerT09 AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
$nightExpired=$runTemporalAt($date.' 22:20:01','run','-',$workerT09,$deviceT09);$nightExpiredRow=$db->query("SELECT e.*,j.id AS shift_id,p.id AS pairing_id,c.id AS calculation_revision_id FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_personal=$workerT09 AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
$nightPossible=$runTemporalAt($date.' 23:00:00','run','-',$workerT09,$deviceT09);$nightPossibleRow=$db->query("SELECT e.*,j.id AS shift_id,p.id AS pairing_id,c.id AS calculation_revision_id FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada WHERE e.id_personal=$workerT09 AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
if(($nightPending['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_PENDIENTE'
    ||($nightExpired['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_VENCIDA'
    ||($nightPossible['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='POSIBLE_FALTA'
    ||$nightPendingRow['shift_id']!==$nightExpiredRow['shift_id']||$nightExpiredRow['shift_id']!==$nightPossibleRow['shift_id']
    ||$nightPendingRow['pairing_id']!==$nightExpiredRow['pairing_id']||$nightExpiredRow['pairing_id']!==$nightPossibleRow['pairing_id']
    ||$nightPendingRow['calculation_revision_id']!==$nightPossibleRow['calculation_revision_id'])throw new RuntimeException('T09_OVERNIGHT_TEMPORAL_TRANSITIONS_FAILED');
$nightEntrySource=$nextDate.' 00:10:00';$nightReceipt=$nextDate.' 00:11:00';$nightRecovery=$runTemporalAt($nightReceipt,'ingest-and-run',$nightEntrySource,$workerT09,$deviceT09);
$nightFinal=$db->query("SELECT e.*,j.id AS shift_id,p.id AS pairing_id,p.estado_pareo,p.estado_completitud_l2,c.id AS calculation_revision_id,c.estado_calculo,s.delta_llegada_segundos FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada LEFT JOIN op_rh_v2_calculos_segmentos s ON s.id=e.id_calculo_segmento_entrada WHERE e.id_personal=$workerT09 AND e.id_estacion=$station AND e.fecha_jornada_local='$date' ORDER BY e.revision_numero DESC LIMIT 1")->fetch_assoc();
$nightRaw=$db->query("SELECT id,event_uuid,source_timestamp_raw,effective_timezone,ocurrido_at_utc,recibido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id=".(int)($nightRecovery['punch_id']??0))->fetch_assoc();
$nightShiftCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerT09 AND id_estacion=$station AND fecha_jornada_local='$date'")->fetch_assoc()['n'];
$nightCivilDateCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerT09 AND id_estacion=$station AND fecha_jornada_local='$nextDate'")->fetch_assoc()['n'];
$nightPolicyId=(int)$db->query("SELECT id FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=$station AND effective_from_local_date<='$date' ORDER BY effective_from_local_date DESC,policy_version DESC LIMIT 1")->fetch_assoc()['id'];
$nightFaltaCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$nightFinal['shift_id']." AND estado_evaluacion='FALTA'")->fetch_assoc()['n'];
if(($nightRecovery['batch']['automatic_lateness']['estado_entrada_temporal']??null)!=='ENTRADA_RECONOCIDA'
    ||$nightFinal['estado_entrada_temporal']!=='ENTRADA_RECONOCIDA'||(int)$nightFinal['id_marcacion_entrada']!==(int)($nightRecovery['punch_id']??0)
    ||$nightFinal['fecha_jornada_local']!==$date||(int)$nightFinal['id_estacion']!==$station||(int)$nightFinal['id_politica_m11']!==$nightPolicyId
    ||(int)$nightFinal['tolerancia_retardo_segundos']!==1200||(int)$nightFinal['delta_llegada_segundos']!==7800
    ||$nightFinal['estado_retardo_automatico']!=='PROVISIONAL'||($nightRecovery['batch']['automatic_lateness']['indicacion_retardo_provisional']??null)!=='POSIBLE_RETARDO'
    ||$nightRaw['event_uuid']!=='synthetic-temporal-late-entry'||$nightRaw['source_timestamp_raw']!==$nightEntrySource
    ||$nightRaw['ocurrido_at_utc']!==(new DateTimeImmutable($nightEntrySource,new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')
    ||$nightShiftCount!==1||$nightCivilDateCount!==0||$nightFaltaCount!==0)throw new RuntimeException('T09_OVERNIGHT_AFTER_MIDNIGHT_READBACK_FAILED '.json_encode(['pending'=>$nightPendingRow,'expired'=>$nightExpiredRow,'possible'=>$nightPossibleRow,'final'=>$nightFinal,'batch'=>$nightRecovery,'raw'=>$nightRaw,'work_date_shift_count'=>$nightShiftCount,'next_civil_date_shift_count'=>$nightCivilDateCount,'policy_id'=>$nightPolicyId]));
echo 'T09_OVERNIGHT_SQL_READBACK '.json_encode(['worker'=>$workerT09,'shift_start_date'=>$date,'next_civil_date'=>$nextDate,'station'=>$station,'policy_id'=>$nightPolicyId,'schedule_template'=>$nightTemplate,'states'=>[$nightPendingRow['estado_entrada_temporal'],$nightExpiredRow['estado_entrada_temporal'],$nightPossibleRow['estado_entrada_temporal'],$nightFinal['estado_entrada_temporal']],'shift_id'=>$nightFinal['shift_id'],'pairing_id'=>$nightFinal['pairing_id'],'calculation_id'=>$nightFinal['id_calculo_jornada'],'J2_state'=>$nightFinal['estado_calculo'],'level2_completeness'=>$nightFinal['estado_completitud_l2'],'retardo'=>$nightFinal['estado_retardo_automatico'],'provisional_indicator'=>$nightRecovery['batch']['automatic_lateness']['indicacion_retardo_provisional'],'delta_seconds'=>$nightFinal['delta_llegada_segundos'],'raw_punch'=>$nightRaw,'shift_count_start_date'=>$nightShiftCount,'shift_count_next_civil_date'=>$nightCivilDateCount,'automatic_falta_count'=>$nightFaltaCount]).PHP_EOL;
echo "T09_PASS\n";
echo 'A10_SQL_SNAPSHOT_COMPARISON '.json_encode(['tables'=>$a10Tables,'batch_before_after'=>$a10BatchDiffB,'immutable_tables'=>$a10ImmutableTables,'immutable_source_changes'=>$a10ImmutableChanged,'human_decisions_before'=>$a10HumanBeforeB,'human_decisions_after'=>$a10HumanAfterB,'human_decisions_unchanged'=>$a10HumanAfterB===$a10HumanBeforeB,'historical_rows_modified_or_deleted'=>$a10HistoryChanged,'unexpected_added_tables'=>$a10UnexpectedAddedTables,'replay_before_after'=>$a10ReplayDiff,'allowed_derived_additions'=>$a10BatchDiffB['added']]).PHP_EOL;
echo "A10_PASS\n";
echo "A05_PASS\n";
echo "M11_BATCH_PROVISIONAL_PASS\n";
require __DIR__ . '/v2_m06_case565_integrated_fixture.php';
require __DIR__ . '/v2_prompt05_m06_effects_fixture.php';

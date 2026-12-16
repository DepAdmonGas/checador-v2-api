<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__.'/test_mariadb_isolation_guard.php';
TestMariaDbIsolationGuard::requireExplicitAuthorization();
$socket=getenv('JOURNEY_BATCH_TEST_SOCKET');
if(!is_string($socket)||!preg_match('~^/tmp/checador-batch-validation-[A-Za-z0-9]+/mysql\.sock$~D',$socket)||is_link($socket))throw new RuntimeException('ISOLATED_SOCKET_REQUIRED');
$root=realpath(dirname($socket));
if($root!==dirname($socket))throw new RuntimeException('ISOLATED_ROOT_REQUIRED');
$db=mysqli_init();$db->real_connect('localhost','root','','checador_batch_isolated_v1',0,$socket);
$identity=$db->query('SELECT DATABASE() db,@@datadir datadir,@@socket socket,@@port port')->fetch_assoc();
if($identity['db']!=='checador_batch_isolated_v1'||realpath($identity['datadir'])!==$root.'/data'||$identity['socket']!==$socket||(int)$identity['port']!==0||!str_contains(strtolower($db->host_info),'socket'))throw new RuntimeException('ISOLATION_VERIFICATION_FAILED');
TestMariaDbIsolationGuard::assertConnection($db,$socket);
$db->query("SET SESSION time_zone='+00:00'");date_default_timezone_set('UTC');
require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
require_once __DIR__.'/../scripts/journey_batch_runtime.php';
require_once __DIR__.'/../modelo/v2/shift/ScheduleResolutionService.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceCoverageFeatureGate.php';
require_once __DIR__.'/../modelo/v2/shift/ShiftAssignmentService.php';
require_once __DIR__.'/../modelo/v2/journey/JourneyExecutionCoordinator.php';
putenv('CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=0');

$passed=0;$failed=0;
function dayOffAssert(bool $condition,string $name,array $details=[]):void{global $passed,$failed;if($condition){echo "PASS $name\n";$passed++;return;}echo 'FAIL '.$name.' '.json_encode($details,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";$failed++;}
function dayOffRows(mysqli $db,string $sql,string $types='',array $params=[]):array{$stmt=$db->prepare($sql);if($types!=='')$stmt->bind_param($types,...$params);$stmt->execute();$result=$stmt->get_result();$rows=$result->fetch_all(MYSQLI_ASSOC);$stmt->close();return $rows;}
function dayOffExec(mysqli $db,string $sql,string $types='',array $params=[]):int{$stmt=$db->prepare($sql);if($types!=='')$stmt->bind_param($types,...$params);$stmt->execute();$id=(int)$db->insert_id;$stmt->close();return $id;}
function dayOffWeekday(string $date):string{return ['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)(new DateTimeImmutable($date,new DateTimeZone('UTC')))->format('N')-1];}
function dayOffSnapshot(mysqli $db):array{$tables=['op_rh_v2_jornadas_programadas','op_rh_v2_pareos_jornada','op_rh_v2_pareos_segmentos','op_rh_v2_pareos_marcaciones_asociadas','op_rh_v2_calculos_jornada','op_rh_v2_calculos_segmentos','op_rh_v2_level2_window_evaluations'];$out=[];foreach($tables as $table)$out[$table]=$db->query("SELECT * FROM `$table` ORDER BY id")->fetch_all(MYSQLI_ASSOC);return $out;}
function dayOffCreateStation(mysqli $db,int $numlista,string $name,bool $v11=true):array{
    dayOffExec($db,'INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(?,?,0)','is',[$numlista,$name]);$physical=(int)$db->insert_id;
    $locality=dayOffExec($db,'INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(?,?,\'\')','is',[$numlista,$name]);
    dayOffExec($db,'INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,\'2020-01-01\')','is',[$locality,'America/Mexico_City']);
    if($v11)dayOffExec($db,'INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES(?,1,\'2020-01-01\',\'America/Mexico_City\',5,1,1,\'TEST\',?,10,5,60)','is',[$locality,'api08-dayoff-'.$numlista]);
    return ['locality'=>$locality,'physical'=>$physical];
}
function dayOffWorker(mysqli $db,int $worker,int $station):void{
    dayOffExec($db,'INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(?,?,?,?,1)','iiss',[$worker,$worker+100000,$station,'Synthetic API08 worker '.$worker]);
    dayOffExec($db,'INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(?,?,\'2020-01-01 00:00:00\',\'2020-01-01 00:00:00\')','ii',[$worker,$station]);
}
function dayOffAssign(mysqli $db,int $worker,int $station,string $effective,?int $template=null,?string $until=null):int{
    return dayOffExec($db,'INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo) VALUES(?,?,?,\'HABITUAL\',?,?,?,1)','iiisss',[$worker,$station,$template,dayOffWeekday($effective),$effective,$until]);
}
function dayOffTemplate(mysqli $db,string $key,string $start='08:00:00',string $end='16:00:00',int $endOffset=0):int{
    $id=dayOffExec($db,'INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES(?,1,?,?)','sss',[$key,$key,$endOffset===1?'NOCTURNO':'REGULAR']);
    dayOffExec($db,'INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES(?,1,\'WORK\',?,?,0,?)','issi',[$id,$start,$end,$endOffset]);return $id;
}
function dayOffPunch(mysqli $db,int $worker,int $physical,string $localDate,string $time,string $uuid,bool $unknownTime=false):int{
    $local=new DateTimeImmutable($localDate.' '.$time,new DateTimeZone('America/Mexico_City'));
    $occurred=$unknownTime?null:$local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $source=$unknownTime?'UNRESOLVED_SOURCE_TIME':$local->format('Y-m-d H:i:s');
    return dayOffExec($db,'INSERT INTO op_rh_v2_marcaciones_crudas(event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,ocurrido_at_utc,recibido_at_utc,metodo_captura,processing_status) VALUES(?,990001,?,?,?,?,\'America/Mexico_City\',\'America/Mexico_City\',?,UTC_TIMESTAMP(),\'BIOMETRIC\',\'RECEIVED\')','sisiss',[$uuid,$physical,'worker-'.$worker,$worker,$source,$occurred]);
}
function dayOffMaterialize(mysqli $db,int $worker,int $station,string $date,string $type='DAY_OFF',?array $night=null):int{
    if($night===null)return dayOffExec($db,'INSERT INTO op_rh_v2_jornadas_programadas(id_personal,id_estacion,fecha_jornada_local,tipo_jornada,timezone_local) VALUES(?,?,?, ?,\'America/Mexico_City\')','iiss',[$worker,$station,$date,$type]);
    return dayOffExec($db,'INSERT INTO op_rh_v2_jornadas_programadas(id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc,timezone_local,payload_segmentos_json) VALUES(?,?,?,\'SCHEDULED\',?,?,\'America/Mexico_City\',?)','iissss',[$worker,$station,$date,$night['start_utc'],$night['end_utc'],json_encode([['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>$night['start_utc'],'scheduled_end_utc'=>$night['end_utc']]],JSON_THROW_ON_ERROR)]);
}
function dayOffHistory(mysqli $db,int $shift,int $worker,int $station,string $date,bool $withJ2=true):array{
    $pair=dayOffExec($db,'INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES(?,?,?,?,1,\'v1.1-test\',\'UNKNOWN\',\'UNMATCHED_NO_PUNCHES\',?)','iisss',[$shift,$worker,$station,$date,hash('sha256','j1-'.$shift)]);
    $calc=null;if($withJ2)$calc=dayOffExec($db,'INSERT INTO op_rh_v2_calculos_jornada(id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,revision_numero,estado_calculo,segundos_programados_totales,segundos_trabajados_totales,fingerprint_ejecucion) VALUES(?,?,?,?,?,1,\'DAY_OFF_RECORDED\',0,NULL,?)','iiisss',[$shift,$pair,$worker,$station,$date,hash('sha256','j2-'.$shift)]);
    return ['j1'=>$pair,'j2'=>$calc];
}
function dayOffCall(mysqli $db,int $worker,int $station,string $date,bool $execute=false):array{return journeyBatchProcessScope($db,['worker'=>$worker,'station'=>$station,'date'=>$date],$execute,null);}
function dayOffCycle(mysqli $db,array $config,int $station,string $from,bool $execute,?JourneyBatchCheckpoint $checkpoint):array{
    ob_start();$code=journeyBatchRunCycle($db,$config,[$station],$from,$execute,false,$checkpoint);$output=ob_get_clean();$json=json_decode($output,true,32,JSON_THROW_ON_ERROR);return ['code'=>$code,'json'=>$json];
}

$today=(new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
$yesterday=(new DateTimeImmutable($today,new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
$sameWeekdayPrior=(new DateTimeImmutable($today,new DateTimeZone('UTC')))->modify('-7 days')->format('Y-m-d');
$stationA=dayOffCreateStation($db,990801,'API08 V1.1 station',true);$stationB=dayOffCreateStation($db,990802,'API08 legacy station',false);
$workplace=(int)$stationA['locality'];$physical=(int)$stationA['physical'];$legacyWorkplace=(int)$stationB['locality'];
$domainBefore=dayOffSnapshot($db);

// DAY_OFF without punches: the complete batch dry-run is read-only; execute
// cycles are terminal SKIPPED results (exit 0), checkpointed, and write no domain rows.
$workerRest=990801;dayOffWorker($db,$workerRest,$workplace);$restAssignment=dayOffAssign($db,$workerRest,$workplace,$sameWeekdayPrior);
$preview=dayOffCall($db,$workerRest,$workplace,$today,false);
dayOffAssert(($preview['status']??null)==='SKIPPED'&&($preview['reason']??null)==='DAY_OFF_NO_WORK_PENDING'&&($preview['day_off']['timezone']??null)==='America/Mexico_City'&&substr((string)($preview['day_off']['from_utc_inclusive']??''),11)==='06:00:00'&&substr((string)($preview['day_off']['to_utc_exclusive']??''),11)==='06:00:00','DAY_OFF_NO_PUNCHES_HISTORICAL_LOCAL_BOUNDARIES',$preview);
$config=['service_id'=>'journey-local'];$snapshotBeforeCycle=dayOffSnapshot($db);$dry=dayOffCycle($db,$config,$workplace,$today,false,null);
dayOffAssert($dry['code']===0&&($dry['json']['results'][0]['status']??null)==='SKIPPED'&&($dry['json']['results'][0]['reason']??null)==='DAY_OFF_NO_WORK_PENDING'&&($dry['json']['local_checkpoint_saved']??true)===false&&dayOffSnapshot($db)===$snapshotBeforeCycle,'DAY_OFF_BATCH_DRY_RUN_READ_ONLY',$dry);
$checkpointKey=hash('sha256','api08-dayoff-'.$today.'-'.$workplace);$checkpointState=[];
for($cycle=1;$cycle<=2;$cycle++){$cp=new JourneyBatchCheckpoint($root,$checkpointKey);$run=dayOffCycle($db,$config,$workplace,$today,true,$cp);$cp2=new JourneyBatchCheckpoint($root,$checkpointKey);$checkpointState=$cp2->load();$cp2->close();$name=substr(JourneyExecutionCoordinator::lockName($workerRest,$workplace,$today),0,64);$lock=(int)dayOffRows($db,'SELECT IS_FREE_LOCK(?) free','s',[$name])[0]['free'];dayOffAssert($run['code']===0&&($run['json']['results'][0]['status']??null)==='SKIPPED'&&($run['json']['retry_next_cycle']??-1)===0&&($run['json']['local_checkpoint_saved']??false)===true&&($checkpointState['cycle']??0)===$cycle&&($checkpointState['blocked']??-1)===0&&$lock===1&&dayOffSnapshot($db)===$snapshotBeforeCycle,'DAY_OFF_EMPTY_BATCH_CYCLE_'.$cycle,['run'=>$run,'checkpoint'=>$checkpointState,'lock_free'=>$lock]);}

// A subsequent valid schedule assignment is re-resolved on a later read/cycle
// when no materialized immutable shift exists for that date.
$template=dayOffTemplate($db,'API08_RECONCILIATION');
dayOffExec($db,'UPDATE op_rh_v2_turnos_asignaciones SET valido_hasta=? WHERE id=?','si',[$today,$restAssignment]);
dayOffAssign($db,$workerRest,$workplace,$today,$template);
$reconciled=dayOffCall($db,$workerRest,$workplace,$today,false);
$reconciliationCycle=dayOffCycle($db,$config,$workplace,$today,false,null);
dayOffAssert(($reconciled['status']??null)==='READY'&&($reconciled['reason']??null)==='P1_MISSING'&&($reconciled['day_off']??null)===null&&$reconciliationCycle['code']===0&&($reconciliationCycle['json']['results'][0]['status']??null)==='READY'&&($reconciliationCycle['json']['local_checkpoint_saved']??true)===false,'LATER_SCHEDULE_CHANGE_RECONCILED',$reconciled+['batch'=>$reconciliationCycle]);

// DAY_OFF punch remains original raw evidence and requires human review; it is
// never materialized or interpreted by the scheduled J1/J2 writer.
$workerPunch=990802;dayOffWorker($db,$workerPunch,$workplace);dayOffAssign($db,$workerPunch,$workplace,$yesterday);
$latePunch=dayOffPunch($db,$workerPunch,$physical,$yesterday,'12:00:00','API08-LATE-'.bin2hex(random_bytes(8)));
$lateRead=dayOffRows($db,'SELECT ocurrido_at_utc,recibido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id=?','i',[$latePunch])[0];
dayOffAssert(strcmp($lateRead['recibido_at_utc'],$lateRead['ocurrido_at_utc'])>0,'LATE_PUNCH_RECEIVED_AFTER_OCCURRENCE',$lateRead);
$punchBefore=dayOffSnapshot($db);$punchResult=dayOffCall($db,$workerPunch,$workplace,$yesterday,false);$punchExecute=dayOffCall($db,$workerPunch,$workplace,$yesterday,true);
dayOffAssert(($punchResult['status']??null)==='BLOCKED'&&($punchResult['reason']??null)==='DAY_OFF_PUNCHES_PENDING_REVIEW'&&($punchResult['day_off']['pending_administrative_review']??false)===true&&$punchExecute===$punchResult&&dayOffSnapshot($db)===$punchBefore,'DAY_OFF_WITH_LATE_PUNCH_BLOCKED_NO_WRITES',['dry'=>$punchResult,'execute'=>$punchExecute]);
$unknownWorker=990803;dayOffWorker($db,$unknownWorker,$workplace);dayOffAssign($db,$unknownWorker,$workplace,$today);dayOffPunch($db,$unknownWorker,$physical,$today,'03:00:00','API08-UNKNOWN-'.bin2hex(random_bytes(8)),true);
$unknown=dayOffCall($db,$unknownWorker,$workplace,$today,false);dayOffAssert(($unknown['status']??null)==='BLOCKED'&&($unknown['reason']??null)==='DAY_OFF_PUNCH_TIME_UNRESOLVED'&&($unknown['day_off']['pending_administrative_review']??false)===true,'DAY_OFF_UNKNOWN_OCCURRENCE_TIME_FAILS_CLOSED',$unknown);

// A pre-existing materialization is immutable. An ordinary materialized DAY_OFF
// with no unfinished calculation is skipped; complete J1/J2 history is preserved;
// J1 without its corresponding J2 remains a real blocker.
$historyWorker=990804;dayOffWorker($db,$historyWorker,$workplace);dayOffAssign($db,$historyWorker,$workplace,$today);$historyShift=dayOffMaterialize($db,$historyWorker,$workplace,$today);$history=dayOffHistory($db,$historyShift,$historyWorker,$workplace,$today,true);
$historyBefore=dayOffSnapshot($db);$historyResult=dayOffCall($db,$historyWorker,$workplace,$today,true);
dayOffAssert(($historyResult['status']??null)==='UP_TO_DATE'&&($historyResult['reason']??null)==='DAY_OFF_HISTORICAL_RESULTS_PRESERVED'&&$history['j1']>0&&$history['j2']>0&&dayOffSnapshot($db)===$historyBefore,'DAY_OFF_HISTORICAL_J1_J2_PRESERVED',['result'=>$historyResult,'ids'=>$history]);
$materializedWorker=990805;dayOffWorker($db,$materializedWorker,$workplace);dayOffAssign($db,$materializedWorker,$workplace,$today);$materialized=dayOffMaterialize($db,$materializedWorker,$workplace,$today);$matBefore=dayOffSnapshot($db);$matResult=dayOffCall($db,$materializedWorker,$workplace,$today,true);
dayOffAssert(($matResult['status']??null)==='SKIPPED'&&($matResult['reason']??null)==='DAY_OFF_MATERIALIZATION_PRESERVED'&&dayOffSnapshot($db)===$matBefore,'DAY_OFF_MATERIALIZED_FACT_PRESERVED',['shift_id'=>$materialized,'result'=>$matResult]);
$incompleteWorker=990806;dayOffWorker($db,$incompleteWorker,$workplace);dayOffAssign($db,$incompleteWorker,$workplace,$today);$incompleteShift=dayOffMaterialize($db,$incompleteWorker,$workplace,$today);$incompletePair=dayOffHistory($db,$incompleteShift,$incompleteWorker,$workplace,$today,false);$incompleteBefore=dayOffSnapshot($db);$incomplete=dayOffCall($db,$incompleteWorker,$workplace,$today,true);
dayOffAssert(($incomplete['status']??null)==='BLOCKED'&&($incomplete['reason']??null)==='DAY_OFF_HISTORICAL_J2_MISSING'&&$incompletePair['j1']>0&&dayOffSnapshot($db)===$incompleteBefore,'DAY_OFF_J1_WITHOUT_J2_REMAINS_BLOCKED',['result'=>$incomplete,'pair'=>$incompletePair]);

// Explicit V1.0 policy keeps the same non-writing day-off disposition.
$legacyWorker=990807;dayOffWorker($db,$legacyWorker,$legacyWorkplace);dayOffAssign($db,$legacyWorker,$legacyWorkplace,$today);
$legacy=dayOffCall($db,$legacyWorker,$legacyWorkplace,$today,false);dayOffAssert(($legacy['status']??null)==='SKIPPED'&&($legacy['reason']??null)==='DAY_OFF_NO_WORK_PENDING'&&dayOffSnapshot($db)===$incompleteBefore,'HISTORICAL_V1_0_DAY_OFF_NO_RETROACTIVE_WRITES',$legacy);
$legacyScheduledWorker=990812;dayOffWorker($db,$legacyScheduledWorker,$legacyWorkplace);$legacyTemplate=dayOffTemplate($db,'API08_V10_REGULAR');dayOffAssign($db,$legacyScheduledWorker,$legacyWorkplace,$today,$legacyTemplate);$legacyScheduled=dayOffCall($db,$legacyScheduledWorker,$legacyWorkplace,$today,false);
dayOffAssert(($legacyScheduled['status']??null)==='BLOCKED'&&($legacyScheduled['reason']??null)==='SHIFT_NOT_MATERIALIZED'&&in_array('LEGACY_INPUT_CHANGES_NOT_VERIFIED',$legacyScheduled['blockers']??[],true)&&dayOffSnapshot($db)===$incompleteBefore,'HISTORICAL_V1_0_SCHEDULED_BLOCKER_UNCHANGED',$legacyScheduled);

// Regular scheduled and UNSCHEDULED controls; neither new no-op classification
// nor DAY_OFF evidence handling may weaken the existing eligibility preflight.
$scheduledWorker=990808;dayOffWorker($db,$scheduledWorker,$workplace);$normalTemplate=dayOffTemplate($db,'API08_REGULAR');dayOffAssign($db,$scheduledWorker,$workplace,$today,$normalTemplate);$scheduled=dayOffCall($db,$scheduledWorker,$workplace,$today,false);
dayOffAssert(($scheduled['status']??null)==='READY'&&($scheduled['reason']??null)==='P1_MISSING'&&($scheduled['day_off']??null)===null,'SCHEDULED_CANDIDATE_STILL_READY',$scheduled);
$unscheduledWorker=990809;dayOffWorker($db,$unscheduledWorker,$workplace);$unscheduled=dayOffCall($db,$unscheduledWorker,$workplace,$today,false);
dayOffAssert(($unscheduled['status']??null)==='BLOCKED'&&($unscheduled['reason']??null)==='J1_V11_NON_SCHEDULED_NOT_VERIFIED','UNSCHEDULED_BLOCKER_PRESERVED',$unscheduled);

// Night-shift attribution: the 02:30 local punch on DAY_OFF is already an EXIT
// of the previous scheduled overnight shift and must not become a new day-off claim.
$nightWorker=990810;dayOffWorker($db,$nightWorker,$workplace);$nightTemplate=dayOffTemplate($db,'API08_NIGHT','22:00:00','06:00:00',1);dayOffAssign($db,$nightWorker,$workplace,$yesterday,$nightTemplate);dayOffAssign($db,$nightWorker,$workplace,$today,null);
$nightLocalStart=new DateTimeImmutable($yesterday.' 22:00:00',new DateTimeZone('America/Mexico_City'));$nightLocalEnd=new DateTimeImmutable($today.' 06:00:00',new DateTimeZone('America/Mexico_City'));
$nightResolution=(new ScheduleResolutionService($db))->resolveSchedule($nightWorker,$workplace,$yesterday);$nightPunch=dayOffPunch($db,$nightWorker,$physical,$today,'02:30:00','API08-NIGHT-'.bin2hex(random_bytes(8)));
$nightShift=dayOffMaterialize($db,$nightWorker,$workplace,$yesterday,'SCHEDULED',['start_utc'=>$nightLocalStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'end_utc'=>$nightLocalEnd->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
$nightPair=dayOffExec($db,'INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES(?,?,?,?,1,\'v1.1-test\',\'UNKNOWN\',\'PARTIAL_MISSING_IN\',?)','iisss',[$nightShift,$nightWorker,$workplace,$yesterday,hash('sha256','night-'.$nightShift)]);
$nightSegment=dayOffExec($db,'INSERT INTO op_rh_v2_pareos_segmentos(id_pareo_jornada,ordinal_segmento,id_marcacion_salida,estado_segmento) VALUES(?,1,?,\'PARTIAL_MISSING_IN\')','ii',[$nightPair,$nightPunch]);
dayOffExec($db,'INSERT INTO op_rh_v2_pareos_marcaciones_asociadas(id_pareo_jornada,id_pareo_segmento,id_marcacion_cruda,rol_marcacion) VALUES(?,?,?,\'EXIT\')','iii',[$nightPair,$nightSegment,$nightPunch]);
$nightDayOff=dayOffCall($db,$nightWorker,$workplace,$today,false);
dayOffAssert(($nightResolution['estado_jornada']??null)==='SCHEDULED'&&$nightResolution['horario_utc']['start_utc']===$nightLocalStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')&&$nightResolution['horario_utc']['end_utc']===$nightLocalEnd->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')&&($nightDayOff['status']??null)==='SKIPPED'&&($nightDayOff['reason']??null)==='DAY_OFF_PUNCHES_ALREADY_ASSOCIATED'&&($nightDayOff['day_off']['already_associated_to_scheduled_shift_count']??0)===1,'OVERNIGHT_EXIT_REMAINS_WITH_PREVIOUS_SCHEDULED_JOURNEY',['resolution'=>$nightResolution,'day_off'=>$nightDayOff]);

// The deployed-cycle result code is explicit: an empty rest-day scan succeeds;
// a legitimate unreviewed punch blocks execution with exit 2, not RETRY_NEXT_CYCLE.
$punchStation=dayOffCreateStation($db,990803,'API08 punch-block station',true);$punchWorkplace=(int)$punchStation['locality'];$punchPhysical=(int)$punchStation['physical'];$batchPunchWorker=990811;dayOffWorker($db,$batchPunchWorker,$punchWorkplace);dayOffAssign($db,$batchPunchWorker,$punchWorkplace,$today);dayOffPunch($db,$batchPunchWorker,$punchPhysical,$today,'01:00:00','API08-BLOCK-'.bin2hex(random_bytes(8)));
$punchCheckpointKey=hash('sha256','api08-blocked-dayoff-'.$today.'-'.$punchWorkplace);$punchCheckpoint=new JourneyBatchCheckpoint($root,$punchCheckpointKey);$punchCycle=dayOffCycle($db,$config,$punchWorkplace,$today,true,$punchCheckpoint);$blockedCheckpoint=new JourneyBatchCheckpoint($root,$punchCheckpointKey);$blockedState=$blockedCheckpoint->load();$blockedCheckpoint->close();$punchLock=substr(JourneyExecutionCoordinator::lockName($batchPunchWorker,$punchWorkplace,$today),0,64);$punchLockFree=(int)dayOffRows($db,'SELECT IS_FREE_LOCK(?) free','s',[$punchLock])[0]['free'];
dayOffAssert($punchCycle['code']===2&&($punchCycle['json']['results'][0]['status']??null)==='BLOCKED'&&($punchCycle['json']['results'][0]['reason']??null)==='DAY_OFF_PUNCHES_PENDING_REVIEW'&&($punchCycle['json']['retry_next_cycle']??-1)===0&&($blockedState['blocked']??0)===1&&$punchLockFree===1,'UNREVIEWED_DAY_OFF_PUNCH_IS_BLOCKED_NOT_RETRIED',['cycle'=>$punchCycle,'checkpoint'=>$blockedState,'worker_lock_free'=>$punchLockFree]);

// Direction's authenticated controller adds the exception actor/reason only
// after its ACL check. Exercise the service's same-transaction audit contract
// here with a synthetic Direction actor and an injected append-only audit error.
$exceptionActor=991301;$exceptionReason='Synthetic Direction rest-day schedule review';
$exceptionWorker=990813;dayOffWorker($db,$exceptionWorker,$workplace);$exceptionAssignment=dayOffAssign($db,$exceptionWorker,$workplace,$yesterday);
$assignmentService=new ShiftAssignmentService($db);
$exceptionResult=$assignmentService->closeAssignment($exceptionAssignment,$today,['valido_desde'=>$yesterday,'valido_hasta'=>null],$exceptionActor,$exceptionReason,true);
$exceptionRow=dayOffRows($db,'SELECT es_activo,valido_hasta,actualizado_por_usuario_id,motivo FROM op_rh_v2_turnos_asignaciones WHERE id=?','i',[$exceptionAssignment])[0];
$exceptionAudit=dayOffRows($db,"SELECT id,id_usuario_actor,detalle_json FROM op_rh_v2_turnos_audit_log WHERE entity_type='ASSIGNMENT' AND entity_id=? AND operacion='CLOSE' ORDER BY id DESC LIMIT 1",'i',[$exceptionAssignment])[0]??null;
$exceptionDetail=$exceptionAudit?json_decode((string)$exceptionAudit['detalle_json'],true):null;
dayOffAssert($exceptionResult['idempotent']===false&&(int)$exceptionRow['es_activo']===0&&$exceptionRow['valido_hasta']===$today&&(int)$exceptionRow['actualizado_por_usuario_id']===$exceptionActor&&$exceptionRow['motivo']===$exceptionReason&&$exceptionAudit!==null&&(int)$exceptionAudit['id_usuario_actor']===$exceptionActor&&($exceptionDetail['administrative_exception']??null)==='RETROSPECTIVE_SCHEDULE_CLOSE'&&($exceptionDetail['administrative_exception_reason']??null)===$exceptionReason&&($exceptionDetail['expected_version']??null)===['valido_desde'=>$yesterday,'valido_hasta'=>null],'DIRECTION_EXCEPTION_CLOSE_AUDITED',['result'=>$exceptionResult,'row'=>$exceptionRow,'audit'=>$exceptionAudit,'detail'=>$exceptionDetail]);
$auditsBeforeReplay=(int)dayOffRows($db,"SELECT COUNT(*) n FROM op_rh_v2_turnos_audit_log WHERE entity_type='ASSIGNMENT' AND entity_id=? AND operacion='CLOSE'",'i',[$exceptionAssignment])[0]['n'];
$exceptionReplay=$assignmentService->closeAssignment($exceptionAssignment,$today,['valido_desde'=>$yesterday,'valido_hasta'=>null],$exceptionActor,$exceptionReason,true);
$auditsAfterReplay=(int)dayOffRows($db,"SELECT COUNT(*) n FROM op_rh_v2_turnos_audit_log WHERE entity_type='ASSIGNMENT' AND entity_id=? AND operacion='CLOSE'",'i',[$exceptionAssignment])[0]['n'];
dayOffAssert($exceptionReplay['idempotent']===true&&$auditsAfterReplay===$auditsBeforeReplay,'DIRECTION_EXCEPTION_REPLAY_NO_DUPLICATE_AUDIT',['replay'=>$exceptionReplay,'audit_count'=>$auditsAfterReplay]);
$rollbackWorker=990814;dayOffWorker($db,$rollbackWorker,$workplace);$rollbackAssignment=dayOffAssign($db,$rollbackWorker,$workplace,$yesterday);
$db->query("CREATE TRIGGER api08_test_fail_assignment_audit BEFORE INSERT ON op_rh_v2_turnos_audit_log FOR EACH ROW BEGIN IF NEW.entity_type='ASSIGNMENT' AND NEW.entity_id=$rollbackAssignment AND NEW.operacion='CLOSE' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='TEST_INJECTED_AUDIT_FAILURE'; END IF; END");
$auditFailed=false;try{$assignmentService->closeAssignment($rollbackAssignment,$today,['valido_desde'=>$yesterday,'valido_hasta'=>null],$exceptionActor,$exceptionReason,true);}catch(Throwable){$auditFailed=true;}
$db->query('DROP TRIGGER api08_test_fail_assignment_audit');
$rollbackRow=dayOffRows($db,'SELECT es_activo,valido_hasta FROM op_rh_v2_turnos_asignaciones WHERE id=?','i',[$rollbackAssignment])[0];
$rollbackAudits=(int)dayOffRows($db,"SELECT COUNT(*) n FROM op_rh_v2_turnos_audit_log WHERE entity_type='ASSIGNMENT' AND entity_id=? AND operacion='CLOSE'",'i',[$rollbackAssignment])[0]['n'];
dayOffAssert($auditFailed&&(int)$rollbackRow['es_activo']===1&&$rollbackRow['valido_hasta']===null&&$rollbackAudits===0,'DIRECTION_EXCEPTION_AUDIT_FAILURE_ROLLS_BACK_ASSIGNMENT',['assignment'=>$rollbackRow,'audit_count'=>$rollbackAudits]);

require __DIR__."/v2_journey_late_competition_fixture.php";

$utcStart=(new DateTimeImmutable($today.' 00:00:00',new DateTimeZone('America/Mexico_City')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$utcEnd=(new DateTimeImmutable($today.' 00:00:00',new DateTimeZone('America/Mexico_City')))->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$readback=['today_local'=>$today,'day_off_utc_window'=>[$utcStart,$utcEnd],'no_work_checkpoint'=>$checkpointState,'blocked_checkpoint'=>$blockedState,'row_counts'=>$db->query('SELECT (SELECT COUNT(*) FROM op_rh_v2_jornadas_programadas) shifts,(SELECT COUNT(*) FROM op_rh_v2_pareos_jornada) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada) j2,(SELECT COUNT(*) FROM op_rh_v2_level2_window_evaluations) level2')->fetch_assoc()];
echo 'READBACK '.json_encode($readback,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
echo "RESULT: $passed PASS / $failed FAIL\n";
$db->close();
exit($failed===0?0:1);

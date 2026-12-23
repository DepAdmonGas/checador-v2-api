<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket=TestMariaDbIsolationGuard::requireExplicitAuthorization();
$root=realpath(dirname($socket));
if($root!==dirname($socket))throw new RuntimeException('ISOLATED_ROOT_REQUIRED');
$db=new mysqli('localhost','root','','checador_batch_isolated_v1',0,$socket);
TestMariaDbIsolationGuard::assertConnection($db,$socket);
$db->query("SET SESSION time_zone='+00:00'");
require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
require_once __DIR__.'/../scripts/journey_batch_runtime.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceTimezoneAuthorityService.php';
require_once __DIR__.'/../modelo/v2/shift/ScheduleResolutionService.php';
require_once __DIR__.'/../modelo/v2/shift/WorkplaceCoverageFeatureGate.php';

$checkpointDir=$root.'/future-window-checkpoint';
if(!is_dir($checkpointDir)&&!mkdir($checkpointDir,0700))throw new RuntimeException('FUTURE_CHECKPOINT_DIR_FAILED');
$checkpointKey=hash('sha256','synthetic-final-api-05-future-window');
$utcNumlista=991701;$mexicoNumlista=991702;
$futureUtcWorker=995701;$validUtcWorker=995702;$futureMexicoWorker=995703;
if(($argv[1]??'')==='--cycle') {
    $date=(string)(getenv('FUTURE_WINDOW_TEST_DATE')?:'');
    $row=$db->query("SELECT id,numlista FROM op_rh_localidades WHERE numlista IN ($utcNumlista,$mexicoNumlista) ORDER BY numlista")->fetch_all(MYSQLI_ASSOC);
    if(count($row)!==2||!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$date))throw new RuntimeException('FUTURE_WINDOW_SCOPE_UNAVAILABLE');
    $stations=array_map(static fn($r)=>(int)$r['id'],$row);
    $checkpoint=new JourneyBatchCheckpoint($checkpointDir,$checkpointKey);
    $exit=journeyBatchRunCycle($db,['service_id'=>'synthetic-final-api-05'],$stations,$date,true,false,$checkpoint);
    exit($exit);
}
$workDate=(new DateTimeImmutable('tomorrow 18:00:00',new DateTimeZone('UTC')))->format('Y-m-d');
$base=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$workDate.' 18:00:00',new DateTimeZone('UTC'));
if(!$base)throw new RuntimeException('FUTURE_BASE_TIME_INVALID');
$futureUtcStart=$base->modify('+5 hours 30 minutes');
$futureMexicoStart=$base->modify('+4 hours 30 minutes');
$openEpoch=max($futureUtcStart->modify('-4 hours')->getTimestamp(),$futureMexicoStart->modify('-4 hours')->getTimestamp())+1;
$clockLib=(string)(getenv('CHECADOR_TEST_CLOCK_LIB')?:'');
if(!is_file($clockLib))throw new RuntimeException('CONTROLLED_CLOCK_FIXTURE_UNAVAILABLE');

$insertLocality=static function(int $numlista,string $timezone,string $key)use($db,$workDate):int{
    $q=$db->prepare('INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(?,?,0)');$name='Synthetic '.$key;$q->bind_param('is',$numlista,$name);$q->execute();$q->close();
    $q=$db->prepare('INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(?,?,\'\')');$q->bind_param('is',$numlista,$name);$q->execute();$workplace=(int)$q->insert_id;$q->close();
    $q=$db->prepare('INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,?)');$from='2026-01-01';$q->bind_param('iss',$workplace,$timezone,$from);$q->execute();$q->close();
    $q=$db->prepare('INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES(?,1,?,?,20,NULL,5,1,\'TEST\',?,0,5,60)');$idem='final-api-05-'.$key;$q->bind_param('isss',$workplace,$workDate,$timezone,$idem);$q->execute();$q->close();
    return $workplace;
};
$utcWorkplace=$insertLocality($utcNumlista,'UTC','utc');
$mexicoWorkplace=$insertLocality($mexicoNumlista,'America/Mexico_City','mexico');
$insertWorker=static function(int $worker,int $workplace)use($db,$workDate):void{
    $name='Synthetic worker '.$worker;$q=$db->prepare('INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(?,?,?, ?,1)');$noColaborador=$worker;$q->bind_param('iiis',$worker,$noColaborador,$workplace,$name);$q->execute();$q->close();
    $at='2026-01-01 00:00:00';$q=$db->prepare('INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(?,?,?,?)');$q->bind_param('iiss',$worker,$workplace,$at,$at);$q->execute();$q->close();
};
$weekday=['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)$base->format('N')-1];
$insertTemplate=static function(string $key,string $start,string $end,int $offset)use($db):int{
    $q=$db->prepare('INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES(?,1,?,?)');$name='Synthetic '.$key;$type=$offset===1?'NOCTURNO':'REGULAR';$q->bind_param('sss',$key,$name,$type);$q->execute();$id=(int)$q->insert_id;$q->close();
    $q=$db->prepare('INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES(?,1,\'WORK\',?,?,0,?)');$q->bind_param('issi',$id,$start,$end,$offset);$q->execute();$q->close();return $id;
};
$insertAssignment=static function(int $worker,int $workplace,int $template)use($db,$weekday,$workDate):void{
    $q=$db->prepare('INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,\'HABITUAL\',?,?,1)');$q->bind_param('iiiss',$worker,$workplace,$template,$weekday,$workDate);$q->execute();$q->close();
};

// The future UTC shift is intentionally nocturnal across civil UTC date; the
// second future shift uses America/Mexico_City and opens at a different hour.
$futureUtcTemplate=$insertTemplate('FINAL_API_05_UTC_NIGHT','23:30:00','00:30:00',1);
$futureMexicoLocalStart=$futureMexicoStart->setTimezone(new DateTimeZone('America/Mexico_City'))->format('H:i:s');
$futureMexicoLocalEnd=$futureMexicoStart->modify('+1 hour')->setTimezone(new DateTimeZone('America/Mexico_City'))->format('H:i:s');
$futureMexicoTemplate=$insertTemplate('FINAL_API_05_MEXICO_FUTURE',$futureMexicoLocalStart,$futureMexicoLocalEnd,0);
$insertWorker($futureUtcWorker,$utcWorkplace);$insertWorker($futureMexicoWorker,$mexicoWorkplace);
$insertAssignment($futureUtcWorker,$utcWorkplace,$futureUtcTemplate);$insertAssignment($futureMexicoWorker,$mexicoWorkplace,$futureMexicoTemplate);

$runAt=static function(int $epoch)use($clockLib,$socket,$root):array{
    $environment=getenv();$environment['LD_PRELOAD']=$clockLib;$environment['CHECADOR_TEST_CLOCK_EPOCH']=(string)$epoch;
    $environment['FUTURE_WINDOW_TEST_DATE']=$GLOBALS['workDate'];
    $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
    $process=proc_open([PHP_BINARY,'-d','mysqli.default_socket='.$socket,__FILE__,'--cycle'],$descriptors,$pipes,$root,$environment);
    if(!is_resource($process))throw new RuntimeException('FUTURE_WINDOW_CHILD_START_FAILED');
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);fclose($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($process);
    $decoded=json_decode(trim($stdout),true);
    if($exit!==0||!is_array($decoded))throw new RuntimeException('FUTURE_WINDOW_CHILD_FAILED '.json_encode(['exit'=>$exit,'stderr'=>$stderr,'stdout'=>$stdout]));
    return $decoded;
};
$statusFor=static function(array $batch,int $worker):?string{
    foreach($batch['results']??[] as $result)if((int)($result['scope']['worker']??0)===$worker)return $result['status']??null;
    return null;
};
$checkpointState=static function()use($checkpointDir,$checkpointKey):array{
    $checkpoint=new JourneyBatchCheckpoint($checkpointDir,$checkpointKey);$state=$checkpoint->load();$checkpoint->close();
    if(!is_array($state))throw new RuntimeException('FUTURE_WINDOW_CHECKPOINT_MISSING');return $state;
};
$counts=static function()use($db,$futureUtcWorker,$validUtcWorker,$futureMexicoWorker):array{
    $workers=implode(',',[$futureUtcWorker,$validUtcWorker,$futureMexicoWorker]);
    return $db->query("SELECT (SELECT COUNT(*) FROM op_rh_v2_jornadas_programadas WHERE id_personal IN ($workers)) shifts,(SELECT COUNT(*) FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_jornadas_programadas s ON s.id=p.id_jornada_programada WHERE s.id_personal IN ($workers)) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada c JOIN op_rh_v2_jornadas_programadas s ON s.id=c.id_jornada_programada WHERE s.id_personal IN ($workers)) j2")->fetch_assoc();
};

$first=$runAt($base->getTimestamp());
$state1=$checkpointState();$counts1=$counts();
if($statusFor($first,$futureUtcWorker)!=='WAITING_WINDOW'||$statusFor($first,$futureMexicoWorker)!=='WAITING_WINDOW'
    ||($first['waiting_for_window_in_cycle']??null)!==2||($first['retry_next_cycle']??null)!==0
    ||($first['blocked_in_cycle']??null)!==0||($first['local_checkpoint_saved']??false)!==true
    ||($state1['waiting']??null)!==2||!array_key_exists('cursor',$state1)||$state1['cursor']!==null
    ||array_values($counts1)!==['0','0','0'])throw new RuntimeException('FUTURE_ONLY_BATCH_FAILED '.json_encode(['batch'=>$first,'checkpoint'=>$state1,'counts'=>$counts1]));
echo 'FUTURE_ONLY_WAIT_PASS '.json_encode(['waiting'=>2,'exit'=>0,'checkpoint_saved'=>true,'writes'=>$counts1]).PHP_EOL;

// Add one already-open schedule and rescan the same checkpoint scope: future
// candidates wait while valid work executes in the same batch page.
$insertWorker($validUtcWorker,$utcWorkplace);
$validTemplate=$insertTemplate('FINAL_API_05_UTC_VALID','15:00:00','16:00:00',0);
$insertAssignment($validUtcWorker,$utcWorkplace,$validTemplate);
$mixed=$runAt($base->getTimestamp());$state2=$checkpointState();$counts2=$counts();
if($statusFor($mixed,$futureUtcWorker)!=='WAITING_WINDOW'||$statusFor($mixed,$futureMexicoWorker)!=='WAITING_WINDOW'
    ||$statusFor($mixed,$validUtcWorker)!=='EXECUTED'||($mixed['waiting_for_window_in_cycle']??null)!==2
    ||($mixed['retry_next_cycle']??null)!==0||($state2['cycle']??null)!==2||($state2['waiting']??null)!==2
    ||array_values($counts2)!==['1','1','1'])throw new RuntimeException('FUTURE_AND_VALID_BATCH_FAILED '.json_encode(['batch'=>$mixed,'checkpoint'=>$state2,'counts'=>$counts2]));
echo 'FUTURE_PLUS_VALID_PASS '.json_encode(['waiting'=>2,'valid_status'=>$statusFor($mixed,$validUtcWorker),'checkpoint_cycle'=>$state2['cycle'],'counts'=>$counts2]).PHP_EOL;

$opened=$runAt($openEpoch);$state3=$checkpointState();$counts3=$counts();
if($statusFor($opened,$futureUtcWorker)!=='EXECUTED'||$statusFor($opened,$futureMexicoWorker)!=='EXECUTED'
    ||($opened['waiting_for_window_in_cycle']??null)!==0||($opened['retry_next_cycle']??null)!==0
    ||($opened['complete']??false)!==true||($state3['cycle']??null)!==3||array_values($counts3)!==['3','3','3']) {
    throw new RuntimeException('WINDOW_OPEN_EXECUTION_FAILED '.json_encode(['batch'=>$opened,'checkpoint'=>$state3,'counts'=>$counts3]));
}
$night=$db->query("SELECT timezone_local,fecha_jornada_local,scheduled_start_utc,scheduled_end_utc FROM op_rh_v2_jornadas_programadas WHERE id_personal=$futureUtcWorker LIMIT 1")->fetch_assoc();
$mx=$db->query("SELECT timezone_local,fecha_jornada_local,scheduled_start_utc,scheduled_end_utc FROM op_rh_v2_jornadas_programadas WHERE id_personal=$futureMexicoWorker LIMIT 1")->fetch_assoc();
if(($night['timezone_local']??null)!=='UTC'||($night['fecha_jornada_local']??null)!==$workDate
    ||substr((string)($night['scheduled_end_utc']??''),0,10)!==(new DateTimeImmutable($workDate.' 00:00:00',new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d')
    ||($mx['timezone_local']??null)!=='America/Mexico_City'||($mx['fecha_jornada_local']??null)!==$workDate) {
    throw new RuntimeException('WINDOW_TIMEZONE_OR_OVERNIGHT_CONTEXT_FAILED '.json_encode(['utc'=>$night,'mexico'=>$mx]));
}
echo 'WINDOW_OPEN_AND_OVERNIGHT_PASS '.json_encode(['checkpoint_cycle'=>$state3['cycle'],'utc_night'=>$night,'mexico'=>$mx,'counts'=>$counts3]).PHP_EOL;

$replay=$runAt($openEpoch);$state4=$checkpointState();$counts4=$counts();
if(($replay['retry_next_cycle']??null)!==0||($replay['waiting_for_window_in_cycle']??null)!==0
    ||($state4['cycle']??null)!==4||array_values($counts4)!==array_values($counts3)) {
    throw new RuntimeException('WINDOW_REPLAY_NOT_IDEMPOTENT '.json_encode(['batch'=>$replay,'checkpoint'=>$state4,'counts'=>$counts4]));
}
echo 'WINDOW_REPLAY_IDEMPOTENT_PASS '.json_encode(['checkpoint_cycle'=>$state4['cycle'],'counts'=>$counts4]).PHP_EOL;

<?php
declare(strict_types=1);
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
require_once __DIR__.'/../modelo/v2/PunchEventIntegrityService.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$socket=getenv('T09_TEST_SOCKET');$url=getenv('T09_TEST_URL');
if(!is_string($socket)||!preg_match('~^/tmp/checador-sequence-[A-Za-z0-9]+/mysql\.sock$~D',$socket)||is_link($socket)||$url!=='http://127.0.0.1:18091/api/v2/punch-events')throw new RuntimeException('ISOLATION_GUARD');
$root=realpath(dirname($socket));$db=new mysqli('localhost','root','','checador_t09_isolated',0,$socket);$id=$db->query('SELECT DATABASE() d,@@datadir p,@@socket s,@@port n')->fetch_assoc();
if($id['d']!=='checador_t09_isolated'||realpath($id['p'])!==$root.'/data'||$id['s']!==$socket||(int)$id['n']!==0)throw new RuntimeException('ISOLATION_GUARD');
if((int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_dispositivos')->fetch_assoc()['n']!==0)throw new RuntimeException('EMPTY_BASELINE_REQUIRED');
$uuid='T09_SYNTH_DEVICE';$key='T09_SYNTH_KEY';$secret=bin2hex(random_bytes(24));$now=gmdate('Y-m-d H:i:s');
$db->query("INSERT INTO tb_estaciones(id,numlista,estatus) VALUES(501,501,0)");$db->query("INSERT INTO op_rh_localidades(id,numlista,localidad,recuperacion_vapores) VALUES(701,501,'Synthetic',0)");$db->query("INSERT INTO op_rh_personal(id,no_colaborador,nombre_completo,id_estacion) VALUES(9001,999,'Synthetic',701)");
$q=$db->prepare("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES(?,501,'Synthetic','UTC',1)");$q->bind_param('s',$uuid);$q->execute();$device=(int)$q->insert_id;$hash=password_hash($secret,PASSWORD_BCRYPT);
$q=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");$q->bind_param('isss',$device,$key,$hash,$now);$q->execute();
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($device,'synthetic-worker-1',9001,'2020-01-01',NULL,1)");
$l2=new Level2ServerService();$gen='synthetic-generation-1';if(empty($l2->registrarGeneracion($db,$device,$uuid,$gen)['success'])||empty($l2->registrarAsignacionEstacion($db,$device,501,'2020-01-01 00:00:00')['success']))throw new RuntimeException('DEVICE_FIXTURE_FAILED');
$original=[];foreach([1,3,2] as $seq){
 $event='T09-EVENT-'.$seq;$body=['event_uuid'=>$event,'external_worker_reference'=>'synthetic-worker-1','source_timestamp'=>gmdate('Y-m-d\TH:i:s\Z',time()-60+$seq),'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC','device_generation'=>$gen,'device_sequence'=>$seq,'metadata'=>['fixture'=>'synthetic']];
 $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Device-Id: $uuid\r\nX-Credential-Key: $key\r\nAuthorization: Bearer $secret\r\n",'content'=>json_encode($body),'ignore_errors'=>true,'timeout'=>10]]);$out=file_get_contents($url,false,$ctx);$headers=$http_response_header??[];$status=0;foreach($headers as $h)if(preg_match('~^HTTP/\\S+ (\\d+)~',$h,$m))$status=(int)$m[1];$res=json_decode((string)$out,true);if($status!==201||($res['status']??'')!=='ACCEPTED')throw new RuntimeException('HTTP_INGESTION_FAILED seq='.$seq.' http='.$status.' body='.json_encode($res));
 $wm=$l2->calcularAcceptedThrough($db,$device,$gen);$expected=$seq===2?3:1;if($wm!==$expected)throw new RuntimeException('WATERMARK_MISMATCH');
 $rows=$db->query("SELECT event_uuid,integrity_version,integrity_key_id,integrity_seal,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,validation_flags,metadata_json FROM op_rh_v2_marcaciones_crudas ORDER BY id")->fetch_all(MYSQLI_ASSOC);foreach($original as $i=>$old)if($rows[$i]!==$old)throw new RuntimeException('HISTORICAL_ROW_CHANGED');$original=$rows;
 foreach($rows as $row)if(PunchEventIntegrityService::verify($row,['test-key-v1'=>'synthetic-local-hmac-secret-for-integration-only'])!==PunchEventIntegrityService::RESULT_VALID)throw new RuntimeException('INTEGRITY_INVALID');
 echo 'HTTP_SEQUENCE '.json_encode(['sequence'=>$seq,'http'=>$status,'accepted_through'=>$wm,'raw_count'=>count($rows)]).PHP_EOL;
 if($seq===3&&getenv('T09_PAUSE_AFTER_GAP')==='1'){echo "GAP_READY: press Enter to deliver sequence 2\n";if(fgets(STDIN)===false)throw new RuntimeException('GAP_RESUME_CANCELLED');}
}
$meta=$db->query("SELECT m.device_generation,m.device_sequence,r.event_uuid,r.ocurrido_at_utc,r.recibido_at_utc FROM op_rh_v2_marcaciones_nivel2_metadata m JOIN op_rh_v2_marcaciones_crudas r ON r.id=m.id_raw_punch WHERE m.id_dispositivo=$device ORDER BY m.device_sequence")->fetch_all(MYSQLI_ASSOC);echo 'SQL_READBACK '.json_encode($meta).PHP_EOL;if(count($meta)!==3||array_column($meta,'device_sequence')!==['1','2','3'])throw new RuntimeException('METADATA_MISMATCH');echo "T09_A PASS\n";
$snapshot=static function() use ($db): array { $out=[]; foreach(['op_rh_v2_marcaciones_crudas','op_rh_v2_marcaciones_nivel2_metadata'] as $t) $out[$t]=$db->query("SELECT * FROM `$t` ORDER BY id")->fetch_all(MYSQLI_ASSOC); return $out; };
$send=static function(array $payload,string $dev,string $credential,string $bearer) use ($url): array {
 $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Device-Id: $dev\r\nX-Credential-Key: $credential\r\nAuthorization: Bearer $bearer\r\n",'content'=>json_encode($payload),'ignore_errors'=>true,'timeout'=>10]]);
 $out=file_get_contents($url,false,$context);preg_match('~^HTTP/\\S+ (\\d+)~',$http_response_header[0]??'',$m);return [(int)($m[1]??0),json_decode((string)$out,true)];
};
$before=$snapshot();[$status,$reply]=$send($body,$uuid,$key,$secret);
if($status!==200||($reply['status']??null)!=='ALREADY_RECEIVED'||$snapshot()!==$before||$l2->calcularAcceptedThrough($db,$device,$gen)!==3)throw new RuntimeException('T09_IDEMPOTENCY_FAILED '.json_encode([$status,$reply]));
echo "T09_IDEMPOTENCY PASS\n";
$changed=$body;$changed['source_timestamp']=gmdate('Y-m-d\TH:i:s\Z',time()-120);[$status,$reply]=$send($changed,$uuid,$key,$secret);
if($status!==409||($reply['result']??null)!=='IDEMPOTENCY_CONFLICT'||$snapshot()!==$before)throw new RuntimeException('T09_CONFLICT_FAILED '.json_encode([$status,$reply]));
echo "T09_UUID_CONFLICT PASS\n";
foreach([['unknown-device',$key,$secret],[$uuid,$key,'wrong-secret'],[$uuid,'wrong-key',$secret]] as $credentials){
 $invalid=$body;$invalid['event_uuid']='invalid-'.bin2hex(random_bytes(8));[$status,$reply]=$send($invalid,...$credentials);
 if($status!==401||$snapshot()!==$before)throw new RuntimeException('T09_AUTH_REJECTION_FAILED '.json_encode([$status,$reply]));
}
echo "T09_INVALID_DEVICE_AND_CREDENTIALS PASS\n";
$wrongScope=$body;$wrongScope['event_uuid']='scope-'.bin2hex(random_bytes(8));$wrongScope['id_dispositivo']=$device+1000;
[$status,$reply]=$send($wrongScope,$uuid,$key,$secret);
if($status!==403||($reply['status']??null)!=='DEVICE_MISMATCH'||$snapshot()!==$before)throw new RuntimeException('T09_DEVICE_SCOPE_FAILED '.json_encode([$status,$reply]));
echo "T09_DEVICE_IDENTITY_SCOPE PASS\n";
$db->query("INSERT INTO tb_estaciones(id,numlista,estatus) VALUES(502,502,0)");
$db->query("INSERT INTO op_rh_localidades(id,numlista,localidad,recuperacion_vapores) VALUES(702,502,'Synthetic B',0)");
$db->query("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES('T09_OTHER_DEVICE',502,'Synthetic B','UTC',1)");
$otherDevice=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,nombre_completo,id_estacion) VALUES(9002,1000,'Synthetic B',702)");
$otherSecret=bin2hex(random_bytes(24));$otherHash=password_hash($otherSecret,PASSWORD_BCRYPT);$otherKey='T09_OTHER_KEY';
$q=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)");$q->bind_param('isss',$otherDevice,$otherKey,$otherHash,$now);$q->execute();$q->close();
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($otherDevice,'synthetic-worker-2',9002,'2020-01-01',NULL,1)");
if(empty($l2->registrarGeneracion($db,$otherDevice,'T09_OTHER_DEVICE','other-generation')['success'])||empty($l2->registrarAsignacionEstacion($db,$otherDevice,502,'2020-01-01 00:00:00')['success']))throw new RuntimeException('T09_SECOND_SCOPE_FIXTURE_FAILED');
$wrongScope['id_dispositivo']=$otherDevice;
[$status,$reply]=$send($wrongScope,$uuid,$key,$secret);
if($status!==403||($reply['status']??null)!=='DEVICE_MISMATCH'||$snapshot()!==$before||$l2->calcularAcceptedThrough($db,$device,$gen)!==3)throw new RuntimeException('T09_CROSS_STATION_SCOPE_FAILED');
echo "T09_CROSS_STATION_DEVICE_SCOPE PASS\n";
$wrongScope['id_dispositivo']=$device;
[$status,$reply]=$send($wrongScope,'T09_OTHER_DEVICE',$otherKey,$otherSecret);
if($status!==403||($reply['status']??null)!=='DEVICE_MISMATCH'||$snapshot()!==$before)throw new RuntimeException('T09_REVERSE_CROSS_STATION_SCOPE_FAILED');
echo "T09_REVERSE_CROSS_STATION_SCOPE PASS\n";
$crossGeneration=$body;$crossGeneration['event_uuid']='cross-generation-'.bin2hex(random_bytes(8));$crossGeneration['device_generation']='other-generation';
[$status,$reply]=$send($crossGeneration,$uuid,$key,$secret);
if($status!==400||($reply['status']??null)!=='INVALID_GENERATION'||$snapshot()!==$before||$l2->calcularAcceptedThrough($db,$device,$gen)!==3||$l2->calcularAcceptedThrough($db,$otherDevice,'other-generation')!==0)throw new RuntimeException('T09_CROSS_STATION_GENERATION_FAILED');
echo "T09_CROSS_STATION_GENERATION_SCOPE PASS\n";
$invalid=$body;$invalid['event_uuid']='invalid-generation-'.bin2hex(random_bytes(8));$invalid['device_generation']='unregistered-generation';
[$status,$reply]=$send($invalid,$uuid,$key,$secret);
$after=$snapshot();
$newRaw=array_values(array_filter($after['op_rh_v2_marcaciones_crudas'],static fn($r)=>$r['event_uuid']===$invalid['event_uuid']));
$newMeta=array_slice($after['op_rh_v2_marcaciones_nivel2_metadata'],count($before['op_rh_v2_marcaciones_nivel2_metadata']));
$tx=$db->query('SELECT CONNECTION_ID() AS connection_id,@@in_transaction AS in_transaction,@@autocommit AS autocommit')->fetch_assoc();
echo 'T09_INVALID_GENERATION_READBACK '.json_encode(['event_uuid'=>$invalid['event_uuid'],'new_raw'=>$newRaw,'new_metadata'=>$newMeta,'generation_registered'=>$l2->validarGeneracionDispositivo($db,$device,$invalid['device_generation']),'watermark'=>$l2->calcularAcceptedThrough($db,$device,$gen),'observer_transaction'=>$tx],JSON_THROW_ON_ERROR).PHP_EOL;
if($status!==400||$snapshot()!==$before)throw new RuntimeException('T09_GENERATION_REJECTION_FAILED '.json_encode([$status,$reply]));
echo "T09_INVALID_GENERATION PASS\n";
$collision=$body;$collision['event_uuid']='sequence-collision-'.bin2hex(random_bytes(8));
[$status,$reply]=$send($collision,$uuid,$key,$secret);
if($status!==409||($reply['status']??null)!=='SEQUENCE_COLLISION'||$snapshot()!==$before)throw new RuntimeException('T09_SEQUENCE_COLLISION_ROLLBACK_FAILED '.json_encode([$status,$reply]));
echo "T09_SEQUENCE_COLLISION_ROLLBACK PASS\n";
$db->query("CREATE TRIGGER t09_fail_sidecar BEFORE INSERT ON op_rh_v2_marcaciones_nivel2_metadata FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic sidecar failure'");
$failure=$body;$failure['event_uuid']='sidecar-failure-'.bin2hex(random_bytes(8));$failure['device_sequence']=4;
[$status,$reply]=$send($failure,$uuid,$key,$secret);
if($status!==500||$snapshot()!==$before)throw new RuntimeException('T09_SIDECAR_FAILURE_ROLLBACK_FAILED '.json_encode([$status,$reply]));
$db->query('DROP TRIGGER t09_fail_sidecar');
echo "T09_SIDECAR_FAILURE_ROLLBACK PASS\n";
$race=static function(array $a,array $b) use($uuid,$key,$secret,$socket,$device,$gen): array {
 $blocker=new mysqli('localhost','root','','checador_t09_isolated',0,$socket);
 $blocker->begin_transaction();
 $lock=$blocker->prepare('SELECT id FROM op_rh_v2_dispositivo_generaciones WHERE id_dispositivo=? AND device_generation=? FOR UPDATE');
 $lock->bind_param('is',$device,$gen);$lock->execute();$lock->get_result()->fetch_assoc();$lock->close();
 $children=[];
 foreach([[$a,18091],[$b,18092]] as [$payload,$port]) {
  $p=proc_open([PHP_BINARY,__DIR__.'/t09_concurrent_http_worker.php'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
  if(!is_resource($p))throw new RuntimeException('T09_WORKER_START_FAILED');
  fwrite($pipes[0],json_encode(['port'=>$port,'device'=>$uuid,'key'=>$key,'secret'=>$secret,'body'=>$payload],JSON_THROW_ON_ERROR)."\n");
  if(trim((string)fgets($pipes[1]))!=='READY')throw new RuntimeException('T09_WORKER_NOT_READY');
  $children[]=[$p,$pipes];
 }
 foreach($children as [$p,$pipes]) {fwrite($pipes[0],"GO\n");fflush($pipes[0]);}
 $deadline=microtime(true)+10;$waiters=0;
 do {
  $waiters=(int)$blocker->query("SELECT COUNT(DISTINCT ID) n FROM information_schema.PROCESSLIST WHERE DB='checador_t09_isolated' AND COMMAND='Execute' AND TIME >= 1 AND INFO LIKE '%op_rh_v2_dispositivo_generaciones%FOR UPDATE%'")->fetch_assoc()['n'];
  if($waiters>=2)break;
  usleep(10000);
 } while(microtime(true)<$deadline);
 if($waiters<2)echo 'T09_LOCK_DIAGNOSTIC '.json_encode(['waits'=>$blocker->query('SELECT * FROM information_schema.INNODB_LOCK_WAITS')->fetch_all(MYSQLI_ASSOC),'transactions'=>$blocker->query('SELECT trx_mysql_thread_id,trx_query,trx_state FROM information_schema.INNODB_TRX')->fetch_all(MYSQLI_ASSOC),'processes'=>$blocker->query('SHOW FULL PROCESSLIST')->fetch_all(MYSQLI_ASSOC)]).PHP_EOL;
 $blocker->rollback();$blocker->close();
 if($waiters<2)throw new RuntimeException('T09_CONCURRENT_LOCK_WAIT_NOT_OBSERVED count='.$waiters);
 echo "T09_TWO_DATABASE_LOCK_WAITERS PASS\n";
 $results=[];foreach($children as [$p,$pipes]) {$results[]=json_decode((string)fgets($pipes[1]),true,512,JSON_THROW_ON_ERROR);fclose($pipes[0]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);if(proc_close($p)!==0)throw new RuntimeException('T09_WORKER_FAILED '.$err);}
 return $results;
};
$same=$body;$same['event_uuid']='concurrent-same-'.bin2hex(random_bytes(8));$same['device_sequence']=4;
$results=$race($same,$same);$codes=array_column($results,'code');sort($codes);
if($codes!==[200,201]||$l2->calcularAcceptedThrough($db,$device,$gen)!==4)throw new RuntimeException('T09_CONCURRENT_RETRY_FAILED '.json_encode($results));
$postSame=$snapshot();if(count($postSame['op_rh_v2_marcaciones_crudas'])!==4||count($postSame['op_rh_v2_marcaciones_nivel2_metadata'])!==4)throw new RuntimeException('T09_CONCURRENT_RETRY_DUPLICATED');
echo "T09_CONCURRENT_SAME_UUID PASS\n";
$left=$body;$left['event_uuid']='concurrent-left-'.bin2hex(random_bytes(8));$left['device_sequence']=5;
$right=$left;$right['event_uuid']='concurrent-right-'.bin2hex(random_bytes(8));
$results=$race($left,$right);$codes=array_column($results,'code');sort($codes);
if($codes!==[201,409]||$l2->calcularAcceptedThrough($db,$device,$gen)!==5)throw new RuntimeException('T09_CONCURRENT_SEQUENCE_FAILED '.json_encode($results));
$postRace=$snapshot();if(count($postRace['op_rh_v2_marcaciones_crudas'])!==5||count($postRace['op_rh_v2_marcaciones_nivel2_metadata'])!==5)throw new RuntimeException('T09_CONCURRENT_SEQUENCE_DUPLICATED');
echo "T09_CONCURRENT_SEQUENCE_COLLISION PASS\n";
$registration=$l2->registrarGeneracion($db,$device,$uuid,$invalid['device_generation']);
if(empty($registration['success']))throw new RuntimeException('T09_RECOVERY_GENERATION_REGISTRATION_FAILED');
[$status,$reply]=$send($invalid,$uuid,$key,$secret);
if($status!==201||($reply['status']??null)!=='ACCEPTED')throw new RuntimeException('T09_GENERATION_RETRY_FAILED '.json_encode([$status,$reply]));
$afterRetry=$snapshot();
if(count($afterRetry['op_rh_v2_marcaciones_crudas'])!==6||count($afterRetry['op_rh_v2_marcaciones_nivel2_metadata'])!==6)throw new RuntimeException('T09_RECOVERY_PERSISTENCE_FAILED');
echo "T09_RETRY_AFTER_REGISTRATION PASS\n";

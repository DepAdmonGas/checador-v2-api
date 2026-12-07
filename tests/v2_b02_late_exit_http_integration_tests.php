<?php
declare(strict_types=1);

// Synthetic-only integrated B02 scenario. Existing temporary PIN tests remain
// responsible for PIN issuance/consumption; this test proves late exit admission
// and the canonical J1/L2/J2 path over the authenticated HTTP ingestion route.
$b02Check = static function(bool $ok, string $name) use ($assert): void { $assert($ok, 'B02 '.$name); };
$workerId = 991309;
$workplace = $localityA;
$physical = $physicalA;
$exitDate = (string)$db->query("SELECT DATE_FORMAT(UTC_DATE()-INTERVAL 1 DAY,'%Y-%m-%d') d")->fetch_assoc()['d'];
$workDate = (new DateTimeImmutable($exitDate,new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
$reference = 'b02-late-exit-worker';
$days = ['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'];
$weekday = $days[(int)(new DateTimeImmutable($workDate, new DateTimeZone('UTC')))->format('N')-1];
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES($workerId,$workerId,$physical,'B02 synthetic overnight worker',1)");
$stmt=$db->prepare('INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(?,?,?,?)');
$membershipFrom='2020-01-01 00:00:00';$stmt->bind_param('iiss',$workerId,$workplace,$membershipFrom,$membershipFrom);$stmt->execute();$stmt->close();
$templateKey='B02-NIGHT-'.bin2hex(random_bytes(4));$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES(?,1,'B02 overnight','REGULAR')");
$stmt->bind_param('s',$templateKey);$stmt->execute();$template=(int)$stmt->insert_id;$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES(?,1,'WORK','19:30:00','03:30:00',0,1)");
$stmt->bind_param('i',$template);$stmt->execute();$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");
$stmt->bind_param('iiiss',$workerId,$workplace,$template,$weekday,$workDate);$stmt->execute();$stmt->close();
$deviceUuid='B02-'.strtoupper(bin2hex(random_bytes(8)));$credentialKey='b02-'.bin2hex(random_bytes(8));$deviceSecret='synthetic-b02-'.bin2hex(random_bytes(12));
$stmt=$db->prepare("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES(?,?, 'B02 device','UTC',1)");
$stmt->bind_param('si',$deviceUuid,$physical);$stmt->execute();$device=(int)$stmt->insert_id;$stmt->close();
$secretHash=password_hash($deviceSecret,PASSWORD_BCRYPT);$created=gmdate('Y-m-d H:i:s');
$stmt=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01 00:00:00',NULL,'ACTIVE',?)");
$stmt->bind_param('isss',$device,$credentialKey,$secretHash,$created);$stmt->execute();$stmt->close();
$stmt=$db->prepare("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES(?,?,?,'2020-01-01 00:00:00',NULL,1)");
$stmt->bind_param('isi',$device,$reference,$workerId);$stmt->execute();$stmt->close();
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
$stationHistory=(new Level2ServerService())->registrarAsignacionEstacion($db,$device,$physical,'2020-01-01 00:00:00');
$b02Check(!empty($stationHistory['success']),'synthetic device is historically bound to its physical station');
$generation='b02-generation-'.bin2hex(random_bytes(5));
$generationResult=(new Level2ServerService())->registrarGeneracion($db,$device,$deviceUuid,$generation);
$b02Check(!empty($generationResult['success']),'synthetic device generation is registered');
$generationStmt=$db->prepare("UPDATE op_rh_v2_dispositivo_generaciones SET registrado_at_utc='2020-01-01 00:00:00' WHERE id_dispositivo=? AND device_generation=?");
$generationStmt->bind_param('is',$device,$generation);$generationStmt->execute();$generationStmt->close();
$httpDbUser='b02_http_'.bin2hex(random_bytes(4));$httpDbPassword='b02-synthetic-'.bin2hex(random_bytes(12));
$db->query("CREATE USER '$httpDbUser'@'localhost' IDENTIFIED BY '$httpDbPassword'");
$db->query("GRANT ALL PRIVILEGES ON checador_batch_isolated_v1.* TO '$httpDbUser'@'localhost'");

$spawnClockedHttp=static function(string $when,string $log) use ($clockLibrary,$socket,$httpDbUser,$httpDbPassword):array {
    $sock=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);if(!$sock)throw new RuntimeException('B02_LOOPBACK_PORT_UNAVAILABLE');
    $address=stream_socket_get_name($sock,false);fclose($sock);$port=(int)substr(strrchr((string)$address,':'),1);
    $env=getenv();if(!is_array($env))$env=[];$env['LD_PRELOAD']=$clockLibrary;$env['CHECADOR_TEST_CLOCK_EPOCH']=(string)(new DateTimeImmutable($when,new DateTimeZone('UTC')))->getTimestamp();
    $env['DB_HOST']='localhost';$env['DB_USER']=$httpDbUser;$env['DB_PASS']=$httpDbPassword;
    $env['DB_NAME']='checador_batch_isolated_v1';$env['DB_PORT']='3306';
    $env['CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED']='1';
    $cmd=[PHP_BINARY,'-d','mysqli.default_socket='.$socket,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__),dirname(__DIR__).'/index.php'];
    $proc=proc_open($cmd,[0=>['file','/dev/null','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__),$env);
    if(!is_resource($proc))throw new RuntimeException('B02_HTTP_SERVER_START_FAILED');
    for($i=0;$i<100;$i++){$probe=@fsockopen('127.0.0.1',$port,$e,$m,.1);if($probe){fclose($probe);break;}usleep(50000);}
    if(!$probe){proc_terminate($proc);proc_close($proc);throw new RuntimeException('B02_HTTP_SERVER_NOT_READY');}
    return ['proc'=>$proc,'base'=>'http://127.0.0.1:'.$port];
};
$http=static function(string $url,string $method,?array $body,array $headers):array {
    $lines=['Accept: application/json'];if($body!==null)$lines[]='Content-Type: application/json';foreach($headers as $k=>$v)$lines[]=$k.': '.$v;
    $opts=['http'=>['method'=>$method,'header'=>implode("\r\n",$lines),'ignore_errors'=>true,'timeout'=>12]];
    if($body!==null)$opts['http']['content']=json_encode($body,JSON_THROW_ON_ERROR);
    $raw=@file_get_contents($url,false,stream_context_create($opts));$status=0;
    foreach($http_response_header??[] as $h)if(preg_match('/^HTTP\/\S+\s+(\d{3})/',$h,$m))$status=(int)$m[1];
    return ['status'=>$status,'json'=>is_string($raw)?(json_decode($raw,true)?:[]):[]];
};
$headers=['X-Device-Id'=>$deviceUuid,'X-Credential-Key'=>$credentialKey,'Authorization'=>'Bearer '.$deviceSecret];
// Use the institutional direct-PIN route and real Device Auth validation for
// the synthetic night-shift entry; the PIN remains only in process memory.
$db->query('CREATE TABLE IF NOT EXISTS modulos_sub_dpto_operativo (id INT PRIMARY KEY,id_modulo INT NOT NULL,clave VARCHAR(64) NOT NULL,activo TINYINT NOT NULL) ENGINE=InnoDB');
$db->query('CREATE TABLE IF NOT EXISTS modulos_sub_puestos_do (id INT PRIMARY KEY AUTO_INCREMENT,id_sub_modulo INT NOT NULL,id_puesto INT NOT NULL) ENGINE=InnoDB');
$actorId=991310;$parentModule=991310;$subModule=991310;$aclConfigId=991310;
$db->query("INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES($actorId,'b02_synthetic_manager',$physical,6,0)");
$db->query("INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo) VALUES($parentModule,'B02 synthetic HR','recursos-humanos',1)");
$db->query("INSERT INTO modulos_puestos_do(id,id_modulo,id_puesto,leer,editar) VALUES($parentModule,$parentModule,6,1,1)");
$db->query("INSERT INTO modulos_sub_dpto_operativo(id,id_modulo,clave,activo) VALUES($subModule,$parentModule,'checador',1)");
$db->query("INSERT INTO modulos_sub_puestos_do(id_sub_modulo,id_puesto) VALUES($subModule,6)");
$scopeJson=$db->real_escape_string(json_encode([$physical],JSON_THROW_ON_ERROR));
$db->query("INSERT INTO tb_modulos_config(id,modulo_key,tipo,tipo_departamento,estaciones_soportadas,allow_all,activo) VALUES($aclConfigId,'checador','stations_only','puestos','$scopeJson',0,1)");
$jwtEncode=static fn(string $v):string=>rtrim(strtr(base64_encode($v),'+/','-_'),'=');
$jwtHeader=$jwtEncode(json_encode(['alg'=>'HS256','typ'=>'JWT'],JSON_THROW_ON_ERROR));
$jwtExpiry=(new DateTimeImmutable($workDate.' 20:00:00',new DateTimeZone('UTC')))->getTimestamp()+900;
$jwtPayload=$jwtEncode(json_encode(['iss'=>'portal3_auth','sub'=>$actorId,'type'=>'access','exp'=>$jwtExpiry],JSON_THROW_ON_ERROR));
$jwtSignature=$jwtEncode(hash_hmac('sha256',$jwtHeader.'.'.$jwtPayload,(string)getenv('JWT_SECRET'),true));
$managerToken=$jwtHeader.'.'.$jwtPayload.'.'.$jwtSignature;
$requestUuid=sprintf('%08x-%04x-4%03x-a%03x-%012x',random_int(1,0xffffffff),random_int(0,0xffff),random_int(0,0xfff),random_int(0,0xfff),random_int(1,0xffffffffffff));
$validationUuid=sprintf('%08x-%04x-4%03x-a%03x-%012x',random_int(1,0xffffffff),random_int(0,0xffff),random_int(0,0xfff),random_int(0,0xfff),random_int(1,0xffffffffffff));
$entryServer=$spawnClockedHttp($workDate.' 19:30:05',sys_get_temp_dir().'/b02-entry.log');
try {
    $entryGate=$http($entryServer['base'].'/api/v2/device/workers/'.$reference.'/entry-window','GET',null,$headers);
    echo 'B02_ENTRY_GATE='.json_encode(['status'=>$entryGate['status'],'body'=>$entryGate['json']],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL;
    $b02Check($entryGate['status']===200&&($entryGate['json']['data']['gatekeeper_action']??null)==='ALLOW_ENTRY'&&($entryGate['json']['data']['fecha_local']??null)===$workDate,'19:30 entry gate selects the scheduled overnight work date');
    $request=$http($entryServer['base'].'/api/v2/temporary-access/requests','POST',[
        'request_uuid'=>$requestUuid,'external_worker_reference'=>$reference,'reason'=>'FINGERPRINT_NOT_RECOGNIZED'
    ],$headers);
    echo 'B02_PIN_REQUEST='.json_encode(['http'=>$request['status'],'body'=>$request['json']],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL;
    $b02Check($request['status']===201&&($request['json']['request_status']??null)==='PENDING','Device Auth creates the synthetic temporary-access request');
    // The fixture clock is historical; keep only this synthetic request valid
    // in database time so the authorized PIN route can be exercised.
    $db->query("UPDATE op_rh_v2_solicitudes_acceso_temporal SET request_expires_at_utc=UTC_TIMESTAMP(6)+INTERVAL 10 MINUTE WHERE request_uuid='".$db->real_escape_string($requestUuid)."' AND status='PENDING'");
    $issue=$http($entryServer['base'].'/api/v2/temporary-access/requests/'.$requestUuid.'/authorize','POST',[],['Authorization'=>'Bearer '.$managerToken]);
    $pin=$issue['json']['temporary_pin']??$issue['json']['data']['temporary_pin']??null;
    $issueDiagnostic=$issue['json'];unset($issueDiagnostic['temporary_pin']);if(isset($issueDiagnostic['data']))unset($issueDiagnostic['data']['temporary_pin']);
    echo 'B02_PIN_ISSUANCE='.json_encode(['http'=>$issue['status'],'body'=>$issueDiagnostic],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL;
    $b02Check(in_array($issue['status'],[200,201],true)&&($issue['json']['status']??$issue['json']['data']['status']??null)==='AUTHORIZED'&&is_string($pin)&&preg_match('/\A[0-9]{6}\z/D',$pin)===1,'authenticated institutional authorization issues a six-digit synthetic PIN');
    $validate=$http($entryServer['base'].'/api/v2/temporary-access/validate','POST',['external_worker_reference'=>$reference,'temporary_pin'=>$pin,'validation_uuid'=>$validationUuid],$headers);
    $b02Check($validate['status']===200&&($validate['json']['status']??null)==='VALID'&&($validate['json']['validation_uuid']??null)===$validationUuid,'Device Auth consumes the PIN under the same worker/device context');
    $entryUuid='b02-entry-'.bin2hex(random_bytes(12));$entryBody=['event_uuid'=>$entryUuid,'external_worker_reference'=>$reference,'source_timestamp'=>$workDate.'T19:30:00Z','source_timezone'=>'UTC','capture_method'=>'TEMPORARY_CODE','metadata'=>['request_uuid'=>$requestUuid,'validation_uuid'=>$validationUuid]];
    $entryHttp=$http($entryServer['base'].'/api/v2/punch-events','POST',$entryBody,$headers);
    $entry=$db->query("SELECT * FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$device AND event_uuid='".$db->real_escape_string($entryUuid)."'")->fetch_assoc();
    $binding=$db->query("SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($requestUuid)."'")->fetch_assoc();
    $b02Check($entryHttp['status']===201&&($entryHttp['json']['status']??null)==='ACCEPTED'&&$entry&&str_starts_with($entry['source_timestamp_raw'],$workDate.'T19:30:00')&&$entry['metodo_captura']==='TEMPORARY_CODE'&&$entry['processing_status']==='RECEIVED'&&in_array($entry['validation_flags'],['','[]'],true)&&($binding['punch_binding_state']??null)==='LINKED'&&($binding['linked_punch_event_uuid']??null)===$entryUuid,'authenticated HTTP ingestion persists the PIN entry and links its immutable original event');
} finally { proc_terminate($entryServer['proc']);proc_close($entryServer['proc']); }

$runBatchAt=static function(string $when)use($clockLibrary,$socket,$workerId,$workplace,$workDate,$device,$physical):array {
    $env=getenv();if(!is_array($env))$env=[];$env['LD_PRELOAD']=$clockLibrary;$env['CHECADOR_TEST_CLOCK_EPOCH']=(string)(new DateTimeImmutable($when,new DateTimeZone('UTC')))->getTimestamp();
    $cmd=[PHP_BINARY,'-d','mysqli.default_socket='.$socket,__DIR__.'/v2_m11_temporal_clock_worker.php',(string)$workerId,(string)$workplace,$workDate,'run','-','UTC',(string)$device,(string)$physical];
    $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),$env);if(!is_resource($p))throw new RuntimeException('B02_BATCH_START_FAILED');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($p);$v=json_decode(trim((string)$out),true);
    if($code!==0||!is_array($v))throw new RuntimeException('B02_BATCH_FAILED '.json_encode(['exit'=>$code,'stderr'=>$err,'stdout'=>$out]));return $v;
};
$openBatch=$runBatchAt($exitDate.' 03:31:00');
$shift=$db->query("SELECT * FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerId AND id_estacion=$workplace AND fecha_jornada_local='$workDate' ORDER BY id DESC LIMIT 1")->fetch_assoc();$shiftId=(int)($shift['id']??0);
$openPair=$shiftId?$db->query("SELECT p.id,p.revision_numero,p.estado_pareo,p.estado_completitud_l2,s.id_marcacion_entrada,s.id_marcacion_salida,s.estado_segmento FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_pareos_segmentos s ON s.id_pareo_jornada=p.id WHERE p.id_jornada_programada=$shiftId ORDER BY p.revision_numero DESC,s.ordinal_segmento LIMIT 1")->fetch_assoc():null;
$entryId=(int)($entry['id']??0);
$b02Check(($openBatch['batch']['status']??null)==='EXECUTED'&&$shift&&$shift['fecha_jornada_local']===$workDate&&$openPair&&$openPair['estado_segmento']==='PARTIAL_MISSING_OUT'&&(int)$openPair['id_marcacion_entrada']===$entryId&&$openPair['id_marcacion_salida']===null,'canonical batch establishes the exact open J1 segment before the late exit');
$b02Check(($openPair['estado_completitud_l2']??'')!=='VERIFIED','open shift does not promote Level 2 completeness');

$exitServer=$spawnClockedHttp($exitDate.' 07:45:10',sys_get_temp_dir().'/b02-exit.log');
try {
    $exitGate=$http($exitServer['base'].'/api/v2/device/workers/'.$reference.'/entry-window','GET',null,$headers);
    echo 'B02_EXIT_GATE='.json_encode(['status'=>$exitGate['status'],'body'=>$exitGate['json']],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL;
    $b02Check($exitGate['status']===200&&($exitGate['json']['data']['gatekeeper_action']??null)==='ALLOW_EXIT'&&($exitGate['json']['data']['fecha_local']??null)===$workDate&&($exitGate['json']['data']['inferred_direction']??null)==='EXIT','after 07:30 the gate allows only the prior canonical open shift and returns its original work date');
    $exitUuid='b02-exit-'.bin2hex(random_bytes(12));$exitBody=['event_uuid'=>$exitUuid,'external_worker_reference'=>$reference,'source_timestamp'=>$exitDate.' 07:45:00','source_timezone'=>'UTC','capture_method'=>'BIOMETRIC'];
    $exitHttp=$http($exitServer['base'].'/api/v2/punch-events','POST',$exitBody,$headers);
    $exit=$db->query("SELECT * FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$device AND event_uuid='".$db->real_escape_string($exitUuid)."'")->fetch_assoc();
    $b02Check($exitHttp['status']===201&&($exitHttp['json']['status']??null)==='ACCEPTED'&&$exit&&$exit['source_timestamp_raw']===$exitDate.' 07:45:00'&&$exit['metodo_captura']==='BIOMETRIC'&&$exit['processing_status']==='RECEIVED'&&in_array($exit['validation_flags'],['','[]'],true),'real Device Auth HTTP ingestion accepts the biometric exit and preserves the source time');

    // This additional B02 proof supplies sufficient, continuous synthetic
    // telemetry through the late exit so the canonical batch can demonstrate
    // Level 2 VERIFIED and a real J2 calculation. The earlier open-window
    // assertion intentionally ran before these observations existed.
    $evidenceStart=(new DateTimeImmutable($workDate.' 19:30:00',new DateTimeZone('UTC')))->modify('-4 hours');
    $evidenceEnd=new DateTimeImmutable((string)$exit['ocurrido_at_utc'],new DateTimeZone('UTC'));
    $healthyTelemetry=['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];
    $telemetryService=new Level2ServerService();$telemetrySequence=0;$telemetryRecorded=0;
    for($observation=$evidenceStart;$observation<$evidenceEnd;$observation=$observation->modify('+840 seconds')) {
        $rawObservation=$observation->format('Y-m-d H:i:s');
        $telemetryResult=$telemetryService->registrarTelemetria($db,$device,$generation,++$telemetrySequence,$rawObservation,100,'CONNECTED','SYNCED',$healthyTelemetry,$rawObservation);
        if(empty($telemetryResult['success']))throw new RuntimeException('B02_SYNTHETIC_TELEMETRY_INSERT_FAILED '.json_encode(['sequence'=>$telemetrySequence,'status'=>$telemetryResult['status']??null]));
        $telemetryRecorded++;
    }
    $endObservation=$evidenceEnd->format('Y-m-d H:i:s');
    if($telemetrySequence===0||$endObservation!==$evidenceStart->format('Y-m-d H:i:s')) {
        $telemetryResult=$telemetryService->registrarTelemetria($db,$device,$generation,++$telemetrySequence,$endObservation,100,'CONNECTED','SYNCED',$healthyTelemetry,$endObservation);
        if(empty($telemetryResult['success']))throw new RuntimeException('B02_SYNTHETIC_TELEMETRY_END_INSERT_FAILED '.json_encode(['sequence'=>$telemetrySequence,'status'=>$telemetryResult['status']??null]));
        $telemetryRecorded++;
    }
    $b02Check($telemetryRecorded>0,'canonical Level 2 service records continuous healthy telemetry over the complete evidence window');
    $finalBatch=$runBatchAt($exitDate.' 07:45:15');
    $finalPair=$db->query("SELECT p.id,p.revision_numero,p.estado_pareo,p.estado_completitud_l2,s.id_marcacion_entrada,s.id_marcacion_salida,s.estado_segmento FROM op_rh_v2_pareos_jornada p JOIN op_rh_v2_pareos_segmentos s ON s.id_pareo_jornada=p.id WHERE p.id_jornada_programada=$shiftId ORDER BY p.revision_numero DESC,s.ordinal_segmento LIMIT 1")->fetch_assoc();
    $j2=$db->query("SELECT id,estado_calculo,id_pareo_jornada,segundos_programados_totales,segundos_trabajados_totales FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=$shiftId ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
    $level2Readback=$db->query("SELECT evaluation_ref,window_from_utc,window_to_utc,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=$physical AND window_from_utc<='".$db->real_escape_string($evidenceStart->format('Y-m-d H:i:s'))."' AND window_to_utc>='".$db->real_escape_string($endObservation)."' ORDER BY id DESC LIMIT 1")->fetch_assoc();
    $workedSegment=$j2?(int)$db->query("SELECT segundos_trabajados FROM op_rh_v2_calculos_segmentos WHERE id_calculo_jornada=".(int)$j2['id']." AND ordinal_segmento=1")->fetch_assoc()['segundos_trabajados']:null;
    $nextShiftCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_jornadas_programadas WHERE id_personal=$workerId AND id_estacion=$workplace AND fecha_jornada_local='$exitDate'")->fetch_assoc()['n'];
    $b02Check(($finalBatch['batch']['status']??null)==='EXECUTED'&&$finalPair&&(int)$finalPair['id_marcacion_entrada']===$entryId&&(int)$finalPair['id_marcacion_salida']===(int)$exit['id']&&$finalPair['estado_segmento']==='EXACT_PAIR'&&$j2&&$j2['estado_calculo']==='CALCULATED'&&(int)$j2['id_pareo_jornada']===(int)$finalPair['id']&&$nextShiftCount===0,'J1 links the physical late exit to the prior date and J2 calculates against that revision without a next-date shift');
    $b02Check(($level2Readback['window_level2_status']??null)==='VERIFIED'&&($level2Readback['delivery_completeness']??null)==='VERIFIED'&&($level2Readback['operational_coverage']??null)==='VERIFIED'&&($level2Readback['time_window_attribution']??null)==='VERIFIED'&&($finalPair['estado_completitud_l2']??null)==='VERIFIED','canonical Level 2 verifies delivery, operational coverage, time attribution and the prior-date J1 pairing from sufficient telemetry');
    $b02Check($j2&&$j2['segundos_trabajados_totales']!==null&&$workedSegment!==null&&(int)$j2['segundos_trabajados_totales']===(int)$workedSegment&&$workedSegment>0,'J2 persisted worked seconds from its existing segment calculation');
    $replay=$http($exitServer['base'].'/api/v2/punch-events','POST',$exitBody,$headers);
    $replayCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$device AND event_uuid='".$db->real_escape_string($exitUuid)."'")->fetch_assoc()['n'];
    $b02Check($replay['status']===200&&($replay['json']['status']??null)==='ALREADY_RECEIVED'&&$replayCount===1,'same exit UUID replay is idempotent');

    $pairCountBeforeReplay=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'];
    $batchReplay=$runBatchAt($exitDate.' 07:45:20');
    $pairCountAfterReplay=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftId")->fetch_assoc()['n'];
    $latestAfterReplay=$db->query("SELECT id,revision_numero FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada=$shiftId ORDER BY revision_numero DESC LIMIT 1")->fetch_assoc();
    $b02Check($pairCountAfterReplay===$pairCountBeforeReplay&&(int)$latestAfterReplay['id']===(int)$finalPair['id']&&(int)$latestAfterReplay['revision_numero']===(int)$finalPair['revision_numero'],'automatic batch re-evaluation with identical evidence does not create another J1 revision');

    // A historical open shift must not treat an event already claimed by a
    // different effective J1 revision as its own late-exit candidate. This is
    // the regression that previously let unrelated later workdays reach the
    // global post-window LIMIT 2 and fail the whole batch preflight.
    require_once __DIR__.'/../modelo/v2/journey/JourneyLateExitEligibility.php';
    $ordinaryEnd=(new DateTimeImmutable((string)$shift['scheduled_end_utc'],new DateTimeZone('UTC')))->modify('+4 hours')->format('Y-m-d H:i:s');
    $neighborProbeShift=$shiftId+1000000;
    $claimedNeighbor=JourneyLateExitEligibility::lateEvents($db,$workerId,$physical,$ordinaryEnd,$neighborProbeShift);
    $b02Check($claimedNeighbor['events']===[]&&!$claimedNeighbor['conflict'],'a later event claimed by another active J1 revision is excluded from the historical late-exit scan');

    // Unclaimed events remain subject to the narrow B02 ambiguity guard. One
    // candidate may be considered; two distinct unclaimed events remain a
    // real attribution conflict and are never silently assigned.
    $neighborNow=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $neighborDate=$neighborNow->format('Y-m-d');
    $neighborTimeA=$neighborNow->modify('-2 minutes')->format('H:i:s');
    $neighborTimeB=$neighborNow->modify('-1 minute')->format('H:i:s');
    $neighborServer=$spawnClockedHttp($neighborNow->format('Y-m-d H:i:s'),sys_get_temp_dir().'/b02-neighbor.log');
    try {
        $neighborUuids=[];
        foreach ([$neighborTimeA,$neighborTimeB] as $time) {
            $uuid='b02-neighbor-'.bin2hex(random_bytes(12));
            $body=['event_uuid'=>$uuid,'external_worker_reference'=>$reference,'source_timestamp'=>$neighborDate.' '.$time,'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC'];
            $response=$http($neighborServer['base'].'/api/v2/punch-events','POST',$body,$headers);
            $stored=$db->query("SELECT id FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$device AND event_uuid='".$db->real_escape_string($uuid)."'")->fetch_assoc();
            $b02Check($response['status']===201&&($response['json']['status']??null)==='ACCEPTED'&&$stored,'authenticated HTTP ingestion stores a synthetic later-day event without changing existing punches');
            $neighborUuids[]=(int)$stored['id'];
            if (count($neighborUuids)===1) {
                $single=JourneyLateExitEligibility::lateEvents($db,$workerId,$physical,$ordinaryEnd,$neighborProbeShift);
                $b02Check(!$single['conflict']&&count($single['events'])===1&&(int)$single['events'][0]['id']===$neighborUuids[0],'one unclaimed event remains a candidate for canonical neighboring-journey attribution');
            }
        }
        $ambiguous=JourneyLateExitEligibility::lateEvents($db,$workerId,$physical,$ordinaryEnd,$neighborProbeShift);
        $b02Check($ambiguous['conflict']&&$ambiguous['events']===[],'two distinct unclaimed later events preserve the real attribution conflict');
    } finally { proc_terminate($neighborServer['proc']);proc_close($neighborServer['proc']); }

    echo 'B02_READBACK='.json_encode(['work_date'=>$workDate,'shift_id'=>$shiftId,'entry'=>$entry,'open_j1'=>$openPair,'open_level2_status'=>$openPair['estado_completitud_l2'],'exit_gate'=>$exitGate['json']['data'],'exit'=>$exit,'telemetry_rows'=>$telemetryRecorded,'level2'=>$level2Readback,'final_j1'=>$finalPair,'j2'=>$j2,'worked_segment_seconds'=>$workedSegment,'next_date_shift_count'=>$nextShiftCount,'replay_http'=>$replay['status'],'replay_count'=>$replayCount,'batch_replay_status'=>$batchReplay['batch']['status']??null,'pair_count_before_batch_replay'=>$pairCountBeforeReplay,'pair_count_after_batch_replay'=>$pairCountAfterReplay],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL;
} finally { proc_terminate($exitServer['proc']);proc_close($exitServer['proc']); }

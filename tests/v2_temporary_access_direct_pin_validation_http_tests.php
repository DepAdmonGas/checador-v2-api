<?php
declare(strict_types=1);

require_once __DIR__.'/test_mariadb_isolation_guard.php';
require_once __DIR__.'/../modelo/v2/TemporaryAccessPinIssuanceV11.php';

$socket=TestMariaDbIsolationGuard::requireExplicitAuthorization();
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('localhost','root','',TestMariaDbIsolationGuard::SCHEMA,0,$socket);
TestMariaDbIsolationGuard::assertConnection($db,$socket);
$db->set_charset('utf8mb4');
$db->query("SET time_zone='+00:00'");

$checks=0;
$assert=static function(bool $condition,string $name) use (&$checks):void {
    if(!$condition) throw new RuntimeException('ASSERTION_FAILED: '.$name);
    $checks++;
    echo 'PASS: '.$name.PHP_EOL;
};
$uuid4=static function():string {
    $b=random_bytes(16);$b[6]=chr((ord($b[6])&0x0f)|0x40);$b[8]=chr((ord($b[8])&0x3f)|0x80);$h=bin2hex($b);
    return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
};
$http=static function(string $url,array $body,array $headers):array {
    $all="Content-Type: application/json\r\n";
    foreach($headers as $key=>$value)$all.=$key.': '.$value."\r\n";
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>$all,'content'=>json_encode($body,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>15]]);
    $response=file_get_contents($url,false,$ctx);$status=0;
    foreach(($http_response_header??[]) as $line)if(preg_match('~^HTTP/\S+\s+(\d+)~',$line,$m))$status=(int)$m[1];
    return [$status,json_decode((string)$response,true)?:[]];
};
$url=(string)getenv('F05_HTTP_URL');
if(!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]+/portal-api-v\.1\.0\.1/api/v2/journeys/evaluate\z~D',$url))throw new RuntimeException('HTTP_FIXTURE_URL_INVALID');
$base=substr($url,0,strpos($url,'/api/v2/'));
$directUrl=$base.'/api/v2/temporary-access/direct-authorizations';
$validateUrl=$base.'/api/v2/temporary-access/validate';
$jwt=static function(int $id):string {
    $b=static fn(string $v):string=>rtrim(strtr(base64_encode($v),'+/','-_'),'=');
    $header=$b(json_encode(['alg'=>'HS256','typ'=>'JWT'],JSON_THROW_ON_ERROR));
    $payload=$b(json_encode(['iss'=>'portal3_auth','sub'=>$id,'type'=>'access','exp'=>time()+900],JSON_THROW_ON_ERROR));
    return $header.'.'.$payload.'.'.$b(hash_hmac('sha256',$header.'.'.$payload,(string)getenv('JWT_SECRET'),true));
};

// Minimal ACL fixture for an authenticated position-6 manager restricted to
// the physical origin station. The device, worker, schedule and locality are
// synthetic rows already isolated by the F05 runner.
$db->query('CREATE TABLE IF NOT EXISTS modulos_sub_dpto_operativo (id INT PRIMARY KEY,id_modulo INT NOT NULL,clave VARCHAR(64) NOT NULL,activo TINYINT NOT NULL) ENGINE=InnoDB');
$db->query('CREATE TABLE IF NOT EXISTS modulos_sub_puestos_do (id INT PRIMARY KEY AUTO_INCREMENT,id_sub_modulo INT NOT NULL,id_puesto INT NOT NULL) ENGINE=InnoDB');
$db->query("INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(9003,'synthetic_pin_manager',41,6,0)");
$db->query("INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo) VALUES(92,'Synthetic HR','recursos-humanos',1)");
$db->query('INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,editar) VALUES(92,6,1,1)');
$db->query("INSERT INTO modulos_sub_dpto_operativo(id,id_modulo,clave,activo) VALUES(9201,92,'checador',1)");
$db->query('INSERT INTO modulos_sub_puestos_do(id_sub_modulo,id_puesto) VALUES(9201,6)');
$db->query("INSERT INTO tb_modulos_config(modulo_key,tipo,tipo_departamento,estaciones_soportadas,allow_all,activo) VALUES('checador','stations_only','puestos','[41,42]',0,1)");

$localDate=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d');
$nextDate=(new DateTimeImmutable($localDate,new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
$days=[1=>'LUNES',2=>'MARTES',3=>'MIERCOLES',4=>'JUEVES',5=>'VIERNES',6=>'SABADO',7=>'DOMINGO'];
$day=$days[(int)(new DateTimeImmutable($localDate,new DateTimeZone('UTC')))->format('N')];
$policy=$db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES(51,1,?,'UTC',5,1,9003,'TEST','synthetic-pin-validation',10,5,60)");
$policy->bind_param('s',$localDate);$policy->execute();$policy->close();
$template=(int)$db->query("SELECT id FROM op_rh_v2_turnos_plantillas WHERE clave='F05' AND version=1")->fetch_assoc()['id'];
$assignment=$db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo,id_cobertura_version) VALUES(990001,51,?,'HABITUAL',?,?,NULL,1,NULL)");
$assignment->bind_param('iss',$template,$day,$localDate);$assignment->execute();$assignment->close();

$deviceUuid='SYNTH_PIN_VALIDATION_DEVICE';$credentialKey='synthetic-pin-credential';$deviceSecret='synthetic-device-pin-secret';
$deviceInsert=$db->prepare("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES(?,41,'Synthetic PIN validation','UTC',1)");
$deviceInsert->bind_param('s',$deviceUuid);$deviceInsert->execute();$deviceId=(int)$db->insert_id;$deviceInsert->close();
$secretHash=password_hash($deviceSecret,PASSWORD_BCRYPT);$created=gmdate('Y-m-d H:i:s');
$credential=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01 00:00:00',NULL,'ACTIVE',?)");
$credential->bind_param('isss',$deviceId,$credentialKey,$secretHash,$created);$credential->execute();$credential->close();
$reference='synthetic-pin-worker';$workerId=990001;
$identity=$db->prepare("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES(?,?,?,'2020-01-01 00:00:00',NULL,1)");
$identity->bind_param('isi',$deviceId,$reference,$workerId);$identity->execute();$identity->close();
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
$level2Service=new Level2ServerService();
$stationAssignment=$level2Service->registrarAsignacionEstacion($db,$deviceId,41,'2020-01-01 00:00:00');
if(empty($stationAssignment['success'])) throw new RuntimeException('SYNTHETIC_DEVICE_STATION_HISTORY_FAILED');

$requestUuid=$uuid4();$validationUuid=$uuid4();$token=$jwt(9003);
[$issueCode,$issued]=$http($directUrl,['worker_id'=>$workerId,'device_id'=>$deviceId,'reason'=>'FINGERPRINT_NOT_RECOGNIZED'],[
    'Authorization'=>'Bearer '.$token,'Idempotency-Key'=>$requestUuid,
]);
$pin=$issued['temporary_pin']??null;
$assert($issueCode===201&&($issued['status']??null)==='AUTHORIZED'&&($issued['request_uuid']??null)===$requestUuid
    &&is_string($pin)&&preg_match('/\A[0-9]{6}\z/D',$pin)===1,
    'real administrative HTTP issuance returns one six-digit PIN without numeric coercion');

$stmt=$db->prepare("SELECT request_origin,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,status,authorized_by_user_id,pin_hash,pin_lookup_key_id,pin_lookup_hmac,pin_expires_at_utc FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?");
$stmt->bind_param('s',$requestUuid);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
$lookup=TemporaryAccessV11Configuration::keyRing('pin_lookup');$expectedMac=TemporaryAccessPinIssuanceV11::digest($lookup['keys'][$row['pin_lookup_key_id']??'']??str_repeat("\0",32),$deviceId,41,(string)$pin);
$macOk=is_array($row)&&$row['request_origin']==='MANAGER_DIRECT'&&(int)$row['id_dispositivo']===$deviceId&&(int)$row['id_estacion']===41
    &&(int)$row['id_personal_resuelto']===$workerId&&$row['status']==='AUTHORIZED'&&(int)$row['authorized_by_user_id']===9003
    &&password_verify((string)$pin,(string)$row['pin_hash'])&&is_string($row['pin_lookup_hmac'])&&hash_equals($expectedMac,$row['pin_lookup_hmac']);
$expiry=(int)$db->query("SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),pin_expires_at_utc) seconds FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($requestUuid)."'")->fetch_assoc()['seconds'];
$assert($macOk,'stored bcrypt verifier and indexed HMAC match the same device/station/PIN context');
$assert($expiry>0&&$expiry<=900,'authorization remains within the 15-minute UTC validity window');

$deviceHeaders=['X-Device-Id'=>$deviceUuid,'X-Credential-Key'=>$credentialKey,'Authorization'=>'Bearer '.$deviceSecret];
[$validCode,$valid]=$http($validateUrl,['temporary_pin'=>$pin,'validation_uuid'=>$validationUuid],$deviceHeaders);
$assert($validCode===200&&($valid['status']??null)==='VALID'&&($valid['request_uuid']??null)===$requestUuid
    &&($valid['validation_uuid']??null)===$validationUuid&&($valid['external_worker_reference']??null)===$reference,
    'real Device Auth PIN-only HTTP validation resolves the original authorization');
$stmt=$db->prepare('SELECT status,punch_binding_state,linked_punch_event_uuid,successful_validation_uuid,pin_lookup_hmac,pin_failed_attempts FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$stmt->bind_param('s',$requestUuid);$stmt->execute();$used=$stmt->get_result()->fetch_assoc();$stmt->close();
$attemptsBefore=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_temporary_access_pin_attempts WHERE id_dispositivo=$deviceId")->fetch_assoc()['n'];
$assert($used['status']==='USED'&&$used['punch_binding_state']==='PENDING'&&$used['linked_punch_event_uuid']===null
    &&$used['successful_validation_uuid']===$validationUuid&&$used['pin_lookup_hmac']===null,
    'validation consumes once and atomically leaves the canonical pending punch binding');

[$ackCode,$ack]=$http($validateUrl,['temporary_pin'=>$pin,'validation_uuid'=>$validationUuid],$deviceHeaders);
$attemptsAfter=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_temporary_access_pin_attempts WHERE id_dispositivo=$deviceId")->fetch_assoc()['n'];
$assert($ackCode===200&&($ack['status']??null)==='VALID'&&$attemptsAfter===$attemptsBefore,
    'exact validation UUID retry recovers the same success without another attempt row');
$differentPin=$pin[0].substr($pin,1,4).(string)(((int)$pin[5]+1)%10);
[$usedCode,$usedReply]=$http($validateUrl,['temporary_pin'=>$differentPin,'validation_uuid'=>$uuid4()],$deviceHeaders);
$assert($usedCode===400&&($usedReply['status']??null)==='INVALID_OR_UNAVAILABLE_PIN',
    'a different validation UUID cannot reuse a consumed PIN');

// Complete the direct-issuance path through the canonical PunchEvent endpoint.
$eventUuid=$uuid4();
$punchUrl=$base.'/api/v2/punch-events';
$temporaryPunch=[
    'event_uuid'=>$eventUuid,
    'external_worker_reference'=>$reference,
    'source_timestamp'=>gmdate('Y-m-d\\TH:i:s\\Z'),
    'source_timezone'=>'UTC',
    'capture_method'=>'TEMPORARY_CODE',
    'metadata'=>['request_uuid'=>$requestUuid,'validation_uuid'=>$validationUuid],
];
[$punchCode,$punchReply]=$http($punchUrl,$temporaryPunch,$deviceHeaders);
$linked=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$linked->bind_param('s',$requestUuid);$linked->execute();$linkedRow=$linked->get_result()->fetch_assoc();$linked->close();
$raw=$db->prepare('SELECT event_uuid,id_dispositivo,id_estacion_resuelta,id_personal_resuelto,metadata_json FROM op_rh_v2_marcaciones_crudas WHERE event_uuid=?');
$raw->bind_param('s',$eventUuid);$raw->execute();$rawRow=$raw->get_result()->fetch_assoc();$raw->close();
$assert($punchCode===201&&($punchReply['status']??null)==='ACCEPTED'
    &&$linkedRow['punch_binding_state']==='LINKED'&&$linkedRow['linked_punch_event_uuid']===$eventUuid
    &&$rawRow!==null&&$rawRow['event_uuid']===$eventUuid&&(int)$rawRow['id_dispositivo']===$deviceId
    &&(int)$rawRow['id_estacion_resuelta']===41&&(int)$rawRow['id_personal_resuelto']===$workerId
    &&(json_decode((string)$rawRow['metadata_json'],true)['validation_uuid']??null)===$validationUuid,
    'manager-issued PIN validation links the canonical TEMPORARY_CODE PunchEvent to its exact request and validation UUIDs: '
        .json_encode(['http'=>$punchCode,'response_status'=>$punchReply['status']??null,
            'binding_state'=>$linkedRow['punch_binding_state']??null,
            'event_linked'=>($linkedRow['linked_punch_event_uuid']??null)===$eventUuid,
            'raw_exists'=>$rawRow!==null]));
[$punchReplayCode,$punchReplay]=$http($punchUrl,$temporaryPunch,$deviceHeaders);
$linkedCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE event_uuid='".$db->real_escape_string($eventUuid)."'")->fetch_assoc()['n'];
$assert($punchReplayCode===200&&($punchReplay['status']??null)==='ALREADY_RECEIVED'&&$linkedCount===1,
    'exact temporary PunchEvent retry is idempotent after direct PIN linkage');
$differentEvent=$temporaryPunch;$differentEvent['event_uuid']=$uuid4();
[$reuseCode,$reuseReply]=$http($punchUrl,$differentEvent,$deviceHeaders);
$linkedCountAfterReuse=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo=$deviceId AND JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.request_uuid'))='".$db->real_escape_string($requestUuid)."'")->fetch_assoc()['n'];
$assert($reuseCode===409&&($reuseReply['status']??null)==='TEMPORARY_ACCESS_ALREADY_USED'&&$linkedCountAfterReuse===1,
    'direct PIN authorization cannot be reused for another PunchEvent UUID');

// A wrong PIN for an active PIN-only authorization is recorded by the
// device-scoped limiter, while it cannot mutate the authorization's legacy
// failed-attempt counter or consume the correct PIN.
$secondRequest=$uuid4();
[$secondIssueCode,$secondIssued]=$http($directUrl,['worker_id'=>$workerId,'device_id'=>$deviceId,'reason'=>'FINGERPRINT_INJURY'],[
    'Authorization'=>'Bearer '.$token,'Idempotency-Key'=>$secondRequest,
]);
$secondPin=$secondIssued['temporary_pin']??null;
$assert($secondIssueCode===201&&is_string($secondPin)&&preg_match('/\A[0-9]{6}\z/D',$secondPin)===1,
    'second isolated issuance is independently valid for attempt-guard checks');
$secondWrong=$secondPin[0].substr($secondPin,1,4).(string)(((int)$secondPin[5]+1)%10);
[$wrongCode,$wrongReply]=$http($validateUrl,['temporary_pin'=>$secondWrong,'validation_uuid'=>$uuid4()],$deviceHeaders);
$secondRowStmt=$db->prepare('SELECT status,pin_failed_attempts FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$secondRowStmt->bind_param('s',$secondRequest);$secondRowStmt->execute();$secondAfterWrong=$secondRowStmt->get_result()->fetch_assoc();$secondRowStmt->close();
$failedLedger=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_temporary_access_pin_attempts WHERE id_dispositivo=$deviceId AND outcome='UNAVAILABLE'")->fetch_assoc()['n'];
$assert($wrongCode===400&&($wrongReply['status']??null)==='INVALID_OR_UNAVAILABLE_PIN'
    &&$secondAfterWrong['status']==='AUTHORIZED'&&(int)$secondAfterWrong['pin_failed_attempts']===0&&$failedLedger>=1,
    'wrong PIN is generic and rate-ledgered without changing the selected V1.1 authorization counter');
[$secondValidCode,$secondValid]=$http($validateUrl,['temporary_pin'=>$secondPin,'validation_uuid'=>$uuid4()],$deviceHeaders);
$assert($secondValidCode===200&&($secondValid['status']??null)==='VALID',
    'one incorrect PIN does not prevent subsequent correct validation');

$ledgerBeforeInvalidContext=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_temporary_access_pin_attempts WHERE id_dispositivo=$deviceId")->fetch_assoc()['n'];
[$extraFieldCode]=$http($validateUrl,['temporary_pin'=>$secondPin,'validation_uuid'=>$uuid4(),'id_estacion'=>42],$deviceHeaders);
$otherDeviceHeaders=$deviceHeaders;$otherDeviceHeaders['X-Device-Id']='SYNTH_F05';
[$otherDeviceCode]=$http($validateUrl,['temporary_pin'=>$secondPin,'validation_uuid'=>$uuid4()],$otherDeviceHeaders);
$ledgerAfterInvalidContext=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_temporary_access_pin_attempts WHERE id_dispositivo=$deviceId")->fetch_assoc()['n'];
$assert($extraFieldCode===400&&$otherDeviceCode===401&&$ledgerAfterInvalidContext===$ledgerBeforeInvalidContext,
    'station cannot be supplied in PIN-only body and another device identity is rejected without attempt writes');

// Independently prove that the JSON/device path preserves leading zeroes.
$zeroPin='004207';$zeroUuid=$uuid4();$zeroRequest=$uuid4();$zeroHash=password_hash($zeroPin,PASSWORD_BCRYPT);
$zeroMac=TemporaryAccessPinIssuanceV11::digest($lookup['keys'][$lookup['active']],$deviceId,41,$zeroPin);
$zero=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal(request_uuid,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,requested_at_utc,request_expires_at_utc,authorized_by_user_id,authorized_at_utc,pin_hash,pin_expires_at_utc,pin_failed_attempts,request_origin,pin_lookup_key_id,pin_lookup_hmac,punch_binding_state,linked_punch_event_uuid) VALUES(?,?,41,?,?,'FIXTURE','AUTHORIZED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 30 MINUTE,9003,UTC_TIMESTAMP(6),?,UTC_TIMESTAMP(6)+INTERVAL 15 MINUTE,0,'MANAGER_DIRECT',?,?, 'LEGACY_REVIEW',NULL)");
$zeroKeyId=$lookup['active'];
$zero->bind_param('sisisss',$zeroRequest,$deviceId,$reference,$workerId,$zeroHash,$zeroKeyId,$zeroMac);
$zero->execute();$zero->close();
[$zeroCode,$zeroReply]=$http($validateUrl,['temporary_pin'=>$zeroPin,'validation_uuid'=>$zeroUuid],$deviceHeaders);
$assert($zeroCode===200&&($zeroReply['status']??null)==='VALID'&&($zeroReply['request_uuid']??null)===$zeroRequest,
    'PIN-only HTTP validation preserves and verifies leading zeroes');

$expiredRequest=$uuid4();$expiredPin='839104';$expiredHash=password_hash($expiredPin,PASSWORD_BCRYPT);
$expiredMac=TemporaryAccessPinIssuanceV11::digest($lookup['keys'][$lookup['active']],$deviceId,41,$expiredPin);
$expired=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal(request_uuid,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,requested_at_utc,request_expires_at_utc,authorized_by_user_id,authorized_at_utc,pin_hash,pin_expires_at_utc,pin_failed_attempts,request_origin,pin_lookup_key_id,pin_lookup_hmac,punch_binding_state,linked_punch_event_uuid) VALUES(?,?,41,?,?,'FIXTURE','AUTHORIZED',UTC_TIMESTAMP(6)-INTERVAL 20 MINUTE,UTC_TIMESTAMP(6)-INTERVAL 5 MINUTE,9003,UTC_TIMESTAMP(6)-INTERVAL 20 MINUTE,?,UTC_TIMESTAMP(6)-INTERVAL 1 SECOND,0,'MANAGER_DIRECT',?,?, 'LEGACY_REVIEW',NULL)");
$expiredKeyId=$lookup['active'];
$expired->bind_param('sisisss',$expiredRequest,$deviceId,$reference,$workerId,$expiredHash,$expiredKeyId,$expiredMac);
$expired->execute();$expired->close();
[$expiredCode,$expiredReply]=$http($validateUrl,['temporary_pin'=>$expiredPin,'validation_uuid'=>$uuid4()],$deviceHeaders);
$expiredState=$db->prepare('SELECT status,pin_expires_at_utc FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$expiredState->bind_param('s',$expiredRequest);$expiredState->execute();$expiredRow=$expiredState->get_result()->fetch_assoc();$expiredState->close();
$assert($expiredCode===400&&($expiredReply['status']??null)==='INVALID_OR_UNAVAILABLE_PIN'
    &&$expiredRow['status']==='AUTHORIZED'&&strtotime((string)$expiredRow['pin_expires_at_utc'].' UTC')<time(),
    'expired UTC authorization is not accepted through PIN-only validation');

echo "DIRECT_PIN_VALIDATION_ASSERTIONS_PASS=$checks\n";
$db->close();

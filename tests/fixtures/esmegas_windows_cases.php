<?php

declare(strict_types=1);

$headers = ['HTTP_X_DEVICE_ID'=>(string) $id,'HTTP_X_CREDENTIAL_KEY'=>$data['credential_key'],
    'HTTP_AUTHORIZATION'=>'Bearer ' . $data['device_secret']];
$callHttp = static fn(string $method, string $path, ?array $body = null, array $additional = []): array =>
    $http($method, $path, $body, $additional + $headers);
$checkHttp = static function (array $reply, int $expected, string $label, bool $extra = true) use ($check): void {
    $check($reply[0] === $expected && $extra, $label . ' [' . $reply[0] . ' ' . ($reply[1]['status'] ?? '-') . ']');
};
$uuid = static fn(): string => AdminPinV2Policy::uuidV4();
$context = $callHttp('GET','/devices/context');
$checkHttp($context,200,'Windows numeric Device Auth context',($context[1]['device_uuid'] ?? '') === $data['device_uuid']
    && ($context[1]['id_estacion'] ?? null) === 6);
$generation = 'windows-232-fixture';
$gen = ['device_uuid'=>$data['device_uuid'],'device_generation'=>$generation];
$checkHttp($callHttp('POST','/devices/generations',$gen),201,'Windows generation registration');
$checkHttp($callHttp('POST','/devices/generations',$gen),200,'generation retry');

$db->query("INSERT INTO op_rh_personal VALUES (101,1,6,101,'Synthetic worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version
    (worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES (101,601,'2020-01-01',UTC_TIMESTAMP(6))");
$db->query('CREATE TABLE op_rh_puestos (id INT PRIMARY KEY, puesto VARCHAR(50)) ENGINE=InnoDB');
$db->query('CREATE TABLE op_rh_personal_acceso (id INT AUTO_INCREMENT PRIMARY KEY,id_personal INT,huella TEXT,pin INT) ENGINE=InnoDB');
$db->query("INSERT INTO op_rh_personal_acceso (id_personal,huella,pin) VALUES (101,'',0)");
$sync = ['request_id'=>$uuid()];
$synced = $callHttp('POST','/devices/station/identities/synchronize',$sync);
$checkHttp($synced,200,'identity synchronization',($synced[1]['data']['created'] ?? null) === 1);
$checkHttp($callHttp('POST','/devices/station/identities/synchronize',$sync),200,'identity sync retry');
$db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias (id_localidad,timezone_iana,valido_desde) VALUES (601,'America/Mexico_City','2020-01-01')");
$roster = $callHttp('GET','/devices/station/biometric-roster');
$ref = $roster[1]['workers'][0]['external_worker_reference'] ?? '';
$checkHttp($roster,200,'autonomous roster without human JWT',$ref !== '');

$db->query("CREATE TABLE modulos_dpto_operativo (id INT PRIMARY KEY, clave VARCHAR(80), activo INT)");
$db->query("CREATE TABLE modulos_usuarios_do (id INT PRIMARY KEY,id_modulo INT,id_usuario INT,leer INT,editar INT)");
$db->query("CREATE TABLE modulos_puestos_do (id INT PRIMARY KEY,id_modulo INT,id_puesto INT,leer INT,editar INT)");
$db->query("CREATE TABLE modulos_sub_dpto_operativo (id INT PRIMARY KEY,id_modulo INT,clave VARCHAR(80),activo INT)");
$db->query("CREATE TABLE modulos_sub_puestos_do (id INT PRIMARY KEY,id_sub_modulo INT,id_puesto INT)");
$db->query("CREATE TABLE modulos_sub_usuarios_do (id INT PRIMARY KEY,id_sub_modulo INT,id_usuario INT)");
$db->query("CREATE TABLE tb_modulos_config (modulo_key VARCHAR(80), activo INT, tipo VARCHAR(45),
    tipo_departamento VARCHAR(45), allow_all INT, estaciones_soportadas TEXT)");
$db->query("INSERT INTO modulos_dpto_operativo VALUES (1,'recursos-humanos',1)");
$db->query("INSERT INTO modulos_puestos_do VALUES (1,1,6,1,1)");
$db->query("INSERT INTO modulos_sub_dpto_operativo VALUES (1,1,'checador',1)");
$db->query("INSERT INTO modulos_sub_puestos_do VALUES (1,1,6)");
$db->query("INSERT INTO tb_modulos_config VALUES ('checador',1,'stations_only','puestos',0,'[6]')");
$db->query("INSERT INTO op_rh_v2_permission_grants (permission_key,principal_type,principal_id,active,granted,reason,source_task)
    VALUES ('checador.dispositivos.biometria.administrar','POSITION',6,1,1,'Fixture','TEST')");

$credentialId = (int) $db->query("SELECT id FROM op_rh_v2_dispositivo_credenciales WHERE estado='ACTIVE'")->fetch_row()[0];
$pin = '012345';
$hash = password_hash(AdminPinV2Policy::verifier($pin,$adminSecret), PASSWORD_DEFAULT);
$authorization = $uuid();
$stmt = $db->prepare("INSERT INTO op_rh_v2_admin_pin (authorization_uuid,device_id,credential_id,station_id,locality_id,
    actor_user_id,pin_hash,state,issued_at_utc,expires_at_utc) VALUES (?,?,?,6,601,81,?,'PENDING',
    UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 15 MINUTE))");
$stmt->bind_param('siis',$authorization,$id,$credentialId,$hash); $stmt->execute(); $stmt->close();
$admin = $callHttp('POST','/devices/station/admin-sessions/redeem',['pin'=>$pin,'request_id'=>$uuid()]);
$checkHttp($admin,201,'administrative PIN redemption');
$check((int) $db->query('SELECT COUNT(*) FROM op_rh_v2_admin_session WHERE TIMESTAMPDIFF(MICROSECOND,created_at_utc,expires_at_utc)=300000000 AND last_activity_at_utc=created_at_utc')->fetch_row()[0] === 1, 'new session timestamps use exactly the same start instant');
$session = ['HTTP_X_ADMINISTRATIVE_SESSION'=>$admin[1]['data']['session_secret'] ?? 'unavailable'];
$checkHttp($callHttp('POST','/devices/station/admin-sessions/validate',[],$session),200,'administrative session validate');
$workers = '/devices/station/admin-workers';
$checkHttp($callHttp('GET',$workers,null,$session),200,'administrative workers');
$workerRoute = $workers . '/' . rawurlencode($ref ?: 'missing');
$biometric = $callHttp('GET',$workerRoute . '/biometric-status',null,$session);
$checkHttp($biometric,200,'administrative biometric status',($biometric[1]['data']['biometric_status'] ?? '') === 'NOT_ENROLLED');
$enroll = ['request_id'=>$uuid(),'operation'=>'CREATE','expected_revision'=>$biometric[1]['data']['revision'] ?? '',
    'template_format'=>'ZKTECO_10_BASE64','template_base64'=>base64_encode('synthetic template bytes')];
$enrollRoute = $workerRoute . '/biometric-enrollments';
$new = $callHttp('POST',$enrollRoute,$enroll,$session);
$checkHttp($new,201,'biometric CREATE');
$checkHttp($callHttp('POST',$enrollRoute,$enroll,$session),201,'biometric CREATE exact replay');
$replace = ['request_id'=>$uuid(),'operation'=>'REPLACE','template_base64'=>base64_encode('different synthetic bytes')] + $enroll;
$checkHttp($callHttp('POST',$enrollRoute,$replace,$session),409,'biometric REPLACE rejects stale revision');
$replace['request_id'] = $uuid();
$replace['expected_revision'] = $new[1]['data']['revision'] ?? '';
$checkHttp($callHttp('POST',$enrollRoute,$replace,$session),200,'biometric REPLACE with current revision');
$checkHttp($callHttp('POST','/devices/station/admin-sessions/close',['request_id'=>$uuid()],$session),200,'administrative session close');
$checkHttp($callHttp('POST','/devices/station/admin-sessions/validate',[],$session),401,'closed administrative session denied');

$local = static fn(): string => (new DateTimeImmutable('now',new DateTimeZone('America/Mexico_City')))->format('Y-m-d H:i:s');
$punch = ['id_dispositivo'=>$id,'event_uuid'=>$uuid(),'external_worker_reference'=>$ref,'capture_method'=>'BIOMETRIC',
    'source_timestamp'=>$local(),'source_timezone'=>'America/Mexico_City','device_generation'=>$generation,'device_sequence'=>1];
$checkHttp($callHttp('POST','/punch-events',$punch),201,'exact Windows biometric PunchEvent');
$checkHttp($callHttp('POST','/punch-events',$punch),200,'exact Windows PunchEvent retry');
$checkHttp($callHttp('GET','/device/workers/' . rawurlencode($ref ?: 'missing') . '/entry-window'),200,'Gatekeeper entry-window');

$temporaryPin = '123456';
$temporaryUuid = $uuid();
$validationUuid = $uuid();
$temporaryHash = password_hash($temporaryPin, PASSWORD_BCRYPT);
$lookup = TemporaryAccessPinIssuanceV11::digest($fixtureKey('lookup'),$id,6,$temporaryPin);
$stmt = $db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal
    (request_uuid,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,
     requested_at_utc,request_expires_at_utc,authorized_by_user_id,authorized_at_utc,pin_hash,pin_expires_at_utc,
     pin_failed_attempts,request_origin,pin_lookup_key_id,pin_lookup_hmac,punch_binding_state)
    VALUES (?,?,6,?,101,'FIXTURE','AUTHORIZED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 30 MINUTE,
    81,UTC_TIMESTAMP(6),?,UTC_TIMESTAMP(6)+INTERVAL 15 MINUTE,0,'MANAGER_DIRECT','fixture',?,'LEGACY_REVIEW')");
$stmt->bind_param('sisss',$temporaryUuid,$id,$ref,$temporaryHash,$lookup); $stmt->execute(); $stmt->close();
require_once $root . '/modelo/v2/shift/WorkplaceCoverageService.php';
putenv('CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED=1');
$db->begin_transaction();
try {
    $ready = (new WorkplaceCoverageService($db))->allowsTemporaryAccessValidationAtDevice(101, $id);
    $check($ready, 'PIN-only fixture coverage resolves to Esmegas');
} catch (Throwable $e) {
    $check(false, 'PIN-only fixture coverage: ' . $e->getMessage());
} finally {
    $db->rollback();
    putenv('CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED');
}
$validation = $callHttp('POST','/temporary-access/validate',['temporary_pin'=>$temporaryPin,'validation_uuid'=>$validationUuid]);
$checkHttp($validation,200,'Windows PIN-only validation');
$temporaryPunch = ['event_uuid'=>$uuid(),'device_sequence'=>2,'capture_method'=>'TEMPORARY_CODE','source_timestamp'=>$local()] + $punch;
$checkHttp($callHttp('POST','/punch-events',$temporaryPunch),400,'temporary PunchEvent requires correlation metadata');
$temporaryPunch['metadata'] = ['request_uuid'=>$temporaryUuid,'validation_uuid'=>$validationUuid];
$checkHttp($callHttp('POST','/punch-events',$temporaryPunch),201,'Windows temporary PunchEvent with correlation metadata');
$heartbeat = ['device_generation'=>$generation,'telemetry_sequence'=>1,'observation_timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),
    'clock_status'=>'SYNCED'];
$checkHttp($callHttp('POST','/devices/telemetry',$heartbeat),201,'Windows telemetry');
$checkHttp($callHttp('POST','/devices/telemetry',$heartbeat),200,'Windows telemetry retry');

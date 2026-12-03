<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
$socket = getenv('TAMB_TEST_SOCKET');
$urlA = getenv('TAMB_TEST_URL_A');
$urlB = getenv('TAMB_TEST_URL_B');
$validateUrl = getenv('TAMB_VALIDATE_URL');
$requestUrl = getenv('TAMB_REQUEST_URL');
if (PHP_SAPI !== 'cli' || !is_string($socket)
    || !preg_match('~\A/tmp/checador-batch-validation-[A-Za-z0-9]+/mysql\.sock\z~D', $socket)
    || is_link($socket) || $urlA !== 'http://127.0.0.1:18095/api/v2/punch-events'
    || $urlB !== 'http://127.0.0.1:18096/api/v2/punch-events'
    || $validateUrl !== 'http://127.0.0.1:18095/api/v2/temporary-access/validate'
    || $requestUrl !== 'http://127.0.0.1:18095/api/v2/temporary-access/requests') {
    throw new RuntimeException('TEMP_ACCESS_TEST_ISOLATION_GUARD');
}
$root = realpath(dirname($socket));
if ($root === false || $root !== dirname($socket) || fileowner($root) !== posix_geteuid()
    || (fileperms($root) & 0077) !== 0 || filetype($socket) !== 'socket'
    || fileowner($socket) !== posix_geteuid()) throw new RuntimeException('TEMP_ACCESS_TEST_ROOT_GUARD');

$db = new mysqli('localhost', 'root', '', 'checador_tempaccess_binding', 0, $socket);
$db->set_charset('utf8mb4');
$identity = $db->query('SELECT DATABASE() db,@@datadir datadir,@@socket socket,@@port port,@@pid_file pid_file')->fetch_assoc();
$serverPid = (int)trim((string)file_get_contents((string)$identity['pid_file']));
$serverCmd = str_replace("\0", ' ', (string)file_get_contents('/proc/'.$serverPid.'/cmdline'));
if ($identity['db'] !== 'checador_tempaccess_binding' || realpath((string)$identity['datadir']) !== $root.'/data'
    || $identity['socket'] !== $socket || (int)$identity['port'] !== 0
    || !str_contains($serverCmd, $root.'/data') || !str_contains($serverCmd, $socket)
    || !str_contains($serverCmd, '--skip-networking')) throw new RuntimeException('TEMP_ACCESS_TEST_DATABASE_IDENTITY');

$passes = 0;
$assert = static function (bool $condition, string $message) use (&$passes): void {
    if (!$condition) throw new RuntimeException('ASSERTION_FAILED: '.$message);
    $passes++;
    echo "PASS: $message\n";
};
$legacyRows = $db->query("SELECT id,request_uuid,successful_validation_uuid,status,punch_binding_state,linked_punch_event_uuid
    FROM op_rh_v2_solicitudes_acceso_temporal WHERE id IN (9901,9902,9903) ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$assert(count($legacyRows)===3
    && array_column($legacyRows,'status')===['PENDING','AUTHORIZED','USED']
    && $legacyRows[2]['successful_validation_uuid']==='LEGACY-USED-VALIDATION'
    && count(array_filter($legacyRows,static fn($r)=>$r['punch_binding_state']==='LEGACY_REVIEW'
        && $r['linked_punch_event_uuid']===null))===3,
    'upgrade preserves old authorization rows and defaults all pre-migration states to LEGACY_REVIEW');
$schemaProbe = $db->query("SELECT COUNT(*) AS n FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA='checador_tempaccess_binding' AND TABLE_NAME='op_rh_v2_solicitudes_acceso_temporal'
      AND ((COLUMN_NAME='punch_binding_state' AND COLUMN_TYPE=\"enum('LEGACY_REVIEW','PENDING','LINKED')\")
        OR (COLUMN_NAME='linked_punch_event_uuid' AND CHARACTER_MAXIMUM_LENGTH=64
            AND COLLATION_NAME='utf8mb4_unicode_ci'))")->fetch_assoc();
$uniqueProbe = $db->query("SELECT COUNT(*) AS n FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA='checador_tempaccess_binding' AND TABLE_NAME='op_rh_v2_solicitudes_acceso_temporal'
      AND INDEX_NAME='idx_successful_validation' AND NON_UNIQUE=0 AND COLUMN_NAME='successful_validation_uuid'")->fetch_assoc();
$assert((int)$schemaProbe['n']===2 && (int)$uniqueProbe['n']===1,
    'migration installs exact two columns and reuses the existing UNIQUE validation index');
$cleanDb = new mysqli('localhost','root','','checador_tempaccess_clean',0,$socket);
$cleanColumns=(int)$cleanDb->query("SELECT COUNT(*) n FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA='checador_tempaccess_clean' AND TABLE_NAME='op_rh_v2_solicitudes_acceso_temporal'
      AND COLUMN_NAME IN ('punch_binding_state','linked_punch_event_uuid')")->fetch_assoc()['n'];
$cleanDb->close();
$assert($cleanColumns===2,'clean installation applies base schema followed by the additive binding migration');

// An older application statement that omits new columns remains valid; its
// default is deliberately conservative and never unlocks a historical USED row.
$oldRequest='OLD-APPLICATION-COMPATIBILITY';
$oldStmt=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal
    (request_uuid,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,
     reason,status,requested_at_utc,request_expires_at_utc)
    VALUES (?,9904,9904,'old-app',9904,'FIXTURE','PENDING',UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 MINUTE)");
$oldStmt->bind_param('s',$oldRequest); $oldStmt->execute(); $oldStmt->close();
$oldValidation='OLD-APP-VALIDATION';
$oldStmt=$db->prepare("UPDATE op_rh_v2_solicitudes_acceso_temporal
    SET status='USED',successful_validation_uuid=?,used_at_utc=UTC_TIMESTAMP()
    WHERE request_uuid=? AND status='PENDING'");
$oldStmt->bind_param('ss',$oldValidation,$oldRequest); $oldStmt->execute(); $oldCompatible=$oldStmt->affected_rows===1; $oldStmt->close();
$oldState=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$oldState->bind_param('s',$oldRequest); $oldState->execute(); $oldRow=$oldState->get_result()->fetch_assoc(); $oldState->close();
$assert($oldCompatible && $oldRow['punch_binding_state']==='LEGACY_REVIEW'
    && $oldRow['linked_punch_event_uuid']===null,
    'previous application INSERT/UPDATE statements remain compatible and default safely to LEGACY_REVIEW');

$uuid4 = static function (): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
};
$http = static function (string $url, array $body, ?array $device = null): array {
    $headers = "Content-Type: application/json\r\n";
    if ($device !== null) $headers .= 'X-Device-Id: '.$device['uuid']."\r\nX-Credential-Key: ".$device['key']."\r\nAuthorization: Bearer ".$device['secret']."\r\n";
    $context = stream_context_create(['http'=>[
        'method'=>'POST','header'=>$headers,'content'=>json_encode($body, JSON_THROW_ON_ERROR),
        'ignore_errors'=>true,'timeout'=>15
    ]]);
    $content = file_get_contents($url, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) if (preg_match('~^HTTP/\S+\s+(\d+)~', $header, $m)) $status = (int)$m[1];
    return [$status, json_decode((string)$content, true) ?: []];
};
$rawCount = static function () use ($db): int {
    return (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas')->fetch_assoc()['n'];
};
$device = static function (int $id, string $uuid, int $station, string $reference, int $workerId) use ($db): array {
    $secret = bin2hex(random_bytes(24));
    $key = 'TAMB-KEY-'.$id;
    $stmt = $db->prepare('INSERT INTO op_rh_v2_dispositivos(id,uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES(?,?,?,"Synthetic TAccess","UTC",1)');
    $stmt->bind_param('isi', $id, $uuid, $station); $stmt->execute(); $stmt->close();
    $hash = password_hash($secret, PASSWORD_BCRYPT);
    $now = gmdate('Y-m-d H:i:s');
    $stmt = $db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01 00:00:00',NULL,'ACTIVE',?)");
    $stmt->bind_param('isss', $id, $key, $hash, $now); $stmt->execute(); $stmt->close();
    $stmt = $db->prepare('INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES(?,?,?,"2020-01-01 00:00:00",NULL,1)');
    $stmt->bind_param('isi', $id, $reference, $workerId); $stmt->execute(); $stmt->close();
    return ['id'=>$id,'uuid'=>$uuid,'station'=>$station,'reference'=>$reference,'worker'=>$workerId,'key'=>$key,'secret'=>$secret];
};
$createRequest = static function (array $device, string $requestUuid, ?string $reference = null, string $reason = 'FINGERPRINT_NOT_RECOGNIZED') use ($http, $requestUrl): array {
    return $http($requestUrl, ['request_uuid'=>$requestUuid,'external_worker_reference'=>$reference ?? $device['reference'],'reason'=>$reason], $device);
};
$authorizeFixture = static function (string $requestUuid, string $pin) use ($db): void {
    $hash = password_hash($pin, PASSWORD_BCRYPT);
    $stmt = $db->prepare("UPDATE op_rh_v2_solicitudes_acceso_temporal SET status='AUTHORIZED',pin_hash=?,pin_failed_attempts=0,authorized_at_utc=UTC_TIMESTAMP(),pin_expires_at_utc=UTC_TIMESTAMP()+INTERVAL 15 MINUTE WHERE request_uuid=? AND status='PENDING'");
    $stmt->bind_param('ss', $hash, $requestUuid); $stmt->execute();
    if ($stmt->affected_rows !== 1) throw new RuntimeException('SYNTHETIC_AUTHORIZATION_FIXTURE_FAILED');
    $stmt->close();
};
$validatePin = static function (array $device, string $reference, string $pin, string $validationUuid) use ($http, $validateUrl): array {
    return $http($validateUrl, ['external_worker_reference'=>$reference,'temporary_pin'=>$pin,'validation_uuid'=>$validationUuid], $device);
};
$tempPunch = static function (string $eventUuid, string $requestUuid, string $validationUuid, string $reference, array $extraMetadata = []): array {
    return ['event_uuid'=>$eventUuid,'external_worker_reference'=>$reference,
        'source_timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),'source_timezone'=>'UTC','capture_method'=>'TEMPORARY_CODE',
        'metadata'=>array_merge(['request_uuid'=>$requestUuid,'validation_uuid'=>$validationUuid],$extraMetadata)];
};

// Synthetic physical stations map one-to-one to canonical localities in this fixture.
foreach ([501,502] as $station) {
    $stmt=$db->prepare('INSERT INTO tb_estaciones(id,numlista,nombre,estatus) VALUES(?,?,?,0)');
    $name='Synthetic '.$station; $stmt->bind_param('iis',$station,$station,$name); $stmt->execute(); $stmt->close();
    $stmt=$db->prepare('INSERT INTO op_rh_localidades(id,numlista,localidad,recuperacion_vapores) VALUES(?,?,?,"0")');
    $locality='Synthetic '.$station; $stmt->bind_param('iis',$station,$station,$locality); $stmt->execute(); $stmt->close();
}
foreach ([[9001,901,501,'worker-a'],[9002,902,501,'worker-b'],[9003,903,502,'worker-c']] as [$id,$employee,$station,$name]) {
    $stmt=$db->prepare('INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(?,?,?,?,1)');
    $stmt->bind_param('iiis',$id,$employee,$station,$name); $stmt->execute(); $stmt->close();
}
$deviceA=$device(1,'TAMB-DEVICE-A',501,'worker-a',9001);
$deviceB=$device(2,'TAMB-DEVICE-B',502,'worker-c',9003);
$deviceSameStation=$device(3,'TAMB-DEVICE-C',501,'worker-a',9001);
$deviceOtherWorker=$device(4,'TAMB-DEVICE-D',501,'worker-b',9002);
$level2=new Level2ServerService();
foreach ([$deviceA,$deviceB,$deviceSameStation,$deviceOtherWorker] as $fixtureDevice) {
    $registered=$level2->registrarAsignacionEstacion($db,$fixtureDevice['id'],$fixtureDevice['station'],'2020-01-01 00:00:00');
    if (empty($registered['success'])) throw new RuntimeException('SYNTHETIC_DEVICE_STATION_ASSIGNMENT_FAILED');
}
$generation='TAMB-GENERATION-A';
$stmt=$db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES(?,?,?,'ACTIVE',UTC_TIMESTAMP())");
$stmt->bind_param('iss',$deviceA['id'],$deviceA['uuid'],$generation); $stmt->execute(); $stmt->close();
$stmt=$db->prepare('INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES(1,"worker-b",9002,"2020-01-01 00:00:00",NULL,1)');
$stmt->execute(); $stmt->close();

// Historical USED authorizations are never treated as fresh capacity. The
// sole permitted legacy path is a byte/context-identical retry of an event
// that was already persisted before the schema cutover.
$legacyNoPunchRequest=$uuid4(); $legacyNoPunchValidation=$uuid4();
$legacyInsert=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal
    (request_uuid,successful_validation_uuid,id_dispositivo,id_estacion,referencia_externa_personal,
     id_personal_resuelto,reason,status,requested_at_utc,request_expires_at_utc,used_at_utc)
    VALUES(?,?,1,501,'worker-a',9001,'FIXTURE','USED',UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 MINUTE,UTC_TIMESTAMP())");
$legacyInsert->bind_param('ss',$legacyNoPunchRequest,$legacyNoPunchValidation); $legacyInsert->execute(); $legacyInsert->close();
$legacyNoPunchBody=['event_uuid'=>'TAMB-LEGACY-NO-PUNCH','external_worker_reference'=>'worker-a',
    'source_timestamp'=>gmdate('Y-m-d\\TH:i:s\\Z'),'source_timezone'=>'UTC','capture_method'=>'TEMPORARY_CODE',
    'metadata'=>['request_uuid'=>$legacyNoPunchRequest,'validation_uuid'=>$legacyNoPunchValidation]];
$legacyRawBefore=$rawCount();
[$legacyNoPunchStatus]=$http($urlA,$legacyNoPunchBody,$deviceA);
$legacyNoPunchState=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$legacyNoPunchState->bind_param('s',$legacyNoPunchRequest); $legacyNoPunchState->execute();
$legacyNoPunchRow=$legacyNoPunchState->get_result()->fetch_assoc(); $legacyNoPunchState->close();
$assert($legacyNoPunchStatus===403 && $rawCount()===$legacyRawBefore
    && $legacyNoPunchRow['punch_binding_state']==='LEGACY_REVIEW' && $legacyNoPunchRow['linked_punch_event_uuid']===null,
    'historical USED authorization without a matching punch remains LEGACY_REVIEW and cannot create a new event');

$legacyBoundRequest=$uuid4(); $legacyBoundValidation=$uuid4(); $legacyBoundEvent='TAMB-LEGACY-BOUND';
$legacyTimestamp='2026-11-30T12:00:00Z'; $legacyOccurred='2026-11-30 12:00:00';
$legacyMeta=json_encode(['request_uuid'=>$legacyBoundRequest,'validation_uuid'=>$legacyBoundValidation],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
$legacyInsert=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal
    (request_uuid,successful_validation_uuid,id_dispositivo,id_estacion,referencia_externa_personal,
     id_personal_resuelto,reason,status,requested_at_utc,request_expires_at_utc,used_at_utc)
    VALUES(?,?,1,501,'worker-a',9001,'FIXTURE','USED',UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 MINUTE,UTC_TIMESTAMP())");
$legacyInsert->bind_param('ss',$legacyBoundRequest,$legacyBoundValidation); $legacyInsert->execute(); $legacyInsert->close();
$legacyRaw=$db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas
    (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,
     source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,
     ocurrido_at_utc,recibido_at_utc,metodo_captura,processing_status,validation_flags,metadata_json)
    VALUES(?,1,501,'worker-a',9001,?,'UTC','UTC',0,?,UTC_TIMESTAMP(),'TEMPORARY_CODE','RECEIVED','[]',?)");
$legacyRaw->bind_param('ssss',$legacyBoundEvent,$legacyTimestamp,$legacyOccurred,$legacyMeta);
$legacyRaw->execute(); $legacyRaw->close();
$legacyRetryBody=['event_uuid'=>$legacyBoundEvent,'external_worker_reference'=>'worker-a',
    'source_timestamp'=>$legacyTimestamp,'source_timezone'=>'UTC','capture_method'=>'TEMPORARY_CODE',
    'metadata'=>['request_uuid'=>$legacyBoundRequest,'validation_uuid'=>$legacyBoundValidation]];
$legacyRawBefore=$rawCount();
[$legacyReplayStatus,$legacyReplayReply]=$http($urlA,$legacyRetryBody,$deviceA);
$legacyBoundState=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$legacyBoundState->bind_param('s',$legacyBoundRequest); $legacyBoundState->execute();
$legacyBoundRow=$legacyBoundState->get_result()->fetch_assoc(); $legacyBoundState->close();
$assert($legacyReplayStatus===200 && ($legacyReplayReply['status']??null)==='ALREADY_RECEIVED'
    && $rawCount()===$legacyRawBefore && $legacyBoundRow['punch_binding_state']==='LEGACY_REVIEW'
    && $legacyBoundRow['linked_punch_event_uuid']===null,
    'exact historical event retry is idempotent without changing LEGACY_REVIEW history');

// Request UUID: exact retry succeeds; payload/context reuse is rejected.
$request1=$uuid4();
[$status,$response]=$createRequest($deviceA,$request1);
$assert($status===201 && ($response['request_status']??null)==='PENDING',
    'real HTTP request creation: '.json_encode(['http'=>$status,'response'=>$response]));
[$status,$response]=$createRequest($deviceA,$request1);
$assert($status===201 && ($response['request_status']??null)==='PENDING' && (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid='".$db->real_escape_string($request1)."'")->fetch_assoc()['n']===1,
    'same request_uuid and identical context is idempotent: '.json_encode(['http'=>$status,'response'=>$response]));
[$status]=$createRequest($deviceA,$request1,null,'DIFFERENT_REASON');
$assert($status===409,'same request_uuid with incompatible content is rejected');
[$status]=$createRequest($deviceA,$request1,'worker-b');
$assert($status===409,'same request_uuid with different worker is rejected');
[$status]=$createRequest($deviceSameStation,$request1);
$assert($status===409,'same request_uuid with different device is rejected');
[$status]=$createRequest($deviceB,$request1);
$assert($status===409,'same request_uuid with different station is rejected');

$pin1='074215'; $authorizeFixture($request1,$pin1); $validation1=$uuid4();
[$status,$validation]=$validatePin($deviceA,'worker-a',$pin1,$validation1);
$assert($status===200 && ($validation['status']??null)==='VALID' && ($validation['request_uuid']??null)===$request1,
    'real HTTP PIN validation consumes authorization: '.json_encode(['http'=>$status,'response'=>$validation]));
$stateStmt=$db->prepare('SELECT status,punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$stateStmt->bind_param('s',$request1); $stateStmt->execute(); $afterValidation=$stateStmt->get_result()->fetch_assoc(); $stateStmt->close();
$assert($afterValidation['status']==='USED' && $afterValidation['punch_binding_state']==='PENDING'
    && $afterValidation['linked_punch_event_uuid']===null,
    'new successful validation consumes the PIN and creates PENDING binding atomically');
[$status,$ack]=$validatePin($deviceA,'worker-a',$pin1,$validation1);
$stateStmt=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$stateStmt->bind_param('s',$request1); $stateStmt->execute(); $afterValidationAck=$stateStmt->get_result()->fetch_assoc(); $stateStmt->close();
$assert($status===200 && ($ack['status']??null)==='VALID' && $afterValidationAck['punch_binding_state']==='PENDING'
    && $afterValidationAck['linked_punch_event_uuid']===null,
    'same validation_uuid recovers a lost ACK without resetting the PENDING binding');

$base=$rawCount();
$sidecarCount=static fn(): int => (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_nivel2_metadata')->fetch_assoc()['n'];
$baseSidecars=$sidecarCount();
$ordinaryBiometric=['event_uuid'=>'TAMB-BIOMETRIC-METADATA-OK','external_worker_reference'=>'worker-a',
    'source_timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC',
    'metadata'=>['firmware'=>'synthetic-v1','sensor'=>['state'=>'ready']]];
[$status,$ordinaryReply]=$http($urlA,$ordinaryBiometric,$deviceA);
$assert($status===201 && ($ordinaryReply['status']??null)==='ACCEPTED'
    && $rawCount()===$base+1 && $sidecarCount()===$baseSidecars,
    'legitimate BIOMETRIC with technical nested metadata remains accepted');
$ordinaryPersisted=$db->prepare('SELECT metadata_json FROM op_rh_v2_marcaciones_crudas WHERE event_uuid=?');
$ordinaryPersisted->bind_param('s',$ordinaryBiometric['event_uuid']); $ordinaryPersisted->execute();
$ordinaryMetadata=json_decode((string)($ordinaryPersisted->get_result()->fetch_assoc()['metadata_json']??''),true);
$ordinaryPersisted->close();
$assert(($ordinaryMetadata['firmware']??null)==='synthetic-v1'
    && ($ordinaryMetadata['sensor']['state']??null)==='ready','legitimate BIOMETRIC metadata is preserved without rewriting');
[$status]=$http($urlA,$ordinaryBiometric,$deviceA);
$assert($status===200 && $rawCount()===$base+1,'legitimate BIOMETRIC event_uuid retry remains idempotent');
$base=$rawCount();
$baseSidecars=$sidecarCount();
$meta=['request_uuid'=>$request1,'validation_uuid'=>$validation1];
foreach ([['unknown-request',$uuid4(),$validation1,'worker-a',$deviceA],['unknown-validation',$request1,$uuid4(),'worker-a',$deviceA],['wrong-worker',$request1,$validation1,'worker-b',$deviceOtherWorker],['wrong-device',$request1,$validation1,'worker-a',$deviceSameStation],['wrong-station',$request1,$validation1,'worker-c',$deviceB]] as [$label,$req,$val,$ref,$dev]) {
    [$status]=$http($urlA,$tempPunch('TAMB-DENY-'.$label,$req,$val,$ref),$dev);
    $assert($status===403,'temporary punch rejected for '.$label);
}
$assert($rawCount()===$base,'all invalid temporary-punch attempts leave raw punches unchanged');
foreach ([
    ['biometric-temporary-correlation', ['request_uuid'=>$request1,'validation_uuid'=>$validation1]],
    ['biometric-plain-temporary-pin', ['temporary_pin'=>'074215']],
    ['biometric-admin-pin-hash', ['nested'=>['admin_pin_hash'=>'synthetic-hash-not-a-real-pin']]],
    ['biometric-device-credential', ['device_credential_secret'=>'synthetic-secret']],
] as [$label,$forbiddenMetadata]) {
    $body=['event_uuid'=>'TAMB-'.strtoupper($label),'external_worker_reference'=>'worker-a',
        'source_timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC',
        'metadata'=>$forbiddenMetadata];
    [$status,$rejection]=$http($urlA,$body,$deviceA);
    $expectedStatus=$label==='biometric-temporary-correlation'
        ? 'TEMPORARY_ACCESS_METADATA_METHOD_MISMATCH' : 'SENSITIVE_METADATA_FORBIDDEN';
    $replyRawCount=$rawCount(); $replySidecarCount=$sidecarCount();
    $assert($status===400 && ($rejection['status']??null)===$expectedStatus
        && $replyRawCount===$base && $replySidecarCount===$baseSidecars,
        'incompatible/sensitive BIOMETRIC metadata rejected without PunchEvent or Level 2 writes: '.$label.' ('.$expectedStatus.')');
}
$invalidMetadataShape=['event_uuid'=>'TAMB-METADATA-LIST','external_worker_reference'=>'worker-a',
    'source_timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC','metadata'=>['unexpected-list-value']];
[$status,$invalidMetadataReply]=$http($urlA,$invalidMetadataShape,$deviceA);
$assert($status===400 && ($invalidMetadataReply['status']??null)==='INVALID_METADATA'
    && $rawCount()===$base && $sidecarCount()===$baseSidecars,
    'non-object metadata is rejected without silently replacing payload or writing rows');
[$status]=$http($urlA,$tempPunch('TAMB-MISSING-ID','','',$deviceA['reference']),$deviceA);
$assert($status===400,'temporary punch requires both correlation UUIDs');
[$status,$nestedTempReply]=$http($urlA,$tempPunch('TAMB-NESTED-TEMP-IDS',$request1,$validation1,'worker-a',[
    'context'=>['request_uuid'=>$request1,'validation_uuid'=>$validation1]
]),$deviceA);
$assert($status===400 && ($nestedTempReply['status']??null)==='INVALID_TEMPORARY_ACCESS_METADATA'
    && $rawCount()===$base && $sidecarCount()===$baseSidecars,
    'TEMPORARY_CODE correlation IDs are top-level only and nested duplicates are rejected without writes');
[$status]=$http($urlA,$tempPunch('TAMB-SECRET',$request1,$validation1,'worker-a',['temporary_pin'=>$pin1]),$deviceA);
$assert($status===400 && $rawCount()===$base,'PIN plaintext in PunchEvent metadata is rejected');
[$status]=$http($urlA,$tempPunch('TAMB-ADMIN-PIN-SECRET',$request1,$validation1,'worker-a',['admin_pin'=>'123456']),$deviceA);
$assert($status===400 && $rawCount()===$base,'administrative PIN material is also rejected from PunchEvent metadata');
$requestPending=$uuid4(); [$status]=$createRequest($deviceA,$requestPending);
$assert($status===201,'unconsumed request fixture created');
[$status]=$http($urlA,$tempPunch('TAMB-UNCONSUMED',$requestPending,$uuid4(),'worker-a'),$deviceA);
$assert($status===403 && $rawCount()===$base,'unconsumed temporary request cannot authorize a PunchEvent');

$event1='TAMB-EVENT-ONE'; $body1=$tempPunch($event1,$request1,$validation1,'worker-a');
[$status,$accepted]=$http($urlA,$body1,$deviceA);
$assert($status===201 && ($accepted['status']??null)==='ACCEPTED','valid consumed authorization accepts one TEMPORARY_CODE punch '.json_encode(['http'=>$status,'reply'=>$accepted]));
$bound=$db->prepare("SELECT event_uuid,id_dispositivo,id_estacion_resuelta,id_personal_resuelto,JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.request_uuid')) request_uuid,JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.validation_uuid')) validation_uuid FROM op_rh_v2_marcaciones_crudas WHERE event_uuid=?");
$bound->bind_param('s',$event1); $bound->execute(); $rawBound=$bound->get_result()->fetch_assoc(); $bound->close();
$assert($rawBound!==null && $rawBound['request_uuid']===$request1 && $rawBound['validation_uuid']===$validation1
    && (int)$rawBound['id_dispositivo']===$deviceA['id'] && (int)$rawBound['id_estacion_resuelta']===$deviceA['station']
    && (int)$rawBound['id_personal_resuelto']===$deviceA['worker'],'persisted PunchEvent is bound to canonical authorization context');
$linkedStmt=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$linkedStmt->bind_param('s',$request1); $linkedStmt->execute(); $linkedAuth=$linkedStmt->get_result()->fetch_assoc(); $linkedStmt->close();
$assert($linkedAuth['punch_binding_state']==='LINKED' && $linkedAuth['linked_punch_event_uuid']===$event1,
    'successful raw event and Level 2 transaction ends with the authorization linked to the exact event UUID');
[$linkedAckStatus,$linkedAckReply]=$validatePin($deviceA,'worker-a',$pin1,$validation1);
$linkedStmt=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$linkedStmt->bind_param('s',$request1); $linkedStmt->execute(); $linkedAfterAck=$linkedStmt->get_result()->fetch_assoc(); $linkedStmt->close();
$assert($linkedAckStatus===200 && ($linkedAckReply['status']??null)==='VALID'
    && $linkedAfterAck['punch_binding_state']==='LINKED' && $linkedAfterAck['linked_punch_event_uuid']===$event1,
    'validation ACK retry after event linkage preserves LINKED state and exact UUID');
$countAfterFirst=$rawCount();
[$status,$replay]=$http($urlA,$body1,$deviceA);
$linkedStmt=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$linkedStmt->bind_param('s',$request1); $linkedStmt->execute(); $replayedAuth=$linkedStmt->get_result()->fetch_assoc(); $linkedStmt->close();
$assert($status===200 && ($replay['status']??null)==='ALREADY_RECEIVED' && $rawCount()===$countAfterFirst
    && $replayedAuth['punch_binding_state']==='LINKED' && $replayedAuth['linked_punch_event_uuid']===$event1,
    'same event_uuid replay returns idempotent ACK and leaves LINKED state unchanged');
$caseVariantBody=$body1; $caseVariantBody['event_uuid']=strtolower($event1);
[$caseVariantStatus]=$http($urlA,$caseVariantBody,$deviceA);
$assert($caseVariantStatus===409 && $rawCount()===$countAfterFirst,
    'SQL collation cannot make a case-variant opaque event_uuid equal the exact linked identifier');
$altered=$body1; $altered['source_timestamp']=gmdate('Y-m-d\TH:i:s\Z',time()-60);
[$status]=$http($urlA,$altered,$deviceA);
$assert($status===409 && $rawCount()===$countAfterFirst,'same event_uuid with divergent content is rejected');
[$status]=$http($urlA,$tempPunch('TAMB-EVENT-TWO',$request1,$validation1,'worker-a'),$deviceA);
$assert($status===409 && $rawCount()===$countAfterFirst,'a second event_uuid cannot reuse the same authorization');

// Every state/link-shape mismatch is rejected before a raw or Level 2 insert.
$corruptStates=[['PENDING','TAMB-CORRUPT-PENDING'],['LINKED',null],
    ['LEGACY_REVIEW','TAMB-CORRUPT-LEGACY'],['LINKED','TAMB-MISSING-RAW']];
$corruptBefore=$rawCount();
foreach ($corruptStates as $i=>[$corruptState,$corruptLink]) {
    $corruptRequest=$uuid4(); $corruptValidation=$uuid4();
    $insert=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal
        (request_uuid,successful_validation_uuid,punch_binding_state,linked_punch_event_uuid,
         id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,
         requested_at_utc,request_expires_at_utc,used_at_utc)
        VALUES(?,?,?, ?,1,501,'worker-a',9001,'FIXTURE','USED',UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 MINUTE,UTC_TIMESTAMP())");
    $insert->bind_param('ssss',$corruptRequest,$corruptValidation,$corruptState,$corruptLink);
    $insert->execute(); $insert->close();
    $incomingEvent=$i===3 ? 'TAMB-MISSING-RAW' : 'TAMB-CORRUPT-INCOMING-'.$i;
    [$corruptStatus]=$http($urlA,$tempPunch($incomingEvent,$corruptRequest,$corruptValidation,'worker-a'),$deviceA);
    $assert(in_array($corruptStatus,[403,409],true) && $rawCount()===$corruptBefore,
        'inconsistent binding shape or LINKED state without its raw event is rejected: '.$corruptState);
}

// Deferred delivery remains valid after the PIN expires, because it was consumed earlier.
$requestDeferred=$uuid4(); [$status]=$createRequest($deviceA,$requestDeferred);
$assert($status===201,'deferred-delivery request fixture created');
$pinDeferred='005321'; $authorizeFixture($requestDeferred,$pinDeferred); $validationDeferred=$uuid4();
[$status]=$validatePin($deviceA,'worker-a',$pinDeferred,$validationDeferred);
$assert($status===200,'deferred-delivery authorization is consumed online first');
$stmt=$db->prepare('UPDATE op_rh_v2_solicitudes_acceso_temporal SET pin_expires_at_utc=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE request_uuid=? AND status="USED"');
$stmt->bind_param('s',$requestDeferred); $stmt->execute(); $stmt->close();
[$status]=$http($urlA,$tempPunch('TAMB-DEFERRED',$requestDeferred,$validationDeferred,'worker-a'),$deviceA);
$assert($status===201,'delayed PunchEvent remains valid after PIN expiry following successful validation');

// A locked row plus two independent HTTP workers exercises concurrent reuse.
$requestRace=$uuid4(); [$status]=$createRequest($deviceA,$requestRace);
$pinRace='019283'; $authorizeFixture($requestRace,$pinRace); $validationRace=$uuid4();
[$status]=$validatePin($deviceA,'worker-a',$pinRace,$validationRace);
$assert($status===200,'concurrency fixture validation consumed');
$blocker=new mysqli('localhost','root','','checador_tempaccess_binding',0,$socket);
$blocker->begin_transaction();
$lock=$blocker->prepare("UPDATE op_rh_v2_solicitudes_acceso_temporal SET used_at_utc=DATE_ADD(used_at_utc, INTERVAL 1 MICROSECOND) WHERE successful_validation_uuid=? AND status='USED'");
$lock->bind_param('s',$validationRace); $lock->execute(); $lock->close();
$lockedRow=$blocker->prepare("SELECT status,successful_validation_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE successful_validation_uuid=? FOR UPDATE");
$lockedRow->bind_param('s',$validationRace); $lockedRow->execute(); $lockedAuthorization=$lockedRow->get_result()->fetch_assoc(); $lockedRow->close();
$assert($lockedAuthorization!==null && $lockedAuthorization['status']==='USED'
    && $lockedAuthorization['successful_validation_uuid']===$validationRace,'concurrency blocker locked the exact consumed authorization row');
$blockerState=$blocker->query('SELECT @@in_transaction active,CONNECTION_ID() connection_id,DATABASE() db,@@socket socket')->fetch_assoc();
$assert((int)$blockerState['active']===1 && $blockerState['db']==='checador_tempaccess_binding'
    && $blockerState['socket']===$socket,'concurrency blocker owns a transaction on the isolated server');
$startCurl=static function (string $url, array $payload, array $dev) {
    $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
    $cmd=['curl','--silent','--show-error','--write-out',"\n%{http_code}",'--request','POST',
        '--header','Content-Type: application/json','--header','X-Device-Id: '.$dev['uuid'],
        '--header','X-Credential-Key: '.$dev['key'],'--header','Authorization: Bearer '.$dev['secret'],
        '--data-binary',json_encode($payload,JSON_THROW_ON_ERROR),$url];
    $proc=proc_open($cmd,$descriptors,$pipes);
    if (!is_resource($proc)) throw new RuntimeException('CURL_PROCESS_START_FAILED');
    fclose($pipes[0]); return [$proc,$pipes];
};
$raceA=$startCurl($urlA,$tempPunch('TAMB-RACE-A',$requestRace,$validationRace,'worker-a'),$deviceA);
$raceB=$startCurl($urlB,$tempPunch('TAMB-RACE-B',$requestRace,$validationRace,'worker-a'),$deviceA);
$racePunchCountBefore=$rawCount();
$deadline=microtime(true)+8; $bindingQueries=0; $raceQueryIds=[];
do {
    $activeQueries=$blocker->query("SELECT ID FROM information_schema.PROCESSLIST WHERE DB='checador_tempaccess_binding' AND INFO LIKE 'SELECT request_uuid, successful_validation_uuid,%'")->fetch_all(MYSQLI_ASSOC);
    $bindingQueries=count($activeQueries);
    $raceQueryIds=array_map(static fn(array $row): int => (int)$row['ID'],$activeQueries);
    if ($bindingQueries===2) break;
    usleep(20000);
} while (microtime(true)<$deadline);
$assert($bindingQueries===2 && $rawCount()===$racePunchCountBefore,
    'both independent HTTP handlers reached authorization binding while the exact row remained locked; no event was written early '
    .json_encode(['connections'=>$raceQueryIds,'raw_count_before'=>$racePunchCountBefore,'raw_count_while_locked'=>$rawCount()]));
$blocker->rollback(); $blocker->close();
$finishCurl=static function (array $run): array {
    [$proc,$pipes]=$run; $out=stream_get_contents($pipes[1]); fclose($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit=proc_close($proc); if ($exit!==0) throw new RuntimeException('CURL_PROCESS_FAILED '.$err);
    $parts=explode("\n",trim($out)); $status=(int)array_pop($parts); $body=json_decode(implode("\n",$parts),true) ?: [];
    return [$status,$body];
};
[$raceStatusA,$raceReplyA]=$finishCurl($raceA); [$raceStatusB,$raceReplyB]=$finishCurl($raceB);
$raceCodes=[$raceStatusA,$raceStatusB]; sort($raceCodes);
$assert($raceCodes===[201,409],'concurrent reuse yields exactly one accepted event and one conflict');
$stmt=$db->prepare("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.validation_uuid'))=?");
$stmt->bind_param('s',$validationRace); $stmt->execute(); $raceRawCount=(int)$stmt->get_result()->fetch_assoc()['n']; $stmt->close();
$assert($raceRawCount===1,'concurrent attempts persist exactly one event for the authorization');

// Fail the real raw INSERT. The request transaction must leave no event/link; retry is recoverable.
$requestRollback=$uuid4(); [$status]=$createRequest($deviceA,$requestRollback);
$pinRollback='008812'; $authorizeFixture($requestRollback,$pinRollback); $validationRollback=$uuid4();
[$status]=$validatePin($deviceA,'worker-a',$pinRollback,$validationRollback);
$assert($status===200,'rollback fixture validation consumed');
$db->query("CREATE TRIGGER tamb_fail_one_punch BEFORE INSERT ON op_rh_v2_marcaciones_crudas FOR EACH ROW BEGIN IF NEW.event_uuid='TAMB-ROLLBACK' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'; END IF; END");
[$status]=$http($urlA,$tempPunch('TAMB-ROLLBACK',$requestRollback,$validationRollback,'worker-a'),$deviceA);
$db->query('DROP TRIGGER tamb_fail_one_punch');
$stmt=$db->prepare("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.validation_uuid'))=?");
$stmt->bind_param('s',$validationRollback); $stmt->execute(); $rollbackRaw=(int)$stmt->get_result()->fetch_assoc()['n']; $stmt->close();
$state=$db->prepare('SELECT status,successful_validation_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$state->bind_param('s',$requestRollback); $state->execute(); $rollbackState=$state->get_result()->fetch_assoc(); $state->close();
$assert($status===500 && $rollbackRaw===0 && $rollbackState['status']==='USED'
    && $rollbackState['successful_validation_uuid']===$validationRollback,'failed PunchEvent INSERT rolls back event/binding without losing consumed authorization');
$state=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$state->bind_param('s',$requestRollback); $state->execute(); $rollbackBinding=$state->get_result()->fetch_assoc(); $state->close();
$assert($rollbackBinding['punch_binding_state']==='PENDING' && $rollbackBinding['linked_punch_event_uuid']===null,
    'PunchEvent insertion failure rolls back any partial binding and keeps the authorization retryable');
[$status]=$validatePin($deviceA,'worker-a',$pinRollback,$validationRollback);
$assert($status===200,'same validation_uuid recovers ACK after failed event transaction');
[$status]=$http($urlA,$tempPunch('TAMB-ROLLBACK',$requestRollback,$validationRollback,'worker-a'),$deviceA);
$assert($status===201,'same authorization can persist its event after rollback recovery');

// Fail the real Level 2 sidecar after the raw PunchEvent insert. Both writes
// must roll back together; retrying the same event/sequence must then succeed.
$requestSidecar=$uuid4(); [$status]=$createRequest($deviceA,$requestSidecar);
$pinSidecar='004476'; $authorizeFixture($requestSidecar,$pinSidecar); $validationSidecar=$uuid4();
[$status]=$validatePin($deviceA,'worker-a',$pinSidecar,$validationSidecar);
$assert($status===200,'Level 2 atomicity fixture validation consumed');
$sidecarEvent='TAMB-SIDECAR-ROLLBACK';
$sidecarBody=$tempPunch($sidecarEvent,$requestSidecar,$validationSidecar,'worker-a');
$sidecarBody['device_generation']=$generation; $sidecarBody['device_sequence']=91;
$rawBeforeSidecar=$rawCount();
$l2Before=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_nivel2_metadata')->fetch_assoc()['n'];
$db->query("CREATE TRIGGER tamb_fail_sidecar BEFORE INSERT ON op_rh_v2_marcaciones_nivel2_metadata FOR EACH ROW BEGIN IF NEW.device_sequence=91 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic Level 2 rollback'; END IF; END");
[$status]=$http($urlA,$sidecarBody,$deviceA);
$db->query('DROP TRIGGER tamb_fail_sidecar');
$rawAfterSidecar=$rawCount();
$l2After=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_nivel2_metadata')->fetch_assoc()['n'];
$assert($status===500 && $rawAfterSidecar===$rawBeforeSidecar && $l2After===$l2Before,
    'Level 2 sidecar failure rolls back raw PunchEvent and metadata atomically');
$state=$db->prepare('SELECT status,successful_validation_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$state->bind_param('s',$requestSidecar); $state->execute(); $sidecarAuth=$state->get_result()->fetch_assoc(); $state->close();
$assert($sidecarAuth['status']==='USED' && $sidecarAuth['successful_validation_uuid']===$validationSidecar,
    'Level 2 rollback preserves the previously consumed validation for retry');
$state=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$state->bind_param('s',$requestSidecar); $state->execute(); $sidecarBinding=$state->get_result()->fetch_assoc(); $state->close();
$assert($sidecarBinding['punch_binding_state']==='PENDING' && $sidecarBinding['linked_punch_event_uuid']===null,
    'Level 2 sidecar failure rolls back the binding and leaves PENDING for recovery');
[$status]=$validatePin($deviceA,'worker-a',$pinSidecar,$validationSidecar);
$state=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$state->bind_param('s',$requestSidecar); $state->execute(); $sidecarAckBinding=$state->get_result()->fetch_assoc(); $state->close();
$assert($status===200 && $sidecarAckBinding['punch_binding_state']==='PENDING'
    && $sidecarAckBinding['linked_punch_event_uuid']===null,
    'validation ACK recovery after sidecar failure does not reset the binding state');
[$status]=$http($urlA,$sidecarBody,$deviceA);
$assert($status===201 && $rawCount()===$rawBeforeSidecar+1
    && (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_nivel2_metadata')->fetch_assoc()['n']===$l2Before+1,
    'retry persists raw PunchEvent and its Level 2 sidecar together');

// A failure in the final authorization UPDATE must roll back both inserts too.
$requestLinkFail=$uuid4(); [$status]=$createRequest($deviceA,$requestLinkFail);
$pinLinkFail='006714'; $authorizeFixture($requestLinkFail,$pinLinkFail); $validationLinkFail=$uuid4();
[$status]=$validatePin($deviceA,'worker-a',$pinLinkFail,$validationLinkFail);
$assert($status===200,'binding-update failure fixture validation consumed');
$rawBeforeLinkFail=$rawCount(); $sidecarBeforeLinkFail=$sidecarCount();
$db->query("CREATE TRIGGER tamb_fail_binding_update BEFORE UPDATE ON op_rh_v2_solicitudes_acceso_temporal FOR EACH ROW BEGIN IF NEW.request_uuid='".$db->real_escape_string($requestLinkFail)."' AND NEW.punch_binding_state='LINKED' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic binding rollback'; END IF; END");
[$linkFailStatus]=$http($urlA,$tempPunch('TAMB-BINDING-ROLLBACK',$requestLinkFail,$validationLinkFail,'worker-a'),$deviceA);
$db->query('DROP TRIGGER tamb_fail_binding_update');
$linkFailState=$db->prepare('SELECT status,punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$linkFailState->bind_param('s',$requestLinkFail); $linkFailState->execute(); $linkFailRow=$linkFailState->get_result()->fetch_assoc(); $linkFailState->close();
$assert($linkFailStatus===500 && $rawCount()===$rawBeforeLinkFail && $sidecarCount()===$sidecarBeforeLinkFail
    && $linkFailRow['status']==='USED' && $linkFailRow['punch_binding_state']==='PENDING'
    && $linkFailRow['linked_punch_event_uuid']===null,
    'binding UPDATE failure rolls back PunchEvent and Level 2 with authorization still PENDING');
[$status]=$validatePin($deviceA,'worker-a',$pinLinkFail,$validationLinkFail);
[$retryLinkStatus]=$http($urlA,$tempPunch('TAMB-BINDING-ROLLBACK',$requestLinkFail,$validationLinkFail,'worker-a'),$deviceA);
$linkRecovered=$db->prepare('SELECT punch_binding_state,linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=?');
$linkRecovered->bind_param('s',$requestLinkFail); $linkRecovered->execute(); $linkRecoveredRow=$linkRecovered->get_result()->fetch_assoc(); $linkRecovered->close();
$assert($status===200 && $retryLinkStatus===201 && $linkRecoveredRow['punch_binding_state']==='LINKED'
    && $linkRecoveredRow['linked_punch_event_uuid']==='TAMB-BINDING-ROLLBACK',
    'binding UPDATE rollback is recoverable by the same validation and event UUID');

// Independent authorizations can progress concurrently; only same-row
// submissions serialize on their own authorization record.
$requestIndependentA=$uuid4(); $requestIndependentB=$uuid4();
[$indCreateA]=$createRequest($deviceA,$requestIndependentA);
[$indCreateB]=$createRequest($deviceB,$requestIndependentB);
$pinIndependentA='007311'; $pinIndependentB='007312';
$authorizeFixture($requestIndependentA,$pinIndependentA); $authorizeFixture($requestIndependentB,$pinIndependentB);
$validationIndependentA=$uuid4(); $validationIndependentB=$uuid4();
[$indValidateA]=$validatePin($deviceA,'worker-a',$pinIndependentA,$validationIndependentA);
[$indValidateB]=$validatePin($deviceB,'worker-c',$pinIndependentB,$validationIndependentB);
$assert($indCreateA===201 && $indCreateB===201 && $indValidateA===200 && $indValidateB===200,
    'independent authorization contexts are prepared for concurrent delivery');
$db->query("CREATE TRIGGER tamb_concurrent_insert_delay BEFORE INSERT ON op_rh_v2_marcaciones_crudas FOR EACH ROW BEGIN DO SLEEP(0.20); END");
$independentRunA=$startCurl($urlA,$tempPunch('TAMB-INDEPENDENT-A',$requestIndependentA,$validationIndependentA,'worker-a'),$deviceA);
$independentRunB=$startCurl($urlB,$tempPunch('TAMB-INDEPENDENT-B',$requestIndependentB,$validationIndependentB,'worker-c'),$deviceB);
[$indStatusA]=$finishCurl($independentRunA); [$indStatusB]=$finishCurl($independentRunB);
$db->query('DROP TRIGGER tamb_concurrent_insert_delay');
$indRead=$db->prepare("SELECT COUNT(*) n FROM op_rh_v2_solicitudes_acceso_temporal
    WHERE request_uuid IN (?,?) AND punch_binding_state='LINKED' AND linked_punch_event_uuid IS NOT NULL");
$indRead->bind_param('ss',$requestIndependentA,$requestIndependentB); $indRead->execute();
$indLinked=(int)$indRead->get_result()->fetch_assoc()['n']; $indRead->close();
$assert($indStatusA===201 && $indStatusB===201 && $indLinked===2,
    'two independent authorizations complete overlapping real HTTP transactions without cross-locking');

// Ordinary and repeated biometric events remain outside the temporary-access gate.
$beforeBio=$rawCount();
foreach (['TAMB-BIO-ONE','TAMB-BIO-REPEAT'] as $event) {
    $body=['event_uuid'=>$event,'external_worker_reference'=>'worker-a','source_timestamp'=>gmdate('Y-m-d\TH:i:s\Z'),
        'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC','metadata'=>['synthetic'=>'biometric-regression']];
    [$status]=$http($urlA,$body,$deviceA);
    if ($status!==201) throw new RuntimeException('BIOMETRIC_REGRESSION_FAILED');
}
$assert($rawCount()===$beforeBio+2,'ordinary and repeated biometric punches remain accepted without temporary PIN metadata');
$assert((int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE metodo_captura='TEMPORARY_CODE' AND JSON_EXTRACT(metadata_json,'$.temporary_pin') IS NOT NULL")->fetch_assoc()['n']===0,'persisted temporary PunchEvents contain no plaintext PIN');

// Representative synthetic volume for old JSON-scan versus the indexed
// authorization lookup, followed by complete real HTTP binding transactions.
$perfDevice=$device(5,'TAMB-PERF-DEVICE',501,'worker-a',9001);
$perfAssignment=$level2->registrarAsignacionEstacion($db,$perfDevice['id'],$perfDevice['station'],'2020-01-01 00:00:00');
if (empty($perfAssignment['success'])) throw new RuntimeException('PERF_DEVICE_STATION_ASSIGNMENT_FAILED');
$perfGeneration='TAMB-PERF-GENERATION';
$perfGen=$db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES(?,?,?,'ACTIVE',UTC_TIMESTAMP())");
$perfGen->bind_param('iss',$perfDevice['id'],$perfDevice['uuid'],$perfGeneration); $perfGen->execute(); $perfGen->close();
$perfIndexRequest=$uuid4(); $perfIndexValidation=$uuid4();
$perfAuth=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal
    (request_uuid,successful_validation_uuid,punch_binding_state,linked_punch_event_uuid,
     id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,
     requested_at_utc,request_expires_at_utc,used_at_utc)
    VALUES(?,?,'PENDING',NULL,5,501,'worker-a',9001,'FIXTURE','USED',UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 MINUTE,UTC_TIMESTAMP())");
$perfAuth->bind_param('ss',$perfIndexRequest,$perfIndexValidation); $perfAuth->execute(); $perfAuth->close();
$oldScanValidation=$uuid4(); $oldScanRequest=$uuid4();
$db->begin_transaction();
$bulk=$db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas
    (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,
     source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,
     ocurrido_at_utc,recibido_at_utc,metodo_captura,processing_status,validation_flags,metadata_json)
    VALUES(?,1,501,'worker-a',9001,?,'UTC','UTC',0,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'BIOMETRIC','RECEIVED','[]',?)");
$fillerTimestamp='2026-11-30T12:00:00Z';
for ($i=1;$i<=200000;$i++) {
    $fillerEvent=sprintf('TAMB-B02-FILLER-%06d',$i);
    $fillerMetadata=$i===200000
        ? json_encode(['request_uuid'=>$oldScanRequest,'validation_uuid'=>$oldScanValidation],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
        : '{"validation_uuid":"B02-FILLER"}';
    $bulk->bind_param('sss',$fillerEvent,$fillerTimestamp,$fillerMetadata);
    $bulk->execute();
}
$bulk->close(); $db->commit();

$legacyExplain=$db->prepare("EXPLAIN SELECT event_uuid FROM op_rh_v2_marcaciones_crudas
    WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.validation_uuid'))=? ORDER BY id LIMIT 2 FOR UPDATE");
$legacyExplain->bind_param('s',$oldScanValidation); $legacyExplain->execute();
$legacyPlan=$legacyExplain->get_result()->fetch_assoc(); $legacyExplain->close();
$indexedExplain=$db->prepare("EXPLAIN SELECT request_uuid,successful_validation_uuid,punch_binding_state,
    linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal
    WHERE successful_validation_uuid=? LIMIT 1 FOR UPDATE");
$indexedExplain->bind_param('s',$perfIndexValidation); $indexedExplain->execute();
$indexedPlan=$indexedExplain->get_result()->fetch_assoc(); $indexedExplain->close();
$assert(($legacyPlan['key']??null)==='PRIMARY' && in_array($legacyPlan['type']??null,['index','ALL'],true)
    && ($legacyPlan['possible_keys']??null)===null
    && ($indexedPlan['key']??null)==='idx_successful_validation' && (int)$indexedPlan['rows']===1,
    '200k EXPLAIN shows legacy JSON scan on primary index and new authorization lookup on UNIQUE validation index');

$measureQuery=static function(mysqli $db, string $sql, string $validation): array {
    $times=[]; $rowsReadNext=[]; $rowsReadKey=[];
    for ($n=0;$n<12;$n++) {
        $db->begin_transaction();
        $beforeNext=(int)$db->query("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch_row()[1];
        $beforeKey=(int)$db->query("SHOW SESSION STATUS LIKE 'Handler_read_key'")->fetch_row()[1];
        $stmt=$db->prepare($sql); $stmt->bind_param('s',$validation);
        $start=hrtime(true); $stmt->execute(); $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $times[]=(hrtime(true)-$start)/1e6; $stmt->close();
        $afterNext=(int)$db->query("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch_row()[1];
        $afterKey=(int)$db->query("SHOW SESSION STATUS LIKE 'Handler_read_key'")->fetch_row()[1];
        $rowsReadNext[]=$afterNext-$beforeNext; $rowsReadKey[]=$afterKey-$beforeKey; $db->commit();
    }
    sort($times); sort($rowsReadNext); sort($rowsReadKey);
    return ['median_ms'=>round(($times[5]+$times[6])/2,3),'max_ms'=>round(max($times),3),
        'median_handler_read_next'=>(int)$rowsReadNext[5],'max_handler_read_next'=>(int)max($rowsReadNext),
        'median_handler_read_key'=>(int)$rowsReadKey[5],'max_handler_read_key'=>(int)max($rowsReadKey)];
};
$legacyMeasurement=$measureQuery($db,"SELECT event_uuid FROM op_rh_v2_marcaciones_crudas
    WHERE JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.validation_uuid'))=? ORDER BY id LIMIT 2 FOR UPDATE",$oldScanValidation);
$indexedMeasurement=$measureQuery($db,"SELECT request_uuid,successful_validation_uuid,punch_binding_state,
    linked_punch_event_uuid FROM op_rh_v2_solicitudes_acceso_temporal
    WHERE successful_validation_uuid=? LIMIT 1 FOR UPDATE",$perfIndexValidation);
echo 'B02_EXPLAIN_BEFORE='.json_encode(['type'=>$legacyPlan['type'],'key'=>$legacyPlan['key'],'rows'=>$legacyPlan['rows']])."\n";
echo 'B02_EXPLAIN_AFTER='.json_encode(['type'=>$indexedPlan['type'],'key'=>$indexedPlan['key'],'rows'=>$indexedPlan['rows']])."\n";
echo 'B02_QUERY_TIMING_BEFORE='.json_encode($legacyMeasurement)."\n";
echo 'B02_QUERY_TIMING_AFTER='.json_encode($indexedMeasurement)."\n";

$fullFlowTimes=[]; $fullFlowCount=12;
for ($i=1;$i<=$fullFlowCount;$i++) {
    $requestPerf=$uuid4(); $validationPerf=$uuid4(); $eventPerf=sprintf('TAMB-B02-FULL-%02d',$i);
    $perfInsert=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal
        (request_uuid,successful_validation_uuid,punch_binding_state,linked_punch_event_uuid,
         id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,
         requested_at_utc,request_expires_at_utc,used_at_utc)
        VALUES(?,?, 'PENDING', NULL,5,501,'worker-a',9001,'FIXTURE','USED',UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 MINUTE,UTC_TIMESTAMP())");
    $perfInsert->bind_param('ss',$requestPerf,$validationPerf); $perfInsert->execute(); $perfInsert->close();
    $bodyPerf=$tempPunch($eventPerf,$requestPerf,$validationPerf,'worker-a');
    $bodyPerf['device_generation']=$perfGeneration; $bodyPerf['device_sequence']=$i;
    $started=hrtime(true); [$perfStatus]=$http($urlA,$bodyPerf,$perfDevice); $elapsed=(hrtime(true)-$started)/1e6;
    if ($perfStatus!==201) throw new RuntimeException('FULL_BINDING_PERFORMANCE_HTTP_FAILED '.$perfStatus);
    $fullFlowTimes[]=$elapsed;
}
sort($fullFlowTimes);
echo 'B02_FULL_TRANSACTION_HTTP_MS='.json_encode(['transactions'=>$fullFlowCount,
    'median'=>round(($fullFlowTimes[5]+$fullFlowTimes[6])/2,3),'max'=>round(max($fullFlowTimes),3)])."\n";
$linkedPerf=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_solicitudes_acceso_temporal
    WHERE id_dispositivo=5 AND punch_binding_state='LINKED' AND linked_punch_event_uuid LIKE 'TAMB-B02-FULL-%'")->fetch_assoc()['n'];
$perfRaw=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas
    WHERE id_dispositivo=5 AND event_uuid LIKE 'TAMB-B02-FULL-%'")->fetch_assoc()['n'];
$perfSidecar=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_nivel2_metadata
    WHERE id_dispositivo=5 AND device_generation='TAMB-PERF-GENERATION'")->fetch_assoc()['n'];
$assert($linkedPerf===$fullFlowCount && $perfRaw===$fullFlowCount && $perfSidecar===$fullFlowCount,
    'all 12 complete performance transactions persist one raw event, Level 2 sidecar, and LINKED authorization');

echo "TEMPORARY_ACCESS_PUNCH_BINDING_TESTS: $passes PASS / 0 FAIL\n";
$db->close();

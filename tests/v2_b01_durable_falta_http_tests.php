<?php
declare(strict_types=1);

require_once __DIR__ . '/test_mariadb_isolation_guard.php';
require_once __DIR__ . '/../modelo/v2/journey/AdministrativeEvaluationService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyCalculationService.php';

$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
$db = new mysqli('localhost', 'root', '', 'checador_batch_isolated_v1', 0, $socket);
if ($db->connect_errno) throw new RuntimeException('B01_TEST_DB_CONNECT_FAILED');
if (($containerName = getenv('B01_MARIADB_CONTAINER')) !== false && $containerName !== '') {
    if (!preg_match('/\A[a-z0-9][a-z0-9_.-]{0,60}\z/D', $containerName)) throw new RuntimeException('B01_CONTAINER_NAME_INVALID');
    $root=realpath(dirname($socket));
    $identity=$db->query('SELECT DATABASE() db,@@datadir datadir,@@socket socket,@@port port,@@pid_file pid_file')->fetch_assoc();
    if (!is_array($identity) || ($identity['db']??'')!=='checador_batch_isolated_v1' || realpath((string)$identity['datadir'])!==$root.'/data' || ($identity['socket']??'')!==$socket || (int)$identity['port']!==0 || realpath(dirname((string)$identity['pid_file']))!==$root || filetype($socket)!=='socket' || fileowner($socket)!==posix_geteuid()) throw new RuntimeException('B01_CONTAINER_DB_IDENTITY_INVALID');
    $inspect=shell_exec('podman inspect ' . escapeshellarg($containerName));
    $container=json_decode((string)$inspect,true)[0]??null;
    $publishedPorts=array_filter(($container['NetworkSettings']['Ports']??[]),static fn($bindings)=>!empty($bindings));
    if (!is_array($container) || ($container['State']['Running']??false)!==true || ($container['HostConfig']['NetworkMode']??'')!=='none' || $publishedPorts) throw new RuntimeException('B01_CONTAINER_NETWORK_OR_STATE_INVALID');
    $mountOk=false;
    foreach (($container['Mounts']??[]) as $mount) if (($mount['Source']??'')===$root && ($mount['Destination']??'')===$root && ($mount['RW']??false)===true) $mountOk=true;
    if (!$mountOk) throw new RuntimeException('B01_CONTAINER_TEMPORARY_VOLUME_INVALID');
    $pidText=trim((string)shell_exec('podman exec ' . escapeshellarg($containerName) . ' cat ' . escapeshellarg((string)$identity['pid_file'])));
    if ($pidText==='' || !ctype_digit($pidText) || (int)$pidText<1) throw new RuntimeException('B01_CONTAINER_PID_IDENTITY_INVALID');
    $proc=shell_exec('podman exec ' . escapeshellarg($containerName) . ' sh -c ' . escapeshellarg("tr '\\000' ' ' </proc/".(int)$pidText.'/cmdline'));
    if (!is_string($proc) || !str_contains($proc,$root.'/data') || !str_contains($proc,$socket) || !str_contains($proc,'--skip-networking') || !str_contains($proc,'--port=0')) throw new RuntimeException('B01_CONTAINER_PROCESS_ARGUMENTS_INVALID');
} else {
    TestMariaDbIsolationGuard::assertConnection($db, $socket);
}
$db->set_charset('utf8mb4');
$secret = getenv('JWT_SECRET') ?: 'synthetic-b01-jwt-secret';
$base = rtrim((string)getenv('CHECADOR_TEST_HTTP_BASE'), '/');
$mode = $argv[1] ?? '';
$failed = [];
$passed = 0;

function b01Assert(bool $ok, string $name, string $details = ''): void {
    global $failed, $passed;
    echo '[' . ($ok ? 'PASS' : 'FAIL') . '] ' . $name . ($details !== '' ? ': ' . $details : '') . "\n";
    if ($ok) $passed++; else $failed[] = $name;
}
function b01Jwt(int $sub, string $secret): string {
    $encode = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $head = $encode(json_encode(['alg'=>'HS256','typ'=>'JWT'], JSON_THROW_ON_ERROR));
    $body = $encode(json_encode(['iss'=>'portal3_auth','sub'=>$sub,'type'=>'access','exp'=>time()+3600], JSON_THROW_ON_ERROR));
    return $head . '.' . $body . '.' . $encode(hash_hmac('sha256', $head . '.' . $body, $secret, true));
}
function b01Request(int $user, int $worker, int $station, string $date, string $key, bool $authorize, string $reason = 'Confirmación humana sintética', array $extra = [], ?string $baseOverride = null): array {
    global $secret, $base;
    $payload = ['worker_id'=>$worker,'workplace_id'=>$station,'work_date'=>$date,'authorize_falta'=>$authorize];
    if ($authorize) $payload['human_decision_reason'] = $reason;
    $payload = array_merge($payload, $extra);
    $ch = curl_init(($baseOverride ?? $base) . '/portal-api-v.1.0.1/api/v2/administrative-evaluations/evaluate');
    curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>[
        'Content-Type: application/json','Authorization: Bearer ' . b01Jwt($user,$secret),'Idempotency-Key: ' . $key
    ],CURLOPT_POSTFIELDS=>json_encode($payload, JSON_THROW_ON_ERROR),CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20]);
    $body = curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $error=curl_error($ch); curl_close($ch);
    return ['code'=>$code,'body'=>is_string($body)?json_decode($body,true):null,'raw'=>$body,'curl_error'=>$error];
}
function b01Read(int $user, int $worker, int $station, string $date): array {
    global $secret, $base;
    $query=http_build_query(['worker_id'=>$worker,'workplace_id'=>$station,'work_date'=>$date]);
    $ch=curl_init($base.'/portal-api-v.1.0.1/api/v2/administrative-evaluations?'.$query);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.b01Jwt($user,$secret)],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20]);
    $body=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$error=curl_error($ch);curl_close($ch);
    return ['code'=>$code,'body'=>is_string($body)?json_decode($body,true):null,'curl_error'=>$error];
}
function b01SeedWorker(mysqli $db, int $worker, int $station, string $date, string $l2Status='VERIFIED', string $pairStatus='UNMATCHED_NO_PUNCHES', string $calcStatus='UNMATCHED_NO_PUNCHES'): int {
    $stmt=$db->prepare('INSERT INTO op_rh_personal(id,no_colaborador,nombre_completo,id_estacion) VALUES(?,?,?,?)');
    $name='B01 Synthetic '.$worker; $stmt->bind_param('iisi',$worker,$worker,$name,$station); $stmt->execute(); $stmt->close();
    $start=$date.' 14:00:00'; $end=$date.' 22:00:00'; $type='SCHEDULED';
    $stmt=$db->prepare('INSERT INTO op_rh_v2_jornadas_programadas(id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc) VALUES(?,?,?,?,?,?)');
    $stmt->bind_param('iissss',$worker,$station,$date,$type,$start,$end); $stmt->execute(); $shift=(int)$stmt->insert_id; $stmt->close();
    $fp=hash('sha256','b01-pair-'.$shift); $l2=$l2Status; $pair=$pairStatus; $algorithm='b01-p1';
    $stmt=$db->prepare('INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES(?,?,?,?,1,?,?,?,?)');
    $stmt->bind_param('iissssss',$shift,$worker,$station,$date,$algorithm,$l2,$pair,$fp); $stmt->execute(); $pairId=(int)$stmt->insert_id; $stmt->close();
    $fp2=hash('sha256','b01-calc-'.$shift); $calc=$calcStatus; $planned=28800; $worked=0; $calcAlg='b01-p2';
    $stmt=$db->prepare('INSERT INTO op_rh_v2_calculos_jornada(id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo_calculo,estado_calculo,segundos_programados_totales,segundos_trabajados_totales,fingerprint_ejecucion) VALUES(?,?,?,?,?,1,?,?,?,?,?)');
    $stmt->bind_param('iiiisssiis',$shift,$pairId,$worker,$station,$date,$calcAlg,$calc,$planned,$worked,$fp2); $stmt->execute(); $calcId=(int)$stmt->insert_id; $stmt->close();
    return $calcId;
}

if ($mode === 'setup') {
    $db->query("INSERT INTO tb_estaciones(id,numlista,nombre,estatus) VALUES(1,930001,'B01 Station 1',0),(2,930002,'B01 Station 2',0)");
    $db->query("INSERT INTO op_rh_localidades(id,numlista,localidad,recuperacion_vapores) VALUES(1,930001,'B01 Locality 1',''),(2,930002,'B01 Locality 2','')");
    $db->query("INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(961,'b01_manager',1,6,0),(962,'b01_director',0,13,0),(963,'b01_no_acl',1,6,0),(964,'b01_out_of_scope',2,6,0)");
    $db->query("INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo) VALUES(201,'B01 incidence read','checador-v2-incidencias',1),(206,'B01 resolution','checador-v2-incidencias-resolucion',1),(207,'B01 authorization','checador-v2-incidencias-autorizacion',1)");
    $db->query("INSERT INTO modulos_usuarios_do(id_modulo,id_usuario,leer,crear,editar,eliminar,descargar) VALUES(201,961,1,0,0,0,0),(207,961,1,0,1,0,0),(201,962,1,0,0,0,0),(207,962,1,0,1,0,0),(206,962,1,0,1,0,0),(207,964,1,0,1,0,0)");
    $db->query("INSERT INTO tb_modulos_config(modulo_key,activo,estaciones_soportadas,tipo_departamento) VALUES('checador-v2-incidencias',1,'[1,2]','localidades'),('checador-v2-incidencias-resolucion',1,'[1,2]','localidades'),('checador-v2-incidencias-autorizacion',1,'[1,2]','localidades')");
    $db->query("INSERT INTO tb_multiestacion_usuario(id_usuario,estaciones,activo) VALUES(961,'[1]',1),(962,'[1,2]',1),(963,'[1]',1),(964,'[2]',1)");
    foreach ([[990101,1,'2026-11-20'],[990102,1,'2026-11-21'],[990103,1,'2026-11-22'],[990104,1,'2026-11-23'],[990105,1,'2026-11-24'],[990106,2,'2026-11-25'],[990107,1,'2026-11-26'],[990108,1,'2026-11-27']] as [$worker,$station,$date]) b01SeedWorker($db,(int)$worker,(int)$station,(string)$date);
    b01SeedWorker($db,990109,1,'2026-11-28','PENDING_SYNC_COMPLETION','PENDING_SYNC_COMPLETION','PENDING_SYNC');
    // One synthetic immutable raw event sentinel; API must not alter it.
    $uuid='b01-raw-sentinel-0001'; $device=1; $rawStation=1; $external=(string)990108; $source='2026-11-27T20:00:00-06:00'; $zone='America/Mexico_City'; $occurred='2026-11-28 02:00:00'; $received='2026-11-28 02:00:02'; $method='BIOMETRIC'; $flags='[]';
    $stmt=$db->prepare('INSERT INTO op_rh_v2_marcaciones_crudas(event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,ocurrido_at_utc,recibido_at_utc,metodo_captura,processing_status,validation_flags) VALUES(?,?,?,?,?,?,?,?,?,?,?,\'RECEIVED\',?)');
    $resolved=990108; $stmt->bind_param('siisisssssss',$uuid,$device,$rawStation,$external,$resolved,$source,$zone,$zone,$occurred,$received,$method,$flags); $stmt->execute(); $stmt->close();
    // Canonical ordinary evaluation works before B01 schema is installed.
    $service=new \modelo\v2\journey\AdministrativeEvaluationService($db);
    foreach ([990101,990102,990103,990104,990105,990106,990107,990108,990109] as $worker) {
        $station=$worker===990106?2:1; $date=['990101'=>'2026-11-20','990102'=>'2026-11-21','990103'=>'2026-11-22','990104'=>'2026-11-23','990105'=>'2026-11-24','990106'=>'2026-11-25','990107'=>'2026-11-26','990108'=>'2026-11-27','990109'=>'2026-11-28'][(string)$worker];
        $result=$service->evaluateShiftAdministration($worker,$station,$date,['enforce_p3g_human_falta_gate'=>true]);
        if (($result['estado_evaluacion']??'')!=='REVIEW_REQUIRED') throw new RuntimeException('B01_FIXTURE_CANONICAL_PRE_EVALUATION_FAILED');
    }
    echo "B01_FIXTURE_SETUP=PASS\n";
} elseif ($mode === 'pre') {
    $before=(int)$db->query('SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['c'];
    $managerClosed=b01Request(961,990101,1,'2026-11-20','b01-pre-schema-manager-authorization',true);
    b01Assert($managerClosed['code']===403 && ($managerClosed['body']['error']??'')==='FUNCTION_PERMISSION_DENIED','PRE_SCHEMA_MANAGER_CANNOT_CONFIRM_FALTA');
    $closed=b01Request(962,990101,1,'2026-11-20','b01-pre-schema-authorization',true);
    b01Assert($closed['code']===503 && ($closed['body']['error']??'')==='HUMAN_FALTA_ATTRIBUTION_SCHEMA_REQUIRED','PRE_SCHEMA_HUMAN_AUTHORIZATION_CLOSED');
    $after=(int)$db->query('SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['c'];
    b01Assert($before===$after,'PRE_SCHEMA_NO_UNATTRIBUTED_DECISION');
    $ordinary=b01Request(961,990108,1,'2026-11-27','b01-pre-schema-ordinary-evaluation',false);
    b01Assert($ordinary['code']===200 && ($ordinary['body']['data']['administrative_status']??'')!=='FALTA','PRE_SCHEMA_ORDINARY_PROCESSING_COMPATIBLE');
    $read=b01Read(961,990108,1,'2026-11-27');$eval=$read['body']['data']['evaluation']??[];
    b01Assert($read['code']===200 && array_key_exists('actor_user_id',$eval) && $eval['actor_user_id']===null && $eval['actor_position_id']===null && $eval['human_decision_reason']===null,'PRE_SCHEMA_READ_COMPATIBLE_WITH_NULL_ATTRIBUTION',json_encode($read['body']));
} elseif ($mode === 'post') {
    $historical=$db->query('SELECT COUNT(*) total,SUM(revisado_por_usuario_id IS NULL AND revisado_por_puesto_id IS NULL AND motivo_revision_humana IS NULL AND idempotency_key_hash IS NULL) unattributed FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc();
    b01Assert((int)($historical['total']??0)>0 && (int)($historical['unattributed']??0)===(int)$historical['total'],'HISTORICAL_ROWS_REMAIN_UNATTRIBUTED_NULL');
    $rawBefore=$db->query("SELECT event_uuid,source_timestamp_raw,ocurrido_at_utc,recibido_at_utc,processing_status FROM op_rh_v2_marcaciones_crudas ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    $manager=b01Request(961,990101,1,'2026-11-20','b01-manager-confirm-0001',true,'No se acreditó marcación en la jornada revisada.');
    b01Assert($manager['code']===403 && ($manager['body']['error']??'')==='FUNCTION_PERMISSION_DENIED','MANAGER_CANNOT_CONFIRM_FALTA');
    $directionDecision=b01Request(962,990101,1,'2026-11-20','b01-direction-confirm-0001',true,'No se acreditó marcación en la jornada revisada.');
    b01Assert($directionDecision['code']===200 && ($directionDecision['body']['data']['administrative_status']??'')==='FALTA','DIRECTION_CONFIRMS_FALTA',json_encode($directionDecision['body']));
    $row=$db->query("SELECT e.*,j.id_personal AS shift_worker,j.id_estacion AS shift_station,j.fecha_jornada_local AS shift_date FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada WHERE e.id=".(int)($directionDecision['body']['data']['evaluation_id']??0))->fetch_assoc();
    b01Assert($row && (int)$row['revisado_por_usuario_id']===962 && (int)$row['revisado_por_puesto_id']===13 && (int)$row['shift_worker']===990101 && (int)$row['shift_station']===1 && $row['shift_date']==='2026-11-20' && $row['estado_evaluacion']==='FALTA' && $row['estado_revision_humana']==='REVIEWED_APPROVED' && $row['motivo_revision_humana']==='No se acreditó marcación en la jornada revisada.' && preg_match('/\A[a-f0-9]{64}\z/',$row['idempotency_key_hash'])===1 && !str_contains($row['idempotency_key_hash'],'b01-direction-confirm-0001'),'DURABLE_ACTOR_POSITION_REASON_AND_CORRELATION');
    $auditRead=b01Read(962,990101,1,'2026-11-20');$auditEval=$auditRead['body']['data']['evaluation']??[];
    b01Assert($auditRead['code']===200 && (int)($auditEval['actor_user_id']??0)===962 && (int)($auditEval['actor_position_id']??0)===13 && ($auditEval['human_decision_reason']??'')===$row['motivo_revision_humana'] && ($auditEval['administrative_status']??'')==='FALTA','AUTHORIZED_AUDIT_READBACK_HTTP');
    $expectedUtc=$row ? (new DateTimeImmutable((string)$row['creado_at_utc'],new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s\\Z') : '';
    b01Assert($row && $row['creado_at_utc']!==null && ($directionDecision['body']['data']['authorized_at_utc']??'')===$expectedUtc,'DURABLE_AUTHORIZATION_TIME_IS_UTC');
    $replay=b01Request(962,990101,1,'2026-11-20','b01-direction-confirm-0001',true,'No se acreditó marcación en la jornada revisada.');
    b01Assert($replay['code']===200 && ($replay['body']['data']['idempotent_replay']??false)===true && (int)$replay['body']['data']['evaluation_id']===(int)$directionDecision['body']['data']['evaluation_id'],'IDEMPOTENT_REPLAY');
    $divergent=b01Request(962,990101,1,'2026-11-20','b01-direction-confirm-0001',true,'Motivo distinto.');
    b01Assert($divergent['code']===409 && ($divergent['body']['error']??'')==='IDEMPOTENCY_CONFLICT','DIVERGENT_REPLAY_REJECTED');
    $director=b01Request(962,990102,1,'2026-11-21','b01-director-confirm-0001',true,'Dirección confirma tras revisar evidencia.');
    b01Assert($director['code']===200 && (int)($director['body']['data']['actor_user_id']??0)===962 && (int)($director['body']['data']['actor_position_id']??0)===13,'DIRECTION_AUTHORITY_PRESERVED');
    $noAcl=b01Request(963,990103,1,'2026-11-22','b01-no-acl-0001',true);
    b01Assert($noAcl['code']===403 && ($noAcl['body']['error']??'')==='FUNCTION_PERMISSION_DENIED','NO_ACL_DENIED');
    $outStation=b01Request(961,990106,2,'2026-11-25','b01-outstation-0001',true);
    b01Assert($outStation['code']===403 && ($outStation['body']['error']??'')==='STATION_SCOPE_DENIED','OUT_OF_STATION_DENIED');
    $identity=b01Request(962,990104,1,'2026-11-23','b01-identity-injection-0001',true,'Motivo válido',['actor_user_id'=>961,'actor_position_id'=>6]);
    b01Assert($identity['code']===400 && ($identity['body']['error']??'')==='ACTOR_CONTEXT_MUST_COME_FROM_JWT','CLIENT_CANNOT_INJECT_ACTOR');
    $beforeRollback=(int)$db->query("SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990107 AND id_estacion=1 AND fecha_jornada_local='2026-11-26')")->fetch_assoc()['c'];
    $db->query("CREATE TRIGGER b01_force_attribution_rollback BEFORE INSERT ON op_rh_v2_evaluaciones_administrativas FOR EACH ROW BEGIN IF NEW.motivo_revision_humana='B01 rollback sentinel' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='B01 synthetic rollback'; END IF; END");
    $rollback=b01Request(962,990107,1,'2026-11-26','b01-rollback-0001',true,'B01 rollback sentinel');
    $db->query('DROP TRIGGER b01_force_attribution_rollback');
    $afterRollback=(int)$db->query("SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990107 AND id_estacion=1 AND fecha_jornada_local='2026-11-26')")->fetch_assoc()['c'];
    b01Assert($rollback['code']===500 && $beforeRollback===$afterRollback,'ATTRIBUTION_FAILURE_ROLLS_BACK_EVALUATION');
    $concurrentDate='2026-11-24'; $key='b01-concurrent-key-0001'; $body=json_encode(['worker_id'=>990105,'workplace_id'=>1,'work_date'=>$concurrentDate,'authorize_falta'=>true,'human_decision_reason'=>'Concurrent authorized decision'],JSON_THROW_ON_ERROR);
    $handles=[];
    foreach ([$base,$base . (getenv('CHECADOR_TEST_HTTP_BASE_B') ? '' : '')] as $idx=>$targetBase) {
        if ($idx===1) $targetBase=(string)getenv('CHECADOR_TEST_HTTP_BASE_B');
        $ch=curl_init($targetBase.'/portal-api-v.1.0.1/api/v2/administrative-evaluations/evaluate');
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.b01Jwt(962,$secret),'Idempotency-Key: '.$key],CURLOPT_POSTFIELDS=>$body,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30]);
        $handles[]=$ch;
    }
    $mh=curl_multi_init(); foreach($handles as $ch) curl_multi_add_handle($mh,$ch); do {$mrc=curl_multi_exec($mh,$active); if($active) curl_multi_select($mh,.5);} while($active && $mrc===CURLM_OK);
    $responses=[]; foreach($handles as $ch){$responses[]=['code'=>(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),'body'=>json_decode((string)curl_multi_getcontent($ch),true)];curl_multi_remove_handle($mh,$ch);curl_close($ch);} curl_multi_close($mh);
    $concurrentRows=(int)$db->query("SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas WHERE idempotency_key_hash='".hash('sha256',"b01-human-falta-v1\0".'962'."\0".$key)."'")->fetch_assoc()['c'];
    b01Assert(count($responses)===2 && $responses[0]['code']===200 && $responses[1]['code']===200 && $concurrentRows===1,'CONCURRENT_SAME_KEY_SINGLE_DECISION',json_encode(array_column($responses,'code')));
    $concurrentIds=array_map(static fn($r)=>(int)($r['body']['data']['evaluation_id']??0),$responses);
    b01Assert($concurrentIds[0]>0 && $concurrentIds[0]===$concurrentIds[1],'CONCURRENT_REPLAY_SAME_EVALUATION');
    $humanId=(int)$directionDecision['body']['data']['evaluation_id']; $humanCount=(int)$db->query("SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id_jornada_programada FROM op_rh_v2_evaluaciones_administrativas WHERE id=$humanId)")->fetch_assoc()['c'];
    $reeval=(new \modelo\v2\journey\AdministrativeEvaluationService($db))->evaluateCalculationRevision((int)$row['id_calculo_jornada'],['batch_reconciliation'=>true]);
    $humanAfter=$db->query("SELECT id,estado_evaluacion,estado_revision_humana,revisado_por_usuario_id,revision_numero FROM op_rh_v2_evaluaciones_administrativas WHERE id=$humanId")->fetch_assoc();
    $humanCountAfter=(int)$db->query("SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id_jornada_programada FROM op_rh_v2_evaluaciones_administrativas WHERE id=$humanId)")->fetch_assoc()['c'];
    b01Assert(($reeval['human_decision_preserved']??false)===true && $humanAfter && $humanAfter['estado_evaluacion']==='FALTA' && $humanAfter['estado_revision_humana']==='REVIEWED_APPROVED' && (int)$humanAfter['revisado_por_usuario_id']===962 && $humanCount===$humanCountAfter,'HUMAN_DECISION_PRESERVED_ON_REEVALUATION');
    $auto=new \modelo\v2\journey\AdministrativeEvaluationService($db);
    $autoResult=$auto->evaluateShiftAdministration(990104,1,'2026-11-23',['enforce_p3g_human_falta_gate'=>false]);
    b01Assert(($autoResult['estado_evaluacion']??'')!=='FALTA' && ($autoResult['estado_revision_humana']??'')!=='REVIEWED_APPROVED','AUTOMATIC_PROCESSOR_CANNOT_CONFIRM_FALTA');
    $rawAfter=$db->query("SELECT event_uuid,source_timestamp_raw,ocurrido_at_utc,recibido_at_utc,processing_status FROM op_rh_v2_marcaciones_crudas ORDER BY id")->fetch_all(MYSQLI_ASSOC);
    b01Assert($rawBefore===$rawAfter && count($rawAfter)===1,'RAW_PUNCHES_UNCHANGED');
    $unknown=b01Request(999999,990108,1,'2026-11-27','b01-unknown-actor-0001',true);
    b01Assert($unknown['code']===401 && ($unknown['body']['error']??'')==='UNAUTHORIZED','UNRESOLVED_INSTITUTIONAL_IDENTITY_REJECTED');
    $ineligibleBefore=(int)$db->query("SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990109 AND id_estacion=1 AND fecha_jornada_local='2026-11-28')")->fetch_assoc()['c'];
    $ineligible=b01Request(962,990109,1,'2026-11-28','b01-incomplete-evidence-0001',true,'No se confirma con sincronización incompleta.');
    $ineligibleAfter=(int)$db->query("SELECT COUNT(*) c FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=(SELECT id FROM op_rh_v2_jornadas_programadas WHERE id_personal=990109 AND id_estacion=1 AND fecha_jornada_local='2026-11-28')")->fetch_assoc()['c'];
    b01Assert($ineligible['code']===409 && ($ineligible['body']['error']??'')==='HUMAN_FALTA_NOT_ELIGIBLE' && $ineligibleBefore===$ineligibleAfter,'INCOMPLETE_LEVEL2_DENIED_WITHOUT_PARTIAL_DECISION');
    $db->query('UPDATE tb_usuarios SET id_puesto=3 WHERE id=962');
    $positionSnapshot=(int)$db->query("SELECT revisado_por_puesto_id FROM op_rh_v2_evaluaciones_administrativas WHERE id=$humanId")->fetch_assoc()['revisado_por_puesto_id'];
    b01Assert($positionSnapshot===13,'POSITION_SNAPSHOT_SURVIVES_CURRENT_ROLE_CHANGE');
} else {
    fwrite(STDERR,"Usage: php tests/v2_b01_durable_falta_http_tests.php setup|pre|post\n"); exit(2);
}

$db->close();
echo 'B01_TESTS_PASSED=' . $passed . "\n";
echo 'B01_TESTS_FAILED=' . count($failed) . "\n";
if ($failed) { fwrite(STDERR, 'B01_FAILED_CASES=' . implode(',', $failed) . "\n"); exit(1); }

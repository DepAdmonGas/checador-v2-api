<?php
declare(strict_types=1);
require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket=TestMariaDbIsolationGuard::requireExplicitAuthorization();
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=new mysqli('localhost','root','',TestMariaDbIsolationGuard::SCHEMA,0,$socket);
TestMariaDbIsolationGuard::assertConnection($db,$socket);
$db->query("SET time_zone='+00:00'");
$date='2026-11-20'; $next='2026-11-21';
$db->query("INSERT INTO tb_estaciones(id,numlista,nombre,estatus) VALUES(41,90101,'Synthetic origin',0),(42,90102,'Synthetic coverage',0)");
$db->query("INSERT INTO op_rh_localidades(id,numlista,localidad,recuperacion_vapores) VALUES(51,90101,'Synthetic origin',''),(52,90102,'Synthetic coverage','')");
$db->query("INSERT INTO tb_usuarios(id,usuario,id_gas,id_puesto,estatus) VALUES(9001,'synthetic_f05_admin',41,13,0),(9002,'synthetic_f05_denied',41,6,0)");
$db->query("INSERT INTO modulos_dpto_operativo(id,nombre,clave,activo) VALUES(91,'Synthetic','biometricos',1)");
$db->query("INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer) VALUES(91,13,1),(91,6,1)");
$db->query("INSERT INTO tb_modulos_config(modulo_key,tipo,tipo_departamento,estaciones_soportadas,allow_all,activo) VALUES('biometricos','stations_only','localidades','[41,42]',0,1)");
$db->query("INSERT INTO op_rh_v2_permission_grants(permission_key,principal_type,principal_id,granted,active,reason,source_task,created_at_utc,updated_at_utc) VALUES('checador.comodines.leer','USER',9001,1,1,'synthetic','F05',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$db->query("INSERT INTO op_rh_personal(id,id_estacion,nombre_completo,estado) VALUES(990001,51,'Synthetic F05 worker',1)");
$db->query("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(990001,51,'2026-01-01','2026-01-01')"); $membership=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(51,'UTC','2026-01-01'),(52,'UTC','2026-01-01')");
$db->query("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES(52,1,'2026-01-01','UTC',5,1,9001,'TEST','synthetic-f05',10,5,60)");
$db->query("INSERT INTO op_rh_v2_turnos_plantillas(clave,version,nombre,tipo_turno) VALUES('F05',1,'Synthetic F05','REGULAR')"); $template=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_segmentos(id_plantilla,ordinal,tipo_segmento,hora_inicio_local,hora_fin_local,dia_offset_inicio,dia_offset_fin) VALUES($template,1,'WORK','08:00:00','09:00:00',0,0)");
$schedule=[]; foreach(['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'] as $day) $schedule[]=['dia_semana'=>$day,'tipo'=>$day==='VIERNES'?'WORK':'DAY_OFF','id_plantilla'=>$day==='VIERNES'?$template:null,'version_plantilla'=>$day==='VIERNES'?1:null];
$json=$db->real_escape_string(json_encode($schedule,JSON_THROW_ON_ERROR)); $hash1=hash('sha256','fixture-key'); $hash2=hash('sha256','fixture-payload');
$db->query("INSERT INTO op_rh_v2_worker_workplace_coverage_versions(coverage_uuid,revision_no,id_personal,id_home_workplace,id_home_membership_version,id_coverage_workplace,id_home_physical_station,id_coverage_physical_station,fecha_desde_local,fecha_hasta_local_exclusiva,timezone_iana,proposed_schedule_json,status,requested_by_usuario_id,requested_at_utc,approved_by_usuario_id,approved_at_utc,transition_actor_usuario_id,transition_action,motivo_solicitud,idempotency_key_hash,payload_fingerprint,recorded_at_utc) VALUES('01234567-89ab-4cde-8f01-234567890abc',1,990001,51,$membership,52,41,42,'$date','$next','UTC','$json','AUTHORIZED',9001,UTC_TIMESTAMP(6),9001,UTC_TIMESTAMP(6),9001,'AUTHORIZE','synthetic','$hash1','$hash2',UTC_TIMESTAMP(6))"); $coverage=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo,id_cobertura_version) VALUES(990001,52,$template,'TEMPORAL','VIERNES','$date','$next',1,$coverage)");
$db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo,id_cobertura_version) VALUES(990001,51,$template,'HABITUAL','SABADO','2026-01-01',NULL,1,NULL)");
$db->query("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES('SYNTH_F05',42,'Synthetic F05','UTC',1)"); $device=(int)$db->insert_id;
$db->query("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES($device,'SYNTH_F05','SYNTH_F05_GENERATION','ACTIVE','2026-01-01')");
$db->query("INSERT INTO op_rh_v2_dispositivo_estacion_historial(id_dispositivo,id_estacion,valido_desde_utc,creado_at_utc) VALUES($device,42,'2026-01-01','2026-01-01')");
$payload=$db->real_escape_string(json_encode(['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true],JSON_THROW_ON_ERROR));
$seq=1;for($t=strtotime("$date 04:00:00 UTC");$t<=strtotime("$date 13:00:00 UTC");$t+=900){$at=gmdate('Y-m-d H:i:s',$t);$db->query("INSERT INTO op_rh_v2_dispositivo_telemetria(id_dispositivo,device_generation,telemetry_sequence,observation_timestamp_raw,observado_at_utc,server_received_at_utc,clock_status,payload_json) VALUES($device,'SYNTH_F05_GENERATION',".$seq++.",'$at','$at','$at','SYNCED','$payload')");}
// Sentinel historical evaluation: rejected requests must preserve append-only
// Level 2 history, not merely leave an initially empty table empty.
$historyRef='SYNTH_F05_HISTORICAL_EVAL'; $historyFrom='2020-01-01 00:00:00'; $historyTo='2020-01-02 00:00:00';
$historyGenerations='[]'; $historyEvidence='{"fixture":"immutable-history-sentinel"}'; $historyDigest=hash('sha256',$historyEvidence);
$historyStmt=$db->prepare("INSERT INTO op_rh_v2_level2_window_evaluations(evaluation_ref,id_estacion,window_from_utc,window_to_utc,coverage_policy_ref,relevant_device_generations_json,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status,has_zero_governed_events,evaluated_at_utc,manifest_digest,canonical_evidence_json) VALUES(?,41,?,?, 'POLICY_V1.0_DEFAULT',?,'UNKNOWN','UNKNOWN','UNKNOWN','UNKNOWN',0,UTC_TIMESTAMP(),?,?)");
$historyStmt->bind_param('ssssss',$historyRef,$historyFrom,$historyTo,$historyGenerations,$historyDigest,$historyEvidence); $historyStmt->execute(); $historyStmt->close();
require_once __DIR__.'/../modelo/v2/shift/WorkplaceCoverageService.php';
$actor=['user_id'=>9001,'id_puesto'=>13,'id_gas'=>41];
$svc=new WorkplaceCoverageService($db);
$ok=static function(bool $condition,string $label):void { if(!$condition) throw new RuntimeException('COVERAGE_REGRESSION_FAILED '.$label); echo 'COVERAGE PASS '.$label.PHP_EOL; };
$effective=$svc->resolveWorkerEffective(990001,$date,$actor);
$ok(($effective['estado_jornada']??'')==='SCHEDULED' && ($effective['effective_workplace_id']??0)===52 && ($effective['coverage']['coverage_revision_id']??0)===$coverage,'authorized coverage with exact linked revision');
$db->begin_transaction();
try {
    $db->query("UPDATE op_rh_v2_turnos_asignaciones SET id_cobertura_version=NULL WHERE id_cobertura_version=$coverage");
    $r=$svc->resolveWorkerEffective(990001,$date,$actor);
    $ok(($r['reason']??'')==='COVERAGE_ASSIGNMENT_MISMATCH','missing or wrong coverage revision fails closed');
} finally {$db->rollback();}
$db->begin_transaction();
try {
    $bad=$schedule; $bad[4]['version_plantilla']=2; $badJson=$db->real_escape_string(json_encode($bad,JSON_THROW_ON_ERROR));
    $db->query("UPDATE op_rh_v2_worker_workplace_coverage_versions SET proposed_schedule_json='$badJson' WHERE id=$coverage");
    $r=$svc->resolveWorkerEffective(990001,$date,$actor);
    $ok(($r['reason']??'')==='COVERAGE_ASSIGNMENT_MISMATCH','inconsistent schedule fails closed');
} finally {$db->rollback();}
$db->begin_transaction();
try {
    $db->query("UPDATE op_rh_v2_worker_workplace_coverage_versions SET fecha_hasta_local_exclusiva='2026-11-22' WHERE id=$coverage");
    $db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo,id_cobertura_version) VALUES(990001,52,NULL,'TEMPORAL','SABADO','2026-11-20','2026-11-22',1,$coverage)");
    $r=$svc->resolveWorkerEffective(990001,'2026-11-21',$actor);
    $ok(($r['estado_jornada']??'')==='DAY_OFF' && (int)($r['id_estacion']??0)===52,'explicit coverage DAY_OFF');
} finally {$db->rollback();}
$db->begin_transaction();
try {
    $db->query("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,valido_hasta,es_activo) VALUES(990001,51,$template,'HABITUAL','JUEVES','2026-01-01',NULL,1)");
    $r=$svc->resolveWorkerEffective(990001,'2026-11-19',$actor);
    $ok(($r['estado_jornada']??'')==='SCHEDULED' && ($r['effective_workplace_id']??0)===51,'no coverage keeps habitual origin');
} finally {$db->rollback();}
$db->begin_transaction();
try {
    $db->query("UPDATE op_rh_v2_worker_workplace_coverage_versions SET fecha_hasta_local_exclusiva='2026-11-22' WHERE id=$coverage");
    $newHash=hash('sha256','cancel-test');
    $db->query("INSERT INTO op_rh_v2_worker_workplace_coverage_versions(coverage_uuid,revision_no,supersedes_id,id_personal,id_home_workplace,id_home_membership_version,id_coverage_workplace,id_home_physical_station,id_coverage_physical_station,fecha_desde_local,fecha_hasta_local_exclusiva,timezone_iana,proposed_schedule_json,status,requested_by_usuario_id,requested_at_utc,approved_by_usuario_id,approved_at_utc,transition_actor_usuario_id,transition_action,motivo_solicitud,idempotency_key_hash,payload_fingerprint,recorded_at_utc) SELECT coverage_uuid,2,id,id_personal,id_home_workplace,id_home_membership_version,id_coverage_workplace,id_home_physical_station,id_coverage_physical_station,fecha_desde_local,fecha_hasta_local_exclusiva,timezone_iana,proposed_schedule_json,'CANCELLED',requested_by_usuario_id,requested_at_utc,approved_by_usuario_id,approved_at_utc,9001,'CANCEL',motivo_solicitud,'$newHash',payload_fingerprint,UTC_TIMESTAMP(6) FROM op_rh_v2_worker_workplace_coverage_versions WHERE id=$coverage"); $cancelId=(int)$db->insert_id;
    $details=$db->real_escape_string(json_encode(['cancel_effective_from_local'=>'2026-11-21']));
    $db->query("INSERT INTO op_rh_v2_turnos_audit_log(entity_type,entity_id,operacion,id_usuario_actor,id_estacion,detalle_json,recorded_at_utc) VALUES('WORKPLACE_COVERAGE',$cancelId,'CANCEL',9001,52,'$details',UTC_TIMESTAMP())");
    $before=$svc->resolveWorkerEffective(990001,$date,$actor); $after=$svc->resolveWorkerEffective(990001,'2026-11-21',$actor);
    $ok(($before['estado_jornada']??'')==='SCHEDULED' && ($before['effective_workplace_id']??0)===52 && ($after['effective_workplace_id']??0)===51,'cancellation preserves history and stops at effective boundary');
} finally {$db->rollback();}
function jwt(int $id):string {$b=static fn($s)=>rtrim(strtr(base64_encode($s),'+/','-_'),'=');$h=$b(json_encode(['alg'=>'HS256','typ'=>'JWT']));$p=$b(json_encode(['iss'=>'portal3_auth','sub'=>$id,'type'=>'access','exp'=>time()+3600]));return $h.'.'.$p.'.'.$b(hash_hmac('sha256',$h.'.'.$p,getenv('JWT_SECRET'),true));}
function snapshot(mysqli $db):array {$out=[];foreach(['op_rh_v2_jornadas_programadas','op_rh_v2_pareos_jornada','op_rh_v2_pareos_segmentos','op_rh_v2_pareos_marcaciones_asociadas','op_rh_v2_calculos_jornada','op_rh_v2_calculos_segmentos','op_rh_v2_level2_window_evaluations'] as $table)$out[$table]=$db->query("SELECT * FROM `$table` ORDER BY id")->fetch_all(MYSQLI_ASSOC);return $out;}
function request(?string $token, string $date='2026-11-20', int $worker=990001, int $station=52):array {$headers="Content-Type: application/json\r\n".($token?"Authorization: Bearer $token\r\n":'');$context=stream_context_create(['http'=>['method'=>'POST','header'=>$headers,'content'=>json_encode(['id_personal'=>$worker,'id_estacion'=>$station,'fecha_local'=>$date]),'ignore_errors'=>true,'timeout'=>15]]);$body=file_get_contents(getenv('F05_HTTP_URL'),false,$context);$line=$http_response_header[0]??'';preg_match('~HTTP/\S+ (\d+)~',$line,$m);return ['code'=>(int)($m[1]??0),'body'=>json_decode((string)$body,true)??$body];}
require_once __DIR__.'/../modelo/v2/shift/WorkplaceCoverageService.php';
try { $observed=(new WorkplaceCoverageService($db))->resolveLatestForDate(990001,$date); echo 'FIXTURE_COVERAGE_READBACK '.json_encode($observed).PHP_EOL; $diagnostic=(new WorkplaceCoverageService($db))->resolveWorkerEffective(990001,$date,['user_id'=>9001,'id_puesto'=>13,'id_gas'=>41]); echo 'FIXTURE_COVERAGE_DIAGNOSTIC '.json_encode($diagnostic).PHP_EOL; } catch (Throwable $e) { echo 'FIXTURE_COVERAGE_ERROR '.get_class($e).' '.$e->getMessage().' '.$e->getFile().':'.$e->getLine().PHP_EOL; }
$initial=snapshot($db); $unauth=request(null); if($unauth['code']!==401||snapshot($db)!==$initial)throw new RuntimeException('F05_B_FAILED '.json_encode($unauth));echo "F05_B PASS HTTP 401 snapshot unchanged\n";
$denied=request(jwt(9002));if($denied['code']!==403||snapshot($db)!==$initial)throw new RuntimeException('F05_C_FAILED '.json_encode($denied));echo "F05_C PASS HTTP 403 snapshot unchanged\n";
// Probe the actual persistence gate in isolated HTTP SAPI with both CLI flags
// set. HTTP SAPI must remain denied because the canonical gate also requires
// PHP_SAPI === 'cli'.
$gateBody=file_get_contents(getenv('F05_GATE_URL'));
$gate=json_decode((string)$gateBody,true,512,JSON_THROW_ON_ERROR);
if (($gate['sapi']??'')!=='cli-server' || ($gate['enabled']??null)!==false) throw new RuntimeException('F05_HTTP_V11_GATE_NOT_ENFORCED');
if (snapshot($db)!==$initial) throw new RuntimeException('F05_HTTP_GATE_PROBE_WROTE_RESULTS');
echo "F05_HTTP_V11_GATE PASS (real HTTP SAPI; both CLI flags enabled; no result writes)\n";
$authorized=request(jwt(9001));
if ($authorized['code']!==409 || ($authorized['body']['error']['code']??null)!=='J1_V11_HTTP_PERSISTENCE_DISABLED' || snapshot($db)!==$initial) throw new RuntimeException('F05_AUTHORIZED_V11_PREFLIGHT_FAILED '.json_encode($authorized));
echo "F05_D PASS first authorized V1.1 request returns HTTP 409 with no database changes\n";
$retry=request(jwt(9001));
if ($retry['code']!==409 || ($retry['body']['error']['code']??null)!=='J1_V11_HTTP_PERSISTENCE_DISABLED' || snapshot($db)!==$initial) throw new RuntimeException('F05_V11_REPEAT_PREFLIGHT_FAILED '.json_encode($retry));
echo "F05_D2 PASS repeated authorized V1.1 request returns HTTP 409 with identical full database snapshot\n";

// Historical V1.0 has no effective M11 V1.1 row and must retain the existing
// authorized on-demand evaluation path.
$policyCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=51 AND effective_from_local_date<='2026-11-21'")->fetch_assoc()['n'];
if ($policyCount!==0) throw new RuntimeException('F05_V10_FIXTURE_INVALID_POLICY');
$beforeV10=snapshot($db);
$legacy=request(jwt(9001),'2026-11-21',990001,51);
$afterV10=snapshot($db);
if ($legacy['code']!==200 || ($legacy['body']['data']['evaluated']??false)!==true) throw new RuntimeException('F05_V10_HTTP_REGRESSION '.json_encode($legacy));
foreach (['op_rh_v2_jornadas_programadas','op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada'] as $table) {
    if (count($afterV10[$table])!==count($beforeV10[$table])+1) throw new RuntimeException('F05_V10_EXPECTED_SINGLE_WRITE '.$table);
}
$historicalAfter=null; foreach($afterV10['op_rh_v2_level2_window_evaluations'] as $row) if(($row['evaluation_ref']??null)===$historyRef) $historicalAfter=$row;
if ($historicalAfter===null || $historicalAfter!==$beforeV10['op_rh_v2_level2_window_evaluations'][0]) throw new RuntimeException('F05_LEVEL2_HISTORY_CHANGED');
echo "F05_V10 PASS authorized historical V1.0 HTTP evaluation remains available\n";
echo "F05_AUTHORIZATION_SCOPE_AND_GATE PASS\n";

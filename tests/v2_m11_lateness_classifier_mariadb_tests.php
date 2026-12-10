<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__.'/../modelo/v2/journey/AutomaticLatenessClassifier.php';

$socket = getenv('M11_TEST_SOCKET');
if (!is_string($socket) || !preg_match('~\A/tmp/checador-batch-validation-[A-Za-z0-9]+/mysql\.sock\z~D', $socket)
    || is_link($socket) || filetype($socket) !== 'socket' || fileowner($socket) !== posix_geteuid()) {
    throw new RuntimeException('M11_TEST_SOCKET_INVALID');
}
$root = dirname($socket);
$stat = stat($root);
if (realpath($root) !== $root || $stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0077) !== 0) throw new RuntimeException('M11_TEST_ROOT_INVALID');
$db = new mysqli('localhost', 'root', '', 'm11_synthetic', 0, $socket);
$identity = $db->query('SELECT DATABASE() db,@@datadir datadir,@@socket socket,@@port port,@@skip_networking disabled,@@pid_file pid_file')->fetch_assoc();
if ($identity['db'] !== 'm11_synthetic' || realpath($identity['datadir']) !== $root.'/data'
    || $identity['socket'] !== $socket || (int)$identity['port'] !== 0 || (int)$identity['disabled'] !== 1
    || realpath(dirname($identity['pid_file'])) !== $root) throw new RuntimeException('M11_TEST_INSTANCE_INVALID');
$pid=(int)trim((string)file_get_contents($identity['pid_file']));
$cmd=str_replace("\0",' ',(string)file_get_contents('/proc/'.$pid.'/cmdline'));
if ($pid<2 || !str_contains($cmd,'--datadir='.$root.'/data') || !str_contains($cmd,'--socket='.$socket)
    || !str_contains($cmd,'--skip-networking') || !str_contains($cmd,'--port=0')) throw new RuntimeException('M11_TEST_PROCESS_INVALID');

$incidenceRules = json_encode([
    'AUTHORIZED_LATENESS' => true, 'AUTHORIZED_EARLY_DEPARTURE' => true,
    'VACATION' => true, 'PERMISSION' => true, 'DISABILITY' => true, 'OFFICIAL_MISSION' => true,
], JSON_THROW_ON_ERROR);
$stmtPolicy = $db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions
    (workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,
     incidence_authorization_rules_json,actor_portal_user_id,source,idempotency_key)
    VALUES (1,1,'2026-01-01','UTC',20,5,?,1,'TEST','m11-classifier-1'),
           (1,2,'2026-11-02','UTC',0,5,?,1,'TEST','m11-classifier-2')");
$stmtPolicy->bind_param('ss', $incidenceRules, $incidenceRules);
$stmtPolicy->execute();
$stmtPolicy->close();
$db->query("INSERT INTO op_rh_v2_dispositivos (id,uuid_dispositivo,id_estacion,nombre) VALUES (1,'test-device',1,'test')");
$db->query("INSERT INTO op_rh_v2_marcaciones_crudas (id,event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,ocurrido_at_utc,recibido_at_utc) VALUES (1,'test-event',1,1,'test',1,'2026-11-01 06:35:00','2026-11-01 06:35:00',UTC_TIMESTAMP())");
$db->query("INSERT INTO op_rh_v2_pareos_segmentos (id,id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,estado_segmento) VALUES (1,1,1,1,'PARTIAL_MISSING_OUT')");
$db->query("INSERT INTO op_rh_v2_calculos_segmentos (id,id_calculo_jornada,id_pareo_segmento,ordinal_segmento,tipo_segmento,estado_segmento,delta_llegada_segundos) VALUES (1,1,1,1,'WORK','PARTIAL_DATA',2100)");
$classifier = new \modelo\v2\journey\AutomaticLatenessClassifier($db);
$n=0;
$check=static function(bool $ok,string $name) use (&$n):void {if(!$ok) throw new RuntimeException('FAIL '.$name); $n++; echo "PASS $name\n";};
$result=$classifier->classify(1);
$check($result['estado_retardo_automatico']==='RETARDO' && $result['tolerancia_retardo_segundos']===1200 && $result['id_marcacion_entrada']===1,'M11 actual policy, entry and 06:35 delta');
foreach ([-600,0,1199,1200,1201] as $delta) {
    $db->query('UPDATE op_rh_v2_calculos_segmentos SET delta_llegada_segundos='.(int)$delta.' WHERE id=1');
    $result=$classifier->classify(1);
    $check($result['estado_retardo_automatico']===($delta>1200?'RETARDO':'SIN_RETARDO'),'boundary delta='.$delta);
}
$db->query("INSERT INTO op_rh_v2_jornadas_programadas (id,id_personal,id_estacion,fecha_jornada_local,scheduled_start_utc) VALUES (2,1,1,'2026-11-02','2026-11-02 06:00:00')");
$db->query("INSERT INTO op_rh_v2_pareos_jornada (id,id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,estado_pareo,estado_completitud_l2) VALUES (2,2,1,1,'2026-11-02','PENDING_SYNC_COMPLETION','PENDING_SYNC_COMPLETION')");
$db->query("INSERT INTO op_rh_v2_calculos_jornada (id,id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,estado_calculo,fingerprint_ejecucion) VALUES (2,2,2,1,1,'2026-11-02','PENDING_SYNC',REPEAT('c',64))");
$db->query("INSERT INTO op_rh_v2_pareos_segmentos (id,id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,estado_segmento) VALUES (2,2,1,1,'PARTIAL_MISSING_OUT')");
$db->query("INSERT INTO op_rh_v2_calculos_segmentos (id,id_calculo_jornada,id_pareo_segmento,ordinal_segmento,tipo_segmento,estado_segmento,delta_llegada_segundos) VALUES (2,2,2,1,'WORK','PARTIAL_DATA',1)");
$result=$classifier->classify(2);
$check($result['estado_retardo_automatico']==='PROVISIONAL' && $result['tolerancia_retardo_segundos']===0 && $result['id_politica_m11']!==$classifier->classify(1)['id_politica_m11'],'future policy and open window provisional');
$check(\modelo\v2\journey\AutomaticLatenessClassifier::provisionalIndicator('PROVISIONAL',$result['id_politica_m11'],$result['id_marcacion_entrada'],1,$result['tolerancia_retardo_segundos'])==='POSIBLE_RETARDO','provisional over tolerance is surfaced separately');
$check(\modelo\v2\journey\AutomaticLatenessClassifier::provisionalIndicator('PROVISIONAL',2,1,1200,1200)==='SIN_POSIBLE_RETARDO','provisional exact tolerance is not a possible lateness');
$check(\modelo\v2\journey\AutomaticLatenessClassifier::provisionalIndicator('PROVISIONAL',2,1,1199,1200)==='SIN_POSIBLE_RETARDO','provisional within tolerance is not a possible lateness');
$check(\modelo\v2\journey\AutomaticLatenessClassifier::provisionalIndicator('PROVISIONAL',null,1,1201,1200)===null && \modelo\v2\journey\AutomaticLatenessClassifier::provisionalIndicator('RETARDO',2,1,1201,1200)===null,'provisional indicator requires complete provenance and never replaces final state');
$db->query("INSERT INTO op_rh_v2_jornadas_programadas (id,id_personal,id_estacion,fecha_jornada_local,scheduled_start_utc) VALUES (3,1,1,'2026-11-03','2026-11-03 06:00:00'),(4,1,2,'2026-11-03','2026-11-03 06:00:00')");
$db->query("INSERT INTO op_rh_v2_pareos_jornada (id,id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,estado_pareo,estado_completitud_l2) VALUES (3,3,1,1,'2026-11-03','PARTIAL_MISSING_OUT','VERIFIED'),(4,4,1,2,'2026-11-03','AMBIGUOUS_PAIRING','VERIFIED')");
$db->query("INSERT INTO op_rh_v2_calculos_jornada (id,id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,estado_calculo,fingerprint_ejecucion) VALUES (3,3,3,1,1,'2026-11-03','PARTIAL_DATA',REPEAT('e',64)),(4,4,4,1,2,'2026-11-03','AMBIGUOUS',REPEAT('f',64))");
$db->query("INSERT INTO op_rh_v2_pareos_segmentos (id,id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,estado_segmento) VALUES (3,3,1,1,'PARTIAL_MISSING_OUT')");
$db->query("INSERT INTO op_rh_v2_calculos_segmentos (id,id_calculo_jornada,id_pareo_segmento,ordinal_segmento,tipo_segmento,estado_segmento,delta_llegada_segundos) VALUES (3,3,3,1,'WORK','PARTIAL_DATA',1)");
$zero=$classifier->classify(3);$missing=$classifier->classify(4);
$check($zero['estado_retardo_automatico']==='RETARDO' && $zero['tolerancia_retardo_segundos']===0,'zero tolerance and one second with verified entry');
$check($missing['estado_retardo_automatico']==='INDETERMINADO' && $missing['id_politica_m11']===null,'missing policy fails closed');
$db->query("INSERT INTO op_rh_v2_jornadas_programadas (id,id_personal,id_estacion,fecha_jornada_local,scheduled_start_utc) VALUES (5,1,1,'2026-11-04','2026-11-04 06:00:00')");
$db->query("INSERT INTO op_rh_v2_pareos_jornada (id,id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,estado_pareo,estado_completitud_l2) VALUES (5,5,1,1,'2026-11-04','AMBIGUOUS_PAIRING','VERIFIED')");
$db->query("INSERT INTO op_rh_v2_calculos_jornada (id,id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,estado_calculo,fingerprint_ejecucion) VALUES (5,5,5,1,1,'2026-11-04','AMBIGUOUS',REPEAT('9',64))");
$db->query("INSERT INTO op_rh_v2_pareos_segmentos (id,id_pareo_jornada,ordinal_segmento,estado_segmento) VALUES (5,5,1,'AMBIGUOUS_PAIRING')");
$db->query("INSERT INTO op_rh_v2_calculos_segmentos (id,id_calculo_jornada,id_pareo_segmento,ordinal_segmento,tipo_segmento,estado_segmento) VALUES (5,5,5,1,'WORK','AMBIGUOUS')");
$ambiguous=$classifier->classify(5);
$check($ambiguous['estado_retardo_automatico']==='INDETERMINADO' && $ambiguous['id_marcacion_entrada']===null,'ambiguous or unclassified entry cannot be late');
require_once __DIR__.'/../modelo/v2/journey/JourneyExecutionCoordinator.php';
$lockName=substr(\JourneyExecutionCoordinator::lockName(1,1,'2026-11-01'),0,64);
$stmt=$db->prepare('SELECT GET_LOCK(?,0) acquired'); $stmt->bind_param('s',$lockName); $stmt->execute();
$check((int)$stmt->get_result()->fetch_assoc()['acquired']===1,'worker lock acquired'); $stmt->close();
$first=$classifier->persistUnderWorkerLock(1,1,1,'2026-11-01');
$repeat=$classifier->persistUnderWorkerLock(1,1,1,'2026-11-01');
$check($first['estado_retardo_automatico']==='RETARDO' && $repeat['is_existing'] && $repeat['id_evaluacion']===$first['id_evaluacion'],'persisted and idempotent');
$stored=$db->query('SELECT estado_retardo_automatico,estado_evaluacion,id_marcacion_entrada FROM op_rh_v2_evaluaciones_administrativas WHERE id='.(int)$first['id_evaluacion'])->fetch_assoc();
$check($stored['estado_retardo_automatico']==='RETARDO' && $stored['estado_evaluacion']==='NORMAL_COMPLETED' && (int)$stored['id_marcacion_entrada']===1,'readback retains administrative state');
$db->query("INSERT INTO op_rh_v2_incidencias_maestro (id,uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES (1,'m11-justification',1,'AUTHORIZED_LATENESS','WORKER','2026-11-01','2026-11-01','PENDING_APPROVAL',1)");
$db->query("INSERT INTO op_rh_v2_incidencias_revisiones (id,id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id) VALUES (1,1,1,'PENDING_APPROVAL',10)");
$pendingJustification=$classifier->persistUnderWorkerLock(1,1,1,'2026-11-01');
$check($pendingJustification['is_existing'] && $pendingJustification['estado_retardo_automatico']==='RETARDO','pending justification does not erase lateness');
$db->query("INSERT INTO op_rh_v2_incidencias_revisiones (id,id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11) VALUES (2,1,2,'ACTIVE','Synthetic approved lateness authorization',10,11,1)");
$db->query("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='ACTIVE',revision_actual=2 WHERE id=1");
$staleCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n'];
try { $classifier->persistUnderWorkerLock(1,1,1,'2026-11-01'); throw new RuntimeException('STALE_CONTEXT_ACCEPTED'); }
catch (RuntimeException $e) { if($e->getMessage()!=='LATENESS_ADMIN_CONTEXT_STALE')throw $e; $check((int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n']===$staleCount,'new authorization requires canonical administrative evaluation'); }
require_once __DIR__.'/../modelo/v2/journey/AdministrativeEvaluationService.php';
$admin=new \modelo\v2\journey\AdministrativeEvaluationService($db);
$humanEval=$admin->evaluateCalculationRevision(1,['enforce_p3g_human_falta_gate'=>true]);
$withJustification=$classifier->persistUnderWorkerLock(1,1,1,'2026-11-01');
$linkCount=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$withJustification['id_evaluacion'])->fetch_assoc()['n'];
$check($withJustification['estado_retardo_automatico']==='RETARDO' && $linkCount===1 && count($humanEval['incidencias_aplicaciones_ids'])===1,'authorized incidence link retained without erasing lateness');
$db->query("INSERT INTO op_rh_v2_incidencias_revisiones (id,id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id) VALUES (3,1,3,'CANCELLED',10,11)");
$db->query("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='CANCELLED',revision_actual=3 WHERE id=1");
try { $classifier->persistUnderWorkerLock(1,1,1,'2026-11-01'); throw new RuntimeException('REVOKED_CONTEXT_ACCEPTED'); }
catch (RuntimeException $e) { if($e->getMessage()!=='LATENESS_ADMIN_CONTEXT_STALE')throw $e; $check(true,'revoked incidence cannot be copied as current'); }
$next=(int)$db->query('SELECT MAX(revision_numero)+1 n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=1')->fetch_assoc()['n'];
$db->query("INSERT INTO op_rh_v2_evaluaciones_administrativas (id_jornada_programada,id_calculo_jornada,id_personal,id_estacion,fecha_jornada_local,revision_numero,estado_evaluacion,estado_revision_humana,fingerprint_ejecucion) VALUES (1,1,1,1,'2026-11-01',$next,'FALTA','NOT_REQUIRED',REPEAT('d',64))");
$countBefore=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n'];
$preserved=$classifier->persistUnderWorkerLock(1,1,1,'2026-11-01');
$check(($preserved['status']??'')==='HUMAN_FALTA_PRESERVED' && (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas')->fetch_assoc()['n']===$countBefore,'existing FALTA preserved without automatic decision');
$pending=$classifier->persistUnderWorkerLock(2,1,1,'2026-11-02');
$pendingRow=$db->query('SELECT estado_evaluacion,estado_revision_humana FROM op_rh_v2_evaluaciones_administrativas WHERE id='.(int)$pending['id_evaluacion'])->fetch_assoc();
$check($pendingRow['estado_evaluacion']==='REVIEW_REQUIRED' && $pendingRow['estado_revision_humana']==='PENDING_REVIEW','automatic identity creates no FALTA or human approval');
$check(($pending['indicacion_retardo_provisional']??null)==='POSIBLE_RETARDO' && ($pending['estado_retardo_automatico']??null)==='PROVISIONAL','persisted provisional API result carries possible-lateness projection');
try { $classifier->persistUnderWorkerLock(2,1,2,'2026-11-02'); throw new RuntimeException('INCORRECT_SCOPE_ACCEPTED'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='LATENESS_SCOPE_INVALID') throw $e; $check(true,'incorrect station denied'); }
$stmt=$db->prepare('SELECT RELEASE_LOCK(?) released'); $stmt->bind_param('s',$lockName); $stmt->execute();
$check((int)$stmt->get_result()->fetch_assoc()['released']===1,'worker lock released'); $stmt->close();
echo "CLASSIFIER_ONLY_RESULT=$n/$n\n";

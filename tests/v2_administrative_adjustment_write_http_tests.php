<?php
declare(strict_types=1);

// Included by the isolated authenticated M11 HTTP fixture after its canonical
// batch has generated a synthetic shift and P2 calculation.
if (!isset($db, $request, $jwt, $assert, $shiftId, $effectiveA, $localityA, $physicalA, $managerA, $noPermissionActor, $tokenA, $tokenB, $tokenDenied)) {
    throw new RuntimeException('B03_HTTP_FIXTURE_CONTEXT_MISSING');
}
if ((int)$shiftId < 1) throw new RuntimeException('B03_CANONICAL_SHIFT_FIXTURE_MISSING');
$calcB03 = $db->query("SELECT id FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada=".(int)$shiftId." ORDER BY revision_numero DESC,id DESC LIMIT 1")->fetch_assoc();
if (!$calcB03) throw new RuntimeException('B03_CANONICAL_CALCULATION_FIXTURE_MISSING');
$calcIdB03 = (int)$calcB03['id'];

$db->query("INSERT INTO modulos_dpto_operativo(clave,nombre,activo) VALUES('checador-v2-ajustes','B03 isolated adjustment facade',1)");
$moduleB03 = (int)$db->insert_id;
$supportedB03 = json_encode([(int)$physicalA], JSON_THROW_ON_ERROR);
$configB03 = $db->prepare("INSERT INTO tb_modulos_config(modulo_key,tipo,estaciones_soportadas,tipo_departamento,allow_all,activo) VALUES('checador-v2-ajustes','stations_only',?,'localidades',0,1)");
$configB03->bind_param('s', $supportedB03); $configB03->execute(); $configB03->close();
$grantB03 = $db->prepare('INSERT INTO modulos_puestos_do(id_modulo,id_puesto,leer,crear,editar,eliminar,descargar) VALUES(?,6,1,0,1,0,0)');
$grantB03->bind_param('i', $moduleB03); $grantB03->execute(); $grantB03->close();
$denyB03 = $db->prepare('INSERT INTO modulos_usuarios_do(id_modulo,id_usuario,leer,crear,editar,eliminar,descargar) VALUES(?,?,0,0,0,0,0)');
$denyB03->bind_param('ii', $moduleB03, $noPermissionActor); $denyB03->execute(); $denyB03->close();

$uriB03 = '/api/v2/administrative-adjustments';
$baseB03 = ['worker_id'=>991301,'workplace_id'=>(int)$localityA,'work_date'=>$effectiveA,'journey_id'=>(int)$shiftId,'calculation_revision_id'=>$calcIdB03];
$missingEntry = $baseB03 + ['operation'=>'MISSING_ENTRY','reason'=>'Synthetic authorized omission review'];
$keyEntry = 'b03-missing-entry-' . bin2hex(random_bytes(5));
$writeEntry = $request('POST',$uriB03,$missingEntry,$tokenA,$keyEntry);
$assert($writeEntry['status']===201 && ($writeEntry['json']['data']['adjustment_status']??null)==='ACTIVE','B03 authenticated manager records missing-entry adjustment');
$entryUuid = (string)($writeEntry['json']['data']['adjustment_uuid']??'');
$rowEntry = $db->prepare('SELECT id,uuid_ajuste,revision_numero,estado_ajuste,tipo_ajuste,id_jornada_programada,id_calculo_jornada,motivo_ajuste,creado_por_usuario_id,aprobado_por_usuario_id FROM op_rh_v2_ajustes_administrativos WHERE uuid_ajuste=?');
$rowEntry->bind_param('s',$entryUuid);$rowEntry->execute();$sqlEntry=$rowEntry->get_result()->fetch_assoc();$rowEntry->close();
$linkedEntry = $sqlEntry ? (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_ajustes WHERE id_ajuste_administrativo='.(int)$sqlEntry['id'])->fetch_assoc()['n'] : 0;
$assert($entryUuid!=='' && $sqlEntry!==null && (int)$sqlEntry['creado_por_usuario_id']===(int)$managerA && (int)$sqlEntry['aprobado_por_usuario_id']===(int)$managerA && $sqlEntry['tipo_ajuste']==='OVERRIDE_STATUS' && (int)$sqlEntry['id_jornada_programada']===(int)$shiftId && (int)$sqlEntry['id_calculo_jornada']===$calcIdB03 && $linkedEntry===1,'B03 SQL readback ties adjustment and derived evaluation to authenticated actor and exact shift/calculation');
$beforeReplay=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_ajustes_administrativos')->fetch_assoc()['n'];
$replayEntry=$request('POST',$uriB03,$missingEntry,$tokenA,$keyEntry);
$assert($replayEntry['status']===200 && ($replayEntry['json']['data']['idempotent_replay']??false)===true && (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_ajustes_administrativos')->fetch_assoc()['n']===$beforeReplay,'B03 idempotency key replays exact adjustment without duplicate revision');
$conflictBody=$missingEntry;$conflictBody['reason']='Changed payload under existing idempotency key';
$conflictEntry=$request('POST',$uriB03,$conflictBody,$tokenA,$keyEntry);
$assert($conflictEntry['status']===409 && ($conflictEntry['json']['code']??'')==='IDEMPOTENCY_CONFLICT','B03 rejects divergent payload for an existing idempotency key');
$unauthorized=$request('POST',$uriB03,$missingEntry,$tokenDenied,'b03-denied-'.bin2hex(random_bytes(3)));
$assert($unauthorized['status']===403,'B03 direct ACL denial is preserved despite position-level grant');
$crossStation=$request('POST',$uriB03,$missingEntry,$tokenB,'b03-cross-station-'.bin2hex(random_bytes(3)));
$assert($crossStation['status']===403,'B03 rejects authenticated actor outside the configured workplace scope');

$missingExit=$baseB03+['operation'=>'MISSING_EXIT','reason'=>'Synthetic authorized omission review'];
$writeExit=$request('POST',$uriB03,$missingExit,$tokenA,'b03-missing-exit-'.bin2hex(random_bytes(5)));
$assert($writeExit['status']===201 && ($writeExit['json']['data']['adjustment_status']??null)==='ACTIVE','B03 records missing-exit decision without creating a raw punch');

$correction=$baseB03+['operation'=>'CORRECTION','reason'=>'Synthetic interpreted entry correction','previous_adjustment_uuid'=>$entryUuid,'interpreted_entry_at_utc'=>$effectiveA.'T06:10:00Z'];
$concurrentKey='b03-concurrent-correction-'.bin2hex(random_bytes(5));
$concurrentBody=json_encode($correction,JSON_THROW_ON_ERROR);
$concurrentUrlA=rtrim((string)getenv('CHECADOR_TEST_HTTP_BASE'),'/').$uriB03;
$concurrentUrlB=rtrim((string)getenv('CHECADOR_TEST_HTTP_BASE_B'),'/').$uriB03;
$curlArgs=static fn(string $url):array=>['curl','-sS','-X','POST','-H','Content-Type: application/json','-H','Authorization: Bearer '.$tokenA,'-H','Idempotency-Key: '.$concurrentKey,'--data',$concurrentBody,'--write-out',"\n%{http_code}",$url];
$pipesA=[];$pipesB=[];
$procA=proc_open($curlArgs($concurrentUrlA),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipesA);
$procB=proc_open($curlArgs($concurrentUrlB),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipesB);
if(!is_resource($procA)||!is_resource($procB))throw new RuntimeException('B03_CONCURRENT_HTTP_CLIENT_FAILED');
fclose($pipesA[0]);fclose($pipesB[0]);$outA=stream_get_contents($pipesA[1]);$errA=stream_get_contents($pipesA[2]);$outB=stream_get_contents($pipesB[1]);$errB=stream_get_contents($pipesB[2]);
fclose($pipesA[1]);fclose($pipesA[2]);fclose($pipesB[1]);fclose($pipesB[2]);$exitA=proc_close($procA);$exitB=proc_close($procB);
$decodeCurl=static function(string $raw):array{$pos=strrpos($raw,"\n");$json=$pos===false?'':substr($raw,0,$pos);$status=$pos===false?0:(int)substr($raw,$pos+1);return ['status'=>$status,'json'=>json_decode($json,true)];};
$concurrentA=$decodeCurl((string)$outA);$concurrentB=$decodeCurl((string)$outB);
$writeCorrection=$concurrentA['status']===201?$concurrentA:$concurrentB;
$correctionUuid=(string)($writeCorrection['json']['data']['adjustment_uuid']??'');
$assert($exitA===0&&$exitB===0&&in_array($concurrentA['status'],[200,201],true)&&in_array($concurrentB['status'],[200,201],true)&&array_sum([$concurrentA['status']===201?1:0,$concurrentB['status']===201?1:0])===1&&$correctionUuid!==''&&($writeCorrection['json']['data']['adjustment_status']??null)==='ACTIVE','B03 concurrent correction across two HTTP workers serializes to one append and one idempotent replay');
$revoke=$baseB03+['operation'=>'REVOCATION','reason'=>'Synthetic authorized revocation','previous_adjustment_uuid'=>$correctionUuid];
$writeRevoke=$request('POST',$uriB03,$revoke,$tokenA,'b03-revoke-'.bin2hex(random_bytes(5)));
$assert($writeRevoke['status']===201 && ($writeRevoke['json']['data']['adjustment_status']??null)==='CANCELLED','B03 revocation appends a cancelled revision and triggers reevaluation');
$history=$db->prepare('SELECT a.revision_numero,a.estado_ajuste,a.tipo_ajuste,a.id_ajuste_anterior,a.hora_interpretada_entrada_utc,a.creado_por_usuario_id FROM op_rh_v2_ajustes_administrativos a WHERE a.uuid_ajuste_logico=(SELECT uuid_ajuste_logico FROM op_rh_v2_ajustes_administrativos WHERE uuid_ajuste=?) ORDER BY a.revision_numero');
$history->bind_param('s',$entryUuid);$history->execute();$historyRows=$history->get_result()->fetch_all(MYSQLI_ASSOC);$history->close();
$assert(count($historyRows)===3 && $historyRows[0]['estado_ajuste']==='SUPERSEDED' && $historyRows[1]['estado_ajuste']==='SUPERSEDED' && $historyRows[2]['estado_ajuste']==='CANCELLED' && $historyRows[1]['tipo_ajuste']==='INTERPRETED_ENTRY_TIME' && $historyRows[1]['hora_interpretada_entrada_utc']!==null,'B03 correction/revocation preserve append-only revision lineage and interpreted time');
$rawCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=991301 AND id_estacion_resuelta=".(int)$localityA)->fetch_assoc()['n'];
$assert($rawCount===0,'B03 administrative omissions/corrections do not create physical raw PunchEvents');
$exitUuid=(string)($writeExit['json']['data']['adjustment_uuid']??'');
$beforeAtomicFailure=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_ajustes_administrativos')->fetch_assoc()['n'];
$db->query("CREATE TRIGGER b03_test_force_evaluation_failure BEFORE INSERT ON op_rh_v2_evaluaciones_administrativas FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='B03_FORCED_EVALUATION_FAILURE'");
$rollbackCorrection=$baseB03+['operation'=>'CORRECTION','reason'=>'Synthetic rollback verification','previous_adjustment_uuid'=>$exitUuid,'interpreted_exit_at_utc'=>$effectiveA.'T14:00:00Z'];
$rollbackResponse=$request('POST',$uriB03,$rollbackCorrection,$tokenA,'b03-rollback-'.bin2hex(random_bytes(5)));
$db->query('DROP TRIGGER b03_test_force_evaluation_failure');
$afterAtomicFailure=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_ajustes_administrativos')->fetch_assoc()['n'];
$exitStillActive=$db->prepare("SELECT estado_ajuste FROM op_rh_v2_ajustes_administrativos WHERE uuid_ajuste=?");$exitStillActive->bind_param('s',$exitUuid);$exitStillActive->execute();$exitState=$exitStillActive->get_result()->fetch_assoc()['estado_ajuste']??null;$exitStillActive->close();
$atomicRollbackPassed=$rollbackResponse['status']===500 && $beforeAtomicFailure===$afterAtomicFailure && $exitState==='ACTIVE';
$assert($atomicRollbackPassed,'B03 evaluation failure rolls back both appended revision and prior-state transition');
if(!$atomicRollbackPassed) echo 'B03_ROLLBACK_READBACK '.json_encode(['http_status'=>$rollbackResponse['status'],'code'=>$rollbackResponse['json']['code']??null,'adjustment_count_before'=>$beforeAtomicFailure,'adjustment_count_after'=>$afterAtomicFailure,'predecessor_state_after'=>$exitState],JSON_UNESCAPED_SLASHES).PHP_EOL;
echo 'B03_HTTP_SQL_READBACK ' . json_encode(['worker_id'=>991301,'workplace_id'=>$localityA,'work_date'=>$effectiveA,'journey_id'=>$shiftId,'calculation_id'=>$calcIdB03,'entry'=>$writeEntry['json']['data']??null,'exit'=>$writeExit['json']['data']??null,'correction'=>$writeCorrection['json']['data']??null,'revocation'=>$writeRevoke['json']['data']??null,'entry_revision_history'=>$historyRows,'raw_punch_count'=>$rawCount],JSON_UNESCAPED_SLASHES) . PHP_EOL;

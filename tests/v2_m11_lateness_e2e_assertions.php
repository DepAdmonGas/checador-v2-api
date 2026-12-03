<?php
// Batch integration assertions against persisted canonical J1/J2 E2E rows.
require_once getenv('E2E_API_ROOT').'/scripts/JourneyBatchProcessor.php';
require_once getenv('E2E_API_ROOT').'/scripts/journey_batch_runtime.php';
$serviceContext=['principal_type'=>'SERVICE','service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[$station]];
$runM11Batch=static function(int $worker,string $workDate) use($db,$station,$serviceContext):array {
    return journeyBatchProcessScope($db,['worker'=>$worker,'station'=>$station,'date'=>$workDate],true,$serviceContext,$workDate);
};
$getCalculation=static function(int $worker,string $workDate) use($db,$station):array {
    $stmt=$db->prepare('SELECT c.id FROM op_rh_v2_calculos_jornada c WHERE c.id_personal=? AND c.id_estacion=? AND c.fecha_jornada_local=? ORDER BY c.revision_numero DESC LIMIT 1');
    $stmt->bind_param('iis',$worker,$station,$workDate);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$row)throw new RuntimeException('M11_E2E_CALCULATION_MISSING');
    return $row;
};
$snapshotCounts=static function(int $worker,string $workDate) use($db,$station):array {
    $stmt=$db->prepare('SELECT (SELECT COUNT(*) FROM op_rh_v2_jornadas_programadas WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=?) shifts,(SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=?) j1,(SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=?) j2,(SELECT COUNT(*) FROM op_rh_v2_evaluaciones_administrativas WHERE id_personal=? AND id_estacion=? AND fecha_jornada_local=?) admin');
    $stmt->bind_param('iisiisiisiis',$worker,$station,$workDate,$worker,$station,$workDate,$worker,$station,$workDate,$worker,$station,$workDate);
    $stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();return array_map('intval',$row);
};

$baseCalc=$getCalculation(990001,$date);$baseCounts=$snapshotCounts(990001,$date);
$baseResult=$runM11Batch(990001,$date);$baseAfterFirst=$snapshotCounts(990001,$date);$baseRepeat=$runM11Batch(990001,$date);$baseAfter=$snapshotCounts(990001,$date);
$baseAuto=$baseResult['automatic_lateness']??[];$baseRepeatAuto=$baseRepeat['automatic_lateness']??[];
if(($baseResult['status']??null)!=='EXECUTED'||($baseAuto['estado_retardo_automatico']??null)!=='SIN_RETARDO'
    ||empty($baseRepeatAuto['is_existing'])||$baseAuto['id_evaluacion']!==$baseRepeatAuto['id_evaluacion']
    ||$baseCounts['shifts']!==$baseAfter['shifts']||$baseCounts['j1']!==$baseAfter['j1']||$baseCounts['j2']!==$baseAfter['j2']
    ||$baseAfterFirst!==$baseAfter||$baseAfter['admin']!==$baseCounts['admin']+1)
    throw new RuntimeException('M11_E2E_CLOSED_IDEMPOTENCE_FAILED '.json_encode([$baseResult,$baseRepeat,$baseCounts,$baseAfterFirst,$baseAfter]));
echo 'M11_E2E_CLOSED_IDEMPOTENCE_PASS '.json_encode(['calculation_id'=>$baseCalc['id'],'result'=>$baseAuto,'counts'=>$baseAfter]).PHP_EOL;

$lateCalc=$getCalculation(990006,$date2);$lateResult=$runM11Batch(990006,$date2);$lateAuto=$lateResult['automatic_lateness']??[];
if(($lateResult['status']??null)!=='EXECUTED'||($lateResult['level2']??null)!=='VERIFIED'||($lateAuto['estado_retardo_automatico']??null)!=='RETARDO')
    throw new RuntimeException('M11_E2E_CLOSED_LATE_FAILED '.json_encode($lateResult));
echo 'M11_E2E_CLOSED_LATE_BATCH_PASS '.json_encode(['calculation_id'=>$lateCalc['id'],'result'=>$lateAuto]).PHP_EOL;

$nightCalc=$getCalculation(990004,$date2);$nightResult=$runM11Batch(990004,$date2);$nightAuto=$nightResult['automatic_lateness']??[];
if(($nightResult['status']??null)!=='EXECUTED'||($nightAuto['estado_retardo_automatico']??null)!=='SIN_RETARDO')
    throw new RuntimeException('M11_E2E_NIGHT_FAILED '.json_encode($nightResult));
echo 'M11_E2E_NIGHT_BATCH_PASS '.json_encode(['calculation_id'=>$nightCalc['id'],'result'=>$nightAuto]).PHP_EOL;

$partialCalc=$getCalculation(990005,$date);$partialResult=$runM11Batch(990005,$date);$partialAuto=$partialResult['automatic_lateness']??[];
if(($partialResult['status']??null)!=='EXECUTED'||($partialAuto['estado_retardo_automatico']??null)!=='RETARDO')
    throw new RuntimeException('M11_E2E_ENTRY_WITHOUT_EXIT_FAILED '.json_encode($partialResult));
$partialState=$db->query('SELECT c.estado_calculo,c.segundos_trabajados_totales FROM op_rh_v2_calculos_jornada c WHERE c.id='.(int)$partialCalc['id'])->fetch_assoc();
if(($partialState['estado_calculo']??null)!=='PARTIAL_DATA'||$partialState['segundos_trabajados_totales']!==null)
    throw new RuntimeException('M11_E2E_INCOMPLETE_JOURNEY_CHANGED '.json_encode($partialState));
echo 'M11_E2E_ENTRY_WITHOUT_EXIT_BATCH_PASS '.json_encode(['calculation_id'=>$partialCalc['id'],'result'=>$partialAuto,'j2'=>$partialState]).PHP_EOL;

<?php
declare(strict_types=1);

// Included only by the isolated DAY_OFF runner. Keys label the reported punches,
// while all database IDs, schedules and timestamps are synthetic.
if (!isset($db, $socket)) throw new RuntimeException('ISOLATED_FIXTURE_REQUIRED');
TestMariaDbIsolationGuard::assertConnection($db,$socket);
$site=dayOffCreateStation($db,990890,'Synthetic late competition');
$loc=$site['locality'];
$origin=$site['physical'];
$ids=[];
$event=static function(int $worker,int $label,string $day,string $time) use($db,$origin,&$ids): int {
    return $ids[$label]=dayOffPunch($db,$worker,$origin,$day,$time,"late-$label");
};
$seed=static function(int $worker,string $day,array $labels,bool $closed=false) use($db,$loc,$event): array {
    $next=(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    dayOffAssign($db,$worker,$loc,$day,dayOffTemplate($db,"L-$worker-$day",'08:00:00','14:00:00'),$next);
    $shift=dayOffMaterialize($db,$worker,$loc,$day,'SCHEDULED',['start_utc'=>"$day 14:00:00",'end_utc'=>"$day 20:00:00"]);
    $state=$closed?'EXACT_PAIR':'PARTIAL_MISSING_OUT';
    $pair=dayOffExec($db,"INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES(?,?,?,?,1,'v2.5-p1-v11','UNKNOWN',?,?)",'iiisss',[$shift,$worker,$loc,$day,$state,hash('sha256',"late-$shift")]);
    $raw=[];
    foreach($labels as $i=>$label) $raw[]=$event($worker,$label,$day,sprintf('%02d:00:00',8+$i));
    $exit=$closed?end($raw):null;
    $seg=dayOffExec($db,"INSERT INTO op_rh_v2_pareos_segmentos(id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento) VALUES(?,1,?,?,?)",'iiis',[$pair,$raw[0],$exit,$state]);
    foreach($raw as $id) dayOffExec($db,"INSERT INTO op_rh_v2_pareos_marcaciones_asociadas(id_pareo_jornada,id_pareo_segmento,id_marcacion_cruda,rol_marcacion) VALUES(?,?,?,?)",'iiis',[$pair,$seg,$id,$id===$exit?'EXIT':($id===$raw[0]?'ENTRY':'SURPLUS')]);
    return [$shift,$pair];
};
$plan=static function(int $worker,string $day) use($db,$loc):array {
    try {return journeyProcessorDryRun($db,$worker,$loc,$day)['plan'];}
    catch(RuntimeException $e){
        if($e->getMessage()!=='J1_LATE_EXIT_EVIDENCE_CONFLICT') throw $e;
        return ['blockers'=>[$e->getMessage()]];
    }
};
$a=990890; $b=990891;
foreach([$a,$b] as $worker) dayOffWorker($db,$worker,$loc);
$nov='2026-11-30'; $one='2026-12-01'; $two='2026-12-02'; $three='2026-12-03'; $rest='2026-12-04';
[$nine]=$seed($a,$nov,[29]);
$seed($a,$one,[41,51],true);
[$twenty]=$seed($a,$two,[53]);
$seed($a,$three,[64,70],true);
dayOffAssign($db,$a,$loc,$rest);
$four=[$event($a,61,$two,'19:34:52'),$event($a,72,$rest,'08:00:00'),$event($a,75,$rest,'15:00:00'),$event($a,108,'2026-12-06','12:00:00')];
foreach([$nov=>$nine,$two=>$twenty] as $day=>$shift){
    $edge=(new DateTimeImmutable("$day 20:00:00"))->modify('+4 hours')->format('Y-m-d H:i:s');
    $result=JourneyLateExitEligibility::lateEvents($db,$a,$origin,$edge,$shift);
    dayOffAssert(($result['conflict_ids']??[])===$four && $plan($a,$day)['blockers']===['J1_LATE_EXIT_EVIDENCE_CONFLICT'],"OPEN_AMBIGUOUS_$day");
}
foreach([$one,$three] as $day) dayOffAssert($plan($a,$day)['blockers']===[],"UNRELATED_NEIGHBORS_$day");
dayOffAssert(dayOffCall($db,$a,$loc,$rest)['reason']==='DAY_OFF_PUNCHES_PENDING_REVIEW','REST_72_75_PENDING');

$old='2026-11-28';
$seed($b,$old,[25]);
$seed($b,$nov,[32,33,35]);
$seed($b,$one,[42,46,47,49,52],true);
$seed($b,$two,[54,57,59,60]);
$event($b,62,$two,'19:34:55');
foreach([$old,$nov,$two] as $day){
    $p=$plan($b,$day);
    dayOffAssert(($p['possible_competition_ids']??null)===[$ids[62]] && !$p['eligible_for_writer'] && $p['active_revision_conflict_ids']===[],"SHARED_ONLY_62_$day",$p['blockers']);
}
$p=$plan($b,$one);
dayOffAssert(!$p['blockers'] && array_column($p['raw_punches'],'id')===array_map(fn($n)=>$ids[$n],[42,46,47,49,52]),'UNRELATED_DEC_01');

// A future ambiguous exception alone cannot invalidate an earlier exact pair.
$c=990892;
dayOffWorker($db,$c,$loc);
[$prior,$pair]=$seed($c,$one,[141,151],true);
$seed($c,$two,[153]);
$event($c,161,$two,'19:34:52');
$event($c,172,$rest,'08:00:00');
dayOffAssert($plan($c,$one)['blockers']===[],'FUTURE_CONFLICT_ONLY');
// Keep J2 pointing to revision 1 while revision 2 has no claims.
dayOffExec($db,"INSERT INTO op_rh_v2_calculos_jornada(id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,revision_numero,estado_calculo,segundos_programados_totales,fingerprint_ejecucion) VALUES(?,?,?,?,?,1,'PENDING_SYNC',21600,?)",'iiiiss',[$prior,$pair,$c,$loc,$one,hash('sha256','prior-j2')]);
dayOffExec($db,"INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES(?,?,?,?,2,'v2.5-p1-v11','UNKNOWN','UNMATCHED_NO_PUNCHES',?)",'iiiss',[$prior,$c,$loc,$one,hash('sha256','new-j1')]);
$claims=(new JourneyV11OperationalContext($db))->activeClaims($c,"$one 14:00:00","$one 20:00:00");
dayOffAssert(array_column($claims,'punch_id')===[$ids[141],$ids[151]] && array_unique(array_column($claims,'pairing_id'))===[$pair],'J2_PROTECTS_PRIOR_J1');

// A still-unclaimed post-shift event in the target's ordinary +4 h is
// also disputed by the previous open shift. This must remain blocked.
$d=990893;
dayOffWorker($db,$d,$loc);
$seed($d,$nov,[229]);
$seed($d,$one,[241,251],true);
$event($d,261,$one,'15:00:00');
$event($d,272,$rest,'12:00:00');
dayOffAssert($plan($d,$one)['blockers']===['J1_LATE_EXIT_EVIDENCE_CONFLICT'],'SHARED_DISPUTED_ID_BLOCKS');

// Replay of a persisted extension cannot hide an offline event inside it.
$e=990894;
dayOffWorker($db,$e,$loc);
[$shift]=$seed($e,$nov,[329]);
$exit=$event($e,361,$two,'19:34:52');
dayOffExec($db,"INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,revision_numero,version_algoritmo,estado_completitud_l2,estado_pareo,fingerprint_ejecucion) VALUES(?,?,?,?,2,'v2.5-p1-v11','UNKNOWN','EXACT_PAIR',?)",'iiiss',[$shift,$e,$loc,$nov,hash('sha256','persisted-late')]);
$pair=(int)$db->insert_id;
dayOffExec($db,"INSERT INTO op_rh_v2_pareos_segmentos(id_pareo_jornada,ordinal_segmento,id_marcacion_entrada,id_marcacion_salida,estado_segmento) VALUES(?,1,?,?,'EXACT_PAIR')",'iii',[$pair,$ids[329],$exit]);
$event($e,375,$rest,'13:00:00');
$p=$plan($e,$nov);
dayOffAssert(!$p['blockers'] && $p['level2_status']==='PENDING_SYNC_COMPLETION' && array_column($p['raw_punches'],'id')===[$ids[329],$exit],'PERSISTED_EXIT_STABLE');
$event($e,350,$one,'11:00:00');
dayOffAssert($plan($e,$nov)['blockers']===['J1_LATE_EXIT_EVIDENCE_CONFLICT'],'PERSISTED_OFFLINE_AMBIGUITY');

<?php
declare(strict_types=1);
require_once __DIR__.'/../scripts/JourneyBatchProcessor.php';
$n=0;
function check(bool $ok,string $name): void { global $n; if (!$ok) throw new RuntimeException('FAIL '.$name); echo 'PASS '.$name.PHP_EOL; $n++; }
$bounds=[['station'=>1,'from'=>'2026-10-28','to'=>'2026-11-27'],['station'=>2,'from'=>'2026-11-26','to'=>'2026-11-27']];
$source=['1:2026-11-27'=>range(1,205),'2:2026-11-27'=>[9,10],'1:2026-11-26'=>[5],'1:2026-10-28'=>[5,99]];
$fetch=static fn($station,$date,$after,$limit)=>array_slice(array_values(array_filter($source["$station:$date"]??[],static fn($w)=>$w>$after)),0,$limit);
$cursor=JourneyBatchProcessor::start($bounds);
$page=JourneyBatchProcessor::page($cursor,$fetch); check(count($page['items'])===100&&$page['next']['worker']===100,'first page bounded to 100');
$all=$page['items']; $cursor=$page['next']; $pages=1;
while ($cursor!==null) { $page=JourneyBatchProcessor::page($cursor,$fetch); $all=array_merge($all,$page['items']); $cursor=$page['next']; if (++$pages>100) throw new RuntimeException('LOOP'); }
$keys=array_map(static fn($s)=>implode(':',[$s['station'],$s['date'],$s['worker']]),$all);
check(count($all)===210&&count(array_unique($keys))===210,'pagination above 100 without omission or duplicate');
check(in_array('1:2026-10-28:99',$keys,true),'historical materialized identity revisited');
check(in_array('2:2026-11-27:9',$keys,true),'second authorized locality included');
check(!in_array('3:2026-11-27:9',$keys,true),'no unauthorized locality');
$first=JourneyBatchProcessor::page(JourneyBatchProcessor::start($bounds),$fetch);
check($first['items']===array_slice($all,0,100),'cycle repeats same stable keys for new evidence');
$empty=JourneyBatchProcessor::page(JourneyBatchProcessor::start([]),$fetch); check($empty===['items'=>[],'next'=>null],'empty authorized history completes without invention');
$gap=JourneyBatchProcessor::page(JourneyBatchProcessor::start($bounds),static fn()=>[],100,1); check($gap['items']===[]&&$gap['next']!==null,'bounded empty partitions advance cursor');
try { JourneyBatchProcessor::page(JourneyBatchProcessor::start($bounds),static fn()=>[2,1]); check(false,'unordered source'); } catch (RuntimeException $e) { check($e->getMessage()==='BATCH_INVALID_DISCOVERY_ORDER','unordered source rejected'); }
try { JourneyBatchProcessor::page(JourneyBatchProcessor::start($bounds),static function(){throw new RuntimeException('QUERY_ERROR');}); check(false,'query failure'); } catch (RuntimeException $e) { check($e->getMessage()==='QUERY_ERROR','query failure does not return empty success'); }
$preview=static fn($reason,$eligible=true,$hash='a')=>['plan'=>['reason'=>$reason,'eligible_for_writer'=>$eligible,'fingerprint'=>str_repeat($hash,64),'blockers'=>$eligible?[]:['J1_WINDOW_NOT_OPEN']]];
foreach (['P1_MISSING','P1_INPUTS_CHANGED','P2_MISSING_OR_STALE'] as $reason) check(JourneyBatchProcessor::decision($preview($reason))['status']==='READY','plan routes '.$reason);
check(JourneyBatchProcessor::decision($preview('UP_TO_DATE'))['status']==='UP_TO_DATE','unchanged plan skips writer');
check(JourneyBatchProcessor::decision($preview('BLOCKED',false))['status']==='BLOCKED','future or conflict plan does not write');
check(JourneyBatchProcessor::decision(['reason'=>'INPUT_CHANGES_NOT_VERIFIED'])['status']==='BLOCKED','legacy remains fail-closed');
$scopes=array_slice($all,0,3); $processed=JourneyBatchProcessor::process($scopes,static function($s){if($s['worker']===2)throw new RuntimeException('FAILURE');return ['status'=>'UP_TO_DATE'];});
check(array_column($processed,'status')===['UP_TO_DATE','RETRY_NEXT_CYCLE','UP_TO_DATE'],'failed item does not stop following items');
$remoteError=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-04']],static function(){throw new RuntimeException('REMOTE_SOURCE_EXECUTION_PAIR');})[0];
check(($remoteError['reason']??null)==='REMOTE_SOURCE_EXECUTION_PAIR'
    &&($remoteError['status']??null)==='RETRY_NEXT_CYCLE','source-aware execution failures retain a safe domain code for the next cycle');
$preflight = new JourneyBatchPreflightBlocked(['reason'=>'J1_WINDOW_NOT_CLOSED','blockers'=>['J1_WINDOW_NOT_CLOSED']]);
$wrapped = new RuntimeException('JOURNEY_EXECUTION_BATCH_PREFLIGHT', 0, $preflight);
$diagnostic = JourneyBatchProcessor::failureDiagnostic($wrapped,['worker'=>565,'station'=>1,'date'=>'2026-12-04']);
check($diagnostic['stage']==='batch_preflight'&&$diagnostic['worker']===565&&$diagnostic['station']===1&&$diagnostic['date']==='2026-12-04','failure diagnostic retains stage and candidate identity');
check($diagnostic['domain_code']==='J1_WINDOW_NOT_CLOSED'&&$diagnostic['preflight']['blockers']===['J1_WINDOW_NOT_CLOSED'],'typed preflight reason and blockers are retained');
$blockers=['J1_POSSIBLE_CROSS_JOURNEY_COMPETITION','J1_ACTIVE_REVISION_COMPETITION','J1_PRIOR_OPEN_LATE_EXIT_OWNS_CANDIDATE'];
$blockedPreview=['plan'=>['eligible_for_writer'=>false,'reason'=>'BLOCKED','blockers'=>$blockers]];
$blockedResult=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-11-30']],static function () use ($blockedPreview) {
    try { JourneyBatchProcessor::requireExecutablePreview($blockedPreview); }
    catch (JourneyBatchPreflightBlocked $e) { throw new RuntimeException('JOURNEY_EXECUTION_BATCH_PREFLIGHT',0,$e); }
});
$blockedDiagnostic=$blockedResult[0]['diagnostic']??[];
check(($blockedResult[0]['status']??null)==='RETRY_NEXT_CYCLE' && ($blockedDiagnostic['domain_code']??null)==='BLOCKED' && ($blockedDiagnostic['preflight']['reason']??null)==='BLOCKED' && ($blockedDiagnostic['preflight']['blockers']??null)===$blockers,'blocked preflight retains reason and all specific blockers through batch exception');
$futurePreview=['plan'=>['eligible_for_writer'=>false,'reason'=>'BLOCKED','blockers'=>['J1_WINDOW_NOT_OPEN']]];
$futureWait=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-24']],static function()use($futurePreview){
    try{return JourneyBatchProcessor::requireExecutablePreview($futurePreview);}
    catch(JourneyBatchWindowNotOpen $e){throw new RuntimeException('JOURNEY_EXECUTION_BATCH_PREFLIGHT',0,$e);}
})[0];
check(($futureWait['status']??null)==='WAITING_WINDOW'&&($futureWait['reason']??null)==='J1_WINDOW_NOT_OPEN'
    &&($futureWait['preflight']['blockers']??null)===['J1_WINDOW_NOT_OPEN'],'only the exact unopened-window blocker is normal deferred work');
check(JourneyBatchProcessor::exitCode([$futureWait],true)===0,'normal future-window wait does not return the batch error exit code');
check(JourneyBatchProcessor::exitCode([['status'=>'EXECUTED']],true,1)===2,'earlier execution blocker in the same checkpointed cycle still returns the batch error exit code');
$mixedFuturePreview=['plan'=>['eligible_for_writer'=>false,'reason'=>'BLOCKED','blockers'=>['J1_WINDOW_NOT_OPEN','J1_RAW_INTEGRITY_UNVERIFIABLE']]];
$mixedFuture=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-24']],static function()use($mixedFuturePreview){return JourneyBatchProcessor::requireExecutablePreview($mixedFuturePreview);})[0];
check(($mixedFuture['status']??null)==='RETRY_NEXT_CYCLE'&&($mixedFuture['diagnostic']['preflight']['blockers']??null)===['J1_WINDOW_NOT_OPEN','J1_RAW_INTEGRITY_UNVERIFIABLE'],'window plus another blocker retains failure classification');
check(JourneyBatchProcessor::exitCode([$mixedFuture],true)===2,'mixed window and integrity blocker preserves error exit code');
$windowOpen=false;
$windowReconcile=static function()use(&$windowOpen,$futurePreview){
    if(!$windowOpen)return JourneyBatchProcessor::requireExecutablePreview($futurePreview);
    return ['status'=>'EXECUTED'];
};
$firstWindowCycle=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-24']],$windowReconcile)[0];
$windowOpen=true;
$secondWindowCycle=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-24']],$windowReconcile)[0];
check(($firstWindowCycle['status']??null)==='WAITING_WINDOW'&&($secondWindowCycle['status']??null)==='EXECUTED','same scheduled identity is reevaluated after its window opens');
$technicalFailure=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-24']],static function(){throw new RuntimeException('BATCH_SNAPSHOT_UNAVAILABLE');})[0];
check(($technicalFailure['status']??null)==='RETRY_NEXT_CYCLE'&&($technicalFailure['reason']??null)==='BATCH_SNAPSHOT_UNAVAILABLE','technical failures remain retries and still imply error exit');
check(JourneyBatchProcessor::exitCode([$technicalFailure],true)===2&&JourneyBatchProcessor::exitCode([$futureWait,['status'=>'EXECUTED']],true)===0,'technical error remains nonzero while future plus valid work exits successfully');
$m11Failure=new RuntimeException('JOURNEY_EXECUTION_AUTOMATIC_LATENESS',0,new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID'));
$m11Diagnostic=JourneyBatchProcessor::failureDiagnostic($m11Failure,['worker'=>565,'station'=>1,'date'=>'2026-12-04']);
check($m11Diagnostic['stage']==='automatic_lateness'&&$m11Diagnostic['domain_code']==='INCIDENCE_AUTHORIZATION_RULES_INVALID'
    &&$m11Diagnostic['failure_class']==='ADMINISTRATIVE_REVIEW_REQUIRED'
    &&($m11Diagnostic['exception_chain'][1]['domain_code']??null)==='INCIDENCE_AUTHORIZATION_RULES_INVALID',
    'M11 rules blocker retains exact stage, exception chain and administrative classification');
$latenessFailure=new RuntimeException('JOURNEY_EXECUTION_AUTOMATIC_LATENESS',0,new RuntimeException('LATENESS_ADMIN_CONTEXT_STALE'));
$latenessDiagnostic=JourneyBatchProcessor::failureDiagnostic($latenessFailure,['worker'=>565,'station'=>1,'date'=>'2026-12-04']);
check($latenessDiagnostic['stage']==='automatic_lateness'&&$latenessDiagnostic['domain_code']==='LATENESS_ADMIN_CONTEXT_STALE'
    &&$latenessDiagnostic['failure_class']==='ADMINISTRATIVE_REVIEW_REQUIRED',
    'stale lateness administration context is explicitly allowlisted and classified');
$transientFailure=new RuntimeException('JOURNEY_EXECUTION_AUTOMATIC_LATENESS',0,new RuntimeException('INCIDENCE_POLICY_LOOKUP_UNAVAILABLE'));
$transientDiagnostic=JourneyBatchProcessor::failureDiagnostic($transientFailure,['worker'=>565,'station'=>1,'date'=>'2026-12-04']);
check($transientDiagnostic['domain_code']==='INCIDENCE_POLICY_LOOKUP_UNAVAILABLE'
    &&$transientDiagnostic['failure_class']==='TECHNICAL_TRANSIENT',
    'allowlisted policy lookup outage remains distinct from administrative review');
$unknownIncidence=JourneyBatchProcessor::failureDiagnostic(
    new RuntimeException('JOURNEY_EXECUTION_AUTOMATIC_LATENESS',0,new RuntimeException('INCIDENCE_UNREVIEWED_INTERNAL_DETAIL')),
    ['worker'=>565,'station'=>1,'date'=>'2026-12-04']
);
check($unknownIncidence['domain_code']==='UNCLASSIFIED_EXCEPTION'
    &&!str_contains(json_encode($unknownIncidence,JSON_THROW_ON_ERROR),'INCIDENCE_UNREVIEWED_INTERNAL_DETAIL'),
    'unlisted incidence diagnostics remain redacted');
$adminRetry=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-04']],static function() use ($m11Failure){throw $m11Failure;})[0];
check(($adminRetry['status']??null)==='RETRY_NEXT_CYCLE'
    &&($adminRetry['diagnostic']['failure_class']??null)==='ADMINISTRATIVE_REVIEW_REQUIRED'
    &&($adminRetry['diagnostic']['stage']??null)==='automatic_lateness',
    'diagnostic classification does not alter batch retry status or stage');
$provenanceFailure=new RuntimeException('JOURNEY_EXECUTION_AUTOMATIC_LATENESS',0,new RuntimeException('INCIDENCE_POLICY_PROVENANCE_INVALID'));
$provenanceBatch=JourneyBatchProcessor::process(
    [['worker'=>565,'station'=>1,'date'=>'2026-12-04'],['worker'=>566,'station'=>1,'date'=>'2026-12-04']],
    static function(array $scope) use ($provenanceFailure):array {
        if ($scope['worker']===565) throw $provenanceFailure;
        return ['status'=>'EXECUTED'];
    }
);
check(($provenanceBatch[0]['status']??null)==='RETRY_NEXT_CYCLE'
    &&($provenanceBatch[0]['diagnostic']['domain_code']??null)==='INCIDENCE_POLICY_PROVENANCE_INVALID'
    &&($provenanceBatch[0]['diagnostic']['failure_class']??null)==='ADMINISTRATIVE_REVIEW_REQUIRED'
    &&($provenanceBatch[0]['diagnostic']['stage']??null)==='automatic_lateness'
    &&($provenanceBatch[1]['status']??null)==='EXECUTED',
    'invalid historical incidence is isolated to its scope and the next scope executes');
$sensitive=new JourneyBatchPreflightBlocked(['reason'=>'password=secret','blockers'=>['J1_ACTIVE_REVISION_COMPETITION','SECRET_VALUE','password=secret']]);
$sanitized=json_encode(JourneyBatchProcessor::failureDiagnostic(new RuntimeException('JOURNEY_EXECUTION_BATCH_PREFLIGHT',0,$sensitive),[]));
check(!str_contains($sanitized,'password=secret') && !str_contains($sanitized,'SECRET_VALUE') && str_contains($sanitized,'UNKNOWN_PLAN_REASON') && str_contains($sanitized,'J1_ACTIVE_REVISION_COMPETITION'),'unrecognized preflight data remains sanitized');
$sqlFailure = new RuntimeException('JOURNEY_EXECUTION_BATCH_PREFLIGHT',0,new mysqli_sql_exception('SELECT password=must-not-appear',1142));
$sqlDiagnostic = JourneyBatchProcessor::failureDiagnostic($sqlFailure,['worker'=>565,'station'=>1,'date'=>'2026-12-04']);
$sqlJson = json_encode($sqlDiagnostic,JSON_THROW_ON_ERROR);
check($sqlDiagnostic['domain_code']==='DATABASE_EXCEPTION'&&$sqlDiagnostic['mariadb_errno']===1142&&preg_match('/\A[A-Z0-9]{5}\z/D',(string)$sqlDiagnostic['sqlstate'])===1,'SQLSTATE and MariaDB errno are exposed without query text');
check(!str_contains($sqlJson,'must-not-appear')&&!str_contains($sqlJson,'password=')&&$sqlDiagnostic['exception_class']==='mysqli_sql_exception','diagnostic excludes exception message and SQL text');
$sensitiveCode=JourneyBatchProcessor::failureDiagnostic(new RuntimeException('PASSWORD_SUPER_SECRET_123'),[]);
check($sensitiveCode['domain_code']==='UNCLASSIFIED_EXCEPTION'&&!str_contains(json_encode($sensitiveCode,JSON_THROW_ON_ERROR),'PASSWORD_SUPER_SECRET_123'),'unrecognized exception text is not emitted as a domain code');
$failedWithDetails=JourneyBatchProcessor::process([['worker'=>565,'station'=>1,'date'=>'2026-12-04']],static function() use ($wrapped){throw $wrapped;})[0];
check(($failedWithDetails['diagnostic']['stage']??null)==='batch_preflight'&&($failedWithDetails['preflight']['reason']??null)==='J1_WINDOW_NOT_CLOSED','existing batch result contains structured safe diagnostic');
// Local checkpoint only. No SQL, no additional database.
$dir=sys_get_temp_dir().'/journey-batch-test-'.bin2hex(random_bytes(8)); mkdir($dir,0700);
$key=str_repeat('a',64); $state=['cursor'=>$first['next'],'cycle'=>1,'blocked'=>0,'ready'=>0];
try {
    $c=new JourneyBatchCheckpoint($dir,$key); check($c->load()===null,'new checkpoint empty'); $c->save($state);
    try { new JourneyBatchCheckpoint($dir,$key); check(false,'concurrent'); } catch(RuntimeException $e) { check($e->getMessage()==='BATCH_ALREADY_RUNNING','exclusive checkpoint lock'); }
    $c->close(); $c=new JourneyBatchCheckpoint($dir,$key); check($c->load()===$state,'durable cursor survives reopening');
    $p=JourneyBatchProcessor::page($c->load()['cursor'],$fetch); check($p['items'][0]['worker']===101,'resume at next unprocessed worker');
    // Simulate interruption before next checkpoint save.
    $c->close(); $c=new JourneyBatchCheckpoint($dir,$key); $replay=JourneyBatchProcessor::page($c->load()['cursor'],$fetch);
    check($replay===$p,'interruption replays uncommitted page'); $c->close();
    $other=new JourneyBatchCheckpoint($dir,str_repeat('b',64)); check($other->load()===null,'different mode/scope has independent checkpoint'); $other->close();
} finally { foreach(glob($dir.'/*') as $file) unlink($file); rmdir($dir); }
echo "$n PASS (bounded batch, controlled discovery and local checkpoint; no MariaDB writes)\n";

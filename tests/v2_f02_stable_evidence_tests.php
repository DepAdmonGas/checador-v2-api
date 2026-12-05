<?php
declare(strict_types=1);
require_once __DIR__.'/../modelo/v2/journey/JourneyV11OperationalContext.php';

$evaluation = ['evaluation_ref'=>'random-one','evaluated_at_utc'=>'2026-12-05 01:00:00',
    'id_estacion'=>1,'window_from_utc'=>'2026-12-04 06:00:00','window_to_utc'=>'2026-12-04 18:00:00',
    'time_window_attribution'=>'VERIFIED','operational_coverage'=>'INCOMPLETE','coverage_policy_ref'=>'policy-v1',
    'coverage_policy_parameters'=>['max_heartbeat_gap_seconds'=>900],
    'source_timestamp_attribution'=>['status'=>'VERIFIED','evidence_digest'=>str_repeat('a',64)],
    'relevant_device_generations'=>['scope_issues'=>[],'generations'=>[['id_dispositivo'=>1,'device_generation'=>'gen-a']]],
    'capture_frontiers'=>[['device_id'=>1,'device_generation'=>'gen-a','status'=>'VERIFIED','frontier'=>['telemetry_id'=>5,'observed_at_utc'=>'2026-12-05 00:00:00']]]];
$row=['id_estacion'=>1,'window_from_utc'=>$evaluation['window_from_utc'],'window_to_utc'=>$evaluation['window_to_utc'],'time_window_attribution'=>'VERIFIED'];
$prepare=static function(array $e,array $row): array { $row['canonical_evidence_json']=json_encode($e,JSON_THROW_ON_ERROR); $row['manifest_digest']=hash('sha256',$row['canonical_evidence_json']); return $row; };
$first=JourneyV11OperationalContext::stablePositiveEvidence($prepare($evaluation,$row));
$evaluation['evaluation_ref']='random-two'; $evaluation['evaluated_at_utc']='2026-12-05 02:00:00';
$second=JourneyV11OperationalContext::stablePositiveEvidence($prepare($evaluation,$row));
$changed=$evaluation; $changed['capture_frontiers'][0]['frontier']['telemetry_id']=6;
$third=JourneyV11OperationalContext::stablePositiveEvidence($prepare($changed,$row));
$bad=$prepare($evaluation,$row); $bad['manifest_digest']=str_repeat('0',64);
$checks=['valid projection'=>$first!==null,'random evaluation metadata excluded'=>$first===$second,
    'changed frontier changes projection'=>$third!==$second,'tampered digest rejected'=>JourneyV11OperationalContext::stablePositiveEvidence($bad)===null];
$fail=0; foreach($checks as $name=>$ok) { echo ($ok?'PASS ':'FAIL ').$name."\n"; if(!$ok) $fail++; }
echo 'TOTAL_PASS='.(count($checks)-$fail).' TOTAL_FAIL='.$fail."\n"; exit($fail?1:0);

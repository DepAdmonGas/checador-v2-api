<?php
declare(strict_types=1);
require_once __DIR__.'/../modelo/v2/TemporaryAccessAlertChallengeV11.php';
putenv('CHECADOR_TEMPORARY_ALERT_ACTIVE_KEY_ID=test');
putenv('CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING='.json_encode(['test'=>base64_encode(str_repeat('k',32))]));
$uuid='00000000-0000-4000-8000-000000000001';
$token=TemporaryAccessAlertChallengeV11::issue(1,2,$uuid,1000);
$checks=[
 'valid'=>TemporaryAccessAlertChallengeV11::verify($token,1,2,$uuid,1000),
 'last second'=>TemporaryAccessAlertChallengeV11::verify($token,1,2,$uuid,1029),
 'expired'=>!TemporaryAccessAlertChallengeV11::verify($token,1,2,$uuid,1030),
 'future'=>!TemporaryAccessAlertChallengeV11::verify($token,1,2,$uuid,999),
 'device'=>!TemporaryAccessAlertChallengeV11::verify($token,3,2,$uuid,1001),
 'station'=>!TemporaryAccessAlertChallengeV11::verify($token,1,3,$uuid,1001),
 'uuid'=>!TemporaryAccessAlertChallengeV11::verify($token,1,2,'00000000-0000-4000-8000-000000000002',1001),
 'signature'=>!TemporaryAccessAlertChallengeV11::verify(substr($token,0,-1).($token[-1]==='A'?'B':'A'),1,2,$uuid,1001),
];
foreach ($checks as $label=>$ok) { echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL; }
exit(in_array(false,$checks,true)?1:0);

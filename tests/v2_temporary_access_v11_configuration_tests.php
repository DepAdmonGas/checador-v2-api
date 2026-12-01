<?php
declare(strict_types=1);
require_once __DIR__.'/../modelo/v2/TemporaryAccessV11Configuration.php';
foreach (['CHECADOR_TEMPORARY_ALERTS_ENABLED','CHECADOR_TEMPORARY_DIRECT_ENABLED','CHECADOR_TEMPORARY_PIN_ONLY_ENABLED'] as $v) putenv($v);
$checks=[];
foreach (['alerts','direct','pin_only'] as $feature) $checks['default '.$feature]=!TemporaryAccessV11Configuration::enabled($feature);
$readiness=TemporaryAccessV11Configuration::readiness('direct');
$checks['diagnostic identifies absent direct gate without values']=!$readiness['enabled'] && $readiness['failure_code']==='TEMPORARY_V11_FEATURE_DISABLED' && $readiness['exception_class']===null;
putenv('CHECADOR_TEMPORARY_ALERTS_ENABLED=1');
$checks['missing alert key disables gate']=!TemporaryAccessV11Configuration::enabled('alerts');
$readiness=TemporaryAccessV11Configuration::readiness('alerts');
$checks['diagnostic identifies missing key without secret material']=!$readiness['enabled'] && $readiness['failure_code']==='TEMPORARY_V11_KEY_UNAVAILABLE' && $readiness['exception_class']==='RuntimeException' && !str_contains(json_encode($readiness),base64_encode(str_repeat('a',32)));
putenv('CHECADOR_TEMPORARY_ALERT_ACTIVE_KEY_ID=a');
putenv('CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING='.json_encode(['a'=>base64_encode(str_repeat('a',32))]));
putenv('CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID=b');
putenv('CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING='.json_encode(['b'=>base64_encode(str_repeat('b',32))]));
$checks['independent gates']=TemporaryAccessV11Configuration::enabled('alerts') && !TemporaryAccessV11Configuration::enabled('direct');
try { TemporaryAccessV11Configuration::distinctKeys(); $checks['distinct keys']=true; } catch (Throwable $e) { $checks['distinct keys']=false; }
putenv('CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING='.json_encode(['b'=>base64_encode(str_repeat('a',32))]));
try { TemporaryAccessV11Configuration::distinctKeys(); $checks['reused key denied']=false; } catch (RuntimeException $e) { $checks['reused key denied']=true; }
putenv('CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING');
try { TemporaryAccessV11Configuration::keyRing('pin_lookup'); $checks['missing key denied']=false; } catch (RuntimeException $e) { $checks['missing key denied']=true; }
putenv('CHECADOR_TEMPORARY_ALERT_PAYLOAD_ACTIVE_KEY_ID=p');
putenv('CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING='.json_encode(['p'=>base64_encode(str_repeat('a',32))]));
try { TemporaryAccessV11Configuration::assertAlertKeySeparation('device-fixture'); $checks['payload and challenge key reuse denied']=false; } catch (RuntimeException $e) { $checks['payload and challenge key reuse denied']=true; }
putenv('CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING='.json_encode(['p'=>base64_encode(str_repeat('b',32))]));
putenv('CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING='.json_encode(['b'=>base64_encode(str_repeat('b',32))]));
try { TemporaryAccessV11Configuration::assertAlertKeySeparation('device-fixture'); $checks['payload and lookup key reuse denied']=false; } catch (RuntimeException $e) { $checks['payload and lookup key reuse denied']=true; }
putenv('CHECADOR_TEMPORARY_MAX_ACTIVE=6');
try { TemporaryAccessV11Configuration::limits(); $checks['raised limit denied']=false; } catch (RuntimeException $e) { $checks['raised limit denied']=true; }
putenv('CHECADOR_TEMPORARY_MAX_ACTIVE=3');
$checks['lower limit accepted']=TemporaryAccessV11Configuration::limits()['active_authorizations']===3;
$checks['unknown feature diagnostic is closed']=TemporaryAccessV11Configuration::readiness('unknown')['failure_code']==='TEMPORARY_V11_FEATURE_UNKNOWN';
foreach ($checks as $name=>$ok) echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL;
exit(in_array(false,$checks,true)?1:0);

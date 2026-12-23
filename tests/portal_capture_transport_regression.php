<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/PortalCaptureV2Controller.php';

$controller = new PortalCaptureV2Controller();
$method = new ReflectionMethod($controller, 'requestTransportAllowed');
$method->setAccessible(true);
$cases = [
    ['local loopback IPv4 HTTP', 'local', ['HTTPS'=>'off','REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'127.0.0.1:8081'], '', true],
    ['test loopback IPv6 HTTP', 'test', ['HTTPS'=>'','REMOTE_ADDR'=>'::1','HTTP_HOST'=>'[::1]:8081'], '', true],
    ['HTTPS production host matches allowlist', 'production', ['HTTPS'=>'on','REMOTE_ADDR'=>'203.0.113.10','HTTP_HOST'=>'api.example.test'], 'api.example.test', true],
    ['HTTPS production host outside allowlist is denied', 'production', ['HTTPS'=>'on','REMOTE_ADDR'=>'203.0.113.10','HTTP_HOST'=>'other.example.test'], 'api.example.test', false],
    ['HTTPS preproduction host matches allowlist', 'preprod', ['HTTPS'=>'on','REMOTE_ADDR'=>'203.0.113.10','HTTP_HOST'=>'preprod.example.test'], 'preprod.example.test', true],
    ['HTTPS preproduction host outside allowlist is denied', 'preprod', ['HTTPS'=>'on','REMOTE_ADDR'=>'203.0.113.10','HTTP_HOST'=>'other.example.test'], 'preprod.example.test', false],
    ['forwarded HTTPS is ignored', 'local', ['HTTPS'=>'off','REMOTE_ADDR'=>'198.51.100.8','HTTP_HOST'=>'api.example.test','HTTP_X_FORWARDED_PROTO'=>'https'], '', false],
    ['local environment cannot use LAN HTTP', 'local', ['HTTPS'=>'off','REMOTE_ADDR'=>'198.51.100.8','HTTP_HOST'=>'127.0.0.1:8081'], '', false],
    ['production loopback HTTP is denied', 'production', ['HTTPS'=>'off','REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'127.0.0.1:8081'], 'api.example.test', false],
    ['preproduction HTTP is denied', 'preprod', ['HTTPS'=>'off','REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'127.0.0.1:8081'], 'preprod.example.test', false],
    ['test alias HTTP is denied', 'test', ['HTTPS'=>'off','REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'api.test'], '', false],
    ['port 443 alone does not prove TLS', 'production', ['HTTPS'=>'off','SERVER_PORT'=>'443','REMOTE_ADDR'=>'203.0.113.10','HTTP_HOST'=>'api.example.test'], 'api.example.test', false],
];
$controllerSource = file_get_contents(__DIR__ . '/../modelo/v2/PortalCaptureV2Controller.php');
$routerSource = file_get_contents(__DIR__ . '/../index.php');
$migrationSource = file_get_contents(__DIR__ . '/../migraciones/v2/2026_12_18_000001_create_portal_capture_remote.sql');
$protocolAssertions = [
    'API route remains POST-only and limited to four suffixes' => is_string($controllerSource)
        && str_contains($controllerSource, 'if ($method !== \'POST\')')
        && str_contains($routerSource, 'in_array($capturePath[2], [\'challenge\', \'confirm\', \'result\'], true)'),
    'active OTP challenge loads its persisted HMAC key ID for confirmation' => is_string($controllerSource)
        && str_contains($controllerSource, 'SELECT id,generation,otp_verifier_hmac,hmac_key_id,expires_at_utc,failed_attempts,estado FROM op_rh_v2_portal_capture_challenges'),
    'confirmation retry resolves the challenge key version from persisted challenge' => is_string($controllerSource)
        && str_contains($controllerSource, 'r.request_fingerprint_hmac,r.outcome_code,r.remaining_attempts,c.hmac_key_id')
        && str_contains($controllerSource, '$this->otpKeyRing[(string)$previous[\'hmac_key_id\']]'),
    'active canonical membership compares normalized UTC timestamps consistently' => is_string($controllerSource)
        && str_contains($controllerSource, '$membershipNow =')
        && str_contains($controllerSource, '$from <= $membershipNow')
        && str_contains($controllerSource, '(string)$to > $membershipNow'),
    'captured event uses canonical HMAC and unknown source completeness' => is_string($controllerSource)
        && str_contains($controllerSource, 'PunchEventIntegrityService::sealWithConfig')
        && str_contains($controllerSource, 'PORTAL_SOURCE_COMPLETENESS_UNKNOWN')
        && str_contains($controllerSource, '\'source_completeness\'=>\'UNKNOWN\''),
    'capture migration is additive and keeps capture audit append-only' => is_string($migrationSource)
        && substr_count($migrationSource, 'CREATE TABLE `op_rh_v2_portal_capture_') === 5
        && substr_count($migrationSource, 'CREATE TRIGGER `trg_portal_capture_') === 8
        && str_contains($migrationSource, 'la auditoría no se elimina'),
    'per-worker hourly operation and challenge limits are explicit and serialized' => is_string($controllerSource)
        && str_contains($controllerSource, 'MAX_OPERATIONS_PER_WORKER_PER_HOUR = 5')
        && str_contains($controllerSource, 'MAX_CHALLENGES_PER_WORKER_PER_HOUR = 5')
        && str_contains($controllerSource, 'FROM op_rh_v2_portal_capture_operations WHERE id_personal=? AND created_at_utc>=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 HOUR) FOR UPDATE')
        && str_contains($controllerSource, 'FROM op_rh_v2_portal_capture_challenges c INNER JOIN op_rh_v2_portal_capture_operations o ON o.id=c.operation_id WHERE o.id_personal=? AND c.disclosed_at_utc>=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 HOUR) FOR UPDATE')
        && str_contains($controllerSource, 'CHALLENGE_RATE_LIMIT'),
    'operation command checks RAW sealing and required columns before any OTP challenge' => is_string($controllerSource)
        && str_contains($controllerSource, 'if (!$this->rawCaptureReady())')
        && str_contains($controllerSource, 'SHOW GRANTS FOR CURRENT_USER()')
        && str_contains($controllerSource, 'rawInsertPrivilegeAvailable')
        && str_contains($controllerSource, "'integrity_version','integrity_key_id','integrity_seal'")
        && str_contains($controllerSource, 'PunchEventIntegrityService::RESULT_VALID'),
    'controlled event time and expiry hooks are restricted to isolated testing' => is_string($controllerSource)
        && str_contains($controllerSource, "strtolower(trim((string)(getenv('APP_ENV') ?: ''))) === 'testing'")
        && str_contains($controllerSource, 'PORTAL_CAPTURE_TEST_EVENT_AT_UTC')
        && str_contains($controllerSource, 'PORTAL_CAPTURE_TEST_EXPIRE_NEXT_CHALLENGE'),
    'production capture uses dedicated opt-in, host allowlist, HMAC and OTP key ring' => is_string($controllerSource)
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PROD_ENABLED')
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PROD_ALLOWED_HOST')
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET')
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PROD_OTP_HMAC_'),
    'preproduction capture uses its own gate, HTTPS host, HMAC and OTP key ring with no generic OTP fallback' => is_string($controllerSource)
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PREPROD_ENABLED')
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PREPROD_ALLOWED_HOST')
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET')
        && str_contains($controllerSource, 'PORTAL_CAPTURE_PREPROD_OTP_HMAC_')
        && str_contains($controllerSource, 'if($this->otpKeyRing===[] && !$production && !$preprod)'),
];
$failures = 0;
foreach ($cases as [$name, $environment, $server, $allowedHost, $expected]) {
    putenv('APP_ENV=' . $environment);
    putenv('PORTAL_CAPTURE_PROD_ALLOWED_HOST=' . $allowedHost);
    putenv('PORTAL_CAPTURE_PREPROD_ALLOWED_HOST=' . $allowedHost);
    $_SERVER = $server;
    $actual = (bool) $method->invoke($controller);
    $pass = $actual === $expected;
    printf("%s %s\n", $pass ? 'PASS' : 'FAIL', $name);
    if (!$pass) $failures++;
}
$captureGate = new ReflectionMethod($controller,'captureEnabled');
putenv('APP_ENV=preprod');putenv('PORTAL_CAPTURE_ENABLED');putenv('PORTAL_CAPTURE_PREPROD_ENABLED');
$extraAssertions=[];
$extraAssertions['preproduction_capture_defaults_off']=!$captureGate->invoke($controller,'preprod');
putenv('PORTAL_CAPTURE_ENABLED=1');
$extraAssertions['preproduction_requires_environment_gate']=!$captureGate->invoke($controller,'preprod');
putenv('PORTAL_CAPTURE_PREPROD_ENABLED=1');
$extraAssertions['preproduction_requires_both_capture_gates']=$captureGate->invoke($controller,'preprod');
$secretName=new ReflectionMethod($controller,'serviceSecretEnvironmentName');
$extraAssertions['preproduction_HMAC_uses_separate_name']=$secretName->invoke($controller,'preprod')==='PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET';
$extraAssertions['production_HMAC_uses_separate_name']=$secretName->invoke($controller,'production')==='PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET';
$loadOtp=new ReflectionMethod($controller,'loadOtpKeys');
putenv('PORTAL_CAPTURE_PREPROD_OTP_HMAC_KEY_ID=preprod-v1');
putenv('PORTAL_CAPTURE_PREPROD_OTP_HMAC_KEY_RING='.json_encode(['preprod-v1'=>str_repeat('p',32)]));
putenv('PORTAL_CAPTURE_OTP_HMAC_KEY_ID=local-v1');
putenv('PORTAL_CAPTURE_OTP_HMAC_KEY_RING='.json_encode(['local-v1'=>str_repeat('l',32)]));
$loadOtp->invoke($controller);
$otpRingProperty=new ReflectionProperty($controller,'otpKeyRing');
$extraAssertions['preproduction_OTP_ring_isolated_from_local']=($otpRingProperty->getValue($controller)['preprod-v1']??null)===str_repeat('p',32);
putenv('PORTAL_CAPTURE_PREPROD_OTP_HMAC_KEY_RING');
$loadOtp->invoke($controller);
$extraAssertions['preproduction_has_no_local_OTP_fallback']=$otpRingProperty->getValue($controller)===[];
foreach($extraAssertions as $label=>$pass){printf("%s %s\n",$pass?'PASS':'FAIL',$label);if(!$pass)$failures++;}
foreach ($protocolAssertions as $name => $pass) {
    printf("%s %s\n", $pass ? 'PASS' : 'FAIL', $name);
    if (!$pass) $failures++;
}
printf("SUMMARY %d PASS / %d FAIL\n", count($cases) + count($protocolAssertions) + count($extraAssertions) - $failures, $failures);
exit($failures === 0 ? 0 : 1);

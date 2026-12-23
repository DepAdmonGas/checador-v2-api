<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/RemoteSourcePolicyAdminService.php';
require_once __DIR__ . '/../modelo/v2/RemoteSourcePolicyV2Controller.php';
require_once __DIR__ . '/../modelo/v2/PortalCaptureV2Controller.php';

$passed = 0;
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) { $passed++; echo "PASS {$label}\n"; }
    else { $failed++; echo "FAIL {$label}\n"; }
};
$envKeys = [
    'APP_ENV', 'PORTAL_CAPTURE_ENABLED', 'PORTAL_CAPTURE_PROD_ENABLED', 'PORTAL_CAPTURE_PROD_ALLOWED_HOST',
    'CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_ENABLED', 'CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PREPROD_ENABLED',
    'CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PROD_ENABLED',
];
$saved = [];
foreach ($envKeys as $key) $saved[$key] = getenv($key);
$oldServer = $_SERVER;
$setEnv = static function (string $key, ?string $value): void {
    if ($value === null) putenv($key);
    else putenv($key . '=' . $value);
};

try {
    $project = new ReflectionMethod(RemoteSourcePolicyAdminService::class, 'projectPolicyRow');
    $row = [
        'id'=>'18446744073709551615', 'policy_ref'=>str_repeat('a', 64), 'id_personal'=>'900001',
        'workplace_id'=>'6', 'policy_version'=>'3', 'effective_from_local_date'=>'2026-12-23',
        'source_mode'=>'MIXED', 'approved_by_user_id'=>'900003', 'approval_ref'=>'SYNTHETIC-APPROVAL-003',
        'reason'=>'Prueba sintética de proyección', 'created_at_utc'=>'2026-12-22 15:40:00.000000',
    ];
    $projected = $project->invoke(null, $row);
    $assert(($projected['id'] ?? null) === '18446744073709551615' && is_string($projected['id']),
        'bigint_policy_id_remains_decimal_string');
    $assert(is_int($projected['id_personal'] ?? null) && is_int($projected['workplace_id'] ?? null)
        && is_int($projected['policy_version'] ?? null) && is_int($projected['approved_by_user_id'] ?? null),
        'json_integer_fields_are_explicitly_cast');
    $assert(($projected['policy_state'] ?? null) === 'ACTIVE'
        && count($projected) === 12 && !array_key_exists('autorizacion_json', $projected),
        'base_rows_gain_state_without_exposing_authorization_payload');
    $row['policy_state'] = 'REVOKED';
    $revoked = $project->invoke(null, $row);
    $assert(($revoked['policy_state'] ?? null) === 'REVOKED'
        && ($revoked['source_mode'] ?? null) === 'MIXED',
        'revocation_retains_historical_mode_and_exposes_state');

    $capture = new ReflectionClass(PortalCaptureV2Controller::class);
    $captureGate = $capture->getMethod('captureEnabled');
    $setEnv('PORTAL_CAPTURE_ENABLED', null);
    $setEnv('PORTAL_CAPTURE_PROD_ENABLED', null);
    $assert(!$captureGate->invoke($capture->newInstance(), 'production'), 'production_capture_defaults_off');
    $setEnv('PORTAL_CAPTURE_ENABLED', '1');
    $assert(!$captureGate->invoke($capture->newInstance(), 'production'), 'global_capture_gate_cannot_enable_production_alone');
    $setEnv('PORTAL_CAPTURE_PROD_ENABLED', '1');
    $assert($captureGate->invoke($capture->newInstance(), 'production'), 'production_capture_requires_both_explicit_gates');

    $transport = $capture->getMethod('requestTransportAllowed');
    $setEnv('APP_ENV', 'production');
    $setEnv('PORTAL_CAPTURE_PROD_ALLOWED_HOST', 'api.example.invalid');
    $_SERVER = ['HTTPS'=>'on', 'HTTP_HOST'=>'api.example.invalid'];
    $assert($transport->invoke($capture->newInstance()), 'production_transport_requires_configured_https_host');
    $_SERVER['HTTP_HOST'] = 'other.example.invalid';
    $assert(!$transport->invoke($capture->newInstance()), 'production_host_allowlist_rejects_mismatch');
    $_SERVER = ['HTTPS'=>'off', 'HTTP_HOST'=>'api.example.invalid'];
    $assert(!$transport->invoke($capture->newInstance()), 'production_transport_rejects_plain_http');

    $policy = new ReflectionClass(RemoteSourcePolicyV2Controller::class);
    $policyGate = $policy->getMethod('featureEnabled');
    $secretName = $policy->getMethod('serviceSecretEnvironmentName');
    $setEnv('APP_ENV', 'local');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_ENABLED', '1');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PROD_ENABLED', null);
    $assert($policyGate->invoke($policy->newInstance()), 'local_source_policy_gate_still_works');
    $setEnv('APP_ENV', 'production');
    $assert(!$policyGate->invoke($policy->newInstance()), 'production_source_policy_gate_defaults_off');
    $setEnv('CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_PROD_ENABLED', '1');
    $assert($policyGate->invoke($policy->newInstance()), 'production_source_policy_uses_dedicated_gate');
    $assert($secretName->invoke($policy->newInstance()) === 'PORTAL_SOURCE_POLICY_PROD_SERVICE_HMAC_SECRET',
        'production_source_policy_uses_dedicated_hmac_variable');
} finally {
    foreach ($saved as $key => $value) $setEnv($key, is_string($value) ? $value : null);
    $_SERVER = $oldServer;
}

printf("REMOTE_POLICY_PROJECTION_AND_PRODUCTION_GATES=%d/%d failed=%d\n", $passed, $passed + $failed, $failed);
exit($failed === 0 ? 0 : 1);

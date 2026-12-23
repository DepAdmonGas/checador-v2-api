<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$checks = [
    'generation' => 'modelo/v2/Level2ServerController.php',
    'telemetry' => 'modelo/v2/Level2ServerController.php',
    'device_context' => 'modelo/v2/Level2ServerController.php',
    'level2_status' => 'modelo/v2/Level2ServerController.php',
    'punch_ingestion' => 'modelo/v2/IngestaPunchV2Controller.php',
    'entry_window' => 'modelo/v2/gatekeeper/DeviceEntryWindowV2Controller.php',
    'rejected_attempt_audit' => 'modelo/v2/gatekeeper/DeviceAccessAuditV2Controller.php',
    'biometric_roster' => 'modelo/v2/BiometricRosterV2Controller.php',
    'device_link' => 'modelo/v2/DeviceLinkV2Controller.php',
    'temporary_access' => 'modelo/v2/TemporaryAccessV2Controller.php',
];

$failures = [];
foreach ($checks as $name => $relativePath) {
    $source = file_get_contents($root . '/' . $relativePath);
    if (!is_string($source)
        || preg_match('/Cache-Control:[^\r\n]*\bno-store\b/i', $source) !== 1
        || !str_contains($source, 'Pragma: no-cache')) {
        $failures[] = $name;
    }
}

if ($failures !== []) {
    fwrite(STDERR, 'FAILED_NO_STORE_ENDPOINTS=' . implode(',', $failures) . PHP_EOL);
    exit(1);
}

echo 'AUTHENTICATED_LECTOR_ENDPOINTS_NO_STORE=' . count($checks) . '/' . count($checks) . ' PASS' . PHP_EOL;

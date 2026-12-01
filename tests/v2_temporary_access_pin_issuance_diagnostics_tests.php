<?php
declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/TemporaryAccessV2Service.php';

$logFile = tempnam(sys_get_temp_dir(), 'ta-pin-diagnostics-');
if ($logFile === false) throw new RuntimeException('DIAGNOSTIC_TEST_LOG_UNAVAILABLE');
$previousLog = ini_get('error_log');
ini_set('error_log', $logFile);

$checks = [];
$check = static function (bool $ok, string $name) use (&$checks): void {
    $checks[$name] = $ok;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
};

try {
    $sentinelPin = 'SYNTHETIC_PIN_SENTINEL_123456';
    $sentinelKey = 'SYNTHETIC_KEY_SENTINEL_NEVER_LOG';
    $exception = new mysqli_sql_exception("PIN={$sentinelPin} KEY={$sentinelKey}", 1142);
    TemporaryAccessV2Service::logDirectIssuanceFailure('reservation_device_rate_count', $exception);
    TemporaryAccessV2Service::logDirectIssuanceFailure(
        'untrusted caller value',
        new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE', 503, 'TEMPORARY_V11_KEYS_NOT_SEPARATE')
    );
    clearstatcache(true, $logFile);
    $contents = file_get_contents($logFile);
    if (!is_string($contents)) throw new RuntimeException('DIAGNOSTIC_TEST_LOG_READ_FAILED');

    $check(str_contains($contents, '"stage":"reservation_device_rate_count"'), 'SQL failure stage recorded');
    $check(str_contains($contents, '"exception_class":"mysqli_sql_exception"'), 'exception class recorded');
    $check(str_contains($contents, '"error_code":1142') && str_contains($contents, '"sqlstate":'), 'SQL code and SQLSTATE field recorded');
    $check(str_contains($contents, '"stage":"unknown"'), 'unrecognized stage is bounded');
    $check(str_contains($contents, '"error_identifier":"TEMPORARY_V11_KEYS_NOT_SEPARATE"'), 'allowlisted key separation diagnosis recorded');
    $check(!str_contains($contents, $sentinelPin) && !str_contains($contents, $sentinelKey), 'PIN and key sentinel values excluded');
    $check(!str_contains($contents, '"error_identifier":"PIN=') && !str_contains($contents, '"error_identifier":"KEY='), 'arbitrary exception text excluded');
} finally {
    ini_set('error_log', is_string($previousLog) ? $previousLog : '');
    @unlink($logFile);
}

exit(in_array(false, $checks, true) ? 1 : 0);

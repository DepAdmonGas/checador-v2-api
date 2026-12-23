<?php
declare(strict_types=1);

require_once __DIR__ . '/../scripts/RemoteJourneyLockRetry.php';
require_once __DIR__ . '/../scripts/RemoteJourneyCliProcessor.php';

$checks = 0;
$failures = [];
$assert = static function (bool $condition, string $name) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) $failures[] = $name;
};
$failuresBeforeSuccess = static function (int $failures): array {
    $calls = 0;
    $delays = [];
    $result = RemoteJourneyLockRetry::run(
        static function () use (&$calls, $failures): array {
            $calls++;
            if ($calls <= $failures) throw new RuntimeException('JOURNEY_LOCK_UNAVAILABLE');
            return ['value'=>'ok'];
        },
        static function (int $milliseconds) use (&$delays): void { $delays[] = $milliseconds; }
    );
    return [$result, $calls, $delays];
};

[$once, $onceCalls, $onceDelays] = $failuresBeforeSuccess(0);
$assert($once['ok'] && $once['attempts'] === 1 && $onceCalls === 1 && $onceDelays === [], 'first_attempt_success');
[$twice, $twiceCalls, $twiceDelays] = $failuresBeforeSuccess(1);
$assert($twice['ok'] && $twice['attempts'] === 2 && $twiceCalls === 2 && $twiceDelays === [100], 'one_bounded_retry');
[$third, $thirdCalls, $thirdDelays] = $failuresBeforeSuccess(2);
$assert($third['ok'] && $third['attempts'] === 3 && $thirdCalls === 3 && $thirdDelays === [100, 200], 'two_bounded_retries');
[$blocked, $blockedCalls, $blockedDelays] = $failuresBeforeSuccess(3);
$assert(!$blocked['ok'] && $blocked['attempts'] === 3 && $blocked['reason'] === 'JOURNEY_LOCK_UNAVAILABLE'
    && $blockedCalls === 3 && $blockedDelays === [100, 200], 'retry_exhaustion_is_bounded');
$businessCalls = 0;
$businessDelays = [];
try {
    RemoteJourneyLockRetry::run(
        static function () use (&$businessCalls): array { $businessCalls++; throw new RuntimeException('SOURCE_POLICY_UNAVAILABLE'); },
        static function (int $milliseconds) use (&$businessDelays): void { $businessDelays[] = $milliseconds; }
    );
    $businessPropagated = false;
} catch (RuntimeException $exception) {
    $businessPropagated = $exception->getMessage() === 'SOURCE_POLICY_UNAVAILABLE';
}
$assert($businessPropagated && $businessCalls === 1 && $businessDelays === [], 'business_errors_are_not_retried');
$assert(RemoteJourneyCliProcessor::level2RequirementForMode(null) === null,
    'missing_source_policy_does_not_imply_level2_is_not_required');
$assert(RemoteJourneyCliProcessor::level2RequirementForMode('REMOTE_ONLY') === false
    && RemoteJourneyCliProcessor::level2RequirementForMode('BIOMETRIC_ONLY') === true
    && RemoteJourneyCliProcessor::level2RequirementForMode('MIXED') === true,
    'level2_requirement_follows_only_an_effective_official_source_mode');
$assert(RemoteJourneyCliProcessor::level2RequirementForMode('PHYSICAL_ONLY') === null,
    'unknown_source_mode_fails_closed');

echo 'REMOTE_JOURNEY_LOCK_RETRY=' . ($failures === [] ? 'PASS' : 'FAIL') . " checks={$checks} failures=" . count($failures) . PHP_EOL;
foreach ($failures as $failure) echo 'FAIL ' . $failure . PHP_EOL;
exit($failures === [] ? 0 : 1);

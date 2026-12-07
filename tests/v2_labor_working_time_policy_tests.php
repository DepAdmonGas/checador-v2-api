<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/labor/LaborWorkingTimePolicyService.php';

use modelo\v2\labor\LaborWorkingTimePolicyService as Policy;

$passed = 0;
$failed = 0;
$failures = [];

$assert = static function (bool $condition, string $name) use (&$passed, &$failed, &$failures): void {
    if ($condition) {
        $passed++;
        return;
    }
    $failed++;
    $failures[] = $name;
};
$throws = static function (callable $operation, string $name) use ($assert): void {
    try {
        $operation();
        $assert(false, $name);
    } catch (InvalidArgumentException) {
        $assert(true, $name);
    }
};

$yearRules = [
    2026 => [48, 9], 2027 => [46, 9], 2028 => [44, 10],
    2029 => [42, 11], 2030 => [40, 12],
];
foreach ($yearRules as $year => [$ordinaryHours, $extraordinaryHours]) {
    $policy = Policy::policyForDate(sprintf('%04d-06-15', $year));
    $assert($policy['ordinary_weekly_max_seconds'] === $ordinaryHours * 3600, "ordinary weekly limit $year");
    $assert($policy['article66_extraordinary_weekly_max_seconds'] === $extraordinaryHours * 3600, "Article 66 weekly limit $year");
    $assert((bool)preg_match('/\A[a-f0-9]{64}\z/', $policy['rule_fingerprint_sha256']), "fingerprint format $year");

    $start = sprintf('%04d-06-15', $year);
    $below = Policy::evaluateWeeklyOrdinarySeconds($start, $ordinaryHours * 3600 - 1);
    $at = Policy::evaluateWeeklyOrdinarySeconds($start, $ordinaryHours * 3600);
    $above = Policy::evaluateWeeklyOrdinarySeconds($start, $ordinaryHours * 3600 + 1);
    $assert($below['comparison'] === 'WITHIN_LIMIT' && $below['candidate_excess_seconds'] === 0, "weekly below limit $year");
    $assert($at['comparison'] === 'WITHIN_LIMIT' && $at['candidate_excess_seconds'] === 0, "weekly at limit $year");
    $assert($above['comparison'] === 'EXCEEDS_LIMIT' && $above['candidate_excess_seconds'] === 1, "weekly above limit $year");
}

foreach ([2026, 2027, 2028, 2029] as $year) {
    $december = Policy::policyForDate(sprintf('%04d-12-31', $year));
    $january = Policy::policyForDate(sprintf('%04d-01-01', $year + 1));
    $assert($december['year'] === $year, "effective date before transition $year");
    $assert($january['year'] === $year + 1, "effective date at transition $year");
    $week = Policy::evaluateWeeklyOrdinarySeconds(sprintf('%04d-12-26', $year), 40 * 3600);
    $assert($week['state'] === 'PENDING_LEGAL_POLICY', "cross-year week pending $year");
    $assert($week['statutory_weekly_max_seconds'] === null && $week['candidate_excess_seconds'] === null, "no cross-year cap selected $year");
}

$dailyCases = [
    ['DAY', 8 * 3600], ['NIGHT', 7 * 3600], ['MIXED', 7 * 3600 + 1800],
];
foreach ($dailyCases as [$category, $seconds]) {
    $assert(Policy::dailyMaximumForCategory($category) === $seconds, "daily maximum $category");
    $evaluation = Policy::evaluateDailyWorkedSeconds($seconds + 1, $category);
    $assert($evaluation['candidate_excess_seconds'] === 1, "daily limit boundary $category");
    $assert($evaluation['legal_compliance'] === null && $evaluation['payable_seconds'] === null, "no legal/payable conclusion $category");
}

$contractDaily = Policy::evaluateDailyWorkedSeconds(7 * 3600 + 1, 'DAY', 7 * 3600);
$assert($contractDaily['statutory_daily_max_seconds'] === 8 * 3600, 'statutory daily ceiling retained');
$assert($contractDaily['comparison_limit_seconds'] === 7 * 3600 && $contractDaily['candidate_excess_seconds'] === 1, 'lower contractual daily cap applied');
$contractWeekly = Policy::evaluateWeeklyOrdinarySeconds('2028-06-12', 40 * 3600 + 1, 40 * 3600);
$assert($contractWeekly['statutory_weekly_max_seconds'] === 44 * 3600, 'statutory weekly ceiling retained');
$assert($contractWeekly['candidate_excess_seconds'] === 1, 'lower contractual weekly cap applied');

$provisional = Policy::evaluateWeeklyOrdinarySeconds('2029-06-11', 50 * 3600, null, Policy::EVIDENCE_PROVISIONAL);
$assert($provisional['state'] === 'PROVISIONAL' && $provisional['comparison'] === 'CANDIDATE_ONLY', 'provisional result remains candidate');
$assert($provisional['legal_compliance'] === null && $provisional['payable_seconds'] === null, 'provisional result has no compliance/payable conclusion');
$worked = Policy::evaluateDailyWorkedSeconds(8 * 3600 + 15, 'DAY');
$assert($worked['worked_seconds'] === 8 * 3600 + 15, 'evidenced actual work retained regardless of authorization');

$intervalCases = [
    ['2027-04-12T14:00:00Z', '2027-04-12T22:00:00Z', 'America/Mexico_City', 'DAY', 0],
    ['2027-04-13T03:00:00Z', '2027-04-13T10:00:00Z', 'America/Mexico_City', 'NIGHT', 7 * 3600],
    ['2027-04-12T09:00:00Z', '2027-04-12T17:00:00Z', 'America/Mexico_City', 'MIXED', 3 * 3600],
    ['2027-04-12T08:30:00Z', '2027-04-12T17:00:00Z', 'America/Mexico_City', 'NIGHT', 3 * 3600 + 1800],
];
foreach ($intervalCases as [$from, $to, $zone, $category, $nightSeconds]) {
    $span = Policy::classifyElapsedInterval($from, $to, $zone);
    $assert($span['shift_category'] === $category, "interval classification $category/$nightSeconds");
    $assert($span['night_band_seconds'] === $nightSeconds, "night band seconds $nightSeconds");
    $assert($span['interval_kind'] === 'ELAPSED_SPAN_NOT_WORKED_EVIDENCE', 'elapsed span is not work evidence');
}
$overnight = Policy::classifyElapsedInterval('2027-04-13T03:00:00Z', '2027-04-13T11:00:00Z', 'America/Mexico_City');
$assert($overnight['span_seconds'] === 8 * 3600 && $overnight['night_band_seconds'] === 8 * 3600, 'overnight span crosses local midnight');

$restBreakPolicy = Policy::policyForDate('2027-07-01');
$assert($restBreakPolicy['break_minimum_seconds'] === 1800 && $restBreakPolicy['break_counts_as_work_when_worker_cannot_leave'], 'break rule represented without subtracting time');
$assert($restBreakPolicy['minimum_paid_weekly_rest_after_work_days'] === 6 && $restBreakPolicy['weekly_rest_is_paid'], 'weekly rest rule represented');
$assert($restBreakPolicy['article66_max_extraordinary_daily_seconds'] === 4 * 3600, 'Article 66 daily extraordinary limit represented');
$assert($restBreakPolicy['article66_max_extraordinary_days_per_week'] === 4, 'Article 66 days per week represented');
$assert($restBreakPolicy['article68_additional_extraordinary_weekly_max_seconds'] === 4 * 3600, 'Article 68 additional limit represented');
$assert($restBreakPolicy['ordinary_plus_extraordinary_daily_max_seconds'] === 12 * 3600, 'combined daily limit represented');
$assert($restBreakPolicy['ordinary_extraordinary_premium_above_ordinary_percent'] === 100, 'Article 67 premium represented');
$assert($restBreakPolicy['article68_excess_premium_above_ordinary_percent'] === 200, 'Article 68 premium represented');
$assert($restBreakPolicy['sunday_premium_above_ordinary_percent'] === 25, 'Sunday premium represented');
$assert($restBreakPolicy['calculates_payable_time'] === false, 'service does not calculate payable time');

$stationA = Policy::evaluateWeeklyOrdinarySeconds('2028-02-07', 20 * 3600);
$stationB = Policy::evaluateWeeklyOrdinarySeconds('2028-02-07', 21 * 3600);
$assert($stationA['worked_seconds'] === 20 * 3600 && $stationB['worked_seconds'] === 21 * 3600, 'separate establishment inputs remain separate');
$assert(!array_key_exists('aggregate', $stationA) && !array_key_exists('aggregate', $stationB), 'no unapproved employer-wide aggregation');

$repeat = Policy::policyForDate('2026-05-04');
$assert($repeat['rule_fingerprint_sha256'] === Policy::policyForDate('2026-05-04')['rule_fingerprint_sha256'], 'historical policy fingerprint is stable');
$assert($repeat['ordinary_weekly_max_seconds'] === 48 * 3600, 'historical policy value remains reproducible');

$throws(static fn() => Policy::policyForDate('2027-02-30'), 'reject invalid effective date');
$throws(static fn() => Policy::policyForDate('2031-01-01'), 'reject unsupported year');
$throws(static fn() => Policy::evaluateDailyWorkedSeconds(-1, 'DAY'), 'reject negative worked seconds');
$throws(static fn() => Policy::evaluateDailyWorkedSeconds(1, 'UNKNOWN'), 'reject invalid shift category');
$throws(static fn() => Policy::evaluateDailyWorkedSeconds(1, 'DAY', 0), 'reject zero contractual limit');
$throws(static fn() => Policy::classifyElapsedInterval('2027-02-30T00:00:00Z', '2027-03-01T00:00:00Z', 'UTC'), 'reject invalid UTC instant');
$throws(static fn() => Policy::classifyElapsedInterval('2027-01-01T00:00:00Z', '2027-01-01T01:00:00Z', 'Invalid/Zone'), 'reject invalid timezone');
$throws(static fn() => Policy::classifyElapsedInterval('2027-01-01T01:00:00Z', '2027-01-01T00:00:00Z', 'UTC'), 'reject nonpositive interval');

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: $failure\n");
}
printf("JL01 tests: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);

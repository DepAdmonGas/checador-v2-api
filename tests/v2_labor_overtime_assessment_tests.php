<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/labor/LaborOvertimeAssessmentService.php';

use modelo\v2\labor\LaborOvertimeAssessmentService as JL05;

$assertions = 0;
$cases = 0;
$failures = [];
$assert = static function (bool $condition, string $message) use (&$assertions, &$failures): void {
    $assertions++;
    if (!$condition) $failures[] = $message;
};
$run = static function (string $name, callable $test) use (&$cases, &$failures): void {
    $cases++;
    try { $test(); } catch (Throwable $error) { $failures[] = $name . ': ' . $error->getMessage(); }
};

$period = [
    'period_start_local' => '2027-01-04',
    'period_end_local_exclusive' => '2027-01-11',
    'timezone_id' => 'America/Mexico_City',
    'period_basis' => 'JL05_SYNTHETIC_WEEK',
    'weekly_comparison_window' => true,
];
$policy = static function (string $date = '2027-01-04', array $overrides = []): array {
    return array_replace([
        'effective_date' => $date,
        'effective_from_local_date' => substr($date, 0, 4) . '-01-01',
        'effective_through_local_date' => substr($date, 0, 4) . '-12-31',
        'policy_version' => 'jl01-mx-lft-2026-2030-v1.0',
        'rule_fingerprint_sha256' => str_repeat('a', 64),
        'ordinary_weekly_max_seconds' => 46 * 3600,
        'article66_extraordinary_weekly_max_seconds' => 9 * 3600,
        'article66_max_extraordinary_daily_seconds' => 4 * 3600,
        'article68_additional_extraordinary_weekly_max_seconds' => 4 * 3600,
        'ordinary_plus_extraordinary_daily_max_seconds' => 12 * 3600,
        'daily_max_seconds' => ['DAY' => 8 * 3600, 'NIGHT' => 7 * 3600, 'MIXED' => 7 * 3600 + 1800],
    ], $overrides);
};
$journey = static function (int $shiftId = 1, array $options = []): array {
    $date = (string)($options['work_date_local'] ?? '2027-01-04');
    $start = (string)($options['start_utc'] ?? ($date . 'T15:00:00Z'));
    $seconds = array_key_exists('worked_seconds', $options) ? $options['worked_seconds'] : 8 * 3600;
    $end = (string)($options['end_utc'] ?? gmdate('Y-m-d\TH:i:s\Z', strtotime($start) + (is_int($seconds) ? $seconds : 0)));
    $evidence = (string)($options['evidence_state'] ?? ($seconds === null ? 'UNKNOWN' : 'COMPLETE'));
    $j1Id = $shiftId * 10 + 1;
    $j2Id = $shiftId * 10 + 2;
    $j1History = $options['j1_revisions'] ?? [[
        'id' => $j1Id, 'revision_no' => 1, 'is_effective' => true,
        'status' => 'EXACT_PAIR', 'level2_status' => 'VERIFIED', 'fingerprint' => 'j1-' . $shiftId,
    ]];
    $effectiveJ2 = [
        'id' => $j2Id, 'revision_no' => 1, 'is_effective' => true,
        'j1_revision_id' => $j1Id, 'status' => $evidence === 'COMPLETE' ? 'CALCULATED' : ($evidence === 'PROVISIONAL' ? 'PARTIAL_DATA' : 'UNKNOWN'),
        'fingerprint' => 'j2-' . $shiftId,
        'worked_seconds' => $seconds,
        'outside_schedule_candidate_seconds' => $options['outside_schedule_candidate_seconds'] ?? 0,
        'overtime_candidate_seconds' => $options['overtime_candidate_seconds'] ?? 0,
    ];
    $j2History = $options['j2_revisions'] ?? [$effectiveJ2];
    $segments = $options['work_segments'] ?? ($seconds === null || $seconds === 0 ? [] : [[
        'segment_id' => $shiftId * 100 + 1,
        'start_utc' => $start,
        'end_utc' => $end,
        'worked_seconds' => $seconds,
        'status' => $evidence === 'COMPLETE' ? 'CALCULATED' : 'PARTIAL',
        'source_event_ids' => ['punch-' . ($shiftId * 2), 'punch-' . ($shiftId * 2 + 1)],
    ]]);
    return [
        'worker_id' => (int)($options['worker_id'] ?? 10),
        'scheduled_shift_id' => $shiftId,
        'work_date_local' => $date,
        'workplace_id' => (int)($options['workplace_id'] ?? 2),
        'physical_station_id' => (int)($options['physical_station_id'] ?? 8),
        'scheduled_seconds' => array_key_exists('scheduled_seconds', $options) ? $options['scheduled_seconds'] : 8 * 3600,
        'evidence_state' => $evidence,
        'worked_seconds' => $seconds,
        'j1_revisions' => $j1History,
        'j2_revisions' => $j2History,
        'shift_category' => $options['shift_category'] ?? 'DAY',
        'outside_schedule_candidate_seconds' => $options['outside_schedule_candidate_seconds'] ?? 0,
        'overtime_candidate_seconds' => $options['overtime_candidate_seconds'] ?? 0,
        'rest_day' => $options['rest_day'] ?? false,
        'statutory_holiday' => $options['statutory_holiday'] ?? false,
        'administrative_references' => $options['administrative_references'] ?? [],
        'work_segments' => $segments,
        'source_trace' => ['schedule_fingerprint' => 'schedule-' . $shiftId, 'j2_fingerprint' => 'j2-' . $shiftId],
    ];
};
$worker = static function (array $journeys, array $options = []): array {
    return [
        'worker_id' => (int)($options['worker_id'] ?? 10),
        'source_completeness_state' => $options['source_completeness_state'] ?? 'COMPLETE',
        'journeys' => $journeys,
        'jl04_snapshot' => $options['jl04_snapshot'] ?? null,
        'individual_contract_snapshot' => $options['individual_contract_snapshot'] ?? null,
        'administrative_decision_snapshot' => $options['administrative_decision_snapshot'] ?? null,
    ];
};
$assess = static fn(array $rows, array $options = [], array $periodOverride = [], array $policies = []) => JL05::assess(
    array_replace($GLOBALS['period'], $periodOverride),
    [$GLOBALS['worker']($rows, $options)],
    $policies === [] ? [$GLOBALS['policy']()] : $policies
);
$journeyResult = static fn(array $report, int $index = 0): array => $report['workers'][0]['journeys'][$index] ?? [];

$run('T01 ordinary complete', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey()]); $j = $r['workers'][0]['journeys'][0];
    $assert($j['excess_vs_schedule_seconds'] === 0, 'complete scheduled work should have explicit zero schedule excess');
    $assert($r['workers'][0]['status'] === 'COMPLETE', 'complete evidence should remain complete');
});
$run('T02 early arrival is not overtime', static function () use ($journey, $assess, $journeyResult, $assert): void {
    $j = $journeyResult($assess([$journey(1, ['outside_schedule_candidate_seconds' => 1800, 'overtime_candidate_seconds' => 0])]));
    $assert($j['outside_schedule_candidate_seconds'] === 1800, 'J2 outside-schedule candidate is preserved');
    $assert($j['excess_vs_schedule_seconds'] === 0, 'outside schedule alone does not create net excess');
});
$run('T03 late departure preserves evidenced time without pay conclusion', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(1, ['worked_seconds' => 9 * 3600, 'overtime_candidate_seconds' => 3600])]);
    $j = $r['workers'][0]['journeys'][0];
    $assert($j['worked_seconds'] === 9 * 3600, 'evidenced seconds remain present');
    $assert($j['net_over_schedule_candidate_seconds'] === 3600, 'J2 net candidate is retained separately');
    $assert(!array_key_exists('payable_seconds', $r) && !array_key_exists('payroll', $r), 'payable/payroll output fields are absent');
});
$run('T04 daily schedule excess', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(1, ['worked_seconds' => 9 * 3600, 'overtime_candidate_seconds' => 3600])]);
    $assert($r['workers'][0]['journeys'][0]['excess_vs_schedule_seconds'] === 3600, 'schedule excess is a separate comparison');
    $assert(!array_key_exists('combined_overtime_seconds', $r['workers'][0]['journeys'][0]), 'comparators are never summed');
});
$run('T05 weekly excess comparison', static function () use ($journey, $worker, $policy, $period, $assert): void {
    $rows = [];
    for ($d = 0; $d < 6; $d++) $rows[] = $journey($d + 1, ['work_date_local' => date('Y-m-d', strtotime('2027-01-04 +' . $d . ' days'))]);
    $sameYearAnotherDate = $policy('2027-01-08', ['rule_fingerprint_sha256' => str_repeat('f', 64)]);
    $r = JL05::assess($period, [$worker($rows)], [$policy(), $sameYearAnotherDate]);
    $assert($r['workers'][0]['weekly_comparison']['worked_seconds'] === 48 * 3600, 'weekly comparison uses explicit complete snapshots');
    $assert($r['workers'][0]['weekly_comparison']['ordinary_weekly_limit_candidate_seconds'] === 2 * 3600, 'weekly excess is compared without daily addition');
});
$run('T06 lower individual contractual limits', static function () use ($journey, $worker, $policy, $period, $assert): void {
    $contract = ['status' => 'VERIFIED', 'source_ref' => 'contract-fixture-1', 'effective_from_local_date' => '2027-01-01', 'effective_through_local_date_exclusive' => '2028-01-01', 'daily_limit_seconds' => 7 * 3600, 'weekly_limit_seconds' => 35 * 3600];
    $rows = [];
    for ($d = 0; $d < 6; $d++) $rows[] = $journey($d + 1, ['work_date_local' => date('Y-m-d', strtotime('2027-01-04 +' . $d . ' days'))]);
    $r = JL05::assess($period, [$worker($rows, ['individual_contract_snapshot' => $contract])], [$policy()]);
    $assert($r['workers'][0]['daily_comparisons'][0]['excess_vs_contract_daily_seconds'] === 3600, 'lower contractual daily limit is compared against worker-day total');
    $assert($r['workers'][0]['weekly_comparison']['excess_vs_contractual_weekly_seconds'] === 13 * 3600, 'weekly contract comparison remains separate from statutory cap');
    $assert($r['workers'][0]['weekly_comparison']['ordinary_weekly_limit_candidate_seconds'] === 2 * 3600, 'statutory weekly comparator is not added to contract excess');
});
$run('T07 unknown individual contract stays unknown', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey()]); $j = $r['workers'][0]['journeys'][0];
    $assert($j['excess_vs_contract_seconds'] === null, 'missing JL02 source is not replaced by the legal maximum');
    $assert($r['workers'][0]['daily_comparisons'][0]['excess_vs_contract_daily_reason'] === 'CONTRACT_SOURCE_UNAVAILABLE', 'missing contract has explicit reason');
});
$run('T08 comodin keeps one canonical worker across workplaces', static function () use ($journey, $worker, $period, $policy, $assert): void {
    $a = $journey(1); $b = $journey(2, ['work_date_local' => '2027-01-05', 'workplace_id' => 9, 'physical_station_id' => 14]);
    $a['source_trace']['coverage_reference'] = ['coverage_uuid' => 'coverage-fixture', 'status' => 'AUTHORIZED'];
    $r = JL05::assess($period, [$worker([$a, $b], ['jl04_snapshot' => ['status' => 'COMPLETE', 'input_fingerprint_sha256' => str_repeat('b', 64)]])], [$policy()]);
    $assert(count($r['workers']) === 1, 'one worker remains one aggregate across localities');
    $assert(array_column($r['workers'][0]['journeys'], 'workplace_id') === [2, 9], 'workplace breakdown remains available');
    $assert($r['workers'][0]['journeys'][0]['source_trace']['source_trace']['coverage_reference']['status'] === 'AUTHORIZED', 'coverage remains provenance, not an additional work record');
});
$run('T09 multiple stations preserve JL04 provenance', static function () use ($journey, $worker, $period, $policy, $assert): void {
    $snapshot = ['status' => 'COMPLETE', 'input_fingerprint_sha256' => str_repeat('c', 64), 'consolidation_ref' => 'jl04-fixture'];
    $r = JL05::assess($period, [$worker([$journey(1), $journey(2, ['work_date_local' => '2027-01-05', 'workplace_id' => 9])], ['jl04_snapshot' => $snapshot])], [$policy()]);
    $assert($r['workers'][0]['jl04_snapshot']['consolidation_ref'] === 'jl04-fixture', 'JL04 source fingerprint/reference is retained');
    $assert($r['workers'][0]['worked_seconds_complete'] === 16 * 3600, 'nonoverlapping complete stations consolidate once');
});
$run('JL04 incomplete consolidation and unknown employer remain unresolved', static function () use ($journey, $worker, $period, $policy, $assert): void {
    $jl04 = ['status' => 'PROVISIONAL', 'employer_identity' => ['status' => 'UNKNOWN'], 'input_fingerprint_sha256' => str_repeat('c', 64)];
    $r = JL05::assess($period, [$worker([$journey()], ['source_completeness_state' => 'INCOMPLETE', 'jl04_snapshot' => $jl04])], [$policy()]);
    $assert($r['workers'][0]['status'] === 'PROVISIONAL', 'incomplete JL04 snapshot remains provisional');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'incomplete coverage cannot produce a complete worker total');
    $assert($r['workers'][0]['jl04_snapshot']['employer_identity']['status'] === 'UNKNOWN', 'employer identity is preserved without inference');
    $assert($r['workers'][0]['legal_compliance'] === null, 'unknown employer cannot produce a compliance result');
});
$run('weekly comparison refuses intervals crossing the explicit window boundary', static function () use ($journey, $worker, $period, $policy, $assert): void {
    $row = $journey(1, ['start_utc' => '2027-01-04T05:00:00Z']);
    $r = JL05::assess($period, [$worker([$row])], [$policy()]);
    $assert($r['workers'][0]['weekly_comparison']['state'] === 'PENDING_COUNSEL', 'out-of-window interval cannot be allocated to the weekly window');
    $assert($r['workers'][0]['weekly_comparison']['reason'] === 'INTERVAL_CROSSES_WEEKLY_COMPARISON_WINDOW', 'cross-boundary reason is explicit');
});
$run('T10 night shift crossing midnight preserves UTC interval', static function () use ($journey, $assess, $assert): void {
    $row = $journey(1, ['work_date_local' => '2027-01-04', 'start_utc' => '2027-01-05T05:00:00Z', 'end_utc' => '2027-01-05T13:00:00Z', 'shift_category' => 'NIGHT']);
    $r = $assess([$row]);
    $assert($r['workers'][0]['journeys'][0]['work_date_local'] === '2027-01-04', 'persisted local work date is not reassigned');
    $assert($r['workers'][0]['journeys'][0]['source_trace']['work_segments'][0]['start_utc'] === '2027-01-05T05:00:00Z', 'UTC trace crosses midnight unchanged');
});
$run('T11 mixed shift uses supplied category policy', static function () use ($journey, $assess, $assert): void {
    $row = $journey(1, ['worked_seconds' => 8 * 3600, 'shift_category' => 'MIXED']);
    $daily = $assess([$row])['workers'][0]['daily_comparisons'][0];
    $assert($daily['ordinary_daily_limit_candidate_seconds'] === 1800, 'mixed daily comparison uses JL01 snapshot limit');
});
$run('T12 rest day remains a separate context flag', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(1, ['rest_day' => true, 'scheduled_seconds' => 0])]);
    $j = $r['workers'][0]['journeys'][0];
    $assert($j['rest_day'] === true, 'rest context is preserved');
    $assert($j['excess_vs_schedule_seconds'] === 8 * 3600, 'worked rest-day time is visible relative to explicit zero schedule');
    $assert($r['legal_classification'] === 'PENDING_COUNSEL', 'rest-day work is not given a legal/payment conclusion');
});
$run('T13 statutory holiday remains a separate context flag', static function () use ($journey, $assess, $assert): void {
    $j = $assess([$journey(1, ['statutory_holiday' => true, 'scheduled_seconds' => 0])])['workers'][0]['journeys'][0];
    $assert($j['statutory_holiday'] === true, 'holiday context is preserved without payment classification');
});
$run('T14 incomplete evidence is unknown rather than zero', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(1, ['worked_seconds' => null])]);
    $assert($r['workers'][0]['journeys'][0]['worked_seconds'] === null, 'missing worked seconds remain null');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'unknown evidence does not create aggregate zero');
});
$run('T15 provisional seconds remain in their own bucket', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(1, ['evidence_state' => 'PROVISIONAL', 'worked_seconds' => 4 * 3600])]);
    $assert($r['workers'][0]['worked_seconds_provisional'] === 4 * 3600, 'known provisional time is preserved separately');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'provisional evidence is not declared complete');
});
$run('T16 partial overlap is reported and aggregate is indeterminate', static function () use ($journey, $assess, $assert): void {
    $a = $journey(1, ['start_utc' => '2027-01-04T15:00:00Z', 'end_utc' => '2027-01-04T23:00:00Z']);
    $b = $journey(2, ['work_date_local' => '2027-01-05', 'workplace_id' => 9, 'start_utc' => '2027-01-04T22:00:00Z', 'end_utc' => '2027-01-05T02:00:00Z', 'worked_seconds' => 4 * 3600]);
    $r = $assess([$a, $b]);
    $assert($r['workers'][0]['overlaps'][0]['overlap_seconds'] === 3600, 'partial overlap seconds are exact');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'ambiguous overlap blocks aggregate total');
});
$run('T17 complete overlap is still a review conflict', static function () use ($journey, $assess, $assert): void {
    $a = $journey(1); $b = $journey(2, ['work_date_local' => '2027-01-05', 'workplace_id' => 9, 'start_utc' => '2027-01-04T15:00:00Z', 'end_utc' => '2027-01-04T23:00:00Z']);
    $r = $assess([$a, $b]);
    $assert($r['workers'][0]['overlaps'][0]['overlap_seconds'] === 8 * 3600, 'complete overlap is identified');
    $assert($r['workers'][0]['status'] === 'REVIEW_REQUIRED', 'overlap is not adjudicated');
});
$run('T18 explicit overtime authorization remains administrative only', static function () use ($journey, $worker, $period, $policy, $assert): void {
    $decision = ['decision_kind' => 'OVERTIME', 'status' => 'APPROVED', 'source_ref' => 'approval-fixture'];
    $r = JL05::assess($period, [$worker([$journey()], ['administrative_decision_snapshot' => $decision])], [$policy()]);
    $assert($r['workers'][0]['administrative_authorization']['status'] === 'APPROVED', 'explicit separate administrative status is preserved');
    $assert(!array_key_exists('payable_seconds', $r), 'approval does not imply a payable-time field');
});
$run('T19 worked time without prior authorization is retained', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(1, ['worked_seconds' => 9 * 3600])]);
    $assert($r['workers'][0]['journeys'][0]['worked_seconds'] === 9 * 3600, 'no prior approval cannot suppress evidenced seconds');
    $assert($r['workers'][0]['administrative_authorization']['status'] === 'NOT_PROVIDED', 'authorization absence is independent');
});
$run('T20 M06 incidence is not overtime authorization', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(1, ['administrative_references' => [['source' => 'M06', 'status' => 'APPROVED', 'kind' => 'INCIDENCE']]])]);
    $assert($r['workers'][0]['administrative_authorization']['status'] === 'NOT_PROVIDED', 'generic M06 approval is not reclassified');
    $assert(count($r['workers'][0]['journeys'][0]['administrative_references']) === 1, 'original administrative reference remains traceable');
});
$run('T21 historical J1/J2 revisions are trace only', static function () use ($journey, $assess, $assert): void {
    $row = $journey();
    $row['j2_revisions'] = [
        ['id' => 12, 'revision_no' => 1, 'is_effective' => false, 'status' => 'SUPERSEDED', 'worked_seconds' => 20 * 3600, 'fingerprint' => 'old'],
        ['id' => 13, 'revision_no' => 2, 'is_effective' => true, 'status' => 'CALCULATED', 'j1_revision_id' => 11, 'worked_seconds' => 8 * 3600, 'outside_schedule_candidate_seconds' => 0, 'overtime_candidate_seconds' => 0, 'fingerprint' => 'new'],
    ];
    $row['j1_revisions'] = [['id' => 11, 'revision_no' => 1, 'is_effective' => true, 'status' => 'EXACT_PAIR', 'level2_status' => 'VERIFIED']];
    $row['worked_seconds'] = 8 * 3600;
    $r = $assess([$row]); $trace = $r['workers'][0]['journeys'][0]['source_trace'];
    $assert($r['workers'][0]['journeys'][0]['worked_seconds'] === 8 * 3600, 'only effective J2 seconds are used');
    $assert(count($trace['j2_effective_revision']['revision_history']) === 2, 'historical revision refs remain traceable');
});
$run('T22 identical duplicate source rows count once', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey(), $journey()]);
    $assert(count($r['workers'][0]['journeys']) === 1, 'same shift snapshot is deduplicated');
    $assert($r['workers'][0]['worked_seconds_complete'] === 8 * 3600, 'duplicate row does not double duration');
});
$run('T23 same source ID with changed content fails closed', static function () use ($journey, $assess, $assert): void {
    $changed = $journey(); $changed['scheduled_seconds'] = 7 * 3600;
    $r = $assess([$journey(), $changed]);
    $assert($r['status'] === 'REVIEW_REQUIRED', 'conflicting same-id snapshots require review');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'conflicting source is not selected or totaled');
    $assert(count($r['workers'][0]['source_conflicts'][0]['conflicting_sources']) === 2, 'both conflicting original source traces are retained');
});
$run('T24 duplicate event IDs are not counted twice', static function () use ($journey, $assess, $assert): void {
    $a = $journey(1); $b = $journey(2, ['work_date_local' => '2027-01-05']);
    $b['work_segments'][0]['source_event_ids'] = $a['work_segments'][0]['source_event_ids'];
    $r = $assess([$a, $b]);
    $assert(count($r['workers'][0]['duplicate_event_conflicts']) === 2, 'both repeated source event IDs are exposed');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'event ownership conflict blocks unique aggregate');
});
$run('T25 absent journey evidence is unknown, not a zero result', static function () use ($worker, $period, $policy, $assert): void {
    $r = JL05::assess($period, [$worker([], ['source_completeness_state' => 'UNKNOWN'])], [$policy()]);
    $assert($r['workers'][0]['status'] === 'UNKNOWN', 'worker without source journeys remains unknown');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'absence is not a zero-hour conclusion');
});
$run('T26 cross-year weekly policy stays pending', static function () use ($journey, $worker, $period, $policy, $assert): void {
    $crossPeriod = ['period_start_local' => '2029-12-29', 'period_end_local_exclusive' => '2030-01-05', 'timezone_id' => 'America/Mexico_City', 'weekly_comparison_window' => true];
    $row = $journey(1, ['work_date_local' => '2029-12-29']);
    $p29 = $policy('2029-12-29', ['policy_version' => 'jl01-v1', 'rule_fingerprint_sha256' => str_repeat('d', 64)]);
    $p30 = $policy('2030-01-01', ['policy_version' => 'jl01-v1', 'rule_fingerprint_sha256' => str_repeat('e', 64), 'ordinary_weekly_max_seconds' => 40 * 3600]);
    $r = JL05::assess($crossPeriod, [$worker([$row])], [$p29, $p30]);
    $assert($r['workers'][0]['weekly_comparison']['state'] === 'PENDING_COUNSEL', 'cross-effective rules are not automatically attributed');
    $assert($r['workers'][0]['weekly_comparison']['candidate_excess_seconds'] === null, 'no cross-year excess is fabricated');
});
$run('T27 M11-like tolerance metadata does not alter seconds', static function () use ($journey, $assess, $assert): void {
    $a = $journey(); $b = $journey(); $b['m11_tolerance_minutes'] = 15;
    $one = $assess([$a]); $two = $assess([$b]);
    $assert($one['workers'][0]['journeys'][0]['worked_seconds'] === $two['workers'][0]['journeys'][0]['worked_seconds'], 'unrecognized tolerance metadata cannot mutate worked seconds');
    $assert($one['workers'][0]['journeys'][0]['excess_vs_schedule_seconds'] === $two['workers'][0]['journeys'][0]['excess_vs_schedule_seconds'], 'tolerance cannot alter excess');
});
$run('T28 contract comparison remains unknown when only legal policy exists', static function () use ($journey, $assess, $assert): void {
    $r = $assess([$journey()]); $daily = $r['workers'][0]['daily_comparisons'][0];
    $assert($daily['contract_daily_limit_seconds'] === null, 'statutory policy is not substituted for individual contract');
    $assert($daily['ordinary_daily_limit_candidate_seconds'] === 0, 'normative comparison remains a distinct projection');
});
$run('T29 administrative rejected or revoked states stay separate', static function () use ($journey, $worker, $period, $policy, $assert): void {
    foreach (['REJECTED', 'REVOKED'] as $state) {
        $decision = ['decision_kind' => 'OVERTIME', 'status' => $state, 'source_ref' => 'decision-' . $state];
        $r = JL05::assess($period, [$worker([$journey()], ['administrative_decision_snapshot' => $decision])], [$policy()]);
        $assert($r['workers'][0]['administrative_authorization']['status'] === $state, $state . ' must remain separately traceable');
        $assert($r['workers'][0]['journeys'][0]['worked_seconds'] === 8 * 3600, $state . ' cannot erase factual time');
    }
});
$run('T30 missing interval trace prevents complete aggregate', static function () use ($journey, $assess, $assert): void {
    $row = $journey(); $row['work_segments'][0]['start_utc'] = null; $row['work_segments'][0]['end_utc'] = null;
    $r = $assess([$row]);
    $assert($r['workers'][0]['status'] === 'REVIEW_REQUIRED', 'positive complete seconds require interval trace for overlap safety');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'unverifiable interval does not yield complete aggregate');
});
$run('M06 rejected and revoked incidents never become overtime authorization', static function () use ($journey, $assess, $assert): void {
    foreach (['REJECTED', 'REVOKED'] as $state) {
        $r = $assess([$journey(1, ['administrative_references' => [['source' => 'M06', 'status' => $state, 'kind' => 'INCIDENCE']]])]);
        $assert($r['workers'][0]['administrative_authorization']['status'] === 'NOT_PROVIDED', 'M06 ' . $state . ' incidence is not overtime authorization');
        $assert($r['workers'][0]['journeys'][0]['worked_seconds'] === 8 * 3600, 'M06 ' . $state . ' does not rewrite worked seconds');
    }
});
$run('candidate thresholds remain projections and not legal decisions', static function () use ($journey, $assess, $assert): void {
    $daily = $journey(1, ['worked_seconds' => 13 * 3600, 'scheduled_seconds' => 8 * 3600]);
    $r = $assess([$daily]); $j = $r['workers'][0]['journeys'][0];
    $daily = $r['workers'][0]['daily_comparisons'][0];
    $assert($daily['ordinary_daily_limit_candidate_seconds'] === 5 * 3600, 'daily ordinary excess is calculated as its own projection');
    $assert($daily['candidate_beyond_article66_daily_threshold_seconds'] === 3600, 'daily Article 66 threshold comparison stays separate');
    $assert($r['legal_classification'] === 'PENDING_COUNSEL' && !array_key_exists('payable_seconds', $r), 'threshold does not decide legal status or pay');
});
$run('J2 source values are consumed without recomputation', static function () use ($journey, $assess, $assert): void {
    $row = $journey(1, ['worked_seconds' => 9 * 3600, 'outside_schedule_candidate_seconds' => 5400, 'overtime_candidate_seconds' => 3600]);
    $j = $assess([$row])['workers'][0]['journeys'][0];
    $assert($j['worked_seconds'] === 9 * 3600, 'worked seconds equal the explicit effective J2 total');
    $assert($j['outside_schedule_candidate_seconds'] === 5400 && $j['net_over_schedule_candidate_seconds'] === 3600, 'distinct J2 candidate fields are preserved exactly');
});
$run('J2 snapshot disagreement is rejected rather than recalculated', static function () use ($journey, $assess, $assert): void {
    $row = $journey(); $row['worked_seconds'] = 7 * 3600;
    try { $assess([$row]); $assert(false, 'J2/top-level mismatch must fail closed'); }
    catch (InvalidArgumentException $error) { $assert($error->getMessage() === 'J2_WORKED_SECONDS_SOURCE_MISMATCH', 'source mismatch has an explicit error'); }
});
$run('JL05 does not load JL01 or JL04 implementations', static function () use ($assert): void {
    $assert(!class_exists('modelo\\v2\\labor\\LaborWorkingTimePolicyService', false), 'JL01 is not loaded');
    $assert(!class_exists('modelo\\v2\\labor\\LaborWorkplaceConsolidationService', false), 'JL04 is not loaded');
});
$run('historical revision ordering is canonicalized', static function () use ($journey, $assess, $assert): void {
    $row = $journey();
    $old = $row['j2_revisions'][0]; $old['id'] = 12; $old['revision_no'] = 1; $old['is_effective'] = false; $old['status'] = 'SUPERSEDED'; $old['worked_seconds'] = 5 * 3600;
    $effective = $row['j2_revisions'][0]; $effective['id'] = 13; $effective['revision_no'] = 2; $effective['j1_revision_id'] = 11;
    $row['j2_revisions'] = [$old, $effective];
    $reversed = $row; $reversed['j2_revisions'] = array_reverse($row['j2_revisions']);
    $one = $assess([$row]); $two = $assess([$reversed]);
    $assert($one['input_fingerprint_sha256'] === $two['input_fingerprint_sha256'], 'revision input order does not alter canonical fingerprint');
});
$run('worked interval without source event IDs blocks unique totals', static function () use ($journey, $assess, $assert): void {
    $row = $journey(); $row['work_segments'][0]['source_event_ids'] = [];
    $r = $assess([$row]);
    $assert($r['workers'][0]['review_reasons'][0] === 'WORK_INTERVAL_TRACE_INCOMPLETE', 'missing event provenance is explicit');
    $assert($r['workers'][0]['worked_seconds_complete'] === null, 'missing event identity cannot produce a unique aggregate');
});
$run('J2 linked to a different J1 revision fails closed', static function () use ($journey, $assess, $assert): void {
    $row = $journey(); $row['j2_revisions'][0]['j1_revision_id'] = 999;
    try { $assess([$row]); $assert(false, 'J1/J2 mismatch must not be arbitrated'); }
    catch (InvalidArgumentException $error) { $assert($error->getMessage() === 'J2_J1_REVISION_MISMATCH', 'link mismatch is explicit'); }
});
$run('multiple shifts on one day use one daily limit comparison', static function () use ($journey, $assess, $assert): void {
    $a = $journey(1, ['worked_seconds' => 5 * 3600, 'scheduled_seconds' => 5 * 3600, 'start_utc' => '2027-01-04T15:00:00Z']);
    $b = $journey(2, ['worked_seconds' => 5 * 3600, 'scheduled_seconds' => 5 * 3600, 'start_utc' => '2027-01-04T21:00:00Z']);
    $r = $assess([$a, $b]);
    $assert($r['workers'][0]['daily_comparisons'][0]['shift_count'] === 2, 'same-day shifts are evaluated as one worker-day');
    $assert($r['workers'][0]['daily_comparisons'][0]['ordinary_daily_limit_candidate_seconds'] === 2 * 3600, 'daily cap applies to total evidenced seconds for the day');
});
$run('overnight daily attribution stays pending', static function () use ($journey, $assess, $assert): void {
    $row = $journey(1, ['start_utc' => '2027-01-05T05:00:00Z', 'end_utc' => '2027-01-05T13:00:00Z', 'shift_category' => 'NIGHT']);
    $daily = $assess([$row])['workers'][0]['daily_comparisons'][0];
    $assert($daily['ordinary_daily_limit_candidate_seconds'] === null, 'cross-midnight total is not assigned to one legal day');
    $assert($daily['reason'] === 'OVERNIGHT_DAILY_ATTRIBUTION_PENDING_COUNSEL', 'overnight question is explicit');
});
$run('deterministic replay and order-independent fingerprint', static function () use ($journey, $worker, $period, $policy, $assert): void {
    $a = $journey(1); $b = $journey(2, ['work_date_local' => '2027-01-05']);
    $one = JL05::assess($period, [$worker([$a, $b])], [$policy()]);
    $two = JL05::assess($period, [$worker([$b, $a])], [$policy()]);
    $assert($one['input_fingerprint_sha256'] === $two['input_fingerprint_sha256'], 'input order does not affect fingerprint');
    $assert($one === $two, 'replay has identical output and no side effects');
});
$run('source trace includes J1 J2, schedule and effective events', static function () use ($journey, $assess, $assert): void {
    $trace = $assess([$journey()])['workers'][0]['source_trace'][0];
    $assert($trace['source_trace']['schedule_fingerprint'] === 'schedule-1', 'schedule source fingerprint is retained');
    $assert($trace['j2_effective_revision']['effective_revision_id'] === 12, 'effective J2 revision is traceable');
    $assert($trace['j1_effective_revision']['effective_revision_id'] === 11, 'effective J1 revision is traceable');
});
$run('multiple effective revisions fail explicitly', static function () use ($journey, $assess, $assert): void {
    $row = $journey(); $row['j2_revisions'][] = ['id' => 999, 'revision_no' => 2, 'is_effective' => true, 'status' => 'CALCULATED', 'worked_seconds' => 7 * 3600];
    try { $assess([$row]); $assert(false, 'multiple effective J2 revisions must fail closed'); }
    catch (InvalidArgumentException $error) { $assert($error->getMessage() === 'MULTIPLE_EFFECTIVE_J2_REVISIONS', 'specific effective revision conflict is explicit'); }
});

if ($failures !== []) {
    fwrite(STDERR, 'JL05 tests: FAIL (' . count($failures) . ' failures, ' . $assertions . ' assertions, ' . $cases . ' cases)' . PHP_EOL);
    foreach ($failures as $failure) fwrite(STDERR, '- ' . $failure . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, 'JL05 tests: PASS (' . $assertions . ' assertions, ' . $cases . ' cases)' . PHP_EOL);

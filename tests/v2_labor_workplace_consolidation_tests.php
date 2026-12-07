<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/labor/LaborWorkplaceConsolidationService.php';

use modelo\v2\labor\LaborWorkplaceConsolidationService as JL04;

$assertions = 0;
$cases = 0;
$failures = [];

$assert = static function (bool $condition, string $message) use (&$assertions, &$failures): void {
    $assertions++;
    if (!$condition) $failures[] = $message;
};

$period = [
    'period_start_local' => '2027-01-04',
    'period_end_local_exclusive' => '2027-01-11',
    'timezone_id' => 'America/Mexico_City',
    'period_basis' => 'TECHNICAL_TEST_WINDOW',
];

$journey = static function (
    int $shiftId = 1,
    int $workerId = 10,
    int $workplaceId = 2,
    int $stationId = 8,
    string $date = '2027-01-04',
    string $start = '2027-01-04T15:00:00Z',
    string $end = '2027-01-04T23:00:00Z',
    ?int $seconds = 28800,
    array $options = []
): array {
    $effectiveJ1 = [
        'id' => (int)($options['j1_id'] ?? ($shiftId * 10 + 1)),
        'revision_no' => 1,
        'is_effective' => true,
        'status' => $options['j1_status'] ?? 'EXACT_PAIR',
        'level2_status' => $options['level2_status'] ?? 'VERIFIED',
        'fingerprint' => 'j1-' . $shiftId,
    ];
    $effectiveJ2 = [
        'id' => (int)($options['j2_id'] ?? ($shiftId * 10 + 2)),
        'revision_no' => 1,
        'is_effective' => true,
        'j1_revision_id' => $effectiveJ1['id'],
        'status' => $options['j2_status'] ?? 'CALCULATED',
        'fingerprint' => 'j2-' . $shiftId,
        'segments' => $options['segments'] ?? [[
            'id' => $shiftId * 100 + 1,
            'pairing_segment_id' => $shiftId * 100 + 2,
            'status' => $options['segment_status'] ?? 'CALCULATED',
            'seconds_worked' => $seconds,
            'worked_start_utc' => $start,
            'worked_end_utc' => $end,
            'entry_punch_id' => $options['entry_punch_id'] ?? ($shiftId * 1000 + 1),
            'exit_punch_id' => $options['exit_punch_id'] ?? ($shiftId * 1000 + 2),
        ]],
    ];
    if (isset($options['j1_revisions'])) $j1Revisions = $options['j1_revisions'];
    else $j1Revisions = [$effectiveJ1];
    if (isset($options['j2_revisions'])) $j2Revisions = $options['j2_revisions'];
    else $j2Revisions = [$effectiveJ2];

    return [
        'scheduled_shift_id' => $shiftId,
        'worker_id' => $workerId,
        'workplace_id' => $workplaceId,
        'physical_station_id' => $stationId,
        'place_mapping_status' => $options['place_mapping_status'] ?? 'RESOLVED',
        'work_date_local' => $date,
        'timezone_local' => 'America/Mexico_City',
        'scheduled_seconds' => array_key_exists('scheduled_seconds', $options) ? $options['scheduled_seconds'] : 28800,
        'journey_kind' => $options['journey_kind'] ?? 'WORK',
        'schedule_fingerprint' => 'schedule-' . $shiftId,
        'employer' => array_key_exists('employer', $options)
            ? $options['employer']
            : ['identity_status' => 'VERIFIED', 'employer_id' => 'EMP-ADMON', 'source_ref' => 'fixture:employer-master'],
        'j1_revisions' => $j1Revisions,
        'j2_revisions' => $j2Revisions,
        'm06_evaluations' => $options['m06_evaluations'] ?? [],
        'coverage_references' => $options['coverage_references'] ?? [],
    ];
};

$group = static function (array $report, int $workerIndex = 0, int $employerIndex = 0): array {
    return $report['workers'][$workerIndex]['employer_groups'][$employerIndex] ?? [];
};
$run = static function (string $name, callable $test) use (&$cases, &$failures): void {
    $cases++;
    try { $test(); } catch (Throwable $error) { $failures[] = $name . ': ' . $error->getMessage(); }
};

$run('single station and source trace', static function () use ($period, $journey, $assert, $group): void {
    $report = JL04::consolidate($period, [$journey()]);
    $g = $group($report);
    $assert($report['status'] === JL04::STATUS_COMPLETE, 'single-station result should be technically complete');
    $assert($report['workers'][0]['worker_id'] === 10, 'canonical worker identity must be preserved');
    $assert($g['workplaces'][0]['technically_complete_worked_seconds_known_sum'] === 28800, 'worked seconds should use integer seconds');
    $assert($g['source_traces'][0]['effective_j2_revision_id'] === 12, 'effective source revision must be traceable');
});

$run('multi-station consolidation without worker duplication', static function () use ($period, $journey, $assert, $group): void {
    $report = JL04::consolidate($period, [$journey(1, 10, 2, 8), $journey(2, 10, 9, 14, '2027-01-05', '2027-01-05T15:00:00Z', '2027-01-05T19:00:00Z', 14400)]);
    $g = $group($report);
    $assert(count($report['workers']) === 1, 'same person must remain one worker across stations');
    $assert(count($g['workplaces']) === 2, 'station/locality breakdown should be preserved');
    $assert($g['known_interval_seconds_sum'] === 43200, 'source intervals should consolidate by worker');
    $assert($report['workers'][0]['technical_totals']['technically_complete_worked_seconds_known_sum'] === 43200, 'worker-level technical total must span workplaces');
});

$run('locality change preserves each source locality', static function () use ($period, $journey, $assert, $group): void {
    $g = $group(JL04::consolidate($period, [$journey(1, 10, 2, 8), $journey(2, 10, 9, 14, '2027-01-05')]));
    $assert(array_column($g['workplaces'], 'workplace_id') === [2, 9], 'workplace attribution should be stable and sorted');
});

$run('duplicate persisted row is counted once', static function () use ($period, $journey, $assert, $group): void {
    $g = $group(JL04::consolidate($period, [$journey(), $journey()]));
    $assert($g['source_traces'][0]['scheduled_shift']['scheduled_shift_id'] === 1, 'duplicate page must retain one source row');
    $assert($g['known_interval_seconds_sum'] === 28800, 'duplicate page must not double time');
});

$run('same source ID with changed content fails closed', static function () use ($period, $journey, $assert): void {
    $changed = $journey(); $changed['scheduled_seconds'] = 27000;
    $report = JL04::consolidate($period, [$journey(), $changed]);
    $assert($report['status'] === JL04::STATUS_REVIEW_REQUIRED, 'conflicting source ID requires review');
    $assert($report['workers'] === [], 'conflicting persisted row must not be selected');
    $assert(count($report['source_conflicts'][0]['conflicting_fingerprints']) === 2, 'both conflicting snapshots must be traceable');
});

$run('all conflicting snapshots remain represented', static function () use ($period, $journey, $assert): void {
    $a = $journey(); $b = $journey(); $c = $journey();
    $b['scheduled_seconds'] = 27000; $c['scheduled_seconds'] = 26000;
    $report = JL04::consolidate($period, [$a, $b, $c]);
    $assert(count($report['source_conflicts'][0]['conflicting_fingerprints']) === 3, 'third conflicting snapshot must not be dropped');
});

$run('historical J1/J2 revisions are retained but not summed', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey();
    $oldJ1 = $row['j1_revisions'][0]; $oldJ1['id'] = 11; $oldJ1['revision_no'] = 0; $oldJ1['is_effective'] = false;
    $oldJ2 = $row['j2_revisions'][0]; $oldJ2['id'] = 12; $oldJ2['revision_no'] = 0; $oldJ2['is_effective'] = false;
    $row['j1_revisions'][] = $oldJ1; $row['j2_revisions'][] = $oldJ2;
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['known_interval_seconds_sum'] === 28800, 'only the single effective J2 is counted');
    $assert(count($g['source_traces'][0]['j2_revisions']) === 2, 'historical revisions remain auditable');
});

$run('two effective revisions are a conflict', static function () use ($period, $journey, $assert): void {
    $row = $journey(); $row['j2_revisions'][] = $row['j2_revisions'][0]; $row['j2_revisions'][1]['id'] = 999;
    $report = JL04::consolidate($period, [$row]);
    $assert($report['status'] === JL04::STATUS_REVIEW_REQUIRED, 'duplicate effective revision must not be resolved by input order');
});

$run('same punch reused across journeys is flagged', static function () use ($period, $journey, $assert, $group): void {
    $a = $journey(1); $b = $journey(2, 10, 9, 14, '2027-01-05');
    $b['j2_revisions'][0]['segments'][0]['entry_punch_id'] = $a['j2_revisions'][0]['segments'][0]['entry_punch_id'];
    $report = JL04::consolidate($period, [$a, $b]);
    $assert($report['status'] === JL04::STATUS_REVIEW_REQUIRED, 'duplicate event ownership should require review');
    $assert(count($group($report)['event_ownership_conflicts']) === 1, 'event conflict should be attached to the worker group');
});

$run('same punch repeated inside a journey is flagged', static function () use ($period, $journey, $assert): void {
    $row = $journey();
    $row['j2_revisions'][0]['segments'][] = [
        'id' => 102, 'status' => 'CALCULATED', 'seconds_worked' => 300,
        'worked_start_utc' => '2027-01-05T01:00:00Z', 'worked_end_utc' => '2027-01-05T01:05:00Z',
        'entry_punch_id' => 1001, 'exit_punch_id' => 8888,
    ];
    $report = JL04::consolidate($period, [$row]);
    $assert($report['status'] === JL04::STATUS_REVIEW_REQUIRED, 'same effective punch in separate segments is a conflict');
});

$run('partial interval overlap is detected', static function () use ($period, $journey, $assert, $group): void {
    $a = $journey(1, 10, 2, 8, '2027-01-04', '2027-01-04T15:00:00Z', '2027-01-04T23:00:00Z');
    $b = $journey(2, 10, 9, 14, '2027-01-05', '2027-01-04T22:00:00Z', '2027-01-05T02:00:00Z', 14400);
    $g = $group(JL04::consolidate($period, [$a, $b]));
    $assert($g['overlap_seconds'] === 3600, 'partial overlap seconds should be exact');
    $assert($g['unique_elapsed_union_seconds'] === 39600, 'union should avoid double-counting overlap');
    $assert($g['status'] === JL04::STATUS_REVIEW_REQUIRED, 'overlap is not silently adjudicated');
});

$run('full interval overlap is detected', static function () use ($period, $journey, $assert, $group): void {
    $a = $journey(1, 10, 2, 8, '2027-01-04', '2027-01-04T15:00:00Z', '2027-01-04T23:00:00Z');
    $b = $journey(2, 10, 9, 14, '2027-01-05', '2027-01-04T15:00:00Z', '2027-01-04T23:00:00Z');
    $g = $group(JL04::consolidate($period, [$a, $b]));
    $assert($g['overlap_seconds'] === 28800, 'full overlap should report repeated elapsed duration');
    $assert($g['unique_elapsed_union_seconds'] === 28800, 'full overlap union must not double-count');
});

$run('worker-level overlap is detected across verified employer groups', static function () use ($period, $journey, $assert): void {
    $a = $journey(1, 10, 2, 8); $a['employer'] = ['identity_status' => 'VERIFIED', 'employer_id' => 'EMP-A', 'source_ref' => 'HR-A'];
    $b = $journey(2, 10, 9, 14, '2027-01-05'); $b['employer'] = ['identity_status' => 'VERIFIED', 'employer_id' => 'EMP-B', 'source_ref' => 'HR-B'];
    $report = JL04::consolidate($period, [$a, $b]);
    $assert($report['workers'][0]['technical_totals']['overlap_seconds'] === 28800, 'worker total must detect overlaps even when employer identities differ');
    $assert($report['workers'][0]['status'] === JL04::STATUS_REVIEW_REQUIRED, 'cross-group overlap requires worker-level review');
    $assert($report['workers'][0]['technical_totals']['unique_elapsed_union_seconds'] === 28800, 'worker-level union remains descriptive');
});

$run('missing UTC interval does not become zero or a unique total', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey(); unset($row['j2_revisions'][0]['segments'][0]['worked_start_utc']);
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['known_interval_seconds_sum'] === 28800, 'persisted source seconds remain visible');
    $assert($g['unique_elapsed_union_seconds'] === null, 'unverifiable interval union must be unknown');
});

$run('unknown result never becomes zero', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey(); $row['j1_revisions'] = []; $row['j2_revisions'] = [];
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['workplaces'][0]['unknown_worked_seconds_known_sum'] === null, 'absent J1/J2 must not emit zero worked time');
    $assert($g['status'] === JL04::STATUS_UNKNOWN, 'missing source should be UNKNOWN, not a false conflict or complete result');
});

$run('partial result remains provisional', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey(1, 10, 2, 8, '2027-01-04', '2027-01-04T15:00:00Z', '2027-01-04T19:00:00Z', 14400, ['j1_status' => 'PARTIAL_MISSING_OUT', 'level2_status' => 'INCOMPLETE', 'j2_status' => 'PARTIAL_DATA']);
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['workplaces'][0]['provisional_worked_seconds_known_sum'] === 14400, 'known partial seconds remain in provisional bucket');
    $assert($g['workplaces'][0]['technically_complete_worked_seconds_known_sum'] === null, 'provisional seconds are not confirmed');
    $assert($g['known_interval_seconds_sum'] === 14400, 'partial aggregate remains an explicit known partial total');
});

$run('missing segment seconds remain unknown', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey(); $row['j2_revisions'][0]['segments'][0]['seconds_worked'] = null;
    $row['j2_revisions'][0]['segments'][0]['worked_start_utc'] = null;
    $row['j2_revisions'][0]['segments'][0]['worked_end_utc'] = null;
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['workplaces'][0]['unknown_worked_seconds_known_sum'] === null, 'NULL segment seconds cannot become zero');
    $assert($g['unique_elapsed_union_seconds'] === null, 'unknown segment blocks a complete interval union');
});

$run('explicit rest is distinct from missing schedule', static function () use ($period, $journey, $assert, $group): void {
    $rest = $journey(1, 10, 2, 8, '2027-01-04', '2027-01-04T15:00:00Z', '2027-01-04T15:00:00Z', 0, ['journey_kind' => 'DAY_OFF_RECORDED', 'segments' => [], 'scheduled_seconds' => 0]);
    $rest['j1_revisions'] = []; $rest['j2_revisions'] = [];
    $g = $group(JL04::consolidate($period, [$rest]));
    $assert($g['workplaces'][0]['scheduled_seconds_known_sum'] === 0, 'explicit zero schedule is valid evidence of rest');
    $assert(count($g['workplaces'][0]['explicit_rest_references']) === 1, 'rest provenance should be retained');
    $missing = $journey(2, 11, 2, 8, '2027-01-05', '2027-01-05T15:00:00Z', '2027-01-05T15:00:00Z', 0, ['scheduled_seconds' => null, 'segments' => []]);
    $missing['j1_revisions'] = []; $missing['j2_revisions'] = [];
    $g2 = $group(JL04::consolidate($period, [$missing]));
    $assert($g2['workplaces'][0]['scheduled_seconds_known_sum'] === null, 'missing schedule duration remains null');
});

$run('incidences remain separate from worked seconds', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey();
    $row['m06_evaluations'] = [
        ['id' => 77, 'revision_no' => 2, 'calculation_revision_id' => 12, 'status' => 'FINAL', 'human_review_status' => 'APPROVED', 'effect_current' => true, 'incidence_refs' => [['id' => 3, 'kind' => 'ABSENCE']]],
        ['id' => 76, 'revision_no' => 1, 'calculation_revision_id' => 11, 'status' => 'SUPERSEDED', 'human_review_status' => 'HISTORICAL', 'effect_current' => false, 'incidence_refs' => []],
    ];
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['known_interval_seconds_sum'] === 28800, 'M06 incidence cannot rewrite persisted worked seconds');
    $currentM06 = array_values(array_filter($g['workplaces'][0]['administrative_references'], static fn(array $ref): bool => $ref['effect_current']));
    $assert(($currentM06[0]['id'] ?? null) === 77, 'effective administrative provenance remains visible');
    $assert(count($g['workplaces'][0]['administrative_references']) === 2, 'current and historical M06 references remain separately traceable');
});

$run('night shift crossing midnight uses persisted UTC seconds', static function () use ($period, $journey, $assert, $group): void {
    $night = $journey(1, 10, 2, 8, '2027-01-04', '2027-01-05T05:00:00Z', '2027-01-05T13:00:00Z', 28800);
    $g = $group(JL04::consolidate($period, [$night]));
    $assert($g['known_interval_seconds_sum'] === 28800, 'overnight shift duration should remain exact');
    $assert($g['source_traces'][0]['scheduled_shift']['work_date_local'] === '2027-01-04', 'source local work date remains unchanged');
    $assert(JL04::consolidate($period, [$night])['legal_week_evaluation'] === 'PENDING_COUNSEL', 'legal day/week attribution remains pending');
});

$run('verified employers are separated; unknown employer is not inferred', static function () use ($period, $journey, $assert): void {
    $a = $journey(1, 10, 2, 8); $a['employer'] = ['identity_status' => 'VERIFIED', 'employer_id' => 'EMP-A', 'source_ref' => 'HR-MASTER-1'];
    $b = $journey(2, 10, 9, 14, '2027-01-05'); $b['employer'] = ['identity_status' => 'VERIFIED', 'employer_id' => 'EMP-B', 'source_ref' => 'HR-MASTER-2'];
    $report = JL04::consolidate($period, [$a, $b]);
    $assert(count($report['workers'][0]['employer_groups']) === 2, 'verified employer identities remain separated');
    $unknownRow = $journey(); $unknownRow['employer'] = ['identity_status' => 'UNKNOWN', 'reason' => 'NO_VERIFIED_SOURCE'];
    $unknown = JL04::consolidate($period, [$unknownRow]);
    $assert($unknown['workers'][0]['employer_groups'][0]['employer_identity']['status'] === 'UNKNOWN', 'employer is never inferred from worker or locality');
    $assert($unknown['workers'][0]['employer_groups'][0]['workplaces'][0]['technically_complete_worked_seconds_known_sum'] === 28800, 'unknown employer does not erase complete persisted time evidence');
    $assert($unknown['workers'][0]['employer_groups'][0]['status'] === JL04::STATUS_PROVISIONAL, 'unknown employer blocks complete employer-level consolidation');
    $assert($unknown['legal_compliance'] === null, 'employer uncertainty cannot produce legal compliance');
});

$run('unresolved physical station stays separate from locality', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey(); $row['physical_station_id'] = null; $row['place_mapping_status'] = 'UNRESOLVED';
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['workplaces'][0]['workplace_id'] === 2, 'locality ID must be retained independently');
    $assert($g['workplaces'][0]['physical_station_id'] === null, 'unresolved station is not guessed');
    $assert($g['status'] === JL04::STATUS_PROVISIONAL, 'mapping issue must prevent complete consolidation');
});

$run('coverage never serves as worked-time evidence', static function () use ($period, $journey, $assert, $group): void {
    $row = $journey(1, 10, 2, 8, '2027-01-04', '2027-01-04T15:00:00Z', '2027-01-04T15:00:00Z', 0, ['segments' => []]);
    $row['j1_revisions'] = []; $row['j2_revisions'] = [];
    $row['coverage_references'] = [['coverage_uuid' => 'cov-1', 'revision_no' => 1, 'status' => 'AUTHORIZED', 'workplace_id' => 2, 'effective_from_local' => '2027-01-01', 'effective_to_local_exclusive' => '2027-02-01']];
    $g = $group(JL04::consolidate($period, [$row]));
    $assert($g['workplaces'][0]['unknown_worked_seconds_known_sum'] === null, 'coverage must not create work seconds');
    $assert($g['workplaces'][0]['coverage_references'][0]['used_as_work_evidence'] === false, 'coverage is provenance only');
});

$run('Palo Solo and Autolavado authorization is not work evidence', static function () use ($period, $journey, $assert): void {
    $row = $journey(); $row['workplace_id'] = 2; $row['physical_station_id'] = 9;
    $row['authorization_scope'] = ['palo_solo' => true, 'autolavado_department' => true];
    $report = JL04::consolidate($period, [$row]);
    $assert($report['workers'][0]['employer_groups'][0]['workplaces'][0]['workplace_id'] === 2, 'ACL metadata must not reattribute locality');
    $assert($report['workers'][0]['employer_groups'][0]['known_interval_seconds_sum'] === 28800, 'only J1/J2 evidence contributes time');
});

$run('order-independent output and idempotence', static function () use ($period, $journey, $assert): void {
    $a = $journey(1); $b = $journey(2, 10, 9, 14, '2027-01-05');
    $left = JL04::consolidate($period, [$a, $b]);
    $right = JL04::consolidate($period, [$b, $a]);
    $assert($left['input_fingerprint_sha256'] === $right['input_fingerprint_sha256'], 'input fingerprint must ignore row order');
    $assert($left['workers'] === $right['workers'], 'normalized output must be deterministic');
    $reversed = $journey();
    $reversed['j1_revisions'] = array_reverse($reversed['j1_revisions']);
    $reversed['j2_revisions'][0]['segments'] = array_reverse($reversed['j2_revisions'][0]['segments']);
    $same = JL04::consolidate($period, [$reversed]);
    $assert(JL04::consolidate($period, [$journey()])['input_fingerprint_sha256'] === $same['input_fingerprint_sha256'], 'revision and segment ordering must be normalized');
});

$run('JL01 remains an optional snapshot with no runtime dependency', static function () use ($assert): void {
    $assert(!class_exists('modelo\\v2\\labor\\LaborWorkingTimePolicyService', false), 'JL04 must not load or invoke JL01');
});

$run('JL01 policy snapshot is metadata only; cross-year remains pending', static function () use ($period, $journey, $assert): void {
    $policy = ['policy_version' => 'jl01-v1', 'rule_fingerprint_sha256' => str_repeat('a', 64), 'effective_date' => '2027-01-01'];
    $report = JL04::consolidate($period, [$journey()], $policy);
    $assert($report['policy_snapshot']['policy_version'] === 'jl01-v1', 'JL01 policy snapshot version should be traceable');
    $assert($report['legal_week_evaluation'] === 'PENDING_COUNSEL', 'policy metadata cannot decide legal accumulation');
    $assert($report['overtime_payable_seconds'] === null, 'no payroll conclusion is produced');
});

$run('cross-year reporting period is technical only', static function () use ($journey, $assert): void {
    $crossYear = ['period_start_local' => '2029-12-31', 'period_end_local_exclusive' => '2030-01-07', 'timezone_id' => 'America/Mexico_City'];
    $row = $journey(1, 10, 2, 8, '2030-01-01', '2030-01-01T15:00:00Z', '2030-01-01T23:00:00Z');
    $report = JL04::consolidate($crossYear, [$row]);
    $assert($report['period_kind'] === 'TECHNICAL_REPORTING_WINDOW', 'no legal workweek is invented');
    $assert($report['legal_week_evaluation'] === 'PENDING_COUNSEL', 'year boundary legal attribution is unresolved');
});

$run('identical result can be regenerated without side effects', static function () use ($period, $journey, $assert): void {
    $one = JL04::consolidate($period, [$journey()]);
    $two = JL04::consolidate($period, [$journey()]);
    $assert($one === $two, 'pure deterministic service should be idempotent');
});

if ($failures !== []) {
    fwrite(STDERR, 'JL04 tests: FAIL (' . count($failures) . ' failures, ' . $assertions . ' assertions, ' . $cases . ' cases)' . PHP_EOL);
    foreach ($failures as $failure) fwrite(STDERR, '- ' . $failure . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'JL04 tests: PASS (' . $assertions . ' assertions, ' . $cases . ' cases)' . PHP_EOL);

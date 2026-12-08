<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/labor/LaborWorkingTimePolicyService.php';
require_once __DIR__ . '/../modelo/v2/labor/LaborScheduledWorkingTimeAssessmentService.php';

use modelo\v2\labor\LaborScheduledWorkingTimeAssessmentService as JL03;
use modelo\v2\labor\LaborWorkingTimePolicyService as JL01;

$cases = 0;
$assertions = 0;
$failures = [];
$run = static function (string $name, callable $test) use (&$cases, &$failures): void {
    $cases++;
    try { $test(); }
    catch (Throwable $e) { $failures[] = $name . ': ' . $e->getMessage(); }
};
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
};
$utc = static function (string $date, string $time, bool $nextDay = false): string {
    $local = new DateTimeImmutable($date . ' ' . $time, new DateTimeZone('America/Mexico_City'));
    if ($nextDay) $local = $local->modify('+1 day');
    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
};
$period = static function (string $start): array {
    $end = (new DateTimeImmutable($start, new DateTimeZone('UTC')))->modify('+7 days')->format('Y-m-d');
    return ['period_ref' => 'period-' . $start, 'period_start_local' => $start, 'period_end_local_exclusive' => $end,
        'workweek_anchor_local' => $start, 'timezone_id' => 'America/Mexico_City', 'period_basis' => 'WEEKLY_SCHEDULE'];
};
$schedule = static function (string $worker, string $place, string $date, array $opts = []) use ($utc): array {
    $state = $opts['state'] ?? 'SCHEDULED';
    $segments = [];
    if ($state === 'SCHEDULED' && isset($opts['times'])) {
        [$start, $end, $overnight] = $opts['times'];
        $segments[] = ['segment_ref' => $opts['segment_ref'] ?? 'segment-' . $date . '-' . $place,
            'type' => $opts['segment_type'] ?? 'WORK', 'start_utc' => $utc($date, $start),
            'end_utc' => $utc($date, $end, $overnight), 'may_leave_status' => $opts['may_leave_status'] ?? 'UNKNOWN'];
    } elseif ($state === 'SCHEDULED' && ($opts['segments_complete'] ?? true) === false) {
        $segments = $opts['segments'] ?? [];
    }
    return [
        'source_ref' => $opts['source_ref'] ?? 'schedule-' . $date . '-' . $place,
        'source_kind' => $opts['source_kind'] ?? 'MATERIALIZED',
        'revision_state' => $opts['revision_state'] ?? 'EFFECTIVE',
        'revision_ref' => $opts['revision_ref'] ?? 'revision-' . $date . '-' . $place,
        'worker_ref' => $worker, 'workplace_ref' => $place,
        'physical_station_ref' => $opts['physical_station_ref'] ?? 'physical-' . $place,
        'scheduled_local_date' => $date, 'timezone_id' => $opts['timezone_id'] ?? 'America/Mexico_City',
        'state' => $state, 'segments_complete' => $opts['segments_complete'] ?? true,
        'assignment_ref' => $state === 'SCHEDULED' ? ($opts['assignment_ref'] ?? 'assignment-' . $place) : null,
        'template_ref' => $state === 'SCHEDULED' ? ($opts['template_ref'] ?? 'template-' . $place) : null,
        'template_version' => $state === 'SCHEDULED' ? ($opts['template_version'] ?? 1) : null,
        'effective_from' => $date, 'effective_until' => null,
        'recorded_at_utc' => $opts['recorded_at_utc'] ?? '2026-12-01T12:00:00Z',
        'segments' => $segments,
    ];
};
$contractResult = static function (string $worker, string $date, array $opts = []): array {
    $status = $opts['status'] ?? 'VERIFIED';
    $snapshot = null;
    if ($status === 'VERIFIED') {
        $weekday = (int)(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('N');
        $distribution = [];
        for ($d = 1; $d <= 7; $d++) $distribution[] = ['iso_weekday' => $d,
            'status' => $d <= 5 ? 'WORK' : 'REST', 'ordinary_seconds' => $d <= 5 ? ($opts['daily'] ?? 28800) : 0];
        $snapshot = ['snapshot_ref' => $opts['snapshot_ref'] ?? 'contract-' . $worker,
            'effective_from' => $opts['effective_from'] ?? '2020-01-01', 'effective_until' => $opts['effective_until'] ?? null,
            'working_time' => ['daily_contracted_seconds' => $opts['daily'] ?? 28800,
                'weekly_contracted_seconds' => $opts['weekly'] ?? 144000, 'weekly_distribution' => $distribution]];
    }
    return ['worker_ref' => $worker, 'local_date' => $date,
        'result' => ['status' => $status, 'snapshot' => $snapshot, 'reason' => $status === 'VERIFIED' ? 'VERIFIED_SNAPSHOT' : 'NO_VERIFIED_SNAPSHOT_FOR_QUERY',
            'input_fingerprint_sha256' => hash('sha256', $worker . $date . $status)]];
};
$fixture = static function (string $start, array $options = []) use ($period, $schedule, $contractResult): array {
    $p = $period($start);
    $dates = [];
    for ($i = 0; $i < 7; $i++) $dates[] = (new DateTimeImmutable($start, new DateTimeZone('UTC')))->modify('+' . $i . ' days')->format('Y-m-d');
    $worker = $options['worker_ref'] ?? 'worker-101';
    $places = $options['places'] ?? ['workplace-A'];
    $rows = [];
    foreach ($places as $place) {
        foreach ($dates as $i => $date) {
            if (isset($options['rows'][$place][$date])) {
                foreach ($options['rows'][$place][$date] as $custom) $rows[] = $custom;
                continue;
            }
            $opts = $i < 5 ? ['times' => ['08:00', '16:00', false]] : ['state' => 'DAY_OFF'];
            $rows[] = $schedule($worker, $place, $date, $opts);
        }
    }
    $workerSnapshot = ['worker_ref' => $worker, 'source_completeness_state' => $options['completeness'] ?? 'COMPLETE',
        'expected_workplace_refs' => $options['expected_places'] ?? $places, 'schedule_snapshots' => $rows,
        'coverage_refs' => $options['coverage_refs'] ?? []];
    $contracts = [];
    if (($options['contract_status'] ?? 'VERIFIED') !== 'NONE') {
        foreach ($dates as $date) $contracts[] = $contractResult($worker, $date, [
            'status' => $options['contract_status'] ?? 'VERIFIED', 'daily' => $options['contract_daily'] ?? 28800,
            'weekly' => $options['contract_weekly'] ?? 144000, 'snapshot_ref' => $options['contract_ref'] ?? 'contract-' . $worker]);
    }
    $policy = [];
    if (($options['policy'] ?? true) && preg_match('/^(2026|2027|2028|2029|2030)-/', $start)) $policy[] = JL01::policyForDate($start);
    return [$p, [$workerSnapshot], $contracts, $policy];
};
$assess = static fn(array $input): array => JL03::assess($input[0], $input[1], $input[2], $input[3]);
$worker = static fn(array $result): array => $result['workers'][0] ?? [];

$run('J03-01 ordinary complete week', static function () use ($fixture, $assess, $worker, $assert): void {
    $r = $worker($assess($fixture('2027-01-04')));
    $assert($r['scheduled_work_seconds'] === 144000, 'five scheduled shifts total forty hours');
    $assert($r['status'] === 'COMPLETE', 'complete inputs produce a complete technical assessment');
});
$run('J03-02 contractual daily excess', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $start = '2027-01-04'; $row = $schedule('worker-101', 'workplace-A', $start, ['times' => ['07:00', '16:00', false]]);
    $input = $fixture($start, ['contract_daily' => 25200]); $input[1][0]['schedule_snapshots'][0] = $row;
    $r = $worker($assess($input));
    $assert($r['daily'][0]['contractual_comparison']['excess_seconds'] === 7200, 'contract comparator stays separate');
});
$run('J03-03 normative weekly excess', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04');
    foreach ($input[1][0]['schedule_snapshots'] as &$row) if ($row['state'] === 'SCHEDULED') {
        $row['segments'][0]['end_utc'] = (new DateTimeImmutable($row['segments'][0]['start_utc']))->modify('+10 hours')->format('Y-m-d\TH:i:s\Z');
    }
    unset($row); $r = $worker($assess($input));
    $assert($r['normative_weekly_comparison']['excess_seconds'] === 14400, '50 scheduled hours exceed the 2027 reference by four hours');
    $assert($r['normative_weekly_comparison']['status'] === 'COMPARED', 'weekly comparison has a single-year rule');
});
$run('J03-04 contractual unknown remains unknown', static function () use ($fixture, $assess, $worker, $assert): void {
    $r = $worker($assess($fixture('2027-01-04', ['contract_status' => 'UNKNOWN'])));
    $assert($r['contractual_weekly_comparison']['status'] === 'UNKNOWN', 'no normative fallback is used');
});
foreach ([2026 => '2026-01-05', 2027 => '2027-01-04', 2028 => '2028-01-03', 2029 => '2029-01-01', 2030 => '2030-01-07'] as $year => $start) {
    $run('J03-year-' . $year, static function () use ($fixture, $assess, $worker, $year, $assert): void {
        $r = $worker($assess($fixture(substr((string)$year, 0, 4) === (string)$year ? match ($year) {2026=>'2026-01-05',2027=>'2027-01-04',2028=>'2028-01-03',2029=>'2029-01-01',default=>'2030-01-07'} : '2027-01-04')));
        $expected = [2026=>172800,2027=>165600,2028=>158400,2029=>151200,2030=>144000][$year];
        $assert($r['normative_weekly_comparison']['limit_seconds'] === $expected, 'JL01 versioned weekly limit used');
    });
}
$run('J03-10 diurnal classification', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][0] = $schedule('worker-101','workplace-A','2027-01-04',['times'=>['08:00','16:00',false]]);
    $r=$worker($assess($input)); $assert($r['daily'][0]['normative_comparison']['status'] === 'COMPARED' && $r['daily'][0]['shift_category']==='DAY', 'JL01 classifies a single daytime interval');
});
$run('J03-11 nocturnal classification', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][0] = $schedule('worker-101','workplace-A','2027-01-04',['times'=>['22:00','23:00',false]]);
    $r=$worker($assess($input)); $assert($r['daily'][0]['shift_category']==='NIGHT', 'night classification is read from JL01');
});
$run('J03-12 mixed classification', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][0] = $schedule('worker-101','workplace-A','2027-01-04',['times'=>['18:00','22:00',false]]);
    $r = $worker($assess($input)); $assert($r['daily'][0]['normative_comparison']['status'] === 'COMPARED' && $r['daily'][0]['shift_category']==='MIXED', 'JL01 mixed category is consumed');
});
$run('J03-13 overnight daily attribution pending', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][0] = $schedule('worker-101','workplace-A','2027-01-04',['times'=>['22:00','06:00',true]]);
    $r = $worker($assess($input)); $assert($r['daily'][0]['normative_comparison']['status'] === 'PENDING_POLICY', 'no date attribution is selected');
});
$run('J03-14 week crosses annual policy change', static function () use ($fixture, $assess, $worker, $assert): void {
    $r = $worker($assess($fixture('2026-12-28')));
    $assert($r['normative_weekly_comparison']['status'] === 'PENDING_POLICY', 'no weekly cap is prorated');
});
$run('J03-15 explicit rest day', static function () use ($fixture, $assess, $worker, $assert): void {
    $r = $worker($assess($fixture('2027-01-04')));
    $assert($r['daily'][5]['schedule_state'] === 'DAY_OFF', 'only explicit day off is named as such');
});
$run('J03-16 unscheduled is not rest', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][5] = $schedule('worker-101','workplace-A','2027-01-09',['state'=>'UNSCHEDULED']);
    $assert($worker($assess($input))['daily'][5]['schedule_state'] === 'UNSCHEDULED', 'unscheduled remains distinct from day off');
    $empty=$fixture('2027-01-04',['completeness'=>'PARTIAL']); $empty[1][0]['schedule_snapshots']=[];
    $assert($worker($assess($empty))['scheduled_work_seconds'] === null, 'no evidence is not converted to zero scheduled time');
});
$run('J03-17 missing schedule slot makes partial', static function () use ($fixture, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); array_pop($input[1][0]['schedule_snapshots']);
    $r = $worker($assess($input)); $assert($r['status'] === 'PARTIAL' && $r['scheduled_work_seconds'] === 144000, 'known hours retained without extrapolation');
});
$run('J03-18 declared partial keeps known seconds', static function () use ($fixture, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04',['completeness'=>'PARTIAL']);
    $r = $worker($assess($input)); $assert($r['scheduled_work_seconds'] === 144000 && $r['status'] === 'PARTIAL', 'partial source is not extended');
});
$run('J03-19 schedule changes midweek by effective row', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][1] = $schedule('worker-101','workplace-A','2027-01-05',['times'=>['08:00','14:00',false],'template_ref'=>'template-v2','template_version'=>2]);
    $assert($worker($assess($input))['scheduled_work_seconds'] === 136800, 'only effective row duration is summed');
});
$run('J03-20 multiple nonoverlapping workplaces consolidate once', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04',['places'=>['workplace-A','workplace-B']]);
    $input[1][0]['schedule_snapshots'] = array_values(array_filter($input[1][0]['schedule_snapshots'], static fn($r)=>$r['workplace_ref']==='workplace-A'));
    foreach (range(0,6) as $i) { $date=(new DateTimeImmutable('2027-01-04'))->modify('+' . $i . ' days')->format('Y-m-d');
        $input[1][0]['schedule_snapshots'][] = $i===1 ? $schedule('worker-101','workplace-B',$date,['times'=>['16:00','20:00',false]]) : $schedule('worker-101','workplace-B',$date,['state'=>'UNSCHEDULED']); }
    $r = $worker($assess($input)); $assert($r['scheduled_work_seconds'] === 158400 && count($r['by_workplace'])===2, 'worker total and place breakdown retained');
});
$run('J03-21 coverage reference adds no hours', static function () use ($fixture, $assess, $worker, $assert): void {
    $a = $worker($assess($fixture('2027-01-04'))); $b = $worker($assess($fixture('2027-01-04',['coverage_refs'=>['coverage-1','coverage-2']])));
    $assert($a['scheduled_work_seconds'] === $b['scheduled_work_seconds'], 'coverage is provenance only');
});
$run('J03-22 overlapping workplaces review without double total', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04',['places'=>['workplace-A','workplace-B']]);
    $input[1][0]['schedule_snapshots'] = array_values(array_filter($input[1][0]['schedule_snapshots'], static fn($r)=>$r['workplace_ref']==='workplace-A'));
    foreach (range(0,6) as $i) { $date=(new DateTimeImmutable('2027-01-04'))->modify('+' . $i . ' days')->format('Y-m-d');
        $input[1][0]['schedule_snapshots'][] = $i===0 ? $schedule('worker-101','workplace-B',$date,['times'=>['08:00','16:00',false]]) : $schedule('worker-101','workplace-B',$date,['state'=>'UNSCHEDULED']); }
    $r = $worker($assess($input)); $assert($r['status']==='REVIEW_REQUIRED' && $r['scheduled_work_seconds']===144000, 'overlap flagged and union counted once');
});
$run('J03-23 historical revision retained but not accumulated', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04');
    $old = $schedule('worker-101','workplace-A','2027-01-04',['times'=>['06:00','16:00',false],'revision_state'=>'HISTORICAL','source_ref'=>'old-revision']);
    $input[1][0]['schedule_snapshots'][] = $old;
    $r = $worker($assess($input)); $assert($r['scheduled_work_seconds']===144000 && count($r['historical_schedule_snapshots'])===1, 'historical schedule remains traceable');
});
$run('J03-24 exact duplicate materialization is idempotent', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input = $fixture('2027-01-04'); $duplicate = $input[1][0]['schedule_snapshots'][0];
    $duplicate['source_ref']='resolution-copy'; $duplicate['source_kind']='EFFECTIVE_RESOLUTION'; $duplicate['segments'][0]['segment_ref']='resolution-segment';
    $input[1][0]['schedule_snapshots'][]=$duplicate;
    $r=$worker($assess($input)); $assert($r['scheduled_work_seconds']===144000 && count($r['trace']['schedule_source_refs'])===8, 'same slot payload deduplicated while both source references remain traceable');
});
$run('J03-25 contradictory effective source revisions conflict', static function () use ($fixture, $schedule, $assess, $assert): void {
    $input=$fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][]=$schedule('worker-101','workplace-A','2027-01-04',['times'=>['07:00','16:00',false],'source_ref'=>'contradictory']);
    $r=$assess($input); $assert($r['status']==='REVIEW_REQUIRED' && $r['source_conflicts']!==[], 'conflict is preserved rather than selected');
});
$run('J03-26 incomplete materialization retains partial schedule', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input=$fixture('2027-01-04'); $input[1][0]['schedule_snapshots'][0]=$schedule('worker-101','workplace-A','2027-01-04',['segments_complete'=>false]);
    $r=$worker($assess($input)); $assert($r['scheduled_work_seconds']===115200 && $r['status']==='PARTIAL', 'missing segment evidence is not treated as a full shift');
});
$run('J03-27 missing policy remains unknown', static function () use ($fixture, $assess, $worker, $assert): void {
    $r=$worker($assess($fixture('2027-01-04',['policy'=>false])));
    $assert($r['normative_weekly_comparison']['status']==='UNKNOWN', 'no copied policy fallback');
});
$run('J03-28 break with unknown leave status blocks norm comparison', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input=$fixture('2027-01-04'); $row=$schedule('worker-101','workplace-A','2027-01-04',['times'=>['08:00','12:00',false]]);
    $second=$schedule('worker-101','workplace-A','2027-01-04',['times'=>['13:00','16:00',false]]);
    $pause=$schedule('worker-101','workplace-A','2027-01-04',['times'=>['12:00','13:00',false],'segment_type'=>'BREAK','may_leave_status'=>'UNKNOWN']);
    $second['segments'][0]['segment_ref']='segment-afternoon'; $pause['segments'][0]['segment_ref']='segment-pause';
    $row['segments'][]=$pause['segments'][0]; $row['segments'][]=$second['segments'][0];
    $input[1][0]['schedule_snapshots'][0]=$row; $r=$worker($assess($input));
    $assert($r['normative_weekly_comparison']['status']==='NOT_COMPARABLE' && $r['contractual_weekly_comparison']['status']==='NOT_COMPARABLE', 'unknown pause treatment is not guessed');
});
$run('J03-29 contractual version change stays pending', static function () use ($fixture, $assess, $worker, $assert): void {
    $input=$fixture('2027-01-04'); foreach ($input[2] as $i=>&$row) if ($i===6) $row['result']['snapshot']['snapshot_ref']='contract-v2'; unset($row);
    $r=$worker($assess($input)); $assert($r['contractual_weekly_comparison']['status']==='PENDING_POLICY', 'contract change not collapsed');
});
$run('J03-30 local timezone and source traceability', static function () use ($fixture, $schedule, $assess, $worker, $assert): void {
    $input=$fixture('2027-01-04',['places'=>['workplace-A','workplace-B']]);
    $input[1][0]['schedule_snapshots']=array_values(array_filter($input[1][0]['schedule_snapshots'],static fn($r)=>$r['workplace_ref']==='workplace-A'));
    foreach(range(0,6) as $i){$date=(new DateTimeImmutable('2027-01-04'))->modify('+' . $i . ' days')->format('Y-m-d');
        $input[1][0]['schedule_snapshots'][]=$i===0?$schedule('worker-101','workplace-B',$date,['times'=>['16:00','20:00',false],'timezone_id'=>'America/Tijuana']):$schedule('worker-101','workplace-B',$date,['state'=>'UNSCHEDULED','timezone_id'=>'America/Tijuana']);}
    $r=$worker($assess($input));
    $assert($r['scheduled_work_seconds']===158400 && count($r['by_workplace'])===2, 'different locality timezone does not duplicate elapsed seconds');
    $assert(count($r['trace']['assignment_refs'])===2 && count($r['trace']['template_refs'])===2, 'assignment and template lineage retained');
});
$run('J03-31 repeat input is idempotent', static function () use ($fixture, $assess, $assert): void {
    $input=$fixture('2027-01-04'); $a=$assess($input); $b=$assess($input);
    $assert($a['input_fingerprint_sha256']===$b['input_fingerprint_sha256'] && $a===$b, 'replay gives identical output');
});
$run('J03-32 input order does not alter result', static function () use ($fixture, $assess, $assert): void {
    $input=$fixture('2027-01-04'); $a=$assess($input);
    $input[1][0]['schedule_snapshots']=array_reverse($input[1][0]['schedule_snapshots']);
    $input[2]=array_reverse($input[2]); $b=$assess($input);
    $assert($a['input_fingerprint_sha256']===$b['input_fingerprint_sha256'] && $a===$b, 'canonicalization is order independent');
});

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    fwrite(STDERR, 'JL03_FAIL cases=' . $cases . ' assertions=' . $assertions . "\n");
    exit(1);
}
echo 'JL03_PASS cases=' . $cases . ' assertions=' . $assertions . "\n";

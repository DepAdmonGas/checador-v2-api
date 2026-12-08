<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/labor/LaborContractualWorkingTimeService.php';

use modelo\v2\labor\LaborContractualWorkingTimeService as JL02;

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

$distribution = static function (int $seconds = 28800): array {
    $days = [];
    for ($day = 1; $day <= 7; $day++) $days[] = [
        'iso_weekday' => $day,
        'status' => $day <= 5 ? 'WORK' : 'REST',
        'ordinary_seconds' => $day <= 5 ? $seconds : 0,
    ];
    return $days;
};
$snapshot = static function (array $overrides = []) use ($distribution): array {
    $base = [
        'snapshot_ref' => 'snap-1',
        'worker_identity' => ['status' => 'VERIFIED', 'canonical_worker_ref' => 'worker-opaque-10', 'source_ref' => 'identity-source-1'],
        'employment_relation_ref' => 'relation-opaque-10',
        'legal_employer' => ['status' => 'UNKNOWN', 'employer_ref' => null, 'source_ref' => null],
        'contract_source' => ['verification_status' => 'VERIFIED', 'source_kind' => 'APPROVED_DOCUMENT_REFERENCE', 'source_ref' => 'contract-source-1', 'revision_ref' => 'source-rev-1'],
        'effective_from' => '2027-01-01',
        'effective_until' => '2028-01-01',
        'recorded_at_utc' => '2026-12-07T15:00:00Z',
        'revision_no' => 1,
        'supersedes_snapshot_ref' => null,
        'working_time' => [
            'verification_status' => 'VERIFIED',
            'shift_type' => 'DAY',
            'daily_contracted_seconds' => 28800,
            'weekly_contracted_seconds' => 144000,
            'weekly_distribution' => $distribution(),
            'rest_pattern' => ['status' => 'EXPLICIT', 'source_ref' => 'contract-source-1'],
        ],
        'source_trace' => [['source_ref' => 'contract-source-1', 'revision_ref' => 'source-rev-1']],
    ];
    foreach ($overrides as $key => $value) {
        if (is_array($value) && is_array($base[$key] ?? null)) $base[$key] = array_replace_recursive($base[$key], $value);
        else $base[$key] = $value;
    }
    return $base;
};
$resolve = static fn(array $snapshots, string $date = '2027-03-01', ?string $relation = 'relation-opaque-10', ?string $knownAt = null): array =>
    JL02::resolveSnapshot($snapshots, 'worker-opaque-10', $relation, $date, $knownAt);

$run('JL02-T01 verified contractual snapshot', static function () use ($snapshot, $resolve, $assert): void {
    $r = $resolve([$snapshot()]);
    $assert($r['status'] === 'VERIFIED', 'verified source returns a verified condition');
    $assert($r['snapshot']['working_time']['weekly_contracted_seconds'] === 144000, 'contracted seconds remain intact');
});
$run('JL02-T02 missing contract remains unknown', static function () use ($resolve, $assert): void {
    $r = $resolve([]);
    $assert($r['status'] === 'UNKNOWN', 'absence stays unknown');
    $assert($r['snapshot'] === null, 'no synthetic default snapshot is created');
});
$run('JL02-T03 lower contractual condition is not raised to a legal cap', static function () use ($snapshot, $resolve, $assert): void {
    $r = $resolve([$snapshot()]);
    $assert($r['snapshot']['working_time']['weekly_contracted_seconds'] === 144000, 'lower contractual weekly amount is preserved');
    $assert(!array_key_exists('statutory_max_seconds', $r['snapshot']['working_time']), 'service does not substitute statutory limits');
});
$run('JL02-T04 effective interval has inclusive start and exclusive end', static function () use ($snapshot, $resolve, $assert): void {
    $s = $snapshot(['effective_from' => '2027-03-01', 'effective_until' => '2027-04-01']);
    $assert($resolve([$s], '2027-03-01')['status'] === 'VERIFIED', 'start date is included');
    $assert($resolve([$s], '2027-04-01')['reason'] === 'NO_VERSION_COVERS_QUERY_DATE', 'end date is excluded');
});
$run('JL02-T05 effective contract versions change without rewriting history', static function () use ($snapshot, $resolve, $assert): void {
    $old = $snapshot(['snapshot_ref' => 'snap-old', 'effective_until' => '2027-07-01']);
    $new = $snapshot([
        'snapshot_ref' => 'snap-new', 'effective_from' => '2027-07-01', 'effective_until' => '2028-01-01',
        'recorded_at_utc' => '2027-06-15T12:00:00Z', 'revision_no' => 2, 'supersedes_snapshot_ref' => 'snap-old',
        'contract_source' => ['source_ref' => 'contract-source-2', 'revision_ref' => 'source-rev-2'],
        'source_trace' => [['source_ref' => 'contract-source-2', 'revision_ref' => 'source-rev-2']],
        'working_time' => ['weekly_contracted_seconds' => 126000, 'daily_contracted_seconds' => 25200],
    ]);
    $new['working_time']['weekly_distribution'] = array_map(static fn(array $day): array => $day['status'] === 'WORK'
        ? ['iso_weekday' => $day['iso_weekday'], 'status' => 'WORK', 'ordinary_seconds' => 25200]
        : $day, $new['working_time']['weekly_distribution']);
    $oldResult = $resolve([$old, $new], '2027-06-30');
    $newResult = $resolve([$old, $new], '2027-07-01');
    $assert($oldResult['snapshot']['snapshot_ref'] === 'snap-old', 'prior effective version remains queryable');
    $assert($newResult['snapshot']['snapshot_ref'] === 'snap-new', 'new version applies at its effective start');
    $assert(count($newResult['history']) === 2, 'both versions remain in history');
    $assert($newResult['history'][0]['working_time']['weekly_contracted_seconds'] === 144000, 'prior working-time values remain in the returned history');
});
$run('JL02-T06 variable weekly distribution remains partial', static function () use ($snapshot, $distribution, $resolve, $assert): void {
    $rows = array_map(static fn(array $day): array => $day['status'] === 'WORK'
        ? ['iso_weekday' => $day['iso_weekday'], 'status' => 'VARIABLE', 'ordinary_seconds' => null] : $day, $distribution());
    $s = $snapshot(['working_time' => ['verification_status' => 'INCOMPLETE', 'shift_type' => 'VARIABLE', 'daily_contracted_seconds' => null, 'weekly_distribution' => $rows]]);
    $r = $resolve([$s]);
    $assert($r['status'] === 'PARTIAL', 'variable hours remain partial without invented daily values');
    $assert($r['snapshot']['working_time']['daily_contracted_seconds'] === null, 'unknown daily value remains null');
});
$run('JL02-T07 DAY NIGHT MIXED types are preserved as source categories', static function () use ($snapshot, $resolve, $assert): void {
    foreach (['DAY', 'NIGHT', 'MIXED'] as $type) {
        $r = $resolve([$snapshot(['working_time' => ['shift_type' => $type]])]);
        $assert($r['snapshot']['working_time']['shift_type'] === $type, $type . ' remains unclassified by JL02');
    }
});
$run('JL02-T08 incomplete hours remain partial', static function () use ($snapshot, $distribution, $resolve, $assert): void {
    $s = $snapshot(['working_time' => ['verification_status' => 'INCOMPLETE', 'weekly_distribution' => array_slice($distribution(), 0, 4), 'weekly_contracted_seconds' => null]]);
    $r = $resolve([$s]);
    $assert($r['status'] === 'PARTIAL', 'missing weekday data remains partial');
    $assert($r['snapshot']['working_time']['weekly_distribution'] !== [], 'available source facts remain visible');
});
$run('JL02-T09 explicit weekly rest is preserved', static function () use ($snapshot, $resolve, $assert): void {
    $r = $resolve([$snapshot()]);
    $assert($r['snapshot']['working_time']['weekly_distribution'][5]['status'] === 'REST', 'only explicit REST rows are treated as rest');
    $assert($r['snapshot']['working_time']['rest_pattern']['status'] === 'EXPLICIT', 'rest source reference remains explicit');
});
$run('JL02-T10 absent schedule evidence is not rest', static function () use ($resolve, $assert): void {
    $r = $resolve([]);
    $assert($r['status'] === 'UNKNOWN' && $r['reason'] !== 'REST_DAY', 'absence never becomes a rest-day assertion');
});
$run('JL02-T11 overlapping versions fail closed', static function () use ($snapshot, $resolve, $assert): void {
    $a = $snapshot(['snapshot_ref' => 'snap-a', 'effective_until' => '2027-08-01']);
    $b = $snapshot(['snapshot_ref' => 'snap-b', 'effective_from' => '2027-07-01', 'effective_until' => '2028-01-01', 'revision_no' => 2]);
    $r = $resolve([$a, $b], '2027-07-15');
    $assert($r['status'] === 'CONFLICTED', 'overlap is not settled by revision order');
    $assert(count($r['overlap_conflicts']) === 1, 'conflicting interval references are reported');
});
$run('JL02-T12 schedule and contract remain independent', static function () use ($resolve, $assert): void {
    $r = $resolve([]);
    $assert($r['status'] === 'UNKNOWN', 'programmed hours without a contractual snapshot cannot create a contract result');
});
$run('JL02-T13 station change does not create a second contractual person', static function () use ($snapshot, $resolve, $assert): void {
    $a = $resolve([$snapshot()], '2027-03-01');
    $b = $resolve([$snapshot()], '2027-03-02');
    $assert($a['worker_ref'] === $b['worker_ref'], 'contract identity is independent of station/day context');
    $assert($a['snapshot']['snapshot_ref'] === $b['snapshot']['snapshot_ref'], 'same effective contract remains one worker snapshot');
});
$run('JL02-T14 unknown legal employer remains explicit', static function () use ($snapshot, $resolve, $assert): void {
    $r = $resolve([$snapshot()]);
    $assert($r['snapshot']['legal_employer']['status'] === 'UNKNOWN', 'workplace is not used to infer a legal employer');
    $assert($r['status'] === 'VERIFIED', 'unknown employer does not erase otherwise verified contracted hours');
    $conflictedEmployer = $resolve([$snapshot(['legal_employer' => ['status' => 'CONFLICTED']])]);
    $assert($conflictedEmployer['status'] === 'CONFLICTED', 'conflicting employer attribution remains visible in the aggregate state');
});
$run('JL02-T15 multiple simultaneous relations need explicit selection', static function () use ($snapshot, $resolve, $assert): void {
    $a = $snapshot(['snapshot_ref' => 'rel-a', 'employment_relation_ref' => 'relation-a']);
    $b = $snapshot(['snapshot_ref' => 'rel-b', 'employment_relation_ref' => 'relation-b']);
    $r = $resolve([$a, $b], '2027-03-01', null);
    $assert($r['status'] === 'CONFLICTED', 'simultaneous relations are not combined');
    $assert($r['reason'] === 'AMBIGUOUS_EMPLOYMENT_RELATION', 'relation ambiguity is identified');
});
$run('JL02-T16 recorded-time cutoff preserves what was known historically', static function () use ($snapshot, $resolve, $assert): void {
    $old = $snapshot(['snapshot_ref' => 'known-old', 'effective_until' => '2027-07-01']);
    $new = $snapshot(['snapshot_ref' => 'known-new', 'effective_from' => '2027-07-01', 'revision_no' => 2, 'supersedes_snapshot_ref' => 'known-old', 'recorded_at_utc' => '2027-08-01T00:00:00Z']);
    $before = $resolve([$old, $new], '2027-07-15', 'relation-opaque-10', '2027-07-20T00:00:00Z');
    $after = $resolve([$old, $new], '2027-07-15', 'relation-opaque-10', '2027-08-02T00:00:00Z');
    $assert($before['status'] === 'UNKNOWN', 'a not-yet-recorded version is not exposed in historical knowledge');
    $assert($after['snapshot']['snapshot_ref'] === 'known-new', 'later cutoff selects the later recorded effective version');
});
$run('JL02-T17 input order has deterministic idempotent output', static function () use ($snapshot, $resolve, $assert): void {
    $old = $snapshot(['snapshot_ref' => 'old', 'effective_until' => '2027-07-01']);
    $new = $snapshot(['snapshot_ref' => 'new', 'effective_from' => '2027-07-01', 'revision_no' => 2]);
    $a = $resolve([$old, $new], '2027-08-01');
    $b = $resolve([$new, $old], '2027-08-01');
    $assert($a === $b, 'permuting snapshots produces byte-equivalent values');
    $assert($a['input_fingerprint_sha256'] === $b['input_fingerprint_sha256'], 'permutation preserves fingerprint');
});
$run('JL02-T18 same stable reference with different content is conflict', static function () use ($snapshot, $resolve, $assert): void {
    $a = $snapshot();
    $b = $snapshot(['working_time' => ['weekly_contracted_seconds' => 126000]]);
    $r = $resolve([$a, $b]);
    $reversed = $resolve([$b, $a]);
    $assert($r['status'] === 'CONFLICTED', 'different content under one reference is not selected');
    $assert($r['reason'] === 'SNAPSHOT_REFERENCE_CONTENT_CONFLICT', 'duplicate conflict reason is explicit');
    $assert($r === $reversed, 'conflicting duplicate result is independent of source order');
});
$run('JL02-T19 distribution total disagreement is conflict', static function () use ($snapshot, $resolve, $assert): void {
    $s = $snapshot(['working_time' => ['weekly_contracted_seconds' => 143999]]);
    $r = $resolve([$s]);
    $assert($r['status'] === 'CONFLICTED', 'weekly total is not silently repaired from daily rows');
});
$run('JL02-T20 JL02 does not apply statutory policy across a year boundary', static function () use ($snapshot, $resolve, $assert): void {
    $s = $snapshot(['effective_from' => '2029-12-01', 'effective_until' => '2030-02-01']);
    $a = $resolve([$s], '2029-12-31');
    $b = $resolve([$s], '2030-01-01');
    $assert($a['snapshot']['working_time']['weekly_contracted_seconds'] === $b['snapshot']['working_time']['weekly_contracted_seconds'], 'contract values remain source facts on both sides of the year');
    $assert($a['legal_classification'] === 'PENDING_COUNSEL' && $b['legal_classification'] === 'PENDING_COUNSEL', 'legal comparison is outside JL02');
});
$run('JL02-T21 a gap between versions remains unknown', static function () use ($snapshot, $resolve, $assert): void {
    $a = $snapshot(['snapshot_ref' => 'gap-a', 'effective_until' => '2027-06-01']);
    $b = $snapshot(['snapshot_ref' => 'gap-b', 'effective_from' => '2027-07-01']);
    $r = $resolve([$a, $b], '2027-06-15');
    $assert($r['status'] === 'UNKNOWN', 'service does not extend a previous version across a gap');
});
$run('JL02-T22 missing recorded-time provenance cannot be verified', static function () use ($snapshot, $resolve, $assert): void {
    $r = $resolve([$snapshot(['recorded_at_utc' => null])]);
    $assert($r['status'] === 'PARTIAL', 'missing recorded time downgrades verification');
    $assert($r['reason'] === 'CONTRACT_SOURCE_NOT_VERIFIED', 'provenance gap is explicit');
});
$run('JL02-T23 salary or personal identifiers are rejected', static function () use ($snapshot, $resolve, $assert): void {
    try {
        $s = $snapshot(); $s['salary_amount'] = 123;
        $resolve([$s]);
        $assert(false, 'sensitive fields must be rejected');
    } catch (InvalidArgumentException $error) {
        $assert($error->getMessage() === 'SENSITIVE_FIELD_NOT_ALLOWED', 'sensitive data has a stable rejection');
    }
});
$run('JL02-T24 scheduled or legal limits cannot supply a missing contract', static function () use ($resolve, $assert): void {
    $r = $resolve([]);
    $assert($r['snapshot'] === null, 'no schedule or policy input can be substituted for contract data');
    $assert($r['reason'] === 'NO_VERIFIED_SNAPSHOT_FOR_QUERY', 'source absence remains explicit');
});

$run('adjacent versions do not overlap', static function () use ($snapshot, $resolve, $assert): void {
    $a = $snapshot(['snapshot_ref' => 'adjacent-a', 'effective_until' => '2027-07-01']);
    $b = $snapshot(['snapshot_ref' => 'adjacent-b', 'effective_from' => '2027-07-01', 'revision_no' => 2]);
    $r = $resolve([$a, $b], '2027-07-01');
    $assert($r['status'] === 'VERIFIED' && $r['snapshot']['snapshot_ref'] === 'adjacent-b', 'half-open versions meet without overlap');
});
$run('identical snapshot replay is counted once', static function () use ($snapshot, $resolve, $assert): void {
    $s = $snapshot();
    $r = $resolve([$s, $s]);
    $assert($r['status'] === 'VERIFIED' && count($r['history']) === 1, 'identical stable snapshot replay is idempotent');
});
$run('verified values require matching source provenance', static function () use ($snapshot, $resolve, $assert): void {
    $s = $snapshot(); $s['source_trace'] = [];
    $r = $resolve([$s]);
    $assert($r['status'] === 'PARTIAL', 'missing contract-source lineage prevents verified status');
    $assert($r['reason'] === 'CONTRACT_SOURCE_NOT_VERIFIED', 'missing lineage has an explicit reason');
});
$run('explicit zero hours are not converted to unknown', static function () use ($snapshot, $resolve, $assert): void {
    $s = $snapshot(['working_time' => ['daily_contracted_seconds' => 0, 'weekly_contracted_seconds' => 0,
        'weekly_distribution' => array_map(static fn(int $day): array => ['iso_weekday' => $day, 'status' => 'REST', 'ordinary_seconds' => 0], range(1, 7))]]);
    $r = $resolve([$s]);
    $assert($r['snapshot']['working_time']['weekly_contracted_seconds'] === 0, 'explicit zero is preserved as an explicit source value');
});

if ($failures !== []) {
    fwrite(STDERR, 'JL02 tests: FAIL (' . count($failures) . ' failures, ' . $assertions . ' assertions, ' . $cases . ' cases)' . PHP_EOL);
    foreach ($failures as $failure) fwrite(STDERR, '- ' . $failure . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, 'JL02 tests: PASS (' . $assertions . ' assertions, ' . $cases . ' cases)' . PHP_EOL);

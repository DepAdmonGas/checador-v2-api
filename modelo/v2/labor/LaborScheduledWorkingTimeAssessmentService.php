<?php

declare(strict_types=1);

namespace modelo\v2\labor;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/**
 * Pure technical comparison of explicit scheduled-time snapshots.
 * This service never reads persistence and never turns a schedule into worked time.
 */
final class LaborScheduledWorkingTimeAssessmentService
{
    public const SERVICE_VERSION = 'jl03-scheduled-working-time-assessment-v1.0';

    /**
     * @param array<string,mixed> $period
     * @param list<array<string,mixed>> $workerSnapshots
     * @param list<array<string,mixed>> $contractResults JL02 resolveSnapshot outputs keyed by worker_ref/local_date.
     * @param list<array<string,mixed>> $policySnapshots JL01 policyForDate outputs.
     * @return array<string,mixed>
     */
    public static function assess(
        array $period,
        array $workerSnapshots,
        array $contractResults = [],
        array $policySnapshots = []
    ): array {
        $period = self::normalizePeriod($period);
        $policies = self::normalizePolicies($policySnapshots);
        $contracts = self::normalizeContracts($contractResults, $period);
        $normalized = self::normalizeWorkers($workerSnapshots, $period);
        $results = [];
        foreach ($normalized['workers'] as $worker) {
            $results[] = self::assessWorker($worker, $period, $contracts, $policies, $normalized['conflicts']);
        }
        usort($results, static fn(array $a, array $b): int => strcmp($a['worker_ref'], $b['worker_ref']));
        $status = $normalized['conflicts'] !== [] ? 'REVIEW_REQUIRED' : self::aggregateStatus($results);
        $fingerprintInput = [
            'service_version' => self::SERVICE_VERSION,
            'period' => $period,
            'workers' => $normalized['workers'],
            'source_conflicts' => $normalized['conflicts'],
            'contract_results' => $contracts,
            'policy_snapshots' => $policies,
        ];
        return [
            'service_version' => self::SERVICE_VERSION,
            'period' => $period,
            'status' => $status,
            'workers' => $results,
            'source_conflicts' => $normalized['conflicts'],
            'worked_seconds' => null,
            'attendance_evidence' => false,
            'overtime_or_payable_conclusion' => null,
            'legal_compliance' => null,
            'input_fingerprint_sha256' => self::fingerprint($fingerprintInput),
        ];
    }

    private static function normalizePeriod(array $period): array
    {
        $start = self::date((string)($period['period_start_local'] ?? ''), 'INVALID_PERIOD_START');
        $end = self::date((string)($period['period_end_local_exclusive'] ?? ''), 'INVALID_PERIOD_END');
        if ($end <= $start) throw new InvalidArgumentException('INVALID_PERIOD_RANGE');
        $ref = self::ref($period['period_ref'] ?? null, 'INVALID_PERIOD_REFERENCE');
        $anchor = self::date((string)($period['workweek_anchor_local'] ?? ''), 'INVALID_WORKWEEK_ANCHOR');
        if ($anchor !== $start) throw new InvalidArgumentException('PERIOD_MUST_START_AT_EXPLICIT_WEEK_ANCHOR');
        $zone = self::timezone((string)($period['timezone_id'] ?? ''), 'INVALID_PERIOD_TIMEZONE');
        $asKnownAt = $period['as_known_at_utc'] ?? null;
        if ($asKnownAt !== null) $asKnownAt = self::utc((string)$asKnownAt, 'INVALID_AS_KNOWN_AT');
        $basis = self::enum($period['period_basis'] ?? 'WEEKLY_SCHEDULE', ['WEEKLY_SCHEDULE'], 'INVALID_PERIOD_BASIS');
        return [
            'period_ref' => $ref,
            'period_start_local' => $start,
            'period_end_local_exclusive' => $end,
            'workweek_anchor_local' => $anchor,
            'timezone_id' => $zone,
            'as_known_at_utc' => $asKnownAt,
            'period_basis' => $basis,
        ];
    }

    private static function normalizePolicies(array $snapshots): array
    {
        $byDate = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_POLICY_SNAPSHOT');
            $date = self::date((string)($snapshot['effective_date'] ?? ''), 'INVALID_POLICY_EFFECTIVE_DATE');
            $version = self::ref($snapshot['policy_version'] ?? null, 'INVALID_POLICY_VERSION');
            $fingerprint = strtolower((string)($snapshot['rule_fingerprint_sha256'] ?? ''));
            if (!preg_match('/\A[a-f0-9]{64}\z/', $fingerprint)) throw new InvalidArgumentException('INVALID_POLICY_FINGERPRINT');
            $ordinary = self::nullableSeconds($snapshot['ordinary_weekly_max_seconds'] ?? null, 'INVALID_POLICY_WEEKLY_LIMIT');
            $daily = $snapshot['daily_max_seconds'] ?? null;
            if (!is_array($daily)) throw new InvalidArgumentException('INVALID_POLICY_DAILY_LIMITS');
            $normalizedDaily = [];
            foreach (['DAY', 'NIGHT', 'MIXED'] as $category) {
                $normalizedDaily[$category] = self::nullableSeconds($daily[$category] ?? null, 'INVALID_POLICY_DAILY_LIMIT');
            }
            $item = [
                'effective_date' => $date,
                'effective_from_local_date' => self::date((string)($snapshot['effective_from_local_date'] ?? $date), 'INVALID_POLICY_EFFECTIVE_FROM'),
                'effective_through_local_date' => self::date((string)($snapshot['effective_through_local_date'] ?? $date), 'INVALID_POLICY_EFFECTIVE_THROUGH'),
                'policy_version' => $version,
                'ordinary_weekly_max_seconds' => $ordinary,
                'daily_max_seconds' => $normalizedDaily,
                'rule_fingerprint_sha256' => $fingerprint,
            ];
            if ($item['effective_through_local_date'] < $item['effective_from_local_date']) throw new InvalidArgumentException('INVALID_POLICY_RANGE');
            if (isset($byDate[$date]) && $byDate[$date] !== $item) throw new InvalidArgumentException('CONFLICTING_POLICY_SNAPSHOT');
            $byDate[$date] = $item;
        }
        ksort($byDate, SORT_STRING);
        return array_values($byDate);
    }

    private static function normalizeContracts(array $rows, array $period): array
    {
        $byKey = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_array($row['result'] ?? null)) throw new InvalidArgumentException('INVALID_CONTRACT_RESULT');
            $worker = self::ref($row['worker_ref'] ?? null, 'INVALID_CONTRACT_WORKER');
            $date = self::date((string)($row['local_date'] ?? ''), 'INVALID_CONTRACT_DATE');
            if ($date < $period['period_start_local'] || $date >= $period['period_end_local_exclusive']) throw new InvalidArgumentException('CONTRACT_RESULT_OUTSIDE_PERIOD');
            $result = $row['result'];
            $status = self::enum($result['status'] ?? 'UNKNOWN', ['VERIFIED', 'PARTIAL', 'UNKNOWN', 'CONFLICTED'], 'INVALID_CONTRACT_STATUS');
            $snapshot = $result['snapshot'] ?? null;
            if ($snapshot !== null && !is_array($snapshot)) throw new InvalidArgumentException('INVALID_CONTRACT_SNAPSHOT');
            $history = $result['history'] ?? [];
            if (!is_array($history) || !array_is_list($history)) throw new InvalidArgumentException('INVALID_CONTRACT_HISTORY');
            $historyRefs = [];
            foreach ($history as $historical) {
                if (!is_array($historical)) throw new InvalidArgumentException('INVALID_CONTRACT_HISTORY_ENTRY');
                $historyRefs[] = [
                    'snapshot_ref' => self::nullableRef($historical['snapshot_ref'] ?? null, 'INVALID_CONTRACT_HISTORY_REFERENCE'),
                    'effective_from' => isset($historical['effective_from']) ? self::date((string)$historical['effective_from'], 'INVALID_CONTRACT_HISTORY_DATE') : null,
                    'effective_until' => isset($historical['effective_until']) && $historical['effective_until'] !== null ? self::date((string)$historical['effective_until'], 'INVALID_CONTRACT_HISTORY_DATE') : null,
                    'recorded_at_utc' => isset($historical['recorded_at_utc']) && $historical['recorded_at_utc'] !== null ? self::utc((string)$historical['recorded_at_utc'], 'INVALID_CONTRACT_HISTORY_TIME') : null,
                    'revision_no' => is_int($historical['revision_no'] ?? null) ? $historical['revision_no'] : null,
                ];
            }
            usort($historyRefs, static fn(array $a, array $b): int => [$a['effective_from'] ?? '', $a['revision_no'] ?? 0, $a['snapshot_ref'] ?? ''] <=> [$b['effective_from'] ?? '', $b['revision_no'] ?? 0, $b['snapshot_ref'] ?? '']);
            $fingerprint = $result['input_fingerprint_sha256'] ?? null;
            if ($fingerprint !== null && (!is_string($fingerprint) || !preg_match('/\A[a-f0-9]{64}\z/i', $fingerprint))) throw new InvalidArgumentException('INVALID_CONTRACT_RESULT_FINGERPRINT');
            $item = ['worker_ref' => $worker, 'local_date' => $date, 'status' => $status, 'snapshot' => $snapshot,
                'reason' => is_string($result['reason'] ?? null) ? $result['reason'] : null,
                'history_refs' => $historyRefs, 'result_fingerprint_sha256' => $fingerprint];
            $key = $worker . '|' . $date;
            $digest = self::fingerprint($item);
            if (isset($byKey[$key]) && $byKey[$key]['digest'] !== $digest) {
                $byKey[$key] = ['digest' => '', 'item' => ['worker_ref' => $worker, 'local_date' => $date, 'status' => 'CONFLICTED', 'snapshot' => null, 'reason' => 'CONFLICTING_CONTRACT_RESULTS', 'history_refs' => [], 'result_fingerprint_sha256' => null]];
            } elseif (!isset($byKey[$key])) {
                $byKey[$key] = ['digest' => $digest, 'item' => $item];
            }
        }
        ksort($byKey, SORT_STRING);
        return array_values(array_map(static fn(array $entry): array => $entry['item'], $byKey));
    }

    private static function normalizeWorkers(array $snapshots, array $period): array
    {
        $workers = [];
        $conflicts = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_WORKER_SCHEDULE_SNAPSHOT');
            $worker = self::ref($snapshot['worker_ref'] ?? null, 'INVALID_WORKER_REFERENCE');
            $completeness = self::enum($snapshot['source_completeness_state'] ?? 'UNKNOWN', ['COMPLETE', 'PARTIAL', 'UNKNOWN'], 'INVALID_SOURCE_COMPLETENESS');
            $places = $snapshot['expected_workplace_refs'] ?? null;
            if (!is_array($places) || !array_is_list($places)) throw new InvalidArgumentException('INVALID_EXPECTED_WORKPLACES');
            $places = array_values(array_unique(array_map(static fn($v): string => self::ref($v, 'INVALID_WORKPLACE_REFERENCE'), $places)));
            sort($places, SORT_STRING);
            $rows = $snapshot['schedule_snapshots'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) throw new InvalidArgumentException('INVALID_SCHEDULE_ROWS');
            $bySlot = [];
            $history = [];
            foreach ($rows as $row) {
                $item = self::normalizeSchedule($row, $worker, $period);
                if ($item['revision_state'] === 'HISTORICAL') {
                    $history[] = $item;
                    continue;
                }
                $slot = implode('|', [$worker, $item['workplace_ref'], $item['scheduled_local_date']]);
                $content = self::scheduleContent($item);
                $digest = self::fingerprint($content);
                if (!isset($bySlot[$slot])) {
                    $bySlot[$slot] = ['digest' => $digest, 'item' => $item, 'source_refs' => [$item['source_ref']]];
                } elseif ($bySlot[$slot]['digest'] === 'CONFLICT') {
                    continue;
                } elseif ($bySlot[$slot]['digest'] === $digest) {
                    $bySlot[$slot]['source_refs'][] = $item['source_ref'];
                } else {
                    $old = $bySlot[$slot]['item'];
                    $conflicts[] = [
                        'code' => 'EFFECTIVE_SCHEDULE_SLOT_CONFLICT',
                        'worker_ref' => $worker,
                        'workplace_ref' => $item['workplace_ref'],
                        'scheduled_local_date' => $item['scheduled_local_date'],
                        'source_refs' => array_values(array_unique([$old['source_ref'], $item['source_ref']])),
                        'fingerprints' => array_values(array_unique([$bySlot[$slot]['digest'], $digest])),
                    ];
                    unset($bySlot[$slot]);
                    $bySlot[$slot] = ['digest' => 'CONFLICT', 'item' => null, 'source_refs' => []];
                }
            }
            foreach ($bySlot as $slot => $entry) {
                if ($entry['digest'] === 'CONFLICT') continue;
                sort($entry['source_refs'], SORT_STRING);
                $entry['item']['source_refs'] = array_values(array_unique($entry['source_refs']));
                $bySlot[$slot] = $entry;
            }
            ksort($bySlot, SORT_STRING);
            usort($history, static fn(array $a, array $b): int => [$a['scheduled_local_date'], $a['workplace_ref'], $a['revision_ref']] <=> [$b['scheduled_local_date'], $b['workplace_ref'], $b['revision_ref']]);
            $effective = [];
            foreach ($bySlot as $entry) if ($entry['item'] !== null) $effective[] = $entry['item'];
            $workerItem = [
                'worker_ref' => $worker,
                'source_completeness_state' => $completeness,
                'expected_workplace_refs' => $places,
                'schedule_snapshots' => $effective,
                'historical_schedule_snapshots' => $history,
                'coverage_refs' => self::normalizeCoverageRefs($snapshot['coverage_refs'] ?? []),
            ];
            $digest = self::fingerprint($workerItem);
            if (isset($workers[$worker])) {
                if ($workers[$worker]['digest'] !== $digest) {
                    $conflicts[] = ['code' => 'WORKER_SNAPSHOT_CONFLICT', 'worker_ref' => $worker, 'fingerprints' => [$workers[$worker]['digest'], $digest]];
                    unset($workers[$worker]);
                }
            } else {
                $workers[$worker] = ['digest' => $digest, 'item' => $workerItem];
            }
        }
        foreach ($conflicts as $conflict) if (($conflict['code'] ?? '') === 'WORKER_SNAPSHOT_CONFLICT') unset($workers[$conflict['worker_ref']]);
        ksort($workers, SORT_STRING);
        usort($conflicts, static fn(array $a, array $b): int => [$a['worker_ref'], $a['code'], $a['scheduled_local_date'] ?? ''] <=> [$b['worker_ref'], $b['code'], $b['scheduled_local_date'] ?? '']);
        return ['workers' => array_values(array_map(static fn(array $entry): array => $entry['item'], $workers)), 'conflicts' => $conflicts];
    }

    private static function normalizeSchedule(mixed $row, string $worker, array $period): array
    {
        if (!is_array($row)) throw new InvalidArgumentException('INVALID_SCHEDULE_ROW');
        if (($row['worker_ref'] ?? null) !== $worker) throw new InvalidArgumentException('SCHEDULE_WORKER_MISMATCH');
        $source = self::ref($row['source_ref'] ?? null, 'INVALID_SCHEDULE_SOURCE_REFERENCE');
        $kind = self::enum($row['source_kind'] ?? null, ['MATERIALIZED', 'EFFECTIVE_RESOLUTION'], 'INVALID_SCHEDULE_SOURCE_KIND');
        $revisionState = self::enum($row['revision_state'] ?? 'EFFECTIVE', ['EFFECTIVE', 'HISTORICAL'], 'INVALID_SCHEDULE_REVISION_STATE');
        $revision = self::ref($row['revision_ref'] ?? null, 'INVALID_SCHEDULE_REVISION');
        $workplace = self::ref($row['workplace_ref'] ?? null, 'INVALID_WORKPLACE_REFERENCE');
        $date = self::date((string)($row['scheduled_local_date'] ?? ''), 'INVALID_SCHEDULE_DATE');
        if ($date < $period['period_start_local'] || $date >= $period['period_end_local_exclusive']) throw new InvalidArgumentException('SCHEDULE_OUTSIDE_PERIOD');
        $timezone = self::timezone((string)($row['timezone_id'] ?? ''), 'INVALID_SCHEDULE_TIMEZONE');
        $physical = isset($row['physical_station_ref']) ? self::ref($row['physical_station_ref'], 'INVALID_PHYSICAL_STATION_REFERENCE') : null;
        $state = self::enum($row['state'] ?? null, ['SCHEDULED', 'DAY_OFF', 'UNSCHEDULED', 'UNKNOWN'], 'INVALID_SCHEDULE_STATE');
        if (!is_bool($row['segments_complete'] ?? null)) throw new InvalidArgumentException('SEGMENT_COMPLETENESS_REQUIRED');
        $segmentsComplete = $row['segments_complete'];
        $assignment = self::nullableRef($row['assignment_ref'] ?? null, 'INVALID_ASSIGNMENT_REFERENCE');
        $template = self::nullableRef($row['template_ref'] ?? null, 'INVALID_TEMPLATE_REFERENCE');
        $templateVersion = $row['template_version'] ?? null;
        if ($templateVersion !== null && (!is_int($templateVersion) || $templateVersion < 1)) throw new InvalidArgumentException('INVALID_TEMPLATE_VERSION');
        $effectiveFrom = isset($row['effective_from']) ? self::date((string)$row['effective_from'], 'INVALID_SCHEDULE_EFFECTIVE_FROM') : null;
        $effectiveUntil = isset($row['effective_until']) && $row['effective_until'] !== '' ? self::date((string)$row['effective_until'], 'INVALID_SCHEDULE_EFFECTIVE_UNTIL') : null;
        if ($effectiveFrom !== null && $effectiveUntil !== null && $effectiveUntil <= $effectiveFrom) throw new InvalidArgumentException('INVALID_SCHEDULE_EFFECTIVE_RANGE');
        $recordedAt = isset($row['recorded_at_utc']) ? self::utc((string)$row['recorded_at_utc'], 'INVALID_SCHEDULE_RECORDED_AT') : null;
        if ($period['as_known_at_utc'] !== null && $recordedAt !== null && $recordedAt > $period['as_known_at_utc']) $revisionState = 'HISTORICAL';
        if ($state === 'SCHEDULED' && ($assignment === null || $template === null || $templateVersion === null)) throw new InvalidArgumentException('SCHEDULED_SOURCE_REQUIRES_ASSIGNMENT_TEMPLATE');
        if ($state === 'SCHEDULED' && $segmentsComplete && ($row['segments'] ?? []) === []) throw new InvalidArgumentException('COMPLETE_SCHEDULE_REQUIRES_SEGMENTS');
        if ($state !== 'SCHEDULED' && ($row['segments'] ?? []) !== []) throw new InvalidArgumentException('NON_SCHEDULED_ROW_HAS_SEGMENTS');
        $segments = $row['segments'] ?? [];
        if (!is_array($segments) || !array_is_list($segments)) throw new InvalidArgumentException('INVALID_SEGMENTS');
        $normalizedSegments = [];
        $segmentRefs = [];
        foreach ($segments as $segment) {
            if (!is_array($segment)) throw new InvalidArgumentException('INVALID_SEGMENT');
            $segmentRef = self::ref($segment['segment_ref'] ?? null, 'INVALID_SEGMENT_REFERENCE');
            if (isset($segmentRefs[$segmentRef])) throw new InvalidArgumentException('DUPLICATE_SEGMENT_REFERENCE');
            $segmentRefs[$segmentRef] = true;
            $type = self::enum($segment['type'] ?? null, ['WORK', 'BREAK'], 'INVALID_SEGMENT_TYPE');
            $start = self::utc((string)($segment['start_utc'] ?? ''), 'INVALID_SEGMENT_START');
            $end = self::utc((string)($segment['end_utc'] ?? ''), 'INVALID_SEGMENT_END');
            if (strtotime($end) <= strtotime($start)) throw new InvalidArgumentException('INVALID_SEGMENT_INTERVAL');
            $leave = self::enum($segment['may_leave_status'] ?? 'UNKNOWN', ['ALLOWED', 'NOT_ALLOWED', 'UNKNOWN'], 'INVALID_BREAK_LEAVE_STATUS');
            if ($type !== 'BREAK' && $leave !== 'UNKNOWN') throw new InvalidArgumentException('LEAVE_STATUS_ONLY_APPLIES_TO_BREAK');
            $normalizedSegments[] = ['segment_ref' => $segmentRef, 'type' => $type, 'start_utc' => $start, 'end_utc' => $end, 'may_leave_status' => $leave];
        }
        usort($normalizedSegments, static fn(array $a, array $b): int => [$a['start_utc'], $a['end_utc'], $a['segment_ref']] <=> [$b['start_utc'], $b['end_utc'], $b['segment_ref']]);
        return [
            'source_ref' => $source,
            'source_kind' => $kind,
            'revision_state' => $revisionState,
            'revision_ref' => $revision,
            'worker_ref' => $worker,
            'workplace_ref' => $workplace,
            'physical_station_ref' => $physical,
            'scheduled_local_date' => $date,
            'timezone_id' => $timezone,
            'state' => $state,
            'segments_complete' => $segmentsComplete,
            'assignment_ref' => $assignment,
            'template_ref' => $template,
            'template_version' => $templateVersion,
            'effective_from' => $effectiveFrom,
            'effective_until' => $effectiveUntil,
            'recorded_at_utc' => $recordedAt,
            'segments' => $normalizedSegments,
        ];
    }

    private static function scheduleContent(array $item): array
    {
        return [
            'worker_ref' => $item['worker_ref'], 'workplace_ref' => $item['workplace_ref'],
            'physical_station_ref' => $item['physical_station_ref'], 'scheduled_local_date' => $item['scheduled_local_date'],
            'timezone_id' => $item['timezone_id'], 'state' => $item['state'],
            'assignment_ref' => $item['assignment_ref'], 'template_ref' => $item['template_ref'],
            'template_version' => $item['template_version'], 'segments_complete' => $item['segments_complete'], 'segments' => array_map(
                static fn(array $s): array => ['type' => $s['type'], 'start_utc' => $s['start_utc'], 'end_utc' => $s['end_utc'], 'may_leave_status' => $s['may_leave_status']],
                $item['segments']
            ),
        ];
    }

    private static function normalizeCoverageRefs(mixed $refs): array
    {
        if (!is_array($refs) || !array_is_list($refs)) throw new InvalidArgumentException('INVALID_COVERAGE_REFERENCES');
        $normalized = [];
        foreach ($refs as $ref) $normalized[] = self::ref($ref, 'INVALID_COVERAGE_REFERENCE');
        $normalized = array_values(array_unique($normalized));
        sort($normalized, SORT_STRING);
        return $normalized;
    }

    private static function assessWorker(array $worker, array $period, array $contracts, array $policies, array $allConflicts): array
    {
        $schedules = $worker['schedule_snapshots'];
        $slotStates = [];
        $placeRows = [];
        $scheduleConflicts = [];
        $intervals = [];
        foreach ($schedules as $schedule) {
            $slotStates[$schedule['workplace_ref'] . '|' . $schedule['scheduled_local_date']] = $schedule['state'];
            $placeRows[$schedule['workplace_ref']][] = $schedule;
            foreach ($schedule['segments'] as $segment) {
                $intervals[] = [
                    'workplace_ref' => $schedule['workplace_ref'], 'physical_station_ref' => $schedule['physical_station_ref'],
                    'scheduled_local_date' => $schedule['scheduled_local_date'], 'source_ref' => $schedule['source_ref'],
                    'segment_ref' => $segment['segment_ref'], 'timezone_id' => $schedule['timezone_id'],
                    'type' => $segment['type'], 'start_utc' => $segment['start_utc'], 'end_utc' => $segment['end_utc'],
                    'may_leave_status' => $segment['may_leave_status'],
                ];
            }
        }
        usort($intervals, static fn(array $a, array $b): int => [$a['start_utc'], $a['end_utc'], $a['workplace_ref'], $a['source_ref']] <=> [$b['start_utc'], $b['end_utc'], $b['workplace_ref'], $b['source_ref']]);
        for ($i = 0, $n = count($intervals); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if ($intervals[$j]['start_utc'] >= $intervals[$i]['end_utc']) break;
                if ($intervals[$i]['source_ref'] === $intervals[$j]['source_ref'] && $intervals[$i]['segment_ref'] === $intervals[$j]['segment_ref']) continue;
                if (strtotime($intervals[$i]['start_utc']) < strtotime($intervals[$j]['end_utc']) && strtotime($intervals[$j]['start_utc']) < strtotime($intervals[$i]['end_utc'])) {
                    $scheduleConflicts[] = [
                        'code' => 'SCHEDULE_INTERVAL_OVERLAP',
                        'source_refs' => array_values(array_unique([$intervals[$i]['source_ref'], $intervals[$j]['source_ref']])),
                        'workplace_refs' => array_values(array_unique([$intervals[$i]['workplace_ref'], $intervals[$j]['workplace_ref']])),
                        'overlap_start_utc' => max($intervals[$i]['start_utc'], $intervals[$j]['start_utc']),
                        'overlap_end_utc' => min($intervals[$i]['end_utc'], $intervals[$j]['end_utc']),
                    ];
                }
            }
        }
        $sourceComplete = $worker['source_completeness_state'] === 'COMPLETE' && $worker['expected_workplace_refs'] !== [];
        $missingSlots = [];
        $unknownSlots = [];
        $incompleteScheduleRefs = [];
        foreach ($schedules as $schedule) if (!$schedule['segments_complete']) $incompleteScheduleRefs[] = $schedule['source_ref'];
        if ($sourceComplete) {
            for ($date = $period['period_start_local']; $date < $period['period_end_local_exclusive']; $date = self::nextDate($date)) {
                foreach ($worker['expected_workplace_refs'] as $place) {
                    $state = $slotStates[$place . '|' . $date] ?? null;
                    if ($state === null) $missingSlots[] = ['workplace_ref' => $place, 'local_date' => $date];
                    elseif ($state === 'UNKNOWN') $unknownSlots[] = ['workplace_ref' => $place, 'local_date' => $date];
                }
            }
            if ($missingSlots !== []) $sourceComplete = false;
            if ($unknownSlots !== []) $sourceComplete = false;
            if ($incompleteScheduleRefs !== []) $sourceComplete = false;
        }
        $daily = [];
        foreach ($schedules as $schedule) {
            $key = $schedule['scheduled_local_date'];
            $daily[$key] ??= ['local_date' => $key, 'schedule_states' => [], 'scheduled_work_seconds' => 0, 'break_seconds' => 0, 'normative_seconds' => 0, 'break_treatment_unknown' => false, 'overnight' => false, 'places' => [], 'source_refs' => [], 'category' => null];
            $daily[$key]['schedule_states'][] = $schedule['state'];
            $daily[$key]['places'][$schedule['workplace_ref']] = true;
            $daily[$key]['source_refs'][] = $schedule['source_ref'];
            foreach ($schedule['segments'] as $segment) {
                $seconds = self::duration($segment['start_utc'], $segment['end_utc']);
                if ($segment['type'] === 'WORK') {
                    $daily[$key]['scheduled_work_seconds'] += $seconds;
                    $daily[$key]['normative_seconds'] += $seconds;
                } else {
                    $daily[$key]['break_seconds'] += $seconds;
                    if ($segment['may_leave_status'] === 'NOT_ALLOWED') $daily[$key]['normative_seconds'] += $seconds;
                    if ($segment['may_leave_status'] === 'UNKNOWN') $daily[$key]['break_treatment_unknown'] = true;
                }
            }
        }
        ksort($daily, SORT_STRING);
        foreach ($daily as $date => &$entry) {
            $entry['places'] = array_keys($entry['places']); sort($entry['places'], SORT_STRING);
            $entry['source_refs'] = array_values(array_unique($entry['source_refs'])); sort($entry['source_refs'], SORT_STRING);
            $entry['schedule_states'] = array_values(array_unique($entry['schedule_states'])); sort($entry['schedule_states'], SORT_STRING);
            $workIntervals = array_values(array_filter($intervals, static fn(array $x): bool => $x['scheduled_local_date'] === $date && $x['type'] === 'WORK'));
            if (count($workIntervals) === 1 && count($entry['places']) === 1 && $entry['break_seconds'] === 0) {
                $entry['elapsed_span_seconds'] = self::duration($workIntervals[0]['start_utc'], $workIntervals[0]['end_utc']);
                try {
                    $class = LaborWorkingTimePolicyService::classifyElapsedInterval($workIntervals[0]['start_utc'], $workIntervals[0]['end_utc'], $workIntervals[0]['timezone_id']);
                    $entry['category'] = $class['shift_category'];
                    $startLocal = (new DateTimeImmutable($workIntervals[0]['start_utc']))->setTimezone(new DateTimeZone($workIntervals[0]['timezone_id']))->format('Y-m-d');
                    $endLocal = (new DateTimeImmutable($workIntervals[0]['end_utc']))->setTimezone(new DateTimeZone($workIntervals[0]['timezone_id']))->format('Y-m-d');
                    $entry['overnight'] = $startLocal !== $endLocal;
                } catch (\Throwable) {
                    $entry['category'] = null;
                }
            } else {
                $entry['elapsed_span_seconds'] = null;
            }
            $entry['contractual_comparison'] = null;
            $entry['normative_comparison'] = null;
            $entry['shift_category'] = $entry['category'];
            $entry['schedule_state'] = self::combinedScheduleState($entry['schedule_states']);
        }
        unset($entry);

        $overlapPairs = self::uniqueConflicts($scheduleConflicts);
        $workerSourceConflicts = array_values(array_filter($allConflicts, static fn(array $x): bool => ($x['worker_ref'] ?? null) === $worker['worker_ref']));
        $scheduledUniqueSeconds = self::unionWorkSeconds($intervals);
        $scheduledGrossSeconds = 0;
        foreach ($intervals as $interval) if ($interval['type'] === 'WORK') $scheduledGrossSeconds += self::duration($interval['start_utc'], $interval['end_utc']);
        $contractByDate = [];
        foreach ($contracts as $contract) if ($contract['worker_ref'] === $worker['worker_ref']) $contractByDate[$contract['local_date']] = $contract;
        $contractDaily = [];
        foreach ($daily as $date => &$entry) {
            $cr = $contractByDate[$date] ?? ['status' => 'UNKNOWN', 'snapshot' => null];
            $contractDaily[$date] = self::contractDailyLimit($cr, $date);
            $contractDaily[$date]['scheduled_seconds'] = $entry['scheduled_work_seconds'];
            $contractDaily[$date]['excess_seconds'] = $contractDaily[$date]['limit_seconds'] === null ? null : max(0, $entry['scheduled_work_seconds'] - $contractDaily[$date]['limit_seconds']);
            if ($entry['break_seconds'] > 0) {
                $contractDaily[$date] = ['status' => 'NOT_COMPARABLE', 'limit_seconds' => null, 'scheduled_seconds' => $entry['scheduled_work_seconds'], 'excess_seconds' => null, 'reason' => 'CONTRACTUAL_BREAK_TREATMENT_PENDING'];
            }
            if ($entry['overnight']) {
                $contractDaily[$date] = ['status' => 'PENDING_POLICY', 'limit_seconds' => null, 'scheduled_seconds' => $entry['scheduled_work_seconds'], 'excess_seconds' => null, 'reason' => 'OVERNIGHT_DAILY_ATTRIBUTION_PENDING'];
            }
            $entry['contractual_comparison'] = $contractDaily[$date];
            $policy = self::policyForDate($policies, $date);
            $entry['normative_comparison'] = self::dailyNormativeComparison($entry, $policy);
        }
        unset($entry);

        $crossesPeriodBoundary = false;
        foreach ($intervals as $interval) {
            $endDate = (new DateTimeImmutable($interval['end_utc']))->setTimezone(new DateTimeZone($interval['timezone_id']))->format('Y-m-d');
            if ($endDate >= $period['period_end_local_exclusive']) $crossesPeriodBoundary = true;
        }
        $hasScheduleOverlap = $overlapPairs !== [];
        $hasAnyBreak = false;
        foreach ($intervals as $interval) if ($interval['type'] === 'BREAK') $hasAnyBreak = true;
        $reportedSeconds = ($scheduledGrossSeconds === 0 && !$sourceComplete) ? null : $scheduledUniqueSeconds;
        $contractWeekly = self::weeklyContractComparison($worker['worker_ref'], $period, $daily, $contractByDate, $reportedSeconds, $sourceComplete, $crossesPeriodBoundary, $hasScheduleOverlap, $hasAnyBreak);
        $normativeSeconds = self::unionNormativeSeconds($intervals);
        $hasUnknownBreak = false;
        foreach ($intervals as $interval) if ($interval['type'] === 'BREAK' && $interval['may_leave_status'] === 'UNKNOWN') $hasUnknownBreak = true;
        $crossesPeriodBoundary = false;
        if ($reportedSeconds === null) $normativeSeconds = null;
        $normativeWeekly = self::weeklyNormativeComparison($period, $daily, $policies, $normativeSeconds, $sourceComplete, $hasUnknownBreak, $crossesPeriodBoundary, $hasScheduleOverlap);
        $sourceState = $worker['source_completeness_state'];
        if ($unknownSlots !== []) $sourceState = 'UNKNOWN';
        elseif ($sourceState === 'COMPLETE' && !$sourceComplete) $sourceState = 'PARTIAL';
        $status = 'COMPLETE';
        if ($overlapPairs !== [] || $scheduleConflicts !== [] || $workerSourceConflicts !== []) $status = 'REVIEW_REQUIRED';
        elseif ($sourceState === 'UNKNOWN' || $unknownSlots !== []) $status = 'UNKNOWN';
        elseif ($sourceState !== 'COMPLETE') $status = 'PARTIAL';
        elseif ($contractWeekly['status'] !== 'COMPARED' || $normativeWeekly['status'] !== 'COMPARED') $status = 'PARTIAL';
        else {
            foreach ($daily as $day) {
                if ($day['scheduled_work_seconds'] > 0 && ($day['contractual_comparison']['status'] !== 'COMPARED' || !in_array($day['normative_comparison']['status'], ['COMPARED', 'NOT_COMPARABLE'], true))) {
                    $status = 'PARTIAL'; break;
                }
            }
        }
        $placeResults = [];
        foreach ($placeRows as $place => $rows) {
            $work = 0; $break = 0; $states = [];
            foreach ($rows as $schedule) {
                $states[] = $schedule['state'];
                foreach ($schedule['segments'] as $segment) {
                    $duration = self::duration($segment['start_utc'], $segment['end_utc']);
                    if ($segment['type'] === 'WORK') $work += $duration; else $break += $duration;
                }
            }
            sort($states, SORT_STRING);
            $placeResults[] = ['workplace_ref' => $place, 'physical_station_refs' => self::uniqueSorted(array_column($rows, 'physical_station_ref')), 'scheduled_work_seconds_gross' => $work, 'break_seconds' => $break, 'schedule_states' => array_values(array_unique($states))];
        }
        usort($placeResults, static fn(array $a, array $b): int => strcmp($a['workplace_ref'], $b['workplace_ref']));
        $result = [
            'worker_ref' => $worker['worker_ref'],
            'status' => $status,
            'source_completeness_state' => $sourceState,
            'missing_source_slots' => $missingSlots,
            'unknown_source_slots' => $unknownSlots,
            'incomplete_schedule_refs' => self::uniqueSorted($incompleteScheduleRefs),
            'scheduled_work_seconds' => $reportedSeconds,
            'scheduled_work_seconds_gross_by_source' => $reportedSeconds === null ? null : $scheduledGrossSeconds,
            'break_seconds' => array_sum(array_column(array_values($daily), 'break_seconds')),
            'daily' => array_values($daily),
            'by_workplace' => $placeResults,
            'contractual_weekly_comparison' => $contractWeekly,
            'normative_weekly_comparison' => $normativeWeekly,
            'overlap_conflicts' => $overlapPairs,
            'source_conflicts' => $workerSourceConflicts,
            'coverage_refs' => $worker['coverage_refs'],
            'historical_schedule_snapshots' => $worker['historical_schedule_snapshots'],
            'trace' => [
                'schedule_source_refs' => self::uniqueSorted(array_merge(...array_map(static fn(array $s): array => $s['source_refs'] ?? [$s['source_ref']], $schedules))),
                'assignment_refs' => self::uniqueSorted(array_column($schedules, 'assignment_ref')),
                'template_refs' => self::uniqueSorted(array_column($schedules, 'template_ref')),
                'contract_result_refs' => self::contractRefs($contractByDate),
                'contract_history' => array_values(array_map(static fn(array $row): array => ['local_date' => $row['local_date'], 'status' => $row['status'], 'reason' => $row['reason'], 'history_refs' => $row['history_refs'], 'result_fingerprint_sha256' => $row['result_fingerprint_sha256']], $contractByDate)),
                'policy_fingerprints' => self::uniqueSorted(array_column($policies, 'rule_fingerprint_sha256')),
            ],
        ];
        $result['input_fingerprint_sha256'] = self::fingerprint($result);
        return $result;
    }

    private static function contractDailyLimit(array $result, string $date): array
    {
        $status = $result['status'] ?? 'UNKNOWN';
        $snapshot = $result['snapshot'] ?? null;
        $limit = null; $reason = null;
        if ($status !== 'VERIFIED' || !is_array($snapshot)) $reason = 'CONTRACT_' . $status;
        else {
            $working = $snapshot['working_time'] ?? [];
            $weekday = (int)(new DateTimeImmutable($date, new DateTimeZone('UTC')))->format('N');
            $distributionDayFound = false;
            foreach (($working['weekly_distribution'] ?? []) as $day) {
                if (($day['iso_weekday'] ?? null) !== $weekday) continue;
                $distributionDayFound = true;
                if (in_array(($day['status'] ?? ''), ['WORK', 'REST'], true) && is_int($day['ordinary_seconds'] ?? null)) $limit = $day['ordinary_seconds'];
                break;
            }
            if (!$distributionDayFound && isset($working['daily_contracted_seconds']) && is_int($working['daily_contracted_seconds'])) $limit = $working['daily_contracted_seconds'];
            if ($limit === null) $reason = 'CONTRACT_DAILY_LIMIT_UNAVAILABLE';
        }
        return ['status' => $limit === null ? ($status === 'VERIFIED' ? 'NOT_COMPARABLE' : $status) : 'COMPARED', 'limit_seconds' => $limit, 'reason' => $reason, 'comparison_basis' => 'WORK_SEGMENTS_ONLY'];
    }

    private static function dailyNormativeComparison(array $day, ?array $policy): array
    {
        if ($policy === null) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'excess_seconds' => null, 'policy_fingerprint' => null];
        if ($day['break_treatment_unknown']) return ['status' => 'NOT_COMPARABLE', 'limit_seconds' => null, 'excess_seconds' => null, 'policy_fingerprint' => $policy['rule_fingerprint_sha256'], 'reason' => 'BREAK_TREATMENT_UNKNOWN'];
        if ($day['overnight']) return ['status' => 'PENDING_POLICY', 'limit_seconds' => null, 'excess_seconds' => null, 'policy_fingerprint' => $policy['rule_fingerprint_sha256'], 'reason' => 'OVERNIGHT_DAILY_ATTRIBUTION_PENDING'];
        $workIntervalsCount = $day['scheduled_work_seconds'] > 0 ? 1 : 0;
        if ($workIntervalsCount === 0) return ['status' => 'NOT_COMPARABLE', 'limit_seconds' => null, 'excess_seconds' => null, 'policy_fingerprint' => $policy['rule_fingerprint_sha256']];
        $dailyLimit = null;
        if (($day['category'] ?? null) !== null) $dailyLimit = $policy['daily_max_seconds'][$day['category']] ?? null;
        if ($dailyLimit === null) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'excess_seconds' => null, 'policy_fingerprint' => $policy['rule_fingerprint_sha256'], 'reason' => 'JL01_MULTISPAN_CLASSIFICATION_NOT_AVAILABLE'];
        return ['status' => 'COMPARED', 'limit_seconds' => $dailyLimit, 'excess_seconds' => max(0, $day['normative_seconds'] - $dailyLimit), 'policy_fingerprint' => $policy['rule_fingerprint_sha256']];
    }

    private static function weeklyContractComparison(string $worker, array $period, array $daily, array $contracts, ?int $seconds, bool $complete, bool $crossesPeriodBoundary, bool $hasOverlap, bool $hasBreak): array
    {
        if (!$complete) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'SOURCE_WEEK_INCOMPLETE'];
        if ($hasOverlap) return ['status' => 'REVIEW_REQUIRED', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'SCHEDULE_OVERLAP_REQUIRES_REVIEW'];
        if ($hasBreak) return ['status' => 'NOT_COMPARABLE', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'CONTRACTUAL_BREAK_TREATMENT_PENDING'];
        if ($crossesPeriodBoundary) return ['status' => 'PENDING_POLICY', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'SCHEDULE_CROSSES_WEEK_BOUNDARY'];
        for ($date = $period['period_start_local']; $date < $period['period_end_local_exclusive']; $date = self::nextDate($date)) {
            if (!isset($contracts[$date])) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'CONTRACT_RESULT_MISSING_FOR_PERIOD_DATE'];
        }
        $selected = [];
        foreach ($contracts as $row) $selected[] = $row;
        if ($selected === []) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'CONTRACT_UNKNOWN'];
        foreach ($selected as $row) if (($row['status'] ?? 'UNKNOWN') !== 'VERIFIED' || !is_array($row['snapshot'] ?? null)) return ['status' => $row['status'] ?? 'UNKNOWN', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'CONTRACT_NOT_VERIFIED'];
        $refs = []; $limits = [];
        foreach ($selected as $row) {
            $snapshot = $row['snapshot'];
            $ref = $snapshot['snapshot_ref'] ?? null;
            $limit = $snapshot['working_time']['weekly_contracted_seconds'] ?? null;
            if (!is_string($ref) || !is_int($limit) || $limit < 0) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'CONTRACT_WEEKLY_LIMIT_UNAVAILABLE'];
            $refs[$ref] = true; $limits[$limit] = true;
        }
        if (count($refs) !== 1 || count($limits) !== 1) return ['status' => 'PENDING_POLICY', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'CONTRACT_VERSION_CHANGES_DURING_PERIOD'];
        $limit = (int)array_key_first($limits);
        return ['status' => 'COMPARED', 'limit_seconds' => $limit, 'scheduled_seconds' => $seconds, 'excess_seconds' => max(0, $seconds - $limit), 'snapshot_refs' => array_keys($refs)];
    }

    private static function weeklyNormativeComparison(array $period, array $daily, array $policies, ?int $seconds, bool $complete, bool $hasUnknownBreak, bool $crossesPeriodBoundary, bool $hasOverlap): array
    {
        if (!$complete) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'SOURCE_WEEK_INCOMPLETE'];
        if ($hasOverlap) return ['status' => 'REVIEW_REQUIRED', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'SCHEDULE_OVERLAP_REQUIRES_REVIEW'];
        if ($hasUnknownBreak) return ['status' => 'NOT_COMPARABLE', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'BREAK_TREATMENT_UNKNOWN'];
        if ($crossesPeriodBoundary) return ['status' => 'PENDING_POLICY', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'SCHEDULE_CROSSES_WEEK_BOUNDARY'];
        $startYear = (int)substr($period['period_start_local'], 0, 4);
        $endYear = (int)substr(self::previousDate($period['period_end_local_exclusive']), 0, 4);
        if ($startYear !== $endYear) return ['status' => 'PENDING_POLICY', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'WEEK_CROSSES_POLICY_VIGENCY'];
        $policy = self::policyForDate($policies, $period['period_start_local']);
        if ($policy === null || $policy['ordinary_weekly_max_seconds'] === null) return ['status' => 'UNKNOWN', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'JL01_POLICY_UNAVAILABLE'];
        $forYear = array_values(array_filter($policies, static fn(array $p): bool => substr($p['effective_date'], 0, 4) === (string)$startYear));
        foreach ($forYear as $candidate) if ($candidate['rule_fingerprint_sha256'] !== $policy['rule_fingerprint_sha256']) return ['status' => 'PENDING_POLICY', 'limit_seconds' => null, 'scheduled_seconds' => $seconds, 'excess_seconds' => null, 'reason' => 'POLICY_CHANGES_DURING_PERIOD'];
        return ['status' => 'COMPARED', 'limit_seconds' => $policy['ordinary_weekly_max_seconds'], 'scheduled_seconds' => $seconds, 'excess_seconds' => max(0, $seconds - $policy['ordinary_weekly_max_seconds']), 'policy_fingerprint' => $policy['rule_fingerprint_sha256'], 'break_treatment' => 'JL01_EXPLICIT_BREAK_RULE'];
    }

    private static function policyForDate(array $policies, string $date): ?array
    {
        foreach ($policies as $policy) if ($policy['effective_from_local_date'] <= $date && $date <= $policy['effective_through_local_date']) return $policy;
        return null;
    }

    private static function combinedScheduleState(array $states): string
    {
        if (in_array('UNKNOWN', $states, true)) return 'UNKNOWN';
        if (in_array('SCHEDULED', $states, true)) return 'SCHEDULED';
        if (in_array('DAY_OFF', $states, true)) return 'DAY_OFF';
        return 'UNSCHEDULED';
    }

    private static function unionWorkSeconds(array $intervals): int
    {
        $work = array_values(array_filter($intervals, static fn(array $i): bool => $i['type'] === 'WORK'));
        usort($work, static fn(array $a, array $b): int => [$a['start_utc'], $a['end_utc']] <=> [$b['start_utc'], $b['end_utc']]);
        $total = 0; $start = null; $end = null;
        foreach ($work as $item) {
            if ($start === null) { $start = $item['start_utc']; $end = $item['end_utc']; continue; }
            if (strtotime($item['start_utc']) <= strtotime($end)) {
                if (strtotime($item['end_utc']) > strtotime($end)) $end = $item['end_utc'];
                continue;
            }
            $total += self::duration($start, $end); $start = $item['start_utc']; $end = $item['end_utc'];
        }
        if ($start !== null) $total += self::duration($start, $end);
        return $total;
    }

    private static function unionNormativeSeconds(array $intervals): int
    {
        $counted = array_values(array_filter($intervals, static fn(array $i): bool => $i['type'] === 'WORK' || ($i['type'] === 'BREAK' && $i['may_leave_status'] === 'NOT_ALLOWED')));
        usort($counted, static fn(array $a, array $b): int => [$a['start_utc'], $a['end_utc']] <=> [$b['start_utc'], $b['end_utc']]);
        $total = 0; $start = null; $end = null;
        foreach ($counted as $item) {
            if ($start === null) { $start = $item['start_utc']; $end = $item['end_utc']; continue; }
            if (strtotime($item['start_utc']) <= strtotime($end)) {
                if (strtotime($item['end_utc']) > strtotime($end)) $end = $item['end_utc'];
                continue;
            }
            $total += self::duration($start, $end); $start = $item['start_utc']; $end = $item['end_utc'];
        }
        if ($start !== null) $total += self::duration($start, $end);
        return $total;
    }

    private static function uniqueConflicts(array $conflicts): array
    {
        $unique = [];
        foreach ($conflicts as $conflict) {
            sort($conflict['source_refs'], SORT_STRING); sort($conflict['workplace_refs'], SORT_STRING);
            $unique[self::fingerprint($conflict)] = $conflict;
        }
        ksort($unique, SORT_STRING);
        return array_values($unique);
    }

    private static function aggregateStatus(array $results): string
    {
        if ($results === []) return 'UNKNOWN';
        foreach ($results as $result) if ($result['status'] === 'REVIEW_REQUIRED') return 'REVIEW_REQUIRED';
        foreach ($results as $result) if ($result['status'] === 'UNKNOWN') return 'UNKNOWN';
        foreach ($results as $result) if ($result['status'] !== 'COMPLETE') return 'PARTIAL';
        return 'COMPLETE';
    }

    private static function contractRefs(array $contracts): array
    {
        $refs = [];
        foreach ($contracts as $row) if (is_array($row['snapshot'] ?? null) && is_string($row['snapshot']['snapshot_ref'] ?? null)) $refs[] = $row['snapshot']['snapshot_ref'];
        return self::uniqueSorted($refs);
    }

    private static function uniqueSorted(array $values): array
    {
        $values = array_values(array_unique(array_filter($values, static fn($v): bool => is_string($v) && $v !== '')));
        sort($values, SORT_STRING);
        return $values;
    }

    private static function nextDate(string $date): string { return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'); }
    private static function previousDate(string $date): string { return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d'); }
    private static function duration(string $start, string $end): int { return strtotime($end) - strtotime($start); }

    private static function date(string $value, string $error): string
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) throw new InvalidArgumentException($error);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function utc(string $value, string $error): string
    {
        try { $date = new DateTimeImmutable($value); } catch (\Throwable) { throw new InvalidArgumentException($error); }
        if (!str_ends_with($value, 'Z') && !str_contains($value, '+')) throw new InvalidArgumentException($error);
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function timezone(string $value, string $error): string
    {
        try { return (new DateTimeZone($value))->getName(); } catch (\Throwable) { throw new InvalidArgumentException($error); }
    }

    private static function ref(mixed $value, string $error): string
    {
        if (!is_string($value) || trim($value) === '') throw new InvalidArgumentException($error);
        return trim($value);
    }

    private static function nullableRef(mixed $value, string $error): ?string
    {
        return $value === null ? null : self::ref($value, $error);
    }

    private static function enum(mixed $value, array $allowed, string $error): string
    {
        if (!is_string($value)) throw new InvalidArgumentException($error);
        $value = strtoupper(trim($value));
        if (!in_array($value, $allowed, true)) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function nullableSeconds(mixed $value, string $error): ?int
    {
        if ($value === null) return null;
        if (!is_int($value) || $value < 0) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function fingerprint(array $value): string
    {
        try { return hash('sha256', json_encode(self::canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)); }
        catch (JsonException $e) { throw new InvalidArgumentException('FINGERPRINT_FAILED', 0, $e); }
    }

    private static function canonicalize(array $value): array
    {
        foreach ($value as &$item) if (is_array($item)) $item = self::canonicalize($item);
        unset($item);
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        return $value;
    }
}

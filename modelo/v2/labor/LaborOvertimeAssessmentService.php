<?php

declare(strict_types=1);

namespace modelo\v2\labor;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/**
 * Pure assessment of explicit persisted time snapshots.
 * It does not recalculate journeys, determine legal overtime, or calculate pay.
 */
final class LaborOvertimeAssessmentService
{
    public const SERVICE_VERSION = 'jl05-overtime-assessment-v1.0';
    public const STATUS_COMPLETE = 'COMPLETE';
    public const STATUS_PROVISIONAL = 'PROVISIONAL';
    public const STATUS_UNKNOWN = 'UNKNOWN';
    public const STATUS_REVIEW_REQUIRED = 'REVIEW_REQUIRED';

    /**
     * Contract: period is a JL04-style explicit technical window; each worker
     * has worker_id, journeys, optional source_completeness_state,
     * individual_contract_snapshot and administrative_decision_snapshot.
     * Policy snapshots are immutable JL01 policyForDate() outputs.
     *
     * @param array<string,mixed> $periodSnapshot
     * @param list<array<string,mixed>> $workerSnapshots
     * @param list<array<string,mixed>> $policySnapshots
     * @return array<string,mixed>
     */
    public static function assess(array $periodSnapshot, array $workerSnapshots, array $policySnapshots): array
    {
        $period = self::normalizePeriod($periodSnapshot);
        $policies = self::normalizePolicies($policySnapshots);
        $normalizedWorkers = self::normalizeWorkers($workerSnapshots, $period);

        $results = [];
        foreach ($normalizedWorkers['workers'] as $worker) {
            $results[] = self::assessWorker($worker, $period, $policies);
        }
        usort($results, static fn(array $a, array $b): int => $a['worker_id'] <=> $b['worker_id']);

        $status = $normalizedWorkers['conflicts'] !== [] ? self::STATUS_REVIEW_REQUIRED : self::statusFor($results);
        $fingerprintInput = [
            'service_version' => self::SERVICE_VERSION,
            'period' => $period,
            'policy_snapshots' => $policies,
            'workers' => $normalizedWorkers['canonical_workers'],
            'source_conflicts' => $normalizedWorkers['conflicts'],
        ];

        return [
            'service_version' => self::SERVICE_VERSION,
            'period' => $period,
            'status' => $status,
            'workers' => $results,
            'source_conflicts' => $normalizedWorkers['conflicts'],
            'legal_classification' => 'PENDING_COUNSEL',
            'legal_compliance' => null,
            'input_fingerprint_sha256' => self::fingerprint($fingerprintInput),
        ];
    }

    /** @return array<string,mixed> */
    private static function normalizePeriod(array $period): array
    {
        $start = self::date((string)($period['period_start_local'] ?? ''), 'INVALID_PERIOD_START');
        $end = self::date((string)($period['period_end_local_exclusive'] ?? ''), 'INVALID_PERIOD_END');
        if ($end <= $start) throw new InvalidArgumentException('INVALID_PERIOD_RANGE');
        $tzId = trim((string)($period['timezone_id'] ?? ''));
        try { $timezone = new DateTimeZone($tzId); } catch (\Throwable) { throw new InvalidArgumentException('INVALID_PERIOD_TIMEZONE'); }
        return [
            'period_start_local' => $start,
            'period_end_local_exclusive' => $end,
            'timezone_id' => $timezone->getName(),
            'period_basis' => (string)($period['period_basis'] ?? 'TECHNICAL_REPORTING_WINDOW'),
            'weekly_comparison_window' => ($period['weekly_comparison_window'] ?? false) === true,
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function normalizePolicies(array $snapshots): array
    {
        $byDate = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_POLICY_SNAPSHOT');
            $effectiveDate = self::date((string)($snapshot['effective_date'] ?? ''), 'INVALID_POLICY_EFFECTIVE_DATE');
            $version = trim((string)($snapshot['policy_version'] ?? ''));
            $fingerprint = (string)($snapshot['rule_fingerprint_sha256'] ?? '');
            if ($version === '' || !preg_match('/\A[a-f0-9]{64}\z/', $fingerprint)) {
                throw new InvalidArgumentException('INVALID_POLICY_SNAPSHOT');
            }
            $daily = $snapshot['daily_max_seconds'] ?? null;
            if (!is_array($daily)) throw new InvalidArgumentException('INVALID_POLICY_DAILY_LIMITS');
            $normalized = [
                'effective_date' => $effectiveDate,
                'effective_from_local_date' => self::date((string)($snapshot['effective_from_local_date'] ?? $effectiveDate), 'INVALID_POLICY_EFFECTIVE_FROM'),
                'effective_through_local_date' => self::date((string)($snapshot['effective_through_local_date'] ?? $effectiveDate), 'INVALID_POLICY_EFFECTIVE_THROUGH'),
                'policy_version' => $version,
                'rule_fingerprint_sha256' => $fingerprint,
                'ordinary_weekly_max_seconds' => self::nullableSeconds($snapshot['ordinary_weekly_max_seconds'] ?? null, 'INVALID_POLICY_WEEKLY_LIMIT'),
                'article66_extraordinary_weekly_max_seconds' => self::nullableSeconds($snapshot['article66_extraordinary_weekly_max_seconds'] ?? null, 'INVALID_POLICY_EXTRA_LIMIT'),
                'article66_max_extraordinary_daily_seconds' => self::nullableSeconds($snapshot['article66_max_extraordinary_daily_seconds'] ?? null, 'INVALID_POLICY_DAILY_EXTRA_LIMIT'),
                'article68_additional_extraordinary_weekly_max_seconds' => self::nullableSeconds($snapshot['article68_additional_extraordinary_weekly_max_seconds'] ?? null, 'INVALID_POLICY_ARTICLE68_LIMIT'),
                'ordinary_plus_extraordinary_daily_max_seconds' => self::nullableSeconds($snapshot['ordinary_plus_extraordinary_daily_max_seconds'] ?? null, 'INVALID_POLICY_DAILY_COMBINED_LIMIT'),
                'daily_max_seconds' => [],
            ];
            if ($normalized['effective_through_local_date'] < $normalized['effective_from_local_date']) throw new InvalidArgumentException('INVALID_POLICY_EFFECTIVE_RANGE');
            foreach (['DAY', 'NIGHT', 'MIXED'] as $category) {
                $normalized['daily_max_seconds'][$category] = self::nullableSeconds($daily[$category] ?? null, 'INVALID_POLICY_DAILY_LIMIT');
            }
            $normalized['effective_rule_fingerprint'] = self::fingerprint([
                'policy_version' => $normalized['policy_version'],
                'ordinary_weekly_max_seconds' => $normalized['ordinary_weekly_max_seconds'],
                'article66_extraordinary_weekly_max_seconds' => $normalized['article66_extraordinary_weekly_max_seconds'],
                'article66_max_extraordinary_daily_seconds' => $normalized['article66_max_extraordinary_daily_seconds'],
                'article68_additional_extraordinary_weekly_max_seconds' => $normalized['article68_additional_extraordinary_weekly_max_seconds'],
                'ordinary_plus_extraordinary_daily_max_seconds' => $normalized['ordinary_plus_extraordinary_daily_max_seconds'],
                'daily_max_seconds' => $normalized['daily_max_seconds'],
            ]);
            if (isset($byDate[$effectiveDate]) && $byDate[$effectiveDate] !== $normalized) {
                throw new InvalidArgumentException('CONFLICTING_POLICY_SNAPSHOT');
            }
            $byDate[$effectiveDate] = $normalized;
        }
        ksort($byDate, SORT_STRING);
        return array_values($byDate);
    }

    /** @return array{workers:list<array<string,mixed>>,canonical_workers:list<array<string,mixed>>,conflicts:list<array<string,mixed>>} */
    private static function normalizeWorkers(array $snapshots, array $period): array
    {
        $byWorker = [];
        $conflicts = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_WORKER_SNAPSHOT');
            $workerId = self::positiveInt($snapshot['worker_id'] ?? null, 'INVALID_WORKER_ID');
            $completeness = strtoupper((string)($snapshot['source_completeness_state'] ?? 'UNKNOWN'));
            if (!in_array($completeness, ['COMPLETE', 'INCOMPLETE', 'UNKNOWN'], true)) throw new InvalidArgumentException('INVALID_SOURCE_COMPLETENESS');
            $journeys = $snapshot['journeys'] ?? [];
            if (!is_array($journeys)) throw new InvalidArgumentException('INVALID_JOURNEY_SNAPSHOTS');
            $byShift = [];
            $shiftConflicts = [];
            foreach ($journeys as $journey) {
                if (!is_array($journey)) throw new InvalidArgumentException('INVALID_JOURNEY_SNAPSHOT');
                $shiftId = self::positiveInt($journey['scheduled_shift_id'] ?? null, 'INVALID_SCHEDULED_SHIFT_ID');
                if (isset($journey['worker_id']) && self::positiveInt($journey['worker_id'], 'INVALID_WORKER_ID') !== $workerId) {
                    throw new InvalidArgumentException('WORKER_SNAPSHOT_ID_MISMATCH');
                }
                $date = self::date((string)($journey['work_date_local'] ?? ''), 'INVALID_WORK_DATE');
                if ($date < $period['period_start_local'] || $date >= $period['period_end_local_exclusive']) throw new InvalidArgumentException('SOURCE_OUTSIDE_PERIOD');
                $journey['worker_id'] = $workerId;
                $journey['scheduled_shift_id'] = $shiftId;
                $journey['work_date_local'] = $date;
                $journey = self::normalizeJourney($journey);
                $digest = self::fingerprint($journey);
                $sourceRef = [
                    'fingerprint_sha256' => $digest,
                    'j1_effective_revision' => $journey['j1_effective_revision'],
                    'j2_effective_revision' => $journey['j2_effective_revision'],
                    'source_trace' => $journey['source_trace'],
                    'work_segments' => $journey['work_segments'],
                ];
                if (isset($shiftConflicts[$shiftId])) {
                    $known = array_column($shiftConflicts[$shiftId]['conflicting_sources'], 'fingerprint_sha256');
                    if (!in_array($digest, $known, true)) {
                        $shiftConflicts[$shiftId]['conflicting_sources'][] = $sourceRef;
                        $shiftConflicts[$shiftId]['fingerprints'][] = $digest;
                    }
                } elseif (!isset($byShift[$shiftId])) {
                    $byShift[$shiftId] = ['digest' => $digest, 'journey' => $journey];
                } elseif ($byShift[$shiftId]['digest'] !== $digest) {
                    $shiftConflicts[$shiftId] = [
                        'code' => 'SOURCE_ID_CONFLICT',
                        'scheduled_shift_id' => $shiftId,
                        'fingerprints' => array_values(array_unique([$byShift[$shiftId]['digest'], $digest])),
                        'conflicting_sources' => [
                            [
                                'fingerprint_sha256' => $byShift[$shiftId]['digest'],
                                'j1_effective_revision' => $byShift[$shiftId]['journey']['j1_effective_revision'],
                                'j2_effective_revision' => $byShift[$shiftId]['journey']['j2_effective_revision'],
                                'source_trace' => $byShift[$shiftId]['journey']['source_trace'],
                                'work_segments' => $byShift[$shiftId]['journey']['work_segments'],
                            ],
                            $sourceRef,
                        ],
                    ];
                }
            }
            foreach ($shiftConflicts as $shiftId => $_) unset($byShift[$shiftId]);
            ksort($byShift, SORT_NUMERIC);
            ksort($shiftConflicts, SORT_NUMERIC);
            $normalized = [
                'worker_id' => $workerId,
                'source_completeness_state' => $completeness,
                'jl04_snapshot' => self::normalizeJl04Snapshot($snapshot['jl04_snapshot'] ?? null),
                'individual_contract_snapshot' => self::normalizeContract($snapshot['individual_contract_snapshot'] ?? null),
                'administrative_decision_snapshot' => self::normalizeAdministrativeDecision($snapshot['administrative_decision_snapshot'] ?? null),
                'journeys' => array_values(array_map(static fn(array $entry): array => $entry['journey'], $byShift)),
                'source_conflicts' => array_values($shiftConflicts),
            ];
            if (!isset($byWorker[$workerId])) {
                $byWorker[$workerId] = $normalized;
            } elseif (self::fingerprint($byWorker[$workerId]) !== self::fingerprint($normalized)) {
                $conflicts[] = [
                    'code' => 'WORKER_SNAPSHOT_CONFLICT',
                    'worker_id' => $workerId,
                    'fingerprints' => array_values(array_unique([self::fingerprint($byWorker[$workerId]), self::fingerprint($normalized)])),
                ];
                unset($byWorker[$workerId]);
            }
            foreach ($shiftConflicts as $conflict) $conflicts[] = ['worker_id' => $workerId] + $conflict;
        }
        foreach ($conflicts as $conflict) if (($conflict['code'] ?? '') === 'WORKER_SNAPSHOT_CONFLICT') unset($byWorker[$conflict['worker_id']]);
        ksort($byWorker, SORT_NUMERIC);
        usort($conflicts, static fn(array $a, array $b): int => [$a['worker_id'], $a['code'], $a['scheduled_shift_id'] ?? 0] <=> [$b['worker_id'], $b['code'], $b['scheduled_shift_id'] ?? 0]);
        return [
            'workers' => array_values($byWorker),
            'canonical_workers' => array_values($byWorker),
            'conflicts' => $conflicts,
        ];
    }

    /** @return array<string,mixed> */
    private static function normalizeJourney(array $journey): array
    {
        $state = strtoupper((string)($journey['evidence_state'] ?? 'UNKNOWN'));
        if (!in_array($state, ['COMPLETE', 'PROVISIONAL', 'UNKNOWN', 'REVIEW_REQUIRED'], true)) throw new InvalidArgumentException('INVALID_EVIDENCE_STATE');
        $j1 = self::normalizeEffectiveRevision($journey['j1_revisions'] ?? [], 'J1');
        $j2 = self::normalizeEffectiveRevision($journey['j2_revisions'] ?? [], 'J2');
        if ($state === 'COMPLETE') {
            if ($j1 === null || $j2 === null || $j1['effective_revision_id'] === null || $j2['effective_revision_id'] === null) {
                throw new InvalidArgumentException('COMPLETE_EVIDENCE_REQUIRES_EFFECTIVE_J1_J2');
            }
            if ($j1['status'] !== 'EXACT_PAIR' || ($j1['level2_status'] ?? null) !== 'VERIFIED' || $j2['status'] !== 'CALCULATED') {
                throw new InvalidArgumentException('COMPLETE_EVIDENCE_STATUS_MISMATCH');
            }
            if ($j2['j1_revision_id'] === null || $j1['effective_revision_id'] !== $j2['j1_revision_id']) {
                throw new InvalidArgumentException('J2_J1_REVISION_MISMATCH');
            }
        }
        if ($j1 !== null && $j2 !== null && $j1['effective_revision_id'] !== null
            && $j2['j1_revision_id'] !== null && $j1['effective_revision_id'] !== $j2['j1_revision_id']) {
            throw new InvalidArgumentException('J2_J1_REVISION_MISMATCH');
        }
        $workedFromJ2 = $j2['worked_seconds'] ?? null;
        $worked = self::nullableSeconds($workedFromJ2, 'INVALID_WORKED_SECONDS');
        if (array_key_exists('worked_seconds', $journey)
            && $journey['worked_seconds'] !== $worked
        ) throw new InvalidArgumentException('J2_WORKED_SECONDS_SOURCE_MISMATCH');
        $scheduled = self::nullableSeconds($journey['scheduled_seconds'] ?? null, 'INVALID_SCHEDULED_SECONDS');
        if ($state === 'UNKNOWN' && $worked !== null) throw new InvalidArgumentException('UNKNOWN_WORKED_SECONDS_MUST_BE_NULL');
        if ($state === 'COMPLETE' && $worked === null) throw new InvalidArgumentException('COMPLETE_WORKED_SECONDS_REQUIRED');
        $outside = self::nullableSeconds($j2['outside_schedule_candidate_seconds'] ?? null, 'INVALID_OUTSIDE_SCHEDULE_CANDIDATE_SECONDS');
        $overtime = self::nullableSeconds($j2['overtime_candidate_seconds'] ?? null, 'INVALID_OVERTIME_CANDIDATE_SECONDS');
        foreach (['outside_schedule_candidate_seconds' => $outside, 'overtime_candidate_seconds' => $overtime] as $field => $sourceValue) {
            if (array_key_exists($field, $journey) && $journey[$field] !== $sourceValue) throw new InvalidArgumentException('J2_CANDIDATE_SOURCE_MISMATCH');
        }
        $category = isset($journey['shift_category']) ? strtoupper((string)$journey['shift_category']) : null;
        if ($category !== null && !in_array($category, ['DAY', 'NIGHT', 'MIXED'], true)) throw new InvalidArgumentException('INVALID_SHIFT_CATEGORY');
        $segments = $journey['work_segments'] ?? [];
        if (!is_array($segments)) throw new InvalidArgumentException('INVALID_WORK_SEGMENTS');
        $normalizedSegments = [];
        foreach ($segments as $segment) {
            if (!is_array($segment)) throw new InvalidArgumentException('INVALID_WORK_SEGMENT');
            $eventIds = $segment['source_event_ids'] ?? [];
            if (!is_array($eventIds)) throw new InvalidArgumentException('INVALID_SOURCE_EVENT_IDS');
            $eventIds = array_values(array_map('strval', $eventIds));
            sort($eventIds, SORT_STRING);
            $start = isset($segment['start_utc']) ? self::utc((string)$segment['start_utc'], 'INVALID_WORKED_INTERVAL') : null;
            $end = isset($segment['end_utc']) ? self::utc((string)$segment['end_utc'], 'INVALID_WORKED_INTERVAL') : null;
            if (($start === null) !== ($end === null) || ($start !== null && $end <= $start)) throw new InvalidArgumentException('INVALID_WORKED_INTERVAL');
            $normalizedSegments[] = [
                'segment_id' => self::positiveInt($segment['segment_id'] ?? null, 'INVALID_SEGMENT_ID'),
                'start_utc' => $start,
                'end_utc' => $end,
                'worked_seconds' => self::nullableSeconds($segment['worked_seconds'] ?? null, 'INVALID_SEGMENT_WORKED_SECONDS'),
                'status' => strtoupper((string)($segment['status'] ?? 'UNKNOWN')),
                'source_event_ids' => $eventIds,
            ];
        }
        usort($normalizedSegments, static fn(array $a, array $b): int => $a['segment_id'] <=> $b['segment_id']);
        return [
            'worker_id' => (int)$journey['worker_id'],
            'scheduled_shift_id' => (int)$journey['scheduled_shift_id'],
            'work_date_local' => $journey['work_date_local'],
            'workplace_id' => isset($journey['workplace_id']) ? self::positiveInt($journey['workplace_id'], 'INVALID_WORKPLACE_ID') : null,
            'physical_station_id' => isset($journey['physical_station_id']) ? self::positiveInt($journey['physical_station_id'], 'INVALID_PHYSICAL_STATION_ID') : null,
            'scheduled_seconds' => $scheduled,
            'worked_seconds' => $worked,
            'evidence_state' => $state,
            'j1_effective_revision' => $j1,
            'j2_effective_revision' => $j2,
            'outside_schedule_candidate_seconds' => $outside,
            'overtime_candidate_seconds' => $overtime,
            'shift_category' => $category,
            'rest_day' => ($journey['rest_day'] ?? false) === true,
            'statutory_holiday' => ($journey['statutory_holiday'] ?? false) === true,
            'administrative_references' => self::canonicalize(is_array($journey['administrative_references'] ?? []) ? ($journey['administrative_references'] ?? []) : []),
            'work_segments' => $normalizedSegments,
            'source_trace' => self::canonicalize(is_array($journey['source_trace'] ?? []) ? ($journey['source_trace'] ?? []) : []),
        ];
    }

    /** @return array<string,mixed>|null */
    private static function normalizeEffectiveRevision(array $revisions, string $source): ?array
    {
        if ($revisions === []) return null;
        $effective = [];
        foreach ($revisions as $revision) {
            if (!is_array($revision) || !is_bool($revision['is_effective'] ?? null)) throw new InvalidArgumentException('INVALID_' . $source . '_REVISION');
            if ($revision['is_effective']) $effective[] = $revision;
        }
        if (count($effective) > 1) throw new InvalidArgumentException('MULTIPLE_EFFECTIVE_' . $source . '_REVISIONS');
        $history = array_values(array_map(static fn(array $r): array => self::revisionRef($r), $revisions));
        usort($history, static fn(array $a, array $b): int => [($a['revision_no'] ?? 0), ($a['id'] ?? 0)] <=> [($b['revision_no'] ?? 0), ($b['id'] ?? 0)]);
        if ($effective === []) return [
            'revision_history' => $history,
            'effective_revision_id' => null,
            'revision_no' => null,
            'status' => 'NO_EFFECTIVE_REVISION',
            'fingerprint' => null,
        ];
        $revision = $effective[0];
        return [
            'revision_history' => $history,
            'effective_revision_id' => self::positiveInt($revision['id'] ?? null, 'INVALID_' . $source . '_REVISION_ID'),
            'revision_no' => isset($revision['revision_no']) ? self::positiveInt($revision['revision_no'], 'INVALID_' . $source . '_REVISION_NO') : null,
            'status' => strtoupper((string)($revision['status'] ?? 'UNKNOWN')),
            'level2_status' => strtoupper((string)($revision['level2_status'] ?? 'UNKNOWN')),
            'fingerprint' => isset($revision['fingerprint']) ? (string)$revision['fingerprint'] : null,
            'j1_revision_id' => isset($revision['j1_revision_id']) ? self::positiveInt($revision['j1_revision_id'], 'INVALID_J2_J1_REVISION_ID') : null,
            'worked_seconds' => self::nullableSeconds($revision['worked_seconds'] ?? null, 'INVALID_J2_WORKED_SECONDS'),
            'outside_schedule_candidate_seconds' => self::nullableSeconds($revision['outside_schedule_candidate_seconds'] ?? null, 'INVALID_J2_OUTSIDE_SCHEDULE_SECONDS'),
            'overtime_candidate_seconds' => self::nullableSeconds($revision['overtime_candidate_seconds'] ?? null, 'INVALID_J2_OVERTIME_SECONDS'),
        ];
    }

    /** @return array<string,mixed> */
    private static function revisionRef(array $revision): array
    {
        return [
            'id' => isset($revision['id']) ? self::positiveInt($revision['id'], 'INVALID_REVISION_ID') : null,
            'revision_no' => isset($revision['revision_no']) ? self::positiveInt($revision['revision_no'], 'INVALID_REVISION_NO') : null,
            'is_effective' => $revision['is_effective'] ?? false,
            'status' => (string)($revision['status'] ?? 'UNKNOWN'),
            'level2_status' => (string)($revision['level2_status'] ?? 'UNKNOWN'),
            'fingerprint' => isset($revision['fingerprint']) ? (string)$revision['fingerprint'] : null,
        ];
    }

    /** @return array<string,mixed>|null */
    private static function normalizeJl04Snapshot(mixed $snapshot): ?array
    {
        if ($snapshot === null) return null;
        if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_JL04_SNAPSHOT');
        return self::canonicalize($snapshot);
    }

    /** @return array<string,mixed> */
    private static function normalizeContract(mixed $snapshot): array
    {
        if ($snapshot === null) return ['status' => 'UNKNOWN', 'reason' => 'CONTRACT_SOURCE_UNAVAILABLE', 'source_ref' => null, 'daily_limit_seconds' => null, 'weekly_limit_seconds' => null];
        if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_CONTRACT_SNAPSHOT');
        $status = strtoupper((string)($snapshot['status'] ?? 'UNKNOWN'));
        if ($status !== 'VERIFIED') return ['status' => 'UNKNOWN', 'reason' => (string)($snapshot['reason'] ?? 'CONTRACT_NOT_VERIFIED'), 'source_ref' => isset($snapshot['source_ref']) ? (string)$snapshot['source_ref'] : null, 'daily_limit_seconds' => null, 'weekly_limit_seconds' => null];
        $from = self::date((string)($snapshot['effective_from_local_date'] ?? ''), 'INVALID_CONTRACT_EFFECTIVE_FROM');
        $through = self::date((string)($snapshot['effective_through_local_date_exclusive'] ?? ''), 'INVALID_CONTRACT_EFFECTIVE_THROUGH');
        if ($through <= $from || trim((string)($snapshot['source_ref'] ?? '')) === '') throw new InvalidArgumentException('INVALID_VERIFIED_CONTRACT_SNAPSHOT');
        return [
            'status' => 'VERIFIED',
            'reason' => null,
            'source_ref' => (string)$snapshot['source_ref'],
            'effective_from_local_date' => $from,
            'effective_through_local_date_exclusive' => $through,
            'daily_limit_seconds' => self::nullableSeconds($snapshot['daily_limit_seconds'] ?? null, 'INVALID_CONTRACT_DAILY_LIMIT'),
            'weekly_limit_seconds' => self::nullableSeconds($snapshot['weekly_limit_seconds'] ?? null, 'INVALID_CONTRACT_WEEKLY_LIMIT'),
        ];
    }

    /** @return array<string,mixed> */
    private static function normalizeAdministrativeDecision(mixed $snapshot): array
    {
        if ($snapshot === null) return ['status' => 'NOT_PROVIDED', 'source_ref' => null, 'decision_kind' => null];
        if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_ADMINISTRATIVE_DECISION');
        if (($snapshot['decision_kind'] ?? null) !== 'OVERTIME' || trim((string)($snapshot['source_ref'] ?? '')) === '') {
            return ['status' => 'UNKNOWN', 'source_ref' => isset($snapshot['source_ref']) ? (string)$snapshot['source_ref'] : null, 'decision_kind' => isset($snapshot['decision_kind']) ? (string)$snapshot['decision_kind'] : null];
        }
        $status = strtoupper((string)($snapshot['status'] ?? 'UNKNOWN'));
        if (!in_array($status, ['PENDING', 'APPROVED', 'REJECTED', 'REVOKED', 'UNKNOWN'], true)) throw new InvalidArgumentException('INVALID_OVERTIME_ADMINISTRATIVE_STATUS');
        return ['status' => $status, 'source_ref' => (string)$snapshot['source_ref'], 'decision_kind' => 'OVERTIME'];
    }

    /** @return array<string,mixed> */
    private static function assessWorker(array $worker, array $period, array $policies): array
    {
        $records = [];
        $eventOwners = [];
        foreach ($worker['journeys'] as $journey) {
            $policy = self::policyForDate($policies, $journey['work_date_local']);
            $record = self::assessJourney($journey, $policy);
            $records[] = $record;
            foreach ($journey['work_segments'] as $segment) {
                foreach ($segment['source_event_ids'] as $eventId) {
                    $eventOwners[$eventId][] = ['scheduled_shift_id' => $journey['scheduled_shift_id'], 'segment_id' => $segment['segment_id']];
                }
            }
        }
        $eventConflicts = [];
        foreach ($eventOwners as $eventId => $owners) {
            if (count($owners) > 1) $eventConflicts[] = ['source_event_id' => $eventId, 'owners' => $owners];
        }
        $overlaps = self::findOverlaps($worker['journeys']);
        $reviewReasons = [];
        if ($worker['source_conflicts'] !== []) $reviewReasons[] = 'CONFLICTING_SCHEDULE_SHIFT_SOURCE';
        if ($eventConflicts !== []) $reviewReasons[] = 'DUPLICATE_SOURCE_EVENT';
        if ($overlaps !== []) $reviewReasons[] = 'OVERLAPPING_WORK_INTERVALS';
        if (($worker['jl04_snapshot']['status'] ?? null) === 'REVIEW_REQUIRED') $reviewReasons[] = 'JL04_CONSOLIDATION_REQUIRES_REVIEW';
        $evidenceReviewRequired = false;
        foreach ($worker['journeys'] as $journey) if ($journey['evidence_state'] === 'REVIEW_REQUIRED') $evidenceReviewRequired = true;
        if ($evidenceReviewRequired) $reviewReasons[] = 'JOURNEY_EVIDENCE_REQUIRES_REVIEW';
        $intervalTraceIncomplete = false;
        foreach ($worker['journeys'] as $journey) {
            if ($journey['evidence_state'] !== 'COMPLETE' || ($journey['worked_seconds'] ?? 0) === 0) continue;
            if ($journey['work_segments'] === []) {
                $intervalTraceIncomplete = true;
                break;
            }
            foreach ($journey['work_segments'] as $segment) {
                if (($segment['worked_seconds'] ?? 0) > 0 && ($segment['start_utc'] === null || $segment['source_event_ids'] === [])) {
                    $intervalTraceIncomplete = true;
                    break 2;
                }
            }
        }
        if ($intervalTraceIncomplete) $reviewReasons[] = 'WORK_INTERVAL_TRACE_INCOMPLETE';

        $completeSeconds = 0;
        $provisionalSeconds = 0;
        $unknownCount = 0;
        $completeCount = 0;
        $hasProvisional = false;
        $hasUnknown = false;
        foreach ($records as $record) {
            if ($record['worked_seconds'] === null || $record['evidence_state'] === 'UNKNOWN') {
                $unknownCount++;
                $hasUnknown = true;
            } elseif ($record['evidence_state'] === 'COMPLETE') {
                $completeSeconds += $record['worked_seconds'];
                $completeCount++;
            } elseif ($record['evidence_state'] === 'PROVISIONAL') {
                $provisionalSeconds += $record['worked_seconds'];
                $hasProvisional = true;
            }
        }
        $jl04Status = strtoupper((string)($worker['jl04_snapshot']['status'] ?? ''));
        $safeAggregate = $worker['source_completeness_state'] === 'COMPLETE'
            && ($jl04Status === '' || $jl04Status === 'COMPLETE')
            && $overlaps === [] && $eventConflicts === [] && $worker['source_conflicts'] === [] && !$intervalTraceIncomplete && !$evidenceReviewRequired;
        $dailyComparisons = self::dailyAssessments($worker, $period, $policies, $safeAggregate);
        $weekly = self::weeklyAssessment($records, $worker, $period, $policies, $safeAggregate);
        if ($reviewReasons !== []) $status = self::STATUS_REVIEW_REQUIRED;
        elseif ($hasUnknown || $worker['journeys'] === []) $status = self::STATUS_UNKNOWN;
        elseif ($hasProvisional || $worker['source_completeness_state'] === 'INCOMPLETE' || in_array($jl04Status, ['PROVISIONAL', 'INCOMPLETE'], true)) $status = self::STATUS_PROVISIONAL;
        elseif ($worker['source_completeness_state'] === 'UNKNOWN' || $jl04Status === 'UNKNOWN') $status = self::STATUS_UNKNOWN;
        else $status = self::STATUS_COMPLETE;

        return [
            'worker_id' => $worker['worker_id'],
            'status' => $status,
            'worked_seconds_complete' => $safeAggregate && !$hasUnknown && $completeCount > 0 ? $completeSeconds : null,
            'worked_seconds_complete_source_sum' => $completeSeconds,
            'worked_seconds_provisional' => $provisionalSeconds > 0 || $hasProvisional ? $provisionalSeconds : null,
            'worked_seconds_unknown' => $hasUnknown || !$safeAggregate ? null : 0,
            'unknown_journey_count' => $unknownCount,
            'weekly_comparison' => $weekly,
            'daily_comparisons' => $dailyComparisons,
            'administrative_authorization' => $worker['administrative_decision_snapshot'],
            'individual_contract' => $worker['individual_contract_snapshot'],
            'jl04_snapshot' => $worker['jl04_snapshot'],
            'journeys' => $records,
            'overlaps' => $overlaps,
            'duplicate_event_conflicts' => $eventConflicts,
            'source_conflicts' => $worker['source_conflicts'],
            'review_reasons' => array_values(array_unique($reviewReasons)),
            'legal_classification' => 'PENDING_COUNSEL',
            'legal_compliance' => null,
            'source_trace' => array_map(static fn(array $r): array => $r['source_trace'], $records),
        ];
    }

    /** @return array<string,mixed> */
    private static function assessJourney(array $j, ?array $policy): array
    {
        $work = $j['worked_seconds'];
        $complete = $j['evidence_state'] === 'COMPLETE' && $work !== null;
        $scheduled = $j['scheduled_seconds'];
        $scheduleExcess = $complete && $scheduled !== null ? max(0, $work - $scheduled) : null;
        return [
            'scheduled_shift_id' => $j['scheduled_shift_id'],
            'work_date_local' => $j['work_date_local'],
            'workplace_id' => $j['workplace_id'],
            'physical_station_id' => $j['physical_station_id'],
            'scheduled_seconds' => $scheduled,
            'worked_seconds' => $work,
            'evidence_state' => $j['evidence_state'],
            'outside_schedule_candidate_seconds' => $j['outside_schedule_candidate_seconds'],
            'net_over_schedule_candidate_seconds' => $j['overtime_candidate_seconds'],
            'excess_vs_schedule_seconds' => $scheduleExcess,
            'excess_vs_schedule_reason' => $scheduleExcess === null ? self::comparisonReason($complete, $scheduled, 'SCHEDULE_SECONDS_UNKNOWN') : null,
            'excess_vs_contract_seconds' => null,
            'excess_vs_contract_reason' => 'DAILY_CONTRACT_COMPARISON_IS_WORKER_DAY_LEVEL',
            'ordinary_daily_limit_candidate_seconds' => null,
            'ordinary_daily_limit_reason' => 'DAILY_POLICY_COMPARISON_IS_WORKER_DAY_LEVEL',
            'article66_weekly_limit_candidate_seconds' => null,
            'rest_day' => $j['rest_day'],
            'statutory_holiday' => $j['statutory_holiday'],
            'administrative_references' => $j['administrative_references'],
            'policy_reference' => $policy === null ? null : [
                'effective_date' => $policy['effective_date'],
                'policy_version' => $policy['policy_version'],
                'rule_fingerprint_sha256' => $policy['rule_fingerprint_sha256'],
            ],
            'source_trace' => [
                'j1_effective_revision' => $j['j1_effective_revision'],
                'j2_effective_revision' => $j['j2_effective_revision'],
                'work_segments' => $j['work_segments'],
                'source_trace' => $j['source_trace'],
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function dailyAssessments(array $worker, array $period, array $policies, bool $safeAggregate): array
    {
        $days = [];
        foreach ($worker['journeys'] as $journey) $days[$journey['work_date_local']][] = $journey;
        ksort($days, SORT_STRING);
        $results = [];
        foreach ($days as $date => $journeys) {
            $worked = 0;
            $complete = true;
            $categories = [];
            $overnight = false;
            foreach ($journeys as $journey) {
                $categories[$journey['shift_category'] ?? 'UNKNOWN'] = true;
                if ($journey['evidence_state'] !== 'COMPLETE' || !is_int($journey['worked_seconds'])) $complete = false;
                else $worked += $journey['worked_seconds'];
                foreach ($journey['work_segments'] as $segment) {
                    if ($segment['start_utc'] === null || $segment['end_utc'] === null) continue;
                    $startLocal = (new DateTimeImmutable($segment['start_utc']))->setTimezone(new DateTimeZone($period['timezone_id']));
                    $endLocal = (new DateTimeImmutable($segment['end_utc']))->setTimestamp((new DateTimeImmutable($segment['end_utc']))->getTimestamp() - 1)->setTimezone(new DateTimeZone($period['timezone_id']));
                    if ($startLocal->format('Y-m-d') !== $date || $endLocal->format('Y-m-d') !== $date) $overnight = true;
                }
            }
            $policy = self::policyForDate($policies, $date);
            $category = count($categories) === 1 ? (string)array_key_first($categories) : null;
            $reason = null;
            if (!$safeAggregate) $reason = 'SOURCES_OVERLAP_CONFLICT_OR_INCOMPLETE';
            elseif (!$complete) $reason = 'WORK_EVIDENCE_NOT_COMPLETE';
            elseif ($overnight) $reason = 'OVERNIGHT_DAILY_ATTRIBUTION_PENDING_COUNSEL';
            elseif ($category === null || $category === 'UNKNOWN') $reason = 'SHIFT_CATEGORY_UNKNOWN_OR_MIXED';
            elseif ($policy === null) $reason = 'POLICY_SNAPSHOT_UNAVAILABLE_OR_AMBIGUOUS';
            $dailyLimit = $policy !== null && $category !== null ? ($policy['daily_max_seconds'][$category] ?? null) : null;
            $contract = $worker['individual_contract_snapshot'];
            $contractEffective = $contract['status'] === 'VERIFIED'
                && $date >= ($contract['effective_from_local_date'] ?? '')
                && $date < ($contract['effective_through_local_date_exclusive'] ?? '');
            $contractLimit = $contractEffective ? $contract['daily_limit_seconds'] : null;
            $policyCandidate = $reason === null && $dailyLimit !== null ? max(0, $worked - $dailyLimit) : null;
            $contractCandidate = $reason === null && $contractLimit !== null ? max(0, $worked - $contractLimit) : null;
            $contractReason = $contractCandidate !== null ? null : ($reason !== null ? $reason : ($contract['status'] !== 'VERIFIED'
                ? 'CONTRACT_SOURCE_UNAVAILABLE'
                : (!$contractEffective ? 'CONTRACT_NOT_EFFECTIVE_FOR_DATE' : 'CONTRACT_DAILY_LIMIT_UNKNOWN')));
            $dailyExtraLimit = $policy['article66_max_extraordinary_daily_seconds'] ?? null;
            $dailyCombinedLimit = $policy['ordinary_plus_extraordinary_daily_max_seconds'] ?? null;
            $results[] = [
                'work_date_local' => $date,
                'scheduled_shift_ids' => array_values(array_map(static fn(array $j): int => $j['scheduled_shift_id'], $journeys)),
                'workplace_ids' => array_values(array_unique(array_map(static fn(array $j): ?int => $j['workplace_id'], $journeys))),
                'shift_count' => count($journeys),
                'shift_category' => $category,
                'worked_seconds' => $complete && $safeAggregate && !$overnight ? $worked : null,
                'ordinary_daily_limit_seconds' => $dailyLimit,
                'ordinary_daily_limit_candidate_seconds' => $policyCandidate,
                'ordinary_daily_limit_reason' => $policyCandidate !== null ? null : ($reason ?? ($policy === null ? 'POLICY_SNAPSHOT_UNAVAILABLE' : ($category === null || $category === 'UNKNOWN' ? 'SHIFT_CATEGORY_UNKNOWN_OR_MIXED' : 'POLICY_DAILY_LIMIT_UNKNOWN'))),
                'excess_vs_contract_daily_seconds' => $contractCandidate,
                'excess_vs_contract_daily_reason' => $contractReason,
                'contract_daily_limit_seconds' => $contractLimit,
                'daily_combined_limit_candidate_seconds' => $reason === null && $dailyCombinedLimit !== null ? max(0, $worked - $dailyCombinedLimit) : null,
                'article66_daily_extra_threshold_seconds' => $dailyExtraLimit,
                'candidate_beyond_article66_daily_threshold_seconds' => $reason === null && $policyCandidate !== null && $dailyExtraLimit !== null ? max(0, $policyCandidate - $dailyExtraLimit) : null,
                'reason' => $reason,
                'policy_reference' => $policy === null ? null : ['effective_date' => $policy['effective_date'], 'policy_version' => $policy['policy_version'], 'rule_fingerprint_sha256' => $policy['rule_fingerprint_sha256']],
                'contract_source_ref' => $contractEffective ? $contract['source_ref'] : null,
                'legal_classification' => 'PENDING_COUNSEL',
            ];
        }
        return $results;
    }

    /** @return array<string,mixed> */
    private static function weeklyAssessment(array $records, array $worker, array $period, array $policies, bool $safeAggregate): array
    {
        if (!$period['weekly_comparison_window']) return ['state' => 'NOT_REQUESTED', 'worked_seconds' => null, 'candidate_excess_seconds' => null, 'reason' => 'NOT_AN_EXPLICIT_WEEKLY_COMPARISON_WINDOW'];
        $start = new DateTimeImmutable($period['period_start_local'], new DateTimeZone('UTC'));
        $end = new DateTimeImmutable($period['period_end_local_exclusive'], new DateTimeZone('UTC'));
        if ((int)$start->diff($end)->format('%a') !== 7) return ['state' => 'PENDING', 'worked_seconds' => null, 'candidate_excess_seconds' => null, 'reason' => 'WEEKLY_WINDOW_MUST_BE_EXACTLY_SEVEN_DAYS'];
        $localZone = new DateTimeZone($period['timezone_id']);
        $windowStartUtc = (new DateTimeImmutable($period['period_start_local'], $localZone))->getTimestamp();
        $windowEndUtc = (new DateTimeImmutable($period['period_end_local_exclusive'], $localZone))->getTimestamp();
        foreach ($records as $record) foreach ($record['source_trace']['work_segments'] as $segment) {
            if ($segment['start_utc'] === null || $segment['end_utc'] === null) continue;
            if (self::utcTimestamp($segment['start_utc']) < $windowStartUtc || self::utcTimestamp($segment['end_utc']) > $windowEndUtc) {
                return ['state' => 'PENDING_COUNSEL', 'worked_seconds' => null, 'candidate_excess_seconds' => null, 'reason' => 'INTERVAL_CROSSES_WEEKLY_COMPARISON_WINDOW'];
            }
        }
        $applicable = array_values(array_filter($policies, static fn(array $p): bool =>
            $p['effective_from_local_date'] <= $start->format('Y-m-d')
            && $p['effective_through_local_date'] >= $end->modify('-1 day')->format('Y-m-d')));
        if ($applicable === []) return ['state' => 'PENDING_COUNSEL', 'worked_seconds' => null, 'candidate_excess_seconds' => null, 'reason' => 'CROSS_EFFECTIVE_POLICY_WINDOW_OR_POLICY_SNAPSHOT_UNAVAILABLE'];
        $fingerprints = array_values(array_unique(array_column($applicable, 'effective_rule_fingerprint')));
        if (count($fingerprints) !== 1) return ['state' => 'PENDING_COUNSEL', 'worked_seconds' => null, 'candidate_excess_seconds' => null, 'reason' => 'CROSS_EFFECTIVE_POLICY_WINDOW'];
        if (!$safeAggregate || $worker['source_completeness_state'] !== 'COMPLETE' || $records === []) return ['state' => 'UNKNOWN', 'worked_seconds' => null, 'candidate_excess_seconds' => null, 'reason' => 'SOURCES_INCOMPLETE_OR_AMBIGUOUS'];
        foreach ($records as $r) if ($r['evidence_state'] !== 'COMPLETE' || !is_int($r['worked_seconds'])) return ['state' => 'UNKNOWN', 'worked_seconds' => null, 'candidate_excess_seconds' => null, 'reason' => 'WORK_EVIDENCE_NOT_COMPLETE'];
        $worked = array_sum(array_column($records, 'worked_seconds'));
        $policy = $applicable[0];
        $contract = $worker['individual_contract_snapshot'];
        $statutory = $policy['ordinary_weekly_max_seconds'];
        $contractLimit = $contract['status'] === 'VERIFIED'
            && $contract['effective_from_local_date'] <= $start->format('Y-m-d')
            && $contract['effective_through_local_date_exclusive'] >= $end->format('Y-m-d')
            ? $contract['weekly_limit_seconds'] : null;
        $candidate = $statutory === null ? null : max(0, $worked - $statutory);
        $reason = $candidate === null ? 'STATUTORY_WEEKLY_LIMIT_UNKNOWN' : null;
        $article66 = $policy['article66_extraordinary_weekly_max_seconds'];
        return [
            'state' => $candidate === null ? 'PARTIAL' : 'CANDIDATE_ONLY',
            'worked_seconds' => $worked,
            'ordinary_weekly_limit_seconds' => $statutory,
            'contractual_weekly_limit_seconds' => $contractLimit,
            'excess_vs_contractual_weekly_seconds' => $contractLimit === null ? null : max(0, $worked - $contractLimit),
            'excess_vs_contractual_weekly_reason' => $contractLimit !== null ? null : ($contract['status'] !== 'VERIFIED' ? 'CONTRACT_SOURCE_UNAVAILABLE' : 'CONTRACT_WEEKLY_LIMIT_UNKNOWN_OR_NOT_EFFECTIVE'),
            'ordinary_weekly_limit_candidate_seconds' => $candidate,
            'article66_weekly_candidate_limit_seconds' => $article66,
            'candidate_beyond_article66_threshold_seconds' => $candidate === null || $article66 === null ? null : max(0, $candidate - $article66),
            'article68_additional_threshold_seconds' => $policy['article68_additional_extraordinary_weekly_max_seconds'],
            'candidate_beyond_article68_combined_threshold_seconds' => $candidate === null || $article66 === null || $policy['article68_additional_extraordinary_weekly_max_seconds'] === null
                ? null : max(0, $candidate - $article66 - $policy['article68_additional_extraordinary_weekly_max_seconds']),
            'reason' => $reason,
            'policy_reference' => ['effective_date' => $policy['effective_date'], 'policy_version' => $policy['policy_version'], 'rule_fingerprint_sha256' => $policy['rule_fingerprint_sha256']],
            'legal_classification' => 'PENDING_COUNSEL',
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function findOverlaps(array $journeys): array
    {
        $segments = [];
        foreach ($journeys as $journey) foreach ($journey['work_segments'] as $segment) {
            if ($segment['start_utc'] !== null) $segments[] = [
                'start' => self::utcTimestamp($segment['start_utc']),
                'end' => self::utcTimestamp($segment['end_utc']),
                'scheduled_shift_id' => $journey['scheduled_shift_id'],
                'segment_id' => $segment['segment_id'],
            ];
        }
        usort($segments, static fn(array $a, array $b): int => [$a['start'], $a['end'], $a['scheduled_shift_id'], $a['segment_id']] <=> [$b['start'], $b['end'], $b['scheduled_shift_id'], $b['segment_id']]);
        $overlaps = [];
        for ($i = 0; $i < count($segments); $i++) {
            for ($j = $i + 1; $j < count($segments) && $segments[$j]['start'] < $segments[$i]['end']; $j++) {
                if ($segments[$i]['scheduled_shift_id'] === $segments[$j]['scheduled_shift_id'] && $segments[$i]['segment_id'] === $segments[$j]['segment_id']) continue;
                $seconds = min($segments[$i]['end'], $segments[$j]['end']) - max($segments[$i]['start'], $segments[$j]['start']);
                if ($seconds > 0) $overlaps[] = [
                    'first' => ['scheduled_shift_id' => $segments[$i]['scheduled_shift_id'], 'segment_id' => $segments[$i]['segment_id']],
                    'second' => ['scheduled_shift_id' => $segments[$j]['scheduled_shift_id'], 'segment_id' => $segments[$j]['segment_id']],
                    'overlap_seconds' => $seconds,
                    'resolution' => 'REVIEW_REQUIRED',
                ];
            }
        }
        return $overlaps;
    }

    private static function policyForDate(array $policies, string $date): ?array
    {
        $matched = array_values(array_filter($policies, static fn(array $p): bool =>
            $p['effective_from_local_date'] <= $date && $p['effective_through_local_date'] >= $date));
        if (count(array_unique(array_column($matched, 'effective_rule_fingerprint'))) > 1) return null;
        usort($matched, static fn(array $a, array $b): int =>
            (($a['effective_date'] === $date ? 0 : 1) <=> ($b['effective_date'] === $date ? 0 : 1))
            ?: strcmp($a['effective_date'], $b['effective_date']));
        return $matched[0] ?? null;
    }

    private static function comparisonReason(bool $complete, ?int $reference, string $unknownReason): ?string
    {
        if (!$complete) return 'WORK_EVIDENCE_NOT_COMPLETE';
        return $reference === null ? $unknownReason : null;
    }

    private static function statusFor(array $workers): string
    {
        if ($workers === []) return self::STATUS_UNKNOWN;
        $statuses = array_column($workers, 'status');
        if (in_array(self::STATUS_REVIEW_REQUIRED, $statuses, true)) return self::STATUS_REVIEW_REQUIRED;
        if (in_array(self::STATUS_UNKNOWN, $statuses, true)) return self::STATUS_UNKNOWN;
        if (in_array(self::STATUS_PROVISIONAL, $statuses, true)) return self::STATUS_PROVISIONAL;
        return self::STATUS_COMPLETE;
    }

    private static function positiveInt(mixed $value, string $error): int
    {
        if (!is_int($value) || $value < 1) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function nullableSeconds(mixed $value, string $error): ?int
    {
        if ($value === null) return null;
        if (!is_int($value) || $value < 0) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function date(string $value, string $error): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$dt || $dt->format('Y-m-d') !== $value) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function utc(string $value, string $error): string
    {
        try { $date = new DateTimeImmutable($value); } catch (\Throwable) { throw new InvalidArgumentException($error); }
        if (!preg_match('/(?:Z|\+00:00)\z/', $value)) throw new InvalidArgumentException($error);
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function utcTimestamp(string $value): int
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
    }

    /** @return array<mixed> */
    private static function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) if (is_array($item)) $value[$key] = self::canonicalize($item);
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        } elseif ($value !== [] && count(array_filter($value, 'is_array')) === count($value)) {
            usort($value, static fn(array $a, array $b): int => strcmp(self::fingerprint($a), self::fingerprint($b)));
        }
        return $value;
    }

    private static function fingerprint(array $value): string
    {
        try { return hash('sha256', json_encode(self::canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)); }
        catch (JsonException $exception) { throw new InvalidArgumentException('FINGERPRINT_FAILED', 0, $exception); }
    }
}

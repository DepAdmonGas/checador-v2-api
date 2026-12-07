<?php

declare(strict_types=1);

namespace modelo\v2\labor;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/**
 * Pure consolidation of explicit persisted JL04 source snapshots.
 * It never reads persistence, resolves legal attribution, or calculates payroll.
 */
final class LaborWorkplaceConsolidationService
{
    public const SERVICE_VERSION = 'jl04-workplace-consolidation-v1.0';
    public const STATUS_COMPLETE = 'COMPLETE';
    public const STATUS_PROVISIONAL = 'PROVISIONAL';
    public const STATUS_UNKNOWN = 'UNKNOWN';
    public const STATUS_REVIEW_REQUIRED = 'REVIEW_REQUIRED';

    /**
     * @param array{period_start_local:string,period_end_local_exclusive:string,timezone_id:string,period_basis?:string} $period
     * @param list<array<string,mixed>> $journeys Persisted, already-authorized source snapshots.
     * @param array<string,mixed> $policies Optional immutable JL01 policy snapshot; no JL01 dependency is loaded.
     * @return array<string,mixed>
     */
    public static function consolidate(array $period, array $journeys, array $policies = []): array
    {
        $period = self::normalizePeriod($period);
        $policy = self::normalizePolicySnapshot($policies === [] ? null : $policies);
        $rows = self::deduplicateJourneyRows($journeys, $period);

        $workers = [];
        $eventOwners = [];
        foreach ($rows['journeys'] as $journey) {
            $workerId = self::positiveInt($journey['worker_id'] ?? null, 'INVALID_WORKER_ID');
            $employer = self::employerGroup($journey['employer'] ?? null);
            $employerKey = $employer['group_key'];
            $placeKey = self::placeKey($journey);
            $record = self::analyzeJourney($journey, $employer, $placeKey);

            if (!isset($workers[$workerId])) {
                $workers[$workerId] = [
                    'worker_id' => $workerId,
                    'employer_groups' => [],
                    'source_conflict_count' => 0,
                    'journey_count' => 0,
                    'status' => self::STATUS_COMPLETE,
                    'technical_totals' => self::newWorkerTotals(),
                ];
            }
            self::addJourneyToWorker($workers[$workerId]['technical_totals'], $record);
            if (!isset($workers[$workerId]['employer_groups'][$employerKey])) {
                $workers[$workerId]['employer_groups'][$employerKey] = self::newEmployerGroup($employer);
            }
            $group =& $workers[$workerId]['employer_groups'][$employerKey];
            self::addJourneyToGroup($group, $record);
            foreach ($record['effective_punch_references'] as $punchReference) {
                $punchId = $punchReference['punch_id'];
                $eventOwners[$workerId . ':' . $punchId][] = [
                    'worker_id' => $workerId,
                    'employer_group_key' => $employerKey,
                    'workplace_id' => $record['workplace_id'],
                    'physical_station_id' => $record['physical_station_id'],
                    'scheduled_shift_id' => $record['scheduled_shift_id'],
                    'j1_revision_id' => $record['effective_j1_revision_id'],
                    'j2_revision_id' => $record['effective_j2_revision_id'],
                    'punch_id' => $punchId,
                    'calculation_segment_id' => $punchReference['calculation_segment_id'],
                    'punch_role' => $punchReference['punch_role'],
                ];
            }
            unset($group);
            $workers[$workerId]['journey_count']++;
        }

        $eventConflicts = self::findEventOwnershipConflicts($eventOwners);
        foreach ($workers as &$worker) {
            self::finalizeWorkerTotals($worker['technical_totals']);
            foreach ($worker['employer_groups'] as &$group) {
                self::finalizeEmployerGroup($group, $rows['conflicts'], $eventConflicts, $worker['worker_id']);
                $worker['source_conflict_count'] += count($group['source_conflicts']);
                if ($group['status'] === self::STATUS_REVIEW_REQUIRED) {
                    $worker['status'] = self::STATUS_REVIEW_REQUIRED;
                } elseif ($group['status'] === self::STATUS_UNKNOWN && $worker['status'] !== self::STATUS_REVIEW_REQUIRED) {
                    $worker['status'] = self::STATUS_UNKNOWN;
                } elseif ($group['status'] === self::STATUS_PROVISIONAL && $worker['status'] === self::STATUS_COMPLETE) {
                    $worker['status'] = self::STATUS_PROVISIONAL;
                }
            }
            if ($worker['technical_totals']['overlap_pairs'] !== []) {
                $worker['status'] = self::STATUS_REVIEW_REQUIRED;
            }
            unset($group);
            usort($worker['employer_groups'], static fn(array $a, array $b): int => strcmp($a['employer_group_key'], $b['employer_group_key']));
        }
        unset($worker);
        ksort($workers, SORT_NUMERIC);
        $workers = array_values($workers);

        $overall = $rows['conflicts'] !== [] || $eventConflicts !== []
            ? self::STATUS_REVIEW_REQUIRED
            : self::statusForWorkers($workers);

        $canonicalInput = [
            'service_version' => self::SERVICE_VERSION,
            'period' => $period,
            'policy_snapshot' => $policy,
            'journeys' => $rows['journeys'],
            'source_conflicts' => $rows['conflicts'],
        ];

        return [
            'service_version' => self::SERVICE_VERSION,
            'period' => $period,
            'period_kind' => 'TECHNICAL_REPORTING_WINDOW',
            'status' => $overall,
            'workers' => $workers,
            'source_conflicts' => $rows['conflicts'],
            'event_ownership_conflicts' => $eventConflicts,
            'policy_snapshot' => $policy,
            'legal_week_evaluation' => 'PENDING_COUNSEL',
            'legal_compliance' => null,
            'overtime_payable_seconds' => null,
            'input_fingerprint_sha256' => self::fingerprint($canonicalInput),
        ];
    }

    /** @return array<string,mixed> */
    private static function normalizePeriod(array $period): array
    {
        $start = self::strictDate((string)($period['period_start_local'] ?? ''), 'INVALID_PERIOD_START');
        $end = self::strictDate((string)($period['period_end_local_exclusive'] ?? ''), 'INVALID_PERIOD_END');
        if ($end <= $start) {
            throw new InvalidArgumentException('INVALID_PERIOD_RANGE');
        }
        $timezoneId = trim((string)($period['timezone_id'] ?? ''));
        try {
            $timezone = new DateTimeZone($timezoneId);
        } catch (\Throwable) {
            throw new InvalidArgumentException('INVALID_PERIOD_TIMEZONE');
        }
        return [
            'period_start_local' => $start,
            'period_end_local_exclusive' => $end,
            'timezone_id' => $timezone->getName(),
            'period_basis' => (string)($period['period_basis'] ?? 'WORK_DATE_LOCAL'),
        ];
    }

    /** @return array<string,mixed>|null */
    private static function normalizePolicySnapshot(?array $policy): ?array
    {
        if ($policy === null) {
            return null;
        }
        $version = trim((string)($policy['policy_version'] ?? ''));
        $fingerprint = (string)($policy['rule_fingerprint_sha256'] ?? '');
        if ($version === '' || !preg_match('/\A[a-f0-9]{64}\z/', $fingerprint)) {
            throw new InvalidArgumentException('INVALID_POLICY_SNAPSHOT');
        }
        return [
            'policy_version' => $version,
            'rule_fingerprint_sha256' => $fingerprint,
            'effective_date' => isset($policy['effective_date']) ? (string)$policy['effective_date'] : null,
        ];
    }

    /** @return array{journeys:list<array<string,mixed>>,conflicts:list<array<string,mixed>>} */
    private static function deduplicateJourneyRows(array $journeys, array $period): array
    {
        $unique = [];
        $conflicts = [];
        foreach ($journeys as $journey) {
            if (!is_array($journey)) {
                throw new InvalidArgumentException('INVALID_JOURNEY_SNAPSHOT');
            }
            $shiftId = self::positiveInt($journey['scheduled_shift_id'] ?? null, 'INVALID_SCHEDULED_SHIFT_ID');
            $workerId = self::positiveInt($journey['worker_id'] ?? null, 'INVALID_WORKER_ID');
            $workDate = self::strictDate((string)($journey['work_date_local'] ?? ''), 'INVALID_WORK_DATE');
            if ($workDate < $period['period_start_local'] || $workDate >= $period['period_end_local_exclusive']) {
                throw new InvalidArgumentException('SOURCE_OUTSIDE_PERIOD');
            }
            $journey['scheduled_shift_id'] = $shiftId;
            $journey['worker_id'] = $workerId;
            $journey['work_date_local'] = $workDate;
            foreach (['j1_revisions', 'j2_revisions'] as $revisionField) {
                if (isset($journey[$revisionField]) && is_array($journey[$revisionField])) {
                    usort($journey[$revisionField], static fn(array $a, array $b): int =>
                        ((int)($a['revision_no'] ?? 0) <=> (int)($b['revision_no'] ?? 0))
                        ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0)));
                }
            }
            foreach (['m06_evaluations', 'coverage_references'] as $referenceField) {
                if (isset($journey[$referenceField]) && is_array($journey[$referenceField])) {
                    usort($journey[$referenceField], static fn(array $a, array $b): int => strcmp(
                        (string)($a['id'] ?? $a['coverage_uuid'] ?? ''),
                        (string)($b['id'] ?? $b['coverage_uuid'] ?? '')
                    ));
                }
            }
            foreach ($journey['j2_revisions'] ?? [] as &$j2Revision) {
                if (isset($j2Revision['segments']) && is_array($j2Revision['segments'])) {
                    usort($j2Revision['segments'], static fn(array $a, array $b): int => (int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
                }
            }
            unset($j2Revision);
            $journey = self::canonicalize($journey);
            $digest = self::fingerprint($journey);
            if (isset($conflicts[$shiftId])) {
                $conflicts[$shiftId]['conflicting_fingerprints'][] = $digest;
                $conflicts[$shiftId]['conflicting_fingerprints'] = array_values(array_unique($conflicts[$shiftId]['conflicting_fingerprints']));
                $conflicts[$shiftId]['worker_ids'][] = $workerId;
                $conflicts[$shiftId]['worker_ids'] = array_values(array_unique($conflicts[$shiftId]['worker_ids']));
            } elseif (!isset($unique[$shiftId])) {
                $unique[$shiftId] = ['digest' => $digest, 'row' => $journey];
            } elseif ($unique[$shiftId]['digest'] !== $digest) {
                $conflicts[$shiftId] = [
                    'code' => 'SOURCE_ID_CONFLICT',
                    'scheduled_shift_id' => $shiftId,
                    'conflicting_fingerprints' => array_values(array_unique([$unique[$shiftId]['digest'], $digest])),
                    'worker_ids' => array_values(array_unique([$workerId, (int)$unique[$shiftId]['row']['worker_id']])),
                ];
                unset($unique[$shiftId]);
            }
        }
        foreach ($conflicts as $shiftId => $_) {
            unset($unique[$shiftId]);
        }
        ksort($unique, SORT_NUMERIC);
        ksort($conflicts, SORT_NUMERIC);
        return [
            'journeys' => array_values(array_map(static fn(array $entry): array => $entry['row'], $unique)),
            'conflicts' => array_values($conflicts),
        ];
    }

    /** @return array<string,mixed> */
    private static function analyzeJourney(array $journey, array $employer, string $placeKey): array
    {
        $workplaceId = self::positiveInt($journey['workplace_id'] ?? null, 'INVALID_WORKPLACE_ID');
        $physicalRaw = $journey['physical_station_id'] ?? null;
        $physicalId = $physicalRaw === null ? null : self::positiveInt($physicalRaw, 'INVALID_PHYSICAL_STATION_ID');
        $mappingStatus = (string)($journey['place_mapping_status'] ?? 'UNRESOLVED');
        $placeResolved = $mappingStatus === 'RESOLVED' && $physicalId !== null;

        $scheduledSeconds = self::nullableSeconds($journey['scheduled_seconds'] ?? null, 'INVALID_SCHEDULED_SECONDS');
        $journeyKind = strtoupper(trim((string)($journey['journey_kind'] ?? 'UNKNOWN')));
        $scheduleRef = [
            'scheduled_shift_id' => (int)$journey['scheduled_shift_id'],
            'work_date_local' => (string)$journey['work_date_local'],
            'journey_kind' => $journeyKind,
            'timezone_local' => isset($journey['timezone_local']) ? (string)$journey['timezone_local'] : null,
            'scheduled_seconds' => $scheduledSeconds,
            'schedule_fingerprint' => isset($journey['schedule_fingerprint']) ? (string)$journey['schedule_fingerprint'] : null,
        ];

        $j1Revisions = self::normalizeRevisions($journey['j1_revisions'] ?? [], 'j1');
        $j2Revisions = self::normalizeRevisions($journey['j2_revisions'] ?? [], 'j2');
        $j1Effective = array_values(array_filter($j1Revisions, static fn(array $revision): bool => $revision['is_effective']));
        $j2Effective = array_values(array_filter($j2Revisions, static fn(array $revision): bool => $revision['is_effective']));

        $sourceProblems = [];
        if (!$placeResolved) $sourceProblems[] = 'PLACE_UNRESOLVED';
        if ($employer['identity_status'] !== 'VERIFIED') $sourceProblems[] = 'EMPLOYER_IDENTITY_UNVERIFIED';
        if (count($j1Effective) !== 1) $sourceProblems[] = count($j1Effective) > 1 ? 'DUPLICATE_EFFECTIVE_J1' : 'NO_EFFECTIVE_J1';
        if (count($j2Effective) !== 1) $sourceProblems[] = count($j2Effective) > 1 ? 'DUPLICATE_EFFECTIVE_J2' : 'NO_EFFECTIVE_J2';

        $effectiveJ1 = count($j1Effective) === 1 ? $j1Effective[0] : null;
        $effectiveJ2 = count($j2Effective) === 1 ? $j2Effective[0] : null;
        if ($effectiveJ1 !== null && $effectiveJ2 !== null
            && (int)($effectiveJ2['j1_revision_id'] ?? 0) !== (int)$effectiveJ1['id']) {
            $sourceProblems[] = 'J2_J1_REVISION_MISMATCH';
        }

        $segments = $effectiveJ2 !== null ? self::normalizeSegments($effectiveJ2['segments'] ?? []) : [];
        $knownSeconds = 0;
        $knownSegmentCount = 0;
        $unknownSegmentCount = 0;
        $allSegmentSecondsKnown = $segments !== [];
        $allSegmentStatesCalculated = $segments !== [];
        $intervals = [];
        $effectivePunchReferences = [];
        foreach ($segments as $segment) {
            if ($segment['seconds_worked'] === null) {
                $unknownSegmentCount++;
                $allSegmentSecondsKnown = false;
            } else {
                $knownSeconds += $segment['seconds_worked'];
                $knownSegmentCount++;
            }
            if ($segment['status'] !== 'CALCULATED') {
                $allSegmentStatesCalculated = false;
            }
            foreach (['entry_punch_id' => 'ENTRY', 'exit_punch_id' => 'EXIT'] as $punchField => $punchRole) {
                if ($segment[$punchField] !== null) $effectivePunchReferences[] = [
                    'punch_id' => $segment[$punchField],
                    'calculation_segment_id' => $segment['id'],
                    'punch_role' => $punchRole,
                ];
            }
            if ($segment['seconds_worked'] !== null && $segment['seconds_worked'] > 0) {
                $interval = self::normalizeWorkedInterval($segment, $journey, $effectiveJ1, $effectiveJ2);
                if ($interval === null) {
                    $allSegmentSecondsKnown = false;
                    $unknownSegmentCount++;
                } else {
                    $intervals[] = $interval;
                }
            }
        }
        usort($effectivePunchReferences, static fn(array $a, array $b): int =>
            ($a['punch_id'] <=> $b['punch_id'])
            ?: ($a['calculation_segment_id'] <=> $b['calculation_segment_id'])
            ?: strcmp($a['punch_role'], $b['punch_role']));

        $j1Complete = $effectiveJ1 !== null
            && ($effectiveJ1['status'] ?? null) === 'EXACT_PAIR'
            && ($effectiveJ1['level2_status'] ?? null) === 'VERIFIED';
        $j2Complete = $effectiveJ2 !== null && ($effectiveJ2['status'] ?? null) === 'CALCULATED';
        $timeSourceConflict = count($j1Effective) > 1 || count($j2Effective) > 1
            || in_array('J2_J1_REVISION_MISMATCH', $sourceProblems, true);
        $technicallyComplete = !$timeSourceConflict && $j1Complete && $j2Complete
            && $allSegmentSecondsKnown && $allSegmentStatesCalculated;
        $knownWorkedSeconds = $knownSegmentCount > 0 ? $knownSeconds : null;
        if ($segments === [] || $effectiveJ1 === null || $effectiveJ2 === null) {
            $evidenceClass = 'UNKNOWN';
        } elseif ($technicallyComplete) {
            $evidenceClass = 'EVIDENCE_COMPLETE';
        } elseif (self::isProvisionalState($effectiveJ1, $effectiveJ2)) {
            $evidenceClass = 'PROVISIONAL';
        } else {
            $evidenceClass = 'UNKNOWN';
        }

        $trace = [
            'scheduled_shift' => $scheduleRef,
            'j1_revisions' => array_map([self::class, 'revisionReference'], $j1Revisions),
            'j2_revisions' => array_map([self::class, 'revisionReference'], $j2Revisions),
            'effective_j1_revision_id' => $effectiveJ1['id'] ?? null,
            'effective_j2_revision_id' => $effectiveJ2['id'] ?? null,
            'segment_references' => array_map(static fn(array $segment): array => [
                'calculation_segment_id' => $segment['id'],
                'pairing_segment_id' => $segment['pairing_segment_id'],
                'entry_punch_id' => $segment['entry_punch_id'],
                'exit_punch_id' => $segment['exit_punch_id'],
                'seconds_worked' => $segment['seconds_worked'],
                'status' => $segment['status'],
            ], $segments),
            'm06_evaluations' => self::preserveAdministrativeRefs($journey['m06_evaluations'] ?? []),
            'coverage_references' => self::preserveCoverageRefs($journey['coverage_references'] ?? []),
        ];

        return [
            'scheduled_shift_id' => (int)$journey['scheduled_shift_id'],
            'worker_id' => (int)$journey['worker_id'],
            'workplace_id' => $workplaceId,
            'physical_station_id' => $physicalId,
            'place_mapping_status' => $placeResolved ? 'RESOLVED' : 'UNRESOLVED',
            'place_key' => $placeKey,
            'employer' => $employer,
            'scheduled_seconds' => $scheduledSeconds,
            'journey_kind' => $journeyKind,
            'evidence_class' => $evidenceClass,
            'technically_complete' => $technicallyComplete,
            'known_worked_seconds' => $knownWorkedSeconds,
            'unknown_worked_segment_count' => $unknownSegmentCount,
            'intervals' => $intervals,
            'effective_punch_references' => $effectivePunchReferences,
            'effective_j1_revision_id' => $effectiveJ1['id'] ?? null,
            'effective_j2_revision_id' => $effectiveJ2['id'] ?? null,
            'source_problems' => array_values(array_unique($sourceProblems)),
            'trace' => $trace,
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function normalizeRevisions(array $revisions, string $kind): array
    {
        $normalized = [];
        foreach ($revisions as $revision) {
            if (!is_array($revision)) throw new InvalidArgumentException('INVALID_' . strtoupper($kind) . '_REVISION');
            $id = self::positiveInt($revision['id'] ?? null, 'INVALID_' . strtoupper($kind) . '_REVISION_ID');
            if (!is_bool($revision['is_effective'] ?? null)) throw new InvalidArgumentException('INVALID_EFFECTIVE_REVISION_FLAG');
            $normalized[] = self::canonicalize($revision + ['id' => $id]);
            $normalized[count($normalized) - 1]['id'] = $id;
        }
        usort($normalized, static fn(array $a, array $b): int =>
            ((int)($a['revision_no'] ?? 0) <=> (int)($b['revision_no'] ?? 0)) ?: ($a['id'] <=> $b['id']));
        return $normalized;
    }

    /** @return list<array<string,mixed>> */
    private static function normalizeSegments(array $segments): array
    {
        $normalized = [];
        foreach ($segments as $segment) {
            if (!is_array($segment)) throw new InvalidArgumentException('INVALID_CALCULATION_SEGMENT');
            $normalized[] = [
                'id' => self::positiveInt($segment['id'] ?? null, 'INVALID_CALCULATION_SEGMENT_ID'),
                'pairing_segment_id' => isset($segment['pairing_segment_id']) ? self::positiveInt($segment['pairing_segment_id'], 'INVALID_PAIRING_SEGMENT_ID') : null,
                'status' => strtoupper(trim((string)($segment['status'] ?? 'UNKNOWN'))),
                'seconds_worked' => self::nullableSeconds($segment['seconds_worked'] ?? null, 'INVALID_WORKED_SECONDS'),
                'worked_start_utc' => isset($segment['worked_start_utc']) ? (string)$segment['worked_start_utc'] : null,
                'worked_end_utc' => isset($segment['worked_end_utc']) ? (string)$segment['worked_end_utc'] : null,
                'entry_punch_id' => isset($segment['entry_punch_id']) ? self::positiveInt($segment['entry_punch_id'], 'INVALID_ENTRY_PUNCH_ID') : null,
                'exit_punch_id' => isset($segment['exit_punch_id']) ? self::positiveInt($segment['exit_punch_id'], 'INVALID_EXIT_PUNCH_ID') : null,
            ];
        }
        usort($normalized, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
        return $normalized;
    }

    /** @return array<string,mixed>|null */
    private static function normalizeWorkedInterval(array $segment, array $journey, ?array $j1, ?array $j2): ?array
    {
        $start = self::parseUtc($segment['worked_start_utc'] ?? null);
        $end = self::parseUtc($segment['worked_end_utc'] ?? null);
        if ($start === null || $end === null || $end <= $start) return null;
        $seconds = (int)$segment['seconds_worked'];
        if (($end->getTimestamp() - $start->getTimestamp()) !== $seconds) return null;
        return [
            'start' => $start->getTimestamp(),
            'end' => $end->getTimestamp(),
            'seconds' => $seconds,
            'complete' => $j1 !== null && $j2 !== null
                && ($j1['status'] ?? null) === 'EXACT_PAIR'
                && ($j1['level2_status'] ?? null) === 'VERIFIED'
                && ($j2['status'] ?? null) === 'CALCULATED'
                && $segment['status'] === 'CALCULATED',
            'reference' => [
                'scheduled_shift_id' => (int)$journey['scheduled_shift_id'],
                'workplace_id' => (int)$journey['workplace_id'],
                'physical_station_id' => isset($journey['physical_station_id']) ? (int)$journey['physical_station_id'] : null,
                'j1_revision_id' => $j1['id'] ?? null,
                'j2_revision_id' => $j2['id'] ?? null,
                'calculation_segment_id' => (int)$segment['id'],
            ],
        ];
    }

    private static function isProvisionalState(array $j1, array $j2): bool
    {
        $j1State = strtoupper((string)($j1['status'] ?? ''));
        $l2 = strtoupper((string)($j1['level2_status'] ?? ''));
        $j2State = strtoupper((string)($j2['status'] ?? ''));
        return in_array($j1State, ['PARTIAL_MISSING_IN', 'PARTIAL_MISSING_OUT', 'PENDING_SYNC_COMPLETION'], true)
            || in_array($l2, ['PENDING_SYNC_COMPLETION', 'INCOMPLETE', 'UNKNOWN'], true)
            || in_array($j2State, ['PARTIAL_DATA', 'PENDING_SYNC'], true);
    }

    /** @return array<string,mixed> */
    private static function employerGroup(?array $employer): array
    {
        if ($employer !== null
            && ($employer['identity_status'] ?? null) === 'VERIFIED'
            && isset($employer['employer_id'])
            && is_string($employer['employer_id'])
            && trim($employer['employer_id']) !== ''
            && isset($employer['source_ref'])
            && trim((string)$employer['source_ref']) !== '') {
            $id = trim($employer['employer_id']);
            return [
                'group_key' => 'VERIFIED:' . $id,
                'identity_status' => 'VERIFIED',
                'employer_id' => $id,
                'source_ref' => (string)$employer['source_ref'],
                'reason' => null,
            ];
        }
        return [
            'group_key' => 'UNKNOWN',
            'identity_status' => 'UNKNOWN',
            'employer_id' => null,
            'source_ref' => isset($employer['source_ref']) ? (string)$employer['source_ref'] : null,
            'reason' => (string)($employer['reason'] ?? 'EMPLOYER_IDENTITY_UNVERIFIED'),
        ];
    }

    private static function placeKey(array $journey): string
    {
        $locality = self::positiveInt($journey['workplace_id'] ?? null, 'INVALID_WORKPLACE_ID');
        $physical = isset($journey['physical_station_id'])
            ? self::positiveInt($journey['physical_station_id'], 'INVALID_PHYSICAL_STATION_ID')
            : 'UNRESOLVED';
        return $locality . ':' . $physical;
    }

    /** @return array<string,mixed> */
    private static function newEmployerGroup(array $employer): array
    {
        return [
            'employer_group_key' => $employer['group_key'],
            'employer_identity' => [
                'status' => $employer['identity_status'],
                'employer_id' => $employer['employer_id'],
                'source_ref' => $employer['source_ref'],
                'reason' => $employer['reason'],
            ],
            'workplaces' => [],
            'source_conflicts' => [],
            'source_incomplete_reasons' => [],
            'event_ownership_conflicts' => [],
            'overlap_pairs' => [],
            'known_interval_seconds_sum' => 0,
            'unique_elapsed_union_seconds' => null,
            'overlap_seconds' => null,
            'interval_source_complete' => true,
            'all_sources_complete' => true,
            'known_work_seconds_count' => 0,
            'unknown_work_segment_count' => 0,
            'source_journey_count' => 0,
            'status' => self::STATUS_COMPLETE,
        ];
    }

    /** @return array<string,mixed> */
    private static function newWorkerTotals(): array
    {
        return [
            'scheduled_seconds_known_sum' => 0,
            'scheduled_seconds_known_count' => 0,
            'scheduled_seconds_missing_count' => 0,
            'technically_complete_worked_seconds_known_sum' => 0,
            'technically_complete_worked_seconds_known_count' => 0,
            'provisional_worked_seconds_known_sum' => 0,
            'provisional_worked_seconds_known_count' => 0,
            'unknown_worked_seconds_known_sum' => 0,
            'unknown_worked_seconds_known_count' => 0,
            'known_worked_source_seconds_sum' => 0,
            'known_worked_source_count' => 0,
            'interval_source_complete' => true,
            'intervals' => [],
        ];
    }

    private static function addJourneyToWorker(array &$totals, array $journey): void
    {
        if ($journey['scheduled_seconds'] === null) {
            $totals['scheduled_seconds_missing_count']++;
        } else {
            $totals['scheduled_seconds_known_sum'] += $journey['scheduled_seconds'];
            $totals['scheduled_seconds_known_count']++;
        }
        $evidenceField = match ($journey['evidence_class']) {
            'EVIDENCE_COMPLETE' => 'technically_complete_worked_seconds',
            'PROVISIONAL' => 'provisional_worked_seconds',
            default => 'unknown_worked_seconds',
        };
        if ($journey['known_worked_seconds'] !== null) {
            $totals[$evidenceField . '_known_sum'] += $journey['known_worked_seconds'];
            $totals[$evidenceField . '_known_count']++;
            $totals['known_worked_source_seconds_sum'] += $journey['known_worked_seconds'];
            $totals['known_worked_source_count']++;
        }
        if ($journey['unknown_worked_segment_count'] > 0 || $journey['evidence_class'] === 'UNKNOWN') {
            $totals['interval_source_complete'] = false;
        }
        foreach ($journey['intervals'] as $interval) $totals['intervals'][] = $interval;
    }

    private static function finalizeWorkerTotals(array &$totals): void
    {
        $analysis = self::analyzeIntervals($totals['intervals']);
        unset($totals['intervals']);
        foreach ([
            'scheduled_seconds_known_sum' => 'scheduled_seconds_known_count',
            'technically_complete_worked_seconds_known_sum' => 'technically_complete_worked_seconds_known_count',
            'provisional_worked_seconds_known_sum' => 'provisional_worked_seconds_known_count',
            'unknown_worked_seconds_known_sum' => 'unknown_worked_seconds_known_count',
            'known_worked_source_seconds_sum' => 'known_worked_source_count',
        ] as $sum => $count) {
            if ($totals[$count] === 0) $totals[$sum] = null;
            unset($totals[$count]);
        }
        $totals['unique_elapsed_union_seconds'] = $totals['interval_source_complete'] ? $analysis['union_seconds'] : null;
        $totals['overlap_seconds'] = $analysis['overlap_seconds'];
        $totals['overlap_pairs'] = $analysis['pairs'];
        $totals['aggregation_semantics'] = 'TECHNICAL_SOURCE_SUM_ONLY_PENDING_LEGAL_ATTRIBUTION';
        unset($totals['interval_source_complete']);
    }

    private static function addJourneyToGroup(array &$group, array $journey): void
    {
        $key = $journey['place_key'];
        if (!isset($group['workplaces'][$key])) {
            $group['workplaces'][$key] = [
                'workplace_id' => $journey['workplace_id'],
                'physical_station_id' => $journey['physical_station_id'],
                'place_mapping_status' => $journey['place_mapping_status'],
                'scheduled_seconds_known_sum' => 0,
                'scheduled_seconds_known_count' => 0,
                'scheduled_seconds_missing_count' => 0,
                'technically_complete_worked_seconds_known_sum' => 0,
                'technically_complete_worked_seconds_known_count' => 0,
                'provisional_worked_seconds_known_sum' => 0,
                'provisional_worked_seconds_known_count' => 0,
                'unknown_worked_seconds_known_sum' => 0,
                'unknown_worked_seconds_known_count' => 0,
                'unknown_worked_segment_count' => 0,
                'source_journey_count' => 0,
                'explicit_rest_references' => [],
                'administrative_references' => [],
                'coverage_references' => [],
                'source_traces' => [],
            ];
        }
        $place =& $group['workplaces'][$key];
        if ($journey['scheduled_seconds'] === null) {
            $place['scheduled_seconds_missing_count']++;
        } else {
            $place['scheduled_seconds_known_sum'] += $journey['scheduled_seconds'];
            $place['scheduled_seconds_known_count']++;
        }
        if ($journey['evidence_class'] === 'EVIDENCE_COMPLETE') {
            if ($journey['known_worked_seconds'] !== null) {
                $place['technically_complete_worked_seconds_known_sum'] += $journey['known_worked_seconds'];
                $place['technically_complete_worked_seconds_known_count']++;
            }
        } elseif ($journey['evidence_class'] === 'PROVISIONAL') {
            if ($journey['known_worked_seconds'] !== null) {
                $place['provisional_worked_seconds_known_sum'] += $journey['known_worked_seconds'];
                $place['provisional_worked_seconds_known_count']++;
            }
        } else {
            if ($journey['known_worked_seconds'] !== null) {
                $place['unknown_worked_seconds_known_sum'] += $journey['known_worked_seconds'];
                $place['unknown_worked_seconds_known_count']++;
            }
        }
        $place['unknown_worked_segment_count'] += $journey['unknown_worked_segment_count'];
        $place['source_journey_count']++;
        if (in_array($journey['journey_kind'], ['DAY_OFF_RECORDED', 'REST_RECORDED'], true)) {
            $place['explicit_rest_references'][] = $journey['trace']['scheduled_shift'];
        }
        foreach ($journey['trace']['m06_evaluations'] as $ref) $place['administrative_references'][] = $ref;
        foreach ($journey['trace']['coverage_references'] as $ref) $place['coverage_references'][] = $ref;
        $place['source_traces'][] = $journey['trace'];
        unset($place);

        $group['source_journey_count']++;
        if (!$journey['technically_complete'] || $journey['scheduled_seconds'] === null || $journey['place_mapping_status'] !== 'RESOLVED' || $journey['employer']['identity_status'] !== 'VERIFIED') {
            $group['all_sources_complete'] = false;
        }
        if ($journey['known_worked_seconds'] !== null) {
            $group['known_work_seconds_count']++;
            $group['known_interval_seconds_sum'] += $journey['known_worked_seconds'];
        }
        $group['unknown_work_segment_count'] += $journey['unknown_worked_segment_count'];
        if ($journey['unknown_worked_segment_count'] > 0 || $journey['evidence_class'] === 'UNKNOWN') {
            $group['interval_source_complete'] = false;
        }
        foreach ($journey['intervals'] as $interval) {
            $group['intervals'][] = $interval;
            if (!$interval['complete']) $group['all_sources_complete'] = false;
        }
        $group['source_traces'][] = $journey['trace'];
        if ($journey['source_problems'] !== []) {
            $conflictCodes = array_values(array_filter($journey['source_problems'], static fn(string $code): bool => in_array($code, [
                'DUPLICATE_EFFECTIVE_J1', 'DUPLICATE_EFFECTIVE_J2', 'J2_J1_REVISION_MISMATCH',
            ], true)));
            $incompleteCodes = array_values(array_diff($journey['source_problems'], $conflictCodes));
            if ($conflictCodes !== []) $group['source_conflicts'][] = [
                'scheduled_shift_id' => $journey['scheduled_shift_id'],
                'codes' => $conflictCodes,
            ];
            if ($incompleteCodes !== []) $group['source_incomplete_reasons'][] = [
                'scheduled_shift_id' => $journey['scheduled_shift_id'],
                'codes' => $incompleteCodes,
            ];
        }
        if ($journey['evidence_class'] === 'UNKNOWN') $group['all_sources_complete'] = false;
    }

    private static function finalizeEmployerGroup(array &$group, array $globalConflicts, array $eventConflicts, int $workerId): void
    {
        $intervals = $group['intervals'] ?? [];
        unset($group['intervals']);
        $analysis = self::analyzeIntervals($intervals);
        $group['overlap_pairs'] = $analysis['pairs'];
        $group['overlap_seconds'] = $analysis['overlap_seconds'];
        $group['unique_elapsed_union_seconds'] = $group['interval_source_complete'] ? $analysis['union_seconds'] : null;
        $group['source_conflicts'] = array_values($group['source_conflicts']);
        foreach ($globalConflicts as $conflict) {
            if (in_array($workerId, $conflict['worker_ids'], true)) $group['source_conflicts'][] = $conflict;
        }
        foreach ($eventConflicts as $conflict) {
            if ((int)$conflict['worker_id'] === $workerId
                && array_filter($conflict['owners'], static fn(array $owner): bool => $owner['employer_group_key'] === $group['employer_group_key'])) {
                $group['event_ownership_conflicts'][] = $conflict;
            }
        }
        $needsReview = $group['source_conflicts'] !== [] || $group['event_ownership_conflicts'] !== [] || $group['overlap_pairs'] !== [];
        if ($needsReview) {
            $group['status'] = self::STATUS_REVIEW_REQUIRED;
        } elseif (!$group['all_sources_complete'] || !$group['interval_source_complete'] || $group['unique_elapsed_union_seconds'] === null) {
            $group['status'] = $group['known_work_seconds_count'] > 0 ? self::STATUS_PROVISIONAL : self::STATUS_UNKNOWN;
        } else {
            $group['status'] = self::STATUS_COMPLETE;
        }
        $group['known_interval_seconds_sum'] = $group['known_work_seconds_count'] > 0 ? $group['known_interval_seconds_sum'] : null;
        unset($group['interval_source_complete'], $group['all_sources_complete'], $group['known_work_seconds_count'], $group['source_journey_count']);
        foreach ($group['workplaces'] as &$place) {
            foreach ([
                'scheduled_seconds_known_sum' => 'scheduled_seconds_known_count',
                'technically_complete_worked_seconds_known_sum' => 'technically_complete_worked_seconds_known_count',
                'provisional_worked_seconds_known_sum' => 'provisional_worked_seconds_known_count',
                'unknown_worked_seconds_known_sum' => 'unknown_worked_seconds_known_count',
            ] as $sum => $count) {
                if ($place[$count] === 0) $place[$sum] = null;
                unset($place[$count]);
            }
            usort($place['source_traces'], static fn(array $a, array $b): int => $a['scheduled_shift']['scheduled_shift_id'] <=> $b['scheduled_shift']['scheduled_shift_id']);
        }
        unset($place);
        $group['workplaces'] = array_values($group['workplaces']);
        usort($group['workplaces'], static fn(array $a, array $b): int =>
            ($a['workplace_id'] <=> $b['workplace_id']) ?: (($a['physical_station_id'] ?? 0) <=> ($b['physical_station_id'] ?? 0)));
        usort($group['source_conflicts'], static fn(array $a, array $b): int =>
            ((int)($a['scheduled_shift_id'] ?? 0)) <=> ((int)($b['scheduled_shift_id'] ?? 0)));
        usort($group['event_ownership_conflicts'], static fn(array $a, array $b): int => $a['punch_id'] <=> $b['punch_id']);
        usort($group['overlap_pairs'], static fn(array $a, array $b): int =>
            ($a['start_utc'] <=> $b['start_utc']) ?: strcmp((string)$a['left']['calculation_segment_id'], (string)$b['left']['calculation_segment_id']));
        usort($group['source_incomplete_reasons'], static fn(array $a, array $b): int => $a['scheduled_shift_id'] <=> $b['scheduled_shift_id']);
        usort($group['source_traces'], static fn(array $a, array $b): int => $a['scheduled_shift']['scheduled_shift_id'] <=> $b['scheduled_shift']['scheduled_shift_id']);
    }

    /** @return array{union_seconds:int,pairs:list<array<string,mixed>>,overlap_seconds:int} */
    private static function analyzeIntervals(array $intervals): array
    {
        usort($intervals, static fn(array $a, array $b): int =>
            ($a['start'] <=> $b['start']) ?: ($a['end'] <=> $b['end']) ?: ($a['reference']['calculation_segment_id'] <=> $b['reference']['calculation_segment_id']));
        $union = 0;
        $sum = 0;
        $currentStart = null;
        $currentEnd = null;
        foreach ($intervals as $interval) {
            $sum += $interval['end'] - $interval['start'];
            if ($currentStart === null) {
                $currentStart = $interval['start'];
                $currentEnd = $interval['end'];
            } elseif ($interval['start'] > $currentEnd) {
                $union += $currentEnd - $currentStart;
                $currentStart = $interval['start'];
                $currentEnd = $interval['end'];
            } else {
                $currentEnd = max($currentEnd, $interval['end']);
            }
        }
        if ($currentStart !== null) $union += $currentEnd - $currentStart;

        $pairs = [];
        $count = count($intervals);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($intervals[$j]['start'] >= $intervals[$i]['end']) break;
                $overlap = min($intervals[$i]['end'], $intervals[$j]['end']) - max($intervals[$i]['start'], $intervals[$j]['start']);
                if ($overlap > 0) {
                    $pairs[] = [
                        'start_utc' => gmdate('Y-m-d\TH:i:s\Z', max($intervals[$i]['start'], $intervals[$j]['start'])),
                        'end_utc' => gmdate('Y-m-d\TH:i:s\Z', min($intervals[$i]['end'], $intervals[$j]['end'])),
                        'pair_overlap_seconds' => $overlap,
                        'left' => $intervals[$i]['reference'],
                        'right' => $intervals[$j]['reference'],
                    ];
                }
            }
        }
        return ['union_seconds' => $union, 'pairs' => $pairs, 'overlap_seconds' => max(0, $sum - $union)];
    }

    /** @return list<array<string,mixed>> */
    private static function findEventOwnershipConflicts(array $owners): array
    {
        $conflicts = [];
        foreach ($owners as $entries) {
            if (count($entries) > 1) {
                $entries = array_values($entries);
                $first = reset($entries);
                $conflicts[] = [
                    'worker_id' => $first['worker_id'],
                    'punch_id' => $first['punch_id'],
                    'code' => 'EVENT_OWNERSHIP_CONFLICT',
                    'owners' => $entries,
                ];
            }
        }
        usort($conflicts, static fn(array $a, array $b): int => ($a['worker_id'] <=> $b['worker_id']) ?: ($a['punch_id'] <=> $b['punch_id']));
        return $conflicts;
    }

    /** @return list<array<string,mixed>> */
    private static function preserveAdministrativeRefs(array $evaluations): array
    {
        $refs = [];
        foreach ($evaluations as $evaluation) {
            if (!is_array($evaluation)) throw new InvalidArgumentException('INVALID_M06_REFERENCE');
            $refs[] = [
                'id' => isset($evaluation['id']) ? self::positiveInt($evaluation['id'], 'INVALID_M06_REFERENCE_ID') : null,
                'revision_no' => isset($evaluation['revision_no']) ? self::positiveInt($evaluation['revision_no'], 'INVALID_M06_REVISION') : null,
                'calculation_revision_id' => isset($evaluation['calculation_revision_id']) ? self::positiveInt($evaluation['calculation_revision_id'], 'INVALID_M06_CALCULATION_ID') : null,
                'status' => isset($evaluation['status']) ? (string)$evaluation['status'] : null,
                'human_review_status' => isset($evaluation['human_review_status']) ? (string)$evaluation['human_review_status'] : null,
                'effect_current' => ($evaluation['effect_current'] ?? false) === true,
                'incidence_refs' => self::canonicalize($evaluation['incidence_refs'] ?? []),
            ];
        }
        usort($refs, static fn(array $a, array $b): int => (($a['id'] ?? 0) <=> ($b['id'] ?? 0)) ?: (($a['revision_no'] ?? 0) <=> ($b['revision_no'] ?? 0)));
        return $refs;
    }

    /** @return list<array<string,mixed>> */
    private static function preserveCoverageRefs(array $coverageReferences): array
    {
        $refs = [];
        foreach ($coverageReferences as $coverage) {
            if (!is_array($coverage)) throw new InvalidArgumentException('INVALID_COVERAGE_REFERENCE');
            $refs[] = [
                'coverage_uuid' => isset($coverage['coverage_uuid']) ? (string)$coverage['coverage_uuid'] : null,
                'revision_no' => isset($coverage['revision_no']) ? self::positiveInt($coverage['revision_no'], 'INVALID_COVERAGE_REVISION') : null,
                'status' => isset($coverage['status']) ? (string)$coverage['status'] : null,
                'workplace_id' => isset($coverage['workplace_id']) ? self::positiveInt($coverage['workplace_id'], 'INVALID_COVERAGE_WORKPLACE') : null,
                'effective_from_local' => isset($coverage['effective_from_local']) ? (string)$coverage['effective_from_local'] : null,
                'effective_to_local_exclusive' => isset($coverage['effective_to_local_exclusive']) ? (string)$coverage['effective_to_local_exclusive'] : null,
                'used_as_work_evidence' => false,
            ];
        }
        usort($refs, static fn(array $a, array $b): int => strcmp((string)$a['coverage_uuid'], (string)$b['coverage_uuid']) ?: (($a['revision_no'] ?? 0) <=> ($b['revision_no'] ?? 0)));
        return $refs;
    }

    /** @return array<string,mixed> */
    private static function revisionReference(array $revision): array
    {
        return [
            'id' => (int)$revision['id'],
            'revision_no' => isset($revision['revision_no']) ? (int)$revision['revision_no'] : null,
            'is_effective' => (bool)$revision['is_effective'],
            'status' => isset($revision['status']) ? (string)$revision['status'] : null,
            'fingerprint' => isset($revision['fingerprint']) ? (string)$revision['fingerprint'] : null,
            'j1_revision_id' => isset($revision['j1_revision_id']) ? (int)$revision['j1_revision_id'] : null,
        ];
    }

    private static function statusForWorkers(array $workers): string
    {
        if ($workers === []) return self::STATUS_UNKNOWN;
        $statuses = array_column($workers, 'status');
        if (in_array(self::STATUS_REVIEW_REQUIRED, $statuses, true)) return self::STATUS_REVIEW_REQUIRED;
        if (in_array(self::STATUS_PROVISIONAL, $statuses, true)) return self::STATUS_PROVISIONAL;
        if (in_array(self::STATUS_UNKNOWN, $statuses, true)) return self::STATUS_UNKNOWN;
        return self::STATUS_COMPLETE;
    }

    private static function strictDate(string $value, string $error): string
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) throw new InvalidArgumentException($error);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function parseUtc(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i:s\Z') !== $value) return null;
        return $date;
    }

    private static function positiveInt(mixed $value, string $error): int
    {
        if ((!is_int($value) && !(is_string($value) && preg_match('/\A[1-9][0-9]*\z/', $value))) || (int)$value < 1) {
            throw new InvalidArgumentException($error);
        }
        return (int)$value;
    }

    private static function nullableSeconds(mixed $value, string $error): ?int
    {
        if ($value === null) return null;
        if ((!is_int($value) && !(is_string($value) && preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value))) || (int)$value < 0) {
            throw new InvalidArgumentException($error);
        }
        return (int)$value;
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (array_is_list($value)) return array_map([self::class, 'canonicalize'], $value);
        ksort($value, SORT_STRING);
        foreach ($value as &$item) $item = self::canonicalize($item);
        unset($item);
        return $value;
    }

    private static function fingerprint(array $value): string
    {
        try {
            return hash('sha256', json_encode(self::canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('FINGERPRINT_FAILED', 0, $exception);
        }
    }
}

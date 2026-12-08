<?php

declare(strict_types=1);

namespace modelo\v2\labor;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/**
 * Deterministic projection of explicit contractual working-time snapshots.
 * It has no persistence, institutional-source lookup, or legal adjudication.
 */
final class LaborContractualWorkingTimeService
{
    public const SERVICE_VERSION = 'jl02-contractual-working-time-v1.0';

    /**
     * Resolve a worker's contractual snapshot for a local date and optional
     * recorded-time cutoff. Input snapshots are explicit synthetic/persisted
     * values supplied by the caller; this service never fetches them.
     *
     * @param list<array<string,mixed>> $snapshots
     * @return array<string,mixed>
     */
    public static function resolveSnapshot(
        array $snapshots,
        string $workerRef,
        ?string $employmentRelationRef,
        string $localDate,
        ?string $asKnownAtUtc = null
    ): array {
        $workerRef = self::requiredRef($workerRef, 'INVALID_WORKER_REFERENCE');
        $localDate = self::date($localDate, 'INVALID_QUERY_DATE');
        if ($employmentRelationRef !== null) {
            $employmentRelationRef = self::requiredRef($employmentRelationRef, 'INVALID_EMPLOYMENT_RELATION_REFERENCE');
        }
        if ($asKnownAtUtc !== null) $asKnownAtUtc = self::utc($asKnownAtUtc, 'INVALID_AS_KNOWN_AT');

        $groups = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot)) throw new InvalidArgumentException('INVALID_CONTRACT_SNAPSHOT');
            self::assertNoSensitiveFields($snapshot);
            $item = self::normalizeSnapshot($snapshot);
            if ($item['worker_identity']['canonical_worker_ref'] !== $workerRef) continue;
            if ($employmentRelationRef !== null && $item['employment_relation_ref'] !== $employmentRelationRef) continue;
            if ($asKnownAtUtc !== null && $item['recorded_at_utc'] !== null && $item['recorded_at_utc'] > $asKnownAtUtc) continue;

            $fingerprint = self::fingerprint($item);
            $ref = $item['snapshot_ref'];
            $groups[$ref][$fingerprint] = $item;
        }
        $normalized = [];
        $inputConflicts = [];
        foreach ($groups as $ref => $versions) {
            ksort($versions, SORT_STRING);
            $fingerprints = array_keys($versions);
            if (count($fingerprints) > 1) $inputConflicts[] = [
                'code' => 'SNAPSHOT_REFERENCE_CONTENT_CONFLICT',
                'snapshot_ref' => $ref,
                'conflicting_fingerprints' => $fingerprints,
            ];
            $firstFingerprint = $fingerprints[0];
            $normalized[$ref] = ['snapshot' => $versions[$firstFingerprint], 'fingerprint' => $firstFingerprint];
        }
        ksort($normalized, SORT_STRING);
        usort($inputConflicts, static fn(array $a, array $b): int => strcmp($a['snapshot_ref'], $b['snapshot_ref']));
        $visible = array_values(array_map(static fn(array $entry): array => $entry['snapshot'], $normalized));
        usort($visible, static fn(array $a, array $b): int =>
            [$a['effective_from'], $a['revision_no'], $a['snapshot_ref']]
            <=> [$b['effective_from'], $b['revision_no'], $b['snapshot_ref']]);
        $fingerprintInput = [
            'service_version' => self::SERVICE_VERSION,
            'worker_ref' => $workerRef,
            'employment_relation_ref' => $employmentRelationRef,
            'local_date' => $localDate,
            'as_known_at_utc' => $asKnownAtUtc,
            'snapshots' => $visible,
            'input_conflicts' => $inputConflicts,
        ];
        $base = [
            'service_version' => self::SERVICE_VERSION,
            'worker_ref' => $workerRef,
            'employment_relation_ref' => $employmentRelationRef,
            'local_date' => $localDate,
            'as_known_at_utc' => $asKnownAtUtc,
            'snapshot' => null,
            'history' => array_map(static fn(array $item): array => self::historySnapshot($item), $visible),
            'overlap_conflicts' => [],
            'legal_classification' => 'PENDING_COUNSEL',
            'input_fingerprint_sha256' => self::fingerprint($fingerprintInput),
        ];

        if ($inputConflicts !== []) {
            return $base + ['status' => 'CONFLICTED', 'reason' => 'SNAPSHOT_REFERENCE_CONTENT_CONFLICT', 'source_conflicts' => $inputConflicts];
        }
        if ($visible === []) {
            return $base + ['status' => 'UNKNOWN', 'reason' => 'NO_VERIFIED_SNAPSHOT_FOR_QUERY', 'source_conflicts' => []];
        }

        $relations = [];
        foreach ($visible as $item) {
            $relation = $item['employment_relation_ref'] ?? '';
            $relations[$relation] = true;
        }
        if ($employmentRelationRef === null && count($relations) > 1) {
            $applicableRelations = [];
            foreach ($visible as $item) {
                if (self::covers($item, $localDate)) $applicableRelations[$item['employment_relation_ref'] ?? ''] = true;
            }
            if (count($applicableRelations) > 1) {
                return $base + ['status' => 'CONFLICTED', 'reason' => 'AMBIGUOUS_EMPLOYMENT_RELATION', 'source_conflicts' => []];
            }
            if (count($applicableRelations) === 1) {
                $onlyRelation = (string)array_key_first($applicableRelations);
                $visible = array_values(array_filter($visible, static fn(array $item): bool => ($item['employment_relation_ref'] ?? '') === $onlyRelation));
            }
        }

        $overlaps = self::findOverlaps($visible);
        if ($overlaps !== []) {
            $base['overlap_conflicts'] = $overlaps;
            $base['history'] = array_map(static fn(array $item): array => self::historySnapshot($item), $visible);
            return $base + ['status' => 'CONFLICTED', 'reason' => 'OVERLAPPING_EFFECTIVE_VERSIONS', 'source_conflicts' => []];
        }

        $applicable = array_values(array_filter($visible, static fn(array $item): bool => self::covers($item, $localDate)));
        if (count($applicable) > 1) {
            $base['overlap_conflicts'] = self::overlapsFor($applicable);
            return $base + ['status' => 'CONFLICTED', 'reason' => 'MULTIPLE_EFFECTIVE_VERSIONS', 'source_conflicts' => []];
        }
        if ($applicable === []) {
            return $base + ['status' => 'UNKNOWN', 'reason' => 'NO_VERSION_COVERS_QUERY_DATE', 'source_conflicts' => []];
        }

        $selected = $applicable[0];
        $status = self::resultStatus($selected);
        $reason = self::resultReason($selected, $status, $asKnownAtUtc);
        $base['snapshot'] = $selected;
        $base['history'] = array_map(static fn(array $item): array => self::historySnapshot($item), $visible);
        return $base + ['status' => $status, 'reason' => $reason, 'source_conflicts' => []];
    }

    /** @return array<string,mixed> */
    private static function normalizeSnapshot(array $snapshot): array
    {
        $snapshotRef = self::requiredRef((string)($snapshot['snapshot_ref'] ?? ''), 'INVALID_SNAPSHOT_REFERENCE');
        $worker = $snapshot['worker_identity'] ?? null;
        if (!is_array($worker)) throw new InvalidArgumentException('INVALID_WORKER_IDENTITY');
        $workerStatus = self::enum($worker['status'] ?? 'UNKNOWN', ['VERIFIED', 'UNKNOWN', 'CONFLICTED'], 'INVALID_WORKER_IDENTITY_STATUS');
        $workerRef = isset($worker['canonical_worker_ref'])
            ? self::requiredRef((string)$worker['canonical_worker_ref'], 'INVALID_WORKER_REFERENCE') : null;
        $workerSource = self::nullableRef($worker['source_ref'] ?? null, 'INVALID_WORKER_IDENTITY_SOURCE');

        $relation = self::nullableRef($snapshot['employment_relation_ref'] ?? null, 'INVALID_EMPLOYMENT_RELATION_REFERENCE');
        $employer = $snapshot['legal_employer'] ?? [];
        if (!is_array($employer)) throw new InvalidArgumentException('INVALID_LEGAL_EMPLOYER');
        $employerStatus = self::enum($employer['status'] ?? 'UNKNOWN', ['VERIFIED', 'UNKNOWN', 'CONFLICTED'], 'INVALID_EMPLOYER_STATUS');
        $employerRef = self::nullableRef($employer['employer_ref'] ?? null, 'INVALID_EMPLOYER_REFERENCE');
        $employerSource = self::nullableRef($employer['source_ref'] ?? null, 'INVALID_EMPLOYER_SOURCE');
        if ($employerStatus === 'VERIFIED' && ($employerRef === null || $employerSource === null)) $employerStatus = 'INCOMPLETE';

        $source = $snapshot['contract_source'] ?? null;
        if (!is_array($source)) throw new InvalidArgumentException('INVALID_CONTRACT_SOURCE');
        $sourceStatus = self::enum($source['verification_status'] ?? 'UNKNOWN', ['VERIFIED', 'UNKNOWN', 'INCOMPLETE', 'CONFLICTED'], 'INVALID_CONTRACT_SOURCE_STATUS');
        $sourceKind = self::requiredRef((string)($source['source_kind'] ?? ''), 'INVALID_CONTRACT_SOURCE_KIND');
        $sourceRef = self::nullableRef($source['source_ref'] ?? null, 'INVALID_CONTRACT_SOURCE_REFERENCE');
        if ($sourceStatus === 'VERIFIED' && $sourceRef === null) $sourceStatus = 'INCOMPLETE';
        $sourceRevisionRef = self::nullableRef($source['revision_ref'] ?? null, 'INVALID_CONTRACT_SOURCE_REVISION_REFERENCE');

        $from = self::date((string)($snapshot['effective_from'] ?? ''), 'INVALID_EFFECTIVE_FROM');
        $until = isset($snapshot['effective_until']) && $snapshot['effective_until'] !== ''
            ? self::date((string)$snapshot['effective_until'], 'INVALID_EFFECTIVE_UNTIL') : null;
        if ($until !== null && $until <= $from) throw new InvalidArgumentException('INVALID_EFFECTIVE_RANGE');
        $recordedAt = isset($snapshot['recorded_at_utc']) && $snapshot['recorded_at_utc'] !== ''
            ? self::utc((string)$snapshot['recorded_at_utc'], 'INVALID_RECORDED_AT') : null;
        if ($recordedAt === null && $sourceStatus === 'VERIFIED') $sourceStatus = 'INCOMPLETE';
        $revisionNo = $snapshot['revision_no'] ?? null;
        if (!is_int($revisionNo) || $revisionNo < 1) throw new InvalidArgumentException('INVALID_REVISION_NUMBER');

        $working = $snapshot['working_time'] ?? null;
        if (!is_array($working)) throw new InvalidArgumentException('INVALID_WORKING_TIME');
        $workingStatus = self::enum($working['verification_status'] ?? 'UNKNOWN', ['VERIFIED', 'UNKNOWN', 'INCOMPLETE', 'CONFLICTED'], 'INVALID_WORKING_TIME_STATUS');
        $shiftType = self::enum($working['shift_type'] ?? 'UNKNOWN', ['DAY', 'NIGHT', 'MIXED', 'VARIABLE', 'UNKNOWN'], 'INVALID_SHIFT_TYPE');
        $daily = self::nullableSeconds($working['daily_contracted_seconds'] ?? null, 'INVALID_DAILY_CONTRACTED_SECONDS');
        $weekly = self::nullableSeconds($working['weekly_contracted_seconds'] ?? null, 'INVALID_WEEKLY_CONTRACTED_SECONDS');
        $distribution = self::normalizeDistribution($working['weekly_distribution'] ?? []);
        $restPattern = self::normalizeRestPattern($working['rest_pattern'] ?? []);
        if ($distribution['status'] !== 'VERIFIED' && $workingStatus === 'VERIFIED') $workingStatus = 'INCOMPLETE';
        if ($distribution['conflict']) $workingStatus = 'CONFLICTED';
        if ($weekly !== null && $distribution['status'] === 'VERIFIED') {
            $distributionTotal = array_sum(array_column($distribution['days'], 'ordinary_seconds'));
            if ($distributionTotal !== $weekly) $workingStatus = 'CONFLICTED';
        }
        if ($workingStatus === 'VERIFIED' && ($shiftType === 'UNKNOWN' || ($daily === null && $weekly === null))) $workingStatus = 'INCOMPLETE';
        if ($sourceStatus !== 'VERIFIED' && $workingStatus === 'VERIFIED') $workingStatus = 'INCOMPLETE';
        if ($workerStatus === 'CONFLICTED') $workingStatus = 'CONFLICTED';
        if ($workerStatus !== 'VERIFIED' && $workingStatus === 'VERIFIED') $workingStatus = 'INCOMPLETE';
        if ($workerRef === null || $relation === null) {
            if ($workingStatus === 'VERIFIED') $workingStatus = 'INCOMPLETE';
        }

        $trace = $snapshot['source_trace'] ?? [];
        if (!is_array($trace)) throw new InvalidArgumentException('INVALID_SOURCE_TRACE');
        $trace = self::canonicalize($trace);
        $traceHasContractSource = false;
        foreach ($trace as $traceEntry) {
            if (is_array($traceEntry) && ($traceEntry['source_ref'] ?? null) === $sourceRef && $sourceRef !== null) {
                $traceHasContractSource = true;
                break;
            }
        }
        if ($sourceStatus === 'VERIFIED' && !$traceHasContractSource) $sourceStatus = 'INCOMPLETE';

        return [
            'snapshot_ref' => $snapshotRef,
            'worker_identity' => ['status' => $workerStatus, 'canonical_worker_ref' => $workerRef, 'source_ref' => $workerSource],
            'employment_relation_ref' => $relation,
            'legal_employer' => ['status' => $employerStatus, 'employer_ref' => $employerRef, 'source_ref' => $employerSource],
            'contract_source' => ['verification_status' => $sourceStatus, 'source_kind' => $sourceKind, 'source_ref' => $sourceRef, 'revision_ref' => $sourceRevisionRef],
            'effective_from' => $from,
            'effective_until' => $until,
            'recorded_at_utc' => $recordedAt,
            'revision_no' => $revisionNo,
            'supersedes_snapshot_ref' => self::nullableRef($snapshot['supersedes_snapshot_ref'] ?? null, 'INVALID_SUPERSEDES_REFERENCE'),
            'working_time' => [
                'verification_status' => $workingStatus,
                'shift_type' => $shiftType,
                'daily_contracted_seconds' => $daily,
                'weekly_contracted_seconds' => $weekly,
                'weekly_distribution' => $distribution['days'],
                'rest_pattern' => $restPattern,
            ],
            'source_trace' => $trace,
        ];
    }

    /** @return array{days:list<array<string,mixed>>,status:string,conflict:bool} */
    private static function normalizeDistribution(mixed $rows): array
    {
        if (!is_array($rows)) throw new InvalidArgumentException('INVALID_WEEKLY_DISTRIBUTION');
        $days = [];
        $conflict = false;
        foreach ($rows as $row) {
            if (!is_array($row)) throw new InvalidArgumentException('INVALID_WEEKLY_DISTRIBUTION_DAY');
            $day = $row['iso_weekday'] ?? null;
            if (!is_int($day) || $day < 1 || $day > 7) throw new InvalidArgumentException('INVALID_ISO_WEEKDAY');
            $state = self::enum($row['status'] ?? 'UNKNOWN', ['WORK', 'REST', 'VARIABLE', 'UNKNOWN'], 'INVALID_DISTRIBUTION_DAY_STATUS');
            $seconds = self::nullableSeconds($row['ordinary_seconds'] ?? null, 'INVALID_DISTRIBUTION_SECONDS');
            if ($state === 'REST' && $seconds !== 0) $conflict = true;
            $normalized = ['iso_weekday' => $day, 'status' => $state, 'ordinary_seconds' => $seconds];
            if (isset($days[$day])) {
                if (self::fingerprint($days[$day]) !== self::fingerprint($normalized)) $conflict = true;
                continue;
            }
            $days[$day] = $normalized;
        }
        ksort($days, SORT_NUMERIC);
        $complete = count($days) === 7;
        foreach ($days as $day) {
            if ($day['status'] === 'UNKNOWN' || $day['status'] === 'VARIABLE' || $day['ordinary_seconds'] === null) $complete = false;
        }
        if (!$complete && !$conflict) $status = 'INCOMPLETE';
        elseif ($conflict) $status = 'CONFLICTED';
        else $status = 'VERIFIED';
        return ['days' => array_values($days), 'status' => $status, 'conflict' => $conflict];
    }

    /** @return array<string,mixed> */
    private static function normalizeRestPattern(mixed $pattern): array
    {
        if (!is_array($pattern)) throw new InvalidArgumentException('INVALID_REST_PATTERN');
        $status = self::enum($pattern['status'] ?? 'UNKNOWN', ['EXPLICIT', 'VARIABLE', 'UNKNOWN'], 'INVALID_REST_PATTERN_STATUS');
        $source = self::nullableRef($pattern['source_ref'] ?? null, 'INVALID_REST_PATTERN_SOURCE');
        if ($status === 'EXPLICIT' && $source === null) return ['status' => 'UNKNOWN', 'source_ref' => null];
        return ['status' => $status, 'source_ref' => $source];
    }

    /** @return list<array<string,mixed>> */
    private static function findOverlaps(array $snapshots): array
    {
        $byRelation = [];
        foreach ($snapshots as $snapshot) $byRelation[$snapshot['employment_relation_ref'] ?? ''][] = $snapshot;
        $overlaps = [];
        foreach ($byRelation as $relation => $items) {
            usort($items, static fn(array $a, array $b): int => [$a['effective_from'], $a['effective_until'] ?? '9999-12-31', $a['snapshot_ref']] <=> [$b['effective_from'], $b['effective_until'] ?? '9999-12-31', $b['snapshot_ref']]);
            for ($i = 0; $i < count($items); $i++) {
                for ($j = $i + 1; $j < count($items); $j++) {
                    if (self::intervalsOverlap($items[$i], $items[$j])) {
                        $overlaps[] = [
                            'employment_relation_ref' => $relation === '' ? null : $relation,
                            'first_snapshot_ref' => $items[$i]['snapshot_ref'],
                            'second_snapshot_ref' => $items[$j]['snapshot_ref'],
                            'overlap_from' => max($items[$i]['effective_from'], $items[$j]['effective_from']),
                            'overlap_until' => self::minEnd($items[$i]['effective_until'], $items[$j]['effective_until']),
                        ];
                    }
                }
            }
        }
        return $overlaps;
    }

    private static function intervalsOverlap(array $a, array $b): bool
    {
        $aEnd = $a['effective_until'] ?? '9999-12-31';
        $bEnd = $b['effective_until'] ?? '9999-12-31';
        return $a['effective_from'] < $bEnd && $b['effective_from'] < $aEnd;
    }

    private static function minEnd(?string $a, ?string $b): ?string
    {
        if ($a === null) return $b;
        if ($b === null) return $a;
        return min($a, $b);
    }

    private static function covers(array $snapshot, string $date): bool
    {
        return $snapshot['effective_from'] <= $date && ($snapshot['effective_until'] === null || $date < $snapshot['effective_until']);
    }

    private static function resultStatus(array $snapshot): string
    {
        $statuses = [
            $snapshot['worker_identity']['status'],
            $snapshot['contract_source']['verification_status'],
            $snapshot['working_time']['verification_status'],
        ];
        if ($snapshot['legal_employer']['status'] === 'CONFLICTED' || in_array('CONFLICTED', $statuses, true)) return 'CONFLICTED';
        if (in_array('UNKNOWN', $statuses, true)) return 'UNKNOWN';
        if (in_array('INCOMPLETE', $statuses, true)) return 'PARTIAL';
        return 'VERIFIED';
    }

    private static function resultReason(array $snapshot, string $status, ?string $asKnownAtUtc): string
    {
        if ($status === 'CONFLICTED') return 'SOURCE_OR_WORKING_TIME_CONFLICT';
        if ($snapshot['worker_identity']['canonical_worker_ref'] === null) return 'CANONICAL_WORKER_IDENTITY_UNKNOWN';
        if ($snapshot['employment_relation_ref'] === null) return 'EMPLOYMENT_RELATION_UNKNOWN';
        if ($snapshot['contract_source']['verification_status'] !== 'VERIFIED') return 'CONTRACT_SOURCE_NOT_VERIFIED';
        if ($snapshot['working_time']['verification_status'] !== 'VERIFIED') return 'WORKING_TIME_NOT_COMPLETE_OR_VERIFIED';
        if ($snapshot['recorded_at_utc'] === null) return 'RECORDED_TIME_UNKNOWN';
        if ($asKnownAtUtc !== null && $snapshot['recorded_at_utc'] > $asKnownAtUtc) return 'NOT_KNOWN_AT_CUTOFF';
        return 'VERIFIED_SNAPSHOT';
    }

    /** @return list<array<string,mixed>> */
    private static function overlapsFor(array $items): array
    {
        $overlaps = [];
        for ($i = 0; $i < count($items); $i++) for ($j = $i + 1; $j < count($items); $j++) {
            if (self::intervalsOverlap($items[$i], $items[$j])) $overlaps[] = [
                'first_snapshot_ref' => $items[$i]['snapshot_ref'],
                'second_snapshot_ref' => $items[$j]['snapshot_ref'],
                'overlap_from' => max($items[$i]['effective_from'], $items[$j]['effective_from']),
                'overlap_until' => self::minEnd($items[$i]['effective_until'], $items[$j]['effective_until']),
            ];
        }
        return $overlaps;
    }

    /** @return array<string,mixed> */
    private static function historySnapshot(array $snapshot): array
    {
        return $snapshot;
    }

    private static function assertNoSensitiveFields(array $value): void
    {
        $forbidden = ['salary', 'wage', 'payroll', 'curp', 'biometric', 'template', 'pin', 'password', 'secret'];
        foreach ($value as $key => $item) {
            $normalized = strtolower((string)$key);
            foreach ($forbidden as $word) if (str_contains($normalized, $word)) throw new InvalidArgumentException('SENSITIVE_FIELD_NOT_ALLOWED');
            if (is_array($item)) self::assertNoSensitiveFields($item);
        }
    }

    private static function requiredRef(string $value, string $error): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 200) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function nullableRef(mixed $value, string $error): ?string
    {
        if ($value === null) return null;
        if (!is_string($value)) throw new InvalidArgumentException($error);
        $value = trim($value);
        if ($value === '') return null;
        if (strlen($value) > 200) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function nullableSeconds(mixed $value, string $error): ?int
    {
        if ($value === null) return null;
        if (!is_int($value) || $value < 0) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function enum(mixed $value, array $allowed, string $error): string
    {
        if (!is_string($value)) throw new InvalidArgumentException($error);
        $normalized = strtoupper(trim($value));
        if (!in_array($normalized, $allowed, true)) throw new InvalidArgumentException($error);
        return $normalized;
    }

    private static function date(string $value, string $error): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException($error);
        return $value;
    }

    private static function utc(string $value, string $error): string
    {
        try { $date = new DateTimeImmutable($value); } catch (\Throwable) { throw new InvalidArgumentException($error); }
        if (!preg_match('/(?:Z|\+00:00)\z/', $value)) throw new InvalidArgumentException($error);
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) if (is_array($item)) $value[$key] = self::canonicalize($item);
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        elseif ($value !== [] && count(array_filter($value, 'is_array')) === count($value)) {
            usort($value, static fn(array $a, array $b): int => strcmp(self::fingerprint($a), self::fingerprint($b)));
        }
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

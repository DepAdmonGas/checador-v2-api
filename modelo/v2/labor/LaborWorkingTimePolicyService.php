<?php

declare(strict_types=1);

namespace modelo\v2\labor;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/** Pure, read-only rules for the Mexican 2026–2030 working-time transition. */
final class LaborWorkingTimePolicyService
{
    public const POLICY_VERSION = 'jl01-mx-lft-2026-2030-v1.0';
    public const EVIDENCE_CONFIRMED = 'CONFIRMED';
    public const EVIDENCE_PROVISIONAL = 'PROVISIONAL';

    private const YEARS = [
        2026 => ['ordinary' => 48, 'article66' => 9],
        2027 => ['ordinary' => 46, 'article66' => 9],
        2028 => ['ordinary' => 44, 'article66' => 10],
        2029 => ['ordinary' => 42, 'article66' => 11],
        2030 => ['ordinary' => 40, 'article66' => 12],
    ];
    private const HOUR = 3600;
    private const DAY_MAX = 8 * self::HOUR;
    private const NIGHT_MAX = 7 * self::HOUR;
    private const MIXED_MAX = 7 * self::HOUR + 1800;
    private const NIGHT_MIXED_THRESHOLD = 12600;

    /** @return array<string, mixed> */
    public static function policyForDate(string $effectiveDate): array
    {
        $date = self::parseDate($effectiveDate);
        $year = (int)$date->format('Y');
        if (!isset(self::YEARS[$year])) {
            throw new InvalidArgumentException('UNSUPPORTED_EFFECTIVE_DATE');
        }

        $source = self::YEARS[$year];
        $rules = [
            'policy_version' => self::POLICY_VERSION,
            'effective_from_local_date' => $year . '-01-01',
            'effective_through_local_date' => $year . '-12-31',
            'effective_date' => $effectiveDate,
            'year' => $year,
            'ordinary_weekly_max_seconds' => $source['ordinary'] * self::HOUR,
            'article66_extraordinary_weekly_max_seconds' => $source['article66'] * self::HOUR,
            'daily_max_seconds' => ['DAY' => self::DAY_MAX, 'NIGHT' => self::NIGHT_MAX, 'MIXED' => self::MIXED_MAX],
            'article66_max_extraordinary_daily_seconds' => 4 * self::HOUR,
            'article66_max_extraordinary_days_per_week' => 4,
            'article68_additional_extraordinary_weekly_max_seconds' => 4 * self::HOUR,
            'ordinary_plus_extraordinary_daily_max_seconds' => 12 * self::HOUR,
            'extraordinary_minimum_age_years' => 18,
            'break_minimum_seconds' => 1800,
            'break_counts_as_work_when_worker_cannot_leave' => true,
            'minimum_paid_weekly_rest_after_work_days' => 6,
            'weekly_rest_is_paid' => true,
            'sunday_premium_above_ordinary_percent' => 25,
            'mandatory_rest_day_rule_reference' => 'LFT_ARTICLE_74',
            'ordinary_extraordinary_premium_above_ordinary_percent' => 100,
            'article68_excess_premium_above_ordinary_percent' => 200,
            'calculates_payable_time' => false,
        ];
        $rules['rule_fingerprint_sha256'] = self::fingerprint($rules);
        return $rules;
    }

    /**
     * Compare explicitly supplied worked seconds. Authorization is not an input:
     * it cannot suppress time evidenced as worked. No payroll result is produced.
     * @return array<string, mixed>
     */
    public static function evaluateDailyWorkedSeconds(
        int $workedSeconds,
        string $shiftCategory,
        ?int $contractualDailyLimitSeconds = null,
        string $evidenceState = self::EVIDENCE_CONFIRMED
    ): array {
        self::assertSeconds($workedSeconds, 'INVALID_WORKED_SECONDS');
        self::assertEvidence($evidenceState);
        $category = strtoupper(trim($shiftCategory));
        $statutory = self::dailyMaximumForCategory($category);
        if ($contractualDailyLimitSeconds !== null) {
            self::assertPositiveLimit($contractualDailyLimitSeconds, 'INVALID_CONTRACTUAL_LIMIT');
        }
        $limit = $contractualDailyLimitSeconds === null
            ? $statutory
            : min($statutory, $contractualDailyLimitSeconds);
        $excess = max(0, $workedSeconds - $limit);

        return [
            'state' => $evidenceState === self::EVIDENCE_PROVISIONAL ? 'PROVISIONAL' : 'EVALUATED',
            'evidence_state' => $evidenceState,
            'shift_category' => $category,
            'worked_seconds' => $workedSeconds,
            'statutory_daily_max_seconds' => $statutory,
            'contractual_daily_limit_seconds' => $contractualDailyLimitSeconds,
            'comparison_limit_seconds' => $limit,
            'candidate_excess_seconds' => $excess,
            'comparison' => $evidenceState === self::EVIDENCE_PROVISIONAL
                ? 'CANDIDATE_ONLY'
                : ($excess === 0 ? 'WITHIN_LIMIT' : 'EXCEEDS_LIMIT'),
            'legal_compliance' => null,
            'payable_seconds' => null,
        ];
    }

    /**
     * The caller supplies the workweek anchor. Cross-year weeks have no chosen
     * annual cap; they return pending rather than a compliance conclusion.
     * @return array<string, mixed>
     */
    public static function evaluateWeeklyOrdinarySeconds(
        string $workweekStartLocalDate,
        int $workedSeconds,
        ?int $contractualWeeklyLimitSeconds = null,
        string $evidenceState = self::EVIDENCE_CONFIRMED
    ): array {
        self::assertSeconds($workedSeconds, 'INVALID_WORKED_SECONDS');
        self::assertEvidence($evidenceState);
        if ($contractualWeeklyLimitSeconds !== null) {
            self::assertPositiveLimit($contractualWeeklyLimitSeconds, 'INVALID_CONTRACTUAL_LIMIT');
        }

        $start = self::parseDate($workweekStartLocalDate);
        $startYear = (int)$start->format('Y');
        if (!isset(self::YEARS[$startYear])) {
            throw new InvalidArgumentException('UNSUPPORTED_EFFECTIVE_DATE');
        }
        $end = $start->modify('+6 days');
        $endYear = (int)$end->format('Y');

        if ($endYear !== $startYear) {
            $segments = [];
            for ($year = $startYear; $year <= $endYear; $year++) {
                $from = $year === $startYear ? $start : self::parseDate(sprintf('%04d-01-01', $year));
                $through = $year === $endYear ? $end : self::parseDate(sprintf('%04d-12-31', $year));
                $source = self::YEARS[$year] ?? null;
                $segments[] = [
                    'year' => $year,
                    'from_local_date' => $from->format('Y-m-d'),
                    'through_local_date' => $through->format('Y-m-d'),
                    'ordinary_weekly_max_seconds' => $source === null ? null : $source['ordinary'] * self::HOUR,
                    'rule_available' => $source !== null,
                ];
            }
            return [
                'state' => 'PENDING_LEGAL_POLICY',
                'reason' => $endYear > max(array_keys(self::YEARS))
                    ? 'WEEK_CROSSES_EFFECTIVE_DATE_AND_POLICY_RANGE'
                    : 'WEEK_CROSSES_EFFECTIVE_DATE',
                'workweek_start_local_date' => $start->format('Y-m-d'),
                'workweek_end_local_date_inclusive' => $end->format('Y-m-d'),
                'worked_seconds' => $workedSeconds,
                'evidence_state' => $evidenceState,
                'rule_segments' => $segments,
                'statutory_weekly_max_seconds' => null,
                'comparison_limit_seconds' => null,
                'candidate_excess_seconds' => null,
                'comparison' => 'PENDING_LEGAL_POLICY',
                'legal_compliance' => null,
                'payable_seconds' => null,
            ];
        }

        $policy = self::policyForDate($workweekStartLocalDate);
        $statutory = $policy['ordinary_weekly_max_seconds'];
        $limit = $contractualWeeklyLimitSeconds === null ? $statutory : min($statutory, $contractualWeeklyLimitSeconds);
        $excess = max(0, $workedSeconds - $limit);
        return [
            'state' => $evidenceState === self::EVIDENCE_PROVISIONAL ? 'PROVISIONAL' : 'EVALUATED',
            'workweek_start_local_date' => $start->format('Y-m-d'),
            'workweek_end_local_date_inclusive' => $end->format('Y-m-d'),
            'worked_seconds' => $workedSeconds,
            'evidence_state' => $evidenceState,
            'policy_version' => $policy['policy_version'],
            'rule_fingerprint_sha256' => $policy['rule_fingerprint_sha256'],
            'statutory_weekly_max_seconds' => $statutory,
            'contractual_weekly_limit_seconds' => $contractualWeeklyLimitSeconds,
            'comparison_limit_seconds' => $limit,
            'candidate_excess_seconds' => $excess,
            'comparison' => $evidenceState === self::EVIDENCE_PROVISIONAL
                ? 'CANDIDATE_ONLY'
                : ($excess === 0 ? 'WITHIN_LIMIT' : 'EXCEEDS_LIMIT'),
            'legal_compliance' => null,
            'payable_seconds' => null,
        ];
    }

    /**
     * Split an elapsed UTC span into local day/night clock bands. This is not
     * evidence that the entire elapsed span was actually worked.
     * @return array<string, mixed>
     */
    public static function classifyElapsedInterval(string $startUtc, string $endUtc, string $timezoneId): array
    {
        $start = self::parseUtcInstant($startUtc);
        $end = self::parseUtcInstant($endUtc);
        if ($end <= $start) {
            throw new InvalidArgumentException('INVALID_INTERVAL');
        }
        try {
            $timezone = new DateTimeZone($timezoneId);
        } catch (\Throwable) {
            throw new InvalidArgumentException('INVALID_TIMEZONE');
        }

        $firstDay = $start->setTimezone($timezone)->setTime(0, 0, 0);
        $lastDay = $end->setTimezone($timezone)->setTime(0, 0, 0);
        $startTs = $start->getTimestamp();
        $endTs = $end->getTimestamp();
        $daySeconds = 0;
        $nightSeconds = 0;
        for ($day = $firstDay; $day <= $lastDay; $day = $day->modify('+1 day')) {
            $midnight = $day->setTime(0, 0, 0);
            $sixAm = $day->setTime(6, 0, 0);
            $eightPm = $day->setTime(20, 0, 0);
            $nextMidnight = $day->modify('+1 day')->setTime(0, 0, 0);
            $nightSeconds += self::overlap($startTs, $endTs, $midnight->getTimestamp(), $sixAm->getTimestamp());
            $daySeconds += self::overlap($startTs, $endTs, $sixAm->getTimestamp(), $eightPm->getTimestamp());
            $nightSeconds += self::overlap($startTs, $endTs, $eightPm->getTimestamp(), $nextMidnight->getTimestamp());
        }

        if ($nightSeconds === 0) {
            $category = 'DAY';
        } elseif ($daySeconds === 0 || $nightSeconds >= self::NIGHT_MIXED_THRESHOLD) {
            $category = 'NIGHT';
        } else {
            $category = 'MIXED';
        }
        return [
            'interval_kind' => 'ELAPSED_SPAN_NOT_WORKED_EVIDENCE',
            'timezone_id' => $timezone->getName(),
            'span_seconds' => $endTs - $startTs,
            'day_band_seconds' => $daySeconds,
            'night_band_seconds' => $nightSeconds,
            'shift_category' => $category,
            'daily_max_seconds' => self::dailyMaximumForCategory($category),
        ];
    }

    public static function dailyMaximumForCategory(string $shiftCategory): int
    {
        return match (strtoupper(trim($shiftCategory))) {
            'DAY' => self::DAY_MAX,
            'NIGHT' => self::NIGHT_MAX,
            'MIXED' => self::MIXED_MAX,
            default => throw new InvalidArgumentException('INVALID_SHIFT_CATEGORY'),
        };
    }

    /** @param array<string, mixed> $rules */
    private static function fingerprint(array $rules): string
    {
        try {
            return hash('sha256', json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('POLICY_FINGERPRINT_FAILED', 0, $exception);
        }
    }

    private static function parseDate(string $date): DateTimeImmutable
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)) {
            throw new InvalidArgumentException('INVALID_DATE');
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('INVALID_DATE');
        }
        return $parsed;
    }

    private static function parseUtcInstant(string $value): DateTimeImmutable
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value)) {
            throw new InvalidArgumentException('INVALID_UTC_INSTANT');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new InvalidArgumentException('INVALID_UTC_INSTANT');
        }
        return $date;
    }

    private static function assertSeconds(int $seconds, string $error): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException($error);
        }
    }

    private static function assertEvidence(string $state): void
    {
        if (!in_array($state, [self::EVIDENCE_CONFIRMED, self::EVIDENCE_PROVISIONAL], true)) {
            throw new InvalidArgumentException('INVALID_EVIDENCE_STATE');
        }
    }

    private static function overlap(int $start, int $end, int $bandStart, int $bandEnd): int
    {
        return max(0, min($end, $bandEnd) - max($start, $bandStart));
    }

    private static function assertPositiveLimit(int $seconds, string $error): void
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException($error);
        }
    }
}

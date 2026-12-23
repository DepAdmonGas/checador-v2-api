<?php
declare(strict_types=1);

final class JourneyBatchPreflightBlocked extends RuntimeException
{
    public function __construct(public readonly array $diagnostic)
    {
        parent::__construct('BATCH_PREFLIGHT_BLOCKED');
    }
}

/** A future J1 window is deferred work, not an execution failure. */
final class JourneyBatchWindowNotOpen extends RuntimeException
{
    public function __construct(public readonly array $diagnostic)
    {
        parent::__construct('J1_WINDOW_NOT_OPEN');
    }
}

/** Bounded, repeating reconciliation of scheduled journey identities. No domain writes here. */
final class JourneyBatchProcessor
{
    public const FLOOR = '2026-01-01'; // ScheduleResolutionService historical boundary.

    /** Exact M06/M11 and automatic-lateness codes safe to expose in diagnostics. */
    private const M11_LATENESS_DIAGNOSTIC_CODES = [
        'ACTIVE_INCIDENCE_QUERY_FAILED' => 'TECHNICAL_TRANSIENT',
        'ACTIVE_INCIDENCE_QUERY_UNAVAILABLE' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_APPLICATION_INSERT_FAILED' => 'UNCLASSIFIED',
        'INCIDENCE_APPLICATION_INSERT_READBACK_FAILED' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_APPLICATION_READBACK_FAILED' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_APPLICATION_READBACK_MISMATCH' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_APPLICATION_READ_FAILED' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_APPLICATION_SHIFT_CONTEXT_INVALID' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_APPLICATION_SHIFT_INVALID' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_APPLICATION_SHIFT_QUERY_FAILED' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_APPLICATION_SHIFT_QUERY_UNAVAILABLE' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_APPLICATION_STATUS_NOT_APPLIED' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_APPLICATION_WORK_DATE_MISMATCH' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_APPLICATION_WRITE_UNAVAILABLE' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_AUTHORIZATION_CAPABILITY_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_AUTHORIZATION_EVIDENCE_HASH_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_AUTHORIZATION_EVIDENCE_REQUIRED' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_AUTHORIZATION_GRANT_SNAPSHOT_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_AUTHORIZATION_RULES_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_CANONICAL_LOCALITY_MISMATCH' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_CURRENT_REVISION_OR_SCOPE_INVALID' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_DIRECTION_SEPARATION_REQUIRED' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_DIRECT_ACTIVATION_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_POLICY_LOOKUP_FAILED' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_POLICY_LOOKUP_UNAVAILABLE' => 'TECHNICAL_TRANSIENT',
        'INCIDENCE_POLICY_NOT_EFFECTIVE_FOR_SCOPE' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_POLICY_PROVENANCE_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_POLICY_PROVENANCE_REQUIRED' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_REQUEST_PROVENANCE_INVALID' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'INCIDENCE_SCOPE_CANNOT_BE_RESOLVED' => 'DETERMINISTIC_CONFLICT',
        'INCIDENCE_WORKPLACE_SCOPE_INVALID' => 'DETERMINISTIC_CONFLICT',
        'LATENESS_ADMIN_CONTEXT_STALE' => 'ADMINISTRATIVE_REVIEW_REQUIRED',
        'LATENESS_CALCULATION_INVALID' => 'DETERMINISTIC_CONFLICT',
        'LATENESS_CALCULATION_NOT_CURRENT' => 'DETERMINISTIC_CONFLICT',
        'LATENESS_CLI_REQUIRED' => 'UNCLASSIFIED',
        'LATENESS_PAIRING_UNAVAILABLE' => 'TECHNICAL_TRANSIENT',
        'LATENESS_PROVENANCE_INVALID' => 'DETERMINISTIC_CONFLICT',
        'LATENESS_READBACK_MISMATCH' => 'DETERMINISTIC_CONFLICT',
        'LATENESS_SCOPE_INVALID' => 'DETERMINISTIC_CONFLICT',
        'M06_AUTHORIZATION_ACTIVATION_INVALID' => 'DETERMINISTIC_CONFLICT',
        'M06_AUTHORIZATION_ACTIVATION_UNAVAILABLE' => 'TECHNICAL_TRANSIENT',
        'M06_AUTHORIZATION_SCHEMA_INCOMPLETE' => 'UNCLASSIFIED',
    ];

    public static function dateValid(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value)) return false;
        [$y,$m,$d]=array_map('intval',explode('-',$value));
        return checkdate($m,$d,$y) && $value >= self::FLOOR;
    }

    /** A cycle freezes its station/date bounds; new or changed facts are revisited in subsequent cycles. */
    public static function start(array $bounds): array
    {
        if (!$bounds) return ['bounds'=>[], 'date'=>null, 'index'=>0, 'worker'=>0];
        return ['bounds'=>array_values($bounds), 'date'=>max(array_column($bounds,'to')), 'index'=>0, 'worker'=>0];
    }

    /** fetch(station,date,afterWorker,limit) returns strictly ascending distinct worker IDs. */
    public static function page(array $cursor, callable $fetch, int $limit=100, int $maxPartitions=64): array
    {
        if ($limit<1 || $maxPartitions<1) throw new InvalidArgumentException('BATCH_INVALID_LIMIT');
        $bounds=$cursor['bounds']; $items=[]; $partitions=0;
        if (!$bounds) return ['items'=>[], 'next'=>null];
        $floor=min(array_column($bounds,'from'));
        while ($cursor['date'] >= $floor && count($items)<$limit && $partitions<$maxPartitions) {
            $b=$bounds[$cursor['index']]; $date=$cursor['date']; $partitions++;
            if ($date >= $b['from'] && $date <= $b['to']) {
                $remaining=$limit-count($items);
                $ids=$fetch($b['station'],$date,$cursor['worker'],$remaining+1);
                if (!is_array($ids) || count($ids)>$remaining+1) throw new RuntimeException('BATCH_INVALID_DISCOVERY_PAGE');
                $last=$cursor['worker'];
                foreach ($ids as $id) {
                    if (!is_int($id) || $id<=$last) throw new RuntimeException('BATCH_INVALID_DISCOVERY_ORDER');
                    $last=$id;
                }
                foreach (array_slice($ids,0,$remaining) as $id) {
                    $items[]=['worker'=>$id,'station'=>$b['station'],'date'=>$date];
                    $cursor['worker']=$id;
                }
                if (count($ids)>$remaining) break;
            }
            $cursor['worker']=0;
            if (++$cursor['index']===count($bounds)) {
                $cursor['index']=0;
                $cursor['date']=(new DateTimeImmutable($date,new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
            }
        }
        return ['items'=>$items,'next'=>$cursor['date']<$floor?null:$cursor];
    }

    /** A failed item is reported and revisited by the next full cycle, not skipped permanently. */
    public static function process(array $items, callable $evaluate): array
    {
        $results=[];
        foreach ($items as $scope) {
            try {
                $result=$evaluate($scope);
                if (!is_array($result) || !isset($result['status'])) throw new RuntimeException('BATCH_INVALID_RESULT');
            } catch (JourneyBatchWindowNotOpen $e) {
                $result=['status'=>'WAITING_WINDOW','reason'=>'J1_WINDOW_NOT_OPEN','preflight'=>$e->diagnostic];
            } catch (Throwable $e) {
                $windowWait=self::windowWaitCause($e);
                if ($windowWait!==null) {
                    $result=['status'=>'WAITING_WINDOW','reason'=>'J1_WINDOW_NOT_OPEN','stage'=>'batch_preflight','preflight'=>$windowWait->diagnostic];
                } else {
                    // Return only bounded domain codes, never SQL text or credentials.
                    $code=$e->getMessage();
                    $safe=preg_match('/\A(?:J1_[A-Z0-9_]+|JOURNEY_EXECUTION_[A-Z0-9_]+|BATCH_[A-Z0-9_]+|REMOTE_SOURCE_[A-Z0-9_]+|WORKPLACE_TIMEZONE_UNRESOLVED)\z/D',$code);
                    $result=['status'=>'RETRY_NEXT_CYCLE','reason'=>$safe?$code:'EVALUATION_UNAVAILABLE'];
                    $result['diagnostic'] = self::failureDiagnostic($e, $scope);
                    if (isset($result['diagnostic']['preflight'])) $result['preflight'] = $result['diagnostic']['preflight'];
                }
            }
            $results[]=['scope'=>$scope]+$result;
        }
        return $results;
    }

    public static function decision(array $preview): array
    {
        $p=$preview['plan']??null;
        if (!$p) return ['status'=>'BLOCKED','reason'=>$preview['reason']??'LEGACY_INPUT_CHANGES_NOT_VERIFIED','blockers'=>[($preview['reason']??null)==='J1_V11_NON_SCHEDULED_NOT_VERIFIED'?'J1_V11_NON_SCHEDULED_NOT_VERIFIED':'LEGACY_INPUT_CHANGES_NOT_VERIFIED']];
        if (($p['eligible_for_writer']??false)!==true) return ['status'=>'BLOCKED','reason'=>$p['reason']??'BLOCKED','blockers'=>$p['blockers']??[]];
        if (($p['reason']??null)==='UP_TO_DATE') return ['status'=>'UP_TO_DATE','fingerprint'=>$p['fingerprint']];
        if (!in_array($p['reason']??null,['P1_MISSING','P1_INPUTS_CHANGED','P2_MISSING_OR_STALE'],true)) return ['status'=>'BLOCKED','reason'=>'UNKNOWN_PLAN_REASON'];
        return ['status'=>'READY','reason'=>$p['reason'],'fingerprint'=>$p['fingerprint']];
    }

    /** Keep the existing batch process exit contract: 2 signals retry or an
     * execution-mode blocker; a normal unopened-window wait is neither. */
    public static function exitCode(array $results, bool $execute, ?int $blockedInCycle = null): int
    {
        $blocked=count(array_filter($results,static fn($r)=>is_array($r)&&in_array($r['status']??null,['BLOCKED','RETRY_NEXT_CYCLE'],true)));
        $retry=count(array_filter($results,static fn($r)=>is_array($r)&&($r['status']??null)==='RETRY_NEXT_CYCLE'));
        return $retry>0 || ($execute&&($blockedInCycle??$blocked)>0) ? 2 : 0;
    }

    private static function windowWaitCause(Throwable $exception): ?JourneyBatchWindowNotOpen
    {
        $cursor=$exception;
        for ($depth=0;$cursor!==null&&$depth<8;$depth++,$cursor=$cursor->getPrevious()) {
            if ($cursor instanceof JourneyBatchWindowNotOpen) return $cursor;
        }
        return null;
    }

    private static function diagnosticCode(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Z][A-Z0-9_]{0,95}\z/D', $value) === 1;
    }

    private static function safeFailureDomainCode(mixed $value): ?string
    {
        if (!self::diagnosticCode($value)) return null;
        if (array_key_exists($value, self::M11_LATENESS_DIAGNOSTIC_CODES)) return $value;
        foreach ([
            'ADMIN_', 'ATTENDANCE_', 'AUTH_', 'BATCH_', 'CONFIG_', 'COVERAGE_', 'DATABASE_', 'DEPLOYMENT_',
            'DAY_OFF_', 'DEVICE_', 'EFFECTIVE_', 'EXECUTION_', 'INPUT_', 'INVALID_',
            'J1_', 'J2_', 'JOURNEY_', 'LEVEL2_', 'MARIADB_', 'MODE_', 'MYSQL_', 'P1_', 'P2_',
            'POLICY_', 'POSIX_', 'PREPROD_', 'PRODUCTION_', 'PROCESSOR_', 'PUNCH_', 'REMOTE_SOURCE_', 'SCHEDULE_', 'SERVICE_',
            'SHIFT_', 'STATION_', 'TEMPORARY_', 'UNKNOWN_', 'UNRESOLVED_', 'UTC_', 'WORKER_',
            'WORKPLACE_',
        ] as $prefix) {
            if (str_starts_with($value, $prefix)) return $value;
        }
        return null;
    }

    private static function failureClass(?string $domainCode): string
    {
        if (is_string($domainCode) && (str_starts_with($domainCode,'PRODUCTION_') || str_starts_with($domainCode,'PREPROD_') || str_starts_with($domainCode,'DEPLOYMENT_'))) return 'CONFIGURATION';
        return $domainCode !== null
            ? (self::M11_LATENESS_DIAGNOSTIC_CODES[$domainCode] ?? 'UNCLASSIFIED')
            : 'UNCLASSIFIED';
    }

    /** Bounded exception facts for the existing JSON batch log; never emits messages or SQL. */
    public static function failureDiagnostic(Throwable $exception, array $scope, ?string $fallbackStage = null): array
    {
        $stage = is_string($fallbackStage) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $fallbackStage)
            ? $fallbackStage : 'batch_evaluation';
        if (preg_match('/\AJOURNEY_EXECUTION_([A-Z0-9_]+)\z/D', $exception->getMessage(), $match)) {
            $stage = strtolower($match[1]);
        }

        $preflight = null;
        $sqlState = null;
        $mariaDbErrno = null;
        $causes = [];
        for ($cause = $exception, $depth = 0; $cause !== null && $depth < 8; $cause = $cause->getPrevious(), $depth++) {
            $message = $cause->getMessage();
            $code = self::safeFailureDomainCode($message);
            $state = null;
            $errno = null;
            if ($cause instanceof mysqli_sql_exception) {
                $candidateState = $cause->getSqlState();
                $state = is_string($candidateState) && preg_match('/\A[A-Z0-9]{5}\z/D', $candidateState) ? $candidateState : null;
                $candidateErrno = $cause->getCode();
                $errno = is_numeric($candidateErrno) ? (int)$candidateErrno : null;
                $sqlState ??= $state;
                $mariaDbErrno ??= $errno;
            }
            if ($cause instanceof JourneyBatchPreflightBlocked) {
                $reason = $cause->diagnostic['reason'] ?? null;
                $blockers = array_values(array_filter(
                    (array)($cause->diagnostic['blockers'] ?? []),
                    static fn(mixed $value): bool => self::safeFailureDomainCode($value) !== null
                ));
                $preflight = [
                    'reason' => $reason === 'BLOCKED' ? 'BLOCKED' : (self::safeFailureDomainCode($reason) ?? 'UNKNOWN_PLAN_REASON'),
                    'blockers' => $blockers,
                ];
            }
            $causes[] = ['exception_class' => get_class($cause), 'domain_code' => $code, 'sqlstate' => $state, 'mariadb_errno' => $errno];
        }

        $domainCode = $preflight['reason'] ?? null;
        if ($domainCode === null) {
            foreach (array_reverse($causes) as $cause) {
                $candidate = $cause['domain_code'];
                if ($candidate !== null && !str_starts_with($candidate, 'JOURNEY_EXECUTION_') && $candidate !== 'BATCH_PREFLIGHT_BLOCKED') {
                    $domainCode = $candidate;
                    break;
                }
            }
        }
        if ($domainCode === null) $domainCode = $mariaDbErrno !== null ? 'DATABASE_EXCEPTION' : 'UNCLASSIFIED_EXCEPTION';

        $diagnostic = [
            'worker' => filter_var($scope['worker'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
            'station' => filter_var($scope['station'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
            'date' => is_string($scope['date'] ?? null) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $scope['date']) ? $scope['date'] : null,
            'stage' => $stage,
            'exception_class' => $causes ? $causes[count($causes) - 1]['exception_class'] : get_class($exception),
            'domain_code' => $domainCode,
            'failure_class' => self::failureClass($domainCode),
            'sqlstate' => $sqlState,
            'mariadb_errno' => $mariaDbErrno,
            'exception_chain' => $causes,
        ];
        if ($preflight !== null) $diagnostic['preflight'] = $preflight;
        return $diagnostic;
    }

    /** Called while the shared worker lock is held, before any Level 2 or J1 write. */
    public static function requireExecutablePreview(array $preview): array
    {
        $decision = self::decision($preview);
        if (!in_array($decision['status'], ['READY', 'UP_TO_DATE'], true)) {
            $rawBlockers = $decision['blockers'] ?? null;
            $codes = array_filter((array)($decision['blockers'] ?? []), self::diagnosticCode(...));
            if ($rawBlockers === ['J1_WINDOW_NOT_OPEN']) {
                throw new JourneyBatchWindowNotOpen([
                    'reason'=>'J1_WINDOW_NOT_OPEN',
                    'blockers'=>['J1_WINDOW_NOT_OPEN'],
                ]);
            }
            throw new JourneyBatchPreflightBlocked([
                'reason' => self::diagnosticCode($decision['reason'] ?? null) ? $decision['reason'] : 'UNKNOWN_PLAN_REASON',
                'blockers' => array_values($codes),
            ]);
        }
        return $decision;
    }

    /** Return the complete scheduled journey window in strict UTC. Split and
     * overnight segments use their persisted/resolved UTC boundaries. */
    public static function level2Window(array $segments): array
    {
        if ($segments === []) throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
        $starts=[]; $ends=[];
        foreach ($segments as $segment) {
            $from=$segment['scheduled_start_utc']??null; $to=$segment['scheduled_end_utc']??null;
            if (!is_string($from)||!is_string($to)) throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
            $a=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$from,new DateTimeZone('UTC'));
            $b=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$to,new DateTimeZone('UTC'));
            if (!$a||!$b||$a->format('Y-m-d H:i:s')!==$from||$b->format('Y-m-d H:i:s')!==$to||$b<=$a) throw new RuntimeException('BATCH_LEVEL2_WINDOW_UNKNOWN');
            $starts[]=$from; $ends[]=$to;
        }
        sort($starts,SORT_STRING); sort($ends,SORT_STRING);
        return ['from_utc'=>$starts[0],'to_utc'=>$ends[count($ends)-1]];
    }

    /** J1 V1.1 closes and reads Level 2 over the whole scheduled interval plus
     * its four-hour technical attribution margins. Keep batch coverage on that
     * exact established interval so J1 cannot miss a newly evaluated row. */
    public static function level2EvidenceWindow(array $segments): array
    {
        $scheduled=self::level2Window($segments);
        $from=(new DateTimeImmutable($scheduled['from_utc'],new DateTimeZone('UTC')))->modify('-4 hours');
        $to=(new DateTimeImmutable($scheduled['to_utc'],new DateTimeZone('UTC')))->modify('+4 hours');
        return ['from_utc'=>$from->format('Y-m-d H:i:s'),'to_utc'=>$to->format('Y-m-d H:i:s')];
    }

    /** Stored L2 results are reusable only for the same physical station,
     * exact UTC interval, coverage policy and relevant device generations,
     * with no later persisted source evidence. */
    public static function shouldEvaluateLevel2(?array $latest, int $physicalStation, string $fromUtc, string $toUtc, string $policyRef, array $currentGenerations, ?string $latestInputReceivedUtc, string $nowUtc): bool
    {
        if ($latest===null) return true;
        foreach (['VERIFIED','UNKNOWN','INCOMPLETE'] as $valid) {
            if (($latest['window_level2_status']??null)===$valid) { $statusValid=true; break; }
        }
        if (empty($statusValid) || (int)($latest['id_estacion']??0)!==$physicalStation
            || (string)($latest['window_from_utc']??'')>$fromUtc || (string)($latest['window_to_utc']??'')<$toUtc
            || (string)($latest['coverage_policy_ref']??'')!==$policyRef) return true;
        $stored=json_decode((string)($latest['relevant_device_generations_json']??''),true);
        $storedSet=is_array($stored)?self::canonicalGenerationSet($stored):'';
        $currentSet=self::canonicalGenerationSet($currentGenerations);
        if ($storedSet===''||$currentSet===''||$storedSet!==$currentSet) return true;
        $evaluated=(string)($latest['evaluated_at_utc']??'');
        if (!preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?\z/D',$evaluated)) return true;
        if ($latestInputReceivedUtc===null) return false;
        if (strcmp($latestInputReceivedUtc,$evaluated)>0) return true;
        // DATETIME(0) rows can share a second. Re-evaluate an equal-second input
        // once a later cycle proves it arrived at or after the prior evaluation.
        return strcmp($latestInputReceivedUtc,$evaluated)===0 && strcmp($nowUtc,$evaluated)>0;
    }

    public static function level2Status(mixed $evidence): string
    {
        $status=is_array($evidence)?($evidence['window_level2_status']??'UNKNOWN'):'UNKNOWN';
        return in_array($status,['VERIFIED','UNKNOWN','INCOMPLETE'],true)?$status:'UNKNOWN';
    }

    /** An execution may proceed to J1 only after Level 2 produced a persisted
     * decision for the complete journey window. An ephemeral UNKNOWN must not
     * allow an older covering row to be selected by the J1 reader. */
    public static function requirePersistedLevel2(array $result): array
    {
        if (($result['persisted'] ?? false) !== true
            || !is_string($result['evaluation_ref'] ?? null)
            || $result['evaluation_ref'] === ''
            || !in_array($result['window_level2_status'] ?? null, ['VERIFIED','UNKNOWN','INCOMPLETE'], true)) {
            throw new RuntimeException('BATCH_LEVEL2_DECISION_NOT_PERSISTED');
        }
        return $result;
    }

    /** Historical V1.0 keeps its existing path. An open V1.1 window may write
     * only provisional P1/P2; a closed window requires durable Level 2 evidence. */
    public static function validateLevel2BeforeExecution(array $result): array
    {
        if (($result['algorithm_version'] ?? null) === 'V1.0'
            && ($result['skipped'] ?? false) === true
            && ($result['reason'] ?? null) === 'HISTORICAL_POLICY') return $result;
        if (($result['provisional'] ?? false) === true
            && ($result['reason'] ?? null) === 'WINDOW_OPEN'
            && ($result['window_level2_status'] ?? null) === 'UNKNOWN'
            && ($result['persisted'] ?? true) === false) return $result;
        return self::requirePersistedLevel2($result);
    }

    public static function level2WindowClosed(string $toUtc,string $nowUtc): bool
    {
        $to=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$toUtc,new DateTimeZone('UTC'));
        $now=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$nowUtc,new DateTimeZone('UTC'));
        return $to!==false&&$now!==false&&$to->format('Y-m-d H:i:s')===$toUtc&&$now->format('Y-m-d H:i:s')===$nowUtc&&$to<=$now;
    }

    private static function canonicalGenerationSet(array $rows): string
    {
        // Legacy persisted evaluations contain a flat list. They remain
        // readable, but cannot match the new interval-aware representation.
        $isLegacy = array_is_list($rows);
        if ($isLegacy) {
            $generationRows = $rows;
            $scopeIssues = [];
            $transitions = [];
            $assignmentTransitions = [];
            $intervalBasis = null;
        } else {
            if (!isset($rows['generations'],$rows['scope_issues'],$rows['generation_transitions'])
                || ($rows['generation_interval_basis'] ?? null) !== 'API_REGISTRY_OBSERVED_NOT_DEVICE_CAPTURE_BOUNDARY'
                || !is_array($rows['generations']) || !is_array($rows['scope_issues'])
                || !is_array($rows['generation_transitions']) || !is_bool($rows['scope_known'] ?? null)
                || (($rows['scope_known'] ?? false) === true && $rows['scope_issues'] !== [])) return '';
            $generationRows = $rows['generations'];
            $scopeIssues = $rows['scope_issues'];
            $transitions = $rows['generation_transitions'];
            $assignmentTransitions = $rows['assignment_transitions'] ?? [];
            if (!is_array($assignmentTransitions)) return '';
            $intervalBasis = $rows['generation_interval_basis'];
        }
        foreach (array_merge($scopeIssues,$transitions,$assignmentTransitions) as $record) if (!is_array($record)) return '';
        $normalized=[];
        foreach ($generationRows as $row) {
            if (!is_array($row)||!isset($row['id_dispositivo'],$row['device_generation'],$row['estado'])) return '';
            $intervals = $row['responsibility_intervals'] ?? [];
            if (!is_array($intervals)) return '';
            foreach ($intervals as $interval) {
                if (!is_array($interval) || !isset($interval['assignment_id'],$interval['station_id'],$interval['from_utc'],$interval['to_utc'])
                    || !is_bool($interval['to_inclusive'] ?? null)) return '';
            }
            usort($intervals,static fn($a,$b)=>[$a['from_utc'],$a['to_utc'],$a['assignment_id']]<=>[$b['from_utc'],$b['to_utc'],$b['assignment_id']]);
            $normalized[]=[
                'id_dispositivo'=>(int)$row['id_dispositivo'],
                'device_generation'=>(string)$row['device_generation'],
                'estado'=>(string)$row['estado'],
                'registrado_at_utc'=>isset($row['registrado_at_utc'])?(string)$row['registrado_at_utc']:null,
                'cerrado_at_utc'=>isset($row['cerrado_at_utc'])?(string)$row['cerrado_at_utc']:null,
                'responsibility_intervals'=>$intervals
            ];
        }
        usort($normalized,static fn($a,$b)=>[$a['id_dispositivo'],$a['device_generation']]<=>[$b['id_dispositivo'],$b['device_generation']]);
        $canonicalRecords = static function(array $records): array {
            foreach ($records as &$record) {
                ksort($record,SORT_STRING);
                foreach ($record as &$value) if (is_array($value) && array_is_list($value)) sort($value);
                unset($value);
            }
            unset($record);
            usort($records,static fn($a,$b)=>json_encode($a,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)<=>json_encode($b,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
            return $records;
        };
        $scopeIssues=$canonicalRecords($scopeIssues);
        $transitions=$canonicalRecords($transitions);
        $assignmentTransitions=$canonicalRecords($assignmentTransitions);
        return json_encode(['generation_interval_basis'=>$intervalBasis,'generations'=>$normalized,'scope_issues'=>$scopeIssues,'generation_transitions'=>$transitions,'assignment_transitions'=>$assignmentTransitions,'scope_known'=>!$isLegacy ? $rows['scope_known'] : true],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    }
}

/** Private per-mode checkpoint. Lock is held across discovery, evaluation and commit of a page. */
final class JourneyBatchCheckpoint
{
    private $lock;
    private string $file;
    public function __construct(string $dir, string $key)
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D',$key) || !is_dir($dir) || is_link($dir) || fileowner($dir)!==posix_geteuid() || (fileperms($dir)&0022)!==0) throw new RuntimeException('BATCH_STATE_DIRECTORY_DENIED');
        $this->file=$dir.'/journey-batch-'.$key.'.json';
        $path=$this->file.'.lock';
        if (is_link($path) || (file_exists($path) && (!is_file($path) || fileowner($path)!==posix_geteuid() || (fileperms($path)&0077)!==0))) throw new RuntimeException('BATCH_STATE_LOCK_DENIED');
        $old=umask(0077);
        try { $this->lock=fopen($path,'c+b'); } finally { umask($old); }
        if (!$this->lock || !flock($this->lock,LOCK_EX|LOCK_NB)) { if (is_resource($this->lock)) fclose($this->lock); throw new RuntimeException('BATCH_ALREADY_RUNNING'); }
    }
    public function load(): ?array
    {
        if (is_link($this->file)) throw new RuntimeException('BATCH_STATE_DENIED');
        if (!file_exists($this->file)) return null;
        if (!is_file($this->file) || fileowner($this->file)!==posix_geteuid() || (fileperms($this->file)&0077)!==0 || filesize($this->file)>1048576) throw new RuntimeException('BATCH_STATE_DENIED');
        $state=json_decode((string)file_get_contents($this->file),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($state)) throw new RuntimeException('BATCH_STATE_INVALID');
        return $state;
    }
    public function save(array $state): void
    {
        $tmp=tempnam(dirname($this->file),'.journey-batch-');
        if ($tmp===false) throw new RuntimeException('BATCH_STATE_WRITE_FAILED');
        try {
            if (!chmod($tmp,0600)) throw new RuntimeException('BATCH_STATE_WRITE_FAILED');
            $f=fopen($tmp,'wb');
            if (!$f) throw new RuntimeException('BATCH_STATE_WRITE_FAILED');
            try {
                $json=json_encode($state,JSON_THROW_ON_ERROR);
                if (fwrite($f,$json)!==strlen($json) || !fflush($f) || (function_exists('fsync')&&!fsync($f))) throw new RuntimeException('BATCH_STATE_WRITE_FAILED');
            } finally { fclose($f); }
            if (!rename($tmp,$this->file)) throw new RuntimeException('BATCH_STATE_WRITE_FAILED');
        } finally { if (is_file($tmp)) unlink($tmp); }
    }
    public function close(): void { if (is_resource($this->lock)) { flock($this->lock,LOCK_UN); fclose($this->lock); } }
    public function __destruct() { $this->close(); }
}

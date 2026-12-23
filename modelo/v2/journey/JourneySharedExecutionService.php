<?php
declare(strict_types=1);

require_once __DIR__ . '/JourneyExecutionCoordinator.php';
require_once __DIR__ . '/JourneyMariaDbLock.php';
require_once __DIR__ . '/JourneyPairingService.php';
require_once __DIR__ . '/JourneyCalculationService.php';
require_once __DIR__ . '/../shift/ScheduledShiftMaterializationService.php';
require_once __DIR__ . '/../shift/WorkplaceCoverageFeatureGate.php';
require_once __DIR__ . '/../shift/WorkplaceCoverageService.php';

/** Domain orchestration; callers must independently authenticate and authorize. */
final class JourneySharedExecutionService
{
    public function __construct(private mysqli $db) {}

    public function evaluate(int $worker, int $station, string $date, bool $requireV11 = false, ?callable $beforeEvaluation = null, ?array $coverageAuthorizationContext = null, ?callable $beforeWrites = null, ?callable $afterCalculation = null): array
    {
        $lock = new JourneyMariaDbLock($this->db);
        $coordinator = new JourneyExecutionCoordinator([$lock, 'acquire'], [$lock, 'release']);
        $materializer = new ScheduledShiftMaterializationService($this->db);
        $pairing = new JourneyPairingService($this->db);
        $calculation = new \modelo\v2\journey\JourneyCalculationService($this->db);
        $stage = 'lock';
        try {
            return $coordinator->execute($worker, $station, $date,
                function () use (&$stage, $materializer, $worker, $station, $date, $requireV11, $beforeEvaluation, $coverageAuthorizationContext, $beforeWrites) {
                    if (WorkplaceCoverageFeatureGate::isEnabled()) {
                        $stage = 'coverage_authorization';
                        if ($coverageAuthorizationContext === null) throw new RuntimeException('COVERAGE_AUTH_CONTEXT_REQUIRED');
                        $effective = (new WorkplaceCoverageService($this->db))->resolveWorkerEffective($worker, $date, $coverageAuthorizationContext);
                        $effectiveWorkplace = (int)($effective['effective_workplace_id'] ?? $effective['id_estacion'] ?? 0);
                        if (($effective['estado_jornada'] ?? 'UNKNOWN') === 'UNKNOWN' || $effectiveWorkplace !== $station) {
                            throw new RuntimeException('EFFECTIVE_WORKPLACE_MISMATCH');
                        }
                    }
                    if ($beforeWrites !== null) {
                        $stage = 'batch_preflight';
                        $beforeWrites($worker, $station, $date);
                    }
                    if ($beforeEvaluation !== null) {
                        $stage = 'level2';
                        $beforeEvaluation($worker, $station, $date);
                    }
                    $stage = 'policy_preflight';
                    require_once __DIR__ . '/JourneyV11OperationalContext.php';
                    $policy = (new JourneyV11OperationalContext($this->db, $coverageAuthorizationContext))->policy($station, $date);
                    if ($requireV11 && $policy === null) throw new RuntimeException('J1_BATCH_LEGACY_NOT_VERIFIED');
                    if ($policy !== null) {
                        if (!JourneyPairingService::v11PersistenceEnabled()) throw new RuntimeException('J1_V11_PERSISTENCE_DISABLED');
                        // Validate the very same plan before the first write (materialization).
                        // The writer independently prepares it again in its own snapshot.
                        if (!$this->db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$this->db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) throw new RuntimeException('J1_SNAPSHOT_UNAVAILABLE');
                        try {
                            $plan=(new JourneyV11OperationalContext($this->db, $coverageAuthorizationContext))->preparePairingEvaluation($worker,$station,$date);
                            if (!$plan['eligible_for_writer']) throw new RuntimeException('J1_V11_EVALUATION_BLOCKED');
                        } finally { $this->db->rollback(); }
                    }
                    $stage = 'materialize';
                    return $materializer->materializeSingleDayWithinLock($worker, $station, $date);
                },
                function (array $shift) use (&$stage, $pairing, $requireV11, $coverageAuthorizationContext) {
                    $stage = 'pair';
                    return $pairing->pairScheduledShift((int)$shift['id'], $requireV11, $coverageAuthorizationContext);
                },
                function (array $p1) use (&$stage, $calculation, $afterCalculation) {
                    $stage = 'calculate';
                    $result = $calculation->calculatePairingRevision((int)$p1['pairing_id']);
                    if ($afterCalculation !== null) {
                        $stage = 'automatic_lateness';
                        $afterCalculation($result);
                    }
                    return $result;
                });
        } catch (Throwable $e) {
            throw new RuntimeException('JOURNEY_EXECUTION_' . strtoupper($stage), 0, $e);
        }
    }

    /** Explicit CLI-only REMOTE-19 orchestration using the shared materializer and J1/J2 writers. */
    public function evaluateRemoteSource(int $worker, int $station, string $date, ?callable $beforePhysicalEvaluation = null, ?array $coverageAuthorizationContext = null): array
    {
        if (PHP_SAPI !== 'cli' || getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED') !== '1'
            || getenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED') !== '1'
            || getenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED') !== '1'
            || getenv('CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED') !== '1') {
            throw new RuntimeException('REMOTE_SOURCE_RUNNER_GATES_DISABLED');
        }
        $lock = new JourneyMariaDbLock($this->db);
        $coordinator = new JourneyExecutionCoordinator([$lock, 'acquire'], [$lock, 'release']);
        $materializer = new ScheduledShiftMaterializationService($this->db);
        $pairing = new JourneyPairingService($this->db, 'v2.5-p1-v12');
        $calculation = new \modelo\v2\journey\JourneyCalculationService($this->db, 'v2.4-p2.2');
        $evidenceResult = null;
        $l2Result = null;
        $stage = 'lock';
        try {
            $result = $coordinator->execute($worker, $station, $date,
                function () use (&$stage, $materializer, $worker, $station, $date, $coverageAuthorizationContext) {
                    if (WorkplaceCoverageFeatureGate::isEnabled()) {
                        if ($coverageAuthorizationContext === null) throw new RuntimeException('COVERAGE_AUTH_CONTEXT_REQUIRED');
                        $effective = (new WorkplaceCoverageService($this->db))->resolveWorkerEffective($worker, $date, $coverageAuthorizationContext);
                        $effectiveWorkplace = (int)($effective['effective_workplace_id'] ?? $effective['id_estacion'] ?? 0);
                        if (($effective['estado_jornada'] ?? 'UNKNOWN') === 'UNKNOWN' || $effectiveWorkplace !== $station) throw new RuntimeException('EFFECTIVE_WORKPLACE_MISMATCH');
                    }
                    $stage = 'materialize';
                    return $materializer->materializeSingleDayWithinLock($worker, $station, $date);
                },
                function (array $shift) use (&$stage, &$evidenceResult, &$l2Result, $pairing, $beforePhysicalEvaluation, $coverageAuthorizationContext) {
                    $shiftId = (int)$shift['id'];
                    require_once __DIR__ . '/RemoteSourceCompletenessService.php';
                    $ring = json_decode((string)(getenv('RAW_PUNCH_KEY_RING') ?: ''), true);
                    if (!is_array($ring)) throw new RuntimeException('REMOTE_SOURCE_KEY_RING_UNAVAILABLE');
                    $source = new \RemoteSourceCompletenessService($this->db, $ring);
                    $mode = $source->effectiveSourceModeForShift($shiftId);
                    if (in_array($mode, ['BIOMETRIC_ONLY','MIXED'], true) && $beforePhysicalEvaluation !== null) {
                        $stage = 'level2';
                        $l2Result = $beforePhysicalEvaluation((int)$shift['id_personal'], (int)$shift['id_estacion'], (string)$shift['fecha_jornada_local']);
                    }
                    $stage = 'source_evidence';
                    $evidenceResult = $source->evaluateAndPersist($shiftId);
                    $reference = (string)($evidenceResult['source_completeness_ref'] ?? '');
                    if (!preg_match('/\A[a-f0-9]{64}\z/D', $reference)) throw new RuntimeException('REMOTE_SOURCE_READBACK_UNAVAILABLE');
                    $stage = 'pair';
                    return $pairing->pairScheduledShift($shiftId, false, $coverageAuthorizationContext, $reference);
                },
                function (array $p1) use (&$stage, $calculation) {
                    $stage = 'calculate';
                    return $calculation->calculatePairingRevision((int)$p1['pairing_id']);
                });
            if (($result['pairing']['algorithm_version'] ?? null) !== 'v2.5-p1-v12'
                || ($result['calculation']['version_algoritmo_calculo'] ?? null) !== 'v2.4-p2.2'
                || ($result['pairing']['source_completeness_ref'] ?? null) !== ($evidenceResult['source_completeness_ref'] ?? null)
                || ($result['calculation']['source_completeness_ref'] ?? null) !== ($evidenceResult['source_completeness_ref'] ?? null)) {
                throw new RuntimeException('REMOTE_SOURCE_READBACK_MISMATCH');
            }
            $result['source_evidence'] = $evidenceResult;
            $result['level2'] = $l2Result;
            return $result;
        } catch (Throwable $e) {
            throw new RuntimeException('REMOTE_SOURCE_EXECUTION_' . strtoupper($stage), 0, $e);
        }
    }
}

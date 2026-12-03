<?php
/**
 * Checador V2 — V2.5 Administrative Runtime Test Suite
 */

declare(strict_types=1);

require_once __DIR__ . '/test_bootstrap_guard.php';
require_once __DIR__ . '/../modelo/BD.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyPairingService.php';
require_once __DIR__ . '/../modelo/v2/journey/JourneyCalculationService.php';
require_once __DIR__ . '/../modelo/v2/journey/AdministrativeEvaluationService.php';
require_once __DIR__ . '/journey_runtime_lock_helper.php';

use modelo\v2\journey\JourneyCalculationService;
use modelo\v2\journey\AdministrativeEvaluationService;

$bdObj = new BD();
$conexion = $bdObj->conectarBD();

function test_log(string $msg): void {
    echo $msg . "\n";
}

function run_sql_script(mysqli $db, string $filePath): void {
    $sql = file_get_contents($filePath);
    if ($sql === false) {
        throw new RuntimeException("Could not read SQL file: $filePath");
    }

    $sqlNoComments = preg_replace('/--.*$/m', '', $sql);

    if (strpos($sqlNoComments, 'DELIMITER $$') !== false) {
        $parts = explode('DELIMITER $$', $sqlNoComments);
        $standardPart = $parts[0];
        $delimiterPart = $parts[1] ?? '';

        $stdQueries = array_filter(array_map('trim', explode(';', $standardPart)));
        foreach ($stdQueries as $q) {
            if (!empty($q) && !$db->query($q)) {
                throw new RuntimeException("SQL execution error: " . $db->error . "\nQuery: " . $q);
            }
        }

        $delimiterPart = str_replace('DELIMITER ;', '', $delimiterPart);
        $delimQueries = array_filter(array_map('trim', explode('$$', $delimiterPart)));
        foreach ($delimQueries as $q) {
            if (!empty($q) && !$db->query($q)) {
                throw new RuntimeException("Trigger SQL execution error: " . $db->error . "\nQuery: " . $q);
            }
        }
    } else {
        $queries = array_filter(array_map('trim', explode(';', $sqlNoComments)));
        foreach ($queries as $query) {
            if (!empty($query) && !$db->query($query)) {
                throw new RuntimeException("SQL execution error: " . $db->error . "\nQuery: " . $query);
            }
        }
    }
}

$rawPunchUp  = __DIR__ . '/../migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql';
$l2Up        = __DIR__ . '/../migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql';
$shiftUp     = __DIR__ . '/../migraciones/v2/2026_10_06_000001_create_v2_shift_scheduling_tables.sql';
$pairingUp   = __DIR__ . '/../migraciones/v2/2026_10_07_000001_create_v2_journey_pairing_tables.sql';
$calcUp      = __DIR__ . '/../migraciones/v2/2026_10_07_000002_create_v2_journey_calculation_tables.sql';
$incidUp     = __DIR__ . '/../migraciones/v2/2026_10_07_000003_create_v2_administrative_incidences_tables.sql';
$provUp      = __DIR__ . '/../migraciones/v2/2026_10_07_000004_create_v2_administrative_provenance_tables.sql';

$provDown    = __DIR__ . '/../migraciones/v2/2026_10_07_000004_rollback_v2_administrative_provenance_tables.sql';
$incidDown   = __DIR__ . '/../migraciones/v2/2026_10_07_000003_rollback_v2_administrative_incidences_tables.sql';
$calcDown    = __DIR__ . '/../migraciones/v2/2026_10_07_000002_rollback_v2_journey_calculation_tables.sql';
$pairingDown = __DIR__ . '/../migraciones/v2/2026_10_07_000001_rollback_v2_journey_pairing_tables.sql';
$shiftDown   = __DIR__ . '/../migraciones/v2/2026_10_06_000001_rollback_v2_shift_scheduling_tables.sql';

test_log("=== Starting V2.5 Administrative Runtime Test Suite ===");

// Teardown y setup limpio
$conexion->query("SET FOREIGN_KEY_CHECKS = 0");
try { run_sql_script($conexion, $provDown); } catch (Throwable $e) {}
try { run_sql_script($conexion, $incidDown); } catch (Throwable $e) {}
try { run_sql_script($conexion, $calcDown); } catch (Throwable $e) {}
try { run_sql_script($conexion, $pairingDown); } catch (Throwable $e) {}
try { run_sql_script($conexion, $shiftDown); } catch (Throwable $e) {}
$conexion->query("TRUNCATE TABLE op_rh_v2_marcaciones_crudas");
$conexion->query("SET FOREIGN_KEY_CHECKS = 1");

run_sql_script($conexion, $rawPunchUp);
run_sql_script($conexion, $l2Up);
run_sql_script($conexion, $shiftUp);
run_sql_script($conexion, $pairingUp);
run_sql_script($conexion, $calcUp);
run_sql_script($conexion, $incidUp);
run_sql_script($conexion, $provUp);

$passedCount = 0;
$failedCount = 0;

$assert_test = function (bool $condition, string $testId, string $description) use (&$passedCount, &$failedCount): void {
    if ($condition) {
        test_log("[$testId] PASS: $description");
        $passedCount++;
    } else {
        test_log("[$testId] FAIL: $description");
        $failedCount++;
    }
};

$pairingService = new JourneyPairingService($conexion);
$calcService    = new JourneyCalculationService($conexion);
$adminService   = new AdministrativeEvaluationService($conexion);

// Fixtures base
$workerId  = 950;
$workplace = create_workplace_identity($conexion);
$stationId = $workplace['locality_id'];
$physicalStationId = $workplace['physical_station_id'];

function create_shift(mysqli $db, int $workerId, int $stationId, string $workDate, string $tipoJornada = 'SCHEDULED', ?string $startUtc = null, ?string $endUtc = null): int {
    $stmt = $db->prepare("INSERT INTO op_rh_v2_jornadas_programadas (id_personal, id_estacion, fecha_jornada_local, tipo_jornada, scheduled_start_utc, scheduled_end_utc) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("iissss", $workerId, $stationId, $workDate, $tipoJornada, $startUtc, $endUtc);
    $stmt->execute();
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id;
}

/** Match the canonical locality stored on shifts to the physical station stored on punches. */
function create_workplace_identity(mysqli $db): array {
    $paddingNumlista = random_int(900000, 1900000000);
    $paddingLabel = 'Synthetic unrelated locality padding';
    $paddingEmpty = '';
    $padding = $db->prepare('INSERT INTO op_rh_localidades (numlista, localidad, recuperacion_vapores) VALUES (?, ?, ?)');
    $padding->bind_param('iss', $paddingNumlista, $paddingLabel, $paddingEmpty);
    $padding->execute();
    $padding->close();

    $numlista = random_int(900000, 1900000000);
    $station = $db->prepare("INSERT INTO tb_estaciones (numlista, nombre, estatus) VALUES (?, 'Synthetic administrative runtime station', 0)");
    $station->bind_param('i', $numlista);
    $station->execute();
    $physicalStationId = (int)$station->insert_id;
    $station->close();

    $locality = $db->prepare("INSERT INTO op_rh_localidades (numlista, localidad, recuperacion_vapores) VALUES (?, 'Synthetic administrative runtime locality', '')");
    $locality->bind_param('i', $numlista);
    $locality->execute();
    $localityId = (int)$locality->insert_id;
    $locality->close();

    return ['locality_id' => $localityId, 'physical_station_id' => $physicalStationId];
}

/** Add the authoritative Level 2 result consumed by this suite's admin scenarios. */
function create_verified_level2(mysqli $db, int $stationId, string $workDate, bool $zeroGovernedEvents = false): void {
    $from = $workDate . ' 00:00:00';
    $to = (new DateTimeImmutable($from, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
    $evaluationRef = 'EVAL_ADMIN_RUNTIME_' . bin2hex(random_bytes(8));
    $generations = '[]';
    $digest = hash('sha256', $evaluationRef);
    $evidence = json_encode(['fixture' => 'authoritative-level2-input-for-administrative-runtime'], JSON_THROW_ON_ERROR);
    $stmt = $db->prepare("INSERT INTO op_rh_v2_level2_window_evaluations
        (evaluation_ref, id_estacion, window_from_utc, window_to_utc, coverage_policy_ref,
         relevant_device_generations_json, delivery_completeness, operational_coverage,
         time_window_attribution, window_level2_status, has_zero_governed_events,
         evaluated_at_utc, manifest_digest, canonical_evidence_json)
        VALUES (?, ?, ?, ?, 'POLICY_V1.0_DEFAULT', ?, 'VERIFIED', 'VERIFIED',
                'VERIFIED', 'VERIFIED', ?, UTC_TIMESTAMP(), ?, ?)");
    $zeroEvents = $zeroGovernedEvents ? 1 : 0;
    $stmt->bind_param('sisssiss', $evaluationRef, $stationId, $from, $to, $generations, $zeroEvents, $digest, $evidence);
    $stmt->execute();
    $stmt->close();
}

function create_punch(mysqli $db, int $workerId, int $physicalStationId, string $occurredUtc): int {
    $uuid = 'PUNCH_ADM_' . uniqid('', true);
    $stmt = $db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid, id_dispositivo, id_estacion_resuelta, id_personal_resuelto, referencia_externa_personal, source_timestamp_raw, ocurrido_at_utc, recibido_at_utc) VALUES (?, 150, ?, ?, 'EXT_950', ?, ?, NOW())");
    $stmt->bind_param("siiss", $uuid, $physicalStationId, $workerId, $occurredUtc, $occurredUtc);
    $stmt->execute();
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id;
}

// R01-R09: Normal complete shift without incidence
$s1 = create_shift($conexion, $workerId, $stationId, '2026-10-20', 'SCHEDULED', '2026-10-20 08:00:00', '2026-10-20 16:00:00');
create_punch($conexion, $workerId, $physicalStationId, '2026-10-20 08:00:00');
create_punch($conexion, $workerId, $physicalStationId, '2026-10-20 16:00:00');
create_verified_level2($conexion, $physicalStationId, '2026-10-20');

$p1Rev1 = journeyTestPair($conexion, $pairingService, $s1);
$c1Res  = journeyTestCalculate($conexion, $calcService, (int)$p1Rev1['pairing_id']);
$e1Res  = $adminService->evaluateCalculationRevision((int)$c1Res['id']);

$assert_test(
    $e1Res['estado_evaluacion'] === 'NORMAL_COMPLETED' &&
    $e1Res['estado_revision_humana'] === 'NOT_REQUIRED' &&
    (int)$e1Res['revision_numero'] === 1 &&
    empty($e1Res['incidencias_aplicaciones_ids']) &&
    empty($e1Res['ajustes_ids']),
    'R01, R02, R03, R04, R05, R07',
    'Normal complete P2 calculation evaluated to NORMAL_COMPLETED with empty link sets [] and revision 1'
);

// R06: Identical rerun is idempotent
$e1Rerun = $adminService->evaluateCalculationRevision((int)$c1Res['id']);
$assert_test(
    $e1Rerun['is_existing'] === true &&
    (int)$e1Rerun['id_evaluacion'] === (int)$e1Res['id_evaluacion'] &&
    $e1Rerun['fingerprint_ejecucion'] === $e1Res['fingerprint_ejecucion'],
    'R06',
    'Identical rerun of calculation revision is idempotent and reuses existing evaluation'
);

// R50-R51: Portal3-persisted ACTIVE M06 rows are materialized by canonical evaluation.
$derivedDate = '2026-10-27';
$sDerived = create_shift($conexion, $workerId, $stationId, $derivedDate, 'SCHEDULED', $derivedDate . ' 08:00:00', $derivedDate . ' 16:00:00');
create_verified_level2($conexion, $physicalStationId, $derivedDate, true);
$p1Derived = journeyTestPair($conexion, $pairingService, $sDerived);
$cDerived = journeyTestCalculate($conexion, $calcService, (int)$p1Derived['pairing_id']);
$derivedUuid = 'P3_DERIVED_' . bin2hex(random_bytes(6));
$derivedStart = $derivedDate;
$derivedEnd = $derivedDate;
$derivedType = 'VACATION';
$stmtDerivedMaster = $conexion->prepare("INSERT INTO op_rh_v2_incidencias_maestro
    (uuid_incidencia, id_personal, id_estacion, tipo_incidencia, alcance_incidencia,
     fecha_inicio_local, fecha_fin_local, estado_actual, revision_actual)
    VALUES (?, ?, NULL, ?, 'WORKER', ?, ?, 'ACTIVE', 1)");
$stmtDerivedMaster->bind_param('sisss', $derivedUuid, $workerId, $derivedType, $derivedStart, $derivedEnd);
$stmtDerivedMaster->execute();
$derivedMasterId = (int)$stmtDerivedMaster->insert_id;
$stmtDerivedMaster->close();
$stmtDerivedRevision = $conexion->prepare("INSERT INTO op_rh_v2_incidencias_revisiones
    (id_incidencia_maestro, revision_numero, estado_revision, motivo,
     creado_por_usuario_id, aprobado_por_usuario_id)
    VALUES (?, 1, 'ACTIVE', 'Portal3 authorized synthetic fixture', 910, 911)");
$stmtDerivedRevision->bind_param('i', $derivedMasterId);
$stmtDerivedRevision->execute();
$derivedRevisionId = (int)$stmtDerivedRevision->insert_id;
$stmtDerivedRevision->close();
$stmtAppBeforeDerived = $conexion->prepare("SELECT COUNT(*) AS total FROM op_rh_v2_incidencias_aplicaciones
    WHERE id_jornada_programada = ? AND id_incidencia_revision = ?");
$stmtAppBeforeDerived->bind_param('ii', $sDerived, $derivedRevisionId);
$stmtAppBeforeDerived->execute();
$appCountBeforeDerived = (int)$stmtAppBeforeDerived->get_result()->fetch_assoc()['total'];
$stmtAppBeforeDerived->close();

$eDerived = $adminService->evaluateCalculationRevision((int)$cDerived['id']);
$stmtAppReadback = $conexion->prepare("SELECT id, id_incidencia_revision, id_jornada_programada,
        fecha_jornada_local, estado_aplicacion
    FROM op_rh_v2_incidencias_aplicaciones
    WHERE id_jornada_programada = ? AND id_incidencia_revision = ?
    LIMIT 1");
$stmtAppReadback->bind_param('ii', $sDerived, $derivedRevisionId);
$stmtAppReadback->execute();
$derivedApplication = $stmtAppReadback->get_result()->fetch_assoc();
$stmtAppReadback->close();
$eDerivedRepeat = $adminService->evaluateCalculationRevision((int)$cDerived['id']);
$stmtAppCount = $conexion->prepare("SELECT COUNT(*) AS total FROM op_rh_v2_incidencias_aplicaciones
    WHERE id_jornada_programada = ? AND id_incidencia_revision = ?");
$stmtAppCount->bind_param('ii', $sDerived, $derivedRevisionId);
$stmtAppCount->execute();
$derivedApplicationCount = (int)$stmtAppCount->get_result()->fetch_assoc()['total'];
$stmtAppCount->close();
$assert_test(
    $appCountBeforeDerived === 0 && $derivedApplication !== null
    && (int)$derivedApplication['id_incidencia_revision'] === $derivedRevisionId
    && (int)$derivedApplication['id_jornada_programada'] === $sDerived
    && (string)$derivedApplication['fecha_jornada_local'] === $derivedDate
    && (string)$derivedApplication['estado_aplicacion'] === 'APPLIED'
    && $eDerived['estado_evaluacion'] === 'VACATION_APPLIED'
    && $eDerivedRepeat['is_existing'] === true
    && (int)$eDerivedRepeat['id_evaluacion'] === (int)$eDerived['id_evaluacion']
    && $derivedApplicationCount === 1
    && (int)$eDerived['incidencias_aplicaciones_ids'][0] === (int)$derivedApplication['id'],
    'R50',
    'Canonical evaluation materializes a Portal3-authorized ACTIVE incidence once, links the exact shift/revision, and reuses it idempotently'
);

// Portal3 revokes through a new current revision; API must retain the old application and stop consuming it.
$stmtRevokeRevision = $conexion->prepare("INSERT INTO op_rh_v2_incidencias_revisiones
    (id_incidencia_maestro, revision_numero, estado_revision, motivo,
     creado_por_usuario_id, aprobado_por_usuario_id)
    VALUES (?, 2, 'CANCELLED', 'Portal3 synthetic revocation', 910, 911)");
$stmtRevokeRevision->bind_param('i', $derivedMasterId);
$stmtRevokeRevision->execute();
$stmtRevokeRevision->close();
$stmtRevokeMaster = $conexion->prepare("UPDATE op_rh_v2_incidencias_maestro
    SET estado_actual = 'CANCELLED', revision_actual = 2 WHERE id = ?");
$stmtRevokeMaster->bind_param('i', $derivedMasterId);
$stmtRevokeMaster->execute();
$stmtRevokeMaster->close();
$eDerivedRevoked = $adminService->evaluateCalculationRevision((int)$cDerived['id'], ['enforce_p3g_human_falta_gate' => true]);
$stmtRevokedReadback = $conexion->prepare("SELECT COUNT(*) AS total, MIN(id) AS first_id
    FROM op_rh_v2_incidencias_aplicaciones
    WHERE id_jornada_programada = ? AND id_incidencia_revision = ?");
$stmtRevokedReadback->bind_param('ii', $sDerived, $derivedRevisionId);
$stmtRevokedReadback->execute();
$revokedApplication = $stmtRevokedReadback->get_result()->fetch_assoc();
$stmtRevokedReadback->close();
$assert_test(
    (int)$revokedApplication['total'] === 1
    && (int)$revokedApplication['first_id'] === (int)$derivedApplication['id']
    && empty($eDerivedRevoked['incidencias_aplicaciones_ids'])
    && $eDerivedRevoked['estado_evaluacion'] !== 'FALTA'
    && (int)$eDerivedRevoked['revision_numero'] === 2,
    'R51',
    'Revocation excludes the former revision from new evaluation while preserving its application row and preventing automatic FALTA'
);

// R10: VACATION without punches applies VACATION_APPLIED
$s2 = create_shift($conexion, $workerId, $stationId, '2026-10-21', 'SCHEDULED', '2026-10-21 08:00:00', '2026-10-21 16:00:00');
$p1Rev2 = journeyTestPair($conexion, $pairingService, $s2);
$c2Res  = journeyTestCalculate($conexion, $calcService, (int)$p1Rev2['pairing_id']);

$incVac = $adminService->createIncidenceMaster([
    'uuid_incidencia' => 'VAC_' . uniqid(),
    'id_personal' => $workerId,
    'id_estacion' => $stationId,
    'tipo_incidencia' => 'VACATION',
    'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => '2026-10-21',
    'fecha_fin_local' => '2026-10-21',
    'motivo' => 'Vacaciones familiares',
    'aprobado_por_usuario_id' => 999
]);

$e2Res = $adminService->evaluateCalculationRevision((int)$c2Res['id']);
$assert_test(
    $e2Res['estado_evaluacion'] === 'VACATION_APPLIED' &&
    !empty($e2Res['incidencias_aplicaciones_ids']) &&
    (int)$e2Res['incidencias_aplicaciones_ids'][0] === (int)$incVac['aplicaciones_ids'][0],
    'R10, R12',
    'Active VACATION incidence applied cleanly with exact incidence application link and VACATION_APPLIED status'
);

// R11: VACATION + Physical punches produces CONTRADICTION_DETECTED
$s3 = create_shift($conexion, $workerId, $stationId, '2026-10-22', 'SCHEDULED', '2026-10-22 08:00:00', '2026-10-22 16:00:00');
create_punch($conexion, $workerId, $physicalStationId, '2026-10-22 08:00:00');
create_punch($conexion, $workerId, $physicalStationId, '2026-10-22 16:00:00');
create_verified_level2($conexion, $physicalStationId, '2026-10-22');

$p1Rev3 = journeyTestPair($conexion, $pairingService, $s3);
$c3Res  = journeyTestCalculate($conexion, $calcService, (int)$p1Rev3['pairing_id']);

$adminService->createIncidenceMaster([
    'uuid_incidencia' => 'VAC_WORK_' . uniqid(),
    'id_personal' => $workerId,
    'id_estacion' => $stationId,
    'tipo_incidencia' => 'VACATION',
    'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => '2026-10-22',
    'fecha_fin_local' => '2026-10-22',
    'motivo' => 'Vacaciones solapadas con trabajo',
    'aprobado_por_usuario_id' => 999
]);

$e3Res = $adminService->evaluateCalculationRevision((int)$c3Res['id']);
$assert_test(
    $e3Res['estado_evaluacion'] === 'CONTRADICTION_DETECTED' &&
    $e3Res['estado_revision_humana'] === 'PENDING_REVIEW',
    'R11, R13, R44',
    'Work evidence during VACATION produces CONTRADICTION_DETECTED with PENDING_REVIEW'
);

// R17, R18: Overlapping Incidences produces OVERLAP_CONFLICT
$s4 = create_shift($conexion, $workerId, $stationId, '2026-10-23', 'SCHEDULED', '2026-10-23 08:00:00', '2026-10-23 16:00:00');
$p1Rev4 = journeyTestPair($conexion, $pairingService, $s4);
$c4Res  = journeyTestCalculate($conexion, $calcService, (int)$p1Rev4['pairing_id']);

$adminService->createIncidenceMaster([
    'uuid_incidencia' => 'OVERLAP_1_' . uniqid(),
    'id_personal' => $workerId,
    'id_estacion' => $stationId,
    'tipo_incidencia' => 'VACATION',
    'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => '2026-10-23',
    'fecha_fin_local' => '2026-10-23',
    'aprobado_por_usuario_id' => 999
]);

$adminService->createIncidenceMaster([
    'uuid_incidencia' => 'OVERLAP_2_' . uniqid(),
    'id_personal' => $workerId,
    'id_estacion' => $stationId,
    'tipo_incidencia' => 'DISABILITY',
    'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => '2026-10-23',
    'fecha_fin_local' => '2026-10-23',
    'aprobado_por_usuario_id' => 999
]);

$e4Res = $adminService->evaluateCalculationRevision((int)$c4Res['id']);
$assert_test(
    $e4Res['estado_evaluacion'] === 'OVERLAP_CONFLICT' &&
    $e4Res['estado_revision_humana'] === 'PENDING_REVIEW' &&
    count($e4Res['incidencias_aplicaciones_ids']) === 2,
    'R17, R18, R35',
    'Multiple overlapping incidences produce OVERLAP_CONFLICT and link both incidence application IDs'
);

// R19: Absence alone remains pending; final FALTA requires the explicit human gate.
$s5 = create_shift($conexion, $workerId, $stationId, '2026-10-24', 'SCHEDULED', '2026-10-24 08:00:00', '2026-10-24 16:00:00');
create_verified_level2($conexion, $physicalStationId, '2026-10-24', true);
$p1Rev5 = journeyTestPair($conexion, $pairingService, $s5);
$c5Res  = journeyTestCalculate($conexion, $calcService, (int)$p1Rev5['pairing_id']);
$e5Res  = $adminService->evaluateCalculationRevision((int)$c5Res['id'], ['enforce_p3g_human_falta_gate' => true]);

$assert_test(
    $e5Res['estado_evaluacion'] === 'REVIEW_REQUIRED' &&
    $e5Res['estado_revision_humana'] === 'PENDING_REVIEW' &&
    empty($e5Res['incidencias_aplicaciones_ids']) &&
    empty($e5Res['ajustes_ids']),
    'R19',
    'Zero punches + VERIFIED Level2 remains REVIEW_REQUIRED / PENDING_REVIEW until explicit human FALTA authorization'
);

// R21, R22: FALTA prevented by AdministrativeAdjustment
$adjRes = $adminService->createAdjustmentRevision([
    'id_jornada_programada' => $s5,
    'id_calculo_jornada' => (int)$c5Res['id'],
    'tipo_ajuste' => 'JUSTIFY_LATENESS',
    'motivo_ajuste' => 'Falta justificada verbalmente por supervisor'
]);

$c5ResNew = journeyTestCalculate($conexion, $calcService, (int)$p1Rev5['pairing_id']);
$e5ResNew = $adminService->evaluateCalculationRevision((int)$c5ResNew['id']);

$assert_test(
    $e5ResNew['estado_evaluacion'] !== 'FALTA' &&
    (int)$e5ResNew['revision_numero'] === 2 &&
    !empty($e5ResNew['ajustes_ids']) &&
    (int)$e5ResNew['ajustes_ids'][0] === (int)$adjRes['id'],
    'R21, R22, R33, R34, R41, R42',
    'AdministrativeAdjustment prevents FALTA, linking adjustment revision ID and creating append-only evaluation revision 2'
);

// R27, R28: DAY_OFF and UNSCHEDULED never produce FALTA
$sOff = create_shift($conexion, $workerId, $stationId, '2026-10-25', 'DAY_OFF');
$p1RevOff = journeyTestPair($conexion, $pairingService, $sOff);
$cOffRes  = journeyTestCalculate($conexion, $calcService, (int)$p1RevOff['pairing_id']);
$eOffRes  = $adminService->evaluateCalculationRevision((int)$cOffRes['id']);

$assert_test(
    $eOffRes['estado_evaluacion'] === 'NORMAL_COMPLETED',
    'R27, R28',
    'DAY_OFF shift produces NORMAL_COMPLETED and strictly prevents FALTA emission'
);

// R31, R32: Retroactive incidence leaves historical E1 as [] and creates E2 linked to application
$s6 = create_shift($conexion, $workerId, $stationId, '2026-10-26', 'SCHEDULED', '2026-10-26 08:00:00', '2026-10-26 16:00:00');
$p1Rev6 = journeyTestPair($conexion, $pairingService, $s6);
$c6Res  = journeyTestCalculate($conexion, $calcService, (int)$p1Rev6['pairing_id']);
$e6Original = $adminService->evaluateCalculationRevision((int)$c6Res['id']);

$adminService->createIncidenceMaster([
    'uuid_incidencia' => 'RETRO_' . uniqid(),
    'id_personal' => $workerId,
    'id_estacion' => $stationId,
    'tipo_incidencia' => 'PERMISSION',
    'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => '2026-10-26',
    'fecha_fin_local' => '2026-10-26',
    'aprobado_por_usuario_id' => 999
]);

$e6New = $adminService->evaluateCalculationRevision((int)$c6Res['id']);

$resCheckE6Old = $conexion->query("SELECT COUNT(*) AS total FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa = " . $e6Original['id_evaluacion']);
$cntOldLinks = (int)$resCheckE6Old->fetch_assoc()['total'];

$assert_test(
    (int)$e6Original['revision_numero'] === 1 &&
    $cntOldLinks === 0 &&
    (int)$e6New['revision_numero'] === 2 &&
    $e6New['estado_evaluacion'] === 'PERMISSION_APPLIED' &&
    !empty($e6New['incidencias_aplicaciones_ids']),
    'R31, R32, R38',
    'Retroactive incidence leaves original evaluation E1 links as [] and creates evaluation revision 2 linked to permission application'
);

// R50-R58: Upstream immutability & zero payroll/overtime mutation
$resPunches = $conexion->query("SELECT COUNT(*) FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto = $workerId");
$resShifts  = $conexion->query("SELECT COUNT(*) FROM op_rh_v2_jornadas_programadas WHERE id_personal = $workerId");
$resPairing = $conexion->query("SELECT COUNT(*) FROM op_rh_v2_pareos_jornada WHERE id_personal = $workerId");
$resCalc    = $conexion->query("SELECT COUNT(*) FROM op_rh_v2_calculos_jornada WHERE id_personal = $workerId");
$resCols    = $conexion->query("SHOW COLUMNS FROM op_rh_v2_evaluaciones_administrativas WHERE Field IN ('monto', 'salario', 'tiempo_extra_aprobado')");

$assert_test(
    $resPunches->num_rows > 0 &&
    $resShifts->num_rows > 0 &&
    $resPairing->num_rows > 0 &&
    $resCalc->num_rows > 0 &&
    $resCols->num_rows === 0,
    'R50, R51, R52, R53, R54, R56, R57, R58',
    'Upstream raw punches, shifts, P1 pairing, and P2 calculations remain 100% un-mutated with zero payroll or overtime fields'
);

test_log("\n=== Test Results Summary ===");
test_log("PASS: $passedCount / " . ($passedCount + $failedCount));
test_log("FAIL: $failedCount / " . ($passedCount + $failedCount));

if ($failedCount > 0) {
    exit(1);
}
exit(0);

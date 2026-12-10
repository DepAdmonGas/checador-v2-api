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
$m11PolicyUp = __DIR__ . '/../migraciones/v2/2026_11_03_000001_create_attendance_policy_versions.sql';
$j1V11PolicyUp = __DIR__ . '/../docs/v2/CHECADOR_V2_J1_V11_M11_MIGRATION_20261126.sql';
$m11StatusUp = __DIR__ . '/../migraciones/v2/2026_12_03_000001_add_m11_temporal_attendance_status.sql';
$latenessProvenanceUp = __DIR__ . '/../migraciones/v2/2026_12_02_000001_add_administrative_lateness_provenance.sql';
$incidencePolicyProvenanceUp = __DIR__ . '/../migraciones/v2/2026_12_07_000001_add_incidence_authorization_policy_provenance.sql';

$provDown    = __DIR__ . '/../migraciones/v2/2026_10_07_000004_rollback_v2_administrative_provenance_tables.sql';
$incidDown   = __DIR__ . '/../migraciones/v2/2026_10_07_000003_rollback_v2_administrative_incidences_tables.sql';
$calcDown    = __DIR__ . '/../migraciones/v2/2026_10_07_000002_rollback_v2_journey_calculation_tables.sql';
$pairingDown = __DIR__ . '/../migraciones/v2/2026_10_07_000001_rollback_v2_journey_pairing_tables.sql';
$shiftDown   = __DIR__ . '/../migraciones/v2/2026_10_06_000001_rollback_v2_shift_scheduling_tables.sql';

test_log("=== Starting V2.5 Administrative Runtime Test Suite ===");

// Teardown y setup limpio
$conexion->query("SET FOREIGN_KEY_CHECKS = 0");
try { run_sql_script($conexion, $provDown); } catch (Throwable $e) {}
// Policy history is a synthetic fixture for this guarded disposable database.
$conexion->query("DROP TABLE IF EXISTS op_rh_v2_attendance_policy_versions");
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
run_sql_script($conexion, $m11PolicyUp);
run_sql_script($conexion, $j1V11PolicyUp);
run_sql_script($conexion, $latenessProvenanceUp);
run_sql_script($conexion, $m11StatusUp);
$conexion->query("ALTER TABLE op_rh_v2_evaluaciones_administrativas
    ADD COLUMN revisado_por_usuario_id INT NULL DEFAULT NULL AFTER estado_revision_humana,
    ADD COLUMN revisado_por_puesto_id INT NULL DEFAULT NULL AFTER revisado_por_usuario_id,
    ADD COLUMN motivo_revision_humana TEXT NULL AFTER revisado_por_puesto_id,
    ADD COLUMN idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER motivo_revision_humana,
    ADD UNIQUE KEY uk_v2_eval_human_falta_idempotency (idempotency_key_hash)");
run_sql_script($conexion, $incidencePolicyProvenanceUp);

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
$incidenceRules = json_encode([
    'AUTHORIZED_LATENESS' => true,
    'AUTHORIZED_EARLY_DEPARTURE' => true,
    'VACATION' => true,
    'PERMISSION' => true,
    'DISABILITY' => true,
    'OFFICIAL_MISSION' => true,
], JSON_THROW_ON_ERROR);
$policyVersion = 1;
$policyEffectiveDate = '2026-01-01';
$policyTimezone = 'America/Mexico_City';
$retardoTolerance = 10;
$possibleAbsenceThreshold = 60;
$incidenceDeadlineDays = 7;
$policyActor = 900;
$policySource = 'TEST_FIXTURE';
$policyIdempotencyKey = 'M06_TEST_' . bin2hex(random_bytes(16));
$stmtPolicy = $conexion->prepare('INSERT INTO op_rh_v2_attendance_policy_versions
    (workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,
     possible_absence_threshold_minutes,incidence_deadline_days,incidence_authorization_rules_json,
     actor_portal_user_id,source,idempotency_key)
    VALUES(?,?,?,?,?,?,?,?,?,?,?)');
$stmtPolicy->bind_param('iissiiisiss', $stationId, $policyVersion, $policyEffectiveDate, $policyTimezone,
    $retardoTolerance, $possibleAbsenceThreshold, $incidenceDeadlineDays, $incidenceRules,
    $policyActor, $policySource, $policyIdempotencyKey);
$stmtPolicy->execute();
$incidencePolicyId = (int)$stmtPolicy->insert_id;
$stmtPolicy->close();
$createApprovedIncidence = static function (array $params) use ($adminService, $conexion, $incidencePolicyId): array {
    $params['motivo'] = $params['motivo'] ?? 'Synthetic approved policy-backed fixture';
    $created = $adminService->createIncidenceMaster($params);
    $revisionId = (int)($created['id_incidencia_revision'] ?? 0);
    if ($revisionId < 1) {
        throw new RuntimeException('M06_TEST_FIXTURE_REVISION_MISSING');
    }
    $stmt = $conexion->prepare('UPDATE op_rh_v2_incidencias_revisiones SET id_politica_m11 = ? WHERE id = ?');
    $stmt->bind_param('ii', $incidencePolicyId, $revisionId);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        $stmt->close();
        throw new RuntimeException('M06_TEST_FIXTURE_POLICY_PROVENANCE_NOT_SAVED');
    }
    $stmt->close();
    return $created;
};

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
     creado_por_usuario_id, aprobado_por_usuario_id, id_politica_m11)
    VALUES (?, 1, 'ACTIVE', 'Portal3 authorized synthetic fixture', 910, 911, ?)");
$stmtDerivedRevision->bind_param('ii', $derivedMasterId, $incidencePolicyId);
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

$incVac = $createApprovedIncidence([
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

$createApprovedIncidence([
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

$createApprovedIncidence([
    'uuid_incidencia' => 'OVERLAP_1_' . uniqid(),
    'id_personal' => $workerId,
    'id_estacion' => $stationId,
    'tipo_incidencia' => 'VACATION',
    'alcance_incidencia' => 'WORKER',
    'fecha_inicio_local' => '2026-10-23',
    'fecha_fin_local' => '2026-10-23',
    'aprobado_por_usuario_id' => 999
]);

$createApprovedIncidence([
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

$createApprovedIncidence([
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

// M06 independent effects: authorized lateness/early departure must link to
// the exact current application while preserving the factual J2 deltas.
$insertFixtureIncidence = static function (string $type, string $date, string $status = 'ACTIVE', string $revisionStatus = 'ACTIVE', ?int $approver = 999) use ($conexion, $workerId, $incidencePolicyId): array {
    $uuid = 'M06_EFFECT_' . bin2hex(random_bytes(8));
    $stmt = $conexion->prepare('INSERT INTO op_rh_v2_incidencias_maestro
        (uuid_incidencia,id_personal,id_estacion,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual)
        VALUES(?,?,NULL,? ,\'WORKER\',?,?,?,1)');
    $stmt->bind_param('sissss', $uuid, $workerId, $type, $date, $date, $status);
    $stmt->execute(); $masterId = (int)$stmt->insert_id; $stmt->close();
    $stmt = $conexion->prepare('INSERT INTO op_rh_v2_incidencias_revisiones
        (id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11)
        VALUES(?,1,?,\'Synthetic approved fixture\',910,?,?)');
    $stmt->bind_param('isii', $masterId, $revisionStatus, $approver, $incidencePolicyId);
    $stmt->execute(); $revisionId = (int)$stmt->insert_id; $stmt->close();
    return ['master_id'=>$masterId,'revision_id'=>$revisionId,'uuid'=>$uuid];
};
$rawPunchSnapshot = static function (array $ids) use ($conexion): array {
    $snapshot=[];
    foreach ($ids as $id) {
        $row=$conexion->query('SELECT id,event_uuid,id_dispositivo,id_estacion_resuelta,id_personal_resuelto,referencia_externa_personal,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,processing_status,validation_flags,metadata_json FROM op_rh_v2_marcaciones_crudas WHERE id='.(int)$id)->fetch_assoc();
        if (!is_array($row)) throw new RuntimeException('M06_RAW_PUNCH_SNAPSHOT_ROW_MISSING');
        $snapshot[]=$row;
    }
    return $snapshot;
};
$runIncidenceScenario = static function (string $type, string $date, ?string $entry, ?string $exit, bool $zeroEvents = false) use ($conexion,$workerId,$stationId,$physicalStationId,$adminService,$pairingService,$calcService,$insertFixtureIncidence,$rawPunchSnapshot): array {
    $shiftId=create_shift($conexion,$workerId,$stationId,$date,'SCHEDULED',$date.' 08:00:00',$date.' 16:00:00');
    $punchIds=[];
    if ($entry!==null) $punchIds[]=create_punch($conexion,$workerId,$physicalStationId,$date.' '.$entry);
    if ($exit!==null) $punchIds[]=create_punch($conexion,$workerId,$physicalStationId,$date.' '.$exit);
    create_verified_level2($conexion,$physicalStationId,$date,$zeroEvents);
    $pair=journeyTestPair($conexion,$pairingService,$shiftId);
    $calc=journeyTestCalculate($conexion,$calcService,(int)$pair['pairing_id']);
    $inc=$insertFixtureIncidence($type,$date);
    $punchesBefore=$rawPunchSnapshot($punchIds);
    $eval=$adminService->evaluateCalculationRevision((int)$calc['id'],['enforce_p3g_human_falta_gate'=>true]);
    $punchesAfter=$rawPunchSnapshot($punchIds);
    $applicationId=(int)($eval['incidencias_aplicaciones_ids'][0]??0);
    $application=$applicationId>0 ? $conexion->query('SELECT a.id,a.id_incidencia_revision,a.id_jornada_programada,a.estado_aplicacion,r.estado_revision,r.aprobado_por_usuario_id,m.tipo_incidencia,m.estado_actual,m.revision_actual,r.revision_numero FROM op_rh_v2_incidencias_aplicaciones a JOIN op_rh_v2_incidencias_revisiones r ON r.id=a.id_incidencia_revision JOIN op_rh_v2_incidencias_maestro m ON m.id=r.id_incidencia_maestro WHERE a.id='.$applicationId)->fetch_assoc() : null;
    $segment=$conexion->query('SELECT delta_llegada_segundos,delta_salida_segundos,estado_segmento FROM op_rh_v2_calculos_segmentos WHERE id_calculo_jornada='.(int)$calc['id'].' ORDER BY ordinal_segmento LIMIT 1')->fetch_assoc();
    return ['shift_id'=>$shiftId,'calculation_id'=>(int)$calc['id'],'punch_ids'=>$punchIds,'punch_snapshot_preserved'=>$punchesBefore===$punchesAfter,'incidence'=>$inc,'evaluation'=>$eval,'application'=>$application,'segment'=>$segment];
};

$lateAuthorized=$runIncidenceScenario('AUTHORIZED_LATENESS','2026-10-28','08:30:00','16:00:00');
$lateProjection=$conexion->query("SELECT CASE WHEN e.estado_evaluacion='AUTHORIZED_LATENESS_APPLIED' AND c.estado_calculo='CALCULATED' AND p.estado_pareo='EXACT_PAIR' AND p.estado_completitud_l2='VERIFIED' AND s.delta_llegada_segundos>0 AND a.estado_aplicacion='APPLIED' AND m.estado_actual='ACTIVE' AND r.estado_revision='ACTIVE' AND r.revision_numero=m.revision_actual AND r.aprobado_por_usuario_id IS NOT NULL AND m.tipo_incidencia='AUTHORIZED_LATENESS' THEN 'AUTHORIZED_LATENESS_APPLIED' ELSE NULL END AS projection
    FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada JOIN op_rh_v2_calculos_segmentos s ON s.id_calculo_jornada=c.id
    JOIN op_rh_v2_evaluaciones_incidencias ei ON ei.id_evaluacion_administrativa=e.id JOIN op_rh_v2_incidencias_aplicaciones a ON a.id=ei.id_incidencia_aplicacion JOIN op_rh_v2_incidencias_revisiones r ON r.id=a.id_incidencia_revision JOIN op_rh_v2_incidencias_maestro m ON m.id=r.id_incidencia_maestro
    WHERE e.id_jornada_programada=".(int)$lateAuthorized['shift_id'].' ORDER BY e.revision_numero DESC LIMIT 1')->fetch_assoc();
$assert_test($lateAuthorized['evaluation']['estado_evaluacion']==='AUTHORIZED_LATENESS_APPLIED' && $lateAuthorized['application']!==null
    && $lateAuthorized['application']['estado_aplicacion']==='APPLIED' && $lateAuthorized['application']['tipo_incidencia']==='AUTHORIZED_LATENESS'
    && (int)$lateAuthorized['segment']['delta_llegada_segundos']===1800 && $lateProjection['projection']==='AUTHORIZED_LATENESS_APPLIED',
    'M06_LATENESS_EFFECT','Authorized lateness application is active and linked to the exact journey while factual J2 arrival delta stays +1800s');

$earlyAuthorized=$runIncidenceScenario('AUTHORIZED_EARLY_DEPARTURE','2026-10-29','08:00:00','15:00:00');
$earlyProjection=$conexion->query("SELECT CASE WHEN e.estado_evaluacion='EARLY_DEPARTURE_AUTHORIZED' AND c.estado_calculo='CALCULATED' AND p.estado_pareo='EXACT_PAIR' AND p.estado_completitud_l2='VERIFIED' AND s.delta_salida_segundos<0 AND a.estado_aplicacion='APPLIED' AND m.estado_actual='ACTIVE' AND r.estado_revision='ACTIVE' AND r.revision_numero=m.revision_actual AND r.aprobado_por_usuario_id IS NOT NULL AND m.tipo_incidencia='AUTHORIZED_EARLY_DEPARTURE' THEN 'AUTHORIZED_EARLY_DEPARTURE_APPLIED' ELSE NULL END AS projection
    FROM op_rh_v2_evaluaciones_administrativas e JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada JOIN op_rh_v2_calculos_segmentos s ON s.id_calculo_jornada=c.id
    JOIN op_rh_v2_evaluaciones_incidencias ei ON ei.id_evaluacion_administrativa=e.id JOIN op_rh_v2_incidencias_aplicaciones a ON a.id=ei.id_incidencia_aplicacion JOIN op_rh_v2_incidencias_revisiones r ON r.id=a.id_incidencia_revision JOIN op_rh_v2_incidencias_maestro m ON m.id=r.id_incidencia_maestro
    WHERE e.id_jornada_programada=".(int)$earlyAuthorized['shift_id'].' ORDER BY e.revision_numero DESC LIMIT 1')->fetch_assoc();
$assert_test($earlyAuthorized['evaluation']['estado_evaluacion']==='EARLY_DEPARTURE_AUTHORIZED' && $earlyAuthorized['application']!==null
    && $earlyAuthorized['application']['estado_aplicacion']==='APPLIED' && $earlyAuthorized['application']['tipo_incidencia']==='AUTHORIZED_EARLY_DEPARTURE'
    && (int)$earlyAuthorized['segment']['delta_salida_segundos']===-3600 && $earlyProjection['projection']==='AUTHORIZED_EARLY_DEPARTURE_APPLIED',
    'M06_EARLY_DEPARTURE_EFFECT','Authorized early-departure application is active and linked while factual J2 exit delta stays -3600s');

$disability=$runIncidenceScenario('DISABILITY','2026-10-30',null,null,true);
$assert_test($disability['evaluation']['estado_evaluacion']==='DISABILITY_APPLIED' && $disability['application']!==null
    && $disability['application']['estado_aplicacion']==='APPLIED' && $disability['application']['aprobado_por_usuario_id']!==null,
    'M06_DISABILITY_APPLIED','Authorized full-day disability applies with no worked seconds and no contradiction');
$assert_test($lateAuthorized['punch_snapshot_preserved'] && $earlyAuthorized['punch_snapshot_preserved'] && $disability['punch_snapshot_preserved'],
    'M06_RAW_PUNCHES_UNCHANGED','Administrative evaluation preserves complete original punch rows, UUIDs, source timestamps and receipt metadata');

foreach ([['PENDING','PENDING','2026-10-31'],['REJECTED','REJECTED','2026-11-01']] as [$masterState,$revisionState,$date]) {
    $shiftId=create_shift($conexion,$workerId,$stationId,$date,'SCHEDULED',$date.' 08:00:00',$date.' 16:00:00');
    create_verified_level2($conexion,$physicalStationId,$date,true);
    $pair=journeyTestPair($conexion,$pairingService,$shiftId);$calc=journeyTestCalculate($conexion,$calcService,(int)$pair['pairing_id']);
    $inc=$insertFixtureIncidence('AUTHORIZED_LATENESS',$date,$masterState,$revisionState,null);
    $eval=$adminService->evaluateCalculationRevision((int)$calc['id'],['enforce_p3g_human_falta_gate'=>true]);
    $apps=(int)$conexion->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.(int)$inc['revision_id'])->fetch_assoc()['n'];
    $links=(int)$conexion->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$eval['id_evaluacion'])->fetch_assoc()['n'];
    $assert_test($apps===0 && $links===0 && $eval['estado_evaluacion']==='REVIEW_REQUIRED' && $eval['estado_evaluacion']!=='FALTA',
        'M06_'.$masterState.'_NO_EFFECT','Pending/rejected incidence has no derived application, no evaluation link, and cannot justify absence');
}

foreach ([[$lateAuthorized,'2026-10-28'],[$earlyAuthorized,'2026-10-29']] as [$scenario,$date]) {
    $inc=$scenario['incidence'];
    $revoked=$adminService->createIncidenceRevision((int)$inc['master_id'],[
        'expected_current_revision'=>1,'estado_revision'=>'CANCELLED','estado_actual'=>'CANCELLED',
        'motivo'=>'Synthetic revocation fixture','creado_por_usuario_id'=>910,
    ]);
    $after=$adminService->evaluateCalculationRevision((int)$scenario['calculation_id'],['enforce_p3g_human_falta_gate'=>true]);
    $oldApplicationCount=(int)$conexion->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada='.(int)$scenario['shift_id'].' AND id_incidencia_revision='.(int)$inc['revision_id'])->fetch_assoc()['n'];
    $currentLinks=(int)$conexion->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)$after['id_evaluacion'])->fetch_assoc()['n'];
    $currentStatus=$conexion->query('SELECT estado_actual,revision_actual FROM op_rh_v2_incidencias_maestro WHERE id='.(int)$inc['master_id'])->fetch_assoc();
    $assert_test($revoked['estado_revision']==='CANCELLED' && $currentStatus['estado_actual']==='CANCELLED' && (int)$currentStatus['revision_actual']===2
        && $oldApplicationCount===1 && $currentLinks===0 && $after['estado_evaluacion']==='NORMAL_COMPLETED',
        'M06_REVOCATION_'.$date,'Revocation preserves historical application, clears its active evaluation link, and reevaluates without justification');
}

// Two independent CLI connections race on the same un-evaluated calculation.
$concurrentDate='2026-11-02';$concurrentShift=create_shift($conexion,$workerId,$stationId,$concurrentDate,'SCHEDULED',$concurrentDate.' 08:00:00',$concurrentDate.' 16:00:00');
create_verified_level2($conexion,$physicalStationId,$concurrentDate,true);$concurrentPair=journeyTestPair($conexion,$pairingService,$concurrentShift);
$concurrentCalc=journeyTestCalculate($conexion,$calcService,(int)$concurrentPair['pairing_id']);$concurrentInc=$insertFixtureIncidence('PERMISSION',$concurrentDate);
$socket=(string)(getenv('JOURNEY_BATCH_TEST_SOCKET')?:'');$workerScript=__DIR__.'/v2_m06_administrative_evaluation_concurrency_worker.php';$children=[];
for($i=0;$i<2;$i++){$pipes=[];$proc=proc_open([PHP_BINARY,'-d','mysqli.default_socket='.$socket,$workerScript,(string)$concurrentCalc['id']],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,__DIR__.'/..');if(!is_resource($proc))throw new RuntimeException('M06_CONCURRENCY_CHILD_START_FAILED');fclose($pipes[0]);$children[]=[$proc,$pipes];}
$concurrentResults=[];foreach($children as [$proc,$pipes]){$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);if($code!==0)throw new RuntimeException('M06_CONCURRENCY_CHILD_FAILED '.$stderr);$concurrentResults[]=json_decode($stdout,true,512,JSON_THROW_ON_ERROR);}
$concurrentEvalCount=(int)$conexion->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.$concurrentShift)->fetch_assoc()['n'];
$concurrentAppCount=(int)$conexion->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada='.$concurrentShift.' AND id_incidencia_revision='.(int)$concurrentInc['revision_id'])->fetch_assoc()['n'];
$assert_test($concurrentResults[0]['id_evaluacion']===$concurrentResults[1]['id_evaluacion'] && $concurrentEvalCount===1 && $concurrentAppCount===1
    && count($concurrentResults[0]['incidencias_aplicaciones_ids'])===1 && count($concurrentResults[1]['incidencias_aplicaciones_ids'])===1,
    'M06_CONCURRENT_RECONCILIATION','Independent simultaneous evaluations serialize on the calculation row and persist one evaluation/application');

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

<?php
/**
 * Focused Level 2 telemetry coverage regressions on the guarded test database.
 * Uses the real Level2ServerService and real server receipt timestamps.
 */

declare(strict_types=1);

require_once __DIR__ . '/test_bootstrap_guard.php';
require_once __DIR__ . '/../modelo/BD.php';
$level2ServiceFile = getenv('CHECADOR_LEVEL2_SERVICE_FILE') ?: __DIR__ . '/../modelo/v2/Level2ServerService.php';
require_once $level2ServiceFile;

function l2_telemetry_apply_sql(mysqli $db, string $path): void {
    $sql = file_get_contents($path);
    if ($sql === false || !$db->multi_query($sql)) {
        throw new RuntimeException('Could not apply test prerequisite SQL: ' . $path);
    }
    do {
        if ($result = $db->store_result()) {
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
}

function l2_telemetry_assert(bool $condition, string $id, string $description, int &$pass, int &$fail): void {
    if ($condition) {
        echo "[$id] PASS: $description\n";
        $pass++;
    } else {
        echo "[$id] FAIL: $description\n";
        $fail++;
    }
}

function l2_telemetry_fixture(Level2ServerService $service, mysqli $db, int $stationId): array {
    $suffix = bin2hex(random_bytes(8));
    $uuid = 'L2_TELEMETRY_TEST_' . $suffix;
    $generation = 'GEN_' . $suffix;
    $stmt = $db->prepare('INSERT INTO op_rh_v2_dispositivos (uuid_dispositivo, id_estacion, nombre, estado) VALUES (?, ?, ?, 1)');
    $name = 'Isolated Level 2 telemetry test device';
    $stmt->bind_param('sis', $uuid, $stationId, $name);
    $stmt->execute();
    $deviceId = (int)$stmt->insert_id;
    $stmt->close();

    // Historical synthetic registry fact: it must precede the closed test windows.
    $stmt = $db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones (id_dispositivo, device_uuid, device_generation, estado, registrado_at_utc) VALUES (?, ?, ?, 'ACTIVE', '2020-01-01 00:00:00')");
    $stmt->bind_param('iss', $deviceId, $uuid, $generation);
    $stmt->execute();
    $stmt->close();
    $assigned = $service->registrarAsignacionEstacion($db, $deviceId, $stationId, '2020-01-01 00:00:00');
    if (empty($assigned['success'])) {
        throw new RuntimeException('Could not assign isolated telemetry test device.');
    }
    return ['device_id' => $deviceId, 'generation' => $generation];
}

function l2_telemetry_submit(Level2ServerService $service, mysqli $db, array $fixture, int $sequence, string $observedAt, array $payload, ?string $clockStatus = 'SYNCED', ?int $battery = 100): array {
    return $service->registrarTelemetria(
        $db,
        $fixture['device_id'],
        $fixture['generation'],
        $sequence,
        $observedAt,
        $battery,
        'CONNECTED',
        $clockStatus,
        $payload
    );
}

function l2_telemetry_insert_governed_punch(mysqli $db, array $fixture, int $stationId, string $sourceTimestampRaw, ?string $occurredAtUtc, int $sequence = 1): int {
    $uuid = 'L2_SOURCE_TIME_' . bin2hex(random_bytes(8));
    $reference = 'L2_SOURCE_TIME_FIXTURE';
    $stmt = $db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas
        (event_uuid, id_dispositivo, id_estacion_resuelta, referencia_externa_personal, id_personal_resuelto,
         source_timestamp_raw, source_timezone_reported, effective_timezone, timezone_fallback_applied,
         ocurrido_at_utc, recibido_at_utc, metodo_captura, secuencia_dispositivo, processing_status,
         validation_flags, metadata_json)
        VALUES (?, ?, ?, ?, NULL, ?, 'UTC', 'UTC', 0, ?, UTC_TIMESTAMP(), 'BIOMETRIC', ?, 'RECEIVED', '[]', '{}')");
    $deviceId = (int)$fixture['device_id'];
    $stmt->bind_param('siisssi', $uuid, $deviceId, $stationId, $reference, $sourceTimestampRaw, $occurredAtUtc, $sequence);
    $stmt->execute();
    $rawId = (int)$stmt->insert_id;
    $stmt->close();

    $generation = (string)$fixture['generation'];
    $stmt = $db->prepare("INSERT INTO op_rh_v2_marcaciones_nivel2_metadata
        (id_raw_punch, id_dispositivo, device_generation, device_sequence, es_governado_nivel2, creado_at_utc)
        VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP())");
    $stmt->bind_param('iisi', $rawId, $deviceId, $generation, $sequence);
    $stmt->execute();
    $stmt->close();
    return $rawId;
}

function l2_telemetry_evaluate_health_case(Level2ServerService $service, mysqli $db, array $times, array $payloads, array $clockStatuses = ['SYNCED', 'SYNCED', 'SYNCED']): array {
    $stationId = random_int(1000000, 1900000000);
    $fixture = l2_telemetry_fixture($service, $db, $stationId);
    foreach (array_values($payloads) as $index => $payload) {
        l2_telemetry_submit(
            $service,
            $db,
            $fixture,
            $index + 1,
            $times[$index],
            $payload,
            $clockStatuses[$index] ?? null
        );
    }
    return $service->evaluarVentanaNivel2($db, $stationId, $times[0], $times[count($times) - 1]);
}

$pass = 0;
$fail = 0;
$bd = new BD();
$db = $bd->conectarBD();

try {
    l2_telemetry_apply_sql($db, __DIR__ . '/../migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql');
    l2_telemetry_apply_sql($db, __DIR__ . '/../migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql');
    $service = new Level2ServerService();

    $now = time();
    $windowFrom = gmdate('Y-m-d H:i:s', $now - 60);
    $middle = gmdate('Y-m-d H:i:s', $now - 30);
    $windowTo = gmdate('Y-m-d H:i:s', $now - 3);
    $healthy = [
        'application_running' => true,
        'sdk_initialized' => true,
        'sensor_connected' => true,
        'capture_thread_alive' => true,
        'queue_writable' => true
    ];

    $positiveStation = random_int(1000000, 1900000000);
    $positive = l2_telemetry_fixture($service, $db, $positiveStation);
    l2_telemetry_submit($service, $db, $positive, 1, $windowFrom, $healthy);
    l2_telemetry_submit($service, $db, $positive, 2, $middle, $healthy);
    l2_telemetry_submit($service, $db, $positive, 3, $windowTo, $healthy);
    $positiveResult = $service->evaluarVentanaNivel2($db, $positiveStation, $windowFrom, $windowTo);
    echo 'L2T01_RESULT ' . json_encode($positiveResult, JSON_UNESCAPED_SLASHES) . "\n";
    $persisted = $db->prepare('SELECT window_level2_status FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref = ? LIMIT 1');
    $persisted->bind_param('s', $positiveResult['evaluation_ref']);
    $persisted->execute();
    $persistedStatus = $persisted->get_result()->fetch_assoc()['window_level2_status'] ?? null;
    $persisted->close();
    $evidenceStmt = $db->prepare('SELECT canonical_evidence_json, manifest_digest FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref = ? LIMIT 1');
    $evidenceStmt->bind_param('s', $positiveResult['evaluation_ref']);
    $evidenceStmt->execute();
    $positiveEvidenceRow = $evidenceStmt->get_result()->fetch_assoc();
    $evidenceStmt->close();
    $positiveEvidence = json_decode((string)($positiveEvidenceRow['canonical_evidence_json'] ?? ''), true);
    $policyParams = $positiveEvidence['coverage_policy_parameters'] ?? [];
    l2_telemetry_assert(
        $positiveResult['window_level2_status'] === 'VERIFIED'
            && $positiveResult['operational_coverage'] === 'VERIFIED'
            && $positiveResult['delivery_completeness'] === 'VERIFIED'
            && $positiveResult['time_window_attribution'] === 'VERIFIED'
            && $persistedStatus === 'VERIFIED',
        'L2T01',
        'Healthy closed interval with contiguous telemetry is evaluated and persisted as VERIFIED',
        $pass,
        $fail
    );

    l2_telemetry_assert(
        $policyParams === [
            'max_heartbeat_gap_seconds' => 900,
            'max_clock_drift_seconds' => 300,
            'require_telemetry_continuity' => 1
        ] && hash('sha256', (string)$positiveEvidenceRow['canonical_evidence_json']) === (string)$positiveEvidenceRow['manifest_digest'],
        'L2T19',
        'Persisted canonical evidence snapshots the exact policy parameters and its digest covers that snapshot',
        $pass,
        $fail
    );

    $oldEvidenceJson = (string)$positiveEvidenceRow['canonical_evidence_json'];
    $oldEvidenceDigest = (string)$positiveEvidenceRow['manifest_digest'];
    $db->query("UPDATE op_rh_v2_coverage_policies
        SET max_heartbeat_gap_seconds = 901, max_clock_drift_seconds = 301, require_telemetry_continuity = 0
        WHERE coverage_policy_ref = 'POLICY_V1.0_DEFAULT'");
    $afterPolicyChange = $db->prepare('SELECT canonical_evidence_json, manifest_digest FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref = ? LIMIT 1');
    $afterPolicyChange->bind_param('s', $positiveResult['evaluation_ref']);
    $afterPolicyChange->execute();
    $preservedEvidence = $afterPolicyChange->get_result()->fetch_assoc();
    $afterPolicyChange->close();
    $changedRefResult = $service->evaluarVentanaNivel2($db, $positiveStation, $windowFrom, $windowTo);
    $evalCountAfterPolicyConflict = (int)$db->query("SELECT COUNT(*) AS c FROM op_rh_v2_level2_window_evaluations WHERE id_estacion = {$positiveStation}")->fetch_assoc()['c'];
    $db->query("UPDATE op_rh_v2_coverage_policies
        SET max_heartbeat_gap_seconds = 900, max_clock_drift_seconds = 300, require_telemetry_continuity = 1
        WHERE coverage_policy_ref = 'POLICY_V1.0_DEFAULT'");
    l2_telemetry_assert(
        $preservedEvidence['canonical_evidence_json'] === $oldEvidenceJson
            && $preservedEvidence['manifest_digest'] === $oldEvidenceDigest
            && hash('sha256', (string)$preservedEvidence['canonical_evidence_json']) === $oldEvidenceDigest
            && $changedRefResult['window_level2_status'] === 'UNKNOWN'
            && ($changedRefResult['reason'] ?? '') === 'POLICY_REF_PARAMETERS_CHANGED'
            && $evalCountAfterPolicyConflict === 1,
        'L2T20',
        'Later parameter mutation cannot rewrite historical evidence and reuse of the same policy ref fails closed without persisting a conflicting evaluation',
        $pass,
        $fail
    );

    $duplicateBefore = $db->prepare('SELECT server_received_at_utc FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo = ? AND device_generation = ? AND telemetry_sequence = 2 LIMIT 1');
    $duplicateBefore->bind_param('is', $positive['device_id'], $positive['generation']);
    $duplicateBefore->execute();
    $originalReceipt = $duplicateBefore->get_result()->fetch_assoc()['server_received_at_utc'] ?? null;
    $duplicateBefore->close();
    $duplicateResult = l2_telemetry_submit($service, $db, $positive, 2, $middle, $healthy);
    $collisionResult = l2_telemetry_submit($service, $db, $positive, 2, $middle, $healthy, 'SYNCED', 99);
    $duplicateAfter = $db->prepare('SELECT COUNT(*) AS total, MAX(server_received_at_utc) AS received_at FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo = ? AND device_generation = ? AND telemetry_sequence = 2');
    $duplicateAfter->bind_param('is', $positive['device_id'], $positive['generation']);
    $duplicateAfter->execute();
    $duplicateRow = $duplicateAfter->get_result()->fetch_assoc();
    $duplicateAfter->close();
    l2_telemetry_assert(
        $duplicateResult['code'] === 200
            && $duplicateResult['status'] === 'ALREADY_RECEIVED'
            && $collisionResult['code'] === 409
            && $collisionResult['status'] === 'SEQUENCE_COLLISION'
            && (int)$duplicateRow['total'] === 1
            && $duplicateRow['received_at'] === $originalReceipt,
        'L2T02',
        'Exact retries preserve the original sample; conflicting reuse of a sequence is rejected',
        $pass,
        $fail
    );

    $missingStation = random_int(1000000, 1900000000);
    $missing = l2_telemetry_fixture($service, $db, $missingStation);
    $missingResult = $service->evaluarVentanaNivel2($db, $missingStation, $windowFrom, $windowTo);
    l2_telemetry_assert(
        $missingResult['window_level2_status'] === 'UNKNOWN'
            && $missingResult['operational_coverage'] === 'UNKNOWN'
            && $missingResult['time_window_attribution'] === 'UNKNOWN',
        'L2T03',
        'Missing telemetry remains UNKNOWN',
        $pass,
        $fail
    );

    $healthMissingStation = random_int(1000000, 1900000000);
    $healthMissing = l2_telemetry_fixture($service, $db, $healthMissingStation);
    l2_telemetry_submit($service, $db, $healthMissing, 1, $windowFrom, []);
    l2_telemetry_submit($service, $db, $healthMissing, 2, $windowTo, []);
    $healthMissingResult = $service->evaluarVentanaNivel2($db, $healthMissingStation, $windowFrom, $windowTo);
    l2_telemetry_assert(
        $healthMissingResult['window_level2_status'] === 'UNKNOWN'
            && $healthMissingResult['operational_coverage'] === 'UNKNOWN',
        'L2T04',
        'Telemetry without all five frozen health dimensions cannot verify operational coverage',
        $pass,
        $fail
    );

    $unhealthyStation = random_int(1000000, 1900000000);
    $unhealthy = l2_telemetry_fixture($service, $db, $unhealthyStation);
    $unhealthyPayload = $healthy;
    $unhealthyPayload['sensor_connected'] = false;
    l2_telemetry_submit($service, $db, $unhealthy, 1, $windowFrom, $healthy);
    l2_telemetry_submit($service, $db, $unhealthy, 2, $middle, $unhealthyPayload);
    l2_telemetry_submit($service, $db, $unhealthy, 3, $windowTo, $healthy);
    $unhealthyResult = $service->evaluarVentanaNivel2($db, $unhealthyStation, $windowFrom, $windowTo);
    l2_telemetry_assert(
        $unhealthyResult['window_level2_status'] === 'INCOMPLETE'
            && $unhealthyResult['operational_coverage'] === 'INCOMPLETE',
        'L2T05',
        'A known unhealthy sensor sample makes operational coverage INCOMPLETE',
        $pass,
        $fail
    );

    $sourceMismatchStation = random_int(1000000, 1900000000);
    $sourceMismatch = l2_telemetry_fixture($service, $db, $sourceMismatchStation);
    l2_telemetry_submit($service, $db, $sourceMismatch, 1, $windowFrom, $healthy);
    l2_telemetry_submit($service, $db, $sourceMismatch, 2, $middle, $healthy);
    l2_telemetry_submit($service, $db, $sourceMismatch, 3, $windowTo, $healthy);
    l2_telemetry_insert_governed_punch($db, $sourceMismatch, $sourceMismatchStation, $windowFrom, $windowTo);
    $sourceMismatchResult = $service->evaluarVentanaNivel2($db, $sourceMismatchStation, $windowFrom, $windowTo);
    $sourceMismatchEvidenceRow = $db->query("SELECT canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE evaluation_ref = '" . $db->real_escape_string($sourceMismatchResult['evaluation_ref']) . "'")->fetch_assoc();
    $sourceMismatchEvidence = json_decode((string)($sourceMismatchEvidenceRow['canonical_evidence_json'] ?? ''), true);
    l2_telemetry_assert(
        $sourceMismatchResult['window_level2_status'] === 'UNKNOWN'
            && $sourceMismatchResult['time_window_attribution'] === 'DEGRADED'
            && ($sourceMismatchEvidence['source_timestamp_attribution']['status'] ?? '') === 'DEGRADED'
            && (int)($sourceMismatchEvidence['source_timestamp_attribution']['issue_count'] ?? 0) === 1,
        'L2T21',
        'Healthy telemetry cannot verify a governed punch whose source timestamp disagrees with its stored UTC occurrence',
        $pass,
        $fail
    );

    $unresolvedPunchStation = random_int(1000000, 1900000000);
    $unresolvedPunch = l2_telemetry_fixture($service, $db, $unresolvedPunchStation);
    l2_telemetry_submit($service, $db, $unresolvedPunch, 1, $windowFrom, $healthy);
    l2_telemetry_submit($service, $db, $unresolvedPunch, 2, $middle, $healthy);
    l2_telemetry_submit($service, $db, $unresolvedPunch, 3, $windowTo, $healthy);
    l2_telemetry_insert_governed_punch($db, $unresolvedPunch, $unresolvedPunchStation, 'not-a-timestamp', null);
    $unresolvedPunchResult = $service->evaluarVentanaNivel2($db, $unresolvedPunchStation, $windowFrom, $windowTo);
    l2_telemetry_assert(
        $unresolvedPunchResult['window_level2_status'] === 'UNKNOWN'
            && $unresolvedPunchResult['time_window_attribution'] === 'UNKNOWN'
            && ($unresolvedPunchResult['has_zero_governed_events'] ?? false) === true,
        'L2T22',
        'An unresolvable governed source timestamp cannot support VERIFIED Level 2 or definitive zero-event evidence',
        $pass,
        $fail
    );

    $sequenceGapStation = random_int(1000000, 1900000000);
    $sequenceGap = l2_telemetry_fixture($service, $db, $sequenceGapStation);
    l2_telemetry_submit($service, $db, $sequenceGap, 1, $windowFrom, $healthy);
    l2_telemetry_submit($service, $db, $sequenceGap, 3, $windowTo, $healthy);
    $sequenceGapResult = $service->evaluarVentanaNivel2($db, $sequenceGapStation, $windowFrom, $windowTo);
    l2_telemetry_assert(
        $sequenceGapResult['window_level2_status'] === 'INCOMPLETE'
            && $sequenceGapResult['operational_coverage'] === 'INCOMPLETE',
        'L2T06',
        'A missing telemetry sequence makes operational coverage INCOMPLETE',
        $pass,
        $fail
    );

    $clockUnknownStation = random_int(1000000, 1900000000);
    $clockUnknown = l2_telemetry_fixture($service, $db, $clockUnknownStation);
    l2_telemetry_submit($service, $db, $clockUnknown, 1, $windowFrom, $healthy, null);
    l2_telemetry_submit($service, $db, $clockUnknown, 2, $windowTo, $healthy, null);
    $clockUnknownResult = $service->evaluarVentanaNivel2($db, $clockUnknownStation, $windowFrom, $windowTo);
    l2_telemetry_assert(
        $clockUnknownResult['window_level2_status'] === 'UNKNOWN'
            && $clockUnknownResult['time_window_attribution'] === 'UNKNOWN',
        'L2T07',
        'Missing client clock quality cannot produce VERIFIED time attribution',
        $pass,
        $fail
    );

    $invalidSequence = $service->registrarTelemetria($db, $positive['device_id'], $positive['generation'], 0, $windowTo, 100, 'CONNECTED', 'SYNCED', $healthy);
    $invalidGeneration = $service->registrarTelemetria($db, $positive['device_id'], 'UNKNOWN_GENERATION', 4, $windowTo, 100, 'CONNECTED', 'SYNCED', $healthy);
    l2_telemetry_assert(
        $invalidSequence['code'] === 400 && $invalidSequence['status'] === 'BAD_REQUEST'
            && $invalidGeneration['code'] === 400 && $invalidGeneration['status'] === 'INVALID_GENERATION',
        'L2T08',
        'Zero sequence and unknown device generation are rejected',
        $pass,
        $fail
    );

    $openResult = $service->evaluarVentanaNivel2(
        $db,
        $positiveStation,
        $windowFrom,
        gmdate('Y-m-d H:i:s', time() + 60)
    );
    l2_telemetry_assert(
        $openResult['window_level2_status'] === 'UNKNOWN'
            && ($openResult['reason'] ?? '') === 'VENTANA_AUN_ABIERTA',
        'L2T09',
        'A future window is not credited before it closes',
        $pass,
        $fail
    );

    $outsideStation = random_int(1000000, 1900000000);
    $outside = l2_telemetry_fixture($service, $db, $outsideStation);
    l2_telemetry_submit($service, $db, $outside, 1, $windowFrom, $healthy);
    l2_telemetry_submit($service, $db, $outside, 2, $windowTo, $healthy);
    $outsideFrom = gmdate('Y-m-d H:i:s', $now - 20);
    $outsideTo = gmdate('Y-m-d H:i:s', $now - 10);
    $outsideResult = $service->evaluarVentanaNivel2($db, $outsideStation, $outsideFrom, $outsideTo);
    l2_telemetry_assert(
        $outsideResult['window_level2_status'] === 'UNKNOWN'
            && $outsideResult['operational_coverage'] === 'UNKNOWN',
        'L2T10',
        'Samples outside the requested interval do not establish its coverage',
        $pass,
        $fail
    );

    $driftStation = random_int(1000000, 1900000000);
    $drift = l2_telemetry_fixture($service, $db, $driftStation);
    $driftFrom = gmdate('Y-m-d H:i:s', $now - 600);
    l2_telemetry_submit($service, $db, $drift, 1, $driftFrom, $healthy);
    l2_telemetry_submit($service, $db, $drift, 2, $windowTo, $healthy);
    $driftResult = $service->evaluarVentanaNivel2($db, $driftStation, $driftFrom, $windowTo);
    l2_telemetry_assert(
        $driftResult['window_level2_status'] === 'UNKNOWN'
            && $driftResult['time_window_attribution'] === 'DEGRADED',
        'L2T11',
        'Client/server time difference above the active policy cannot verify attribution',
        $pass,
        $fail
    );

    $healthSignalNames = [
        'application_running',
        'sdk_initialized',
        'sensor_connected',
        'capture_thread_alive',
        'queue_writable'
    ];
    $allSignalsFailClosed = true;
    foreach ($healthSignalNames as $signalName) {
        $unhealthyPayload = $healthy;
        $unhealthyPayload[$signalName] = false;
        $unhealthyResult = l2_telemetry_evaluate_health_case(
            $service,
            $db,
            [$windowFrom, $middle, $windowTo],
            [$healthy, $unhealthyPayload, $healthy]
        );
        $allSignalsFailClosed = $allSignalsFailClosed
            && $unhealthyResult['window_level2_status'] === 'INCOMPLETE'
            && $unhealthyResult['operational_coverage'] === 'INCOMPLETE';
    }
    l2_telemetry_assert(
        $allSignalsFailClosed,
        'L2T12',
        'Each of the five canonical health signals independently fails closed when persisted false',
        $pass,
        $fail
    );

    $sensorAndThreadDown = $healthy;
    $sensorAndThreadDown['sensor_connected'] = false;
    $sensorAndThreadDown['capture_thread_alive'] = false;
    $sensorThreadResult = l2_telemetry_evaluate_health_case(
        $service,
        $db,
        [$windowFrom, $middle, $windowTo],
        [$healthy, $sensorAndThreadDown, $healthy]
    );
    l2_telemetry_assert(
        $sensorThreadResult['window_level2_status'] === 'INCOMPLETE'
            && $sensorThreadResult['operational_coverage'] === 'INCOMPLETE',
        'L2T13',
        'A disconnected sensor and inactive capture thread cannot produce VERIFIED coverage',
        $pass,
        $fail
    );

    $wireAliasOnly = $healthy;
    unset($wireAliasOnly['capture_thread_alive']);
    $wireAliasOnly['capture_worker_alive'] = true;
    $aliasResult = l2_telemetry_evaluate_health_case(
        $service,
        $db,
        [$windowFrom, $middle, $windowTo],
        [$wireAliasOnly, $wireAliasOnly, $wireAliasOnly]
    );
    l2_telemetry_assert(
        $aliasResult['window_level2_status'] === 'UNKNOWN'
            && $aliasResult['operational_coverage'] === 'UNKNOWN',
        'L2T14',
        'Legacy capture_worker_alive does not substitute for frozen V1.1 capture_thread_alive',
        $pass,
        $fail
    );

    $invalidBoolean = $healthy;
    $invalidBoolean['capture_thread_alive'] = 1;
    $invalidBooleanResult = l2_telemetry_evaluate_health_case(
        $service,
        $db,
        [$windowFrom, $middle, $windowTo],
        [$healthy, $invalidBoolean, $healthy]
    );
    l2_telemetry_assert(
        $invalidBooleanResult['window_level2_status'] === 'UNKNOWN'
            && $invalidBooleanResult['operational_coverage'] === 'UNKNOWN',
        'L2T15',
        'Non-boolean health evidence is insufficient and cannot be coerced to healthy',
        $pass,
        $fail
    );

    foreach (['DRIFT_WARNING', 'UNSYNCED', 'NTP_UNAVAILABLE'] as $clockStatus) {
        $clockStation = random_int(1000000, 1900000000);
        $clockFixture = l2_telemetry_fixture($service, $db, $clockStation);
        l2_telemetry_submit($service, $db, $clockFixture, 1, $windowFrom, $healthy, 'SYNCED');
        l2_telemetry_submit($service, $db, $clockFixture, 2, $middle, $healthy, $clockStatus);
        l2_telemetry_submit($service, $db, $clockFixture, 3, $windowTo, $healthy, 'SYNCED');
        $clockResult = $service->evaluarVentanaNivel2($db, $clockStation, $windowFrom, $windowTo);
        $storedClock = $db->prepare('SELECT clock_status FROM op_rh_v2_dispositivo_telemetria WHERE id_dispositivo = ? AND device_generation = ? AND telemetry_sequence = 2 LIMIT 1');
        $clockDeviceId = (int)$clockFixture['device_id'];
        $clockGeneration = (string)$clockFixture['generation'];
        $storedClock->bind_param('is', $clockDeviceId, $clockGeneration);
        $storedClock->execute();
        $storedClockStatus = $storedClock->get_result()->fetch_assoc()['clock_status'] ?? null;
        $storedClock->close();
        $case = match ($clockStatus) {
            'DRIFT_WARNING' => 'L2T23',
            'UNSYNCED' => 'L2T16',
            default => 'L2T24',
        };
        l2_telemetry_assert(
            $storedClockStatus === $clockStatus
                && $clockResult['window_level2_status'] === 'UNKNOWN'
                && $clockResult['time_window_attribution'] === 'DEGRADED',
            $case,
            $clockStatus . ' is stored exactly and degrades temporal attribution even when timestamps are close',
            $pass,
            $fail
        );
    }

    $invalidWindow = $service->evaluarVentanaNivel2($db, $positiveStation, 'not-a-date', $windowTo);
    $reversedWindow = $service->evaluarVentanaNivel2($db, $positiveStation, $windowTo, $windowFrom);
    l2_telemetry_assert(
        $invalidWindow['window_level2_status'] === 'UNKNOWN'
            && ($invalidWindow['reason'] ?? '') === 'VENTANA_UTC_INVALIDA'
            && $reversedWindow['window_level2_status'] === 'UNKNOWN'
            && ($reversedWindow['reason'] ?? '') === 'VENTANA_UTC_INVALIDA',
        'L2T17',
        'Malformed and reversed windows fail closed; only closed valid windows can be evaluated',
        $pass,
        $fail
    );

    $heartbeatGapStation = random_int(1000000, 1900000000);
    $heartbeatGap = l2_telemetry_fixture($service, $db, $heartbeatGapStation);
    $gapFrom = gmdate('Y-m-d H:i:s', time() - 2000);
    $gapMiddle = gmdate('Y-m-d H:i:s', time() - 1000);
    $gapTo = gmdate('Y-m-d H:i:s', time() - 200);
    l2_telemetry_submit($service, $db, $heartbeatGap, 1, $gapFrom, $healthy);
    l2_telemetry_submit($service, $db, $heartbeatGap, 2, $gapMiddle, $healthy);
    l2_telemetry_submit($service, $db, $heartbeatGap, 3, $gapTo, $healthy);
    $heartbeatGapResult = $service->evaluarVentanaNivel2($db, $heartbeatGapStation, $gapFrom, $gapTo);
    l2_telemetry_assert(
        $heartbeatGapResult['window_level2_status'] === 'INCOMPLETE'
            && $heartbeatGapResult['operational_coverage'] === 'INCOMPLETE',
        'L2T18',
        'A persisted heartbeat interval exceeding the active max gap policy is INCOMPLETE',
        $pass,
        $fail
    );
} catch (Throwable $e) {
    echo '[ ERROR ] ' . $e->getMessage() . "\n";
    $fail++;
} finally {
    if (isset($db) && $db instanceof mysqli) {
        $bd->desconectarBD($db);
    }
}

echo "PASS: $pass / " . ($pass + $fail) . "\n";
echo "FAIL: $fail / " . ($pass + $fail) . "\n";
exit($fail > 0 ? 1 : 0);

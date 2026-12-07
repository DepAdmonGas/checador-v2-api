<?php
declare(strict_types=1);

// Included by v2_m11_lateness_batch_mariadb_tests.php after the isolated
// MariaDB schema, canonical M11 policy, batch runtime, and test connection
// have been prepared. Worker 565 is synthetic in this disposable database.
$caseWorker = 565;
$caseDate = '2026-12-04';
$caseZone = 'America/Mexico_City';
$caseStation = (int)$station;
$casePhysical = (int)$physical;
$casePolicy = 0;
$caseTemplate = (int)$template;
$caseDevice = (int)$device;
if ($caseStation !== 1) {
    throw new RuntimeException('P10_REFERENCE_SYNTHETIC_STATION_OR_TIMEZONE_MISMATCH');
}
if ((int)$db->query("SELECT COUNT(*) n FROM op_rh_personal WHERE id=$caseWorker")->fetch_assoc()['n'] !== 0) {
    throw new RuntimeException('P10_SYNTHETIC_WORKER_ID_ALREADY_EXISTS');
}

// The general batch fixture chooses a timezone that keeps its open-window
// test deterministic. Give the historical worker-565 case its own effective
// Mexico City timezone/policy boundary so these local clock values match the
// operational reference without changing any source event.
$timezoneClose = $db->prepare("UPDATE op_rh_v2_localidades_zonas_horarias SET valido_hasta='2026-12-04' WHERE id_localidad=? AND valido_desde='2026-01-01' AND valido_hasta IS NULL");
$timezoneClose->bind_param('i', $caseStation); $timezoneClose->execute(); $timezoneClose->close();
$timezoneAdd = $db->prepare("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,'America/Mexico_City','2026-12-04')");
$timezoneAdd->bind_param('i', $caseStation); $timezoneAdd->execute(); $timezoneAdd->close();
$policyAdd = $db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions(workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json) VALUES(?,2,'2026-12-04','America/Mexico_City',20,60,5,1,'TEST','p10-reference-565-mexico-v1',10,5,60,?)");
$policyAdd->bind_param('is', $caseStation, $incidenceRulesJson); $policyAdd->execute(); $casePolicy = (int)$policyAdd->insert_id; $policyAdd->close();

$caseStartUtc = (new DateTimeImmutable($caseDate.' 06:00:00', new DateTimeZone($caseZone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$caseEndUtc = (new DateTimeImmutable($caseDate.' 14:00:00', new DateTimeZone($caseZone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$caseEvidenceWindow = JourneyBatchProcessor::level2EvidenceWindow([['scheduled_start_utc' => $caseStartUtc, 'scheduled_end_utc' => $caseEndUtc]]);
$caseGeneration = 'synthetic-p10-565-generation';
$caseDeviceUuid = (string)$db->query("SELECT uuid_dispositivo FROM op_rh_v2_dispositivos WHERE id=$caseDevice")->fetch_assoc()['uuid_dispositivo'];
$caseLevel2Service = new Level2ServerService();
// A fixture must represent that this synthetic device generation already
// existed during the historical shift. The production registration API stamps
// the real current time and deliberately has no backdate parameter.
$stmt = $db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones(id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc) VALUES(?,?,?,'ACTIVE',?)");
$caseGenerationStart = (new DateTimeImmutable($caseEvidenceWindow['from_utc'], new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d H:i:s');
$stmt->bind_param('isss', $caseDevice, $caseDeviceUuid, $caseGeneration, $caseGenerationStart); $stmt->execute(); $stmt->close();
$caseAssignmentResult = $caseLevel2Service->registrarAsignacionEstacion($db, $caseDevice, $casePhysical, $caseEvidenceWindow['from_utc']);
if (empty($caseAssignmentResult['success'])) throw new RuntimeException('P10_SYNTHETIC_DEVICE_STATION_SCOPE_FAILED');

$db->query("INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(565,565,$caseStation,'Synthetic reference worker 565',1)");
$stmt = $db->prepare("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(?,?,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
$stmt->bind_param('ii', $caseWorker, $caseStation); $stmt->execute(); $stmt->close();
$stmt = $db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL','VIERNES',?,1)");
$stmt->bind_param('iiis', $caseWorker, $caseStation, $caseTemplate, $caseDate); $stmt->execute(); $stmt->close();

$caseAddPunch = static function (string $uuid, string $localTimestamp) use ($db, $caseWorker, $caseDevice, $casePhysical, $caseZone): int {
    $local = new DateTimeImmutable($localTimestamp, new DateTimeZone($caseZone));
    $data = [
        'event_uuid' => $uuid,
        'id_dispositivo' => $caseDevice,
        'id_estacion_resuelta' => $casePhysical,
        'referencia_externa_personal' => 'synthetic-reference-565',
        'id_personal_resuelto' => $caseWorker,
        'source_timestamp_raw' => $local->format('Y-m-d H:i:s'),
        'source_timezone_reported' => $caseZone,
        'effective_timezone' => $caseZone,
        'ocurrido_at_utc' => $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'recibido_at_utc' => gmdate('Y-m-d H:i:s'),
        'processing_status' => 'RECEIVED',
        'metodo_captura' => 'BIOMETRIC',
    ];
    $result = (new PunchEventV2())->registrarPunchEvent($db, $data);
    if (($result['status_code'] ?? null) !== 201) throw new RuntimeException('P10_CANONICAL_RAW_INGEST_FAILED');
    return (int)$result['id_insertado'];
};
$caseEntryId = $caseAddPunch('synthetic-p10-565-entry', '2026-12-04 08:29:06');
$caseExitId = $caseAddPunch('synthetic-p10-565-exit', '2026-12-04 14:55:37');

$caseKey = hash('sha256', 'p10-reference-565-2026-12-04');
$caseBounds = [['station' => $caseStation, 'from' => $caseDate, 'to' => $caseDate]];
$caseRun = static function () use ($root, $caseKey, $caseBounds, $caseDate, $caseStation, $caseWorker, $db, $casePolicy): array {
    // Seed a one-day cursor so this test exercises the canonical production
    // batch page for the historical business date without scanning other days.
    $seed = new JourneyBatchCheckpoint($root, $caseKey);
    $seed->save([
        'cursor' => ['bounds' => $caseBounds, 'date' => $caseDate, 'index' => 0, 'worker' => 0],
        'cycle' => 1, 'blocked' => 0, 'ready' => 0,
    ]);
    $seed->close();
    $config = ['service_id' => 'journey-local', 'automatic_lateness_from_local_date' => $caseDate];
    $checkpoint = new JourneyBatchCheckpoint($root, $caseKey);
    ob_start();
    try {
        $exitCode = journeyBatchRunCycle($db, $config, [$caseStation], $caseDate, true, false, $checkpoint);
        $output = json_decode((string)ob_get_clean(), true, 64, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        throw $e;
    }
    if ($exitCode !== 0) throw new RuntimeException('P10_BATCH_CYCLE_FAILED '.json_encode($output, JSON_THROW_ON_ERROR));
    $matched = array_values(array_filter($output['results'] ?? [], static fn(array $row): bool =>
        (int)($row['scope']['worker'] ?? 0) === $caseWorker
        && (int)($row['scope']['station'] ?? 0) === $caseStation
        && (string)($row['scope']['date'] ?? '') === $caseDate
    ));
    if (count($matched) !== 1 || ($matched[0]['status'] ?? null) !== 'EXECUTED') {
        throw new RuntimeException('P10_BATCH_DID_NOT_EXECUTE_REFERENCE_CANDIDATE '.json_encode($matched, JSON_THROW_ON_ERROR));
    }
    return $matched[0];
};
$caseLatest = static function () use ($db, $caseWorker, $caseStation, $caseDate): array {
    $row = $db->query("SELECT e.*,j.id shift_id,p.id pairing_id,p.estado_pareo,p.estado_completitud_l2,
            c.id calculation_id,c.estado_calculo,c.segundos_trabajados_totales,s.delta_llegada_segundos
        FROM op_rh_v2_evaluaciones_administrativas e
        JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada
        JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada
        JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada
        LEFT JOIN op_rh_v2_calculos_segmentos s ON s.id=e.id_calculo_segmento_entrada
        WHERE e.id_personal=$caseWorker AND e.id_estacion=$caseStation AND e.fecha_jornada_local='$caseDate'
        ORDER BY e.revision_numero DESC,e.id DESC LIMIT 1")->fetch_assoc();
    if (!$row) throw new RuntimeException('P10_SQL_READBACK_MISSING');
    return $row;
};

// A. No M06 record: factual evidence is evaluated and remains provisional.
$caseFirstBatch = $caseRun();
$caseBeforeM06 = $caseLatest();
$caseExpectedUtcEntry = (new DateTimeImmutable('2026-12-04 08:29:06', new DateTimeZone($caseZone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$caseExpectedUtcExit = (new DateTimeImmutable('2026-12-04 14:55:37', new DateTimeZone($caseZone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$caseRawBefore = $db->query("SELECT id,event_uuid,source_timestamp_raw,ocurrido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id IN ($caseEntryId,$caseExitId) ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$caseSeconds = (int)$db->query("SELECT TIMESTAMPDIFF(SECOND,MIN(ocurrido_at_utc),MAX(ocurrido_at_utc)) seconds FROM op_rh_v2_marcaciones_crudas WHERE id IN ($caseEntryId,$caseExitId)")->fetch_assoc()['seconds'];
$caseApplicationsBefore = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=".(int)$caseBeforeM06['shift_id'])->fetch_assoc()['n'];
if ($caseSeconds !== 23191 || $caseApplicationsBefore !== 0
    || (int)$caseBeforeM06['delta_llegada_segundos'] !== 8946
    || (int)$caseBeforeM06['tolerancia_retardo_segundos'] !== 1200
    || $caseBeforeM06['estado_retardo_automatico'] !== 'PROVISIONAL'
    || ($caseBeforeM06['estado_calculo'] === 'CALCULATED' && $caseBeforeM06['estado_completitud_l2'] !== 'VERIFIED')
    || $caseRawBefore[0]['event_uuid'] !== 'synthetic-p10-565-entry'
    || $caseRawBefore[0]['source_timestamp_raw'] !== '2026-12-04 08:29:06'
    || $caseRawBefore[0]['ocurrido_at_utc'] !== $caseExpectedUtcEntry
    || $caseRawBefore[1]['event_uuid'] !== 'synthetic-p10-565-exit'
    || $caseRawBefore[1]['source_timestamp_raw'] !== '2026-12-04 14:55:37'
    || $caseRawBefore[1]['ocurrido_at_utc'] !== $caseExpectedUtcExit) {
    throw new RuntimeException('P10_NO_INCIDENCE_FACTUAL_RESULT_INVALID '.json_encode(['batch'=>$caseFirstBatch,'latest'=>$caseBeforeM06,'seconds'=>$caseSeconds,'raw'=>$caseRawBefore]));
}

// B. Pending M06 revision must not apply.
$caseIncidenceUuid = 'synthetic-p10-565-lateness';
$stmt = $db->prepare("INSERT INTO op_rh_v2_incidencias_maestro(uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual) VALUES(?,565,'AUTHORIZED_LATENESS','WORKER',? ,?,'PENDING_REVIEW',1)");
$stmt->bind_param('sss', $caseIncidenceUuid, $caseDate, $caseDate); $stmt->execute(); $caseMasterId = (int)$stmt->insert_id; $stmt->close();
$stmt = $db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,1,'PENDING_REVIEW',10,NULL,NULL,'Synthetic pending retardo review')");
$stmt->bind_param('i', $caseMasterId); $stmt->execute(); $stmt->close();
$caseRun();
$casePendingApplications = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision IN (SELECT id FROM op_rh_v2_incidencias_revisiones WHERE id_incidencia_maestro=$caseMasterId)")->fetch_assoc()['n'];
if ($casePendingApplications !== 0) throw new RuntimeException('P10_PENDING_INCIDENCE_APPLIED');

// C. Authorized revision is appended with the effective station policy. This
// synthetic fixture represents Portal3's authorized M06 transition.
$stmt = $db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,2,'ACTIVE',10,10,?,'Synthetic authorized retardo')");
$stmt->bind_param('ii', $caseMasterId, $casePolicy); $stmt->execute(); $caseAuthorizedRevisionId = (int)$stmt->insert_id; $stmt->close();
$stmt = $db->prepare("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='ACTIVE',revision_actual=2 WHERE id=? AND revision_actual=1 AND estado_actual='PENDING_REVIEW'");
$stmt->bind_param('i', $caseMasterId); $stmt->execute(); if ($stmt->affected_rows !== 1) throw new RuntimeException('P10_SYNTHETIC_AUTHORIZATION_TRANSITION_FAILED'); $stmt->close();
$caseAuthorizedBatch = $caseRun();
$caseAfterAuthorization = $caseLatest();
$caseApplication = $db->query("SELECT id,id_incidencia_revision,id_jornada_programada,fecha_jornada_local,estado_aplicacion FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=$caseAuthorizedRevisionId")->fetch_assoc();
$caseAdminLinks = $db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa=".(int)$caseAfterAuthorization['id'])->fetch_assoc();
$caseAdminRead = new ReflectionMethod(new PersistedJourneyReadV2Controller(), 'administrativeEvaluation');
$caseAppliedRead = new ReflectionMethod(new PersistedJourneyReadV2Controller(), 'appliedIncidences');
$caseReadIncidences = $caseAppliedRead->invoke(new PersistedJourneyReadV2Controller(), $db, (int)$caseAfterAuthorization['shift_id'], $caseDate, $caseStation, $caseWorker);
$caseReadEvaluation = $caseAdminRead->invoke(new PersistedJourneyReadV2Controller(), $db, (int)$caseAfterAuthorization['shift_id'], (int)$caseAfterAuthorization['calculation_id'], $caseReadIncidences);
$caseApplicationsAfter = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=".(int)$caseAfterAuthorization['shift_id'])->fetch_assoc()['n'];
if (!$caseApplication || (int)$caseApplication['id_jornada_programada'] !== (int)$caseAfterAuthorization['shift_id']
    || $caseApplication['fecha_jornada_local'] !== $caseDate || $caseApplication['estado_aplicacion'] !== 'APPLIED'
    || $caseApplicationsAfter !== 1 || (int)$caseAdminLinks['n'] !== 1
    || empty($caseReadEvaluation['authorized_lateness']) || empty($caseReadEvaluation['effect_current'])
    || $caseReadEvaluation['automatic_lateness_status'] !== 'PROVISIONAL'
    || (int)($caseReadEvaluation['automatic_lateness_policy_id'] ?? 0) !== $casePolicy
    || (int)($caseReadEvaluation['automatic_lateness_policy_version'] ?? 0) !== 2
    || (int)($caseReadEvaluation['automatic_lateness_policy_workplace_id'] ?? 0) !== $caseStation
    || (int)($caseReadEvaluation['lateness_tolerance_seconds'] ?? 0) !== 1200
    || (int)($caseReadEvaluation['lateness_entry_punch_id'] ?? 0) !== $caseEntryId
    || (int)($caseReadEvaluation['factual_lateness_seconds'] ?? 0) !== 8946
    || $caseReadEvaluation['temporal_entry_status'] !== 'ENTRADA_RECONOCIDA'
    || (int)$caseAfterAuthorization['delta_llegada_segundos'] !== 8946
    || $caseAfterAuthorization['estado_retardo_automatico'] !== 'PROVISIONAL'
    || $caseAfterAuthorization['estado_pareo'] !== $caseBeforeM06['estado_pareo']
    || $caseAfterAuthorization['estado_calculo'] !== $caseBeforeM06['estado_calculo']
    || $caseAfterAuthorization['segundos_trabajados_totales'] !== $caseBeforeM06['segundos_trabajados_totales']) {
    throw new RuntimeException('P10_AUTHORIZED_EFFECT_OR_PROVISIONALITY_INVALID '.json_encode(['batch'=>$caseAuthorizedBatch,'before'=>$caseBeforeM06,'after'=>$caseAfterAuthorization,'application'=>$caseApplication,'admin_read'=>$caseReadEvaluation]));
}

// G. A second canonical batch cycle must reuse the application/evaluation.
$caseAdminCountBeforeReplay = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$caseAfterAuthorization['shift_id'])->fetch_assoc()['n'];
$caseReplayBatch = $caseRun();
$caseAfterReplay = $caseLatest();
$caseApplicationsAfterReplay = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_jornada_programada=".(int)$caseAfterReplay['shift_id'])->fetch_assoc()['n'];
$caseAdminCountAfterReplay = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$caseAfterReplay['shift_id'])->fetch_assoc()['n'];
if ($caseApplicationsAfterReplay !== 1 || $caseAdminCountAfterReplay !== $caseAdminCountBeforeReplay) {
    throw new RuntimeException('P10_AUTHORIZED_REPLAY_NOT_IDEMPOTENT');
}

// H/I. Append a revocation, then let the next automatic cycle reevaluate it.
$stmt = $db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones(id_incidencia_maestro,revision_numero,estado_revision,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11,motivo) VALUES(?,3,'CANCELLED',10,10,?,'Synthetic retardo revocation')");
$stmt->bind_param('ii', $caseMasterId, $casePolicy); $stmt->execute(); $stmt->close();
$stmt = $db->prepare("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='CANCELLED',revision_actual=3 WHERE id=? AND revision_actual=2 AND estado_actual='ACTIVE'");
$stmt->bind_param('i', $caseMasterId); $stmt->execute(); if ($stmt->affected_rows !== 1) throw new RuntimeException('P10_SYNTHETIC_REVOCATION_TRANSITION_FAILED'); $stmt->close();
$caseRevocationBatch = $caseRun();
$caseAfterRevocation = $caseLatest();
$caseReadIncidencesAfterRevoke = $caseAppliedRead->invoke(new PersistedJourneyReadV2Controller(), $db, (int)$caseAfterRevocation['shift_id'], $caseDate, $caseStation, $caseWorker);
$caseReadEvaluationAfterRevoke = $caseAdminRead->invoke(new PersistedJourneyReadV2Controller(), $db, (int)$caseAfterRevocation['shift_id'], (int)$caseAfterRevocation['calculation_id'], $caseReadIncidencesAfterRevoke);
$caseRevokedProjection = array_values(array_filter($caseReadIncidencesAfterRevoke, static fn(array $item): bool => (int)($item['application_id'] ?? 0) === (int)$caseApplication['id']))[0] ?? null;
$caseRawAfter = $db->query("SELECT id,event_uuid,source_timestamp_raw,ocurrido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id IN ($caseEntryId,$caseExitId) ORDER BY id")->fetch_all(MYSQLI_ASSOC);
if (!$caseRevokedProjection || !empty($caseRevokedProjection['effect_is_current'])
    || !empty($caseReadEvaluationAfterRevoke['authorized_lateness']) || !empty($caseReadEvaluationAfterRevoke['effect_current'])
    || (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision=$caseAuthorizedRevisionId")->fetch_assoc()['n'] !== 1
    || $caseRawAfter !== $caseRawBefore
    || (int)$caseAfterRevocation['delta_llegada_segundos'] !== 8946
    || $caseAfterRevocation['estado_retardo_automatico'] !== 'PROVISIONAL') {
    throw new RuntimeException('P10_REVOCATION_OR_RAW_PUNCH_PRESERVATION_FAILED '.json_encode(['batch'=>$caseRevocationBatch,'after'=>$caseAfterRevocation,'projection'=>$caseRevokedProjection,'admin_read'=>$caseReadEvaluationAfterRevoke,'raw_before'=>$caseRawBefore,'raw_after'=>$caseRawAfter]));
}
$caseFalseFalta = (int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=".(int)$caseAfterRevocation['shift_id']." AND estado_evaluacion='FALTA'")->fetch_assoc()['n'];
if ($caseFalseFalta !== 0) throw new RuntimeException('P10_AUTOMATIC_FALTA_CREATED');
echo 'P10_CASE_565_SQL_READBACK '.json_encode([
    'station'=>$caseStation,'worker'=>$caseWorker,'work_date'=>$caseDate,'schedule'=>'06:00-14:00',
    'entry'=>'2026-12-04 08:29:06','exit'=>'2026-12-04 14:55:37','tolerance_seconds'=>1200,
    'level2_window'=>$caseEvidenceWindow,'level2_evidence'=>'NONE_SYNTHETICALLY_ADDED',
    'factual_lateness_seconds'=>(int)$caseAfterRevocation['delta_llegada_segundos'],'between_punches_seconds'=>$caseSeconds,
    'no_incidence'=>['admin_status'=>$caseBeforeM06['estado_evaluacion'],'application_count'=>$caseApplicationsBefore],
    'pending'=>['application_count'=>$casePendingApplications],
    'authorized'=>['application'=>$caseApplication,'read'=>$caseReadEvaluation,'application_count'=>$caseApplicationsAfter],
    'replay'=>['batch'=>$caseReplayBatch['status'],'applications'=>$caseApplicationsAfterReplay,'admin_rows_before'=>$caseAdminCountBeforeReplay,'admin_rows_after'=>$caseAdminCountAfterReplay],
    'revoked'=>['batch'=>$caseRevocationBatch['status'],'projection'=>$caseRevokedProjection,'read'=>$caseReadEvaluationAfterRevoke],
    'raw_punches_unchanged'=>$caseRawBefore===$caseRawAfter,'pairing_state'=>$caseAfterRevocation['estado_pareo'],
    'calculation_state'=>$caseAfterRevocation['estado_calculo'],'worked_seconds'=>$caseAfterRevocation['segundos_trabajados_totales'],
    'lateness_state'=>$caseAfterRevocation['estado_retardo_automatico'],'automatic_falta_count'=>$caseFalseFalta,
], JSON_THROW_ON_ERROR).PHP_EOL;
echo "P10_CASE_565_PASS\n";

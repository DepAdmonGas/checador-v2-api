<?php
declare(strict_types=1);

// P01/P02: canonical batch effects on isolated synthetic M06 source records.
// This fixture is included by v2_m11_lateness_batch_mariadb_tests.php.
$p05EffectsDate = (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('-2 days')->format('Y-m-d');
$p05EffectsWeekday = ['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'][(int)(new DateTimeImmutable($p05EffectsDate, new DateTimeZone('UTC')))->format('N') - 1];
$p05Rules = json_encode([
    'AUTHORIZED_LATENESS' => false,
    'AUTHORIZED_EARLY_DEPARTURE' => true,
    'VACATION' => true,
    'PERMISSION' => true,
    'DISABILITY' => true,
    'OFFICIAL_MISSION' => true,
], JSON_THROW_ON_ERROR);
$db->query("INSERT INTO tb_estaciones(numlista,nombre,estatus) VALUES(991310,'Synthetic P05 effects station',0)");
$p05Physical = (int)$db->insert_id;
$db->query("INSERT INTO op_rh_localidades(numlista,localidad,recuperacion_vapores) VALUES(991310,'Synthetic P05 effects station','')");
$p05Station = (int)$db->insert_id;
$stmt = $db->prepare("INSERT INTO op_rh_v2_localidades_zonas_horarias(id_localidad,timezone_iana,valido_desde) VALUES(?,?,'2020-01-01')");
$stmt->bind_param('is', $p05Station, $zone); $stmt->execute(); $stmt->close();
$stmt = $db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions
    (workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,
     possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,
     early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json)
    VALUES(?,1,'2020-01-01',?,20,60,5,1,'TEST','prompt05-m06-effects-base',10,5,60,?)");
$stmt->bind_param('iss', $p05Station, $zone, $p05Rules); $stmt->execute(); $stmt->close();
$db->query("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,estado,timezone) VALUES('prompt05-m06-effects-device',$p05Physical,'P05 M06 effects',1,'".$db->real_escape_string($zone)."')");
$p05Device = (int)$db->insert_id;
$p05PolicyId = 0;
$p05PolicyVersion = (int)$db->query('SELECT COALESCE(MAX(policy_version),0)+1 AS next_version FROM op_rh_v2_attendance_policy_versions WHERE workplace_id='.(int)$p05Station)->fetch_assoc()['next_version'];
$p05Policy = $db->prepare("INSERT INTO op_rh_v2_attendance_policy_versions
    (workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,
     possible_absence_threshold_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,
     early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes,incidence_authorization_rules_json)
    VALUES(?,?,?,?,20,60,5,1,'TEST',?,10,5,60,?)");
$p05PolicyKey = 'prompt05-m06-effects-v'.$p05PolicyVersion;
$p05Policy->bind_param('iissss', $p05Station, $p05PolicyVersion, $p05EffectsDate, $zone, $p05PolicyKey, $p05Rules);
$p05Policy->execute();
$p05PolicyId = (int)$p05Policy->insert_id;
$p05Policy->close();

$p05CreateWorker = static function (int $workerId, string $label) use ($db, $p05Station, $template, $p05EffectsDate, $p05EffectsWeekday): void {
    if ((int)$db->query("SELECT COUNT(*) n FROM op_rh_personal WHERE id=$workerId")->fetch_assoc()['n'] !== 0) {
        throw new RuntimeException('P05_SYNTHETIC_WORKER_ALREADY_EXISTS '.$workerId);
    }
    $stmt = $db->prepare('INSERT INTO op_rh_personal(id,no_colaborador,id_estacion,nombre_completo,estado) VALUES(?,?,?,?,1)');
    $stmt->bind_param('iiss', $workerId, $workerId, $p05Station, $label);
    $stmt->execute();
    $stmt->close();
    $stmt = $db->prepare("INSERT INTO op_rh_personal_localidad_version(worker_id,workplace_id,valid_from_utc,recorded_at_utc) VALUES(?,?, '2026-01-01 00:00:00','2026-01-01 00:00:00')");
    $stmt->bind_param('ii', $workerId, $p05Station);
    $stmt->execute();
    $stmt->close();
    $stmt = $db->prepare("INSERT INTO op_rh_v2_turnos_asignaciones(id_personal,id_estacion,id_plantilla,tipo_asignacion,dia_semana,valido_desde,es_activo) VALUES(?,?,?,'HABITUAL',?,?,1)");
    $stmt->bind_param('iiiss', $workerId, $p05Station, $GLOBALS['template'], $p05EffectsWeekday, $p05EffectsDate);
    $stmt->execute();
    $stmt->close();
};
$p05CreateWorker(991310, 'P05 authorized early departure');
$p05CreateWorker(991311, 'P05 official mission');

$p05AddPunch = static function (int $workerId, string $uuid, string $localTime) use ($db, $p05EffectsDate, $zone, $p05Device, $p05Physical): int {
    $local = new DateTimeImmutable($p05EffectsDate.' '.$localTime, new DateTimeZone($zone));
    $result = (new PunchEventV2())->registrarPunchEvent($db, [
        'event_uuid' => $uuid,
        'id_dispositivo' => $p05Device,
        'id_estacion_resuelta' => $p05Physical,
        'referencia_externa_personal' => 'prompt05-worker-'.$workerId,
        'id_personal_resuelto' => $workerId,
        'source_timestamp_raw' => $local->format('Y-m-d H:i:s'),
        'source_timezone_reported' => $zone,
        'effective_timezone' => $zone,
        'ocurrido_at_utc' => $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'recibido_at_utc' => gmdate('Y-m-d H:i:s'),
        'processing_status' => 'RECEIVED',
        'metodo_captura' => 'BIOMETRIC',
    ]);
    if (($result['status_code'] ?? null) !== 201) throw new RuntimeException('P05_CANONICAL_PUNCH_INGEST_FAILED '.$workerId);
    return (int)$result['id_insertado'];
};
$p05EarlyEntryUuid = 'p05-early-entry-'.bin2hex(random_bytes(8));
$p05EarlyExitUuid = 'p05-early-exit-'.bin2hex(random_bytes(8));
$p05EarlyEntryId = $p05AddPunch(991310, $p05EarlyEntryUuid, '06:00:00');
$p05EarlyExitId = $p05AddPunch(991310, $p05EarlyExitUuid, '13:00:00');

// This legacy M06 effect regression also asserts the factual early-departure
// delta. Supply Level 2 evidence through the same canonical telemetry/sidecar
// writers used by the integrated journey fixtures, while keeping operational
// coverage INCOMPLETE (the long telemetry gap is intentional).
$p05Generation = 'prompt05-m06-effects-generation';
$p05WindowFrom = (new DateTimeImmutable($p05EffectsDate.' 00:00:00', new DateTimeZone('UTC')))->modify('-1 day');
$p05WindowTo = (new DateTimeImmutable($p05EffectsDate.' 00:00:00', new DateTimeZone('UTC')))->modify('+1 day +1 hour');
$p05GenerationStart = $p05WindowFrom->format('Y-m-d H:i:s');
$p05DeviceUuid = (string)$db->query('SELECT uuid_dispositivo FROM op_rh_v2_dispositivos WHERE id='.(int)$p05Device)->fetch_assoc()['uuid_dispositivo'];
$stmt = $db->prepare("INSERT INTO op_rh_v2_dispositivo_generaciones
    (id_dispositivo,device_uuid,device_generation,estado,registrado_at_utc)
    VALUES(?,?,?,'ACTIVE',?)");
$stmt->bind_param('isss', $p05Device, $p05DeviceUuid, $p05Generation, $p05GenerationStart);
$stmt->execute();
$stmt->close();
$p05Level2 = new Level2ServerService();
$p05Assignment = $p05Level2->registrarAsignacionEstacion($db, $p05Device, $p05Physical, $p05GenerationStart);
if (empty($p05Assignment['success'])) throw new RuntimeException('P05_LEVEL2_DEVICE_ASSIGNMENT_FAILED '.json_encode($p05Assignment, JSON_THROW_ON_ERROR));
foreach ([[$p05EarlyEntryId, 1], [$p05EarlyExitId, 2]] as [$punchId, $sequence]) {
    $sidecar = $p05Level2->procesarSecuenciaNivel2($db, $punchId, $p05Device, $p05Generation, $sequence);
    if (empty($sidecar['success'])) throw new RuntimeException('P05_LEVEL2_SIDECAR_FAILED '.json_encode(['sequence'=>$sequence,'result'=>$sidecar], JSON_THROW_ON_ERROR));
}
$p05HealthyTelemetry = ['application_running'=>true,'sdk_initialized'=>true,'sensor_connected'=>true,'capture_thread_alive'=>true,'queue_writable'=>true];
$p05FirstObservation = $p05WindowFrom->format('Y-m-d H:i:s');
$p05TelemetryFirst = $p05Level2->registrarTelemetria($db, $p05Device, $p05Generation, 1, $p05FirstObservation, 100, 'CONNECTED', 'SYNCED', $p05HealthyTelemetry, $p05FirstObservation);
if (empty($p05TelemetryFirst['success'])) throw new RuntimeException('P05_LEVEL2_INITIAL_TELEMETRY_FAILED '.json_encode($p05TelemetryFirst, JSON_THROW_ON_ERROR));
$p05Captured = ['captured_through_sequence'=>2,'delivery_evidence'=>[
    'version'=>1,
    'acked_through_sequence'=>2,
    'accepted_manifest_sha256'=>hash('sha256', "1:$p05EarlyEntryUuid\n2:$p05EarlyExitUuid\n"),
    'unresolved'=>[],
]];
$p05FrontierAt = max(gmdate('Y-m-d H:i:s'), $p05WindowTo->format('Y-m-d H:i:s'));
// If execution happens exactly at the window boundary, keep the observation
// strictly later so it can serve as capture-boundary evidence.
if ($p05FrontierAt <= $p05WindowTo->format('Y-m-d H:i:s')) {
    $p05FrontierAt = $p05WindowTo->modify('+1 second')->format('Y-m-d H:i:s');
}
$p05TelemetryFrontier = $p05Level2->registrarTelemetria($db, $p05Device, $p05Generation, 2, $p05FrontierAt, 100, 'CONNECTED', 'SYNCED', $p05HealthyTelemetry + $p05Captured, $p05FrontierAt);
if (empty($p05TelemetryFrontier['success'])) throw new RuntimeException('P05_LEVEL2_FRONTIER_TELEMETRY_FAILED '.json_encode($p05TelemetryFrontier, JSON_THROW_ON_ERROR));

$p05CreateIncidence = static function (int $workerId, string $type, string $tag) use ($db, $p05EffectsDate, $p05PolicyId): array {
    $uuid = 'p05-'.$tag.'-'.bin2hex(random_bytes(8));
    $stmt = $db->prepare("INSERT INTO op_rh_v2_incidencias_maestro
        (uuid_incidencia,id_personal,tipo_incidencia,alcance_incidencia,fecha_inicio_local,fecha_fin_local,estado_actual,revision_actual)
        VALUES(?,?,?,'WORKER',?,?,'ACTIVE',1)");
    $stmt->bind_param('sisss', $uuid, $workerId, $type, $p05EffectsDate, $p05EffectsDate);
    $stmt->execute();
    $masterId = (int)$stmt->insert_id;
    $stmt->close();
    $reason = 'Synthetic authorized '.$tag.' for isolated P05 validation';
    $createdBy = 10;
    $approvedBy = 11;
    $stmt = $db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones
        (id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11)
        VALUES(?,1,'ACTIVE',?,?,?,?)");
    $stmt->bind_param('isiii', $masterId, $reason, $createdBy, $approvedBy, $p05PolicyId);
    $stmt->execute();
    $revisionId = (int)$stmt->insert_id;
    $stmt->close();
    return ['master_id'=>$masterId,'revision_id'=>$revisionId,'reason'=>$reason];
};
$p05EarlyIncidence = $p05CreateIncidence(991310, 'AUTHORIZED_EARLY_DEPARTURE', 'early-departure');
$p05MissionIncidence = $p05CreateIncidence(991311, 'OFFICIAL_MISSION', 'official-mission');

$p05Run = static function () use ($root, $db, $p05Station, $p05EffectsDate): array {
    $bounds = [['station'=>$p05Station,'from'=>$p05EffectsDate,'to'=>$p05EffectsDate]];
    $key = hash('sha256', 'prompt05-m06-effects-'.$p05Station.'-'.$p05EffectsDate);
    $seed = new JourneyBatchCheckpoint($root, $key);
    $seed->save(['cursor'=>['bounds'=>$bounds,'date'=>$p05EffectsDate,'index'=>0,'worker'=>0],'cycle'=>1,'blocked'=>0,'ready'=>0]);
    $seed->close();
    $checkpoint = new JourneyBatchCheckpoint($root, $key);
    ob_start();
    try {
        $exitCode = journeyBatchRunCycle($db, ['service_id'=>'journey-local','automatic_lateness_from_local_date'=>$p05EffectsDate], [$p05Station], $p05EffectsDate, true, false, $checkpoint);
        $output = json_decode((string)ob_get_clean(), true, 128, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        if (ob_get_level() > 0) ob_end_clean();
        throw $e;
    }
    if ($exitCode !== 0) throw new RuntimeException('P05_M06_BATCH_CYCLE_FAILED '.json_encode($output, JSON_THROW_ON_ERROR));
    return $output;
};
$p05Latest = static function (int $workerId) use ($db, $p05Station, $p05EffectsDate): ?array {
    $stmt = $db->prepare("SELECT e.*,j.id shift_id,c.id calculation_id,c.estado_calculo,c.segundos_trabajados_totales,
            p.estado_pareo,s.delta_salida_segundos
        FROM op_rh_v2_evaluaciones_administrativas e
        JOIN op_rh_v2_jornadas_programadas j ON j.id=e.id_jornada_programada
        JOIN op_rh_v2_calculos_jornada c ON c.id=e.id_calculo_jornada
        JOIN op_rh_v2_pareos_jornada p ON p.id=c.id_pareo_jornada
        LEFT JOIN op_rh_v2_calculos_segmentos s ON s.id_calculo_jornada=c.id
        WHERE e.id_personal=? AND e.id_estacion=? AND e.fecha_jornada_local=?
        ORDER BY e.revision_numero DESC,e.id DESC LIMIT 1");
    $stmt->bind_param('iis', $workerId, $p05Station, $p05EffectsDate);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
};

$p05FirstRun = $p05Run();
$p05Level2Readback = $db->query("SELECT id,window_from_utc,window_to_utc,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status,canonical_evidence_json FROM op_rh_v2_level2_window_evaluations WHERE id_estacion=".(int)$p05Physical." ORDER BY id DESC LIMIT 1")->fetch_assoc();
$p05Level2Evidence = json_decode((string)($p05Level2Readback['canonical_evidence_json'] ?? ''), true);
$p05Level2Readback['capture_frontiers'] = $p05Level2Evidence['capture_frontiers'] ?? null;
unset($p05Level2Readback['canonical_evidence_json']);
echo 'P05_LEVEL2_EVIDENCE_READBACK '.json_encode($p05Level2Readback, JSON_UNESCAPED_SLASHES).PHP_EOL;
$p05Early = $p05Latest(991310);
$p05Mission = $p05Latest(991311);
$p05EarlyApplication = $db->query("SELECT a.id,a.id_incidencia_revision,a.id_jornada_programada,a.fecha_jornada_local,a.estado_aplicacion
    FROM op_rh_v2_incidencias_aplicaciones a WHERE a.id_incidencia_revision=".(int)$p05EarlyIncidence['revision_id'])->fetch_assoc();
$p05MissionApplication = $db->query("SELECT a.id,a.id_incidencia_revision,a.id_jornada_programada,a.fecha_jornada_local,a.estado_aplicacion
    FROM op_rh_v2_incidencias_aplicaciones a WHERE a.id_incidencia_revision=".(int)$p05MissionIncidence['revision_id'])->fetch_assoc();
$p05RawBefore = $db->query("SELECT event_uuid,source_timestamp_raw,ocurrido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id IN ($p05EarlyEntryId,$p05EarlyExitId) ORDER BY id")->fetch_all(MYSQLI_ASSOC);
$p05EarlyRawCount = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=991310')->fetch_assoc()['n'];
$p05MissionRawCount = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=991311')->fetch_assoc()['n'];
$p05EarlyLinks = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)($p05Early['id'] ?? 0))->fetch_assoc()['n'];
$p05MissionLinks = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)($p05Mission['id'] ?? 0))->fetch_assoc()['n'];
if (!$p05Early || $p05Early['estado_evaluacion'] !== 'EARLY_DEPARTURE_AUTHORIZED'
    || !$p05EarlyApplication || $p05EarlyApplication['estado_aplicacion'] !== 'APPLIED'
    || (int)$p05EarlyApplication['id_jornada_programada'] !== (int)$p05Early['shift_id']
    || $p05Early['delta_salida_segundos'] === null || (int)$p05Early['delta_salida_segundos'] !== -3600
    || $p05EarlyRawCount !== 2 || count($p05RawBefore) !== 2 || $p05EarlyLinks !== 1
    || !$p05Mission || $p05Mission['estado_evaluacion'] !== 'OFFICIAL_MISSION_APPLIED'
    || !$p05MissionApplication || $p05MissionApplication['estado_aplicacion'] !== 'APPLIED'
    || (int)$p05MissionApplication['id_jornada_programada'] !== (int)$p05Mission['shift_id']
    || $p05MissionRawCount !== 0 || $p05MissionLinks !== 1
    || ($p05Mission['segundos_trabajados_totales'] !== null && (int)$p05Mission['segundos_trabajados_totales'] !== 0)) {
    throw new RuntimeException('P01_P02_BATCH_APPLICATION_READBACK_FAILED '.json_encode([
        'batch'=>$p05FirstRun,'early'=>$p05Early,'early_application'=>$p05EarlyApplication,
        'mission'=>$p05Mission,'mission_application'=>$p05MissionApplication,'raw_before'=>$p05RawBefore,
        'raw_counts'=>[$p05EarlyRawCount,$p05MissionRawCount],'links'=>[$p05EarlyLinks,$p05MissionLinks],
    ], JSON_THROW_ON_ERROR));
}

$p05EarlyEvalCountBeforeReplay = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.(int)$p05Early['shift_id'])->fetch_assoc()['n'];
$p05EarlyAppCountBeforeReplay = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.(int)$p05EarlyIncidence['revision_id'])->fetch_assoc()['n'];
$p05MissionEvalCountBeforeReplay = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.(int)$p05Mission['shift_id'])->fetch_assoc()['n'];
$p05MissionAppCountBeforeReplay = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.(int)$p05MissionIncidence['revision_id'])->fetch_assoc()['n'];
$p05Run();
if ((int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.(int)$p05Early['shift_id'])->fetch_assoc()['n'] !== $p05EarlyEvalCountBeforeReplay
    || (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.(int)$p05EarlyIncidence['revision_id'])->fetch_assoc()['n'] !== $p05EarlyAppCountBeforeReplay
    || (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada='.(int)$p05Mission['shift_id'])->fetch_assoc()['n'] !== $p05MissionEvalCountBeforeReplay
    || (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.(int)$p05MissionIncidence['revision_id'])->fetch_assoc()['n'] !== $p05MissionAppCountBeforeReplay) {
    throw new RuntimeException('P01_P02_BATCH_REPLAY_NOT_IDEMPOTENT');
}
echo 'P01_EARLY_DEPARTURE_BATCH_PASS '.json_encode(['evaluation'=>$p05Early,'application'=>$p05EarlyApplication,'raw'=>$p05RawBefore,'replay_evaluation_count'=>$p05EarlyEvalCountBeforeReplay,'replay_application_count'=>$p05EarlyAppCountBeforeReplay], JSON_UNESCAPED_SLASHES).PHP_EOL;
echo 'P02_OFFICIAL_MISSION_BATCH_PASS '.json_encode(['evaluation'=>$p05Mission,'application'=>$p05MissionApplication,'raw_count'=>$p05MissionRawCount,'worked_seconds'=>$p05Mission['segundos_trabajados_totales'],'replay_evaluation_count'=>$p05MissionEvalCountBeforeReplay,'replay_application_count'=>$p05MissionAppCountBeforeReplay], JSON_UNESCAPED_SLASHES).PHP_EOL;

// Revoke only through a new immutable M06 revision; the batch must retain the
// historical application and remove its current evaluation projection.
$p05CancelReason = 'Synthetic P01 revocation after authorized early departure';
$p05Creator = 10;
$p05Approver = 11;
$stmt = $db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones
    (id_incidencia_maestro,revision_numero,estado_revision,motivo,creado_por_usuario_id,aprobado_por_usuario_id,id_politica_m11)
    VALUES(?,2,'CANCELLED',?,?,?,?)");
$stmt->bind_param('isiii', $p05EarlyIncidence['master_id'], $p05CancelReason, $p05Creator, $p05Approver, $p05PolicyId);
$stmt->execute();
$stmt->close();
$stmt = $db->prepare("UPDATE op_rh_v2_incidencias_maestro SET estado_actual='CANCELLED',revision_actual=2 WHERE id=? AND revision_actual=1 AND estado_actual='ACTIVE'");
$stmt->bind_param('i', $p05EarlyIncidence['master_id']);
$stmt->execute();
if ($stmt->affected_rows !== 1) throw new RuntimeException('P01_REVOCATION_FIXTURE_TRANSITION_FAILED');
$stmt->close();
$p05Run();
$p05EarlyAfterRevoke = $p05Latest(991310);
$p05HistoricalApplicationCount = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_incidencias_aplicaciones WHERE id_incidencia_revision='.(int)$p05EarlyIncidence['revision_id'].' AND id_jornada_programada='.(int)$p05Early['shift_id'])->fetch_assoc()['n'];
$p05CurrentLinksAfterRevoke = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa='.(int)($p05EarlyAfterRevoke['id'] ?? 0))->fetch_assoc()['n'];
$p05RawAfterRevoke = $db->query("SELECT event_uuid,source_timestamp_raw,ocurrido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id IN ($p05EarlyEntryId,$p05EarlyExitId) ORDER BY id")->fetch_all(MYSQLI_ASSOC);
if (!$p05EarlyAfterRevoke || $p05EarlyAfterRevoke['estado_evaluacion'] !== 'REVIEW_REQUIRED'
    || $p05HistoricalApplicationCount !== 1 || $p05CurrentLinksAfterRevoke !== 0
    || $p05RawAfterRevoke !== $p05RawBefore
    || (int)$p05EarlyAfterRevoke['delta_salida_segundos'] !== -3600) {
    throw new RuntimeException('P01_REVOCATION_REEVALUATION_FAILED '.json_encode([
        'evaluation'=>$p05EarlyAfterRevoke,'historical_applications'=>$p05HistoricalApplicationCount,
        'current_links'=>$p05CurrentLinksAfterRevoke,'raw_before'=>$p05RawBefore,'raw_after'=>$p05RawAfterRevoke,
    ], JSON_THROW_ON_ERROR));
}
echo 'P01_REVOCATION_BATCH_PASS '.json_encode(['evaluation'=>$p05EarlyAfterRevoke,'historical_application_count'=>$p05HistoricalApplicationCount,'current_incidence_links'=>$p05CurrentLinksAfterRevoke,'raw_unchanged'=>$p05RawBefore===$p05RawAfterRevoke], JSON_UNESCAPED_SLASHES).PHP_EOL;

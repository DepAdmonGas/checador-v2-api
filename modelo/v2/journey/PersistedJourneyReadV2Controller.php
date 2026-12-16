<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/BD.php';
require_once __DIR__ . '/../Portal3JwtAuthHelper.php';
require_once __DIR__ . '/../shift/JourneyReadAuthorizationService.php';
require_once __DIR__ . '/../shift/WorkplaceTimezoneAuthorityService.php';

/** Read-only API boundary for already-persisted Journey calculations. */
final class PersistedJourneyReadV2Controller
{
    private const MAX_RANGE_DAYS = 62;
    private const DEFAULT_PAGE_SIZE = 50;
    private const MAX_PAGE_SIZE = 200;

    public function handleList(): void
    {
        $this->headers();
        $bd = new BD();
        $db = $bd->conectarBD();
        try {
            $auth = Portal3JwtAuthHelper::validateToken($db, $_SERVER['HTTP_AUTHORIZATION'] ?? '');
            if (!($auth['valid'] ?? false)) {
                $this->error((int)($auth['code'] ?? 401), (string)($auth['status'] ?? 'UNAUTHORIZED'));
                return;
            }
            $authorization = JourneyReadAuthorizationService::authorize($db, $auth);
            if (!($authorization['success'] ?? false)) {
                $this->error((int)($authorization['code'] ?? 403), (string)($authorization['status'] ?? 'FUNCTION_PERMISSION_DENIED'));
                return;
            }

            $workplaceId = $this->positiveInt($_GET['workplace_id'] ?? null);
            $workerRaw = $_GET['worker_id'] ?? null;
            $workerProvided = $workerRaw !== null && !(is_string($workerRaw) && trim($workerRaw) === '');
            $workerId = $workerProvided ? $this->positiveInt($workerRaw) : null;
            $from = trim((string)($_GET['from'] ?? ''));
            $to = trim((string)($_GET['to'] ?? ''));
            $status = isset($_GET['status']) && trim((string)$_GET['status']) !== ''
                ? strtoupper(trim((string)$_GET['status'])) : null;
            $page = $this->positiveInt($_GET['page'] ?? 1);
            $perPage = $this->positiveInt($_GET['per_page'] ?? self::DEFAULT_PAGE_SIZE);
            $allowedStatuses = ['CALCULATED', 'PARTIAL_DATA', 'PENDING_SYNC', 'AMBIGUOUS', 'WORKPLACE_MISMATCH',
                'UNMATCHED_NO_PUNCHES', 'INVALID_INTERVAL', 'DAY_OFF_RECORDED', 'UNSCHEDULED_RECORDED', 'UNKNOWN_SCHEDULE'];
            if ($workplaceId === null || ($workerProvided && $workerId === null) || $page === null || $perPage === null
                || $perPage > self::MAX_PAGE_SIZE || !$this->validDate($from) || !$this->validDate($to) || $to < $from
                || (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= self::MAX_RANGE_DAYS
                || ($status !== null && !in_array($status, $allowedStatuses, true))) {
                $this->error(400, 'INVALID_QUERY');
                return;
            }
            $stations = JourneyReadAuthorizationService::restrictStationScope(
                $authorization['authorized_stations'] ?? [], $workplaceId
            );
            if ($stations === null) {
                $this->error(403, 'STATION_SCOPE_DENIED');
                return;
            }
            if ($workerId !== null) {
                $worker = $this->one($db, 'SELECT id FROM op_rh_personal WHERE id = ? LIMIT 1', 'i', [$workerId]);
                if ($worker === null) {
                    $this->error(404, 'WORKER_NOT_FOUND');
                    return;
                }
            }

            $where = 'c.id_estacion = ? AND c.fecha_jornada_local BETWEEN ? AND ?';
            $params = [$workplaceId, $from, $to];
            $types = 'iss';
            if ($workerId !== null) { $where .= ' AND c.id_personal = ?'; $params[] = $workerId; $types .= 'i'; }
            if ($status !== null) { $where .= ' AND c.estado_calculo = ?'; $params[] = $status; $types .= 's'; }
            $latest = 'SELECT MAX(id) latest_id FROM op_rh_v2_calculos_jornada WHERE id_estacion = ? AND fecha_jornada_local BETWEEN ? AND ? GROUP BY id_jornada_programada';
            $countSql = "SELECT COUNT(*) total FROM op_rh_v2_calculos_jornada c JOIN ($latest) latest ON latest.latest_id = c.id WHERE $where";
            $countParams = [$workplaceId, $from, $to, ...$params];
            $countTypes = 'iss' . $types;
            $count = $this->one($db, $countSql, $countTypes, $countParams);
            if ($count === null) { $this->error(503, 'SOURCE_UNAVAILABLE'); return; }
            $total = (int)$count['total'];

            // Coverage is measured against API-owned scheduled journeys, not inferred from
            // the absence of result rows. The optional status filter applies only to the
            // returned evaluation collection, not to these coverage counts.
            $scheduleWhere = 'id_estacion = ? AND fecha_jornada_local BETWEEN ? AND ?';
            $scheduleParams = [$workplaceId, $from, $to];
            $scheduleTypes = 'iss';
            if ($workerId !== null) { $scheduleWhere .= ' AND id_personal = ?'; $scheduleParams[] = $workerId; $scheduleTypes .= 'i'; }
            $scheduledCount = $this->one($db, "SELECT COUNT(*) total FROM op_rh_v2_jornadas_programadas WHERE $scheduleWhere", $scheduleTypes, $scheduleParams);
            $coverageLatestWhere = 'id_estacion = ? AND fecha_jornada_local BETWEEN ? AND ?';
            $coverageParams = [$workplaceId, $from, $to];
            $coverageTypes = 'iss';
            if ($workerId !== null) { $coverageLatestWhere .= ' AND id_personal = ?'; $coverageParams[] = $workerId; $coverageTypes .= 'i'; }
            $coverageLatest = "SELECT MAX(id) latest_id FROM op_rh_v2_calculos_jornada WHERE $coverageLatestWhere GROUP BY id_jornada_programada";
            $evaluatedCount = $this->one($db, "SELECT COUNT(*) total FROM ($coverageLatest) evaluated", $coverageTypes, $coverageParams);
            if ($scheduledCount === null || $evaluatedCount === null) { $this->error(503, 'SOURCE_UNAVAILABLE'); return; }
            $scheduledTotal = (int)$scheduledCount['total'];
            $evaluatedTotal = (int)$evaluatedCount['total'];
            $coverageConsistent = $evaluatedTotal <= $scheduledTotal;
            $coverageStatus = !$coverageConsistent ? 'UNDETERMINED'
                : ($scheduledTotal === 0 ? 'NOT_SCHEDULED'
                    : ($evaluatedTotal === 0 ? 'NOT_EVALUATED'
                        : ($evaluatedTotal < $scheduledTotal ? 'PARTIALLY_EVALUATED' : 'EVALUATED')));
            $notEvaluatedTotal = $coverageConsistent ? $scheduledTotal - $evaluatedTotal : null;
            $offset = ($page - 1) * $perPage;

            $sql = "SELECT c.id AS internal_calc_id, c.id_jornada_programada, c.id_pareo_jornada,
                    c.id_personal, p.nombre_completo worker_name, p.no_colaborador employee_number,
                    c.id_estacion workplace_id, l.localidad workplace_name, c.fecha_jornada_local work_date,
                    c.estado_calculo status, c.revision_numero revision_number,
                    c.version_algoritmo_calculo algorithm_version, c.segundos_programados_totales scheduled_seconds,
                    c.segundos_trabajados_totales worked_seconds, c.segundos_candidatos_fuera_horario outside_seconds,
                    c.fingerprint_ejecucion evaluation_ref, c.creado_at_utc calculated_at_utc,
                    jp.tipo_jornada schedule_type, jp.scheduled_start_utc, jp.scheduled_end_utc,
                    jp.timezone_local timezone, tp.nombre shift_name,
                    ps.id_marcacion_entrada entry_id, ps.id_marcacion_salida exit_id,
                    me.ocurrido_at_utc entry_utc, me.source_timestamp_raw entry_raw,
                    me.metodo_captura entry_method, me.id_dispositivo entry_device_id, me.event_uuid entry_uuid,
                    ms.ocurrido_at_utc exit_utc, ms.source_timestamp_raw exit_raw,
                    ms.metodo_captura exit_method, ms.id_dispositivo exit_device_id, ms.event_uuid exit_uuid
                FROM op_rh_v2_calculos_jornada c
                JOIN ($latest) latest ON latest.latest_id = c.id
                LEFT JOIN op_rh_v2_jornadas_programadas jp ON jp.id = c.id_jornada_programada
                LEFT JOIN op_rh_personal p ON p.id = c.id_personal
                LEFT JOIN op_rh_localidades l ON l.id = c.id_estacion
                LEFT JOIN op_rh_v2_turnos_plantillas tp ON tp.id = jp.id_plantilla_origen
                LEFT JOIN op_rh_v2_pareos_segmentos ps ON ps.id_pareo_jornada = c.id_pareo_jornada AND ps.ordinal_segmento = 1
                LEFT JOIN op_rh_v2_marcaciones_crudas me ON me.id = ps.id_marcacion_entrada
                LEFT JOIN op_rh_v2_marcaciones_crudas ms ON ms.id = ps.id_marcacion_salida
                WHERE $where ORDER BY c.fecha_jornada_local DESC, p.nombre_completo ASC, c.fingerprint_ejecucion ASC LIMIT ? OFFSET ?";
            $rowsParams = [$workplaceId, $from, $to, ...$params, $perPage, $offset];
            $rowsTypes = 'iss' . $types . 'ii';
            $rows = $this->all($db, $sql, $rowsTypes, $rowsParams);
            if ($rows === null) { $this->error(503, 'SOURCE_UNAVAILABLE'); return; }

            $journeys = [];
            foreach ($rows as $row) {
                try { $timezone = (new WorkplaceTimezoneAuthorityService($db))->resolve($workplaceId, (string)$row['work_date']); }
                catch (Throwable) { $timezone = null; }
                $calcId = (int)$row['internal_calc_id'];
                $pareoId = (int)($row['id_pareo_jornada'] ?? 0);
                $programadaId = (int)($row['id_jornada_programada'] ?? 0);
                $segments = $this->segments($db, $calcId, $timezone);
                $punches = $this->punches($db, $pareoId);
                $incidences = $this->appliedIncidences(
                    $db,
                    $programadaId,
                    (string)$row['work_date'],
                    (int)$row['workplace_id'],
                    (int)$row['id_personal']
                );
                $administrativeEvaluation = $this->administrativeEvaluation(
                    $db, $programadaId, $calcId, $incidences
                );
                if ($segments === null || $punches === null || $incidences === null || $administrativeEvaluation === false) {
                    $this->error(503, 'SOURCE_UNAVAILABLE'); return;
                }
                $isPartial = $timezone === null;
                $journeys[] = [
                    'evaluation_ref' => (string)$row['evaluation_ref'],
                    'worker_id' => (int)$row['id_personal'],
                    'worker_name' => (string)($row['worker_name'] ?? ''),
                    'employee_number' => $row['employee_number'] !== null ? (string)$row['employee_number'] : null,
                    'workplace_id' => (int)$row['workplace_id'], 'workplace_name' => (string)($row['workplace_name'] ?? ''),
                    'work_date' => (string)$row['work_date'], 'status' => (string)$row['status'],
                    'revision_number' => (int)$row['revision_number'], 'algorithm_version' => (string)$row['algorithm_version'],
                    'scheduled_seconds' => $row['scheduled_seconds'] !== null ? (int)$row['scheduled_seconds'] : null,
                    'worked_seconds' => $row['worked_seconds'] !== null ? (int)$row['worked_seconds'] : null,
                    'outside_seconds' => $row['outside_seconds'] !== null ? (int)$row['outside_seconds'] : null,
                    'calculated_at_utc' => (string)$row['calculated_at_utc'], 'timezone' => $timezone,
                    'schedule_type' => (string)($row['schedule_type'] ?? ''),
                    'scheduled_start_utc' => $row['scheduled_start_utc'] ?? null,
                    'scheduled_end_utc' => $row['scheduled_end_utc'] ?? null,
                    'shift_name' => (string)($row['shift_name'] ?? ''),
                    'entry_utc' => $row['entry_utc'] ?? null, 'entry_raw' => $row['entry_raw'] ?? null,
                    'entry_method' => $row['entry_method'] ?? null, 'entry_device_id' => $row['entry_device_id'] !== null ? (int)$row['entry_device_id'] : null,
                    'entry_event_uuid' => $row['entry_uuid'] ?? null,
                    'exit_utc' => $row['exit_utc'] ?? null, 'exit_raw' => $row['exit_raw'] ?? null,
                    'exit_method' => $row['exit_method'] ?? null, 'exit_device_id' => $row['exit_device_id'] !== null ? (int)$row['exit_device_id'] : null,
                    'exit_event_uuid' => $row['exit_uuid'] ?? null,
                    'seconds_lateness' => array_sum(array_map(static fn(array $segment): int => max(0, (int)($segment['delta_llegada_segundos'] ?? 0)), $segments)),
                    'seconds_early_departure' => array_sum(array_map(static fn(array $segment): int => max(0, (int)($segment['delta_salida_segundos'] ?? 0)), $segments)),
                    'segments' => $segments, 'raw_punches' => $punches, 'incidences' => $incidences,
                    'administrative_evaluation' => $administrativeEvaluation,
                    'projection_state' => $isPartial ? 'PARTIAL' : 'COMPLETE',
                ];
            }
            $totalPages = $total === 0 ? 0 : (int)ceil($total / $perPage);
            $pagePartial = count(array_filter($journeys, static fn(array $item): bool => ($item['projection_state'] ?? '') !== 'COMPLETE')) > 0;
            $pagePartial = $pagePartial || !$coverageConsistent;
            $this->success([
                'query' => ['workplace_id' => $workplaceId, 'from' => $from, 'to' => $to, 'worker_id' => $workerId, 'status' => $status,
                    'page' => $page, 'per_page' => $perPage],
                'pagination' => ['page' => $page, 'per_page' => $perPage, 'total_records' => $total,
                    'total_pages' => $totalPages, 'has_more' => $page < $totalPages,
                    'complete' => ($total === 0 || $page >= $totalPages) && !$pagePartial, 'consistency' => 'PER_PAGE_READ'],
                'projection_status' => !$coverageConsistent ? 'PARTIAL' : ($total === 0 ? 'EMPTY' : ($pagePartial ? 'PARTIAL' : 'COMPLETE')),
                'evaluation_coverage' => [
                    'scheduled_journeys' => $scheduledTotal,
                    'evaluated_journeys' => $evaluatedTotal,
                    'not_evaluated_journeys' => $notEvaluatedTotal,
                    'status' => $coverageStatus,
                    'evidence' => 'CANONICAL_SCHEDULE_AND_LATEST_PERSISTED_CALCULATION_COUNTS',
                ],
                'journeys' => $journeys,
            ]);
        } catch (Throwable) {
            $this->error(503, 'SOURCE_UNAVAILABLE');
        } finally {
            $bd->desconectarBD($db);
        }
    }

    private function segments(mysqli $db, int $calcId, ?string $timezone): ?array
    {
        $rows = $this->all($db, 'SELECT cs.ordinal_segmento, cs.tipo_segmento, cs.estado_segmento,
            cs.segundos_programados, cs.segundos_trabajados, cs.delta_llegada_segundos, cs.delta_salida_segundos,
            ps.estado_segmento pareo_estado_segmento, me.ocurrido_at_utc seg_entry_utc, me.source_timestamp_raw seg_entry_raw,
            me.event_uuid seg_entry_uuid, ms.ocurrido_at_utc seg_exit_utc, ms.source_timestamp_raw seg_exit_raw, ms.event_uuid seg_exit_uuid
            FROM op_rh_v2_calculos_segmentos cs LEFT JOIN op_rh_v2_pareos_segmentos ps ON ps.id = cs.id_pareo_segmento
            LEFT JOIN op_rh_v2_marcaciones_crudas me ON me.id = ps.id_marcacion_entrada
            LEFT JOIN op_rh_v2_marcaciones_crudas ms ON ms.id = ps.id_marcacion_salida
            WHERE cs.id_calculo_jornada = ? ORDER BY cs.ordinal_segmento ASC', 'i', [$calcId]);
        if ($rows === null) return null;
        return array_map(static function (array $r): array {
            foreach (['ordinal_segmento','segundos_programados','segundos_trabajados','delta_llegada_segundos','delta_salida_segundos'] as $key) {
                if ($r[$key] !== null) $r[$key] = (int)$r[$key];
            }
            return $r;
        }, $rows);
    }

    private function punches(mysqli $db, int $pareoId): ?array
    {
        if ($pareoId < 1) return [];
        return $this->all($db, 'SELECT pma.rol_marcacion, mc.event_uuid, mc.ocurrido_at_utc, mc.source_timestamp_raw,
            mc.id_dispositivo, mc.metodo_captura, mc.processing_status FROM op_rh_v2_pareos_marcaciones_asociadas pma
            JOIN op_rh_v2_marcaciones_crudas mc ON mc.id = pma.id_marcacion_cruda
            WHERE pma.id_pareo_jornada = ? ORDER BY mc.ocurrido_at_utc ASC, mc.event_uuid ASC', 'i', [$pareoId]);
    }

    private function appliedIncidences(mysqli $db, int $programadaId, string $workDate, int $workplaceId, int $workerId): ?array
    {
        if ($programadaId < 1) return [];
        $rows = $this->all($db, 'SELECT ia.id, ia.id_incidencia_revision, ia.fecha_jornada_local, ia.estado_aplicacion,
            im.uuid_incidencia, im.tipo_incidencia, im.estado_actual, im.revision_actual,
            im.id_personal, im.id_estacion, im.alcance_incidencia, im.fecha_inicio_local, im.fecha_fin_local,
            ir.revision_numero, ir.estado_revision, ir.id_politica_m11, ir.creado_por_usuario_id,
            ir.aprobado_por_usuario_id, ir.motivo, p.workplace_id policy_workplace_id,
            p.effective_from_local_date policy_effective_from_local_date, p.incidence_authorization_rules_json,
            (SELECT p2.id FROM op_rh_v2_attendance_policy_versions p2 WHERE p2.workplace_id = p.workplace_id
                AND p2.effective_from_local_date <= im.fecha_inicio_local
                ORDER BY p2.effective_from_local_date DESC, p2.policy_version DESC LIMIT 1) effective_policy_id
            FROM op_rh_v2_incidencias_aplicaciones ia
            LEFT JOIN op_rh_v2_incidencias_revisiones ir ON ir.id = ia.id_incidencia_revision
            LEFT JOIN op_rh_v2_incidencias_maestro im ON im.id = ir.id_incidencia_maestro
            LEFT JOIN op_rh_v2_attendance_policy_versions p ON p.id = ir.id_politica_m11
            WHERE ia.id_jornada_programada = ? ORDER BY ia.fecha_jornada_local ASC, im.uuid_incidencia ASC', 'i', [$programadaId]);
        if ($rows === null) return null;
        $activeRuleTypes = ['AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY'];
        $canonicalTypes = ['AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY','OFFICIAL_MISSION'];
        foreach ($rows as &$row) {
            $isLegacy = ($row['id_politica_m11'] ?? null) === null;
            $rules = null;
            if (!$isLegacy && is_string($row['incidence_authorization_rules_json'] ?? null)) {
                $rules = json_decode($row['incidence_authorization_rules_json'], true);
            }
            $type = (string)($row['tipo_incidencia'] ?? '');
            $rulesValid = $isLegacy;
            if (!$isLegacy && is_array($rules) && !array_is_list($rules)
                && (count($rules) === count($activeRuleTypes) || count($rules) === count($canonicalTypes))) {
                $rulesValid = true;
                foreach ($activeRuleTypes as $activeRuleType) {
                    if (!array_key_exists($activeRuleType, $rules) || !is_bool($rules[$activeRuleType])) { $rulesValid = false; break; }
                }
                if ($rulesValid) {
                    foreach ($rules as $ruleKey => $ruleVal) {
                        if (!in_array($ruleKey, $canonicalTypes, true) || !is_bool($ruleVal)) { $rulesValid = false; break; }
                    }
                }
                if ($rulesValid && !array_key_exists($type, $rules)) $rulesValid = false;
            }
            $actorsValid = (int)($row['creado_por_usuario_id'] ?? 0) > 0
                && (int)($row['aprobado_por_usuario_id'] ?? 0) > 0;
            if (!$isLegacy && $rulesValid && ($rules[$type] ?? null) === true
                && (int)$row['creado_por_usuario_id'] === (int)$row['aprobado_por_usuario_id']) $actorsValid = false;
            $scope = (string)($row['alcance_incidencia'] ?? '');
            $scopeValid = ($scope === 'WORKER' && (int)($row['id_personal'] ?? 0) === $workerId)
                || ($scope === 'WORKPLACE' && (int)($row['id_estacion'] ?? 0) === $workplaceId);
            $revisionCurrent = (string)($row['estado_actual'] ?? '') === 'ACTIVE'
                && (string)($row['estado_revision'] ?? '') === 'ACTIVE'
                && (int)($row['revision_numero'] ?? 0) === (int)($row['revision_actual'] ?? -1);
            $scopeValid = $scopeValid
                && (string)($row['fecha_inicio_local'] ?? '') <= $workDate
                && (string)($row['fecha_fin_local'] ?? '') >= $workDate;
            $policyValid = $isLegacy || (
                (int)($row['policy_workplace_id'] ?? 0) === $workplaceId
                && (string)($row['policy_effective_from_local_date'] ?? '') !== ''
                && (string)$row['policy_effective_from_local_date'] <= (string)($row['fecha_inicio_local'] ?? '')
                && (int)($row['effective_policy_id'] ?? 0) === (int)$row['id_politica_m11']
                && in_array($type, $canonicalTypes, true)
                && $rulesValid
            );
            $current = (string)($row['estado_aplicacion'] ?? '') === 'APPLIED'
                && (string)($row['fecha_jornada_local'] ?? '') === $workDate
                && $revisionCurrent && $scopeValid && $policyValid && ($isLegacy || $actorsValid);
            $row['effect_is_current'] = $current;
            $row['provenance_state'] = $isLegacy ? 'LEGACY_UNPINNED' : ($policyValid && $actorsValid ? 'VALIDATED' : 'INVALID');
            $row['incidence_type'] = $type;
            $row['incidence_status'] = $row['estado_actual'] ?? null;
            $row['application_id'] = (int)$row['id'];
            $row['incidence_revision_id'] = (int)$row['id_incidencia_revision'];
            unset($row['incidence_authorization_rules_json']);
        }
        unset($row);
        return $rows;
    }

    /** Return the canonical persisted M06 result linked to the latest evaluation. */
    private function administrativeEvaluation(mysqli $db, int $shiftId, int $calculationId, array $appliedIncidences = []): array|false|null
    {
        if ($shiftId < 1 || $calculationId < 1) return null;
        $rows = $this->all($db, 'SELECT e.id, e.id_calculo_jornada, e.revision_numero, e.version_algoritmo_admin, e.version_politica,
            e.estado_evaluacion, e.estado_revision_humana, e.revisado_por_usuario_id, e.revisado_por_puesto_id,
            e.motivo_revision_humana, e.creado_at_utc, e.estado_retardo_automatico, e.id_politica_m11,
            e.tolerancia_retardo_segundos, e.id_calculo_segmento_entrada, e.id_marcacion_entrada,
            e.estado_entrada_temporal, e.umbral_posible_falta_segundos,
            entry_segment.delta_llegada_segundos AS factual_lateness_seconds,
            lateness_policy.policy_version AS automatic_lateness_policy_version,
            lateness_policy.workplace_id AS automatic_lateness_policy_workplace_id
            FROM op_rh_v2_evaluaciones_administrativas e
            LEFT JOIN op_rh_v2_calculos_segmentos entry_segment
              ON entry_segment.id = e.id_calculo_segmento_entrada
            LEFT JOIN op_rh_v2_attendance_policy_versions lateness_policy
              ON lateness_policy.id = e.id_politica_m11
            WHERE e.id_jornada_programada = ? AND e.id_calculo_jornada = ?
            ORDER BY e.revision_numero DESC, e.id DESC LIMIT 1', 'ii', [$shiftId, $calculationId]);
        if ($rows === null) return false;
        if ($rows === []) return null;
        $evaluation = $rows[0];
        $evaluationId = (int)$evaluation['id'];
        $administrativeStatus = (string)$evaluation['estado_evaluacion'];
        $links = $this->all($db, 'SELECT ei.id_incidencia_aplicacion, a.estado_aplicacion,
            m.uuid_incidencia, m.tipo_incidencia, m.estado_actual,
            r.id revision_id, r.revision_numero incidence_revision, r.estado_revision,
            r.motivo, r.creado_por_usuario_id, r.aprobado_por_usuario_id, r.creado_at_utc revision_created_at_utc, r.id_politica_m11,
            p.workplace_id policy_workplace_id, p.policy_version, p.incidence_authorization_rules_json
            FROM op_rh_v2_evaluaciones_incidencias ei
            JOIN op_rh_v2_incidencias_aplicaciones a ON a.id = ei.id_incidencia_aplicacion
            JOIN op_rh_v2_incidencias_revisiones r ON r.id = a.id_incidencia_revision
            JOIN op_rh_v2_incidencias_maestro m ON m.id = r.id_incidencia_maestro
            LEFT JOIN op_rh_v2_attendance_policy_versions p ON p.id = r.id_politica_m11
            WHERE ei.id_evaluacion_administrativa = ? ORDER BY ei.id_incidencia_aplicacion ASC',
            'i', [$evaluationId]);
        if ($links === null) return false;
        $incidences = [];
        $applicationEffects = [];
        foreach ($appliedIncidences as $application) {
            $applicationEffects[(int)($application['application_id'] ?? 0)] = $application;
        }
        foreach ($links as $link) {
            $rules = null;
            if (is_string($link['incidence_authorization_rules_json'] ?? null)) {
                $decoded = json_decode($link['incidence_authorization_rules_json'], true);
                $type = (string)$link['tipo_incidencia'];
                $activeRuleTypes = ['AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY'];
                $canonicalTypes = ['AUTHORIZED_LATENESS','AUTHORIZED_EARLY_DEPARTURE','VACATION','PERMISSION','DISABILITY','OFFICIAL_MISSION'];
                $validRules = is_array($decoded) && !array_is_list($decoded)
                    && (count($decoded) === count($activeRuleTypes) || count($decoded) === count($canonicalTypes));
                if ($validRules) {
                    foreach ($activeRuleTypes as $activeRuleType) {
                        if (!array_key_exists($activeRuleType, $decoded) || !is_bool($decoded[$activeRuleType])) {
                            $validRules = false;
                            break;
                        }
                    }
                }
                if ($validRules) {
                    foreach ($decoded as $ruleKey => $ruleVal) {
                        if (!in_array($ruleKey, $canonicalTypes, true) || !is_bool($ruleVal)) {
                            $validRules = false;
                            break;
                        }
                    }
                }
                if ($validRules && in_array($type, $canonicalTypes, true) && array_key_exists($type, $decoded)) {
                    $rules = $decoded;
                }
            }
            $requiresDirection = $rules === null ? null : $rules[(string)$link['tipo_incidencia']];
            $currentApplication = $applicationEffects[(int)$link['id_incidencia_aplicacion']] ?? null;
            $incidences[] = [
                'application_id' => (int)$link['id_incidencia_aplicacion'],
                'application_status' => (string)$link['estado_aplicacion'],
                'effect_is_current' => (bool)($currentApplication['effect_is_current'] ?? false),
                'incidence_uuid' => (string)$link['uuid_incidencia'],
                'type' => (string)$link['tipo_incidencia'],
                'incidence_status' => (string)$link['estado_actual'],
                'revision_id' => (int)$link['revision_id'],
                'revision_number' => (int)$link['incidence_revision'],
                'revision_status' => (string)$link['estado_revision'],
                'reason' => $link['motivo'] === null ? null : (string)$link['motivo'],
                'created_by_user_id' => $link['creado_por_usuario_id'] === null ? null : (int)$link['creado_por_usuario_id'],
                'approved_by_user_id' => $link['aprobado_por_usuario_id'] === null ? null : (int)$link['aprobado_por_usuario_id'],
                'policy_id' => $link['id_politica_m11'] === null ? null : (int)$link['id_politica_m11'],
                'policy_workplace_id' => $link['policy_workplace_id'] === null ? null : (int)$link['policy_workplace_id'],
                'policy_version' => $link['policy_version'] === null ? null : (int)$link['policy_version'],
                'requires_direction_approval' => $requiresDirection,
                'created_at_utc' => $link['revision_created_at_utc'] === null ? null : (string)$link['revision_created_at_utc'],
            ];
        }
        $hasEffectiveType = static function (string $type) use ($incidences): bool {
            foreach ($incidences as $incidence) {
                if (($incidence['type'] ?? null) === $type && ($incidence['effect_is_current'] ?? false) === true) return true;
            }
            return false;
        };
        return [
            'evaluation_id' => $evaluationId,
            'evaluation_revision' => (int)$evaluation['revision_numero'],
            'calculation_revision_id' => (int)$evaluation['id_calculo_jornada'],
            'revision_number' => (int)$evaluation['revision_numero'],
            'algorithm_version' => (string)$evaluation['version_algoritmo_admin'],
            'policy_version' => (string)$evaluation['version_politica'],
            'administrative_status' => $administrativeStatus,
            'automatic_lateness_status' => $evaluation['estado_retardo_automatico'] === null ? null : (string)$evaluation['estado_retardo_automatico'],
            'automatic_lateness_policy_id' => $evaluation['id_politica_m11'] === null ? null : (int)$evaluation['id_politica_m11'],
            'lateness_tolerance_seconds' => $evaluation['tolerancia_retardo_segundos'] === null ? null : (int)$evaluation['tolerancia_retardo_segundos'],
            'lateness_entry_calculation_segment_id' => $evaluation['id_calculo_segmento_entrada'] === null ? null : (int)$evaluation['id_calculo_segmento_entrada'],
            'lateness_entry_punch_id' => $evaluation['id_marcacion_entrada'] === null ? null : (int)$evaluation['id_marcacion_entrada'],
            'factual_lateness_seconds' => $evaluation['factual_lateness_seconds'] === null ? null : (int)$evaluation['factual_lateness_seconds'],
            'automatic_lateness_policy_version' => $evaluation['automatic_lateness_policy_version'] === null ? null : (int)$evaluation['automatic_lateness_policy_version'],
            'automatic_lateness_policy_workplace_id' => $evaluation['automatic_lateness_policy_workplace_id'] === null ? null : (int)$evaluation['automatic_lateness_policy_workplace_id'],
            'temporal_entry_status' => $evaluation['estado_entrada_temporal'] === null ? null : (string)$evaluation['estado_entrada_temporal'],
            'possible_absence_threshold_seconds' => $evaluation['umbral_posible_falta_segundos'] === null ? null : (int)$evaluation['umbral_posible_falta_segundos'],
            'authorized_lateness' => $administrativeStatus === 'AUTHORIZED_LATENESS_APPLIED' && $hasEffectiveType('AUTHORIZED_LATENESS'),
            'authorized_early_departure' => $administrativeStatus === 'EARLY_DEPARTURE_AUTHORIZED' && $hasEffectiveType('AUTHORIZED_EARLY_DEPARTURE'),
            'official_mission_applied' => $administrativeStatus === 'OFFICIAL_MISSION_APPLIED' && $hasEffectiveType('OFFICIAL_MISSION'),
            'effect_current' => ($administrativeStatus === 'AUTHORIZED_LATENESS_APPLIED' && $hasEffectiveType('AUTHORIZED_LATENESS'))
                || ($administrativeStatus === 'EARLY_DEPARTURE_AUTHORIZED' && $hasEffectiveType('AUTHORIZED_EARLY_DEPARTURE'))
                || ($administrativeStatus === 'OFFICIAL_MISSION_APPLIED' && $hasEffectiveType('OFFICIAL_MISSION'))
                || (in_array($administrativeStatus, ['VACATION_APPLIED','PERMISSION_APPLIED','DISABILITY_APPLIED'], true)
                    && count(array_filter($incidences, static fn(array $i): bool => ($i['effect_is_current'] ?? false) === true)) > 0),
            'human_review_status' => (string)$evaluation['estado_revision_humana'],
            'reviewed_by_user_id' => $evaluation['revisado_por_usuario_id'] === null ? null : (int)$evaluation['revisado_por_usuario_id'],
            'reviewed_by_position_id' => $evaluation['revisado_por_puesto_id'] === null ? null : (int)$evaluation['revisado_por_puesto_id'],
            'human_decision_reason' => $evaluation['motivo_revision_humana'] === null ? null : (string)$evaluation['motivo_revision_humana'],
            'created_at_utc' => (string)$evaluation['creado_at_utc'],
            'incidence_applications' => $incidences,
        ];
    }

    private function one(mysqli $db, string $sql, string $types, array $params): ?array
    {
        $rows = $this->all($db, $sql, $types, $params, 1);
        return $rows === null ? null : ($rows[0] ?? null);
    }

    private function all(mysqli $db, string $sql, string $types, array $params, ?int $limit = null): ?array
    {
        $stmt = $db->prepare($sql);
        if (!$stmt) return null;
        if ($types !== '') {
            $bind = [$types];
            foreach ($params as $i => &$value) $bind[] = &$value;
            unset($value);
            call_user_func_array([$stmt, 'bind_param'], $bind);
        }
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $result = $stmt->get_result();
        if (!$result) { $stmt->close(); return null; }
        $rows = [];
        while (($row = $result->fetch_assoc()) !== null) {
            $rows[] = $row;
            if ($limit !== null && count($rows) >= $limit) break;
        }
        $stmt->close();
        return $rows;
    }

    private function positiveInt(mixed $value): ?int
    {
        if (!(is_int($value) || (is_string($value) && ctype_digit($value)))) return null;
        $n = (int)$value;
        return $n > 0 ? $n : null;
    }

    private function validDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function headers(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }

    private function error(int $code, string $error): void
    {
        http_response_code($code);
        echo json_encode(['status' => 'error', 'error' => ['code' => $error]], JSON_UNESCAPED_SLASHES);
    }

    private function success(array $data): void
    {
        http_response_code(200);
        echo json_encode(['status' => 'success', 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

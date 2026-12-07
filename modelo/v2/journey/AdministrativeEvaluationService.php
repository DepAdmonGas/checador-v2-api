<?php
/**
 * Checador V2 — Administrative Incidence & Evaluation Service (V2.5 Domain Runtime)
 *
 * Consumes explicit immutable P2 journey calculation revisions, materialized ScheduledShifts,
 * active administrative incidence applications, and administrative adjustments to compute
 * append-only administrative evaluation revisions.
 *
 * Spec Reference: docs/v2/CHECADOR_V2_ADMINISTRATIVE_INCIDENCES_CONTRACT_V1.0.md
 * Physical Spec:  docs/architecture/CHECADOR_V2_ADMINISTRATIVE_INCIDENCES_PHYSICAL_MODEL_V1.0.md
 * Addendum Spec:  docs/architecture/CHECADOR_V2_ADMINISTRATIVE_INCIDENCES_PHYSICAL_MODEL_ADDENDUM_V1.1.md
 */

declare(strict_types=1);

namespace modelo\v2\journey;

use mysqli;
use RuntimeException;
use InvalidArgumentException;
use Throwable;

class AdministrativeEvaluationService {

    private mysqli $db;
    private string $algorithmVersion;
    private string $policyVersion;

    public function __construct(
        mysqli $db,
        string $algorithmVersion = 'v2.5-d',
        string $policyVersion = 'POLICY_V1.0_DEFAULT'
    ) {
        $this->db = $db;
        $this->algorithmVersion = $algorithmVersion;
        $this->policyVersion = $policyVersion;
    }

    /**
     * Creates an administrative incidence master and its initial revision 1.
     */
    public function createIncidenceMaster(array $params): array {
        $uuidIncid  = $params['uuid_incidencia'] ?? ('INC_' . uniqid('', true));
        $workerId   = (int)($params['id_personal'] ?? 0);
        $stationId  = isset($params['id_estacion']) && $params['id_estacion'] !== null ? (int)$params['id_estacion'] : null;
        $tipo       = (string)($params['tipo_incidencia'] ?? '');
        $alcance    = (string)($params['alcance_incidencia'] ?? 'WORKER');
        $fechaStart = (string)($params['fecha_inicio_local'] ?? '');
        $fechaEnd   = (string)($params['fecha_fin_local'] ?? '');
        $motivo     = $params['motivo'] ?? null;
        $folio      = $params['folio_evidencia'] ?? null;
        $creadoPor  = (int)($params['creado_por_usuario_id'] ?? 1);
        $aprobadoPor = isset($params['aprobado_por_usuario_id']) ? (int)$params['aprobado_por_usuario_id'] : null;

        if ($workerId <= 0 || empty($tipo) || empty($fechaStart) || empty($fechaEnd)) {
            throw new InvalidArgumentException("Missing required fields for incidence master creation.");
        }

        $validTypes = ['VACATION', 'DISABILITY', 'PERMISSION', 'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'OFFICIAL_MISSION', 'PUNCH_ATTENDANCE'];
        if (!in_array($tipo, $validTypes, true)) {
            throw new InvalidArgumentException("Invalid incidence type: $tipo");
        }

        $estadoActual   = (string)($params['estado_actual'] ?? 'ACTIVE');
        $estadoRevision = (string)($params['estado_revision'] ?? $estadoActual);

        $this->db->begin_transaction();
        try {
            $stmtM = $this->db->prepare("INSERT INTO op_rh_v2_incidencias_maestro 
                (uuid_incidencia, id_personal, id_estacion, tipo_incidencia, alcance_incidencia, fecha_inicio_local, fecha_fin_local, estado_actual, revision_actual) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $stmtM->bind_param("siisssss", $uuidIncid, $workerId, $stationId, $tipo, $alcance, $fechaStart, $fechaEnd, $estadoActual);
            $stmtM->execute();
            $masterId = (int)$stmtM->insert_id;
            $stmtM->close();

            $stmtR = $this->db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones 
                (id_incidencia_maestro, revision_numero, estado_revision, motivo, folio_evidencia, creado_por_usuario_id, aprobado_por_usuario_id) 
                VALUES (?, 1, ?, ?, ?, ?, ?)");
            $stmtR->bind_param("isssii", $masterId, $estadoRevision, $motivo, $folio, $creadoPor, $aprobadoPor);
            $stmtR->execute();
            $revisionId = (int)$stmtR->insert_id;
            $stmtR->close();

            $punchCheck = $params['punch_check_link'] ?? null;
            if ($tipo === 'PUNCH_ATTENDANCE') {
                if (!is_array($punchCheck)) {
                    throw new InvalidArgumentException('PUNCH_CHECK_LINK_REQUIRED');
                }
                $policyVersionId = (int)($punchCheck['policy_version_id'] ?? 0);
                $checkDate = (string)($punchCheck['check_date'] ?? '');
                $timezoneId = (string)($punchCheck['timezone_id'] ?? '');
                $cutoffLocal = (string)($punchCheck['cutoff_local'] ?? '');
                $checkKind = (string)($punchCheck['check_kind'] ?? '');
                $nature = (string)($punchCheck['nature'] ?? '');
                $sourceDeviceId = isset($punchCheck['source_event_device_id']) ? (int)$punchCheck['source_event_device_id'] : null;
                $sourceEventUuid = isset($punchCheck['source_event_uuid']) ? (string)$punchCheck['source_event_uuid'] : null;
                if ($policyVersionId < 1 || $checkDate === '' || $timezoneId === '' || $cutoffLocal === ''
                    || !in_array($checkKind, ['ENTRY', 'LUNCH_EXIT', 'LUNCH_RETURN', 'FINAL_EXIT'], true)
                    || !in_array($nature, ['LATENESS', 'OMISSION'], true)
                    || (($nature === 'LATENESS') !== ($sourceDeviceId !== null && $sourceEventUuid !== null))) {
                    throw new InvalidArgumentException('PUNCH_CHECK_LINK_INVALID');
                }
                $stmtCheck = $this->db->prepare(
                    'INSERT INTO op_rh_v2_incidencia_chequeos '
                    . '(id_incidencia_maestro, policy_version_id, fecha_chequeo_local, timezone_id, limite_registro_local, '
                    . 'tipo_chequeo, naturaleza, source_event_device_id, source_event_uuid) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                if (!$stmtCheck) {
                    throw new RuntimeException('PUNCH_CHECK_LINK_WRITE_UNAVAILABLE');
                }
                $stmtCheck->bind_param('iisssssis', $masterId, $policyVersionId, $checkDate, $timezoneId, $cutoffLocal, $checkKind, $nature, $sourceDeviceId, $sourceEventUuid);
                $stmtCheck->execute();
                $stmtCheck->close();

                $stmtVerifyCheck = $this->db->prepare(
                    'SELECT policy_version_id, fecha_chequeo_local, timezone_id, limite_registro_local, '
                    . 'tipo_chequeo, naturaleza, source_event_device_id, source_event_uuid '
                    . 'FROM op_rh_v2_incidencia_chequeos WHERE id_incidencia_maestro = ? LIMIT 1'
                );
                if (!$stmtVerifyCheck) {
                    throw new RuntimeException('PUNCH_CHECK_LINK_READBACK_UNAVAILABLE');
                }
                $stmtVerifyCheck->bind_param('i', $masterId);
                $stmtVerifyCheck->execute();
                $storedCheck = $stmtVerifyCheck->get_result()->fetch_assoc();
                $stmtVerifyCheck->close();
                if ($storedCheck === null || (int)$storedCheck['policy_version_id'] !== $policyVersionId
                    || (string)$storedCheck['fecha_chequeo_local'] !== $checkDate
                    || (string)$storedCheck['timezone_id'] !== $timezoneId
                    || (string)$storedCheck['limite_registro_local'] !== $cutoffLocal
                    || (string)$storedCheck['tipo_chequeo'] !== $checkKind
                    || (string)$storedCheck['naturaleza'] !== $nature
                    || ($storedCheck['source_event_device_id'] === null ? null : (int)$storedCheck['source_event_device_id']) !== $sourceDeviceId
                    || ($storedCheck['source_event_uuid'] === null ? null : (string)$storedCheck['source_event_uuid']) !== $sourceEventUuid) {
                    throw new RuntimeException('PUNCH_CHECK_LINK_READBACK_MISMATCH');
                }
            } elseif ($punchCheck !== null) {
                throw new InvalidArgumentException('PUNCH_CHECK_LINK_NOT_ALLOWED');
            }

            // Materialize daily applications for matching ScheduledShifts within inclusive local date range
            $appIds = [];
            if ($estadoRevision === 'ACTIVE') {
                $appIds = $this->applyIncidenceRevisionToShifts($masterId, $revisionId, $workerId, $stationId, $alcance, $fechaStart, $fechaEnd);
            }

            $this->db->commit();
            return [
                'id_incidencia_maestro' => $masterId,
                'id_incidencia_revision' => $revisionId,
                'uuid_incidencia' => $uuidIncid,
                'aplicaciones_ids' => $appIds
            ];
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * Appends a new revision N+1 for an existing incidence master.
     */
    public function createIncidenceRevision(int $masterId, array $params): array {
        $expectedCurrentRev = isset($params['expected_current_revision']) ? (int)$params['expected_current_revision'] : null;
        $estadoRevision = (string)($params['estado_revision'] ?? 'ACTIVE');
        $estadoActual   = (string)($params['estado_actual'] ?? $estadoRevision);
        $motivo         = $params['motivo'] ?? null;
        $folio          = $params['folio_evidencia'] ?? null;
        $creadoPor      = (int)($params['creado_por_usuario_id'] ?? 1);
        $aprobadoPor    = isset($params['aprobado_por_usuario_id']) ? (int)$params['aprobado_por_usuario_id'] : null;

        $this->db->begin_transaction();
        try {
            $stmtM = $this->db->prepare("SELECT id, id_personal, id_estacion, tipo_incidencia, alcance_incidencia, fecha_inicio_local, fecha_fin_local, revision_actual FROM op_rh_v2_incidencias_maestro WHERE id = ? FOR UPDATE");
            $stmtM->bind_param("i", $masterId);
            $stmtM->execute();
            $master = $stmtM->get_result()->fetch_assoc();
            $stmtM->close();

            if (!$master) {
                throw new RuntimeException("Incidence master ID $masterId not found.");
            }

            if ($expectedCurrentRev !== null && $expectedCurrentRev !== (int)$master['revision_actual']) {
                throw new RuntimeException("STALE_REVISION_CONFLICT: Expected revision $expectedCurrentRev but current revision is " . $master['revision_actual']);
            }

            $newRevNum = (int)$master['revision_actual'] + 1;

            $stmtR = $this->db->prepare("INSERT INTO op_rh_v2_incidencias_revisiones 
                (id_incidencia_maestro, revision_numero, estado_revision, motivo, folio_evidencia, creado_por_usuario_id, aprobado_por_usuario_id) 
                VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmtR->bind_param("iisssii", $masterId, $newRevNum, $estadoRevision, $motivo, $folio, $creadoPor, $aprobadoPor);
            $stmtR->execute();
            $revisionId = (int)$stmtR->insert_id;
            $stmtR->close();

            $fechaStart = !empty($params['fecha_inicio_local']) ? (string)$params['fecha_inicio_local'] : (string)$master['fecha_inicio_local'];
            $fechaEnd   = !empty($params['fecha_fin_local']) ? (string)$params['fecha_fin_local'] : (string)$master['fecha_fin_local'];

            $stmtUpM = $this->db->prepare("UPDATE op_rh_v2_incidencias_maestro SET revision_actual = ?, estado_actual = ?, fecha_inicio_local = ?, fecha_fin_local = ? WHERE id = ?");
            $stmtUpM->bind_param("isssi", $newRevNum, $estadoActual, $fechaStart, $fechaEnd, $masterId);
            $stmtUpM->execute();
            $stmtUpM->close();

            $appIds = [];
            if ($estadoRevision === 'ACTIVE') {
                $appIds = $this->applyIncidenceRevisionToShifts(
                    $masterId, $revisionId, (int)$master['id_personal'],
                    $master['id_estacion'] !== null ? (int)$master['id_estacion'] : null,
                    $master['alcance_incidencia'], $fechaStart, $fechaEnd
                );
            }

            $this->db->commit();
            return [
                'id_incidencia_maestro' => $masterId,
                'id_incidencia_revision' => $revisionId,
                'revision_numero' => $newRevNum,
                'estado_revision' => $estadoRevision,
                'aplicaciones_ids' => $appIds
            ];
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * Creates or updates an administrative adjustment revision (append-only lineage).
     */
    public function createAdjustmentRevision(array $params): array {
        $jornadaId    = (int)($params['id_jornada_programada'] ?? 0);
        $calculoId    = (int)($params['id_calculo_jornada'] ?? 0);
        $tipo         = (string)($params['tipo_ajuste'] ?? '');
        $horaInUtc    = $params['hora_interpretada_entrada_utc'] ?? null;
        $horaOutUtc   = $params['hora_interpretada_salida_utc'] ?? null;
        $motivo       = (string)($params['motivo_ajuste'] ?? '');
        $requireExplicitActor = !empty($params['require_explicit_actor_context']);
        if ($requireExplicitActor && (!isset($params['creado_por_usuario_id'], $params['aprobado_por_usuario_id'])
            || (int)$params['creado_por_usuario_id'] <= 0 || (int)$params['aprobado_por_usuario_id'] <= 0)) {
            throw new InvalidArgumentException('Authenticated actor context is required for this adjustment.');
        }
        $creadoPor    = (int)($params['creado_por_usuario_id'] ?? 1);
        $aprobadoPor  = (int)($params['aprobado_por_usuario_id'] ?? 1);
        $priorId      = isset($params['id_ajuste_anterior']) ? (int)$params['id_ajuste_anterior'] : null;
        $estadoAjuste = (string)($params['estado_ajuste'] ?? 'ACTIVE');

        if ($jornadaId <= 0 || $calculoId <= 0 || empty($tipo) || empty($motivo)) {
            throw new InvalidArgumentException("Missing required parameter for administrative adjustment creation.");
        }

        $ownsTransaction = empty($params['join_existing_transaction']) && !$this->transactionIsActive();
        if ($ownsTransaction) $this->db->begin_transaction();
        try {
            $logUuid = null;
            $revNum = 1;

            if ($priorId !== null && $priorId > 0) {
                $stmtP = $this->db->prepare("SELECT uuid_ajuste_logico, revision_numero FROM op_rh_v2_ajustes_administrativos WHERE id = ? FOR UPDATE");
                $stmtP->bind_param("i", $priorId);
                $stmtP->execute();
                $priorRow = $stmtP->get_result()->fetch_assoc();
                $stmtP->close();

                if (!$priorRow) {
                    throw new RuntimeException("Prior adjustment ID $priorId not found.");
                }

                $logUuid = $priorRow['uuid_ajuste_logico'];
                $revNum  = (int)$priorRow['revision_numero'] + 1;

                // Transition prior revision status to SUPERSEDED
                $stmtSup = $this->db->prepare("UPDATE op_rh_v2_ajustes_administrativos SET estado_ajuste = 'SUPERSEDED' WHERE id = ?");
                $stmtSup->bind_param("i", $priorId);
                $stmtSup->execute();
                $stmtSup->close();
            } else {
                $logUuid = (string)($params['uuid_ajuste_logico'] ?? ('LOG_AJUSTE_' . uniqid('', true)));
            }

            $physUuid = (string)($params['uuid_ajuste'] ?? ('AJUSTE_' . uniqid('', true)));
            if ($physUuid === '' || strlen($physUuid) > 64 || strlen((string)$logUuid) > 64) {
                throw new InvalidArgumentException('Invalid administrative adjustment identifier.');
            }

            $stmtIns = $this->db->prepare("INSERT INTO op_rh_v2_ajustes_administrativos 
                (uuid_ajuste, uuid_ajuste_logico, revision_numero, estado_ajuste, id_ajuste_anterior, id_jornada_programada, id_calculo_jornada, tipo_ajuste, hora_interpretada_entrada_utc, hora_interpretada_salida_utc, motivo_ajuste, creado_por_usuario_id, aprobado_por_usuario_id) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmtIns->bind_param("ssisiisssssii", $physUuid, $logUuid, $revNum, $estadoAjuste, $priorId, $jornadaId, $calculoId, $tipo, $horaInUtc, $horaOutUtc, $motivo, $creadoPor, $aprobadoPor);
            $stmtIns->execute();
            $adjId = (int)$stmtIns->insert_id;
            $stmtIns->close();

            if ($ownsTransaction) $this->db->commit();
            return [
                'id' => $adjId,
                'uuid_ajuste' => $physUuid,
                'uuid_ajuste_logico' => $logUuid,
                'revision_numero' => $revNum,
                'estado_ajuste' => $estadoAjuste,
                'id_ajuste_anterior' => $priorId
            ];
        } catch (Throwable $e) {
            if ($ownsTransaction) $this->db->rollback();
            throw $e;
        }
    }

    private function transactionIsActive(): bool
    {
        return defined('MYSQLI_SERVER_STATUS_IN_TRANS')
            && (($this->db->server_status & MYSQLI_SERVER_STATUS_IN_TRANS) !== 0);
    }

    /**
     * Evaluates an explicit P2 Journey Calculation revision to derive an append-only Administrative Evaluation revision.
     *
     * @param int $calculationHeaderId Primary key ID of op_rh_v2_calculos_jornada.
     * @return array Persisted evaluation evaluation header + link arrays.
     */
    public function evaluateCalculationRevision(int $calculationHeaderId, array $options = []): array {
        if ($calculationHeaderId <= 0) {
            throw new InvalidArgumentException("calculationHeaderId must be a positive integer.");
        }

        $ownsTransaction = empty($options['join_existing_transaction']) && !$this->transactionIsActive();
        if ($ownsTransaction) $this->db->begin_transaction();
        try {
            // 1. Fetch explicit P2 Calculation Header
            $stmtC = $this->db->prepare("SELECT 
                id, id_jornada_programada, id_pareo_jornada, id_personal, id_estacion, fecha_jornada_local,
                revision_numero, version_algoritmo_calculo, estado_calculo, segundos_programados_totales, segundos_trabajados_totales,
                fingerprint_ejecucion
                FROM op_rh_v2_calculos_jornada
                WHERE id = ? FOR UPDATE");
            $stmtC->bind_param("i", $calculationHeaderId);
            $stmtC->execute();
            $p2 = $stmtC->get_result()->fetch_assoc();
            $stmtC->close();

            if (!$p2) {
                throw new RuntimeException("P2 calculation revision ID $calculationHeaderId not found.");
            }

            $jornadaId = (int)$p2['id_jornada_programada'];
            $p1Id      = (int)$p2['id_pareo_jornada'];
            $workerId  = (int)$p2['id_personal'];
            $stationId = (int)$p2['id_estacion'];
            $workDate  = (string)$p2['fecha_jornada_local'];

            // 2. Fetch P1 Pairing Header to verify Level 2 completeness & P1 status
            $stmtP1 = $this->db->prepare("SELECT estado_pareo, estado_completitud_l2 FROM op_rh_v2_pareos_jornada WHERE id = ?");
            $stmtP1->bind_param("i", $p1Id);
            $stmtP1->execute();
            $p1 = $stmtP1->get_result()->fetch_assoc();
            $stmtP1->close();

            // 3. Fetch ScheduledShift
            $stmtS = $this->db->prepare("SELECT id_personal, id_estacion, fecha_jornada_local, tipo_jornada, scheduled_start_utc, scheduled_end_utc FROM op_rh_v2_jornadas_programadas WHERE id = ?");
            $stmtS->bind_param("i", $jornadaId);
            $stmtS->execute();
            $shift = $stmtS->get_result()->fetch_assoc();
            $stmtS->close();

            if (!$shift || (int)$shift['id_personal'] !== $workerId
                || (int)$shift['id_estacion'] !== $stationId
                || (string)$shift['fecha_jornada_local'] !== $workDate) {
                throw new RuntimeException('JOURNEY_CALCULATION_SHIFT_MISMATCH');
            }

            // Portal3 owns the M06 master/revision lifecycle. During canonical
            // evaluation, API materializes only the derived application rows for
            // currently authorized incidences that cover this scheduled shift.
            // The application and resulting evaluation share this transaction.
            $this->materializeActiveIncidenceApplicationsForShift($p2, $shift);

            // 4. Resolve active applicable incidence applications for this shift
            $stmtApps = $this->db->prepare("SELECT 
                app.id AS id_aplicacion, app.id_incidencia_revision, app.fecha_jornada_local AS application_work_date,
                app.estado_aplicacion AS application_status,
                rev.id_incidencia_maestro, rev.revision_numero, rev.estado_revision,
                rev.creado_por_usuario_id, rev.aprobado_por_usuario_id, rev.motivo, rev.id_politica_m11,
                m.id_personal, m.id_estacion, m.alcance_incidencia, m.fecha_inicio_local, m.fecha_fin_local,
                m.estado_actual, m.revision_actual, m.tipo_incidencia,
                policy.workplace_id AS policy_workplace_id, policy.effective_from_local_date AS policy_effective_from_local_date,
                policy.policy_version, policy.incidence_authorization_rules_json
                FROM op_rh_v2_incidencias_aplicaciones app
                JOIN op_rh_v2_incidencias_revisiones rev ON app.id_incidencia_revision = rev.id
                JOIN op_rh_v2_incidencias_maestro m ON rev.id_incidencia_maestro = m.id
                LEFT JOIN op_rh_v2_attendance_policy_versions policy ON policy.id = rev.id_politica_m11
                WHERE app.id_jornada_programada = ? 
                  AND rev.estado_revision = 'ACTIVE' 
                  AND rev.revision_numero = m.revision_actual
                  AND rev.aprobado_por_usuario_id IS NOT NULL
                  AND m.estado_actual = 'ACTIVE'
                  AND m.id_personal = ?
                  AND m.fecha_inicio_local <= ?
                  AND m.fecha_fin_local >= ?
                  AND (m.alcance_incidencia = 'WORKER'
                       OR (m.alcance_incidencia = 'WORKPLACE' AND m.id_estacion = ?))
                ORDER BY app.id ASC
                FOR UPDATE");
            $applicableApps = [];
            if ((string)$shift['tipo_jornada'] === 'SCHEDULED') {
                $stmtApps->bind_param("iissi", $jornadaId, $workerId, $workDate, $workDate, $stationId);
                if (!$stmtApps->execute()) {
                    $stmtApps->close();
                    throw new RuntimeException('INCIDENCE_APPLICATION_READ_FAILED');
                }
                $resApps = $stmtApps->get_result();
                if (!$resApps) {
                    $stmtApps->close();
                    throw new RuntimeException('INCIDENCE_APPLICATION_READ_FAILED');
                }
                while ($row = $resApps->fetch_assoc()) {
                    if ((string)$row['application_work_date'] !== $workDate) {
                        throw new RuntimeException('INCIDENCE_APPLICATION_WORK_DATE_MISMATCH');
                    }
                    if ((string)$row['application_status'] !== 'APPLIED') {
                        throw new RuntimeException('INCIDENCE_APPLICATION_STATUS_NOT_APPLIED');
                    }
                    $this->assertIncidenceProvenanceForShift($row, $p2, $shift, true);
                    $applicableApps[] = $row;
                }
            }
            $stmtApps->close();

            // 5. Resolve active applicable adjustments for this shift & P2 revision
            $stmtAdj = $this->db->prepare("SELECT id, tipo_ajuste, hora_interpretada_entrada_utc, hora_interpretada_salida_utc 
                FROM op_rh_v2_ajustes_administrativos 
                WHERE id_jornada_programada = ? AND id_calculo_jornada = ? AND estado_ajuste = 'ACTIVE'
                ORDER BY id ASC");
            $stmtAdj->bind_param("ii", $jornadaId, $calculationHeaderId);
            $stmtAdj->execute();
            $resAdj = $stmtAdj->get_result();
            $applicableAdjs = [];
            while ($row = $resAdj->fetch_assoc()) {
                $applicableAdjs[] = $row;
            }
            $stmtAdj->close();

            // 6. Compute canonical sorted ID sets
            $incAppIds = array_map(fn($item) => (int)$item['id_aplicacion'], $applicableApps);
            sort($incAppIds, SORT_NUMERIC);
            $adjIds = array_map(fn($item) => (int)$item['id'], $applicableAdjs);
            sort($adjIds, SORT_NUMERIC);

            $strInc = !empty($incAppIds) ? implode(',', $incAppIds) : 'NONE';
            $strAdj = !empty($adjIds) ? implode(',', $adjIds) : 'NONE';

            // Batch reconciliation may append derived evaluations, but it must
            // never replace a human decision (including an already authorized
            // FALTA). Portal3 remains the only writer of M06 master/revisions.
            $latestEval = null;
            if (!empty($options['batch_reconciliation'])) {
                $stmtLatest = $this->db->prepare('SELECT id,id_calculo_jornada,estado_evaluacion,estado_revision_humana FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada=? ORDER BY revision_numero DESC,id DESC LIMIT 1 FOR UPDATE');
                $stmtLatest->bind_param('i', $jornadaId);
                $stmtLatest->execute();
                $latestEval = $stmtLatest->get_result()->fetch_assoc();
                $stmtLatest->close();
                if ($latestEval && ($latestEval['estado_evaluacion'] === 'FALTA'
                    || in_array($latestEval['estado_revision_humana'], ['REVIEWED_APPROVED','REVIEWED_REJECTED'], true))) {
                    if ($ownsTransaction) $this->db->commit();
                    return ['id_evaluacion'=>(int)$latestEval['id'],'id_jornada_programada'=>$jornadaId,
                        'id_calculo_jornada'=>$calculationHeaderId,'estado_evaluacion'=>$latestEval['estado_evaluacion'],
                        'estado_revision_humana'=>$latestEval['estado_revision_humana'],'is_existing'=>true,
                        'human_decision_preserved'=>true,'incidencias_aplicaciones_ids'=>$incAppIds,'ajustes_ids'=>$adjIds];
                }
                if ($latestEval && (int)$latestEval['id_calculo_jornada'] === $calculationHeaderId) {
                    $latestId=(int)$latestEval['id'];
                    $stmtLinks=$this->db->prepare('SELECT id_incidencia_aplicacion AS id FROM op_rh_v2_evaluaciones_incidencias WHERE id_evaluacion_administrativa=? ORDER BY id_incidencia_aplicacion');
                    $stmtLinks->bind_param('i',$latestId);$stmtLinks->execute();$currentInc=array_map(static fn($r)=>(int)$r['id'],$stmtLinks->get_result()->fetch_all(MYSQLI_ASSOC));$stmtLinks->close();
                    $stmtLinks=$this->db->prepare('SELECT id_ajuste_administrativo AS id FROM op_rh_v2_evaluaciones_ajustes WHERE id_evaluacion_administrativa=? ORDER BY id_ajuste_administrativo');
                    $stmtLinks->bind_param('i',$latestId);$stmtLinks->execute();$currentAdj=array_map(static fn($r)=>(int)$r['id'],$stmtLinks->get_result()->fetch_all(MYSQLI_ASSOC));$stmtLinks->close();
                    sort($incAppIds,SORT_NUMERIC);sort($adjIds,SORT_NUMERIC);
                    if ($currentInc===$incAppIds && $currentAdj===$adjIds) {
                        if ($ownsTransaction) $this->db->commit();
                        return ['id_evaluacion'=>$latestId,'id_jornada_programada'=>$jornadaId,'id_calculo_jornada'=>$calculationHeaderId,
                            'estado_evaluacion'=>$latestEval['estado_evaluacion'],'estado_revision_humana'=>$latestEval['estado_revision_humana'],
                            'is_existing'=>true,'administrative_context_current'=>true,
                            'incidencias_aplicaciones_ids'=>$incAppIds,'ajustes_ids'=>$adjIds];
                    }
                }
            }

            // SHA256 Fingerprint calculation
            $humanAuthorizedFalta = !empty($options['human_authorized_falta']);
            $enforceP3gGate = !empty($options['enforce_p3g_human_falta_gate']);
            $humanFaltaAttribution = $options['human_falta_attribution'] ?? null;
            if ($humanAuthorizedFalta) {
                if (!is_array($humanFaltaAttribution)
                    || (int)($humanFaltaAttribution['actor_user_id'] ?? 0) < 1
                    || (int)($humanFaltaAttribution['actor_position_id'] ?? 0) < 1
                    || trim((string)($humanFaltaAttribution['reason'] ?? '')) === ''
                    || strlen((string)($humanFaltaAttribution['reason'] ?? '')) > 2000
                    || !preg_match('/\A[a-f0-9]{64}\z/D', (string)($humanFaltaAttribution['idempotency_key_hash'] ?? ''))) {
                    throw new RuntimeException('HUMAN_FALTA_ATTRIBUTION_REQUIRED');
                }
            }
            $fpSuffix = ($humanAuthorizedFalta ? '_FALTA_AUTH' : '') . ($enforceP3gGate ? '_HUMAN_FALTA_GATE' : '');
            if ($humanAuthorizedFalta) $fpSuffix .= '_HUMAN_DECISION_' . (string)$humanFaltaAttribution['idempotency_key_hash'];
            $fpRaw = "{$jornadaId}_{$calculationHeaderId}_{$strInc}_{$strAdj}_{$this->algorithmVersion}_{$this->policyVersion}{$fpSuffix}";
            $fingerprint = hash('sha256', $fpRaw);

            // 7. Check idempotency: Return existing evaluation revision if fingerprint matches
            $stmtExist = $this->db->prepare("SELECT id, revision_numero, estado_evaluacion, estado_revision_humana FROM op_rh_v2_evaluaciones_administrativas WHERE fingerprint_ejecucion = ?");
            $stmtExist->bind_param("s", $fingerprint);
            $stmtExist->execute();
            $existing = $stmtExist->get_result()->fetch_assoc();
            $stmtExist->close();

            if ($existing && (!$latestEval || (int)$existing['id'] === (int)$latestEval['id'])) {
                if ($ownsTransaction) $this->db->commit();
                return [
                    'id_evaluacion' => (int)$existing['id'],
                    'id_jornada_programada' => $jornadaId,
                    'id_calculo_jornada' => $calculationHeaderId,
                    'revision_numero' => (int)$existing['revision_numero'],
                    'estado_evaluacion' => $existing['estado_evaluacion'],
                    'estado_revision_humana' => $existing['estado_revision_humana'],
                    'fingerprint_ejecucion' => $fingerprint,
                    'is_existing' => true,
                    'incidencias_aplicaciones_ids' => $incAppIds,
                    'ajustes_ids' => $adjIds
                ];
            }

            // Fingerprints are globally unique and append-only. If an exact
            // context exists only in older history, chain a new fingerprint
            // from the current effective revision instead of returning stale
            // history or violating the unique index. Replays then find this row.
            if ($existing && $latestEval) {
                $fingerprint = hash('sha256', $fpRaw . '_AFTER_EVALUATION_' . (int)$latestEval['id']);
                $stmtExist = $this->db->prepare("SELECT id, revision_numero, estado_evaluacion, estado_revision_humana FROM op_rh_v2_evaluaciones_administrativas WHERE fingerprint_ejecucion = ?");
                $stmtExist->bind_param('s', $fingerprint);
                $stmtExist->execute();
                $existing = $stmtExist->get_result()->fetch_assoc();
                $stmtExist->close();
                if ($existing) {
                    if ($ownsTransaction) $this->db->commit();
                    return ['id_evaluacion'=>(int)$existing['id'],'id_jornada_programada'=>$jornadaId,
                        'id_calculo_jornada'=>$calculationHeaderId,'revision_numero'=>(int)$existing['revision_numero'],
                        'estado_evaluacion'=>$existing['estado_evaluacion'],'estado_revision_humana'=>$existing['estado_revision_humana'],
                        'fingerprint_ejecucion'=>$fingerprint,'is_existing'=>true,
                        'incidencias_aplicaciones_ids'=>$incAppIds,'ajustes_ids'=>$adjIds];
                }
            }

            // 8. Determine next monotonic revision number per ScheduledShift
            $stmtRev = $this->db->prepare("SELECT COALESCE(MAX(revision_numero), 0) + 1 AS next_rev FROM op_rh_v2_evaluaciones_administrativas WHERE id_jornada_programada = ?");
            $stmtRev->bind_param("i", $jornadaId);
            $stmtRev->execute();
            $nextRev = (int)$stmtRev->get_result()->fetch_assoc()['next_rev'];
            $stmtRev->close();

            // 9. Administrative Decision Rules Engine
            $evalState = 'NORMAL_COMPLETED';
            $humanReviewState = 'NOT_REQUIRED';

            $l2Status = $p1['estado_completitud_l2'] ?? 'VERIFIED';
            $p1Status = $p1['estado_pareo'] ?? '';
            $p2Status = $p2['estado_calculo'] ?? '';
            $shiftType = $shift['tipo_jornada'] ?? 'SCHEDULED';

            // Priority 1: Multi-incidence Overlap Conflict
            if (count($applicableApps) > 1) {
                $evalState = 'OVERLAP_CONFLICT';
                $humanReviewState = 'PENDING_REVIEW';
            }
            // Priority 2: Single Incidence Application Decision
            else if (count($applicableApps) === 1) {
                $incType = $applicableApps[0]['tipo_incidencia'];
                $workedSecs = $p2['segundos_trabajados_totales'];

                if (in_array($incType, ['VACATION', 'DISABILITY', 'PERMISSION'], true)) {
                    if ($workedSecs !== null && (int)$workedSecs > 0) {
                        // Work evidence present during approved absence -> Contradiction
                        $evalState = 'CONTRADICTION_DETECTED';
                        $humanReviewState = 'PENDING_REVIEW';
                    } else {
                        $evalState = $incType . '_APPLIED';
                    }
                } else if ($incType === 'AUTHORIZED_LATENESS') {
                    // Persist the administrative resolution independently from
                    // P2 factual intervals and the automatic lateness result.
                    $evalState = 'AUTHORIZED_LATENESS_APPLIED';
                } else if ($incType === 'AUTHORIZED_EARLY_DEPARTURE') {
                    $evalState = 'EARLY_DEPARTURE_AUTHORIZED';
                } else if ($incType === 'OFFICIAL_MISSION') {
                    // A mission is administrative justification only; it does
                    // not add worked time or create physical punches.
                    $evalState = 'OFFICIAL_MISSION_APPLIED';
                }
            }
            // Priority 3: No Incidences -> Check boundary & non-scheduled cases
            else if (count($applicableApps) === 0) {
                if ($shiftType === 'DAY_OFF') {
                    $evalState = 'NORMAL_COMPLETED';
                } else if ($shiftType === 'UNSCHEDULED') {
                    $evalState = 'NORMAL_COMPLETED';
                } else if ($shiftType === 'UNKNOWN') {
                    $evalState = 'DATA_INCOMPLETE';
                    $humanReviewState = 'PENDING_REVIEW';
                } else if ($l2Status === 'PENDING_SYNC' || $p1Status === 'PENDING_SYNC_COMPLETION' || $p2Status === 'PENDING_SYNC') {
                    $evalState = 'REVIEW_REQUIRED';
                    $humanReviewState = 'PENDING_REVIEW';
                } else if ($p1Status === 'AMBIGUOUS_PAIRING' || $p1Status === 'WORKPLACE_MISMATCH' || $p2Status === 'PARTIAL_DATA') {
                    $evalState = 'REVIEW_REQUIRED';
                    $humanReviewState = 'PENDING_REVIEW';
                } else if ($p1Status === 'UNMATCHED_NO_PUNCHES' && $p2Status === 'UNMATCHED_NO_PUNCHES') {
                    if ($l2Status === 'VERIFIED' && empty($applicableAdjs) && $humanAuthorizedFalta) {
                        // FALTA is a human decision only. Its actor, position,
                        // reason and idempotency digest are committed with this
                        // immutable evaluation row by the authenticated HTTP boundary.
                        $evalState = 'FALTA';
                        $humanReviewState = 'REVIEWED_APPROVED';
                    } else {
                        $evalState = $enforceP3gGate ? 'REVIEW_REQUIRED' : 'ADMINISTRATIVE_SIN_MARCACION';
                        $humanReviewState = 'PENDING_REVIEW';
                    }
                }
            }

            if ($humanAuthorizedFalta && $evalState !== 'FALTA') {
                throw new RuntimeException('HUMAN_FALTA_NOT_ELIGIBLE');
            }

            // 10. Persist Evaluation Header. Ordinary evaluations keep the
            // pre-B01 INSERT, so they remain compatible before the additive
            // attribution migration is installed. Only an explicit human
            // decision requires the B01 columns.
            if ($humanAuthorizedFalta) {
                $decisionActorId = (int)$humanFaltaAttribution['actor_user_id'];
                $decisionPositionId = (int)$humanFaltaAttribution['actor_position_id'];
                $decisionReason = trim((string)$humanFaltaAttribution['reason']);
                $decisionKeyHash = (string)$humanFaltaAttribution['idempotency_key_hash'];
                $stmtInsH = $this->db->prepare("INSERT INTO op_rh_v2_evaluaciones_administrativas
                    (id_jornada_programada, id_calculo_jornada, id_personal, id_estacion, fecha_jornada_local, revision_numero,
                     version_algoritmo_admin, version_politica, estado_evaluacion, estado_revision_humana, fingerprint_ejecucion,
                     revisado_por_usuario_id, revisado_por_puesto_id, motivo_revision_humana, idempotency_key_hash, creado_at_utc)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())");
                $stmtInsH->bind_param('iiiisisssssiiss', $jornadaId, $calculationHeaderId, $workerId, $stationId, $workDate, $nextRev,
                    $this->algorithmVersion, $this->policyVersion, $evalState, $humanReviewState, $fingerprint,
                    $decisionActorId, $decisionPositionId, $decisionReason, $decisionKeyHash);
            } else {
                $stmtInsH = $this->db->prepare("INSERT INTO op_rh_v2_evaluaciones_administrativas
                    (id_jornada_programada, id_calculo_jornada, id_personal, id_estacion, fecha_jornada_local, revision_numero,
                     version_algoritmo_admin, version_politica, estado_evaluacion, estado_revision_humana, fingerprint_ejecucion)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtInsH->bind_param('iiiisisssss', $jornadaId, $calculationHeaderId, $workerId, $stationId, $workDate, $nextRev,
                    $this->algorithmVersion, $this->policyVersion, $evalState, $humanReviewState, $fingerprint);
            }
            $stmtInsH->execute();
            $evalId = (int)$stmtInsH->insert_id;
            $stmtInsH->close();

            // 11. Persist Exact Incidence Link Rows
            if (!empty($incAppIds)) {
                $stmtLinkInc = $this->db->prepare("INSERT INTO op_rh_v2_evaluaciones_incidencias (id_evaluacion_administrativa, id_incidencia_aplicacion) VALUES (?, ?)");
                foreach ($incAppIds as $appId) {
                    $stmtLinkInc->bind_param("ii", $evalId, $appId);
                    $stmtLinkInc->execute();
                }
                $stmtLinkInc->close();
            }

            // 12. Persist Exact Adjustment Link Rows
            if (!empty($adjIds)) {
                $stmtLinkAdj = $this->db->prepare("INSERT INTO op_rh_v2_evaluaciones_ajustes (id_evaluacion_administrativa, id_ajuste_administrativo) VALUES (?, ?)");
                foreach ($adjIds as $adjId) {
                    $stmtLinkAdj->bind_param("ii", $evalId, $adjId);
                    $stmtLinkAdj->execute();
                }
                $stmtLinkAdj->close();
            }

            if ($ownsTransaction) $this->db->commit();
            return [
                'id_evaluacion' => $evalId,
                'id_jornada_programada' => $jornadaId,
                'id_calculo_jornada' => $calculationHeaderId,
                'revision_numero' => $nextRev,
                'estado_evaluacion' => $evalState,
                'estado_revision_humana' => $humanReviewState,
                'fingerprint_ejecucion' => $fingerprint,
                'is_existing' => false,
                'incidencias_aplicaciones_ids' => $incAppIds,
                'ajustes_ids' => $adjIds
            ];
        } catch (Throwable $e) {
            if ($ownsTransaction) $this->db->rollback();
            throw $e;
        }
    }

    /**
     * Helper to apply an incidence revision to matching ScheduledShifts in date range.
     */
    private function materializeActiveIncidenceApplicationsForShift(array $calculation, array $shift): array {
        $shiftId = (int)($calculation['id_jornada_programada'] ?? 0);
        $workerId = (int)($calculation['id_personal'] ?? 0);
        $stationId = (int)($calculation['id_estacion'] ?? 0);
        $workDate = (string)($calculation['fecha_jornada_local'] ?? '');

        if ($shiftId <= 0 || $workerId <= 0 || $stationId <= 0 || $workDate === '') {
            throw new RuntimeException('INCIDENCE_APPLICATION_SHIFT_CONTEXT_INVALID');
        }
        if ((string)($shift['tipo_jornada'] ?? '') !== 'SCHEDULED') {
            return [];
        }

        $stmtM = $this->db->prepare("SELECT
                m.id, m.id_personal, m.id_estacion, m.alcance_incidencia,
                m.fecha_inicio_local, m.fecha_fin_local, m.estado_actual, m.revision_actual,
                r.id AS id_incidencia_revision, r.revision_numero, r.estado_revision,
                r.creado_por_usuario_id, r.aprobado_por_usuario_id, r.motivo, r.id_politica_m11,
                m.tipo_incidencia,
                policy.workplace_id AS policy_workplace_id, policy.effective_from_local_date AS policy_effective_from_local_date,
                policy.policy_version, policy.incidence_authorization_rules_json
            FROM op_rh_v2_incidencias_maestro m
            JOIN op_rh_v2_incidencias_revisiones r
              ON r.id_incidencia_maestro = m.id
             AND r.revision_numero = m.revision_actual
            LEFT JOIN op_rh_v2_attendance_policy_versions policy ON policy.id = r.id_politica_m11
            WHERE m.id_personal = ?
              AND m.estado_actual = 'ACTIVE'
              AND m.fecha_inicio_local <= ?
              AND m.fecha_fin_local >= ?
              AND r.estado_revision = 'ACTIVE'
              AND (m.alcance_incidencia = 'WORKER'
                   OR (m.alcance_incidencia = 'WORKPLACE' AND m.id_estacion = ?)
                   OR m.alcance_incidencia NOT IN ('WORKER', 'WORKPLACE'))
            ORDER BY m.id ASC
            FOR UPDATE");
        if (!$stmtM) {
            throw new RuntimeException('ACTIVE_INCIDENCE_QUERY_UNAVAILABLE');
        }
        $stmtM->bind_param('issi', $workerId, $workDate, $workDate, $stationId);
        if (!$stmtM->execute()) {
            $stmtM->close();
            throw new RuntimeException('ACTIVE_INCIDENCE_QUERY_FAILED');
        }
        $result = $stmtM->get_result();
        if (!$result) {
            $stmtM->close();
            throw new RuntimeException('ACTIVE_INCIDENCE_QUERY_FAILED');
        }

        $activeIncidences = [];
        while ($row = $result->fetch_assoc()) {
            $activeIncidences[] = $row;
        }
        $stmtM->close();

        $applicationIds = [];
        foreach ($activeIncidences as $incidence) {
            $scope = (string)$incidence['alcance_incidencia'];
            if ($scope === 'WORKPLACE') {
                if ($incidence['id_estacion'] === null || (int)$incidence['id_estacion'] <= 0) {
                    throw new RuntimeException('INCIDENCE_WORKPLACE_SCOPE_INVALID');
                }
                if ((int)$incidence['id_estacion'] !== $stationId) continue;
            }
            if ($scope !== 'WORKER' && $scope !== 'WORKPLACE') {
                // The current master schema has no exact ScheduledShift foreign
                // key for SCHEDULED_SHIFT scope. Do not widen that scope to a
                // worker or workplace range.
                throw new RuntimeException('INCIDENCE_SCOPE_CANNOT_BE_RESOLVED');
            }
            $stmtExistingApplication = $this->db->prepare('SELECT id FROM op_rh_v2_incidencias_aplicaciones
                WHERE id_incidencia_revision = ? AND id_jornada_programada = ? LIMIT 1 FOR UPDATE');
            if (!$stmtExistingApplication) throw new RuntimeException('INCIDENCE_APPLICATION_READ_FAILED');
            $revisionId = (int)$incidence['id_incidencia_revision'];
            $stmtExistingApplication->bind_param('ii', $revisionId, $shiftId);
            if (!$stmtExistingApplication->execute()) { $stmtExistingApplication->close(); throw new RuntimeException('INCIDENCE_APPLICATION_READ_FAILED'); }
            $alreadyApplied = $stmtExistingApplication->get_result()->fetch_assoc();
            $stmtExistingApplication->close();
            $this->assertIncidenceProvenanceForShift($incidence, $calculation, $shift, $alreadyApplied !== null);
            if (($incidence['id_politica_m11'] ?? null) === null && $alreadyApplied !== null) {
                // Preserve an already persisted legacy application but never
                // create a new one from a revision without M11 provenance.
                $applicationIds[] = (int)$alreadyApplied['id'];
                continue;
            }

            $ids = $this->applyIncidenceRevisionToShifts(
                (int)$incidence['id'],
                (int)$incidence['id_incidencia_revision'],
                $workerId,
                $incidence['id_estacion'] === null ? null : (int)$incidence['id_estacion'],
                $scope,
                (string)$incidence['fecha_inicio_local'],
                (string)$incidence['fecha_fin_local'],
                $shiftId
            );
            array_push($applicationIds, ...$ids);
        }

        return $applicationIds;
    }

    /**
     * Validate the immutable M06→M11 authority pinned by Portal3 before the API
     * creates or consumes a derived application. A NULL policy is legacy only
     * when this exact revision already had an application; it is never used to
     * create a new direct effect after the provenance addendum.
     */
    private function assertIncidenceProvenanceForShift(array $incidence, array $calculation, array $shift, bool $applicationExists): void
    {
        $shiftId = (int)($calculation['id_jornada_programada'] ?? 0);
        $workerId = (int)($calculation['id_personal'] ?? 0);
        $stationId = (int)($calculation['id_estacion'] ?? 0);
        $workDate = (string)($calculation['fecha_jornada_local'] ?? '');
        $revisionId = (int)($incidence['id_incidencia_revision'] ?? 0);
        $policyId = $incidence['id_politica_m11'] ?? null;

        if ($shiftId < 1 || $workerId < 1 || $stationId < 1 || $revisionId < 1 || $workDate === '') {
            throw new RuntimeException('INCIDENCE_APPLICATION_SHIFT_CONTEXT_INVALID');
        }
        if ((int)($incidence['id_personal'] ?? 0) !== $workerId
            || !in_array((string)($incidence['alcance_incidencia'] ?? ''), ['WORKER', 'WORKPLACE'], true)
            || (string)($incidence['estado_actual'] ?? '') !== 'ACTIVE'
            || (string)($incidence['estado_revision'] ?? '') !== 'ACTIVE'
            || (int)($incidence['revision_numero'] ?? 0) !== (int)($incidence['revision_actual'] ?? -1)
            || (string)($incidence['fecha_inicio_local'] ?? '') > $workDate
            || (string)($incidence['fecha_fin_local'] ?? '') < $workDate
            || ($incidence['aprobado_por_usuario_id'] ?? null) === null
            || (int)$incidence['aprobado_por_usuario_id'] < 1) {
            throw new RuntimeException('INCIDENCE_CURRENT_REVISION_OR_SCOPE_INVALID');
        }
        if ((string)$incidence['alcance_incidencia'] === 'WORKPLACE'
            && ((int)($incidence['id_estacion'] ?? 0) !== $stationId || (int)($incidence['id_estacion'] ?? 0) < 1)) {
            throw new RuntimeException('INCIDENCE_WORKPLACE_SCOPE_INVALID');
        }

        if ($policyId === null) {
            if (!$applicationExists) {
                throw new RuntimeException('INCIDENCE_POLICY_PROVENANCE_REQUIRED');
            }
            // Preserve already-materialized pre-addendum history. A new row
            // without a pinned policy cannot create a new derived application.
            return;
        }

        $canonicalTypes = [
            'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
            'PERMISSION', 'DISABILITY', 'OFFICIAL_MISSION',
        ];
        $type = (string)($incidence['tipo_incidencia'] ?? '');
        $createdBy = (int)($incidence['creado_por_usuario_id'] ?? 0);
        $approvedBy = (int)($incidence['aprobado_por_usuario_id'] ?? 0);
        $reason = trim((string)($incidence['motivo'] ?? ''));
        $policyWorkplace = (int)($incidence['policy_workplace_id'] ?? 0);
        $policyEffectiveFrom = (string)($incidence['policy_effective_from_local_date'] ?? '');
        $rulesJson = $incidence['incidence_authorization_rules_json'] ?? null;

        if (!in_array($type, $canonicalTypes, true)
            || $createdBy < 1 || $approvedBy < 1
            || $reason === '' || strlen($reason) > 2000
            || $policyWorkplace !== $stationId
            || $policyEffectiveFrom === ''
            || $policyEffectiveFrom > (string)($incidence['fecha_inicio_local'] ?? '')) {
            throw new RuntimeException('INCIDENCE_POLICY_PROVENANCE_INVALID');
        }

        try {
            $rules = is_string($rulesJson) ? json_decode($rulesJson, true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $rules = null;
        }
        if (!is_array($rules) || array_is_list($rules) || count($rules) !== count($canonicalTypes)) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
        }
        foreach ($canonicalTypes as $canonicalType) {
            if (!array_key_exists($canonicalType, $rules) || !is_bool($rules[$canonicalType])) {
                throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
            }
        }
        foreach (array_keys($rules) as $ruleType) {
            if (!in_array($ruleType, $canonicalTypes, true)) {
                throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
            }
        }
        if ($rules[$type] === true && $createdBy === $approvedBy) {
            throw new RuntimeException('INCIDENCE_DIRECTION_SEPARATION_REQUIRED');
        }

        // The pinned policy must be the version effective for this canonical
        // locality on the incidence's effective local start date, not merely
        // an unrelated existing row with a plausible id.
        $stmtPolicy = $this->db->prepare('SELECT id FROM op_rh_v2_attendance_policy_versions
            WHERE workplace_id = ? AND effective_from_local_date <= ?
            ORDER BY effective_from_local_date DESC, policy_version DESC LIMIT 1 FOR UPDATE');
        if (!$stmtPolicy) throw new RuntimeException('INCIDENCE_POLICY_LOOKUP_UNAVAILABLE');
        $incidenceDate = (string)$incidence['fecha_inicio_local'];
        $stmtPolicy->bind_param('is', $stationId, $incidenceDate);
        if (!$stmtPolicy->execute()) { $stmtPolicy->close(); throw new RuntimeException('INCIDENCE_POLICY_LOOKUP_FAILED'); }
        $effectivePolicy = $stmtPolicy->get_result()->fetch_assoc();
        $stmtPolicy->close();
        if (!$effectivePolicy || (int)$effectivePolicy['id'] !== (int)$policyId) {
            throw new RuntimeException('INCIDENCE_POLICY_NOT_EFFECTIVE_FOR_SCOPE');
        }
    }

    private function applyIncidenceRevisionToShifts(
        int $masterId, int $revisionId, int $workerId, ?int $stationId,
        string $alcance, string $fechaStart, string $fechaEnd, ?int $onlyShiftId = null
    ): array {
        if ($alcance !== 'WORKER' && $alcance !== 'WORKPLACE') {
            throw new RuntimeException('INCIDENCE_SCOPE_CANNOT_BE_RESOLVED');
        }
        if ($alcance === 'WORKPLACE' && ($stationId === null || $stationId <= 0)) {
            throw new RuntimeException('INCIDENCE_WORKPLACE_SCOPE_INVALID');
        }

        $sql = "SELECT id, fecha_jornada_local FROM op_rh_v2_jornadas_programadas 
                WHERE id_personal = ? 
                  AND fecha_jornada_local >= ? 
                  AND fecha_jornada_local <= ?
                  AND tipo_jornada = 'SCHEDULED'";
        $types = "iss";
        $binds = [$workerId, $fechaStart, $fechaEnd];

        if ($alcance === 'WORKPLACE' && $stationId !== null) {
            $sql .= " AND id_estacion = ?";
            $types .= "i";
            $binds[] = $stationId;
        }
        if ($onlyShiftId !== null) {
            if ($onlyShiftId <= 0) throw new RuntimeException('INCIDENCE_APPLICATION_SHIFT_INVALID');
            $sql .= " AND id = ?";
            $types .= "i";
            $binds[] = $onlyShiftId;
        }
        $sql .= ' ORDER BY id ASC';

        $stmtS = $this->db->prepare($sql);
        if (!$stmtS) throw new RuntimeException('INCIDENCE_APPLICATION_SHIFT_QUERY_UNAVAILABLE');
        $stmtS->bind_param($types, ...$binds);
        if (!$stmtS->execute()) {
            $stmtS->close();
            throw new RuntimeException('INCIDENCE_APPLICATION_SHIFT_QUERY_FAILED');
        }
        $res = $stmtS->get_result();
        if (!$res) {
            $stmtS->close();
            throw new RuntimeException('INCIDENCE_APPLICATION_SHIFT_QUERY_FAILED');
        }

        $appIds = [];
        $stmtExisting = $this->db->prepare("SELECT id, fecha_jornada_local
            FROM op_rh_v2_incidencias_aplicaciones
            WHERE id_incidencia_revision = ? AND id_jornada_programada = ?
            LIMIT 1");
        $stmtApp = $this->db->prepare("INSERT INTO op_rh_v2_incidencias_aplicaciones
            (id_incidencia_revision, id_jornada_programada, fecha_jornada_local, estado_aplicacion)
            VALUES (?, ?, ?, 'APPLIED')");
        $stmtVerify = $this->db->prepare("SELECT id, id_incidencia_revision, id_jornada_programada,
                fecha_jornada_local, estado_aplicacion
            FROM op_rh_v2_incidencias_aplicaciones WHERE id = ? LIMIT 1");
        if (!$stmtExisting || !$stmtApp || !$stmtVerify) {
            $stmtS->close();
            if ($stmtExisting) $stmtExisting->close();
            if ($stmtApp) $stmtApp->close();
            if ($stmtVerify) $stmtVerify->close();
            throw new RuntimeException('INCIDENCE_APPLICATION_WRITE_UNAVAILABLE');
        }
        while ($shift = $res->fetch_assoc()) {
            $sId = (int)$shift['id'];
            $fLocal = (string)$shift['fecha_jornada_local'];

            $stmtExisting->bind_param('ii', $revisionId, $sId);
            if (!$stmtExisting->execute()) {
                throw new RuntimeException('INCIDENCE_APPLICATION_READ_FAILED');
            }
            $existingResult = $stmtExisting->get_result();
            if (!$existingResult) throw new RuntimeException('INCIDENCE_APPLICATION_READ_FAILED');
            $existing = $existingResult->fetch_assoc();
            $existingResult->free();
            if ($existing !== null) {
                if ((string)$existing['fecha_jornada_local'] !== $fLocal) {
                    throw new RuntimeException('INCIDENCE_APPLICATION_READBACK_MISMATCH');
                }
                $appIds[] = (int)$existing['id'];
                continue;
            }

            $stmtApp->bind_param("iis", $revisionId, $sId, $fLocal);
            if (!$stmtApp->execute()) {
                throw new RuntimeException('INCIDENCE_APPLICATION_INSERT_FAILED');
            }
            $applicationId = (int)$stmtApp->insert_id;
            if ($applicationId <= 0) {
                throw new RuntimeException('INCIDENCE_APPLICATION_INSERT_READBACK_FAILED');
            }
            $stmtVerify->bind_param('i', $applicationId);
            if (!$stmtVerify->execute()) {
                throw new RuntimeException('INCIDENCE_APPLICATION_READBACK_FAILED');
            }
            $storedResult = $stmtVerify->get_result();
            if (!$storedResult) throw new RuntimeException('INCIDENCE_APPLICATION_READBACK_FAILED');
            $stored = $storedResult->fetch_assoc();
            $storedResult->free();
            if ($stored === null
                || (int)$stored['id_incidencia_revision'] !== $revisionId
                || (int)$stored['id_jornada_programada'] !== $sId
                || (string)$stored['fecha_jornada_local'] !== $fLocal
                || (string)$stored['estado_aplicacion'] !== 'APPLIED') {
                throw new RuntimeException('INCIDENCE_APPLICATION_READBACK_MISMATCH');
            }
            $appIds[] = $applicationId;
        }
        $stmtExisting->close();
        $stmtApp->close();
        $stmtVerify->close();
        $stmtS->close();

        return $appIds;
    }

    /**
     * Resolves the authoritative P2 calculation revision for a given worker, workplace, and workday,
     * verifies revision concurrency constraints, and executes administrative evaluation.
     *
     * @param int $workerId Canonical op_rh_personal.id
     * @param int $workplaceId Canonical op_rh_localidades.id
     * @param string $workDate Calendar date YYYY-MM-DD
     * @param array $options Execution options:
     *                       - 'expected_calculation_revision_id' (optional int)
     *                       - 'calculation_revision_id' (optional int)
     *                       - 'human_authorized_falta' (optional bool)
     *                       - 'enforce_p3g_human_falta_gate' (optional bool)
     * @return array Evaluation details matching Contract Section 9.11
     * @throws InvalidArgumentException On invalid inputs
     * @throws RuntimeException On calculation missing (404) or stale revision conflict (409)
     */
    public function evaluateShiftAdministration(int $workerId, int $workplaceId, string $workDate, array $options = []): array {
        if ($workerId <= 0 || $workplaceId <= 0 || empty($workDate)) {
            throw new InvalidArgumentException("Missing or invalid worker_id, workplace_id, or work_date.");
        }

        // Query active/latest P2 calculation revision for worker + workplace + work_date
        $stmtC = $this->db->prepare("SELECT id, id_jornada_programada, revision_numero
            FROM op_rh_v2_calculos_jornada
            WHERE id_personal = ? AND id_estacion = ? AND fecha_jornada_local = ?
            ORDER BY revision_numero DESC, id DESC LIMIT 1");
        if (!$stmtC) {
            throw new RuntimeException("Database error preparing calculation lookup.");
        }
        $stmtC->bind_param("iis", $workerId, $workplaceId, $workDate);
        $stmtC->execute();
        $calc = $stmtC->get_result()->fetch_assoc();
        $stmtC->close();

        if (!$calc) {
            throw new RuntimeException("CALCULATION_NOT_FOUND: No calculation revision found for worker {$workerId}, workplace {$workplaceId}, date {$workDate}.");
        }

        $latestCalcId = (int)$calc['id'];
        $expectedCalcId = isset($options['expected_calculation_revision_id'])
            ? (int)$options['expected_calculation_revision_id']
            : (isset($options['calculation_revision_id']) ? (int)$options['calculation_revision_id'] : null);

        if ($expectedCalcId !== null && $expectedCalcId !== $latestCalcId) {
            throw new RuntimeException("STALE_REVISION_CONFLICT: Expected calculation revision ID {$expectedCalcId} does not match active calculation revision ID {$latestCalcId}.");
        }

        return $this->evaluateCalculationRevision($latestCalcId, $options);
    }
}

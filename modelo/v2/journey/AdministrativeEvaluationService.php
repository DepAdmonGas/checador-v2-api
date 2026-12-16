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

            // Re-read the same immutable M06 evidence when consuming the derived application.
            // Legacy deployments retain their pre-AUTH-02B query shape; partial schemas fail closed.
            $m06AppliedEvidenceSchema = $this->m06OperationalEvidenceSchemaState();
            if ($m06AppliedEvidenceSchema < 0) {
                throw new RuntimeException('M06_AUTHORIZATION_SCHEMA_INCOMPLETE');
            }
            $m06AppliedEvidenceSelect = '';
            $m06AppliedEvidenceJoins = '';
            if ($m06AppliedEvidenceSchema === 1) {
                $m06AppliedEvidenceSelect = ", evidence.id_localidad AS canonical_locality_id,
                    rev.id_m06_responsibility_version, rev.modalidad_autorizacion_m06, rev.id_m06_authorization_evidence,
                    auth_version.id_localidad AS m06_version_locality_id,
                    auth_version.estado AS m06_version_state,
                    auth_version.efectiva_desde_utc AS m06_version_effective_from_utc,
                    auth_version.efectiva_hasta_utc AS m06_version_effective_until_utc,
                    auth_version.publicado_at_utc AS m06_version_published_at_utc,
                    evidence.id AS m06_evidence_id, evidence.id_localidad AS m06_evidence_locality_id,
                    evidence.id_version_responsabilidad AS m06_evidence_responsibility_version_id,
                    evidence.id_politica_m11 AS m06_evidence_policy_id, evidence.accion AS m06_evidence_action,
                    evidence.tipo_incidencia AS m06_evidence_incidence_type, evidence.modalidad AS m06_evidence_modality,
                    evidence.actor_usuario_id AS m06_evidence_actor_id, evidence.puesto_actor_id AS m06_evidence_position_id,
                    evidence.permission_key AS m06_evidence_permission_key, evidence.permission_grant_id AS m06_evidence_grant_id,
                    evidence.permission_decision AS m06_evidence_permission_decision,
                    evidence.permission_grant_snapshot_json AS m06_evidence_grant_snapshot,
                    evidence.alcance_snapshot_json AS m06_evidence_scope_snapshot,
                    evidence.nota_autorizacion AS m06_evidence_note,
                    evidence.idempotency_key_hash AS m06_evidence_idempotency_hash,
                    evidence.evidence_sha256 AS m06_evidence_sha256,
                    evidence.created_at_utc AS m06_evidence_created_at_utc,
                    request_revision.id AS m06_request_revision_id,
                    request_revision.id_incidencia_maestro AS m06_request_master_id,
                    request_revision.revision_numero AS m06_request_revision_number,
                    request_revision.estado_revision AS m06_request_status,
                    request_revision.creado_por_usuario_id AS m06_request_actor_id,
                    request_revision.motivo AS m06_request_motive,
                    request_revision.id_politica_m11 AS m06_request_policy_id,
                    result_link.id_incidencia_revision AS m06_result_revision_id";
                $m06AppliedEvidenceJoins = "LEFT JOIN op_rh_v2_m06_authorization_evidence evidence
                    ON evidence.id = rev.id_m06_authorization_evidence
                LEFT JOIN op_rh_v2_m06_responsibility_versions auth_version
                    ON auth_version.id = rev.id_m06_responsibility_version
                LEFT JOIN op_rh_v2_m06_authorization_evidence_revisions request_link
                    ON request_link.id_evidence = evidence.id AND request_link.relacion = 'REQUEST'
                LEFT JOIN op_rh_v2_incidencias_revisiones request_revision
                    ON request_revision.id = request_link.id_incidencia_revision
                LEFT JOIN op_rh_v2_m06_authorization_evidence_revisions result_link
                    ON result_link.id_evidence = evidence.id AND result_link.relacion = 'RESULT'
                    AND result_link.id_incidencia_revision = rev.id";
            }

            // 4. Resolve active applicable incidence applications for this shift
            $stmtApps = $this->db->prepare("SELECT 
                app.id AS id_aplicacion, app.id_incidencia_revision, app.fecha_jornada_local AS application_work_date,
                app.estado_aplicacion AS application_status,
                m.id, rev.id_incidencia_maestro, rev.revision_numero, rev.estado_revision,
                rev.creado_at_utc AS revision_created_at_utc,
                rev.creado_por_usuario_id, rev.aprobado_por_usuario_id, rev.motivo, rev.id_politica_m11,
                (SELECT request_revision.creado_por_usuario_id
                   FROM op_rh_v2_incidencias_revisiones request_revision
                  WHERE request_revision.id_incidencia_maestro = m.id
                    AND request_revision.revision_numero < rev.revision_numero
                    AND request_revision.estado_revision IN ('PENDING_APPROVAL', 'RESOLVED')
                    AND request_revision.id_politica_m11 = rev.id_politica_m11
                  ORDER BY request_revision.revision_numero DESC
                  LIMIT 1) AS legacy_request_actor_id,
                m.id_personal, m.id_estacion, m.alcance_incidencia, m.fecha_inicio_local, m.fecha_fin_local,
                m.estado_actual, m.revision_actual, m.tipo_incidencia,
                policy.workplace_id AS policy_workplace_id, policy.effective_from_local_date AS policy_effective_from_local_date,
                policy.policy_version, policy.incidence_authorization_rules_json
                {$m06AppliedEvidenceSelect}
                FROM op_rh_v2_incidencias_aplicaciones app
                JOIN op_rh_v2_incidencias_revisiones rev ON app.id_incidencia_revision = rev.id
                JOIN op_rh_v2_incidencias_maestro m ON rev.id_incidencia_maestro = m.id
                LEFT JOIN op_rh_v2_attendance_policy_versions policy ON policy.id = rev.id_politica_m11
                {$m06AppliedEvidenceJoins}
                WHERE app.id_jornada_programada = ? 
                  AND rev.estado_revision = 'ACTIVE' 
                  AND rev.revision_numero = m.revision_actual
                  AND rev.aprobado_por_usuario_id IS NOT NULL
                  AND m.estado_actual = 'ACTIVE'
                  AND m.id_personal = ?
                  AND m.fecha_inicio_local <= ?
                  AND m.fecha_fin_local >= ?
                  AND m.alcance_incidencia IN ('WORKER', 'WORKPLACE')
                ORDER BY app.id ASC
                FOR UPDATE");
            $applicableApps = [];
            if ((string)$shift['tipo_jornada'] === 'SCHEDULED') {
                $stmtApps->bind_param("isss", $jornadaId, $workerId, $workDate, $workDate);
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
                    if ((string)($row['alcance_incidencia'] ?? '') === 'WORKPLACE'
                        && ($row['id_estacion'] ?? null) !== null) {
                        // M06's writer stores the authorized canonical workplace
                        // ID here despite the legacy column name. Do not map this
                        // value through tb_estaciones a second time.
                        $row['master_locality_constraint_id'] = (int)$row['id_estacion'];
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

        $m06ProvenanceSchema = $this->m06OperationalEvidenceSchemaState();
        if ($m06ProvenanceSchema < 0) {
            throw new RuntimeException('M06_AUTHORIZATION_SCHEMA_INCOMPLETE');
        }
        $m06ProvenanceSelect = '';
        $m06ProvenanceJoins = '';
        if ($m06ProvenanceSchema === 1) {
            $m06ProvenanceSelect = ", evidence.id_localidad AS canonical_locality_id,
                r.id_m06_responsibility_version, r.modalidad_autorizacion_m06, r.id_m06_authorization_evidence,
                auth_version.id_localidad AS m06_version_locality_id,
                auth_version.estado AS m06_version_state,
                auth_version.efectiva_desde_utc AS m06_version_effective_from_utc,
                auth_version.efectiva_hasta_utc AS m06_version_effective_until_utc,
                auth_version.publicado_at_utc AS m06_version_published_at_utc,
                evidence.id AS m06_evidence_id, evidence.id_localidad AS m06_evidence_locality_id,
                evidence.id_version_responsabilidad AS m06_evidence_responsibility_version_id,
                evidence.id_politica_m11 AS m06_evidence_policy_id, evidence.accion AS m06_evidence_action,
                evidence.tipo_incidencia AS m06_evidence_incidence_type, evidence.modalidad AS m06_evidence_modality,
                evidence.actor_usuario_id AS m06_evidence_actor_id, evidence.puesto_actor_id AS m06_evidence_position_id,
                evidence.permission_key AS m06_evidence_permission_key, evidence.permission_grant_id AS m06_evidence_grant_id,
                evidence.permission_decision AS m06_evidence_permission_decision,
                evidence.permission_grant_snapshot_json AS m06_evidence_grant_snapshot,
                evidence.alcance_snapshot_json AS m06_evidence_scope_snapshot,
                evidence.nota_autorizacion AS m06_evidence_note,
                evidence.idempotency_key_hash AS m06_evidence_idempotency_hash,
                evidence.evidence_sha256 AS m06_evidence_sha256,
                evidence.created_at_utc AS m06_evidence_created_at_utc,
                request_revision.id AS m06_request_revision_id,
                request_revision.id_incidencia_maestro AS m06_request_master_id,
                request_revision.revision_numero AS m06_request_revision_number,
                request_revision.estado_revision AS m06_request_status,
                request_revision.creado_por_usuario_id AS m06_request_actor_id,
                request_revision.motivo AS m06_request_motive,
                request_revision.id_politica_m11 AS m06_request_policy_id,
                result_link.id_incidencia_revision AS m06_result_revision_id";
            $m06ProvenanceJoins = " LEFT JOIN op_rh_v2_m06_authorization_evidence evidence
                    ON evidence.id = r.id_m06_authorization_evidence
                LEFT JOIN op_rh_v2_m06_responsibility_versions auth_version
                    ON auth_version.id = r.id_m06_responsibility_version
                LEFT JOIN op_rh_v2_m06_authorization_evidence_revisions request_link
                    ON request_link.id_evidence = evidence.id AND request_link.relacion = 'REQUEST'
                LEFT JOIN op_rh_v2_incidencias_revisiones request_revision
                    ON request_revision.id = request_link.id_incidencia_revision
                LEFT JOIN op_rh_v2_m06_authorization_evidence_revisions result_link
                    ON result_link.id_evidence = evidence.id AND result_link.relacion = 'RESULT'
                    AND result_link.id_incidencia_revision = r.id";
        }

        $stmtM = $this->db->prepare("SELECT
                m.id, m.id_personal, m.id_estacion, m.alcance_incidencia,
                m.fecha_inicio_local, m.fecha_fin_local, m.estado_actual, m.revision_actual,
                r.id AS id_incidencia_revision, r.revision_numero, r.estado_revision,
                r.creado_at_utc AS revision_created_at_utc,
                r.creado_por_usuario_id, r.aprobado_por_usuario_id, r.motivo, r.id_politica_m11,
                (SELECT request_revision.creado_por_usuario_id
                   FROM op_rh_v2_incidencias_revisiones request_revision
                  WHERE request_revision.id_incidencia_maestro = m.id
                    AND request_revision.revision_numero < r.revision_numero
                    AND request_revision.estado_revision IN ('PENDING_APPROVAL', 'RESOLVED')
                    AND request_revision.id_politica_m11 = r.id_politica_m11
                  ORDER BY request_revision.revision_numero DESC
                  LIMIT 1) AS legacy_request_actor_id
                {$m06ProvenanceSelect},
                m.tipo_incidencia,
                policy.workplace_id AS policy_workplace_id, policy.effective_from_local_date AS policy_effective_from_local_date,
                policy.policy_version, policy.incidence_authorization_rules_json
            FROM op_rh_v2_incidencias_maestro m
            JOIN op_rh_v2_incidencias_revisiones r
              ON r.id_incidencia_maestro = m.id
             AND r.revision_numero = m.revision_actual
            LEFT JOIN op_rh_v2_attendance_policy_versions policy ON policy.id = r.id_politica_m11
            {$m06ProvenanceJoins}
            WHERE m.id_personal = ?
              AND m.estado_actual = 'ACTIVE'
              AND m.fecha_inicio_local <= ?
              AND m.fecha_fin_local >= ?
              AND r.estado_revision = 'ACTIVE'
              AND (m.alcance_incidencia = 'WORKER'
                   OR m.alcance_incidencia = 'WORKPLACE'
                   OR m.alcance_incidencia NOT IN ('WORKER', 'WORKPLACE'))
            ORDER BY m.id ASC
            FOR UPDATE");
        if (!$stmtM) {
            throw new RuntimeException('ACTIVE_INCIDENCE_QUERY_UNAVAILABLE');
        }
        $stmtM->bind_param('iss', $workerId, $workDate, $workDate);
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

            // The M06 writer validates workplace_id in canonical
            // op_rh_localidades space and persists that value in the legacy
            // master.id_estacion column. Physical tb_estaciones IDs are a
            // separate namespace and must not be re-resolved here.
            $masterLocalityConstraint = null;
            if ($scope === 'WORKPLACE') {
                if (($incidence['id_estacion'] ?? null) === null) {
                    throw new RuntimeException('INCIDENCE_WORKPLACE_SCOPE_INVALID');
                }
                $masterLocalityConstraint = (int)$incidence['id_estacion'];
                $incidence['master_locality_constraint_id'] = $masterLocalityConstraint;
                if ($masterLocalityConstraint !== $stationId) {
                    if ($alreadyApplied !== null) {
                        throw new RuntimeException('INCIDENCE_CANONICAL_LOCALITY_MISMATCH');
                    }
                    continue;
                }
            }

            // WORKER incidences are bound to a canonical locality by their
            // pinned M11 policy, or by AUTH-02 evidence when that contract is
            // installed. The legacy master id_estacion column does not narrow
            // WORKER scope; NULL never invents a locality.
            // Ignore a verifiably foreign-locality incidence for this shift,
            // but still validate any source that claims this shift's locality.
            if ($scope === 'WORKER' && $alreadyApplied === null) {
                $localityCandidates = [
                    (int)($incidence['policy_workplace_id'] ?? 0),
                    (int)($incidence['canonical_locality_id'] ?? 0),
                ];
                $localityCandidates = array_values(array_filter($localityCandidates, static fn(int $id): bool => $id > 0));
                if ($localityCandidates !== [] && !in_array($stationId, $localityCandidates, true)) {
                    continue;
                }
            }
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
                $scope === 'WORKPLACE'
                    ? (int)($incidence['master_locality_constraint_id'] ?? 0)
                    : null,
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
     * Return 1 for a complete AUTH-02B schema, 0 only when no AUTH schema
     * marker exists, and -1 for a partial/inconsistent/unreadable rollout.
     */
    private function m06OperationalEvidenceSchemaState(): int
    {
        try {
            $required = [
                'op_rh_v2_incidencias_revisiones' => [
                    'id', 'creado_at_utc', 'id_m06_responsibility_version',
                    'modalidad_autorizacion_m06', 'id_m06_authorization_evidence',
                ],
                'op_rh_v2_m06_responsibility_versions' => [
                    'id', 'id_localidad', 'version_numero', 'id_version_anterior',
                    'efectiva_desde_utc', 'efectiva_hasta_utc', 'creado_por_usuario_id',
                    'publicado_por_usuario_id', 'motivo', 'idempotency_key_hash',
                    'payload_sha256', 'estado', 'creado_at_utc', 'publicado_at_utc',
                ],
                'op_rh_v2_m06_responsibility_workplace_control' => [
                    'id_localidad', 'ultima_version_numero', 'ultima_version_id',
                    'creado_at_utc', 'actualizado_at_utc',
                ],
                'op_rh_v2_m06_responsibility_rules' => [
                    'id', 'id_version', 'accion', 'tipo_incidencia', 'modalidad',
                ],
                'op_rh_v2_m06_responsibility_rule_positions' => ['id_rule', 'id_puesto'],
                'op_rh_v2_m06_responsibility_rule_users' => ['id_rule', 'id_usuario'],
                'op_rh_v2_m06_responsibility_publication_evidence' => [
                    'id', 'id_version', 'id_actor_usuario', 'id_puesto_actor',
                    'id_permission_grant', 'permission_key', 'permission_principal_type',
                    'permission_principal_id', 'permission_grant_snapshot_json',
                    'alcance_snapshot_json', 'payload_sha256', 'idempotency_key_hash', 'publicado_at_utc',
                ],
                'op_rh_v2_m06_authorization_evidence' => [
                    'id', 'id_localidad', 'id_version_responsabilidad', 'id_politica_m11', 'accion',
                    'tipo_incidencia', 'modalidad', 'actor_usuario_id', 'puesto_actor_id', 'permission_key',
                    'permission_grant_id', 'permission_decision', 'permission_grant_snapshot_json',
                    'alcance_snapshot_json', 'nota_autorizacion', 'idempotency_key_hash',
                    'evidence_sha256', 'created_at_utc',
                ],
                'op_rh_v2_m06_authorization_evidence_revisions' => [
                    'id_evidence', 'id_incidencia_revision', 'relacion',
                ],
            ];
            $requiredTables = array_keys($required);
            $quotedTables = "'" . implode("','", array_map($this->db->real_escape_string(...), $requiredTables)) . "'";
            $tableResult = $this->db->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($quotedTables)");
            if (!$tableResult) return -1;
            $tables = [];
            while ($row = $tableResult->fetch_assoc()) $tables[(string)$row['TABLE_NAME']] = true;
            $tableResult->free();

            // The base M06 revision table is required even on a legacy schema.
            if (!isset($tables['op_rh_v2_incidencias_revisiones'])) return -1;

            $quotedColumns = "'id_m06_responsibility_version','modalidad_autorizacion_m06','id_m06_authorization_evidence'";
            $revisionSignature = $this->db->query("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_incidencias_revisiones'
                  AND COLUMN_NAME IN ($quotedColumns)");
            if (!$revisionSignature) return -1;
            $hasRevisionSignature = (int)($revisionSignature->fetch_assoc()['total'] ?? 0) > 0;
            $revisionSignature->free();

            $authTables = array_values(array_diff($requiredTables, ['op_rh_v2_incidencias_revisiones']));
            $hasAuthTableMarker = array_intersect($authTables, array_keys($tables)) !== [];
            if (!$hasRevisionSignature && !$hasAuthTableMarker) return 0;

            $columnResult = $this->db->query("SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($quotedTables)");
            if (!$columnResult) return -1;
            $found = [];
            while ($row = $columnResult->fetch_assoc()) {
                $found[(string)$row['TABLE_NAME']][(string)$row['COLUMN_NAME']] = true;
            }
            $columnResult->free();
            foreach ($required as $table => $columns) {
                if (!isset($tables[$table])) return -1;
                foreach ($columns as $column) if (empty($found[$table][$column])) return -1;
            }

            $requiredTriggers = [
                'trg_m06_resp_version_insert_sequence', 'trg_m06_resp_control_insert_initial',
                'trg_m06_resp_control_update_successor', 'trg_m06_resp_control_no_delete',
                'trg_m06_resp_version_publish_only', 'trg_m06_resp_version_no_delete',
                'trg_m06_resp_rule_insert_draft', 'trg_m06_resp_rule_update_draft',
                'trg_m06_resp_rule_delete_draft', 'trg_m06_resp_position_insert_draft',
                'trg_m06_resp_position_update_draft', 'trg_m06_resp_position_delete_draft',
                'trg_m06_resp_user_insert_draft', 'trg_m06_resp_user_update_draft',
                'trg_m06_resp_user_delete_draft', 'trg_m06_resp_publication_no_update',
                'trg_m06_resp_publication_no_delete', 'trg_m06_auth_evidence_no_update',
                'trg_m06_auth_evidence_no_delete', 'trg_m06_auth_link_no_update',
                'trg_m06_auth_link_no_delete',
            ];
            $quotedTriggers = "'" . implode("','", array_map($this->db->real_escape_string(...), $requiredTriggers)) . "'";
            $triggerResult = $this->db->query("SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS
                WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ($quotedTriggers)");
            if (!$triggerResult) return -1;
            $triggers = [];
            while ($row = $triggerResult->fetch_assoc()) $triggers[(string)$row['TRIGGER_NAME']] = true;
            $triggerResult->free();
            foreach ($requiredTriggers as $trigger) if (empty($triggers[$trigger])) return -1;

            return 1;
        } catch (Throwable) {
            return -1;
        }
    }

    /**
     * Read the durable per-locality activation record. A published version is
     * a one-way cutover marker; expiration never restores the legacy contract.
     */
    private function m06WorkplaceActivationState(int $localityId): array
    {
        if ($localityId < 1) throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_INVALID');
        $stmt = $this->db->prepare("SELECT
                control.id_localidad AS control_locality_id,
                control.ultima_version_numero AS control_version_number,
                control.ultima_version_id AS control_version_id,
                latest.version_numero AS latest_version_number,
                latest.estado AS latest_version_state,
                latest.efectiva_desde_utc AS latest_effective_from_utc,
                latest.efectiva_hasta_utc AS latest_effective_until_utc,
                latest.publicado_at_utc AS latest_published_at_utc,
                first_version.id AS first_version_id,
                first_version.estado AS first_version_state,
                first_version.publicado_at_utc AS first_published_at_utc,
                (SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_versions v
                 WHERE v.id_localidad = requested.id_localidad) AS responsibility_version_count,
                (SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_versions v
                 WHERE v.id_localidad = requested.id_localidad AND v.estado = 'PUBLISHED') AS published_version_count,
                (SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_publication_evidence p
                 JOIN op_rh_v2_m06_responsibility_versions v ON v.id = p.id_version
                 WHERE v.id_localidad = requested.id_localidad AND v.estado = 'PUBLISHED') AS publication_evidence_count,
                (SELECT COUNT(*) FROM op_rh_v2_m06_authorization_evidence e
                 WHERE e.id_localidad = requested.id_localidad) AS authorization_evidence_count,
                (SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_publication_evidence p
                 WHERE p.id_version = first_version.id) AS first_publication_evidence_count,
                (SELECT COUNT(*) FROM op_rh_v2_m06_responsibility_publication_evidence p
                 WHERE p.id_version = latest.id) AS latest_publication_evidence_count
            FROM (SELECT ? AS id_localidad) requested
            LEFT JOIN op_rh_v2_m06_responsibility_workplace_control control
              ON control.id_localidad = requested.id_localidad
            LEFT JOIN op_rh_v2_m06_responsibility_versions latest
              ON latest.id = control.ultima_version_id AND latest.id_localidad = control.id_localidad
            LEFT JOIN op_rh_v2_m06_responsibility_versions first_version
              ON first_version.id_localidad = control.id_localidad AND first_version.version_numero = 1");
        if (!$stmt) throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_UNAVAILABLE');
        $stmt->bind_param('i', $localityId);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_UNAVAILABLE'); }
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        if (!is_array($row)) throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_UNAVAILABLE');

        $controlLocalityId = ($row['control_locality_id'] ?? null) === null ? 0 : (int)$row['control_locality_id'];
        $controlVersionNumber = ($row['control_version_number'] ?? null) === null ? -1 : (int)$row['control_version_number'];
        $controlVersionId = ($row['control_version_id'] ?? null) === null ? 0 : (int)$row['control_version_id'];
        $versionCount = (int)($row['responsibility_version_count'] ?? -1);
        $publishedCount = (int)($row['published_version_count'] ?? -1);
        $publicationEvidenceCount = (int)($row['publication_evidence_count'] ?? -1);
        $evidenceCount = (int)($row['authorization_evidence_count'] ?? -1);

        if ($controlLocalityId === 0) {
            if ($versionCount !== 0 || $publishedCount !== 0 || $publicationEvidenceCount !== 0 || $evidenceCount !== 0) {
                throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_INVALID');
            }
            return ['state' => 'NEVER_ACTIVATED', 'activated_at_utc' => null];
        }
        if ($controlLocalityId !== $localityId || $versionCount < 0 || $publishedCount < 0
            || $publicationEvidenceCount < 0 || $evidenceCount < 0) {
            throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_INVALID');
        }
        if ($controlVersionNumber === 0 && $controlVersionId === 0 && $publishedCount === 0
            && $publicationEvidenceCount === 0 && $evidenceCount === 0) {
            return ['state' => 'NEVER_ACTIVATED', 'activated_at_utc' => null];
        }
        if ($controlVersionNumber < 1 || $controlVersionId < 1
            || $controlVersionNumber !== (int)($row['latest_version_number'] ?? 0)
            || (string)($row['latest_version_state'] ?? '') !== 'PUBLISHED'
            || $publishedCount !== $controlVersionNumber
            || $publicationEvidenceCount !== $publishedCount
            || (int)($row['first_version_id'] ?? 0) < 1
            || (string)($row['first_version_state'] ?? '') !== 'PUBLISHED'
            || (int)($row['first_publication_evidence_count'] ?? 0) !== 1
            || (int)($row['latest_publication_evidence_count'] ?? 0) !== 1) {
            throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_INVALID');
        }
        $activatedAt = $this->normalizeM06UtcDateTime($row['first_published_at_utc'] ?? null);
        $latestPublishedAt = $this->normalizeM06UtcDateTime($row['latest_published_at_utc'] ?? null);
        $latestEffectiveFrom = $this->normalizeM06UtcDateTime($row['latest_effective_from_utc'] ?? null);
        $latestEffectiveUntil = ($row['latest_effective_until_utc'] ?? null) === null
            ? null : $this->normalizeM06UtcDateTime($row['latest_effective_until_utc']);
        if ($activatedAt === null || $latestPublishedAt === null || $latestPublishedAt < $activatedAt
            || $latestEffectiveFrom === null
            || (($row['latest_effective_until_utc'] ?? null) !== null && $latestEffectiveUntil === null)
            || ($latestEffectiveUntil !== null && $latestEffectiveUntil <= $latestEffectiveFrom)) {
            throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_INVALID');
        }
        return ['state' => 'ACTIVATED', 'activated_at_utc' => $activatedAt];
    }

    private function normalizeM06UtcDateTime(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?\z/D', $value, $matches)) {
            return null;
        }
        $fraction = str_pad($matches[2] ?? '', 6, '0');
        $normalized = $matches[1] . '.' . $fraction;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $normalized, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || (is_array($errors) && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0))
            || $date->format('Y-m-d H:i:s.u') !== $normalized) {
            return null;
        }
        return $normalized;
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
        $masterLocalityConstraint = (int)($incidence['master_locality_constraint_id'] ?? 0);
        $policyWorkplace = (int)($incidence['policy_workplace_id'] ?? 0);
        $evidenceLocality = (int)($incidence['canonical_locality_id'] ?? 0);
        $activationLocality = $evidenceLocality > 0 ? $evidenceLocality
            : ($policyWorkplace > 0 ? $policyWorkplace : $stationId);
        $evidenceReferenceId = (int)($incidence['id_m06_authorization_evidence'] ?? 0);
        $evidenceRowId = (int)($incidence['m06_evidence_id'] ?? 0);
        $responsibilityVersionId = (int)($incidence['id_m06_responsibility_version'] ?? 0);
        $authorizationModality = $incidence['modalidad_autorizacion_m06'] ?? null;
        $hasAuthorizationMarkers = $evidenceReferenceId > 0 || $evidenceRowId > 0
            || $responsibilityVersionId > 0 || $authorizationModality !== null;
        $hasM06EvidenceContract = false;

        if ($shiftId < 1 || $workerId < 1 || $stationId < 1 || $revisionId < 1 || $workDate === '') {
            throw new RuntimeException('INCIDENCE_APPLICATION_SHIFT_CONTEXT_INVALID');
        }
        if ((int)($incidence['id_personal'] ?? 0) !== $workerId
            || !in_array((string)($incidence['alcance_incidencia'] ?? ''), ['WORKER', 'WORKPLACE'], true)
            || (string)($incidence['estado_actual'] ?? '') !== 'ACTIVE'
            || (string)($incidence['estado_revision'] ?? '') !== 'ACTIVE'
            || (int)($incidence['revision_numero'] ?? 0) !== (int)($incidence['revision_actual'] ?? -1)
            || (string)($incidence['fecha_inicio_local'] ?? '') > $workDate
            || (string)($incidence['fecha_fin_local'] ?? '') < $workDate) {
            throw new RuntimeException('INCIDENCE_CURRENT_REVISION_OR_SCOPE_INVALID');
        }
        if ((string)$incidence['alcance_incidencia'] === 'WORKPLACE'
            && ($masterLocalityConstraint !== $stationId || $masterLocalityConstraint < 1)) {
            throw new RuntimeException('INCIDENCE_WORKPLACE_SCOPE_INVALID');
        }

        $m06SchemaState = $this->m06OperationalEvidenceSchemaState();
        if ($m06SchemaState < 0) {
            throw new RuntimeException('M06_AUTHORIZATION_SCHEMA_INCOMPLETE');
        }
        $legacyContract = $m06SchemaState === 0;
        if ($m06SchemaState === 1) {
            foreach ([
                'canonical_locality_id', 'id_m06_responsibility_version',
                'modalidad_autorizacion_m06', 'id_m06_authorization_evidence',
                'm06_evidence_id', 'revision_created_at_utc',
            ] as $requiredField) {
                if (!array_key_exists($requiredField, $incidence)) {
                    throw new RuntimeException('M06_AUTHORIZATION_SCHEMA_INCOMPLETE');
                }
            }
            $activation = $this->m06WorkplaceActivationState($activationLocality);
            if ($activation['state'] === 'NEVER_ACTIVATED') {
                if ($hasAuthorizationMarkers) {
                    throw new RuntimeException('INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID');
                }
                $legacyContract = true;
            } elseif ($activation['state'] === 'ACTIVATED') {
                if ($hasAuthorizationMarkers) {
                    if ($evidenceReferenceId < 1 || $evidenceRowId !== $evidenceReferenceId
                        || $responsibilityVersionId < 1 || !is_string($authorizationModality)
                        || $authorizationModality === '' || $evidenceLocality !== $activationLocality) {
                        throw new RuntimeException('INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID');
                    }
                    $hasM06EvidenceContract = true;
                } else {
                    $revisionCreatedAt = $this->normalizeM06UtcDateTime($incidence['revision_created_at_utc'] ?? null);
                    if ($revisionCreatedAt === null || $revisionCreatedAt >= (string)$activation['activated_at_utc']) {
                        throw new RuntimeException('INCIDENCE_AUTHORIZATION_EVIDENCE_REQUIRED');
                    }
                    // A legacy revision remains governed by its pre-activation
                    // provenance. Missing evidence is not a legacy signal by itself.
                    $legacyContract = true;
                }
            } else {
                throw new RuntimeException('M06_AUTHORIZATION_ACTIVATION_INVALID');
            }
        } elseif ($hasAuthorizationMarkers) {
            // AUTH references cannot be interpreted when their governing schema
            // is absent or unreadable.
            throw new RuntimeException('M06_AUTHORIZATION_SCHEMA_INCOMPLETE');
        }

        if ($policyId === null) {
            if (!$applicationExists || !$legacyContract) {
                throw new RuntimeException('INCIDENCE_POLICY_PROVENANCE_REQUIRED');
            }
            // Preserve only an already-materialized legacy result. New effects
            // still require a pinned M11 policy.
            return;
        }

        $canonicalTypes = [
            'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
            'PERMISSION', 'DISABILITY', 'OFFICIAL_MISSION',
        ];
        $type = (string)($incidence['tipo_incidencia'] ?? '');
        $createdBy = (int)($incidence['creado_por_usuario_id'] ?? 0);
        $approvedBy = ($incidence['aprobado_por_usuario_id'] ?? null) === null ? 0 : (int)$incidence['aprobado_por_usuario_id'];
        $reason = trim((string)($incidence['motivo'] ?? ''));
        $policyEffectiveFrom = (string)($incidence['policy_effective_from_local_date'] ?? '');
        $rulesJson = $incidence['incidence_authorization_rules_json'] ?? null;
        $canonicalLocalityId = $hasM06EvidenceContract
            ? (int)($incidence['canonical_locality_id'] ?? 0)
            : $policyWorkplace;
        $masterLocalityConstraint = (int)($incidence['master_locality_constraint_id'] ?? 0);
        if (!in_array($type, $canonicalTypes, true)
            || $createdBy < 1
            || !$this->isValidM06Motive($reason)
            || $policyWorkplace !== $canonicalLocalityId
            || ($masterLocalityConstraint > 0 && $masterLocalityConstraint !== $canonicalLocalityId)
            || $policyEffectiveFrom === ''
            || $policyEffectiveFrom > (string)($incidence['fecha_inicio_local'] ?? '')) {
            throw new RuntimeException('INCIDENCE_POLICY_PROVENANCE_INVALID');
        }

        if (!$hasM06EvidenceContract) {
            // In the pre-AUTH-02B schema, the pinned M11 policy is the only
            // canonical locality source. It must still match this scheduled
            // shift; otherwise a worker-wide row could cross localities.
            if ($canonicalLocalityId < 1 || $canonicalLocalityId !== $stationId) {
                throw new RuntimeException('INCIDENCE_POLICY_PROVENANCE_INVALID');
            }
            // Old API / old Portal3 / old schema compatibility. AUTH-02B
            // evidence is not installed, so this branch keeps the published
            // pre-addendum contract without claiming new provenance.
            if ($approvedBy < 1) throw new RuntimeException('INCIDENCE_POLICY_PROVENANCE_INVALID');
        } else {
            if ($canonicalLocalityId < 1 || $canonicalLocalityId !== $stationId) {
                // op_rh_v2_jornadas_programadas.id_estacion references the
                // canonical op_rh_localidades namespace (not tb_estaciones).
                throw new RuntimeException('INCIDENCE_CANONICAL_LOCALITY_MISMATCH');
            }
            $this->assertM06OperationalEvidence($incidence, $rulesJson, $canonicalTypes, $type, $createdBy, $approvedBy, (int)$policyId, $canonicalLocalityId);
        }

        try {
            $rules = is_string($rulesJson) ? json_decode($rulesJson, true, 32, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $rules = null;
        }
        $activeRuleTypes = [
            'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
            'PERMISSION', 'DISABILITY',
        ];
        if (!is_array($rules) || array_is_list($rules)
            || (count($rules) !== count($activeRuleTypes) && count($rules) !== count($canonicalTypes))) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
        }
        foreach ($activeRuleTypes as $activeRuleType) {
            if (!array_key_exists($activeRuleType, $rules) || !is_bool($rules[$activeRuleType])) {
                throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
            }
        }
        foreach ($rules as $ruleType => $ruleValue) {
            if (!in_array($ruleType, $canonicalTypes, true) || !is_bool($ruleValue)) {
                throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
            }
        }
        if (!array_key_exists($type, $rules)) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
        }
        if (!$hasM06EvidenceContract && $rules[$type] === true) {
            // In append-only M06, the active result revision is authored by the
            // approver. When its preceding row is the request being authorized,
            // compare against that request author; otherwise preserve the
            // inherited legacy creator/approver separation check.
            $legacyRequestActor = (int)($incidence['legacy_request_actor_id'] ?? 0);
            $separationActor = $legacyRequestActor > 0 ? $legacyRequestActor : $createdBy;
            if ($separationActor === $approvedBy) {
                throw new RuntimeException('INCIDENCE_DIRECTION_SEPARATION_REQUIRED');
            }
        }

        // The pinned policy must be the version effective for this canonical
        // locality on the incidence's effective local start date, not merely
        // an unrelated existing row with a plausible id.
        $stmtPolicy = $this->db->prepare('SELECT id FROM op_rh_v2_attendance_policy_versions
            WHERE workplace_id = ? AND effective_from_local_date <= ?
            ORDER BY effective_from_local_date DESC, policy_version DESC LIMIT 1 FOR UPDATE');
        if (!$stmtPolicy) throw new RuntimeException('INCIDENCE_POLICY_LOOKUP_UNAVAILABLE');
        $incidenceDate = (string)$incidence['fecha_inicio_local'];
        $stmtPolicy->bind_param('is', $canonicalLocalityId, $incidenceDate);
        if (!$stmtPolicy->execute()) { $stmtPolicy->close(); throw new RuntimeException('INCIDENCE_POLICY_LOOKUP_FAILED'); }
        $effectivePolicy = $stmtPolicy->get_result()->fetch_assoc();
        $stmtPolicy->close();
        if (!$effectivePolicy || (int)$effectivePolicy['id'] !== (int)$policyId) {
            throw new RuntimeException('INCIDENCE_POLICY_NOT_EFFECTIVE_FOR_SCOPE');
        }
    }

    private function isValidM06Motive(string $reason): bool
    {
        return trim($reason) !== '' && strlen($reason) <= 2000 && preg_match('//u', $reason) === 1;
    }

    /** Validate append-only M06 evidence and its exact REQUEST/RESULT revision edges. */
    private function assertM06OperationalEvidence(
        array $incidence,
        mixed $rulesJson,
        array $canonicalTypes,
        string $type,
        int $createdBy,
        int $approvedBy,
        int $policyId,
        int $localityId
    ): void {
        $evidenceId = (int)($incidence['m06_evidence_id'] ?? 0);
        $revisionId = (int)($incidence['id_incidencia_revision'] ?? 0);
        $masterId = (int)($incidence['id'] ?? 0);
        $action = (string)($incidence['m06_evidence_action'] ?? '');
        $modality = (string)($incidence['m06_evidence_modality'] ?? '');
        $versionId = (int)($incidence['id_m06_responsibility_version'] ?? 0);
        $actorId = (int)($incidence['m06_evidence_actor_id'] ?? 0);
        $positionId = (int)($incidence['m06_evidence_position_id'] ?? 0);
        $requestId = ($incidence['m06_request_revision_id'] ?? null) === null ? 0 : (int)$incidence['m06_request_revision_id'];
        $evidenceCreatedAt = $this->normalizeM06UtcDateTime($incidence['m06_evidence_created_at_utc'] ?? null);
        $versionEffectiveFrom = $this->normalizeM06UtcDateTime($incidence['m06_version_effective_from_utc'] ?? null);
        $versionEffectiveUntil = ($incidence['m06_version_effective_until_utc'] ?? null) === null
            ? null : $this->normalizeM06UtcDateTime($incidence['m06_version_effective_until_utc']);
        $versionPublishedAt = $this->normalizeM06UtcDateTime($incidence['m06_version_published_at_utc'] ?? null);
        if ($evidenceId < 1 || (int)($incidence['id_m06_authorization_evidence'] ?? 0) !== $evidenceId
            || (int)($incidence['m06_result_revision_id'] ?? 0) !== $revisionId
            || $versionId < 1 || (int)($incidence['m06_evidence_responsibility_version_id'] ?? 0) !== $versionId
            || (int)($incidence['m06_version_locality_id'] ?? 0) !== $localityId
            || (string)($incidence['m06_version_state'] ?? '') !== 'PUBLISHED'
            || $versionEffectiveFrom === null || $versionPublishedAt === null
            || ($incidence['m06_version_effective_until_utc'] ?? null) !== null && $versionEffectiveUntil === null
            || $evidenceCreatedAt === null || $versionPublishedAt > $evidenceCreatedAt
            || $versionEffectiveFrom > $evidenceCreatedAt
            || ($versionEffectiveUntil !== null && $evidenceCreatedAt >= $versionEffectiveUntil)
            || (int)($incidence['m06_evidence_locality_id'] ?? 0) !== $localityId
            || (int)($incidence['m06_evidence_policy_id'] ?? 0) !== $policyId
            || (int)($incidence['id_politica_m11'] ?? 0) !== $policyId
            || (string)($incidence['m06_evidence_incidence_type'] ?? '') !== $type
            || (string)($incidence['modalidad_autorizacion_m06'] ?? '') !== $modality
            || (string)($incidence['m06_evidence_permission_decision'] ?? '') !== 'ALLOW'
            || $actorId < 1 || $actorId !== $createdBy || $positionId < 1
            || !in_array($modality, ['POSITION', 'USER', 'POSITION_AND_USER', 'DIRECT'], true)
            || (string)($incidence['m06_evidence_sha256'] ?? '') === ''
            || (string)($incidence['m06_evidence_permission_key'] ?? '') === ''
            || (int)($incidence['m06_evidence_grant_id'] ?? 0) < 1
            || !in_array($action, ['CREATE', 'REVISE', 'APPROVE'], true)) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID');
        }

        $grantSnapshot = json_decode((string)($incidence['m06_evidence_grant_snapshot'] ?? ''), true);
        $scopeSnapshot = json_decode((string)($incidence['m06_evidence_scope_snapshot'] ?? ''), true);
        if (!is_array($grantSnapshot) || !is_array($scopeSnapshot)
            || (int)($grantSnapshot['id'] ?? 0) !== (int)$incidence['m06_evidence_grant_id']
            || (string)($grantSnapshot['permission_key'] ?? '') !== (string)$incidence['m06_evidence_permission_key']
            || !in_array((string)($grantSnapshot['principal_type'] ?? ''), ['POSITION', 'USER'], true)
            || (int)($grantSnapshot['active'] ?? 0) !== 1 || (int)($grantSnapshot['granted'] ?? 0) !== 1
            || ($grantSnapshot['principal_type'] === 'USER' && (int)$grantSnapshot['principal_id'] !== $actorId)
            || ($grantSnapshot['principal_type'] === 'POSITION' && (int)$grantSnapshot['principal_id'] !== $positionId)
            || !in_array($localityId, array_map('intval', is_array($scopeSnapshot['authorized_locality_ids'] ?? null) ? $scopeSnapshot['authorized_locality_ids'] : []), true)
            || (int)($scopeSnapshot['workplace_id'] ?? 0) !== $localityId
            || (string)($scopeSnapshot['responsibility_path'] ?? '') !== 'NEW'
            || (int)($scopeSnapshot['responsibility_version_id'] ?? 0) !== $versionId
            || (int)($scopeSnapshot['actor_user_id'] ?? 0) !== $actorId
            || (int)($scopeSnapshot['actor_position_id'] ?? 0) !== $positionId) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_EVIDENCE_INVALID');
        }
        $validFrom = isset($grantSnapshot['valid_from_utc']) && $grantSnapshot['valid_from_utc'] !== null
            ? (string)$grantSnapshot['valid_from_utc'] : null;
        $validUntil = isset($grantSnapshot['valid_until_utc']) && $grantSnapshot['valid_until_utc'] !== null
            ? (string)$grantSnapshot['valid_until_utc'] : null;
        if (($validFrom !== null && $validFrom > $evidenceCreatedAt)
            || ($validUntil !== null && $validUntil <= $evidenceCreatedAt)) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_GRANT_SNAPSHOT_INVALID');
        }

        $payload = [
            'id_localidad' => $localityId,
            'id_version_responsabilidad' => $versionId,
            'id_politica_m11' => $policyId,
            'accion' => $action,
            'tipo_incidencia' => $type,
            'modalidad' => $modality,
            'actor_usuario_id' => $actorId,
            'puesto_actor_id' => $positionId,
            'permission_key' => (string)$incidence['m06_evidence_permission_key'],
            'permission_grant_id' => (int)$incidence['m06_evidence_grant_id'],
            'permission_decision' => 'ALLOW',
            'permission_grant_snapshot_json' => (string)$incidence['m06_evidence_grant_snapshot'],
            'alcance_snapshot_json' => (string)$incidence['m06_evidence_scope_snapshot'],
            'nota_autorizacion' => $incidence['m06_evidence_note'] ?? null,
            'idempotency_key_hash' => (string)($incidence['m06_evidence_idempotency_hash'] ?? ''),
            'created_at_utc' => $evidenceCreatedAt,
        ];
        $canonicalEvidence = json_encode($payload + [
            'request_revision_id' => $requestId > 0 ? $requestId : null,
            'result_revision_number' => (int)($incidence['revision_numero'] ?? 0),
            'incidence_master_id' => $masterId,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (!preg_match('/\A[a-f0-9]{64}\z/D', (string)$payload['idempotency_key_hash'])
            || !hash_equals(hash('sha256', $canonicalEvidence), (string)$incidence['m06_evidence_sha256'])) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_EVIDENCE_HASH_INVALID');
        }

        $expectedPermission = match ($action) {
            'CREATE' => 'checador.incidencias.crear',
            'REVISE' => 'checador.incidencias.corregir',
            'APPROVE' => 'checador.incidencias.autorizar',
            default => '',
        };
        if ((string)$incidence['m06_evidence_permission_key'] !== $expectedPermission) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_CAPABILITY_INVALID');
        }

        $rules = null;
        try { $rules = is_string($rulesJson) ? json_decode($rulesJson, true, 32, JSON_THROW_ON_ERROR) : null; } catch (Throwable) {}
        $activeRuleTypes = [
            'AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE', 'VACATION',
            'PERMISSION', 'DISABILITY',
        ];
        if (!is_array($rules) || array_is_list($rules)
            || (count($rules) !== count($activeRuleTypes) && count($rules) !== count($canonicalTypes))) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
        }
        foreach ($activeRuleTypes as $activeRuleType) {
            if (!array_key_exists($activeRuleType, $rules) || !is_bool($rules[$activeRuleType])) {
                throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
            }
        }
        foreach ($rules as $ruleKey => $ruleVal) {
            if (!in_array($ruleKey, $canonicalTypes, true) || !is_bool($ruleVal)) {
                throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
            }
        }
        if (!array_key_exists($type, $rules)) {
            throw new RuntimeException('INCIDENCE_AUTHORIZATION_RULES_INVALID');
        }

        // Bind the result motive to the exact request revision being evaluated.
        // The similarly named variable in assertIncidenceProvenanceForShift() is local there.
        $reason = trim((string)($incidence['motivo'] ?? ''));

        if ($modality === 'DIRECT') {
            if (!in_array($type, ['AUTHORIZED_LATENESS', 'AUTHORIZED_EARLY_DEPARTURE'], true)
                || $rules[$type] !== false || $approvedBy !== 0 || !in_array($action, ['CREATE', 'REVISE'], true)
                || $requestId !== 0) {
                throw new RuntimeException('INCIDENCE_DIRECT_ACTIVATION_INVALID');
            }
            return;
        }
        if ($rules[$type] !== true || $action !== 'APPROVE' || $approvedBy !== $actorId
            || $requestId < 1 || (int)($incidence['m06_request_master_id'] ?? 0) !== $masterId
            || (int)($incidence['m06_request_revision_number'] ?? 0) >= (int)($incidence['revision_numero'] ?? 0)
            || (string)($incidence['m06_request_status'] ?? '') !== 'PENDING_APPROVAL'
            || (int)($incidence['m06_request_actor_id'] ?? 0) < 1
            || (int)$incidence['m06_request_actor_id'] === $actorId
            || (int)($incidence['m06_request_policy_id'] ?? 0) !== $policyId
            || !$this->isValidM06Motive((string)($incidence['m06_request_motive'] ?? ''))
            || $reason !== trim((string)$incidence['m06_request_motive'])) {
            throw new RuntimeException('INCIDENCE_REQUEST_PROVENANCE_INVALID');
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

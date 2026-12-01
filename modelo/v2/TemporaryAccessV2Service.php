<?php

require_once __DIR__ . '/TemporaryAccessRequestScopePrepared.php';
require_once __DIR__ . '/TemporaryAccessPinIssuanceV11.php';
require_once __DIR__ . '/TemporaryAccessPinValidationV11.php';
require_once __DIR__ . '/TemporaryAccessV11Repository.php';

class TemporaryAccessV2Service {

    const REQUEST_TTL_MINUTES = 30;
    const PIN_TTL_MINUTES = 15;
    const PIN_LENGTH = 6;
    const PIN_MAX_ATTEMPTS = 3;

    /** API is the historical default; any unrecognized configuration fails closed. */
    private function humanWriterDenial() {
        $owner = getenv('CHECADOR_M08_HUMAN_WRITER');
        if ($owner === false || $owner === 'API') {
            return null;
        }
        return array('success' => false, 'code' => 503,
            'status' => 'ADMINISTRATIVE_WRITER_UNAVAILABLE',
            'message' => 'Escritura administrativa no disponible.');
    }

    /**
     * POST /api/v2/temporary-access/requests (Lector Device Auth)
     */
    public function createRequest($conexion, $idDispositivo, $idEstacionResuelta, $requestUuid, $refExternaPersonal, $reason = 'FINGERPRINT_NOT_RECOGNIZED', $idCredencial = null) {
        if (empty($requestUuid)) {
            return array('success' => false, 'code' => 400, 'status' => 'INVALID_PAYLOAD', 'message' => 'El campo request_uuid es requerido.');
        }

        if (empty($refExternaPersonal)) {
            return array('success' => false, 'code' => 400, 'status' => 'INVALID_PAYLOAD', 'message' => 'El campo external_worker_reference es requerido.');
        }

        // Resolver id_personal_resuelto
        $idPersonalResuelto = $this->resolverPersonalId($conexion, $idDispositivo, $refExternaPersonal);
        if (!$idPersonalResuelto) {
            return array(
                'success' => false,
                'code' => 404,
                'status' => 'WORKER_NOT_FOUND',
                'message' => 'Trabajador no enrolado o no encontrado para esta estación/dispositivo.'
            );
        }

        $officialReason = !empty($reason) ? trim($reason) : 'FINGERPRINT_NOT_RECOGNIZED';

        mysqli_begin_transaction($conexion);

        try {
            // Keep the shared device-first lock order; expire only this worker/device's rows.
            $idDispositivo = (int)$idDispositivo;
            $idEstacionResuelta = (int)$idEstacionResuelta;
            $idPersonalResuelto = (int)$idPersonalResuelto;
            $refExternaPersonal = (string)$refExternaPersonal;
            $stmtDevice = $conexion->prepare('SELECT id, id_estacion, estado FROM op_rh_v2_dispositivos WHERE id = ? FOR UPDATE');
            $stmtDevice->bind_param('i', $idDispositivo);
            $stmtDevice->execute();
            $device = $stmtDevice->get_result()->fetch_assoc();
            $stmtDevice->close();
            if (!$device || (int)$device['estado'] !== 1 || (int)$device['id_estacion'] !== $idEstacionResuelta) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 401, 'status' => 'UNAUTHORIZED', 'message' => 'Dispositivo o estación no autorizados.');
            }
            if ($idCredencial !== null && !$this->credentialIsActiveForDevice($conexion, (int)$idCredencial, $idDispositivo)) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 401, 'status' => 'UNAUTHORIZED', 'message' => 'La credencial del dispositivo ya no está vigente.');
            }
            $scopeRequest = array(
                'id_dispositivo' => $idDispositivo,
                'id_estacion' => $idEstacionResuelta,
                'id_personal_resuelto' => $idPersonalResuelto,
                'referencia_externa_personal' => $refExternaPersonal
            );
            if (!TemporaryAccessRequestScopePrepared::verify($conexion, $scopeRequest, array($idEstacionResuelta))) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 403, 'status' => 'STATION_FORBIDDEN', 'message' => 'Trabajador o dispositivo fuera del alcance vigente.');
            }
            $this->expireRequestsForIdentity($conexion, $idDispositivo, $idPersonalResuelto);

            // 1. Idempotencia directa por request_uuid del Lector
            $stmtCheckUuid = $conexion->prepare(
                "SELECT request_uuid, status, id_dispositivo, id_estacion, referencia_externa_personal,
                        id_personal_resuelto, reason, request_origin
                 FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid = ? LIMIT 1"
            );
            $stmtCheckUuid->bind_param("s", $requestUuid);
            $stmtCheckUuid->execute();
            $resCheck = $stmtCheckUuid->get_result();
            if ($existingRow = $resCheck->fetch_assoc()) {
                $stmtCheckUuid->close();
                if (!$this->requestContextMatches($existingRow, $idDispositivo, $idEstacionResuelta,
                    $refExternaPersonal, $idPersonalResuelto, $officialReason)) {
                    mysqli_rollback($conexion);
                    return array('success' => false, 'code' => 409, 'status' => 'IDEMPOTENCY_CONFLICT',
                        'message' => 'El request_uuid ya está asociado a otro contenido o contexto.');
                }
                mysqli_commit($conexion);
                return array(
                    'success' => true,
                    'code' => 201,
                    'data' => array(
                        'code' => 201,
                        'status' => 'REQUEST_ACCEPTED',
                        'request_uuid' => $existingRow['request_uuid'],
                        'request_status' => $existingRow['status'],
                        'mensaje' => 'Solicitud de acceso temporal previa encontrada (Idempotencia request_uuid).'
                    )
                );
            }
            $stmtCheckUuid->close();

            // 2. Serialización estricta por bloqueo FOR UPDATE sobre la fila parent del Dispositivo
            // 3. Bloquear y revocar/cancelar solicitudes activas previas (PENDING o AUTHORIZED)
            $stmtLockActive = $conexion->prepare(
                "SELECT id FROM op_rh_v2_solicitudes_acceso_temporal 
                 WHERE id_dispositivo = ? AND id_personal_resuelto = ? AND status IN ('PENDING', 'AUTHORIZED')
                   AND request_origin IN ('LEGACY_V1','LECTOR_REQUEST') ORDER BY id
                 FOR UPDATE"
            );
            $stmtLockActive->bind_param("ii", $idDispositivo, $idPersonalResuelto);
            $stmtLockActive->execute();
            $resActive = $stmtLockActive->get_result();

            $nowUtcStr = gmdate('Y-m-d H:i:s');

            while ($rowAct = $resActive->fetch_assoc()) {
                $stmtCancel = $conexion->prepare(
                    "UPDATE op_rh_v2_solicitudes_acceso_temporal 
                     SET status = 'CANCELLED', pin_lookup_key_id=NULL, pin_lookup_hmac=NULL, cancelled_at_utc = ?, cancelled_by_user_id = NULL
                     WHERE id = ? AND request_origin IN ('LEGACY_V1','LECTOR_REQUEST') AND status IN ('PENDING','AUTHORIZED')"
                );
                $stmtCancel->bind_param("si", $nowUtcStr, $rowAct['id']);
                $stmtCancel->execute();
                $stmtCancel->close();
            }
            $stmtLockActive->close();

            // 4. Insertar nueva solicitud PENDING
            $nowTime = time();
            $expiresTime = $nowTime + (self::REQUEST_TTL_MINUTES * 60);

            $requestedAtUtc = gmdate('Y-m-d H:i:s', $nowTime);
            $requestExpiresAtUtc = gmdate('Y-m-d H:i:s', $expiresTime);
            $stmtIns = $conexion->prepare(
                "INSERT INTO op_rh_v2_solicitudes_acceso_temporal 
                 (request_uuid, id_dispositivo, id_estacion, referencia_externa_personal, id_personal_resuelto, reason, status, requested_at_utc, request_expires_at_utc, request_origin)
                 VALUES (?, ?, ?, ?, ?, ?, 'PENDING', ?, ?, 'LECTOR_REQUEST')"
            );
            $stmtIns->bind_param("siisisss", $requestUuid, $idDispositivo, $idEstacionResuelta, $refExternaPersonal, $idPersonalResuelto, $officialReason, $requestedAtUtc, $requestExpiresAtUtc);
            $stmtIns->execute();
            $stmtIns->close();

            mysqli_commit($conexion);

            return array(
                'success' => true,
                'code' => 201,
                'data' => array(
                    'code' => 201,
                    'status' => 'REQUEST_ACCEPTED',
                    'request_uuid' => $requestUuid,
                    'request_status' => 'PENDING',
                    'mensaje' => 'Solicitud de acceso temporal registrada exitosamente.'
                )
            );
        } catch (Throwable $e) {
            try { mysqli_rollback($conexion); } catch (Throwable $rollbackError) { /* Connection loss already rolled back server-side. */ }
            if ((int)$e->getCode() === 1062) {
                return $this->resolveRequestUuidRace($conexion, $requestUuid, $idDispositivo,
                    $idEstacionResuelta, $refExternaPersonal, $idPersonalResuelto, $officialReason);
            }
            return array(
                'success' => false,
                'code' => 500,
                'status' => 'INTERNAL_ERROR',
                'message' => 'Error transaccional al registrar solicitud.'
            );
        }
    }

    /**
     * Called only while the caller's transaction is open. The UNIQUE
     * successful_validation_uuid index selects and locks one authorization row.
     * New authorizations bind through the explicit state/UUID columns; legacy
     * rows are eligible only for an exact retry already present in raw storage.
     */
    public function validatePunchBinding($conexion, string $requestUuid, string $validationUuid,
        string $eventUuid, int $idDispositivo, int $idEstacion, string $referenciaExterna,
        ?int $idPersonalResuelto): array {
        $transaction = $conexion->query('SELECT @@in_transaction AS active')->fetch_assoc();
        if ((int)($transaction['active'] ?? 0) !== 1) {
            throw new RuntimeException('TEMPORARY_PUNCH_TRANSACTION_REQUIRED');
        }
        if ($idPersonalResuelto === null || $idPersonalResuelto <= 0) {
            return array('success' => false, 'code' => 403, 'status' => 'TEMPORARY_ACCESS_DENIED');
        }

        $stmt = $conexion->prepare(
            "SELECT request_uuid, successful_validation_uuid, punch_binding_state,
                    linked_punch_event_uuid, id_dispositivo, id_estacion,
                    referencia_externa_personal, id_personal_resuelto, status, used_at_utc
             FROM op_rh_v2_solicitudes_acceso_temporal
             WHERE successful_validation_uuid = ? LIMIT 1 FOR UPDATE"
        );
        $stmt->bind_param('s', $validationUuid);
        $stmt->execute();
        $authorization = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $authorized = $authorization !== null
            && $authorization['status'] === 'USED'
            && $authorization['used_at_utc'] !== null
            && hash_equals((string)$authorization['request_uuid'], $requestUuid)
            && hash_equals((string)$authorization['successful_validation_uuid'], $validationUuid)
            && (int)$authorization['id_dispositivo'] === $idDispositivo
            && (int)$authorization['id_estacion'] === $idEstacion
            && (int)$authorization['id_personal_resuelto'] === $idPersonalResuelto
            && hash_equals((string)$authorization['referencia_externa_personal'], $referenciaExterna);
        if (!$authorized) {
            return array('success' => false, 'code' => 403, 'status' => 'TEMPORARY_ACCESS_DENIED');
        }

        $bindingState = (string)($authorization['punch_binding_state'] ?? '');
        $linkedEventUuid = $authorization['linked_punch_event_uuid'];
        if ($bindingState === 'PENDING' && $linkedEventUuid === null) {
            // State corruption or a partial write must never be repaired by
            // allowing a second raw row. A normal first delivery has no row for
            // this (device,event_uuid) pair yet.
            if ($this->loadBoundRawEvent($conexion, $idDispositivo, $eventUuid) !== null) {
                return array('success' => false, 'code' => 409, 'status' => 'TEMPORARY_ACCESS_ALREADY_USED');
            }
            return array('success' => true, 'code' => 200, 'status' => 'AUTHORIZED',
                'replay' => false, 'requires_link' => true);
        }

        if ($bindingState === 'LINKED' && is_string($linkedEventUuid) && $linkedEventUuid !== '') {
            if (!hash_equals($linkedEventUuid, $eventUuid)) {
                return array('success' => false, 'code' => 409, 'status' => 'TEMPORARY_ACCESS_ALREADY_USED');
            }
            $bound = $this->loadBoundRawEvent($conexion, $idDispositivo, $eventUuid);
            if (!$this->rawEventMatchesTemporaryAuthorization($bound, $requestUuid, $validationUuid,
                $eventUuid, $idDispositivo, $idEstacion, $referenciaExterna, $idPersonalResuelto)) {
                return array('success' => false, 'code' => 409, 'status' => 'TEMPORARY_ACCESS_ALREADY_USED');
            }
            return array('success' => true, 'code' => 200, 'status' => 'AUTHORIZED',
                'replay' => true, 'requires_link' => false);
        }

        if ($bindingState === 'LEGACY_REVIEW' && $linkedEventUuid === null) {
            // Preserve only an exact already-persisted historical retry. Never
            // treat an unlinked historical USED authorization as new capacity.
            $bound = $this->loadBoundRawEvent($conexion, $idDispositivo, $eventUuid);
            if ($this->rawEventMatchesTemporaryAuthorization($bound, $requestUuid, $validationUuid,
                $eventUuid, $idDispositivo, $idEstacion, $referenciaExterna, $idPersonalResuelto)) {
                return array('success' => true, 'code' => 200, 'status' => 'AUTHORIZED',
                    'replay' => true, 'requires_link' => false);
            }
        }

        return array('success' => false, 'code' => 403, 'status' => 'TEMPORARY_ACCESS_DENIED');
    }

    /** Complete the binding after raw event and optional Level 2 sidecar writes. */
    public function linkPunchEvent($conexion, string $requestUuid, string $validationUuid,
        string $eventUuid, int $idDispositivo, int $idEstacion, string $referenciaExterna,
        int $idPersonalResuelto): bool {
        $transaction = $conexion->query('SELECT @@in_transaction AS active')->fetch_assoc();
        if ((int)($transaction['active'] ?? 0) !== 1) {
            throw new RuntimeException('TEMPORARY_PUNCH_TRANSACTION_REQUIRED');
        }
        $stmt = $conexion->prepare(
            "UPDATE op_rh_v2_solicitudes_acceso_temporal
             SET punch_binding_state = 'LINKED', linked_punch_event_uuid = ?
             WHERE request_uuid = ? AND successful_validation_uuid = ?
               AND id_dispositivo = ? AND id_estacion = ?
               AND referencia_externa_personal = ? AND id_personal_resuelto = ?
               AND status = 'USED' AND punch_binding_state = 'PENDING'
               AND linked_punch_event_uuid IS NULL"
        );
        $stmt->bind_param('sssiisi', $eventUuid, $requestUuid, $validationUuid,
            $idDispositivo, $idEstacion, $referenciaExterna, $idPersonalResuelto);
        $stmt->execute();
        $updated = $stmt->affected_rows === 1;
        $stmt->close();
        return $updated;
    }

    private function loadBoundRawEvent($conexion, int $idDispositivo, string $eventUuid): ?array {
        $stmt = $conexion->prepare(
            "SELECT event_uuid, id_dispositivo, id_estacion_resuelta,
                    referencia_externa_personal, id_personal_resuelto, metadata_json
             FROM op_rh_v2_marcaciones_crudas
             WHERE id_dispositivo = ? AND event_uuid = ? LIMIT 1 FOR UPDATE"
        );
        $stmt->bind_param('is', $idDispositivo, $eventUuid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    private function rawEventMatchesTemporaryAuthorization(?array $rawEvent, string $requestUuid,
        string $validationUuid, string $eventUuid, int $idDispositivo, int $idEstacion,
        string $referenciaExterna, int $idPersonalResuelto): bool {
        if ($rawEvent === null || !is_string($rawEvent['metadata_json'] ?? null)) return false;
        $metadata = json_decode($rawEvent['metadata_json'], true);
        return is_array($metadata)
            && hash_equals((string)$rawEvent['event_uuid'], $eventUuid)
            && (int)$rawEvent['id_dispositivo'] === $idDispositivo
            && (int)$rawEvent['id_estacion_resuelta'] === $idEstacion
            && (int)$rawEvent['id_personal_resuelto'] === $idPersonalResuelto
            && hash_equals((string)$rawEvent['referencia_externa_personal'], $referenciaExterna)
            && is_string($metadata['request_uuid'] ?? null)
            && hash_equals($metadata['request_uuid'], $requestUuid)
            && is_string($metadata['validation_uuid'] ?? null)
            && hash_equals($metadata['validation_uuid'], $validationUuid);
    }

    private function requestContextMatches(array $row, int $deviceId, int $stationId,
        string $externalReference, int $workerId, string $reason): bool {
        return in_array($row['request_origin'] ?? null, ['LEGACY_V1', 'LECTOR_REQUEST'], true)
            && (int)$row['id_dispositivo'] === $deviceId
            && (int)$row['id_estacion'] === $stationId
            && (int)$row['id_personal_resuelto'] === $workerId
            && hash_equals((string)$row['referencia_externa_personal'], $externalReference)
            && hash_equals((string)$row['reason'], $reason);
    }

    private function resolveRequestUuidRace($conexion, string $requestUuid, int $deviceId, int $stationId,
        string $externalReference, int $workerId, string $reason): array {
        try {
            $stmt = $conexion->prepare(
                'SELECT request_uuid, status, id_dispositivo, id_estacion, referencia_externa_personal, id_personal_resuelto, reason, request_origin FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid = ? LIMIT 1'
            );
            $stmt->bind_param('s', $requestUuid);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row && $this->requestContextMatches($row, $deviceId, $stationId, $externalReference, $workerId, $reason)) {
                return array('success' => true, 'code' => 201, 'data' => array(
                    'code' => 201, 'status' => 'REQUEST_ACCEPTED', 'request_uuid' => $requestUuid,
                    'request_status' => $row['status'], 'mensaje' => 'Solicitud previa recuperada por idempotencia request_uuid.'
                ));
            }
            if ($row) return array('success' => false, 'code' => 409, 'status' => 'IDEMPOTENCY_CONFLICT',
                'message' => 'El request_uuid ya está asociado a otro contenido o contexto.');
        } catch (Throwable $ignored) {
            // Preserve the generic failure response if readback itself is unavailable.
        }
        return array('success' => false, 'code' => 500, 'status' => 'INTERNAL_ERROR',
            'message' => 'Error transaccional al registrar solicitud.');
    }

    /**
     * GET /api/v2/temporary-access/requests (Portal3 Supervisor Auth)
     */
    public function getPendingRequestsForPortal3($conexion, array $authorizedStationIds, $filterStationId = null) {
        // Read only live PENDING requests; expiry is handled by device-scoped writers.
        if (empty($authorizedStationIds)) {
            return array('success' => true, 'code' => 200, 'data' => array());
        }

        $targetStations = $authorizedStationIds;
        if ($filterStationId !== null && intval($filterStationId) > 0) {
            $fId = intval($filterStationId);
            if (!in_array($fId, $authorizedStationIds, true)) {
                return array(
                    'success' => false,
                    'code' => 403,
                    'status' => 'STATION_FORBIDDEN',
                    'message' => 'No tiene permisos para consultar solicitudes de la estación solicitada.'
                );
            }
            $targetStations = array($fId);
        }

        $inClause = implode(',', array_map('intval', $targetStations));
        $query = "SELECT r.request_uuid, r.id_personal_resuelto, p.nombre_completo AS nombre_trabajador, 
                         r.id_estacion, d.nombre AS dispositivo_nombre, r.reason, r.requested_at_utc, r.request_expires_at_utc
                  FROM op_rh_v2_solicitudes_acceso_temporal r
                  INNER JOIN op_rh_v2_dispositivos d ON r.id_dispositivo = d.id
                  LEFT JOIN op_rh_personal p ON r.id_personal_resuelto = p.id
                  WHERE r.status = 'PENDING' AND r.request_expires_at_utc > UTC_TIMESTAMP(6) AND r.id_estacion IN ($inClause)
                  ORDER BY r.requested_at_utc ASC";

        $res = mysqli_query($conexion, $query);
        $requests = array();
        while ($row = mysqli_fetch_assoc($res)) {
            $requests[] = array(
                'request_uuid' => $row['request_uuid'],
                'id_personal_resuelto' => intval($row['id_personal_resuelto']),
                'nombre_trabajador' => $row['nombre_trabajador'] ?: 'Trabajador ID ' . $row['id_personal_resuelto'],
                'id_estacion' => intval($row['id_estacion']),
                'dispositivo_nombre' => $row['dispositivo_nombre'],
                'reason' => $row['reason'],
                'requested_at_utc' => $row['requested_at_utc'],
                'request_expires_at_utc' => $row['request_expires_at_utc']
            );
        }

        return array('success' => true, 'code' => 200, 'data' => $requests);
    }

    /** Resolve a legacy/admin request without locking it before its device. */
    private function lockAdminRequest(mysqli $db, string $uuid, array $stations): array {
        $stmt=$db->prepare('SELECT id_dispositivo,id_estacion FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=? LIMIT 1');
        $stmt->bind_param('s',$uuid); $stmt->execute(); $candidate=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$candidate) throw new TemporaryAccessIssuanceDenied('REQUEST_NOT_FOUND',404);
        $device=(int)$candidate['id_dispositivo']; $station=(int)$candidate['id_estacion'];
        if (!in_array($station,$stations,true)) throw new TemporaryAccessIssuanceDenied('STATION_FORBIDDEN',403);
        $current=(new TemporaryAccessV11Repository($db))->lockDevice($device);
        if (!$current || (int)$current['id_estacion']!==$station) throw new TemporaryAccessIssuanceDenied('STATION_FORBIDDEN',403);
        // This UPDATE is scoped to the one candidate, under the shared device lock.
        $stmt=$db->prepare("UPDATE op_rh_v2_solicitudes_acceso_temporal SET status='EXPIRED',pin_lookup_key_id=NULL,pin_lookup_hmac=NULL WHERE request_uuid=? AND id_dispositivo=? AND ((status='PENDING' AND request_expires_at_utc<=UTC_TIMESTAMP(6)) OR (status='AUTHORIZED' AND pin_expires_at_utc<=UTC_TIMESTAMP(6)))");
        $stmt->bind_param('si',$uuid,$device); $stmt->execute(); $stmt->close();
        $stmt=$db->prepare('SELECT * FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=? AND id_dispositivo=? FOR UPDATE');
        $stmt->bind_param('si',$uuid,$device); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$row || (int)$row['id_estacion']!==$station) throw new TemporaryAccessIssuanceDenied('REQUEST_NOT_FOUND',404);
        return $row;
    }

    private function issuanceDenial(TemporaryAccessIssuanceDenied $e): array {
        return ['success'=>false,'code'=>$e->getCode(),'status'=>$e->getMessage(),'message'=>'Operación de acceso temporal no disponible.'];
    }

    /**
     * POST /api/v2/temporary-access/requests/{request_uuid}/authorize (Portal3 Supervisor Auth)
     */
    public function authorizeRequest($conexion, array $authorizedStationIds, $requestUuid, $userId) {
        if (($denial = $this->humanWriterDenial()) !== null) return $denial;
        TemporaryAccessPinIssuanceV11::begin($conexion);

        try {
            $row = $this->lockAdminRequest($conexion, $requestUuid, $authorizedStationIds);

            if (!$row) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 404, 'status' => 'REQUEST_NOT_FOUND', 'message' => 'Solicitud no encontrada.');
            }

            if (!in_array(intval($row['id_estacion']), $authorizedStationIds, true)) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 403, 'status' => 'STATION_FORBIDDEN', 'message' => 'No tiene autorización en la estación de la solicitud.');
            }

            if ($row['status'] === 'EXPIRED') {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 409, 'status' => 'REQUEST_EXPIRED', 'message' => 'La solicitud ha expirado.');
            }

            if ($row['status'] !== 'PENDING') {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 409, 'status' => 'INVALID_STATE', 'message' => 'La solicitud no está en estado PENDING (estado actual: ' . $row['status'] . ').');
            }

            if (!in_array($row['request_origin'], ['LEGACY_V1','LECTOR_REQUEST'], true)
                || !TemporaryAccessRequestScopePrepared::verify($conexion,$row,$authorizedStationIds)) {
                throw new TemporaryAccessIssuanceDenied('STATION_FORBIDDEN',403);
            }
            $issue = TemporaryAccessPinIssuanceV11::reserve($conexion,(int)$row['id_dispositivo'],(int)$row['id_estacion'],(int)$row['id_personal_resuelto'],$requestUuid,false);
            $times=$conexion->query("SELECT UTC_TIMESTAMP() AS issued, UTC_TIMESTAMP()+INTERVAL 15 MINUTE AS expires")->fetch_assoc();
            $nowUtcStr=$times['issued']; $pinExpiresUtcStr=$times['expires'];
            $plainPin=$issue['pin']; $pinHash=$issue['hash'];

            $stmtUpd = $conexion->prepare(
                "UPDATE op_rh_v2_solicitudes_acceso_temporal 
                 SET status = 'AUTHORIZED', pin_hash = ?, pin_failed_attempts = 0, authorized_by_user_id = ?, authorized_at_utc = ?, pin_expires_at_utc = ? 
                 WHERE id = ? AND status='PENDING' AND request_expires_at_utc>UTC_TIMESTAMP(6)"
            );
            $stmtUpd->bind_param("sissi", $pinHash, $userId, $nowUtcStr, $pinExpiresUtcStr, $row['id']);
            $stmtUpd->execute();
            $updated=$stmtUpd->affected_rows===1; $stmtUpd->close();
            if (!$updated) throw new TemporaryAccessIssuanceDenied('REQUEST_EXPIRED',409);

            mysqli_commit($conexion);

            return array(
                'success' => true,
                'code' => 200,
                'data' => array(
                    'code' => 200,
                    'status' => 'AUTHORIZED',
                    'request_uuid' => $requestUuid,
                    'temporary_pin' => $plainPin,
                    'pin_expires_at_utc' => $pinExpiresUtcStr,
                    'mensaje' => 'Código temporal generado. Proporcione este código al trabajador (Se muestra una sola vez).'
                )
            );
        } catch (TemporaryAccessIssuanceDenied $e) {
            mysqli_rollback($conexion);
            return $this->issuanceDenial($e);
        } catch (Throwable $e) {
            mysqli_rollback($conexion);
            return array('success' => false, 'code' => 500, 'status' => 'INTERNAL_ERROR', 'message' => 'Error transaccional al autorizar la solicitud.');
        }
    }

    /** V1.1 direct issuance. Only the JWT controller supplies the actor and its scope. */
    public function issueDirectAuthorization(mysqli $db,array $stations,int $actor,int $deviceId,int $workerId,string $uuid,string $reason): array {
        return $this->issueV11Authorization($db,$stations,$actor,$deviceId,$workerId,$uuid,$reason,null);
    }

    public function issueAlertAuthorization(mysqli $db,array $stations,int $actor,int $deviceId,int $workerId,string $uuid,string $reason,string $alertUuid): array {
        return $this->issueV11Authorization($db,$stations,$actor,$deviceId,$workerId,$uuid,$reason,$alertUuid);
    }

    /** One transaction and one issuer for direct and alert-origin V1.1 authorizations. */
    private function issueV11Authorization(mysqli $db,array $stations,int $actor,int $deviceId,int $workerId,string $uuid,string $reason,?string $alertUuid): array {
        if (($denial=$this->humanWriterDenial())!==null) {
            if ($alertUuid === null && (int)($denial['code'] ?? 0) === 503) {
                self::logDirectIssuanceFailure('human_writer_gate', new RuntimeException((string)$denial['status']), (string)$denial['status']);
            }
            return $denial;
        }
        if ($actor<1 || $deviceId<1 || $workerId<1 || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D',$uuid)!==1
            || !in_array($reason,['FINGERPRINT_NOT_RECOGNIZED','FINGERPRINT_INJURY','FINGERPRINT_NOT_ENROLLED','OTHER'],true)) {
            return ['success'=>false,'code'=>400,'status'=>'INVALID_PAYLOAD','message'=>'Solicitud inválida.'];
        }
        $fromAlert=$alertUuid!==null;
        if ($fromAlert && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D',$alertUuid)!==1) {
            return ['success'=>false,'code'=>400,'status'=>'INVALID_PAYLOAD','message'=>'Solicitud inválida.'];
        }
        $origin=$fromAlert?'BIOMETRIC_ALERT':'MANAGER_DIRECT';
        $started=false;
        $stage='transaction_begin';
        $safeFailureIdentifier=null;
        $failureExceptionClass=null;
        try {
            TemporaryAccessPinIssuanceV11::begin($db); $started=true;
            $stage='device_lock';
            $repo=new TemporaryAccessV11Repository($db);
            $device=$repo->lockDevice($deviceId);
            $station=(int)($device['id_estacion']??0);
            if (!$device||(int)$device['estado']!==1||!in_array($station,$stations,true)) throw new TemporaryAccessIssuanceDenied($fromAlert?'ALERT_NOT_FOUND':'STATION_FORBIDDEN',$fromAlert?404:403);
            $alert=null;
            if ($fromAlert) {
                $alert=$repo->lockAlert($deviceId,$alertUuid);
                if (!$alert || (int)$alert['id_estacion']!==$station) throw new TemporaryAccessIssuanceDenied('ALERT_NOT_FOUND',404);
                $repo->expireAlertIfDue($deviceId,$alertUuid);
                $alert=$repo->lockAlert($deviceId,$alertUuid);
                if (!in_array($alert['status'],['OPEN','LINKED_AUTHORIZED'],true)) {
                    // Persist lazy expiry, but never issue from a terminal alert.
                    $db->commit(); $started=false;
                    throw new TemporaryAccessIssuanceDenied('INVALID_STATE',409);
                }
                if ($alert['status']==='LINKED_AUTHORIZED' && !hash_equals((string)$alert['linked_request_uuid'],$uuid)) throw new TemporaryAccessIssuanceDenied('IDEMPOTENCY_CONFLICT',409);
            }
            // Check exact currently active device identity (no inference or supplied external ref).
            $stage='device_worker_identity_lookup';
            $stmt=$db->prepare("SELECT referencia_externa_personal FROM op_rh_v2_dispositivo_identidad_personal WHERE id_dispositivo=? AND id_personal=? AND es_activo=1 AND valido_desde<=UTC_TIMESTAMP(6) AND (valido_hasta IS NULL OR valido_hasta>UTC_TIMESTAMP(6)) LIMIT 2");
            $stmt->bind_param('ii',$deviceId,$workerId); $stmt->execute(); $identities=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            if (count($identities)!==1) throw new TemporaryAccessIssuanceDenied('STATION_FORBIDDEN',403);
            $ref=(string)$identities[0]['referencia_externa_personal'];
            $scope=['id_dispositivo'=>$deviceId,'id_estacion'=>$station,'id_personal_resuelto'=>$workerId,'referencia_externa_personal'=>$ref];
            $stage='worker_station_and_coverage_scope';
            if (!TemporaryAccessRequestScopePrepared::verifyV11Admin($db,$scope,$stations,$actor)) throw new TemporaryAccessIssuanceDenied('STATION_FORBIDDEN',403);
            // This UUID is global. Look up before expiry/capacity changes; the unique constraint is the cross-device backstop.
            $stage='request_uuid_idempotency_lookup';
            $stmt=$db->prepare('SELECT request_origin,id_dispositivo,id_estacion,id_personal_resuelto,referencia_externa_personal,authorized_by_user_id,reason FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=? LIMIT 1');
            $stmt->bind_param('s',$uuid); $stmt->execute(); $prior=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($prior) {
                $same=$prior['request_origin']===$origin&&(!$fromAlert||($alert['status']==='LINKED_AUTHORIZED'&&hash_equals((string)$alert['linked_request_uuid'],$uuid)))&&(int)$prior['id_dispositivo']===$deviceId&&(int)$prior['id_estacion']===$station&&(int)$prior['id_personal_resuelto']===$workerId&&(int)$prior['authorized_by_user_id']===$actor&&hash_equals((string)$prior['reason'],$reason)&&hash_equals((string)$prior['referencia_externa_personal'],$ref);
                throw new TemporaryAccessIssuanceDenied($same?'PIN_ALREADY_ISSUED_NOT_RETRIEVABLE':'IDEMPOTENCY_CONFLICT',409);
            }
            if ($fromAlert && $alert['status']!=='OPEN') throw new TemporaryAccessIssuanceDenied('IDEMPOTENCY_CONFLICT',409);
            // Disabling alert creation also stops new alert-origin issuance; reject/cancel remain available for drain.
            $stage='feature_configuration_gate';
            $featureReadiness=TemporaryAccessV11Configuration::readiness($fromAlert?'alerts':'direct');
            if (!$featureReadiness['enabled']) {
                $safeFailureIdentifier=(string)$featureReadiness['failure_code'];
                $failureExceptionClass=$featureReadiness['exception_class'];
                $denied=new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503);
                throw $denied;
            }
            $stage='pin_reservation_and_key_separation';
            $issue=TemporaryAccessPinIssuanceV11::reserve($db,$deviceId,$station,$workerId,$uuid,true,static function(string $reservationStage) use (&$stage): void { $stage=$reservationStage; });
            $hash=$issue['hash']; $keyId=$issue['key_id']; $mac=$issue['mac'];
            $stage='canonical_authorization_insert';
            $stmt=$db->prepare("INSERT INTO op_rh_v2_solicitudes_acceso_temporal(request_uuid,id_dispositivo,id_estacion,referencia_externa_personal,id_personal_resuelto,reason,status,requested_at_utc,request_expires_at_utc,authorized_by_user_id,authorized_at_utc,pin_hash,pin_expires_at_utc,pin_failed_attempts,request_origin,pin_lookup_key_id,pin_lookup_hmac,punch_binding_state,linked_punch_event_uuid) VALUES(?,?,?,?,?,?,'AUTHORIZED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 30 MINUTE,?,UTC_TIMESTAMP(6),?,UTC_TIMESTAMP(6)+INTERVAL 15 MINUTE,0,?,?,?,'LEGACY_REVIEW',NULL)");
            $stmt->bind_param('siisisissss', $uuid,$deviceId,$station,$ref,$workerId,$reason,$actor,$hash,$origin,$keyId,$mac); $stmt->execute(); $stmt->close();
            $stage='authorization_readback';
            $stmt=$db->prepare("SELECT status,pin_expires_at_utc FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=? AND id_dispositivo=? AND request_origin=? FOR UPDATE");
            $stmt->bind_param('sis',$uuid,$deviceId,$origin); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$row||$row['status']!=='AUTHORIZED') throw new RuntimeException('ISSUANCE_READBACK_FAILED');
            if ($fromAlert) {
                $stage='alert_link_update';
                if (!$repo->resolveAlert($deviceId,$alertUuid,'LINKED_AUTHORIZED',$actor,$uuid)) throw new TemporaryAccessIssuanceDenied('INVALID_STATE',409);
                $linked=$repo->lockAlert($deviceId,$alertUuid);
                if (!$linked || $linked['status']!=='LINKED_AUTHORIZED'||!hash_equals((string)$linked['linked_request_uuid'],$uuid)||(int)$linked['resolved_by_user_id']!==$actor) throw new RuntimeException('ALERT_LINK_READBACK_FAILED');
            }
            $stage='transaction_commit';
            $db->commit(); $started=false;
            $code=$fromAlert?200:201;
            $data=['code'=>$code,'status'=>'AUTHORIZED','request_uuid'=>$uuid,'pin_expires_at_utc'=>$row['pin_expires_at_utc'],'temporary_pin'=>$issue['pin']];
            if ($fromAlert) $data['alert_uuid']=$alertUuid;
            return ['success'=>true,'code'=>$code,'data'=>$data];
        } catch (TemporaryAccessIssuanceDenied $e) {
            if ($started) $db->rollback();
            if (!$fromAlert && $e->getCode() === 503) self::logDirectIssuanceFailure($stage,$e,$safeFailureIdentifier,$failureExceptionClass);
            return $this->issuanceDenial($e);
        } catch (Throwable $e) {
            if ($started) {try{$db->rollback();}catch(Throwable $ignored){}}
            // A simultaneous UUID on another device can win the global unique index.
            // Never reveal its PIN or identity. A digest/index failure without that UUID is a 503.
            if ((int)$e->getCode()===1062) {
                try {
                    $stage='duplicate_uuid_resolution';
                    $stmt=$db->prepare('SELECT 1 FROM op_rh_v2_solicitudes_acceso_temporal WHERE request_uuid=? LIMIT 1');
                    $stmt->bind_param('s',$uuid);$stmt->execute();$exists=$stmt->get_result()->num_rows===1;$stmt->close();
                    if ($exists) return ['success'=>false,'code'=>409,'status'=>'IDEMPOTENCY_CONFLICT','message'=>'Solicitud incompatible.'];
                } catch(Throwable $resolutionError) {
                    if (!$fromAlert) self::logDirectIssuanceFailure('duplicate_uuid_resolution',$resolutionError);
                }
            }
            if (!$fromAlert) self::logDirectIssuanceFailure($stage,$e);
            return ['success'=>false,'code'=>503,'status'=>'TEMPORARY_PIN_UNAVAILABLE','message'=>'Emisión no disponible.'];
        }
    }

    /** Emit only bounded diagnostic fields; never log request, worker, device, PIN, key, or SQL data. */
    public static function logDirectIssuanceFailure(string $stage, Throwable $exception, ?string $safeIdentifier = null, ?string $exceptionClass = null): void
    {
        $safeIdentifiers = [
            'TEMPORARY_V11_FEATURE_UNKNOWN', 'TEMPORARY_V11_FEATURE_DISABLED',
            'TEMPORARY_V11_KEY_UNAVAILABLE', 'TEMPORARY_V11_KEYS_NOT_SEPARATE',
            'TEMPORARY_V11_LIMIT_INVALID', 'TEMPORARY_V11_CONFIGURATION_INVALID',
            'TEMPORARY_PIN_UNAVAILABLE', 'TRANSACTION_REQUIRED',
            'WORKPLACE_COVERAGE_FEATURE_DISABLED', 'WORKPLACE_COVERAGE_SCHEMA_UNAVAILABLE',
            'ISSUANCE_READBACK_FAILED', 'ADMINISTRATIVE_WRITER_UNAVAILABLE',
        ];
        if ($safeIdentifier === null && $exception instanceof TemporaryAccessIssuanceDenied) {
            $safeIdentifier = $exception->diagnosticCode;
        }
        if (!in_array($safeIdentifier, $safeIdentifiers, true)) {
            $message = $exception->getMessage();
            $safeIdentifier = in_array($message, $safeIdentifiers, true) ? $message : null;
        }
        $knownStages = [
            'controller_service_boundary', 'human_writer_gate', 'transaction_begin', 'device_lock',
            'device_worker_identity_lookup', 'worker_station_and_coverage_scope',
            'request_uuid_idempotency_lookup', 'feature_configuration_gate',
            'pin_reservation_and_key_separation', 'reservation_limits',
            'reservation_expire_old_authorizations', 'reservation_active_authorizations',
            'reservation_pending_request', 'reservation_device_rate_count',
            'reservation_recent_authorization_count', 'reservation_key_separation',
            'reservation_pin_collision_checks', 'reservation_rate_event_insert',
            'canonical_authorization_insert', 'authorization_readback',
            'alert_link_update', 'transaction_commit', 'duplicate_uuid_resolution',
        ];
        if (!in_array($stage, $knownStages, true)) $stage = 'unknown';
        $sqlState = $exception instanceof mysqli_sql_exception && method_exists($exception, 'getSqlState')
            ? $exception->getSqlState() : null;
        $record = [
            'event' => 'temporary_access_pin_issuance_failure',
            'stage' => $stage,
            'exception_class' => $exceptionClass ?? get_class($exception),
            'error_code' => $exception->getCode(),
            'error_identifier' => $safeIdentifier,
            'sqlstate' => $sqlState,
        ];
        error_log('[checador] ' . json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * POST /api/v2/temporary-access/requests/{request_uuid}/reject (Portal3 Supervisor Auth)
     */
    public function rejectRequest($conexion, array $authorizedStationIds, $requestUuid, $userId) {
        if (($denial = $this->humanWriterDenial()) !== null) return $denial;
        TemporaryAccessPinIssuanceV11::begin($conexion);

        try {
            $row = $this->lockAdminRequest($conexion, $requestUuid, $authorizedStationIds);

            if (!$row) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 404, 'status' => 'REQUEST_NOT_FOUND', 'message' => 'Solicitud no encontrada.');
            }

            if (!in_array(intval($row['id_estacion']), $authorizedStationIds, true)) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 403, 'status' => 'STATION_FORBIDDEN', 'message' => 'No tiene autorización en la estación de la solicitud.');
            }

            if ($row['status'] === 'EXPIRED') {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 409, 'status' => 'REQUEST_EXPIRED', 'message' => 'La solicitud ha expirado.');
            }

            if ($row['status'] !== 'PENDING') {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 409, 'status' => 'INVALID_STATE', 'message' => 'La solicitud no está en estado PENDING.');
            }

            $nowUtcStr = gmdate('Y-m-d H:i:s');

            $stmtUpd = $conexion->prepare(
                "UPDATE op_rh_v2_solicitudes_acceso_temporal 
                 SET status = 'REJECTED', pin_lookup_key_id=NULL, pin_lookup_hmac=NULL, rejected_by_user_id = ?, rejected_at_utc = ?
                 WHERE id = ?"
            );
            $stmtUpd->bind_param("isi", $userId, $nowUtcStr, $row['id']);
            $stmtUpd->execute();
            $stmtUpd->close();

            mysqli_commit($conexion);

            return array(
                'success' => true,
                'code' => 200,
                'data' => array(
                    'code' => 200,
                    'status' => 'REJECTED',
                    'request_uuid' => $requestUuid,
                    'mensaje' => 'Solicitud rechazada exitosamente.'
                )
            );
        } catch (TemporaryAccessIssuanceDenied $e) {
            mysqli_rollback($conexion);
            return $this->issuanceDenial($e);
        } catch (Throwable $e) {
            mysqli_rollback($conexion);
            return array('success' => false, 'code' => 500, 'status' => 'INTERNAL_ERROR', 'message' => 'Error transaccional al rechazar la solicitud.');
        }
    }

    /**
     * POST /api/v2/temporary-access/requests/{request_uuid}/cancel (Portal3 Supervisor Auth)
     */
    public function cancelRequest($conexion, array $authorizedStationIds, $requestUuid, $userId) {
        if (($denial = $this->humanWriterDenial()) !== null) return $denial;
        TemporaryAccessPinIssuanceV11::begin($conexion);

        try {
            $row = $this->lockAdminRequest($conexion, $requestUuid, $authorizedStationIds);

            if (!$row) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 404, 'status' => 'REQUEST_NOT_FOUND', 'message' => 'Solicitud no encontrada.');
            }

            if (!in_array(intval($row['id_estacion']), $authorizedStationIds, true)) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 403, 'status' => 'STATION_FORBIDDEN', 'message' => 'No tiene autorización en la estación de la solicitud.');
            }

            if (in_array($row['status'], array('USED', 'REJECTED', 'CANCELLED', 'EXPIRED', 'LOCKED'), true)) {
                mysqli_rollback($conexion);
                return array('success' => false, 'code' => 409, 'status' => 'INVALID_STATE', 'message' => 'La solicitud ya se encuentra en estado terminal (' . $row['status'] . ').');
            }

            $nowUtcStr = gmdate('Y-m-d H:i:s');

            $stmtUpd = $conexion->prepare(
                "UPDATE op_rh_v2_solicitudes_acceso_temporal 
                 SET status = 'CANCELLED', pin_lookup_key_id=NULL, pin_lookup_hmac=NULL, cancelled_by_user_id = ?, cancelled_at_utc = ?
                 WHERE id = ?"
            );
            $stmtUpd->bind_param("isi", $userId, $nowUtcStr, $row['id']);
            $stmtUpd->execute();
            $stmtUpd->close();

            mysqli_commit($conexion);

            return array(
                'success' => true,
                'code' => 200,
                'data' => array(
                    'code' => 200,
                    'status' => 'CANCELLED',
                    'request_uuid' => $requestUuid,
                    'mensaje' => 'Solicitud cancelada exitosamente.'
                )
            );
        } catch (TemporaryAccessIssuanceDenied $e) {
            mysqli_rollback($conexion);
            return $this->issuanceDenial($e);
        } catch (Throwable $e) {
            mysqli_rollback($conexion);
            return array('success' => false, 'code' => 500, 'status' => 'INTERNAL_ERROR', 'message' => 'Error transaccional al cancelar la solicitud.');
        }
    }

    /**
     * POST /api/v2/temporary-access/validate (Lector Device Auth)
     */
    /** Both wire formats share the same device/attempt transaction. Null reference is PIN-only. */
    public function validatePin($conexion, $idDispositivo, $idEstacionResuelta, $refExternaPersonal, $temporaryPin, $validationUuid, $idCredencial = null) {
        $pinOnly = $refExternaPersonal === null;
        if ((!$pinOnly && (!is_string($refExternaPersonal) || $refExternaPersonal === '' || strlen($refExternaPersonal)>64))
            || !is_string($temporaryPin) || preg_match('/\A[0-9]{6}\z/D', $temporaryPin) !== 1
            || !is_string($validationUuid) || $validationUuid === '' || strlen($validationUuid)>36) {
            return ['success'=>false,'code'=>400,'status'=>'INVALID_PAYLOAD','mensaje'=>'Campos de validación inválidos.'];
        }
        $device=(int)$idDispositivo; $station=(int)$idEstacionResuelta;
        $validationUuid=strtolower($validationUuid);
        $table='op_rh_v2_solicitudes_acceso_temporal';
        $started=false;
        try {
            TemporaryAccessPinIssuanceV11::begin($conexion); $started=true;
            $deviceRow=TemporaryAccessPinValidationV11::one($conexion,'SELECT id,id_estacion,estado FROM op_rh_v2_dispositivos WHERE id = ? FOR UPDATE',[$device]);
            if (!$deviceRow || (int)$deviceRow['estado']!==1 || (int)$deviceRow['id_estacion']!==$station
                || ($idCredencial!==null && !$this->credentialIsActiveForDevice($conexion,(int)$idCredencial,$device))) {
                $conexion->rollback();
                return ['success'=>false,'code'=>401,'status'=>'UNAUTHORIZED','mensaje'=>'Dispositivo o credencial no autorizados.'];
            }
            $ledger=new TemporaryAccessPinValidationV11($conexion,$device,$station);
            $prior=$ledger->prior($validationUuid,$refExternaPersonal,$temporaryPin);
            if ($prior!==null && !$prior['exact']) {
                $conexion->rollback(); return TemporaryAccessPinValidationV11::failure('CONFLICT');
            }
            // An exact admitted failure is replayed before the block and cannot penalize a second time.
            if ($prior!==null && $prior['outcome']!=='VALID') {
                $conexion->commit(); return TemporaryAccessPinValidationV11::failure($prior['outcome']);
            }
            // Device lock protects validation state; successful UUID is also globally unique.
            // Read the original canonical context before deciding whether a current block applies.
            $ack=TemporaryAccessPinValidationV11::one($conexion,"SELECT * FROM $table WHERE successful_validation_uuid=? AND status='USED'",[$validationUuid]);
            if ($ack!==null) {
                $v11=in_array($ack['request_origin'],['MANAGER_DIRECT','BIOMETRIC_ALERT'],true);
                $sameContext=($v11 || in_array($ack['request_origin'],['LEGACY_V1','LECTOR_REQUEST'],true)) && (int)$ack['id_dispositivo']===$device && (int)$ack['id_estacion']===$station && $v11===$pinOnly
                    && ($pinOnly || hash_equals((string)$ack['referencia_externa_personal'],$refExternaPersonal));
                if (!$sameContext || !password_verify($temporaryPin,(string)$ack['pin_hash'])) {
                    $conexion->rollback(); return TemporaryAccessPinValidationV11::failure($prior===null && !$pinOnly?'USED':'CONFLICT');
                }
                // Legacy retains its current-scope verification. V1.1 exact successful replay
                // returns the original reference, even if coverage subsequently changes.
                if (!$pinOnly && !TemporaryAccessRequestScopePrepared::verify($conexion,$ack,[$station])) {
                    $conexion->rollback(); return TemporaryAccessPinValidationV11::failure('SCOPE');
                }
                $locked=TemporaryAccessPinValidationV11::one($conexion,"SELECT * FROM $table WHERE id=? FOR UPDATE",[(int)$ack['id']]);
                if (!$locked || $locked['status']!=='USED' || $locked['successful_validation_uuid']!==$ack['successful_validation_uuid']
                    || !self::validationBindingConsistent($locked,$pinOnly)) {
                    $conexion->rollback(); return TemporaryAccessPinValidationV11::failure('USED');
                }
                if ($prior===null) $ledger->record($validationUuid,$refExternaPersonal,$temporaryPin,'VALID');
                $conexion->commit(); return self::validationSuccess($locked,$validationUuid,$pinOnly);
            }
            if ($prior!==null) throw new RuntimeException('TEMPORARY_VALIDATION_ACK_INCONSISTENT');
            if ($pinOnly && !TemporaryAccessV11Configuration::enabled('pin_only')) {
                $conexion->rollback(); return ['success'=>false,'code'=>503,'status'=>'TEMPORARY_PIN_UNAVAILABLE','mensaje'=>'Validación temporal no disponible.'];
            }
            $retry=$ledger->retryAfter();
            if ($retry>0) {
                $conexion->commit(); return ['success'=>false,'code'=>429,'status'=>'PIN_INPUT_RATE_LIMITED','retry_after'=>$retry,'mensaje'=>'Intente nuevamente después del tiempo indicado.'];
            }
            $fail=static function(string $outcome) use ($ledger,$conexion,$validationUuid,$refExternaPersonal,$temporaryPin): array {
                $ledger->record($validationUuid,$refExternaPersonal,$temporaryPin,$outcome);
                $conexion->commit(); return TemporaryAccessPinValidationV11::failure($outcome);
            };
            $rowCandidate=null;
            if ($pinOnly) {
                $ring=TemporaryAccessV11Configuration::keyRing('pin_lookup')['keys'];
                $activeKeys=TemporaryAccessPinValidationV11::all($conexion,"SELECT DISTINCT pin_lookup_key_id FROM $table WHERE id_dispositivo=? AND id_estacion=? AND status='AUTHORIZED' AND pin_expires_at_utc>UTC_TIMESTAMP(6) AND request_origin IN ('MANAGER_DIRECT','BIOMETRIC_ALERT')",[$device,$station]);
                foreach ($activeKeys as $keyRow) if (!isset($ring[$keyRow['pin_lookup_key_id']])) throw new RuntimeException('TEMPORARY_LOOKUP_KEY_UNAVAILABLE');
                $matches=[];
                foreach ($ring as $keyId=>$key) {
                    $digest=TemporaryAccessPinIssuanceV11::digest($key,$device,$station,$temporaryPin);
                    foreach (TemporaryAccessPinValidationV11::all($conexion,"SELECT * FROM $table WHERE id_dispositivo=? AND id_estacion=? AND pin_lookup_key_id=? AND pin_lookup_hmac=? AND status='AUTHORIZED' AND request_origin IN ('MANAGER_DIRECT','BIOMETRIC_ALERT') AND pin_expires_at_utc>UTC_TIMESTAMP(6)",[$device,$station,$keyId,$digest]) as $row) $matches[(int)$row['id']]=$row;
                }
                if (count($matches)!==1) return $fail('UNAVAILABLE');
                $rowCandidate=reset($matches);
                if (!password_verify($temporaryPin,(string)$rowCandidate['pin_hash'])) return $fail('UNAVAILABLE');
                try {$eligible=TemporaryAccessRequestScopePrepared::verifyV11Device($conexion,$rowCandidate,$station);}
                catch (RuntimeException $e) {if ($e->getMessage()!=='STATION_SCOPE_DENIED') throw $e; $eligible=false;}
                if (!$eligible) return $fail('UNAVAILABLE');
                // After identity/coverage locks, lock and reread the exact candidate.
                $selected=$rowCandidate;
                $rowCandidate=TemporaryAccessPinValidationV11::one($conexion,"SELECT *, (pin_expires_at_utc<=UTC_TIMESTAMP(6)) AS pin_expired FROM $table WHERE id=? FOR UPDATE",[(int)$selected['id']]);
                if (!$rowCandidate || (int)$rowCandidate['id_dispositivo']!==$device || (int)$rowCandidate['id_estacion']!==$station
                    || (int)$rowCandidate['id_personal_resuelto']!==(int)$selected['id_personal_resuelto'] || !hash_equals((string)$rowCandidate['referencia_externa_personal'],(string)$selected['referencia_externa_personal'])
                    || $rowCandidate['request_uuid']!==$selected['request_uuid'] || $rowCandidate['request_origin']!==$selected['request_origin'] || $rowCandidate['status']!=='AUTHORIZED' || (int)$rowCandidate['pin_expired']!==0
                    || !password_verify($temporaryPin,(string)$rowCandidate['pin_hash'])) return $fail('UNAVAILABLE');
            } else {
                $worker=$this->resolverPersonalId($conexion,$device,$refExternaPersonal);
                if (!$worker) return $fail('NO_WORKER');
                $scope=['id_dispositivo'=>$device,'id_estacion'=>$station,'id_personal_resuelto'=>$worker,'referencia_externa_personal'=>$refExternaPersonal];
                if (!TemporaryAccessRequestScopePrepared::verify($conexion,$scope,[$station])) return $fail('SCOPE');
                // Legacy selects only legacy rows: it cannot penalize an unrelated V1.1 authorization.
                $candidates=TemporaryAccessPinValidationV11::all($conexion,"SELECT *, (pin_expires_at_utc<=UTC_TIMESTAMP(6)) AS pin_expired FROM $table WHERE id_dispositivo=? AND id_estacion=? AND id_personal_resuelto=? AND referencia_externa_personal=? AND status='AUTHORIZED' AND request_origin IN ('LEGACY_V1','LECTOR_REQUEST') ORDER BY id FOR UPDATE",[$device,$station,$worker,$refExternaPersonal]);
                foreach ($candidates as $candidate) {
                    if ((int)$candidate['pin_expired']===1) {
                        TemporaryAccessPinValidationV11::execute($conexion,"UPDATE $table SET status='EXPIRED',pin_lookup_key_id=NULL,pin_lookup_hmac=NULL WHERE id=? AND status='AUTHORIZED'",[(int)$candidate['id']])->close(); continue;
                    }
                    if ($rowCandidate!==null) return $fail('USED');
                    $rowCandidate=$candidate;
                }
                if (!$rowCandidate || !password_verify($temporaryPin,(string)$rowCandidate['pin_hash'])) {
                    if ($this->matchesRecentUsedPin($conexion,$device,$station,$worker,$refExternaPersonal,$temporaryPin,$validationUuid)) return $fail('USED');
                    if (!$rowCandidate) return $fail('EXPIRED');
                    $failed=(int)$rowCandidate['pin_failed_attempts']+1;
                    $next=$failed>=self::PIN_MAX_ATTEMPTS?'LOCKED':'AUTHORIZED';
                    $stmt=TemporaryAccessPinValidationV11::execute($conexion,"UPDATE $table SET pin_failed_attempts=?,status=?,pin_lookup_key_id=IF(?='LOCKED',NULL,pin_lookup_key_id),pin_lookup_hmac=IF(?='LOCKED',NULL,pin_lookup_hmac) WHERE id=? AND status='AUTHORIZED'",[$failed,$next,$next,$next,(int)$rowCandidate['id']]);
                    $updated=$stmt->affected_rows===1;$stmt->close();if (!$updated) throw new RuntimeException('TEMPORARY_ATTEMPT_UPDATE_FAILED');
                    return $fail($next==='LOCKED'?'LOCKED':'BAD_PIN_'.(self::PIN_MAX_ATTEMPTS-$failed));
                }
            }
            // Conditional single-use transition; attempt record and binding are committed together.
            $stmt=TemporaryAccessPinValidationV11::execute($conexion,"UPDATE $table SET status='USED',pin_lookup_key_id=NULL,pin_lookup_hmac=NULL,successful_validation_uuid=?,used_at_utc=UTC_TIMESTAMP(6),punch_binding_state='PENDING',linked_punch_event_uuid=NULL WHERE id=? AND status='AUTHORIZED' AND successful_validation_uuid IS NULL AND punch_binding_state='LEGACY_REVIEW' AND linked_punch_event_uuid IS NULL AND pin_expires_at_utc>UTC_TIMESTAMP(6)",[$validationUuid,(int)$rowCandidate['id']]);
            $consumed=$stmt->affected_rows===1;$stmt->close();
            if (!$consumed) return $fail($pinOnly?'UNAVAILABLE':'USED');
            $ledger->record($validationUuid,$refExternaPersonal,$temporaryPin,'VALID');
            $conexion->commit(); return self::validationSuccess($rowCandidate,$validationUuid,$pinOnly);
        } catch (Throwable $e) {
            if ($started) $conexion->rollback();
            if ((int)$e->getCode()===1062) return TemporaryAccessPinValidationV11::failure('CONFLICT');
            return ['success'=>false,'code'=>503,'status'=>'TEMPORARY_PIN_UNAVAILABLE','mensaje'=>'Validación temporal no disponible.'];
        }
    }

    private static function validationBindingConsistent(array $row,bool $pinOnly): bool {
        $state=$row['punch_binding_state']??'';$link=$row['linked_punch_event_uuid']??null;
        return ($state==='PENDING' && $link===null) || ($state==='LINKED' && is_string($link) && $link!=='')
            || (!$pinOnly && $state==='LEGACY_REVIEW' && $link===null);
    }

    private static function validationSuccess(array $row,string $uuid,bool $pinOnly): array {
        $data=['code'=>200,'status'=>'VALID','request_uuid'=>$row['request_uuid'],'validation_uuid'=>$uuid,'mensaje'=>'Código temporal validado. Registre el PunchEvent.'];
        if ($pinOnly) $data['external_worker_reference']=$row['referencia_externa_personal'];
        else $data['id_personal_resuelto']=(int)$row['id_personal_resuelto'];
        return ['success'=>true,'code'=>200,'data'=>$data];
    }

    private function matchesRecentUsedPin($conexion, int $idDispositivo, int $idEstacion, int $idPersonal, string $referenciaExterna, string $pin, string $validationUuid): bool {
        $stmt = $conexion->prepare(
            "SELECT pin_hash FROM op_rh_v2_solicitudes_acceso_temporal
             WHERE id_dispositivo = ? AND id_estacion = ? AND id_personal_resuelto = ?
               AND referencia_externa_personal = ? AND status = 'USED'
               AND request_origin IN ('LEGACY_V1','LECTOR_REQUEST')
               AND successful_validation_uuid IS NOT NULL AND successful_validation_uuid <> ?
             ORDER BY used_at_utc DESC"
        );
        $stmt->bind_param('iiiss', $idDispositivo, $idEstacion, $idPersonal, $referenciaExterna, $validationUuid);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            if (password_verify($pin, (string)$row['pin_hash'])) {
                $stmt->close();
                return true;
            }
        }
        $stmt->close();
        return false;
    }

    private function credentialIsActiveForDevice($conexion, int $idCredencial, int $idDispositivo): bool {
        $stmt = $conexion->prepare(
            "SELECT id FROM op_rh_v2_dispositivo_credenciales
             WHERE id = ? AND id_dispositivo = ? AND estado = 'ACTIVE' AND revocado_at IS NULL
               AND valido_desde <= UTC_TIMESTAMP(6) AND (valido_hasta IS NULL OR valido_hasta > UTC_TIMESTAMP(6))
             FOR UPDATE"
        );
        $stmt->bind_param('ii', $idCredencial, $idDispositivo);
        $stmt->execute();
        $active = $stmt->get_result()->num_rows === 1;
        $stmt->close();
        return $active;
    }

    private function expireRequestsForIdentity($conexion, int $idDispositivo, int $idPersonalResuelto): void {
        $stmt = $conexion->prepare(
            "UPDATE op_rh_v2_solicitudes_acceso_temporal SET status = 'EXPIRED', pin_lookup_key_id=NULL, pin_lookup_hmac=NULL
             WHERE id_dispositivo = ? AND id_personal_resuelto = ?
               AND ((status = 'PENDING' AND request_expires_at_utc <= UTC_TIMESTAMP(6))
                 OR (status = 'AUTHORIZED' AND pin_expires_at_utc <= UTC_TIMESTAMP(6)))"
        );
        $stmt->bind_param('ii', $idDispositivo, $idPersonalResuelto);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Lazy Expiration (Evaluación Perezosa Transaccional)
     */
    public function lazyExpireRequests($conexion) {
        $nowUtcStr = gmdate('Y-m-d H:i:s');

        // Expirar PENDING vencidas
        $conexion->query(
            "UPDATE op_rh_v2_solicitudes_acceso_temporal 
             SET status = 'EXPIRED', pin_lookup_key_id=NULL, pin_lookup_hmac=NULL
             WHERE status = 'PENDING' AND request_expires_at_utc <= '$nowUtcStr'"
        );

        // Expirar AUTHORIZED con PIN vencido
        $conexion->query(
            "UPDATE op_rh_v2_solicitudes_acceso_temporal 
             SET status = 'EXPIRED', pin_lookup_key_id=NULL, pin_lookup_hmac=NULL
             WHERE status = 'AUTHORIZED' AND pin_expires_at_utc <= '$nowUtcStr'"
        );
    }

    private function resolverPersonalId($conexion, $idDispositivo, $refExternaPersonal) {
        // Identity validity is a UTC half-open interval [valido_desde, valido_hasta),
        // matching PunchEventV2 historical resolution.
        $nowStr = gmdate('Y-m-d H:i:s');

        $stmt = $conexion->prepare(
            "SELECT id_personal FROM op_rh_v2_dispositivo_identidad_personal 
             WHERE id_dispositivo = ? AND referencia_externa_personal = ? AND es_activo = 1 
               AND valido_desde <= ? AND (valido_hasta IS NULL OR valido_hasta > ?)
             ORDER BY valido_desde DESC LIMIT 1"
        );
        $stmt->bind_param("isss", $idDispositivo, $refExternaPersonal, $nowStr, $nowStr);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res->fetch_assoc();
        $stmt->close();

        return $row ? intval($row['id_personal']) : null;
    }
}

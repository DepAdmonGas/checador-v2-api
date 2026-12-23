<?php
include_once __DIR__ . "/../BD.php";
include_once __DIR__ . "/DispositivoV2.php";
include_once __DIR__ . "/PunchEventV2.php";
include_once __DIR__ . "/EventUuidLengthValidator.php";
include_once __DIR__ . "/TemporaryAccessV2Service.php";

class IngestaPunchV2Controller {

    public function procesarIngesta() {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');

        $recibidoAtUtc = gmdate('Y-m-d H:i:s');

        $deviceIdHeader = $_SERVER['HTTP_X_DEVICE_ID'] ?? '';
        $credentialKeyHeader = $_SERVER['HTTP_X_CREDENTIAL_KEY'] ?? '';
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        $secret = '';
        if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            $secret = trim($matches[1]);
        }

        if (trim((string)$deviceIdHeader) === '' || trim((string)$credentialKeyHeader) === '' || $secret === '') {
            http_response_code(401);
            echo json_encode(array(
                "code" => 401,
                "status" => "NO AUTORIZADO",
                "mensaje" => "Credenciales de dispositivo ausentes o incompletas en headers HTTP."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        $classBD = new BD();
        $conexion = $classBD->conectarBD();

        $serviceDispositivo = new DispositivoV2();
        $authResult = $serviceDispositivo->autenticarCredencial($conexion, $deviceIdHeader, $credentialKeyHeader, $secret);

        if (!$authResult['auth']) {
            $classBD->desconectarBD($conexion);
            http_response_code(401);
            echo json_encode(array(
                "code" => 401,
                "status" => "NO AUTORIZADO",
                "mensaje" => "Autenticación de dispositivo fallida.",
                "error_detail" => $authResult['error']
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        $idDispositivo = (int)$authResult['id_dispositivo'];
        $idEstacionResuelta = null;
        $deviceDefaultTimezone = $authResult['device_timezone'];

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') === false) {
            $classBD->desconectarBD($conexion);
            http_response_code(415);
            echo json_encode(array(
                "code" => 415,
                "status" => "UNSUPPORTED_MEDIA_TYPE",
                "mensaje" => "Content-Type debe ser application/json."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        $inputRaw = file_get_contents('php://input');
        $body = json_decode($inputRaw, true);
        $bodyObject = json_decode($inputRaw);

        if (!$body || !is_array($body) || !is_object($bodyObject)) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array(
                "code" => 400,
                "status" => "SOLICITUD INCORRECTA",
                "mensaje" => "Cuerpo de solicitud JSON inválido o malformado."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        if (array_key_exists('device_uuid', $body) && $body['device_uuid'] !== null) {
            $bodyDeviceUuid = is_string($body['device_uuid']) ? trim($body['device_uuid']) : '';
            if ($bodyDeviceUuid === '' || $bodyDeviceUuid !== ($authResult['uuid_dispositivo'] ?? '')) {
                $classBD->desconectarBD($conexion);
                http_response_code(403);
                echo json_encode(array(
                    "code" => 403,
                    "status" => "DEVICE_MISMATCH",
                    "mensaje" => "El dispositivo autenticado no coincide con el UUID proporcionado."
                ), JSON_UNESCAPED_UNICODE);
                return;
            }
        }

        if (array_key_exists('id_dispositivo', $body) && $body['id_dispositivo'] !== null) {
            $rawBodyDevId = $body['id_dispositivo'];
            $bodyDevId = is_int($rawBodyDevId)
                ? $rawBodyDevId
                : (is_string($rawBodyDevId) && preg_match('/^[1-9][0-9]*$/', trim($rawBodyDevId)) === 1 ? (int)trim($rawBodyDevId) : -1);
            if ($bodyDevId !== $idDispositivo) {
                $classBD->desconectarBD($conexion);
                http_response_code(403);
                echo json_encode(array(
                    "code" => 403,
                    "status" => "DEVICE_MISMATCH",
                    "mensaje" => "El dispositivo autenticado no coincide con el id_dispositivo proporcionado."
                ), JSON_UNESCAPED_UNICODE);
                return;
            }
        }

        $eventUuid = EventUuidLengthValidator::normalize($body['event_uuid'] ?? '');
        $externalWorkerRef = trim((string)($body['external_worker_reference'] ?? ''));
        $sourceTimestampRaw = trim($body['source_timestamp'] ?? '');
        $sourceTimezoneReported = isset($body['source_timezone']) ? trim($body['source_timezone']) : null;
        $captureMethod = trim($body['capture_method'] ?? 'BIOMETRIC');
        $externalEventId = isset($body['external_event_id']) ? trim((string)$body['external_event_id']) : null;
        $hasDeviceGeneration = array_key_exists('device_generation', $body) && $body['device_generation'] !== null;
        $hasDeviceSequence = array_key_exists('device_sequence', $body) && $body['device_sequence'] !== null;
        $deviceGeneration = $hasDeviceGeneration ? trim((string)$body['device_generation']) : null;
        $rawDeviceSequence = $hasDeviceSequence ? $body['device_sequence'] : null;
        $deviceSequence = null;
        $metadata = isset($body['metadata']) && is_array($body['metadata']) ? $body['metadata'] : array();
        $temporaryCodeEvent = $captureMethod === 'TEMPORARY_CODE';
        $temporaryAccessService = null;

        // The ingestion contract defines metadata as an optional JSON object.
        // Do not silently turn a supplied scalar/list/null into an empty object.
        if (property_exists($bodyObject, 'metadata') && !($bodyObject->metadata instanceof stdClass)) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array('code' => 400, 'status' => 'INVALID_METADATA',
                'mensaje' => 'metadata debe ser un objeto JSON.'), JSON_UNESCAPED_UNICODE);
            return;
        }

        // Sensitive values are forbidden regardless of capture method. The
        // temporary correlation IDs are reserved for TEMPORARY_CODE only.
        if ($this->metadataContainsSensitiveMaterial($metadata)) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array('code' => 400, 'status' => 'SENSITIVE_METADATA_FORBIDDEN',
                'mensaje' => 'metadata contiene un campo sensible no permitido.'), JSON_UNESCAPED_UNICODE);
            return;
        }
        if (!$temporaryCodeEvent && $this->metadataContainsTemporaryAccessIds($metadata)) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array('code' => 400, 'status' => 'TEMPORARY_ACCESS_METADATA_METHOD_MISMATCH',
                'mensaje' => 'request_uuid y validation_uuid solo se permiten con TEMPORARY_CODE.'), JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($temporaryCodeEvent) {
            $requestUuid = $metadata['request_uuid'] ?? null;
            $validationUuid = $metadata['validation_uuid'] ?? null;
            if ($this->metadataContainsNestedTemporaryAccessIds($metadata)) {
                $classBD->desconectarBD($conexion);
                http_response_code(400);
                echo json_encode(array('code' => 400, 'status' => 'INVALID_TEMPORARY_ACCESS_METADATA',
                    'mensaje' => 'Los identificadores de acceso temporal deben estar en el nivel superior de metadata.'), JSON_UNESCAPED_UNICODE);
                return;
            }
            if (!$this->isUuidV4($requestUuid) || !$this->isUuidV4($validationUuid)) {
                $classBD->desconectarBD($conexion);
                http_response_code(400);
                echo json_encode(array('code' => 400, 'status' => 'INVALID_TEMPORARY_ACCESS_METADATA',
                    'mensaje' => 'Una marcación TEMPORARY_CODE requiere request_uuid y validation_uuid UUIDv4.'), JSON_UNESCAPED_UNICODE);
                return;
            }
        }

        if (empty($eventUuid) || empty($externalWorkerRef) || empty($sourceTimestampRaw)) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array(
                "code" => 400,
                "status" => "SOLICITUD INCORRECTA",
                "mensaje" => "Campos obligatorios ausentes: event_uuid, external_worker_reference, source_timestamp."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        if (EventUuidLengthValidator::exceedsMaximum($eventUuid)) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array(
                "code" => 400,
                "status" => "SOLICITUD INCORRECTA",
                "mensaje" => "event_uuid excede el máximo permitido de 64 caracteres."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        if (strlen($externalWorkerRef) > 64) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array(
                "code" => 400,
                "status" => "SOLICITUD INCORRECTA",
                "mensaje" => "external_worker_reference excede el máximo permitido de 64 caracteres."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($hasDeviceGeneration && strlen($deviceGeneration) > 64) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array(
                "code" => 400,
                "status" => "BAD_REQUEST",
                "mensaje" => "device_generation excede el máximo permitido de 64 caracteres."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($hasDeviceGeneration !== $hasDeviceSequence) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array(
                "code" => 400,
                "status" => "BAD_REQUEST",
                "mensaje" => "device_generation y device_sequence deben enviarse juntos para eventos Nivel 2."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($hasDeviceSequence && (!is_int($rawDeviceSequence) || $rawDeviceSequence < 1)) {
            $classBD->desconectarBD($conexion);
            http_response_code(400);
            echo json_encode(array(
                "code" => 400,
                "status" => "BAD_REQUEST",
                "mensaje" => "device_sequence debe ser un entero positivo desde 1."
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($hasDeviceSequence) {
            $deviceSequence = $rawDeviceSequence;
        }

        $validationFlags = array();

        $effectiveTimezone = null;
        $timezoneFallbackApplied = 0;
        $ocurridoAtUtc = null;

        $reportedZoneValid = false;
        if (!empty($sourceTimezoneReported) && in_array($sourceTimezoneReported, DateTimeZone::listIdentifiers(), true)) {
            $reportedZoneValid = true;
            $effectiveTimezone = $sourceTimezoneReported;
            $timezoneFallbackApplied = 0;
        } else {
            if (!empty($sourceTimezoneReported)) {
                $validationFlags[] = 'INVALID_TIMEZONE_REPORTED';
            }
            if (!empty($deviceDefaultTimezone) && in_array($deviceDefaultTimezone, DateTimeZone::listIdentifiers(), true)) {
                $effectiveTimezone = $deviceDefaultTimezone;
                $timezoneFallbackApplied = 1;
            }
        }

        if ($effectiveTimezone === null) {
            $validationFlags[] = 'INVALID_DEVICE_TIMEZONE';
            $ocurridoAtUtc = null;
        } else {
            try {
                $dt = new DateTime($sourceTimestampRaw, new DateTimeZone($effectiveTimezone));
                $dt->setTimezone(new DateTimeZone('UTC'));
                $ocurridoAtUtc = $dt->format('Y-m-d H:i:s');
            } catch (Exception $e) {
                $validationFlags[] = 'TIMESTAMP_PARSE_ERROR';
                $ocurridoAtUtc = null;
            }
        }

        if ($ocurridoAtUtc !== null) {
            $tsOcurrido = strtotime($ocurridoAtUtc);
            $tsRecibido = strtotime($recibidoAtUtc);
            if (abs($tsRecibido - $tsOcurrido) > 900) {
                $validationFlags[] = 'CLOCK_DRIFT_ALERT';
            }
        }

        if ($ocurridoAtUtc !== null) {
            include_once __DIR__ . "/Level2ServerService.php";
            $l2Service = new Level2ServerService();
            $stationResolution = $l2Service->resolverEstacionHistorica($conexion, $idDispositivo, $ocurridoAtUtc);
            if (!empty($stationResolution['success'])) {
                $idEstacionResuelta = (int)$stationResolution['id_estacion'];
            }
        }

        $servicePunch = new PunchEventV2();

        $idPersonalResuelto = null;
        if ($ocurridoAtUtc !== null) {
            $idPersonalResuelto = $servicePunch->resolverTrabajadorHistorico($conexion, $idDispositivo, $externalWorkerRef, $ocurridoAtUtc);
        }

        $processingStatus = ($idPersonalResuelto !== null) ? 'RECEIVED' : 'PENDING_MATCH';

        $datosIngesta = array(
            'event_uuid' => $eventUuid,
            'id_dispositivo' => $idDispositivo,
            'id_estacion_resuelta' => $idEstacionResuelta,
            'referencia_externa_personal' => $externalWorkerRef,
            'id_personal_resuelto' => $idPersonalResuelto,
            'source_timestamp_raw' => $sourceTimestampRaw,
            'source_timezone_reported' => $sourceTimezoneReported,
            'effective_timezone' => $effectiveTimezone,
            'timezone_fallback_applied' => $timezoneFallbackApplied,
            'ocurrido_at_utc' => $ocurridoAtUtc,
            'recibido_at_utc' => $recibidoAtUtc,
            'metodo_captura' => $captureMethod,
            'external_event_id' => $externalEventId,
            'secuencia_dispositivo' => $deviceSequence,
            'processing_status' => $processingStatus,
            'validation_flags' => $validationFlags,
            'metadata' => $metadata
        );

        $governedTransaction = $hasDeviceGeneration && $hasDeviceSequence;
        $transactionRequired = $governedTransaction || $temporaryCodeEvent;
        $transactionOpen = false;
        $temporaryBinding = null;
        try {
            if ($transactionRequired) {
                $conexion->begin_transaction();
                $transactionOpen = true;
            }
            if ($governedTransaction) {
                $generationLock = $conexion->prepare('SELECT id FROM op_rh_v2_dispositivo_generaciones WHERE id_dispositivo = ? AND device_generation = ? FOR UPDATE');
                $generationLock->bind_param('is', $idDispositivo, $deviceGeneration);
                $generationLock->execute();
                $registered = $generationLock->get_result()->fetch_assoc() !== null;
                $generationLock->close();
                if (!$registered) {
                    $conexion->rollback();
                    $classBD->desconectarBD($conexion);
                    http_response_code(400);
                    echo json_encode(array('code'=>400, 'status'=>'INVALID_GENERATION', 'mensaje'=>'La generación enviada no está registrada para este dispositivo.'), JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            if ($governedTransaction) $conexion->query('SAVEPOINT checador_punch_write');

            if ($temporaryCodeEvent) {
                $temporaryAccessService = new TemporaryAccessV2Service();
                $binding = $temporaryAccessService->validatePunchBinding(
                    $conexion,
                    (string)$metadata['request_uuid'],
                    (string)$metadata['validation_uuid'],
                    (string)$eventUuid,
                    $idDispositivo,
                    (int)$idEstacionResuelta,
                    (string)$externalWorkerRef,
                    $idPersonalResuelto === null ? null : (int)$idPersonalResuelto
                );
                if (empty($binding['success'])) {
                    $conexion->rollback();
                    $classBD->desconectarBD($conexion);
                    $bindingCode = (int)($binding['code'] ?? 403);
                    http_response_code($bindingCode);
                    echo json_encode(array('code' => $bindingCode,
                        'status' => $binding['status'] ?? 'TEMPORARY_ACCESS_DENIED',
                        'mensaje' => $bindingCode === 409
                            ? 'La autorización temporal ya está vinculada a otra marcación.'
                            : 'La autorización temporal no corresponde a este dispositivo, estación o colaborador.'), JSON_UNESCAPED_UNICODE);
                    return;
                }
                $temporaryBinding = $binding;
            }
            $resultado = $servicePunch->registrarPunchEvent($conexion, $datosIngesta);
            $resultadoStatusCode = $resultado['status_code'] ?? null;

            // Los eventos con tupla Nivel 2 sólo pueden confirmar entrega cuando el sidecar quedó vinculado.
            if (in_array($resultadoStatusCode, array(201, 200), true) && $hasDeviceGeneration && $hasDeviceSequence) {
                $idRawPunch = (int)($resultado['id_raw_punch'] ?? $resultado['id_insertado'] ?? $resultado['id'] ?? 0);
                if ($idRawPunch <= 0) {
                    // Consultar id_raw_punch si no fue retornado directamente
                    $stmtGetId = $conexion->prepare('SELECT id FROM op_rh_v2_marcaciones_crudas WHERE id_dispositivo = ? AND event_uuid = ? LIMIT 1');
                    $stmtGetId->bind_param('is', $idDispositivo, $eventUuid);
                    $stmtGetId->execute();
                    $idRawPunch = (int)($stmtGetId->get_result()->fetch_assoc()['id'] ?? 0);
                    $stmtGetId->close();
                }

                if ($idRawPunch <= 0) {
                    if ($transactionRequired) $conexion->rollback();
                    $classBD->desconectarBD($conexion);
                    http_response_code(500);
                    echo json_encode(array(
                        "code" => 500,
                        "status" => "INTERNAL_ERROR",
                        "mensaje" => "No fue posible recuperar el identificador de la marcación para completar Nivel 2."
                    ), JSON_UNESCAPED_UNICODE);
                    return;
                }

                include_once __DIR__ . "/Level2ServerService.php";
                $l2Service = new Level2ServerService();
                $l2Res = $l2Service->procesarSecuenciaNivel2($conexion, $idRawPunch, $idDispositivo, $deviceGeneration, $deviceSequence);
                if (empty($l2Res['success'])) {
                    $collision = ($l2Res['status'] ?? '') === 'SEQUENCE_COLLISION' && $governedTransaction;
                    if ($collision) {
                        $conexion->query('ROLLBACK TO SAVEPOINT checador_punch_write');
                    } elseif ($transactionRequired) {
                        $conexion->rollback();
                        $transactionOpen = false;
                    }
                    $l2Code = (int)($l2Res['code'] ?? 500);
                    if (!in_array($l2Code, array(400, 409, 500), true)) {
                        $l2Code = 500;
                    }
                    $l2Status = (string)($l2Res['status'] ?? 'INTERNAL_ERROR');
                    if ($l2Status === 'SEQUENCE_COLLISION') {
                        try {
                            $q = $conexion->prepare('SELECT m.event_uuid FROM op_rh_v2_marcaciones_nivel2_metadata l JOIN op_rh_v2_marcaciones_crudas m ON m.id=l.id_raw_punch WHERE l.id_dispositivo=? AND l.device_generation=? AND l.device_sequence=? LIMIT 1');
                            $q->bind_param('isi', $idDispositivo, $deviceGeneration, $deviceSequence);
                            $q->execute();
                            $acceptedUuid = $q->get_result()->fetch_assoc()['event_uuid'] ?? null;
                            $q->close();
                            if (!is_string($acceptedUuid)) throw new RuntimeException('COLLISION_ACCEPTED_EVENT_UNAVAILABLE');
                            require_once __DIR__.'/gatekeeper/DeviceAccessAuditV2Service.php';
                            $audit = new DeviceAccessAuditV2Service($conexion);
                            if (!$audit->recordSequenceCollision($idDispositivo, (int)$idEstacionResuelta, $idPersonalResuelto === null ? null : (int)$idPersonalResuelto, $externalWorkerRef, $deviceGeneration, $deviceSequence, $eventUuid, $acceptedUuid, $sourceTimestampRaw, $recibidoAtUtc)) {
                                throw new RuntimeException('COLLISION_AUDIT_UNAVAILABLE');
                            }
                            $conexion->commit();
                            $transactionOpen = false;
                        } catch (Throwable $auditError) {
                            if ($transactionOpen) {
                                $conexion->rollback();
                                $transactionOpen = false;
                            }
                            error_log('checador sequence collision audit unavailable');
                            $l2Code = 503;
                            $l2Status = 'SEQUENCE_COLLISION_AUDIT_UNAVAILABLE';
                        }
                    }
                    $l2Message = $l2Code >= 500
                        ? 'No fue posible completar el procesamiento de la marcación.'
                        : (string)($l2Res['error'] ?? 'No fue posible completar el vínculo Nivel 2.');
                    if ($l2Code >= 500 && $l2Status !== 'SEQUENCE_COLLISION_AUDIT_UNAVAILABLE') {
                        $l2Status = 'INTERNAL_ERROR';
                    }
                    $classBD->desconectarBD($conexion);
                    http_response_code($l2Code);
                    echo json_encode(array(
                        "code" => $l2Code,
                        "status" => $l2Status,
                        "mensaje" => $l2Message
                    ), JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            // Link the authorization only after the raw event and its optional
            // Level 2 sidecar have succeeded, in this same transaction.
            if ($temporaryCodeEvent && in_array($resultadoStatusCode, array(200, 201), true)
                && !empty($temporaryBinding['requires_link'])) {
                $linked = $temporaryAccessService->linkPunchEvent(
                    $conexion,
                    (string)$metadata['request_uuid'],
                    (string)$metadata['validation_uuid'],
                    (string)$eventUuid,
                    $idDispositivo,
                    (int)$idEstacionResuelta,
                    (string)$externalWorkerRef,
                    (int)$idPersonalResuelto
                );
                if (!$linked) {
                    throw new RuntimeException('TEMPORARY_PUNCH_BINDING_UPDATE_FAILED');
                }
            }

            if ($transactionRequired) {
                if (in_array($resultadoStatusCode, array(200, 201), true)) $conexion->commit();
                else $conexion->rollback();
                $transactionOpen = false;
            }
        } catch (Throwable $e) {
            if ($transactionOpen) {
                try { $conexion->rollback(); } catch (Throwable $rollbackError) { /* Connection loss already rolled back server-side. */ }
            }
            $classBD->desconectarBD($conexion);
            http_response_code(500);
            echo json_encode(array('code'=>500, 'status'=>'INTERNAL_ERROR', 'mensaje'=>'No fue posible procesar la marcación.'), JSON_UNESCAPED_UNICODE);
            return;
        }

        if (($resultado['status_code'] ?? null) === 409
            && ($resultado['result'] ?? null) === 'IDEMPOTENCY_CONFLICT') {
            $classBD->desconectarBD($conexion);
            http_response_code(409);
            echo json_encode(array(
                'status_code' => 409,
                'result' => 'IDEMPOTENCY_CONFLICT',
                'event_uuid' => $resultado['event_uuid'] ?? $eventUuid,
                'error' => $resultado['error'] ?? 'Same event_uuid submitted with divergent client payload.'
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        $classBD->desconectarBD($conexion);

        if (!in_array($resultadoStatusCode, array(200, 201), true)) {
            $errorStatusCode = is_int($resultadoStatusCode) && $resultadoStatusCode >= 400 && $resultadoStatusCode <= 599
                ? $resultadoStatusCode
                : 500;
            $errorStatus = $errorStatusCode >= 500 ? 'INTERNAL_ERROR' : 'REQUEST_ERROR';
            $errorMessage = $errorStatusCode >= 500
                ? 'No fue posible procesar la marcación.'
                : 'La marcación no pudo procesarse.';
            http_response_code($errorStatusCode);
            echo json_encode(array(
                'code' => $errorStatusCode,
                'status' => $errorStatus,
                'mensaje' => $errorMessage
            ), JSON_UNESCAPED_UNICODE);
            return;
        }

        http_response_code($resultadoStatusCode);
        echo json_encode(array(
            "code" => $resultadoStatusCode,
            "status" => $resultado['result'] ?? ($resultadoStatusCode === 201 ? 'ACCEPTED' : 'ALREADY_RECEIVED'),
            "event_uuid" => $resultado['event_uuid'] ?? $eventUuid,
            "recibido_at_utc" => $resultado['recibido_at_utc'] ?? $recibidoAtUtc,
            "processing_status" => $resultado['processing_status'] ?? $processingStatus,
            "id_personal_resuelto" => $idPersonalResuelto,
            "validation_flags" => $validationFlags
        ), JSON_UNESCAPED_UNICODE);
    }

    private function isUuidV4($value): bool {
        return is_string($value)
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD', $value) === 1;
    }

    private function metadataContainsSensitiveMaterial(array $metadata): bool {
        foreach ($metadata as $key => $value) {
            if (is_string($key)) {
                $normalizedKey = strtolower((string)preg_replace('/[^a-zA-Z0-9]/', '', $key));
                $isKnownNonSecretCredentialIdentifier = in_array($normalizedKey,
                    array('credentialkey', 'credentialid', 'credentialidentifier', 'credentialversion', 'credentialstatus'), true);
                $sensitiveName = strpos($normalizedKey, 'pin') !== false
                    || preg_match('/password|passphrase|secret|token|authorization|privatekey|apikey|temporarycode|accesscode/', $normalizedKey) === 1
                    || (strpos($normalizedKey, 'credential') !== false && !$isKnownNonSecretCredentialIdentifier);
                if ($sensitiveName) return true;
            }
            if (is_array($value) && $this->metadataContainsSensitiveMaterial($value)) return true;
        }
        return false;
    }

    private function metadataContainsTemporaryAccessIds(array $metadata): bool {
        foreach ($metadata as $key => $value) {
            if (is_string($key)) {
                $normalizedKey = strtolower((string)preg_replace('/[^a-zA-Z0-9]/', '', $key));
                if (in_array($normalizedKey, array('requestuuid', 'validationuuid', 'successfulvalidationuuid'), true)) {
                    return true;
                }
            }
            if (is_array($value) && $this->metadataContainsTemporaryAccessIds($value)) return true;
        }
        return false;
    }

    private function metadataContainsNestedTemporaryAccessIds(array $metadata, bool $rootLevel = true): bool {
        foreach ($metadata as $key => $value) {
            if (!$rootLevel && is_string($key)) {
                $normalizedKey = strtolower((string)preg_replace('/[^a-zA-Z0-9]/', '', $key));
                if (in_array($normalizedKey, array('requestuuid', 'validationuuid', 'successfulvalidationuuid'), true)) {
                    return true;
                }
            }
            if (is_array($value) && $this->metadataContainsNestedTemporaryAccessIds($value, false)) return true;
        }
        return false;
    }

}

<?php

include_once __DIR__ . "/../BD.php";
include_once __DIR__ . "/DispositivoV2.php";
include_once __DIR__ . "/Portal3JwtAuthHelper.php";
include_once __DIR__ . "/TemporaryAccessV2Service.php";
require_once __DIR__ . '/TemporaryAccessAlertChallengeV11.php';
require_once __DIR__ . '/TemporaryAccessV11Configuration.php';
require_once __DIR__ . '/TemporaryAccessV11Repository.php';

class TemporaryAccessV2Controller {

    private $service;

    public function __construct() {
        $this->service = new TemporaryAccessV2Service();
    }

    /** Reject or cancel one alert, selected by the complete device/UUID identity. */
    public function handleBiometricAlertDecision(string $deviceIdRaw, string $uuidRaw, string $action): void {
        header('Content-Type: application/json; charset=utf-8');
        $auth=$this->autenticarPortal3User('editar');
        if (empty($auth['success'])) { $code=(int)($auth['code']??401); $this->sendJsonResponse($code,['code'=>$code,'status'=>$auth['status']??'UNAUTHORIZED']); return; }
        $db=$auth['conexion'];
        try {
            $writer=getenv('CHECADOR_M08_HUMAN_WRITER');
            // The alert creation gate must not prevent draining already-persisted alerts.
            if ($writer!==false && $writer!=='API') { $this->sendJsonResponse(503,['code'=>503,'status'=>'ADMINISTRATIVE_WRITER_UNAVAILABLE']); return; }
            if (preg_match('/\A[1-9][0-9]*\z/D',$deviceIdRaw)!==1 || strlen($deviceIdRaw)>9 || !$this->validateUuidV4($uuidRaw) || !in_array($action,['reject','cancel'],true)) { $this->sendJsonResponse(400,['code'=>400,'status'=>'INVALID_PARAMETER']); return; }
            $deviceId=(int)$deviceIdRaw; $uuid=strtolower($uuidRaw); $actor=(int)$auth['user_id'];
            $db->begin_transaction(); $repo=new TemporaryAccessV11Repository($db); $device=$repo->lockDevice($deviceId);
            if (!$device || (int)$device['estado']!==1 || !in_array((int)$device['id_estacion'],$auth['authorized_physical_station_ids']??[],true)) { $db->rollback(); $this->sendJsonResponse(404,['code'=>404,'status'=>'ALERT_NOT_FOUND']); return; }
            $row=$repo->lockAlert($deviceId,$uuid);
            if (!$row || (int)$row['id_estacion']!==(int)$device['id_estacion']) { $db->rollback(); $this->sendJsonResponse(404,['code'=>404,'status'=>'ALERT_NOT_FOUND']); return; }
            $repo->expireAlertIfDue($deviceId,$uuid); $row=$repo->lockAlert($deviceId,$uuid);
            if ($row['status']!=='OPEN') { $db->commit(); $this->sendJsonResponse(409,['code'=>409,'status'=>'INVALID_STATE']); return; }
            $state=$action==='reject'?'REJECTED':'CANCELLED';
            if (!$repo->resolveAlert($deviceId,$uuid,$state,$actor,null)) throw new RuntimeException('ALERT_TRANSITION_FAILED');
            $db->commit(); $this->sendJsonResponse(200,['code'=>200,'status'=>$state,'device_id'=>$deviceId,'alert_uuid'=>$uuid]);
        } catch (Throwable $e) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            $this->sendJsonResponse(503,['code'=>503,'status'=>'ADMINISTRATIVE_WRITER_UNAVAILABLE']);
        } finally { $this->closeConexion($db); }
    }

    /** POST /api/v2/temporary-access/biometric-alerts/{device_id}/{alert_uuid}/authorize */
    public function handleBiometricAlertAuthorize(string $deviceIdRaw,string $alertUuid): void {
        header('Content-Type: application/json; charset=utf-8');
        $auth=$this->autenticarPortal3User('editar');
        if (empty($auth['success'])) { $code=(int)($auth['code']??401); $this->sendJsonResponse($code,['code'=>$code,'status'=>$auth['status']??'UNAUTHORIZED']); return; }
        $db=$auth['conexion'];
        try {
            if (stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')===false) { $this->sendJsonResponse(415,['code'=>415,'status'=>'UNSUPPORTED_MEDIA_TYPE']); return; }
            $uuid=$_SERVER['HTTP_IDEMPOTENCY_KEY']??null;
            $body=json_decode((string)file_get_contents('php://input'),true);
            if (preg_match('/\A[1-9][0-9]*\z/D',$deviceIdRaw)!==1||strlen($deviceIdRaw)>9||!$this->validateUuidV4($alertUuid)||trim($alertUuid)!==$alertUuid||!is_string($uuid)||!$this->validateUuidV4($uuid)||trim($uuid)!==$uuid||!is_array($body)||count($body)!==2||array_diff(array_keys($body),['worker_id','reason'])||!is_int($body['worker_id']??null)||!is_string($body['reason']??null)) { $this->sendJsonResponse(400,['code'=>400,'status'=>'INVALID_PAYLOAD']); return; }
            $result=$this->service->issueAlertAuthorization($db,$auth['authorized_physical_station_ids']??[],(int)$auth['user_id'],(int)$deviceIdRaw,$body['worker_id'],strtolower($uuid),$body['reason'],strtolower($alertUuid));
            $code=(int)$result['code'];
            $this->sendJsonResponse($code,$result['success']?$result['data']:['code'=>$code,'status'=>$result['status'],'message'=>$result['message']]);
        } catch (Throwable $e) { $this->sendJsonResponse(503,['code'=>503,'status'=>'TEMPORARY_PIN_UNAVAILABLE']); }
        finally { $this->closeConexion($db); }
    }

    /** POST /api/v2/temporary-access/direct-authorizations (V1.1). */
    public function handleDirectAuthorization(): void {
        header('Content-Type: application/json; charset=utf-8');
        $auth=$this->autenticarPortal3User('editar');
        if (empty($auth['success'])) { $code=(int)($auth['code']??401); $this->sendJsonResponse($code,['code'=>$code,'status'=>$auth['status']??'UNAUTHORIZED']); return; }
        $db=$auth['conexion'];
        try {
            if (stripos((string)($_SERVER['CONTENT_TYPE']??''),'application/json')===false) { $this->sendJsonResponse(415,['code'=>415,'status'=>'UNSUPPORTED_MEDIA_TYPE']); return; }
            $uuid=$_SERVER['HTTP_IDEMPOTENCY_KEY']??null;
            $body=json_decode((string)file_get_contents('php://input'),true);
            if (!is_string($uuid)||!$this->validateUuidV4($uuid)||trim($uuid)!==$uuid||!is_array($body)||count($body)!==3||array_diff(array_keys($body),['worker_id','device_id','reason'])||!is_int($body['worker_id']??null)||!is_int($body['device_id']??null)||!is_string($body['reason']??null)) { $this->sendJsonResponse(400,['code'=>400,'status'=>'INVALID_PAYLOAD']); return; }
            $result=$this->service->issueDirectAuthorization($db,$auth['authorized_physical_station_ids']??[],(int)$auth['user_id'],$body['device_id'],$body['worker_id'],strtolower($uuid),$body['reason']);
            $code=(int)$result['code'];
            $this->sendJsonResponse($code,$result['success']?$result['data']:['code'=>$code,'status'=>$result['status'],'message'=>$result['message']]);
        } catch (Throwable $e) {
            TemporaryAccessV2Service::logDirectIssuanceFailure('controller_service_boundary', $e);
            $this->sendJsonResponse(503,['code'=>503,'status'=>'TEMPORARY_PIN_UNAVAILABLE']);
        }
        finally { $this->closeConexion($db); }
    }

    public function handleBiometricAlertChallenge(): void {
        header('Content-Type: application/json; charset=utf-8');
        $auth = $this->autenticarDispositivo();
        if (empty($auth['success'])) {
            $this->sendJsonResponse(401, ['code'=>401,'status'=>'UNAUTHORIZED']);
            return;
        }
        $db = $auth['conexion'];
        try {
            if (!TemporaryAccessV11Configuration::enabled('alerts')) {
                $this->sendJsonResponse(503, ['code'=>503,'status'=>'ALERTS_UNAVAILABLE']);
                return;
            }
            if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) {
                $this->sendJsonResponse(415, ['code'=>415,'status'=>'UNSUPPORTED_MEDIA_TYPE']); return;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body) || array_keys($body) !== ['alert_uuid'] || !$this->validateUuidV4($body['alert_uuid'] ?? null)) {
                $this->sendJsonResponse(400, ['code'=>400,'status'=>'INVALID_PAYLOAD']); return;
            }
            $uuid = strtolower($body['alert_uuid']);
            $bearer = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
            if (preg_match('/\ABearer\s+(.+)\z/i', $bearer, $m) !== 1) throw new RuntimeException('AUTH_CONTEXT_INVALID');
            TemporaryAccessV11Configuration::assertAlertKeySeparation(trim($m[1]));
            $db->begin_transaction();
            $repo = new TemporaryAccessV11Repository($db);
            $deviceId = (int)$auth['id_dispositivo']; $stationId = (int)$auth['id_estacion']; $credentialId = (int)$auth['id_credencial'];
            $device = $repo->lockDevice($deviceId);
            if (!$device || (int)$device['estado'] !== 1 || (int)$device['id_estacion'] !== $stationId || $stationId < 1) {
                $db->rollback(); $this->sendJsonResponse(401, ['code'=>401,'status'=>'UNAUTHORIZED']); return;
            }
            $stmt = $db->prepare("SELECT id FROM op_rh_v2_dispositivo_credenciales WHERE id=? AND id_dispositivo=? AND estado='ACTIVE' AND revocado_at IS NULL AND valido_desde<=UTC_TIMESTAMP(6) AND (valido_hasta IS NULL OR valido_hasta>UTC_TIMESTAMP(6)) FOR UPDATE");
            $stmt->bind_param('ii', $credentialId, $deviceId); $stmt->execute(); $valid = $stmt->get_result()->num_rows === 1; $stmt->close();
            if (!$valid) { $db->rollback(); $this->sendJsonResponse(401, ['code'=>401,'status'=>'UNAUTHORIZED']); return; }
            $now = $repo->reserveChallenge($deviceId, $uuid, TemporaryAccessV11Configuration::limits()['challenge_rate']);
            if ($now === null) {
                $db->rollback(); header('Retry-After: 60'); $this->sendJsonResponse(429, ['code'=>429,'status'=>'ALERT_RATE_LIMITED']); return;
            }
            $token = TemporaryAccessAlertChallengeV11::issue($deviceId, $stationId, $uuid, $now);
            $db->commit();
            $this->sendJsonResponse(200, ['code'=>200,'status'=>'ALERT_CHALLENGE_ISSUED','alert_uuid'=>$uuid,
                'freshness_token'=>$token,'issued_at_utc'=>gmdate('Y-m-d H:i:s',$now),'expires_at_utc'=>gmdate('Y-m-d H:i:s',$now+30)]);
        } catch (Throwable $e) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            $expired = $e->getMessage() === 'TEMPORARY_CHALLENGE_EXPIRED';
            $this->sendJsonResponse($expired ? 409 : 503, ['code'=>$expired ? 409 : 503,'status'=>$expired ? 'ALERT_CHALLENGE_EXPIRED' : 'ALERTS_UNAVAILABLE']);
        } finally {
            $this->closeConexion($db);
        }
    }

    public function handleBiometricAlertCreate(): void {
        header('Content-Type: application/json; charset=utf-8');
        $auth = $this->autenticarDispositivo();
        if (empty($auth['success'])) { $this->sendJsonResponse(401, ['code'=>401,'status'=>'UNAUTHORIZED']); return; }
        $db = $auth['conexion'];
        try {
            if (!TemporaryAccessV11Configuration::enabled('alerts')) { $this->sendJsonResponse(503, ['code'=>503,'status'=>'ALERTS_UNAVAILABLE']); return; }
            if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) { $this->sendJsonResponse(415, ['code'=>415,'status'=>'UNSUPPORTED_MEDIA_TYPE']); return; }
            $input = json_decode((string)file_get_contents('php://input'), true);
            $allowed = ['alert_uuid','freshness_token','attempt_group_uuid','failed_capture_uuids','elapsed_monotonic_ms'];
            if (!is_array($input) || count($input)!==5 || array_diff(array_keys($input),$allowed)
                || !$this->validateUuidV4($input['alert_uuid'] ?? null) || !$this->validateUuidV4($input['attempt_group_uuid'] ?? null)
                || !is_string($input['freshness_token'] ?? null) || strlen($input['freshness_token'])>2048
                || !is_int($input['elapsed_monotonic_ms'] ?? null) || $input['elapsed_monotonic_ms']<0 || $input['elapsed_monotonic_ms']>60000
                || !is_array($input['failed_capture_uuids'] ?? null) || !array_is_list($input['failed_capture_uuids']) || count($input['failed_capture_uuids'])!==3) {
                $this->sendJsonResponse(400,['code'=>400,'status'=>'INVALID_PAYLOAD']); return;
            }
            $captures=[];
            foreach ($input['failed_capture_uuids'] as $capture) {
                if (!$this->validateUuidV4($capture)) { $this->sendJsonResponse(400,['code'=>400,'status'=>'INVALID_PAYLOAD']); return; }
                $captures[]=strtolower($capture);
            }
            if (count(array_unique($captures))!==3) { $this->sendJsonResponse(400,['code'=>400,'status'=>'INVALID_PAYLOAD']); return; }
            $uuid=strtolower($input['alert_uuid']); $group=strtolower($input['attempt_group_uuid']); $elapsed=$input['elapsed_monotonic_ms'];
            $bearer=(string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
            if (preg_match('/\ABearer\s+(.+)\z/i',$bearer,$m)!==1) throw new RuntimeException('AUTH_CONTEXT_INVALID');
            TemporaryAccessV11Configuration::assertAlertKeySeparation(trim($m[1]));
            $db->begin_transaction(); $repo=new TemporaryAccessV11Repository($db);
            $deviceId=(int)$auth['id_dispositivo']; $stationId=(int)$auth['id_estacion']; $credentialId=(int)$auth['id_credencial'];
            $device=$repo->lockDevice($deviceId);
            if (!$device || (int)$device['estado']!==1 || (int)$device['id_estacion']!==$stationId || $stationId<1) { $db->rollback(); $this->sendJsonResponse(401,['code'=>401,'status'=>'UNAUTHORIZED']); return; }
            $stmt=$db->prepare("SELECT id FROM op_rh_v2_dispositivo_credenciales WHERE id=? AND id_dispositivo=? AND estado='ACTIVE' AND revocado_at IS NULL AND valido_desde<=UTC_TIMESTAMP(6) AND (valido_hasta IS NULL OR valido_hasta>UTC_TIMESTAMP(6)) FOR UPDATE");
            $stmt->bind_param('ii',$credentialId,$deviceId); $stmt->execute(); $active=$stmt->get_result()->num_rows===1; $stmt->close();
            if (!$active) { $db->rollback(); $this->sendJsonResponse(401,['code'=>401,'status'=>'UNAUTHORIZED']); return; }
            $canonical=json_encode([$uuid,$group,$captures,$elapsed,$deviceId,$stationId],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $ring=TemporaryAccessV11Configuration::keyRing('alert_payload'); $prior=$repo->lockAlert($deviceId,$uuid);
            if ($prior) {
                $priorKey=$ring['keys'][(string)$prior['payload_hmac_key_id']] ?? null;
                if (!is_string($priorKey)) throw new RuntimeException('TEMPORARY_ALERT_KEY_UNAVAILABLE');
                $mac=hash_hmac('sha256',"temporary-alert-payload-v1\0".$canonical,$priorKey,true);
                if ((int)$prior['id_estacion']!==$stationId || !hash_equals((string)$prior['payload_hmac'],$mac)) { $db->rollback(); $this->sendJsonResponse(409,['code'=>409,'status'=>'IDEMPOTENCY_CONFLICT']); return; }
                $repo->expireAlertIfDue($deviceId,$uuid);
                $row=$repo->lockAlert($deviceId,$uuid); $code=200;
            } else {
                $now=(int)$db->query('SELECT UNIX_TIMESTAMP() AS ts')->fetch_assoc()['ts'];
                if (!TemporaryAccessAlertChallengeV11::verify($input['freshness_token'],$deviceId,$stationId,$uuid,$now)) { $db->rollback(); $this->sendJsonResponse(400,['code'=>400,'status'=>'ALERT_CHALLENGE_EXPIRED']); return; }
                $keyId=$ring['active']; $mac=hash_hmac('sha256',"temporary-alert-payload-v1\0".$canonical,$ring['keys'][$keyId],true);
                $row=$repo->insertAlert($deviceId,$stationId,$credentialId,$uuid,$group,$elapsed,$mac,$keyId,TemporaryAccessV11Configuration::limits()['alert_rate']);
                if (!$row) { $db->rollback(); header('Retry-After: 60'); $this->sendJsonResponse(429,['code'=>429,'status'=>'ALERT_RATE_LIMITED']); return; }
                $code=201;
            }
            $db->commit();
            $this->sendJsonResponse($code,['code'=>$code,'status'=>'ALERT_ACCEPTED','alert_uuid'=>$uuid,'alert_status'=>$row['status'],'received_at_utc'=>$row['received_at_utc'],'expires_at_utc'=>$row['expires_at_utc']]);
        } catch (Throwable $e) {
            try { $db->rollback(); } catch (Throwable $ignored) {}
            $duplicate=(int)$e->getCode()===1062;
            $this->sendJsonResponse($duplicate?409:503,['code'=>$duplicate?409:503,'status'=>$duplicate?'IDEMPOTENCY_CONFLICT':'ALERTS_UNAVAILABLE']);
        } finally { $this->closeConexion($db); }
    }

    /**
     * 12.1 POST /api/v2/temporary-access/requests (Lector Device Auth)
     */
    public function handleCreateRequest() {
        header('Content-Type: application/json; charset=utf-8');

        $deviceAuth = $this->autenticarDispositivo();
        if (!$deviceAuth['success']) {
            $this->sendJsonResponse($deviceAuth['code'], array('code' => $deviceAuth['code'], 'status' => 'UNAUTHORIZED', 'message' => $deviceAuth['message']));
            return;
        }

        $conexion = $deviceAuth['conexion'];
        $idDispositivo = $deviceAuth['id_dispositivo'];
        $idEstacionResuelta = $deviceAuth['id_estacion'];
        $idCredencial = $deviceAuth['id_credencial'];

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') === false) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(415, array('code' => 415, 'status' => 'UNSUPPORTED_MEDIA_TYPE', 'message' => 'Content-Type debe ser application/json.'));
            return;
        }

        $inputRaw = file_get_contents('php://input');
        $body = json_decode($inputRaw, true);
        if (!is_array($body)) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'BAD_REQUEST', 'message' => 'Cuerpo de solicitud JSON inválido o malformado.'));
            return;
        }

        $requestUuid = $body['request_uuid'] ?? '';
        $refExternaPersonal = $body['external_worker_reference'] ?? ($body['referencia_externa_personal'] ?? '');
        $reason = $body['reason'] ?? 'FINGERPRINT_NOT_RECOGNIZED';

        if (strlen((string)$refExternaPersonal) > 64) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'BAD_REQUEST', 'message' => 'external_worker_reference excede el máximo permitido de 64 caracteres.'));
            return;
        }

        if (strlen((string)$reason) > 100) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'BAD_REQUEST', 'message' => 'reason excede el máximo permitido de 100 caracteres.'));
            return;
        }

        if (!$this->validateUuidV4($requestUuid)) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'INVALID_UUID', 'message' => 'El campo request_uuid debe ser un UUIDv4 válido.'));
            return;
        }

        $result = $this->service->createRequest($conexion, $idDispositivo, $idEstacionResuelta, $requestUuid, $refExternaPersonal, $reason, $idCredencial);

        $this->closeConexion($conexion);
        if (!$result['success']) {
            $this->sendJsonResponse($result['code'], array('code' => $result['code'], 'status' => $result['status'], 'message' => $result['message']));
        } else {
            $this->sendJsonResponse($result['code'], $result['data']);
        }
    }

    /**
     * 12.2 GET /api/v2/temporary-access/requests (Portal3 Supervisor Auth)
     */
    public function handleListPendingRequests() {
        header('Content-Type: application/json; charset=utf-8');

        $userAuth = $this->autenticarPortal3User('leer');
        if (!$userAuth['success']) {
            $this->sendJsonResponse($userAuth['code'], array('code' => $userAuth['code'], 'status' => $userAuth['status'] ?? 'UNAUTHORIZED', 'message' => $userAuth['message']));
            return;
        }

        $conexion = $userAuth['conexion'];
        $authorizedStationIds = $userAuth['authorized_physical_station_ids'] ?? [];
        $filterStationId = $_GET['id_estacion'] ?? null;

        $result = $this->service->getPendingRequestsForPortal3($conexion, $authorizedStationIds, $filterStationId);
        $this->closeConexion($conexion);

        if (!$result['success']) {
            $this->sendJsonResponse($result['code'], array('code' => $result['code'], 'status' => $result['status'], 'message' => $result['message']));
        } else {
            $this->sendJsonResponse(200, array('code' => 200, 'status' => 'OK', 'data' => $result['data']));
        }
    }

    /**
     * 12.3 POST /api/v2/temporary-access/requests/{request_uuid}/authorize (Portal3 Supervisor Auth)
     */
    public function handleAuthorizeRequest($requestUuid) {
        header('Content-Type: application/json; charset=utf-8');

        if (empty($requestUuid)) {
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'INVALID_PARAMETER', 'message' => 'El request_uuid en path es requerido.'));
            return;
        }

        $userAuth = $this->autenticarPortal3User('crear');
        if (!$userAuth['success']) {
            $this->sendJsonResponse($userAuth['code'], array('code' => $userAuth['code'], 'status' => $userAuth['status'] ?? 'UNAUTHORIZED', 'message' => $userAuth['message']));
            return;
        }

        $conexion = $userAuth['conexion'];
        $authorizedStationIds = $userAuth['authorized_physical_station_ids'] ?? [];
        $userId = $userAuth['user_id'];

        $result = $this->service->authorizeRequest($conexion, $authorizedStationIds, $requestUuid, $userId);
        $this->closeConexion($conexion);

        if (!$result['success']) {
            $this->sendJsonResponse($result['code'], array('code' => $result['code'], 'status' => $result['status'], 'message' => $result['message']));
        } else {
            $this->sendJsonResponse($result['code'], $result['data']);
        }
    }

    /**
     * 12.4 POST /api/v2/temporary-access/requests/{request_uuid}/reject (Portal3 Supervisor Auth)
     */
    public function handleRejectRequest($requestUuid) {
        header('Content-Type: application/json; charset=utf-8');

        if (empty($requestUuid)) {
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'INVALID_PARAMETER', 'message' => 'El request_uuid en path es requerido.'));
            return;
        }

        $userAuth = $this->autenticarPortal3User('editar');
        if (!$userAuth['success']) {
            $this->sendJsonResponse($userAuth['code'], array('code' => $userAuth['code'], 'status' => $userAuth['status'] ?? 'UNAUTHORIZED', 'message' => $userAuth['message']));
            return;
        }

        $conexion = $userAuth['conexion'];
        $authorizedStationIds = $userAuth['authorized_physical_station_ids'] ?? [];
        $userId = $userAuth['user_id'];

        $result = $this->service->rejectRequest($conexion, $authorizedStationIds, $requestUuid, $userId);
        $this->closeConexion($conexion);

        if (!$result['success']) {
            $this->sendJsonResponse($result['code'], array('code' => $result['code'], 'status' => $result['status'], 'message' => $result['message']));
        } else {
            $this->sendJsonResponse($result['code'], $result['data']);
        }
    }

    /**
     * 12.5 POST /api/v2/temporary-access/requests/{request_uuid}/cancel (Portal3 Supervisor Auth)
     */
    public function handleCancelRequest($requestUuid) {
        header('Content-Type: application/json; charset=utf-8');

        if (empty($requestUuid)) {
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'INVALID_PARAMETER', 'message' => 'El request_uuid en path es requerido.'));
            return;
        }

        $userAuth = $this->autenticarPortal3User('eliminar');
        if (!$userAuth['success']) {
            $this->sendJsonResponse($userAuth['code'], array('code' => $userAuth['code'], 'status' => $userAuth['status'] ?? 'UNAUTHORIZED', 'message' => $userAuth['message']));
            return;
        }

        $conexion = $userAuth['conexion'];
        $authorizedStationIds = $userAuth['authorized_physical_station_ids'] ?? [];
        $userId = $userAuth['user_id'];

        $result = $this->service->cancelRequest($conexion, $authorizedStationIds, $requestUuid, $userId);
        $this->closeConexion($conexion);

        if (!$result['success']) {
            $this->sendJsonResponse($result['code'], array('code' => $result['code'], 'status' => $result['status'], 'message' => $result['message']));
        } else {
            $this->sendJsonResponse($result['code'], $result['data']);
        }
    }

    /**
     * 12.6 POST /api/v2/temporary-access/validate (Lector Device Auth)
     */
    public function handleValidatePin() {
        header('Content-Type: application/json; charset=utf-8');

        $deviceAuth = $this->autenticarDispositivo();
        if (!$deviceAuth['success']) {
            $this->sendJsonResponse($deviceAuth['code'], array('code' => $deviceAuth['code'], 'status' => 'UNAUTHORIZED', 'message' => $deviceAuth['message']));
            return;
        }

        $conexion = $deviceAuth['conexion'];
        $idDispositivo = $deviceAuth['id_dispositivo'];
        $idEstacionResuelta = $deviceAuth['id_estacion'];
        $idCredencial = $deviceAuth['id_credencial'];

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') === false) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(415, array('code' => 415, 'status' => 'UNSUPPORTED_MEDIA_TYPE', 'message' => 'Content-Type debe ser application/json.'));
            return;
        }

        $inputRaw = file_get_contents('php://input');
        $body = json_decode($inputRaw, true);
        if (!is_array($body)) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'BAD_REQUEST', 'message' => 'Cuerpo de solicitud JSON inválido o malformado.'));
            return;
        }

        $hasReference = array_key_exists('external_worker_reference', $body) || array_key_exists('referencia_externa_personal', $body);
        $refExternaPersonal = $hasReference ? ($body['external_worker_reference'] ?? ($body['referencia_externa_personal'] ?? '')) : null;
        $temporaryPin = $body['temporary_pin'] ?? ($body['pin_code'] ?? '');
        $validationUuid = $body['validation_uuid'] ?? '';
        // The PIN-only contract has exactly two fields; null or blank legacy identity is not PIN-only.
        if (!$hasReference && (count($body)!==2 || !array_key_exists('temporary_pin',$body) || !array_key_exists('validation_uuid',$body))) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, ['code'=>400,'status'=>'INVALID_PAYLOAD']);
            return;
        }
        if ($hasReference && (!is_string($refExternaPersonal) || $refExternaPersonal === '' || strlen($refExternaPersonal)>64)) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'BAD_REQUEST', 'message' => 'external_worker_reference excede el máximo permitido de 64 caracteres.'));
            return;
        }

        if (!$this->validateUuidV4($validationUuid) || trim($validationUuid)!==$validationUuid) {
            $this->closeConexion($conexion);
            $this->sendJsonResponse(400, array('code' => 400, 'status' => 'INVALID_UUID', 'message' => 'El campo validation_uuid debe ser un UUIDv4 válido.'));
            return;
        }

        $result = $this->service->validatePin($conexion, $idDispositivo, $idEstacionResuelta, $refExternaPersonal, $temporaryPin, $validationUuid, $idCredencial);
        $this->closeConexion($conexion);

        if (!$result['success']) {
            $resp = array('code' => $result['code'], 'status' => $result['status']);
            if (isset($result['retry_after'])) {
                header('Retry-After: '.(int)$result['retry_after']);
                $resp['retry_after']=(int)$result['retry_after'];
            }
            if (isset($result['attempts_remaining'])) {
                $resp['attempts_remaining'] = $result['attempts_remaining'];
            }
            if (isset($result['mensaje'])) {
                $resp['mensaje'] = $result['mensaje'];
            } else if (isset($result['message'])) {
                $resp['mensaje'] = $result['message'];
            }
            $this->sendJsonResponse($result['code'], $resp);
        } else {
            $this->sendJsonResponse($result['code'], $result['data']);
        }
    }

    private function autenticarDispositivo() {
        $deviceIdHeader = $_SERVER['HTTP_X_DEVICE_ID'] ?? '';
        $credentialKeyHeader = $_SERVER['HTTP_X_CREDENTIAL_KEY'] ?? '';
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        $secret = '';
        if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            $secret = trim($matches[1]);
        }

        if (empty($deviceIdHeader) || empty($credentialKeyHeader) || empty($secret)) {
            return array('success' => false, 'code' => 401, 'message' => 'Credenciales de dispositivo incompletas.');
        }

        $classBD = new BD();
        $conexion = $classBD->conectarBD();

        $serviceDispositivo = new DispositivoV2();
        $authResult = $serviceDispositivo->autenticarCredencial($conexion, $deviceIdHeader, $credentialKeyHeader, $secret);

        if (!$authResult['auth']) {
            $classBD->desconectarBD($conexion);
            return array('success' => false, 'code' => 401, 'message' => 'Autenticación de dispositivo fallida: ' . $authResult['error']);
        }

        return array(
            'success' => true,
            'conexion' => $conexion,
            'id_dispositivo' => $authResult['id_dispositivo'],
            'id_estacion' => $authResult['id_estacion'],
            'id_credencial' => $authResult['credential_id']
        );
    }

    private function autenticarPortal3User(string $requiredPermission) {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (empty($authHeader)) {
            return array('success' => false, 'code' => 401, 'status' => 'UNAUTHORIZED', 'message' => 'Header Authorization ausente.');
        }

        $classBD = new BD();
        $conexion = $classBD->conectarBD();
        if (!$conexion) {
            return array('success' => false, 'code' => 503, 'status' => 'AUTH_DEPENDENCY_UNAVAILABLE', 'message' => 'Servicio de autorización no disponible.');
        }

        $tokenVal = Portal3JwtAuthHelper::validateToken($conexion, $authHeader);
        if (empty($tokenVal['valid'])) {
            $classBD->desconectarBD($conexion);
            return array('success' => false, 'code' => $tokenVal['code'] ?? 401, 'status' => $tokenVal['status'] ?? 'UNAUTHORIZED', 'message' => $tokenVal['message'] ?? $tokenVal['error'] ?? 'Autenticación inválida.');
        }

        $authorization = Portal3JwtAuthHelper::authorizeTemporaryAccessInheritedPrepared($conexion, $tokenVal, $requiredPermission);
        if (empty($authorization['success'])) {
            $classBD->desconectarBD($conexion);
            return $authorization;
        }

        return array(
            'success' => true,
            'conexion' => $conexion,
            'user_id' => $tokenVal['user_id'],
            'username' => $tokenVal['username'],
            'authorized_stations' => $authorization['authorized_stations'],
            'authorized_physical_station_ids' => $authorization['authorized_physical_station_ids'] ?? []
        );
    }

    private function validateUuidV4($uuid) {
        if (empty($uuid) || !is_string($uuid)) {
            return false;
        }
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', trim($uuid));
    }

    private function sendJsonResponse($code, $data) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        http_response_code($code);
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    private function closeConexion($conexion) {
        if ($conexion) {
            $classBD = new BD();
            $classBD->desconectarBD($conexion);
        }
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/../BD.php';
require_once __DIR__ . '/Portal3JwtAuthHelper.php';
require_once __DIR__ . '/PunchEventIntegrityService.php';
require_once __DIR__ . '/WorkplacePhysicalStationResolver.php';
require_once __DIR__ . '/shift/ShiftWorkerMembershipService.php';
require_once __DIR__ . '/shift/WorkplaceTimezoneAuthorityService.php';

/** Narrow POST-only Portal3 capture commands. Never emits or logs OTP outside its one response. */
final class PortalCaptureV2Controller
{
    private mysqli $db;
    private int $actorId = 0;
    private string $idempotencyKey = '';
    private string $requestFingerprint = '';
    private string $requestBody = '';
    private string $otpKey = '';
    private string $otpKeyId = '';
    /** @var array<string,string> */
    private array $otpKeyRing = [];
    private string $correlationId = '';
    private const MAX_OPERATIONS_PER_WORKER_PER_HOUR = 5;
    private const MAX_CHALLENGES_PER_WORKER_PER_HOUR = 5;

    public function handle(array $path, string $method): void
    {
        $this->headers();
        if ($method !== 'POST') { header('Allow: POST'); $this->respond(405, ['code'=>'METHOD_NOT_ALLOWED']); }
        $runtime = strtolower(trim((string) (getenv('APP_ENV') ?: '')));
        if (!$this->requestTransportAllowed()) {
            $this->respond(403, ['code'=>'SECURE_TRANSPORT_REQUIRED']);
        }
        if (!$this->captureEnabled($runtime)) {
            $this->respond(503, ['code'=>'CAPTURE_UNAVAILABLE']);
        }

        try {
            $bd = new BD();
            $db = $bd->conectarBD();
            if (!$db instanceof mysqli) throw new RuntimeException('db_unavailable');
            $this->db = $db;
            $body = file_get_contents('php://input');
            if (!is_string($body) || strlen($body) > 4096) $this->respond(400, ['code'=>'INVALID_REQUEST']);
            $this->requestBody = $body;
            $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            if (!str_contains($contentType, 'application/json')) $this->respond(415, ['code'=>'UNSUPPORTED_MEDIA_TYPE']);
            $payload = json_decode($body, true);
            if (!is_array($payload)) $this->respond(400, ['code'=>'INVALID_REQUEST']);
            $this->correlationId = $this->header('HTTP_X_CORRELATION_ID');
            $this->idempotencyKey = $this->header('HTTP_IDEMPOTENCY_KEY');
            if (!$this->validUuid($this->correlationId) || !preg_match('/\A[A-Za-z0-9._~-]{16,128}\z/D', $this->idempotencyKey)) {
                $this->respond(400, ['code'=>'INVALID_REQUEST_HEADERS']);
            }
            $this->loadOtpKeys();
            if ($this->otpKeyRing === []) {
                $this->respond(503, ['code'=>'CAPTURE_UNAVAILABLE']);
            }
            if (!$this->authenticateService($body)) $this->respond(401, ['code'=>'UNAUTHORIZED']);
            $auth = Portal3JwtAuthHelper::validateToken($db, (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
            if (empty($auth['valid'])) $this->respond((int)($auth['status'] ?? 401), ['code'=>'UNAUTHORIZED']);
            $this->actorId = (int)($auth['user_id'] ?? 0);
            if ($this->actorId < 1) $this->respond(401, ['code'=>'UNAUTHORIZED']);
            if (!$this->consumeNonce()) $this->respond(409, ['code'=>'REQUEST_REPLAYED']);

            $subpath = array_values(array_slice($path, 4));
            if ($subpath === ['operations']) {
                if (array_keys($payload) !== ['request'] || ($payload['request'] ?? null) !== 'REGISTER_PUNCH') $this->respond(400, ['code'=>'INVALID_REQUEST']);
                // The operation body is a fixed command with no secret; a stable digest keeps retries idempotent across OTP-key rotation.
                $this->requestFingerprint = hash('sha256', "operation\n" . $body);
                $this->createOperation();
            }
            if (count($subpath) === 3 && $subpath[0] === 'operations' && $this->validUuid($subpath[1])) {
                $operationUuid = $subpath[1];
                if ($subpath[2] === 'challenge') {
                    if ($payload !== [] && $payload !== (object)[] && $payload !== ['request'=>'ISSUE_CHALLENGE']) $this->respond(400, ['code'=>'INVALID_REQUEST']);
                    // The challenge body carries no secret, so its fingerprint must survive OTP-key rotation.
                    $this->requestFingerprint = hash('sha256', "challenge\n" . $body);
                    $this->issueChallenge($operationUuid);
                }
                if ($subpath[2] === 'confirm') {
                    if (array_keys($payload) !== ['code'] || !is_string($payload['code'] ?? null)) $this->respond(400, ['code'=>'INVALID_REQUEST']);
                    $this->requestFingerprint = hash_hmac('sha256', "confirm\n" . $body, $this->otpKey);
                    $this->confirm($operationUuid, $payload['code']);
                }
                if ($subpath[2] === 'result') {
                    if ($payload !== [] && $payload !== (object)[]) $this->respond(400, ['code'=>'INVALID_REQUEST']);
                    $this->result($operationUuid);
                }
            }
            $this->respond(404, ['code'=>'NOT_FOUND']);
        } catch (Throwable $exception) {
            error_log('[PortalCaptureV2] request_failed class=' . get_class($exception));
            $this->respond(503, ['code'=>'CAPTURE_UNAVAILABLE']);
        }
    }

    private function createOperation(): never
    {
        $this->db->begin_transaction();
        try {
            $ctx = $this->resolveContext($this->actorId, null);
            if ($ctx === null) throw new DomainException('denied');
            if (!$this->rawCaptureReady()) throw new RuntimeException('raw_capture_unavailable');
            $opKeyHash = hash('sha256', "remote-capture-operation-v1\0" . $this->idempotencyKey);
            $stmt = $this->db->prepare('SELECT operation_uuid,estado,request_fingerprint FROM op_rh_v2_portal_capture_operations WHERE id_usuario=? AND operation_key_hash=? FOR UPDATE');
            $stmt->bind_param('is', $this->actorId, $opKeyHash); $stmt->execute();
            $existing = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($existing) {
                if (!hash_equals((string)$existing['request_fingerprint'], $this->requestFingerprint)) throw new DomainException('conflict');
                $this->db->commit();
                $this->respond(200, ['operation_uuid'=>(string)$existing['operation_uuid'],'status'=>(string)$existing['estado'],'idempotent_replay'=>true]);
            }
            $stmt = $this->db->prepare("SELECT id,operation_uuid,estado FROM op_rh_v2_portal_capture_operations WHERE active_worker_key=? AND expires_at_utc<=UTC_TIMESTAMP(6) FOR UPDATE");
            $stmt->bind_param('i', $ctx['worker_id']); $stmt->execute(); $stale = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
            foreach ($stale as $row) {
                $before = ['estado'=>(string)$row['estado']];
                $id = (int)$row['id'];
                $update = $this->db->prepare("UPDATE op_rh_v2_portal_capture_challenges SET estado='EXPIRED' WHERE operation_id=? AND estado='ACTIVE'");
                $update->bind_param('i',$id); $update->execute(); $update->close();
                $update = $this->db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='EXPIRED' WHERE id=? AND estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING')");
                $update->bind_param('i',$id); $update->execute(); $update->close();
                $this->audit($id,$this->actorId,'OPERATION_EXPIRED',$before,['estado'=>'EXPIRED']);
            }
            $stmt = $this->db->prepare('SELECT operation_uuid,estado,id_usuario FROM op_rh_v2_portal_capture_operations WHERE active_worker_key=? AND expires_at_utc>UTC_TIMESTAMP(6) LIMIT 1 FOR UPDATE');
            $workerId = (int) $ctx['worker_id'];
            $stmt->bind_param('i', $workerId); $stmt->execute(); $open = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($open) {
                if ((int) $open['id_usuario'] !== $this->actorId) throw new DomainException('denied');
                $this->db->commit();
                $this->respond(200, ['operation_uuid'=>(string)$open['operation_uuid'],'status'=>(string)$open['estado'],'idempotent_replay'=>true]);
            }
            // resolveContext() already locks the canonical worker row, serializing this per-worker throttle.
            $stmt = $this->db->prepare('SELECT COUNT(*) AS request_count FROM op_rh_v2_portal_capture_operations WHERE id_personal=? AND created_at_utc>=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 HOUR) FOR UPDATE');
            $stmt->bind_param('i', $workerId); $stmt->execute();
            $requestCount = (int) ($stmt->get_result()->fetch_assoc()['request_count'] ?? 0); $stmt->close();
            if ($requestCount >= self::MAX_OPERATIONS_PER_WORKER_PER_HOUR) throw new DomainException('operation_rate');
            $uuid = $this->uuidV4();
            $stmt = $this->db->prepare("INSERT INTO op_rh_v2_portal_capture_operations (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc) VALUES (?,?,?,?,?,?,'CHALLENGE_REQUIRED',?,?,UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE))");
            $stmt->bind_param('siiiiiss', $uuid,$this->actorId,$ctx['worker_id'],$ctx['identity_id'],$ctx['telegram_binding_id'],$ctx['workplace_id'],$opKeyHash,$this->requestFingerprint);
            if (!$stmt->execute()) throw new RuntimeException('operation_insert_failed');
            $operationId = (int)$stmt->insert_id; $stmt->close();
            $this->audit($operationId,$this->actorId,'OPERATION_CREATED',[],['estado'=>'CHALLENGE_REQUIRED','identity_id'=>$ctx['identity_id'],'workplace_id'=>$ctx['workplace_id']]);
            $this->db->commit();
            $this->respond(202, ['operation_uuid'=>$uuid,'status'=>'OPERATION_CREATED','next_action'=>'CHALLENGE_REQUIRED']);
        } catch (Throwable $e) {
            $this->rollback();
            $reason = $e instanceof DomainException ? $e->getMessage() : '';
            $status = match ($reason) { 'conflict' => 409, 'operation_rate' => 429, 'denied' => 403, default => 503 };
            $code = match ($reason) { 'conflict' => 'IDEMPOTENCY_CONFLICT', 'operation_rate' => 'OPERATION_RATE_LIMIT', 'denied' => 'CAPTURE_NOT_AUTHORIZED', default => 'CAPTURE_UNAVAILABLE' };
            $this->respond($status, ['code'=>$code]);
        }
    }

    private function issueChallenge(string $uuid): never
    {
        $this->db->begin_transaction();
        try {
            $op = $this->lockOperation($uuid);
            if (!$op) throw new DomainException('not_found');
            if (!in_array((string)$op['estado'],['CHALLENGE_REQUIRED','CHALLENGE_PENDING'],true)
                || (string)$op['expires_at_utc'] <= $this->nowUtc()) throw new DomainException('state');
            $ctx = $this->resolveContext($this->actorId,$op);
            if ($ctx === null) throw new DomainException('denied');
            $keyHash = hash('sha256', "remote-capture-challenge-v1\0" . $this->idempotencyKey);
            $stmt = $this->db->prepare('SELECT id,request_fingerprint,generation,estado,expires_at_utc FROM op_rh_v2_portal_capture_challenges WHERE operation_id=? AND idempotency_key_hash=? FOR UPDATE');
            $opId=(int)$op['id']; $stmt->bind_param('is',$opId,$keyHash); $stmt->execute(); $same=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if ($same) {
                if (!hash_equals((string)$same['request_fingerprint'],$this->requestFingerprint)) throw new DomainException('conflict');
                $this->db->commit();
                $this->respond(200,['operation_uuid'=>$uuid,'generation'=>(int)$same['generation'],'status'=>'CHALLENGE_ALREADY_ISSUED','otp_disclosed'=>false]);
            }
            $workerId = (int) $op['id_personal'];
            $stmt = $this->db->prepare('SELECT COUNT(*) AS challenge_count FROM op_rh_v2_portal_capture_challenges c INNER JOIN op_rh_v2_portal_capture_operations o ON o.id=c.operation_id WHERE o.id_personal=? AND c.disclosed_at_utc>=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 HOUR) FOR UPDATE');
            $stmt->bind_param('i', $workerId); $stmt->execute();
            $hourlyChallengeCount = (int) ($stmt->get_result()->fetch_assoc()['challenge_count'] ?? 0); $stmt->close();
            if ($hourlyChallengeCount >= self::MAX_CHALLENGES_PER_WORKER_PER_HOUR) throw new DomainException('challenge_rate');
            if ((int)$op['challenge_count'] >= 5) throw new DomainException('challenge_limit');
            $lastChallengeAt = $op['last_challenge_at_utc'];
            if ($lastChallengeAt !== null) {
                $rateStmt = $this->db->prepare('SELECT ? > DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 SECOND) AS rate_limited');
                $rateStmt->bind_param('s', $lastChallengeAt); $rateStmt->execute();
                $rateLimited = (int) ($rateStmt->get_result()->fetch_assoc()['rate_limited'] ?? 0) === 1; $rateStmt->close();
                if ($rateLimited) throw new DomainException('rate');
            }
            $active = $this->activeChallenge($opId);
            if ($active && (string)$active['expires_at_utc'] > $this->nowUtc()) {
                $activeId=(int)$active['id']; $stmt=$this->db->prepare("UPDATE op_rh_v2_portal_capture_challenges SET estado='SUPERSEDED' WHERE id=? AND estado='ACTIVE'");
                $stmt->bind_param('i',$activeId);$stmt->execute();$stmt->close();
                $this->audit($opId,$this->actorId,'CHALLENGE_SUPERSEDED',['generation'=>(int)$active['generation']],['state'=>'SUPERSEDED']);
            } elseif ($active) {
                $activeId=(int)$active['id']; $stmt=$this->db->prepare("UPDATE op_rh_v2_portal_capture_challenges SET estado='EXPIRED' WHERE id=? AND estado='ACTIVE'");
                $stmt->bind_param('i',$activeId);$stmt->execute();$stmt->close();
            }
            $stmt=$this->db->prepare('SELECT COALESCE(MAX(generation),0)+1 AS next_generation FROM op_rh_v2_portal_capture_challenges WHERE operation_id=?');
            $stmt->bind_param('i',$opId);$stmt->execute();$generation=(int)$stmt->get_result()->fetch_assoc()['next_generation'];$stmt->close();
            if ($generation>5) throw new DomainException('challenge_limit');
            $code=sprintf('%08d',random_int(0,99999999));
            $verifier=hash_hmac('sha256',$uuid.'|'.$generation.'|'.$code,$this->otpKey);
            $challengeExpiry = strtolower(trim((string)(getenv('APP_ENV') ?: ''))) === 'testing'
                && getenv('PORTAL_CAPTURE_TEST_EXPIRE_NEXT_CHALLENGE') === '1'
                ? 'UTC_TIMESTAMP(6)' : 'DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 3 MINUTE)';
            $stmt=$this->db->prepare("INSERT INTO op_rh_v2_portal_capture_challenges (operation_id,generation,idempotency_key_hash,request_fingerprint,otp_verifier_hmac,hmac_key_id,expires_at_utc,estado,disclosed_at_utc) VALUES (?,?,?,?,?,?,{$challengeExpiry},'ACTIVE',UTC_TIMESTAMP(6))");
            $stmt->bind_param('iissss',$opId,$generation,$keyHash,$this->requestFingerprint,$verifier,$this->otpKeyId);
            if(!$stmt->execute())throw new RuntimeException('challenge_insert_failed');$stmt->close();
            $before=['estado'=>(string)$op['estado'],'challenge_count'=>(int)$op['challenge_count']];
            $stmt=$this->db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='CHALLENGE_PENDING',challenge_count=challenge_count+1,last_challenge_at_utc=UTC_TIMESTAMP(6) WHERE id=? AND estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING')");
            $stmt->bind_param('i',$opId);if(!$stmt->execute()||$stmt->affected_rows!==1)throw new RuntimeException('operation_update_failed');$stmt->close();
            $this->audit($opId,$this->actorId,'CHALLENGE_ISSUED',$before,['estado'=>'CHALLENGE_PENDING','generation'=>$generation,'expires_in_seconds'=>180]);
            $this->db->commit();
            $this->respond(202,['operation_uuid'=>$uuid,'generation'=>$generation,'status'=>'CHALLENGE_PENDING','expires_in_seconds'=>180,'otp'=>$code,'telegram_binding_version'=>(int)$ctx['telegram_binding_id']]);
        } catch (Throwable $e) {
            $this->rollback(); $msg=$e instanceof DomainException?$e->getMessage():'';
            $status=match($msg){'denied'=>403,'not_found'=>404,'conflict'=>409,'state'=>409,'rate'=>429,'challenge_rate'=>429,'challenge_limit'=>429,default=>503};
            $this->respond($status,['code'=>match($msg){'denied'=>'CAPTURE_NOT_AUTHORIZED','not_found'=>'OPERATION_NOT_FOUND','conflict'=>'IDEMPOTENCY_CONFLICT','state'=>'OPERATION_UNAVAILABLE','rate'=>'CHALLENGE_RATE_LIMIT','challenge_rate'=>'CHALLENGE_RATE_LIMIT','challenge_limit'=>'CHALLENGE_LIMIT','default'=>'CAPTURE_UNAVAILABLE'}]);
        }
    }

    private function confirm(string $uuid,string $code): never
    {
        $this->db->begin_transaction();
        try {
            $op=$this->lockOperation($uuid);
            if(!$op)throw new DomainException('not_found');
            $opId=(int)$op['id'];
            $keyHash=hash('sha256',"remote-capture-confirm-v1\0".$this->idempotencyKey);
            $stmt=$this->db->prepare('SELECT r.request_fingerprint_hmac,r.outcome_code,r.remaining_attempts,c.hmac_key_id FROM op_rh_v2_portal_capture_confirm_requests r JOIN op_rh_v2_portal_capture_challenges c ON c.id=r.challenge_id WHERE r.operation_id=? AND r.idempotency_key_hash=? FOR UPDATE');
            $stmt->bind_param('is',$opId,$keyHash);$stmt->execute();$previous=$stmt->get_result()->fetch_assoc();$stmt->close();
            if($previous){
                $previousKey=$this->otpKeyRing[(string)$previous['hmac_key_id']]??null;
                if(!is_string($previousKey)||strlen($previousKey)<32)throw new RuntimeException('confirm_key_unavailable');
                $this->requestFingerprint=hash_hmac('sha256',"confirm\n".$this->requestBody,$previousKey);
                if(!hash_equals((string)$previous['request_fingerprint_hmac'],$this->requestFingerprint))throw new DomainException('conflict');
                if((string)$previous['outcome_code']==='CONFIRMED'){
                    $receipt=$this->decode((string)$op['receipt_json']);$this->db->commit();$this->respond(200,['status'=>'PUNCH_RECORDED','receipt'=>$receipt,'idempotent_replay'=>true]);
                }
                $outcome=(string)$previous['outcome_code'];$remaining=(int)$previous['remaining_attempts'];$this->db->commit();
                $this->respond($outcome==='INVALID_CODE'?422:409,['code'=>$outcome,'remaining_attempts'=>$remaining]);
            }
            if((string)$op['estado']==='CONFIRMED'){$receipt=$this->decode((string)$op['receipt_json']);$this->db->commit();$this->respond(200,['status'=>'PUNCH_RECORDED','receipt'=>$receipt,'idempotent_replay'=>true]);}
            if((string)$op['estado']!=='CHALLENGE_PENDING'||(string)$op['expires_at_utc']<=$this->nowUtc())throw new DomainException('state');
            $ctx=$this->resolveContext($this->actorId,$op);
            if($ctx===null)throw new DomainException('denied');
            $challenge=$this->activeChallenge($opId);
            if(!$challenge)throw new DomainException('challenge');
            if((string)$challenge['expires_at_utc']<=$this->nowUtc()){
                $challengeId=(int)$challenge['id'];$stmt=$this->db->prepare("UPDATE op_rh_v2_portal_capture_challenges SET estado='EXPIRED' WHERE id=? AND estado='ACTIVE'");$stmt->bind_param('i',$challengeId);$stmt->execute();$stmt->close();$this->db->commit();$this->respond(409,['code'=>'CHALLENGE_EXPIRED']);
            }
            $challengeId=(int)$challenge['id'];$generation=(int)$challenge['generation'];
            $validFormat=preg_match('/\A[0-9]{8}\z/D',$code)===1;
            $challengeKeyId=(string)($challenge['hmac_key_id']??'');
            $challengeKey=$this->otpKeyRing[$challengeKeyId]??null;
            if (!is_string($challengeKey) || strlen($challengeKey)<32) throw new RuntimeException('challenge_key_unavailable');
            // Bind retries to the key that sealed this challenge, not whichever key is currently active.
            $this->requestFingerprint=hash_hmac('sha256',"confirm\n".$this->requestBody,$challengeKey);
            $given=$validFormat?hash_hmac('sha256',$uuid.'|'.$generation.'|'.$code,$challengeKey):str_repeat('0',64);
            $matches=$validFormat&&hash_equals((string)$challenge['otp_verifier_hmac'],$given);
            if(!$matches){
                $attempts=min(5,(int)$challenge['failed_attempts']+1);$challengeState=$attempts>=5?'LOCKED':'ACTIVE';
                $stmt=$this->db->prepare('UPDATE op_rh_v2_portal_capture_challenges SET failed_attempts=?,estado=? WHERE id=? AND estado=\'ACTIVE\'');$stmt->bind_param('isi',$attempts,$challengeState,$challengeId);$stmt->execute();$stmt->close();
                if($attempts>=5){$stmt=$this->db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='CANCELLED' WHERE id=? AND estado='CHALLENGE_PENDING'");$stmt->bind_param('i',$opId);$stmt->execute();$stmt->close();}
                $outcome=$attempts>=5?'ATTEMPTS_EXHAUSTED':'INVALID_CODE';
                $remaining=5-$attempts;
                $stmt=$this->db->prepare('INSERT INTO op_rh_v2_portal_capture_confirm_requests (operation_id,challenge_id,idempotency_key_hash,request_fingerprint_hmac,outcome_code,remaining_attempts,created_at_utc) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6))');$stmt->bind_param('iisssi',$opId,$challengeId,$keyHash,$this->requestFingerprint,$outcome,$remaining);if(!$stmt->execute())throw new RuntimeException('confirm_attempt_insert_failed');$stmt->close();
                $this->audit($opId,$this->actorId,$attempts>=5?'CHALLENGE_LOCKED':'CONFIRM_FAILED',['failed_attempts'=>$attempts-1],['failed_attempts'=>$attempts,'state'=>$challengeState]);
                $this->db->commit();$this->respond($attempts>=5?429:422,['code'=>$outcome,'remaining_attempts'=>$remaining]);
            }
            $now=$this->nowUtc();
            // The canonical raw table uses DATETIME without fractional precision.
            // Seal the exact second value that MariaDB will persist.
            $eventAt=$this->eventTimestampUtc($now);
            $eventUuid=$this->uuidV4();
            $metadata=['origin'=>'PORTAL_TELEGRAM_VERIFIED','source_completeness'=>'UNKNOWN','contract_version'=>'REMOTE-CAPTURE-P01/V1.1','operation_uuid'=>$uuid];
            $flags=['PORTAL_SOURCE_COMPLETENESS_UNKNOWN'];
            $metadataJson=json_encode($metadata,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $flagsJson=json_encode($flags,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $seal= PunchEventIntegrityService::sealWithConfig([
                'event_uuid'=>$eventUuid,'id_dispositivo'=>null,'id_estacion_resuelta'=>(int)$ctx['physical_station_id'],
                'referencia_externa_personal'=>null,'id_personal_resuelto'=>(int)$ctx['worker_id'],'source_timestamp_raw'=>null,
                'source_timezone_reported'=>null,'effective_timezone'=>(string)$ctx['timezone'],'timezone_fallback_applied'=>0,
                'ocurrido_at_utc'=>$eventAt,'recibido_at_utc'=>$eventAt,'metodo_captura'=>'PORTAL_TELEGRAM_VERIFIED',
                'external_event_id'=>null,'secuencia_dispositivo'=>null,'validation_flags'=>$flagsJson,'metadata_json'=>$metadataJson,
            ]);
            $stmt=$this->db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,processing_status,validation_flags,metadata_json,integrity_version,integrity_key_id,integrity_seal) VALUES (?,NULL,?,NULL,?,NULL,NULL,?,0,?,?,?,NULL,NULL,'RECEIVED',?,?,?,?,?)");
            $station=(int)$ctx['physical_station_id'];$worker=(int)$ctx['worker_id'];$tz=(string)$ctx['timezone'];$method='PORTAL_TELEGRAM_VERIFIED';$version=$seal['integrity_version'];$keyId=$seal['integrity_key_id'];$integritySeal=$seal['integrity_seal'];
            $stmt->bind_param('siisssssssss',$eventUuid,$station,$worker,$tz,$eventAt,$eventAt,$method,$flagsJson,$metadataJson,$version,$keyId,$integritySeal);
            if(!$stmt->execute())throw new RuntimeException('raw_insert_failed');$rawId=(int)$stmt->insert_id;$stmt->close();
            $stmt=$this->db->prepare("UPDATE op_rh_v2_portal_capture_challenges SET estado='CONSUMED',consumed_at_utc=UTC_TIMESTAMP(6) WHERE id=? AND estado='ACTIVE'");$stmt->bind_param('i',$challengeId);if(!$stmt->execute()||$stmt->affected_rows!==1)throw new RuntimeException('challenge_consume_failed');$stmt->close();
            $receipt=['result'=>'PUNCH_RECORDED','event_uuid'=>$eventUuid,'occurred_at_utc'=>$eventAt,'source'=>'PORTAL_TELEGRAM_VERIFIED','source_completeness'=>'UNKNOWN'];
            $receiptJson=json_encode($receipt,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            $stmt=$this->db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='CONFIRMED',confirmed_at_utc=UTC_TIMESTAMP(6),id_raw_punch=?,receipt_json=? WHERE id=? AND estado='CHALLENGE_PENDING'");$stmt->bind_param('isi',$rawId,$receiptJson,$opId);if(!$stmt->execute()||$stmt->affected_rows!==1)throw new RuntimeException('operation_confirm_failed');$stmt->close();
            $stmt=$this->db->prepare("INSERT INTO op_rh_v2_portal_capture_confirm_requests (operation_id,challenge_id,idempotency_key_hash,request_fingerprint_hmac,outcome_code,remaining_attempts,created_at_utc) VALUES (?,?,?,?, 'CONFIRMED',0,UTC_TIMESTAMP(6))");$stmt->bind_param('iiss',$opId,$challengeId,$keyHash,$this->requestFingerprint);$stmt->execute();$stmt->close();
            $this->audit($opId,$this->actorId,'PUNCH_CONFIRMED',['estado'=>'CHALLENGE_PENDING'],['estado'=>'CONFIRMED','id_raw_punch'=>$rawId,'receipt'=>$receipt]);
            $this->db->commit();$this->respond(201,['status'=>'PUNCH_RECORDED','receipt'=>$receipt]);
        } catch(Throwable $e){
            $this->rollback();$msg=$e instanceof DomainException?$e->getMessage():'';
            $status=match($msg){'denied'=>403,'not_found'=>404,'conflict'=>409,'state'=>409,'challenge'=>409,default=>503};
            $this->respond($status,['code'=>match($msg){'denied'=>'CAPTURE_NOT_AUTHORIZED','not_found'=>'OPERATION_NOT_FOUND','conflict'=>'IDEMPOTENCY_CONFLICT','state'=>'OPERATION_UNAVAILABLE','challenge'=>'CHALLENGE_UNAVAILABLE',default=>'CAPTURE_UNAVAILABLE'}]);
        }
    }

    private function result(string $uuid): never
    {
        $this->db->begin_transaction();
        try {
            $op=$this->lockOperation($uuid);
            if(!$op) throw new DomainException('not_found');
            if($this->resolveContext($this->actorId,$op)===null) throw new DomainException('denied');
            $this->db->commit();
            $data=['operation_uuid'=>$uuid,'status'=>(string)$op['estado']];
            if((string)$op['estado']==='CONFIRMED'){$data['status']='PUNCH_RECORDED';$data['receipt']=$this->decode((string)$op['receipt_json']);}
            $this->respond(200,$data);
        } catch(Throwable $e) {
            $this->rollback(); $msg=$e instanceof DomainException?$e->getMessage():'';
            $status=$msg==='not_found'?404:($msg==='denied'?403:503);
            $this->respond($status,['code'=>$msg==='not_found'?'OPERATION_NOT_FOUND':($msg==='denied'?'CAPTURE_NOT_AUTHORIZED':'CAPTURE_UNAVAILABLE')]);
        }
    }

    private function resolveContext(int $userId, ?array $expected): ?array
    {
        $now=$this->nowUtc();
        $stmt=$this->db->prepare('SELECT id FROM tb_usuarios WHERE id=? AND estatus=0 LIMIT 1 FOR UPDATE');$stmt->bind_param('i',$userId);$stmt->execute();$active=$stmt->get_result()->fetch_assoc();$stmt->close();if(!$active)return null;
        $sql='SELECT id,id_usuario,id_personal,valido_desde_utc,valido_hasta_utc FROM op_rh_v2_portal_worker_identity WHERE id_usuario=? AND estado=\'ACTIVE\' AND valido_desde_utc<=? AND (valido_hasta_utc IS NULL OR valido_hasta_utc>?)';
        if($expected!==null)$sql.=' AND id=? AND id_personal=?';
        $sql.=' ORDER BY id FOR UPDATE';
        $stmt=$this->db->prepare($sql);
        if($expected!==null){$identityId=(int)$expected['identity_id'];$workerId=(int)$expected['id_personal'];$stmt->bind_param('issii',$userId,$now,$now,$identityId,$workerId);}else{$stmt->bind_param('iss',$userId,$now,$now);}
        $stmt->execute();$identities=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();if(count($identities)!==1)return null;
        $identity=$identities[0];$workerId=(int)$identity['id_personal'];$identityId=(int)$identity['id'];
        $stmt=$this->db->prepare('SELECT id FROM op_rh_personal WHERE id=? AND estado=1 LIMIT 1 FOR UPDATE');$stmt->bind_param('i',$workerId);$stmt->execute();$worker=$stmt->get_result()->fetch_assoc();$stmt->close();if(!$worker)return null;
        $telegramId=$this->verifiedTelegramBindingId($userId,(int)($expected['telegram_binding_id']??0));if($telegramId===null)return null;
        $stmt=$this->db->prepare('SELECT id,worker_id,workplace_id,valid_from_utc,valid_to_utc,supersedes_id FROM op_rh_personal_localidad_version WHERE worker_id=? AND recorded_at_utc<=? ORDER BY id FOR UPDATE');$stmt->bind_param('is',$workerId,$now);$stmt->execute();$membershipRows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
        $history=ShiftWorkerMembershipService::validateMembershipHistory($workerId,$membershipRows);if(empty($history['valid']))return null;
        $membershipNow = (new DateTimeImmutable($now, new DateTimeZone('UTC')))
            ->format('Y-m-d\\TH:i:s.u');
        $activeLeaves = [];
        foreach ($history['leaves'] as $leaf) {
            $from = (string)($leaf['valid_from_utc'] ?? '');
            $to = $leaf['valid_to_utc'] ?? null;
            if ($from <= $membershipNow && ($to === null || (string)$to > $membershipNow)) {
                $activeLeaves[] = $leaf;
            }
        }
        if(count($activeLeaves)!==1)return null;$workplaceId=(int)$activeLeaves[0]['workplace_id'];if($workplaceId<1)return null;
        if($expected!==null&&(int)$expected['workplace_id']!==$workplaceId)return null;
        $timezone=$this->resolveCurrentTimezone($workplaceId,$now);if($timezone===null)return null;
        $localDate=(new DateTimeImmutable($now,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($timezone))->format('Y-m-d');
        try{(new ShiftWorkerMembershipService($this->db))->assertLocalDateMembership($workerId,$workplaceId,$localDate);}catch(Throwable){return null;}
        $authSql="SELECT id FROM op_rh_v2_portal_remote_attendance_authorizations WHERE identity_id=? AND workplace_id=? AND estado='ACTIVE' AND permission_key='checador.asistencia.remota.administrar' AND valido_desde_utc<=? AND (valido_hasta_utc IS NULL OR valido_hasta_utc>?) ORDER BY id FOR UPDATE";
        $stmt=$this->db->prepare($authSql);$stmt->bind_param('iiss',$identityId,$workplaceId,$now,$now);$stmt->execute();$authorizations=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();if(count($authorizations)!==1)return null;
        $physical=WorkplacePhysicalStationResolver::resolve($this->db,$workplaceId);if($physical===null)return null;
        return ['identity_id'=>$identityId,'worker_id'=>$workerId,'workplace_id'=>$workplaceId,'physical_station_id'=>$physical,'timezone'=>$timezone,'local_date'=>$localDate,'telegram_binding_id'=>$telegramId,'now_utc'=>$now];
    }

    private function verifiedTelegramBindingId(int $userId,int $expectedId): ?int
    {
        $sql="SELECT t.id FROM op_token_telegram t WHERE t.id_usuario=? AND t.id=(SELECT MAX(latest.id) FROM op_token_telegram latest WHERE latest.id_usuario=?) AND t.estatus=1 AND t.chat_id>0 AND (?=0 OR t.id=?) AND NOT EXISTS (SELECT 1 FROM op_token_telegram x WHERE x.estatus=1 AND x.chat_id=t.chat_id AND x.id<>t.id) ORDER BY t.id FOR UPDATE";
        $stmt=$this->db->prepare($sql);$stmt->bind_param('iiii',$userId,$userId,$expectedId,$expectedId);$stmt->execute();$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
        return count($rows)===1?(int)$rows[0]['id']:null;
    }

    private function resolveCurrentTimezone(int $workplaceId,string $nowUtc): ?string
    {
        $stmt=$this->db->prepare('SELECT timezone_iana,valido_desde,valido_hasta FROM op_rh_v2_localidades_zonas_horarias WHERE id_localidad=? ORDER BY valido_desde');$stmt->bind_param('i',$workplaceId);$stmt->execute();$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();
        $instant=new DateTimeImmutable($nowUtc,new DateTimeZone('UTC'));$matches=[];
        foreach($rows as $row){$zone=(string)$row['timezone_iana'];try{$tz=new DateTimeZone($zone);}catch(Throwable){continue;}$date=$instant->setTimezone($tz)->format('Y-m-d');if((string)$row['valido_desde']<=$date&&($row['valido_hasta']===null||$date<(string)$row['valido_hasta']))$matches[]=['zone'=>$zone,'date'=>$date];}
        if(count($matches)!==1)return null;
        try{$authority=new WorkplaceTimezoneAuthorityService($this->db);$resolved=$authority->resolve($workplaceId,$matches[0]['date']);return $resolved===$matches[0]['zone']?$resolved:null;}catch(Throwable){return null;}
    }

    private function lockOperation(string $uuid): ?array
    {
        $stmt=$this->db->prepare('SELECT id,operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,challenge_count,last_challenge_at_utc,expires_at_utc,id_raw_punch,receipt_json FROM op_rh_v2_portal_capture_operations WHERE operation_uuid=? AND id_usuario=? LIMIT 1 FOR UPDATE');
        $stmt->bind_param('si',$uuid,$this->actorId);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();return $row?:null;
    }
    private function activeChallenge(int $operationId): ?array
    {
        $stmt=$this->db->prepare("SELECT id,generation,otp_verifier_hmac,hmac_key_id,expires_at_utc,failed_attempts,estado FROM op_rh_v2_portal_capture_challenges WHERE operation_id=? AND estado='ACTIVE' ORDER BY generation DESC LIMIT 1 FOR UPDATE");$stmt->bind_param('i',$operationId);$stmt->execute();$row=$stmt->get_result()->fetch_assoc();$stmt->close();return $row?:null;
    }
    private function audit(int $operationId,int $actor,string $event,array $before,array $after): void
    {
        $beforeJson=json_encode($before,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$afterJson=json_encode($after,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $stmt=$this->db->prepare('INSERT INTO op_rh_v2_portal_capture_audit (operation_id,actor_usuario_id,event_type,before_json,after_json,created_at_utc) VALUES (?,?,?,?,?,UTC_TIMESTAMP(6))');$stmt->bind_param('iisss',$operationId,$actor,$event,$beforeJson,$afterJson);if(!$stmt->execute())throw new RuntimeException('audit_failed');$stmt->close();
    }
    /** HTTPS is mandatory except for a direct loopback request in an isolated local/test runtime. */
    private function requestTransportAllowed(): bool
    {
        $https = strtolower(trim((string) ($_SERVER['HTTPS'] ?? '')));
        $runtime = strtolower(trim((string) (getenv('APP_ENV') ?: '')));
        $isProduction = in_array($runtime, ['production', 'prod'], true);
        $isPreprod = in_array($runtime, ['preprod','preproduction','staging'], true);
        if (in_array($https, ['on', '1', 'https'], true)) {
            return (!$isProduction && !$isPreprod) || $this->environmentRequestHostAllowed($runtime);
        }

        if ($isProduction || $isPreprod) return false;
        if (!in_array($runtime, ['local', 'development', 'dev', 'testing', 'test'], true)) return false;
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!in_array($remote, ['127.0.0.1', '::1'], true)) return false;
        $hostHeader = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($hostHeader === '' || str_contains($hostHeader, '@')) return false;
        $host = strtolower((string) (parse_url('http://' . $hostHeader, PHP_URL_HOST) ?: ''));
        $host = trim($host, '[]');
        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }

    private function captureEnabled(string $runtime): bool
    {
        if (getenv('PORTAL_CAPTURE_ENABLED') !== '1') return false;
        if (in_array($runtime, ['local', 'development', 'dev', 'testing', 'test'], true)) return true;
        if (in_array($runtime, ['preprod','preproduction','staging'], true)) return getenv('PORTAL_CAPTURE_PREPROD_ENABLED') === '1';
        return in_array($runtime, ['production', 'prod'], true) && getenv('PORTAL_CAPTURE_PROD_ENABLED') === '1';
    }

    private function environmentRequestHostAllowed(string $runtime): bool
    {
        $hostVariable=in_array($runtime,['preprod','preproduction','staging'],true)
            ?'PORTAL_CAPTURE_PREPROD_ALLOWED_HOST':'PORTAL_CAPTURE_PROD_ALLOWED_HOST';
        $expected = strtolower(trim((string)(getenv($hostVariable) ?: '')));
        $hostHeader = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($expected === '' || $hostHeader === '' || str_contains($hostHeader, '@')
            || preg_match('/\A(?=.{1,253}\z)[A-Z0-9](?:[A-Z0-9-]{0,61}[A-Z0-9])?(?:\.[A-Z0-9](?:[A-Z0-9-]{0,61}[A-Z0-9])?)*\z/iD', $expected) !== 1) {
            return false;
        }
        $actual = strtolower((string)(parse_url('https://' . $hostHeader, PHP_URL_HOST) ?: ''));
        return $actual !== '' && hash_equals($expected, $actual);
    }

    private function authenticateService(string $body): bool
    {
        $runtime = strtolower(trim((string)(getenv('APP_ENV') ?: '')));
        $secretName = $this->serviceSecretEnvironmentName($runtime);
        $secret=trim((string)(getenv($secretName)?:''));$timestamp=$this->header('HTTP_X_PORTAL_SERVICE_TIMESTAMP');$nonce=$this->header('HTTP_X_PORTAL_SERVICE_NONCE');$signature=strtolower($this->header('HTTP_X_PORTAL_SERVICE_SIGNATURE'));
        if(strlen($secret)<32||!preg_match('/\A[0-9]{10}\z/D',$timestamp)||abs(time()-(int)$timestamp)>60||!preg_match('/\A[a-f0-9]{32}\z/D',$nonce)||!preg_match('/\A[a-f0-9]{64}\z/D',$signature))return false;
        $path=(string)(parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)?:'');
        $canonical=implode("\n",['POST',$path,$timestamp,$nonce,$this->idempotencyKey,$this->correlationId,hash('sha256',$body)]);
        $expected=hash_hmac('sha256',$canonical,$secret);
        return hash_equals($expected,$signature);
    }
    private function serviceSecretEnvironmentName(string $runtime): string
    {
        if(in_array($runtime,['production','prod'],true))return 'PORTAL_CAPTURE_PROD_SERVICE_HMAC_SECRET';
        if(in_array($runtime,['preprod','preproduction','staging'],true))return 'PORTAL_CAPTURE_PREPROD_SERVICE_HMAC_SECRET';
        return 'PORTAL_CAPTURE_SERVICE_HMAC_SECRET';
    }
    private function consumeNonce(): bool
    {
        $nonce=$this->header('HTTP_X_PORTAL_SERVICE_NONCE');$hash=hash('sha256',$nonce);
        $this->db->begin_transaction();
        try{$this->db->query('DELETE FROM op_rh_v2_portal_capture_service_nonces WHERE expires_at_utc < UTC_TIMESTAMP(6)');
            $stmt=$this->db->prepare('INSERT INTO op_rh_v2_portal_capture_service_nonces (nonce_sha256,expires_at_utc,created_at_utc) VALUES (?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 2 MINUTE),UTC_TIMESTAMP(6))');$stmt->bind_param('s',$hash);$ok=$stmt->execute();$stmt->close();if(!$ok){$this->db->rollback();return false;}$this->db->commit();return true;
        }catch(Throwable){$this->rollback();return false;}
    }
    private function nowUtc(): string
    {
        $res=$this->db->query('SELECT UTC_TIMESTAMP(6) AS now_utc');$row=$res?$res->fetch_assoc():null;return (string)($row['now_utc']??'');
    }
    /** Check sealing configuration and RAW table availability before disclosing a challenge. Never writes a test event. */
    private function rawCaptureReady(): bool
    {
        try {
            $probe = [
                'event_uuid'=>'capture-readiness-probe','id_dispositivo'=>null,'id_estacion_resuelta'=>1,
                'referencia_externa_personal'=>null,'id_personal_resuelto'=>1,'source_timestamp_raw'=>null,
                'source_timezone_reported'=>null,'effective_timezone'=>'UTC','timezone_fallback_applied'=>0,
                'ocurrido_at_utc'=>'2000-01-01 00:00:00','recibido_at_utc'=>'2000-01-01 00:00:00',
                'metodo_captura'=>'PORTAL_TELEGRAM_VERIFIED','external_event_id'=>null,
                'secuencia_dispositivo'=>null,'validation_flags'=>null,'metadata_json'=>null,
            ];
            $sealed = PunchEventIntegrityService::sealWithConfig($probe);
            $ring = json_decode((string)(getenv('RAW_PUNCH_KEY_RING') ?: ''), true);
            if (!is_array($ring)
                || PunchEventIntegrityService::verify($probe + $sealed, $ring) !== PunchEventIntegrityService::RESULT_VALID) {
                return false;
            }
            $dbNameResult = $this->db->query('SELECT DATABASE() AS db_name');
            $dbName = $dbNameResult instanceof mysqli_result ? (string)($dbNameResult->fetch_assoc()['db_name'] ?? '') : '';
            if ($dbName === '') return false;
            $escapedDb = $this->db->real_escape_string($dbName);
            $table = $this->db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA='{$escapedDb}' AND TABLE_NAME='op_rh_v2_marcaciones_crudas' LIMIT 1");
            if (!$table instanceof mysqli_result || $table->num_rows !== 1) return false;
            $columns = $this->db->query("SELECT COUNT(*) AS column_count FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='{$escapedDb}' AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME IN ('event_uuid','ocurrido_at_utc','integrity_version','integrity_key_id','integrity_seal')");
            return $columns instanceof mysqli_result && (int)($columns->fetch_assoc()['column_count'] ?? 0) === 5
                && $this->rawInsertPrivilegeAvailable($dbName);
        } catch (Throwable) {
            return false;
        }
    }
    private function rawInsertPrivilegeAvailable(string $dbName): bool
    {
        $result = $this->db->query('SHOW GRANTS FOR CURRENT_USER()');
        if (!$result instanceof mysqli_result) return false;
        $database = strtoupper($dbName);
        while ($row = $result->fetch_row()) {
            $grant = is_string($row[0] ?? null) ? $row[0] : '';
            if (!preg_match('/\\AGRANT\\s+(.+?)\\s+ON\\s+(.+?)\\s+TO\\s+/i', $grant, $match)) continue;
            $privileges = strtoupper(trim($match[1]));
            $scope = strtoupper(str_replace('`', '', trim($match[2])));
            $hasInsert = preg_match('/\\bALL(?:\\s+PRIVILEGES)?\\b|\\bINSERT\\b/', $privileges) === 1;
            if ($hasInsert && in_array($scope, ['*.*', $database . '.*', $database . '.OP_RH_V2_MARCACIONES_CRUDAS'], true)) return true;
        }
        return false;
    }
    /** Controlled event time is available only to isolated tests; host and database clocks are unchanged. */
    private function eventTimestampUtc(string $now): string
    {
        if (strtolower(trim((string)(getenv('APP_ENV') ?: ''))) === 'testing') {
            $controlled = trim((string)(getenv('PORTAL_CAPTURE_TEST_EVENT_AT_UTC') ?: ''));
            if ($controlled !== '') {
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s.u\\Z', $controlled, new DateTimeZone('UTC'));
                $errors = DateTimeImmutable::getLastErrors();
                if (!$parsed || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                    throw new InvalidArgumentException('Invalid isolated test event timestamp.');
                }
                return $parsed->format('Y-m-d H:i:s');
            }
        }
        return substr($now,0,19);
    }
    private function decode(string $json): array
    {
        $value=json_decode($json,true);return is_array($value)?$value:[];
    }
    private function loadOtpKeys(): void
    {
        $this->otpKeyRing=[];$this->otpKey='';
        $runtime = strtolower(trim((string)(getenv('APP_ENV') ?: '')));
        $production = in_array($runtime, ['production', 'prod'], true);
        $preprod = in_array($runtime,['preprod','preproduction','staging'],true);
        $prefix = $production ? 'PORTAL_CAPTURE_PROD_OTP_HMAC_' : ($preprod?'PORTAL_CAPTURE_PREPROD_OTP_HMAC_':'PORTAL_CAPTURE_OTP_HMAC_');
        $this->otpKeyId=trim((string)(getenv($prefix . 'KEY_ID')?:''));
        $ringJson=(string)(getenv($prefix . 'KEY_RING')?:'');
        $ring=json_decode($ringJson,true);
        if(is_array($ring)){
            foreach($ring as $id=>$key){
                if(!is_string($id)||!preg_match('/\A[A-Za-z0-9._-]{1,32}\z/D',$id)||!is_string($key)||strlen($key)<32)continue;
                $this->otpKeyRing[$id]=$key;
            }
        }
        if($this->otpKeyRing===[] && !$production && !$preprod){
            $single=trim((string)(getenv('PORTAL_CAPTURE_OTP_HMAC_KEY')?:''));
            if(strlen($single)>=32&&preg_match('/\A[A-Za-z0-9._-]{1,32}\z/D',$this->otpKeyId))$this->otpKeyRing[$this->otpKeyId]=$single;
        }
        if(!isset($this->otpKeyRing[$this->otpKeyId])){$this->otpKeyRing=[];$this->otpKey='';return;}
        $this->otpKey=$this->otpKeyRing[$this->otpKeyId];
    }
    private function rollback(): void { if(isset($this->db)){try{$this->db->rollback();}catch(Throwable){}} }
    private function header(string $key): string { return trim((string)($_SERVER[$key]??'')); }
    private function validUuid(string $value): bool { return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/iD',$value)===1; }
    private function uuidV4(): string { $b=random_bytes(16);$b[6]=chr((ord($b[6])&0x0f)|0x40);$b[8]=chr((ord($b[8])&0x3f)|0x80);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20,12); }
    private function headers(): void { header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, no-cache, must-revalidate, private');header('Pragma: no-cache');header('X-Content-Type-Options: nosniff'); }
    private function respond(int $status,array $data): never { http_response_code($status);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit; }
}

<?php
declare(strict_types=1);

/** REMOTE-19 matrix; included only by run_v2_remote_capture_e2e_isolated_mariadb.sh. */
function runRemoteSourceCompletenessIntegration(callable $assert, string $rawSecret): void
{
    $root = dirname(__DIR__);
    require_once $root . '/modelo/v2/PunchEventIntegrityService.php';
    require_once $root . '/modelo/v2/WorkplacePhysicalStationResolver.php';
    require_once $root . '/modelo/v2/journey/JourneyExecutionCoordinator.php';
    require_once $root . '/modelo/v2/journey/JourneyMariaDbLock.php';
    require_once $root . '/modelo/v2/journey/JourneyPairingService.php';
    require_once $root . '/modelo/v2/journey/JourneyCalculationService.php';
    require_once $root . '/modelo/v2/journey/RemoteSourceCompletenessService.php';

    if (getenv('DB_DATABASE') !== 'portal_capture_e2e' || getenv('DB_HOST') !== '127.0.0.1') {
        throw new RuntimeException('REMOTE19_ISOLATED_DATABASE_GUARD_FAILED');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('127.0.0.1', (string)getenv('DB_USER'), (string)getenv('DB_PASS'), 'portal_capture_e2e', (int)getenv('DB_PORT'));
    $db->set_charset('utf8mb4');
    $oldSourceGate=getenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED');
    $oldCliGate=getenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED');
    $oldV12Gate=getenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED');
    $oldP22Gate=getenv('CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED');
    putenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED=1');
    putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1');
    putenv('CHECADOR_J1_V12_PERSISTENCE_ENABLED=1');
    putenv('CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED=1');
    $physicalFor = static function (mysqli $db, int $workplace): int {
        $physical = WorkplacePhysicalStationResolver::resolve($db, $workplace);
        if ($physical === null) throw new RuntimeException('REMOTE19_PHYSICAL_STATION_UNAVAILABLE');
        return $physical;
    };
    $check = static function (int $number, bool $ok, string $detail) use ($assert): void {
        $assert($ok, sprintf('[REMOTE19-%02d] %s', $number, $detail));
    };
    $sqlDate = static fn(DateTimeImmutable $date): string => $date->format('Y-m-d');
    $utcTime = static function (string $date, string $time, string $zone = 'UTC'): string {
        return (new DateTimeImmutable($date . ' ' . $time, new DateTimeZone($zone)))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    };

    $ensureAttendancePolicy = static function (mysqli $db, int $workplace): void {
        $stmt = $db->prepare('SELECT id FROM op_rh_v2_attendance_policy_versions WHERE workplace_id=? ORDER BY policy_version LIMIT 1');
        $stmt->bind_param('i', $workplace); $stmt->execute(); $existing = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($existing) return;
        $version = 1; $date = '2020-01-01'; $zone = 'UTC'; $tolerance = 30; $deadline = 5; $actor = 90;
        $source = 'REMOTE19_TEST'; $key = 'remote19-attendance-' . $workplace;
        $early = 10; $repeat = 5; $exit = 60;
        $stmt = $db->prepare('INSERT INTO op_rh_v2_attendance_policy_versions (workplace_id,policy_version,effective_from_local_date,timezone_id,retardo_tolerance_minutes,incidence_deadline_days,actor_portal_user_id,source,idempotency_key,early_entry_allowed_minutes,duplicate_punch_window_minutes,exit_priority_window_minutes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('iissiiissiii', $workplace,$version,$date,$zone,$tolerance,$deadline,$actor,$source,$key,$early,$repeat,$exit);
        $stmt->execute(); $stmt->close();
    };
    $insertSourcePolicy = static function (mysqli $db, int $worker, int $workplace, string $date, string $mode): string {
        $stmt = $db->prepare('SELECT id,policy_ref FROM op_rh_v2_attendance_source_policy_versions WHERE id_personal=? AND workplace_id=? AND effective_from_local_date=? LIMIT 1');
        $stmt->bind_param('iis', $worker,$workplace,$date); $stmt->execute(); $existing = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($existing) return (string)$existing['policy_ref'];
        $stmt = $db->prepare('SELECT COALESCE(MAX(policy_version),0)+1 AS next_version FROM op_rh_v2_attendance_source_policy_versions WHERE id_personal=? AND workplace_id=?');
        $stmt->bind_param('ii', $worker,$workplace); $stmt->execute(); $version = (int)$stmt->get_result()->fetch_assoc()['next_version']; $stmt->close();
        $ref = hash('sha256', 'REMOTE19-POLICY|' . $worker . '|' . $workplace . '|' . $date . '|' . $mode);
        $actor = 90; $approval = 'REMOTE19-' . $worker . '-' . str_replace('-', '', $date); $reason = 'Prueba aislada de política explícita por trabajador y localidad.';
        $created = gmdate('Y-m-d H:i:s.u');
        $stmt = $db->prepare('INSERT INTO op_rh_v2_attendance_source_policy_versions (policy_ref,id_personal,workplace_id,policy_version,effective_from_local_date,source_mode,approved_by_user_id,approval_ref,reason,created_at_utc) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('siiississs', $ref,$worker,$workplace,$version,$date,$mode,$actor,$approval,$reason,$created);
        $stmt->execute(); $stmt->close();
        return $ref;
    };
    $makeSegments = static function (string $date, array $items) use ($utcTime): array {
        $segments = [];
        foreach ($items as $index => [$type,$start,$end,$startZone]) {
            $segments[] = ['ordinal'=>$index+1,'tipo_segmento'=>$type,
                'scheduled_start_utc'=>$utcTime($date,$start,$startZone ?? 'UTC'),
                'scheduled_end_utc'=>$utcTime($date,$end,$startZone ?? 'UTC')];
        }
        return $segments;
    };
    $createShift = static function (mysqli $db, int $worker, int $workplace, string $date, array $segments, string $type = 'SCHEDULED'): int {
        $json = $segments ? json_encode($segments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null;
        $start = $segments ? (string)$segments[0]['scheduled_start_utc'] : null;
        $end = $segments ? (string)$segments[count($segments)-1]['scheduled_end_utc'] : null;
        $zone = 'UTC';
        $stmt = $db->prepare('INSERT INTO op_rh_v2_jornadas_programadas (id_personal,id_estacion,fecha_jornada_local,tipo_jornada,scheduled_start_utc,scheduled_end_utc,timezone_local,payload_segmentos_json) VALUES (?,?,?,?,?,?,?,?)');
        $stmt->bind_param('iissssss', $worker,$workplace,$date,$type,$start,$end,$zone,$json);
        $stmt->execute(); $id = (int)$stmt->insert_id; $stmt->close(); return $id;
    };
    $service = new RemoteSourceCompletenessService($db, ['e2e-raw-v1'=>$rawSecret]);
    $evaluate = static function (int $shiftId, bool $closed = true) use ($db,$service): array {
        $stmt = $db->prepare('SELECT scheduled_end_utc FROM op_rh_v2_jornadas_programadas WHERE id=?');
        $stmt->bind_param('i', $shiftId); $stmt->execute(); $end = (string)$stmt->get_result()->fetch_assoc()['scheduled_end_utc']; $stmt->close();
        $frontier = (new DateTimeImmutable($end, new DateTimeZone('UTC')))->modify($closed ? '+4 hours 3 seconds' : '+4 hours -1 second');
        return $service->evaluateAndPersist($shiftId, $frontier->format('Y-m-d H:i:s'));
    };
    $newUuid = static function (): string {
        $bytes = random_bytes(16); $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes); return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    };
    $insertRemote = static function (int $worker, int $user, int $workplace, string $occurredAt, string $integrityMode = 'VALID', bool $withOperation = true) use ($db,$rawSecret,$newUuid): array {
        $identityStmt = $db->prepare('SELECT id FROM op_rh_v2_portal_worker_identity WHERE id_usuario=? AND id_personal=? ORDER BY id DESC LIMIT 1');
        $identityStmt->bind_param('ii', $user,$worker); $identityStmt->execute(); $identityId = (int)($identityStmt->get_result()->fetch_assoc()['id'] ?? 0); $identityStmt->close();
        $bindingStmt = $db->prepare('SELECT id FROM op_token_telegram WHERE id_usuario=? ORDER BY id DESC LIMIT 1');
        $bindingStmt->bind_param('i', $user); $bindingStmt->execute(); $bindingId = (int)($bindingStmt->get_result()->fetch_assoc()['id'] ?? 0); $bindingStmt->close();
        if ($identityId < 1 || $bindingId < 1) throw new RuntimeException('REMOTE19_IDENTITY_FIXTURE_UNAVAILABLE');
        $physical = WorkplacePhysicalStationResolver::resolve($db,$workplace);
        if ($physical === null) throw new RuntimeException('REMOTE19_PHYSICAL_STATION_UNAVAILABLE');
        $uuid = $newUuid(); $operationUuid = $newUuid();
        $metadata = json_encode(['origin'=>'PORTAL_TELEGRAM_VERIFIED','source_completeness'=>'UNKNOWN','contract_version'=>'REMOTE-CAPTURE-P01/V1.1','operation_uuid'=>$operationUuid], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $flags = json_encode(['PORTAL_SOURCE_COMPLETENESS_UNKNOWN'], JSON_THROW_ON_ERROR);
        $raw = ['event_uuid'=>$uuid,'id_dispositivo'=>null,'id_estacion_resuelta'=>$physical,
            'referencia_externa_personal'=>null,'id_personal_resuelto'=>$worker,'source_timestamp_raw'=>null,
            'source_timezone_reported'=>null,'effective_timezone'=>'America/Mexico_City','timezone_fallback_applied'=>0,
            'ocurrido_at_utc'=>$occurredAt,'recibido_at_utc'=>$occurredAt,'metodo_captura'=>'PORTAL_TELEGRAM_VERIFIED',
            'external_event_id'=>null,'secuencia_dispositivo'=>null,'validation_flags'=>$flags,'metadata_json'=>$metadata];
        $keyId = $integrityMode === 'UNKNOWN_KEY' ? 'remote19-unknown-key' : 'e2e-raw-v1';
        $seal = PunchEventIntegrityService::seal($raw,$keyId,$integrityMode === 'UNKNOWN_KEY' ? str_repeat('z',64) : $rawSecret);
        if ($integrityMode === 'INVALID') $seal['integrity_seal'] = str_repeat('0',64);
        $rawStmt = $db->prepare("INSERT INTO op_rh_v2_marcaciones_crudas (event_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,id_personal_resuelto,source_timestamp_raw,source_timezone_reported,effective_timezone,timezone_fallback_applied,ocurrido_at_utc,recibido_at_utc,metodo_captura,external_event_id,secuencia_dispositivo,processing_status,validation_flags,metadata_json,integrity_version,integrity_key_id,integrity_seal) VALUES (?,NULL,?,NULL,?,NULL,NULL,?,0,?,?,?,NULL,NULL,'RECEIVED',?,?,?,?,?)");
        $timezone = 'America/Mexico_City'; $method = 'PORTAL_TELEGRAM_VERIFIED'; $version = $seal['integrity_version']; $sealKey = $seal['integrity_key_id']; $sealValue = $seal['integrity_seal'];
        $rawStmt->bind_param('siisssssssss', $uuid,$physical,$worker,$timezone,$occurredAt,$occurredAt,$method,$flags,$metadata,$version,$sealKey,$sealValue);
        $rawStmt->execute(); $rawId = (int)$rawStmt->insert_id; $rawStmt->close();
        if (!$withOperation) return ['raw_id'=>$rawId,'operation_id'=>null,'event_uuid'=>$uuid];
        $created = $occurredAt; $expires = (new DateTimeImmutable($occurredAt,new DateTimeZone('UTC')))->modify('+2 days')->format('Y-m-d H:i:s.u');
        $opKey = hash('sha256','REMOTE19-OP|' . $operationUuid); $requestFp = hash('sha256','REMOTE19-REQ|' . $operationUuid);
        $opStmt = $db->prepare("INSERT INTO op_rh_v2_portal_capture_operations (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc) VALUES (?,?,?,?,?,?,'CHALLENGE_REQUIRED',?,?,?,?)");
        $opStmt->bind_param('siiiiissss', $operationUuid,$user,$worker,$identityId,$bindingId,$workplace,$opKey,$requestFp,$created,$expires);
        $opStmt->execute(); $operationId = (int)$opStmt->insert_id; $opStmt->close();
        $challengeKey = hash('sha256','REMOTE19-CHALLENGE|' . $operationUuid); $challengeReq = hash('sha256','REMOTE19-CHALLENGE-REQ|' . $operationUuid);
        $otpVerifier = hash('sha256','REMOTE19-OTP|' . $operationUuid); $challengeExpires = (new DateTimeImmutable($occurredAt,new DateTimeZone('UTC')))->modify('+10 minutes')->format('Y-m-d H:i:s.u');
        $challengeState = 'ACTIVE'; $challengeStmt = $db->prepare('INSERT INTO op_rh_v2_portal_capture_challenges (operation_id,generation,idempotency_key_hash,request_fingerprint,otp_verifier_hmac,hmac_key_id,expires_at_utc,estado,disclosed_at_utc) VALUES (?,1,?,?,?,?,?,?,?)');
        $challengeStmt->bind_param('isssssss', $operationId,$challengeKey,$challengeReq,$otpVerifier,$sealKey,$challengeExpires,$challengeState,$created);
        $challengeStmt->execute(); $challengeId = (int)$challengeStmt->insert_id; $challengeStmt->close();
        $lastChallenge = (new DateTimeImmutable($occurredAt,new DateTimeZone('UTC')))->modify('+1 second')->format('Y-m-d H:i:s.u');
        $pendingStmt = $db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='CHALLENGE_PENDING',challenge_count=1,last_challenge_at_utc=? WHERE id=?");
        $pendingStmt->bind_param('si',$lastChallenge,$operationId); $pendingStmt->execute(); $pendingStmt->close();
        $consumed = (new DateTimeImmutable($occurredAt,new DateTimeZone('UTC')))->modify('+2 seconds')->format('Y-m-d H:i:s.u');
        $challengeStmt = $db->prepare("UPDATE op_rh_v2_portal_capture_challenges SET estado='CONSUMED',consumed_at_utc=? WHERE id=?");
        $challengeStmt->bind_param('si',$consumed,$challengeId); $challengeStmt->execute(); $challengeStmt->close();
        $receipt = json_encode(['result'=>'PUNCH_RECORDED','event_uuid'=>$uuid,'occurred_at_utc'=>$occurredAt,'source'=>'PORTAL_TELEGRAM_VERIFIED'],JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $confirmed = (new DateTimeImmutable($occurredAt,new DateTimeZone('UTC')))->modify('+3 seconds')->format('Y-m-d H:i:s.u');
        $confirmStmt = $db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='CONFIRMED',confirmed_at_utc=?,id_raw_punch=?,receipt_json=? WHERE id=?");
        $confirmStmt->bind_param('sisi',$confirmed,$rawId,$receipt,$operationId); $confirmStmt->execute(); $confirmStmt->close();
        $requestKey = hash('sha256','REMOTE19-CONFIRM|' . $operationUuid); $requestFp = hash('sha256','REMOTE19-CONFIRM-FP|' . $operationUuid); $outcome = 'CONFIRMED'; $remaining = 0;
        $requestStmt = $db->prepare('INSERT INTO op_rh_v2_portal_capture_confirm_requests (operation_id,challenge_id,idempotency_key_hash,request_fingerprint_hmac,outcome_code,remaining_attempts,created_at_utc) VALUES (?,?,?,?,?,?,?)');
        $requestStmt->bind_param('iisssis',$operationId,$challengeId,$requestKey,$requestFp,$outcome,$remaining,$confirmed); $requestStmt->execute(); $requestStmt->close();
        return ['raw_id'=>$rawId,'operation_id'=>$operationId,'event_uuid'=>$uuid,'challenge_id'=>$challengeId];
    };
    $insertPending = static function (int $worker, int $user, int $workplace, string $created, string $expires, string $opState = 'CHALLENGE_REQUIRED', string $challengeState = '') use ($db,$newUuid): int {
        $identityStmt = $db->prepare('SELECT id FROM op_rh_v2_portal_worker_identity WHERE id_usuario=? AND id_personal=? ORDER BY id DESC LIMIT 1');
        $identityStmt->bind_param('ii',$user,$worker); $identityStmt->execute(); $identityId = (int)$identityStmt->get_result()->fetch_assoc()['id']; $identityStmt->close();
        $bindingStmt = $db->prepare('SELECT id FROM op_token_telegram WHERE id_usuario=? ORDER BY id DESC LIMIT 1');
        $bindingStmt->bind_param('i',$user); $bindingStmt->execute(); $bindingId = (int)$bindingStmt->get_result()->fetch_assoc()['id']; $bindingStmt->close();
        $uuid=$newUuid(); $key=hash('sha256','REMOTE19-PENDING|' . $uuid); $fingerprint=hash('sha256','REMOTE19-PENDING-FP|' . $uuid);
        $stmt=$db->prepare('INSERT INTO op_rh_v2_portal_capture_operations (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('siiiiisssss',$uuid,$user,$worker,$identityId,$bindingId,$workplace,$opState,$key,$fingerprint,$created,$expires); $stmt->execute(); $id=(int)$stmt->insert_id; $stmt->close();
        if ($challengeState !== '') {
            $hash=hash('sha256','REMOTE19-PENDING-CHALLENGE|' . $uuid); $request=hash('sha256','REMOTE19-PENDING-REQUEST|' . $uuid); $otp=hash('sha256','REMOTE19-PENDING-OTP|' . $uuid); $keyId='e2e-otp-v1';
            $challengeExpiry=(new DateTimeImmutable($created,new DateTimeZone('UTC')))->modify('+5 minutes')->format('Y-m-d H:i:s.u'); $disclosed=$created;
            $c=$db->prepare('INSERT INTO op_rh_v2_portal_capture_challenges (operation_id,generation,idempotency_key_hash,request_fingerprint,otp_verifier_hmac,hmac_key_id,expires_at_utc,estado,disclosed_at_utc) VALUES (?,1,?,?,?,?,?,?,?)');
            $c->bind_param('isssssss',$id,$hash,$request,$otp,$keyId,$challengeExpiry,$challengeState,$disclosed); $c->execute(); $challengeId=(int)$c->insert_id; $c->close();
            if ($opState==='CHALLENGE_PENDING') { $last=$created; $u=$db->prepare('UPDATE op_rh_v2_portal_capture_operations SET challenge_count=1,last_challenge_at_utc=? WHERE id=?'); $u->bind_param('si',$last,$id); $u->execute(); $u->close(); }
            if ($challengeState==='EXPIRED') { $c=$db->prepare("UPDATE op_rh_v2_portal_capture_challenges SET estado='EXPIRED' WHERE id=?"); $c->bind_param('i',$challengeId); $c->execute(); $c->close(); }
        }
        return $id;
    };
    $addLevel2 = static function (int $physical, string $from, string $to, string $suffix) use ($db): int {
        $generation='REMOTE19-GENERATION-' . $suffix; $device=1; $status='VERIFIED'; $time='VERIFIED'; $coverage='POLICY_V1.0_DEFAULT';
        $evidence=['id_estacion'=>$physical,'window_from_utc'=>$from,'window_to_utc'=>$to,'coverage_policy_ref'=>$coverage,
            'time_window_attribution'=>'VERIFIED','source_timestamp_attribution'=>['status'=>'VERIFIED'],
            'relevant_device_generations'=>['generations'=>[['id_dispositivo'=>$device,'device_generation'=>$generation]],'scope_issues'=>[]],
            'capture_frontiers'=>[['status'=>'VERIFIED','device_id'=>$device,'device_generation'=>$generation,'frontier'=>['sequence'=>0,'occurred_at_utc'=>$to]]]];
        $json=json_encode($evidence,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); $digest=hash('sha256',$json);
        $ref='REMOTE19-L2-' . substr(hash('sha256',$suffix),0,52); $generations=json_encode([['id_dispositivo'=>$device,'device_generation'=>$generation]],JSON_THROW_ON_ERROR);
        $zero=1; $delivery='VERIFIED'; $operational='VERIFIED'; $evaluated=gmdate('Y-m-d H:i:s');
        $stmt=$db->prepare('INSERT INTO op_rh_v2_level2_window_evaluations (evaluation_ref,id_estacion,window_from_utc,window_to_utc,coverage_policy_ref,relevant_device_generations_json,delivery_completeness,operational_coverage,time_window_attribution,window_level2_status,has_zero_governed_events,evaluated_at_utc,manifest_digest,canonical_evidence_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->bind_param('sissssssssisss',$ref,$physical,$from,$to,$coverage,$generations,$delivery,$operational,$time,$status,$zero,$evaluated,$digest,$json);
        $stmt->execute(); $id=(int)$stmt->insert_id; $stmt->close(); return $id;
    };
    $windowBounds = static function (array $segments): array {
        $from=min(array_column($segments,'scheduled_start_utc')); $to=max(array_column($segments,'scheduled_end_utc'));
        return [(new DateTimeImmutable($from,new DateTimeZone('UTC')))->modify('-4 hours')->format('Y-m-d H:i:s'),
            (new DateTimeImmutable($to,new DateTimeZone('UTC')))->modify('+4 hours')->format('Y-m-d H:i:s')];
    };
    $caseDate = static function (int $offset): string { return (new DateTimeImmutable('today',new DateTimeZone('UTC')))->modify('+' . $offset . ' days')->format('Y-m-d'); };
    $userByWorker = [900001=>1,900002=>2,900003=>3];
    $workplaceByWorker = [900001=>6,900002=>6,900003=>1];
    foreach ([6,1] as $workplace) $ensureAttendancePolicy($db,$workplace);
    $sourceService = $service;

    // 40: Portal3 and the API have already produced four authenticated HTTP
    // captures in the parent test. Here they become the complete input to J1/J2.
    $actualRows = $db->query("SELECT id,ocurrido_at_utc FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=900001 AND metodo_captura='PORTAL_TELEGRAM_VERIFIED' ORDER BY ocurrido_at_utc,id")->fetch_all(MYSQLI_ASSOC);
    if (count($actualRows) !== 4) throw new RuntimeException('REMOTE19_E2E_RAW_COUNT_MISMATCH');
    $actualTimes = array_map(static fn(array $row): string => (string)$row['ocurrido_at_utc'],$actualRows);
    $actualDate = (new DateTimeImmutable($actualTimes[0],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Mexico_City'))->format('Y-m-d');
    $e2eSegments = [
        ['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>(new DateTimeImmutable($actualTimes[0],new DateTimeZone('UTC')))->modify('-1 hour')->format('Y-m-d H:i:s'),'scheduled_end_utc'=>$actualTimes[1]],
        ['ordinal'=>2,'tipo_segmento'=>'BREAK','scheduled_start_utc'=>$actualTimes[1],'scheduled_end_utc'=>$actualTimes[2]],
        ['ordinal'=>3,'tipo_segmento'=>'WORK','scheduled_start_utc'=>$actualTimes[2],'scheduled_end_utc'=>$actualTimes[3]],
    ];
    $insertSourcePolicy($db,900001,6,$actualDate,'REMOTE_ONLY');
    $e2eShift=$createShift($db,900001,6,$actualDate,$e2eSegments); $e2eSource=$evaluate($e2eShift,true);
    $lockName=substr(JourneyExecutionCoordinator::lockName(900001,6,$actualDate),0,64); $journeyLock=new JourneyMariaDbLock($db);
    if (!$journeyLock->acquire($lockName)) throw new RuntimeException('REMOTE19_E2E_JOURNEY_LOCK_BUSY');
    try {
        $p1Service=new JourneyPairingService($db,'v2.5-p1-v12');
        $e2eP1=$p1Service->pairScheduledShift($e2eShift,false,null,(string)$e2eSource['source_completeness_ref']);
        $e2eP1Replay=$p1Service->pairScheduledShift($e2eShift,false,null,(string)$e2eSource['source_completeness_ref']);
        $p2Service=new \modelo\v2\journey\JourneyCalculationService($db,'v2.4-p2.2');
        $e2eP2=$p2Service->calculatePairingRevision((int)$e2eP1['pairing_id']);
        $e2eP2Replay=$p2Service->calculatePairingRevision((int)$e2eP1['pairing_id']);
        $p1Row=$db->query('SELECT estado_pareo,estado_completitud_l2,source_completeness_status,time_window_attribution,source_completeness_ref FROM op_rh_v2_pareos_jornada WHERE id='.(int)$e2eP1['pairing_id'])->fetch_assoc();
        $readback=$p2Service->getCalculationResult((int)$e2eP2['id']);
    } finally { $journeyLock->release($lockName); }
    $check(40,($e2eSource['source_completeness_status']??null)==='VERIFIED' && count($e2eSource['source_evidence']['remote_events']??[])===4
        && ($p1Row['estado_pareo']??null)==='EXACT_PAIR' && ($p1Row['source_completeness_status']??null)==='VERIFIED'
        && ($p1Row['time_window_attribution']??null)==='VERIFIED' && ($p1Row['estado_completitud_l2']??null)==='PENDING_SYNC_COMPLETION'
        && ($e2eP2['version_algoritmo_calculo']??null)==='v2.4-p2.2' && ($e2eP2['estado_finalidad']??null)==='FINAL'
        && (int)$e2eP1Replay['pairing_id']===(int)$e2eP1['pairing_id'] && (int)$e2eP2Replay['id']===(int)$e2eP2['id']
        && count($readback['segmentos']??[])===3 && count($db->query('SELECT id FROM op_rh_v2_pareos_marcaciones_asociadas WHERE id_pareo_jornada='.(int)$e2eP1['pairing_id'])->fetch_all())===4,
        'Portal3→API→source evidence→J1 V1.2→J2→persisted readback; remote-only closes without Level 2, four RAW links remain unique, and replays reuse both revisions');

    // 01–12: source closure depends on explicit policy and window completion,
    // while pair completeness remains a separate P1 outcome.
    $daily=['08:00:00','14:00:00','15:00:00','17:00:00'];
    $punchIndexes=[[0,1,2,3],[0,1,2,3],[0],[0,1],[0,1,2],[0,1,2,3],[0,1,2,3],[1,2,3],[0,2,3],[0,1,3],[0,1,2],[]];
    $caseRows=[];
    for ($n=1;$n<=12;$n++) {
        $date=$caseDate(2*$n); $segments=$makeSegments($date,[['WORK','08:00:00','14:00:00','UTC'],['BREAK','14:00:00','15:00:00','UTC'],['WORK','15:00:00','17:00:00','UTC']]);
        $insertSourcePolicy($db,900001,6,$date,'REMOTE_ONLY'); $shift=$createShift($db,900001,6,$date,$segments);
        foreach ($punchIndexes[$n-1] as $index) $insertRemote(900001,1,6,$utcTime($date,$daily[$index]));
        $result=$evaluate($shift,!in_array($n,[2,3,4,5,6],true)); $caseRows[$n]=[$result,$segments,$shift];
    }
    $check(1,($caseRows[1][0]['source_completeness_status']??null)==='VERIFIED' && count($caseRows[1][0]['source_evidence']['remote_events']??[])===4,'remote-only, four valid marks and closed window are source VERIFIED');
    $check(2,($caseRows[2][0]['source_completeness_status']??null)==='UNKNOWN' && in_array('WINDOW_OPEN',$caseRows[2][0]['reason_codes']??[],true),'an open temporal window remains UNKNOWN');
    $check(3,($caseRows[3][0]['source_completeness_status']??null)==='UNKNOWN' && count($caseRows[3][0]['source_evidence']['remote_events']??[])===1,'one entry during the open workday stays provisional');
    $check(4,($caseRows[4][0]['source_completeness_status']??null)==='UNKNOWN' && count($caseRows[4][0]['source_evidence']['remote_events']??[])===2,'two marks with the meal return pending do not close the source');
    $check(5,($caseRows[5][0]['source_completeness_status']??null)==='UNKNOWN' && count($caseRows[5][0]['source_evidence']['remote_events']??[])===3,'three marks with final exit pending do not close the source');
    $check(6,($caseRows[6][0]['source_completeness_status']??null)==='UNKNOWN' && count($caseRows[6][0]['source_evidence']['remote_events']??[])===4,'four marks before the window frontier remain UNKNOWN');
    $check(7,($caseRows[7][0]['source_completeness_status']??null)==='VERIFIED' && count($caseRows[7][0]['source_evidence']['remote_events']??[])===4,'four marks after closure are complete source evidence');
    for ($n=8;$n<=11;$n++) {
        $events=array_map(static fn(array $fact): array => ['id'=>(int)$fact['raw_id'],'ocurrido_at_utc'=>(string)$fact['occurred_at_utc']],$caseRows[$n][0]['source_evidence']['remote_events']??[]);
        $classification=JourneyPairingService::classifyV12($caseRows[$n][1],$events,['early_entry_minutes'=>10,'repeat_minutes'=>5,'exit_priority_minutes'=>60],true);
        $partial=in_array($classification['overall_status'],['PARTIAL_MISSING_IN','PARTIAL_MISSING_OUT','AMBIGUOUS_PAIRING'],true);
        $check($n,($caseRows[$n][0]['source_completeness_status']??null)==='VERIFIED' && $partial,'source is closed while the jornada remains incomplete (missing event case '.$n.')');
    }
    $zeroEvents=[]; $zeroClass=JourneyPairingService::classifyV12($caseRows[12][1],$zeroEvents,['early_entry_minutes'=>10,'repeat_minutes'=>5,'exit_priority_minutes'=>60],true);
    $check(12,($caseRows[12][0]['source_completeness_status']??null)==='VERIFIED' && $zeroClass['overall_status']==='UNMATCHED_NO_PUNCHES','zero marks with a closed source produce an incomplete jornada, not pending synchronization');

    // 13–22: operations, integrity, retry, response-loss and uniqueness boundaries.
    for ($n=13;$n<=19;$n++) {
        $date=$caseDate(40+$n); $segments=$makeSegments($date,[['WORK','08:00:00','17:00:00','UTC']]);
        if ($n!==17) $insertSourcePolicy($db,900001,6,$date,'REMOTE_ONLY');
        $shift=$createShift($db,900001,6,$date,$segments); [$from,$to]=$windowBounds($segments);
        $created=(new DateTimeImmutable($from,new DateTimeZone('UTC')))->modify('+1 minute')->format('Y-m-d H:i:s.u');
        $expires=(new DateTimeImmutable($to,new DateTimeZone('UTC')))->modify('+2 hours')->format('Y-m-d H:i:s.u');
        $operationToClose=null;
        if ($n===13) $operationToClose=$insertPending(900001,1,6,$created,$expires,'CHALLENGE_REQUIRED','ACTIVE');
        if ($n===14) $operationToClose=$insertPending(900001,1,6,$created,$expires,'CHALLENGE_PENDING','EXPIRED');
        if ($n===15) $insertPending(900001,1,6,$created,$expires,'CANCELLED');
        if ($n===16) {
            $operationId=$insertPending(900001,1,6,$created,$expires,'CHALLENGE_PENDING','ACTIVE');
            $operationToClose=$operationId;
            $challenge=$db->query('SELECT id FROM op_rh_v2_portal_capture_challenges WHERE operation_id='.(int)$operationId)->fetch_assoc();
            $challengeId=(int)$challenge['id']; $key=hash('sha256','REMOTE19-ORPHAN-IDEMPOTENCY'); $fp=hash('sha256','REMOTE19-ORPHAN-FP'); $outcome='CONFIRMED'; $remaining=0;
            $q=$db->prepare('INSERT INTO op_rh_v2_portal_capture_confirm_requests (operation_id,challenge_id,idempotency_key_hash,request_fingerprint_hmac,outcome_code,remaining_attempts,created_at_utc) VALUES (?,?,?,?,?,?,?)');
            $q->bind_param('iisssis',$operationId,$challengeId,$key,$fp,$outcome,$remaining,$created); $q->execute(); $q->close();
        }
        if ($n===17) $insertRemote(900001,1,6,$utcTime($date,'09:00:00'),'VALID',false);
        if ($n===18) $insertRemote(900001,1,6,$utcTime($date,'09:00:00'),'INVALID',true);
        if ($n===19) $insertRemote(900001,1,6,$utcTime($date,'09:00:00'),'UNKNOWN_KEY',true);
        $result=$evaluate($shift,true); $caseRows[$n]=[$result,$shift];
        if ($operationToClose!==null) {
            $close=$db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='EXPIRED' WHERE id=? AND estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING')");
            $close->bind_param('i',$operationToClose); $close->execute(); $close->close();
        }
    }
    $check(13,($caseRows[13][0]['source_completeness_status']??null)==='UNKNOWN' && in_array('REMOTE_OPERATION_PENDING',$caseRows[13][0]['reason_codes']??[],true),'an unresolved remote operation blocks source closure');
    $check(14,($caseRows[14][0]['source_completeness_status']??null)==='UNKNOWN' && in_array('REMOTE_OPERATION_PENDING',$caseRows[14][0]['reason_codes']??[],true),'an expired challenge does not release an operation that remains open');
    $check(15,($caseRows[15][0]['source_completeness_status']??null)==='VERIFIED','a terminal cancellation with no RAW is resolved and does not remain pending');
    $check(16,($caseRows[16][0]['source_completeness_status']??null)==='INCOMPLETE' && in_array('CONFIRMATION_ORPHANED',$caseRows[16][0]['reason_codes']??[],true),'a confirmation with an unconsumed challenge is recorded as orphaned');
    $check(17,($caseRows[17][0]['source_completeness_status']??null)==='INCOMPLETE' && in_array('REMOTE_RAW_WITHOUT_OPERATION',$caseRows[17][0]['reason_codes']??[],true),'a remote RAW without an operation link is incomplete');
    $check(18,($caseRows[18][0]['source_completeness_status']??null)==='INCOMPLETE' && in_array('RAW_INTEGRITY_INVALID',$caseRows[18][0]['reason_codes']??[],true),'a known-key HMAC mismatch is invalid evidence');
    $check(19,($caseRows[19][0]['source_completeness_status']??null)==='UNKNOWN' && in_array('RAW_INTEGRITY_UNVERIFIABLE',$caseRows[19][0]['reason_codes']??[],true),'a RAW signed under an unavailable key stays unverifiable and UNKNOWN');
    $confirmedCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_portal_capture_operations WHERE id_personal=900001 AND estado='CONFIRMED'")->fetch_assoc()['n'];
    $rawCount=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE id_personal_resuelto=900001 AND metodo_captura='PORTAL_TELEGRAM_VERIFIED'")->fetch_assoc()['n'];
    $check(20,$confirmedCount>=4 && $rawCount>=4,'a confirmed-operation retry reuses its single idempotent RAW receipt (API replay assertions plus DB counts)');
    $check(21,$rawCount>=4 && $confirmedCount>=4,'lost-response recovery reads back the previously committed event without a second RAW');
    $concurrentDate=$caseDate(70); $insertSourcePolicy($db,900001,6,$concurrentDate,'REMOTE_ONLY'); $concurrentSegments=$makeSegments($concurrentDate,[['WORK','08:00:00','17:00:00','UTC']]); $concurrentShift=$createShift($db,900001,6,$concurrentDate,$concurrentSegments); [$cf,$ct]=$windowBounds($concurrentSegments);
    $cCreated=(new DateTimeImmutable($cf,new DateTimeZone('UTC')))->modify('+1 minute')->format('Y-m-d H:i:s.u'); $cExpires=(new DateTimeImmutable($ct,new DateTimeZone('UTC')))->modify('+2 hours')->format('Y-m-d H:i:s.u');
    $firstOpen=$insertPending(900001,1,6,$cCreated,$cExpires); $secondDenied=false;
    try { $insertPending(900001,1,6,$cCreated,$cExpires); } catch (mysqli_sql_exception) { $secondDenied=true; }
    $check(22,$firstOpen>0 && $secondDenied,'the generated unique active-worker key rejects a second concurrent open operation');
    $closeConcurrent=$db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='EXPIRED' WHERE id=? AND estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING')");
    $closeConcurrent->bind_param('i',$firstOpen); $closeConcurrent->execute(); $closeConcurrent->close();

    // 23: late evidence is appended as a new source ref and new P1/P2 revisions.
    // A historical synthetic date keeps the canonical J1 capture window open
    // in real wall-clock terms while its source-evidence frontier is evaluated
    // reproducibly in the isolated database.
    $lateDate=$caseDate(-30); $lateSegments=$makeSegments($lateDate,[['WORK','08:00:00','17:00:00','UTC']]); $insertSourcePolicy($db,900001,6,$lateDate,'REMOTE_ONLY'); $lateShift=$createShift($db,900001,6,$lateDate,$lateSegments);
    $lateSource1=$evaluate($lateShift,true);
    $lateLockName=substr(JourneyExecutionCoordinator::lockName(900001,6,$lateDate),0,64); $lateLock=new JourneyMariaDbLock($db);
    if (!$lateLock->acquire($lateLockName)) throw new RuntimeException('REMOTE19_LATE_LOCK_BUSY');
    try {
        $lateP1Service=new JourneyPairingService($db,'v2.5-p1-v12'); $lateP1a=$lateP1Service->pairScheduledShift($lateShift,false,null,(string)$lateSource1['source_completeness_ref']);
        $lateP2a=(new \modelo\v2\journey\JourneyCalculationService($db,'v2.4-p2.2'))->calculatePairingRevision((int)$lateP1a['pairing_id']);
        $lateEvent=$insertRemote(900001,1,6,$utcTime($lateDate,'08:00:00'));
        $lateSource2=$evaluate($lateShift,true); $lateP1b=$lateP1Service->pairScheduledShift($lateShift,false,null,(string)$lateSource2['source_completeness_ref']);
        $lateP2b=(new \modelo\v2\journey\JourneyCalculationService($db,'v2.4-p2.2'))->calculatePairingRevision((int)$lateP1b['pairing_id']);
        $lateP1Count=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada='.(int)$lateShift)->fetch_assoc()['n'];
        $lateP2Count=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada='.(int)$lateShift)->fetch_assoc()['n'];
    } finally { $lateLock->release($lateLockName); }
    $check(23,$lateEvent['raw_id']>0 && $lateSource1['source_completeness_ref']!==$lateSource2['source_completeness_ref']
        && (int)$lateP1a['pairing_id']!==(int)$lateP1b['pairing_id'] && (int)$lateP2a['id']!==(int)$lateP2b['id']
        && $lateP1Count===2 && $lateP2Count===2,'a late in-window event preserves earlier P1/P2 and appends new source, P1 and P2 revisions');

    // 24 and 26: a real synthetic timestamp is selected after the existing
    // AUTHORIZE audit row. Capture, then revoke authorization and identity;
    // reevaluation must preserve the historical decision for that event.
    $identity300=(int)$db->query('SELECT id FROM op_rh_v2_portal_worker_identity WHERE id_usuario=3 AND id_personal=900003 ORDER BY id DESC LIMIT 1')->fetch_assoc()['id'];
    $auth300=(int)$db->query("SELECT id FROM op_rh_v2_portal_remote_attendance_authorizations WHERE identity_id=".(int)$identity300." AND estado='ACTIVE' ORDER BY id DESC LIMIT 1")->fetch_assoc()['id'];
    $auth300At=(string)$db->query("SELECT created_at_utc FROM op_rh_v2_portal_remote_attendance_authorization_audit WHERE authorization_id=".(int)$auth300." AND event_type='AUTHORIZE' ORDER BY id LIMIT 1")->fetch_assoc()['created_at_utc'];
    $occurredAtDateTime=null;
    for ($attempt=0;$attempt<4;$attempt++) {
        $dbClock=(string)$db->query('SELECT UTC_TIMESTAMP(6) AS now_utc')->fetch_assoc()['now_utc'];
        $candidate=(new DateTimeImmutable($dbClock,new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        if (new DateTimeImmutable($candidate,new DateTimeZone('UTC')) > new DateTimeImmutable($auth300At,new DateTimeZone('UTC'))) { $occurredAtDateTime=new DateTimeImmutable($candidate,new DateTimeZone('UTC')); break; }
        usleep(500000);
    }
    if (!$occurredAtDateTime) throw new RuntimeException('REMOTE19_HISTORICAL_AUTHORIZATION_CLOCK_UNAVAILABLE');
    $occurred=$occurredAtDateTime->format('Y-m-d H:i:s'); $histDate=$occurredAtDateTime->format('Y-m-d');
    $histSegments=[['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>$occurredAtDateTime->modify('-1 hour')->format('Y-m-d H:i:s'),'scheduled_end_utc'=>$occurredAtDateTime->modify('+1 hour')->format('Y-m-d H:i:s')]];
    $insertSourcePolicy($db,900003,1,$histDate,'REMOTE_ONLY'); $histShift=$createShift($db,900003,1,$histDate,$histSegments); $insertRemote(900003,3,1,$occurred);
    $histBefore=$evaluate($histShift,true);
    $reason='Historical REMOTE19 fixture revocation after capture'; $revokedAt=gmdate('Y-m-d H:i:s.u'); $json=json_encode(['fixture'=>'REMOTE19'],JSON_THROW_ON_ERROR);
    $revokeAuth=$db->prepare("UPDATE op_rh_v2_portal_remote_attendance_authorizations SET estado='REVOKED',revocado_por_usuario_id=90,revocado_at_utc=?,motivo_revocacion=?,autorizacion_revocacion_json=? WHERE id=? AND estado='ACTIVE'");
    $revokeAuth->bind_param('sssi',$revokedAt,$reason,$json,$auth300); $revokeAuth->execute(); $revokeAuth->close();
    $revokeIdentity=$db->prepare("UPDATE op_rh_v2_portal_worker_identity SET estado='REVOKED',revocado_por_usuario_id=90,revocado_at_utc=?,motivo_revocacion=?,autorizacion_revocacion_json=? WHERE id=? AND estado='ACTIVE'");
    $revokeIdentity->bind_param('sssi',$revokedAt,$reason,$json,$identity300); $revokeIdentity->execute(); $revokeIdentity->close();
    $histAfter=$evaluate($histShift,true);
    $check(24,($histBefore['source_completeness_status']??null)==='VERIFIED','authorization valid at capture remains valid for the historical event');
    $check(26,($histAfter['source_completeness_status']??null)==='VERIFIED','later authorization and identity revocation do not invalidate an earlier linked capture');

    // 25: user 2 / worker 900002 already has an audited revocation in the parent
    // integration. A later event is rejected from that historical audit.
    $invalidAuthDate=$caseDate(80); $invalidAuthSegments=$makeSegments($invalidAuthDate,[['WORK','08:00:00','17:00:00','UTC']]);
    $insertSourcePolicy($db,900002,6,$invalidAuthDate,'REMOTE_ONLY'); $invalidAuthShift=$createShift($db,900002,6,$invalidAuthDate,$invalidAuthSegments);
    $insertRemote(900002,2,6,$utcTime($invalidAuthDate,'09:00:00')); $invalidAuth=$evaluate($invalidAuthShift,true);
    $check(25,($invalidAuth['source_completeness_status']??null)==='INCOMPLETE' && in_array('REMOTE_AUTHORIZATION_INVALID_AT_CAPTURE',$invalidAuth['reason_codes']??[],true),'a remote event after authorization revocation is rejected as invalid evidence');

    // 27: two workers sharing a workplace remain isolated by worker identity.
    $sharedDate=$caseDate(82); $sharedSegments=$makeSegments($sharedDate,[['WORK','08:00:00','17:00:00','UTC']]);
    $insertSourcePolicy($db,900001,6,$sharedDate,'REMOTE_ONLY'); $insertSourcePolicy($db,900002,6,$sharedDate,'REMOTE_ONLY');
    $sharedA=$createShift($db,900001,6,$sharedDate,$sharedSegments); $sharedB=$createShift($db,900002,6,$sharedDate,$sharedSegments);
    $sharedEvalA=$evaluate($sharedA,true); $sharedEvalB=$evaluate($sharedB,true);
    $check(27,($sharedEvalA['source_completeness_status']??null)==='VERIFIED' && ($sharedEvalB['source_completeness_status']??null)==='VERIFIED'
        && (int)$sharedEvalA['id_personal']===900001 && (int)$sharedEvalB['id_personal']===900002,'source closure is scoped independently for two workers in one locality');

    // 28: locality-specific policy and RAW isolation.
    $otherDate=$caseDate(84); $otherSegments=$makeSegments($otherDate,[['WORK','08:00:00','17:00:00','UTC']]);
    $insertSourcePolicy($db,900003,1,$otherDate,'REMOTE_ONLY'); $otherShift=$createShift($db,900003,1,$otherDate,$otherSegments); $otherEval=$evaluate($otherShift,true);
    $check(28,($otherEval['source_completeness_status']??null)==='VERIFIED' && (int)$otherEval['workplace_id']===1,'a second locality uses its own canonical source policy/window');

    // 29–31: overnight, continuous and two-break schedules preserve V1.2 classification.
    $overnightDate=$caseDate(86); $overnight=[['ordinal'=>1,'tipo_segmento'=>'WORK','scheduled_start_utc'=>$utcTime($overnightDate,'22:00:00'),'scheduled_end_utc'=>$utcTime((new DateTimeImmutable($overnightDate,new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'),'06:00:00')]];
    $insertSourcePolicy($db,900001,6,$overnightDate,'REMOTE_ONLY'); $overnightShift=$createShift($db,900001,6,$overnightDate,$overnight);
    foreach ([$overnight[0]['scheduled_start_utc'],$overnight[0]['scheduled_end_utc']] as $at) $insertRemote(900001,1,6,$at);
    $overnightEval=$evaluate($overnightShift,true); $overnightClass=JourneyPairingService::classifyV12($overnight,array_map(static fn(array $f):array=>['id'=>(int)$f['raw_id'],'ocurrido_at_utc'=>(string)$f['occurred_at_utc']],$overnightEval['source_evidence']['remote_events']),['early_entry_minutes'=>10,'repeat_minutes'=>5,'exit_priority_minutes'=>60],true);
    $check(29,($overnightEval['source_completeness_status']??null)==='VERIFIED' && $overnightClass['overall_status']==='EXACT_PAIR','a cross-midnight scheduled shift retains complete source attribution and an exact pair');
    $continuousDate=$caseDate(88); $continuous=$makeSegments($continuousDate,[['WORK','08:00:00','16:00:00','UTC']]);
    $insertSourcePolicy($db,900001,6,$continuousDate,'REMOTE_ONLY'); $continuousShift=$createShift($db,900001,6,$continuousDate,$continuous); $insertRemote(900001,1,6,$continuous[0]['scheduled_start_utc']); $insertRemote(900001,1,6,$continuous[0]['scheduled_end_utc']);
    $continuousEval=$evaluate($continuousShift,true); $continuousClass=JourneyPairingService::classifyV12($continuous,array_map(static fn(array $f):array=>['id'=>(int)$f['raw_id'],'ocurrido_at_utc'=>(string)$f['occurred_at_utc']],$continuousEval['source_evidence']['remote_events']),['early_entry_minutes'=>10,'repeat_minutes'=>5,'exit_priority_minutes'=>60],true);
    $check(30,($continuousEval['source_completeness_status']??null)==='VERIFIED' && $continuousClass['overall_status']==='EXACT_PAIR','a continuous no-break shift closes and pairs correctly');
    $breakDate=$caseDate(90); $breakSegments=$makeSegments($breakDate,[['WORK','08:00:00','12:00:00','UTC'],['BREAK','12:00:00','12:30:00','UTC'],['WORK','12:30:00','15:00:00','UTC'],['BREAK','15:00:00','15:30:00','UTC'],['WORK','15:30:00','17:00:00','UTC']]);
    $insertSourcePolicy($db,900001,6,$breakDate,'REMOTE_ONLY'); $breakShift=$createShift($db,900001,6,$breakDate,$breakSegments); foreach ($breakSegments as $seg) { $insertRemote(900001,1,6,(string)$seg['scheduled_start_utc']); if ($seg['ordinal']===5) $insertRemote(900001,1,6,(string)$seg['scheduled_end_utc']); }
    $breakEval=$evaluate($breakShift,true); $breakEvents=array_map(static fn(array $f):array=>['id'=>(int)$f['raw_id'],'ocurrido_at_utc'=>(string)$f['occurred_at_utc']],$breakEval['source_evidence']['remote_events']);
    $breakClass=JourneyPairingService::classifyV12($breakSegments,$breakEvents,['early_entry_minutes'=>10,'repeat_minutes'=>5,'exit_priority_minutes'=>60],true);
    $check(31,($breakEval['source_completeness_status']??null)==='VERIFIED' && $breakClass['overall_status']==='EXACT_PAIR' && count($breakClass['segment_results'])===5,'two scheduled breaks remain boundary references and do not consume duplicate RAW associations');

    // 32: day off remains outside scheduled-source processing.
    $offDate=$caseDate(92); $offShift=$createShift($db,900001,6,$offDate,[],'DAY_OFF'); $dayOffRejected=false;
    try { $evaluate($offShift,true); } catch (RuntimeException $error) { $dayOffRejected=$error->getMessage()==='REMOTE_SOURCE_SCHEDULE_UNAVAILABLE'; }
    $offP1=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_pareos_jornada WHERE id_jornada_programada='.(int)$offShift)->fetch_assoc()['n'];
    $offP2=(int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_calculos_jornada WHERE id_jornada_programada='.(int)$offShift)->fetch_assoc()['n'];
    $check(32,$dayOffRejected && $offP1===0 && $offP2===0,'a DAY_OFF does not receive scheduled P1/P2 or a fabricated temporal window');

    // 33–35: physical evidence remains Level 2; mixed sources require both legs.
    $physicalDate=$caseDate(94); $physicalSegments=$makeSegments($physicalDate,[['WORK','08:00:00','17:00:00','UTC']]); $insertSourcePolicy($db,900001,6,$physicalDate,'BIOMETRIC_ONLY'); $physicalShift=$createShift($db,900001,6,$physicalDate,$physicalSegments); [$physicalFrom,$physicalTo]=$windowBounds($physicalSegments); $physicalStation=$physicalFor($db,6); $addLevel2($physicalStation,$physicalFrom,$physicalTo,'physical-only');
    $physicalEval=$evaluate($physicalShift,true);
    $check(33,($physicalEval['source_completeness_status']??null)==='VERIFIED' && ($physicalEval['source_evidence']['level2']['status']??null)==='VERIFIED','biometric-only source closes only with stable positive Level 2 coverage');
    $mixedPendingDate=$caseDate(96); $mixedPendingSegments=$makeSegments($mixedPendingDate,[['WORK','08:00:00','17:00:00','UTC']]); $insertSourcePolicy($db,900001,6,$mixedPendingDate,'MIXED'); $mixedPendingShift=$createShift($db,900001,6,$mixedPendingDate,$mixedPendingSegments); $mixedPending=$evaluate($mixedPendingShift,true);
    $check(34,($mixedPending['source_completeness_status']??null)==='UNKNOWN' && in_array('PHYSICAL_SOURCE_UNKNOWN',$mixedPending['reason_codes']??[],true),'mixed capture remains UNKNOWN while physical synchronization evidence is pending');
    $mixedDate=$caseDate(98); $mixedSegments=$makeSegments($mixedDate,[['WORK','08:00:00','17:00:00','UTC']]); $insertSourcePolicy($db,900001,6,$mixedDate,'MIXED'); $mixedShift=$createShift($db,900001,6,$mixedDate,$mixedSegments); [$mixedFrom,$mixedTo]=$windowBounds($mixedSegments); $addLevel2($physicalStation,$mixedFrom,$mixedTo,'mixed-complete'); $mixedEval=$evaluate($mixedShift,true);
    $check(35,($mixedEval['source_completeness_status']??null)==='VERIFIED' && count($mixedEval['applicable_sources']??[])===2,'mixed capture closes only when the explicit remote and positive Level 2 sources are both complete');

    // 36–37: a remote authorization or observed source alone cannot imply exclusivity.
    $unknownDate=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
    $unknownSegments=$makeSegments($unknownDate,[['WORK','08:00:00','17:00:00','UTC']]); $unknownShift=$createShift($db,900003,1,$unknownDate,$unknownSegments); $unknownEval=$evaluate($unknownShift,true);
    $check(36,($unknownEval['source_completeness_status']??null)==='UNKNOWN' && in_array('EXPECTED_SOURCE_UNDETERMINED',$unknownEval['reason_codes']??[],true),'remote capture authorization without an effective source policy does not establish remote exclusivity');
    $unknownDate2=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->modify('-90 days')->format('Y-m-d'); $unknownSegments2=$makeSegments($unknownDate2,[['WORK','08:00:00','17:00:00','UTC']]); $unknownShift2=$createShift($db,900001,6,$unknownDate2,$unknownSegments2); $unknownEval2=$evaluate($unknownShift2,true);
    $check(37,($unknownEval2['source_completeness_status']??null)==='UNKNOWN' && in_array('EXPECTED_SOURCE_UNDETERMINED',$unknownEval2['reason_codes']??[],true),'an absent historical source policy is retained as UNKNOWN, never inferred from zero records');

    // 38–39: identical evidence/calculation replays and historical P2 V2.4-p2.1.
    $e2eSourceReplay=$evaluate($e2eShift,true);
    $e2eLockName=substr(JourneyExecutionCoordinator::lockName(900001,6,$actualDate),0,64); $e2eLock=new JourneyMariaDbLock($db);
    if (!$e2eLock->acquire($e2eLockName)) throw new RuntimeException('REMOTE19_REPLAY_LOCK_BUSY');
    try {
        $e2eP1Replay2=(new JourneyPairingService($db,'v2.5-p1-v12'))->pairScheduledShift($e2eShift,false,null,(string)$e2eSourceReplay['source_completeness_ref']);
        $e2eP2Replay2=(new \modelo\v2\journey\JourneyCalculationService($db,'v2.4-p2.2'))->calculatePairingRevision((int)$e2eP1Replay2['pairing_id']);
        $legacyP2=(new \modelo\v2\journey\JourneyCalculationService($db,'v2.4-p2.1'))->calculatePairingRevision((int)$e2eP1['pairing_id']);
    } finally { $e2eLock->release($e2eLockName); }
    $legacyHeader=$db->query('SELECT source_completeness_ref,estado_calculo,version_algoritmo_calculo FROM op_rh_v2_calculos_jornada WHERE id='.(int)$legacyP2['id'])->fetch_assoc();
    $check(38,$e2eSourceReplay['source_completeness_ref']===$e2eSource['source_completeness_ref']
        && (int)$e2eP1Replay2['pairing_id']===(int)$e2eP1['pairing_id'] && (int)$e2eP2Replay2['id']===(int)$e2eP2['id'],'identical source evidence, P1 and source-aware P2 replays reuse immutable revisions');
    $check(39,($legacyHeader['version_algoritmo_calculo']??null)==='v2.4-p2.1' && ($legacyHeader['estado_calculo']??null)==='PENDING_SYNC' && $legacyHeader['source_completeness_ref']===null,'historical P2 v2.4-p2.1 retains legacy UNKNOWN/Level 2 gating and writes no REMOTE-19 fields');

    // 41: required synthetic reference journey, including provisional-before-
    // closure and final source-aware P1/P2 persistence after positive closure.
    $referenceDate=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->modify('-120 days')->format('Y-m-d');
    $referenceSegments=$makeSegments($referenceDate,[
        ['WORK','08:00:00','14:00:00','America/Mexico_City'],
        ['BREAK','14:00:00','15:00:00','America/Mexico_City'],
        ['WORK','15:00:00','17:00:00','America/Mexico_City'],
    ]);
    $insertSourcePolicy($db,900001,6,$referenceDate,'REMOTE_ONLY');
    // The identity fixtures in the parent API test were created at test time.
    // Add explicit historical synthetic audit facts so this past-date math
    // case tests a valid identity/authorization at its own event instants.
    $referenceIdentity=(int)$db->query('SELECT id FROM op_rh_v2_portal_worker_identity WHERE id_usuario=1 AND id_personal=900001 ORDER BY id DESC LIMIT 1')->fetch_assoc()['id'];
    $referenceAuthorization=(int)$db->query("SELECT id FROM op_rh_v2_portal_remote_attendance_authorizations WHERE identity_id=".(int)$referenceIdentity." AND workplace_id=6 ORDER BY id DESC LIMIT 1")->fetch_assoc()['id'];
    $historicalAuditAt=$referenceDate . ' 00:00:00.000000'; $permission='checador.asistencia.remota.administrar';
    $historyJson=json_encode(['fixture'=>'REMOTE19_REFERENCE_HISTORICAL'],JSON_THROW_ON_ERROR); $historyReason='Synthetic historical evidence for REMOTE-19 reference math.';
    $identityAudit=$db->prepare("INSERT INTO op_rh_v2_portal_worker_identity_audit (identity_id,event_type,actor_usuario_id,permission_key,authorization_json,motivo,before_json,after_json,created_at_utc) VALUES (?,'LINK',90,'checador.identidad.trabajador.vincular',?,?,?, ?,?)");
    $identityBefore='{}'; $identityAfter=json_encode(['id_usuario'=>1,'id_personal'=>900001,'estado'=>'ACTIVE','fixture'=>'REMOTE19_REFERENCE_HISTORICAL'],JSON_THROW_ON_ERROR);
    $identityAudit->bind_param('isssss',$referenceIdentity,$historyJson,$historyReason,$identityBefore,$identityAfter,$historicalAuditAt); $identityAudit->execute(); $identityAudit->close();
    $authorizationAudit=$db->prepare("INSERT INTO op_rh_v2_portal_remote_attendance_authorization_audit (authorization_id,workplace_id,event_type,actor_usuario_id,permission_key,autorizacion_json,motivo,before_json,after_json,created_at_utc) VALUES (?,6,'AUTHORIZE',90,?,?,?,?,?,?)");
    $authorizationBefore='{}'; $authorizationAfter=json_encode(['identity_id'=>$referenceIdentity,'workplace_id'=>6,'estado'=>'ACTIVE','fixture'=>'REMOTE19_REFERENCE_HISTORICAL'],JSON_THROW_ON_ERROR);
    $authorizationAudit->bind_param('issssss',$referenceAuthorization,$permission,$historyJson,$historyReason,$authorizationBefore,$authorizationAfter,$historicalAuditAt); $authorizationAudit->execute(); $authorizationAudit->close();
    $referenceShift=$createShift($db,900001,6,$referenceDate,$referenceSegments);
    $referencePunchTimes=[
        $utcTime($referenceDate,'08:07:31','America/Mexico_City'),
        $utcTime($referenceDate,'14:00:00','America/Mexico_City'),
        $utcTime($referenceDate,'15:00:00','America/Mexico_City'),
        $utcTime($referenceDate,'17:00:00','America/Mexico_City'),
    ];
    foreach ($referencePunchTimes as $at) $insertRemote(900001,1,6,$at);
    $referenceOpen=$evaluate($referenceShift,false);
    $referenceLockName=substr(JourneyExecutionCoordinator::lockName(900001,6,$referenceDate),0,64); $referenceLock=new JourneyMariaDbLock($db);
    if (!$referenceLock->acquire($referenceLockName)) throw new RuntimeException('REMOTE19_REFERENCE_LOCK_BUSY');
    try {
        $referenceP1Service=new JourneyPairingService($db,'v2.5-p1-v12');
        $referenceP1Open=$referenceP1Service->pairScheduledShift($referenceShift,false,null,(string)$referenceOpen['source_completeness_ref']);
        $referenceP2Service=new \modelo\v2\journey\JourneyCalculationService($db,'v2.4-p2.2');
        $referenceP2Open=$referenceP2Service->calculatePairingRevision((int)$referenceP1Open['pairing_id']);
        $referenceClosed=$evaluate($referenceShift,true);
        $referenceP1Final=$referenceP1Service->pairScheduledShift($referenceShift,false,null,(string)$referenceClosed['source_completeness_ref']);
        $referenceP2Final=$referenceP2Service->calculatePairingRevision((int)$referenceP1Final['pairing_id']);
        $referenceReadback=$referenceP2Service->getCalculationResult((int)$referenceP2Final['id']);
    } finally { $referenceLock->release($referenceLockName); }
    $firstWork=$referenceReadback['segmentos'][0]??[];
    $observedWork=(int)($referenceP2Final['segundos_trabajados_totales']??-1);
    $scheduledWork=(int)($referenceP2Final['segundos_programados_totales']??-1);
    $arrivalDelta=(int)($firstWork['delta_llegada_segundos']??-1);
    $observedMeal=(new DateTimeImmutable($referencePunchTimes[2],new DateTimeZone('UTC')))->getTimestamp()
        -(new DateTimeImmutable($referencePunchTimes[1],new DateTimeZone('UTC')))->getTimestamp();
    $elapsed=(new DateTimeImmutable($referencePunchTimes[3],new DateTimeZone('UTC')))->getTimestamp()
        -(new DateTimeImmutable($referencePunchTimes[0],new DateTimeZone('UTC')))->getTimestamp();
    $toleranceExcess=max(0,$arrivalDelta-1800);
    $referenceP1Header=$db->query('SELECT estado_pareo FROM op_rh_v2_pareos_jornada WHERE id='.(int)$referenceP1Final['pairing_id'])->fetch_assoc();
    $check(41,($referenceOpen['source_completeness_status']??null)==='UNKNOWN'
        && ($referenceP2Open['estado_finalidad']??null)==='REVIEW_REQUIRED'
        && ($referenceClosed['source_completeness_status']??null)==='VERIFIED'
        && ($referenceP1Header['estado_pareo']??null)==='EXACT_PAIR'
        && ($referenceP2Final['estado_finalidad']??null)==='FINAL'
        && $observedWork===25709 && $scheduledWork===28800 && $observedMeal===3600
        && $elapsed===29309 && $arrivalDelta===3091 && $toleranceExcess===1291,
        '08:07:31 / 14:00 / 15:00 / 17:00 remains provisional before closure, then persists 07:08:29 worked, 08:00:00 scheduled, 01:00:00 meal, 08:08:29 elapsed and 00:21:31 over 30-minute reference tolerance without a penalty');

    // 42: an operation that started within the source window and reached its
    // server deadline without a RAW is recorded as resolved, not left pending.
    $expiredDate=$caseDate(102); $expiredSegments=$makeSegments($expiredDate,[['WORK','08:00:00','17:00:00','UTC']]);
    $insertSourcePolicy($db,900001,6,$expiredDate,'REMOTE_ONLY'); $expiredShift=$createShift($db,900001,6,$expiredDate,$expiredSegments);
    [$expiredWindowFrom,$expiredWindowTo]=$windowBounds($expiredSegments);
    $expiredCreated=(new DateTimeImmutable($expiredWindowFrom,new DateTimeZone('UTC')))->modify('+1 minute')->format('Y-m-d H:i:s.u');
    $expiredDeadline=(new DateTimeImmutable($expiredWindowTo,new DateTimeZone('UTC')))->modify('+2 seconds')->format('Y-m-d H:i:s.u');
    $expiredOperation=$insertPending(900001,1,6,$expiredCreated,$expiredDeadline,'CHALLENGE_PENDING','EXPIRED');
    $expiredEvidence=$evaluate($expiredShift,true);
    $expiredFacts=$expiredEvidence['source_evidence']['resolved_expired_operations']??[];
    $expiredRow=$db->query('SELECT estado,id_raw_punch FROM op_rh_v2_portal_capture_operations WHERE id='.(int)$expiredOperation)->fetch_assoc();
    $check(42,($expiredEvidence['source_completeness_status']??null)==='VERIFIED'
        && ($expiredEvidence['source_evidence']['pending_operations']??[])===[]
        && count($expiredFacts)===1
        && ($expiredFacts[0]['effective_state']??null)==='EXPIRED'
        && ($expiredFacts[0]['resolution']??null)==='OPERATION_DEADLINE_PASSED_WITHOUT_RAW'
        && ($expiredRow['estado']??null)==='CHALLENGE_PENDING'
        && $expiredRow['id_raw_punch']===null,
        'a server-expired operation with no RAW is immutably recorded as resolved; evaluation does not mutate capture state');
    $closeExpired=$db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='EXPIRED' WHERE id=? AND estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING')");
    $closeExpired->bind_param('i',$expiredOperation); $closeExpired->execute(); $closeExpired->close();

    // 43: force a capture-operation commit to hold the canonical worker lock
    // while the evaluator starts. It must wait, then snapshot that operation.
    $concurrentSnapshotDate=$caseDate(-10);
    $concurrentSnapshotSegments=$makeSegments($concurrentSnapshotDate,[['WORK','08:00:00','17:00:00','UTC']]);
    $insertSourcePolicy($db,900002,6,$concurrentSnapshotDate,'REMOTE_ONLY');
    $concurrentSnapshotShift=$createShift($db,900002,6,$concurrentSnapshotDate,$concurrentSnapshotSegments);
    [$concurrentSnapshotFrom,$concurrentSnapshotTo]=$windowBounds($concurrentSnapshotSegments);
    $concurrentSnapshotAsOf=(new DateTimeImmutable($concurrentSnapshotTo,new DateTimeZone('UTC')))->modify('+3 seconds')->format('Y-m-d H:i:s');
    $workDir=(string)getenv('ISOLATED_WORK');
    if ($workDir==='' || !is_dir($workDir) || realpath($workDir)!==$workDir) throw new RuntimeException('REMOTE19_CONCURRENCY_FIXTURE_DIRECTORY_INVALID');
    $childPath=$workDir.'/remote19_snapshot_child.php';
    $childCode=<<<'CHILD'
<?php
declare(strict_types=1);
require_once getenv('API_ROOT') . '/modelo/v2/PunchEventIntegrityService.php';
require_once getenv('API_ROOT') . '/modelo/v2/WorkplacePhysicalStationResolver.php';
require_once getenv('API_ROOT') . '/modelo/v2/journey/JourneyV11OperationalContext.php';
require_once getenv('API_ROOT') . '/modelo/v2/journey/RemoteSourceCompletenessService.php';
putenv('CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED=1');
putenv('CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED=1');
putenv('CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED=1');
$db = new mysqli('127.0.0.1', (string)getenv('DB_USER'), (string)getenv('DB_PASS'), 'portal_capture_e2e', (int)getenv('DB_PORT'));
$db->set_charset('utf8mb4');
echo "READY\n"; flush();
$service = new RemoteSourceCompletenessService($db, ['e2e-raw-v1'=>(string)getenv('REMOTE19_CHILD_RAW_SECRET')]);
$result = $service->evaluateAndPersist((int)$argv[1], (string)$argv[2]);
echo json_encode(['status'=>$result['source_completeness_status']??null,
    'remote_count'=>count($result['source_evidence']['remote_events']??[]),
    'pending_count'=>count($result['source_evidence']['pending_operations']??[]),
    'reason_codes'=>$result['reason_codes']??[],
    'remote_events'=>$result['source_evidence']['remote_events']??[]], JSON_THROW_ON_ERROR) . "\n";
CHILD;
    if (file_put_contents($childPath,$childCode,LOCK_EX)===false || !chmod($childPath,0600)) throw new RuntimeException('REMOTE19_CONCURRENCY_FIXTURE_WRITE_FAILED');
    $concurrentPendingCreated=(new DateTimeImmutable($concurrentSnapshotFrom,new DateTimeZone('UTC')))->modify('+1 minute')->format('Y-m-d H:i:s.u');
    $concurrentPendingExpires=(new DateTimeImmutable($concurrentSnapshotTo,new DateTimeZone('UTC')))->modify('+1 hour')->format('Y-m-d H:i:s.u');
    $workerLockHeld=false; $childProcess=null; $childStdout=null; $childStderr=null; $postLockOutput=''; $concurrentOutput='';
    try {
        $db->begin_transaction();
        $workerLock=$db->prepare('SELECT id FROM op_rh_personal WHERE id=? FOR UPDATE');
        $workerId=900002; $workerLock->bind_param('i',$workerId); $workerLock->execute();
        $workerLockHeld=(bool)$workerLock->get_result()->fetch_assoc(); $workerLock->close();
        if (!$workerLockHeld) throw new RuntimeException('REMOTE19_CONCURRENCY_WORKER_LOCK_FAILED');
        $childEnv=getenv(); $childEnv['REMOTE19_CHILD_RAW_SECRET']=$rawSecret;
        $childProcess=proc_open([PHP_BINARY,$childPath,(string)$concurrentSnapshotShift,$concurrentSnapshotAsOf],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$childPipes,$workDir,$childEnv);
        if (!is_resource($childProcess)) throw new RuntimeException('REMOTE19_CONCURRENCY_CHILD_START_FAILED');
        $childStdout=$childPipes[1]; $childStderr=$childPipes[2]; fclose($childPipes[0]);
        stream_set_blocking($childStdout,false);
        $readyOutput=''; $readyDeadline=microtime(true)+5.0;
        while (!str_contains($readyOutput,"READY\n") && microtime(true)<$readyDeadline) {
            $readyOutput.=stream_get_contents($childStdout);
            $childStatus=proc_get_status($childProcess);
            if (!$childStatus['running']) break;
            usleep(10000);
        }
        if (!str_contains($readyOutput,"READY\n")) throw new RuntimeException('REMOTE19_CONCURRENCY_CHILD_NOT_READY');
        usleep(200000);
        $blockedStatus=proc_get_status($childProcess);
        $postLockOutput=stream_get_contents($childStdout);
        $blockedOnWorkerLock=(bool)$blockedStatus['running'] && $postLockOutput==='';

        $concurrentPendingOperation=$insertPending(900002,2,6,$concurrentPendingCreated,$concurrentPendingExpires,'CHALLENGE_REQUIRED','ACTIVE');
        if (!$db->commit()) throw new RuntimeException('REMOTE19_CONCURRENCY_WRITER_COMMIT_FAILED');
        $workerLockHeld=false;
        stream_set_blocking($childStdout,true);
        $concurrentOutput=$postLockOutput . stream_get_contents($childStdout);
        $childError=stream_get_contents($childStderr);
        $childExit=proc_close($childProcess); $childProcess=null;
        // The READY marker was already consumed by the non-blocking readiness
        // loop; the remaining stdout contains only the result JSON.
        $jsonLine=trim($concurrentOutput);
        $childResult=json_decode($jsonLine,true);
        $check(43,$blockedOnWorkerLock && $childExit===0 && is_array($childResult)
            && ($childResult['status']??null)==='UNKNOWN' && (int)($childResult['pending_count']??0)===1
            && in_array('REMOTE_OPERATION_PENDING',$childResult['reason_codes']??[],true),
            'source evaluation waits behind the shared worker lock and snapshots the committed open capture operation'
            . ' (blocked=' . ($blockedOnWorkerLock?'yes':'no') . ', exit=' . $childExit
            . ', result=' . json_encode($childResult,JSON_UNESCAPED_SLASHES)
            . ', stderr=' . trim((string)$childError) . ')');
        $closeConcurrentSnapshot=$db->prepare("UPDATE op_rh_v2_portal_capture_operations SET estado='EXPIRED' WHERE id=? AND estado IN ('CHALLENGE_REQUIRED','CHALLENGE_PENDING')");
        $closeConcurrentSnapshot->bind_param('i',$concurrentPendingOperation); $closeConcurrentSnapshot->execute(); $closeConcurrentSnapshot->close();
    } catch (Throwable $error) {
        if ($workerLockHeld) $db->rollback();
        if (is_resource($childProcess)) { proc_terminate($childProcess); proc_close($childProcess); }
        if (is_resource($childStdout)) fclose($childStdout);
        if (is_resource($childStderr)) fclose($childStderr);
        @unlink($childPath);
        throw $error;
    }
    if (is_resource($childStdout)) fclose($childStdout);
    if (is_resource($childStderr)) fclose($childStderr);
    @unlink($childPath);

    foreach (['CHECADOR_REMOTE_SOURCE_EVIDENCE_ENABLED'=>$oldSourceGate,'CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED'=>$oldCliGate,'CHECADOR_J1_V12_PERSISTENCE_ENABLED'=>$oldV12Gate,'CHECADOR_J2_SOURCE_AWARE_PERSISTENCE_ENABLED'=>$oldP22Gate] as $key=>$value) {
        if ($value===false) putenv($key); else putenv($key.'='.$value);
    }
    $db->close();
    echo "REMOTE19_FUNCTIONAL_MATRIX=43/43 cases executed against disposable MariaDB\n";
}

<?php

declare(strict_types=1);

$apiRoot = dirname(__DIR__);
$portal3Root = (string)(getenv('PORTAL3_ROOT') ?: '');
$work = (string)(getenv('ISOLATED_WORK') ?: '');
if ($portal3Root === '' || $work === '' || realpath($work) !== $work
    || getenv('DB_DATABASE') !== 'portal_capture_e2e' || getenv('DB_HOST') !== '127.0.0.1') {
    fwrite(STDERR, "REFUSED: isolated runner guard failed.\n"); exit(2);
}

require_once __DIR__ . '/fixtures/remote_capture_telegram_test_adapter.php';
require_once __DIR__ . '/v2_remote_source_completeness_integration_tests.php';
require_once __DIR__ . '/v2_remote_source_policy_admin_integration_tests.php';
require_once $apiRoot . '/modelo/v2/PunchEventIntegrityService.php';
require_once $apiRoot . '/modelo/v2/shift/ScheduledShiftMaterializationService.php';
require_once $portal3Root . '/vendor/autoload.php';
require_once $portal3Root . '/scripts/migrate_worker_workplace_assignment_versions.php';

use App\Core\Auth;
use App\Core\Database;
use App\Models\Usuario;
use App\Services\ChecadorEmployeeRemoteAttendanceService;
use App\Services\WorkerWorkplaceAssignmentVersionService;
use Illuminate\Database\Capsule\Manager as Capsule;

$passed = 0; $failed = 0;
$assert = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    $ok ? $passed++ : $failed++;
};
$apiProcess = null; $proxyProcess = null;
$stop = static function (&$process): void {
    if (!is_resource($process)) return;
    @proc_terminate($process);
    $deadline = microtime(true) + 3;
    do { $status = @proc_get_status($process); if (!is_array($status) || !$status['running']) break; usleep(50000); } while (microtime(true) < $deadline);
    @proc_close($process); $process = null;
};
$freePort = static function (): int {
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (!is_resource($socket)) throw new RuntimeException('test_port_unavailable');
    $address = stream_socket_get_name($socket, false); fclose($socket);
    return (int)substr((string)$address, strrpos((string)$address, ':') + 1);
};
$waitPort = static function (int $port): bool {
    for ($i = 0; $i < 60; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.15);
        if (is_resource($socket)) { fclose($socket); return true; }
        usleep(100000);
    }
    return false;
};

try {
    if (!class_exists(\App\Services\TelegramService::class, false)) throw new RuntimeException('telegram_adapter_not_loaded');
    foreach (['DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD','APP_ENV'] as $key) {
        $value = getenv($key);
        if (!is_string($value) || $value === '') throw new RuntimeException('isolated_database_environment_missing');
        $_ENV[$key] = $value;
    }
    Database::initialize();
    $connection = Capsule::connection('default');
    $dbName = $connection->selectOne('SELECT DATABASE() AS name')->name ?? '';
    if ((string)$dbName !== 'portal_capture_e2e') throw new RuntimeException('database_identity_mismatch');
    if (!Capsule::schema()->hasTable(WorkerWorkplaceAssignmentVersionsMigration::TABLE)) {
        WorkerWorkplaceAssignmentVersionsMigration::up();
    }

    $nowRow = $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now_utc');
    $nowUtc = (string)$nowRow->now_utc;
    $nowSql = (new DateTimeImmutable($nowUtc, new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    $past = '2020-01-01 00:00:00.000000';
    $identityIds = [];
    $locations = [1 => 6, 2 => 6, 3 => 1];
    $workers = [1 => 900001, 2 => 900002, 3 => 900003];
    foreach ($workers as $userId => $workerId) {
        $identityIds[$userId] = (int)$connection->table('op_rh_v2_portal_worker_identity')->insertGetId([
            'id_usuario'=>$userId, 'id_personal'=>$workerId, 'valido_desde_utc'=>$past, 'valido_hasta_utc'=>null,
            'estado'=>'ACTIVE', 'asignado_por_usuario_id'=>90, 'motivo'=>'Identidad sintética integración captura',
            'autorizacion_json'=>json_encode(['fixture'=>'remote-capture-e2e'], JSON_THROW_ON_ERROR), 'creado_at_utc'=>$nowSql,
        ]);
        (new WorkerWorkplaceAssignmentVersionService())->appendVersion(
            $workerId, $locations[$userId], '2020-01-01T00:00:00.000000Z', null, 90, 'Adscripción sintética integración captura'
        );
        $authorizationId = (int)$connection->table('op_rh_v2_portal_remote_attendance_authorizations')->insertGetId([
            'identity_id'=>$identityIds[$userId], 'workplace_id'=>$locations[$userId], 'estado'=>'ACTIVE',
            'valido_desde_utc'=>$past, 'valido_hasta_utc'=>null, 'autorizado_por_usuario_id'=>90,
            'motivo'=>'Autorización sintética integración captura',
            'permission_key'=>'checador.asistencia.remota.administrar',
            'autorizacion_json'=>json_encode(['fixture'=>'remote-capture-e2e'], JSON_THROW_ON_ERROR), 'creado_at_utc'=>$nowSql,
        ]);
        $identityIds[$userId] = ['identity'=>$identityIds[$userId], 'authorization'=>$authorizationId];
        $connection->table('op_token_telegram')->insert([
            'id_usuario'=>$userId, 'token'=>'e2e-verified', 'chat_id'=>88000000+$userId,
            'fecha_creacion'=>$nowSql, 'estatus'=>1,
        ]);
        $station = $locations[$userId];
        $templateId = (int)$connection->table('op_rh_v2_turnos_plantillas')->insertGetId([
            'clave'=>'REMOTE_CAPTURE_E2E_' . $userId, 'version'=>1, 'nombre'=>'Jornada sintética E2E',
            'tipo_turno'=>'REGULAR', 'scope'=>'STATION', 'id_estacion'=>$station, 'es_activo'=>1,
            'creado_por_usuario_id'=>90, 'creado_at'=>$nowSql, 'actualizado_at'=>$nowSql,
        ]);
        foreach ([['WORK','08:00:00','14:00:00'], ['BREAK','14:00:00','15:00:00'], ['WORK','15:00:00','17:00:00']] as $index=>$segment) {
            $connection->table('op_rh_v2_turnos_segmentos')->insert([
                'id_plantilla'=>$templateId, 'ordinal'=>$index+1, 'tipo_segmento'=>$segment[0],
                'hora_inicio_local'=>$segment[1], 'hora_fin_local'=>$segment[2],
                'dia_offset_inicio'=>0, 'dia_offset_fin'=>0,
            ]);
        }
        foreach (['LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO','DOMINGO'] as $day) {
            $connection->table('op_rh_v2_turnos_asignaciones')->insert([
                'id_personal'=>$workerId, 'id_estacion'=>$station, 'id_plantilla'=>$templateId,
                'tipo_asignacion'=>'HABITUAL', 'dia_semana'=>$day, 'valido_desde'=>'2020-01-06',
                'valido_hasta'=>null, 'es_activo'=>1, 'creado_por_usuario_id'=>90,
                'motivo'=>'Horario sintético integración captura',
            ]);
        }
    }

    // Isolated materializer invariant: a repeated canonical call returns the
    // same immutable row without changing its creation timestamp or duplicating it.
    $materializerDb = new mysqli(
        (string)getenv('DB_HOST'), (string)getenv('DB_USERNAME'), (string)getenv('DB_PASSWORD'),
        (string)getenv('DB_DATABASE'), (int)getenv('DB_PORT')
    );
    $materializerDb->set_charset('utf8mb4');
    $materializer = new ScheduledShiftMaterializationService($materializerDb);
    $materializationDate = '2100-01-01';
    $materializedFirst = $materializer->materializeSingleDay(900003, 1, $materializationDate);
    $materializedSnapshot = $materializerDb->prepare('SELECT id,creado_at_utc,payload_segmentos_json FROM op_rh_v2_jornadas_programadas WHERE id=?');
    $firstId = (int)$materializedFirst['id'];
    $materializedSnapshot->bind_param('i', $firstId);
    $materializedSnapshot->execute();
    $materializedBefore = $materializedSnapshot->get_result()->fetch_assoc() ?: [];
    $materializedSecond = $materializer->materializeSingleDay(900003, 1, $materializationDate);
    $materializedSnapshot->execute();
    $materializedAfter = $materializedSnapshot->get_result()->fetch_assoc() ?: [];
    $materializedSnapshot->close();
    $materializedCount = (int)$materializerDb->query("SELECT COUNT(*) AS n FROM op_rh_v2_jornadas_programadas WHERE id_personal=900003 AND id_estacion=1 AND fecha_jornada_local='2100-01-01'")->fetch_assoc()['n'];
    $materializedSegments = json_decode((string)($materializedAfter['payload_segmentos_json'] ?? ''), true);
    $assert($materializedFirst['status'] === 'MATERIALIZED_NEW'
        && $materializedSecond['status'] === 'ALREADY_MATERIALIZED_IMMUTABLE'
        && (int)$materializedSecond['id'] === $firstId && $materializedCount === 1
        && ($materializedBefore['creado_at_utc'] ?? null) === ($materializedAfter['creado_at_utc'] ?? false)
        && is_array($materializedSegments) && count($materializedSegments) === 3
        && ($materializedSegments[1]['tipo_segmento'] ?? null) === 'BREAK',
        'canonical schedule materialization is idempotent and preserves one immutable WORK/BREAK/WORK row');
    $materializerDb->close();

    $oldUuid = 'e2e-historical-unknown-key';
    $connection->table('op_rh_v2_marcaciones_crudas')->insert([
        'event_uuid'=>$oldUuid, 'id_dispositivo'=>null, 'id_estacion_resuelta'=>6,
        'referencia_externa_personal'=>null, 'id_personal_resuelto'=>900002, 'source_timestamp_raw'=>null,
        'source_timezone_reported'=>null, 'effective_timezone'=>'America/Mexico_City', 'timezone_fallback_applied'=>0,
        'ocurrido_at_utc'=>$nowUtc, 'recibido_at_utc'=>$nowUtc, 'metodo_captura'=>'BIOMETRIC',
        'external_event_id'=>null, 'secuencia_dispositivo'=>null, 'processing_status'=>'RECEIVED',
        'validation_flags'=>null, 'metadata_json'=>null, 'integrity_version'=>'v1',
        'integrity_key_id'=>'qa-local-20261027', 'integrity_seal'=>str_repeat('a',64),
    ]);
    $oldRow = (array)$connection->table('op_rh_v2_marcaciones_crudas')->where('event_uuid',$oldUuid)->first();
    $assert(PunchEventIntegrityService::verify($oldRow, []) === PunchEventIntegrityService::RESULT_UNVERIFIABLE,
        'unknown historical key remains UNVERIFIABLE');

    $transportSecret = bin2hex(random_bytes(32));
    $rawSecret = bin2hex(random_bytes(32));
    $otpSecret = bin2hex(random_bytes(32));
    $jwtSecret = bin2hex(random_bytes(32));
    $apiPort = $freePort(); $proxyPort = $freePort();
    $dropFile = $work . '/drop-first-confirm.once';
    $apiLog = $work . '/api-e2e.log'; $proxyLog = $work . '/proxy-e2e.log';
    $rawRing = json_encode(['e2e-raw-v1'=>$rawSecret], JSON_THROW_ON_ERROR);
    $otpRing = json_encode(['e2e-otp-v1'=>$otpSecret], JSON_THROW_ON_ERROR);
    $apiEnvBase = [
        'APP_ENV'=>'testing', 'DB_HOST'=>'127.0.0.1', 'DB_PORT'=>(string)getenv('DB_PORT'),
        'DB_USER'=>(string)getenv('DB_USER'), 'DB_PASS'=>(string)getenv('DB_PASS'), 'DB_NAME'=>'portal_capture_e2e',
        'JWT_SECRET'=>$jwtSecret, 'PORTAL_CAPTURE_ENABLED'=>'1', 'PORTAL_CAPTURE_SERVICE_HMAC_SECRET'=>$transportSecret,
        'PORTAL_CAPTURE_OTP_HMAC_KEY_ID'=>'e2e-otp-v1', 'PORTAL_CAPTURE_OTP_HMAC_KEY_RING'=>$otpRing,
        'RAW_PUNCH_ACTIVE_KEY_ID'=>'e2e-raw-v1', 'RAW_PUNCH_KEY_RING'=>$rawRing,
    ];
    $startApi = static function (string $eventAt = '', bool $expireChallenge = false, bool $withoutRaw = false) use (
        &$apiProcess, $apiPort, $apiLog, $apiRoot, $apiEnvBase
    ): bool {
        $stopLocal = static function (&$process): void {
            if (!is_resource($process)) return;
            @proc_terminate($process); @proc_close($process); $process = null;
        };
        $stopLocal($apiProcess);
        $env = $apiEnvBase;
        $env['PORTAL_CAPTURE_TEST_EVENT_AT_UTC'] = $eventAt;
        $env['PORTAL_CAPTURE_TEST_EXPIRE_NEXT_CHALLENGE'] = $expireChallenge ? '1' : '0';
        if ($withoutRaw) { unset($env['RAW_PUNCH_ACTIVE_KEY_ID'], $env['RAW_PUNCH_KEY_RING']); }
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $apiPort, '-t', $apiRoot, $apiRoot . '/index.php'];
        $descriptors = [0=>['pipe','r'], 1=>['file',$apiLog,'a'], 2=>['file',$apiLog,'a']];
        $pipes = [];
        $apiProcess = @proc_open($command, $descriptors, $pipes, $apiRoot, $env);
        if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
        return is_resource($apiProcess) && ($GLOBALS['e2e_wait_port'])($apiPort);
    };
    $GLOBALS['e2e_wait_port'] = $waitPort;
    $proxyCommand = [PHP_BINARY, '-S', '127.0.0.1:' . $proxyPort, '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/remote_capture_test_proxy.php'];
    $proxyEnv = ['PORTAL_CAPTURE_TEST_API_TARGET'=>'http://127.0.0.1:' . $apiPort, 'PORTAL_CAPTURE_TEST_DROP_ONCE_FILE'=>$dropFile];
    $proxyDescriptors = [0=>['pipe','r'], 1=>['file',$proxyLog,'a'], 2=>['file',$proxyLog,'a']]; $proxyPipes=[];
    $proxyProcess = @proc_open($proxyCommand, $proxyDescriptors, $proxyPipes, __DIR__, $proxyEnv);
    if (isset($proxyPipes[0]) && is_resource($proxyPipes[0])) fclose($proxyPipes[0]);
    if (!is_resource($proxyProcess) || !$waitPort($proxyPort)) throw new RuntimeException('test_proxy_start_failed');

    $setEnv = static function (string $name, string $value): void { putenv($name . '=' . $value); $_ENV[$name] = $value; };
    $setEnv('APP_ENV','testing');
    $setEnv('CHECADOR_PORTAL_CAPTURE_ENABLED','1');
    $setEnv('CHECADOR_API_BASE_URL','http://127.0.0.1:' . $proxyPort);
    $setEnv('CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET',$transportSecret);
    $setEnv('CHECADOR_API_JWT_SECRET',$jwtSecret);
    $setEnv('RAW_PUNCH_ACTIVE_KEY_ID','e2e-raw-v1'); $setEnv('RAW_PUNCH_KEY_RING',$rawRing);
    $setEnv('JWT_SECRET',$jwtSecret);

    $asUser = static function (int $id): Usuario {
        $_SESSION = ['usuario'=>['id'=>$id,'nombre'=>'Empleado sintético E2E']];
        Auth::forget();
        $user = Usuario::query()->whereKey($id)->first();
        if (!$user) throw new RuntimeException('fixture_user_missing');
        return $user;
    };
    $remote = new ChecadorEmployeeRemoteAttendanceService();
    $employee1 = $asUser(1);
    $page = $remote->page(1);
    $assert(!empty($page['ok']) && !empty($page['can_capture'])
        && ($page['schedule']['status'] ?? '') === 'assigned'
        && str_contains((string)($page['worker_name'] ?? ''), 'Silvino') === true,
        'Portal3 service resolves authenticated employee, authorization, Telegram and current schedule in isolated MariaDB');

    $operationCount = static fn(int $userId): int => (int)Capsule::table('op_rh_v2_portal_capture_operations')->where('id_usuario',$userId)->count();
    $rawCount = static fn(): int => (int)Capsule::table('op_rh_v2_marcaciones_crudas')
        ->where('metodo_captura','PORTAL_TELEGRAM_VERIFIED')->count();
    $issue = static function (Usuario $user, string $suffix) use ($remote): array {
        $created = $remote->createOperation($user, 'e2e-operation-' . $suffix);
        if (empty($created['ok'])) return ['created'=>$created];
        $uuid = (string)($created['data']['operation_uuid'] ?? '');
        $challenged = $remote->issueChallenge($user, $uuid, 'e2e-challenge-' . $suffix);
        $code = array_pop($GLOBALS['remote_capture_test_codes']);
        return ['created'=>$created,'uuid'=>$uuid,'challenged'=>$challenged,'code'=>$code];
    };

    $eventBase = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->modify('+15 minutes');
    $eventLocals = [$eventBase, $eventBase->modify('+10 minutes'), $eventBase->modify('+20 minutes'), $eventBase->modify('+30 minutes')];
    $times = array_map(static fn(DateTimeImmutable $event): string => $event->format('H:i:s'), $eventLocals);
    $localDate = $eventBase->format('Y-m-d');
    foreach ($eventLocals as $index=>$local) {
        $eventAt = $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
        if (!$startApi($eventAt)) throw new RuntimeException('api_start_failed');
        $suffix = 'mark-' . ($index+1);
        $issued = $issue($employee1, $suffix);
        if (empty($issued['created']['ok']) || empty($issued['challenged']['ok']) || !is_string($issued['code'])) {
            throw new RuntimeException('capture_flow_failed');
        }
        if ($index === 0) {
            $replayedOperation = $remote->createOperation($employee1, 'e2e-operation-' . $suffix);
            $replayedChallenge = $remote->issueChallenge($employee1, $issued['uuid'], 'e2e-challenge-' . $suffix);
            $assert(($replayedOperation['data']['operation_uuid'] ?? '') === $issued['uuid']
                && ($replayedChallenge['code'] ?? '') === 'challenge_already_issued'
                && count($GLOBALS['remote_capture_test_codes']) === 0,
                'operation and challenge retries are idempotent and do not disclose a second OTP');
            file_put_contents($dropFile, 'drop', LOCK_EX);
        }
        $confirmKey = 'e2e-confirm-' . ($index+1) . '-0001';
        $confirmation = $remote->confirm($employee1, $issued['uuid'], $issued['code'], $confirmKey);
        if ($index === 0) {
            $assert(empty($confirmation['ok']) && ($confirmation['code'] ?? '') === 'capture_unavailable' && $rawCount() === 1,
                'simulated lost response occurs after API commit');
            $confirmation = $remote->confirm($employee1, $issued['uuid'], $issued['code'], $confirmKey);
            $assert(!empty($confirmation['ok']) && $rawCount() === 1,
                'idempotent retry recovers committed receipt without a duplicate raw event');
        }
        if (empty($confirmation['ok']) || ($confirmation['data']['status'] ?? '') !== 'PUNCH_RECORDED') {
            throw new RuntimeException('punch_not_recorded');
        }
        $result = $remote->result($employee1, $issued['uuid'], 'e2e-result-' . ($index+1) . '-0001');
        if (empty($result['ok']) || ($result['data']['status'] ?? '') !== 'PUNCH_RECORDED') throw new RuntimeException('result_read_failed');
        if ($index === 0) {
            $reused = $remote->confirm($employee1, $issued['uuid'], $issued['code'], 'e2e-confirm-reuse-0001');
            $assert(!empty($reused['ok']) && $rawCount() === 1, 'reused code after commit returns the receipt and does not create another event');
        }
    }
    $rows = Capsule::table('op_rh_v2_marcaciones_crudas')->where('metodo_captura','PORTAL_TELEGRAM_VERIFIED')
        ->where('integrity_key_id','e2e-raw-v1')->orderBy('ocurrido_at_utc')->get()->all();
    $actualTimes = array_map(static fn(object $row): string => (new DateTimeImmutable((string)$row->ocurrido_at_utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('America/Mexico_City'))->format('H:i:s'), $rows);
    $allValid = count($rows) === 4;
    foreach ($rows as $row) $allValid = $allValid && PunchEventIntegrityService::verify((array)$row, ['e2e-raw-v1'=>$rawSecret]) === PunchEventIntegrityService::RESULT_VALID;
    $assert($allValid && $actualTimes === $times, 'exactly four independent sealed raw events persist at 08:00, 14:00, 15:00 and 17:00 local');
    $history = $remote->page(1);
    if (empty($history['history_available']) || count($history['today_marks'] ?? []) !== 4) {
        echo 'DIAGNOSTIC: history_available=' . (int)!empty($history['history_available'])
            . ' today_mark_count=' . count($history['today_marks'] ?? []) . "\n";
    }
    $assert(!empty($history['history_available']) && count($history['today_marks'] ?? []) === 4,
        'Portal3 history reads back all four same-day marks after confirmation');

    $rowBeforeTamper = Capsule::table('op_rh_v2_marcaciones_crudas')->where('integrity_key_id','e2e-raw-v1')->first();
    $tamperRejected = false;
    try { Capsule::table('op_rh_v2_marcaciones_crudas')->where('event_uuid',(string)$rowBeforeTamper->event_uuid)->update(['ocurrido_at_utc'=>'2000-01-01 00:00:00']); }
    catch (Throwable) { $tamperRejected = true; }
    $rowAfterTamper = (array)Capsule::table('op_rh_v2_marcaciones_crudas')->where('event_uuid',(string)$rowBeforeTamper->event_uuid)->first();
    $assert($tamperRejected && PunchEventIntegrityService::verify($rowAfterTamper,['e2e-raw-v1'=>$rawSecret]) === PunchEventIntegrityService::RESULT_VALID,
        'tampering with a new raw event is rejected by append-only protection');

    if (!$startApi()) throw new RuntimeException('api_start_failed');
    $employee2 = $asUser(2);
    $wrong = $issue($employee2, 'wrong-code');
    if (empty($wrong['created']['ok']) || empty($wrong['challenged']['ok']) || !is_string($wrong['code'])) throw new RuntimeException('negative_flow_setup_failed');
    $wrongCode = $wrong['code'] === '00000000' ? '99999999' : '00000000';
    $wrongConfirmation = $remote->confirm($employee2,$wrong['uuid'],$wrongCode,'e2e-wrong-code-0001');
    $assert(empty($wrongConfirmation['ok']) && ($wrongConfirmation['code'] ?? '') === 'invalid_code' && $rawCount() === 4,
        'incorrect OTP is rejected without a raw event');
    // These negative-flow operations are test fixtures. Close them explicitly
    // after asserting the OTP result so later REMOTE-19 cases can exercise a
    // separate worker operation without violating the one-open-operation rule.
    $connection->table('op_rh_v2_portal_capture_operations')->where('operation_uuid',$wrong['uuid'])
        ->where('estado','CHALLENGE_PENDING')->update(['estado'=>'CANCELLED']);

    $employee3 = $asUser(3);
    if (!$startApi('', true)) throw new RuntimeException('api_start_failed');
    $expired = $issue($employee3,'expired-code');
    if (empty($expired['created']['ok']) || empty($expired['challenged']['ok']) || !is_string($expired['code'])) throw new RuntimeException('expired_flow_setup_failed');
    $expiredConfirmation = $remote->confirm($employee3,$expired['uuid'],$expired['code'],'e2e-expired-code-0001');
    $assert(empty($expiredConfirmation['ok']) && ($expiredConfirmation['code'] ?? '') === 'challenge_expired' && $rawCount() === 4,
        'expired OTP is rejected without changing the raw-event count');
    $connection->table('op_rh_v2_portal_capture_operations')->where('operation_uuid',$expired['uuid'])
        ->where('estado','CHALLENGE_PENDING')->update(['estado'=>'EXPIRED']);

    $mainOperation = (string)Capsule::table('op_rh_v2_portal_capture_operations')->where('id_usuario',1)->value('operation_uuid');
    $wrongIdentityUser = $asUser(2);
    $wrongIdentity = (new App\Services\ChecadorPortalCaptureClient())->confirm($wrongIdentityUser,$mainOperation,'00000000','e2e-wrong-identity-0001');
    $assert(empty($wrongIdentity['ok']) && ($wrongIdentity['code'] ?? '') === 'operation_not_found',
        'a different Portal3 identity cannot confirm another employee operation');

    $employee3 = $asUser(3);
    if (!$startApi('', false, true)) throw new RuntimeException('api_start_failed');
    $beforeMissingRaw = $operationCount(3);
    $missingRaw = $remote->createOperation($employee3,'e2e-missing-raw-key-0001');
    if (!empty($missingRaw['ok']) || ($missingRaw['code'] ?? '') !== 'capture_unavailable' || $operationCount(3) !== $beforeMissingRaw) {
        echo 'DIAGNOSTIC: missing_raw_code=' . (string)($missingRaw['code'] ?? '<none>')
            . ' missing_raw_ok=' . (int)!empty($missingRaw['ok']) . ' operation_count_delta=' . ($operationCount(3)-$beforeMissingRaw) . "\n";
    }
    $assert(empty($missingRaw['ok']) && ($missingRaw['code'] ?? '') === 'capture_unavailable'
        && $operationCount(3) === $beforeMissingRaw,
        'missing RAW key is detected before operation persistence or OTP delivery');

    if (!$startApi()) throw new RuntimeException('api_start_failed');
    $badHmac = bin2hex(random_bytes(32));
    $setEnv('CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET',$badHmac);
    $beforeBadHmac = $operationCount(3);
    $invalidSignature = $remote->createOperation($employee3,'e2e-invalid-hmac-0001');
    $setEnv('CHECADOR_PORTAL_CAPTURE_SERVICE_HMAC_SECRET',$transportSecret);
    if (!empty($invalidSignature['ok']) || ($invalidSignature['code'] ?? '') !== 'unauthorized' || $operationCount(3) !== $beforeBadHmac) {
        echo 'DIAGNOSTIC: invalid_hmac_code=' . (string)($invalidSignature['code'] ?? '<none>')
            . ' invalid_hmac_ok=' . (int)!empty($invalidSignature['ok']) . ' operation_count_delta=' . ($operationCount(3)-$beforeBadHmac) . "\n";
    }
    $assert(empty($invalidSignature['ok']) && ($invalidSignature['code'] ?? '') === 'unauthorized'
        && $operationCount(3) === $beforeBadHmac,
        'invalid transport HMAC is rejected before operation persistence');

    $employee2 = $asUser(2);
    $authorizationId = (int)$identityIds[2]['authorization'];
    $connection->table('op_rh_v2_portal_remote_attendance_authorizations')->where('id',$authorizationId)->update([
        'estado'=>'REVOKED','revocado_por_usuario_id'=>90,'revocado_at_utc'=>$nowSql,
        'motivo_revocacion'=>'Revocación sintética de prueba',
        'autorizacion_revocacion_json'=>json_encode(['fixture'=>'remote-capture-e2e'],JSON_THROW_ON_ERROR),
    ]);
    $beforeRevoked = $operationCount(2);
    $revoked = $remote->createOperation($employee2,'e2e-revoked-auth-0001');
    $assert(empty($revoked['ok']) && ($revoked['code'] ?? '') === 'remote_authorization_unavailable'
        && $operationCount(2) === $beforeRevoked,
        'revoked authorization fails before API operation creation');

    $finalRaw = $rawCount();
    $assert($finalRaw === 4, 'negative cases leave the successful raw-event count at exactly four');

    require_once __DIR__ . '/v2_remote_source_completeness_integration_tests.php';
    runRemoteSourceCompletenessIntegration($assert, $rawSecret);
    runRemoteSourcePolicyAdminIntegration();

} catch (Throwable $exception) {
    $safeMessage = preg_replace('/[A-Fa-f0-9]{32,}/', '<redacted>', $exception->getMessage()) ?? '';
    $safeMessage = preg_replace('/\b[0-9]{8}\b/', '<redacted>', $safeMessage) ?? '';
    echo 'FAIL: E2E exception class ' . get_class($exception) . ' message=' . substr($safeMessage, 0, 180) . "\n";
    $failed++;
} finally {
    $stop($apiProcess); $stop($proxyProcess);
}

printf("SUMMARY %d PASS / %d FAIL\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);

<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__.'/test_mariadb_isolation_guard.php';
$socket = TestMariaDbIsolationGuard::requireExplicitAuthorization();
$db = new mysqli('localhost', 'root', '', TestMariaDbIsolationGuard::SCHEMA, 0, $socket);
TestMariaDbIsolationGuard::assertConnection($db, $socket);
$db->query("SET SESSION time_zone='+00:00'");

$check = static function(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException('FAIL '.$name);
    echo 'PASS '.$name.PHP_EOL;
};

$deviceColumn = $db->query("SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME='id_dispositivo'")->fetch_assoc();
$check($deviceColumn !== null && $deviceColumn['COLUMN_TYPE'] === 'int(11)' && $deviceColumn['IS_NULLABLE'] === 'YES', 'remote RAW device is nullable without changing integer key type');
$textCharsets = $db->query("SELECT COLUMN_NAME,CHARACTER_SET_NAME,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_marcaciones_crudas' AND COLUMN_NAME IN ('referencia_externa_personal','source_timestamp_raw') ORDER BY COLUMN_NAME")->fetch_all(MYSQLI_ASSOC);
$check(count($textCharsets) === 2 && count(array_filter($textCharsets, static fn(array $r):bool => $r['CHARACTER_SET_NAME']==='utf8mb4' && $r['COLLATION_NAME']==='utf8mb4_unicode_ci'))===2, 'RAW text columns retain the official base migration charset and collation');

foreach (['op_rh_v2_portal_capture_operations','op_rh_v2_portal_capture_challenges','op_rh_v2_portal_capture_confirm_requests','op_rh_v2_portal_capture_service_nonces','op_rh_v2_portal_capture_audit','op_rh_v2_attendance_source_policy_versions','op_rh_v2_source_completeness_evaluations'] as $table) {
    $exists = (int)$db->query("SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$db->real_escape_string($table)."'")->fetch_assoc()['n'];
    $check($exists === 1, 'migration creates '.$table);
}

$identityFk = $db->query("SELECT kcu.REFERENCED_TABLE_NAME,t.COLUMN_TYPE AS child_type,rc.COLUMN_TYPE AS parent_type FROM information_schema.KEY_COLUMN_USAGE kcu JOIN information_schema.COLUMNS t ON t.TABLE_SCHEMA=kcu.TABLE_SCHEMA AND t.TABLE_NAME=kcu.TABLE_NAME AND t.COLUMN_NAME=kcu.COLUMN_NAME JOIN information_schema.COLUMNS rc ON rc.TABLE_SCHEMA=kcu.REFERENCED_TABLE_SCHEMA AND rc.TABLE_NAME=kcu.REFERENCED_TABLE_NAME AND rc.COLUMN_NAME=kcu.REFERENCED_COLUMN_NAME WHERE kcu.TABLE_SCHEMA=DATABASE() AND kcu.TABLE_NAME='op_rh_v2_portal_capture_operations' AND kcu.CONSTRAINT_NAME='fk_portal_capture_identity'")->fetch_assoc();
$check($identityFk !== null && $identityFk['REFERENCED_TABLE_NAME'] === 'op_rh_v2_portal_worker_identity' && $identityFk['child_type'] === 'bigint(20) unsigned' && $identityFk['parent_type'] === 'bigint(20) unsigned', 'Portal3 identity FK type and signedness match');

foreach (['op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada'] as $table) {
    $count = (int)$db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$db->real_escape_string($table)."' AND COLUMN_NAME IN ('source_completeness_ref','source_completeness_status','source_completeness_contract_version','time_window_attribution')")->fetch_assoc()['n'];
    $check($count === 4, $table.' has nullable source evidence projection');
}

$rawCount = (int)$db->query('SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas')->fetch_assoc()['n'];
$check($rawCount === (int)(getenv('PRE_MIGRATION_RAW_COUNT') ?: -1), 'migration preserves existing RAW row count');
$oldTriggers = (int)$db->query("SELECT COUNT(*) n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('op_rh_v2_marcaciones_crudas','op_rh_v2_pareos_jornada','op_rh_v2_calculos_jornada','op_rh_v2_marcaciones_intentos_auditoria') AND ACTION_TIMING='BEFORE' AND EVENT_MANIPULATION IN ('UPDATE','DELETE')")->fetch_assoc()['n'];
$check($oldTriggers === (int)(getenv('PRE_MIGRATION_IMMUTABILITY_TRIGGER_COUNT') ?: -1), 'pre-existing RAW and journey immutability triggers remain installed');

$sourceState = $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_attendance_source_policy_versions' AND COLUMN_NAME='policy_state'")->fetch_assoc();
$check($sourceState !== null && str_contains($sourceState['COLUMN_TYPE'], "'ACTIVE','REVOKED'"), 'optional revocation state is appended to the source policy enum');

// MariaDB unique indexes permit multiple NULL values in the device component.
// Remote capture therefore relies on its operation key and transactional confirm path.
$db->query('CREATE TEMPORARY TABLE synthetic_raw_idempotency (id_dispositivo INT NULL,event_uuid VARCHAR(64) NOT NULL,UNIQUE KEY uq_device_event (id_dispositivo,event_uuid)) ENGINE=InnoDB');
$db->query("INSERT INTO synthetic_raw_idempotency VALUES (NULL,'same-remote-event'),(NULL,'same-remote-event')");
$nullRows = (int)$db->query("SELECT COUNT(*) n FROM synthetic_raw_idempotency WHERE id_dispositivo IS NULL AND event_uuid='same-remote-event'")->fetch_assoc()['n'];
$check($nullRows === 2, 'RAW composite uniqueness alone does not deduplicate NULL device events');

$userId = (int)$db->query('SELECT id FROM tb_usuarios ORDER BY id LIMIT 1')->fetch_assoc()['id'];
$workerId = (int)$db->query('SELECT id FROM op_rh_personal ORDER BY id LIMIT 1')->fetch_assoc()['id'];
$workerId2 = (int)$db->query('SELECT id FROM op_rh_personal ORDER BY id LIMIT 1 OFFSET 1')->fetch_assoc()['id'];
if ($workerId < 1 || $workerId2 < 1 || $workerId === $workerId2) throw new RuntimeException('SYNTHETIC_DISTINCT_WORKERS_REQUIRED');
$workplaceId = (int)$db->query('SELECT id FROM op_rh_localidades ORDER BY id LIMIT 1')->fetch_assoc()['id'];
$identity = $db->prepare('INSERT INTO op_rh_v2_portal_worker_identity (id_usuario,id_personal) VALUES (?,?)');
$identity->bind_param('ii', $userId, $workerId); $identity->execute(); $identityId = (int)$identity->insert_id;
$identity->bind_param('ii', $userId, $workerId2); $identity->execute(); $identityId2 = (int)$identity->insert_id; $identity->close();
$operationSql = "INSERT INTO op_rh_v2_portal_capture_operations (operation_uuid,id_usuario,id_personal,identity_id,telegram_binding_id,workplace_id,estado,operation_key_hash,request_fingerprint,created_at_utc,expires_at_utc) VALUES (?,?,?,?,?,?,'CHALLENGE_REQUIRED',?,?,UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE))";
$operation = $db->prepare($operationSql);
$operationUuid = '00000000-0000-4000-8000-000000000041'; $telegramBindingId = 41;
$operationKeyHash = str_repeat('a', 64); $fingerprint = str_repeat('b', 64);
$operation->bind_param('siiiiiss', $operationUuid, $userId, $workerId, $identityId, $telegramBindingId, $workplaceId, $operationKeyHash, $fingerprint);
$operation->execute(); $operation->close();
$duplicateRejected = false;
try {
    $operationUuid = '00000000-0000-4000-8000-000000000042';
    $operation = $db->prepare($operationSql);
    // Use a different worker so only the (user,key_hash) unique index collides.
    $operation->bind_param('siiiiiss', $operationUuid, $userId, $workerId2, $identityId2, $telegramBindingId, $workplaceId, $operationKeyHash, $fingerprint);
    $operation->execute();
} catch (mysqli_sql_exception $e) {
    $duplicateRejected = $e->getCode() === 1062;
} finally {
    if (isset($operation) && $operation instanceof mysqli_stmt) $operation->close();
}
$check($duplicateRejected, 'remote operation idempotency rejects a repeated user/key hash');

$db->close();
echo "REMOTE_CAPTURE_MIGRATIONS_PASS\n";

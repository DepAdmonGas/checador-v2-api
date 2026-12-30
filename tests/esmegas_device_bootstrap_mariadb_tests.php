<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/DeviceLinkV2Service.php';
require_once __DIR__ . '/../modelo/v2/DispositivoV2.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$socket = $argv[1] ?? '';
if (!preg_match('#\A/tmp/esmegas-bootstrap\.[a-zA-Z0-9]+/socket/mysql\.sock\z#D', $socket)
    || filetype($socket) !== 'socket' || realpath($socket) !== $socket) exit(2);
$db = new mysqli('localhost', 'root', '', 'esmegas_bootstrap_test', 0, $socket);
$identity = $db->query('SELECT @@hostname AS host, @@server_id AS server_id, DATABASE() AS db,
    CURRENT_USER() AS principal, VERSION() AS version, @@skip_networking AS offline, @@port AS port')->fetch_assoc();
if ($identity['host'] !== 'esmegas-bootstrap-test' || (int) $identity['server_id'] !== 719
    || $identity['db'] !== 'esmegas_bootstrap_test' || $identity['principal'] !== 'root@localhost'
    || !str_starts_with($identity['version'], '10.11.19-MariaDB') || (int) $identity['offline'] !== 1
    || (int) $identity['port'] !== 0 || (int) $db->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema=DATABASE()")->fetch_row()[0] !== 0) exit(2);
printf("MariaDB=%s PHP=%s\n", $identity['version'], PHP_VERSION);
$target = implode('/', array_slice($identity, 0, 4));
$root = dirname(__DIR__);
$db->query('CREATE TABLE tb_estaciones (id INT PRIMARY KEY, nombre VARCHAR(100), numlista INT, estatus INT) ENGINE=InnoDB');
$db->query('CREATE TABLE op_rh_localidades (id INT PRIMARY KEY, numlista INT) ENGINE=InnoDB');
$db->query('CREATE TABLE tb_usuarios (id INT PRIMARY KEY, estatus INT, id_puesto INT, id_gas INT) ENGINE=InnoDB');
$db->query('CREATE TABLE op_rh_personal (id INT PRIMARY KEY, estado INT, id_estacion INT, no_colaborador INT, nombre_completo VARCHAR(100), puesto INT) ENGINE=InnoDB');
$db->query("INSERT INTO tb_estaciones VALUES (6,'Esmegas',60,0),(7,'Fixture other',70,0)");
$db->query('INSERT INTO op_rh_localidades VALUES (601,60),(701,70)');
$db->query('INSERT INTO tb_usuarios VALUES (81,0,6,6)');
$applySql = static function (string $ddl) use ($db): void {
    $db->multi_query($ddl);
    do {
        if ($result = $db->store_result()) $result->free();
    } while ($db->more_results() && $db->next_result());
};
foreach ([
    "/tests/fixtures/op_rh_personal_localidad_version.sql",
    '/migraciones/v2/2026_10_01_000001_create_v2_temporary_access_tables.sql',
    '/migraciones/v2/2026_09_28_000001_create_v2_raw_punch_tables.sql',
    '/migraciones/v2/2026_10_05_000002_create_v2_level2_server_tables.sql',
    '/migraciones/v2/2026_10_02_000002_add_integrity_seal_to_raw_punches.sql',
    '/migraciones/v2/2026_10_12_000001_create_v2_workplace_timezone_authority.sql',
    '/migraciones/v2/2026_11_30_000001_add_v2_temporary_access_punch_binding.sql',
    '/migraciones/v2/2026_11_30_000002_temporary_access_dual_origin_v11.sql',
    '/migraciones/v2/2026_12_30_000001_create_device_bootstrap_audit.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/02_2026_12_23_000001_create_device_link_operation_tables.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/41_2026_12_23_000002_create_admin_pin_session_tables.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/09_2026_10_06_000001_create_v2_shift_scheduling_tables.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/19_2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/20_2026_11_02_000002_allow_explicit_day_off_assignments.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/23_2026_11_03_000004_m11_complete_configuration.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/24_2026_11_03_000005_m03_m04_local_templates_and_habitual_temporary_schedules.sql',
    '/docs/release/2026-12-29/PRODUCTION_API_02/migrations/28_CHECADOR_V2_COMODINES_COVERAGE_DDL_DERIVED_2026-11-09.sql'
] as $path) $applySql(file_get_contents($root . $path));

$pass = $fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) $pass++; else $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
};
$call = static function (array $overrides = [], bool $apply = false, bool $confirm = true, bool $enabled = true)
    use ($root, $target, $socket): array {
    $args = $overrides + ['target'=>$target, 'uuid'=>'11111111-1111-4111-8111-111111111111',
        'name'=>'Fixture reader', 'timezone'=>'America/Mexico_City', 'workplace'=>601,
        'actor'=>81, 'change'=>'TEST-01', 'reason'=>'Synthetic installation'];
    $cmd = ['/usr/bin/env', 'DB_PASS=', PHP_BINARY, '-d', 'mysqli.default_socket=' . $socket, $root . '/scripts/provision_esmegas_device.php',
        $apply ? '--apply' : '--dry-run'];
    foreach ($args as $key=>$value) $cmd[] = "--$key=$value";
    if ($apply && $confirm) $cmd[] = '--confirm=ESMEGAS:6:' . $args['uuid'] . ':' . $args['change'];
    $proc = proc_open($cmd, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $root, [
        'DB_HOST'=>'localhost','DB_NAME'=>'esmegas_bootstrap_test','DB_USER'=>'root','DB_PASS'=>'',
        'CHECADOR_ESMEGAS_DEVICE_BOOTSTRAP_ENABLED'=>$enabled ? '1' : '0',
    ]);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error = trim(stream_get_contents($pipes[2])); fclose($pipes[2]);
    return [proc_close($proc), json_decode($out, true) ?: [], $error];
};
$count = static fn(string $table): int => (int) $db->query("SELECT COUNT(*) FROM $table")->fetch_row()[0];
$counts = static fn(): array => array_map($count, ['op_rh_v2_dispositivos','op_rh_v2_dispositivo_estacion_historial',
    'op_rh_v2_device_bootstrap_audit','op_rh_v2_dispositivo_credenciales','op_rh_v2_device_biometric_grants']);
$status = static fn(array $r, string $s): bool => $r[0] === 0 && ($r[1]['status'] ?? '') === $s;
$denied = static fn(array $r, string $s): bool => $r[0] !== 0 && strtok($r[2], PHP_EOL) === $s;

$check($status($call(), 'WOULD_CREATE') && $counts() === [0,0,0,0,0], 'read-only preview leaves all tables empty');
$check($denied($call([], true, false), 'WRITE_CONFIRMATION_REQUIRED')
    && $denied($call([], true, true, false), 'WRITE_CONFIRMATION_REQUIRED'), 'apply requires exact confirmation and opt-in');
$check($denied($call(['target'=>'wrong']), 'DATABASE_IDENTITY_MISMATCH'), 'wrong server or schema rejected');
$check($denied($call(['workplace'=>701], true), 'ESMEGAS_STATION_MAPPING_MISMATCH'), 'wrong workplace rejected');
$db->query("UPDATE tb_estaciones SET nombre='Other fixture name' WHERE id=6");
$check($denied($call([], true), 'ESMEGAS_STATION_MAPPING_MISMATCH'), 'station 6 with wrong name rejected');
$db->query("UPDATE tb_estaciones SET nombre='Esmegas' WHERE id=6");
$check($denied($call(['actor'=>999], true), 'ACTIVE_ACTOR_REQUIRED'), 'unknown actor rejected');
$db->query("INSERT INTO op_rh_v2_dispositivos (uuid_dispositivo,id_estacion,nombre) VALUES
    ('11111111-1111-4111-8111-111111111111',7,'Fixture owned elsewhere')");
$check($denied($call([], true), 'UUID_ASSIGNED_TO_OTHER_STATION'), 'UUID at another station remains there');
$db->query('DELETE FROM op_rh_v2_dispositivos WHERE id_estacion=7');
$db->query("CREATE TRIGGER fixture_bootstrap_fail BEFORE INSERT ON op_rh_v2_device_bootstrap_audit
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rollback'");
$check($denied($call([], true), 'BOOTSTRAP_DEPENDENCY_OR_SQL_FAILURE') && $counts() === [0,0,0,0,0],
    'audit failure rolls back master and history');
$db->query('DROP TRIGGER fixture_bootstrap_fail');

$created = $call([], true);
$id = (int) ($created[1]['device_id'] ?? 0);
$check($status($created, 'CREATED') && $id > 0 && $counts() === [1,1,1,0,0], 'first master, history and audit committed together');
$audit = $db->query('SELECT * FROM op_rh_v2_device_bootstrap_audit')->fetch_assoc();
$check($audit && (int) $audit['actor_user_id'] === 81 && $audit['reason'] === 'Synthetic installation'
    && $audit['created_at_utc'] === ($created[1]['created_at_utc'] ?? null) && $audit['sql_principal'] === 'root@localhost'
    && $audit['device_uuid'] === ($created[1]['device_uuid'] ?? null)
    && (int) $audit['id_dispositivo'] === $id, 'audit retains actor, SQL principal, reason, identity and UTC');
$replay = $call([], true);
$check($status($replay, 'ALREADY_PROVISIONED') && $replay[1]['device_id'] === $id && $counts() === [1,1,1,0,0],
    'idempotent repeat reuses internal ID');
$check($denied($call(['change'=>'TEST-02'], true), 'BOOTSTRAP_STATE_CONFLICT'), 'duplicate UUID with another change rejected');
$check($denied($call(['uuid'=>'22222222-2222-4222-8222-222222222222'], true), 'STATION_INVENTORY_CONFLICT'),
    'second UUID at Esmegas rejected');

$token = bin2hex(random_bytes(32));
$hash = hash('sha256', $token);
$stmt = $db->prepare('INSERT INTO op_rh_v2_device_link_tokens
    (token_sha256,id_dispositivo,id_estacion,emitido_por_usuario_id,emitido_at_utc,expira_at_utc)
    VALUES (?,?,6,81,UTC_TIMESTAMP(6),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 15 MINUTE))');
$stmt->bind_param('si', $hash, $id);
$stmt->execute();
$stmt->close();
$link = new DeviceLinkV2Service();
$db->query("CREATE TRIGGER fixture_link_fail BEFORE INSERT ON op_rh_v2_device_biometric_grants
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rollback'");
$failed = false;
try { $link->consume($db, $token); } catch (mysqli_sql_exception) { $failed = true; }
$check($failed && $counts() === [1,1,1,0,0]
    && $db->query('SELECT consumido_at_utc FROM op_rh_v2_device_link_tokens')->fetch_row()[0] === null,
    'grant failure leaves token unconsumed and no credential');
$db->query('DROP TRIGGER fixture_link_fail');
require __DIR__ . '/fixtures/esmegas_windows_cgi.php';
[$linkCode, $linkBody] = $http('POST','/devices/link',['link_token'=>$token]);
$data = $linkBody['data'] ?? null;
$check($linkCode === 200 && array_keys($data ?? []) === ['device_id','device_uuid','credential_key',
    'device_secret','id_estacion','station_name','timezone'] && $data['station_name'] === 'Esmegas',
    'Windows link HTTP response has complete DTO');
$check($data && $data['device_id'] === $id && $data['id_estacion'] === 6 && $counts() === [1,1,1,1,1],
    'first link returns master and commits one credential and one grant');
if ($data) {
    foreach ([$data['device_uuid'], (string) $data['device_id']] as $index=>$header) {
        $auth = (new DispositivoV2())->autenticarCredencial($db, $header, $data['credential_key'], $data['device_secret']);
        $check(($auth['auth'] ?? false) && $auth['id_dispositivo'] === $id
            && DeviceBiometricGrantV2::authorized($db,$id,6,$auth['credential_id']),
            $index === 0 ? 'UUID authenticates with matching grant' : 'numeric ID authenticates with matching grant');
    }
}
$check($link->consume($db, $token) === null && $counts() === [1,1,1,1,1], 'used code rejected without rotating anything');
if ($data) require __DIR__ . '/fixtures/esmegas_windows_cases.php';
$applySql(file_get_contents($root . '/docs/operations/ESMEGAS_DEVICE_BOOTSTRAP_READ_ONLY.sql'));
$check($counts() === [1,1,1,1,1], 'production preflight queries execute read only on fixture');
echo "RESULT: $pass PASS / $fail FAIL\n";
exit($fail ? 1 : 0);

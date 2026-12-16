<?php
declare(strict_types=1);

use modelo\v2\journey\AdministrativeEvaluationService;

mysqli_report(MYSQLI_REPORT_OFF);

$testRoot = getenv('JL01B2_M06_TEST_ROOT') ?: '';
$socket = getenv('JL01B2_M06_TEST_SOCKET') ?: '';
if (getenv('JL01B2_ALLOW_DB_RESET') !== '1'
    || $testRoot === '' || realpath($testRoot) !== $testRoot
    || !preg_match('~\A/tmp/checador-m06-trigger-visibility-[A-Za-z0-9]+\z~D', $testRoot)
    || $socket !== $testRoot . '/mysql.sock') {
    fwrite(STDERR, "REFUSED: isolated test guard did not match.\n");
    exit(2);
}

$admin = new mysqli('localhost', 'root', '', '', 0, $socket);
if ($admin->connect_errno) {
    fwrite(STDERR, "REFUSED: could not connect to the isolated socket.\n");
    exit(2);
}
$identity = $admin->query('SELECT VERSION() AS version, @@skip_networking AS no_network, @@datadir AS datadir, @@socket AS socket')->fetch_assoc();
if ((int)($identity['no_network'] ?? 0) !== 1
    || rtrim((string)($identity['datadir'] ?? ''), '/') !== $testRoot . '/data'
    || ($identity['socket'] ?? '') !== $socket) {
    fwrite(STDERR, "REFUSED: server identity is not the isolated no-network instance.\n");
    exit(2);
}

$root = dirname(__DIR__);
$servicePath = $root . '/modelo/v2/journey/AdministrativeEvaluationService.php';
$migrationPath = $root . '/migraciones/v2/2026_12_16_000001_create_m06_trigger_metadata_probe.sql';
require_once $servicePath;

$database = 'jl01b2_m06_schema_test';
$runtimeUser = 'jl01b2_runtime';
$runtimePassword = 'synthetic-only';
$required = [
    'op_rh_v2_incidencias_revisiones' => [
        'id', 'creado_at_utc', 'id_m06_responsibility_version',
        'modalidad_autorizacion_m06', 'id_m06_authorization_evidence',
    ],
    'op_rh_v2_m06_responsibility_versions' => [
        'id', 'id_localidad', 'version_numero', 'id_version_anterior', 'efectiva_desde_utc',
        'efectiva_hasta_utc', 'creado_por_usuario_id', 'publicado_por_usuario_id', 'motivo',
        'idempotency_key_hash', 'payload_sha256', 'estado', 'creado_at_utc', 'publicado_at_utc',
    ],
    'op_rh_v2_m06_responsibility_workplace_control' => [
        'id_localidad', 'ultima_version_numero', 'ultima_version_id', 'creado_at_utc', 'actualizado_at_utc',
    ],
    'op_rh_v2_m06_responsibility_rules' => ['id', 'id_version', 'accion', 'tipo_incidencia', 'modalidad'],
    'op_rh_v2_m06_responsibility_rule_positions' => ['id_rule', 'id_puesto'],
    'op_rh_v2_m06_responsibility_rule_users' => ['id_rule', 'id_usuario'],
    'op_rh_v2_m06_responsibility_publication_evidence' => [
        'id', 'id_version', 'id_actor_usuario', 'id_puesto_actor', 'id_permission_grant', 'permission_key',
        'permission_principal_type', 'permission_principal_id', 'permission_grant_snapshot_json',
        'alcance_snapshot_json', 'payload_sha256', 'idempotency_key_hash', 'publicado_at_utc',
    ],
    'op_rh_v2_m06_authorization_evidence' => [
        'id', 'id_localidad', 'id_version_responsabilidad', 'id_politica_m11', 'accion', 'tipo_incidencia',
        'modalidad', 'actor_usuario_id', 'puesto_actor_id', 'permission_key', 'permission_grant_id',
        'permission_decision', 'permission_grant_snapshot_json', 'alcance_snapshot_json', 'nota_autorizacion',
        'idempotency_key_hash', 'evidence_sha256', 'created_at_utc',
    ],
    'op_rh_v2_m06_authorization_evidence_revisions' => ['id_evidence', 'id_incidencia_revision', 'relacion'],
];
$expectedTriggers = [
    'trg_m06_resp_version_insert_sequence', 'trg_m06_resp_control_insert_initial',
    'trg_m06_resp_control_update_successor', 'trg_m06_resp_control_no_delete',
    'trg_m06_resp_version_publish_only', 'trg_m06_resp_version_no_delete',
    'trg_m06_resp_rule_insert_draft', 'trg_m06_resp_rule_update_draft', 'trg_m06_resp_rule_delete_draft',
    'trg_m06_resp_position_insert_draft', 'trg_m06_resp_position_update_draft', 'trg_m06_resp_position_delete_draft',
    'trg_m06_resp_user_insert_draft', 'trg_m06_resp_user_update_draft', 'trg_m06_resp_user_delete_draft',
    'trg_m06_resp_publication_no_update', 'trg_m06_resp_publication_no_delete',
    'trg_m06_auth_evidence_no_update', 'trg_m06_auth_evidence_no_delete',
    'trg_m06_auth_link_no_update', 'trg_m06_auth_link_no_delete',
];

$assertions = 0;
$failures = 0;
$assert = static function (bool $ok, string $label) use (&$assertions, &$failures): void {
    $assertions++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: {$label}\n");
        return;
    }
    fwrite(STDOUT, "PASS: {$label}\n");
};
$run = static function (mysqli $db, string $sql): void {
    if (!$db->query($sql)) throw new RuntimeException('isolated fixture query failed');
};
$state = static function (mysqli $db): int {
    $service = new AdministrativeEvaluationService($db);
    $method = new ReflectionMethod($service, 'm06OperationalEvidenceSchemaState');
    $method->setAccessible(true);
    return (int)$method->invoke($service);
};
$connectRuntime = static function () use ($socket, $runtimeUser, $runtimePassword, $database): mysqli {
    $db = new mysqli('localhost', $runtimeUser, $runtimePassword, $database, 0, $socket);
    if ($db->connect_errno) throw new RuntimeException('isolated restricted connection failed');
    return $db;
};
$createTable = static function (mysqli $db, string $table, array $columns): void {
    $all = array_values(array_unique(array_merge(['fixture_id'], $columns)));
    $definitions = array_map(static fn(string $column): string => '`' . $column . '` BIGINT NULL', $all);
    $db->query('CREATE TABLE `' . $table . '` (' . implode(',', $definitions) . ') ENGINE=InnoDB');
};
$triggerTable = static function (string $name): string {
    return match (true) {
        str_starts_with($name, 'trg_m06_resp_control_') => 'op_rh_v2_m06_responsibility_workplace_control',
        str_starts_with($name, 'trg_m06_resp_version_') => 'op_rh_v2_m06_responsibility_versions',
        str_starts_with($name, 'trg_m06_resp_rule_') => 'op_rh_v2_m06_responsibility_rules',
        str_starts_with($name, 'trg_m06_resp_position_') => 'op_rh_v2_m06_responsibility_rule_positions',
        str_starts_with($name, 'trg_m06_resp_user_') => 'op_rh_v2_m06_responsibility_rule_users',
        str_starts_with($name, 'trg_m06_resp_publication_') => 'op_rh_v2_m06_responsibility_publication_evidence',
        str_starts_with($name, 'trg_m06_auth_evidence_') => 'op_rh_v2_m06_authorization_evidence',
        default => 'op_rh_v2_m06_authorization_evidence_revisions',
    };
};
$createTrigger = static function (mysqli $db, string $name) use ($triggerTable): void {
    $table = $triggerTable($name);
    $db->query('CREATE TRIGGER `' . $name . '` BEFORE INSERT ON `' . $table
        . '` FOR EACH ROW SET NEW.fixture_id = NEW.fixture_id');
};
$installRoutineFromMigration = static function (mysqli $db) use ($migrationPath, $database, $runtimeUser): void {
    $sql = file_get_contents($migrationPath);
    if (!is_string($sql)
        || !preg_match('/CREATE FUNCTION `m06_required_trigger_count`\(\).*?END\/\//s', $sql, $routineMatch)
        || !preg_match('/GRANT EXECUTE ON FUNCTION `bd_admongas_v2_preprod`\.`m06_required_trigger_count`\s+TO \'checador_motor_preprod\'@\'localhost\';/s', $sql, $grantMatch)) {
        throw new RuntimeException('M06 metadata migration contract not found');
    }
    $routine = substr($routineMatch[0], 0, -2);
    $grant = str_replace(
        [
            '`bd_admongas_v2_preprod`', "'checador_motor_preprod'",
        ],
        ['`' . $database . '`', "'" . $runtimeUser . "'"],
        $grantMatch[0]
    );
    if (!$db->query($routine) || !$db->query($grant)) throw new RuntimeException('M06 metadata routine install failed');
};

try {
    $serviceSource = file_get_contents($servicePath);
    $migrationSource = file_get_contents($migrationPath);
    $serviceList = is_string($serviceSource)
        && preg_match('/\$requiredTriggers\s*=\s*\[(.*?)\];/s', $serviceSource, $serviceListMatch)
        ? $serviceListMatch[1] : '';
    $routineSource = is_string($migrationSource)
        && preg_match('/CREATE FUNCTION `m06_required_trigger_count`\(\).*?END\/\//s', $migrationSource, $routineSourceMatch)
        ? $routineSourceMatch[0] : '';
    preg_match_all("/'(trg_m06_[a-z0-9_]+)'/", $serviceList, $serviceTriggerMatches);
    preg_match_all("/'(trg_m06_[a-z0-9_]+)'/", $routineSource, $routineTriggerMatches);
    $serviceTriggerNames = $serviceTriggerMatches[1] ?? [];
    $routineTriggerNames = $routineTriggerMatches[1] ?? [];
    $routineBody = str_contains($routineSource, 'BEGIN') ? substr($routineSource, strpos($routineSource, 'BEGIN') + 5) : '';
    $expectedNames = $expectedTriggers;
    sort($serviceTriggerNames, SORT_STRING);
    sort($routineTriggerNames, SORT_STRING);
    sort($expectedNames, SORT_STRING);
    $assert($serviceTriggerNames === $expectedNames, 'PHP schema gate retains the exact required trigger allowlist');
    $assert($routineTriggerNames === $expectedNames, 'SQL definer routine checks the exact same trigger allowlist');
    $assert(str_contains($routineSource, 'RETURNS SMALLINT UNSIGNED')
        && str_contains($routineSource, 'READS SQL DATA')
        && str_contains($routineSource, 'SQL SECURITY DEFINER')
        && str_contains($routineSource, 'FUNCTION `m06_required_trigger_count`()'),
        'SQL routine is zero-argument, definer-scoped, and read-only');
    $assert($routineBody !== '' && !preg_match('/\b(?:PREPARE|EXECUTE|CONCAT|INSERT|UPDATE|DELETE|ALTER|DROP|CREATE)\b/i', $routineBody),
        'SQL routine contains no dynamic SQL or mutation statements');

    $run($admin, 'DROP DATABASE IF EXISTS `' . $database . '`');
    $run($admin, "DROP USER IF EXISTS '{$runtimeUser}'@'localhost'");
    $run($admin, "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $run($admin, "CREATE USER '{$runtimeUser}'@'localhost' IDENTIFIED BY '{$runtimePassword}'");
    $admin->select_db($database);
    $run($admin, 'CREATE TABLE op_rh_v2_incidencias_revisiones (`id` BIGINT NULL, `creado_at_utc` DATETIME(6) NULL) ENGINE=InnoDB');
    $run($admin, "GRANT SELECT ON `{$database}`.op_rh_v2_incidencias_revisiones TO '{$runtimeUser}'@'localhost'");
    $runtime = $connectRuntime();
    $assert($state($runtime) === 0, 'historical schema remains accepted without the verification routine');
    $runtime->close();
    $runtime = null;

    $base = 'op_rh_v2_incidencias_revisiones';
    $run($admin, "ALTER TABLE `{$base}` ADD `id_m06_responsibility_version` BIGINT NULL, ADD `modalidad_autorizacion_m06` BIGINT NULL, ADD `id_m06_authorization_evidence` BIGINT NULL");
    foreach ($required as $table => $columns) {
        if ($table === $base) continue;
        $createTable($admin, $table, $columns);
        $run($admin, "GRANT SELECT ON `{$database}`.`{$table}` TO '{$runtimeUser}'@'localhost'");
    }
    $runtime = $connectRuntime();
    $assert($state($runtime) === -1, 'full schema blocks closed when the verifier routine is unavailable');
    $runtime->close();
    $runtime = null;

    foreach ($expectedTriggers as $trigger) $createTrigger($admin, $trigger);
    $installRoutineFromMigration($admin);
    $runtime = $connectRuntime();
    $runtimeIdentity = $runtime->query('SELECT CURRENT_USER() AS account, DATABASE() AS db')->fetch_assoc();
    $assert(($runtimeIdentity['account'] ?? '') === 'jl01b2_runtime@localhost'
        && ($runtimeIdentity['db'] ?? '') === $database, 'schema gate runs under the restricted runtime identity and intended schema');
    $triggerVisibility = $runtime->query("SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('"
        . implode("','", $expectedTriggers) . "')")->fetch_assoc();
    $assert((int)($triggerVisibility['n'] ?? -1) === 0, 'restricted SELECT account reproduces hidden trigger metadata');
    $routineCount = $runtime->query('SELECT m06_required_trigger_count() AS n')->fetch_assoc();
    $assert((int)($routineCount['n'] ?? -1) === count($expectedTriggers), 'definer routine returns the exact 21-trigger count');
    $assert($state($runtime) === 1, 'complete schema passes with restricted runtime grants');

    $grants = $runtime->query('SHOW GRANTS')->fetch_all(MYSQLI_NUM);
    $grantText = implode("\n", array_map(static fn(array $row): string => (string)$row[0], $grants));
    $scopeGrants = implode("\n", array_filter(explode("\n", $grantText), static fn(string $grant): bool => str_contains($grant, $database)));
    $assert(str_contains($scopeGrants, 'SELECT') && str_contains($scopeGrants, 'EXECUTE')
        && !preg_match('/\b(?:INSERT|UPDATE|DELETE|ALTER|DROP|CREATE|TRIGGER|GRANT OPTION)\b/i', $scopeGrants),
        'runtime grants are limited to table SELECT and routine EXECUTE');
    $createDenied = !$runtime->query('CREATE TRIGGER jl01b2_runtime_create_denied BEFORE INSERT ON op_rh_v2_m06_responsibility_versions FOR EACH ROW SET NEW.fixture_id=NEW.fixture_id');
    $dropDenied = !$runtime->query('DROP TRIGGER trg_m06_resp_version_insert_sequence');
    $assert($createDenied && $dropDenied, 'runtime cannot create or drop M06 triggers');

    $run($admin, 'DROP TRIGGER `trg_m06_resp_version_insert_sequence`');
    $assert($state($runtime) === -1, 'missing required trigger remains blocked');
    $createTrigger($admin, 'trg_m06_resp_version_insert_sequence');
    $assert($state($runtime) === 1, 'restored required trigger returns the full schema to ready');

    $missingTable = 'op_rh_v2_m06_authorization_evidence_revisions';
    $run($admin, "DROP TABLE `{$missingTable}`");
    $assert($state($runtime) === -1, 'missing required table remains blocked');
    $createTable($admin, $missingTable, $required[$missingTable]);
    $run($admin, "GRANT SELECT ON `{$database}`.`{$missingTable}` TO '{$runtimeUser}'@'localhost'");
    $createTrigger($admin, 'trg_m06_auth_link_no_update');
    $createTrigger($admin, 'trg_m06_auth_link_no_delete');
    $assert($state($runtime) === 1, 'restored required table and triggers return the schema to ready');

    $run($admin, "ALTER TABLE `{$base}` DROP COLUMN `id_m06_authorization_evidence`");
    $assert($state($runtime) === -1, 'missing required column remains blocked');
    $run($admin, "ALTER TABLE `{$base}` ADD `id_m06_authorization_evidence` BIGINT NULL");
    $assert($state($runtime) === 1, 'restored required column returns the schema to ready');

    $run($admin, 'DROP FUNCTION `m06_required_trigger_count`');
    $assert($state($runtime) === -1, 'unavailable verifier remains blocked after a previously valid schema');
    $runtime->close();
    $runtime = null;

    foreach (array_keys($required) as $table) {
        if ($table === $base) continue;
        $run($admin, "DROP TABLE `{$table}`");
    }
    $run($admin, "ALTER TABLE `{$base}` DROP COLUMN `id_m06_responsibility_version`, DROP COLUMN `modalidad_autorizacion_m06`, DROP COLUMN `id_m06_authorization_evidence`");
    $runtime = $connectRuntime();
    $assert($state($runtime) === 0, 'historical schema retains its original legacy state without a helper');
    $runtime->close();
    $runtime = null;
} catch (Throwable $e) {
    $failures++;
    fwrite(STDERR, 'FAIL: isolated M06 metadata regression aborted (' . get_class($e) . ').' . "\n");
} finally {
    if (isset($runtime) && $runtime instanceof mysqli) $runtime->close();
    try { $admin->query('DROP DATABASE IF EXISTS `' . $database . '`'); } catch (Throwable) {}
    try { $admin->query("DROP USER IF EXISTS '{$runtimeUser}'@'localhost'"); } catch (Throwable) {}
    $admin->close();
}

fwrite(STDOUT, 'M06_TRIGGER_METADATA_ASSERTIONS=' . $assertions . "\n");
fwrite(STDOUT, 'M06_TRIGGER_METADATA_FAILURES=' . $failures . "\n");
fwrite(STDOUT, 'M06_TRIGGER_METADATA_SERVER=' . (string)($identity['version'] ?? 'unknown') . "\n");
exit($failures === 0 ? 0 : 1);

<?php
/**
 * Test Suite: Checador V2 Operational Authorization Institutional Policy Tests (V7C13)
 *
 * Implements strict focal tests for the Checador V2 institutional authorization policy:
 * 1. Puesto 13 con permiso: estaciones autorizadas.
 * 2. Puesto 13 sin permiso: denegación funcional (403 FUNCTION_PERMISSION_DENIED).
 * 3. Puesto 6: estación propia.
 * 4. Puesto 6: otra estación denegada.
 * 5. Puesto 6 con multiestación general: no obtiene estaciones adicionales.
 * 6. Encargado Palo Solo: localidad 2.
 * 7. Encargado Palo Solo con autorización individual: localidad 9.
 * 8. Encargado Palo Solo sin autorización individual: localidad 9 denegada.
 * 9. Otros encargados: Autolavado denegado.
 * 10. Puestos 3 y 14: sin alcance global automático.
 * 11. Usuario inactivo: denegado (401 UNAUTHORIZED).
 * 12. Mapeo duplicado: denegado fail-closed.
 * 13. Manipulación de workplace_id: denegada (403 WORKPLACE_SCOPE_DENIED).
 * 14. Operaciones administrativas sin permiso dedicado: denegadas.
 * 15. Ausencia de columnas departamentales: comportamiento fail-closed.
 */

declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$host = getenv('DB_HOST') ?: '127.0.0.1';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : 'kimera';
$jwtSecret = 'test_jwt_secret_v7c13_policy_tests_48372';

$dbName = 'checador_v2_tmp_auth_policy_' . getmypid() . '_' . time();

$admin = null;
$db = null;
$passedCount = 0;
$failedCount = 0;
$regressionPassedCount = 0;
$regressionFailedCount = 0;

function log_pol(string $msg): void { echo $msg . "\n"; }

function assert_pol(bool $condition, string $id, string $desc): void {
    global $passedCount, $failedCount;
    if ($condition) {
        $passedCount++;
        log_pol("[$id] PASS: $desc");
    } else {
        $failedCount++;
        log_pol("[$id] FAIL: $desc");
    }
}

function assert_regression(bool $condition, string $id, string $desc): void {
    global $regressionPassedCount, $regressionFailedCount;
    if ($condition) {
        $regressionPassedCount++;
        log_pol("[$id] PASS: $desc");
    } else {
        $regressionFailedCount++;
        log_pol("[$id] FAIL: $desc");
    }
}

function synthetic_database_snapshot(mysqli $db): string
{
    $tables = [];
    $result = $db->query('SHOW TABLES');
    while ($row = $result->fetch_row()) $tables[] = (string)$row[0];
    $result->free();
    sort($tables, SORT_STRING);
    $snapshot = [];
    foreach ($tables as $table) {
        $quoted = '`' . str_replace('`', '``', $table) . '`';
        $snapshot[$table] = (int)$db->query("SELECT COUNT(*) AS total FROM {$quoted}")->fetch_assoc()['total'];
    }
    return json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function base64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function create_jwt(array $customPayload, string $secret): string {
    $header = ['alg' => 'HS256', 'typ' => 'JWT'];
    $defaultPayload = [
        'iss' => 'portal3_auth',
        'sub' => 1300,
        'type' => 'access',
        'exp' => time() + 3600
    ];
    $payload = array_merge($defaultPayload, $customPayload);

    $hB64 = base64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES));
    $pB64 = base64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = base64UrlEncode(hash_hmac('sha256', $hB64 . '.' . $pB64, $secret, true));

    return $hB64 . '.' . $pB64 . '.' . $sig;
}

function parse_cgi_response(string $rawOutput): array
{
    $crlf = strpos($rawOutput, "\r\n\r\n");
    $lf = strpos($rawOutput, "\n\n");
    if ($crlf === false && $lf === false) {
        return ['valid' => false, 'code' => 0, 'headers' => [], 'body' => '', 'json' => null, 'error' => 'HEADER_TERMINATOR_MISSING'];
    }
    $separator = $crlf === false ? $lf : ($lf === false ? $crlf : min($crlf, $lf));
    $separatorLength = ($crlf === $separator) ? 4 : 2;
    $rawHeaders = substr($rawOutput, 0, $separator);
    $body = substr($rawOutput, $separator + $separatorLength);
    if ($rawHeaders === '') {
        return ['valid' => false, 'code' => 0, 'headers' => [], 'body' => $body, 'json' => null, 'error' => 'EMPTY_HEADER_BLOCK'];
    }

    $headers = [];
    $statusCode = 200; // CGI defaults to 200 only after a syntactically valid header block.
    $statusSeen = false;
    foreach (preg_split('/\r?\n/', $rawHeaders) as $line) {
        if (preg_match('/^(?:PHP\s+)?(?:Warning|Notice|Deprecated|Fatal error|Parse error):/i', $line)) {
            return ['valid' => false, 'code' => 0, 'headers' => $headers, 'body' => $body, 'json' => null, 'error' => 'PHP_DIAGNOSTIC_IN_HEADERS'];
        }
        if (preg_match('/^Status:\s*([1-5][0-9]{2})(?:\s+.*)?$/i', $line, $matches)) {
            if ($statusSeen) {
                return ['valid' => false, 'code' => 0, 'headers' => $headers, 'body' => $body, 'json' => null, 'error' => 'DUPLICATE_STATUS'];
            }
            $statusSeen = true;
            $statusCode = (int)$matches[1];
            continue;
        }
        if (stripos($line, 'Status:') === 0) {
            return ['valid' => false, 'code' => 0, 'headers' => $headers, 'body' => $body, 'json' => null, 'error' => 'INVALID_STATUS_HEADER'];
        }
        if (!preg_match('/^([!#$%&\'*+.^_`|~0-9A-Za-z-]+):[ \t]*([^\r\n]*)$/', $line, $matches)) {
            return ['valid' => false, 'code' => 0, 'headers' => $headers, 'body' => $body, 'json' => null, 'error' => 'MALFORMED_HEADER'];
        }
        $key = strtolower($matches[1]);
        if (array_key_exists($key, $headers)) {
            return ['valid' => false, 'code' => 0, 'headers' => $headers, 'body' => $body, 'json' => null, 'error' => 'DUPLICATE_HEADER'];
        }
        $headers[$key] = trim($matches[2]);
    }

    if ($statusCode < 100 || $statusCode > 599 || !isset($headers['content-type'])) {
        return ['valid' => false, 'code' => 0, 'headers' => $headers, 'body' => $body, 'json' => null, 'error' => 'STATUS_OR_CONTENT_TYPE_INVALID'];
    }
    $json = json_decode($body, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($json)) {
        return ['valid' => false, 'code' => 0, 'headers' => $headers, 'body' => $body, 'json' => null, 'error' => 'INVALID_JSON'];
    }
    return ['valid' => true, 'code' => $statusCode, 'headers' => $headers, 'body' => $body, 'json' => $json, 'error' => ''];
}

function make_cgi_request(string $method, string $uri, array $headers = [], string $body = '', ?string $scriptFilename = null): array {
    global $host, $user, $pass, $dbName, $jwtSecret;

    $script = $scriptFilename ?? realpath(__DIR__ . '/../index.php');
    if (strpos($uri, '/portal-api-v.1.0.1') !== 0) {
        $uri = '/portal-api-v.1.0.1' . $uri;
    }

    $parsedUrl = parse_url($uri);
    $queryString = $parsedUrl['query'] ?? '';

    $env = [
        'REDIRECT_STATUS' => '200',
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => $uri,
        'QUERY_STRING' => $queryString,
        'SCRIPT_FILENAME' => $script,
        'SCRIPT_NAME' => $scriptFilename === null ? '/portal-api-v.1.0.1/index.php' : '/isolated-controller-test.php',
        'DB_HOST' => $host,
        'DB_USER' => $user,
        'DB_PASS' => $pass,
        'DB_NAME' => $dbName,
        'JWT_SECRET' => $jwtSecret,
    ];

    if ($body !== '') {
        $env['CONTENT_LENGTH'] = (string)strlen($body);
    }

    foreach ($headers as $k => $v) {
        if (!preg_match('/^[A-Z_][A-Z0-9_]*$/', (string)$k)) {
            throw new InvalidArgumentException('CGI_ENV_KEY_INVALID');
        }
        $env[$k] = (string)$v;
    }

    $descriptorSpec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];

    $phpCgi = trim((string)shell_exec('which php-cgi 2>/dev/null'));
    if ($phpCgi === '') {
        $phpCgi = '/usr/bin/php-cgi';
    }

    $phpCgiArgs = [$phpCgi, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=32767'];
    $mysqliSocket = trim((string)ini_get('mysqli.default_socket'));
    if ($mysqliSocket !== '') $phpCgiArgs = array_merge($phpCgiArgs, ['-d', 'mysqli.default_socket=' . $mysqliSocket]);
    $phpIni = getenv('PHPRC');
    if (is_string($phpIni) && $phpIni !== '') $env['PHPRC'] = $phpIni;
    $phpIniScan = getenv('PHP_INI_SCAN_DIR');
    if (is_string($phpIniScan) && $phpIniScan !== '') $env['PHP_INI_SCAN_DIR'] = $phpIniScan;
    $envPrefix = '';
    foreach ($env as $key => $value) $envPrefix .= $key . '=' . escapeshellarg($value) . ' ';
    $command = implode(' ', array_map('escapeshellarg', $phpCgiArgs));
    $process = proc_open($envPrefix . $command, $descriptorSpec, $pipes, dirname((string)$script));

    if (!is_resource($process)) {
        throw new RuntimeException("Failed to spawn php-cgi process for $uri");
    }

    if ($body !== '') {
        fwrite($pipes[0], $body);
    }
    fclose($pipes[0]);

    $rawOutput = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $rawError = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    proc_close($process);

    $parsed = parse_cgi_response($rawOutput);
    return [
        'code' => $parsed['code'],
        'headers' => $parsed['headers'],
        'body' => $parsed['body'],
        'json' => $parsed['json'],
        'valid' => $parsed['valid'],
        'parse_error' => $parsed['error'],
        'stderr' => $rawError,
    ];
}

try {
    log_pol("=== CHECADOR V2 OPERATIONAL AUTHORIZATION POLICY SUITE (POL01-POL15) ===");

    $parserFixtures = [
        ['HTTP200_DEFAULT', "Content-Type: application/json; charset=utf-8\r\n\r\n{\"code\":200}", true, 200],
        ['HTTP403', "Status: 403 Forbidden\r\nContent-Type: application/json\r\n\r\n{\"code\":403}", true, 403],
        ['HTTP503', "Status: 503 Service Unavailable\nContent-Type: application/json\n\n{\"code\":503}", true, 503],
        ['NO_STATUS_OR_HEADERS', '', false, 0],
        ['MISSING_SEPARATOR', "Content-Type: application/json", false, 0],
        ['MALFORMED_HEADER', "Warning: PHP deprecated\r\nContent-Type: application/json\r\n\r\n{\"code\":200}", false, 0],
        ['INVALID_STATUS', "Status: nope\r\nContent-Type: application/json\r\n\r\n{\"code\":200}", false, 0],
        ['INVALID_JSON', "Status: 200 OK\r\nContent-Type: application/json\r\n\r\nnot-json", false, 0],
    ];
    foreach ($parserFixtures as [$id, $raw, $expectedValid, $expectedCode]) {
        $parsed = parse_cgi_response($raw);
        assert_regression($parsed['valid'] === $expectedValid && $parsed['code'] === $expectedCode,
            'HTTP_PARSER_' . $id, 'CGI status and JSON parser classifies the response strictly');
    }

    $admin = new mysqli($host, $user, $pass);
    $admin->query("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new mysqli($host, $user, $pass, $dbName);
    log_pol("TEST DATABASE: $dbName");

    // 1. Schema Baseline
    $db->query("CREATE TABLE tb_puestos (id INT PRIMARY KEY)");
    $db->query("CREATE TABLE tb_usuarios (
        id INT PRIMARY KEY AUTO_INCREMENT,
        usuario VARCHAR(100) NOT NULL,
        id_gas INT NOT NULL DEFAULT 1,
        id_puesto INT NOT NULL DEFAULT 1,
        estatus INT NOT NULL DEFAULT 0
    )");
    $db->query("CREATE TABLE modulos_dpto_operativo (
        id INT PRIMARY KEY AUTO_INCREMENT,
        nombre VARCHAR(100) NOT NULL,
        clave VARCHAR(100) NOT NULL,
        activo INT DEFAULT 1
    )");
    $db->query("CREATE TABLE tb_modulos_config (
        id INT PRIMARY KEY AUTO_INCREMENT,
        modulo_key VARCHAR(100) NOT NULL,
        tipo VARCHAR(50) NOT NULL DEFAULT 'stations_only',
        estaciones_soportadas TEXT,
        departamentos_soportados TEXT NULL,
        tipo_departamento VARCHAR(50) DEFAULT 'localidades',
        allow_all INT DEFAULT 0,
        activo INT DEFAULT 1
    )");
    $db->query("CREATE TABLE modulos_usuarios_do (
        id INT PRIMARY KEY AUTO_INCREMENT,
        id_modulo INT NOT NULL,
        id_usuario INT NOT NULL,
        leer INT DEFAULT 0,
        crear INT DEFAULT 0,
        editar INT DEFAULT 0,
        eliminar INT DEFAULT 0,
        descargar INT DEFAULT 0
    )");
    $db->query("CREATE TABLE modulos_puestos_do (
        id INT PRIMARY KEY AUTO_INCREMENT,
        id_modulo INT NOT NULL,
        id_puesto INT NOT NULL,
        leer INT DEFAULT 0,
        crear INT DEFAULT 0,
        editar INT DEFAULT 0,
        eliminar INT DEFAULT 0,
        descargar INT DEFAULT 0
    )");
    $db->query("CREATE TABLE tb_estaciones (
        id INT PRIMARY KEY AUTO_INCREMENT,
        numlista INT DEFAULT 0,
        nombre VARCHAR(100) DEFAULT '',
        estatus INT DEFAULT 0
    )");
    $db->query("CREATE TABLE op_rh_localidades (
        id INT(11) PRIMARY KEY AUTO_INCREMENT,
        numlista INT DEFAULT 0,
        localidad VARCHAR(100) DEFAULT '',
        recuperacion_vapores VARCHAR(100) DEFAULT ''
    )");
    $db->query("CREATE TABLE tb_multiestacion_usuario (
        id INT PRIMARY KEY AUTO_INCREMENT,
        id_usuario INT NOT NULL,
        estaciones TEXT,
        departamentos_localidades TEXT NULL,
        activo INT DEFAULT 1
    )");
    $db->query("CREATE TABLE tb_multiestacion_puesto (
        id INT PRIMARY KEY AUTO_INCREMENT,
        id_puesto INT NOT NULL,
        estaciones TEXT,
        departamentos_localidades TEXT NULL,
        activo INT DEFAULT 1
    )");
    $db->query("CREATE TABLE op_rh_v2_localidades_zonas_horarias (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        id_localidad INT(11) NOT NULL,
        timezone_iana VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        valido_desde DATE NOT NULL,
        valido_hasta DATE NULL DEFAULT NULL,
        registrado_at_utc DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    // 2. Base Catalog Seeds
    // Puestos: 3 (Encargado Turno), 6 (Encargado), 13 (Dirección), 14 (Puesto 14), 99 (Otro)
    $db->query("INSERT INTO tb_puestos (id) VALUES (3), (6), (13), (14), (99)");

    // Módulos funcionales
    $db->query("INSERT INTO modulos_dpto_operativo (id, nombre, clave, activo) VALUES
        (1, 'Biométricos y Asistencia', 'biometricos', 1),
        (2, 'Incidencias Checador V2', 'checador-v2-incidencias', 1)");

    // Configuración de módulos: estaciones soportadas = [101, 102, 104, 111], departamentos_soportados = [9]
    $db->query("INSERT INTO tb_modulos_config (id, modulo_key, tipo, estaciones_soportadas, departamentos_soportados, tipo_departamento, allow_all, activo) VALUES
        (1, 'biometricos', 'stations_and_departments', '[101,102,104,111]', '[9]', 'localidades', 0, 1),
        (2, 'checador-v2-incidencias', 'stations_and_departments', '[101,102,104,111]', '[9]', 'localidades', 0, 1)");

    // Estaciones físicas (tb_estaciones):
    // 101 -> numlista 1 -> localidad 201
    // 102 -> numlista 2 -> localidad 202
    // 103 -> numlista 3 (INACTIVA estatus=1) -> localidad 203
    // 104 -> numlista 4 -> localidad 204
    // 111 -> numlista 7 -> localidad 2 (Palo Solo)
    // 106 -> numlista 6 -> localidad 206 (No soportada por Checador)
    $db->query("INSERT INTO tb_estaciones (id, numlista, nombre, estatus) VALUES
        (101, 1, 'Estacion Uno', 0),
        (102, 2, 'Estacion Dos', 0),
        (103, 3, 'Estacion Inactiva', 1),
        (104, 4, 'Estacion Cuatro', 0),
        (111, 7, 'Estacion Palo Solo', 0),
        (106, 6, 'Estacion Fuera', 0)");

    // Localidades canónicas (op_rh_localidades):
    $db->query("INSERT INTO op_rh_localidades (id, numlista, localidad) VALUES
        (201, 1, 'Localidad Uno'),
        (202, 2, 'Localidad Dos'),
        (203, 3, 'Localidad Tres Inactiva'),
        (204, 4, 'Localidad Cuatro'),
        (2, 7, 'Palo Solo'),
        (206, 6, 'Localidad Fuera'),
        (9, NULL, 'Autolavado')");

    // Zonas horarias en localidades autorizadas
    $db->query("INSERT INTO op_rh_v2_localidades_zonas_horarias (id_localidad, timezone_iana, valido_desde, valido_hasta) VALUES
        (201, 'America/Mexico_City', '2026-01-01', NULL),
        (202, 'America/Mexico_City', '2026-01-01', NULL),
        (204, 'America/Mexico_City', '2026-01-01', NULL),
        (2, 'America/Mexico_City', '2026-01-01', NULL),
        (9, 'America/Mexico_City', '2026-01-01', NULL)");

    // Usuarios de prueba
    $db->query("INSERT INTO tb_usuarios (id, usuario, id_gas, id_puesto, estatus) VALUES
        (1300, 'direccion_op', 101, 13, 0),
        (1301, 'direccion_sin_permiso', 101, 13, 0),
        (600, 'encargado_estacion1', 101, 6, 0),
        (470, 'encargado_estacion4', 104, 6, 0),
        (650, 'encargado_palosolo_sin_auto', 111, 6, 0),
        (651, 'encargado_palosolo_con_auto', 111, 6, 0),
        (300, 'puesto3_turno', 101, 3, 0),
        (1400, 'puesto14_usr', 101, 14, 0),
        (900, 'usuario_inactivo', 101, 6, 1)");

    // Permisos por puesto:
    // Puesto 13 (Dirección) tiene biometricos.leer = 1 por puesto
    $db->query("INSERT INTO modulos_puestos_do (id_modulo, id_puesto, leer, crear, editar, eliminar, descargar) VALUES
        (1, 13, 1, 0, 0, 0, 0),
        (1, 6, 1, 0, 0, 0, 0),
        (1, 3, 1, 0, 0, 0, 0),
        (1, 14, 1, 0, 0, 0, 0)");

    // Override para Dirección sin permiso (id=1301): direct grant leer=0
    $db->query("INSERT INTO modulos_usuarios_do (id_modulo, id_usuario, leer) VALUES (1, 1301, 0)");

    // Puesto 13 departamentos_localidades en puesto
    $db->query("INSERT INTO tb_multiestacion_puesto (id_puesto, estaciones, departamentos_localidades, activo) VALUES
        (13, '[101,102]', '[9]', 1),
        (6, '[101,102,104]', '[9]', 1),
        (3, '[101,102,104]', NULL, 1),
        (14, '[101,102,104]', NULL, 1)");

    // Encargado 470 tiene multiestación general con [101,102,103] y departamentos_localidades = [9]
    $db->query("INSERT INTO tb_multiestacion_usuario (id_usuario, estaciones, departamentos_localidades, activo) VALUES
        (470, '[101,102,103]', '[9]', 1)");

    // Encargado Palo Solo 651 tiene regla individual para Autolavado [9]
    $db->query("INSERT INTO tb_multiestacion_usuario (id_usuario, estaciones, departamentos_localidades, activo) VALUES
        (651, '[101,104]', '[9]', 1)");

    // Encargado Palo Solo 650 NO tiene regla individual para Autolavado

    require_once __DIR__ . '/../modelo/v2/Portal3JwtAuthHelper.php';
    Portal3JwtAuthHelper::clearCache();

    // Regression: the missing scheduling permission dependency must fail closed.
    $jwt1301 = "Bearer " . create_jwt(['sub' => 1301], $jwtSecret);
    $missingDependency = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1301]);
    assert_regression($missingDependency['valid'] && $missingDependency['code'] === 503
        && ($missingDependency['json']['status'] ?? '') === 'AUTH_DEPENDENCY_UNAVAILABLE'
        && str_contains($missingDependency['stderr'], 'shift_scheduling.user_permission_lookup'),
        'MISSING_PERMISSION_DEPENDENCY_FAILS_CLOSED', 'missing scheduling permission store returns 503 and logs the lookup failure separately');

    // Install the canonical grants table only in this disposable fixture. The explicit USER deny
    // keeps synthetic user 1301 unauthorized despite the institutional POSITION 13 seed.
    $permissionMigration = file_get_contents(__DIR__ . '/../migraciones/v2/2026_11_02_000001_create_v2_shift_scheduling_permission_grants.sql');
    if (!is_string($permissionMigration) || !$db->multi_query($permissionMigration)) {
        throw new RuntimeException('POL_PERMISSION_MIGRATION_FAILED');
    }
    do {
        if ($result = $db->store_result()) $result->free();
    } while ($db->more_results() && $db->next_result());
    $denyPermission = $db->prepare("INSERT INTO op_rh_v2_permission_grants (permission_key, principal_type, principal_id, granted, active, reason, source_task) VALUES ('checador.programacion.leer', 'USER', 1301, 0, 1, 'Synthetic POL02 no-permission case', 'API_CIERRE_03_POL_FIXTURE')");
    $denyPermission->execute();
    $denyPermission->close();
    assert_regression(true, 'CANONICAL_PERMISSION_FIXTURE', 'canonical migration is applied only to the disposable schema with synthetic explicit denial');
    Portal3JwtAuthHelper::clearCache();

    // -------------------------------------------------------------------------
    // POL01: Puesto 13 con permiso -> Todas las estaciones autorizadas (201, 202, 204, 2, 9)
    // -------------------------------------------------------------------------
    $jwt1300 = "Bearer " . create_jwt(['sub' => 1300], $jwtSecret);
    $res1300 = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1300]);
    $res1300b = make_cgi_request('GET', '/api/v2/workplaces/202/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1300]);
    $res1300c = make_cgi_request('GET', '/api/v2/workplaces/204/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1300]);
    $res1300d = make_cgi_request('GET', '/api/v2/workplaces/9/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1300]);
    $pass01 = $res1300['valid'] && $res1300b['valid'] && $res1300c['valid'] && $res1300d['valid']
        && $res1300['code'] === 200 && $res1300b['code'] === 200 && $res1300c['code'] === 200 && $res1300d['code'] === 200
        && ($res1300['json']['status'] ?? '') === 'OK' && ($res1300b['json']['status'] ?? '') === 'OK'
        && ($res1300c['json']['status'] ?? '') === 'OK' && ($res1300d['json']['status'] ?? '') === 'OK';
    assert_pol($pass01, 'POL01', 'Puesto 13 con permiso obtiene estaciones soportadas activas y Autolavado explícito');

    // -------------------------------------------------------------------------
    // POL02: Puesto 13 sin permiso -> 403 FUNCTION_PERMISSION_DENIED
    // -------------------------------------------------------------------------
    $jwt1301 = "Bearer " . create_jwt(['sub' => 1301], $jwtSecret);
    $res1301 = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1301]);
    $pass02 = $res1301['valid'] && $res1301['code'] === 403 && ($res1301['json']['status'] ?? '') === 'FUNCTION_PERMISSION_DENIED';
    assert_pol($pass02, 'POL02', 'Puesto 13 sin permiso funcional efectivo es denegado con 403 FUNCTION_PERMISSION_DENIED');

    // -------------------------------------------------------------------------
    // POL03: Puesto 6 -> Estación propia autorizada
    // -------------------------------------------------------------------------
    $jwt600 = "Bearer " . create_jwt(['sub' => 600], $jwtSecret);
    $res600 = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt600]);
    $pass03 = $res600['valid'] && $res600['code'] === 200 && ($res600['json']['status'] ?? '') === 'OK';
    assert_pol($pass03, 'POL03', 'Puesto 6 accede exitosamente a su estación física propia mapeada a localidad canónica 201');

    // -------------------------------------------------------------------------
    // POL04: Puesto 6 -> Otra estación denegada
    // -------------------------------------------------------------------------
    $res600_other = make_cgi_request('GET', '/api/v2/workplaces/202/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt600]);
    $pass04 = $res600_other['valid'] && $res600_other['code'] === 403 && ($res600_other['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED';
    assert_pol($pass04, 'POL04', 'Puesto 6 solicitando otra estación autorizada por el módulo es denegado con 403 WORKPLACE_SCOPE_DENIED');

    // -------------------------------------------------------------------------
    // POL05: Puesto 6 con multiestación general -> NO obtiene estaciones adicionales
    // -------------------------------------------------------------------------
    $jwt470 = "Bearer " . create_jwt(['sub' => 470], $jwtSecret);
    // User 470 home station 104 -> locality 204. Has multiestacion '[101,102,103]'.
    $res470_own = make_cgi_request('GET', '/api/v2/workplaces/204/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt470]);
    $res470_cross = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt470]);
    $pass05 = $res470_own['valid'] && $res470_cross['valid'] && $res470_own['code'] === 200 && $res470_cross['code'] === 403 && ($res470_cross['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED';
    assert_pol($pass05, 'POL05', 'Puesto 6 con multiestación general no expande su alcance; accede solo a su estación propia 204');

    // -------------------------------------------------------------------------
    // POL06: Encargado Palo Solo -> Localidad 2 autorizada
    // -------------------------------------------------------------------------
    $jwt650 = "Bearer " . create_jwt(['sub' => 650], $jwtSecret);
    $res650_own = make_cgi_request('GET', '/api/v2/workplaces/2/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt650]);
    $pass06 = $res650_own['valid'] && $res650_own['code'] === 200 && ($res650_own['json']['data']['workplace_id'] ?? 0) === 2;
    assert_pol($pass06, 'POL06', 'Encargado Palo Solo accede a localidad canónica 2 correspondiente a su estación 111');

    // -------------------------------------------------------------------------
    // POL07: Encargado Palo Solo con autorización individual -> Localidad 9 (Autolavado) autorizada
    // -------------------------------------------------------------------------
    $jwt651 = "Bearer " . create_jwt(['sub' => 651], $jwtSecret);
    $res651_auto = make_cgi_request('GET', '/api/v2/workplaces/9/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt651]);
    $pass07 = $res651_auto['valid'] && $res651_auto['code'] === 200 && ($res651_auto['json']['data']['workplace_id'] ?? 0) === 9;
    assert_pol($pass07, 'POL07', 'Encargado Palo Solo con autorización departamental individual accede a localidad 9 (Autolavado)');

    // -------------------------------------------------------------------------
    // POL08: Encargado Palo Solo sin autorización individual -> Localidad 9 denegada
    // -------------------------------------------------------------------------
    $res650_auto = make_cgi_request('GET', '/api/v2/workplaces/9/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt650]);
    $pass08 = $res650_auto['valid'] && $res650_auto['code'] === 403 && ($res650_auto['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED';
    assert_pol($pass08, 'POL08', 'Encargado Palo Solo sin autorización individual es denegado en localidad 9 (no hereda del puesto)');

    // -------------------------------------------------------------------------
    // POL09: Otros encargados (no Palo Solo) -> Autolavado denegado aun con regla individual
    // -------------------------------------------------------------------------
    // User 470 has departamentos_localidades = '[9]' in tb_multiestacion_usuario, but is station 104 (not Palo Solo)
    $res470_auto = make_cgi_request('GET', '/api/v2/workplaces/9/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt470]);
    $pass09 = $res470_auto['valid'] && $res470_auto['code'] === 403 && ($res470_auto['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED';
    assert_pol($pass09, 'POL09', 'Encargado que no es de Palo Solo tiene denegado Autolavado aunque tenga regla individual');

    // -------------------------------------------------------------------------
    // POL10: Puestos 3 y 14 -> Sin alcance global automático
    // -------------------------------------------------------------------------
    $jwt300 = "Bearer " . create_jwt(['sub' => 300], $jwtSecret);
    $jwt1400 = "Bearer " . create_jwt(['sub' => 1400], $jwtSecret);
    $res300_own = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt300]);
    $res300_cross = make_cgi_request('GET', '/api/v2/workplaces/202/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt300]);
    $res1400_own = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1400]);
    $res1400_cross = make_cgi_request('GET', '/api/v2/workplaces/202/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1400]);
    $pass10 = $res300_own['valid'] && $res300_cross['valid'] && $res1400_own['valid'] && $res1400_cross['valid']
        && $res300_own['code'] === 200 && $res300_cross['code'] === 403
        && $res1400_own['code'] === 200 && $res1400_cross['code'] === 403
        && ($res300_own['json']['status'] ?? '') === 'OK' && ($res1400_own['json']['status'] ?? '') === 'OK'
        && ($res300_cross['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED'
        && ($res1400_cross['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED';
    assert_pol($pass10, 'POL10', 'Puestos 3 y 14 no heredan multiestación global; limitados estrictamente a su propia estación');

    // -------------------------------------------------------------------------
    // POL11: Usuario inactivo (estatus = 1) -> 401 UNAUTHORIZED
    // -------------------------------------------------------------------------
    $jwt900 = "Bearer " . create_jwt(['sub' => 900], $jwtSecret);
    $res900 = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt900]);
    $pass11 = $res900['valid'] && $res900['code'] === 401 && ($res900['json']['status'] ?? '') === 'UNAUTHORIZED';
    assert_pol($pass11, 'POL11', 'Usuario con estatus=1 es denegado en la capa de autenticación JWT (401 UNAUTHORIZED)');

    // -------------------------------------------------------------------------
    // POL12: Mapeo duplicado -> Denegado fail-closed
    // -------------------------------------------------------------------------
    // Insert duplicate numlista in tb_estaciones for station 199 with numlista 1 (already on station 101)
    $db->query("INSERT INTO tb_estaciones (id, numlista, nombre, estatus) VALUES (199, 1, 'Estacion Duplicada Numlista', 0)");
    $resDup = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt600]);
    $pass12 = $resDup['valid'] && $resDup['code'] === 403 && ($resDup['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED';
    assert_pol($pass12, 'POL12', 'Mapeo con numlista duplicada falla cerrado (403 WORKPLACE_SCOPE_DENIED)');
    $db->query("DELETE FROM tb_estaciones WHERE id = 199");

    // -------------------------------------------------------------------------
    // POL13: Manipulación de workplace_id fuera de alcance -> 403 WORKPLACE_SCOPE_DENIED
    // -------------------------------------------------------------------------
    $resTamper = make_cgi_request('GET', '/api/v2/workplaces/206/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt600]);
    $pass13 = $resTamper['valid'] && $resTamper['code'] === 403 && ($resTamper['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED';
    assert_pol($pass13, 'POL13', 'Manipulación de parámetro workplace_id a localidad no autorizada retorna 403 WORKPLACE_SCOPE_DENIED');

    // -------------------------------------------------------------------------
    // POL14A: The router's canonical M06 cutover blocks all incidence writes.
    // -------------------------------------------------------------------------
    // Puesto 13 has biometricos.leer, but NOT checador-v2-incidencias.crear
    $incidencePayload = json_encode(['worker_id' => 558, 'fecha' => '2026-10-22', 'tipo' => 'RETARDO', 'motivo' => 'Prueba administrativa']);
    $beforeDisabledSnapshot = synthetic_database_snapshot($db);
    $resAdminDisabled = make_cgi_request('POST', '/api/v2/incidences', [
        'HTTP_AUTHORIZATION' => $jwt1300,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_IDEMPOTENCY_KEY' => 'idem-pol14-test-key'
    ], $incidencePayload);
    $afterDisabledSnapshot = synthetic_database_snapshot($db);
    $pass14Disabled = $resAdminDisabled['valid'] && $resAdminDisabled['code'] === 503
        && ($resAdminDisabled['json']['error']['code'] ?? '') === 'M06_INCIDENCE_WRITES_DISABLED';
    assert_pol($pass14Disabled, 'POL14', 'Cutover M06 deshabilitado devuelve 503 canónico antes del escritor');
    assert_regression($pass14Disabled && trim($resAdminDisabled['stderr']) === '' && $beforeDisabledSnapshot === $afterDisabledSnapshot,
        'M06_DISABLED_WRITER_NO_CALL', 'router cutover returns canonical 503 without diagnostics or database changes');

    // POL14B: Call the isolated controller directly to exercise its dedicated ACL
    // without weakening or configuring the application-wide M06 cutover.
    $directControllerScript = tempnam(sys_get_temp_dir(), 'pol14-controller-');
    if ($directControllerScript === false) throw new RuntimeException('POL14_TEMP_CONTROLLER_SCRIPT_FAILED');
    $controllerPath = realpath(__DIR__ . '/../modelo/v2/AdministrativeIncidenceV2Controller.php');
    if ($controllerPath === false || file_put_contents($directControllerScript,
        '<?php require_once ' . var_export($controllerPath, true) . '; (new AdministrativeIncidenceV2Controller())->handleCreateIncident();') === false) {
        throw new RuntimeException('POL14_DIRECT_CONTROLLER_SCRIPT_FAILED');
    }
    $beforeEnabledSnapshot = synthetic_database_snapshot($db);
    try {
        $resAdminEnabled = make_cgi_request('POST', '/api/v2/incidences', [
            'HTTP_AUTHORIZATION' => $jwt1300,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'idem-pol14-direct-test-key'
        ], $incidencePayload, $directControllerScript);
    } finally {
        @unlink($directControllerScript);
    }
    $afterEnabledSnapshot = synthetic_database_snapshot($db);
    $pass14EnabledAuthorization = $resAdminEnabled['valid'] && $resAdminEnabled['code'] === 403
        && (($resAdminEnabled['json']['error']['code'] ?? '') === 'FUNCTION_PERMISSION_DENIED'
            || ($resAdminEnabled['json']['error'] ?? '') === 'FUNCTION_PERMISSION_DENIED'
            || ($resAdminEnabled['json']['status'] ?? '') === 'FUNCTION_PERMISSION_DENIED');
    assert_regression($pass14EnabledAuthorization,
        'M06_ENABLED_TEST_SEAM_AUTHORIZATION', 'direct synthetic controller invocation evaluates the dedicated create permission and denies');
    assert_regression($pass14EnabledAuthorization && trim($resAdminEnabled['stderr']) === ''
        && $beforeEnabledSnapshot === $afterEnabledSnapshot,
        'M06_ENABLED_TEST_SEAM_NO_WRITE', 'unauthorized synthetic request is denied before any database change');

    // -------------------------------------------------------------------------
    // POL15: Ausencia de columnas departamentales -> Comportamiento fail-closed
    // -------------------------------------------------------------------------
    // Drop departmental columns and verify no SQL fatal error, failing closed on department scope
    $db->query("ALTER TABLE tb_multiestacion_usuario DROP COLUMN departamentos_localidades");
    $db->query("ALTER TABLE tb_multiestacion_puesto DROP COLUMN departamentos_localidades");
    $db->query("ALTER TABLE tb_modulos_config DROP COLUMN departamentos_soportados");
    Portal3JwtAuthHelper::clearCache();

    $resMissingColsDept = make_cgi_request('GET', '/api/v2/workplaces/9/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1300]);
    $resMissingColsStation = make_cgi_request('GET', '/api/v2/workplaces/201/timezone?date=2026-10-12', ['HTTP_AUTHORIZATION' => $jwt1300]);
    $pass15 = $resMissingColsDept['valid'] && $resMissingColsStation['valid'] && $resMissingColsDept['code'] === 403
        && ($resMissingColsDept['json']['status'] ?? '') === 'WORKPLACE_SCOPE_DENIED'
        && $resMissingColsStation['code'] === 200;
    assert_pol($pass15, 'POL15', 'Ausencia de columnas departamentales opera en modo fail-closed para departamentos sin afectar estaciones');

} finally {
    if ($admin !== null && $dbName !== '') {
        $admin->query("DROP DATABASE IF EXISTS `$dbName`");
        log_pol("DISPOSABLE_DB: REMOVED ($dbName)");
    }
}

log_pol("\n=== TEST RESULTS SUMMARY ===");
log_pol("POL01-POL15: " . $passedCount . " PASS / " . $failedCount . " FAIL");
log_pol("FOCUSED REGRESSIONS: " . $regressionPassedCount . " PASS / " . $regressionFailedCount . " FAIL");
$passedCount += $regressionPassedCount;
$failedCount += $regressionFailedCount;
log_pol("TOTAL TESTS : " . ($passedCount + $failedCount));
log_pol("PASSED      : " . $passedCount);
log_pol("FAILED      : " . $failedCount);

exit($failedCount === 0 ? 0 : 1);

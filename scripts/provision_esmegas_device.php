<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

require_once __DIR__ . '/../modelo/BD.php';
require_once __DIR__ . '/../modelo/v2/EsmegasDeviceBootstrap.php';

try {
    $keys = ['target','uuid','name','timezone','workplace','actor','change','reason'];
    $options = [];
    $mode = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--dry-run' || $arg === '--apply') {
            if ($mode !== null) throw new DomainException('INVALID_ARGUMENTS');
            $mode = $arg;
            continue;
        }
        if (!preg_match('/\A--([a-z]+)=(.+)\z/sD', $arg, $m)
            || !in_array($m[1], [...$keys, 'confirm'], true) || isset($options[$m[1]])) {
            throw new DomainException('INVALID_ARGUMENTS');
        }
        $options[$m[1]] = $m[2];
    }
    if (array_diff($keys, array_keys($options))) throw new DomainException('MISSING_REQUIRED_ARGUMENT');
    foreach (['workplace','actor'] as $key) {
        $value = filter_var($options[$key], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        if ($value === false || (string) $value !== $options[$key]) throw new DomainException('INVALID_NUMERIC_ARGUMENT');
        $options[$key] = $value;
    }
    if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $options['uuid'])
        || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/D', $options['change'])
        || !in_array($options['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL), true)
        || strlen($options['timezone']) > 50) {
        throw new DomainException('INVALID_DEVICE_INPUT');
    }
    foreach (['name'=>100,'reason'=>500] as $key=>$max) {
        $value = $options[$key];
        if ($value !== trim($value) || !preg_match('/\A[^\p{C}]{1,' . $max . '}\z/uD', $value)
            || preg_match('/\A\s*\z/uD', $value)) {
            throw new DomainException('INVALID_TEXT_ARGUMENT');
        }
    }
    $apply = $mode === '--apply';
    if ($apply && (getenv('CHECADOR_ESMEGAS_DEVICE_BOOTSTRAP_ENABLED') !== '1'
        || ($options['confirm'] ?? '') !== 'ESMEGAS:6:' . $options['uuid'] . ':' . $options['change'])) {
        throw new DomainException('WRITE_CONFIRMATION_REQUIRED');
    }
    if (!$apply && isset($options['confirm'])) throw new DomainException('INVALID_ARGUMENTS');

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = (new BD())->conectarBD();
    $db->set_charset('utf8mb4');
    $result = (new EsmegasDeviceBootstrap($db))->run($options, $apply);
    echo json_encode(['mode'=>$apply ? 'apply' : 'dry-run'] + $result, JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    $code = $e instanceof DomainException ? $e->getMessage() : 'BOOTSTRAP_DEPENDENCY_OR_SQL_FAILURE';
    fwrite(STDERR, $code . PHP_EOL);
    if ($e instanceof mysqli_sql_exception) fwrite(STDERR, "SQLSTATE=" . $e->getSqlState() . " errno=" . $e->getCode() . PHP_EOL);
    exit(1);
}

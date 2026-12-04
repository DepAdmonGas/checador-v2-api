<?php
declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/AdministrativeAdjustmentReadAuthorization.php';

$cases = [
    ['no same-module direct grant inherits authorized position grant', null, ['leer' => 1], true],
    ['same-module direct allow takes precedence', ['leer' => 1], ['leer' => 0], true],
    ['same-module direct deny is not overridden by position', ['leer' => 0], ['leer' => 1], false],
    ['no grants deny', null, null, false],
];
$failures = [];
foreach ($cases as [$name, $direct, $position, $expected]) {
    if (AdministrativeAdjustmentReadAuthorization::decidePermission($direct, $position) !== $expected) $failures[] = $name;
}
if ($failures !== []) {
    fwrite(STDERR, "FAIL: " . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
echo count($cases) . "/" . count($cases) . " administrative adjustment authorization unit cases PASS\n";
$writeCases = [
    ['edit grant permits adjustment write', ['editar' => 1], null, 'editar', true],
    ['read-only grant cannot write adjustment', ['leer' => 1, 'editar' => 0], null, 'editar', false],
    ['direct module denial overrides position edit grant', ['editar' => 0], ['editar' => 1], 'editar', false],
    ['unknown permission fails closed', ['editar' => 1], null, 'crear', false],
];
foreach ($writeCases as [$name, $direct, $position, $permission, $expected]) {
    if (AdministrativeAdjustmentReadAuthorization::decidePermission($direct, $position, $permission) !== $expected) {
        fwrite(STDERR, "FAIL: {$name}\n"); exit(1);
    }
}
echo count($writeCases) . "/" . count($writeCases) . " administrative adjustment write ACL cases PASS\n";

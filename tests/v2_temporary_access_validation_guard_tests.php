<?php

declare(strict_types=1);

require_once __DIR__ . '/../modelo/v2/TemporaryAccessRequestScopePrepared.php';
require_once __DIR__ . '/../modelo/v2/TemporaryAccessPinValidationV11.php';

$service = file_get_contents(__DIR__ . '/../modelo/v2/TemporaryAccessV2Service.php');
$controller = file_get_contents(__DIR__ . '/../modelo/v2/TemporaryAccessV2Controller.php');
$scope = file_get_contents(__DIR__ . '/../modelo/v2/TemporaryAccessRequestScopePrepared.php');
$validator = file_get_contents(__DIR__ . '/../modelo/v2/TemporaryAccessPinValidationV11.php');
$issuance = file_get_contents(__DIR__ . '/../modelo/v2/TemporaryAccessPinIssuanceV11.php');
$assertions = 0;
$failures = 0;
$assert = static function (bool $ok, string $name) use (&$assertions, &$failures): void {
    $assertions++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) $failures++;
};

$start = strpos($service, 'public function validatePin(');
$end = strpos($service, 'private function matchesRecentUsedPin(', $start === false ? 0 : $start);
$validate = ($start !== false && $end !== false) ? substr($service, $start, $end - $start) : '';
$createStart = strpos($service, 'public function createRequest(');
$createEnd = strpos($service, 'public function getPendingRequestsForPortal3(', $createStart === false ? 0 : $createStart);
$create = ($createStart !== false && $createEnd !== false) ? substr($service, $createStart, $createEnd - $createStart) : '';
$legacyUsedStart = strpos($service, 'private function matchesRecentUsedPin(');
$legacyUsed = $legacyUsedStart === false ? '' : substr($service, $legacyUsedStart);

$assert($validate !== '', 'validation method is inspectable');
$ackQuery = preg_match('/SELECT\s+\*\s+FROM\s+\$table\s+WHERE\s+successful_validation_uuid\s*=\s*\?\s+AND\s+status\s*=\s*[\'\"]USED[\'\"]/i', $validate) === 1;
$assert($ackQuery && str_contains($validate, "\$ack['id_dispositivo']") && str_contains($validate, "\$ack['id_estacion']")
    && str_contains($validate, "\$ack['pin_hash']"), 'lost-ACK lookup reads the canonical row with its complete context and stored verifier');
$sameContextStart = strpos($validate, '$sameContext=');
$ackBranch = $sameContextStart === false ? '' : substr($validate, $sameContextStart, 1200);
$assert($sameContextStart !== false && str_contains($ackBranch, '$pinOnly')
    && str_contains($ackBranch, 'hash_equals') && str_contains($ackBranch, 'password_verify($temporaryPin'),
    'lost-ACK success requires the original device/station/wire context and same PIN');

$pinOnlyBranch = strpos($validate, 'if ($pinOnly)');
$pinIndexedSelection = strpos($validate, 'pin_lookup_key_id=? AND pin_lookup_hmac=?');
$legacyCandidate = strpos($validate, "request_origin IN ('LEGACY_V1','LECTOR_REQUEST')");
$recentUsed = strpos($validate, '$this->matchesRecentUsedPin(');
$assert($pinOnlyBranch !== false && $pinIndexedSelection !== false
    && str_contains(substr($validate, $pinOnlyBranch, max(0, $legacyCandidate - $pinOnlyBranch)), "request_origin IN ('MANAGER_DIRECT','BIOMETRIC_ALERT')")
    && $legacyCandidate !== false && $recentUsed !== false && $legacyCandidate < $recentUsed,
    'PIN-only selects indexed V1.1 authorization; historical-used lookup remains after legacy candidate selection');
$assert(str_contains($legacyUsed, "status = 'USED'") && str_contains($legacyUsed, 'id_dispositivo = ? AND id_estacion = ?')
    && str_contains($legacyUsed, 'id_personal_resuelto = ?') && str_contains($legacyUsed, 'referencia_externa_personal = ?')
    && str_contains($legacyUsed, 'password_verify($pin'), 'a consumed legacy PIN is recognized only in its exact device/station/worker scope');

$consumeQuery = preg_match('/UPDATE\s+\$table\s+SET\s+status=\'USED\'.*?WHERE\s+id=\?\s+AND\s+status=\'AUTHORIZED\'\s+AND\s+successful_validation_uuid\s+IS\s+NULL.*?pin_expires_at_utc>UTC_TIMESTAMP\(6\)/s', $validate) === 1;
$assert($consumeQuery && str_contains($validate, 'SELECT *, (pin_expires_at_utc<=UTC_TIMESTAMP(6)) AS pin_expired FROM $table WHERE id=? FOR UPDATE')
    && str_contains($validate, '$conexion->commit(); return self::validationSuccess'),
    'single-use transition rereads the locked candidate and is conditional on status, unused UUID, and UTC expiry');
$legacySelect = strpos($validate, '$candidates=TemporaryAccessPinValidationV11::all(');
$badPinBranch = $legacySelect === false ? false : strpos($validate, 'if (!$rowCandidate || !password_verify(', $legacySelect);
$failureUpdate = $badPinBranch === false ? false : strpos($validate, 'UPDATE $table SET pin_failed_attempts=', $badPinBranch);
$assert($legacySelect !== false && $badPinBranch !== false && $failureUpdate !== false
    && strpos($validate, "request_origin IN ('LEGACY_V1','LECTOR_REQUEST')", $legacySelect) !== false
    && str_contains(substr($validate, $failureUpdate, 550), 'WHERE id=? AND status=\'AUTHORIZED\'')
    && str_contains(substr($validate, $failureUpdate, 550), '(int)$rowCandidate[\'id\']'),
    'legacy failed-attempt count changes only the locked, selected, still-authorized row');

$assert(str_contains($validate, "preg_match('/\\A[0-9]{6}\\z/D', \$temporaryPin)")
    && str_contains($controller, "\$temporaryPin = \$body['temporary_pin']")
    && str_contains($controller, "\$body['temporary_pin'] ?? (\$body['pin_code'] ?? '')")
    && str_contains($controller, "count(\$body)!==2"),
    'PIN-only accepts a six-character string without converting away leading zeroes');
$assert(str_contains($validate, 'TemporaryAccessPinIssuanceV11::digest($key,$device,$station,$temporaryPin)')
    && str_contains($issuance, 'self::digest($ring[\'keys\'][$keyId],$device,$station,$pin)')
    && str_contains($issuance, 'hash_equals'), 'issuer and validator share the device/station/PIN HMAC digest');

$assert(str_contains($validate, 'TemporaryAccessRequestScopePrepared::verifyV11Device')
    && str_contains($validate, "WHERE id=? FOR UPDATE")
    && str_contains($validate, '$this->credentialIsActiveForDevice')
    && str_contains($service, "estado = 'ACTIVE' AND revocado_at IS NULL")
    && str_contains($scope, 'op_rh_personal WHERE id=? FOR UPDATE')
    && str_contains($scope, 'WorkplacePhysicalStationResolver::resolveCanonicalLocality')
    && str_contains($scope, 'valido_desde<=UTC_TIMESTAMP(6)'),
    'current device, credential, worker identity, canonical station, and effective workplace are revalidated transactionally');
$assert(str_contains($controller, "'id_credencial' => \$authResult['credential_id']")
    && str_contains($controller, '$validationUuid, $idCredencial'), 'authenticated credential identity reaches transactional validation');
$assert(!str_contains($validate, '$this->lazyExpireRequests($conexion)'), 'validation avoids global lazy-expiry writes and lock-order inversion');
$assert(strpos($create, 'WHERE id = ? FOR UPDATE') < strpos($create, '$this->expireRequestsForIdentity')
    && !str_contains($create, '$this->lazyExpireRequests($conexion)'), 'request creation follows device-first scoped-expiration lock order');
$assert(str_contains($service, "'status'=>'VALID'")
    && preg_match("/'UNAVAILABLE'\s*=>\s*\[400,'INVALID_OR_UNAVAILABLE_PIN'/",$validator)===1
    && preg_match("/'BAD_PIN_2','BAD_PIN_1'\s*=>\s*\[400,'INVALID_PIN'/",$validator)===1
    && preg_match("/'LOCKED'\s*=>\s*\[403,'LOCKED'/",$validator)===1
    && preg_match("/'CONFLICT'\s*=>\s*\[409,'IDEMPOTENCY_CONFLICT'/",$validator)===1,
    'contractual validation response mapping is centralized in the validation result helper');

$worker = ['id' => 77, 'id_estacion' => 4, 'estado' => 1];
$assert(TemporaryAccessRequestScopePrepared::workerBelongsToStation($worker, 77, 4), 'active worker assigned to authorized physical station is accepted');
$assert(!TemporaryAccessRequestScopePrepared::workerBelongsToStation($worker, 77, 5), 'worker assigned to another physical station is denied');
$worker['estado'] = 0;
$assert(!TemporaryAccessRequestScopePrepared::workerBelongsToStation($worker, 77, 4), 'inactive worker is denied');

echo "RESULT: {$assertions} checks / {$failures} failures" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

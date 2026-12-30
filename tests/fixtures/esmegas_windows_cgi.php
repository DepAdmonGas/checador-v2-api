<?php

declare(strict_types=1);

// Loaded only by the runner after its disposable database identity check.
require_once $root . '/modelo/v2/AdminPinV2Policy.php';
require_once $root . '/modelo/v2/TemporaryAccessPinIssuanceV11.php';

$fixtureKey = static fn(string $purpose): string => hash('sha256', 'esmegas-test-' . $purpose, true);
$keyring = static fn(string $purpose): string => json_encode(['fixture'=>base64_encode($fixtureKey($purpose))], JSON_THROW_ON_ERROR);
$adminSecret = str_repeat('fixture-only-', 4);
$rates = dirname(dirname($socket)) . '/rates';
mkdir($rates, 0700);
$http = static function (string $method, string $path, ?array $json = null, array $headers = []) use (
    $socket, $root, $rates, $adminSecret, $keyring
): array {
    $body = $json === null ? '' : json_encode((object) $json, JSON_THROW_ON_ERROR);
    $env = $headers + [
        'REDIRECT_STATUS'=>'200', 'GATEWAY_INTERFACE'=>'CGI/1.1','SERVER_PROTOCOL'=>'HTTP/1.1',
        'REQUEST_METHOD'=>$method,'REQUEST_URI'=>'/api/v2' . $path,'SCRIPT_FILENAME'=>$root . '/index.php',
        'SCRIPT_NAME'=>'/index.php','QUERY_STRING'=>(string) (parse_url($path, PHP_URL_QUERY) ?? ''),
        'CONTENT_TYPE'=>'application/json','CONTENT_LENGTH'=>(string) strlen($body),'HTTPS'=>'on',
        'HTTP_HOST'=>'api.admongas.com.mx','REMOTE_ADDR'=>'192.0.2.6',
        'DB_HOST'=>'localhost','DB_NAME'=>'esmegas_bootstrap_test','DB_USER'=>'root',
        'CHECADOR_DEPLOYMENT_PROFILE'=>'production','CHECADOR_DEVICE_LINK_ENABLED'=>'1',
        'CHECADOR_DEVICE_LINK_RATE_DIR'=>$rates,'CHECADOR_DEVICE_BIOMETRIC_GRANT_ENABLED'=>'1',
        'CHECADOR_IDENTITY_SYNC_ENABLED'=>'1','CHECADOR_ADMIN_PIN_ENABLED'=>'1','CHECADOR_BIOMETRIC_ADMIN_ENABLED'=>'1',
        'CHECADOR_ADMIN_PIN_RATE_DIR'=>$rates,'CHECADOR_ADMIN_PIN_HMAC_SECRET'=>$adminSecret,
        'CHECADOR_DEVICE_OPERATION_ACTIVE_KEY_ID'=>'fixture','CHECADOR_DEVICE_OPERATION_HMAC_KEY_RING'=>$keyring('operations'),
        'RAW_PUNCH_ACTIVE_KEY_ID'=>'fixture','RAW_PUNCH_KEY_RING'=>$keyring('raw'),
        'CHECADOR_V2_WORKPLACE_COVERAGE_ENABLED'=>'1',
        'CHECADOR_TEMPORARY_PIN_ONLY_ENABLED'=>'1','CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID'=>'fixture',
        'CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING'=>$keyring('lookup'),
        'CHECADOR_TEMPORARY_PIN_ATTEMPT_ACTIVE_KEY_ID'=>'fixture','CHECADOR_TEMPORARY_PIN_ATTEMPT_HMAC_KEY_RING'=>$keyring('attempt'),
    ];
    $proc = proc_open(['/usr/bin/env','DB_PASS=','/usr/bin/php-cgi','-d','mysqli.default_socket=' . $socket,
        '-d','display_errors=0'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $root, $env);
    if (!is_resource($proc)) throw new RuntimeException('fixture CGI unavailable');
    fwrite($pipes[0], $body); fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
    stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($proc);
    [$responseHeaders,$responseBody] = preg_split("/\r?\n\r?\n/", $output, 2) + ['', ''];
    $status = preg_match('/^Status: (\d{3})/mi', $responseHeaders, $match) ? (int) $match[1] : 200;
    $result = json_decode($responseBody, true);
    if (!is_array($result) || $exit !== 0) {
        echo "CGI $method " . parse_url($path, PHP_URL_PATH) . " returned no JSON (HTTP $status, exit $exit)\n";
        return [0, []];
    }
    return [$status,$result];
};

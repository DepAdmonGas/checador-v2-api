<?php

declare(strict_types=1);

$target = trim((string)(getenv('PORTAL_CAPTURE_TEST_API_TARGET') ?: ''));
$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$body = file_get_contents('php://input');
if (!preg_match('#\Ahttp://127\.0\.0\.1:[0-9]{1,5}\z#D', $target) || !is_string($body)) {
    http_response_code(502); echo '{"code":"CAPTURE_UNAVAILABLE"}'; exit;
}

$headers = [];
foreach (function_exists('getallheaders') ? getallheaders() : [] as $name => $value) {
    if (in_array(strtolower((string)$name), ['host', 'content-length', 'connection'], true)) continue;
    $headers[] = (string)$name . ': ' . (string)$value;
}
$context = stream_context_create(['http' => [
    'method' => (string)($_SERVER['REQUEST_METHOD'] ?? 'POST'),
    'header' => implode("\r\n", $headers),
    'content' => $body,
    'timeout' => 15,
    'ignore_errors' => true,
]]);
$response = @file_get_contents($target . $uri, false, $context);
$status = 502;
foreach ($http_response_header ?? [] as $header) {
    if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) { $status = (int)$match[1]; break; }
}

$dropFile = trim((string)(getenv('PORTAL_CAPTURE_TEST_DROP_ONCE_FILE') ?: ''));
if ($response !== false && str_contains($uri, '/confirm') && $dropFile !== '' && is_file($dropFile)) {
    @unlink($dropFile);
    http_response_code(503); echo '{"code":"CAPTURE_UNAVAILABLE"}'; exit;
}

http_response_code($status);
echo is_string($response) ? $response : '{"code":"CAPTURE_UNAVAILABLE"}';

<?php
declare(strict_types=1);

set_time_limit(60);

$backendPort = '__APP_PORT__';
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
if (!is_string($requestUri) || $requestUri === '' || $requestUri[0] !== '/') {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Bad Request';
    exit;
}

$upgradeHeader = $_SERVER['HTTP_UPGRADE'] ?? '';
if (is_string($upgradeHeader) && strcasecmp(trim($upgradeHeader), 'websocket') === 0) {
    http_response_code(426);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'WebSocket upgrade unsupported; use polling transport.';
    exit;
}

$targetUrl = 'http://127.0.0.1:' . $backendPort . $requestUri;
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$rawBody = file_get_contents('php://input');
if ($rawBody === false) {
    $rawBody = '';
}

$incomingHeaders = function_exists('getallheaders') ? getallheaders() : [];
$forwardHeaders = [];
$skipRequestHeaders = [
    'host' => true,
    'connection' => true,
    'content-length' => true,
    'accept-encoding' => true,
    'upgrade' => true,
    'transfer-encoding' => true,
];

foreach ($incomingHeaders as $name => $value) {
    $lower = strtolower((string) $name);
    if (isset($skipRequestHeaders[$lower])) {
        continue;
    }
    $forwardHeaders[] = $name . ': ' . $value;
}

// Ensure Authorization survives Apache -> lsphp
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (is_string($authHeader) && $authHeader !== '') {
    $hasAuth = false;
    foreach ($forwardHeaders as $hdr) {
        if (stripos($hdr, 'authorization:') === 0) {
            $hasAuth = true;
            break;
        }
    }
    if (!$hasAuth) {
        $forwardHeaders[] = 'Authorization: ' . $authHeader;
    }
}

$clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
if (is_string($clientIp) && $clientIp !== '') {
    $forwardHeaders[] = 'X-Forwarded-For: ' . $clientIp;
}
$forwardHeaders[] = 'X-Forwarded-Proto: https';
if (!empty($_SERVER['HTTP_HOST'])) {
    $forwardHeaders[] = 'X-Forwarded-Host: ' . $_SERVER['HTTP_HOST'];
}
$forwardHeaders[] = 'Expect:';

$ch = curl_init($targetUrl);
curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
curl_setopt($ch, CURLOPT_TIMEOUT, 45);
curl_setopt($ch, CURLOPT_HTTPHEADER, $forwardHeaders);
curl_setopt($ch, CURLOPT_ENCODING, '');

if ($method !== 'GET' && $method !== 'HEAD') {
    curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
}

$rawResponse = curl_exec($ch);
if ($rawResponse === false) {
    $err = curl_error($ch);
    curl_close($ch);
    http_response_code(502);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Servicio temporalmente no disponible.', 'detail' => $err]);
    exit;
}

$statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
curl_close($ch);

$rawHeaders = substr($rawResponse, 0, $headerSize);
$body = substr($rawResponse, $headerSize);

http_response_code($statusCode > 0 ? $statusCode : 200);

$skipResponseHeaders = [
    'transfer-encoding' => true,
    'connection' => true,
    'keep-alive' => true,
    'content-length' => true,
    'content-encoding' => true,
    'upgrade' => true,
];

foreach (preg_split("/\r\n|\n|\r/", $rawHeaders) as $line) {
    if ($line === '' || stripos($line, 'HTTP/') === 0) {
        continue;
    }
    $pos = strpos($line, ':');
    if ($pos === false) {
        continue;
    }
    $name = trim(substr($line, 0, $pos));
    $lower = strtolower($name);
    if (isset($skipResponseHeaders[$lower])) {
        continue;
    }
    header($name . ': ' . trim(substr($line, $pos + 1)), false);
}

if ($method !== 'HEAD') {
    echo $body;
}

<?php
declare(strict_types=1);

function httpAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function httpRequest(string $url, string $token, string $secret, string $requestId, string $body, string $contentType = 'application/json'): array
{
    $headers = [
        'Content-Type: ' . $contentType,
        'X-Request-ID: ' . $requestId,
    ];
    if ($token !== '') $headers[] = 'Authorization: Bearer ' . $token;
    if ($secret !== '') $headers[] = 'X-CLM-Signature: sha256=' . hash_hmac('sha256', $body, $secret);
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => 3,
            'ignore_errors' => true,
        ],
    ]);
    $response = file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $m) === 1) $status = (int) $m[1];
    }
    return [$status, is_string($response) ? json_decode($response, true) : null];
}

$root = sys_get_temp_dir() . '/ppam-http-' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700, true)) throw new RuntimeException('Cannot create HTTP test directory.');
$db = $root . '/ppam.sqlite';
$token = bin2hex(random_bytes(32));
$secret = bin2hex(random_bytes(32));
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($socket === false) throw new RuntimeException('Cannot allocate HTTP test port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr((string) $address, ':'), 1);
$command = [
    '/usr/bin/env',
    'PPAM_DB_PATH=' . $db,
    'PPAM_SERVICE_TOKEN=' . $token,
    'PPAM_IDENTITY_HMAC_SECRET=' . $secret,
    PHP_BINARY,
    '-S',
    '127.0.0.1:' . $port,
    '-t',
    __DIR__ . '/../public',
    __DIR__ . '/../public/index.php',
];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', '/dev/null', 'a'],
    2 => ['file', '/dev/null', 'a'],
];
$process = proc_open($command, $descriptors, $pipes, __DIR__ . '/..');
if (!is_resource($process)) throw new RuntimeException('Cannot start private PPAM HTTP process.');
try {
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $probeErrno, $probeError, 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    httpAssert($ready, 'Private PPAM HTTP process did not become ready.');
    $base = 'http://127.0.0.1:' . $port . '/internal/v1/not-registered';
    [$unauthStatus, $unauth] = httpRequest($base, '', $secret, 'request-unauth-1', '{}');
    httpAssert($unauthStatus === 401 && ($unauth['error']['code'] ?? null) === 'SERVICE_UNAUTHENTICATED',
        'Missing service credential must be rejected before route execution.');

    [$badSignatureStatus, $badSignature] = httpRequest($base, $token, str_repeat('x', 64), 'request-badsig-1', '{}');
    httpAssert($badSignatureStatus === 401 && ($badSignature['error']['code'] ?? null) === 'SERVICE_UNAUTHENTICATED',
        'A request signed with the wrong HMAC secret must be rejected.');

    [$badJsonStatus, $badJson] = httpRequest($base, $token, $secret, 'request-badjson-1', '{');
    httpAssert($badJsonStatus === 400 && ($badJson['error']['code'] ?? null) === 'INVALID_REQUEST',
        'Malformed JSON must produce a bounded 400 response.');

    [$unknownStatus, $unknown] = httpRequest($base, $token, $secret, 'request-unknown-1', json_encode([
        'schema_version' => '1',
        'request_id' => 'request-unknown-1',
        'idempotency_key' => 'unknown-route-key-001',
        'verified_identity' => ['issuer' => 'https://id.example/', 'subject' => 'not-provisioned'],
        'payload' => ['probe' => 'unknown-route'],
    ], JSON_THROW_ON_ERROR));
    httpAssert($unknownStatus === 404 && ($unknown['error']['code'] ?? null) === 'NOT_FOUND',
        'Unknown paths must fail closed with a stable 404 envelope; got status=' . $unknownStatus . ' body=' . json_encode($unknown));
    httpAssert(!str_contains(json_encode($unknown), 'ApplicationBoundary.php')
        && !str_contains(json_encode($unknown), 'Stack trace'),
        'HTTP failures must not expose internal implementation details.');

    echo "PPAM private HTTP boundary: 3 passed, 0 failed\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    foreach (glob($root . '/*') ?: [] as $file) @unlink($file);
    @rmdir($root);
}

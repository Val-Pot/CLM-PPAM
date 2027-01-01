<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\DomainException;
use PPAM\PPAMApplicationService;

$limit = 4_194_304;
$requestId = str_repeat('x', 128);
$method = new ReflectionMethod(PPAMApplicationService::class, 'assertRankingResponseFits');

$flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
$emptyEnvelope = [
    'schema_version' => '1',
    'request_id' => $requestId,
    'ok' => true,
    'data' => ['padding' => ''],
];
$baseBytes = strlen(json_encode($emptyEnvelope, $flags));
$paddingBytes = $limit - $baseBytes;
if ($paddingBytes < 0) throw new RuntimeException('Response envelope baseline exceeds the limit.');

$method->invoke(null, ['padding' => str_repeat('x', $paddingBytes)], $requestId);

$rejected = false;
try {
    $method->invoke(null, ['padding' => str_repeat('x', $paddingBytes + 1)], $requestId);
} catch (DomainException $error) {
    $rejected = $error->getMessage() === 'RESPONSE_TOO_LARGE';
}
if (!$rejected) throw new RuntimeException('A response one byte above 4 MiB must be rejected.');

echo "PASS: PPAM ranking response envelope is bounded at exactly 4 MiB before commit\n";

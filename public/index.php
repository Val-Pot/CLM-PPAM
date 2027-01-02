<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\DomainException;
use PPAM\PPAMApplicationService;
use PPAM\SqliteDisclosureGrantRepository;
use PPAM\SqliteIdentityRepository;
use PPAM\SqliteLifecycleRepository;

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (is_array($error) && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log('PPAM fatal shutdown: ' . ($error['message'] ?? 'unknown error')
            . ' at ' . ($error['file'] ?? 'unknown') . ':' . ($error['line'] ?? 0));
    }
});

function ppam_diagnostic(string $stage, string $requestId): void
{
    if (getenv('PPAM_DIAGNOSTICS') === '1') {
        error_log('PPAM request stage [' . $requestId . ']: ' . $stage);
    }
}

function ppam_response(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function ppam_public_error(Throwable $error, string $requestId): never
{
    $message = $error instanceof DomainException ? $error->getMessage() : '';
if (!$error instanceof DomainException || $message === 'IDEMPOTENCY_RESPONSE_INTEGRITY_FAILURE') {
        error_log('PPAM internal failure [' . $requestId . ']: ' . get_class($error) . ': ' . $error->getMessage());
    }
    $status = match (true) {
        $message === 'INVALID_REQUEST' => 400,
        $message === 'RESPONSE_TOO_LARGE' => 413,
        in_array($message, ['SERVICE_UNAUTHENTICATED'], true) => 401,
        in_array($message, ['FORBIDDEN', 'PPAM_IDENTITY_NOT_MAPPED'], true) => 403,
        $message === 'NOT_FOUND' || str_ends_with($message, 'not found.') => 404,
        str_contains($message, 'STALE_') || in_array($message, ['STATE_CONFLICT', 'IDEMPOTENCY_CONFLICT'], true) => 409,
        $message === 'IDEMPOTENCY_RESPONSE_INTEGRITY_FAILURE' => 500,
        default => $error instanceof DomainException ? 422 : 500,
    };
    $code = match ($status) {
        400 => 'INVALID_REQUEST',
        413 => 'RESPONSE_TOO_LARGE',
        401 => 'SERVICE_UNAUTHENTICATED',
        403 => 'FORBIDDEN',
        404 => 'NOT_FOUND',
        409 => $message === 'IDEMPOTENCY_CONFLICT' ? 'IDEMPOTENCY_CONFLICT' : 'STATE_CONFLICT',
        422 => 'DOMAIN_REJECTED',
        default => 'INTERNAL_ERROR',
    };
    $publicMessage = match ($code) {
        'INVALID_REQUEST' => 'The request envelope or operation payload is invalid.',
        'RESPONSE_TOO_LARGE' => 'The ranking result exceeds the supported response limit.',
        'SERVICE_UNAUTHENTICATED' => 'The calling service is not authenticated.',
        'FORBIDDEN' => 'The authenticated identity is not authorized for this PPAM operation.',
        'NOT_FOUND' => 'The requested PPAM resource was not found.',
        'STATE_CONFLICT' => 'The requested state transition conflicts with the current state.',
        'IDEMPOTENCY_CONFLICT' => 'The idempotency key was already used for a different command.',
        'DOMAIN_REJECTED' => 'The PPAM domain rejected the requested operation.',
        default => 'The PPAM application operation failed.',
    };
    ppam_response($status, [
        'schema_version' => '1',
        'request_id' => $requestId,
        'ok' => false,
        'error' => ['code' => $code, 'message' => $publicMessage, 'retryable' => $status >= 500],
    ]);
}

$requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
$routePath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
ppam_diagnostic('request-received ' . (is_string($routePath) ? $routePath : 'invalid-route'), (string) $requestId);

// Readiness is intentionally a non-mutating internal probe. It reports only
// whether the private service can authenticate callers and open durable storage.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $routePath === '/healthz') {
    $token = getenv('PPAM_SERVICE_TOKEN') ?: '';
    $identitySecret = getenv('PPAM_IDENTITY_HMAC_SECRET') ?: '';
    $databasePath = getenv('PPAM_DB_PATH') ?: '';
    $ready = strlen($token) >= 32
        && strlen($identitySecret) >= 32
        && $databasePath !== ''
        && $databasePath !== ':memory:'
        && str_starts_with($databasePath, '/');
    if ($ready) {
        try {
            $pdo = new PDO('sqlite:' . $databasePath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 2,
            ]);
            $pdo->query('SELECT 1')->fetchColumn();
        } catch (Throwable) {
            $ready = false;
        }
    }
    http_response_code($ready ? 200 : 503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(['status' => $ready ? 'ready' : 'not_ready'], JSON_THROW_ON_ERROR);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ppam_response(405, ['schema_version' => '1', 'request_id' => $requestId, 'ok' => false,
        'error' => ['code' => 'METHOD_NOT_ALLOWED', 'message' => 'POST is required.', 'retryable' => false]]);
}
$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
if ($contentType !== 'application/json') {
    ppam_response(400, ['schema_version' => '1', 'request_id' => $requestId, 'ok' => false,
        'error' => ['code' => 'INVALID_REQUEST', 'message' => 'JSON content type is required.', 'retryable' => false]]);
}

$expectedToken = getenv('PPAM_SERVICE_TOKEN') ?: '';
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (strlen($expectedToken) < 32 || !str_starts_with($authorization, 'Bearer ')
    || !hash_equals($expectedToken, substr($authorization, 7))) {
    ppam_response(401, ['schema_version' => '1', 'request_id' => $requestId, 'ok' => false,
        'error' => ['code' => 'SERVICE_UNAUTHENTICATED', 'message' => 'The calling service is not authenticated.', 'retryable' => false]]);
}

try {
    if (!is_string($requestId) || preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $requestId) !== 1) {
        throw new DomainException('INVALID_REQUEST');
    }
    // A full 100-candidate / 100-rule ranking request can exceed 1 MiB.
    // Bound both the declared and actual body size before JSON decoding.
    $maxRequestBytes = 2 * 1024 * 1024;
    $declaredLength = $_SERVER['CONTENT_LENGTH'] ?? null;
    if (is_string($declaredLength)
        && ctype_digit($declaredLength)
        && (int) $declaredLength > $maxRequestBytes) {
        throw new DomainException('INVALID_REQUEST');
    }
    $raw = file_get_contents('php://input', false, null, 0, $maxRequestBytes + 1);
    if (!is_string($raw) || strlen($raw) > $maxRequestBytes) throw new DomainException('INVALID_REQUEST');
    // The shared service token authenticates the caller; this HMAC binds the
    // caller-verified CLM identity assertion to the exact request bytes.
    $identitySecret = getenv('PPAM_IDENTITY_HMAC_SECRET') ?: '';
    $signature = $_SERVER['HTTP_X_CLM_SIGNATURE'] ?? '';
    if (strlen($identitySecret) < 32
        || !is_string($signature)
        || !preg_match('/^sha256=[a-f0-9]{64}$/D', $signature)
        || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $identitySecret), $signature)) {
        ppam_response(401, ['schema_version' => '1', 'request_id' => $requestId, 'ok' => false,
            'error' => ['code' => 'SERVICE_UNAUTHENTICATED', 'message' => 'The calling service is not authenticated.', 'retryable' => false]]);
    }
    try { $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new DomainException('INVALID_REQUEST'); }
    $allowedEnvelope = ['schema_version', 'request_id', 'idempotency_key', 'verified_identity', 'payload'];
    if (!is_array($body) || array_is_list($body)
        || array_diff(array_keys($body), $allowedEnvelope) !== []
        || ($body['schema_version'] ?? null) !== '1'
        || ($body['request_id'] ?? null) !== $requestId
        || !is_array($body['verified_identity'] ?? null)
        || array_is_list($body['verified_identity'])
        || array_diff(array_keys($body['verified_identity']), ['issuer', 'subject']) !== []
        || !is_string($body['verified_identity']['issuer'] ?? null)
        || trim($body['verified_identity']['issuer']) === ''
        || !is_string($body['verified_identity']['subject'] ?? null)
        || trim($body['verified_identity']['subject']) === ''
        || !is_array($body['payload'] ?? null)
        || array_is_list($body['payload'])) {
        throw new DomainException('INVALID_REQUEST');
    }

    $route = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $identity = $body['verified_identity'];
    $payload = $body['payload'];
    $idempotencyKey = $body['idempotency_key'] ?? null;
    $queryRoutes = ['/internal/v1/matching/get', '/internal/v1/ranking/get', '/internal/v1/negotiations/get', '/internal/v1/drafts/get', '/internal/v1/drafts/inclusion/get'];
    if (!in_array($route, $queryRoutes, true)
        && (!is_string($idempotencyKey) || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200)) {
        throw new DomainException('INVALID_REQUEST');
    }

    $databasePath = getenv('PPAM_DB_PATH') ?: '';
    if ($databasePath === '' || $databasePath === ':memory:') {
        throw new RuntimeException('Production PPAM_DB_PATH must be a persistent SQLite file.');
    }
    ppam_diagnostic('opening-database', $requestId);
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    ppam_diagnostic('database-opened', $requestId);
    $pdo->exec('PRAGMA journal_mode = WAL');
    ppam_diagnostic('wal-enabled', $requestId);
    $pdo->exec('PRAGMA synchronous = FULL');
    $lifecycle = new SqliteLifecycleRepository($pdo);
    $disclosures = new SqliteDisclosureGrantRepository($pdo);
    $identities = new SqliteIdentityRepository($pdo);
    $application = new PPAMApplicationService($pdo, $lifecycle, $disclosures, $identities);
    ppam_diagnostic('application-ready', $requestId);

    ppam_diagnostic('dispatch-' . basename((string) $route), $requestId);
    $data = match ($route) {
        '/internal/v1/matching/run' => $application->createMatchingRun(
            $identity['issuer'], $identity['subject'], $payload, $idempotencyKey,
        ),
        '/internal/v1/matching/batch' => $application->createMatchingBatch(
            $identity['issuer'], $identity['subject'], $payload, $idempotencyKey,
        ),
        '/internal/v1/ranking/run' => $application->rankMatchingRuns(
            $identity['issuer'], $identity['subject'], $payload, $idempotencyKey, $requestId,
        ),
        '/internal/v1/matching/get' => (function () use ($application, $identity, $payload): array {
            ppam_assert_keys($payload, ['runId']);
            return $application->getMatchingRun(
            $identity['issuer'], $identity['subject'], ppam_required_string($payload, 'runId'),
            );
        })(),
        '/internal/v1/ranking/get' => (function () use ($application, $identity, $payload, $requestId): array {
            ppam_assert_keys($payload, ['runId']);
            return $application->getRankingRun(
                $identity['issuer'], $identity['subject'], ppam_required_string($payload, 'runId'), $requestId,
            );
        })(),
        '/internal/v1/negotiations/start' => $application->startNegotiation(
            $identity['issuer'], $identity['subject'], $payload, $idempotencyKey,
        ),
        '/internal/v1/negotiations/propose',
        '/internal/v1/negotiations/counterpropose',
        '/internal/v1/negotiations/accept',
        '/internal/v1/negotiations/reject',
        '/internal/v1/negotiations/withdraw',
        '/internal/v1/negotiations/complete' => $application->negotiationCommand(
            $identity['issuer'], $identity['subject'],
            basename($route), $payload, $idempotencyKey,
        ),
        '/internal/v1/negotiations/admin-close' => $application->adminCloseNegotiation(
            $identity['issuer'], $identity['subject'], $payload, $idempotencyKey,
        ),
        '/internal/v1/negotiations/get' => (function () use ($application, $identity, $payload): array {
            ppam_assert_keys($payload, ['sessionId']);
            return $application->getNegotiation(
            $identity['issuer'], $identity['subject'], ppam_required_string($payload, 'sessionId'),
            );
        })(),
        '/internal/v1/drafts/inclusion/decide' => $application->decideDraftInclusion(
            $identity['issuer'], $identity['subject'], $payload, $idempotencyKey,
        ),
        '/internal/v1/drafts/inclusion/get' => (function () use ($application, $identity, $payload): array {
            ppam_assert_keys($payload, ['sessionId', 'draftVersion']);
            return $application->getDraftInclusionSnapshot($identity['issuer'], $identity['subject'],
                ppam_required_string($payload, 'sessionId'), ppam_required_int($payload, 'draftVersion'));
        })(),
        '/internal/v1/drafts/compose' => $application->composeDraft(
            $identity['issuer'], $identity['subject'], $payload, $idempotencyKey,
        ),
        '/internal/v1/drafts/get' => (function () use ($application, $identity, $payload): array {
            ppam_assert_keys($payload, ['draftId', 'draftVersion']);
            return $application->getDraft(
            $identity['issuer'], $identity['subject'],
            ppam_required_string($payload, 'draftId'), ppam_required_int($payload, 'draftVersion'),
            );
        })(),
        default => throw new DomainException('NOT_FOUND'),
    };

    ppam_diagnostic('operation-complete', $requestId);
    ppam_response(200, ['schema_version' => '1', 'request_id' => $requestId, 'ok' => true, 'data' => $data]);
} catch (Throwable $error) {
    ppam_public_error($error, $requestId);
}

function ppam_required_string(array $payload, string $key): string
{
    $value = $payload[$key] ?? null;
    if (!is_string($value) || trim($value) === '') throw new DomainException('INVALID_REQUEST');
    return $value;
}

function ppam_required_int(array $payload, string $key): int
{
    $value = $payload[$key] ?? null;
    if (!is_int($value)) throw new DomainException('INVALID_REQUEST');
    return $value;
}

function ppam_assert_keys(array $payload, array $allowed): void
{
    if (array_is_list($payload) || array_diff(array_keys($payload), $allowed) !== []) {
        throw new DomainException('INVALID_REQUEST');
    }
}

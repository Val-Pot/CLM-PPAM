<?php
declare(strict_types=1);

/**
 * CI-only private HTTP adapter used to prove the real PHP domain core can be
 * reached through the CLM MCP application boundary. Never deploy this script.
 */
require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementDraftComposer;
use PPAM\AgreementReadiness;
use PPAM\Comparator;
use PPAM\CompositionRuleSet;
use PPAM\DraftInclusionSnapshot;
use PPAM\DomainException;
use PPAM\Eligibility;
use PPAM\EvidenceState;
use PPAM\FixedNegotiationClock;
use PPAM\MatchingResult;
use PPAM\NegotiationEngine;
use PPAM\DisclosureGrant;
use PPAM\DisclosurePurpose;
use PPAM\SqliteDisclosureGrantRepository;
use PPAM\SqliteNegotiationDisclosureGuard;
use PPAM\NegotiationSession;
use PPAM\PropertyDefinition;
use PPAM\PropertyMatchResult;
use PPAM\PropertyOutcome;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;

const CI_ISSUER = 'https://ci.ppam.test/';
const CI_PROJECT_SUBJECT = 'project-owner';
const CI_CANDIDATE_SUBJECT = 'candidate';

function ci_json_response(int $status, array $body): never
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function ci_fixture(): array
{
    $license = new PropertyDefinition('p-license', 1, 'LICENSE', 'ENUM', 'SINGLE', ['ACTIVE']);
    $rate = new PropertyDefinition('p-rate', 1, 'HOURLY_RATE', 'DECIMAL');
    $hours = new PropertyDefinition('p-hours', 1, 'WEEKLY_HOURS', 'INTEGER');
    $requirements = new RequirementProfile('ci-req-v1', 1, 'ci-project', 'ci-role', 1, [
        new RequirementProperty($license, RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 'ACTIVE']),
        new RequirementProperty($rate, RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], false, true),
        new RequirementProperty($hours, RequirementLevel::CONTRACTUAL, Comparator::MIN, ['min' => 10], false, true),
    ]);
    $sorted = $requirements->properties;
    usort($sorted, static fn(RequirementProperty $a, RequirementProperty $b): int => $a->definition->propertyId <=> $b->definition->propertyId);
    $requirementHash = PPAM\CanonicalJson::hash([
        'profileId' => $requirements->profileId,
        'version' => $requirements->version,
        'projectId' => $requirements->projectId,
        'roleTemplateId' => $requirements->roleTemplateId,
        'roleTemplateVersion' => $requirements->roleTemplateVersion,
        'properties' => $sorted,
    ]);
    $role = new RoleAssignment('ci-role-assignment-1', 'ci-project', CI_CANDIDATE_SUBJECT, 'ci-role', 1);
    $properties = [
        new PropertyMatchResult('p-license', 'LICENSE', 1, RequirementLevel::MANDATORY, PropertyOutcome::MATCH,
            'ACTIVE', 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, null, [], 'Mandatory qualification satisfied.', [], null),
        new PropertyMatchResult('p-rate', 'HOURLY_RATE', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE,
            40, 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Rate is negotiable.', [], null),
        new PropertyMatchResult('p-hours', 'WEEKLY_HOURS', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE,
            20, 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Hours are negotiable.', [], null),
    ];
    $matching = new MatchingResult(
        'ci-matching-run-1', '2026-12-27T09:00:00Z', '2026-12-27T08:59:00Z',
        str_repeat('d', 64), 'P1.1', Eligibility::ELIGIBLE, AgreementReadiness::READY,
        $properties, [], [
            'requirementProfile' => ['id' => $requirements->profileId, 'version' => $requirements->version],
            'requirementProfileHash' => $requirementHash,
            'participantId' => $role->participantId,
            'roleAssignmentId' => $role->roleAssignmentId,
            'profileSnapshots' => ['PARTICIPANT' => ['id' => 'ci-profile-1', 'version' => 1]],
            'disclosureSnapshotId' => 'ci-disclosure-1',
            'disclosureGrantRevisions' => [['id' => 'ci-grant-1', 'revision' => 1]],
        ]
    );
    return [$role, $requirements, $matching];
}

function ci_actor(array $identity): array
{
    if (($identity['issuer'] ?? null) !== CI_ISSUER) {
        throw new DomainException('PPAM_IDENTITY_NOT_MAPPED');
    }
    return match ($identity['subject'] ?? null) {
        CI_PROJECT_SUBJECT => ['actorId' => CI_PROJECT_SUBJECT, 'principalId' => CI_PROJECT_SUBJECT],
        CI_CANDIDATE_SUBJECT => ['actorId' => CI_CANDIDATE_SUBJECT, 'principalId' => CI_CANDIDATE_SUBJECT],
        default => throw new DomainException('PPAM_IDENTITY_NOT_MAPPED'),
    };
}

function ci_session(): NegotiationSession
{
    $session = $_SESSION['negotiation'] ?? null;
    if (!$session instanceof NegotiationSession) {
        throw new DomainException('SESSION_NOT_STARTED');
    }
    return $session;
}

function ci_summary(NegotiationSession $session): array
{
    $replay = $session->replay();
    $properties = [];
    foreach ($replay->properties as $id => $state) {
        $properties[$id] = [
            'status' => $state->status->value,
            'revision' => $state->revision,
            'activeProposalRevision' => $state->activeProposalRevision,
            'activeValue' => $state->activeValue,
            'activeProposerPrincipalId' => $state->activeProposerPrincipalId,
            'activeProposalSequence' => $state->activeProposalSequence,
            'agreedProposalRevision' => $state->agreedProposalRevision,
            'agreedValue' => $state->agreedValue,
        ];
    }
    ksort($properties);
    return [
        'sessionId' => $session->sessionId,
        'status' => $replay->sessionStatus->value,
        'revision' => $replay->sessionRevision,
        'eventCount' => count($session->events),
        'matchingRunId' => $session->matchingRunId,
        'projectPrincipalId' => $session->projectPrincipalId,
        'candidatePrincipalId' => $session->candidatePrincipalId,
        'properties' => $properties,
    ];
}

function ci_payload(array $body, array $allowed): array
{
    $payload = $body['payload'] ?? null;
    if (!is_array($payload) || ($payload !== [] && array_is_list($payload))) {
        throw new DomainException('INVALID_REQUEST');
    }
    $unknown = array_diff(array_keys($payload), $allowed);
    if ($unknown !== []) throw new DomainException('UNKNOWN_ARGUMENT');
    return $payload;
}

/**
 * Adapter-level idempotency is participant- and operation-scoped and stores
 * the original response, not merely the latest mutable session projection.
 */
function ci_engine_key(array $actor, string $operation, string $key): string
{
    return 'ci:' . hash('sha256', $actor['principalId'] . "\0" . $operation . "\0" . $key);
}

function ci_idempotent(array $actor, string $operation, string $key, array $payload, callable $execute): array
{
    if ($key === '') throw new DomainException('IDEMPOTENCY_KEY_REQUIRED');
    $scope = hash('sha256', $actor['principalId'] . "\0" . $operation . "\0" . $key);
    // This CI-only transport stub checks exact JSON replay; production
    // application idempotency is exercised through ApplicationBoundary tests.
    $commandHash = hash('sha256', json_encode(
        $payload,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ));
    $existing = $_SESSION['idempotency'][$scope] ?? null;
    if (is_array($existing)) {
        if (!is_string($existing['hash'] ?? null) || !hash_equals($existing['hash'], $commandHash)) {
            throw new DomainException('IDEMPOTENCY_KEY_REUSED: key already belongs to a different command.');
        }
        if (!is_array($existing['response'] ?? null)) throw new DomainException('IDEMPOTENCY_RESPONSE_MISSING');
        return $existing['response'];
    }
    $response = $execute();
    $_SESSION['idempotency'][$scope] = ['hash' => $commandHash, 'response' => $response];
    return $response;
}

$serviceToken = getenv('PPAM_CI_SERVICE_TOKEN') ?: '';
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($serviceToken === '' || !str_starts_with($authorization, 'Bearer ')
    || !hash_equals($serviceToken, substr($authorization, 7))) {
    ci_json_response(401, ['ok' => false, 'error' => ['code' => 'SERVICE_UNAUTHENTICATED']]);
}

$body = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ci_json_response(405, ['ok' => false, 'error' => ['code' => 'METHOD_NOT_ALLOWED']]);
}
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 16384) {
    ci_json_response(400, ['ok' => false, 'error' => ['code' => 'INVALID_REQUEST']]);
}
try {
    $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $allowedEnvelopeKeys = ['schema_version', 'request_id', 'idempotency_key', 'verified_identity', 'payload'];
    if (!is_array($body) || array_is_list($body)
        || array_diff(array_keys($body), $allowedEnvelopeKeys) !== []
        || ($body['schema_version'] ?? null) !== '1'
        || !is_string($body['request_id'] ?? null) || $body['request_id'] === ''
        || !hash_equals($body['request_id'], (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? ''))
        || !is_array($body['verified_identity'] ?? null)
        || array_is_list($body['verified_identity'])
        || array_diff(array_keys($body['verified_identity']), ['issuer', 'subject']) !== []
        || !is_string($body['verified_identity']['issuer'] ?? null)
        || !is_string($body['verified_identity']['subject'] ?? null)) {
        throw new DomainException('INVALID_REQUEST');
    }
    $identity = $body['verified_identity'];
    $actor = ci_actor($identity);
    $route = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $idempotencyKey = $body['idempotency_key'] ?? null;
    $queryRoutes = [
        '/internal/v1/negotiations/get',
        '/internal/v1/drafts/get',
    ];
    if (!in_array($route, $queryRoutes, true)
        && (!is_string($idempotencyKey) || $idempotencyKey === '')) {
        throw new DomainException('IDEMPOTENCY_KEY_REQUIRED');
    }

    session_name('PPAM_CI_SESSION');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => false, 'path' => '/']);
    session_start();

    $clock = new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z'));
    $pdo = new PDO('sqlite::memory:');
    $disclosureRepository = new SqliteDisclosureGrantRepository($pdo);
    $disclosureRepository->appendRevision(new DisclosureGrant(
        'ci-grant-1',
        1,
        CI_CANDIDATE_SUBJECT,
        'ci-project',
        null,
        ['p-license', 'p-rate', 'p-hours'],
        [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
        '2026-01-01T00:00:00Z',
        null,
        CI_CANDIDATE_SUBJECT,
    ), '2026-12-27T08:00:00Z');
    $engine = new NegotiationEngine($clock, new SqliteNegotiationDisclosureGuard($disclosureRepository));
    $data = match ($route) {
        '/internal/v1/negotiations/start' => (function () use ($actor, $idempotencyKey, $engine, $body): array {
            if ($actor['principalId'] !== CI_PROJECT_SUBJECT) throw new DomainException('FORBIDDEN');
            $p = ci_payload($body, ['matchingRunId']);
            return ci_idempotent($actor, 'negotiations.start', (string) $idempotencyKey, $p, function () use ($actor, $idempotencyKey, $engine): array {
                if (isset($_SESSION['negotiation'])) throw new DomainException('SESSION_ALREADY_STARTED');
                [$role, $requirements, $matching] = ci_fixture();
                $sessionId = 'ci-session-' . substr(hash('sha256', $idempotencyKey), 0, 16);
                $session = $engine->startSession($sessionId, $actor['principalId'], $role, $requirements, $matching);
                $_SESSION['negotiation'] = $session;
                return ci_summary($session);
            });
        })(),
        '/internal/v1/negotiations/propose' => (function () use ($body, $actor, $engine, $idempotencyKey): array {
            $p = ci_payload($body, ['propertyId', 'value', 'expectedPropertyRevision']);
            return ci_idempotent($actor, 'negotiations.propose', (string) $idempotencyKey, $p, function () use ($p, $actor, $engine, $idempotencyKey): array {
                $session = ci_session();
                $next = $engine->propose($session, (string) ($p['propertyId'] ?? ''), $p['value'] ?? null,
                    $actor['actorId'], $actor['principalId'], (int) ($p['expectedPropertyRevision'] ?? -1),
                    ci_engine_key($actor, 'negotiations.propose', (string) $idempotencyKey));
                $_SESSION['negotiation'] = $next;
                return ci_summary($next);
            });
        })(),
        '/internal/v1/negotiations/counterpropose' => (function () use ($body, $actor, $engine, $idempotencyKey): array {
            error_log('PPAM_CI_COUNTERPROPOSE: route entered');
            $p = ci_payload($body, ['propertyId', 'value', 'expectedPropertyRevision']);
            error_log('PPAM_CI_COUNTERPROPOSE: payload validated');
            return ci_idempotent($actor, 'negotiations.counterpropose', (string) $idempotencyKey, $p, function () use ($p, $actor, $engine, $idempotencyKey): array {
                error_log('PPAM_CI_COUNTERPROPOSE: idempotent callback entered');
                $session = ci_session();
                error_log('PPAM_CI_COUNTERPROPOSE: session loaded');
                $next = $engine->counterPropose($session, (string) ($p['propertyId'] ?? ''), $p['value'] ?? null,
                    $actor['actorId'], $actor['principalId'], (int) ($p['expectedPropertyRevision'] ?? -1),
                    ci_engine_key($actor, 'negotiations.counterpropose', (string) $idempotencyKey));
                error_log('PPAM_CI_COUNTERPROPOSE: domain command completed');
                $_SESSION['negotiation'] = $next;
                $summary = ci_summary($next);
                error_log('PPAM_CI_COUNTERPROPOSE: summary completed');
                return $summary;
            });
        })(),
        '/internal/v1/negotiations/accept' => (function () use ($body, $actor, $engine, $idempotencyKey): array {
            $p = ci_payload($body, ['propertyId', 'proposalRevision', 'expectedPropertyRevision']);
            return ci_idempotent($actor, 'negotiations.accept', (string) $idempotencyKey, $p, function () use ($p, $actor, $engine, $idempotencyKey): array {
                $session = ci_session();
                $next = $engine->accept($session, (string) ($p['propertyId'] ?? ''), (int) ($p['proposalRevision'] ?? -1),
                    $actor['actorId'], $actor['principalId'], (int) ($p['expectedPropertyRevision'] ?? -1),
                    ci_engine_key($actor, 'negotiations.accept', (string) $idempotencyKey));
                $_SESSION['negotiation'] = $next;
                return ci_summary($next);
            });
        })(),
        '/internal/v1/negotiations/complete' => (function () use ($body, $actor, $engine, $idempotencyKey): array {
            $p = ci_payload($body, ['expectedSessionRevision']);
            return ci_idempotent($actor, 'negotiations.complete', (string) $idempotencyKey, $p, function () use ($p, $actor, $engine, $idempotencyKey): array {
                $session = ci_session();
                $next = $engine->complete($session, $actor['actorId'], $actor['principalId'],
                    (int) ($p['expectedSessionRevision'] ?? -1), ci_engine_key($actor, 'negotiations.complete', (string) $idempotencyKey));
                $_SESSION['negotiation'] = $next;
                return ci_summary($next);
            });
        })(),
        '/internal/v1/negotiations/get' => ci_summary(ci_session()),
        '/internal/v1/drafts/compose' => (function () use ($body, $actor, $idempotencyKey): array {
            $p = ci_payload($body, ['draftId', 'draftVersion']);
            return ci_idempotent($actor, 'drafts.compose', (string) $idempotencyKey, $p, function () use ($p): array {
                $session = ci_session();
                $snapshot = new DraftInclusionSnapshot('ci-inclusion-' . (int) ($p['draftVersion'] ?? 1),
                    $session->sessionId, (int) ($p['draftVersion'] ?? 1), []);
                $draft = (new AgreementDraftComposer())->compose(
                    (string) ($p['draftId'] ?? 'ci-draft'),
                    (int) ($p['draftVersion'] ?? 1),
                    $session,
                    $snapshot,
                    new CompositionRuleSet('CI-COMPOSITION', 1)
                );
                $_SESSION['draft'] = $draft->jsonSerialize();
                return $_SESSION['draft'];
            });
        })(),
        '/internal/v1/drafts/get' => (function (): array {
            $draft = $_SESSION['draft'] ?? null;
            if (!is_array($draft)) throw new DomainException('DRAFT_NOT_FOUND');
            return $draft;
        })(),
        default => throw new DomainException('NOT_FOUND'),
    };
    session_write_close();
    ci_json_response(200, ['schema_version' => '1', 'request_id' => $body['request_id'], 'ok' => true, 'data' => $data]);
} catch (DomainException $error) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $message = $error->getMessage();
    $status = in_array($message, ['INVALID_REQUEST', 'UNKNOWN_ARGUMENT', 'IDEMPOTENCY_KEY_REQUIRED'], true) ? 400
        : ((str_contains($message, 'STALE_') || str_contains($message, 'IDEMPOTENCY_KEY_REUSED')) ? 409
        : (in_array($message, ['FORBIDDEN', 'PPAM_IDENTITY_NOT_MAPPED'], true) ? 403
        : ($message === 'NOT_FOUND' || $message === 'DRAFT_NOT_FOUND' ? 404 : 422)));
    $code = str_contains($message, 'IDEMPOTENCY_KEY_REUSED') ? 'IDEMPOTENCY_CONFLICT'
        : ($status === 409 ? 'STATE_CONFLICT'
        : ($status === 403 ? 'FORBIDDEN'
        : ($status === 404 ? 'NOT_FOUND' : 'DOMAIN_REJECTED')));
    ci_json_response($status, ['schema_version' => '1', 'request_id' => $body['request_id'] ?? '', 'ok' => false,
        'error' => ['code' => $code, 'message' => $message, 'retryable' => false]]);
} catch (Throwable $error) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    ci_json_response(500, ['schema_version' => '1', 'request_id' => $body['request_id'] ?? '', 'ok' => false,
        'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Application operation failed', 'retryable' => false]]);
}

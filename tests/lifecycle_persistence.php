<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementDraftComposer;
use PPAM\AgreementReadiness;
use PPAM\AssignmentStatus;
use PPAM\Comparator;
use PPAM\CompositionRuleSet;
use PPAM\ContextType;
use PPAM\DisclosureGrant;
use PPAM\DisclosurePurpose;
use PPAM\DisclosureResolver;
use PPAM\DisclosureSnapshot;
use PPAM\Eligibility;
use PPAM\EvidenceState;
use PPAM\FixedNegotiationClock;
use PPAM\MatchingEngine;
use PPAM\MatchingInput;
use PPAM\NegotiationEngine;
use PPAM\NegotiationPropertyStatus;
use PPAM\PropertyAssignment;
use PPAM\PropertyDefinition;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;
use PPAM\SqliteDisclosureGrantRepository;
use PPAM\SqliteLifecycleRepository;
use PPAM\SqliteNegotiationDisclosureGuard;

function lifecycleAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$path = tempnam(sys_get_temp_dir(), 'ppam-lifecycle-');
if ($path === false) throw new RuntimeException('Cannot create lifecycle test database.');
try {
    $pdo = new PDO('sqlite:' . $path);
    $disclosures = new SqliteDisclosureGrantRepository($pdo);
    $store = new SqliteLifecycleRepository($pdo);

    $role = new RoleAssignment('role-assignment-1', 'project-1', 'candidate-1', 'role-template-1', 1);
    $requirements = new RequirementProfile('requirements-v1', 1, 'project-1', 'role-template-1', 1, [
        new RequirementProperty(new PropertyDefinition('p-license', 1, 'LICENSE', 'ENUM', 'SINGLE', ['ACTIVE']),
            RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 'ACTIVE']),
        new RequirementProperty(new PropertyDefinition('p-rate', 1, 'HOURLY_RATE', 'DECIMAL'),
            RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], false, true),
        new RequirementProperty(new PropertyDefinition('p-hours', 1, 'WEEKLY_HOURS', 'INTEGER'),
            RequirementLevel::CONTRACTUAL, Comparator::MIN, ['min' => 10], false, true),
    ]);
    $profile = new PPAM\ProfileSnapshot('candidate-profile-v1', 1, ContextType::PARTICIPANT, 'candidate-1', 'candidate-1', [
        new PropertyAssignment('assignment-license', 1, 'candidate-1', 'p-license', 1, 'ACTIVE',
            ContextType::PARTICIPANT, 'candidate-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, 'candidate-1', '2026-01-01T00:00:00Z'),
        new PropertyAssignment('assignment-rate', 1, 'candidate-1', 'p-rate', 1, 40,
            ContextType::PARTICIPANT, 'candidate-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, 'candidate-1', '2026-01-01T00:00:00Z'),
        new PropertyAssignment('assignment-hours', 1, 'candidate-1', 'p-hours', 1, 20,
            ContextType::PARTICIPANT, 'candidate-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, 'candidate-1', '2026-01-01T00:00:00Z'),
    ]);
    $disclosures->appendRevision(new DisclosureGrant(
        'lifecycle-grant-1', 1, 'candidate-1', 'project-1', null,
        ['p-license', 'p-rate', 'p-hours'],
        [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
        '2026-01-01T00:00:00Z', null, 'candidate-1',
    ), '2026-12-28T08:00:00Z');
    $store->saveRoleAssignment($role);
    $store->saveRequirementProfile($requirements);
    $store->saveProfileSnapshot($profile);

    // Simulate the first PHP service restart: reload source records before matching.
    unset($store, $disclosures, $pdo);
    $pdo = new PDO('sqlite:' . $path);
    $disclosures = new SqliteDisclosureGrantRepository($pdo);
    $store = new SqliteLifecycleRepository($pdo);
    $role = $store->loadRoleAssignment('role-assignment-1');
    $requirements = $store->loadRequirementProfile('requirements-v1', 1);
    $profile = $store->loadProfileSnapshot('candidate-profile-v1', 1);
    $propertyIds = array_map(static fn(RequirementProperty $p): string => $p->definition->propertyId, $requirements->properties);
    $createdAt = '2026-12-28T09:00:00Z';
    $evaluationInstant = '2026-12-28T08:59:00Z';
    $resolved = (new DisclosureResolver($disclosures))->resolve(
        $role, [$profile], $propertyIds, $evaluationInstant, $createdAt
    );
    $matching = (new MatchingEngine())->match(new MatchingInput(
        'lifecycle-matching-run-1', $createdAt, $evaluationInstant, $requirements, $role,
        $resolved['projection'], $resolved['disclosureSnapshot'], [],
    ));
    lifecycleAssert($matching->eligibility === Eligibility::ELIGIBLE, 'Persisted profile values must produce an ELIGIBLE matching result.');
    $rateResult = array_values(array_filter($matching->properties, static fn($p): bool => $p->propertyId === 'p-rate'))[0];
    lifecycleAssert($rateResult->outcome->value === 'NEGOTIABLE', 'Out-of-range contractual rate must remain negotiable.');
    $store->saveMatchingRun($matching);

    // Simulate another restart before negotiation. Rehydrate the MatchingRun and
    // use the same PDO for the disclosure guard and transactional session insert.
    unset($store, $disclosures, $pdo);
    $pdo = new PDO('sqlite:' . $path);
    $disclosures = new SqliteDisclosureGrantRepository($pdo);
    $store = new SqliteLifecycleRepository($pdo);
    $role = $store->loadRoleAssignment('role-assignment-1');
    $requirements = $store->loadRequirementProfile('requirements-v1', 1);
    $matching = $store->loadMatchingRun('lifecycle-matching-run-1');
    $guard = new SqliteNegotiationDisclosureGuard($disclosures);
    $engine = new NegotiationEngine(
        new FixedNegotiationClock(new DateTimeImmutable('2026-12-28T09:30:00Z')),
        $guard,
    );
    $session = $store->startAndPersistSession(
        $engine, 'lifecycle-session-1', 'project-owner', $role, $requirements, $matching,
    );
    lifecycleAssert($session->sessionId === 'lifecycle-session-1', 'Negotiation session must be created and persisted atomically with consent revalidation.');

    // Simulate a service restart after session creation. Continue only from the
    // rehydrated authoritative session snapshot and append each command under CAS.
    unset($store, $disclosures, $pdo);
    $pdo = new PDO('sqlite:' . $path);
    $disclosures = new SqliteDisclosureGrantRepository($pdo);
    $store = new SqliteLifecycleRepository($pdo);
    $session = $store->loadNegotiationSession('lifecycle-session-1');
    $engine = new NegotiationEngine(
        new FixedNegotiationClock(new DateTimeImmutable('2026-12-28T09:30:00Z')),
        new SqliteNegotiationDisclosureGuard($disclosures),
    );

    $next = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-propose-1');
    $session = $store->appendNegotiationSession($next, 0);
    $next = $engine->accept($session, 'p-rate', 1, 'project-owner', 'project-owner', 1, 'rate-accept-1');
    $session = $store->appendNegotiationSession($next, 1);
    $next = $engine->propose($session, 'p-hours', 20, 'project-owner', 'project-owner', 0, 'hours-propose-1');
    $session = $store->appendNegotiationSession($next, 2);
    $next = $engine->accept($session, 'p-hours', 1, 'candidate-1', 'candidate-1', 1, 'hours-accept-1');
    $session = $store->appendNegotiationSession($next, 3);
    $next = $engine->complete($session, 'project-owner', 'project-owner', 4, 'session-complete-1');
    $session = $store->appendNegotiationSession($next, 4);
    lifecycleAssert($session->replay()->properties['p-rate']->status === NegotiationPropertyStatus::AGREED, 'Negotiated rate must survive repository replay.');
    lifecycleAssert($session->replay()->sessionStatus->value === 'COMPLETE', 'Session must complete after all contractual terms are agreed.');

    $draft = (new AgreementDraftComposer())->compose(
        'lifecycle-draft-1', 1, $session,
        new PPAM\DraftInclusionSnapshot('lifecycle-inclusion-1', $session->sessionId, 1, []),
        new CompositionRuleSet('lifecycle-composition', 1),
    );
    $store->saveDraft($draft);

    // Final restart: the draft is read back as its exact immutable JSON artifact.
    unset($store, $disclosures, $pdo);
    $pdo = new PDO('sqlite:' . $path);
    $store = new SqliteLifecycleRepository($pdo);
    $persistedDraft = $store->loadDraft('lifecycle-draft-1', 1);
    lifecycleAssert($persistedDraft['status'] === 'COMPLETE', 'Complete draft must survive a PHP service restart.');
    lifecycleAssert(count($persistedDraft['terms']) === 2, 'Persisted draft must contain both contractual terms.');
    lifecycleAssert(count($persistedDraft['qualifications']) === 1, 'Persisted draft must retain the mandatory qualification separately.');

    echo "PASS PPAM durable lifecycle: profile → matching → negotiation → draft across SQLite/PDO restarts\n";
    echo "PASS atomic disclosure revalidation/session creation, append-only events, optimistic revisions and draft read-back\n";
} finally {
    unset($store, $disclosures, $pdo);
    @unlink($path);
}

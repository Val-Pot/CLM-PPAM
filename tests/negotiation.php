<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementReadiness;
use PPAM\Comparator;
use PPAM\DomainException;
use PPAM\Eligibility;
use PPAM\FixedNegotiationClock;
use PPAM\MatchingResult;
use PPAM\NegotiationAction;
use PPAM\NegotiationAuthorityGrant;
use PPAM\NegotiationEngine;
use PPAM\NegotiationDisclosureGuard;
use PPAM\NegotiationPropertyStatus;
use PPAM\NegotiationSessionStatus;
use PPAM\PropertyDefinition;
use PPAM\PropertyMatchResult;
use PPAM\PropertyOutcome;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;

final class TestNegotiationDisclosureGuard implements NegotiationDisclosureGuard
{
    public function assertCanStart(PPAM\MatchingResult $matchingResult, PPAM\RoleAssignment $roleAssignment, PPAM\RequirementProfile $requirements, DateTimeImmutable $at): void {}
}

function negotiationFixture(Eligibility $eligibility = Eligibility::ELIGIBLE, bool $contractualEvidenceRequired = false, PPAM\EvidenceState $contractualEvidenceState = PPAM\EvidenceState::NOT_REQUIRED): array
{
    $mandatory = new PropertyDefinition('p-experience', 1, 'EXPERIENCE_YEARS', 'INTEGER');
    $rate = new PropertyDefinition('p-rate', 1, 'HOURLY_RATE', 'DECIMAL');
    $hours = new PropertyDefinition('p-hours', 1, 'WEEKLY_HOURS', 'INTEGER');
    $requirements = new RequirementProfile('req-negotiation-v1', 1, 'project-demo', 'role-engineer', 1, [
        new RequirementProperty($mandatory, RequirementLevel::MANDATORY, Comparator::MIN, ['min' => 3]),
        new RequirementProperty($rate, RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], $contractualEvidenceRequired, true),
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
    $role = new RoleAssignment('role-assignment-candidate-1', 'project-demo', 'candidate-1', 'role-engineer', 1);
    $properties = [
        new PropertyMatchResult('p-experience', 'EXPERIENCE_YEARS', 1, RequirementLevel::MANDATORY, PropertyOutcome::MATCH, 5, 'DECLARED', PPAM\EvidenceState::NOT_REQUIRED, null, null, null, [], 'Satisfied.', [], null),
        new PropertyMatchResult('p-rate', 'HOURLY_RATE', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE, 40, 'DECLARED', $contractualEvidenceState, null, null, 'READY', [], 'Negotiable.', [], null),
        new PropertyMatchResult('p-hours', 'WEEKLY_HOURS', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE, 20, 'DECLARED', PPAM\EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Negotiable.', [], null),
    ];
    $matching = new MatchingResult(
        'matching-run-1', '2026-12-27T09:00:00Z', '2026-12-27T08:59:00Z', str_repeat('a', 64), 'P1.1',
        $eligibility, AgreementReadiness::READY, $properties, [], [
            'requirementProfile' => ['id' => $requirements->profileId, 'version' => $requirements->version],
            'requirementProfileHash' => $requirementHash,
            'participantId' => $role->participantId,
            'roleAssignmentId' => $role->roleAssignmentId,
            'profileSnapshots' => ['PARTICIPANT' => ['id' => 'profile-candidate-1', 'version' => 2]],
            'disclosureSnapshotId' => 'disclosure-v2',
            'disclosureGrantRevisions' => [['id' => 'grant-1', 'revision' => 3]],
        ]
    );
    return [$role, $requirements, $matching];
}

function negotiationAssert(bool $condition, string $message = 'Assertion failed.'): void
{
    if (!$condition) throw new RuntimeException($message);
}

function negotiationThrows(callable $callback, string $messagePart): void
{
    try {
        $callback();
    } catch (Throwable $error) {
        if (str_contains($error->getMessage(), $messagePart)) return;
        throw new RuntimeException("Expected error containing '{$messagePart}', got: " . $error->getMessage());
    }
    throw new RuntimeException("Expected exception containing '{$messagePart}'.");
}

function newNegotiation(
    Eligibility $eligibility = Eligibility::ELIGIBLE,
    array $grants = [],
    ?PPAM\NegotiationSession $prior = null,
    string $sessionId = 'session-1',
    bool $contractualEvidenceRequired = false,
    PPAM\EvidenceState $contractualEvidenceState = PPAM\EvidenceState::NOT_REQUIRED,
): array
{
    [$role, $requirements, $matching] = negotiationFixture($eligibility, $contractualEvidenceRequired, $contractualEvidenceState);
    $clock = new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z'));
    $engine = new NegotiationEngine($clock, new TestNegotiationDisclosureGuard());
    $session = $engine->startSession($sessionId, 'project-principal', $role, $requirements, $matching, $grants, $prior);
    return [$engine, $session, $clock];
}

$tests = [];
$tests['P3-NEG-001 proposal and exact-revision acceptance'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'proposal-rate-1');
    $state = $session->replay()->properties['p-rate'];
    negotiationAssert($state->status === NegotiationPropertyStatus::PROPOSED && $state->activeProposalRevision === 1);
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'accept-rate-1');
    $state = $session->replay()->properties['p-rate'];
    negotiationAssert($state->status === NegotiationPropertyStatus::AGREED && $state->agreedValue === 30 && $state->agreedProposalRevision === 1);
};
$tests['P3-NEG-002 counterproposal supersedes but preserves original offer'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'proposal-1');
    $session = $engine->counterPropose($session, 'p-rate', 32, 'project-principal', 'project-principal', 1, 'counter-1');
    negotiationAssert($session->events[0]->value === 30 && $session->events[1]->value === 32);
    $session = $engine->accept($session, 'p-rate', 2, 'candidate-1', 'candidate-1', 2, 'accept-counter-1');
    $state = $session->replay()->properties['p-rate'];
    negotiationAssert($state->status === NegotiationPropertyStatus::AGREED && $state->agreedValue === 32 && $state->agreedProposalRevision === 2);
};
$tests['P3-NEG-003 stale proposal revision cannot be accepted'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'proposal-1');
    negotiationThrows(fn() => $engine->accept($session, 'p-rate', 2, 'project-principal', 'project-principal', 1, 'accept-stale'), 'STALE_PROPOSAL_REVISION');
};
$tests['P3-NEG-004 rejection requires a reason and affects only its property'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'proposal-1');
    negotiationThrows(fn() => $engine->reject($session, 'p-rate', ' ', 'project-principal', 'project-principal', 1, 'reject-empty'), 'rejection reason');
    $session = $engine->reject($session, 'p-rate', 'Outside approved budget', 'project-principal', 'project-principal', 1, 'reject-rate');
    negotiationAssert($session->replay()->properties['p-rate']->status === NegotiationPropertyStatus::REJECTED);
    negotiationAssert($session->replay()->properties['p-hours']->status === NegotiationPropertyStatus::NOT_STARTED);
};
$tests['P3-NEG-005 only the active offer owner may withdraw'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'proposal-1');
    negotiationThrows(fn() => $engine->withdraw($session, 'p-rate', 'project-principal', 'project-principal', 1, 'wrong-withdraw'), 'Only the principal');
    $session = $engine->withdraw($session, 'p-rate', 'candidate-1', 'candidate-1', 1, 'withdraw-own');
    negotiationAssert($session->replay()->properties['p-rate']->status === NegotiationPropertyStatus::WITHDRAWN);
};
$tests['P3-NEG-006 contractual properties are independent and partial agreement is visible'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-offer');
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'rate-accept');
    negotiationAssert($session->replay()->properties['p-hours']->status === NegotiationPropertyStatus::NOT_STARTED);
    negotiationThrows(fn() => $engine->complete($session, 'project-principal', 'project-principal', 2, 'complete-partial'), 'contractual property');
};
$tests['P3-NEG-007 unauthorized actors cannot act for a principal'] = static function (): void {
    [$engine, $session] = newNegotiation();
    negotiationThrows(fn() => $engine->propose($session, 'p-rate', 30, 'intruder', 'project-principal', 0, 'intruder-offer'), 'no valid authority');
};
$tests['P3-NEG-008 representative requires a pinned, scoped, valid authority grant'] = static function (): void {
    $grant = new NegotiationAuthorityGrant('agent-1', 'project-principal', 'authority-doc-17', [NegotiationAction::PROPOSE], ['p-rate'], '2026-12-27T09:00:00Z', '2026-12-27T11:00:00Z');
    [$engine, $session] = newNegotiation(Eligibility::ELIGIBLE, [$grant]);
    $session = $engine->propose($session, 'p-rate', 30, 'agent-1', 'project-principal', 0, 'agent-offer');
    negotiationAssert($session->events[0]->authorityReference === 'authority-doc-17');
    negotiationThrows(fn() => $engine->propose($session, 'p-hours', 20, 'agent-1', 'project-principal', 0, 'agent-out-of-scope'), 'no valid authority');
};
$tests['P3-NEG-009 idempotent retry does not append a duplicate event'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'same-key');
    $retried = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'same-key');
    negotiationAssert(count($retried->events) === 1 && $retried->events[0]->eventId === $session->events[0]->eventId);
    negotiationThrows(fn() => $engine->propose($session, 'p-rate', 31, 'candidate-1', 'candidate-1', 0, 'same-key'), 'IDEMPOTENCY_KEY_REUSED');
};
$tests['P3-NEG-010 concurrent commands with the same expected revision conflict'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $updated = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'first-command');
    negotiationThrows(fn() => $engine->propose($updated, 'p-rate', 31, 'candidate-1', 'candidate-1', 0, 'concurrent-command'), 'STALE_PROPERTY_REVISION');
};
$tests['P3-NEG-011 non-contractual properties cannot be negotiated'] = static function (): void {
    [$engine, $session] = newNegotiation();
    negotiationThrows(fn() => $engine->propose($session, 'p-experience', 6, 'candidate-1', 'candidate-1', 0, 'mandatory-offer'), 'Only CONTRACTUAL');
};
$tests['P3-NEG-012 values must satisfy the pinned definition and requirement'] = static function (): void {
    [$engine, $session] = newNegotiation();
    negotiationThrows(fn() => $engine->propose($session, 'p-rate', 40, 'candidate-1', 'candidate-1', 0, 'out-of-range'), 'does not satisfy');
};
$tests['P3-NEG-013 session completion requires all contractual terms and ELIGIBLE matching'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-offer');
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'rate-accept');
    $session = $engine->propose($session, 'p-hours', 20, 'project-principal', 'project-principal', 0, 'hours-offer');
    $session = $engine->accept($session, 'p-hours', 1, 'candidate-1', 'candidate-1', 1, 'hours-accept');
    $session = $engine->complete($session, 'project-principal', 'project-principal', 4, 'complete-all');
    negotiationAssert($session->replay()->sessionStatus === NegotiationSessionStatus::COMPLETE);
    negotiationThrows(fn() => $engine->close($session, 'Already complete', 'project-principal', 'project-principal', 5, 'close-complete'), 'not OPEN');

    [$pendingEngine, $pendingSession] = newNegotiation(Eligibility::PENDING, [], null, 'session-pending');
    $pendingSession = $pendingEngine->propose($pendingSession, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'pending-rate');
    $pendingSession = $pendingEngine->accept($pendingSession, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'pending-rate-accept');
    $pendingSession = $pendingEngine->propose($pendingSession, 'p-hours', 20, 'project-principal', 'project-principal', 0, 'pending-hours');
    $pendingSession = $pendingEngine->accept($pendingSession, 'p-hours', 1, 'candidate-1', 'candidate-1', 1, 'pending-hours-accept');
    negotiationThrows(fn() => $pendingEngine->complete($pendingSession, 'project-principal', 'project-principal', 4, 'pending-complete'), 'mandatory qualifications');
};
$tests['P3-NEG-013A session start warns when pinned contractual evidence is not VERIFIED'] = static function (): void {
    [, $session] = newNegotiation(Eligibility::ELIGIBLE, [], null, 'session-start-evidence-warning', true, PPAM\EvidenceState::PENDING_REVIEW);
    $warnings = $session->startupWarnings();
    negotiationAssert(count($warnings) === 1);
    negotiationAssert($warnings[0]['code'] === 'REQUIRED_CONTRACTUAL_EVIDENCE_NOT_VERIFIED');
    negotiationAssert($warnings[0]['propertyId'] === 'p-rate');
    negotiationAssert($warnings[0]['evidenceState'] === PPAM\EvidenceState::PENDING_REVIEW->value);
};

$tests['P3-NEG-013B completion rejects unverified contractual evidence and leaves session OPEN'] = static function (): void {
    [$engine, $session] = newNegotiation(Eligibility::ELIGIBLE, [], null, 'session-contractual-evidence', true, PPAM\EvidenceState::PENDING_REVIEW);
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'evidence-rate-offer');
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'evidence-rate-accept');
    $session = $engine->propose($session, 'p-hours', 20, 'project-principal', 'project-principal', 0, 'evidence-hours-offer');
    $session = $engine->accept($session, 'p-hours', 1, 'candidate-1', 'candidate-1', 1, 'evidence-hours-accept');
    negotiationThrows(fn() => $engine->complete($session, 'project-principal', 'project-principal', 4, 'evidence-complete'), 'required contractual evidence is not VERIFIED');
    negotiationAssert($session->replay()->sessionStatus === NegotiationSessionStatus::OPEN);
    negotiationAssert(count($session->events) === 4);
};

$tests['P3-NEG-013C completion succeeds when required contractual evidence is VERIFIED'] = static function (): void {
    [$engine, $session] = newNegotiation(Eligibility::ELIGIBLE, [], null, 'session-verified-contractual-evidence', true, PPAM\EvidenceState::VERIFIED);
    negotiationAssert($session->startupWarnings() === []);
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'verified-rate-offer');
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'verified-rate-accept');
    $session = $engine->propose($session, 'p-hours', 20, 'project-principal', 'project-principal', 0, 'verified-hours-offer');
    $session = $engine->accept($session, 'p-hours', 1, 'candidate-1', 'candidate-1', 1, 'verified-hours-accept');
    $session = $engine->complete($session, 'project-principal', 'project-principal', 4, 'verified-evidence-complete');
    negotiationAssert($session->replay()->sessionStatus === NegotiationSessionStatus::COMPLETE);
};

$tests['P3-NEG-014 a new session pins its own matching context and does not mutate the old session'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $hash = $session->contextSnapshotHash();
    $session2 = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'old-session-offer');
    negotiationAssert($session->matchingRunId === 'matching-run-1' && $session->events === []);
    negotiationAssert($session2->contextSnapshotHash() === $hash && count($session2->events) === 1);
};
$tests['P3-NEG-015 prior agreed terms are not carried into a new session'] = static function (): void {
    [$engine, $prior] = newNegotiation();
    $prior = $engine->propose($prior, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'prior-offer');
    $prior = $engine->accept($prior, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'prior-accept');
    [$newEngine, $newSession] = newNegotiation(Eligibility::ELIGIBLE, [], $prior, 'session-2');
    negotiationAssert($newSession->events === [] && $newSession->replay()->properties['p-rate']->status === NegotiationPropertyStatus::NOT_STARTED);
    $newSession = $newEngine->reproposePriorTerm($newSession, $prior, 'p-rate', 'candidate-1', 'candidate-1', 0, 'fresh-offer');
    $state = $newSession->replay()->properties['p-rate'];
    negotiationAssert($state->status === NegotiationPropertyStatus::PROPOSED && $state->agreedValue === null && $state->activeValue === 30);
    $newSession = $newEngine->accept($newSession, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'fresh-accept');
    negotiationAssert($newSession->replay()->properties['p-rate']->status === NegotiationPropertyStatus::AGREED);
};
$tests['P3-NEG-016 only the original proposer may re-propose a prior agreed term'] = static function (): void {
    [$engine, $prior] = newNegotiation();
    $prior = $engine->propose($prior, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'prior-offer');
    $prior = $engine->accept($prior, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'prior-accept');
    [$newEngine, $newSession] = newNegotiation(Eligibility::ELIGIBLE, [], $prior, 'session-2');
    negotiationThrows(fn() => $newEngine->reproposePriorTerm($newSession, $prior, 'p-rate', 'project-principal', 'project-principal', 0, 'wrong-reproposer'), 'original proposer');
};
$tests['P3-NEG-017 replay deterministically reconstructs property and session state'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'proposal');
    $session = $engine->counterPropose($session, 'p-rate', 32, 'project-principal', 'project-principal', 1, 'counter');
    $session = $engine->accept($session, 'p-rate', 2, 'candidate-1', 'candidate-1', 2, 'accept');
    $one = $session->replay();
    $two = PPAM\NegotiationProjector::replay($session);
    negotiationAssert(PPAM\CanonicalJson::hash($one) === PPAM\CanonicalJson::hash($two));
    negotiationAssert($one->sessionRevision === 3 && $one->properties['p-rate']->status === NegotiationPropertyStatus::AGREED);
};
$tests['P3-NEG-018 cancellation and closure preserve an explicit non-complete outcome'] = static function (): void {
    [$engine, $session] = newNegotiation();
    $session = $engine->cancel($session, 'Candidate withdrew from process', 'candidate-1', 'candidate-1', 0, 'cancel-session');
    negotiationAssert($session->replay()->sessionStatus === NegotiationSessionStatus::CANCELLED);
    [$engine2, $session2] = newNegotiation(Eligibility::ELIGIBLE, [], null, 'session-close');
    $session2 = $engine2->close($session2, 'Negotiation window expired', 'project-principal', 'project-principal', 0, 'close-session');
    negotiationAssert($session2->replay()->sessionStatus === NegotiationSessionStatus::CLOSED);
};


$tests['P3-NEG-019 prior-term continuation cannot cross project principal or role assignment context'] = static function (): void {
    [$engine, $prior] = newNegotiation();
    [$role, $requirements, $matching] = negotiationFixture();
    $newEngine = new NegotiationEngine(new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z')), new TestNegotiationDisclosureGuard());
    negotiationThrows(
        fn() => $newEngine->startSession('session-cross-principal', 'different-project-principal', $role, $requirements, $matching, [], $prior),
        'same project, two principal parties, and role assignment context'
    );
};

$tests['P3-NEG-020 legacy context hash exactly matches the pre-rankingRunId canonical contract'] = static function (): void {
    $grant = new NegotiationAuthorityGrant(
        'representative-1',
        'candidate-1',
        'power-of-attorney-2026',
        [NegotiationAction::PROPOSE, NegotiationAction::ACCEPT],
        ['p-rate', 'p-hours'],
        '2026-12-01T00:00:00Z',
        '2027-01-01T00:00:00Z',
    );
    [, $session] = newNegotiation(Eligibility::ELIGIBLE, [$grant]);
    $expected = PPAM\\CanonicalJson::hash([
        'sessionId' => $session->sessionId,
        'projectId' => $session->projectId,
        'roleAssignmentId' => $session->roleAssignmentId,
        'projectPrincipalId' => $session->projectPrincipalId,
        'candidatePrincipalId' => $session->candidatePrincipalId,
        'matchingRunId' => $session->matchingRunId,
        'matchingCreatedAt' => $session->matchingCreatedAt,
        'evaluationInstant' => $session->evaluationInstant,
        'matchingInputSnapshotHash' => $session->matchingInputSnapshotHash,
        'requirementProfileId' => $session->requirementProfileId,
        'requirementProfileVersion' => $session->requirementProfileVersion,
        'requirementProfileHash' => $session->requirementProfileHash,
        'roleTemplateId' => $session->roleTemplateId,
        'roleTemplateVersion' => $session->roleTemplateVersion,
        'profileSnapshotRefs' => $session->profileSnapshotRefs,
        'disclosureSnapshotId' => $session->disclosureSnapshotId,
        'disclosureGrantRevisions' => $session->disclosureGrantRevisions,
        'authorityGrants' => $session->authorityGrants,
    ]);
    negotiationAssert($session->legacyContextSnapshotHash() === $expected,
        'Legacy hash must match the exact pre-rankingRunId CanonicalJson hash, including authority grant objects.');
    $changed = new PPAM\\NegotiationSession(
        $session->sessionId, $session->projectId, $session->roleAssignmentId,
        $session->projectPrincipalId, $session->candidatePrincipalId,
        $session->matchingRunId, $session->matchingCreatedAt, $session->evaluationInstant,
        $session->matchingInputSnapshotHash, $session->requirementProfileId,
        $session->requirementProfileVersion, $session->requirementProfileHash,
        $session->roleTemplateId, $session->roleTemplateVersion,
        $session->profileSnapshotRefs, $session->disclosureSnapshotId,
        $session->disclosureGrantRevisions, $session->requirements,
        $session->matchingResult, $session->roleAssignment, $session->authorityGrants,
        $session->priorSessionId, [], 'ranking-run-new',
    );
    negotiationAssert($changed->legacyContextSnapshotHash() === $expected,
        'Legacy hash excludes only the subsequently introduced rankingRunId.');
};

$passed = 0;
$failed = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        $passed++;
        echo "PASS {$name}\n";
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDERR, "FAIL {$name}\n  " . get_class($error) . ': ' . $error->getMessage() . "\n");
    }
}
echo "\nP3 result: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementDraftComposer;
use PPAM\AgreementDraftStatus;
use PPAM\AgreementReadiness;
use PPAM\Comparator;
use PPAM\CompositionRuleSet;
use PPAM\DraftInclusionAction;
use PPAM\DraftInclusionDecision;
use PPAM\DraftInclusionSnapshot;
use PPAM\DomainException;
use PPAM\Eligibility;
use PPAM\EvidenceState;
use PPAM\FixedNegotiationClock;
use PPAM\MatchingResult;
use PPAM\NegotiationAction;
use PPAM\NegotiationAuthorityGrant;
use PPAM\NegotiationEngine;
use PPAM\NegotiationDisclosureGuard;
use PPAM\NegotiationEvent;
use PPAM\NegotiationSession;
use PPAM\NegotiationPropertyStatus;
use PPAM\PropertyDefinition;
use PPAM\PropertyMatchResult;
use PPAM\PropertyOutcome;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;

final class TestComposerNegotiationDisclosureGuard implements NegotiationDisclosureGuard
{
    public function assertCanStart(PPAM\MatchingResult $matchingResult, PPAM\RoleAssignment $roleAssignment, PPAM\RequirementProfile $requirements, DateTimeImmutable $at): void {}
}

function composerAssert(bool $condition, string $message = 'Assertion failed.'): void
{
    if (!$condition) throw new RuntimeException($message);
}

function composerThrows(callable $callback, string $messagePart): void
{
    try { $callback(); }
    catch (Throwable $error) {
        if (str_contains($error->getMessage(), $messagePart)) return;
        throw new RuntimeException("Expected '{$messagePart}', got: " . $error->getMessage());
    }
    throw new RuntimeException("Expected exception containing '{$messagePart}'.");
}

function composerFixture(
    string $mandatoryOutcome = 'MATCH',
    EvidenceState $evidenceState = EvidenceState::NOT_REQUIRED,
    bool $evidenceRequired = false,
    bool $includePreferred = false,
    bool $withSource = true,
): array {
    $license = new PropertyDefinition('p-license', 1, 'LICENSE', 'ENUM', 'SINGLE', ['ACTIVE']);
    $rate = new PropertyDefinition('p-rate', 1, 'HOURLY_RATE', 'DECIMAL');
    $hours = new PropertyDefinition('p-hours', 1, 'WEEKLY_HOURS', 'INTEGER');
    $properties = [
        new RequirementProperty($license, RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 'ACTIVE'], $evidenceRequired),
        new RequirementProperty($rate, RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], false, true),
        new RequirementProperty($hours, RequirementLevel::CONTRACTUAL, Comparator::MIN, ['min' => 10], false, true),
    ];
    if ($includePreferred) {
        $preferred = new PropertyDefinition('p-language', 1, 'LANGUAGE', 'ENUM', 'SINGLE', ['EN', 'FR']);
        $properties[] = new RequirementProperty($preferred, RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'EN']);
    }
    $requirements = new RequirementProfile('req-v1', 1, 'project-1', 'role-1', 1, $properties);
    $sorted = $properties;
    usort($sorted, static fn(RequirementProperty $a, RequirementProperty $b): int => $a->definition->propertyId <=> $b->definition->propertyId);
    $requirementHash = PPAM\CanonicalJson::hash([
        'profileId' => $requirements->profileId, 'version' => $requirements->version,
        'projectId' => $requirements->projectId, 'roleTemplateId' => $requirements->roleTemplateId,
        'roleTemplateVersion' => $requirements->roleTemplateVersion, 'properties' => $sorted,
    ]);
    $role = new RoleAssignment('role-assignment-1', 'project-1', 'candidate-1', 'role-1', 1);
    $licenseOutcome = match ($mandatoryOutcome) {
        'MATCH' => PropertyOutcome::MATCH,
        'MISMATCH' => PropertyOutcome::MISMATCH,
        'UNVERIFIED' => PropertyOutcome::UNVERIFIED,
        'EVIDENCE_REJECTED' => PropertyOutcome::EVIDENCE_REJECTED,
        default => throw new RuntimeException('Unsupported fixture outcome.'),
    };
    $licenseEvidence = $evidenceState === EvidenceState::NOT_REQUIRED ? null : [
        'evidenceId' => 'evidence-license-1', 'revision' => 2, 'assignmentId' => 'assignment-license-1',
        'assignmentRevision' => 1, 'state' => $evidenceState->value, 'immutableReference' => 'evidence://immutable/1',
        'contentHash' => str_repeat('b', 64), 'submittedBy' => 'candidate-1', 'submittedAt' => '2026-12-27T08:00:00Z',
        'reviewedBy' => $evidenceState === EvidenceState::VERIFIED || $evidenceState === EvidenceState::REJECTED ? 'reviewer-1' : null,
        'decisionAt' => $evidenceState === EvidenceState::VERIFIED || $evidenceState === EvidenceState::REJECTED ? '2026-12-27T08:30:00Z' : null,
        'reason' => $evidenceState === EvidenceState::REJECTED ? 'Document is invalid.' : null,
        'verificationRuleVersion' => 'VERIFY-1',
    ];
    $source = $withSource ? [
        'assignmentId' => 'assignment-license-1', 'assignmentRevision' => 1,
        'context' => 'PARTICIPANT', 'contextId' => 'candidate-1',
        'sourceType' => 'PARTICIPANT_DECLARATION', 'sourceReference' => 'profile://candidate/1',
        'declaredBy' => 'candidate-1', 'declaredAt' => '2026-12-26T12:00:00Z',
    ] : [];
    $matchingProperties = [
        new PropertyMatchResult('p-license', 'LICENSE', 1, RequirementLevel::MANDATORY, $licenseOutcome,
            $mandatoryOutcome === 'MISMATCH' ? 'EXPIRED' : 'ACTIVE', 'DECLARED', $evidenceState, null,
            $mandatoryOutcome === 'MISMATCH' ? 'FAIL' : ($mandatoryOutcome === 'MATCH' ? null : 'PENDING'), null,
            $mandatoryOutcome === 'MATCH' ? [] : [$mandatoryOutcome], 'Mandatory license assessment.', $source, $licenseEvidence),
        new PropertyMatchResult('p-rate', 'HOURLY_RATE', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE,
            40, 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Negotiable rate.', [], null),
        new PropertyMatchResult('p-hours', 'WEEKLY_HOURS', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE,
            20, 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Negotiable hours.', [], null),
    ];
    if ($includePreferred) {
        $matchingProperties[] = new PropertyMatchResult('p-language', 'LANGUAGE', 1, RequirementLevel::PREFERRED,
            PropertyOutcome::MATCH, 'EN', 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, null, [], 'Preferred language.', [], null);
    }
    $eligibility = match ($mandatoryOutcome) {
        'MATCH' => Eligibility::ELIGIBLE,
        'MISMATCH' => Eligibility::INELIGIBLE,
        default => Eligibility::PENDING,
    };
    $matching = new MatchingResult('matching-run-1', '2026-12-27T09:00:00Z', '2026-12-27T08:59:00Z',
        str_repeat('a', 64), 'P1.1', $eligibility, $eligibility === Eligibility::ELIGIBLE ? AgreementReadiness::READY : AgreementReadiness::PENDING,
        $matchingProperties, [], [
            'requirementProfile' => ['id' => $requirements->profileId, 'version' => $requirements->version],
            'requirementProfileHash' => $requirementHash, 'participantId' => $role->participantId,
            'roleAssignmentId' => $role->roleAssignmentId, 'profileSnapshots' => ['PARTICIPANT' => ['id' => 'profile-1', 'version' => 1]],
            'disclosureSnapshotId' => 'disclosure-1', 'disclosureGrantRevisions' => [['id' => 'grant-1', 'revision' => 1]],
        ]);
    return [$role, $requirements, $matching];
}

function composerNewSession(array $fixture): array
{
    [$role, $requirements, $matching] = $fixture;
    $engine = new NegotiationEngine(new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z')), new TestComposerNegotiationDisclosureGuard());
    $session = $engine->startSession('session-1', 'project-principal', $role, $requirements, $matching);
    return [$engine, $session];
}

function composerAgreeAll(NegotiationEngine $engine, NegotiationSession $session): NegotiationSession
{
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-propose');
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'rate-accept');
    $session = $engine->propose($session, 'p-hours', 20, 'project-principal', 'project-principal', 0, 'hours-propose');
    $session = $engine->accept($session, 'p-hours', 1, 'candidate-1', 'candidate-1', 1, 'hours-accept');
    return $engine->complete($session, 'project-principal', 'project-principal', 4, 'session-complete');
}

function composerSnapshot(string $sessionId = 'session-1', int $revision = 1, array $decisions = []): DraftInclusionSnapshot
{
    return new DraftInclusionSnapshot('inclusion-' . $revision, $sessionId, $revision, $decisions);
}

$composer = new AgreementDraftComposer();
$rules = new CompositionRuleSet('COMPOSITION-1', 1);
$tests = [];

$tests['P4-CMP-001 complete draft contains contractual terms and separate mandatory qualification'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture());
    $session = composerAgreeAll($engine, $session);
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($draft->status === AgreementDraftStatus::COMPLETE);
    composerAssert(count($draft->terms) === 2 && count($draft->qualifications) === 1);
    composerAssert($draft->qualifications[0]->status === 'SATISFIED');
    composerAssert($draft->terms[0]->inclusionPolicy === 'REQUIRED_INCLUDE');
};

$tests['P4-CMP-002 unresolved contractual property keeps draft incomplete'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture());
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-propose');
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'rate-accept');
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert(count($draft->terms) === 1);
    composerAssert(in_array('CONTRACTUAL_TERM_NOT_AGREED', array_map(static fn($i) => $i->code, $draft->unresolved), true));
};

$tests['P4-CMP-003 mandatory evidence pending is qualification-only and unresolved'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture('UNVERIFIED', EvidenceState::PENDING_REVIEW, true));
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert($draft->qualifications[0]->status === 'PENDING');
    composerAssert($draft->qualifications[0]->evidence['evidenceId'] === 'evidence-license-1');
};

$tests['P4-CMP-004 mandatory rejected evidence is not treated as a failed factual claim or satisfied qualification'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture('EVIDENCE_REJECTED', EvidenceState::REJECTED, true));
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert($draft->qualifications[0]->status === 'PENDING');
    composerAssert($draft->qualifications[0]->evidence['reason'] === 'Document is invalid.');
};

$tests['P4-CMP-005 mandatory mismatch with evidence not required is not satisfied'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture('MISMATCH'));
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert($draft->qualifications[0]->status === 'NOT_SATISFIED');
};

$tests['P4-CMP-006 non-contractual inclusion creates a separate supplemental disclosure, not a negotiated term'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture('MATCH', EvidenceState::NOT_REQUIRED, false, true));
    $session = composerAgreeAll($engine, $session);
    $decision = new DraftInclusionDecision('session-1', 'p-language', 1, DraftInclusionAction::INCLUDE, 1,
        'project-principal', 'project-principal', null, '2026-12-27T10:05:00Z', 'Include language preference', 'PROJECT_DRAFT_PREPARER', 1);
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot('session-1', 1, [$decision]), $rules);
    composerAssert($draft->status === AgreementDraftStatus::COMPLETE);
    composerAssert(count($draft->terms) === 2 && count($draft->supplemental) === 1);
    composerAssert($draft->supplemental[0]->propertyId === 'p-language');
    composerAssert($draft->supplemental[0]->requirementLevel === RequirementLevel::PREFERRED);
    composerAssert($draft->unresolved === []);
};

$tests['P4-CMP-007 contractual term cannot be deselected by discretionary inclusion decision'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture());
    $session = composerAgreeAll($engine, $session);
    $decision = new DraftInclusionDecision('session-1', 'p-rate', 1, DraftInclusionAction::EXCLUDE, 1,
        'project-principal', 'project-principal', null, '2026-12-27T10:05:00Z', 'Attempted exclusion', 'PROJECT_DRAFT_PREPARER', 1);
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot('session-1', 1, [$decision]), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert(in_array('CONTRACTUAL_INCLUSION_OVERRIDE_FORBIDDEN', array_map(static fn($i) => $i->code, $draft->validationErrors), true));
};

$tests['P4-CMP-008 proposal without acceptance never enters the draft'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture());
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-propose');
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE && count($draft->terms) === 0);
};

$tests['P4-CMP-009 negotiated value without profile assignment has explicit negotiated-value provenance'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture('MATCH', EvidenceState::NOT_REQUIRED, false, false, false));
    $session = composerAgreeAll($engine, $session);
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($draft->terms[0]->valueOrigin === 'EXPLICIT_NEGOTIATED_VALUE');
};

$tests['P4-CMP-010 repeated composition is deterministic and idempotent'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture());
    $session = composerAgreeAll($engine, $session);
    $one = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    $two = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    composerAssert($one->contentHash === $two->contentHash && PPAM\CanonicalJson::hash($one) === PPAM\CanonicalJson::hash($two));
};

$tests['P4-CMP-011 prior draft remains immutable when a later session snapshot is composed'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture());
    $session = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-propose');
    $old = $composer->compose('draft-1', 1, $session, composerSnapshot(), $rules);
    $oldHash = $old->contentHash;
    $session = $engine->accept($session, 'p-rate', 1, 'project-principal', 'project-principal', 1, 'rate-accept');
    $new = $composer->compose('draft-1', 2, $session, composerSnapshot('session-1', 2), $rules);
    composerAssert($old->contentHash === $oldHash && $old->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert($new->contentHash !== $oldHash && $new->status === AgreementDraftStatus::INCOMPLETE);
};

$tests['P4-CMP-012 mismatched definition version is rejected by the negotiation boundary'] = static function (): void {
    [$role, $requirements, $matching] = composerFixture();
    $badProperties = $matching->properties;
    $bad = $badProperties[0];
    $badProperties[0] = new PropertyMatchResult($bad->propertyId, $bad->propertyCode, 2, $bad->requirementLevel, $bad->outcome,
        $bad->resolvedValue, $bad->valueState, $bad->evidenceState, $bad->claimComparison, $bad->eligibilityImpact, $bad->readinessImpact,
        $bad->reasonCodes, $bad->explanation, $bad->provenance, null);
    $badMatching = new MatchingResult($matching->runId, $matching->createdAt, $matching->evaluationInstant, $matching->inputSnapshotHash,
        $matching->matchingRuleSetVersion, $matching->eligibility, $matching->agreementReadiness, $badProperties, [], $matching->inputRefs);
    $engine = new NegotiationEngine(new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z')), new TestComposerNegotiationDisclosureGuard());
    composerThrows(fn() => $engine->startSession('session-bad', 'project-principal', $role, $requirements, $badMatching), 'exact property definition');
};

$tests['P4-CMP-013 composer output is explicitly non-binding and contains no CLM write instruction'] = static function () use ($composer, $rules): void {
    [$engine, $session] = composerNewSession(composerFixture());
    $session = composerAgreeAll($engine, $session);
    $json = json_encode($composer->compose('draft-1', 1, $session, composerSnapshot(), $rules), JSON_THROW_ON_ERROR);
    composerAssert(str_contains($json, 'Non-binding PPAM draft'));
    composerAssert(!str_contains($json, 'CLM AgreementVersion') && !str_contains($json, 'createAgreement'));
};


$tests['P4-CMP-014 representative inclusion requires exact pinned authority grant'] = static function () use ($composer, $rules): void {
    [$role, $requirements, $matching] = composerFixture('MATCH', EvidenceState::NOT_REQUIRED, false, true);
    $grant = new NegotiationAuthorityGrant('project-assistant', 'project-principal', 'authority-draft-1',
        [NegotiationAction::DRAFT_SCOPE], ['p-language'], '2026-12-27T10:00:00Z', '2026-12-27T11:00:00Z');
    $engine = new NegotiationEngine(new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z')), new TestComposerNegotiationDisclosureGuard());
    $session = $engine->startSession('session-1', 'project-principal', $role, $requirements, $matching, [$grant]);
    $session = composerAgreeAll($engine, $session);
    $decision = new DraftInclusionDecision('session-1', 'p-language', 1, DraftInclusionAction::INCLUDE, 1,
        'project-assistant', 'project-principal', 'authority-draft-1', '2026-12-27T10:05:00Z', 'Include language preference', 'PROJECT_DRAFT_PREPARER', 1);
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot('session-1', 1, [$decision]), $rules);
    composerAssert($draft->status === AgreementDraftStatus::COMPLETE && count($draft->supplemental) === 1);
};

$tests['P4-CMP-015 representative inclusion rejects fabricated authority reference'] = static function () use ($composer, $rules): void {
    [$role, $requirements, $matching] = composerFixture('MATCH', EvidenceState::NOT_REQUIRED, false, true);
    $grant = new NegotiationAuthorityGrant('project-assistant', 'project-principal', 'authority-draft-real',
        [NegotiationAction::DRAFT_SCOPE], ['p-language'], '2026-12-27T10:00:00Z', '2026-12-27T11:00:00Z');
    $engine = new NegotiationEngine(new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z')), new TestComposerNegotiationDisclosureGuard());
    $session = $engine->startSession('session-1', 'project-principal', $role, $requirements, $matching, [$grant]);
    $session = composerAgreeAll($engine, $session);
    $decision = new DraftInclusionDecision('session-1', 'p-language', 1, DraftInclusionAction::INCLUDE, 1,
        'project-assistant', 'project-principal', 'fabricated-reference', '2026-12-27T10:05:00Z', 'Include language preference', 'PROJECT_DRAFT_PREPARER', 1);
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot('session-1', 1, [$decision]), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert(in_array('INCLUSION_AUTHORITY_NOT_VERIFIED', array_map(static fn($i) => $i->code, $draft->validationErrors), true));
};

$tests['P4-CMP-016 representative inclusion rejects expired or out-of-scope authority'] = static function () use ($composer, $rules): void {
    [$role, $requirements, $matching] = composerFixture('MATCH', EvidenceState::NOT_REQUIRED, false, true);
    $grant = new NegotiationAuthorityGrant('project-assistant', 'project-principal', 'authority-wrong-scope',
        [NegotiationAction::DRAFT_SCOPE], ['p-rate'], '2026-12-27T09:00:00Z', '2026-12-27T10:00:00Z');
    $engine = new NegotiationEngine(new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z')), new TestComposerNegotiationDisclosureGuard());
    $session = $engine->startSession('session-1', 'project-principal', $role, $requirements, $matching, [$grant]);
    $session = composerAgreeAll($engine, $session);
    $decision = new DraftInclusionDecision('session-1', 'p-language', 1, DraftInclusionAction::INCLUDE, 1,
        'project-assistant', 'project-principal', 'authority-wrong-scope', '2026-12-27T10:05:00Z', 'Include language preference', 'PROJECT_DRAFT_PREPARER', 1);
    $draft = $composer->compose('draft-1', 1, $session, composerSnapshot('session-1', 1, [$decision]), $rules);
    composerAssert($draft->status === AgreementDraftStatus::INCOMPLETE);
    composerAssert(in_array('INCLUSION_AUTHORITY_NOT_VERIFIED', array_map(static fn($i) => $i->code, $draft->validationErrors), true));
};

$passed = 0;
$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); $passed++; echo "PASS {$name}\n"; }
    catch (Throwable $error) { $failed++; fwrite(STDERR, "FAIL {$name}\n  " . get_class($error) . ': ' . $error->getMessage() . "\n"); }
}
echo "\nP4 result: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

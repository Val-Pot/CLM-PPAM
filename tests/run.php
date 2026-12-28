<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementReadiness;
use PPAM\AssignmentStatus;
use PPAM\Comparator;
use PPAM\ContextType;
use PPAM\DisclosureGrant;
use PPAM\DisclosureProjector;
use PPAM\DisclosurePurpose;
use PPAM\DisclosureSnapshot;
use PPAM\DomainException;
use PPAM\EvidenceRecord;
use PPAM\EvidenceState;
use PPAM\GateConsequence;
use PPAM\MatchingEngine;
use PPAM\ProfileResolver;
use PPAM\ProfileSnapshot;
use PPAM\PropertyAssignment;
use PPAM\PropertyDefinition;
use PPAM\PropertyOutcome;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;
use PPAM\Eligibility;

use PPAM\MissingScoreTreatment;
use PPAM\PropertyScoreRule;
use PPAM\RankingEngine;
use PPAM\RankingProfile;
use PPAM\RankingStatus;

const PROJECT_ID = 'project-agadir-pilot';
const ROLE_TEMPLATE_ID = 'role-backend-developer';
const EVALUATION_INSTANT = '2026-12-20T12:00:00Z';
const CREATED_AT = '2026-12-20T12:00:01Z';

function definitions(): array
{
    return [
        'experience' => new PropertyDefinition('prop-experience', 1, 'EXPERIENCE_YEARS', 'DECIMAL'),
        'availability' => new PropertyDefinition('prop-availability', 1, 'WEEKLY_AVAILABILITY', 'DECIMAL'),
        'rate' => new PropertyDefinition('prop-rate', 1, 'REQUESTED_RATE', 'DECIMAL'),
        'stack' => new PropertyDefinition('prop-stack', 1, 'BACKEND_STACK', 'SET', 'MULTIPLE', ['PHP', 'Python', 'MySQL']),
        'commitments' => new PropertyDefinition('prop-commitments', 1, 'OTHER_COMMITMENTS', 'STRING'),
    ];
}

function requirements(): RequirementProfile
{
    $d = definitions();
    return new RequirementProfile('requirements-backend-v1', 1, PROJECT_ID, ROLE_TEMPLATE_ID, 1, [
        new RequirementProperty($d['experience'], RequirementLevel::MANDATORY, Comparator::MIN, ['min' => 3]),
        new RequirementProperty($d['availability'], RequirementLevel::MANDATORY, Comparator::MIN, ['min' => 20], true),
        new RequirementProperty($d['rate'], RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], false, true),
        new RequirementProperty($d['stack'], RequirementLevel::PREFERRED, Comparator::ANY_OF, ['values' => ['PHP', 'Python']]),
        new RequirementProperty($d['commitments'], RequirementLevel::INFORMATIONAL, Comparator::EXACT, ['value' => 'none']),
    ]);
}

function assignment(string $id, string $participant, PropertyDefinition $d, mixed $value, ContextType $context, string $contextId, int $revision = 1, ?string $until = null): PropertyAssignment
{
    return new PropertyAssignment($id, $revision, $participant, $d->propertyId, $d->version, $value, $context, $contextId, '2026-01-01T00:00:00Z', $until, AssignmentStatus::ACTIVE, 'SELF_DECLARATION', null, $participant, '2026-01-01T00:00:00Z');
}

function candidateFixture(string $candidate): array
{
    $d = definitions();
    $role = new RoleAssignment('role-assignment-' . strtolower($candidate), PROJECT_ID, $candidate, ROLE_TEMPLATE_ID, 1);
    if ($candidate === 'candidate-A') {
        $global = [
            assignment('a-exp', $candidate, $d['experience'], 5, ContextType::PARTICIPANT, $candidate),
            assignment('a-avail-global', $candidate, $d['availability'], 20, ContextType::PARTICIPANT, $candidate),
            assignment('a-rate-global', $candidate, $d['rate'], 28, ContextType::PARTICIPANT, $candidate),
            assignment('a-stack-global', $candidate, $d['stack'], ['PHP'], ContextType::PARTICIPANT, $candidate),
            assignment('a-commitments', $candidate, $d['commitments'], 'none', ContextType::PARTICIPANT, $candidate),
        ];
        $project = [
            assignment('a-avail-project', $candidate, $d['availability'], 30, ContextType::PROJECT, PROJECT_ID),
            assignment('a-rate-project', $candidate, $d['rate'], 30, ContextType::PROJECT, PROJECT_ID),
            assignment('a-stack-project', $candidate, $d['stack'], ['PHP', 'MySQL'], ContextType::PROJECT, PROJECT_ID),
        ];
        $roleValues = [assignment('a-avail-role', $candidate, $d['availability'], 32, ContextType::ROLE, $role->roleAssignmentId)];
        $evidence = [new EvidenceRecord('evidence-a-availability', 1, 'a-avail-role', 1, 'prop-availability', EvidenceState::VERIFIED, 'evidence://candidate-a/availability/v1', str_repeat('a', 64), $candidate, '2026-01-02T00:00:00Z', 'reviewer-1', '2026-01-03T00:00:00Z', 'Hours confirmed', 'availability-check-v1')];
    } else {
        $global = [
            assignment('b-exp', $candidate, $d['experience'], 4, ContextType::PARTICIPANT, $candidate),
            assignment('b-avail-global', $candidate, $d['availability'], 24, ContextType::PARTICIPANT, $candidate),
            assignment('b-rate-global', $candidate, $d['rate'], 38, ContextType::PARTICIPANT, $candidate),
            assignment('b-stack-global', $candidate, $d['stack'], ['Python'], ContextType::PARTICIPANT, $candidate),
            assignment('b-commitments', $candidate, $d['commitments'], 'confidential', ContextType::PARTICIPANT, $candidate),
        ];
        $project = [
            assignment('b-avail-project', $candidate, $d['availability'], 18, ContextType::PROJECT, PROJECT_ID),
            assignment('b-rate-project', $candidate, $d['rate'], 34, ContextType::PROJECT, PROJECT_ID),
            assignment('b-stack-project', $candidate, $d['stack'], ['Python'], ContextType::PROJECT, PROJECT_ID),
        ];
        $roleValues = [];
        $evidence = [new EvidenceRecord('evidence-b-availability', 1, 'b-avail-project', 1, 'prop-availability', EvidenceState::PENDING_REVIEW, 'evidence://candidate-b/availability/v1', str_repeat('b', 64), $candidate, '2026-01-02T00:00:00Z', null, null, null, 'availability-check-v1')];
    }
    $profiles = [
        new ProfileSnapshot('profile-global-' . $candidate, 1, ContextType::PARTICIPANT, $candidate, $candidate, $global),
        new ProfileSnapshot('profile-project-' . $candidate, 1, ContextType::PROJECT, $candidate, PROJECT_ID, $project),
        new ProfileSnapshot('profile-role-' . $candidate, 1, ContextType::ROLE, $candidate, $role->roleAssignmentId, $roleValues),
    ];
    $grant = new DisclosureGrant('grant-' . $candidate, 1, $candidate, PROJECT_ID, null, ['prop-experience', 'prop-availability', 'prop-rate', 'prop-stack'], [DisclosurePurpose::MATCHING], '2026-01-01T00:00:00Z', null, $candidate);
    return ['role' => $role, 'profiles' => $profiles, 'evidence' => $evidence, 'disclosure' => new DisclosureSnapshot('disclosure-' . $candidate . '-v1', [$grant])];
}

function matchingInput(string $candidate, ?array $override = null, string $runId = 'run-1', ?string $createdAt = null, ?string $evaluationInstant = null): PPAM\MatchingInput
{
    $f = $override ?? candidateFixture($candidate);
    $createdAt ??= CREATED_AT;
    $evaluationInstant ??= EVALUATION_INSTANT;
    $req = $f['requirements'] ?? requirements();
    $ids = array_map(static fn(RequirementProperty $p): string => $p->definition->propertyId, $req->properties);
    $projection = (new DisclosureProjector())->project($f['role'], $f['profiles'], $f['disclosure'], $ids, $evaluationInstant, $createdAt);
    $visible = [];
    foreach ($projection->assignments as $a) $visible[$a->assignmentId . ':' . $a->revision] = true;
    $evidence = array_values(array_filter($f['evidence'], static fn(EvidenceRecord $e): bool => isset($visible[$e->assignmentId . ':' . $e->assignmentRevision])));
    return new PPAM\MatchingInput($runId, $createdAt, $evaluationInstant, $req, $f['role'], $projection, $f['disclosure'], $evidence);
}

function rankingResults(array $requiredStackValues = ['PHP', 'Python'], bool $hideCandidateBStack = false): array
{
    $base = requirements();
    $d = definitions();
    $requirementProfile = new RequirementProfile(
        $base->profileId,
        $base->version,
        $base->projectId,
        $base->roleTemplateId,
        $base->roleTemplateVersion,
        [new RequirementProperty($d['stack'], RequirementLevel::PREFERRED, Comparator::ANY_OF, ['values' => $requiredStackValues])]
    );
    $engine = new MatchingEngine();
    $results = [];
    foreach (['candidate-A', 'candidate-B'] as $candidate) {
        $fixture = candidateFixture($candidate);
        $fixture['requirements'] = $requirementProfile;
        if ($hideCandidateBStack && $candidate === 'candidate-B') {
            $grant = $fixture['disclosure']->grants[0];
            $fixture['disclosure'] = new DisclosureSnapshot('hidden-stack-' . $candidate, [
                new DisclosureGrant($grant->grantId, $grant->revision + 1, $grant->participantId, $grant->projectId, $grant->roleAssignmentId, [], $grant->purposes, $grant->validFrom, $grant->validUntil, $grant->grantor)
            ]);
        }
        $results[$candidate] = $engine->match(matchingInput($candidate, $fixture, 'matching-' . $candidate));
    }
    return $results;
}

function rankingResultsWithCommitments(): array
{
    $base = requirements();
    $d = definitions();
    $requirementProfile = new RequirementProfile(
        $base->profileId,
        $base->version,
        $base->projectId,
        $base->roleTemplateId,
        $base->roleTemplateVersion,
        [
            new RequirementProperty($d['stack'], RequirementLevel::PREFERRED, Comparator::ANY_OF, ['values' => ['PHP', 'Python']]),
            new RequirementProperty($d['commitments'], RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'none']),
        ]
    );
    $engine = new MatchingEngine();
    $results = [];
    foreach (['candidate-A', 'candidate-B'] as $candidate) {
        $fixture = candidateFixture($candidate);
        $fixture['requirements'] = $requirementProfile;
        $grant = $fixture['disclosure']->grants[0];
        $fixture['disclosure'] = new DisclosureSnapshot('ranking-commitments-' . $candidate, [
            new DisclosureGrant($grant->grantId, $grant->revision + 1, $grant->participantId, $grant->projectId, null, ['prop-stack', 'prop-commitments'], [DisclosurePurpose::MATCHING], $grant->validFrom, $grant->validUntil, $grant->grantor)
        ]);
        $results[$candidate] = $engine->match(matchingInput($candidate, $fixture, 'ranking-commitments-' . $candidate));
    }
    return $results;
}

$tests = [];
$test = static function (string $name, callable $fn) use (&$tests): void { $tests[$name] = $fn; };
$assert = static function (bool $ok, string $message = 'Assertion failed.'): void { if (!$ok) throw new RuntimeException($message); };
$get = static function ($result, string $code) { foreach ($result->properties as $p) if ($p->propertyCode === $code) return $p; throw new RuntimeException("Missing {$code}"); };
$engine = new MatchingEngine();

$test('P1-MATCH-001 three-level precedence and Candidate A ELIGIBLE/READY', function () use ($engine, $assert, $get): void {
    $r = $engine->match(matchingInput('candidate-A'));
    $assert($r->eligibility === Eligibility::ELIGIBLE && $r->agreementReadiness === AgreementReadiness::READY);
    $assert($get($r, 'EXPERIENCE_YEARS')->resolvedValue === 5);
    $assert($get($r, 'WEEKLY_AVAILABILITY')->resolvedValue === 32 && $get($r, 'WEEKLY_AVAILABILITY')->provenance['context'] === ContextType::ROLE->value);
    $trace = array_values(array_filter($r->auditTrace, static fn(array $x): bool => ($x['propertyId'] ?? '') === 'prop-availability'));
    $assert(count(array_filter($trace, static fn(array $x): bool => ($x['disposition'] ?? '') === 'OVERRIDDEN')) === 2);
    $assert($get($r, 'REQUESTED_RATE')->resolvedValue === 30 && $get($r, 'REQUESTED_RATE')->provenance['context'] === ContextType::PROJECT->value);
    $assert($get($r, 'BACKEND_STACK')->outcome === PropertyOutcome::MATCH && $get($r, 'BACKEND_STACK')->resolvedValue === ['MySQL', 'PHP']);
    $assert($get($r, 'OTHER_COMMITMENTS')->outcome === PropertyOutcome::UNKNOWN);
});

$test('P1-MATCH-002 declared mandatory mismatch without evidence', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-B'); $p = $f['profiles'][0]; $items = [];
    foreach ($p->assignments as $a) $items[] = $a->assignmentId === 'b-exp'
        ? new PropertyAssignment('b-exp', 2, 'candidate-B', 'prop-experience', 1, 2, ContextType::PARTICIPANT, 'candidate-B', '2026-12-01T00:00:00Z', null)
        : $a;
    $f['profiles'][0] = new ProfileSnapshot($p->profileId, 2, ContextType::PARTICIPANT, 'candidate-B', 'candidate-B', $items);
    $r = $engine->match(matchingInput('candidate-B', $f, 'mismatch'));
    $assert($get($r, 'EXPERIENCE_YEARS')->outcome === PropertyOutcome::MISMATCH && $get($r, 'EXPERIENCE_YEARS')->evidenceState === EvidenceState::NOT_REQUIRED);
    $assert($r->eligibility === Eligibility::INELIGIBLE);
});

$test('P1-MATCH-003 required pending evidence is UNVERIFIED and eligibility PENDING', function () use ($engine, $assert, $get): void {
    $r = $engine->match(matchingInput('candidate-B'));
    $a = $get($r, 'WEEKLY_AVAILABILITY');
    $assert($a->outcome === PropertyOutcome::UNVERIFIED && $a->claimComparison === PropertyOutcome::MISMATCH);
    $assert($r->eligibility === Eligibility::PENDING && $r->agreementReadiness === AgreementReadiness::READY);
    $assert($get($r, 'REQUESTED_RATE')->resolvedValue === 34 && $get($r, 'BACKEND_STACK')->outcome === PropertyOutcome::MATCH);
});

$test('P1-MATCH-004 rejected evidence retains reviewer and reason', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-B');
    $f['evidence'] = [new EvidenceRecord('evidence-b-availability', 2, 'b-avail-project', 1, 'prop-availability', EvidenceState::REJECTED, 'evidence://candidate-b/availability/v2', str_repeat('c', 64), 'candidate-B', '2026-12-01T00:00:00Z', 'reviewer-9', '2026-12-02T00:00:00Z', 'Document does not establish weekly hours', 'availability-check-v1')];
    $r = $engine->match(matchingInput('candidate-B', $f, 'rejected'));
    $a = $get($r, 'WEEKLY_AVAILABILITY');
    $assert($a->outcome === PropertyOutcome::EVIDENCE_REJECTED && $a->evidenceState === EvidenceState::REJECTED);
    $json = json_encode($r, JSON_THROW_ON_ERROR);
    $assert(!str_contains($json, 'evidenceDecision') && !str_contains($json, 'reviewer-9'));
    $assert(!str_contains($json, 'Document does not establish weekly hours') && !str_contains($json, 'evidence://candidate-b/availability/v2'));
    $assert(!str_contains($json, str_repeat('c', 64)) && $r->eligibility === Eligibility::PENDING);
});

$test('P1-MATCH-005 hidden property is absent from projection and public result', function () use ($engine, $assert, $get): void {
    $input = matchingInput('candidate-B');
    $ids = array_map(static fn(PropertyAssignment $a): string => $a->assignmentId, $input->projection->assignments);
    $assert(!in_array('b-commitments', $ids, true));
    $r = $engine->match($input); $p = $get($r, 'OTHER_COMMITMENTS');
    $assert($p->outcome === PropertyOutcome::UNKNOWN && $p->resolvedValue === null);
    $json = json_encode($r, JSON_THROW_ON_ERROR);
    $assert(!str_contains($json, 'confidential') && !str_contains($json, 'b-commitments') && !str_contains($json, 'auditTrace'));
});

$test('P1-MATCH-006 same-precedence assignments produce CONFLICT', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-A'); $p = $f['profiles'][2];
    $extra = new PropertyAssignment('a-avail-role-conflict', 1, 'candidate-A', 'prop-availability', 1, 35, ContextType::ROLE, $f['role']->roleAssignmentId, '2026-01-01T00:00:00Z', null);
    $f['profiles'][2] = new ProfileSnapshot($p->profileId, 2, ContextType::ROLE, 'candidate-A', $f['role']->roleAssignmentId, [...$p->assignments, $extra]);
    $r = $engine->match(matchingInput('candidate-A', $f, 'conflict'));
    $assert($get($r, 'WEEKLY_AVAILABILITY')->outcome === PropertyOutcome::CONFLICT && $r->eligibility === Eligibility::PENDING);
});

$test('P1-MATCH-007 matching hash is reproducible and changes with evidence', function () use ($engine, $assert): void {
    $one = $engine->match(matchingInput('candidate-A', null, 'one'));
    $two = $engine->match(matchingInput('candidate-A', null, 'two'));
    $assert($one->inputSnapshotHash === $two->inputSnapshotHash);
    $f = candidateFixture('candidate-A');
    $f['evidence'] = [new EvidenceRecord('evidence-a-availability', 2, 'a-avail-role', 1, 'prop-availability', EvidenceState::REJECTED, 'evidence://candidate-a/availability/v2', str_repeat('d', 64), 'candidate-A', '2026-12-01T00:00:00Z', 'reviewer-1', '2026-12-02T00:00:00Z', 'Changed decision', 'availability-check-v1')];
    $changed = $engine->match(matchingInput('candidate-A', $f, 'three'));
    $assert($one->inputSnapshotHash !== $changed->inputSnapshotHash && $one->eligibility === Eligibility::ELIGIBLE);
});

$test('P1-MATCH-008 matching readiness is not party agreement', function () use ($engine, $assert, $get): void {
    $r = $engine->match(matchingInput('candidate-A'));
    $assert($get($r, 'REQUESTED_RATE')->outcome === PropertyOutcome::MATCH && $r->agreementReadiness === AgreementReadiness::READY);
    $assert(!isset($r->toArray()['agreementState']) && !isset($r->toArray()['agreementDraft']));
});

$test('definition version mismatch isolates one property instead of aborting the run', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-A'); $p = $f['profiles'][0]; $items = [];
    foreach ($p->assignments as $a) $items[] = $a->assignmentId === 'a-exp'
        ? new PropertyAssignment('a-exp', 1, 'candidate-A', 'prop-experience', 2, 5, ContextType::PARTICIPANT, 'candidate-A', '2026-01-01T00:00:00Z', null) : $a;
    $f['profiles'][0] = new ProfileSnapshot($p->profileId, 2, ContextType::PARTICIPANT, 'candidate-A', 'candidate-A', $items);
    $r = $engine->match(matchingInput('candidate-A', $f));
    $assert($get($r, 'EXPERIENCE_YEARS')->outcome === PropertyOutcome::UNKNOWN);
    $assert($get($r, 'EXPERIENCE_YEARS')->reasonCodes === ['PROPERTY_DEFINITION_VERSION_MISMATCH']);
    $assert($get($r, 'REQUESTED_RATE')->outcome === PropertyOutcome::MATCH && $r->eligibility === Eligibility::PENDING);
});

$test('revoked disclosure grant excludes the profile values', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-A'); $g = $f['disclosure']->grants[0];
    $f['disclosure'] = new DisclosureSnapshot('revoked', [new DisclosureGrant($g->grantId, 2, $g->participantId, $g->projectId, null, $g->propertyIds, $g->purposes, $g->validFrom, $g->validUntil, $g->grantor, '2026-12-01T00:00:00Z')]);
    $r = $engine->match(matchingInput('candidate-A', $f));
    $assert($get($r, 'EXPERIENCE_YEARS')->outcome === PropertyOutcome::UNKNOWN && $r->eligibility === Eligibility::PENDING);
});

$test('revocation blocks a run created after revocation even with an earlier evaluation instant', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-A'); $g = $f['disclosure']->grants[0];
    $f['disclosure'] = new DisclosureSnapshot('revoked-before-run', [
        new DisclosureGrant($g->grantId, 2, $g->participantId, $g->projectId, null, $g->propertyIds, $g->purposes, $g->validFrom, $g->validUntil, $g->grantor, '2026-12-01T00:00:00Z')
    ]);
    $r = $engine->match(matchingInput('candidate-A', $f, 'replay-after-revocation', '2026-12-02T00:00:00Z', '2026-11-30T12:00:00Z'));
    $assert($get($r, 'EXPERIENCE_YEARS')->outcome === PropertyOutcome::UNKNOWN && $r->eligibility === Eligibility::PENDING);
});

$test('evidence submitter cannot approve their own evidence', function () use ($assert): void {
    try {
        new EvidenceRecord('self-approved', 1, 'a-avail-role', 1, 'prop-availability', EvidenceState::VERIFIED, 'evidence://candidate-a/self', str_repeat('e', 64), 'candidate-A', '2026-01-02T00:00:00Z', 'candidate-A', '2026-01-03T00:00:00Z');
    } catch (DomainException) { return; }
    throw new RuntimeException('Expected self-review to be rejected.');
});

$test('participant cannot review own property evidence submitted by an intermediary', function () use ($assert): void {
    $base = matchingInput('candidate-A');
    $evidence = [new EvidenceRecord(
        'intermediary-submitted-evidence', 1, 'a-avail-role', 1, 'prop-availability',
        EvidenceState::VERIFIED, 'evidence://candidate-a/intermediary', str_repeat('f', 64),
        'project-coordinator', '2026-01-02T00:00:00Z', 'candidate-A', '2026-01-03T00:00:00Z'
    )];
    try {
        new PPAM\MatchingInput($base->runId, $base->createdAt, $base->evaluationInstant, $base->requirements, $base->roleAssignment, $base->projection, $base->disclosureSnapshot, $evidence);
    } catch (DomainException) { return; }
    throw new RuntimeException('Expected participant self-review to be rejected even when an intermediary submitted the evidence.');
});

$test('definition version mismatch stays PENDING when ordinary missing-value policy is FAIL', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-A'); $p = $f['profiles'][0]; $items = [];
    foreach ($p->assignments as $a) $items[] = $a->assignmentId === 'a-exp'
        ? new PropertyAssignment('a-exp', 1, 'candidate-A', 'prop-experience', 2, 5, ContextType::PARTICIPANT, 'candidate-A', '2026-01-01T00:00:00Z', null) : $a;
    $f['profiles'][0] = new ProfileSnapshot($p->profileId, 2, ContextType::PARTICIPANT, 'candidate-A', 'candidate-A', $items);
    $baseRequirements = requirements(); $properties = [];
    foreach ($baseRequirements->properties as $property) {
        $properties[] = $property->definition->code === 'EXPERIENCE_YEARS'
            ? new RequirementProperty($property->definition, $property->level, $property->comparator, $property->constraint, $property->evidenceRequired, $property->negotiable, GateConsequence::FAIL, $property->unverifiedEligibility, $property->rejectedEligibility)
            : $property;
    }
    $f['requirements'] = new RequirementProfile($baseRequirements->profileId, $baseRequirements->version, $baseRequirements->projectId, $baseRequirements->roleTemplateId, $baseRequirements->roleTemplateVersion, $properties);
    $r = $engine->match(matchingInput('candidate-A', $f));
    $experience = $get($r, 'EXPERIENCE_YEARS');
    $assert($experience->outcome === PropertyOutcome::UNKNOWN && $experience->eligibilityImpact === 'PENDING');
    $assert($r->eligibility === Eligibility::PENDING, 'A catalog version mismatch must not make a participant INELIGIBLE.');
});

$test('set member order does not change the canonical input hash', function () use ($engine, $assert): void {
    $original = $engine->match(matchingInput('candidate-A'));
    $f = candidateFixture('candidate-A'); $p = $f['profiles'][1]; $items = [];
    foreach ($p->assignments as $a) $items[] = $a->assignmentId === 'a-stack-project'
        ? new PropertyAssignment($a->assignmentId, $a->revision, $a->participantId, $a->propertyId, $a->definitionVersion, array_reverse($a->value), $a->contextType, $a->contextId, $a->validFrom, $a->validUntil, $a->status, $a->sourceType, $a->sourceReference, $a->declaredBy, $a->declaredAt)
        : $a;
    $f['profiles'][1] = new ProfileSnapshot($p->profileId, $p->version, ContextType::PROJECT, 'candidate-A', PROJECT_ID, $items);
    $reordered = $engine->match(matchingInput('candidate-A', $f, 'set-reordered'));
    $assert($original->inputSnapshotHash === $reordered->inputSnapshotHash);
});

$test('integral DECIMAL values 5 and 5.0 have the same canonical hash', function () use ($engine, $assert): void {
    $original = $engine->match(matchingInput('candidate-A'));
    $f = candidateFixture('candidate-A'); $p = $f['profiles'][0]; $items = [];
    foreach ($p->assignments as $a) $items[] = $a->assignmentId === 'a-exp'
        ? new PropertyAssignment($a->assignmentId, $a->revision, $a->participantId, $a->propertyId, $a->definitionVersion, 5.0, $a->contextType, $a->contextId, $a->validFrom, $a->validUntil, $a->status, $a->sourceType, $a->sourceReference, $a->declaredBy, $a->declaredAt)
        : $a;
    $f['profiles'][0] = new ProfileSnapshot($p->profileId, $p->version, ContextType::PARTICIPANT, 'candidate-A', 'candidate-A', $items);
    $decimal = $engine->match(matchingInput('candidate-A', $f, 'decimal-float'));
    $assert($original->inputSnapshotHash === $decimal->inputSnapshotHash);
});

$test('expired role value falls back to project value', function () use ($assert): void {
    $f = candidateFixture('candidate-A'); $p = $f['profiles'][2];
    $expired = new PropertyAssignment('a-avail-role', 1, 'candidate-A', 'prop-availability', 1, 32, ContextType::ROLE, $f['role']->roleAssignmentId, '2026-01-01T00:00:00Z', '2026-12-01T00:00:00Z');
    $f['profiles'][2] = new ProfileSnapshot($p->profileId, 2, ContextType::ROLE, 'candidate-A', $f['role']->roleAssignmentId, [$expired]);
    $input = matchingInput('candidate-A', $f);
    $resolution = (new ProfileResolver())->resolve('prop-availability', $input);
    $assert($resolution->assignment?->assignmentId === 'a-avail-project' && in_array('OUTSIDE_VALIDITY', array_column($resolution->auditTrace, 'disposition'), true));
});

$test('rejected evidence consequence follows pinned policy', function () use ($engine, $assert): void {
    $f = candidateFixture('candidate-B'); $base = requirements(); $properties = [];
    foreach ($base->properties as $p) $properties[] = $p->definition->code === 'WEEKLY_AVAILABILITY'
        ? new RequirementProperty($p->definition, RequirementLevel::MANDATORY, Comparator::MIN, ['min' => 20], true, false, GateConsequence::PENDING, GateConsequence::PENDING, GateConsequence::FAIL) : $p;
    $f['requirements'] = new RequirementProfile('req-rejected-fail', 2, PROJECT_ID, ROLE_TEMPLATE_ID, 1, $properties);
    $f['evidence'] = [new EvidenceRecord('evidence-b-availability', 2, 'b-avail-project', 1, 'prop-availability', EvidenceState::REJECTED, 'evidence://candidate-b/availability/v2', str_repeat('c', 64), 'candidate-B', '2026-12-01T00:00:00Z', 'reviewer-9', '2026-12-02T00:00:00Z', 'Rejected by policy test', 'availability-check-v1')];
    $assert($engine->match(matchingInput('candidate-B', $f))->eligibility === Eligibility::INELIGIBLE);
});

$test('property input order does not change normalized hash or result order', function () use ($engine, $assert): void {
    $f = candidateFixture('candidate-A'); $a = $engine->match(matchingInput('candidate-A', $f));
    $base = requirements(); $f['requirements'] = new RequirementProfile('requirements-backend-v1', 1, PROJECT_ID, ROLE_TEMPLATE_ID, 1, array_reverse($base->properties));
    $b = $engine->match(matchingInput('candidate-A', $f));
    $assert($a->inputSnapshotHash === $b->inputSnapshotHash);
    $assert(array_map(static fn($p) => $p->propertyCode, $a->properties) === array_map(static fn($p) => $p->propertyCode, $b->properties));
});

$test('NOT_REQUIRED evidence state is invalid for a required property', function () use ($engine, $assert): void {
    $f = candidateFixture('candidate-A');
    $f['evidence'] = [new EvidenceRecord('evidence-a-availability', 2, 'a-avail-role', 1, 'prop-availability', EvidenceState::NOT_REQUIRED, null, null, 'candidate-A', null)];
    try { $engine->match(matchingInput('candidate-A', $f)); } catch (DomainException) { return; }
    throw new RuntimeException('Expected invalid evidence state.');
});

$test('role-specific grant does not disclose another role', function () use ($assert): void {
    $f = candidateFixture('candidate-A'); $role = new RoleAssignment('other-role', PROJECT_ID, 'candidate-A', ROLE_TEMPLATE_ID, 1);
    $grant = new DisclosureGrant('role-only', 1, 'candidate-A', PROJECT_ID, $f['role']->roleAssignmentId, ['prop-experience'], [DisclosurePurpose::MATCHING], '2026-01-01T00:00:00Z', null, 'candidate-A');
    $profiles = [$f['profiles'][0], $f['profiles'][1], new ProfileSnapshot('other-role-profile', 1, ContextType::ROLE, 'candidate-A', 'other-role', [])];
    $projection = (new DisclosureProjector())->project($role, $profiles, new DisclosureSnapshot('role-only-snapshot', [$grant]), ['prop-experience'], EVALUATION_INSTANT, CREATED_AT);
    $assert($projection->assignments === []);
});

$test('project-facing JSON excludes internal audit trace', function () use ($engine, $assert): void {
    $json = json_encode($engine->match(matchingInput('candidate-A')), JSON_THROW_ON_ERROR);
    $assert(!str_contains($json, 'auditTrace') && str_contains($json, 'inputSnapshotHash'));
});

$test('out-of-range contractual value is NEGOTIABLE, not ineligible', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-A'); $p = $f['profiles'][1]; $items = [];
    foreach ($p->assignments as $a) $items[] = $a->assignmentId === 'a-rate-project'
        ? new PropertyAssignment('a-rate-project', 2, 'candidate-A', 'prop-rate', 1, 40, ContextType::PROJECT, PROJECT_ID, '2026-12-01T00:00:00Z', null) : $a;
    $f['profiles'][1] = new ProfileSnapshot($p->profileId, 2, ContextType::PROJECT, 'candidate-A', PROJECT_ID, $items);
    $r = $engine->match(matchingInput('candidate-A', $f));
    $assert($get($r, 'REQUESTED_RATE')->outcome === PropertyOutcome::NEGOTIABLE && $r->eligibility === Eligibility::ELIGIBLE && $r->agreementReadiness === AgreementReadiness::READY);
});

$test('missing contractual value blocks readiness but not eligibility', function () use ($engine, $assert, $get): void {
    $f = candidateFixture('candidate-A'); $g = $f['disclosure']->grants[0];
    $f['disclosure'] = new DisclosureSnapshot('rate-hidden', [new DisclosureGrant($g->grantId, 2, $g->participantId, $g->projectId, null, ['prop-experience', 'prop-availability', 'prop-stack'], $g->purposes, $g->validFrom, $g->validUntil, $g->grantor)]);
    $r = $engine->match(matchingInput('candidate-A', $f));
    $assert($get($r, 'REQUESTED_RATE')->outcome === PropertyOutcome::UNKNOWN && $r->eligibility === Eligibility::ELIGIBLE && $r->agreementReadiness === AgreementReadiness::BLOCKED);
});


$test('P2-RANK-001 P2 ranking orders candidates by explicit weighted multi-property score', function () use ($assert): void {
    $results = rankingResultsWithCommitments();
    $profile = new RankingProfile('ranking-weighted-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 2500, MissingScoreTreatment::EXCLUDE),
        new PropertyScoreRule('prop-commitments', 3, 10000, 0, MissingScoreTreatment::EXCLUDE),
    ], 10000);
    $ranked = (new RankingEngine())->rank('ranking-run-1', CREATED_AT, $profile, $results);
    $a = $ranked->candidates[0]; $b = $ranked->candidates[1];
    $assert($a->participantId === 'candidate-A' && $a->rank === 1 && $a->scoreBasisPoints === 10000);
    $assert($b->participantId === 'candidate-B' && $b->rank === 2 && $b->scoreBasisPoints === 2500);
    $assert($a->coverageBasisPoints === 10000 && $b->coverageBasisPoints === 10000);
    $assert($a->contributions[0]->treatment === 'MATCH_SCORE' && $b->contributions[0]->treatment === 'MISMATCH_SCORE');
    $assert($a->matchingRunId === $results['candidate-A']->runId && $a->matchingInputSnapshotHash === $results['candidate-A']->inputSnapshotHash);
});

$test('P2-RANK-002 minimum coverage prevents a 100-point sparse profile from outranking a 75-point complete profile', function () use ($assert): void {
    $base = requirements(); $d = definitions(); $engine = new MatchingEngine(); $results = [];
    $req = new RequirementProfile($base->profileId, $base->version, $base->projectId, $base->roleTemplateId, $base->roleTemplateVersion, [
        new RequirementProperty($d['stack'], RequirementLevel::PREFERRED, Comparator::ANY_OF, ['values' => ['Python']]),
        new RequirementProperty($d['commitments'], RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'none']),
    ]);
    foreach (['candidate-A', 'candidate-B'] as $candidate) {
        $fixture = candidateFixture($candidate); $fixture['requirements'] = $req; $grant = $fixture['disclosure']->grants[0];
        $propertyIds = $candidate === 'candidate-A' ? ['prop-stack', 'prop-commitments'] : ['prop-stack'];
        $fixture['disclosure'] = new DisclosureSnapshot('coverage-' . $candidate, [
            new DisclosureGrant($grant->grantId, $grant->revision + 1, $grant->participantId, $grant->projectId, null, $propertyIds, $grant->purposes, $grant->validFrom, $grant->validUntil, $grant->grantor)
        ]);
        $results[$candidate] = $engine->match(matchingInput($candidate, $fixture, 'coverage-' . $candidate));
    }
    $profile = new RankingProfile('ranking-min-coverage-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE),
        new PropertyScoreRule('prop-commitments', 3, 10000, 0, MissingScoreTreatment::EXCLUDE),
    ], 5000);
    $ranked = (new RankingEngine())->rank('ranking-min-coverage', CREATED_AT, $profile, $results);
    $complete = $ranked->candidates[0]; $sparse = $ranked->candidates[1];
    $assert($complete->participantId === 'candidate-A' && $complete->scoreBasisPoints === 7500 && $complete->coverageBasisPoints === 10000 && $complete->rank === 1);
    $assert($sparse->participantId === 'candidate-B' && $sparse->scoreBasisPoints === 10000 && $sparse->coverageBasisPoints === 2500);
    $assert($sparse->status === RankingStatus::BELOW_MINIMUM_COVERAGE && $sparse->rank === null);
    $assert($ranked->evaluationInstant === '2026-12-20T12:00:00.000000Z');
});

$test('P2-RANK-003 P2 equal scores remain tied with competition ranking', function () use ($assert): void {
    $results = rankingResults(['PHP', 'Python']);
    $profile = new RankingProfile('ranking-tie-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 7, 8750, 1000, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    $ranked = (new RankingEngine())->rank('ranking-run-tie', CREATED_AT, $profile, $results);
    $assert(count($ranked->candidates) === 2);
    $assert($ranked->candidates[0]->rank === 1 && $ranked->candidates[1]->rank === 1);
    $assert($ranked->candidates[0]->scoreBasisPoints === 8750 && $ranked->candidates[1]->scoreBasisPoints === 8750);
});

$test('P2-RANK-004 P2 missing preferred value is excluded from denominator when configured', function () use ($assert): void {
    $results = rankingResults(['PHP', 'Python'], true);
    $profile = new RankingProfile('ranking-missing-exclude-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 4, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    $ranked = (new RankingEngine())->rank('ranking-run-missing-exclude', CREATED_AT, $profile, $results);
    $candidateB = $ranked->candidates[1];
    $assert($candidateB->status === RankingStatus::NO_SCOREABLE_PROPERTIES);
    $assert($candidateB->scoreBasisPoints === null && $candidateB->appliedWeight === 0 && $candidateB->coverageBasisPoints === 0);
    $assert($candidateB->contributions[0]->treatment === 'EXCLUDED_FROM_DENOMINATOR');
});

$test('P2-RANK-005 P2 missing preferred value receives only its explicitly configured score', function () use ($assert): void {
    $results = rankingResults(['PHP', 'Python'], true);
    $profile = new RankingProfile('ranking-missing-score-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 4, 10000, 0, MissingScoreTreatment::SCORE, 3500)
    ], 10000);
    $ranked = (new RankingEngine())->rank('ranking-run-missing-score', CREATED_AT, $profile, $results);
    $candidateB = $ranked->candidates[1];
    $assert($candidateB->status === RankingStatus::RANKED && $candidateB->scoreBasisPoints === 3500);
    $assert($candidateB->coverageBasisPoints === 10000 && $candidateB->contributions[0]->treatment === 'EXPLICIT_MISSING_SCORE');
});

$test('P2-RANK-006 P2 pending candidates are not ranked', function () use ($assert, $engine): void {
    $a = $engine->match(matchingInput('candidate-A'));
    $pending = $engine->match(matchingInput('candidate-B'));
    $profile = new RankingProfile('ranking-pending-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    $ranked = (new RankingEngine())->rank('ranking-run-pending', CREATED_AT, $profile, [
        'candidate-A' => $a,
        'candidate-B' => $pending,
    ]);
    $assert($ranked->candidates[0]->participantId === 'candidate-A' && $ranked->candidates[0]->status === RankingStatus::RANKED);
    $assert($ranked->candidates[1]->participantId === 'candidate-B' && $ranked->candidates[1]->status === RankingStatus::PENDING && $ranked->candidates[1]->rank === null);
});

$test('P2-RANK-007 P2 ineligible candidates are not ranked', function () use ($assert, $engine): void {
    $a = $engine->match(matchingInput('candidate-A'));
    $f = candidateFixture('candidate-B'); $p = $f['profiles'][0]; $items = [];
    foreach ($p->assignments as $assignment) $items[] = $assignment->assignmentId === 'b-exp'
        ? new PropertyAssignment('b-exp', 2, 'candidate-B', 'prop-experience', 1, 2, ContextType::PARTICIPANT, 'candidate-B', '2026-12-01T00:00:00Z', null)
        : $assignment;
    $f['profiles'][0] = new ProfileSnapshot($p->profileId, 2, ContextType::PARTICIPANT, 'candidate-B', 'candidate-B', $items);
    $ineligible = $engine->match(matchingInput('candidate-B', $f, 'candidate-B-ineligible'));
    $profile = new RankingProfile('ranking-ineligible-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    $ranked = (new RankingEngine())->rank('ranking-run-ineligible', CREATED_AT, $profile, [
        'candidate-A' => $a,
        'candidate-B' => $ineligible,
    ]);
    $assert($ranked->candidates[0]->participantId === 'candidate-A' && $ranked->candidates[0]->status === RankingStatus::RANKED);
    $assert($ranked->candidates[1]->participantId === 'candidate-B' && $ranked->candidates[1]->status === RankingStatus::NOT_ELIGIBLE && $ranked->candidates[1]->rank === null);
});

$test('P2-RANK-008 P2 ranking refuses to score non-PREFERRED properties by default', function () use ($assert, $engine): void {
    $result = $engine->match(matchingInput('candidate-A'));
    $profile = new RankingProfile('ranking-invalid-level-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-experience', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    try {
        (new RankingEngine())->rank('ranking-invalid-level', CREATED_AT, $profile, ['candidate-A' => $result]);
    } catch (DomainException) { return; }
    throw new RuntimeException('Expected ranking to reject a non-PREFERRED scoring rule.');
});

$test('P2-RANK-009 P2 ranking requires matching runs pinned to the same requirement profile', function () use ($assert, $engine): void {
    $result = $engine->match(matchingInput('candidate-A'));
    $profile = new RankingProfile('ranking-wrong-requirement-v1', 1, 'another-requirement-profile', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    try {
        (new RankingEngine())->rank('ranking-wrong-requirement', CREATED_AT, $profile, ['candidate-A' => $result]);
    } catch (DomainException) { return; }
    throw new RuntimeException('Expected mismatched requirement profile to be rejected.');
});

$test('P2-RANK-010 P2 ranking hash and ordering are independent of candidate input order', function () use ($assert): void {
    $results = rankingResults(['PHP', 'Python']);
    $profile = new RankingProfile('ranking-stable-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 2, 8000, 1000, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    $engine = new RankingEngine();
    $first = $engine->rank('ranking-stable', CREATED_AT, $profile, $results);
    $second = $engine->rank('ranking-stable', CREATED_AT, $profile, array_reverse($results, true));
    $assert($first->inputSnapshotHash === $second->inputSnapshotHash);
    $assert(array_map(static fn($candidate): string => $candidate->participantId, $first->candidates) === ['candidate-A', 'candidate-B']);
    $assert(array_map(static fn($candidate): string => $candidate->participantId, $second->candidates) === ['candidate-A', 'candidate-B']);
});

$test('P2-RANK-011 P2 ranking rejects a candidate key that differs from the pinned participant', function () use ($assert): void {
    $results = rankingResults(['PHP', 'Python']);
    $profile = new RankingProfile('ranking-identity-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    try {
        (new RankingEngine())->rank('ranking-run-identity', CREATED_AT, $profile, ['some-other-participant' => $results['candidate-A']]);
    } catch (DomainException) { return; }
    throw new RuntimeException('Expected participant identity mismatch to be rejected.');
});

$test('P2-RANK-012 matching results must pin identical requirement profile content', function () use ($assert): void {
    $phpOnly = rankingResults(['PHP']);
    $both = rankingResults(['PHP', 'Python']);
    $profile = new RankingProfile('ranking-requirement-content-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    try {
        (new RankingEngine())->rank('ranking-run-requirement-content', CREATED_AT, $profile, [
            'candidate-A' => $phpOnly['candidate-A'],
            'candidate-B' => $both['candidate-B'],
        ]);
    } catch (DomainException) { return; }
    throw new RuntimeException('Expected different requirement content under the same ID/version to be rejected.');
});

$test('P2-RANK-013 ranking hash pins matching outcomes as well as input hashes', function () use ($assert): void {
    $results = rankingResults(['PHP', 'Python']);
    $profile = new RankingProfile('ranking-output-hash-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    $engine = new RankingEngine();
    $original = $engine->rank('ranking-output-hash', CREATED_AT, $profile, $results);
    $candidateA = $results['candidate-A'];
    $altered = new PPAM\MatchingResult(
        $candidateA->runId,
        $candidateA->createdAt,
        $candidateA->evaluationInstant,
        $candidateA->inputSnapshotHash,
        $candidateA->matchingRuleSetVersion,
        Eligibility::PENDING,
        $candidateA->agreementReadiness,
        $candidateA->properties,
        $candidateA->auditTrace,
        $candidateA->inputRefs
    );
    $results['candidate-A'] = $altered;
    $changed = $engine->rank('ranking-output-hash', CREATED_AT, $profile, $results);
    $assert($original->inputSnapshotHash !== $changed->inputSnapshotHash);
});

$test('P2-RANK-014 UNVERIFIED and EVIDENCE_REJECTED contributions cannot bypass minimum coverage', function () use ($assert): void {
    foreach ([PropertyOutcome::UNVERIFIED, PropertyOutcome::EVIDENCE_REJECTED] as $outcome) {
        $results = rankingResultsWithCommitments();
        $original = $results['candidate-B'];
        $properties = [];
        foreach ($original->properties as $property) {
            if ($property->propertyId !== 'prop-commitments') { $properties[] = $property; continue; }
            $evidenceState = $outcome === PropertyOutcome::EVIDENCE_REJECTED ? EvidenceState::REJECTED : EvidenceState::PENDING_REVIEW;
            $properties[] = new PPAM\PropertyMatchResult(
                $property->propertyId, $property->propertyCode, $property->definitionVersion, $property->requirementLevel,
                $outcome, $property->resolvedValue, $property->valueState, $evidenceState, $property->claimComparison,
                null, null, [$outcome->value], 'Evidence is not a scoreable verified match.', $property->provenance, null
            );
        }
        $results['candidate-B'] = new PPAM\MatchingResult(
            $original->runId, $original->createdAt, $original->evaluationInstant, $original->inputSnapshotHash,
            $original->matchingRuleSetVersion, $original->eligibility, $original->agreementReadiness, $properties,
            $original->auditTrace, $original->inputRefs
        );
        $profile = new RankingProfile('ranking-evidence-coverage-' . $outcome->value, 1, 'requirements-backend-v1', 1, [
            new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE),
            new PropertyScoreRule('prop-commitments', 3, 10000, 0, MissingScoreTreatment::EXCLUDE),
        ], 5000);
        $ranked = (new RankingEngine())->rank('ranking-evidence-coverage-' . $outcome->value, CREATED_AT, $profile, $results);
        $candidateB = $ranked->candidates[1];
        $assert($candidateB->status === RankingStatus::BELOW_MINIMUM_COVERAGE && $candidateB->rank === null);
        $assert($candidateB->coverageBasisPoints === 2500 && $candidateB->scoreBasisPoints === 10000);
    }
});

$test('P2-RANK-015 ranking rejects mixed evaluation instants', function () use ($assert, $engine): void {
    $results = rankingResults(['PHP', 'Python']);
    $results['candidate-B'] = $engine->match(matchingInput('candidate-B', null, 'matching-different-evaluation-date', null, '2026-12-21T12:00:00Z'));
    $profile = new RankingProfile('ranking-date-consistency-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    try { (new RankingEngine())->rank('ranking-mixed-evaluation', CREATED_AT, $profile, $results); }
    catch (DomainException) { return; }
    throw new RuntimeException('Expected mixed evaluation instants to be rejected.');
});

$test('P2-RANK-016 ranking rejects matching results from different creation batches', function () use ($assert, $engine): void {
    $results = rankingResults(['PHP', 'Python']);
    $results['candidate-B'] = $engine->match(matchingInput('candidate-B', null, 'matching-different-created-at', '2026-12-20T12:01:00Z', EVALUATION_INSTANT));
    $profile = new RankingProfile('ranking-batch-consistency-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE)
    ], 10000);
    try { (new RankingEngine())->rank('ranking-mixed-batch', CREATED_AT, $profile, $results); }
    catch (DomainException) { return; }
    throw new RuntimeException('Expected mixed matching-run creation batches to be rejected.');
});

$test('P2-RANK-017 canonical requirement hash ignores property list order', function () use ($assert): void {
    $results = rankingResultsWithCommitments();
    $base = requirements(); $d = definitions();
    $reversed = new RequirementProfile($base->profileId, $base->version, $base->projectId, $base->roleTemplateId, $base->roleTemplateVersion, [
        new RequirementProperty($d['commitments'], RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'none']),
        new RequirementProperty($d['stack'], RequirementLevel::PREFERRED, Comparator::ANY_OF, ['values' => ['PHP', 'Python']]),
    ]);
    $fixture = candidateFixture('candidate-B'); $fixture['requirements'] = $reversed; $grant = $fixture['disclosure']->grants[0];
    $fixture['disclosure'] = new DisclosureSnapshot('ranking-commitments-candidate-B-reversed', [
        new DisclosureGrant($grant->grantId, $grant->revision + 1, $grant->participantId, $grant->projectId, null, ['prop-stack', 'prop-commitments'], $grant->purposes, $grant->validFrom, $grant->validUntil, $grant->grantor)
    ]);
    $results['candidate-B'] = (new MatchingEngine())->match(matchingInput('candidate-B', $fixture, 'ranking-commitments-reversed'));
    $profile = new RankingProfile('ranking-reordered-requirement-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::EXCLUDE),
        new PropertyScoreRule('prop-commitments', 3, 10000, 0, MissingScoreTreatment::EXCLUDE),
    ], 10000);
    $ranked = (new RankingEngine())->rank('ranking-reordered-requirement', CREATED_AT, $profile, $results);
    $assert(count($ranked->candidates) === 2);
});

$test('P2-RANK-018 P2 score rule validates explicit missing treatment', function () use ($assert): void {
    try {
        new PropertyScoreRule('prop-stack', 1, 10000, 0, MissingScoreTreatment::SCORE);
    } catch (DomainException) { return; }
    throw new RuntimeException('Expected SCORE treatment without a missing score to be rejected.');
});


$test('P2-RANK-007 pilot ranking scores every missing preferred value as zero', function () use ($assert): void {
    $base = requirements(); $d = definitions(); $engine = new MatchingEngine(); $results = [];
    $req = new RequirementProfile($base->profileId, $base->version, $base->projectId, $base->roleTemplateId, $base->roleTemplateVersion, [
        new RequirementProperty($d['stack'], RequirementLevel::PREFERRED, Comparator::ANY_OF, ['values' => ['Python']]),
        new RequirementProperty($d['commitments'], RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'none']),
    ]);
    foreach (['candidate-A', 'candidate-B'] as $candidate) {
        $fixture = candidateFixture($candidate); $fixture['requirements'] = $req; $grant = $fixture['disclosure']->grants[0];
        $propertyIds = $candidate === 'candidate-A' ? ['prop-stack', 'prop-commitments'] : ['prop-stack'];
        $fixture['disclosure'] = new DisclosureSnapshot('pilot-coverage-' . $candidate, [
            new DisclosureGrant($grant->grantId, $grant->revision + 1, $grant->participantId, $grant->projectId, null, $propertyIds, $grant->purposes, $grant->validFrom, $grant->validUntil, $grant->grantor)
        ]);
        $results[$candidate] = $engine->match(matchingInput($candidate, $fixture, 'pilot-coverage-' . $candidate));
    }
    // The missing property has weight 1; the disclosed matching property has weight 3.
    $profile = new RankingProfile('ranking-pilot-zero-missing-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 3, 10000, 0, MissingScoreTreatment::SCORE, 0),
        new PropertyScoreRule('prop-commitments', 1, 10000, 0, MissingScoreTreatment::SCORE, 0),
    ], 5000);
    $ranked = (new RankingEngine())->rankPilot('ranking-pilot-zero-missing', CREATED_AT, $profile, $results);
    $candidateA = array_values(array_filter($ranked->candidates, static fn($c): bool => $c->participantId === 'candidate-A'))[0];
    $candidateB = array_values(array_filter($ranked->candidates, static fn($c): bool => $c->participantId === 'candidate-B'))[0];
    $assert($candidateA->scoreBasisPoints === 10000 && $candidateB->scoreBasisPoints === 7500);
    $assert($candidateB->coverageBasisPoints === 10000 && $candidateB->contributions[1]->scoreBasisPoints === 0);
    $assert($candidateB->contributions[1]->treatment === 'EXPLICIT_MISSING_SCORE');
    $unsafe = new RankingProfile('ranking-pilot-unsafe-v1', 1, 'requirements-backend-v1', 1, [
        new PropertyScoreRule('prop-stack', 3, 10000, 0, MissingScoreTreatment::EXCLUDE),
        new PropertyScoreRule('prop-commitments', 1, 10000, 0, MissingScoreTreatment::SCORE, 0),
    ], 5000);
    try {
        (new RankingEngine())->rankPilot('ranking-pilot-unsafe', CREATED_AT, $unsafe, $results);
        throw new RuntimeException('Pilot ranking must reject EXCLUDE scoring.');
    } catch (DomainException $expected) {
        $assert(str_contains($expected->getMessage(), 'Pilot ranking requires SCORE'));
    }
});

$passed = 0; $failed = 0; $reports = [];
foreach ($tests as $name => $fn) {
    $start = hrtime(true);
    try { $fn(); $passed++; $status = 'PASS'; echo "PASS {$name}\n"; }
    catch (Throwable $e) { $failed++; $status = 'FAIL'; fwrite(STDERR, "FAIL {$name}\n  " . get_class($e) . ': ' . $e->getMessage() . "\n"); }
    $reports[] = ['scenario' => preg_match('/^(P[12]-[A-Z]+-\d+)/', $name, $m) ? $m[1] : 'BOUNDARY', 'name' => $name, 'status' => $status, 'durationMs' => round((hrtime(true) - $start) / 1_000_000, 3)];
}
$e = new MatchingEngine();
$hashes = ['candidate-A' => $e->match(matchingInput('candidate-A', null, 'report-A'))->inputSnapshotHash, 'candidate-B' => $e->match(matchingInput('candidate-B', null, 'report-B'))->inputSnapshotHash];
$report = ['suite' => 'PPAM P1/P2 acceptance and boundary tests', 'suiteVersion' => 'P2-ranking-v1', 'commitSha' => getenv('PPAM_COMMIT_SHA') ?: (getenv('GITHUB_SHA') ?: 'local'), 'phpVersion' => PHP_VERSION, 'evaluationInstant' => EVALUATION_INSTANT, 'passed' => $passed, 'failed' => $failed, 'skipped' => 0, 'durationMs' => array_sum(array_column($reports, 'durationMs')), 'baselineInputSnapshotHashes' => $hashes, 'scenarios' => $reports];
@mkdir(__DIR__ . '/../build', 0775, true);
file_put_contents(__DIR__ . '/../build/ppam-test-report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo "\nResult: {$passed} passed, {$failed} failed\nReport: build/ppam-test-report.json\n";
exit($failed === 0 ? 0 : 1);

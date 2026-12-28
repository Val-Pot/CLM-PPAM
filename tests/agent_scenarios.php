<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementDraftComposer;
use PPAM\AgreementDraftStatus;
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
use PPAM\NegotiationDisclosureGuard;
use PPAM\NegotiationPropertyStatus;
use PPAM\NegotiationSession;
use PPAM\NegotiationSessionStatus;
use PPAM\PropertyDefinition;
use PPAM\PropertyMatchResult;
use PPAM\PropertyOutcome;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;

final class TestAgentNegotiationDisclosureGuard implements NegotiationDisclosureGuard
{
    public function assertCanStart(PPAM\MatchingResult $matchingResult, PPAM\RoleAssignment $roleAssignment, PPAM\RequirementProfile $requirements, DateTimeImmutable $at): void {}
}

function agentScenarioAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function agentScenarioFixture(Eligibility $eligibility = Eligibility::ELIGIBLE): array
{
    $license = new PropertyDefinition('p-license', 1, 'LICENSE', 'ENUM', 'SINGLE', ['ACTIVE']);
    $rate = new PropertyDefinition('p-rate', 1, 'HOURLY_RATE', 'DECIMAL');
    $hours = new PropertyDefinition('p-hours', 1, 'WEEKLY_HOURS', 'INTEGER');
    $requirements = new RequirementProfile('agent-req-v1', 1, 'agent-project', 'agent-role', 1, [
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
    $role = new RoleAssignment('agent-role-assignment-1', 'agent-project', 'agent-candidate', 'agent-role', 1);
    $properties = [
        new PropertyMatchResult('p-license', 'LICENSE', 1, RequirementLevel::MANDATORY, PropertyOutcome::MATCH,
            'ACTIVE', 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, null, [], 'Mandatory qualification satisfied.', [], null),
        new PropertyMatchResult('p-rate', 'HOURLY_RATE', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE,
            40, 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Rate is negotiable.', [], null),
        new PropertyMatchResult('p-hours', 'WEEKLY_HOURS', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE,
            20, 'DECLARED', EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Hours are negotiable.', [], null),
    ];
    $matching = new MatchingResult(
        'agent-matching-run-1', '2026-12-27T09:00:00Z', '2026-12-27T08:59:00Z',
        str_repeat('c', 64), 'P1.1', $eligibility,
        $eligibility === Eligibility::ELIGIBLE ? AgreementReadiness::READY : AgreementReadiness::PENDING,
        $properties, [], [
            'requirementProfile' => ['id' => $requirements->profileId, 'version' => $requirements->version],
            'requirementProfileHash' => $requirementHash,
            'participantId' => $role->participantId,
            'roleAssignmentId' => $role->roleAssignmentId,
            'profileSnapshots' => ['PARTICIPANT' => ['id' => 'agent-profile-1', 'version' => 1]],
            'disclosureSnapshotId' => 'agent-disclosure-1',
            'disclosureGrantRevisions' => [['id' => 'agent-grant-1', 'revision' => 1]],
        ]
    );
    return [$role, $requirements, $matching];
}

/**
 * In-process test adapter for the documented agent tool contract.
 * It deliberately is not a production transport, identity boundary, or persistence layer.
 */
final class AgentScenarioHarness
{
    private ?NegotiationSession $session = null;
    private array $actorContext = ['actorId' => 'agent-project-principal', 'principalId' => 'agent-project-principal'];
    private readonly NegotiationEngine $negotiation;
    private readonly AgreementDraftComposer $composer;
    private readonly CompositionRuleSet $rules;

    public function __construct(
        private readonly RoleAssignment $role,
        private readonly RequirementProfile $requirements,
        private readonly MatchingResult $matching,
    ) {
        $clock = new FixedNegotiationClock(new DateTimeImmutable('2026-12-27T10:00:00Z'));
        $this->negotiation = new NegotiationEngine($clock, new TestAgentNegotiationDisclosureGuard());
        $this->composer = new AgreementDraftComposer();
        $this->rules = new CompositionRuleSet('AGENT-COMPOSITION', 1);
    }

    public function invokeAs(string $verifiedSubject, string $tool, array $arguments): array
    {
        $this->actorContext = match ($verifiedSubject) {
            'agent-candidate' => ['actorId' => 'agent-candidate', 'principalId' => 'agent-candidate'],
            'agent-project-principal' => ['actorId' => 'agent-project-principal', 'principalId' => 'agent-project-principal'],
            default => throw new DomainException('PPAM_IDENTITY_NOT_MAPPED'),
        };
        return $this->invoke($tool, $arguments);
    }

    public function invoke(string $tool, array $arguments): array
    {
        try {
            $result = match ($tool) {
                'ppam.negotiation.start' => $this->start($arguments),
                'ppam.negotiation.propose' => $this->propose($arguments),
                'ppam.negotiation.accept' => $this->accept($arguments),
                'ppam.negotiation.complete' => $this->complete($arguments),
                'ppam.draft.compose' => $this->compose($arguments),
                default => throw new DomainException('UNKNOWN_AGENT_TOOL'),
            };
            return ['ok' => true, 'tool' => $tool, 'result' => $result];
        } catch (Throwable $error) {
            return [
                'ok' => false,
                'tool' => $tool,
                'error' => [
                    'code' => $error instanceof DomainException ? 'DOMAIN_REJECTED' : 'HARNESS_ERROR',
                    'message' => $error->getMessage(),
                ],
            ];
        }
    }

    private function start(array $a): array
    {
        $this->keys($a, ['sessionId']);
        if ($this->session !== null) throw new DomainException('SESSION_ALREADY_STARTED');
        $this->session = $this->negotiation->startSession($a['sessionId'], 'agent-project-principal', $this->role, $this->requirements, $this->matching);
        return $this->sessionSummary();
    }

    private function propose(array $a): array
    {
        $this->keys($a, ['propertyId', 'value', 'expectedPropertyRevision', 'idempotencyKey']);
        $s = $this->session();
        $this->session = $this->negotiation->propose(
            $s, $a['propertyId'], $a['value'], $this->actorContext['actorId'], $this->actorContext['principalId'],
            $a['expectedPropertyRevision'], $a['idempotencyKey']
        );
        return $this->sessionSummary();
    }

    private function accept(array $a): array
    {
        $this->keys($a, ['propertyId', 'proposalRevision', 'expectedPropertyRevision', 'idempotencyKey']);
        $s = $this->session();
        $this->session = $this->negotiation->accept(
            $s, $a['propertyId'], $a['proposalRevision'], $this->actorContext['actorId'], $this->actorContext['principalId'],
            $a['expectedPropertyRevision'], $a['idempotencyKey']
        );
        return $this->sessionSummary();
    }

    private function complete(array $a): array
    {
        $this->keys($a, ['expectedSessionRevision', 'idempotencyKey']);
        $s = $this->session();
        $this->session = $this->negotiation->complete(
            $s, $this->actorContext['actorId'], $this->actorContext['principalId'], $a['expectedSessionRevision'], $a['idempotencyKey']
        );
        return $this->sessionSummary();
    }

    private function compose(array $a): array
    {
        $this->keys($a, ['draftId', 'draftVersion']);
        $s = $this->session();
        $snapshot = new DraftInclusionSnapshot('agent-inclusion-' . $a['draftVersion'], $s->sessionId, $a['draftVersion'], []);
        $draft = $this->composer->compose($a['draftId'], $a['draftVersion'], $s, $snapshot, $this->rules);
        return $draft->jsonSerialize();
    }

    private function session(): NegotiationSession
    {
        if ($this->session === null) throw new DomainException('SESSION_NOT_STARTED');
        return $this->session;
    }

    private function sessionSummary(): array
    {
        $s = $this->session();
        $replay = $s->replay();
        $properties = [];
        foreach ($replay->properties as $id => $state) {
            $properties[$id] = [
                'status' => $state->status->value,
                'revision' => $state->revision,
                'activeProposalRevision' => $state->activeProposalRevision,
                'agreedProposalRevision' => $state->agreedProposalRevision,
            ];
        }
        ksort($properties);
        return [
            'sessionId' => $s->sessionId,
            'status' => $replay->sessionStatus->value,
            'revision' => $replay->sessionRevision,
            'eventCount' => count($s->events),
            'matchingRunId' => $s->matchingRunId,
            'requirementProfile' => ['id' => $s->requirementProfileId, 'version' => $s->requirementProfileVersion, 'hash' => $s->requirementProfileHash],
            'properties' => $properties,
        ];
    }

    private function keys(array $arguments, array $required): void
    {
        foreach ($required as $key) {
            if (!array_key_exists($key, $arguments)) throw new DomainException('MISSING_ARGUMENT:' . $key);
        }
        foreach (array_keys($arguments) as $key) {
            if (!in_array($key, $required, true)) throw new DomainException('UNKNOWN_ARGUMENT:' . $key);
        }
    }}

function agentToolAssert(array $response, bool $ok, string $message): void
{
    agentScenarioAssert(($response['ok'] ?? null) === $ok, $message . ': ' . json_encode($response, JSON_UNESCAPED_SLASHES));
}

$tests = [];
$tests['P5-AGT-001 agent can complete a pinned negotiation and compose a complete draft'] = static function (): void {
    [$role, $requirements, $matching] = agentScenarioFixture();
    $h = new AgentScenarioHarness($role, $requirements, $matching);
    agentToolAssert($h->invoke('ppam.negotiation.start', ['sessionId' => 'agent-session-1']), true, 'start');
    agentToolAssert($h->invokeAs('agent-candidate', 'ppam.negotiation.propose', [
        'propertyId' => 'p-rate', 'value' => 30, 'expectedPropertyRevision' => 0, 'idempotencyKey' => 'agent-rate-propose',
    ]), true, 'propose rate');
    agentToolAssert($h->invokeAs('agent-project-principal', 'ppam.negotiation.accept', [
        'propertyId' => 'p-rate', 'proposalRevision' => 1, 'expectedPropertyRevision' => 1, 'idempotencyKey' => 'agent-rate-accept',
    ]), true, 'accept rate');
    agentToolAssert($h->invokeAs('agent-project-principal', 'ppam.negotiation.propose', [
        'propertyId' => 'p-hours', 'value' => 20, 'expectedPropertyRevision' => 0, 'idempotencyKey' => 'agent-hours-propose',
    ]), true, 'propose hours');
    agentToolAssert($h->invokeAs('agent-candidate', 'ppam.negotiation.accept', [
        'propertyId' => 'p-hours', 'proposalRevision' => 1, 'expectedPropertyRevision' => 1, 'idempotencyKey' => 'agent-hours-accept',
    ]), true, 'accept hours');
    $complete = $h->invokeAs('agent-project-principal', 'ppam.negotiation.complete', [
        'expectedSessionRevision' => 4, 'idempotencyKey' => 'agent-session-complete',
    ]);
    agentToolAssert($complete, true, 'complete session');
    agentScenarioAssert($complete['result']['status'] === NegotiationSessionStatus::COMPLETE->value, 'Session must be COMPLETE.');
    $draft = $h->invoke('ppam.draft.compose', ['draftId' => 'agent-draft-1', 'draftVersion' => 1]);
    agentToolAssert($draft, true, 'compose draft');
    agentScenarioAssert($draft['result']['status'] === AgreementDraftStatus::COMPLETE->value, 'Draft must be COMPLETE.');
    agentScenarioAssert(count($draft['result']['terms']) === 2, 'Draft must contain both contractual terms.');
    agentScenarioAssert(count($draft['result']['qualifications']) === 1, 'Draft must retain the mandatory qualification separately.');
};

$tests['P5-AGT-002 incomplete negotiation produces an inspectable incomplete draft'] = static function (): void {
    [$role, $requirements, $matching] = agentScenarioFixture();
    $h = new AgentScenarioHarness($role, $requirements, $matching);
    $h->invoke('ppam.negotiation.start', ['sessionId' => 'agent-session-2']);
    $h->invokeAs('agent-candidate', 'ppam.negotiation.propose', [
        'propertyId' => 'p-rate', 'value' => 30, 'expectedPropertyRevision' => 0, 'idempotencyKey' => 'incomplete-rate-propose',
    ]);
    $draft = $h->invoke('ppam.draft.compose', ['draftId' => 'agent-draft-2', 'draftVersion' => 1]);
    agentToolAssert($draft, true, 'compose incomplete draft');
    agentScenarioAssert($draft['result']['status'] === AgreementDraftStatus::INCOMPLETE->value, 'Unaccepted proposal must not complete a draft.');
    agentScenarioAssert(count($draft['result']['terms']) === 0, 'Unaccepted proposal must not become a draft term.');
};

$tests['P5-AGT-003 stale proposal revision is rejected with a stable failure envelope'] = static function (): void {
    [$role, $requirements, $matching] = agentScenarioFixture();
    $h = new AgentScenarioHarness($role, $requirements, $matching);
    $h->invoke('ppam.negotiation.start', ['sessionId' => 'agent-session-3']);
    $h->invokeAs('agent-candidate', 'ppam.negotiation.propose', [
        'propertyId' => 'p-rate', 'value' => 30, 'expectedPropertyRevision' => 0, 'idempotencyKey' => 'stale-rate-propose',
    ]);
    $response = $h->invokeAs('agent-project-principal', 'ppam.negotiation.accept', [
        'propertyId' => 'p-rate', 'proposalRevision' => 2, 'expectedPropertyRevision' => 1, 'idempotencyKey' => 'stale-rate-accept',
    ]);
    agentToolAssert($response, false, 'stale proposal must fail');
    agentScenarioAssert($response['error']['code'] === 'DOMAIN_REJECTED', 'Failure code must be stable.');
    agentScenarioAssert(str_contains($response['error']['message'], 'STALE_PROPOSAL_REVISION'), 'Failure must explain stale proposal revision.');
};

$tests['P5-AGT-004 identical retry is idempotent and does not append a duplicate event'] = static function (): void {
    [$role, $requirements, $matching] = agentScenarioFixture();
    $h = new AgentScenarioHarness($role, $requirements, $matching);
    $h->invoke('ppam.negotiation.start', ['sessionId' => 'agent-session-4']);
    $args = [
        'propertyId' => 'p-rate', 'value' => 30,
        'expectedPropertyRevision' => 0, 'idempotencyKey' => 'retry-rate-propose',
    ];
    $first = $h->invokeAs('agent-candidate', 'ppam.negotiation.propose', $args);
    $retry = $h->invoke('ppam.negotiation.propose', $args);
    agentToolAssert($first, true, 'first proposal');
    agentToolAssert($retry, true, 'proposal retry');
    agentScenarioAssert($first['result']['eventCount'] === 1 && $retry['result']['eventCount'] === 1, 'Retry must not append a duplicate event.');
};

$tests['P5-AGT-005 unknown tool and unknown argument are rejected'] = static function (): void {
    [$role, $requirements, $matching] = agentScenarioFixture();
    $h = new AgentScenarioHarness($role, $requirements, $matching);
    $unknownTool = $h->invokeAs('agent-project-principal', 'ppam.web.create', []);
    agentToolAssert($unknownTool, false, 'unknown tool');
    agentScenarioAssert($unknownTool['error']['message'] === 'UNKNOWN_AGENT_TOOL', 'Unknown tool must be explicit.');
    $unknownArg = $h->invoke('ppam.negotiation.start', ['sessionId' => 's', 'draftId' => 'injected-draft', 'draftVersion' => 99]);
    agentToolAssert($unknownArg, false, 'unknown argument');
    agentScenarioAssert(str_contains($unknownArg['error']['message'], 'UNKNOWN_ARGUMENT'), 'Unknown argument must be rejected.');
};

$tests['P5-AGT-006 each command accepts only its own documented arguments'] = static function (): void {
    [$role, $requirements, $matching] = agentScenarioFixture();
    $h = new AgentScenarioHarness($role, $requirements, $matching);
    $start = $h->invoke('ppam.negotiation.start', ['sessionId' => 'strict-args-session']);
    agentToolAssert($start, true, 'start with trusted project principal');
    $badDraft = $h->invoke('ppam.draft.compose', ['draftId' => 'strict-draft', 'draftVersion' => 1, 'principalId' => 'forged']);
    agentToolAssert($badDraft, false, 'draft command rejects negotiation identity fields');
    agentScenarioAssert(str_contains($badDraft['error']['message'], 'UNKNOWN_ARGUMENT'), 'Command-specific argument validation must be exact.');
};

$passed = 0;
$failed = 0;
foreach ($tests as $name => $test) {
    try { $test(); $passed++; echo "PASS {$name}\n"; }
    catch (Throwable $error) { $failed++; fwrite(STDERR, "FAIL {$name}\n  " . get_class($error) . ': ' . $error->getMessage() . "\n"); }
}
echo "\nP5 agent scenario result: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

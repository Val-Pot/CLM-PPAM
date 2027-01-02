<?php
declare(strict_types=1);

namespace PPAM;

enum NegotiationPropertyStatus: string
{
    case NOT_STARTED = 'NOT_STARTED';
    case PROPOSED = 'PROPOSED';
    case COUNTERPROPOSED = 'COUNTERPROPOSED';
    case AGREED = 'AGREED';
    case REJECTED = 'REJECTED';
    case WITHDRAWN = 'WITHDRAWN';
}

enum NegotiationSessionStatus: string
{
    case OPEN = 'OPEN';
    case COMPLETE = 'COMPLETE';
    case CANCELLED = 'CANCELLED';
    case CLOSED = 'CLOSED';
}

enum NegotiationAction: string
{
    case PROPOSE = 'PROPOSE';
    case COUNTERPROPOSE = 'COUNTERPROPOSE';
    case ACCEPT = 'ACCEPT';
    case REJECT = 'REJECT';
    case WITHDRAW = 'WITHDRAW';
    case REPROPOSE_PRIOR_TERM = 'REPROPOSE_PRIOR_TERM';
    case COMPLETE = 'SESSION_COMPLETE';
    case CANCEL = 'SESSION_CANCEL';
    case CLOSE = 'SESSION_CLOSE';
    case ADMIN_CLOSE = 'SESSION_ADMIN_CLOSE';
    case DRAFT_SCOPE = 'DRAFT_SCOPE';
}

interface NegotiationDisclosureGuard
{
    public function assertCanStart(
        MatchingResult $matchingResult,
        RoleAssignment $roleAssignment,
        RequirementProfile $requirements,
        \DateTimeImmutable $at,
    ): void;
}

interface NegotiationClock
{
    public function now(): \DateTimeImmutable;
}

final class SystemNegotiationClock implements NegotiationClock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}

final class FixedNegotiationClock implements NegotiationClock
{
    public function __construct(private \DateTimeImmutable $instant) {}

    public function now(): \DateTimeImmutable
    {
        return $this->instant;
    }

    public function set(\DateTimeImmutable $instant): void
    {
        $this->instant = $instant;
    }
}

final readonly class NegotiationAuthorityGrant
{
    /** @param list<NegotiationAction> $actions @param list<string> $propertyIds */
    public function __construct(
        public string $actorId,
        public string $principalId,
        public string $authorityReference,
        public array $actions,
        public array $propertyIds,
        public string $validFrom,
        public ?string $validUntil = null,
    ) {
        if ($actorId === '' || $principalId === '' || $actorId === $principalId || $authorityReference === '') {
            throw new DomainException('A representative authority grant requires distinct actor and principal identities and a reference.');
        }
        if ($actions === [] || !array_is_list($actions) || !array_is_list($propertyIds)) {
            throw new DomainException('Authority actions and property scope must be explicit lists.');
        }
        foreach ($actions as $action) if (!$action instanceof NegotiationAction) throw new DomainException('Invalid authority action.');
        foreach ($propertyIds as $propertyId) if (!is_string($propertyId) || $propertyId === '') throw new DomainException('Invalid authority property scope.');
        if (count($actions) !== count(array_unique(array_map(static fn(NegotiationAction $a): string => $a->value, $actions)))) throw new DomainException('Duplicate authority action.');
        if (count($propertyIds) !== count(array_unique($propertyIds))) throw new DomainException('Duplicate authority property scope.');
        $from = new \DateTimeImmutable($validFrom);
        if ($validUntil !== null && new \DateTimeImmutable($validUntil) <= $from) throw new DomainException('Authority validity interval must be positive.');
    }

    public function permits(string $actorId, string $principalId, NegotiationAction $action, ?string $propertyId, \DateTimeImmutable $at): bool
    {
        return $this->actorId === $actorId
            && $this->principalId === $principalId
            && in_array($action, $this->actions, true)
            && ($propertyId === null ? $this->propertyIds === [] : in_array($propertyId, $this->propertyIds, true))
            && new \DateTimeImmutable($this->validFrom) <= $at
            && ($this->validUntil === null || $at < new \DateTimeImmutable($this->validUntil));
    }
}

final readonly class NegotiationPropertyState
{
    public function __construct(
        public string $propertyId,
        public NegotiationPropertyStatus $status,
        public int $revision,
        public int $lastProposalRevision,
        public ?int $activeProposalRevision,
        public ?int $activeProposalSequence,
        public ?string $activeProposerPrincipalId,
        public mixed $activeValue,
        public ?string $activeValueHash,
        public mixed $agreedValue,
        public ?int $agreedProposalRevision,
    ) {}
}

final readonly class NegotiationEvent
{
    public function __construct(
        public int $sequence,
        public string $eventId,
        public NegotiationAction $type,
        public ?string $propertyId,
        public ?int $proposalRevision,
        public mixed $value,
        public ?string $valueHash,
        public string $actorId,
        public string $principalId,
        public ?string $authorityReference,
        public string $occurredAt,
        public ?string $reason,
        public ?int $targetSequence,
        public ?string $priorSessionId,
        public ?int $priorEventSequence,
        public int $expectedPropertyRevision,
        public string $idempotencyKey,
        public string $commandHash,
        public string $stateBefore,
        public string $stateAfter,
    ) {}
}

final readonly class NegotiationReplayResult
{
    /** @param array<string, NegotiationPropertyState> $properties */
    public function __construct(
        public array $properties,
        public NegotiationSessionStatus $sessionStatus,
        public int $sessionRevision,
    ) {}
}

final readonly class NegotiationSession
{
    /** @param list<NegotiationAuthorityGrant> $authorityGrants @param list<NegotiationEvent> $events */
    public function __construct(
        public string $sessionId,
        public string $projectId,
        public string $roleAssignmentId,
        public string $projectPrincipalId,
        public string $candidatePrincipalId,
        public string $matchingRunId,
        public string $matchingCreatedAt,
        public string $evaluationInstant,
        public string $matchingInputSnapshotHash,
        public string $requirementProfileId,
        public int $requirementProfileVersion,
        public string $requirementProfileHash,
        public string $roleTemplateId,
        public int $roleTemplateVersion,
        public array $profileSnapshotRefs,
        public string $disclosureSnapshotId,
        public array $disclosureGrantRevisions,
        public RequirementProfile $requirements,
        public MatchingResult $matchingResult,
        public RoleAssignment $roleAssignment,
        public array $authorityGrants,
        public ?string $priorSessionId,
        public array $events = [],
        public ?string $rankingRunId = null,
    ) {
        if ($sessionId === '' || $projectId === '' || $roleAssignmentId === '' || $projectPrincipalId === '' || $candidatePrincipalId === '' || $projectPrincipalId === $candidatePrincipalId) {
            throw new DomainException('Invalid negotiation session identity or principal parties.');
        }
        if (!array_is_list($authorityGrants) || !array_is_list($events)) throw new DomainException('Negotiation grants and events must be lists.');
        foreach ($authorityGrants as $grant) if (!$grant instanceof NegotiationAuthorityGrant) throw new DomainException('Invalid negotiation authority snapshot.');
        foreach ($events as $index => $event) {
            if (!$event instanceof NegotiationEvent || $event->sequence !== $index + 1) throw new DomainException('Negotiation events must be append-only and sequential.');
        }
    }

    public function replay(): NegotiationReplayResult
    {
        return NegotiationProjector::replay($this);
    }

    /**
     * Advisory diagnostics for the immutable MatchingResult pinned when the session starts.
     * These warnings identify evidence blockers that cannot be cleared inside this session.
     *
     * @return list<array{code:string,propertyId:string,evidenceState:string,recommendedAction:string,message:string}>
     */
    public function startupWarnings(): array
    {
        $matchingByProperty = [];
        foreach ($this->matchingResult->properties as $matchingProperty) {
            $matchingByProperty[$matchingProperty->propertyId] = $matchingProperty;
        }

        $warnings = [];
        foreach ($this->requirements->properties as $property) {
            if ($property->level !== RequirementLevel::CONTRACTUAL || !$property->evidenceRequired) continue;
            $propertyId = $property->definition->propertyId;
            $matchingProperty = $matchingByProperty[$propertyId] ?? null;
            $evidenceState = $matchingProperty?->evidenceState;
            if ($evidenceState === EvidenceState::VERIFIED) continue;

            $warnings[] = [
                'code' => 'REQUIRED_CONTRACTUAL_EVIDENCE_NOT_VERIFIED',
                'propertyId' => $propertyId,
                'evidenceState' => $evidenceState?->value ?? 'MISSING',
                'recommendedAction' => 'CANCEL_SESSION_CREATE_NEW_MATCHING_RUN_AND_REPROPOSE_PRIOR_TERMS',
                'message' => 'Required evidence is not VERIFIED in the MatchingRun pinned to this session. Evidence review cannot update this snapshot; cancel this session, create a new MatchingRun, start a new session, and re-propose previously agreed terms.',
            ];
        }
        return $warnings;
    }

    public function contextSnapshotHash(): string
    {
        $authorityGrants = array_map(static fn(NegotiationAuthorityGrant $grant): array => [
            'actorId' => $grant->actorId,
            'principalId' => $grant->principalId,
            'authorityReference' => $grant->authorityReference,
            'actions' => array_map(static fn(NegotiationAction $action): string => $action->value, $grant->actions),
            'propertyIds' => $grant->propertyIds,
            'validFrom' => $grant->validFrom,
            'validUntil' => $grant->validUntil,
        ], $this->authorityGrants);
        $payload = self::normalizeContextHashValue([
            'sessionId' => $this->sessionId,
            'projectId' => $this->projectId,
            'roleAssignmentId' => $this->roleAssignmentId,
            'projectPrincipalId' => $this->projectPrincipalId,
            'candidatePrincipalId' => $this->candidatePrincipalId,
            'matchingRunId' => $this->matchingRunId,
            'rankingRunId' => $this->rankingRunId,
            'matchingCreatedAt' => $this->matchingCreatedAt,
            'evaluationInstant' => $this->evaluationInstant,
            'matchingInputSnapshotHash' => $this->matchingInputSnapshotHash,
            'requirementProfileId' => $this->requirementProfileId,
            'requirementProfileVersion' => $this->requirementProfileVersion,
            'requirementProfileHash' => $this->requirementProfileHash,
            'roleTemplateId' => $this->roleTemplateId,
            'roleTemplateVersion' => $this->roleTemplateVersion,
            'profileSnapshotRefs' => $this->profileSnapshotRefs,
            'disclosureSnapshotId' => $this->disclosureSnapshotId,
            'disclosureGrantRevisions' => $this->disclosureGrantRevisions,
            'authorityGrants' => $authorityGrants,
        ]);
        return hash('sha256', json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /**
     * Hash format used by sessions persisted before RankingRun was pinned.
     * This is read-only compatibility: all legacy fields are still compared.
     */
    public function legacyContextSnapshotHash(): string
    {
        // Preserve the exact pre-rankingRunId hash contract. In particular,
        // authorityGrants were hashed as value objects by CanonicalJson;
        // mapping them to arrays would produce a different legacy digest.
        // Keep the legacy digest stable while avoiding reflection over grant objects.
        $authorityGrants = array_map(static fn(NegotiationAuthorityGrant $grant): array => [
            'actorId' => $grant->actorId,
            'principalId' => $grant->principalId,
            'authorityReference' => $grant->authorityReference,
            'actions' => $grant->actions,
            'propertyIds' => $grant->propertyIds,
            'validFrom' => $grant->validFrom,
            'validUntil' => $grant->validUntil,
        ], $this->authorityGrants);
        return CanonicalJson::hashLegacy([
            'sessionId' => $this->sessionId,
            'projectId' => $this->projectId,
            'roleAssignmentId' => $this->roleAssignmentId,
            'projectPrincipalId' => $this->projectPrincipalId,
            'candidatePrincipalId' => $this->candidatePrincipalId,
            'matchingRunId' => $this->matchingRunId,
            'matchingCreatedAt' => $this->matchingCreatedAt,
            'evaluationInstant' => $this->evaluationInstant,
            'matchingInputSnapshotHash' => $this->matchingInputSnapshotHash,
            'requirementProfileId' => $this->requirementProfileId,
            'requirementProfileVersion' => $this->requirementProfileVersion,
            'requirementProfileHash' => $this->requirementProfileHash,
            'roleTemplateId' => $this->roleTemplateId,
            'roleTemplateVersion' => $this->roleTemplateVersion,
            'profileSnapshotRefs' => $this->profileSnapshotRefs,
            'disclosureSnapshotId' => $this->disclosureSnapshotId,
            'disclosureGrantRevisions' => $this->disclosureGrantRevisions,
            'authorityGrants' => $authorityGrants,
        ]);
    }

    private static function normalizeContextHashValue(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (array_is_list($value)) return array_map(self::normalizeContextHashValue(...), $value);
        ksort($value);
        foreach ($value as $key => $item) $value[$key] = self::normalizeContextHashValue($item);
        return $value;
    }
}

final class NegotiationProjector
{
    public static function replay(NegotiationSession $session): NegotiationReplayResult
    {
        $properties = [];
        foreach ($session->requirements->properties as $requirement) {
            if ($requirement->level !== RequirementLevel::CONTRACTUAL) continue;
            $propertyId = $requirement->definition->propertyId;
            $properties[$propertyId] = new NegotiationPropertyState(
                $propertyId, NegotiationPropertyStatus::NOT_STARTED, 0, 0, null, null, null, null, null, null, null
            );
        }
        $status = NegotiationSessionStatus::OPEN;
        foreach ($session->events as $event) {
            if ($event->propertyId === null) {
                $status = match ($event->type) {
                    NegotiationAction::COMPLETE => NegotiationSessionStatus::COMPLETE,
                    NegotiationAction::CANCEL => NegotiationSessionStatus::CANCELLED,
                    NegotiationAction::CLOSE, NegotiationAction::ADMIN_CLOSE => NegotiationSessionStatus::CLOSED,
                    default => throw new DomainException('Property event is missing its property ID.'),
                };
                continue;
            }
            $old = $properties[$event->propertyId] ?? new NegotiationPropertyState(
                $event->propertyId, NegotiationPropertyStatus::NOT_STARTED, 0, 0, null, null, null, null, null, null, null
            );
            $proposalRevision = $event->proposalRevision ?? $old->lastProposalRevision;
            $next = match ($event->type) {
                NegotiationAction::PROPOSE, NegotiationAction::REPROPOSE_PRIOR_TERM => new NegotiationPropertyState(
                    $event->propertyId, NegotiationPropertyStatus::PROPOSED, $old->revision + 1, $proposalRevision,
                    $proposalRevision, $event->sequence, $event->principalId, $event->value, $event->valueHash, null, null
                ),
                NegotiationAction::COUNTERPROPOSE => new NegotiationPropertyState(
                    $event->propertyId, NegotiationPropertyStatus::COUNTERPROPOSED, $old->revision + 1, $proposalRevision,
                    $proposalRevision, $event->sequence, $event->principalId, $event->value, $event->valueHash, null, null
                ),
                NegotiationAction::ACCEPT => new NegotiationPropertyState(
                    $event->propertyId, NegotiationPropertyStatus::AGREED, $old->revision + 1, $old->lastProposalRevision,
                    null, null, null, null, null, $event->value, $proposalRevision
                ),
                NegotiationAction::REJECT => new NegotiationPropertyState(
                    $event->propertyId, NegotiationPropertyStatus::REJECTED, $old->revision + 1, $old->lastProposalRevision,
                    null, null, null, null, null, null, null
                ),
                NegotiationAction::WITHDRAW => new NegotiationPropertyState(
                    $event->propertyId, NegotiationPropertyStatus::WITHDRAWN, $old->revision + 1, $old->lastProposalRevision,
                    null, null, null, null, null, null, null
                ),
                default => throw new DomainException('Session event cannot carry a property ID.'),
            };
            $properties[$event->propertyId] = $next;
        }
        ksort($properties);
        return new NegotiationReplayResult($properties, $status, count($session->events));
    }
}

final class NegotiationEngine
{
    /**
     * Negotiated term values are validated scalars or SET lists. Hash their
     * canonical JSON directly; reflecting over arbitrary runtime values is
     * unnecessary at this domain boundary.
     */
    private static function termValueHash(mixed $value): string
    {
        if (!(is_string($value) || is_int($value) || is_float($value) || is_bool($value))
            && !(is_array($value) && array_is_list($value))) {
            throw new DomainException('Negotiated term value is not a scalar or list.');
        }
        // Match CanonicalJson's established numeric normalization: an exact
        // integral float hashes identically to the corresponding integer.
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            if (abs($value) > 9007199254740991) {
                throw new DomainException('Float integer exceeds the exact JSON integer range.');
            }
            $value = (int) $value;
        }
        return hash('sha256', json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    public function __construct(
        private readonly NegotiationClock $clock,
        private readonly NegotiationDisclosureGuard $disclosureGuard,
    ) {}

    /** @param list<NegotiationAuthorityGrant> $authorityGrants */
    public function startSession(
        string $sessionId,
        string $projectPrincipalId,
        RoleAssignment $roleAssignment,
        RequirementProfile $requirements,
        MatchingResult $matchingResult,
        array $authorityGrants = [],
        ?NegotiationSession $priorSession = null,
        ?string $rankingRunId = null,
        ?string $verifiedRequirementProfileHash = null,
    ): NegotiationSession {
        $candidatePrincipalId = $roleAssignment->participantId;
        if ($sessionId === '' || $projectPrincipalId === '' || $projectPrincipalId === $candidatePrincipalId) throw new DomainException('A session requires two distinct principal parties.');
        if ($requirements->projectId !== $roleAssignment->projectId
            || $requirements->roleTemplateId !== $roleAssignment->roleTemplateId
            || $requirements->roleTemplateVersion !== $roleAssignment->roleTemplateVersion) {
            throw new DomainException('Negotiation requirement snapshot does not match the role assignment.');
        }
        $refs = $matchingResult->inputRefs;
        if (($refs['participantId'] ?? null) !== $candidatePrincipalId
            || ($refs['roleAssignmentId'] ?? null) !== $roleAssignment->roleAssignmentId
            || ($refs['requirementProfile']['id'] ?? null) !== $requirements->profileId
            || ($refs['requirementProfile']['version'] ?? null) !== $requirements->version) {
            throw new DomainException('MatchingRun does not pin the supplied candidate, role assignment, or requirement profile.');
        }
        $pinnedHash = $refs['requirementProfileHash'] ?? null;
        if (!is_string($pinnedHash) || preg_match('/^[a-f0-9]{64}$/D', $pinnedHash) !== 1) {
            throw new DomainException('MatchingRun requirement profile content hash is invalid.');
        }
        $expectedHash = $pinnedHash;
        if ($verifiedRequirementProfileHash !== null) {
            // ApplicationBoundary loaded this MatchingRun from immutable PPAM
            // storage and LifecyclePersistence verified its row hash. Use its
            // trusted pin instead of repeating canonical object hashing in the
            // HTTP worker; direct engine callers still take the full path below.
            if (!hash_equals($pinnedHash, $verifiedRequirementProfileHash)) {
                throw new DomainException('MatchingRun requirement profile content does not match the verified stored snapshot.');
            }
        } else {
            $sorted = $requirements->properties;
            usort($sorted, static fn(RequirementProperty $a, RequirementProperty $b): int => strcmp($a->definition->propertyId, $b->definition->propertyId));
            $propertyProjection = static fn(RequirementProperty $property): array => [
                'definition' => [
                    'propertyId' => $property->definition->propertyId,
                    'version' => $property->definition->version,
                    'code' => $property->definition->code,
                    'valueType' => $property->definition->valueType,
                    'cardinality' => $property->definition->cardinality,
                    'allowedValues' => $property->definition->allowedValues,
                ],
                'level' => $property->level->value,
                'comparator' => $property->comparator->value,
                'constraint' => $property->constraint,
                'evidenceRequired' => $property->evidenceRequired,
                'negotiable' => $property->negotiable,
                'missingEligibility' => $property->missingEligibility->value,
                'unverifiedEligibility' => $property->unverifiedEligibility->value,
                'rejectedEligibility' => $property->rejectedEligibility->value,
            ];
            $profileHashPayload = [
                'profileId' => $requirements->profileId, 'version' => $requirements->version,
                'projectId' => $requirements->projectId, 'roleTemplateId' => $requirements->roleTemplateId,
                'roleTemplateVersion' => $requirements->roleTemplateVersion,
                'properties' => array_map($propertyProjection, $sorted),
            ];
            $expectedHash = CanonicalJson::hash($profileHashPayload);
            $legacyExpectedHash = CanonicalJson::hashLegacy($profileHashPayload);
            $legacyNumericSorted = $requirements->properties;
            usort($legacyNumericSorted, static fn(RequirementProperty $a, RequirementProperty $b): int =>
                $a->definition->propertyId <=> $b->definition->propertyId
            );
            $legacyNumericPayload = [...$profileHashPayload, 'properties' => array_map($propertyProjection, $legacyNumericSorted)];
            $legacyNumericHash = CanonicalJson::hash($legacyNumericPayload);
            $legacyNumericHashLegacy = CanonicalJson::hashLegacy($legacyNumericPayload);
            if (!hash_equals($expectedHash, $pinnedHash)
                && !hash_equals($legacyExpectedHash, $pinnedHash)
                && !hash_equals($legacyNumericHash, $pinnedHash)
                && !hash_equals($legacyNumericHashLegacy, $pinnedHash)) {
                throw new DomainException('MatchingRun requirement profile content does not match the supplied immutable requirement snapshot.');
            }
        }
        $resultsByProperty = [];
        foreach ($matchingResult->properties as $propertyResult) {
            if (!$propertyResult instanceof PropertyMatchResult || isset($resultsByProperty[$propertyResult->propertyId])) throw new DomainException('MatchingRun property results are invalid or duplicated.');
            $resultsByProperty[$propertyResult->propertyId] = $propertyResult;
        }
        foreach ($requirements->properties as $property) {
            $result = $resultsByProperty[$property->definition->propertyId] ?? null;
            if ($result === null || $result->definitionVersion !== $property->definition->version || $result->requirementLevel !== $property->level) {
                throw new DomainException('MatchingRun does not contain the exact property definition and policy snapshot.');
            }
        }
        foreach ($authorityGrants as $grant) if (!$grant instanceof NegotiationAuthorityGrant) throw new DomainException('Invalid authority grant.');
        $this->disclosureGuard->assertCanStart(
            $matchingResult,
            $roleAssignment,
            $requirements,
            $this->clock->now()->setTimezone(new \DateTimeZone('UTC')),
        );
        if ($priorSession !== null && (
            $priorSession->projectId !== $roleAssignment->projectId
            || $priorSession->candidatePrincipalId !== $candidatePrincipalId
            || $priorSession->projectPrincipalId !== $projectPrincipalId
            || $priorSession->roleAssignmentId !== $roleAssignment->roleAssignmentId
            || $priorSession->roleTemplateId !== $roleAssignment->roleTemplateId
            || $priorSession->roleTemplateVersion !== $roleAssignment->roleTemplateVersion
        )) {
            throw new DomainException('Prior session must belong to the same project, two principal parties, and role assignment context.');
        }
        return new NegotiationSession(
            $sessionId, $roleAssignment->projectId, $roleAssignment->roleAssignmentId, $projectPrincipalId, $candidatePrincipalId,
            $matchingResult->runId, $matchingResult->createdAt, $matchingResult->evaluationInstant, $matchingResult->inputSnapshotHash,
            $requirements->profileId, $requirements->version, $expectedHash, $requirements->roleTemplateId, $requirements->roleTemplateVersion,
            $refs['profileSnapshots'] ?? [], (string) ($refs['disclosureSnapshotId'] ?? ''),
            $refs['disclosureGrantRevisions'] ?? [], $requirements, $matchingResult, $roleAssignment, array_values($authorityGrants),
            $priorSession?->sessionId, [], $rankingRunId
        );
    }

    public function propose(NegotiationSession $session, string $propertyId, mixed $value, string $actorId, string $principalId, int $expectedPropertyRevision, string $idempotencyKey): NegotiationSession
    {
        return $this->propertyCommand($session, NegotiationAction::PROPOSE, $propertyId, $value, $actorId, $principalId, $expectedPropertyRevision, $idempotencyKey, null, null);
    }

    public function counterPropose(NegotiationSession $session, string $propertyId, mixed $value, string $actorId, string $principalId, int $expectedPropertyRevision, string $idempotencyKey): NegotiationSession
    {
        return $this->propertyCommand($session, NegotiationAction::COUNTERPROPOSE, $propertyId, $value, $actorId, $principalId, $expectedPropertyRevision, $idempotencyKey, null, null);
    }

    public function accept(NegotiationSession $session, string $propertyId, int $proposalRevision, string $actorId, string $principalId, int $expectedPropertyRevision, string $idempotencyKey): NegotiationSession
    {
        return $this->propertyCommand($session, NegotiationAction::ACCEPT, $propertyId, null, $actorId, $principalId, $expectedPropertyRevision, $idempotencyKey, $proposalRevision, null);
    }

    public function reject(NegotiationSession $session, string $propertyId, string $reason, string $actorId, string $principalId, int $expectedPropertyRevision, string $idempotencyKey): NegotiationSession
    {
        if (trim($reason) === '') throw new DomainException('A rejection reason is required.');
        return $this->propertyCommand($session, NegotiationAction::REJECT, $propertyId, null, $actorId, $principalId, $expectedPropertyRevision, $idempotencyKey, null, trim($reason));
    }

    public function withdraw(NegotiationSession $session, string $propertyId, string $actorId, string $principalId, int $expectedPropertyRevision, string $idempotencyKey): NegotiationSession
    {
        return $this->propertyCommand($session, NegotiationAction::WITHDRAW, $propertyId, null, $actorId, $principalId, $expectedPropertyRevision, $idempotencyKey, null, null);
    }

    public function reproposePriorTerm(NegotiationSession $session, NegotiationSession $priorSession, string $propertyId, string $actorId, string $principalId, int $expectedPropertyRevision, string $idempotencyKey): NegotiationSession
    {
        if ($session->priorSessionId === null || $session->priorSessionId !== $priorSession->sessionId) throw new DomainException('The new session does not explicitly reference this prior session.');
        $currentProperty = $this->contractualProperty($session, $propertyId);
        $priorProperty = $this->contractualProperty($priorSession, $propertyId);
        if ($currentProperty->definition->version !== $priorProperty->definition->version) {
            throw new DomainException('A prior term cannot cross PropertyDefinition versions; create a new proposal under the current definition.');
        }
        $priorState = $priorSession->replay()->properties[$propertyId] ?? null;
        if ($priorState === null || $priorState->status !== NegotiationPropertyStatus::AGREED || $priorState->agreedProposalRevision === null) {
            throw new DomainException('Only a previously agreed property can be explicitly re-proposed.');
        }
        $priorEvent = null;
        foreach ($priorSession->events as $event) {
            if ($event->propertyId === $propertyId && $event->type === NegotiationAction::ACCEPT && $event->proposalRevision === $priorState->agreedProposalRevision) $priorEvent = $event;
        }
        if ($priorEvent === null || $priorEvent->targetSequence === null) throw new DomainException('Prior agreement provenance is incomplete.');
        $priorProposal = $priorSession->events[$priorEvent->targetSequence - 1] ?? null;
        if ($priorProposal === null || $priorProposal->principalId !== $principalId) throw new DomainException('Only the original proposer may explicitly re-propose the prior term.');
        return $this->propertyCommand($session, NegotiationAction::REPROPOSE_PRIOR_TERM, $propertyId, $priorState->agreedValue, $actorId, $principalId, $expectedPropertyRevision, $idempotencyKey, null, null, $priorSession->sessionId, $priorProposal->sequence);
    }

    public function complete(NegotiationSession $session, string $actorId, string $principalId, int $expectedSessionRevision, string $idempotencyKey): NegotiationSession
    {
        return $this->sessionCommand($session, NegotiationAction::COMPLETE, $actorId, $principalId, $expectedSessionRevision, $idempotencyKey, null);
    }

    public function cancel(NegotiationSession $session, string $reason, string $actorId, string $principalId, int $expectedSessionRevision, string $idempotencyKey): NegotiationSession
    {
        if (trim($reason) === '') throw new DomainException('A cancellation reason is required.');
        return $this->sessionCommand($session, NegotiationAction::CANCEL, $actorId, $principalId, $expectedSessionRevision, $idempotencyKey, trim($reason));
    }

    public function close(NegotiationSession $session, string $reason, string $actorId, string $principalId, int $expectedSessionRevision, string $idempotencyKey): NegotiationSession
    {
        if (trim($reason) === '') throw new DomainException('A closure reason is required.');
        return $this->sessionCommand($session, NegotiationAction::CLOSE, $actorId, $principalId, $expectedSessionRevision, $idempotencyKey, trim($reason));
    }

    /**
     * Administrative closure is a distinct audited action. The application
     * boundary must authenticate an active PPAM project administrator before
     * calling this method; the administrator does not impersonate either party.
     */
    public function closeByAdministrator(NegotiationSession $session, string $adminActorId, int $expectedSessionRevision, string $reason, string $idempotencyKey): NegotiationSession
    {
        if (trim($adminActorId) === '' || trim($reason) === '' || trim($idempotencyKey) === '') {
            throw new DomainException('Administrative closure requires an administrator, reason and idempotency key.');
        }
        $payload = ['action' => NegotiationAction::ADMIN_CLOSE, 'sessionId' => $session->sessionId,
            'adminActorId' => $adminActorId, 'expectedRevision' => $expectedSessionRevision, 'reason' => trim($reason)];
        $commandHash = self::commandPayloadHash($payload);
        if ($existing = $this->idempotentReplay($session, $idempotencyKey, $commandHash)) return $existing;
        $this->assertOpen($session);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM complete stage: session-open');
        $replay = $session->replay();
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM complete stage: session-replayed');
        if ($expectedSessionRevision !== $replay->sessionRevision) {
            throw new DomainException('STALE_SESSION_REVISION: reload the session before retrying.');
        }
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        return $this->append($session, NegotiationAction::ADMIN_CLOSE, null, null, null, null,
            $adminActorId, $session->projectPrincipalId, 'PPAM_ADMIN', trim($reason), null, null, null,
            0, $idempotencyKey, $commandHash, $replay->sessionStatus->value,
            NegotiationSessionStatus::CLOSED->value, $now);
    }

    private function propertyCommand(
        NegotiationSession $session, NegotiationAction $action, string $propertyId, mixed $value, string $actorId, string $principalId,
        int $expectedRevision, string $idempotencyKey, ?int $proposalRevision, ?string $reason,
        ?string $priorSessionId = null, ?int $priorEventSequence = null
    ): NegotiationSession {
        $diagnostic = static function (string $stage): void {
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM property command: ' . $stage);
        };
        $diagnostic('start-' . $action->value);
        $property = $this->contractualProperty($session, $propertyId);
        $diagnostic('property-loaded');
        if ($property->definition->valueType === 'SET' && is_array($value) && array_is_list($value)) {
            sort($value, SORT_STRING);
        }
        $payload = compact('action', 'propertyId', 'value', 'actorId', 'principalId', 'expectedRevision', 'proposalRevision', 'reason', 'priorSessionId', 'priorEventSequence');
        $diagnostic('payload-ready');
        $commandHash = self::commandPayloadHash($payload);
        $diagnostic('command-hash-done');
        if ($existing = $this->idempotentReplay($session, $idempotencyKey, $commandHash)) return $existing;
        $diagnostic('replay-check-done');
        $this->assertOpen($session);
        $state = $session->replay()->properties[$propertyId] ?? new NegotiationPropertyState($propertyId, NegotiationPropertyStatus::NOT_STARTED, 0, 0, null, null, null, null, null, null, null);
        $diagnostic('state-loaded');
        if ($expectedRevision !== $state->revision) throw new DomainException('STALE_PROPERTY_REVISION: reload the property state before retrying.');
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $authority = $this->authorize($session, $actorId, $principalId, $action, $propertyId, $now);
        $proposal = null;
        $target = null;
        $eventValue = null;
        $valueHash = null;
        $stateBefore = $state->status->value;
        $stateAfter = $stateBefore;
        if ($action === NegotiationAction::PROPOSE) {
            if (!in_array($state->status, [NegotiationPropertyStatus::NOT_STARTED, NegotiationPropertyStatus::REJECTED, NegotiationPropertyStatus::WITHDRAWN], true)) throw new DomainException('A new proposal is allowed only for a not-started, rejected, or withdrawn property.');
            $this->validateTerm($property, $value);
            $diagnostic('term-validated');
            $proposal = $state->lastProposalRevision + 1;
            $eventValue = $value;
            $valueHash = self::termValueHash($value);
            $diagnostic('value-hash-done');
            $stateAfter = NegotiationPropertyStatus::PROPOSED->value;
        } elseif ($action === NegotiationAction::COUNTERPROPOSE) {
            if (!in_array($state->status, [NegotiationPropertyStatus::PROPOSED, NegotiationPropertyStatus::COUNTERPROPOSED], true) || $state->activeProposerPrincipalId === $principalId) throw new DomainException('Only the other principal may counter an active proposal.');
            $this->validateTerm($property, $value);
            $proposal = $state->lastProposalRevision + 1;
            $eventValue = $value;
            $valueHash = self::termValueHash($value);
            $target = $state->activeProposalSequence;
            $stateAfter = NegotiationPropertyStatus::COUNTERPROPOSED->value;
        } elseif ($action === NegotiationAction::ACCEPT) {
            if (!in_array($state->status, [NegotiationPropertyStatus::PROPOSED, NegotiationPropertyStatus::COUNTERPROPOSED], true) || $state->activeProposerPrincipalId === $principalId) throw new DomainException('Only the recipient of the active proposal may accept it.');
            if ($proposalRevision === null || $proposalRevision !== $state->activeProposalRevision) throw new DomainException('STALE_PROPOSAL_REVISION: acceptance must name the exact active proposal revision.');
            $proposalEvent = $session->events[$state->activeProposalSequence - 1] ?? null;
            if ($proposalEvent === null) throw new DomainException('Active proposal event is missing.');
            $proposal = $state->activeProposalRevision;
            $eventValue = $state->activeValue;
            $valueHash = $state->activeValueHash;
            $target = $state->activeProposalSequence;
            $stateAfter = NegotiationPropertyStatus::AGREED->value;
        } elseif ($action === NegotiationAction::REJECT) {
            if (!in_array($state->status, [NegotiationPropertyStatus::PROPOSED, NegotiationPropertyStatus::COUNTERPROPOSED], true) || $state->activeProposerPrincipalId === $principalId) throw new DomainException('Only the recipient of the active proposal may reject it.');
            $proposal = $state->activeProposalRevision;
            $eventValue = $state->activeValue;
            $valueHash = $state->activeValueHash;
            $target = $state->activeProposalSequence;
            $stateAfter = NegotiationPropertyStatus::REJECTED->value;
        } elseif ($action === NegotiationAction::WITHDRAW) {
            if (!in_array($state->status, [NegotiationPropertyStatus::PROPOSED, NegotiationPropertyStatus::COUNTERPROPOSED], true) || $state->activeProposerPrincipalId !== $principalId) throw new DomainException('Only the principal who made the active proposal may withdraw it.');
            $proposal = $state->activeProposalRevision;
            $eventValue = $state->activeValue;
            $valueHash = $state->activeValueHash;
            $target = $state->activeProposalSequence;
            $stateAfter = NegotiationPropertyStatus::WITHDRAWN->value;
        } elseif ($action === NegotiationAction::REPROPOSE_PRIOR_TERM) {
            if ($state->status !== NegotiationPropertyStatus::NOT_STARTED) throw new DomainException('A prior term can be re-proposed only before this property has current-session events.');
            $this->validateTerm($property, $value);
            $proposal = $state->lastProposalRevision + 1;
            $eventValue = $value;
            $valueHash = self::termValueHash($value);
            $stateAfter = NegotiationPropertyStatus::PROPOSED->value;
        } else {
            throw new DomainException('Unsupported property negotiation action.');
        }
        $diagnostic('append-start');
        return $this->append($session, $action, $propertyId, $proposal, $eventValue, $valueHash, $actorId, $principalId, $authority, $reason, $target, $priorSessionId, $priorEventSequence, $expectedRevision, $idempotencyKey, $commandHash, $stateBefore, $stateAfter, $now);
    }

    private function sessionCommand(NegotiationSession $session, NegotiationAction $action, string $actorId, string $principalId, int $expectedRevision, string $idempotencyKey, ?string $reason): NegotiationSession
    {
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM complete stage: payload-start');
        $payload = compact('action', 'actorId', 'principalId', 'expectedRevision', 'reason');
        $commandHash = self::commandPayloadHash($payload);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM complete stage: payload-hashed');
        if ($existing = $this->idempotentReplay($session, $idempotencyKey, $commandHash)) return $existing;
        $this->assertOpen($session);
        $replay = $session->replay();
        if ($expectedRevision !== $replay->sessionRevision) throw new DomainException('STALE_SESSION_REVISION: reload the session before retrying.');
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $authority = $this->authorize($session, $actorId, $principalId, $action, null, $now);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM complete stage: authorized');
        if ($action === NegotiationAction::COMPLETE) {
            if ($session->matchingResult->eligibility !== Eligibility::ELIGIBLE) throw new DomainException('Session cannot complete until all mandatory qualifications are ELIGIBLE.');
            $matchingByProperty = [];
            foreach ($session->matchingResult->properties as $matchingProperty) {
                $matchingByProperty[$matchingProperty->propertyId] = $matchingProperty;
            }
            foreach ($session->requirements->properties as $property) {
                if ($property->level !== RequirementLevel::CONTRACTUAL) continue;
                $propertyId = $property->definition->propertyId;
                $state = $replay->properties[$propertyId] ?? null;
                if ($state === null || $state->status !== NegotiationPropertyStatus::AGREED) {
                    throw new DomainException('Session cannot complete while a contractual property is not AGREED.');
                }
                $matchingProperty = $matchingByProperty[$propertyId] ?? null;
                if ($property->evidenceRequired
                    && ($matchingProperty === null || $matchingProperty->evidenceState !== EvidenceState::VERIFIED)) {
                    throw new DomainException('Session cannot complete while required contractual evidence is not VERIFIED.');
                }
            }
        }
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM complete stage: before-append');
        $next = $this->append($session, $action, null, null, null, null, $actorId, $principalId, $authority, $reason, null, null, null, 0, $idempotencyKey, $commandHash, $replay->sessionStatus->value, match ($action) {
            NegotiationAction::COMPLETE => NegotiationSessionStatus::COMPLETE->value,
            NegotiationAction::CANCEL => NegotiationSessionStatus::CANCELLED->value,
            NegotiationAction::CLOSE => NegotiationSessionStatus::CLOSED->value,
            default => throw new DomainException('Unsupported session action.'),
        }, $now);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM complete stage: append-built');
        return $next;
    }

    private function append(
        NegotiationSession $session, NegotiationAction $action, ?string $propertyId, ?int $proposalRevision, mixed $value, ?string $valueHash,
        string $actorId, string $principalId, ?string $authority, ?string $reason, ?int $targetSequence, ?string $priorSessionId,
        ?int $priorEventSequence, int $expectedPropertyRevision, string $idempotencyKey, string $commandHash, string $stateBefore, string $stateAfter,
        \DateTimeImmutable $occurredAt
    ): NegotiationSession {
        if ($idempotencyKey === '' || trim($idempotencyKey) !== $idempotencyKey) throw new DomainException('A non-empty normalized idempotency key is required.');
        $occurredAt = $occurredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        if ($session->events !== [] && new \DateTimeImmutable($occurredAt) < new \DateTimeImmutable($session->events[array_key_last($session->events)]->occurredAt)) {
            throw new DomainException('Negotiation event time cannot move backwards.');
        }
        $sequence = count($session->events) + 1;
        $event = new NegotiationEvent(
            $sequence, $session->sessionId . ':event:' . $sequence, $action, $propertyId, $proposalRevision, $value, $valueHash,
            $actorId, $principalId, $authority, $occurredAt, $reason, $targetSequence, $priorSessionId, $priorEventSequence,
            $expectedPropertyRevision, $idempotencyKey, $commandHash, $stateBefore, $stateAfter
        );
        return new NegotiationSession(
            $session->sessionId, $session->projectId, $session->roleAssignmentId, $session->projectPrincipalId, $session->candidatePrincipalId,
            $session->matchingRunId, $session->matchingCreatedAt, $session->evaluationInstant, $session->matchingInputSnapshotHash,
            $session->requirementProfileId, $session->requirementProfileVersion, $session->requirementProfileHash,
            $session->roleTemplateId, $session->roleTemplateVersion, $session->profileSnapshotRefs, $session->disclosureSnapshotId,
            $session->disclosureGrantRevisions, $session->requirements, $session->matchingResult, $session->roleAssignment,
            $session->authorityGrants, $session->priorSessionId, [...$session->events, $event], $session->rankingRunId
        );
    }

    private function authorize(NegotiationSession $session, string $actorId, string $principalId, NegotiationAction $action, ?string $propertyId, \DateTimeImmutable $at): ?string
    {
        if (!in_array($principalId, [$session->projectPrincipalId, $session->candidatePrincipalId], true) || $actorId === '' || $principalId === '') {
            throw new DomainException('Actor must act for one of the two session principals.');
        }
        if ($actorId === $principalId) return null;
        foreach ($session->authorityGrants as $grant) {
            if ($grant->permits($actorId, $principalId, $action, $propertyId, $at)) return $grant->authorityReference;
        }
        throw new DomainException('Actor has no valid authority to act for this principal, action, and property.');
    }

    private function contractualProperty(NegotiationSession $session, string $propertyId): RequirementProperty
    {
        foreach ($session->requirements->properties as $property) {
            if ($property->definition->propertyId === $propertyId && $property->level === RequirementLevel::CONTRACTUAL) return $property;
        }
        throw new DomainException('Only CONTRACTUAL properties are negotiable in P3.');
    }

    private function validateTerm(RequirementProperty $property, mixed $value): void
    {
        $definition = $property->definition;
        $validType = match ($definition->valueType) {
            'DECIMAL' => DecimalExact::isSupported($value),
            'INTEGER' => is_int($value),
            'STRING' => is_string($value),
            'BOOLEAN' => is_bool($value),
            'ENUM' => is_string($value) && ($definition->allowedValues === [] || in_array($value, $definition->allowedValues, true)),
            'SET' => is_array($value) && array_is_list($value) && count($value) === count(array_unique($value)) && array_reduce($value, static fn(bool $ok, mixed $v): bool => $ok && is_string($v) && ($definition->allowedValues === [] || in_array($v, $definition->allowedValues, true)), true),
            default => false,
        };
        if (!$validType) throw new DomainException('Negotiated value does not match the exact PropertyDefinition type.');
        $constraint = $property->constraint;
        $matches = match ($property->comparator) {
            Comparator::MIN => is_numeric($value) && DecimalExact::compare($value, $constraint['min']) >= 0,
            Comparator::MAX => is_numeric($value) && DecimalExact::compare($value, $constraint['max']) <= 0,
            Comparator::RANGE => is_numeric($value) && DecimalExact::compare($value, $constraint['min']) >= 0 && DecimalExact::compare($value, $constraint['max']) <= 0,
            Comparator::EXACT => match ($definition->valueType) {
                'INTEGER' => is_int($value) && is_int($constraint['value']) && $value === $constraint['value'],
                'DECIMAL' => DecimalExact::equals($value, $constraint['value']),
                'SET' => is_array($value) && is_array($constraint['value'])
                    && self::sameStringSet($value, $constraint['value']),
                default => $value === $constraint['value'],
            },
            Comparator::ANY_OF => is_array($value) && array_intersect($value, $constraint['values']) !== [],
            Comparator::ALL_OF => is_array($value) && array_diff($constraint['values'], $value) === [],
        };
        if (!$matches) throw new DomainException('Negotiated value does not satisfy the pinned contractual requirement.');
    }

    private static function sameStringSet(array $left, array $right): bool
    {
        if (!array_is_list($left) || !array_is_list($right)) return false;
        foreach ([$left, $right] as $items) {
            if (array_reduce($items, static fn(bool $ok, mixed $item): bool => $ok && is_string($item), true) === false) return false;
        }
        sort($left, SORT_STRING);
        sort($right, SORT_STRING);
        return $left === $right;
    }

    private function assertOpen(NegotiationSession $session): void
    {
        if ($session->replay()->sessionStatus !== NegotiationSessionStatus::OPEN) throw new DomainException('Negotiation session is not OPEN.');
    }

    private static function commandPayloadHash(array $payload): string
    {
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if ($value instanceof \BackedEnum) return $value->value;
            if (!is_array($value)) return $value;
            if (array_is_list($value)) return array_map($normalize, $value);
            ksort($value);
            foreach ($value as $key => $item) $value[$key] = $normalize($item);
            return $value;
        };
        return hash('sha256', json_encode(
            $normalize($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    private function idempotentReplay(NegotiationSession $session, string $key, string $commandHash): ?NegotiationSession
    {
        if ($key === '') throw new DomainException('An idempotency key is required.');
        foreach ($session->events as $event) {
            if ($event->idempotencyKey !== $key) continue;
            if (!hash_equals($event->commandHash, $commandHash)) throw new DomainException('IDEMPOTENCY_KEY_REUSED: the key already belongs to a different command.');
            return $session;
        }
        return null;
    }
}

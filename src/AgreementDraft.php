<?php
declare(strict_types=1);

namespace PPAM;

enum DraftInclusionAction: string
{
    case INCLUDE = 'INCLUDE';
    case EXCLUDE = 'EXCLUDE';
}

enum AgreementDraftStatus: string
{
    case COMPLETE = 'COMPLETE';
    case INCOMPLETE = 'INCOMPLETE';
}

final readonly class DraftInclusionDecision
{
    public function __construct(
        public string $sessionId,
        public string $propertyId,
        public int $definitionVersion,
        public DraftInclusionAction $decision,
        public int $decisionRevision,
        public string $actorId,
        public string $principalId,
        public ?string $authorityReference,
        public string $decidedAt,
        public ?string $reason = null,
        public string $sourcePolicy = 'EXPLICIT_PROJECT_SIDE_DECISION',
        public int $draftRevision = 1,
    ) {
        if ($sessionId === '' || $propertyId === '' || $definitionVersion < 1 || $decisionRevision < 1
            || $actorId === '' || $principalId === '' || $decidedAt === '' || $sourcePolicy === '' || $draftRevision < 1) {
            throw new DomainException('Invalid draft inclusion decision identity or metadata.');
        }
        new \DateTimeImmutable($decidedAt);
        if ($decision === DraftInclusionAction::EXCLUDE && trim((string) $reason) === '') {
            throw new DomainException('An EXCLUDE decision requires a reason.');
        }
        if ($actorId !== $principalId && trim((string) $authorityReference) === '') {
            throw new DomainException('A representative inclusion decision requires an authority reference.');
        }
    }
}

final readonly class DraftInclusionSnapshot
{
    public int $draftVersion;

    /** @param list<DraftInclusionDecision> $decisions */
    public function __construct(
        public string $snapshotId,
        public string $sessionId,
        public int $revision,
        public array $decisions,
        ?int $draftVersion = null,
    ) {
        $this->draftVersion = $draftVersion ?? $revision;
        if ($snapshotId === '' || $sessionId === '' || $revision < 1 || $this->draftVersion < 1 || !array_is_list($decisions)) {
            throw new DomainException('Invalid draft inclusion snapshot.');
        }
        $seen = [];
        foreach ($decisions as $decision) {
            if (!$decision instanceof DraftInclusionDecision || $decision->sessionId !== $sessionId || $decision->draftRevision !== $this->draftVersion) {
                throw new DomainException('Draft inclusion decision is outside the pinned session or draft version.');
            }
            if (isset($seen[$decision->propertyId])) throw new DomainException('A draft inclusion snapshot may contain only one effective decision per property.');
            $seen[$decision->propertyId] = true;
        }
    }

    public function hash(): string
    {
        $decisions = array_map(static fn(DraftInclusionDecision $decision): array => [
            'sessionId' => $decision->sessionId,
            'propertyId' => $decision->propertyId,
            'definitionVersion' => $decision->definitionVersion,
            'decision' => $decision->decision->value,
            'decisionRevision' => $decision->decisionRevision,
            'actorId' => $decision->actorId,
            'principalId' => $decision->principalId,
            'authorityReference' => $decision->authorityReference,
            'decidedAt' => $decision->decidedAt,
            'reason' => $decision->reason,
            'sourcePolicy' => $decision->sourcePolicy,
            'draftRevision' => $decision->draftRevision,
        ], $this->decisions);
        usort($decisions, static fn(array $a, array $b): int => $a['propertyId'] <=> $b['propertyId']);
        // Hash only the explicit wire representation. Reflecting readonly decision
        // objects here can recurse through enum/DateTime internals under PHP 8.2.
        return CanonicalJson::hashLegacy(['snapshotId' => $this->snapshotId, 'sessionId' => $this->sessionId,
            'revision' => $this->revision, 'draftVersion' => $this->draftVersion, 'decisions' => $decisions]);
    }

    public function decisionFor(string $propertyId): ?DraftInclusionDecision
    {
        foreach ($this->decisions as $decision) if ($decision->propertyId === $propertyId) return $decision;
        return null;
    }
}

final readonly class CompositionRuleSet
{
    public function __construct(public string $ruleSetId, public int $version)
    {
        if ($ruleSetId === '' || $version < 1) throw new DomainException('Invalid composition rule-set identity.');
    }

    public function hash(): string
    {
        return CanonicalJson::hash(['ruleSetId' => $this->ruleSetId, 'version' => $this->version, 'contractual' => 'REQUIRED_INCLUDE', 'mandatory' => 'QUALIFICATION_ONLY', 'other' => 'EXPLICIT_INCLUDE_ONLY']);
    }
}

final readonly class AgreementDraftTerm
{
    public function __construct(
        public string $propertyId,
        public string $propertyCode,
        public int $definitionVersion,
        public mixed $value,
        public string $displayValue,
        public RequirementLevel $requirementLevel,
        public int $acceptedProposalRevision,
        public string $valueHash,
        public int $proposalEventSequence,
        public string $proposalEventId,
        public int $acceptanceEventSequence,
        public string $acceptanceEventId,
        public string $proposerPrincipalId,
        public string $acceptingPrincipalId,
        public string $valueOrigin,
        public array $sourceAssignment,
        public ?array $evidence,
        public string $inclusionPolicy,
        public ?array $inclusionDecision,
    ) {}
}

final readonly class AgreementDraftSupplemental implements \JsonSerializable
{
    public function __construct(
        public string $propertyId,
        public string $propertyCode,
        public int $definitionVersion,
        public RequirementLevel $requirementLevel,
        public mixed $value,
        public string $displayValue,
        public PropertyOutcome $outcome,
        public EvidenceState $evidenceState,
        public ?array $sourceAssignment,
        public ?array $evidence,
        public array $inclusionDecision,
    ) {}

    public function jsonSerialize(): array
    {
        return [
            'propertyId' => $this->propertyId,
            'propertyCode' => $this->propertyCode,
            'definitionVersion' => $this->definitionVersion,
            'requirementLevel' => $this->requirementLevel->value,
            'value' => $this->value,
            'displayValue' => $this->displayValue,
            'outcome' => $this->outcome->value,
            'evidenceState' => $this->evidenceState->value,
            'sourceAssignment' => $this->sourceAssignment,
            'evidence' => $this->evidence,
            'inclusionDecision' => $this->inclusionDecision,
            'bindingNotice' => 'Supplemental disclosed information; not a negotiated contractual term.',
        ];
    }
}

final readonly class AgreementDraftQualification
{
    public function __construct(
        public string $propertyId,
        public string $propertyCode,
        public int $definitionVersion,
        public PropertyOutcome $outcome,
        public string $status,
        public mixed $resolvedValue,
        public EvidenceState $evidenceState,
        public ?array $sourceAssignment,
        public ?array $evidence,
        public array $reasonCodes,
        public string $explanation,
    ) {}
}

final readonly class AgreementDraftIssue
{
    public function __construct(
        public string $propertyId,
        public string $propertyCode,
        public string $code,
        public string $message,
        public string $severity = 'BLOCKING',
    ) {}
}

final readonly class AgreementDraftResult implements \JsonSerializable
{
    /** @param list<AgreementDraftTerm> $terms @param list<AgreementDraftQualification> $qualifications @param list<AgreementDraftIssue> $unresolved @param list<AgreementDraftIssue> $validationErrors @param list<AgreementDraftIssue> $warnings */
    public function __construct(
        public string $draftId,
        public int $draftVersion,
        public AgreementDraftStatus $status,
        public string $sessionId,
        public string $matchingRunId,
        public string $requirementProfileId,
        public int $requirementProfileVersion,
        public string $requirementProfileHash,
        public string $roleTemplateId,
        public int $roleTemplateVersion,
        public string $inclusionSnapshotId,
        public int $inclusionSnapshotRevision,
        public string $inclusionSnapshotHash,
        public string $compositionRuleSetId,
        public int $compositionRuleSetVersion,
        public string $compositionRuleSetHash,
        public string $projectId,
        public string $roleAssignmentId,
        public string $projectPrincipalId,
        public string $candidatePrincipalId,
        public string $contentHash,
        public array $terms,
        public array $supplemental,
        public array $qualifications,
        public array $unresolved,
        public array $validationErrors,
        public array $warnings,
    ) {}

    public function jsonSerialize(): array
    {
        // Return an explicit wire DTO. Do not let json_encode recursively reflect
        // readonly domain objects/enums in the long-lived PHP 8.2 HTTP worker.
        $terms = array_map(static fn(AgreementDraftTerm $term): array => [
            'propertyId' => $term->propertyId,
            'propertyCode' => $term->propertyCode,
            'definitionVersion' => $term->definitionVersion,
            'value' => $term->value,
            'displayValue' => $term->displayValue,
            'requirementLevel' => $term->requirementLevel->value,
            'acceptedProposalRevision' => $term->acceptedProposalRevision,
            'valueHash' => $term->valueHash,
            'proposalEventSequence' => $term->proposalEventSequence,
            'proposalEventId' => $term->proposalEventId,
            'acceptanceEventSequence' => $term->acceptanceEventSequence,
            'acceptanceEventId' => $term->acceptanceEventId,
            'proposerPrincipalId' => $term->proposerPrincipalId,
            'acceptingPrincipalId' => $term->acceptingPrincipalId,
            'valueOrigin' => $term->valueOrigin,
            'sourceAssignment' => $term->sourceAssignment,
            'evidence' => $term->evidence,
            'inclusionPolicy' => $term->inclusionPolicy,
            'inclusionDecision' => $term->inclusionDecision,
        ], $this->terms);
        $qualifications = array_map(static fn(AgreementDraftQualification $item): array => [
            'propertyId' => $item->propertyId,
            'propertyCode' => $item->propertyCode,
            'definitionVersion' => $item->definitionVersion,
            'outcome' => $item->outcome->value,
            'status' => $item->status,
            'resolvedValue' => $item->resolvedValue,
            'evidenceState' => $item->evidenceState->value,
            'sourceAssignment' => $item->sourceAssignment,
            'evidence' => $item->evidence,
            'reasonCodes' => $item->reasonCodes,
            'explanation' => $item->explanation,
        ], $this->qualifications);
        $issues = static fn(array $items): array => array_map(static fn(AgreementDraftIssue $issue): array => [
            'propertyId' => $issue->propertyId,
            'propertyCode' => $issue->propertyCode,
            'code' => $issue->code,
            'message' => $issue->message,
            'severity' => $issue->severity,
        ], $items);

        return [
            'draftId' => $this->draftId, 'draftVersion' => $this->draftVersion, 'status' => $this->status->value,
            'sessionId' => $this->sessionId, 'matchingRunId' => $this->matchingRunId,
            'requirementProfile' => ['id' => $this->requirementProfileId, 'version' => $this->requirementProfileVersion, 'hash' => $this->requirementProfileHash],
            'roleTemplate' => ['id' => $this->roleTemplateId, 'version' => $this->roleTemplateVersion],
            'draftInclusionSnapshot' => ['id' => $this->inclusionSnapshotId, 'revision' => $this->inclusionSnapshotRevision, 'hash' => $this->inclusionSnapshotHash],
            'compositionRuleSet' => ['id' => $this->compositionRuleSetId, 'version' => $this->compositionRuleSetVersion, 'hash' => $this->compositionRuleSetHash],
            'projectId' => $this->projectId, 'roleAssignmentId' => $this->roleAssignmentId,
            'projectPrincipalId' => $this->projectPrincipalId, 'candidatePrincipalId' => $this->candidatePrincipalId,
            'contentHash' => $this->contentHash, 'terms' => $terms, 'supplemental' => $this->supplemental, 'qualifications' => $qualifications,
            'unresolved' => $issues($this->unresolved), 'validationErrors' => $issues($this->validationErrors), 'warnings' => $issues($this->warnings),
            'bindingNotice' => 'Non-binding PPAM draft. Not signed, legally validated, or registered in CLM.',
        ];
    }
}

final class AgreementDraftComposer
{
    public function compose(
        string $draftId,
        int $draftVersion,
        NegotiationSession $session,
        DraftInclusionSnapshot $inclusionSnapshot,
        CompositionRuleSet $rules,
    ): AgreementDraftResult {
        if ($draftId === '' || $draftVersion < 1) throw new DomainException('Draft ID and positive version are required.');
        if ($inclusionSnapshot->sessionId !== $session->sessionId || $inclusionSnapshot->draftVersion !== $draftVersion) throw new DomainException('Draft inclusion snapshot belongs to another negotiation session or draft version.');

        $requirements = [];
        foreach ($session->requirements->properties as $requirement) $requirements[$requirement->definition->propertyId] = $requirement;
        $matching = [];
        foreach ($session->matchingResult->properties as $result) {
            if (!$result instanceof PropertyMatchResult || isset($matching[$result->propertyId])) throw new DomainException('Matching result contains invalid or duplicate property results.');
            $matching[$result->propertyId] = $result;
        }

        self::diagnostic('compose-before-session-replay');
        $replay = $session->replay();
        self::diagnostic('compose-after-session-replay');
        $terms = [];
        $supplemental = [];
        $qualifications = [];
        $unresolved = [];
        $errors = [];
        $warnings = [];

        self::diagnostic('compose-before-inclusion-decisions');
        foreach ($inclusionSnapshot->decisions as $decision) {
            $requirement = $requirements[$decision->propertyId] ?? null;
            if ($requirement === null) {
                $errors[] = new AgreementDraftIssue($decision->propertyId, $decision->propertyId, 'INCLUSION_PROPERTY_OUT_OF_SCOPE', 'Draft inclusion decision references a property outside the pinned requirement profile.');
                continue;
            }
            if ($decision->definitionVersion !== $requirement->definition->version) {
                $errors[] = new AgreementDraftIssue($decision->propertyId, $requirement->definition->code, 'INCLUSION_DEFINITION_VERSION_MISMATCH', 'Draft inclusion decision does not reference the exact pinned PropertyDefinition version.');
            }
            if ($decision->principalId !== $session->projectPrincipalId) {
                $errors[] = new AgreementDraftIssue($decision->propertyId, $requirement->definition->code, 'INCLUSION_NOT_PROJECT_SIDE', 'Only the project-side principal may select non-contractual draft scope.');
            } elseif ($decision->actorId !== $decision->principalId) {
                $authorized = false;
                foreach ($session->authorityGrants as $grant) {
                    if ($grant->permits(
                        $decision->actorId,
                        $decision->principalId,
                        NegotiationAction::DRAFT_SCOPE,
                        $decision->propertyId,
                        new \DateTimeImmutable($decision->decidedAt),
                    ) && hash_equals($grant->authorityReference, (string) $decision->authorityReference)) {
                        $authorized = true;
                        break;
                    }
                }
                if (!$authorized) {
                    $errors[] = new AgreementDraftIssue($decision->propertyId, $requirement->definition->code, 'INCLUSION_AUTHORITY_NOT_VERIFIED', 'The representative inclusion decision is not backed by a matching, current, property-scoped authority grant pinned to this negotiation session.');
                }
            }
            if ($requirement->level === RequirementLevel::CONTRACTUAL) {
                $errors[] = new AgreementDraftIssue($decision->propertyId, $requirement->definition->code, 'CONTRACTUAL_INCLUSION_OVERRIDE_FORBIDDEN', 'CONTRACTUAL inclusion is mandatory policy and cannot be overridden by a discretionary decision.');
            }
            if ($requirement->level === RequirementLevel::MANDATORY) {
                $errors[] = new AgreementDraftIssue($decision->propertyId, $requirement->definition->code, 'MANDATORY_INCLUSION_OVERRIDE_FORBIDDEN', 'MANDATORY properties belong to the qualification section and cannot be selected as negotiated terms.');
            }
            if ($decision->draftRevision !== $draftVersion) {
                $errors[] = new AgreementDraftIssue($decision->propertyId, $requirement->definition->code, 'INCLUSION_DRAFT_REVISION_MISMATCH', 'Inclusion decision does not target this draft version.');
            }
        }

        self::diagnostic('compose-before-requirement-loop');
        foreach ($session->requirements->properties as $requirement) {
            self::diagnostic('requirement-enter-' . $requirement->definition->propertyId);
            $definition = $requirement->definition;
            $propertyId = $definition->propertyId;
            $result = $matching[$propertyId] ?? null;
            if ($result === null || $result->definitionVersion !== $definition->version || $result->requirementLevel !== $requirement->level) {
                $errors[] = new AgreementDraftIssue($propertyId, $definition->code, 'MATCHING_RESULT_VERSION_MISMATCH', 'Matching result does not contain the exact property definition and effective policy version pinned by the session.');
                continue;
            }

            self::diagnostic('requirement-before-provenance-' . $propertyId);
            $source = $this->sourceAssignment($result->provenance);
            self::diagnostic('requirement-after-source-' . $propertyId);
            $evidence = $result->evidenceProvenance();
            self::diagnostic('requirement-after-evidence-' . $propertyId);

            if ($requirement->level === RequirementLevel::MANDATORY) {
                $qualified = $result->outcome === PropertyOutcome::MATCH
                    && (!$requirement->evidenceRequired || $result->evidenceState === EvidenceState::VERIFIED);
                $status = $qualified ? 'SATISFIED' : ($result->outcome === PropertyOutcome::MISMATCH ? 'NOT_SATISFIED' : 'PENDING');
                $qualifications[] = new AgreementDraftQualification(
                    $propertyId, $definition->code, $definition->version, $result->outcome, $status,
                    $result->resolvedValue, $result->evidenceState, $source, $evidence, $result->reasonCodes, $result->explanation
                );
                if (!$qualified) $unresolved[] = new AgreementDraftIssue($propertyId, $definition->code, 'MANDATORY_QUALIFICATION_' . $status, 'Mandatory qualification is not conclusively satisfied under the pinned matching and evidence policy.');
                continue;
            }

            if ($requirement->level === RequirementLevel::CONTRACTUAL) {
                $state = $replay->properties[$propertyId] ?? null;
                if ($state === null || $state->status !== NegotiationPropertyStatus::AGREED || $state->agreedProposalRevision === null) {
                    $unresolved[] = new AgreementDraftIssue($propertyId, $definition->code, 'CONTRACTUAL_TERM_NOT_AGREED', 'Every in-scope CONTRACTUAL property must be agreed before it can enter the draft.');
                    continue;
                }
                self::diagnostic('requirement-before-agreement-events-' . $propertyId);
                $agreement = $this->agreementEvents($session, $propertyId, $state->agreedProposalRevision, $state->agreedValue);
                self::diagnostic('requirement-after-agreement-events-' . $propertyId);
                if ($agreement === null) {
                    $errors[] = new AgreementDraftIssue($propertyId, $definition->code, 'AGREEMENT_PROVENANCE_MISSING', 'The exact accepted proposal and acceptance events could not be verified.');
                    continue;
                }
                self::diagnostic('requirement-before-valid-value-' . $propertyId);
                if (!$this->validValue($requirement, $state->agreedValue)) {
                    $errors[] = new AgreementDraftIssue($propertyId, $definition->code, 'AGREED_VALUE_INVALID', 'Agreed value does not satisfy the exact pinned PropertyDefinition and contractual constraint.');
                    continue;
                }
                if ($requirement->evidenceRequired && $result->evidenceState !== EvidenceState::VERIFIED) {
                    $unresolved[] = new AgreementDraftIssue($propertyId, $definition->code, 'CONTRACTUAL_EVIDENCE_NOT_VERIFIED', 'Required evidence is not VERIFIED in the pinned MatchingRun.');
                    continue;
                }
                self::diagnostic('requirement-before-same-value-' . $propertyId);
                $sameValue = $definition->valueType === 'DECIMAL'
                    ? DecimalExact::equals($result->resolvedValue, $state->agreedValue)
                    : hash_equals(self::negotiatedValueHash($result->resolvedValue), self::negotiatedValueHash($state->agreedValue));
                $sameAsDisclosedValue = is_array($source) && isset($source['assignmentId'])
                    && $result->resolvedValue !== null && $sameValue;
                if ($requirement->evidenceRequired
                    && !$sameAsDisclosedValue) {
                    $unresolved[] = new AgreementDraftIssue(
                        $propertyId, $definition->code, 'CONTRACTUAL_EVIDENCE_VALUE_MISMATCH',
                        'Evidence is bound to the disclosed profile assignment, not to the different negotiated value; new evidence for the agreed value is required.'
                    );
                    continue;
                }
                self::diagnostic('requirement-before-term-create-' . $propertyId);
                // Keep negotiated scalar/SET values on the explicit JSON wire path.
                // The reflective CanonicalJson normalizer can crash PHP 8.2 in the
                // long-lived HTTP worker even though the value is already validated.
                $agreedValueJson = self::negotiatedValueJson($state->agreedValue);
                $agreedValueHash = hash('sha256', $agreedValueJson);
                $terms[] = new AgreementDraftTerm(
                    $propertyId, $definition->code, $definition->version, $state->agreedValue,
                    $agreedValueJson, RequirementLevel::CONTRACTUAL,
                    $state->agreedProposalRevision, $agreedValueHash,
                    $agreement['proposal']->sequence, $agreement['proposal']->eventId,
                    $agreement['acceptance']->sequence, $agreement['acceptance']->eventId,
                    $agreement['proposal']->principalId, $agreement['acceptance']->principalId,
                    $sameAsDisclosedValue ? 'PROFILE_ASSIGNMENT' : 'EXPLICIT_NEGOTIATED_VALUE',
                    $source ?? [], $sameAsDisclosedValue ? $evidence : null, 'REQUIRED_INCLUDE', null
                );
                self::diagnostic('requirement-after-term-create-' . $propertyId);
                continue;
            }

            $decision = $inclusionSnapshot->decisionFor($propertyId);
            if ($decision === null || $decision->decision !== DraftInclusionAction::INCLUDE) {
                if ($decision?->decision === DraftInclusionAction::EXCLUDE) {
                    $warnings[] = new AgreementDraftIssue($propertyId, $definition->code, 'PROPERTY_EXPLICITLY_EXCLUDED', 'Property was explicitly excluded from this draft version.', 'WARNING');
                }
                continue;
            }
            if ($result->resolvedValue === null || $result->valueState !== 'DECLARED') {
                $unresolved[] = new AgreementDraftIssue(
                    $propertyId, $definition->code, 'INCLUDED_PROPERTY_VALUE_NOT_DISCLOSED',
                    'An explicitly included supplemental property must have a disclosed value in the pinned MatchingRun.'
                );
                continue;
            }
            if ($requirement->evidenceRequired && $result->evidenceState !== EvidenceState::VERIFIED) {
                $unresolved[] = new AgreementDraftIssue(
                    $propertyId, $definition->code, 'INCLUDED_PROPERTY_EVIDENCE_NOT_VERIFIED',
                    'A supplemental property requiring evidence can be included only when its pinned evidence state is VERIFIED.'
                );
                continue;
            }
            $decisionData = [
                'decision' => $decision->decision->value,
                'decisionRevision' => $decision->decisionRevision,
                'actorId' => $decision->actorId,
                'principalId' => $decision->principalId,
                'authorityReference' => $decision->authorityReference,
                'decidedAt' => $decision->decidedAt,
                'sourcePolicy' => $decision->sourcePolicy,
                'draftRevision' => $decision->draftRevision,
            ];
            $supplemental[] = new AgreementDraftSupplemental(
                $propertyId,
                $definition->code,
                $definition->version,
                $requirement->level,
                $result->resolvedValue,
                self::negotiatedValueJson($result->resolvedValue),
                $result->outcome,
                $result->evidenceState,
                $source,
                $evidence,
                $decisionData,
            );
        }

        if ($replay->sessionStatus !== NegotiationSessionStatus::COMPLETE) {
            $unresolved[] = new AgreementDraftIssue('', '', 'NEGOTIATION_SESSION_NOT_COMPLETE', 'The source negotiation session is not COMPLETE; a non-binding draft may be inspected, but cannot be marked COMPLETE.');
        }
        if ($session->matchingResult->eligibility !== Eligibility::ELIGIBLE) {
            $unresolved[] = new AgreementDraftIssue('', '', 'CANDIDATE_NOT_ELIGIBLE', 'The pinned MatchingRun does not establish ELIGIBLE status.');
        }

        self::diagnostic('compose-after-requirement-loop');
        usort($terms, static fn(AgreementDraftTerm $a, AgreementDraftTerm $b): int => $a->propertyId <=> $b->propertyId);
        usort($supplemental, static fn(AgreementDraftSupplemental $a, AgreementDraftSupplemental $b): int => $a->propertyId <=> $b->propertyId);
        usort($qualifications, static fn(AgreementDraftQualification $a, AgreementDraftQualification $b): int => $a->propertyId <=> $b->propertyId);
        $sortIssues = static function (array &$items): void {
            usort($items, static fn(AgreementDraftIssue $a, AgreementDraftIssue $b): int => [$a->propertyId, $a->code] <=> [$b->propertyId, $b->code]);
        };
        $sortIssues($unresolved); $sortIssues($errors); $sortIssues($warnings);

        $status = $unresolved === [] && $errors === [] ? AgreementDraftStatus::COMPLETE : AgreementDraftStatus::INCOMPLETE;
        self::diagnostic('compose-before-snapshot-hash');
        $inclusionHash = $inclusionSnapshot->hash();
        self::diagnostic('compose-after-snapshot-hash');
        $rulesHash = hash('sha256', json_encode([
            'contractual' => 'REQUIRED_INCLUDE',
            'mandatory' => 'QUALIFICATION_ONLY',
            'other' => 'EXPLICIT_INCLUDE_ONLY',
            'ruleSetId' => $rules->ruleSetId,
            'version' => $rules->version,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        self::diagnostic('compose-after-rules-hash');
        $eventProjection = array_map(static fn(NegotiationEvent $event): array => [
            'sequence' => $event->sequence,
            'eventId' => $event->eventId,
            'type' => $event->type->value,
            'propertyId' => $event->propertyId,
            'proposalRevision' => $event->proposalRevision,
            'valueHash' => $event->valueHash,
            'actorId' => $event->actorId,
            'principalId' => $event->principalId,
            'authorityReference' => $event->authorityReference,
            'occurredAt' => $event->occurredAt,
            'reason' => $event->reason,
            'targetSequence' => $event->targetSequence,
            'priorSessionId' => $event->priorSessionId,
            'priorEventSequence' => $event->priorEventSequence,
            'expectedPropertyRevision' => $event->expectedPropertyRevision,
            'idempotencyKey' => $event->idempotencyKey,
            'commandHash' => $event->commandHash,
            'stateBefore' => $event->stateBefore,
            'stateAfter' => $event->stateAfter,
        ], $session->events);
        self::diagnostic('compose-after-event-projection');
        $termProjection = array_map(static fn(AgreementDraftTerm $term): array => [
            'propertyId' => $term->propertyId,
            'propertyCode' => $term->propertyCode,
            'definitionVersion' => $term->definitionVersion,
            'displayValue' => $term->displayValue,
            'requirementLevel' => $term->requirementLevel->value,
            'acceptedProposalRevision' => $term->acceptedProposalRevision,
            'valueHash' => $term->valueHash,
            'proposalEventSequence' => $term->proposalEventSequence,
            'proposalEventId' => $term->proposalEventId,
            'acceptanceEventSequence' => $term->acceptanceEventSequence,
            'acceptanceEventId' => $term->acceptanceEventId,
            'proposerPrincipalId' => $term->proposerPrincipalId,
            'acceptingPrincipalId' => $term->acceptingPrincipalId,
            'valueOrigin' => $term->valueOrigin,
            'sourceAssignment' => $term->sourceAssignment,
            'evidence' => $term->evidence,
            'inclusionPolicy' => $term->inclusionPolicy,
            'inclusionDecision' => $term->inclusionDecision,
        ], $terms);
        self::diagnostic('compose-after-term-projection');
        $supplementalProjection = array_map(static fn(AgreementDraftSupplemental $item): array => [
            'propertyId' => $item->propertyId,
            'propertyCode' => $item->propertyCode,
            'definitionVersion' => $item->definitionVersion,
            'requirementLevel' => $item->requirementLevel->value,
            'displayValue' => $item->displayValue,
            'outcome' => $item->outcome->value,
            'evidenceState' => $item->evidenceState->value,
            'sourceAssignment' => $item->sourceAssignment,
            'evidence' => $item->evidence,
            'inclusionDecision' => $item->inclusionDecision,
        ], $supplemental);
        self::diagnostic('compose-after-supplemental-projection');
        $qualificationProjection = array_map(static fn(AgreementDraftQualification $item): array => [
            'propertyId' => $item->propertyId,
            'propertyCode' => $item->propertyCode,
            'definitionVersion' => $item->definitionVersion,
            'outcome' => $item->outcome->value,
            'status' => $item->status,
            'resolvedValue' => is_scalar($item->resolvedValue) || $item->resolvedValue === null ? $item->resolvedValue : null,
            'evidenceState' => $item->evidenceState->value,
            'sourceAssignment' => $item->sourceAssignment,
            'evidence' => $item->evidence,
            'reasonCodes' => $item->reasonCodes,
            'explanation' => $item->explanation,
        ], $qualifications);
        self::diagnostic('compose-after-qualification-projection');
        $issueProjection = static fn(array $items): array => array_map(static fn(AgreementDraftIssue $issue): array => [
            'propertyId' => $issue->propertyId,
            'propertyCode' => $issue->propertyCode,
            'code' => $issue->code,
            'message' => $issue->message,
            'severity' => $issue->severity,
        ], $items);
        self::diagnostic('compose-after-issue-projection');
        self::diagnostic('compose-before-content-payload');
        $contentPayload = [
            'sessionContextHash' => $session->contextSnapshotHash(),
            'sessionEvents' => $eventProjection,
            'requirementProfileHash' => $session->requirementProfileHash,
            'matchingInputSnapshotHash' => $session->matchingInputSnapshotHash,
            'inclusionSnapshotHash' => $inclusionHash,
            'compositionRuleSetHash' => $rulesHash,
            'status' => $status->value,
            'terms' => $termProjection,
            'supplemental' => $supplementalProjection,
            'qualifications' => $qualificationProjection,
            'unresolved' => $issueProjection($unresolved),
            'validationErrors' => $issueProjection($errors),
            'warnings' => $issueProjection($warnings),
        ];
        self::diagnostic('compose-before-content-hash');
        $contentHash = hash('sha256', json_encode(
            $contentPayload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));

        self::diagnostic('compose-after-content-hash');
        return new AgreementDraftResult(
            $draftId, $draftVersion, $status, $session->sessionId, $session->matchingRunId,
            $session->requirementProfileId, $session->requirementProfileVersion, $session->requirementProfileHash,
            $session->roleTemplateId, $session->roleTemplateVersion,
            $inclusionSnapshot->snapshotId, $inclusionSnapshot->revision, $inclusionHash,
            $rules->ruleSetId, $rules->version, $rulesHash,
            $session->projectId, $session->roleAssignmentId, $session->projectPrincipalId, $session->candidatePrincipalId,
            $contentHash, $terms, $supplemental, $qualifications, $unresolved, $errors, $warnings
        );
    }

    private static function diagnostic(string $stage): void
    {
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM AgreementDraft stage: ' . $stage);
    }

    private function sourceAssignment(array $provenance): ?array
    {
        if (!isset($provenance['assignmentId'], $provenance['assignmentRevision'])) return null;
        return [
            'assignmentId' => $provenance['assignmentId'],
            'assignmentRevision' => $provenance['assignmentRevision'],
            'context' => $provenance['context'] ?? null,
            'contextId' => $provenance['contextId'] ?? null,
            'sourceType' => $provenance['sourceType'] ?? null,
            'sourceReference' => $provenance['sourceReference'] ?? null,
            'declaredBy' => $provenance['declaredBy'] ?? null,
            'declaredAt' => $provenance['declaredAt'] ?? null,
        ];
    }

    private function agreementEvents(NegotiationSession $session, string $propertyId, int $revision, mixed $value): ?array
    {
        $proposal = null;
        $acceptance = null;
        foreach ($session->events as $event) {
            if ($event->propertyId !== $propertyId || $event->proposalRevision !== $revision) continue;
            if (in_array($event->type, [NegotiationAction::PROPOSE, NegotiationAction::COUNTERPROPOSE, NegotiationAction::REPROPOSE_PRIOR_TERM], true)) {
                $proposal = $event;
            } elseif ($event->type === NegotiationAction::ACCEPT && $event->targetSequence !== null) {
                $target = $session->events[$event->targetSequence - 1] ?? null;
                if ($target !== null && $target->propertyId === $propertyId && $target->proposalRevision === $revision) $acceptance = $event;
            }
        }
        if ($proposal === null || $acceptance === null || $proposal->principalId === $acceptance->principalId) return null;

        // Negotiated values are restricted by PropertyDefinition to JSON scalar
        // values or SET lists. Hash their wire value directly: CanonicalJson's
        // reflective object normalizer is not needed here and has caused native
        // PHP 8.2 crashes in the bridge process.
        $valueHash = self::negotiatedValueHash($value);
        if (!hash_equals((string) $proposal->valueHash, $valueHash)
            || !hash_equals((string) $acceptance->valueHash, $valueHash)) return null;
        if (self::negotiatedValueHash($proposal->value) !== $valueHash
            || self::negotiatedValueHash($acceptance->value) !== $valueHash) return null;
        return ['proposal' => $proposal, 'acceptance' => $acceptance];
    }

    private static function negotiatedValueJson(mixed $value): string
    {
        if (is_array($value)) {
            if (!array_is_list($value)) throw new DomainException('Negotiated SET value must be a JSON list.');
            foreach ($value as $item) {
                if (!is_string($item)) throw new DomainException('Negotiated SET values must contain strings only.');
            }
        } elseif (!is_scalar($value) && $value !== null) {
            throw new DomainException('Negotiated value must be a JSON scalar or SET list.');
        }
        // Match CanonicalJson's established normalization for integral floats.
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            if (abs($value) > 9007199254740991) throw new DomainException('Negotiated integer exceeds the exact JSON integer range.');
            $value = (int) $value;
        }
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    private static function negotiatedValueHash(mixed $value): string
    {
        return hash('sha256', self::negotiatedValueJson($value));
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

    private function validValue(RequirementProperty $requirement, mixed $value): bool
    {
        $definition = $requirement->definition;
        $validType = match ($definition->valueType) {
            'DECIMAL' => DecimalExact::isSupported($value),
            'INTEGER' => is_int($value),
            'STRING' => is_string($value),
            'BOOLEAN' => is_bool($value),
            'ENUM' => is_string($value) && ($definition->allowedValues === [] || in_array($value, $definition->allowedValues, true)),
            'SET' => is_array($value) && array_is_list($value) && count($value) === count(array_unique($value))
                && array_reduce($value, static fn(bool $ok, mixed $item): bool => $ok && is_string($item) && ($definition->allowedValues === [] || in_array($item, $definition->allowedValues, true)), true),
            default => false,
        };
        if (!$validType) return false;
        $constraint = $requirement->constraint;
        return match ($requirement->comparator) {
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
    }
}

# PPAM Business Rules

**Status:** Draft for P0 review

## 1. Property definition and assignment

**BR-001.** A PropertyDefinition describes the meaning, type, cardinality, and validation of a property. It does not prescribe its importance in every role or project.

**BR-002.** A PropertyAssignment must reference an exact PropertyDefinition version.

**BR-003.** An assignment value must pass type, cardinality, enumeration, range, and unit validation before publication.

**BR-004.** A declared value is a claim. It must not be represented as verified unless an applicable evidence/review process has produced that status.

**BR-005.** A missing assignment means that no applicable value is known. It does not mean false, zero, refusal, or mismatch.

**BR-006.** Expired, withdrawn, invalidated, or incompatible assignments are not silently selected as current values.

**BR-007.** A change in the meaning or incompatible type of a property creates a new definition version. Historical assignments retain their original reference.

## 2. Profiles and contexts

**BR-010.** A participant may have one reusable profile and multiple context-specific assignments.

**BR-011.** A participant may hold multiple RoleAssignments in one or more projects, subject to explicit project constraints.

**BR-012.** A RoleContextProfile applies only to its referenced RoleAssignment unless explicitly copied into another context.

**BR-013.** Context resolution uses the declared precedence rules and records the selected source and overridden alternatives.

**BR-014.** Two conflicting values at the same precedence level produce a conflict state unless an explicit deterministic resolution rule exists.

**BR-015.** Profile changes create new versions. They do not rewrite historical MatchingRuns, negotiation events, or drafts.

## 3. Requirement policy

Each requested property has one effective requirement level:

| Level | Eligibility effect | Draft readiness | Ranking |
|---|---|---|---|
| MANDATORY | Hard gate; unmet blocks eligibility | Must be satisfied | Never compensable by score |
| CONTRACTUAL | Does not alone block candidacy | Must be resolved and included | No implicit score |
| PREFERRED | Does not hard-block | Not required | May contribute through explicit scoring |
| OPTIONAL | No gate | Not required | No default contribution |
| INFORMATIONAL | No gate | Not required | No contribution |

**BR-020.** MANDATORY and CONTRACTUAL are distinct. A mandatory license may exclude a candidate; an unresolved contractual rate may leave the candidate eligible while preventing a complete draft.

**BR-021.** A RoleTemplate provides default policies. A ProjectRequirementProfile may explicitly override them for its project/role context.

**BR-022.** A NegotiationSession records proposals and decisions; it does not silently rewrite the source template or requirement profile.

**BR-023.** The effective policy is captured in the MatchingRun. Later policy changes do not retroactively change its result.

**BR-024.** A policy must state the treatment of missing and unverified values for MANDATORY properties. The safe default is pending/needs evidence, not automatic rejection, unless the requirement is explicitly a verified hard condition.

**BR-025.** A policy may specify evidence requirements, negotiability, mismatch handling, comparison method, rationale, validity period, and optional ranking weight.

**BR-026.** Ranking weights must be explicit, versioned, and explainable. No hidden or inferred weights are permitted.

**BR-027.** Preference among alternative values is separate from requirement level. A property can be CONTRACTUAL while its acceptable values are ordered as preferred, acceptable, and fallback.

## 4. Evidence and verification

**BR-030.** Value State and Evidence State are independent.

Value State:
- NOT_PROVIDED
- DECLARED

Evidence State:
- NOT_REQUIRED
- PENDING
- SUBMITTED
- VERIFIED
- REJECTED

**BR-031.** A submitted document is not verified merely because it exists.

**BR-032.** Rejected evidence must retain a reason and reviewer decision. Replacing evidence creates a new evidence event/record; it does not erase the previous decision.

**BR-033.** A property comparison may be conclusive only when the policy's evidence conditions are satisfied.

## 5. Matching

**BR-040.** Matching evaluates all applicable requested properties and emits a property-level explanation.

**BR-041.** Mandatory checks run before optional ranking. A failed mandatory requirement cannot be compensated by preferred-property points.

**BR-042.** Unknown, missing, unverified, rejected, and mismatched are distinct outcomes.

**BR-043.** A missing or unknown value is not automatically a mismatch.

**BR-044.** A CONTRACTUAL discrepancy may be negotiable and does not automatically make a candidate ineligible.

**BR-045.** PREFERRED properties may influence ranking only when a scoring rule and weight are explicit in the pinned configuration.

**BR-046.** OPTIONAL and INFORMATIONAL properties do not affect eligibility or default ranking.

**BR-047.** The engine must distinguish eligibility from agreement readiness. An eligible candidate may still have unresolved contractual properties.

**BR-048.** A MatchingRun is immutable and reproducible from its pinned inputs.

## 6. Negotiation

**BR-050.** Negotiation is tracked independently for each property.

**BR-051.** Only an authorized party may submit an event on its own behalf or on behalf of a represented participant with applicable authority.

**BR-052.** Acceptance applies to the exact proposal revision accepted. A later counterproposal does not inherit earlier acceptance.

**BR-053.** A counterproposal supersedes the active proposal for that property but does not delete history.

**BR-054.** Rejecting or withdrawing one property's proposal does not erase agreements on other properties.

**BR-055.** A property is AGREED only when the required parties have accepted the same effective value/revision.

**BR-056.** Session completion requires all properties required for draft readiness to be resolved and an explicit completion action. A session may also be cancelled/closed with unresolved items, but must not be presented as a completed agreement.

**BR-057.** Duplicate delivery of the same command/event identifier must be idempotent.

## 7. Agreement draft composition

**BR-060.** The composer includes only values whose negotiation state is AGREED and whose agreement state is selected for inclusion.

**BR-061.** A CONTRACTUAL property must be agreed and included before the draft can be marked complete.

**BR-062.** A MANDATORY property must satisfy its eligibility condition and any required verification condition before a complete draft can be produced.

**BR-063.** Unresolved properties are reported explicitly. The composer must not invent defaults or silently substitute values.

**BR-064.** Every output parameter carries provenance to the accepted proposal/decision and the source assignment or negotiated value.

**BR-065.** Composition is deterministic and idempotent for the same pinned inputs and selection.

**BR-066.** The output is a PPAM draft only. It creates no CLM Agreement, AgreementVersion, financial obligation, reservation, or ledger entry.

## 8. Audit and reproducibility

**BR-070.** State-changing actions record actor, timestamp, target, command/event identifier, and relevant reason or source.

**BR-071.** Historical records are append-only or versioned; corrections are represented by new records.

**BR-072.** A historical MatchingRun or AgreementDraft can be inspected without depending on the current mutable profile state.

**BR-073.** Re-running matching with the same pinned inputs and rule versions must produce the same property outcomes and score.

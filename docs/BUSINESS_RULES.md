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

**BR-013.** P0 resolution precedence is RoleContextProfile for the exact RoleAssignment, then ParticipantProfile, then no value. No project-wide participant profile layer exists in P0.

**BR-014.** Multiple competing assignments at the same precedence level produce CONFLICT. The resolver never selects by timestamp, ID, or last-write-wins.

**BR-015.** Published profile versions are immutable snapshot manifests over immutable assignment revisions. Profile changes create new versions and never rewrite historical MatchingRuns, negotiation events, or drafts.

**BR-016.** P0 requires exact PropertyDefinition version equality. Cross-version mapping is not implicit.

**BR-017.** No aggregation across profile contexts is performed. Multi-value semantics are declared by the PropertyDefinition.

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

**BR-021.** A RoleTemplate provides default policies. A ProjectRequirementProfile may override them field by field. Unspecified fields inherit the template value; an explicit override always records its source. The effective policy is materialized in the immutable requirement/matching snapshot.

**BR-022.** A NegotiationSession records proposals and decisions; it does not silently rewrite the source template or requirement profile.

**BR-023.** The effective policy is captured in the MatchingRun. Later policy changes do not retroactively change its result.

**BR-024.** A policy must state the treatment of missing and unverified values for MANDATORY properties. The safe default is pending/needs evidence, not automatic rejection, unless the requirement is explicitly a verified hard condition.

**BR-025.** A policy may specify evidence requirements, negotiability, mismatch handling, comparison method, rationale, validity period, and optional ranking weight.

**BR-026.** Ranking weights must be explicit, versioned, and explainable. No hidden or inferred weights are permitted.

**BR-027.** Preference among alternative values is separate from requirement level. A property can be CONTRACTUAL while its acceptable values are ordered as preferred, acceptable, and fallback.

**BR-028.** Every property in a ProjectRequirementProfile must resolve to exactly one effective requirement level. A missing or contradictory effective policy is a profile validation error; it is never guessed.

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

**BR-055.** P0 negotiation has exactly two principal parties. The party that submits a proposal is deemed to assent to that exact proposal revision; the other principal must accept that revision. A property becomes AGREED only after the counterparty's acceptance. A representative's action counts only for the represented principal and only within the recorded authority scope.

**BR-056.** A counterproposal is a new offer revision by the counterparty and supersedes the prior active offer. The counterproposer is deemed to assent to its own counterproposal; the original proposer must accept it.

**BR-057.** A rejected or withdrawn property may be negotiated again only through a new PROPOSE event and new proposal revision. An AGREED property cannot be changed in place. Reopening or amending agreed terms requires a new NegotiationSession in P0.

**BR-058.** Material changes to ProjectRequirementProfile require a new MatchingRun and new NegotiationSession. Existing sessions remain pinned and immutable. Prior acceptances are not automatically transferred.

**BR-059.** Duplicate delivery of the same command/event identifier must be idempotent.

## 7. Agreement draft composition

**BR-060.** The composer includes only values whose negotiation state is AGREED and whose agreement state is selected for inclusion.

**BR-061.** A CONTRACTUAL property must be agreed and included before the draft can be marked complete.

**BR-062.** A MANDATORY property is an eligibility qualification, not automatically a negotiated contract term. Its verified/satisfied result must be recorded in the draft's qualification section, with provenance. It does not require proposal/acceptance unless a separate CONTRACTUAL property represents the negotiated term.

**BR-067.** Only CONTRACTUAL properties are mandatory negotiated terms by default. A property at another level may be included in the draft only when an explicit include-in-draft rule is present and its required agreement conditions are met.

**BR-063.** Unresolved properties are reported explicitly. The composer must not invent defaults or silently substitute values.

**BR-064.** Every output parameter carries provenance to the accepted proposal/decision and the source assignment or negotiated value.

**BR-065.** Composition is deterministic and idempotent for the same pinned inputs and selection.

**BR-066.** The output is a PPAM draft only. It creates no CLM Agreement, AgreementVersion, financial obligation, reservation, or ledger entry.

## 8. Audit and reproducibility

**BR-070.** State-changing actions record actor, timestamp, target, command/event identifier, and relevant reason or source.

**BR-071.** Historical records are append-only or versioned; corrections are represented by new records.

**BR-072.** A historical MatchingRun or AgreementDraft can be inspected without depending on the current mutable profile state.

**BR-073.** Re-running matching with the same pinned inputs, rule versions, and evaluation instant must produce the same property outcomes and score.

**BR-074.** Validity periods are evaluated against an explicit evaluation instant included in the MatchingRun input; the engine must not read the wall clock internally.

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

**BR-013.** P0 resolution precedence is RoleContextProfile for the exact RoleAssignment, then ProjectParticipantProfile for the exact Participant + Project, then ParticipantProfile, then no value.

**BR-014.** Multiple competing assignments at the same precedence level produce CONFLICT. The resolver never selects by timestamp, ID, or last-write-wins.

**BR-015.** Published profile versions are immutable snapshot manifests over immutable assignment revisions. Profile changes create new versions and never rewrite historical MatchingRuns, negotiation events, or drafts.

**BR-016.** P0 requires exact PropertyDefinition version equality. Cross-version mapping is not implicit.

**BR-017.** No aggregation across profile contexts is performed. Multi-value semantics are declared by the PropertyDefinition.

**BR-018.** A ProjectParticipantProfile is scoped to one participant and one PPAM project. It is distinct from both the global ParticipantProfile and a RoleContextProfile for one RoleAssignment.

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
- NOT_SUBMITTED
- SUBMITTED
- PENDING_REVIEW
- VERIFIED
- REJECTED

**BR-031.** A submitted document is not verified merely because it exists.

**BR-032.** Rejected evidence must retain a reason and reviewer decision. Replacing evidence creates a new evidence event/record; it does not erase the previous decision.

**BR-033.** A property comparison may be conclusive only when the policy's evidence conditions are satisfied. If evidence is not required, a declared value is compared normally and can produce MATCH, MISMATCH, or NEGOTIABLE. If evidence is required but not verified, the final outcome is UNVERIFIED; any comparison against the claim is retained only as a non-final claimComparison.

**BR-034.** MatchingRun pins the exact evidence records, immutable evidence references/content hashes, and verification decisions used. A later submission, replacement, approval, or rejection cannot change a historical run.

**BR-035.** REJECTED evidence remains in history with reviewer, decision time, and reason. When evidence is required, the property outcome is EVIDENCE_REJECTED; its eligibility impact follows the pinned mandatory policy and is never silently converted into MATCH or MISMATCH.

## 5. Matching

**BR-040.** Matching evaluates all applicable requested properties and emits a property-level explanation.

**BR-041.** Mandatory checks run before optional ranking. A failed mandatory requirement cannot be compensated by preferred-property points.

**BR-042.** UNKNOWN, UNVERIFIED, EVIDENCE_REJECTED, MISMATCH, and NEGOTIABLE are distinct outcomes. Evidence state and value state remain separate dimensions.

**BR-043.** A missing or unknown value is not automatically a mismatch.

**BR-044.** A CONTRACTUAL discrepancy may be negotiable and does not automatically make a candidate ineligible.

**BR-045.** PREFERRED properties may influence ranking only when a scoring rule and weight are explicit in the pinned configuration.

**BR-046.** OPTIONAL and INFORMATIONAL properties do not affect eligibility or default ranking.

**BR-047.** The engine must distinguish eligibility from agreement readiness. An eligible candidate may still have unresolved contractual properties.

**BR-049.** If evidence is NOT_REQUIRED, a declared value that violates a MANDATORY hard constraint produces MISMATCH and the policy-defined eligibility failure. If evidence is required, a claim-level discrepancy is provisional until verification; the final outcome is UNVERIFIED or EVIDENCE_REJECTED, unless the policy explicitly defines a different consequence.

**BR-048.** A MatchingRun is immutable and reproducible from its pinned profile, assignment, evidence, disclosure, policy, rule, and evaluation-time inputs.

## 6. Negotiation

**BR-050.** Negotiation is tracked independently for each property.

**BR-051.** Only an authorized party may submit an event on its own behalf or on behalf of a represented participant with applicable authority.

**BR-052.** Acceptance applies to the exact proposal revision accepted. A later counterproposal does not inherit earlier acceptance.

**BR-053.** A counterproposal supersedes the active proposal for that property but does not delete history.

**BR-054.** Rejecting or withdrawing one property's proposal does not erase agreements on other properties.

**BR-055.** P0 negotiation has exactly two principal parties. The party that submits a proposal is deemed to assent to that exact proposal revision; the other principal must accept that revision. A property becomes AGREED only after the counterparty's acceptance. A representative's action counts only for the represented principal and only within the recorded authority scope.

**BR-056.** A counterproposal is a new offer revision by the counterparty and supersedes the prior active offer. The counterproposer is deemed to assent to its own counterproposal; the original proposer must accept it.

**BR-057.** A rejected or withdrawn property may be negotiated again only through a new PROPOSE event and new proposal revision. An AGREED property cannot be changed in place. Reopening or amending agreed terms requires a new NegotiationSession in P0.

**BR-058.** Material changes to ProjectRequirementProfile or any profile/evidence/disclosure input intended to affect the assessment require a new MatchingRun and new NegotiationSession. Existing sessions remain pinned and immutable. Prior acceptances are not automatically transferred.

**BR-058a.** An unchanged agreed term may be brought into a new session only through an explicit REPROPOSE_PRIOR_TERM action by the original proposer. This creates a new proposal revision in the new session; the other principal must freshly ACCEPT it. The old acceptance is provenance only and does not count as current-session acceptance.

**BR-059.** Duplicate delivery of the same command/event identifier must be idempotent.

## 7. Agreement draft composition

**BR-060.** The composer includes only values whose negotiation state is AGREED and whose DraftInclusionDecision permits inclusion. Negotiation agreement and draft inclusion are separate state dimensions.

**BR-061.** A CONTRACTUAL property must be agreed and included before the draft can be marked complete.

**BR-062.** A MANDATORY property is an eligibility qualification, not automatically a negotiated contract term. Its verified/satisfied result must be recorded in the draft's qualification section, with provenance. It does not require proposal/acceptance unless a separate CONTRACTUAL property represents the negotiated term.

**BR-067.** Only CONTRACTUAL properties are mandatory negotiated terms by default. A property at another level may be included in the draft only when an authorized draft preparer records an explicit INCLUDE decision in the pinned DraftInclusionDecision snapshot and its required agreement conditions are met.

**BR-063.** Unresolved properties are reported explicitly. The composer must not invent defaults or silently substitute values.

**BR-064.** Every output parameter carries provenance to the accepted proposal/decision and the source assignment or negotiated value.

**BR-065.** Composition is deterministic and idempotent for the same pinned inputs and selection.

**BR-066.** The output is a PPAM draft only. It creates no CLM Agreement, AgreementVersion, financial obligation, reservation, or ledger entry.

**BR-068.** Every explicit inclusion or exclusion decision records actor, authority, timestamp, target property, decision, and reason where required. CONTRACTUAL terms are included by mandatory policy and cannot be deselected while the draft is represented as complete. MANDATORY qualifications are recorded separately and are not negotiated terms.

**BR-069.** Profile disclosure is property-, project-, role-, purpose-, and time-scoped. The matching projection contains only values covered by a valid grant. Hidden values produce UNKNOWN, never MISMATCH. Grant revocation affects future runs and sessions, not historical snapshots.

## 8. Audit and reproducibility

**BR-070.** State-changing actions record actor, timestamp, target, command/event identifier, and relevant reason or source.

**BR-071.** Historical records are append-only or versioned; corrections are represented by new records.

**BR-072.** A historical MatchingRun or AgreementDraft can be inspected without depending on the current mutable profile state.

**BR-073.** Re-running matching with the same pinned inputs, rule versions, and evaluation instant must produce the same property outcomes and score.

**BR-074.** Validity periods are evaluated against an explicit evaluation instant included in the MatchingRun input; the engine must not read the wall clock internally.


## 9. Profile visibility and disclosure

**BR-080.** A participant controls disclosure of profile properties to a project. A grant identifies the project, optional RoleAssignment, properties, purpose, and validity interval; no blanket profile disclosure is inferred.

**BR-081.** The participant and authorized representatives can view the participant's own full profile and disclosure settings. A project-side requirement author sees only values disclosed for that project, role, and purpose. Before negotiation, the candidate can see the relevant project requirements and their own matching outcomes/explanations, but not another candidate's profile or results. A verifier sees only evidence assigned for review. Negotiation parties see only the properties and evidence included in their session and authorized for that purpose.

**BR-082.** Access to one project's profile values, evidence, matching result, or negotiation history does not grant access to another project's data. The matching result must not reveal that a hidden property exists or was deliberately withheld.

**BR-083.** Revoking a disclosure grant prevents use in future matching/negotiation snapshots. It does not erase the immutable historical snapshot or rewrite a prior decision.

**BR-084.** Matching-stage agreement readiness is not party consent. READY means contractual inputs are sufficiently resolved to begin negotiation; it does not mean that any term is AGREED or that an AgreementDraft is COMPLETE. Agreement requires the exact-revision negotiation process and the draft's inclusion rules.

**BR-085.** Project-facing matching output may expose the evidence state and the resulting property outcome, but must not expose evidence document references, content hashes, submitter/reviewer identities, decision timestamps, rejection reasons, or verifier-only metadata. Such details remain restricted to the participant, the verifier assigned to the evidence, and separately authorized audit roles. Access to a property disclosure grant does not grant access to its evidence record.

**BR-086.** MatchingRun.createdAt is assigned by the trusted run-creation boundary and is immutable run metadata. Callers must not supply or replay an arbitrary creation timestamp. Disclosure revocation is checked against this trusted timestamp for future-run access control; evaluationInstant remains the explicit business-time input for evaluating grant and assignment validity.

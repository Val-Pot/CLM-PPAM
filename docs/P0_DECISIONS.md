# PPAM P0 Decisions

**Status:** Normative specification decisions  
**Applies to:** First standalone PPAM implementation

This document is authoritative for the PPAM domain model. If another PPAM P0 document conflicts with it, this document governs until the conflicting text is corrected. The standalone PPAM domain is independent of CLM; see [CLM Alignment](CLM_ALIGNMENT.md).

## D-01 — Immutable profile versioning

A published ParticipantProfile, ProjectParticipantProfile, or RoleContextProfile is an immutable snapshot manifest. It references exact immutable PropertyAssignment revisions. Updating a value creates a new assignment revision and a new profile version. A published profile version cannot be edited in place.

## D-02 — Three-level context precedence

P0 has three value contexts, resolved independently for each property:

1. RoleContextProfile for the exact RoleAssignment;
2. ProjectParticipantProfile for the exact Participant + Project;
3. ParticipantProfile for the Participant globally.

The first valid, applicable, disclosed value at the highest precedence wins. If no value exists at that level, resolution continues. A project-level value applies across that participant's role assignments in that project unless a more specific RoleContextProfile overrides it. There is no implicit copy between contexts.

## D-03 — Conflicts and multi-value behavior

Multiple competing assignments at the same precedence level produce CONFLICT. There is no timestamp-based, ID-based, or last-write-wins selection.

There is no implicit merge or aggregation across contexts. Multi-valued properties use only the explicit set or ordered-list semantics declared by PropertyDefinition. Aggregation is not part of P0.

## D-04 — Property definition compatibility

A requirement and candidate assignment must reference the exact same PropertyDefinition version. Cross-version compatibility is not inferred. A future compatibility mapping must be explicit, versioned, and independently tested.

## D-05 — Requirement policy inheritance

RoleTemplate defines default policy fields. ProjectRequirementProfile applies explicit field-level overrides. Every unspecified field inherits its template default. The effective policy is materialized in the immutable requirement/matching snapshot. A property without one unambiguous effective policy is invalid.

## D-06 — Conditional properties

RoleTemplate properties are unconditional in P0. Conditional activation/dependency rules are deferred to a later specification.

## D-07 — Negotiation parties

P0 supports exactly two principal parties for a NegotiationSession: the project-side party and the candidate participant. A representative/agent acts on behalf of one principal under recorded authority; the representative is not an additional principal. Multi-party negotiation is deferred.

## D-08 — Offer and acceptance semantics

The principal who submits a proposal is deemed to assent to that exact proposal revision. The other principal must accept that revision for the property to become AGREED.

A counterproposal is a new offer revision. The counterproposer is deemed to assent to it; the original proposer must accept it. Acceptance is always bound to the exact proposal revision and value hash.

## D-09 — Rejection, withdrawal, and agreed terms

A rejected or withdrawn property may be negotiated again by creating a new proposal revision. An AGREED property cannot be reopened or amended in place in P0. Changing an agreed term requires a new MatchingRun and NegotiationSession.

## D-10 — New sessions and explicit re-proposal of unchanged terms

A material change to requirements, profile values, evidence decisions, or disclosure grants that should affect assessment requires a new MatchingRun and NegotiationSession. The old session and its event history remain immutable. No prior acceptance transfers automatically.

To avoid restarting every unchanged term from zero, the original proposer may explicitly execute REPROPOSE_PRIOR_TERM in the new session for a previously AGREED property, but only after the new MatchingRun confirms that the value remains valid and in scope. This creates a new proposal revision in the new session. The other principal must freshly accept that exact revision. The old acceptance is provenance only; it is not current consent.

## D-11 — Mandatory qualifications versus negotiated terms

MANDATORY properties are eligibility qualifications. Their satisfied/verified outcomes and evidence are recorded in the draft's qualification section. They are not automatically negotiated contract terms.

CONTRACTUAL properties are negotiated terms and must be agreed and included for a complete draft. A property at another requirement level may be included only by an explicit authorized DraftInclusionDecision and must satisfy the corresponding agreement conditions.

## D-12 — Evaluation time and reproducibility

Matching input includes an explicit evaluation instant. Validity periods are evaluated against that instant; the engine does not read the wall clock. Identical snapshots, rules, evidence decisions, disclosure projection, and evaluation instant produce identical results.

## D-13 — Evidence is part of the matching snapshot

MatchingRun pins the exact evidence record revisions, immutable evidence references and content hashes (or immutable provider versions), submission metadata, reviewer decisions, decision timestamps, reasons, and verification rule versions used for evaluation.

Evidence states are NOT_REQUIRED, NOT_SUBMITTED, SUBMITTED, PENDING_REVIEW, VERIFIED, and REJECTED. Value state and evidence state remain separate.

When evidence is NOT_REQUIRED, a declared value is compared directly and can produce MATCH, MISMATCH, or NEGOTIABLE. When evidence is required but not verified, the final outcome is UNVERIFIED; any comparison against the declared claim is provisional (claimComparison). Rejected required evidence produces EVIDENCE_REJECTED and retains the reviewer decision and reason. The pinned policy determines whether an unmet MANDATORY verification condition is PENDING or INELIGIBLE.

A later evidence submission, replacement, approval, or rejection affects only a new MatchingRun. Mutable URLs without a pinned content hash or immutable provider version are not reproducible evidence inputs.

Evidence file storage, encryption, and retention remain infrastructure decisions.

## D-14 — Technology choices deferred

P0 does not select a programming language, web framework, API protocol, deployment topology, or production database. The first standalone persistence prototype may use its own SQLite database. Domain logic must remain independent of SQLite and CLM.

## D-15 — Property-level profile disclosure and privacy

A ProfileDisclosureGrant is explicit, immutable, and scoped to a participant, project, optional RoleAssignment, set of properties, purpose (MATCHING and/or NEGOTIATION), and validity interval. No blanket disclosure of a global profile is inferred.

The MatchingRun pins the exact grants and the property projection visible to that run. The engine receives only the authorized projection and cannot inspect hidden values. A hidden or undisclosed property produces UNKNOWN (or the policy-defined missing-data consequence), never MISMATCH. The project-facing result must not reveal that a property was deliberately withheld.

A grant revocation affects future snapshots only. It does not rewrite historical runs, negotiations, or drafts. Detailed infrastructure ACLs, encryption, and production identity integrations remain outside P0.

## D-16 — Agreement state and draft inclusion are separate

Negotiation state (AGREED) means that the principals accepted the exact proposal revision. It does not itself mean that the term is included in an AgreementDraft.

The composer consumes an immutable DraftInclusionDecision snapshot. An authorized project-side draft preparer explicitly performs INCLUDE or EXCLUDE for non-CONTRACTUAL terms; each action records actor, authority, timestamp, property, and reason where required.

CONTRACTUAL terms are REQUIRED_INCLUDE by policy and cannot be excluded while the draft is marked COMPLETE. MANDATORY properties are included as qualification records, not negotiated terms. PREFERRED, OPTIONAL, and INFORMATIONAL properties are excluded by default and require an explicit INCLUDE decision to appear as negotiated terms. Inclusion does not replace or imply party acceptance.

## D-17 — Evidence rejection is a first-class matching outcome

The canonical property outcomes are MATCH, MISMATCH, NEGOTIABLE, UNKNOWN, UNVERIFIED, EVIDENCE_REJECTED, CONFLICT, and NOT_APPLICABLE.

EVIDENCE_REJECTED is used when required evidence was rejected. It is distinct from MISMATCH: rejection of proof does not by itself prove the underlying claim false. The outcome retains reviewer, timestamp, and reason, and the pinned policy determines eligibility/readiness consequences.

## D-18 — Fresh consent with low-friction continuation

Previously agreed terms are never silently copied as AGREED into a new session. An unchanged term may be reintroduced only by an explicit REPROPOSE_PRIOR_TERM action by the original proposer; this creates a new proposal revision, and the other principal must freshly accept it. The event links to the prior agreement for provenance. This is not in-place amendment and does not carry old acceptance forward.

## D-19 — CLM relationship and authority

The standalone PPAM specification in this repository is authoritative for PPAM's independent domain behavior. CLM documentation may describe CLM-specific context, integration boundaries, and agreement lifecycle constraints, but it does not silently override PPAM rules.

PPAM's AgreementDraft is non-binding and PPAM-local. It does not create or update CLM Agreement, AgreementVersion, ACL, obligations, reservations, principal, repayments, or ledger entries. Any future adapter requires a separate contract and separately approved CLM change.

## D-20 — First executable pilot scope

The first implementation slice is limited to profile resolution and deterministic matching for one role, several properties, and two synthetic candidates, using all three profile contexts and evidence/disclosure snapshots. Ranking, representatives, negotiation, Composer, and CLM integration are excluded from this first pilot. They remain in the broader target specification and are not deleted from the architecture.

## Deferred beyond P0

- Conditional role properties and dependency expressions.
- Multi-party negotiations.
- In-place reopening/amendment of agreed terms.
- Cross-version property compatibility mappings.
- Complex delegation and production identity/authorization integrations.
- Evidence binary storage, encryption, and retention implementation.
- CLM adapter and any CLM write operations.
- Ranking implementation in the first pilot.
- Negotiation and Composer implementation in the first pilot.

## D-21 — Matching readiness is not agreement

Matching-stage agreement readiness is a pre-negotiation assessment only. READY means the required contractual values are present, valid, and ready to be presented for negotiation. It does not mean either principal has accepted a proposal, a property is AGREED, or an AgreementDraft is COMPLETE. Party consent is established only by NegotiationSession events; draft inclusion is established separately by DraftInclusionDecision.

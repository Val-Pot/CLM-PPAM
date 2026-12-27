# PPAM P0 Decisions

**Status:** Normative specification decisions  
**Applies to:** First standalone PPAM implementation

This document closes the domain-model ambiguities identified during the P0 consistency review. If another P0 document appears to conflict with this one, this document is authoritative until the conflicting document is corrected.

## D-01 — Profile versioning

A published ParticipantProfile or RoleContextProfile is an immutable snapshot manifest. It references exact immutable PropertyAssignment revisions. Updating a value creates a new assignment revision and a new profile version. A profile version cannot be edited in place.

## D-02 — Context precedence

P0 has two value contexts only:

1. RoleContextProfile for the exact RoleAssignment;
2. ParticipantProfile.

The role-context value wins over the participant-level value for the same property. There is no separate project-wide participant profile in P0. Project-specific facts belong to the relevant RoleContextProfile.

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

## D-09 — Rejection, withdrawal, and reopening

A rejected or withdrawn property may be negotiated again by creating a new proposal revision. An AGREED property cannot be reopened or amended in place in P0. Changing an agreed term requires a new MatchingRun and NegotiationSession.

## D-10 — Changes during negotiation

NegotiationSession pins its MatchingRun, requirement profile, role template, profile snapshots, and resolved values. Profile changes do not alter an existing session.

A material ProjectRequirementProfile change requires a new MatchingRun and NegotiationSession. A participant profile update that should affect negotiations also requires a new MatchingRun and NegotiationSession. Existing acceptances are never carried forward automatically.

## D-11 — Mandatory qualifications versus negotiated terms

MANDATORY properties are eligibility qualifications. Their satisfied/verified outcomes and evidence are recorded in the draft's qualification section. They are not automatically negotiated contract terms.

CONTRACTUAL properties are negotiated terms and must be agreed and included for a complete draft. A property at another requirement level may be included only by an explicit include-in-draft rule and must satisfy the corresponding agreement conditions.

## D-12 — Evaluation time and reproducibility

Matching input includes an explicit evaluation instant. Validity periods are evaluated against that instant; the engine does not read the wall clock. Identical snapshots, rules, and evaluation instant produce identical results.

## D-13 — Evidence boundary

Evidence records and decisions are in scope. Evidence file storage, retention duration, encryption, access controls, and external verification integrations are infrastructure/security decisions and are not specified by P0.

## D-14 — Technology choices deferred

P0 does not select a programming language, web framework, API protocol, deployment topology, or production database. The first standalone persistence prototype may use its own SQLite database. Domain logic must remain independent of SQLite and CLM.

## Deferred beyond P0

- Conditional role properties and dependency expressions.
- Multi-party negotiations.
- In-place reopening/amendment of agreed terms.
- Cross-version property compatibility mappings.
- Project-wide participant profile layer.
- Evidence storage and retention implementation.
- Production identity, authorization, and verification integrations.
- CLM adapter and any CLM write operations.

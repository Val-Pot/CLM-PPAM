# PPAM Domain Model

**Status:** Draft for P0 review

## 1. Modeling conventions

- Entities have stable identifiers.
- Mutable business objects have explicit versions or revisions.
- Historical versions and completed runs are immutable.
- References between objects use identifiers, not copied mutable objects.
- Every context-sensitive value records the context in which it applies.
- A property definition is not a property value; a property value is not a requirement policy.

## 2. Core entities

### 2.1 PropertyDefinition

Defines a reusable kind of information.

Suggested attributes:

- `property_id`: stable logical identifier;
- `definition_version`: immutable version number;
- `code`: stable machine-readable code;
- `name` and `description`;
- `value_type`: string, boolean, integer, decimal, date, enumeration, structured object, or another explicitly supported type;
- `cardinality`: single or multiple;
- `unit_definition`: optional canonical unit and permitted conversions;
- `validation_rules`: constraints appropriate to the type;
- `allowed_values`: for enumerations;
- `status`: draft, active, deprecated, retired;
- `effective_period`: optional validity interval.

A new meaning or incompatible type change creates a new definition version. Existing assignments and snapshots continue to reference the version they used.

### 2.2 PropertyAssignment

Stores a value of a PropertyDefinition for a subject in a particular context.

Suggested attributes:

- `assignment_id`;
- `subject_id` and subject type;
- `property_id` and `definition_version`;
- `value` in a type-safe representation;
- `context_type` and `context_id`;
- `source_type` and `source_reference`;
- `declared_by`, `declared_at`;
- `valid_from`, `valid_until`;
- `revision` and lifecycle status.

An assignment records a claim or fact and its origin. Evidence verification is modeled separately.

### 2.3 Participant

Represents a party participating in PPAM.

A participant may be a natural person, legal entity, or agent/representative. A representative and the represented participant are separate participants. A representation link must identify the represented party, the representative, the scope of authority, validity period, and evidence/status of authority.

PPAM does not infer legal authority from a profile field.

### 2.4 ParticipantProfile

A ParticipantProfile is a versioned snapshot manifest that groups immutable PropertyAssignment revisions for reusable participant-level information.

Publishing a profile version freezes its membership and the exact assignment revisions it references. Editing a value creates a new PropertyAssignment revision and a new ParticipantProfile version; it never edits an assignment already referenced by a published profile version.

### 2.5 ProjectParticipantProfile

A ProjectParticipantProfile is a versioned snapshot manifest for one Participant in one PPAM Project. It contains project-specific statements, constraints, availability, preferences, or values that apply across that participant's role assignments in that project. It is not a copy that silently mutates the global profile.

Publishing freezes its membership and exact assignment revisions. Changes create a new profile version. Its use in matching is subject to the participant's explicit disclosure grant for the relevant project, purpose, and properties.

### 2.6 RoleTemplate

A reusable definition of a role, including:

- role identifier and version;
- role name and description;
- included PropertyDefinitions;
- default PropertyRequirementPolicy fields for each property;
- optional accepted value constraints or preference alternatives;
- template lifecycle status.

The RoleTemplate supplies defaults. The ProjectRequirementProfile applies explicit field-level overrides; unspecified fields inherit. The effective policy must be materialized and version-pinned in the requirement profile snapshot.

A template does not itself assign a participant to a project.

### 2.7 Project

A PPAM-local project context. It is not a CLM Project record and has no implicit relationship to CLM storage.

### 2.8 RoleAssignment

Assigns a participant to a role in a project.

It references the participant, project, role template version, and optional role-context profile. One participant may have multiple role assignments. Whether duplicate assignments to the same role are permitted is a project-level rule to be specified explicitly.

### 2.9 RoleContextProfile

A versioned snapshot manifest of property assignments specific to one RoleAssignment. It has the highest precedence and supplements or overrides ProjectParticipantProfile and ParticipantProfile values for that exact RoleAssignment. Role-specific values must not leak to another role assignment.

### 2.10 ProjectRequirementProfile

A versioned set of requirements for a project and role context. It references a RoleTemplate version and defines project-specific requested properties, constraints, field-level overrides to default requirement policies, and any allowed alternatives. Each property must resolve to exactly one effective policy; missing or contradictory policies invalidate the profile.

It is distinct from a project process profile: it describes what a role needs, not how project work is executed.

### 2.11 PropertyRequirementPolicy

Defines how one property participates in candidate assessment and draft readiness.

Requirement levels:

- `MANDATORY`: a hard eligibility condition;
- `CONTRACTUAL`: must be resolved and included in the draft, but does not by itself reject a candidate;
- `PREFERRED`: desirable and optionally considered in transparent ranking;
- `OPTIONAL`: may be supplied, but does not gate eligibility or readiness;
- `INFORMATIONAL`: collected for context only; no gating or scoring.

The policy also specifies negotiability, evidence requirements, missing/unverified consequences, comparison method, optional explicit ranking weight, and rationale.

### 2.12 EvidenceRecord

References evidence associated with a PropertyAssignment or negotiated claim.

Evidence state is independent of value state. Suggested states: NOT_REQUIRED, NOT_SUBMITTED, SUBMITTED, PENDING_REVIEW, VERIFIED, REJECTED.

The record includes an immutable evidence reference and content hash (or an equivalent immutable provider version), submitter, reviewer, timestamps, decision, reason, and the exact PropertyAssignment revision or negotiated claim it supports. A mutable URL alone is not sufficient provenance. File storage, encryption, and retention remain infrastructure decisions.

### 2.13 ProfileDisclosureGrant

A ProfileDisclosureGrant is an immutable, revocable authorization to use selected profile properties for a defined purpose. It identifies the participant, PPAM project, optional RoleAssignment, property IDs, purposes (MATCHING and/or NEGOTIATION), validity interval, grantor, and revocation event if applicable. It does not expose the entire profile. Each MatchingRun pins the grant revisions and the exact property projection made available to the engine.

### 2.14 DraftInclusionDecision

A DraftInclusionDecision is an immutable, versioned selection of whether a negotiated property is included in a specific AgreementDraft scope. It records the NegotiationSession, property and definition version, decision (INCLUDE, EXCLUDE, REQUIRED_INCLUDE), actor and authority, timestamp, reason where required, and source policy. CONTRACTUAL terms are REQUIRED_INCLUDE by policy; MANDATORY properties are qualification-only by default. Inclusion is not party acceptance.

### 2.15 MatchingRun and MatchingResult

A MatchingRun is an immutable evaluation against pinned versions and content hashes of:

- ProjectRequirementProfile and RoleTemplate;
- PropertyDefinitions and effective policies;
- ParticipantProfile, ProjectParticipantProfile, and RoleContextProfile manifests plus exact assignment revisions;
- the evidence snapshot set, including exact EvidenceRecord revisions, verification decisions, immutable evidence references/hashes, reviewer, timestamps, and reasons;
- the disclosure-grant snapshot and the exact authorized property projection supplied to the engine;
- matching rules/configuration and explicit evaluation instant.

A MatchingResult is the run's result for one candidate. It contains an overall eligibility/readiness classification, optional ranking score, and a property-level result for every applicable requested property.

### 2.16 NegotiationSession and NegotiationEvent

A NegotiationSession concerns one candidate/role assignment and one pinned requirement context. NegotiationEvent is an append-only record of a proposal, counterproposal, acceptance, rejection, withdrawal, or session-level transition.

Agreement is tracked per property. A session-level status is derived from property states and explicit close/cancel events; it must not replace the property-level history.

### 2.17 AgreementDraft

A versioned, non-binding PPAM output assembled from agreed values. It records the source NegotiationSession, pinned profile and requirement versions, selected role assignment, included parameters, mandatory qualifications, unresolved items, and the immutable DraftInclusionDecision snapshot used by the composer.

It is not a CLM Agreement and does not create an economic or legal commitment.

## 3. Context hierarchy and resolution

P0 defines three value contexts, resolved independently for each property:

1. RoleContextProfile for the exact RoleAssignment;
2. ProjectParticipantProfile for the exact Participant + Project;
3. ParticipantProfile for the Participant globally;
4. no applicable value.

The highest-precedence context containing one valid, applicable, disclosed assignment wins. If it contains no applicable assignment, resolution continues to the next context. Multiple competing assignments at the same precedence produce CONFLICT; the resolver never selects by timestamp, ID, or last-write-wins.

A higher-precedence assignment overrides a lower-precedence value only for its own property and scope. All selected, overridden, conflicting, invalid, expired, withdrawn, and excluded candidates are accounted for in the internal resolution trace. No cross-context merge or aggregation occurs. Multi-value semantics are defined only by PropertyDefinition.

The matching engine receives only the authorized property projection. An undisclosed property is indistinguishable from an unavailable value in the project-facing matching result and produces UNKNOWN (or the policy-defined missing-data state), never MISMATCH. Internal audit may retain the disclosure decision without exposing private information to the project.

Every resolution result records the selected assignment revision, context, source, definition version, evaluation instant, and considered/overridden assignments. A property definition version must match exactly between requirement and assignment in P0. Cross-version compatibility requires a separately versioned mapping and is deferred.

A ProfileDisclosureGrant is an immutable, revocable grant scoped to a participant, project, optional RoleAssignment, set of property IDs, purpose (MATCHING and/or NEGOTIATION), and validity interval. A grant does not expose the entire profile. Revocation affects future snapshots; it does not rewrite historical MatchingRuns or sessions.

## 4. Versioning

- PropertyDefinition versions preserve meaning and validation semantics.
- PropertyAssignment revisions are immutable once referenced by a published profile or run.
- ParticipantProfile and RoleContextProfile versions are immutable snapshot manifests listing exact assignment revisions.
- RoleTemplate versions preserve role properties, defaults, and constraints.
- ProjectRequirementProfile versions preserve project requirements and effective policy overrides.
- MatchingRun pins all relevant profile, assignment, evidence-decision, disclosure-grant, definition, template, requirement, and rule versions plus the evaluation instant.
- NegotiationSession pins its MatchingRun and all source snapshots, including evidence and disclosure projections. P0 does not permit in-place amendment of that context.
- AgreementDraft pins the exact accepted negotiation decisions and source versions.

Publishing a new version never mutates an existing MatchingRun, NegotiationSession history, or AgreementDraft. A current-state comparison may mark an old run/session/draft as stale, but staleness does not alter its content.

## 5. Relationship overview

```text
PropertyDefinition ──< PropertyAssignment
       │                         │
       ├── RoleTemplate ─────────┤
       │        │                │
       │        └── RoleAssignment >── Participant
       │                 │              ├── ParticipantProfile
       │                 │              └── ProjectParticipantProfile
       │                 └── RoleContextProfile
       │
Project ──< ProjectParticipantProfile
       ├────< ProfileDisclosureGrant >── Participant
       └────< ProjectRequirementProfile
                    │
                    └── PropertyRequirementPolicy

ProjectRequirementProfile + RoleAssignment + pinned three-context profile versions
                    + evidence and disclosure snapshots
                    │
                    v
                MatchingRun
                    │
                    v
              MatchingResult
                    │
                    v
             NegotiationSession
                    │
             NegotiationEvents
                    │
                    v
              AgreementDraft
                    │
                    └── DraftInclusionDecision
```

## 6. Decisions fixed for P0

The following decisions are normative for the first implementation:

1. Profile versions are immutable snapshot manifests over immutable PropertyAssignment revisions.
2. Value contexts are RoleContextProfile, ProjectParticipantProfile, and ParticipantProfile, in that precedence order.
3. Same-precedence competing values produce CONFLICT; there is no implicit last-write-wins rule.
4. No cross-context aggregation is performed. Multi-value semantics must be explicit in the property definition.
5. PropertyDefinition versions must match exactly. Compatibility mappings are out of scope.
6. RoleTemplate properties are unconditional in P0. Conditional property activation is deferred.
7. P0 negotiation has exactly two principal parties: the project-side party and the candidate participant. Representatives act for a principal; they are not additional principals.
8. Material requirement changes require a new MatchingRun and a new NegotiationSession. The old session remains immutable; old acceptances are not automatically transferred. An unchanged agreed term may be explicitly re-proposed in the new session and must receive a fresh counterparty acceptance.
9. A profile update does not mutate an existing session. To negotiate using updated profile values, create a new run and session.
10. MatchingRun pins immutable evidence references, hashes, submission records, and verification decisions; evidence binary storage and retention are infrastructure decisions.
11. Profile disclosure is participant-controlled, property-scoped, project-scoped, purpose-scoped, and snapshotted. Hidden values do not become mismatches.
12. AgreementDraft composition consumes an explicit DraftInclusionDecision snapshot; contractual terms are required by policy, while optional terms require an explicit authorized inclusion action.
13. Matching-stage agreement readiness is pre-negotiation readiness only; it does not establish party consent or complete-draft status.

Implementation choices such as programming language, web framework, deployment topology, and physical database schema remain intentionally deferred. The standalone prototype may use its own SQLite database, while domain rules remain persistence-independent.

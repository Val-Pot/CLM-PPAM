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

### 2.5 RoleTemplate

A reusable definition of a role, including:

- role identifier and version;
- role name and description;
- included PropertyDefinitions;
- default PropertyRequirementPolicy fields for each property;
- optional accepted value constraints or preference alternatives;
- template lifecycle status.

The RoleTemplate supplies defaults. The ProjectRequirementProfile applies explicit field-level overrides; unspecified fields inherit. The effective policy must be materialized and version-pinned in the requirement profile snapshot.

A template does not itself assign a participant to a project.

### 2.6 Project

A PPAM-local project context. It is not a CLM Project record and has no implicit relationship to CLM storage.

### 2.7 RoleAssignment

Assigns a participant to a role in a project.

It references the participant, project, role template version, and optional role-context profile. One participant may have multiple role assignments. Whether duplicate assignments to the same role are permitted is a project-level rule to be specified explicitly.

### 2.8 RoleContextProfile

A versioned snapshot manifest of property assignments specific to one RoleAssignment. It supplements and, where explicitly permitted, overrides participant-level information. P0 does not introduce a separate project-wide participant profile layer; project-specific facts belong in the RoleContextProfile for the relevant assignment.

### 2.9 ProjectRequirementProfile

A versioned set of requirements for a project and role context. It references a RoleTemplate version and defines project-specific requested properties, constraints, field-level overrides to default requirement policies, and any allowed alternatives. Each property must resolve to exactly one effective policy; missing or contradictory policies invalidate the profile.

It is distinct from a project process profile: it describes what a role needs, not how project work is executed.

### 2.10 PropertyRequirementPolicy

Defines how one property participates in candidate assessment and draft readiness.

Requirement levels:

- `MANDATORY`: a hard eligibility condition;
- `CONTRACTUAL`: must be resolved and included in the draft, but does not by itself reject a candidate;
- `PREFERRED`: desirable and optionally considered in transparent ranking;
- `OPTIONAL`: may be supplied, but does not gate eligibility or readiness;
- `INFORMATIONAL`: collected for context only; no gating or scoring.

The policy also specifies negotiability, evidence requirements, missing/unverified consequences, comparison method, optional explicit ranking weight, and rationale.

### 2.11 EvidenceRecord

References evidence associated with a PropertyAssignment or negotiated claim.

Suggested states: NOT_REQUIRED, PENDING, SUBMITTED, VERIFIED, REJECTED.

The record should include evidence type/reference, submitter, reviewer, timestamps, decision, and reason. The underlying evidence storage/security model is an implementation decision.

### 2.12 MatchingRun and MatchingResult

A MatchingRun is an immutable evaluation against pinned versions of:

- ProjectRequirementProfile;
- RoleTemplate;
- PropertyDefinitions;
- candidate profile and role-context inputs;
- matching rules/configuration.

A MatchingResult is the run's result for one candidate. It contains an overall eligibility/readiness classification, optional ranking score, and a property-level result for every applicable requested property.

### 2.13 NegotiationSession and NegotiationEvent

A NegotiationSession concerns one candidate/role assignment and one pinned requirement context. NegotiationEvent is an append-only record of a proposal, counterproposal, acceptance, rejection, withdrawal, or session-level transition.

Agreement is tracked per property. A session-level status is derived from property states and explicit close/cancel events; it must not replace the property-level history.

### 2.14 AgreementDraft

A versioned, non-binding PPAM output assembled from agreed values. It records the source NegotiationSession, pinned profile and requirement versions, selected role assignment, included parameters, and unresolved items.

It is not a CLM Agreement and does not create an economic or legal commitment.

## 3. Context hierarchy and resolution

P0 defines exactly two value contexts and this precedence:

1. RoleContextProfile for the specific RoleAssignment;
2. ParticipantProfile;
3. no applicable value.

There is no project-wide participant-profile layer in P0. A fact specific to a participant's work in one project/role belongs to that RoleAssignment's RoleContextProfile.

Resolution is performed independently for each property:

- If the higher-precedence context contains one valid applicable assignment, it wins.
- If it contains no applicable assignment, resolution continues to the lower-precedence context.
- If it contains multiple competing assignments at the same precedence, the result is CONFLICT. The resolver does not select by timestamp, ID, or arbitrary ordering.
- A lower-precedence value is recorded as overridden when a higher-precedence value wins.
- An invalid, withdrawn, or expired assignment is not eligible; the resolver records why it was excluded.

Every resolution result records the selected assignment revision, context, source, definition version, evaluation instant, and all considered/overridden assignments.

There is no implicit merge of single-valued properties. For multi-valued properties, values are treated as a set or ordered list only as specified by the PropertyDefinition. No aggregation across contexts is performed in P0.

A property definition version must match exactly between requirement and assignment in P0. Cross-version compatibility requires a separately versioned, explicit mapping rule and is outside the first implementation.

## 4. Versioning

- PropertyDefinition versions preserve meaning and validation semantics.
- PropertyAssignment revisions are immutable once referenced by a published profile or run.
- ParticipantProfile and RoleContextProfile versions are immutable snapshot manifests listing exact assignment revisions.
- RoleTemplate versions preserve role properties, defaults, and constraints.
- ProjectRequirementProfile versions preserve project requirements and effective policy overrides.
- MatchingRun pins all relevant profile, assignment, definition, template, requirement, and rule versions plus the evaluation instant.
- NegotiationSession pins its MatchingRun and all source snapshots. P0 does not permit in-place amendment of that context.
- AgreementDraft pins the exact accepted negotiation decisions and source versions.

Publishing a new version never mutates an existing MatchingRun, NegotiationSession history, or AgreementDraft. A current-state comparison may mark an old run/session/draft as stale, but staleness does not alter its content.

## 5. Relationship overview

```text
PropertyDefinition ──< PropertyAssignment
       │                       │
       ├── RoleTemplate ────────┤
       │        │               │
       │        └── RoleAssignment >── Participant
       │                 │              │
       │                 │              └── ParticipantProfile
       │                 └── RoleContextProfile
       │
Project ──< ProjectRequirementProfile
                    │
                    └── PropertyRequirementPolicy

ProjectRequirementProfile + RoleAssignment + pinned profile versions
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
```

## 6. Decisions fixed for P0

The following decisions are normative for the first implementation:

1. Profile versions are immutable snapshot manifests over immutable PropertyAssignment revisions.
2. Value contexts are limited to ParticipantProfile and RoleContextProfile. The latter has precedence for its exact RoleAssignment.
3. Same-precedence competing values produce CONFLICT; there is no implicit last-write-wins rule.
4. No cross-context aggregation is performed. Multi-value semantics must be explicit in the property definition.
5. PropertyDefinition versions must match exactly. Compatibility mappings are out of scope.
6. RoleTemplate properties are unconditional in P0. Conditional property activation is deferred.
7. P0 negotiation has exactly two principal parties: the project-side party and the candidate participant. Representatives act for a principal; they are not additional principals.
8. Material requirement changes require a new MatchingRun and a new NegotiationSession. The old session remains immutable; prior acceptances are not carried forward automatically.
9. A profile update does not mutate an existing session. To negotiate using updated profile values, create a new run and session.
10. Evidence records retain references and decisions; evidence file storage, retention duration, and detailed access policy are infrastructure/security decisions outside P0.

Implementation choices such as programming language, web framework, deployment topology, and physical database schema remain intentionally deferred. The standalone prototype may use its own SQLite database, while domain rules remain persistence-independent.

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

A versioned collection of participant-level PropertyAssignments. It represents reusable information that is not inherently tied to a particular project or role.

The profile version is immutable after publication. Changes create a new version.

### 2.5 RoleTemplate

A reusable definition of a role, including:

- role identifier and version;
- role name and description;
- included PropertyDefinitions;
- default PropertyRequirementPolicy for each property;
- optional accepted value constraints or preference alternatives;
- template lifecycle status.

A template does not itself assign a participant to a project.

### 2.6 Project

A PPAM-local project context. It is not a CLM Project record and has no implicit relationship to CLM storage.

### 2.7 RoleAssignment

Assigns a participant to a role in a project.

It references the participant, project, role template version, and optional role-context profile. One participant may have multiple role assignments. Whether duplicate assignments to the same role are permitted is a project-level rule to be specified explicitly.

### 2.8 RoleContextProfile

A versioned set of property assignments specific to one participant's role assignment. It supplements, and where allowed overrides, participant-level information.

### 2.9 ProjectRequirementProfile

A versioned set of requirements for a project and role context. It references a RoleTemplate version and defines project-specific requested properties, constraints, requirement policies, and any allowed alternatives.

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

The initial proposed value resolution order is:

1. role-context assignment for the specific RoleAssignment;
2. project-specific participant assignment, if the model explicitly supports it;
3. participant profile assignment;
4. no value.

A value is eligible for resolution only if its property definition version is compatible, its validity period applies, and it is not withdrawn or invalidated.

This hierarchy is a proposed default, not an unconditional rule. Each resolved value must record:

- the winning assignment;
- its context and source;
- the versions considered;
- overridden values and the reason they lost;
- any unresolved conflict.

No silent merging is allowed. Multi-valued properties require an explicit merge/aggregation rule in the property definition or requirement policy.

## 4. Versioning

- PropertyDefinition versions preserve meaning and validation semantics.
- RoleTemplate versions preserve the role configuration used by a project.
- ParticipantProfile and RoleContextProfile versions preserve the participant's declared data at a point in time.
- ProjectRequirementProfile versions preserve the requirements and policies.
- MatchingRun pins all relevant versions and rule versions.
- NegotiationSession pins its initial matching/requirement context; permitted amendments are explicit events and must identify the new version.
- AgreementDraft pins the exact accepted negotiation decisions and source versions.

Publishing a new profile version never mutates an existing MatchingRun, NegotiationSession history, or AgreementDraft.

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

## 6. P0 open decisions

The following must be resolved before implementation:

1. Exact supported primitive and structured property types.
2. Whether profile versions are whole-profile snapshots or independently versioned assignments grouped into a snapshot.
3. Whether project-specific participant profiles are first-class entities or represented only through role-context profiles.
4. Rules for multiple values, aggregation, and conflict resolution.
5. Whether a role template may contain conditional properties and, if so, how conditions are evaluated.
6. Representation authority data required for the first release.
7. Whether requirement-profile amendments during negotiation restart matching, create a negotiation amendment, or require a new session.
8. Retention and access policy for evidence.

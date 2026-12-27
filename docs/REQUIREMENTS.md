# PPAM Requirements

**Status:** Draft for P0 review  
**Workstream:** Participant Profiles & Agreement Matching (PPAM)  
**Repository:** CLM-PPAM

## 1. Purpose

PPAM defines and validates a reusable mechanism for:

1. describing participant properties;
2. configuring role templates;
3. maintaining participant profiles in different contexts;
4. expressing project requirements for role assignments;
5. matching candidates against those requirements;
6. negotiating individual property values;
7. composing a traceable agreement draft from values explicitly accepted by the parties.

The work is deliberately independent of the current CLM implementation. Its purpose is to establish and test the domain model and business rules before any integration is attempted.

## 2. Goals

- Make participant capabilities, characteristics, constraints, and preferences explicit and structured.
- Reuse property definitions and role templates across projects.
- Support one participant holding multiple roles, including multiple assignments to the same role where allowed.
- Distinguish global, project-participant, and role-assignment-specific data.
- Respect participant-controlled, property-level disclosure and project isolation.
- Preserve the source, context, verification state, and version of every relevant value.
- Express the importance of each requested property using an explicit policy.
- Explain every matching outcome at property level.
- Support negotiation independently for each property.
- Produce a draft whose values and provenance can be inspected and reproduced.
- Provide an automated test harness for the complete PPAM lifecycle.

## 3. Non-goals and hard boundaries

PPAM does not, in this workstream:

- create or modify CLM Agreement or AgreementVersion records;
- manage CLM identities, ACL, roles, or authorization;
- create financial obligations, principal, repayments, reservations, or ledger entries;
- calculate economic participation or distribute income;
- interpret a negotiated draft as a legally executed agreement;
- silently update an existing agreement when a profile changes;
- depend on CLM tables, services, APIs, migrations, or runtime;
- implement production identity verification or external evidence-provider integrations.

Any later CLM integration must be a separately specified adapter and contract. A PPAM result is data for review, not an instruction to mutate CLM.

## 4. Actors

- **Project owner / requirement author:** defines a project role and its requirements.
- **Participant:** owns or controls a participant profile and responds to requests.
- **Representative / agent:** acts for another participant only when the representation relationship and authority are explicitly recorded.
- **Reviewer / verifier:** evaluates evidence where a policy requires verification.
- **PPAM operator:** configures catalog definitions and templates within the application's own authorization model.

The exact authorization model is an implementation decision. P0 requires that actor identity and the authority under which an action was taken be auditable.

## 5. Functional requirements

### FR-01 — Property catalog
The system shall maintain versioned property definitions with a stable logical identity, type, cardinality, validation rules, units where applicable, and lifecycle status.

### FR-02 — Role templates
The system shall allow a role template to reference reusable properties and define default requirement policies and value constraints for a role.

### FR-03 — Participant profiles
The system shall support immutable reusable ParticipantProfile, ProjectParticipantProfile, and RoleContextProfile versions. A participant may have multiple role assignments.

### FR-04 — Project requirements
The system shall maintain a separately versioned Project Requirement Profile for a project and role assignment context. It shall not conflate this with a project process/workflow profile.

### FR-05 — Context resolution
The system shall resolve applicable property values using the P0 precedence RoleContextProfile, ProjectParticipantProfile, then ParticipantProfile. It shall retain selected, overridden, conflicting, and excluded assignment references.

### FR-06 — Requirement policy
Each requested property shall have an explicit requirement level: MANDATORY, CONTRACTUAL, PREFERRED, OPTIONAL, or INFORMATIONAL.

### FR-07 — Matching
The system shall produce a deterministic, explainable result for each candidate and each requested property. It shall distinguish missing data, unverified claims, verified values, and actual mismatches.

### FR-08 — Matching snapshots
Each MatchingRun shall record exact versions and content hashes for requirements, role template, property definitions, all three profile contexts, assignment revisions, evidence records and verification decisions, disclosure grants/projection, matching rules, and evaluation instant. Later edits or evidence decisions shall not rewrite its result.

### FR-09 — Negotiation
The system shall support proposals, counterproposals, acceptance, rejection, and withdrawal at property level, with a complete immutable event history.

### FR-10 — Agreement draft
The system shall compose a draft only from values explicitly agreed by the relevant parties and selected under an explicit, auditable inclusion rule. It shall report unresolved required items.

### FR-11 — Provenance
Every composed parameter shall be traceable to the accepted negotiation decision and the source profile assignment or explicit negotiated value from which it originated.

### FR-12 — Reproducibility
The same immutable inputs and rules shall produce the same matching and composition results.

## 6. Non-functional requirements

- **Determinism:** no hidden or time-dependent scoring behavior.
- **Auditability:** state-changing actions record actor, time, context, and reason where required.
- **Version safety:** historical snapshots remain readable and immutable.
- **Testability:** domain logic is testable without UI, network, database, or CLM.
- **Portability:** domain rules do not depend on a specific persistence engine.
- **Data integrity:** invalid types, invalid units, contradictory policies, and unauthorized state transitions are rejected.
- **Explainability:** a result includes rule identifiers and human-readable reasons, not only a score or status.

## 7. Design principles

1. A property definition describes what a value means; it does not determine how important the property is in every project.
2. Requirement importance belongs to the role/project context, not globally to the property.
3. A declared value is not automatically verified.
4. Unknown is not equivalent to false, absent, or mismatched.
5. Negotiation agreement on one property is not agreement on the whole draft.
6. Matching is an assessment of fit, not a legal or economic commitment.
7. Profiles and matching runs are versioned; historical results are never silently recalculated.
8. Hidden or undisclosed values are never treated as negative facts or mismatches.
9. Profile disclosure is property-scoped, purpose-scoped, and project-scoped; access to one project does not reveal another project's data.
10. All future integration with CLM is explicit and one-way until a separate integration design is approved.

## 8. P0 deliverables

- agreed domain vocabulary and boundaries;
- entity and relationship model;
- business rules and validation rules;
- matching specification;
- negotiation state model;
- agreement draft composition specification;
- independent test strategy and acceptance scenarios;
- list of unresolved decisions required before implementation.

## 9. Exit criteria

P0 is complete only when the documents agree on terminology, lifecycle, versioning, precedence, requirement levels, matching outcomes, negotiation transitions, composition rules, and testable acceptance criteria. The normative P0 decisions are consolidated in [P0 Decisions](P0_DECISIONS.md). Technology choices intentionally deferred to implementation are not domain blockers.

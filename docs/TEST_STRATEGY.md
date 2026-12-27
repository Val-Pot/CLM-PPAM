# PPAM Test Strategy

**Status:** Draft for P0 review

## 1. Objective

Validate PPAM as an independent domain capability before any integration with CLM. The test suite must detect business-rule defects without requiring CLM services, tables, APIs, credentials, or runtime.

## 2. Test boundaries

- PPAM owns its fixtures, test database, test harness, and CI workflow.
- Domain tests run without persistence and without network access.
- Persistence tests use a PPAM-owned database and schema.
- No CLM database or service is used as a fixture.
- No test creates a real CLM Agreement, AgreementVersion, reservation, obligation, or LedgerEntry.
- SQLite is the proposed first persistence/test engine for the standalone prototype. Domain rules must remain independent of SQLite-specific behavior.

## 3. Test layers

### T1 — Unit tests
Test small deterministic functions and value objects:
- property type and cardinality validation;
- unit normalization;
- requirement policy validation;
- context precedence;
- comparison functions;
- ranking contribution;
- state transition guards;
- provenance construction.

### T2 — Component tests
Test complete domain components:
- profile resolver;
- Matching Engine;
- Negotiation Engine;
- Agreement Draft Composer.

Use in-memory snapshots and controlled clocks/IDs where needed.

### T3 — Persistence tests
Test storage and retrieval of PPAM-owned versions, snapshots, events, and drafts:
- constraints and foreign keys;
- immutable historical versions;
- append-only event history;
- transaction boundaries;
- idempotency keys;
- deterministic reload/replay.

### T4 — Contract tests
Validate the explicit interfaces between PPAM components:
- profile resolver output to Matching;
- Matching result to Negotiation;
- Negotiation snapshot to Composer;
- serialized draft and provenance schema.

### T5 — Scenario tests
Run end-to-end PPAM scenarios without CLM:
1. define properties and a role template;
2. create a project and requirement profile;
3. register multiple participants and profile values;
4. resolve context-specific values;
5. run matching and compare candidates;
6. negotiate several properties;
7. compose a draft;
8. inspect provenance and unresolved items.

### T6 — Regression tests
Every accepted defect and approved business scenario becomes a stable regression fixture. Expected results are reviewed and versioned.

## 4. Required test groups

### A. Property catalog and profiles
- valid and invalid value types;
- required and optional cardinality;
- enumeration/range/unit validation;
- multiple values and ordering;
- missing values;
- expired and withdrawn assignments;
- definition version changes;
- role-context override over project-participant and participant profiles;
- project-participant override over global participant profile;
- property-level disclosure grant and revocation; hidden value yields UNKNOWN without disclosure;
- same-level conflicting assignments produce CONFLICT, not last-write-wins;
- exact PropertyDefinition version mismatch is rejected;
- participant with multiple roles;
- historical profile retrieval.

### B. Requirement policy
- all five requirement levels;
- missing policy;
- conflicting template and project policy;
- explicit project override;
- evidence requirements;
- negotiability;
- missing/unverified consequences;
- explicit scoring weights;
- preference order separate from requirement level.

### C. Matching
- full match and partial match;
- mandatory mismatch;
- mandatory unknown;
- unverified and rejected evidence;
- declared mandatory mismatch when evidence is NOT_REQUIRED;
- provisional claim mismatch while required evidence remains unverified;
- evidence decision snapshot is pinned and later decisions do not rewrite prior runs;
- EVIDENCE_REJECTED retains reviewer, timestamp, and reason;
- contractual discrepancy without automatic rejection;
- preferred scoring;
- no implicit score for optional/informational;
- hard failure cannot be offset by score;
- unit conversion;
- multi-value comparison;
- tie handling;
- stale requirement/profile versions;
- repeatability and stable output order.

### D. Negotiation
- proposal, counterproposal, accept, reject, withdraw;
- exact revision acceptance;
- partial agreement;
- independent property states;
- invalid authority/representation;
- duplicate command idempotency;
- stale revision conflict;
- concurrent commands;
- profile updates leave the current session pinned;
- material requirement/profile/evidence/disclosure change starts a new MatchingRun and NegotiationSession;
- prior agreed term is not transferred automatically;
- explicit REPROPOSE_PRIOR_TERM requires a fresh counterparty acceptance;
- proposer assent and counterparty acceptance;
- counterproposal and acceptance of the exact new revision;
- agreed terms cannot be reopened in place;
- event replay and session completion.

### E. Composer
- complete and incomplete draft;
- unresolved contractual value;
- mandatory qualification evidence not satisfied;
- mandatory qualifications recorded separately from negotiated terms;
- proposal without counterparty acceptance;
- superseded proposal;
- missing provenance;
- negotiated value without profile assignment;
- repeated composition;
- non-CONTRACTUAL inclusion requires an explicit authorized DraftInclusionDecision;
- CONTRACTUAL terms cannot be deselected in a COMPLETE draft;
- MANDATORY qualifications are separate from negotiated terms;
- immutable prior draft;
- no CLM side effects.

### F. Audit and reproducibility
- immutable versions;
- append-only events;
- actor and timestamp attribution;
- stable MatchingRun result;
- stable composition hash;
- old snapshots readable after new versions are published;
- disclosure revocation affects future runs but does not rewrite history.

## 5. Test data design

Use synthetic, clearly labeled participants and projects. Include at least:
- three candidates for one role;
- a role with mandatory, contractual, preferred, optional, and informational properties;
- one candidate with a mandatory verified mismatch;
- one candidate with unknown/unverified mandatory information;
- one candidate who passes mandatory checks but has an unresolved contractual term;
- at least two negotiable properties;
- one multi-role participant;
- one represented participant/agent scenario.

Fixtures must be deterministic. Avoid real personal data and real identity documents.

## 6. Acceptance gates

### Gate P0 — Specification
- no unresolved domain contradiction among documents;
- all P0 domain decisions are fixed in P0_DECISIONS.md;
- deferred technology/infrastructure choices are explicitly identified as implementation decisions;
- every normative rule has at least one test scenario.

### Gate P1 — Profile resolution and matching pilot
- the three-context resolver and property validation pass for the defined pilot fixtures;
- the two-candidate scenarios in [P1_ACCEPTANCE_SCENARIOS.md](P1_ACCEPTANCE_SCENARIOS.md) all pass;
- eligibility and pre-negotiation readiness aggregation are correct;
- evidence and disclosure snapshots are pinned and reproducible;
- no ranking, UI, CLM, or production persistence is required.

### Gate P2 — Matching expansion and ranking
- broader mandatory, contractual, preferred, optional, and informational cases pass;
- ranking, weights, tie handling, and missing-value scoring are explicit and tested;
- no hidden scoring;
- identical snapshots produce identical results;
- expanded matching remains executable without CLM.

### Gate P3 — Negotiation
- every permitted transition is tested;
- forbidden transitions are rejected;
- duplicate and concurrent commands behave safely;
- event replay reproduces the same state.

### Gate P4 — Composer
- only agreed values are included;
- completeness rules are enforced;
- every parameter has provenance;
- repeated composition is deterministic;
- no CLM side effects exist.

### Gate P5 — PPAM scenario
- complete scenario from role requirements to draft passes;
- incomplete and rejected scenarios produce explicit diagnostics;
- regression suite passes from a clean environment.

## 7. Reporting

Each test run should report:
- test suite and version;
- commit SHA;
- environment/runtime versions;
- passed, failed, skipped counts;
- failed test names and diagnostics;
- fixture/scenario identifier;
- duration;
- whether persistence was involved.

A green test result is meaningful only for the exact commit and configuration reported.

## 8. CI policy

CI must run on pull requests and pushes to the working branches. P0 may initially validate Markdown links, document structure, and consistency checks. Once code exists, unit and component tests must run before persistence and scenario suites.

No CLM workflow is invoked from PPAM CI.


## 9. First implementation pilot

The pilot's scope and acceptance criteria are maintained in two focused documents to avoid duplication:

- [P1_PILOT_SCOPE.md](P1_PILOT_SCOPE.md) — implementation boundary and exit gate.
- [P1_ACCEPTANCE_SCENARIOS.md](P1_ACCEPTANCE_SCENARIOS.md) — synthetic fixtures and exact expected results.

These two documents are the single source of detail for P1. This test strategy defines the test layers and acceptance gates; it does not duplicate the pilot scenarios.

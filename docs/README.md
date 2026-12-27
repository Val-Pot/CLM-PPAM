# PPAM Specification

This directory contains the P0 domain specification for the independent Participant Profiles & Agreement Matching workstream.

## Documents

| Document | Purpose |
|---|---|
| [Requirements](REQUIREMENTS.md) | Scope, goals, non-goals, functional and non-functional requirements |
| [Domain Model](DOMAIN_MODEL.md) | Entities, relationships, context resolution, and versioning |
| [Business Rules](BUSINESS_RULES.md) | Normative rules for properties, policies, matching, negotiation, and drafts |
| [Matching Specification](MATCHING_SPEC.md) | Deterministic candidate evaluation and explainable results |
| [Negotiation Specification](NEGOTIATION_SPEC.md) | Property-level negotiation lifecycle and concurrency rules |
| [Composer Specification](COMPOSER_SPEC.md) | Traceable, non-binding agreement draft composition |
| [Test Strategy](TEST_STRATEGY.md) | Independent test layers, fixtures, and acceptance gates |
| [P0 Decisions](P0_DECISIONS.md) | Normative decisions closing the initial specification gaps |
| [CLM Alignment](CLM_ALIGNMENT.md) | Boundary and reconciliation with CLM documentation |
| [P1 Pilot Scope](P1_PILOT_SCOPE.md) | Narrow first executable profile-resolution and matching slice |
| [P1 Acceptance Scenarios](P1_ACCEPTANCE_SCENARIOS.md) | Synthetic fixtures and expected outcomes for the first matching pilot |

## Delivery stages

- **P0 — Specification:** align vocabulary, boundaries, model, rules, and test criteria.
- **P1 — Profile resolution and matching pilot:** implement three-context profile resolution and deterministic matching for one role and two synthetic candidates; pass the scenarios in P1_ACCEPTANCE_SCENARIOS.md.
- **P2 — Matching expansion and ranking:** add broader matching cases, ranking, weights, and tie handling after P1 is accepted.
- **P3 — Negotiation:** implement property-level state transitions and event history.
- **P4 — Composer:** create traceable PPAM-only drafts.
- **P5 — PPAM scenario:** validate the complete standalone workflow.
- **P6 — Integration contract:** define a future explicit handoff to CLM; no CLM changes are included in P0.

## P0 implementation policy

P0 is documentation only. Do not add production code, database schema, migrations, API endpoints, UI, or CLM integration until the specification is reviewed. Normative domain decisions are fixed in P0_DECISIONS.md; technology choices remain deferred. The PPAM repository is authoritative for the standalone PPAM domain. CLM-specific agreement lifecycle and integration constraints are documented separately in CLM_ALIGNMENT.md.

The proposed standalone persistence prototype may use its own SQLite database later. Domain rules must remain independent of the persistence engine.

# PPAM Documentation

The normative P0 domain specification and the P1 executable implementation are kept separate.

## Normative specification

- [Requirements](REQUIREMENTS.md)
- [Domain Model](DOMAIN_MODEL.md)
- [Business Rules](BUSINESS_RULES.md)
- [Matching Specification](MATCHING_SPEC.md)
- [Negotiation Specification](NEGOTIATION_SPEC.md)
- [Composer Specification](COMPOSER_SPEC.md)
- [Test Strategy](TEST_STRATEGY.md)
- [P0 Decisions](P0_DECISIONS.md)
- [CLM Alignment](CLM_ALIGNMENT.md)
- [P1 Pilot Scope](P1_PILOT_SCOPE.md)
- [P1 Acceptance Scenarios](P1_ACCEPTANCE_SCENARIOS.md)
- [P2 Ranking Specification](P2_RANKING_SPEC.md)

## Executable implementation

- [P1 Implementation Decisions](IMPLEMENTATION_DECISIONS.md) — runtime choice and intentionally limited prototype boundary.
- [P1 Implementation Status](P1_IMPLEMENTATION_STATUS.md) — delivered scope, local test result, and outstanding acceptance gates.
- [Repository README](../README.md) — how to run the implementation and tests.

## Delivery stages

- **P0 — Specification:** completed as documentation in the preceding specification PRs.
- **P1 — Profile resolution and matching pilot:** accepted and merged into `main`.
- **P2 — Matching expansion and ranking:** ranking engine, coverage threshold, matching-batch validation, and acceptance tests implemented on the active feature branch; pending CI/review.
- **P3 — Negotiation:** not implemented.
- **P4 — Composer:** not implemented.
- **P5 — PPAM scenario:** not implemented.
- **P6 — Integration contract:** not implemented; any future CLM adapter requires a separate approved contract and CLM change.

P1 and P2 remain standalone in-memory components. They introduce no persistence schema, production API, UI, identity integration, or CLM dependency.

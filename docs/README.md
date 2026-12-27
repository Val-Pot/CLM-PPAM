# PPAM Documentation

The normative domain specification and executable prototype are maintained separately.

## Normative specifications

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

## Implementation status

- [P1 Implementation Decisions](IMPLEMENTATION_DECISIONS.md)
- [P1 Implementation Status](P1_IMPLEMENTATION_STATUS.md)
- [P3 Implementation Status](P3_IMPLEMENTATION_STATUS.md)
- [P4 Implementation Status](P4_IMPLEMENTATION_STATUS.md)
- [Repository README](../README.md)

## Delivery stages

- **P0 — Specification:** completed and merged.
- **P1 — Profile resolution and matching:** accepted and merged into `main`.
- **P2 — Matching expansion and ranking:** accepted and merged into `main`.
- **P3 — Negotiation:** merged into `main` in PR #6.
- **P4 — Agreement Draft Composer:** implemented on `feat/p4-agreement-draft-composer`; awaiting CI and review.
- **P5 — PPAM scenario/UI:** not implemented.
- **P6 — Future integration contract:** not implemented. Any CLM adapter requires a separate approved contract and separately approved CLM changes.

P1–P4 remain standalone in-memory components. They introduce no persistence schema, production API, UI, production identity integration, or CLM dependency.

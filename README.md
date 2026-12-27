# CLM-PPAM — Participant Profiles & Agreement Matching

Standalone PPAM domain prototype. PPAM is independent of CLM and does not create CLM records or economic effects.

## Runtime

- PHP 8.2 or newer
- No Composer dependencies
- No database, network services, UI, or CLM runtime

## Run the acceptance suites

```bash
php tests/run.php
php tests/negotiation.php
php tests/composer.php
```

The P1/P2 runner executes profile resolution, matching, ranking, and boundary scenarios. The P3 runner executes the negotiation event and transition scenarios. Both runners exit non-zero on failure. The P1/P2 runner writes `build/ppam-test-report.json`.

## Implemented domain slices

- **P1 — Profile resolution and matching:** three-context precedence, scoped disclosure projection, evidence-aware outcomes, eligibility, and pre-negotiation readiness.
- **P2 — Deterministic ranking:** explicit PREFERRED-property scoring, minimum coverage, same-batch validation, stable ranking hashes, and competition ties.
- **P3 — Negotiation engine:** immutable session context, two-principal negotiation, exact-revision offers and acceptance, counterproposals, rejection, withdrawal, scoped representative authority, idempotency, optimistic revision checks, append-only event replay, and explicit prior-term re-proposal.
- **P4 — Agreement Draft Composer:** deterministic non-binding draft composition, mandatory qualification section, contractual term provenance, explicit inclusion snapshots, completeness diagnostics, and immutable content hashes.

## Architecture and boundaries

- `src/PPAM.php` — P1 matching core and P2 ranking engine.
- `src/Negotiation.php` — standalone P3 negotiation engine.
- `src/AgreementDraft.php` — standalone P4 Agreement Draft Composer.
- `tests/run.php` — P1/P2 acceptance and boundary scenarios.
- `tests/negotiation.php` — P3 negotiation acceptance scenarios.
- `tests/composer.php` — P4 composition acceptance scenarios.
- `bootstrap.php` — source bootstrap.
- `.github/workflows/ci.yml` — PHP CI matrix.

See [P4 Composer specification](docs/COMPOSER_SPEC.md), [P4 implementation status](docs/P4_IMPLEMENTATION_STATUS.md), [P2 ranking specification](docs/P2_RANKING_SPEC.md), [P3 negotiation specification](docs/NEGOTIATION_SPEC.md), [P3 implementation status](docs/P3_IMPLEMENTATION_STATUS.md), and [P1 implementation decisions](docs/IMPLEMENTATION_DECISIONS.md).

## Current boundary

P1–P4 are standalone in-memory prototypes. There is no persistence schema, production API, UI, production identity integration, trusted server-side MatchingRun creation/orchestration, or CLM adapter. The negotiation engine receives immutable MatchingResult and requirement snapshots; its clock and authority grants are supplied by the application boundary. Production use requires trusted identity/authority validation, server-side time, atomic persistence and concurrency control, and durable append-only event storage. PPAM creates no CLM Agreement, AgreementVersion, ACL, obligation, reserve, repayment, or ledger entry.

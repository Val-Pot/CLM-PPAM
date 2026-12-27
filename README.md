# CLM-PPAM — P1 profile resolution and matching core

Standalone Participant Profiles & Agreement Matching prototype.

## Runtime

- PHP 8.2 or newer
- No Composer dependencies
- No database, network services, UI, or CLM runtime

## Run the PPAM acceptance suite

```bash
php tests/run.php
```

The test runner executes the P1 profile/matching scenarios, P2 ranking scenarios, and boundary tests. It exits non-zero on failure and writes `build/ppam-test-report.json`. The report includes scenario status and duration, PHP version, commit SHA when running in GitHub Actions, evaluation instant, and baseline input snapshot hashes.

## Implemented

- Three-context profile resolution: RoleContextProfile > ProjectParticipantProfile > ParticipantProfile.
- Immutable in-memory profile and assignment snapshots.
- Property/project/role/purpose/time-scoped disclosure projection before matching.
- Evidence-aware matching with pinned evidence decisions and immutable references/hashes.
- MATCH, MISMATCH, NEGOTIABLE, UNKNOWN, UNVERIFIED, EVIDENCE_REJECTED, and CONFLICT outcomes.
- Independent eligibility and pre-negotiation agreement-readiness aggregation.
- ANY_OF set comparison for BACKEND_STACK.
- Deterministic result ordering and SHA-256 input snapshot hashing.
- Project-facing JSON excludes internal resolver audit trace.

## Architecture

- `src/PPAM.php` — P1 profile/matching core and P2 deterministic ranking engine.
- `tests/run.php` — synthetic Candidate A/B fixtures, acceptance scenarios, boundary tests, and test report generation.
- `bootstrap.php` — source bootstrap.
- `.github/workflows/ci.yml` — PHP 8.2/8.3/8.4 CI matrix.

See [P2 ranking specification](docs/P2_RANKING_SPEC.md), [P1 implementation decisions](docs/IMPLEMENTATION_DECISIONS.md), [implementation status](docs/P1_IMPLEMENTATION_STATUS.md), [pilot scope](docs/P1_PILOT_SCOPE.md), and [acceptance scenarios](docs/P1_ACCEPTANCE_SCENARIOS.md).

## Current boundary

P2 implements outcome-based ranking for explicitly configured PREFERRED properties, with a mandatory profile-level minimum coverage threshold and same-batch evaluation-time validation. Negotiation, Composer, representatives, numeric preference curves, production identity/authorization integration, evidence binary storage, persistence schema, API, UI, and CLM adapter remain outside the current prototype. PPAM creates no CLM records or economic effects.

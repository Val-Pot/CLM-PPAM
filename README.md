# CLM-PPAM — Participant Profiles & Agreement Matching

Standalone PPAM domain prototype. PPAM is independent of CLM and does not create CLM records or economic effects.

## Runtime

- PHP 8.2 (single CI target)
- No Composer dependencies
- PPAM-owned SQLite persistence for the P6 lifecycle pilot; no production network service, UI, or CLM runtime

## Run the acceptance suites

```bash
php tests/run.php
php tests/negotiation.php
php tests/composer.php
php tests/agent_scenarios.php
php tests/disclosure_persistence.php
php tests/lifecycle_persistence.php
```

The P1/P2 runner executes profile resolution, matching, ranking, and boundary scenarios. The P3 runner executes negotiation transitions. The P4 runner executes draft composition. The P5 runner exercises the structured agent command contract over P3/P4. The P1/P2 runner writes `build/ppam-test-report.json`. The lifecycle persistence test starts four independent PHP processes against a temporary SQLite file.

## Implemented domain slices

- **P1 — Profile resolution and matching:** three-context precedence, scoped disclosure projection, evidence-aware outcomes, eligibility, and pre-negotiation readiness.
- **P2 — Deterministic ranking:** explicit PREFERRED-property scoring, minimum coverage, same-batch validation, stable ranking hashes, and competition ties. The pilot entry point requires SCORE with zero for missing values.
- **P3 — Negotiation engine:** immutable session context, two-principal negotiation, exact-revision offers and acceptance, counterproposals, rejection, withdrawal, scoped representative authority, idempotency, optimistic revision checks, append-only event replay, and explicit prior-term re-proposal.
- **P4 — Agreement Draft Composer:** deterministic non-binding draft composition, mandatory qualification section, contractual term provenance, explicit inclusion snapshots, completeness diagnostics, and immutable content hashes.
- **P5 — Agent scenario contract:** structured command names and envelopes, revision-aware state handoff, agent-style end-to-end negotiation-to-draft tests, and explicit production boundaries.
- **P6 — Shared CLM MCP integration:** private API contract, SQLite disclosure history, durable profile/requirement/matching/ranking/negotiation/draft lifecycle, current disclosure revalidation, and a CI-only shared MCP bridge.

## Architecture and boundaries

- `src/PPAM.php` — P1 matching core and P2 ranking engine.
- `src/DisclosurePersistence.php` — append-only SQLite grant revisions, revocation history, trusted matching projection, and negotiation-start consent guard.
- `src/LifecyclePersistence.php` — explicit JSON codecs and PPAM-owned SQLite persistence for profile snapshots, requirement versions, role assignments, MatchingRuns, immutable RankingProfiles/RankingRuns, negotiation sessions/events with RankingRun provenance, and drafts.
- `src/Negotiation.php` — standalone P3 negotiation engine.
- `src/AgreementDraft.php` — standalone P4 Agreement Draft Composer.
- `tests/run.php` — P1/P2 acceptance and boundary scenarios.
- `tests/negotiation.php` — P3 negotiation acceptance scenarios.
- `tests/composer.php` — P4 composition acceptance scenarios.
- `tests/agent_scenarios.php` — P5 in-process agent command contract harness.
- `tests/disclosure_persistence.php` — durable disclosure grant, revocation, scope, and projection acceptance tests.
- `tests/lifecycle_persistence.php` / `tests/lifecycle_worker.php` — full lifecycle acceptance across four independent PHP processes.
- `docs/AGENT_TOOL_CONTRACT.md` — P5 command contract and production boundary.
- `docs/P6_CLM_MCP_INTEGRATION.md` — P6 shared CLM MCP integration contract and production gates.
- `docs/P6_PHP_INTERNAL_API.md` — P6 private Python-to-PHP application API v1 contract.
- `docs/P6_LIFECYCLE_PERSISTENCE.md` — SQLite lifecycle persistence, transaction boundaries and process-restart acceptance.
- `bootstrap.php` — source bootstrap.
- `.github/workflows/ci.yml` — single-target PHP 8.2 CI.

See [P5 Agent Tool Contract](docs/AGENT_TOOL_CONTRACT.md), [P5 implementation status](docs/P5_IMPLEMENTATION_STATUS.md), [P6 CLM MCP Integration](docs/P6_CLM_MCP_INTEGRATION.md), [P4 Composer specification](docs/COMPOSER_SPEC.md), [P2 ranking specification](docs/P2_RANKING_SPEC.md), [P3 negotiation specification](docs/NEGOTIATION_SPEC.md), and [P1 implementation decisions](docs/IMPLEMENTATION_DECISIONS.md).

## Current boundary

P1–P5 domain engines remain standalone components, while P6 now has a PPAM-owned SQLite lifecycle repository for immutable profile snapshots, requirement versions, role assignments, MatchingRuns, negotiation session contexts/events, and draft artifacts. `startAndPersistSession()` runs current disclosure revalidation and session creation in one `BEGIN IMMEDIATE` transaction when the disclosure repository and lifecycle repository share the same PDO connection. A four-process PHP acceptance test proves profile → matching → negotiation → draft recovery after real process exits. The private HTTP/MCP adapter is still CI-only; provider-backed PPAM identity, production HTTP routing, production deployment, and production exposure approval remain outstanding. The private HTTP contract is specified, but there is no production HTTP route, production identity mapping, trusted MatchingRun orchestration, production CLM adapter, or approved MCP registration. The disclosure repository is an isolated persistence slice, not a claim of overall PPAM production readiness. P5's agent harness is test-only and uses synthetic fixtures. Production use requires trusted identity/authority validation, server-side time, current disclosure revalidation, atomic persistence and concurrency control, and durable append-only event storage. PPAM creates no CLM Agreement, AgreementVersion, ACL, obligation, reserve, repayment, or ledger entry.

# P6 — SQLite lifecycle persistence pilot

**Status:** Implemented and covered by a four-process PHP acceptance test.  
**Scope:** Persist one trusted PPAM lifecycle from immutable profile and requirement snapshots through matching, negotiation and draft recovery.  
**Not production approval:** The CI MCP adapter still uses synthetic test fixtures and session-backed state; no production HTTP route or provider-backed PPAM identity resolver is enabled.

## Stored aggregates

SqliteLifecycleRepository owns these PPAM tables:

| Table | Purpose | Mutation policy |
|---|---|---|
| ppam_profile_snapshots | Immutable participant profile versions and typed assignments | Insert-only |
| ppam_requirement_profiles | Immutable requirement profile versions and exact property definition pins | Insert-only |
| ppam_role_assignments | Pilot role assignment identity and scope | Insert-only |
| ppam_matching_runs | Immutable MatchingResult snapshots and provenance | Insert-only |
| ppam_ranking_profiles | Immutable versioned scoring policies and requirement-profile binding | Insert-only |
| ppam_persisted_ranking_runs | Immutable comparative results, candidate provenance, scores, ranks and input hash | Insert-only |
| ppam_negotiation_sessions | Immutable negotiation context snapshot | Insert-only |
| ppam_negotiation_session_heads | Current event revision for optimistic concurrency | Compare-and-swap update |
| ppam_negotiation_events | Append-only negotiation event history | Insert-only; unique event and idempotency keys per session |
| ppam_agreement_drafts | Immutable JSON draft artifacts keyed by draft ID/version, with independent SHA-256 payload seal | Insert-only; payload integrity verified on read |

Disclosure grants and revocations remain in the separate PPAM-owned tables created by SqliteDisclosureGrantRepository.

## Serialization

LifecycleJsonCodec writes canonical JSON and reconstructs typed domain values through explicit constructors and backed-enum parsing. It does not use PHP serialize() or unserialize(). Persisted snapshots are revalidated by their domain constructors during hydration.

## Transaction and concurrency boundaries

- startAndPersistSession() begins BEGIN IMMEDIATE, invokes NegotiationEngine::startSession(), and inserts the immutable session context before committing.
- The injected SqliteNegotiationDisclosureGuard and lifecycle repository must share the same PDO connection. This ensures current grant revalidation and initial session persistence occur in the same SQLite write transaction.
- Negotiation event appends compare the expected session revision, verify the immutable event prefix, insert new events, and advance the session head in one write transaction.
- A repeated append with an already-recorded idempotency key and matching command hash returns the persisted session; a stale or different command is rejected.
- RankingProfiles are immutable by (profile_id, version); a repeated identical save is idempotent and different content at the same version is rejected.
- `rankAndPersist()` loads the exact stored RankingProfile and MatchingRuns from the same SQLite repository, validates each participant-to-run binding, applies the pilot zero-for-missing policy, and persists the complete RankingRun in one `BEGIN IMMEDIATE` transaction. It accepts no caller-supplied MatchingResult or score payload.
- RankingRuns are immutable by run ID and content hash; exact replay returns the same result, while reuse with changed inputs or metadata is rejected.
- Negotiation start requires both a persisted RankingRun and one of its exact MatchingRun candidates. The candidate must be `RANKED` and `ELIGIBLE`; participant identity and matching snapshot hash are rechecked against the stored MatchingRun. The selected RankingRun ID is pinned into the immutable negotiation context and returned in session summaries. An unranked MatchingRun cannot be used to bypass candidate selection.
- Drafts are immutable by (draft_id, draft_version), semantic content hash and independent SHA-256 hash of the exact stored JSON bytes. Exact replay requires the same session, semantic hash and payload hash; a reused draft version with different serialized content is rejected.
- Draft persistence validates draft identity, version, session and semantic hash before insert. Read-back verifies the payload hash and cross-checks stored identity fields before returning data. Existing rows are sealed during schema upgrade after metadata consistency checks; inconsistent legacy rows abort migration.
- Draft storage remains a non-binding PPAM artifact. It does not publish, sign or register a CLM Agreement.

The transaction guarantees described here are for the SQLite pilot and its single database connection. They do not replace production load testing, deployment backup/restore rehearsal, or review of multi-process operational policy.

## Acceptance path

tests/lifecycle_persistence.php creates the source profile, requirement version, role assignment and disclosure grants. It then starts four independent PHP CLI processes against the same SQLite file:

1. **Matching process:** reload profile and requirement snapshots, resolve current disclosure, run matching and persist MatchingRun.
2. **Negotiation start process:** reload role, requirements and MatchingRun; revalidate disclosure and atomically persist the new session.
3. **Negotiation process:** reload the session, complete exact-revision proposal/acceptance commands, persist append-only events and compose/store the draft.
4. **Read-back process:** reload the draft in a fresh PHP process and verify status, contractual terms and mandatory qualifications; then simulate out-of-band payload tampering and verify fail-closed integrity rejection.

CI runs this test on the single declared PHP 8.2 target. The same workflow also runs the existing P1–P5 acceptance suites and the separate actual MCP client/server E2E workflow.

## Remaining production gates

- provider-backed PPAM identity mapping and authoritative project/participant/role records;
- trusted production MatchingRun and RankingRun orchestration;
- production identity and authorization for trusted RankingRun orchestration;
- production private HTTP route and approval for RankingRun exposure;
- production private HTTP routes and operation-specific DTOs invoking the repository/application services;
- production retention and operational policy for immutable application idempotency receipts;
- deployment migration, backup/restore, retention and observability policy;
- production concurrency/load testing and operational approval;
- explicit CLM production MCP allow-list approval (currently unchanged and empty).


## Application idempotency receipts

PPAM command responses are stored in `ppam_application_idempotency`, scoped by exact verified issuer, subject, operation and idempotency key. The ledger is append-only: SQLite rejects update and delete attempts. Each response is sealed with SHA-256 over the exact stored JSON bytes; replay validates the input hash and response seal before decoding or returning the prior result. Legacy receipts are checked for valid JSON and a valid input hash, then sealed during an atomic schema upgrade.

Single MatchingRun creation now holds one SQLite write transaction across idempotency lookup, authorization, trusted input resolution, immutable MatchingRun persistence and response receipt insertion. Concurrent retries therefore serialize and return the original receipt; a conflicting payload or corrupted response fails closed. MatchingBatch calls use nested savepoints on the same connection, preserving the batch-level atomic unit.


### Draft inclusion snapshots

Draft inclusion is persisted independently from negotiation acceptance. Each `(session_id, draft_version)` has an immutable sequence of snapshot revisions. A command checks the expected revision under `BEGIN IMMEDIATE`, validates that the property is in the pinned requirement profile and is neither CONTRACTUAL nor MANDATORY, then appends a snapshot containing the effective decision per property. Each decision records its revision, actor, principal, timestamp, action and required exclusion reason. The snapshot has a semantic hash and a SHA-256 seal over the exact stored JSON.

The project-side principal is the only decision-maker in this pilot; the candidate has read access but cannot set draft scope. A composed draft pins the exact inclusion snapshot ID, revision and hash. Once a draft version is composed, its inclusion snapshot is frozen; changes require a new draft version. The decision, snapshot append and application idempotency receipt share one SQLite transaction. Stale revisions and changed idempotency payloads fail closed.

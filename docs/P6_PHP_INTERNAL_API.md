# P6 — Internal Python-to-PHP Application API v1

**Status:** Contract for the first CI integration; not a production API.
**Caller:** Python adapter inside the existing CLM application container.
**Receiver:** Separate PHP 8.2 PPAM service/container on the same Docker Compose host.
**Transport:** Private HTTP/JSON on a dedicated CLM↔PPAM Docker network.
**Non-goal:** MCP transport, public API, CLM database access, or CLM economic operations.

## 1. Deployment boundary

The initial service name is `ppam`; the internal base URL is `http://ppam:8080/internal/v1`.

Deployment requirements:

- CLM and PPAM join a dedicated private network such as `ppam-internal`.
- Caddy and all other public-facing services do not join that network.
- The PPAM service has no host-published port and no public reverse-proxy route.
- The PPAM service has its own process, filesystem/runtime boundary, configuration and future persistence.
- The PPAM container receives no CLM database credentials and cannot connect to the CLM database by application design.
- The service-to-service credential is injected as a deployment secret. It is not stored in Git or passed to MCP clients.
- Network membership is not considered authentication. PPAM validates the dedicated service credential on every request.
- The actual host Compose configuration must be checked before rollout; the repository's server-pilot files are a deployment scaffold, not proof of the live host state.

The Python adapter never forwards the user's bearer token to PHP. It forwards a verified external identity assertion obtained from the authenticated request context.

## 2. HTTP security and common envelope

Every request:

- Uses HTTPS only if traffic ever leaves the same-host private network. The initial same-host Docker bridge may use HTTP because it is not published; service authentication remains mandatory.
- Sends `Authorization: Bearer <CLM_PPAM_SERVICE_TOKEN>`.
- Sends `Content-Type: application/json` and a unique `X-Request-ID`.
- Uses a strict request body limit and operation-specific DTO validation.
- Is rejected if the service credential is missing, invalid or duplicated.
- Does not accept actor IDs, principal IDs, roles, authority grants, timestamps, evidence decisions, MatchingResults or draft inclusion decisions as trusted client input.

Common JSON request envelope:

```json
{
  "schema_version": "1",
  "request_id": "opaque-correlation-id",
  "idempotency_key": "opaque-command-key",
  "verified_identity": {
    "issuer": "https://identity.example/",
    "subject": "provider-subject"
  },
  "payload": {}
}
```

For read-only queries, `idempotency_key` is omitted. For commands, it is mandatory. The Python adapter constructs this envelope from the authenticated request context; MCP arguments cannot populate or override `verified_identity`.

Success response:

```json
{
  "schema_version": "1",
  "request_id": "opaque-correlation-id",
  "ok": true,
  "data": {}
}
```

Failure response:

```json
{
  "schema_version": "1",
  "request_id": "opaque-correlation-id",
  "ok": false,
  "error": {
    "code": "STATE_CONFLICT",
    "message": "The requested state transition is not available.",
    "retryable": false
  }
}
```

Responses contain JSON values only. They never include stack traces, SQL, filesystem paths, internal exception text, credentials or PHP class names.

## 3. Fixed operation routes

All operations use POST so that filters and command DTOs have one bounded, validated body format. The route is fixed in the Python adapter and in the PHP router. No route accepts a client-selected PHP class, method, function or arbitrary command name.

| Method and path | Kind | Required purpose |
|---|---|---|
| `POST /profiles/resolve` | Query | Resolve a published profile snapshot at an explicit evaluation instant |
| `POST /disclosure/resolve` | Query | Resolve current PPAM-owned grant revisions and return only the authorized property projection |
| `POST /matching/run` | Command | Create a trusted MatchingRun from server-resolved inputs |
| `POST /matching/batch` | Command | Create a bounded batch of trusted MatchingRuns from server-resolved inputs |
| `POST /matching/get` | Query | Read a bounded MatchingResult |
| `POST /ranking/get` | Query | Read a persisted RankingRun; project-principal only |
| `POST /ranking/run` | Command | Rank a validated candidate batch |
| `POST /negotiations/start` | Command | Start a session using server-resolved, pinned snapshots |
| `POST /negotiations/propose` | Command | Propose a contractual term |
| `POST /negotiations/counterpropose` | Command | Counter-propose a contractual term |
| `POST /negotiations/accept` | Command | Accept an exact active proposal revision |
| `POST /negotiations/reject` | Command | Reject an exact active proposal revision |
| `POST /negotiations/withdraw` | Command | Withdraw an active proposal |
| `POST /negotiations/complete` | Command | Complete an eligible session whose contractual properties are all agreed |
| `POST /negotiations/get` | Query | Read session state and event provenance |
| `POST /drafts/compose` | Command | Compose a deterministic non-binding draft from trusted snapshots |
| `POST /drafts/get` | Query | Read a bounded draft and validation state |
| `POST /drafts/inclusion/decide` | Command | Append a project-side INCLUDE or EXCLUDE decision for a non-CONTRACTUAL, non-MANDATORY property |
| `POST /drafts/inclusion/get` | Query | Read the latest immutable inclusion snapshot for a session and draft version |

The route table is a candidate fixed vocabulary for the adapter. An operation is not considered implemented merely because its route exists. Each route must have a strict request DTO, response DTO, authorization rule and acceptance tests before registration in the CLM CI MCP adapter.

## 4. Identity and authorization

The trusted identity path is:

1. CLM MCP bearer middleware verifies the external token.
2. CLM resolves the verified issuer/subject and creates a request-local ActorContext.
3. The fixed PPAM Python adapter reads that request-local verified identity; it never reads identity from MCP tool arguments.
4. The adapter authenticates to PPAM with its service credential and forwards only the verified issuer/subject pair.
5. PPAM resolves that pair through its own identity mapping to a PPAM actor.
6. PPAM evaluates project membership, principal participation, operation permissions and representative authority using PPAM-owned policy/data.

The PPAM identity mapping is keyed by the exact `(issuer, subject)` pair and maps to one active PPAM actor. Missing, inactive or ambiguous mappings fail closed. PPAM project administrator grants are separate project-scoped authorization records; they are not principal memberships and cannot be used to act as either negotiation party.

CLM ActorContext proves the authenticated CLM-side identity; it does not grant PPAM permissions. CLM ACL is not reused as a substitute for PPAM authorization. Principal identity is derived from PPAM project/session state, not accepted from the caller as authority.

Representative authority is checked inside PPAM for the exact principal, actor, action, property scope and validity instant. An authority reference supplied by a client is not proof of authority. Administrative closure requires an active PPAM_ADMIN grant for the session project and appends SESSION_ADMIN_CLOSE with the administrator actor, reason and PPAM_ADMIN authority marker. It does not imply agreement or draft completion.

For the CI-only proof, identity mappings and permissions may be deterministic test fixtures. They must be explicitly labelled test-only and must not be promoted as production identity or authorization stores.

### Negotiation start diagnostics

The response from `POST /negotiations/start` must include a `startup_warnings` array derived from the exact MatchingResult pinned to the new session. If a CONTRACTUAL property requires evidence and its pinned evidence state is not `VERIFIED`, include a warning with the property ID, pinned evidence state, and remediation action. Later evidence review does not mutate this snapshot. The warning recommends cancelling the session, creating a new MatchingRun, starting a new session, and explicitly re-proposing prior terms. This is advisory: the session may start, but `complete` rejects it until a new session is created from a suitable MatchingRun.

## 5. Time, idempotency and errors

- PPAM obtains authoritative command timestamps from its own trusted clock/application boundary.
- MCP callers cannot submit `createdAt`, event timestamps, disclosure validity outcomes or authority-check timestamps.
- Evaluation instants are accepted only where the operation's business contract explicitly requires them; they are validated and pinned as part of the run.
- Every mutating request has an idempotency key scoped to the authenticated PPAM actor and operation.
- Repeating the same key with the same canonical command returns the original result without a duplicate event.
- Reusing a key with a different command returns `IDEMPOTENCY_CONFLICT`.
- A network timeout does not authorize a new key or an unguarded retry.
- Stale revisions return `STATE_CONFLICT`; domain validation failures return a stable domain error code.

Initial public error mapping:

| HTTP | Code | Meaning |
|---|---|---|
| 400 | `INVALID_REQUEST` | Invalid envelope, unknown field or malformed DTO |
| 401 | `SERVICE_UNAUTHENTICATED` | Missing or invalid CLM-to-PPAM service credential |
| 403 | `FORBIDDEN` | No PPAM identity mapping or operation is not authorized |
| 404 | `NOT_FOUND` | Requested PPAM object is not visible or does not exist |
| 409 | `STATE_CONFLICT` / `IDEMPOTENCY_CONFLICT` | Stale revision or conflicting retry |
| 422 | `DOMAIN_REJECTED` | Valid DTO but invalid domain transition |
| 500 | `INTERNAL_ERROR` | Persisted idempotency response integrity check failed; the server logs the internal failure by request ID and does not replay the response |
| 503 | `SERVICE_UNAVAILABLE` | PPAM application is temporarily unavailable |

The Python adapter maps these bounded responses to safe MCP tool errors. Internal exception details remain in protected service logs correlated by request ID.

## 6. Persistence boundary

The PPAM service owns PPAM persistence. It does not read or write CLM tables.

The P6 SQLite lifecycle pilot now persists immutable profile snapshots, requirement versions, role assignments, MatchingRuns, RankingProfiles, RankingRuns, negotiation session contexts, append-only negotiation events, and immutable draft JSON artifacts in addition to disclosure grant revisions/revocations. The explicit JSON codec reconstructs typed domain objects; it does not use PHP object serialization. `POST /ranking/get` reads a persisted RankingRun and is restricted to an active PPAM project-principal membership; participant identities cannot read the full cross-candidate ranking.

`SqliteLifecycleRepository::startAndPersistSession()` wraps the mandatory disclosure guard and session insertion in `BEGIN IMMEDIATE`. For that guarantee, the `SqliteDisclosureGrantRepository` injected into `SqliteNegotiationDisclosureGuard` and the lifecycle repository must share the same PDO connection. Negotiation commands are persisted with expected-revision compare-and-swap; event idempotency keys are unique per session. The acceptance test drives profile → matching → negotiation → draft in four independent PHP CLI processes against the same SQLite file.

This is a working SQLite pilot persistence path exposed through the signed private HTTP application boundary and covered by an end-to-end acceptance test. It is not production-ready until PPAM also has:

- provider-backed identity mapping and PPAM authorization records;
- a production /disclosure/resolve route that derives actor, role assignment, and timestamps from trusted PPAM state and invokes the disclosure resolver;
- production application-service routing and operation-specific DTOs;
- durable idempotency records for all application commands;
- production concurrency/load testing beyond the SQLite pilot's session revision compare-and-swap;
- transactional draft inclusion snapshot persistence;
- production recovery, backup/restore and migration rehearsal.

SQLite is the selected engine for the first PPAM pilot persistence implementation. A production database decision and deployment/migration policy remain separate release gates; CLM's database is not inherited.

### Negotiation-start disclosure revalidation (domain guard implemented)

`NegotiationEngine` requires an explicit `NegotiationDisclosureGuard` dependency. The SQLite implementation:

- loads the current PPAM disclosure snapshot for the exact role assignment;
- verifies that every disclosure revision pinned by the MatchingRun is still the current revision;
- rejects revoked, superseded, expired or otherwise unavailable pinned revisions;
- checks every MatchingRun property that carries assignment provenance against a current grant explicitly scoped for `NEGOTIATION`;
- permits a separate current NEGOTIATION-purpose grant, rather than requiring matching and negotiation purposes to share one grant ID.

A historical MatchingRun remains reproducible, but its old grant snapshot is not standing consent to begin a future negotiation. The guard is invoked by `startSession()`, not only by the transport adapter.

This is a fail-closed domain preflight, not yet a production atomic transaction: negotiation sessions and their events are still in memory, so the consent check is not committed atomically with a durable session insert. Production readiness still requires the consent read, idempotency reservation and session creation to share one transaction/locking boundary.

## 7. CI integration scope

The first CI proof should expose only the minimum operations needed to demonstrate the real protocol path:

- a deterministic test-only identity resolver for two independent external identities;
- negotiation start, propose, accept, complete and get;
- draft compose and get;
- at least one denied operation proving PPAM authorization is independent of successful CLM authentication;
- stale revision and idempotent retry cases.

The test fixture may supply a synthetic MatchingResult and immutable profile snapshots internally. MCP clients must not be able to submit those trusted snapshots.

The CI proof runs the real `public/index.php` PHP service as a separate process and calls it through the same signed private HTTP contract used by the CLM Python application client. The MCP request travels through the existing CLM SDK server and an actual MCP client; the CI-only MCP registry delegates through that production client implementation. Direct Python function calls or a session-backed PHP stub do not satisfy acceptance.

CI-only tools use a separate test registry. No PPAM tool is added to the production catalog or production allow-list by this work.

## 8. Production exclusions

This contract does not provide production readiness. It does not implement provider-backed identity mapping for PPAM, persistent authorization, durable storage, trusted MatchingRun orchestration, live disclosure revalidation, multi-process atomicity, legal signatures, a binding agreement, or any CLM economic effect.

PPAM remains a separate domain service. It creates no CLM Agreement, AgreementVersion, ACL, reserve, obligation, principal, repayment, settlement or LedgerEntry.


### Draft inclusion lifecycle

The private boundary exposes `drafts/inclusion/decide` and `drafts/inclusion/get`. Only the active project-side principal may issue an inclusion decision in this pilot. The candidate may read the resulting snapshot but cannot set project-side draft scope. CONTRACTUAL properties are mandatory by policy and MANDATORY properties remain qualification records; neither may be overridden. Each command carries a draft version and expected snapshot revision. PPAM validates the exact property definition version pinned by the session, appends an immutable snapshot revision, and stores its idempotency receipt in the same SQLite transaction. Stale revisions and changed idempotency payloads fail closed. A composed draft version is frozen; changes require a new draft version. Draft composition consumes and pins the exact snapshot revision and hash.

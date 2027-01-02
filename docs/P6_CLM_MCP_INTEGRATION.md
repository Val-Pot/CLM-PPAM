# P6 — Integration with the existing CLM Universal MCP

**Status:** Private API contract, PPAM-owned SQLite lifecycle persistence, durable RankingRun persistence and replay validation, bounded private HTTP application boundary, negotiation-start disclosure revalidation, and CI-only MCP bridge implemented. Provider-backed identity mapping, production MCP bridge/runtime deployment, production authorization storage, load/concurrency qualification and production readiness remain pending.  
**Scope:** Connect PPAM as a domain module through the existing CLM MCP runtime.  
**Non-goal:** Create a second MCP server, duplicate MCP transport/authentication, or let PPAM write CLM economic records.

## 1. Architecture decision

PPAM will not own an MCP server or MCP transport.

The existing CLM MCP layer remains the only MCP host:
- official Python MCP SDK and Streamable HTTP runtime;
- bearer-token verification on every request;
- external issuer/subject identity verification and resolution;
- request-scoped trusted `ActorContext`;
- fixed tool registration and allow-list;
- `CommandEndpoint` / `QueryEndpoint` dispatch;
- Core authorization, transaction/locking, audit and bounded error handling.

PPAM remains a PHP 8.2 domain module. It owns participant-profile, matching, ranking, negotiation and draft semantics. The MCP layer is an adapter, not a second PPAM application layer.

## 2. Verified state of the CLM repository

The current CLM `main` implementation has reusable MCP infrastructure, but it is not yet an approved production tool host:

- `tools/mcp_server/runtime.py` provides the SDK Streamable HTTP app and authenticated composition.
- `tools/mcp_server/auth.py` defines the verified external identity, token-verifier and identity-resolver boundaries. The middleware creates a request-local `ActorContext`; client tool arguments do not supply actor or role identity.
- `tools/mcp_server/catalog_business_server.py` and `contract_business_server.py` contain fixed, operation-specific CI adapters using the shared command/query application surfaces.
- `tools/mcp_server/pilot_application.py` composes an authenticated SQLite pilot.
- `tools/mcp_server/runtime.py:create_local_mcp_server()` intentionally creates an empty tool registry.
- `docs/mcp_tool_catalog.v1.json` currently declares 44 operations, 0 approved, 44 blocked, and an empty `production_mcp_allowlist`. It explicitly prohibits generic client-selected operation names and client-supplied actor/role fields.

Consequently, P6 must not register PPAM tools in a production registry, change the CLM allow-list, or treat CI pilot composition as production approval. Reusing the runtime does not waive the existing exposure gate.

## 3. Domain ownership and security boundaries

### CLM MCP host owns
- network transport and MCP protocol lifecycle;
- bearer authentication and verified external identity;
- creation of request-scoped trusted actor context;
- fixed tool-name registry and exposure policy;
- routing to application endpoints;
- transport-level error mapping and request correlation.

### PPAM owns
- PPAM participant and principal identity mapping after the trusted boundary;
- PPAM-specific authorization and representative authority;
- profile snapshot and disclosure rules;
- matching/ranking orchestration and freshness;
- negotiation state transitions, revisions, idempotency and event history;
- draft inclusion and composition;
- PPAM persistence and concurrency guarantees.

CLM ACL is not assumed to be a complete PPAM permission model. A valid CLM `ActorContext` is authentication context, not automatic permission to perform every PPAM action. PPAM must authorize each domain operation against its own policy.

### Strict separation
- PPAM tools must not create or modify CLM Agreement, AgreementVersion, ACL, reserves, obligations, principal, repayments, settlements or LedgerEntry.
- PPAM draft output is a non-binding PPAM artifact. It is not a CLM agreement and does not trigger CLM economic effects.
- No direct SQL access from the MCP adapter to either domain.
- No generic CRUD wrappers or client-selected command dispatch.

## 4. Python-to-PHP application boundary

The MCP host is Python and the PPAM domain core is PHP. The integration requires one narrow, versioned internal application contract.

### Deployment decision

The initial deployment target is **a separate PHP 8.2 container on the same Docker Compose host as CLM**, not PHP code embedded in the Python container and not a separately managed server.

This follows the current CLM server-pilot deployment scaffold:
- CLM runs as a Python container;
- Caddy is the public reverse proxy;
- Docker Compose provides the deployment boundary and internal bridge network.

For PPAM, the target topology is:
- add a dedicated PHP 8.2 service/container to the same Compose project;
- attach CLM and PPAM to a dedicated private Docker network shared only by those two services;
- keep Caddy outside that PPAM-only network;
- publish no PPAM host port and add no public Caddy route;
- let the Python adapter call the fixed PPAM application endpoint by its internal Compose service name;
- keep PPAM storage and credentials separate from CLM storage and credentials.

The first bridge transport is therefore **private HTTP with versioned JSON DTOs over the dedicated Docker network**. This is service-to-service traffic, not a public PPAM API and not another MCP endpoint. The PPAM service must also authenticate the CLM caller with a dedicated secret (or a later approved stronger workload-identity mechanism); network membership alone is not authentication. Secrets must be injected at deployment and must not be committed.

The Python adapter forwards only server-derived verified external identity (issuer, subject) and correlation metadata. PPAM resolves that identity to its own actor/principal records and applies its own authorization. It must not treat a client-supplied actor ID, CLM role, or raw MCP argument as trusted identity.

The internal endpoint must enforce request-size limits, strict DTO validation, bounded timeouts, safe error mapping and health reporting. Mutating calls require idempotency keys. Automatic retries of mutations are forbidden unless the same idempotency key is reused. The PPAM container has no CLM database credentials and no direct access to CLM tables.

This decision selects the deployment shape and transport for the first implementation. It does not claim that the current pilot scaffold is already a production deployment; the actual host configuration must be checked before rollout.

The contract must have these properties:
1. Versioned request and response envelopes.
2. Fixed operation identifiers; no arbitrary PHP class, method, function or command names from the client.
3. Strict operation-specific input DTOs; unknown fields rejected.
4. Trusted actor/principal context supplied only by the authenticated application boundary, never copied from MCP arguments.
5. PPAM-specific authorization executed inside the PPAM application/domain boundary.
6. Explicit request/correlation ID and idempotency key where the operation mutates state.
7. Bounded JSON-only values and deterministic serialization.
8. Explicit domain error codes mapped to safe MCP errors; no stack traces or internal exception text.
9. No caller-controlled clock, authorization grant, evidence decision, matching result, or draft inclusion decision.
10. No direct database access by the bridge.

The current P5 harness remains a separate in-process contract test and is not promoted as the application boundary. The PPAM-owned SQLite pilot persists profile snapshots, requirement versions, role assignments, MatchingRuns, RankingRuns, negotiation session contexts/events and draft artifacts. Ranking idempotency replay reloads the authoritative immutable RankingRun and validates its persisted content hash instead of trusting only the cached response JSON. `SqliteLifecycleRepository::startAndPersistSession()` couples current disclosure revalidation with session creation in one `BEGIN IMMEDIATE` transaction when both repositories share the same PDO. The four-process PHP acceptance test proves recovery across actual process exits. The private PHP HTTP application boundary now invokes persisted matching, ranking, negotiation and draft operations, verifies a service bearer plus HMAC-bound identity assertion, rejects unknown DTO fields and enforces a 2 MiB request-body ceiling. This is a private application service boundary, not a provider-backed identity resolver or production MCP deployment.

## 5. Internal Python-to-PHP API contract

The selected deployment and wire contract are specified separately in [P6 PHP Internal API v1](P6_PHP_INTERNAL_API.md). That document defines the private Docker network, service authentication, verified identity forwarding, fixed routes, request/response envelopes, idempotency, error mapping and CI-only scope. It does not authorize production exposure.

## 6. Candidate fixed MCP tools

The following names are a candidate vocabulary, not registered tools and not an approved production allow-list:

| Tool | Endpoint | Purpose |
|---|---|---|
| `ppam.profile.resolve` | Query | Resolve a published profile snapshot for an explicit evaluation instant |
| `ppam.matching.run` | Command | Create a trusted, immutable MatchingRun |
| `ppam.matching.get` | Query | Read a bounded MatchingResult |
| `ppam.ranking.run` | Command | Rank a validated candidate batch |
| `ppam.ranking.get` | Query | Read a bounded RankingRun |
| `ppam.negotiation.start` | Command | Start a session pinned to trusted matching/profile snapshots |
| `ppam.negotiation.propose` | Command | Propose a contractual term |
| `ppam.negotiation.counterpropose` | Command | Counter-propose a contractual term |
| `ppam.negotiation.accept` | Command | Accept an exact active proposal revision |
| `ppam.negotiation.reject` | Command | Reject an exact active proposal revision |
| `ppam.negotiation.withdraw` | Command | Withdraw an active proposal |
| `ppam.negotiation.complete` | Command | Complete only an eligible session with every contractual property agreed |
| `ppam.negotiation.get` | Query | Read session state and event provenance |
| `ppam.draft.compose` | Command | Compose a deterministic non-binding draft from trusted snapshots |
| `ppam.draft.get` | Query | Read a bounded draft and its validation state |

Tool contracts must be reviewed individually. In particular, profile resolution, matching and ranking cannot trust client-supplied snapshots or a raw score. Negotiation commands cannot trust client-supplied actor/principal identity or representative authority. Draft composition cannot trust caller-fabricated inclusion decisions.

## 7. Required implementation sequence

### P6.1 — Contract and bridge design
- Define and review operation-specific request/response DTOs, bounded field rules and the domain error taxonomy. The current API v1 document defines the common envelope and candidate routes, not every operation DTO.
- **Selected for the first deployment:** separate PHP 8.2 container on the same Docker Compose host; private HTTP/JSON over a dedicated CLM↔PPAM network; no published PPAM port.
- Before rollout, verify the actual host's Compose deployment, network names, secret injection and storage mounts against this design.
- Define the production PPAM identity mapping from verified issuer/subject to PPAM actor, and the separate derivation of principal identity from PPAM project/session state.
- Define PPAM authorization policy and its authoritative data source; do not substitute CLM ACL.
- Define PPAM-owned persistence, atomic transaction and idempotency boundaries without inheriting CLM tables or database credentials.

### P6.2 — CI-only integration proof
- Add PPAM as a fixed CI-only adapter to the existing CLM MCP SDK runtime; do not create a second MCP server.
- Exercise the actual MCP client/server request path, not only a direct Python function call.
- Route each command/query to a named PPAM application service through the bridge.
- Test two independent authenticated identities and request isolation.
- Test missing/invalid bearer, missing transport scope, unmapped identity, PPAM authorization denial, unknown tool, unknown fields, stale revisions, idempotency and bounded errors.
- Verify that all mutations pass through the PPAM application boundary and that no CLM economic records are created or changed.
- Keep CI registration separate from the production registry.

### P6.3 — Production readiness review
Production exposure remains disabled until all of the following are demonstrated:
- trusted provider-backed identity verification and PPAM identity mapping;
- PPAM-specific authorization and externally verifiable representative authority;
- trusted server-side MatchingRun creation and current disclosure revalidation;
- durable RankingRun snapshots and trusted ranking orchestration;
- production idempotency, concurrency/load, backup/restore and migration rehearsal beyond the SQLite lifecycle pilot;
- operation-specific input/output DTOs, cross-project/object-scope tests and audit coverage;
- actual MCP end-to-end tests through the shared runtime;
- explicit approval of each PPAM operation in the CLM production exposure policy.

## 8. Acceptance criteria

P6 is not accepted merely because a Python adapter can call a PHP script or because the P5 harness passes.

Acceptance requires:
1. No new PPAM MCP server/runtime or duplicate authentication middleware.
2. Fixed PPAM tool registrations in the existing CLM MCP host only.
3. Actual MCP protocol E2E through the existing shared runtime.
4. Trusted request-scoped identity, two-identity isolation and PPAM authorization tests.
5. PHP domain operations reached only through the approved internal application bridge.
6. No client-supplied actor, principal, role, authority grant, timestamp or trusted snapshot.
7. No SQL bypass and no CLM economic side effects.
8. CI-only registration remains separate from production exposure until an explicit approval gate is passed.

## 8.1 P6.2 CI proof (companion pull requests)

The first cross-repository CI-only integration proof is implemented in:
- [CLM PR #97](https://github.com/Val-Pot/CLM/pull/97) — fixed CI-only PPAM tools hosted by the existing CLM MCP SDK runtime.
- [PPAM PR #10](https://github.com/Val-Pot/CLM-PPAM/pull/10) — PHP 8.2 CI HTTP adapter and cross-repository MCP E2E workflow.

The E2E workflow passed on 2026-12-27. It starts the PHP 8.2 PPAM process and the CLM Streamable HTTP MCP server, then drives the scenario using three separate MCP client sessions:
- project principal;
- candidate principal;
- a CLM-authenticated identity that PPAM does not map, which PPAM denies.

Verified path: MCP client → existing CLM bearer middleware / request-scoped identity → fixed PPAM MCP tool → private HTTP/JSON adapter → PHP 8.2 PPAM domain core.

Covered behavior: the workflow seeds only persisted source snapshots (role assignment, requirement profile, candidate profile and disclosure consent). The MCP client then invokes `ppam.matching.run` and `ppam.ranking.run` through the real CLM MCP host, signed private HTTP client and PPAM PHP application; the resulting persisted MatchingRun and RankingRun are read back and used to start the negotiation. The remainder proves PPAM identity denial, mandatory disclosure revalidation, proposal/counterproposal, exact revision acceptance, stale proposal rejection, idempotent replay without duplicate events, session completion, draft composition and draft read-back by the other principal. Matching and ranking are no longer precomputed by the fixture outside the MCP request path.

A separate PPAM lifecycle acceptance suite now exercises the SQLite repository in four independent PHP CLI processes: profile snapshots and requirements are reloaded to run matching; MatchingRun is reloaded to start a session under atomic disclosure revalidation; the session is reloaded to complete negotiations and persist the draft; a final process reads the draft back. See [P6 lifecycle persistence](P6_LIFECYCLE_PERSISTENCE.md).

This MCP E2E itself remains a CI proof only. The PHP adapter uses a synthetic MatchingResult/profile fixture, fixed clock and PHP session-backed state. It does not establish production persistence, live matching/disclosure orchestration, provider-backed identity, production PPAM authorization storage, multi-process atomicity or production deployment. Neither PR changes CLM production tool exposure.

## 9. Current implementation status

| Area | Status |
|---|---|
| Existing CLM MCP SDK/runtime | Exists |
| Shared bearer authentication and request-scoped identity boundary | Exists as infrastructure |
| Fixed CLM CI MCP adapters | Exist |
| CLM production tool allow-list | Empty; all 44 catalogued operations blocked |
| PPAM PHP domain core | P1–P5 domain components plus P6 SQLite lifecycle repository and disclosure guard |
| PPAM trusted application orchestration | Matching can be assembled from persisted profile/requirement snapshots in the SQLite pilot; production identity-to-project orchestration remains pending |
| PPAM disclosure grant history | SQLite append-only grant/revocation repository implemented |
| Negotiation-start disclosure revalidation | Mandatory domain guard; atomic with durable session creation through startAndPersistSession() when both repositories share one PDO |
| PPAM profile/requirement/role/MatchingRun/session/event/draft persistence | SQLite lifecycle repository implemented; four independent PHP processes prove profile → matching → negotiation → draft recovery |
| RankingRun persistence and replay integrity | Implemented in the SQLite pilot with immutable content-hash validation; production-scale concurrency/load qualification remains |
| PHP private HTTP application boundary | Implemented with service bearer authentication, HMAC-bound verified-identity assertion, strict operation DTOs, idempotency and bounded request body; provider-backed identity mapping and production hosting remain pending |
| Python-to-PHP MCP bridge | CI-only private HTTP bridge implemented in companion PR #10; production MCP service/runtime and full operation DTO review remain pending |
| PPAM tools registered in CLM CI MCP runtime | Fixed CI-only tools implemented in companion CLM PR #97; production registry remains empty |
| PPAM production MCP exposure | Prohibited until explicit approval; production allow-list unchanged |

**Decision:** reuse the CLM MCP host; add PPAM as a separately authorized domain adapter only after the PPAM application boundary and CI end-to-end proof exist. Do not create a parallel MCP server and do not weaken the CLM default-deny policy.

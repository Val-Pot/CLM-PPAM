# PPAM Agent Tool Contract — P5

**Status:** P5 test contract, not a production API  
**Scope:** In-process agent-to-domain command flow for negotiation and draft composition  
**Depends on:** P1 matching result, P2 ranking result where candidate selection is used, P3 negotiation, P4 composer

## 1. Purpose

P5 defines a stable command vocabulary and result envelope for an agent that operates PPAM through domain commands. It is deliberately independent of a web interface, HTTP transport, model provider, and agent framework.

The current implementation is an in-process test harness in `tests/agent_scenarios.php`. It proves that an agent-shaped caller can issue structured commands, receive machine-readable results, and continue a scenario using immutable domain snapshots.

This is not a production tool server. The harness uses synthetic fixtures, in-memory state, and a fixed test clock. It does not authenticate real actors, verify external representative authority, refresh disclosure grants, persist events, or provide multi-process concurrency control.

## 2. Tool invocation envelope

Every invocation has:
- `tool`: exact tool identifier;
- `arguments`: object containing only documented arguments.

Success response:

```json
{
  "ok": true,
  "tool": "ppam.negotiation.start",
  "result": {}
}
```

Failure response:

```json
{
  "ok": false,
  "tool": "ppam.negotiation.accept",
  "error": {
    "code": "DOMAIN_REJECTED",
    "message": "..."
  }
}
```

The harness currently uses `DOMAIN_REJECTED` for domain validation failures and `HARNESS_ERROR` for unexpected test-harness failures. Production transport must define a reviewed public error taxonomy and must not expose stack traces or internal exception details.

Unknown tools and command-specific unknown arguments are rejected. Each command accepts only its own documented fields. The caller must not add privilege, timestamp, principal, or authority fields.

## 3. Commands

### `ppam.negotiation.start`

Starts a session from a trusted, immutable MatchingResult, RoleAssignment, and RequirementProfile already supplied to the application boundary.

Arguments:
- `sessionId: string`

The project principal is resolved by the trusted application/test fixture; the agent does not submit a principal identity.

The candidate principal is taken from the pinned RoleAssignment, not from agent input. The project principal is resolved by the trusted application boundary; it is not a command argument.

### `ppam.negotiation.propose`

Arguments:
- `propertyId: string`
- `value: JSON value`
- `expectedPropertyRevision: integer`
- `idempotencyKey: string`

Only CONTRACTUAL properties are accepted by P3. The engine validates actor/principal authority, exact property definition, type, constraint, and expected revision.

### `ppam.negotiation.accept`

Arguments:
- `propertyId: string`
- `proposalRevision: integer`
- `expectedPropertyRevision: integer`
- `idempotencyKey: string`

Acceptance must identify the exact active proposal revision and be performed by the other principal.

### `ppam.negotiation.complete`

Arguments:
- `expectedSessionRevision: integer`
- `idempotencyKey: string`

Completion is allowed only when the MatchingResult is ELIGIBLE and all CONTRACTUAL properties are AGREED.

### `ppam.draft.compose`

Arguments:
- `draftId: string`
- `draftVersion: integer`

The harness creates an empty, version-pinned draft inclusion snapshot. Production callers must supply a trusted, validated DraftInclusionSnapshot through an application boundary; the agent must not fabricate authority or inclusion decisions.

## 4. State and provenance returned to the agent

Negotiation command results expose:
- session ID and status;
- session revision and event count;
- originating MatchingRun ID;
- exact RequirementProfile ID, version, and hash;
- per-property status, property revision, active proposal revision, and agreed proposal revision.

Actor and principal identity are resolved from the authenticated request context by the application boundary. The agent does not submit actorId or principalId. The agent must use returned revisions for the next command. It must not infer state from its own prior message history. On a stale revision error, reload authoritative state before issuing a new command; do not silently increment a revision or retry a changed command under the same idempotency key.

Draft results preserve the P4 contract: status, source session and MatchingRun, pinned profile/template/inclusion/rule references, contractual terms, separate mandatory qualifications, unresolved issues, validation errors, warnings, and content hash.

## 5. Agent responsibilities

The agent may:
- explain the current state using returned domain results;
- ask a principal to supply a missing decision;
- propose a value within the pinned contract;
- request exact-revision acceptance;
- request draft composition after negotiation.

The agent must not:
- claim that a proposal is accepted before an ACCEPT command succeeds;
- treat MANDATORY qualification as a negotiable term;
- treat a PREFERRED/OPTIONAL/INFORMATIONAL inclusion decision as party agreement;
- invent profile values, evidence verification, actor identity, representative authority, timestamps, or consent;
- claim a PPAM draft is signed, legally validated, or registered in CLM;
- write to CLM or create CLM economic effects.

## 6. Upstream matching and candidate selection

P1/P2 remain separate domain components with their existing acceptance suites. P5 consumes their immutable MatchingResult and, where candidate selection is needed, RankingRun result through the trusted application boundary. It does not rerun matching from agent-supplied claims and does not accept a raw candidate score as proof of eligibility.

The P5 harness uses a deterministic synthetic MatchingResult fixture to isolate the agent command contract. It does not claim to replace P1/P2 component tests or prove production orchestration freshness.

## 7. Acceptance scenarios

The P5 harness verifies:
1. complete agent command sequence: start, proposal, exact acceptance, second property proposal/acceptance, completion, and complete draft;
2. incomplete negotiation produces an inspectable INCOMPLETE draft and an unaccepted proposal is not emitted as a term;
3. stale proposal revision returns a failure envelope;
4. identical idempotent retry does not append a duplicate event;
5. unknown tools and unknown arguments are rejected.

## 8. Production boundary — explicitly not implemented

Before a production agent tool server is considered, a separately approved application boundary must provide:
- authenticated actor and principal identities;
- external verification of representative authority;
- trusted server clock and MatchingRun creation;
- current disclosure revalidation before matching/ranking/negotiation;
- durable append-only event storage and atomic optimistic concurrency;
- durable immutable profile, requirement, evidence, inclusion, and draft snapshots;
- request authentication, authorization, rate limits, audit logs, and safe error mapping;
- a transport-specific tool schema and compatibility/versioning policy.

No HTTP endpoint, MCP server, model-specific tool registration, database, UI, or CLM adapter is introduced by P5.

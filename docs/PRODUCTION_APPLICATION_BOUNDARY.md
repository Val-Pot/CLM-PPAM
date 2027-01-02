# PPAM internal application boundary

The HTTP entry point in \`public/index.php\` is a private service-to-service API.
It is not a browser API and must be reachable only from the trusted CLM backend
over TLS or a private network.

## Authentication and identity

Every request must include:

- \`Authorization: Bearer <PPAM_SERVICE_TOKEN>\` — shared service credential,
  at least 32 characters.
- \`X-CLM-Signature: sha256=<hex>\` — HMAC-SHA256 of the exact raw HTTP request
  body, using \`PPAM_IDENTITY_HMAC_SECRET\` (at least 32 characters).
- \`X-Request-Id\` — unique request correlation identifier.

CLM must authenticate its own user/session first, derive the stable identity
issuer and subject from that verified session, construct the request envelope,
and sign the exact serialized bytes. PPAM verifies the signature before
trusting \`verified_identity\`. The identity assertion must never be copied from
untrusted client input. Rotate both credentials through deployment secrets;
do not put them in source control.

PPAM maps \`(issuer, subject)\` to an operator-provisioned actor and project
membership. There is no public HTTP route for provisioning identity bindings
or memberships. Actor IDs, principal IDs, project IDs, and authority grants
are resolved server-side, not accepted as caller-selected authority.

## Persistence

Set \`PPAM_DB_PATH\` to a durable local SQLite file. Do not use \`:memory:\` in
the HTTP process. The adapter enables foreign keys, WAL and FULL synchronous
durability. Back up the SQLite database and protect it as production data.
The disclosure repository and lifecycle repository share one PDO connection
so disclosure revalidation and session creation retain their atomic boundary.

## Routes

All routes are POST with JSON content type and a versioned envelope:

- \`/internal/v1/matching/run\`
- \`/internal/v1/matching/batch\`
- \`/internal/v1/matching/get\`
- \`/internal/v1/ranking/run\`
- \`/internal/v1/ranking/get\`
- \`/internal/v1/negotiations/start\`
- \`/internal/v1/negotiations/get\`
- \`/internal/v1/negotiations/propose\`
- \`/internal/v1/negotiations/counterpropose\`
- \`/internal/v1/negotiations/accept\`
- \`/internal/v1/negotiations/reject\`
- \`/internal/v1/negotiations/withdraw\`
- \`/internal/v1/negotiations/complete\`
- \`/internal/v1/negotiations/admin-close\` (PPAM project administrator only)
- \`/internal/v1/drafts/compose\`
- \`/internal/v1/drafts/get\`

Every mutating operation requires an idempotency key. Request bodies are limited to 2 MiB; declared and actual lengths are checked before JSON decoding. The matching and
negotiation engines resolve profiles, disclosure, authority and current
persisted state on the PPAM side. Client input contains only business command
data and expected revisions; it cannot submit a MatchingRun, projection,
session event, actor or principal identity.

## Provisioning

Provisioning is an operator/deployment task. Identity bindings are resolved from
an append-only event history and a current-state projection. The operator CLI
supports initial binding, revocation and explicitly confirmed rebinding:

- \`php bin/provision-identity.php bind <issuer> <subject> <actor-id> <project-id> <principal-id> <PROJECT_PRINCIPAL|PARTICIPANT> <operator-id> <reason>\` creates an initial binding and project membership atomically. The operator identifier and reason are mandatory and recorded in the immutable BOUND event.
- \`php bin/provision-identity.php revoke <issuer> <subject> <operator-id> <reason>\` revokes the active binding.
- \`php bin/provision-identity.php rebind <issuer> <subject> <new-actor-id> <operator-id> <reason> --confirm\` creates a new binding identity after revocation.

Revocation immediately prevents identity resolution for new requests. Existing
sessions and historical records are not rewritten; subsequent session commands
still require an active identity binding and membership. Rebinding is never an
implicit reactivation: it requires a prior revocation, an explicit confirmation,
an operator identity and a reason. A different actor cannot be assigned through
ordinary \`bind()\`. Binding events (BOUND, REVOKED, REBOUND) are immutable and
record the operator, reason, time and superseded binding reference. Current
binding state is a projection used for authorization, not the audit record.

Operator commands for project administration:

```sh
PPAM_DB_PATH=/path/to/ppam.sqlite php bin/provision-identity.php grant-admin <issuer> <subject> <project-id> <operator-id> "<reason>"
PPAM_DB_PATH=/path/to/ppam.sqlite php bin/provision-identity.php revoke-admin <issuer> <subject> <project-id> <operator-id> "<reason>"
```

An identity revocation automatically revokes every active project-admin grant
for the mapped actor in the same SQLite transaction. Rebinding that external
identity to an actor does not restore any administrator grant; a new explicit
`grant-admin` operation is required. A revoked grant can be explicitly
regranted, which creates a new grant ID and another immutable GRANTED event.

There is no public HTTP route for identity or administrator provisioning. Project administration is a separate PPAM-owned grant, not a negotiation principal membership. An administrator is scoped to one PPAM project and must have an active identity binding. Operator CLI operations `grant-admin` and `revoke-admin` require an operator identifier and reason; grant/revoke history is append-only. A revoked administrator loses access immediately. Regranting requires a new explicit operator action.

`POST /internal/v1/negotiations/admin-close` accepts `sessionId`, `expectedSessionRevision`, and a non-empty `reason`. It is authorized only by an active project-scoped PPAM administrator. It appends the distinct `SESSION_ADMIN_CLOSE` event with the administrator actor, `PPAM_ADMIN` authority marker, server timestamp, reason, command hash and expected revision. It does not impersonate either negotiation principal and does not mark any property AGREED or produce an AgreementDraft. The operation is idempotent and uses the same atomic append-and-idempotency transaction as other negotiation commands. Administrators cannot alter completed or already closed sessions.

## Known production deployment requirements

The adapter is a private application boundary, not a complete hosting
configuration. Production deployment must still provide TLS/private ingress,
secret management and rotation, SQLite file permissions, backups, monitoring,
rate limiting, and a controlled identity-provisioning procedure.


Draft inclusion is a separate project-side command lifecycle. The private `drafts/inclusion/decide` command accepts a session, draft version, property, INCLUDE/EXCLUDE decision, expected snapshot revision, and optional reason. PPAM derives actor and principal from its own active membership; the caller cannot supply identity or authority. Both authorized negotiation principals can read the snapshot. Each revision is append-only and transactionally paired with the command idempotency receipt.

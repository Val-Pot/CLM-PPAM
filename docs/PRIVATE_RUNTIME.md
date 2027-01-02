# PPAM private runtime

PPAM runs as a PHP 8.2 FPM worker behind a dedicated nginx sidecar. The
nginx service is the private HTTP endpoint `ppam:8080`; FPM is reachable
only on the internal Compose network. No host port or public Caddy route is
configured. CLM remains the only MCP host.

## Compose topology

Include `compose.private-runtime.yml` in the CLM Compose project and attach
only the CLM application container to `ppam-internal`. Do not attach Caddy,
the database, or other public-facing services. The network is internal and
has no external route.

The PHP worker runs as `www-data`, with an immutable application tree and
a dedicated persistent volume at `/var/lib/ppam`. SQLite WAL files remain
inside that volume. The nginx sidecar exposes only port 8080 on the private
network and forwards PHP requests to FPM. No development PHP built-in server
is used.

## Secrets and storage

Inject two independent secrets at runtime:
- `PPAM_SERVICE_TOKEN`: at least 32 characters.
- `PPAM_IDENTITY_HMAC_SECRET`: at least 32 characters.

Do not commit secret values or put them in an image. The internal base URL is
`http://ppam:8080/internal/v1`. CLM must sign the exact serialized request
body as specified in `P6_PHP_INTERNAL_API.md`.

The named volume `ppam-data` persists `/var/lib/ppam/ppam.sqlite`. Backups
must use a SQLite-consistent backup procedure; copying only the main database
file while WAL is active is not sufficient. Restrict operator access to the
volume and protect backups as project data.

## Readiness

`GET /healthz` returns only `{"status":"ready"}` (HTTP 200) or
`{"status":"not_ready"}` (HTTP 503). It requires both secrets, an absolute
persistent database path, and a successful SQLite open/query. It exposes no
configuration, credentials, database contents or identity data. Both FPM
and nginx have container health checks.

## Identity provisioning

Identity and project-admin provisioning remains an operator action through
`bin/provision-identity.php`. There is no provisioning HTTP route. Provision
the durable volume before enabling CLM traffic, using the commands in
`PRODUCTION_APPLICATION_BOUNDARY.md`. This does not replace verified CLM
identity assertions or PPAM authorization.

## Release gate

This runtime artifact does not approve production activation, register tools
in the CLM production allow-list, or change Bridge release mode. Keep the
Bridge manifest at `clm_only` until cross-service acceptance, identity
provisioning, backup/restore and deployment gates are independently passed.
Do not deploy to the VPS as part of this change.

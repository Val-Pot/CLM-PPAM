# P6 — Durable disclosure grants and authorized projection

**Status:** Implemented as a PPAM-owned SQLite domain persistence slice. Not yet exposed through a production HTTP route or CLM MCP tool.

## Ownership and model

PPAM owns ProfileDisclosureGrant. CLM project membership and CLM ACL are not evidence of participant consent. The repository is PPAM-local and has no CLM database dependency.

SqliteDisclosureGrantRepository persists immutable (grant_id, revision) rows. A grant revision contains participant, project, optional role assignment, exact property IDs, purposes, validity interval, grantor, and server-recorded creation time. Revocation is a separate append-only row tied to the exact grant revision; it is not an update to the original grant.

Database triggers reject UPDATE and DELETE on both revision and revocation tables. A new scope/consent change is represented by the next grant revision. New snapshots select the latest revision per grant ID. Historical snapshots remain reproducible because the grant revision and revocation timestamp are retained.

## Server-side resolution

DisclosureResolver accepts a trusted PPAM RoleAssignment, PPAM-owned profile snapshots, requested property IDs from the trusted requirement context, an explicit business evaluation instant, and a server-derived run creation timestamp. It loads the current disclosure snapshot from PPAM persistence and calls the existing DisclosureProjector.

Only assignments authorized for the exact participant, project, optional role assignment, property, MATCHING purpose, validity interval, and run-creation/revocation boundary enter ProfileProjection. Hidden values are not copied into the projection. A revoked grant permits replay of a run created before the revocation timestamp, but does not permit a new run created after revocation.

## Persistence schema

- ppam_disclosure_grant_revisions: immutable grant revisions, primary key (grant_id, revision).
- ppam_disclosure_revocations: immutable revocation events, primary key (grant_id, grant_revision), foreign key to the exact grant revision.
- Index on participant/project/grant/revision for scoped latest-revision reads.
- SQLite write transactions use BEGIN IMMEDIATE; duplicate or out-of-sequence revisions and duplicate revocations fail closed.

## Acceptance coverage

php tests/disclosure_persistence.php verifies:
- valid grant and exact property scope;
- wrong role and wrong purpose denial;
- expired grant denial;
- revocation denial for future runs and reproducibility for pre-revocation runs;
- latest revision selection and no inherited property scope;
- hidden property exclusion from the projection;
- append-only database enforcement for grant and revocation records;
- duplicate, unknown, and temporally invalid mutations rejected.

## Remaining integration gate

This slice closes the durable PPAM grant-history and authoritative projection domain gap. It does not implement the production private HTTP route, provider-backed PPAM identity mapping/authorization, or trusted MatchingRun creation. The current CLM↔PPAM MCP test adapter remains CI-only and synthetic. No production MCP tool is registered or allow-listed. Before production use, the private application route must resolve a trusted PPAM role and profile snapshots internally, derive server time, invoke this resolver, and pin the resulting grant revisions and projection into an immutable MatchingRun.
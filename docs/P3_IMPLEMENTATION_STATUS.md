# P3 Negotiation Implementation Status

**Status:** Implemented on `feat/p3-negotiation-engine`; awaiting CI and review. Not merged.

## Delivered

- Separate `src/Negotiation.php`; P1/P2 source remains unchanged.
- Immutable in-memory NegotiationSession pinned to RoleAssignment, two principal parties, MatchingResult, exact RequirementProfile ID/version/hash, profile references, disclosure references, and authority grants.
- CONTRACTUAL-only negotiation; MANDATORY qualification gates remain outside negotiation.
- PROPOSE, COUNTERPROPOSE, ACCEPT, REJECT, WITHDRAW, REPROPOSE_PRIOR_TERM, SESSION_COMPLETE, SESSION_CANCEL, SESSION_CLOSE.
- Exact proposal revision and value-hash binding.
- Per-property revision and session revision checks for optimistic concurrency.
- Append-only sequential events and deterministic state replay.
- Idempotency keys: identical retry is a no-op; conflicting reuse is rejected.
- Representative authority scoped by actor, principal, action, property, and validity interval.
- Server-assigned event timestamps through an injected clock.
- Prior agreed terms are not transferred; only explicit re-proposal by the original proposer creates a new offer requiring fresh acceptance.
- Completion requires ELIGIBLE matching and AGREED state for every contractual property.
- 19 focused P3 acceptance scenarios in `tests/negotiation.php`.

## Explicit limitations

This is an in-memory domain prototype, not a production negotiation service. It does not provide durable event storage, atomic multi-process concurrency, external identity/authority verification, signed delegation, trusted MatchingRun creation, current disclosure revalidation, API, UI, legal agreement generation, draft inclusion, or CLM integration.

Before API or persistence, the application boundary must provide trusted identity and authority, server-side MatchingRun creation timestamps, current disclosure revalidation, and atomic append/expected-revision checks. The engine does not claim to prevent replay of a complete old MatchingRun batch after disclosure revocation.

## Validation

CI is configured to lint the new source and run both P1/P2 and P3 acceptance suites on the existing PHP matrix. Final results are pending.

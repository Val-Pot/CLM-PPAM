# P3 Negotiation Implementation Status

**Status:** Implemented and merged into `main` via PR #6.  
**Merge commit:** `41986be56967ea7f621b45534c3fb925c738e5f9`.

## Delivered

- Separate `src/Negotiation.php`; P1/P2 source behavior remains unchanged.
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

## Validation

GitHub Actions run [#52136421672](https://github.com/Val-Pot/CLM-PPAM/actions/runs/52136421672) passed PHP 8.2, 8.3, and 8.4: P1/P2 42/42 and P3 19/19.

## Explicit limitations

This remains an in-memory domain prototype, not a production negotiation service. It does not provide durable event storage, atomic multi-process concurrency, external identity/authority verification, signed delegation, trusted MatchingRun creation, current disclosure revalidation, API, UI, or CLM integration.

Before API or persistence, the application boundary must provide trusted identity and authority, server-side MatchingRun creation timestamps, current disclosure revalidation, and atomic append/expected-revision checks. A replayed entire old MatchingRun batch is not made fresh merely because a new NegotiationSession is created.

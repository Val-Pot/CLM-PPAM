# P1 Implementation Status

**Integrated branch:** `main`  
**Status:** **P1 accepted and merged.** PRs #1–#4 are merged in the approved sequence.

## Delivered

- Three-context profile resolver with explicit precedence and same-level conflict handling.
- Disclosure projector enforcing participant/project/role/purpose/time scope before values enter Matching.
- Immutable in-memory input types for role assignment, requirements, assignments, profiles, grants, evidence, and matching inputs.
- Evidence-aware property evaluation, including provisional claim comparison, rejected evidence, and policy-defined eligibility consequences.
- Independent eligibility and pre-negotiation agreement-readiness aggregation.
- ANY_OF comparison for the pilot technology set.
- Canonical input hashing and project-facing JSON serialization that omits internal resolver trace and restricted evidence metadata.
- Evidence review independence: neither the evidence submitter nor the participant whose property is evidenced may make the final verification decision.
- Property-definition version mismatch is isolated to the affected property and yields UNKNOWN/PENDING; it does not inherit a missing-value FAIL policy.
- Synthetic Candidate A/B fixtures, dependency-free acceptance runner, and PHP CI workflow.

## Validation

- PR #4 remediation run [#52132201722](https://github.com/Val-Pot/CLM-PPAM/actions/runs/52132201722): PHP 8.2, 8.3, and 8.4; **24 passed, 0 failed** on each runtime.
- Final P1 branch-head run [#52132290949](https://github.com/Val-Pot/CLM-PPAM/actions/runs/52132290949): PHP 8.2, 8.3, and 8.4; all three jobs passed on commit `10ae640cbe363dbfd9bbee3ca3fdf67fd9561b0e`.
- Final `main` merge commit: `fd5fd46a5d9f40731d6cf1ca6d4e3e9a23784196`.

The test runner writes `build/ppam-p1-test-report.json`, containing test names/statuses/durations, PHP version, commit SHA when available, evaluation instant, and baseline input snapshot hashes. CI uploads this report as a workflow artifact.

## Explicit remaining boundary before API or durable storage

The prototype still accepts `MatchingInput.createdAt` from its caller. BR-086 requires this timestamp to be assigned by a trusted server-side run-creation boundary and treats it as immutable metadata, but that boundary does not yet exist in the in-memory prototype.

Before exposing an API or introducing durable MatchingRun storage, implement and test a trusted run-creation service that:
- assigns `createdAt` from the server clock;
- does not accept caller-supplied creation timestamps;
- passes the trusted timestamp into disclosure authorization;
- preserves `evaluationInstant` as the explicit business-time input;
- records the exact creation timestamp in the immutable run snapshot.

Persistence, API, production identity/authorization integration, and CLM integration remain outside P1.

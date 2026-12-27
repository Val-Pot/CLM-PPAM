# P1 Implementation Status

**Implementation branch:** `feat/p1-profile-resolution-matching`  
**Base:** `docs/ppam-p0-review-remediation`  
**Status:** Implemented; GitHub Actions matrix is green; awaiting independent review.

## Trust-boundary remediation (stacked PR)

A follow-up remediation branch is being validated on top of P1. It addresses six review findings before P1 acceptance:

- Disclosure revocation is checked against MatchingRun creation time, preventing callers from replaying an earlier evaluation instant to regain access.
- Evidence submitters cannot make the final verification decision on their own submissions.
- Project-facing matching JSON omits evidence references, content hashes, reviewer identity, decision timestamp, and rejection reason; BR-085 records the visibility boundary.
- A property-definition version mismatch produces a property-level UNKNOWN result and does not abort the candidate run.
- Canonical hashing sorts SET values and normalizes integral DECIMAL representations.
- CI runs on pushes to main and on pull requests targeting main, in addition to the active stacked branches.

The remediation remains a separate draft PR; P1 is not accepted until its CI matrix and independent review are complete.


## Delivered

- Three-context profile resolver with explicit precedence and same-level conflict handling.
- Disclosure projector enforcing participant/project/role/purpose/time scope before values enter Matching.
- Immutable in-memory input types for role assignment, requirements, assignments, profiles, grants, evidence, and matching inputs.
- Evidence-aware property evaluation, including provisional claim comparison, rejected evidence, and policy-defined eligibility consequences.
- Independent eligibility and pre-negotiation agreement-readiness aggregation.
- ANY_OF comparison for the pilot technology set.
- Canonical input hashing and project-facing JSON serialization that omits internal resolver trace.
- Synthetic Candidate A/B fixtures, dependency-free acceptance runner, and PHP CI workflow.

## Local validation

The prototype was executed locally with PHP 8.4.24:

- PHP syntax checks: all source and test files passed.
- Acceptance and boundary tests: 18 passed, 0 failed.
- Candidate A baseline: `ELIGIBLE / READY`.
- Candidate B baseline: `PENDING / READY`.

The test runner writes `build/ppam-p1-test-report.json`, containing test names/statuses/durations, PHP version, commit SHA when available, evaluation instant, and baseline input snapshot hashes. CI uploads this report as a workflow artifact.

## Not yet established

- Acceptance of P1 by independent review.
- Persistence or durable MatchingRun storage.

GitHub Actions run [#52129889288](https://github.com/Val-Pot/CLM-PPAM/actions/runs/52129889288) passed on PHP 8.2, 8.3, and 8.4 for commit `75644bcc1b21f394849bdd69187ac13c08e57a4f`; each matrix job passed all 18 tests and uploaded its report. P1 should not be marked accepted until the implementation has also been independently reviewed.

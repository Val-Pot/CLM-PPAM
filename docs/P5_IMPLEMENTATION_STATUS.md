# P5 Agent Scenario Contract — Implementation Status

**Status:** Implemented on `feat/p5-agent-scenario-contract`; awaiting CI and review.  
**Base:** P4 merge `2ed60ff42d0d5c90bfd0e5b5af89d57069077aeb`.

## Delivered

- `docs/AGENT_TOOL_CONTRACT.md` defines the agent command vocabulary, input/output envelopes, state handoff, responsibilities, and production boundary.
- `tests/agent_scenarios.php` provides an in-process test harness that invokes the existing P3 NegotiationEngine and P4 AgreementDraftComposer through structured agent-style commands.
- Six P5 acceptance scenarios cover a complete negotiation-to-draft flow, incomplete draft inspection, stale revision rejection, idempotent retry, rejection of unknown tools, and strict command-specific argument validation.
- The candidate principal is sourced from the pinned RoleAssignment; the start command does not accept a caller-supplied candidate identity or project-principal ID. Actor and principal identities for propose/accept/complete are resolved from a trusted test request context, not command arguments.
- Session and property revisions are returned for the agent's next command.
- The harness uses synthetic snapshots and a fixed clock; no production transport or external agent framework is introduced.
- CI is narrowed to the project's declared PHP 8.2 minimum. No PHP-version matrix is used.

## Boundaries

- This is an agent command contract and test harness, not a production MCP server, HTTP API, or connected agent.
- Matching and ranking remain independently tested P1/P2 components. The P5 harness starts from an immutable synthetic MatchingResult; it does not claim to implement trusted live matching orchestration.
- No production identity, authority verification, current disclosure refresh, trusted MatchingRun creation, persistence, multi-process concurrency, UI, or CLM integration.
- No CLM records or economic effects are created or modified.

## Acceptance

P5 is accepted when:
- P1/P2, P3, P4, and P5 suites pass on PHP 8.2;
- the complete scenario produces a COMPLETE non-binding PPAM draft with contractual terms and separate mandatory qualifications;
- incomplete, stale, idempotent, and invalid-tool cases behave as documented;
- the branch CI result is green.

## Next boundary

A production agent tool server is not automatically the next step. First review the P5 command contract and decide whether the current domain commands are sufficient. Persistence and trusted application orchestration remain prerequisites for production exposure.

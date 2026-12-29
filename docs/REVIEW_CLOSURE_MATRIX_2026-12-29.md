# Consolidated review closure matrix — PPAM and CLM bridge

Date: 2026-12-29

Scope: findings from the four review reports dated 2026-12-28/29. This ledger deliberately distinguishes the MCP CI adapter from the persistent application HTTP API.

## Status vocabulary

- OPEN — a reproduced defect or an explicit unresolved acceptance case remains.
- PARTIAL — one or more variants pass, but the finding's full acceptance criteria do not.
- VERIFY — reports show a fix, but current-branch evidence or upgrade coverage is missing.
- CLOSED — current-branch implementation and regression evidence cover the complete acceptance criteria.

## PPAM domain findings

| ID | Finding / acceptance scope | Current status | Required closure evidence |
|---|---|---|---|
| P1 | Evidence must remain bound to the exact assignment/revision; negotiated changes must not inherit proof for a different value; explicit negotiated value provenance must be truthful | PARTIAL | Assert evidence.assignmentId/revision; rate 30→35 required proof stays INCOMPLETE; optional-proof 30→35 has explicit negotiated provenance |
| P2-a | SET canonicalization must be identical for matching, negotiation, event hashing, persistence, replay, and draft composition | PARTIAL | Both permutations produce identical semantic result/hash before and after SQLite reload |
| P2-b | Historical SET requirement snapshots must remain readable and usable after upgrade without silently rewriting immutable history | OPEN | Upgrade fixture from legacy payload; start negotiation from old MatchingRun; preserve original references and hashes |
| P3-a | INTEGER values/constraints must have identical decisions before and after persistence; fractional representations must be rejected or canonicalized at ingress | PARTIAL | 30 and 30.0 policy; pre/post SQLite matching result equality |
| P3-b | DECIMAL comparison must be exact within supported range; imprecise floats must be rejected before hashing/persistence | PARTIAL | 30.5/30.50 equality; adjacent large integer mismatch; exponent/overflow/float boundary tests |
| P4 | Evidence/assignment from one property-definition version must not transfer to another; immutable revision provenance preserved | VERIFY | Old/new definition version tests and replay after persistence |
| P5 | Grant/property identifiers must be compared and sorted consistently as bytewise strings; "42" and "042" remain distinct | PARTIAL | Stable matching and ranking hashes under permutations; stable deterministic tie order |
| P6 | Ranking must reject participant-map keys that do not match the participant identity, including numeric-looking PHP keys | PARTIAL | Direct engine and HTTP boundary mismatch tests; uniqueness across role assignments |

## Application HTTP API and bridge findings

| ID | Finding / acceptance scope | Current status | Required closure evidence |
|---|---|---|---|
| TIME | matching/run and matching/batch use the same strict timestamp parser; invalid calendar dates and relative strings reject without writes | VERIFY | 2024 leap day accepted; 2025-02-29, month 13, and "now" return 400 with no rows on both routes |
| ATOMIC-START | Session creation and idempotent response persistence are atomic; injected response-write failure leaves no orphan session | OPEN | Fault-injection rollback and successful retry for start, propose, compose |
| IDEMPOTENCY | Repeated start/propose/compose returns the original response for the same key and payload; changed payload conflicts; withdrawal and upgrade replay retain original semantics | PARTIAL | CI adapter and persistent HTTP API tests, including legacy SQLite upgrade fixtures |
| B1 | Repeated negotiation start does not erase event history | VERIFY | Persistent HTTP API and CI adapter both preserve history and replay contract |
| B2 | One idempotency key cannot create two draft versions; concurrent same-key request yields one persisted draft | PARTIAL | Parallel request test verifies exactly one row/version and stable replay |
| B3 | Proposal idempotency is scoped by actor and operation; exact retry returns original revision; changed request returns HTTP 409 IDEMPOTENCY_CONFLICT | PARTIAL | CI and HTTP tests, including retry after accept/withdraw and legacy data |
| B4 | Both parties can read proposed value, author, and proposal revision before acceptance | PARTIAL | Persistent HTTP API contract test for candidate and project principal |
| B5 | Unknown command fields are rejected consistently at MCP and HTTP boundaries | VERIFY | MCP tool and all relevant HTTP endpoints reject unknown fields before mutation |
| BATCH | Legacy compact MatchingBatch responses remain replayable after upgrade | VERIFY | Old persisted batch fixture replays compatible compact response with no duplicate matching runs |

## Execution constraints

- PHP tests use the repository's agreed single runtime; do not add a PHP version matrix.
- Keep SQLite as the persistence test engine for this work.
- Do not merge to main.
- CI adapter success does not establish persistent HTTP API correctness.
- A finding is closed only against the full acceptance scope above.

## Work started on 2026-12-29

- Added one shared strict RFC 3339 timestamp parser for `matching/run` and `matching/batch`.
- The parser rejects relative strings, invalid calendar dates, invalid months, and missing timezone offsets before persistence.
- Added application-boundary regression checks for invalid single-run timestamps and verified the parser logic independently with PHP CLI.
- Extended application-boundary regression checks to invalid batch timestamps and asserted that neither batch rows nor child MatchingRuns are persisted.
- These changes are VERIFY, not CLOSED: the repository PHP suite and HTTP E2E workflows have not yet been run on this branch.

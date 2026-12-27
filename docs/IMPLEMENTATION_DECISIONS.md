# P1 Implementation Decisions

**Scope:** Executable P1 prototype only. These choices do not settle the future production deployment architecture.

## Runtime and dependencies

- PHP 8.2 is the minimum runtime for the P1 prototype.
- The core uses PHP enums, readonly value objects, and the standard library.
- No framework, Composer dependency, database, network client, or external service is introduced.
- Language/framework/deployment choices for a future production application remain open to a separate decision.

## Execution boundary

- P1 is an in-memory domain prototype. It does not create a persistence schema or store MatchingRuns.
- The application boundary supplies immutable profile, requirement, evidence, and disclosure snapshots, plus an explicit evaluation instant, run ID, and creation timestamp.
- DisclosureProjector produces the authorized property projection before matching. MatchingInput independently checks that projected assignments and evidence are within the participant/project/role/purpose grant scope.
- The Matching Engine does not read the wall clock, network, database, CLM, or mutable external evidence URLs.

## P1-specific limits

- One evidence decision record is supported per assignment revision. Multi-document evidence aggregation is deferred.
- Supported P1 property types are DECIMAL, INTEGER, STRING, BOOLEAN, ENUM, and SET. Date/time, structured-object comparators, and unit conversion are deferred.
- P1 implements MIN, MAX, RANGE, EXACT, ANY_OF, and ALL_OF comparators. The pilot uses MIN, RANGE, and ANY_OF.
- PREFERRED properties produce transparent property outcomes but no ranking score.
- Evidence references and SHA-256 content hashes are metadata only; binary evidence storage, encryption, and retention are not implemented.
- MatchingResult::toArray() is the project-facing serialization. The resolver audit trace is deliberately omitted from that serialization.

## Reproducibility

The input snapshot hash is SHA-256 over canonicalized requirement and role snapshots, the authorized profile projection and source profile references, the disclosure snapshot, exact evidence records, matching-rule-set version, and evaluation instant. Run ID and creation timestamp are metadata and do not alter the input hash. Unordered requirement, evidence, and grant collections are normalized into stable order before hashing.


## P2 ranking decisions

- Ranking is a separate immutable run over MatchingResults; it does not modify matching outcomes.
- Only ELIGIBLE candidates receive scores/ranks. PENDING and INELIGIBLE candidates remain visible without rank.
- Default scoring is restricted to PREFERRED properties.
- Each score rule pins an integer weight, MATCH score, MISMATCH score, and explicit missing-value treatment.
- Scores use integer basis points (0–10,000), weighted mean, and deterministic half-up rounding.
- Missing values are either excluded from the score denominator or receive an explicit configured score; no implicit zero is used.
- Coverage is reported separately from score; every immutable RankingProfile must declare a minimum coverage threshold (1–10,000 basis points). Candidates below it retain score/coverage but receive no rank.
- `UNVERIFIED`, `EVIDENCE_REJECTED`, `UNKNOWN`, and other non-MATCH/MISMATCH outcomes cannot bypass the coverage threshold: they contribute only under the explicit missing-value rule, and excluded weight lowers coverage.
- Equal scores remain ties using competition ranking. Participant ID is only a stable display order.
- RankingRun hash pins the RankingProfile (including minimum coverage), all candidate MatchingResult input hashes, and the normalized outcomes consumed by ranking.
- All candidate MatchingResults in one RankingRun must have the same normalized `evaluationInstant` and matching-run `createdAt` instant. RequirementProfile property lists are sorted by property ID before canonical hashing.
- Same-batch validation prevents mixing snapshots from different matching runs, but an in-memory engine cannot prove that an entire old batch has not been replayed after a disclosure revocation. The trusted server-side run-creation/orchestration boundary must refresh authorization and rerun matching against the current disclosure snapshot before ranking.
- P2 does not infer numeric proximity, partial set-overlap scores, text similarity, or model-generated scores.

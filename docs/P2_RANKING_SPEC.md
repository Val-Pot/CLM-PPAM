# P2 — Deterministic Ranking Specification

**Status:** P2 deterministic engine implemented; P6 SQLite RankingProfile/RankingRun persistence and trusted pilot orchestration implemented  
**Repository:** CLM-PPAM  
**Depends on:** accepted P0 and P1  
**Boundary:** standalone PPAM; no persistence, API, UI, or CLM integration

## 1. Purpose

P2 adds an explicit, reproducible ranking run over completed P1 MatchingResults. Matching continues to determine eligibility and property outcomes. Ranking is a separate secondary calculation and must never change those outcomes.

A ranking score is a comparison aid under a project-approved, versioned policy. It is not a probability of success, a measure of human worth, or a substitute for reviewing the underlying property results.

## 2. Eligibility gate

Only candidates whose MatchingResult has `eligibility = ELIGIBLE` are score-ranked.

- `INELIGIBLE` candidates are returned as `NOT_ELIGIBLE`, without a rank or score.
- `PENDING` candidates are returned as `PENDING`, without a rank or score.
- An eligible candidate whose configured scoreable properties are all excluded by missing-value treatment is returned as `NO_SCOREABLE_PROPERTIES`, without a rank or score.

The ranking engine does not silently promote a pending candidate or compensate for a failed mandatory requirement.

## 3. Scoring policy

A RankingProfile is immutable and versioned. It is bound to one exact RequirementProfile ID and version. It contains one PropertyScoreRule per scoreable property.

P2 default policy permits scoring **PREFERRED** properties only. MANDATORY, CONTRACTUAL, OPTIONAL, and INFORMATIONAL properties are rejected as scoring inputs. A future extension to other levels requires an explicit domain decision and new tests.

Each PropertyScoreRule defines:

- property ID;
- positive integer weight (1–1,000,000);
- explicit score for `MATCH`;
- explicit score for `MISMATCH`;
- missing-value treatment: `EXCLUDE` or `SCORE`;
- a required explicit score when missing treatment is `SCORE`;
- a required minimum coverage threshold from 1 to 10,000 basis points (0.01%–100%). The threshold is part of the immutable RankingProfile and ranking input hash.

Scores use integer basis points from 0 through 10,000 (0.00 through 100.00). There are no implicit weights, score defaults, or inferred preferences. Duplicate property rules are invalid. A profile may contain at most 100 rules.

For P2, outcomes other than MATCH and MISMATCH (including UNKNOWN, UNVERIFIED, EVIDENCE_REJECTED, CONFLICT, and NOT_APPLICABLE) are treated as missing for ranking. They never become a zero score unless the policy explicitly selects `SCORE` with a missing score of zero.

## 4. Aggregate score and coverage

For each eligible candidate, the engine calculates a weighted mean over included property contributions:

`score = round_half_up(sum(score_i × weight_i) / sum(included_weight_i))`

The score is stored as integer basis points. The rounding rule is deterministic half-up integer rounding; floating-point arithmetic is not used.

Coverage is reported separately:

`coverage = round_half_up(sum(included_weight_i) / sum(configured_weight_i) × 10,000)`

Coverage communicates how much of the configured scoring weight contributed to the score. It is not added to or multiplied by the score.

A candidate is assigned a rank only when its coverage is greater than or equal to the profile's minimum coverage. Below the threshold, the candidate receives `BELOW_MINIMUM_COVERAGE`, retains its computed score and coverage for transparency, but has no rank and cannot displace a candidate with adequate coverage. The minimum is explicit in every RankingProfile; it is never inferred from the score or silently defaulted.

- Under `EXCLUDE`, a missing property is omitted from both numerator and score denominator; its configured weight remains in the coverage denominator.
- Under `SCORE`, the configured missing score contributes using the property's weight.
- If no weight remains after exclusions, the candidate has `NO_SCOREABLE_PROPERTIES`.

Every contribution reports property ID/code, matching outcome, configured weight, applied score (or null), whether it was included, and the treatment applied.

## 5. Ordering and ties

Ranked candidates are ordered by score descending. Equal integer basis-point scores are ties.

P2 uses competition ranking: `1, 1, 3`. A participant ID may provide stable display order inside a tie, but must never break the tie or be presented as evidence of a better match.

Unranked candidates are listed after ranked candidates in stable participant-ID display order, with their explicit status and no numeric rank.

## 6. Input consistency and reproducibility

A RankingRun accepts candidate MatchingResults keyed by participant ID and validates:

- each key equals the participant ID pinned in that MatchingResult;
- each role-assignment ID is unique in the run;
- all candidates use the exact RequirementProfile ID/version named by the RankingProfile and the same canonical hash of its full content;
- all candidates use the same matching rule-set version;
- all candidate MatchingResults have the same `evaluationInstant` and the same matching-run `createdAt` instant, so results from different evaluation dates or matching batches cannot be mixed;
- the participant key matches the participant pinned in the MatchingResult, and role-assignment IDs are unique;
- every scored property exists in every eligible candidate result and is PREFERRED.

The ranking input hash covers the RankingProfile ID/version, exact requirement-profile reference, all scoring rules, each participant's MatchingResult input snapshot hash, and the normalized MatchingResult eligibility/readiness/property outcomes actually consumed by ranking. This prevents a changed or substituted result from retaining the same RankingRun hash merely because its input hash field was reused. RequirementProfile property lists are sorted by property ID before hashing; property assignment lists and evidence/grant collections are likewise normalized. Candidate, property, and rule collections are normalized into stable order. Run ID and creation timestamp are metadata and do not change the input hash.

The same RankingProfile and same set of MatchingResult input hashes must produce the same candidate scores, ranks, coverage, and input hash, regardless of input array order.

## 7. Deliberate limitations in P2

P2 implements explicit outcome-based scoring (MATCH/MISMATCH plus explicit missing treatment). It does not infer a score from numeric distance, set-overlap count, subjective text similarity, or model-generated judgments.

The following remain separate future decisions and are not approximated in P2:

- numeric preference curves and distance-based scoring;
- partial set-overlap scoring beyond the matching comparator's MATCH/MISMATCH result;
- unit conversion and precision policy;
- date/time and structured-object comparators;
- ranking across different RequirementProfile versions;
- automated or LLM-derived scores;
- tie-breaking rules that claim a substantive quality difference.

These limitations keep the ranking explainable and prevent accidental scoring semantics from being invented by implementation.

## 8. Acceptance tests

P2 must test:

1. explicit weighted score orders candidates as configured;
2. exact score ties remain ties under competition ranking;
3. missing values are excluded from the denominator when configured;
4. explicit missing scores are applied only when configured;
5. PENDING and INELIGIBLE candidates are not ranked;
6. candidates below minimum coverage retain score/coverage but receive no rank, including when the excluded outcome is UNVERIFIED or EVIDENCE_REJECTED;
7. candidate results from different evaluation instants or matching creation batches are rejected;
8. identical requirement profiles with different property list order produce the same canonical hash;
9. only PREFERRED properties may be scored by the default engine;
10. a candidate key cannot mislabel another participant's MatchingResult;
11. a ranking profile cannot be applied to a different requirement-profile snapshot or divergent requirement content under the same ID/version;
12. candidate input order does not change output ordering or hash;
13. a changed MatchingResult output changes the RankingRun hash even if its input hash field is unchanged;
14. invalid missing-score policy and invalid minimum-coverage threshold are rejected.

## 9. Boundary

P2 consumes immutable in-memory MatchingResults and produces a PPAM RankingRunResult. It creates no database tables, external calls, API endpoints, UI, NegotiationSession, AgreementDraft, or CLM effects.

The common-batch check prevents mixing an old MatchingResult for one participant with a newly recalculated result for another. It does **not** independently detect replay of an entire old batch after a disclosure revocation: this in-memory engine has no authoritative current disclosure state or trusted clock. Before API exposure or durable run storage, the trusted server-side orchestration must revalidate current disclosure authorization and rerun matching for the whole candidate set; caller-supplied `createdAt` is not a security boundary. P2 does not claim to implement that service.


## Pilot scoring restriction

The general P2 engine retains both missing-value treatments for explicitly designed future ranking policies. The pilot must call `RankingEngine::rankPilot()`, not the unrestricted `rank()` entry point.

The pilot entry point rejects any rule that does not use `MissingScoreTreatment::SCORE` with `missingScoreBasisPoints = 0`. A missing or undisclosed PREFERRED value therefore contributes zero while remaining in the denominator. Selective non-disclosure cannot increase a candidate's normalized score by removing a low-scoring property from the calculation.

The minimum-coverage threshold remains an additional guard; it is not a substitute for zero-scoring missing values. A pilot ranking profile using EXCLUDE or a non-zero missing score is rejected before ranking begins.

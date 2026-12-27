# Matching Engine Specification

**Status:** Draft for P0 review

## 1. Purpose and boundary

The Matching Engine evaluates whether a participant's resolved profile fits the requirements for a specific RoleAssignment. It is a deterministic domain component and must run without UI, network access, persistence, or CLM dependencies.

Proposed pure interface:

```text
match(
  requirementProfileSnapshot,
  roleAssignmentSnapshot,
  participantProfileSnapshot,
  roleContextProfileSnapshot,
  evaluationInstant,
  matchingRuleSet
) -> MatchingResult
```

All inputs must be immutable snapshots or immutable values. The engine must not fetch current data or mutate profiles. The evaluation instant is explicit so validity checks are reproducible. PropertyDefinition versions must match exactly; the engine does not infer cross-version compatibility.

## 2. Output structure

A MatchingResult contains:

- run identifier and creation timestamp supplied by the application layer;
- exact input version references and content hashes;
- overall eligibility;
- agreement readiness;
- optional ranking score and score explanation;
- one PropertyMatchResult per applicable requested property;
- warnings and conflicts;
- deterministic rule/version identifiers.

Suggested overall classifications:

Eligibility:
- ELIGIBLE
- INELIGIBLE
- PENDING

Agreement readiness:
- READY
- BLOCKED
- PENDING

These dimensions are independent. For example, a candidate can be ELIGIBLE but BLOCKED for agreement readiness because a contractual rate is unresolved.

Each PropertyMatchResult should include:
- property identifier and definition version;
- effective requirement level and policy version;
- resolved value or explicit absence;
- value state;
- evidence state;
- comparison outcome;
- eligibility impact;
- agreement-readiness impact;
- optional score contribution;
- reason codes and readable explanation;
- source assignment and provenance.

## 3. Property-level outcomes

Suggested comparison outcomes:

- MATCH
- MISMATCH
- UNKNOWN
- NEEDS_EVIDENCE
- CONFLICT
- NOT_APPLICABLE
- NEGOTIABLE_DIFFERENCE

The outcome must not collapse the independent value and evidence states.

Examples:

| Situation | Outcome | Typical consequence |
|---|---|---|
| Mandatory value absent | UNKNOWN | PENDING unless policy explicitly treats absence as failure |
| Mandatory value declared, evidence pending | NEEDS_EVIDENCE | PENDING |
| Verified mandatory value violates hard constraint | MISMATCH | INELIGIBLE |
| Contractual value not supplied | UNKNOWN | Eligible may remain; draft blocked |
| Contractual value differs but is negotiable | NEGOTIABLE_DIFFERENCE | Candidate may proceed to negotiation |
| Preferred value matches | MATCH | May add explicit score |
| Informational value supplied | NOT_APPLICABLE to score | No eligibility effect |

Policy determines consequences where the table says "typical". The engine must include the applied policy decision in its explanation.

## 4. Evaluation algorithm

1. Validate input snapshot compatibility and required versions.
2. Resolve the effective policy for each requested property.
3. Resolve the candidate's applicable value using the documented context hierarchy.
4. Validate type, cardinality, validity period, units, and evidence requirements.
5. Compare the value against constraints using the property's declared comparison method.
6. Assign the property outcome and explicit impacts.
7. Aggregate mandatory eligibility effects.
8. Aggregate agreement-readiness effects for contractual and other explicitly required draft parameters.
9. Calculate optional ranking only from properties and weights explicitly configured for scoring.
10. Produce stable, ordered explanations and a content hash of the result inputs/rules.

The implementation must use a stable ordering for properties and reason codes so identical inputs produce identical output.

## 5. Hard eligibility rules

- A verified mandatory mismatch makes the candidate INELIGIBLE.
- A mandatory unknown or unverified value produces PENDING by default, unless the effective policy explicitly treats absence or lack of verification as a failed hard gate.
- An invalid or conflicting effective policy is a validation error, not a candidate mismatch.
- A failed mandatory requirement is never offset by preferred-property scores.
- A contractual mismatch does not automatically make the candidate INELIGIBLE.
- A candidate can be eligible while agreement readiness is BLOCKED.
- A policy conflict or unresolved value conflict produces PENDING or an explicit validation error; it must not be guessed.

## 6. Comparison and normalization

Comparison must be property-type aware.

- Enumerations compare stable codes, not localized display labels.
- Numeric values compare canonical normalized units.
- Date/time values use explicit timezone and precision rules.
- Text comparison must specify exact, normalized, set, or domain-specific semantics.
- Multi-valued properties require an explicit set/order/aggregation rule.
- Structured properties require a versioned comparator or are not automatically comparable.

Unit conversion must use a declared conversion table and precision/rounding policy. If safe conversion is unavailable, return UNKNOWN/CONFLICT rather than comparing raw numbers.

## 7. Ranking

Ranking is optional and secondary to eligibility.

- Only PREFERRED properties are scoreable by default.
- Other levels may be scoreable only through an explicit policy extension approved in P0.
- Each weight, scale, normalization rule, and missing-value treatment must be explicit and versioned.
- A missing preferred value must not silently be scored as zero unless the policy explicitly says so.
- The result must expose each contribution and the total.
- Ties must remain ties unless an explicit deterministic tie-break rule is defined. Candidate identifier may be used only as a stable display ordering, not as evidence of better fit.

## 8. Version changes and reruns

A MatchingRun pins all inputs. If the project requirement profile, role template, property definition, or candidate profile changes:

- the existing run remains unchanged;
- a new run is created to evaluate the new snapshot;
- the UI/application may show that the previous run is stale relative to current versions;
- the system must not rewrite the old result.

A negotiation session created from a run must identify that run and its pinned versions.

## 9. Required tests

- complete match;
- partial profile with unknown values;
- mandatory mismatch;
- mandatory unverified evidence;
- contractual mismatch without automatic rejection;
- preferred scoring and explicit weight;
- no scoring for optional/informational;
- failed mandatory check cannot be compensated by score;
- unit normalization and unsupported conversion;
- multi-value comparison;
- conflicting context assignments;
- stale profile version versus pinned run;
- deterministic output ordering and repeated execution.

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
  projectParticipantProfileSnapshot,
  roleContextProfileSnapshot,
  evidenceSnapshotSet,
  disclosureSnapshot,
  evaluationInstant,
  matchingRuleSet
) -> MatchingResult
```

All inputs must be immutable snapshots or immutable values. evidenceSnapshotSet contains exact evidence record revisions, immutable evidence references/content hashes, and verification decisions. disclosureSnapshot contains the grant version and the exact property projection authorized for this run. The engine must not fetch current data, inspect mutable external URLs, or mutate profiles. The evaluation instant is explicit so validity checks are reproducible. PropertyDefinition versions must match exactly; the engine does not infer cross-version compatibility.

## 2. Output structure

A MatchingResult contains:

- run identifier and creation timestamp supplied by the application layer;
- exact input version references and content hashes, including evidence and disclosure snapshots;
- exact authorized property projection supplied to the engine;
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

These dimensions are independent. Agreement readiness at the Matching stage is a pre-negotiation assessment: READY means every required contractual value is present, valid, and can be taken into negotiation; BLOCKED means a required contractual value is unresolved or invalid; PENDING means required information or verification is outstanding. READY does not mean the parties have agreed, and it does not mean an AgreementDraft is COMPLETE. Only exact-revision acceptance in a NegotiationSession plus the required DraftInclusionDecision can support a complete draft.

Each PropertyMatchResult should include:
- property identifier and definition version;
- effective requirement level and policy version;
- resolved value or explicit absence;
- value state;
- evidence state and exact evidence decision/reference;
- claimComparison when a claim can be compared provisionally but verification is outstanding;
- comparison outcome;
- eligibility impact;
- agreement-readiness impact;
- optional score contribution;
- reason codes and readable explanation;
- source assignment and provenance.

## 3. Property-level outcomes

The canonical P0 outcomes are:

- MATCH
- MISMATCH
- NEGOTIABLE
- UNKNOWN
- UNVERIFIED
- EVIDENCE_REJECTED
- CONFLICT
- NOT_APPLICABLE

Value State and Evidence State are separate dimensions. The outcome reports the assessment after applying the pinned evidence policy; claimComparison may separately retain a provisional comparison against a declared claim.

| Situation | Final outcome | Typical consequence |
|---|---|---|
| No applicable/disclosed value | UNKNOWN | PENDING or policy-defined missing-data consequence |
| Declared value, evidence not required, value satisfies requirement | MATCH | Requirement satisfied |
| Declared value, evidence not required, value violates hard requirement | MISMATCH | MANDATORY may make candidate INELIGIBLE |
| Declared value, evidence required but not yet submitted/verified | UNVERIFIED | PENDING by default |
| Claim appears to violate a requirement but verification is required | UNVERIFIED; claimComparison=MISMATCH | Not a final mismatch until evidence conditions are met |
| Required evidence has been rejected | EVIDENCE_REJECTED | Policy-defined pending/failure; never silently satisfied |
| Verified value violates a hard requirement | MISMATCH | MANDATORY makes candidate INELIGIBLE |
| Contractual value differs but is negotiable | NEGOTIABLE | Candidate may proceed to negotiation |
| Competing assignments at same precedence | CONFLICT | Explicit resolution required |
| Property does not apply to this role/context | NOT_APPLICABLE | No eligibility or score effect |

A rejected evidence record is not deleted or replaced by a generic unknown. Its decision, reviewer, timestamp, and reason are pinned. A replacement submission creates a new evidence record/revision and can affect only a new MatchingRun.

The engine must not return MISMATCH solely because a value is absent, hidden, undisclosed, or unverified. When evidence is NOT_REQUIRED, declared values are valid comparison inputs and can produce MISMATCH. When evidence is required, a claim-level comparison is provisional until verification is complete.

## 4. Evaluation algorithm

1. Validate input snapshot compatibility and required versions.
2. Resolve the effective policy for each requested property.
3. Resolve the candidate's applicable value using the three-level context hierarchy and the disclosure snapshot.
4. Resolve exact evidence records and verification decisions from the evidence snapshot; do not fetch current evidence state.
5. Validate type, cardinality, validity period, units, and evidence requirements.
6. Compare the value against constraints using the property's declared comparison method; retain a provisional claimComparison if required verification is incomplete.
7. Assign the final property outcome and explicit impacts.
8. Aggregate mandatory eligibility effects.
9. Aggregate agreement-readiness effects for contractual and other explicitly required draft parameters.
10. Calculate optional ranking only from properties and weights explicitly configured for scoring.
11. Produce stable, ordered explanations and a content hash covering all input snapshots and rules.

The implementation must use a stable ordering for properties and reason codes so identical inputs produce identical output.

## 5. Hard eligibility rules

- A verified mandatory mismatch makes the candidate INELIGIBLE.
- A mandatory unknown or unverified value produces PENDING by default, unless the effective policy explicitly treats absence or lack of verification as a failed hard gate.
- If evidence is NOT_REQUIRED, a declared value is compared directly; a declared hard-condition violation is MISMATCH.
- If evidence is required but not verified, the final outcome is UNVERIFIED even when claimComparison indicates a provisional mismatch. Rejected required evidence produces EVIDENCE_REJECTED.
- The eligibility consequence of UNVERIFIED or EVIDENCE_REJECTED follows the pinned mandatory policy; no default conversion to MISMATCH is permitted.
- An undisclosed property is absent from the project-facing input and must not expose a hidden/withheld status; it produces UNKNOWN.
- An invalid or conflicting effective policy is a validation error, not a candidate mismatch.
- A failed mandatory requirement is never offset by preferred-property scores.
- A contractual mismatch does not automatically make the candidate INELIGIBLE.
- A candidate can be eligible while agreement readiness is BLOCKED.
- Matching readiness never implies negotiation agreement or draft completion. The engine cannot mark a contractual property AGREED; that state exists only in NegotiationSession history.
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
- a new run is created to evaluate the new snapshot, including changed evidence decisions or disclosure grants;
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


## 10. Evidence and disclosure snapshot contract

The MatchingRun evidence snapshot must include, for every evidence item considered:

- evidence record ID and immutable revision;
- associated PropertyAssignment revision or negotiated claim ID;
- evidence type and immutable reference plus content hash/provider version;
- submitter and reviewer identities/authority references;
- submitted, reviewed, and decision timestamps;
- state (NOT_REQUIRED, NOT_SUBMITTED, SUBMITTED, PENDING_REVIEW, VERIFIED, REJECTED);
- decision reason and verification rule version.

A mutable external URL without a pinned content hash or immutable provider version is not sufficient to reproduce a result. If evidence cannot be pinned, it is treated as unavailable/unverified for the run.

The disclosure snapshot records the exact ProfileDisclosureGrant revisions and property IDs made available to the run. The engine receives only the authorized projection; it cannot query hidden profile data. Revocation affects future snapshots only.

## 11. Required regression cases

- declared mandatory mismatch when evidence is NOT_REQUIRED -> MISMATCH/INELIGIBLE;
- declared mandatory claim appears mismatched while required evidence is pending -> UNVERIFIED with provisional claimComparison=MISMATCH;
- required evidence rejected -> EVIDENCE_REJECTED with reviewer reason retained;
- replacement evidence creates a new run and leaves the old run unchanged;
- hidden property produces UNKNOWN without disclosing that it was withheld;
- project profile value overrides global value and role-context value overrides project value;
- identical evidence/disclosure snapshots reproduce the same outcome.

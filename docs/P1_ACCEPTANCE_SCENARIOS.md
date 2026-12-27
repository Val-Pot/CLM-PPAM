# P1 Acceptance Scenarios — Profile Resolution and Matching

**Status:** Executable acceptance specification for the first PPAM pilot  
**Scope:** One role, several properties, two synthetic candidates, no ranking, no representatives, no negotiation, no Composer.

All values below are synthetic fixtures. They are not real participant records.

## 1. Test role and requirements

Role: Backend Developer (one RoleTemplate version and one RoleAssignment per candidate).

| Property code | Type | Requirement level | Project requirement | Evidence policy |
|---|---|---|---|---|
| EXPERIENCE_YEARS | Decimal, years | MANDATORY | At least 3 years | NOT_REQUIRED |
| WEEKLY_AVAILABILITY | Decimal, hours/week | MANDATORY | At least 20 hours | Verification required |
| REQUESTED_RATE | Decimal, USD/hour | CONTRACTUAL | Target range 20–35 | NOT_REQUIRED for the claim; agreement still requires negotiation later |
| BACKEND_STACK | Set of enum codes | PREFERRED | At least one of PHP or Python | NOT_REQUIRED; comparator ANY_OF; no ranking in P1 |
| OTHER_COMMITMENTS | Structured/text | INFORMATIONAL | No hard constraint | Disclosure optional |

The ProjectRequirementProfile pins the exact PropertyDefinition versions and effective policies. No score weights are configured. For BACKEND_STACK, the requirement comparator is explicitly ANY_OF: the candidate matches when at least one candidate technology is in the required set. Extra candidate technologies do not invalidate a match. The required set is {PHP, Python}.

## 2. Synthetic candidates and profile context values

### Candidate A

| Property | ParticipantProfile | ProjectParticipantProfile | RoleContextProfile | Resolved value |
|---|---:|---:|---:|---:|
| EXPERIENCE_YEARS | 5 | — | — | 5 |
| WEEKLY_AVAILABILITY | 20 | 30 | 32 | 32 |
| REQUESTED_RATE | 28 | 30 | — | 30 |
| BACKEND_STACK | PHP | PHP, MySQL | — | PHP, MySQL |

Evidence for Candidate A's weekly availability is VERIFIED and its immutable evidence reference/hash is pinned.

**Candidate A — aggregate expected result:** ELIGIBLE. Both MANDATORY properties pass: experience is 5 years against a 3-year minimum, and weekly availability resolves to 32 hours with verified evidence against a 20-hour minimum. CONTRACTUAL REQUESTED_RATE resolves to 30 USD/hour, within the 20–35 target range, so matching-stage agreement readiness is READY (ready to enter negotiation only; not party consent). PREFERRED BACKEND_STACK is MATCH because {PHP, MySQL} intersects the required {PHP, Python} set at PHP under ANY_OF semantics. OTHER_COMMITMENTS is UNKNOWN because it was not disclosed; as INFORMATIONAL, it has no eligibility or readiness effect. Overall: ELIGIBLE / READY, with no ranking score and no negotiated agreement.

### Candidate B — baseline

| Property | ParticipantProfile | ProjectParticipantProfile | RoleContextProfile | Resolved value |
|---|---:|---:|---:|---:|
| EXPERIENCE_YEARS | 4 | — | — | 4 |
| WEEKLY_AVAILABILITY | 24 | 18 | — | 18 |
| REQUESTED_RATE | 38 | 34 | — | 34 |
| BACKEND_STACK | Python | Python | — | Python |

Candidate B's weekly availability claim has been submitted, but the required evidence decision is PENDING_REVIEW. Candidate B has not disclosed OTHER_COMMITMENTS to this project. The matching input therefore contains no value for that property.

## 3. Acceptance scenarios

### P1-MATCH-001 — Three-level profile precedence

**Input:** Candidate A's three profile contexts as listed above.

**Expected:**
- EXPERIENCE_YEARS resolves from ParticipantProfile to 5.
- WEEKLY_AVAILABILITY resolves from RoleContextProfile to 32, overriding 30 from ProjectParticipantProfile and 20 from ParticipantProfile.
- REQUESTED_RATE resolves from ProjectParticipantProfile to 30, overriding 28 from ParticipantProfile.
- BACKEND_STACK resolves from ProjectParticipantProfile to {PHP, MySQL}. The required set is {PHP, Python}; ANY_OF comparison returns MATCH because PHP is common to both sets. MySQL being an additional candidate value does not cause a mismatch.
- Candidate A's aggregate result is ELIGIBLE / READY as specified in the candidate fixture summary.
- The result records selected and overridden assignment revisions and their source contexts.

### P1-MATCH-002 — Declared mandatory mismatch when evidence is not required

**Input variant:** Create a new immutable PropertyAssignment revision for Candidate B's EXPERIENCE_YEARS with the declared value **2 years** (the revision identifier is independent of the value); evidence policy remains NOT_REQUIRED.

**Expected:**
- Property outcome is MISMATCH.
- Candidate eligibility is INELIGIBLE because the property is MANDATORY.
- No evidence verification is awaited or inferred.
- A preferred-property value or score cannot compensate for this failure (P1 does not calculate ranking).

### P1-MATCH-003 — Unverified claim is not a final mismatch

**Input:** Candidate B baseline, including WEEKLY_AVAILABILITY=18 and evidence state PENDING_REVIEW.

**Expected:**
- WEEKLY_AVAILABILITY property outcome is UNVERIFIED.
- claimComparison is MISMATCH because the declared 18 is below the requested 20, but that comparison is provisional.
- Overall eligibility is PENDING if no other mandatory property has failed.
- The candidate is not marked INELIGIBLE solely from an unverified claim.

### P1-MATCH-004 — Rejected evidence is retained and visible as its own outcome

**Input variant:** Candidate B's required availability evidence is REJECTED by the verifier.

**Expected:**
- Property outcome is EVIDENCE_REJECTED, not UNKNOWN or MISMATCH.
- Reviewer identity, decision timestamp, reason, evidence revision, and immutable reference/hash remain traceable.
- The pinned mandatory policy determines whether overall eligibility is PENDING or INELIGIBLE.
- Replacing the evidence creates a new evidence revision and a new MatchingRun; the old run is unchanged.

### P1-MATCH-005 — Hidden property does not leak

**Input:** OTHER_COMMITMENTS is not covered by a valid ProfileDisclosureGrant for Candidate B.

**Expected:**
- The Matching Engine receives no value for OTHER_COMMITMENTS.
- Property outcome is UNKNOWN.
- The project-facing result does not reveal whether the value is absent, private, or deliberately withheld.
- No hidden value appears in explanations, ranking, or diagnostics.

### P1-MATCH-006 — Same-precedence conflict

**Input variant:** Candidate A has two competing WEEKLY_AVAILABILITY assignments in the same RoleContextProfile precedence level, both applicable at the evaluation instant.

**Expected:**
- Resolution outcome is CONFLICT.
- The resolver does not choose by timestamp, identifier, or last-write-wins.
- The conflicting assignment revisions are included in the internal diagnostic trace.

### P1-MATCH-007 — Evidence and disclosure snapshots are reproducible

**Input:** Run matching twice using identical requirement, role, profile, assignment, evidence, disclosure, rules, and evaluation-time snapshots.

**Expected:**
- Both normalized MatchingResults and content hashes are identical.
- A later evidence approval/rejection or disclosure-grant revocation does not alter either historical result.
- A new run using the changed snapshot may produce a different result and a new content hash.

### P1-MATCH-008 — Contractual value is not agreement

**Input:** Candidate A's REQUESTED_RATE=30 satisfies the project's target range.

**Expected:**
- Matching may report that the declared value is within the requested range.
- Matching does not mark the property AGREED.
- Matching-stage agreement readiness may be READY only in the sense that the value is ready to be negotiated; it is not party consent and does not make an AgreementDraft COMPLETE.
- No NegotiationSession or AgreementDraft exists in this pilot.
- No AgreementDraft or CLM artifact is created.

## 4. Test execution requirements

Each scenario records:
- scenario ID and fixture version;
- PPAM commit SHA;
- exact input snapshot hashes;
- evaluation instant;
- expected and actual property outcomes;
- expected and actual overall eligibility/readiness;
- pass/fail result and diagnostic output.

The test suite must run without network access, CLM services, CLM data, real personal data, or ranking code.

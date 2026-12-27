# P1 — First Executable Pilot Scope

**Status:** Proposed implementation boundary after P0 review  
**Repository:** CLM-PPAM

## 1. Objective

Validate the highest-risk domain core before building negotiation, draft composition, UI workflows, or CLM integration: profile resolution and deterministic matching.

## 2. Included scope

- One RoleTemplate and one RoleAssignment per candidate (two RoleAssignments total, one for each candidate).
- One ProjectRequirementProfile with several properties and explicit effective policies.
- Two synthetic candidates.
- Three profile contexts: ParticipantProfile, ProjectParticipantProfile, RoleContextProfile.
- Immutable assignment/profile snapshots.
- Property-level disclosure grants and an immutable disclosure projection.
- Evidence records and verification-decision snapshots sufficient to test NOT_REQUIRED, pending/unverified, verified, and rejected cases.
- Deterministic matching without ranking, score weights, or tie-break scoring.
- Explainable property-level outcomes and eligibility/readiness aggregation.
- Explicit set comparator semantics for the pilot's BACKEND_STACK property: ANY_OF, where at least one candidate value must intersect the required set; extra candidate values are allowed.

## 3. Explicitly excluded

- Ranking and score-based candidate ordering.
- Representatives, agents, delegation, and multi-party roles.
- NegotiationSession and NegotiationEvent implementation.
- AgreementDraft Composer and CLM adapter.
- Production authentication, authorization, evidence storage, and external verification integrations.
- Any CLM schema, API, service, or data access.

These are deferred from the first executable slice, not removed from the broader P0 target model.

## 4. Minimum acceptance scenarios

1. Candidate A is ELIGIBLE / READY: all mandatory requirements pass, its contractual rate is within the target range and ready for negotiation, and BACKEND_STACK matches by ANY_OF (at least one shared technology). READY is pre-negotiation readiness, not consent or draft completion.
2. Candidate B has a declared mandatory mismatch where evidence is NOT_REQUIRED; result is MISMATCH and the pinned mandatory policy makes the candidate INELIGIBLE.
3. A declared claim appears to mismatch while required evidence is not verified; the property outcome is UNVERIFIED with provisional claimComparison=MISMATCH. The candidate's overall eligibility is PENDING if no other mandatory failure exists.
4. Required evidence rejected by a reviewer produces EVIDENCE_REJECTED with reviewer, timestamp, and reason retained.
5. A project-specific value overrides a global value; a role-context value overrides the project-specific value.
6. Competing assignments at the same context precedence produce CONFLICT.
7. A hidden property is UNKNOWN to the project and the result does not disclose the value or the fact that it was withheld.
8. A changed evidence decision or disclosure grant creates a new MatchingRun; the previous result remains unchanged.
9. Re-running the same immutable inputs, rules, and evaluation instant produces the same normalized result and content hash.

The detailed synthetic values, property-level expected outcomes, and exact Candidate A aggregate result are defined in [P1_ACCEPTANCE_SCENARIOS.md](P1_ACCEPTANCE_SCENARIOS.md), which is the executable acceptance reference for this pilot.

## 5. Exit gate

The pilot is accepted only when all scenarios pass in a clean, standalone PPAM test environment, with no CLM dependency and no ranking. Only then should negotiation and Composer implementation begin.

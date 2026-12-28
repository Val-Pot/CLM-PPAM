# Agreement Draft Composer Specification

**Status:** P4 implementation contract

## 1. Purpose and boundary

The Agreement Draft Composer creates a structured, non-binding draft from a NegotiationSession. It is a PPAM component only. It does not create a CLM Agreement, AgreementVersion, economic obligation, reservation, or ledger entry.

## 2. Proposed interface

```text
composeAgreementDraft(
  negotiationSessionSnapshot,
  requirementProfileSnapshot,
  roleTemplateSnapshot,
  draftInclusionSnapshot,
  compositionRuleSet
) -> AgreementDraftResult
```

Inputs are immutable snapshots. The composer must not read mutable current profiles or call CLM.

## 3. Composition eligibility

A value may be included only when:

- the relevant property is in scope for the role;
- the effective property policy is known;
- for a CONTRACTUAL term, the negotiation state is AGREED and both principals accepted the exact effective proposal revision;
- for a PREFERRED, OPTIONAL, or INFORMATIONAL supplemental disclosure, the value exists in the pinned authorized MatchingRun projection; it is not represented as negotiated or mutually agreed;
- required evidence/verification conditions are satisfied;
- the selected value passes the property's type and validation rules;
- the applicable DraftInclusionDecision permits inclusion;
- the decision is present in the immutable draftInclusionSnapshot.

The composer must not infer agreement from a matching result, a proposal, silence, or an unrelated property acceptance. It must also not infer inclusion from negotiation agreement alone.

## 3.1 Draft inclusion decision

Draft inclusion is separate from property negotiation state.

A DraftInclusionDecision is an immutable, versioned record for a specific NegotiationSession and property. It contains:

- decision: INCLUDE, EXCLUDE, or REQUIRED_INCLUDE;
- property ID and exact PropertyDefinition version;
- actor, authority reference, timestamp, and reason where required;
- source policy/rule and the session/draft revision to which it applies.

The project-side principal performs the explicit INCLUDE or EXCLUDE action for non-CONTRACTUAL supplemental disclosures. A representative may act only under a matching, current, property-scoped authority grant pinned to the NegotiationSession. This action selects draft scope; it does not accept or change a value and does not imply the other principal's agreement. CONTRACTUAL agreement remains governed exclusively by NegotiationSession events.

The composer applies these defaults:
- CONTRACTUAL -> REQUIRED_INCLUDE; no discretionary exclusion while claiming COMPLETE;
- MANDATORY -> qualification section (QUALIFICATION_ONLY), not a negotiated term;
- PREFERRED, OPTIONAL, INFORMATIONAL -> excluded unless an explicit INCLUDE decision exists.

A draft inclusion snapshot is pinned. Changing the selection creates a new decision revision and a new AgreementDraft version; it never rewrites a previous draft.

## 4. Required output

AgreementDraftResult contains:

- draft ID and draft version;
- status: COMPLETE or INCOMPLETE;
- source NegotiationSession and MatchingRun IDs;
- pinned ProjectRequirementProfile and RoleTemplate versions;
- pinned DraftInclusionDecision snapshot and its content hash;
- participant and RoleAssignment references;
- included negotiated terms;
- mandatory qualification results and their evidence/provenance;
- unresolved parameters and reasons;
- validation errors and warnings;
- provenance for each included parameter;
- composition rule version and content hash.

Each negotiated draft term includes:

- property ID and PropertyDefinition version;
- canonical value and display representation;
- unit/normalization details where applicable;
- effective requirement level;
- accepted proposal revision and value hash;
- acceptance events and parties;
- source PropertyAssignment or explicit negotiated-value reference;
- evidence references and verification status;
- inclusion decision, actor/authority, timestamp, and reason where required.

## 5. Completeness rules

- Every CONTRACTUAL property in scope must have an agreed value and be included.
- Every MANDATORY property must satisfy the eligibility and verification conditions defined by its policy. Record it in a qualification section with evidence/provenance; it is not automatically a negotiated term.
- Every CONTRACTUAL property must be agreed and included as a negotiated term.
- PREFERRED, OPTIONAL, and INFORMATIONAL properties are omitted by default. An explicit, authorized project-side INCLUDE decision adds the disclosed value to a separate `supplemental` section, never to the negotiated `terms` section. The value must exist in the pinned authorized MatchingRun projection; required evidence must be VERIFIED. The decision records actor, verified authority reference where delegated, time, and reason. No bilateral agreement is inferred.
- CONTRACTUAL properties are included by mandatory policy and cannot be deselected while the draft is marked COMPLETE.
- MANDATORY properties are included in the qualification section, not as negotiated terms, unless a separate explicit contractual mapping applies.
- Any unresolved required property makes the draft INCOMPLETE.
- A policy conflict, incompatible definition version, or missing provenance makes the draft invalid or incomplete with an explicit diagnostic.
- No default value is invented to make a draft appear complete.

A complete PPAM draft is not evidence of signature, legal enforceability, or CLM registration.

## 6. Provenance and traceability

For each parameter, the user must be able to navigate:

```text
AgreementDraft parameter
  -> accepted proposal revision
  -> acceptance event(s)
  -> negotiation session
  -> source participant/role assignment
  -> source property assignment or negotiated value
  -> PropertyDefinition version
```

Where a negotiated value does not originate from a profile assignment, provenance must identify it as an explicit negotiated value and retain the proposer and event history.

## 7. Determinism and idempotency

- Same snapshots, selection, and rule version produce the same canonical draft content.
- Repeating composition must not create duplicate parameters or mutate the session.
- A changed negotiation event or pinned input produces a new draft version or a new draft, according to the versioning rule.
- Previous draft versions remain inspectable.

## 8.1 Current P3 capability boundary

P3 currently permits negotiation of CONTRACTUAL properties only. PREFERRED, OPTIONAL, and INFORMATIONAL properties can be included as supplemental disclosed information after an explicit project-side inclusion decision. They are not negotiated terms, do not affect candidate admission, and do not imply bilateral agreement. If a future product requirement needs these levels to become negotiated terms, that requires a separately approved P3 extension.

The source NegotiationSession must be COMPLETE before the draft may be COMPLETE. A non-complete session can be composed for inspection, but the result remains INCOMPLETE.

## 8. CLM integration boundary

The draft may later be mapped to a separately designed integration contract. That contract must define field mapping, validation, version pinning, provenance, rejection behavior, and explicit user confirmation.

No direct write path to CLM is part of this specification. The future adapter must not silently create or amend a CLM agreement.

## 9. Required tests

- complete draft with all contractual properties agreed;
- incomplete draft with one unresolved contractual property;
- mandatory evidence pending and rejected;
- declared mandatory mismatch with evidence NOT_REQUIRED;
- claim-level mismatch while required evidence remains unverified;
- non-CONTRACTUAL term included only after explicit draft-preparer action;
- CONTRACTUAL term cannot be deselected in a COMPLETE draft;
- MANDATORY qualification remains separate from negotiated terms;
- proposal without acceptance excluded;
- acceptance of a superseded proposal excluded;
- one agreed property does not imply agreement on others;
- negotiated value without profile source retains explicit provenance;
- invalid type or incompatible property version;
- missing provenance;
- repeated composition is idempotent;
- old draft version remains unchanged after a later negotiation event;
- composer cannot invoke or mutate CLM.

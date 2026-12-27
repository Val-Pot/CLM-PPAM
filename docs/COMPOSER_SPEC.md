# Agreement Draft Composer Specification

**Status:** Draft for P0 review

## 1. Purpose and boundary

The Agreement Draft Composer creates a structured, non-binding draft from a NegotiationSession. It is a PPAM component only. It does not create a CLM Agreement, AgreementVersion, economic obligation, reservation, or ledger entry.

## 2. Proposed interface

```text
composeAgreementDraft(
  negotiationSessionSnapshot,
  requirementProfileSnapshot,
  roleTemplateSnapshot,
  compositionRuleSet
) -> AgreementDraftResult
```

Inputs are immutable snapshots. The composer must not read mutable current profiles or call CLM.

## 3. Composition eligibility

A value may be included only when:

- the relevant property is in scope for the role;
- the effective property policy is known;
- the negotiation state is AGREED;
- all required parties accepted the same effective proposal revision;
- required evidence/verification conditions are satisfied;
- the selected value passes the property's type and validation rules;
- the selection is explicitly marked for inclusion.

The composer must not infer agreement from a matching result, a proposal, silence, or an unrelated property acceptance.

## 4. Required output

AgreementDraftResult contains:

- draft ID and draft version;
- status: COMPLETE or INCOMPLETE;
- source NegotiationSession and MatchingRun IDs;
- pinned ProjectRequirementProfile and RoleTemplate versions;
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
- inclusion decision and timestamp.

## 5. Completeness rules

- Every CONTRACTUAL property in scope must have an agreed value and be included.
- Every MANDATORY property must satisfy the eligibility and verification conditions defined by its policy. Record it in a qualification section with evidence/provenance; it is not automatically a negotiated term.
- Every CONTRACTUAL property must be agreed and included as a negotiated term.
- PREFERRED, OPTIONAL, and INFORMATIONAL properties may be omitted unless an explicit include-in-draft rule requires them. If included as a negotiated term, the applicable agreement conditions must still be met.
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

## 8. CLM integration boundary

The draft may later be mapped to a separately designed integration contract. That contract must define field mapping, validation, version pinning, provenance, rejection behavior, and explicit user confirmation.

No direct write path to CLM is part of this specification. The future adapter must not silently create or amend a CLM agreement.

## 9. Required tests

- complete draft with all contractual properties agreed;
- incomplete draft with one unresolved contractual property;
- mandatory evidence pending;
- proposal without acceptance excluded;
- acceptance of a superseded proposal excluded;
- one agreed property does not imply agreement on others;
- negotiated value without profile source retains explicit provenance;
- invalid type or incompatible property version;
- missing provenance;
- repeated composition is idempotent;
- old draft version remains unchanged after a later negotiation event;
- composer cannot invoke or mutate CLM.

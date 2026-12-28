# P4 Agreement Draft Composer Implementation Status

**Status:** Implemented on `feat/p4-agreement-draft-composer`; awaiting CI and review.  
**Base:** P3 merge commit `41986be56967ea7f621b45534c3fb925c738e5f9`.

## Delivered

- Standalone `src/AgreementDraft.php`; no CLM dependency or write path.
- Immutable `DraftInclusionDecision` and `DraftInclusionSnapshot`, scoped to one NegotiationSession and draft revision.
- Explicit project-side decision authority reference for representatives; delegated INCLUDE/EXCLUDE is verified against the exact action, principal, property scope, validity interval, and authority reference pinned in the session; EXCLUDE requires a reason.
- CONTRACTUAL terms are REQUIRED_INCLUDE and cannot be overridden by discretionary inclusion/exclusion decisions.
- MANDATORY properties are emitted only in a separate qualification section, never as negotiated terms by default.
- PREFERRED, OPTIONAL, and INFORMATIONAL values are omitted unless explicit INCLUDE exists; included values are emitted in a separate supplemental disclosure section, not as negotiated terms.
- Current P3 negotiates CONTRACTUAL properties only. Explicit inclusion of PREFERRED/OPTIONAL/INFORMATIONAL values creates a supplemental disclosure only from the pinned authorized MatchingRun projection; required evidence must be VERIFIED. It never fabricates bilateral agreement or inserts these values into negotiated terms.
- Exact proposal/acceptance event provenance is verified for the accepted proposal revision, including value hash and two distinct principal parties.
- Agreed values are revalidated against the exact PropertyDefinition type and pinned contractual comparator.
- Required evidence must be VERIFIED. Internal evidence metadata is made available to the composer through a method excluded from project-facing MatchingResult JSON.
- Draft output includes pinned session/run/requirement/template/inclusion/rule references, content hash, terms, qualification results, unresolved items, validation errors, and warnings.
- Deterministic composition for identical immutable inputs; composition does not mutate NegotiationSession.
- 13 focused P4 acceptance scenarios in `tests/composer.php`.

## Explicit boundaries

- Draft is structured and non-binding; no signature, legal enforceability, or CLM registration is implied.
- No PDF/document rendering, UI, API, database, durable draft version store, or current-state staleness service.
- Draft IDs and versions are supplied by the caller; persistence and version sequencing are not implemented.
- P4 validates delegated inclusion decisions against the immutable authority grants pinned in the NegotiationSession. The application boundary remains responsible for authenticating the actor and supplying trusted grant snapshots.
- No CLM Agreement, AgreementVersion, ACL, obligation, reserve, repayment, or ledger mutation.
- No P1/P2 behavior or matching/negotiation semantics are expanded.
- Negotiation of PREFERRED/OPTIONAL/INFORMATIONAL values as bilateral terms still requires a separately approved P3 extension.

## Validation

The CI workflow runs PHP syntax checks and the P1/P2, P3, and P4 acceptance suites on PHP 8.2, 8.3, and 8.4.

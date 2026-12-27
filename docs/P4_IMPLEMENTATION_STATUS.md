# P4 Agreement Draft Composer Implementation Status

**Status:** Implemented on `feat/p4-agreement-draft-composer`; awaiting CI and review.  
**Base:** P3 merge commit `41986be56967ea7f621b45534c3fb925c738e5f9`.

## Delivered

- Standalone `src/AgreementDraft.php`; no CLM dependency or write path.
- Immutable `DraftInclusionDecision` and `DraftInclusionSnapshot`, scoped to one NegotiationSession and draft revision.
- Explicit project-side decision authority reference for representatives; EXCLUDE requires a reason.
- CONTRACTUAL terms are REQUIRED_INCLUDE and cannot be overridden by discretionary inclusion/exclusion decisions.
- MANDATORY properties are emitted only in a separate qualification section, never as negotiated terms by default.
- PREFERRED, OPTIONAL, and INFORMATIONAL terms are omitted unless explicit INCLUDE exists.
- Current P3 negotiates CONTRACTUAL properties only. Explicit inclusion of other levels is retained as a decision but reported unresolved with `NON_CONTRACTUAL_NEGOTIATION_NOT_SUPPORTED`; P4 does not invent agreement.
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
- Inclusion actor/authority references are snapshot assertions supplied by the trusted application boundary; P4 does not verify external identity, delegation signatures, or legal authority.
- No CLM Agreement, AgreementVersion, ACL, obligation, reserve, repayment, or ledger mutation.
- No P1/P2 behavior or matching/negotiation semantics are expanded.
- PREFERRED/OPTIONAL/INFORMATIONAL agreement requires a separately approved P3 extension.

## Validation

The CI workflow runs PHP syntax checks and the P1/P2, P3, and P4 acceptance suites on PHP 8.2, 8.3, and 8.4.

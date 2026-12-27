# PPAM and CLM Documentation Alignment

**Review date:** 2026-12-27  
**Purpose:** prevent two repositories from independently defining conflicting versions of the participant-profile and matching domain.

## 1. Sources inspected

- Val-Pot/CLM-PPAM PR #1, branch docs/ppam-specification, containing the standalone PPAM P0 specification.
- Val-Pot/CLM PR #94, merged into main, adding the contract-conditions registry and KZ profile.
- Val-Pot/CLM PR #95, merged into branch docs/contract-conditions-registry, adding docs/contract-conditions/PARTICIPANT_PROFILES_AND_ROLE_MATCHING.md. PR #95 is based on that documentation branch, not a standalone PPAM implementation.

The CLM document is an architectural concept for the eventual CLM context. It explicitly says it does not establish that the described entities or interfaces are implemented.

## 2. Authority

1. CLM-PPAM/docs/P0_DECISIONS.md is the normative source for the independent PPAM domain, its profile resolution, matching outcomes, evidence semantics, negotiation events, and PPAM draft composition.
2. The CLM participant-profile document is a CLM-facing architecture and integration-context document. It may describe CLM identity, authorization, AgreementVersion, atomic contract conditions, and lifecycle constraints, but it does not override PPAM's standalone domain rules.
3. If a future CLM implementation needs behavior that differs from PPAM, the difference must be specified as an explicit adapter/mapping or a separately reviewed domain change. It must not be introduced by copying divergent rules into both repositories.
4. PPAM remains independent: no CLM tables, APIs, services, runtime, ACL, Agreement, AgreementVersion, or ledger writes are permitted in the PPAM pilot.

## 3. Reconciled domain decisions

| Topic | PPAM normative decision | Relationship to CLM concept |
|---|---|---|
| Profile contexts | RoleContextProfile > ProjectParticipantProfile > ParticipantProfile | Aligns with the three-level profile hierarchy in the CLM concept. |
| Profile history | Immutable snapshot manifests over immutable assignment revisions | Aligns with versioned profile history. |
| Evidence | Evidence records and verification decisions are pinned in MatchingRun | Aligns with separate value/evidence states; PPAM adds reproducibility requirements. |
| Matching outcomes | MATCH, MISMATCH, NEGOTIABLE, UNKNOWN, UNVERIFIED, EVIDENCE_REJECTED, CONFLICT, NOT_APPLICABLE | Normalizes and extends the CLM concept's shorter list; rejected evidence is explicit. |
| Requirement levels | MANDATORY, CONTRACTUAL, PREFERRED, OPTIONAL, INFORMATIONAL | Same five levels; MANDATORY and CONTRACTUAL remain distinct. |
| Negotiation | Two principal parties; exact-revision acceptance; explicit re-proposal in a new session | Preserves CLM's no-silent-consent boundary while reducing repeated work. |
| Draft inclusion | Explicit DraftInclusionDecision; contractual terms required; mandatory qualifications separate | PPAM draft is not a CLM agreement or AgreementVersion. |
| Privacy | Property-, project-, role-, purpose-, and time-scoped disclosure | Aligns with CLM's project isolation and participant-controlled disclosure principles. |
| Contract lifecycle | PPAM produces a non-binding structured draft only | CLM's own AgreementVersion and atomic-condition process remains outside PPAM. |

## 4. Important distinction: ProjectParticipantProfile vs ProjectRequirementProfile

- ProjectParticipantProfile describes what one participant discloses or states for one project, across that participant's roles in that project.
- ProjectRequirementProfile describes what the project requires from candidates for a role.
- RoleContextProfile describes participant-specific values for one exact RoleAssignment and has the highest precedence.

These are separate entities and must not be conflated.

## 5. Change control

A change to a PPAM normative rule is made first in this repository and reviewed through its own pull request. A corresponding CLM document update, if needed, is a separate CLM change and must preserve CLM's independent review/merge process. No PR in one repository authorizes changes or merges in the other.

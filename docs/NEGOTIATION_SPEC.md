# Negotiation Engine Specification

**Status:** P3 implementation contract  
**Depends on:** accepted P0, P1, and P2  
**Boundary:** standalone PPAM; in-memory prototype; no persistence, API, UI, or CLM integration

## 1. Purpose and scope

Negotiation converts contractual property requirements and matching findings into explicit, auditable decisions between two principals. It is property-level and does not create a legal agreement, AgreementDraft, or CLM record.

P3 negotiates **CONTRACTUAL** properties only. MANDATORY properties remain qualification gates and are never negotiated as a substitute for eligibility. PREFERRED, OPTIONAL, and INFORMATIONAL terms may be considered later through the separately specified draft-inclusion workflow; P3 does not silently turn them into contractual terms.

## 2. Immutable session context

A NegotiationSession pins:

- session, project, RoleAssignment, project-side principal, and candidate principal;
- originating MatchingRun ID, creation timestamp, evaluation instant, input snapshot hash, and rule-set version through the pinned result;
- exact RequirementProfile ID, version, and canonical content hash;
- RoleTemplate ID and version;
- profile snapshot references, disclosure snapshot ID and grant revisions, and evidence provenance through the MatchingResult snapshot;
- authority grants supplied by the trusted application boundary;
- optional prior session reference used only for explicit fresh re-proposal.

There are exactly two principal parties: the project-side principal and the candidate participant. An agent or representative is an actor for one principal, not a third principal.

A new assessment that should reflect changed requirements, profiles, evidence, or disclosure requires a new MatchingRun and NegotiationSession. An existing session never changes its pinned context. Prior acceptances are not copied to the new session.

## 3. Property state

Property state is derived from append-only events:

- NOT_STARTED
- PROPOSED
- COUNTERPROPOSED
- AGREED
- REJECTED
- WITHDRAWN

Each property has its own optimistic revision and proposal revision. Session revision is separate. Agreement on one property does not imply agreement on another property or completion of the session.

## 4. Commands and events

Supported commands/events:

- PROPOSE
- COUNTERPROPOSE
- ACCEPT
- REJECT
- WITHDRAW
- REPROPOSE_PRIOR_TERM
- SESSION_COMPLETE
- SESSION_CANCEL
- SESSION_CLOSE
- SESSION_ADMIN_CLOSE (application-boundary administrative action)

Every event records a sequential event number/ID, idempotency key and command hash, session/property IDs, proposal revision and value where applicable, canonical value hash, actor, represented principal, authority reference, server-assigned timestamp, reason, superseded/answered event reference, expected property revision, and before/after states.

Events are immutable and append-only. Corrections are new events. The event stream is the source of truth; the projector deterministically reconstructs property and session state.

## 5. Transition rules

### PROPOSE

Allowed when a contractual property is NOT_STARTED, REJECTED, or WITHDRAWN. The proposer is deemed to assent to that exact offer revision. A new offer increments the proposal revision and does not erase prior history.

### COUNTERPROPOSE

Allowed only for the principal receiving the active offer. It creates a new proposal revision and supersedes the previous active offer. The counterproposer is deemed to assent to the new counterproposal.

### ACCEPT

Allowed only for the recipient of the active proposal. It must name the exact active proposal revision. Acceptance of revision N cannot accept revision N+1. The property becomes AGREED only after the recipient accepts the exact offer.

### REJECT

Allowed only for the recipient of the active proposal. P3 requires a non-empty rejection reason. The property becomes REJECTED; other properties remain unchanged.

### WITHDRAW

Allowed only for the principal who made the active proposal. The property becomes WITHDRAWN.

### Value validation

Every proposed value must match the exact pinned PropertyDefinition type and cardinality and satisfy the pinned contractual comparator/constraint. No cross-version conversion, inferred unit conversion, or implicit normalization is performed. A value outside the effective contractual constraint is rejected rather than treated as an agreed exception.

### Agreed terms

There is no REOPEN or in-place amendment command. An AGREED property is terminal in its session. Changing an agreed term requires a new MatchingRun and NegotiationSession.

### REPROPOSE_PRIOR_TERM

Allowed only in a new session explicitly referencing the prior session and a property that was AGREED there. The original proposer must explicitly initiate it. The new MatchingRun and current requirement snapshot must still contain the exact property definition version, and the prior value must satisfy the new pinned contractual constraint. The event references the prior session and accepted offer. It creates a new proposal revision; the other principal must freshly accept it. The prior acceptance is provenance only.

## 6. Identity, authority, concurrency, and idempotency

- A principal may act for itself.
- A representative may act only under a pinned authority grant matching actor, represented principal, action, property scope, and validity interval.
- The authority grant is an input from a trusted application boundary; this in-memory prototype does not verify signatures, external identity, or legal authority.
- Every property command carries an expected property revision. Session commands carry an expected session revision. Stale commands fail with a conflict and must be retried only after reloading current state.
- Every command requires an idempotency key. Repeating the same key and same command returns the existing session without appending a duplicate event. Reusing a key for a different command is rejected.
- Event sequence is assigned by the engine. Durable multi-process use must enforce append and expected-revision checks atomically in persistence.

The engine assigns event timestamps through an injected clock; callers cannot pass timestamps in individual commands. Production must supply a trusted server clock.

## 7. Session completion and terminal outcomes

SESSION_COMPLETE is allowed only when:

1. the originating MatchingResult has ELIGIBLE status (all mandatory qualifications are satisfied);
2. every CONTRACTUAL property in the pinned RequirementProfile is AGREED;
3. the completing actor is one of the two principals or has explicit session-scoped authority;
4. the completion event is appended with the current expected session revision.

A session may instead be cancelled or closed with unresolved properties. CANCEL and CLOSE require a reason and never imply a complete agreement or draft. An active project-scoped PPAM administrator may close an open session through the trusted application boundary. This is recorded as SESSION_ADMIN_CLOSE with the administrator actor and PPAM_ADMIN authority marker, distinct from either principal's SESSION_CLOSE. It cannot alter a completed or already closed session, cannot mark properties AGREED, and cannot create an AgreementDraft.

Matching agreement-readiness is not party consent. Only the exact proposal acceptance events establish AGREED.

## 8. Deliberate implementation boundaries

P3 is an in-memory domain prototype. It does not implement durable event storage, database transactions, multi-process locking, production identity, external authority validation, trusted MatchingRun creation, current disclosure revalidation, API, UI, legal agreement generation, draft inclusion, or CLM integration.

Before API or persistence exposure, a trusted application service must validate current identity and authority, create MatchingRuns with server-assigned immutable timestamps, revalidate current disclosure grants, and persist session/event append operations atomically with optimistic concurrency. A replayed entire old MatchingRun batch is not made fresh merely because a new NegotiationSession is created.

## 9. Acceptance tests

P3 covers:

1. proposal and exact-revision acceptance;
2. counterproposal and acceptance of the counterproposal;
3. stale proposal revision rejection;
4. rejection reason and property isolation;
5. proposer-only withdrawal;
6. independent property states and partial agreement;
7. unauthorized actor rejection;
8. representative authority scope and validity;
9. idempotent retry and conflicting key reuse;
10. concurrent commands using the same expected revision;
11. rejection of non-CONTRACTUAL properties;
12. exact type and requirement-constraint validation;
13. completion only after all contractual terms are agreed and mandatory eligibility is ELIGIBLE;
14. immutable pinned session context;
15. no automatic carry-forward of prior terms;
16. explicit re-proposal by the original proposer with fresh acceptance;
17. deterministic event replay;
18. cancellation and closure without implying completion;\n19. prior-term continuation cannot cross project principal or role-assignment context.

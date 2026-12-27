# Negotiation Engine Specification

**Status:** Draft for P0 review

## 1. Purpose

Negotiation turns matching findings and unresolved contractual values into explicit, auditable decisions between parties. It operates per property and does not create a legal agreement or CLM record.

## 2. Session context

A NegotiationSession references:

- project and RoleAssignment;
- participant and counterparty identities;
- authority/representation context for each actor;
- originating MatchingRun;
- pinned ProjectRequirementProfile and RoleTemplate versions;
- initial resolved profile snapshots;
- session status and revision.

The session's context is immutable. If requirements change materially, the application must create an explicit amendment or a new session according to a rule approved before implementation. It must never silently replace the pinned requirements.

## 3. Property negotiation state

Suggested states:

- NOT_STARTED
- PROPOSED
- COUNTERPROPOSED
- AGREED
- REJECTED
- WITHDRAWN

The state is per property and derived from its event history. Session-level state is separate.

## 4. Events

Minimum event types:

- PROPOSE
- COUNTERPROPOSE
- ACCEPT
- REJECT
- WITHDRAW
- REOPEN (only if explicitly allowed by policy)
- SESSION_COMPLETE
- SESSION_CANCEL
- SESSION_CLOSE

Each event records:

- unique event ID and idempotency key;
- session and property IDs where applicable;
- proposal revision and value;
- actor and represented participant, if any;
- actor authority reference;
- timestamp;
- reason/comment where required;
- event being answered or superseded;
- prior state and resulting state.

Events are append-only. A correction is a new event, not an edit to history.

## 5. Transition rules

### PROPOSE
Allowed when the property is NOT_STARTED, or when the current policy permits a new proposal after a prior terminal state. Creates a new proposal revision and sets PROPOSED.

### COUNTERPROPOSE
Allowed in response to an active proposal. Creates a new revision, references the proposal it counters, and sets COUNTERPROPOSED. The previous proposal remains in history but is no longer the active offer.

### ACCEPT
Accepts one exact active proposal revision. The accepting actor must be a required party other than the proposer, unless the policy explicitly supports multi-party acknowledgement. The state becomes AGREED only when all required parties have accepted the same effective revision.

An acceptance of revision N does not accept revision N+1.

### REJECT
Rejects the referenced active proposal. The reason is required when the property policy requires it. The property becomes REJECTED; other property states are unchanged.

### WITHDRAW
Withdraws the actor's own active proposal or counterproposal. The property becomes WITHDRAWN unless another active proposal is created by a subsequent event.

### REOPEN
If allowed, reopens a previously agreed/rejected property through an explicit event, reason, and new revision. Existing acceptance history remains intact. Whether reopening is permitted after session completion is an open P0 decision.

## 6. Concurrency and idempotency

- Commands include an expected property revision or expected state version.
- A command based on a stale revision is rejected with a conflict response; the client must reload and decide again.
- An idempotency key prevents duplicate processing of retried commands.
- Events are ordered by a server-assigned sequence within the session.
- Two concurrent proposals cannot both silently become the active offer for the same property.
- Acceptance is bound to the exact proposal revision and value hash.

## 7. Session completion

A session may be marked complete only when:

1. all required parties and authority checks are satisfied;
2. all properties required for draft readiness are AGREED;
3. all mandatory requirements that need verification are satisfied;
4. no unresolved policy or value conflicts remain;
5. the completion action is explicitly recorded.

A session may be cancelled or closed with unresolved items, but the resulting status must clearly indicate that no complete draft was achieved.

Partial agreement is valid and visible. Agreement on one property never implies agreement on another property or on the entire draft.

## 8. Profile and requirement changes during negotiation

A profile update does not silently alter the session's pinned values.

A change that affects the active negotiation must be represented as an explicit event or amendment that references the new profile/requirement version and explains its effect. P0 must decide whether material requirement changes force a new MatchingRun and a new NegotiationSession. The safe default is to preserve the old session and start a new run/session for materially changed requirements.

## 9. Required tests

- proposal and acceptance;
- counterproposal then acceptance;
- acceptance of stale proposal revision rejected;
- rejection with required reason;
- withdrawal;
- independent agreement on multiple properties;
- partial agreement and incomplete session;
- unauthorized actor and invalid representation;
- duplicate idempotency key;
- concurrent commands using same expected revision;
- session completion with unresolved contractual property;
- profile update during session;
- event history replay produces the same property and session states.

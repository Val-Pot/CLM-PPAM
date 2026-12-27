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
- initial resolved profile snapshots, including ProjectParticipantProfile;
- evidence-decision and disclosure snapshots used by the originating MatchingRun;
- session status and revision.

The session's context is immutable. P0 supports exactly two principal parties: the project-side party and the candidate participant. A representative is an actor acting for one of those principals, not a third principal.

Any material ProjectRequirementProfile change requires a new MatchingRun and a new NegotiationSession. Profile changes likewise do not replace the session's pinned values. The old session remains inspectable and unchanged. Prior acceptances are not carried into a new session automatically.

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
- REPROPOSE_PRIOR_TERM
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

Events are append-only. A correction is a new event, not an edit to history. REPROPOSE_PRIOR_TERM records the prior session and agreed term being reintroduced, the original proposer, the new proposal revision, and the actor explicitly initiating the fresh offer.

## 5. Transition rules

### PROPOSE
Allowed when the property is NOT_STARTED, REJECTED, or WITHDRAWN. Creates a new proposal revision and sets PROPOSED. A new proposal does not erase the earlier terminal event or its history.

### COUNTERPROPOSE
Allowed in response to an active proposal. Creates a new revision, references the proposal it counters, and sets COUNTERPROPOSED. The previous proposal remains in history but is no longer the active offer.

### ACCEPT
Accepts one exact active proposal revision. In P0, the proposer is deemed to assent to the offer by submitting it; the other principal party must accept it. On acceptance by that counterparty, the property becomes AGREED.

For a counterproposal, the counterproposer is deemed to assent to its own counterproposal; the original proposer must accept it. An acceptance of revision N does not accept revision N+1. A representative may accept only on behalf of the principal whose authority is recorded and valid for the property/action.

### REJECT
Rejects the referenced active proposal. The reason is required when the property policy requires it. The property becomes REJECTED; other property states are unchanged.

### WITHDRAW
Withdraws the actor's own active proposal or counterproposal. The property becomes WITHDRAWN unless another active proposal is created by a subsequent event.

### Reopening agreed terms
There is no REOPEN event in P0. An agreed term cannot be changed in place. Changing an agreed term requires a new MatchingRun and NegotiationSession.

### REPROPOSE_PRIOR_TERM
Allowed only in a new NegotiationSession that references a prior session and a specific previously AGREED property. The original proposer must explicitly initiate this event. It creates a new proposal revision in the new session, using the prior agreed value only if it remains valid under the new requirement and profile snapshots. The other principal must ACCEPT the exact new revision. The old acceptance is provenance only and does not count as current-session acceptance. If either party changes the value, use an ordinary PROPOSE/COUNTERPROPOSE flow.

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

A profile, evidence, disclosure, or requirement update does not alter the active session's pinned values. If an update is intended to affect the assessment, create a new MatchingRun and NegotiationSession. The previous session remains immutable and prior acceptances do not transfer automatically.

To avoid needlessly re-negotiating unchanged terms, a party may explicitly re-propose a previously agreed term in the new session using REPROPOSE_PRIOR_TERM. This is a fresh offer, not automatic carry-forward: the original proposer must take the explicit action and the other principal must freshly accept the new revision. The new run must first confirm that the term remains valid and in scope.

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
- profile/evidence/disclosure update during session leaves the pinned session unchanged;
- prior agreed term is not transferred automatically;
- explicit REPROPOSE_PRIOR_TERM creates a new revision and requires fresh counterparty acceptance;
- event history replay produces the same property and session states.

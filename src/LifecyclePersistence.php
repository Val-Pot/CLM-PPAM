<?php
declare(strict_types=1);

namespace PPAM;

use PDO;
use PDOException;
use Throwable;

/**
 * Explicit JSON codecs for the immutable PPAM domain snapshots used by the
 * SQLite lifecycle pilot. No PHP object serialization or client hydration.
 */
final class LifecycleJsonCodec
{
    public static function encode(mixed $value): string
    {
        return CanonicalJson::encode($value);
    }

    private static function decode(string $json): array
    {
        $value = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($value)) throw new DomainException('Persisted PPAM snapshot is not a JSON object.');
        return $value;
    }

    public static function profileSnapshot(string $json): ProfileSnapshot
    {
        $d = self::decode($json);
        $assignments = array_map(static fn(array $a): PropertyAssignment => new PropertyAssignment(
            $a['assignmentId'], $a['revision'], $a['participantId'], $a['propertyId'], $a['definitionVersion'],
            $a['value'], ContextType::from($a['contextType']), $a['contextId'], $a['validFrom'], $a['validUntil'],
            AssignmentStatus::from($a['status']), $a['sourceType'], $a['sourceReference'], $a['declaredBy'], $a['declaredAt'],
        ), $d['assignments']);
        return new ProfileSnapshot($d['profileId'], $d['version'], ContextType::from($d['contextType']),
            $d['participantId'], $d['contextId'], $assignments);
    }

    public static function requirementProfile(string $json): RequirementProfile
    {
        $d = self::decode($json);
        $properties = array_map(static function (array $p): RequirementProperty {
            $definition = $p['definition'];
            return new RequirementProperty(
                new PropertyDefinition($definition['propertyId'], $definition['version'], $definition['code'],
                    $definition['valueType'], $definition['cardinality'], $definition['allowedValues']),
                RequirementLevel::from($p['level']),
                Comparator::from($p['comparator']),
                $p['constraint'],
                $p['evidenceRequired'],
                $p['negotiable'],
                GateConsequence::from($p['missingEligibility']),
                GateConsequence::from($p['unverifiedEligibility']),
                GateConsequence::from($p['rejectedEligibility']),
            );
        }, $d['properties']);
        return new RequirementProfile($d['profileId'], $d['version'], $d['projectId'],
            $d['roleTemplateId'], $d['roleTemplateVersion'], $properties);
    }

    public static function roleAssignment(string $json): RoleAssignment
    {
        $d = self::decode($json);
        return new RoleAssignment($d['roleAssignmentId'], $d['projectId'], $d['participantId'],
            $d['roleTemplateId'], $d['roleTemplateVersion']);
    }

    public static function matchingResult(string $json): MatchingResult
    {
        $d = self::decode($json);
        $properties = array_map(static fn(array $p): PropertyMatchResult => new PropertyMatchResult(
            $p['propertyId'], $p['propertyCode'], $p['definitionVersion'], RequirementLevel::from($p['requirementLevel']),
            PropertyOutcome::from($p['outcome']), $p['resolvedValue'], $p['valueState'], EvidenceState::from($p['evidenceState']),
            $p['claimComparison'] === null ? null : PropertyOutcome::from($p['claimComparison']),
            $p['eligibilityImpact'], $p['readinessImpact'], $p['reasonCodes'], $p['explanation'], $p['provenance'],
            $p['evidenceDecision'],
        ), $d['properties']);
        return new MatchingResult($d['runId'], $d['createdAt'], $d['evaluationInstant'], $d['inputSnapshotHash'],
            $d['matchingRuleSetVersion'], Eligibility::from($d['eligibility']), AgreementReadiness::from($d['agreementReadiness']),
            $properties, $d['auditTrace'], $d['inputRefs']);
    }

    public static function negotiationEvent(string $json): NegotiationEvent
    {
        $d = self::decode($json);
        return new NegotiationEvent(
            $d['sequence'], $d['eventId'], NegotiationAction::from($d['type']), $d['propertyId'],
            $d['proposalRevision'], $d['value'], $d['valueHash'], $d['actorId'], $d['principalId'],
            $d['authorityReference'], $d['occurredAt'], $d['reason'], $d['targetSequence'], $d['priorSessionId'],
            $d['priorEventSequence'], $d['expectedPropertyRevision'], $d['idempotencyKey'], $d['commandHash'],
            $d['stateBefore'], $d['stateAfter'],
        );
    }

    public static function negotiationContext(string $json, array $events): NegotiationSession
    {
        $d = self::decode($json);
        $requirements = self::requirementProfile(self::encode($d['requirements']));
        $matching = self::matchingResult(self::encode($d['matchingResult']));
        $role = self::roleAssignment(self::encode($d['roleAssignment']));
        $grants = array_map(static function (array $g): NegotiationAuthorityGrant {
            return new NegotiationAuthorityGrant(
                $g['actorId'], $g['principalId'], $g['authorityReference'],
                array_map(static fn(string $a): NegotiationAction => NegotiationAction::from($a), $g['actions']),
                $g['propertyIds'], $g['validFrom'], $g['validUntil'],
            );
        }, $d['authorityGrants']);
        return new NegotiationSession(
            $d['sessionId'], $d['projectId'], $d['roleAssignmentId'], $d['projectPrincipalId'],
            $d['candidatePrincipalId'], $d['matchingRunId'], $d['matchingCreatedAt'], $d['evaluationInstant'],
            $d['matchingInputSnapshotHash'], $d['requirementProfileId'], $d['requirementProfileVersion'],
            $d['requirementProfileHash'], $d['roleTemplateId'], $d['roleTemplateVersion'],
            $d['profileSnapshotRefs'], $d['disclosureSnapshotId'], $d['disclosureGrantRevisions'],
            $requirements, $matching, $role, $grants, $d['priorSessionId'], $events,
        );
    }
}

/**
 * PPAM-owned SQLite persistence for the profile→matching→negotiation→draft
 * pilot. The disclosure repository/guard must share this PDO connection so
 * consent revalidation and initial session creation can share BEGIN IMMEDIATE.
 */
final class SqliteLifecycleRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new DomainException('PPAM lifecycle repository requires SQLite.');
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ppam_profile_snapshots (
    profile_id TEXT NOT NULL,
    version INTEGER NOT NULL CHECK(version > 0),
    payload_json TEXT NOT NULL,
    content_hash TEXT NOT NULL,
    PRIMARY KEY(profile_id, version)
);
CREATE TABLE IF NOT EXISTS ppam_requirement_profiles (
    profile_id TEXT NOT NULL,
    version INTEGER NOT NULL CHECK(version > 0),
    payload_json TEXT NOT NULL,
    content_hash TEXT NOT NULL,
    PRIMARY KEY(profile_id, version)
);
CREATE TABLE IF NOT EXISTS ppam_role_assignments (
    role_assignment_id TEXT PRIMARY KEY,
    payload_json TEXT NOT NULL,
    content_hash TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS ppam_matching_runs (
    run_id TEXT PRIMARY KEY,
    created_at TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    content_hash TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS ppam_negotiation_sessions (
    session_id TEXT PRIMARY KEY,
    context_json TEXT NOT NULL,
    context_hash TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS ppam_negotiation_session_heads (
    session_id TEXT PRIMARY KEY,
    revision INTEGER NOT NULL CHECK(revision >= 0),
    FOREIGN KEY(session_id) REFERENCES ppam_negotiation_sessions(session_id)
);
CREATE TABLE IF NOT EXISTS ppam_negotiation_events (
    session_id TEXT NOT NULL,
    sequence INTEGER NOT NULL CHECK(sequence > 0),
    event_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    command_hash TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    PRIMARY KEY(session_id, sequence),
    UNIQUE(session_id, event_id),
    UNIQUE(session_id, idempotency_key),
    FOREIGN KEY(session_id) REFERENCES ppam_negotiation_sessions(session_id)
);
CREATE TABLE IF NOT EXISTS ppam_agreement_drafts (
    draft_id TEXT NOT NULL,
    draft_version INTEGER NOT NULL CHECK(draft_version > 0),
    session_id TEXT NOT NULL,
    content_hash TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    PRIMARY KEY(draft_id, draft_version),
    FOREIGN KEY(session_id) REFERENCES ppam_negotiation_sessions(session_id)
);
SQL);
        foreach ([
            'ppam_profile_snapshots', 'ppam_requirement_profiles', 'ppam_role_assignments',
            'ppam_matching_runs', 'ppam_negotiation_sessions', 'ppam_negotiation_events',
            'ppam_agreement_drafts',
        ] as $table) {
            $this->pdo->exec("CREATE TRIGGER IF NOT EXISTS {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'PPAM lifecycle history is immutable'); END");
            $this->pdo->exec("CREATE TRIGGER IF NOT EXISTS {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'PPAM lifecycle history is immutable'); END");
        }
    }

    private function transaction(callable $operation): mixed
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            try { $this->pdo->exec('ROLLBACK'); } catch (Throwable) {}
            if ($error instanceof PDOException) throw new DomainException('PPAM lifecycle persistence conflict.');
            throw $error;
        }
    }

    private function insertImmutable(string $table, array $columns, array $values, string $identity): void
    {
        $json = LifecycleJsonCodec::encode($values['payload']);
        $hash = hash('sha256', $json);
        $select = $this->pdo->prepare("SELECT content_hash FROM {$table} WHERE {$identity}");
        $select->execute($values['identity']);
        $existing = $select->fetchColumn();
        if (is_string($existing)) {
            if (!hash_equals($existing, $hash)) throw new DomainException('Immutable PPAM snapshot identity already exists with different content.');
            return;
        }
        $insert = $this->pdo->prepare("INSERT INTO {$table} (" . implode(',', $columns) . ") VALUES (" . implode(',', array_fill(0, count($columns), '?')) . ")");
        $insert->execute(array_values($values['insert']));
    }

    public function saveProfileSnapshot(ProfileSnapshot $snapshot): void
    {
        $json = LifecycleJsonCodec::encode($snapshot);
        $hash = hash('sha256', $json);
        $this->transaction(function () use ($snapshot, $json, $hash): void {
            $q = $this->pdo->prepare('SELECT content_hash FROM ppam_profile_snapshots WHERE profile_id=? AND version=?');
            $q->execute([$snapshot->profileId, $snapshot->version]);
            $existing = $q->fetchColumn();
            if (is_string($existing)) {
                if (!hash_equals($existing, $hash)) throw new DomainException('Profile snapshot revision is immutable.');
                return;
            }
            $this->pdo->prepare('INSERT INTO ppam_profile_snapshots(profile_id,version,payload_json,content_hash) VALUES(?,?,?,?)')
                ->execute([$snapshot->profileId, $snapshot->version, $json, $hash]);
        });
    }

    public function loadProfileSnapshot(string $profileId, int $version): ProfileSnapshot
    {
        $q = $this->pdo->prepare('SELECT payload_json FROM ppam_profile_snapshots WHERE profile_id=? AND version=?');
        $q->execute([$profileId, $version]);
        $json = $q->fetchColumn();
        if (!is_string($json)) throw new DomainException('Profile snapshot not found.');
        return LifecycleJsonCodec::profileSnapshot($json);
    }

    public function saveRequirementProfile(RequirementProfile $profile): void
    {
        $json = LifecycleJsonCodec::encode($profile);
        $hash = hash('sha256', $json);
        $this->transaction(function () use ($profile, $json, $hash): void {
            $q = $this->pdo->prepare('SELECT content_hash FROM ppam_requirement_profiles WHERE profile_id=? AND version=?');
            $q->execute([$profile->profileId, $profile->version]);
            $existing = $q->fetchColumn();
            if (is_string($existing)) {
                if (!hash_equals($existing, $hash)) throw new DomainException('Requirement profile revision is immutable.');
                return;
            }
            $this->pdo->prepare('INSERT INTO ppam_requirement_profiles(profile_id,version,payload_json,content_hash) VALUES(?,?,?,?)')
                ->execute([$profile->profileId, $profile->version, $json, $hash]);
        });
    }

    public function loadRequirementProfile(string $profileId, int $version): RequirementProfile
    {
        $q = $this->pdo->prepare('SELECT payload_json FROM ppam_requirement_profiles WHERE profile_id=? AND version=?');
        $q->execute([$profileId, $version]);
        $json = $q->fetchColumn();
        if (!is_string($json)) throw new DomainException('Requirement profile not found.');
        return LifecycleJsonCodec::requirementProfile($json);
    }

    public function saveRoleAssignment(RoleAssignment $role): void
    {
        $json = LifecycleJsonCodec::encode($role);
        $hash = hash('sha256', $json);
        $this->transaction(function () use ($role, $json, $hash): void {
            $q = $this->pdo->prepare('SELECT content_hash FROM ppam_role_assignments WHERE role_assignment_id=?');
            $q->execute([$role->roleAssignmentId]);
            $existing = $q->fetchColumn();
            if (is_string($existing)) {
                if (!hash_equals($existing, $hash)) throw new DomainException('Role assignment identity is immutable in this pilot store.');
                return;
            }
            $this->pdo->prepare('INSERT INTO ppam_role_assignments(role_assignment_id,payload_json,content_hash) VALUES(?,?,?)')
                ->execute([$role->roleAssignmentId, $json, $hash]);
        });
    }

    public function loadRoleAssignment(string $roleAssignmentId): RoleAssignment
    {
        $q = $this->pdo->prepare('SELECT payload_json FROM ppam_role_assignments WHERE role_assignment_id=?');
        $q->execute([$roleAssignmentId]);
        $json = $q->fetchColumn();
        if (!is_string($json)) throw new DomainException('Role assignment not found.');
        return LifecycleJsonCodec::roleAssignment($json);
    }

    public function saveMatchingRun(MatchingResult $result): void
    {
        $json = LifecycleJsonCodec::encode($result);
        $hash = hash('sha256', $json);
        $this->transaction(function () use ($result, $json, $hash): void {
            $q = $this->pdo->prepare('SELECT content_hash FROM ppam_matching_runs WHERE run_id=?');
            $q->execute([$result->runId]);
            $existing = $q->fetchColumn();
            if (is_string($existing)) {
                if (!hash_equals($existing, $hash)) throw new DomainException('MatchingRun ID already exists with different immutable content.');
                return;
            }
            $this->pdo->prepare('INSERT INTO ppam_matching_runs(run_id,created_at,payload_json,content_hash) VALUES(?,?,?,?)')
                ->execute([$result->runId, $result->createdAt, $json, $hash]);
        });
    }

    public function loadMatchingRun(string $runId): MatchingResult
    {
        $q = $this->pdo->prepare('SELECT payload_json FROM ppam_matching_runs WHERE run_id=?');
        $q->execute([$runId]);
        $json = $q->fetchColumn();
        if (!is_string($json)) throw new DomainException('MatchingRun not found.');
        return LifecycleJsonCodec::matchingResult($json);
    }

    private function contextOnly(NegotiationSession $session): NegotiationSession
    {
        return new NegotiationSession(
            $session->sessionId, $session->projectId, $session->roleAssignmentId, $session->projectPrincipalId,
            $session->candidatePrincipalId, $session->matchingRunId, $session->matchingCreatedAt,
            $session->evaluationInstant, $session->matchingInputSnapshotHash, $session->requirementProfileId,
            $session->requirementProfileVersion, $session->requirementProfileHash, $session->roleTemplateId,
            $session->roleTemplateVersion, $session->profileSnapshotRefs, $session->disclosureSnapshotId,
            $session->disclosureGrantRevisions, $session->requirements, $session->matchingResult,
            $session->roleAssignment, $session->authorityGrants, $session->priorSessionId, [],
        );
    }

    private function insertSession(NegotiationSession $session): void
    {
        $context = $this->contextOnly($session);
        $json = LifecycleJsonCodec::encode($context);
        $hash = $context->contextSnapshotHash();
        $this->pdo->prepare('INSERT INTO ppam_negotiation_sessions(session_id,context_json,context_hash) VALUES(?,?,?)')
            ->execute([$session->sessionId, $json, $hash]);
        $this->pdo->prepare('INSERT INTO ppam_negotiation_session_heads(session_id,revision) VALUES(?,0)')
            ->execute([$session->sessionId]);
        if ($session->events !== []) {
            foreach ($session->events as $event) $this->insertEvent($session->sessionId, $event);
            $this->pdo->prepare('UPDATE ppam_negotiation_session_heads SET revision=? WHERE session_id=?')
                ->execute([count($session->events), $session->sessionId]);
        }
    }

    private function insertEvent(string $sessionId, NegotiationEvent $event): void
    {
        $this->pdo->prepare('INSERT INTO ppam_negotiation_events(session_id,sequence,event_id,idempotency_key,command_hash,payload_json) VALUES(?,?,?,?,?,?)')
            ->execute([$sessionId, $event->sequence, $event->eventId, $event->idempotencyKey,
                $event->commandHash, LifecycleJsonCodec::encode($event)]);
    }

    public function startAndPersistSession(
        NegotiationEngine $engine,
        string $sessionId,
        string $projectPrincipalId,
        RoleAssignment $role,
        RequirementProfile $requirements,
        MatchingResult $matching,
        array $authorityGrants = [],
    ): NegotiationSession {
        return $this->transaction(function () use ($engine, $sessionId, $projectPrincipalId, $role, $requirements, $matching, $authorityGrants): NegotiationSession {
            $session = $engine->startSession($sessionId, $projectPrincipalId, $role, $requirements, $matching, $authorityGrants);
            $this->insertSession($session);
            return $session;
        });
    }

    public function appendNegotiationSession(NegotiationSession $session, int $expectedRevision): NegotiationSession
    {
        return $this->transaction(function () use ($session, $expectedRevision): NegotiationSession {
            $q = $this->pdo->prepare('SELECT h.revision,s.context_hash FROM ppam_negotiation_session_heads h JOIN ppam_negotiation_sessions s ON s.session_id=h.session_id WHERE h.session_id=?');
            $q->execute([$session->sessionId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) throw new DomainException('Negotiation session not found.');
            $current = (int) $row['revision'];
            $context = $this->contextOnly($session);
            if (!hash_equals((string) $row['context_hash'], $context->contextSnapshotHash())) {
                throw new DomainException('Negotiation session context is immutable.');
            }
            if ($current !== $expectedRevision) {
                $retryEvents = array_slice($session->events, $expectedRevision);
                foreach ($retryEvents as $event) {
                    $existing = $this->pdo->prepare('SELECT command_hash FROM ppam_negotiation_events WHERE session_id=? AND idempotency_key=?');
                    $existing->execute([$session->sessionId, $event->idempotencyKey]);
                    $hash = $existing->fetchColumn();
                    if (!is_string($hash) || !hash_equals($hash, $event->commandHash)) {
                        throw new DomainException('STALE_SESSION_REVISION: reload the session before retrying.');
                    }
                }
                return $this->loadNegotiationSession($session->sessionId);
            }
            if (count($session->events) <= $expectedRevision) {
                throw new DomainException('A persisted negotiation command must append at least one event.');
            }
            $prefix = $this->pdo->prepare('SELECT event_id,command_hash FROM ppam_negotiation_events WHERE session_id=? ORDER BY sequence');
            $prefix->execute([$session->sessionId]);
            $stored = $prefix->fetchAll(PDO::FETCH_ASSOC);
            if (count($stored) !== $expectedRevision) throw new DomainException('Negotiation event history does not match the expected revision.');
            for ($i = 0; $i < $expectedRevision; $i++) {
                if ($stored[$i]['event_id'] !== $session->events[$i]->eventId
                    || !hash_equals($stored[$i]['command_hash'], $session->events[$i]->commandHash)) {
                    throw new DomainException('Negotiation event history prefix is immutable.');
                }
            }
            for ($i = $expectedRevision; $i < count($session->events); $i++) {
                $this->insertEvent($session->sessionId, $session->events[$i]);
            }
            $update = $this->pdo->prepare('UPDATE ppam_negotiation_session_heads SET revision=? WHERE session_id=? AND revision=?');
            $update->execute([count($session->events), $session->sessionId, $expectedRevision]);
            if ($update->rowCount() !== 1) throw new DomainException('STALE_SESSION_REVISION: concurrent command won the session revision.');
            return $session;
        });
    }

    public function loadNegotiationSession(string $sessionId): NegotiationSession
    {
        $q = $this->pdo->prepare('SELECT context_json FROM ppam_negotiation_sessions WHERE session_id=?');
        $q->execute([$sessionId]);
        $context = $q->fetchColumn();
        if (!is_string($context)) throw new DomainException('Negotiation session not found.');
        $eventsQuery = $this->pdo->prepare('SELECT payload_json FROM ppam_negotiation_events WHERE session_id=? ORDER BY sequence');
        $eventsQuery->execute([$sessionId]);
        $events = array_map(static fn(string $json): NegotiationEvent => LifecycleJsonCodec::negotiationEvent($json), $eventsQuery->fetchAll(PDO::FETCH_COLUMN));
        return LifecycleJsonCodec::negotiationContext($context, $events);
    }

    public function saveDraft(AgreementDraftResult $draft): void
    {
        $payload = $draft->jsonSerialize();
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->transaction(function () use ($draft, $json): void {
            $q = $this->pdo->prepare('SELECT content_hash FROM ppam_agreement_drafts WHERE draft_id=? AND draft_version=?');
            $q->execute([$draft->draftId, $draft->draftVersion]);
            $existing = $q->fetchColumn();
            if (is_string($existing)) {
                if (!hash_equals($existing, $draft->contentHash)) throw new DomainException('Draft revision already exists with different immutable content.');
                return;
            }
            $this->pdo->prepare('INSERT INTO ppam_agreement_drafts(draft_id,draft_version,session_id,content_hash,payload_json) VALUES(?,?,?,?,?)')
                ->execute([$draft->draftId, $draft->draftVersion, $draft->sessionId, $draft->contentHash, $json]);
        });
    }

    public function loadDraft(string $draftId, int $version): array
    {
        $q = $this->pdo->prepare('SELECT payload_json FROM ppam_agreement_drafts WHERE draft_id=? AND draft_version=?');
        $q->execute([$draftId, $version]);
        $json = $q->fetchColumn();
        if (!is_string($json)) throw new DomainException('Agreement draft not found.');
        $payload = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) throw new DomainException('Persisted agreement draft is invalid.');
        return $payload;
    }
}

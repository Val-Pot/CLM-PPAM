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
                true,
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
            $p['evidenceDecision'] ?? null,
        ), $d['properties']);
        return new MatchingResult($d['runId'], $d['createdAt'], $d['evaluationInstant'], $d['inputSnapshotHash'],
            $d['matchingRuleSetVersion'], Eligibility::from($d['eligibility']), AgreementReadiness::from($d['agreementReadiness']),
            $properties, $d['auditTrace'], $d['inputRefs']);
    }

    public static function rankingProfile(string $json): RankingProfile
    {
        $d = self::decode($json);
        $rules = array_map(static fn(array $r): PropertyScoreRule => new PropertyScoreRule(
            $r['propertyId'], $r['weight'], $r['matchScoreBasisPoints'], $r['mismatchScoreBasisPoints'],
            MissingScoreTreatment::from($r['missingTreatment']), $r['missingScoreBasisPoints'],
        ), $d['rules']);
        return new RankingProfile($d['profileId'], $d['version'], $d['requirementProfileId'],
            $d['requirementProfileVersion'], $rules, $d['minimumCoverageBasisPoints']);
    }

    public static function rankingRun(string $json): RankingRunResult
    {
        $d = self::decode($json);
        $candidates = array_map(static function (array $c): RankedCandidate {
            $contributions = array_map(static fn(array $v): PropertyScoreContribution => new PropertyScoreContribution(
                $v['propertyId'], $v['propertyCode'], PropertyOutcome::from($v['outcome']), $v['weight'],
                $v['scoreBasisPoints'], $v['included'], $v['treatment'],
            ), $c['contributions']);
            return new RankedCandidate(
                $c['participantId'], $c['matchingRunId'], $c['matchingInputSnapshotHash'], $c['matchingRuleSetVersion'],
                RankingStatus::from($c['status']), Eligibility::from($c['eligibility']), $c['rank'],
                $c['scoreBasisPoints'], $c['coverageBasisPoints'], $c['appliedWeight'], $c['configuredWeight'], $contributions,
            );
        }, $d['candidates']);
        return new RankingRunResult(
            $d['runId'], $d['createdAt'], $d['evaluationInstant'], $d['rankingProfileId'], $d['rankingProfileVersion'],
            $d['requirementProfileId'], $d['requirementProfileVersion'], $d['inputSnapshotHash'], $candidates,
        );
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
            $requirements, $matching, $role, $grants, $d['priorSessionId'], $events, $d['rankingRunId'] ?? null,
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
CREATE TABLE IF NOT EXISTS ppam_ranking_profiles (
    profile_id TEXT NOT NULL,
    version INTEGER NOT NULL CHECK(version > 0),
    payload_json TEXT NOT NULL,
    content_hash TEXT NOT NULL,
    PRIMARY KEY(profile_id, version)
);
CREATE TABLE IF NOT EXISTS ppam_persisted_ranking_runs (
    run_id TEXT PRIMARY KEY,
    ranking_profile_id TEXT NOT NULL,
    ranking_profile_version INTEGER NOT NULL,
    payload_json TEXT NOT NULL,
    content_hash TEXT NOT NULL,
    FOREIGN KEY(ranking_profile_id, ranking_profile_version) REFERENCES ppam_ranking_profiles(profile_id, version)
);
CREATE TABLE IF NOT EXISTS ppam_negotiation_sessions (
    session_id TEXT PRIMARY KEY,
    matching_run_id TEXT NOT NULL,
    context_json TEXT NOT NULL,
    context_hash TEXT NOT NULL,
    FOREIGN KEY(matching_run_id) REFERENCES ppam_matching_runs(run_id)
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
        $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_negotiation_session_heads_no_delete
BEFORE DELETE ON ppam_negotiation_session_heads
BEGIN SELECT RAISE(ABORT, 'negotiation session heads cannot be deleted'); END
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_negotiation_session_heads_advance_to_event_count
BEFORE UPDATE ON ppam_negotiation_session_heads
WHEN NEW.revision <= OLD.revision
  OR NEW.revision != (SELECT COUNT(*) FROM ppam_negotiation_events WHERE session_id = OLD.session_id)
BEGIN SELECT RAISE(ABORT, 'session head must advance to the exact append-only event count'); END
SQL);
        foreach ([
            'ppam_profile_snapshots', 'ppam_requirement_profiles', 'ppam_role_assignments',
            'ppam_matching_runs', 'ppam_ranking_profiles', 'ppam_persisted_ranking_runs', 'ppam_negotiation_sessions', 'ppam_negotiation_events',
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

    public function saveRankingProfile(RankingProfile $profile): void
    {
        $payload = [
            'profileId' => $profile->profileId,
            'version' => $profile->version,
            'requirementProfileId' => $profile->requirementProfileId,
            'requirementProfileVersion' => $profile->requirementProfileVersion,
            'rules' => array_map(static fn(PropertyScoreRule $r): array => [
                'propertyId' => $r->propertyId,
                'weight' => $r->weight,
                'matchScoreBasisPoints' => $r->matchScoreBasisPoints,
                'mismatchScoreBasisPoints' => $r->mismatchScoreBasisPoints,
                'missingTreatment' => $r->missingTreatment->value,
                'missingScoreBasisPoints' => $r->missingScoreBasisPoints,
            ], $profile->rules),
            'minimumCoverageBasisPoints' => $profile->minimumCoverageBasisPoints,
        ];
        $json = CanonicalJson::encode($payload);
        $hash = hash('sha256', $json);
        $this->transaction(function () use ($profile, $json, $hash): void {
            $q = $this->pdo->prepare('SELECT content_hash FROM ppam_ranking_profiles WHERE profile_id=? AND version=?');
            $q->execute([$profile->profileId, $profile->version]);
            $existing = $q->fetchColumn();
            if (is_string($existing)) {
                if (!hash_equals($existing, $hash)) throw new DomainException('RankingProfile revision is immutable.');
                return;
            }
            $this->pdo->prepare('INSERT INTO ppam_ranking_profiles(profile_id,version,payload_json,content_hash) VALUES(?,?,?,?)')
                ->execute([$profile->profileId, $profile->version, $json, $hash]);
        });
    }

    public function loadRankingProfile(string $profileId, int $version): RankingProfile
    {
        $q = $this->pdo->prepare('SELECT payload_json,content_hash FROM ppam_ranking_profiles WHERE profile_id=? AND version=?');
        $q->execute([$profileId, $version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['payload_json'] ?? null)
            || !hash_equals((string) ($row['content_hash'] ?? ''), hash('sha256', (string) $row['payload_json']))) {
            throw new DomainException('RankingProfile not found or its immutable content hash is invalid.');
        }
        return LifecycleJsonCodec::rankingProfile((string) $row['payload_json']);
    }

    /**
     * Trusted pilot orchestration: candidateRunIds is a server-built map
     * participant ID => persisted MatchingRun ID. No caller-supplied
     * MatchingResult objects or candidate scores are accepted.
     *
     * @param array<string,string> $candidateRunIds
     */
    public function rankAndPersist(
        RankingEngine $engine,
        string $runId,
        string $createdAt,
        string $rankingProfileId,
        int $rankingProfileVersion,
        array $candidateRunIds,
    ): RankingRunResult {
        error_log('PPAM_RANK_STORE: entering transaction');
        return $this->transaction(function () use (
            $engine, $runId, $createdAt, $rankingProfileId, $rankingProfileVersion, $candidateRunIds,
        ): RankingRunResult {
            error_log('PPAM_RANK_STORE: transaction acquired');
            if ($runId === '' || $candidateRunIds === []) {
                throw new DomainException('Ranking run identity and persisted candidate mapping are required.');
            }
            $profile = $this->loadRankingProfile($rankingProfileId, $rankingProfileVersion);
            error_log('PPAM_RANK_STORE: profile loaded');
            $candidateResults = [];
            foreach ($candidateRunIds as $participantKey => $matchingRunId) {
                $participantId = is_int($participantKey) ? (string) $participantKey : $participantKey;
                if (!is_string($participantId) || trim($participantId) === '' || !is_string($matchingRunId) || $matchingRunId === '') {
                    throw new DomainException('Ranking candidate mapping must contain non-empty participant and MatchingRun IDs.');
                }
                $matching = $this->loadMatchingRun($matchingRunId);
                error_log('PPAM_RANK_STORE: matching loaded');
                if (($matching->inputRefs['participantId'] ?? null) !== $participantId) {
                    throw new DomainException('Persisted MatchingRun participant does not match the trusted ranking candidate mapping.');
                }
                $candidateResults[$participantId] = $matching;
            }
            error_log('PPAM_RANK_STORE: engine start');
            try {
                $result = $engine->rankPilot($runId, $createdAt, $profile, $candidateResults);
            } catch (Throwable $error) {
                error_log('PPAM_RANK_STORE: engine failed: ' . get_class($error) . ': ' . $error->getMessage());
                throw $error;
            }
            error_log('PPAM_RANK_STORE: engine done');
            $json = LifecycleJsonCodec::encode($result);
            $hash = hash('sha256', $json);
            $existingQuery = $this->pdo->prepare('SELECT content_hash FROM ppam_persisted_ranking_runs WHERE run_id=?');
            $existingQuery->execute([$runId]);
            $existing = $existingQuery->fetchColumn();
            if (is_string($existing)) {
                if (!hash_equals($existing, $hash)) throw new DomainException('RankingRun ID already exists with different immutable content.');
                return LifecycleJsonCodec::rankingRun($json);
            }
            error_log('PPAM_RANK_STORE: insert start');
            $this->pdo->prepare('INSERT INTO ppam_persisted_ranking_runs(run_id,ranking_profile_id,ranking_profile_version,payload_json,content_hash) VALUES(?,?,?,?,?)')
                ->execute([$runId, $rankingProfileId, $rankingProfileVersion, $json, $hash]);
            error_log('PPAM_RANK_STORE: insert done');
            return $result;
        });
    }

    public function loadRankingRun(string $runId): RankingRunResult
    {
        $q = $this->pdo->prepare('SELECT payload_json,content_hash FROM ppam_persisted_ranking_runs WHERE run_id=?');
        $q->execute([$runId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['payload_json'] ?? null)
            || !hash_equals((string) ($row['content_hash'] ?? ''), hash('sha256', (string) $row['payload_json']))) {
            throw new DomainException('RankingRun not found or its immutable content hash is invalid.');
        }
        return LifecycleJsonCodec::rankingRun((string) $row['payload_json']);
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
            $session->roleAssignment, $session->authorityGrants, $session->priorSessionId, [], $session->rankingRunId,
        );
    }

    private function insertSession(NegotiationSession $session): void
    {
        $context = $this->contextOnly($session);
        $json = LifecycleJsonCodec::encode($context);
        $hash = $context->contextSnapshotHash();
        $this->pdo->prepare('INSERT INTO ppam_negotiation_sessions(session_id,matching_run_id,context_json,context_hash) VALUES(?,?,?,?)')
            ->execute([$session->sessionId, $session->matchingRunId, $json, $hash]);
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

    private function assertStoredIdentityAndInputs(RoleAssignment $role, RequirementProfile $requirements, MatchingResult $matching): void
    {
        error_log('PPAM_SESSION_PERSIST: role verification start');
        $roleQuery = $this->pdo->prepare('SELECT content_hash FROM ppam_role_assignments WHERE role_assignment_id=?');
        $roleQuery->execute([$role->roleAssignmentId]);
        $roleHash = $roleQuery->fetchColumn();
        if (!is_string($roleHash) || !hash_equals($roleHash, hash('sha256', LifecycleJsonCodec::encode($role)))) {
            throw new DomainException('Negotiation role assignment must be loaded from the PPAM-owned store.');
        }

        error_log('PPAM_SESSION_PERSIST: role verified');
        // Verify the immutable bytes first, then compare normalized domain values.
        // Older PPAM versions preserved caller order in SET arrays; the current
        // canonical codec sorts those arrays. Re-hashing the decoded object alone
        // would incorrectly reject a valid pre-upgrade row.
        $requirementQuery = $this->pdo->prepare('SELECT payload_json,content_hash FROM ppam_requirement_profiles WHERE profile_id=? AND version=?');
        $requirementQuery->execute([$requirements->profileId, $requirements->version]);
        $requirementRow = $requirementQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($requirementRow)
            || !is_string($requirementRow['payload_json'] ?? null)
            || !is_string($requirementRow['content_hash'] ?? null)
            || !hash_equals((string) $requirementRow['content_hash'], hash('sha256', (string) $requirementRow['payload_json']))) {
            throw new DomainException('Negotiation requirements must be loaded from the PPAM-owned store.');
        }
        error_log('PPAM_SESSION_PERSIST: requirement row verified');
        $storedRequirements = LifecycleJsonCodec::requirementProfile((string) $requirementRow['payload_json']);
        if (!hash_equals(
            hash('sha256', LifecycleJsonCodec::encode($storedRequirements)),
            hash('sha256', LifecycleJsonCodec::encode($requirements)),
        )) {
            throw new DomainException('Negotiation requirements must match the immutable PPAM-owned snapshot.');
        }

        error_log('PPAM_SESSION_PERSIST: requirements verified');
        $matchingQuery = $this->pdo->prepare('SELECT content_hash FROM ppam_matching_runs WHERE run_id=?');
        $matchingQuery->execute([$matching->runId]);
        $matchingHash = $matchingQuery->fetchColumn();
        if (!is_string($matchingHash) || !hash_equals($matchingHash, hash('sha256', LifecycleJsonCodec::encode($matching)))) {
            throw new DomainException('Negotiation MatchingRun must be loaded from the PPAM-owned store.');
        }

        error_log('PPAM_SESSION_PERSIST: matching verified');
        $profileRefs = $matching->inputRefs['profileSnapshots'] ?? null;
        if (!is_array($profileRefs)) throw new DomainException('MatchingRun profile snapshot references are missing.');
        error_log('PPAM_SESSION_PERSIST: profile refs=' . count($profileRefs));
        foreach ($profileRefs as $ref) {
            if (!is_array($ref) || !is_string($ref['id'] ?? null) || !is_int($ref['version'] ?? null)) {
                throw new DomainException('MatchingRun profile snapshot reference is malformed.');
            }
            $profileQuery = $this->pdo->prepare('SELECT 1 FROM ppam_profile_snapshots WHERE profile_id=? AND version=?');
            $profileQuery->execute([$ref['id'], $ref['version']]);
            if ($profileQuery->fetchColumn() === false) throw new DomainException('MatchingRun references a profile snapshot not stored in PPAM.');
            error_log('PPAM_SESSION_PERSIST: profile ref verified');
        }
    }

    public function startAndPersistSession(
        NegotiationEngine $engine,
        string $sessionId,
        string $projectPrincipalId,
        RoleAssignment $role,
        RequirementProfile $requirements,
        MatchingResult $matching,
        array $authorityGrants = [],
        ?string $rankingRunId = null,
    ): NegotiationSession {
        return $this->transaction(function () use ($engine, $sessionId, $projectPrincipalId, $role, $requirements, $matching, $authorityGrants, $rankingRunId): NegotiationSession {
            $this->assertStoredIdentityAndInputs($role, $requirements, $matching);
            $session = $engine->startSession($sessionId, $projectPrincipalId, $role, $requirements, $matching, $authorityGrants, null, $rankingRunId);
            $this->insertSession($session);
            return $session;
        });
    }

    /** Atomically persist a new session and its application-level idempotency response. */
    public function startAndPersistSessionAndThen(
        NegotiationEngine $engine,
        string $sessionId,
        string $projectPrincipalId,
        RoleAssignment $role,
        RequirementProfile $requirements,
        MatchingResult $matching,
        callable $beforePersist,
        callable $afterPersist,
        array $authorityGrants = [],
        ?string $rankingRunId = null,
    ): mixed {
        return $this->transaction(function () use (
            $engine, $sessionId, $projectPrincipalId, $role, $requirements, $matching,
            $beforePersist, $afterPersist, $authorityGrants, $rankingRunId,
        ): mixed {
            error_log('PPAM_SESSION_PERSIST: transaction callback entered');
            $replay = $beforePersist();
            if ($replay !== null) return $replay;
            error_log('PPAM_SESSION_PERSIST: replay miss');
            $this->assertStoredIdentityAndInputs($role, $requirements, $matching);
            error_log('PPAM_SESSION_PERSIST: stored inputs verified');
            $session = $engine->startSession($sessionId, $projectPrincipalId, $role, $requirements, $matching, $authorityGrants, null, $rankingRunId);
            error_log('PPAM_SESSION_PERSIST: domain session created');
            $this->insertSession($session);
            error_log('PPAM_SESSION_PERSIST: session inserted');
            $response = $afterPersist($session);
            error_log('PPAM_SESSION_PERSIST: idempotency response persisted');
            return $response;
        });
    }

    public function appendNegotiationSession(NegotiationSession $session, int $expectedRevision): NegotiationSession
    {
        return $this->transaction(fn(): NegotiationSession =>
            $this->appendNegotiationSessionInTransaction($session, $expectedRevision)
        );
    }

    /**
     * Persist the command event and its application-level idempotency response
     * in one SQLite transaction on the shared application connection.
     */
    public function appendNegotiationSessionAndThen(
        NegotiationSession $session,
        int $expectedRevision,
        callable $beforePersist,
        callable $afterPersist,
    ): mixed {
        return $this->transaction(function () use ($session, $expectedRevision, $beforePersist, $afterPersist): mixed {
            // Recheck the application idempotency record after obtaining the
            // SQLite write lock; an earlier optimistic lookup may have raced.
            $replay = $beforePersist();
            if ($replay !== null) return $replay;
            $persisted = $this->appendNegotiationSessionInTransaction($session, $expectedRevision);
            return $afterPersist($persisted);
        });
    }

    private function appendNegotiationSessionInTransaction(
        NegotiationSession $session,
        int $expectedRevision,
    ): NegotiationSession {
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
        $this->transaction(fn() => $this->saveDraftInTransaction($draft));
    }

    /**
     * Persist a draft and its idempotency response atomically.
     * The callback must use the same PDO connection as this repository.
     */
    public function saveDraftAndThen(AgreementDraftResult $draft, callable $afterSave): mixed
    {
        return $this->transaction(function () use ($draft, $afterSave): mixed {
            $this->saveDraftInTransaction($draft);
            return $afterSave();
        });
    }

    private function saveDraftInTransaction(AgreementDraftResult $draft): void
    {
        $payload = $draft->jsonSerialize();
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $q = $this->pdo->prepare('SELECT content_hash FROM ppam_agreement_drafts WHERE draft_id=? AND draft_version=?');
        $q->execute([$draft->draftId, $draft->draftVersion]);
        $existing = $q->fetchColumn();
        if (is_string($existing)) {
            if (!hash_equals($existing, $draft->contentHash)) throw new DomainException('Draft revision already exists with different immutable content.');
            return;
        }
        $this->pdo->prepare('INSERT INTO ppam_agreement_drafts(draft_id,draft_version,session_id,content_hash,payload_json) VALUES(?,?,?,?,?)')
            ->execute([$draft->draftId, $draft->draftVersion, $draft->sessionId, $draft->contentHash, $json]);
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

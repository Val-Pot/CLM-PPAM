<?php
declare(strict_types=1);

namespace PPAM;

use PDO;
use PDOException;
use Throwable;

/**
 * Durable PPAM-owned disclosure grant history.
 *
 * Grant revisions and revocation events are append-only. The repository is
 * intentionally independent of CLM and exposes only domain snapshots.
 */
final class SqliteDisclosureGrantRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new DomainException('Disclosure repository requires the PPAM SQLite adapter.');
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ppam_disclosure_grant_revisions (
    grant_id TEXT NOT NULL,
    revision INTEGER NOT NULL CHECK (revision > 0),
    participant_id TEXT NOT NULL,
    project_id TEXT NOT NULL,
    role_assignment_id TEXT NULL,
    property_ids_json TEXT NOT NULL,
    purposes_json TEXT NOT NULL,
    valid_from TEXT NOT NULL,
    valid_until TEXT NULL,
    grantor TEXT NOT NULL,
    recorded_at TEXT NOT NULL,
    PRIMARY KEY (grant_id, revision)
)
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ppam_disclosure_revocations (
    grant_id TEXT NOT NULL,
    grant_revision INTEGER NOT NULL,
    revoked_at TEXT NOT NULL,
    revoked_by TEXT NOT NULL,
    PRIMARY KEY (grant_id, grant_revision),
    FOREIGN KEY (grant_id, grant_revision)
        REFERENCES ppam_disclosure_grant_revisions(grant_id, revision)
)
SQL);
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_ppam_disclosure_scope ON ppam_disclosure_grant_revisions(participant_id, project_id, grant_id, revision)');
        $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_disclosure_grant_no_update
BEFORE UPDATE ON ppam_disclosure_grant_revisions
BEGIN SELECT RAISE(ABORT, 'disclosure grant revisions are immutable'); END
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_disclosure_grant_no_delete
BEFORE DELETE ON ppam_disclosure_grant_revisions
BEGIN SELECT RAISE(ABORT, 'disclosure grant revisions are immutable'); END
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_disclosure_revocation_no_update
BEFORE UPDATE ON ppam_disclosure_revocations
BEGIN SELECT RAISE(ABORT, 'disclosure revocations are immutable'); END
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_disclosure_revocation_no_delete
BEFORE DELETE ON ppam_disclosure_revocations
BEGIN SELECT RAISE(ABORT, 'disclosure revocations are immutable'); END
SQL);
    }

    public function appendRevision(DisclosureGrant $grant, string $recordedAt): void
    {
        self::assertInstant($recordedAt, 'recordedAt');
        $this->beginImmediate();
        try {
            $query = $this->pdo->prepare('SELECT COALESCE(MAX(revision), 0) FROM ppam_disclosure_grant_revisions WHERE grant_id = :id');
            $query->execute([':id' => $grant->grantId]);
            $expected = (int) $query->fetchColumn() + 1;
            if ($grant->revision !== $expected) {
                throw new DomainException('Disclosure grant revision must be the next immutable revision.');
            }
            $insert = $this->pdo->prepare(<<<'SQL'
INSERT INTO ppam_disclosure_grant_revisions
(grant_id, revision, participant_id, project_id, role_assignment_id,
 property_ids_json, purposes_json, valid_from, valid_until, grantor, recorded_at)
VALUES
(:grant_id, :revision, :participant_id, :project_id, :role_assignment_id,
 :property_ids_json, :purposes_json, :valid_from, :valid_until, :grantor, :recorded_at)
SQL);
            $insert->execute([
                ':grant_id' => $grant->grantId,
                ':revision' => $grant->revision,
                ':participant_id' => $grant->participantId,
                ':project_id' => $grant->projectId,
                ':role_assignment_id' => $grant->roleAssignmentId,
                ':property_ids_json' => json_encode($grant->propertyIds, JSON_THROW_ON_ERROR),
                ':purposes_json' => json_encode(array_map(static fn(DisclosurePurpose $p): string => $p->value, $grant->purposes), JSON_THROW_ON_ERROR),
                ':valid_from' => $grant->validFrom,
                ':valid_until' => $grant->validUntil,
                ':grantor' => $grant->grantor,
                ':recorded_at' => $recordedAt,
            ]);
            $this->commit();
        } catch (Throwable $e) {
            $this->rollback();
            if ($e instanceof PDOException) {
                throw new DomainException('Disclosure grant revision conflicts with existing history.');
            }
            throw $e;
        }
    }

    public function revoke(string $grantId, int $revision, string $revokedAt, string $revokedBy): void
    {
        if (trim($grantId) === '' || $revision < 1 || trim($revokedBy) === '') {
            throw new DomainException('Invalid disclosure revocation identity.');
        }
        self::assertInstant($revokedAt, 'revokedAt');
        $this->beginImmediate();
        try {
            $query = $this->pdo->prepare('SELECT valid_from FROM ppam_disclosure_grant_revisions WHERE grant_id = :id AND revision = :revision');
            $query->execute([':id' => $grantId, ':revision' => $revision]);
            $validFrom = $query->fetchColumn();
            if (!is_string($validFrom)) {
                throw new DomainException('Disclosure grant revision was not found.');
            }
            if (new \DateTimeImmutable($revokedAt) < new \DateTimeImmutable($validFrom)) {
                throw new DomainException('Disclosure grant cannot be revoked before it becomes valid.');
            }
            $latest = $this->pdo->prepare('SELECT MAX(revision) FROM ppam_disclosure_grant_revisions WHERE grant_id = :id');
            $latest->execute([':id' => $grantId]);
            if ((int) $latest->fetchColumn() !== $revision) {
                throw new DomainException('Only the current disclosure grant revision can be revoked.');
            }
            $insert = $this->pdo->prepare('INSERT INTO ppam_disclosure_revocations(grant_id, grant_revision, revoked_at, revoked_by) VALUES (:id, :revision, :at, :by)');
            $insert->execute([':id' => $grantId, ':revision' => $revision, ':at' => $revokedAt, ':by' => $revokedBy]);
            $this->commit();
        } catch (Throwable $e) {
            $this->rollback();
            if ($e instanceof PDOException) {
                throw new DomainException('Disclosure grant revision has already been revoked.');
            }
            throw $e;
        }
    }

    public function snapshotFor(RoleAssignment $role): DisclosureSnapshot
    {
        $query = $this->pdo->prepare(<<<'SQL'
SELECT g.*, r.revoked_at
FROM ppam_disclosure_grant_revisions g
LEFT JOIN ppam_disclosure_revocations r
  ON r.grant_id = g.grant_id AND r.grant_revision = g.revision
WHERE g.participant_id = :participant_id
  AND g.project_id = :project_id
  AND g.revision = (
      SELECT MAX(g2.revision) FROM ppam_disclosure_grant_revisions g2
      WHERE g2.grant_id = g.grant_id
  )
ORDER BY g.grant_id
SQL);
        $query->execute([
            ':participant_id' => $role->participantId,
            ':project_id' => $role->projectId,
        ]);
        $grants = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $propertyIds = json_decode((string) $row['property_ids_json'], true, 16, JSON_THROW_ON_ERROR);
            $purposeValues = json_decode((string) $row['purposes_json'], true, 16, JSON_THROW_ON_ERROR);
            $purposes = array_map(static fn(string $value): DisclosurePurpose => DisclosurePurpose::from($value), $purposeValues);
            $grants[] = new DisclosureGrant(
                (string) $row['grant_id'],
                (int) $row['revision'],
                (string) $row['participant_id'],
                (string) $row['project_id'],
                $row['role_assignment_id'] === null ? null : (string) $row['role_assignment_id'],
                $propertyIds,
                $purposes,
                (string) $row['valid_from'],
                $row['valid_until'] === null ? null : (string) $row['valid_until'],
                (string) $row['grantor'],
                $row['revoked_at'] === null ? null : (string) $row['revoked_at'],
            );
        }
        $query->closeCursor();
        error_log('PPAM_GUARD_TRACE: disclosure rows loaded=' . count($grants));
        $grantProjection = array_map(static fn(DisclosureGrant $grant): array => [
            'grantId' => $grant->grantId,
            'revision' => $grant->revision,
            'participantId' => $grant->participantId,
            'projectId' => $grant->projectId,
            'roleAssignmentId' => $grant->roleAssignmentId,
            'propertyIds' => $grant->propertyIds,
            'purposes' => array_map(static fn(DisclosurePurpose $purpose): string => $purpose->value, $grant->purposes),
            'validFrom' => $grant->validFrom,
            'validUntil' => $grant->validUntil,
            'grantor' => $grant->grantor,
            'revokedAt' => $grant->revokedAt,
        ], $grants);
        $snapshotPayload = json_encode([
            'participantId' => $role->participantId,
            'projectId' => $role->projectId,
            'roleAssignmentId' => $role->roleAssignmentId,
            'grants' => $grantProjection,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $snapshotId = 'disclosure-' . substr(hash('sha256', $snapshotPayload), 0, 32);
        return new DisclosureSnapshot($snapshotId, $grants);
    }

    private function beginImmediate(): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
    }

    private function commit(): void
    {
        $this->pdo->exec('COMMIT');
    }

    private function rollback(): void
    {
        try { $this->pdo->exec('ROLLBACK'); } catch (Throwable) {}
    }

    private static function assertInstant(string $value, string $field): void
    {
        try { new \DateTimeImmutable($value); }
        catch (Throwable) { throw new DomainException("Invalid {$field} timestamp."); }
    }
}

/**
 * Authoritative server-side disclosure resolution for a trusted PPAM role.
 * The caller supplies profile snapshots from PPAM-owned storage, never from
 * MCP arguments. Only the resulting authorized projection is passed onward.
 */
final class DisclosureResolver
{
    public function __construct(private readonly SqliteDisclosureGrantRepository $repository) {}

    /** @param list<ProfileSnapshot> $profiles @param list<string> $requestedPropertyIds */
    public function resolve(
        RoleAssignment $role,
        array $profiles,
        array $requestedPropertyIds,
        string $evaluationInstant,
        string $runCreatedAt,
    ): array {
        if (!array_is_list($profiles) || !array_is_list($requestedPropertyIds)) {
            throw new DomainException('Disclosure resolution inputs must be lists.');
        }
        foreach ($requestedPropertyIds as $propertyId) {
            if (!is_string($propertyId) || trim($propertyId) === '') {
                throw new DomainException('Requested disclosure property IDs must be non-empty strings.');
            }
        }
        $snapshot = $this->repository->snapshotFor($role);
        $projection = (new DisclosureProjector())->project(
            $role, $profiles, $snapshot, $requestedPropertyIds, $evaluationInstant, $runCreatedAt
        );
        return ['disclosureSnapshot' => $snapshot, 'projection' => $projection];
    }
}


/**
 * Revalidates the exact disclosure revisions consumed by a MatchingRun before
 * allowing those values to enter a new negotiation session.
 *
 * MatchingRun snapshots remain historically reproducible, but they are not
 * standing consent for future negotiation. A current grant revision must
 * still exist, remain unrevoked and explicitly authorize NEGOTIATION.
 */
final class SqliteNegotiationDisclosureGuard implements NegotiationDisclosureGuard
{
    public function __construct(private readonly SqliteDisclosureGrantRepository $repository) {}

    public function assertCanStart(
        MatchingResult $matchingResult,
        RoleAssignment $roleAssignment,
        RequirementProfile $requirements,
        \DateTimeImmutable $at,
    ): void {
        $refs = $matchingResult->inputRefs['disclosureGrantRevisions'] ?? null;
        if (!is_array($refs) || !array_is_list($refs)) {
            throw new DomainException('Negotiation requires pinned disclosure grant revisions from the MatchingRun.');
        }

        error_log('PPAM_GUARD_TRACE: snapshot start');
        $snapshot = $this->repository->snapshotFor($roleAssignment);
        error_log('PPAM_GUARD_TRACE: snapshot done');
        $current = [];
        foreach ($snapshot->grants as $grant) $current[$grant->grantId . ':' . $grant->revision] = $grant;

        $pinned = [];
        foreach ($refs as $ref) {
            if (!is_array($ref) || !is_string($ref['id'] ?? null) || !is_int($ref['revision'] ?? null)) {
                throw new DomainException('MatchingRun disclosure grant references are malformed.');
            }
            $key = $ref['id'] . ':' . $ref['revision'];
            if (isset($pinned[$key])) throw new DomainException('MatchingRun contains duplicate disclosure grant references.');
            $grant = $current[$key] ?? null;
            if (!$grant instanceof DisclosureGrant) {
                throw new DomainException('Negotiation denied because a MatchingRun disclosure grant revision is no longer current.');
            }
            $pinned[$key] = $grant;
        }

        $requiredProperties = [];
        foreach ($matchingResult->properties as $result) {
            if (!$result instanceof PropertyMatchResult) throw new DomainException('MatchingRun property snapshot is invalid.');
            if (is_string($result->provenance['assignmentId'] ?? null)) {
                // PHP casts numeric-string array keys such as "42" to int.
                // Retain the original string as the array value.
                $requiredProperties[$result->propertyId] = $result->propertyId;
            }
        }

        foreach (array_values($requiredProperties) as $propertyId) {
            $authorized = false;
            foreach ($snapshot->grants as $grant) {
                if ($grant->permitsPurpose(
                    $roleAssignment,
                    $propertyId,
                    DisclosurePurpose::NEGOTIATION,
                    $at->format(DATE_ATOM),
                    $at->format(DATE_ATOM),
                )) {
                    $authorized = true;
                    break;
                }
            }
            if (!$authorized) {
                throw new DomainException('Negotiation denied because current disclosure consent is missing, expired, revoked, or not scoped for this property and purpose.');
            }
        }

        if ($requiredProperties !== [] && $pinned === []) {
            throw new DomainException('Negotiation denied because the MatchingRun has no pinned disclosure grants.');
        }
    }
}

<?php
declare(strict_types=1);

namespace PPAM;

use PDO;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * PPAM-owned binding of a verified external identity to a PPAM actor.
 * Provisioning is an operator action; there is deliberately no HTTP write route.
 */
final readonly class PPAMActorMembership
{
    public function __construct(
        public string $actorId,
        public string $principalId,
        public string $projectId,
        public string $membershipRole,
    ) {}
}

final class SqliteIdentityRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new DomainException('PPAM identity repository requires SQLite.');
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ppam_identity_bindings (
    issuer TEXT NOT NULL, subject TEXT NOT NULL, actor_id TEXT NOT NULL,
    status TEXT NOT NULL CHECK(status IN ('ACTIVE','DISABLED')), created_at TEXT NOT NULL,
    PRIMARY KEY(issuer, subject)
);
CREATE UNIQUE INDEX IF NOT EXISTS ppam_identity_binding_actor_unique
ON ppam_identity_bindings(issuer, actor_id) WHERE status = 'ACTIVE';
CREATE TABLE IF NOT EXISTS ppam_identity_binding_current (
    issuer TEXT NOT NULL, subject TEXT NOT NULL, actor_id TEXT NOT NULL,
    binding_id TEXT NOT NULL, status TEXT NOT NULL CHECK(status IN ('ACTIVE','DISABLED')),
    created_at TEXT NOT NULL, PRIMARY KEY(issuer, subject)
);
CREATE UNIQUE INDEX IF NOT EXISTS ppam_identity_current_actor_unique
ON ppam_identity_binding_current(issuer, actor_id) WHERE status='ACTIVE';
CREATE TABLE IF NOT EXISTS ppam_identity_binding_events (
    event_id TEXT PRIMARY KEY, binding_id TEXT NOT NULL, issuer TEXT NOT NULL,
    subject TEXT NOT NULL, actor_id TEXT NOT NULL,
    event_type TEXT NOT NULL CHECK(event_type IN ('BOUND','REVOKED','REBOUND')),
    operator_id TEXT NOT NULL, reason TEXT NOT NULL, recorded_at TEXT NOT NULL,
    supersedes_binding_id TEXT
);
CREATE INDEX IF NOT EXISTS ppam_identity_binding_events_lookup
ON ppam_identity_binding_events(issuer, subject, recorded_at, event_id);
CREATE TRIGGER IF NOT EXISTS ppam_identity_binding_events_no_update
BEFORE UPDATE ON ppam_identity_binding_events
BEGIN SELECT RAISE(ABORT, 'identity binding events are immutable'); END;
CREATE TRIGGER IF NOT EXISTS ppam_identity_binding_events_no_delete
BEFORE DELETE ON ppam_identity_binding_events
BEGIN SELECT RAISE(ABORT, 'identity binding events are immutable'); END;
CREATE TABLE IF NOT EXISTS ppam_project_memberships (
    project_id TEXT NOT NULL, actor_id TEXT NOT NULL, principal_id TEXT NOT NULL,
    membership_role TEXT NOT NULL CHECK(membership_role IN ('PROJECT_PRINCIPAL','PARTICIPANT')),
    status TEXT NOT NULL CHECK(status IN ('ACTIVE','DISABLED')), created_at TEXT NOT NULL,
    PRIMARY KEY(project_id, actor_id, principal_id)
);
CREATE TABLE IF NOT EXISTS ppam_project_admin_current (
    project_id TEXT NOT NULL, actor_id TEXT NOT NULL, grant_id TEXT NOT NULL UNIQUE,
    status TEXT NOT NULL CHECK(status IN ('ACTIVE','DISABLED')), created_at TEXT NOT NULL,
    PRIMARY KEY(project_id,actor_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS ppam_project_admin_active_unique
ON ppam_project_admin_current(project_id,actor_id) WHERE status='ACTIVE';
CREATE TABLE IF NOT EXISTS ppam_project_admin_events (
    event_id TEXT PRIMARY KEY, grant_id TEXT NOT NULL, project_id TEXT NOT NULL,
    actor_id TEXT NOT NULL, event_type TEXT NOT NULL CHECK(event_type IN ('GRANTED','REVOKED')),
    operator_id TEXT NOT NULL, reason TEXT NOT NULL, recorded_at TEXT NOT NULL
);
CREATE TRIGGER IF NOT EXISTS ppam_project_admin_events_no_update
BEFORE UPDATE ON ppam_project_admin_events
BEGIN SELECT RAISE(ABORT, 'project admin events are immutable'); END;
CREATE TRIGGER IF NOT EXISTS ppam_project_admin_events_no_delete
BEFORE DELETE ON ppam_project_admin_events
BEGIN SELECT RAISE(ABORT, 'project admin events are immutable'); END;
CREATE INDEX IF NOT EXISTS ppam_project_membership_lookup
ON ppam_project_memberships(project_id, actor_id, status);
CREATE TRIGGER IF NOT EXISTS ppam_identity_bindings_no_update
BEFORE UPDATE ON ppam_identity_bindings
BEGIN SELECT RAISE(ABORT, 'legacy identity bindings are immutable'); END;
CREATE TRIGGER IF NOT EXISTS ppam_identity_bindings_no_delete
BEFORE DELETE ON ppam_identity_bindings
BEGIN SELECT RAISE(ABORT, 'legacy identity bindings are immutable'); END;
SQL);
        // One-time compatibility migration: existing immutable bindings become
        // the initial current projection and receive an auditable BOUND event.
        $rows = $pdo->query("SELECT issuer,subject,actor_id,status,created_at FROM ppam_identity_bindings")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $q=$pdo->prepare('SELECT 1 FROM ppam_identity_binding_current WHERE issuer=? AND subject=?');
            $q->execute([$row['issuer'],$row['subject']]);
            if ($q->fetchColumn()) continue;
            $status = $row['status'] === 'DISABLED' ? 'DISABLED' : 'ACTIVE';
            $id='binding-'.substr(hash('sha256',$row['issuer']."\0".$row['subject']."\0".$row['actor_id']),0,28);
            $pdo->prepare("INSERT INTO ppam_identity_binding_current VALUES(?,?,?,?,?,?)")
                ->execute([$row['issuer'],$row['subject'],$row['actor_id'],$id,$status,$row['created_at']]);
            $pdo->prepare("INSERT OR IGNORE INTO ppam_identity_binding_events VALUES(?,?,?,?,?,'BOUND','legacy-migration','Imported existing immutable binding',?,NULL)")
                ->execute(['event-'.$id,$id,$row['issuer'],$row['subject'],$row['actor_id'],$row['created_at']]);
            if ($status === 'DISABLED') {
                $pdo->prepare("INSERT OR IGNORE INTO ppam_identity_binding_events VALUES(?,?,?,?,?,'REVOKED','legacy-migration','Preserved disabled state from legacy binding',?,NULL)")
                    ->execute(['event-revoked-'.$id,$id,$row['issuer'],$row['subject'],$row['actor_id'],$row['created_at']]);
            }
        }
    }

    private function event(string $bindingId,string $issuer,string $subject,string $actorId,string $type,string $operatorId,string $reason,string $at,?string $supersedes=null): void
    {
        $id='identity-event-'.bin2hex(random_bytes(12));
        $this->pdo->prepare('INSERT INTO ppam_identity_binding_events(event_id,binding_id,issuer,subject,actor_id,event_type,operator_id,reason,recorded_at,supersedes_binding_id) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id,$bindingId,$issuer,$subject,$actorId,$type,$operatorId,$reason,$at,$supersedes]);
    }

    /** Initial operator provisioning. Existing identical active bindings are idempotent. */
    public function bind(string $issuer,string $subject,string $actorId,string $recordedAt): void
    {
        $this->bindByOperator($issuer,$subject,$actorId,$recordedAt,'system-provisioner','Initial operator provisioning');
    }

    public function bindByOperator(string $issuer,string $subject,string $actorId,string $recordedAt,string $operatorId,string $reason): void
    {
        if (trim($issuer)===''||trim($subject)===''||trim($actorId)===''||trim($operatorId)===''||trim($reason)==='') throw new DomainException('Invalid PPAM identity binding.');
        new DateTimeImmutable($recordedAt);
        $q=$this->pdo->prepare('SELECT actor_id,status FROM ppam_identity_binding_current WHERE issuer=? AND subject=?');
        $q->execute([$issuer,$subject]); $row=$q->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            if ($row['status']==='ACTIVE' && hash_equals((string)$row['actor_id'],$actorId)) return;
            throw new DomainException('IDENTITY_BINDING_REQUIRES_EXPLICIT_REBIND');
        }
        $bindingId='binding-'.bin2hex(random_bytes(12));
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("INSERT INTO ppam_identity_binding_current VALUES(?,?,?,?, 'ACTIVE',?)")->execute([$issuer,$subject,$actorId,$bindingId,$recordedAt]);
            $this->event($bindingId,$issuer,$subject,$actorId,'BOUND',$operatorId,$reason,$recordedAt);
            $this->pdo->commit();
        } catch (Throwable $e) { if($this->pdo->inTransaction())$this->pdo->rollBack(); throw $e; }
    }


    /**
     * Atomically create the external identity binding and its initial project
     * membership. A failed membership insert must not leave an authenticated
     * but unprovisioned actor behind.
     */
    public function bindProjectMembershipByOperator(
        string $issuer, string $subject, string $actorId, string $projectId,
        string $principalId, string $membershipRole, string $recordedAt,
        string $operatorId, string $reason,
    ): void {
        foreach ([$issuer, $subject, $actorId, $projectId, $principalId, $operatorId, $reason] as $value) {
            if (trim($value) === '') throw new DomainException('Invalid PPAM identity provisioning.');
        }
        if (!in_array($membershipRole, ['PROJECT_PRINCIPAL', 'PARTICIPANT'], true)) {
            throw new DomainException('Invalid PPAM project membership role.');
        }
        if ($actorId !== $principalId) {
            throw new DomainException('Direct-principal provisioning only; delegated authority requires a separate grant.');
        }
        new DateTimeImmutable($recordedAt);
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->prepare('SELECT actor_id,status FROM ppam_identity_binding_current WHERE issuer=? AND subject=?');
            $q->execute([$issuer, $subject]);
            $binding = $q->fetch(PDO::FETCH_ASSOC);
            if (is_array($binding)) {
                if ($binding['status'] !== 'ACTIVE' || !hash_equals((string)$binding['actor_id'], $actorId)) {
                    throw new DomainException('IDENTITY_BINDING_REQUIRES_EXPLICIT_REBIND');
                }
                $m = $this->pdo->prepare("SELECT 1 FROM ppam_project_memberships WHERE project_id=? AND actor_id=? AND principal_id=? AND membership_role=? AND status='ACTIVE'");
                $m->execute([$projectId, $actorId, $principalId, $membershipRole]);
                if ($m->fetchColumn()) {
                    $this->pdo->commit();
                    return;
                }
                throw new DomainException('IDENTITY_BINDING_ALREADY_EXISTS_WITHOUT_REQUESTED_MEMBERSHIP');
            }
            $existingMembership = $this->pdo->prepare('SELECT status,membership_role FROM ppam_project_memberships WHERE project_id=? AND actor_id=? AND principal_id=?');
            $existingMembership->execute([$projectId, $actorId, $principalId]);
            if ($existingMembership->fetch(PDO::FETCH_ASSOC)) {
                throw new DomainException('PPAM_PROJECT_MEMBERSHIP_ALREADY_EXISTS');
            }
            $bindingId = 'binding-' . bin2hex(random_bytes(12));
            $this->pdo->prepare("INSERT INTO ppam_identity_binding_current VALUES(?,?,?,?, 'ACTIVE',?)")
                ->execute([$issuer, $subject, $actorId, $bindingId, $recordedAt]);
            $this->event($bindingId, $issuer, $subject, $actorId, 'BOUND', $operatorId, $reason, $recordedAt);
            $this->pdo->prepare("INSERT INTO ppam_project_memberships(project_id,actor_id,principal_id,membership_role,status,created_at) VALUES(?,?,?,?, 'ACTIVE',?)")
                ->execute([$projectId, $actorId, $principalId, $membershipRole, $recordedAt]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function revokeBinding(string $issuer,string $subject,string $recordedAt,string $operatorId,string $reason): void
    {
        if(trim($issuer)===''||trim($subject)===''||trim($operatorId)===''||trim($reason)==='') throw new DomainException('Invalid identity revocation.');
        new DateTimeImmutable($recordedAt);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT actor_id,binding_id,status FROM ppam_identity_binding_current WHERE issuer=? AND subject=?');
            $q->execute([$issuer,$subject]); $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||$row['status']!=='ACTIVE') throw new DomainException('IDENTITY_BINDING_NOT_ACTIVE');
            $actorId=(string)$row['actor_id'];
            $this->event((string)$row['binding_id'],$issuer,$subject,$actorId,'REVOKED',$operatorId,$reason,$recordedAt);
            // Revoking the external identity also revokes every project-admin
            // grant for that actor. A later identity rebind must never restore
            // administrative privileges implicitly.
            $admins=$this->pdo->prepare("SELECT project_id,grant_id FROM ppam_project_admin_current WHERE actor_id=? AND status='ACTIVE'");
            $admins->execute([$actorId]);
            foreach($admins->fetchAll(PDO::FETCH_ASSOC) as $admin) {
                $this->adminEvent((string)$admin['grant_id'],(string)$admin['project_id'],$actorId,'REVOKED',$operatorId,
                    'Identity binding revoked: '.$reason,$recordedAt);
            }
            $this->pdo->prepare("UPDATE ppam_project_admin_current SET status='DISABLED' WHERE actor_id=? AND status='ACTIVE'")->execute([$actorId]);
            $this->pdo->prepare("UPDATE ppam_identity_binding_current SET status='DISABLED' WHERE issuer=? AND subject=?")->execute([$issuer,$subject]);
            $this->pdo->commit();
        } catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Rebinding always creates a new binding identity and requires explicit operator confirmation. */
    public function rebind(string $issuer,string $subject,string $newActorId,string $recordedAt,string $operatorId,string $reason,bool $confirmed): void
    {
        if(!$confirmed) throw new DomainException('IDENTITY_REBIND_CONFIRMATION_REQUIRED');
        if(trim($issuer)===''||trim($subject)===''||trim($newActorId)===''||trim($operatorId)===''||trim($reason)==='') throw new DomainException('Invalid identity rebind.');
        new DateTimeImmutable($recordedAt);
        $this->pdo->beginTransaction();
        try {
            $q=$this->pdo->prepare('SELECT actor_id,binding_id,status FROM ppam_identity_binding_current WHERE issuer=? AND subject=?');
            $q->execute([$issuer,$subject]); $old=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($old)||$old['status']!=='DISABLED') throw new DomainException('IDENTITY_BINDING_MUST_BE_REVOKED_BEFORE_REBIND');
            $newId='binding-'.bin2hex(random_bytes(12));
            $this->pdo->prepare("UPDATE ppam_identity_binding_current SET actor_id=?,binding_id=?,status='ACTIVE',created_at=? WHERE issuer=? AND subject=?")
                ->execute([$newActorId,$newId,$recordedAt,$issuer,$subject]);
            $this->event($newId,$issuer,$subject,$newActorId,'REBOUND',$operatorId,$reason,$recordedAt,(string)$old['binding_id']);
            $this->pdo->commit();
        } catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    public function grantMembership(string $projectId,string $actorId,string $principalId,string $membershipRole,string $recordedAt): void
    {
        if($projectId===''||$actorId===''||$principalId===''||!in_array($membershipRole,['PROJECT_PRINCIPAL','PARTICIPANT'],true)) throw new DomainException('Invalid PPAM project membership.');
        new DateTimeImmutable($recordedAt);
        $this->pdo->prepare("INSERT INTO ppam_project_memberships(project_id,actor_id,principal_id,membership_role,status,created_at) VALUES(?,?,?,?, 'ACTIVE',?)")->execute([$projectId,$actorId,$principalId,$membershipRole,$recordedAt]);
    }

    public function resolveMembership(string $issuer,string $subject,string $projectId): PPAMActorMembership
    {
        $q=$this->pdo->prepare("SELECT c.actor_id,m.principal_id,m.project_id,m.membership_role FROM ppam_identity_binding_current c JOIN ppam_project_memberships m ON m.actor_id=c.actor_id WHERE c.issuer=? AND c.subject=? AND c.status='ACTIVE' AND m.project_id=? AND m.status='ACTIVE' ORDER BY m.principal_id,m.membership_role");
        $q->execute([$issuer,$subject,$projectId]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1) throw new DomainException('PPAM_IDENTITY_NOT_MAPPED');
        $r=$rows[0];
        return new PPAMActorMembership((string)$r['actor_id'],(string)$r['principal_id'],(string)$r['project_id'],(string)$r['membership_role']);
    }

    public function grantProjectAdmin(string $issuer,string $subject,string $projectId,string $operatorId,string $reason,string $recordedAt): void
    {
        foreach ([$issuer,$subject,$projectId,$operatorId,$reason] as $value) if(trim($value)==='') throw new DomainException('Invalid PPAM administrator grant.');
        new DateTimeImmutable($recordedAt);
        $this->transactionalIdentity(function() use($issuer,$subject,$projectId,$operatorId,$reason,$recordedAt): void {
            $q=$this->pdo->prepare("SELECT actor_id,status FROM ppam_identity_binding_current WHERE issuer=? AND subject=?");
            $q->execute([$issuer,$subject]); $binding=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($binding)||$binding['status']!=='ACTIVE') throw new DomainException('PPAM_IDENTITY_NOT_MAPPED');
            $actorId=(string)$binding['actor_id'];
            $current=$this->pdo->prepare("SELECT status FROM ppam_project_admin_current WHERE project_id=? AND actor_id=?");
            $current->execute([$projectId,$actorId]); $existing=$current->fetchColumn();
            if($existing==='ACTIVE') throw new DomainException('PPAM_ADMIN_ALREADY_ACTIVE');
            $grantId='ppam-admin-'.bin2hex(random_bytes(12));
            if($existing==='DISABLED') {
                $this->pdo->prepare("UPDATE ppam_project_admin_current SET grant_id=?,status='ACTIVE',created_at=? WHERE project_id=? AND actor_id=? AND status='DISABLED'")
                    ->execute([$grantId,$recordedAt,$projectId,$actorId]);
            } else {
                $this->pdo->prepare("INSERT INTO ppam_project_admin_current(project_id,actor_id,grant_id,status,created_at) VALUES(?,?,?,'ACTIVE',?)")
                    ->execute([$projectId,$actorId,$grantId,$recordedAt]);
            }
            $this->adminEvent($grantId,$projectId,$actorId,'GRANTED',$operatorId,$reason,$recordedAt);
        });
    }

    public function revokeProjectAdmin(string $issuer,string $subject,string $projectId,string $operatorId,string $reason,string $recordedAt): void
    {
        foreach ([$issuer,$subject,$projectId,$operatorId,$reason] as $value) if(trim($value)==='') throw new DomainException('Invalid PPAM administrator revocation.');
        new DateTimeImmutable($recordedAt);
        $this->transactionalIdentity(function() use($issuer,$subject,$projectId,$operatorId,$reason,$recordedAt): void {
            $q=$this->pdo->prepare("SELECT actor_id,status,grant_id FROM ppam_project_admin_current WHERE project_id=? AND actor_id=(SELECT actor_id FROM ppam_identity_binding_current WHERE issuer=? AND subject=? AND status='ACTIVE')");
            $q->execute([$projectId,$issuer,$subject]); $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||$row['status']!=='ACTIVE') throw new DomainException('PPAM_ADMIN_NOT_ACTIVE');
            $this->adminEvent((string)$row['grant_id'],$projectId,(string)$row['actor_id'],'REVOKED',$operatorId,$reason,$recordedAt);
            $this->pdo->prepare("UPDATE ppam_project_admin_current SET status='DISABLED' WHERE project_id=? AND actor_id=? AND status='ACTIVE'")
                ->execute([$projectId,$row['actor_id']]);
        });
    }

    public function resolveProjectAdmin(string $issuer,string $subject,string $projectId): PPAMActorMembership
    {
        $q=$this->pdo->prepare("SELECT c.actor_id,a.project_id FROM ppam_identity_binding_current c JOIN ppam_project_admin_current a ON a.actor_id=c.actor_id WHERE c.issuer=? AND c.subject=? AND c.status='ACTIVE' AND a.project_id=? AND a.status='ACTIVE'");
        $q->execute([$issuer,$subject,$projectId]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1) throw new DomainException('FORBIDDEN');
        $row=$rows[0];
        return new PPAMActorMembership((string)$row['actor_id'],(string)$row['actor_id'],(string)$row['project_id'],'PPAM_ADMIN');
    }

    private function adminEvent(string $grantId,string $projectId,string $actorId,string $type,string $operatorId,string $reason,string $at): void
    {
        $this->pdo->prepare('INSERT INTO ppam_project_admin_events(event_id,grant_id,project_id,actor_id,event_type,operator_id,reason,recorded_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute(['ppam-admin-event-'.bin2hex(random_bytes(12)),$grantId,$projectId,$actorId,$type,$operatorId,$reason,$at]);
    }

    private int $identityTransactionDepth=0;
    private function transactionalIdentity(callable $operation): void
    {
        $nested=$this->identityTransactionDepth>0||$this->pdo->inTransaction();
        $savepoint='ppam_identity_admin_'.(++$this->identityTransactionDepth);
        $this->pdo->exec($nested?'SAVEPOINT '.$savepoint:'BEGIN IMMEDIATE');
        try {
            $operation();
            $this->pdo->exec($nested?'RELEASE SAVEPOINT '.$savepoint:'COMMIT');
        } catch(Throwable $error) {
            try {
                if($nested) { $this->pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint); $this->pdo->exec('RELEASE SAVEPOINT '.$savepoint); }
                else { $this->pdo->exec('ROLLBACK'); }
            } catch(Throwable) {}
            throw $error;
        } finally { $this->identityTransactionDepth=max(0,$this->identityTransactionDepth-1); }
    }
}

/**
 * Application boundary: accepts verified issuer/subject only from the
 * authenticated CLM service adapter, resolves all domain snapshots in PPAM,
 * and persists the real matching→negotiation→draft lifecycle.
 */
final class PPAMApplicationService
{
    private readonly NegotiationEngine $negotiation;

    public function __construct(
        private readonly PDO $pdo,
        private readonly SqliteLifecycleRepository $lifecycle,
        private readonly SqliteDisclosureGrantRepository $disclosures,
        private readonly SqliteIdentityRepository $identities,
    ) {
        $this->negotiation = new NegotiationEngine(
            new SystemNegotiationClock(),
            new SqliteNegotiationDisclosureGuard($disclosures),
        );
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS ppam_ranking_runs (
    run_id TEXT PRIMARY KEY,
    issuer TEXT NOT NULL,
    subject TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    input_hash TEXT NOT NULL,
    result_json TEXT NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE(issuer, subject, idempotency_key)
);
CREATE TABLE IF NOT EXISTS ppam_matching_batches (
    batch_id TEXT PRIMARY KEY,
    issuer TEXT NOT NULL,
    subject TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    input_hash TEXT NOT NULL,
    status TEXT NOT NULL CHECK(status IN ('PROCESSING','COMPLETE')),
    created_at TEXT NOT NULL,
    result_json TEXT,
    UNIQUE(issuer, subject, idempotency_key)
);
CREATE TABLE IF NOT EXISTS ppam_application_idempotency (
    issuer TEXT NOT NULL,
    subject TEXT NOT NULL,
    operation TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    input_hash TEXT NOT NULL,
    response_json TEXT NOT NULL,
    response_hash TEXT NOT NULL,
    created_at TEXT NOT NULL,
    PRIMARY KEY(issuer, subject, operation, idempotency_key)
);
SQL);
        // Upgrade legacy response receipts atomically: validate every stored
        // JSON object and its input hash, then seal the exact response bytes.
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $columns = $this->pdo->query('PRAGMA table_info(ppam_application_idempotency)')->fetchAll(PDO::FETCH_ASSOC);
            if (!in_array('response_hash', array_column($columns, 'name'), true)) {
                $this->pdo->exec('ALTER TABLE ppam_application_idempotency ADD COLUMN response_hash TEXT NOT NULL DEFAULT ""');
                $legacy = $this->pdo->query('SELECT issuer,subject,operation,idempotency_key,input_hash,response_json FROM ppam_application_idempotency')->fetchAll(PDO::FETCH_ASSOC);
                $seal = $this->pdo->prepare('UPDATE ppam_application_idempotency SET response_hash=? WHERE issuer=? AND subject=? AND operation=? AND idempotency_key=?');
                foreach ($legacy as $row) {
                    $response = json_decode((string) $row['response_json'], true, 128, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                    if (!is_array($response) || !preg_match('/^[a-f0-9]{64}$/D', (string) $row['input_hash'])) {
                        throw new DomainException('Legacy PPAM idempotency receipt is inconsistent.');
                    }
                    $seal->execute([
                        hash('sha256', (string) $row['response_json']),
                        $row['issuer'], $row['subject'], $row['operation'], $row['idempotency_key'],
                    ]);
                }
            }
            $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_application_idempotency_no_update
BEFORE UPDATE ON ppam_application_idempotency
BEGIN SELECT RAISE(ABORT, 'PPAM idempotency receipts are immutable'); END
SQL);
            $this->pdo->exec(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS ppam_application_idempotency_no_delete
BEFORE DELETE ON ppam_application_idempotency
BEGIN SELECT RAISE(ABORT, 'PPAM idempotency receipts are immutable'); END
SQL);
            $this->pdo->exec('COMMIT');
        } catch (Throwable $error) {
            $this->pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    private function idempotentReplay(string $issuer, string $subject, string $operation, string $key, array $payload): ?array
    {
        $q = $this->pdo->prepare('SELECT input_hash,response_json,response_hash FROM ppam_application_idempotency WHERE issuer=? AND subject=? AND operation=? AND idempotency_key=?');
        $q->execute([$issuer, $subject, $operation, $key]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        if (!hash_equals((string) $row['input_hash'], self::idempotencyPayloadHash($payload))) throw new DomainException('IDEMPOTENCY_CONFLICT');
        if (!is_string($row['response_json']) || !is_string($row['response_hash'])
            || !hash_equals($row['response_hash'], hash('sha256', $row['response_json']))) {
            throw new DomainException('IDEMPOTENCY_RESPONSE_INTEGRITY_FAILURE');
        }
        $response = json_decode((string) $row['response_json'], true, 128, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!is_array($response)) throw new RuntimeException('Persisted idempotency response is invalid.');
        return $response;
    }

    private function rememberIdempotentResponse(string $issuer, string $subject, string $operation, string $key, array $payload, array $response): array
    {
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM ranking boundary: payload-validated');
        $inputHash = self::idempotencyPayloadHash($payload);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM ranking boundary: input-hash-built');
        $json = json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $responseHash = hash('sha256', $json);
        $q = $this->pdo->prepare('INSERT OR IGNORE INTO ppam_application_idempotency(issuer,subject,operation,idempotency_key,input_hash,response_json,response_hash,created_at) VALUES(?,?,?,?,?,?,?,?)');
        $q->execute([$issuer, $subject, $operation, $key, $inputHash, $json, $responseHash, $this->now()]);
        $stored = $this->pdo->prepare('SELECT input_hash,response_json,response_hash FROM ppam_application_idempotency WHERE issuer=? AND subject=? AND operation=? AND idempotency_key=?');
        $stored->execute([$issuer, $subject, $operation, $key]);
        $row = $stored->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !hash_equals((string) $row['input_hash'], $inputHash)) throw new DomainException('IDEMPOTENCY_CONFLICT');
        if (!is_string($row['response_json']) || !is_string($row['response_hash'])
            || !hash_equals($row['response_hash'], hash('sha256', $row['response_json']))) {
            throw new DomainException('IDEMPOTENCY_RESPONSE_INTEGRITY_FAILURE');
        }
        $decoded = json_decode((string) $row['response_json'], true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new RuntimeException('Persisted idempotency response is invalid.');
        return $decoded;
    }

    private static function idempotencyPayloadHash(array $payload): string
    {
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (!is_array($value)) return $value;
            if (array_is_list($value)) return array_map($normalize, $value);
            ksort($value);
            foreach ($value as $key => $item) $value[$key] = $normalize($item);
            return $value;
        };
        return hash('sha256', json_encode(
            $normalize($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function assertEvaluationInstant(string $value): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1\d|2[0-3]):[0-5]\d)$/D', $value) !== 1) {
            throw new DomainException('INVALID_REQUEST');
        }
        try {
            new DateTimeImmutable($value);
            $dateErrors = DateTimeImmutable::getLastErrors();
        } catch (\Throwable) {
            throw new DomainException('INVALID_REQUEST');
        }
        if (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) {
            throw new DomainException('INVALID_REQUEST');
        }
    }

    private function profileSnapshotsFor(RoleAssignment $role): array
    {
        $q = $this->pdo->query('SELECT payload_json FROM ppam_profile_snapshots');
        $latest = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $profile = LifecycleJsonCodec::profileSnapshot((string) $json);
            $expectedContext = match ($profile->contextType) {
                ContextType::ROLE => $role->roleAssignmentId,
                ContextType::PROJECT => $role->projectId,
                ContextType::PARTICIPANT => $role->participantId,
            };
            if ($profile->participantId !== $role->participantId || $profile->contextId !== $expectedContext) continue;
            $key = $profile->contextType->value;
            if (!isset($latest[$key]) || $profile->version > $latest[$key]->version) $latest[$key] = $profile;
        }
        ksort($latest);
        return array_values($latest);
    }

    private function assertProjectPrincipal(string $issuer, string $subject, RoleAssignment $role): PPAMActorMembership
    {
        $membership = $this->identities->resolveMembership($issuer, $subject, $role->projectId);
        if ($membership->membershipRole !== 'PROJECT_PRINCIPAL'
            || $membership->actorId !== $membership->principalId
            || $membership->principalId === $role->participantId) {
            throw new DomainException('FORBIDDEN');
        }
        return $membership;
    }

    private function sessionMembership(string $issuer, string $subject, NegotiationSession $session): PPAMActorMembership
    {
        $membership = $this->identities->resolveMembership($issuer, $subject, $session->projectId);
        $isProjectPrincipal = $membership->membershipRole === 'PROJECT_PRINCIPAL'
            && $membership->principalId === $session->projectPrincipalId;
        $isCandidate = $membership->membershipRole === 'PARTICIPANT'
            && $membership->principalId === $session->candidatePrincipalId;
        if ((!$isProjectPrincipal && !$isCandidate) || $membership->actorId !== $membership->principalId) throw new DomainException('FORBIDDEN');
        return $membership;
    }

    public function createMatchingRun(string $issuer, string $subject, array $payload, string $idempotencyKey, ?string $batchCreatedAt = null): array
    {
        self::assertKeys($payload, ['roleAssignmentId', 'requirementProfileId', 'requirementProfileVersion', 'evaluationInstant']);
        $roleId = self::requiredString($payload, 'roleAssignmentId');
        $requirementId = self::requiredString($payload, 'requirementProfileId');
        $requirementVersion = self::requiredInt($payload, 'requirementProfileVersion');
        $evaluationInstant = self::requiredString($payload, 'evaluationInstant');
        self::assertEvaluationInstant($evaluationInstant);
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200) throw new DomainException('INVALID_REQUEST');

        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-role-load');
        $role = $this->lifecycle->loadRoleAssignment($roleId);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: after-role-load');
        $this->assertProjectPrincipal($issuer, $subject, $role);
        if ($replay = $this->idempotentReplay($issuer, $subject, 'matching.run', $idempotencyKey, $payload)) return $replay;

        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-requirement-load');
        $requirements = $this->lifecycle->loadRequirementProfile($requirementId, $requirementVersion);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: after-requirement-load');
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-profile-snapshots');
        $profiles = $this->profileSnapshotsFor($role);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: after-profile-snapshots');
        $createdAt = $batchCreatedAt ?? $this->now();
        $runId = 'matching-' . substr(hash('sha256', $issuer . "\0" . $subject . "\0" . $idempotencyKey), 0, 32);
        $propertyIds = array_map(
            static fn(RequirementProperty $property): string => $property->definition->propertyId,
            $requirements->properties,
        );
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-disclosure-resolve');
        $resolved = (new DisclosureResolver($this->disclosures))->resolve(
            $role, $profiles, $propertyIds, $evaluationInstant, $createdAt,
        );
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: after-disclosure-resolve');
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-engine-match');
        $matching = (new MatchingEngine())->match(new MatchingInput(
            $runId, $createdAt, $evaluationInstant, $requirements, $role,
            $resolved['projection'], $resolved['disclosureSnapshot'], [],
        ));


        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: after-engine-match');
        // Keep expensive, read-only resolution outside the SQLite write lock.
        // The final receipt check, immutable MatchingRun insert and response
        // receipt remain one transaction. A concurrent retry is resolved by
        // the second receipt check after acquiring the write transaction.
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-finalize-transaction');
        return $this->lifecycle->transactional(function () use (
            $issuer, $subject, $payload, $idempotencyKey, $roleId,
            $requirementId, $requirementVersion, $evaluationInstant, $runId, $matching,
        ): array {
            if ($replay = $this->idempotentReplay($issuer, $subject, 'matching.run', $idempotencyKey, $payload)) {
                return $replay;
            }

            try {
                $existing = $this->lifecycle->loadMatchingRun($runId);
                if ((new DateTimeImmutable($existing->evaluationInstant))->format('U.u')
                    !== (new DateTimeImmutable($evaluationInstant))->format('U.u')
                    || ($existing->inputRefs['roleAssignmentId'] ?? null) !== $roleId
                    || ($existing->inputRefs['requirementProfile']['id'] ?? null) !== $requirementId
                    || ($existing->inputRefs['requirementProfile']['version'] ?? null) !== $requirementVersion) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                return $this->rememberIdempotentResponse(
                    $issuer, $subject, 'matching.run', $idempotencyKey, $payload, $this->matchingSummary($existing),
                );
            } catch (DomainException $error) {
                if ($error->getMessage() !== 'MatchingRun not found.') throw $error;
            }

            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-save-run');
            $this->lifecycle->saveMatchingRun($matching);
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: after-save-run');
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: before-save-receipt');
            $receipt = $this->rememberIdempotentResponse(
                $issuer, $subject, 'matching.run', $idempotencyKey, $payload, $this->matchingSummary($matching),
            );
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM matching stage: after-save-receipt');
            return $receipt;
        });
    }

public function createMatchingBatch(string $issuer, string $subject, array $payload, string $idempotencyKey): array
    {
        // The repository owns transaction coordination so nested lifecycle
        // writes use savepoints even when PDO cannot observe SQL transaction state.
        return $this->lifecycle->transactional(fn(): array =>
            $this->createMatchingBatchWithinTransaction(
                $issuer, $subject, $payload, $idempotencyKey,
            )
        );
    }

    private function createMatchingBatchWithinTransaction(
        string $issuer, string $subject, array $payload, string $idempotencyKey,
    ): array {
        self::assertKeys($payload, [
            'roleAssignmentIds', 'requirementProfileId',
            'requirementProfileVersion', 'evaluationInstant',
        ]);
        $roleIds = $payload['roleAssignmentIds'] ?? null;
        if (!is_array($roleIds) || !array_is_list($roleIds) || $roleIds === []
            || count($roleIds) > 100 || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 160) {
            throw new DomainException('INVALID_REQUEST');
        }
        foreach ($roleIds as $roleId) if (!is_string($roleId) || trim($roleId) === '') throw new DomainException('INVALID_REQUEST');
        if (count(array_unique($roleIds)) !== count($roleIds)) throw new DomainException('INVALID_REQUEST');
        $requirementId = self::requiredString($payload, 'requirementProfileId');
        $requirementVersion = self::requiredInt($payload, 'requirementProfileVersion');
        $evaluationInstant = self::requiredString($payload, 'evaluationInstant');
        self::assertEvaluationInstant($evaluationInstant);

        // A MatchingBatch is a single project-scoped operation. Validate every
        // persisted role assignment before creating the PROCESSING marker so a
        // caller with memberships in multiple projects cannot create a batch
        // that succeeds initially but becomes unreplayable under the replay
        // scope invariant.
        $batchProjectId = null;
        foreach ($roleIds as $roleId) {
            $role = $this->lifecycle->loadRoleAssignment($roleId);
            if ($batchProjectId !== null && $batchProjectId !== $role->projectId) {
                throw new DomainException('RANKING_PROJECT_SCOPE_MISMATCH');
            }
            $batchProjectId = $role->projectId;
        }

        $inputHash = self::idempotencyPayloadHash($payload);
        $batchId = 'matching-batch-' . substr(hash('sha256', $issuer . "\0" . $subject . "\0" . $idempotencyKey), 0, 28);
        $lookup = $this->pdo->prepare(
            'SELECT input_hash, status, created_at, result_json FROM ppam_matching_batches WHERE issuer = :issuer AND subject = :subject AND idempotency_key = :key'
        );
        $lookup->execute(['issuer' => $issuer, 'subject' => $subject, 'key' => $idempotencyKey]);
        $existing = $lookup->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing) && !hash_equals((string) $existing['input_hash'], $inputHash)) {
            throw new DomainException('IDEMPOTENCY_CONFLICT');
        }
        if (is_array($existing) && $existing['status'] === 'COMPLETE') {
            $decoded = json_decode((string) $existing['result_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) throw new RuntimeException('Persisted matching batch is invalid.');
            $this->assertMatchingBatchProjectPrincipal($issuer, $subject, $decoded);
            return $this->normalizeMatchingBatchResponse($decoded);
        }

        $createdAt = is_array($existing)
            ? (string) $existing['created_at']
            : $this->now();
        if (!is_array($existing)) {
            $insertBatch = $this->pdo->prepare(
                "INSERT INTO ppam_matching_batches (batch_id, issuer, subject, idempotency_key, input_hash, status, created_at, result_json) VALUES (:batch_id, :issuer, :subject, :key, :input_hash, 'PROCESSING', :created_at, NULL)"
            );
            try {
                $insertBatch->execute([
                    'batch_id' => $batchId, 'issuer' => $issuer, 'subject' => $subject,
                    'key' => $idempotencyKey, 'input_hash' => $inputHash, 'created_at' => $createdAt,
                ]);
            } catch (\PDOException) {
                $lookup->execute(['issuer' => $issuer, 'subject' => $subject, 'key' => $idempotencyKey]);
                $existing = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!is_array($existing) || !hash_equals((string) $existing['input_hash'], $inputHash)) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                if ($existing['status'] === 'COMPLETE') {
                    $decoded = json_decode((string) $existing['result_json'], true, 64, JSON_THROW_ON_ERROR);
                    if (!is_array($decoded)) throw new RuntimeException('Persisted matching batch is invalid.');
                    $this->assertMatchingBatchProjectPrincipal($issuer, $subject, $decoded);
            return $this->normalizeMatchingBatchResponse($decoded);
                }
                $createdAt = (string) $existing['created_at'];
            }
        }

        $runs = [];
        foreach ($roleIds as $roleId) {
            $derivedKey = $idempotencyKey . ':' . substr(hash('sha256', $roleId), 0, 24);
            $run = $this->createMatchingRun($issuer, $subject, [
                'roleAssignmentId' => $roleId,
                'requirementProfileId' => $requirementId,
                'requirementProfileVersion' => $requirementVersion,
                'evaluationInstant' => $evaluationInstant,
            ], $derivedKey, $createdAt);
            $runs[] = $this->matchingBatchSummary($run);
        }
        $result = [
            'batchId' => $batchId,
            'createdAt' => $createdAt,
            'evaluationInstant' => $evaluationInstant,
            'requirementProfile' => ['id' => $requirementId, 'version' => $requirementVersion],
            'matchingRuns' => $runs,
        ];
        $complete = $this->pdo->prepare(
            "UPDATE ppam_matching_batches SET status = 'COMPLETE', result_json = :result WHERE batch_id = :batch_id AND input_hash = :input_hash"
        );
        $complete->execute([
            'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'batch_id' => $batchId,
            'input_hash' => $inputHash,
        ]);
        return $result;
    }

    /**
     * Batch responses carry stable identifiers and decision summaries only.
     * Full property-level evidence remains available through getMatchingRun().
     */
    private function matchingBatchSummary(array $summary): array
    {
        unset($summary['properties']);
        return $summary;
    }

    private function normalizeMatchingBatchResponse(array $result): array
    {
        if (isset($result['matchingRuns']) && is_array($result['matchingRuns'])) {
            $result['matchingRuns'] = array_map(
                fn(mixed $run): mixed => is_array($run) ? $this->matchingBatchSummary($run) : $run,
                $result['matchingRuns'],
            );
        }
        return $result;
    }

    private function assertMatchingBatchProjectPrincipal(string $issuer, string $subject, array $result): void
    {
        $runs = $result['matchingRuns'] ?? null;
        if (!is_array($runs) || !array_is_list($runs) || $runs === []) {
            throw new RuntimeException('Persisted matching batch is invalid.');
        }
        $projectId = null;
        foreach ($runs as $summary) {
            if (!is_array($summary) || !is_string($summary['runId'] ?? null)) {
                throw new RuntimeException('Persisted matching batch is invalid.');
            }
            $matching = $this->lifecycle->loadMatchingRun($summary['runId']);
            $roleId = $matching->inputRefs['roleAssignmentId'] ?? '';
            if (!is_string($roleId) || $roleId === '') throw new DomainException('INVALID_REQUEST');
            $role = $this->lifecycle->loadRoleAssignment($roleId);
            if ($projectId !== null && $projectId !== $role->projectId) {
                throw new DomainException('RANKING_PROJECT_SCOPE_MISMATCH');
            }
            $projectId = $role->projectId;
            $this->assertProjectPrincipal($issuer, $subject, $role);
        }
    }

    private function matchingSummary(MatchingResult $matching): array
    {
        return [
            'runId' => $matching->runId,
            'createdAt' => $matching->createdAt,
            'evaluationInstant' => $matching->evaluationInstant,
            'inputSnapshotHash' => $matching->inputSnapshotHash,
            'eligibility' => $matching->eligibility->value,
            'agreementReadiness' => $matching->agreementReadiness->value,
            'participantId' => $matching->inputRefs['participantId'] ?? null,
            'roleAssignmentId' => $matching->inputRefs['roleAssignmentId'] ?? null,
            'requirementProfile' => $matching->inputRefs['requirementProfile'] ?? null,
            'properties' => $matching->properties,
        ];
    }

    private function assertRankingRunProjectPrincipal(string $issuer, string $subject, RankingRunResult $ranking): void
    {
        $projectId = null;
        foreach ($ranking->candidates as $candidate) {
            $matching = $this->lifecycle->loadMatchingRun($candidate->matchingRunId);
            $roleId = $matching->inputRefs['roleAssignmentId'] ?? '';
            if (!is_string($roleId) || $roleId === '') throw new DomainException('INVALID_REQUEST');
            $role = $this->lifecycle->loadRoleAssignment($roleId);
            if ($projectId !== null && $projectId !== $role->projectId) {
                throw new DomainException('RANKING_PROJECT_SCOPE_MISMATCH');
            }
            $projectId = $role->projectId;
        }
        if ($projectId === null) throw new DomainException('NOT_FOUND');
        $membership = $this->identities->resolveMembership($issuer, $subject, $projectId);
        if ($membership->membershipRole !== 'PROJECT_PRINCIPAL'
            || $membership->actorId !== $membership->principalId) {
            throw new DomainException('FORBIDDEN');
        }
    }

    private const MAX_RANKING_RESPONSE_BYTES = 4_194_304;

    /**
     * Check the complete successful HTTP envelope before a ranking transaction
     * commits. Direct application callers use the maximum legal request-id
     * length so the check remains conservative outside the HTTP entry point.
     */
    private static function assertRankingResponseFits(array $result, string $requestId): void
    {
        $effectiveRequestId = $requestId !== '' ? $requestId : str_repeat('x', 128);
        $encoded = json_encode([
            'schema_version' => '1',
            'request_id' => $effectiveRequestId,
            'ok' => true,
            'data' => $result,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($encoded) > self::MAX_RANKING_RESPONSE_BYTES) {
            throw new DomainException('RESPONSE_TOO_LARGE');
        }
    }

    public function rankMatchingRuns(
        string $issuer,
        string $subject,
        array $payload,
        string $idempotencyKey,
        string $requestId = '',
    ): array
    {
        self::assertKeys($payload, ['matchingRunIds', 'rankingProfile']);
        $runIds = $payload['matchingRunIds'] ?? null;
        $profileData = $payload['rankingProfile'] ?? null;
        if (!is_array($runIds) || !array_is_list($runIds) || $runIds === [] || count($runIds) > 100
            || count(array_unique($runIds)) !== count($runIds)
            || !is_array($profileData) || array_is_list($profileData)
            || trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200) {
            throw new DomainException('INVALID_REQUEST');
        }

        // Resolve an existing idempotency key before loading candidate snapshots
        // or invoking the ranking engine. A retry must be a read-only replay;
        // a conflicting reuse must fail without repeating domain computation.
        $inputHash = self::idempotencyPayloadHash($payload);
        $lookup = $this->pdo->prepare(
            'SELECT run_id, input_hash, result_json FROM ppam_ranking_runs WHERE issuer = :issuer AND subject = :subject AND idempotency_key = :key'
        );
        $lookup->execute(['issuer' => $issuer, 'subject' => $subject, 'key' => $idempotencyKey]);
        $existing = $lookup->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if (!hash_equals((string) $existing['input_hash'], $inputHash)) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            $decoded = json_decode((string) $existing['result_json'], true, 64, JSON_THROW_ON_ERROR);
            $persistedRunId = $existing['run_id'] ?? null;
            if (!is_array($decoded) || !is_string($persistedRunId) || ($decoded['runId'] ?? null) !== $persistedRunId) {
                throw new RuntimeException('Persisted ranking idempotency record is invalid.');
            }
            $persistedRanking = $this->lifecycle->loadRankingRun($persistedRunId);
            // Idempotency is not an authorization grant. Re-check current
            // project-principal membership before returning a replayed result.
            $this->assertRankingRunProjectPrincipal($issuer, $subject, $persistedRanking);
            $replayedResult = $persistedRanking->jsonSerialize();
            self::assertRankingResponseFits($replayedResult, $requestId);
            return $replayedResult;
        }
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM ranking boundary: idempotency-lookup-complete');
        self::assertKeys($profileData, [
            'profileId', 'version', 'requirementProfileId',
            'requirementProfileVersion', 'minimumCoverageBasisPoints', 'rules',
        ]);
        $rulesData = $profileData['rules'] ?? null;
        if (!is_array($rulesData) || !array_is_list($rulesData) || $rulesData === [] || count($rulesData) > 100) {
            throw new DomainException('INVALID_REQUEST');
        }
        $rules = [];
        foreach ($rulesData as $rule) {
            if (!is_array($rule) || array_is_list($rule)) throw new DomainException('INVALID_REQUEST');
            self::assertKeys($rule, [
                'propertyId', 'weight', 'matchScoreBasisPoints', 'mismatchScoreBasisPoints',
                'missingTreatment', 'missingScoreBasisPoints',
            ]);
            $treatment = MissingScoreTreatment::tryFrom(self::requiredString($rule, 'missingTreatment'));
            if ($treatment === null) throw new DomainException('INVALID_REQUEST');
            $missingScore = $rule['missingScoreBasisPoints'] ?? null;
            if ($missingScore !== null && !is_int($missingScore)) throw new DomainException('INVALID_REQUEST');
            $rules[] = new PropertyScoreRule(
                self::requiredString($rule, 'propertyId'),
                self::requiredInt($rule, 'weight'),
                self::requiredInt($rule, 'matchScoreBasisPoints'),
                self::requiredInt($rule, 'mismatchScoreBasisPoints'),
                $treatment,
                $missingScore,
            );
        }
        $profile = new RankingProfile(
            self::requiredString($profileData, 'profileId'),
            self::requiredInt($profileData, 'version'),
            self::requiredString($profileData, 'requirementProfileId'),
            self::requiredInt($profileData, 'requirementProfileVersion'),
            $rules,
            self::requiredInt($profileData, 'minimumCoverageBasisPoints'),
        );
        $profile->assertPilotSafe();
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM ranking boundary: profile-built');

        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM ranking boundary: rules-built');
        $results = [];
        $projectId = null;
        foreach ($runIds as $runId) {
            if (!is_string($runId) || trim($runId) === '') throw new DomainException('INVALID_REQUEST');
            $matching = $this->lifecycle->loadMatchingRun($runId);
            $roleId = $matching->inputRefs['roleAssignmentId'] ?? null;
            if (!is_string($roleId) || $roleId === '') throw new DomainException('INVALID_REQUEST');
            $role = $this->lifecycle->loadRoleAssignment($roleId);
            $this->assertProjectPrincipal($issuer, $subject, $role);
            if ($projectId !== null && $projectId !== $role->projectId) throw new DomainException('FORBIDDEN');
            $projectId = $role->projectId;
            $participantId = $matching->inputRefs['participantId'] ?? null;
            if (!is_string($participantId) || $participantId !== $role->participantId) throw new DomainException('INVALID_REQUEST');
            $results[$participantId] = $matching;
        }
        if (count($results) !== count($runIds)) throw new DomainException('INVALID_REQUEST');
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM ranking boundary: matching-runs-loaded-' . count($results));

        $runId = 'ranking-' . substr(hash('sha256', $issuer . "\0" . $subject . "\0" . $idempotencyKey), 0, 32);
        $createdAt = $results[array_key_first($results)]->createdAt;
        $candidateRunIds = [];
        foreach ($results as $participantId => $matching) {
            $candidateRunIds[$participantId] = $matching->runId;
        }
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM ranking boundary: before-rank-persist');
        return $this->lifecycle->rankAndPersistWithProfileAndThen(
            $profile,
            new RankingEngine(),
            $runId,
            $createdAt,
            $candidateRunIds,
            function () use ($lookup, $issuer, $subject, $idempotencyKey, $inputHash, $requestId): ?array {
                $lookup->execute(['issuer' => $issuer, 'subject' => $subject, 'key' => $idempotencyKey]);
                $existing = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!is_array($existing)) return null;
                if (!hash_equals((string) $existing['input_hash'], $inputHash)) {
                    throw new DomainException('IDEMPOTENCY_CONFLICT');
                }
                $decoded = json_decode((string) $existing['result_json'], true, 64, JSON_THROW_ON_ERROR);
                $persistedRunId = $existing['run_id'] ?? null;
                if (!is_array($decoded) || !is_string($persistedRunId) || ($decoded['runId'] ?? null) !== $persistedRunId) {
                    throw new RuntimeException('Persisted ranking idempotency record is invalid.');
                }
                $replayedResult = $this->lifecycle->loadRankingRun($persistedRunId)->jsonSerialize();
                self::assertRankingResponseFits($replayedResult, $requestId);
                return $replayedResult;
            },
            function (RankingRunResult $ranked) use (
                $runId, $issuer, $subject, $idempotencyKey, $inputHash, $createdAt, $requestId,
            ): array {
                $result = $ranked->jsonSerialize();
                self::assertRankingResponseFits($result, $requestId);
                $insert = $this->pdo->prepare(
                    'INSERT INTO ppam_ranking_runs (run_id, issuer, subject, idempotency_key, input_hash, result_json, created_at) VALUES (:run_id, :issuer, :subject, :key, :input_hash, :result_json, :created_at)'
                );
                $insert->execute([
                    'run_id' => $runId,
                    'issuer' => $issuer,
                    'subject' => $subject,
                    'key' => $idempotencyKey,
                    'input_hash' => $inputHash,
                    'result_json' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'created_at' => $createdAt,
                ]);
                return $result;
            },
        );
    }

    public function getRankingRun(
        string $issuer,
        string $subject,
        string $runId,
        string $requestId = '',
    ): array {
        $ranking = $this->lifecycle->loadRankingRun($runId);
        $this->assertRankingRunProjectPrincipal($issuer, $subject, $ranking);
        $result = $ranking->jsonSerialize();
        self::assertRankingResponseFits($result, $requestId);
        return $result;
    }

    public function getMatchingRun(string $issuer, string $subject, string $runId): array
    {
        $matching = $this->lifecycle->loadMatchingRun($runId);
        $roleId = $matching->inputRefs['roleAssignmentId'] ?? '';
        $role = $this->lifecycle->loadRoleAssignment((string) $roleId);
        $membership = $this->identities->resolveMembership($issuer, $subject, $role->projectId);
        $isProjectPrincipal = $membership->membershipRole === 'PROJECT_PRINCIPAL'
            && $membership->actorId === $membership->principalId
            && $membership->principalId !== $role->participantId;
        $isCandidate = $membership->membershipRole === 'PARTICIPANT'
            && $membership->actorId === $membership->principalId
            && $membership->principalId === $role->participantId;
        if (!$isProjectPrincipal && !$isCandidate) throw new DomainException('FORBIDDEN');
        return $this->matchingSummary($matching);
    }

    public function startNegotiation(string $issuer, string $subject, array $payload, string $idempotencyKey): array
    {
        self::assertKeys($payload, ['rankingRunId', 'matchingRunId']);
        $matchingRunId = self::requiredString($payload, 'matchingRunId');
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200) throw new DomainException('INVALID_REQUEST');

        // Pre-P6 sessions were created from a MatchingRun without a RankingRun.
        // Permit only an exact replay of that already-persisted start command;
        // never create a new unranked session through the compatibility path.
        if (!array_key_exists('rankingRunId', $payload)) {
            if ($replay = $this->idempotentReplay($issuer, $subject, 'negotiations.start', $idempotencyKey, $payload)) return $replay;
            $matching = $this->lifecycle->loadMatchingRun($matchingRunId);
            $role = $this->lifecycle->loadRoleAssignment((string) ($matching->inputRefs['roleAssignmentId'] ?? ''));
            $membership = $this->assertProjectPrincipal($issuer, $subject, $role);
            $legacySessionId = 'negotiation-' . substr(hash('sha256', $issuer . "\0" . $subject . "\0" . $idempotencyKey), 0, 32);
            try {
                $legacy = $this->lifecycle->loadNegotiationSession($legacySessionId);
            } catch (DomainException $e) {
                if ($e->getMessage() !== 'Negotiation session not found.') throw $e;
                throw new DomainException('RANKING_RUN_REQUIRED');
            }
            if ($legacy->matchingRunId !== $matchingRunId || $legacy->rankingRunId !== null
                || $legacy->projectPrincipalId !== $membership->principalId) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            return $this->rememberIdempotentResponse(
                $issuer, $subject, 'negotiations.start', $idempotencyKey, $payload,
                $this->sessionSummary($this->sessionAtEvent($legacy, 0)),
            );
        }

        $rankingRunId = self::requiredString($payload, 'rankingRunId');
        $rankingRun = $this->lifecycle->loadRankingRun($rankingRunId);
        $rankedCandidate = null;
        foreach ($rankingRun->candidates as $candidate) {
            if ($candidate->matchingRunId === $matchingRunId) {
                if ($rankedCandidate !== null) throw new DomainException('RANKING_CANDIDATE_AMBIGUOUS');
                $rankedCandidate = $candidate;
            }
        }
        if ($rankedCandidate === null || $rankedCandidate->status !== RankingStatus::RANKED
            || $rankedCandidate->eligibility !== Eligibility::ELIGIBLE) {
            throw new DomainException('RANKING_CANDIDATE_NOT_SELECTABLE');
        }
        $matching = $this->lifecycle->loadMatchingRun($matchingRunId);
        if ($rankedCandidate->participantId !== ($matching->inputRefs['participantId'] ?? null)
            || !hash_equals($rankedCandidate->matchingInputSnapshotHash, $matching->inputSnapshotHash)) {
            throw new DomainException('RANKING_CANDIDATE_PROVENANCE_MISMATCH');
        }
        $role = $this->lifecycle->loadRoleAssignment((string) ($matching->inputRefs['roleAssignmentId'] ?? ''));
        $requirementsRef = $matching->inputRefs['requirementProfile'] ?? [];
        $requirements = $this->lifecycle->loadRequirementProfile(
            (string) ($requirementsRef['id'] ?? ''),
            (int) ($requirementsRef['version'] ?? 0),
        );
        $membership = $this->assertProjectPrincipal($issuer, $subject, $role);
        if ($replay = $this->idempotentReplay($issuer, $subject, 'negotiations.start', $idempotencyKey, $payload)) return $replay;
        $sessionId = 'negotiation-' . substr(hash('sha256', $issuer . "\0" . $subject . "\0" . $idempotencyKey), 0, 32);

        try {
            $existing = $this->lifecycle->loadNegotiationSession($sessionId);
            if ($existing->matchingRunId !== $matchingRunId || $existing->rankingRunId !== $rankingRunId
                || $existing->projectPrincipalId !== $membership->principalId) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            return $this->rememberIdempotentResponse(
                $issuer, $subject, 'negotiations.start', $idempotencyKey, $payload,
                $this->sessionSummary($this->sessionAtEvent($existing, 0)),
            );
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'Negotiation session not found.') throw $e;
        }

        return $this->lifecycle->startAndPersistSessionAndThen(
            $this->negotiation, $sessionId, $membership->principalId, $role, $requirements, $matching,
            fn(): ?array => $this->idempotentReplay($issuer, $subject, 'negotiations.start', $idempotencyKey, $payload),
            fn(NegotiationSession $persisted): array => $this->rememberIdempotentResponse(
                $issuer, $subject, 'negotiations.start', $idempotencyKey, $payload, $this->sessionSummary($persisted),
            ),
            [], $rankingRunId,
        );
    }

    private function sessionAtEvent(NegotiationSession $session, int $eventCount): NegotiationSession
    {
        return new NegotiationSession(
            $session->sessionId, $session->projectId, $session->roleAssignmentId,
            $session->projectPrincipalId, $session->candidatePrincipalId, $session->matchingRunId,
            $session->matchingCreatedAt, $session->evaluationInstant, $session->matchingInputSnapshotHash,
            $session->requirementProfileId, $session->requirementProfileVersion, $session->requirementProfileHash,
            $session->roleTemplateId, $session->roleTemplateVersion, $session->profileSnapshotRefs,
            $session->disclosureSnapshotId, $session->disclosureGrantRevisions, $session->requirements,
            $session->matchingResult, $session->roleAssignment, $session->authorityGrants,
            $session->priorSessionId, array_slice($session->events, 0, $eventCount), $session->rankingRunId,
        );
    }

    /**
     * Pre-upgrade events stored the caller's raw idempotency key. The current
     * boundary scopes keys by issuer, subject and operation. Recognize a legacy
     * key only when the original command hash also matches, and replay the
     * response as it existed immediately after that event.
     */
    private function legacyNegotiationReplay(
        string $issuer,
        string $subject,
        string $operation,
        string $route,
        array $payload,
        string $idempotencyKey,
        string $actorId,
        string $principalId,
        NegotiationSession $session,
    ): ?array {
        $action = match ($route) {
            'propose' => NegotiationAction::PROPOSE,
            'counterpropose' => NegotiationAction::COUNTERPROPOSE,
            'accept' => NegotiationAction::ACCEPT,
            'reject' => NegotiationAction::REJECT,
            'withdraw' => NegotiationAction::WITHDRAW,
            'complete' => NegotiationAction::COMPLETE,
            default => null,
        };
        if ($action === null) return null;

        if ($route === 'complete') {
            $expectedRevision = self::intValue($payload['expectedSessionRevision'] ?? null);
            $reason = null;
            $commandHash = CanonicalJson::hash(compact('action', 'actorId', 'principalId', 'expectedRevision', 'reason'));
        } else {
            $propertyId = self::stringValue($payload['propertyId'] ?? null);
            $value = in_array($route, ['propose', 'counterpropose'], true) ? ($payload['value'] ?? null) : null;
            $legacyValue = $value;
            if ($value !== null && is_array($value) && array_is_list($value)) {
                foreach ($session->requirements->properties as $requirement) {
                    if ($requirement->definition->propertyId === $propertyId
                        && $requirement->definition->valueType === 'SET') {
                        sort($value, SORT_STRING);
                        break;
                    }
                }
            }
            $expectedRevision = self::intValue($payload['expectedPropertyRevision'] ?? null);
            $proposalRevision = $route === 'accept' ? self::requiredInt($payload, 'proposalRevision') : null;
            $reason = $route === 'reject' ? self::requiredString($payload, 'reason') : null;
            $priorSessionId = null;
            $priorEventSequence = null;
            $value = $legacyValue;
            $commandHash = CanonicalJson::hashLegacy(compact(
                'action', 'propertyId', 'value', 'actorId', 'principalId',
                'expectedRevision', 'proposalRevision', 'reason', 'priorSessionId', 'priorEventSequence',
            ));
        }

        foreach ($session->events as $event) {
            if ($event->idempotencyKey !== $idempotencyKey) continue;
            if ($event->type !== $action || !hash_equals($event->commandHash, $commandHash)) {
                throw new DomainException('IDEMPOTENCY_CONFLICT');
            }
            $historical = $this->sessionAtEvent($session, $event->sequence);
            return $this->rememberIdempotentResponse(
                $issuer, $subject, $operation, $idempotencyKey, $payload, $this->sessionSummary($historical),
            );
        }
        return null;
    }

    public function negotiationCommand(
        string $issuer,
        string $subject,
        string $route,
        array $payload,
        string $idempotencyKey,
    ): array {
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200) throw new DomainException('INVALID_REQUEST');
        $operation = 'negotiations.' . $route;
        // Domain event keys are scoped by verified participant and operation as
        // well as the caller's opaque key; the same key may be used by both sides.
        $engineIdempotencyKey = hash('sha256', $issuer . "\0" . $subject . "\0" . $route . "\0" . $idempotencyKey);
        $sessionId = self::requiredString($payload, 'sessionId');
        $session = $this->lifecycle->loadNegotiationSession($sessionId);
        $membership = $this->sessionMembership($issuer, $subject, $session);
        if ($replay = $this->idempotentReplay($issuer, $subject, $operation, $idempotencyKey, $payload)) return $replay;
        $actorId = $membership->actorId;
        $principalId = $membership->principalId;
        if ($legacyReplay = $this->legacyNegotiationReplay(
            $issuer, $subject, $operation, $route, $payload, $idempotencyKey,
            $actorId, $principalId, $session,
        )) return $legacyReplay;
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM negotiation boundary: session-loaded-and-authorized');
        $before = $session->replay()->sessionRevision;
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM negotiation boundary: session-replayed');
        $expectedSession = $payload['expectedSessionRevision'] ?? null;
        $expectedProperty = $payload['expectedPropertyRevision'] ?? null;
        $propertyId = $payload['propertyId'] ?? null;

        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM negotiation boundary: command-dispatch-' . $route);
        $next = match ($route) {
            'propose' => (function () use ($payload, $session, $actorId, $principalId, $expectedProperty, $propertyId, $engineIdempotencyKey) {
                self::assertKeys($payload, ['sessionId','propertyId','value','expectedPropertyRevision']);
                return $this->negotiation->propose($session, self::stringValue($propertyId), $payload['value'] ?? null, $actorId, $principalId, self::intValue($expectedProperty), $engineIdempotencyKey);
            })(),
            'counterpropose' => (function () use ($payload, $session, $actorId, $principalId, $expectedProperty, $propertyId, $engineIdempotencyKey) {
                self::assertKeys($payload, ['sessionId','propertyId','value','expectedPropertyRevision']);
                return $this->negotiation->counterPropose($session, self::stringValue($propertyId), $payload['value'] ?? null, $actorId, $principalId, self::intValue($expectedProperty), $engineIdempotencyKey);
            })(),
            'accept' => (function () use ($payload, $session, $actorId, $principalId, $expectedProperty, $propertyId, $engineIdempotencyKey) {
                self::assertKeys($payload, ['sessionId','propertyId','proposalRevision','expectedPropertyRevision']);
                return $this->negotiation->accept($session, self::stringValue($propertyId), self::requiredInt($payload, 'proposalRevision'), $actorId, $principalId, self::intValue($expectedProperty), $engineIdempotencyKey);
            })(),
            'reject' => (function () use ($payload, $session, $actorId, $principalId, $expectedProperty, $propertyId, $engineIdempotencyKey) {
                self::assertKeys($payload, ['sessionId','propertyId','reason','expectedPropertyRevision']);
                return $this->negotiation->reject($session, self::stringValue($propertyId), self::requiredString($payload, 'reason'), $actorId, $principalId, self::intValue($expectedProperty), $engineIdempotencyKey);
            })(),
            'withdraw' => (function () use ($payload, $session, $actorId, $principalId, $expectedProperty, $propertyId, $engineIdempotencyKey) {
                self::assertKeys($payload, ['sessionId','propertyId','expectedPropertyRevision']);
                return $this->negotiation->withdraw($session, self::stringValue($propertyId), $actorId, $principalId, self::intValue($expectedProperty), $engineIdempotencyKey);
            })(),
            'complete' => (function () use ($payload, $session, $actorId, $principalId, $expectedSession, $engineIdempotencyKey) {
                self::assertKeys($payload, ['sessionId','expectedSessionRevision']);
                return $this->negotiation->complete($session, $actorId, $principalId, self::intValue($expectedSession), $engineIdempotencyKey);
            })(),
            default => throw new DomainException('NOT_FOUND'),
        };

        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM negotiation boundary: command-computed');
        if (count($next->events) > $before) {
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM negotiation boundary: persistence-start');
            $response = $this->lifecycle->appendNegotiationSessionAndThen(
                $next,
                $before,
                fn(): ?array => $this->idempotentReplay($issuer, $subject, $operation, $idempotencyKey, $payload),
                fn(NegotiationSession $persisted): array => $this->rememberIdempotentResponse(
                    $issuer, $subject, $operation, $idempotencyKey, $payload, $this->sessionSummary($persisted),
                ),
            );
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM negotiation boundary: persistence-complete');
            return $response;
        }
        if (count($next->events) !== $before) {
            throw new DomainException('STATE_CONFLICT');
        }
        return $this->rememberIdempotentResponse(
            $issuer, $subject, $operation, $idempotencyKey, $payload,
            $this->sessionSummary($this->lifecycle->loadNegotiationSession($sessionId)),
        );
    }

    public function adminCloseNegotiation(string $issuer,string $subject,array $payload,string $idempotencyKey): array
    {
        self::assertKeys($payload,['sessionId','expectedSessionRevision','reason']);
        if(trim($idempotencyKey)===''||strlen($idempotencyKey)>200) throw new DomainException('INVALID_REQUEST');
        $sessionId=self::requiredString($payload,'sessionId');
        $reason=self::requiredString($payload,'reason');
        $expectedRevision=self::requiredInt($payload,'expectedSessionRevision');
        $session=$this->lifecycle->loadNegotiationSession($sessionId);
        $admin=$this->identities->resolveProjectAdmin($issuer,$subject,$session->projectId);
        $operation='negotiations.admin-close';
        if($replay=$this->idempotentReplay($issuer,$subject,$operation,$idempotencyKey,$payload)) return $replay;
        $before=$session->replay()->sessionRevision;
        $next=$this->negotiation->closeByAdministrator($session,$admin->actorId,$expectedRevision,$reason,
            hash('sha256',$issuer."\0".$subject."\\0admin-close\\0".$idempotencyKey));
        if(count($next->events)!==$before+1) throw new DomainException('STATE_CONFLICT');
        return $this->lifecycle->appendNegotiationSessionAndThen(
            $next,$before,
            fn(): ?array=>$this->idempotentReplay($issuer,$subject,$operation,$idempotencyKey,$payload),
            fn(NegotiationSession $persisted): array=>$this->rememberIdempotentResponse(
                $issuer,$subject,$operation,$idempotencyKey,$payload,$this->sessionSummary($persisted)),
        );
    }

    public function getNegotiation(string $issuer, string $subject, string $sessionId): array
    {
        $session = $this->lifecycle->loadNegotiationSession($sessionId);
        $this->sessionMembership($issuer, $subject, $session);
        return $this->sessionSummary($session);
    }

    private function sessionSummary(NegotiationSession $session): array
    {
        $replay = $session->replay();
        $properties = [];
        foreach ($replay->properties as $id => $state) {
            $properties[$id] = [
                'status' => $state->status->value,
                'revision' => $state->revision,
                'activeProposalRevision' => $state->activeProposalRevision,
                'activeProposalSequence' => $state->activeProposalSequence,
                'activeProposerPrincipalId' => $state->activeProposerPrincipalId,
                'activeValue' => $state->activeValue,
                'agreedValue' => $state->agreedValue,
                'agreedProposalRevision' => $state->agreedProposalRevision,
            ];
        }
        ksort($properties);
        return [
            'sessionId' => $session->sessionId,
            'status' => $replay->sessionStatus->value,
            'revision' => $replay->sessionRevision,
            'eventCount' => count($session->events),
            'matchingRunId' => $session->matchingRunId,
            'rankingRunId' => $session->rankingRunId,
            'projectPrincipalId' => $session->projectPrincipalId,
            'candidatePrincipalId' => $session->candidatePrincipalId,
            'startupWarnings' => $session->startupWarnings(),
            'properties' => $properties,
        ];
    }

    public function getDraftInclusionSnapshot(string $issuer, string $subject, string $sessionId, int $draftVersion): array
    {
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM inclusion-get boundary: request-validated');
        if ($draftVersion < 1) throw new DomainException('INVALID_REQUEST');
        $session = $this->lifecycle->loadNegotiationSession($sessionId);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM inclusion-get boundary: session-loaded');
        $this->sessionMembership($issuer, $subject, $session);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM inclusion-get boundary: membership-checked');
        $snapshot = $this->lifecycle->loadDraftInclusionSnapshot($sessionId, $draftVersion);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM inclusion-get boundary: snapshot-loaded');
        $summary = $this->draftInclusionSnapshotSummary($snapshot);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM inclusion-get boundary: summary-built');
        return $summary;
    }

    public function decideDraftInclusion(string $issuer, string $subject, array $payload, string $idempotencyKey): array
    {
        self::assertKeys($payload, ['sessionId','draftVersion','propertyId','decision','expectedRevision','reason']);
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200) throw new DomainException('INVALID_REQUEST');
        $sessionId = self::requiredString($payload, 'sessionId');
        $draftVersion = self::requiredInt($payload, 'draftVersion');
        $propertyId = self::requiredString($payload, 'propertyId');
        $decisionValue = self::requiredString($payload, 'decision');
        $expectedRevision = self::requiredInt($payload, 'expectedRevision');
        $reason = $payload['reason'] ?? null;
        if ($draftVersion < 1 || $expectedRevision < 1 || ($reason !== null && !is_string($reason))) throw new DomainException('INVALID_REQUEST');
        try { $decisionAction = DraftInclusionAction::from($decisionValue); }
        catch (\ValueError) { throw new DomainException('INVALID_REQUEST'); }
        $session = $this->lifecycle->loadNegotiationSession($sessionId);
        $membership = $this->sessionMembership($issuer, $subject, $session);
        if ($membership->membershipRole !== 'PROJECT_PRINCIPAL'
            || $membership->principalId !== $session->projectPrincipalId
            || $membership->actorId !== $session->projectPrincipalId) throw new DomainException('FORBIDDEN');

        return $this->lifecycle->transactional(function () use (
            $issuer, $subject, $payload, $idempotencyKey, $session, $sessionId, $draftVersion,
            $propertyId, $decisionAction, $expectedRevision, $reason, $membership
        ): array {
            if ($replay = $this->idempotentReplay($issuer, $subject, 'drafts.inclusion.decide', $idempotencyKey, $payload)) return $replay;
            $snapshot = $this->lifecycle->loadDraftInclusionSnapshot($sessionId, $draftVersion);
            if ($snapshot->revision !== $expectedRevision) throw new DomainException('STATE_CONFLICT');
            $requirement = null;
            foreach ($session->requirements->properties as $candidate) {
                if ($candidate->definition->propertyId === $propertyId) { $requirement = $candidate; break; }
            }
            if ($requirement === null) throw new DomainException('NOT_FOUND');
            if (in_array($requirement->level, [RequirementLevel::CONTRACTUAL, RequirementLevel::MANDATORY], true)) {
                throw new DomainException('DRAFT_INCLUSION_POLICY_FORBIDS_OVERRIDE');
            }
            $previous = $snapshot->decisionFor($propertyId);
            $decision = new DraftInclusionDecision(
                $sessionId, $propertyId, $requirement->definition->version, $decisionAction,
                $previous === null ? 1 : $previous->decisionRevision + 1,
                $membership->actorId, $membership->principalId, null,
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'),
                $reason, 'EXPLICIT_PROJECT_SIDE_DECISION', $draftVersion,
            );
            $decisions = [];
            foreach ($snapshot->decisions as $existing) if ($existing->propertyId !== $propertyId) $decisions[] = $existing;
            $decisions[] = $decision;
            usort($decisions, static fn(DraftInclusionDecision $a, DraftInclusionDecision $b): int => $a->propertyId <=> $b->propertyId);
            $next = new DraftInclusionSnapshot(
                'inclusion-' . substr(hash('sha256', $sessionId . ':' . $draftVersion . ':' . ($expectedRevision + 1)), 0, 24),
                $sessionId, $expectedRevision + 1, $decisions, $draftVersion,
            );
            $this->lifecycle->saveDraftInclusionSnapshot($next, $draftVersion, $expectedRevision,
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP'));
            return $this->rememberIdempotentResponse($issuer, $subject, 'drafts.inclusion.decide', $idempotencyKey, $payload,
                $this->draftInclusionSnapshotSummary($next));
        });
    }

    private function draftInclusionSnapshotSummary(DraftInclusionSnapshot $snapshot): array
    {
        return [
            'snapshotId' => $snapshot->snapshotId, 'sessionId' => $snapshot->sessionId,
            'revision' => $snapshot->revision, 'hash' => $snapshot->hash(),
            'decisions' => array_map(static fn(DraftInclusionDecision $decision): array => [
                'propertyId' => $decision->propertyId, 'definitionVersion' => $decision->definitionVersion,
                'decision' => $decision->decision->value, 'decisionRevision' => $decision->decisionRevision,
                'actorId' => $decision->actorId, 'principalId' => $decision->principalId,
                'authorityReference' => $decision->authorityReference, 'decidedAt' => $decision->decidedAt,
                'reason' => $decision->reason, 'sourcePolicy' => $decision->sourcePolicy,
                'draftRevision' => $decision->draftRevision,
            ], $snapshot->decisions),
        ];
    }

    public function composeDraft(string $issuer, string $subject, array $payload, string $idempotencyKey): array
    {
        self::assertKeys($payload, ['sessionId','draftId','draftVersion']);
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 200) throw new DomainException('INVALID_REQUEST');
        $sessionId = self::requiredString($payload, 'sessionId');
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM compose application: before-session-load');
        $session = $this->lifecycle->loadNegotiationSession($sessionId);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM compose application: session-loaded');
        $this->sessionMembership($issuer, $subject, $session);
        if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM compose application: membership-checked');
        // Snapshot selection, composition, draft persistence and the receipt
        // share one BEGIN IMMEDIATE unit; inclusion cannot race with compose.
        return $this->lifecycle->transactional(function () use ($issuer, $subject, $payload, $idempotencyKey, $sessionId, $session): array {
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM compose application: transaction-open');
            if ($replay = $this->idempotentReplay($issuer, $subject, 'drafts.compose', $idempotencyKey, $payload)) return $replay;
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM compose application: replay-checked');
            $draftId = self::requiredString($payload, 'draftId');
            $version = self::requiredInt($payload, 'draftVersion');
            if ($version < 1) throw new DomainException('INVALID_REQUEST');
            $snapshot = $this->lifecycle->loadDraftInclusionSnapshot($sessionId, $version);
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM compose application: snapshot-loaded');
            $draft = (new AgreementDraftComposer())->compose($draftId, $version, $session, $snapshot,
                new CompositionRuleSet(getenv('PPAM_COMPOSITION_RULESET') ?: 'PPAM-COMPOSITION-1', 1));
            if (getenv('PPAM_DIAGNOSTICS') === '1') error_log('PPAM compose application: draft-composed');
            return $this->lifecycle->saveDraftAndThen($draft,
                fn(): array => $this->rememberIdempotentResponse($issuer, $subject, 'drafts.compose', $idempotencyKey, $payload, $draft->jsonSerialize()));
        });
    }

    public function getDraft(string $issuer, string $subject, string $draftId, int $version): array
    {
        $draft = $this->lifecycle->loadDraft($draftId, $version);
        $session = $this->lifecycle->loadNegotiationSession((string) ($draft['sessionId'] ?? ''));
        $this->sessionMembership($issuer, $subject, $session);
        return $draft;
    }

    private static function assertKeys(array $payload, array $allowed): void
    {
        if (array_is_list($payload) || array_diff(array_keys($payload), $allowed) !== []) {
            throw new DomainException('INVALID_REQUEST');
        }
    }

    private static function requiredString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (!is_string($value) || trim($value) === '') throw new DomainException('INVALID_REQUEST');
        return $value;
    }

    private static function requiredInt(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (!is_int($value)) throw new DomainException('INVALID_REQUEST');
        return $value;
    }

    private static function stringValue(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') throw new DomainException('INVALID_REQUEST');
        return $value;
    }

    private static function intValue(mixed $value): int
    {
        if (!is_int($value)) throw new DomainException('INVALID_REQUEST');
        return $value;
    }
}

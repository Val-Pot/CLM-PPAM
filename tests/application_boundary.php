<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AssignmentStatus;
use PPAM\Comparator;
use PPAM\ContextType;
use PPAM\DisclosureGrant;
use PPAM\DisclosurePurpose;
use PPAM\DomainException;
use PPAM\Eligibility;
use PPAM\NegotiationAction;
use PPAM\PropertyAssignment;
use PPAM\PropertyDefinition;
use PPAM\ProfileSnapshot;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;
use PPAM\SqliteDisclosureGrantRepository;
use PPAM\SqliteIdentityRepository;
use PPAM\SqliteLifecycleRepository;
use PPAM\PPAMApplicationService;

function appAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function appThrows(callable $callback, string $expected): void
{
    try { $callback(); } catch (DomainException $error) {
        appAssert($error->getMessage() === $expected, 'Expected ' . $expected . ', got ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected exception: ' . $expected);
}

$httpDbRoot = sys_get_temp_dir() . '/ppam-app-http-' . bin2hex(random_bytes(6));
if (!mkdir($httpDbRoot, 0700, true)) throw new RuntimeException('Cannot create application HTTP test directory.');
$httpDbPath = $httpDbRoot . '/ppam.sqlite';
$pdo = new PDO('sqlite:' . $httpDbPath);
$store = new SqliteLifecycleRepository($pdo);
$disclosures = new SqliteDisclosureGrantRepository($pdo);
$identities = new SqliteIdentityRepository($pdo);
$app = new PPAMApplicationService($pdo, $store, $disclosures, $identities);

/* Identity binding lifecycle: immutable event history plus a fail-closed current projection. */
/* Legacy disabled bindings must remain disabled after the lifecycle projection migration. */
$legacyIdentityPdo = new PDO('sqlite::memory:');
$legacyIdentityPdo->exec("CREATE TABLE ppam_identity_bindings (issuer TEXT NOT NULL, subject TEXT NOT NULL, actor_id TEXT NOT NULL, status TEXT NOT NULL CHECK(status IN ('ACTIVE','DISABLED')), created_at TEXT NOT NULL, PRIMARY KEY(issuer,subject))");
$legacyIdentityPdo->exec("INSERT INTO ppam_identity_bindings VALUES ('https://legacy.identity/','disabled-subject','disabled-actor','DISABLED','2026-01-01T00:00:00Z')");
$legacyIdentity = new SqliteIdentityRepository($legacyIdentityPdo);
$legacyIdentity->grantMembership('legacy-project','disabled-actor','disabled-actor','PROJECT_PRINCIPAL','2026-01-01T00:00:00Z');
appThrows(fn() => $legacyIdentity->resolveMembership('https://legacy.identity/','disabled-subject','legacy-project'), 'PPAM_IDENTITY_NOT_MAPPED');
appAssert((string)$legacyIdentityPdo->query("SELECT status FROM ppam_identity_binding_current WHERE issuer='https://legacy.identity/' AND subject='disabled-subject'")->fetchColumn() === 'DISABLED',
    'Legacy DISABLED identity bindings must not be reactivated by lifecycle migration.');
appAssert((int)$legacyIdentityPdo->query("SELECT COUNT(*) FROM ppam_identity_binding_events WHERE issuer='https://legacy.identity/' AND subject='disabled-subject'")->fetchColumn() === 2,
    'Legacy disabled binding migration must record both original binding and preserved revocation.');
// Upgrade and seal an existing pre-response-hash idempotency ledger.
$legacyReceiptPdo = new PDO('sqlite::memory:');
$legacyReceiptPdo->exec("CREATE TABLE ppam_application_idempotency (issuer TEXT NOT NULL, subject TEXT NOT NULL, operation TEXT NOT NULL, idempotency_key TEXT NOT NULL, input_hash TEXT NOT NULL, response_json TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY(issuer,subject,operation,idempotency_key))");
$legacyReceiptJson = '{"status":"COMPLETE","revision":3}';
$legacyReceiptPdo->prepare("INSERT INTO ppam_application_idempotency VALUES(?,?,?,?,?,?,?)")
    ->execute(['https://legacy.example/', 'legacy-subject', 'negotiations.complete', 'legacy-key', hash('sha256', '{"sessionId":"s"}'), $legacyReceiptJson, '2026-12-01T00:00:00Z']);
$legacyReceiptLifecycle = new SqliteLifecycleRepository($legacyReceiptPdo);
$legacyReceiptDisclosures = new SqliteDisclosureGrantRepository($legacyReceiptPdo);
$legacyReceiptIdentities = new SqliteIdentityRepository($legacyReceiptPdo);
new PPAMApplicationService($legacyReceiptPdo, $legacyReceiptLifecycle, $legacyReceiptDisclosures, $legacyReceiptIdentities);
$legacyReceipt = $legacyReceiptPdo->query('SELECT response_hash FROM ppam_application_idempotency')->fetchColumn();
appAssert(is_string($legacyReceipt) && hash_equals($legacyReceipt, hash('sha256', $legacyReceiptJson)),
    'Legacy application idempotency receipts must be validated and sealed during upgrade.');
try {
    $legacyReceiptPdo->exec("UPDATE ppam_application_idempotency SET response_json='{}'");
    throw new RuntimeException('Legacy idempotency receipt update unexpectedly succeeded after migration.');
} catch (PDOException $error) {
    appAssert(str_contains($error->getMessage(), 'immutable'), 'Migrated idempotency receipts must be immutable.');
}

$identityLifecyclePdo = new PDO('sqlite::memory:');
$identityLifecycle = new SqliteIdentityRepository($identityLifecyclePdo);

$atomicProvisionPdo = new PDO('sqlite::memory:');
$atomicProvision = new SqliteIdentityRepository($atomicProvisionPdo);
$provisionedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z');
$atomicProvision->bindProjectMembershipByOperator(
    'https://operator.example/', 'subject-atomic', 'actor-atomic', 'project-atomic',
    'actor-atomic', 'PROJECT_PRINCIPAL', $provisionedAt, 'operator-real-7', 'Approved pilot principal',
);
$boundEvent = $atomicProvisionPdo->query("SELECT operator_id,reason FROM ppam_identity_binding_events WHERE issuer='https://operator.example/'")->fetch(PDO::FETCH_ASSOC);
appAssert(is_array($boundEvent) && $boundEvent['operator_id'] === 'operator-real-7' && $boundEvent['reason'] === 'Approved pilot principal',
    'Initial provisioning must persist the supplied operator identity and reason in its immutable audit event.');
appAssert($atomicProvision->resolveMembership('https://operator.example/', 'subject-atomic', 'project-atomic')->actorId === 'actor-atomic',
    'Atomic provisioning must create both identity binding and project membership.');
appThrows(fn() => $atomicProvision->bindProjectMembershipByOperator(
    'https://operator.example/', 'subject-atomic', 'actor-other', 'project-atomic',
    'actor-other', 'PROJECT_PRINCIPAL', $provisionedAt, 'operator-real-7', 'Attempted reassignment',
), 'IDENTITY_BINDING_REQUIRES_EXPLICIT_REBIND');
$atomicProvisionPdo->prepare("INSERT INTO ppam_project_memberships(project_id,actor_id,principal_id,membership_role,status,created_at) VALUES(?,?,?,?, 'ACTIVE',?)")
    ->execute(['project-rollback', 'actor-rollback', 'actor-rollback', 'PROJECT_PRINCIPAL', $provisionedAt]);
appThrows(fn() => $atomicProvision->bindProjectMembershipByOperator(
    'https://operator.example/', 'subject-rollback', 'actor-rollback', 'project-rollback',
    'actor-rollback', 'PROJECT_PRINCIPAL', $provisionedAt, 'operator-real-7', 'Must roll back on duplicate membership',
), 'PPAM_PROJECT_MEMBERSHIP_ALREADY_EXISTS');
appAssert((int)$atomicProvisionPdo->query("SELECT COUNT(*) FROM ppam_identity_binding_current WHERE issuer='https://operator.example/' AND subject='subject-rollback'")->fetchColumn() === 0,
    'A failed membership insert must roll back the new identity binding and its audit event.');

$identityLifecycle->bindByOperator('https://identity.lifecycle/', 'subject-1', 'actor-old', $recordedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z'), 'operator-1', 'Initial verified binding');
$identityLifecycle->grantMembership('project-lifecycle', 'actor-old', 'actor-old', 'PROJECT_PRINCIPAL', $recordedAt);
$identityLifecycle->grantProjectAdmin('https://identity.lifecycle/', 'subject-1', 'project-lifecycle', 'operator-1', 'Initial project admin grant', $recordedAt);
appAssert($identityLifecycle->resolveProjectAdmin('https://identity.lifecycle/', 'subject-1', 'project-lifecycle')->actorId === 'actor-old',
    'An explicitly granted project administrator must resolve separately from principal membership.');
appAssert($identityLifecycle->resolveMembership('https://identity.lifecycle/', 'subject-1', 'project-lifecycle')->actorId === 'actor-old',
    'An active identity binding must resolve to its provisioned actor.');
$identityLifecycle->revokeBinding('https://identity.lifecycle/', 'subject-1', $recordedAt, 'operator-1', 'Credential compromised');
appThrows(fn() => $identityLifecycle->resolveMembership('https://identity.lifecycle/', 'subject-1', 'project-lifecycle'), 'PPAM_IDENTITY_NOT_MAPPED');
appThrows(fn() => $identityLifecycle->resolveProjectAdmin('https://identity.lifecycle/', 'subject-1', 'project-lifecycle'), 'FORBIDDEN');
appAssert((string)$identityLifecyclePdo->query("SELECT status FROM ppam_project_admin_current WHERE project_id='project-lifecycle' AND actor_id='actor-old'")->fetchColumn() === 'DISABLED',
    'Identity revocation must revoke all project administrator grants for the actor.');
appThrows(fn() => $identityLifecycle->bindByOperator('https://identity.lifecycle/', 'subject-1', 'actor-old', $recordedAt, 'operator-1', 'Attempted implicit reactivation'),
    'IDENTITY_BINDING_REQUIRES_EXPLICIT_REBIND');
appThrows(fn() => $identityLifecycle->rebind('https://identity.lifecycle/', 'subject-1', 'actor-new', $recordedAt, 'operator-1', 'Reassign verified subject', false),
    'IDENTITY_REBIND_CONFIRMATION_REQUIRED');
$identityLifecycle->rebind('https://identity.lifecycle/', 'subject-1', 'actor-new', $recordedAt, 'operator-2', 'Verified reassignment approved', true);
$identityLifecycle->grantMembership('project-lifecycle', 'actor-new', 'actor-new', 'PROJECT_PRINCIPAL', $recordedAt);
appAssert($identityLifecycle->resolveMembership('https://identity.lifecycle/', 'subject-1', 'project-lifecycle')->actorId === 'actor-new',
    'Explicitly confirmed rebind must resolve only to the new actor.');
appThrows(fn() => $identityLifecycle->resolveProjectAdmin('https://identity.lifecycle/', 'subject-1', 'project-lifecycle'), 'FORBIDDEN');
$identityLifecycle->grantProjectAdmin('https://identity.lifecycle/', 'subject-1', 'project-lifecycle', 'operator-2', 'Explicit new administrator grant after rebind', $recordedAt);
appAssert($identityLifecycle->resolveProjectAdmin('https://identity.lifecycle/', 'subject-1', 'project-lifecycle')->actorId === 'actor-new',
    'Administrative rights after identity rebind require a separate explicit grant.');
appAssert((int)$identityLifecyclePdo->query("SELECT COUNT(*) FROM ppam_project_admin_events WHERE project_id='project-lifecycle'")->fetchColumn() === 3,
    'Initial admin grant, automatic revocation and explicit regrant must be append-only audit events.');
appAssert((int)$identityLifecyclePdo->query("SELECT COUNT(*) FROM ppam_identity_binding_events WHERE issuer='https://identity.lifecycle/' AND subject='subject-1'")->fetchColumn() === 3,
    'Binding, revocation and rebind must remain as three immutable audit events.');

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$recordedAt = $now->format('Y-m-d\TH:i:s.u\Z');
$evaluationInstant = $now->modify('-1 minute')->format('Y-m-d\TH:i:s\Z');
$validFrom = '2020-01-01T00:00:00Z';

$role = new RoleAssignment('role-application-1', 'project-application-1', 'candidate-application-1', 'role-engineer', 1);
$requirements = new RequirementProfile('requirements-application-1', 1, $role->projectId, $role->roleTemplateId, 1, [
    new RequirementProperty(new PropertyDefinition('p-license', 1, 'LICENSE', 'ENUM', 'SINGLE', ['ACTIVE']),
        RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 'ACTIVE']),
    new RequirementProperty(new PropertyDefinition('p-rate', 1, 'HOURLY_RATE', 'DECIMAL'),
        RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], false, true),
    new RequirementProperty(new PropertyDefinition('p-hours', 1, 'WEEKLY_HOURS', 'INTEGER'),
        RequirementLevel::CONTRACTUAL, Comparator::MIN, ['min' => 10], false, true),
    new RequirementProperty(new PropertyDefinition('p-language', 1, 'LANGUAGE', 'STRING'),
        RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'EN']),
]);
$profile = new ProfileSnapshot('candidate-profile-application-1', 1, ContextType::PARTICIPANT,
    $role->participantId, $role->participantId, [
        new PropertyAssignment('assignment-license-1', 1, $role->participantId, 'p-license', 1, 'ACTIVE',
            ContextType::PARTICIPANT, $role->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role->participantId, $validFrom),
        new PropertyAssignment('assignment-rate-1', 1, $role->participantId, 'p-rate', 1, 40,
            ContextType::PARTICIPANT, $role->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role->participantId, $validFrom),
        new PropertyAssignment('assignment-hours-1', 1, $role->participantId, 'p-hours', 1, 20,
            ContextType::PARTICIPANT, $role->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role->participantId, $validFrom),
        new PropertyAssignment('assignment-language-1', 1, $role->participantId, 'p-language', 1, 'EN',
            ContextType::PARTICIPANT, $role->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role->participantId, $validFrom),
    ]);
$role2 = new RoleAssignment('role-application-2', 'project-application-1', 'candidate-application-2', 'role-engineer', 1);
$profile2 = new ProfileSnapshot('candidate-profile-application-2', 1, ContextType::PARTICIPANT,
    $role2->participantId, $role2->participantId, [
        new PropertyAssignment('assignment-license-2', 1, $role2->participantId, 'p-license', 1, 'ACTIVE',
            ContextType::PARTICIPANT, $role2->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role2->participantId, $validFrom),
        new PropertyAssignment('assignment-rate-2', 1, $role2->participantId, 'p-rate', 1, 32,
            ContextType::PARTICIPANT, $role2->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role2->participantId, $validFrom),
        new PropertyAssignment('assignment-hours-2', 1, $role2->participantId, 'p-hours', 1, 30,
            ContextType::PARTICIPANT, $role2->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role2->participantId, $validFrom),
        new PropertyAssignment('assignment-language-2', 1, $role2->participantId, 'p-language', 1, 'EN',
            ContextType::PARTICIPANT, $role2->participantId, $validFrom, null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, $role2->participantId, $validFrom),
    ]);
$store->saveRoleAssignment($role);
$store->saveRoleAssignment($role2);
$store->saveRequirementProfile($requirements);
$store->saveProfileSnapshot($profile);
$store->saveProfileSnapshot($profile2);
$disclosures->appendRevision(new DisclosureGrant(
    'grant-application-1', 1, $role->participantId, $role->projectId, $role->roleAssignmentId,
    ['p-license', 'p-rate', 'p-hours', 'p-language'],
    [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
    $validFrom, null, $role->participantId,
), $recordedAt);
$disclosures->appendRevision(new DisclosureGrant(
    'grant-application-2', 1, $role2->participantId, $role2->projectId, $role2->roleAssignmentId,
    ['p-license', 'p-rate', 'p-hours', 'p-language'],
    [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
    $validFrom, null, $role2->participantId,
), $recordedAt);

$identities->bind('https://id.example/', 'project-subject', 'project-owner', $recordedAt);
$identities->grantMembership($role->projectId, 'project-owner', 'project-owner', 'PROJECT_PRINCIPAL', $recordedAt);
$identities->bind('https://id.example/', 'candidate-subject', $role->participantId, $recordedAt);
$identities->grantMembership($role->projectId, $role->participantId, $role->participantId, 'PARTICIPANT', $recordedAt);

$projectIdentity = ['issuer' => 'https://id.example/', 'subject' => 'project-subject'];
$candidateIdentity = ['issuer' => 'https://id.example/', 'subject' => 'candidate-subject'];
$candidate2Identity = ['issuer' => 'https://id.example/', 'subject' => 'candidate2-subject'];
$identities->bind($candidate2Identity['issuer'], $candidate2Identity['subject'], $role2->participantId, $recordedAt);
$identities->grantMembership($role2->projectId, $role2->participantId, $role2->participantId, 'PARTICIPANT', $recordedAt);

$matching = $app->createMatchingRun(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentId' => $role->roleAssignmentId,
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ],
    'matching-command-1',
);
appAssert($matching['eligibility'] === Eligibility::ELIGIBLE->value, 'Server-resolved profile must produce ELIGIBLE matching.');
appAssert($matching['roleAssignmentId'] === $role->roleAssignmentId, 'Matching must pin the persisted role assignment.');
appAssert($store->loadMatchingRun($matching['runId'])->inputRefs['profileSnapshots']['PARTICIPANT']['id'] === $profile->profileId,
    'MatchingRun must pin the actual persisted profile snapshot.');

$matchingReplay = $app->createMatchingRun(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentId' => $role->roleAssignmentId,
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ],
    'matching-command-1',
);
appAssert($matchingReplay['runId'] === $matching['runId'], 'Matching command retry must return the original immutable run.');
$appReceipt = $pdo->prepare("SELECT input_hash,response_json,response_hash FROM ppam_application_idempotency WHERE issuer=? AND subject=? AND operation='matching.run' AND idempotency_key=?");
$appReceipt->execute([$projectIdentity['issuer'], $projectIdentity['subject'], 'matching-command-1']);
$matchingReceipt = $appReceipt->fetch(PDO::FETCH_ASSOC);
appAssert(is_array($matchingReceipt)
    && hash_equals($matchingReceipt['response_hash'], hash('sha256', $matchingReceipt['response_json'])),
    'MatchingRun must persist an integrity-sealed application idempotency receipt.');
$appReceipt->closeCursor();
appThrows(fn() => $app->createMatchingRun(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentId' => $role->roleAssignmentId,
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => (new DateTimeImmutable($evaluationInstant))->modify('+1 minute')->format('Y-m-d\\TH:i:s\\Z'),
    ],
    'matching-command-1',
), 'IDEMPOTENCY_CONFLICT');
try {
    $pdo->prepare("UPDATE ppam_application_idempotency SET response_json='{}' WHERE issuer=? AND subject=? AND operation='matching.run' AND idempotency_key=?")
        ->execute([$projectIdentity['issuer'], $projectIdentity['subject'], 'matching-command-1']);
    throw new RuntimeException('PPAM idempotency receipt update unexpectedly succeeded.');
} catch (PDOException $error) {
    appAssert(str_contains($error->getMessage(), 'immutable'), 'Idempotency receipt update must be rejected by SQLite.');
}
try {
    $pdo->prepare("DELETE FROM ppam_application_idempotency WHERE issuer=? AND subject=? AND operation='matching.run' AND idempotency_key=?")
        ->execute([$projectIdentity['issuer'], $projectIdentity['subject'], 'matching-command-1']);
    throw new RuntimeException('PPAM idempotency receipt deletion unexpectedly succeeded.');
} catch (PDOException $error) {
    appAssert(str_contains($error->getMessage(), 'immutable'), 'Idempotency receipt deletion must be rejected by SQLite.');
}
// Receipt insertion failure must roll back the MatchingRun written earlier
// in the same transaction, not leave an orphaned side effect.
$failedReceiptKey = 'matching-receipt-failure';
$failedReceiptRunId = 'matching-' . substr(hash('sha256', $projectIdentity['issuer'] . "\0" . $projectIdentity['subject'] . "\0" . $failedReceiptKey), 0, 32);
$beforeFailedReceipt = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn();
$pdo->exec("CREATE TRIGGER ppam_test_fail_matching_receipt BEFORE INSERT ON ppam_application_idempotency WHEN NEW.operation='matching.run' AND NEW.idempotency_key='matching-receipt-failure' BEGIN SELECT RAISE(ABORT, 'test receipt failure'); END");
appThrows(fn() => $app->createMatchingRun($projectIdentity['issuer'], $projectIdentity['subject'], [
    'roleAssignmentId' => $role->roleAssignmentId,
    'requirementProfileId' => $requirements->profileId,
    'requirementProfileVersion' => 1,
    'evaluationInstant' => $evaluationInstant,
], $failedReceiptKey), 'PPAM lifecycle persistence conflict.');
$pdo->exec('DROP TRIGGER ppam_test_fail_matching_receipt');
appAssert((int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn() === $beforeFailedReceipt
    && (int) $pdo->query("SELECT COUNT(*) FROM ppam_matching_runs WHERE run_id='" . $failedReceiptRunId . "'")->fetchColumn() === 0,
    'MatchingRun persistence must roll back when its idempotency receipt cannot be committed.');

// A privileged out-of-band corruption must still be detected on replay.
$pdo->exec('DROP TRIGGER ppam_application_idempotency_no_update');
$pdo->prepare("UPDATE ppam_application_idempotency SET response_json='{}' WHERE issuer=? AND subject=? AND operation='matching.run' AND idempotency_key=?")
    ->execute([$projectIdentity['issuer'], $projectIdentity['subject'], 'matching-command-1']);
appThrows(fn() => $app->createMatchingRun(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentId' => $role->roleAssignmentId,
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ],
    'matching-command-1',
), 'IDEMPOTENCY_RESPONSE_INTEGRITY_FAILURE');
$pdo->exec(<<<'SQL'
CREATE TRIGGER ppam_application_idempotency_no_update
BEFORE UPDATE ON ppam_application_idempotency
BEGIN SELECT RAISE(ABORT, 'PPAM idempotency receipts are immutable'); END
SQL);
$matchingRowsBeforeInvalidDates = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn();
$batchRowsBeforeInvalidDates = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_batches')->fetchColumn();
foreach (['2025-02-29T00:00:00Z', '2025-13-01T00:00:00Z', 'now'] as $index => $invalidInstant) {
    appThrows(fn() => $app->createMatchingRun(
        $projectIdentity['issuer'], $projectIdentity['subject'],
        [
            'roleAssignmentId' => $role->roleAssignmentId,
            'requirementProfileId' => $requirements->profileId,
            'requirementProfileVersion' => 1,
            'evaluationInstant' => $invalidInstant,
        ],
        'invalid-single-date-' . $index,
    ), 'INVALID_REQUEST');
    appThrows(fn() => $app->createMatchingBatch(
        $projectIdentity['issuer'], $projectIdentity['subject'],
        [
            'roleAssignmentIds' => [$role->roleAssignmentId],
            'requirementProfileId' => $requirements->profileId,
            'requirementProfileVersion' => 1,
            'evaluationInstant' => $invalidInstant,
        ],
        'invalid-batch-date-' . $index,
    ), 'INVALID_REQUEST');
}
appAssert((int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn() === $matchingRowsBeforeInvalidDates
    && (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_batches')->fetchColumn() === $batchRowsBeforeInvalidDates,
    'Invalid evaluation instants must be rejected before either run or batch persistence.');

$batchPayload = [
    'roleAssignmentIds' => [$role->roleAssignmentId, $role2->roleAssignmentId],
    'requirementProfileId' => $requirements->profileId,
    'requirementProfileVersion' => 1,
    'evaluationInstant' => $evaluationInstant,
];
// A batch is one atomic unit: a later candidate failure must roll back
// the PROCESSING marker and any earlier MatchingRun created in this attempt.
$matchingRowsBeforeFailedBatch = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn();
$batchRowsBeforeFailedBatch = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_batches')->fetchColumn();
appThrows(fn() => $app->createMatchingBatch(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentIds' => [$role->roleAssignmentId, 'missing-role-assignment-for-atomicity'],
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ],
    'failed-batch-atomicity-001',
), 'Role assignment not found.');
appAssert((int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn() === $matchingRowsBeforeFailedBatch
    && (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_batches')->fetchColumn() === $batchRowsBeforeFailedBatch,
    'A failed batch must leave no PROCESSING marker or partial MatchingRuns.');

// A batch cannot span projects, even if the caller could hold
// independent project-principal memberships. Reject before writing a marker
// or any child MatchingRun.
$crossProjectRole = new RoleAssignment(
    'role-application-cross-project', 'project-application-2',
    'candidate-application-cross-project', 'role-engineer', 1,
);
$store->saveRoleAssignment($crossProjectRole);
$matchingRowsBeforeCrossProjectBatch = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn();
$batchRowsBeforeCrossProjectBatch = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_batches')->fetchColumn();
appThrows(fn() => $app->createMatchingBatch(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentIds' => [$role->roleAssignmentId, $crossProjectRole->roleAssignmentId],
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ],
    'cross-project-batch-001',
), 'RANKING_PROJECT_SCOPE_MISMATCH');
appAssert((int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn() === $matchingRowsBeforeCrossProjectBatch
    && (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_batches')->fetchColumn() === $batchRowsBeforeCrossProjectBatch,
    'Cross-project batch rejection must happen before any persistence.');

$legacyBatch = $app->createMatchingBatch(
    $projectIdentity['issuer'], $projectIdentity['subject'], $batchPayload, 'legacy-batch-response-001',
);
$legacyStored = $pdo->prepare(
    'SELECT result_json FROM ppam_matching_batches WHERE issuer=? AND subject=? AND idempotency_key=?'
);
$legacyStored->execute([$projectIdentity['issuer'], $projectIdentity['subject'], 'legacy-batch-response-001']);
$legacyBatchRaw = $legacyStored->fetchColumn();
$legacyStored->closeCursor();
$legacyBatchJson = json_decode((string) $legacyBatchRaw, true, 64, JSON_THROW_ON_ERROR);
foreach ($legacyBatchJson['matchingRuns'] as &$legacyRun) {
    $legacyRun['properties'] = $store->loadMatchingRun($legacyRun['runId'])->properties;
}
unset($legacyRun);
$legacyBatchUpdate = $pdo->prepare(
    'UPDATE ppam_matching_batches SET result_json=? WHERE issuer=? AND subject=? AND idempotency_key=?'
);
$legacyBatchUpdate->execute([
    json_encode($legacyBatchJson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    $projectIdentity['issuer'], $projectIdentity['subject'], 'legacy-batch-response-001',
]);
$legacyBatchUpdate->closeCursor();
unset($legacyStored, $legacyBatchUpdate);
$matchingRowsBeforeBatchReplay = (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn();
$legacyBatchReplay = $app->createMatchingBatch(
    $projectIdentity['issuer'], $projectIdentity['subject'], $batchPayload, 'legacy-batch-response-001',
);
appAssert($legacyBatchReplay['batchId'] === $legacyBatch['batchId']
    && count($legacyBatchReplay['matchingRuns']) === 2
    && !array_key_exists('properties', $legacyBatchReplay['matchingRuns'][0])
    && (int) $pdo->query('SELECT COUNT(*) FROM ppam_matching_runs')->fetchColumn() === $matchingRowsBeforeBatchReplay,
    'Legacy stored batch responses must replay as compact summaries without creating duplicate runs.');

// Batch replay is also subject to current project membership, not just the
// identity that originally created the idempotency record.
$disableBatchPrincipal = $pdo->prepare(
    "UPDATE ppam_project_memberships SET status='DISABLED' WHERE project_id=? AND actor_id='project-owner' AND principal_id='project-owner'"
);
$disableBatchPrincipal->execute([$role->projectId]);
$disableBatchPrincipal->closeCursor();
appThrows(fn() => $app->createMatchingBatch(
    $projectIdentity['issuer'], $projectIdentity['subject'], $batchPayload, 'legacy-batch-response-001',
), 'PPAM_IDENTITY_NOT_MAPPED');
$enableBatchPrincipal = $pdo->prepare(
    "UPDATE ppam_project_memberships SET status='ACTIVE' WHERE project_id=? AND actor_id='project-owner' AND principal_id='project-owner'"
);
$enableBatchPrincipal->execute([$role->projectId]);
$enableBatchPrincipal->closeCursor();

appThrows(fn() => $app->createMatchingRun(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentId' => $role->roleAssignmentId,
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $now->format('Y-m-d\TH:i:s\Z'),
        'actorId' => 'forged',
    ],
    'matching-command-forged',
), 'INVALID_REQUEST');
appThrows(fn() => $app->createMatchingRun(
    'https://attacker.example/', 'unknown',
    [
        'roleAssignmentId' => $role->roleAssignmentId,
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ],
    'matching-command-unauthorized',
), 'PPAM_IDENTITY_NOT_MAPPED');

$directRankingProfile = [
    'profileId' => 'direct-ranking-profile-1',
    'version' => 1,
    'requirementProfileId' => $requirements->profileId,
    'requirementProfileVersion' => 1,
    'minimumCoverageBasisPoints' => 10000,
    'rules' => [[
        'propertyId' => 'p-language', 'weight' => 100,
        'matchScoreBasisPoints' => 10000, 'mismatchScoreBasisPoints' => 0,
        'missingTreatment' => 'SCORE', 'missingScoreBasisPoints' => 0,
    ]],
];
$directRanking = $app->rankMatchingRuns($projectIdentity['issuer'], $projectIdentity['subject'], [
    'matchingRunIds' => [$matching['runId']], 'rankingProfile' => $directRankingProfile,
], 'direct-ranking-001');

$directRankingRead = $app->getRankingRun(
    $projectIdentity['issuer'], $projectIdentity['subject'], $directRanking['runId'],
);
appAssert($directRankingRead['runId'] === $directRanking['runId']
    && $directRankingRead['inputSnapshotHash'] === $directRanking['inputSnapshotHash'],
    'Project principal must read the persisted RankingRun through the application boundary.');
appThrows(fn() => $app->getRankingRun(
    $candidateIdentity['issuer'], $candidateIdentity['subject'], $directRanking['runId'],
), 'FORBIDDEN');

// A previously valid idempotency key must not bypass a later membership
// revocation. Ranking replay revalidates the current project-principal grant.
$disablePrincipal = $pdo->prepare(
    "UPDATE ppam_project_memberships SET status='DISABLED' WHERE project_id=? AND actor_id='project-owner' AND principal_id='project-owner'"
);
$disablePrincipal->execute([$role->projectId]);
$disablePrincipal->closeCursor();
appThrows(fn() => $app->rankMatchingRuns(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    ['matchingRunIds' => [$matching['runId']], 'rankingProfile' => $directRankingProfile],
    'direct-ranking-001',
), 'PPAM_IDENTITY_NOT_MAPPED');
$enablePrincipal = $pdo->prepare(
    "UPDATE ppam_project_memberships SET status='ACTIVE' WHERE project_id=? AND actor_id='project-owner' AND principal_id='project-owner'"
);
$enablePrincipal->execute([$role->projectId]);
$enablePrincipal->closeCursor();

// An idempotency response is only a lookup key, not an authoritative RankingRun.
// Corrupting the durable aggregate must make replay fail closed instead of
// returning the cached JSON from ppam_ranking_runs.
$rankingHashQuery = $pdo->prepare('SELECT content_hash FROM ppam_persisted_ranking_runs WHERE run_id=?');
$rankingHashQuery->execute([$directRanking['runId']]);
$originalRankingHash = $rankingHashQuery->fetchColumn();
$rankingHashQuery->closeCursor();
appAssert(is_string($originalRankingHash) && $originalRankingHash !== '',
    'RankingRun fixture must have an immutable content hash.');
$pdo->exec('DROP TRIGGER IF EXISTS ppam_persisted_ranking_runs_no_update');
$corruptRankingHash = $pdo->prepare('UPDATE ppam_persisted_ranking_runs SET content_hash=? WHERE run_id=?');
$corruptRankingHash->execute([str_repeat('0', 64), $directRanking['runId']]);
$corruptRankingHash->closeCursor();
try {
    appThrows(fn() => $app->rankMatchingRuns(
        $projectIdentity['issuer'], $projectIdentity['subject'],
        ['matchingRunIds' => [$matching['runId']], 'rankingProfile' => $directRankingProfile],
        'direct-ranking-001',
    ), 'RankingRun not found or its immutable content hash is invalid.');
} finally {
    $restoreRankingHash = $pdo->prepare('UPDATE ppam_persisted_ranking_runs SET content_hash=? WHERE run_id=?');
    $restoreRankingHash->execute([$originalRankingHash, $directRanking['runId']]);
    $restoreRankingHash->closeCursor();
    $pdo->exec("CREATE TRIGGER ppam_persisted_ranking_runs_no_update BEFORE UPDATE ON ppam_persisted_ranking_runs BEGIN SELECT RAISE(ABORT, 'PPAM lifecycle history is immutable'); END");
}

$atomicRankingProfile = $directRankingProfile;
$atomicRankingProfile['profileId'] = 'atomic-ranking-profile-rollback';
$atomicPayload = ['matchingRunIds' => [$matching['runId']], 'rankingProfile' => $atomicRankingProfile];
$atomicRunId = 'ranking-' . substr(hash('sha256', $projectIdentity['issuer'] . "\0" . $projectIdentity['subject'] . "\\0atomic-ranking-failure"), 0, 32);
$pdo->exec("CREATE TRIGGER ppam_test_fail_ranking_response BEFORE INSERT ON ppam_ranking_runs BEGIN SELECT RAISE(ABORT, 'forced response persistence failure'); END");
try {
    appThrows(fn() => $app->rankMatchingRuns(
        $projectIdentity['issuer'], $projectIdentity['subject'], $atomicPayload, 'atomic-ranking-failure',
    ), 'PPAM lifecycle persistence conflict.');
    $profileCount = (int) $pdo->query("SELECT COUNT(*) FROM ppam_ranking_profiles WHERE profile_id='atomic-ranking-profile-rollback'")->fetchColumn();
    $runCount = $pdo->prepare('SELECT COUNT(*) FROM ppam_persisted_ranking_runs WHERE run_id=?');
    $runCount->execute([$atomicRunId]);
    $persistedRunCount = (int) $runCount->fetchColumn();
    $runCount->closeCursor();
    appAssert($profileCount === 0 && $persistedRunCount === 0,
        'RankingProfile and RankingRun must roll back when idempotency response persistence fails.');
} finally {
    $pdo->exec('DROP TRIGGER IF EXISTS ppam_test_fail_ranking_response');
}

$unrankedMatching = $app->createMatchingRun($projectIdentity['issuer'], $projectIdentity['subject'], [
    'roleAssignmentId' => $role2->roleAssignmentId,
    'requirementProfileId' => $requirements->profileId,
    'requirementProfileVersion' => 1,
    'evaluationInstant' => $evaluationInstant,
], 'unranked-candidate-matching');
appThrows(fn() => $app->startNegotiation($projectIdentity['issuer'], $projectIdentity['subject'], [
    'rankingRunId' => $directRanking['runId'],
    'matchingRunId' => $unrankedMatching['runId'],
], 'unranked-candidate-start'), 'RANKING_CANDIDATE_NOT_SELECTABLE');

$started = $app->startNegotiation(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    ['rankingRunId' => $directRanking['runId'], 'matchingRunId' => $matching['runId']], 'start-negotiation-1',
);
$sessionId = $started['sessionId'];
appAssert($started['status'] === 'OPEN' && $started['rankingRunId'] === $directRanking['runId'], 'Negotiation must pin the selected persisted RankingRun and start OPEN.');
$startedReplay = $app->startNegotiation($projectIdentity['issuer'], $projectIdentity['subject'],
    ['rankingRunId' => $directRanking['runId'], 'matchingRunId' => $matching['runId']], 'start-negotiation-1');
appAssert($startedReplay['status'] === 'OPEN' && $startedReplay['revision'] === 0,
    'Repeated start must replay the original OPEN/0 response after the session has advanced.');

$proposalPayload = ['sessionId' => $sessionId, 'propertyId' => 'p-rate', 'value' => 30, 'expectedPropertyRevision' => 0];
$proposalResponse = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'propose', $proposalPayload, 'rate-propose-1');
appAssert($proposalResponse['revision'] === 1, 'Candidate proposal must persist as event 1.');
$proposalReplay = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'propose', $proposalPayload, 'rate-propose-1');
appAssert($proposalReplay === $proposalResponse, 'Repeated proposal must replay its original response.');
appThrows(fn() => $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'propose',
    ['sessionId' => $sessionId, 'propertyId' => 'p-rate', 'value' => 31, 'expectedPropertyRevision' => 0], 'rate-propose-1'), 'IDEMPOTENCY_CONFLICT');
$proposalRead = $app->getNegotiation($projectIdentity['issuer'], $projectIdentity['subject'], $sessionId);
appAssert(($proposalRead['properties']['p-rate']['activeValue'] ?? null) === 30
    && ($proposalRead['properties']['p-rate']['activeProposerPrincipalId'] ?? null) === $role->participantId
    && ($proposalRead['properties']['p-rate']['activeProposalSequence'] ?? null) === 1,
    'Both parties must be able to read the active proposal value, proposer and event sequence.');

/* A different participant in the same project is not a party to this session. */
appThrows(fn() => $app->getNegotiation(
    $candidate2Identity['issuer'], $candidate2Identity['subject'], $sessionId,
), 'FORBIDDEN');
$eventsBeforeCrossCandidateCommand = count($store->loadNegotiationSession($sessionId)->events);
appThrows(fn() => $app->negotiationCommand(
    $candidate2Identity['issuer'], $candidate2Identity['subject'], 'propose',
    ['sessionId' => $sessionId, 'propertyId' => 'p-rate', 'value' => 29, 'expectedPropertyRevision' => 1],
    'cross-candidate-propose-denied',
), 'FORBIDDEN');
appAssert(count($store->loadNegotiationSession($sessionId)->events) === $eventsBeforeCrossCandidateCommand,
    'A non-party candidate must not append events to another candidate negotiation.');
$session = $app->negotiationCommand($projectIdentity['issuer'], $projectIdentity['subject'], 'accept',
    ['sessionId' => $sessionId, 'propertyId' => 'p-rate', 'proposalRevision' => 1, 'expectedPropertyRevision' => 1], 'rate-accept-1');
$session = $app->negotiationCommand($projectIdentity['issuer'], $projectIdentity['subject'], 'propose',
    ['sessionId' => $sessionId, 'propertyId' => 'p-hours', 'value' => 20, 'expectedPropertyRevision' => 0], 'hours-propose-1');
$session = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'accept',
    ['sessionId' => $sessionId, 'propertyId' => 'p-hours', 'proposalRevision' => 1, 'expectedPropertyRevision' => 1], 'hours-accept-1');
$session = $app->negotiationCommand($projectIdentity['issuer'], $projectIdentity['subject'], 'complete',
    ['sessionId' => $sessionId, 'expectedSessionRevision' => 4], 'complete-1');
appAssert($session['status'] === 'COMPLETE' && $session['revision'] === 5, 'Completion must persist through the real application service.');
$lateProposalReplay = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'propose', $proposalPayload, 'rate-propose-1');
appAssert($lateProposalReplay === $proposalResponse && $lateProposalReplay['revision'] === 1,
    'A delayed retry after later events must replay the original proposal response, not the current session.');

$initialInclusion = $app->getDraftInclusionSnapshot($projectIdentity['issuer'], $projectIdentity['subject'], $sessionId, 1);
appAssert($initialInclusion['revision'] === 1 && $initialInclusion['decisions'] === [], 'New draft version must begin with an empty inclusion snapshot.');
$inclusionPayload = ['sessionId' => $sessionId, 'draftVersion' => 1, 'propertyId' => 'p-language', 'decision' => 'INCLUDE', 'expectedRevision' => 1];
$inclusion = $app->decideDraftInclusion($projectIdentity['issuer'], $projectIdentity['subject'], $inclusionPayload, 'draft-inclusion-language-1');
appAssert($inclusion['revision'] === 2 && count($inclusion['decisions']) === 1
    && $inclusion['decisions'][0]['decision'] === 'INCLUDE' && $inclusion['decisions'][0]['decisionRevision'] === 1,
    'Project-side inclusion must append a provenance-bearing snapshot revision.');
$persistedInclusion = $app->getDraftInclusionSnapshot($projectIdentity['issuer'], $projectIdentity['subject'], $sessionId, 1);
appAssert($persistedInclusion === $inclusion,
    'Persisted draft inclusion snapshot must round-trip its selected draft version, revision, identity and decisions.');
appAssert($app->decideDraftInclusion($projectIdentity['issuer'], $projectIdentity['subject'], $inclusionPayload, 'draft-inclusion-language-1') === $inclusion,
    'Draft inclusion retry must replay the original immutable snapshot.');
$changedInclusionPayload = $inclusionPayload; $changedInclusionPayload['reason'] = 'Different intent';
appThrows(fn() => $app->decideDraftInclusion($projectIdentity['issuer'], $projectIdentity['subject'], $changedInclusionPayload, 'draft-inclusion-language-1'), 'IDEMPOTENCY_CONFLICT');
appThrows(fn() => $app->decideDraftInclusion($candidateIdentity['issuer'], $candidateIdentity['subject'], $inclusionPayload, 'candidate-inclusion-denied'), 'FORBIDDEN');
$staleInclusionPayload = $inclusionPayload; $staleInclusionPayload['expectedRevision'] = 1;
appThrows(fn() => $app->decideDraftInclusion($projectIdentity['issuer'], $projectIdentity['subject'], $staleInclusionPayload, 'draft-inclusion-stale-revision'), 'STATE_CONFLICT');
$draft = $app->composeDraft($projectIdentity['issuer'], $projectIdentity['subject'],
    ['sessionId' => $sessionId, 'draftId' => 'application-draft-1', 'draftVersion' => 1], 'draft-compose-1');
appAssert(($draft['status'] ?? null) === 'COMPLETE', 'Agreement Draft must compose from the persisted negotiation session.');
appAssert(count($draft['terms'] ?? []) === 2, 'Draft must contain both agreed contractual terms.');
appAssert(count($draft['supplemental'] ?? []) === 1 && $draft['supplemental'][0]['propertyId'] === 'p-language'
    && ($draft['draftInclusionSnapshot']['revision'] ?? null) === 2, 'Draft must consume and pin its durable inclusion snapshot.');
appThrows(fn() => $app->decideDraftInclusion($projectIdentity['issuer'], $projectIdentity['subject'],
    ['sessionId' => $sessionId, 'draftVersion' => 1, 'propertyId' => 'p-language', 'decision' => 'EXCLUDE', 'expectedRevision' => 2, 'reason' => 'No longer needed'],
    'draft-inclusion-after-compose'), 'DRAFT_REVISION_ALREADY_COMPOSED');
$versionTwoExclusion = $app->decideDraftInclusion($projectIdentity['issuer'], $projectIdentity['subject'],
    ['sessionId' => $sessionId, 'draftVersion' => 2, 'propertyId' => 'p-language', 'decision' => 'EXCLUDE', 'expectedRevision' => 1, 'reason' => 'Keep outside this draft'],
    'draft-inclusion-language-v2');
appAssert($versionTwoExclusion['revision'] === 2 && $versionTwoExclusion['decisions'][0]['decision'] === 'EXCLUDE',
    'A new draft version must have an independent inclusion lifecycle and explicit exclusion reason.');
$draftV2 = $app->composeDraft($projectIdentity['issuer'], $projectIdentity['subject'],
    ['sessionId' => $sessionId, 'draftId' => 'application-draft-1', 'draftVersion' => 2], 'draft-compose-2');
appAssert(($draftV2['status'] ?? null) === 'COMPLETE' && ($draftV2['supplemental'] ?? []) === [],
    'Explicit exclusion must keep the optional property outside the next draft version.');
$pdo->exec("CREATE TRIGGER ppam_test_fail_inclusion_receipt BEFORE INSERT ON ppam_application_idempotency WHEN NEW.operation='drafts.inclusion.decide' AND NEW.idempotency_key='draft-inclusion-atomic-fail' BEGIN SELECT RAISE(ABORT, 'forced inclusion receipt failure'); END");
try {
    appThrows(fn() => $app->decideDraftInclusion($projectIdentity['issuer'], $projectIdentity['subject'],
        ['sessionId' => $sessionId, 'draftVersion' => 3, 'propertyId' => 'p-language', 'decision' => 'INCLUDE', 'expectedRevision' => 1],
        'draft-inclusion-atomic-fail'), 'PPAM lifecycle persistence conflict.');
    $rolledBackInclusion = $app->getDraftInclusionSnapshot($projectIdentity['issuer'], $projectIdentity['subject'], $sessionId, 3);
    appAssert($rolledBackInclusion['revision'] === 1 && $rolledBackInclusion['decisions'] === [],
        'Inclusion snapshot must roll back when its idempotency receipt cannot be persisted.');
} finally {
    $pdo->exec('DROP TRIGGER IF EXISTS ppam_test_fail_inclusion_receipt');
}
$draftReplay = $app->composeDraft($projectIdentity['issuer'], $projectIdentity['subject'],
    ['sessionId' => $sessionId, 'draftId' => 'application-draft-1', 'draftVersion' => 1], 'draft-compose-1');
appAssert($draftReplay === $draft, 'A repeated draft compose must replay the original immutable draft response.');
appThrows(fn() => $app->composeDraft($projectIdentity['issuer'], $projectIdentity['subject'],
    ['sessionId' => $sessionId, 'draftId' => 'application-draft-1', 'draftVersion' => 2], 'draft-compose-1'), 'IDEMPOTENCY_CONFLICT');
$draftReloaded = $app->getDraft($candidateIdentity['issuer'], $candidateIdentity['subject'], 'application-draft-1', 1);
appAssert($draftReloaded['contentHash'] === $draft['contentHash'], 'Draft read must return the same immutable persisted artifact.');
appThrows(fn() => $app->getDraft(
    $candidate2Identity['issuer'], $candidate2Identity['subject'], 'application-draft-1', 1,
), 'FORBIDDEN');

/* A pre-upgrade raw event key remains replayable after later state transitions. */
$legacyMatching = $app->createMatchingRun(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    [
        'roleAssignmentId' => $role->roleAssignmentId,
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ],
    'legacy-matching-command',
);
$legacyRanking = $app->rankMatchingRuns($projectIdentity['issuer'], $projectIdentity['subject'], [
    'matchingRunIds' => [$legacyMatching['runId']], 'rankingProfile' => $directRankingProfile,
], 'legacy-ranking-command');
$legacyStarted = $app->startNegotiation($projectIdentity['issuer'], $projectIdentity['subject'],
    ['rankingRunId' => $legacyRanking['runId'], 'matchingRunId' => $legacyMatching['runId']], 'legacy-start-command');
$legacySessionId = $legacyStarted['sessionId'];
$legacyOfferPayload = ['sessionId' => $legacySessionId, 'propertyId' => 'p-rate', 'value' => 30, 'expectedPropertyRevision' => 0];
$legacyOffer = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'],
    'propose', $legacyOfferPayload, 'legacy-offer');
appAssert($legacyOffer['revision'] === 1, 'Legacy offer fixture must create event 1.');
$pdo->exec('DROP TRIGGER IF EXISTS ppam_negotiation_events_no_update');
$legacyKeyUpdate = $pdo->prepare("UPDATE ppam_negotiation_events
    SET idempotency_key='legacy-offer',
        payload_json=json_set(payload_json,'$.idempotencyKey','legacy-offer')
    WHERE session_id=? AND sequence=1");
$legacyKeyUpdate->execute([$legacySessionId]);
$legacyKeyUpdate->closeCursor();
// Simulate a pre-ledger legacy event whose application response receipt
// did not exist before the immutable receipt ledger was introduced. The
// no-delete trigger is disabled only for this fixture; separate assertions
// above prove that current receipts cannot be deleted.
$pdo->exec('DROP TRIGGER IF EXISTS ppam_application_idempotency_no_delete');
$deleteCurrentResponse = $pdo->prepare("DELETE FROM ppam_application_idempotency WHERE issuer=? AND subject=? AND operation='negotiations.propose' AND idempotency_key='legacy-offer'");
$deleteCurrentResponse->execute([$candidateIdentity['issuer'], $candidateIdentity['subject']]);
$deleteCurrentResponse->closeCursor();
$pdo->exec(<<<'SQL'
CREATE TRIGGER ppam_application_idempotency_no_delete
BEFORE DELETE ON ppam_application_idempotency
BEGIN SELECT RAISE(ABORT, 'PPAM idempotency receipts are immutable'); END
SQL);
$app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'withdraw',
    ['sessionId' => $legacySessionId, 'propertyId' => 'p-rate', 'expectedPropertyRevision' => 1], 'legacy-withdraw');
$legacyReplay = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'],
    'propose', $legacyOfferPayload, 'legacy-offer');
appAssert($legacyReplay === $legacyOffer && $legacyReplay['revision'] === 1
    && $legacyReplay['properties']['p-rate']['status'] === 'PROPOSED',
    'Legacy replay mismatch: expected=' . var_export($legacyOffer, true) . ' actual=' . var_export($legacyReplay, true));
appThrows(fn() => $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'],
    'propose', ['sessionId' => $legacySessionId, 'propertyId' => 'p-rate', 'value' => 31, 'expectedPropertyRevision' => 0],
    'legacy-offer'), 'IDEMPOTENCY_CONFLICT');


/* Release and checkpoint the direct-test connection before the separate HTTP process writes the same SQLite file. */
appAssert(!$pdo->inTransaction(), 'Direct application tests must not leave an open SQLite transaction.');
$checkpoint = $pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetch(PDO::FETCH_NUM);
appAssert(is_array($checkpoint) && (int) $checkpoint[0] === 0,
    'Direct application tests must release the SQLite WAL before HTTP E2E.');
unset($legacyStored, $legacyBatchUpdate, $app, $store, $disclosures, $identities, $pdo);

/* Full signed HTTP E2E over the same persisted profile and identity fixtures. */
$httpToken = bin2hex(random_bytes(32));
$httpSecret = bin2hex(random_bytes(32));
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($socket === false) throw new RuntimeException('Cannot allocate application HTTP test port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr((string) $address, ':'), 1);
$httpLogPath = $httpDbRoot . '/http-server.log';
$server = proc_open([
    '/usr/bin/env',
    'PPAM_DB_PATH=' . $httpDbPath,
    'PPAM_SERVICE_TOKEN=' . $httpToken,
    'PPAM_IDENTITY_HMAC_SECRET=' . $httpSecret,
    PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t',
    __DIR__ . '/../public', __DIR__ . '/../public/index.php',
], [
    0 => ['pipe', 'r'],
    1 => ['file', '/dev/null', 'a'],
    2 => ['file', $httpLogPath, 'a'],
], $pipes, __DIR__ . '/..');
if (!is_resource($server)) throw new RuntimeException('Cannot start private PPAM application HTTP process.');
fclose($pipes[0]);

try {
    $ready = false;
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, $probeErrno, $probeError, 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    appAssert($ready, 'Signed PPAM application HTTP process did not become ready.');

    $httpCall = static function (string $route, array $payload, string $key, array $identity) use ($port, $httpToken, $httpSecret, $httpLogPath, &$server): array {
        $requestId = sprintf('%s-%s-%s-%s-%s',
            bin2hex(random_bytes(4)), bin2hex(random_bytes(2)),
            bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $envelope = [
            'schema_version' => '1',
            'request_id' => $requestId,
            'verified_identity' => $identity,
            'payload' => $payload,
        ];
        if ($key !== '') $envelope['idempotency_key'] = $key;
        $raw = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = hash_hmac('sha256', $raw, $httpSecret);
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $httpToken,
            'X-Request-Id: ' . $requestId,
            'X-CLM-Signature: sha256=' . $signature,
        ];
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $raw,
            'timeout' => 15,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents('http://127.0.0.1:' . $port . '/internal/v1/' . $route, false, $context);
        if (!is_string($response)) {
            $serverLog = is_file($httpLogPath) ? (string) file_get_contents($httpLogPath) : '';
            $serverStatus = is_resource($server) ? proc_get_status($server) : null;
            throw new RuntimeException('PPAM HTTP request failed; server status: '
                . json_encode($serverStatus) . '; server log: ' . $serverLog);
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $matches) === 1) $status = (int) $matches[1];
        }
        $decoded = is_string($response) ? json_decode($response, true) : null;
        appAssert(is_array($decoded), 'PPAM HTTP response must be valid JSON.');
        appAssert(($decoded['request_id'] ?? null) === $requestId, 'PPAM HTTP response must preserve request correlation.');
        if ($status < 200 || $status >= 300) {
            $serverLog = is_file($httpLogPath) ? (string) file_get_contents($httpLogPath) : '';
            throw new RuntimeException('PPAM HTTP ' . $route . ' failed: ' . ($decoded['error']['code'] ?? 'unknown')
                . '; server log: ' . substr($serverLog, -12000));
        }
        appAssert(($decoded['ok'] ?? false) === true, 'PPAM HTTP operation must return ok=true.');
        return $decoded['data'];
    };

    // The documented 2 MiB transport limit must allow requests larger than
    // the former 64 KiB cap, while rejecting bodies beyond the hard ceiling.
    $largeIdentity = $projectIdentity;
    $largeIdentity['issuer'] = 'https://oversized-issuer.example/' . str_repeat('x', 70 * 1024);
    try {
        $httpCall('matching/get', ['runId' => $matching['runId']], '', $largeIdentity);
        throw new RuntimeException('A large but sub-limit signed request should reach identity resolution.');
    } catch (RuntimeException $error) {
        appAssert(str_contains($error->getMessage(), 'FORBIDDEN'),
            'A request above 64 KiB but below 2 MiB must pass body-size validation and reach identity resolution.');
    }
    try {
        $httpCall('matching/get', [
            'runId' => 'oversized-body-probe',
            'padding' => str_repeat('x', 2 * 1024 * 1024),
        ], '', $projectIdentity);
        throw new RuntimeException('A request larger than 2 MiB must be rejected.');
    } catch (RuntimeException $error) {
        appAssert(str_contains($error->getMessage(), 'INVALID_REQUEST'),
            'A request above the 2 MiB hard body limit must return INVALID_REQUEST.');
    }

    $httpBatch = $httpCall('matching/batch', [
        'roleAssignmentIds' => [$role->roleAssignmentId, $role2->roleAssignmentId],
        'requirementProfileId' => $requirements->profileId,
        'requirementProfileVersion' => 1,
        'evaluationInstant' => $evaluationInstant,
    ], 'legacy-batch-response-001', $projectIdentity);
    appAssert($httpBatch['batchId'] === $legacyBatch['batchId'],
        'HTTP batch retry must replay the persisted batch identity.');
    $httpMatching = $httpBatch['matchingRuns'][0];
    $httpMatching2 = $httpBatch['matchingRuns'][1];
    appAssert(count($httpBatch['matchingRuns']) === 2,
        'Matching batch must resolve both persisted candidate profiles.');
    appAssert($httpMatching['eligibility'] === Eligibility::ELIGIBLE->value
        && $httpMatching2['eligibility'] === Eligibility::ELIGIBLE->value,
        'Batch matching must evaluate both persisted candidate snapshots.');
    appAssert($httpMatching['createdAt'] === $httpMatching2['createdAt'],
        'Batch matching runs must share one server-controlled creation instant.');
    appAssert(($httpMatching['roleAssignmentId'] ?? null) === $role->roleAssignmentId
        && ($httpMatching2['roleAssignmentId'] ?? null) === $role2->roleAssignmentId,
        'Each MatchingRun must pin its own persisted role assignment.');

    $httpRankingPayload = [
        'matchingRunIds' => [$httpMatching['runId'], $httpMatching2['runId']],
        'rankingProfile' => [
            'profileId' => 'http-ranking-profile-1',
            'version' => 1,
            'requirementProfileId' => $requirements->profileId,
            'requirementProfileVersion' => 1,
            'minimumCoverageBasisPoints' => 10000,
            'rules' => [[
                'propertyId' => 'p-language',
                'weight' => 100,
                'matchScoreBasisPoints' => 10000,
                'mismatchScoreBasisPoints' => 0,
                'missingTreatment' => 'SCORE',
                'missingScoreBasisPoints' => 0,
            ]],
        ],
    ];
    $httpRanking = $httpCall('ranking/run', $httpRankingPayload, 'http-ranking-001', $projectIdentity);
    $httpRankingRead = $httpCall('ranking/get', ['runId' => $httpRanking['runId']], '', $projectIdentity);
    appAssert($httpRankingRead['runId'] === $httpRanking['runId']
        && $httpRankingRead['inputSnapshotHash'] === $httpRanking['inputSnapshotHash'],
        'Signed HTTP ranking/get must return the durable RankingRun snapshot.');
    appAssert(count($httpRanking['candidates'] ?? []) === 2
        && ($httpRanking['candidates'][0]['rank'] ?? null) === 1
        && ($httpRanking['candidates'][1]['rank'] ?? null) === 1
        && ($httpRanking['candidates'][0]['status'] ?? null) === 'RANKED'
        && ($httpRanking['candidates'][1]['status'] ?? null) === 'RANKED',
        'HTTP ranking must compare both matching results using the pinned preferred profile property.');
    $httpRankingReplay = $httpCall('ranking/run', $httpRankingPayload, 'http-ranking-001', $projectIdentity);
    appAssert($httpRankingReplay['runId'] === $httpRanking['runId']
        && $httpRankingReplay['inputSnapshotHash'] === $httpRanking['inputSnapshotHash'],
        'Ranking retry with the same idempotency key and payload must replay the immutable result.');
    $differentRankingPayload = $httpRankingPayload;
    $differentRankingPayload['rankingProfile']['profileId'] = 'different-ranking-profile';
    try {
        $httpCall('ranking/run', $differentRankingPayload, 'http-ranking-001', $projectIdentity);
        throw new RuntimeException('Ranking idempotency key must reject a different payload.');
    } catch (RuntimeException $error) {
        appAssert(str_contains($error->getMessage(), 'IDEMPOTENCY_CONFLICT'),
            'Ranking key reuse with a different payload must return IDEMPOTENCY_CONFLICT.');
    }

    $httpStarted = $httpCall('negotiations/start', [
        'rankingRunId' => $httpRanking['runId'],
        'matchingRunId' => $httpMatching['runId'],
    ], 'http-start-001', $projectIdentity);
    $httpSessionId = $httpStarted['sessionId'];
    $httpStartedReplay = $httpCall('negotiations/start', ['rankingRunId' => $httpRanking['runId'], 'matchingRunId' => $httpMatching['runId']], 'http-start-001', $projectIdentity);
    appAssert($httpStartedReplay['status'] === 'OPEN' && $httpStartedReplay['revision'] === 0,
        'HTTP retry of start must replay the original OPEN/0 response after session progress.');
    appAssert($httpStarted['status'] === 'OPEN' && $httpStarted['rankingRunId'] === $httpRanking['runId'], 'HTTP negotiation must pin the selected RankingRun.');

    try {
        $httpCall('negotiations/propose', [
            'sessionId' => $httpSessionId, 'propertyId' => 'p-rate',
            'value' => 31, 'expectedPropertyRevision' => 9,
        ], 'http-propose-stale-001', $candidateIdentity);
        throw new RuntimeException('A stale negotiation property revision must be rejected.');
    } catch (RuntimeException $error) {
        appAssert(str_contains($error->getMessage(), 'STATE_CONFLICT'),
            'A stale expected revision must be exposed through HTTP as STATE_CONFLICT, not DOMAIN_REJECTED.');
    }
    $httpProposalPayload = ['sessionId' => $httpSessionId, 'propertyId' => 'p-rate', 'value' => 30, 'expectedPropertyRevision' => 0];
    $httpProposalResponse = $httpCall('negotiations/propose', $httpProposalPayload, 'http-propose-rate-001', $candidateIdentity);
    // Restart the actual public HTTP process after a committed command. The
    // following read and all later transitions must be reconstructed from SQLite.
    proc_terminate($server);
    proc_close($server);
    $server = proc_open([
        '/usr/bin/env',
        'PPAM_DB_PATH=' . $httpDbPath,
        'PPAM_SERVICE_TOKEN=' . $httpToken,
        'PPAM_IDENTITY_HMAC_SECRET=' . $httpSecret,
        PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t',
        __DIR__ . '/../public', __DIR__ . '/../public/index.php',
    ], [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'a'],
        2 => ['file', $httpLogPath, 'a'],
    ], $restartPipes, __DIR__ . '/..');
    if (!is_resource($server)) throw new RuntimeException('Could not restart private PPAM HTTP process.');
    fclose($restartPipes[0]);
    $restarted = false;
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, $probeErrno, $probeError, 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            $restarted = true;
            break;
        }
        usleep(50000);
    }
    appAssert($restarted, 'PPAM HTTP process did not restart against the existing SQLite database.');
    $httpProposalRead = $httpCall('negotiations/get', ['sessionId' => $httpSessionId], '', $projectIdentity);
    appAssert(($httpProposalRead['properties']['p-rate']['activeValue'] ?? null) === 30
        && ($httpProposalRead['properties']['p-rate']['activeProposerPrincipalId'] ?? null) === $role->participantId
        && ($httpProposalRead['properties']['p-rate']['activeProposalSequence'] ?? null) === 1,
        'HTTP negotiation read must expose the active proposal value, proposer and sequence.');
    $httpRateAccepted = $httpCall('negotiations/accept', [
        'sessionId' => $httpSessionId, 'propertyId' => 'p-rate',
        'proposalRevision' => 1, 'expectedPropertyRevision' => 1,
    ], 'http-accept-rate-001', $projectIdentity);
    appAssert(($httpRateAccepted['properties']['p-rate']['status'] ?? null) === 'AGREED'
        && ($httpRateAccepted['properties']['p-rate']['agreedValue'] ?? null) === 30,
        'HTTP negotiation response must expose the exact agreed contractual value.');
    $httpCall('negotiations/propose', [
        'sessionId' => $httpSessionId, 'propertyId' => 'p-hours',
        'value' => 20, 'expectedPropertyRevision' => 0,
    ], 'http-propose-rate-001', $projectIdentity);
    $httpCall('negotiations/accept', [
        'sessionId' => $httpSessionId, 'propertyId' => 'p-hours',
        'proposalRevision' => 1, 'expectedPropertyRevision' => 1,
    ], 'http-accept-hours-001', $candidateIdentity);
    $httpComplete = $httpCall('negotiations/complete', [
        'sessionId' => $httpSessionId, 'expectedSessionRevision' => 4,
    ], 'http-complete-001', $projectIdentity);
    appAssert($httpComplete['status'] === 'COMPLETE' && $httpComplete['revision'] === 5,
        'HTTP negotiation completion must persist the complete lifecycle.');
    $httpProposalReplay = $httpCall('negotiations/propose', $httpProposalPayload, 'http-propose-rate-001', $candidateIdentity);
    appAssert($httpProposalReplay === $httpProposalResponse && $httpProposalReplay['revision'] === 1,
        'HTTP delayed retry must replay the original proposal response after later events.');

    $httpInclusion = $httpCall('drafts/inclusion/decide', [
        'sessionId' => $httpSessionId, 'draftVersion' => 1, 'propertyId' => 'p-language',
        'decision' => 'INCLUDE', 'expectedRevision' => 1,
    ], 'http-draft-inclusion-001', $projectIdentity);
    appAssert(($httpInclusion['revision'] ?? null) === 2 && ($httpInclusion['decisions'][0]['decision'] ?? null) === 'INCLUDE',
        'Signed HTTP inclusion command must persist the project-side decision.');
    $httpInclusionRead = $httpCall('drafts/inclusion/get', ['sessionId' => $httpSessionId, 'draftVersion' => 1], '', $candidateIdentity);
    appAssert(($httpInclusionRead['hash'] ?? null) === ($httpInclusion['hash'] ?? null),
        'Both authorized principals must read the same immutable inclusion snapshot.');
    $httpDraft = $httpCall('drafts/compose', [
        'sessionId' => $httpSessionId,
        'draftId' => 'http-application-draft-001',
        'draftVersion' => 1,
    ], 'http-draft-compose-001', $projectIdentity);
    appAssert(($httpDraft['status'] ?? null) === 'COMPLETE',
        'HTTP Agreement Draft must be composed from persisted negotiation state.');
    appAssert(count($httpDraft['terms'] ?? []) === 2,
        'HTTP Agreement Draft must include both accepted contractual terms.');
    appAssert(count($httpDraft['supplemental'] ?? []) === 1
        && ($httpDraft['supplemental'][0]['propertyId'] ?? null) === 'p-language'
        && ($httpDraft['draftInclusionSnapshot']['revision'] ?? null) === 2,
        'HTTP draft must pin the durable inclusion snapshot.');
    $httpDraftReplay = $httpCall('drafts/compose', [
        'sessionId' => $httpSessionId,
        'draftId' => 'http-application-draft-001',
        'draftVersion' => 1,
    ], 'http-draft-compose-001', $projectIdentity);
    appAssert($httpDraftReplay === $httpDraft,
        'HTTP retry of draft compose must replay the original draft response.');
    $httpDraftReload = $httpCall('drafts/get', [
        'draftId' => 'http-application-draft-001', 'draftVersion' => 1,
    ], '', $candidateIdentity);
    appAssert(($httpDraftReload['contentHash'] ?? null) === ($httpDraft['contentHash'] ?? null),
        'HTTP draft read must return the same immutable persisted artifact.');

    // A separately provisioned PPAM project administrator may close an open
    // session without impersonating either negotiation principal.
    $adminIdentity = ['issuer' => 'https://id.example/', 'subject' => 'ppam-admin-subject'];
    $adminActorId = 'ppam-admin-actor';
    $adminPdo = new PDO('sqlite:' . $httpDbPath);
    $adminProvisioner = new SqliteIdentityRepository($adminPdo);
    $httpLifecycle = new SqliteLifecycleRepository($adminPdo);
    $adminProvisioner->bindByOperator($adminIdentity['issuer'], $adminIdentity['subject'], $adminActorId,
        $recordedAt, 'bootstrap-operator', 'Provision project administrator identity');
    $adminProvisioner->grantProjectAdmin($adminIdentity['issuer'], $adminIdentity['subject'], $role->projectId,
        'bootstrap-operator', 'Grant PPAM project administration', $recordedAt);
    $adminSession = $httpCall('negotiations/start', [
        'rankingRunId' => $httpRanking['runId'], 'matchingRunId' => $httpMatching['runId'],
    ], 'http-admin-close-start-001', $projectIdentity);
    appAssert($adminSession['status'] === 'OPEN' && $adminSession['revision'] === 0,
        'Administrative closure fixture must start with a fresh open session.');
    try {
        $httpCall('negotiations/admin-close', [
            'sessionId' => $adminSession['sessionId'], 'expectedSessionRevision' => 0,
            'reason' => 'Unauthorized attempt',
        ], 'http-admin-close-denied-001', $candidateIdentity);
        throw new RuntimeException('A participant without PPAM admin grant must not administratively close a session.');
    } catch (RuntimeException $error) {
        appAssert(str_contains($error->getMessage(), 'FORBIDDEN'),
            'Non-admin identity must be denied administrative closure.');
    }
    $adminClosed = $httpCall('negotiations/admin-close', [
        'sessionId' => $adminSession['sessionId'], 'expectedSessionRevision' => 0,
        'reason' => 'Project participation access was revoked; close outstanding negotiation.',
    ], 'http-admin-close-001', $adminIdentity);
    appAssert($adminClosed['status'] === 'CLOSED' && $adminClosed['revision'] === 1,
        'PPAM administrator must close an open session using a distinct administrative event.');
    $adminSessionReload = $httpCall('negotiations/get', ['sessionId' => $adminSession['sessionId']], '', $projectIdentity);
    appAssert($adminSessionReload['status'] === 'CLOSED' && $adminSessionReload['eventCount'] === 1,
        'Administrative closure must persist and be visible in the immutable session event stream.');
    $adminSessionStored = $httpLifecycle->loadNegotiationSession($adminSession['sessionId']);
    $adminEvent = $adminSessionStored->events[0];
    appAssert($adminEvent->type === NegotiationAction::ADMIN_CLOSE
        && $adminEvent->actorId === $adminActorId
        && $adminEvent->principalId === $adminSession['projectPrincipalId'] /* represented principal is recorded separately from admin actor */
        && $adminEvent->authorityReference === 'PPAM_ADMIN'
        && $adminEvent->reason === 'Project participation access was revoked; close outstanding negotiation.',
        'Administrative closure event must retain administrator actor, admin authority marker and reason.');
    $adminCloseReplay = $httpCall('negotiations/admin-close', [
        'sessionId' => $adminSession['sessionId'], 'expectedSessionRevision' => 0,
        'reason' => 'Project participation access was revoked; close outstanding negotiation.',
    ], 'http-admin-close-001', $adminIdentity);
    appAssert($adminCloseReplay === $adminClosed,
        'Administrative close retry must replay the original response.');
    $adminProvisioner->revokeProjectAdmin($adminIdentity['issuer'], $adminIdentity['subject'], $role->projectId,
        'bootstrap-operator', 'Administrator assignment ended', $recordedAt);
    try {
        $httpCall('negotiations/admin-close', [
            'sessionId' => $adminSession['sessionId'], 'expectedSessionRevision' => 0,
            'reason' => 'Retry after admin revocation',
        ], 'http-admin-close-after-revoke-001', $adminIdentity);
        throw new RuntimeException('Revoked PPAM administrator must not retain administrative access.');
    } catch (RuntimeException $error) {
        appAssert(str_contains($error->getMessage(), 'FORBIDDEN'),
            'Revoked PPAM administrator must be denied even on a repeated command.');
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob($httpDbRoot . '/*') ?: [] as $file) @unlink($file);
    @rmdir($httpDbRoot);
}

echo "PPAM signed HTTP application E2E: 12 passed, 0 failed\n";

echo "PPAM application boundary: 10 passed, 0 failed\n";

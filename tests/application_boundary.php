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

$pdo = new PDO('sqlite::memory:');
$store = new SqliteLifecycleRepository($pdo);
$disclosures = new SqliteDisclosureGrantRepository($pdo);
$identities = new SqliteIdentityRepository($pdo);
$app = new PPAMApplicationService($pdo, $store, $disclosures, $identities);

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
    ]);
$store->saveRoleAssignment($role);
$store->saveRequirementProfile($requirements);
$store->saveProfileSnapshot($profile);
$disclosures->appendRevision(new DisclosureGrant(
    'grant-application-1', 1, $role->participantId, $role->projectId, $role->roleAssignmentId,
    ['p-license', 'p-rate', 'p-hours'],
    [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
    $validFrom, null, $role->participantId,
), $recordedAt);

$identities->bind('https://id.example/', 'project-subject', 'project-owner', $recordedAt);
$identities->grantMembership($role->projectId, 'project-owner', 'project-owner', 'PROJECT_PRINCIPAL', $recordedAt);
$identities->bind('https://id.example/', 'candidate-subject', $role->participantId, $recordedAt);
$identities->grantMembership($role->projectId, $role->participantId, $role->participantId, 'PARTICIPANT', $recordedAt);

$projectIdentity = ['issuer' => 'https://id.example/', 'subject' => 'project-subject'];
$candidateIdentity = ['issuer' => 'https://id.example/', 'subject' => 'candidate-subject'];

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

$started = $app->startNegotiation(
    $projectIdentity['issuer'], $projectIdentity['subject'],
    ['matchingRunId' => $matching['runId']], 'start-negotiation-1',
);
$sessionId = $started['sessionId'];
appAssert($started['status'] === 'OPEN', 'Negotiation must start OPEN from the persisted MatchingRun.');

$session = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'propose',
    ['sessionId' => $sessionId, 'propertyId' => 'p-rate', 'value' => 30, 'expectedPropertyRevision' => 0], 'rate-propose-1');
appAssert($session['revision'] === 1, 'Candidate proposal must persist as event 1.');
$session = $app->negotiationCommand($projectIdentity['issuer'], $projectIdentity['subject'], 'accept',
    ['sessionId' => $sessionId, 'propertyId' => 'p-rate', 'proposalRevision' => 1, 'expectedPropertyRevision' => 1], 'rate-accept-1');
$session = $app->negotiationCommand($projectIdentity['issuer'], $projectIdentity['subject'], 'propose',
    ['sessionId' => $sessionId, 'propertyId' => 'p-hours', 'value' => 20, 'expectedPropertyRevision' => 0], 'hours-propose-1');
$session = $app->negotiationCommand($candidateIdentity['issuer'], $candidateIdentity['subject'], 'accept',
    ['sessionId' => $sessionId, 'propertyId' => 'p-hours', 'proposalRevision' => 1, 'expectedPropertyRevision' => 1], 'hours-accept-1');
$session = $app->negotiationCommand($projectIdentity['issuer'], $projectIdentity['subject'], 'complete',
    ['sessionId' => $sessionId, 'expectedSessionRevision' => 4], 'complete-1');
appAssert($session['status'] === 'COMPLETE' && $session['revision'] === 5, 'Completion must persist through the real application service.');

$draft = $app->composeDraft($projectIdentity['issuer'], $projectIdentity['subject'],
    ['sessionId' => $sessionId, 'draftId' => 'application-draft-1', 'draftVersion' => 1], 'draft-compose-1');
appAssert(($draft['status'] ?? null) === 'COMPLETE', 'Agreement Draft must compose from the persisted negotiation session.');
appAssert(count($draft['terms'] ?? []) === 2, 'Draft must contain both agreed contractual terms.');
$draftReloaded = $app->getDraft($candidateIdentity['issuer'], $candidateIdentity['subject'], 'application-draft-1', 1);
appAssert($draftReloaded['contentHash'] === $draft['contentHash'], 'Draft read must return the same immutable persisted artifact.');

echo "PPAM application boundary: 10 passed, 0 failed\n";

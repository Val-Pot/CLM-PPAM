<?php
declare(strict_types=1);

namespace PPAM;

require_once getcwd() . '/bootstrap.php';

const REVIEW4_ISSUER = 'https://review.example/';
const REVIEW4_BUYER = 'buyer';
const REVIEW4_SELLER = 'seller';
const REVIEW4_SINCE = '2020-01-01T00:00:00Z';

function review4_application(\PDO $pdo): PPAMApplicationService {
    return new PPAMApplicationService($pdo, new SqliteLifecycleRepository($pdo),
        new SqliteDisclosureGrantRepository($pdo), new SqliteIdentityRepository($pdo));
}

function review4_seed(\PDO $pdo, ?RequirementProperty $term = null, mixed $value = 30, bool $openSession = true): array {
    $repository = new SqliteLifecycleRepository($pdo);
    $grants = new SqliteDisclosureGrantRepository($pdo);
    $people = new SqliteIdentityRepository($pdo);
    $app = new PPAMApplicationService($pdo, $repository, $grants, $people);
    $term ??= new RequirementProperty(new PropertyDefinition('rate', 1, 'RATE', 'DECIMAL'),
        RequirementLevel::CONTRACTUAL, Comparator::MIN, ['min' => 10], false, true);
    $property = $term->definition->propertyId;
    $repository->saveRoleAssignment(new RoleAssignment('role', 'project', REVIEW4_SELLER, 'template', 1));
    $repository->saveRequirementProfile(new RequirementProfile('profile', 1, 'project', 'template', 1, [$term]));
    $repository->saveProfileSnapshot(new ProfileSnapshot('candidate', 1, ContextType::PARTICIPANT,
        REVIEW4_SELLER, REVIEW4_SELLER, [new PropertyAssignment('a', 1, REVIEW4_SELLER, $property, 1, $value, ContextType::PARTICIPANT,
            REVIEW4_SELLER, REVIEW4_SINCE, null, AssignmentStatus::ACTIVE, 'SELF_DECLARATION', null, REVIEW4_SELLER, REVIEW4_SINCE)]));
    $grants->appendRevision(new DisclosureGrant('grant', 1, REVIEW4_SELLER, 'project', 'role', [$property],
        [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION], REVIEW4_SINCE, null, REVIEW4_SELLER), REVIEW4_SINCE);
    foreach ([REVIEW4_BUYER => 'PROJECT_PRINCIPAL', REVIEW4_SELLER => 'PARTICIPANT'] as $actor => $membership) {
        $people->bind(REVIEW4_ISSUER, $actor, $actor, REVIEW4_SINCE);
        $people->grantMembership('project', $actor, $actor, $membership, REVIEW4_SINCE);
    }
    $match = $app->createMatchingRun(REVIEW4_ISSUER, REVIEW4_BUYER, ['roleAssignmentId' => 'role',
        'requirementProfileId' => 'profile', 'requirementProfileVersion' => 1,
        'evaluationInstant' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)], 'match');
    if (!$openSession) return [$app, null, $match];
    $opened = $app->startNegotiation(REVIEW4_ISSUER, REVIEW4_BUYER, ['matchingRunId' => $match['runId']], 'start');
    return [$app, $opened['sessionId'], $match];
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementReadiness;
use PPAM\CanonicalJson;
use PPAM\Comparator;
use PPAM\DomainException;
use PPAM\Eligibility;
use PPAM\FixedNegotiationClock;
use PPAM\GateConsequence;
use PPAM\LifecycleJsonCodec;
use PPAM\MatchingResult;
use PPAM\NegotiationDisclosureGuard;
use PPAM\NegotiationEngine;
use PPAM\PropertyDefinition;
use PPAM\PropertyMatchResult;
use PPAM\PropertyOutcome;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;

function review5Assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function review5LegacyRequirement(string $bound): RequirementProfile
{
    $data = [
        'profileId' => 'legacy-numeric-profile',
        'version' => 1,
        'projectId' => 'project-review5',
        'roleTemplateId' => 'role-review5',
        'roleTemplateVersion' => 1,
        'properties' => [[
            'definition' => [
                'propertyId' => 'legacy-decimal',
                'version' => 1,
                'code' => 'LEGACY_DECIMAL',
                'valueType' => 'DECIMAL',
                'cardinality' => 'SINGLE',
                'allowedValues' => [],
            ],
            'level' => 'CONTRACTUAL',
            'comparator' => 'MIN',
            'constraint' => ['min' => $bound],
            'evidenceRequired' => false,
            'negotiable' => true,
            'missingEligibility' => 'PENDING',
            'unverifiedEligibility' => 'PENDING',
            'rejectedEligibility' => 'PENDING',
        ]],
    ];
    return LifecycleJsonCodec::requirementProfile(json_encode($data, JSON_THROW_ON_ERROR));
}

foreach ([' 10', '10 ', '1e0001'] as $legacyBound) {
    $profile = review5LegacyRequirement($legacyBound);
    review5Assert(
        PPAM\\DecimalExact::compare(30, $profile->properties[0]->constraint['min']) > 0,
        'Historical whitespace/exponent decimal bound was not readable: ' . $legacyBound,
    );
}

foreach (['+10', '010', '.5', '10.'] as $legacyBound) {
    $profile = review5LegacyRequirement($legacyBound);
    review5Assert(
        PPAM\DecimalExact::compare(30, $profile->properties[0]->constraint['min']) > 0,
        'Historical decimal bound was not readable: ' . $legacyBound,
    );
}

try {
    new RequirementProperty(
        new PropertyDefinition('new-decimal', 1, 'NEW_DECIMAL', 'DECIMAL'),
        RequirementLevel::CONTRACTUAL,
        Comparator::MIN,
        ['min' => '+10'],
        false,
        true,
    );
    throw new RuntimeException('New requirement writes must retain strict decimal notation.');
} catch (DomainException $expected) {
    review5Assert(str_contains($expected->getMessage(), 'exact supported decimal notation'), 'Unexpected strict-write rejection.');
}

$properties = [
    new RequirementProperty(
        new PropertyDefinition('010', 1, 'SECOND_PROPERTY', 'STRING'),
        RequirementLevel::CONTRACTUAL,
        Comparator::EXACT,
        ['value' => 'B'],
        false,
        true,
    ),
    new RequirementProperty(
        new PropertyDefinition('02', 1, 'FIRST_PROPERTY', 'STRING'),
        RequirementLevel::CONTRACTUAL,
        Comparator::EXACT,
        ['value' => 'A'],
        false,
        true,
    ),
];
$requirements = new RequirementProfile('legacy-id-profile', 1, 'project-review5', 'role-review5', 1, $properties);
$numericSorted = $properties;
usort($numericSorted, static fn(RequirementProperty $a, RequirementProperty $b): int =>
    $a->definition->propertyId <=> $b->definition->propertyId
);
$legacyPayload = [
    'profileId' => $requirements->profileId,
    'version' => $requirements->version,
    'projectId' => $requirements->projectId,
    'roleTemplateId' => $requirements->roleTemplateId,
    'roleTemplateVersion' => $requirements->roleTemplateVersion,
    'properties' => $numericSorted,
];
$legacyHash = CanonicalJson::hashLegacy($legacyPayload);
$role = new RoleAssignment('role-assignment-review5', 'project-review5', 'candidate-review5', 'role-review5', 1);
$matchingProperties = [
    new PropertyMatchResult('010', 'SECOND_PROPERTY', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE, 'B', 'DECLARED', PPAM\EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Legacy property.', [], null),
    new PropertyMatchResult('02', 'FIRST_PROPERTY', 1, RequirementLevel::CONTRACTUAL, PropertyOutcome::NEGOTIABLE, 'A', 'DECLARED', PPAM\EvidenceState::NOT_REQUIRED, null, null, 'READY', [], 'Legacy property.', [], null),
];
$matching = new MatchingResult(
    'matching-run-review5',
    '2026-12-30T12:00:00Z',
    '2026-12-30T11:59:00Z',
    str_repeat('a', 64),
    'P1.1',
    Eligibility::ELIGIBLE,
    AgreementReadiness::READY,
    $matchingProperties,
    [],
    [
        'requirementProfile' => ['id' => $requirements->profileId, 'version' => $requirements->version],
        'requirementProfileHash' => $legacyHash,
        'participantId' => $role->participantId,
        'roleAssignmentId' => $role->roleAssignmentId,
        'profileSnapshots' => [],
        'disclosureSnapshotId' => 'disclosure-review5',
        'disclosureGrantRevisions' => [],
    ],
);
$guard = new class implements NegotiationDisclosureGuard {
    public function assertCanStart(MatchingResult $matchingResult, RoleAssignment $roleAssignment, RequirementProfile $requirements, DateTimeImmutable $at): void {}
};
$engine = new NegotiationEngine(
    new FixedNegotiationClock(new DateTimeImmutable('2026-12-30T12:01:00Z')),
    $guard,
);
$session = $engine->startSession('session-review5-legacy-order', 'project-principal-review5', $role, $requirements, $matching);
review5Assert(
    $session->replay()->sessionStatus === PPAM\NegotiationSessionStatus::OPEN,
    'A historical numeric property-ID order must remain readable.',
);

echo "PASS review-5 legacy decimal bounds remain readable while new writes stay strict\n";
echo "PASS review-5 historical numeric property-ID ordering remains compatible\n";

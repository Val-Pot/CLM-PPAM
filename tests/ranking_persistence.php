<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementReadiness;
use PPAM\Eligibility;
use PPAM\EvidenceState;
use PPAM\MissingScoreTreatment;
use PPAM\PropertyMatchResult;
use PPAM\PropertyOutcome;
use PPAM\PropertyScoreRule;
use PPAM\RankingEngine;
use PPAM\RankingProfile;
use PPAM\RankingStatus;
use PPAM\RequirementLevel;
use PPAM\SqliteLifecycleRepository;
use PPAM\MatchingResult;

function rankingPersistenceAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$path = tempnam(sys_get_temp_dir(), 'ppam-ranking-');
if ($path === false) throw new RuntimeException('Cannot create ranking persistence database.');
try {
    $pdo = new PDO('sqlite:' . $path);
    $store = new SqliteLifecycleRepository($pdo);
    $profile = new RankingProfile('ranking-pilot-v1', 1, 'requirements-v1', 1, [
        new PropertyScoreRule('p-preferred', 2, 10000, 0, MissingScoreTreatment::SCORE, 0),
    ], 10000);
    $store->saveRankingProfile($profile);
    $loadedProfile = $store->loadRankingProfile('ranking-pilot-v1', 1);
    rankingPersistenceAssert($loadedProfile->profileId === $profile->profileId, 'RankingProfile did not round-trip.');

    // Exercise the protocol maximum (100 immutable score rules) through the
    // scalar-array canonical persistence path used by the HTTP ranking flow.
    $largeRules = [];
    for ($i = 1; $i <= 100; $i++) {
        $largeRules[] = new PropertyScoreRule(
            'p-preferred-' . $i, $i, 10000, 0, MissingScoreTreatment::SCORE, 0,
        );
    }
    $largeProfile = new RankingProfile('ranking-pilot-100', 1, 'requirements-v1', 1, $largeRules, 10000);
    $store->saveRankingProfile($largeProfile);
    $loadedLargeProfile = $store->loadRankingProfile('ranking-pilot-100', 1);
    rankingPersistenceAssert(
        $loadedLargeProfile->profileId === $largeProfile->profileId
            && count($loadedLargeProfile->rules) === 100,
        '100-rule RankingProfile did not canonically persist and round-trip.',
    );
    echo "PASS canonical persistence of the maximum 100-rule RankingProfile\\n";

    $makeMatching = static function (string $participantId, string $runId, string $roleId, PropertyOutcome $outcome): MatchingResult {
        $property = new PropertyMatchResult(
            'p-preferred', 'PREFERRED_SKILL', 1, RequirementLevel::PREFERRED, $outcome,
            $outcome === PropertyOutcome::MATCH ? 'PHP' : 'Python', 'RESOLVED', EvidenceState::VERIFIED,
            null, null, null, [], 'Ranking persistence fixture.', [], null,
        );
        return new MatchingResult(
            $runId, '2026-12-31T10:00:00Z', '2026-12-31T09:00:00Z', hash('sha256', $participantId),
            'matching-rules-v1', Eligibility::ELIGIBLE, AgreementReadiness::READY, [$property], [],
            [
                'participantId' => $participantId,
                'roleAssignmentId' => $roleId,
                'requirementProfile' => ['id' => 'requirements-v1', 'version' => 1],
                'requirementProfileHash' => str_repeat('a', 64),
            ],
        );
    };

    $store->saveMatchingRun($makeMatching('candidate-A', 'matching-A', 'role-A', PropertyOutcome::MATCH));
    $store->saveMatchingRun($makeMatching('candidate-B', 'matching-B', 'role-B', PropertyOutcome::MISMATCH));

    $ranked = $store->rankAndPersist(
        new RankingEngine(), 'ranking-run-1', '2026-12-31T10:05:00Z',
        'ranking-pilot-v1', 1,
        ['candidate-A' => 'matching-A', 'candidate-B' => 'matching-B'],
    );
    rankingPersistenceAssert($ranked->candidates[0]->participantId === 'candidate-A', 'Persisted ranking order is incorrect.');
    rankingPersistenceAssert($ranked->candidates[0]->scoreBasisPoints === 10000, 'Persisted match score is incorrect.');
    rankingPersistenceAssert($ranked->candidates[1]->scoreBasisPoints === 0, 'Persisted mismatch score is incorrect.');

    $reloaded = $store->loadRankingRun('ranking-run-1');
    rankingPersistenceAssert($reloaded->inputSnapshotHash === $ranked->inputSnapshotHash, 'RankingRun hash changed after reload.');
    rankingPersistenceAssert($reloaded->candidates[0]->rank === 1, 'RankingRun rank did not survive reload.');
    rankingPersistenceAssert($reloaded->candidates[0]->contributions[0]->treatment === 'MATCH_SCORE', 'Ranking contribution did not survive reload.');

    $replay = $store->rankAndPersist(
        new RankingEngine(), 'ranking-run-1', '2026-12-31T10:05:00Z',
        'ranking-pilot-v1', 1,
        ['candidate-A' => 'matching-A', 'candidate-B' => 'matching-B'],
    );
    rankingPersistenceAssert($replay->inputSnapshotHash === $ranked->inputSnapshotHash, 'Exact RankingRun replay was not stable.');

    try {
        $store->rankAndPersist(
            new RankingEngine(), 'ranking-forged-map', '2026-12-31T10:05:00Z',
            'ranking-pilot-v1', 1,
            ['candidate-C' => 'matching-A'],
        );
        throw new RuntimeException('Mismatched participant-to-MatchingRun mapping was accepted.');
    } catch (\PPAM\DomainException $expected) {
        rankingPersistenceAssert(str_contains($expected->getMessage(), 'participant'), 'Unexpected mapping rejection.');
    }

    echo "PASS immutable RankingProfile persistence and typed read-back\n";
    echo "PASS trusted persisted-MatchingRun ranking orchestration\n";
    echo "PASS RankingRun immutable persistence, replay, hash and contribution read-back\n";
    echo "PASS candidate identity substitution rejected before RankingRun creation\n";
} finally {
    unset($store, $pdo);
    @unlink($path);
}

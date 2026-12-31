<?php
declare(strict_types=1);

namespace PPAM;

require_once __DIR__ . '/bridge_fixture.php';

$failures = 0;
foreach ([
    'start' => 'ppam_negotiation_sessions',
    'propose' => 'ppam_negotiation_events',
    'compose' => 'ppam_agreement_drafts',
] as $label => $table) {
    $db = new \PDO('sqlite::memory:');
    [$app, $sid, $match] = review4_seed($db, null, 30, false);
    $repository = new SqliteLifecycleRepository($db);
    $contractual = new RequirementProperty(new PropertyDefinition('rate', 1, 'RATE', 'DECIMAL'),
        RequirementLevel::CONTRACTUAL, Comparator::MIN, ['min' => 10], false, true);
    $preferred = new RequirementProperty(new PropertyDefinition('rank-preference', 1, 'RANK_PREFERENCE', 'STRING'),
        RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'yes'], false, false);
    $repository->saveRequirementProfile(new RequirementProfile('profile-ranked', 1, 'project', 'template', 1,
        [$contractual, $preferred]));
    $repository->saveProfileSnapshot(new ProfileSnapshot('candidate', 2, ContextType::PARTICIPANT,
        REVIEW4_SELLER, REVIEW4_SELLER, [
            new PropertyAssignment('ranked-rate', 1, REVIEW4_SELLER, 'rate', 1, 30, ContextType::PARTICIPANT,
                REVIEW4_SELLER, REVIEW4_SINCE, null, AssignmentStatus::ACTIVE, 'SELF_DECLARATION', null, REVIEW4_SELLER, REVIEW4_SINCE),
            new PropertyAssignment('ranked-preference', 1, REVIEW4_SELLER, 'rank-preference', 1, 'yes', ContextType::PARTICIPANT,
                REVIEW4_SELLER, REVIEW4_SINCE, null, AssignmentStatus::ACTIVE, 'SELF_DECLARATION', null, REVIEW4_SELLER, REVIEW4_SINCE),
        ]));
    $grants = new SqliteDisclosureGrantRepository($db);
    $grants->appendRevision(new DisclosureGrant('grant', 2, REVIEW4_SELLER, 'project', 'role',
        ['rate', 'rank-preference'], [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
        REVIEW4_SINCE, null, REVIEW4_SELLER), gmdate('c'));
    $rankMatching = $app->createMatchingRun(REVIEW4_ISSUER, REVIEW4_BUYER, [
        'roleAssignmentId' => 'role', 'requirementProfileId' => 'profile-ranked', 'requirementProfileVersion' => 1,
        'evaluationInstant' => gmdate('c', time() - 30),
    ], 'matching-ranked');
    $ranking = $app->rankMatchingRuns(REVIEW4_ISSUER, REVIEW4_BUYER, [
        'matchingRunIds' => [$rankMatching['runId']],
        'rankingProfile' => [
            'profileId' => 'review4-atomic-ranking', 'version' => 1,
            'requirementProfileId' => 'profile-ranked', 'requirementProfileVersion' => 1,
            'minimumCoverageBasisPoints' => 1,
            'rules' => [[
                'propertyId' => 'rank-preference', 'weight' => 1,
                'matchScoreBasisPoints' => 10000, 'mismatchScoreBasisPoints' => 0,
                'missingTreatment' => 'SCORE', 'missingScoreBasisPoints' => 0,
            ]],
        ],
    ], 'ranked');
    $start = fn(string $key) => $app->startNegotiation(REVIEW4_ISSUER, REVIEW4_BUYER, [
        'rankingRunId' => $ranking['runId'], 'matchingRunId' => $rankMatching['runId'],
    ], $key);
    if ($label !== 'start') $sid = $start('start-for-fixture')['sessionId'];
    $submit = match ($label) {
        'start' => fn() => $start('additional'),
        'propose' => fn() => $app->negotiationCommand(REVIEW4_ISSUER, REVIEW4_SELLER, 'propose', [
            'sessionId' => $sid, 'propertyId' => 'rate', 'value' => 30,
            'expectedPropertyRevision' => 0,
        ], 'additional'),
        'compose' => fn() => $app->composeDraft(REVIEW4_ISSUER, REVIEW4_BUYER, [
            'sessionId' => $sid, 'draftId' => 'draft', 'draftVersion' => 1,
        ], 'additional'),
    };
    $count = fn(): int => (int) $db->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    $responses = fn(): int => (int) $db->query(
        "SELECT COUNT(*) FROM ppam_application_idempotency WHERE idempotency_key='additional'"
    )->fetchColumn();
    $initial = $count();
    $db->exec("CREATE TEMP TRIGGER reject_test_response BEFORE INSERT ON ppam_application_idempotency
               WHEN NEW.idempotency_key='additional' BEGIN SELECT RAISE(ABORT,'test response fault'); END");
    try {
        $submit();
        throw new \RuntimeException('Expected an injected SQLite write error');
    } catch (DomainException $error) {
        if ($error->getMessage() !== 'PPAM lifecycle persistence conflict.') throw $error;
    } catch (\PDOException $error) {
        if (!str_contains($error->getMessage(), 'test response fault')) throw $error;
    }
    $afterFailure = $count() - $initial;
    $withoutResponse = $responses() === 0;
    $db->exec('DROP TRIGGER temp.reject_test_response');
    $submit();
    $afterRetry = $count() - $initial;
    $ok = $afterFailure === 0 && $withoutResponse && $afterRetry === 1 && $responses() === 1;
    if (!$ok) ++$failures;
    echo $ok ? 'PASS ' : 'FAIL ', 'response rollback ', $label, ' ',
        json_encode(compact('afterFailure', 'withoutResponse', 'afterRetry')), PHP_EOL;
}
exit((int) ($failures > 0));

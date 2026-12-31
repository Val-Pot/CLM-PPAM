<?php
declare(strict_types=1);

namespace PPAM;

require_once __DIR__ . '/bridge_fixture.php';

function review4_offer(string $sid, array $values): array {
    return ['sessionId'=>$sid, 'propertyId'=>'languages', 'value'=>$values, 'expectedPropertyRevision'=>0];
}

if (($argv[1] ?? '') === '--seed') {
    $ordered = ['EN', 'RU'];
    $term = new RequirementProperty(new PropertyDefinition('languages', 1, 'LANGUAGES', 'SET', 'MULTIPLE'),
        RequirementLevel::CONTRACTUAL, Comparator::EXACT, ['value'=>$ordered], false, true);
    [$app,$sid,$match] = review4_seed(new \PDO('sqlite:'.$argv[2]), $term, $ordered);
    $initial = $app->startNegotiation(REVIEW4_ISSUER, REVIEW4_BUYER, ['matchingRunId'=>$match['runId']], 'start');
    if ($initial['revision'] !== 0 || $initial['sessionId'] !== $sid) throw new \RuntimeException('Expected original start');
    $reply = $app->negotiationCommand(REVIEW4_ISSUER, REVIEW4_SELLER, 'propose', review4_offer($sid, explode(',', $argv[3])), 'offer');
    if ($reply['revision'] !== 1) throw new \RuntimeException('Expected proposal');
    $app->negotiationCommand(REVIEW4_ISSUER, REVIEW4_SELLER, 'withdraw', ['sessionId'=>$sid,
        'propertyId'=>'languages','expectedPropertyRevision'=>1], 'withdraw');
    exit(0);
}
$failed = 0;
foreach (['EN,RU','RU,EN'] as $order) {
    $file = tempnam(sys_get_temp_dir(), 'review4-replay-');
    try {
        $child = proc_open([PHP_BINARY, __FILE__, '--seed', $file, $order], [], $pipes, $argv[1]);
        if (!is_resource($child) || proc_close($child) !== 0) throw new \RuntimeException('Cannot initialize previous version');
        $db = new \PDO('sqlite:'.$file);
        $app = review4_application($db);
        $row = $db->query('SELECT session_id,matching_run_id FROM ppam_negotiation_sessions')->fetch(\PDO::FETCH_ASSOC);
        $sid = $row['session_id'];
        try {
            $exact = $app->negotiationCommand(REVIEW4_ISSUER, REVIEW4_SELLER, 'propose', review4_offer($sid, explode(',', $order)), 'offer')['revision'];
        } catch (DomainException $e) {
            $exact = $e->getMessage();
        }
        $start = $app->startNegotiation(REVIEW4_ISSUER, REVIEW4_BUYER, ['matchingRunId'=>$row['matching_run_id']], 'start')['revision'];
        try {
            $app->startNegotiation(REVIEW4_ISSUER, REVIEW4_BUYER,
                ['matchingRunId'=>$row['matching_run_id']], 'unranked-new-start');
            $unrankedStart = 'accepted';
        } catch (DomainException $e) {
            $unrankedStart = $e->getMessage();
        }
        $repository = new SqliteLifecycleRepository($db);
        $contractual = new RequirementProperty(new PropertyDefinition('languages', 1, 'LANGUAGES', 'SET', 'MULTIPLE'),
            RequirementLevel::CONTRACTUAL, Comparator::EXACT, ['value' => ['EN', 'RU']], false, true);
        $preferred = new RequirementProperty(new PropertyDefinition('rank-preference', 1, 'RANK_PREFERENCE', 'STRING'),
            RequirementLevel::PREFERRED, Comparator::EXACT, ['value' => 'yes'], false, false);
        $repository->saveRequirementProfile(new RequirementProfile('profile-ranked', 1, 'project', 'template', 1,
            [$contractual, $preferred]));
        $repository->saveProfileSnapshot(new ProfileSnapshot('candidate', 2, ContextType::PARTICIPANT,
            REVIEW4_SELLER, REVIEW4_SELLER, [
                new PropertyAssignment('ranked-languages', 1, REVIEW4_SELLER, 'languages', 1, ['EN', 'RU'],
                    ContextType::PARTICIPANT, REVIEW4_SELLER, REVIEW4_SINCE, null,
                    AssignmentStatus::ACTIVE, 'SELF_DECLARATION', null, REVIEW4_SELLER, REVIEW4_SINCE),
                new PropertyAssignment('ranked-preference', 1, REVIEW4_SELLER, 'rank-preference', 1, 'yes',
                    ContextType::PARTICIPANT, REVIEW4_SELLER, REVIEW4_SINCE, null,
                    AssignmentStatus::ACTIVE, 'SELF_DECLARATION', null, REVIEW4_SELLER, REVIEW4_SINCE),
            ]));
        $grants = new SqliteDisclosureGrantRepository($db);
        $grants->appendRevision(new DisclosureGrant('grant', 2, REVIEW4_SELLER, 'project', 'role',
            ['languages', 'rank-preference'], [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
            REVIEW4_SINCE, null, REVIEW4_SELLER), gmdate('Y-m-d\\TH:i:s\\Z'));
        $rankMatching = $app->createMatchingRun(REVIEW4_ISSUER, REVIEW4_BUYER, [
            'roleAssignmentId' => 'role',
            'requirementProfileId' => 'profile-ranked',
            'requirementProfileVersion' => 1,
            'evaluationInstant' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 30),
        ], 'matching-after-upgrade');
        $ranking = $app->rankMatchingRuns(REVIEW4_ISSUER, REVIEW4_BUYER, [
            'matchingRunIds' => [$rankMatching['runId']],
            'rankingProfile' => [
                'profileId' => 'review4-ranking-profile',
                'version' => 1,
                'requirementProfileId' => 'profile-ranked',
                'requirementProfileVersion' => 1,
                'minimumCoverageBasisPoints' => 1,
                'rules' => [[
                    'propertyId' => 'rank-preference',
                    'weight' => 1,
                    'matchScoreBasisPoints' => 10000,
                    'mismatchScoreBasisPoints' => 0,
                    'missingTreatment' => 'SCORE',
                    'missingScoreBasisPoints' => 0,
                ]],
            ],
        ], 'rank-after-upgrade');
        $newStart = $app->startNegotiation(REVIEW4_ISSUER, REVIEW4_BUYER, [
            'rankingRunId' => $ranking['runId'],
            'matchingRunId' => $rankMatching['runId'],
        ], 'start-after-upgrade');
        $state = $app->getNegotiation(REVIEW4_ISSUER, REVIEW4_SELLER, $sid);
        $live = $state['revision'];
        $status = $state['properties']['languages']['status'];
        $newStartOk = $newStart['status'] === 'OPEN' && $newStart['revision'] === 0;
        $ok = $exact === 1 && $start === 0 && $unrankedStart === 'RANKING_RUN_REQUIRED'
            && $newStartOk && $live === 2 && $status === 'WITHDRAWN';
        echo $ok ? 'PASS ' : 'FAIL ', 'legacy SET profile replay and ranked new-session boundary ',
            json_encode(compact('order','exact','start','unrankedStart','newStartOk','live','status')), PHP_EOL;
        if (!$ok) ++$failed;
        if ($order === 'EN,RU') {
            $ok = $start === 0 && $live === 2;
            echo $ok ? 'PASS ' : 'FAIL ', 'legacy start replay ', json_encode(compact('start','live','status')), PHP_EOL;
            if (!$ok) ++$failed;
        }
    } finally {
        unset($app,$db);
        foreach ([$file,$file.'-wal',$file.'-shm'] as $f) if (is_file($f)) unlink($f);
    }
}
exit((int) ($failed > 0));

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
    $db = new \\PDO('sqlite::memory:');
    [$app, $sid, $match] = review4_seed($db);
    $submit = match ($label) {
        'start' => fn() => $app->startNegotiation(
            REVIEW4_ISSUER, REVIEW4_BUYER, ['matchingRunId' => $match['runId']], 'additional',
        ),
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
        throw new \\RuntimeException('Expected an injected SQLite write error');
    } catch (DomainException $error) {
        if ($error->getMessage() !== 'PPAM lifecycle persistence conflict.') throw $error;
    } catch (\\PDOException $error) {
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

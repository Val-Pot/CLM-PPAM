<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AgreementDraftComposer;
use PPAM\AgreementDraftResult;
use PPAM\DomainException;
use PPAM\AgreementReadiness;
use PPAM\CompositionRuleSet;
use PPAM\DisclosureResolver;
use PPAM\FixedNegotiationClock;
use PPAM\MatchingEngine;
use PPAM\MatchingInput;
use PPAM\NegotiationEngine;
use PPAM\NegotiationPropertyStatus;
use PPAM\SqliteDisclosureGrantRepository;
use PPAM\SqliteLifecycleRepository;
use PPAM\SqliteNegotiationDisclosureGuard;

$phase = $argv[1] ?? '';
$path = $argv[2] ?? '';
if (!in_array($phase, ['matching', 'start', 'negotiate', 'verify'], true) || $path === '' || !is_file($path)) {
    fwrite(STDERR, "Invalid lifecycle worker arguments.\n");
    exit(2);
}
$pdo = new PDO('sqlite:' . $path);
$disclosures = new SqliteDisclosureGrantRepository($pdo);
$store = new SqliteLifecycleRepository($pdo);

switch ($phase) {
    case 'matching':
        $role = $store->loadRoleAssignment('role-assignment-1');
        $requirements = $store->loadRequirementProfile('requirements-v1', 1);
        $profile = $store->loadProfileSnapshot('candidate-profile-v1', 1);
        $propertyIds = array_map(static fn($p): string => $p->definition->propertyId, $requirements->properties);
        $createdAt = '2026-12-28T09:00:00Z';
        $evaluationInstant = '2026-12-28T08:59:00Z';
        $resolved = (new DisclosureResolver($disclosures))->resolve($role, [$profile], $propertyIds, $evaluationInstant, $createdAt);
        $matching = (new MatchingEngine())->match(new MatchingInput(
            'lifecycle-matching-run-1', $createdAt, $evaluationInstant, $requirements, $role,
            $resolved['projection'], $resolved['disclosureSnapshot'], [],
        ));
        $store->saveMatchingRun($matching);
        if ($matching->eligibility->value !== 'ELIGIBLE') throw new RuntimeException('Persisted profile did not produce ELIGIBLE matching.');
        echo "PASS process 1: persisted profile snapshots produced and stored MatchingRun\n";
        break;

    case 'start':
        $role = $store->loadRoleAssignment('role-assignment-1');
        $requirements = $store->loadRequirementProfile('requirements-v1', 1);
        $matching = $store->loadMatchingRun('lifecycle-matching-run-1');
        $engine = new NegotiationEngine(
            new FixedNegotiationClock(new DateTimeImmutable('2026-12-28T09:30:00Z')),
            new SqliteNegotiationDisclosureGuard($disclosures),
        );
        $session = $store->startAndPersistSession(
            $engine, 'lifecycle-session-1', 'project-owner', $role, $requirements, $matching,
        );
        if ($session->sessionId !== 'lifecycle-session-1') throw new RuntimeException('Negotiation session was not persisted.');
        echo "PASS process 2: current disclosure consent was revalidated and session created atomically\n";
        break;

    case 'negotiate':
        $session = $store->loadNegotiationSession('lifecycle-session-1');
        $engine = new NegotiationEngine(
            new FixedNegotiationClock(new DateTimeImmutable('2026-12-28T09:30:00Z')),
            new SqliteNegotiationDisclosureGuard($disclosures),
        );
        $next = $engine->propose($session, 'p-rate', 30, 'candidate-1', 'candidate-1', 0, 'rate-propose-1');
        $session = $store->appendNegotiationSession($next, 0);
        $next = $engine->accept($session, 'p-rate', 1, 'project-owner', 'project-owner', 1, 'rate-accept-1');
        $session = $store->appendNegotiationSession($next, 1);
        $next = $engine->propose($session, 'p-hours', 20, 'project-owner', 'project-owner', 0, 'hours-propose-1');
        $session = $store->appendNegotiationSession($next, 2);
        $next = $engine->accept($session, 'p-hours', 1, 'candidate-1', 'candidate-1', 1, 'hours-accept-1');
        $session = $store->appendNegotiationSession($next, 3);
        $next = $engine->complete($session, 'project-owner', 'project-owner', 4, 'session-complete-1');
        $session = $store->appendNegotiationSession($next, 4);
        if ($session->replay()->sessionStatus->value !== 'COMPLETE'
            || $session->replay()->properties['p-rate']->status !== NegotiationPropertyStatus::AGREED) {
            throw new RuntimeException('Negotiation state did not survive persisted event replay.');
        }
        $draft = (new AgreementDraftComposer())->compose(
            'lifecycle-draft-1', 1, $session,
            new \PPAM\DraftInclusionSnapshot('lifecycle-inclusion-1', $session->sessionId, 1, []),
            new CompositionRuleSet('lifecycle-composition', 1),
        );
        $store->saveDraft($draft);
        $store->saveDraft($draft); // Exact immutable replay must be idempotent.
        $draftData = get_object_vars($draft);
        $draftData['contentHash'] = str_repeat('0', 64);
        $conflictingDraft = new AgreementDraftResult(...array_values($draftData));
        try {
            $store->saveDraft($conflictingDraft);
            throw new RuntimeException('Conflicting immutable draft version was accepted.');
        } catch (DomainException $error) {
            if ($error->getMessage() !== 'Draft revision already exists with different immutable content.') throw $error;
        }
        echo "PASS process 3: reloaded session completed and immutable draft persisted\n";
        break;

    case 'verify':
        $draft = $store->loadDraft('lifecycle-draft-1', 1);
        if (($draft['status'] ?? null) !== 'COMPLETE' || count($draft['terms'] ?? []) !== 2
            || count($draft['qualifications'] ?? []) !== 1) {
            throw new RuntimeException('Persisted draft failed read-back validation.');
        }
        echo "PASS process 4: draft and its contractual/qualification sections survived a new PHP process\n";
        $pdo->exec('DROP TRIGGER ppam_agreement_drafts_no_update');
        $pdo->exec("UPDATE ppam_agreement_drafts SET payload_json=REPLACE(payload_json, 'lifecycle-draft-1', 'tampered-draft-1') WHERE draft_id='lifecycle-draft-1' AND draft_version=1");
        try {
            $store->loadDraft('lifecycle-draft-1', 1);
            throw new RuntimeException('Tampered persisted draft was accepted.');
        } catch (DomainException $error) {
            if ($error->getMessage() !== 'Persisted agreement draft integrity check failed.') throw $error;
        }
        echo "PASS process 4: persisted draft payload tampering is detected and rejected\\n";

        // Upgrade a legacy draft table that predates payload_hash.
        $legacyPdo = new PDO('sqlite::memory:');
        $legacyPdo->exec("CREATE TABLE ppam_negotiation_sessions (session_id TEXT PRIMARY KEY, matching_run_id TEXT NOT NULL, context_json TEXT NOT NULL, context_hash TEXT NOT NULL)");
        $legacyPdo->exec("INSERT INTO ppam_negotiation_sessions VALUES ('legacy-session','legacy-run','{}','legacy-context')");
        $legacyPdo->exec("CREATE TABLE ppam_agreement_drafts (draft_id TEXT NOT NULL,draft_version INTEGER NOT NULL,session_id TEXT NOT NULL,content_hash TEXT NOT NULL,payload_json TEXT NOT NULL,PRIMARY KEY(draft_id,draft_version),FOREIGN KEY(session_id) REFERENCES ppam_negotiation_sessions(session_id))");
        $legacyHash = str_repeat('a', 64);
        $legacyJson = json_encode(['draftId'=>'legacy-draft','draftVersion'=>1,'sessionId'=>'legacy-session','contentHash'=>$legacyHash,'status'=>'COMPLETE'], JSON_THROW_ON_ERROR);
        $legacyInsert = $legacyPdo->prepare('INSERT INTO ppam_agreement_drafts VALUES(?,?,?,?,?)');
        $legacyInsert->execute(['legacy-draft',1,'legacy-session',$legacyHash,$legacyJson]);
        $legacyStore = new \\PPAM\\SqliteLifecycleRepository($legacyPdo);
        $legacyDraft = $legacyStore->loadDraft('legacy-draft', 1);
        if (($legacyDraft['draftId'] ?? null) !== 'legacy-draft') throw new RuntimeException('Legacy draft migration did not preserve the draft.');
        try {
            $legacyPdo->exec("UPDATE ppam_agreement_drafts SET payload_json='{}' WHERE draft_id='legacy-draft'");
            throw new RuntimeException('Migrated legacy draft was not made immutable.');
        } catch (\\PDOException $error) {
            // Expected: immutable trigger blocks the update.
        }
        echo "PASS process 4: legacy draft rows are sealed and remain immutable after upgrade\\n";
        break;        break;
}

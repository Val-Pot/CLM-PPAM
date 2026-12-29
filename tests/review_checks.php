<?php
declare(strict_types=1);
namespace PPAM;

require_once getcwd() . '/bootstrap.php';

const START = '2026-01-01T00:00:00Z';
const REVIEW = '2026-01-02T00:00:00Z';
const NOW = '2026-01-03T00:00:00Z';

function assessment(RequirementProperty $req, mixed $value, array $grantIds = ['grant-1'], string $participant = 'candidate', string $roleSuffix = ''): array {
    $def = $req->definition;
    $role = new RoleAssignment('role-assignment-' . $participant . $roleSuffix, 'project', $participant, 'template', 1);
    $requirements = new RequirementProfile('profile', $def->version, 'project', 'template', 1, [$req]);
    $assignment = new PropertyAssignment('assignment-' . $def->version, 1, $participant, $def->propertyId, $def->version, $value, ContextType::PARTICIPANT, $participant, START, null);
    $profile = new ProfileSnapshot('candidate-profile', $def->version, ContextType::PARTICIPANT, $participant, $participant, [$assignment]);
    $grants = array_map(fn($id) => new DisclosureGrant($id, 1, $participant, 'project', null, [$def->propertyId],
        [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION], START, null, $participant), $grantIds);
    $disclosure = new DisclosureSnapshot('grants', $grants);
    $projection = (new DisclosureProjector())->project($role, [$profile], $disclosure, [$def->propertyId], NOW, NOW);
    $evidence = $req->evidenceRequired ? [new EvidenceRecord('proof-' . $value, 1, $assignment->assignmentId, 1, $def->propertyId, EvidenceState::VERIFIED,
        'example://pinned', str_repeat('b', 64), $participant, START, 'verifier', REVIEW, null, 'verify-1')] : [];
    $input = new MatchingInput('match-' . $def->version, NOW, NOW, $requirements, $role, $projection, $disclosure, $evidence);
    return [$role, $requirements, (new MatchingEngine())->match($input)];
}

function rate(int $version = 1, bool $requireProof = true): RequirementProperty {
    return new RequirementProperty(new PropertyDefinition('rate', $version, 'RATE', 'INTEGER'),
        RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], $requireProof, true);
}
function agree(NegotiationEngine $engine, int $amount): NegotiationSession {
    $s = $engine->startSession('first', 'owner', ...assessment(rate(), 30));
    $s = $engine->propose($s, 'rate', $amount, 'candidate', 'candidate', 0, 'propose');
    $s = $engine->accept($s, 'rate', 1, 'owner', 'owner', 1, 'accept');
    return $engine->complete($s, 'owner', 'owner', 2, 'complete');
}
function composeFor(NegotiationSession $s): AgreementDraftResult {
    return (new AgreementDraftComposer())->compose('draft', 1, $s,
        new DraftInclusionSnapshot('inc', $s->sessionId, 1, []), new CompositionRuleSet('compose',1));
}

function check(string $name, callable $probe): void {
    global $failures;
    try { [$success, $data] = $probe(); }
    catch (\Throwable $e) { $success = false; $data = get_class($e) . ' ' . $e->getMessage(); }
    if (!$success) $failures++;
    echo $success ? 'PASS ' : 'FAIL ', $name, ' ', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
}

$failures = 0;
$guard = new class implements NegotiationDisclosureGuard {
    public function assertCanStart(MatchingResult $matchingResult, RoleAssignment $roleAssignment,
        RequirementProfile $requirements, \DateTimeImmutable $at): void {}
};
$engine = new NegotiationEngine(new FixedNegotiationClock(new \DateTimeImmutable(NOW)), $guard);

foreach ([30,35] as $amount) {
    check("P1 draft-profile-30-agreed-$amount", function () use ($engine,$amount) {
        $s = agree($engine, $amount);
        $draft = composeFor($s);
        $t = $draft->terms[0] ?? null;
        $data = [$draft->status, $s->matchingResult->properties[0]->resolvedValue, $t?->value,
            $t?->valueOrigin, $t?->sourceAssignment['assignmentId'] ?? null, $t?->evidence['evidenceId'] ?? null,
            $t?->evidence['assignmentId'] ?? null];
        $ok = $amount === 30
            ? ($draft->status === AgreementDraftStatus::COMPLETE && $t?->value === 30
                && $t?->sourceAssignment['assignmentId'] === 'assignment-1'
                && $t?->evidence['evidenceId'] === 'proof-30'
                && $t?->evidence['assignmentId'] === 'assignment-1')
            : ($draft->status === AgreementDraftStatus::INCOMPLETE && $t === null);
        return [$ok, $data];
    });
}

check('P2 set-exact-equal', function () {
    $req = new RequirementProperty(new PropertyDefinition('languages', 1, 'LANGUAGES', 'SET', 'MULTIPLE'),
        RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => ['RU','EN']]);
    $m = assessment($req, ['RU','EN'])[2];
    return [$m->eligibility === Eligibility::ELIGIBLE && $m->properties[0]->outcome === PropertyOutcome::MATCH,
        [$req->constraint['value'], $m->properties[0]->resolvedValue, $m->properties[0]->outcome, $m->eligibility]];
});

check('P2 SET proposal order is canonical through negotiation', function () use ($engine) {
    $req = new RequirementProperty(new PropertyDefinition('languages', 1, 'LANGUAGES', 'SET', 'MULTIPLE'),
        RequirementLevel::CONTRACTUAL, Comparator::EXACT, ['value' => ['RU','EN']], false, true);
    $s = $engine->startSession('set-order', 'owner', ...assessment($req, ['RU','EN']));
    $s = $engine->propose($s, 'languages', ['EN','RU'], 'candidate', 'candidate', 0, 'set-propose');
    $s = $engine->accept($s, 'languages', 1, 'owner', 'owner', 1, 'set-accept');
    $s = $engine->complete($s, 'owner', 'owner', 2, 'set-complete');
    $draft = composeFor($s);
    return [$draft->status === AgreementDraftStatus::COMPLETE
        && $s->events[0]->value === ['EN','RU']
        && $draft->terms[0]->value === ['EN','RU'], [$s->events[0]->value, $draft->status]];
});

check('P3 INTEGER rejects fractional exact constraint before persistence', function () {
    try {
        new RequirementProperty(new PropertyDefinition('number', 1, 'NUMBER', 'INTEGER'),
            RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 30.0]);
    } catch (DomainException $error) {
        return [true, $error->getMessage()];
    }
    return [false, 'INTEGER accepted 30.0'];
});

check('P3 DECIMAL distinguishes adjacent large integer values', function () {
    $req = new RequirementProperty(new PropertyDefinition('number', 1, 'NUMBER', 'DECIMAL'),
        RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 9007199254740992]);
    $m = assessment($req, 9007199254740993)[2];
    return [$m->eligibility === Eligibility::INELIGIBLE && $m->properties[0]->outcome === PropertyOutcome::MISMATCH,
        [$m->properties[0]->outcome, $m->eligibility]];
});

check('P3 DECIMAL canonical decimal string equals numeric value', function () {
    return [DecimalExact::equals('30.50', 30.5), DecimalExact::equals('30.50', 30.5)];
});
check('P3 DECIMAL compares large exact integer strings without float conversion', function () {
    return [DecimalExact::compare('9007199254740993', '9007199254740992') === 1,
        DecimalExact::compare('9007199254740993', '9007199254740992')];
});
check('P3 DECIMAL rejects imprecise float before persistence', function () {
    return [!DecimalExact::isSupported(9007199254740992.0), DecimalExact::isSupported(9007199254740992.0)];
});
check('P2 associative SET proposal is rejected before sorting', function () use ($engine) {
    $req = new RequirementProperty(new PropertyDefinition('languages', 1, 'LANGUAGES', 'SET', 'MULTIPLE'),
        RequirementLevel::CONTRACTUAL, Comparator::EXACT, ['value' => ['EN','RU']], false, true);
    $s = $engine->startSession('set-map-rejected', 'owner', ...assessment($req, ['EN','RU']));
    try {
        $engine->propose($s, 'languages', ['first' => 'EN', 'second' => 'RU'],
            'candidate', 'candidate', 0, 'set-map');
    } catch (DomainException $e) {
        return [true, $e->getMessage()];
    }
    return [false, 'Associative SET was accepted as a list'];
});

check('P3 DECIMAL rejects imprecise large float inputs before hashing or persistence', function () {
    try {
        $req = new RequirementProperty(new PropertyDefinition('number', 1, 'NUMBER', 'DECIMAL'),
            RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 9007199254740992]);
        assessment($req, 9007199254740992.0);
    } catch (DomainException $error) {
        return [true, $error->getMessage()];
    }
    return [false, 'Imprecise float was accepted'];
});

check('P5 numeric-looking grant IDs have bytewise stable snapshot hashes', function () {
    $a = assessment(rate(), 30, ['42','042'])[2];
    $b = assessment(rate(), 30, ['042','42'])[2];
    return [$a->inputSnapshotHash === $b->inputSnapshotHash, [$a->inputSnapshotHash, $b->inputSnapshotHash]];
});

check('P6 mismatched numeric participant key is rejected', function () {
    $req = new RequirementProperty(new PropertyDefinition('rate', 1, 'RATE', 'INTEGER'),
        RequirementLevel::PREFERRED, Comparator::MIN, ['min' => 5]);
    $match = assessment($req, 30, ['grant-1'], '42')[2];
    $profile = new RankingProfile('ranking-key', 1, 'profile', 1,
        [new PropertyScoreRule('rate', 1, 10000, 0, MissingScoreTreatment::SCORE, 0)], 10000);
    try {
        (new RankingEngine())->rank('ranking-key', NOW, $profile, [43 => $match]);
    } catch (DomainException $error) {
        return [true, $error->getMessage()];
    }
    return [false, 'Mismatched participant key was accepted.'];
});

check('P2 SET proposal order survives SQLite reload', function () {
    $db = new \PDO('sqlite::memory:');
    $store = new SqliteLifecycleRepository($db);
    $grants = new SqliteDisclosureGrantRepository($db);
    $req = new RequirementProperty(new PropertyDefinition('languages', 1, 'LANGUAGES', 'SET', 'MULTIPLE'),
        RequirementLevel::CONTRACTUAL, Comparator::EXACT, ['value' => ['RU','EN']], false, true);
    $role = new RoleAssignment('role-set', 'project', 'candidate', 'template', 1);
    $requirements = new RequirementProfile('set-profile', 1, 'project', 'template', 1, [$req]);
    $assignment = new PropertyAssignment('assignment-set', 1, 'candidate', 'languages', 1, ['RU','EN'],
        ContextType::PARTICIPANT, 'candidate', START, null);
    $profile = new ProfileSnapshot('profile-set', 1, ContextType::PARTICIPANT, 'candidate', 'candidate', [$assignment]);
    $store->saveRoleAssignment($role);
    $store->saveRequirementProfile($requirements);
    // Simulate an immutable pre-upgrade payload whose SET list retained its
    // original order. Its content hash must continue to verify after upgrade.
    $legacyJson = LifecycleJsonCodec::encode($requirements);
    if (!str_contains($legacyJson, '["EN","RU"]')) throw new RuntimeException('Expected canonical SET fixture not found.');
    $legacyJson = str_replace('["EN","RU"]', '["RU","EN"]', $legacyJson);
    $db->exec('DROP TRIGGER IF EXISTS ppam_requirement_profiles_no_update');
    $legacyUpdate = $db->prepare('UPDATE ppam_requirement_profiles SET payload_json=?,content_hash=? WHERE profile_id=? AND version=?');
    $legacyUpdate->execute([$legacyJson, hash('sha256', $legacyJson), $requirements->profileId, $requirements->version]);
    $store->saveProfileSnapshot($profile);
    $grants->appendRevision(new DisclosureGrant('grant-set', 1, 'candidate', 'project', null,
        ['languages'], [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION], START, null, 'candidate'), START);
    $resolved = (new DisclosureResolver($grants))->resolve($role, [$profile], ['languages'], NOW, NOW);
    $matching = (new MatchingEngine())->match(new MatchingInput('match-set', NOW, NOW, $requirements, $role,
        $resolved['projection'], $resolved['disclosureSnapshot'], []));
    $store->saveMatchingRun($matching);
    $engine = new NegotiationEngine(new FixedNegotiationClock(new \DateTimeImmutable(NOW)),
        new SqliteNegotiationDisclosureGuard($grants));
    $session = $store->startAndPersistSession($engine, 'session-set', 'owner', $role, $requirements, $matching);
    $session = $store->appendNegotiationSession($engine->propose($session, 'languages', ['EN','RU'],
        'candidate', 'candidate', 0, 'set-proposal'), 0);
    $session = $store->appendNegotiationSession($engine->accept($session, 'languages', 1,
        'owner', 'owner', 1, 'set-accept'), 1);
    $session = $store->appendNegotiationSession($engine->complete($session, 'owner', 'owner', 2, 'set-complete'), 2);
    $reloaded = $store->loadNegotiationSession('session-set');
    $before = composeFor($session);
    $after = composeFor($reloaded);
    return [$before->status === AgreementDraftStatus::COMPLETE && $after->status === AgreementDraftStatus::COMPLETE
        && $before->contentHash === $after->contentHash,
        [$session->events[0]->value, $reloaded->events[0]->value, $before->contentHash, $after->contentHash]];
});

check('P6 one participant cannot occupy multiple role-assignment ranks', function () {
    $req = new RequirementProperty(new PropertyDefinition('rate', 1, 'RATE', 'INTEGER'),
        RequirementLevel::PREFERRED, Comparator::MIN, ['min' => 5]);
    $first = assessment($req, 30, ['grant-1'], '42', '-A')[2];
    $second = assessment($req, 20, ['grant-1'], '42', '-B')[2];
    $profile = new RankingProfile('ranking-duplicate', 1, 'profile', 1,
        [new PropertyScoreRule('rate', 1, 10000, 0, MissingScoreTreatment::SCORE, 0)], 10000);
    try {
        (new RankingEngine())->rank('ranking-duplicate', NOW, $profile, ['42' => $first, 'other' => $second]);
    } catch (DomainException $error) {
        return [true, $error->getMessage()];
    }
    return [false, 'The same participant was ranked twice.'];
});

check('P3 integer-exact-unequal', function () {
    $req = new RequirementProperty(new PropertyDefinition('number', 1, 'NUMBER', 'INTEGER'),
        RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 9007199254740992]);
    $m = assessment($req, 9007199254740993)[2];
    return [$m->eligibility === Eligibility::INELIGIBLE && $m->properties[0]->outcome === PropertyOutcome::MISMATCH,
        [$req->constraint['value'], $m->properties[0]->resolvedValue, $m->properties[0]->outcome, $m->eligibility]];
});
check('P3 integer-exact-contractual-unequal', function () use ($engine) {
    $req = new RequirementProperty(new PropertyDefinition('number', 1, 'NUMBER', 'INTEGER'),
        RequirementLevel::CONTRACTUAL, Comparator::EXACT, ['value' => 9007199254740992], false, true);
    $s = $engine->startSession('integers', 'owner', ...assessment($req, 9007199254740992));
    try { $s = $engine->propose($s, 'number', 9007199254740993, 'candidate', 'candidate', 0, 'propose'); }
    catch (DomainException $e) { return [true, $e->getMessage()]; }
    $s = $engine->accept($s, 'number', 1, 'owner', 'owner', 1, 'accept');
    $s = $engine->complete($s, 'owner', 'owner', 2, 'complete');
    $draft = composeFor($s);
    return [false, [$req->constraint['value'], $draft->terms[0]->value, $s->replay()->properties['number']->status, $draft->status]];
});
check('P4 old-term-new-definition', function () use ($engine) {
    $prior = agree($engine, 30);
    [$role,$requirements,$match] = assessment(rate(2),30);
    $s = $engine->startSession('second','owner',$role,$requirements,$match,[],$prior);
    try { $s = $engine->reproposePriorTerm($s, $prior, 'rate', 'candidate', 'candidate', 0, 'repropose'); }
    catch (DomainException $e) { return [true, $e->getMessage()]; }
    return [false, [$prior->requirements->properties[0]->definition->version,
        $s->requirements->properties[0]->definition->version, $s->replay()->properties['rate']->status]];
});
foreach ([['grant-1','grant-2'],['grant-1','grant-10']] as $grants) {
    check('P5 grants ' . implode(' + ', $grants), function () use ($grants) {
        $actual = assessment(rate(),30,$grants)[2]->properties[0]->outcome;
        return [$actual === PropertyOutcome::MATCH, $actual];
    });
}
foreach (['participant-42', '42'] as $participant) {
    check("P6 rank string ID $participant", function () use ($participant) {
        $req = new RequirementProperty(new PropertyDefinition('rate', 1, 'RATE', 'INTEGER'),
            RequirementLevel::PREFERRED, Comparator::MIN, ['min'=>5]);
        $m = assessment($req, 30, ['grant-1'], $participant)[2];
        $profile = new RankingProfile('ranking',1,'profile',1,
            [new PropertyScoreRule('rate',1,10000,0,MissingScoreTreatment::EXCLUDE)],10000);
        $actual = (new RankingEngine())->rank('rank',NOW,$profile,[$participant=>$m])->candidates[0];
        return [$actual->status === RankingStatus::RANKED && $actual->participantId === $participant, $actual->status];
    });
}
check('P3 DECIMAL scientific-notation bounds remain exact across SQLite reload', function () {
    $requirement = new RequirementProperty(
        new PropertyDefinition('rate', 1, 'RATE', 'DECIMAL'),
        RequirementLevel::CONTRACTUAL,
        Comparator::MIN,
        ['min' => '1e1'],
        false,
        true,
    );
    $db = new \PDO('sqlite::memory:');
    $store = new SqliteLifecycleRepository($db);
    $profile = new RequirementProfile('scientific-bound', 1, 'project', 'template', 1, [$requirement]);
    $store->saveRequirementProfile($profile);
    $reloaded = $store->loadRequirementProfile('scientific-bound', 1);
    $matching = assessment($reloaded->properties[0], 10)[2];
    $ok = DecimalExact::compare($reloaded->properties[0]->constraint['min'], '10.0') === 0
        && $matching->eligibility === Eligibility::ELIGIBLE
        && $matching->properties[0]->outcome === PropertyOutcome::MATCH
        && !DecimalExact::isSupported('1e257');
    return [$ok, [$reloaded->properties[0]->constraint['min'], $matching->eligibility,
        $matching->properties[0]->outcome, DecimalExact::isSupported('1e257')]];
});

check('P6 numeric-string property ID remains a string at disclosure authorization', function () {
    $requirement = new RequirementProperty(
        new PropertyDefinition('42', 1, 'NUMERIC_PROPERTY_ID', 'DECIMAL'),
        RequirementLevel::CONTRACTUAL,
        Comparator::MIN,
        ['min' => 10],
        false,
        true,
    );
    [$role, $requirements, $matching] = assessment($requirement, 30, ['grant-42']);
    $db = new \PDO('sqlite::memory:');
    $grants = new SqliteDisclosureGrantRepository($db);
    $grants->appendRevision(new DisclosureGrant(
        'grant-42', 1, 'candidate', 'project', null, ['42'],
        [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION], START, null, 'candidate',
    ), START);
    $engine = new NegotiationEngine(
        new FixedNegotiationClock(new \DateTimeImmutable(NOW)),
        new SqliteNegotiationDisclosureGuard($grants),
    );
    $session = $engine->startSession('numeric-property-id', 'owner', $role, $requirements, $matching);
    return [$session->sessionId === 'numeric-property-id', $session->sessionId];
});

check('P3 DECIMAL numeric and canonical string offers retain verified evidence', function () {
    $db = new \PDO('sqlite::memory:');
    $store = new SqliteLifecycleRepository($db);
    $grants = new SqliteDisclosureGrantRepository($db);
    $requirement = new RequirementProperty(
        new PropertyDefinition('rate', 1, 'RATE', 'DECIMAL'),
        RequirementLevel::CONTRACTUAL,
        Comparator::EXACT,
        ['value' => '30.50'],
        true,
        true,
    );
    $role = new RoleAssignment('decimal-evidence-role', 'project', 'candidate', 'template', 1);
    $requirements = new RequirementProfile('decimal-evidence-profile', 1, 'project', 'template', 1, [$requirement]);
    $assignment = new PropertyAssignment('decimal-evidence-assignment', 1, 'candidate', 'rate', 1, 30.5,
        ContextType::PARTICIPANT, 'candidate', START, null);
    $profile = new ProfileSnapshot('decimal-evidence-profile-snapshot', 1, ContextType::PARTICIPANT,
        'candidate', 'candidate', [$assignment]);
    $store->saveProfileSnapshot($profile);
    $store->saveRequirementProfile($requirements);
    $store->saveRoleAssignment($role);
    $grants->appendRevision(new DisclosureGrant('decimal-evidence-grant', 1, 'candidate', 'project', null,
        ['rate'], [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION], START, null, 'candidate'), START);
    $resolved = (new DisclosureResolver($grants))->resolve($role, [$profile], ['rate'], NOW, NOW);
    $evidence = new EvidenceRecord('decimal-evidence-proof', 1, 'decimal-evidence-assignment', 1, 'rate',
        EvidenceState::VERIFIED, 'example://proof', str_repeat('b', 64), 'candidate', START,
        'verifier', REVIEW, null, 'decimal-evidence-verification');
    $matching = (new MatchingEngine())->match(new MatchingInput('decimal-evidence-match', NOW, NOW,
        $requirements, $role, $resolved['projection'], $resolved['disclosureSnapshot'], [$evidence]));
    $store->saveMatchingRun($matching);
    $engine = new NegotiationEngine(new FixedNegotiationClock(new \DateTimeImmutable(NOW)),
        new SqliteNegotiationDisclosureGuard($grants));
    $outcomes = [];
    foreach ([30.5, '30.50'] as $index => $offer) {
        $sessionId = 'decimal-evidence-session-' . $index;
        $session = $store->startAndPersistSession($engine, $sessionId, 'owner', $role, $requirements, $matching);
        $session = $store->appendNegotiationSession(
            $engine->propose($session, 'rate', $offer, 'candidate', 'candidate', 0, 'decimal-propose-' . $index), 0,
        );
        $session = $store->appendNegotiationSession(
            $engine->accept($session, 'rate', 1, 'owner', 'owner', 1, 'decimal-accept-' . $index), 1,
        );
        $session = $store->appendNegotiationSession(
            $engine->complete($session, 'owner', 'owner', 2, 'decimal-complete-' . $index), 2,
        );
        $draft = composeFor($store->loadNegotiationSession($sessionId));
        $outcomes[] = [$draft->status, $draft->terms[0]->evidence['evidenceId'] ?? null];
    }
    $ok = $matching->properties[0]->outcome === PropertyOutcome::MATCH
        && $outcomes === [
            [AgreementDraftStatus::COMPLETE, 'decimal-evidence-proof'],
            [AgreementDraftStatus::COMPLETE, 'decimal-evidence-proof'],
        ];
    return [$ok, $outcomes];
});

check('P2 canonical command hash is stable for scalar acceptance payloads', function () {
    $payload = [
        'propertyId' => 'p-hours',
        'proposalRevision' => 1,
        'expectedPropertyRevision' => 1,
    ];
    $reversed = array_reverse($payload, true);
    $first = CanonicalJson::hash($payload);
    $second = CanonicalJson::hash($reversed);
    return [$first === $second && strlen($first) === 64, [$first, $second]];
});

check('P6 numeric-looking SET/property IDs start in either supplied order', function () {
    $results = [];
    foreach ([['02', '010'], ['010', '02']] as $index => $ids) {
        $db = new \PDO('sqlite::memory:');
        $store = new SqliteLifecycleRepository($db);
        $grants = new SqliteDisclosureGrantRepository($db);
        $role = new RoleAssignment('numeric-order-role-' . $index, 'project', 'candidate', 'template', 1);
        $terms = [];
        $assignments = [];
        foreach ($ids as $position => $id) {
            $terms[] = new RequirementProperty(
                new PropertyDefinition($id, 1, 'PROPERTY_' . $id, 'STRING'),
                RequirementLevel::CONTRACTUAL,
                Comparator::EXACT,
                ['value' => 'v' . $position],
                false,
                true,
            );
            $assignments[] = new PropertyAssignment('assignment-' . $id, 1, 'candidate', $id, 1, 'v' . $position,
                ContextType::PARTICIPANT, 'candidate', START, null);
        }
        $requirements = new RequirementProfile('numeric-order-profile-' . $index, 1, 'project', 'template', 1, $terms);
        $profile = new ProfileSnapshot('numeric-order-candidate-' . $index, 1, ContextType::PARTICIPANT,
            'candidate', 'candidate', $assignments);
        $grant = new DisclosureGrant('numeric-order-grant-' . $index, 1, 'candidate', 'project', null, $ids,
            [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION], START, null, 'candidate');
        $snapshot = new DisclosureSnapshot('numeric-order-snapshot-' . $index, 1, [$grant], START, null);
        $projection = (new DisclosureProjector())->project($role, [$profile], $snapshot, $ids, NOW, NOW);
        $matching = (new MatchingEngine())->match(new MatchingInput('numeric-order-match-' . $index,
            NOW, NOW, $requirements, $role, $projection, $snapshot, []));
        $store->saveRoleAssignment($role);
        $store->saveRequirementProfile($requirements);
        $store->saveProfileSnapshot($profile);
        $grants->appendRevision($grant, START);
        $store->saveMatchingRun($matching);
        $engine = new NegotiationEngine(new FixedNegotiationClock(new \DateTimeImmutable(NOW)),
            new SqliteNegotiationDisclosureGuard($grants));
        $session = $store->startAndPersistSession($engine, 'numeric-order-session-' . $index,
            'owner', $role, $requirements, $matching);
        $results[] = array_keys($session->replay()->properties);
    }
    $ok = $results === [['010', '02'], ['010', '02']];
    return [$ok, $results];
});

exit($failures === 0 ? 0 : 1);

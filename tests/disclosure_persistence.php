<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AssignmentStatus;
use PPAM\ContextType;
use PPAM\DisclosureGrant;
use PPAM\DisclosurePurpose;
use PPAM\DisclosureResolver;
use PPAM\DomainException;
use PPAM\ProfileSnapshot;
use PPAM\PropertyAssignment;
use PPAM\PropertyDefinition;
use PPAM\RoleAssignment;
use PPAM\SqliteDisclosureGrantRepository;

function expect(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function expectDomain(callable $fn, string $message): void
{
    try { $fn(); } catch (DomainException|PDOException) { return; }
    throw new RuntimeException($message);
}
function grant(string $id, int $revision, array $properties, array $purposes = [DisclosurePurpose::MATCHING], ?string $roleId = null, ?string $until = null): DisclosureGrant
{
    return new DisclosureGrant($id, $revision, 'participant-1', 'project-1', $roleId, $properties, $purposes,
        '2026-01-01T00:00:00Z', $until, 'participant-1');
}

$pdo = new PDO('sqlite::memory:');
$repository = new SqliteDisclosureGrantRepository($pdo);
$role = new RoleAssignment('role-assignment-1', 'project-1', 'participant-1', 'role-template-1', 1);

$repository->appendRevision(grant('grant-valid', 1, ['prop-visible', 'prop-negotiation']), '2026-01-01T00:00:01Z');
$repository->appendRevision(grant('grant-expired', 1, ['prop-expired'], [DisclosurePurpose::MATCHING], null, '2026-12-20T11:00:00Z'), '2026-01-01T00:00:01Z');
$repository->appendRevision(grant('grant-wrong-role', 1, ['prop-wrong-role'], [DisclosurePurpose::MATCHING], 'another-role'), '2026-01-01T00:00:01Z');
$repository->appendRevision(grant('grant-role-scoped', 1, ['prop-role-scoped'], [DisclosurePurpose::MATCHING], 'role-assignment-1'), '2026-01-01T00:00:01Z');
$repository->appendRevision(grant('grant-negotiation-only', 1, ['prop-negotiation-only'], [DisclosurePurpose::NEGOTIATION]), '2026-01-01T00:00:01Z');
$repository->appendRevision(grant('grant-revoked', 1, ['prop-revoked']), '2026-01-01T00:00:01Z');
$repository->revoke('grant-revoked', 1, '2026-12-20T13:00:00Z', 'participant-1');

$snapshot = $repository->snapshotFor($role);
expect(count($snapshot->grants) === 6, 'Snapshot must include the latest scoped grant revisions, including expired and revoked grants for audit.');
$byId = [];
foreach ($snapshot->grants as $item) $byId[$item->grantId] = $item;
expect($byId['grant-revoked']->revokedAt === '2026-12-20T13:00:00Z', 'Revocation timestamp must be read from append-only revocation history.');
expect($byId['grant-valid']->permits($role, 'prop-visible', '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z'), 'Valid matching disclosure must permit the exact property.');
expect(!$byId['grant-valid']->permits($role, 'prop-not-listed', '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z'), 'Property scope must be enforced.');
expect(!$byId['grant-expired']->permits($role, 'prop-expired', '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z'), 'Expired disclosure must be denied.');
expect(!$byId['grant-wrong-role']->permits($role, 'prop-wrong-role', '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z'), 'Wrong-role disclosure must be denied.');
expect($byId['grant-role-scoped']->permits($role, 'prop-role-scoped', '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z'), 'An exact role-scoped disclosure must be permitted.');
expect(count($repository->snapshotFor(new RoleAssignment('other-project-role', 'project-2', 'participant-1', 'role-template-1', 1))->grants) === 0, 'A different project must not read this participant-project grant history.');
expect(count($repository->snapshotFor(new RoleAssignment('other-participant-role', 'project-1', 'participant-2', 'role-template-1', 1))->grants) === 0, 'A different participant must not read this participant-project grant history.');
expect(!$byId['grant-negotiation-only']->permits($role, 'prop-negotiation-only', '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z'), 'Negotiation-only disclosure must not authorize matching.');
expect($byId['grant-revoked']->permits($role, 'prop-revoked', '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z'), 'A run created before revocation must remain reproducible.');
expect(!$byId['grant-revoked']->permits($role, 'prop-revoked', '2026-12-20T12:00:00Z', '2026-12-20T13:30:00Z'), 'A run created after revocation must be denied.');

$definitionVisible = new PropertyDefinition('prop-visible', 1, 'VISIBLE', 'STRING');
$definitionHidden = new PropertyDefinition('prop-hidden', 1, 'HIDDEN', 'STRING');
$profile = new ProfileSnapshot('profile-1', 1, ContextType::PARTICIPANT, 'participant-1', 'participant-1', [
    new PropertyAssignment('assignment-visible', 1, 'participant-1', 'prop-visible', 1, 'visible-value', ContextType::PARTICIPANT, 'participant-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE),
    new PropertyAssignment('assignment-hidden', 1, 'participant-1', 'prop-hidden', 1, 'secret-value', ContextType::PARTICIPANT, 'participant-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE),
]);
$resolved = (new DisclosureResolver($repository))->resolve($role, [$profile], ['prop-visible', 'prop-hidden'], '2026-12-20T12:00:00Z', '2026-12-20T12:30:00Z');
$projection = $resolved['projection'];
expect(count($projection->assignments) === 1, 'Only explicitly disclosed assignments may enter the projection.');
expect($projection->assignments[0]->propertyId === 'prop-visible', 'The authorized projection must contain the disclosed property only.');
expect(!str_contains(json_encode($projection, JSON_THROW_ON_ERROR), 'secret-value'), 'Hidden values must not cross the projection boundary.');

expectDomain(fn() => $repository->appendRevision(grant('grant-valid', 1, ['prop-visible']), '2026-12-20T14:00:00Z'), 'Duplicate revision must be rejected.');
expectDomain(fn() => $repository->revoke('grant-valid', 99, '2026-12-20T14:00:00Z', 'participant-1'), 'Unknown revision cannot be revoked.');
expectDomain(fn() => $repository->revoke('grant-valid', 1, '2025-12-31T23:59:59Z', 'participant-1'), 'Revocation before validity must be rejected.');

expectDomain(function () use ($pdo): void {
    $pdo->exec("UPDATE ppam_disclosure_grant_revisions SET grantor='tampered' WHERE grant_id='grant-valid'");
}, 'Grant revisions must be database-enforced immutable.');
expectDomain(function () use ($pdo): void {
    $pdo->exec("DELETE FROM ppam_disclosure_revocations WHERE grant_id='grant-revoked'");
}, 'Revocation history must be database-enforced append-only.');

$repository->appendRevision(grant('grant-valid', 2, ['prop-visible']), '2026-12-20T14:00:00Z');
$next = $repository->snapshotFor($role);
$latest = array_values(array_filter($next->grants, static fn(DisclosureGrant $g): bool => $g->grantId === 'grant-valid'))[0] ?? null;
expect($latest instanceof DisclosureGrant && $latest->revision === 2, 'Future snapshots must pin the latest immutable grant revision.');
expect(!$latest->permits($role, 'prop-hidden', '2026-12-20T12:00:00Z', '2026-12-20T14:30:00Z'), 'A new grant revision must not inherit properties omitted from its scope.');
expectDomain(fn() => $repository->revoke('grant-valid', 1, '2026-12-20T14:30:00Z', 'participant-1'), 'A superseded grant revision cannot be revoked as current consent.');

echo "PASS PPAM durable disclosure grant persistence and server-side projection\n";
echo "PASS scope, purpose, role, expiry, revocation, historical replay, immutability and revision lifecycle\n";

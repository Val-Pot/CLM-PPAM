<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\AssignmentStatus;
use PPAM\Comparator;
use PPAM\ContextType;
use PPAM\DisclosureGrant;
use PPAM\DisclosurePurpose;
use PPAM\PropertyAssignment;
use PPAM\PropertyDefinition;
use PPAM\ProfileSnapshot;
use PPAM\RequirementLevel;
use PPAM\RequirementProfile;
use PPAM\RequirementProperty;
use PPAM\RoleAssignment;
use PPAM\SqliteDisclosureGrantRepository;
use PPAM\SqliteLifecycleRepository;

function lifecycleAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function lifecycleRunPhpProcess(string $phase, string $databasePath): void
{
    $command = [PHP_BINARY, __DIR__ . '/lifecycle_worker.php', $phase, $databasePath];
    $pipes = [];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) throw new RuntimeException('Could not start lifecycle worker process.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) throw new RuntimeException("Lifecycle worker '{$phase}' failed ({$exitCode}): {$stderr}{$stdout}");
    echo $stdout;
}

$path = tempnam(sys_get_temp_dir(), 'ppam-lifecycle-');
if ($path === false) throw new RuntimeException('Cannot create lifecycle test database.');
try {
    $pdo = new PDO('sqlite:' . $path);
    $disclosures = new SqliteDisclosureGrantRepository($pdo);
    $store = new SqliteLifecycleRepository($pdo);

    $role = new RoleAssignment('role-assignment-1', 'project-1', 'candidate-1', 'role-template-1', 1);
    $requirements = new RequirementProfile('requirements-v1', 1, 'project-1', 'role-template-1', 1, [
        new RequirementProperty(new PropertyDefinition('p-license', 1, 'LICENSE', 'ENUM', 'SINGLE', ['ACTIVE']),
            RequirementLevel::MANDATORY, Comparator::EXACT, ['value' => 'ACTIVE']),
        new RequirementProperty(new PropertyDefinition('p-rate', 1, 'HOURLY_RATE', 'DECIMAL'),
            RequirementLevel::CONTRACTUAL, Comparator::RANGE, ['min' => 20, 'max' => 35], false, true),
        new RequirementProperty(new PropertyDefinition('p-hours', 1, 'WEEKLY_HOURS', 'INTEGER'),
            RequirementLevel::CONTRACTUAL, Comparator::MIN, ['min' => 10], false, true),
    ]);
    $profile = new ProfileSnapshot('candidate-profile-v1', 1, ContextType::PARTICIPANT, 'candidate-1', 'candidate-1', [
        new PropertyAssignment('assignment-license', 1, 'candidate-1', 'p-license', 1, 'ACTIVE',
            ContextType::PARTICIPANT, 'candidate-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, 'candidate-1', '2026-01-01T00:00:00Z'),
        new PropertyAssignment('assignment-rate', 1, 'candidate-1', 'p-rate', 1, 40,
            ContextType::PARTICIPANT, 'candidate-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, 'candidate-1', '2026-01-01T00:00:00Z'),
        new PropertyAssignment('assignment-hours', 1, 'candidate-1', 'p-hours', 1, 20,
            ContextType::PARTICIPANT, 'candidate-1', '2026-01-01T00:00:00Z', null, AssignmentStatus::ACTIVE,
            'SELF_DECLARATION', null, 'candidate-1', '2026-01-01T00:00:00Z'),
    ]);

    $disclosures->appendRevision(new DisclosureGrant(
        'lifecycle-grant-1', 1, 'candidate-1', 'project-1', null,
        ['p-license', 'p-rate', 'p-hours'],
        [DisclosurePurpose::MATCHING, DisclosurePurpose::NEGOTIATION],
        '2026-01-01T00:00:00Z', null, 'candidate-1',
    ), '2026-12-28T08:00:00Z');
    $store->saveRoleAssignment($role);
    $store->saveRequirementProfile($requirements);
    $store->saveProfileSnapshot($profile);

    // Every phase runs in a separate PHP process against the same SQLite file.
    // This exercises actual process restart, not merely reopening a PDO handle.
    unset($store, $disclosures, $pdo);
    lifecycleRunPhpProcess('matching', $path);
    lifecycleRunPhpProcess('start', $path);
    lifecycleRunPhpProcess('negotiate', $path);
    lifecycleRunPhpProcess('verify', $path);

    echo "PASS PPAM durable lifecycle across four independent PHP processes\n";
    echo "PASS profile → MatchingRun → consent-checked negotiation → append-only events → draft read-back\n";
} finally {
    unset($store, $disclosures, $pdo);
    @unlink($path);
}

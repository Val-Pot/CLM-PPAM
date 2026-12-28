<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\SqliteIdentityRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc !== 7) {
    fwrite(STDERR, "Usage: PPAM_DB_PATH=/path/db.sqlite php bin/provision-identity.php <issuer> <subject> <actor-id> <project-id> <principal-id> <PROJECT_PRINCIPAL|PARTICIPANT>\n");
    exit(2);
}
[$script, $issuer, $subject, $actorId, $projectId, $principalId, $role] = $argv;
if ($actorId !== $principalId) {
    fwrite(STDERR, "Direct-principal provisioning only. Delegated representatives require a separately persisted authority grant.\n");
    exit(2);
}
$databasePath = getenv('PPAM_DB_PATH') ?: '';
if ($databasePath === '' || $databasePath === ':memory:') {
    fwrite(STDERR, "PPAM_DB_PATH must identify the persistent PPAM SQLite database.\n");
    exit(2);
}
try {
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $repository = new SqliteIdentityRepository($pdo);
    $recordedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    $repository->bind($issuer, $subject, $actorId, $recordedAt);
    $repository->grantMembership($projectId, $actorId, $principalId, $role, $recordedAt);
    fwrite(STDOUT, "PPAM identity and project membership provisioned.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Provisioning failed; no identity data was returned. Review the protected operator log.\n");
    exit(1);
}

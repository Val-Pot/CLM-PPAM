<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use PPAM\\SqliteIdentityRepository;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
$mode = $argv[1] ?? 'bind';
$usage = "Usage:\n  PPAM_DB_PATH=/path/db.sqlite php bin/provision-identity.php bind <issuer> <subject> <actor-id> <project-id> <principal-id> <PROJECT_PRINCIPAL|PARTICIPANT>\n  PPAM_DB_PATH=/path/db.sqlite php bin/provision-identity.php revoke <issuer> <subject> <operator-id> <reason>\n  PPAM_DB_PATH=/path/db.sqlite php bin/provision-identity.php rebind <issuer> <subject> <new-actor-id> <operator-id> <reason> --confirm\n  PPAM_DB_PATH=/path/db.sqlite php bin/provision-identity.php grant-admin <issuer> <subject> <project-id> <operator-id> <reason>\n  PPAM_DB_PATH=/path/db.sqlite php bin/provision-identity.php revoke-admin <issuer> <subject> <project-id> <operator-id> <reason>\n";
$expected = ['bind'=>8,'revoke'=>6,'rebind'=>8,'grant-admin'=>7,'revoke-admin'=>7];
if (!isset($expected[$mode]) || $argc !== $expected[$mode]) { fwrite(STDERR,$usage); exit(2); }
$databasePath=getenv('PPAM_DB_PATH') ?: '';
if($databasePath===''||$databasePath===':memory:'){fwrite(STDERR,"PPAM_DB_PATH must identify the persistent PPAM SQLite database.\n");exit(2);}
try {
 $pdo=new PDO('sqlite:'.$databasePath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $repository=new SqliteIdentityRepository($pdo);
 $at=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.u\\Z');
 if($mode==='bind'){
  [,,$issuer,$subject,$actorId,$projectId,$principalId,$role]=$argv;
  if($actorId!==$principalId){fwrite(STDERR,"Direct-principal provisioning only. Delegated representatives require a separately persisted authority grant.\n");exit(2);}
  $repository->bindByOperator($issuer,$subject,$actorId,$at,'cli-operator','Initial operator provisioning');
  $repository->grantMembership($projectId,$actorId,$principalId,$role,$at);
 } elseif($mode==='revoke') {
  [,,$issuer,$subject,$operatorId,$reason]=$argv;
  $repository->revokeBinding($issuer,$subject,$at,$operatorId,$reason);
 } elseif($mode==='rebind') {
  [,,$issuer,$subject,$actorId,$operatorId,$reason,$confirm]=$argv;
  if($confirm!=='--confirm'){fwrite(STDERR,"Explicit --confirm is required for identity reassignment.\\n");exit(2);}
  $repository->rebind($issuer,$subject,$actorId,$at,$operatorId,$reason,true);
 } elseif($mode==='grant-admin') {
  [,,$issuer,$subject,$projectId,$operatorId,$reason]=$argv;
  $repository->grantProjectAdmin($issuer,$subject,$projectId,$operatorId,$reason,$at);
 } else {
  [,,$issuer,$subject,$projectId,$operatorId,$reason]=$argv;
  $repository->revokeProjectAdmin($issuer,$subject,$projectId,$operatorId,$reason,$at);
 }
 fwrite(STDOUT,"PPAM identity lifecycle operation completed.\n");
} catch(Throwable $error) {
 fwrite(STDERR,"Identity lifecycle operation failed. Review protected operator logs.\n");
 exit(1);
}

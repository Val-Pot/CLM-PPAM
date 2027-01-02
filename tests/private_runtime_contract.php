<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/public/index.php');
if (!is_string($index) || !str_contains($index, "GET' && \$routePath === '/healthz'")) {
    throw new RuntimeException('health route is missing');
}
foreach (['PPAM_SERVICE_TOKEN', 'PPAM_IDENTITY_HMAC_SECRET', 'PPAM_DB_PATH', 'SELECT 1'] as $needle) {
    if (!str_contains($index, $needle)) throw new RuntimeException("health route missing {$needle}");
}
$docker = file_get_contents($root . '/Dockerfile.private-runtime');
if (!is_string($docker) || !str_contains($docker, 'php:8.2-fpm-bookworm')
    || !str_contains($docker, 'USER www-data') || !str_contains($docker, 'pdo_sqlite')) {
    throw new RuntimeException('PHP-FPM runtime image contract is incomplete');
}
$compose = file_get_contents($root . '/compose.private-runtime.yml');
if (!is_string($compose) || str_contains($compose, 'ports:')
    || !str_contains($compose, 'internal: true') || !str_contains($compose, 'ppam-data:/var/lib/ppam')
    || !str_contains($compose, 'user: "101:101"')) {
    throw new RuntimeException('private network, non-root nginx or persistent volume contract is missing');
}
$nginx = file_get_contents($root . '/deploy/nginx-ppam.conf');
if (!is_string($nginx) || !str_contains($nginx, 'fastcgi_pass ppam-php:9000')
    || !str_contains($nginx, 'client_max_body_size 2m')
    || !str_contains($nginx, 'try_files $uri /index.php?$query_string')) {
    throw new RuntimeException('nginx front-controller boundary is incomplete');
}
echo "PPAM private runtime contract: OK\n";

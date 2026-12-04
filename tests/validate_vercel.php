<?php
declare(strict_types=1);
/**
 * Static Vercel-readiness checks. No .env, database or running server needed.
 * Usage: php tests/validate_vercel.php
 */
require_once __DIR__ . '/static_bootstrap.php';

$root = APP_ROOT;
$errors = [];
$checks = 0;
$check = static function (bool $condition, string $label) use (&$errors, &$checks): void {
    $checks++;
    if (!$condition) { $errors[] = $label; }
};
$read = static fn(string $f): string => is_file($root . '/' . $f) ? (string)file_get_contents($root . '/' . $f) : '';

$docker = $read('deploy/Dockerfile.frankenphp');
$dockerVercel = $read('deploy/Dockerfile.vercel');
$caddy = $read('deploy/Caddyfile');
$vercelRaw = $read('vercel.json');
$vercel = json_decode($vercelRaw, true);
$ignore = $read('.dockerignore');
$gitignore = $read('.gitignore');
$database = $read('src/Core/Database.php');
$logger = $read('src/Core/Logger.php');
$request = $read('src/Core/Request.php');
$config = $read('src/Core/Config.php');
$bootstrap = $read('includes/bootstrap.php');
$health = $read('api/handlers/health.php');
$leastPrivilege = $read('database/migrations/004_least_privilege.sql');
$apiRoutes = $read('src/Core/ApiRoutes.php');
$setupHandler = $read('api/handlers/setup-bootstrap.php');

// Container image / build shape.
$check($docker !== '' && $dockerVercel !== '', 'Container files exist under deploy/');
$check(hash('sha256', $docker) === hash('sha256', $dockerVercel), 'Dockerfile.vercel is byte-identical to Dockerfile');
$check(str_contains($docker, 'FROM dunglas/frankenphp:1.14.1-php8.4-alpine'), 'FrankenPHP base image is pinned to patched 1.14.1/PHP 8.4 Alpine');
$check(str_contains($docker, 'install-php-extensions') && str_contains($docker, 'pdo_pgsql') && str_contains($docker, 'curl'), 'Dockerfile installs pdo_pgsql + curl');
$check(str_contains($docker, 'ENV APP_ENV=production') && str_contains($docker, 'PORT=80'), 'Dockerfile defaults to production + $PORT');
$check(str_contains($docker, '"frankenphp", "run"') && str_contains($docker, '/etc/caddy/Caddyfile'), 'Dockerfile starts FrankenPHP with the copied Caddyfile');
$check(str_contains($docker, 'error_log=/proc/self/fd/2'), 'PHP errors go to stderr for Vercel logs');

// Caddy / front-controller routing.
$check(str_contains($caddy, 'order php_server before file_server'), 'Caddy global directive order is present');
$check(str_contains($caddy, ':{$PORT:80}'), 'Caddy listens on injected $PORT');
$check(str_contains($caddy, 'root * /app'), 'Caddy document root matches COPY . /app');
$check(str_contains($caddy, 'php_server'), 'php_server front controller is used');
$check(str_contains($caddy, 'env REQUEST_URI {http.request.orig_uri}'), 'REQUEST_URI is preserved for clean routes');
$check(str_contains($caddy, 'env SCRIPT_NAME /index.php'), 'SCRIPT_NAME is pinned to the front controller');
$check(str_contains($caddy, 'respond @denied 404') && str_contains($caddy, 'respond @privatePhp 404'), 'Source/secret/direct-PHP paths are denied');
$check(str_contains($read('router.php'), 'css|js|img|fonts') && str_contains($caddy, 'try_files {path} index.php'), 'Local and container runtimes serve bundled Bengali font assets');

// vercel.json platform config.
$check(is_array($vercel) && ($vercel['version'] ?? null) === 2, 'vercel.json is valid version 2');
// Container image pushes started being rejected by the platform registry, so the
// active deployment path is the pinned PHP serverless runtime instead.
$check(str_contains($vercelRaw, '"functions"') && str_contains($vercelRaw, 'vercel-php@0.9.0'), 'Pinned PHP serverless runtime is the active deploy path');
// Cache-busted CSS/JS may be immutable (they carry ?v=<release>); images keep a
// short, revalidating lifetime because an admin can replace a picture in place.
$check(str_contains($vercelRaw, '/assets/(css|js)/(.*)') && str_contains($vercelRaw, 'max-age=31536000, immutable'), 'Versioned CSS/JS are cached as immutable');
$check(str_contains($vercelRaw, '/assets/img/(.*)') && str_contains($vercelRaw, 'max-age=604800, stale-while-revalidate'), 'Images use a short revalidating lifetime');
$check(str_contains($vercelRaw, 'private, no-store'), 'Admin and account pages are never cached at the edge');
$check(str_contains($vercelRaw, '/api/(.*)') && str_contains($vercelRaw, 'no-store'), 'API responses are explicitly no-store');
$check(str_contains($vercelRaw, 'Strict-Transport-Security'), 'HSTS header is configured at the edge');

// Secret / runtime exclusions and production-safe code paths.
$check(str_contains($ignore, '.env') && str_contains($gitignore, '.env'), '.env is excluded from Git and Docker context');
$check(str_contains($ignore, 'storage/*.sqlite') && str_contains($ignore, 'storage/app.key'), 'SQLite DB and app.key are excluded from the image');
$check(!str_contains($database, 'SET NAMES'), 'No session-level SET NAMES on the Supabase transaction pooler');
$check(str_contains($database, 'ATTR_EMULATE_PREPARES') && str_contains($database, 'pool_mode'), 'Emulated prepares follow DB_POOL_MODE');
$check(str_contains($logger, "Config::get('app.env') === 'production'") && str_contains($logger, 'error_log('), 'Production logging uses stderr only');
$check(str_contains($request, "explode(',', \$proto)") && str_contains($request, 'HTTP_FORWARDED'), 'Forwarded-proto chains and RFC 7239 Forwarded are handled');
$check(str_contains($config, 'SUPABASE_DB_URL') && str_contains($config, 'POSTGRES_URL'), 'Config accepts Supabase/Vercel DSN aliases');
$check(str_contains($config, 'VERCEL_ENV') && str_contains($config, 'VERCEL_URL'), 'Config accepts Vercel env/url fallbacks');
$check(!str_contains($config, 'overrideDatabaseUrl') && !str_contains($config, 'withDatabaseUser') && !str_contains($database, 'function reset'), 'No transient setup-only DB override remains');
$check(!str_contains($apiRoutes, 'setup/bootstrap') && $setupHandler === '', 'Temporary setup bootstrap route is removed');
$check(str_contains($config, 'supabaseUrl') && str_contains($config, 'supabase.co'), 'Supabase project URL can be derived from a DB URI');
$check(str_contains($bootstrap, "/api/health") && str_contains($bootstrap, '$isHealthCheck') && !str_contains($bootstrap, '/api/setup/'), 'Only health checks bypass DB-backed session bootstrap');
$check(str_contains($health, 'schema_ready') && str_contains($health, 'database_connected') && str_contains($health, 'db_source'), 'Health endpoint reports sanitized DB/schema diagnostics');
$check(str_contains($health, 'db_can_create_public') && str_contains($health, 'db_public_schema_owner') && str_contains($health, 'db_public_tables'), 'Health endpoint reports sanitized PostgreSQL privilege diagnostics');
$check(!str_contains($health, 'current_user()'), 'Health uses the PostgreSQL current_user keyword, not invalid function syntax');
$check(str_contains($health, 'session_write_test') && str_contains($health, 'db_sessions_insert') && str_contains($health, 'db_settings_insert'), 'Health endpoint reproduces session writes and reports table-level grants');
$check(str_contains($leastPrivilege, 'GRANT SELECT, INSERT, UPDATE ON TABLE settings TO allstore_app'), 'Least-privilege role allows the seeder to insert initial settings');
$check(!str_contains($health, 'Config::all()') && !str_contains($health, 'password'), 'Health endpoint does not echo environment values');
$check(is_file($root . '/scripts/vercel_preflight.php'), 'Vercel preflight script is present');
$check(is_file($root . '/deploy/Dockerfile.frankenphp'), 'Container build files are kept under deploy/ for self-hosting');

echo 'Vercel readiness checks: ' . $checks . PHP_EOL;
if ($errors) {
    fwrite(STDERR, "Vercel readiness failures:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}
echo "Vercel readiness passed.\n";

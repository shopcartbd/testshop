<?php
declare(strict_types=1);
/**
 * Single application entrypoint shared by PHP pages, API handlers and CLI scripts.
 */
if (defined('ALLSTORE_BOOTSTRAPPED')) { return; }
define('ALLSTORE_BOOTSTRAPPED', true);
define('APP_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'AllStore\\')) { return; }
    $path = APP_ROOT . '/src/' . str_replace('\\', '/', substr($class, 9)) . '.php';
    if (is_file($path)) { require $path; }
});

use AllStore\Core\Env;
use AllStore\Core\Config;
use AllStore\Core\Security;
use AllStore\Core\Session;
use AllStore\Core\Logger;
use AllStore\Core\Response;
use AllStore\Core\AppException;
use AllStore\Core\Request;
use AllStore\Core\Profiler;
use AllStore\Core\Database;
use AllStore\Core\Cache;

Profiler::start();
Env::load(APP_ROOT . '/.env');
Profiler::mark('env');
try {
    Config::init();
    Profiler::mark('config');
} catch (\Throwable $bootError) {
    // Nothing below can run without configuration, so this is the only place a
    // bootstrap failure can be reported. Without this guard a bad DSN or an
    // exhausted database pool produced an empty 500: no status text, no hint,
    // nothing in the browser for the owner to act on.
    error_log('allstore.boot_failure: ' . $bootError->getMessage());
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Retry-After: 120');
        header('Cache-Control: no-store');
    }
    // /api/health must stay answerable even when the app cannot boot: it is the
    // only way the owner can see *why* without shell access. It exposes names and
    // hosts only — never a password, a key or a full DSN.
    $bootPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    if (str_starts_with($bootPath, '/api/')) {
        $raw = (string)(getenv('SUPABASE_DB_URL') ?: getenv('DATABASE_URL') ?: getenv('POSTGRES_URL') ?: '');
        $parts = $raw !== '' ? parse_url($raw) : null;
        $isHealth = $bootPath === '/api/health' || $bootPath === '/api/health/';
        $payload = [
            'success' => false,
            'message' => $isHealth ? 'Service cannot start.' : 'Service is unavailable right now.',
            'data' => [
                'status' => 'boot_failed',
                'path' => $bootPath,
            ] + ($isHealth ? [
                'boot_error' => $bootError->getMessage(),
                'app_env' => (string)(getenv('APP_ENV') ?: '(unset)'),
                'app_key_present' => trim((string)getenv('APP_KEY')) !== '',
                'db_driver' => (string)(getenv('DB_DRIVER') ?: '(unset)'),
                'db_pool_mode' => (string)(getenv('DB_POOL_MODE') ?: '(unset)'),
                'dsn_present' => $raw !== '',
                'dsn_scheme' => is_array($parts) ? (string)($parts['scheme'] ?? '') : '',
                'dsn_host' => is_array($parts) ? (string)($parts['host'] ?? '') : '',
                'dsn_port' => is_array($parts) ? (int)($parts['port'] ?? 0) : 0,
                'dsn_user' => is_array($parts) ? (string)($parts['user'] ?? '') : '',
                'dsn_password_present' => is_array($parts) && (string)($parts['pass'] ?? '') !== '',
            ] : []),
        ];
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    $busy = preg_match('/too many clients|remaining connection slots|connection.*refused|08006|53300/i', $bootError->getMessage()) === 1;
    $hint = $busy
        ? 'The database is out of free connections right now.'
        : 'We could not reach the database.';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>Back in a moment · AllStore</title><style>'
       . ':root{color-scheme:light dark}body{margin:0;min-height:100vh;display:grid;place-items:center;'
       . 'font:16px/1.6 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f4f6f4;color:#10221d}'
       . '.card{max-width:520px;margin:24px;padding:36px 32px;background:#fff;border:1px solid #e2e8e4;border-radius:20px;'
       . 'box-shadow:0 12px 32px rgba(16,34,29,.07);text-align:center}'
       . 'h1{font-size:26px;margin:0 0 10px;letter-spacing:-.01em}p{margin:0 0 8px;color:#4a5a55}'
       . '.badge{display:inline-block;margin-bottom:18px;padding:6px 14px;border-radius:999px;background:#eaf6f0;'
       . 'color:#0f7b4f;font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase}'
       . 'a{display:inline-block;margin-top:22px;padding:12px 22px;border-radius:12px;background:#17805c;color:#fff;'
       . 'text-decoration:none;font-weight:600}@media(prefers-color-scheme:dark){body{background:#0d1513;color:#e8efec}'
       . '.card{background:#121c19;border-color:#1f2b27}p{color:#a8b8b2}}'
       . '</style></head><body><main class="card"><span class="badge">Quick pause</span>'
       . '<h1>The shop is catching its breath</h1>'
       . '<p>' . htmlspecialchars($hint, ENT_QUOTES) . ' Your cart and orders are safe.</p>'
       . '<p>Please refresh in a minute.</p><a href="/">Try again</a></main></body></html>';
    exit;
}
date_default_timezone_set((string)Config::get('app.timezone'));
mb_internal_encoding('UTF-8');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

set_exception_handler(static function (\Throwable $e): void {
    Logger::exception($e);
    $isApi = str_starts_with(Request::path(), '/api/');
    $status = $e instanceof AppException ? $e->httpStatus() : 500;
    $message = $e instanceof AppException ? $e->getMessage() : 'Something went wrong. Our team has been notified.';
    if ($isApi || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
        Response::json(false, $message, [], $e instanceof AppException ? $e->errors() : [], $status);
    }
    http_response_code($status);
    $GLOBALS['error_message'] = $message;
    $GLOBALS['error_code'] = $status;
    if (!headers_sent()) { Security::sendHeaders(); }
    $page = $status === 404 ? APP_ROOT . '/pages/404.php' : ($status === 403 ? APP_ROOT . '/pages/403.php' : APP_ROOT . '/pages/500.php');
    if (is_file($page)) { require $page; }
});
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) { return false; }
    Logger::log('error', 'php.error: ' . $message, ['file'=>basename($file),'line'=>$line]);
    return true;
});

Security::sendHeaders();
Profiler::mark('headers');
// Cheap emergency brake: keep crawlers/scrapers from holding a billed instance
// awake. Loopback and private clients are exempt, so tests are unaffected.
Security::throttleTraffic();
Profiler::mark('throttle');
// /api/health must be able to report database/schema problems without first
// requiring a sessions table. All other routes keep DB-backed sessions.
$isHealthCheck = PHP_SAPI !== 'cli' && str_starts_with(Request::path(), '/api/health');
if (!$isHealthCheck) {
    Session::start();
    Profiler::mark('session');
    Session::prune();
    Profiler::mark('prune');
}
if (Config::get('app.debug')) { Response::noCache(); }
Profiler::mark('boot');

// Owner-only request instrumentation: adding ?asdiag=<token> to any page makes
// the response carry how many database round trips it needed and how long PHP
// spent. The token is an HMAC of the database password, so it cannot be guessed
// and nothing is exposed to ordinary visitors.
if (PHP_SAPI !== 'cli' && isset($_GET['asdiag'])) {
    $diagToken = (string)($_GET['asdiag'] ?? '');
    $diagSecret = (string)Config::get('db.password');
    if ($diagSecret !== '' && hash_equals(hash_hmac('sha256', 'allstore-diag', $diagSecret), $diagToken)) {
        ob_start();
        register_shutdown_function(static function (): void {
            $body = '';
            while (ob_get_level() > 0) { $body = (string)ob_get_clean() . $body; }
            if (!headers_sent()) {
                header('X-AS-Queries: ' . Database::$queries);
                header('X-AS-QueryMs: ' . (int)round(Database::$queryMs));
                header('X-AS-Cache: ' . json_encode(Cache::stats()));
                header('X-AS-Bumps: ' . json_encode(Database::$bumps));
                header('X-AS-Miss: ' . json_encode(Cache::$missKeys));
                header('X-AS-Forget: ' . json_encode(Cache::$forgetKeys));
                header('X-AS-BootMs: ' . (int)(Profiler::all()['boot'] ?? 0));
                header('X-AS-TotalMs: ' . (int)round((microtime(true) - Profiler::$t0) * 1000));
            }
            echo $body;
        });
    }
}

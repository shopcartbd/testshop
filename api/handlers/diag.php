<?php
declare(strict_types=1);
/**
 * Owner-only timing probe. Answers "why is this page slow" from inside the
 * production host: PHP boot phases, opcache state, DNS, connect and per-query
 * round-trip cost. Guarded by an HMAC of the database password, so it reveals
 * nothing to a visitor and needs no new environment variable.
 */

use AllStore\Core\Config;
use AllStore\Core\Database;
use AllStore\Core\Profiler;
use AllStore\Core\Response;

$secret = (string)Config::get('db.password');
$expected = hash_hmac('sha256', 'allstore-diag', $secret);
$given = (string)($_GET['token'] ?? '');
if ($secret === '' || $given === '' || !hash_equals($expected, $given)) {
    Response::fail('Not found.', [], 404);
    return;
}

$pdo = Database::pdo();
$t = static fn (): float => microtime(true);
$ms = static fn (float $a, float $b): float => round(($b - $a) * 1000.0, 1);

$dsn = (string)Config::get('db.dsn');
$host = '';
if (preg_match('/host=([^;]+)/i', $dsn, $m) === 1) { $host = trim($m[1]); }
elseif (($u = parse_url($dsn, PHP_URL_HOST)) !== null) { $host = (string)$u; }
$out = [
    'php' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'opcache' => [
        'loaded' => function_exists('opcache_get_status'),
        'enabled' => function_exists('opcache_get_status') ? (bool)(opcache_get_status(false)['opcache_enabled'] ?? false) : false,
        'jit' => function_exists('opcache_get_status') ? (string)(opcache_get_status(false)['jit']['on'] ?? 'off') : 'off',
    ],
    'memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
    'included_files' => count(get_included_files()),
    'db_host' => $host,
    'db_driver' => (string)Config::get('db.driver'),
    'db_persistent' => (bool)Config::get('db.persistent'),
    'marks' => Profiler::all(),
];

// DNS: the pooler hostname is resolved on every fresh connect.
if ($host !== '') {
    $a = $t();
    $ip = gethostbyname($host);
    $out['dns_ms'] = $ms($a, $t());
    $out['dns_ip'] = $ip !== $host ? $ip : 'unresolved';
}

// A brand-new connection, exactly like a cold request would open.
if ($host !== '') {
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => ((string)Config::get('db.pool_mode') === 'transaction'),
        PDO::ATTR_TIMEOUT => 10,
    ];
    try {
        $a = $t();
        $fresh = new PDO($dsn, (string)Config::get('db.user'), (string)Config::get('db.password'), $opts);
        $out['connect_ms'] = $ms($a, $t());
        $rtt = [];
        for ($i = 0; $i < 5; $i++) {
            $a = $t();
            $fresh->query('SELECT 1')->fetchColumn();
            $rtt[] = $ms($a, $t());
        }
        $out['fresh_select1_ms'] = $rtt;
        $a = $t();
        $fresh->query('SELECT count(*) FROM products')->fetchColumn();
        $out['fresh_count_products_ms'] = $ms($a, $t());
    } catch (\Throwable $e) {
        $out['connect_error'] = substr($e->getMessage(), 0, 200);
    }
}

// The connection the application actually reuses on this request.
$rtt = [];
for ($i = 0; $i < 3; $i++) {
    $a = $t();
    Database::run('SELECT 1')->fetchColumn();
    $rtt[] = $ms($a, $t());
}
$out['app_select1_ms'] = $rtt;
$a = $t();
Database::run('SELECT count(*) FROM products')->fetchColumn();
$out['app_count_products_ms'] = $ms($a, $t());
$out['app_queries_before_boot_query'] = Database::$queries;

Response::ok('Diagnostics', $out);

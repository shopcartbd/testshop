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
    'cache' => \AllStore\Core\Cache::stats(),
    'client_ip' => \AllStore\Core\Request::ip(),
    'remote_addr' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
    'xff' => (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
    'bumps' => \AllStore\Core\Database::$bumps,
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

// Where does the time go: is it DNS, TCP, the pooler, or the whole network?
$probe = static function (string $host, int $port, float $timeout = 5.0): array {
    $t0 = microtime(true);
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
    $ms = round((microtime(true) - $t0) * 1000.0, 1);
    if (is_resource($fp)) { fclose($fp); return ['ms' => $ms, 'ok' => true]; }
    return ['ms' => $ms, 'ok' => false, 'error' => $errstr !== '' ? $errstr : (string)$errno];
};
$poolPort = preg_match('/port=(\d+)/i', $dsn, $pm) === 1 ? (int)$pm[1] : 5432;
$out['pooler_port'] = $poolPort;
$out['tcp_pooler'] = $probe($host, $poolPort);

// Direct (session-mode) connection to the database host, bypassing Supavisor.
$dbHost = '';
if (preg_match('/\.([a-z]{20})$/', (string)Config::get('db.user'), $um) === 1) {
    $dbHost = 'db.' . $um[1] . '.supabase.co';
} elseif (preg_match('#/([a-z]{20})\.supabase\.co#', $dsn . ' ' . (string)Config::get('supabase.url'), $dm) === 1) {
    $dbHost = 'db.' . $dm[1] . '.supabase.co';
} elseif (($ref = (string)getenv('SUPABASE_PROJECT_REF')) !== '') {
    $dbHost = 'db.' . $ref . '.supabase.co';
}
if ($dbHost !== '') {
    $out['direct_host'] = $dbHost;
    $out['tcp_direct_5432'] = $probe($dbHost, 5432);
    try {
        $directDsn = 'pgsql:host=' . $dbHost . ';port=5432;dbname=postgres;sslmode=require';
        $a = $t();
        $direct = new PDO($directDsn, (string)Config::get('db.user'), (string)Config::get('db.password'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 8,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $out['direct_connect_ms'] = $ms($a, $t());
        $rtt = [];
        for ($i = 0; $i < 3; $i++) {
            $a = $t();
            $direct->query('SELECT 1')->fetchColumn();
            $rtt[] = $ms($a, $t());
        }
        $out['direct_select1_ms'] = $rtt;
        $direct = null;
    } catch (\Throwable $e) {
        $out['direct_error'] = substr($e->getMessage(), 0, 180);
    }
}

// Plain HTTPS round trips from this server, to judge general egress latency.
$http = static function (string $url): array {
    if (!function_exists('curl_init')) { return ['ms' => -1, 'error' => 'no curl']; }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_NOBODY => false]);
    $a = microtime(true);
    curl_exec($ch);
    $ms = round((microtime(true) - $a) * 1000.0, 1);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['ms' => $ms, 'code' => $code, 'error' => $err !== '' ? $err : null];
};
$out['supabase_regions'] = [];
foreach ([
    'aws-1-ap-northeast-2', 'aws-0-ap-northeast-2', 'aws-0-ap-northeast-1', 'aws-0-ap-southeast-1',
    'aws-0-ap-south-1', 'aws-0-us-east-1', 'aws-0-eu-central-1', 'aws-0-eu-west-2',
] as $region) {
    $out['supabase_regions'][$region] = $probe($region . '.pooler.supabase.com', 6543, 4.0);
}
$out['https_google'] = $http('https://www.google.com/generate_204');
$out['tcp_control'] = [
    'google_443' => $probe('www.google.com', 443),
    'naver_443' => $probe('www.naver.com', 443),
    'aws_seoul_s3_443' => $probe('s3.ap-northeast-2.amazonaws.com', 443),
    'supabase_api_443' => $probe('uwoleipgiwwthiihjerb.supabase.co', 443),
];
$out['pooler_ips'] = [];
if ($host !== '') {
    foreach (['A', 'AAAA'] as $type) {
        $recs = @dns_get_record($host, $type === 'A' ? DNS_A : DNS_AAAA) ?: [];
        foreach ($recs as $r) {
            $ip = (string)($r['ip'] ?? $r['ipv6'] ?? '');
            if ($ip === '') { continue; }
            $out['pooler_ips'][$ip] = $probe($ip, $poolPort);
        }
    }
}
$out['https_supabase_rest'] = $http('https://uwoleipgiwwthiihjerb.supabase.co/rest/v1/');

Response::ok('Diagnostics', $out);

<?php
declare(strict_types=1);
namespace AllStore\Core;

use PDO;
use PDOStatement;

/**
 * Thin PDO layer. Every value is bound through prepare()/execute(); identifiers
 * are validated against an allowlist regex. No user input is ever concatenated
 * into SQL except validated integers for LIMIT/OFFSET.
 */
final class Database
{
    private static ?PDO $pdo = null;
    private static int $txDepth = 0;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) { return self::$pdo; }
        $c = Config::get('db');
        $opts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if ($c['driver'] === 'pgsql') {
            // Supavisor transaction mode (port 6543) does not support named
            // server-side prepared statements. Emulated prepares still use the
            // parameterized API and proper driver quoting. Session-mode pooler
            // (5432) uses native prepares.
            $opts[PDO::ATTR_EMULATE_PREPARES] = ($c['pool_mode'] === 'transaction');
            // A persistent connection skips the connect handshake (~1s to a
            // remote pooler) on every request. If the platform dislikes it, the
            // non-persistent retry below keeps the site working.
            $opts[PDO::ATTR_PERSISTENT] = (bool)($c['persistent'] ?? false);
            // Without a bound, a saturated pooler leaves the worker hanging until
            // the OS gives up and every PHP worker is stuck on a dead connect.
            $opts[PDO::ATTR_TIMEOUT] = 10;
            try {
                self::$pdo = new PDO($c['dsn'], $c['user'], $c['password'], $opts);
            } catch (\Throwable $persistentFailure) {
                if (empty($opts[PDO::ATTR_PERSISTENT])) { throw $persistentFailure; }
                Logger::log('warning', 'db.persistent_connect_failed', ['error' => $persistentFailure->getMessage()]);
                $opts[PDO::ATTR_PERSISTENT] = false;
                self::$pdo = new PDO($c['dsn'], $c['user'], $c['password'], $opts);
            }
            // Do not issue session-level SET/RESET here: Supabase's transaction
            // pooler (port 6543) discards session state between transactions.
            // The connection is already UTF-8; client encoding belongs in the
            // DSN/options if a deployment ever needs to override it.
        } else {
            $opts[PDO::ATTR_EMULATE_PREPARES] = false;
            self::$pdo = new PDO($c['dsn'], null, null, $opts);
            self::$pdo->exec('PRAGMA foreign_keys = ON');
            self::$pdo->exec('PRAGMA busy_timeout = 5000');
            self::$pdo->exec('PRAGMA journal_mode = WAL');
        }
        return self::$pdo;
    }

    /** Counters used by /api/health and by tests; harmless in production. */
    public static int $queries = 0;
    /** Last few cache-invalidating writes; diagnostic only. */
    public static array $bumps = [];
    public static array $sqlLog = [];
    public static float $queryMs = 0.0;

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $started = microtime(true);
        $st = self::pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = is_int($v) ? PDO::PARAM_INT : (is_bool($v) ? PDO::PARAM_BOOL : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
            $st->bindValue($name, $v, $type);
        }
        $st->execute();
        $ms = (microtime(true) - $started) * 1000.0;
        self::$queries++;
        self::$queryMs += $ms;
        if (getenv('DB_LOG_SQL') === '1') {
            self::$sqlLog[] = [(int)$ms, substr(preg_replace('/\s+/', ' ', $sql) ?? '', 0, 150)];
        }
        // Anything above this is worth knowing about: the pooler sits in another
        // region, so a single page should never spend this long in one statement.
        if ($ms > 400.0) {
            Logger::log('warning', 'db.slow_query', ['ms' => (int)$ms, 'sql' => substr(preg_replace('/\s+/', ' ', $sql) ?? '', 0, 120)]);
        }
        // Any write to catalogue content makes previously cached reads stale.
        if (!preg_match('/^\s*(SELECT|WITH|SHOW|EXPLAIN)\b/i', $sql) && self::writeTouchesCachedTable($sql)) {
            if (count(self::$bumps) < 3) { self::$bumps[] = substr(preg_replace('/\s+/', ' ', $sql) ?? '', 0, 90); }
            Cache::bump();
        }
        return $st;
    }

    /**
     * Tables whose contents only change from the admin panel or a checkout.
     * Reads that touch nothing else may be memoised on disk: a stale row can
     * never leak, because every write to one of these tables bumps the cache
     * version and hides all previous entries.
     */
    private const VOLATILE_TABLES = [
        'sessions', 'carts', 'cart_items', 'rate_limits', 'page_views', 'recently_viewed',
        'orders', 'order_items', 'invoices', 'payments', 'transactions', 'notifications',
        'audit_logs', 'password_resets', 'profiles', 'addresses', 'wishlists', 'wishlist_items',
        'newsletter_subscribers', 'contact_messages', 'tickets', 'ticket_messages',
        'returns', 'refunds', 'login_attempts', 'two_factor_secrets', 'admin_sessions',
        'search_logs', 'popular_searches', 'coupon_usage', 'shipments', 'return_requests',
        'support_tickets', 'stock_movements',
    ];

    /** A read is cacheable only if it cannot observe a per-visitor table. */
    private static function cacheable(string $sql): bool
    {
        if (!preg_match('/^\s*(SELECT|WITH)\b/i', $sql)) { return false; }
        if (preg_match('/\b(random|gen_random_uuid|clock_timestamp)\s*\(/i', $sql)) { return false; }
        if (preg_match_all('/\b([a-z_][a-z0-9_]*)\b/i', strtolower($sql), $m) === false) { return false; }
        $words = array_flip($m[1]);
        foreach (self::VOLATILE_TABLES as $table) {
            if (isset($words[$table])) { return false; }
        }
        return true;
    }

    /** Tables that invalidate the read cache when written. */
    private static function writeTouchesCachedTable(string $sql): bool
    {
        if (!preg_match_all('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?)\s+([a-z_][a-z0-9_]*)/i', $sql, $m)) { return false; }
        foreach ($m[1] as $table) {
            if (!in_array(strtolower($table), self::VOLATILE_TABLES, true)) { return true; }
        }
        return false;
    }

    /**
     * Cache key for a read. Timestamp parameters ("now" comparisons) change on
     * every request, so they are collapsed to a constant and the entry then
     * expires within a minute instead of the full TTL: two visitors in the same
     * minute share one round trip, and a campaign that just ended stops showing
     * within seconds.
     */
    /** Which database this process is talking to — part of every cache key. */
    private static function fingerprint(): string
    {
        static $fp = null;
        if ($fp !== null) { return $fp; }
        $c = Config::get('db');
        $fp = hash('sha256', implode('|', [
            (string)($c['driver'] ?? 'local'),
            (string)($c['dsn'] ?? ''),
            (string)($c['user'] ?? ''),
            (string)($c['sqlite_path'] ?? ''),
        ]));
        return $fp;
    }

    private static function cacheKey(string $sql, array $params): array
    {
        $normalized = [];
        $clocked = false;
        foreach ($params as $k => $v) {
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $v) === 1) {
                $normalized[$k] = '@now';
                $clocked = true;
                continue;
            }
            $normalized[$k] = $v;
        }
        $ttl = (int)Config::get('cache.query_ttl', 180);
        if ($clocked) { $ttl = min($ttl, 45); }
        // The cache lives on disk, so the database must be part of the key: a
        // local run and a production run (or two shops on one host) would
        // otherwise read each other's cached rows.
        $fingerprint = self::fingerprint();
        return ['q:' . hash('sha256', $fingerprint . '|' . preg_replace('/\s+/', ' ', $sql) . '|' . serialize($normalized)), $ttl];
    }

    public static function all(string $sql, array $params = []): array
    {
        if (!self::cacheable($sql)) { return self::run($sql, $params)->fetchAll(); }
        [$key, $ttl] = self::cacheKey($sql, $params);
        return (array)Cache::remember($key, $ttl, static fn (): array => self::run($sql, $params)->fetchAll());
    }

    public static function first(string $sql, array $params = []): ?array
    {
        if (!self::cacheable($sql)) {
            $r = self::run($sql, $params)->fetch();
            return $r === false ? null : $r;
        }
        [$key, $ttl] = self::cacheKey($sql, $params);
        $value = Cache::remember($key, $ttl, static function () use ($sql, $params): array {
            $r = self::run($sql, $params)->fetch();
            return ['row' => $r === false ? null : $r];
        });
        return is_array($value) ? ($value['row'] ?? null) : null;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        if (!self::cacheable($sql)) {
            $row = self::run($sql, $params)->fetch(PDO::FETCH_NUM);
            return $row === false ? null : $row[0];
        }
        [$key, $ttl] = self::cacheKey($sql, $params);
        $value = Cache::remember($key, $ttl, static function () use ($sql, $params): array {
            $row = self::run($sql, $params)->fetch(PDO::FETCH_NUM);
            return ['v' => $row === false ? null : $row[0]];
        });
        return is_array($value) ? ($value['v'] ?? null) : null;
    }
    public static function exec(string $sql, array $params = []): int { return self::run($sql, $params)->rowCount(); }

    private static function ident(string $s): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $s)) { throw new \InvalidArgumentException('Invalid identifier'); }
        return $s;
    }

    public static function insert(string $table, array $data): void
    {
        if ($data === []) { return; }
        $t = self::ident($table);
        $cols = [];
        foreach ($data as $k => $v) { $cols[] = self::ident($k); }
        $ph = [];
        foreach ($data as $k => $v) { $ph[] = ':' . self::ident($k); }
        self::run('INSERT INTO ' . $t . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')', $data);
    }

    /** $where must be a constant SQL fragment with named placeholders, never raw user input. */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        if ($data === []) { return 0; }
        $t = self::ident($table);
        $sets = [];
        foreach ($data as $k => $v) { $sets[] = self::ident($k) . ' = :set_' . self::ident($k); }
        $params = [];
        foreach ($data as $k => $v) { $params['set_' . $k] = $v; }
        foreach ($whereParams as $k => $v) { $params[ltrim($k, ':')] = $v; }
        return self::exec('UPDATE ' . $t . ' SET ' . implode(', ', $sets) . ' WHERE ' . $where, $params);
    }

    public static function delete(string $table, string $where, array $params = []): int
    {
        return self::exec('DELETE FROM ' . self::ident($table) . ' WHERE ' . $where, $params);
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if (self::$txDepth === 0) { $pdo->beginTransaction(); }
        self::$txDepth++;
        try {
            $result = $fn($pdo);
            self::$txDepth--;
            if (self::$txDepth === 0) { $pdo->commit(); }
            return $result;
        } catch (\Throwable $e) {
            self::$txDepth--;
            if (self::$txDepth === 0 && $pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
    }

    public static function driver(): string { return (string)Config::get('db.driver'); }

    /**
     * Does the table already have this column? Lets a new feature ship before an
     * older database has been migrated, instead of turning every write into a
     * hard SQL error. The answer is remembered for the rest of the request.
     */
    public static function hasColumn(string $table, string $column): bool
    {
        static $cache = [];
        $key = self::ident($table) . '.' . self::ident($column);
        if (array_key_exists($key, $cache)) { return $cache[$key]; }
        try {
            if (self::driver() === 'local') {
                $found = false;
                foreach (self::all('PRAGMA table_info(' . self::ident($table) . ')') as $col) {
                    if (($col['name'] ?? '') === $column) { $found = true; break; }
                }
                return $cache[$key] = $found;
            }
            return $cache[$key] = (bool)self::value(
                'SELECT 1 FROM information_schema.columns WHERE table_name = :t AND column_name = :c',
                ['t' => $table, 'c' => $column],
            );
        } catch (\Throwable $e) {
            return $cache[$key] = false;
        }
    }
}

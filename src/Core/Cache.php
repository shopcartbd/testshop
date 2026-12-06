<?php
declare(strict_types=1);
namespace AllStore\Core;

/**
 * Small file-backed cache for read-only catalogue queries.
 *
 * The database is a remote Postgres pooler: every statement costs a full
 * network round trip, so a page that asks for the same settings, categories and
 * product cards again and again paid that cost every time. Query results for
 * tables that only change from the admin panel are therefore memoised on disk
 * and invalidated the moment any of those tables is written to.
 *
 * Design notes:
 *  - One file per key, written atomically (tmp + rename), so a half-written
 *    entry is never served.
 *  - A monotonically increasing "version" file in the key namespace makes
 *    invalidation O(1): bumping the version hides every previous entry without
 *    deleting anything.
 *  - A cache miss is always allowed: any I/O problem silently degrades to a
 *    normal database read.
 */
final class Cache
{
    private static ?int $version = null;
    private static ?bool $usable = null;
    private static int $hits = 0;
    private static int $misses = 0;
    /** Diagnostics: recent keys that missed or were forgotten. */
    public static array $missKeys = [];
    public static array $forgetKeys = [];

    public static function dir(): string
    {
        return APP_ROOT . '/storage/cache';
    }

    public static function enabled(): bool
    {
        if (self::$usable !== null) { return self::$usable; }
        $conf = Config::get('cache');
        if (!is_array($conf) || empty($conf['enabled'])) { self::$usable = false; return self::$usable; }
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir . '/q', 0775, true) && !is_dir($dir)) { self::$usable = false; return self::$usable; }
        self::$usable = is_writable($dir);
        return self::$usable;
    }

    private static function version(): int
    {
        if (self::$version !== null) { return self::$version; }
        $file = self::dir() . '/version';
        $v = 0;
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            $v = $raw === false ? 0 : (int)trim($raw);
        }
        self::$version = $v;
        return $v;
    }

    /** Invalidate every cached query (called whenever a cached table is written). */
    public static function bump(): void
    {
        if (!self::enabled()) { return; }
        $file = self::dir() . '/version';
        $fh = @fopen($file, 'c+');
        if (!is_resource($fh)) { self::$version = null; return; }
        try {
            flock($fh, LOCK_EX);
            $raw = stream_get_contents($fh);
            $next = ($raw === false ? 0 : (int)trim($raw)) + 1;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string)$next);
            fflush($fh);
            self::$version = $next;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private static function path(string $key): string
    {
        $hash = hash('sha256', $key);
        return self::dir() . '/q/' . substr($hash, 0, 2) . '/' . $hash . '.cache';
    }

    public static function get(string $key, mixed &$found = null): mixed
    {
        $found = false;
        if (!self::enabled()) { return null; }
        $path = self::path(self::version() . '|' . $key);
        $raw = @file_get_contents($path);
        if (count(self::$missKeys) < 4) { self::$missKeys[] = substr($key, 0, 40); }
        if ($raw === false || $raw === '') { self::$misses++; return null; }
        $entry = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($entry) || !isset($entry['exp']) || (int)$entry['exp'] < time()) {
            @unlink($path);
            self::$misses++;
            return null;
        }
        self::$hits++;
        $found = true;
        return $entry['v'];
    }

    /**
     * Housekeeping: expired entries and stale rate-limit counters are removed on
     * a small sample of writes so the folder cannot grow without bound on a
     * long-running container with a small disk.
     */
    private static function maybeGc(): void
    {
        if (random_int(1, 500) !== 1) { return; }
        $cutoff = time() - 172800;
        foreach (glob(self::dir() . '/q/*/*.cache') ?: [] as $file) {
            if ((int)@filemtime($file) < $cutoff) { @unlink($file); }
        }
        foreach (glob(self::dir() . '/rl/*.json') ?: [] as $file) {
            if ((int)@filemtime($file) < time() - 86400) { @unlink($file); }
        }
        foreach (glob(self::dir() . '/buf/*.flushing') ?: [] as $file) {
            if ((int)@filemtime($file) < time() - 3600) { @unlink($file); }
        }
    }

    public static function set(string $key, mixed $value, int $ttl): void
    {
        if (!self::enabled()) { return; }
        self::maybeGc();
        $path = self::path(self::version() . '|' . $key);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { return; }
        $tmp = $path . '.' . getmypid() . '.tmp';
        $payload = serialize(['exp' => time() + max(1, $ttl), 'v' => $value]);
        if (@file_put_contents($tmp, $payload) === false) { return; }
        if (!@rename($tmp, $path)) { @unlink($tmp); }
    }

    /** Drop one entry (used when the row behind it is modified). */
    public static function forget(string $key): void
    {
        if (count(self::$forgetKeys) < 4) { self::$forgetKeys[] = substr($key, 0, 40); }
        if (!self::enabled()) { return; }
        @unlink(self::path(self::version() . '|' . $key));
    }

    public static function remember(string $key, int $ttl, callable $fn): mixed
    {
        $value = self::get($key, $found);
        if ($found) { return $value; }
        $value = $fn();
        self::set($key, $value, $ttl);
        return $value;
    }

    /** Statistics for /api/health; never exposes data. */
    public static function stats(): array
    {
        $files = self::enabled() ? count(glob(self::dir() . '/q/*/*.cache') ?: []) : 0;
        return ['enabled' => self::enabled(), 'version' => self::version(), 'hits' => self::$hits,
            'misses' => self::$misses, 'files' => $files, 'writable' => self::enabled() ? is_writable(self::dir()) : false];
    }
}

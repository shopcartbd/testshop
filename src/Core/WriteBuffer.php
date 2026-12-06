<?php
declare(strict_types=1);
namespace AllStore\Core;

/**
 * Batches "high volume, low value" writes (page views, recently-viewed marks).
 *
 * Both are analytics rows created on nearly every page view. Each one would be
 * a separate network round trip to a remote database, which is far more
 * expensive than the information is worth. Rows are appended to a local file
 * and inserted with a single multi-row statement once the buffer is old or
 * large enough. If the filesystem is not usable the caller writes directly.
 */
final class WriteBuffer
{
    private const MAX_ROWS = 120;
    private const MAX_AGE = 20;
    private static bool $flushRegistered = false;

    public static function dir(): string
    {
        return APP_ROOT . '/storage/cache/buf';
    }

    private static function usable(): bool
    {
        if (!Cache::enabled()) { return false; }
        $dir = self::dir();
        if (is_dir($dir)) { return true; }
        return @mkdir($dir, 0775, true) || is_dir($dir);
    }

    /** Queue one row; returns false when the caller must write it directly. */
    public static function append(string $table, array $row): bool
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1 || $row === []) { return false; }
        if (!self::usable()) { return false; }
        $fh = @fopen(self::dir() . '/' . $table . '.jsonl', 'a');
        if (!is_resource($fh)) { return false; }
        $ok = false;
        try {
            if (flock($fh, LOCK_EX)) {
                $ok = fwrite($fh, (string)json_encode($row) . "\n") !== false;
                fflush($fh);
                flock($fh, LOCK_UN);
            }
        } finally {
            fclose($fh);
        }
        self::registerFlush();
        self::flushIfDue();
        return $ok;
    }

    private static function registerFlush(): void
    {
        if (self::$flushRegistered) { return; }
        self::$flushRegistered = true;
        register_shutdown_function(static function (): void { self::flushIfDue(); });
    }

    /** Write the buffers out when they are large enough or have waited long enough. */
    public static function flushIfDue(bool $force = false): void
    {
        if (!self::usable()) { return; }
        foreach (glob(self::dir() . '/*.jsonl') ?: [] as $file) {
            $table = basename($file, '.jsonl');
            if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) { continue; }
            $size = @filesize($file);
            if ($size === false || $size === 0) { @unlink($file); continue; }
            $age = time() - (int)@filemtime($file);
            if (!$force && $age < self::MAX_AGE && $size < 4096) { continue; }
            try {
                self::flushFile($table, $file);
            } catch (\Throwable $e) {
                Logger::log('warning', 'write_buffer.flush_failed', ['table'=>$table, 'error'=>substr($e->getMessage(), 0, 120)]);
            }
        }
    }

    private static function flushFile(string $table, string $file): void
    {
        // Take the whole file atomically: racing workers must not double-insert.
        $claimed = $file . '.' . getmypid() . '.flushing';
        if (!@rename($file, $claimed)) { return; }
        $raw = (string)@file_get_contents($claimed);
        $rows = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '') { continue; }
            $row = json_decode($line, true);
            if (is_array($row) && $row !== []) { $rows[] = $row; }
        }
        if ($rows === []) { @unlink($claimed); return; }
        $limited = array_slice($rows, 0, self::MAX_ROWS);
        $leftover = array_slice($rows, self::MAX_ROWS);

        $columns = array_keys($limited[0]);
        foreach ($columns as $c) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', (string)$c) !== 1) { @unlink($claimed); return; }
        }
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ';
        $values = [];
        $params = [];
        foreach ($limited as $row) {
            $values[] = $placeholders;
            foreach ($columns as $c) { $params[] = $row[$c] ?? null; }
        }
        $sql .= implode(', ', $values);
        if ($table === 'recently_viewed') {
            $sql .= ' ON CONFLICT(user_key, product_id) DO UPDATE SET viewed_at=EXCLUDED.viewed_at';
        } else {
            $sql .= ' ON CONFLICT DO NOTHING';
        }
        Database::run($sql, $params);
        @unlink($claimed);
        if ($leftover !== []) {
            $fh = @fopen($file, 'a');
            if (is_resource($fh)) {
                foreach ($leftover as $row) { fwrite($fh, (string)json_encode($row) . "\n"); }
                fclose($fh);
            }
        }
    }
}

<?php
declare(strict_types=1);
namespace AllStore\Core;

/**
 * Zero-cost timing markers used by /api/diag to show where a request spends
 * its milliseconds. Nothing is logged or stored; when the handler never reads
 * the marks the only work done is a microtime() call per mark.
 */
final class Profiler
{
    public static float $t0 = 0.0;
    /** @var array<string,float> */
    public static array $marks = [];

    public static function start(): void
    {
        self::$t0 = microtime(true);
    }

    public static function mark(string $name): void
    {
        if (self::$t0 <= 0.0) { return; }
        self::$marks[$name] = round((microtime(true) - self::$t0) * 1000.0, 1);
    }

    /** @return array<string,float> milliseconds since request start per mark */
    public static function all(): array
    {
        return self::$marks;
    }
}

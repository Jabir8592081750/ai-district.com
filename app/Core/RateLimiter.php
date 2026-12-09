<?php
declare(strict_types=1);

namespace App\Core;

/** DB-backed attempt limiter (works on shared hosting without Redis). */
final class RateLimiter
{
    public static function tooMany(string $bucket, int $max, int $windowMinutes): bool
    {
        $count = (int) DB::value(
            'SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND created_at > (UTC_TIMESTAMP() - INTERVAL ? MINUTE)',
            [self::key($bucket), $windowMinutes]
        );
        return $count >= $max;
    }

    public static function hit(string $bucket): void
    {
        DB::run('INSERT INTO rate_limits (bucket, created_at) VALUES (?, UTC_TIMESTAMP())', [self::key($bucket)]);
    }

    public static function clear(string $bucket): void
    {
        DB::run('DELETE FROM rate_limits WHERE bucket = ?', [self::key($bucket)]);
    }

    public static function prune(): int
    {
        return DB::run('DELETE FROM rate_limits WHERE created_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)')->rowCount();
    }

    private static function key(string $bucket): string
    {
        return hash('sha256', $bucket);
    }
}

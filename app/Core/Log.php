<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Application log. Never pass passwords, tokens, API keys or message bodies here.
 * Keys that look sensitive are redacted defensively.
 */
final class Log
{
    private static ?string $lastRef = null;
    private const SENSITIVE = '/pass|secret|token|key|cookie|authorization/i';

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function lastRef(): ?string
    {
        return self::$lastRef;
    }

    private static function write(string $level, string $message, array $context): void
    {
        foreach ($context as $k => $v) {
            if (preg_match(self::SENSITIVE, (string) $k)) {
                $context[$k] = '[redacted]';
            }
        }
        self::$lastRef = bin2hex(random_bytes(4));
        $line = sprintf(
            "[%s] %s ref=%s %s %s\n",
            gmdate('Y-m-d\TH:i:s\Z'),
            $level,
            self::$lastRef,
            $message,
            $context ? json_encode($context, JSON_UNESCAPED_SLASHES) : ''
        );
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}

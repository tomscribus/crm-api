<?php
/**
 * Structured logger for the API.
 *
 * - Always prefixes the line with `[api req=xxxxxxxxxxxx]` (12 hex chars).
 * - Serialises an optional context map as compact JSON.
 * - Goes to the configured PHP error log (set in bootstrap.php).
 *
 * The request id is read from `$GLOBALS['requestId']` (populated very early
 * by bootstrap.php). When it is missing — e.g. fatal errors before bootstrap —
 * we emit `req=-` so the line still parses correctly.
 */

final class Logger
{
    public static function requestId(): string
    {
        $rid = $GLOBALS['requestId'] ?? null;
        return is_string($rid) && $rid !== '' ? $rid : '-';
    }

    /**
     * @param array<string, mixed> $ctx
     */
    public static function error(string $msg, array $ctx = []): void
    {
        self::write('error', $msg, $ctx);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    public static function warn(string $msg, array $ctx = []): void
    {
        self::write('warn', $msg, $ctx);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    public static function info(string $msg, array $ctx = []): void
    {
        self::write('info', $msg, $ctx);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function write(string $level, string $msg, array $ctx): void
    {
        $line = sprintf(
            '[api req=%s] %s %s',
            self::requestId(),
            strtoupper($level),
            $msg
        );
        if ($ctx) {
            $line .= ' ctx=' . json_encode(
                $ctx,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
        }
        error_log($line);
    }
}

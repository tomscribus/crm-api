<?php
/**
 * RateLimiter — fixed-window 1 minute counter.
 *
 * - Portable D1 (no Lua, no Redis, no APCu).
 * - One row per (subject_kind, subject_id, window_start_minute).
 * - On every request: increment via `INSERT ... ON DUPLICATE KEY UPDATE`.
 *   If the resulting count exceeds the limit → 429.
 *
 * Subjects:
 *   - `pat`  : authenticated via Personal Access Token  → subject_id = "tk:<token_id>"
 *   - `user` : authenticated via cookie JWT             → subject_id = "u:<crm_user_id>"
 *   - `ip`   : unauthenticated                          → subject_id = "ip:<ip>"
 *
 * Default limits (overridable via Config 'RATE_LIMITS'):
 *   - pat  : 600 req/min
 *   - user : 1200 req/min
 *   - ip   : 300 req/min
 *
 * Output headers (always set on authenticated routes):
 *   - X-RateLimit-Limit
 *   - X-RateLimit-Remaining
 *   - X-RateLimit-Reset    (unix timestamp, end of current window)
 *
 * On reject: `Retry-After: <seconds-until-reset>`.
 */

require_once __DIR__ . '/legacy/LegacyDb.php';
require_once __DIR__ . '/Logger.php';

final class RateLimiter
{
    private const DEFAULTS = [
        'pat'  => 600,
        'user' => 1200,
        'ip'   => 300,
    ];

    private static bool $tableChecked = false;

    /**
     * Identify the calling subject from the auth state and apply the limit.
     * Returns silently when allowed; emits 429 + exits when rejected.
     *
     * @param 'pat'|'user'|'ip' $kind
     */
    public static function enforce(string $kind, string $subjectId): void
    {
        $limit = self::limitFor($kind);
        if ($limit <= 0) {
            return; // disabled
        }

        try {
            $now         = time();
            $windowStart = $now - ($now % 60);
            $windowEnd   = $windowStart + 60;

            $count = self::incrementAndCount($kind, $subjectId, $windowStart);

            $remaining = max(0, $limit - $count);
            if (!headers_sent()) {
                header('X-RateLimit-Limit: ' . $limit);
                header('X-RateLimit-Remaining: ' . $remaining);
                header('X-RateLimit-Reset: ' . $windowEnd);
            }

            if ($count > $limit) {
                $retry = max(1, $windowEnd - $now);
                Logger::warn('rate_limit.exceeded', [
                    'kind'    => $kind,
                    'subject' => $subjectId,
                    'count'   => $count,
                    'limit'   => $limit,
                ]);
                Response::tooManyRequests('Rate limit exceeded', $retry);
            }
        } catch (\Throwable $e) {
            // Never block legitimate traffic on a rate-limit infra issue.
            Logger::error('rate_limit.infra_error', ['error' => $e->getMessage()]);
        }
    }

    private static function limitFor(string $kind): int
    {
        $cfg = $GLOBALS['__rate_limits_cache'] ?? null;
        if ($cfg === null) {
            $cfg = self::DEFAULTS;
            // Allow override from config.local.php under key 'RATE_LIMITS'.
            // Stored as ['pat' => 600, ...] (integers).
            $values = self::readConfigArray('RATE_LIMITS');
            foreach ($values as $k => $v) {
                if (is_string($k) && is_numeric($v)) {
                    $cfg[$k] = (int) $v;
                }
            }
            $GLOBALS['__rate_limits_cache'] = $cfg;
        }
        return (int) ($cfg[$kind] ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readConfigArray(string $key): array
    {
        $reflection = new ReflectionClass(Config::class);
        $prop = $reflection->getProperty('values');
        $prop->setAccessible(true);
        $values = $prop->getValue();
        if (!is_array($values)) return [];
        $v = $values[$key] ?? null;
        return is_array($v) ? $v : [];
    }

    private static function incrementAndCount(string $kind, string $subjectId, int $windowStart): int
    {
        self::ensureTable();
        $db = LegacyDb::singleton();

        $kindEsc = $db->escape($kind);
        $idEsc   = $db->escape(substr($subjectId, 0, 64));

        // Atomic upsert.
        $db->exec(
            "INSERT INTO sales_rate_limit_buckets (subject_kind, subject_id, window_start, count)
             VALUES ('{$kindEsc}', '{$idEsc}', {$windowStart}, 1)
             ON DUPLICATE KEY UPDATE count = count + 1"
        );

        $row = $db->fetchOne(
            "SELECT count FROM sales_rate_limit_buckets
             WHERE subject_kind = '{$kindEsc}' AND subject_id = '{$idEsc}' AND window_start = {$windowStart}
             LIMIT 1"
        );
        return (int) ($row['count'] ?? 0);
    }

    private static function ensureTable(): void
    {
        if (self::$tableChecked) return;
        $db = LegacyDb::singleton();
        $db->exec("CREATE TABLE IF NOT EXISTS sales_rate_limit_buckets (
            subject_kind  VARCHAR(8) NOT NULL,
            subject_id    VARCHAR(64) NOT NULL,
            window_start  INT NOT NULL,
            count         INT NOT NULL,
            PRIMARY KEY (subject_kind, subject_id, window_start),
            KEY idx_window (window_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii");
        self::$tableChecked = true;
    }

    /**
     * Best-effort housekeeping: prune buckets older than 1h. Called at most
     * once per process via static guard, only when chance ~ 1/100.
     */
    public static function maybePrune(): void
    {
        if (!self::$tableChecked) return;
        if (random_int(1, 100) !== 1) return;
        try {
            $cutoff = time() - 3600;
            LegacyDb::singleton()->exec(
                "DELETE FROM sales_rate_limit_buckets WHERE window_start < {$cutoff}"
            );
        } catch (\Throwable $e) {
            // ignore
        }
    }
}

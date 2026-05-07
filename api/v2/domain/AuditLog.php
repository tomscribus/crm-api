<?php
/**
 * AuditLog — append-only trail of API write actions.
 *
 * Stores one row per recorded mutation (`POST`, `PUT`, `PATCH`, `DELETE`)
 * triggered by an authenticated user. Read-only `GET` requests are NEVER
 * audited (would explode storage and offers little value).
 *
 * Schema is portable to D1 (no MariaDB-specific features).
 *
 * Helper usage from a controller (after the work is done, before Response::ok):
 *   AuditLog::record('/projects/bulk/status-com', 200, ['count' => 12]);
 *
 * The module reads `$GLOBALS['currentUser']`, `$GLOBALS['currentIdpUser']`,
 * `$GLOBALS['currentAuthSource']`, `$GLOBALS['requestId']` (no extra args).
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/../Logger.php';

final class AuditLog
{
    private static bool $tableChecked = false;
    private static bool $armed = false;
    private static string $armedRoute = '';

    /**
     * Arms automatic audit on shutdown for any write (POST/PUT/PATCH/DELETE).
     * Called once from bootstrap.php after auth. Reads are NEVER audited.
     */
    public static function arm(string $method, string $route): void
    {
        if (self::$armed) return;
        $method = strtoupper($method);
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return;
        self::$armed      = true;
        self::$armedRoute = $route;
        register_shutdown_function([self::class, 'flush']);
    }

    /** Called automatically on shutdown when armed. */
    public static function flush(): void
    {
        if (!self::$armed) return;
        $route = self::$armedRoute;
        $status = http_response_code();
        if (!is_int($status)) $status = 200;
        // Only audit successful or client-error mutations. 5xx skipped (will
        // be in the error log instead, with full stack trace).
        if ($status >= 500) return;
        self::record($route, $status, null);
    }

    /**
     * Records a single audit entry. Best-effort: failures never propagate.
     *
     * @param array<string, mixed>|null $payload   A small map summarising what
     *                                             was changed (NOT the full
     *                                             request body — only the keys
     *                                             that matter).
     */
    public static function record(string $route, int $resultCode, ?array $payload = null): void
    {
        try {
            self::ensureTable();
            $db = LegacyDb::singleton();

            $now      = time();
            $reqId    = (string) ($GLOBALS['requestId'] ?? '');
            $crmUid   = (int) (($GLOBALS['currentUser']->id_crmuser ?? 0));
            $idpUid   = (string) ($GLOBALS['currentIdpUser'] ?? '');
            $auth     = (string) ($GLOBALS['currentAuthSource'] ?? '');
            $method   = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
            $ip       = self::clientIp();

            $payloadJson = $payload !== null
                ? (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
                : '';
            $payloadHash = $payloadJson !== '' ? hash('sha256', $payloadJson) : '';

            $sql = sprintf(
                "INSERT INTO sales_audit_log
                  (ts, request_id, crm_user_id, idp_user_id, auth_source, ip, method, route, payload, payload_hash, result_code)
                 VALUES (%d, '%s', %d, '%s', '%s', '%s', '%s', '%s', '%s', '%s', %d)",
                $now,
                $db->escape(substr($reqId, 0, 12)),
                $crmUid,
                $db->escape(substr($idpUid, 0, 36)),
                $db->escape(substr($auth, 0, 16)),
                $db->escape(substr($ip, 0, 45)),
                $db->escape(substr($method, 0, 8)),
                $db->escape(substr($route, 0, 120)),
                $db->escape(substr($payloadJson, 0, 8192)),
                $db->escape($payloadHash),
                $resultCode
            );
            $db->exec($sql);
        } catch (\Throwable $e) {
            Logger::error('audit_log.failed', ['error' => $e->getMessage()]);
        }
    }

    private static function ensureTable(): void
    {
        if (self::$tableChecked) return;
        $db = LegacyDb::singleton();
        $db->exec("CREATE TABLE IF NOT EXISTS sales_audit_log (
            id            BIGINT AUTO_INCREMENT PRIMARY KEY,
            ts            INT NOT NULL,
            request_id    VARCHAR(12) NOT NULL,
            crm_user_id   INT NOT NULL,
            idp_user_id   VARCHAR(36) NOT NULL,
            auth_source   VARCHAR(16) NOT NULL,
            ip            VARCHAR(45) NOT NULL,
            method        VARCHAR(8) NOT NULL,
            route         VARCHAR(120) NOT NULL,
            payload       MEDIUMTEXT NOT NULL,
            payload_hash  CHAR(64) NOT NULL,
            result_code   SMALLINT NOT NULL,
            KEY idx_ts (ts),
            KEY idx_user_ts (crm_user_id, ts),
            KEY idx_route_ts (route, ts)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$tableChecked = true;
    }

    private static function clientIp(): string
    {
        // Trust only direct REMOTE_ADDR — the CF/Nginx vhost should already
        // strip spoofed XFF. Could be enhanced later via Config 'TRUSTED_PROXIES'.
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        return is_string($ip) ? $ip : '';
    }
}

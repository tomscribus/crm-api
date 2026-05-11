<?php
/**
 * Idempotency keys — RFC draft "Idempotency-Key" implementation.
 *
 * Behaviour:
 *   - Header `Idempotency-Key: <client-chosen-string, max 80 chars>`.
 *   - Scope:  per (subject_id, key)  → no cross-user leakage.
 *   - First call:  computes payload_hash, runs the handler, captures the
 *                  HTTP status + JSON body, stores them, then echoes them.
 *   - Replay:      same key + same payload_hash  → returns the cached body.
 *   - Mismatch:    same key + different payload  → 409 IDEMPOTENCY_KEY_MISMATCH.
 *   - TTL:         24h (entries pruned opportunistically).
 *
 * Whitelisted routes (POST/PUT/PATCH/DELETE only):
 *   - /leads/inject
 *   - /projects/import/process
 *   - /projects/bulk/*
 *   - /projects/:id/...   (status-com, status-conf, recall, note)
 *
 * The capture mechanism uses output buffering. Controllers MUST stay on
 * the standard `Response::ok()/created()/error()` path (which calls
 * `exit`) — the buffer is flushed by the shutdown handler.
 */

require_once __DIR__ . '/legacy/LegacyDb.php';
require_once __DIR__ . '/Logger.php';

final class Idempotency
{
    public const HEADER = 'HTTP_IDEMPOTENCY_KEY';
    public const TTL_SECONDS = 86400;
    public const MAX_KEY_LENGTH = 80;

    /** @var array<int, string> */
    private const PROTECTED_PREFIXES = [
        '/leads/inject',
        '/projects/import/process',
        '/projects/bulk/',
        '/projects/',
        '/me/webhooks',
        '/me/api-tokens',
    ];

    private static bool $tableChecked = false;
    private static ?string $activeKey = null;
    private static ?string $activeSubject = null;
    private static ?string $activePayloadHash = null;
    private static bool $bufferActive = false;

    /**
     * Called from bootstrap.php after auth.
     *  - On replay: emits the cached response and exits (does not return).
     *  - On first hit: opens an output buffer to capture the response.
     *  - On mismatch: emits 409 and exits.
     *  - When the route is not protected or no header given: returns silently.
     */
    public static function handle(string $method, string $path, string $subjectId): void
    {
        $method = strtoupper($method);
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return;
        if (!self::isProtected($path)) return;

        $key = self::readKey();
        if ($key === null) return; // header optional; not required to use the API

        $rawBody     = self::readRawBody();
        $payloadHash = hash('sha256', $method . ' ' . $path . "\n" . $rawBody);

        try {
            self::ensureTable();
            $existing = self::lookup($key, $subjectId);

            if ($existing !== null) {
                if ($existing['payload_hash'] !== $payloadHash) {
                    Logger::warn('idempotency.mismatch', [
                        'key'     => $key,
                        'subject' => $subjectId,
                        'route'   => $method . ' ' . $path,
                    ]);
                    Response::error(409, 'IDEMPOTENCY_KEY_MISMATCH',
                        'Idempotency-Key was already used with a different payload',
                        ['key' => $key]
                    );
                }
                http_response_code((int) $existing['status']);
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                    header('Idempotent-Replay: true');
                }
                echo $existing['body'];
                exit;
            }

            self::$activeKey         = $key;
            self::$activeSubject     = $subjectId;
            self::$activePayloadHash = $payloadHash;
            self::$bufferActive      = true;

            ob_start();
            register_shutdown_function([self::class, 'commit']);
        } catch (\Throwable $e) {
            Logger::error('idempotency.infra_error', ['error' => $e->getMessage()]);
            // Fall through: better to risk a duplicate than to drop the request.
        }
    }

    /** Called automatically on shutdown. Stores the captured response. */
    public static function commit(): void
    {
        if (!self::$bufferActive) return;
        self::$bufferActive = false;

        $body = '';
        if (ob_get_level() > 0) {
            $body = (string) ob_get_clean();
        }
        echo $body;

        $status = http_response_code();
        if (!is_int($status)) $status = 200;

        // Don't cache 5xx — those are likely transient.
        if ($status >= 500) return;

        try {
            $db = LegacyDb::singleton();
            $now = time();
            $sql = sprintf(
                "INSERT IGNORE INTO sales_idempotency_keys
                  (idem_key, subject_id, payload_hash, status, body, created_at)
                 VALUES ('%s', '%s', '%s', %d, '%s', %d)",
                $db->escape((string) self::$activeKey),
                $db->escape((string) self::$activeSubject),
                $db->escape((string) self::$activePayloadHash),
                $status,
                $db->escape($body),
                $now
            );
            $db->exec($sql);
        } catch (\Throwable $e) {
            Logger::error('idempotency.commit_failed', ['error' => $e->getMessage()]);
        }
    }

    private static function readKey(): ?string
    {
        $raw = $_SERVER[self::HEADER] ?? '';
        if ($raw === '' && function_exists('apache_request_headers')) {
            $hs = apache_request_headers();
            $raw = $hs['Idempotency-Key'] ?? $hs['idempotency-key'] ?? '';
        }
        if (!is_string($raw) || $raw === '') return null;
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > self::MAX_KEY_LENGTH) return null;
        if (!preg_match('#^[A-Za-z0-9._:\-]+$#', $raw)) return null;
        return $raw;
    }

    private static function readRawBody(): string
    {
        static $cached = null;
        if ($cached !== null) return $cached;
        $raw = file_get_contents('php://input');
        $cached = is_string($raw) ? $raw : '';
        return $cached;
    }

    private static function isProtected(string $path): bool
    {
        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) return true;
        }
        return false;
    }

    /**
     * @return array{payload_hash:string, status:int, body:string}|null
     */
    private static function lookup(string $key, string $subjectId): ?array
    {
        $db = LegacyDb::singleton();
        $row = $db->fetchOne(
            "SELECT payload_hash, status, body, created_at
             FROM sales_idempotency_keys
             WHERE idem_key = '" . $db->escape($key) . "'
               AND subject_id = '" . $db->escape($subjectId) . "'
             LIMIT 1"
        );
        if ($row === null) return null;
        $age = time() - (int) $row['created_at'];
        if ($age > self::TTL_SECONDS) {
            $db->exec(
                "DELETE FROM sales_idempotency_keys
                 WHERE idem_key = '" . $db->escape($key) . "'
                   AND subject_id = '" . $db->escape($subjectId) . "'"
            );
            return null;
        }
        return [
            'payload_hash' => (string) $row['payload_hash'],
            'status'       => (int) $row['status'],
            'body'         => (string) $row['body'],
        ];
    }

    private static function ensureTable(): void
    {
        if (self::$tableChecked) return;
        $db = LegacyDb::singleton();
        $db->exec("CREATE TABLE IF NOT EXISTS sales_idempotency_keys (
            idem_key      VARCHAR(80) NOT NULL,
            subject_id    VARCHAR(64) NOT NULL,
            payload_hash  CHAR(64) NOT NULL,
            status        SMALLINT NOT NULL,
            body          MEDIUMBLOB NOT NULL,
            created_at    INT NOT NULL,
            PRIMARY KEY (idem_key, subject_id),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        self::$tableChecked = true;
    }
}

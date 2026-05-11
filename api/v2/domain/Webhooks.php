<?php
/**
 * Webhooks - subscription store + event emitter.
 *
 * → Tables `sales_*` (D1-portable). NO `iso_*` touched.
 * → `Webhooks::emit($event, $payload)` enqueues one delivery row per matching
 *   webhook subscription and returns immediately. The HTTP POST itself is
 *   performed by the cron worker (`tools/webhook-dispatcher.php`).
 *
 * Backoff schedule (max 5 attempts) :
 *   1 min, 5 min, 30 min, 2 h, 12 h.
 *
 * Signature header (Stripe-style) emitted by the dispatcher :
 *   X-GVK-Signature: t=<unix_ts>,v1=<hex(hmac_sha256(secret, ts.body))>
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/../Logger.php';

final class Webhooks
{
    public const ALL_EVENTS = [
        'lead.injected',
        'lead.qualified',
        'project.created',
        'project.status_com_changed',
        'project.assigned',
        'project.signed',
        'project.installed',
        'project.paid',
    ];

    /** Max delivery attempts before marking the row as `failed`. */
    public const MAX_ATTEMPTS = 5;

    /** Backoff in seconds, indexed by attempt number (1-based). */
    public const BACKOFF_S = [60, 300, 1800, 7200, 43200];

    private LegacyDb $db;

    public function __construct(LegacyDb $db)
    {
        $this->db = $db;
    }

    public static function fromGlobals(): self
    {
        return new self(LegacyDb::singleton());
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $crmUserId): array
    {
        $rows = [];
        foreach ($this->db->fetchAll(
            "SELECT id, crm_user_id, url, events_json, description, active,
                    created_at, last_delivery_ts, last_delivery_status
             FROM sales_webhooks
             WHERE crm_user_id = " . (int) $crmUserId . "
             ORDER BY id DESC"
        ) as $r) {
            $rows[] = $this->mapRow($r);
        }
        return $rows;
    }

    public function findForUser(int $id, int $crmUserId): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT id, crm_user_id, url, events_json, description, active,
                    created_at, last_delivery_ts, last_delivery_status
             FROM sales_webhooks
             WHERE id = " . (int) $id . "
               AND crm_user_id = " . (int) $crmUserId . "
             LIMIT 1"
        );
        return $row !== null ? $this->mapRow($row) : null;
    }

    /**
     * @internal Used by the dispatcher to look up the secret without exposing
     *           it through the HTTP API.
     */
    public function findInternal(int $id): ?array
    {
        $row = $this->db->fetchOne(
            "SELECT id, crm_user_id, url, secret, events_json, active
             FROM sales_webhooks
             WHERE id = " . (int) $id . " LIMIT 1"
        );
        if ($row === null) return null;
        $row['active'] = (int) $row['active'];
        return $row;
    }

    /**
     * @param list<string> $events
     * @return array{id:int, secret:string} The freshly generated secret is
     *         returned ONCE (creation only). It can never be retrieved again
     *         via the API; the caller must store it.
     */
    public function create(int $crmUserId, string $url, array $events, string $description = ''): array
    {
        $secret = bin2hex(random_bytes(32));
        $eventsJson = json_encode(array_values($events), JSON_UNESCAPED_SLASHES);
        $now = time();
        $this->db->exec(
            "INSERT INTO sales_webhooks
                (crm_user_id, url, secret, events_json, description, active, created_at)
             VALUES (
                " . (int) $crmUserId . ",
                '" . $this->db->escape($url) . "',
                '" . $this->db->escape($secret) . "',
                '" . $this->db->escape((string) $eventsJson) . "',
                '" . $this->db->escape($description) . "',
                1,
                " . $now . "
             )"
        );
        return ['id' => $this->db->lastInsertId(), 'secret' => $secret];
    }

    /**
     * @param array{url?:string, events?:list<string>, description?:string, active?:bool} $patch
     */
    public function update(int $id, int $crmUserId, array $patch): bool
    {
        $sets = [];
        if (array_key_exists('url', $patch)) {
            $sets[] = "url = '" . $this->db->escape((string) $patch['url']) . "'";
        }
        if (array_key_exists('events', $patch)) {
            $events = is_array($patch['events']) ? array_values($patch['events']) : [];
            $sets[] = "events_json = '" . $this->db->escape((string) json_encode($events, JSON_UNESCAPED_SLASHES)) . "'";
        }
        if (array_key_exists('description', $patch)) {
            $sets[] = "description = '" . $this->db->escape((string) $patch['description']) . "'";
        }
        if (array_key_exists('active', $patch)) {
            $sets[] = 'active = ' . ($patch['active'] ? 1 : 0);
        }
        if ($sets === []) return true;
        $this->db->exec(
            "UPDATE sales_webhooks SET " . implode(', ', $sets)
            . " WHERE id = " . (int) $id . " AND crm_user_id = " . (int) $crmUserId . " LIMIT 1"
        );
        return true;
    }

    public function delete(int $id, int $crmUserId): void
    {
        $this->db->exec(
            "DELETE FROM sales_webhooks WHERE id = " . (int) $id
            . " AND crm_user_id = " . (int) $crmUserId . " LIMIT 1"
        );
        $this->db->exec(
            "DELETE FROM sales_webhook_deliveries WHERE webhook_id = " . (int) $id
        );
    }

    /**
     * Enqueue one delivery row per active subscription matching `$event`.
     * Returns the number of deliveries enqueued (0 = nobody listening).
     *
     * Failures here MUST NOT bubble up — emit is best-effort and never blocks
     * the originating request.
     */
    public function emit(string $event, array $payload): int
    {
        try {
            $rows = $this->db->fetchAll(
                "SELECT id, events_json
                 FROM sales_webhooks
                 WHERE active = 1"
            );
        } catch (\Throwable $e) {
            Logger::error('webhooks.emit_lookup_failed', ['error' => $e->getMessage(), 'event' => $event]);
            return 0;
        }
        $now = time();
        $count = 0;
        foreach ($rows as $r) {
            $events = json_decode((string) $r['events_json'], true);
            if (!is_array($events) || !in_array($event, $events, true)) continue;
            try {
                $this->enqueueDelivery((int) $r['id'], $event, $payload, $now);
                $count++;
            } catch (\Throwable $e) {
                Logger::error('webhooks.emit_enqueue_failed', [
                    'error' => $e->getMessage(),
                    'webhook_id' => $r['id'],
                    'event' => $event,
                ]);
            }
        }
        return $count;
    }

    private function enqueueDelivery(int $webhookId, string $event, array $payload, int $now): void
    {
        $body = json_encode([
            'id'    => bin2hex(random_bytes(8)),
            'event' => $event,
            'ts'    => $now,
            'data'  => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->exec(
            "INSERT INTO sales_webhook_deliveries
                (webhook_id, event, payload_json, status, attempts, next_retry_at, created_at)
             VALUES (
                " . $webhookId . ",
                '" . $this->db->escape($event) . "',
                '" . $this->db->escape((string) $body) . "',
                'pending', 0, " . $now . ", " . $now . "
             )"
        );
    }

    /** @return list<array<string, mixed>> */
    public function listDeliveries(int $webhookId, int $crmUserId, int $limit = 50): array
    {
        $hook = $this->findForUser($webhookId, $crmUserId);
        if ($hook === null) return [];
        $limit = max(1, min(200, $limit));
        $rows = [];
        foreach ($this->db->fetchAll(
            "SELECT id, event, status, attempts, next_retry_at,
                    last_response_code, last_response_body,
                    created_at, delivered_at
             FROM sales_webhook_deliveries
             WHERE webhook_id = " . (int) $webhookId . "
             ORDER BY id DESC LIMIT " . $limit
        ) as $r) {
            $rows[] = [
                'id'                 => (int) $r['id'],
                'event'              => (string) $r['event'],
                'status'             => (string) $r['status'],
                'attempts'           => (int) $r['attempts'],
                'next_retry_at'      => (int) $r['next_retry_at'],
                'last_response_code' => $r['last_response_code'] !== null ? (int) $r['last_response_code'] : null,
                'last_response_body' => $r['last_response_body'] !== null ? (string) $r['last_response_body'] : null,
                'created_at'         => (int) $r['created_at'],
                'delivered_at'       => $r['delivered_at'] !== null ? (int) $r['delivered_at'] : null,
            ];
        }
        return $rows;
    }

    private function mapRow(array $r): array
    {
        $events = json_decode((string) ($r['events_json'] ?? '[]'), true);
        return [
            'id'                   => (int) $r['id'],
            'crm_user_id'          => (int) $r['crm_user_id'],
            'url'                  => (string) $r['url'],
            'events'               => is_array($events) ? array_values($events) : [],
            'description'          => (string) ($r['description'] ?? ''),
            'active'               => (int) $r['active'] === 1,
            'created_at'           => (int) $r['created_at'],
            'last_delivery_ts'     => $r['last_delivery_ts'] !== null ? (int) $r['last_delivery_ts'] : null,
            'last_delivery_status' => $r['last_delivery_status'] !== null ? (int) $r['last_delivery_status'] : null,
        ];
    }
}

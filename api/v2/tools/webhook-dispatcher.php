<?php
/**
 * webhook-dispatcher - cron worker (every minute) that flushes pending and
 * retryable webhook deliveries.
 *
 * Crontab :
 *   * * * * *  /usr/local/bin/php /var/www/vhosts/api.groupeverlaine.com/web/api/v2/tools/webhook-dispatcher.php >> /var/log/webhook-dispatcher.log 2>&1
 *
 * Or via Docker :
 *   docker exec groupeverlaine_php php /var/www/vhosts/api.groupeverlaine.com/web/api/v2/tools/webhook-dispatcher.php
 *
 * Behaviour :
 *   - Picks up to 100 deliveries with `status IN ('pending','failed_retry')`
 *     and `next_retry_at <= NOW()`.
 *   - Sends them via `WebhookSender::send()`.
 *   - On 2xx → status=`delivered`, `delivered_at=NOW()`, increments stats on
 *     the parent webhook row.
 *   - On non-2xx → schedule next attempt with exponential backoff. After
 *     `Webhooks::MAX_ATTEMPTS` total attempts → status=`failed`.
 *   - All errors are best-effort, never exit nonzero (cron should keep running).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "webhook-dispatcher must be run from CLI\n");
    exit(1);
}

require_once __DIR__ . '/../../../inc/isobl.php';
require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/../domain/Webhooks.php';
require_once __DIR__ . '/WebhookSender.php';
require_once __DIR__ . '/../Logger.php';

$startedAt = microtime(true);
$db = LegacyDb::singleton();
$now = time();
$batchSize = 100;

$rows = $db->fetchAll(
    "SELECT id, webhook_id, event, payload_json, attempts
     FROM sales_webhook_deliveries
     WHERE status IN ('pending','failed') AND attempts < " . Webhooks::MAX_ATTEMPTS
    . " AND next_retry_at <= " . $now
    . " ORDER BY id ASC LIMIT " . $batchSize
);
$rows = is_array($rows) ? $rows : iterator_to_array($rows);

$delivered = 0;
$failedRetry = 0;
$failedFinal = 0;
$store = Webhooks::fromGlobals();

foreach ($rows as $row) {
    $deliveryId = (int) $row['id'];
    $webhookId  = (int) $row['webhook_id'];
    $hook = $store->findInternal($webhookId);
    if ($hook === null || (int) $hook['active'] !== 1) {
        $db->exec(
            "UPDATE sales_webhook_deliveries
             SET status='failed', last_response_body='webhook missing or inactive'
             WHERE id = " . $deliveryId
        );
        $failedFinal++;
        continue;
    }

    $attemptIndex = ((int) $row['attempts']) + 1; // human-friendly 1-based
    $result = WebhookSender::send(
        (string) $hook['url'],
        (string) $hook['secret'],
        (string) $row['event'],
        (string) $row['payload_json']
    );

    if ($result['ok']) {
        $db->exec(
            "UPDATE sales_webhook_deliveries
             SET status='delivered',
                 attempts = " . $attemptIndex . ",
                 last_response_code = " . $result['code'] . ",
                 last_response_body = '" . $db->escape($result['body']) . "',
                 delivered_at = " . time() . "
             WHERE id = " . $deliveryId
        );
        $db->exec(
            "UPDATE sales_webhooks
             SET last_delivery_ts = " . time() . ", last_delivery_status = " . $result['code']
            . " WHERE id = " . $webhookId
        );
        $delivered++;
        continue;
    }

    if ($attemptIndex >= Webhooks::MAX_ATTEMPTS) {
        $db->exec(
            "UPDATE sales_webhook_deliveries
             SET status='failed',
                 attempts = " . $attemptIndex . ",
                 last_response_code = " . $result['code'] . ",
                 last_response_body = '" . $db->escape($result['body']) . "'
             WHERE id = " . $deliveryId
        );
        $db->exec(
            "UPDATE sales_webhooks
             SET last_delivery_ts = " . time() . ", last_delivery_status = " . $result['code']
            . " WHERE id = " . $webhookId
        );
        $failedFinal++;
        continue;
    }

    $backoff = Webhooks::BACKOFF_S[$attemptIndex] ?? end(Webhooks::BACKOFF_S);
    $nextRetry = time() + (int) $backoff;
    $db->exec(
        "UPDATE sales_webhook_deliveries
         SET status='failed',
             attempts = " . $attemptIndex . ",
             last_response_code = " . $result['code'] . ",
             last_response_body = '" . $db->escape($result['body']) . "',
             next_retry_at = " . $nextRetry . "
         WHERE id = " . $deliveryId
    );
    $failedRetry++;
}

$elapsed = (int) round((microtime(true) - $startedAt) * 1000);
fwrite(STDOUT, sprintf(
    "[%s] webhook-dispatcher: picked=%d delivered=%d retry=%d final_failed=%d elapsed_ms=%d\n",
    date('c'),
    count($rows),
    $delivered,
    $failedRetry,
    $failedFinal,
    $elapsed
));
exit(0);

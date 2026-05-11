<?php
/**
 * WebhooksApiController - personal webhook subscriptions for the current user.
 *
 * Cap : `webhooks.manage` (each user manages their own).
 *
 * Endpoints :
 *   GET    /me/webhooks                      → list my subscriptions
 *   GET    /me/webhooks/events               → list of supported events (catalog)
 *   POST   /me/webhooks                      → create + return secret ONCE
 *   GET    /me/webhooks/:id                  → fetch a single subscription
 *   PATCH  /me/webhooks/:id                  → enable/disable, change url/events
 *   DELETE /me/webhooks/:id                  → remove + purge deliveries
 *   POST   /me/webhooks/:id/test             → enqueue + dispatch a `test.ping`
 *   GET    /me/webhooks/:id/deliveries       → recent deliveries (debug)
 */

require_once __DIR__ . '/../domain/Webhooks.php';
require_once __DIR__ . '/../domain/Capabilities.php';

final class WebhooksApiController
{
    public static function index(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        Response::ok(['data' => Webhooks::fromGlobals()->listForUser($userId)]);
    }

    public static function events(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        Response::ok(['data' => Webhooks::ALL_EVENTS]);
    }

    public static function create(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $body = Request::json();

        $url = trim((string) ($body['url'] ?? ''));
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            Response::invalidField('url', 'A valid http(s) URL is required');
        }
        if (!preg_match('#^https?://#i', $url)) {
            Response::invalidField('url', 'URL must use http or https');
        }

        $events = $body['events'] ?? [];
        if (!is_array($events) || $events === []) {
            Response::invalidField('events', 'At least one event is required');
        }
        $invalid = array_values(array_diff($events, Webhooks::ALL_EVENTS));
        if ($invalid !== []) {
            Response::invalidField('events', 'Unknown event: ' . implode(', ', $invalid));
        }

        $description = trim((string) ($body['description'] ?? ''));
        if (strlen($description) > 200) {
            Response::invalidField('description', 'Description is limited to 200 characters');
        }

        $created = Webhooks::fromGlobals()->create($userId, $url, $events, $description);
        $hook = Webhooks::fromGlobals()->findForUser($created['id'], $userId);
        Response::created([
            'data'   => $hook,
            'secret' => $created['secret'], // returned ONCE on creation only
        ]);
    }

    public static function show(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $hook = Webhooks::fromGlobals()->findForUser($id, $userId);
        if ($hook === null) Response::notFound('Webhook not found');
        Response::ok(['data' => $hook]);
    }

    public static function update(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        if ($store->findForUser($id, $userId) === null) Response::notFound('Webhook not found');

        $body = Request::json();
        $patch = [];
        if (array_key_exists('url', $body)) {
            $url = trim((string) $body['url']);
            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                Response::invalidField('url', 'A valid http(s) URL is required');
            }
            $patch['url'] = $url;
        }
        if (array_key_exists('events', $body)) {
            $events = $body['events'];
            if (!is_array($events) || $events === []) {
                Response::invalidField('events', 'At least one event is required');
            }
            $invalid = array_values(array_diff($events, Webhooks::ALL_EVENTS));
            if ($invalid !== []) {
                Response::invalidField('events', 'Unknown event: ' . implode(', ', $invalid));
            }
            $patch['events'] = $events;
        }
        if (array_key_exists('description', $body)) {
            $desc = trim((string) $body['description']);
            if (strlen($desc) > 200) Response::invalidField('description', 'Limited to 200 characters');
            $patch['description'] = $desc;
        }
        if (array_key_exists('active', $body)) {
            $patch['active'] = (bool) $body['active'];
        }

        $store->update($id, $userId, $patch);
        Response::ok(['data' => $store->findForUser($id, $userId)]);
    }

    public static function delete(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        if ($store->findForUser($id, $userId) === null) Response::notFound('Webhook not found');
        $store->delete($id, $userId);
        Response::ok(['ok' => true]);
    }

    /**
     * Send a synchronous `test.ping` event to the registered URL and return the
     * downstream HTTP status. Useful for the user to debug their endpoint before
     * relying on background delivery.
     */
    public static function test(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        $hook = $store->findForUser($id, $userId);
        if ($hook === null) Response::notFound('Webhook not found');
        $internal = $store->findInternal($id);
        if ($internal === null) Response::notFound('Webhook not found');

        $body = json_encode([
            'id'    => bin2hex(random_bytes(8)),
            'event' => 'test.ping',
            'ts'    => time(),
            'data'  => ['hello' => 'world', 'sent_by' => 'test endpoint'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        require_once __DIR__ . '/../tools/WebhookSender.php';
        $result = WebhookSender::send((string) $internal['url'], (string) $internal['secret'], 'test.ping', (string) $body);

        Response::ok([
            'ok'              => $result['ok'],
            'response_code'   => $result['code'],
            'response_body'   => $result['body'],
            'duration_ms'     => $result['duration_ms'],
            'signature_used'  => $result['signature'],
        ]);
    }

    public static function deliveries(array $params): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::WEBHOOKS_MANAGE);
        $userId = self::userId();
        $id = (int) ($params['id'] ?? 0);
        $store = Webhooks::fromGlobals();
        if ($store->findForUser($id, $userId) === null) Response::notFound('Webhook not found');
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
        Response::ok(['data' => $store->listDeliveries($id, $userId, $limit)]);
    }

    private static function userId(): int
    {
        $user = $GLOBALS['currentUser'] ?? null;
        $id = (int) ($user->id_crmuser ?? 0);
        if ($id <= 0) Response::unauthorized();
        return $id;
    }
}

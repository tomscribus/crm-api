<?php
/**
 * Settings — generic CRUD on business "tags" (referentials).
 *
 * Thin orchestrator: validates inputs, delegates ALL SQL to
 * `legacy/LegacySettingsStore.php`, and returns standardised JSON.
 *
 * Routes (all guarded by `Caps::SETTINGS_MANAGE`):
 *   GET    /api/v2/settings
 *   GET    /api/v2/settings/:kind
 *   POST   /api/v2/settings/:kind                 { name, color?, ... }
 *   PATCH  /api/v2/settings/:kind/:id             { name?, color?, ... }
 *   DELETE /api/v2/settings/:kind/:id
 *   PATCH  /api/v2/settings/:kind/order           { ids: [...] }
 */

require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../legacy/LegacySettingsStore.php';

class SettingsApiController
{
    public static function kinds(): void
    {
        self::requireAdmin();
        Response::ok(['data' => (new LegacySettingsStore())->knownKinds()]);
    }

    public static function index(array $params): void
    {
        self::requireAdmin();
        $store = new LegacySettingsStore();
        $kind = self::pickKind($store, $params);
        Response::ok(['data' => $store->listAll($kind)]);
    }

    public static function create(array $params): void
    {
        self::requireAdmin();
        $store = new LegacySettingsStore();
        $kind = self::pickKind($store, $params);
        $body = Request::json();

        try {
            $id = $store->create($kind, $body);
        } catch (InvalidArgumentException $e) {
            Response::invalidField('name', $e->getMessage());
        }
        Response::created(['data' => $store->fetchOne($kind, $id)]);
    }

    public static function update(array $params): void
    {
        self::requireAdmin();
        $store = new LegacySettingsStore();
        $kind  = self::pickKind($store, $params);
        $id    = (int) ($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid id');
        $body = Request::json();

        try {
            $store->update($kind, $id, $body);
        } catch (InvalidArgumentException $e) {
            // "No fields to update" → 400 BAD_REQUEST
            // "Name cannot be empty" → 400 INVALID_FIELD
            $msg = $e->getMessage();
            if (str_contains($msg, 'Name')) Response::invalidField('name', $msg);
            Response::badRequest($msg);
        }
        Response::ok(['data' => $store->fetchOne($kind, $id)]);
    }

    public static function delete(array $params): void
    {
        self::requireAdmin();
        $store = new LegacySettingsStore();
        $kind  = self::pickKind($store, $params);
        $id    = (int) ($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid id');
        $store->delete($kind, $id);
        Response::ok(['ok' => true]);
    }

    public static function reorder(array $params): void
    {
        self::requireAdmin();
        $store = new LegacySettingsStore();
        $kind  = self::pickKind($store, $params);
        $body  = Request::json();
        $ids   = $body['ids'] ?? [];
        if (!is_array($ids) || !$ids) Response::missingFields(['ids']);
        try {
            $store->reorder($kind, $ids);
        } catch (InvalidArgumentException $e) {
            Response::badRequest($e->getMessage(), ['kind' => $kind]);
        }
        Response::ok(['ok' => true]);
    }

    private static function pickKind(LegacySettingsStore $store, array $params): string
    {
        $kind = (string) ($params['kind'] ?? '');
        try {
            $store->schema($kind);
        } catch (InvalidArgumentException $e) {
            Response::notFound('Unknown settings kind', ['kind' => $kind]);
        }
        return $kind;
    }

    private static function requireAdmin(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::SETTINGS_MANAGE);
    }
}

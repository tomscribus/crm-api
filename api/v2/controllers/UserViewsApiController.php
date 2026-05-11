<?php
/**
 * Vues sauvegardées partagées avec le CRM legacy.
 *
 * → Le contrôleur ne fait que valider les inputs et déléguer à
 *   `legacy/LegacyViewsStore.php`. Tout le SQL, le mapping des payloads et
 *   la persistance des vues "default" sont dans le store.
 */

require_once __DIR__ . '/../legacy/LegacyViewsStore.php';
require_once __DIR__ . '/../Logger.php';

class UserViewsApiController
{
    public static function index(): void
    {
        $user      = $GLOBALS['currentUser'];
        $idUser    = (int)$user->id_crmuser;
        $idProfil  = (int)($user->id_profil ?? 0);
        $type      = (string)($_GET['type'] ?? 'projects');

        $store = new LegacyViewsStore();
        if ($store->gridName($type) === null) {
            Response::invalidField('type', 'Unknown view type');
        }
        Response::ok(['data' => $store->listForUser($idUser, $idProfil, $type)]);
    }

    public static function create(): void
    {
        $user   = $GLOBALS['currentUser'];
        $idUser = (int)$user->id_crmuser;
        $body   = Request::json();
        Request::require($body, ['name', 'payload']);

        $name = trim((string)$body['name']);
        if ($name === '') Response::invalidField('name', 'View name is required');

        $type    = (string)($body['type'] ?? 'projects');
        $payload = is_array($body['payload']) ? $body['payload'] : [];
        $isDef   = !empty($body['is_default']);

        $store = new LegacyViewsStore();
        if ($store->gridName($type) === null) {
            Response::invalidField('type', 'Unknown view type');
        }
        try {
            $id = $store->create($idUser, $type, $name, $payload, $isDef);
        } catch (Throwable $e) {
            Logger::error('views.create_failed', ['error' => $e->getMessage(), 'user_id' => $idUser]);
            Response::serverError('Failed to create view');
        }
        Response::ok(['id' => $id]);
    }

    public static function update(array $params): void
    {
        $user   = $GLOBALS['currentUser'];
        $idUser = (int)$user->id_crmuser;
        $id     = (int)($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid view id');

        $body    = Request::json();
        $name    = isset($body['name'])    ? trim((string)$body['name']) : null;
        $payload = isset($body['payload']) && is_array($body['payload']) ? $body['payload'] : null;
        $isDef   = array_key_exists('is_default', $body) ? (bool)$body['is_default'] : null;

        $store = new LegacyViewsStore();
        try {
            $store->update($id, $idUser, $name, $payload, $isDef);
        } catch (RuntimeException $e) {
            Response::notFound('View not found');
        } catch (Throwable $e) {
            Logger::error('views.update_failed', ['error' => $e->getMessage(), 'view_id' => $id]);
            Response::serverError('Failed to update view');
        }
        Response::ok(['id' => $id]);
    }

    public static function delete(array $params): void
    {
        $idUser = (int)$GLOBALS['currentUser']->id_crmuser;
        $id     = (int)($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid view id');

        try {
            (new LegacyViewsStore())->delete($id, $idUser);
        } catch (Throwable $e) {
            Logger::error('views.delete_failed', ['error' => $e->getMessage(), 'view_id' => $id]);
            Response::serverError('Failed to delete view');
        }
        Response::ok(['deleted' => true]);
    }

    // ───── Sharing ──────────────────────────────────────────────────

    public static function listShares(array $params): void
    {
        $idUser = (int)$GLOBALS['currentUser']->id_crmuser;
        $id     = (int)($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid view id');

        try {
            $data = (new LegacyViewsStore())->listShares($id, $idUser);
        } catch (RuntimeException $e) {
            Response::notFound('View not found');
        }
        Response::ok(['data' => $data]);
    }

    public static function setShares(array $params): void
    {
        $idUser = (int)$GLOBALS['currentUser']->id_crmuser;
        $id     = (int)($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid view id');

        $body    = Request::json();
        $userIds = self::cleanIntArray($body['user_ids']   ?? []);
        $profIds = self::cleanIntArray($body['profil_ids'] ?? []);

        try {
            (new LegacyViewsStore())->setShares($id, $idUser, $userIds, $profIds);
        } catch (RuntimeException $e) {
            Response::notFound('View not found');
        }
        Response::ok(['ok' => true]);
    }

    public static function shareTargets(): void
    {
        $idUser = (int)$GLOBALS['currentUser']->id_crmuser;
        Response::ok((new LegacyViewsStore())->shareTargets($idUser));
    }

    private static function cleanIntArray($v): array
    {
        if (!is_array($v)) return [];
        $out = [];
        foreach ($v as $x) {
            $i = (int)$x;
            if ($i > 0) $out[$i] = $i;
        }
        return array_values($out);
    }
}

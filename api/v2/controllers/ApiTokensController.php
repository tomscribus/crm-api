<?php
/**
 * ApiTokensController - manages the current user's Personal Access Tokens.
 *
 * Routes :
 *   GET    /me/api-tokens       → list (no raw token)
 *   POST   /me/api-tokens       → create (returns the raw token ONCE)
 *   DELETE /me/api-tokens/:id   → revoke
 */

require_once __DIR__ . '/../domain/ApiTokensStore.php';

final class ApiTokensController
{
    public static function index(): void
    {
        /** @var CrmUser $u */
        $u = $GLOBALS['currentUser'];
        Response::ok([
            'data' => (new ApiTokensStore())->listForUser((int)$u->id_crmuser),
        ]);
    }

    public static function create(): void
    {
        /** @var CrmUser $u */
        $u     = $GLOBALS['currentUser'];
        $idpId = $GLOBALS['currentIdpUser'] ?? '';
        $email = (string)($u->email ?? '');

        if (!is_string($idpId) || $idpId === '') {
            Response::error(409, 'NO_IDP_BINDING', 'Current session is not bound to an identity provider user');
        }

        $body = Request::json();
        $label = isset($body['label']) ? trim((string)$body['label']) : '';
        if ($label === '') {
            Response::invalidField('label', 'Label is required');
        }
        if (mb_strlen($label) > 100) {
            Response::invalidField('label', 'Label must be 100 characters or fewer');
        }

        $ttl = null;
        if (isset($body['expires_in_days']) && $body['expires_in_days'] !== null && $body['expires_in_days'] !== '') {
            if (!is_numeric($body['expires_in_days'])) {
                Response::invalidField('expires_in_days', 'expires_in_days must be a number');
            }
            $ttl = (int)$body['expires_in_days'];
            if ($ttl < 1 || $ttl > 3650) {
                Response::invalidField('expires_in_days', 'expires_in_days must be between 1 and 3650');
            }
        }

        $store = new ApiTokensStore();
        if ($store->countActiveForUser((int)$u->id_crmuser) >= ApiTokensStore::MAX_ACTIVE_PER_USER) {
            Response::error(429, 'TOKEN_LIMIT_REACHED', 'Maximum number of active tokens reached', [
                'limit' => ApiTokensStore::MAX_ACTIVE_PER_USER,
            ]);
        }

        try {
            $created = $store->create((int)$u->id_crmuser, $idpId, $email, $label, $ttl);
        } catch (InvalidArgumentException $e) {
            Response::badRequest($e->getMessage());
        }

        Response::created($created);
    }

    /** @param array{id?:string} $params */
    public static function delete(array $params): void
    {
        /** @var CrmUser $u */
        $u  = $GLOBALS['currentUser'];
        $id = isset($params['id']) ? (int)$params['id'] : 0;
        if ($id <= 0) {
            Response::invalidField('id', 'Invalid token id');
        }
        $ok = (new ApiTokensStore())->revoke((int)$u->id_crmuser, $id);
        Response::ok(['ok' => $ok]);
    }
}

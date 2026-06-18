<?php
/**
 * GET /estimates              - paginated list (created_by or affiliate_id filter)
 * GET /estimates/affiliate    - deprecated alias for GET /estimates?affiliate_id=
 * GET /estimates/:id          - single estimate
 */

require_once __DIR__ . '/../stores/EstimatesStore.php';

final class EstimatesApiController
{
    public static function index(): void
    {
        $crmuserId   = isset($_GET['crmuser_id'])   ? (int) $_GET['crmuser_id']   : 0;
        $affiliateId = isset($_GET['affiliate_id']) ? (int) $_GET['affiliate_id'] : 0;
        $store       = new EstimatesStore();

        // Point d'entrée unifié pour fee-manager : le CRM résout la population
        // (propriétaire d'agence / membre / interne) et tague feed_scope.
        if ($crmuserId > 0) {
            Response::ok($store->listForCrmuser($crmuserId, [
                'per_page' => isset($_GET['per_page']) ? (int) $_GET['per_page'] : 50,
                'page'     => isset($_GET['page'])     ? (int) $_GET['page']     : 1,
            ]));
            return;
        }

        if ($affiliateId > 0) {
            $result = $store->listForAffiliate($affiliateId, [
                'per_page' => isset($_GET['per_page']) ? (int) $_GET['per_page'] : 50,
                'page'     => isset($_GET['page'])     ? (int) $_GET['page']     : 1,
            ]);
        } else {
            $result = $store->list([
                'project_id' => isset($_GET['project_id']) ? (int) $_GET['project_id'] : null,
                'contact_id' => isset($_GET['contact_id']) ? (int) $_GET['contact_id'] : null,
                'created_by' => isset($_GET['created_by']) ? (int) $_GET['created_by'] : null,
                'per_page'   => isset($_GET['per_page'])   ? (int) $_GET['per_page']   : 50,
                'page'       => isset($_GET['page'])       ? (int) $_GET['page']       : 1,
            ]);
        }

        Response::ok($result);
    }

    // Liste des crmuser_ids qui ont des devis installés (candidats à un relevé).
    public static function installedCrmusers(): void
    {
        $store = new EstimatesStore();
        Response::ok(['data' => $store->installedCrmusers()]);
    }

    public static function affiliate(): void
    {
        $affiliateId = isset($_GET['affiliate_id']) ? (int) $_GET['affiliate_id'] : 0;
        $roles       = $GLOBALS['currentRoles'] ?? [];
        $isAdmin     = in_array('admin', $roles, true) || in_array('super_admin', $roles, true);

        if ($affiliateId <= 0 && !$isAdmin) {
            Response::invalidField('affiliate_id', 'affiliate_id is required');
        }

        $store  = new EstimatesStore();
        $result = $store->listForAffiliate($affiliateId > 0 ? $affiliateId : null, [
            'per_page' => isset($_GET['per_page']) ? (int) $_GET['per_page'] : 50,
            'page'     => isset($_GET['page'])     ? (int) $_GET['page']     : 1,
        ]);

        Response::ok($result);
    }

    public static function show(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid estimate id');

        $row = (new EstimatesStore())->findById($id);
        if ($row === null) Response::notFound('Estimate not found');

        Response::ok(['data' => $row]);
    }
}

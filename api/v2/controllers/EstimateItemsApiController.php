<?php
/**
 * GET /estimate-items       - paginated list (filterable by estimate_id, material_id, operation_type_id)
 * GET /estimate-items/:id   - single estimate item
 */

require_once __DIR__ . '/../stores/EstimateItemsStore.php';

final class EstimateItemsApiController
{
    public static function index(): void
    {
        $store  = new EstimateItemsStore();
        $result = $store->list([
            'estimate_id'        => isset($_GET['estimate_id'])        ? (int) $_GET['estimate_id']        : null,
            'material_id'        => isset($_GET['material_id'])        ? (int) $_GET['material_id']        : null,
            'operation_type_id'  => isset($_GET['operation_type_id'])  ? (int) $_GET['operation_type_id']  : null,
            'per_page'           => isset($_GET['per_page'])           ? (int) $_GET['per_page']           : 50,
            'page'               => isset($_GET['page'])               ? (int) $_GET['page']               : 1,
        ]);

        Response::ok($result);
    }

    public static function show(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid estimate item id');

        $row = (new EstimateItemsStore())->findById($id);
        if ($row === null) Response::notFound('Estimate item not found');

        Response::ok(['data' => $row]);
    }
}

<?php
/**
 * GET /materials       - paginated list (filterable by operation_type_id, category, brand, is_hidden)
 * GET /materials/:id   - single material
 */

require_once __DIR__ . '/../stores/MaterialsStore.php';

final class MaterialsApiController
{
    public static function index(): void
    {
        $filters = [
            'operation_type_id' => isset($_GET['operation_type_id']) ? (int)    $_GET['operation_type_id'] : null,
            'category'          => isset($_GET['category'])          ? (string) $_GET['category']          : null,
            'brand'             => isset($_GET['brand'])             ? (string) $_GET['brand']             : null,
            'per_page'          => isset($_GET['per_page'])          ? (int)    $_GET['per_page']          : 50,
            'page'              => isset($_GET['page'])              ? (int)    $_GET['page']              : 1,
        ];

        if (isset($_GET['is_hidden'])) {
            $filters['is_hidden'] = filter_var($_GET['is_hidden'], FILTER_VALIDATE_BOOLEAN);
        }

        Response::ok((new MaterialsStore())->list($filters));
    }

    public static function show(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid material id');

        $row = (new MaterialsStore())->findById($id);
        if ($row === null) Response::notFound('Material not found');

        Response::ok(['data' => $row]);
    }
}

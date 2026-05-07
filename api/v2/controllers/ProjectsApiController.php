<?php
/**
 * GET /projects       - paginated list (filterable by contact_id, sales_user_id, status_com_id, vendor_id, date_start, date_end)
 * GET /projects/:id   - single project
 */

require_once __DIR__ . '/../stores/ProjectsStore.php';

final class ProjectsApiController
{
    public static function index(): void
    {
        $store  = new ProjectsStore();
        $result = $store->list([
            'contact_id'    => isset($_GET['contact_id'])    ? (int)    $_GET['contact_id']    : null,
            'sales_user_id' => isset($_GET['sales_user_id']) ? (int)    $_GET['sales_user_id'] : null,
            'status_com_id' => isset($_GET['status_com_id']) ? (int)    $_GET['status_com_id'] : null,
            'vendor_id'     => isset($_GET['vendor_id'])     ? (int)    $_GET['vendor_id']     : null,
            'date_start'    => isset($_GET['date_start'])    ? (string) $_GET['date_start']    : null,
            'date_end'      => isset($_GET['date_end'])      ? (string) $_GET['date_end']      : null,
            'per_page'      => isset($_GET['per_page'])      ? (int)    $_GET['per_page']      : 50,
            'page'          => isset($_GET['page'])          ? (int)    $_GET['page']          : 1,
        ]);

        Response::ok($result);
    }

    public static function show(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) Response::invalidField('id', 'Invalid project id');

        $row = (new ProjectsStore())->findById($id);
        if ($row === null) Response::notFound('Project not found');

        Response::ok(['data' => $row]);
    }
}

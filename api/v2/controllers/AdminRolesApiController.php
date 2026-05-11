<?php
/**
 * AdminRolesApiController - administration de la matrice rôle IdP → caps.
 *
 * Endpoints (tous gardés par `Caps::SETTINGS_MANAGE`) :
 *   GET    /api/v2/admin/capabilities
 *   GET    /api/v2/admin/role-capabilities
 *   PUT    /api/v2/admin/role-capabilities/:role_id   { capabilities: [] }
 *   POST   /api/v2/admin/role-capabilities/seed       (idempotent)
 *
 * Source des rôles : appel HTTP `id.groupeverlaine.com/api/admin/roles`
 * via `IdpClient` (pas d'accès DB inter-services).
 */

require_once __DIR__ . '/../domain/Capabilities.php';
require_once __DIR__ . '/../domain/IdpClient.php';
require_once __DIR__ . '/../domain/RoleCapabilitiesStore.php';
require_once __DIR__ . '/../domain/UserCapabilityOverridesStore.php';
require_once __DIR__ . '/../legacy/LegacyRoles.php';
require_once __DIR__ . '/../Logger.php';

class AdminRolesApiController
{
    /** GET /api/v2/admin/capabilities */
    public static function capabilities(): void
    {
        self::requireAdmin();
        Response::ok(['data' => self::capabilitiesCatalog()]);
    }

    /**
     * GET /api/v2/admin/role-capabilities
     * → { roles: [{id,name,description,color,priority}],
     *     matrix: { role_id: [cap, ...] } }
     */
    public static function listMatrix(): void
    {
        self::requireAdmin();
        try {
            $roles = (new IdpClient())->listRoles(true);
        } catch (Throwable $e) {
            Logger::error('admin.list_roles_failed', ['error' => $e->getMessage()]);
            Response::upstreamError('Failed to fetch roles from identity provider');
        }
        $store  = new RoleCapabilitiesStore();
        $matrix = $store->matrix(array_map(fn($r) => $r['id'], $roles));

        $payload = ['roles' => $roles, 'matrix' => (object)$matrix];
        Response::ok($payload);
    }

    /**
     * PUT /api/v2/admin/role-capabilities/:role_id
     * body: { capabilities: ["projects.export", ...] }
     */
    public static function setForRole(array $params): void
    {
        self::requireAdmin();
        $roleId = trim((string)($params['role_id'] ?? ''));
        if ($roleId === '') Response::missingFields(['role_id']);

        $body = Request::json();
        $caps = is_array($body['capabilities'] ?? null) ? $body['capabilities'] : null;
        if ($caps === null) Response::missingFields(['capabilities']);

        try {
            (new RoleCapabilitiesStore())->setForRole($roleId, $caps);
        } catch (Throwable $e) {
            Logger::error('admin.set_role_caps_failed', ['error' => $e->getMessage(), 'role_id' => $roleId]);
            Response::serverError('Failed to update role capabilities');
        }
        Response::ok(['ok' => true, 'role_id' => $roleId, 'capabilities' => $caps]);
    }

    /**
     * POST /api/v2/admin/role-capabilities/seed
     * Pré-remplit la matrice à partir des défauts legacy (UNIQUEMENT pour les
     * rôles qui n'ont AUCUNE entrée — n'écrase rien).
     */
    public static function seedDefaults(): void
    {
        self::requireAdmin();
        try {
            $roles  = (new IdpClient())->listRoles(true);
            $matrix = LegacyRoles::defaultMatrixFor($roles);
            $count  = (new RoleCapabilitiesStore())->seedIfMissing($matrix);
        } catch (Throwable $e) {
            Logger::error('admin.seed_caps_failed', ['error' => $e->getMessage()]);
            Response::serverError('Failed to seed role capabilities');
        }
        Response::ok(['inserted' => $count, 'roles' => count($roles)]);
    }

    /**
     * GET /api/v2/admin/roles/:role_id/users
     * → liste des utilisateurs IdP qui ont ce rôle.
     */
    public static function usersForRole(array $params): void
    {
        self::requireAdmin();
        $roleId = trim((string)($params['role_id'] ?? ''));
        if ($roleId === '') Response::missingFields(['role_id']);
        try {
            $users = (new IdpClient())->listUsersByRole($roleId);
        } catch (Throwable $e) {
            Logger::error('admin.users_for_role_failed', ['error' => $e->getMessage(), 'role_id' => $roleId]);
            Response::upstreamError('Failed to fetch users from identity provider');
        }
        Response::ok(['data' => $users, 'role_id' => $roleId]);
    }

    /**
     * PUT /api/v2/admin/roles/:role_id/parent
     * body: { parent_role_id: string|null }
     *
     * Proxy vers `id.groupeverlaine.com/api/admin/roles` (l'IdP est seul
     * propriétaire du modèle de rôles ; sales ne fait que valider et
     * transmettre). La validation anti-cycle est faite côté IdP.
     */
    public static function setRoleParent(array $params): void
    {
        self::requireAdmin();
        $roleId = trim((string)($params['role_id'] ?? ''));
        if ($roleId === '') Response::missingFields(['role_id']);

        $body = Request::json();
        $parent = $body['parent_role_id'] ?? null;
        if ($parent !== null && !is_string($parent)) {
            Response::invalidField('parent_role_id', 'parent_role_id must be a string or null');
        }

        try {
            $idp   = new IdpClient();
            $roles = $idp->listRoles(true);
            $current = null;
            foreach ($roles as $r) {
                if ($r['id'] === $roleId) { $current = $r; break; }
            }
            if (!$current) Response::notFound('Role not found');

            $payload = [
                'id'              => $current['id'],
                'name'            => $current['name'],
                'description'     => $current['description'] ?? null,
                'color'           => $current['color'] ?? null,
                'priority'        => $current['priority'] ?? 0,
                'parent_role_id'  => $parent === '' ? null : $parent,
            ];
            $idp->putJson('/api/admin/roles', $payload);
        } catch (Throwable $e) {
            Logger::error('admin.set_role_parent_failed', ['error' => $e->getMessage(), 'role_id' => $roleId]);
            Response::upstreamError('Failed to update role parent on identity provider');
        }

        Response::ok(['ok' => true, 'role_id' => $roleId, 'parent_role_id' => $parent]);
    }

    /**
     * GET  /api/v2/admin/users/:user_id/capability-overrides
     * → { grant: string[], deny: string[] }
     */
    public static function getUserOverrides(array $params): void
    {
        self::requireAdmin();
        $userId = trim((string)($params['user_id'] ?? ''));
        if ($userId === '') Response::missingFields(['user_id']);
        Response::ok((new UserCapabilityOverridesStore())->forUser($userId));
    }

    /**
     * PUT /api/v2/admin/users/:user_id/capability-overrides
     * body: { grant: string[], deny: string[] }
     */
    public static function setUserOverrides(array $params): void
    {
        self::requireAdmin();
        $userId = trim((string)($params['user_id'] ?? ''));
        if ($userId === '') Response::missingFields(['user_id']);

        $body  = Request::json();
        $grant = is_array($body['grant'] ?? null) ? $body['grant'] : [];
        $deny  = is_array($body['deny']  ?? null) ? $body['deny']  : [];

        try {
            (new UserCapabilityOverridesStore())->setForUser($userId, $grant, $deny);
        } catch (InvalidArgumentException $e) {
            Response::badRequest($e->getMessage());
        } catch (Throwable $e) {
            Logger::error('admin.set_user_overrides_failed', ['error' => $e->getMessage(), 'user_id' => $userId]);
            Response::serverError('Failed to update user capability overrides');
        }
        Response::ok(['ok' => true, 'user_id' => $userId, 'grant' => $grant, 'deny' => $deny]);
    }

    /**
     * Catalog of capabilities (English labels + display group).
     * @return array<int, array{id:string,label:string,group:string}>
     */
    private static function capabilitiesCatalog(): array
    {
        $L = [
            Caps::PROJECTS_LIST_ALL    => ['View all projects',           'Projects'],
            Caps::PROJECTS_LIST_TEAM   => ['View team projects',          'Projects'],
            Caps::PROJECTS_LIST_OWN    => ['View own projects only',      'Projects'],
            Caps::PROJECTS_EXPORT      => ['Export (CSV / XLSX)',         'Projects'],
            Caps::PROJECTS_EDIT        => ['Edit a project',              'Projects'],
            Caps::PROJECTS_CREATE      => ['Create a new lead',           'Projects'],

            Caps::PROJECTS_BULK_STATUS  => ['Bulk status change',          'Bulk actions'],
            Caps::PROJECTS_BULK_ASSIGN  => ['Bulk assign sales/assistant', 'Bulk actions'],
            Caps::PROJECTS_BULK_CAMPAIN => ['Bulk assign campaign',        'Bulk actions'],
            Caps::PROJECTS_BULK_VENDOR  => ['Bulk assign vendor',          'Bulk actions'],
            Caps::PROJECTS_BULK_TYPE    => ['Bulk assign case type',       'Bulk actions'],
            Caps::PROJECTS_BULK_FILTER  => ['Bulk assign free filter',     'Bulk actions'],
            Caps::PROJECTS_BULK_EMAIL   => ['Bulk send email',             'Bulk actions'],
            Caps::PROJECTS_BULK_SMS     => ['Bulk send SMS',               'Bulk actions'],
            Caps::PROJECTS_BULK_DELETE  => ['Delete / duplicate / recycle', 'Destructive'],
            Caps::PROJECTS_IMPORT       => ['XLSX import',                 'Destructive'],

            Caps::VIEWS_MANAGE    => ['Manage saved views',          'Views'],
            Caps::SETTINGS_MANAGE => ['Access admin settings',       'Administration'],

            Caps::LEADS_LIST   => ['Read injected leads',        'Leads'],
            Caps::LEADS_INJECT => ['Inject a new lead (API)',    'Leads'],

            Caps::SALES_READ     => ['Read own sales perf',      'Sales'],
            Caps::SALES_READ_ALL => ['Read all sales perf',      'Sales'],

            Caps::REPORTING_READ => ['Read reporting / funnel',  'Reporting'],

            Caps::INTEGRATIONS_PENNYLANE => ['Read Pennylane invoices/payments', 'Integrations'],
        ];
        $out = [];
        foreach (Caps::all() as $cap) {
            [$label, $group] = $L[$cap] ?? [$cap, 'Other'];
            $out[] = ['id' => $cap, 'label' => $label, 'group' => $group];
        }
        return $out;
    }

    private static function requireAdmin(): void
    {
        Caps::require($GLOBALS['currentCaps'] ?? [], Caps::SETTINGS_MANAGE);
    }
}

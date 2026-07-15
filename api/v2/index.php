<?php
/**
 * API v2 - Front controller.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Router.php';
require_once __DIR__ . '/controllers/MeApiController.php';
require_once __DIR__ . '/controllers/IdentityApiController.php';
require_once __DIR__ . '/controllers/ReferentialsApiController.php';
require_once __DIR__ . '/controllers/ProjectsApiController.php';
require_once __DIR__ . '/controllers/LegacyProjectsApiController.php';
require_once __DIR__ . '/controllers/ProjectsBulkApiController.php';
require_once __DIR__ . '/controllers/ProjectsDestructiveApiController.php';
require_once __DIR__ . '/controllers/ProjectsFeeStatusApiController.php';
require_once __DIR__ . '/controllers/ContactsApiController.php';
require_once __DIR__ . '/controllers/CommentsApiController.php';
require_once __DIR__ . '/controllers/ActivityApiController.php';
require_once __DIR__ . '/controllers/UserViewsApiController.php';
require_once __DIR__ . '/controllers/MessagingApiController.php';
require_once __DIR__ . '/controllers/ImportApiController.php';
require_once __DIR__ . '/controllers/SettingsApiController.php';
require_once __DIR__ . '/controllers/AdminRolesApiController.php';
require_once __DIR__ . '/controllers/ApiTokensController.php';
require_once __DIR__ . '/controllers/LeadsApiController.php';
require_once __DIR__ . '/controllers/SalesApiController.php';
require_once __DIR__ . '/controllers/ReportingApiController.php';
require_once __DIR__ . '/controllers/PennylaneApiController.php';
require_once __DIR__ . '/controllers/WebhooksApiController.php';
require_once __DIR__ . '/controllers/DocsController.php';
require_once __DIR__ . '/controllers/EstimatesApiController.php';
require_once __DIR__ . '/controllers/EstimateItemsApiController.php';
require_once __DIR__ . '/controllers/MaterialsApiController.php';

$router = new Router();

$router->get('/',             [DocsController::class, 'index']);
$router->get('/docs',         [DocsController::class, 'index']);
$router->get('/explorer',     [DocsController::class, 'explorer']);
$router->get('/openapi.json', [DocsController::class, 'openapi']);
$router->get('/postman.json', [DocsController::class, 'postman']);
$router->get('/bruno.zip',    [DocsController::class, 'bruno']);
$router->get('/n8n.json',     [DocsController::class, 'n8n']);
$router->get('/errors.json',  [DocsController::class, 'errors']);
$router->get('/health', function () { Response::send(200, ['ok' => true, 'service' => 'api', 'ts' => time()]); });

// Proxy JWKS de l'IdP (public) : un Worker Cloudflare ne peut pas fetch
// id.groupeverlaine.com lui-même, donc fee-manager récupère les clés via le CRM.
$router->get('/jwks', function () {
    try { Response::send(200, IdpAuth::loadJwks()); }
    catch (\Throwable $e) { Response::send(502, ['error' => 'JWKS unavailable']); }
});

$router->get('/me', [MeApiController::class, 'show']);
$router->get('/identity', [IdentityApiController::class, 'resolve']);

$router->get(   '/me/api-tokens',     [ApiTokensController::class, 'index']);
$router->post(  '/me/api-tokens',     [ApiTokensController::class, 'create']);
$router->delete('/me/api-tokens/:id', [ApiTokensController::class, 'delete']);

$router->get('/ref/status-com',     [ReferentialsApiController::class, 'statusCom']);
$router->get('/ref/types-dossier',  [ReferentialsApiController::class, 'typesDossier']);
$router->get('/ref/crmusers',       [ReferentialsApiController::class, 'crmusers']);
$router->get('/ref/managers',       [ReferentialsApiController::class, 'managers']);
$router->get('/ref/teams',          [ReferentialsApiController::class, 'teams']);
$router->get('/ref/master-ultimate',[ReferentialsApiController::class, 'masterUltimate']);
$router->get('/ref/campains',       [ReferentialsApiController::class, 'campains']);
$router->get('/ref/vendors',        [ReferentialsApiController::class, 'vendors']);
$router->get('/ref/free-filters',   [ReferentialsApiController::class, 'freeFilters']);
$router->get('/ref/status/:family', [ReferentialsApiController::class, 'statusFamily']);

// — New clean endpoints —
$router->get('/estimates',                  [EstimatesApiController::class,     'index']);
$router->get('/estimates/affiliate',        [EstimatesApiController::class,     'affiliate']);
$router->get('/estimates/installed-crmusers', [EstimatesApiController::class,   'installedCrmusers']);
$router->get('/estimates/:id',              [EstimatesApiController::class,     'show']);
$router->get('/estimate-items',     [EstimateItemsApiController::class, 'index']);
$router->get('/estimate-items/:id', [EstimateItemsApiController::class, 'show']);
$router->get('/materials',          [MaterialsApiController::class,     'index']);
$router->get('/materials/:id',      [MaterialsApiController::class,     'show']);

$router->get('/projects',     [ProjectsApiController::class, 'index']);
$router->get('/projects/:id', [ProjectsApiController::class, 'show']);

$router->patch('/projects/:id/status-com',  [LegacyProjectsApiController::class, 'updateStatusCom']);
$router->patch('/projects/:id/status-conf', [LegacyProjectsApiController::class, 'updateStatusConf']);
$router->patch('/projects/:id/recall',      [LegacyProjectsApiController::class, 'updateRecall']);
$router->patch('/projects/:id/note',        [LegacyProjectsApiController::class, 'updateNote']);

$router->get( '/projects/:id/comments', [CommentsApiController::class, 'index']);
$router->post('/projects/:id/comments', [CommentsApiController::class, 'create']);

$router->get( '/projects/:id/activity', [ActivityApiController::class, 'index']);

// fee-manager pose fee_status=1 sur les projets d'un relevé au moment du paiement.
$router->post('/projects/fee-status', [ProjectsFeeStatusApiController::class, 'markPaid']);

$router->post('/projects/bulk/status-com',   [ProjectsBulkApiController::class, 'statusCom']);
$router->post('/projects/bulk/assign',       [ProjectsBulkApiController::class, 'assign']);
$router->post('/projects/bulk/status/:family',[ProjectsBulkApiController::class, 'statusMetier']);
$router->post('/projects/bulk/campain',      [ProjectsBulkApiController::class, 'campain']);
$router->post('/projects/bulk/vendor',       [ProjectsBulkApiController::class, 'vendor']);
$router->post('/projects/bulk/type-dossier', [ProjectsBulkApiController::class, 'typeDossier']);
$router->post('/projects/bulk/free-filter',  [ProjectsBulkApiController::class, 'freeFilter']);

// Phase 12 - messagerie
$router->get('/ref/mail-templates',          [MessagingApiController::class, 'mailTemplates']);
$router->get('/ref/sms-templates',           [MessagingApiController::class, 'smsTemplates']);
$router->post('/projects/bulk/email',        [MessagingApiController::class, 'bulkEmail']);
$router->post('/projects/bulk/sms',          [MessagingApiController::class, 'bulkSms']);

// Phase 13 - actions destructives (super_admin / administratif)
$router->post('/projects/bulk/duplicate',    [ProjectsDestructiveApiController::class, 'duplicate']);
$router->post('/projects/bulk/recycle',      [ProjectsDestructiveApiController::class, 'recycle']);
$router->delete('/projects/bulk',            [ProjectsDestructiveApiController::class, 'delete']);

// Phase 14 - import XLSX
$router->post('/projects/import/preview',    [ImportApiController::class, 'preview']);
$router->post('/projects/import/process',    [ImportApiController::class, 'process']);

// Phase 11 - vues utilisateur (saved views + columns selector + sharing)
$router->get(   '/me/views',                 [UserViewsApiController::class, 'index']);
$router->post(  '/me/views',                 [UserViewsApiController::class, 'create']);
$router->get(   '/me/views/share-targets',   [UserViewsApiController::class, 'shareTargets']);
$router->patch( '/me/views/:id',             [UserViewsApiController::class, 'update']);
$router->delete('/me/views/:id',             [UserViewsApiController::class, 'delete']);
$router->get(   '/me/views/:id/shares',      [UserViewsApiController::class, 'listShares']);
$router->put(   '/me/views/:id/shares',      [UserViewsApiController::class, 'setShares']);

$router->get('/contacts/:id', [ContactsApiController::class, 'show']);

// Settings (admin) - CRUD générique sur référentiels métier
$router->get(   '/settings',                 [SettingsApiController::class, 'kinds']);
$router->get(   '/settings/:kind',           [SettingsApiController::class, 'index']);
$router->post(  '/settings/:kind',           [SettingsApiController::class, 'create']);
$router->patch( '/settings/:kind/order',     [SettingsApiController::class, 'reorder']);
$router->patch( '/settings/:kind/:id',       [SettingsApiController::class, 'update']);
$router->delete('/settings/:kind/:id',       [SettingsApiController::class, 'delete']);

// Admin - matrice rôle IdP -> capabilities sales (Lot 1)
$router->get(  '/admin/capabilities',                  [AdminRolesApiController::class, 'capabilities']);
$router->get(  '/admin/role-capabilities',             [AdminRolesApiController::class, 'listMatrix']);
$router->put(  '/admin/role-capabilities/:role_id',    [AdminRolesApiController::class, 'setForRole']);
$router->post( '/admin/role-capabilities/seed',        [AdminRolesApiController::class, 'seedDefaults']);
$router->get(  '/admin/roles/:role_id/users',          [AdminRolesApiController::class, 'usersForRole']);
$router->put(  '/admin/roles/:role_id/parent',         [AdminRolesApiController::class, 'setRoleParent']);
$router->get(  '/admin/users/:user_id/capability-overrides', [AdminRolesApiController::class, 'getUserOverrides']);
$router->put(  '/admin/users/:user_id/capability-overrides', [AdminRolesApiController::class, 'setUserOverrides']);

// Leads (iso_injections_track) — port jarvis-bridge
$router->get( '/leads',         [LeadsApiController::class, 'index']);
$router->get( '/leads/stats',   [LeadsApiController::class, 'stats']);
$router->get( '/leads/:id',     [LeadsApiController::class, 'show']);
$router->post('/leads/inject',  [LeadsApiController::class, 'inject']);

// Sales (commerciaux + perfs) — port jarvis-bridge sales_*
$router->get('/sales/users',              [SalesApiController::class, 'users']);
$router->get('/sales/users/:user_id',     [SalesApiController::class, 'show']);
$router->get('/sales/categories',   [SalesApiController::class, 'categories']);
$router->get('/sales/performance',  [SalesApiController::class, 'performance']);
$router->get('/sales/details',      [SalesApiController::class, 'details']);
$router->get('/sales/deals',        [SalesApiController::class, 'deals']);

// Reporting (funnel + conversions + treasury + builder) — port jarvis-bridge reporting
$router->get( '/reporting/bootstrap',                 [ReportingApiController::class, 'bootstrap']);
$router->get( '/reporting/funnel',                    [ReportingApiController::class, 'funnel']);
$router->get( '/reporting/funnel/structure',          [ReportingApiController::class, 'funnelStructure']);
$router->get( '/reporting/funnel/node',               [ReportingApiController::class, 'funnelNode']);
$router->get( '/reporting/funnel/nodes',              [ReportingApiController::class, 'funnelNodes']);
$router->get( '/reporting/funnel/by-source',          [ReportingApiController::class, 'funnelBySource']);
$router->get( '/reporting/funnel/by-vendor',          [ReportingApiController::class, 'funnelByVendor']);
$router->get( '/reporting/funnel/details',            [ReportingApiController::class, 'funnelDetails']);
$router->post('/reporting/funnel/builder',            [ReportingApiController::class, 'funnelBuilder']);
$router->get( '/reporting/conversions/years',         [ReportingApiController::class, 'conversionYears']);
$router->get( '/reporting/conversions/months',        [ReportingApiController::class, 'conversionMonths']);
$router->get( '/reporting/conversions/weeks',         [ReportingApiController::class, 'conversionWeeks']);
$router->get( '/reporting/conversions/distribution',  [ReportingApiController::class, 'conversionDistribution']);
$router->get( '/reporting/treasury/performance',      [ReportingApiController::class, 'treasuryPerformance']);
$router->get( '/reporting/treasury/details',          [ReportingApiController::class, 'treasuryDetails']);
$router->get( '/reporting/refs/sources',              [ReportingApiController::class, 'refsSources']);
$router->get( '/reporting/refs/types-opes',           [ReportingApiController::class, 'refsTypesOpes']);
$router->get( '/reporting/refs/vendors',              [ReportingApiController::class, 'refsVendors']);
$router->get( '/reporting/refs/conversion-types',     [ReportingApiController::class, 'refsConversionTypes']);

// Integrations (Pennylane) — port jarvis-bridge pennylane_*
$router->get('/integrations/pennylane/invoices', [PennylaneApiController::class, 'invoices']);
$router->get('/integrations/pennylane/payments', [PennylaneApiController::class, 'payments']);

// Webhooks — push subscriptions per user (cap webhooks.manage)
$router->get(   '/me/webhooks/events',           [WebhooksApiController::class, 'events']);
$router->get(   '/me/webhooks',                  [WebhooksApiController::class, 'index']);
$router->post(  '/me/webhooks',                  [WebhooksApiController::class, 'create']);
$router->get(   '/me/webhooks/:id',              [WebhooksApiController::class, 'show']);
$router->patch( '/me/webhooks/:id',              [WebhooksApiController::class, 'update']);
$router->delete('/me/webhooks/:id',              [WebhooksApiController::class, 'delete']);
$router->post(  '/me/webhooks/:id/test',         [WebhooksApiController::class, 'test']);
$router->post(  '/me/webhooks/test/project-signed', [WebhooksApiController::class, 'testProjectSigned']);
$router->get(   '/me/webhooks/:id/deliveries',   [WebhooksApiController::class, 'deliveries']);

$method = $_SERVER['REQUEST_METHOD'];

// Routage : priorité au paramètre `_path` (compat universelle, indépendant du rewrite Apache).
if (isset($_GET['_path']) && $_GET['_path'] !== '') {
    $path = (string)$_GET['_path'];
} else {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    $path = preg_replace('#^/api/v2/index\.php#', '', $path);
    $path = preg_replace('#^/api/v2#', '', $path);
}

DocsController::register($router->getRoutes());

$router->dispatch($method, $path ?: '/');

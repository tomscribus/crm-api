<?php
/**
 * Auto-generated API v2 documentation.
 *
 * Router introspection : groups by prefix, method badges, `:param` extraction.
 * No internal handler/class names are exposed (info disclosure hardening).
 *
 * Public routes : no authentication required.
 */

require_once __DIR__ . '/../docs/ErrorCatalog.php';
require_once __DIR__ . '/../docs/OpenApiSchemas.php';
require_once __DIR__ . '/../docs/RouteMeta.php';
require_once __DIR__ . '/../docs/Generators.php';

final class DocsController
{
    /** @var array<int, array{method:string, pattern:string, handler:callable}> */
    private static array $routes = [];

    public static function register(array $routes): void
    {
        self::$routes = $routes;
    }

    /** GET / et /docs : page HTML de doc. */
    public static function index(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: public, max-age=300');

        $groups = self::groupRoutes(self::$routes);
        $totalRoutes = count(self::$routes);
        $now = date('Y-m-d H:i');

        echo self::renderHtml($groups, $totalRoutes, $now);
        exit;
    }

    /** GET /explorer : Swagger UI standalone (CDN), pointe vers /openapi.json. */
    public static function explorer(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: public, max-age=300');

        echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex" />
<title>Groupe Verlaine API — Explorer</title>
<link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui.css">
<style>
:root { color-scheme: light dark; }
body { margin: 0; background: #fafafa; }
.topbar {
    display: flex; align-items: center; gap: 16px;
    padding: 12px 24px; background: #1a1d27; color: #fff;
    border-bottom: 1px solid #2a2e39;
}
.topbar a { color: #fff; text-decoration: none; opacity: .85; font-size: 14px; }
.topbar a:hover { opacity: 1; text-decoration: underline; }
.topbar .brand { font-weight: 700; letter-spacing: -0.2px; }
.topbar .dot { width: 10px; height: 10px; border-radius: 50%; background: #ff5560; display: inline-block; margin-right: 6px; vertical-align: -1px; }
.topbar .spacer { flex: 1; }
.topbar .pill { background: rgba(255,255,255,.08); padding: 4px 10px; border-radius: 999px; font-size: 12px; }
@media (prefers-color-scheme: dark) {
    body { background: #0f1115; }
    .swagger-ui, .swagger-ui .info .title, .swagger-ui .info p, .swagger-ui .opblock .opblock-summary-description, .swagger-ui table thead tr td, .swagger-ui table thead tr th, .swagger-ui .opblock-description-wrapper p, .swagger-ui .response-col_status, .swagger-ui .scheme-container, .swagger-ui label, .swagger-ui .markdown p, .swagger-ui section.models h4, .swagger-ui section.models h5 { color: #e6e9ef !important; }
    .swagger-ui .scheme-container { background: #1a1d27; box-shadow: none; border-bottom: 1px solid #2a2e39; }
    .swagger-ui .opblock { background: #1a1d27; border-color: #2a2e39; }
    .swagger-ui .opblock .opblock-section-header { background: #11141b; }
    .swagger-ui input[type=text], .swagger-ui textarea { background: #11141b; color: #e6e9ef; border-color: #2a2e39; }
    .swagger-ui select { background: #11141b; color: #e6e9ef; border-color: #2a2e39; }
}
</style>
</head>
<body>
<div class="topbar">
    <span class="brand"><span class="dot"></span>API v2 — Explorer</span>
    <a href="/">Docs</a>
    <a href="/openapi.json" target="_blank">OpenAPI JSON</a>
    <span class="spacer"></span>
    <span class="pill">Click <strong>Authorize</strong> to provide a token</span>
</div>
<div id="swagger"></div>
<script src="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui-bundle.js"></script>
<script src="https://unpkg.com/swagger-ui-dist@5.17.14/swagger-ui-standalone-preset.js"></script>
<script>
window.ui = SwaggerUIBundle({
    url: '/openapi.json',
    dom_id: '#swagger',
    presets: [SwaggerUIBundle.presets.apis, SwaggerUIStandalonePreset],
    layout: 'BaseLayout',
    deepLinking: true,
    persistAuthorization: true,
    tryItOutEnabled: true,
    requestInterceptor: function(req) {
        // Swagger UI sends requests to servers[0].url. Rewrite to the
        // index.php front-controller (`?_path=`) so PHP can route them.
        try {
            var u = new URL(req.url);
            if (u.pathname === '/api/v2' || u.pathname.startsWith('/api/v2/')) {
                var p = u.pathname.replace(/^\/api\/v2/, '') || '/';
                u.pathname = '/api/v2/index.php';
                u.searchParams.set('_path', p);
                req.url = u.toString();
            }
        } catch (e) { /* relative URL — ignore */ }
        return req;
    }
});
</script>
</body>
</html>
HTML;
        exit;
    }

    /** GET /openapi.json — full OpenAPI 3.1 spec (parameters + schemas + responses). */
    public static function openapi(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=300');

        $paths = [];
        foreach (self::$routes as $r) {
            $oasPath = preg_replace('#:([a-zA-Z_]+)#', '{$1}', $r['pattern']);
            $method  = strtolower($r['method']);
            $meta    = RouteMeta::for($r['method'], $r['pattern']);

            $parameters = [];
            if (preg_match_all('#:([a-zA-Z_]+)#', $r['pattern'], $m)) {
                foreach ($m[1] as $name) {
                    $parameters[] = [
                        'name' => $name, 'in' => 'path', 'required' => true,
                        'schema' => ['type' => 'string'],
                    ];
                }
            }
            foreach ($meta['params'] ?? [] as $p) {
                $parameters[] = $p;
            }

            $operation = [
                'summary'     => $meta['summary'] ?? (strtoupper($r['method']) . ' ' . $r['pattern']),
                'operationId' => $method . '_' . trim(preg_replace('#[^a-zA-Z0-9]+#', '_', $r['pattern']), '_'),
                'tags'        => [self::groupKey($r['pattern'])],
                'parameters'  => $parameters,
                'security'    => self::isPublicPath($r['pattern']) ? [] : [['bearerAuth' => []], ['cookieAuth' => []]],
                'responses'   => self::responsesFor($meta, $r['method'], $r['pattern']),
            ];

            if (isset($meta['requestBody'])) {
                $operation['requestBody'] = [
                    'required' => true,
                    'content'  => ['application/json' => ['schema' => $meta['requestBody']]],
                ];
            } elseif (in_array($r['method'], ['POST', 'PUT', 'PATCH'], true)) {
                $operation['requestBody'] = [
                    'required' => false,
                    'content'  => ['application/json' => ['schema' => ['type' => 'object']]],
                ];
            }

            $paths[$oasPath][$method] = $operation;
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => [
                'title'       => 'Groupe Verlaine API',
                'version'     => 'v2',
                'description' => "REST API consumed by sales.groupeverlaine.com.\n\nAuthenticate either with the `id_at` cookie (RS256 JWT issued by id.groupeverlaine.com) or with a Personal Access Token (`Authorization: Bearer gvk_xxx`).\n\nSee `/docs#errors` for the catalog of error codes and `/docs#limits` for rate limits & idempotency.",
                'contact'     => ['name' => 'Groupe Verlaine'],
            ],
            'servers' => [
                ['url' => 'https://api.groupeverlaine.com/api/v2', 'description' => 'Production'],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type'         => 'http',
                        'scheme'       => 'bearer',
                        'bearerFormat' => 'PAT',
                        'description'  => 'Personal Access Token (format `gvk_xxx`).',
                    ],
                    'cookieAuth' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'id_at'],
                ],
                'schemas'    => OpenApiSchemas::components(),
                'parameters' => OpenApiSchemas::parameters(),
                'responses'  => OpenApiSchemas::responses(),
            ],
            'paths' => $paths,
        ];

        echo json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    /** GET /docs/postman.json — Postman collection v2.1.0 generated from the route registry. */
    public static function postman(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=300');
        header('Content-Disposition: attachment; filename="groupeverlaine-api-v2.postman.json"');
        echo json_encode(
            Generators::postman(self::routesForExport()),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        exit;
    }

    /** GET /docs/bruno.zip — Bruno collection (.bru files) zipped on the fly. */
    public static function bruno(): void
    {
        $zip = Generators::brunoZip(self::routesForExport());
        header('Content-Type: application/zip');
        header('Cache-Control: public, max-age=300');
        header('Content-Disposition: attachment; filename="groupeverlaine-api-v2.bruno.zip"');
        header('Content-Length: ' . strlen($zip));
        echo $zip;
        exit;
    }

    /** GET /docs/n8n.json — N8N workflow snippet (one HTTP node per group). */
    public static function n8n(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=300');
        header('Content-Disposition: attachment; filename="groupeverlaine-api-v2.n8n.json"');
        echo json_encode(
            Generators::n8n(self::routesForExport()),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        exit;
    }

    /** GET /docs/errors.json — Machine-readable error catalog. */
    public static function errors(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=300');
        echo json_encode(
            ['data' => ErrorCatalog::all()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        exit;
    }

    /**
     * @return array<int, array{method:string, pattern:string}>
     */
    private static function routesForExport(): array
    {
        $out = [];
        foreach (self::$routes as $r) {
            if (self::isPublicPath($r['pattern'])) continue;
            $out[] = ['method' => $r['method'], 'pattern' => $r['pattern']];
        }
        return $out;
    }

    private static function responsesFor(array $meta, string $method, string $pattern): array
    {
        // Default 200 (or 201 for POST) response shape.
        $okSchema = self::buildResponseSchema($meta['response'] ?? null);
        $okStatus = strtoupper($method) === 'POST' ? '201' : '200';
        $contentType = $meta['response']['contentType'] ?? 'application/json';

        $okResponse = ['description' => 'OK'];
        if ($contentType === 'text/html') {
            $okResponse['content'] = ['text/html' => ['schema' => ['type' => 'string']]];
        } elseif ($okSchema !== null) {
            $okResponse['content'] = ['application/json' => ['schema' => $okSchema]];
        } else {
            $okResponse['content'] = ['application/json' => ['schema' => ['type' => 'object']]];
        }

        $responses = [$okStatus => $okResponse];

        if (!self::isPublicPath($pattern)) {
            $responses['400'] = ['$ref' => '#/components/responses/BadRequest'];
            $responses['401'] = ['$ref' => '#/components/responses/Unauthorized'];
            $responses['403'] = ['$ref' => '#/components/responses/Forbidden'];
            $responses['404'] = ['$ref' => '#/components/responses/NotFound'];
            if (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $responses['409'] = ['$ref' => '#/components/responses/Conflict'];
            }
            $responses['429'] = ['$ref' => '#/components/responses/TooMany'];
            $responses['500'] = ['$ref' => '#/components/responses/Internal'];
        }
        return $responses;
    }

    private static function buildResponseSchema(?array $resp): ?array
    {
        if ($resp === null) return null;
        if (isset($resp['$ref'])) {
            return [
                'type'       => 'object',
                'properties' => ['data' => ['$ref' => $resp['$ref']]],
            ];
        }
        if (isset($resp['array'])) {
            return [
                'type'       => 'object',
                'properties' => [
                    'data' => ['type' => 'array', 'items' => ['$ref' => $resp['array']]],
                ],
            ];
        }
        if (isset($resp['inline'])) {
            return $resp['inline'];
        }
        return null;
    }

    private static function isPublicPath(string $pattern): bool
    {
        return in_array($pattern, [
            '/', '/docs', '/explorer', '/openapi.json', '/health',
            '/postman.json', '/bruno.zip', '/n8n.json', '/errors.json',
        ], true);
    }

    /**
     * @param array<int, array{method:string, pattern:string, handler:callable}> $routes
     * @return array<string, array<int, array{method:string, pattern:string, public:bool}>>
     */
    private static function groupRoutes(array $routes): array
    {
        $groups = [];
        foreach ($routes as $r) {
            $key = self::groupKey($r['pattern']);
            $groups[$key][] = [
                'method'  => $r['method'],
                'pattern' => $r['pattern'],
                'public'  => self::isPublicPath($r['pattern']),
            ];
        }

        // Ordre d'affichage des groupes
        $order = ['meta', 'me', 'ref', 'projects', 'leads', 'contacts', 'sales', 'reporting', 'integrations', 'webhooks', 'settings', 'admin'];
        uksort($groups, static function ($a, $b) use ($order) {
            $ai = array_search($a, $order, true);
            $bi = array_search($b, $order, true);
            if ($ai === false) $ai = 999;
            if ($bi === false) $bi = 999;
            return $ai <=> $bi ?: strcmp($a, $b);
        });

        // Ordre interne : GET, POST, PUT, PATCH, DELETE puis pattern alpha
        $methodOrder = ['GET' => 1, 'POST' => 2, 'PUT' => 3, 'PATCH' => 4, 'DELETE' => 5];
        foreach ($groups as &$g) {
            usort($g, static function ($a, $b) use ($methodOrder) {
                return ($methodOrder[$a['method']] ?? 9) <=> ($methodOrder[$b['method']] ?? 9)
                    ?: strcmp($a['pattern'], $b['pattern']);
            });
        }
        unset($g);

        return $groups;
    }

    private static function groupKey(string $pattern): string
    {
        if (self::isPublicPath($pattern)) {
            return 'meta';
        }
        // Webhooks routes live under /me/webhooks but deserve their own group
        // in the docs (specific cap, lifecycle, payload schemas).
        if (str_starts_with($pattern, '/me/webhooks')) {
            return 'webhooks';
        }
        $segments = explode('/', trim($pattern, '/'));
        return $segments[0] ?: 'meta';
    }

    /**
     * Friendly summary derived from method + path.
     * Never expose internal class/handler names.
     */
    private static function operationSummary(string $method, string $pattern): string
    {
        return strtoupper($method) . ' ' . $pattern;
    }

    /** Gabarit HTML autonome (zéro dépendance, dark/light auto via prefers-color-scheme). */
    private static function renderHtml(array $groups, int $totalRoutes, string $now): string
    {
        $base = 'https://api.groupeverlaine.com/api/v2';
        $groupNames = [
            'meta'         => 'Meta',
            'me'           => 'My profile',
            'ref'          => 'Reference data',
            'projects'     => 'Projects',
            'leads'        => 'Leads',
            'contacts'     => 'Contacts',
            'sales'        => 'Sales',
            'reporting'    => 'Reporting',
            'integrations' => 'Integrations',
            'webhooks'     => 'Webhooks',
            'settings'     => 'Settings',
            'admin'        => 'Admin',
        ];

        ob_start();
        ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex" />
<title>Groupe Verlaine API — Documentation</title>
<style>
:root {
    color-scheme: light dark;
    --bg: #ffffff;
    --bg-soft: #f5f6f8;
    --bg-card: #ffffff;
    --border: #e3e5ea;
    --border-soft: #ebedf0;
    --text: #1d2128;
    --text-soft: #5b6470;
    --text-mute: #8b939e;
    --brand: #d92f39;
    --brand-soft: #fdecee;
    --code-bg: #f5f6f8;
    --hl: #fff7d6;
}
@media (prefers-color-scheme: dark) {
    :root {
        --bg: #0f1115;
        --bg-soft: #161922;
        --bg-card: #1a1d27;
        --border: #2a2e39;
        --border-soft: #232735;
        --text: #e6e9ef;
        --text-soft: #a8b0bd;
        --text-mute: #6f7785;
        --brand: #ff5560;
        --brand-soft: #2a1216;
        --code-bg: #11141b;
        --hl: #3a2f00;
    }
}
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; }
body {
    font: 15px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    background: var(--bg);
    color: var(--text);
    -webkit-font-smoothing: antialiased;
}
a { color: var(--brand); text-decoration: none; }
a:hover { text-decoration: underline; }
.shell { display: grid; grid-template-columns: 240px 1fr; min-height: 100vh; }
@media (max-width: 820px) { .shell { grid-template-columns: 1fr; } .sidebar { position: static; max-height: none; } }
.sidebar {
    background: var(--bg-soft);
    border-right: 1px solid var(--border);
    padding: 24px 16px;
    position: sticky;
    top: 0;
    max-height: 100vh;
    overflow-y: auto;
}
.sidebar h1 {
    font-size: 14px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: var(--text-mute);
    margin: 0 0 12px;
}
.brand {
    display: flex; align-items: center; gap: 8px;
    font-weight: 700; color: var(--text);
    margin-bottom: 28px;
    letter-spacing: -0.2px;
}
.brand-dot {
    width: 10px; height: 10px; border-radius: 50%;
    background: var(--brand);
    box-shadow: 0 0 0 4px var(--brand-soft);
}
.nav { list-style: none; padding: 0; margin: 0 0 24px; }
.nav li { margin: 2px 0; }
.nav a {
    display: flex; align-items: center; justify-content: space-between;
    padding: 6px 10px; border-radius: 6px;
    color: var(--text-soft);
    font-weight: 500;
}
.nav a:hover { background: var(--bg-card); color: var(--text); text-decoration: none; }
.nav .count {
    font-size: 11px; color: var(--text-mute);
    background: var(--bg-card); padding: 1px 7px; border-radius: 999px;
    border: 1px solid var(--border-soft);
}
.main { padding: 32px 40px 64px; max-width: 1080px; }
@media (max-width: 820px) { .main { padding: 24px 16px 40px; } }
header.hero { margin-bottom: 32px; }
header.hero h2 {
    font-size: 28px; margin: 0 0 8px; letter-spacing: -0.3px;
}
header.hero p { margin: 4px 0; color: var(--text-soft); }
.kv { display: flex; gap: 8px 16px; flex-wrap: wrap; margin-top: 16px; font-size: 13px; }
.kv span { color: var(--text-mute); }
.kv code {
    font: 12px/1 ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace;
    background: var(--code-bg); padding: 4px 8px; border-radius: 4px;
    border: 1px solid var(--border-soft);
}
.cta {
    display: inline-flex; align-items: center; gap: 6px;
    margin-top: 16px;
    padding: 10px 18px; border-radius: 8px;
    background: var(--brand); color: #fff !important;
    font-weight: 600; font-size: 14px;
    transition: opacity 0.15s;
}
.cta:hover { opacity: 0.9; text-decoration: none !important; }
.cta-secondary {
    display: inline-flex; align-items: center; gap: 6px;
    margin-top: 16px; margin-left: 8px;
    padding: 10px 18px; border-radius: 8px;
    border: 1px solid var(--border);
    color: var(--text) !important;
    font-weight: 600; font-size: 14px;
}
.cta-secondary:hover { background: var(--bg-soft); text-decoration: none !important; }
.section { margin: 36px 0 0; }
.section h3 {
    font-size: 18px; margin: 0 0 16px;
    padding-bottom: 8px; border-bottom: 1px solid var(--border);
    display: flex; align-items: center; gap: 10px;
}
.section h3 .muted { color: var(--text-mute); font-weight: 400; font-size: 13px; }
.routes { display: grid; gap: 6px; }
.route {
    display: grid;
    grid-template-columns: 80px 1fr;
    align-items: center;
    gap: 12px;
    padding: 10px 14px;
    background: var(--bg-card);
    border: 1px solid var(--border-soft);
    border-radius: 8px;
    transition: border-color 0.15s;
}
.route:hover { border-color: var(--border); }
.method {
    text-align: center;
    font: 700 11px/1 ui-monospace, SFMono-Regular, monospace;
    letter-spacing: 0.5px;
    padding: 6px 0;
    border-radius: 4px;
    color: #fff;
    text-transform: uppercase;
}
.method.GET    { background: #2563eb; }
.method.POST   { background: #16a34a; }
.method.PUT    { background: #ca8a04; }
.method.PATCH  { background: #7c3aed; }
.method.DELETE { background: #dc2626; }
.path {
    font: 14px/1.4 ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace;
    color: var(--text);
    word-break: break-all;
}
.path .param { color: var(--brand); font-weight: 600; }
@media (max-width: 700px) {
    .route { grid-template-columns: 64px 1fr; }
}
.lock {
    display: inline-block;
    width: 12px; height: 12px;
    margin-right: 6px;
    vertical-align: -1px;
    color: var(--text-mute);
}
.public-tag {
    font-size: 10px;
    color: #16a34a;
    background: rgba(22,163,74,0.1);
    padding: 2px 6px;
    border-radius: 3px;
    margin-left: 8px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    font-weight: 600;
}
footer.foot {
    margin-top: 64px;
    padding-top: 24px;
    border-top: 1px solid var(--border);
    color: var(--text-mute);
    font-size: 13px;
}
.try {
    margin-top: 12px;
    background: var(--bg-soft);
    border: 1px solid var(--border-soft);
    border-radius: 8px;
    padding: 14px 16px;
    font: 12px/1.5 ui-monospace, monospace;
    overflow-x: auto;
    color: var(--text-soft);
}
.try .c { color: var(--text-mute); }
</style>
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <div class="brand"><span class="brand-dot"></span>API v2</div>
        <h1>Sections</h1>
        <ul class="nav">
            <?php foreach ($groups as $key => $routes): ?>
                <li><a href="#<?= htmlspecialchars($key) ?>">
                    <?= htmlspecialchars($groupNames[$key] ?? ucfirst($key)) ?>
                    <span class="count"><?= count($routes) ?></span>
                </a></li>
            <?php endforeach; ?>
        </ul>
        <h1>Reference</h1>
        <ul class="nav">
            <li><a href="#errors">Errors</a></li>
            <li><a href="#sdks">SDK / clients</a></li>
            <li><a href="#webhooks-guide">Webhooks guide</a></li>
        </ul>
        <h1>Links</h1>
        <ul class="nav">
            <li><a href="/explorer">API Explorer</a></li>
            <li><a href="/openapi.json" target="_blank">OpenAPI JSON</a></li>
            <li><a href="/api/v2/index.php?_path=/postman.json">Postman collection</a></li>
            <li><a href="/api/v2/index.php?_path=/bruno.zip">Bruno collection</a></li>
            <li><a href="/api/v2/index.php?_path=/n8n.json">N8N workflow</a></li>
            <li><a href="/api/v2/index.php?_path=/errors.json">Errors JSON</a></li>
            <li><a href="/api/v2/index.php?_path=/health" target="_blank">/health</a></li>
        </ul>
    </aside>
    <main class="main">
        <header class="hero">
            <h2>Groupe Verlaine — API</h2>
            <p>REST API consumed by <code>sales.groupeverlaine.com</code>. Documentation auto-generated from the route registry.</p>
            <div class="kv">
                <span>Base URL:</span><code><?= htmlspecialchars($base) ?></code>
                <span>Auth:</span><code>Bearer PAT (gvk_xxx) or cookie id_at</code>
                <span>CORS:</span><code>sales.groupeverlaine.com</code>
                <span>Routes:</span><code><?= $totalRoutes ?></code>
                <span>Generated:</span><code><?= htmlspecialchars($now) ?></code>
            </div>
            <a href="/explorer" class="cta">Try the API →</a>
            <a href="/openapi.json" class="cta-secondary" target="_blank">OpenAPI JSON</a>
        </header>

        <section class="section" id="auth">
            <h3>Authentication <span class="muted">two modes</span></h3>
            <p style="color:var(--text-soft); margin: 0 0 8px;">
                <strong>1) Bearer token (recommended for integrations — N8N, scripts, third-party services)</strong><br>
                Header <code>Authorization: Bearer gvk_xxx</code>. Tokens are created by the user under
                <a href="https://sales.groupeverlaine.com/settings/api-tokens" target="_blank">sales → Settings → API keys</a>.
                A token inherits the user's capabilities. It can be revoked at any time and may have an optional expiry.
            </p>
            <div class="try">
<span class="c"># N8N: HTTP Request node → Authentication = Header Auth → Name=Authorization, Value=Bearer gvk_xxx</span>
curl -H "Authorization: Bearer gvk_xxx..." \
     "<?= htmlspecialchars($base) ?>/index.php?_path=/me"
            </div>
            <p style="color:var(--text-soft); margin: 16px 0 8px;">
                <strong>2) Cookie JWT (used by the sales SPA)</strong><br>
                Cookie <code>id_at</code> (HttpOnly, scope <code>.groupeverlaine.com</code>) issued by
                <a href="https://id.groupeverlaine.com" target="_blank">id.groupeverlaine.com</a> on login.
                The RS256 signature is verified locally against the JWKS endpoint.
            </p>
            <p style="color:var(--text-soft); margin: 16px 0 0;">
                Without authentication: <code>401 LOGIN_REQUIRED</code>.
                Public routes (no auth required): <code>/</code>, <code>/docs</code>, <code>/explorer</code>, <code>/openapi.json</code>, <code>/health</code>.
            </p>
        </section>

        <section class="section" id="limits">
            <h3>Limits &amp; Idempotency <span class="muted">protect your integrations</span></h3>
            <p style="color:var(--text-soft); margin: 0 0 12px;">
                <strong>Rate limiting.</strong> Every authenticated request is counted against a 1-minute fixed window.
                Defaults: <code>600 req/min</code> per Personal Access Token, <code>1200 req/min</code> per cookie session,
                <code>300 req/min</code> per IP for unauthenticated traffic. Each response carries:
            </p>
            <div class="try">
<span class="c"># headers attached to every authenticated response</span>
X-RateLimit-Limit: 600
X-RateLimit-Remaining: 587
X-RateLimit-Reset: 1761987600
X-Request-Id: a0b1c2d3e4f5
            </div>
            <p style="color:var(--text-soft); margin: 16px 0 12px;">
                When the limit is exceeded, the server replies <code>429 TOO_MANY_REQUESTS</code> with a
                <code>Retry-After</code> header (seconds until the window resets).
            </p>
            <p style="color:var(--text-soft); margin: 16px 0 12px;">
                <strong>Idempotency.</strong> For mutating routes (<code>/leads/inject</code>, <code>/projects/import/process</code>,
                <code>/projects/bulk/*</code>, <code>/projects/:id/...</code>), pass an
                <code>Idempotency-Key</code> header (max 80 chars: <code>A-Z a-z 0-9 . _ : -</code>) to safely retry on
                network failures. Same key + same payload &rarr; cached response. Same key + different payload
                &rarr; <code>409 IDEMPOTENCY_KEY_MISMATCH</code>. Keys live for 24h.
            </p>
            <div class="try">
<span class="c"># N8N: in the HTTP node header section, add: Idempotency-Key = {{ $execution.id }}</span>
curl -X POST -H "Authorization: Bearer gvk_xxx" \
     -H "Idempotency-Key: 9f0c3a2b-imp-2026-05-05-001" \
     -H "Content-Type: application/json" \
     -d '{"email":"john@example.com","firstname":"John","lastname":"Doe"}' \
     "<?= htmlspecialchars($base) ?>/index.php?_path=/leads/inject"
            </div>
            <p style="color:var(--text-soft); margin: 16px 0 0;">
                <strong>Audit trail.</strong> All writes are recorded server-side in <code>sales_audit_log</code>
                with the request id, route, status code and a SHA-256 of the payload. Useful for compliance
                and post-incident forensics.
            </p>
        </section>

        <section class="section" id="sdks">
            <h3>SDKs &amp; clients <span class="muted">generated from /openapi.json</span></h3>
            <p style="color:var(--text-soft); margin: 0 0 12px;">
                The OpenAPI spec is the canonical machine-readable contract. Use it to generate strongly-typed clients in any language:
            </p>
            <div class="try">
<span class="c"># TypeScript (recommended for the SPA, N8N custom nodes, Cloudflare Workers)</span>
npx @hey-api/openapi-ts -i <?= htmlspecialchars($base) ?>/index.php?_path=/openapi.json -o ./client

<span class="c"># Python</span>
openapi-generator-cli generate \
    -i <?= htmlspecialchars($base) ?>/index.php?_path=/openapi.json \
    -g python -o ./client_py

<span class="c"># Postman / Insomnia</span>
curl -O <?= htmlspecialchars($base) ?>/index.php?_path=/postman.json

<span class="c"># Bruno (open-source Postman alternative)</span>
curl -O <?= htmlspecialchars($base) ?>/index.php?_path=/bruno.zip
            </div>
            <p style="color:var(--text-soft); margin: 16px 0 0;">
                <strong>N8N integration:</strong> import <a href="/api/v2/index.php?_path=/n8n.json">n8n.json</a> as a workflow,
                then create an HTTP Header Auth credential named <code>Groupe Verlaine PAT</code> with
                <code>Name=Authorization</code> and <code>Value=Bearer gvk_xxx</code>.
            </p>
        </section>

        <section class="section" id="errors">
            <h3>Error catalog <span class="muted">stable codes for all consumers</span></h3>
            <p style="color:var(--text-soft); margin: 0 0 12px;">
                Every error response follows the same envelope:
                <code>{ "code": "UPPER_SNAKE", "message": "English text", ...extras }</code>.
                Always check <code>code</code> (machine-readable), not <code>message</code> (may evolve).
                Machine-readable list available at <a href="/api/v2/index.php?_path=/errors.json"><code>/errors.json</code></a>.
            </p>
            <div class="routes">
                <?php foreach (ErrorCatalog::all() as $err): ?>
                    <div class="route" style="grid-template-columns: 60px 220px 1fr; align-items: start;">
                        <span class="method <?= (int)$err['status'] >= 500 ? 'DELETE' : ((int)$err['status'] >= 400 ? 'PUT' : 'GET') ?>"><?= (int)$err['status'] ?></span>
                        <code class="path"><?= htmlspecialchars($err['code']) ?></code>
                        <div style="color:var(--text-soft); font-size: 13px;">
                            <strong style="color:var(--text);"><?= htmlspecialchars($err['group']) ?></strong> &mdash; <?= htmlspecialchars($err['description']) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="section" id="webhooks-guide">
            <h3>Webhooks <span class="muted">push instead of poll</span></h3>
            <p style="color:var(--text-soft); margin: 0 0 12px;">
                Subscribe an HTTPS endpoint to a list of events (cap <code>webhooks.manage</code>).
                Each delivery is a JSON POST signed with a Stripe-style HMAC SHA-256 header.
                Failed deliveries retry with exponential backoff (1m, 5m, 30m, 2h, 12h — 5 attempts max),
                tracked in <code>sales_webhook_deliveries</code>.
            </p>
            <p style="color:var(--text-soft); margin: 0 0 12px;">
                <strong>Available events</strong> (full machine catalog at
                <a href="/api/v2/index.php?_path=/me/webhooks/events"><code>/me/webhooks/events</code></a>) :
                <code>lead.injected</code>, <code>lead.qualified</code>,
                <code>project.created</code>, <code>project.status_com_changed</code>,
                <code>project.assigned</code>, <code>project.signed</code>,
                <code>project.installed</code>, <code>project.paid</code>.
            </p>
            <div class="try">
<span class="c"># 1) Create a subscription. The response carries `secret` ONCE — store it now.</span>
curl -X POST -H "Authorization: Bearer gvk_xxx" -H "Content-Type: application/json" \
     -d '{"url":"https://yourapp.example.com/hooks","events":["lead.injected","project.signed"]}' \
     "<?= htmlspecialchars($base) ?>/index.php?_path=/me/webhooks"

<span class="c"># 2) Each delivery POST contains:</span>
<span class="c">#   X-GVK-Event: lead.injected</span>
<span class="c">#   X-GVK-Timestamp: 1730000000</span>
<span class="c">#   X-GVK-Signature: t=1730000000,v1=&lt;hex(hmac_sha256(secret, timestamp + "." + body))&gt;</span>
<span class="c"># Body: { id, event, ts, data: { ... } }</span>
            </div>
            <p style="color:var(--text-soft); margin: 16px 0 8px;">
                <strong>Verifying signatures (Node.js):</strong>
            </p>
            <div class="try">
const crypto = require('crypto');
const sig = req.headers['x-gvk-signature'];           // "t=1730000000,v1=abcdef..."
const body = req.rawBody;                             // raw bytes BEFORE JSON.parse
const [t, v] = sig.split(',').map(p =&gt; p.split('=')[1]);
const expected = crypto.createHmac('sha256', SECRET).update(`${t}.${body}`).digest('hex');
if (!crypto.timingSafeEqual(Buffer.from(v), Buffer.from(expected))) {
    return res.status(401).end('bad signature');
}
            </div>
            <p style="color:var(--text-soft); margin: 16px 0 8px;">
                <strong>N8N receiver:</strong> use a <em>Webhook Trigger</em> node, then a <em>Crypto</em> node
                (Operation = HMAC, Algorithm = SHA256, Secret = your stored secret) to compute
                <code>{{$json.headers["x-gvk-timestamp"]}}.{{$binary.data}}</code>, then an <em>IF</em> node to compare it
                with <code>x-gvk-signature</code>'s <code>v1</code>.
            </p>
            <div class="try">
<span class="c"># Send a synchronous test ping to debug your endpoint:</span>
curl -X POST -H "Authorization: Bearer gvk_xxx" \
     "<?= htmlspecialchars($base) ?>/index.php?_path=/me/webhooks/42/test"

<span class="c"># See recent deliveries (status, attempts, last response):</span>
curl -H "Authorization: Bearer gvk_xxx" \
     "<?= htmlspecialchars($base) ?>/index.php?_path=/me/webhooks/42/deliveries"
            </div>
            <p style="color:var(--text-soft); margin: 16px 0 0;">
                <strong>Operations:</strong> the dispatcher runs every minute via cron
                (<code>php /var/www/.../tools/webhook-dispatcher.php</code>) and processes up to 100
                pending deliveries per tick. After 5 failed attempts a delivery is marked
                <code>failed</code> and retired (you can re-enable the webhook to send fresh events).
            </p>
        </section>

        <?php foreach ($groups as $key => $routes): ?>
            <section class="section" id="<?= htmlspecialchars($key) ?>">
                <h3>
                    <?= htmlspecialchars($groupNames[$key] ?? ucfirst($key)) ?>
                    <span class="muted"><?= count($routes) ?> route<?= count($routes) > 1 ? 's' : '' ?></span>
                </h3>
                <div class="routes">
                    <?php foreach ($routes as $r): ?>
                        <div class="route">
                            <span class="method <?= htmlspecialchars($r['method']) ?>"><?= htmlspecialchars($r['method']) ?></span>
                            <code class="path">
                                <?php if (!$r['public']): ?><svg class="lock" viewBox="0 0 16 16" fill="currentColor" aria-label="Auth required"><path d="M5 7V5a3 3 0 016 0v2h.5A1.5 1.5 0 0113 8.5v5A1.5 1.5 0 0111.5 15h-7A1.5 1.5 0 013 13.5v-5A1.5 1.5 0 014.5 7H5zm1 0h4V5a2 2 0 00-4 0v2z"/></svg><?php endif; ?>
                                <?= self::formatPath($r['pattern']) ?>
                                <?php if ($r['public']): ?><span class="public-tag">public</span><?php endif; ?>
                            </code>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <footer class="foot">
            Auto-generated from <code>Router::getRoutes()</code>.
            OpenAPI 3.0 spec: <a href="/api/v2/index.php?_path=/openapi.json">/openapi.json</a>.
        </footer>
    </main>
</div>
</body>
</html><?php
        return (string) ob_get_clean();
    }

    private static function formatPath(string $pattern): string
    {
        $escaped = htmlspecialchars($pattern);
        return preg_replace('#:([a-zA-Z_]+)#', '<span class="param">:$1</span>', $escaped);
    }
}

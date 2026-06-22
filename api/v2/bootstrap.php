<?php
/**
 * API v2 - Bootstrap (api.groupeverlaine.com)
 *
 * - Generates a per-request id ($GLOBALS['requestId'], 12 hex chars) very
 *   early so every log line and every response carries it.
 * - CORS strict (sales.groupeverlaine.com + dev local).
 * - No PHP session: auth via cookie `id_at` (RS256 JWT issued by
 *   id.groupeverlaine.com) OR header `Authorization: Bearer gvk_...` (PAT).
 * - The current user is resolved by loading `iso_crmusers` from the JWT email.
 * - After auth, applies rate-limit + idempotency-key handling.
 *
 * No internal information (class, file, line, exception message) is ever
 * leaked to the client. Full diagnostics go to the PHP error log.
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../../../log/php-error.log');

$GLOBALS['requestId'] = bin2hex(random_bytes(6));

require_once __DIR__ . '/Logger.php';

set_exception_handler(function ($e) {
    Logger::error('uncaught_exception', [
        'class'   => get_class($e),
        'message' => $e->getMessage(),
        'file'    => $e->getFile(),
        'line'    => $e->getLine(),
    ]);
    error_log($e->getTraceAsString());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Request-Id: ' . Logger::requestId());
    }
    echo json_encode([
        'code'       => 'INTERNAL_ERROR',
        'message'    => 'Internal server error',
        'request_id' => Logger::requestId(),
    ]);
    exit;
});

set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once __DIR__ . '/Cors.php';
Cors::handle();

require_once __DIR__ . '/../../inc/isobl.php';
require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/Request.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/IdpAuth.php';
require_once __DIR__ . '/RateLimiter.php';
require_once __DIR__ . '/Idempotency.php';
require_once __DIR__ . '/Cache.php';
require_once __DIR__ . '/domain/AuditLog.php';

Config::load();

if (!headers_sent()) {
    header('X-Request-Id: ' . $GLOBALS['requestId']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

/** Public endpoints (health, docs, OpenAPI, explorer). */
if (!isset($_GET['_path']) || $_GET['_path'] === '') {
    $rawPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    $rawPath = preg_replace('#^/api/v2/index\.php#', '', $rawPath);
    $rawPath = preg_replace('#^/api/v2#', '', $rawPath);
    $_GET['_path'] = $rawPath ?: '/';
}

$publicPaths = [
    '/', '/docs', '/explorer', '/openapi.json', '/health',
    '/postman.json', '/bruno.zip', '/n8n.json', '/errors.json',
    // /identity fait sa PROPRE vérif (token d'app, aud whitelistée) → bypass de
    // l'auth aud=identity, mais reste protégé par la signature JWKS.
    '/identity',
    // /jwks : proxy public des clés publiques de l'IdP (rien de sensible).
    '/jwks',
];
$isPublic    = in_array($_GET['_path'], $publicPaths, true);

if ($_GET['_path'] === '/health') {
    header('Content-Type: application/json; charset=utf-8');

    $checks = ['db' => null, 'jwks' => null, 'cache' => null];

    // DB ping (mysqli is already established by isobl.php).
    $start = microtime(true);
    if (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof mysqli) {
        try {
            $checks['db'] = [
                'ok'      => @mysqli_ping($GLOBALS['db']),
                'latency' => round((microtime(true) - $start) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            $checks['db'] = ['ok' => false, 'error' => 'ping failed'];
        }
    } else {
        $checks['db'] = ['ok' => false, 'error' => 'no connection'];
    }

    // JWKS reachable (HEAD).
    $jwksUrl = 'https://id.groupeverlaine.com/.well-known/jwks.json';
    $start = microtime(true);
    $ch = curl_init($jwksUrl);
    curl_setopt_array($ch, [
        CURLOPT_NOBODY         => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_RETURNTRANSFER => true,
    ]);
    @curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $checks['jwks'] = [
        'ok'      => $code === 200,
        'status'  => $code,
        'latency' => round((microtime(true) - $start) * 1000, 2),
    ];

    $checks['cache'] = [
        'apcu' => function_exists('apcu_enabled') && apcu_enabled(),
    ];

    $overallOk = (($checks['db']['ok'] ?? false) === true) && (($checks['jwks']['ok'] ?? false) === true);
    Response::send($overallOk ? 200 : 503, [
        'ok'      => $overallOk,
        'service' => 'api',
        'ts'      => time(),
        'checks'  => $checks,
    ]);
}

// Public routes (docs): no auth, content-type set by the handler.
if ($isPublic) {
    return;
}

header('Content-Type: application/json; charset=utf-8');

$claims = IdpAuth::verifyRequest();
if ($claims === null) {
    // Unauthenticated: still rate-limit by IP to thwart brute force.
    RateLimiter::enforce('ip', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
    Response::unauthorized('Authentication required', [
        'hint' => 'Provide the `id_at` cookie or `Authorization: Bearer gvk_...` header.',
    ]);
}

$email = isset($claims['email']) ? strtolower(trim((string)$claims['email'])) : '';
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
    Response::unauthorized('Invalid identity claim');
}

$crmUserId = (int) (DbQuery::querySQL(
    "SELECT id_crmuser FROM iso_crmusers WHERE email = '" . mysqli_real_escape_string($GLOBALS['db'], $email) . "' AND is_inactive = 0 LIMIT 1",
    true
)->id_crmuser ?? 0);

if ($crmUserId <= 0) {
    Response::error(403, 'NO_CRM_USER', 'No active business account linked to this identity');
}

$currentUser = CrmUser::findOne(['id_crmuser' => $crmUserId]);
if (!$currentUser || (int)$currentUser->id_profil === 0) {
    Response::error(403, 'NO_CRM_USER', 'Business account is incomplete');
}

if (!in_array($currentUser->id_crmuser, Setting::$list_users_can_disable_crm) && Setting::IsCRMDisabled()) {
    Response::serviceUnavailable('Service is in maintenance mode');
}

require_once __DIR__ . '/domain/RoleResolver.php';

$GLOBALS['currentUser']       = $currentUser;
$GLOBALS['currentRoles']      = is_array($claims['roles'] ?? null) ? array_values(array_filter($claims['roles'], 'is_string')) : [];
$GLOBALS['currentIdpUser']    = isset($claims['sub']) ? (string)$claims['sub'] : null;
$GLOBALS['currentCaps']       = (new RoleResolver())->capabilitiesFor($GLOBALS['currentRoles'], $GLOBALS['currentIdpUser']);
$GLOBALS['currentAuthSource'] = (string)($claims['_source'] ?? 'cookie');
$GLOBALS['currentTokenId']    = $claims['_token_id'] ?? null;

/* ------------------------------------------------------------------------- */
/* Rate limit (per token / per user) + opportunistic pruning.                */
/* ------------------------------------------------------------------------- */
if ($GLOBALS['currentAuthSource'] === 'bearer' && $GLOBALS['currentTokenId'] !== null) {
    RateLimiter::enforce('pat', 'tk:' . (int) $GLOBALS['currentTokenId']);
} else {
    RateLimiter::enforce('user', 'u:' . (int) $currentUser->id_crmuser);
}
RateLimiter::maybePrune();

/* ------------------------------------------------------------------------- */
/* Idempotency-Key handling for whitelisted POST/PUT/PATCH/DELETE routes.    */
/* Subject = the same identifier used for rate-limiting (token or user).    */
/* ------------------------------------------------------------------------- */
$reqMethod   = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$reqPath     = (string) $_GET['_path'];
$idemSubject = $GLOBALS['currentAuthSource'] === 'bearer' && $GLOBALS['currentTokenId'] !== null
    ? 'tk:' . (int) $GLOBALS['currentTokenId']
    : 'u:' . (int) $currentUser->id_crmuser;
Idempotency::handle($reqMethod, $reqPath, $idemSubject);

/* Append-only audit trail of write actions. Reads never audited. */
AuditLog::arm($reqMethod, $reqPath);

/* Bust the `reporting` cache tag on any mutation that can change the
   underlying funnel state (bulk project mutations, lead injection, import
   processing). Runs in shutdown so cache is invalidated AFTER the mutation
   has flushed to DB. */
$bustReporting = false;
foreach (['/projects/bulk/', '/leads/inject', '/projects/import/process'] as $prefix) {
    if (str_starts_with($reqPath, $prefix)) { $bustReporting = true; break; }
}
if ($bustReporting && in_array($reqMethod, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    register_shutdown_function(function () {
        $status = http_response_code();
        if (is_int($status) && $status < 400) {
            try { Cache::tag('reporting')->bust(); } catch (\Throwable $e) { /* ignore */ }
        }
    });
}

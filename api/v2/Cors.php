<?php
/**
 * CORS handler for API v2.
 *
 * - Strict origin allow-list (sales.groupeverlaine.com + local dev).
 * - With credentials=true we MUST echo the exact origin (never `*`).
 * - Allowed methods/headers are hardcoded — never reflected from the
 *   browser request (defense in depth).
 * - Preflight OPTIONS short-circuits before bootstrap (204 No Content).
 */

class Cors
{
    /** Allowed origins for cross-domain credentialed requests. */
    private const ALLOWED_ORIGINS = [
        'https://sales.groupeverlaine.com',
        'http://sales.groupeverlaine.com',
        'http://localhost:5173',
        'http://localhost:3000',
        'http://127.0.0.1:5173',
    ];

    private const ALLOWED_METHODS = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
    private const ALLOWED_HEADERS = 'Authorization, Content-Type, Accept, X-Requested-With';
    private const PREFLIGHT_MAX_AGE = 600;

    public static function handle(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin === '' || !in_array($origin, self::ALLOWED_ORIGINS, true)) {
            // No Origin or not whitelisted: no CORS headers, normal flow.
            return;
        }

        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            header('Access-Control-Allow-Methods: ' . self::ALLOWED_METHODS);
            header('Access-Control-Allow-Headers: ' . self::ALLOWED_HEADERS);
            header('Access-Control-Max-Age: ' . self::PREFLIGHT_MAX_AGE);
            http_response_code(204);
            exit;
        }
    }
}

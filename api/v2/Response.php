<?php
/**
 * API v2 - JSON response helpers.
 *
 * Standardised payload format (English everywhere on the wire) :
 *   - Success : `{ data, ... }`  or  `{ ok: true }` for fire-and-forget actions
 *   - Error   : `{ code: 'UPPER_SNAKE', message: 'Human readable English' }`
 *               + optional `field`, `fields`, `details` keys.
 *
 * Never leak internal information : no class names, file paths, stack traces
 * or SQL fragments are ever emitted to the client. Full diagnostics go to
 * the PHP error log.
 */

class Response
{
    public static function send(int $status, array $payload): void
    {
        http_response_code($status);
        if (!headers_sent()) {
            $rid = $GLOBALS['requestId'] ?? null;
            if (is_string($rid) && $rid !== '') {
                header('X-Request-Id: ' . $rid);
            }
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function ok(array $payload = []): void
    {
        self::send(200, $payload);
    }

    public static function created(array $payload = []): void
    {
        self::send(201, $payload);
    }

    /**
     * Generic error helper.
     *
     * @param array<string, mixed> $extras  Optional contextual keys
     *                                      (e.g. ['field' => 'email'])
     */
    public static function error(int $status, string $code, string $message, array $extras = []): void
    {
        self::send($status, array_merge([
            'code'    => $code,
            'message' => $message,
        ], $extras));
    }

    public static function badRequest(string $message = 'Bad request', array $extras = []): void
    {
        self::error(400, 'BAD_REQUEST', $message, $extras);
    }

    public static function invalidField(string $field, string $message): void
    {
        self::error(400, 'INVALID_FIELD', $message, ['field' => $field]);
    }

    public static function missingFields(array $fields): void
    {
        self::error(400, 'MISSING_FIELDS', 'Missing required fields', ['fields' => array_values($fields)]);
    }

    public static function unauthorized(string $message = 'Authentication required', array $extras = []): void
    {
        self::error(401, 'LOGIN_REQUIRED', $message, $extras);
    }

    public static function forbidden(string $message = 'Insufficient permissions', array $extras = []): void
    {
        self::error(403, 'FORBIDDEN', $message, $extras);
    }

    public static function notFound(string $message = 'Resource not found', array $extras = []): void
    {
        self::error(404, 'NOT_FOUND', $message, $extras);
    }

    public static function conflict(string $message, array $extras = []): void
    {
        self::error(409, 'CONFLICT', $message, $extras);
    }

    public static function payloadTooLarge(string $message = 'Payload too large'): void
    {
        self::error(413, 'PAYLOAD_TOO_LARGE', $message);
    }

    public static function tooManyRequests(string $message = 'Too many requests', ?int $retryAfter = null): void
    {
        if ($retryAfter !== null && !headers_sent()) {
            header('Retry-After: ' . max(1, $retryAfter));
        }
        self::error(429, 'TOO_MANY_REQUESTS', $message);
    }

    public static function serverError(string $message = 'Internal server error'): void
    {
        self::error(500, 'INTERNAL_ERROR', $message);
    }

    public static function upstreamError(string $message = 'Upstream service unavailable'): void
    {
        self::error(502, 'UPSTREAM_ERROR', $message);
    }

    public static function serviceUnavailable(string $message = 'Service unavailable'): void
    {
        self::error(503, 'SERVICE_UNAVAILABLE', $message);
    }
}

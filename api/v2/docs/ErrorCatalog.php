<?php
/**
 * ErrorCatalog - canonical list of error codes emitted by the API.
 *
 * Anything we emit via Response::error() must appear here so consumers
 * (N8N, Jarvis, third-party clients) can rely on a stable contract.
 */

final class ErrorCatalog
{
    /**
     * @return array<int, array{code:string, status:int, group:string, description:string, example:array<string,mixed>}>
     */
    public static function all(): array
    {
        return [
            // ── Client errors (4xx) ─────────────────────────────────────
            [
                'code'        => 'BAD_REQUEST',
                'status'      => 400,
                'group'       => 'Validation',
                'description' => 'Generic malformed request (invalid JSON body, missing/invalid query parameter).',
                'example'     => ['code' => 'BAD_REQUEST', 'message' => 'Invalid JSON payload'],
            ],
            [
                'code'        => 'INVALID_FIELD',
                'status'      => 400,
                'group'       => 'Validation',
                'description' => 'A specific field of the payload is invalid. The `field` key tells you which one.',
                'example'     => ['code' => 'INVALID_FIELD', 'message' => 'Email is invalid', 'field' => 'email'],
            ],
            [
                'code'        => 'MISSING_FIELDS',
                'status'      => 400,
                'group'       => 'Validation',
                'description' => 'One or more required fields are absent or empty.',
                'example'     => ['code' => 'MISSING_FIELDS', 'message' => 'Missing required fields', 'fields' => ['name', 'email']],
            ],
            [
                'code'        => 'LOGIN_REQUIRED',
                'status'      => 401,
                'group'       => 'Authentication',
                'description' => 'Missing or invalid credentials. Provide the `id_at` cookie OR `Authorization: Bearer gvk_...` header.',
                'example'     => ['code' => 'LOGIN_REQUIRED', 'message' => 'Authentication required', 'hint' => 'Provide the `id_at` cookie or `Authorization: Bearer gvk_...` header.'],
            ],
            [
                'code'        => 'NO_CRM_USER',
                'status'      => 403,
                'group'       => 'Authentication',
                'description' => 'The identity is valid but no active business account is linked to it.',
                'example'     => ['code' => 'NO_CRM_USER', 'message' => 'No active business account linked to this identity'],
            ],
            [
                'code'        => 'FORBIDDEN',
                'status'      => 403,
                'group'       => 'Authorization',
                'description' => 'The user lacks the capability required to call this endpoint. The `capability` key tells you which one.',
                'example'     => ['code' => 'FORBIDDEN', 'message' => 'Missing required capability', 'capability' => 'projects.export'],
            ],
            [
                'code'        => 'NOT_FOUND',
                'status'      => 404,
                'group'       => 'Resource',
                'description' => 'The requested resource (or route) does not exist.',
                'example'     => ['code' => 'NOT_FOUND', 'message' => 'Unknown route', 'method' => 'GET', 'path' => '/foo'],
            ],
            [
                'code'        => 'CONFLICT',
                'status'      => 409,
                'group'       => 'Resource',
                'description' => 'The request conflicts with the current state of the resource.',
                'example'     => ['code' => 'CONFLICT', 'message' => 'Resource already exists'],
            ],
            [
                'code'        => 'IDEMPOTENCY_KEY_MISMATCH',
                'status'      => 409,
                'group'       => 'Idempotency',
                'description' => 'Same `Idempotency-Key` was already used with a different payload.',
                'example'     => ['code' => 'IDEMPOTENCY_KEY_MISMATCH', 'message' => 'Idempotency-Key was already used with a different payload', 'key' => 'abc-123'],
            ],
            [
                'code'        => 'TOKEN_LIMIT_REACHED',
                'status'      => 429,
                'group'       => 'API tokens',
                'description' => 'You have reached the maximum number of active Personal Access Tokens (30). Revoke an existing one before creating a new one.',
                'example'     => ['code' => 'TOKEN_LIMIT_REACHED', 'message' => 'Too many active tokens', 'limit' => 30],
            ],
            [
                'code'        => 'PAYLOAD_TOO_LARGE',
                'status'      => 413,
                'group'       => 'Validation',
                'description' => 'The body exceeds the maximum accepted size.',
                'example'     => ['code' => 'PAYLOAD_TOO_LARGE', 'message' => 'Payload too large'],
            ],
            [
                'code'        => 'TOO_MANY_REQUESTS',
                'status'      => 429,
                'group'       => 'Rate limit',
                'description' => 'Rate limit exceeded for the calling subject. Retry after the delay carried in the `Retry-After` header.',
                'example'     => ['code' => 'TOO_MANY_REQUESTS', 'message' => 'Rate limit exceeded'],
            ],
            // ── Server errors (5xx) ─────────────────────────────────────
            [
                'code'        => 'INTERNAL_ERROR',
                'status'      => 500,
                'group'       => 'Server',
                'description' => 'Unexpected server error. The `request_id` key (also returned in the `X-Request-Id` header) helps correlate with server logs.',
                'example'     => ['code' => 'INTERNAL_ERROR', 'message' => 'Internal server error', 'request_id' => 'a1b2c3d4e5f6'],
            ],
            [
                'code'        => 'UPSTREAM_ERROR',
                'status'      => 502,
                'group'       => 'Server',
                'description' => 'A downstream dependency (IdP, Pennylane, legacy CRM) is unavailable or returned an error.',
                'example'     => ['code' => 'UPSTREAM_ERROR', 'message' => 'Pennylane invoices unavailable'],
            ],
            [
                'code'        => 'SERVICE_UNAVAILABLE',
                'status'      => 503,
                'group'       => 'Server',
                'description' => 'The service is temporarily unavailable (e.g. maintenance mode).',
                'example'     => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'Service is in maintenance mode'],
            ],
        ];
    }
}

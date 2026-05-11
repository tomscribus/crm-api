<?php
/**
 * Test bootstrap.
 *
 * - Loads the Composer autoloader (phpunit only — production code uses
 *   manual require_once and stays autoloader-free).
 * - Provides a tiny Response stub that throws instead of calling exit() so
 *   tests can assert on the JSON payload + status code without killing PHPUnit.
 * - Provides a tiny Logger stub so production helpers can be loaded without
 *   the full bootstrap chain.
 */

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

if (!class_exists('ResponseExitException')) {
    final class ResponseExitException extends \RuntimeException
    {
        public function __construct(
            public readonly int $status,
            public readonly array $payload
        ) {
            parent::__construct('Response sent (status=' . $status . ')');
        }
    }
}

if (!class_exists('Response')) {
    final class Response
    {
        public static function send(int $status, array $payload): void
        {
            throw new ResponseExitException($status, $payload);
        }
        public static function ok(array $payload = []): void { self::send(200, $payload); }
        public static function created(array $payload = []): void { self::send(201, $payload); }
        public static function error(int $status, string $code, string $message, array $extras = []): void
        {
            self::send($status, array_merge(['code' => $code, 'message' => $message], $extras));
        }
        public static function badRequest(string $m = 'Bad request', array $e = []): void { self::error(400, 'BAD_REQUEST', $m, $e); }
        public static function invalidField(string $f, string $m): void { self::error(400, 'INVALID_FIELD', $m, ['field' => $f]); }
        public static function missingFields(array $fields): void { self::error(400, 'MISSING_FIELDS', 'Missing required fields', ['fields' => array_values($fields)]); }
        public static function unauthorized(string $m = 'Authentication required', array $e = []): void { self::error(401, 'LOGIN_REQUIRED', $m, $e); }
        public static function forbidden(string $m = 'Insufficient permissions', array $e = []): void { self::error(403, 'FORBIDDEN', $m, $e); }
        public static function notFound(string $m = 'Resource not found', array $e = []): void { self::error(404, 'NOT_FOUND', $m, $e); }
        public static function conflict(string $m, array $e = []): void { self::error(409, 'CONFLICT', $m, $e); }
        public static function tooManyRequests(string $m = 'Too many requests', ?int $retry = null): void
        {
            self::error(429, 'TOO_MANY_REQUESTS', $m, $retry !== null ? ['retry_after' => $retry] : []);
        }
        public static function serverError(string $m = 'Internal server error'): void { self::error(500, 'INTERNAL_ERROR', $m); }
        public static function upstreamError(string $m = 'Upstream service unavailable'): void { self::error(502, 'UPSTREAM_ERROR', $m); }
        public static function serviceUnavailable(string $m = 'Service unavailable'): void { self::error(503, 'SERVICE_UNAVAILABLE', $m); }
    }
}

if (!class_exists('Logger')) {
    final class Logger
    {
        public static array $captured = [];
        public static function requestId(): string { return 'test'; }
        public static function error(string $msg, array $ctx = []): void { self::$captured[] = ['error', $msg, $ctx]; }
        public static function warn(string $msg, array $ctx = []): void { self::$captured[] = ['warn', $msg, $ctx]; }
        public static function info(string $msg, array $ctx = []): void { self::$captured[] = ['info', $msg, $ctx]; }
        public static function reset(): void { self::$captured = []; }
    }
}

if (!class_exists('Config')) {
    final class Config
    {
        private static array $values = [];
        public static function load(): void {}
        public static function get(string $key, ?string $default = null): ?string
        {
            $v = self::$values[$key] ?? $default;
            return is_string($v) ? $v : $default;
        }
        public static function getList(string $key): array
        {
            $v = self::$values[$key] ?? null;
            return is_array($v) ? array_values(array_filter(array_map('strval', $v), 'strlen')) : [];
        }
        public static function set(string $key, $value): void { self::$values[$key] = $value; }
        public static function reset(): void { self::$values = []; }
    }
}

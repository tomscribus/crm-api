<?php
/**
 * Cacheable - HTTP `ETag` / `If-None-Match` helper.
 *
 * Use after computing the payload but BEFORE calling `Response::ok($payload)`:
 *
 *   Cacheable::respond($payload, maxAge: 60);
 *
 * If the client sent `If-None-Match` matching the computed ETag, this emits
 * `304 Not Modified` and exits. Otherwise it sets `ETag` + `Cache-Control`
 * and lets you `Response::ok($payload)` normally.
 */

final class Cacheable
{
    /**
     * Computes a strong ETag from the given payload. Use the same payload
     * you intend to send.
     */
    public static function etag(mixed $payload): string
    {
        $body = is_string($payload)
            ? $payload
            : (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return '"' . substr(sha1($body), 0, 16) . '"';
    }

    /**
     * Negotiates the cache. If the client's `If-None-Match` matches, emits
     * 304 and exits (without writing a body). Otherwise sets ETag + max-age
     * headers and returns control to the caller.
     */
    public static function negotiate(string $etag, int $maxAge = 60): void
    {
        $client = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        // Some upstreams (e.g. Cloudflare) re-emit our strong ETag as a weak
        // one (`W/"xxx"`). Normalise both before comparing — RFC 7232 says
        // weak comparison is the default for If-None-Match anyway.
        $normalize = static fn(string $v): string => preg_replace('#^W/#i', '', trim($v)) ?? $v;
        if ($client !== '' && $normalize($client) === $normalize($etag)) {
            if (!headers_sent()) {
                http_response_code(304);
                header('ETag: ' . $etag);
                header('Cache-Control: private, max-age=' . max(0, $maxAge));
                $rid = $GLOBALS['requestId'] ?? null;
                if (is_string($rid)) header('X-Request-Id: ' . $rid);
            }
            exit;
        }
        if (!headers_sent()) {
            header('ETag: ' . $etag);
            header('Cache-Control: private, max-age=' . max(0, $maxAge));
        }
    }

    /**
     * Convenience: compute the ETag and emit 304 if applicable; otherwise
     * call `Response::ok($payload)`. Does not return.
     */
    public static function respond(array $payload, int $maxAge = 60): void
    {
        $etag = self::etag($payload);
        self::negotiate($etag, $maxAge);
        Response::ok($payload);
    }
}

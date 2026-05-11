<?php
/**
 * API v2 - Request helpers (JSON body, validation).
 *
 * All wire messages are in English.
 */

class Request
{
    private static ?array $cachedBody = null;

    public static function json(): array
    {
        if (self::$cachedBody !== null) {
            return self::$cachedBody;
        }

        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '') {
            return self::$cachedBody = [];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            Response::badRequest('Invalid JSON payload');
        }

        return self::$cachedBody = $data;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<int, string>    $required
     */
    public static function require(array $body, array $required): void
    {
        $missing = [];
        foreach ($required as $k) {
            if (!array_key_exists($k, $body) || $body[$k] === null || $body[$k] === '') {
                $missing[] = $k;
            }
        }
        if ($missing) {
            Response::missingFields($missing);
        }
    }
}

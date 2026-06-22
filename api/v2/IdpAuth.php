<?php
/**
 * JWT verification (issued by id.groupeverlaine.com).
 *
 * - Reads cookie `id_at` (HttpOnly, Domain=.groupeverlaine.com).
 * - Fetches JWKS from https://id.groupeverlaine.com/.well-known/jwks.json
 *   and caches it on disk (TTL 1h).
 * - Verifies RS256 signature via firebase/php-jwt (web/lib/vendor).
 * - Verifies iss + aud + exp.
 *
 * Returns the claims map, or null if invalid.
 */

require_once __DIR__ . '/../../lib/vendor/autoload.php';
require_once __DIR__ . '/domain/ApiTokensStore.php';
require_once __DIR__ . '/domain/IdpClient.php';

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;

class IdpAuth
{
    private const ISSUER = 'https://id.groupeverlaine.com';
    private const AUDIENCE = 'identity';
    private const JWKS_URL = self::ISSUER . '/.well-known/jwks.json';
    private const JWKS_CACHE_TTL = 3600;
    private const JWKS_CACHE_FILE = '/tmp/api-jwks.json';
    private const COOKIE_NAME = 'id_at';

    /**
     * Identifies the request via Bearer token (PAT) first, then cookie JWT.
     *
     * Returns a pseudo-claims map for bootstrap.php :
     *   [
     *     'sub'       => idp_user_id,
     *     'email'     => string,
     *     'roles'     => string[],
     *     '_source'   => 'bearer'|'cookie',
     *     '_token_id' => ?int   (PAT id, used for markUsed)
     *   ]
     */
    public static function verifyRequest(): ?array
    {
        $bearer = self::extractBearer();
        if ($bearer !== null) {
            return self::verifyBearer($bearer);
        }
        $claims = self::verifyCookie();
        if ($claims === null) return null;
        $claims['_source'] = 'cookie';
        $claims['_token_id'] = null;
        return $claims;
    }

    private static function extractBearer(): ?string
    {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($auth === '' && function_exists('apache_request_headers')) {
            $hs = apache_request_headers();
            $auth = $hs['Authorization'] ?? $hs['authorization'] ?? '';
        }
        if (!is_string($auth) || stripos($auth, 'Bearer ') !== 0) return null;
        $tok = trim(substr($auth, 7));
        return $tok === '' ? null : $tok;
    }

    /** PAT (`gvk_xxx`) — raw JWT in Bearer also supported for tooling. */
    private static function verifyBearer(string $token): ?array
    {
        if (str_starts_with($token, 'gvk_')) {
            $hash  = hash('sha256', $token);
            $store = new ApiTokensStore();
            $row   = $store->findActiveByHash($hash);
            if ($row === null) return null;

            $idpUser = (new IdpClient())->getUserById($row['idp_user_id']);
            if ($idpUser === null || (int)$idpUser['active'] !== 1) return null;

            $store->markUsed($row['id']);

            return [
                'sub'       => $idpUser['id'],
                'email'     => $idpUser['email'] !== '' ? $idpUser['email'] : $row['email'],
                'roles'     => $idpUser['roles'],
                '_source'   => 'bearer',
                '_token_id' => $row['id'],
            ];
        }
        // Fallback : raw JWT sent as Bearer (useful for third-party tools).
        $claims = self::verifyToken($token);
        if ($claims === null) return null;
        $claims['_source'] = 'cookie';
        $claims['_token_id'] = null;
        return $claims;
    }

    public static function verifyCookie(): ?array
    {
        $token = $_COOKIE[self::COOKIE_NAME] ?? '';
        if (!is_string($token) || $token === '') {
            return null;
        }
        return self::verifyToken($token);
    }

    public static function verifyToken(string $token): ?array
    {
        return self::verifyTokenForAudiences($token, [self::AUDIENCE]);
    }

    /** Bearer brut (pour un endpoint qui fait sa PROPRE vérif d'audience). */
    public static function bearerToken(): ?string
    {
        return self::extractBearer();
    }

    /**
     * Vérifie un JWT IdP (signature JWKS + iss + exp) en acceptant une LISTE
     * d'audiences. Sert à résoudre l'identité depuis un token d'app (ex.
     * aud=fees.groupeverlaine.com), SANS élargir l'auth globale (aud=identity).
     */
    public static function verifyTokenForAudiences(string $token, array $allowedAuds): ?array
    {
        try {
            $keys = JWK::parseKeySet(self::loadJwks());
            $payload = JWT::decode($token, $keys);
            $arr = json_decode(json_encode($payload), true);
            if (!is_array($arr)) {
                return null;
            }
            if (($arr['iss'] ?? '') !== self::ISSUER) {
                return null;
            }
            // `aud` peut etre une string ou un array de strings (RFC 7519).
            $aud = $arr['aud'] ?? null;
            $audOk = (is_string($aud) && in_array($aud, $allowedAuds, true))
                || (is_array($aud) && count(array_intersect($aud, $allowedAuds)) > 0);
            if (!$audOk) {
                return null;
            }
            return $arr;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // Public : sert de proxy JWKS (le Worker Cloudflare de fee-manager ne peut pas
    // fetch id.groupeverlaine.com lui-même → il passe par le CRM). Caché 1h.
    public static function loadJwks(): array
    {
        $cached = self::readCache();
        if ($cached !== null) {
            return $cached;
        }
        $fresh = self::fetchJwks();
        self::writeCache($fresh);
        return $fresh;
    }

    private static function readCache(): ?array
    {
        if (!is_file(self::JWKS_CACHE_FILE)) {
            return null;
        }
        $age = time() - filemtime(self::JWKS_CACHE_FILE);
        if ($age > self::JWKS_CACHE_TTL) {
            return null;
        }
        $raw = @file_get_contents(self::JWKS_CACHE_FILE);
        if ($raw === false) {
            return null;
        }
        $j = json_decode($raw, true);
        if (!is_array($j) || !isset($j['keys'])) {
            return null;
        }
        return $j;
    }

    private static function writeCache(array $jwks): void
    {
        $tmp = self::JWKS_CACHE_FILE . '.' . getmypid();
        if (file_put_contents($tmp, json_encode($jwks)) !== false) {
            @rename($tmp, self::JWKS_CACHE_FILE);
        }
    }

    private static function fetchJwks(): array
    {
        $ch = curl_init(self::JWKS_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code !== 200) {
            throw new \RuntimeException("JWKS fetch failed (HTTP $code): $err");
        }
        $j = json_decode($body, true);
        if (!is_array($j) || !isset($j['keys']) || !is_array($j['keys'])) {
            throw new \RuntimeException('JWKS payload invalid');
        }
        return $j;
    }
}

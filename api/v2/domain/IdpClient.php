<?php
/**
 * IdpClient - client HTTP service-to-service vers id.groupeverlaine.com.
 *
 * → C'est le SEUL endroit où l'API parle à l'IdP.
 * → Pas d'accès direct à la base de l'IdP : strict respect de la séparation
 *   par domaine fonctionnel (`id` = users/roles, `api` = caps + domaine
 *   métier).
 * → Token d'admin (`Config::IDP_ADMIN_TOKEN`) envoyé en header `x-admin-token`.
 * → Cache disque court (15s) sur `listRoles()` car appelée à CHAQUE requête
 *   API (calcul des caps via la hiérarchie). Bypass disponible pour
 *   l'écran admin qui veut toujours du frais.
 *   Pas de cache sur `listUsersByRole()` (volume négligeable, vient de l'écran
 *   admin uniquement).
 */

require_once __DIR__ . '/../Config.php';

final class IdpClient
{
    private const BASE_URL          = 'https://id.groupeverlaine.com';
    private const ROLES_CACHE_TTL   = 15;
    private const USERS_CACHE_TTL   = 60;
    private const CACHE_DIR         = '/tmp';
    private const CACHE_PREFIX      = 'api-idp-';

    /**
     * @return array<int, array{id:string,name:string,description:?string,color:?string,priority:int,system?:int,parent_role_id:?string,application_ids?:array<int,string>}>
     */
    public function listRoles(bool $bypassCache = false): array
    {
        if (!$bypassCache) {
            $cached = $this->readCache('roles');
            if ($cached !== null) return $cached;
        }

        $raw = $this->get('/api/admin/roles');
        if (!is_array($raw)) return [];

        $out = [];
        foreach ($raw as $r) {
            if (!is_array($r) || !isset($r['id'])) continue;
            $out[] = [
                'id'              => (string)$r['id'],
                'name'            => (string)($r['name'] ?? $r['id']),
                'description'     => isset($r['description']) ? (string)$r['description'] : null,
                'color'           => isset($r['color']) ? (string)$r['color'] : null,
                'priority'        => (int)($r['priority'] ?? 0),
                'system'          => isset($r['system']) ? (int)$r['system'] : 0,
                'parent_role_id'  => isset($r['parent_role_id']) && $r['parent_role_id'] !== null && $r['parent_role_id'] !== ''
                                       ? (string)$r['parent_role_id'] : null,
                'application_ids' => is_array($r['application_ids'] ?? null) ? array_values(array_map('strval', $r['application_ids'])) : [],
            ];
        }
        usort($out, function ($a, $b) {
            $p = $b['priority'] <=> $a['priority'];
            return $p !== 0 ? $p : strcmp($a['name'], $b['name']);
        });
        $this->writeCache('roles', $out);
        return $out;
    }

    /**
     * Liste les utilisateurs IdP qui possèdent un rôle donné.
     *
     * @return array<int, array{id:string,email:string,name:string,active:int,source:string,last_login:?int}>
     */
    public function listUsersByRole(string $roleId): array
    {
        $raw = $this->get('/api/admin/users');
        if (!is_array($raw)) return [];

        $out = [];
        foreach ($raw as $u) {
            if (!is_array($u) || !isset($u['id'])) continue;
            $roles = $u['roles'] ?? [];
            $hasRole = false;
            foreach ($roles as $r) {
                if (is_array($r) && (string)($r['id'] ?? '') === $roleId) { $hasRole = true; break; }
                if (is_string($r) && $r === $roleId) { $hasRole = true; break; }
            }
            if (!$hasRole) continue;
            $out[] = [
                'id'         => (string)$u['id'],
                'email'      => (string)($u['email'] ?? ''),
                'name'       => (string)($u['name'] ?? ''),
                'active'     => (int)($u['active'] ?? 0),
                'source'     => (string)($u['source'] ?? ''),
                'last_login' => isset($u['last_login']) ? (is_numeric($u['last_login']) ? (int)$u['last_login'] : null) : null,
            ];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'] ?: $a['email'], $b['name'] ?: $b['email']));
        return $out;
    }

    /**
     * Snapshot complet (cache 60s) de tous les utilisateurs IdP avec leurs rôles.
     * Utilisé par l'auth Bearer pour récupérer les rôles courants d'un user.
     *
     * @return array<int, array{id:string, email:string, name:string, active:int, roles:array<int, string>}>
     */
    public function listAllUsers(bool $bypassCache = false): array
    {
        if (!$bypassCache) {
            $cached = $this->readCache('users', self::USERS_CACHE_TTL);
            if ($cached !== null) return $cached;
        }
        $raw = $this->get('/api/admin/users');
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $u) {
            if (!is_array($u) || !isset($u['id'])) continue;
            $roles = [];
            foreach (($u['roles'] ?? []) as $r) {
                if (is_array($r) && isset($r['id'])) $roles[] = (string)$r['id'];
                elseif (is_string($r)) $roles[] = $r;
            }
            $out[] = [
                'id'     => (string)$u['id'],
                'email'  => (string)($u['email'] ?? ''),
                'name'   => (string)($u['name'] ?? ''),
                'active' => (int)($u['active'] ?? 0),
                'roles'  => array_values(array_unique($roles)),
            ];
        }
        $this->writeCache('users', $out);
        return $out;
    }

    /**
     * Lookup d'un user par son IdP user_id (UUID).
     * @return array{id:string, email:string, name:string, active:int, roles:array<int, string>}|null
     */
    public function getUserById(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->listAllUsers() as $u) {
            if ($u['id'] === $id) return $u;
        }
        // miss : on tente un refresh frais (l'utilisateur vient peut-être d'être créé).
        foreach ($this->listAllUsers(true) as $u) {
            if ($u['id'] === $id) return $u;
        }
        return null;
    }

    private function get(string $path)
    {
        return $this->call('GET', $path, null);
    }

    /** Expose un PUT JSON pour les controllers admin (proxy IdP). */
    public function putJson(string $path, array $body)
    {
        if (str_starts_with($path, '/api/admin/roles')) {
            // Invalidate role cache on any role mutation
            @unlink($this->cachePath('roles'));
        }
        return $this->call('PUT', $path, $body);
    }

    private function call(string $method, string $path, ?array $body)
    {
        $token = Config::require('IDP_ADMIN_TOKEN');
        $url   = self::BASE_URL . $path;
        $ch    = curl_init($url);
        $headers = [
            'Accept: application/json',
            'x-admin-token: ' . $token,
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST  => $method,
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            throw new RuntimeException("IdP call failed: {$err}");
        }
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException("IdP {$method} {$path} HTTP {$code}: " . substr((string)$resp, 0, 200));
        }
        $j = json_decode((string)$resp, true);
        if (!is_array($j)) {
            throw new RuntimeException("IdP {$path} returned non-JSON");
        }
        return $j;
    }

    private function cachePath(string $key): string
    {
        return self::CACHE_DIR . '/' . self::CACHE_PREFIX . $key . '.json';
    }

    private function readCache(string $key, ?int $ttl = null): ?array
    {
        $path = $this->cachePath($key);
        if (!is_file($path)) return null;
        $ttl = $ttl ?? self::ROLES_CACHE_TTL;
        if (time() - filemtime($path) > $ttl) return null;
        $raw = @file_get_contents($path);
        if ($raw === false) return null;
        $j = json_decode($raw, true);
        return is_array($j) ? $j : null;
    }

    private function writeCache(string $key, array $data): void
    {
        $tmp = $this->cachePath($key) . '.' . getmypid();
        if (file_put_contents($tmp, json_encode($data)) !== false) {
            @rename($tmp, $this->cachePath($key));
        }
    }
}

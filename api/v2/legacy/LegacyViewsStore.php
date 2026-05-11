<?php
/**
 * LegacyViewsStore - lit/écrit les vues sauvegardées CRM (`iso_gridviews*`)
 *                    + table sales-only `sales_view_defaults` pour la vue
 *                    active par défaut.
 *
 * → Sera supprimé en phase 2 quand on portera les vues vers D1
 *   (table `views` + `view_shares` + `view_defaults` génériques, sans préfixe).
 *
 * Le format `payload` (frontend) :
 *   { columns: string[], column_widths?: Record<string,int>,
 *     filters: Record<string, value>, sort: string, order: 'asc'|'desc' }
 *
 * Le format `json_gridview` (CRM) est géré dans `crmToPayload` /
 * `payloadToCrm` ci-dessous (préserve les clés legacy non touchées).
 */

require_once __DIR__ . '/LegacyDb.php';

final class LegacyViewsStore
{
    /** Mapping `type` (frontend Vue) -> `name_grid` (CRM legacy). */
    public const TYPE_TO_GRIDNAME = [
        'projects' => 'iso_projects',
    ];

    private LegacyDb $db;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
        $this->ensureDefaultsTable();
    }

    public function gridName(string $type): ?string
    {
        return self::TYPE_TO_GRIDNAME[$type] ?? null;
    }

    /**
     * Liste des vues visibles par l'utilisateur (les siennes + celles partagées
     * directement ou via une catégorie partagée).
     *
     * @return array<int, array<string, mixed>>  rows in frontend shape.
     */
    public function listForUser(int $idUser, int $idProfil, string $type): array
    {
        $gridName = $this->gridName($type);
        if ($gridName === null) return [];

        $gridKey   = 'grid_' . $gridName;
        $defaultId = $this->loadDefaultId($idUser, $gridName);

        $sql = "SELECT v.id_gridview, v.name_gridview, v.json_gridview,
                       v.id_gridcat, v.id_crmuser, v.position
                FROM iso_gridviews v
                LEFT JOIN iso_gridviews_shares vs ON vs.id_gridview = v.id_gridview
                LEFT JOIN iso_gridcats        c  ON c.id_gridcat   = v.id_gridcat AND c.share_views = 1
                LEFT JOIN iso_gridcats_shares cs ON cs.id_gridcat  = c.id_gridcat
                WHERE v.name_grid = '" . $this->db->escape($gridName) . "'
                  AND (
                        v.id_crmuser   = {$idUser}
                     OR vs.id_crmuser  = {$idUser}
                     OR vs.id_profil   = {$idProfil}
                     OR cs.id_crmuser  = {$idUser}
                     OR cs.id_profil   = {$idProfil}
                  )
                GROUP BY v.id_gridview
                ORDER BY v.position ASC, v.name_gridview ASC";

        $out = [];
        foreach ($this->db->fetchAll($sql) as $r) {
            $out[] = $this->shape($r, $gridKey, $defaultId, $idUser, $type);
        }
        return $out;
    }

    public function create(int $idUser, string $type, string $name, array $payload, bool $isDefault): int
    {
        $gridName = $this->gridName($type);
        if ($gridName === null) {
            throw new InvalidArgumentException("Unknown view type: {$type}");
        }
        $gridKey      = 'grid_' . $gridName;
        $jsonGridview = json_encode($this->payloadToCrm($payload, $gridName, $gridKey));

        $insert = "INSERT INTO iso_gridviews
                    (id_crmuser, name_grid, name_gridview, id_gridcat, position, json_gridview)
                   VALUES (
                    {$idUser},
                    '" . $this->db->escape($gridName) . "',
                    '" . $this->db->escape($name) . "',
                    0, 0,
                    '" . $this->db->escape($jsonGridview) . "'
                   )";
        $this->db->exec($insert);
        $id = $this->db->lastInsertId();

        if ($isDefault) $this->saveDefaultId($idUser, $gridName, $id);

        return $id;
    }

    /**
     * @return array<string, mixed>|null  ['id_gridview', 'id_crmuser', 'name_grid', 'json_gridview']
     */
    public function findOwnedRaw(int $idView, int $idUser): ?array
    {
        return $this->db->fetchOne(
            "SELECT * FROM iso_gridviews
             WHERE id_gridview = {$idView} AND id_crmuser = {$idUser}"
        );
    }

    public function update(int $idView, int $idUser, ?string $name, ?array $payload, ?bool $isDefault): void
    {
        $row = $this->findOwnedRaw($idView, $idUser);
        if ($row === null) {
            throw new RuntimeException("Vue introuvable ou non éditable (id={$idView})");
        }
        $gridName = (string)$row['name_grid'];
        $gridKey  = 'grid_' . $gridName;
        $set      = [];

        if ($name !== null && $name !== '') {
            $set[] = "name_gridview = '" . $this->db->escape($name) . "'";
        }
        if ($payload !== null) {
            $existing = json_decode((string)$row['json_gridview'], true) ?: [];
            $merged   = $this->payloadToCrm($payload, $gridName, $gridKey, $existing);
            $set[]    = "json_gridview = '" . $this->db->escape(json_encode($merged)) . "'";
        }
        if ($set) {
            $sql = "UPDATE iso_gridviews SET " . implode(', ', $set) . " WHERE id_gridview = {$idView}";
            $this->db->exec($sql);
        }

        if ($isDefault === true) {
            $this->saveDefaultId($idUser, $gridName, $idView);
        } elseif ($isDefault === false) {
            $this->clearDefaultId($idUser, $gridName, $idView);
        }
    }

    public function delete(int $idView, int $idUser): void
    {
        $this->db->exec("DELETE FROM iso_gridviews WHERE id_gridview = {$idView} AND id_crmuser = {$idUser}");
        $this->db->exec("DELETE FROM iso_gridviews_shares WHERE id_gridview = {$idView}");
        $this->db->exec("DELETE FROM sales_view_defaults  WHERE id_crmuser = {$idUser} AND id_gridview = {$idView}");
    }

    // ───── Sharing ──────────────────────────────────────────────────

    /**
     * @return array<int, array{kind:string,id:int,label:string}>
     */
    public function listShares(int $idView, int $idUser): array
    {
        $own = $this->findOwnedRaw($idView, $idUser);
        if ($own === null) {
            throw new RuntimeException("Vue introuvable ou non éditable (id={$idView})");
        }
        $sql = "SELECT vs.id_crmuser, vs.id_profil,
                       u.user_name, p.name_profil
                FROM iso_gridviews_shares vs
                LEFT JOIN iso_crmusers u ON u.id_crmuser = vs.id_crmuser
                LEFT JOIN iso_profils  p ON p.id_profil  = vs.id_profil
                WHERE vs.id_gridview = {$idView}";
        $out = [];
        foreach ($this->db->fetchAll($sql) as $r) {
            if (!empty($r['id_crmuser'])) {
                $out[] = ['kind' => 'user', 'id' => (int)$r['id_crmuser'], 'label' => (string)($r['user_name'] ?? '#'.$r['id_crmuser'])];
            } elseif (!empty($r['id_profil'])) {
                $out[] = ['kind' => 'profil', 'id' => (int)$r['id_profil'], 'label' => (string)($r['name_profil'] ?? '#'.$r['id_profil'])];
            }
        }
        return $out;
    }

    /** @param int[] $userIds @param int[] $profIds */
    public function setShares(int $idView, int $idUser, array $userIds, array $profIds): void
    {
        $own = $this->findOwnedRaw($idView, $idUser);
        if ($own === null) {
            throw new RuntimeException("Vue introuvable ou non éditable (id={$idView})");
        }
        $this->db->exec("DELETE FROM iso_gridviews_shares WHERE id_gridview = {$idView}");
        foreach ($userIds as $uid) {
            $uid = (int)$uid;
            if ($uid <= 0) continue;
            $this->db->exec("INSERT INTO iso_gridviews_shares (id_gridview, id_crmuser, id_profil) VALUES ({$idView}, {$uid}, 0)");
        }
        foreach ($profIds as $pid) {
            $pid = (int)$pid;
            if ($pid <= 0) continue;
            $this->db->exec("INSERT INTO iso_gridviews_shares (id_gridview, id_crmuser, id_profil) VALUES ({$idView}, 0, {$pid})");
        }
    }

    /**
     * @return array{users: array<int, array{id:int,label:string}>, profils: array<int, array{id:int,label:string}>}
     */
    public function shareTargets(int $idUser): array
    {
        $users = [];
        foreach ($this->db->fetchAll(
            "SELECT id_crmuser, user_name FROM iso_crmusers
             WHERE active = 1 AND id_crmuser <> {$idUser}
             ORDER BY user_name ASC"
        ) as $r) {
            $users[] = ['id' => (int)$r['id_crmuser'], 'label' => (string)$r['user_name']];
        }
        $profs = [];
        foreach ($this->db->fetchAll("SELECT id_profil, name_profil FROM iso_profils ORDER BY name_profil ASC") as $r) {
            $profs[] = ['id' => (int)$r['id_profil'], 'label' => (string)$r['name_profil']];
        }
        return ['users' => $users, 'profils' => $profs];
    }

    // ───── Mapping ──────────────────────────────────────────────────

    private function shape(array $r, string $gridKey, ?int $defaultId, int $idUser, string $type): array
    {
        $raw  = json_decode((string)$r['json_gridview'], true) ?: [];
        $body = $raw[$gridKey]['default'] ?? $raw[$gridKey] ?? [];
        return [
            'id'          => (int)$r['id_gridview'],
            'name'        => (string)($r['name_gridview'] ?? ''),
            'type'        => $type,
            'payload'     => $this->crmToPayload(is_array($body) ? $body : []),
            'is_default'  => $defaultId !== null && (int)$r['id_gridview'] === $defaultId,
            'is_owner'    => (int)$r['id_crmuser'] === $idUser,
            'date_create' => null,
            'date_update' => null,
        ];
    }

    /** json_gridview body -> ViewPayload. */
    private function crmToPayload(array $body): array
    {
        $out = [];

        if (!empty($body['columns']) && is_array($body['columns'])) {
            $cols = [];
            $widths = [];
            foreach ($body['columns'] as $key => $info) {
                $hidden = $info['hidden'] ?? 'false';
                if ($hidden === 'true' || $hidden === true) continue;
                $cols[] = ['key' => (string)$key, 'order' => (int)($info['order'] ?? 0)];
                $w = (int)($info['width'] ?? 0);
                if ($w > 0) $widths[(string)$key] = $w;
            }
            usort($cols, fn($a, $b) => $a['order'] <=> $b['order']);
            $out['columns'] = array_map(fn($c) => $c['key'], $cols);
            if (!empty($widths)) $out['column_widths'] = $widths;
        }

        $rules = [];
        if (!empty($body['filters']) && is_array($body['filters'])) {
            $rules = $body['filters'];
        } elseif (!empty($body['globfilters']['filters']) && is_array($body['globfilters']['filters'])) {
            // Aplatit globfilters (groupes) en liste AND simple : la SPA ne supporte
            // pas encore les arbres booléens.
            foreach ($body['globfilters']['filters'] as $group) {
                $conds = isset($group['conds']) ? $group['conds'] : (is_array($group) ? $group : []);
                if (is_array($conds)) {
                    foreach ($conds as $r) if (is_array($r)) $rules[] = $r;
                }
            }
        }

        if (!empty($rules)) {
            $filters = [];
            foreach ($rules as $r) {
                $name = $r['name'] ?? null;
                $ope  = $r['ope']  ?? 'eq';
                $val  = $r['value'] ?? null;
                if (!$name) continue;
                if ($ope === 'in' || $ope === 'notin') {
                    $arr = is_array($val) ? $val : array_filter(array_map('trim', explode(',', (string)$val)));
                    if (!empty($arr)) $filters[$name] = array_values($arr);
                } else {
                    $filters[$name] = $val;
                }
            }
            if (!empty($filters)) $out['filters'] = $filters;
        }

        if (!empty($body['sortby']))  $out['sort']  = (string)$body['sortby'];
        if (!empty($body['sortord'])) $out['order'] = ((string)$body['sortord'] === 'desc') ? 'desc' : 'asc';

        return $out;
    }

    /** ViewPayload -> json_gridview (préserve les clés legacy non touchées). */
    private function payloadToCrm(array $payload, string $gridName, string $gridKey, array $existing = []): array
    {
        $base = $existing[$gridKey]['default'] ?? [];

        if (isset($payload['columns']) && is_array($payload['columns'])) {
            $widths = is_array($payload['column_widths'] ?? null) ? $payload['column_widths'] : [];
            $cols = [];
            $i = 1;
            foreach ($payload['columns'] as $key) {
                $k = (string)$key;
                $w = isset($widths[$k]) ? (int)$widths[$k] : 0;
                $cols[$k] = [
                    'order'  => $i++,
                    'hidden' => 'false',
                    'width'  => $w > 0 ? (string)$w : '',
                ];
            }
            $base['columns'] = $cols;
        }

        if (isset($payload['filters']) && is_array($payload['filters'])) {
            $rules = [];
            foreach ($payload['filters'] as $name => $value) {
                if ($value === null || $value === '' || $value === []) continue;
                if (is_array($value)) {
                    $rules[] = ['name' => (string)$name, 'ope' => 'in', 'value' => array_values($value)];
                } else {
                    $rules[] = ['name' => (string)$name, 'ope' => 'eq', 'value' => $value];
                }
            }
            $base['filters'] = $rules;
            unset($base['globfilters']);
        }

        if (isset($payload['sort']))  $base['sortby']  = (string)$payload['sort'];
        if (isset($payload['order'])) $base['sortord'] = ($payload['order'] === 'desc') ? 'desc' : 'asc';

        $base['nbbypage']   = $base['nbbypage']   ?? 50;
        $base['numpage']    = $base['numpage']    ?? 1;
        $base['fitcontent'] = $base['fitcontent'] ?? 'condensed';
        $base['frozencols'] = $base['frozencols'] ?? 1;

        $existing[$gridKey] = ['default' => $base];
        return $existing;
    }

    // ───── sales_view_defaults (sales-only) ─────────────────────────

    private bool $defaultsTableChecked = false;

    private function ensureDefaultsTable(): void
    {
        if ($this->defaultsTableChecked) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS sales_view_defaults (
            id_crmuser   INT UNSIGNED NOT NULL,
            name_grid    VARCHAR(64)  NOT NULL,
            id_gridview  INT UNSIGNED NOT NULL,
            PRIMARY KEY (id_crmuser, name_grid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Migration douce : récupère l'ancienne table si elle existe.
        $exists = $this->db->fetchOne(
            "SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'iso_gridviews_defaults' LIMIT 1"
        );
        if ($exists) {
            $this->db->exec(
                "INSERT IGNORE INTO sales_view_defaults (id_crmuser, name_grid, id_gridview)
                 SELECT id_crmuser, name_grid, id_gridview FROM iso_gridviews_defaults"
            );
            $this->db->exec("DROP TABLE iso_gridviews_defaults");
        }
        $this->defaultsTableChecked = true;
    }

    private function loadDefaultId(int $idUser, string $gridName): ?int
    {
        $row = $this->db->fetchOne(
            "SELECT id_gridview FROM sales_view_defaults
             WHERE id_crmuser = {$idUser}
               AND name_grid  = '" . $this->db->escape($gridName) . "'"
        );
        return $row ? (int)$row['id_gridview'] : null;
    }

    private function saveDefaultId(int $idUser, string $gridName, int $idView): void
    {
        $this->db->exec(
            "INSERT INTO sales_view_defaults (id_crmuser, name_grid, id_gridview)
             VALUES ({$idUser}, '" . $this->db->escape($gridName) . "', {$idView})
             ON DUPLICATE KEY UPDATE id_gridview = VALUES(id_gridview)"
        );
    }

    private function clearDefaultId(int $idUser, string $gridName, int $idView): void
    {
        $this->db->exec(
            "DELETE FROM sales_view_defaults
             WHERE id_crmuser = {$idUser}
               AND name_grid  = '" . $this->db->escape($gridName) . "'
               AND id_gridview = {$idView}"
        );
    }
}

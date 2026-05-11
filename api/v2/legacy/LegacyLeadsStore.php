<?php
/**
 * LegacyLeadsStore - lecture et statistiques des leads injectés
 * (`iso_injections_track`).
 *
 * Tout SQL touchant à `iso_*` vit ici. Sera supprimé en phase 2 quand
 * la table sera portée vers D1 (probablement renommée `sales_leads`).
 */

require_once __DIR__ . '/LegacyDb.php';

final class LegacyLeadsStore
{
    private LegacyDb $db;

    public const STATUS_VALID      = 'valid';
    public const STATUS_DUPLICATE  = 'duplicate';
    public const STATUS_FRAUDULENT = 'fraudulent';

    public function __construct(LegacyDb $db)
    {
        $this->db = $db;
    }

    public static function fromGlobals(): self
    {
        return new self(LegacyDb::singleton());
    }

    /**
     * @param array{
     *   q?:string, status?:string, source?:string, utm_source?:string,
     *   date_start?:string, date_end?:string,
     *   page?:int, per_page?:int, sort?:string
     * } $filters
     * @return array{rows:array, total:int, page:int, per_page:int, pages:int}
     */
    public function list(array $filters): array
    {
        $perPage = min(200, max(1, (int) ($filters['per_page'] ?? 50)));
        $sort    = (string) ($filters['sort'] ?? 'date_desc');
        $cursor  = (string) ($filters['cursor'] ?? '');
        $page    = max(1, (int) ($filters['page'] ?? 1));

        $where = $this->buildWhere($filters);

        // Cursor pagination is opt-in (controller sets `use_cursor=true` when
        // the client passed `?cursor=` in the query string). It is only valid
        // for the default sort (date_desc) — other sorts have no stable keyset
        // and silently fall back to OFFSET/LIMIT.
        if (!empty($filters['use_cursor']) && $sort === 'date_desc') {
            return $this->listKeyset($where, $perPage, $cursor);
        }

        $orderBy = match ($sort) {
            'date_asc'  => 'it.date ASC, it.id_injection_track ASC',
            'name_asc'  => 'it.last_name ASC, it.first_name ASC',
            'name_desc' => 'it.last_name DESC, it.first_name DESC',
            'email_asc' => 'it.email ASC',
            default     => 'it.date DESC, it.id_injection_track DESC',
        };

        $offset = ($page - 1) * $perPage;
        $total = (int) ($this->db->fetchOne("SELECT COUNT(*) AS c FROM iso_injections_track it WHERE {$where}")['c'] ?? 0);

        $rows = [];
        foreach ($this->fetchPage($where, $orderBy, $perPage, $offset) as $r) {
            $rows[] = $this->mapRow($r);
        }

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'pages'       => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
            'next_cursor' => null,
        ];
    }

    /**
     * Keyset pagination on `(date DESC, id_injection_track DESC)`. Stays
     * sub-100ms even at lead n°50000 because we never seek past the index.
     */
    private function listKeyset(string $where, int $perPage, string $cursor): array
    {
        $cursorWhere = '';
        if ($cursor !== '') {
            $decoded = $this->decodeCursor($cursor);
            if ($decoded !== null) {
                $ts = $this->db->escape($decoded['ts']);
                $id = (int) $decoded['id'];
                // Row-value comparison — supported by MariaDB 10+ and SQLite 3.15+
                // (D1 is fine). The classical `OR` rewrite confuses the MariaDB
                // optimizer when combined with `ORDER BY ... DESC LIMIT N` over
                // the `(date, id)` composite index : it returns 0 rows for some
                // cursors. Row constructors keep the index range scan correct.
                $cursorWhere = " AND (it.date, it.id_injection_track) < ('{$ts}', {$id})";
            }
        }
        $rows = [];
        $raw = $this->fetchPage($where . $cursorWhere, 'it.date DESC, it.id_injection_track DESC', $perPage + 1, 0);
        $hasMore = count($raw) > $perPage;
        if ($hasMore) array_pop($raw);
        foreach ($raw as $r) {
            $rows[] = $this->mapRow($r);
        }

        $next = null;
        if ($hasMore && $raw) {
            $last = end($raw);
            $next = $this->encodeCursor((string) $last['date'], (int) $last['id_injection_track']);
        }

        return [
            'rows'        => $rows,
            'total'       => null,        // unknown (skipped to keep response sub-100ms)
            'page'        => null,
            'per_page'    => $perPage,
            'pages'       => null,
            'next_cursor' => $next,
        ];
    }

    private function fetchPage(string $where, string $orderBy, int $limit, int $offset): array
    {
        return $this->db->fetchAll(
            "SELECT it.id_injection_track, it.first_name, it.last_name, it.tel1, it.email,
                    it.utm_source, it.utm_medium, it.utm_campain, it.utm_content, it.utm_term,
                    it.gclid, it.msclkid, it.source_page, it.source_url,
                    it.format_form_submitted, it.support_form_submitted,
                    it.is_fraudulent, it.is_doublon, it.details_fraudulent,
                    it.date, it.created,
                    it.table_entity, it.id_entity,
                    it.id_provider, it.ip_injection, it.ip,
                    pr.name_provider AS provider_name
             FROM iso_injections_track it
             LEFT JOIN iso_providers pr ON pr.id_provider = it.id_provider
             WHERE {$where}
             ORDER BY {$orderBy}
             LIMIT {$limit} OFFSET {$offset}"
        );
    }

    private function encodeCursor(string $ts, int $id): string
    {
        return rtrim(strtr(base64_encode(json_encode(['ts' => $ts, 'id' => $id])), '+/', '-_'), '=');
    }

    /**
     * @return array{ts:string, id:int}|null
     */
    private function decodeCursor(string $cursor): ?array
    {
        $padded = strtr($cursor, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $raw = base64_decode($padded, true);
        if ($raw === false) return null;
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['ts'], $decoded['id'])) return null;
        return ['ts' => (string) $decoded['ts'], 'id' => (int) $decoded['id']];
    }

    public function findById(int $id): ?array
    {
        if ($id <= 0) return null;
        $row = $this->db->fetchOne(
            "SELECT it.*, pr.name_provider
             FROM iso_injections_track it
             LEFT JOIN iso_providers pr ON pr.id_provider = it.id_provider
             WHERE it.id_injection_track = {$id} LIMIT 1"
        );
        if ($row === null) return null;
        $row['provider_name'] = $row['name_provider'] ?? null;
        return $this->mapRow($row, /*detailed*/ true);
    }

    /**
     * @return array{total:int, valid:int, duplicate:int, fraudulent:int}
     */
    public function stats(array $filters): array
    {
        $where = $this->buildWhere($filters);
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN it.is_fraudulent = 0 AND it.is_doublon = 0 THEN 1 ELSE 0 END) AS valid,
                    SUM(CASE WHEN it.is_doublon = 1 THEN 1 ELSE 0 END) AS duplicate,
                    SUM(CASE WHEN it.is_fraudulent = 1 THEN 1 ELSE 0 END) AS fraudulent
             FROM iso_injections_track it WHERE {$where}"
        ) ?? [];
        return [
            'total'      => (int) ($row['total'] ?? 0),
            'valid'      => (int) ($row['valid'] ?? 0),
            'duplicate'  => (int) ($row['duplicate'] ?? 0),
            'fraudulent' => (int) ($row['fraudulent'] ?? 0),
        ];
    }

    private function buildWhere(array $filters): string
    {
        $parts = ['1=1'];
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = $this->db->escapeLike($q);
            $parts[] = "(it.first_name LIKE '%{$like}%' OR it.last_name LIKE '%{$like}%' OR it.email LIKE '%{$like}%' OR it.tel1 LIKE '%{$like}%')";
        }
        $status = (string) ($filters['status'] ?? '');
        if ($status === self::STATUS_DUPLICATE)       $parts[] = 'it.is_doublon = 1';
        elseif ($status === self::STATUS_FRAUDULENT)  $parts[] = 'it.is_fraudulent = 1';
        elseif ($status === self::STATUS_VALID)       $parts[] = 'it.is_doublon = 0 AND it.is_fraudulent = 0';

        $source = trim((string) ($filters['source'] ?? ''));
        if ($source !== '') $parts[] = "it.source_page = '" . $this->db->escape($source) . "'";

        $utm = trim((string) ($filters['utm_source'] ?? ''));
        if ($utm !== '') $parts[] = "it.utm_source = '" . $this->db->escape($utm) . "'";

        $ds = trim((string) ($filters['date_start'] ?? ''));
        $de = trim((string) ($filters['date_end'] ?? ''));
        if ($ds !== '') $parts[] = "it.date >= '" . $this->db->escape($ds) . " 00:00:00'";
        if ($de !== '') $parts[] = "it.date <= '" . $this->db->escape($de) . " 23:59:59'";

        return implode(' AND ', $parts);
    }

    private function mapRow(array $r, bool $detailed = false): array
    {
        $status = self::STATUS_VALID;
        if ((int) ($r['is_fraudulent'] ?? 0) === 1)   $status = self::STATUS_FRAUDULENT;
        elseif ((int) ($r['is_doublon'] ?? 0) === 1)  $status = self::STATUS_DUPLICATE;

        $base = [
            'id'           => (int) ($r['id_injection_track'] ?? 0),
            'first_name'   => (string) ($r['first_name'] ?? ''),
            'last_name'    => (string) ($r['last_name'] ?? ''),
            'email'        => (string) ($r['email'] ?? ''),
            'phone'        => (string) ($r['tel1'] ?? ''),
            'date'         => (string) ($r['date'] ?? ''),
            'status'       => $status,
            'source_page'  => (string) ($r['source_page'] ?? ''),
            'utm' => [
                'source'   => (string) ($r['utm_source'] ?? ''),
                'medium'   => (string) ($r['utm_medium'] ?? ''),
                'campaign' => (string) ($r['utm_campain'] ?? ''),
                'content'  => (string) ($r['utm_content'] ?? ''),
                'term'     => (string) ($r['utm_term'] ?? ''),
            ],
            'provider' => [
                'id'   => isset($r['id_provider']) ? (int) $r['id_provider'] : null,
                'name' => (string) ($r['provider_name'] ?? ''),
            ],
            'crm_link' => [
                'table' => (string) ($r['table_entity'] ?? ''),
                'id'    => (int) ($r['id_entity'] ?? 0),
            ],
        ];

        if ($detailed) {
            $base['gclid']        = (string) ($r['gclid'] ?? '');
            $base['msclkid']      = (string) ($r['msclkid'] ?? '');
            $base['source_url']   = (string) ($r['source_url'] ?? '');
            $base['format_form']  = (string) ($r['format_form_submitted'] ?? '');
            $base['support_form'] = (string) ($r['support_form_submitted'] ?? '');
            $base['fraud_details'] = (string) ($r['details_fraudulent'] ?? '');
            $base['ip_injection'] = (string) ($r['ip_injection'] ?? '');
            $base['ip']           = (string) ($r['ip'] ?? '');
            $base['details']      = (string) ($r['details'] ?? '');
            $base['created']      = (string) ($r['created'] ?? '');
        }
        return $base;
    }
}

<?php
/**
 * LegacySettingsStore - generic CRUD on iso_* settings/tag tables.
 *
 * Encapsulates ALL the SQL and the use of escape() / escapeIdentifier().
 * SettingsApiController is now a thin orchestrator (validation + JSON I/O).
 *
 * Will be removed in phase 2 (ported to infra/d1/D1SettingsStore.php).
 */

require_once __DIR__ . '/LegacyDb.php';

final class LegacySettingsStore
{
    public const SCHEMAS = [
        'status_com' => [
            'table' => 'iso_status_com', 'pk' => 'id_status_com',
            'name_col' => 'name_status_com', 'color_col' => 'color_status_com',
            'sort_col' => 'corresp_master_com',
            'extra' => ['need_reason_int' => 'need_reason', 'corresp_master_com_int' => 'corresp_master_com'],
        ],
        'status_conf' => [
            'table' => 'iso_status_conf', 'pk' => 'id_status_conf',
            'name_col' => 'name_status_conf', 'color_col' => 'color_status_conf',
            'sort_col' => 'position_status_conf',
        ],
        'master_ultimate' => [
            'table' => 'iso_masters_ultimate', 'pk' => 'id_master_ultimate',
            'name_col' => 'name_master_ultimate', 'color_col' => 'color_master_ultimate',
            'sort_col' => null,
        ],
        'free_filters' => [
            'table' => 'iso_free_filters', 'pk' => 'id_free_filter',
            'name_col' => 'name_free_filter', 'color_col' => 'color_free_filter',
            'sort_col' => null,
        ],
        'status_cee'         => ['table' => 'iso_status_cee',         'pk' => 'id_status_cee',     'name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
        'status_mpr'         => ['table' => 'iso_status_mpr',         'pk' => 'id_status_mpr',     'name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
        'status_pose'        => ['table' => 'iso_status_pose',        'pk' => 'id_status_pose',    'name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
        'status_mairie'      => ['table' => 'iso_status_mairie',      'pk' => 'id_status_mairie',  'name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
        'status_consuel'     => ['table' => 'iso_status_consuel',     'pk' => 'id_status_consuel', 'name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
        'status_enedis'      => ['table' => 'iso_status_enedis',      'pk' => 'id_status_enedis',  'name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
        'status_paiement'    => ['table' => 'iso_status_paiement',    'pk' => 'id_status_paiement','name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
        'status_financement' => ['table' => 'iso_status_financement', 'pk' => 'id_status_finance', 'name_col' => 'name_status', 'color_col' => 'color', 'sort_col' => 'step'],
    ];

    private LegacyDb $db;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
    }

    public function knownKinds(): array
    {
        return array_keys(self::SCHEMAS);
    }

    public function schema(string $kind): array
    {
        if (!isset(self::SCHEMAS[$kind])) {
            throw new InvalidArgumentException('Unknown settings kind: ' . $kind);
        }
        return self::SCHEMAS[$kind];
    }

    /** @return array<int, array<string, mixed>> */
    public function listAll(string $kind): array
    {
        $s = $this->schema($kind);
        $rows = $this->db->fetchAll($this->buildSelectAll($s));
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->cast((array) $r, $s);
        }
        return $out;
    }

    public function fetchOne(string $kind, int $id): ?array
    {
        $s = $this->schema($kind);
        $row = $this->db->fetchOne($this->buildSelectOne($s, $id));
        return $row !== null ? $this->cast((array) $row, $s) : null;
    }

    /**
     * @param array<string, mixed> $body
     * @return int Inserted PK.
     */
    public function create(string $kind, array $body): int
    {
        $s = $this->schema($kind);
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Name is required');
        }
        $color = trim((string) ($body['color'] ?? ''));

        $cols = [$this->db->escapeIdentifier($s['name_col'])];
        $vals = ["'" . $this->db->escape($name) . "'"];

        if (!empty($s['color_col'])) {
            $cols[] = $this->db->escapeIdentifier($s['color_col']);
            $vals[] = "'" . $this->db->escape($color) . "'";
        }

        foreach (($s['extra'] ?? []) as $pubKey => $sqlCol) {
            $key = preg_replace('/_int$/', '', $pubKey);
            if (array_key_exists($key, $body)) {
                $cols[] = $this->db->escapeIdentifier($sqlCol);
                $vals[] = $this->isInt($pubKey)
                    ? (string) (int) $body[$key]
                    : "'" . $this->db->escape((string) $body[$key]) . "'";
            }
        }

        $table = $this->db->escapeIdentifier($s['table']);
        $sql = "INSERT INTO {$table} (" . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')';
        $this->db->exec($sql);
        return $this->db->lastInsertId();
    }

    /**
     * @param array<string, mixed> $body
     */
    public function update(string $kind, int $id, array $body): void
    {
        $s = $this->schema($kind);
        $sets = [];

        if (array_key_exists('name', $body)) {
            $name = trim((string) $body['name']);
            if ($name === '') {
                throw new InvalidArgumentException('Name cannot be empty');
            }
            $sets[] = $this->db->escapeIdentifier($s['name_col']) . " = '" . $this->db->escape($name) . "'";
        }

        if (!empty($s['color_col']) && array_key_exists('color', $body)) {
            $sets[] = $this->db->escapeIdentifier($s['color_col']) . " = '" . $this->db->escape((string) $body['color']) . "'";
        }

        foreach (($s['extra'] ?? []) as $pubKey => $sqlCol) {
            $key = preg_replace('/_int$/', '', $pubKey);
            if (array_key_exists($key, $body)) {
                $value = $this->isInt($pubKey)
                    ? (string) (int) $body[$key]
                    : "'" . $this->db->escape((string) $body[$key]) . "'";
                $sets[] = $this->db->escapeIdentifier($sqlCol) . " = " . $value;
            }
        }

        if (!$sets) {
            throw new InvalidArgumentException('No fields to update');
        }

        $table = $this->db->escapeIdentifier($s['table']);
        $pk    = $this->db->escapeIdentifier($s['pk']);
        $this->db->exec("UPDATE {$table} SET " . implode(',', $sets) . " WHERE {$pk} = " . (int) $id);
    }

    public function delete(string $kind, int $id): void
    {
        $s = $this->schema($kind);
        $table = $this->db->escapeIdentifier($s['table']);
        $pk    = $this->db->escapeIdentifier($s['pk']);
        $this->db->exec("DELETE FROM {$table} WHERE {$pk} = " . (int) $id);
    }

    /**
     * @param array<int, int|string> $ids
     */
    public function reorder(string $kind, array $ids): void
    {
        $s = $this->schema($kind);
        if (!$s['sort_col']) {
            throw new InvalidArgumentException('Reorder is not supported for this kind: ' . $kind);
        }
        $table   = $this->db->escapeIdentifier($s['table']);
        $sortCol = $this->db->escapeIdentifier($s['sort_col']);
        $pk      = $this->db->escapeIdentifier($s['pk']);
        foreach ($ids as $i => $id) {
            $this->db->exec(
                "UPDATE {$table} SET {$sortCol} = " . ((int) $i + 1)
                . " WHERE {$pk} = " . (int) $id
            );
        }
    }

    private function buildSelectAll(array $s): string
    {
        $cols  = $this->selectColumns($s);
        $table = $this->db->escapeIdentifier($s['table']);
        $pk    = $this->db->escapeIdentifier($s['pk']);
        $order = $s['sort_col'] !== null
            ? $this->db->escapeIdentifier($s['sort_col'])
            : $pk;
        return 'SELECT ' . implode(',', $cols) . " FROM {$table} ORDER BY {$order} ASC, {$pk} ASC";
    }

    private function buildSelectOne(array $s, int $id): string
    {
        $cols  = $this->selectColumns($s);
        $table = $this->db->escapeIdentifier($s['table']);
        $pk    = $this->db->escapeIdentifier($s['pk']);
        return 'SELECT ' . implode(',', $cols) . " FROM {$table} WHERE {$pk} = " . (int) $id;
    }

    /** @return array<int, string> */
    private function selectColumns(array $s): array
    {
        $cols = [
            $this->db->escapeIdentifier($s['pk']) . ' AS id',
            $this->db->escapeIdentifier($s['name_col']) . ' AS name',
            (!empty($s['color_col'])
                ? $this->db->escapeIdentifier($s['color_col']) . ' AS color'
                : "'' AS color"),
        ];
        foreach (($s['extra'] ?? []) as $pubKey => $sqlCol) {
            $alias = preg_replace('/_int$/', '', $pubKey);
            $cols[] = $this->db->escapeIdentifier($sqlCol) . ' AS ' . $this->db->escapeIdentifier($alias);
        }
        return $cols;
    }

    private function cast(array $r, array $s): array
    {
        $out = [
            'id'    => (int) ($r['id'] ?? 0),
            'name'  => (string) ($r['name'] ?? ''),
            'color' => (string) ($r['color'] ?? ''),
        ];
        foreach (($s['extra'] ?? []) as $pubKey => $_) {
            $key = preg_replace('/_int$/', '', $pubKey);
            $out[$key] = $this->isInt($pubKey)
                ? (int) ($r[$key] ?? 0)
                : (string) ($r[$key] ?? '');
        }
        return $out;
    }

    private function isInt(string $pubKey): bool
    {
        return str_ends_with($pubKey, '_int');
    }
}

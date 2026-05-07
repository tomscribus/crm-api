<?php
/**
 * RoleCapabilitiesStore - matrice "rôle IdP → capabilities sales".
 *
 * → Stockage local (table `sales_role_capabilities`) — sales est seul
 *   propriétaire de cette information (séparation par domaine fonctionnel).
 * → L'IdP ne sait rien des caps de sales : il ne fait qu'émettre des `roles`
 *   dans le JWT. C'est sales qui décide ce que chaque rôle a le droit de
 *   faire.
 *
 * Schéma `sales_role_capabilities` (compatible D1 / SQLite + MariaDB) :
 *   role_id     VARCHAR(64)  NOT NULL,
 *   capability  VARCHAR(64)  NOT NULL,
 *   PRIMARY KEY (role_id, capability)
 *
 * NB : passe par `LegacyDb` faute de mieux pour la phase 1. Sera porté en
 * D1 lors de la phase 4 sans changer le contrat public de cette classe.
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/Capabilities.php';

final class RoleCapabilitiesStore
{
    private LegacyDb $db;
    private bool $tableChecked = false;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
    }

    private function ensureTable(): void
    {
        if ($this->tableChecked) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS sales_role_capabilities (
            role_id    VARCHAR(64) NOT NULL,
            capability VARCHAR(64) NOT NULL,
            PRIMARY KEY (role_id, capability)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->tableChecked = true;
    }

    /**
     * Retourne TOUTES les caps assignées à au moins un des rôles donnés.
     * @param string[] $roleIds
     * @return string[] capabilities (déjà uniques, triées)
     */
    public function capabilitiesForRoles(array $roleIds): array
    {
        $this->ensureTable();
        $clean = array_values(array_unique(array_filter(
            array_map(static fn($r) => is_string($r) ? trim($r) : '', $roleIds),
            static fn($r) => $r !== '' && strlen($r) <= 64
        )));
        if (!$clean) return [];
        $list = implode(',', array_map(fn($r) => "'" . $this->db->escape($r) . "'", $clean));
        $sql = "SELECT DISTINCT capability FROM sales_role_capabilities WHERE role_id IN ({$list})";
        $caps = [];
        foreach ($this->db->fetchAll($sql) as $r) {
            $caps[] = (string)$r['capability'];
        }
        sort($caps);
        return $caps;
    }

    /**
     * Retourne la matrice complète : roleId → string[] caps.
     * @param string[]|null $roleIds  si fourni, restreint aux rôles donnés.
     * @return array<string, string[]>
     */
    public function matrix(?array $roleIds = null): array
    {
        $this->ensureTable();
        $where = '';
        if ($roleIds !== null) {
            $clean = array_values(array_unique(array_filter(
                array_map(static fn($r) => is_string($r) ? trim($r) : '', $roleIds),
                static fn($r) => $r !== '' && strlen($r) <= 64
            )));
            if (!$clean) return [];
            $list  = implode(',', array_map(fn($r) => "'" . $this->db->escape($r) . "'", $clean));
            $where = " WHERE role_id IN ({$list})";
        }
        $out = [];
        foreach ($this->db->fetchAll("SELECT role_id, capability FROM sales_role_capabilities{$where} ORDER BY role_id ASC, capability ASC") as $r) {
            $rid = (string)$r['role_id'];
            $out[$rid] ??= [];
            $out[$rid][] = (string)$r['capability'];
        }
        return $out;
    }

    /**
     * Remplace l'ensemble des caps d'un rôle par celles fournies.
     * Filtre les caps inconnues (silencieusement) pour éviter les corruptions.
     * @param string[] $caps
     */
    public function setForRole(string $roleId, array $caps): void
    {
        $this->ensureTable();
        $roleId = trim($roleId);
        if ($roleId === '' || strlen($roleId) > 64) {
            throw new InvalidArgumentException('Invalid role_id');
        }
        $allowed = array_flip(Caps::all());
        $clean   = [];
        foreach ($caps as $c) {
            if (!is_string($c)) continue;
            if (isset($allowed[$c])) $clean[$c] = $c;
        }
        $this->db->exec("DELETE FROM sales_role_capabilities WHERE role_id = '" . $this->db->escape($roleId) . "'");
        foreach ($clean as $cap) {
            $this->db->exec("INSERT INTO sales_role_capabilities (role_id, capability) VALUES ('"
                . $this->db->escape($roleId) . "', '" . $this->db->escape($cap) . "')");
        }
    }

    public function isEmpty(): bool
    {
        $this->ensureTable();
        $row = $this->db->fetchOne("SELECT 1 AS x FROM sales_role_capabilities LIMIT 1");
        return $row === null;
    }

    /**
     * Bulk insert (idempotent : n'écrase pas un rôle déjà configuré).
     * Utilisé par le seed initial.
     * @param array<string, string[]> $matrix
     */
    public function seedIfMissing(array $matrix): int
    {
        $this->ensureTable();
        $allowed  = array_flip(Caps::all());
        $inserted = 0;
        foreach ($matrix as $roleId => $caps) {
            $roleId = (string)$roleId;
            $row = $this->db->fetchOne("SELECT 1 AS x FROM sales_role_capabilities WHERE role_id = '" . $this->db->escape($roleId) . "' LIMIT 1");
            if ($row !== null) continue;
            foreach ($caps as $cap) {
                if (!isset($allowed[$cap])) continue;
                $this->db->exec("INSERT IGNORE INTO sales_role_capabilities (role_id, capability) VALUES ('"
                    . $this->db->escape($roleId) . "', '" . $this->db->escape($cap) . "')");
                $inserted++;
            }
        }
        return $inserted;
    }
}

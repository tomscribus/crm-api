<?php
/**
 * UserCapabilityOverridesStore - overrides "user × cap" propres à sales.
 *
 * → Permet de granter ou denier une capability spécifique à un utilisateur,
 *   au-dessus de ce que ses rôles lui donnent.
 * → Précédence : `deny` > `grant` > rôles.
 * → Stockage local sales (`sales_user_capability_overrides`). L'IdP n'a pas
 *   à connaître les caps de sales (séparation par domaine fonctionnel).
 *
 * Schéma :
 *   user_id     VARCHAR(64)  NOT NULL,   ← UUID utilisateur IdP
 *   capability  VARCHAR(64)  NOT NULL,
 *   action      ENUM('grant','deny') NOT NULL,
 *   updated_at  DATETIME     NOT NULL,
 *   PRIMARY KEY (user_id, capability)
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';
require_once __DIR__ . '/Capabilities.php';

final class UserCapabilityOverridesStore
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
        $this->db->exec("CREATE TABLE IF NOT EXISTS sales_user_capability_overrides (
            user_id    VARCHAR(64) NOT NULL,
            capability VARCHAR(64) NOT NULL,
            action     ENUM('grant','deny') NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (user_id, capability)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->tableChecked = true;
    }

    /**
     * @return array{grant: string[], deny: string[]}
     */
    public function forUser(string $userId): array
    {
        $this->ensureTable();
        if ($userId === '' || strlen($userId) > 64) return ['grant' => [], 'deny' => []];
        $sql = "SELECT capability, action FROM sales_user_capability_overrides
                WHERE user_id = '" . $this->db->escape($userId) . "'";
        $grant = $deny = [];
        foreach ($this->db->fetchAll($sql) as $r) {
            $cap    = (string)$r['capability'];
            $action = (string)$r['action'];
            if ($action === 'grant') $grant[] = $cap;
            elseif ($action === 'deny') $deny[] = $cap;
        }
        sort($grant);
        sort($deny);
        return ['grant' => $grant, 'deny' => $deny];
    }

    /**
     * Remplace l'ensemble des overrides du user par ceux fournis.
     * Filtre les caps inconnues silencieusement.
     *
     * @param string[] $grant
     * @param string[] $deny
     */
    public function setForUser(string $userId, array $grant, array $deny): void
    {
        $this->ensureTable();
        $userId = trim($userId);
        if ($userId === '' || strlen($userId) > 64) {
            throw new InvalidArgumentException('Invalid user_id');
        }
        $allowed   = array_flip(Caps::all());
        $cleanGrant = [];
        $cleanDeny  = [];
        foreach ($grant as $c) {
            if (is_string($c) && isset($allowed[$c])) $cleanGrant[$c] = $c;
        }
        foreach ($deny as $c) {
            if (is_string($c) && isset($allowed[$c])) $cleanDeny[$c] = $c;
        }
        $now = date('Y-m-d H:i:s');
        $this->db->exec("DELETE FROM sales_user_capability_overrides WHERE user_id = '" . $this->db->escape($userId) . "'");
        foreach ($cleanGrant as $cap) {
            $this->db->exec("INSERT INTO sales_user_capability_overrides (user_id, capability, action, updated_at)
                VALUES ('" . $this->db->escape($userId) . "', '" . $this->db->escape($cap) . "', 'grant', '" . $now . "')");
        }
        foreach ($cleanDeny as $cap) {
            $this->db->exec("INSERT INTO sales_user_capability_overrides (user_id, capability, action, updated_at)
                VALUES ('" . $this->db->escape($userId) . "', '" . $this->db->escape($cap) . "', 'deny', '" . $now . "')");
        }
    }
}

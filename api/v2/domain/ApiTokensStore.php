<?php
/**
 * ApiTokensStore - jetons d'API personnels (Personal Access Tokens).
 *
 * Format public : `gvk_<32 base64url>` (≈ 192 bits d'entropie).
 * Stockage : SHA-256 hex (jamais en clair). Le token brut n'est retourné
 * qu'à la création.
 *
 * Schéma `sales_api_tokens` (préfixe sales_, portable D1) :
 *   id            INT AUTO_INCREMENT PRIMARY KEY
 *   crm_user_id   INT NOT NULL
 *   idp_user_id   CHAR(36) NOT NULL
 *   email         VARCHAR(190) NOT NULL
 *   label         VARCHAR(100) NOT NULL
 *   prefix        VARCHAR(16) NOT NULL  (les 8 premiers caracteres pour affichage)
 *   token_hash    CHAR(64) NOT NULL UNIQUE
 *   created_at    INT NOT NULL    (unix timestamp)
 *   last_used_at  INT NULL
 *   expires_at    INT NULL
 *   revoked_at    INT NULL
 */

require_once __DIR__ . '/../legacy/LegacyDb.php';

final class ApiTokensStore
{
    /** Hard cap on active (non-revoked, non-expired) tokens per user. */
    public const MAX_ACTIVE_PER_USER = 30;

    private LegacyDb $db;
    private bool $tableChecked = false;

    public function __construct(?LegacyDb $db = null)
    {
        $this->db = $db ?? LegacyDb::singleton();
    }

    /** Counts active tokens for a user (used to enforce the cap). */
    public function countActiveForUser(int $crmUserId): int
    {
        $this->ensureTable();
        $now = time();
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) AS n FROM sales_api_tokens
             WHERE crm_user_id = " . (int)$crmUserId . "
               AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > {$now})"
        );
        return (int)($row['n'] ?? 0);
    }

    private function ensureTable(): void
    {
        if ($this->tableChecked) return;
        $this->db->exec("CREATE TABLE IF NOT EXISTS sales_api_tokens (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            crm_user_id  INT NOT NULL,
            idp_user_id  CHAR(36) NOT NULL,
            email        VARCHAR(190) NOT NULL,
            label        VARCHAR(100) NOT NULL,
            prefix       VARCHAR(16) NOT NULL,
            token_hash   CHAR(64) NOT NULL,
            created_at   INT NOT NULL,
            last_used_at INT NULL,
            expires_at   INT NULL,
            revoked_at   INT NULL,
            UNIQUE KEY uq_hash (token_hash),
            KEY idx_user (crm_user_id),
            KEY idx_idp  (idp_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->tableChecked = true;
    }

    /**
     * Crée un token. Retourne le token brut (à afficher UNE seule fois) + meta.
     * @return array{id:int, token:string, prefix:string, label:string, created_at:int, expires_at:?int}
     */
    public function create(
        int $crmUserId,
        string $idpUserId,
        string $email,
        string $label,
        ?int $ttlDays = null
    ): array {
        $this->ensureTable();

        $label = trim($label);
        if ($label === '') {
            throw new InvalidArgumentException('Label is required');
        }
        if (mb_strlen($label) > 100) {
            $label = mb_substr($label, 0, 100);
        }

        $idpUserId = trim($idpUserId);
        if (!preg_match('#^[0-9a-fA-F-]{1,36}$#', $idpUserId)) {
            throw new InvalidArgumentException('Invalid idp_user_id');
        }

        $raw    = $this->generateRawToken();
        $hash   = hash('sha256', $raw);
        $prefix = substr($raw, 0, 12);
        $now    = time();
        $exp    = ($ttlDays !== null && $ttlDays > 0) ? $now + ($ttlDays * 86400) : null;

        $sql = sprintf(
            "INSERT INTO sales_api_tokens
                (crm_user_id, idp_user_id, email, label, prefix, token_hash, created_at, expires_at)
             VALUES (%d, '%s', '%s', '%s', '%s', '%s', %d, %s)",
            $crmUserId,
            $this->db->escape($idpUserId),
            $this->db->escape(mb_strtolower($email)),
            $this->db->escape($label),
            $this->db->escape($prefix),
            $this->db->escape($hash),
            $now,
            $exp === null ? 'NULL' : (string)$exp
        );
        $this->db->exec($sql);

        return [
            'id'         => $this->db->lastInsertId(),
            'token'      => $raw,
            'prefix'     => $prefix,
            'label'      => $label,
            'created_at' => $now,
            'expires_at' => $exp,
        ];
    }

    /**
     * Recherche un token actif (non revoque, non expire) par hash.
     * @return array{id:int, crm_user_id:int, idp_user_id:string, email:string, label:string, expires_at:?int}|null
     */
    public function findActiveByHash(string $hash): ?array
    {
        $this->ensureTable();
        $now = time();
        $row = $this->db->fetchOne(
            "SELECT id, crm_user_id, idp_user_id, email, label, expires_at
             FROM sales_api_tokens
             WHERE token_hash = '" . $this->db->escape($hash) . "'
               AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > {$now})
             LIMIT 1"
        );
        if ($row === null) return null;
        return [
            'id'          => (int)$row['id'],
            'crm_user_id' => (int)$row['crm_user_id'],
            'idp_user_id' => (string)$row['idp_user_id'],
            'email'       => (string)$row['email'],
            'label'       => (string)$row['label'],
            'expires_at'  => $row['expires_at'] !== null ? (int)$row['expires_at'] : null,
        ];
    }

    /** Met à jour `last_used_at` (best-effort, sans throw bloquant). */
    public function markUsed(int $tokenId): void
    {
        $this->ensureTable();
        try {
            $this->db->exec(
                "UPDATE sales_api_tokens SET last_used_at = " . time()
                . " WHERE id = " . (int)$tokenId
            );
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * Liste les tokens d'un utilisateur (sans le hash, sans le raw).
     * @return array<int, array{id:int, label:string, prefix:string, created_at:int, last_used_at:?int, expires_at:?int, revoked_at:?int, status:string}>
     */
    public function listForUser(int $crmUserId): array
    {
        $this->ensureTable();
        $now = time();
        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT id, label, prefix, created_at, last_used_at, expires_at, revoked_at
             FROM sales_api_tokens
             WHERE crm_user_id = " . (int)$crmUserId . "
             ORDER BY revoked_at IS NULL DESC, created_at DESC"
        ) as $r) {
            $rev = $r['revoked_at'] !== null ? (int)$r['revoked_at'] : null;
            $exp = $r['expires_at']  !== null ? (int)$r['expires_at']  : null;
            $status = 'active';
            if ($rev !== null)            $status = 'revoked';
            elseif ($exp !== null && $exp <= $now) $status = 'expired';

            $out[] = [
                'id'           => (int)$r['id'],
                'label'        => (string)$r['label'],
                'prefix'       => (string)$r['prefix'],
                'created_at'   => (int)$r['created_at'],
                'last_used_at' => $r['last_used_at'] !== null ? (int)$r['last_used_at'] : null,
                'expires_at'   => $exp,
                'revoked_at'   => $rev,
                'status'       => $status,
            ];
        }
        return $out;
    }

    /** Révoque un token (idempotent). Retourne true si modification effective. */
    public function revoke(int $crmUserId, int $tokenId): bool
    {
        $this->ensureTable();
        $this->db->exec(
            "UPDATE sales_api_tokens
             SET revoked_at = " . time() . "
             WHERE id = " . (int)$tokenId
            . " AND crm_user_id = " . (int)$crmUserId
            . " AND revoked_at IS NULL"
        );
        return $this->db->raw()->affected_rows > 0;
    }

    /** Génère un token brut au format `gvk_<32 base64url>`. */
    private function generateRawToken(): string
    {
        $bytes = random_bytes(24); // 24 bytes -> 32 chars en base64url sans padding
        $b64   = rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        return 'gvk_' . $b64;
    }
}

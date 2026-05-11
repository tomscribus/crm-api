<?php
/**
 * LegacyDb - wrapper minimaliste autour de mysqli.
 *
 * → Permet aux stores `legacy/*` d'éviter `global $db`.
 * → Sera supprimé en phase 2 (migration vers D1 + driver natif Workers).
 *
 * Usage :
 *   $db = LegacyDb::singleton();
 *   $row = $db->fetchOne("SELECT id, name FROM iso_x WHERE id = 1");
 *   foreach ($db->fetchAll("SELECT ...") as $r) { ... }
 *   $db->exec("UPDATE ...");
 *   $id = $db->lastInsertId();
 *
 * NB : pas de prepared statements - le code legacy s'appuie déjà sur
 *      `escape()` partout. On documente, on ne refactore pas.
 */

final class LegacyDb
{
    private static ?LegacyDb $instance = null;

    /** @var mysqli */
    private $mysqli;

    public function __construct(mysqli $mysqli)
    {
        $this->mysqli = $mysqli;
    }

    public static function singleton(): self
    {
        if (self::$instance === null) {
            global $db;
            if (!($db instanceof mysqli)) {
                throw new RuntimeException('LegacyDb: mysqli `$db` not initialised by isobl bootstrap');
            }
            self::$instance = new self($db);
        }
        return self::$instance;
    }

    public function raw(): mysqli
    {
        return $this->mysqli;
    }

    public function escape(string $v): string
    {
        return mysqli_real_escape_string($this->mysqli, $v);
    }

    /** Échappe une chaîne pour usage dans `LIKE 'xxx%'`. */
    public function escapeLike(string $v): string
    {
        return str_replace(['%', '_'], ['\\%', '\\_'], $this->escape($v));
    }

    /**
     * Validates and returns a SQL identifier (table or column name).
     * Throws on anything that doesn't match `[A-Za-z_][A-Za-z0-9_]{0,63}` so we
     * can interpolate the result safely into raw SQL (no `mysqli_real_escape`
     * for identifiers — there is no escape sequence).
     */
    public function escapeIdentifier(string $id): string
    {
        if (!preg_match('#^[A-Za-z_][A-Za-z0-9_]{0,63}$#', $id)) {
            throw new InvalidArgumentException('Invalid SQL identifier: ' . substr($id, 0, 32));
        }
        return $id;
    }

    /** @return array<string, mixed>|null */
    public function fetchOne(string $sql): ?array
    {
        $res = mysqli_query($this->mysqli, $sql);
        if (!$res) {
            throw new RuntimeException('LegacyDb fetchOne error: ' . mysqli_error($this->mysqli));
        }
        $row = mysqli_fetch_assoc($res);
        return $row !== null ? $row : null;
    }

    /** @return iterable<int, array<string, mixed>> */
    public function fetchAll(string $sql): iterable
    {
        $res = mysqli_query($this->mysqli, $sql);
        if (!$res) {
            throw new RuntimeException('LegacyDb fetchAll error: ' . mysqli_error($this->mysqli));
        }
        $rows = [];
        while ($r = mysqli_fetch_assoc($res)) $rows[] = $r;
        return $rows;
    }

    public function exec(string $sql): bool
    {
        if (!mysqli_query($this->mysqli, $sql)) {
            throw new RuntimeException('LegacyDb exec error: ' . mysqli_error($this->mysqli));
        }
        return true;
    }

    public function lastInsertId(): int
    {
        return (int) mysqli_insert_id($this->mysqli);
    }
}

<?php
/**
 * Cache - dual-backend (APCu when available, file fallback).
 *
 * - `Cache::remember($key, $ttl, fn() => ...)` is the primary entry point.
 * - Tag-based invalidation: `Cache::tag('reporting')->bust()` invalidates
 *   every entry tagged with `reporting`.
 *
 * Backed by:
 *   - APCu for in-process O(1) reads (typical: ~5 µs).
 *   - File store under `/tmp/api-cache/` as a fallback (typical: ~50 µs).
 *
 * Tag invalidation is portable D1 via the `sales_cache_invalidation_log`
 * table (single row per tag with `last_busted_at INT`). Readers compare
 * the entry timestamp to the tag's invalidation timestamp.
 */

require_once __DIR__ . '/legacy/LegacyDb.php';

final class Cache
{
    private const FILE_DIR = '/tmp/api-cache';
    private const APCU_PREFIX = 'gvk2:';

    private static bool $apcu;
    private static bool $tableChecked = false;
    /** @var array<string, int> */
    private static array $tagCache = [];
    private static int $tagCacheLoadedAt = 0;
    private const TAG_CACHE_TTL = 3;

    public static function remember(string $key, int $ttl, callable $compute, array $tags = []): mixed
    {
        $hit = self::get($key, $tags);
        if ($hit !== null) return $hit['value'];

        $value = $compute();
        self::set($key, $value, $ttl, $tags);
        return $value;
    }

    /**
     * @return array{value:mixed, stored_at:int}|null
     */
    public static function get(string $key, array $tags = []): ?array
    {
        $entry = self::backendGet($key);
        if ($entry === null) return null;
        if (!is_array($entry) || !isset($entry['value'], $entry['stored_at'])) return null;

        if ($tags !== []) {
            $bustedAt = self::tagBustTimestamp($tags);
            if ($bustedAt > 0 && $entry['stored_at'] <= $bustedAt) {
                return null;
            }
        }
        return $entry;
    }

    public static function set(string $key, mixed $value, int $ttl, array $tags = []): void
    {
        $entry = ['value' => $value, 'stored_at' => time(), 'tags' => $tags];
        self::backendSet($key, $entry, $ttl);
    }

    public static function tag(string $tag): self
    {
        $self = new self();
        $self->bustingTag = $tag;
        return $self;
    }

    private string $bustingTag = '';

    public function bust(): void
    {
        if ($this->bustingTag === '') return;
        try {
            self::ensureTable();
            $db = LegacyDb::singleton();
            $tag = $db->escape($this->bustingTag);
            $now = time();
            $db->exec(
                "INSERT INTO sales_cache_invalidation_log (tag, last_busted_at)
                 VALUES ('{$tag}', {$now})
                 ON DUPLICATE KEY UPDATE last_busted_at = {$now}"
            );
            self::$tagCache[$this->bustingTag] = $now;
        } catch (\Throwable $e) {
            // Best-effort.
        }
    }

    private static function tagBustTimestamp(array $tags): int
    {
        $now = time();
        if ($now - self::$tagCacheLoadedAt > self::TAG_CACHE_TTL) {
            self::reloadTagCache();
            self::$tagCacheLoadedAt = $now;
        }
        $max = 0;
        foreach ($tags as $tag) {
            $ts = self::$tagCache[$tag] ?? 0;
            if ($ts > $max) $max = $ts;
        }
        return $max;
    }

    private static function reloadTagCache(): void
    {
        try {
            self::ensureTable();
            $rows = LegacyDb::singleton()->fetchAll(
                "SELECT tag, last_busted_at FROM sales_cache_invalidation_log"
            );
            $out = [];
            foreach ($rows as $r) {
                $out[(string) $r['tag']] = (int) $r['last_busted_at'];
            }
            self::$tagCache = $out;
        } catch (\Throwable $e) {
            self::$tagCache = [];
        }
    }

    private static function ensureTable(): void
    {
        if (self::$tableChecked) return;
        $db = LegacyDb::singleton();
        $db->exec("CREATE TABLE IF NOT EXISTS sales_cache_invalidation_log (
            tag             VARCHAR(64) NOT NULL PRIMARY KEY,
            last_busted_at  INT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii");
        self::$tableChecked = true;
    }

    private static function apcuAvailable(): bool
    {
        return self::$apcu ??= (function_exists('apcu_enabled') && apcu_enabled());
    }

    private static function backendGet(string $key): mixed
    {
        if (self::apcuAvailable()) {
            $hit = false;
            $v = apcu_fetch(self::APCU_PREFIX . $key, $hit);
            return $hit ? $v : null;
        }
        $path = self::filePath($key);
        if (!is_file($path)) return null;
        $raw = @file_get_contents($path);
        if ($raw === false) return null;
        $entry = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($entry)) return null;
        if (isset($entry['expires_at']) && $entry['expires_at'] > 0 && $entry['expires_at'] < time()) {
            @unlink($path);
            return null;
        }
        return $entry;
    }

    private static function backendSet(string $key, array $entry, int $ttl): void
    {
        if (self::apcuAvailable()) {
            apcu_store(self::APCU_PREFIX . $key, $entry, max(1, $ttl));
            return;
        }
        if (!is_dir(self::FILE_DIR)) {
            @mkdir(self::FILE_DIR, 0700, true);
        }
        $entry['expires_at'] = $ttl > 0 ? time() + $ttl : 0;
        @file_put_contents(self::filePath($key), serialize($entry), LOCK_EX);
    }

    private static function filePath(string $key): string
    {
        return self::FILE_DIR . '/' . sha1($key) . '.cache';
    }
}

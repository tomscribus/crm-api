<?php
/**
 * Config - chargeur léger de `config.local.php`.
 *
 * `config.local.php` (NON committé) doit retourner un tableau associatif.
 * Cf. `config.local.example.php` pour le template.
 */

final class Config
{
    /** @var array<string, mixed>|null */
    private static ?array $values = null;

    public static function load(): void
    {
        if (self::$values !== null) return;
        $path = __DIR__ . '/config.local.php';
        if (is_file($path)) {
            $loaded = require $path;
            self::$values = is_array($loaded) ? $loaded : [];
        } else {
            self::$values = [];
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::load();
        $v = self::$values[$key] ?? $default;
        return is_string($v) ? $v : $default;
    }

    public static function require(string $key): string
    {
        $v = self::get($key);
        if ($v === null || $v === '') {
            throw new RuntimeException("Config: missing `{$key}` in config.local.php");
        }
        return $v;
    }

    /**
     * Lit une valeur en tant que liste de strings.
     * Accepte tableau natif ou CSV.
     *
     * @return string[]
     */
    public static function getList(string $key): array
    {
        self::load();
        $v = self::$values[$key] ?? null;
        if (is_array($v)) {
            return array_values(array_filter(array_map('strval', $v), 'strlen'));
        }
        if (is_string($v) && $v !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $v)), 'strlen'));
        }
        return [];
    }
}

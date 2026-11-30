<?php
/**
 * Réglages stockés en base (table settings), avec cache par requête.
 */

declare(strict_types=1);

final class Settings
{
    private static ?array $cache = null;

    private static function load(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Database::fetchAll('SELECT setting_key, setting_value FROM settings') as $row) {
                self::$cache[$row['setting_key']] = $row['setting_value'];
            }
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::load()[$key] ?? $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        $value = self::get($key);
        return $value === null || $value === '' ? $default : (int) $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        return $value === null ? $default : $value === '1';
    }

    public static function set(string $key, ?string $value, ?int $accountId = null): void
    {
        Database::query(
            'INSERT INTO settings (setting_key, setting_value, updated_at, updated_by)
             VALUES (?, ?, ?, ?)
             ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value,
                                                     updated_at = EXCLUDED.updated_at,
                                                     updated_by = EXCLUDED.updated_by',
            [$key, $value, now(), $accountId]
        );
        self::load();
        self::$cache[$key] = $value;
    }
}

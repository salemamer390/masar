<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Owner-controlled platform switches stored as simple key/value pairs.
 * Reads are cached for the request; writes clear the cache.
 */
class PlatformSetting extends Model
{
    protected $fillable = ['key', 'value'];

    private static ?array $values = null;

    public static function allValues(): array
    {
        if (self::$values !== null) {
            return self::$values;
        }

        try {
            if (! Schema::hasTable('platform_settings')) {
                return self::$values = [];
            }

            return self::$values = static::query()->pluck('value', 'key')->all();
        } catch (Throwable) {
            // A missing table must never break login or the marketing pages.
            return self::$values = [];
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = self::allValues()[$key] ?? null;

        return $value === null ? $default : $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);

        if ($value === null) {
            return $default;
        }

        return in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
    }

    public static function put(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        self::$values = null;
    }
}

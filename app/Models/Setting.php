<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'group'];

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = Cache::rememberForever('settings.all', fn () => static::query()->pluck('value', 'key')->all());

        return array_key_exists($key, $all) && $all[$key] !== null && $all[$key] !== '' ? $all[$key] : $default;
    }

    public static function put(string $key, mixed $value, string $group = 'general'): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => is_bool($value) ? ($value ? '1' : '0') : $value, 'group' => $group]);
        Cache::forget('settings.all');
        Cache::forget('settings.public');
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = static::get($key);

        return $v === null ? $default : in_array((string) $v, ['1', 'true', 'on', 'yes'], true);
    }

    /** Safe subset for public views and API responses. */
    public static function publicSettings(): array
    {
        return Cache::rememberForever('settings.public', function () {
            $defaults = config('yazd.public_defaults', []);
            $stored = static::query()->pluck('value', 'key')->all();
            $out = [];
            foreach (array_keys($defaults) as $key) {
                $out[$key] = $stored[$key] ?? $defaults[$key];
            }

            return $out;
        });
    }
}

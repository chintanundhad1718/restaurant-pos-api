<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    /**
     * Stored value of one settings group, merged over the defaults so new keys always exist.
     *
     * @return array<string, mixed>
     */
    public static function group(string $key): array
    {
        $saved = static::where('key', $key)->value('value');
        $saved = is_string($saved) ? json_decode($saved, true) : $saved;

        return array_merge(config("pos.settings_defaults.{$key}", []), $saved ?? []);
    }

    /** @param  array<string, mixed>  $value */
    public static function put(string $key, array $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}

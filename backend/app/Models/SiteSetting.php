<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A site-wide switch set on Administration › Settings (decisions.md 2026-12-30), by key. */
class SiteSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::query()->where('key', $key)->value('value') ?? $default;
    }

    public static function put(string $key, ?string $value, ?User $by): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by?->id]);
    }
}

<?php

namespace App\Http\Resources\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * Values computed in bulk for many rows before they are rendered (parent uids, gap counts, …),
 * so a resource does not run its own query per row. Kept outside the model's attributes and
 * relations on purpose: nothing extra is serialised, and responses stay exactly the same.
 * A resource asks with a fallback, so rows that were not preloaded still work.
 */
final class Preloaded
{
    /** @var WeakMap<Model, array<string, mixed>>|null */
    private static ?WeakMap $values = null;

    /**
     * @param  array<string, mixed>  $values
     */
    public static function put(Model $model, array $values): void
    {
        self::$values ??= new WeakMap;
        self::$values[$model] = [...(self::$values[$model] ?? []), ...$values];
    }

    public static function get(Model $model, string $key, Closure $fallback): mixed
    {
        $values = self::$values[$model] ?? null;

        return $values !== null && array_key_exists($key, $values) ? $values[$key] : $fallback();
    }
}

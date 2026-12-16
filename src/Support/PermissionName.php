<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** @internal */
final class PermissionName
{
    /**
     * The unique name index finds at most one candidate under its collation.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel|null
     */
    public static function find(Builder $query, string $name): ?Model
    {
        $permission = $query->where('name', $name)->first();

        return $permission?->getRawOriginal('name') === $name ? $permission : null;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel
     */
    public static function findOrFail(Builder $query, string $name): Model
    {
        return self::find($query, $name) ?? throw (new ModelNotFoundException)->setModel($query->getModel()::class);
    }
}

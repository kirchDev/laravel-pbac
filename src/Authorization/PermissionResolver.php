<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\Resettable;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Support\DatabaseTransactions;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Support\PermissionName;
use WeakMap;

/**
 * Request-scoped lookup for {@see Permission} models by name.
 *
 * Hot path: when `pbac.gate.manage_existing_permissions_only=true` is set, every
 * `$user->can(...)` for a native Laravel gate would otherwise hit the database for
 * a permission row that does not exist. This cache keeps both positive and
 * negative results in memory for the duration of the request.
 */
final class PermissionResolver implements Resettable
{
    /**
     * @var WeakMap<ConnectionInterface, array<string, Model|null>>
     */
    private WeakMap $resolved;

    public function __construct()
    {
        $this->resolved = new WeakMap;
    }

    public function resolve(string $ability): ?Model
    {
        /** @var class-string<Model> $permissionModel */
        $permissionModel = config('pbac.models.permission');
        $model = new $permissionModel;
        PbacConnection::assertMatches($model);
        $query = $model->newQuery();
        $connection = $query->getConnection();
        $cacheable = ! DatabaseTransactions::active();
        if ($cacheable && array_key_exists($ability, $this->resolved[$connection] ?? [])) {
            return $this->resolved[$connection][$ability];
        }

        $permission = PermissionName::find($query->useWritePdo(), $ability);

        if ($cacheable) {
            $this->resolved[$connection] ??= [];
            $this->resolved[$connection][$ability] = $permission;
        }

        return $permission;
    }

    public function forget(string $ability): void
    {
        foreach ($this->resolved as $connection => $entries) {
            unset($entries[$ability]);
            $this->resolved[$connection] = $entries;
        }
    }

    public static function invalidateAfterWrite(Model $permission): void
    {
        foreach ([self::class, DecisionCache::class] as $cache) {
            if (app()->resolved($cache)) {
                app($cache)->reset();
            }
        }
        // A hard delete also removes this permission's stored policy links.
        if (! $permission->exists && app()->resolved(PolicyStore::class)) {
            app(PolicyStore::class)->reset();
        }
    }

    public function flush(): void
    {
        $this->resolved = new WeakMap;
    }

    public function reset(): void
    {
        $this->flush();
    }
}

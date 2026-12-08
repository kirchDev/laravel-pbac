<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PermissionConditions;
use KirchDev\Pbac\Support\ModelIdentifier;

/**
 * @template TPermissionModel of Permission = Permission
 * @template TRolePermissionModel of RolePermission = RolePermission
 */
class Role extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'context_type',
    ];

    protected static function booted(): void
    {
        static::saved(fn (): null => self::flushPbacDecisionCache());
        static::deleted(fn (): null => self::flushPbacDecisionCache());
    }

    /** @param Builder<static> $query */
    protected function performUpdate(Builder $query): bool
    {
        if (! $this->isDirty('context_type')) {
            return parent::performUpdate($query);
        }

        $connection = $this->getConnection();

        return $connection->transaction(function () use ($query, $connection): bool {
            if ($connection instanceof SQLiteConnection) {
                // Reserve the SQLite writer before reading any assignments.
                (clone $query)->toBase()->whereRaw('0 = 1')->update(['context_type' => null]);
            }
            $current = $this->setKeysForSaveQuery(clone $query)->lockForUpdate()->firstOrFail(['context_type']);
            $roleKey = config('pbac.column_names.role_pivot_key') ?: 'role_id';
            if ($current->getRawOriginal('context_type') !== $this->getAttribute('context_type') && $connection
                ->table(config('pbac.table_names.model_has_roles', 'model_has_roles'))
                ->where($roleKey, $this->getKeyForSaveQuery())->orWhere('only_for_role_id', $this->getKeyForSaveQuery())
                ->lockForUpdate()->first([$roleKey]) !== null) {
                throw new InvalidArgumentException('Remove the role’s assignments and membership restrictions before changing its context type.');
            }

            return parent::performUpdate($query);
        });
    }

    public function getTable(): string
    {
        return config('pbac.table_names.roles', 'roles');
    }

    /**
     * @return BelongsToMany<TPermissionModel, $this, TRolePermissionModel, 'pivot'>
     */
    public function permissions(): BelongsToMany
    {
        /** @var class-string<TPermissionModel> $permissionModel */
        $permissionModel = config('pbac.models.permission', Permission::class);
        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');
        /** @var class-string<TRolePermissionModel> $rolePermissionModel */
        $rolePermissionModel = config('pbac.models.role_permission', RolePermission::class);

        return ModelIdentifier::relationParent($this)->belongsToMany($permissionModel, $table, $rolePivot, $permissionPivot)
            ->using($rolePermissionModel)
            ->withPivot(['target_type', $targetMorphKey, 'condition']);
    }

    public static function findOrCreate(string $name, ?string $contextType = null): static
    {
        return static::query()->firstOrCreate(['name' => $name, 'context_type' => self::contextMorphType($contextType)]);
    }

    public static function findByName(string $name, ?string $contextType = null): static
    {
        return static::query()->where('name', $name)->where('context_type', self::contextMorphType($contextType))->firstOrFail();
    }

    public function setContextTypeAttribute(?string $value): void
    {
        $this->attributes['context_type'] = self::contextMorphType($value);
    }

    private static function contextMorphType(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }

        $class = Relation::getMorphedModel($type) ?? $type;
        if (! is_subclass_of($class, Model::class)) {
            throw new InvalidArgumentException("Invalid role context model [{$type}].");
        }

        return (new $class)->getMorphClass();
    }

    public function givePermissionTo(Permission|string $permission, ?Model $target = null, ?string $when = null): static
    {
        $this->assertPersisted();
        PermissionConditions::assertRegistered($when);
        $identifier = $target === null ? null : ModelIdentifier::fromModel($target);
        $permission = $this->resolvePermission($permission);
        $relation = $this->permissions();
        $relation->newPivot()->forceFill([
            $relation->getForeignPivotKeyName() => $relation->getParent()->getAttribute($relation->getParentKeyName()),
            $relation->getRelatedPivotKeyName() => $permission->getAttribute($relation->getRelatedKeyName()),
            'target_type' => $identifier?->type,
            config('pbac.column_names.target_morph_key', 'target_id') => $identifier?->id,
            'condition' => $when,
        ])->save();
        $this->resetPbacDecisionCache();
        $relation->touchIfTouching();

        return $this;
    }

    public function revokePermissionTo(Permission|string $permission, ?Model $target = null): static
    {
        $permission = $this->resolvePermission($permission);
        $target = $target ? ModelIdentifier::fromModel($target) : null;

        $this->assertPersisted();

        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');

        DB::table($table)
            ->where($rolePivot, $this->getKeyForSaveQuery())
            ->where($permissionPivot, ModelIdentifier::persistedKey($permission))
            ->where('target_type', $target?->type)
            ->where($targetMorphKey, $target?->id)
            ->delete();

        $this->resetPbacDecisionCache();

        return $this;
    }

    public function hasPermissionTo(Permission|string $permission, ?Model $target = null): bool
    {
        $permission = $this->resolvePermission($permission);
        $target = $target ? ModelIdentifier::fromModel($target) : null;

        $this->assertPersisted();

        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');

        return DB::table($table)
            ->where($rolePivot, $this->getKeyForSaveQuery())
            ->where($permissionPivot, ModelIdentifier::persistedKey($permission))
            ->where('target_type', $target?->type)
            ->where($targetMorphKey, $target?->id)
            ->exists();
    }

    private function resolvePermission(Permission|string $permission): Permission
    {
        if ($permission instanceof Permission) {
            return ModelIdentifier::relationParent($permission);
        }

        $permissionModel = config('pbac.models.permission', Permission::class);

        return $permissionModel::findOrCreate($permission);
    }

    private function assertPersisted(): void
    {
        if ($this->getKeyForSaveQuery() === null) {
            throw new InvalidArgumentException('A role must be persisted before permissions can be granted.');
        }
    }

    private function resetPbacDecisionCache(): void
    {
        self::flushPbacDecisionCache();
    }

    private static function flushPbacDecisionCache(): null
    {
        app(DecisionCache::class)->reset();

        return null;
    }
}

<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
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

        return $this->belongsToMany($permissionModel, $table, $rolePivot, $permissionPivot)
            ->using($rolePermissionModel)
            ->withPivot(['target_type', $targetMorphKey]);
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

    public function givePermissionTo(Permission|string $permission, ?Model $target = null): static
    {
        $permission = $this->resolvePermission($permission);
        $target = $target ? ModelIdentifier::fromModel($target) : null;

        $this->assertPersisted();

        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');

        DB::table($table)->updateOrInsert([
            $rolePivot => $this->getKey(),
            $permissionPivot => $permission->getKey(),
            'target_type' => $target?->type,
            $targetMorphKey => $target?->id,
        ]);

        $this->resetPbacDecisionCache();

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
            ->where($rolePivot, $this->getKey())
            ->where($permissionPivot, $permission->getKey())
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
            ->where($rolePivot, $this->getKey())
            ->where($permissionPivot, $permission->getKey())
            ->where('target_type', $target?->type)
            ->where($targetMorphKey, $target?->id)
            ->exists();
    }

    private function resolvePermission(Permission|string $permission): Permission
    {
        if ($permission instanceof Permission) {
            return $permission;
        }

        $permissionModel = config('pbac.models.permission', Permission::class);

        return $permissionModel::findOrCreate($permission);
    }

    private function assertPersisted(): void
    {
        if ($this->getKey() === null) {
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

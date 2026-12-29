<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\UniqueConstraintViolationException;
use KirchDev\Pbac\Authorization\PermissionResolver;
use KirchDev\Pbac\Relations\RolePermissionRelation;
use KirchDev\Pbac\Support\EnumName;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Support\PermissionName;
use UnitEnum;

/**
 * @template TRoleModel of Role = Role
 * @template TRolePermissionModel of RolePermission = RolePermission
 */
class Permission extends Model
{
    use UsesPbacConnection;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
    ];

    protected function fireModelEvent($event, $halt = true)
    {
        // Eloquent reaches these completed writes even when the dispatcher is muted.
        if (in_array($event, ['created', 'updated', 'deleted'], true)) {
            PermissionResolver::invalidateAfterWrite($this);
        }

        return parent::fireModelEvent($event, $halt);
    }

    public function getTable(): string
    {
        return config('pbac.table_names.permissions', 'permissions');
    }

    /**
     * @return BelongsToMany<TRoleModel, $this, TRolePermissionModel, 'pivot'>
     */
    public function roles(): BelongsToMany
    {
        PbacConnection::assertMatches($this);

        /** @var class-string<TRoleModel> $roleModel */
        $roleModel = config('pbac.models.role', Role::class);
        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');
        /** @var class-string<TRolePermissionModel> $rolePermissionModel */
        $rolePermissionModel = config('pbac.models.role_permission', RolePermission::class);

        $role = $this->newRelatedInstance($roleModel);
        PbacConnection::assertMatches($role);
        PbacConnection::assertMatches(new $rolePermissionModel);
        $relation = new RolePermissionRelation(
            $role->newQuery(), ModelIdentifier::relationParent($this), $table,
            $permissionPivot, $rolePivot, $this->getKeyName(), $role->getKeyName(), __FUNCTION__,
        );

        return $relation
            ->using($rolePermissionModel)
            ->withPivot(['target_type', $targetMorphKey, 'condition']);
    }

    public static function findOrCreate(UnitEnum|string $name): static
    {
        $name = EnumName::from($name);
        $query = static::query();
        $permission = PermissionName::find(clone $query, $name);
        if ($permission !== null) {
            return $permission;
        }

        try {
            return $query->withSavepointIfNeeded(fn () => $query->create(['name' => $name]));
        } catch (UniqueConstraintViolationException $exception) {
            return PermissionName::find($query->useWritePdo(), $name) ?? throw $exception;
        }
    }

    public static function findByName(UnitEnum|string $name): static
    {
        return PermissionName::findOrFail(static::query(), EnumName::from($name));
    }
}

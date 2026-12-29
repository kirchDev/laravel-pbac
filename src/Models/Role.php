<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PermissionConditions;
use KirchDev\Pbac\Relations\RolePermissionRelation;
use KirchDev\Pbac\Support\EnumName;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\MorphKey;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Support\PermissionName;
use UnitEnum;

/**
 * @template TPermissionModel of Permission = Permission
 * @template TRolePermissionModel of RolePermission = RolePermission
 */
class Role extends Model
{
    use UsesPbacConnection;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'context_type',
        'context_id',
    ];

    protected static function booted(): void
    {
        static::saved(fn (): null => self::flushPbacDecisionCache());
    }

    protected function fireModelEvent($event, $halt = true)
    {
        if ($event === 'deleted') {
            self::flushPbacDecisionCache();
        }

        return parent::fireModelEvent($event, $halt);
    }

    /** @return array<string, mixed> */
    protected function getAttributesForInsert(): array
    {
        $attributes = parent::getAttributesForInsert();
        if (isset($attributes['context_type']) !== isset($attributes['context_id'])) {
            throw new InvalidArgumentException('A role requires both a context type and ID, or neither.');
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    protected function getDirtyForUpdate(): array
    {
        $dirty = parent::getDirtyForUpdate();
        foreach (['context_type', 'context_id'] as $column) {
            if (! array_key_exists($column, $dirty)) {
                continue;
            }
            // A partial select may omit the original scope even when the caller supplied the same value.
            if (array_key_exists($column, $this->getRawOriginal())
                || $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->useWritePdo()->value($column) !== $dirty[$column]) {
                throw new InvalidArgumentException('A role’s context type and ID cannot be changed after creation.');
            }
            unset($dirty[$column]);
        }

        return $dirty;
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
        PbacConnection::assertMatches($this);

        /** @var class-string<TPermissionModel> $permissionModel */
        $permissionModel = config('pbac.models.permission', Permission::class);
        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');
        /** @var class-string<TRolePermissionModel> $rolePermissionModel */
        $rolePermissionModel = config('pbac.models.role_permission', RolePermission::class);

        $permission = $this->newRelatedInstance($permissionModel);
        PbacConnection::assertMatches($permission);
        PbacConnection::assertMatches(new $rolePermissionModel);
        $relation = new RolePermissionRelation(
            $permission->newQuery(), ModelIdentifier::relationParent($this), $table,
            $rolePivot, $permissionPivot, $this->getKeyName(), $permission->getKeyName(), __FUNCTION__,
        );

        return $relation
            ->using($rolePermissionModel)
            ->withPivot(['target_type', $targetMorphKey, 'condition']);
    }

    public static function findOrCreate(UnitEnum|string $name, Model|string|null $context = null): static
    {
        return static::query()->firstOrCreate(['name' => EnumName::from($name), ...self::contextAttributes($context)]);
    }

    public static function findByName(UnitEnum|string $name, Model|string|null $context = null): static
    {
        return static::query()->where('name', EnumName::from($name))->where(self::contextAttributes($context))->firstOrFail();
    }

    /** @return array{context_type: ?string, context_id: ?string} */
    private static function contextAttributes(Model|string|null $context): array
    {
        if (is_string($context) || ($context !== null && ! $context->exists)) {
            throw new InvalidArgumentException('Pass a persisted context model when resolving a scoped role.');
        }
        $identity = $context === null ? null : ModelIdentifier::fromModel($context);

        return ['context_type' => $identity?->type, 'context_id' => $identity === null ? null : (string) $identity->id];
    }

    public function setContextTypeAttribute(?string $value): void
    {
        $this->attributes['context_type'] = self::contextMorphType($value);
    }

    public function setContextIdAttribute(int|string|null $value): void
    {
        $this->attributes['context_id'] = $value === null ? null : (string) $value;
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

    public function givePermissionTo(Permission|UnitEnum|string $permission, ?Model $target = null, ?string $when = null): static
    {
        $this->assertPersisted();
        PbacConnection::assertModelArguments($permission);
        PermissionConditions::assertRegistered($when);
        $identifier = $target === null ? null : ModelIdentifier::fromModel($target);
        if ($identifier !== null) {
            MorphKey::assertTarget($identifier->id, $this->getConnection());
        }
        $relation = $this->permissions();
        /** @var class-string<Permission> $permissionModel */
        $permissionModel = config('pbac.models.permission', Permission::class);
        $permission = $permission instanceof Permission
            ? ModelIdentifier::relationParent($permission)
            : $permissionModel::findOrCreate(EnumName::from($permission));
        $relation->attach($permission, [
            'target_type' => $identifier?->type,
            config('pbac.column_names.target_morph_key', 'target_id') => $identifier?->id,
            'condition' => $when,
        ]);

        return $this;
    }

    public function revokePermissionTo(Permission|UnitEnum|string $permission, ?Model $target = null): static
    {
        PbacConnection::assertModelArguments([$this, $permission]);
        PbacConnection::assertStorageMatches();
        $this->assertPersisted();

        $target = $target ? ModelIdentifier::fromModel($target) : null;
        if ($target !== null) {
            MorphKey::assertTarget($target->id, PbacConnection::get());
        }
        $permission = $this->resolvePermission($permission);

        if ($permission === null) {
            return $this;
        }

        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');

        PbacConnection::get()->table($table)
            ->where($rolePivot, $this->getKeyForSaveQuery())
            ->where($permissionPivot, ModelIdentifier::persistedKey($permission))
            ->where('target_type', $target?->type)
            ->where($targetMorphKey, $target?->id)
            ->delete();

        $this->resetPbacDecisionCache();

        return $this;
    }

    public function hasPermissionTo(Permission|UnitEnum|string $permission, ?Model $target = null): bool
    {
        if (! PbacConnection::matches($this)
            || ($permission instanceof Model && ! PbacConnection::matches($permission))
            || ! PbacConnection::storageMatches()) {
            return false;
        }
        $target = $target ? ModelIdentifier::fromModel($target) : null;

        $this->assertPersisted();
        if ($target !== null && ! MorphKey::fitsTarget($target->id, PbacConnection::get())) {
            return false;
        }
        $permission = $this->resolvePermission($permission);

        if ($permission === null) {
            return false;
        }

        $table = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permissionPivot = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $targetMorphKey = config('pbac.column_names.target_morph_key', 'target_id');

        return PbacConnection::get()->table($table)
            ->useWritePdo()
            ->where($rolePivot, $this->getKeyForSaveQuery())
            ->where($permissionPivot, ModelIdentifier::persistedKey($permission))
            ->where('target_type', $target?->type)
            ->where($targetMorphKey, $target?->id)
            ->exists();
    }

    private function resolvePermission(Permission|UnitEnum|string $permission): ?Permission
    {
        if ($permission instanceof Permission) {
            return ModelIdentifier::relationParent($permission);
        }

        /** @var class-string<Permission> $permissionModel */
        $permissionModel = config('pbac.models.permission', Permission::class);

        return PermissionName::find($permissionModel::query()->useWritePdo(), EnumName::from($permission));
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

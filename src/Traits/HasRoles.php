<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Queries\RolePermissionQuery;
use KirchDev\Pbac\Support\ModelIdentifier;

/**
 * @template TRoleModel of Role = Role
 * @template TRoleAssignmentModel of RoleAssignment = RoleAssignment
 */
trait HasRoles
{
    /**
     * @return MorphToMany<TRoleModel, $this, TRoleAssignmentModel, 'pivot'>
     */
    public function roles(): MorphToMany
    {
        /** @var class-string<Role> $roleModel */
        $roleModel = config('pbac.models.role', Role::class);
        $table = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $modelMorphKey = config('pbac.column_names.model_morph_key', 'model_id');
        /** @var class-string<RoleAssignment> $roleAssignmentModel */
        $roleAssignmentModel = config('pbac.models.role_assignment', RoleAssignment::class);

        return $this->morphToMany($roleModel, 'model', $table, $modelMorphKey, $rolePivot)
            ->using($roleAssignmentModel)->withPivot('context_type', 'context_id');
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return app(RolePermissionQuery::class)->untargetedPermissionNamesFor($this);
    }

    public function assignRole(Role|string|int $role, bool $global = false, ?Model $context = null): static
    {
        return $this->assignRoles($role, global: $global, context: $context);
    }

    public function assignRoles(Model|string|int|bool|null ...$roles): static
    {
        [$roles, $context] = $this->assignmentArguments($roles);
        $this->rolesIn($context)->syncWithoutDetachingOrFail($this->resolveRoleKeys($roles, $context));
        $this->resetPbacDecisionCache();

        return $this;
    }

    public function removeRole(Role|string|int $role, bool $global = false, ?Model $context = null): static
    {
        return $this->removeRoles($role, global: $global, context: $context);
    }

    public function removeRoles(Model|string|int|bool|null ...$roles): static
    {
        [$roles, $context] = $this->assignmentArguments($roles);
        $this->rolesIn($context)->detachOrFail($this->resolveRoleKeys($roles, $context));
        $this->resetPbacDecisionCache();

        return $this;
    }

    /** @param iterable<Role|string|int> $roles */
    public function syncRoles(iterable $roles, bool $global = false, ?Model $context = null): static
    {
        $scope = $this->assignmentContext($global, $context);
        $this->rolesIn($scope)->syncOrFail($this->resolveRoleKeys($roles, $scope));
        $this->resetPbacDecisionCache();

        return $this;
    }

    public function hasRole(Role|string|int $role, bool $global = false, ?Model $context = null): bool
    {
        try {
            $scope = $this->assignmentContext($global, $context);
            $keys = $this->resolveRoleKeys([$role], $scope);
        } catch (InvalidArgumentException|ModelNotFoundException) {
            return false;
        }

        return $this->rolesIn($scope)->whereKey($keys)->exists();
    }

    /**
     * @param  array<int|string,Model|string|int|bool|null>  $roles
     * @return array{list<Role|string|int>, ?ModelIdentifier}
     */
    private function assignmentArguments(array $roles): array
    {
        $context = $roles['context'] ?? null;
        $global = $roles['global'] ?? false;
        unset($roles['global'], $roles['context']);
        if (! is_bool($global) || ($context !== null && ! $context instanceof Model)) {
            throw new InvalidArgumentException('Expected a boolean global flag and a model context.');
        }
        foreach ($roles as $role) {
            if (! $role instanceof Role && ! is_string($role) && ! is_int($role)) {
                throw new InvalidArgumentException('Expected a role, role name or role key.');
            }
        }

        /** @var list<Role|string|int> $list */
        $list = array_values($roles);

        return [$list, $this->assignmentContext($global, $context)];
    }

    private function assignmentContext(bool $global, ?Model $context): ?ModelIdentifier
    {
        if ($global) {
            if ($context !== null) {
                throw new InvalidArgumentException('Pass either a context or global: true.');
            }

            return null;
        }

        $context ??= app(PbacManager::class)->currentContext();
        if ($context === null) {
            throw new InvalidArgumentException('No active context. Pass a context or global: true.');
        }

        return ModelIdentifier::fromModel($context);
    }

    /** @return MorphToMany<TRoleModel, $this, TRoleAssignmentModel, 'pivot'> */
    private function rolesIn(?ModelIdentifier $context): MorphToMany
    {
        $roles = $this->roles();

        return $context === null
            ? $roles->wherePivotNull('context_type')->wherePivotNull('context_id')
            : $roles->withPivotValue(['context_type' => $context->type, 'context_id' => (string) $context->id]);
    }

    /**
     * @param  iterable<Role|string|int>  $roles
     * @return list<int|string>
     */
    private function resolveRoleKeys(iterable $roles, ?ModelIdentifier $scope): array
    {
        $model = $this->roles()->getRelated();
        $keys = [];
        foreach ($roles as $role) {
            $query = $model->newQuery()->where('context_type', $scope?->type);
            if ($role instanceof Role || is_int($role)) {
                $found = $query->whereKey($role instanceof Role ? $role->getKey() : $role)->firstOrFail();
            } else {
                $found = $query->where('name', $role)->first();
                if ($found === null) {
                    throw new InvalidArgumentException("Role [{$role}] not found in the selected context type.");
                }
            }
            $keys[] = $found->getKey();
        }

        return array_values(array_unique($keys, SORT_REGULAR));
    }

    private function resetPbacDecisionCache(): void
    {
        app(DecisionCache::class)->reset();
    }
}

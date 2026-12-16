<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PolicyStore;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Queries\RolePermissionQuery;
use KirchDev\Pbac\Relations\RoleAssignmentRelation;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\PbacConnection;

/**
 * @template TRoleModel of Role = Role
 * @template TRoleAssignmentModel of RoleAssignment = RoleAssignment
 */
trait HasRoles
{
    protected static function bootHasRoles(): void
    {
        static::deleting(static function (Model $model): void {
            if (! method_exists($model, 'isForceDeleting') || $model->isForceDeleting()) {
                PbacConnection::assertMatches($model);
                PbacConnection::assertStorageMatches();
            }
        });

        static::deleted(static function (Model $model): void {
            // Soft-deleted holders retain their assignments for restoration.
            if ($model->exists) {
                return;
            }

            $type = $model->getMorphClass();
            $id = $model->getKeyForSaveQuery();
            $modelKey = config('pbac.column_names.model_morph_key', 'model_id');
            $targetKey = config('pbac.column_names.target_morph_key', 'target_id');
            $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
            $connection = PbacConnection::get();
            $driver = $connection->getDriverName();
            $roles = $connection->table(config('pbac.table_names.roles', 'roles'))
                ->where('context_type', $type)->where('context_id', (string) $id)
                ->select('id');
            $connection->transaction(function () use ($connection, $roles, $type, $id, $modelKey, $targetKey, $rolePivot, $driver): void {
                $assignments = $connection->table(config('pbac.table_names.model_has_roles', 'model_has_roles'))
                    ->whereIn($rolePivot, $roles);
                if (self::canMatchMorphKey((string) $id, config('pbac.keys.model_morph_key_type', 'id'), $driver)) {
                    $assignments->orWhere(fn ($query) => $query->where(['model_type' => $type, $modelKey => (string) $id]));
                }
                $assignments->delete();
                $roles->delete();
                if (self::canMatchMorphKey((string) $id, config('pbac.keys.target_morph_key_type', 'id'), $driver)) {
                    $connection->table(config('pbac.table_names.role_has_permissions', 'role_has_permissions'))
                        ->where(['target_type' => $type, $targetKey => (string) $id])
                        ->delete();
                }
            });
            $connection->table(config('pbac.table_names.assignment_locks', 'pbac_assignment_locks'))
                ->where('holder', self::assignmentLockKey($type, $id))->delete();
            $removedPolicies = $connection->table(config('pbac.table_names.policies', 'policies'))
                ->where('context_type', $type)->where('context_id', (string) $id)->delete();
            if ($removedPolicies > 0) {
                app(PolicyStore::class)->reset();
            }
            app(DecisionCache::class)->reset();
        });
    }

    private static function canMatchMorphKey(string $id, string $keyType, string $driver): bool
    {
        // A model can be a holder, context or target even when its key cannot fit every pivot.
        return match (true) {
            $driver === 'pgsql' && $keyType === 'uuid' => Str::isUuid($id),
            $driver === 'pgsql' && $keyType === 'id' => filter_var(
                preg_replace('/^([+-]?)0+(?=[0-9])/', '${1}', $id),
                FILTER_VALIDATE_INT,
            ) !== false,
            $driver !== 'sqlite' && $keyType === 'id' => preg_match('/\A[+-]?[0-9]+\z/', $id) === 1,
            default => true,
        };
    }

    /**
     * @return MorphToMany<TRoleModel, $this, TRoleAssignmentModel, 'pivot'>
     */
    public function roles(): MorphToMany
    {
        PbacConnection::assertMatches($this);

        /** @var class-string<TRoleModel> $roleModel */
        $roleModel = config('pbac.models.role', Role::class);
        $table = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $rolePivot = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $modelMorphKey = config('pbac.column_names.model_morph_key', 'model_id');
        /** @var class-string<TRoleAssignmentModel> $roleAssignmentModel */
        $roleAssignmentModel = config('pbac.models.role_assignment', RoleAssignment::class);

        $role = $this->newRelatedInstance($roleModel);
        PbacConnection::assertMatches($role);
        PbacConnection::assertMatches(new $roleAssignmentModel);

        /** @var RoleAssignmentRelation<TRoleModel, $this, TRoleAssignmentModel> $relation */
        $relation = new RoleAssignmentRelation(
            $role->newQuery(), ModelIdentifier::relationParent($this), 'model', $table,
            $modelMorphKey, $rolePivot, $this->getKeyName(), $role->getKeyName(), __FUNCTION__,
        );

        return $relation->using($roleAssignmentModel)->withPivot('only_for_role_id');
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return app(RolePermissionQuery::class)->untargetedPermissionNamesFor($this);
    }

    public function assignRole(Role|string|int $role, bool $global = false, ?Model $context = null, Role|string|int|null $onlyForRole = null): static
    {
        return $this->assignRoles($role, global: $global, context: $context, onlyForRole: $onlyForRole);
    }

    public function assignRoles(Model|string|int|bool|null ...$roles): static
    {
        $this->assertAssignmentConnections($roles, ($roles['global'] ?? false) === false && ! isset($roles['context']));

        return $this->withLockedRoleAssignments(function () use ($roles): void {
            [$roles, $scope, $restriction] = $this->assignmentArguments($roles);
            $keys = $this->resolveRoleKeys($roles, $scope);
            $this->applyRoleAssignments($scope, [(string) $restriction => array_fill_keys($keys, true)], false);
        });
    }

    public function removeRole(Role|string|int $role, bool $global = false, ?Model $context = null, Role|string|int|null $onlyForRole = null): static
    {
        return $this->removeRoles($role, global: $global, context: $context, onlyForRole: $onlyForRole);
    }

    public function removeRoles(Model|string|int|bool|null ...$roles): static
    {
        $this->assertAssignmentConnections($roles, ($roles['global'] ?? false) === false && ! isset($roles['context']));

        return $this->withLockedRoleAssignments(function () use ($roles): void {
            [$roles, $scope, $restriction] = $this->assignmentArguments($roles);
            $relation = $this->roles();
            $query = $relation->newPivotQuery()->whereIn($relation->getRelatedPivotKeyName(), $this->resolveRoleKeys($roles, $scope));
            if ($restriction !== null) {
                $query->where('only_for_role_id', $restriction);
            }
            foreach ($query->lockForUpdate()->get() as $row) {
                $relation->newExistingPivot((array) $row)->delete();
            }
            $relation->touchIfTouching();
        });
    }

    /** @param iterable<Role|string|int|array{role: Role|string|int, onlyForRole: Role|string|int}> $roles */
    public function syncRoles(iterable $roles, bool $global = false, ?Model $context = null): static
    {
        $roles = is_array($roles) ? $roles : iterator_to_array($roles, preserve_keys: false);
        $this->assertAssignmentConnections([$context, $roles], ! $global && $context === null);
        $scope = $this->assignmentContext($global, $context);

        return $this->withLockedRoleAssignments(function () use ($scope, $roles): void {
            $groups = [];
            foreach ($roles as $entry) {
                $restriction = is_array($entry) ? $this->restrictionKey($entry['onlyForRole'], $scope) : null;
                $role = is_array($entry) ? $entry['role'] : $entry;
                $key = $this->resolveRoleKeys([$role], $scope)[0];
                $groups[(string) $restriction][$key] = true;
            }
            $this->applyRoleAssignments($scope, $groups, true);
        });
    }

    /**
     * @param  array<int|string, array<int|string, true>>  $wanted
     */
    private function applyRoleAssignments(?ModelIdentifier $scope, array $wanted, bool $replace): void
    {
        $relation = $this->roles();
        $changed = false;
        $rolePivot = $relation->getRelatedPivotKeyName();
        // Locking reads also see the last committed replacement inside an outer MySQL repeatable-read transaction.
        $roles = $relation->getRelated();
        $pivotTable = $relation->getTable();
        $query = $relation->newPivotQuery()
            ->join($roles->getTable(), $roles->getQualifiedKeyName(), '=', $pivotTable.'.'.$rolePivot)
            ->where($roles->qualifyColumn('context_type'), $scope?->type)
            ->where($roles->qualifyColumn('context_id'), $scope === null ? null : (string) $scope->id);
        foreach ($query->lockForUpdate()->get([$pivotTable.'.*']) as $row) {
            $restriction = (string) $row->only_for_role_id;
            if (isset($wanted[$restriction][$row->{$rolePivot}])) {
                unset($wanted[$restriction][$row->{$rolePivot}]);
            } elseif ($replace) {
                $relation->newExistingPivot((array) $row)->delete();
                $changed = true;
            }
        }
        foreach ($wanted as $restriction => $keys) {
            if ($keys !== []) {
                $assignments = clone $relation;
                if ($restriction !== '') {
                    $assignments->withPivotValue('only_for_role_id', $restriction);
                }
                $assignments->attach(array_keys($keys), touch: false);
                $changed = true;
            }
        }
        if ($changed) {
            $relation->touchIfTouching();
        }
    }

    private function withLockedRoleAssignments(callable $change): static
    {
        $connection = PbacConnection::get();
        $connection->transaction(function () use ($connection, $change): void {
            // Updating a PBAC-owned row versions the whole set, even when it was empty in an older snapshot.
            $id = $this->getKeyForSaveQuery();
            $connection->table(config('pbac.table_names.assignment_locks', 'pbac_assignment_locks'))->upsert(
                ['holder' => self::assignmentLockKey($this->getMorphClass(), $id)], ['holder'], ['holder']
            );
            $this->newModelQuery()->whereKey($id)->lockForUpdate()->firstOrFail([$this->getKeyName()]);
            $change();
        });
        $this->resetPbacDecisionCache();

        return $this;
    }

    /** @param array<array-key, mixed> $arguments */
    private function assertAssignmentConnections(array $arguments, bool $usesActiveContext): void
    {
        $this->roles();
        PbacConnection::assertModelArguments($arguments);
        if ($usesActiveContext) {
            PbacConnection::assertModelArguments(app(PbacManager::class)->currentContexts());
        }
    }

    private static function assignmentLockKey(string $type, mixed $id): string
    {
        return hash('sha256', $type."\0".(string) $id);
    }

    public function hasRole(Role|string|int $role, bool $global = false, ?Model $context = null): bool
    {
        try {
            $scope = $this->assignmentContext($global, $context);
            $keys = $this->resolveRoleKeys([$role], $scope, useWritePdo: true);
        } catch (InvalidArgumentException|ModelNotFoundException) {
            return false;
        }

        return app(RolePermissionQuery::class)->actorHasRole($this, $keys[0], $scope);
    }

    /**
     * @param  array<int|string,Model|string|int|bool|null>  $roles
     * @return array{list<Role|string|int>, ?ModelIdentifier, int|string|null}
     */
    private function assignmentArguments(array $roles): array
    {
        $context = $roles['context'] ?? null;
        $global = $roles['global'] ?? false;
        $onlyForRole = $roles['onlyForRole'] ?? null;
        unset($roles['global'], $roles['context'], $roles['onlyForRole']);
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

        $scope = $this->assignmentContext($global, $context);
        if ($onlyForRole !== null && ! $onlyForRole instanceof Role && ! is_int($onlyForRole) && ! is_string($onlyForRole)) {
            throw new InvalidArgumentException('Expected a membership role, name or key.');
        }

        return [$list, $scope, $this->restrictionKey($onlyForRole, $scope)];
    }

    private function restrictionKey(Role|string|int|null $onlyForRole, ?ModelIdentifier $scope): int|string|null
    {
        if ($onlyForRole === null) {
            return null;
        }
        if ($scope === null) {
            throw new InvalidArgumentException('A membership restriction requires a context.');
        }

        return $this->resolveRoleKeys([$onlyForRole], ModelIdentifier::fromModel($this))[0];
    }

    private function assignmentContext(bool $global, ?Model $context): ?ModelIdentifier
    {
        if ($global) {
            if ($context !== null) {
                throw new InvalidArgumentException('Pass either a context or global: true.');
            }

            return null;
        }

        if ($context === null) {
            $contexts = app(PbacManager::class)->currentContexts();
            if (count($contexts) > 1) {
                throw new InvalidArgumentException('Multiple active contexts. Pass a context or global: true.');
            }
            $context = $contexts[0] ?? null;
        }
        if ($context === null) {
            throw new InvalidArgumentException('No active context. Pass a context or global: true.');
        }

        PbacConnection::assertMatches($context);

        return ModelIdentifier::fromModel($context);
    }

    /**
     * @param  iterable<Role|string|int>  $roles
     * @return list<int|string>
     */
    private function resolveRoleKeys(iterable $roles, ?ModelIdentifier $scope, bool $useWritePdo = false): array
    {
        $model = $this->roles()->getRelated();
        $keys = [];
        foreach ($roles as $role) {
            if ($role instanceof Role) {
                PbacConnection::assertMatches($role);
            }
            $query = $model->newQuery()->where('context_type', $scope?->type)
                ->where('context_id', $scope === null ? null : (string) $scope->id);
            if ($useWritePdo) {
                $query->useWritePdo();
            }
            if ($role instanceof Role || is_int($role)) {
                $found = $query->whereKey($role instanceof Role ? ModelIdentifier::persistedKey($role) : $role)->firstOrFail();
            } else {
                $found = $query->where('name', $role)->first();
                if ($found === null) {
                    throw new InvalidArgumentException("Role [{$role}] not found in the selected context.");
                }
            }
            $keys[] = $found->getKey();
        }

        return array_values(array_unique($keys, SORT_STRING));
    }

    private function resetPbacDecisionCache(): void
    {
        app(DecisionCache::class)->reset();
    }
}

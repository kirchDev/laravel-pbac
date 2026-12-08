<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Queries;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use KirchDev\Pbac\Authorization\PermissionConditions;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Support\ModelIdentifier;
use stdClass;
use Throwable;

final class RolePermissionQuery
{
    public function __construct(
        private readonly PbacManager $manager,
    ) {}

    public function actorHasPermission(Model $actor, Model $permission, Model|ModelIdentifier|null $target = null, bool $includeContext = true, ?DecisionTrace $trace = null, bool &$cacheable = true): bool
    {
        $permissionPivot = $this->permissionPivotKey();
        $query = $this->actorRolePermissionQuery($actor, $includeContext)
            ->where("role_permissions.{$permissionPivot}", ModelIdentifier::persistedKey($permission));

        $record = $target instanceof Model ? $target : null;
        $this->whereTargetMatches($query, $target instanceof Model ? ModelIdentifier::fromModel($target) : $target);

        $grants = $this->liveAssignments($query->select('roles.id as role_id', 'roles.name as role', 'role_permissions.condition'), $actor, $cacheable);
        $cacheable = $cacheable && $grants->every(static fn (object $grant): bool => $grant->condition === null);

        foreach ($grants as $grant) {
            if ($grant->condition === null || $this->conditionAllows($grant->condition, $actor, $permission, $record)) {
                $trace?->add('role_permission_grant', (array) $grant);

                return true;
            }
        }

        return false;
    }

    private function conditionAllows(string $name, Model $actor, Model $permission, ?Model $record): bool
    {
        if ($record === null) {
            return false;
        }

        try {
            $class = PermissionConditions::registeredClass($name);

            return $class !== null && app($class)->allows($actor, $permission, $this->manager->currentContext(), $record);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    public function untargetedPermissionNamesFor(Model $actor): array
    {
        $tableNames = $this->tableNames();
        $permissionPivot = $this->permissionPivotKey();
        $targetMorphKey = $this->targetMorphKey();

        $query = $this->actorRolePermissionQuery($actor)
            ->join("{$tableNames['permissions']} as permissions", "role_permissions.{$permissionPivot}", '=', 'permissions.id')
            ->whereNull('role_permissions.condition')
            ->whereNull('role_permissions.target_type')
            ->whereNull("role_permissions.{$targetMorphKey}")
            ->whereNotNull('permissions.name')
            ->where('permissions.name', '<>', '')
            ->orderBy('permissions.name')
            ->distinct()
            ->select('permissions.name');

        return array_values($this->liveAssignments($query, $actor)->pluck('name')->uniqueStrict()
            ->map(static fn (mixed $name): string => (string) $name)->all());
    }

    private function actorRolePermissionQuery(Model $actor, bool $includeContext = true): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();
        $context = $includeContext ? $this->manager->currentContext() : null;

        return $this->actorAssignments($actor, $context === null ? null : ModelIdentifier::fromModel($context))
            ->join("{$tableNames['role_has_permissions']} as role_permissions", 'roles.id', '=', "role_permissions.{$rolePivot}");
    }

    public function actorHasRole(Model $actor, int|string $role, ?ModelIdentifier $context): bool
    {
        $query = $this->actorAssignments($actor, $context)->where('roles.id', $role);

        return $this->liveAssignments($query, $actor)->isNotEmpty();
    }

    /** @return Collection<int, stdClass> */
    private function liveAssignments(QueryBuilder $query, Model $actor, bool &$cacheable = true): Collection
    {
        $rows = $query->addSelect('model_roles.model_type as holder_type', 'model_roles.'.$this->modelMorphKey().' as holder_id')->get();
        $isDirect = static fn (stdClass $row): bool => $row->holder_type === $actor->getMorphClass() && (string) $row->holder_id === (string) ModelIdentifier::persistedKey($actor);
        $inherited = $rows->reject($isDirect);
        if ($inherited->isEmpty()) {
            return $rows;
        }

        // A bulk or quiet deletion can remove a holder without dispatching a cache reset.
        $cacheable = false;
        $live = [];
        foreach ($inherited->groupBy('holder_type') as $type => $assignments) {
            $class = Relation::getMorphedModel((string) $type) ?? (string) $type;
            if (is_subclass_of($class, Model::class)) {
                $holder = new $class;
                $live[$type] = $holder->newQuery()->whereKey($assignments->pluck('holder_id')->all())
                    ->pluck($holder->getKeyName())->flip()->all();
            }
        }

        return $rows->filter(static fn (stdClass $row): bool => $isDirect($row) || isset($live[$row->holder_type][$row->holder_id]));
    }

    private function actorAssignments(Model $actor, ?ModelIdentifier $context): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();
        $modelKey = $this->modelMorphKey();
        $query = DB::table("{$tableNames['model_has_roles']} as model_roles")
            ->join("{$tableNames['roles']} as roles", "model_roles.{$rolePivot}", '=', 'roles.id');

        $this->whereAssignmentMatchesContext($query, $context);

        return $query->where(function (QueryBuilder $holders) use ($actor, $context, $modelKey): void {
            $holders->where(function (QueryBuilder $direct) use ($actor, $modelKey): void {
                $direct->where('model_roles.model_type', $actor->getMorphClass())
                    ->where("model_roles.{$modelKey}", ModelIdentifier::persistedKey($actor));
            });

            if ($context !== null) {
                $holders->orWhereExists($this->directMembershipsInHolder($actor));
            }
        });
    }

    private function directMembershipsInHolder(Model $actor): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();
        $modelKey = $this->modelMorphKey();
        $members = DB::table("{$tableNames['model_has_roles']} as members");

        // Context identifiers are strings even when the holder uses integer or UUID keys.
        /** @var literal-string $key Grammar-quoted identifier from package configuration. */
        $key = $members->getGrammar()->wrap("model_roles.{$modelKey}");
        $cast = $members->getGrammar() instanceof MySqlGrammar ? 'CHAR' : 'VARCHAR(191)';

        return $members->selectRaw('1')
            ->join("{$tableNames['roles']} as membership_roles", 'membership_roles.id', '=', "members.{$rolePivot}")
            ->whereNotNull('model_roles.context_type')
            ->where('members.model_type', $actor->getMorphClass())
            ->where("members.{$modelKey}", ModelIdentifier::persistedKey($actor))
            ->whereColumn('members.context_type', 'membership_roles.context_type')
            ->whereColumn('members.context_type', 'model_roles.model_type')
            ->whereColumn(DB::raw("CAST({$key} AS {$cast})"), '=', 'members.context_id')
            ->where(function (QueryBuilder $restriction) use ($rolePivot): void {
                $restriction->whereNull('model_roles.only_for_role_id')
                    ->orWhereColumn('model_roles.only_for_role_id', "members.{$rolePivot}");
            });
    }

    private function whereAssignmentMatchesContext(QueryBuilder $query, ?ModelIdentifier $context): void
    {
        $query->where(function (QueryBuilder $query) use ($context): void {
            $query->where(function (QueryBuilder $global): void {
                $global->whereNull('roles.context_type')->whereNull('model_roles.context_type')->whereNull('model_roles.context_id');
            });
            if ($context !== null) {
                $query->orWhere(function (QueryBuilder $scoped) use ($context): void {
                    $scoped->where('roles.context_type', $context->type)
                        ->whereColumn('model_roles.context_type', 'roles.context_type')
                        ->where('model_roles.context_id', (string) $context->id);
                });
            }
        });
    }

    private function whereTargetMatches(QueryBuilder $query, ?ModelIdentifier $target): void
    {
        $targetMorphKey = $this->targetMorphKey();

        $query->where(function (QueryBuilder $query) use ($target, $targetMorphKey): void {
            $query->where(function (QueryBuilder $query) use ($targetMorphKey): void {
                $query->whereNull('role_permissions.target_type')
                    ->whereNull("role_permissions.{$targetMorphKey}");
            });

            if ($target !== null) {
                $query->orWhere(function (QueryBuilder $query) use ($target, $targetMorphKey): void {
                    $query->where('role_permissions.target_type', $target->type)
                        ->where("role_permissions.{$targetMorphKey}", $target->id);
                });
            }
        });
    }

    /**
     * @return array{roles: string, permissions: string, role_has_permissions: string, model_has_roles: string}
     */
    private function tableNames(): array
    {
        $tableNames = config('pbac.table_names', []);

        return [
            'roles' => (string) ($tableNames['roles'] ?? 'roles'),
            'permissions' => (string) ($tableNames['permissions'] ?? 'permissions'),
            'role_has_permissions' => (string) ($tableNames['role_has_permissions'] ?? 'role_has_permissions'),
            'model_has_roles' => (string) ($tableNames['model_has_roles'] ?? 'model_has_roles'),
        ];
    }

    private function rolePivotKey(): string
    {
        return (string) (config('pbac.column_names.role_pivot_key') ?: 'role_id');
    }

    private function permissionPivotKey(): string
    {
        return (string) (config('pbac.column_names.permission_pivot_key') ?: 'permission_id');
    }

    private function modelMorphKey(): string
    {
        return (string) (config('pbac.column_names.model_morph_key') ?: 'model_id');
    }

    private function targetMorphKey(): string
    {
        return (string) (config('pbac.column_names.target_morph_key') ?: 'target_id');
    }
}

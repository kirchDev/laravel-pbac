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
use KirchDev\Pbac\Support\MorphKey;
use KirchDev\Pbac\Support\Target;
use stdClass;
use Throwable;

final class RolePermissionQuery
{
    public function __construct(
        private readonly PbacManager $manager,
    ) {}

    /** @param array<string, ModelIdentifier>|null $effectiveContexts */
    public function actorHasPermission(Model $actor, Model $permission, Model|ModelIdentifier|null $target = null, bool $includeContext = true, ?DecisionTrace $trace = null, bool &$cacheable = true, ?array $effectiveContexts = null, ?Model $record = null): bool
    {
        $permissionPivot = $this->permissionPivotKey();
        $effectiveContexts ??= $includeContext ? ModelIdentifier::index($this->manager->authorizationContexts()) : [];
        $query = $this->actorRolePermissionQuery($actor, $effectiveContexts)
            ->where("role_permissions.{$permissionPivot}", ModelIdentifier::persistedKey($permission));

        $record ??= $target instanceof Model ? $target : null;
        $this->whereTargetMatches($query, $target instanceof Model ? Target::identifier($target) : $target);

        $query->select('roles.id as role_id', 'roles.name as role', 'roles.context_type', 'roles.context_id', 'role_permissions.condition')
            ->orderBy('roles.id');
        $grants = $this->liveAssignments($query, $actor, $cacheable);
        $cacheable = $cacheable && $grants->every(static fn (object $grant): bool => $grant->condition === null);

        return $this->grantsAllow($grants, $actor, $permission, $record, $trace);
    }

    /**
     * @param  iterable<stdClass>  $grants
     * @param  array<string, ModelIdentifier>|null  $contexts
     */
    public function grantsAllow(iterable $grants, Model $actor, Model $permission, ?Model $record, ?DecisionTrace $trace, ?array $contexts = null): bool
    {
        foreach ($grants as $grant) {
            if ($contexts !== null && ! $this->scopeMatches($grant, $contexts)) {
                continue;
            }
            if ($grant->condition === null || $this->conditionAllows($grant->condition, $actor, $permission, $record)) {
                $details = (array) $grant;
                unset($details['target_type'], $details['target_id']);
                $trace?->add('role_permission_grant', $details);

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

            return $class !== null && app($class)->allows($actor, $permission, $this->manager->authorizationContexts(), $record);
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

        $contexts = rescue(fn () => ModelIdentifier::index($this->manager->authorizationContexts()), []);
        $query = $this->actorRolePermissionQuery($actor, $contexts)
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

    /**
     * @param  array<string, ModelIdentifier>|null  $contexts
     * @return Collection<int, stdClass>
     */
    public function grantsFor(Model $actor, Model $permission, ?array $contexts = null): Collection
    {
        $permissionPivot = $this->permissionPivotKey();
        $targetMorphKey = $this->targetMorphKey();
        $query = $this->actorRolePermissionQuery($actor, null)
            ->where("role_permissions.{$permissionPivot}", ModelIdentifier::persistedKey($permission))
            ->select('roles.id as role_id', 'roles.name as role', 'roles.context_type', 'roles.context_id', 'role_permissions.condition',
                'role_permissions.target_type', "role_permissions.{$targetMorphKey} as target_id")
            ->orderBy('roles.id');

        $rows = $this->assignmentRows($query)->filter(fn (stdClass $row): bool => ($row->context_type === null) === ($row->context_id === null)
            && ($row->target_type === null) === ($row->target_id === null)
            && ($row->target_id === null || MorphKey::fitsTarget($row->target_id, DB::connection()))
            && ($contexts === null || $this->scopeMatches($row, $contexts)));

        return $this->liveRows($rows, $actor);
    }

    /** @param array<string, ModelIdentifier> $contexts */
    private function scopeMatches(stdClass $row, array $contexts): bool
    {
        return $row->context_type === null || isset($contexts[ModelIdentifier::keyFor($row->context_type, $row->context_id)]);
    }

    /** @param array<array-key, ModelIdentifier>|null $contexts */
    private function actorRolePermissionQuery(Model $actor, ?array $contexts): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();

        return $this->actorAssignments($actor, $contexts)
            ->join("{$tableNames['role_has_permissions']} as role_permissions", 'roles.id', '=', "role_permissions.{$rolePivot}");
    }

    /** @return list<ModelIdentifier> */
    public function roleContexts(Model $actor, string $contextType): array
    {
        $query = $this->actorAssignments($actor, null)->where('roles.context_type', $contextType)
            ->whereNotNull('roles.context_id')->select('roles.context_type', 'roles.context_id');
        $contexts = [];
        foreach ($this->liveAssignments($query, $actor) as $row) {
            $context = ModelIdentifier::fromKey($row->context_type, $row->context_id);
            $contexts[$context->key()] = $context;
        }

        return array_values($contexts);
    }

    public function actorHasRole(Model $actor, int|string $role, ?ModelIdentifier $context): bool
    {
        $query = $this->actorAssignments($actor, $context === null ? [] : [$context])->where('roles.id', $role);

        return $this->liveAssignments($query, $actor)->isNotEmpty();
    }

    /** @return Collection<int, stdClass> */
    private function liveAssignments(QueryBuilder $query, Model $actor, bool &$cacheable = true): Collection
    {
        return $this->liveRows($this->assignmentRows($query), $actor, $cacheable);
    }

    /** @return Collection<int, stdClass> */
    private function assignmentRows(QueryBuilder $query): Collection
    {
        return $query->addSelect('model_roles.model_type as holder_type', 'model_roles.'.$this->modelMorphKey().' as holder_id')
            ->get()->filter(static fn (stdClass $row): bool => MorphKey::fitsHolder($row->holder_id, DB::connection()));
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return Collection<int, stdClass>
     */
    private function liveRows(Collection $rows, Model $actor, bool &$cacheable = true): Collection
    {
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
                $live[$type] = [];
                $ids = $assignments->pluck('holder_id')->uniqueStrict();
                foreach ($ids->chunk(900) as $chunk) {
                    $live[$type] += $holder->newQuery()->useWritePdo()->whereKey($chunk->all())
                        ->pluck($holder->getKeyName())->flip()->all();
                }
            }
        }

        return $rows->filter(static fn (stdClass $row): bool => $isDirect($row) || isset($live[$row->holder_type][$row->holder_id]));
    }

    /** @param array<array-key, ModelIdentifier>|null $contexts */
    private function actorAssignments(Model $actor, ?array $contexts): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();
        $modelKey = $this->modelMorphKey();
        $query = DB::table("{$tableNames['model_has_roles']} as model_roles")->useWritePdo()
            ->join("{$tableNames['roles']} as roles", "model_roles.{$rolePivot}", '=', 'roles.id');
        $id = ModelIdentifier::persistedKey($actor);
        if (! MorphKey::fitsHolder($id, DB::connection())) {
            return $query->whereRaw('1 = 0');
        }

        if ($contexts !== null) {
            $this->whereAssignmentMatchesContext($query, $contexts);
        }

        $inheritableTypes = $contexts === [] ? [] : $this->inheritableHolderTypes();

        return $query->where(function (QueryBuilder $holders) use ($actor, $id, $modelKey, $inheritableTypes): void {
            $holders->where(function (QueryBuilder $direct) use ($actor, $id, $modelKey): void {
                $direct->where('model_roles.model_type', $actor->getMorphClass())
                    ->where("model_roles.{$modelKey}", $id);
            });

            if ($inheritableTypes !== []) {
                $holders->orWhere(function (QueryBuilder $inherited) use ($actor, $id, $inheritableTypes): void {
                    $inherited->whereIn('model_roles.model_type', $inheritableTypes)
                        ->whereExists($this->directMembershipsInHolder($actor, $id));
                });
            }
        });
    }

    /** @return list<string> */
    private function inheritableHolderTypes(): array
    {
        $holders = config('pbac.inheritance.holders');
        if (! is_array($holders) || ! array_is_list($holders)) {
            return [];
        }

        $types = [];
        foreach ($holders as $holder) {
            if (! is_string($holder) || $holder === '') {
                return [];
            }

            try {
                $class = Relation::getMorphedModel($holder) ?? $holder;
                if (is_subclass_of($class, Model::class)) {
                    $types[] = (new $class)->getMorphClass();
                }
            } catch (Throwable) {
                // An unresolvable entry cannot opt a holder into inheritance.
            }
        }

        return array_values(array_unique($types));
    }

    private function directMembershipsInHolder(Model $actor, mixed $id): QueryBuilder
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
            ->whereNotNull('roles.context_type')
            ->where('members.model_type', $actor->getMorphClass())
            ->where("members.{$modelKey}", $id)
            ->whereColumn('membership_roles.context_type', 'model_roles.model_type')
            ->whereColumn(DB::raw("CAST({$key} AS {$cast})"), '=', 'membership_roles.context_id')
            ->where(function (QueryBuilder $restriction) use ($rolePivot): void {
                $restriction->whereNull('model_roles.only_for_role_id')
                    ->orWhereColumn('model_roles.only_for_role_id', "members.{$rolePivot}");
            });
    }

    /** @param array<array-key, ModelIdentifier> $contexts */
    private function whereAssignmentMatchesContext(QueryBuilder $query, array $contexts): void
    {
        $query->where(function (QueryBuilder $query) use ($contexts): void {
            $query->where(function (QueryBuilder $global): void {
                $global->whereNull('roles.context_type')->whereNull('roles.context_id');
            });
            foreach ($contexts as $context) {
                $query->orWhere(function (QueryBuilder $scoped) use ($context): void {
                    $scoped->where('roles.context_type', $context->type)
                        ->where('roles.context_id', (string) $context->id);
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

            if ($target !== null && MorphKey::fitsTarget($target->id, DB::connection())) {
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

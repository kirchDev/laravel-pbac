<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Queries;

use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Collection;
use KirchDev\Pbac\Authorization\PermissionConditions;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\MorphKey;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Support\Target;
use stdClass;
use Throwable;

final class RolePermissionQuery
{
    private const int CONTEXT_BINDING_BUDGET = 900;

    public function __construct(
        private readonly PbacManager $manager,
    ) {}

    public function connection(): Connection
    {
        return PbacConnection::get();
    }

    /** @param array<string, ModelIdentifier>|null $effectiveContexts */
    public function actorHasPermission(Model $actor, Model $permission, Model|ModelIdentifier|null $target = null, bool $includeContext = true, ?DecisionTrace $trace = null, bool &$cacheable = true, ?array $effectiveContexts = null, ?Model $record = null, ?Connection $connection = null): bool
    {
        if (! PbacConnection::matches($actor) || ! PbacConnection::matches($permission)) {
            return false;
        }

        $permissionPivot = $this->permissionPivotKey();
        $effectiveContexts ??= $includeContext ? ModelIdentifier::index($this->manager->authorizationContexts()) : [];
        $connection ??= $this->connection();
        $query = $this->actorRolePermissionQuery($actor, $connection, includeInherited: $effectiveContexts !== [])
            ->where("role_permissions.{$permissionPivot}", ModelIdentifier::persistedKey($permission));

        $record ??= $target instanceof Model ? $target : null;
        $this->whereTargetMatches($query, $target instanceof Model ? Target::identifier($target) : $target, $connection);

        $query->select('roles.id as role_id', 'roles.name as role', 'roles.context_type', 'roles.context_id', 'role_permissions.condition');
        $grants = $this->scopedLiveAssignments($query, $actor, $effectiveContexts, $connection, $cacheable)
            ->sort(static fn (stdClass $left, stdClass $right): int => is_int($left->role_id) && is_int($right->role_id)
                ? $left->role_id <=> $right->role_id
                : strcmp((string) $left->role_id, (string) $right->role_id));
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
        if (! $this->canListFor($actor)) {
            return [];
        }

        $tableNames = $this->tableNames();
        $permissionPivot = $this->permissionPivotKey();
        $targetMorphKey = $this->targetMorphKey();

        $connection = $this->connection();
        $contexts = rescue(fn () => ModelIdentifier::index($this->manager->authorizationContexts()), []);
        $query = $this->actorRolePermissionQuery($actor, $connection, includeInherited: $contexts !== [])
            ->join("{$tableNames['permissions']} as permissions", "role_permissions.{$permissionPivot}", '=', 'permissions.id')
            ->whereNull('role_permissions.condition')
            ->whereNull('role_permissions.target_type')
            ->whereNull("role_permissions.{$targetMorphKey}")
            ->whereNotNull('permissions.name')
            ->where('permissions.name', '<>', '')
            ->distinct()
            ->select('permissions.name');

        $names = $this->scopedLiveAssignments($query, $actor, $contexts, $connection)->pluck('name')
            ->map(static fn (mixed $name): string => (string) $name)->uniqueStrict()->all();
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param  array<string, ModelIdentifier>|null  $contexts
     * @return Collection<int, stdClass>
     */
    public function grantsFor(Model $actor, Model $permission, ?array $contexts = null): Collection
    {
        if (! PbacConnection::matches($actor) || ! PbacConnection::matches($permission)) {
            return new Collection;
        }

        $permissionPivot = $this->permissionPivotKey();
        $targetMorphKey = $this->targetMorphKey();
        $connection = $this->connection();
        $query = $this->actorRolePermissionQuery($actor, $connection)
            ->where("role_permissions.{$permissionPivot}", ModelIdentifier::persistedKey($permission))
            ->select('roles.id as role_id', 'roles.name as role', 'roles.context_type', 'roles.context_id', 'role_permissions.condition',
                'role_permissions.target_type', "role_permissions.{$targetMorphKey} as target_id")
            ->orderBy('roles.id');

        $rows = $this->assignmentRows($query, $connection)->filter(fn (stdClass $row): bool => ($row->context_type === null) === ($row->context_id === null)
            && ($row->target_type === null) === ($row->target_id === null)
            && ($row->target_id === null || MorphKey::fitsTarget($row->target_id, $connection))
            && ($contexts === null || $this->scopeMatches($row, $contexts)));

        return $this->liveRows($rows, $actor);
    }

    /** @param array<string, ModelIdentifier> $contexts */
    private function scopeMatches(stdClass $row, array $contexts): bool
    {
        return $row->context_type === null || isset($contexts[ModelIdentifier::keyFor($row->context_type, $row->context_id)]);
    }

    private function actorRolePermissionQuery(Model $actor, Connection $connection, bool $includeInherited = true): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();

        return $this->actorAssignments($actor, $connection, $includeInherited)
            ->join("{$tableNames['role_has_permissions']} as role_permissions", 'roles.id', '=', "role_permissions.{$rolePivot}");
    }

    /** @return list<ModelIdentifier> */
    public function roleContexts(Model $actor, string $contextType): array
    {
        if (! $this->canListFor($actor)) {
            return [];
        }

        $connection = $this->connection();
        $query = $this->actorAssignments($actor, $connection)->where('roles.context_type', $contextType)
            ->whereNotNull('roles.context_id')->select('roles.context_type', 'roles.context_id');
        $contexts = [];
        foreach ($this->liveAssignments($query, $actor, $connection) as $row) {
            $context = ModelIdentifier::fromKey($row->context_type, $row->context_id);
            $contexts[$context->key()] = $context;
        }

        return array_values($contexts);
    }

    public function actorHasRole(Model $actor, int|string $role, ?ModelIdentifier $context): bool
    {
        if (! $this->canListFor($actor)) {
            return false;
        }

        $connection = $this->connection();
        $query = $this->actorAssignments($actor, $connection, includeInherited: $context !== null)->where('roles.id', $role);

        return $this->scopedLiveAssignments($query, $actor, $context === null ? [] : [$context], $connection)->isNotEmpty();
    }

    private function canListFor(Model $actor): bool
    {
        return PbacConnection::matches($actor) && PbacConnection::storageMatches();
    }

    /**
     * @param  array<array-key, ModelIdentifier>  $contexts
     * @return Collection<int, stdClass>
     */
    private function scopedLiveAssignments(QueryBuilder $query, Model $actor, array $contexts, Connection $connection, bool &$cacheable = true): Collection
    {
        $rows = new Collection;
        $includeGlobal = true;
        foreach ($this->contextChunks($contexts) as $chunk) {
            $scoped = clone $query;
            $this->whereAssignmentMatchesContext($scoped, $chunk, $includeGlobal);
            foreach ($this->assignmentRows($scoped, $connection) as $row) {
                $rows->push($row);
            }
            $includeGlobal = false;
        }

        return $this->liveRows($rows, $actor, $cacheable);
    }

    /**
     * @param  array<array-key, ModelIdentifier>  $contexts
     * @return Generator<int, array<array-key, list<string>>>
     */
    private function contextChunks(array $contexts): Generator
    {
        $chunk = [];
        $bindings = 0;
        foreach ($contexts as $context) {
            // A new group binds both its morph type and the first ID.
            $cost = isset($chunk[$context->type]) ? 1 : 2;
            if ($bindings + $cost > self::CONTEXT_BINDING_BUDGET) {
                yield $chunk;
                $chunk = [];
                $bindings = 0;
                $cost = 2;
            }
            $chunk[$context->type][] = (string) $context->id;
            $bindings += $cost;
        }

        yield $chunk;
    }

    /** @return Collection<int, stdClass> */
    private function liveAssignments(QueryBuilder $query, Model $actor, Connection $connection, bool &$cacheable = true): Collection
    {
        return $this->liveRows($this->assignmentRows($query, $connection), $actor, $cacheable);
    }

    /** @return Collection<int, stdClass> */
    private function assignmentRows(QueryBuilder $query, Connection $connection): Collection
    {
        return $query->addSelect('model_roles.model_type as holder_type', 'model_roles.'.$this->modelMorphKey().' as holder_id')
            ->get()->filter(static fn (stdClass $row): bool => MorphKey::fitsHolder($row->holder_id, $connection));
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
                $holder = PbacConnection::bindImplicit(new $class);
                if (! PbacConnection::matches($holder)) {
                    continue;
                }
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

    private function actorAssignments(Model $actor, Connection $connection, bool $includeInherited = true): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();
        $modelKey = $this->modelMorphKey();
        $query = $connection->table("{$tableNames['model_has_roles']} as model_roles")->useWritePdo()
            ->join("{$tableNames['roles']} as roles", "model_roles.{$rolePivot}", '=', 'roles.id');
        $id = ModelIdentifier::persistedKey($actor);
        if (! MorphKey::fitsHolder($id, $connection)) {
            return $query->whereRaw('1 = 0');
        }

        $inheritableTypes = $includeInherited ? $this->inheritableHolderTypes() : [];

        return $query->where(function (QueryBuilder $holders) use ($actor, $id, $modelKey, $inheritableTypes, $connection): void {
            $holders->where(function (QueryBuilder $direct) use ($actor, $id, $modelKey): void {
                $direct->where('model_roles.model_type', $actor->getMorphClass())
                    ->where("model_roles.{$modelKey}", $id);
            });

            if ($inheritableTypes !== []) {
                $holders->orWhere(function (QueryBuilder $inherited) use ($actor, $id, $inheritableTypes, $connection): void {
                    $inherited->whereIn('model_roles.model_type', $inheritableTypes)
                        ->whereExists($this->directMembershipsInHolder($actor, $id, $connection));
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

    private function directMembershipsInHolder(Model $actor, mixed $id, Connection $connection): QueryBuilder
    {
        $tableNames = $this->tableNames();
        $rolePivot = $this->rolePivotKey();
        $modelKey = $this->modelMorphKey();
        $members = $connection->table("{$tableNames['model_has_roles']} as members");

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
            ->whereColumn($connection->raw("CAST({$key} AS {$cast})"), '=', 'membership_roles.context_id')
            ->where(function (QueryBuilder $restriction) use ($rolePivot): void {
                $restriction->whereNull('model_roles.only_for_role_id')
                    ->orWhereColumn('model_roles.only_for_role_id', "members.{$rolePivot}");
            });
    }

    /** @param array<array-key, list<string>> $contexts */
    private function whereAssignmentMatchesContext(QueryBuilder $query, array $contexts, bool $includeGlobal): void
    {
        $query->where(function (QueryBuilder $query) use ($contexts, $includeGlobal): void {
            if ($includeGlobal) {
                $query->where(function (QueryBuilder $global): void {
                    $global->whereNull('roles.context_type')->whereNull('roles.context_id');
                });
            }
            foreach ($contexts as $type => $ids) {
                $query->orWhere(function (QueryBuilder $scoped) use ($type, $ids): void {
                    $scoped->where('roles.context_type', (string) $type)
                        ->whereIn('roles.context_id', $ids);
                });
            }
        });
    }

    private function whereTargetMatches(QueryBuilder $query, ?ModelIdentifier $target, Connection $connection): void
    {
        $targetMorphKey = $this->targetMorphKey();

        $query->where(function (QueryBuilder $query) use ($target, $targetMorphKey, $connection): void {
            $query->where(function (QueryBuilder $query) use ($targetMorphKey): void {
                $query->whereNull('role_permissions.target_type')
                    ->whereNull("role_permissions.{$targetMorphKey}");
            });

            if ($target !== null && MorphKey::fitsTarget($target->id, $connection)) {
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

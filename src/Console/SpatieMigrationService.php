<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Pure migration logic for the spatie/laravel-permission → kirchdev/laravel-pbac transition.
 *
 * Isolated from {@see MigrateFromSpatieCommand} so the migration can be unit-tested without
 * an Artisan console roundtrip. The command is responsible for option parsing, output styling
 * and exit codes; this class only knows about DB rows.
 */
final class SpatieMigrationService
{
    /** @var Closure(string, string): void */
    private Closure $log;

    /** @var array<int|string,array{id:int|string,team:int|string|null}> */
    private array $roleMap = [];

    /** @var array<int|string,string> Global role definitions that also have team memberships. */
    private array $teamCopies = [];

    /** @var array<int|string,int|string> */
    private array $teamCopyIds = [];

    /** @var literal-string */
    private string $sourceNameExpression;

    private ?int $lastAllocatedRoleId = null;

    private ?string $teamType = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SpatieMigrationOptions $options,
        ?Closure $log = null,
    ) {
        /** @var Closure(string, string): void $log */
        $log = $log ?? static fn (string $level, string $message): null => null;

        $this->log = $log;
    }

    /**
     * Run the migration. Returns row-count stats keyed by step.
     *
     * @return array{
     *     guard_against_overlap: ?string,
     *     guard_against_missing: ?string,
     *     stats: array{permissions: int, roles: int, role_permissions: int, role_assignments: int, direct_permissions: int},
     *     error: ?string,
     *     committed: bool
     * }
     */
    public function run(): array
    {
        $stats = [
            'permissions' => 0,
            'roles' => 0,
            'role_permissions' => 0,
            'role_assignments' => 0,
            'direct_permissions' => 0,
        ];

        if ($overlap = $this->guardAgainstTableOverlap()) {
            return ['guard_against_overlap' => $overlap, 'guard_against_missing' => null, 'stats' => $stats, 'error' => null, 'committed' => false];
        }

        if ($missing = $this->guardAgainstMissingTables()) {
            return ['guard_against_overlap' => null, 'guard_against_missing' => $missing, 'stats' => $stats, 'error' => null, 'committed' => false];
        }

        $this->emit('info', $this->options->commit
            ? 'Running migration in COMMIT mode.'
            : 'Running migration in DRY-RUN mode (use --commit to persist).');

        $runner = function (Closure $closure): void {
            if ($this->options->commit) {
                $this->connection->transaction(function () use ($closure): void {
                    $closure();
                });

                return;
            }

            $this->connection->beginTransaction();

            try {
                $closure();
            } finally {
                $this->connection->rollBack();
            }
        };

        try {
            $runner(function () use (&$stats): void {
                $this->roleMap = [];
                $this->lastAllocatedRoleId = null;
                if ($this->options->withTeams && $this->options->commit && $this->connection->getDriverName() === 'pgsql') {
                    // Hold off other inserts until the imported IDs and the allocator agree.
                    $table = $this->connection->getQueryGrammar()->wrapTable($this->options->targetTables['roles']);
                    $this->connection->statement("LOCK TABLE {$table} IN SHARE ROW EXCLUSIVE MODE");
                }
                $conflicts = [];
                $collapse = $this->shouldCollapseDirectPermissions();
                if ($this->options->withTeams || $collapse) {
                    $this->sourceNameExpression = $this->collatedSourceName();
                }
                if ($this->options->withTeams) {
                    $conflicts = $this->planTeamImport();
                }
                if ($collapse) {
                    $conflicts = [...$conflicts, ...$this->directRoleConflicts()];
                }
                if ($conflicts !== []) {
                    throw new RuntimeException('Conflicting roles: '.implode(', ', array_unique($conflicts)));
                }
                $stats['permissions'] = $this->migratePermissions();
                $stats['roles'] = $this->migrateRoles();
                $stats['role_permissions'] = $this->migrateRolePermissions();
                $stats['role_assignments'] = $this->migrateRoleAssignments();

                if ($collapse) {
                    $stats['direct_permissions'] = $this->collapseDirectPermissions();
                }
                if ($this->options->withTeams && $this->options->commit && $stats['roles'] + $stats['direct_permissions'] > 0) {
                    $this->alignPostgresRoleSequence();
                }
            });
        } catch (Throwable $exception) {
            return [
                'guard_against_overlap' => null,
                'guard_against_missing' => null,
                'stats' => $stats,
                'error' => 'Migration aborted: '.$exception->getMessage(),
                'committed' => false,
            ];
        }

        return [
            'guard_against_overlap' => null,
            'guard_against_missing' => null,
            'stats' => $stats,
            'error' => null,
            'committed' => $this->options->commit,
        ];
    }

    private function guardAgainstTableOverlap(): ?string
    {
        foreach (['roles', 'permissions', 'role_has_permissions', 'model_has_roles'] as $key) {
            if ($this->options->sourceTables[$key] === $this->options->targetTables[$key]) {
                return "Source and target tables overlap on [{$key}]. Rename PBAC tables via config/pbac.php table_names before running this command.";
            }
        }

        return null;
    }

    private function guardAgainstMissingTables(): ?string
    {
        $required = [
            $this->options->sourceTables['roles'],
            $this->options->sourceTables['permissions'],
            $this->options->sourceTables['role_has_permissions'],
            $this->options->sourceTables['model_has_roles'],
        ];

        foreach ($required as $table) {
            if (! $this->connection->getSchemaBuilder()->hasTable($table)) {
                return "Source table [{$table}] does not exist on connection [{$this->connection->getName()}].";
            }
        }

        foreach ($this->options->targetTables as $table) {
            if (! $this->connection->getSchemaBuilder()->hasTable($table)) {
                return "Target table [{$table}] does not exist. Run [php artisan migrate] first.";
            }
        }

        return null;
    }

    private function migratePermissions(): int
    {
        $count = 0;
        $query = $this->connection->table($this->options->sourceTables['permissions']);

        $this->applyGuardFilter($query);

        $query->orderBy('id')->each(function (object $row) use (&$count): void {
            $this->upsertDefinition(
                'permission',
                ['name' => $this->prefixAbility($row->name, $row->guard_name ?? null)],
                $this->withTimestamps([], $row),
            );

            $count++;
        });

        return $count;
    }

    /** @return list<string> */
    private function planTeamImport(): array
    {
        $model = $this->options->teamModel ?? '';
        $class = Relation::getMorphedModel($model) ?? $model;
        if (! is_subclass_of($class, Model::class)) {
            throw new RuntimeException('Pass --team-model with the model class or morph alias of the team.');
        }
        $this->teamType = (new $class)->getMorphClass();

        $source = $this->connection->table($this->options->sourceTables['roles']);
        $this->applyGuardFilter($source);
        $names = (clone $source)->selectRaw($this->sourceNameExpression.' AS import_name')
            ->distinct()->pluck('import_name');
        $teamAssignments = $this->connection->table($this->options->sourceTables['model_has_roles'])
            ->whereNotNull($this->options->teamColumn)->distinct()->pluck('role_id')->flip();
        $this->teamCopies = [];
        $this->teamCopyIds = [];
        $conflicts = [];
        foreach ($names as $spelling) {
            $definitions = (clone $source)->where($this->connection->raw($this->sourceNameExpression), $spelling)
                ->orderBy('id')->get()->groupBy(fn ($row) => $this->teamId($row) === null ? 'global' : 'typed');
            foreach ($definitions as $copies) {
                $first = $copies->first();
                $name = $this->prefixAbility($first->name, $first->guard_name ?? null);
                $type = $this->teamId($first) === null ? null : $this->teamType;
                if ($copies->count() > 1 && ($type === null || $copies->map(fn (object $row): array => $this->sourceGrantNames($row->id))->uniqueStrict()->count() > 1)) {
                    $conflicts[] = $name;
                }
                $target = $this->connection->table($this->options->targetTables['roles']);
                $byId = (clone $target)->where('id', $first->id)->exists();
                $byName = $target->where('name', $name)->where('context_type', $type)->value('id');
                if (($byId || $byName !== null) && (string) $byName !== (string) $first->id) {
                    $conflicts[] = $name;
                }

                if ($type === null && $teamAssignments->has($first->id)) {
                    $this->teamCopies[$first->id] = $name;
                    $typed = $definitions->get('typed')?->first();
                    $existing = $this->connection->table($this->options->targetTables['roles'])
                        ->where('name', $name)->where('context_type', $this->teamType)->value('id');
                    $grants = $this->sourceGrantNames($first->id);
                    if (($typed !== null && $grants !== $this->sourceGrantNames($typed->id))
                        || ($existing !== null && $grants !== $this->targetGrantNames($existing))) {
                        $conflicts[] = $name;
                    }
                }

                foreach ($copies as $copy) {
                    $this->roleMap[$copy->id] = ['id' => $first->id, 'team' => $this->teamId($copy)];
                }
            }
        }

        return $conflicts;
    }

    /** @return literal-string */
    private function collatedSourceName(): string
    {
        $driver = $this->connection->getDriverName();
        $name = 'name';
        if ($this->options->guardPrefix) {
            $prefixed = in_array($driver, ['mysql', 'mariadb', 'sqlsrv'], true)
                ? "CONCAT(guard_name, ':', name)"
                : "guard_name || ':' || name";
            $name = "CASE WHEN guard_name IS NULL OR guard_name = '' THEN name ELSE {$prefixed} END";
        }

        return "({$name}) COLLATE ".$this->roleNameCollation();
    }

    /** @return literal-string */
    private function roleNameCollation(): string
    {
        $table = $this->options->targetTables['roles'];
        $driver = $this->connection->getDriverName();
        $grammar = $this->connection->getQueryGrammar();
        if ($driver === 'pgsql') {
            // regcollation renders the column's exact, SQL-quoted collation identifier.
            $collation = $this->connection->scalar("SELECT attcollation::regcollation::text FROM pg_attribute WHERE attrelid = ?::regclass AND attname = 'name'", [$grammar->wrapTable($table)]);
        } else {
            $column = $this->connection->getSchemaBuilder()->getColumn($table, 'name');
            $collation = $grammar->wrap($column['collation'] ?? 'binary');
        }

        // The catalog or query grammar has already quoted this SQL identifier.
        /** @var literal-string $collation */
        return $collation;
    }

    private function teamId(object $row): int|string|null
    {
        return $this->options->withTeams ? ($row->{$this->options->teamColumn} ?? null) : null;
    }

    /** @return array<int,string> */
    private function sourceGrantNames(int|string $roleId): array
    {
        $grants = $this->options->sourceTables['role_has_permissions'];
        $permissions = $this->options->sourceTables['permissions'];

        return $this->connection->table($grants.' as g')->join($permissions.' as p', 'p.id', '=', 'g.permission_id')
            ->where('g.role_id', $roleId)->get(['p.name', 'p.guard_name'])
            ->map(fn (object $p): string => $this->prefixAbility($p->name, $p->guard_name))
            ->unique()->sort()->values()->all();
    }

    /** @return array<int,string>|null Null marks grants a Spatie permission cannot express. */
    private function targetGrantNames(int|string $roleId): ?array
    {
        $grants = $this->connection->table($this->options->targetTables['role_has_permissions'].' as g')
            ->join($this->options->targetTables['permissions'].' as p', 'p.id', '=', 'g.'.$this->options->targetColumns['permission_pivot'])
            ->where('g.'.$this->options->targetColumns['role_pivot'], $roleId);
        if ((clone $grants)->where(fn ($query) => $query->whereNotNull('g.target_type')->orWhereNotNull('g.condition'))->exists()) {
            return null;
        }

        return $grants->distinct()->pluck('p.name')->sort()->values()->all();
    }

    private function migrateRoles(): int
    {
        $count = 0;
        $query = $this->connection->table($this->options->sourceTables['roles']);
        $this->applyGuardFilter($query);

        $query->orderBy('id')->each(function (object $row) use (&$count): void {
            $count++;
            $key = ['name' => $this->prefixAbility($row->name, $row->guard_name ?? null), 'context_type' => null];
            $values = $this->withTimestamps([], $row);
            if ($this->options->withTeams) {
                $mapping = $this->roleMap[$row->id];
                if ($row->id !== $mapping['id']) {
                    return;
                }
                $key['context_type'] = $mapping['team'] === null ? null : $this->teamType;
                $key['id'] = $mapping['id'];
            }
            $id = $this->upsertDefinition('role', $key, $values);
            if (! $this->options->withTeams) {
                $this->roleMap[$row->id] = ['id' => $id, 'team' => null];
            }
        });

        foreach ($this->teamCopies as $sourceId => $name) {
            $key = ['name' => $name, 'context_type' => $this->teamType];
            $this->teamCopyIds[$sourceId] = $this->upsertDefinition('role', $key, []);
        }

        return $count;
    }

    /**
     * @param  'role'|'permission'  $kind
     * @param  array<string,mixed>  $key
     * @param  array<string,mixed>  $values
     */
    private function upsertDefinition(string $kind, array $key, array $values): int|string
    {
        $table = $this->connection->table($this->options->targetTables[$kind.'s']);
        (clone $table)->updateOrInsert($key, function (bool $exists) use ($kind, $key, $values, $table): array {
            if ($exists || isset($key['id'])) {
                return $values;
            }
            $type = config('pbac.keys.primary_key_type', 'id');
            if ($type === 'uuid' || $type === 'ulid') {
                /** @var class-string<Model> $class */
                $class = config('pbac.models.'.$kind);
                $model = new $class;
                $model->setUniqueIds();
                $values['id'] = $model->getKey() ?? ($type === 'uuid' ? (string) Str::uuid7() : (string) Str::ulid());
            } elseif ($kind === 'role' && $this->options->withTeams) {
                // A generated role must also avoid IDs of source roles merged out of the destination.
                $this->lastAllocatedRoleId ??= max((int) $table->max('id'),
                    (int) $this->connection->table($this->options->sourceTables['roles'])->max('id'));
                $values['id'] = ++$this->lastAllocatedRoleId;
            }

            return $values;
        });

        return $table->where($key)->value('id');
    }

    private function alignPostgresRoleSequence(): void
    {
        if ($this->connection->getDriverName() !== 'pgsql' || config('pbac.keys.primary_key_type', 'id') !== 'id') {
            return;
        }
        $table = $this->options->targetTables['roles'];
        $quoted = $this->connection->getQueryGrammar()->wrapTable($table);
        $sequence = $this->connection->scalar("SELECT pg_get_serial_sequence(?, 'id')", [$quoted]);
        if (! is_string($sequence)) {
            return;
        }
        $highest = (int) $this->connection->table($table)->max('id');
        $last = $this->connection->scalar('SELECT pg_sequence_last_value(?::regclass)', [$sequence]);
        if ($last === null || (int) $last < $highest) {
            // RESTART rolls back with the import, including failures at commit time.
            $next = $highest + 1;
            $this->connection->statement("ALTER SEQUENCE {$sequence} RESTART WITH {$next}");
        }
    }

    private function migrateRolePermissions(): int
    {
        $count = 0;

        $this->connection->table($this->options->sourceTables['role_has_permissions'])
            ->orderBy($this->options->sourceTables['role_has_permissions'].'.role_id')
            ->each(function (object $row) use (&$count): void {
                $roleId = $this->roleMap[$row->role_id]['id'] ?? null;
                $permissionId = $this->resolveTargetPermissionId($row->permission_id);

                if ($roleId === null || $permissionId === null) {
                    return;
                }

                $destinations = [$roleId];
                if (isset($this->teamCopyIds[$row->role_id])) {
                    $destinations[] = $this->teamCopyIds[$row->role_id];
                }
                foreach ($destinations as $destination) {
                    $this->importGrant($destination, $permissionId);
                }

                $count++;
            });

        return $count;
    }

    private function importGrant(int|string $roleId, int|string $permissionId): void
    {
        $key = [
            $this->options->targetColumns['role_pivot'] => $roleId,
            $this->options->targetColumns['permission_pivot'] => $permissionId,
            'target_type' => null,
            $this->options->targetColumns['target_morph'] => null,
        ];
        $table = $this->connection->table($this->options->targetTables['role_has_permissions']);
        $conditions = (clone $table)->where($key)->lockForUpdate()->pluck('condition');
        if ($conditions->contains(static fn (?string $value): bool => $value !== null)) {
            throw new RuntimeException("Role [{$roleId}] already grants permission [{$permissionId}] conditionally. Revoke that grant before importing.");
        }
        if ($conditions->isEmpty()) {
            $table->insert($key);
        }
    }

    private function migrateRoleAssignments(): int
    {
        $count = 0;

        $this->connection->table($this->options->sourceTables['model_has_roles'])
            ->orderBy('role_id')
            ->each(function (object $row) use (&$count): void {
                $roleId = $this->roleMap[$row->role_id]['id'] ?? null;

                if ($roleId === null) {
                    return;
                }

                $team = $this->roleMap[$row->role_id]['team'];
                $assignedTeam = $this->teamId($row);
                if ($team === null && $assignedTeam !== null) {
                    $team = $assignedTeam;
                    $roleId = $this->teamCopyIds[$row->role_id];
                } elseif ($assignedTeam !== null && (string) $assignedTeam !== (string) $team) {
                    throw new RuntimeException("Role [{$row->role_id}] and assignment have different team scopes.");
                }
                $this->connection->table($this->options->targetTables['model_has_roles'])->updateOrInsert([
                    'only_for_role_id' => null,
                    $this->options->targetColumns['role_pivot'] => $roleId,
                    'model_type' => $row->model_type,
                    'context_type' => $team === null ? null : $this->teamType,
                    'context_id' => $team,
                    $this->options->targetColumns['model_morph'] => $row->model_id,
                ]);

                $count++;
            });

        return $count;
    }

    private function shouldCollapseDirectPermissions(): bool
    {
        if (! $this->options->collapseDirectPermissions) {
            return false;
        }

        if ($this->options->sourceTables['model_has_permissions'] === '') {
            return false;
        }

        return $this->connection->getSchemaBuilder()->hasTable($this->options->sourceTables['model_has_permissions']);
    }

    private function directPermissions(): Builder
    {
        $rows = $this->connection->table($this->options->sourceTables['model_has_permissions'].' as m')
            ->join($this->options->sourceTables['permissions'].' as p', 'p.id', '=', 'm.permission_id');
        $this->applyGuardFilter($rows);

        return $rows;
    }

    /** @return list<string> */
    private function directRoleConflicts(): array
    {
        $holders = $this->directPermissions()->distinct()->select(['m.model_type', 'm.model_id'])
            ->addSelect($this->options->withTeams ? 'm.'.$this->options->teamColumn.' AS team_id' : $this->connection->raw('NULL AS team_id'));
        $nameExpression = in_array($this->connection->getDriverName(), ['mysql', 'mariadb', 'sqlsrv'], true)
            ? "CONCAT('user:', model_id, CASE WHEN team_id IS NULL THEN '' ELSE CONCAT(':team:', team_id) END)"
            : "'user:' || model_id || CASE WHEN team_id IS NULL THEN '' ELSE ':team:' || team_id END";
        $principals = $this->connection->query()->fromSub($holders, 'holders')->select('holders.*')->selectRaw($nameExpression.' AS role_name');
        $groupName = 'role_name COLLATE '.$this->roleNameCollation();
        $conflicts = $this->connection->query()->fromSub(clone $principals, 'principals')
            ->selectRaw($groupName.' AS name')->groupByRaw($groupName)->havingRaw('COUNT(*) > 1')->pluck('name')->all();
        $source = $this->connection->table($this->options->sourceTables['roles']);
        $this->applyGuardFilter($source);
        foreach ($principals->get() as $principal) {
            $name = $principal->role_name;
            $team = $principal->team_id;
            $type = $team === null ? null : $this->teamType;
            $definitions = (clone $source)->where($this->connection->raw($this->sourceNameExpression), $name)->get();
            if ($definitions->contains(fn (object $role): bool => ($this->teamId($role) === null) === ($team === null)
                || ($team !== null && isset($this->teamCopies[$role->id])))) {
                $conflicts[] = $name;

                continue;
            }

            $id = $this->connection->table($this->options->targetTables['roles'])
                ->where('context_type', $type)->where('name', $name)->value('id');
            if ($id === null) {
                continue;
            }
            $model = $this->options->targetColumns['model_morph'];
            $members = $this->connection->table($this->options->targetTables['model_has_roles'])
                ->where($this->options->targetColumns['role_pivot'], $id);
            $owner = ['model_type' => $principal->model_type, $model => $principal->model_id, 'context_type' => $type, 'context_id' => $team, 'only_for_role_id' => null];
            if ($members->count() !== 1 || ! $members->where($owner)->exists()) {
                $conflicts[] = $name;

                continue;
            }
            $expected = $this->directPermissions()->where('m.model_type', $principal->model_type)->where('m.model_id', $principal->model_id)
                ->when($this->options->withTeams, fn ($rows) => $rows->where('m.'.$this->options->teamColumn, $team))
                ->get(['p.name', 'p.guard_name'])->map(fn ($permission) => $this->prefixAbility($permission->name, $permission->guard_name))->all();
            $existing = $this->targetGrantNames($id);
            if ($existing === null || array_diff($existing, $expected) !== []) {
                $conflicts[] = $name;
            }
        }

        return array_values($conflicts);
    }

    private function collapseDirectPermissions(): int
    {
        $count = 0;
        $rolePivot = $this->options->targetColumns['role_pivot'];
        $modelMorph = $this->options->targetColumns['model_morph'];

        $this->directPermissions()->select('m.*')
            ->orderBy('m.model_id')
            ->each(function (object $row) use (&$count, $rolePivot, $modelMorph): void {
                $permissionId = $this->resolveTargetPermissionId($row->permission_id);

                if ($permissionId === null) {
                    return;
                }

                $team = $this->teamId($row);
                $type = $team === null ? null : $this->teamType;
                $roleName = 'user:'.$row->model_id.($team === null ? '' : ':team:'.$team);
                $unique = ['name' => $roleName, 'context_type' => $type];

                $now = $this->connection->raw('CURRENT_TIMESTAMP');
                $roleId = $this->upsertDefinition('role', $unique, ['created_at' => $now, 'updated_at' => $now]);

                $this->importGrant($roleId, $permissionId);

                $this->connection->table($this->options->targetTables['model_has_roles'])->updateOrInsert([
                    'only_for_role_id' => null,
                    $rolePivot => $roleId,
                    'model_type' => $row->model_type,
                    $modelMorph => $row->model_id,
                    'context_type' => $type,
                    'context_id' => $team,
                ]);

                $count++;
            });

        return $count;
    }

    private function resolveTargetPermissionId(int|string $sourceId): int|string|null
    {
        $row = $this->connection->table($this->options->sourceTables['permissions'])->where('id', $sourceId)->first();

        if ($row === null) {
            return null;
        }

        return $this->connection->table($this->options->targetTables['permissions'])
            ->where('name', $this->prefixAbility($row->name, $row->guard_name ?? null))
            ->value('id');
    }

    private function applyGuardFilter(Builder $query): void
    {
        if ($this->options->guardFilter !== null && $this->options->guardFilter !== '') {
            $query->where('guard_name', $this->options->guardFilter);
        }
    }

    private function prefixAbility(string $name, ?string $guard): string
    {
        if (! $this->options->guardPrefix || $guard === null || $guard === '') {
            return $name;
        }

        return $guard.':'.$name;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function withTimestamps(array $attributes, object $row): array
    {
        if (property_exists($row, 'created_at') && $row->created_at !== null) {
            $attributes['created_at'] = $row->created_at;
        }

        if (property_exists($row, 'updated_at') && $row->updated_at !== null) {
            $attributes['updated_at'] = $row->updated_at;
        }

        return $attributes;
    }

    private function emit(string $level, string $message): void
    {
        ($this->log)($level, $message);
    }
}

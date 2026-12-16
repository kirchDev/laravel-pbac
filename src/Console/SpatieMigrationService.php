<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use KirchDev\Pbac\Support\MorphKey;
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

    /** @var array<int|string,array<int|string,string>> Scoped copies of global roles, keyed by source role and team. */
    private array $teamCopies = [];

    /** @var array<int|string,array<int|string,int|string>> */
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
                $collapse = $this->shouldCollapseDirectPermissions();
                $this->validateTeamColumns($collapse);
                if (! $this->options->withTeams) {
                    $this->rejectScopedFlatImport($collapse);
                }
                if ($this->options->withTeams && $this->options->commit && $this->connection->getDriverName() === 'pgsql') {
                    // Hold off other inserts until the imported IDs and the allocator agree.
                    $table = $this->connection->getQueryGrammar()->wrapTable($this->options->targetTables['roles']);
                    $this->connection->statement("LOCK TABLE {$table} IN SHARE ROW EXCLUSIVE MODE");
                }
                $this->sourceNameExpression = $this->collatedSourceName();
                [$conflicts, $guardConflicts] = $this->planRoleImport();
                if ($collapse) {
                    $conflicts = [...$conflicts, ...$this->directRoleConflicts()];
                }
                if ($conflicts !== [] || $guardConflicts !== []) {
                    $message = 'Conflicting roles: '.implode(', ', array_unique([...$conflicts, ...$guardConflicts]));
                    if ($guardConflicts !== []) {
                        $message .= '. Use --guard to select one guard, --guard-prefix to prefix names, or --merge-guards to allow the merges.';
                    }

                    throw new RuntimeException($message);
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

    private function validateTeamColumns(bool $collapse): void
    {
        $schema = $this->connection->getSchemaBuilder();
        $team = $this->options->teamColumn;
        $columns = $this->options->sourceColumns;
        $keys = [
            'roles' => ['id', 'name', 'guard_name'],
            'model_has_roles' => [$columns['role_pivot'], 'model_type', $columns['model_morph']],
            'model_has_permissions' => [$columns['permission_pivot'], 'model_type', $columns['model_morph']],
        ];
        foreach ($keys as $source => $knownColumns) {
            $table = $this->options->sourceTables[$source];
            if ($source === 'model_has_permissions' && ($table === '' || ! $schema->hasTable($table))) {
                continue;
            }

            $required = $this->options->explicitTeamColumn
                || ($this->options->withTeams && ($source !== 'model_has_permissions' || $collapse));
            if ($required && ! in_array($team, $schema->getColumnListing($table), true)) {
                throw new RuntimeException("Team column [{$team}] does not exist on source table [{$table}]. Pass the source team column with --team-column.");
            }

            foreach ($schema->getIndexes($table) as $index) {
                if (! $index['primary'] && ! $index['unique']) {
                    continue;
                }
                $unknown = array_diff($index['columns'], [...$knownColumns, $team]);
                if ($unknown !== []) {
                    $names = implode(', ', $unknown);
                    throw new RuntimeException("Unresolved team column on source table [{$table}]. Key [{$index['name']}] includes [{$names}]. Pass the source team column with --team-column.");
                }
            }
        }
    }

    private function rejectScopedFlatImport(bool $collapse): void
    {
        $table = $this->options->sourceTables['roles'];
        $roles = $this->connection->table($table);
        $this->applyGuardFilter($roles);
        $this->rejectScopedRows($roles, $table, $this->options->teamColumn);

        $memberships = $this->sourceRoleReferences('model_has_roles');
        $this->applyGuardFilter($memberships, 'source_role.guard_name');
        $this->rejectScopedRows($memberships, $this->options->sourceTables['model_has_roles'], 'pivot.'.$this->options->teamColumn);

        if ($collapse) {
            $this->rejectScopedRows($this->directPermissions(), $this->options->sourceTables['model_has_permissions'], 'm.'.$this->options->teamColumn);
        }
    }

    private function rejectScopedRows(Builder $rows, string $table, string $column): void
    {
        if ($this->connection->getSchemaBuilder()->hasColumn($table, $this->options->teamColumn)
            && $rows->whereNotNull($column)->exists()) {
            throw new RuntimeException("Team-scoped rows in [{$table}] require --with-teams --team-model to preserve their scope.");
        }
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

    /** @return array{list<string>, list<string>} */
    private function planRoleImport(): array
    {
        $teamAssignments = collect();
        if ($this->options->withTeams) {
            $model = $this->options->teamModel ?? '';
            $class = Relation::getMorphedModel($model) ?? $model;
            if (! is_subclass_of($class, Model::class)) {
                throw new RuntimeException('Pass --team-model with the model class or morph alias of the team.');
            }
            $this->teamType = (new $class)->getMorphClass();
            $teamAssignments = $this->sourceRoleReferences('model_has_roles')
                ->whereNull('source_role.'.$this->options->teamColumn)->whereNotNull('pivot.'.$this->options->teamColumn)
                ->get(['source_role.id', 'pivot.'.$this->options->teamColumn.' as team'])->groupBy('id');
        }

        $source = $this->connection->table($this->options->sourceTables['roles']);
        $this->applyGuardFilter($source);
        $names = (clone $source)->selectRaw($this->sourceNameExpression.' AS import_name')
            ->distinct()->pluck('import_name');
        $this->teamCopies = [];
        $this->teamCopyIds = [];
        $conflicts = [];
        $guardConflicts = [];
        foreach ($names as $spelling) {
            $definitions = (clone $source)->where($this->connection->raw($this->sourceNameExpression), $spelling)
                ->orderBy('id')->get();
            if (! $this->options->withTeams) {
                if (! $this->options->mergeGuards) {
                    $guards = $definitions->pluck('guard_name')->map(fn ($guard) => (string) $guard)->uniqueStrict()->sort(SORT_STRING);
                    if ($guards->count() > 1) {
                        $guardNames = $guards->map(fn (string $guard) => $guard === '' ? '<none>' : $guard)->implode(', ');
                        $guardConflicts[] = $spelling.' (guards: '.$guardNames.')';
                    }
                }
                $destination = $this->connection->table($this->options->targetTables['roles'])->where('name', $spelling)->whereNull('context_type')->value('id');
                if ($destination !== null && ! $this->matchesSourceGrants($destination, $definitions->flatMap(fn ($row) => $this->sourceGrantIds($row->id))->all())) {
                    $conflicts[] = $spelling;
                }

                continue;
            }

            $byTeam = $definitions->groupBy(fn ($row) => $this->teamId($row) === null ? 'global' : 'team:'.$this->teamId($row));
            foreach ($byTeam as $copies) {
                $first = $copies->first();
                $name = $this->prefixAbility($first->name, $first->guard_name ?? null);
                $team = $this->teamId($first);
                $type = $team === null ? null : $this->teamType;
                $grants = $this->sourceGrantIds($first->id);
                if ($copies->count() > 1 && ($team === null || $copies->contains(fn ($row) => $grants !== $this->sourceGrantIds($row->id)))) {
                    $conflicts[] = $name;
                }
                $target = $this->connection->table($this->options->targetTables['roles']);
                $byId = (clone $target)->where('id', $first->id)->exists();
                $byName = $target->where('name', $name)->where('context_type', $type)->where('context_id', $team === null ? null : (string) $team)->value('id');
                if ((($byId || $byName !== null) && (string) $byName !== (string) $first->id)
                    || ($byName !== null && ! $this->matchesSourceGrants($byName, $grants))) {
                    $conflicts[] = $name;
                }

                if ($team === null) {
                    foreach ($teamAssignments->get($first->id, collect())->pluck('team')->uniqueStrict() as $assignedTeam) {
                        $this->teamCopies[$first->id][$assignedTeam] = $name;
                        $typed = $byTeam->get('team:'.$assignedTeam)?->first();
                        $existing = $this->connection->table($this->options->targetTables['roles'])
                            ->where('name', $name)->where('context_type', $this->teamType)->where('context_id', (string) $assignedTeam)->value('id');
                        if (($typed !== null && $grants !== $this->sourceGrantIds($typed->id))
                            || ($existing !== null && ! $this->matchesSourceGrants($existing, $grants))) {
                            $conflicts[] = $name.' (team '.$assignedTeam.')';
                        }
                    }
                }

                foreach ($copies as $copy) {
                    $this->roleMap[$copy->id] = ['id' => $first->id, 'team' => $team];
                }
            }
        }

        return [$conflicts, $guardConflicts];
    }

    /** @return literal-string */
    private function collatedSourceName(): string
    {
        $driver = $this->connection->getDriverName();
        $name = 'name';
        if ($this->options->guardPrefix) {
            $prefixed = in_array($driver, ['mysql', 'mariadb'], true)
                ? "CONCAT(guard_name, ':', name)"
                : "guard_name || ':' || name";
            $name = "CASE WHEN guard_name IS NULL OR guard_name = '' THEN name ELSE {$prefixed} END";
        }

        return $this->collateRoleName($name);
    }

    /**
     * @param  literal-string  $name
     * @return literal-string
     */
    private function collateRoleName(string $name): string
    {
        $table = $this->options->targetTables['roles'];
        $driver = $this->connection->getDriverName();
        $grammar = $this->connection->getQueryGrammar();
        if ($driver === 'pgsql') {
            // regcollation renders the column's exact, SQL-quoted collation identifier.
            $collation = $this->connection->scalar("SELECT attcollation::regcollation::text FROM pg_attribute WHERE attrelid = ?::regclass AND attname = 'name'", [$grammar->wrapTable($table)]);
        } else {
            $column = $this->connection->getSchemaBuilder()->getColumn($table, 'name');
            $native = $column['collation'] ?? 'binary';
            $collation = $grammar->wrap($native);
            if ($this->connection instanceof MySqlConnection) {
                /** @var literal-string $charset */
                $charset = $grammar->wrap(explode('_', $native, 2)[0]);
                $name = "CONVERT({$name} USING {$charset})";
            }
        }

        // The catalog or query grammar has already quoted this SQL identifier.
        /** @var literal-string $collation */
        return "({$name}) COLLATE {$collation}";
    }

    private function teamId(object $row): int|string|null
    {
        return $this->options->withTeams ? ($row->{$this->options->teamColumn} ?? null) : null;
    }

    /** @param 'role_has_permissions'|'model_has_roles' $table */
    private function sourceRoleReferences(string $table): Builder
    {
        // Resolve through the parent column's equality before indexing IDs in PHP.
        return $this->connection->table($this->options->sourceTables[$table].' as pivot')
            ->join($this->options->sourceTables['roles'].' as source_role', 'source_role.id', '=', 'pivot.'.$this->options->sourceColumns['role_pivot']);
    }

    /** @return array<int,string> */
    private function sourceGrantIds(int|string $roleId): array
    {
        return $this->sourceRoleReferences('role_has_permissions')
            ->join($this->options->sourceTables['permissions'].' as permission', 'permission.id', '=', 'pivot.'.$this->options->sourceColumns['permission_pivot'])
            ->where('source_role.id', $roleId)->pluck('permission.id')
            ->map(static fn ($id): string => (string) $id)->uniqueStrict()->sort(SORT_STRING)->values()->all();
    }

    /** @param array<int,string> $sourceIds */
    private function matchesSourceGrants(int|string $roleId, array $sourceIds, bool $allowNew = false): bool
    {
        $columns = $this->options->targetColumns;
        $actual = [];
        foreach ($this->connection->table($this->options->targetTables['role_has_permissions'])
            ->where($columns['role_pivot'], $roleId)->get() as $grant) {
            if ($grant->target_type !== null || $grant->{$columns['target_morph']} !== null || $grant->condition !== null) {
                return false;
            }
            $actual[] = (string) $grant->{$columns['permission_pivot']};
        }

        // Source and destination IDs may differ. Resolve through the destination's name collation.
        $expected = [];
        foreach ($sourceIds as $sourceId) {
            $id = $this->resolveTargetPermissionId($sourceId);
            if ($id === null && ! $allowNew) {
                return false;
            }
            if ($id !== null) {
                $expected[] = (string) $id;
            }
        }

        return array_diff($actual, $expected) === [] && ($allowNew || array_diff($expected, $actual) === []);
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
                $key['context_id'] = $mapping['team'] === null ? null : (string) $mapping['team'];
                $key['id'] = $mapping['id'];
            }
            $id = $this->upsertDefinition('role', $key, $values);
            if (! $this->options->withTeams) {
                $this->roleMap[$row->id] = ['id' => $id, 'team' => null];
            }
        });

        foreach ($this->teamCopies as $sourceId => $teams) {
            foreach ($teams as $team => $name) {
                $key = ['name' => $name, 'context_type' => $this->teamType, 'context_id' => (string) $team];
                $this->teamCopyIds[$sourceId][$team] = $this->upsertDefinition('role', $key, []);
            }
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
        $rolePivot = 'pivot.'.$this->options->sourceColumns['role_pivot'];
        $permissionPivot = 'pivot.'.$this->options->sourceColumns['permission_pivot'];

        $this->sourceRoleReferences('role_has_permissions')
            ->select('source_role.id as role_id', $permissionPivot.' as permission_id')
            ->orderBy($rolePivot)->orderBy($permissionPivot)
            ->each(function (object $row) use (&$count): void {
                $roleId = $this->roleMap[$row->role_id]['id'] ?? null;
                $permissionId = $this->resolveTargetPermissionId($row->permission_id);

                if ($roleId === null || $permissionId === null) {
                    return;
                }

                $destinations = [$roleId, ...array_values($this->teamCopyIds[$row->role_id] ?? [])];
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

        $rows = $this->sourceRoleReferences('model_has_roles')->select('pivot.*', 'source_role.id as source_role_id')
            ->orderBy('pivot.'.$this->options->sourceColumns['role_pivot']);
        $this->orderBySourceModel($rows, 'model_has_roles', 'pivot');
        $rows->each(function (object $row) use (&$count): void {
            $roleId = $this->roleMap[$row->source_role_id]['id'] ?? null;

            if ($roleId === null) {
                return;
            }

            $modelId = $this->validatedHolderKey($row->{$this->options->sourceColumns['model_morph']}, 'model_has_roles', $row->source_role_id);
            $team = $this->roleMap[$row->source_role_id]['team'];
            $assignedTeam = $this->teamId($row);
            if ($team === null && $assignedTeam !== null) {
                $roleId = $this->teamCopyIds[$row->source_role_id][$assignedTeam];
            } elseif ($assignedTeam !== null && (string) $assignedTeam !== (string) $team) {
                throw new RuntimeException("Role [{$row->source_role_id}] and assignment have different team scopes.");
            }
            $this->connection->table($this->options->targetTables['model_has_roles'])->updateOrInsert([
                'only_for_role_id' => null,
                $this->options->targetColumns['role_pivot'] => $roleId,
                'model_type' => $row->model_type,
                $this->options->targetColumns['model_morph'] => $modelId,
            ]);

            $count++;
        });

        return $count;
    }

    /** @param 'model_has_roles'|'model_has_permissions' $source */
    private function orderBySourceModel(Builder $rows, string $source, string $alias): void
    {
        $rows->orderBy($alias.'.model_type')->orderBy($alias.'.'.$this->options->sourceColumns['model_morph']);
        // A team-enabled source still needs its whole pivot key when importing without team scoping.
        $team = $this->options->teamColumn;
        if ($this->connection->getSchemaBuilder()->hasColumn($this->options->sourceTables[$source], $team)) {
            $rows->orderBy($alias.'.'.$team);
        }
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
            ->join($this->options->sourceTables['permissions'].' as p', 'p.id', '=', 'm.'.$this->options->sourceColumns['permission_pivot']);
        $this->applyGuardFilter($rows);

        return $rows;
    }

    /** @return literal-string */
    private function sourceIdentity(string $column): string
    {
        /** @var literal-string $key */
        $key = $this->connection->getQueryGrammar()->wrap('m.'.$column);

        if ($this->connection instanceof MySqlConnection) {
            return "BINARY CONVERT({$key} USING utf8mb4)";
        }

        return match ($this->connection->getDriverName()) {
            'pgsql' => "CAST({$key} AS TEXT) COLLATE \"C\"",
            default => "CAST({$key} AS TEXT) COLLATE BINARY",
        };
    }

    /** @return list<string> */
    private function directRoleConflicts(): array
    {
        $modelType = $this->sourceIdentity('model_type');
        $modelId = $this->sourceIdentity($this->options->sourceColumns['model_morph']);
        $teamId = $this->options->withTeams ? $this->sourceIdentity($this->options->teamColumn) : 'NULL';
        $holders = $this->directPermissions()->distinct()->selectRaw("{$modelType} AS model_type, {$modelId} AS model_id, {$teamId} AS team_id");
        $nameExpression = in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)
            ? "CONCAT('user:', model_id, CASE WHEN team_id IS NULL THEN '' ELSE CONCAT(':team:', team_id) END)"
            : "'user:' || model_id || CASE WHEN team_id IS NULL THEN '' ELSE ':team:' || team_id END";
        $principals = $this->connection->query()->fromSub($holders, 'holders')->select('holders.*')->selectRaw($nameExpression.' AS role_name');
        $groupName = $this->collateRoleName('role_name');
        $conflicts = $this->connection->query()->fromSub(clone $principals, 'principals')
            ->selectRaw($groupName.' AS name')->groupByRaw($groupName.', team_id')->havingRaw('COUNT(*) > 1')->pluck('name')->all();
        $source = $this->connection->table($this->options->sourceTables['roles']);
        $this->applyGuardFilter($source);
        foreach ($principals->get() as $principal) {
            $name = $principal->role_name;
            $holderId = $this->validatedHolderKey($principal->model_id, 'model_has_permissions', $name);
            $team = $principal->team_id;
            $type = $team === null ? null : $this->teamType;
            $definitions = (clone $source)->where($this->connection->raw($this->sourceNameExpression), $name)->get();
            if ($definitions->contains(fn (object $role): bool => ($this->teamId($role) === null ? null : (string) $this->teamId($role)) === ($team === null ? null : (string) $team)
                || ($team !== null && isset($this->teamCopies[$role->id][$team])))) {
                $conflicts[] = $name;

                continue;
            }

            $id = $this->connection->table($this->options->targetTables['roles'])
                ->where('context_type', $type)->where('context_id', $team === null ? null : (string) $team)->where('name', $name)->value('id');
            if ($id === null) {
                continue;
            }
            $model = $this->options->targetColumns['model_morph'];
            $members = $this->connection->table($this->options->targetTables['model_has_roles'])
                ->where($this->options->targetColumns['role_pivot'], $id);
            $owner = ['model_type' => $principal->model_type, $model => $holderId, 'only_for_role_id' => null];
            if ($members->count() !== 1 || ! $members->where($owner)->exists()) {
                $conflicts[] = $name;

                continue;
            }
            $expected = $this->directPermissions()->where($this->connection->raw($modelType), $principal->model_type)
                ->where($this->connection->raw($modelId), $principal->model_id)
                ->when($this->options->withTeams, fn ($rows) => $rows->where($this->connection->raw($teamId), $team))
                ->pluck('p.id')->map(static fn ($id): string => (string) $id)->values()->all();
            if (! $this->matchesSourceGrants($id, $expected, allowNew: true)) {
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

        $sourcePermissionPivot = $this->options->sourceColumns['permission_pivot'];
        $sourceModelMorph = $this->options->sourceColumns['model_morph'];
        $rows = $this->directPermissions()->select('m.*')->orderBy('m.'.$sourcePermissionPivot);
        $this->orderBySourceModel($rows, 'model_has_permissions', 'm');
        $rows->each(function (object $row) use (&$count, $rolePivot, $modelMorph, $sourcePermissionPivot, $sourceModelMorph): void {
            $permissionId = $this->resolveTargetPermissionId($row->{$sourcePermissionPivot});

            if ($permissionId === null) {
                return;
            }

            $team = $this->teamId($row);
            $type = $team === null ? null : $this->teamType;
            $modelId = $this->validatedHolderKey($row->{$sourceModelMorph}, 'model_has_permissions', $row->{$sourcePermissionPivot});
            $roleName = 'user:'.$modelId.($team === null ? '' : ':team:'.$team);
            $unique = ['name' => $roleName, 'context_type' => $type, 'context_id' => $team === null ? null : (string) $team];

            $now = $this->connection->raw('CURRENT_TIMESTAMP');
            $roleId = $this->upsertDefinition('role', $unique, ['created_at' => $now, 'updated_at' => $now]);

            $this->importGrant($roleId, $permissionId);

            $this->connection->table($this->options->targetTables['model_has_roles'])->updateOrInsert([
                'only_for_role_id' => null,
                $rolePivot => $roleId,
                'model_type' => $row->model_type,
                $modelMorph => $modelId,
            ]);

            $count++;
        });

        return $count;
    }

    /** @param 'model_has_roles'|'model_has_permissions' $source */
    private function validatedHolderKey(mixed $id, string $source, int|string $reference): int|string
    {
        if ((! is_int($id) && ! is_string($id)) || ! MorphKey::fitsHolder($id, $this->connection)) {
            $key = var_export($id, true);

            throw new RuntimeException("PBAC holder key {$key} in source table [{$this->options->sourceTables[$source]}], reference [{$reference}], cannot be stored exactly.");
        }

        return $id;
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

    private function applyGuardFilter(Builder $query, string $column = 'guard_name'): void
    {
        if ($this->options->guardFilter !== null && $this->options->guardFilter !== '') {
            $query->where($column, $this->options->guardFilter);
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

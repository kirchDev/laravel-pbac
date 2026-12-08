<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Console;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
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
                if ($this->options->withTeams) {
                    $this->planTeamImport();
                }
                $stats['permissions'] = $this->migratePermissions();
                $stats['roles'] = $this->migrateRoles();
                $stats['role_permissions'] = $this->migrateRolePermissions();
                $stats['role_assignments'] = $this->migrateRoleAssignments();

                if ($this->shouldCollapseDirectPermissions()) {
                    $stats['direct_permissions'] = $this->collapseDirectPermissions();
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
            $this->connection->table($this->options->targetTables['permissions'])->updateOrInsert(
                ['name' => $this->prefixAbility($row->name, $row->guard_name ?? null)],
                $this->withTimestamps([], $row),
            );

            $count++;
        });

        return $count;
    }

    private function planTeamImport(): void
    {
        $model = $this->options->teamModel ?? '';
        $class = Relation::getMorphedModel($model) ?? $model;
        if (! is_subclass_of($class, Model::class)) {
            throw new RuntimeException('Pass --team-model with the model class or morph alias of the team.');
        }
        $this->teamType = (new $class)->getMorphClass();

        $source = $this->connection->table($this->options->sourceTables['roles']);
        $this->applyGuardFilter($source);
        $groups = $source->orderBy('id')->get()->groupBy(fn (object $row): string => json_encode(
            [$this->teamId($row) === null, $this->prefixAbility($row->name, $row->guard_name ?? null)], JSON_THROW_ON_ERROR
        ));
        $conflicts = [];
        foreach ($groups as $copies) {
            $first = $copies->first();
            $name = $this->prefixAbility($first->name, $first->guard_name ?? null);
            $type = $this->teamId($first) === null ? null : $this->teamType;
            if ($copies->count() > 1 && ($type === null || $copies->map(fn (object $row): array => $this->sourceGrantNames($row->id))->uniqueStrict()->count() > 1)) {
                $conflicts[] = $name;
            }
            $target = $this->connection->table($this->options->targetTables['roles']);
            $byId = (clone $target)->where('id', $first->id)->first(['name', 'context_type']);
            $byName = $target->where('name', $name)->where('context_type', $type)->value('id');
            if (($byId !== null && ($byId->name !== $name || $byId->context_type !== $type))
                || ($byName !== null && (string) $byName !== (string) $first->id)) {
                $conflicts[] = $name;
            }

            foreach ($copies as $copy) {
                $this->roleMap[$copy->id] = ['id' => $first->id, 'team' => $this->teamId($copy)];
            }
        }
        if ($conflicts !== []) {
            throw new RuntimeException('Conflicting roles: '.implode(', ', array_unique($conflicts)));
        }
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

    private function migrateRoles(): int
    {
        $count = 0;
        $query = $this->connection->table($this->options->sourceTables['roles']);
        $target = $this->connection->table($this->options->targetTables['roles']);
        $this->applyGuardFilter($query);

        $query->orderBy('id')->each(function (object $row) use (&$count, $target): void {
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
            (clone $target)->updateOrInsert($key, $values);
            if (! $this->options->withTeams) {
                $this->roleMap[$row->id] = ['id' => (clone $target)->where($key)->value('id'), 'team' => null];
            }
        });

        if ($this->options->withTeams && $count > 0 && $this->connection->getDriverName() === 'pgsql') {
            // Explicit source IDs do not advance a PostgreSQL identity sequence.
            $table = $this->connection->getQueryGrammar()->wrapTable($this->options->targetTables['roles']);
            $seq = $this->connection->scalar("SELECT pg_get_serial_sequence(?, 'id')", [$table]);
            if (is_string($seq)) {
                $this->connection->select('SELECT setval(?::regclass, GREATEST(?, pg_sequence_last_value(?::regclass)), true)', [$seq, $target->max('id'), $seq]);
            }
        }

        return $count;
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

                $this->connection->table($this->options->targetTables['role_has_permissions'])->updateOrInsert([
                    $this->options->targetColumns['role_pivot'] => $roleId,
                    $this->options->targetColumns['permission_pivot'] => $permissionId,
                    'target_type' => null,
                    $this->options->targetColumns['target_morph'] => null,
                ]);

                $count++;
            });

        return $count;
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
                if ($assignedTeam !== null && (string) $assignedTeam !== (string) $team) {
                    throw new RuntimeException("Role [{$row->role_id}] and assignment have different team scopes.");
                }
                $this->connection->table($this->options->targetTables['model_has_roles'])->updateOrInsert([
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

    private function collapseDirectPermissions(): int
    {
        $count = 0;
        $rolePivot = $this->options->targetColumns['role_pivot'];
        $permissionPivot = $this->options->targetColumns['permission_pivot'];
        $modelMorph = $this->options->targetColumns['model_morph'];
        $targetMorph = $this->options->targetColumns['target_morph'];

        $this->connection->table($this->options->sourceTables['model_has_permissions'])
            ->orderBy('model_id')
            ->each(function (object $row) use (&$count, $rolePivot, $permissionPivot, $modelMorph, $targetMorph): void {
                $permissionId = $this->resolveTargetPermissionId($row->permission_id);

                if ($permissionId === null) {
                    return;
                }

                $team = $this->teamId($row);
                $type = $team === null ? null : $this->teamType;
                $roleName = 'user:'.$row->model_id.($team === null ? '' : ':team:'.$team);
                $unique = ['name' => $roleName, 'context_type' => $type];

                $now = $this->connection->raw('CURRENT_TIMESTAMP');
                $this->connection->table($this->options->targetTables['roles'])->updateOrInsert(
                    $unique,
                    ['created_at' => $now, 'updated_at' => $now],
                );

                $roleId = $this->connection->table($this->options->targetTables['roles'])
                    ->where($unique)
                    ->value('id');

                if ($roleId === null) {
                    return;
                }

                $this->connection->table($this->options->targetTables['role_has_permissions'])->updateOrInsert([
                    $rolePivot => $roleId,
                    $permissionPivot => $permissionId,
                    'target_type' => null,
                    $targetMorph => null,
                ]);

                $this->connection->table($this->options->targetTables['model_has_roles'])->updateOrInsert([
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

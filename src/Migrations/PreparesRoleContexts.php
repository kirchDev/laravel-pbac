<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Migrations;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** @internal Shared by the published context schema and organisation upgrade migrations. */
trait PreparesRoleContexts
{
    public function up(): void
    {
        $connection = DB::connection();
        if ($connection instanceof SQLiteConnection) {
            // Laravel does not wrap SQLite schema migrations in a transaction.
            $connection->transaction($this->migrateRoleContexts(...));
        } else {
            $this->migrateRoleContexts();
        }
    }

    private function ensureLegacyColumnCanBeRemoved(?string $scope): void
    {
        $connection = DB::connection();
        if ($scope !== null && $connection instanceof SQLiteConnection && version_compare($connection->getServerVersion(), '3.35', '<')) {
            throw new RuntimeException('Upgrade SQLite to 3.35 or later before removing the legacy organisation column.');
        }
    }

    private function sameColumn(string $stored, string $requested): bool
    {
        return $stored === $requested || (DB::getDriverName() !== 'pgsql' && strcasecmp($stored, $requested) === 0);
    }

    private function columnNamed(string $table, string $requested): ?string
    {
        // Laravel's hasColumn folds case even for quoted PostgreSQL identifiers.
        foreach (Schema::getColumnListing($table) as $stored) {
            if ($this->sameColumn($stored, $requested)) {
                return $stored;
            }
        }

        return null;
    }

    private function indexedOrganisationColumn(string $roles, string $name = 'roles_organisation_foreign_key_index'): ?string
    {
        foreach (Schema::getIndexes($roles) as $index) {
            if ($index['name'] === $name) {
                return $index['columns'][0];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function unindexedLegacyColumns(string $roles): array
    {
        foreach (Schema::getIndexes($roles) as $index) {
            if ($index['unique'] && (
                ($index['name'] === 'roles_name_unique' && $index['columns'] === ['name'])
                || ($index['name'] === 'roles_name_context_unique' && $index['columns'] === ['name', 'context_type'])
            )) {
                return [];
            }
        }

        // Old 005 could drop every legacy index before converting the assignments.
        // A reused discriminator or generated column preceded name in the 0.7 schema.
        $candidates = [];
        $beforeName = true;
        foreach (Schema::getColumnListing($roles) as $column) {
            if ($column === 'name') {
                $beforeName = false;
            }
            if (in_array($column, ['id', 'name', 'created_at', 'updated_at'], true)) {
                continue;
            }
            if ($beforeName || (! $this->sameColumn($column, 'context_type') && ! $this->sameColumn($column, 'pbac_global'))) {
                $candidates[] = $column;
            }
        }

        return $candidates;
    }

    /** @return list<string> */
    private function conflictingGlobalNames(string $roles, ?string $scope): array
    {
        /** @var list<string> $names */
        $names = DB::table($roles)->useWritePdo()->when($scope !== null, fn ($q) => $q->whereNull($scope))
            ->when($this->columnNamed($roles, 'context_type') !== null, fn ($q) => $q->whereNull('context_type'))
            ->groupBy('name')->havingRaw('COUNT(*) > 1')->pluck('name')->all();

        return $names;
    }

    private function prepareContextColumns(string $roles, string $assignments, string $role): void
    {
        // A failed MySQL DDL operation may leave earlier schema changes committed.
        // Each step also accepts an already-converted column or index on retry.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            && ! Schema::hasIndex($assignments, 'model_has_roles_role_index')) {
            Schema::table($assignments, fn (Blueprint $table) => $table->index($role, 'model_has_roles_role_index'));
        }
        if (Schema::hasIndex($assignments, 'model_has_roles_role_model_unique')) {
            Schema::table($assignments, fn (Blueprint $table) => $table->dropUnique('model_has_roles_role_model_unique'));
        }
        if ($this->columnNamed($roles, 'context_type') === null) {
            Schema::table($roles, fn (Blueprint $table) => $table->string('context_type')->nullable());
        }
        if ($this->columnNamed($assignments, 'context_type') === null) {
            Schema::table($assignments, fn (Blueprint $table) => $table->string('context_type')->nullable());
        }
        if ($this->columnNamed($assignments, 'context_id') === null) {
            Schema::table($assignments, fn (Blueprint $table) => $table->string('context_id', 191)->nullable());
        }
    }

    private function prepareLegacyRoleScope(string $roles, string $scope): string
    {
        if (! $this->sameColumn($scope, 'context_type')) {
            // Restore the discovery index after an interrupted old 005 so retries still recognise the key.
            if (! Schema::hasIndex($roles, 'roles_organisation_foreign_key_index') && ! Schema::hasIndex($roles, 'roles_legacy_context_type_index')) {
                Schema::table($roles, fn (Blueprint $table) => $table->index($scope, 'roles_organisation_foreign_key_index'));
            }

            return $scope;
        }
        // The index follows the rename, including when InnoDB commits it before an interruption.
        if (! Schema::hasIndex($roles, 'roles_legacy_context_type_index')) {
            Schema::table($roles, fn (Blueprint $table) => $table->index($scope, 'roles_legacy_context_type_index'));
        }
        $temporary = 'pbac_legacy_context_type';
        for ($suffix = 1; $this->columnNamed($roles, $temporary) !== null; $suffix++) {
            $temporary = 'pbac_legacy_context_type_'.$suffix;
        }
        Schema::table($roles, fn (Blueprint $table) => $table->renameColumn($scope, $temporary));

        return $temporary;
    }

    private function finishRoleScope(string $roles, ?string $scope): void
    {
        // Keep evidence of the converted namespace before InnoDB commits the old key's removal.
        if (! Schema::hasIndex($roles, 'roles_name_context_unique')) {
            Schema::table($roles, fn (Blueprint $table) => $table->unique(['name', 'context_type'], 'roles_name_context_unique'));
        }
        if ($scope === null) {
            return;
        }

        $connection = DB::connection();
        foreach (Schema::getIndexes($roles) as $index) {
            // InnoDB drops these indexes with their column, keeping the key discoverable across DDL commits.
            if ($connection instanceof MySqlConnection && $index['columns'] === [$scope]) {
                continue;
            }
            if (in_array($scope, $index['columns'], true) || $index['name'] === 'roles_global_name_unique') {
                Schema::table($roles, fn (Blueprint $table) => $table->dropIndex($index['name']));
            }
        }
        Schema::table($roles, fn (Blueprint $table) => $table->dropColumn($scope));
    }
}

<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Migrations;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use RuntimeException;

/** @internal Shared by the published context schema and organisation upgrade migrations. */
trait PreparesRoleContexts
{
    use UsesPbacConnection;

    public function up(): void
    {
        $connection = $this->database();
        if ($connection instanceof SQLiteConnection) {
            // Laravel does not wrap SQLite schema migrations in a transaction.
            $connection->transaction($this->migrateRoleContexts(...));
        } else {
            $this->migrateRoleContexts();
        }
    }

    private function ensureLegacyColumnCanBeRemoved(?string $scope): void
    {
        $connection = $this->database();
        if ($scope !== null && $connection instanceof SQLiteConnection && version_compare($connection->getServerVersion(), '3.35', '<')) {
            throw new RuntimeException('Upgrade SQLite to 3.35 or later before removing the legacy organisation column.');
        }
    }

    private function sameColumn(string $stored, string $requested): bool
    {
        return $stored === $requested || ($this->database()->getDriverName() !== 'pgsql' && strcasecmp($stored, $requested) === 0);
    }

    private function columnNamed(string $table, string $requested): ?string
    {
        // Laravel's hasColumn folds case even for quoted PostgreSQL identifiers.
        foreach ($this->schema()->getColumnListing($table) as $stored) {
            if ($this->sameColumn($stored, $requested)) {
                return $stored;
            }
        }

        return null;
    }

    private function indexedOrganisationColumn(string $roles, string $name = 'roles_organisation_foreign_key_index'): ?string
    {
        foreach ($this->schema()->getIndexes($roles) as $index) {
            if ($index['name'] === $name) {
                return $index['columns'][0];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function unindexedLegacyColumns(string $roles): array
    {
        foreach ($this->schema()->getIndexes($roles) as $index) {
            if ($index['unique'] && (
                ($index['name'] === 'roles_name_unique' && $index['columns'] === ['name'])
                || ($index['name'] === 'roles_name_context_unique' && $index['columns'] === ['name', 'context_type', 'context_id'])
            )) {
                return [];
            }
        }

        // Old 005 could drop every legacy index before converting the assignments.
        // A reused discriminator or generated column preceded name in the 0.7 schema.
        $candidates = [];
        $beforeName = true;
        foreach ($this->schema()->getColumnListing($roles) as $column) {
            if ($column === 'name') {
                $beforeName = false;
            }
            if (in_array($column, ['id', 'name', 'created_at', 'updated_at'], true)) {
                continue;
            }
            if ($beforeName || (! $this->sameColumn($column, 'context_type') && ! $this->sameColumn($column, 'context_id') && ! $this->sameColumn($column, 'pbac_global'))) {
                $candidates[] = $column;
            }
        }

        return $candidates;
    }

    /** @return list<string> */
    private function conflictingGlobalNames(string $roles, ?string $scope): array
    {
        /** @var list<string> $names */
        $names = $this->database()->table($roles)->useWritePdo()->when($scope !== null, fn ($q) => $q->whereNull($scope))
            ->when($this->columnNamed($roles, 'context_type') !== null, fn ($q) => $q->whereNull('context_type'))
            ->groupBy('name')->havingRaw('COUNT(*) > 1')->pluck('name')->all();

        return $names;
    }

    private function addRoleContext(string $roles): void
    {
        $connection = $this->database();
        $table = $connection->getQueryGrammar()->wrapTable($roles);
        $morphType = $connection instanceof SQLiteConnection ? 'VARCHAR' : 'VARCHAR(255)';
        $contextId = 'VARCHAR(191)';
        if ($connection instanceof MySqlConnection) {
            if (! $connection->isMaria() && version_compare($connection->getServerVersion(), '8.0.17', '<')) {
                $morphType = 'VARBINARY(1020)';
                $contextId = 'VARBINARY(764)';
            } else {
                $collation = $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
                $morphType .= ' COLLATE '.$collation;
                $contextId .= ' COLLATE '.$collation;
            }
        }
        if ($this->columnNamed($roles, 'context_type') === null) {
            $this->database()->statement("ALTER TABLE {$table} ADD COLUMN context_type {$morphType} NULL");
        }
        if ($this->columnNamed($roles, 'context_id') === null) {
            // SQLite supports this cross-column check on ADD COLUMN; InnoDB requires a table check.
            $check = ($connection instanceof SQLiteConnection ? '' : ', ADD').' CHECK ((context_type IS NULL) = (context_id IS NULL))';
            $this->database()->statement("ALTER TABLE {$table} ADD COLUMN context_id {$contextId} NULL{$check}");
        }
    }

    private function relocatedScope(string $roles, string $key): ?string
    {
        return $this->indexedOrganisationColumn($roles, "roles_legacy_{$key}_index");
    }

    private function prepareLegacyRoleScope(string $roles, string $scope): string
    {
        $reserved = null;
        foreach (['context_type', 'context_id'] as $name) {
            if ($this->sameColumn($scope, $name)) {
                $reserved = $name;
                break;
            }
        }
        if ($reserved === null) {
            // Restore the discovery index after an interrupted old 005 so retries still recognise the key.
            if ($this->indexedOrganisationColumn($roles) === null && $this->relocatedScope($roles, 'context_type') === null && $this->relocatedScope($roles, 'context_id') === null) {
                $this->schema()->table($roles, fn (Blueprint $table) => $table->index($scope, 'roles_organisation_foreign_key_index'));
            }

            return $scope;
        }
        // The index follows the rename, including when InnoDB commits it before an interruption.
        if ($this->relocatedScope($roles, $reserved) === null) {
            $this->schema()->table($roles, fn (Blueprint $table) => $table->index($scope, "roles_legacy_{$reserved}_index"));
        }
        $temporary = 'pbac_legacy_'.$reserved;
        for ($suffix = 1; $this->columnNamed($roles, $temporary) !== null; $suffix++) {
            $temporary = 'pbac_legacy_'.$reserved.'_'.$suffix;
        }
        $this->schema()->table($roles, fn (Blueprint $table) => $table->renameColumn($scope, $temporary));

        return $temporary;
    }

    private function finishRoleScope(string $roles, ?string $scope): void
    {
        // Keep evidence of the converted namespace before InnoDB commits the old key's removal.
        if (! $this->schema()->hasIndex($roles, 'roles_name_context_unique')) {
            $this->schema()->table($roles, fn (Blueprint $table) => $table->unique(['name', 'context_type', 'context_id'], 'roles_name_context_unique'));
        }
        if ($scope === null) {
            return;
        }

        $connection = $this->database();
        foreach ($this->schema()->getIndexes($roles) as $index) {
            // InnoDB drops these indexes with their column, keeping the key discoverable across DDL commits.
            if ($connection instanceof MySqlConnection && $index['columns'] === [$scope]) {
                continue;
            }
            if (in_array($scope, $index['columns'], true) || $index['name'] === 'roles_global_name_unique') {
                $this->schema()->table($roles, fn (Blueprint $table) => $table->dropIndex($index['name']));
            }
        }
        $this->schema()->table($roles, fn (Blueprint $table) => $table->dropColumn($scope));
    }
}

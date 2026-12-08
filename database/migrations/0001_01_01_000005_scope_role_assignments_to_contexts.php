<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Migrations\PreparesRoleContexts;

return new class extends Migration
{
    use PreparesRoleContexts;

    private function migrateRoleContexts(): void
    {
        $roles = config('pbac.table_names.roles', 'roles');
        $assignments = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $role = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $model = config('pbac.column_names.model_morph_key', 'model_id');

        $scope = $this->indexedOrganisationColumn($roles, 'roles_legacy_context_type_index') ?? $this->indexedOrganisationColumn($roles);
        $this->ensureLegacyColumnCanBeRemoved($scope);
        if ($scope === null && $this->unindexedLegacyColumns($roles) !== []) {
            throw new RuntimeException('An earlier migration may have removed the organisation index. Publish pbac-organisation-upgrade, set legacyScopeColumn and legacyContextModel in its migration, then rerun migrate.');
        }
        if ($scope !== null && DB::table($roles)->useWritePdo()->whereNotNull($scope)->exists()) {
            throw new RuntimeException('Publish pbac-organisation-upgrade and configure its migration before running migrate again.');
        }
        $conflicts = $this->conflictingGlobalNames($roles, $scope);
        if ($conflicts !== []) {
            throw new RuntimeException('Conflicting roles: '.implode(', ', $conflicts));
        }

        if ($scope !== null) {
            $scope = $this->prepareLegacyRoleScope($roles, $scope);
        }
        $this->prepareContextColumns($roles, $assignments, $role);
        $this->finishRoleScope($roles, $scope);
        $this->installGlobalIndex($roles, ['name'], 'roles_global_name_unique');
        if (Schema::hasIndex($roles, 'roles_name_unique')) {
            Schema::table($roles, fn (Blueprint $table) => $table->dropUnique('roles_name_unique'));
        }

        $keys = [$role, 'model_type', $model];
        if (! Schema::hasIndex($assignments, 'model_has_roles_context_unique')) {
            // The role ID already fixes the assignment's context type.
            Schema::table($assignments, fn (Blueprint $table) => $table->unique([...$keys, 'context_id'], 'model_has_roles_context_unique'));
        }
        $this->installGlobalIndex($assignments, $keys, 'model_has_roles_global_unique');
    }

    /** @param list<string> $keys */
    private function installGlobalIndex(string $table, array $keys, string $global): void
    {
        if (Schema::hasIndex($table, $global)) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // MySQL has no filtered indexes. NULL makes scoped rows distinct in this index.
            if (! Schema::hasColumn($table, 'pbac_global')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->boolean('pbac_global')->nullable()->virtualAs('CASE WHEN context_type IS NULL THEN 1 ELSE NULL END'));
            }
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique([...$keys, 'pbac_global'], $global));

            return;
        }

        $grammar = DB::connection()->getQueryGrammar();
        $columns = $grammar->columnize($keys);
        DB::statement('CREATE UNIQUE INDEX '.$grammar->wrap($global).' ON '.$grammar->wrapTable($table)." ({$columns}) WHERE context_type IS NULL");
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring the previous role and assignment schema requires a backup.');
    }
};

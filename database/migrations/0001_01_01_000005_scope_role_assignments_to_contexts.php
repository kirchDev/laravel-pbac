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

        $scope = $this->relocatedScope($roles, 'context_type') ?? $this->relocatedScope($roles, 'context_id') ?? $this->indexedOrganisationColumn($roles);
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

        // A pending old 005 may already have added the assignment columns. Only its empty
        // intermediate shape can be discarded without replaying an obsolete conversion.
        $oldPivot = ! Schema::hasIndex($assignments, 'model_has_roles_role_model_unique') && Schema::hasColumns($assignments, ['context_type', 'context_id']);
        if ($oldPivot && DB::table($assignments)->useWritePdo()->whereNotNull('context_type')->orWhereNotNull('context_id')->exists()) {
            throw new RuntimeException('Restore the 0.7 backup before upgrading previously converted role assignments.');
        }
        if ($scope !== null) {
            $scope = $this->prepareLegacyRoleScope($roles, $scope);
        }
        $this->addRoleContext($roles);
        $this->finishRoleScope($roles, $scope);
        $this->installGlobalNameIndex($roles);
        if (Schema::hasIndex($roles, 'roles_name_unique')) {
            Schema::table($roles, fn (Blueprint $table) => $table->dropUnique('roles_name_unique'));
        }

        if ($oldPivot) {
            Schema::table($assignments, fn (Blueprint $table) => $table->dropColumn(['context_type', 'context_id']));
        }
        if (! Schema::hasIndex($assignments, 'model_has_roles_role_model_unique')) {
            Schema::table($assignments, fn (Blueprint $table) => $table->unique([$role, 'model_type', $model], 'model_has_roles_role_model_unique'));
        }
    }

    private function installGlobalNameIndex(string $roles): void
    {
        if (Schema::hasIndex($roles, 'roles_global_name_unique')) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // MySQL has no filtered indexes. NULL makes scoped rows distinct in this index.
            if (! Schema::hasColumn($roles, 'pbac_global')) {
                Schema::table($roles, fn (Blueprint $table) => $table->boolean('pbac_global')->nullable()->virtualAs('CASE WHEN context_type IS NULL THEN 1 ELSE NULL END'));
            }
            Schema::table($roles, fn (Blueprint $table) => $table->unique(['name', 'pbac_global'], 'roles_global_name_unique'));

            return;
        }

        $grammar = DB::connection()->getQueryGrammar();
        DB::statement('CREATE UNIQUE INDEX roles_global_name_unique ON '.$grammar->wrapTable($roles).' (name) WHERE context_type IS NULL');
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring the previous role and assignment schema requires a backup.');
    }
};

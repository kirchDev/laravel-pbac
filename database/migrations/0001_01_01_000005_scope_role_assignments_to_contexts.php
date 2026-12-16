<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use KirchDev\Pbac\Migrations\PreparesRoleContexts;
use KirchDev\Pbac\Migrations\UsesPbacConnection;

return new class extends Migration
{
    use PreparesRoleContexts;
    use UsesPbacConnection;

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
        if ($scope !== null && $this->database()->table($roles)->useWritePdo()->whereNotNull($scope)->exists()) {
            throw new RuntimeException('Publish pbac-organisation-upgrade and configure its migration before running migrate again.');
        }
        $conflicts = $this->conflictingGlobalNames($roles, $scope);
        if ($conflicts !== []) {
            throw new RuntimeException('Conflicting roles: '.implode(', ', $conflicts));
        }

        // A pending old 005 may already have added the assignment columns. Only its empty
        // intermediate shape can be discarded without replaying an obsolete conversion.
        $oldPivot = ! $this->schema()->hasIndex($assignments, 'model_has_roles_role_model_unique') && $this->schema()->hasColumns($assignments, ['context_type', 'context_id']);
        if ($oldPivot && $this->database()->table($assignments)->useWritePdo()->whereNotNull('context_type')->orWhereNotNull('context_id')->exists()) {
            throw new RuntimeException('Restore the 0.7 backup before upgrading previously converted role assignments.');
        }
        if ($scope !== null) {
            $scope = $this->prepareLegacyRoleScope($roles, $scope);
        }
        $this->addRoleContext($roles);
        $this->finishRoleScope($roles, $scope);
        $this->installGlobalNameIndex($roles);
        if ($this->schema()->hasIndex($roles, 'roles_name_unique')) {
            $this->schema()->table($roles, fn (Blueprint $table) => $table->dropUnique('roles_name_unique'));
        }

        if ($oldPivot) {
            $this->schema()->table($assignments, fn (Blueprint $table) => $table->dropColumn(['context_type', 'context_id']));
        }
        if (! $this->schema()->hasIndex($assignments, 'model_has_roles_role_model_unique')) {
            $this->schema()->table($assignments, fn (Blueprint $table) => $table->unique([$role, 'model_type', $model], 'model_has_roles_role_model_unique'));
        }
    }

    private function installGlobalNameIndex(string $roles): void
    {
        if ($this->schema()->hasIndex($roles, 'roles_global_name_unique')) {
            return;
        }

        if (in_array($this->database()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // MySQL has no filtered indexes. NULL makes scoped rows distinct in this index.
            if (! $this->schema()->hasColumn($roles, 'pbac_global')) {
                $this->schema()->table($roles, fn (Blueprint $table) => $table->boolean('pbac_global')->nullable()->virtualAs('CASE WHEN context_type IS NULL THEN 1 ELSE NULL END'));
            }
            $this->schema()->table($roles, fn (Blueprint $table) => $table->unique(['name', 'pbac_global'], 'roles_global_name_unique'));

            return;
        }

        $grammar = $this->database()->getQueryGrammar();
        $this->database()->statement('CREATE UNIQUE INDEX roles_global_name_unique ON '.$grammar->wrapTable($roles).' (name) WHERE context_type IS NULL');
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring the previous role and assignment schema requires a backup.');
    }
};

<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Migrations;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** @internal Shared by the published context schema and organisation upgrade migrations. */
trait PreparesRoleContexts
{
    private function indexedOrganisationColumn(string $roles): ?string
    {
        foreach (Schema::getIndexes($roles) as $index) {
            if ($index['name'] === 'roles_organisation_foreign_key_index') {
                return $index['columns'][0];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function conflictingGlobalNames(string $roles, ?string $scope): array
    {
        /** @var list<string> $names */
        $names = DB::table($roles)->when($scope !== null, fn ($q) => $q->whereNull($scope))
            ->when(Schema::hasColumn($roles, 'context_type'), fn ($q) => $q->whereNull('context_type'))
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
        if (! Schema::hasColumn($roles, 'context_type')) {
            Schema::table($roles, fn (Blueprint $table) => $table->string('context_type')->nullable());
        }
        if (! Schema::hasColumn($assignments, 'context_type')) {
            Schema::table($assignments, fn (Blueprint $table) => $table->string('context_type')->nullable());
        }
        if (! Schema::hasColumn($assignments, 'context_id')) {
            Schema::table($assignments, fn (Blueprint $table) => $table->string('context_id', 191)->nullable());
        }
    }

    private function dropLegacyRoleScope(string $roles, string $scope): void
    {
        foreach (Schema::getIndexes($roles) as $index) {
            // InnoDB drops this index with its column. Keep the custom key discoverable across DDL commits.
            if (DB::connection() instanceof MySqlConnection && $index['name'] === 'roles_organisation_foreign_key_index') {
                continue;
            }
            if (in_array($scope, $index['columns'], true) || $index['name'] === 'roles_global_name_unique') {
                Schema::table($roles, fn (Blueprint $table) => $table->dropIndex($index['name']));
            }
        }
        Schema::table($roles, fn (Blueprint $table) => $table->dropColumn($scope));
    }
}

<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Migrations\PreparesRoleContexts;

return new class extends Migration
{
    use PreparesRoleContexts;

    /** @var class-string<Model>|null Set in the published migration before upgrading scoped roles. */
    public ?string $legacyContextModel = null;

    public string $legacyScopeColumn = 'organisation_id';

    public function up(): void
    {
        $roles = config('pbac.table_names.roles', 'roles');
        $assignments = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $role = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        if (! Schema::hasTable($roles)) {
            return;
        }
        $scope = $this->legacyColumn($roles);
        if ($scope === null) {
            return;
        }
        $scoped = DB::table($roles)->whereNotNull($scope);
        $groups = (clone $scoped)->select('name')->distinct()->pluck('name')
            ->map(fn ($name) => (clone $scoped)->where('name', $name)->orderBy('id')->get());
        if ($groups->isNotEmpty() && ! is_subclass_of($this->legacyContextModel ?? '', Model::class)) {
            throw new RuntimeException('Set legacyContextModel to the organisation model in the published migration.');
        }

        $conflicts = $this->conflictingGlobalNames($roles, $scope);
        foreach ($groups as $copies) {
            if ($copies->count() > 1 && $copies->map(fn ($copy) => $this->grants($role, $copy->id))->uniqueStrict()->count() > 1) {
                $conflicts[] = $copies->first()->name;
            }
        }
        if ($conflicts !== []) {
            throw new RuntimeException('Conflicting roles: '.implode(', ', $conflicts));
        }

        $columnToDrop = $this->makeRoomForContextType($roles, $scope);
        $this->prepareContextColumns($roles, $assignments, $role);
        if ($groups->isNotEmpty() && $this->legacyContextModel !== null) {
            $type = (new $this->legacyContextModel)->getMorphClass();
            DB::transaction(function () use ($groups, $roles, $assignments, $role, $type, $scope): void {
                foreach ($groups as $copies) {
                    $survivor = $copies->first()->id;
                    foreach ($copies as $copy) {
                        DB::table($assignments)->where($role, $copy->id)->whereNull('context_type')->update([
                            $role => $survivor,
                            'context_type' => $type,
                            'context_id' => (string) $copy->{$scope},
                        ]);
                        if ($copy->id !== $survivor) {
                            DB::table($roles)->where('id', $copy->id)->delete();
                        }
                    }
                    DB::table($roles)->where('id', $survivor)->update(['context_type' => $type]);
                }
            });
        }
        $this->dropLegacyRoleScope($roles, $columnToDrop);
    }

    private function legacyColumn(string $roles): ?string
    {
        $relocated = $this->indexedOrganisationColumn($roles, 'roles_legacy_context_type_index');
        if ($relocated !== null) {
            if (strtolower($this->legacyScopeColumn) !== 'context_type') {
                throw new RuntimeException('Set legacyScopeColumn in the published migration to context_type.');
            }

            return $relocated;
        }
        $original = $this->indexedOrganisationColumn($roles) ?? $this->possibleUnindexedOrganisationColumn($roles);
        if ($original !== null && $original !== $this->legacyScopeColumn) {
            throw new RuntimeException('Set legacyScopeColumn in the published migration to '.$original.'.');
        }
        // The new role namespace reuses these names after the old column is gone.
        if ($original === null && in_array(strtolower($this->legacyScopeColumn), ['context_type', 'pbac_global'], true)) {
            return null;
        }

        return Schema::hasColumn($roles, $this->legacyScopeColumn) ? $this->legacyScopeColumn : null;
    }

    private function makeRoomForContextType(string $roles, string $scope): string
    {
        if (strtolower($scope) !== 'context_type') {
            return $scope;
        }
        // The index follows the rename, including when InnoDB commits it before an interruption.
        if (! Schema::hasIndex($roles, 'roles_legacy_context_type_index')) {
            Schema::table($roles, fn (Blueprint $table) => $table->index($scope, 'roles_legacy_context_type_index'));
        }
        $temporary = 'pbac_legacy_context_type';
        for ($suffix = 1; Schema::hasColumn($roles, $temporary); $suffix++) {
            $temporary = 'pbac_legacy_context_type_'.$suffix;
        }
        Schema::table($roles, fn (Blueprint $table) => $table->renameColumn($scope, $temporary));

        return $temporary;
    }

    /** @return array<int,string> */
    private function grants(string $roleColumn, int|string $roleId): array
    {
        $permission = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $target = config('pbac.column_names.target_morph_key', 'target_id');

        $table = config('pbac.table_names.role_has_permissions');
        $columns = ['p.id as parent_id', 'g.'.$permission, 'g.target_type', 'g.'.$target];
        if (Schema::hasColumn($table, 'condition')) {
            $columns[] = 'g.condition';
        }

        // A legacy column's collation may fold two different morph types or string keys.
        return DB::table($table.' as g')->leftJoin(config('pbac.table_names.permissions').' as p', 'p.id', '=', 'g.'.$permission)
            ->where('g.'.$roleColumn, $roleId)->get($columns)
            ->map(static fn (object $row): string => serialize([$row->parent_id ?? $row->{$permission}, $row->target_type, $row->{$target}, $row->condition ?? null]))
            ->uniqueStrict()->sort(SORT_STRING)->values()->all();
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring organisation-specific roles and their original identifiers requires a backup.');
    }
};

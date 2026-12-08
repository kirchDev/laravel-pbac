<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Migrations\PreparesRoleContexts;

return new class extends Migration
{
    use PreparesRoleContexts;

    /** @var class-string<Model>|null Set in the published migration before upgrading scoped roles. */
    public ?string $legacyContextModel = null;

    public string $legacyScopeColumn = 'organisation_id';

    private function migrateRoleContexts(): void
    {
        $roles = config('pbac.table_names.roles', 'roles');
        $assignments = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $role = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $scope = $this->legacyColumn($roles);
        if ($scope === null) {
            return;
        }
        $this->ensureLegacyColumnCanBeRemoved($scope);
        $scoped = DB::table($roles)->useWritePdo()->whereNotNull($scope);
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

        $columnToDrop = $this->prepareLegacyRoleScope($roles, $scope);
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
        $this->finishRoleScope($roles, $columnToDrop);
    }

    private function legacyColumn(string $roles): ?string
    {
        $relocated = $this->indexedOrganisationColumn($roles, 'roles_legacy_context_type_index');
        $indexed = $relocated !== null ? 'context_type' : $this->indexedOrganisationColumn($roles);
        $candidates = $indexed === null ? $this->unindexedLegacyColumns($roles) : [$indexed];
        foreach ($candidates as $candidate) {
            if ($this->sameColumn($candidate, $this->legacyScopeColumn)) {
                return $relocated ?? $candidate;
            }
        }
        if ($candidates !== []) {
            throw new RuntimeException('Set legacyScopeColumn to the original organisation foreign key name in the published migration.');
        }

        return null;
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
        return DB::table($table.' as g')->useWritePdo()->leftJoin(config('pbac.table_names.permissions').' as p', 'p.id', '=', 'g.'.$permission)
            ->where('g.'.$roleColumn, $roleId)->get($columns)
            ->map(static fn (object $row): string => serialize([$row->parent_id ?? $row->{$permission}, $row->target_type, $row->{$target}, $row->condition ?? null]))
            ->uniqueStrict()->sort(SORT_STRING)->values()->all();
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring organisation-specific roles and their original identifiers requires a backup.');
    }
};

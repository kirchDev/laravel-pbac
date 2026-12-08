<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var class-string<Model>|null Set in the published migration before upgrading scoped roles. */
    public ?string $legacyContextModel = null;

    public string $legacyScopeColumn = 'organisation_id';

    public function up(): void
    {
        $roles = config('pbac.table_names.roles', 'roles');
        $assignments = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $role = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $model = config('pbac.column_names.model_morph_key', 'model_id');
        foreach (Schema::getIndexes($roles) as $index) {
            if ($index['name'] === 'roles_organisation_foreign_key_index' && ! in_array($this->legacyScopeColumn, $index['columns'], true)) {
                throw new RuntimeException('Set legacyScopeColumn in the published migration to '.implode(', ', $index['columns']).'.');
            }
        }
        $hasScope = Schema::hasColumn($roles, $this->legacyScopeColumn);
        $scoped = DB::table($roles)->whereNotNull($this->legacyScopeColumn);
        $groups = $hasScope ? (clone $scoped)->select('name')->distinct()->pluck('name')
            ->map(fn ($name) => (clone $scoped)->where('name', $name)->orderBy('id')->get()) : collect();
        if ($groups->isNotEmpty() && ! is_subclass_of($this->legacyContextModel ?? '', Model::class)) {
            throw new RuntimeException('Set legacyContextModel to the organisation model in the published migration.');
        }

        $conflicts = DB::table($roles)->when($hasScope, fn ($q) => $q->whereNull($this->legacyScopeColumn))
            ->when(Schema::hasColumn($roles, 'context_type'), fn ($q) => $q->whereNull('context_type'))
            ->groupBy('name')->havingRaw('COUNT(*) > 1')->pluck('name')->all();
        foreach ($groups as $copies) {
            if ($copies->count() > 1 && $copies->map(fn ($copy) => $this->grants($role, $copy->id))->uniqueStrict()->count() > 1) {
                $conflicts[] = $copies->first()->name;
            }
        }
        if ($conflicts !== []) {
            throw new RuntimeException('Conflicting roles: '.implode(', ', $conflicts));
        }

        // A failed MySQL DDL operation may leave earlier schema changes committed.
        // Each step also accepts an already-converted column or index on retry.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            && ! Schema::hasIndex($assignments, 'model_has_roles_role_index')) {
            Schema::table($assignments, fn (Blueprint $table) => $table->index($role, 'model_has_roles_role_index'));
        }
        $this->dropLegacyIndexes($roles, $assignments, $hasScope);
        if (! Schema::hasColumn($roles, 'context_type')) {
            Schema::table($roles, fn (Blueprint $table) => $table->string('context_type')->nullable());
        }
        if (! Schema::hasColumn($assignments, 'context_type')) {
            Schema::table($assignments, function (Blueprint $table) {
                $table->string('context_type')->nullable();
                $table->string('context_id', 191)->nullable();
            });
        }

        if ($groups->isNotEmpty() && $this->legacyContextModel !== null) {
            $type = (new $this->legacyContextModel)->getMorphClass();
            DB::transaction(function () use ($groups, $roles, $assignments, $role, $type): void {
                foreach ($groups as $copies) {
                    $survivor = $copies->first()->id;
                    foreach ($copies as $copy) {
                        DB::table($assignments)->where($role, $copy->id)->whereNull('context_type')->update([
                            $role => $survivor,
                            'context_type' => $type,
                            'context_id' => (string) $copy->{$this->legacyScopeColumn},
                        ]);
                        if ($copy->id !== $survivor) {
                            DB::table($roles)->where('id', $copy->id)->delete();
                        }
                    }
                    DB::table($roles)->where('id', $survivor)->update(['context_type' => $type]);
                }
            });
        }
        if ($hasScope) {
            Schema::table($roles, fn (Blueprint $table) => $table->dropColumn($this->legacyScopeColumn));
        }

        $this->installIndexes($roles, ['name'], 'roles_name_context_unique', 'roles_global_name_unique');
        $this->installIndexes($assignments, [$role, 'model_type', $model], 'model_has_roles_context_unique', 'model_has_roles_global_unique', true);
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

    private function dropLegacyIndexes(string $roles, string $assignments, bool $hasScope): void
    {
        foreach (Schema::getIndexes($roles) as $index) {
            $onScope = $hasScope && (in_array($this->legacyScopeColumn, $index['columns'], true) || $index['name'] === 'roles_global_name_unique');
            if ($index['name'] === 'roles_name_unique' || $onScope) {
                Schema::table($roles, function (Blueprint $table) use ($index) {
                    if ($index['name'] === 'roles_name_unique') {
                        $table->dropUnique($index['name']);
                    } else {
                        $table->dropIndex($index['name']);
                    }
                });
            }
        }
        if (Schema::hasIndex($assignments, 'model_has_roles_role_model_unique')) {
            Schema::table($assignments, fn (Blueprint $table) => $table->dropUnique('model_has_roles_role_model_unique'));
        }
    }

    /** @param list<string> $keys */
    private function installIndexes(string $table, array $keys, string $typed, string $global, bool $hasId = false): void
    {
        if (! Schema::hasIndex($table, $typed)) {
            // The role ID already fixes the assignment's context type.
            $columns = [...$keys, $hasId ? 'context_id' : 'context_type'];
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $typed));
        }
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
        throw new RuntimeException('Restoring organisation-specific roles and their original identifiers requires a backup.');
    }
};

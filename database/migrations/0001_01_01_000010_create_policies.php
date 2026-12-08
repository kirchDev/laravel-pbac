<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $policies = config('pbac.table_names.policies', 'policies');
        $permissions = config('pbac.table_names.permissions', 'permissions');
        $pivot = config('pbac.table_names.policy_has_permissions', 'policy_has_permissions');
        $permissionKey = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $type = config('pbac.keys.primary_key_type', 'id');
        $mysql = DB::connection() instanceof MySqlConnection;
        $parent = Schema::getColumn($permissions, 'id');

        $key = static function (Blueprint $table, string $name, bool $primary = false) use ($type, $mysql, $parent): void {
            if ($type === 'id') {
                $primary ? $table->id($name) : $table->unsignedBigInteger($name);

                return;
            }

            $column = $type === 'ulid' ? $table->ulid($name) : $table->uuid($name);
            if ($mysql && $parent['collation'] !== null) {
                $column->charset(explode('_', $parent['collation'], 2)[0])->collation($parent['collation']);
            } elseif ($mysql && preg_match('/^varbinary\((\d+)\)$/D', $parent['type'], $parts)) {
                $column->type('binary')->length((int) $parts[1]);
            }
            if ($primary) {
                $column->primary();
            }
        };

        Schema::create($policies, function (Blueprint $table) use ($key, $mysql): void {
            $key($table, 'id', primary: true);
            $table->string('name');
            $table->string('applies_to', 6);
            $table->boolean('all_permissions');
            $table->boolean('enabled')->default(true);
            if ($mysql) {
                // Binary storage preserves both case and trailing spaces on MySQL and MariaDB.
                $table->binary('context_type', length: 1020)->nullable();
                $table->binary('context_id', length: 764)->nullable();
            } else {
                $table->string('context_type')->nullable();
                $table->string('context_id', 191)->nullable();
            }
            $table->index(['context_type', 'context_id'], 'pbac_policy_context_index');
        });
        Schema::create($pivot, function (Blueprint $table) use ($key, $permissionKey, $policies, $permissions): void {
            $key($table, 'policy_id');
            $key($table, $permissionKey);
            $table->primary(['policy_id', $permissionKey]);
            $table->foreign('policy_id')->references('id')->on($policies)->cascadeOnDelete();
            $table->foreign($permissionKey)->references('id')->on($permissions)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $table = config('pbac.table_names.policies', 'policies');
        if (DB::table($table)->exists()) {
            throw new RuntimeException('Remove stored policies before rolling back their migration.');
        }

        Schema::drop(config('pbac.table_names.policy_has_permissions', 'policy_has_permissions'));
        Schema::drop($table);
    }
};

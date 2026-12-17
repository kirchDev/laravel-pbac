<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use KirchDev\Pbac\Authorization\PolicyStore;
use KirchDev\Pbac\Migrations\UsesPbacConnection;

return new class extends Migration
{
    use UsesPbacConnection;

    public function up(): void
    {
        $policies = config('pbac.table_names.policies', 'policies');
        $permissions = config('pbac.table_names.permissions', 'permissions');
        $pivot = config('pbac.table_names.policy_has_permissions', 'policy_has_permissions');
        $permissionKey = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $type = config('pbac.keys.primary_key_type', 'id');
        $mysql = $this->database() instanceof MySqlConnection;
        $parent = $this->schema()->getColumn($permissions, 'id');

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

        $this->schema()->create($policies, function (Blueprint $table) use ($key, $mysql): void {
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
        $this->schema()->create($pivot, function (Blueprint $table) use ($key, $permissionKey, $policies, $permissions): void {
            $policyKey = PolicyStore::policyPivotKey();
            $key($table, $policyKey);
            $key($table, $permissionKey);
            $table->primary([$policyKey, $permissionKey]);
            $table->foreign($policyKey)->references('id')->on($policies)->cascadeOnDelete();
            $table->foreign($permissionKey)->references('id')->on($permissions)->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        $db = $this->database();
        $policies = config('pbac.table_names.policies', 'policies');
        $pivot = config('pbac.table_names.policy_has_permissions', 'policy_has_permissions');
        $grammar = $db->getQueryGrammar();
        $policyTable = $grammar->wrapTable($policies);
        $pivotTable = $grammar->wrapTable($pivot);
        $requireEmpty = static function () use ($db, $policies): void {
            if ($db->table($policies)->useWritePdo()->exists()) {
                throw new RuntimeException('Remove stored policies before rolling back their migration.');
            }
        };

        if ($db instanceof MySqlConnection) {
            // MySQL DDL commits implicitly. An explicit table lock spans the check and both drops.
            if ($db->transactionLevel() !== 0) {
                throw new RuntimeException('Roll back the policies migration outside an active transaction.');
            }
            $db->statement("LOCK TABLES {$policyTable} WRITE, {$pivotTable} WRITE");
            // A dropped connection loses its locks. Never retry the DROP on a replacement session.
            $execute = $db->pretending() ? $db->statement(...) : $db->getPdo()->exec(...);
            try {
                $requireEmpty();
                $execute("DROP TABLE {$pivotTable}, {$policyTable}");
            } finally {
                $execute('UNLOCK TABLES');
            }

            return;
        }

        $drop = static function () use ($db, $policyTable, $requireEmpty, $policies, $pivot): void {
            if ($db->getDriverName() === 'pgsql') {
                // Take a fresh snapshot after waiting for any earlier writer to commit.
                $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $db->statement("LOCK TABLE {$policyTable} IN ACCESS EXCLUSIVE MODE");
            } else {
                // Acquire SQLite's write lock before reading, even in a deferred transaction.
                $db->statement("UPDATE {$policyTable} SET enabled = enabled WHERE 1 = 0");
            }
            $requireEmpty();
            $db->getSchemaBuilder()->drop($pivot);
            $db->getSchemaBuilder()->drop($policies);
        };
        $db->transactionLevel() === 0 ? $db->transaction($drop) : $drop();
    }
};

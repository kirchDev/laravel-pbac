<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use KirchDev\Pbac\Migrations\UsesPbacConnection;

return new class extends Migration
{
    use UsesPbacConnection;

    /** @return list<string> */
    private function assignmentColumns(): array
    {
        return [
            config('pbac.column_names.role_pivot_key') ?: 'role_id',
            'model_type',
            config('pbac.column_names.model_morph_key', 'model_id'),
        ];
    }

    public function up(): void
    {
        $table = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $roles = config('pbac.table_names.roles', 'roles');
        $key = config('pbac.keys.primary_key_type', 'id');
        $driver = $this->database()->getDriverName();
        $grammar = $this->database()->getQueryGrammar();
        $columns = $this->assignmentColumns();

        if ($this->database() instanceof MySqlConnection && ! $this->schema()->hasIndex($table, 'model_has_roles_role_index')) {
            $this->schema()->table($table, fn (Blueprint $blueprint) => $blueprint->index($columns[0], 'model_has_roles_role_index'));
        }
        if ($driver === 'sqlite') {
            // Inline REFERENCES avoids rebuilding the table and needlessly rebuilding its foreign keys.
            $type = in_array($key, ['uuid', 'ulid'], true) ? 'varchar' : 'integer';
            $this->database()->statement('ALTER TABLE '.$grammar->wrapTable($table)." ADD COLUMN only_for_role_id {$type} REFERENCES ".$grammar->wrapTable($roles).'(id) ON DELETE CASCADE');
        } elseif (! $this->schema()->hasColumn($table, 'only_for_role_id')) {
            $this->schema()->table($table, function (Blueprint $blueprint) use ($key, $roles): void {
                $column = match ($key) {
                    'uuid' => $blueprint->foreignUuid('only_for_role_id'),
                    'ulid' => $blueprint->foreignUlid('only_for_role_id'),
                    default => $blueprint->foreignId('only_for_role_id'),
                };
                if ($this->database() instanceof MySqlConnection && in_array($key, ['uuid', 'ulid'], true)) {
                    // A previous exact-identity migration may have changed the parent key before this rollback/reapply.
                    $parent = $this->schema()->getColumn($roles, 'id');
                    if ($parent['collation'] !== null) {
                        $column->charset(explode('_', $parent['collation'], 2)[0])->collation($parent['collation']);
                    } elseif (preg_match('/^varbinary\((\d+)\)$/D', $parent['type'], $parts)) {
                        $column->type('binary')->length((int) $parts[1]);
                    }
                }
                $column->nullable();
            });
        }

        // InnoDB commits each DDL statement, including those before a failed index creation.
        if ($driver !== 'sqlite' && ! in_array(['only_for_role_id'], array_column($this->schema()->getForeignKeys($table), 'columns'), true)) {
            $this->schema()->table($table, fn (Blueprint $blueprint) => $blueprint->foreign('only_for_role_id')->references('id')->on($roles)->cascadeOnDelete());
        }
        if (! $this->schema()->hasIndex($table, 'model_has_roles_restricted_unique')) {
            $this->schema()->table($table, fn (Blueprint $blueprint) => $blueprint->unique([...$columns, 'only_for_role_id'], 'model_has_roles_restricted_unique'));
        }
        if (! $this->schema()->hasIndex($table, 'model_has_roles_unrestricted_unique')) {
            if ($this->database() instanceof MySqlConnection) {
                if ($this->schema()->hasColumn($table, 'pbac_unrestricted')) {
                    $this->schema()->table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('pbac_unrestricted'));
                }
                // RTRIM makes CHAR input independent of MariaDB's PAD_CHAR_TO_FULL_LENGTH SQL mode.
                $restriction = $this->database()->isMaria() ? 'RTRIM(only_for_role_id)' : 'only_for_role_id';
                $this->schema()->table($table, function (Blueprint $blueprint) use ($columns, $restriction): void {
                    $blueprint->boolean('pbac_unrestricted')->nullable()->virtualAs("CASE WHEN {$restriction} IS NULL THEN 1 ELSE NULL END");
                    $blueprint->unique([...$columns, 'pbac_unrestricted'], 'model_has_roles_unrestricted_unique');
                });
            } else {
                $this->database()->statement('CREATE UNIQUE INDEX model_has_roles_unrestricted_unique ON '.$grammar->wrapTable($table)
                    .' ('.$grammar->columnize($columns).') WHERE only_for_role_id IS NULL');
            }
        }
        if ($this->schema()->hasIndex($table, 'model_has_roles_role_model_unique')) {
            $this->schema()->table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique('model_has_roles_role_model_unique'));
        }
    }

    public function down(): void
    {
        $table = config('pbac.table_names.model_has_roles', 'model_has_roles');
        if ($this->database()->table($table)->whereNotNull('only_for_role_id')->exists()) {
            throw new RuntimeException('Remove restricted role assignments before rolling back role inheritance.');
        }

        $driver = $this->database()->getDriverName();
        $this->schema()->table($table, fn (Blueprint $blueprint) => $blueprint->unique($this->assignmentColumns(), 'model_has_roles_role_model_unique'));
        $this->schema()->table($table, function (Blueprint $blueprint) use ($driver): void {
            $blueprint->dropIndex('model_has_roles_unrestricted_unique');
            $blueprint->dropUnique('model_has_roles_restricted_unique');
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $blueprint->dropColumn('pbac_unrestricted');
            }
            if ($driver !== 'sqlite') {
                $blueprint->dropForeign(['only_for_role_id']);
            }
            $blueprint->dropColumn('only_for_role_id');
        });
    }
};

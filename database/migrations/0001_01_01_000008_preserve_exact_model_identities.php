<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use KirchDev\Pbac\Migrations\UsesPbacConnection;

return new class extends Migration
{
    use UsesPbacConnection;

    public function up(): void
    {
        $connection = $this->database();
        if (! $connection instanceof MySqlConnection) {
            // The package's PostgreSQL and SQLite schemas already compare these identifiers exactly.
            return;
        }
        $collation = $connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin';
        // Older MySQL releases have no binary UTF-8 collation that preserves trailing spaces.
        $binaryStorage = ! $connection->isMaria() && version_compare($connection->getServerVersion(), '8.0.17', '<');
        $roles = config('pbac.table_names.roles', 'roles');
        $permissions = config('pbac.table_names.permissions', 'permissions');
        $assignments = config('pbac.table_names.model_has_roles', 'model_has_roles');
        $grants = config('pbac.table_names.role_has_permissions', 'role_has_permissions');
        $role = config('pbac.column_names.role_pivot_key') ?: 'role_id';
        $permission = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $model = config('pbac.column_names.model_morph_key', 'model_id');
        $target = config('pbac.column_names.target_morph_key', 'target_id');
        $identifiers = [
            $roles => ['id', 'context_type', 'context_id'],
            $permissions => ['id'],
            $assignments => [$role, 'model_type', $model, 'only_for_role_id'],
            $grants => [$role, $permission, 'target_type', $target, 'condition'],
        ];

        $changes = [];
        foreach ($identifiers as $table => $keys) {
            foreach ($this->schema()->getColumns($table) as $column) {
                if (in_array($column['name'], $keys, true) && $column['collation'] !== null && $column['collation'] !== $collation) {
                    if (! preg_match('/^(var)?char\((\d+)\)$/D', $column['type'], $parts)) {
                        throw new RuntimeException("Convert the custom identity column {$table}.{$column['name']} to {$collation} before running this migration.");
                    }
                    $column['default'] = $this->columnDefault($connection, $table, $column['name'], $column['default']);
                    $changes[$table][$column['name']] = [$column, (int) $parts[2]];
                }
            }
        }

        foreach ([$roles, $permissions] as $parent) {
            if (! isset($changes[$parent]['id'])) {
                continue;
            }
            [$schema, $table] = $this->schema()->parseSchemaAndTable($parent, true);
            $references = $connection->select('SELECT TABLE_SCHEMA AS child_schema, TABLE_NAME AS child_table, COLUMN_NAME AS child_key
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE REFERENCED_TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?', [$schema, $connection->getTablePrefix().$table, 'id']);
            foreach ($references as $reference) {
                foreach ([$assignments, $grants] as $child) {
                    [$childSchema, $childTable] = $this->schema()->parseSchemaAndTable($child, true);
                    if ($reference->child_schema === $childSchema && $reference->child_table === $connection->getTablePrefix().$childTable
                        && in_array($reference->child_key, $identifiers[$child], true)) {
                        continue 2;
                    }
                }
                throw new RuntimeException("Coordinate the application foreign key {$reference->child_table}.{$reference->child_key} with the collation change to {$parent}.id before upgrading.");
            }
        }

        // Old foreign keys can refer to a different spelling of the same parent ID.
        $references = [[$roles, $assignments, $role], [$roles, $assignments, 'only_for_role_id'], [$roles, $grants, $role], [$permissions, $grants, $permission]];
        foreach ($references as [$parent, $child, $key]) {
            if (isset($changes[$parent]['id'])) {
                $grammar = $connection->getQueryGrammar();
                /** @var literal-string $childKey */
                $childKey = $grammar->wrap("child.{$key}");
                /** @var literal-string $parentId */
                $parentId = $grammar->wrap('parent.id');
                $this->database()->table($child.' as child')->join($parent.' as parent', "child.{$key}", '=', 'parent.id')
                    ->whereRaw("BINARY {$childKey} <> BINARY {$parentId}")->update(["child.{$key}" => $this->database()->raw($parentId)]);
            }
        }

        // MariaDB forbids altering a referenced CHAR column even with FOREIGN_KEY_CHECKS disabled.
        if ($connection->isMaria()) {
            foreach ($references as [$parent, $child, $key]) {
                if (isset($changes[$parent]['id']) || isset($changes[$child][$key])) {
                    foreach ($this->schema()->getForeignKeys($child) as $foreign) {
                        if ($foreign['columns'] === [$key]) {
                            $this->schema()->table($child, fn (Blueprint $table) => $table->dropForeign($foreign['name']));
                        }
                    }
                }
            }
        }

        // MySQL requires both sides of a text FK to use the same collation.
        $this->schema()->withoutForeignKeyConstraints(function () use ($changes, $collation, $binaryStorage): void {
            foreach ($changes as $table => $columns) {
                $this->schema()->table($table, function (Blueprint $blueprint) use ($columns, $collation, $binaryStorage): void {
                    foreach ($columns as $name => [$column, $length]) {
                        if ($binaryStorage) {
                            $definition = $blueprint->binary($name, $length * 4);
                        } else {
                            $definition = $column['type_name'] === 'char' ? $blueprint->char($name, $length) : $blueprint->string($name, $length);
                            $definition->charset('utf8mb4')->collation($collation);
                        }
                        $definition->nullable($column['nullable'])
                            ->default($column['default'])->comment($column['comment'] ?? '')->change();
                    }
                });
            }
        });
        if ($connection->isMaria()) {
            foreach ($references as [$parent, $child, $key]) {
                if (! in_array([$key], array_column($this->schema()->getForeignKeys($child), 'columns'), true)) {
                    $this->schema()->table($child, fn (Blueprint $table) => $table->foreign($key)->references('id')->on($parent)->cascadeOnDelete());
                }
            }
        }
    }

    /** @return Expression<literal-string>|null */
    private function columnDefault(MySqlConnection $connection, string $table, string $column, ?string $default): ?Expression
    {
        if ($default === null) {
            return null;
        }
        if ($connection->isMaria()) {
            // MariaDB returns SQL, including the quotes on literals and the unquoted NULL keyword.
            $sql = '('.$default.')';
        } else {
            [$schema, $name] = $this->schema()->parseSchemaAndTable($table, true);
            $extra = $connection->scalar('SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$schema, $connection->getTablePrefix().$name, $column]);
            if (str_contains((string) $extra, 'DEFAULT_GENERATED')) {
                // MySQL exposes a generated expression without parentheses and with one layer of SQL string escaping.
                $expression = strtr($default, ['\\\\' => '\\', "\\'" => "'", '\\"' => '"', '\\0' => "\0", '\\n' => "\n", '\\r' => "\r", '\\Z' => "\x1a"]);
                $sql = '('.$expression.')';
            } else {
                $sql = $connection->escape($default);
            }
        }

        /** @var literal-string $sql Quoted literal or the database's own default expression. */
        return new Expression($sql);
    }

    public function down(): void
    {
        // Identifiers differing only by spelling can coexist after this migration.
        // Restoring a case-insensitive collation would collapse distinct records.
    }
};

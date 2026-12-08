<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('upgrades every text identity in place and preserves existing role and permission references', function () {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('MySQL and MariaDB collation upgrade.');
    }

    $this->artisan('migrate:fresh')->run();
    config([
        'pbac.keys.primary_key_type' => 'ulid',
        'pbac.keys.model_morph_key_type' => 'ulid',
        'pbac.keys.target_morph_key_type' => 'ulid',
    ]);
    $paths = glob(__DIR__.'/../../database/migrations/*.php');
    foreach ($paths as $path) {
        if (str_ends_with($path, '_preserve_exact_model_identities.php')) {
            break;
        }
        (require $path)->up();
    }

    $role = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $permission = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
    DB::table('roles')->insert(['id' => $role, 'name' => 'editor', 'context_type' => 'Project']);
    DB::table('permissions')->insert(['id' => $permission, 'name' => 'edit']);
    DB::table('model_has_roles')->insert([
        'role_id' => strtolower($role), 'only_for_role_id' => strtolower($role),
        'model_type' => 'Team', 'model_id' => $role, 'context_type' => 'Project', 'context_id' => 'AbC',
    ]);
    DB::table('role_has_permissions')->insert([
        'role_id' => strtolower($role), 'permission_id' => strtolower($permission),
        'target_type' => 'Record', 'target_id' => $permission, 'condition' => 'CanEdit',
    ]);
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000008_preserve_exact_model_identities.php';
    $migration->up();
    $migration->up();

    $assignment = DB::table('model_has_roles')->sole();
    $grant = DB::table('role_has_permissions')->sole();
    expect([$assignment->role_id, $assignment->only_for_role_id, $grant->role_id, $grant->permission_id])->toBe([$role, $role, $role, $permission]);
    foreach ([
        'roles' => ['id', 'context_type'],
        'permissions' => ['id'],
        'model_has_roles' => ['role_id', 'only_for_role_id', 'model_type', 'model_id', 'context_type', 'context_id'],
        'role_has_permissions' => ['role_id', 'permission_id', 'target_type', 'target_id', 'condition'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            $value = DB::table($table)->value($column);
            $other = strtolower($value) === $value ? strtoupper($value) : strtolower($value);
            expect(DB::table($table)->where($column, $other)->exists())->toBeFalse();
        }
    }
    expect(DB::table('roles')->where('name', 'EDITOR')->exists())->toBeTrue();
});

it('stores SQL null for a global role after all package migrations', function () {
    DB::table('roles')->insert(['name' => 'editor']);
    expect(DB::table('roles')->where('name', 'editor')->sole()->context_type)->toBeNull();
});

it('preserves literal and computed identity defaults when changing collation', function () {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('Exercises MySQL and MariaDB column default metadata.');
    }
    DB::statement("ALTER TABLE model_has_roles MODIFY context_type VARCHAR(255) DEFAULT 'Team''s alias', MODIFY context_id VARCHAR(191) DEFAULT (concat('A', 'b'))");
    (require __DIR__.'/../../database/migrations/0001_01_01_000008_preserve_exact_model_identities.php')->up();
    $role = DB::table('roles')->insertGetId(['name' => 'editor']);
    DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => 'User', 'model_id' => 1]);
    expect(DB::table('model_has_roles')->sole())->toMatchObject(['context_type' => "Team's alias", 'context_id' => 'Ab']);
});

it('reapplies inheritance through exact identities after rolling back a UUID schema', function () {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('Exercises collations of MySQL and MariaDB foreign keys.');
    }
    config(['pbac.keys.primary_key_type' => 'uuid']);
    $this->restoreBaselineSchema();
    $migrations = array_slice(glob(__DIR__.'/../../database/migrations/*.php'), 5, 3);
    foreach (array_reverse($migrations) as $path) {
        (require $path)->down();
    }
    foreach ($migrations as $path) {
        (require $path)->up();
    }
    expect(collect(Schema::getForeignKeys('model_has_roles'))->pluck('columns')->all())->toContain(['only_for_role_id']);
});

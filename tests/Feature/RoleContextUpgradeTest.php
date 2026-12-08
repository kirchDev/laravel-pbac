<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Tests\Fixtures\Project;

function legacyRoleContextMigration(): object
{
    foreach (['model_has_roles', 'role_has_permissions', 'roles'] as $name) {
        Schema::dropIfExists(config("pbac.table_names.{$name}"));
    }
    $tables = [
        'roles' => 'legacy_roles',
        'model_has_roles' => 'legacy_assignments',
        'role_has_permissions' => 'legacy_grants',
        'permissions' => 'permissions',
    ];
    config(['pbac.table_names' => $tables]);
    foreach (['model_has_roles', 'role_has_permissions', 'roles'] as $name) {
        Schema::dropIfExists($tables[$name]);
    }
    Schema::create('legacy_roles', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->unsignedBigInteger('tenant_key')->nullable()->index('legacy_tenant_index');
    });
    Schema::create('legacy_assignments', function (Blueprint $table) {
        $table->unsignedBigInteger('role_id');
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
    });
    Schema::create('legacy_grants', function (Blueprint $table) {
        $table->foreignId('role_id')->constrained('legacy_roles')->cascadeOnDelete();
        $table->unsignedBigInteger('permission_id');
        $table->string('target_type')->nullable();
        $table->unsignedBigInteger('target_id')->nullable();
    });

    foreach ([[4, 1], [5, 2], [9, null]] as [$id, $tenant]) {
        DB::table('legacy_roles')->insert(['id' => $id, 'name' => 'editor', 'tenant_key' => $tenant]);
        DB::table('legacy_assignments')->insert(['role_id' => $id, 'model_type' => 'user', 'model_id' => 1]);
        DB::table('legacy_grants')->insert(['role_id' => $id, 'permission_id' => 3]);
    }

    $migration = require __DIR__.'/../../database/organisation-upgrade/0001_01_01_000011_convert_organisation_roles_to_contexts.php';
    $migration->legacyContextModel = Project::class;
    $migration->legacyScopeColumn = 'tenant_key';

    return $migration;
}

it('keeps global role ids and the lowest matching typed role id when upgrading', function () {
    $migration = legacyRoleContextMigration();
    $migration->up();
    $migration->up();

    expect(DB::table('legacy_roles')->orderBy('id')->pluck('id')->all())->toBe([4, 9])
        ->and(DB::table('legacy_assignments')->where('role_id', 4)->where('context_type', Project::class)->orderBy('context_id')->pluck('context_id')->all())->toBe(['1', '2'])
        ->and(DB::table('legacy_assignments')->where('role_id', 9)->whereNull('context_type')->whereNull('context_id')->exists())->toBeTrue()
        ->and(Schema::hasColumn('legacy_roles', 'tenant_key'))->toBeFalse();
});

it('reports every conflicting role before writing any data or schema', function () {
    $migration = legacyRoleContextMigration();
    DB::table('legacy_grants')->where('role_id', 5)->update(['target_type' => 'document', 'target_id' => 42]);
    DB::table('legacy_roles')->insert([
        ['id' => 11, 'name' => 'reader', 'tenant_key' => 1],
        ['id' => 12, 'name' => 'reader', 'tenant_key' => 2],
    ]);
    DB::table('legacy_grants')->insert(['role_id' => 12, 'permission_id' => 9]);
    try {
        $migration->up();
        $this->fail('The conflicting upgrade completed.');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toContain('editor', 'reader');
    }
    expect(Schema::hasColumn('legacy_roles', 'context_type'))->toBeFalse()
        ->and(DB::table('legacy_roles')->count())->toBe(5)
        ->and(DB::table('legacy_assignments')->pluck('role_id')->sort()->values()->all())->toBe([4, 5, 9]);
});

it('plans the upgrade using the role name column collation', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This fixture uses SQLite NOCASE.');
    }
    $migration = legacyRoleContextMigration();
    Schema::table('legacy_roles', fn (Blueprint $table) => $table->string('name')->collation('NOCASE')->change());
    DB::table('legacy_roles')->where('id', 5)->update(['name' => 'Editor']);
    DB::table('legacy_grants')->where('role_id', 5)->update(['permission_id' => 91]);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Conflicting roles: editor');
    expect(Schema::hasColumn('legacy_roles', 'tenant_key'))->toBeTrue();
    DB::table('legacy_grants')->where('role_id', 5)->update(['permission_id' => 3]);
    $migration->up();
    expect(DB::table('legacy_roles')->orderBy('id')->pluck('id')->all())->toBe([4, 9]);
});

it('compares exact target identities and conditions when checking legacy grants', function () {
    $migration = legacyRoleContextMigration();
    Schema::table('legacy_grants', fn (Blueprint $table) => $table->string('condition')->nullable());
    DB::table('legacy_grants')->where('role_id', 4)->update(['condition' => 'owns-record']);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Conflicting roles: editor');
    expect(Schema::hasColumn('legacy_roles', 'tenant_key'))->toBeTrue();
});

it('merges legacy roles whose foreign keys reference different spellings of the same permission', function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
        $this->markTestSkipped('Exercises a case-insensitive legacy permission key.');
    }
    $migration = legacyRoleContextMigration();
    config(['pbac.table_names.permissions' => 'legacy_permissions']);
    Schema::create('legacy_permissions', function (Blueprint $table) {
        $key = $table->string('id', 36)->primary();
        if (DB::getDriverName() === 'sqlite') {
            $key->collation('NOCASE');
        }
    });
    $permission = 'aaaa0000-0000-4000-8000-000000000001';
    DB::table('legacy_permissions')->insert(['id' => $permission]);
    Schema::table('legacy_grants', fn (Blueprint $table) => $table->string('permission_id', 36)->change());
    DB::table('legacy_grants')->update(['permission_id' => $permission]);
    DB::table('legacy_grants')->where('role_id', 5)->update(['permission_id' => strtoupper($permission)]);
    $migration->up();
    expect(DB::table('legacy_roles')->orderBy('id')->pluck('id')->all())->toBe([4, 9]);
});

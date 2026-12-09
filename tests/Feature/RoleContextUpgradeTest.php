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

it('keeps every role id, assignment and grant when upgrading custom tables', function () {
    $migration = legacyRoleContextMigration();
    DB::table('legacy_grants')->where('role_id', 5)->update(['target_type' => 'document', 'target_id' => 42]);
    $grants = DB::table('legacy_grants')->orderBy('role_id')->get()->toArray();
    $migration->up();
    $migration->up();

    expect(DB::table('legacy_roles')->orderBy('id')->pluck('context_id', 'id')->all())->toBe([4 => '1', 5 => '2', 9 => null])
        ->and(DB::table('legacy_assignments')->orderBy('role_id')->pluck('role_id')->all())->toBe([4, 5, 9])
        ->and(DB::table('legacy_grants')->orderBy('role_id')->get()->toArray())->toEqual($grants)
        ->and(Schema::hasColumn('legacy_roles', 'tenant_key'))->toBeFalse();
});

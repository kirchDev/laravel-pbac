<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\Models\RolePermission;
use KirchDev\Pbac\Tests\Fixtures\SoftDeletingTeam;
use KirchDev\Pbac\Tests\Fixtures\User;

function roleReplica(): Connection
{
    $replica = DB::build(['name' => 'role_replica', 'driver' => 'sqlite', 'database' => ':memory:']);
    $replica->statement('CREATE TABLE roles (id INTEGER, name TEXT, context_type TEXT, context_id TEXT)');
    $replica->statement('CREATE TABLE permissions (id INTEGER, name TEXT)');
    $replica->statement('CREATE TABLE model_has_roles (role_id INTEGER, model_type TEXT, model_id INTEGER, only_for_role_id INTEGER)');
    $replica->statement('CREATE TABLE role_has_permissions (role_id INTEGER, permission_id INTEGER, condition TEXT, target_type TEXT, target_id TEXT)');
    foreach (['roles', 'permissions', 'model_has_roles', 'role_has_permissions'] as $table) {
        $columns = $replica->getSchemaBuilder()->getColumnListing($table);
        foreach (DB::table($table)->useWritePdo()->get($columns) as $row) {
            $replica->table($table)->insert((array) $row);
        }
    }

    return $replica;
}

function withRoleReplica(Connection $replica, Closure $check): void
{
    $connection = DB::connection();
    $reader = $connection->getRawReadPdo();
    $connection->setReadPdo($replica->getPdo());
    try {
        $check();
    } finally {
        $connection->setReadPdo($reader);
    }
}

it('detaches a permission grant that is only on the writer', function (bool $inverse) {
    $role = Role::findOrCreate('editor');
    $permission = Permission::findOrCreate('edit');
    $replica = roleReplica();
    $role->givePermissionTo($permission);

    withRoleReplica($replica, function () use ($role, $permission, $inverse): void {
        $removed = $inverse ? $permission->roles()->detach() : $role->permissions()->detach($permission);
        expect($removed)->toBe(1);
    });

    expect($role->permissions()->exists())->toBeFalse();
})->with(['permissions with an ID' => false, 'inverse roles without IDs' => true]);

it('detaches a role assignment that is only on the writer', function () {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $role = Role::findOrCreate('editor');
    $replica = roleReplica();
    $actor->assignRole($role, global: true);

    withRoleReplica($replica, function () use ($actor, $role): void {
        expect($actor->roles()->detach($role))->toBe(1);
    });

    expect($actor->hasRole($role, global: true))->toBeFalse();
});

it('returns zero when an observer vetoes a role assignment pivot update', function () {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $role = Role::findOrCreate('editor');
    $restriction = Role::findOrCreate('member');
    $actor->assignRole($role, global: true);
    RoleAssignment::updating(fn () => false);

    $updated = $actor->roles()->updateExistingPivot($role, ['only_for_role_id' => $restriction->getKey()]);

    expect($updated)->toBe(0)
        ->and($actor->roles()->pluck('only_for_role_id')->all())->toBe([null]);
});

it('rolls back earlier grant deletions when a later pivot deletion throws', function () {
    $role = Role::findOrCreate('editor')->givePermissionTo('edit')->givePermissionTo('publish');
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $actor->assignRole($role, global: true);
    expect($actor->permissionNames())->toEqualCanonicalizing(['edit', 'publish']);

    $deletions = 0;
    RolePermission::deleting(function () use (&$deletions): void {
        if (++$deletions === 2) {
            throw new RuntimeException('Grant deletion failed.');
        }
    });

    expect(fn () => $role->permissions()->detach())->toThrow(RuntimeException::class, 'Grant deletion failed.')
        ->and($role->permissions()->pluck('name')->all())->toEqualCanonicalizing(['edit', 'publish'])
        ->and($actor->permissionNames())->toEqualCanonicalizing(['edit', 'publish']);
});

it('uses the writer for scoped role assignments across request boundaries', function (bool $assign) {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $project = projectContext(1);
    $role = Role::findOrCreate('editor', $project)->givePermissionTo('edit');
    if (! $assign) {
        $actor->assignRole($role, context: $project);
    }
    $replica = roleReplica();
    if ($assign) {
        $actor->assignRole($role, context: $project);
    } else {
        $actor->removeRole($role, context: $project);
    }

    withRoleReplica($replica, function () use ($project, $actor, $role, $assign): void {
        Pbac::reset();
        Pbac::inContext($project, function () use ($actor, $project, $role, $assign): void {
            expect($actor->can('edit'))->toBe($assign)
                ->and(Pbac::inspectMany($actor, 'edit', collect([$project]))->first()->allowed())->toBe($assign)
                ->and($actor->hasRole($role))->toBe($assign)
                ->and($actor->permissionNames())->toBe($assign ? ['edit'] : []);
        });
    });
})->with(['new assignment' => true, 'revoked assignment' => false]);

it('resolves a role by name or key before it reaches the replica', function (bool $byName) {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $project = projectContext(1);
    $replica = roleReplica();
    $role = Role::findOrCreate('editor', $project);
    $actor->assignRole($role, context: $project);

    withRoleReplica($replica, function () use ($project, $actor, $role, $byName): void {
        expect($actor->hasRole($byName ? 'editor' : $role->getKey(), context: $project))->toBeTrue();
    });
})->with(['role name' => true, 'role key' => false]);

it('drops inherited access when the writer no longer finds the holder', function () {
    Schema::table('teams', fn (Blueprint $table) => $table->softDeletes());
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = SoftDeletingTeam::create(['name' => 'Team A']);
    $project = projectContext(1);
    $role = Role::findOrCreate('editor', $project)->givePermissionTo('edit');
    $actor->assignRole(Role::findOrCreate('member', $team), context: $team);
    $team->assignRole($role, context: $project);
    $replica = roleReplica();
    $replica->statement('CREATE TABLE teams (id INTEGER, deleted_at TEXT)');
    $replica->table('teams')->insert(['id' => $team->getKey(), 'deleted_at' => null]);

    withRoleReplica($replica, function () use ($project, $actor, $role, $team): void {
        Pbac::inContext($project, function () use ($actor, $project, $role, $team): void {
            expect($actor->can('edit'))->toBeTrue()
                ->and(Pbac::inspectMany($actor, 'edit', collect([$project]))->first()->allowed())->toBeTrue();

            SoftDeletingTeam::query()->whereKey($team->getKey())->delete();
            expect($actor->can('edit'))->toBeFalse()
                ->and(Pbac::inspectMany($actor, 'edit', collect([$project]))->first()->allowed())->toBeFalse()
                ->and($actor->hasRole($role))->toBeFalse()
                ->and($actor->permissionNames())->toBe([]);

            SoftDeletingTeam::withTrashed()->whereKey($team->getKey())->restore();
            expect($actor->can('edit'))->toBeTrue();
        });
    });
});

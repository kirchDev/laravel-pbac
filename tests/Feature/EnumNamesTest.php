<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\User;

enum EnumAbility: string
{
    case Read = 'records.read';
    case Write = 'records.write';
}

enum EnumRole
{
    case Editor;
    case Viewer;
}

enum EnumLevel: int
{
    case First = 1;
}

it('grants, checks and revokes permissions named by enums', function () {
    $user = User::create(['name' => 'Ada', 'email' => 'ada@example.test']);
    $role = Role::findOrCreate(EnumRole::Editor)->givePermissionTo(EnumAbility::Read);
    $user->assignRole(EnumRole::Editor, global: true);

    expect($role->name)->toBe('Editor')
        ->and(Role::findByName(EnumRole::Editor)->is($role))->toBeTrue()
        ->and(Permission::findByName(EnumAbility::Read)->name)->toBe('records.read')
        ->and(Permission::findOrCreate(EnumAbility::Read)->wasRecentlyCreated)->toBeFalse()
        ->and($role->hasPermissionTo(EnumAbility::Read))->toBeTrue()
        ->and($role->hasPermissionTo(EnumAbility::Write))->toBeFalse()
        ->and($user->can(EnumAbility::Read))->toBeTrue()
        ->and(Gate::forUser($user)->allows(EnumAbility::Read))->toBeTrue();

    $role->revokePermissionTo(EnumAbility::Read);

    expect($user->can(EnumAbility::Read))->toBeFalse();
});

it('assigns, syncs and removes roles named by enums', function () {
    $user = User::create(['name' => 'Ada', 'email' => 'ada@example.test']);
    Role::findOrCreate(EnumRole::Editor);
    Role::findOrCreate('Viewer');

    $user->assignRoles(EnumRole::Editor, 'Viewer', global: true);
    expect($user->hasRole('Editor', global: true))->toBeTrue()
        ->and($user->hasRole(EnumRole::Viewer, global: true))->toBeTrue();

    $user->syncRoles([EnumRole::Viewer], global: true);
    expect($user->hasRole(EnumRole::Editor, global: true))->toBeFalse()
        ->and($user->hasRole(EnumRole::Viewer, global: true))->toBeTrue();

    $user->removeRole(EnumRole::Viewer, global: true);
    expect($user->roles()->count())->toBe(0);
});

it('reads an integer-backed enum as a role name, not a key', function () {
    $user = User::create(['name' => 'Ada', 'email' => 'ada@example.test']);
    $first = Role::findOrCreate('editor');
    expect($first->getKey())->toBe(EnumLevel::First->value)
        ->and(fn () => $user->assignRole(EnumLevel::First, global: true))->toThrow(InvalidArgumentException::class);

    $named = Role::findOrCreate(EnumLevel::First);
    $user->assignRole(EnumLevel::First, global: true);

    expect($user->roles()->sole()->is($named))->toBeTrue();
});

it('accepts enum abilities in bulk inspection, discovery and policies', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Ada', 'email' => 'ada@example.test']);
    Role::findOrCreate(EnumRole::Editor)->givePermissionTo(EnumAbility::Read);
    $user->assignRole(EnumRole::Editor, global: true);

    $decisions = Pbac::inspectMany($user, EnumAbility::Read, collect([projectContext(1)]));
    expect($decisions->sole()?->allowed())->toBeTrue()
        ->and(Pbac::permissionCandidates($user, EnumAbility::Read, (new Project)->getMorphClass())->global)->toBeTrue();

    $id = Pbac::policies()->save('reader', appliesTo: 'users', permissions: [EnumAbility::Read]);
    expect(array_keys(Pbac::policies()->enabledEntries()[$id]->permissions))
        ->toBe([Permission::findByName('records.read')->getKey()]);
});

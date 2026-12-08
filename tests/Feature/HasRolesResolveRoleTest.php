<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\User;

it('requires the global flag to target a global role without an active context', function () {
    $user = User::query()->create(['name' => 'A', 'email' => 'a@example.com']);
    Role::findOrCreate('superadmin'); // global

    Pbac::setContext(null);

    expect(fn () => $user->assignRole('superadmin'))
        ->toThrow(InvalidArgumentException::class, 'No active context.');
});

it('assigns the global role when global: true is passed', function () {
    $user = User::query()->create(['name' => 'B', 'email' => 'b@example.com']);
    Role::findOrCreate('superadmin');

    Pbac::setContext(null);

    $user->assignRole('superadmin', global: true);

    expect($user->roles()->pluck('name')->all())->toBe(['superadmin']);
});

it('allows global: true even while another model context is active', function () {
    $user = User::query()->create(['name' => 'C', 'email' => 'c@example.com']);
    Role::findOrCreate('superadmin');

    Pbac::setContext(projectContext(7));

    $user->assignRole('superadmin', global: true);

    expect($user->roles()->pluck('name')->all())->toBe(['superadmin']);
});

it('refuses to silently fall back to a global role when an model scope is active', function () {
    $user = User::query()->create(['name' => 'D', 'email' => 'd@example.com']);
    Role::findOrCreate('superadmin'); // global only

    Pbac::setContext(projectContext(7));

    expect(fn () => $user->assignRole('superadmin'))
        ->toThrow(InvalidArgumentException::class, 'Role [superadmin] not found in the selected context type.');
});

it('resolves the context-specific row when a global row with the same name also exists', function () {
    $user = User::query()->create(['name' => 'E', 'email' => 'e@example.com']);
    $global = Role::findOrCreate('editor'); // global
    $orgRole = Role::findOrCreate('editor', Project::class);

    Pbac::setContext(projectContext(1));
    $user->assignRole('editor');

    expect($user->roles()->pluck('id')->all())->toBe([$orgRole->getKey()])
        ->and($user->roles()->pluck('id')->all())->not->toContain($global->getKey());
});

it('does not bleed a role from another context type', function () {
    $user = User::query()->create(['name' => 'F', 'email' => 'f@example.com']);
    Role::findOrCreate('owner', User::class);

    Pbac::setContext(projectContext(2));

    expect(fn () => $user->assignRole('owner'))
        ->toThrow(InvalidArgumentException::class, 'Role [owner] not found in the selected context type.');
});

it('keeps the ModelNotFoundException when looking up by integer key', function () {
    $user = User::query()->create(['name' => 'G', 'email' => 'g@example.com']);

    expect(fn () => $user->assignRole(9_999_999, global: true))
        ->toThrow(ModelNotFoundException::class);
});

it('returns false from hasRole when the requested role is not resolvable instead of throwing', function () {
    $user = User::query()->create(['name' => 'H', 'email' => 'h@example.com']);

    Pbac::setContext(null);

    expect($user->hasRole('ghost'))->toBeFalse()
        ->and($user->hasRole('superadmin', global: true))->toBeFalse();
});

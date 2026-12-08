<?php

declare(strict_types=1);

use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\User;

it('assigns multiple roles in a single call', function () {
    $user = User::query()->create(['name' => 'Bulk A', 'email' => 'bulk-a@example.com']);

    $editor = Role::findOrCreate('editor');
    $reviewer = Role::findOrCreate('reviewer');

    $user->assignRoles($editor, 'reviewer', global: true);

    expect($user->hasRole('editor', global: true))->toBeTrue()
        ->and($user->hasRole($reviewer, global: true))->toBeTrue();
});

it('is a no-op when assignRoles is called with no role arguments', function () {
    $user = User::query()->create(['name' => 'Bulk B', 'email' => 'bulk-b@example.com']);

    Role::findOrCreate('editor');

    $user->assignRoles(global: true);

    expect($user->roles()->count())->toBe(0);
});

it('deduplicates role keys when bulk assigning the same role multiple times', function () {
    $user = User::query()->create(['name' => 'Bulk C', 'email' => 'bulk-c@example.com']);

    $editor = Role::findOrCreate('editor');

    $user->assignRoles($editor, 'editor', $editor->getKey(), global: true);

    expect($user->roles()->count())->toBe(1);
});

it('removes multiple roles in a single call', function () {
    $user = User::query()->create(['name' => 'Bulk D', 'email' => 'bulk-d@example.com']);

    $editor = Role::findOrCreate('editor');
    $reviewer = Role::findOrCreate('reviewer');
    $auditor = Role::findOrCreate('auditor');

    $user->assignRoles($editor, $reviewer, $auditor, global: true);
    $user->removeRoles('editor', $reviewer, global: true);

    expect($user->hasRole('editor', global: true))->toBeFalse()
        ->and($user->hasRole($reviewer, global: true))->toBeFalse()
        ->and($user->hasRole($auditor, global: true))->toBeTrue();
});

it('requires an explicitly global scope to clear assignments without an active context', function () {
    $user = User::create(['name' => 'Bulk E', 'email' => 'bulk-e@example.com']);
    $user->assignRole(Role::findOrCreate('reviewer'), global: true);

    expect(fn () => $user->syncRoles([]))->toThrow(InvalidArgumentException::class)
        ->and($user->hasRole('reviewer', global: true))->toBeTrue();
});

it('detaches every role when syncRoles receives an empty iterable', function () {
    $user = User::query()->create(['name' => 'Bulk F', 'email' => 'bulk-f@example.com']);

    $editor = Role::findOrCreate('editor');
    $reviewer = Role::findOrCreate('reviewer');

    $user->assignRoles($editor, $reviewer, global: true);
    $user->syncRoles([], global: true);

    expect($user->roles()->count())->toBe(0);
});

it('replaces only roles in the selected scope', function (bool $global, bool $clear, array $expected) {
    $user = User::query()->create(['name' => 'Member', 'email' => 'member@example.com']);
    $user->assignRole(Role::findOrCreate('editor', Project::class), context: projectContext(1));
    $user->assignRole(Role::findOrCreate('owner', Project::class), context: projectContext(2));
    $user->assignRole(Role::findOrCreate('support'), global: true);
    Role::findOrCreate('viewer', $global ? null : Project::class);
    Pbac::setContext(projectContext(1));

    $user->syncRoles($clear ? [] : ['viewer'], global: $global);

    expect($user->roles()->orderBy('name')->pluck('name')->all())->toBe($expected);
})->with([
    'replace context roles' => [false, false, ['owner', 'support', 'viewer']],
    'clear context roles' => [false, true, ['owner', 'support']],
    'replace global roles' => [true, false, ['editor', 'owner', 'viewer']],
    'clear global roles' => [true, true, ['editor', 'owner']],
]);

it('resolves bulk role names against the active model context', function () {
    $user = User::query()->create(['name' => 'Bulk G', 'email' => 'bulk-g@example.com']);

    $ownerOrgOne = Role::findOrCreate('owner', Project::class);

    Pbac::setContext(projectContext(1));

    $user->assignRoles('owner');

    expect($user->roles()->whereKey($ownerOrgOne->getKey())->exists())->toBeTrue()
        ->and($user->roles()->count())->toBe(1);
});

it('accepts a generator as syncRoles input', function () {
    $user = User::query()->create(['name' => 'Bulk H', 'email' => 'bulk-h@example.com']);

    Role::findOrCreate('editor');
    Role::findOrCreate('reviewer');

    $generator = (function () {
        yield 'editor';
        yield 'reviewer';
    })();

    $user->syncRoles($generator, global: true);

    expect($user->hasRole('editor', global: true))->toBeTrue()
        ->and($user->hasRole('reviewer', global: true))->toBeTrue();
});

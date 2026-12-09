<?php

declare(strict_types=1);

use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\UlidPermission;
use KirchDev\Pbac\Tests\Fixtures\UlidRole;
use KirchDev\Pbac\Tests\Fixtures\User;

it('creates ULID-keyed roles and permissions through the migration schema', function () {
    $role = UlidRole::query()->create(['name' => 'ulid-editor']);

    expect($role->getKey())->toBeString()
        ->and(strlen((string) $role->getKey()))->toBe(26)
        ->and($role->getKeyType())->toBe('string');
});

it('runs an end-to-end Gate::allows flow with ULID-keyed role and permission tables', function () {
    $user = User::query()->create(['name' => 'Ulid', 'email' => 'ulid@example.com']);
    $role = UlidRole::query()->create(['name' => 'ulid-editor']);
    $role->givePermissionTo('ulid.posts.update');

    $user->assignRole($role, global: true);

    expect($user->can('ulid.posts.update'))->toBeTrue()
        ->and($user->can('ulid.posts.delete'))->toBeFalse();
});

it('links and disables policies with ULID keys', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    UlidPermission::findOrCreate('read');
    $id = Pbac::policies()->save('reader', 'users', permissions: ['read']);
    expect($id)->toBeString()->and(strlen($id))->toBe(26)
        ->and($user->can('read'))->toBeTrue();
    Pbac::policies()->setEnabled($id, false);
    expect($user->can('read'))->toBeFalse();
});

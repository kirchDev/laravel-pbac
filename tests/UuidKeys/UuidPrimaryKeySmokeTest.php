<?php

declare(strict_types=1);

use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\User;
use KirchDev\Pbac\Tests\Fixtures\UuidPermission;
use KirchDev\Pbac\Tests\Fixtures\UuidRole;

it('creates UUID-keyed roles and permissions through the migration schema', function () {
    $role = UuidRole::query()->create(['name' => 'uuid-editor']);

    expect($role->getKey())->toBeString()
        ->and(strlen((string) $role->getKey()))->toBe(36)
        ->and($role->getKeyType())->toBe('string');
});

it('runs an end-to-end Gate::allows flow with UUID-keyed role and permission tables', function () {
    $user = User::query()->create(['name' => 'Uuid', 'email' => 'uuid@example.com']);
    $role = UuidRole::query()->create(['name' => 'uuid-editor']);
    $role->givePermissionTo('uuid.posts.update');

    $user->assignRole($role, global: true);

    expect($user->can('uuid.posts.update'))->toBeTrue()
        ->and($user->can('uuid.posts.delete'))->toBeFalse();
});

it('links and disables policies with UUID keys', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    UuidPermission::findOrCreate('read');
    $id = Pbac::policies()->save('reader', 'users', permissions: ['read']);
    expect($id)->toBeString()->and(strlen($id))->toBe(36)
        ->and($user->can('read'))->toBeTrue();
    Pbac::policies()->setEnabled($id, false);
    expect($user->can('read'))->toBeFalse();
});

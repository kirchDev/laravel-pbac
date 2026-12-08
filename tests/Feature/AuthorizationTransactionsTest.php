<?php

declare(strict_types=1);

use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\User;

it('authorizes the restored permission name after rolling back a rename', function (bool $quiet) {
    config(['pbac.gate.manage_existing_permissions_only' => false]);
    $actor = User::create(['name' => 'Actor', 'email' => 'actor@example.test']);
    $permission = Permission::findOrCreate('original');
    $actor->assignRole(Role::findOrCreate('reader')->givePermissionTo($permission), global: true);
    expect($actor->can('original'))->toBeTrue()->and($actor->can('temporary'))->toBeFalse();

    DB::beginTransaction();
    try {
        $permission->name = 'temporary';
        $quiet ? $permission->saveQuietly() : $permission->save();
        expect($actor->can('temporary'))->toBeTrue()->and($actor->can('original'))->toBeFalse();
    } finally {
        DB::rollBack();
    }

    expect($actor->can('temporary'))->toBeFalse()->and($actor->can('original'))->toBeTrue();
})->with(['with model events' => false, 'without model events' => true]);

it('restores direct assignments and grants at each rollback boundary', function () {
    $actor = User::create(['name' => 'Actor', 'email' => 'actor@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('read');
    Permission::findOrCreate('write');
    expect($actor->can('read'))->toBeFalse();

    DB::beginTransaction();
    try {
        $actor->assignRole($role, global: true);
        $role->givePermissionTo('write');
        expect($actor->can('read'))->toBeTrue()->and($actor->can('write'))->toBeTrue();
        DB::beginTransaction();
        try {
            $actor->removeRole($role, global: true);
            expect($actor->can('read'))->toBeFalse();
        } finally {
            DB::rollBack();
        }
        expect($actor->can('read'))->toBeTrue();
        DB::beginTransaction();
        try {
            $role->revokePermissionTo('write');
            expect($actor->can('write'))->toBeFalse();
        } finally {
            DB::rollBack();
        }
        expect($actor->can('write'))->toBeTrue();
    } finally {
        DB::rollBack();
    }

    expect($actor->can('read'))->toBeFalse()->and($actor->can('write'))->toBeFalse();
});

it('discards authorization results when Laravel retries a failed commit', function () {
    config(['pbac.gate.manage_existing_permissions_only' => false]);
    $actor = User::create(['name' => 'Actor', 'email' => 'actor@example.test']);
    $permission = Permission::findOrCreate('original');
    $actor->assignRole(Role::findOrCreate('reader')->givePermissionTo($permission), global: true);
    $attempt = 0;
    Event::listen(TransactionCommitting::class, function () use (&$attempt) {
        if ($attempt === 1) {
            throw new PDOException('Serialization failure at commit', 40001);
        }
    });

    DB::transaction(function () use ($actor, $permission, &$attempt) {
        $attempt++;
        expect($actor->can('original'))->toBeTrue()->and($actor->can('temporary'))->toBeFalse();
        if ($attempt === 1) {
            $permission->update(['name' => 'temporary']);
            expect($actor->can('original'))->toBeFalse()->and($actor->can('temporary'))->toBeTrue();
        }
    }, attempts: 2);

    expect($attempt)->toBe(2)->and($actor->can('original'))->toBeTrue()->and($actor->can('temporary'))->toBeFalse();
});

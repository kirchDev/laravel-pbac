<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\StringKeyModel;
use KirchDev\Pbac\Tests\Fixtures\User;

it('rejects a target key that cannot be stored before creating the permission', function (): void {
    $target = (new StringKeyModel)->newFromBuilder(['id' => 'external-record']);
    $role = Role::findOrCreate('reader');

    expect(fn () => $role->givePermissionTo('records.read', $target))
        ->toThrow(InvalidArgumentException::class, 'PBAC target key');

    expect(fn () => $role->permissions()->create(['name' => 'records.read'], [
        'target_type' => $target->getMorphClass(),
        'target_id' => $target->getKey(),
    ]))->toThrow(InvalidArgumentException::class, 'PBAC target key')
        ->and(Permission::query()->where('name', 'records.read')->exists())->toBeFalse();
});

it('rejects incompatible holder keys before resolving roles or writing a pivot', function (): void {
    $holder = (new StringKeyModel)->newFromBuilder(['id' => 'external-holder']);
    $role = Role::findOrCreate('reader');

    foreach ([
        fn () => $holder->assignRole($role, global: true),
        fn () => $holder->removeRole($role, global: true),
        fn () => $holder->syncRoles([], global: true),
        fn () => $holder->roles()->attach($role),
    ] as $write) {
        expect($write)->toThrow(InvalidArgumentException::class, 'PBAC holder key');
    }

    expect($holder->roles()->count())->toBe(0)
        ->and($holder->permissionNames())->toBe([]);
});

it('evaluates a broad grant for a target whose key cannot be stored', function (): void {
    $actor = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('records.read');
    $actor->assignRole($role, global: true);
    $target = (new StringKeyModel)->newFromBuilder(['id' => 'external-record']);

    DB::transaction(function () use ($actor, $role, $target): void {
        expect($actor->can('records.read', $target))->toBeTrue()
            ->and(Pbac::inspectMany($actor, 'records.read', collect([$target]))->first()->allowed())->toBeTrue()
            ->and($role->hasPermissionTo('records.read', $target))->toBeFalse();
    });
});

it('rejects a mixed batch of grants before changing either relation', function (bool $inverse): void {
    $role = Role::findOrCreate('reader');
    $otherRole = Role::findOrCreate('editor');
    $permission = Permission::findOrCreate('records.read');
    $otherPermission = Permission::findOrCreate('records.edit');
    $role->givePermissionTo($permission);
    $relation = $inverse ? $permission->roles() : $role->permissions();
    $existing = $inverse ? $role : $permission;
    $new = $inverse ? $otherRole : $otherPermission;
    $invalid = ['target_type' => StringKeyModel::class, 'target_id' => 'external-record'];

    expect(fn () => $relation->sync([$new->getKey() => [], $existing->getKey() => $invalid]))
        ->toThrow(InvalidArgumentException::class, 'PBAC target key')
        ->and($relation->get()->modelKeys())->toBe([$existing->getKey()]);
})->with([false, true]);

it('accepts a canonical decimal string at the destination integer limit', function (): void {
    $role = Role::findOrCreate('reader');
    $unsigned = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    $largest = (new StringKeyModel)->newFromBuilder(['id' => $unsigned ? '18446744073709551615' : '9223372036854775807']);
    $nextLower = (new StringKeyModel)->newFromBuilder(['id' => $unsigned ? '18446744073709551614' : '9223372036854775806']);
    $tooLarge = (new StringKeyModel)->newFromBuilder(['id' => $unsigned ? '18446744073709551616' : '9223372036854775808']);

    $role->givePermissionTo('records.read', $largest);

    expect($role->hasPermissionTo('records.read', $largest))->toBeTrue()
        ->and($role->hasPermissionTo('records.read', $nextLower))->toBeFalse()
        ->and(fn () => $role->givePermissionTo('records.read', $tooLarge))->toThrow(InvalidArgumentException::class, 'PBAC target key');
});

it('uses the exact stored UUID spelling', function (): void {
    config(['pbac.keys.target_morph_key_type' => 'uuid']);
    $this->restoreBaselineSchema();
    $role = Role::findOrCreate('reader');
    $lowercase = (new StringKeyModel)->newFromBuilder(['id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479']);
    $uppercase = (new StringKeyModel)->newFromBuilder(['id' => strtoupper($lowercase->getKey())]);

    $role->givePermissionTo('records.read', $lowercase);

    expect($role->hasPermissionTo('records.read', $lowercase))->toBeTrue()
        ->and($role->hasPermissionTo('records.read', $uppercase))->toBeFalse();

    if (in_array(DB::connection()->getDriverName(), ['pgsql', 'mariadb'], true)) {
        expect(fn () => $role->givePermissionTo('records.read', $uppercase))
            ->toThrow(InvalidArgumentException::class, 'PBAC target key');
    } else {
        $role->givePermissionTo('records.read', $uppercase);
        expect($role->hasPermissionTo('records.read', $uppercase))->toBeTrue();
    }
});

it('limits role relations to holders with compatible keys', function (): void {
    Schema::create('string_key_models', function (Blueprint $table): void {
        $table->string('id')->primary();
    });
    DB::table('string_key_models')->insert([['id' => '42'], ['id' => 'external-holder']]);
    $holder = StringKeyModel::findOrFail('42');
    $role = Role::findOrCreate('reader');
    $holder->assignRole($role, global: true);

    expect(StringKeyModel::with('roles')->orderBy('id')->get()->map(fn ($model) => $model->roles->modelKeys())->all())
        ->toBe([[$role->getKey()], []])
        ->and(StringKeyModel::whereHas('roles')->pluck('id')->all())->toBe(['42']);

    $filtered = $holder->roles()->wherePivot('model_id', 'external-holder');

    expect($filtered->count())->toBe(0)
        ->and(fn () => $filtered->detach())->toThrow(InvalidArgumentException::class, 'PBAC holder key')
        ->and($holder->roles()->count())->toBe(1);
});

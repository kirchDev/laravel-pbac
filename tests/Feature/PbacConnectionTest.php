<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\User;

it('denies managed abilities for holders outside the PBAC connection', function () {
    config([
        'database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'pbac.policies' => ['reader' => ExampleAccessPolicy::class],
    ]);

    Permission::findOrCreate('records.read');
    Pbac::policies()->save('reader', appliesTo: 'users', permissions: ['records.read']);
    $holder = (new User)->setConnection('other');

    expect($holder->can('records.read'))->toBeFalse();
    expect(Pbac::lastDecision()?->reason())->toBe('pbac.connection_mismatch');

    Gate::define('local.read', fn (User $user): bool => true);
    expect($holder->can('local.read'))->toBeTrue();
});

it('uses the named PBAC connection for migrations, assignments, grants and policies', function () {
    config([
        'database.connections.pbac_store' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'database.connections.pbac_history' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'pbac.connection' => 'pbac_store',
        'pbac.policies' => ['reader' => ExampleAccessPolicy::class],
    ]);

    $this->artisan('migrate', [
        '--database' => 'pbac_history',
        '--realpath' => true,
        '--path' => [realpath(__DIR__.'/../../database/migrations')],
    ])->assertSuccessful();

    expect(Schema::connection('pbac_store')->hasTable('roles'))->toBeTrue();
    Schema::connection('pbac_store')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
    });

    $holder = User::on('pbac_store')->create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('records.read');
    $holder->assignRole($role, global: true);

    expect($holder->hasRole($role, global: true))->toBeTrue()
        ->and($holder->permissionNames())->toBe(['records.read'])
        ->and($holder->can('records.read'))->toBeTrue();

    Pbac::policies()->save('reader', appliesTo: 'users', permissions: ['records.read']);
    $holder->removeRole($role, global: true);
    expect($holder->can('records.read'))->toBeTrue();
});

it('preserves the holder when a permanent delete is rejected on another connection', function () {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::connection('other')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
    });
    $holder = User::on('other')->create(['name' => 'Reader', 'email' => 'reader@example.test']);

    expect(fn () => $holder->delete())->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(User::on('other')->find($holder->getKey()))->not->toBeNull();
});

it('denies mismatched targets and contexts in single and batched checks', function () {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('records.read');
    $holder->assignRole($role, global: true);

    $project = projectContext(1);
    $other = (clone $project)->setConnection('other');
    expect($holder->can('records.read', $project))->toBeTrue()
        ->and($holder->can('records.read', $other))->toBeFalse();

    $owned = new ContextOwnedProject;
    $owned->forceFill(['id' => 2]);
    $owned->ownerContext = $other;
    $decisions = Pbac::inspectMany($holder, 'records.read', collect([$project, $other, $owned]));
    expect($decisions->map(fn ($decision) => $decision?->reason())->all())->toBe([
        'pbac.role_permission_allowed',
        'pbac.connection_mismatch',
        'pbac.connection_mismatch',
    ]);

    Pbac::setContext([$project, $other]);
    expect($holder->can('records.read'))->toBeFalse()
        ->and($holder->permissionNames())->toBe([]);
});

it('rejects mismatched models before writing assignments, grants or policies', function () {
    config([
        'database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'pbac.policies' => ['reader' => ExampleAccessPolicy::class],
    ]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $otherHolder = (new User)->setConnection('other');
    $role = Role::findOrCreate('reader');
    $otherRole = (clone $role)->setConnection('other');
    $otherProject = (new Project)->setConnection('other');

    expect(fn () => $otherHolder->roles())->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and($otherHolder->hasRole($role, global: true))->toBeFalse()
        ->and(fn () => $holder->assignRole($otherRole, global: true))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(fn () => $holder->roles()->attach($otherRole))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(fn () => $role->givePermissionTo('records.read', $otherProject))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(fn () => Pbac::policies()->save('reader', 'users', allPermissions: true, context: $otherProject))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and($holder->roles()->count())->toBe(0)
        ->and(Permission::query()->count())->toBe(0)
        ->and(Pbac::policies()->entries())->toBeEmpty();
});

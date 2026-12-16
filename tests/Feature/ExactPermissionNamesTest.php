<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\User;

beforeEach(function () {
    if (Schema::getConnection()->getDriverName() === 'sqlite') {
        Schema::table('permissions', fn (Blueprint $table) => $table->string('name')->collation('NOCASE')->change());
    }
});

it('finds permissions by exact name and respects the unique index when creating one', function () {
    $permission = Permission::findOrCreate('reports.read');
    $role = Role::findOrCreate('reader')->givePermissionTo($permission);

    expect(Permission::findByName('reports.read')->is($permission))->toBeTrue();
    expect(fn () => Permission::findByName('Reports.Read'))->toThrow(ModelNotFoundException::class);

    $permissionCount = Permission::count();
    expect($role->hasPermissionTo('Reports.Read'))->toBeFalse()
        ->and($role->revokePermissionTo('Reports.Read'))->toBe($role)
        ->and(Permission::count())->toBe($permissionCount);

    if (Schema::getConnection()->getDriverName() === 'pgsql') {
        expect(Permission::findOrCreate('Reports.Read')->is($permission))->toBeFalse();
    } else {
        expect(fn () => Permission::findOrCreate('Reports.Read'))->toThrow(UniqueConstraintViolationException::class);
    }

    expect(Permission::findOrCreate('reports.read')->is($permission))->toBeTrue()
        ->and($role->hasPermissionTo('reports.read'))->toBeTrue();
});

it('lets Laravel decide a different spelling of a managed permission', function (string $ability) {
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('reports.read');
    $user->assignRole($role, global: true);
    Gate::define($ability, fn (): bool => false);

    expect($user->can('reports.read'))->toBeTrue()
        ->and($user->can($ability))->toBeFalse()
        ->and($user->can('reports.read'))->toBeTrue();
})->with(['different case' => 'Reports.Read', 'accent' => 'reports.réad', 'trailing space' => 'reports.read ']);

it('rolls back policy creation and replacement when a permission spelling differs', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    Permission::findOrCreate('reports.read');
    Permission::findOrCreate('reports.edit');
    $policies = Pbac::policies();
    $id = $policies->save('reader', 'guests', permissions: ['reports.read']);

    expect(fn () => $policies->save('reader', 'guests', permissions: ['Reports.Read']))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $policies->save('reader', 'users', permissions: ['reports.edit', 'Reports.Read'], id: $id))
        ->toThrow(ModelNotFoundException::class);

    expect($policies->entries())->toHaveCount(1)
        ->and(Gate::forUser(null)->allows('reports.read'))->toBeTrue()
        ->and(Gate::forUser(null)->allows('reports.edit'))->toBeFalse();
});

<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Team;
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

it('rejects a directly saved PBAC model after switching connections', function (string $modelClass, string $method, bool $copiedName) {
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $localRole = Role::findOrCreate('local-reader');
    $localPermission = Permission::findOrCreate('records.read');

    config([
        'database.connections.other' => [
            'name' => $copiedName ? DB::getDefaultConnection() : 'other',
            'driver' => 'sqlite',
            'database' => ':memory:',
        ],
        'pbac.connection' => 'other',
    ]);
    $this->artisan('migrate', [
        '--database' => 'other',
        '--realpath' => true,
        '--path' => [realpath(__DIR__.'/../../database/migrations')],
    ])->assertSuccessful();

    $foreign = new $modelClass(['name' => 'archive']);
    expect($foreign->{$method}())->toBeTrue();

    config(['pbac.connection' => DB::getDefaultConnection()]);

    if ($foreign instanceof Role) {
        expect($foreign->getKey())->toBe($localRole->getKey())
            ->and(fn () => $holder->assignRole($foreign, global: true))->toThrow(InvalidArgumentException::class, 'PBAC connection');
    } else {
        expect($foreign->getKey())->toBe($localPermission->getKey())
            ->and(fn () => $localRole->givePermissionTo($foreign))->toThrow(InvalidArgumentException::class, 'PBAC connection');
    }

    expect($holder->roles()->count())->toBe(0)
        ->and($localRole->permissions()->count())->toBe(0);

    config(['pbac.connection' => 'other']);
    expect($foreign->fresh()?->name)->toBe('archive');
    if ($foreign instanceof Role) {
        expect($foreign->permissions()->count())->toBe(0);
    } else {
        expect($foreign->roles()->count())->toBe(0);
    }
})->with([[Role::class], [Permission::class]])->with(['save', 'saveOrIgnore'])->with([false, true]);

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

it('requires the resolved PBAC connection even when another connection has the same name', function (bool $useWriteConnection) {
    $default = DB::getDefaultConnection();
    config(['database.connections.other' => [
        'name' => $default,
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]]);
    $connection = $useWriteConnection ? $default.'::write' : 'other';
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('records.read');
    $holder->assignRole($role, global: true);

    expect($holder->can('records.read'))->toBeTrue()
        ->and(User::on($default)->findOrFail($holder->getKey())->can('records.read'))->toBeTrue();

    $foreign = (new User)->setConnection($connection);
    expect($foreign->can('records.read'))->toBeFalse()
        ->and(Pbac::lastDecision()?->reason())->toBe('pbac.connection_mismatch')
        ->and(fn () => $foreign->roles())->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(fn () => Role::on($connection))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(fn () => Permission::on($connection))->toThrow(InvalidArgumentException::class, 'PBAC connection');

    Schema::connection('other')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
    });
    $foreign = (new User(['name' => 'Foreign', 'email' => 'foreign@example.test']))->setConnection('other');
    $foreign->save();

    expect(fn () => $foreign->delete())->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(User::on('other')->whereKey($foreign->getKey())->exists())->toBeTrue()
        ->and($holder->fresh())->not->toBeNull()
        ->and($holder->hasRole($role, global: true))->toBeTrue();
})->with([false, true]);

it('hydrates holders on the configured connection when a copied configuration has a distinct name', function () {
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $holder->assignRole(Role::findOrCreate('reader')->givePermissionTo('records.read'), global: true);

    config(['database.connections.other' => array_replace(DB::connection()->getConfig(), [
        'name' => 'other',
        'driver' => 'sqlite',
        'database' => ':memory:',
    ])]);
    Schema::connection('other')->create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
    });
    User::on('other')->create(['name' => 'Other reader', 'email' => 'other@example.test']);

    $other = User::on('other')->findOrFail($holder->getKey());

    expect($other->getConnection())->toBe(DB::connection('other'))
        ->and($other->can('records.read'))->toBeFalse()
        ->and(Pbac::lastDecision()?->reason())->toBe('pbac.connection_mismatch');
});

it('rejects eager loading roles for mixed-connection holders in either order', function (bool $otherFirst) {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $other = (new User)->setConnection('other');
    $holders = new Collection($otherFirst ? [$other, $holder] : [$holder, $other]);

    expect(fn () => $holders->load('roles'))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and($holder->relationLoaded('roles'))->toBeFalse()
        ->and($other->relationLoaded('roles'))->toBeFalse();
})->with([false, true]);

it('rejects eager loading mixed-connection role and permission models with matching keys', function (string $relation, bool $otherFirst) {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $permission = Permission::findOrCreate('records.read');
    $role = Role::findOrCreate('reader')->givePermissionTo($permission);
    $model = $relation === 'permissions' ? $role : $permission;
    $other = (clone $model)->setConnection('other');
    $models = new Collection($otherFirst ? [$other, $model] : [$model, $other]);

    expect(fn () => $models->load($relation))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and($model->relationLoaded($relation))->toBeFalse()
        ->and($other->relationLoaded($relation))->toBeFalse();
})->with(['permissions', 'roles'])->with([false, true]);

it('rejects a late connection mismatch before saving any model in a relation batch', function (string $path, string $method) {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader');
    $permission = Permission::findOrCreate('records.read');
    if ($path === 'holder.roles') {
        $role->givePermissionTo($permission);
    } else {
        $holder->assignRole($role, global: true);
    }

    config(['pbac.connection' => 'other']);
    try {
        $this->artisan('migrate', [
            '--database' => 'other',
            '--realpath' => true,
            '--path' => [realpath(__DIR__.'/../../database/migrations')],
        ])->assertSuccessful();
        $other = $path === 'role.permissions' ? Permission::findOrCreate('records.archive') : Role::findOrCreate('archivist');
    } finally {
        config(['pbac.connection' => null]);
    }

    [$relation, $local] = match ($path) {
        'holder.roles' => [$holder->roles(), $role],
        'role.permissions' => [$role->permissions(), $permission],
        'permission.roles' => [$permission->roles(), $role],
    };
    $models = $method === 'saveMany' ? [$local, $other] : new Collection([$local, $other]);

    expect($holder->can('records.read'))->toBeFalse()
        ->and(fn () => $relation->{$method}($models))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and($relation->count())->toBe(0)
        ->and($holder->can('records.read'))->toBeFalse();
})->with(['holder.roles', 'role.permissions', 'permission.roles'])->with(['saveMany', 'saveManyQuietly']);

it('rejects mismatched models before starting a pivot transaction', function (string $path, string $method) {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader');
    $permission = Permission::findOrCreate('records.read');
    [$relation, $related] = match ($path) {
        'holder.roles' => [$holder->roles(), $role],
        'role.permissions' => [$role->permissions(), $permission],
        'permission.roles' => [$permission->roles(), $role],
    };
    $foreign = (clone $related)->setConnection('other');
    $arguments = match ($method) {
        'updateExistingPivotOrFail' => [$foreign, []],
        'syncWithPivotValuesOrFail' => [new Collection([$related, $foreign]), []],
        default => [new Collection([$related, $foreign])],
    };

    $transactions = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactions): void {
        $transactions++;
    });
    expect(fn () => $relation->{$method}(...$arguments))->toThrow(InvalidArgumentException::class, 'PBAC connection');
    expect($transactions)->toBe(0)
        ->and($relation->count())->toBe(0);
})->with(['holder.roles', 'role.permissions', 'permission.roles'])->with([
    'attachOrFail',
    'detachOrFail',
    'syncOrFail',
    'syncWithoutDetachingOrFail',
    'syncWithPivotValuesOrFail',
    'toggleOrFail',
    'updateExistingPivotOrFail',
]);

it('loads PBAC relation aggregates only for models selected on the PBAC connection', function (string $path) {
    config(['database.connections.other' => [
        'name' => DB::getDefaultConnection(),
        'driver' => 'sqlite',
        'database' => ':memory:',
    ]]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('records.read');
    $holder->assignRole($role, global: true);
    $permission = Permission::findOrCreate('records.read');
    [$local, $relation, $value] = match ($path) {
        'holder.roles' => [$holder, 'roles', 'reader'],
        'role.permissions' => [$role, 'permissions', 'records.read'],
        'permission.roles' => [$permission, 'roles', 'reader'],
    };
    $foreign = (clone $local)->setConnection('other');
    $models = new Collection([$local, $foreign]);

    $connection = DB::connection(config('pbac.connection'));
    $models->filter(fn (Model $model): bool => DB::connection($model->getConnectionName()) === $connection)
        ->loadMax($relation, 'name');

    $attribute = $relation.'_max_name';
    expect($local->getAttribute($attribute))->toBe($value)
        ->and($foreign->getAttributes())->not->toHaveKey($attribute);
})->with(['holder.roles', 'role.permissions', 'permission.roles']);

it('allows targets and contexts on another connection in single and batched checks', function () {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $role = Role::findOrCreate('reader')->givePermissionTo('records.read');
    $holder->assignRole($role, global: true);

    $project = projectContext(1);
    $other = (clone $project)->setConnection('other');
    expect($holder->can('records.read', $project))->toBeTrue()
        ->and($holder->can('records.read', $other))->toBeTrue();

    $owned = new ContextOwnedProject;
    $owned->forceFill(['id' => 2]);
    $owned->ownerContext = $other;
    $decisions = Pbac::inspectMany($holder, 'records.read', collect([$project, $other, $owned]));
    expect($decisions->map(fn ($decision) => $decision?->reason())->all())->toBe([
        'pbac.role_permission_allowed',
        'pbac.role_permission_allowed',
        'pbac.role_permission_allowed',
    ]);

    Pbac::setContext([$project, $other]);
    expect($holder->can('records.read'))->toBeTrue()
        ->and($holder->permissionNames())->toBe(['records.read']);
});

it('writes and removes grants and assignments for targets and contexts on another connection', function () {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $context = Team::create(['name' => 'Readers'])->setConnection('other');
    $target = projectContext(2)->setConnection('other');
    $role = Role::findOrCreate('reader', $context)->givePermissionTo('records.read', $target);

    $holder->assignRole($role, context: $context);

    expect($holder->hasRole($role, context: $context))->toBeTrue()
        ->and($role->hasPermissionTo('records.read', $target))->toBeTrue()
        ->and($holder->can('records.read', $target))->toBeFalse();

    Pbac::inContext($context, function () use ($holder, $role, $target): void {
        expect($holder->can('records.read', $target))->toBeTrue();

        $role->revokePermissionTo('records.read', $target);
        expect($holder->can('records.read', $target))->toBeFalse();

        $holder->syncRoles([]);
        expect($holder->hasRole($role))->toBeFalse();
    });
});

it('saves and applies policies with a context on another connection', function () {
    config([
        'database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'pbac.policies' => ['reader' => ExampleAccessPolicy::class],
    ]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $context = projectContext(1)->setConnection('other');
    Permission::findOrCreate('records.read');

    Pbac::policies()->save('reader', 'users', permissions: ['records.read'], context: $context);

    expect($holder->can('records.read'))->toBeFalse()
        ->and(Pbac::inContext($context, fn () => $holder->can('records.read')))->toBeTrue();
});

it('resolves a context on its own connection when assigning a role from the console', function () {
    config([
        'database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'pbac.connection' => DB::getDefaultConnection(),
    ]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    Schema::connection('other')->create('projects', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('other');

    try {
        $context = projectContext(1);
        $role = Role::findOrCreate('reader', $context);

        $options = [
            'identifier' => (string) $holder->getKey(),
            'role' => 'reader',
            '--context-type' => $context->getMorphClass(),
            '--context-id' => (string) $context->getKey(),
        ];
        $this->artisan('pbac:role:assign', $options)->assertSuccessful();
        expect($holder->hasRole($role, context: $context))->toBeTrue();
    } finally {
        DB::setDefaultConnection($previous);
    }
});

it('rejects mismatched holders and storage models before writing assignments or grants', function () {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $holder = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $otherHolder = (new User)->setConnection('other');
    $role = Role::findOrCreate('reader');
    $otherRole = (clone $role)->setConnection('other');
    $permission = Permission::findOrCreate('records.read');
    $otherPermission = (clone $permission)->setConnection('other');

    expect(fn () => $otherHolder->roles())->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and($otherHolder->hasRole($role, global: true))->toBeFalse()
        ->and(fn () => $holder->assignRole($otherRole, global: true))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(fn () => $holder->roles()->attach($otherRole))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and(fn () => $role->givePermissionTo($otherPermission))->toThrow(InvalidArgumentException::class, 'PBAC connection')
        ->and($holder->roles()->count())->toBe(0)
        ->and($role->hasPermissionTo($permission))->toBeFalse();
});

it('runs migrations on the direct endpoint of a pooled PBAC connection', function () {
    config([
        'database.connections.pooled' => [...DB::connection()->getConfig(), 'name' => 'pooled', 'direct' => ['application_name' => 'direct']],
        'pbac.connection' => 'pooled',
        'pbac.table_names.assignment_locks' => 'pooled_assignment_locks',
    ]);
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000009_create_assignment_locks.php';
    $connections = [];
    DB::listen(function (QueryExecuted $query) use (&$connections): void {
        if (str_contains($query->sql, 'pooled_assignment_locks')) {
            $connections[] = $query->connection->getNameWithReadWriteType();
        }
    });

    app('migrator')->usingConnection('pooled', function () use ($migration): void {
        $migration->up();
        $migration->down();
    });
    DB::purge('pooled');
    DB::purge('pooled::direct');

    expect($connections)->not->toBeEmpty()
        ->and(array_unique($connections))->toBe(['pooled::direct']);
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'pgsql' || ! method_exists(DB::connection(), 'hasDirectConnection'),
    'Needs PostgreSQL and a Laravel version with direct connections.',
);

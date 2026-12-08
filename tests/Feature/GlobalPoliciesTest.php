<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\User;

it('allows a managed permission through an application policy without a role', function () {
    config(['pbac.policies' => ['public-records' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    Permission::findOrCreate('records.read');

    Pbac::policies()->save('public-records', appliesTo: 'users', permissions: ['records.read']);

    expect(Gate::forUser($user)->allows('records.read'))->toBeTrue();
});

it('lists and disables a single policy even when its application class is unavailable', function () {
    config(['pbac.policies' => ['public-records' => ExampleAccessPolicy::class]]);
    $first = Pbac::policies()->save('public-records', appliesTo: 'all', allPermissions: true);
    $second = Pbac::policies()->save('public-records', appliesTo: 'guests', allPermissions: true);
    config(['pbac.policies' => []]);
    $this->artisan('pbac:policy')->expectsOutputToContain('public-records')->assertSuccessful();
    $this->artisan('pbac:policy', ['--disable' => $first])->assertSuccessful();

    $entries = Pbac::policies()->entries()->keyBy('id');
    expect((bool) $entries[$first]->enabled)->toBeFalse()
        ->and($entries[$first]->applies_to)->toBe('all')
        ->and((bool) $entries[$second]->enabled)->toBeTrue();
});

it('checks policies before a cached role grant and never caches the policy answer', function () {
    $user = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
    $user->assignRole(Role::findOrCreate('admin')->givePermissionTo('edit'), global: true);
    expect($user->can('edit'))->toBeTrue();
    config(['pbac.policies' => ['ban' => ExampleAccessPolicy::class]]);
    $id = Model::withoutEvents(fn () => Pbac::policies()->save('ban', appliesTo: 'users', allPermissions: true));

    $outcome = false;
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(function () use (&$outcome) {
        return $outcome;
    }));
    expect($user->can('edit'))->toBeFalse()
        ->and(Pbac::lastDecision()->reason())->toBe('pbac.policy_denied')
        ->and($user->permissionNames())->toBe(['edit']);
    $outcome = null;
    expect($user->can('edit'))->toBeTrue();
    $outcome = false;
    expect($user->can('edit'))->toBeFalse();
    Pbac::policies()->setEnabled($id, false);
    expect($user->can('edit'))->toBeTrue();
});

it('preserves Laravel fall-through for unknown abilities and considers only all-permission denials', function () {
    $user = User::create(['name' => 'User', 'email' => 'user@example.test']);
    Gate::define('native', fn (?User $user) => true);
    Permission::findOrCreate('managed');
    config(['pbac.policies' => ['rules' => ExampleAccessPolicy::class]]);
    Pbac::policies()->save('rules', appliesTo: 'all', permissions: ['managed']);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => false));
    expect($user->can('native'))->toBeTrue()->and(Gate::forUser(null)->allows('native'))->toBeTrue();
    $id = Pbac::policies()->save('rules', appliesTo: 'guests', allPermissions: true);
    expect(Gate::forUser(null)->allows('native'))->toBeFalse()->and($user->can('native'))->toBeTrue();
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => true));
    expect(Gate::forUser(null)->allows('undeclared'))->toBeFalse();
    config(['pbac.gate.manage_existing_permissions_only' => false]);
    expect(Gate::forUser(null)->allows('native'))->toBeFalse();
    Pbac::policies()->setEnabled($id, false);
    expect($user->can('native'))->toBeFalse();
});

it('passes guest and original Gate arguments including class-only targets', function () {
    config(['pbac.policies' => ['create' => ExampleAccessPolicy::class]]);
    Permission::findOrCreate('create');
    $context = Project::create(['name' => 'Workspace']);
    $record = Project::create(['name' => 'Document']);
    Pbac::setContext($context);
    Pbac::policies()->save('create', appliesTo: 'guests', allPermissions: true);
    $seen = [];
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(function (...$arguments) use (&$seen) {
        $seen[] = $arguments;

        return true;
    }));
    expect(Gate::forUser(null)->allows('create', [Project::class, 'draft']))->toBeTrue()
        ->and(Gate::forUser(null)->allows('create', [$record, 42]))->toBeTrue()
        ->and($seen)->toBe([
            [null, 'create', $context, null, [Project::class, 'draft']],
            [null, 'create', $context, $record, [$record, 42]],
        ]);
});

it('matches active context, record owner and the context itself independently for denials and allowances', function () {
    config(['pbac.policies' => ['archive' => ExampleAccessPolicy::class]]);
    Permission::findOrCreate('edit');
    $user = User::create(['name' => 'User', 'email' => 'user@example.test']);
    $a = Project::create(['name' => 'A']);
    $b = Project::create(['name' => 'B']);
    $record = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $record->ownerContext = $b;
    $entries = [];
    foreach ([$a, $b] as $context) {
        $entries[] = Pbac::policies()->save('archive', appliesTo: 'all', permissions: ['edit'], context: $context);
    }
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => false));
    $user->assignRole(Role::findOrCreate('admin')->givePermissionTo('edit'), global: true);
    expect($user->can('edit', $a))->toBeFalse()
        ->and($user->can('edit', $record))->toBeFalse()
        ->and($user->can('edit'))->toBeTrue();
    Pbac::setContext($a);
    foreach ($entries as $id) {
        Pbac::policies()->setEnabled($id, false);
        expect($user->can('edit', $record))->toBeFalse();
        Pbac::policies()->setEnabled($id, true);
    }
    $user->removeRoles('admin', global: true);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => true));
    expect($user->can('edit', $record))->toBeFalse()
        ->and($user->can('edit', $b))->toBeFalse()
        ->and($user->can('edit', $a))->toBeTrue();
    Pbac::setContext($b);
    expect($user->can('edit', $record))->toBeTrue();
    Pbac::setContext(null);
    expect($user->can('edit', $record))->toBeFalse();
});

it('denies on any matching error or denial in the presence of an independent allowance', function () {
    config(['pbac.policies' => ['allow' => ExampleAccessPolicy::class, 'fails' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    Permission::findOrCreate('read');
    Pbac::policies()->save('allow', 'all', allPermissions: true);
    expect($user->can('read'))->toBeTrue()->and($user->permissionNames())->toBe([]);
    $id = Pbac::policies()->save('fails', 'all', allPermissions: true);
    config(['pbac.policies.fails' => 'App\\MissingPolicy']);
    $loader = static function (string $class): void {
        if ($class === 'App\\MissingPolicy') {
            throw new Error('Autoload failed');
        }
    };
    spl_autoload_register($loader, prepend: true);
    try {
        expect($user->can('read'))->toBeFalse();
    } finally {
        spl_autoload_unregister($loader);
    }
    expect($user->can('read'))->toBeFalse();
    config(['pbac.policies' => []]);
    expect($user->can('read'))->toBeFalse();
    Pbac::policies()->setEnabled($id, false);
    config(['pbac.policies' => ['allow' => ExampleAccessPolicy::class]]);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => throw new RuntimeException('Broken policy')));
    expect($user->can('read'))->toBeFalse();
});

it('rejects invalid entries atomically and never widens the last permission link to all', function () {
    config(['pbac.policies' => ['public' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA foreign_keys = ON');
    }
    $read = Permission::findOrCreate('read');
    Permission::findOrCreate('write');
    $store = Pbac::policies();
    expect(fn () => $store->save('missing', 'all'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->save('public', ''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->save('public', 'all', permissions: ['read', 'missing']))->toThrow(ModelNotFoundException::class)
        ->and($store->entries())->toBeEmpty();
    $id = $store->save('public', 'users', permissions: ['read']);
    expect(fn () => $store->save('public', 'guests', true, ['write', 'missing'], id: $id))->toThrow(ModelNotFoundException::class);
    expect($user->can('read'))->toBeTrue()->and($user->can('write'))->toBeFalse()
        ->and(Gate::forUser(null)->allows('read'))->toBeFalse();
    $read->delete();
    expect(DB::table('policy_has_permissions')->count())->toBe(0);
    expect($user->can('write'))->toBeFalse();
    $store->save('public', 'users', permissions: ['write'], id: $id);
    expect($user->can('write'))->toBeTrue();
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000010_create_policies.php';
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Remove stored policies')
        ->and($user->can('write'))->toBeTrue();
});

it('compares string context keys and morph aliases exactly on every database', function () {
    config(['pbac.policies' => ['sealed' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
    $user->assignRole(Role::findOrCreate('admin')->givePermissionTo('read'), global: true);
    $makeContext = function (string $alias, string $key): Model {
        $scope = new class extends Model
        {
            public $incrementing = false;

            protected $keyType = 'string';

            public string $alias;

            public function getMorphClass(): string
            {
                return $this->alias;
            }
        };
        $scope->alias = $alias;
        $scope->exists = true;
        $scope->setRawAttributes(['id' => $key], sync: true);

        return $scope;
    };
    $original = $makeContext('Group', 'aBc');
    Pbac::policies()->save('sealed', 'all', true, context: $original);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => false));
    foreach ([['group', 'aBc'], ['Group', 'abc'], ['Group', 'aBc ']] as [$type, $key]) {
        Pbac::setContext($makeContext($type, $key));
        expect($user->can('read'))->toBeTrue();
    }
    Pbac::setContext($original);
    expect($user->can('read'))->toBeFalse();
});

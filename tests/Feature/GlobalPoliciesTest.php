<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Contracts\HasPbacContext;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\SoftDeletingTeam;
use KirchDev\Pbac\Tests\Fixtures\User;

it('allows a managed permission through an application policy without a role', function () {
    config(['pbac.policies' => ['public-records' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    Permission::findOrCreate('records.read');

    Pbac::policies()->save('public-records', appliesTo: 'users', permissions: ['records.read']);

    expect(Gate::forUser($user)->allows('records.read'))->toBeTrue();
});

it('preserves policy denials for an invalid actor and refuses policy allowances', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    Permission::findOrCreate('read');
    Pbac::policies()->save('reader', 'all', allPermissions: true);
    $authorizer = app(Authorizer::class);
    $reason = fn (string $ability) => $authorizer->inspect('invalid actor', $ability)?->reason();

    foreach ([null, true] as $answer) {
        app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => $answer));
        expect($reason('read'))->toBe('pbac.actor_not_model')
            ->and($reason('unmanaged'))->toBe('pbac.actor_not_model');
    }

    foreach ([fn () => false, fn () => throw new RuntimeException('Broken policy')] as $callback) {
        app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy($callback));
        expect($reason('read'))->toBe('pbac.policy_denied')
            ->and($reason('unmanaged'))->toBe('pbac.policy_denied');
    }
});

it('lists, switches and deletes a single policy even when its application class is unavailable', function () {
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
    $this->artisan('pbac:policy', ['--enable' => $first])->assertSuccessful();
    expect((bool) Pbac::policies()->entries()->firstWhere('id', $first)->enabled)->toBeTrue();

    $this->artisan('pbac:policy', ['--delete' => $first, '--no-interaction' => true])->assertFailed();
    $this->artisan('pbac:policy', ['--delete' => $first])
        ->expectsConfirmation("Delete policy entry [{$first}]?", 'no')->assertFailed();
    expect(Pbac::policies()->entries())->toHaveCount(2);
    $this->artisan('pbac:policy', ['--delete' => $first])
        ->expectsConfirmation("Delete policy entry [{$first}]?", 'yes')->assertSuccessful();
    $this->artisan('pbac:policy', ['--delete' => $first, '--force' => true])->assertFailed();
    expect(Pbac::policies()->entries()->pluck('id')->all())->toBe([$second]);
    $this->artisan('pbac:policy', ['--delete' => $second, '--force' => true, '--no-interaction' => true])->assertSuccessful();
    expect(Pbac::policies()->entries())->toBeEmpty();
});

it('rejects conflicting policy actions before changing any entries', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $id = Pbac::policies()->save('reader', 'all', allPermissions: true);
    foreach ([['--enable', '--disable'], ['--enable', '--delete'], ['--disable', '--delete']] as [$first, $second]) {
        $this->artisan('pbac:policy', [$first => $id, $second => $id, '--force' => true])->assertFailed();
    }
    $this->artisan('pbac:policy', ['--disable' => null, '--delete' => $id, '--force' => true])->assertFailed();
    expect((bool) Pbac::policies()->entries()->sole()->enabled)->toBeTrue();
});

it('deletes one stored entry and its links immediately and rejects a stale id', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $read = Permission::findOrCreate('read');
    $write = Permission::findOrCreate('write');
    $store = Pbac::policies();
    $first = $store->save('reader', 'users', permissions: ['read']);
    $second = $store->save('reader', 'users', permissions: ['write']);
    expect($user->can('read'))->toBeTrue();

    $store->delete($first);

    expect($user->can('read'))->toBeFalse()
        ->and($user->can('write'))->toBeTrue()
        ->and(fn () => $store->delete($first))->toThrow(InvalidArgumentException::class, 'Unknown policy entry')
        ->and(fn () => $store->delete($second.'invalid'))->toThrow(InvalidArgumentException::class, 'Invalid policy entry ID')
        ->and($store->entries()->pluck('id')->all())->toBe([$second])
        ->and(DB::table('policy_has_permissions')->where('permission_id', $read->getKey())->exists())->toBeFalse()
        ->and(DB::table('policy_has_permissions')->where('permission_id', $write->getKey())->count())->toBe(1);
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
            [null, 'create', [$context], null, [Project::class, 'draft']],
            [null, 'create', [$context], $record, [$record, 42]],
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

it('retires scoped policy entries only when the persisted context is permanently deleted', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    Schema::table('teams', fn (Blueprint $table) => $table->softDeletes());
    $first = SoftDeletingTeam::create(['name' => 'First']);
    $second = SoftDeletingTeam::create(['name' => 'Second']);
    $store = Pbac::policies();
    Permission::findOrCreate('read');
    $firstId = $first->getKey();
    $removed = $store->save('reader', 'all', permissions: ['read'], context: $first);
    $kept = $store->save('reader', 'all', true, context: $second);
    $global = $store->save('reader', 'users', true);
    $first->delete();
    expect($store->entries()->pluck('id')->all())->toContain($removed);
    $first->restore();
    expect(Pbac::inContext($first, fn () => Gate::forUser(null)->allows('read')))->toBeTrue();
    $first->setAttribute('id', $second->getKey());
    $first->forceDelete();
    $replacement = SoftDeletingTeam::unguarded(fn () => SoftDeletingTeam::create(['id' => $firstId, 'name' => 'New team']));
    expect($store->entries()->pluck('id')->all())->toBe([$kept, $global])
        ->and(Pbac::inContext($replacement, fn () => Gate::forUser(null)->allows('read')))->toBeFalse();
});

it('authorizes only the current permission name after renaming a cached role grant', function () {
    config(['pbac.gate.manage_existing_permissions_only' => false]);
    $actor = User::create(['name' => 'Actor', 'email' => 'actor@example.test']);
    $old = Permission::findOrCreate('old-name');
    $actor->assignRole(Role::findOrCreate('reader')->givePermissionTo($old), global: true);
    expect($actor->can('old-name'))->toBeTrue()->and($actor->can('new-name'))->toBeFalse();
    $old->update(['name' => 'new-name']);
    expect($actor->can('old-name'))->toBeFalse()->and($actor->can('new-name'))->toBeTrue();
});

it('denies when stored policy applicability cannot be loaded', function (bool $ownerFails) {
    $actor = User::create(['name' => 'Actor', 'email' => 'actor@example.test']);
    $actor->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);
    $record = new class extends Model implements HasPbacContext
    {
        public function pbacContext(): ?Model
        {
            throw new RuntimeException('Cannot load owner');
        }
    };
    $record->setRawAttributes(['id' => 1], sync: true);
    $record->exists = true;
    if (! $ownerFails) {
        config(['pbac.table_names.policies' => 'unavailable_policies']);
    }
    $decision = Gate::forUser($actor)->inspect('read', $ownerFails ? [$record] : []);
    expect($decision->denied())->toBeTrue();
})->with(['record ownership' => true, 'policy discovery' => false]);

it('logs a managed denial when the active context identity is unavailable', function () {
    config(['pbac.trace.log.enabled' => true]);
    Permission::findOrCreate('read');
    $context = Project::create(['name' => 'Workspace']);
    Pbac::setContext($context);
    $context->setRawAttributes([], sync: true);

    expect(Gate::forUser(null)->inspect('read')->message())->toBe('pbac.context_resolution_failed');
});

it('stores and checks filtered policies when the permission pivot key is named policy_id', function () {
    config(['pbac.column_names.permission_pivot_key' => 'policy_id', 'pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $this->restoreBaselineSchema();
    $actor = User::create(['name' => 'Actor', 'email' => 'actor@example.test']);
    Permission::findOrCreate('another');
    $read = Permission::findOrCreate('read');
    $store = Pbac::policies();
    $policy = $store->save('reader', 'all', permissions: ['read']);
    expect(DB::table('policy_has_permissions')->value('policy_id'))->toEqual($read->getKey())
        ->and($actor->can('read'))->toBeTrue();
    $store->save('reader', 'all', permissions: [], id: $policy);
    expect($actor->can('read'))->toBeFalse();
});

it('protects a policy save overlapping migration rollback on independent connections', function (bool $rollbackFirst) {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    Permission::findOrCreate('read');
    $driver = DB::getDriverName();
    $settings = array_diff_key(DB::connection()->getConfig(), ['name' => true]);
    $file = null;
    if ($driver === 'sqlite') {
        $file = tempnam(sys_get_temp_dir(), 'pbac-policy-');
        $pdo = DB::connection()->getPdo();
        $pdo->exec('VACUUM INTO '.$pdo->quote($file));
        $settings['database'] = $file;
        $settings['busy_timeout'] = 100;
    }
    config(['database.connections.policy_first' => $settings, 'database.connections.policy_second' => $settings]);
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000010_create_policies.php';
    $rollback = fn () => $migration->down();
    $save = fn () => Pbac::policies()->save('reader', 'all', permissions: ['read']);
    $refused = null;
    $second = DB::connection('policy_second');
    try {
        if ($driver === 'pgsql') {
            $second->statement("SET lock_timeout = '100ms'");
        } elseif ($driver !== 'sqlite') {
            $second->statement('SET SESSION lock_wait_timeout = 1');
            $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        }

        DB::listen(function (QueryExecuted $query) use ($rollbackFirst, $save, $rollback, &$refused) {
            if ($query->connectionName !== 'policy_first' || $refused !== null) {
                return;
            }
            $sql = strtolower($query->sql);
            $atBoundary = $rollbackFirst ? str_starts_with($sql, 'select exists') : str_starts_with($sql, 'insert into') && str_contains($sql, 'policy_has_permissions');
            if ($atBoundary) {
                $refused = false;
                try {
                    DB::usingConnection('policy_second', $rollbackFirst ? $save : $rollback);
                } catch (QueryException $error) {
                    $refused = $error;
                }
            }
        });
        DB::usingConnection('policy_first', $rollbackFirst ? $rollback : $save);
        expect($refused)->toBeInstanceOf(QueryException::class);
        expect($driver === 'pgsql' ? $refused->getCode() : $refused->errorInfo[1])
            ->toBe(match ($driver) {
                'pgsql' => '55P03',
                'sqlite' => 5,
                default => 1205,
            });
        expect($second->getSchemaBuilder()->hasTable('policies'))->toBe(! $rollbackFirst)
            ->and($second->getSchemaBuilder()->hasTable('policy_has_permissions'))->toBe(! $rollbackFirst);
        if (! $rollbackFirst) {
            expect($second->table('policies')->count())->toBe(1)
                ->and($second->table('policy_has_permissions')->count())->toBe(1);
            expect(fn () => DB::usingConnection('policy_second', $rollback))->toThrow(RuntimeException::class, 'Remove stored policies');
        }
    } finally {
        DB::purge('policy_second');
        DB::purge('policy_first');
        if ($file !== null) {
            unlink($file);
        }
    }
})->with(['rollback acquired first' => true, 'save acquired first' => false]);

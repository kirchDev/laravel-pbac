<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\PbacServiceProvider;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use Laravel\Octane\Events\RequestTerminated;

function separatePolicyConnection(): Connection
{
    $replica = DB::build(['name' => 'policy_other'] + DB::connection()->getConfig());
    $replica->statement('CREATE TEMPORARY TABLE policies (id INTEGER, name VARCHAR(100), enabled INTEGER, applies_to VARCHAR(6), all_permissions INTEGER, context_type VARCHAR(100), context_id VARCHAR(100))');
    $replica->statement('CREATE TEMPORARY TABLE policy_has_permissions (policy_id INTEGER, permission_id INTEGER)');
    $replica->statement('CREATE TEMPORARY TABLE permissions (id INTEGER, name VARCHAR(100))');

    return $replica;
}

beforeEach(function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
});

it('loads one policy list across abilities, audiences and contexts but evaluates each check', function () {
    $project = Project::create(['name' => 'Workspace']);
    Permission::findOrCreate('read');
    Permission::findOrCreate('edit');
    Pbac::policies()->save('reader', 'all', allPermissions: true, permissions: ['read', 'edit']);
    $calls = 0;
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(function () use (&$calls) {
        return ++$calls % 2 === 1;
    }));

    DB::enableQueryLog();
    expect(Gate::forUser(null)->allows('read'))->toBeTrue()
        ->and(Pbac::inContext($project, fn () => Gate::forUser($project)->allows('edit')))->toBeFalse()
        ->and(Gate::forUser(null)->allows('read'))->toBeTrue()
        ->and($calls)->toBe(3);
    $queries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'policies'));
    DB::disableQueryLog();
    expect($queries)->toHaveCount(1);
});

it('sees policy changes from another request at the next worker boundary', function (bool $octane) {
    if ($octane) {
        config(['pbac.register_octane_reset_listener' => true]);
        (new PbacServiceProvider(app()))->register()->boot();
    }
    Permission::findOrCreate('read');
    $id = Pbac::policies()->save('reader', 'guests', true);
    expect(Gate::forUser(null)->allows('read'))->toBeTrue();

    // Simulate an external write that does not flush this request's scoped services.
    DB::table('policies')->where('id', $id)->update(['enabled' => false]);
    expect(Gate::forUser(null)->allows('read'))->toBeTrue();

    if ($octane) {
        event((new ReflectionClass(RequestTerminated::class))->newInstanceWithoutConstructor());
    } else {
        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();
    }
    expect(Gate::forUser(null)->allows('read'))->toBeFalse();
})->with(['Octane request termination' => true, 'queue worker scope reset' => false]);

it('bypasses the policy list inside transactions and discards rolled-back policy changes', function () {
    Permission::findOrCreate('read');
    $id = Pbac::policies()->save('reader', 'guests', true);
    expect(Gate::forUser(null)->allows('read'))->toBeTrue();
    DB::beginTransaction();
    try {
        DB::table('policies')->where('id', $id)->update(['enabled' => false]);
        expect(Gate::forUser(null)->allows('read'))->toBeFalse();
        DB::transaction(fn () => Pbac::policies()->setEnabled($id, true));
        expect(Gate::forUser(null)->allows('read'))->toBeTrue();
        Pbac::policies()->setEnabled($id, false);
        expect(Gate::forUser(null)->allows('read'))->toBeFalse();
    } finally {
        DB::rollBack();
    }
    expect(Gate::forUser(null)->allows('read'))->toBeTrue();
});

it('immediately follows changes to a linked permission', function (bool $quiet) {
    Schema::enableForeignKeyConstraints();
    $permission = Permission::findOrCreate('old-name');
    Pbac::policies()->save('reader', 'guests', permissions: ['old-name']);
    expect(Gate::forUser(null)->allows('old-name'))->toBeTrue()
        ->and(Gate::forUser(null)->allows('new-name'))->toBeFalse();
    $permission->name = 'new-name';
    $quiet ? $permission->saveQuietly() : $permission->save();
    expect(Gate::forUser(null)->allows('old-name'))->toBeFalse()
        ->and(Gate::forUser(null)->allows('new-name'))->toBeTrue();
    $id = $permission->getKey();
    $quiet ? $permission->deleteQuietly() : $permission->delete();
    Permission::unguarded(fn () => Permission::create(['id' => $id, 'name' => 'new-name']));
    expect(Gate::forUser(null)->allows('new-name'))->toBeFalse();
})->with(['with model events' => false, 'without model events' => true]);

it('retries policy discovery after failing closed', function () {
    Permission::findOrCreate('read');
    Pbac::policies()->save('reader', 'guests', true);
    config(['pbac.table_names.policies' => 'unavailable_policies']);
    expect(Gate::forUser(null)->inspect('read')->message())->toBe('pbac.policy_denied');
    config(['pbac.table_names.policies' => 'policies']);
    expect(Gate::forUser(null)->allows('read'))->toBeTrue();
});

it('sees policy and permission changes when the read connection is behind', function () {
    $permission = Permission::findOrCreate('old-name');
    $id = Pbac::policies()->save('reader', 'guests', true);
    Pbac::policies()->setEnabled($id, false);
    expect(Gate::forUser(null)->allows('old-name'))->toBeFalse();

    $connection = DB::connection();
    $replica = separatePolicyConnection();
    $replica->table('permissions')->insert(['id' => $permission->getKey(), 'name' => 'old-name']);
    $reader = $connection->getRawReadPdo();
    $connection->setReadPdo($replica->getPdo());
    try {
        Pbac::policies()->setEnabled($id, true);
        expect(Gate::forUser(null)->allows('old-name'))->toBeTrue();
        $permission->update(['name' => 'new-name']);
        expect(Gate::forUser(null)->allows('old-name'))->toBeFalse()
            ->and(Gate::forUser(null)->allows('new-name'))->toBeTrue();
    } finally {
        $connection->setReadPdo($reader);
    }
});

it('keeps policy entries and managed abilities on their own database connection', function () {
    Permission::findOrCreate('read');
    Pbac::policies()->save('reader', 'guests', true);
    expect(Gate::forUser(null)->allows('read'))->toBeTrue();

    $other = separatePolicyConnection();
    $other->table('permissions')->insert(['id' => 1, 'name' => 'edit']);
    $other->table('policies')->insert(['id' => 1, 'name' => 'reader', 'enabled' => 1, 'all_permissions' => 1, 'applies_to' => 'users']);
    DB::usingConnection($other->getName(), function () use ($other) {
        $other->getSchemaBuilder()->create('projects', function (Blueprint $table): void {
            $table->temporary();
            $table->id();
            $table->string('name');
        });
        $user = Project::create(['name' => 'Actor']);

        expect(Gate::forUser(null)->allows('edit'))->toBeFalse()
            ->and(Gate::forUser($user)->allows('read'))->toBeFalse()
            ->and(Gate::forUser($user)->allows('edit'))->toBeTrue();
    });
    expect(Gate::forUser(null)->allows('read'))->toBeTrue();
});

<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use KirchDev\Pbac\Authorization\PbacAuthorizer;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\User;

it('does not collide when an ability name contains the pipe separator', function () {
    $user = User::query()->create(['name' => 'Pipe', 'email' => 'pipe@example.com']);
    Permission::findOrCreate('a|b');
    Permission::findOrCreate('a');

    $role = Role::findOrCreate('viewer');
    $role->givePermissionTo('a');
    $user->assignRole($role, global: true);

    // Old key joined with `|` would have collided 'actor|a|b|...' vs 'actor|a|b'.
    // The hashed key keeps them distinct: user can do 'a' but not 'a|b'.
    expect($user->can('a'))->toBeTrue()
        ->and($user->can('a|b'))->toBeFalse();
});

it('reuses a cached decision instead of re-running the underlying query', function () {
    $user = User::query()->create(['name' => 'Cache', 'email' => 'cache@example.com']);
    $role = Role::findOrCreate('viewer');
    $role->givePermissionTo('posts.view');
    $user->assignRole($role, global: true);

    $authorizer = app(PbacAuthorizer::class);

    // Warm: first call hits the database for permission lookup + role/permission query.
    $authorizer->inspect($user, 'posts.view');

    DB::enableQueryLog();
    $second = $authorizer->inspect($user, 'posts.view');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($second->allowed())->toBeTrue()
        ->and($queries)->toBeEmpty();
});

it('keeps decisions on the connection that reads the role assignments', function () {
    $actor = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    Permission::findOrCreate('posts.view');

    config(['database.connections.decision_cache' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $otherActor = DB::usingConnection('decision_cache', function () use ($actor) {
        $this->restoreBaselineSchema();
        Permission::findOrCreate('posts.view');

        return User::query()->forceCreate($actor->only(['id', 'name', 'email']));
    });

    $authorizer = app(PbacAuthorizer::class);
    $inspect = fn () => $authorizer->inspect($actor, 'posts.view');
    $inspectOther = fn () => $authorizer->inspect($otherActor, 'posts.view');
    $first = $inspect();
    $second = DB::usingConnection('decision_cache', $inspectOther);

    expect($first?->allowed())->toBeFalse()
        ->and($second?->allowed())->toBeFalse()
        ->and($second)->not->toBe($first)
        ->and(DB::usingConnection('decision_cache', $inspectOther))->toBe($second)
        ->and(DB::usingConnection('decision_cache', $inspect)?->reason())->toBe('pbac.connection_mismatch')
        ->and($inspect())->toBe($first);

    DB::purge('decision_cache');
    DB::usingConnection('decision_cache', function () use ($inspectOther) {
        $this->restoreBaselineSchema();
        expect($inspectOther())->toBeNull();
    });
    expect($inspect())->toBe($first);
});

it('distinguishes actor types and keys that contain colons', function () {
    $actor = function (string $type, string $key): Model {
        $model = new class extends Model
        {
            protected $keyType = 'string';

            public string $morphType;

            public function getMorphClass(): string
            {
                return $this->morphType;
            }
        };

        $model->morphType = $type;

        return $model->setRawAttributes(['id' => $key], true);
    };

    config(['pbac.gate.manage_existing_permissions_only' => false]);
    $authorizer = app(PbacAuthorizer::class);
    $first = $authorizer->inspect($actor('team:member', '1'), 'posts.view');
    $second = $authorizer->inspect($actor('team', 'member:1'), 'posts.view');

    expect($first?->reason())->toBe('pbac.permission_not_found')
        ->and($second?->reason())->toBe('pbac.permission_not_found')
        ->and($second)->not->toBe($first);
});

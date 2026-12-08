<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\User;
use Laravel\Octane\CurrentApplication;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Listeners\GiveNewApplicationInstanceToAuthorizationGate;

function inOctaneRequest(Closure $handle): mixed
{
    $worker = app();
    $request = Request::create('/');
    CurrentApplication::set($sandbox = clone $worker);
    try {
        (new GiveNewApplicationInstanceToAuthorizationGate)->handle(new RequestReceived($worker, $sandbox, $request));

        return $handle();
    } finally {
        event(new RequestTerminated($worker, $sandbox, $request, new Response));
        CurrentApplication::set($worker);
    }
}

it('uses the active Octane request for Gate checks, policy edits and permission renames', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    inOctaneRequest(function () {
        $context = Project::create(['name' => 'Workspace']);
        $permission = Permission::findOrCreate('read');
        $policy = Pbac::policies()->save('reader', 'guests', permissions: ['read'], context: $context);

        Pbac::setContext($context);
        $gate = Gate::forUser(null);
        expect($gate->allows('read'))->toBeTrue();
        $permission->update(['name' => 'renamed']);
        expect($gate->allows('read'))->toBeFalse()->and($gate->allows('renamed'))->toBeTrue();
        Pbac::policies()->setEnabled($policy, false);
        expect($gate->allows('renamed'))->toBeFalse();
    });

    inOctaneRequest(fn () => expect(Pbac::currentContext())->toBeNull()->and(Pbac::lastDecision())->toBeNull());
});

it('starts consecutive Octane requests with fresh context, role decisions and stored policies', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    [$actor, $policy] = inOctaneRequest(function () {
        $actor = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
        $actor->assignRole(Role::findOrCreate('editor')->givePermissionTo('edit'), global: true);
        Permission::findOrCreate('read');
        $policy = Pbac::policies()->save('reader', 'guests', permissions: ['read']);
        expect($actor->can('edit'))->toBeTrue()->and(Gate::forUser(null)->allows('read'))->toBeTrue();

        return [$actor, $policy];
    });

    DB::table('role_has_permissions')->delete();
    DB::table('policies')->where('id', $policy)->update(['enabled' => false]);

    inOctaneRequest(function () use ($actor) {
        expect(Pbac::currentContext())->toBeNull()->and(Pbac::lastDecision())->toBeNull()
            ->and($actor->can('edit'))->toBeFalse()->and(Gate::forUser(null)->allows('read'))->toBeFalse();
    });
});

it('applies a scoped policy denial over a role allowance in the active Octane request', function () {
    config(['pbac.policies' => ['deny' => ExampleAccessPolicy::class]]);
    inOctaneRequest(function () {
        $actor = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
        $actor->assignRole(Role::findOrCreate('editor')->givePermissionTo('edit'), global: true);
        $context = Project::create(['name' => 'Workspace']);
        app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => false));
        Pbac::policies()->save('deny', 'users', permissions: ['edit'], context: $context);

        expect($actor->can('edit'))->toBeTrue()
            ->and(Pbac::inContext($context, fn () => $actor->can('edit')))->toBeFalse();
    });
});

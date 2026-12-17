<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Contracts\HasPbacActor;
use KirchDev\Pbac\Contracts\HasPbacContext;
use KirchDev\Pbac\Contracts\PermissionCondition;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Traits\HasRoles;

final class ActorLogin extends Authenticatable implements HasPbacActor
{
    use HasRoles;

    public $timestamps = false;

    protected $table = 'users';

    protected $fillable = ['name', 'email'];

    public Closure $resolveActor;

    public function pbacActor(): Model
    {
        return ($this->resolveActor)();
    }
}

final class ActorProjectCondition implements PermissionCondition
{
    public function allows(Model $user, Model $permission, array $contexts, Model $record): bool
    {
        return $user instanceof Team && $user->getAttribute('name') === $record->getAttribute('name');
    }
}

it('uses the mapped actor for Gate and the login for direct authorizer and role calls', function () {
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $person = Team::create(['name' => 'Person']);
    $other = Team::create(['name' => 'Other person']);
    $actorRole = Role::findOrCreate('reader')->givePermissionTo('people.read');
    $loginRole = Role::findOrCreate('login')->givePermissionTo('login.use');
    $person->assignRole($actorRole, global: true);
    $login->assignRole($loginRole, global: true);
    $login->resolveActor = fn () => $person;

    config(['pbac.trace.log.enabled' => true, 'pbac.trace.log.on' => 'all']);
    Log::spy();
    expect($login->can('people.read'))->toBeTrue();
    Log::shouldHaveReceived('log')->with('info', 'pbac.decision', Mockery::on(
        fn (array $context) => $context['actor'] === $person->getMorphClass().':'.$person->getKey(),
    ))->once();

    expect($login->can('login.use'))->toBeFalse()
        ->and($login->permissionNames())->toBe(['login.use'])
        ->and(app(Authorizer::class)->inspect($login, 'login.use')?->allowed())->toBeTrue();

    $login->resolveActor = fn () => $other;

    expect($login->can('people.read'))->toBeFalse();
});

it('denies a managed ability when the actor cannot be resolved and tries again on the next check', function () {
    Exceptions::fake();
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $person = Team::create(['name' => 'Person']);
    $role = Role::findOrCreate('reader')->givePermissionTo('people.read');
    $person->assignRole($role, global: true);
    $login->assignRole($role, global: true);
    $login->resolveActor = fn () => throw new RuntimeException('Private resolver details');

    $response = Gate::forUser($login)->inspect('people.read');

    expect($response->denied())->toBeTrue()
        ->and($response->message())->toBe('pbac.actor_resolution_failed')
        ->and(Pbac::lastDecision()?->reason())->toBe('pbac.actor_resolution_failed')
        ->and(Pbac::lastDecision()?->trace()->visible())->toBe([
            ['step' => 'actor_resolution_failed', 'context' => []],
        ]);
    Exceptions::assertReportedCount(1);

    $login->resolveActor = fn () => $person;

    expect($login->can('people.read'))->toBeTrue();
    Exceptions::assertReportedCount(1);
});

it('hands an unmanaged ability to the login gate only when no all-permissions policy applies', function () {
    Exceptions::fake();
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $login->resolveActor = fn () => null;
    $context = projectContext(1);
    $record = ContextOwnedProject::query()->findOrFail(projectContext(2)->getKey());
    $record->ownerContext = [null];
    Gate::define('native.view', fn (ActorLogin $user) => $user === $login);
    $gate = Gate::forUser($login);
    config(['pbac.policies' => ['example' => ExampleAccessPolicy::class]]);
    $policy = Pbac::policies()->save('example', 'users', allPermissions: true, context: $context);
    $policyRan = false;
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(function () use (&$policyRan): bool {
        $policyRan = true;

        return true;
    }));

    expect($gate->allows('native.view', $record))->toBeTrue()
        ->and(Pbac::lastDecision())->toBeNull();

    $record->ownerContext = [$context, null];
    expect($gate->inspect('native.view', $record)->message())->toBe('pbac.actor_resolution_failed');

    $unavailableRecord = (new class extends Model implements HasPbacContext
    {
        public function pbacContext(): Model|array|null
        {
            throw new RuntimeException('Context unavailable');
        }
    })->newFromBuilder(['id' => 1]);
    expect($gate->inspect('native.view', $unavailableRecord)->message())->toBe('pbac.actor_resolution_failed');

    Pbac::policies()->setEnabled($policy, false);
    expect($gate->allows('native.view', $record))->toBeTrue();

    config(['pbac.gate.fallback_to_laravel_gates' => false]);
    expect($gate->inspect('native.view', $record)->message())->toBe('pbac.permission_not_found');

    config(['pbac.gate.manage_existing_permissions_only' => false]);
    expect($gate->inspect('native.view', $record)->message())->toBe('pbac.actor_resolution_failed')
        ->and($policyRan)->toBeFalse();
    Exceptions::assertReportedCount(6);
});

it('defers a missing actor to the login gate for a draft outside surviving policy scopes', function () {
    Exceptions::fake();
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $login->resolveActor = fn () => null;
    $context = projectContext(1);
    $draft = new Project;
    config(['pbac.policies' => ['example' => ExampleAccessPolicy::class]]);
    Pbac::policies()->save('example', 'users', allPermissions: true, context: $context);
    Gate::define('native.create', fn (ActorLogin $user, Project $record) => $record === $draft);

    expect($login->can('native.create', $draft))->toBeTrue();

    Pbac::setContext($context);
    expect(Gate::forUser($login)->inspect('native.create', $draft)->message())->toBe('pbac.actor_resolution_failed');

    $context->delete();
    expect($login->can('native.create', $draft))->toBeTrue();
});

it('passes the mapped model to access policies and inherited permission conditions', function () {
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $person = Team::create(['name' => 'Person']);
    $organisation = Team::create(['name' => 'Organisation']);
    $area = Team::create(['name' => 'Area']);
    $record = Project::create(['name' => 'Person']);
    $login->resolveActor = fn () => $person;

    config([
        'pbac.conditions' => ['project-editor' => ActorProjectCondition::class],
        'pbac.inheritance.holders' => [Team::class],
        'pbac.policies' => ['example' => ExampleAccessPolicy::class],
    ]);
    $member = Role::findOrCreate('member', $organisation);
    $person->assignRole($member, context: $organisation);
    $editor = Role::findOrCreate('editor', $area)->givePermissionTo('projects.update', $record, when: 'project-editor');
    $organisation->assignRole($editor, context: $area);

    Pbac::policies()->save('example', 'users', permissions: ['projects.update']);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(
        fn (mixed $actor) => $actor === $person ? null : false,
    ));

    expect(Pbac::inContext($area, fn () => $login->can('projects.update', $record)))->toBeTrue()
        ->and($login->can('projects.update', $record))->toBeFalse();
});

it('accepts a login itself as the actor without resolving a second hop', function () {
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $login->assignRole(Role::findOrCreate('reader')->givePermissionTo('people.read'), global: true);
    $login->resolveActor = fn () => $login;

    expect($login->can('people.read'))->toBeTrue();
});

it('inspects a batch as the mapped actor using one resolution per call', function () {
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $person = ActorLogin::create(['name' => 'Person', 'email' => 'person@example.test']);
    $person->assignRole(Role::findOrCreate('reader')->givePermissionTo('people.read'), global: true);
    $person->resolveActor = fn () => throw new LogicException('The mapped actor must be used as is.');
    $resolutions = 0;
    $login->resolveActor = function () use ($person, &$resolutions): Model {
        $resolutions++;

        return $person;
    };
    $records = collect(['first' => projectContext(1), 'second' => projectContext(2)]);

    expect(Pbac::inspectMany($login, 'people.read', $records)->map->allowed()->all())
        ->toBe(['first' => true, 'second' => true])
        ->and($resolutions)->toBe(1);

    $login->resolveActor = fn () => Team::create(['name' => 'Other person']);

    expect(Pbac::inspectMany($login, 'people.read', $records)->map->allowed()->all())
        ->toBe(['first' => false, 'second' => false]);
});

it('preserves per-record Gate decisions when batch actor resolution fails', function () {
    Exceptions::fake();
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $login->resolveActor = fn () => throw new RuntimeException('Actor unavailable');
    $context = projectContext(1);
    $record = ContextOwnedProject::findOrFail(projectContext(2)->getKey());
    $record->ownerContext = $context;
    $outside = projectContext(3);
    config(['pbac.policies' => ['example' => ExampleAccessPolicy::class]]);
    Pbac::policies()->save('example', 'users', allPermissions: true, context: $context);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(
        fn () => throw new LogicException('A policy callback must not run without the mapped actor.'),
    ));

    expect(Pbac::inspectMany($login, 'native.view', collect())->isEmpty())->toBeTrue();
    Exceptions::assertReportedCount(0);

    $decisions = Pbac::inspectMany($login, 'native.view', collect([
        'owned' => $record,
        'outside' => $outside,
        'repeated' => $record,
    ]));

    expect($decisions->keys()->all())->toBe(['owned', 'outside', 'repeated'])
        ->and($decisions['owned']?->reason())->toBe('pbac.actor_resolution_failed')
        ->and($decisions['outside'])->toBeNull()
        ->and($decisions['repeated']?->reason())->toBe('pbac.actor_resolution_failed');
    Exceptions::assertReportedCount(1);
});

it('discovers permission candidates for the mapped actor and propagates mapping failures', function () {
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $person = Team::create(['name' => 'Person']);
    $context = projectContext(1);
    $role = Role::findOrCreate('reader', $context)->givePermissionTo('people.read');
    $person->assignRole($role, context: $context);
    $login->resolveActor = fn () => $person;

    $candidates = Pbac::permissionCandidates($login, 'people.read', $context->getMorphClass());

    expect(array_column($candidates->contexts, 'id'))->toBe(['1']);

    $login->resolveActor = fn () => throw new RuntimeException('Actor unavailable');

    expect(fn () => Pbac::permissionCandidates($login, 'people.read', $context->getMorphClass()))
        ->toThrow(RuntimeException::class, 'Actor unavailable');
});

it('discovers role contexts for the mapped actor and propagates mapping failures', function () {
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $person = Team::create(['name' => 'Person']);
    $context = projectContext(1);
    $person->assignRole(Role::findOrCreate('reader', $context), context: $context);
    $login->resolveActor = fn () => $person;

    expect(array_column(Pbac::roleContexts($login, $context->getMorphClass()), 'id'))->toBe(['1']);

    $login->resolveActor = fn () => new Team;

    expect(fn () => Pbac::roleContexts($login, $context->getMorphClass()))
        ->toThrow(RuntimeException::class, 'Expected a persisted PBAC actor model.');
});

it('rejects an unsaved or unidentifiable actor', function (bool $exists) {
    Exceptions::fake();
    $login = ActorLogin::create(['name' => 'Login', 'email' => 'login@example.test']);
    $person = $exists ? (new Team)->newFromBuilder([]) : new Team;
    $login->resolveActor = fn () => $person;
    $login->assignRole(Role::findOrCreate('reader')->givePermissionTo('people.read'), global: true);

    expect(Gate::forUser($login)->inspect('people.read')->message())->toBe('pbac.actor_resolution_failed');
    Exceptions::assertReportedCount(1);
})->with([false, true]);

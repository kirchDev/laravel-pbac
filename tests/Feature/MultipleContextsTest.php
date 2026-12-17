<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Contracts\PermissionCondition;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\User;

it('skips a permanently deleted context restored by inContext', function () {
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $deleted = projectContext(1);
    $surviving = Team::create(['name' => 'Team']);
    $user->assignRole(Role::findOrCreate('reader', $deleted)->givePermissionTo('deleted'), context: $deleted);
    $user->assignRole(Role::findOrCreate('reader', $surviving)->givePermissionTo('surviving'), context: $surviving);
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('global'), global: true);
    Gate::define('native', fn (User $user) => true);
    Pbac::setContext([$deleted, $surviving]);

    expect($user->can('deleted'))->toBeTrue();
    Pbac::inContext($surviving, fn () => $deleted->delete());

    expect($user->can('native'))->toBeTrue()
        ->and($user->can('deleted'))->toBeFalse()
        ->and($user->can('surviving'))->toBeTrue()
        ->and($user->can('global'))->toBeTrue()
        ->and($user->permissionNames())->toBe(['global', 'surviving'])
        ->and(Pbac::inspectMany($user, 'surviving', collect([new Project]))->first()?->allowed())->toBeTrue()
        ->and(Pbac::currentContexts())->toContain($deleted);
});

it('reports an active context identity failure and retries even after a cached grant', function () {
    $exceptions = Exceptions::fake();
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Team']);
    $attributes = $team->getAttributes();
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);
    Gate::define('native', fn (User $user) => true);
    Pbac::setContext($team);
    expect($user->can('read'))->toBeTrue();

    $team->setRawAttributes(['name' => 'Team'], sync: true);

    expect(Gate::forUser($user)->inspect('read')->message())->toBe('pbac.context_resolution_failed')
        ->and(Pbac::lastDecision()?->trace()->visible())->toBe([
            ['step' => 'context_resolution_failed', 'context' => []],
        ])
        ->and($user->can('native'))->toBeTrue()
        ->and(Pbac::inspectMany($user, 'read', collect([new Project]))->first()?->reason())->toBe('pbac.context_resolution_failed')
        ->and($user->permissionNames())->toBe(['read']);
    $exceptions->assertReportedCount(4);

    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    Pbac::policies()->save('reader', 'users', allPermissions: true);
    expect(Gate::forUser($user)->inspect('native')->message())->toBe('pbac.context_resolution_failed');

    $team->setRawAttributes($attributes, sync: true);
    expect($user->can('read'))->toBeTrue();
});

it('checks roles from any active context and keeps global grants available', function () {
    $user = User::create(['name' => 'Editor', 'email' => 'editor@example.test']);
    $team = Team::create(['name' => 'Team']);
    $workspace = Project::create(['name' => 'Workspace']);
    $other = Project::create(['name' => 'Other workspace']);
    $user->assignRole(Role::findOrCreate('editor', $workspace)->givePermissionTo('projects.update'), context: $workspace);
    $user->assignRole(Role::findOrCreate('viewer')->givePermissionTo('projects.view'), global: true);

    expect(Pbac::inContext([$team, $other], fn () => $user->can('projects.update')))->toBeFalse()
        ->and(Pbac::inContext([$team, $workspace], fn () => $user->can('projects.update')))->toBeTrue()
        ->and(Pbac::inContext([$other, $team], fn () => $user->can('projects.view')))->toBeTrue()
        ->and($user->can('projects.view'))->toBeTrue();
});

it('evaluates a same-type role condition only for its own context record', function () {
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Team']);
    $other = Team::create(['name' => 'Other team']);
    $condition = new class implements PermissionCondition
    {
        /** @var list<Model> */
        public array $records = [];

        public function allows(Model $user, Model $permission, array $contexts, Model $record): bool
        {
            $this->records[] = $record;

            return false;
        }
    };
    config(['pbac.conditions' => ['record-check' => $condition::class]]);
    app()->instance($condition::class, $condition);
    $role = Role::findOrCreate('reader', $team)->givePermissionTo('read', when: 'record-check');
    $user->assignRole($role, context: $team);

    Pbac::inContext($team, function () use ($user, $team, $other, $condition): void {
        $user->can('read', $team);
        $user->can('read', $other);
        expect($condition->records)->toBe([$team]);

        $condition->records = [];
        $decisions = Pbac::inspectMany($user, 'read', collect([$team, $other]));

        expect($condition->records)->toBe([$team])
            ->and($decisions->last()?->reason())->toBe('pbac.no_matching_role_permission');
    });
});

it('limits scoped role grants to the intersection of active and record contexts', function () {
    $user = User::create(['name' => 'Editor', 'email' => 'editor@example.test']);
    $workspace = Project::create(['name' => 'Workspace']);
    $team = Team::unguarded(fn () => Team::create(['id' => $workspace->getKey(), 'name' => 'Team']));
    $foreign = Project::create(['name' => 'Foreign workspace']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $target->ownerContext = [$workspace, null, $foreign, $workspace];
    $user->assignRole(Role::findOrCreate('editor', $team)->givePermissionTo('team-only'), context: $team);
    $user->assignRole(Role::findOrCreate('editor', $workspace)->givePermissionTo('workspace-only'), context: $workspace);
    $user->assignRole(Role::findOrCreate('editor', $foreign)->givePermissionTo('foreign-only'), context: $foreign);
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);

    Pbac::inContext([$team, $workspace], function () use ($user, $target): void {
        expect($user->can('workspace-only', $target))->toBeTrue()
            ->and($user->can('team-only', $target))->toBeFalse()
            ->and($user->can('foreign-only', $target))->toBeFalse();
        foreach ([[], null, [null]] as $owners) {
            $target->ownerContext = $owners;
            expect($user->can('workspace-only', $target))->toBeFalse()
                ->and($user->can('read', $target))->toBeTrue();
        }
    });
});

it('denies a check when a record names an unsaved context with a matching key', function () {
    $user = User::create(['name' => 'Editor', 'email' => 'editor@example.test']);
    $workspace = Project::create(['name' => 'Workspace']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $target->ownerContext = [$workspace, (new Project)->forceFill(['id' => $workspace->getKey()])];
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);

    expect(Pbac::inContext($workspace, fn () => $user->can('read', $target)))->toBeFalse();
});

it('reports failed target context resolution and retries after a cached grant', function () {
    $exceptions = Exceptions::fake();
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);
    expect($user->can('read', $target))->toBeTrue();

    $target->contextFailure = $error = new RuntimeException('Unable to load owner');
    $response = Gate::forUser($user)->inspect('read', $target);

    expect($response->denied())->toBeTrue()
        ->and($response->message())->toBe('pbac.context_resolution_failed')
        ->and(Pbac::lastDecision()?->trace()->visible())->toBe([
            ['step' => 'context_resolution_failed', 'context' => []],
        ]);
    $exceptions->assertReported(fn (RuntimeException $reported) => $reported === $error);
    $exceptions->assertReportedCount(1);

    $target->contextFailure = null;
    expect($user->can('read', $target))->toBeTrue();
});

it('preserves unmanaged Gate fall-through after target context resolution fails', function () {
    Exceptions::fake();
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $target->contextFailure = new RuntimeException('Unable to load owner');
    Gate::define('native', fn (?User $user) => true);
    $store = Pbac::policies();
    $store->save('reader', 'guests', allPermissions: true);

    expect($user->can('native', $target))->toBeTrue()
        ->and(app(Authorizer::class)->inspect('invalid actor', 'native', [$target])?->reason())->toBe('pbac.actor_not_model');

    $store->save('reader', 'users', allPermissions: true);
    expect(Gate::forUser($user)->inspect('native', $target)->message())->toBe('pbac.context_resolution_failed');
});

it('checks active-only and record-only policy denials before granting access', function () {
    config(['pbac.policies' => ['deny' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Editor', 'email' => 'editor@example.test']);
    $activeOnly = Team::create(['name' => 'Active team']);
    $shared = Project::create(['name' => 'Shared workspace']);
    $recordOnly = Team::create(['name' => 'Record team']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $target->ownerContext = [$shared, $recordOnly];
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);

    $store = Pbac::policies();
    $activeDenial = $store->save('deny', 'all', true, context: $activeOnly);
    $recordDenial = $store->save('deny', 'all', true, context: $recordOnly);
    $store->setEnabled($recordDenial, false);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn () => false));

    Pbac::inContext([$activeOnly, $shared], function () use ($user, $target, $store, $activeDenial, $recordDenial): void {
        expect($user->can('read', $target))->toBeFalse();
        $store->setEnabled($activeDenial, false);
        $store->setEnabled($recordDenial, true);
        expect($user->can('read', $target))->toBeFalse();
        $store->setEnabled($recordDenial, false);
        expect($user->can('read', $target))->toBeTrue();
    });
});

it('preserves a policy denial with identical context copies', function (string $storedName) {
    config(['pbac.policies' => ['deny' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => $storedName])->refresh();
    $copy = Team::findOrFail($team->getKey());
    $third = Team::findOrFail($team->getKey());
    $team->name = $copy->name = $third->name = 'Closed';
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(
        fn ($actor, $ability, $contexts) => count($contexts) === 1 && $contexts[0]->name === 'Closed' ? false : null,
    ));
    Pbac::policies()->save('deny', 'all', true, context: $team);

    foreach ([$team, [$team, $copy], [$copy, $team], [$team, $copy, $third], [$third, $copy, $team]] as $contexts) {
        expect(Pbac::inContext($contexts, fn () => $user->can('read')))->toBeFalse();
    }
})->with(['stored attributes' => ['Closed'], 'unsaved changes' => ['Open']]);

it('allows a scoped policy only from the intersection and passes the whole active list', function () {
    config(['pbac.policies' => ['allow' => ExampleAccessPolicy::class]]);
    Permission::findOrCreate('read');
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Team']);
    $workspace = Project::create(['name' => 'Workspace']);
    $other = Project::create(['name' => 'Other workspace']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $target->ownerContext = [$workspace, $other];
    $seen = [];
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(function ($actor, $ability, $contexts) use (&$seen) {
        $seen[] = $contexts;

        return true;
    }));
    $store = Pbac::policies();
    $store->save('allow', 'all', true, context: $team);
    $store->save('allow', 'all', true, context: $other);

    Pbac::inContext([$team, $workspace, $team], function () use ($user, $target, $store, $workspace): void {
        expect($user->can('read', $target))->toBeFalse();
        $store->save('allow', 'all', true, context: $workspace);
        expect($user->can('read', $target))->toBeTrue();
    });
    expect($seen)->toBe(array_fill(0, 5, [$workspace, $team]));
});

it('passes all active contexts to conditions even when only one can grant access', function () {
    $user = User::create(['name' => 'Editor', 'email' => 'editor@example.test']);
    $team = Team::create(['name' => 'Team']);
    $workspace = Project::create(['name' => 'Workspace']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $target->ownerContext = $workspace;
    $condition = new class([$workspace, $team]) implements PermissionCondition
    {
        /** @param list<Model> $expected */
        public function __construct(private array $expected) {}

        public function allows(Model $user, Model $permission, array $contexts, Model $record): bool
        {
            return $contexts === $this->expected;
        }
    };
    config(['pbac.conditions' => ['matches-contexts' => $condition::class]]);
    app()->instance($condition::class, $condition);
    $role = Role::findOrCreate('editor', $workspace)->givePermissionTo('edit', when: 'matches-contexts');
    $user->assignRole($role, context: $workspace);

    expect(Pbac::inContext($workspace, fn () => $user->can('edit', $target)))->toBeFalse()
        ->and(Pbac::inContext([$team, $workspace], fn () => $user->can('edit', $target)))->toBeTrue()
        ->and(Pbac::inContext([$workspace, $team, $workspace], fn () => $user->can('edit', $target)))->toBeTrue();
});

it('preserves a permission condition with identical context copies', function (string $storedName) {
    $user = User::create(['name' => 'Editor', 'email' => 'editor@example.test']);
    $team = Team::create(['name' => $storedName])->refresh();
    $copy = Team::findOrFail($team->getKey());
    $third = Team::findOrFail($team->getKey());
    $team->name = $copy->name = $third->name = 'Editing enabled';
    $target = Project::create(['name' => 'Document']);
    $condition = new class implements PermissionCondition
    {
        public function allows(Model $user, Model $permission, array $contexts, Model $record): bool
        {
            return count($contexts) === 1 && $contexts[0]->name === 'Editing enabled';
        }
    };
    config(['pbac.conditions' => ['team-allows-editing' => $condition::class]]);
    $user->assignRole(Role::findOrCreate('editor', $team)->givePermissionTo('edit', when: 'team-allows-editing'), context: $team);

    foreach ([$team, [$team, $copy], [$copy, $team], [$team, $copy, $third], [$third, $copy, $team]] as $contexts) {
        expect(Pbac::inContext($contexts, fn () => $user->can('edit', $target)))->toBeTrue();
    }
})->with(['stored attributes' => ['Editing enabled'], 'unsaved changes' => ['Read only']]);

it('deduplicates equivalent raw context attributes without querying or comparing loaded relations', function () {
    $team = Team::create(['name' => 'Team'])->refresh();
    $other = Team::create(['name' => 'Other team']);
    $copy = Team::findOrFail($team->getKey());
    $copy->setRawAttributes(array_reverse($copy->getAttributes(), preserve_keys: true));
    $copy->setRelation('parent', $other);
    $connection = $team->getConnection();
    $connection->enableQueryLog();

    try {
        Pbac::inContext([$team, $other, $team], function () use ($team, $other, $connection): void {
            expect(Pbac::currentContexts())->toBe([$team, $other])
                ->and($connection->getQueryLog())->toBeEmpty();
        });

        foreach ([[$team, $copy, $other], [$copy, $team, $other]] as $contexts) {
            Pbac::inContext($contexts, function () use ($connection): void {
                expect(Pbac::currentContexts())->toHaveCount(2)
                    ->and($connection->getQueryLog())->toBeEmpty();
            });
        }
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

it('treats equivalent contexts on different connections as one active scope', function () {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $team = Team::create(['name' => 'Team']);
    $copy = (clone $team)->setConnection('other');
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $user->assignRole(Role::findOrCreate('reader', $team), context: $team);

    foreach ([[$team, $copy], [$copy, $team]] as $contexts) {
        Pbac::inContext($contexts, function () use ($user): void {
            expect(Pbac::currentContexts())->toHaveCount(1)
                ->and($user->hasRole('reader'))->toBeTrue();
        });
    }
});

it('rejects differing context copies before changing authorization scope', function (string $difference) {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $outer = Team::create(['name' => 'Outer team']);
    $team = Team::create(['name' => '1'])->refresh();
    $copy = match ($difference) {
        'unsaved edit' => (clone $team)->forceFill(['name' => 'Edited team']),
        'missing projected column' => Team::query()->select('id')->findOrFail($team->getKey()),
        'different raw type' => (clone $team)->forceFill(['name' => 1]),
        'different connection and attributes' => (clone $team)->setConnection('other')->forceFill(['name' => 'Edited team']),
    };
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $user->assignRole(Role::findOrCreate('reader', $outer)->givePermissionTo('read'), context: $outer);

    Pbac::inContext($outer, function () use ($team, $copy, $outer, $user): void {
        expect($user->can('read'))->toBeTrue();

        foreach ([[$team, $copy], [$copy, $team]] as $contexts) {
            expect(fn () => Pbac::setContext($contexts))
                ->toThrow(InvalidArgumentException::class, 'different raw attributes');
            expect(Pbac::currentContexts())->toBe([$outer])
                ->and($user->can('read'))->toBeTrue();

            expect(fn () => Pbac::inContext($contexts, fn () => throw new LogicException('Entered conflicting scope')))
                ->toThrow(InvalidArgumentException::class, 'different raw attributes');
            expect(Pbac::currentContexts())->toBe([$outer])
                ->and($user->can('read'))->toBeTrue();
        }
    });
})->with(['unsaved edit', 'missing projected column', 'different raw type', 'different connection and attributes']);

it('requires a named scope for role changes and lookups with multiple active contexts', function () {
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Team']);
    $workspace = Project::create(['name' => 'Workspace']);
    $teamRole = Role::findOrCreate('reader', $team);
    $workspaceRole = Role::findOrCreate('reader', $workspace);
    Role::findOrCreate('reader');
    $user->assignRole($teamRole, context: $team);

    Pbac::inContext([$team, $workspace], function () use ($user, $team, $workspace, $teamRole, $workspaceRole): void {
        expect(fn () => $user->assignRole($workspaceRole))->toThrow(InvalidArgumentException::class, 'Multiple active contexts')
            ->and(fn () => $user->removeRole($teamRole))->toThrow(InvalidArgumentException::class, 'Multiple active contexts')
            ->and(fn () => $user->syncRoles([]))->toThrow(InvalidArgumentException::class, 'Multiple active contexts')
            ->and($user->hasRole('reader'))->toBeFalse()
            ->and($user->hasRole('reader', context: $team))->toBeTrue()
            ->and($user->hasRole('reader', context: $workspace))->toBeFalse();

        $user->assignRoles('reader', context: $workspace)->removeRoles('reader', context: $team)->assignRole('reader', global: true);
        expect($user->hasRole('reader', global: true))->toBeTrue()
            ->and($user->hasRole('reader', context: $workspace))->toBeTrue()
            ->and($user->hasRole('reader', context: $team))->toBeFalse();
        $user->syncRoles([], context: $workspace);
        expect($user->hasRole('reader', context: $workspace))->toBeFalse()
            ->and($user->hasRole('reader', global: true))->toBeTrue();
    });
});

it('lists unique untargeted permission names from every active context and global roles', function () {
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Team']);
    $workspace = Project::create(['name' => 'Workspace']);
    $other = Project::create(['name' => 'Other workspace']);
    $user->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);
    $user->assignRole(Role::findOrCreate('reader', $team)->givePermissionTo('read')->givePermissionTo('team-only'), context: $team);
    $user->assignRole(Role::findOrCreate('reader', $workspace)->givePermissionTo('workspace-only'), context: $workspace);
    $user->assignRole(Role::findOrCreate('reader', $other)->givePermissionTo('other-only'), context: $other);

    $names = ['read', 'team-only', 'workspace-only'];
    expect(Pbac::inContext([$team, $workspace], $user->permissionNames(...)))->toBe($names)
        ->and(Pbac::inContext([$workspace, $team, $workspace->fresh()], $user->permissionNames(...)))->toBe($names)
        ->and($user->permissionNames())->toBe(['read']);
});

it('resets cached decisions across nested context sets and restores the outer scope after an exception', function () {
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Team']);
    $workspace = Project::create(['name' => 'Workspace']);
    $other = Project::create(['name' => 'Other workspace']);
    $user->assignRole(Role::findOrCreate('reader', $workspace)->givePermissionTo('read'), context: $workspace);

    Pbac::inContext([$team, $workspace], function () use ($user, $team, $workspace, $other): void {
        expect($user->can('read'))->toBeTrue();
        $outer = Pbac::lastDecision();
        expect($user->can('read'))->toBeTrue()->and(Pbac::lastDecision())->toBe($outer);

        $inner = Pbac::inContext([$workspace, $team, $team], function () use ($user, $outer) {
            expect($user->can('read'))->toBeTrue()->and(Pbac::lastDecision())->not->toBe($outer);

            return Pbac::lastDecision();
        });
        expect($user->can('read'))->toBeTrue()->and(Pbac::lastDecision())->not->toBe($inner);

        expect(fn () => Pbac::inContext([$team, $other], function () use ($user): void {
            expect($user->can('read'))->toBeFalse();
            throw new RuntimeException('inside');
        }))->toThrow(RuntimeException::class, 'inside');
        expect(Pbac::currentContexts())->toBe([$workspace, $team])->and($user->can('read'))->toBeTrue();
    });
    expect(Pbac::currentContexts())->toBe([])->and($user->can('read'))->toBeFalse();
});

it('traces the actual granting context for roles and policies', function () {
    config(['pbac.policies' => ['allow' => ExampleAccessPolicy::class]]);
    $user = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Team']);
    $workspace = Project::create(['name' => 'Workspace']);
    $target = ContextOwnedProject::findOrFail(Project::create(['name' => 'Document'])->getKey());
    $target->ownerContext = [$workspace];
    $user->assignRole(Role::findOrCreate('reader', $team)->givePermissionTo('read'), context: $team);
    $user->assignRole(Role::findOrCreate('reader', $workspace)->givePermissionTo('read'), context: $workspace);
    $user->assignRole(Role::findOrCreate('visitor')->givePermissionTo('visit'), global: true);

    foreach ([[$team, $workspace], [$workspace, $team, $workspace]] as $contexts) {
        Pbac::inContext($contexts, function () use ($user, $target, $workspace): void {
            expect($user->can('read', $target))->toBeTrue();
            $trace = collect(Pbac::lastDecision()->trace()->all())->firstWhere('step', 'role_permission_grant')['context'];
            expect($trace)->toMatchArray(['context_type' => $workspace->getMorphClass(), 'context_id' => (string) $workspace->getKey()]);

            expect($user->can('visit', $target))->toBeTrue();
            $trace = collect(Pbac::lastDecision()->trace()->all())->firstWhere('step', 'role_permission_grant')['context'];
            expect($trace)->toMatchArray(['context_type' => null, 'context_id' => null]);
        });
    }

    Pbac::policies()->save('allow', 'all', permissions: ['read'], context: $workspace);
    Pbac::inContext([$team, $workspace], function () use ($user, $target, $workspace): void {
        expect($user->can('read', $target))->toBeTrue();
        $trace = collect(Pbac::lastDecision()->trace()->all())->firstWhere('step', 'policy_allowed')['context'];
        expect($trace)->toMatchArray(['context_type' => $workspace->getMorphClass(), 'context_id' => (string) $workspace->getKey()]);
    });
});

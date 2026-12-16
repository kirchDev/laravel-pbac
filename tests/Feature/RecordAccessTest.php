<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\ExampleAccessPolicy;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\ProjectEditorCondition;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\User;

it('defers unmanaged abilities with an unsaved model to Laravel', function () {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $record = new Project(['name' => 'Draft']);
    Gate::define('native-create', fn (User $user, Project $project) => $project === $record);

    expect(app(Authorizer::class)->inspect($actor, 'native-create', [$record]))->toBeNull()
        ->and($actor->can('native-create', $record))->toBeTrue()
        ->and(Pbac::inspectMany($actor, 'native-create', collect(['draft' => $record]))->all())->toBe(['draft' => null]);
});

it('matches only untargeted grants for unsaved records and recognizes the target once saved', function () {
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $stored = projectContext(1);
    $draft = (new Project(['name' => 'Member']))->forceFill(['id' => $stored->getKey()]);
    $future = (new Project(['name' => 'Member']))->forceFill(['id' => 2]);
    $role = Role::findOrCreate('editor')->givePermissionTo('read', $stored)
        ->givePermissionTo('projects.update', when: 'project-editor');
    $actor->assignRole($role, global: true);
    Pbac::setContext(projectContext(3));

    expect($actor->can('read', $draft))->toBeFalse()
        ->and($actor->can('read', $stored))->toBeTrue()
        ->and($actor->can('projects.update', $draft))->toBeTrue()
        ->and($actor->can('read', $future))->toBeFalse();

    $decisions = Pbac::inspectMany($actor, 'read', collect(['draft' => $draft, 4 => $stored, 'future' => $future]));
    expect($decisions->map(fn ($decision) => $decision->allowed())->all())
        ->toBe(['draft' => false, 4 => true, 'future' => false]);

    $stored->delete();
    $draft->save();
    expect($actor->can('read', $draft))->toBeTrue();
});

it('discovers direct and restricted inherited role contexts without changing the active contexts', function () {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team']);
    $first = projectContext(1);
    $second = projectContext(2);
    $third = projectContext(3);
    $member = Role::findOrCreate('member', $team);
    $lead = Role::findOrCreate('lead', $team);
    $actor->assignRole($member, context: $team)->assignRole(Role::findOrCreate('viewer', $first), context: $first);
    $team->assignRole(Role::findOrCreate('viewer', $second), context: $second, onlyForRole: $member);
    $team->assignRole(Role::findOrCreate('viewer', $third), context: $third, onlyForRole: $lead);
    Pbac::setContext($third);

    $contextType = $first->getMorphClass();
    expect(array_column(Pbac::roleContexts($actor, $contextType), 'id'))->toBe(['1']);

    config(['pbac.inheritance.holders' => [Team::class]]);
    $contexts = Pbac::roleContexts($actor, $contextType);

    expect(array_column($contexts, 'id'))->toEqualCanonicalizing(['1', '2'])
        ->and(Pbac::currentContexts())->toBe([$third]);

    Team::query()->whereKey($team->getKey())->delete();
    expect(array_column(Pbac::roleContexts($actor, $contextType), 'id'))->toBe(['1']);
});

it('keeps targeted grants scoped and widens candidates for enabled policies', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $first = projectContext(1);
    $second = projectContext(2);
    $target = projectContext(3);
    $actor->assignRole(Role::findOrCreate('reader', $first)->givePermissionTo('read'), context: $first);
    $team = Team::create(['name' => 'Team']);
    $actor->assignRole(Role::findOrCreate('member', $team), context: $team);
    $team->assignRole(Role::findOrCreate('reader', $second)->givePermissionTo('read', $target), context: $second);
    $actor->assignRole(Role::findOrCreate('reader')->givePermissionTo('read', $target), global: true);

    $coverage = Pbac::permissionCandidates($actor, 'read', $first->getMorphClass());

    expect($coverage->managed)->toBeTrue()
        ->and($coverage->global)->toBeFalse()
        ->and($coverage->requiresInspection)->toBeFalse()
        ->and(array_column($coverage->contexts, 'id'))->toBe(['1'])
        ->and($coverage->targets)->toHaveCount(2)
        ->and(array_map(fn ($grant) => $grant->context?->id, $coverage->targets))->toEqualCanonicalizing(['2', null]);

    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    Pbac::policies()->save('reader', 'users', permissions: ['read'], context: $second);
    $coverage = Pbac::permissionCandidates($actor, 'read', $first->getMorphClass());
    expect($coverage->requiresInspection)->toBeTrue()
        ->and(array_column($coverage->contexts, 'id'))->toEqualCanonicalizing(['1', '2']);

    Pbac::policies()->save('reader', 'all', allPermissions: true);
    expect(Pbac::permissionCandidates($actor, 'read', $first->getMorphClass())->global)->toBeTrue()
        ->and(Pbac::permissionCandidates(null, 'read', $first->getMorphClass())->global)->toBeTrue()
        ->and(Pbac::permissionCandidates($actor, 'native', $first->getMorphClass())->managed)->toBeFalse();
});

it('evaluates inherited grants and conditions per record with a bounded query count', function () {
    config([
        'pbac.conditions' => ['project-editor' => ProjectEditorCondition::class],
        'pbac.inheritance.holders' => [Team::class],
    ]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team']);
    $alice = projectContext(1);
    $alice->name = 'Member';
    $bob = clone $alice;
    $bob->name = 'Other';
    $other = projectContext(2);
    $owned = ContextOwnedProject::findOrFail($other->getKey());
    $owned->ownerContext = $other;
    $actor->assignRole(Role::findOrCreate('member', $team), context: $team);
    $editor = Role::findOrCreate('editor', $alice)->givePermissionTo('projects.update', when: 'project-editor');
    $editor->givePermissionTo('projects.update', $owned);
    $team->assignRole($editor, context: $alice);
    Pbac::setContext($alice);

    $draft = new Project(['name' => 'Member']);
    $records = collect(['draft' => $draft, 'first' => $alice, 'different copy' => $bob, 'out of scope' => $owned, 10 => $alice]);
    $expected = $records->map(fn ($record) => app(Authorizer::class)->inspect($actor, 'projects.update', [$record])->allowed());
    expect($expected->all())->toBe(['draft' => true, 'first' => true, 'different copy' => false, 'out of scope' => false, 10 => true]);

    DB::transaction(function () use ($actor, $records, $expected) {
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $decisions = Pbac::inspectMany($actor, 'projects.update', $records);
            expect($decisions->map(fn ($decision) => $decision->allowed())->all())->toBe($expected->all())
                ->and(DB::getQueryLog())->toHaveCount(4);
        } finally {
            DB::disableQueryLog();
        }
    });

    Team::query()->whereKey($team->getKey())->delete();
    expect(Pbac::inspectMany($actor, 'projects.update', collect([$alice]))->first()->denied())->toBeTrue();
});

it('lets all-permission policies deny unmanaged records while preserving Laravel deferral', function () {
    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $first = projectContext(1);
    $second = projectContext(2);
    app()->instance(ExampleAccessPolicy::class, new ExampleAccessPolicy(fn ($user, $ability, $contexts, $record) => $record === $first ? false : true));
    Pbac::policies()->save('reader', 'all', allPermissions: true);

    $decisions = Pbac::inspectMany($actor, 'native', collect(['blocked' => $first, 'defer' => $second]));
    expect($decisions['blocked']->reason())->toBe('pbac.policy_denied')
        ->and($decisions['defer'])->toBeNull()
        ->and(Pbac::inspectMany($actor, 'native', collect())->isEmpty())->toBeTrue();

    config(['pbac.gate.manage_existing_permissions_only' => false]);
    expect(Pbac::inspectMany($actor, 'native', collect([$second]))->first()->reason())->toBe('pbac.permission_not_found');
});

it('uses the owned context in a batch when the target also names a null context', function () {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $context = projectContext(1);
    $record = ContextOwnedProject::findOrFail(projectContext(2)->getKey());
    $record->ownerContext = [null, $context];
    $actor->assignRole(Role::findOrCreate('reader', $context)->givePermissionTo('read'), context: $context);
    Pbac::setContext($context);

    expect(Pbac::inspectMany($actor, 'read', collect([$record]))->first()->reason())
        ->toBe('pbac.role_permission_allowed');
});

it('handles target context resolution failures per batch record', function () {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $record = ContextOwnedProject::findOrFail(projectContext(1)->getKey());
    $record->contextFailure = new RuntimeException('Context unavailable');
    $other = projectContext(2);
    $actor->assignRole(Role::findOrCreate('reader')->givePermissionTo('read'), global: true);

    $decisions = Pbac::inspectMany($actor, 'read', collect(['failed' => $record, 'next' => $other]));

    expect($decisions['failed']->reason())->toBe('pbac.context_resolution_failed')
        ->and($decisions['next']->reason())->toBe('pbac.role_permission_allowed')
        ->and(Pbac::inspectMany($actor, 'native', collect([$record]))->first())->toBeNull()
        ->and(Pbac::inspectMany(new stdClass, 'native', collect([$record]))->first()->reason())->toBe('pbac.actor_not_model');

    config(['pbac.policies' => ['reader' => ExampleAccessPolicy::class]]);
    Pbac::policies()->save('reader', 'users', allPermissions: true);

    expect(Pbac::inspectMany($actor, 'native', collect([$record]))->first()->reason())
        ->toBe('pbac.context_resolution_failed')
        ->and(Pbac::inspectMany(null, 'native', collect([$record]))->first())->toBeNull();
});

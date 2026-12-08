<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\User;

it('uses one role definition in multiple contexts and isolates each assignment', function () {
    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $first = Project::create(['name' => 'First']);
    $second = Project::create(['name' => 'Second']);
    $role = Role::findOrCreate('editor', Project::class)->givePermissionTo('edit');
    $global = Role::findOrCreate('editor')->givePermissionTo('visit');

    $actor->assignRole('editor', context: $first);
    $actor->assignRole($global, global: true);
    expect(Pbac::inContext($first, fn () => $actor->can('edit')))->toBeTrue()
        ->and(Pbac::inContext($second, fn () => $actor->can('edit')))->toBeFalse()
        ->and($actor->can('visit'))->toBeTrue();

    $actor->assignRole($role, context: $second);
    Pbac::inContext($first, fn () => $actor->syncRoles([]));
    expect(Pbac::inContext($first, fn () => $actor->can('edit')))->toBeFalse()
        ->and(Pbac::inContext($second, fn () => $actor->can('edit')))->toBeTrue()
        ->and($actor->can('visit'))->toBeTrue();
});

it('uses only global roles for records outside the active context, even after a cached check', function () {
    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $project = Project::create(['name' => 'First']);
    $record = ContextOwnedProject::findOrFail($project->getKey());
    $record->ownerContext = $project;
    Role::findOrCreate('editor', Project::class)->givePermissionTo('edit');
    Role::findOrCreate('reader')->givePermissionTo('view');
    $actor->assignRole('editor', context: $project)->assignRole('reader', global: true);

    Pbac::setContext($project);
    expect($actor->can('edit', $record))->toBeTrue();
    $record->ownerContext = $actor;
    expect($actor->can('edit', $record))->toBeFalse()
        ->and($actor->can('view', $record))->toBeTrue();
});

it('resolves registered model aliases for role definitions and context assignments', function () {
    $previous = Relation::morphMap();
    Relation::morphMap(['project' => Project::class]);

    try {
        $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
        $project = projectContext(1);
        $role = Role::create(['name' => 'editor', 'context_type' => Project::class]);
        $actor->assignRole('editor', context: $project);
        expect(Role::findByName('editor', 'project')->is($role))->toBeTrue()
            ->and($actor->hasRole($role, context: $project))->toBeTrue();
    } finally {
        Relation::morphMap($previous, merge: false);
    }
});

it('rejects assignments for another context type before mutating a set', function () {
    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $project = projectContext(1);
    $editor = Role::findOrCreate('editor', Project::class);
    $member = Role::findOrCreate('member', User::class);
    $actor->assignRole($editor, context: $project);

    expect(fn () => $actor->syncRoles([$member], context: $project))->toThrow(ModelNotFoundException::class)
        ->and($actor->hasRole($editor, context: $project))->toBeTrue()
        ->and($actor->hasRole($member, context: $project))->toBeFalse()
        ->and($actor->hasRole($editor, context: $actor))->toBeFalse();
});

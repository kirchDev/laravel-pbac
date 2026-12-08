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

it('keeps an unassigned role’s initial context type and saves none of a rejected update', function (?string $initial, ?string $changed) {
    $role = Role::findOrCreate('editor', $initial);
    $role->fill(['name' => 'renamed', 'context_type' => $changed]);
    expect(fn () => $role->saveQuietly())->toThrow(InvalidArgumentException::class, 'context type');
    expect($role->refresh()->context_type)->toBe($initial)
        ->and($role->name)->toBe('editor');
})->with([[null, Project::class], [Project::class, null], [Project::class, User::class]]);

it('checks the final role attributes after updating observers run', function () {
    $role = Role::findOrCreate('editor', Project::class);
    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $project = projectContext(1);
    $actor->assignRole($role, context: $project);
    Role::updating(function (Role $updating) {
        $updating->context_type = User::class;
    });

    expect(fn () => $role->update(['name' => 'renamed']))->toThrow(InvalidArgumentException::class, 'context type');
    expect($role->refresh()->context_type)->toBe(Project::class)
        ->and($role->name)->toBe('editor')
        ->and($actor->hasRole($role, context: $project))->toBeTrue();
});

it('allows saving an unchanged context type even when it was omitted from the selected columns', function () {
    $role = Role::findOrCreate('editor', Project::class);
    $partial = Role::select('id', 'name')->findOrFail($role->getKey());
    expect($partial->update(['context_type' => Project::class, 'name' => 'renamed']))->toBeTrue()
        ->and($role->refresh()->name)->toBe('renamed')
        ->and($role->context_type)->toBe(Project::class);

    $partial = Role::select('id', 'name')->findOrFail($role->getKey());
    expect(fn () => $partial->update(['context_type' => null]))->toThrow(InvalidArgumentException::class, 'context type');
});

it('distinguishes morph aliases and context keys by their exact spelling', function () {
    $previous = Relation::morphMap();
    Relation::morphMap(['project' => Project::class, 'PROJECT' => User::class], merge: false);
    try {
        $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
        $project = (new Project)->setKeyType('string')->forceFill(['id' => 'One']);
        $other = (new Project)->setKeyType('string')->forceFill(['id' => 'one']);
        $role = Role::findOrCreate('editor', Project::class)->givePermissionTo('edit');
        $actor->assignRole($role, context: $project);
        expect(Role::findOrCreate('editor', User::class)->is($role))->toBeFalse()
            ->and(Pbac::inContext($project, fn () => $actor->can('edit')))->toBeTrue()
            ->and(Pbac::inContext($other, fn () => $actor->can('edit')))->toBeFalse();
    } finally {
        Relation::morphMap($previous, merge: false);
    }
});

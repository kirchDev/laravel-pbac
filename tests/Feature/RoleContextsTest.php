<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ContextOwnedProject;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\User;

it('lists and checks permissions across many active contexts', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);

    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $other = User::create(['name' => 'B', 'email' => 'b@example.test']);
    $team = Team::create(['name' => 'Team']);
    $contexts = array_map(projectContext(...), range(1, 1050));
    $first = $contexts[0];
    $late = $contexts[998]; // Project 999 sorts after the first 900 context keys.
    $inactive = projectContext(1051);

    $actor->assignRole(Role::findOrCreate('editor', $first)->givePermissionTo('z-edit'), context: $first);
    $actor->assignRole(Role::findOrCreate('visitor')->givePermissionTo('visit'), global: true);
    $actor->assignRole(Role::findOrCreate('member', $team), context: $team);
    $team->assignRole(Role::findOrCreate('editor', $late)->givePermissionTo('a-edit')->givePermissionTo('visit'), context: $late);
    $actor->assignRole(Role::findOrCreate('reader', $other)->givePermissionTo('read'), context: $other);
    $actor->assignRole(Role::findOrCreate('reader', $actor)->givePermissionTo('wrong-type'), context: $actor);
    $actor->assignRole(Role::findOrCreate('editor', $inactive)->givePermissionTo('inactive'), context: $inactive);

    Pbac::setContext([...$contexts, $first, $other]);

    expect($actor->permissionNames())->toBe(['a-edit', 'read', 'visit', 'z-edit'])
        ->and($actor->can('z-edit'))->toBeTrue()
        ->and($actor->can('a-edit'))->toBeTrue()
        ->and($actor->can('inactive'))->toBeFalse()
        ->and($actor->can('wrong-type'))->toBeFalse();
});

it('binds separate role definitions and permissions to each context', function () {
    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $first = Project::create(['name' => 'First']);
    $second = Project::create(['name' => 'Second']);
    $role = Role::findOrCreate('editor', $first)->givePermissionTo('edit');
    Role::findOrCreate('editor', $second)->givePermissionTo('publish');
    $global = Role::findOrCreate('editor')->givePermissionTo('visit');

    $actor->assignRole('editor', context: $first);
    $actor->assignRole($global, global: true);
    expect(Pbac::inContext($first, fn () => $actor->can('edit')))->toBeTrue()
        ->and(Pbac::inContext($second, fn () => $actor->can('edit')))->toBeFalse()
        ->and($actor->can('visit'))->toBeTrue();

    expect(fn () => $actor->assignRole($role, context: $second))->toThrow(ModelNotFoundException::class);
    $actor->assignRole('editor', context: $second);
    Pbac::inContext($first, fn () => $actor->syncRoles([]));
    expect(Pbac::inContext($first, fn () => $actor->can('edit')))->toBeFalse()
        ->and(Pbac::inContext($second, fn () => $actor->can('edit')))->toBeFalse()
        ->and(Pbac::inContext($second, fn () => $actor->can('publish')))->toBeTrue()
        ->and($actor->can('visit'))->toBeTrue();
});

it('refreshes authorization in the active context after a role is deleted quietly', function () {
    $actor = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $project = projectContext(1);
    $role = Role::findOrCreate('editor', $project)->givePermissionTo(Permission::findOrCreate('projects.update'));
    $read = Role::findOrCreate('reader', $project)->givePermissionTo('projects.read');
    $actor->assignRoles($role, $read, context: $project);
    Pbac::setContext($project);

    expect($actor->can('projects.update'))->toBeTrue();
    $role->deleteQuietly();
    expect($actor->can('projects.update'))->toBeFalse()
        ->and($actor->can('projects.read'))->toBeTrue();
});

it('uses only global roles for records outside the active context, even after a cached check', function () {
    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $project = Project::create(['name' => 'First']);
    $record = ContextOwnedProject::findOrFail($project->getKey());
    $record->ownerContext = $project;
    Role::findOrCreate('editor', $project)->givePermissionTo('edit');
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
        $role = Role::create(['name' => 'editor', 'context_type' => Project::class, 'context_id' => $project->getKey()]);
        $actor->assignRole('editor', context: $project);
        expect(Role::findByName('editor', $project)->is($role))->toBeTrue()
            ->and($actor->hasRole($role, context: $project))->toBeTrue();
    } finally {
        Relation::morphMap($previous, merge: false);
    }
});

it('rejects assignments for another context type before mutating a set', function () {
    $actor = User::create(['name' => 'A', 'email' => 'a@example.test']);
    $project = projectContext(1);
    $editor = Role::findOrCreate('editor', $project);
    $member = Role::findOrCreate('member', $actor);
    $actor->assignRole($editor, context: $project);

    expect(fn () => $actor->syncRoles([$member], context: $project))->toThrow(ModelNotFoundException::class)
        ->and($actor->hasRole($editor, context: $project))->toBeTrue()
        ->and($actor->hasRole($member, context: $project))->toBeFalse()
        ->and($actor->hasRole($editor, context: $actor))->toBeFalse();
});

it('keeps an unassigned role’s initial context type and saves none of a rejected update', function (?string $initial, ?string $changed) {
    $role = Role::findOrCreate('editor', $initial === null ? null : projectContext(1));
    $role->fill(['name' => 'renamed', 'context_type' => $changed]);
    expect(fn () => $role->saveQuietly())->toThrow(InvalidArgumentException::class, 'context type');
    expect($role->refresh()->context_type)->toBe($initial)
        ->and($role->name)->toBe('editor');
})->with([[null, Project::class], [Project::class, null], [Project::class, User::class]]);

it('checks the final role attributes after updating observers run', function () {
    $role = Role::findOrCreate('editor', projectContext(1));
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
    $role = Role::findOrCreate('editor', projectContext(1));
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
        $project = (new Project)->setKeyType('string')->newFromBuilder(['id' => 'One'])->setKeyType('string');
        $other = (new Project)->setKeyType('string')->newFromBuilder(['id' => 'one'])->setKeyType('string');
        $role = Role::findOrCreate('editor', $project)->givePermissionTo('edit');
        $actor->assignRole($role, context: $project);
        expect(Role::findOrCreate('editor', $actor)->is($role))->toBeFalse()
            ->and(Pbac::inContext($project, fn () => $actor->can('edit')))->toBeTrue()
            ->and(Pbac::inContext($other, fn () => $actor->can('edit')))->toBeFalse();
    } finally {
        Relation::morphMap($previous, merge: false);
    }
});

it('requires a persisted context instance and rejects changes to its id', function () {
    expect(fn () => Role::findOrCreate('editor', Project::class))->toThrow(InvalidArgumentException::class, 'persisted context model')
        ->and(fn () => Role::findOrCreate('editor', (new Project)->forceFill(['id' => 42])))->toThrow(InvalidArgumentException::class);
    $role = Role::findOrCreate('editor', projectContext(1));
    expect(fn () => $role->updateQuietly(['context_id' => '2', 'name' => 'changed']))->toThrow(InvalidArgumentException::class)
        ->and($role->refresh()->context_id)->toBe('1')
        ->and($role->name)->toBe('editor');
});

it('rejects half of a role context in the model and database', function (array $context) {
    $values = ['name' => 'invalid', ...$context];
    expect(fn () => Role::create($values))->toThrow(InvalidArgumentException::class)
        ->and(fn () => DB::table('roles')->insert($values))->toThrow(QueryException::class);
})->with([[['context_type' => Project::class]], [['context_id' => '1']]]);

it('enforces unique names within each role scope in the database', function (bool $scoped) {
    $context = $scoped ? projectContext(1) : null;
    $role = Role::findOrCreate('editor', $context);
    expect(Role::findOrCreate('editor', $context)->is($role))->toBeTrue()
        ->and(fn () => $role->replicate()->save())->toThrow(UniqueConstraintViolationException::class);
})->with([true, false]);

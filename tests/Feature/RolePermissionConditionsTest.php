<?php

declare(strict_types=1);

use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\GuardedRolePermission;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\ProjectEditorCondition;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\User;

it('evaluates a conditional grant against the current actor, permission, context and record on every check', function () {
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class]]);
    $user = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $context = Project::create(['name' => 'Workspace']);
    $record = Project::create(['name' => 'Alice']);
    $role = Role::findOrCreate('editor', $context)->givePermissionTo('projects.update', when: 'project-editor');
    $user->assignRole($role, context: $context);
    Pbac::setContext($context);

    expect($user->can('projects.update', $record))->toBeTrue();
    $record->name = 'Bob';
    expect($user->can('projects.update', $record))->toBeFalse();
    $record->name = 'Alice';
    expect($user->can('projects.update', $record))->toBeTrue();
});

it('accepts only registered condition classes through the grant API and the role permission pivot', function () {
    config(['pbac.conditions' => ['invalid' => Project::class]]);
    $role = Role::findOrCreate('editor');
    $permission = Permission::findOrCreate('update');

    expect(fn () => $role->givePermissionTo($permission, when: 'unregistered'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $role->permissions()->attach($permission, ['condition' => 'invalid']))->toThrow(InvalidArgumentException::class)
        ->and($role->hasPermissionTo($permission))->toBeFalse();
});

it('preserves the target and condition on grants with a guarded custom pivot', function () {
    config([
        'pbac.conditions' => ['project-editor' => ProjectEditorCondition::class],
        'pbac.models.role_permission' => GuardedRolePermission::class,
    ]);
    $role = Role::findOrCreate('editor');
    $record = Project::create(['name' => 'Alice']);
    $role->givePermissionTo('projects.update', $record, when: 'project-editor');

    $pivot = $role->permissions()->firstOrFail()->pivot;
    expect($pivot)->toBeInstanceOf(GuardedRolePermission::class)
        ->and($pivot->condition)->toBe('project-editor')
        ->and($pivot->target_type)->toBe($record->getMorphClass())
        ->and((string) $pivot->target_id)->toBe((string) $record->getKey());
});

it('invalidates a cached decision when granting with model events muted', function () {
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class]]);
    $user = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $record = Project::create(['name' => 'Alice']);
    $permission = Permission::findOrCreate('projects.update');
    $role = Role::findOrCreate('editor');
    $user->assignRole($role, global: true);
    Pbac::setContext($record);

    expect($user->can('projects.update', $record))->toBeFalse();
    Role::withoutEvents(fn () => $role->givePermissionTo($permission, $record, when: 'project-editor'));
    expect($user->can('projects.update', $record))->toBeTrue();
});

it('requires revocation before changing the condition on a grant for the same target', function () {
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class, 'other' => ProjectEditorCondition::class]]);
    $role = Role::findOrCreate('editor');
    $record = projectContext(1);
    $role->givePermissionTo('projects.update', $record, when: 'project-editor');
    $role->givePermissionTo('projects.update', $record, when: 'project-editor');

    expect(fn () => $role->givePermissionTo('projects.update', $record))->toThrow(InvalidArgumentException::class, 'Revoke')
        ->and(fn () => $role->givePermissionTo('projects.update', $record, when: 'other'))->toThrow(InvalidArgumentException::class, 'Revoke')
        ->and($role->permissions()->count())->toBe(1)
        ->and($role->permissions()->firstOrFail()->pivot->condition)->toBe('project-editor');
    $role->revokePermissionTo('projects.update', $record)->givePermissionTo('projects.update', $record);
    expect(fn () => $role->givePermissionTo('projects.update', $record, when: 'project-editor'))->toThrow(InvalidArgumentException::class, 'Revoke');
    $role->givePermissionTo('projects.update', when: 'other');
    expect($role->permissions()->count())->toBe(2);
});

it('skips unevaluable grants and uses another role that grants the same permission', function () {
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class]]);
    $user = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $record = Project::create(['name' => 'Alice']);
    $role = Role::findOrCreate('editor')->givePermissionTo('projects.update', when: 'project-editor');
    $user->assignRole($role, global: true);
    Pbac::setContext(projectContext(2));

    expect($user->can('projects.update'))->toBeFalse()
        ->and($user->permissionNames())->toBe([])
        ->and($user->can('projects.update', $record))->toBeTrue();
    config(['pbac.conditions' => []]);
    expect($user->can('projects.update', $record))->toBeFalse();

    $backup = Role::findOrCreate('backup')->givePermissionTo('projects.update');
    $user->assignRole($backup, global: true);
    expect($user->can('projects.update', $record))->toBeTrue()
        ->and($user->permissionNames())->toBe(['projects.update']);
});

it('skips condition lookup without a record and continues when a registered class cannot load', function () {
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class]]);
    $user = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $record = Project::create(['name' => 'Alice']);
    $role = Role::findOrCreate('editor')->givePermissionTo('projects.update', when: 'project-editor');
    $user->assignRole($role, global: true);

    $missing = 'App\\Conditions\\MissingDependency';
    config(['pbac.conditions.project-editor' => $missing]);
    $lookups = 0;
    $loader = static function (string $class) use ($missing, &$lookups): void {
        if ($class === $missing) {
            $lookups++;
            throw new Error('Condition dependency could not be loaded');
        }
    };
    spl_autoload_register($loader, prepend: true);
    try {
        expect($user->can('projects.update'))->toBeFalse()
            ->and($lookups)->toBe(0)
            ->and($user->can('projects.update', $record))->toBeFalse()
            ->and($lookups)->toBe(1);

        $user->assignRole(Role::findOrCreate('backup')->givePermissionTo('projects.update'), global: true);
        expect($user->can('projects.update', $record))->toBeTrue();
    } finally {
        spl_autoload_unregister($loader);
    }
});

it('checks an inherited conditional grant for the member and tolerates a failing condition', function () {
    config([
        'pbac.conditions' => ['project-editor' => ProjectEditorCondition::class],
        'pbac.inheritance.holders' => [Team::class],
    ]);
    $actor = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $team = Team::create(['name' => 'Engineering']);
    $context = Project::create(['name' => 'Workspace']);
    $record = Project::create(['name' => 'Alice']);
    $role = Role::findOrCreate('editor', $context)->givePermissionTo('projects.update', $record, when: 'project-editor');
    $member = Role::findOrCreate('member', $team);
    $actor->assignRole($member, context: $team);
    $team->assignRole($role, context: $context);
    Pbac::setContext($context);

    expect($actor->can('projects.update', $record))->toBeTrue();
    app()->bind(ProjectEditorCondition::class, fn () => throw new RuntimeException('Condition unavailable'));
    expect($actor->can('projects.update', $record))->toBeFalse();
    $actor->assignRole(Role::findOrCreate('fallback')->givePermissionTo('projects.update'), global: true);
    expect($actor->can('projects.update', $record))->toBeTrue();
});

it('requires revocation before rolling a conditional grant back to a schema without conditions', function () {
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class]]);
    $role = Role::findOrCreate('editor')->givePermissionTo('projects.update', when: 'project-editor');
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000007_add_condition_to_role_permissions.php';
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Revoke')
        ->and($role->permissions()->firstOrFail()->pivot->condition)->toBe('project-editor');
    $role->revokePermissionTo('projects.update');
    $migration->down();
    $migration->up();
});

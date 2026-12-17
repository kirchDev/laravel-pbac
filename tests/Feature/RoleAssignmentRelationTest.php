<?php

declare(strict_types=1);

use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\User;

it('rolls back earlier assignments when an assignment observer cancels an insert', function (string $writer) {
    $holder = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $reader = Role::findOrCreate('reader');
    $editor = Role::findOrCreate('editor');
    RoleAssignment::creating(fn (RoleAssignment $assignment): ?bool => $assignment->role_id == $editor->getKey() ? false : null);

    $write = $writer === 'attach'
        ? fn () => $holder->roles()->attach([$reader, $editor])
        : fn () => $holder->assignRoles($reader, $editor, global: true);

    expect($write)->toThrow(RuntimeException::class, 'Role assignment save was cancelled.')
        ->and($holder->roles()->exists())->toBeFalse();
})->with(['attach', 'assignRoles']);

it('refreshes authorization after quiet assignment inserts, updates and deletes', function () {
    config()->set('pbac.inheritance.holders', [Team::class]);

    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team']);
    $project = projectContext(1);
    $member = Role::findOrCreate('member', $team);
    $lead = Role::findOrCreate('lead', $team);
    $editor = Role::findOrCreate('editor', $project)->givePermissionTo('projects.update');
    $actor->assignRole($member, context: $team);
    Pbac::setContext($project);

    expect($actor->can('projects.update'))->toBeFalse();
    RoleAssignment::withoutEvents(fn () => $team->roles()->attach($editor, ['only_for_role_id' => $member->getKey()]));
    $assignment = $team->roles()->sole()->pivot;
    expect($actor->can('projects.update'))->toBeTrue();
    $assignment->updateQuietly(['only_for_role_id' => $lead->getKey()]);
    expect($actor->can('projects.update'))->toBeFalse();
    $assignment->updateQuietly(['only_for_role_id' => $member->getKey()]);
    expect($actor->can('projects.update'))->toBeTrue();
    $assignment->deleteQuietly();
    expect($actor->can('projects.update'))->toBeFalse();
});

it('rejects invalid assignment identities before writing the assignment set', function (string $writer, string $column) {
    $holder = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $reader = Role::findOrCreate('reader');
    $editor = Role::findOrCreate('editor');
    $holder->roles()->attach($reader);

    $deletions = 0;
    RoleAssignment::deleting(function () use (&$deletions): void {
        $deletions++;
    });

    $records = [$editor->getKey() => [$column => null]];
    if ($writer === 'toggle') {
        $records[$reader->getKey()] = [];
    }

    expect(fn () => $holder->roles()->{$writer}($records))->toThrow(InvalidArgumentException::class, 'assignment identity')
        ->and($deletions)->toBe(0)
        ->and($holder->roles()->sole()->is($reader))->toBeTrue();
})->with(['attach', 'sync', 'toggle'])->with(['role_id', 'model_id', 'model_type']);

it('validates assignment defaults and allows matching identities with a membership restriction', function () {
    $holder = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $reader = Role::findOrCreate('reader');
    $restriction = Role::findOrCreate('member');
    expect(fn () => $holder->roles()->withPivotValue('model_type', '')->attach($reader))
        ->toThrow(InvalidArgumentException::class, 'assignment identity');

    $relation = $holder->roles()->withPivotValue('role_id', (string) $reader->getKey());
    $identity = ['role_id' => $reader->getKey(), 'model_id' => $holder->getKey(), 'model_type' => $holder->getMorphClass()];
    $relation->attach($reader, $identity);
    expect(fn () => $relation->updateExistingPivot($reader, ['model_type' => null]))
        ->toThrow(InvalidArgumentException::class, 'assignment identity')
        ->and($relation->updateExistingPivot($reader, $identity + ['only_for_role_id' => $restriction->getKey()]))->toBe(1)
        ->and((string) $relation->sole()->pivot->only_for_role_id)->toBe((string) $restriction->getKey());
});

it('keeps assignment identities fixed after update observers and during quiet saves', function (string $column, bool $quiet) {
    $holder = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $role = Role::findOrCreate('reader');
    $restriction = Role::findOrCreate('member');
    $holder->roles()->attach($role);
    $assignment = $holder->roles()->sole()->pivot;

    if ($quiet) {
        $assignment->setAttribute($column, null);
    } else {
        RoleAssignment::updating(fn (RoleAssignment $pivot) => $pivot->setAttribute($column, null));
    }

    $write = $quiet ? 'updateQuietly' : 'update';
    expect(fn () => $assignment->{$write}(['only_for_role_id' => $restriction->getKey()]))
        ->toThrow(InvalidArgumentException::class, 'assignment identity')
        ->and($holder->roles()->sole()->pivot->only_for_role_id)->toBeNull();
})->with(['role_id', 'model_id', 'model_type'])->with([true, false]);

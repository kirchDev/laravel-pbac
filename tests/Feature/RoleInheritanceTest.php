<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\SoftDeletingTeam;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\User;

it('requires teams to opt in before members inherit a role', function (mixed $holders) {
    if ($holders !== []) {
        config(['pbac.inheritance.holders' => $holders]);
    }

    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team']);
    $project = projectContext(1);
    $member = Role::findOrCreate('member', $team);
    $actor->assignRole($member, context: $team);
    $viewer = Role::findOrCreate('viewer', $project)->givePermissionTo('projects.read');
    $team->assignRole($viewer, context: $project, onlyForRole: $member);
    $directRole = Role::findOrCreate('commenter', $project)->givePermissionTo('projects.comment');
    $actor->assignRole($directRole, context: $project);

    Pbac::inContext($project, function () use ($actor, $project, $viewer): void {
        expect($actor->can('projects.read'))->toBeFalse()
            ->and($actor->can('projects.comment'))->toBeTrue()
            ->and($actor->hasRole($viewer))->toBeFalse()
            ->and($actor->permissionNames())->toBe(['projects.comment'])
            ->and(Pbac::permissionCandidates($actor, 'projects.read', $project->getMorphClass())->contexts)->toBe([])
            ->and(Pbac::inspectMany($actor, 'projects.read', collect([$project]))->first()->denied())->toBeTrue();
    });
})->with([
    'package default' => [[]],
    'missing value' => [null],
    'scalar' => [Team::class],
    'associative array' => [['team' => Team::class]],
    'malformed entry' => [[Team::class, false]],
    'unknown alias and other model' => [['unknown-holder', Project::class]],
]);

it('grants team members the roles held by their team in the active project', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team A']);
    $project = projectContext(1);
    $member = Role::findOrCreate('member', $team)->givePermissionTo('teams.read');
    $viewer = Role::findOrCreate('viewer', $project)->givePermissionTo('projects.read');

    $actor->assignRole($member, context: $team);
    $team->assignRole($viewer, context: $project);
    Pbac::setContext($project);

    expect($actor->can('projects.read'))->toBeTrue()
        ->and($actor->hasRole($viewer))->toBeTrue()
        ->and($actor->permissionNames())->toBe(['projects.read'])
        ->and($actor->can('teams.read'))->toBeFalse();
    Pbac::setContext(projectContext(2));
    expect($actor->can('projects.read'))->toBeFalse();
});

it('accepts a model class or its registered morph alias for existing assignments', function (string $holder) {
    $originalMap = Relation::morphMap();
    Relation::morphMap(['pbac-test-team' => Team::class]);

    try {
        $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
        $team = Team::create(['name' => 'Team']);
        $project = projectContext(1);
        $member = Role::findOrCreate('member', $team);
        $actor->assignRole($member, context: $team);
        $team->assignRole(Role::findOrCreate('viewer', $project)->givePermissionTo('projects.read'), context: $project, onlyForRole: $member);

        config(['pbac.inheritance.holders' => ['unknown-holder', $holder]]);

        expect(Pbac::inContext($project, fn () => $actor->can('projects.read')))->toBeTrue()
            ->and(array_column(Pbac::roleContexts($actor, $project->getMorphClass()), 'id'))->toBe([(string) $project->getKey()]);
    } finally {
        Relation::morphMap($originalMap, merge: false);
    }
})->with([
    'model class' => [Team::class],
    'morph alias' => ['pbac-test-team'],
]);

it('keeps independent restrictions and clears cached access when either assignment disappears', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    Schema::enableForeignKeyConstraints();
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team A']);
    $project = projectContext(1);
    $lead = Role::findOrCreate('lead', $team);
    $auditor = Role::findOrCreate('auditor', $team);
    $member = Role::findOrCreate('member', $team);
    $editor = Role::findOrCreate('editor', $project)->givePermissionTo('edit');

    $actor->assignRole($member, context: $team);
    $team->assignRole($editor, context: $project, onlyForRole: $lead);
    $team->assignRole($editor, context: $project, onlyForRole: $auditor);
    $team->assignRole($editor, context: $project, onlyForRole: $lead);
    Pbac::setContext($project);
    expect($team->roles()->count())->toBe(2)
        ->and($actor->can('edit'))->toBeFalse();
    $actor->assignRole($lead, context: $team);
    expect($actor->can('edit'))->toBeTrue();
    $actor->removeRole($lead, context: $team);
    expect($actor->can('edit'))->toBeFalse();
    $actor->assignRole($auditor, context: $team);
    expect($actor->can('edit'))->toBeTrue();

    $team->removeRole($editor, onlyForRole: $lead);
    expect($actor->can('edit'))->toBeTrue();
    $team->assignRole($editor);
    expect($team->roles()->count())->toBe(2);
    $auditor->delete();
    expect($team->roles()->count())->toBe(1)
        ->and($actor->can('edit'))->toBeTrue();
    $team->assignRole($editor, onlyForRole: $lead);
    $team->removeRole($editor);
    expect($team->roles()->count())->toBe(0)
        ->and($actor->can('edit'))->toBeFalse();
});

it('syncs the whole context including restricted assignments and leaves other contexts alone', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team A']);
    $first = projectContext(1);
    $second = projectContext(2);
    $member = Role::findOrCreate('member', $team);
    $lead = Role::findOrCreate('lead', $team);
    $editor = Role::findOrCreate('editor', $first)->givePermissionTo('edit');
    $viewer = Role::findOrCreate('viewer', $first)->givePermissionTo('view');
    $team->assignRole($editor, context: $first, onlyForRole: $lead);
    $team->assignRole(Role::findOrCreate('editor', $second)->givePermissionTo('edit'), context: $second, onlyForRole: $member);
    $actor->assignRole($member, context: $team);

    Pbac::setContext($first);
    expect($actor->can('edit'))->toBeFalse();
    $team->syncRoles([$editor, ['role' => $viewer, 'onlyForRole' => $lead]]);
    expect($actor->can('edit'))->toBeTrue()
        ->and($actor->can('view'))->toBeFalse()
        ->and($team->roles()->count())->toBe(3);
    $actor->assignRole($lead, context: $team);
    expect($actor->can('view'))->toBeTrue();
    $team->syncRoles([]);
    expect($actor->can('edit'))->toBeFalse()
        ->and($actor->can('view'))->toBeFalse();
    Pbac::setContext($second);
    expect($actor->can('edit'))->toBeTrue();
});

it('records the granting role and its holder in a team member’s decision trace', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team A']);
    $project = projectContext(1);
    $member = Role::findOrCreate('member', $team);
    $editor = Role::findOrCreate('editor', $project)->givePermissionTo('edit');
    $actor->assignRole($member, context: $team);
    $team->assignRole($editor, context: $project);
    Pbac::setContext($project);

    expect($actor->can('edit'))->toBeTrue();
    $entry = collect(Pbac::lastDecision()->trace()->all())->firstWhere('step', 'role_permission_grant');

    expect($entry['context'] ?? [])->toMatchArray([
        'role' => 'editor',
        'role_id' => $editor->getKey(),
        'holder_type' => $team->getMorphClass(),
        'holder_id' => $team->getKey(),
    ]);
});

it('stops at direct team membership in cycles and never inherits global roles', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'A']);
    $parent = Team::create(['name' => 'B']);
    $project = projectContext(1);
    $member = Role::findOrCreate('member', $team);
    $editor = Role::findOrCreate('editor', $project)->givePermissionTo('edit');
    $support = Role::findOrCreate('support')->givePermissionTo('assist');
    $actor->assignRole($member, context: $team);
    $team->assignRole(Role::findOrCreate('member', $parent), context: $parent)->assignRole($support, global: true);
    $parent->assignRole($member, context: $team)->assignRole($editor, context: $project);
    Pbac::setContext($project);

    expect($team->hasRole($editor))->toBeTrue()
        ->and($actor->can('edit'))->toBeFalse()
        ->and($actor->can('assist'))->toBeFalse()
        ->and($actor->hasRole($support, global: true))->toBeFalse();
});

it('invalidates a cached grant when its assignment is detached through the relation', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team A']);
    $project = projectContext(1);
    $member = Role::findOrCreate('member', $team);
    $editor = Role::findOrCreate('editor', $project)->givePermissionTo('edit');
    $actor->assignRole($member, context: $team);
    $team->assignRole($editor, context: $project);
    Pbac::setContext($project);
    expect($actor->can('edit'))->toBeTrue();

    $team->roles()->detach($editor);
    expect($actor->can('edit'))->toBeFalse();
});

it('retains the compact context key across a migration round trip', function () {
    $migration = require __DIR__.'/../../database/migrations/0001_01_01_000006_add_role_inheritance.php';
    $columns = ['role_id', 'model_type', 'model_id'];
    $table = config('pbac.table_names.model_has_roles');
    expect(Schema::hasIndex($table, [...$columns, 'only_for_role_id'], 'unique'))->toBeTrue();

    $migration->down();
    expect(Schema::hasIndex($table, $columns, 'unique'))->toBeTrue();
    $migration->up();
    expect(Schema::hasIndex($table, [...$columns, 'only_for_role_id'], 'unique'))->toBeTrue();
});

it('revokes inherited access immediately when a team is deleted', function (bool $bulk) {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team A']);
    $project = Project::create(['name' => 'Project']);
    $member = Role::findOrCreate('member', $team);
    $viewer = Role::findOrCreate('viewer', $project)->givePermissionTo('projects.read');
    $actor->assignRole($member, context: $team);
    $team->assignRole($viewer, context: $project);
    Pbac::setContext($project);
    expect($actor->can('projects.read'))->toBeTrue();

    if ($bulk) {
        Team::query()->whereKey($team->getKey())->delete();
    } else {
        $team->delete();
        expect($actor->roles()->count())->toBe(0)
            ->and($team->roles()->count())->toBe(0)
            ->and(Role::find($member->id))->toBeNull()
            ->and(Role::find($viewer->id))->not->toBeNull();
    }

    expect($actor->can('projects.read'))->toBeFalse()
        ->and($actor->hasRole($viewer))->toBeFalse()
        ->and($actor->permissionNames())->toBe([]);
})->with(['model delete' => false, 'bulk delete' => true]);

it('removes assignments of the deleted context roles with foreign keys disabled', function () {
    if (DB::getDriverName() === 'pgsql') {
        $this->markTestSkipped('PostgreSQL does not support disabling foreign keys through the schema builder.');
    }

    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = Team::create(['name' => 'Team A']);
    $otherTeam = Team::create(['name' => 'Team B']);
    $project = projectContext((int) $team->getKey());
    $deletedRole = Role::findOrCreate('member', $team);
    $otherRole = Role::findOrCreate('member', $otherTeam);
    $projectRole = Role::findOrCreate('member', $project);
    $globalRole = Role::findOrCreate('member');
    $actor->assignRole($deletedRole, context: $team);
    $actor->assignRole($otherRole, context: $otherTeam);
    $actor->assignRole($projectRole, context: $project);
    $actor->assignRole($globalRole, global: true);

    Schema::withoutForeignKeyConstraints(fn () => $team->delete());

    $remainingRoles = [$otherRole->getKey(), $projectRole->getKey(), $globalRole->getKey()];
    expect(DB::table('model_has_roles')->pluck('role_id')->all())->toEqualCanonicalizing($remainingRoles)
        ->and(Role::query()->pluck('id')->all())->toEqualCanonicalizing($remainingRoles);
});

it('honours soft deletion and restoration before a team is permanently removed', function () {
    config(['pbac.inheritance.holders' => [SoftDeletingTeam::class]]);
    Schema::table('teams', fn (Blueprint $table) => $table->softDeletes());
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $team = SoftDeletingTeam::create(['name' => 'Team A']);
    $project = Project::create(['name' => 'Project']);
    $actor->assignRole(Role::findOrCreate('member', $team), context: $team);
    $team->assignRole(Role::findOrCreate('viewer', $project)->givePermissionTo('read'), context: $project);
    Pbac::setContext($project);
    expect($actor->can('read'))->toBeTrue();

    $team->delete();
    expect($actor->can('read'))->toBeFalse();
    $team->restore();
    expect($actor->can('read'))->toBeTrue();
    $team->forceDelete();
    expect($actor->can('read'))->toBeFalse()
        ->and($actor->roles()->count())->toBe(0);
});

it('uses the persisted holder and membership identities when a model has an unsaved key change', function () {
    config(['pbac.inheritance.holders' => [Team::class]]);
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $first = Team::create(['name' => 'First']);
    $second = Team::create(['name' => 'Second']);
    $firstId = $first->getKey();
    $project = Project::create(['name' => 'Project']);
    $member = Role::findOrCreate('member', $first);
    $viewer = Role::findOrCreate('viewer', $project)->givePermissionTo('view');
    $editor = Role::findOrCreate('editor', $project)->givePermissionTo('edit');
    $first->assignRole($viewer, context: $project);
    $second->assignRole($editor, context: $project);
    $actor->assignRole($member, context: $first);
    $actor->assignRole(Role::findOrCreate('member', $second), context: $second);
    $first->id = $second->getKey();
    Pbac::setContext($project);

    expect(app(Authorizer::class)->inspect($first, 'edit')->allowed())->toBeFalse()
        ->and($first->permissionNames())->toBe(['view'])
        ->and($first->hasRole($viewer))->toBeTrue();
    $first->syncRoles([$viewer, $editor]);
    expect(Team::findOrFail($firstId)->roles()->count())->toBe(2)
        ->and($second->roles()->count())->toBe(1);

    $first->delete();
    expect(Team::find($firstId))->toBeNull()
        ->and($second->fresh()->roles()->count())->toBe(1)
        ->and($actor->roles()->pluck('context_id')->all())->toBe([(string) $second->getKey()])
        ->and($actor->can('view'))->toBeFalse()
        ->and($actor->can('edit'))->toBeTrue();
});

it('retains the saved role, permission and context keys in assignment and grant mutations', function () {
    $actor = User::create(['name' => 'Member', 'email' => 'member@example.test']);
    $project = Project::create(['name' => 'First']);
    $otherProject = Project::create(['name' => 'Second']);
    $first = Role::findOrCreate('first', $project);
    $second = Role::findOrCreate('second', $project);
    $permission = Permission::findOrCreate('read');
    $otherPermission = Permission::findOrCreate('edit');
    $firstProject = $project->fresh();
    $project->id = $otherProject->getKey();
    $first->id = $second->getKey();
    $permission->id = $otherPermission->getKey();

    $first->givePermissionTo($permission);
    $actor->assignRole($first, context: $project);
    Pbac::setContext($firstProject);
    expect($actor->can('read'))->toBeTrue()
        ->and($actor->can('edit'))->toBeFalse()
        ->and($second->permissions()->count())->toBe(0);
    Pbac::setContext($otherProject);
    expect($actor->can('read'))->toBeFalse();
    $first->revokePermissionTo($permission);
    Pbac::setContext($firstProject);
    expect($actor->can('read'))->toBeFalse();
});

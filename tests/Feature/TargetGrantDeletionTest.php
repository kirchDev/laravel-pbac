<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\ProjectEditorCondition;
use KirchDev\Pbac\Tests\Fixtures\SoftDeletingTeam;
use KirchDev\Pbac\Tests\Fixtures\Team;
use KirchDev\Pbac\Tests\Fixtures\User;

it('revokes a targeted grant when a deleted team key is reused', function () {
    $actor = User::create(['name' => 'Reader', 'email' => 'reader@example.test']);
    $team = Team::create(['name' => 'Original']);
    $role = Role::findOrCreate('reader')->givePermissionTo('teams.view', $team);
    $actor->assignRole($role, global: true);

    expect($actor->can('teams.view', $team))->toBeTrue();

    $team->delete();
    $replacement = Team::forceCreate(['id' => $team->getKey(), 'name' => 'Replacement']);

    expect($actor->can('teams.view', $replacement))->toBeFalse();
});

it('keeps targeted grants through restoration and removes only matching grants on force delete', function () {
    Schema::table('teams', fn (Blueprint $table) => $table->softDeletes());
    $team = SoftDeletingTeam::create(['name' => 'Original']);
    $otherTeam = SoftDeletingTeam::create(['name' => 'Other']);
    $teamWithSameKey = Team::findOrFail($team->getKey());
    $context = projectContext(1);
    $role = Role::findOrCreate('reader')
        ->givePermissionTo('teams.view', $team)
        ->givePermissionTo('teams.view', $otherTeam)
        ->givePermissionTo('teams.view', $teamWithSameKey)
        ->givePermissionTo('teams.list');
    config(['pbac.conditions' => ['project-editor' => ProjectEditorCondition::class]]);
    $scopedRole = Role::findOrCreate('editor', $context)
        ->givePermissionTo('teams.edit', $team, when: 'project-editor');

    $team->delete();
    expect($role->hasPermissionTo('teams.view', $team))->toBeTrue();
    $team->restore();
    expect($scopedRole->hasPermissionTo('teams.edit', $team))->toBeTrue();

    $team->id = $otherTeam->getKey();
    $team->forceDelete();
    expect($role->hasPermissionTo('teams.view', $team))->toBeFalse()
        ->and($scopedRole->hasPermissionTo('teams.edit', $team))->toBeFalse()
        ->and($role->hasPermissionTo('teams.view', $otherTeam))->toBeTrue()
        ->and($role->hasPermissionTo('teams.view', $teamWithSameKey))->toBeTrue()
        ->and($role->hasPermissionTo('teams.list'))->toBeTrue();
});

it('restores a targeted grant when the caller rolls back a team delete', function () {
    $team = Team::create(['name' => 'Original']);
    $role = Role::findOrCreate('reader')->givePermissionTo('teams.view', $team);

    $connection = $team->getConnection();
    $connection->beginTransaction();
    try {
        $team->delete();
        expect($role->hasPermissionTo('teams.view', $team))->toBeFalse();
    } finally {
        $connection->rollBack();
    }

    $restored = Team::findOrFail($team->getKey());
    expect($role->hasPermissionTo('teams.view', $restored))->toBeTrue();
});

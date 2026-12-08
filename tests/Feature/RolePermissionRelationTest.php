<?php

declare(strict_types=1);

use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\Models\Permission;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Tests\Fixtures\GuardedRolePermission;
use KirchDev\Pbac\Tests\Fixtures\Project;
use KirchDev\Pbac\Tests\Fixtures\ProjectEditorCondition;
use KirchDev\Pbac\Tests\Fixtures\User;

beforeEach(function () {
    config([
        'pbac.conditions' => ['owns' => ProjectEditorCondition::class, 'other' => ProjectEditorCondition::class],
        'pbac.models.role_permission' => GuardedRolePermission::class,
    ]);
});

function grantRelationModels(string $direction): array
{
    $role = Role::findOrCreate('editor');
    $permission = Permission::findOrCreate('projects.update');

    return $direction === 'permissions' ? [$role, $permission] : [$permission, $role];
}

it('preserves a guarded pivot’s restrictions through relationship grant writers', function (string $direction, string $writer) {
    [$parent, $related] = grantRelationModels($direction);
    $project = Project::create(['name' => 'Workspace']);
    $attributes = ['target_type' => $project->getMorphClass(), 'target_id' => $project->getKey(), 'condition' => 'owns'];

    $records = [$related->getKey() => $attributes];
    $parent->{$direction}()->{$writer}($records);

    $grant = $parent->{$direction}()->sole()->pivot;
    expect($grant)->toBeInstanceOf(GuardedRolePermission::class)
        ->and($grant->target_type)->toBe($project->getMorphClass())
        ->and((string) $grant->target_id)->toBe((string) $project->getKey())
        ->and($grant->condition)->toBe('owns');
})->with(['permissions', 'roles'])->with(['attach', 'sync', 'syncWithoutDetaching']);

it('leaves touched timestamps unchanged for identical grants', function (string $direction, string $writer) {
    [$parent, $related] = grantRelationModels($direction);
    $parent->setTouchedRelations([$direction]);
    $parent->{$direction}()->attach($related, ['condition' => 'owns']);
    $timestamp = $related->fresh()->updated_at;

    $this->travel(2)->minutes();
    $relation = $parent->{$direction}();
    if ($writer === 'updateExistingPivot') {
        expect($relation->updateExistingPivot($related, ['condition' => 'owns']))->toBe(0);
    } else {
        $relation->{$writer}([$related->getKey() => ['condition' => 'owns']]);
    }

    expect($related->fresh()->updated_at->equalTo($timestamp))->toBeTrue();
})->with(['permissions', 'roles'])->with(['attach', 'sync', 'syncWithoutDetaching', 'updateExistingPivot']);

it('touches permissions only when givePermissionTo creates the grant', function () {
    $role = Role::findOrCreate('editor')->setTouchedRelations(['permissions']);
    $permission = Permission::findOrCreate('edit');
    $timestamp = $permission->updated_at;
    $this->travel(2)->minutes();
    $role->givePermissionTo($permission, when: 'owns');
    $touched = $permission->fresh()->updated_at;
    expect($touched->greaterThan($timestamp))->toBeTrue();

    $this->travel(2)->minutes();
    $role->givePermissionTo($permission, when: 'owns');
    expect($permission->fresh()->updated_at->equalTo($touched))->toBeTrue();
});

it('rejects a conflicting regrant without changing any grant or touched timestamp', function (string $direction, string $writer, ?string $original, ?string $requested) {
    [$parent, $related] = grantRelationModels($direction);
    $new = $related::findOrCreate('new');
    $keep = $related::findOrCreate('keep');
    $parent->setTouchedRelations([$direction]);
    $relation = $parent->{$direction}();
    $relation->attach($related, ['condition' => $original]);
    $relation->attach($keep);
    $timestamp = $related->fresh()->updated_at;
    $this->travel(2)->minutes();

    $write = $writer === 'updateExistingPivot'
        ? fn () => $relation->updateExistingPivot($related, ['condition' => $requested])
        : fn () => $relation->{$writer}([$new->getKey() => [], $related->getKey() => $requested === null ? [] : ['condition' => $requested]]);
    expect($write)->toThrow(InvalidArgumentException::class, 'Revoke');
    $grants = $parent->{$direction}()->get()->keyBy($related->getKeyName());
    expect($grants)->toHaveCount(2)
        ->and($grants->has($new->getKey()))->toBeFalse()
        ->and($grants->has($keep->getKey()))->toBeTrue()
        ->and($grants->get($related->getKey())->pivot->condition)->toBe($original)
        ->and($related->fresh()->updated_at->equalTo($timestamp))->toBeTrue();
})->with(['permissions', 'roles'])->with(['attach', 'sync', 'syncWithoutDetaching', 'updateExistingPivot'])
    ->with([['owns', 'other'], ['owns', null], [null, 'owns']]);

it('syncs a grant for its own target when the related model already has a different targeted grant', function (string $direction, string $writer) {
    [$parent, $related] = grantRelationModels($direction);
    $project = Project::create(['name' => 'Workspace']);
    $relation = $parent->{$direction}();
    $relation->attach($related, ['condition' => 'other']);

    $records = [$related->getKey() => ['target_type' => $project->getMorphClass(), 'target_id' => $project->getKey(), 'condition' => 'owns']];
    expect($relation->{$writer}($records)['attached'])->toBe([$related->getKey()])
        ->and($relation->{$writer}($records))->toBe(['attached' => [], 'detached' => [], 'updated' => []])
        ->and($relation->get()->pluck('pivot.condition')->sort()->values()->all())->toBe(['other', 'owns']);
})->with(['permissions', 'roles'])->with(['sync', 'syncWithoutDetaching']);

it('updates only the selected grant when changing a guarded target on an existing pivot', function (string $direction) {
    [$parent, $related] = grantRelationModels($direction);
    $first = Project::create(['name' => 'First']);
    $second = Project::create(['name' => 'Second']);
    $relation = $parent->{$direction}();
    $relation->attach($related, ['condition' => 'other']);
    $relation->attach($related, ['target_type' => $first->getMorphClass(), 'target_id' => $first->getKey(), 'condition' => 'owns']);

    $changed = $relation->wherePivot('target_id', $first->getKey())->updateExistingPivot($related, ['target_id' => $second->getKey()]);
    $grants = $parent->{$direction}()->get()->pluck('pivot')->keyBy('condition');
    expect($changed)->toBe(1)
        ->and((string) $grants['owns']->target_id)->toBe((string) $second->getKey())
        ->and($grants['other']->target_type)->toBeNull()
        ->and($grants['other']->target_id)->toBeNull();
})->with(['permissions', 'roles']);

it('matches a targeted regrant on updateExistingPivot even when the broad grant was attached first', function (string $direction) {
    [$parent, $related] = grantRelationModels($direction);
    $target = Project::create(['name' => 'Workspace']);
    $attributes = ['target_type' => $target->getMorphClass(), 'target_id' => $target->getKey(), 'condition' => 'owns'];
    $relation = $parent->{$direction}();
    $relation->attach($related, ['condition' => 'other']);
    $relation->attach($related, $attributes);

    expect($relation->updateExistingPivot($related, $attributes))->toBe(0);
    $scoped = $relation->wherePivot('target_id', $target->getKey());
    expect(fn () => $scoped->updateExistingPivot($related, ['target_type' => null, 'target_id' => null]))
        ->toThrow(InvalidArgumentException::class, 'Revoke')
        ->and($scoped->count())->toBe(1);
})->with(['permissions', 'roles']);

it('rejects unregistered conditions on guarded pivot writes', function (string $direction, string $writer) {
    [$parent, $related] = grantRelationModels($direction);
    $relation = $parent->{$direction}();
    if ($writer === 'updateExistingPivot') {
        $relation->attach($related, ['condition' => 'owns']);
        expect(fn () => $relation->updateExistingPivot($related, ['condition' => 'unknown']))
            ->toThrow(InvalidArgumentException::class, 'Unregistered')
            ->and($relation->sole()->pivot->condition)->toBe('owns');
    } else {
        expect(fn () => $relation->{$writer}([$related->getKey() => ['condition' => 'unknown']]))
            ->toThrow(InvalidArgumentException::class, 'Unregistered')
            ->and($relation->exists())->toBeFalse();
    }
})->with(['permissions', 'roles'])->with(['attach', 'sync', 'syncWithoutDetaching', 'updateExistingPivot']);

it('clears cached denials when relationship writes have model events muted', function (string $direction, string $writer) {
    [$parent, $related] = grantRelationModels($direction);
    $role = $direction === 'permissions' ? $parent : $related;
    $actor = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $actor->assignRole($role, global: true);
    $project = Project::create(['name' => 'Alice']);
    Pbac::setContext($project);
    $relation = $parent->{$direction}();
    $attributes = ['target_type' => $project->getMorphClass(), 'target_id' => $project->getKey(), 'condition' => 'owns'];
    if ($writer === 'updateExistingPivot') {
        $other = Project::create(['name' => 'Another project']);
        $relation->attach($related, array_replace($attributes, ['target_id' => $other->getKey()]));
    }

    expect($actor->can('projects.update', $project))->toBeFalse();
    Role::withoutEvents(fn () => $writer === 'updateExistingPivot'
        ? $relation->updateExistingPivot($related, $attributes)
        : $relation->{$writer}([$related->getKey() => $attributes]));
    expect($actor->can('projects.update', $project))->toBeTrue();
})->with(['permissions', 'roles'])->with(['attach', 'sync', 'syncWithoutDetaching', 'updateExistingPivot']);

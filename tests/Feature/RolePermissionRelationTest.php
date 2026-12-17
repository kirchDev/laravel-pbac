<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

it('rejects top-level OR pivot filters on relationship writes', function (string $relationship, Closure $filter, Closure $write) {
    [$role, $permission] = grantRelationModels('permissions');
    [$relation, $column] = match ($relationship) {
        'role grants' => [$role->permissions(), 'target_id'],
        'permission grants' => [$permission->roles(), 'target_id'],
        'role assignments' => [User::create(['name' => 'Alice', 'email' => 'alice@example.test'])->roles(), 'only_for_role_id'],
    };

    $filter($relation, $column);

    expect($relation->get())->toBeEmpty()
        ->and(fn () => $write($relation))->toThrow(InvalidArgumentException::class, 'OR pivot filters');
})->with(['role grants', 'permission grants', 'role assignments'])->with([
    'basic attach' => [fn ($relation, $column) => $relation->wherePivot($column, '=', 1, 'OR'), fn ($relation) => $relation->attach([], touch: false)],
    'null attach' => [fn ($relation, $column) => $relation->orWherePivotNull($column), fn ($relation) => $relation->attach([], touch: false)],
    'OR-connected closure detach' => [
        fn ($relation, $column) => $relation->orWherePivot(fn ($query) => $query->whereNull($column)),
        fn ($relation) => $relation->detach(touch: false),
    ],
    'negated range detach' => [fn ($relation, $column) => $relation->orWherePivotNotBetween($column, [1, 2]), fn ($relation) => $relation->detachOrFail([], false)],
    'negated set sync' => [fn ($relation, $column) => $relation->orWherePivotNotIn($column, [1]), fn ($relation) => $relation->syncWithoutDetachingOrFail([])],
    'null toggle' => [fn ($relation, $column) => $relation->orWherePivotNotNull($column), fn ($relation) => $relation->toggleOrFail([])],
    'set update' => [fn ($relation, $column) => $relation->orWherePivotIn($column, [1]), fn ($relation) => $relation->updateExistingPivotOrFail(1, [])],
    'range touch' => [fn ($relation, $column) => $relation->orWherePivotBetween($column, [1, 2]), fn ($relation) => $relation->touch()],
]);

it('rejects OR pivot filters before creating a related permission', function () {
    $role = Role::findOrCreate('editor');
    $relation = $role->permissions()->orWherePivotNull('condition');

    expect(fn () => $relation->create(['name' => 'projects.export']))->toThrow(InvalidArgumentException::class, 'OR pivot filters')
        ->and(Permission::query()->where('name', 'projects.export')->exists())->toBeFalse();
});

it('allows an OR inside an AND-connected pivot filter when detaching a grant', function () {
    [$role, $permission] = grantRelationModels('permissions');
    $role->permissions()->attach($permission, ['condition' => 'owns']);

    $relation = $role->permissions()->wherePivot(fn ($query) => $query->where('condition', 'other')->orWhere('condition', 'owns'));

    expect($relation->detach($permission))->toBe(1)
        ->and($role->permissions()->get())->toBeEmpty();
});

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

it('rolls back a role rollout when a grant observer cancels the write', function () {
    $permission = Permission::findOrCreate('projects.update');
    GuardedRolePermission::creating(fn (): bool => false);

    expect(fn () => DB::transaction(fn () => Role::findOrCreate('editor')->givePermissionTo($permission)))
        ->toThrow(RuntimeException::class, 'Permission grant save was cancelled.');
    expect(Role::query()->where('name', 'editor')->exists())->toBeFalse();
});

it('aborts a grant relation write when a dirty pivot update is cancelled', function (string $direction, string $writer) {
    Schema::table('role_has_permissions', fn (Blueprint $table) => $table->string('note')->nullable());
    [$parent, $related] = grantRelationModels($direction);
    $kept = $related::findOrCreate('kept');
    $relation = $parent->{$direction}()->withPivot('note');
    $relation->attach($kept);
    $relation->attach($related, ['note' => 'original']);
    GuardedRolePermission::updating(fn (): bool => false);

    $write = $writer === 'sync'
        ? fn () => $relation->sync([$related->getKey() => ['note' => 'changed']])
        : fn () => $relation->updateExistingPivot($related, ['note' => 'changed']);

    expect($relation->updateExistingPivot($related, ['note' => 'original']))->toBe(0)
        ->and($write)->toThrow(RuntimeException::class, 'Permission grant save was cancelled.')
        ->and($relation->count())->toBe(2)
        ->and($relation->whereKey($related->getKey())->sole()->pivot->note)->toBe('original');
})->with(['permissions', 'roles'])->with(['sync', 'updateExistingPivot']);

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

it('preserves targeted grants when syncing related IDs without attributes', function (string $direction, string $method) {
    [$parent, $related] = grantRelationModels($direction);
    $relation = $parent->{$direction}();
    $first = Project::create(['name' => 'First']);
    $second = Project::create(['name' => 'Second']);
    $relation->attach($related, ['target_type' => $first->getMorphClass(), 'target_id' => $first->getKey(), 'condition' => 'owns']);
    $relation->attach($related, ['target_type' => $second->getMorphClass(), 'target_id' => $second->getKey(), 'condition' => 'other']);

    $changes = match ($method) {
        'syncWithPivotValues', 'syncWithPivotValuesOrFail' => $relation->{$method}([$related->getKey()], []),
        'sync' => $relation->sync([$related->getKey()]),
        'syncOrFail' => $relation->syncOrFail($related),
        default => $relation->{$method}([$related->getKey() => []]),
    };

    expect($changes)->toBe(['attached' => [], 'detached' => [], 'updated' => []])
        ->and($relation->get()->pluck('pivot.condition')->sort()->values()->all())->toBe(['other', 'owns']);
})->with(['permissions', 'roles'])->with([
    'sync', 'syncOrFail', 'syncWithoutDetaching', 'syncWithoutDetachingOrFail', 'syncWithPivotValues', 'syncWithPivotValuesOrFail',
]);

it('syncs grant membership by related ID and adds an untargeted grant on explicit request', function (string $direction) {
    [$parent, $kept] = grantRelationModels($direction);
    $omitted = $kept::findOrCreate('omitted');
    $relation = $parent->{$direction}();
    $first = Project::create(['name' => 'First']);
    $second = Project::create(['name' => 'Second']);
    $relation->attach($kept, ['target_type' => $first->getMorphClass(), 'target_id' => $first->getKey()]);
    $relation->attach($omitted, ['target_type' => $first->getMorphClass(), 'target_id' => $first->getKey()]);
    $relation->attach($omitted, ['target_type' => $second->getMorphClass(), 'target_id' => $second->getKey()]);

    expect($relation->syncWithPivotValues([$kept->getKey()], ['target_type' => null], detaching: false))
        ->toBe(['attached' => [$kept->getKey()], 'detached' => [], 'updated' => []])
        ->and($relation->count())->toBe(4)
        ->and($relation->sync($kept))->toBe(['attached' => [], 'detached' => [$omitted->getKey()], 'updated' => []])
        ->and($relation->get()->pluck('pivot.target_id')->all())->toEqualCanonicalizing([$first->getKey(), null]);
})->with(['permissions', 'roles']);

it('rejects ambiguous sync targets before writing any grants', function (string $direction) {
    [$parent, $related] = grantRelationModels($direction);
    $omitted = $related::findOrCreate('omitted');
    $new = $related::findOrCreate('new');
    $target = Project::create(['name' => 'Workspace']);
    $relation = $parent->{$direction}();
    $relation->attach($related, ['target_type' => $target->getMorphClass(), 'target_id' => $target->getKey()]);
    $relation->attach($omitted);
    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes) {
        if (preg_match('/^\s*(insert|delete|update)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    foreach ([
        ['condition' => 'owns'],
        ['target_id' => $target->getKey()],
        ['target_type' => $target->getMorphClass()],
        ['target_type' => $target->getMorphClass(), 'target_id' => null],
        ['target_type' => null, 'target_id' => $target->getKey()],
        ['target_id' => null],
    ] as $attributes) {
        expect(fn () => $relation->sync([$new->getKey() => [], $related->getKey() => $attributes]))
            ->toThrow(InvalidArgumentException::class, 'target');
    }

    expect($writes)->toBe([])
        ->and($relation->count())->toBe(2);
})->with(['permissions', 'roles']);

it('refuses to change the target of a selected grant', function (string $direction) {
    [$parent, $related] = grantRelationModels($direction);
    $first = Project::create(['name' => 'First']);
    $second = Project::create(['name' => 'Second']);
    $relation = $parent->{$direction}();
    $relation->attach($related, ['condition' => 'other']);
    $relation->attach($related, ['target_type' => $first->getMorphClass(), 'target_id' => $first->getKey(), 'condition' => 'owns']);

    expect(fn () => $relation->wherePivot('target_id', $first->getKey())->updateExistingPivot($related, ['target_id' => $second->getKey()]))
        ->toThrow(InvalidArgumentException::class, 'Revoke');
    $grants = $parent->{$direction}()->get()->pluck('pivot')->keyBy('condition');
    expect((string) $grants['owns']->target_id)->toBe((string) $first->getKey())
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
            ->toThrow(InvalidArgumentException::class, 'Revoke')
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

    expect($actor->can('projects.update', $project))->toBeFalse();
    Role::withoutEvents(fn () => $relation->{$writer}([$related->getKey() => $attributes]));
    expect($actor->can('projects.update', $project))->toBeTrue();
})->with(['permissions', 'roles'])->with(['attach', 'sync', 'syncWithoutDetaching']);

it('invalidates cached decisions for a grant saved and deleted with pivot events muted', function () {
    $role = Role::findOrCreate('editor');
    $permission = Permission::findOrCreate('projects.update');
    $actor = User::create(['name' => 'Alice', 'email' => 'alice@example.test']);
    $actor->assignRole($role, global: true);
    $grant = $role->permissions()->newPivot(['role_id' => $role->getKey(), 'permission_id' => $permission->getKey()]);

    expect($actor->can('projects.update'))->toBeFalse();
    $grant->saveQuietly();
    expect($actor->can('projects.update'))->toBeTrue();
    $grant->deleteQuietly();
    expect($actor->can('projects.update'))->toBeFalse();
});

it('refuses every sync and toggle on a pivot-filtered relation before writing', function (string $direction) {
    [$parent, $related] = grantRelationModels($direction);
    $other = $related::findOrCreate('other');
    $target = Project::create(['name' => 'Project']);
    $relation = $parent->{$direction}();
    $relation->attach($related, ['target_type' => $target->getMorphClass(), 'target_id' => $target->getKey(), 'condition' => 'owns']);
    $relation->attach($related, ['condition' => 'other']);

    $filters = [
        $parent->{$direction}()->wherePivot('condition', 'owns'),
        $parent->{$direction}()->wherePivotNotNull('target_id'),
        $parent->{$direction}()->wherePivotIn('target_id', [$target->getKey()]),
        $parent->{$direction}()->wherePivotBetween('target_id', [$target->getKey(), $target->getKey()]),
        $parent->{$direction}()->withPivotValue('target_type', $target->getMorphClass()),
    ];
    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes) {
        if (preg_match('/^\s*(insert|delete|update)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });
    foreach ($filters as $filtered) {
        expect($filtered->sole()->pivot->condition)->toBe('owns');
        foreach (['sync', 'syncOrFail', 'syncWithoutDetaching', 'syncWithoutDetachingOrFail', 'toggle', 'toggleOrFail'] as $method) {
            expect(fn () => $filtered->{$method}([$related->getKey(), $other->getKey()]))
                ->toThrow(InvalidArgumentException::class, 'pivot filter');
        }
        foreach (['syncWithPivotValues', 'syncWithPivotValuesOrFail'] as $method) {
            expect(fn () => $filtered->{$method}([$other->getKey()], ['condition' => 'owns']))
                ->toThrow(InvalidArgumentException::class, 'pivot filter');
        }
    }

    expect($writes)->toBe([])
        ->and($relation->get()->pluck('pivot.condition')->sort()->values()->all())->toBe(['other', 'owns'])
        ->and($parent->{$direction}()->wherePivotBetween('target_id', [$target->getKey(), $target->getKey()])->detach($related))->toBe(1)
        ->and($relation->sole()->pivot->condition)->toBe('other');
})->with(['permissions', 'roles']);

it('refuses pivot keys that point an attachment outside the relationship', function (string $direction) {
    [$parent, $related] = grantRelationModels($direction);
    $relation = $parent->{$direction}();
    $relation->attach($related, ['condition' => 'owns']);
    $other = $related::findOrCreate('other');
    $otherParent = $parent::findOrCreate('other parent');
    foreach ([$relation->getRelatedPivotKeyName() => $other->getKey(), $relation->getForeignPivotKeyName() => $otherParent->getKey()] as $column => $key) {
        expect(fn () => $relation->attach($related, [$column => $key]))->toThrow(InvalidArgumentException::class, 'pivot keys')
            ->and(fn () => $parent->{$direction}()->withPivotValue($column, $key)->attach($related))->toThrow(InvalidArgumentException::class, 'pivot keys');
    }
    expect(DB::table('role_has_permissions')->count())->toBe(1)
        ->and($relation->sole()->pivot->condition)->toBe('owns');
})->with(['permissions', 'roles']);

it('keeps saved grant fields fixed through the pivot and both relationship writers', function (string $direction) {
    [$parent, $related] = grantRelationModels($direction);
    $new = $related::findOrCreate('new');
    $otherRole = Role::findOrCreate('other role');
    $otherPermission = Permission::findOrCreate('other permission');
    $first = Project::create(['name' => 'First']);
    $second = Project::create(['name' => 'Second']);
    $relation = $parent->{$direction}();
    $attributes = ['target_type' => $first->getMorphClass(), 'target_id' => $first->getKey(), 'condition' => 'owns'];
    $relation->attach($related, $attributes);
    $keep = $related::findOrCreate('keep');
    $relation->attach($keep);

    $table = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id');
    $original = $table->get()->all();
    foreach (['role_id' => $otherRole->getKey(), 'permission_id' => $otherPermission->getKey(), 'target_type' => 'other', 'target_id' => $second->getKey(), 'condition' => null] as $field => $value) {
        $pivot = $parent->{$direction}()->wherePivot('target_id', $first->getKey())->sole()->pivot;
        $pivot->{$field} = $value;
        expect(fn () => $pivot->saveQuietly())->toThrow(InvalidArgumentException::class, 'Revoke')
            ->and(fn () => $relation->updateExistingPivot($related, [$field => $value]))->toThrow(InvalidArgumentException::class, 'Revoke');
        if (in_array($field, ['role_id', 'permission_id', 'condition'], true)) {
            $records = [$new->getKey() => [], $related->getKey() => array_replace($attributes, [$field => $value])];
            expect(fn () => $relation->sync($records))->toThrow(InvalidArgumentException::class, 'Revoke');
        }
        expect($table->get()->all())->toEqual($original);
    }
})->with(['permissions', 'roles']);

it('allows custom pivot fields to change and checks the final attributes after observers run', function (string $direction) {
    Schema::table('role_has_permissions', fn (Blueprint $table) => $table->string('note')->nullable());
    [$parent, $related] = grantRelationModels($direction);
    $relation = $parent->{$direction}()->withPivot('note');
    $relation->attach($related, ['condition' => 'owns', 'note' => 'first']);

    expect($relation->updateExistingPivot($related, ['note' => 'second']))->toBe(1);
    expect($relation->sync([$related->getKey() => ['condition' => 'owns', 'note' => 'third']])['updated'])->toBe([$related->getKey()]);
    $grant = $relation->sole()->pivot;
    expect($grant->note)->toBe('third');
    GuardedRolePermission::updating(function (GuardedRolePermission $grant) {
        $grant->condition = null;
    });
    $grant->note = 'fourth';
    expect(fn () => $grant->save())->toThrow(InvalidArgumentException::class, 'Revoke')
        ->and($relation->sole()->pivot->note)->toBe('third')
        ->and($relation->sole()->pivot->condition)->toBe('owns');
})->with(['permissions', 'roles']);

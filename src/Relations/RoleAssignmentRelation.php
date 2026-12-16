<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Collection;
use KirchDev\Pbac\Models\Role;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\Support\RoleAssignmentLock;

/**
 * @internal
 *
 * @template TRelated of Role
 * @template TParent of Model
 * @template TAssignment of RoleAssignment
 *
 * @extends MorphToMany<TRelated, TParent, TAssignment, 'pivot'>
 */
class RoleAssignmentRelation extends MorphToMany
{
    use LocksPivotReads;

    /** @param array<string, mixed> $attributes */
    public function attach($ids, array $attributes = [], $touch = true): void
    {
        $this->writeAssignments(function () use ($ids, $attributes, $touch): void {
            parent::attach($ids, $attributes, $touch);
        });
    }

    public function detach($ids = null, $touch = true): int
    {
        return $this->writeAssignments(fn () => parent::detach($ids, $touch));
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync($ids, $detaching = true): array
    {
        return $this->writeAssignments(fn () => parent::sync($ids, $detaching));
    }

    /** @return array<string, mixed> */
    public function toggle($ids, $touch = true): array
    {
        return $this->writeAssignments(fn () => parent::toggle($ids, $touch));
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivot($id, array $attributes, $touch = true): int
    {
        return $this->writeAssignments(fn () => parent::updateExistingPivot($id, $attributes, $touch));
    }

    /** @param array<string, mixed> $attributes */
    protected function updateExistingPivotUsingCustomClass($id, array $attributes, $touch): int
    {
        $row = $this->newPivotStatementForId($id)->first();
        $pivot = $row === null ? null : $this->newExistingPivot((array) $row);
        $updated = $pivot !== null && $pivot->fill($attributes)->isDirty() && $pivot->save() && $pivot->wasChanged();

        if ($touch) {
            $this->touchIfTouching();
        }

        return (int) $updated;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @return TResult
     */
    private function writeAssignments(Closure $write): mixed
    {
        return $this->withLockedPivotReads($write, function (): void {
            $id = $this->parent->getRawOriginal($this->parent->getKeyName()) ?? $this->parent->getKey();
            if ($id !== null) {
                RoleAssignmentLock::acquire($this->parent, $id);
            }
        });
    }
}

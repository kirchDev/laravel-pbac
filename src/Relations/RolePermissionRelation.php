<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Models\RolePermission;

/**
 * @template TRelated of Model
 * @template TParent of Model
 * @template TGrant of RolePermission
 *
 * @extends BelongsToMany<TRelated, TParent, TGrant, 'pivot'>
 */
class RolePermissionRelation extends BelongsToMany
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function castAttributes($attributes): array
    {
        /** @var TGrant $grant */
        $grant = $this->newPivot();

        return $grant->fillGrantAttributes($attributes)->getAttributes();
    }

    /** @param array<string, mixed> $attributes */
    public function attach($ids, array $attributes = [], $touch = true): void
    {
        $this->parent->getConnection()->transaction(fn () => $this->attachGrants($ids, $attributes, $touch));
    }

    /** @param array<string, mixed> $attributes */
    private function attachGrants(mixed $ids, array $attributes, bool $touch): bool
    {
        $created = false;
        foreach ($this->formatAttachRecords($this->parseIds($ids), $attributes) as $record) {
            $grant = $this->newPivot($record);
            $grant->save();
            $created = $created || $grant->wasRecentlyCreated;
        }

        if ($created) {
            $this->grantChanged($touch);
        }

        return $created;
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync($ids, $detaching = true): array
    {
        return $this->parent->getConnection()->transaction(fn () => parent::sync($ids, $detaching));
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $records
     * @param  array<int, mixed>  $current
     * @return array{attached: list<mixed>, updated: list<mixed>}
     */
    protected function attachNew(array $records, array $current, $touch = true): array
    {
        $changes = ['attached' => [], 'updated' => []];
        foreach ($records as $id => $attributes) {
            // A related model can have separate grants for different targets.
            $requested = $this->castAttributes($attributes);
            $row = $this->newPivotStatementForId($id)->where($this->target($requested))->first();
            if ($row === null) {
                if ($this->attachGrants($id, $attributes, $touch)) {
                    $changes['attached'][] = $this->castKey($id);
                }
            } elseif ($this->updateGrant($row, $attributes + ['condition' => $requested['condition'] ?? null], $touch)) {
                $changes['updated'][] = $this->castKey($id);
            }
        }

        return $changes;
    }

    public function detach($ids = null, $touch = true): int
    {
        $deleted = parent::detach($ids, $touch);
        if ($deleted) {
            app(DecisionCache::class)->reset();
        }

        return $deleted;
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivot($id, array $attributes, $touch = true): int
    {
        $query = $this->newPivotStatementForId($id);
        $rows = (clone $query)->limit(2)->get();
        if ($rows->isEmpty()) {
            return 0;
        }
        $row = $rows[0];
        if ($rows->count() > 1) {
            $row = $query->where($this->target($this->castAttributes($attributes)))->first() ?? throw new InvalidArgumentException('Select the grant to update with wherePivot() on its target.');
        }

        return $this->updateGrant($row, $attributes, $touch);
    }

    /** @param array<string, mixed> $attributes */
    private function updateGrant(object $row, array $attributes, bool $touch): int
    {
        /** @var TGrant $grant */
        $grant = $this->newExistingPivot((array) $row);
        if (! $grant->fillGrantAttributes($attributes)->isDirty() || ! $grant->save() || ! $grant->wasChanged()) {
            return 0;
        }

        $this->grantChanged($touch);

        return 1;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function target(array $attributes): array
    {
        $key = config('pbac.column_names.target_morph_key', 'target_id');

        return ['target_type' => $attributes['target_type'] ?? null, $key => $attributes[$key] ?? null];
    }

    private function grantChanged(bool $touch): void
    {
        app(DecisionCache::class)->reset();
        if ($touch) {
            $this->touchIfTouching();
        }
    }
}

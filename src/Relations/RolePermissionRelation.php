<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use KirchDev\Pbac\Models\RolePermission;
use KirchDev\Pbac\Support\PbacConnection;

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
    protected function formatAttachRecord($key, $value, $attributes, $hasTimestamps): array
    {
        [$id, $attributes] = $this->extractAttachIdAndAttributes($key, $value, $attributes);
        /** @var TGrant $grant */
        $grant = $this->newPivot($this->baseAttachRecord($id, $hasTimestamps));
        $record = $grant->fillGrantAttributes($attributes)->getAttributes();
        if ((string) $record[$this->foreignPivotKey] !== (string) $this->parent->getAttribute($this->parentKey)
            || (string) $record[$this->relatedPivotKey] !== (string) $id) {
            throw new InvalidArgumentException('Grant pivot keys must match the role and permission of the relationship.');
        }

        return $record;
    }

    /** @param array<string, mixed> $attributes */
    public function attach($ids, array $attributes = [], $touch = true): void
    {
        PbacConnection::assertModelArguments($ids);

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

        if ($created && $touch) {
            $this->touchIfTouching();
        }

        return $created;
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync($ids, $detaching = true): array
    {
        $this->assertUnfiltered();
        PbacConnection::assertModelArguments($ids);

        return $this->parent->getConnection()->transaction(fn () => parent::sync($ids, $detaching));
    }

    /** @return array<string, mixed> */
    public function toggle($ids, $touch = true): array
    {
        $this->assertUnfiltered();
        PbacConnection::assertModelArguments($ids);

        return $this->parent->getConnection()->transaction(fn () => parent::toggle($ids, $touch));
    }

    /** @return array<array-key, mixed> */
    protected function parseIds($value)
    {
        PbacConnection::assertModelArguments($value);

        return parent::parseIds($value);
    }

    protected function parseId($value)
    {
        PbacConnection::assertModelArguments($value);

        return parent::parseId($value);
    }

    /** @param array<array-key, mixed> $values */
    public function wherePivotBetween($column, array $values, $boolean = 'and', $not = false): static
    {
        $column = $this->qualifyPivotColumn($column);
        // Early Laravel 13 versions apply range filters only to reads, leaving pivot writes unscoped.
        $this->pivotWheres[] = [static fn (Builder $query) => $query->whereBetween($column, $values, 'and', $not), null, null, $boolean];
        $this->query->whereBetween($column, $values, $boolean, $not);

        return $this;
    }

    private function assertUnfiltered(): void
    {
        if ($this->pivotWheres || $this->pivotWhereIns || $this->pivotWhereNulls) {
            throw new InvalidArgumentException('Remove the pivot filter before syncing or toggling permission grants.');
        }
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
            $row = $this->grantForTarget($id, $attributes);
            if ($row === null) {
                if ($this->attachGrants($id, $attributes, $touch)) {
                    $changes['attached'][] = $this->castKey($id);
                }
            } elseif ($this->updateGrant($row, $attributes + ['condition' => null], $touch)) {
                $changes['updated'][] = $this->castKey($id);
            }
        }

        return $changes;
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivot($id, array $attributes, $touch = true): int
    {
        $rows = $this->newPivotStatementForId($id)->limit(2)->get();
        if ($rows->isEmpty()) {
            return 0;
        }
        $row = $rows[0];
        if ($rows->count() > 1) {
            $row = $this->grantForTarget($id, $attributes) ?? throw new InvalidArgumentException('Select the grant to update with wherePivot() on its target.');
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

        if ($touch) {
            $this->touchIfTouching();
        }

        return 1;
    }

    /** @param array<string, mixed> $attributes */
    private function grantForTarget(mixed $id, array $attributes): ?object
    {
        $key = config('pbac.column_names.target_morph_key', 'target_id');
        /** @var TGrant $grant */
        $grant = $this->newPivot();
        $target = $grant->fillGrantAttributes($attributes)->getAttributes();

        return $this->newPivotStatementForId($id)->where([
            'target_type' => $target['target_type'] ?? null, $key => $target[$key] ?? null,
        ])->first();
    }
}

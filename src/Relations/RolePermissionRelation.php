<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use KirchDev\Pbac\Models\RolePermission;
use KirchDev\Pbac\Relations\Concerns\ValidatesMorphKeys;
use KirchDev\Pbac\Relations\Concerns\ValidatesPivotConnections;
use KirchDev\Pbac\Support\MorphKey;
use KirchDev\Pbac\Support\PbacConnection;
use RuntimeException;

/**
 * @template TRelated of Model
 * @template TParent of Model
 * @template TGrant of RolePermission
 *
 * @extends BelongsToMany<TRelated, TParent, TGrant, 'pivot'>
 */
class RolePermissionRelation extends BelongsToMany
{
    use LocksPivotReads;
    use RejectsOrPivotWrites;

    /** @use ValidatesMorphKeys<TRelated, TGrant> */
    use ValidatesMorphKeys;

    use ValidatesPivotConnections;

    /** @param list<TParent> $models */
    public function addEagerConstraints(array $models): void
    {
        PbacConnection::assertModelArguments($models);

        parent::addEagerConstraints($models);
    }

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
        $this->assertNoOrPivotFilters();
        $this->assertValidMorphFilter('target');
        $records = $this->formatAttachRecords($this->parseIds($ids), $attributes);

        $this->withLockedPivotReads(fn () => $this->saveGrants($records, $touch));
    }

    /** @param array<string, mixed> $attributes */
    private function attachGrants(mixed $ids, array $attributes, bool $touch): bool
    {
        return $this->saveGrants($this->formatAttachRecords($this->parseIds($ids), $attributes), $touch);
    }

    /** @param array<array-key, mixed> $records */
    private function saveGrants(array $records, bool $touch): bool
    {
        $created = false;
        foreach ($records as $record) {
            /** @var TGrant $grant */
            $grant = $this->newPivot($record);
            $this->saveGrant($grant);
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
        $this->validateRecords($ids);

        return $this->withLockedPivotReads(function () use ($ids, $detaching): array {
            $records = $this->formatRecordsList($this->parseIds($ids));
            if ($records === [] && ! $detaching) {
                return ['attached' => [], 'detached' => [], 'updated' => []];
            }

            /** @var Collection<int, TGrant> $pivots */
            $pivots = $this->getCurrentlyAttachedPivots();
            $grants = $pivots->groupBy($this->relatedPivotKey);
            $current = $grants->keys()->all();
            $detach = $detaching ? array_values(array_diff($current, array_keys($records))) : [];
            $writes = $this->syncWrites($records, $grants);

            if ($detach !== []) {
                $this->detach($detach, false);
            }

            $changes = $this->attachNew($writes, $current, false);
            $changes = ['attached' => $changes['attached'], 'detached' => $this->castKeys($detach), 'updated' => $changes['updated']];
            if ($changes['attached'] !== [] || $changes['detached'] !== [] || $changes['updated'] !== []) {
                $this->touchIfTouching();
            }

            return $changes;
        });
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $records
     * @param  Collection<array-key, Collection<int, TGrant>>  $grants
     * @return array<array-key, array<string, mixed>>
     */
    private function syncWrites(array $records, Collection $grants): array
    {
        $targetKey = config('pbac.column_names.target_morph_key', 'target_id');
        foreach ($records as $id => $attributes) {
            if (array_key_exists('target_type', $attributes)) {
                if (($attributes['target_type'] === null) !== (($attributes[$targetKey] ?? null) === null)) {
                    throw new InvalidArgumentException('Sync requires both target columns to be set for a targeted grant.');
                }

                continue;
            }
            if (array_key_exists($targetKey, $attributes)) {
                throw new InvalidArgumentException('Sync requires target_type when a target ID is supplied.');
            }

            $existing = $grants->get($id);
            if ($existing === null || $existing->contains(fn (RolePermission $grant): bool => $grant->getAttribute('target_type') === null
                && $grant->getAttribute($targetKey) === null)) {
                continue;
            }
            if ($attributes !== []) {
                throw new InvalidArgumentException('Specify the target of the grant to sync, or set target_type to null for an untargeted grant.');
            }

            unset($records[$id]);
        }

        return $records;
    }

    /** @return array<string, mixed> */
    public function toggle($ids, $touch = true): array
    {
        $this->validateRecords($ids);

        return $this->withLockedPivotReads(fn () => parent::toggle($ids, $touch));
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

    private function validateRecords(mixed $ids): void
    {
        $this->assertNoOrPivotFilters();
        $this->assertValidMorphFilter('target');
        $this->assertUnfiltered();
        foreach ($this->formatRecordsList($this->parseIds($ids)) as $attributes) {
            $this->assertTargetAttribute($attributes);
        }
    }

    protected function morphKeyColumn(): string
    {
        return config('pbac.column_names.target_morph_key', 'target_id');
    }

    protected function fitsMorphFilter(mixed $value): bool
    {
        return MorphKey::fitsTarget($value, $this->parent->getConnection());
    }

    /** @param array<string, mixed> $attributes */
    private function assertTargetAttribute(array $attributes): void
    {
        $key = $attributes[$this->morphKeyColumn()] ?? null;
        if ($key !== null) {
            MorphKey::assertTarget($key, $this->parent->getConnection());
        }
    }

    /** @param array<string, mixed> $attributes */
    protected function validateMorphWrite(array $attributes): void
    {
        $this->assertNoOrPivotFilters();
        $this->assertValidMorphFilter('target');
        $this->assertTargetAttribute($attributes);
    }

    public function detach($ids = null, $touch = true): int
    {
        $this->assertNoOrPivotFilters();
        $this->assertValidMorphFilter('target');
        PbacConnection::assertModelArguments($ids);

        return $this->withLockedPivotReads(fn () => parent::detach($ids, $touch));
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
        $this->validateMorphWrite($attributes);
        PbacConnection::assertModelArguments($id);

        return $this->withLockedPivotReads(fn () => $this->updateExistingGrant($id, $attributes, $touch));
    }

    /** @param array<string, mixed> $attributes */
    private function updateExistingGrant(mixed $id, array $attributes, bool $touch): int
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
        if (! $grant->fillGrantAttributes($attributes)->isDirty()) {
            return 0;
        }
        $this->saveGrant($grant);
        if (! $grant->wasChanged()) {
            return 0;
        }

        if ($touch) {
            $this->touchIfTouching();
        }

        return 1;
    }

    private function saveGrant(RolePermission $grant): void
    {
        if (! $grant->save()) {
            throw new RuntimeException('Permission grant save was cancelled.');
        }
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

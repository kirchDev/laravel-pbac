<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use KirchDev\Pbac\Models\RoleAssignment;
use RuntimeException;

/**
 * @template TRelated of Model
 * @template THolder of Model
 * @template TAssignment of RoleAssignment
 *
 * @extends MorphToMany<TRelated, THolder, TAssignment, 'pivot'>
 */
class RoleAssignmentRelation extends MorphToMany
{
    /** @param array<string, mixed> $attributes */
    public function attach($ids, array $attributes = [], $touch = true): void
    {
        $this->parent->getConnection()->transaction(fn () => parent::attach($ids, $attributes, $touch));
    }

    /** @param array<string, mixed> $attributes */
    protected function attachUsingCustomClass($ids, array $attributes): void
    {
        foreach ($this->formatAttachRecords($this->parseIds($ids), $attributes) as $record) {
            if (! $this->newPivot($record)->save()) {
                throw new RuntimeException('Role assignment save was cancelled.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function formatAttachRecord($key, $value, $attributes, $hasTimestamps): array
    {
        $id = is_array($value) ? $key : $value;
        $this->assertIdentity($id, $attributes, is_array($value) ? $value : []);
        $record = parent::formatAttachRecord($key, $value, $attributes, $hasTimestamps);
        $this->assertIdentity($id, $record);

        return $record;
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivot($id, array $attributes, $touch = true): int
    {
        $this->assertIdentity($this->parseId($id), $attributes);

        return parent::updateExistingPivot($id, $attributes, $touch);
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync($ids, $detaching = true): array
    {
        $records = $this->validatedRecords($ids);

        return $this->parent->getConnection()->transaction(fn () => parent::sync($records, $detaching));
    }

    /** @return array<string, mixed> */
    public function toggle($ids, $touch = true): array
    {
        $records = $this->validatedRecords($ids);

        return $this->parent->getConnection()->transaction(fn () => parent::toggle($records, $touch));
    }

    /** @return array<array-key, mixed> */
    private function validatedRecords(mixed $ids): array
    {
        $records = $this->parseIds($ids);
        // Laravel can detach rows before it attempts any attaches or updates.
        foreach ($records as $key => $value) {
            [$id, $attributes] = $this->extractAttachIdAndAttributes($key, $value, []);
            $this->assertIdentity($id, $attributes);
        }

        return $records;
    }

    /** @param array<string, mixed> ...$attributeSets */
    private function assertIdentity(mixed $id, array ...$attributeSets): void
    {
        $identity = [
            $this->relatedPivotKey => $id,
            $this->foreignPivotKey => $this->parent->getAttribute($this->parentKey),
            $this->morphType => $this->morphClass,
        ];
        foreach ($this->pivotValues as ['column' => $column, 'value' => $value]) {
            if (array_key_exists($column, $identity)) {
                $this->assertIdentityValue($identity[$column], $value);
            }
        }
        foreach ($attributeSets as $attributes) {
            foreach (array_intersect_key($attributes, $identity) as $column => $value) {
                $this->assertIdentityValue($identity[$column], $value);
            }
        }
    }

    private function assertIdentityValue(mixed $expected, mixed $value): void
    {
        if ((! is_int($expected) && ! is_string($expected))
            || (! is_int($value) && ! is_string($value))
            || (string) $value !== (string) $expected) {
            throw new InvalidArgumentException('The role assignment identity must match the role and holder of the relationship.');
        }
    }
}

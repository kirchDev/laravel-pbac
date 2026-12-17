<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\Relations\Concerns\ValidatesMorphKeys;
use KirchDev\Pbac\Relations\Concerns\ValidatesPivotConnections;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\MorphKey;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Support\RoleAssignmentLock;
use RuntimeException;

/**
 * @internal
 *
 * @template TRelated of Model
 * @template TParent of Model
 * @template TAssignment of RoleAssignment
 *
 * @extends MorphToMany<TRelated, TParent, TAssignment, 'pivot'>
 */
class RoleAssignmentRelation extends MorphToMany
{
    use LocksPivotReads {
        newPivotQuery as private newPivotQueryWithLock;
    }
    use RejectsOrPivotWrites;

    /** @use ValidatesMorphKeys<TRelated, TAssignment> */
    use ValidatesMorphKeys;

    use ValidatesPivotConnections;

    protected function addWhereConstraints()
    {
        if (! MorphKey::fitsHolder($this->parent->getAttribute($this->parentKey), $this->related->getConnection())) {
            $this->query->whereRaw('1 = 0');

            return $this;
        }

        return parent::addWhereConstraints();
    }

    /** @param list<TParent> $models */
    public function addEagerConstraints(array $models): void
    {
        $ids = [];
        foreach ($models as $model) {
            PbacConnection::assertMatches($model);
            $id = ModelIdentifier::persistedKey($model);
            if (MorphKey::fitsHolder($id, $this->related->getConnection())) {
                $ids[(string) $id] = $id;
            }
        }

        $this->whereInEager('whereIn', $this->getQualifiedForeignPivotKeyName(), array_values($ids));
        $this->query->where($this->getQualifiedMorphTypeName(), $this->morphClass);
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        if ($parentQuery->getQuery()->from === $query->getQuery()->from) {
            $query->from($this->related->getTable().' as '.$alias = $this->getRelationCountHash());
            $this->related->setTable($alias);
        }

        $grammar = $query->getQuery()->getGrammar();
        /** @var literal-string $parent */
        $parent = $grammar->wrap($this->getQualifiedParentKeyName());
        /** @var literal-string $pivot */
        $pivot = $grammar->wrap($this->getQualifiedForeignPivotKeyName());
        // SQL may coerce a host column and a pivot column to the same numeric value.
        $comparison = match ($this->related->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => "CAST($parent AS BINARY) = CAST($pivot AS BINARY)",
            'pgsql' => "CAST($parent AS TEXT) COLLATE \"C\" = CAST($pivot AS TEXT) COLLATE \"C\"",
            default => "CAST($parent AS TEXT) COLLATE BINARY = CAST($pivot AS TEXT) COLLATE BINARY",
        };

        $this->performJoin($query);

        return $query->select($columns)->whereRaw($comparison)
            ->where($this->getQualifiedMorphTypeName(), $this->morphClass);
    }

    public function newPivotQuery(): QueryBuilder
    {
        if (! MorphKey::fitsHolder($this->parent->getAttribute($this->parentKey), $this->related->getConnection())) {
            return $this->newPivotStatement()->whereRaw('1 = 0');
        }

        return $this->newPivotQueryWithLock();
    }

    /** @param array<string, mixed> $attributes */
    public function attach($ids, array $attributes = [], $touch = true): void
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();
        PbacConnection::assertModelArguments($ids);

        $this->writeAssignments(function () use ($ids, $attributes, $touch): void {
            parent::attach($ids, $attributes, $touch);
        });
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

    public function detach($ids = null, $touch = true): int
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();
        PbacConnection::assertModelArguments($ids);

        return $this->writeAssignments(fn () => parent::detach($ids, $touch));
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync($ids, $detaching = true): array
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();
        $this->formatAttachRecords($this->parseIds($ids), []);

        return $this->writeAssignments(fn () => parent::sync($ids, $detaching));
    }

    /** @return array<string, mixed> */
    public function toggle($ids, $touch = true): array
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();
        $this->formatAttachRecords($this->parseIds($ids), []);

        return $this->writeAssignments(fn () => parent::toggle($ids, $touch));
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivot($id, array $attributes, $touch = true): int
    {
        $this->validateMorphWrite($attributes);
        $this->assertIdentity($this->parseId($id), $attributes);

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
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function formatAttachRecord($key, $value, $attributes, $hasTimestamps)
    {
        $id = is_array($value) ? $key : $value;
        $this->assertIdentity($id, $attributes, is_array($value) ? $value : []);
        $record = parent::formatAttachRecord($key, $value, $attributes, $hasTimestamps);
        MorphKey::assertHolder($record[$this->foreignPivotKey], $this->related->getConnection());
        $this->assertIdentity($id, $record);

        return $record;
    }

    protected function morphKeyColumn(): string
    {
        return $this->foreignPivotKey;
    }

    protected function fitsMorphFilter(mixed $value): bool
    {
        return MorphKey::fitsHolder($value, $this->related->getConnection());
    }

    /** @param array<string, mixed> $attributes */
    protected function validateMorphWrite(array $attributes): void
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();
        if (array_key_exists($this->foreignPivotKey, $attributes)) {
            MorphKey::assertHolder($attributes[$this->foreignPivotKey], $this->related->getConnection());
        }
    }

    private function assertHolder(): void
    {
        $this->assertValidMorphFilter('holder');
        MorphKey::assertHolder($this->parent->getAttribute($this->parentKey), $this->related->getConnection());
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
}

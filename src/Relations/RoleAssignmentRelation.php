<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Collection;
use KirchDev\Pbac\Models\RoleAssignment;
use KirchDev\Pbac\Relations\Concerns\ValidatesMorphKeys;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\MorphKey;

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
    use RejectsOrPivotWrites;

    /** @use ValidatesMorphKeys<TRelated, TAssignment> */
    use ValidatesMorphKeys;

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

    public function newPivotQuery()
    {
        if (! MorphKey::fitsHolder($this->parent->getAttribute($this->parentKey), $this->related->getConnection())) {
            return $this->newPivotStatement()->whereRaw('1 = 0');
        }

        return parent::newPivotQuery();
    }

    /** @param array<string, mixed> $attributes */
    public function attach($ids, array $attributes = [], $touch = true): void
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();

        parent::attach($ids, $attributes, $touch);
    }

    public function detach($ids = null, $touch = true)
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();

        return parent::detach($ids, $touch);
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync($ids, $detaching = true)
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();
        $this->formatAttachRecords($this->parseIds($ids), []);

        return parent::sync($ids, $detaching);
    }

    /** @return array<string, mixed> */
    public function toggle($ids, $touch = true)
    {
        $this->assertNoOrPivotFilters();
        $this->assertHolder();
        $this->formatAttachRecords($this->parseIds($ids), []);

        return parent::toggle($ids, $touch);
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivot($id, array $attributes, $touch = true)
    {
        $this->validateMorphWrite($attributes);

        return parent::updateExistingPivot($id, $attributes, $touch);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function formatAttachRecord($key, $value, $attributes, $hasTimestamps)
    {
        $record = parent::formatAttachRecord($key, $value, $attributes, $hasTimestamps);
        MorphKey::assertHolder($record[$this->foreignPivotKey], $this->related->getConnection());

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
}

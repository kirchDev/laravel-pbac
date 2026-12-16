<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** @internal */
trait RejectsOrPivotWrites
{
    /** @param array<array-key, mixed> $values */
    public function wherePivotBetween($column, array $values, $boolean = 'and', $not = false): static
    {
        $column = $this->qualifyPivotColumn($column);
        // Early Laravel 13 versions apply range filters only to reads.
        $this->pivotWheres[] = [static fn (Builder $query) => $query->whereBetween($column, $values, 'and', $not), null, null, $boolean];
        $this->query->whereBetween($column, $values, $boolean, $not);

        return $this;
    }

    /** @param array<string, mixed> $attributes */
    public function attach($ids, array $attributes = [], $touch = true)
    {
        $this->assertNoOrPivotFilters();
        parent::attach($ids, $attributes, $touch);
    }

    public function detach($ids = null, $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::detach($ids, $touch);
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivot($id, array $attributes, $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::updateExistingPivot($id, $attributes, $touch);
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function sync($ids, $detaching = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::sync($ids, $detaching);
    }

    /** @return array<string, mixed> */
    public function toggle($ids, $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::toggle($ids, $touch);
    }

    public function touchIfTouching()
    {
        $this->assertNoOrPivotFilters();
        parent::touchIfTouching();
    }

    public function touch()
    {
        $this->assertNoOrPivotFilters();
        parent::touch();
    }

    public function save(Model $model, array $pivotAttributes = [], $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::save($model, $pivotAttributes, $touch);
    }

    public function create(array $attributes = [], array $joining = [], $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::create($attributes, $joining, $touch);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $joining
     */
    public function forceCreate(array $attributes = [], array $joining = [], $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::forceCreate($attributes, $joining, $touch);
    }

    public function firstOrCreate(array $attributes = [], Closure|array $values = [], array $joining = [], $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::firstOrCreate($attributes, $values, $joining, $touch);
    }

    public function createOrFirst(array $attributes = [], Closure|array $values = [], array $joining = [], $touch = true)
    {
        $this->assertNoOrPivotFilters();

        return parent::createOrFirst($attributes, $values, $joining, $touch);
    }

    private function assertNoOrPivotFilters(): void
    {
        // Laravel stores each filter family's positional arguments separately.
        foreach ([3 => $this->pivotWheres, 2 => $this->pivotWhereIns, 1 => $this->pivotWhereNulls] as $booleanIndex => $filters) {
            foreach ($filters as $arguments) {
                if (preg_match('/^\s*or(?:\s|$)/i', $arguments[$booleanIndex] ?? 'and') === 1) {
                    throw new InvalidArgumentException('Remove top-level OR pivot filters before writing through this relationship.');
                }
            }
        }
    }
}

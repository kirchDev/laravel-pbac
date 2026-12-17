<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations\Concerns;

use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use KirchDev\Pbac\Support\PbacConnection;

/**
 * @internal
 *
 * @template TRelated of Model
 * @template TPivot of Model
 */
trait ValidatesMorphKeys
{
    private bool $invalidMorphFilter = false;

    abstract protected function morphKeyColumn(): string;

    abstract protected function fitsMorphFilter(mixed $value): bool;

    /** @param array<string, mixed> $attributes */
    abstract protected function validateMorphWrite(array $attributes): void;

    public function wherePivot($column, $operator = null, $value = null, $boolean = 'and'): static
    {
        if (! $this->isMorphKeyColumn($column)) {
            return parent::wherePivot(...func_get_args());
        }

        $query = $this->query->getQuery();
        $operators = [...$query->operators, ...$query->getGrammar()->getOperators()];
        $key = $value ?? (is_string($operator) && ! in_array(strtolower($operator), $operators, true) ? $operator : null);
        if (! $this->acceptMorphFilter($key)) {
            $this->addEmptyMorphFilter($boolean);

            return $this;
        }

        return parent::wherePivot(...func_get_args());
    }

    public function wherePivotIn($column, $values, $boolean = 'and', $not = false): static
    {
        if ($this->isMorphKeyColumn($column) && (is_array($values) || $values instanceof Arrayable)) {
            $values = collect($values)->filter($this->acceptMorphFilter(...))->values()->all();
        }

        return parent::wherePivotIn($column, $values, $boolean, $not);
    }

    /** @param array<array-key, mixed> $values */
    public function wherePivotBetween($column, array $values, $boolean = 'and', $not = false): static
    {
        if ($this->isMorphKeyColumn($column) && collect($values)->reject($this->acceptMorphFilter(...))->isNotEmpty()) {
            $this->addEmptyMorphFilter($boolean);

            return $this;
        }
        $column = $this->qualifyPivotColumn($column);
        // Early Laravel 13 versions apply range filters only to reads, leaving pivot writes unscoped.
        $this->pivotWheres[] = [static fn (Builder $query) => $query->whereBetween($column, $values, 'and', $not), null, null, $boolean];
        $this->query->whereBetween($column, $values, $boolean, $not);

        return $this;
    }

    private function isMorphKeyColumn(mixed $column): bool
    {
        $key = $this->morphKeyColumn();

        return $column === $key || $column === $this->qualifyPivotColumn($key);
    }

    private function acceptMorphFilter(mixed $key): bool
    {
        if ($key === null || $this->fitsMorphFilter($key)) {
            return true;
        }
        $this->invalidMorphFilter = true;

        return false;
    }

    private function addEmptyMorphFilter(string $boolean): void
    {
        $this->pivotWheres[] = [static fn (Builder $query) => $query->whereRaw('1 = 0'), null, null, $boolean];
        $this->query->whereRaw('1 = 0', [], $boolean);
    }

    protected function assertValidMorphFilter(string $kind): void
    {
        if ($this->invalidMorphFilter) {
            throw new InvalidArgumentException("PBAC {$kind} key cannot be stored exactly with its configured morph key type.");
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $values
     * @param  array<string, mixed>  $joining
     * @return TRelated&object{pivot: TPivot}
     */
    public function firstOrCreate(array $attributes = [], Closure|array $values = [], array $joining = [], $touch = true)
    {
        $this->validateMorphWrite($joining);

        return parent::firstOrCreate($attributes, $values, $joining, $touch);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $joining
     * @return TRelated&object{pivot: TPivot}
     */
    public function create(array $attributes = [], array $joining = [], $touch = true)
    {
        $this->validateMorphWrite($joining);

        return parent::create($attributes, $joining, $touch);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $joining
     * @return TRelated&object{pivot: TPivot}
     */
    public function forceCreate(array $attributes = [], array $joining = [], $touch = true)
    {
        $this->validateMorphWrite($joining);

        return parent::forceCreate($attributes, $joining, $touch);
    }

    /**
     * @param  iterable<array-key, array<string, mixed>>  $records
     * @param  array<array-key, array<string, mixed>>  $joinings
     * @return array<int, TRelated&object{pivot: TPivot}>
     */
    public function createMany(iterable $records, array $joinings = [])
    {
        $this->validateMorphWrite([]);
        foreach ($joinings as $joining) {
            $this->validateMorphWrite($joining);
        }

        return parent::createMany($records, $joinings);
    }

    /**
     * @param  TRelated  $model
     * @param  array<string, mixed>  $pivotAttributes
     * @return TRelated&object{pivot: TPivot}
     */
    public function save(Model $model, array $pivotAttributes = [], $touch = true)
    {
        $this->validateMorphWrite($pivotAttributes);

        return parent::save($model, $pivotAttributes, $touch);
    }

    /**
     * @template TModels of Collection<array-key, TRelated>|array<array-key, TRelated>
     *
     * @param  TModels  $models
     * @param  array<array-key, array<string, mixed>>  $pivotAttributes
     * @return TModels
     */
    public function saveMany($models, array $pivotAttributes = [])
    {
        PbacConnection::assertModelArguments($models);
        $this->validateMorphWrite([]);
        foreach ($pivotAttributes as $attributes) {
            $this->validateMorphWrite($attributes);
        }

        return parent::saveMany($models, $pivotAttributes);
    }
}

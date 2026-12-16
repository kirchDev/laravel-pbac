<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Closure;
use InvalidArgumentException;

/** @internal */
trait RejectsOrPivotWrites
{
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

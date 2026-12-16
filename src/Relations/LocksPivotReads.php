<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations;

use Closure;
use Illuminate\Database\Query\Builder;

/** @internal */
trait LocksPivotReads
{
    private bool $writingPivots = false;

    public function newPivotQuery(): Builder
    {
        $query = parent::newPivotQuery();

        return $this->writingPivots ? $query->lockForUpdate() : $query;
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $write
     * @param  (Closure(): void)|null  $lockParent
     * @return TResult
     */
    private function withLockedPivotReads(Closure $write, ?Closure $lockParent = null): mixed
    {
        $wasWriting = $this->writingPivots;
        $this->writingPivots = true;

        try {
            return $this->parent->getConnection()->transaction(function () use ($write, $lockParent, $wasWriting) {
                if (! $wasWriting && $lockParent !== null) {
                    $lockParent();
                }

                return $write();
            });
        } finally {
            $this->writingPivots = $wasWriting;
        }
    }
}

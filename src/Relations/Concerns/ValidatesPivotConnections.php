<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Relations\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use KirchDev\Pbac\Support\PbacConnection;

/** @internal */
trait ValidatesPivotConnections
{
    /** @param array<string, mixed> $attributes */
    public function attachOrFail($ids, array $attributes = [], $touch = true): void
    {
        $this->assertPivotConnections($ids);

        parent::attachOrFail($ids, $attributes, $touch);
    }

    public function detachOrFail($ids = null, $touch = true): int
    {
        $this->assertPivotConnections($ids);

        return parent::detachOrFail($ids, $touch);
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>  $ids
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function syncOrFail($ids, $detaching = true): array
    {
        $this->assertPivotConnections($ids);

        return parent::syncOrFail($ids, $detaching);
    }

    /**
     * @param  Collection<array-key, mixed>|Model|array<array-key, mixed>|int|string  $ids
     * @param  array<string, mixed>  $values
     * @return array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}
     */
    public function syncWithPivotValuesOrFail($ids, array $values, bool $detaching = true): array
    {
        $this->assertPivotConnections($ids);

        return parent::syncWithPivotValuesOrFail($ids, $values, $detaching);
    }

    /** @return array<string, mixed> */
    public function toggleOrFail($ids, $touch = true): array
    {
        $this->assertPivotConnections($ids);

        return parent::toggleOrFail($ids, $touch);
    }

    /** @param array<string, mixed> $attributes */
    public function updateExistingPivotOrFail($id, array $attributes, $touch = true): int
    {
        $this->assertPivotConnections($id);

        return parent::updateExistingPivotOrFail($id, $attributes, $touch);
    }

    private function assertPivotConnections(mixed $models): void
    {
        PbacConnection::assertMatches($this->parent);
        PbacConnection::assertMatches($this->related);
        PbacConnection::assertModelArguments($models);
    }
}

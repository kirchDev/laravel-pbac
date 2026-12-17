<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use KirchDev\Pbac\Support\PbacConnection;

/** @internal */
trait UsesPbacConnection
{
    public function getConnectionName()
    {
        return parent::getConnectionName() ?? config('pbac.connection');
    }

    public function getConnection()
    {
        $connection = parent::getConnection();

        PbacConnection::assertConnection($this, $connection);

        return $connection;
    }

    /** @param Builder<static> $query */
    protected function performInsert(Builder $query): bool
    {
        return $this->insertWithBoundConnection($query, fn (): bool => parent::performInsert($query));
    }

    /**
     * @param  Builder<static>  $query
     * @param  array<string>|string|null  $uniqueBy
     */
    protected function performInsertOrIgnore(Builder $query, array|string|null $uniqueBy): bool
    {
        return $this->insertWithBoundConnection($query, fn (): bool => parent::performInsertOrIgnore($query, $uniqueBy));
    }

    /**
     * Bind before Eloquent fires the created event. The manager's key can differ from the connection's internal name.
     *
     * @param  Builder<static>  $query
     * @param  callable(): bool  $insert
     */
    private function insertWithBoundConnection(Builder $query, callable $insert): bool
    {
        if (parent::getConnectionName() !== null) {
            return $insert();
        }

        $name = array_search($query->getConnection(), DB::getConnections(), true);
        if ($name === false) {
            throw new InvalidArgumentException('PBAC requires a registered database connection for inserts.');
        }

        $this->setConnection($name);

        try {
            return $insert();
        } finally {
            if (! $this->exists) {
                $this->setConnection(null);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use Illuminate\Support\Facades\DB;

final class DatabaseTransactions
{
    /**
     * Request caches must not retain a transaction's snapshot. Laravel can roll
     * back a nested deadlock or retry a failed commit without a rollback event.
     */
    public static function active(): bool
    {
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() > 0) {
                return true;
            }
        }

        return false;
    }
}

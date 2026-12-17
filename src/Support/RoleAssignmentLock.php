<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use Illuminate\Database\Eloquent\Model;

/** @internal */
final class RoleAssignmentLock
{
    public static function acquire(Model $holder, mixed $id): void
    {
        // Updating a PBAC-owned row versions the whole set, even when it was empty in an older snapshot.
        $holder->getConnection()->table(config('pbac.table_names.assignment_locks', 'pbac_assignment_locks'))->upsert(
            ['holder' => self::key($holder->getMorphClass(), $id)], ['holder'], ['holder']
        );
        $holder->newModelQuery()->whereKey($id)->lockForUpdate()->firstOrFail([$holder->getKeyName()]);
    }

    public static function key(string $type, mixed $id): string
    {
        return hash('sha256', $type."\0".(string) $id);
    }
}

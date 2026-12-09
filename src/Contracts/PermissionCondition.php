<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Contracts;

use Illuminate\Database\Eloquent\Model;

interface PermissionCondition
{
    /** @param list<Model> $contexts */
    public function allows(Model $user, Model $permission, array $contexts, Model $record): bool;
}

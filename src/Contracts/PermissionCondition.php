<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Contracts;

use Illuminate\Database\Eloquent\Model;

interface PermissionCondition
{
    public function allows(Model $user, Model $permission, ?Model $context, Model $record): bool;
}

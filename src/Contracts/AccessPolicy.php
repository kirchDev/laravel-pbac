<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Contracts;

use Illuminate\Database\Eloquent\Model;

interface AccessPolicy
{
    /** @param array<int|string, mixed> $arguments */
    public function decide(mixed $user, string $permission, ?Model $context, ?Model $record, array $arguments): ?bool;
}

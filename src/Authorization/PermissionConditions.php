<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use InvalidArgumentException;
use KirchDev\Pbac\Contracts\PermissionCondition;

final class PermissionConditions
{
    /** @return class-string<PermissionCondition>|null */
    public static function registeredClass(string $name): ?string
    {
        $class = config('pbac.conditions', [])[$name] ?? null;

        return $name !== '' && is_string($class) && is_subclass_of($class, PermissionCondition::class) ? $class : null;
    }

    public static function assertRegistered(?string $name): void
    {
        if ($name !== null && self::registeredClass($name) === null) {
            throw new InvalidArgumentException("Unregistered permission condition [{$name}].");
        }
    }
}

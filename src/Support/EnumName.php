<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use UnitEnum;

use function Illuminate\Support\enum_value;

/** @internal */
final class EnumName
{
    /** Read a name the way Laravel's Gate reads an ability: a backed enum's value, else the case name. */
    public static function from(UnitEnum|string $name): string
    {
        return (string) enum_value($name);
    }
}

<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** @internal */
final class MorphKey
{
    public static function fitsHolder(mixed $id, Connection $connection): bool
    {
        return self::fits($id, config('pbac.keys.model_morph_key_type', 'id'), $connection);
    }

    public static function fitsTarget(mixed $id, Connection $connection): bool
    {
        return self::fits($id, config('pbac.keys.target_morph_key_type', 'id'), $connection);
    }

    public static function assertHolder(mixed $id, Connection $connection): void
    {
        if (! self::fitsHolder($id, $connection)) {
            throw new InvalidArgumentException('PBAC holder key cannot be stored exactly with the configured model morph key type.');
        }
    }

    public static function assertTarget(mixed $id, Connection $connection): void
    {
        if (! self::fitsTarget($id, $connection)) {
            throw new InvalidArgumentException('PBAC target key cannot be stored exactly with the configured target morph key type.');
        }
    }

    private static function fits(mixed $id, string $type, Connection $connection): bool
    {
        $driver = $connection->getDriverName();

        return match ($type) {
            'uuid' => is_string($id) && Str::isUuid($id)
                && ($id === strtolower($id) || ! self::hasNativeUuid($connection)),
            'ulid' => is_string($id) && Str::isUlid($id),
            default => self::fitsInteger($id, in_array($driver, ['mysql', 'mariadb'], true)
                ? '18446744073709551615' : '9223372036854775807'),
        };
    }

    private static function hasNativeUuid(Connection $connection): bool
    {
        return match ($connection->getDriverName()) {
            'pgsql' => true,
            'mariadb' => version_compare($connection->getServerVersion(), '10.7.0', '>='),
            default => false,
        };
    }

    private static function fitsInteger(mixed $id, string $max): bool
    {
        if (is_int($id)) {
            return $id >= 0;
        }
        if (! is_string($id) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $id) !== 1) {
            return false;
        }

        return strlen($id) < strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) <= 0);
    }
}

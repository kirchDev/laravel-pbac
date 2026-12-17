<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\HasPbacContext;

final class Target
{
    public static function identifier(?Model $model): ?ModelIdentifier
    {
        return $model !== null && $model->exists ? ModelIdentifier::fromModel($model) : null;
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public static function fromArguments(array $arguments): ?ModelIdentifier
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof Model) {
                return ModelIdentifier::fromModel($argument);
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public static function modelFromArguments(array $arguments): ?Model
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof Model) {
                return $argument;
            }
        }

        return null;
    }

    /** @return array<string, ModelIdentifier>|null */
    public static function contextIdentifiers(?Model $record): ?array
    {
        $contexts = self::contexts($record);

        return $contexts === null ? null : ModelIdentifier::index($contexts);
    }

    /** @return list<Model>|null */
    public static function contexts(?Model $record): ?array
    {
        if (! $record instanceof HasPbacContext) {
            return null;
        }

        $contexts = $record->pbacContext();

        return is_array($contexts)
            ? array_values(array_filter($contexts, static fn (mixed $context): bool => $context !== null))
            : ($contexts === null ? [] : [$contexts]);
    }
}

<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** @internal */
final class PbacConnection
{
    public static function get(): Connection
    {
        return DB::connection(config('pbac.connection'));
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @return TModel
     */
    public static function bindImplicit(Model $model): Model
    {
        return $model->setConnection($model->getConnectionName() ?? config('pbac.connection'));
    }

    public static function matches(Model $model): bool
    {
        try {
            return $model->getConnection()->getName() === self::get()->getName();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public static function assertMatches(Model $model): void
    {
        if (! self::matches($model)) {
            self::reject($model);
        }
    }

    public static function assertName(Model $model, ?string $name): void
    {
        if ($name !== self::get()->getName()) {
            self::reject($model);
        }
    }

    /** @param iterable<Model> $models */
    public static function matchesAll(iterable $models): bool
    {
        foreach ($models as $model) {
            if (! self::matches($model)) {
                return false;
            }
        }

        return true;
    }

    public static function assertModelArguments(mixed $value): void
    {
        if ($value instanceof Model) {
            self::assertMatches($value);
        } elseif (is_array($value) || $value instanceof Collection) {
            foreach ($value as $element) {
                self::assertModelArguments($element);
            }
        }
    }

    public static function storageMatches(): bool
    {
        return self::matchesAll(self::storageModels());
    }

    public static function assertStorageMatches(): void
    {
        self::assertModelArguments(self::storageModels());
    }

    /** @return list<Model> */
    private static function storageModels(): array
    {
        return array_map(static function (string $key): Model {
            /** @var class-string<Model> $class */
            $class = config('pbac.models.'.$key);

            return new $class;
        }, ['role', 'permission', 'role_assignment', 'role_permission']);
    }

    private static function reject(Model $model): never
    {
        throw new InvalidArgumentException('PBAC requires '.get_class($model).' to use the PBAC connection.');
    }
}

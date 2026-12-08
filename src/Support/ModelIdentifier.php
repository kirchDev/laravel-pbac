<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Support;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class ModelIdentifier
{
    private function __construct(
        public string $type,
        public int|string $id,
    ) {}

    public static function persistedKey(Model $model): mixed
    {
        return self::relationParent($model)->getKey();
    }

    /**
     * Eloquent pivot relations take the parent key from its current attributes.
     *
     * @template TModel of Model
     *
     * @param  TModel  $model
     * @return TModel
     */
    public static function relationParent(Model $model): Model
    {
        $key = $model->getKeyName();
        $original = $model->getRawOriginal($key);
        if ($original !== null && $original !== ($model->getAttributes()[$key] ?? null)) {
            $model = clone $model;
            $model->setRawAttributes(array_replace($model->getAttributes(), [$key => $original]));
        }

        return $model;
    }

    public static function fromModel(Model $model): self
    {
        $key = self::persistedKey($model);

        if (! is_int($key) && ! is_string($key)) {
            throw new InvalidArgumentException('Target models must be persisted before they can be used for PBAC authorization.');
        }

        return new self($model->getMorphClass(), $key);
    }
}

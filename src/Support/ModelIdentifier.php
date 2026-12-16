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

    /** @internal */
    public static function fromKey(string $type, int|string $id): self
    {
        return new self($type, $id);
    }

    public static function fromModel(Model $model): self
    {
        $key = self::persistedKey($model);

        if (! is_int($key) && ! is_string($key)) {
            throw new InvalidArgumentException('Target models must be persisted before they can be used for PBAC authorization.');
        }

        return new self($model->getMorphClass(), $key);
    }

    public function key(): string
    {
        return self::keyFor($this->type, $this->id);
    }

    public static function keyFor(string $type, int|string $id): string
    {
        return json_encode([$type, (string) $id], JSON_THROW_ON_ERROR);
    }

    public static function fromContext(Model $context): self
    {
        if (! $context->exists) {
            throw new InvalidArgumentException('Expected a persisted PBAC context model.');
        }

        return self::fromModel($context);
    }

    /**
     * @param  list<Model>  $models
     * @return array<string, self>
     */
    public static function index(array $models): array
    {
        $identifiers = [];
        foreach ($models as $model) {
            $identifier = self::fromContext($model);
            $identifiers[$identifier->key()] = $identifier;
        }

        return $identifiers;
    }
}

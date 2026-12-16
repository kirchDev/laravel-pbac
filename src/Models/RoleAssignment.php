<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Support\MorphKey;

class RoleAssignment extends MorphPivot
{
    protected static function booted(): void
    {
        $invalidate = static function (): void {
            app(DecisionCache::class)->reset();
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    protected function getDeleteQuery()
    {
        return parent::getDeleteQuery()->where('only_for_role_id', $this->getRawOriginal('only_for_role_id'));
    }

    public function save(array $options = []): bool
    {
        $key = config('pbac.column_names.model_morph_key', 'model_id');
        MorphKey::assertHolder($this->getAttributes()[$key] ?? null, $this->getConnection());
        if ($this->exists) {
            MorphKey::assertHolder($this->getRawOriginal($key), $this->getConnection());
        }

        return parent::save($options);
    }

    public function delete(): int
    {
        $key = config('pbac.column_names.model_morph_key', 'model_id');
        MorphKey::assertHolder($this->getRawOriginal($key, $this->getAttribute($key)), $this->getConnection());

        return parent::delete();
    }

    protected function setKeysForSelectQuery($query)
    {
        parent::setKeysForSelectQuery($query);

        return $query->where('only_for_role_id', $this->getRawOriginal('only_for_role_id'));
    }

    public function getTable(): string
    {
        return config('pbac.table_names.model_has_roles', 'model_has_roles');
    }
}

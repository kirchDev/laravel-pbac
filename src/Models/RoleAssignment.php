<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Support\MorphKey;

class RoleAssignment extends MorphPivot
{
    use UsesPbacConnection;

    protected function fireModelEvent($event, $halt = true)
    {
        if ($event === 'saved' || $event === 'deleted') {
            app(DecisionCache::class)->reset();
        }

        return parent::fireModelEvent($event, $halt);
    }

    protected function getDirtyForUpdate(): array
    {
        $dirty = parent::getDirtyForUpdate();
        $identity = [
            config('pbac.column_names.role_pivot_key') ?: 'role_id',
            config('pbac.column_names.model_morph_key', 'model_id'),
            'model_type',
        ];
        if (Arr::only($dirty, $identity) !== []) {
            throw new InvalidArgumentException('A saved role assignment identity cannot be changed.');
        }

        return $dirty;
    }

    protected function getDeleteQuery()
    {
        return parent::getDeleteQuery()->where('only_for_role_id', $this->getRawOriginal('only_for_role_id'));
    }

    public function save(array $options = []): bool
    {
        $key = config('pbac.column_names.model_morph_key', 'model_id');
        $holderId = $this->exists ? $this->getRawOriginal($key) : ($this->getAttributes()[$key] ?? null);
        MorphKey::assertHolder($holderId, $this->getConnection());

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

<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;

class RoleAssignment extends MorphPivot
{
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

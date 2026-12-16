<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Relations\MorphPivot;
use KirchDev\Pbac\Authorization\DecisionCache;

class RoleAssignment extends MorphPivot
{
    use UsesPbacConnection;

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

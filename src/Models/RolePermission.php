<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PermissionConditions;

class RolePermission extends Pivot
{
    protected static function booted(): void
    {
        $invalidate = static function (): void {
            app(DecisionCache::class)->reset();
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public function save(array $options = []): bool
    {
        $condition = $this->getAttribute('condition');
        PermissionConditions::assertRegistered($condition);
        if ($this->exists) {
            if ($this->isDirty('condition')) {
                throw new InvalidArgumentException('Revoke the existing grant before changing its condition.');
            }

            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($condition, $options): bool {
            $roleKey = config('pbac.column_names.role_pivot_key') ?: 'role_id';
            $permissionKey = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
            $targetKey = config('pbac.column_names.target_morph_key', 'target_id');
            $roleId = $this->getAttribute($roleKey);

            // Nullable target keys cannot serialize concurrent inserts of a broad grant.
            $this->getConnection()->table(config('pbac.table_names.roles', 'roles'))->where('id', $roleId)->lockForUpdate()->first(['id']);
            $grants = $this->newQuery()->where([
                $roleKey => $roleId,
                $permissionKey => $this->getAttribute($permissionKey),
                'target_type' => $this->getAttribute('target_type'),
                $targetKey => $this->getAttribute($targetKey),
            ])->lockForUpdate()->pluck('condition');
            if ($grants->contains(static fn (?string $existing): bool => $existing !== $condition)) {
                throw new InvalidArgumentException('Revoke the existing grant before changing its condition.');
            }
            if ($grants->isNotEmpty()) {
                $this->exists = true;
                $this->syncOriginal();

                return true;
            }

            return parent::save($options);
        });
    }

    public function getTable(): string
    {
        return config('pbac.table_names.role_has_permissions', 'role_has_permissions');
    }
}

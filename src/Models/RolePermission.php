<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PermissionConditions;

class RolePermission extends Pivot
{
    /** @param array<string, mixed> $attributes */
    public function fillGrantAttributes(array $attributes): static
    {
        $restrictions = ['condition', 'target_type', config('pbac.column_names.target_morph_key', 'target_id')];

        return $this->fill(Arr::except($attributes, $restrictions))->forceFill(Arr::only($attributes, $restrictions));
    }

    protected function setKeysForSelectQuery($query)
    {
        parent::setKeysForSelectQuery($query);

        return $query->where($this->originalTarget());
    }

    protected function getDeleteQuery()
    {
        return parent::getDeleteQuery()->where($this->originalTarget());
    }

    /** @return array<string, mixed> */
    private function originalTarget(): array
    {
        $key = config('pbac.column_names.target_morph_key', 'target_id');

        return ['target_type' => $this->getRawOriginal('target_type'), $key => $this->getRawOriginal($key)];
    }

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
        $targetKey = config('pbac.column_names.target_morph_key', 'target_id');
        if ($this->exists && $this->isDirty('condition')) {
            throw new InvalidArgumentException('Revoke the existing grant before changing its condition.');
        }
        if ($this->exists && ! $this->isDirty(['target_type', $targetKey])) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($condition, $options, $targetKey): bool {
            $roleKey = config('pbac.column_names.role_pivot_key') ?: 'role_id';
            $permissionKey = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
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
                if ($this->exists) {
                    $this->discardChanges();
                } else {
                    $this->exists = true;
                    $this->syncOriginal();
                }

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

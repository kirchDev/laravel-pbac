<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PermissionConditions;
use KirchDev\Pbac\Support\MorphKey;

class RolePermission extends Pivot
{
    use UsesPbacConnection;

    /** @param array<string, mixed> $attributes */
    public function fillGrantAttributes(array $attributes): static
    {
        $fixed = $this->fixedColumns();
        $this->assertTargetKey($attributes[config('pbac.column_names.target_morph_key', 'target_id')] ?? null);

        return $this->fill(Arr::except($attributes, $fixed))->forceFill(Arr::only($attributes, $fixed));
    }

    /** @return list<string> */
    private function fixedColumns(): array
    {
        return [
            config('pbac.column_names.role_pivot_key') ?: 'role_id',
            config('pbac.column_names.permission_pivot_key') ?: 'permission_id',
            'target_type',
            config('pbac.column_names.target_morph_key', 'target_id'),
            'condition',
        ];
    }

    protected function getDirtyForUpdate(): array
    {
        $dirty = parent::getDirtyForUpdate();
        if (Arr::only($dirty, $this->fixedColumns()) !== []) {
            throw new InvalidArgumentException('Revoke the existing grant before changing its role, permission, target or condition.');
        }

        return $dirty;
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

    public function delete(): int
    {
        $this->assertTargetKey($this->getRawOriginal(config('pbac.column_names.target_morph_key', 'target_id')));
        $deleted = parent::delete();
        if ($deleted) {
            app(DecisionCache::class)->reset();
        }

        return $deleted;
    }

    public function save(array $options = []): bool
    {
        $key = config('pbac.column_names.target_morph_key', 'target_id');
        $this->assertTargetKey($this->getAttributes()[$key] ?? null);
        if ($this->exists) {
            $this->assertTargetKey($this->getRawOriginal($key));

            return parent::save($options);
        }

        $condition = $this->getAttribute('condition');
        PermissionConditions::assertRegistered($condition);

        return $this->getConnection()->transaction(function () use ($condition, $options): bool {
            $targetKey = config('pbac.column_names.target_morph_key', 'target_id');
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
                $this->exists = true;
                $this->syncOriginal();

                return true;
            }

            $saved = parent::save($options);
            if ($saved) {
                app(DecisionCache::class)->reset();
            }

            return $saved;
        });
    }

    private function assertTargetKey(mixed $id): void
    {
        if ($id !== null) {
            MorphKey::assertTarget($id, $this->getConnection());
        }
    }

    public function getTable(): string
    {
        return config('pbac.table_names.role_has_permissions', 'role_has_permissions');
    }
}

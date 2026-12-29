<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KirchDev\Pbac\Contracts\AccessPolicy;
use KirchDev\Pbac\Contracts\Resettable;
use KirchDev\Pbac\Support\DatabaseTransactions;
use KirchDev\Pbac\Support\EnumName;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Support\PermissionName;
use stdClass;
use UnitEnum;
use WeakMap;

final class PolicyStore implements Resettable
{
    /** @var WeakMap<ConnectionInterface, array<int|string, stdClass>> */
    private WeakMap $enabled;

    public function __construct(private readonly DecisionCache $cache)
    {
        $this->enabled = new WeakMap;
    }

    /** @internal */
    public static function policyPivotKey(): string
    {
        return strcasecmp((string) config('pbac.column_names.permission_pivot_key'), 'policy_id') === 0 ? 'policy_entry_id' : 'policy_id';
    }

    /** @return class-string<AccessPolicy> */
    public function registeredClass(string $name): string
    {
        $class = config('pbac.policies', [])[$name] ?? null;
        if ($name === '' || ! is_string($class) || ! is_subclass_of($class, AccessPolicy::class)) {
            throw new InvalidArgumentException("Unregistered access policy [{$name}].");
        }

        return $class;
    }

    /**
     * Create an entry, or replace its settings and permission links together.
     *
     * @param  list<UnitEnum|string>  $permissions
     */
    public function save(string $name, string $appliesTo, bool $allPermissions = false, array $permissions = [], ?Model $context = null, int|string|null $id = null): int|string
    {
        $this->registeredClass($name);
        if (! in_array($appliesTo, ['users', 'guests', 'all'], true)) {
            throw new InvalidArgumentException('Choose users, guests or all for the policy audience.');
        }

        PbacConnection::assertStorageMatches();
        $scope = $context === null ? null : ModelIdentifier::fromModel($context);
        $attributes = ['name' => $name, 'applies_to' => $appliesTo, 'all_permissions' => $allPermissions, 'context_type' => $scope?->type, 'context_id' => $scope?->id];

        $id = PbacConnection::get()->transaction(function () use ($id, $attributes, $permissions) {
            if ($id === null) {
                $id = match (config('pbac.keys.primary_key_type', 'id')) {
                    'uuid' => (string) Str::uuid7(),
                    'ulid' => (string) Str::ulid(),
                    default => null,
                };
                if ($id === null) {
                    $id = $this->query()->insertGetId($attributes);
                } else {
                    $this->query()->insert(['id' => $id] + $attributes);
                }
            } else {
                $this->validateId($id);
                $entry = $this->query()->where('id', $id);
                $entry->lockForUpdate()->firstOrFail();
                $entry->update($attributes);
            }

            $links = PbacConnection::get()->table(config('pbac.table_names.policy_has_permissions', 'policy_has_permissions'));
            $policyKey = self::policyPivotKey();
            $links->where($policyKey, $id)->delete();

            /** @var class-string<Model> $permission */
            $permission = config('pbac.models.permission');
            $key = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
            $rows = [];
            foreach ($permissions as $ability) {
                $permissionId = PermissionName::findOrFail($permission::query(), EnumName::from($ability))->getKey();
                $rows[$permissionId] = [$policyKey => $id, $key => $permissionId];
            }
            $links->insert(array_values($rows));

            return $id;
        });
        $this->reset();
        $this->cache->reset();

        return $id;
    }

    /** @return Collection<int, stdClass> */
    public function entries(): Collection
    {
        return $this->query()->orderBy('id')->get();
    }

    /**
     * @internal
     *
     * @return array<int|string, stdClass>
     */
    public function enabledEntries(): array
    {
        $connection = PbacConnection::get();
        $cacheable = ! DatabaseTransactions::active();
        if ($cacheable && isset($this->enabled[$connection])) {
            return $this->enabled[$connection];
        }

        $links = config('pbac.table_names.policy_has_permissions', 'policy_has_permissions');
        $permissionKey = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';
        $rows = $connection->table(config('pbac.table_names.policies', 'policies'), 'p')->useWritePdo()
            ->leftJoin($links.' as link', 'link.'.self::policyPivotKey(), '=', 'p.id')
            ->where('p.enabled', true)
            ->get(['p.id', 'p.name', 'p.applies_to', 'p.all_permissions', 'p.context_type', 'p.context_id', 'link.'.$permissionKey.' as permission_id']);

        $entries = [];
        foreach ($rows as $row) {
            if (! isset($entries[$row->id])) {
                $entries[$row->id] = $row;
                $row->permissions = [];
            }
            if ($row->permission_id !== null) {
                $entries[$row->id]->permissions[$row->permission_id] = true;
            }
        }

        if ($cacheable) {
            $this->enabled[$connection] = $entries;
        }

        return $entries;
    }

    public function reset(): void
    {
        $this->enabled = new WeakMap;
    }

    public function setEnabled(int|string $id, bool $enabled): void
    {
        $this->validateId($id);
        $entry = $this->query()->where('id', $id);
        if ($entry->update(['enabled' => $enabled]) === 0 && ! $entry->useWritePdo()->exists()) {
            throw new InvalidArgumentException("Unknown policy entry [{$id}].");
        }
        $this->reset();
        $this->cache->reset();
    }

    public function delete(int|string $id): void
    {
        $this->validateId($id);
        PbacConnection::get()->transaction(function () use ($id): void {
            if ($this->query()->where('id', $id)->delete() === 0) {
                throw new InvalidArgumentException("Unknown policy entry [{$id}].");
            }
            // SQLite connections can have foreign key enforcement disabled.
            PbacConnection::get()->table(config('pbac.table_names.policy_has_permissions', 'policy_has_permissions'))
                ->where(self::policyPivotKey(), $id)->delete();
        });
        $this->reset();
        $this->cache->reset();
    }

    private function validateId(int|string $id): void
    {
        $valid = match (config('pbac.keys.primary_key_type', 'id')) {
            'uuid' => Str::isUuid((string) $id),
            'ulid' => Str::isUlid((string) $id),
            default => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false,
        };
        if (! $valid) {
            throw new InvalidArgumentException("Invalid policy entry ID [{$id}].");
        }
    }

    private function query(): Builder
    {
        return PbacConnection::get()->table(config('pbac.table_names.policies', 'policies'));
    }
}

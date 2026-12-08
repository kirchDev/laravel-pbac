<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use KirchDev\Pbac\Contracts\HasPbacContext;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\Support\ModelIdentifier;
use stdClass;
use Throwable;

final readonly class PolicyEvaluator
{
    public function __construct(private PolicyStore $store) {}

    /** @param array<int|string, mixed> $arguments */
    public function inspect(mixed $user, string $ability, array $arguments, ?Model $active, ?Model $record, ?Model $owner): ?Decision
    {
        $activeId = $active === null ? null : ModelIdentifier::fromModel($active);
        $recordId = $record === null ? null : ModelIdentifier::fromModel($record);
        $ownerId = $owner === null ? null : ModelIdentifier::fromModel($owner);

        $entries = $this->applicable($ability, $user === null ? 'guests' : 'users', [$activeId, $recordId, $ownerId]);
        $allowed = null;
        foreach ($entries as $entry) {
            try {
                $class = $this->store->registeredClass($entry->name);
                $result = app($class)->decide($user, $ability, $active, $record, $arguments);
            } catch (Throwable) {
                $result = false;
            }

            if ($result === false) {
                return Decision::deny('pbac.policy_denied', (new DecisionTrace)->add('policy_denied', ['id' => $entry->id, 'name' => $entry->name]));
            }

            if ($result === true
                && ($user === null || $user instanceof Model)
                && $entry->permission_id !== null
                && $this->allowsInContext($entry, $activeId, $recordId, $record instanceof HasPbacContext, $ownerId)) {
                $allowed ??= $entry;
            }
        }

        return $allowed === null ? null : Decision::allow('pbac.policy_allowed', (new DecisionTrace)->add('policy_allowed', ['id' => $allowed->id, 'name' => $allowed->name]));
    }

    /**
     * @param  list<ModelIdentifier|null>  $contexts
     * @return Collection<int, stdClass>
     */
    private function applicable(string $ability, string $audience, array $contexts): Collection
    {
        /** @var class-string<Model> $permission */
        $permission = config('pbac.models.permission');
        $managed = $permission::query()->where('name', $ability)->select((new $permission)->getKeyName().' as permission_id');
        $links = config('pbac.table_names.policy_has_permissions', 'policy_has_permissions');
        $permissionKey = config('pbac.column_names.permission_pivot_key') ?: 'permission_id';

        return DB::table(config('pbac.table_names.policies', 'policies'), 'p')
            ->leftJoinSub($managed, 'managed', fn (JoinClause $join) => $join->whereRaw('1 = 1'))
            ->where('p.enabled', true)
            ->whereIn('p.applies_to', ['all', $audience])
            ->where(function (Builder $query) use ($links, $permissionKey) {
                $query->where('p.all_permissions', true)->orWhereExists(function (Builder $query) use ($links, $permissionKey) {
                    $query->selectRaw('1')->from($links, 'link')
                        ->whereColumn('link.'.PolicyStore::policyPivotKey(), 'p.id')
                        ->whereColumn('link.'.$permissionKey, 'managed.permission_id');
                });
            })
            ->where(function (Builder $query) use ($contexts) {
                $query->whereNull('p.context_type')->whereNull('p.context_id');
                foreach ($contexts as $id) {
                    if ($id !== null) {
                        $query->orWhere(fn (Builder $pair) => $pair->where('p.context_type', $id->type)->where('p.context_id', (string) $id->id));
                    }
                }
            })
            ->get(['p.id', 'p.name', 'p.context_type', 'p.context_id', 'managed.permission_id']);
    }

    private function allowsInContext(stdClass $entry, ?ModelIdentifier $active, ?ModelIdentifier $record, bool $hasOwner, ?ModelIdentifier $owner): bool
    {
        if ($entry->context_type === null) {
            return true;
        }

        if (! $this->matches($entry, $active)) {
            return false;
        }

        if ($hasOwner) {
            return $this->matches($entry, $owner);
        }

        return $record === null || $record->type !== $entry->context_type || $this->matches($entry, $record);
    }

    private function matches(stdClass $entry, ?ModelIdentifier $scope): bool
    {
        return $scope !== null && $entry->context_type === $scope->type && (string) $entry->context_id === (string) $scope->id;
    }
}

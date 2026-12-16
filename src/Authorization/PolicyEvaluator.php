<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Closure;
use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\Support\ModelIdentifier;
use stdClass;
use Throwable;

final readonly class PolicyEvaluator
{
    public function __construct(private PolicyStore $store, private PermissionResolver $permissions) {}

    /**
     * @param  array<int|string, mixed>  $arguments
     * @param  list<Model>  $contexts
     * @param  array<string, ModelIdentifier>  $activeIds
     * @param  array<string, ModelIdentifier>|null  $recordContexts
     */
    public function inspect(mixed $user, string $ability, array $arguments, array $contexts, ?ModelIdentifier $recordId, ?Model $record, array $activeIds, ?array $recordContexts): ?Decision
    {
        [$entries, $hasPermission] = $this->prepare($user, fn (): ?Model => $this->permissions->resolve($ability));

        return $this->evaluate($entries, $hasPermission, $user, $ability, $arguments, $contexts, $recordId, $record, $activeIds, $recordContexts);
    }

    /**
     * @param  Closure(): ?Model  $resolvePermission
     * @return array{array<int|string, stdClass>, bool}
     */
    public function prepare(mixed $user, Closure $resolvePermission): array
    {
        $entries = $this->store->enabledEntries();
        if ($entries === []) {
            return [[], false];
        }

        $permission = $resolvePermission();
        $permissionId = $permission === null ? null : ModelIdentifier::persistedKey($permission);

        return [$this->matchingEntries($entries, $user, $permissionId), $permissionId !== null];
    }

    /**
     * @param  array<int|string, stdClass>  $entries
     * @param  array<int|string, mixed>  $arguments
     * @param  list<Model>  $contexts
     * @param  array<string, ModelIdentifier>  $activeIds
     * @param  array<string, ModelIdentifier>|null  $recordContexts
     */
    public function evaluate(array $entries, bool $hasPermission, mixed $user, string $ability, array $arguments, array $contexts, ?ModelIdentifier $recordId, ?Model $record, array $activeIds, ?array $recordContexts): ?Decision
    {
        $allowed = null;
        $recordKey = $recordId?->key();
        foreach ($entries as $entry) {
            $global = $entry->context_type === null && $entry->context_id === null;
            $allowsInContext = $global;
            if (! $global) {
                if ($entry->context_type === null || $entry->context_id === null) {
                    continue;
                }
                $scope = ModelIdentifier::keyFor($entry->context_type, (string) $entry->context_id);
                $active = isset($activeIds[$scope]);
                $owned = isset($recordContexts[$scope]);
                if (! $active && ! $owned && $scope !== $recordKey) {
                    continue;
                }
                $allowsInContext = $active && ($recordContexts !== null
                    ? $owned
                    : $recordId === null || $recordId->type !== $entry->context_type || $scope === $recordKey);
            }

            try {
                $class = $this->store->registeredClass($entry->name);
                $result = app($class)->decide($user, $ability, $contexts, $record, $arguments);
            } catch (Throwable) {
                $result = false;
            }

            if ($result === false) {
                return Decision::deny('pbac.policy_denied', $this->trace('policy_denied', $entry));
            }

            if ($result === true
                && ($user === null || $user instanceof Model)
                && $hasPermission
                && $allowsInContext) {
                $allowed ??= $entry;
            }
        }

        return $allowed === null ? null : Decision::allow('pbac.policy_allowed', $this->trace('policy_allowed', $allowed));
    }

    /** @param array<int|string, stdClass>|null $entries */
    public function hasAllPermissionsPolicyFor(mixed $actor, ?array $entries = null): bool
    {
        foreach ($entries ?? $this->store->enabledEntries() as $entry) {
            if ($entry->all_permissions && $this->appliesToActor($entry, $actor)) {
                return true;
            }
        }

        return false;
    }

    private function appliesToActor(stdClass $entry, mixed $actor): bool
    {
        return $entry->applies_to === 'all' || $entry->applies_to === ($actor === null ? 'guests' : 'users');
    }

    /** @return array<int|string, stdClass> */
    public function applicableEntries(mixed $user, ?Model $permission): array
    {
        return $this->prepare($user, static fn (): ?Model => $permission)[0];
    }

    /**
     * @param  array<int|string, stdClass>  $entries
     * @return array<int|string, stdClass>
     */
    private function matchingEntries(array $entries, mixed $user, mixed $permissionId): array
    {
        return array_filter($entries, fn (stdClass $entry): bool => $this->appliesToActor($entry, $user)
            && ($entry->all_permissions || ($permissionId !== null && isset($entry->permissions[$permissionId]))));
    }

    private function trace(string $step, stdClass $entry): DecisionTrace
    {
        return (new DecisionTrace)->add($step, [
            'id' => $entry->id,
            'name' => $entry->name,
            'context_type' => $entry->context_type,
            'context_id' => $entry->context_id,
        ]);
    }
}

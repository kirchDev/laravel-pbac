<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\HasPbacContext;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\Support\ModelIdentifier;
use stdClass;
use Throwable;

final readonly class PolicyEvaluator
{
    public function __construct(private PolicyStore $store, private PermissionResolver $permissions) {}

    /** @param array<int|string, mixed> $arguments */
    public function inspect(mixed $user, string $ability, array $arguments, ?Model $active, ?Model $record, ?Model $owner): ?Decision
    {
        $activeId = $active === null ? null : ModelIdentifier::fromModel($active);
        $recordId = $record === null ? null : ModelIdentifier::fromModel($record);
        $ownerId = $owner === null ? null : ModelIdentifier::fromModel($owner);

        $entries = $this->store->enabledEntries();
        if ($entries === []) {
            return null;
        }

        $permission = $this->permissions->resolve($ability);
        $permissionId = $permission === null ? null : ModelIdentifier::persistedKey($permission);
        $audience = $user === null ? 'guests' : 'users';
        $allowed = null;
        foreach ($entries as $entry) {
            if ($entry->applies_to !== 'all' && $entry->applies_to !== $audience) {
                continue;
            }
            if (! $entry->all_permissions && ($permissionId === null || ! isset($entry->permissions[$permissionId]))) {
                continue;
            }
            if (! ($entry->context_type === null && $entry->context_id === null)
                && ! $this->matches($entry, $activeId) && ! $this->matches($entry, $recordId) && ! $this->matches($entry, $ownerId)) {
                continue;
            }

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
                && $permissionId !== null
                && $this->allowsInContext($entry, $activeId, $recordId, $record instanceof HasPbacContext, $ownerId)) {
                $allowed ??= $entry;
            }
        }

        return $allowed === null ? null : Decision::allow('pbac.policy_allowed', (new DecisionTrace)->add('policy_allowed', ['id' => $allowed->id, 'name' => $allowed->name]));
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
        return $scope !== null && $entry->context_id !== null && $entry->context_type === $scope->type && (string) $entry->context_id === (string) $scope->id;
    }
}

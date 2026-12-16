<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Queries\RolePermissionQuery;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\PbacConnection;

/** @internal */
final readonly class PermissionDiscovery
{
    public function __construct(
        private PermissionResolver $permissions,
        private PolicyEvaluator $policies,
        private RolePermissionQuery $roles,
    ) {}

    public function candidates(?Model $actor, string $ability, string $contextType): PermissionCandidates
    {
        if (! app(Authorizer::class) instanceof PbacAuthorizer) {
            return new PermissionCandidates(false, true, [], [], true);
        }

        if (! PbacConnection::storageMatches()) {
            return new PermissionCandidates(true, false, [], [], false);
        }

        $permission = $this->permissions->resolve($ability);
        if ($permission === null) {
            $managed = ! (bool) config('pbac.gate.manage_existing_permissions_only', true);

            return new PermissionCandidates($managed, false, [], [], ! $managed);
        }

        if ($actor !== null && ! PbacConnection::matches($actor)) {
            return new PermissionCandidates(true, false, [], [], false);
        }

        $global = false;
        $contexts = [];
        $targets = [];
        $requiresInspection = false;
        $grants = $actor === null ? [] : $this->roles->grantsFor($actor, $permission);
        foreach ($grants as $grant) {
            $scope = $grant->context_type === null ? null : ModelIdentifier::fromKey($grant->context_type, $grant->context_id);
            $requiresInspection = $requiresInspection || $grant->condition !== null;
            if ($grant->target_type !== null) {
                $target = ModelIdentifier::fromKey($grant->target_type, $grant->target_id);
                $key = ModelIdentifier::keyFor($target->key(), $scope?->key() ?? '');
                $targets[$key] = new TargetCandidate($target, $scope);
            } elseif ($scope === null) {
                $global = true;
            } elseif ($scope->type === $contextType) {
                $contexts[$scope->key()] = $scope;
            }
        }

        foreach ($this->policies->applicableEntries($actor, $permission) as $entry) {
            $requiresInspection = true;
            if ($entry->context_type === null && $entry->context_id === null) {
                $global = true;
            } elseif ($entry->context_type === $contextType && $entry->context_id !== null) {
                $scope = ModelIdentifier::fromKey($entry->context_type, $entry->context_id);
                $contexts[$scope->key()] = $scope;
            }
        }

        return new PermissionCandidates(true, $global, array_values($contexts), array_values($targets), $requiresInspection);
    }
}

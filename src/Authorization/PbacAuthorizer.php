<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Contracts\HasPbacContext;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Queries\RolePermissionQuery;
// PermissionResolver lives in the same namespace; no extra import.
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\Target;

final class PbacAuthorizer implements Authorizer
{
    public function __construct(
        private readonly DecisionCache $cache,
        private readonly RolePermissionQuery $rolePermissionQuery,
        private readonly PbacManager $manager,
        private readonly PermissionResolver $permissions,
    ) {}

    public function inspect(mixed $actor, string $ability, array $arguments = []): ?Decision
    {
        $record = Target::modelFromArguments($arguments);
        $target = $record === null ? null : ModelIdentifier::fromModel($record);
        $context = $this->manager->currentContext();
        if ($context !== null && $record instanceof HasPbacContext) {
            $owner = $record->pbacContext();
            if ($owner === null || $owner->getMorphClass() !== $context->getMorphClass() || (string) $owner->getKey() !== (string) $context->getKey()) {
                $context = null;
            }
        }
        $cacheKey = $this->cacheKey($actor, $ability, $target, $context);

        if ($this->cache->has($cacheKey)) {
            $decision = $this->cache->get($cacheKey);
            $this->remember($decision);

            return $decision;
        }

        $decision = $this->inspectFresh($actor, $ability, $target, $context);
        $this->cache->put($cacheKey, $decision);
        $this->remember($decision);
        $this->logDecision($actor, $ability, $decision);

        return $decision;
    }

    private function inspectFresh(mixed $actor, string $ability, ?ModelIdentifier $target, ?Model $context): ?Decision
    {
        $trace = new DecisionTrace;

        if (! $actor instanceof Model) {
            return Decision::deny('pbac.actor_not_model', $trace->add('actor_not_model'));
        }

        $permission = $this->permission($ability);

        if ($permission === null) {
            $trace->add('permission_not_managed', ['ability' => $ability]);

            return (bool) config('pbac.gate.manage_existing_permissions_only', true)
                ? null
                : Decision::deny('pbac.permission_not_found', $trace);
        }

        $rolePermissionAllowed = $this->rolePermissionAllows($actor, $permission, $target, $context, $trace);

        if ($rolePermissionAllowed) {
            return Decision::allow('pbac.role_permission_allowed', $trace->add('role_permission_allowed'));
        }

        return Decision::deny('pbac.no_matching_role_permission', $trace->add('no_matching_role_permission'));
    }

    private function permission(string $ability): ?Model
    {
        return $this->permissions->resolve($ability);
    }

    private function rolePermissionAllows(Model $actor, Model $permission, ?ModelIdentifier $target, ?Model $context, DecisionTrace $trace): bool
    {
        $allowed = $this->rolePermissionQuery->actorHasPermission($actor, $permission, $target, includeContext: $context !== null, trace: $trace);

        $trace->add('role_permission_query', [
            'allowed' => $allowed,
            'targeted' => $target !== null,
        ]);

        return $allowed;
    }

    private function remember(?Decision $decision): void
    {
        if ($decision !== null) {
            $this->manager->rememberDecision($decision);
        }
    }

    private function logDecision(mixed $actor, string $ability, ?Decision $decision): void
    {
        if ($decision === null || ! (bool) config('pbac.trace.log.enabled', false)) {
            return;
        }

        $on = (string) config('pbac.trace.log.on', 'deny');

        if ($on === 'deny' && $decision->allowed()) {
            return;
        }

        $channel = config('pbac.trace.log.channel');
        $level = (string) config('pbac.trace.log.level', 'info');
        $logger = $channel === null ? Log::getFacadeRoot() : Log::channel((string) $channel);

        $logger->log($level, 'pbac.decision', [
            'allowed' => $decision->allowed(),
            'reason' => $decision->reason(),
            'ability' => $ability,
            'actor' => $actor instanceof Model
                ? $actor->getMorphClass().':'.$actor->getKey()
                : get_debug_type($actor),
            'context' => $this->contextIdentifier(),
            'trace' => $decision->trace()->visible(),
        ]);
    }

    private function contextIdentifier(): ?ModelIdentifier
    {
        $context = $this->manager->currentContext();

        return $context === null ? null : ModelIdentifier::fromModel($context);
    }

    private function cacheKey(mixed $actor, string $ability, ?ModelIdentifier $target, ?Model $context): string
    {
        $actorKey = $actor instanceof Model
            ? $actor->getMorphClass().':'.$actor->getKey()
            : get_debug_type($actor);

        $payload = json_encode([
            'actor' => $actorKey,
            'ability' => $ability,
            'context' => $context === null ? null : ModelIdentifier::fromModel($context),
            'target' => $target === null ? null : [$target->type, $target->id],
        ], JSON_THROW_ON_ERROR);

        return 'pbac:'.hash('xxh128', $payload);
    }
}

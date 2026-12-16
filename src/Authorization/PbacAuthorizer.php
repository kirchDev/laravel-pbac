<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Queries\RolePermissionQuery;
use KirchDev\Pbac\Support\DatabaseTransactions;
use KirchDev\Pbac\Support\ModelIdentifier;
use KirchDev\Pbac\Support\PbacConnection;
use KirchDev\Pbac\Support\Target;
use Throwable;

final class PbacAuthorizer implements Authorizer
{
    public function __construct(
        private readonly DecisionCache $cache,
        private readonly RolePermissionQuery $rolePermissionQuery,
        private readonly PbacManager $manager,
        private readonly PermissionResolver $permissions,
        private readonly PolicyEvaluator $policies,
    ) {}

    public function inspect(mixed $actor, string $ability, array $arguments = []): ?Decision
    {
        $record = Target::modelFromArguments($arguments);

        return $this->inspectRecord($actor, $ability, $arguments, $record);
    }

    /**
     * @internal
     *
     * @template TKey of array-key
     *
     * @param  Collection<TKey, Model>  $targets
     * @return Collection<TKey, Decision|null>
     */
    public function inspectMany(mixed $actor, string $ability, Collection $targets): Collection
    {
        $batch = new BatchReads($actor, $ability, $this->permissions, $this->policies, $this->rolePermissionQuery);

        return $targets->map(fn (Model $target): ?Decision => $this->inspectRecord($actor, $ability, [$target], $target, $batch));
    }

    /** @param array<int|string, mixed> $arguments */
    private function inspectRecord(mixed $actor, string $ability, array $arguments, ?Model $record, ?BatchReads $batch = null): ?Decision
    {
        $contexts = $this->manager->currentContexts();
        if (($actor instanceof Model && ! PbacConnection::matches($actor))
            || ($record !== null && ! PbacConnection::matches($record))
            || ! PbacConnection::matchesAll($contexts)
            || ! PbacConnection::storageMatches()) {
            return $this->publishDecision($actor, $ability, $this->connectionMismatch($actor, $ability, $arguments, $contexts, $batch));
        }

        $target = $record === null ? null : ModelIdentifier::fromModel($record);
        try {
            $activeIds = ModelIdentifier::index($contexts);
        } catch (Throwable) {
            return $this->publishDecision($actor, $ability, $this->policyLoadFailure());
        }

        try {
            $ownedContexts = Target::contexts($record);
            $recordContexts = $ownedContexts === null ? null : ModelIdentifier::index($ownedContexts);
        } catch (Throwable $failure) {
            return $this->publishDecision($actor, $ability, $this->contextResolutionFailure($actor, $ability, $failure, $batch));
        }
        if ($ownedContexts !== null && ! PbacConnection::matchesAll($ownedContexts)) {
            return $this->publishDecision($actor, $ability, $this->connectionMismatch($actor, $ability, $arguments, $contexts, $batch));
        }

        $effectiveContexts = $recordContexts === null ? $activeIds : array_intersect_key($activeIds, $recordContexts);
        try {
            if ($batch === null) {
                $policy = $this->policies->inspect($actor, $ability, $arguments, $contexts, $target, $record, $activeIds, $recordContexts);
            } else {
                [$entries, $hasPermission] = $batch->policies();
                $policy = $this->policies->evaluate($entries, $hasPermission, $actor, $ability, $arguments, $contexts, $target, $record, $activeIds, $recordContexts);
            }
        } catch (Throwable) {
            $policy = $this->policyLoadFailure();
        }
        if ($policy !== null) {
            return $this->publishDecision($actor, $ability, $policy);
        }

        $cacheKey = $this->cacheKey($actor, $ability, $target, $effectiveContexts);

        $cacheable = $batch === null && ! DatabaseTransactions::active();
        if ($cacheable && $this->cache->has($cacheKey)) {
            $decision = $this->cache->get($cacheKey);
            $this->remember($decision);

            return $decision;
        }

        $decision = $this->inspectFresh($actor, $ability, $record, $target, $effectiveContexts, $activeIds, $cacheable, $batch);
        if ($cacheable) {
            $this->cache->put($cacheKey, $decision);
        }

        return $this->publishDecision($actor, $ability, $decision);
    }

    private function publishDecision(mixed $actor, string $ability, ?Decision $decision): ?Decision
    {
        $this->remember($decision);
        $this->logDecision($actor, $ability, $decision);

        return $decision;
    }

    /**
     * @param  array<string, ModelIdentifier>  $contexts
     * @param  array<string, ModelIdentifier>  $activeIds
     */
    private function inspectFresh(mixed $actor, string $ability, ?Model $record, ?ModelIdentifier $target, array $contexts, array $activeIds, bool &$cacheable, ?BatchReads $batch): ?Decision
    {
        $trace = new DecisionTrace;

        $invalidActor = $this->invalidActorDecision($actor, $trace);
        if ($invalidActor !== null) {
            return $invalidActor;
        }

        $permission = $this->permission($ability, $batch);

        if ($permission === null) {
            $trace->add('permission_not_managed', ['ability' => $ability]);

            return (bool) config('pbac.gate.manage_existing_permissions_only', true)
                ? null
                : Decision::deny('pbac.permission_not_found', $trace);
        }

        $rolePermissionAllowed = $actor instanceof Model && ($batch !== null && $target !== null
            ? $this->rolePermissionQuery->grantsAllow($batch->grants($actor, $permission, $target, $activeIds), $actor, $permission, $record, $trace, $contexts)
            : $this->rolePermissionQuery->actorHasPermission($actor, $permission, $record, trace: $trace, cacheable: $cacheable, effectiveContexts: $contexts));
        $trace->add('role_permission_query', [
            'allowed' => $rolePermissionAllowed,
            'targeted' => $record !== null,
        ]);

        if ($rolePermissionAllowed) {
            return Decision::allow('pbac.role_permission_allowed', $trace->add('role_permission_allowed'));
        }

        return Decision::deny('pbac.no_matching_role_permission', $trace->add('no_matching_role_permission'));
    }

    private function permission(string $ability, ?BatchReads $batch): ?Model
    {
        return $batch === null ? $this->permissions->resolve($ability) : $batch->permission();
    }

    private function policyLoadFailure(): Decision
    {
        return Decision::deny('pbac.policy_denied', (new DecisionTrace)->add('policy_load_failed'));
    }

    private function contextResolutionFailure(mixed $actor, string $ability, Throwable $failure, ?BatchReads $batch): ?Decision
    {
        rescue(fn () => report($failure), report: false);

        $unmanaged = $this->isUnmanaged($actor, $ability, $batch);
        $trace = new DecisionTrace;

        return $unmanaged
            ? $this->invalidActorDecision($actor, $trace)
            : Decision::deny('pbac.context_resolution_failed', $trace->add('context_resolution_failed'));
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     * @param  list<Model>  $contexts
     */
    private function connectionMismatch(mixed $actor, string $ability, array $arguments, array $contexts, ?BatchReads $batch): ?Decision
    {
        $unmanaged = config('pbac.gate.manage_existing_permissions_only', true)
            && rescue(fn (): bool => $this->permission($ability, $batch) === null
                && ! $this->policies->canDenyUnknownAbilityForUser($actor, $arguments, $contexts), false, report: false);

        return $unmanaged
            ? null
            : Decision::deny('pbac.connection_mismatch', (new DecisionTrace)->add('connection_mismatch'));
    }

    private function isUnmanaged(mixed $actor, string $ability, ?BatchReads $batch): bool
    {
        return config('pbac.gate.manage_existing_permissions_only', true)
            && rescue(function () use ($actor, $ability, $batch): bool {
                if ($this->permission($ability, $batch) !== null) {
                    return false;
                }

                $entries = $batch === null ? null : $batch->policies()[0];

                return ! $this->policies->hasAllPermissionsPolicyFor($actor, $entries);
            }, false, report: false);
    }

    private function invalidActorDecision(mixed $actor, DecisionTrace $trace): ?Decision
    {
        return $actor !== null && ! $actor instanceof Model
            ? Decision::deny('pbac.actor_not_model', $trace->add('actor_not_model'))
            : null;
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
                ? $actor->getMorphClass().':'.ModelIdentifier::persistedKey($actor)
                : get_debug_type($actor),
            'contexts' => rescue(fn () => array_values(ModelIdentifier::index($this->manager->currentContexts())), report: false),
            'trace' => $decision->trace()->visible(),
        ]);
    }

    /** @param array<string, ModelIdentifier> $contexts */
    private function cacheKey(mixed $actor, string $ability, ?ModelIdentifier $target, array $contexts): string
    {
        $actorKey = $actor instanceof Model
            ? $actor->getMorphClass().':'.ModelIdentifier::persistedKey($actor)
            : get_debug_type($actor);

        $payload = json_encode([
            'actor' => $actorKey,
            'ability' => $ability,
            'contexts' => array_keys($contexts),
            'target' => $target === null ? null : [$target->type, $target->id],
        ], JSON_THROW_ON_ERROR);

        return 'pbac:'.hash('xxh128', $payload);
    }
}

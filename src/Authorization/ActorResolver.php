<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\HasPbacActor;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Support\ModelIdentifier;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class ActorResolver
{
    public function __construct(
        private PermissionResolver $permissions,
        private PolicyEvaluator $policies,
        private PbacManager $manager,
    ) {}

    public function resolve(HasPbacActor $login): Model
    {
        $actor = $login->pbacActor();
        if (! $actor->exists || ModelIdentifier::fromModel($actor)->id === '') {
            throw new RuntimeException('Expected a persisted PBAC actor model.');
        }

        return $actor;
    }

    /** @param array<int|string, mixed> $arguments */
    public function failureDecision(HasPbacActor $login, string $ability, array $arguments): ?Decision
    {
        try {
            if ((bool) config('pbac.gate.manage_existing_permissions_only', true)
                && $this->permissions->resolve($ability) === null
                && ! $this->policies->canDenyUnknownAbilityForUser($login, $arguments, $this->manager->authorizationContexts())) {
                return null;
            }
        } catch (Throwable) {
            // A failed lookup cannot establish that Laravel can handle the ability.
        }

        $decision = Decision::deny('pbac.actor_resolution_failed', (new DecisionTrace)->add('actor_resolution_failed'));
        $this->manager->rememberDecision($decision);

        return $decision;
    }
}

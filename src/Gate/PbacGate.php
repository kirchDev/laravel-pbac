<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Gate;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Authorization\PermissionResolver;
use KirchDev\Pbac\Authorization\PolicyEvaluator;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Contracts\HasPbacActor;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\PbacManager;
use KirchDev\Pbac\Support\ModelIdentifier;
use RuntimeException;
use Throwable;

final readonly class PbacGate
{
    public function __construct(
        private Authorizer $authorizer,
        private PbacManager $manager,
        private PermissionResolver $permissions,
        private PolicyEvaluator $policies,
    ) {}

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public function before(mixed $user, string $ability, array $arguments): ?Response
    {
        $actor = $user;
        if ($user instanceof HasPbacActor) {
            try {
                $actor = $this->resolveActor($user);
            } catch (Throwable $exception) {
                report($exception);

                return $this->response($this->actorResolutionFailure($user, $ability, $arguments));
            }
        }

        return $this->response($this->authorizer->inspect($actor, $ability, $arguments));
    }

    private function response(?Decision $decision): ?Response
    {
        if ($decision === null) {
            return (bool) config('pbac.gate.fallback_to_laravel_gates', true)
                ? null
                : Response::deny('pbac.permission_not_found');
        }

        return $decision->allowed()
            ? Response::allow()
            : Response::deny($decision->reason());
    }

    private function resolveActor(HasPbacActor $login): Model
    {
        $actor = $login->pbacActor();
        if (! $actor->exists || ModelIdentifier::fromModel($actor)->id === '') {
            throw new RuntimeException('Expected a persisted PBAC actor model.');
        }

        return $actor;
    }

    /** @param array<int|string, mixed> $arguments */
    private function actorResolutionFailure(HasPbacActor $login, string $ability, array $arguments): ?Decision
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

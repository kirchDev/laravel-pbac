<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Gate;

use Illuminate\Auth\Access\Response;
use KirchDev\Pbac\Authorization\ActorResolver;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Contracts\HasPbacActor;
use KirchDev\Pbac\Decision\Decision;
use Throwable;

final readonly class PbacGate
{
    public function __construct(
        private Authorizer $authorizer,
        private ActorResolver $actors,
    ) {}

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    public function before(mixed $user, string $ability, array $arguments): ?Response
    {
        $actor = $user;
        if ($user instanceof HasPbacActor) {
            try {
                $actor = $this->actors->resolve($user);
            } catch (Throwable $exception) {
                report($exception);

                return $this->response($this->actors->failureDecision($user, $ability, $arguments));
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
}

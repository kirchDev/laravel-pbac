<?php

declare(strict_types=1);

namespace KirchDev\Pbac;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use KirchDev\Pbac\Authorization\ActorResolver;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PbacAuthorizer;
use KirchDev\Pbac\Authorization\PermissionCandidates;
use KirchDev\Pbac\Authorization\PermissionDiscovery;
use KirchDev\Pbac\Authorization\PermissionResolver;
use KirchDev\Pbac\Authorization\PolicyStore;
use KirchDev\Pbac\Contracts\Authorizer;
use KirchDev\Pbac\Contracts\HasPbacActor;
use KirchDev\Pbac\Contracts\Resettable;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\Queries\RolePermissionQuery;
use KirchDev\Pbac\Support\EnumName;
use KirchDev\Pbac\Support\ModelIdentifier;
use Throwable;
use UnitEnum;

final class PbacManager implements Resettable
{
    /** @var list<Model> */
    private array $contexts = [];

    private ?Decision $lastDecision = null;

    private bool $traceUnredactedScope = false;

    public function __construct(
        private readonly DecisionCache $decisionCache,
        private readonly PermissionResolver $permissionResolver,
    ) {}

    public function policies(): PolicyStore
    {
        return app(PolicyStore::class);
    }

    /**
     * @template TKey of array-key
     *
     * @param  Collection<TKey, Model>  $targets
     * @return Collection<TKey, Decision|null>
     */
    public function inspectMany(mixed $actor, UnitEnum|string $ability, Collection $targets): Collection
    {
        $ability = EnumName::from($ability);
        if ($targets->isEmpty()) {
            return new Collection;
        }

        if ($actor instanceof HasPbacActor) {
            $actors = app(ActorResolver::class);
            try {
                $actor = $actors->resolve($actor);
            } catch (Throwable $exception) {
                report($exception);

                return $targets->map(static fn (Model $target): ?Decision => $actors->failureDecision($actor, $ability, [$target]));
            }
        }

        $authorizer = app(Authorizer::class);
        if ($authorizer instanceof PbacAuthorizer) {
            return $authorizer->inspectMany($actor, $ability, $targets);
        }

        return $targets->map(static fn (Model $target): ?Decision => $authorizer->inspect($actor, $ability, [$target]));
    }

    public function permissionCandidates(?Model $actor, UnitEnum|string $ability, string $contextType): PermissionCandidates
    {
        if ($actor instanceof HasPbacActor) {
            $actor = app(ActorResolver::class)->resolve($actor);
        }

        return app(PermissionDiscovery::class)->candidates($actor, EnumName::from($ability), $contextType);
    }

    /** @return list<ModelIdentifier> */
    public function roleContexts(Model $actor, string $contextType): array
    {
        if ($actor instanceof HasPbacActor) {
            $actor = app(ActorResolver::class)->resolve($actor);
        }

        return app(RolePermissionQuery::class)->roleContexts($actor, $contextType);
    }

    /** @return list<Model> */
    public function currentContexts(): array
    {
        return $this->contexts;
    }

    /**
     * @internal
     *
     * @return list<Model>
     */
    public function authorizationContexts(): array
    {
        return array_values(array_filter($this->contexts, static fn (Model $context): bool => $context->exists));
    }

    /** @param Model|list<Model>|null $context */
    public function setContext(Model|array|null $context): void
    {
        $contexts = [];
        foreach (is_array($context) ? $context : ($context === null ? [] : [$context]) as $model) {
            if (! $model instanceof Model) {
                throw new InvalidArgumentException('Expected models as PBAC contexts.');
            }

            $key = ModelIdentifier::fromContext($model)->key();
            $existing = $contexts[$key] ?? null;
            if ($existing !== null && $existing !== $model) {
                $attributes = $model->getAttributes();
                $existingAttributes = $existing->getAttributes();
                ksort($attributes, SORT_STRING);
                ksort($existingAttributes, SORT_STRING);

                if ($attributes !== $existingAttributes) {
                    throw new InvalidArgumentException('Copies of the same PBAC context have different raw attributes. Pass one model per context.');
                }
            }

            $contexts[$key] ??= $model;
        }
        ksort($contexts, SORT_STRING);

        $this->contexts = array_values($contexts);
        $this->decisionCache->reset();
    }

    /**
     * @template T
     *
     * @param  Model|list<Model>|null  $context
     * @param  Closure(): T  $callback
     * @return T
     */
    public function inContext(Model|array|null $context, Closure $callback): mixed
    {
        $previous = $this->contexts;
        $this->setContext($context);

        try {
            return $callback();
        } finally {
            $this->contexts = $previous;
            $this->decisionCache->reset();
        }
    }

    /**
     * Run $callback with trace redaction disabled for the duration.
     *
     * Useful for explicit debug routes or admin endpoints that need to surface
     * the full {@see DecisionTrace} contents. The flag
     * is request-scoped (PbacManager is bound as `scoped`) and restored even
     * if $callback throws.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withUnredactedTrace(Closure $callback): mixed
    {
        $previous = $this->traceUnredactedScope;
        $this->traceUnredactedScope = true;

        try {
            return $callback();
        } finally {
            $this->traceUnredactedScope = $previous;
        }
    }

    /**
     * Whether decision traces should currently be redacted.
     *
     * Resolution order:
     *   1. Active {@see self::withUnredactedTrace()} scope wins → false.
     *   2. config('pbac.trace.redact') if boolean → forced.
     *   3. Auto: APP_ENV=production AND APP_DEBUG=false.
     */
    public function isTraceRedacted(): bool
    {
        if ($this->traceUnredactedScope) {
            return false;
        }

        $override = config('pbac.trace.redact');

        if (is_bool($override)) {
            return $override;
        }

        $env = (string) config('app.env', 'production');
        $debug = (bool) config('app.debug', false);

        return $env === 'production' && $debug === false;
    }

    public function rememberDecision(Decision $decision): void
    {
        $this->lastDecision = $decision;
    }

    public function lastDecision(): ?Decision
    {
        return $this->lastDecision;
    }

    public function reset(): void
    {
        $this->contexts = [];
        $this->decisionCache->reset();
        $this->permissionResolver->reset();
        $this->policies()->reset();
        $this->lastDecision = null;
        $this->traceUnredactedScope = false;
    }
}

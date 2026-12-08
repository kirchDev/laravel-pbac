<?php

declare(strict_types=1);

namespace KirchDev\Pbac;

use Closure;
use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Authorization\PermissionResolver;
use KirchDev\Pbac\Authorization\PolicyStore;
use KirchDev\Pbac\Contracts\Resettable;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Decision\DecisionTrace;
use KirchDev\Pbac\Support\ModelIdentifier;

final class PbacManager implements Resettable
{
    private ?Model $context = null;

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

    public function currentContext(): ?Model
    {
        return $this->context;
    }

    public function setContext(?Model $context): void
    {
        if ($context !== null) {
            ModelIdentifier::fromModel($context);
        }

        $this->context = $context;
        $this->decisionCache->reset();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function inContext(?Model $context, Closure $callback): mixed
    {
        $previous = $this->context;
        $this->setContext($context);

        try {
            return $callback();
        } finally {
            $this->setContext($previous);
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
        $this->context = null;
        $this->decisionCache->reset();
        $this->permissionResolver->reset();
        $this->policies()->reset();
        $this->lastDecision = null;
        $this->traceUnredactedScope = false;
    }
}

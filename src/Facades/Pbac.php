<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Facades;

use Illuminate\Support\Facades\Facade;
use KirchDev\Pbac\PbacManager;

/**
 * @method static \KirchDev\Pbac\Authorization\PolicyStore policies()
 * @method static \Illuminate\Support\Collection<array-key, \KirchDev\Pbac\Decision\Decision|null> inspectMany(mixed $actor, \UnitEnum|string $ability, \Illuminate\Support\Collection<array-key, \Illuminate\Database\Eloquent\Model> $targets)
 * @method static \KirchDev\Pbac\Authorization\PermissionCandidates permissionCandidates(?\Illuminate\Database\Eloquent\Model $actor, \UnitEnum|string $ability, string $contextType)
 * @method static list<\KirchDev\Pbac\Support\ModelIdentifier> roleContexts(\Illuminate\Database\Eloquent\Model $actor, string $contextType)
 * @method static list<\Illuminate\Database\Eloquent\Model> currentContexts()
 * @method static void setContext(\Illuminate\Database\Eloquent\Model|list<\Illuminate\Database\Eloquent\Model>|null $context)
 * @method static mixed inContext(\Illuminate\Database\Eloquent\Model|list<\Illuminate\Database\Eloquent\Model>|null $context, \Closure $callback)
 * @method static mixed withUnredactedTrace(\Closure $callback)
 * @method static bool isTraceRedacted()
 * @method static \KirchDev\Pbac\Decision\Decision|null lastDecision()
 * @method static void reset()
 *
 * @see PbacManager
 */
final class Pbac extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'pbac';
    }
}

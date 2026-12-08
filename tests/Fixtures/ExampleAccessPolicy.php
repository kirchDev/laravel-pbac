<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Tests\Fixtures;

use Closure;
use Illuminate\Database\Eloquent\Model;
use KirchDev\Pbac\Contracts\AccessPolicy;

final class ExampleAccessPolicy implements AccessPolicy
{
    /** @param (Closure(mixed, string, list<Model>, ?Model, array<int|string, mixed>): ?bool)|null $answer */
    public function __construct(private readonly ?Closure $answer = null) {}

    public function decide(mixed $user, string $permission, array $contexts, ?Model $record, array $arguments): ?bool
    {
        return $this->answer === null ? true : ($this->answer)($user, $permission, $contexts, $record, $arguments);
    }
}

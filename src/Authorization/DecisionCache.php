<?php

declare(strict_types=1);

namespace KirchDev\Pbac\Authorization;

use Illuminate\Database\ConnectionInterface;
use KirchDev\Pbac\Contracts\Resettable;
use KirchDev\Pbac\Decision\Decision;
use WeakMap;

final class DecisionCache implements Resettable
{
    /**
     * @var WeakMap<ConnectionInterface, array<string, Decision|null>>
     */
    private WeakMap $items;

    public function __construct()
    {
        $this->items = new WeakMap;
    }

    public function has(ConnectionInterface $connection, string $key): bool
    {
        return array_key_exists($key, $this->items[$connection] ?? []);
    }

    public function get(ConnectionInterface $connection, string $key): ?Decision
    {
        return $this->items[$connection][$key] ?? null;
    }

    public function put(ConnectionInterface $connection, string $key, ?Decision $decision): void
    {
        $this->items[$connection] ??= [];
        $this->items[$connection][$key] = $decision;
    }

    public function reset(): void
    {
        $this->items = new WeakMap;
    }
}

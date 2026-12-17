<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use KirchDev\Pbac\Authorization\DecisionCache;
use KirchDev\Pbac\Decision\Decision;
use KirchDev\Pbac\Facades\Pbac;
use KirchDev\Pbac\PbacManager;

it('restores nested scoped and global contexts even when a callback throws', function () {
    $outer = projectContext(1);
    $inner = projectContext(2);
    Pbac::setContext($outer);

    try {
        Pbac::inContext($inner, function () use ($inner) {
            expect(Pbac::currentContexts())->toBe([$inner]);
            Pbac::inContext(null, function () {
                expect(Pbac::currentContexts())->toBe([]);
                throw new RuntimeException('inside');
            });
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('inside');
    }

    expect(Pbac::currentContexts())->toBe([$outer]);
});

it('resets the decision cache when entering and exiting the scope', function () {
    $pbac = app(PbacManager::class);
    $cache = app(DecisionCache::class);
    $connection = DB::connection();
    config(['database.connections.other_cache' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $other = DB::connection('other_cache');

    $cache->put($connection, 'before-enter', Decision::allow('seeded'));
    $cache->put($other, 'before-enter', null);

    $pbac->inContext(projectContext(1), function () use ($cache, $connection, $other): void {
        expect($cache->has($connection, 'before-enter'))->toBeFalse()
            ->and($cache->has($other, 'before-enter'))->toBeFalse();
        $cache->put($connection, 'inside-scope', Decision::allow('mid'));
        $cache->put($other, 'inside-scope', null);
    });

    expect($cache->has($connection, 'inside-scope'))->toBeFalse()
        ->and($cache->has($other, 'inside-scope'))->toBeFalse();
});

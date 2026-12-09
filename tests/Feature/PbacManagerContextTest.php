<?php

declare(strict_types=1);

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

    $cache->put('before-enter', Decision::allow('seeded'));
    $insideHadEntry = null;

    $pbac->inContext(projectContext(1), function () use ($cache, &$insideHadEntry): void {
        $insideHadEntry = $cache->has('before-enter');
        $cache->put('inside-scope', Decision::allow('mid'));
    });

    expect($insideHadEntry)->toBeFalse()
        ->and($cache->has('inside-scope'))->toBeFalse();
});

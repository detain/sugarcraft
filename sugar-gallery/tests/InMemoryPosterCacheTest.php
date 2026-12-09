<?php

declare(strict_types=1);

namespace SugarCraft\Gallery\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Gallery\InMemoryPosterCache;
use SugarCraft\Gallery\RenderMemo;

/**
 * The bounded cache door P3-13b ships for injected box memos.
 *
 * The eviction law is the one RenderMemo already enforces fleet-wide — oldest
 * half by insertion order at capacity — so an injected cache and the legacy
 * process-static path cannot drift in how they forget.
 */
final class InMemoryPosterCacheTest extends TestCase
{
    public function testDefaultCapMatchesTheSharedMemoLaw(): void
    {
        self::assertSame(RenderMemo::CACHE_CAP, InMemoryPosterCache::new()->cap());
    }

    public function testDegenerateCapsCollapseToOne(): void
    {
        self::assertSame(1, InMemoryPosterCache::new(0)->cap());
        self::assertSame(1, InMemoryPosterCache::new(-5)->cap());
    }

    public function testMissesAnswerNull(): void
    {
        self::assertNull(InMemoryPosterCache::new()->get('never-set'));
    }

    public function testRoundTripUnderCapacity(): void
    {
        $cache = InMemoryPosterCache::new();
        $cache->set('k1', 'v1');

        self::assertSame('v1', $cache->get('k1'));
        self::assertSame(1, $cache->size());
    }

    public function testOverwritingAKeyRefreshesItWithoutGrowing(): void
    {
        $cache = InMemoryPosterCache::new();
        $cache->set('k1', 'first');
        $cache->set('k1', 'second');

        self::assertSame('second', $cache->get('k1'));
        self::assertSame(1, $cache->size());
    }

    public function testFillingPastCapacityShedsTheOldestHalf(): void
    {
        $cache = InMemoryPosterCache::new(4);
        $cache->set('k1', 'v1');
        $cache->set('k2', 'v2');
        $cache->set('k3', 'v3');
        $cache->set('k4', 'v4');
        $cache->set('k5', 'v5');

        self::assertNull($cache->get('k1'), 'oldest entries must be the ones forgotten');
        self::assertNull($cache->get('k2'));
        self::assertSame('v3', $cache->get('k3'));
        self::assertSame('v4', $cache->get('k4'));
        self::assertSame('v5', $cache->get('k5'));
        self::assertSame(3, $cache->size());
    }

    public function testClearReportsWhatItHeldThenEmpties(): void
    {
        $cache = InMemoryPosterCache::new();
        $cache->set('k1', 'v1');
        $cache->set('k2', 'v2');

        self::assertSame(2, $cache->clear());
        self::assertSame(0, $cache->size());
        self::assertNull($cache->get('k1'));
    }
}

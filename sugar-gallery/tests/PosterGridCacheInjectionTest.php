<?php

declare(strict_types=1);

namespace SugarCraft\Gallery\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Gallery\PosterCache;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;

/**
 * The injection door for P3-13b: withCache() routes the grid's box memo
 * through a caller-owned store, and the absent path keeps the process-wide
 * statics byte-for-byte.
 */
final class PosterGridCacheInjectionTest extends TestCase
{
    /**
     * A recording store: every get/set key is logged, values live in a plain
     * array. Anonymous on purpose — a second named class in a test file
     * trips the PSR-4 autoload expectations of the suite.
     */
    private function cacheSpy(): PosterCache
    {
        return new class implements PosterCache {
            /** @var list<string> */
            public array $gets = [];
            /** @var list<string> */
            public array $sets = [];
            /** @var array<string,string> */
            public array $store = [];

            public function get(string $key): ?string
            {
                $this->gets[] = $key;
                return $this->store[$key] ?? null;
            }

            public function set(string $key, string $value): void
            {
                $this->sets[] = $key;
                $this->store[$key] = $value;
            }

            public function clear(): int
            {
                $held = count($this->store);
                $this->store = [];
                return $held;
            }
        };
    }

    private function injectionFixture(?PosterCache $cache): PosterGrid
    {
        $cards = [];
        for ($i = 0; $i < 4; $i++) {
            $cards[$i] = PosterCard::new((string) $i, 'Item ' . $i);
        }
        $grid = PosterGrid::new(10, 3, 2, 1)
            ->withViewport(48, 18)
            ->withReset(4)
            ->withItems($cards);
        return $cache === null ? $grid : $grid->withCache($cache);
    }

    public function testInjectedRenderBytesMatchTheDefaultPath(): void
    {
        $plain = $this->injectionFixture(null)->render();
        $spy = $this->cacheSpy();
        $injected = $this->injectionFixture($spy)->render();

        self::assertSame($plain, $injected, 'a cold injected cache must answer exactly what the static path answers');
    }

    public function testColdRenderWarmsTheInjection(): void
    {
        $spy = $this->cacheSpy();
        $this->injectionFixture($spy)->render();

        self::assertNotEmpty($spy->sets, 'box misses must be written back through the injected store');
        $distinct = array_values(array_unique($spy->sets));
        self::assertNotEmpty($distinct);
        foreach ($distinct as $key) {
            self::assertArrayHasKey($key, $spy->store);
        }
    }

    public function testAPoisonedInjectedKeyProvesTheGridReadsTheInjection(): void
    {
        $spy = $this->cacheSpy();
        $grid = $this->injectionFixture($spy);
        $grid->render();

        $key = $spy->sets[0];
        $spy->store[$key] = 'INJECTEDHIT';
        $spy->gets = [];

        $second = $grid->render();

        self::assertStringContainsString('INJECTEDHIT', $second, 'the injected get side must be consulted before any refit');
        self::assertContains($key, $spy->gets, 'the poisoned key must have been asked of the injection');
    }

    public function testWithCacheNullRestoresTheDefaultPath(): void
    {
        $spy = $this->cacheSpy();
        $plain = $this->injectionFixture(null)->render();
        $released = $this->injectionFixture($spy)->withCache(null)->render();

        self::assertSame($plain, $released);
    }

    /**
     * sugar-gallery-023 / sg-S15 (dated 2026-12-20): the door's coverage claim
     * is the boxed cells, and the card's fitted-body memo stays ambient. Three
     * legs, in the order the caveat sells them — the store only ever holds a
     * boxed cell (cellHeight lines, where a fitted body is posterHeight, so a
     * body row provably never travels here); a render through a wired cache
     * still warms the ambient memo; and swapping the cache between two frames
     * re-warms that memo through the fresh empty store while answering
     * byte-identically, so the swap neither governs the memo nor serves a
     * stale row through it.
     */
    public function testTheInjectedCacheNeverGovernsTheCardFitMemo(): void
    {
        $first = $this->cacheSpy();
        $grid = $this->injectionFixture($first);

        PosterCard::clearFitCache();
        $frameOne = $grid->render();

        self::assertGreaterThan(
            0,
            PosterCard::clearFitCache(),
            'a render through a wired cache must still warm the ambient card fit memo'
        );

        self::assertNotEmpty($first->store, 'the box door must have been warmed');
        foreach ($first->store as $key => $boxed) {
            self::assertSame(
                $grid->cellHeight(),
                count(explode("\n", $boxed)),
                'the door carries boxed cells only — nothing under key ' . $key . ' is one'
            );
        }

        $second = $this->cacheSpy();
        $frameTwo = $grid->withCache($second)->render();

        self::assertNotEmpty($second->sets, 'an empty replacement store must be re-warmed through the door');
        self::assertGreaterThan(
            0,
            PosterCard::clearFitCache(),
            'the swap must not reach the ambient fit memo — the refit lands outside the new store'
        );
        self::assertSame($frameOne, $frameTwo, 'a cache swap must never change a rendered byte');
    }

    public function testNavigationClonesCarryTheInjection(): void
    {
        $spy = $this->cacheSpy();
        $grid = $this->injectionFixture($spy);
        $down = $grid->down();

        $down->render();

        self::assertNotEmpty($spy->gets, 'a cloned grid must keep routing through the same injected store');
    }
}

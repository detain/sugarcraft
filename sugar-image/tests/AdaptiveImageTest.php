<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Image\AdaptiveImage;
use SugarCraft\Image\AsyncRenderer;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Mosaic;
use SugarCraft\Image\PrecomputedImage;

final class AdaptiveImageTest extends TestCase
{
    /**
     * A counting async backend: every renderAsync() call bumps the encode
     * counter and hands back a Deferred the test settles by hand, so the
     * cohort overlap is fully deterministic (no loop timing involved).
     */
    private function countingRenderer(): AsyncRenderer
    {
        return new class implements AsyncRenderer {
            public int $encodes = 0;

            /** @var list<Deferred> */
            public array $deferreds = [];

            public function renderAsync(ImageSource $image, int $width, int $height): PromiseInterface
            {
                $this->encodes++;

                $deferred = new Deferred();
                $this->deferreds[] = $deferred;

                return $deferred->promise();
            }
        };
    }

    /**
     * Drive the loop until the promise settles; returns both settle slots
     * so rejection paths assert without expectException() swallowing the
     * follow-up statements.
     *
     * @return array{value: ?string, error: ?\Throwable}
     */
    private function awaitSettled(PromiseInterface $promise): array
    {
        $settled = ['value' => null, 'error' => null];

        $promise->then(
            function (?string $bytes) use (&$settled): void {
                $settled['value'] = $bytes;
                Loop::stop();
            },
            function (\Throwable $e) use (&$settled): void {
                $settled['error'] = $e;
                Loop::stop();
            },
        );

        Loop::run();

        return $settled;
    }

    public function testConcurrentRenderAsyncDedupesToOneEncode(): void
    {
        // Finding sugar-image-082: N concurrent same-WxH renderAsync() calls
        // each kicked a FULL async encode (unbounded fan-out). With the
        // pending-promise memo the first call owns the encode and every
        // later call until it settles receives the SAME promise.
        $mosaic   = Mosaic::sixel();
        $image    = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        $renderer = $this->countingRenderer();

        $adaptive = (new AdaptiveImage($image, $mosaic))->withAsync($renderer);

        $p1 = $adaptive->renderAsync(4, 2);
        $p2 = $adaptive->renderAsync(4, 2);
        $p3 = $adaptive->renderAsync(4, 2);

        $this->assertSame(1, $renderer->encodes, 'the concurrent cohort kicks ONE encode');
        $this->assertSame($p1, $p2, 'the cohort shares the pending promise object');
        $this->assertSame($p1, $p3, 'the cohort shares the pending promise object');

        $renderer->deferreds[0]->resolve("\x1b[42mOK\x1b[0m");

        $this->assertSame("\x1b[42mOK\x1b[0m", $this->awaitSettled($p1)['value']);
        $this->assertSame("\x1b[42mOK\x1b[0m", $this->awaitSettled($p2)['value']);
        $this->assertSame("\x1b[42mOK\x1b[0m", $this->awaitSettled($p3)['value']);
        $this->assertSame(1, $renderer->encodes, 'the shared result costs no further encodes');
        $this->assertSame(1, $adaptive->cacheSize());

        // After settle the entry is cached, so a fresh call is a cache hit,
        // not a second encode.
        $this->assertSame(
            "\x1b[42mOK\x1b[0m",
            $this->awaitSettled($adaptive->renderAsync(4, 2))['value'],
        );
        $this->assertSame(1, $renderer->encodes);
    }

    public function testOverBudgetBlobResolvesButIsNotCached(): void
    {
        // The byte ceiling (sugar-image-082's byte-blind half): an encode
        // whose result exceeds MAX_CACHE_BYTES is delivered to the caller
        // but refused by the memo; the slot cap (maxCache) keeps bounding
        // how many entries survive, untouched.
        $mosaic   = Mosaic::sixel();
        $image    = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        $renderer = $this->countingRenderer();

        $adaptive = (new AdaptiveImage($image, $mosaic))->withAsync($renderer);

        $over = str_repeat('x', AdaptiveImage::MAX_CACHE_BYTES + 1);
        $p1   = $adaptive->renderAsync(4, 2);
        $renderer->deferreds[0]->resolve($over);

        $this->assertSame($over, $this->awaitSettled($p1)['value'], 'the caller still gets its bytes');
        $this->assertSame(0, $adaptive->cacheSize(), 'the over-budget blob is not retained');

        // Refusing the cache means the next call re-encodes...
        $p2 = $adaptive->renderAsync(4, 2);
        $this->assertSame(2, $renderer->encodes);

        // ...while an under-budget result at a different size IS retained.
        $renderer->deferreds[1]->resolve('small');
        $this->assertSame('small', $this->awaitSettled($p2)['value']);
        $this->assertSame(1, $adaptive->cacheSize(), 'under-budget blobs keep caching');

        // Boundary: exactly at the ceiling is within budget (<=), not over it.
        $p3 = $adaptive->renderAsync(8, 4);
        $renderer->deferreds[2]->resolve(str_repeat('y', AdaptiveImage::MAX_CACHE_BYTES));
        $this->awaitSettled($p3);
        $this->assertSame(2, $adaptive->cacheSize(), 'a blob at exactly the ceiling is cached');
    }

    public function testEvictionMidEncodeResurrectionSemanticsUnchanged(): void
        // Preservation pin (DATA verified-sound list): an entry evicted
        // while its encode is in flight is still resurrected by the resolve
        // handler, which re-stores it and re-trims via touchLru — bounds
        // hold, churn only. This test documents that si-S12 did NOT change
        // that behaviour.
    {
        $mosaic   = Mosaic::sixel();
        $image    = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        $renderer = $this->countingRenderer();

        $adaptive = (new AdaptiveImage($image, $mosaic, maxCache: 1))->withAsync($renderer);

        $pending = $adaptive->renderAsync(4, 2);   // encode A in flight
        $adaptive->render(8, 4);                     // sync B takes the one slot
        $this->assertSame(1, $adaptive->cacheSize());

        $renderer->deferreds[0]->resolve('A-bytes');
        $this->assertSame('A-bytes', $this->awaitSettled($pending)['value']);

        // A resurrects into the memo and touchLru re-trims: the slot cap
        // still holds and B is the casualty.
        $this->assertSame(1, $adaptive->cacheSize());
        $this->assertSame('A-bytes', $adaptive->render(4, 2), 'the resurrected entry serves from the memo');
        $this->assertSame(1, $renderer->encodes, 'and it needs no re-encode');
    }

    public function testRejectedEncodeClearsPendingSoTheNextCallReEncodes(): void
    {
        // The memo slot must not outlive a failed encode: without the
        // rejection-arm cleanup every later call at that size would be
        // pinned to the stale rejected promise.
        $mosaic   = Mosaic::sixel();
        $image    = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        $renderer = $this->countingRenderer();

        $adaptive = (new AdaptiveImage($image, $mosaic))->withAsync($renderer);

        $p1   = $adaptive->renderAsync(4, 2);
        $boom = new \RuntimeException('encode died');
        $renderer->deferreds[0]->reject($boom);

        $settled = $this->awaitSettled($p1);
        $this->assertSame($boom, $settled['error']);
        $this->assertSame(0, $adaptive->cacheSize());

        $p2 = $adaptive->renderAsync(4, 2);
        $this->assertSame(2, $renderer->encodes, 'the failed key kicks a fresh encode');
        $renderer->deferreds[1]->resolve('retry');
        $this->assertSame('retry', $this->awaitSettled($p2)['value']);
        $this->assertSame(1, $adaptive->cacheSize());
    }

    public function testMaxCacheBelowOneBehavesAsOne(): void
    {
        $mosaic = Mosaic::sixel();
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        // Degenerate capacities used to evict whatever render() had just
        // stored — the memo silently did nothing on every redraw
        // (lane p2, N3).
        foreach ([0, -3] as $cap) {
            $adaptive = new AdaptiveImage($image, $mosaic, $cap);

            $first = $adaptive->render(4, 2);
            $this->assertSame(1, $adaptive->cacheSize(), "maxCache {$cap} clamps to 1");
            $this->assertSame($first, $adaptive->render(4, 2), 'the entry survives to serve a hit');

            // A one-slot cache is still an LRU: a second size displaces it.
            $adaptive->render(8, 4);
            $this->assertSame(1, $adaptive->cacheSize());
        }
    }

    public function testRenderCachesResult(): void
    {
        $mosaic = Mosaic::sixel();
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $adaptive = new AdaptiveImage($image, $mosaic);

        $first = $adaptive->render(4, 2);
        $this->assertNotEmpty($first);

        // Second render of same size should hit cache.
        $second = $adaptive->render(4, 2);
        $this->assertSame($first, $second);
    }

    public function testCacheIsSizeKeyed(): void
    {
        $mosaic = new Mosaic(
            new \SugarCraft\Image\Renderer\HalfBlockRenderer(),
            \SugarCraft\Image\Capability::universal(),
            null,
            null,
            null,
        );
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $adaptive = new AdaptiveImage($image, $mosaic, maxCache: 4);

        $out4x2 = $adaptive->render(4, 2);
        $out8x4 = $adaptive->render(8, 4);
        $out4x2Again = $adaptive->render(4, 2);

        // Different sizes must produce different output.
        $this->assertNotSame($out4x2, $out8x4);
        // Same size as before must return identical bytes (from cache).
        $this->assertSame($out4x2, $out4x2Again);
    }

    public function testLruEviction(): void
    {
        $mosaic = Mosaic::sixel();
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        // maxCache = 2
        $adaptive = new AdaptiveImage($image, $mosaic, maxCache: 2);

        $adaptive->render(1, 1);
        $adaptive->render(2, 1);
        $adaptive->render(3, 1);

        // Cache should have evicted the oldest entry (1x1).
        $this->assertSame(2, $adaptive->cacheSize());
    }

    public function testLruPromotesRecentAccess(): void
    {
        $mosaic = Mosaic::sixel();
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        // maxCache = 2
        $adaptive = new AdaptiveImage($image, $mosaic, maxCache: 2);

        $adaptive->render(1, 1);
        $adaptive->render(2, 1);

        // Touch 1x1 again — it becomes most recent.
        $adaptive->render(1, 1);

        // Now render a new entry (3x1) — should evict 2x1, not 1x1.
        $adaptive->render(3, 1);

        $this->assertSame(2, $adaptive->cacheSize());
        // 1x1 should still be cached (was touched more recently).
        $out1x1 = $adaptive->render(1, 1);
        $this->assertNotEmpty($out1x1);
    }

    public function testClearCache(): void
    {
        $mosaic = Mosaic::sixel();
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $adaptive = new AdaptiveImage($image, $mosaic, maxCache: 4);

        $adaptive->render(4, 2);
        $adaptive->render(8, 4);
        $this->assertSame(2, $adaptive->cacheSize());

        $adaptive->clearCache();
        $this->assertSame(0, $adaptive->cacheSize());
    }

    public function testPrecomputeReturnsPrecomputedImage(): void
    {
        $mosaic = Mosaic::sixel();
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $pre = $mosaic->precompute($image, 8, 4);

        $this->assertInstanceOf(PrecomputedImage::class, $pre);
        $this->assertSame(8, $pre->cellWidth());
        $this->assertSame(4, $pre->cellHeight());
        $this->assertNotEmpty($pre->bytes());
    }

    public function testPrecomputeIsCached(): void
    {
        $mosaic = Mosaic::sixel();
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $pre1 = $mosaic->precompute($image, 8, 4);
        $pre2 = $mosaic->precompute($image, 8, 4);

        // Same size should hit cache — same object instance or same bytes.
        $this->assertSame($pre1->bytes(), $pre2->bytes());
    }

    public function testAdaptiveFromMosaic(): void
    {
        $mosaic = Mosaic::sixel()->withScale(\SugarCraft\Image\Scale::Crop);
        $image  = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $adaptive = $mosaic->adaptive($image);
        $this->assertInstanceOf(AdaptiveImage::class, $adaptive);

        $bytes = $adaptive->render(8, 4);
        $this->assertNotEmpty($bytes);
    }
}

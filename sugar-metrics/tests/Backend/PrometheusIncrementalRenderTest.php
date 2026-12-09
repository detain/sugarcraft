<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests\Backend;

use PHPUnit\Framework\TestCase;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Descriptor;

/**
 * P3-6 incremental Prometheus: the exposition render is cached per series
 * and only dirty-or-never-rendered series re-encode; exposition() is the
 * pure scrape surface sharing flush()'s builder; a failed publish keeps the
 * dirty state so the next flush retries instead of gating on a stale file.
 */
final class PrometheusIncrementalRenderTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir  = sys_get_temp_dir() . '/p6-prom-' . getmypid() . '-' . uniqid('t', true);
        $this->path = $this->dir . '/metrics.prom';
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $leftover) {
            @chmod($this->dir, 0700);
            @unlink($leftover);
        }
        @rmdir($this->dir);
    }

    /**
     * @return array<string,string>
     */
    private function renderCacheOf(PrometheusFileBackend $b): array
    {
        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'renderCache');

        return $prop->getValue($b);
    }

    public function testExpositionIsPureAndPublishesTheSameBytes(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->describe(new Descriptor('hits', 'Total hits', 'counter'));
        $b->counter('hits', 3.0, ['route' => 'a']);
        $b->gauge('temp', 21.5);
        $b->histogram('lat', 0.4);

        $scrape = $b->exposition();
        self::assertFileDoesNotExist($this->path, 'exposition() must not touch the file surface');

        $b->flush();
        self::assertSame($scrape, (string) file_get_contents($this->path), 'scrape and publish share one builder');
    }

    public function testExpositionDoesNotConsumeDirtyState(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->counter('jobs', 1.0);
        $b->exposition(); // a scrape must not mark the file as written
        $b->flush();
        self::assertStringContainsString('jobs 1', (string) file_get_contents($this->path));
    }

    public function testCleanScrapesAreByteStableAndServeFromTheCache(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->counter('hits', 1.0);
        $b->flush();
        $first = $b->exposition();
        self::assertCount(1, $this->renderCacheOf($b));
        self::assertSame($first, $b->exposition());
    }

    public function testCachedBytesAreLoadBearingAndDirtySeriesReencodes(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->counter('keep', 1.0);
        $b->counter('move', 1.0);
        $b->flush();

        $counters = (new \ReflectionProperty(PrometheusFileBackend::class, 'counters'))->getValue($b);
        $keepKey  = null;
        foreach (array_keys($counters) as $key) {
            if (str_starts_with((string) $key, 'keep')) {
                $keepKey = (string) $key;
            }
        }
        self::assertNotNull($keepKey, 'the keep series must be accumulated');

        // Poison the cache for the CLEAN series only. If the render re-
        // encoded keep from the accumulator, the poison would be overwritten
        // and invisible; if the render ignored the cache, the poison could
        // not reach the file either way. Its presence proves the cache is
        // consulted for unchanged series.
        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'renderCache');
        $cache                  = $prop->getValue($b);
        $cache[$keepKey]        = "KEEP-FROM-CACHE 1\n";
        $prop->setValue($b, $cache);

        $b->counter('move', 2.0); // dirties only the OTHER series
        $b->flush();
        $content = (string) file_get_contents($this->path);
        self::assertStringContainsString('KEEP-FROM-CACHE', $content, 'the clean series rode cached bytes');
        self::assertStringNotContainsString("keep 1\n", $content);
        self::assertStringContainsString('move 3', $content, 'the dirty series re-encoded (counter totals 1+2)');

        // Now dirty the keep series: the poisoned entry must be replaced.
        $b->counter('keep', 5.0);
        $b->flush();
        $content = (string) file_get_contents($this->path);
        self::assertStringNotContainsString('KEEP-FROM-CACHE', $content, 'a dirty series never reuses stale bytes');
        self::assertStringContainsString('keep 6', $content, 'keep re-encoded (counter totals 1+5)');
    }

    public function testRemoveDropsTheRenderCacheEntry(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->counter('gone', 1.0);
        $b->flush();
        self::assertCount(1, $this->renderCacheOf($b));

        $b->remove('gone');
        self::assertSame([], $this->renderCacheOf($b), 'remove() must not leak cached bytes');
        $b->flush();
        self::assertStringNotContainsString('gone', (string) file_get_contents($this->path));
    }

    public function testEvictionDropsTheRenderCacheEntry(): void
    {
        // One family, three label sets: the cap is per family, so the third
        // series evicts the first (FIFO).
        $b = new PrometheusFileBackend($this->path, maxSeriesPerFamily: 2);
        $b->counter('dup', 1.0, ['i' => '1']);
        $b->counter('dup', 1.0, ['i' => '2']);
        $b->flush();
        self::assertCount(2, $this->renderCacheOf($b));

        $b->counter('dup', 1.0, ['i' => '3']); // evicts the i=1 series
        $b->flush();
        $cache = $this->renderCacheOf($b);
        self::assertCount(2, $cache, 'the evicted series must leave no cached bytes behind');
        $content = (string) file_get_contents($this->path);
        self::assertStringNotContainsString('i="1"', $content);
        self::assertStringContainsString('i="3"', $content);
    }

    public function testClearEmptiesTheRenderCache(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->counter('x', 1.0);
        $b->flush();
        self::assertNotEmpty($this->renderCacheOf($b));
        $b->clear();
        self::assertSame([], $this->renderCacheOf($b));
    }

    public function testFailedPublishKeepsDirtyStateSoTheNextFlushRetries(): void
    {
        // P3-6: the dirty reset moved to AFTER the rename succeeds. With the
        // old pre-write reset, this sequence stranded 'post' out of the file
        // forever: the failed flush cleared the flags, so the next flush
        // gated on a clean state over the stale (pre-only) published file.
        $b = new PrometheusFileBackend($this->path);
        $b->counter('pre', 1.0);
        $b->flush();

        $b->counter('post', 1.0);
        @chmod($this->dir, 0500); // unwritable parent: staging fopen is refused
        $refused = false;
        try {
            $b->flush();
        } catch (\RuntimeException) {
            $refused = true; // the documented cannot_open door
        } finally {
            @chmod($this->dir, 0700);
        }
        self::assertTrue($refused, 'a flush into an unwritable parent must refuse loudly');

        $b->flush(); // the retry republishes the FULL state
        $content = (string) file_get_contents($this->path);
        self::assertStringContainsString('pre 1', $content);
        self::assertStringContainsString('post 1', $content, 'a failed publish must not strand the dirty series');
    }
}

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

    /**
     * @return array<string,array{0:string,1:string}>
     */
    private function splitMemoOf(PrometheusFileBackend $b): array
    {
        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'splitMemo');

        return $prop->getValue($b);
    }

    private function structureVersionOf(PrometheusFileBackend $b): int
    {
        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'structureVersion');

        return $prop->getValue($b);
    }

    private function validatedVersionOf(PrometheusFileBackend $b): int
    {
        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'validatedVersion');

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

    /**
     * sugar-metrics-014: the identity pass is a pure function of the store's
     * structure, so a completed render stamps the structure it proved and a
     * later value-only publish re-walks no identities at all.
     */
    public function testValueOnlyPublishLeavesTheStampedStructureAlone(): void
    {
        $b = new PrometheusFileBackend($this->path);
        for ($i = 0; $i < 20; $i++) {
            $b->counter('hits', 1.0, ['i' => (string) $i]);
        }
        $b->flush(); // render #1: the full integrity pass runs and stamps

        $stamped = $this->structureVersionOf($b);
        self::assertSame(
            $stamped,
            $this->validatedVersionOf($b),
            'a completed render must stamp the structure it proved'
        );

        $b->counter('hits', 1.0, ['i' => '0']); // value-only: no new key
        self::assertSame(
            $stamped,
            $this->structureVersionOf($b),
            'a value-only emit must not advance the structure version'
        );
        $b->flush();
        self::assertSame(
            $stamped,
            $this->validatedVersionOf($b),
            'the gate stays shut across a value-only publish'
        );

        $b->gauge('fresh', 1.0); // structural: a new series
        self::assertSame(
            $stamped + 1,
            $this->structureVersionOf($b),
            'a new series must re-open the identity gate'
        );
        $b->flush();
        self::assertSame(
            $stamped + 1,
            $this->validatedVersionOf($b),
            'the render that rebuilt identity re-stamped the structure'
        );
    }

    /**
     * sugar-metrics-014: skipping the rebuild is only sound if the skipped
     * refusals stay reachable. A declaration added AFTER a validated render
     * contradicts the kind the data carries; the structure moved, so the pass
     * runs again — and a render that throws must not stamp anything clean.
     */
    public function testStructuralChangeReopensTheGateAndARefusalNeverStampsItClean(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->counter('lat', 3.0);
        self::assertStringContainsString('# TYPE lat counter', $b->exposition());

        $b->describe(new Descriptor('lat', 'Latency', 'histogram'));
        foreach ([1, 2] as $attempt) {
            try {
                $b->exposition();
                self::fail("attempt {$attempt}: a mistyped ledger must keep refusing");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('cannot carry two kinds', $e->getMessage());
            }
        }
        self::assertNotSame(
            $this->structureVersionOf($b),
            $this->validatedVersionOf($b),
            'a refused render must leave the structure unvalidated'
        );
    }

    /**
     * sugar-metrics-014: the split memo rides the store, so it must be
     * reclaimed with its series — a leak would grow one entry per
     * evicted/removed key for the life of the process.
     */
    public function testSplitMemoIsReclaimedWithItsSeries(): void
    {
        $b = new PrometheusFileBackend($this->path, maxSeriesPerFamily: 2);
        $b->counter('dup', 1.0, ['i' => '1']);
        $b->counter('dup', 1.0, ['i' => '2']);
        $b->flush();
        self::assertCount(2, $this->splitMemoOf($b));

        $b->counter('dup', 1.0, ['i' => '3']); // FIFO-evicts i=1
        $memo = $this->splitMemoOf($b);
        self::assertCount(2, $memo, 'the evicted series must leave no split entry behind');

        $b->remove('dup', ['i' => '2']);
        self::assertCount(1, $this->splitMemoOf($b), 'remove() must not leak a split entry');

        $b->clear();
        self::assertSame([], $this->splitMemoOf($b));
    }

    /**
     * sugar-metrics-014: the store memo is a cache of a pure fold, never the
     * source of the split — the emit loops keep their splitKey fallback. Forget
     * one memo entry (the shape the kind-blind family index produces when it
     * evicts a sibling kind's key) and the exposition must still render the
     * same bytes with the gate shut.
     */
    public function testMissingSplitMemoEntryFallsBackToTheColdSplit(): void
    {
        $b = new PrometheusFileBackend($this->path);
        $b->counter('hits', 1.0, ['r' => 'a']);
        $b->gauge('temp', 2.5);
        $b->flush();
        $before = $b->exposition();

        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'splitMemo');
        $memo = $prop->getValue($b);
        unset($memo[array_key_first($memo)]);
        $prop->setValue($b, $memo);

        self::assertSame(
            $this->structureVersionOf($b),
            $this->validatedVersionOf($b),
            'the structure is unchanged, so the identity gate stays shut'
        );
        self::assertSame($before, $b->exposition(), 'a lost memo entry must fall back to splitKey');
    }

    /**
     * sugar-metrics-044: the residue glob is a directory scan and a candidate
     * ages only past the grace window, so it fires at first publish and on a
     * cadence instead of inside every dirty flush — while still catching the
     * planted residue the old per-flush sweep caught.
     */
    public function testResidueSweepFiresAtFirstPublishAndIsCadenceGated(): void
    {
        $cadence = (new \ReflectionClass(PrometheusFileBackend::class))
            ->getConstant('RESIDUE_SWEEP_SECONDS');
        self::assertIsInt($cadence);

        $b = new PrometheusFileBackend($this->path);
        $b->counter('hits', 1.0);
        $b->flush(); // first publish: sweeps, and stamps the sweep time

        $stale = $this->path . '.4242-99.tmp';
        self::assertIsInt(file_put_contents($stale, 'planted'));
        self::assertTrue(touch($stale, time() - 7200));

        $b->counter('hits', 1.0);
        $b->flush(); // inside the cadence window: no directory scan
        self::assertFileExists(
            $stale,
            'a publish inside the sweep cadence must not re-scan the data directory'
        );

        // Age the last sweep past the cadence: the next publish reclaims.
        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'lastResidueSweepAt');
        $prop->setValue($b, $prop->getValue($b) - $cadence);
        $b->counter('hits', 1.0);
        $b->flush();
        self::assertFileDoesNotExist(
            $stale,
            'the cadence-gated sweep must still catch residue past the grace window'
        );
    }
}

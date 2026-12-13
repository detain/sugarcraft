<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Metrics\Backend\InMemoryBackend;
use SugarCraft\Metrics\Backend\JsonStreamBackend;
use SugarCraft\Metrics\Backend\MultiBackend;
use SugarCraft\Metrics\Backend\MultiBackendException;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Backend\StatsdBackend;
use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Instrument\AsyncCounter;
use SugarCraft\Metrics\Instrument\AsyncGauge;
use SugarCraft\Metrics\Instrument\Counter;
use SugarCraft\Metrics\Instrument\Gauge;
use SugarCraft\Metrics\Instrument\Histogram;
use SugarCraft\Metrics\Instrument\UpDownCounter;
use SugarCraft\Metrics\Middleware\SessionMetrics;
use SugarCraft\Metrics\Registry;
use SugarCraft\Metrics\Util;

/**
 * Pins for the 2026-11 review remediation (lib-reviews-1102/sugar-metrics):
 * wire-forgery vectors, exposition-integrity guards, cardinality doors,
 * loud-failure modes, and the instrument/merge semantics the review asked
 * to see byte-verified.
 */
final class ReviewFixPinsTest extends TestCase
{
    // ---------------------------------------------------------------- StatsD

    public function testCommaInTagValueCannotForgeASecondPair(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b    = new StatsdBackend(existingSocket: $sock);
        $b->counter('hits', 1.0, ['env' => 'prod,evil:victim']);
        $b->flush(); // P3-6 drain before the read
        rewind($sock);
        $payload = (string) stream_get_contents($sock);
        fclose($sock);

        // Byte-exact: the comma is flattened, so the tags segment holds ONE
        // pair; `evil:victim` can never parse as a second key:value pair.
        $this->assertSame('hits:1|c|#env:prod_evil:victim', $payload);
        $this->assertSame(2, substr_count($payload, '|'));
    }

    public function testSpaceInTagValueCannotForgeASecondPair(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b    = new StatsdBackend(existingSocket: $sock);
        $b->counter('hits', 1.0, ['env' => 'prod evil:victim']);
        $b->flush(); // P3-6 drain before the read
        rewind($sock);
        $payload = (string) stream_get_contents($sock);
        fclose($sock);
        $this->assertSame('hits:1|c|#env:prod_evil:victim', $payload);
    }

    public function testNameColonIsFlattenedWhileValueColonSurvives(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b    = new StatsdBackend(existingSocket: $sock);
        $b->counter('a:b', 1.0, ['route' => '/x:y']);
        $b->flush(); // P3-6 drain before the read
        rewind($sock);
        $payload = (string) stream_get_contents($sock);
        fclose($sock);

        // Names are colon-free (metrics20-style ambiguity), tag VALUES may
        // keep colons because the pair structure is byte-guaranteed.
        $this->assertSame('a_b:1|c|#route:/x:y', $payload);
    }

    public function testUtf8MultibytePayloadIsNotShreddedByTheC1Sweep(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b    = new StatsdBackend(existingSocket: $sock);
        $b->counter('hits', 1.0, ['label' => 'a😀b']);
        $b->flush(); // P3-6 drain before the read
        rewind($sock);
        $payload = (string) stream_get_contents($sock);
        fclose($sock);
        $this->assertStringContainsString('label:a😀b', $payload);
    }

    public function testLoudModeRefusesAWriteToAReadonlySocket(): void
    {
        $sock = fopen('php://memory', 'r'); // writable=false: fwrite returns false
        $b    = new StatsdBackend(existingSocket: $sock, failSilently: false);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('write to resource#');
            // P3-6: a single packed line stays pending until a drain point —
            // flush() is where the refusing write actually happens.
            $b->counter('hits', 1.0);
            $b->flush();
        } finally {
            fclose($sock);
        }
    }

    // ------------------------------------------------- packed wire (P3-6)

    public function testLinesPackIntoOneWriteUntilTheBound(): void
    {
        // 'a:1|c' … each line is 5 bytes; a join costs one separator byte, so
        // the running pack is 5 → 11 → 17 → 23 and the fourth line crosses
        // the bound of 20. Separate writes GLUE on the wire; only lines inside
        // ONE pack carry newline separators.
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 20);
        $b->counter('a', 1.0);   // pack: [a] 5 bytes
        $b->gauge('b', 1.0);     // join: 5+1+5 = 11 ≤ 20 — one pack, nothing written yet
        $b->counter('c', 1.0);   // join: 11+1+5 = 17 ≤ 20 — still pending
        $this->assertSame(0, ftell($sock), 'a pack under the bound has not been written');
        $b->counter('d', 1.0);   // 17+1+5 = 23 > 20 → drains the trio, then packs [d]
        $this->assertSame(17, ftell($sock), 'the drain wrote the joined trio and nothing of the tail');
        $b->flush();             // drains the tail alone (glued, no separator)
        rewind($sock);
        $this->assertSame("a:1|c\nb:1|g\nc:1|cd:1|c", (string) stream_get_contents($sock));
        fclose($sock);
    }

    public function testPackedPayloadIsNewlineJoinedSingleWrite(): void
    {
        // The keystone byte-pin of P3-6: three short metrics ride ONE write
        // as 'a\nb\nc' (no trailing newline), not three writes.
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 1420);
        $b->counter('hits', 1.0);
        $b->gauge('q', 7.0);
        $b->histogram('lat', 0.5);
        $b->flush();
        rewind($sock);
        $this->assertSame("hits:1|c\nq:7|g\nlat:0.5|h", (string) stream_get_contents($sock));
        fclose($sock);
    }

    public function testSingleLineWithinBoundCarriesNoNewlineFraming(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock);
        $b->counter('hits', 1.0);
        $b->flush();
        rewind($sock);
        $this->assertSame('hits:1|c', (string) stream_get_contents($sock));
        fclose($sock);
    }

    public function testZeroBoundRestoresOneLinePerWrite(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 0);
        $b->counter('a', 1.0);
        $b->gauge('b', 2.0);
        rewind($sock);
        $this->assertSame('a:1|cb:2|g', (string) stream_get_contents($sock), 'legacy shape: writes glue, no newline framing');
        fclose($sock);
    }

    public function testCapacityLawNothingLostNoLineStraddlesWrites(): void
    {
        // 20 lines with a 4-byte pack: EVERY line is over the bound, so each
        // rides alone (the law: nothing lost, nothing halved, one line per
        // write when no join fits). Separate writes GLUE on the wire — the
        // newline separator exists only INSIDE a pack, so a glued payload of
        // lone lines carries no newlines at all and every metric appears
        // exactly once, whole.
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 4);
        $seen = [];
        for ($i = 0; $i < 20; $i++) {
            $name = 'n' . $i;
            $seen[] = $name . ':1|c';
            $b->counter($name, 1.0);
        }
        $b->flush();
        rewind($sock);
        $bytes = (string) stream_get_contents($sock);
        fclose($sock);
        $this->assertSame(implode('', $seen), $bytes, 'every metric rides exactly once, whole, glued');
        $this->assertSame(0, substr_count($bytes, "\n"), 'no pack ever formed, so no join byte exists');
    }

    public function testOversizedLineRidesAlonePastEvenTheTightestBound(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 4);
        $b->counter('a', 1.0); // 5 bytes > bound → rides alone, never truncated
        $b->counter('b', 1.0); // same → alone too
        $b->flush();
        rewind($sock);
        $this->assertSame('a:1|cb:1|c', (string) stream_get_contents($sock), 'two lone writes glue; a join separator only exists inside a pack');
        fclose($sock);
    }

    public function testFlushDrainsTheTailAndClearsThePack(): void
    {
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 1420);
        $b->counter('a', 1.0);
        $b->flush();
        $pack = (new \ReflectionProperty(StatsdBackend::class, 'pack'))->getValue($b);
        $this->assertSame([], $pack);
        rewind($sock);
        $this->assertSame('a:1|c', (string) stream_get_contents($sock));
        $b->flush(); // second flush on an empty pack writes nothing
        $this->assertSame(5, ftell($sock), 'the empty flush added no bytes (a:1|c is 5)');
        fclose($sock);
    }

    public function testClearDiscardsThePendingPack(): void
    {
        // P3-6 contract: clear() drops built-but-unwritten lines.
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 1420);
        $b->counter('a', 1.0);
        $this->assertSame(0, ftell($sock), 'nothing rides the wire before the drain point');
        $b->clear();
        $pack = (new \ReflectionProperty(StatsdBackend::class, 'pack'))->getValue($b);
        $this->assertSame([], $pack);
        $b->flush(); // the discarded line never wakes up
        $this->assertSame(0, ftell($sock));
        fclose($sock);
    }

    public function testDestructorDrainsQuietly(): void
    {
        // A dying backend flushes its pending pack best-effort (silent
        // posture — the loud throw cannot honor destructor semantics).
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock);
        $b->counter('last', 1.0);
        unset($b);
        rewind($sock);
        $this->assertSame('last:1|c', (string) stream_get_contents($sock));
        fclose($sock);
    }

    public function testLoudModeRefusesAPackedWriteToAReadonlySocket(): void
    {
        $sock = fopen('php://memory', 'r');
        $b = new StatsdBackend(existingSocket: $sock, failSilently: false, maxPacketBytes: 1420);
        $b->counter('a', 1.0);
        $b->counter('b', 1.0);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('write to resource#');
            $b->flush();
        } finally {
            fclose($sock);
        }
    }

    public function testSilentModeDropsAPackedWriteQuietly(): void
    {
        $sock = fopen('php://memory', 'r');
        $b = new StatsdBackend(existingSocket: $sock, failSilently: true, maxPacketBytes: 1420);
        $b->counter('a', 1.0);
        $b->flush(); // must not throw
        $this->assertTrue(true);
        fclose($sock);
    }

    public function testLoudBoundDrainRefusesWhileTailStillPending(): void
    {
        // The bound drain happens mid-emit (not at flush): loud mode raises
        // from the emit call itself once the pack crosses the bound. Bound 10:
        // 'a:1|c' (5) stays pending; 'b:1|g' (5) needs 5+1+5=11 > 10, so the
        // drain of [a] throws from INSIDE gauge() before [b] is ever packed.
        $sock = fopen('php://memory', 'r');
        $b = new StatsdBackend(existingSocket: $sock, failSilently: false, maxPacketBytes: 10);
        $b->counter('a', 1.0); // pending: nothing has touched the socket yet
        $this->assertSame(0, ftell($sock), 'the first line rides the pack, not the wire');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('write to resource#');
            $b->gauge('b', 1.0); // the bound drain throws from the emit call
        } finally {
            fclose($sock);
        }
    }

    public function testNegativePackCeilingRefusedAtTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be negative');
        new StatsdBackend(maxPacketBytes: -1);
    }

    public function testFactoryCarriesThePackCeiling(): void
    {
        $b = StatsdBackend::new(maxPacketBytes: 0);
        $bound = (new \ReflectionProperty(StatsdBackend::class, 'maxPacketBytes'))->getValue($b);
        $this->assertSame(0, $bound);
    }

    public function testSweepRunsBeforePackingSoJoiningCannotForgeALine(): void
    {
        // P3-6 soundness: the pack joins ALREADY-swept lines, so the \n it
        // introduces is structural framing the agent's line splitter honors —
        // a hostile payload can never smuggle a forged second line either
        // before or after packing.
        $sock = fopen('php://memory', 'w+');
        $b = new StatsdBackend(existingSocket: $sock, maxPacketBytes: 1420);
        $b->counter("evil\nforged", 1.0);
        $b->counter('good', 1.0);
        $b->flush();
        rewind($sock);
        $payload = (string) stream_get_contents($sock);
        fclose($sock);
        $this->assertSame("evil_forged:1|c\ngood:1|c", $payload);
        $this->assertCount(2, explode("\n", $payload), 'exactly the structural pack separator — one forged newline became a fold');
    }

    // ------------------------------------------------------------ textfile

    private function tempPromPath(): string
    {
        return sys_get_temp_dir() . '/sm-' . uniqid('', true) . '.prom';
    }

    public function testUnsortedBucketsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('strictly increasing');
        new PrometheusFileBackend($this->tempPromPath(), [2.0, 1.0]);
    }

    public function testDuplicateBucketsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PrometheusFileBackend($this->tempPromPath(), [1.0, 1.0]);
    }

    public function testNonFiniteBucketsAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PrometheusFileBackend($this->tempPromPath(), [0.5, \INF]);
    }

    public function testSeriesPerFamilyBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PrometheusFileBackend($this->tempPromPath(), null, 0);
    }

    public function testCallerSuppliedLeLabelIsRefused(): void
    {
        $b = new PrometheusFileBackend($this->tempPromPath());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('caller-supplied "le" label');
        $b->histogram('lat', 0.1, ['le' => '1']);
    }

    public function testSanitizingFoldsThatWouldCollideAreRefused(): void
    {
        $b = new PrometheusFileBackend($this->tempPromPath());
        $b->counter('a.b', 1.0);
        // 'a-b' folds to the same wire name 'a_b' — silently sharing the
        // accumulator (and then remove() wiping both) was the old defect.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sanitize to the same metric name');
        $b->counter('a-b', 1.0);
    }

    public function testFoldCollisionOnTagKeysIsRefused(): void
    {
        $b = new PrometheusFileBackend($this->tempPromPath());
        $b->counter('hits', 1.0, ['a-b' => '1']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('same metric name');
        $b->counter('hits', 1.0, ['a_b' => '1']);
    }

    public function testEvictedSeriesFreesItsCollisionSlot(): void
    {
        $b = new PrometheusFileBackend($this->tempPromPath(), [1.0], 2);
        $b->counter('hits', 1.0, ['route' => 'a.b']); // folds to a_b
        $b->counter('hits', 1.0, ['route' => 'z']);
        $b->counter('hits', 1.0, ['route' => 'y']);   // FIFO-evicts the a_b series
        // Re-using the folded name must be legal once the old series is gone.
        $b->counter('hits', 1.0, ['route' => 'a-b']);
        $this->assertTrue(true, 'no collision throw after eviction');
    }

    /**
     * sugar-metrics-058 (MET-EMITGUARD supersedes the old flush-wedge pin):
     * counter then gauge on one series used to pass every emit-time guard
     * and then wedge EVERY later flush with an unattributed
     * duplicate_series. The refusal now happens once, at the call site,
     * naming both racing kinds.
     */
    public function testSameNameAcrossKindsRefusesAtTheCallSite(): void
    {
        $path = $this->tempPromPath();
        $b    = new PrometheusFileBackend($path, [1.0]);
        $b->counter('hits', 1.0);
        $msg   = null;
        $threw = false;
        try {
            $b->gauge('hits', 2.0); // same storage key, second kind
        } catch (\RuntimeException $e) {
            $threw = true;
            $msg   = $e->getMessage();
        } finally {
            @unlink($path);
        }
        // Captured, not assert-thrown-in-try: PHPUnit fail() extends
        // RuntimeException and would be eaten by this very catch shape.
        $this->assertTrue($threw, 'cross-kind emit must refuse at the call site');
        $this->assertStringContainsString('counter', (string) $msg);
        $this->assertStringContainsString('gauge', (string) $msg);
        $this->assertStringContainsString('hits', (string) $msg);
    }

    public function testHistogramDerivedNameCollideFailsLoudAtFlush(): void
    {
        $path = $this->tempPromPath();
        $b    = new PrometheusFileBackend($path);
        $b->counter('lat_count', 1.0);
        $b->histogram('lat', 0.5); // derives a `lat_count` line for the same labels
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('duplicate series');
            $b->flush();
        } finally {
            @unlink($path);
        }
    }

    public function testControlBytesInLabelValuesAreSweptOrEscaped(): void
    {
        $path = $this->tempPromPath();
        $b    = new PrometheusFileBackend($path);
        $b->counter('hits', 1.0, ['k' => "v\x00x\ny"]);
        $b->flush();
        $contents = (string) file_get_contents($path);
        @unlink($path);

        // Spec escaping turns the newline into the two-character sequence
        // \n; the NUL byte has no spec escape so the control sweep replaces
        // it with an underscore. Raw control bytes may never appear.
        $this->assertStringNotContainsString("\x00", $contents);
        $this->assertStringContainsString('k="v_x\\ny"', $contents);
    }

    public function testSuccessfulFlushLeavesNoStagingResidue(): void
    {
        $path = $this->tempPromPath();
        $b    = new PrometheusFileBackend($path);
        $b->counter('hits', 1.0);
        $b->flush();
        $leaked  = array_merge(glob($path . '.*.tmp') ?: [], glob($path . '.tmp.*') ?: []);
        $this->assertSame([], $leaked === false ? [] : $leaked, 'staging files must not survive a flush');
        $this->assertStringContainsString('# TYPE hits counter', (string) file_get_contents($path));
        @unlink($path);
    }

    public function testDescriptorCannotClaimKeyAnEmittedSeriesAlreadyOwns(): void
    {
        // MET-DESCRIBE (001, the reported wedge): counter('a-b') owns the
        // folded key a_b on the raw-facts ledger; the descriptor path used
        // to bypass that memory entirely, so register(Descriptor('a_b',…,
        // 'gauge')) pinned `# TYPE a_b gauge` over the counter's samples.
        $path = $this->tempPromPath();
        $b    = new PrometheusFileBackend($path);
        $b->counter('a-b', 3.0);
        $conflict = null;
        try {
            $b->describe(new Descriptor('a_b', 'help', 'gauge'));
        } catch (\RuntimeException $e) {
            $conflict = $e;
        }
        self::assertNotNull($conflict, 'a descriptor folding onto an occupied emitted key must be refused');
        $this->assertStringContainsString('a-b', $conflict->getMessage());
        // Fixed point: a descriptor for the SAME raw fold identity as an
        // emitted series still registers (idempotent re-describe included).
        $b->counter('ok', 1.0);
        $b->describe(new Descriptor('ok', 'help', 'counter'));
        $b->describe(new Descriptor('ok', 'help', 'counter'));
        @unlink($path);
        $this->assertTrue(true);
    }

    public function testRemoveRefusesTwinOfDescriptorOwnedFamily(): void
    {
        // MET-DESCRIBE (001, reclaim symmetry): the fold map is consulted by
        // remove() too — a tagless remove whose name folds onto a descriptor
        // owned by a different raw name is the innocent-twin wipe, refused
        // even though nothing was ever emitted for the family.
        $path = $this->tempPromPath();
        $b    = new PrometheusFileBackend($path);
        $b->describe(new Descriptor('a_b', 'help', 'gauge'));
        $conflict = null;
        try {
            $b->remove('a-b');
        } catch (\RuntimeException $e) {
            $conflict = $e;
        }
        self::assertNotNull($conflict, 'remove() must refuse to wipe a twin family by its fold alias');
        $this->assertStringContainsString('a_b', $conflict->getMessage());
        // Control: the owning raw identity still reclaims cleanly.
        $b->remove('a_b');
        @unlink($path);
        $this->assertTrue(true);
    }

    // -------------------------------------------------------------- Registry

    public function testCardinalityLimitBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cardinalityLimit must be >= 1');
        new Registry(new InMemoryBackend(), [], 0);
    }

    public function testCardinalityLimitAccessorEchoesTheBudget(): void
    {
        $r = new Registry(new InMemoryBackend(), [], 7);
        $this->assertSame(7, $r->cardinalityLimit());
    }

    public function testFlushForwardsToTheBackend(): void
    {
        $spy = new class implements \SugarCraft\Metrics\Backend {
            public bool $flushed = false;
            public function counter(string $name, float $value, array $tags = []): void {}
            public function gauge(string $name, float $value, array $tags = []): void {}
            public function histogram(string $name, float $value, array $tags = []): void {}
            public function summary(string $name, float $value, array $tags = []): void {}
            public function upDownCounter(string $name, float $amount, array $tags = []): void {}
            public function asyncCounter(string $name, float $value, array $tags = []): void {}
            public function asyncGauge(string $name, float $value, array $tags = []): void {}
            public function describe(Descriptor $descriptor): void {}
            public function flush(): void { $this->flushed = true; }
            public function remove(string $name, array $tags = []): void {}
            public function clear(): void {}
        };
        (new Registry($spy))->flush();
        $this->assertTrue($spy->flushed);
    }

    public function testNegativeValuesOnMonotonicKindsAreRefused(): void
    {
        $r = new Registry(new InMemoryBackend());
        try {
            $r->counter('hits', -1.0);
            $this->fail('counter must refuse negative values');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refused negative value', $e->getMessage());
        }
        try {
            $r->histogram('lat', -0.5);
            $this->fail('histogram must refuse negative observations');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refused negative value', $e->getMessage());
        }
    }

    public function testNegativeGaugeAndAsyncSamplesStillPassThrough(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $r->gauge('temp', -5.0);
        $r->asyncCounter('offset_total', -2.0);
        $r->upDownCounter('conns', -3.0);
        $this->assertSame(-5.0, $b->gaugeValue('temp'));
        $this->assertSame(-2.0, $b->asyncCounterValue('offset_total'));
        $this->assertSame(-3.0, $b->upDownCounterValue('conns'));
    }

    public function testTimerSamplesExactlyOnceEvenWhenStoppedTwice(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $stop = $r->time('work');
        $stop();
        $stop();
        $this->assertCount(1, $b->histogramValues('work'), 'a double stop() must not double-record');
    }

    public function testRegisterDoorRefusesNamesThatBypassedTheDescriptor(): void
    {
        // MET-REGCONFLICT (001, Registry leg): instrument verbs skip
        // Descriptor entirely, and unserialize forges a DTO past its
        // constructor — the register() door re-validates so a hyphenated
        // (fold-prone) name can never enter the descriptor ledger.
        $forged = unserialize('O:29:"SugarCraft\\Metrics\\Descriptor":4:{s:4:"name";s:3:"a-b";s:4:"help";s:4:"help";s:4:"type";s:7:"counter";s:9:"labelKeys";a:0:{}}');
        self::assertInstanceOf(Descriptor::class, $forged);
        $r = new Registry(new InMemoryBackend());
        try {
            $r->register($forged);
            $this->fail('register() accepted a name the charset refuses');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('a-b', $e->getMessage());
        }
    }

    public function testReRegisterWithDifferentLabelKeysThrowsNotSilentlyPins(): void
    {
        // MET-REGCONFLICT (002): the docblock promised a throw for every
        // SECOND, DIFFERENT descriptor; labelKeys were ignored, so a
        // changed label set silently kept the stale first pin.
        $r = new Registry(new InMemoryBackend());
        $r->register(new Descriptor('m', 'help', 'counter', ['route']));
        $conflict = null;
        try {
            $r->register(new Descriptor('m', 'help', 'counter', ['method', 'code']));
        } catch (\RuntimeException $e) {
            $conflict = $e;
        }
        self::assertNotNull($conflict, 'different labelKeys must conflict, not overwrite silently');
        self::assertStringContainsString('already registered', $conflict->getMessage());
        // Control: the identical declaration (name, type, help, ordered
        // labelKeys) stays an idempotent no-op.
        $r->register(new Descriptor('m', 'help', 'counter', ['route']));
        $this->assertTrue(true);
    }

    // ------------------------------------------------------------ JSON lines

    public function testEncodeFailureThrowsInLoudModeAndDropsInSilentMode(): void
    {
        $hostile = "\xFF\xFE invalid utf-8";
        $loud    = fopen('php://memory', 'w+');
        $lb      = new JsonStreamBackend($loud);
        try {
            $this->expectException(\RuntimeException::class);
            $lb->counter($hostile, 1.0);
        } finally {
            fclose($loud);
        }

        $quiet = fopen('php://memory', 'w+');
        $sb    = new JsonStreamBackend($quiet, throwOnError: false);
        $sb->counter($hostile, 1.0); // must not throw, must not write a corrupt record
        rewind($quiet);
        $this->assertSame('', (string) stream_get_contents($quiet));
        fclose($quiet);
    }

    public function testNonFiniteGaugeValuesRenderAsSpecTokens(): void
    {
        $stream = fopen('php://memory', 'w+');
        $b      = new JsonStreamBackend($stream);
        $b->gauge('t', \NAN);
        $b->gauge('p', \INF);
        rewind($stream);
        $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($stream))));
        fclose($stream);
        $this->assertSame('NaN', json_decode($lines[0], true)['value']);
        $this->assertSame('+Inf', json_decode($lines[1], true)['value']);
    }

    // -------------------------------------------------------------- InMemory

    public function testInMemoryDoorsRefuseSillyBounds(): void
    {
        try {
            new InMemoryBackend(0);
            $this->fail('maxSamplesPerKey must be >= 1');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('maxSamplesPerKey', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        new InMemoryBackend(10, -1);
    }

    public function testInMemoryTotalSeriesCapEvictsOldest(): void
    {
        $b = new InMemoryBackend(4096, 2);
        $b->counter('hits', 1.0, ['route' => 'a']);
        $b->counter('hits', 1.0, ['route' => 'b']);
        $b->counter('hits', 1.0, ['route' => 'c']); // evicts route=a (FIFO)
        $this->assertSame(2, $b->seriesCount());
        $this->assertSame(0.0, $b->counterValue('hits', ['route' => 'a']));
        $this->assertSame(1.0, $b->counterValue('hits', ['route' => 'c']));
    }

    // ------------------------------------------------------------ instruments

    public function testAsyncInstrumentPerCallTagsMergeOverStaticTags(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $g = $r->newAsyncGauge('queue_depth', 'depth', fn(): float => 42.0, ['pool' => 'main']);
        $g->observe();
        $g->observe(['pool' => 'other', 'job' => 'nightly']);
        $this->assertSame(42.0, $b->asyncGaugeValue('queue_depth', ['pool' => 'main']));
        $this->assertSame(
            42.0,
            $b->asyncGaugeValue('queue_depth', ['pool' => 'other', 'job' => 'nightly']),
            'per-call tags win over static ones',
        );
    }

    // ------------------------------------------------------------------ Util

    public function testTagKeyEscapesNulSoTwoTagSetsNeverAlias(): void
    {
        $withNul = Util::tagKey(['k' => "a\x00b"]);
        $literal = Util::tagKey(['k' => 'a\\0b']);
        $this->assertStringContainsString('\\0', $withNul);
        $this->assertNotSame($withNul, $literal, 'NUL must escape distinctly from the literal backslash-0');
    }

    // ------------------------------------------------------------ Descriptor

    public function testDescriptorNameRefusesTrailingNewlineUnderDAnchor(): void
    {
        // MET-NAMEGATE (053): a bare $ matches before a trailing newline;
        // "foo\n" would then ride the exposition line and fork a second one.
        $this->expectException(\InvalidArgumentException::class);
        new Descriptor("foo\n", 'help', 'counter');
    }

    public function testDescriptorLabelKeysEnforcePrometheusLabelCharset(): void
    {
        // MET-NAMEGATE (006): colons belong to metric names, not label
        // names; a bad key must throw naming the offending key displaySafe'd.
        foreach (['1foo', 'a-b', 'user name', 'a:b', "k\n"] as $bad) {
            try {
                new Descriptor('foo', 'help', 'counter', [$bad]);
                $this->fail('label key ' . Util::displaySafe($bad) . ' should have been refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString(Util::displaySafe($bad), $e->getMessage());
            }
        }
        // Controls: legal label names — including the histogram-reserved
        // 'le', whose refusal stays an emit-side concern — stay accepted.
        $d = new Descriptor('foo', 'help', 'counter', ['le', 'method', '_x9']);
        $this->assertSame(['le', 'method', '_x9'], $d->labelKeys);
    }

    public function testExamplesNeverReimplementTheControlSweep(): void
    {
        // 016 (MET-SAFEEX): the shipped examples once carried their own
        // C0/DEL-only regex — example code gets copied into production, so
        // the sweep must ride the shared Util::displaySafe door.
        foreach (glob(__DIR__ . '/../examples/*.php') ?: [] as $example) {
            $this->assertStringNotContainsString('\x00-\x1F', (string) file_get_contents($example), basename($example) . ' must delegate display sanitizing to Util::displaySafe');
        }
    }

    /**
     * 014 (MET-FACTORIES): every public class ships the house `::new()`
     * front door forwarding to its constructor. The pin exists so a
     * factory body can rot loudly, and so the additive law is proven —
     * `new X(...)` keeps working beside it.
     */
    public function testEveryPublicClassShipsTheHouseNewFactory(): void
    {
        $registry = Registry::new(InMemoryBackend::new());
        $this->assertInstanceOf(Registry::class, $registry);
        $this->assertInstanceOf(Registry::class, new Registry(InMemoryBackend::new()), 'constructor stays public (MET-PRIVATECTOR is the gated move)');
        $this->assertInstanceOf(Descriptor::class, Descriptor::new('m_total', 'help', 'counter'));
        $this->assertInstanceOf(InMemoryBackend::class, InMemoryBackend::new());
        $this->assertInstanceOf(StatsdBackend::class, StatsdBackend::new());
        $tmp = (string) \tempnam(\sys_get_temp_dir(), 'met-pin') . '.prom';
        try {
            $this->assertInstanceOf(PrometheusFileBackend::class, PrometheusFileBackend::new($tmp));
        } finally {
            @\unlink($tmp);
        }
        $jsonTarget = (string) \tempnam(\sys_get_temp_dir(), 'met-pin-json');
        try {
            $this->assertInstanceOf(JsonStreamBackend::class, JsonStreamBackend::new($jsonTarget));
        } finally {
            @\unlink($jsonTarget);
        }
        $this->assertInstanceOf(MultiBackend::class, MultiBackend::new(InMemoryBackend::new()));
        $this->assertInstanceOf(MultiBackendException::class, MultiBackendException::new([]));
        $this->assertInstanceOf(SessionMetrics::class, SessionMetrics::new($registry));
        $this->assertInstanceOf(UpDownCounter::class, UpDownCounter::new($registry, 'uc'));
        $this->assertInstanceOf(AsyncCounter::class, AsyncCounter::new($registry, 'ac', 'help', static fn (): array => []));
        $this->assertInstanceOf(AsyncGauge::class, AsyncGauge::new($registry, 'ag', 'help', static fn (): array => []));
        // sugar-metrics-021 symmetry trio (new public classes, house factory shape).
        $this->assertInstanceOf(Counter::class, Counter::new($registry, 'c'));
        $this->assertInstanceOf(Gauge::class, Gauge::new($registry, 'g'));
        $this->assertInstanceOf(Histogram::class, Histogram::new($registry, 'h'));
    }
    public function testExamplesReadThroughTheStructuredSurfaceNotRawKeys(): void
    {
        // 022 (MET-SNAPSHOT): the examples once hand-rolled key printing and
        // a per-histogram array_sum/count aggregation pass — example code
        // gets copied into production, and naive key handling breaks exactly
        // on the adversarial bytes. They must ride snapshot()/histogramSummary.
        $seen = 0;
        foreach (glob(__DIR__ . '/../examples/*.php') ?: [] as $example) {
            $body = (string) file_get_contents($example);
            $this->assertStringNotContainsString('array_sum(', $body, basename($example) . ' must not hand-aggregate reservoirs');
            if (str_contains($body, 'InMemoryBackend')) {
                $seen++;
                $this->assertStringContainsString('->snapshot()', $body, basename($example) . ' must read via snapshot()');
                $this->assertStringContainsString('histogramSummary(', $body, basename($example) . ' must summarize histograms via histogramSummary()');
            }
        }
        $this->assertSame(2, $seen, 'both inspection examples must still exist for this guard');
    }

    public function testFlushMetricsRecipeFlushesInsideFinallyInReadmeAndBody(): void
    {
        // A session that throws is the one whose error sample must reach the
        // textfile, so the flush sits in a finally. Its own failure must not
        // replace the session's exception, so the flush is guarded. The body is
        // the published copy; the README carries the same recipe.
        $sources = [
            'README FlushMetrics recipe' => __DIR__ . '/../README.md',
            'body FlushMetrics recipe' => __DIR__ . '/../../docs/_data/sugar-metrics.body.html',
        ];
        foreach ($sources as $label => $path) {
            if (!\is_file($path)) {
                self::markTestSkipped("{$label} source is not present in this checkout");
            }
            $text = (string) file_get_contents($path);
            $this->assertMatchesRegularExpression(
                '/finally \{\s*try \{\s*\$this->registry(?:->|-&gt;)flush\(\);\s*\} catch \(\\\\Throwable \$flushError\) \{/',
                $text,
                "{$label} must flush inside a finally block, guarded so a flush failure cannot replace the session's exception",
            );
            $this->assertDoesNotMatchRegularExpression(
                '/\$next\(\$ctx, \$session\);\s*\$this->registry(?:->|-&gt;)flush\(\);/',
                $text,
                "{$label} must not flush only on the normal return path",
            );
        }
    }

    public function testShippedSshExampleFlushesAfterSessionMetricsRecordsItsSamples(): void
    {
        // The body says the shipped example follows the FlushMetrics pattern, so
        // the flush middleware must be registered before SessionMetrics (wrapping
        // it) and must own the example's only flush, inside a finally.
        $example = (string) file_get_contents(__DIR__ . '/../examples/ssh-server-with-metrics.php');
        $flushUse = strpos($example, '->use(new FlushMetrics($registry))');
        $metricsUse = strpos($example, '->use(SessionMetrics::new($registry))');
        $this->assertNotFalse($flushUse, 'the example must register FlushMetrics');
        $this->assertNotFalse($metricsUse, 'the example must register SessionMetrics');
        $this->assertLessThan($metricsUse, $flushUse, 'FlushMetrics must be registered before SessionMetrics so it wraps it');
        $this->assertSame(1, substr_count($example, '->flush()'), 'the example must flush from exactly one place');
        $this->assertStringContainsString('} finally {', $example, 'the example flush must run in a finally block');
    }

    public function testBodyNamesNoRemovedAccessor(): void
    {
        // Every method the body names must exist; the removed get-prefixed
        // accessor must not come back as prose.
        $path = __DIR__ . '/../../docs/_data/sugar-metrics.body.html';
        if (!\is_file($path)) {
            self::markTestSkipped('sugar-metrics body source is not present in this checkout');
        }
        $this->assertStringNotContainsString('getErrors', (string) file_get_contents($path));
    }

}

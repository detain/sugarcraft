<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use SugarCraft\Metrics\Backend\InMemoryBackend;
use SugarCraft\Metrics\Backend\JsonStreamBackend;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Backend\StatsdBackend;
use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Instrument\AsyncCounter;
use SugarCraft\Metrics\Instrument\AsyncGauge;
use SugarCraft\Metrics\Instrument\UpDownCounter;
use SugarCraft\Metrics\Registry;
use PHPUnit\Framework\TestCase;

final class RegistryTest extends TestCase
{
    public function testCounterAccumulates(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $r->counter('hits');
        $r->counter('hits');
        $r->counter('hits', 3.5);
        $this->assertSame(5.5, $b->counterValue('hits'));
    }

    public function testGaugeReplaces(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $r->gauge('queue.depth', 4);
        $r->gauge('queue.depth', 7);
        $r->gauge('queue.depth', 2);
        $this->assertSame(2.0, $b->gaugeValue('queue.depth'));
    }

    public function testHistogramAppendsAllSamples(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        foreach ([0.1, 0.2, 0.4] as $v) {
            $r->histogram('latency', $v);
        }
        $this->assertSame([0.1, 0.2, 0.4], $b->histogramValues('latency'));
    }

    public function testTimeRecordsElapsedAsHistogram(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $stop = $r->time('handler');
        usleep(2000);
        $elapsed = $stop();
        $samples = $b->histogramValues('handler');
        $this->assertCount(1, $samples);
        $this->assertGreaterThan(0.001, $samples[0]);
        $this->assertSame($samples[0], $elapsed);
    }

    public function testWithTagsStampsEveryEmit(): void
    {
        $b = new InMemoryBackend();
        $r = (new Registry($b))->withTags(['user' => 'alice', 'env' => 'prod']);
        $r->counter('hits');
        $this->assertSame(1.0, $b->counterValue('hits', ['user' => 'alice', 'env' => 'prod']));
        $this->assertSame(0.0, $b->counterValue('hits'));
    }

    public function testCallSiteTagsMergeOverDefaults(): void
    {
        $b = new InMemoryBackend();
        $r = (new Registry($b))->withTags(['env' => 'prod']);
        $r->counter('hits', 1.0, ['route' => '/x']);
        $this->assertSame(1.0, $b->counterValue('hits', ['env' => 'prod', 'route' => '/x']));
    }

    public function testTagsKeyedByNameAndTagsTuple(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $r->counter('hits', 1.0, ['user' => 'alice']);
        $r->counter('hits', 1.0, ['user' => 'bob']);
        $r->counter('hits', 1.0, ['user' => 'alice']);
        $this->assertSame(2.0, $b->counterValue('hits', ['user' => 'alice']));
        $this->assertSame(1.0, $b->counterValue('hits', ['user' => 'bob']));
    }

    public function testRegisterIsIdempotent(): void
    {
        $r = new Registry(new InMemoryBackend());
        $d1 = new Descriptor('conns', 'Active connections', 'gauge');
        $same = new Descriptor('conns', 'Active connections', 'gauge'); // identical re-register

        $r->register($d1);
        // An identical descriptor (same name, type and help) is a no-op.
        $r->register($same);

        // Register a different descriptor to confirm it was stored (not overwritten).
        $r->register(new Descriptor('requests', 'Total requests', 'counter'));

        $ref = new \ReflectionClass(Registry::class);
        $prop = $ref->getProperty('descriptors');
        $prop->setAccessible(true);
        $descriptors = $prop->getValue($r);

        $this->assertArrayHasKey('conns', $descriptors);
        $this->assertSame('Active connections', $descriptors['conns']->help);
        $this->assertArrayHasKey('requests', $descriptors);
    }

    public function testRegisterConflictThrows(): void
    {
        // n7: a re-registration that CHANGES type or help used to be a
        // silent first-wins no-op — the second call site believed its
        // metadata shipped. Now it fails loud.
        $r = new Registry(new InMemoryBackend());
        $r->register(new Descriptor('conns', 'Active connections', 'gauge'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already registered');
        $r->register(new Descriptor('conns', 'Different help text', 'gauge'));
    }

    public function testInstrumentFactoriesReturnInstruments(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);

        // newUpDownCounter returns an UpDownCounter whose add() records via the backend.
        $counter = $r->newUpDownCounter('conns', 'Active connections');
        $this->assertInstanceOf(UpDownCounter::class, $counter);
        $counter->add(1);
        $counter->add(-1);
        $this->assertSame(0.0, $b->upDownCounterValue('conns'));

        // newAsyncCounter returns an AsyncCounter that samples via the callback.
        $asyncC = $r->newAsyncCounter('jvm_gc', 'JVM GC count', fn() => 5.0);
        $this->assertInstanceOf(AsyncCounter::class, $asyncC);
        $asyncC->sample();
        $this->assertSame(5.0, $b->asyncCounterValue('jvm_gc'));

        // newAsyncGauge returns an AsyncGauge that samples via the callback.
        $asyncG = $r->newAsyncGauge('heap_used', 'Heap memory used', fn() => 128.5);
        $this->assertInstanceOf(AsyncGauge::class, $asyncG);
        $asyncG->sample();
        $this->assertSame(128.5, $b->asyncGaugeValue('heap_used'));
    }

    public function testBackendAccessorReturnsBackend(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $this->assertSame($b, $r->backend());
    }

    public function testWithTagsPropagatesCardinalityLimit(): void
    {
        $b = new InMemoryBackend();
        $parent = new Registry($b, [], 1);  // cardinality limit of 1
        $child = $parent->withTags(['x' => '1']);

        // Child inherits the same cardinality limit.
        $child->counter('m', 1.0, ['y' => 'a']);
        $child->counter('m', 1.0, ['y' => 'b']); // exceeds limit of 1

        // Only one unique label combo should survive (FIFO eviction).
        $this->assertLessThanOrEqual(1, $child->cardinality('m'));
    }

    public function testReleaseBudgetDecreasesCardinalityWithoutTouchingBackend(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b, [], 1000);
        $r->counter('hits', 1.0, ['route' => '/a']);
        $r->counter('hits', 1.0, ['route' => '/b']);
        $this->assertSame(2, $r->cardinality('hits'));

        // releaseBudget only evicts from the cardinality cache, not from the backend.
        $r->releaseBudget('hits', ['route' => '/a']);
        $this->assertSame(1, $r->cardinality('hits'));
        // The backend value is NOT removed by releaseBudget (only by remove()).
        $this->assertSame(1.0, $b->counterValue('hits', ['route' => '/a']));
        $this->assertSame(1.0, $b->counterValue('hits', ['route' => '/b']));
    }

    public function testReleaseBudgetOnUnknownSeriesIsHarmless(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $r->releaseBudget('never_seen', ['x' => 'y']); // no-op, must not throw.
        $this->assertSame(0, $r->cardinality('never_seen'));
    }

    public function testRemoveForwardsToBackendAndCache(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b, [], 1000);
        $r->counter('hits', 1.0, ['route' => '/x']);
        $r->counter('hits', 2.0, ['route' => '/y']);
        $this->assertSame(2, $r->cardinality('hits'));

        $r->remove('hits', ['route' => '/x']);
        $this->assertSame(1, $r->cardinality('hits'));
        $this->assertSame(0.0, $b->counterValue('hits', ['route' => '/x']));
        $this->assertSame(2.0, $b->counterValue('hits', ['route' => '/y']));
    }

    public function testReleaseBudgetWithDefaultTagsHitsTheMergedTrackerKey(): void
    {
        // The tracker keys by the MERGED label set (defaults plus call
        // tags), so releaseBudget must merge the same way before
        // computing its key — with a bare-tag lookup the release missed
        // every series on a registry that carries default tags.
        $b = new InMemoryBackend();
        $r = new Registry($b, ['env' => 'prod'], 1000);
        $r->counter('hits', 1.0, ['route' => '/a']);
        $r->counter('hits', 1.0, ['route' => '/b']);
        $this->assertSame(2, $r->cardinality('hits'));

        $r->releaseBudget('hits', ['route' => '/a']);
        $this->assertSame(1, $r->cardinality('hits'));

        // Same for the no-call-tags leg: the entry lives under the
        // defaults key, not the empty key.
        $r->counter('plain', 1.0);
        $this->assertSame(1, $r->cardinality('plain'));
        $r->releaseBudget('plain');
        $this->assertSame(0, $r->cardinality('plain'));
    }

    public function testDeleteLabelValuesAliasStillResolvesAndForwardsUnchanged(): void
    {
        // sugar-metrics-020: the renamed method keeps its old name as a
        // deprecated alias for one release cycle. The alias must resolve
        // AND forward unchanged — same default-tag merge, same
        // cache-only job — so a stale external call site observes byte-
        // identical behavior to pre-rename code.
        $b = new InMemoryBackend();
        $r = new Registry($b, ['env' => 'prod'], 1000);
        $r->counter('hits', 1.0, ['route' => '/a']);
        $this->assertSame(1, $r->cardinality('hits'));

        $r->deleteLabelValues('hits', ['route' => '/a']);
        $this->assertSame(0, $r->cardinality('hits'));
        // The alias keeps the budget-only contract: the merged-key
        // backend series survives the call untouched.
        $this->assertSame(1.0, $b->counterValue('hits', ['env' => 'prod', 'route' => '/a']));
    }

    public function testRemoveWithDefaultTagsReclaimsTheMergedBackendSeries(): void
    {
        // remove() forwards the merged label set to the backend — the
        // series was stored under the merged key, so a bare-tag forward
        // missed it and the stale value kept being emitted.
        $b = new InMemoryBackend();
        $r = new Registry($b, ['env' => 'prod'], 1000);
        $r->counter('hits', 1.0, ['route' => '/x']);
        $r->counter('hits', 2.0, ['route' => '/y']);

        $r->remove('hits', ['route' => '/x']);
        $this->assertSame(1, $r->cardinality('hits'));
        $this->assertSame(0.0, $b->counterValue('hits', ['env' => 'prod', 'route' => '/x']));
        $this->assertSame(2.0, $b->counterValue('hits', ['env' => 'prod', 'route' => '/y']));
    }

    public function testCardinalityReturnsZeroForUnknownMetric(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $this->assertSame(0, $r->cardinality('unknown_metric'));
    }

    public function testRegistryRemoveFromNonExistentIsHarmless(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $r->remove('never_existed', ['x' => 'y']); // must not throw.
        $this->assertTrue(true);
    }

    public function testLookalikeTagSetsCountAsDistinctSeries(): void
    {
        // Cardinality tracking must not collapse the forged-pair tag set
        // into the real two-tag set (the Util::tagKey escape collision).
        $b = new InMemoryBackend();
        $r = new Registry($b, [], 1000);
        $r->counter('m', 1.0, ['x' => 'a|y=b']);
        $r->counter('m', 1.0, ['x' => 'a', 'y' => 'b']);
        $this->assertSame(2, $r->cardinality('m'));
    }

    public function testInMemoryAndToShorthandsForwardEveryArgument(): void
    {
        // sugar-metrics-045: Registry::inMemory() / Registry::to() are pure
        // sugar over the explicit two-constructor shape — the pin IS the
        // parity with that shape on every observable axis.
        $short = Registry::inMemory(['pod' => 'p1'], 1);
        $this->assertInstanceOf(InMemoryBackend::class, $short->backend());
        $this->assertSame(1, $short->cardinalityLimit(), 'the limit forwards');

        $explicit = Registry::inMemory(['pod' => 'p1'], 1);
        $explicit->counter('m', 2.0);
        $explicit->counter('m', 3.0, ['extra' => '1']);
        $this->assertSame(1, $explicit->cardinality('m'), 'a cap-1 ledger holds exactly one series');
        $short2 = Registry::inMemory(['pod' => 'p1']);
        $short2->counter('hits', 4.0);
        $backend = $short2->backend();
        $this->assertInstanceOf(InMemoryBackend::class, $backend);
        $this->assertSame(4.0, $backend->counterValue('hits', ['pod' => 'p1']), 'defaultTags ride into the backend key');

        $a = fopen('php://memory', 'w');
        $b = fopen('php://memory', 'w');
        $viaTo = Registry::to($a);
        $viaCtor = Registry::new(JsonStreamBackend::new($b));
        $viaTo->counter('x', 1.0);
        $viaCtor->counter('x', 1.0);
        $viaTo->flush();
        $viaCtor->flush();
        rewind($a);
        rewind($b);
        $strip = static function (string $jsonl): array {
            $out = [];
            foreach (explode("\n", trim($jsonl)) as $line) {
                $rec = json_decode($line, true);
                unset($rec['ts']); // per-record clock, not shape
                $out[] = $rec;
            }
            return $out;
        };
        $this->assertSame(
            $strip((string) stream_get_contents($b)),
            $strip((string) stream_get_contents($a)),
            'to() is byte-parity (sans clock) with the explicit JsonStreamBackend shape'
        );

        $threw = false;
        try {
            Registry::inMemory([], 0);
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'the door validation is the constructor-s, forward unchanged');

        // Default tags and the loud posture forward through to() as well:
        // the record rides tags {env:t} and a failing write throws.
        $c = fopen('php://memory', 'w');
        $tagged = Registry::to($c, true, ['env' => 't']);
        $tagged->counter('y', 2.0);
        $tagged->flush();
        rewind($c);
        $rec = json_decode(trim((string) stream_get_contents($c)), true);
        $this->assertSame(['env' => 't'], $rec['tags'], 'to() forwards defaultTags to the registry');
        $this->assertArrayHasKey('ts', $rec);
    }

    public function testTimeSamplesOnTheMonotonicClockNeverWallTime(): void
    {
        // time() must pair hrtime(), not two microtime(true) reads: a
        // system clock step-back between them yields a negative elapsed,
        // which histogram() refuses — thrown from inside the caller's
        // finally arm, masking the original exception. Pin the shape at
        // the source. This is the JUSTIFIED no-seam exception accepted by
        // sugar-metrics-038/MET-SEAMS: the clock source is not injectable
        // through any public surface, so no behavior probe can observe it;
        // every other prose-pin named by that finding was replaced by a
        // seam instead of kept.
        $src = (string) file_get_contents(__DIR__ . '/../src/Registry.php');
        $matched = preg_match('/public function time\(.*?\n    \}\n/s', $src, $m);
        $this->assertSame(1, $matched, 'time() vanished — clock-shape pin needs re-aiming');
        $this->assertStringContainsString('hrtime(', $m[0]);
        // No microtime CALL may survive in the pair (the prose may name it
        // as the hazard); assert the invocation shape, not the bare word.
        $this->assertSame(0, preg_match('/microtime\s*\(/', $m[0]));

        // Behavioral floor: an honest reading is a non-negative float.
        $r = new Registry(new InMemoryBackend());
        $stop = $r->time('elapsed');
        $this->assertGreaterThanOrEqual(0.0, $stop());
    }

    /**
     * sugar-metrics-003 (with -037 note): a withTags() child inherits the
     * parent's descriptor ledger (snapshot, value-copied), so a clashing
     * re-registration on the child throws instead of silently
     * last-writer-winning the shared backend's TYPE/HELP. The DM-OPS-02
     * half: TYPE/HELP is backend-global — the child's emissions carry the
     * parent's metadata without any pointless per-child re-registration.
     */
    public function testWithTagsChildInheritsLedgerAndRefusesClashingReRegistration(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'metrics-wt');
        $this->assertIsString($path);
        $b = new PrometheusFileBackend($path);
        $r = Registry::new($b);
        $r->register(new Descriptor('m', 'parent help', 'gauge', ['route']));
        $child = $r->withTags(['user' => 'bob']);
        $conflict = null;
        try {
            $child->register(new Descriptor('m', 'clashing help', 'gauge', ['route']));
        } catch (\RuntimeException $e) {
            $conflict = $e;
        }
        // sugar-metrics-020 sweep: the old fail()-inside-try form had a
        // needle ('m') that occurs in its own fail message, so a swallowed
        // throw could still pass vacuously. Capture-flag with a contentful
        // needle that the guard's real message must carry.
        self::assertNotNull($conflict, 'a clashing re-registration on a withTags() child must throw');
        $this->assertStringContainsString('"m" is already registered', $conflict->getMessage());
        // A kind switch is refused by the same inherited table.
        $switch = null;
        try {
            $child->register(new Descriptor('m', 'parent help', 'counter', ['route']));
        } catch (\RuntimeException $e) {
            $switch = $e;
        }
        self::assertNotNull($switch, 'a kind-switch re-registration on a child must throw');
        $this->assertStringContainsString('cannot re-register as counter', $switch->getMessage());
        // Identical re-registration stays an idempotent no-op.
        $child->register(new Descriptor('m', 'parent help', 'gauge', ['route']));
        // Emissions ride the parent's metadata: the child never registered,
        // yet its exposition carries the TYPE/HELP lines.
        $child->gauge('m', 3, ['route' => '/x']);
        $b->flush();
        $body = (string) file_get_contents($path);
        $this->assertStringContainsString('# TYPE m gauge', $body);
        $this->assertStringContainsString('# HELP m parent help', $body);
        @unlink($path);
    }

    /**
     * sugar-metrics-003: inheritance is one-way and snapshot-at-creation —
     * a child registration never writes through to the parent ledger, a
     * parent registration after the split never back-fills an existing
     * child, and a fresh child takes the parent's current whole ledger.
     */
    public function testWithTagsDescriptorInheritanceIsOneWaySnapshot(): void
    {
        $b = new InMemoryBackend();
        $r = Registry::new($b);
        $child = $r->withTags(['user' => 'bob']);
        $child->register(new Descriptor('z', 'child help', 'gauge'));
        // The parent ledger saw no write-through: this is not a conflict there.
        $r->register(new Descriptor('z', 'parent help', 'gauge'));
        $r->register(new Descriptor('late', 'after the split', 'gauge'));
        // The earlier child never sees it (no retroactive back-fill).
        $child->register(new Descriptor('late', 'after the split', 'gauge'));
        // A fresh child inherits the whole current ledger.
        $fresh = $r->withTags([]);
        try {
            $fresh->register(new Descriptor('late', 'clashing', 'gauge'));
            $this->fail('a fresh child must inherit the parent ledger at split time');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('late', $e->getMessage());
        }
    }

    /**
     * sugar-metrics-003 (acceptance (a)): the finding's measured repro.
     * PHP coerces numeric-string keys to int at literal-construction time
     * and array_merge then RENUMBERS ints — default ["5"=>"a"] plus
     * per-call ["200"=>"b"] used to land as [0=>"a", 1=>"b"]: label names
     * destroyed, values kept. Red pre-fix.
     */
    public function testNumericStringTagKeysSurviveTheMerge(): void
    {
        $b = new InMemoryBackend();
        $r = (new Registry($b))->withTags(['5' => 'a']);
        $r->counter('m', 1.0, ['200' => 'b']);
        $this->assertSame(1.0, $b->counterValue('m', ['5' => 'a', '200' => 'b']));
        // The renumbered tuple must be its own (empty) series: proof the
        // merge never wrote the labels as 0/1.
        $this->assertSame(0.0, $b->counterValue('m', ['0' => 'a', '1' => 'b']));
    }

    /**
     * sugar-metrics-003: "per-call wins on key conflicts" is now TRUE for
     * numeric keys too — the old array_merge made it false for them by
     * construction (no key equality survived the renumbering).
     */
    public function testPerCallTagWinsOnTrueKeyEqualityAcrossTheMerge(): void
    {
        $b = new InMemoryBackend();
        $r = (new Registry($b))->withTags(['5' => 'a', 'env' => 'prod']);
        $r->counter('m', 1.0, ['5' => 'b']);
        $this->assertSame(1.0, $b->counterValue('m', ['5' => 'b', 'env' => 'prod']));
        $this->assertSame(0.0, $b->counterValue('m', ['5' => 'a', 'env' => 'prod']));
    }

    /**
     * sugar-metrics-003 (acceptance (c), emit door): a label key the
     * Prometheus label grammar cannot express at all throws at every verb
     * — the instrument route replays through these same verbs, so pinning
     * the seven pins the five instruments too.
     */
    public function testEveryEmitVerbRefusesNonCharsetLabelKeysAtTheDoor(): void
    {
        /** @var array<string, \Closure(Registry, array<string,string>): void> $verbs */
        $verbs = [
            'counter'       => static fn (Registry $r, array $t) => $r->counter('m', 1.0, $t),
            'gauge'         => static fn (Registry $r, array $t) => $r->gauge('m', 1.0, $t),
            'histogram'     => static fn (Registry $r, array $t) => $r->histogram('m', 1.0, $t),
            'summary'       => static fn (Registry $r, array $t) => $r->summary('m', 1.0, $t),
            'upDownCounter' => static fn (Registry $r, array $t) => $r->upDownCounter('m', 1.0, $t),
            'asyncCounter'  => static fn (Registry $r, array $t) => $r->asyncCounter('m', 1.0, $t),
            'asyncGauge'    => static fn (Registry $r, array $t) => $r->asyncGauge('m', 1.0, $t),
        ];
        /** @var array<string, string> $badKeys */
        $badKeys = [
            'hyphen'  => 'a-b',
            'space'   => 'a b',
            'colon'   => 'a:b',
            'newline' => "a\nb",
            'empty'   => '',
        ];
        foreach ($verbs as $verb => $emit) {
            foreach ($badKeys as $label => $key) {
                $b = new InMemoryBackend();
                $r = new Registry($b);
                try {
                    $emit($r, [$key => 'v']);
                    $this->fail("{$verb}() must refuse the non-charset label key ({$label})");
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString('valid Prometheus label name', $e->getMessage());
                }
                // The door sits before the backend call, so the refused
                // emit stored nothing anywhere.
                $this->assertSame(0.0, $b->counterValue('m'), "{$verb} ({$label}) must store nothing");
            }
        }
    }

    /**
     * sugar-metrics-003 (acceptance (c), ctor door): default tags ride
     * EVERY emit, so they are validated once at construction — which,
     * because withTags() IS a ctor call, also covers the child route.
     */
    public function testCtorDoorRefusesNonCharsetDefaultTags(): void
    {
        $b = new InMemoryBackend();
        try {
            new Registry($b, ['a-b' => 'x']);
            $this->fail('the constructor must refuse a non-charset default tag key');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('valid Prometheus label name', $e->getMessage());
        }
        $r = new Registry($b);
        try {
            $r->withTags(['a:b' => 'x']);
            $this->fail('withTags() must refuse a non-charset tag key');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('valid Prometheus label name', $e->getMessage());
        }
    }

    /**
     * The door's deliberate exception: digit-only keys pass. PHP has
     * already coerced "200" to int before any library code sees it, the
     * acceptance pins them as preserved label names, and the backend
     * folds a digit-first key to _200 — representable, unlike the bytes
     * the strict grammar refuses. The colon asymmetry (legal in a metric
     * NAME, illegal in a label KEY) is pinned too.
     */
    public function testDigitOnlyKeysPassTheDoorWhileColonsDoNot(): void
    {
        $b = new InMemoryBackend();
        $r = new Registry($b);
        $r->counter('m', 1.0, ['_ok' => 'v', 'a1' => 'v', '200' => 'v']);
        $this->assertSame(1.0, $b->counterValue('m', ['_ok' => 'v', 'a1' => 'v', '200' => 'v']));
        $this->expectException(\InvalidArgumentException::class);
        $r->counter('m', 1.0, ['a:b' => 'v']);
    }

    /**
     * sugar-metrics-016: one name has one answer PER BACKEND, and the
     * answer must be askable without emitting. The two shipped folds
     * disagree on purpose — the colon is legal in a Prometheus name and is
     * StatsD's value separator, while dots are idiomatic on StatsD and
     * illegal in a Prometheus name — so `a:b` and `http.requests` are the
     * pair that pins each leg against the other.
     */
    public function testExposedNameAnswersPerBackendWithoutEmitting(): void
    {
        $promPath = tempnam(sys_get_temp_dir(), 'metrics-exposed');
        $this->assertIsString($promPath);
        $prom = new PrometheusFileBackend($promPath);
        $rp = Registry::new($prom);
        $this->assertSame('a:b', $rp->exposedName('a:b'), 'the textfile leg keeps colons');
        $this->assertSame('http_requests', $rp->exposedName('http.requests'), 'the textfile leg folds dots');
        $this->assertSame('_1st', $rp->exposedName('1st'), 'a digit-first name takes the underscore prefix');
        $this->assertSame('', $prom->exposition(), 'asking must not create a series');

        $sock = fopen('php://memory', 'w+');
        $this->assertIsResource($sock);
        $rs = Registry::new(new StatsdBackend(existingSocket: $sock));
        $this->assertSame('a_b', $rs->exposedName('a:b'), 'the StatsD leg folds the colon');
        $this->assertSame('http.requests', $rs->exposedName('http.requests'), 'the StatsD leg keeps dots');
        rewind($sock);
        $this->assertSame('', (string) stream_get_contents($sock), 'asking must not send a packet');
        fclose($sock);

        // A backend with no fold of its own answers with the name unchanged
        // — that IS its truth (InMemory and JsonStream carry the raw name).
        $this->assertSame(
            'http.requests',
            Registry::inMemory()->exposedName('http.requests'),
        );
        unset($prom);
        if (is_file($promPath)) {
            unlink($promPath);
        }
    }
    /**
     * sugar-metrics-016 acceptance pin: a counter emitted under a raw name
     * and a descriptor registered from the SAME raw name can no longer
     * disagree — the set of families the exposition publishes (the fold set)
     * is exactly the set of names registered, and each carries its TYPE/HELP.
     * Before `newFromEmitName()` the caller had to hand-fold the dots (the
     * README's dance), and a hand-fold that missed produced a TYPE line for a
     * family nobody emitted next to a bare sample line for the one that was.
     */
    public function testFoldedRegistrationAndEmissionsPublishOneNameSet(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'metrics-foldset');
        $this->assertIsString($path);
        $b = new PrometheusFileBackend($path);
        $r = Registry::new($b);

        $emitNames = ['a:b', 'http.requests', 'ssh.session.connect'];
        foreach ($emitNames as $n) {
            $r->register(Descriptor::newFromEmitName($n, 'help for ' . $n, 'counter', ['user']));
        }
        foreach ($emitNames as $n) {
            $r->counter($n, 1.0, ['user' => 'alice']);
        }

        $exposition = $b->exposition();
        preg_match_all('/^# TYPE (\S+) /m', $exposition, $typeLines);
        $published = $typeLines[1];
        sort($published);

        $registered = array_map(
            static fn(string $n): string => $r->exposedName($n),
            $emitNames,
        );
        sort($registered);

        $this->assertSame($registered, $published, 'the fold set must equal the registered set');
        $this->assertSame(
            ['a:b', 'http_requests', 'ssh_session_connect'],
            $published,
            'the colon survives the exposition fold while dots do not',
        );
        foreach ($emitNames as $n) {
            $this->assertStringContainsString('# HELP ' . $r->exposedName($n) . ' help for ' . $n, $exposition);
            $this->assertStringContainsString($r->exposedName($n) . '{user="alice"} 1', $exposition);
        }
        unset($b);
        if (is_file($path)) {
            unlink($path);
        }
    }

    /**
     * The loud half of the same law: an UNTAGGED dotted emit claims the
     * folded family under its RAW spelling, so a folded descriptor registered
     * afterwards is an impostor to the backend's collision guard and
     * `register()` refuses. The disagreement is never silent in either
     * direction — and registering first, or emitting the folded spelling
     * (what `SessionMetrics` does), is the way to keep the pair green.
     */
    public function testFoldedDescriptorAfterUntaggedDottedEmitRefusesLoudly(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'metrics-foldclash');
        $this->assertIsString($path);
        $b = new PrometheusFileBackend($path);
        $r = Registry::new($b);
        $r->counter('ssh.session.connect', 1.0);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sanitize to the same metric name');
        $r->register(Descriptor::newFromEmitName('ssh.session.connect', 'h', 'counter'));
    }

    /**
     * sugar-metrics-021: the 4th constructor parameter is the withTags() ledger
     * seam. It is @internal and entry-validated, so every shape of a planted
     * ledger throws at the door instead of walking past register()'s guards.
     * Capture-flag form (the sugar-metrics-020 sweep lesson): a swallowed throw
     * must never pass a pin vacuously.
     */
    public function testPlantedDescriptorLedgerIsRefusedAtTheConstructorDoor(): void
    {
        $b = new InMemoryBackend();

        // (1) a value that is no Descriptor: register() would dereference it.
        $notADescriptor = null;
        try {
            new Registry($b, [], 10000, ['m' => 'not a descriptor']);
        } catch (\InvalidArgumentException $e) {
            $notADescriptor = $e;
        }
        self::assertNotNull($notADescriptor, 'a non-Descriptor ledger entry must throw');
        $this->assertStringContainsString('must be Descriptor instances', $notADescriptor->getMessage());

        // (2) an entry keyed under a name that is not its own — the register()
        // lookup keys by the descriptor's raw name, so this entry would be
        // invisible to the conflict check and a clash would slip past it.
        $desynced = null;
        try {
            new Registry($b, [], 10000, ['other' => new Descriptor('m', 'help', 'gauge')]);
        } catch (\InvalidArgumentException $e) {
            $desynced = $e;
        }
        self::assertNotNull($desynced, 'a ledger key that is not its descriptor name must throw');
        $this->assertStringContainsString('does not match its descriptor name', $desynced->getMessage());

        // (3) a name the grammar refuses: the same forge the register() door
        // pins — unserialize walks past the Descriptor constructor.
        $forged = unserialize(
            'O:29:"SugarCraft\\Metrics\\Descriptor":4:{s:4:"name";s:3:"a-b";s:4:"help";s:4:"help";s:4:"type";s:7:"counter";s:9:"labelKeys";a:0:{}}'
        );
        self::assertInstanceOf(Descriptor::class, $forged);
        $invalidName = null;
        try {
            new Registry($b, [], 10000, ['a-b' => $forged]);
        } catch (\InvalidArgumentException $e) {
            $invalidName = $e;
        }
        self::assertNotNull($invalidName, 'a ledger carrying an invalid metric name must throw');
        $this->assertStringContainsString('not a valid Prometheus metric name', $invalidName->getMessage());
    }

    /**
     * sugar-metrics-021 control: the seam stays usable for its one honest
     * caller. A well-formed ledger — exactly what withTags() hands a child —
     * is accepted verbatim and the guard rails it feeds stay armed.
     */
    public function testWellFormedLedgerStillConstructsAndGuards(): void
    {
        $b = new InMemoryBackend();
        $descriptor = new Descriptor('m', 'help', 'gauge', ['route']);
        $r = new Registry($b, [], 10000, ['m' => $descriptor]);
        // Identical re-registration stays the idempotent no-op register() promises.
        $r->register($descriptor);
        // A clash against the inherited entry still throws.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is already registered');
        $r->register(new Descriptor('m', 'clashing', 'gauge', ['route']));
    }

    /**
     * sugar-metrics-021 + -028 stated half: the mechanism is the pair of prose
     * lines a behavior test cannot infer — the ledger parameter documented as
     * the internal seam it is, and the withTags() mutate() exemption carrying
     * its date stamp (AGENTS.md dated-exemption law). Pinned against the source.
     */
    public function testLedgerSeamAndDatedWithTagsExemptionAreStatedInSource(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/Registry.php');
        $this->assertSame(
            1,
            substr_count($src, '* @param array<string,Descriptor> $descriptors @internal'),
            'the ledger parameter must be documented as the internal seam it is'
        );
        $this->assertMatchesRegularExpression(
            '/\/\/ sugar-metrics-037 \(dated 2026-\d{2}-\d{2}\)/',
            $src,
            'the withTags() mutate() exemption must carry a date stamp'
        );
    }
}

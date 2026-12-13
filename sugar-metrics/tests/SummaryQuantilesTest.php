<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Metrics\Backend\InMemoryBackend;
use SugarCraft\Metrics\Backend\JsonStreamBackend;
use SugarCraft\Metrics\Backend\MultiBackend;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Backend\StatsdBackend;
use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Registry;

/**
 * BO #26 (2026-12-13): the summary kind renders real quantile / _sum /
 * _count lines instead of a bare TYPE header. Pins here lock the wire
 * text (nearest-rank quantiles, locale-independent labels), the bounded
 * reservoir, the reserved-`quantile` gate, the kind-switch and family
 * clash guards that now know about summaries, and the other four
 * backends' summary arms.
 */
final class SummaryQuantilesTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/sugar-metrics-' . uniqid('sum', true) . '.prom';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testQuantileSumAndCountLinesAreRendered(): void
    {
        $backend = PrometheusFileBackend::new($this->path);
        for ($i = 1; $i <= 9; $i++) {
            $backend->summary('x', (float) $i);
        }
        $lines = explode("\n", $backend->exposition());
        $this->assertContains('# TYPE x summary', $lines);
        // Nearest-rank over samples 1..9: ceil(0.5*9)=5, ceil(0.9*9)=9,
        // ceil(0.99*9)=9.
        $this->assertContains('x{quantile="0.5"} 5', $lines);
        $this->assertContains('x{quantile="0.9"} 9', $lines);
        $this->assertContains('x{quantile="0.99"} 9', $lines);
        $this->assertContains('x_count 9', $lines);
        $this->assertContains('x_sum 45', $lines);
    }

    public function testSingleSampleFillsEveryQuantile(): void
    {
        $backend = PrometheusFileBackend::new($this->path);
        $backend->summary('x', 2.5);
        $lines = explode("\n", $backend->exposition());
        $this->assertContains('x{quantile="0.5"} 2.500000', $lines);
        $this->assertContains('x{quantile="0.9"} 2.500000', $lines);
        $this->assertContains('x{quantile="0.99"} 2.500000', $lines);
        $this->assertContains('x_count 1', $lines);
        $this->assertContains('x_sum 2.500000', $lines);
    }

    public function testNegativeObservationsAreAccepted(): void
    {
        // A summary is a client-side quantile sketch: sums and quantiles of
        // offset-style data go negative legitimately, so the histogram's
        // below-every-bucket negative refusal is deliberately NOT forked.
        $backend = PrometheusFileBackend::new($this->path);
        $backend->summary('delta', -1.0);
        $backend->summary('delta', 3.0);
        $lines = explode("\n", $backend->exposition());
        $this->assertContains('delta{quantile="0.5"} -1', $lines);
        $this->assertContains('delta{quantile="0.9"} 3', $lines);
        $this->assertContains('delta{quantile="0.99"} 3', $lines);
        $this->assertContains('delta_count 2', $lines);
        $this->assertContains('delta_sum 2', $lines);
    }

    public function testReservoirStaysCappedWhileCountAndSumStayExact(): void
    {
        $cap = (new \ReflectionClass(PrometheusFileBackend::class))->getConstant('SUMMARY_MAX_SAMPLES');
        $this->assertIsInt($cap);
        $backend = PrometheusFileBackend::new($this->path);
        $total = $cap + 976;
        for ($i = 1; $i <= $total; $i++) {
            $backend->summary('flood', 1.0);
        }
        $lines = explode("\n", $backend->exposition());
        // Exact count/sum survive the cap — only the raw sample list is
        // reservoir-bounded.
        $this->assertContains("flood_count {$total}", $lines);
        $this->assertContains("flood_sum {$total}", $lines);
        $prop = new \ReflectionProperty(PrometheusFileBackend::class, 'summaries');
        $prop->setAccessible(true);
        $store = $prop->getValue($backend);
        $series = array_values($store)[0];
        $this->assertLessThanOrEqual($cap, count($series['samples']));
        $this->assertSame($total, $series['count']);
    }

    public function testReservedQuantileLabelIsRefused(): void
    {
        $backend = PrometheusFileBackend::new($this->path);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('caller-supplied "quantile" label');
        $backend->summary('x', 1.0, ['quantile' => '0.5']);
    }

    public function testKindSwitchRefusesSummaryVersusHistogramBothOrders(): void
    {
        $first = PrometheusFileBackend::new($this->path);
        $first->summary('y', 1.0);
        try {
            $first->histogram('y', 2.0);
            $this->fail('histogram must refuse a key already held as summary');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already emitted as a summary', $e->getMessage());
        }

        $second = PrometheusFileBackend::new($this->path . '.2');
        try {
            $second->histogram('y', 2.0);
            $second->summary('y', 1.0);
            $this->fail('summary must refuse a key already held as histogram');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already emitted as a histogram', $e->getMessage());
        } finally {
            @unlink($this->path . '.2');
        }
    }

    public function testFamilyClashBetweenSummaryAndCounterThrowsWhicheverArrivedFirst(): void
    {
        $counterFirst = PrometheusFileBackend::new($this->path);
        $counterFirst->counter('q', 1.0, ['a' => '1']);
        $counterFirst->summary('q', 1.0, ['b' => '2']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot carry two kinds');
        $counterFirst->exposition();
    }

    public function testFamilyClashSummaryFirstAlsoThrows(): void
    {
        $summaryFirst = PrometheusFileBackend::new($this->path);
        $summaryFirst->summary('q', 1.0, ['b' => '2']);
        $summaryFirst->counter('q', 1.0, ['a' => '1']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot carry two kinds');
        $summaryFirst->exposition();
    }

    public function testFamilyClashBetweenSummaryAndHistogramThrows(): void
    {
        $backend = PrometheusFileBackend::new($this->path);
        $backend->summary('h1', 1.0, ['b' => '2']);
        $backend->histogram('h1', 2.0, ['a' => '1']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot carry two kinds');
        $backend->exposition();
    }

    public function testDerivedSumIdentityCollidesWithARealCounter(): void
    {
        // A counter literally named x_sum with the same label set as the
        // summary's derived _sum line is the same series identity twice —
        // the duplicate-series guard must catch it.
        $backend = PrometheusFileBackend::new($this->path);
        $backend->summary('x', 1.0);
        $backend->counter('x_sum', 5.0);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('duplicate series');
        $backend->exposition();
    }

    public function testDescriptorOnlySummaryStillEmitsHelpAndTypeWithoutSamples(): void
    {
        $backend = PrometheusFileBackend::new($this->path);
        $backend->describe(Descriptor::new('idle', 'idle family', 'summary'));
        $lines = explode("\n", $backend->exposition());
        $this->assertContains('# HELP idle idle family', $lines);
        $this->assertContains('# TYPE idle summary', $lines);
        $this->assertStringNotContainsString('idle{quantile=', implode("\n", $lines));
    }

    public function testRegistryAndInstrumentRouteSummaries(): void
    {
        $backend = new InMemoryBackend();
        $registry = new Registry($backend);
        $registry->summary('lat', 1.5, ['env' => 'prod']);
        $instrument = $registry->newSummary('ops', 'operations latency');
        $instrument->observe(2.0);
        $this->assertSame('ops', $instrument->name());
        $this->assertSame('operations latency', $instrument->help());
        $seen = $backend->summarySeen();
        $this->assertCount(2, $seen);
        $this->assertSame(2, array_sum($seen));
        $kinds = array_column($backend->snapshot(), 'kind');
        $this->assertContains('summary', $kinds);
    }

    public function testStatsdSummaryRidesTheHistogramToken(): void
    {
        // StatsD has no summary token; observations ride 'h' so collector-
        // side aggregation still receives the sample (dogstatsd-only '|d'
        // is rejected for vendor-neutrality).
        $sock = fopen('php://memory', 'w+');
        $this->assertIsResource($sock);
        $backend = new StatsdBackend(existingSocket: $sock);
        $backend->summary('lat', 2.5);
        $backend->flush();
        rewind($sock);
        $this->assertSame('lat:2.5|h', stream_get_contents($sock));
        fclose($sock);
    }

    public function testJsonStreamRecordsSummaryKind(): void
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $backend = new JsonStreamBackend($stream);
        $backend->summary('x', 4.0);
        rewind($stream);
        $record = json_decode((string) stream_get_contents($stream), true);
        fclose($stream);
        $this->assertSame('summary', $record['kind']);
        $this->assertSame('x', $record['name']);
        $this->assertSame(4.0, (float) $record['value']);
    }

    public function testMultiBackendFansSummaryOut(): void
    {
        $a = new InMemoryBackend();
        $b = new InMemoryBackend();
        $multi = new MultiBackend($a, $b);
        $multi->summary('x', 1.0);
        $this->assertNotEmpty($a->summaries());
        $this->assertNotEmpty($b->summaries());
    }

    public function testInMemoryReservoirHonoursCapAndSnapshot(): void
    {
        $backend = new InMemoryBackend(maxSamplesPerKey: 4);
        for ($i = 1; $i <= 10; $i++) {
            $backend->summary('flood', (float) $i);
        }
        $store = $backend->summaries();
        $series = array_values($store)[0];
        $this->assertCount(4, $series);
        $this->assertSame(10, $backend->summarySeen()[array_key_first($backend->summarySeen())]);
        $row = $backend->snapshot()[0];
        $this->assertSame('summary', $row['kind']);
        $this->assertSame(array_sum($series), $row['value']);
    }
}

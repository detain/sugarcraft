<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Registry;

/**
 * sugar-metrics-006: the first emit of an instrument carrying non-empty
 * help registers a Descriptor for its name, so the Prometheus textfile
 * picks up the family's `# HELP` line without a hand-written register()
 * call. The two skip arms are pinned here: empty help stays pure replay,
 * and a name outside the exposition grammar (dots are idiomatic on
 * StatsD) cannot carry a Descriptor — its constructor checks the RAW
 * name — so those instruments keep help as metadata instead of throwing.
 */
final class HelpAutoPlumbingTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/sugar-metrics-' . uniqid() . '.prom';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
        foreach (array_merge(glob($this->path . '.*.tmp') ?: [], glob($this->path . '.tmp.*') ?: []) as $leaked) {
            if (is_file($leaked)) {
                unlink($leaked);
            }
        }
        if (is_file($this->path . '.tmp')) {
            unlink($this->path . '.tmp');
        }
    }

    public function testFirstEmitPlumbsHelpIntoThePrometheusTextfile(): void
    {
        $r = new Registry(new PrometheusFileBackend($this->path));
        $r->newCounter('hits', 'Total hits', ['route' => '/x'])->inc();
        $r->backend()->flush();

        $content = (string) file_get_contents($this->path);
        $this->assertStringContainsString("# HELP hits Total hits\n# TYPE hits counter\n", $content);
    }

    public function testEmptyHelpInstrumentsStayPureReplay(): void
    {
        $r = new Registry(new PrometheusFileBackend($this->path));
        $r->newGauge('depth')->set(4.0);
        $r->backend()->flush();

        $content = (string) file_get_contents($this->path);
        $this->assertStringNotContainsString('# HELP', $content);
        $this->assertStringContainsString('depth 4', $content);
    }

    public function testDottedNameInstrumentsSkipThePlumbingWithoutThrowing(): void
    {
        // db.pool.size is idiomatic on StatsD and appears in the README's
        // own async example; Descriptor's constructor refuses dots, so the
        // plumbing must skip these names — emitting them must neither throw
        // nor claim a HELP line.
        $r = new Registry(new PrometheusFileBackend($this->path));
        $pool = $r->newGauge('db.pool.size', 'Open database connections');
        $pool->set(42.0);
        $r->backend()->flush();

        $content = (string) file_get_contents($this->path);
        $this->assertStringNotContainsString('# HELP', $content);
        $this->assertStringContainsString('db_pool_size 42', $content);
    }

    public function testRepeatedEmitsRegisterTheDescriptorOnce(): void
    {
        $r = new Registry(new PrometheusFileBackend($this->path));
        $hits = $r->newCounter('hits', 'Total hits');
        $hits->inc();
        $hits->inc();
        $hits->inc(2.0);
        $r->backend()->flush();

        $content = (string) file_get_contents($this->path);
        $this->assertSame(1, substr_count($content, '# HELP hits Total hits'));
        $this->assertSame(1, substr_count($content, '# TYPE hits counter'));
        $this->assertStringContainsString('hits 4', $content);
    }

    public function testIdenticalPreRegisteredDescriptorDoesNotConflict(): void
    {
        // The hand-written registration and the auto-plumbed one are the
        // same Descriptor, and Registry::register treats an identical
        // re-register as a no-op — the instrument's first emit must ride
        // that door, not trip over it.
        $r = new Registry(new PrometheusFileBackend($this->path));
        $r->register(Descriptor::new('hits', 'Total hits', 'counter'));
        $r->newCounter('hits', 'Total hits')->inc();
        $r->backend()->flush();

        $content = (string) file_get_contents($this->path);
        $this->assertSame(1, substr_count($content, '# HELP hits Total hits'));
    }

    public function testAsyncInstrumentPlumbsAheadOfItsSampleAndFoldsToItsWireKind(): void
    {
        $r = new Registry(new PrometheusFileBackend($this->path));
        $gc = $r->newAsyncCounter('gc_total', 'JVM garbage collection count', static fn (): float => 7.0);
        $gc->observe();
        $r->backend()->flush();

        $content = (string) file_get_contents($this->path);
        $this->assertStringContainsString("# HELP gc_total JVM garbage collection count\n# TYPE gc_total counter\n", $content);
    }

    public function testUpDownCounterAndSummaryPlumbTheirKinds(): void
    {
        $r = new Registry(new PrometheusFileBackend($this->path));
        $r->newUpDownCounter('pool_size', 'Active connections')->add(1.0);
        $r->newSummary('req_size', 'Request body size')->observe(128.0);
        $r->backend()->flush();

        $content = (string) file_get_contents($this->path);
        // upDownCounter folds to gauge on the wire (sugar-metrics-018);
        // summary is already a wire type.
        $this->assertStringContainsString("# HELP pool_size Active connections\n# TYPE pool_size gauge\n", $content);
        $this->assertStringContainsString("# HELP req_size Request body size\n# TYPE req_size summary\n", $content);
    }
}

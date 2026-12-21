<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use SugarCraft\Metrics\Descriptor;
use PHPUnit\Framework\TestCase;

final class DescriptorTest extends TestCase
{
    public function testConstructorAcceptsValidArguments(): void
    {
        $d = new Descriptor('http_requests_total', 'Total HTTP requests', 'counter', ['method', 'route']);
        $this->assertSame('http_requests_total', $d->name);
        $this->assertSame('Total HTTP requests', $d->help);
        $this->assertSame('counter', $d->type);
        $this->assertSame(['method', 'route'], $d->labelKeys);
    }

    public function testConstructorDefaultsToEmptyLabelKeys(): void
    {
        $d = new Descriptor('app_uptime_seconds', 'Application uptime in seconds', 'gauge');
        $this->assertSame([], $d->labelKeys);
    }

    /**
     * @param non-empty-string $type
     * @dataProvider validTypesProvider
     */
    public function testValidTypesAreAccepted(string $type): void
    {
        $d = new Descriptor('test_metric', 'Test help', $type);
        $this->assertSame($type, $d->type);
    }

    /** @return array<string, array{0:non-empty-string}> */
    public static function validTypesProvider(): array
    {
        return [
            'counter'       => ['counter'],
            'gauge'         => ['gauge'],
            'histogram'     => ['histogram'],
            'summary'       => ['summary'],
            'upDownCounter' => ['upDownCounter'],
            'asyncCounter'  => ['asyncCounter'],
            'asyncGauge'    => ['asyncGauge'],
        ];
    }

    public function testEmptyNameThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('descriptor name must not be empty');
        new Descriptor('', 'help', 'counter');
    }

    public function testEmptyHelpThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('descriptor help must not be empty');
        new Descriptor('name', '', 'counter');
    }

    public function testInvalidTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('counter, gauge, histogram, summary, upDownCounter, asyncCounter, asyncGauge');
        new Descriptor('name', 'help', 'bad_type');
    }

    public function testEmptyLabelKeyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty');
        new Descriptor('name', 'help', 'counter', ['valid', '']);
    }

    public function testDuplicateLabelKeyThrows(): void
    {
        // sugar-metrics-022: a duplicated key silently collapses the series
        // (two slots, one rendered label pair), so the ctor must refuse it —
        // and the message has to name the offending key.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicates: a');
        Descriptor::new('m', 'h', 'counter', ['a', 'a']);
    }

    public function testDistinctLabelKeysStayGreen(): void
    {
        // The gate must not false-positive on a valid list (or the empty one
        // the other pins already build with).
        $d = Descriptor::new('m', 'h', 'counter', ['a', 'b']);
        $this->assertSame(['a', 'b'], $d->labelKeys);
    }
    /**
     * sugar-metrics-016: the emit name is folded to the exposition spelling,
     * so a registration cannot silently name a different family than the
     * samples it describes. `a:b` is the case that proves the fold is the
     * EXPOSITION's and not a universal one — the colon is a legal Prometheus
     * name byte (fixed point here) and StatsD's value separator (folded
     * there), and the descriptor speaks only the former.
     */
    public function testNewFromEmitNameFoldsToTheExpositionSpelling(): void
    {
        $this->assertSame(
            'ssh_session_connect',
            Descriptor::newFromEmitName('ssh.session.connect', 'h', 'counter')->name,
            'dots fold on the exposition leg',
        );
        $this->assertSame('a_b', Descriptor::newFromEmitName('a-b', 'h', 'counter')->name);
        $this->assertSame('a:b', Descriptor::newFromEmitName('a:b', 'h', 'counter')->name, 'colons are a fixed point here');
        $this->assertSame('_7up', Descriptor::newFromEmitName('7up', 'h', 'counter')->name, 'a digit-first fold takes the prefix');
        $this->assertSame(
            'ssh_session_connect',
            Descriptor::newFromEmitName('ssh_session_connect', 'h', 'counter')->name,
            'an already-folded name is its own answer — the fold is idempotent on the exposition charset',
        );
    }

    /**
     * The fold lands IN the charset rather than being checked against it:
     * control bytes fold like every other illegal rune, which is the
     * exposition's own truth (`PrometheusFileBackend` would publish those
     * bytes under the same folded name). The grammar's remaining bite is the
     * name that folds to nothing — and the help/type/label doors run
     * unchanged on the arguments as passed.
     */
    public function testNewFromEmitNameFoldsHostileBytesIntoTheCharset(): void
    {
        $this->assertSame('a__', Descriptor::newFromEmitName("a\x01\x02", 'h', 'counter')->name);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('descriptor name must not be empty');
        Descriptor::newFromEmitName('', 'h', 'counter');
    }

    public function testNewFromEmitNameRunsTheOtherCtorDoorsUnchanged(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('descriptor type must be one of');
        Descriptor::newFromEmitName('http.requests', 'h', 'not-a-kind');
    }

    public function testNewFromEmitNameRefusesDuplicateLabelKeys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicates: a');
        Descriptor::newFromEmitName('http.requests', 'h', 'counter', ['a', 'a']);
    }

    public function testNewFromEmitNameCarriesHelpTypeAndLabelKeysUnchanged(): void
    {
        $d = Descriptor::newFromEmitName('http.requests', 'Seconds per request', 'histogram', ['user', 'term']);
        $this->assertSame('Seconds per request', $d->help);
        $this->assertSame('histogram', $d->type);
        $this->assertSame(['user', 'term'], $d->labelKeys);
    }
}

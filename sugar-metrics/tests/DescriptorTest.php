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
}

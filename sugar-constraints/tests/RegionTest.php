<?php

declare(strict_types=1);

namespace SugarCraft\Constraints\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Constraints\Region;

/**
 * SC-08 pins: withOrigin() is the translate-only door (finding 035) — size
 * rides unchanged, and the constructor's boundary guard keeps it loud for
 * negative destinations. SC-16 pins: ::new() is the house positional
 * factory (AGENTS.md) — a pure passthrough of the constructor, guard and
 * all.
 */
final class RegionTest extends TestCase
{
    public function testWithOriginTranslatesAndPreservesSize(): void
    {
        $moved = Region::fromSize(40, 10)->withOrigin(3, 5);

        $this->assertSame(3, $moved->x);
        $this->assertSame(5, $moved->y);
        $this->assertSame(40, $moved->width);
        $this->assertSame(10, $moved->height);
    }

    public function testWithOriginAllowsZeroAndKeepsImmutableOrigin(): void
    {
        $original = new Region(7, 9, 2, 3);
        $moved = $original->withOrigin(0, 0);

        $this->assertSame(0, $moved->x);
        $this->assertSame(0, $moved->y);
        $this->assertSame(7, $original->x, 'translation returns a new box; the original is untouched');
    }

    public function testNegativeDestinationRefusedAtTheBoundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Region components must be non-negative');
        Region::fromSize(40, 10)->withOrigin(-1, 0);
    }

    public function testNewIsAPassthroughOfThePositionalConstructor(): void
    {
        $viaNew = Region::new(3, 5, 40, 10);
        $viaCtor = new Region(3, 5, 40, 10);

        $this->assertEquals($viaCtor, $viaNew);
        $this->assertSame(3, $viaNew->x);
        $this->assertSame(5, $viaNew->y);
        $this->assertSame(40, $viaNew->width);
        $this->assertSame(10, $viaNew->height);
    }

    public function testNewCarriesTheConstructorsBoundaryGuard(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Region components must be non-negative; got x=0, y=0, width=0, height=-1');
        Region::new(0, 0, 0, -1);
    }
}

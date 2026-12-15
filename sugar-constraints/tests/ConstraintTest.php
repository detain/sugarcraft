<?php

declare(strict_types=1);

namespace SugarCraft\Constraints\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Constraints\Constraint\Constraint;
use SugarCraft\Constraints\Constraint\Fill;
use SugarCraft\Constraints\Constraint\Length;
use SugarCraft\Constraints\Constraint\Max;
use SugarCraft\Constraints\Constraint\Min;
use SugarCraft\Constraints\Constraint\Percentage;
use SugarCraft\Constraints\Constraint\Ratio;
use SugarCraft\Constraints\Direction;
use SugarCraft\Constraints\Region;

final class ConstraintTest extends TestCase
{
    // ── Constraint validation ──────────────────────────────────────────────

    public function testLengthRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Length(-1);
    }

    public function testMinRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Min(-1);
    }

    public function testMaxRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Max(-1);
    }

    public function testFillRejectsNegativeWeight(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Fill(-1);
    }

    public function testPercentageRejectsOutOfRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Percentage(150);
    }

    public function testPercentageRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Percentage(-1);
    }

    public function testRatioRejectsNegativeNumerator(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Ratio(-1, 3);
    }

    public function testRatioRejectsZeroDenominator(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Ratio(1, 0);
    }

    /**
     * Inclusive-boundary acceptance arms. The zero/edge values are intentional
     * inputs named in the classes' own docblocks (Max(0) is an explicit
     * collapse request, Min(0) a no-op floor; Percentage's range is 0-100
     * inclusive; Ratio(0,n) is a legal always-zero share). Before this arm the
     * file pinned only the refusal side, so flipping Percentage's `> 100`
     * guard to `>= 100` — or tightening any zero bound — would slip through
     * unnamed; construction happens in the test body, so such a mutation
     * reddens THIS named test with the label as discriminator.
     */
    public static function inclusiveBoundaryProvider(): array
    {
        return [
            'Percentage(0)' => [Percentage::class, [0], ['n' => 0]],
            'Percentage(100)' => [Percentage::class, [100], ['n' => 100]],
            'Ratio(0, 3)' => [Ratio::class, [0, 3], ['numerator' => 0, 'denominator' => 3]],
            'Max(0)' => [Max::class, [0], ['n' => 0]],
            'Min(0)' => [Min::class, [0], ['n' => 0]],
        ];
    }

    #[DataProvider('inclusiveBoundaryProvider')]
    public function testInclusiveBoundariesConstructWithExactValues(string $class, array $args, array $expected): void
    {
        $constraint = new $class(...$args);
        $this->assertInstanceOf(Constraint::class, $constraint);

        foreach ($expected as $property => $value) {
            $this->assertSame($value, $constraint->{$property});
        }
    }

    // ── Factory methods ────────────────────────────────────────────────────

    public function testConstraintFactories(): void
    {
        $l = Constraint::length(10);
        $m = Constraint::min(5);
        $f = Constraint::fill(2);

        $this->assertInstanceOf(Length::class, $l);
        $this->assertInstanceOf(Min::class, $m);
        $this->assertInstanceOf(Fill::class, $f);

        $this->assertSame(10, $l->n);
        $this->assertSame(5, $m->n);
        $this->assertSame(2, $f->weight);
    }

    public function testFillDefaultWeight(): void
    {
        $this->assertSame(1, Constraint::fill()->weight);
    }

    public function testPercentageFactory(): void
    {
        $p = Constraint::percentage(30);
        $this->assertInstanceOf(Percentage::class, $p);
        $this->assertSame(30, $p->n);
    }

    public function testRatioFactory(): void
    {
        $r = Constraint::ratio(1, 3);
        $this->assertInstanceOf(Ratio::class, $r);
        $this->assertSame(1, $r->numerator);
        $this->assertSame(3, $r->denominator);
    }

    public function testMaxFactory(): void
    {
        $m = Constraint::max(50);
        $this->assertInstanceOf(Max::class, $m);
        $this->assertSame(50, $m->n);
    }

    // ── Region ────────────────────────────────────────────────────────────

    public function testRegionProperties(): void
    {
        $r = new Region(5, 10, 80, 24);
        $this->assertSame(5, $r->x);
        $this->assertSame(10, $r->y);
        $this->assertSame(80, $r->width);
        $this->assertSame(24, $r->height);
    }

    public function testRegionFromSize(): void
    {
        $r = Region::fromSize(80, 24);
        $this->assertSame(0, $r->x);
        $this->assertSame(0, $r->y);
        $this->assertSame(80, $r->width);
        $this->assertSame(24, $r->height);
    }

    public function testRegionRejectsNegativeX(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Region(-1, 0, 10, 10);
    }

    public function testRegionRejectsNegativeY(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Region(0, -1, 10, 10);
    }

    public function testRegionRejectsNegativeWidth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Region(0, 0, -10, 10);
    }

    public function testRegionRejectsNegativeHeight(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Region(0, 0, 10, -10);
    }

    public function testRegionAllowsZeroDimensions(): void
    {
        $r = new Region(0, 0, 0, 0);
        $this->assertSame(0, $r->width);
        $this->assertSame(0, $r->height);
    }

    // ── Direction enum ─────────────────────────────────────────────────────

    public function testDirectionCases(): void
    {
        $h = Direction::Horizontal;
        $v = Direction::Vertical;
        $this->assertSame('Horizontal', $h->name);
        $this->assertSame('Vertical', $v->name);
    }
}

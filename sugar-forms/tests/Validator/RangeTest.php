<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Validator;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Validator\Range;

final class RangeTest extends TestCase
{
    public function testNumericBoundsAcceptInsideAndEdges(): void
    {
        $v = new Range(10, 100);
        $this->assertSame(true, $v->validate('10'));
        $this->assertSame(true, $v->validate('100'));
        $this->assertSame(true, $v->validate('55'));
        $this->assertSame(true, $v->validate('55.5'));
    }

    public function testNumericBoundsRejectOutsideBothSides(): void
    {
        $v = new Range(10, 100);
        $this->assertSame('Must be at least 10', $v->validate('9'));
        $this->assertSame('Must be no more than 100', $v->validate('101'));
    }

    public function testNonNumericInputGetsNumberMessageNotBoundMessage(): void
    {
        $v = new Range(10, 100);
        $this->assertSame('Must be a number', $v->validate('abc'));
        // The vacuity leg: a non-numeric input must NEVER borrow a bound message.
        $this->assertNotSame('Must be at least 10', $v->validate('abc'));
    }

    public function testEmptyAndWhitespacePassThroughToRequiredLeg(): void
    {
        $v = new Range(10, 100);
        $this->assertSame(true, $v->validate(''));
        $this->assertSame(true, $v->validate('   '));
    }

    public function testSingleSidedBounds(): void
    {
        $min = new Range(0);
        $this->assertSame(true, $min->validate('0'));
        $this->assertSame('Must be at least 0', $min->validate('-0.5'));
        $this->assertSame(true, $min->validate('999999'));

        $max = new Range(max: 12);
        $this->assertSame(true, $max->validate('-999999'));
        $this->assertSame('Must be no more than 12', $max->validate('13'));
    }

    public function testNumericSpellingsRideIsNumeric(): void
    {
        $v = new Range(-9999, 9999);
        $this->assertSame(true, $v->validate('4'));
        $this->assertSame(true, $v->validate('4.5'));
        $this->assertSame(true, $v->validate(' 4'));
        $this->assertSame(true, $v->validate('0e2'));
        // Measured on PHP 8.3.37: is_numeric accepts whitespace on either
        // side — '4 ' PASSES and must not be asserted as a number failure.
        $this->assertSame(true, $v->validate('4 '));
        $this->assertSame('Must be a number', $v->validate('4x'));
        $this->assertSame('Must be a number', $v->validate('1,5'));
    }

    public function testLengthModeWhenBothBoundsNull(): void
    {
        $v = new Range(length: 4);
        $this->assertTrue($v->isLengthMode());
        $this->assertSame(true, $v->validate('1234'));
        $this->assertSame('Must contain only digits', $v->validate('12a4'));
        $this->assertSame('Must be exactly 4 digits', $v->validate('123'));
        $this->assertSame('Must be exactly 4 digits', $v->validate('12345'));
    }

    public function testLengthModeIsDigitStringNotNumber(): void
    {
        $v = new Range(length: 4);
        // The vacuity discriminator: decimal/exponential spellings pass
        // is_numeric in numeric mode but are NOT 4 digit characters.
        $this->assertSame('Must contain only digits', $v->validate('1.2'));
        $this->assertSame('Must contain only digits', $v->validate('1e1'));
        $this->assertSame('Must contain only digits', $v->validate('-12'));
    }

    public function testFloatBoundLabelsKeepFractionAndIntegersReadPlain(): void
    {
        $this->assertSame('Must be at least 0.5', (new Range(0.5, 2))->validate('0.2'));
        $this->assertSame('Must be no more than 2.5', (new Range(0, 2.5))->validate('3'));
    }

    public function testInfiniteBoundsExtendTheInterval(): void
    {
        $v = new Range(0, \INF);
        $this->assertSame(true, $v->validate('999999999'));
        $this->assertSame('Must be at least 0', $v->validate('-1'));

        $under = new Range(-\INF, 0);
        $this->assertSame(true, $under->validate('-999999999'));
        $this->assertSame('Must be no more than 0', $under->validate('1'));
    }

    public function testDoorRefusesAllNullConstruction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Range needs a bound, or a length for digit-string mode.');
        new Range();
    }

    public function testDoorRefusesReversedBounds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum must not exceed its maximum');
        new Range(10, 5);
    }

    public function testDoorRefusesNanBound(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a finite or infinite number');
        new Range(\NAN);
    }

    public function testDoorRefusesNonPositiveLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('length must be at least 1');
        new Range(length: 0);
    }

    public function testDoorRefusesLengthMixedWithBounds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('length mode cannot carry numeric bounds');
        new Range(0, 10, 4);
    }

    public function testPromotedPropsAreReadable(): void
    {
        $v = new Range(1, 2);
        $this->assertSame(1, $v->min);
        $this->assertSame(2, $v->max);
        $this->assertNull($v->length);
    }
}

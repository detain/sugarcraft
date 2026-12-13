<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Validator;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Validator\OneOf;

final class OneOfTest extends TestCase
{
    public function testExactMembershipPasses(): void
    {
        $v = new OneOf(['red', 'green', 'blue']);
        $this->assertSame(true, $v->validate('red'));
        $this->assertSame(true, $v->validate('green'));
        $this->assertSame(true, $v->validate('blue'));
    }

    public function testForeignValueFailsWithListedOptions(): void
    {
        $v = new OneOf(['red', 'green']);
        $this->assertSame('Must be one of: red, green', $v->validate('mauve'));
    }

    public function testMembershipIsCaseSensitiveAndUntrimmed(): void
    {
        $v = new OneOf(['red']);
        $this->assertSame('Must be one of: red', $v->validate('Red'));
        $this->assertSame('Must be one of: red', $v->validate(' red'));
    }

    public function testEmptyAndWhitespacePassThroughToRequiredLeg(): void
    {
        $v = new OneOf(['red']);
        $this->assertSame(true, $v->validate(''));
        $this->assertSame(true, $v->validate('   '));
    }

    public function testNumericLookingOptionsMatchAsStrings(): void
    {
        $v = new OneOf(['1', '2', '3']);
        $this->assertSame(true, $v->validate('2'));
        // '02' is not a member; there is no numeric coercion.
        $this->assertSame('Must be one of: 1, 2, 3', $v->validate('02'));
    }

    public function testDoorRefusesEmptySet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('OneOf needs at least one allowed value.');
        new OneOf([]);
    }

    public function testDoorRefusesNonStringEntries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be strings, int given');
        new OneOf(['ok', 7]);
    }

    public function testPromotedPropsAreReadable(): void
    {
        $v = new OneOf(['a', 'b']);
        $this->assertSame(['a', 'b'], $v->allowed);
    }
}

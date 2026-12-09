<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Terminator;

final class TerminatorTest extends TestCase
{
    public function testBelIsTheDefaultTerminatorByte(): void
    {
        self::assertSame("\x07", Terminator::Bel->bytes());
    }

    public function testStringTerminatorIsEscBackslash(): void
    {
        self::assertSame("\x1b\\", Terminator::St->bytes());
    }

    public function testCaseValues(): void
    {
        self::assertSame("\x07", Terminator::Bel->value);
        self::assertSame("\x1b\\", Terminator::St->value);
    }

    public function testOnlyTwoTerminatorsExist(): void
    {
        self::assertCount(2, Terminator::cases());
    }
}

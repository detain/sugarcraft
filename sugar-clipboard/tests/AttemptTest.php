<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Attempt;

/**
 * The value object pinning one fallback-chain leg: what was tried, with
 * which argv, and whether it exited zero.
 */
final class AttemptTest extends TestCase
{
    public function testCarriesItsMechanismArgvAndOutcome(): void
    {
        $attempt = Attempt::new('xclip', ['xclip', '-selection', 'clipboard'], true);
        self::assertSame('xclip', $attempt->mechanism());
        self::assertSame(['xclip', '-selection', 'clipboard'], $attempt->argv());
        self::assertTrue($attempt->succeeded());
    }

    public function testFailureIsTheOtherPolarity(): void
    {
        $attempt = Attempt::new('wl-copy', ['wl-copy'], false);
        self::assertFalse($attempt->succeeded());
        self::assertSame('wl-copy', $attempt->mechanism());
    }

    public function testRefusesAnEmptyArgv(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Attempt::new('x', [], true);
    }

    public function testRefusesABlankProgram(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Attempt::new('', [''], true);
    }
}

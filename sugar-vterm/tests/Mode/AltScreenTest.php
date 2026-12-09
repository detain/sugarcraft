<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests\Mode;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Mode\AltScreen;

/**
 * Byte-pins for the DECSCO emit-side catalog.
 *
 * The expected values are written as HISTORICAL literals, independently of
 * the library constants under test: they are the sequences the DEC 1049
 * family defines, and the RESTORE_GUARD literal is exactly the bracket
 * candy-vcr's replay guard shipped with before this catalog existed
 * (P3-1c-vcr). Flipping any constant therefore reddens a pin rather than
 * silently re-deriving the expectation from the class.
 */
final class AltScreenTest extends TestCase
{
    public function testSaveIsTheDecScopeSaveSequence(): void
    {
        self::assertSame("\x1b[?1049s", AltScreen::SAVE);
    }

    public function testRestoreIsTheDecScopeRestoreSequence(): void
    {
        self::assertSame("\x1b[?1049u", AltScreen::RESTORE);
    }

    public function testCursorShowIsDecnopTwentyFive(): void
    {
        self::assertSame("\x1b[?25h", AltScreen::CURSOR_SHOW);
    }

    public function testSgrResetIsTheBareReset(): void
    {
        self::assertSame("\x1b[0m", AltScreen::SGR_RESET);
    }

    public function testRestoreGuardComposesTheHistoricalVcrBracketInOrder(): void
    {
        self::assertSame("\x1b[?1049u\x1b[?25h\x1b[0m", AltScreen::RESTORE_GUARD);
    }

    public function testRestoreGuardKeepsRestoreFirstAndResetLast(): void
    {
        self::assertSame(
            AltScreen::RESTORE . AltScreen::CURSOR_SHOW . AltScreen::SGR_RESET,
            AltScreen::RESTORE_GUARD,
        );
    }
}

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
        self::assertSame("\x1b[?1049s", self::constValue(AltScreen::class, 'SAVE'));
    }

    public function testRestoreIsTheDecScopeRestoreSequence(): void
    {
        self::assertSame("\x1b[?1049u", self::constValue(AltScreen::class, 'RESTORE'));
    }

    public function testCursorShowIsDectcemTwentyFive(): void
    {
        self::assertSame("\x1b[?25h", self::constValue(AltScreen::class, 'CURSOR_SHOW'));
    }

    public function testSgrResetIsTheBareReset(): void
    {
        self::assertSame("\x1b[0m", self::constValue(AltScreen::class, 'SGR_RESET'));
    }

    public function testRestoreGuardComposesTheHistoricalVcrBracketInOrder(): void
    {
        self::assertSame("\x1b[?1049u\x1b[?25h\x1b[0m", self::constValue(AltScreen::class, 'RESTORE_GUARD'));
    }

    public function testRestoreGuardKeepsRestoreFirstAndResetLast(): void
    {
        self::assertSame(
            self::constValue(AltScreen::class, 'RESTORE')
            . self::constValue(AltScreen::class, 'CURSOR_SHOW')
            . self::constValue(AltScreen::class, 'SGR_RESET'),
            self::constValue(AltScreen::class, 'RESTORE_GUARD'),
        );
    }

    /**
     * Reads a class constant through reflection so PHPStan cannot constant-
     * fold it against the historical literal in the pin: these are golden
     * byte pins and the comparison must stay a live runtime check.
     *
     * @param class-string $class
     */
    private static function constValue(string $class, string $name): string
    {
        $value = (new \ReflectionClassConstant($class, $name))->getValue();
        self::assertIsString($value);

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Mode\KeyEncoding;
use SugarCraft\Vterm\Mode\Mode;
use SugarCraft\Vterm\Terminal\Terminal as EmulatorTerminal;

/**
 * DECCKM (?1) and DECKPAM (?3) tracking on the emulator path with the
 * KeyEncoding view. Input-side state only: no reply bytes, no grid
 * change, the library emits nothing.
 */
final class AppCursorModeTest extends TestCase
{
    public function testDecckmAndDeckpamRoundTrip(): void
    {
        $term = new EmulatorTerminal(80, 24);
        self::assertFalse($term->mode()->appCursorKeys);
        self::assertFalse($term->mode()->appKeypad);

        $term->feed("\x1b[?1h\x1b[?3h");
        self::assertTrue($term->mode()->appCursorKeys);
        self::assertTrue($term->mode()->appKeypad);

        $term->feed("\x1b[?1l");
        self::assertFalse($term->mode()->appCursorKeys);
        self::assertTrue($term->mode()->appKeypad, 'modes reset independently');

        $term->feed("\x1b[?3l");
        self::assertFalse($term->mode()->appKeypad);
    }

    public function testGridBytesUnchangedByAppModeToggle(): void
    {
        $switched = new EmulatorTerminal(80, 24);
        $switched->feed("\x1b[?1hhi\x1b[?1l");
        $bare = new EmulatorTerminal(80, 24);
        $bare->feed('hi');
        self::assertSame($bare->screen()->cell(0, 0)->char, $switched->screen()->cell(0, 0)->char);
    }

    public function testKeyEncodingReflectsMode(): void
    {
        $mode = (new Mode())->withAppCursorKeys(true);
        $enc = KeyEncoding::for($mode);
        self::assertTrue($enc->appCursorKeys());
        self::assertFalse($enc->appKeypad());
        self::assertTrue($enc->equals(KeyEncoding::for($mode)));

        $fresh = KeyEncoding::for(new Mode());
        self::assertFalse($fresh->equals($enc));
    }

    public function testWithersAreImmutableAndEqualsNoticesThem(): void
    {
        $base = new Mode();
        $toggled = $base->withAppKeypad(true);
        self::assertNotSame($base, $toggled);
        self::assertFalse($base->appKeypad);
        self::assertTrue($toggled->appKeypad);
        self::assertFalse($base->equals($toggled), 'equals must see the new flags');

        $other = (new Mode())->withAppKeypad(true);
        self::assertTrue($other->equals($toggled));
    }
}

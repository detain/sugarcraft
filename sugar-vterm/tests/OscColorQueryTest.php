<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Terminal as RendererTerminal;
use SugarCraft\Vterm\Terminal\Terminal;
use SugarCraft\Vterm\Theme;

/**
 * OSC color state and query replies (BO-L1 #39): `OSC 10`/`11`/`12` set the
 * emulator's default foreground/background/cursor colors and `OSC 4` keeps
 * palette overrides; the `;?` query forms answer from that live state on the
 * reply ring, falling back to the initial white-on-black base for slots
 * never set. `OSC 104`/`110`/`111`/`112` reset them.
 *
 * Reply grammar follows xterm: `OSC Ps ; rgb:RRRR/GGGG/BBBB` (4-hex
 * components), BEL-terminated. Expected bytes are computed through the
 * library's own `Theme::rgb()` table — never hardcoded hex — so a palette
 * correction moves expectations with it.
 */
final class OscColorQueryTest extends TestCase
{
    /** xterm 16-bit form: each 8-bit component written twice, lowercase. */
    private static function rgb(int $r, int $g, int $b): string
    {
        return sprintf('rgb:%02x%02x/%02x%02x/%02x%02x', $r, $r, $g, $g, $b, $b);
    }

    /** The reply the emulator owes for a 256-color slot. */
    private static function base(int $index): string
    {
        [$r, $g, $b] = Theme::rgb($index);
        return self::rgb($r, $g, $b);
    }

    public function testInitialQueriesAnswerTheWhiteOnBlackBase(): void
    {
        // Unset slots report the initial defaults the full emulator starts
        // with: white (slot 7) on black (slot 0), cursor like foreground.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]10;?\x07\x1b]11;?\x07\x1b]12;?\x07");
        $this->assertSame([
            "\x1b]10;" . self::base(7) . "\x07",
            "\x1b]11;" . self::base(0) . "\x07",
            "\x1b]12;" . self::base(7) . "\x07",
        ], $t->replies());
    }

    public function testEmptyPayloadQueriesLikeTheMark(): void
    {
        // 'OSC 10;' with nothing after the separator is a query in xterm's
        // grammar too — it answers rather than storing an empty color.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]10;\x07");
        $this->assertSame(["\x1b]10;" . self::base(7) . "\x07"], $t->replies());
    }

    public function testSetStoresSilentlyAndQueryReportsTheStoredColor(): void
    {
        // Setting is a store, not a reply; the query then reports exactly
        // what was stored, scaled from xterm's 1-4-hex component form.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]10;rgb:ff/0/0\x07");
        $this->assertSame([], $t->replies(), 'a set must not answer');

        $t->feed("\x1b]10;?\x07");
        $this->assertSame(["\x1b]10;" . self::rgb(255, 0, 0) . "\x07"], $t->replies());
    }

    public function testOneDigitHexComponentsScaleMsbFirst(): void
    {
        // 'rgb:1/2/3' is MSB-aligned: 1 → 0x10, not 0x01 — and the reply
        // widens the stored byte again to 16-bit form.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]11;rgb:1/2/3\x07\x1b]11;?\x07");
        $this->assertSame(["\x1b]11;rgb:1010/2020/3030\x07"], $t->replies());
    }

    public function testCssHexFormSetsAndQueries(): void
    {
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]12;#ff8800\x07\x1b]12;?\x07");
        $this->assertSame(["\x1b]12;rgb:ffff/8888/0000\x07"], $t->replies());
    }

    public function testResetRestoresTheInitialSlot(): void
    {
        // OSC 110/111/112 clear one slot back to the base; the next query
        // answers initial again.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]10;rgb:ff/0/0\x07\x1b]110\x07\x1b]10;?\x07");
        $this->assertSame(["\x1b]10;" . self::base(7) . "\x07"], $t->replies());

        $t->feed("\x1b]11;rgb:0/ff/0\x07\x1b]111;\x07\x1b]11;?\x07");
        $this->assertSame(["\x1b]11;" . self::base(0) . "\x07"], $t->replies());

        $t->feed("\x1b]12;#0000ff\x07\x1b]112;\x07\x1b]12;?\x07");
        $this->assertSame(["\x1b]12;" . self::base(7) . "\x07"], $t->replies());
    }

    public function testPaletteOverrideQueriesAnswerOverrideThenBase(): void
    {
        // OSC 4 keeps live overrides; '4;idx;?' answers the override when
        // set and the built-in 256-color base when not, so every legal
        // index has an honest answer.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]4;9;?\x07");
        $this->assertSame(["\x1b]4;9;" . self::base(9) . "\x07"], $t->replies(), 'unset slot answers base');

        $t->feed("\x1b]4;3;rgb:ff/00/00\x07");
        $this->assertSame([], $t->replies(), 'a palette set must not answer');

        $t->feed("\x1b]4;3;?\x07");
        $this->assertSame(["\x1b]4;3;" . self::rgb(255, 0, 0) . "\x07"], $t->replies(), 'set slot answers the override');
    }

    public function testBulkPairsWalkInOrderAndOnlyQueriesAnswer(): void
    {
        // 'OSC 4 ; a ; spec ; b ; ?' processes pairs left to right: the
        // first is a store (silent), the second a query (one reply) — and
        // an out-of-range index is ignored with no reply.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]4;3;rgb:00/ff/00;5;?\x07");
        $this->assertSame(["\x1b]4;5;" . self::base(5) . "\x07"], $t->replies());

        $t->feed("\x1b]4;999;?\x07");
        $this->assertSame([], $t->replies(), 'out-of-range index answers nothing');
    }

    public function testPaletteResetClearsOneSlotOrAll(): void
    {
        // OSC 104 ; idx drops one override; bare OSC 104 clears the table.
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]4;3;rgb:ff/0/0\x07\x1b]104;3\x07\x1b]4;3;?\x07");
        $this->assertSame(["\x1b]4;3;" . self::base(3) . "\x07"], $t->replies(), 'reset slot answers base again');

        $t->feed("\x1b]4;3;rgb:ff/0/0;4;rgb:0/0/ff\x07");
        $this->assertSame([], $t->replies());
        $t->feed("\x1b]104;\x07");
        $this->assertSame([], $t->replies(), 'a reset must not answer');
        $t->feed("\x1b]4;3;?\x07\x1b]4;4;?\x07");
        $this->assertSame([
            "\x1b]4;3;" . self::base(3) . "\x07",
            "\x1b]4;4;" . self::base(4) . "\x07",
        ], $t->replies(), 'bare OSC 104 must clear every override');
    }

    public function testUnrecognisedSpecsStoreNothingAndAnswerNothing(): void
    {
        $t = Terminal::new(80, 24);
        $t->feed("\x1b]10;bogus\x07\x1b]10;?\x07");
        $this->assertSame(["\x1b]10;" . self::base(7) . "\x07"], $t->replies(), 'bad spec must not poison the slot');
    }

    public function testColorQueriesRideTheRespondCallback(): void
    {
        // OSC-sourced color replies join the same delivery paths as DA/DSR:
        // the feed callback and the drain both see them, in request order.
        $t = Terminal::new(80, 24);
        $seen = [];
        $t->feed("\x1b]11;?\x07", function (string $reply) use (&$seen): void {
            $seen[] = $reply;
        });
        $this->assertSame(["\x1b]11;" . self::base(0) . "\x07"], $seen);
    }

    public function testRendererPathKeepsNoReplyChannel(): void
    {
        // The lightweight renderer facade never had a reply channel; this
        // build must not change that byte for byte — the same requests it
        // discards today, it discards tomorrow, and the sixel sink hook
        // keeps its old abstain contract (a string return is ignored).
        $light = RendererTerminal::new(20, 3);
        $seen = 0;
        $light->attachOnDcs(static function () use (&$seen): string {
            $seen++;
            return 'IGNORED-ON-THIS-PATH';
        });
        $light->feed("AB\x1b]10;?\x07\x1b]11;rgb:ff/0/0\x07\x1bP\$ qm\x1b\\");
        $this->assertSame(1, $seen, 'the sink still sees the DCS request');
        $this->assertSame(1, (new \ReflectionMethod($light, 'feed'))->getNumberOfParameters(), 'the renderer facade feed() carries no respond callback, so no reply drain exists on this path');
    }
}

<?php

declare(strict_types=1);

/*
 * SO-06 (sugar-overlay-004/005/063/071) — the ONE SGR parser.
 *
 * The pen merge and the splice neutralizer used to be two hand-rolled
 * explode(';') walks that drifted on the same rules. These pins hold the
 * rules ONCE (colon sub-parameters, semicolon operand arity, the no-op
 * shape of malformed extended legs) and then hold the two consumers in
 * lockstep: a corpus runs through BOTH penFromSgr and isolation, and the
 * verdicts must agree byte-for-byte.
 */

namespace SugarCraft\Overlay\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\CellBuffer\Style;
use SugarCraft\Overlay\MarkedFrame;
use SugarCraft\Overlay\SgrWalker;
use SugarCraft\Overlay\Veil;

final class SgrWalkerTest extends TestCase
{
    /** @param array{fg:?int,bg:?int,attrs:int} $pen */
    private static function fold(string $params, ?array $pen = null): array
    {
        return SgrWalker::fold($params, $pen ?? ['fg' => null, 'bg' => null, 'attrs' => 0]);
    }

    public function testColonFormKeepsBothTheColorAndTheTrailingBold(): void
    {
        // sugar-overlay-005's primary: the old else-arm's `$i = $count`
        // dropped the bold, and the color along with it.
        $pen = self::fold('38:2:1:2:3;1');
        $this->assertSame(0x010203, $pen['fg']);
        $this->assertSame(Style::ATTR_BOLD, $pen['attrs']);
    }

    public function testColonColorSpaceFieldIsSkippedForBothEmptyAndNamedId(): void
    {
        // T.416: 38:2:<cs>:r:g:b. The empty-cs spelling is the common one.
        $this->assertSame(0x010203, self::fold('38:2::1:2:3')['fg']);
        $this->assertSame(0x020304, self::fold('48:2:1:2:3:4')['bg']);
        $this->assertSame(SgrWalker::xterm256ToHex(42), self::fold('38:5::42')['fg'], 'an empty cs field before a palette index is skipped');
    }

    public function testSemicolonPaletteGathersExactlyItsOperandAndLeavesTheRestLive(): void
    {
        // "38;5;n" is a TWO-leg sequence: the old walk's blind `$i += 4`
        // shape (and an over-gathering new one alike) must not eat ";7".
        $pen = self::fold('38;5;42;7');
        $this->assertSame(SgrWalker::xterm256ToHex(42), $pen['fg']);
        $this->assertSame(Style::ATTR_REVERSE, $pen['attrs']);
    }

    public function testSemicolonTruecolorGathersThreeChannelsAndLeavesTheRestLive(): void
    {
        $pen = self::fold('38;2;10;20;30;1');
        $this->assertSame(0x0A141E, $pen['fg']);
        $this->assertSame(Style::ATTR_BOLD, $pen['attrs']);
    }

    public function testUnknownExtendedModeIsANoOpAndDoesNotSwallowFollowingLegs(): void
    {
        // "38;7;1": mode 7 is no color space — the leg no-ops, and 1 lands
        // as bold. (The old pen walk's `$i = $count` dropped the bold too;
        // "keep scanning" is the rule one parser can promise both callers.)
        $pen = self::fold('38;7;1');
        $this->assertNull($pen['fg']);
        $this->assertSame(Style::ATTR_BOLD, $pen['attrs']);
    }

    public function testBareTrailing38KeepsThePriorPen(): void
    {
        // sugar-overlay-071: an incomplete extended leg changes NOTHING.
        $carried = ['fg' => 0x112233, 'bg' => 0x445566, 'attrs' => Style::ATTR_BOLD];
        $this->assertSame($carried, self::fold('38', $carried));
        $this->assertSame($carried, self::fold('48', $carried));
        $this->assertSame($carried, self::fold('38;2;1;2', $carried), 'four operands needed, three given');
    }

    public function testEmptyParameterStringIsTheResetItAlwaysWas(): void
    {
        // ECMA-48 equates \e[m with SGR 0 — both old walkers reached that
        // via intval('') = 0; the fold keeps it explicitly.
        $pen = self::fold('', ['fg' => 0x010203, 'bg' => 0x040506, 'attrs' => 7]);
        $this->assertSame(['fg' => null, 'bg' => null, 'attrs' => 0], $pen);
    }

    public function testChannelsSaturateNeverWrap(): void
    {
        $this->assertSame(0xFF0007, self::fold('38;2;300;-5;7')['fg']);
        $this->assertSame(SgrWalker::xterm256ToHex(255), SgrWalker::xterm256ToHex(999), 'palette indices clamp at 255');
    }

    // ─── the two consumers must never disagree ───────────────────────────────

    public function testIsolationResetsExactlyWhenThePenEndsOnANonDefaultColor(): void
    {
        // The differential acceptance pin (sugar-overlay-004): one SGR
        // stream through BOTH consumers — the compositor's pen merge and
        // the splice neutralizer — verdicts byte-identical.
        $corpus = [
            '', '0', '1', '31', '90', '39', '49',
            '38;5;42', '38;2;1;2;3', '48;5;9;1', '38:2:1:2:3;1', '38:2::1:2:3',
            '48:2:1:2:3:4', '38;7;1', '38', '48', '38;2;1;2', '38;5;42;39;7',
            '31;39', '31;;1', '38;2;300;-5;7;1', '1;38:5:8', '38:5:',
        ];

        $penFromSgr = new ReflectionMethod(Veil::class, 'penFromSgr');

        foreach ($corpus as $params) {
            $style = $penFromSgr->invoke(null, $params, null);
            $armed = $style !== null && ($style->fg() !== null || $style->bg() !== null);

            $emitted = MarkedFrame::isolation("\e[{$params}m" . 'x');
            $this->assertSame(
                $armed ? "\e[39m\e[49m" : '',
                $emitted,
                sprintf('isolation of \\e[%sm must agree with the pen verdict', $params)
            );
        }
    }

    public function testNoPhantomResetForAColorThePenNeverArmed(): void
    {
        // sugar-overlay-071's line-ending case, named at the consumer: a
        // row that just drops `\e[38m` at the end must NOT gain a 39/49.
        $this->assertSame('', MarkedFrame::isolation("plain \e[38m"));
        $this->assertSame('', MarkedFrame::isolation("plain \e[48m"));
        $this->assertSame('', MarkedFrame::isolation("plain \e[38;9m"), 'unknown mode is no-op too');
    }

    public function testAttributesDeliberatelyBleedAcrossSeams(): void
    {
        // sugar-overlay-063, the documented rule: the neutralizer resets
        // COLOUR only. Bold/underline/reverse ride across the splice seam —
        // widening it to SGR 0 would clobber link pens and chrome alike.
        $neutralizer = MarkedFrame::isolation("\e[1;4;7;31mX");
        $this->assertSame("\e[39m\e[49m", $neutralizer);
        foreach ([22, 23, 24, 27, 0] as $attrOff) {
            $this->assertStringNotContainsString("\e[{$attrOff}m", $neutralizer);
        }
    }

    // ─── sugar-overlay-031: the three public statics pinned at their OWN doors ───
    // Until now the clamp/malformed rules were exercised only through fold();
    // a consumer that stopped routing through the walker could silently re-grow
    // a hand-rolled else-arm and every existing pin would stay green. Direct
    // calls hold the rules themselves, with no visibility change.

    public function testChannelSaturatesAtTheClampEdgesDirectly(): void
    {
        // Saturate-never-wrap, called directly: 300 paints as 255, never the
        // 300 & 0xFF = 44 a bit-mask would produce; -5 floors at 0, never the
        // 251 a wrap would produce. Interior values pass through untouched.
        $this->assertSame(0, SgrWalker::channel(0), 'lower edge passes through');
        $this->assertSame(255, SgrWalker::channel(255), 'upper edge passes through');
        $this->assertSame(255, SgrWalker::channel(256), 'just above the ceiling saturates');
        $this->assertSame(255, SgrWalker::channel(300), 'far above the ceiling saturates');
        $this->assertSame(0, SgrWalker::channel(-1), 'just below the floor');
        $this->assertSame(0, SgrWalker::channel(-5), 'a masked wrap would land on 251 here');
        $this->assertSame(42, SgrWalker::channel(42), 'interior passes through');
    }

    public function testLegsResetsAndColonSplitsCalledDirectly(): void
    {
        // The intval('') = 0 reset leg called directly (not only via fold):
        // legs('') yields exactly one zero-code leg with no sub-parameters —
        // ECMA-48 equates \e[m with SGR 0 through THIS door.
        $this->assertSame([[0, []]], SgrWalker::legs(''), 'empty parameter string is one reset leg');
        $this->assertSame([[0, []]], SgrWalker::legs('0'), 'the explicit zero leg parses identically');
        $this->assertSame([[1, []], [38, ['5', '8']]], SgrWalker::legs('1;38:5:8'),
            'a bare attribute leg carries no sub-parameters; a colon leg carries all of them');
        $this->assertSame([[38, ['2', '', '1', '2', '3']]], SgrWalker::legs('38:2::1:2:3'),
            'the empty color-space field stays a leg element for extendedColor to consume');
        $this->assertSame([[0, ['x']]], SgrWalker::legs('abc:x'),
            'a non-numeric leg head intval()s to 0 exactly as both old walkers read it');
    }

    public function testExtendedColorMalformedAndWellFormedLegsCalledDirectly(): void
    {
        // Well-formed controls first — they keep every null arm non-vacuous.
        $this->assertSame(0x010203, SgrWalker::extendedColor(['2', '1', '2', '3'], false));
        $this->assertSame(0x010203, SgrWalker::extendedColor(['2', '1', '2', '3'], true),
            'three trailing operands mean NO color-space id to shift');
        $this->assertSame(0x010203, SgrWalker::extendedColor(['2', '', '1', '2', '3'], true),
            'the empty-cs spelling resolves to the same color');
        $this->assertSame(0x020304, SgrWalker::extendedColor(['2', '1', '2', '3', '4'], true),
            'four-or-more trailing operands mean the first is the id');
        $this->assertSame(SgrWalker::xterm256ToHex(42), SgrWalker::extendedColor(['5', '42'], false));
        $this->assertSame(0xFFFF00, SgrWalker::extendedColor(['2', '300', '256', '0'], false),
            'truecolor operands ride the channel clamp: saturate, never wrap');

        // Malformed legs: every one of these doors answers null — the no-op
        // rule that keeps the prior pen standing and fold() scanning.
        $this->assertNull(SgrWalker::extendedColor([], false), 'no operands at all');
        $this->assertNull(SgrWalker::extendedColor([''], false), 'an empty mode is no mode');
        $this->assertNull(SgrWalker::extendedColor(['7'], false), 'an unknown mode no-ops');
        $this->assertNull(SgrWalker::extendedColor(['2'], false), 'truecolor with nothing after the mode');
        $this->assertNull(SgrWalker::extendedColor(['2', '1', '2'], false), 'truecolor short by one channel');
        $this->assertNull(SgrWalker::extendedColor(['2', '1'], true), 'colon truecolor too short even before the id rule');
        $this->assertNull(SgrWalker::extendedColor(['5'], false), 'palette with no index');

        // Documented intval-to-0 shapes, NOT refusals (both old walkers read
        // them this way; the isolation corpus pins the consumers agree):
        $this->assertSame(SgrWalker::xterm256ToHex(0), SgrWalker::extendedColor(['5', 'x'], false),
            'a non-numeric palette index intval()s to 0, not to null');
        $this->assertSame(SgrWalker::xterm256ToHex(0), SgrWalker::extendedColor(['5', ''], true),
            'the 38:5: spelling reaches index 0 through the same door');
    }
}

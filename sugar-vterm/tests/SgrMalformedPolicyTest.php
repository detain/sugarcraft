<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Handler\SgrHandler;
use SugarCraft\Vterm\Sgr\MalformedPolicy;
use SugarCraft\Vterm\Sgr\Sgr;
use SugarCraft\Vterm\Sgr\UnderlineStyle;

/**
 * Pins both polarities of the malformed-SGR policy switch (VT-PALETTE-1 item 2).
 *
 * RepaintDefaults is vterm's long-standing behavior: a malformed TOP-LEVEL SGR
 * slot (the parser's -1 for an omitted parameter) resolves to zero, and zero is
 * a full reset — so `CSI 1 ; <empty> ; 4 m` erases the bold it just painted.
 * candy-codeshot's SgrStateHandler instead keeps the previous style across a
 * malformed frame ("changing it here would repaint malformed input"); the
 * KeepPrevious case gives that consumer an opt-in door without moving the
 * bytes any current consumer sees.
 *
 * The policy governs top-level slots only. An empty slot INSIDE a colon group
 * (`58:2::R:G:B` style, where the omitted colour-space id is the well-known
 * skip marker) is owned by the group decoders, and pin (e) proves it: the same
 * frame resolves identically under both policies.
 *
 * Deterministic: zero sleeps, zero wall-clock, zero I/O.
 */
final class SgrMalformedPolicyTest extends TestCase
{
    /**
     * (a) Default policy: the -1 slot resolves to 0 and 0 resets, so the bold
     * painted before the malformed slot is ERASED and 4 then underlines.
     * This is the PRE-corpus truth: dash-mid repaints defaults.
     */
    public function testRepaintDefaultsResolvesMalformedSlotToZeroAndResetsThePen(): void
    {
        $pen = Sgr::applyParams([1, -1, 4]);

        self::assertTrue($pen->equals(Sgr::applyParams([1, 0, 4])), 'malformed slot must behave exactly as a literal 0');
        self::assertFalse($pen->bold, 'the reset implied by the malformed slot must erase bold');
        self::assertTrue($pen->underline);
        self::assertSame(UnderlineStyle::Single, $pen->underlineStyle);
        self::assertFalse(
            $pen->equals(Sgr::applyParams([1, -1, 4], Sgr::empty(), null, MalformedPolicy::KeepPrevious)),
            'cross-policy witness: if both policies ever collapsed to one path, this pen would equal the keep-previous pen'
        );
    }

    /**
     * (b) KeepPrevious: the malformed slot is consumed, the pen rides on
     * untouched, so `1 ; <empty> ; 4` lands where `1 ; 4` lands.
     */
    public function testKeepPreviousRidesThePenAcrossMalformedTopLevelSlots(): void
    {
        $pen = Sgr::applyParams([1, -1, 4], Sgr::empty(), null, MalformedPolicy::KeepPrevious);

        self::assertTrue($pen->equals(Sgr::applyParams([1, 4])), 'keep-previous must equal the pen as if the malformed slot never existed');
        self::assertTrue($pen->bold);
        self::assertTrue($pen->underline);
        self::assertSame(UnderlineStyle::Single, $pen->underlineStyle);
        self::assertFalse(
            $pen->equals(Sgr::applyParams([1, -1, 4])),
            'cross-policy witness: the keep-previous pen must NOT be the repaint-defaults pen of the same vector — '
                . 'a neutered KeepPrevious branch (this pen collapsing to [1,0,4]) reddens exactly here'
        );
    }

    /**
     * (c) A trailing malformed slot: reset under the default, seed preserved
     * under keep-previous.
     */
    public function testTrailingMalformedSlotResetsByDefaultAndKeepsTheSeedUnderOptIn(): void
    {
        $seed = Sgr::applyParams([1, 31]);

        self::assertTrue(
            Sgr::applyParams([1, -1], $seed)->equals(Sgr::empty()),
            'repaint-defaults must resolve the trailing -1 to 0 and reset everything the seed painted'
        );
        self::assertTrue(
            Sgr::applyParams([1, -1], $seed, null, MalformedPolicy::KeepPrevious)->equals($seed),
            'keep-previous must leave the seed pen standing'
        );
    }

    /**
     * (d) An empty parameter list is a well-formed SGR 0, NOT a malformed
     * frame: `CSI m` resets under BOTH policies (codeshot defaults identically).
     */
    public function testEmptyParameterListResetsUnderBothPolicies(): void
    {
        $seed = Sgr::applyParams([1, 4, 38, 5, 197]);

        self::assertTrue(Sgr::applyParams([], $seed)->equals(Sgr::empty()));
        self::assertTrue(Sgr::applyParams([], $seed, null, MalformedPolicy::KeepPrevious)->equals(Sgr::empty()));
    }

    /**
     * (e) An omitted parameter INSIDE a colon group is the group's own skip
     * marker (ECMA-48 `38:2::R:G:B` with the colour-space id left out). The
     * group decoder consumes the whole run in one step, so the slot never
     * reaches the top-level policy switch: both policies resolve the same pen.
     */
    public function testColonInteriorEmptySlotsBypassTheTopLevelPolicy(): void
    {
        $params = [38, 2, -1, 255, 0, 0];
        $flags = [true, true, true, true, true, true];

        $repaint = Sgr::applyParams($params, Sgr::applyParams([1]), $flags);
        $keep = Sgr::applyParams($params, Sgr::applyParams([1]), $flags, MalformedPolicy::KeepPrevious);

        self::assertTrue($repaint->equals($keep), 'colon-interior empties are owned by the group decoders, not the policy switch');
        self::assertTrue($keep->bold, 'the seed bold must survive a well-formed colon group');
        self::assertNotNull($keep->foreground);
        self::assertSame(3, $keep->foreground->kind, 'must resolve as truecolor');
        self::assertSame((255 << 16) | (0 << 8) | 0, $keep->foreground->value);
    }

    /**
     * (f) Policy inertness: every well-formed frame lands identically under
     * both policies (the opt-in cannot leak into clean input).
     */
    public function testCleanInputLandsIdenticallyUnderBothPolicies(): void
    {
        $vectors = [[1, 31], [1, 4, 38, 5, 197, 48, 2, 10, 20, 30], [39, 49], [0], [24], [58, 5, 33], [38, 2, 1, 2, 3]];

        foreach ($vectors as $vector) {
            $repaint = Sgr::applyParams($vector);
            $keep = Sgr::applyParams($vector, Sgr::empty(), null, MalformedPolicy::KeepPrevious);
            self::assertTrue(
                $repaint->equals($keep),
                'policy must be inert on clean input: ' . json_encode($vector)
            );
        }
    }

    /**
     * (g) The handler door forwards the policy; the defaulted 3-arg call keeps
     * the historical signature shape byte-for-byte.
     */
    public function testHandlerForwardsThePolicyAndDefaultsToRepaint(): void
    {
        $handler = new SgrHandler();

        self::assertTrue(
            $handler->apply([1, -1, 4], Sgr::empty())->equals(Sgr::applyParams([1, -1, 4])),
            'a defaulted handler call must match the defaulted static call'
        );
        self::assertTrue(
            $handler->apply([1, -1, 4], Sgr::empty(), null, MalformedPolicy::KeepPrevious)
                ->equals(Sgr::applyParams([1, -1, 4], Sgr::empty(), null, MalformedPolicy::KeepPrevious)),
            'the handler must forward the policy verbatim'
        );
    }

    /**
     * (h) Backward-compat shape: the three-argument call sites that predate
     * this switch keep resetting on malformed slots (the default is exactly
     * the old behavior, not a new one).
     */
    public function testDefaultArgumentPreservesHistoricalThreeArgCallBehavior(): void
    {
        $pen = Sgr::applyParams([1, -1, 3]);

        self::assertFalse($pen->bold, 'three-arg legacy call shape: malformed slot repaints defaults, resetting the frame');
        self::assertTrue($pen->italic, 'the post-reset arms still paint after the implied zero');
        self::assertNull($pen->foreground, 'the implied zero resets to the empty pen, whose foreground is null (39/49 paint Color::default(), 0 resets to null)');
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Handler\ScreenHandler;
use SugarCraft\Vterm\Mode\Mode;

/**
 * Alt-screen variant cross-guard (finding sugar-vterm-001): the three enter
 * methods each own the ONE saved-buffer / saved-cursor AUX slot, so an enter
 * issued while a DIFFERENT variant is live must be inert — otherwise the
 * second swap overwrites the slot with alt-screen state and the stranded
 * variant makes the matching reset early-return, losing the main screen.
 *
 * The two hazard feeds pinned here:
 * - `?1049h ?47h ?1049l ?47l` — the DECSET 47 used to park the ALT buffer in
 *   savedBuffer, `?1049l` no-oped against the stranded ALT_NO_SAVE variant
 *   and `?47l` handed the alt buffer back as "main".
 * - `?1049h ?1048h ... ?1049l` — DECSET 1048 overwrote savedCursor (and
 *   re-swapped the buffer), stranding the variant at ALT_CURSOR_ONLY so the
 *   `?1049l` could never restore.
 *
 * The sanctioned exception stays open: `?1049h` arriving while 1048 is live
 * UPGRADES (xterm-411 runs save+swap+clear on the 1049 set regardless of the
 * cursor-save state — see ModeHandlerTest and the enterAltScreen() docblock).
 */
final class AltScreenCrossGuardTest extends TestCase
{
    private function feed(string $bytes, int $cols = 10, int $rows = 5): ScreenHandler
    {
        $h = new ScreenHandler(new Buffer($cols, $rows));
        (new Parser($h))->feed($bytes);
        return $h;
    }

    // ─── Wire-level regression feeds ────────────────────────────────────────

    public function testAltFullThenNoSaveInterleaveLeavesMainScreenIntact(): void
    {
        // The acceptance feed: `?1049h ?47h ?1049l ?47l` must land the main
        // screen intact. Pre-fix, `?47h` clobbered savedBuffer with the alt
        // buffer, `?1049l` early-returned against the stranded ALT_NO_SAVE
        // variant, and `?47l` restored the ALT buffer as "main".
        $h = $this->feed(
            'MAIN'                  // main-screen content at (0,0)
            . "\x1b[?1049h"         // enter full alt (AUX save of main)
            . 'ALT'                 // alt-screen content
            . "\x1b[?47h"           // cross-variant entry — must be inert
            . "\x1b[?1049l"         // leave full alt → restore main
            . "\x1b[?47l"           // already ALT_NONE — inert
        );

        $this->assertSame('M', $h->buffer->cell(0, 0)->grapheme, 'main screen survived the interleave');
        $this->assertSame('A', $h->buffer->cell(0, 1)->grapheme);
        $this->assertSame(Mode::ALT_NONE, $h->mode->altScreenVariant);
        $this->assertFalse($h->mode->isAltScreen());
    }

    public function testAltFullThenCursorOnlyInterleaveLeavesMainScreenIntact(): void
    {
        // `?1049h ?1048h ?1049l`: pre-fix the 1048 entry overwrote the AUX
        // saved cursor with the alt-screen one, re-swapped the buffer and
        // stranded the variant at ALT_CURSOR_ONLY, so the `?1049l`
        // early-returned and the main screen never came back.
        $h = $this->feed(
            'MAIN'
            . "\x1b[?1049h"
            . 'ALT'
            . "\x1b[?1048h"         // cross-variant entry — must be inert
            . "\x1b[?1049l"         // restores main
        );

        $this->assertSame('M', $h->buffer->cell(0, 0)->grapheme, 'main screen survived the 1048 interleave');
        $this->assertSame(Mode::ALT_NONE, $h->mode->altScreenVariant);
    }

    public function testCursorOnlyResetInsideFullAltIsInert(): void
    {
        // The mirrored reset order `?1049h ?1048h ?1048l ?1049l`: the 1048
        // enter and its leave are both inert against the live ALT_FULL
        // variant, and the `?1049l` still restores the main screen.
        $h = $this->feed(
            'MAIN'
            . "\x1b[?1049h"
            . 'ALT'
            . "\x1b[?1048h"
            . "\x1b[?1048l"
            . "\x1b[?1049l"
        );

        $this->assertSame('M', $h->buffer->cell(0, 0)->grapheme);
        $this->assertSame(Mode::ALT_NONE, $h->mode->altScreenVariant);
    }

    // ─── Method-level cross-variant guards ──────────────────────────────────

    public function testEnterNoSaveIsInertInsideFullAlt(): void
    {
        $h = new ScreenHandler(new Buffer(10, 5));
        $h->enterAltScreen();
        $altBuffer = $h->buffer;

        $h->enterAltScreenNoSave();

        $this->assertSame(Mode::ALT_FULL, $h->mode->altScreenVariant, 'variant must stay ALT_FULL');
        $this->assertSame($altBuffer, $h->buffer, 'no second swap: the alt buffer is still live');
    }

    public function testEnterCursorOnlyIsInertInsideFullAlt(): void
    {
        $h = new ScreenHandler(new Buffer(10, 5));
        $h->enterAltScreen();
        $altBuffer = $h->buffer;

        $h->enterAltScreenCursorOnly();

        $this->assertSame(Mode::ALT_FULL, $h->mode->altScreenVariant);
        $this->assertSame($altBuffer, $h->buffer, 'no second swap: the alt buffer is still live');
    }

    public function testEnterNoSaveIsInertInsideCursorOnlyAlt(): void
    {
        $h = new ScreenHandler(new Buffer(10, 5));
        $h->cursor = $h->cursor->withRow(1)->withCol(2);
        $h->enterAltScreenCursorOnly();
        $altBuffer = $h->buffer;

        $h->enterAltScreenNoSave();

        $this->assertSame(Mode::ALT_CURSOR_ONLY, $h->mode->altScreenVariant);
        $this->assertSame($altBuffer, $h->buffer, 'aborted 47 entry did not re-swap');

        // The 1048 exit still finds its saved cursor. NOTE this port's 1048
        // model swaps the buffer WITHOUT saving it (see the enterAltScreen-
        // CursorOnly docblock), so the exit restores position only — the
        // guard's job is that savedCursor was never clobbered by a phantom
        // 47 swap.
        $h->leaveAltScreenCursorOnly();
        $this->assertSame(1, $h->cursor->row, 'saved cursor survived the aborted 47 entry');
        $this->assertSame(2, $h->cursor->col);
        $this->assertSame(Mode::ALT_NONE, $h->mode->altScreenVariant);
    }

    public function testEnterCursorOnlyIsInertInsideNoSaveAlt(): void
    {
        $h = new ScreenHandler(new Buffer(10, 5));
        $h->buffer->put(0, 0, new \SugarCraft\Vterm\Cell(grapheme: 'M'));
        $h->enterAltScreenNoSave();
        $altBuffer = $h->buffer;

        $h->enterAltScreenCursorOnly();

        $this->assertSame(Mode::ALT_NO_SAVE, $h->mode->altScreenVariant);
        $this->assertSame($altBuffer, $h->buffer);

        $h->leaveAltScreenNoSave();
        $this->assertSame('M', $h->buffer->cell(0, 0)->grapheme);
    }

    public function testSameVariantReEntryStaysIdempotent(): void
    {
        // The pre-existing same-variant idempotence is subsumed by the
        // isAltScreen() guards — pin it so the broadening cannot regress it.
        $h = new ScreenHandler(new Buffer(10, 5));
        $h->enterAltScreenNoSave();
        $altBuffer = $h->buffer;
        $h->enterAltScreenNoSave();
        $this->assertSame(Mode::ALT_NO_SAVE, $h->mode->altScreenVariant);
        $this->assertSame($altBuffer, $h->buffer, 'second 47 entry did not re-swap');

        $h2 = new ScreenHandler(new Buffer(10, 5));
        $h2->enterAltScreenCursorOnly();
        $alt2 = $h2->buffer;
        $h2->enterAltScreenCursorOnly();
        $this->assertSame(Mode::ALT_CURSOR_ONLY, $h2->mode->altScreenVariant);
        $this->assertSame($alt2, $h2->buffer, 'second 1048 entry did not re-swap');
    }

    // ─── The sanctioned upgrade stays open ──────────────────────────────────

    public function testFullAltEnteringFromCursorOnlyAltStillUpgrades(): void
    {
        // The one cross-variant enter that is NOT inert: `?1048h` then
        // `?1049h` upgrades to the full swap (xterm-411 runs save+swap+clear
        // on the 1049 set whatever the cursor-save state). The 1049 must take
        // ALT_FULL and clear to a fresh screen; the guard must NOT strand it.
        // NOTE: this port's 1048 swaps the buffer WITHOUT saving it, so the
        // `?1049l` unwinds to the state at upgrade time (the 1048 alt buffer),
        // not the main screen — the same contract ModeHandlerTest pins. What
        // matters here is the variant reaches ALT_FULL (the enter is live)
        // rather than early-returning like the other cross-variant entries.
        $h = $this->feed(
            'MAIN'
            . "\x1b[?1048h"         // cursor-only alt (swaps to a blank buffer)
            . 'ALT'                 // content on the 1048 alt buffer
            . "\x1b[?1049h"         // sanctioned upgrade to full alt
        );

        $this->assertSame(Mode::ALT_FULL, $h->mode->altScreenVariant, 'the 1049 upgrade is live, not inert');
        $this->assertSame(' ', $h->buffer->cell(0, 0)->grapheme, 'the upgrade clears to a fresh screen');

        // `?1049l` unwinds to the upgrade-time state (the 1048 alt buffer,
        // carrying 'ALT') and drops the variant to ALT_NONE.
        $h2 = $this->feed(
            'MAIN'
            . "\x1b[?1048h"
            . 'ALT'
            . "\x1b[?1049h"
            . "\x1b[?1049l"
        );
        $this->assertSame(Mode::ALT_NONE, $h2->mode->altScreenVariant);
        $this->assertSame('A', $h2->buffer->cell(0, 0)->grapheme, 'unwinds to the 1048 alt buffer');
    }
}

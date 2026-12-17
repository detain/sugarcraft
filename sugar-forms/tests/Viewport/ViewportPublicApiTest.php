<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Viewport;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Forms\Viewport\Viewport;

/**
 * Pins the wheel-delta coercion, the custom scrollbar runes and the
 * `halfPageUp` intdiv floor table (sf-S29, sugar-forms-020) — the three
 * Viewport public-API edges the fix-all pass chose to keep rather than
 * delete. Each expected value is derived from the current source:
 * `withMouseWheelDelta` clamps via `max(1, $delta)`, `withScrollbarRunes`
 * feeds `paintScrollbar`'s thumb/track column, and `halfPageUp` steps
 * `max(1, intdiv($height, 2))` lines — an odd height floors DOWN (7 → 3),
 * which is what separates intdiv from ceil.
 */
final class ViewportPublicApiTest extends TestCase
{
    /** @param positive-int $n */
    private function content(int $n): string
    {
        $lines = [];
        for ($i = 1; $i <= $n; $i++) {
            $lines[] = "line $i";
        }
        return implode("\n", $lines);
    }

    // ── Pin 1: wheel-delta coercion — max(1, $delta) ─────────────────────

    public function testWithMouseWheelDeltaClampsNonPositiveToOne(): void
    {
        $vp = Viewport::new(80, 5);

        $this->assertSame(1, $vp->withMouseWheelDelta(0)->mouseWheelDelta);
        $this->assertSame(1, $vp->withMouseWheelDelta(-7)->mouseWheelDelta);
        $this->assertSame(1, $vp->withMouseWheelDelta(PHP_INT_MIN)->mouseWheelDelta);
    }

    public function testWithMouseWheelDeltaRoundTripsPositiveValues(): void
    {
        $vp = Viewport::new(80, 5);

        // The shipped default, and a value at the other edge of the clamp:
        // 1 passes through unchanged, 256 is not capped on the high leg.
        $this->assertSame(3, $vp->mouseWheelDelta);
        $this->assertSame(1, $vp->withMouseWheelDelta(1)->mouseWheelDelta);
        $this->assertSame(5, $vp->withMouseWheelDelta(5)->mouseWheelDelta);
        $this->assertSame(256, $vp->withMouseWheelDelta(256)->mouseWheelDelta);
    }

    public function testWheelNotchScrollsByTheCoercedDelta(): void
    {
        // A delta clamped to 1 must still move exactly one line per notch:
        // the coercion is observable through update(), not just the field.
        $vp = Viewport::new(80, 5)
            ->setContent($this->content(20))
            ->withMouseWheelDelta(0);
        $this->assertSame(1, $vp->mouseWheelDelta);

        [$down, ] = $vp->update(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Press));
        /** @var Viewport $down */
        $this->assertSame(1, $down->yOffset);

        [$up, ] = $down->update(new MouseWheelMsg(0, 0, MouseButton::WheelUp, MouseAction::Press));
        /** @var Viewport $up */
        $this->assertSame(0, $up->yOffset);

        // A positive delta round-trips into the same notch behaviour.
        $vp4 = Viewport::new(80, 5)
            ->setContent($this->content(20))
            ->withMouseWheelDelta(4);
        [$moved, ] = $vp4->update(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Press));
        /** @var Viewport $moved */
        $this->assertSame(4, $moved->yOffset);
    }

    // ── Pin 2: custom scrollbar runes — byte-present in view() ───────────

    public function testCustomScrollbarRunesAreBytePresentInView(): void
    {
        // total=20, height=4 → thumbHeight = max(1, round(4*4/20)) = 1,
        // thumbStart = 0 at yOffset 0: row 0 is the thumb, rows 1-3 track.
        $vp = Viewport::new(10, 4)
            ->setContent($this->content(20))
            ->withScrollbar(true)
            ->withScrollbarRunes('▓', '·');

        $view = $vp->view();

        $this->assertStringContainsString('▓', $view);
        $this->assertStringContainsString('·', $view);

        $lines = explode("\n", $view);
        $this->assertCount(4, $lines);
        $this->assertSame('▓', mb_substr($lines[0], -1, 1, 'UTF-8'));
        $this->assertSame('·', mb_substr($lines[1], -1, 1, 'UTF-8'));
        $this->assertSame('·', mb_substr($lines[2], -1, 1, 'UTF-8'));
        $this->assertSame('·', mb_substr($lines[3], -1, 1, 'UTF-8'));
    }

    public function testCustomScrollbarRunesReplaceTheDefaultsEntirely(): void
    {
        $vp = Viewport::new(10, 4)
            ->setContent($this->content(20))
            ->withScrollbar(true)
            ->withScrollbarRunes('▓', '·');

        $view = $vp->view();

        // The shipped defaults ('█' thumb, '│' track) must not survive the
        // override anywhere in the rendered column.
        $this->assertStringNotContainsString('█', $view);
        $this->assertStringNotContainsString('│', $view);
    }

    // ── Pin 3: halfPageUp floor table — max(1, intdiv($height, 2)) ───────

    public function testHalfPageUpFloorsOddHeightSevenToThree(): void
    {
        // intdiv(7, 2) = 3 — the FLOOR, not ceil's 4. This is the pin that
        // separates intdiv from a ceil rewrite.
        $vp = Viewport::new(80, 7)->setContent($this->content(20))->setYOffset(6);

        $this->assertSame(3, $vp->halfPageUp()->yOffset);
    }

    public function testHalfPageUpFloorsEvenHeightEightToFour(): void
    {
        $vp = Viewport::new(80, 8)->setContent($this->content(20))->setYOffset(8);

        $this->assertSame(4, $vp->halfPageUp()->yOffset);
    }

    public function testHalfPageUpHeightOneStillMovesOneLine(): void
    {
        // intdiv(1, 2) = 0, rescued by the max(1, …) arm: a height-1
        // viewport halves to a one-line step, never a no-op.
        $vp = Viewport::new(80, 1)->setContent($this->content(20))->setYOffset(3);

        $this->assertSame(2, $vp->halfPageUp()->yOffset);
    }

    public function testHalfPageUpClampsAtTheTop(): void
    {
        $vp = Viewport::new(80, 7)->setContent($this->content(20));

        $this->assertSame(0, $vp->halfPageUp()->yOffset);
    }

    public function testCtrlURoutesToTheFloorTableThroughUpdate(): void
    {
        // The key binding is the caller that matters: Ctrl+U must land on
        // the same intdiv floor as the direct method.
        $vp = Viewport::new(80, 7)->setContent($this->content(20))->setYOffset(6);

        [$moved, $cmd] = $vp->update(new KeyMsg(KeyType::Char, 'u', ctrl: true));
        /** @var Viewport $moved */
        $this->assertNull($cmd);
        $this->assertSame(3, $moved->yOffset);
    }
}

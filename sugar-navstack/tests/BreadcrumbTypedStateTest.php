<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Mouse\Scanner;
use SugarCraft\NavStack\Breadcrumb;
use SugarCraft\NavStack\Frame;
use SugarCraft\NavStack\NavStack;

/**
 * P2-5 typed-state contract at the Breadcrumb surface: the new canonical
 * `with*` family derives untouched-receiver bars whose renders are
 * BYTE-IDENTICAL to the legacy `set*` path, clone isolation holds through
 * the shared value objects, and the frame ledger drives the public
 * geometry answers (visibleIndices / elisionSpan / hit gating) exactly as
 * the loose fields used to.
 */
final class BreadcrumbTypedStateTest extends TestCase
{
    private function stackWith(string ...$titles): NavStack
    {
        $stack = NavStack::new();
        foreach ($titles as $title) {
            $stack->push($title);
        }
        return $stack;
    }

    public function testWithFamilyLeavesReceiverUntouchedAndRendersIdentically(): void
    {
        $baseline = Breadcrumb::new()->render($this->stackWith('A', 'B', 'C'));

        $setBar = Breadcrumb::new();
        $setBar->setSeparator(' | ')->setMaxWidth(9);

        $immutable = Breadcrumb::new()
            ->withSeparator(' | ')
            ->withMaxWidth(9);

        $setOut   = $setBar->render($this->stackWith('A', 'B', 'C'));
        $withOut  = $immutable->render($this->stackWith('A', 'B', 'C'));
        $untouched = Breadcrumb::new()->render($this->stackWith('A', 'B', 'C'));

        self::assertNotSame($baseline, $setOut, 'the knobs must be observable');
        self::assertSame($setOut, $withOut, 'set* and with* paths must paint the same bytes');
        self::assertSame($baseline, $untouched, 'the untouched bar renders defaults');
        // Deriving never retunes the bar it derived from:
        $derived = $immutable->withSeparator(' / ');
        self::assertSame($withOut, $immutable->render($this->stackWith('A', 'B', 'C')));
        self::assertStringContainsString(' / ', $derived->render($this->stackWith('A', 'B', 'C')));
    }

    public function testLegacySetFamilyStillRetunesInPlaceForReturnIgnoringCallers(): void
    {
        $bar = Breadcrumb::new();
        $before = $bar->render($this->stackWith('Home', 'Sub'));

        $returned = $bar->setSeparator('-');

        self::assertSame($bar, $returned, 'set* returns $this (chaining contract preserved)');
        self::assertSame('Home-Sub', $bar->render($this->stackWith('Home', 'Sub')));
        self::assertNotSame($before, $bar->render($this->stackWith('Home', 'Sub')));
    }

    public function testDeriveFromRetunedBarIsolatesBothDirections(): void
    {
        $original = Breadcrumb::new();
        $original->setMaxWidth(20);

        $child = $original->withMaxWidth(5);

        self::assertNotSame($original, $child);
        // set* on the PARENT after the derive must not reach the child;
        self::assertNotSame($child->render($this->stackWith('Alpha', 'Beta', 'Gamma')), $original->render($this->stackWith('Alpha', 'Beta', 'Gamma')));
        // and a later parent retune never reaches back into the child.
        $childOut = $child->render($this->stackWith('Alpha', 'Beta', 'Gamma'));
        $original->setMaxWidth(40);
        self::assertSame($childOut, $child->render($this->stackWith('Alpha', 'Beta', 'Gamma')));
        self::assertSame('Alpha › Beta › Gamma', $original->render($this->stackWith('Alpha', 'Beta', 'Gamma')));
    }

    public function testFrameGeometryAnswersComeFromTheLedger(): void
    {
        $stack = $this->stackWith('A', 'B', 'C');

        $bar = Breadcrumb::new()->withMaxWidth(7);
        self::assertSame([], $bar->visibleIndices(), 'blank frame before the first render');

        $out = $bar->render($stack);
        // '… B › C' is exactly 7 cells: survivors are the newest tail 1..2.
        self::assertNotSame('', $out);
        self::assertSame([1, 2], $bar->visibleIndices());

        // A full re-render (no elision) widens the ledger back to the
        // whole stack — the paint transition swapped both legs at once.
        $wide = $bar->withMaxWidth(0);
        $wide->render($stack);
        self::assertSame([0, 1, 2], $wide->visibleIndices());
    }

    public function testEmptyLabelRenderClearsTheFrameLedger(): void
    {
        $bar = Breadcrumb::new()->withEmptyLabel('[home]');
        $bar->render($this->stackWith('A', 'B'));
        self::assertSame([0, 1], $bar->visibleIndices());

        self::assertSame('[home]', $bar->render(NavStack::new()));
        self::assertSame([], $bar->visibleIndices(), 'depth-0 ledger owns no pseudo-crumb');
        self::assertNull($bar->elisionSpan());
        self::assertNull($bar->focusedIndex());
    }

    public function testWithScannerInvalidatesTheScanLedgerOnTheNewBar(): void
    {
        $scanner = new Scanner();
        $stack   = $this->stackWith('A', 'B');

        $armed = Breadcrumb::new()->withScanner($scanner);
        $out   = $armed->render($stack);
        $armed->scan($out, 80);
        self::assertNotNull($armed->hit(1, 1));

        // Attaching a second scanner derives a bar whose frame is fresh:
        // the old geometry must not leak across the clone (NS-20 shape).
        $rearmed = $armed->withScanner($scanner);
        try {
            $rearmed->hit(1, 1);
            self::fail('re-derived bar must report unscanned geometry');
        } catch (\LogicException $e) {
            self::assertSame('Breadcrumb::hit() called before scan() of the current render', $e->getMessage());
        }
        // The original bar's ledger is untouched by the derive.
        self::assertNotNull($armed->hit(1, 1));
    }

    public function testRenderTitlesCarriesNoFocusAndNoStampAcrossFrameSwaps(): void
    {
        $bar = Breadcrumb::new();
        $bar->setFocusedIndex(1);

        $out = $bar->renderTitles(['X', 'Y']);

        self::assertStringContainsString('X', $out);
        self::assertNull($bar->focusedIndex(), 'stackless renders never reflect focus (NS-16)');

        // hitItem against ANY stack must throw once a scanned render is
        // superseded by a stackless one (NS-08 stamp lives outside the
        // frame ledger on purpose — pin it here so the retype holds it).
        $scanner = new Scanner();
        $armed   = Breadcrumb::new()->withScanner($scanner);
        $stack   = $this->stackWith('A', 'B');
        $rendered = $armed->render($stack);
        $armed->scan($rendered, 80);
        self::assertNotNull($armed->hitItem($stack, 1, 1));

        $armed->renderTitles(['Z']);
        try {
            $armed->hitItem($stack, 1, 1);
            self::fail('stale geometry after a stackless render must refuse dispatch');
        } catch (\LogicException $e) {
            self::assertStringContainsString('before scan()', $e->getMessage());
        }
    }

    public function testFrameTransitionTypesAreTheStoredShape(): void
    {
        // The public answer shape is a list<int> straight off the ledger;
        // paint order and array_values normalization keep it a list.
        $ledger = Frame::new([1 => 5, 0 => 4]);
        self::assertSame([5, 4], $ledger->visibleIndices(), 'array_values keeps insertion order — normalization is key repair, not sorting');
        self::assertSame($ledger->visibleIndices(), array_values($ledger->visibleIndices()));
    }

    // ─── sugar-navstack-002: canonical withFocusedIndex() pins ───────────────

    public function testWithFocusedIndexDerivesNewBarLeavingReceiverIntentUntouched(): void
    {
        $stack    = $this->stackWith('A', 'B', 'C');
        $receiver = Breadcrumb::new();

        $derived = $receiver->withFocusedIndex(1);

        self::assertNotSame($receiver, $derived, 'the canonical twin must derive a NEW bar (with* law)');

        $derived->render($stack);
        $receiver->render($stack);
        self::assertSame(1, $derived->focusedIndex(), 'the derived bar carries the intent');
        self::assertNull($receiver->focusedIndex(), 'deriving never writes focus through into the receiver');

        // And the other direction: a later in-place retune of the receiver
        // must not reach back into the already-derived bar (shallow clone
        // copies focusedRaw by value).
        $receiver->setFocusedIndex(2);
        $derived->render($stack);
        self::assertSame(1, $derived->focusedIndex(), 'receiver set* after the derive stays isolated');
    }

    public function testWithFocusedIndexIsIntentNotResolutionUntilRender(): void
    {
        $stack = $this->stackWith('A', 'B', 'C');
        $bar   = Breadcrumb::new()->withFocusedIndex(2);

        self::assertNull($bar->focusedIndex(), 'NS-16: the flag reaches a host only after the next render reflects it');

        $bar->render($stack);
        self::assertSame(2, $bar->focusedIndex(), 'the requested focus reads back once the render reflects it');

        // null clears the selection, and clearing derives rather than mutates:
        $cleared = $bar->withFocusedIndex(null);
        self::assertNotSame($bar, $cleared);
        $cleared->render($stack);
        self::assertNull($cleared->focusedIndex(), 'null intent clears the selection');
        $bar->render($stack);
        self::assertSame(2, $bar->focusedIndex(), 'clearing a derived copy never clears the receiver');
    }

    public function testWithFocusedIndexOutOfRangeAndEmptyStackParityWithLegacyTwin(): void
    {
        $stack  = $this->stackWith('A', 'B', 'C');
        $canonFlags  = [];
        $legacyFlags = [];
        $record = static function (array &$flags): \Closure {
            return static function ($item, $i, bool $focused = false) use (&$flags): ?string {
                $flags[] = $focused;
                return $focused ? 'SEL' : $item->title;
            };
        };

        $canon  = Breadcrumb::new()->withItemRenderer($record($canonFlags))->withFocusedIndex(9);
        $legacy = Breadcrumb::new()->withItemRenderer($record($legacyFlags));
        $legacy->setFocusedIndex(9);
        $canonFlags  = []; // reset past the NS-17 smoke calls
        $legacyFlags = [];

        // Out-of-range: no throw, no crumb sees the intent flag, focus
        // resolves to null — the clamp philosophy shared with popTo (NS-03).
        $canonOut  = $canon->render($stack);
        $legacyOut = $legacy->render($stack);
        self::assertSame('A › B › C', $canonOut, 'an out-of-range intent paints the plain trail');
        self::assertSame($canonOut, $legacyOut, 'canonical and legacy twins are byte-identical');
        self::assertSame([false, false, false], $canonFlags, 'NS-16 intent flag: an out-of-range index matches no crumb');
        self::assertSame($legacyFlags, $canonFlags);
        self::assertNull($canon->focusedIndex());
        self::assertNull($legacy->focusedIndex());

        // Negative intent: same clamp, same parity.
        $negFlags  = [];
        $canonNeg  = $canon->withFocusedIndex(-1);
        $legacyNeg = Breadcrumb::new()->withItemRenderer($record($negFlags));
        $legacyNeg->setFocusedIndex(-1);
        self::assertSame($legacyNeg->render($stack), $canonNeg->render($stack), 'negative parity');
        self::assertNull($canonNeg->focusedIndex());

        // Empty stack: depth-0 renders never carry focus (NS-15/NS-16).
        self::assertSame('', $canon->withFocusedIndex(0)->render(NavStack::new()), 'empty render stays the blank default');
        $canonEmpty  = $canon->withFocusedIndex(0);
        $canonEmpty->render(NavStack::new());
        self::assertNull($canonEmpty->focusedIndex(), 'no visible set means no reflected focus');
        $legacyEmpty = Breadcrumb::new();
        $legacyEmpty->setFocusedIndex(0);
        $legacyEmpty->render(NavStack::new());
        self::assertNull($legacyEmpty->focusedIndex(), 'parity on the empty-stack leg');
    }

    public function testFocusSetViaCanonicalTwinPaintsHighlightAtCorrectPlacement(): void
    {
        $stack = $this->stackWith('A', 'B', 'C');
        $flags = [];
        $bar   = Breadcrumb::new()->withItemRenderer(
            static function ($item, $i, bool $focused = false) use (&$flags): ?string {
                $flags[] = $focused;
                return $focused ? 'SEL' : 'x';
            }
        )->withFocusedIndex(1);
        $flags = []; // reset past the NS-17 smoke call

        // The highlight lands on exactly the focused crumb (Frame::reflectFocus
        // resolves the intent against the visible set the same render painted).
        self::assertSame('x › SEL › x', $bar->render($stack));
        self::assertSame([false, true, false], $flags, 'the intent flag is true for exactly one crumb');
        self::assertSame(1, $bar->focusedIndex());

        // Survival law (NS-16): a focus whose crumb the width math elides
        // off the left edge falls back to null — intent does not survive
        // losing its seat.
        $tall = $this->stackWith('Alpha', 'Bravo', 'Charlie', 'Delta');
        $elidedFlags = [];
        $elider = Breadcrumb::new()
            ->withItemRenderer(static function ($item, $i, bool $focused = false) use (&$elidedFlags): ?string {
                $elidedFlags[] = [$i, $focused];
                return $focused ? 'SEL' : $item->title;
            })
            ->withMaxWidth(20)
            ->withFocusedIndex(0);
        $elidedFlags = []; // reset past the NS-17 smoke call
        $out = $elider->render($tall);
        self::assertSame('… Charlie › Delta', $out, 'the elided focused crumb cannot paint SEL');
        self::assertStringNotContainsString('SEL', $out);
        self::assertSame([[0, true], [1, false], [2, false], [3, false]], $elidedFlags, 'the renderer still sees the raw intent; the ledger does not');
        self::assertSame([2, 3], $elider->visibleIndices());
        self::assertNull($elider->focusedIndex(), 'focus beyond the visible set resolves to null at the render');
    }
}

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
}

<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\NavStack\Breadcrumb;
use SugarCraft\NavStack\NavStack;

/**
 * P2-5 key handling: the focus-movement family over the painted frame's
 * visible set. Intent-only semantics (NS-16): movement edits the raw
 * intent; render() is what reflects it; a fresh start from no/hidden
 * intent and end clamps (never wrap) are the shipped law.
 */
final class BreadcrumbFocusKeysTest extends TestCase
{
    private function rendered(): Breadcrumb
    {
        $stack = NavStack::new();
        $stack->push('Home');
        $stack->push('Sub');
        $stack->push('Leaf');

        $bar = Breadcrumb::new();
        $bar->render($stack);
        return $bar;
    }

    public function testMovementWalksTheVisibleSetAndClampsAtTheEnds(): void
    {
        $bar = $this->rendered();

        $bar->focusFirst();
        self::assertSame(0, $this->resolve($bar));

        $bar->focusNext();
        self::assertSame(1, $this->resolve($bar));

        $bar->focusNext();
        self::assertSame(2, $this->resolve($bar));

        $bar->focusNext();
        self::assertSame(2, $this->resolve($bar), 'right end clamps, never wraps');

        $bar->focusPrevious();
        self::assertSame(1, $this->resolve($bar));

        $bar->focusFirst();
        $bar->focusPrevious();
        self::assertSame(0, $this->resolve($bar), 'left end clamps too');

        $bar->focusLast();
        self::assertSame(2, $this->resolve($bar));
    }

    public function testFreshStartRulesFromNoIntentAndHiddenIntent(): void
    {
        // No intent at all: next starts at the FIRST visible, previous at
        // the LAST visible.
        $bar = $this->rendered();
        $bar->focusNext();
        self::assertSame(0, $this->resolve($bar));

        $bar2 = $this->rendered();
        $bar2->focusPrevious();
        self::assertSame(2, $this->resolve($bar2));

        // Intent the frame cannot show (elided off the left): movement
        // FRESH-STARTS rather than counting through the void.
        $stack = NavStack::new();
        $stack->push('Ancient');
        $stack->push('Older');
        $stack->push('New');
        $narrow = Breadcrumb::new()->withMaxWidth(7); // '… New' survives
        $narrow->setFocusedIndex(0);
        $narrow->render($stack);
        self::assertSame([2], $narrow->visibleIndices());
        self::assertNull($narrow->focusedIndex(), 'hidden intent never reaches a host');

        $narrow->focusNext();
        self::assertSame(2, $this->resolve($narrow));
        $narrow->focusPrevious();
        self::assertSame(2, $this->resolve($narrow));
    }

    public function testEmptyVisibleSetIsALoudFreeNoOp(): void
    {
        $bar = Breadcrumb::new();
        $bar->setFocusedIndex(9);

        foreach (['focusFirst', 'focusLast', 'focusNext', 'focusPrevious'] as $key) {
            $returned = $bar->{$key}();
            self::assertSame($bar, $returned, $key . ' retunes in place like the set* family');
        }

    }

    public function testKeysCarryIntentOnlyResolutionSurvivesReRender(): void
    {
        $bar = $this->rendered();
        $bar->focusFirst();

        // Mid-frames the resolved accessor stays whatever the last render
        // reflected — movement alone never paints a focus.
        self::assertNull($bar->focusedIndex());

        $marked = [];
        $tracker = Breadcrumb::new();
        $tracker->setItemRenderer(
            static function ($item, $index, $focused) use (&$marked): ?string {
                $marked[] = [$index, $focused];
                return null;
            }
        );
        $marked = []; // the NS-17 smoke call recorded one probe row — drop it
        $stack = NavStack::new();
        $stack->push('A');
        $stack->push('B');
        $tracker->setFocusedIndex(0);
        $tracker->render($stack);
        self::assertSame([[0, true], [1, false]], $marked, 'the intent flags the crumb at render time');
    }

    private function resolve(Breadcrumb $bar): ?int
    {
        // Re-render the same three-crumb stack so the frame reflects the
        // new intent; returns focusedIndex() (the rendered truth).
        $stack = NavStack::new();
        $stack->push('Home');
        $stack->push('Sub');
        $stack->push('Leaf');
        $bar->render($stack);
        return $bar->focusedIndex();
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\TreeList\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\TreeList\DefaultPrefixer;
use SugarCraft\TreeList\DefaultSuffixer;
use SugarCraft\TreeList\Model;
use SugarCraft\TreeList\StringItem;
use SugarCraft\TreeList\Tests\Support\RowDeltaAssertions;

/**
 * Pins for the row-granular delta renderer in Model::view().
 *
 * 2026-11-03 (CRIT fix wave): the previous frame diff projected styled rows
 * into a sugar-cellbuffer grid with null styles, so SGR escape bytes rode the
 * grid as printable runes — every delta frame on a styled list leaked raw
 * escape bytes as visible cells and the corruption accumulated per keypress.
 * view() now memos the exact emitted ROW strings and rewrites changed rows at
 * absolute positions. These pins are byte-exact on purpose: size/substring
 * claims could not tell a correct delta from a corrupt one (that is how the
 * old suite stayed green on a broken renderer), and every one of them is
 * written against the small geometry whose bytes can be spelled out.
 */
final class RowDeltaTest extends TestCase
{
    use RowDeltaAssertions;

    /**
     * The memo is the exact list of styled rows of the last full or delta
     * frame — not a cell projection. Reads the private field directly.
     */
    public function testRowMemoIsTheLastFrameStyledRows(): void
    {
        $m = Model::new()
            ->withViewport(10, 3)
            ->withCurrentStyle('1')
            ->withItemsFromArray(['a', 'b', 'c']);

        $this->assertNull($this->memo($m), 'fresh model has no memo');
        $m->view();
        $this->assertSame($m->lines(), $this->memo($m));
        $this->assertStringContainsString("\x1b[1ma\x1b[0m", $this->memo($m)[0],
            'the memo must carry the styled bytes of the row, not styleless cells');
    }

    /**
     * First frame is the full newline-joined output; the cursor move rewrites
     * EXACTLY the two rows whose bytes changed, each at its absolute position,
     * each terminated with erase-to-end-of-line. Frame terminator protocol
     * (sugar-treelist-016): the frame tail ends after the last addressed
     * row's `CSI K` — no trailing LF.
     */
    public function testCursorMoveRewritesExactlyTheChangedRowsWithExactBytes(): void
    {
        $m = Model::new()
            ->withViewport(10, 3)
            ->withCurrentStyle('1')
            ->withItemsFromArray(['a', 'b', 'c']);

        $this->assertSame("\x1b[1ma\x1b[0m\nb\nc", $m->view(), 'first frame must be the full output');

        $m2 = $m->withCursor(1);
        $this->assertSame(
            "\x1b[1;1Ha\x1b[K\n\x1b[2;1H\x1b[1mb\x1b[0m\x1b[K",
            $m2->view(),
        );

        $m3 = $m2->withCursor(2);
        $this->assertSame(
            "\x1b[2;1Hb\x1b[K\n\x1b[3;1H\x1b[1mc\x1b[0m\x1b[K",
            $m3->view(),
        );
    }

    /**
     * Re-rendering an unchanged instance emits NOTHING — the delta against an
     * identical memo is empty, byte for byte.
     */
    public function testUnchangedReRenderEmitsEmptyDelta(): void
    {
        $m = Model::new()->withViewport(10, 2)->withItem(new StringItem('solo'));
        $this->assertNotSame('', $m->view());
        $this->assertSame('', $m->view());
    }

    /**
     * When the frame shrinks (item removed), the row that vanished is cleared
     * in place — a blank write of exactly one erased row, never stale text.
     */
    public function testRemovedTailRowIsClearedNotLeftStale(): void
    {
        $m = Model::new()->withViewport(10, 3)->withItemsFromArray(['a', 'b', 'c']);
        $this->assertSame("a\nb\nc", $m->view());

        $shrunk = $m->removeItem(2);
        $this->assertSame("\x1b[3;1H\x1b[K", $shrunk->view());
    }

    /**
     * Anti-corruption pin for the old defect class: in every delta frame of a
     * styled list driven through repeated cursor moves, ALL escape bytes must
     * belong to well-formed CSI sequences. Stripping the well-formed ones must
     * leave zero stray ESC — the literal-escape-as-content leak is unreachable.
     */
    public function testNoStrayEscapeBytesAccumulateAcrossStyledDeltaFrames(): void
    {
        $m = Model::new()
            ->withViewport(20, 4)
            ->withCursorOffset(1)
            ->withPrefixer(new DefaultPrefixer())
            ->withSuffixer(new DefaultSuffixer())
            ->withLineStyle('2')
            ->withCurrentStyle('7')
            ->withItemsFromArray(['alpha', 'beta', 'gamma', 'delta', 'epsilon'])
            ->withCursor(1);

        $frame = $m->view();
        $this->assertNotSame('', $frame);

        foreach (['withCursorDown', 'withCursorDown', 'withCursorUp', 'withCursorDown'] as $move) {
            $m = $m->$move();
            $delta = $m->view();
            $residue = (string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $delta);
            $this->assertStringNotContainsString("\x1b", $residue,
                "delta after {$move} leaked an escape byte outside a CSI sequence");
            $this->assertStringNotContainsString("\x07", $delta);
            $this->assertStringNotContainsString("\x00", $delta);
        }
    }

    /**
     * Applying the delta on top of the previous full frame must reconstruct
     * exactly what a fresh instance renders — the delta is complete, not a
     * partial or mispositioned write.
     */
    public function testDeltaAppliedToPreviousFrameEqualsFreshFullFrame(): void
    {
        $build = static fn(int $cursor): Model => Model::new()
            ->withViewport(16, 4)
            ->withCursorOffset(1)
            ->withPrefixer(new DefaultPrefixer())
            ->withLineStyle('1')
            ->withItemsFromArray(['one', 'two', 'three', 'four', 'five'])
            ->withCursor($cursor);

        $m = $build(0);
        $frame1 = $m->view();
        $m2 = $m->withCursor(1);
        $delta = $m2->view();

        $this->assertSame($build(1)->view(), $this->applyRowDelta($frame1, $delta),
            'delta applied over the previous frame must equal the fresh full frame');
    }

    /**
     * A failed frame (zero viewport throws inside lines()) must not leave the
     * memo poisoned: the error text is the sanitized message and the next
     * successful render on the lineage is a FULL frame again.
     */
    public function testFailedFrameResetsMemoAndNextRenderRepaintsFull(): void
    {
        $m = Model::new()->withViewport(10, 3)->withItemsFromArray(['a', 'b', 'c']);
        $this->assertSame("a\nb\nc", $m->view());

        $broken = $m->withViewport(10, 0);
        $error = $broken->view();
        $this->assertStringContainsString('viewport', $error);

        $repaired = $broken->withViewport(10, 3);
        $frame = $repaired->view();
        $this->assertSame("a\nb\nc", $frame, 'after a failed frame the next view must be a full repaint');
        $this->assertStringNotContainsString("\x1b[", $frame);
    }

    /**
     * The stronger shape: the frame fails at UNCHANGED dimensions (a throwing
     * Stringable walks into the window when the cursor moves onto it). The
     * resize check cannot rescue this one — only the catch-path memo reset
     * forces the full repaint after the error text covered the screen. Added
     * 2026-11-03 after a mutation showed the zero-viewport pin above survives
     * a neutered catch (its repair changes dims, which re-clears the memo via
     * the resize path anyway).
     */
    public function testFailedFrameAtUnchangedDimsStillForcesFullRepaint(): void
    {
        $poison = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('boom-mid-render');
            }
        };

        $base = Model::new()->withViewport(10, 2)->withItemsFromArray(['a', 'b']);
        $this->assertSame("a\nb", $base->view()); // memo established

        // The poison sits at index 2 — off a 2-row window anchored at the
        // start. Moving the cursor to the end pulls it into the window, so
        // lines() dies mid-render at exactly the dimensions that rendered
        // fine one frame ago.
        $atEnd = $base->withItem($poison)->withCursorToEnd();
        $error = $atEnd->view();
        // sugar-treelist-001 re-pin (disclosed message-string flip): the host
        // message is developer-facing text, so it reaches the logger and not
        // the pane; the frame carries the neutral localized sentence. What
        // this pin is about — the catch-path memo reset — is unchanged.
        $this->assertStringNotContainsString('boom-mid-render', $error);
        $this->assertSame(
            "\x1b[1;1HThe list\x1b[K\n\x1b[2;1Hcould not\x1b[K",
            $error,
            'the neutral localized sentence fills the frame, wrapped to the 10-column pane',
        );

        $fixed = $atEnd->removeItem(2);
        $frame = $fixed->view();
        $this->assertSame(
            "a\nb",
            $frame,
            'a frame that failed at unchanged dims must still force a full repaint',
        );
        $this->assertStringNotContainsString("\x1b[", $frame);
    }

    /**
     * A failed frame must not print exception prose raw. sugar-treelist-001
     * made the sink stronger than a sweep: a foreign message is not painted at
     * all, so the smuggled control bytes and OSC payloads have nothing to ride
     * — and proseFrame still sweeps whatever library copy it IS handed.
     */
    public function testErrorSinkSweepsForgedSentinelsAndControlBytes(): void
    {
        $poison = new class implements \Stringable {
            public function __toString(): string
            {
                // Throwing from __toString fails lines() mid-render, so the
                // RuntimeException prose below is exactly what the catch in
                // view() used to print raw as frame content.
                throw new \RuntimeException("boom\x07\x1b]0;title-stolen\x07!");
            }
        };
        $m = Model::new()->withViewport(10, 3)->withItem($poison);

        $out = $m->view();
        $this->assertStringNotContainsString('boom', $out, 'a host message is no longer frame prose');
        $this->assertStringNotContainsString("\x07", $out);
        $this->assertStringNotContainsString("\x1b]0;", $out);
        $this->assertStringContainsString("\x1b[1;1HThe list\x1b[K", $out, 'the frame says the neutral localized sentence');
    }

    /**
     * End-to-end through view() at the largest geometry the area guard admits:
     * the full frame plus a styled delta must lay out and encode quickly — the
     * old quadratic projection regression class, now guarded at renderer level.
     */
    /** @group performance — the 5.0s legs are shared-CI budgets, not correctness claims. */
    public function testLargeViewportFullAndDeltaStayLinearTime(): void
    {
        $m = Model::new()
            ->withViewport(500, 200)
            ->withCursorOffset(0)
            ->withCurrentStyle('1');
        for ($i = 0; $i < 200; $i++) {
            $m = $m->withItem(new StringItem("x{$i}"));
        }

        $start = \hrtime(true);
        $frame1 = $m->view();
        $this->assertCount(200, \explode("\n", \rtrim($frame1, "\n")));
        $delta = $m->withCursor(1)->view();
        $elapsed = (\hrtime(true) - $start) / 1e9;

        $this->assertNotSame('', $delta);
        $this->assertLessThan(5.0, $elapsed,
            'large-viewport full frame plus delta regressed toward quadratic behaviour');
    }

    /**
     * The exact small-frame bytes at a 2000×1 viewport, with timing guard.
     *
     * @group performance — the 5.0s leg is a shared-CI budget, not a correctness claim.
     */
    public function testSingleRowWideFrameDeltaIsExactBytes(): void
    {
        $m = Model::new()->withViewport(2000, 1)
            ->withItem(new StringItem('alpha'))
            ->withItem(new StringItem('beta'));

        $start = \hrtime(true);
        $this->assertSame("alpha", $m->view());
        $this->assertSame("\x1b[1;1Hbeta\x1b[K", $m->withCursor(1)->view());
        $this->assertLessThan(5.0, (\hrtime(true) - $start) / 1e9);
    }

    // -------------------------------------------------------------------------
    // renderFrame() — the pure full-frame door (sugar-treelist-012)
    // -------------------------------------------------------------------------

    /**
     * The 012 pin, both halves at once. Two consecutive renderFrame() calls
     * are BYTE-IDENTICAL (there is no state between them to advance), and the
     * delta memo is untouched — read straight off the three private fields,
     * because "the next view() still paints full" is only the behavioural
     * shadow of the law; the fields themselves are what a future refactor can
     * quietly start writing.
     */
    public function testRenderFrameIsIdempotentAndWritesNoDeltaMemo(): void
    {
        $m = Model::new()
            ->withViewport(10, 3)
            ->withCurrentStyle('1')
            ->withItemsFromArray(['a', 'b', 'c']);

        $this->assertSame([null, null, null], $this->memoState($m), 'a fresh model carries no memo');

        $first = $m->renderFrame();
        $this->assertSame("\x1b[1ma\x1b[0m\nb\nc", $first,
            'the pure door is the newline-joined frame, styled rows and all — the exact bytes a cold view() paints');
        $this->assertSame([null, null, null], $this->memoState($m),
            'renderFrame() must not write previousRows/prevWidth/prevHeight');

        $second = $m->renderFrame();
        $this->assertSame($first, $second,
            'renderFrame() must answer identically on every call — no delta state to advance');
        $this->assertSame([null, null, null], $this->memoState($m),
            'and still nothing written after the second call');
    }

    /**
     * Purity in both directions: renderFrame() neither READS the memo (so an
     * earlier paint cannot downgrade it to a fragment) nor PRIMES it (so the
     * view() that follows still pays for its own first full frame). The old
     * footgun was the first half — a snapshot assertion written against a
     * warm model read '' and looked like an empty render.
     */
    public function testRenderFrameNeitherReadsNorPrimesTheMemo(): void
    {
        $m = Model::new()
            ->withViewport(10, 3)
            ->withItemsFromArray(['a', 'b', 'c']);

        $full = $m->view();
        $this->assertSame("a\nb\nc", $full);
        $this->assertSame('', $m->view(), 'view() on the unchanged state is the empty delta (the 012 footgun)');
        $this->assertNotSame([null, null, null], $this->memoState($m), 'view() did write the memo');

        $this->assertSame($full, $m->renderFrame(),
            'renderFrame() on a WARM model still returns the full frame, not the delta');
        // The memo renderFrame() left alone is exactly what it was before the
        // call, so the next view() diffs against the frame it expects.
        $memoBefore = $this->memoState($m);
        $m->renderFrame();
        $this->assertSame($memoBefore, $this->memoState($m), 'renderFrame() left the warm memo byte-for-byte as it found it');
        $this->assertSame('', $m->view(), 'and the delta path still works off that untouched memo');
    }

    /**
     * The prose arms are pure too — the empty list, the zero-width viewport
     * and the zero-height viewport (whose frame is the one unaddressed case).
     * All three route through renderProseFrame(), which shares
     * proseFrame()'s layout but none of its bookkeeping, so each must return
     * the cold view() bytes with the memo still null.
     */
    public function testRenderFrameStaysPureOnEveryProseArm(): void
    {
        $cases = [
            'empty list'    => Model::new()->withViewport(10, 3),
            'zero width'    => Model::new()->withViewport(0, 3)->withItemsFromArray(['a']),
            'zero height'   => Model::new()->withViewport(10, 0)->withItemsFromArray(['a']),
        ];

        foreach ($cases as $label => $model) {
            $frame = $model->renderFrame();
            $this->assertSame($frame, $model->renderFrame(), "{$label}: the pure door is idempotent");
            $this->assertSame([null, null, null], $this->memoState($model),
                "{$label}: the prose arm writes no memo either");
            $this->assertSame(
                $model->view(),
                $frame,
                "{$label}: the pure door answers with the cold full frame, addressed or not",
            );
        }
    }

    // -------------------------------------------------------------------------

    /** @return list<string>|null */
    private function memo(Model $m): ?array
    {
        $property = new \ReflectionProperty(Model::class, 'previousRows');
        $property->setAccessible(true);
        return $property->getValue($m);
    }

    /**
     * The whole delta memo as one comparable triple — the reflection probe
     * sugar-treelist-012 asks for: a door is pure only if NONE of the three
     * fields moved.
     *
     * @return array{0: list<string>|null, 1: int|null, 2: int|null}
     */
    private function memoState(Model $m): array
    {
        $read = [];
        foreach (['previousRows', 'prevWidth', 'prevHeight'] as $name) {
            $property = new \ReflectionProperty(Model::class, $name);
            $property->setAccessible(true);
            $read[] = $property->getValue($m);
        }
        return $read;
    }
}

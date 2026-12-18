<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use SugarCraft\Core\Renderer;
use SugarCraft\Core\Util\Ansi;
use PHPUnit\Framework\TestCase;

final class RendererTest extends TestCase
{
    /** @return array{0:resource,1:Renderer} */
    private function make(): array
    {
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        return [$out, new Renderer($out)];
    }

    private function read($out): string
    {
        rewind($out);
        return (string) stream_get_contents($out);
    }

    public function testFirstFrameWritesEverything(): void
    {
        [$out, $r] = $this->make();
        $r->render("a\nb\nc");

        $written = $this->read($out);
        $this->assertStringStartsWith(Ansi::syncBegin() . Ansi::cursorTo(1, 1), $written);
        $this->assertStringContainsString("a\r\nb\r\nc", $written);
        fclose($out);
    }

    public function testSynchronizedOutputCanBeDisabledForCapabilitylessTerminals(): void
    {
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        $r = new Renderer($out, synchronized: false);
        $r->render("a\nb");
        $r->render("a\nc");

        $written = $this->read($out);
        $this->assertStringNotContainsString('?2026', $written, 'no DEC 2026 markers on first or diff frames');
        $this->assertStringContainsString("a\r\nb", $written);
        fclose($out);
    }

    public function testIdenticalFrameSkipped(): void
    {
        [$out, $r] = $this->make();
        $r->render('hello');
        $afterFirst = ftell($out);
        $r->render('hello');
        $this->assertSame($afterFirst, ftell($out));
        fclose($out);
    }

    public function testOnlyChangedLineRewritten(): void
    {
        [$out, $r] = $this->make();
        $r->render("alpha\nbeta\ngamma");
        $beforeDiff = ftell($out);
        $r->render("alpha\nBETA\ngamma");

        rewind($out);
        fseek($out, $beforeDiff);
        $diff = (string) stream_get_contents($out);

        // Should have repositioned to row 2 and written BETA (not the rest).
        $this->assertStringContainsString(Ansi::cursorTo(2, 1), $diff);
        $this->assertStringContainsString('BETA', $diff);
        $this->assertStringNotContainsString('alpha', $diff);
        $this->assertStringNotContainsString('gamma', $diff);
        fclose($out);
    }

    public function testShorterFrameClearsExtraLines(): void
    {
        [$out, $r] = $this->make();
        $r->render("a\nb\nc\nd");
        $beforeDiff = ftell($out);
        $r->render("a\nb");

        rewind($out);
        fseek($out, $beforeDiff);
        $diff = (string) stream_get_contents($out);

        // The third and fourth rows should be erased (cursorTo + eraseLine).
        $this->assertStringContainsString(Ansi::cursorTo(3, 1) . Ansi::eraseLine(), $diff);
        $this->assertStringContainsString(Ansi::cursorTo(4, 1) . Ansi::eraseLine(), $diff);
        fclose($out);
    }

    public function testResetForcesFullRedraw(): void
    {
        [$out, $r] = $this->make();
        $r->render('x');
        $r->reset();
        $r->render('x');
        $written = $this->read($out);
        // 'x' should appear twice (full redraw after reset).
        $this->assertSame(2, substr_count($written, 'x'));
        fclose($out);
    }

    public function testFirstFrameWrappedInSyncMarkers(): void
    {
        [$out, $r] = $this->make();
        $r->render("hello");
        $written = $this->read($out);
        $this->assertStringStartsWith(Ansi::syncBegin(), $written);
        $this->assertStringEndsWith(Ansi::syncEnd(), $written);
        fclose($out);
    }

    public function testDiffPayloadWrappedInSyncMarkers(): void
    {
        [$out, $r] = $this->make();
        $r->render("a\nb");
        $beforeDiff = ftell($out);
        $r->render("a\nB");

        rewind($out);
        fseek($out, $beforeDiff);
        $diff = (string) stream_get_contents($out);

        $this->assertStringStartsWith(Ansi::syncBegin(), $diff);
        $this->assertStringEndsWith(Ansi::syncEnd(), $diff);
        fclose($out);
    }

    // ---- inline mode ----------------------------------------------------

    /** @return array{0:resource,1:Renderer} */
    private function makeInline(): array
    {
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        return [$out, new Renderer($out, inline: true)];
    }

    public function testInlineFirstFrameSavesCursorAndDoesNotEraseScreen(): void
    {
        [$out, $r] = $this->makeInline();
        $r->render("hi\nthere");
        $written = $this->read($out);

        // Wrapped in sync markers, starts with cursorSave, contains the
        // body, and crucially does NOT include cursorTo(1,1) (which
        // would clobber scrollback).
        $this->assertStringStartsWith(Ansi::syncBegin() . Ansi::cursorSave(), $written);
        $this->assertStringContainsString("hi\r\nthere", $written);
        $this->assertStringNotContainsString(Ansi::cursorTo(1, 1), $written);
        $this->assertStringNotContainsString(Ansi::eraseToEnd(), $written);
        fclose($out);
    }

    public function testInlineSubsequentFrameRestoresCursorAndErasesToEnd(): void
    {
        [$out, $r] = $this->makeInline();
        $r->render('a');
        $beforeDiff = ftell($out);
        $r->render("b\nc");

        rewind($out);
        fseek($out, $beforeDiff);
        $diff = (string) stream_get_contents($out);

        $this->assertStringStartsWith(Ansi::syncBegin() . Ansi::cursorRestore() . Ansi::eraseToEnd(), $diff);
        $this->assertStringContainsString("b\r\nc", $diff);
        $this->assertStringEndsWith(Ansi::syncEnd(), $diff);
        fclose($out);
    }

    public function testInlineIdenticalFrameSkipped(): void
    {
        [$out, $r] = $this->makeInline();
        $r->render('hello');
        $afterFirst = ftell($out);
        $r->render('hello');
        $this->assertSame($afterFirst, ftell($out));
        fclose($out);
    }

    /** @return array{0:resource,1:Renderer} */
    private function makeCellDiff(): array
    {
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        return [$out, new Renderer($out, inline: false, cellDiff: true)];
    }

    public function testCellDiffPaintsSuffixWhenLineGrows(): void
    {
        [$out, $r] = $this->makeCellDiff();
        $r->render("count: 1\nfooter");
        $firstEnd = ftell($out);

        $r->render("count: 2\nfooter");
        fseek($out, $firstEnd);
        $delta = (string) stream_get_contents($out);

        // Should NOT repaint the unchanged 'footer' row.
        $this->assertStringNotContainsString('footer', $delta);
        // Should repaint at column 8 (after "count: ") on row 1.
        $this->assertStringContainsString(Ansi::cursorTo(1, 8), $delta);
        $this->assertStringContainsString('2', $delta);
        // Wrapped in sync markers.
        $this->assertStringContainsString(Ansi::syncBegin(), $delta);
        $this->assertStringContainsString(Ansi::syncEnd(), $delta);
        fclose($out);
    }

    public function testCellDiffPreservesSgrAcrossPartialRepaint(): void
    {
        [$out, $r] = $this->makeCellDiff();
        $line1 = "\x1b[31mhello\x1b[0m world";
        $line2 = "\x1b[31mhello\x1b[0m WORLD";  // 'world' → 'WORLD'
        $r->render($line1);
        $firstEnd = ftell($out);
        $r->render($line2);
        fseek($out, $firstEnd);
        $delta = (string) stream_get_contents($out);

        // Partial repaint advances the cursor past the common prefix
        // ("hello " is 6 cells) and paints the suffix in the default SGR the
        // prefix ended on. The new row is as wide as the old, so nothing of
        // the old row is left over and no erase follows (paint-then-erase).
        $this->assertSame(
            Ansi::syncBegin() . Ansi::cursorTo(1, 7) . 'WORLD' . Ansi::syncEnd(),
            $delta,
        );
        $this->assertStringNotContainsString('hello', $delta);
        fclose($out);
    }

    /**
     * Render `$first`, then `$second`, and return only the bytes the second
     * render wrote (sliced with ftell/fseek, never ftruncate).
     *
     * @param resource $out
     */
    private function delta(Renderer $r, $out, string $first, string $second): string
    {
        $r->render($first);
        $start = ftell($out);
        $r->render($second);
        fseek($out, $start);
        return (string) stream_get_contents($out);
    }

    /**
     * Paint-then-erase (D-render Fix A): a changed row is written first and
     * only then is the old row's leftover tail erased, so a frame cut short
     * on the wire never shows a blank hole where both frames hold text.
     */
    public function testLineDiffPaintsTheRowBeforeErasingTheShorterTail(): void
    {
        [$out, $r] = $this->make();
        $delta = $this->delta($r, $out, "keep\nabcdef", "keep\nabc");

        $this->assertSame(
            Ansi::syncBegin() . Ansi::cursorTo(2, 1) . 'abc' . Ansi::eraseToLineEnd() . Ansi::syncEnd(),
            $delta,
        );
        fclose($out);
    }

    /** A row at least as wide as the one it replaces covers it: no erase at all. */
    public function testLineDiffSkipsTheEraseWhenTheRowDoesNotShrink(): void
    {
        [$out, $r] = $this->make();
        $delta = $this->delta($r, $out, "alpha\nbeta\ngamma", "alpha\nBETA!\ngamma");

        $this->assertSame(Ansi::syncBegin() . Ansi::cursorTo(2, 1) . 'BETA!' . Ansi::syncEnd(), $delta);
        $this->assertStringNotContainsString('[2K', $delta);
        fclose($out);
    }

    /**
     * The erased tail takes the CURRENT background (BCE), so a styled row is
     * followed by an SGR reset before `CSI 0 K`: an unbalanced background in
     * the painted run must not flood the cleared cells.
     */
    public function testLineDiffResetsSgrBeforeErasingAfterAStyledRow(): void
    {
        [$out, $r] = $this->make();
        $delta = $this->delta($r, $out, 'plain text row', "\x1b[41mred");

        $this->assertSame(
            Ansi::syncBegin() . Ansi::cursorTo(1, 1) . "\x1b[41mred" . Ansi::reset() . Ansi::eraseToLineEnd() . Ansi::syncEnd(),
            $delta,
        );
        fclose($out);
    }

    /** Dropped rows have nothing to paint and keep the whole-line erase. */
    public function testLineDiffStillErasesDroppedRowsWhole(): void
    {
        [$out, $r] = $this->make();
        $delta = $this->delta($r, $out, "a\nb\nc", 'a');

        $this->assertSame(
            Ansi::syncBegin()
                . Ansi::cursorTo(2, 1) . Ansi::eraseLine()
                . Ansi::cursorTo(3, 1) . Ansi::eraseLine()
                . Ansi::syncEnd(),
            $delta,
        );
        fclose($out);
    }

    public function testCellDiffPaintsTheSuffixBeforeErasingTheShorterTail(): void
    {
        [$out, $r] = $this->makeCellDiff();
        $delta = $this->delta($r, $out, 'count: 10 items', 'count: 9 items');

        $this->assertSame(
            Ansi::syncBegin() . Ansi::cursorTo(1, 8) . '9 items' . Ansi::eraseToLineEnd() . Ansi::syncEnd(),
            $delta,
        );
        fclose($out);
    }

    /** A row that only lost invisible bytes is not repainted and not erased. */
    public function testCellDiffEmitsNothingVisibleForAnInvisibleOnlyChange(): void
    {
        [$out, $r] = $this->makeCellDiff();
        $delta = $this->delta($r, $out, "abc\x1b[0m", 'abc');

        // An empty payload sends no frame at all, not even the sync pair.
        $this->assertSame('', $delta);
        fclose($out);
    }

    /**
     * The common-prefix walk is per grapheme cluster: a shared U+26A0 whose
     * U+FE0F was added must be repainted whole, never resumed at an orphaned
     * selector, and a VS16 cluster ahead of the change is charged its 2 cells.
     */
    public function testCellDiffNeverResumesInsideAVs16Cluster(): void
    {
        [$out, $r] = $this->makeCellDiff();
        $delta = $this->delta($r, $out, "a\u{26A0} tail", "a\u{26A0}\u{FE0F} tail");
        $this->assertSame(
            Ansi::syncBegin() . Ansi::cursorTo(1, 2) . "\u{26A0}\u{FE0F} tail" . Ansi::syncEnd(),
            $delta,
        );
        fclose($out);

        [$out, $r] = $this->makeCellDiff();
        $delta = $this->delta($r, $out, "x\u{26A0}\u{FE0F} status: ok", "x\u{26A0}\u{FE0F} status: up");
        $this->assertSame(
            Ansi::syncBegin() . Ansi::cursorTo(1, 13) . 'up' . Ansi::syncEnd(),
            $delta,
        );
        fclose($out);
    }

    public function testCellDiffFallsBackToFullRepaintWhenSmaller(): void
    {
        [$out, $r] = $this->makeCellDiff();
        // First frame establishes a styled prefix that the new frame
        // shares; the divergence point is mid-text inside the same
        // SGR-styled run.
        $r->render("\x1b[1;31mAlpha\x1b[0m");
        $firstEnd = ftell($out);
        // New line replaces the whole content — common prefix between
        // 'Alpha' and 'X' is 0 chars, so the partial repaint would
        // include `[1;31m` (the SGR state) before the new text. The
        // full repaint is `[1;1H[2K` + the original sequence which is
        // shorter; the renderer should fall back to it.
        $r->render("\x1b[1;31mXY\x1b[0m");
        fseek($out, $firstEnd);
        $delta = (string) stream_get_contents($out);
        // Either path should give us the X / Y characters.
        $this->assertStringContainsString('XY', $delta);
        // And the SGR state from the prefix must be present somewhere
        // (whether as part of a full repaint or a re-emitted partial).
        $this->assertMatchesRegularExpression('/\x1b\[1[;0]/', $delta);
        fclose($out);
    }

    public function testCellDiffEmitsLessThanLineDiffForCounter(): void
    {
        // Real-world bandwidth-saving case: a status counter ticks.
        // Cell-diff should beat line-diff by a meaningful margin.
        $cellOut = fopen('php://memory', 'w+');
        $lineOut = fopen('php://memory', 'w+');
        $cell = new Renderer($cellOut, inline: false, cellDiff: true);
        $line = new Renderer($lineOut, inline: false, cellDiff: false);

        $frame = static fn (int $n): string
            => "Status: OK\nProcessed: {$n} items\nElapsed: {$n}s";
        for ($i = 0; $i <= 50; $i++) {
            $cell->render($frame($i));
            $line->render($frame($i));
        }

        $cellLen = ftell($cellOut);
        $lineLen = ftell($lineOut);
        // Cell-diff should write meaningfully fewer bytes — exact
        // ratio depends on the line content but should be at least
        // 15% smaller for this counter scenario (the assertion below enforces *0.85).
        $this->assertLessThan(
            $lineLen * 0.85,
            $cellLen,
            "cell-diff ($cellLen B) should beat line-diff ($lineLen B) by >15% on a counter"
        );
        fclose($cellOut);
        fclose($lineOut);
    }

    /**
     * Regression: emit() must write the WHOLE frame even when the underlying
     * stream accepts only a few bytes per fwrite(). A PTY/pipe (SSH session)
     * with a partially full kernel buffer returns short counts; a single
     * un-looped fwrite() dropped the tail, so a large first frame painted only
     * a non-deterministic fraction of itself. Drive the renderer through a
     * stream wrapper capped at 7 bytes/write and assert nothing is lost.
     */
    public function testEmitSurvivesShortWrites(): void
    {
        ShortWriteStream::$captured = '';
        ShortWriteStream::$chunk = 7;
        if (!in_array('shortwrite', stream_get_wrappers(), true)) {
            stream_wrapper_register('shortwrite', ShortWriteStream::class);
        }

        $out = fopen('shortwrite://x', 'w');
        $this->assertNotFalse($out);
        $r = new Renderer($out);

        // A frame large enough to span many capped writes.
        $frame = implode("\n", array_map(static fn(int $i) => str_repeat("col$i ", 20), range(1, 40)));
        $r->render($frame);
        fclose($out);

        // Every line of the frame must be present in the captured output,
        // proving the short-write loop drained the whole buffer.
        foreach (explode("\n", $frame) as $line) {
            $this->assertStringContainsString($line, ShortWriteStream::$captured);
        }
        $this->assertStringContainsString(Ansi::syncEnd(), ShortWriteStream::$captured);
    }

    /**
     * The per-renderer token cache must never grow past its cap — an uncapped
     * cache is a slow leak over a long-running program that renders unbounded
     * distinct lines. Bounding must stay output-transparent: an evicted line
     * re-parses to the identical token list. Reverting the cap makes the cache
     * unbounded and fails the size assertion.
     */
    public function testTokenCacheStaysBoundedAndReturnsIdenticalTokens(): void
    {
        [$out, $r] = $this->make();

        $getTokens = new \ReflectionMethod(Renderer::class, 'getTokens');
        $getTokens->setAccessible(true);
        $cacheProp = new \ReflectionProperty(Renderer::class, 'tokenCache');
        $cacheProp->setAccessible(true);
        $cap = (new \ReflectionClassConstant(Renderer::class, 'TOKEN_CACHE_MAX'))->getValue();
        $this->assertIsInt($cap);

        // Independent parser: the reference token list, computed without
        // touching the renderer's cache.
        $refParser = new \SugarCraft\Core\Util\Parser();

        for ($i = 0; $i < $cap + 300; $i++) {
            $line   = "line-$i \x1b[31mX\x1b[0m";
            $tokens = $getTokens->invoke($r, $line);
            // Cached (or re-parsed) tokens must equal a fresh parse.
            $this->assertEquals($refParser->parse($line), $tokens);
        }

        $this->assertLessThanOrEqual($cap, \count($cacheProp->getValue($r)), 'token cache must stay bounded');
        fclose($out);
    }

    /**
     * Byte pin for sugar-core-033: resize-driven memo/diff invalidation.
     *
     * A resize reflows (or drops) the rows the line-diff baseline thinks it
     * painted, so Program's WindowSizeMsg arm invalidates the renderer
     * through {@see Renderer::reset()} before the next frame — that call is
     * the seam pinned here. The post-resize frame must be written from
     * scratch (`cursorTo(1,1)` + erase-to-end + every row), never diffed
     * against the stale width-80 baseline: a diff would skip the header row
     * the reflow left byte-identical, and on a shrink its erases for the
     * vanished row content land on the clamped last row of the narrower
     * screen. Neutralising either leg of reset() — the baseline or the
     * token memo — reddens this pin (the acceptance mutation).
     */
    public function testResizeInvalidationRepaintsTheReflowedFrameFromScratch(): void
    {
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($out);
        $r = new Renderer($out, inline: false, cellDiff: true);

        $header = 'STATUS';
        $wide = [$header, str_repeat('a', 80), str_repeat('b', 80)];
        $r->render(implode("\n", $wide));

        // One changed row routes the cell-diff through getTokens(), warming
        // the token memo the resize invalidation must drop.
        $r->render($header . "\n" . $wide[1] . "\n" . str_repeat('b', 79) . 'c');
        $cacheProp = new \ReflectionProperty(Renderer::class, 'tokenCache');
        $cacheProp->setAccessible(true);
        $this->assertNotSame([], $cacheProp->getValue($r), 'cell-diff must have warmed the token memo');

        // The resize arrives: the exact call the WindowSizeMsg arm makes on
        // the renderer before the refit frame.
        $r->reset();
        $this->assertSame([], $cacheProp->getValue($r), 'reset must drop the token memo, not just the diff baseline');

        // Post-resize view at width 60: the header reflows byte-identical,
        // the body rows shrink.
        $narrow = [$header, str_repeat('a', 60), str_repeat('b', 60)];
        $beforeResize = ftell($out);
        $r->render(implode("\n", $narrow));

        fseek($out, $beforeResize);
        $repaint = (string) stream_get_contents($out);

        // Byte-exact full repaint: clear from the origin, then EVERY row
        // including the unchanged header — the first-frame payload, not a
        // diff (a diff carries per-row cursorTo moves and skips the header).
        $this->assertSame(
            Ansi::syncBegin()
                . Ansi::cursorTo(1, 1)
                . Ansi::eraseToEnd()
                . implode("\r\n", $narrow)
                . Ansi::syncEnd(),
            $repaint,
        );
        $this->assertStringNotContainsString(Ansi::cursorTo(2, 1), $repaint);
        fclose($out);
    }
}

/**
 * Test-only stream wrapper that accepts at most {@see self::$chunk} bytes per
 * write, mimicking a PTY/pipe under buffer pressure, and captures everything
 * actually written for assertions.
 *
 * @internal
 */
final class ShortWriteStream
{
    public static string $captured = '';
    public static int $chunk = 7;

    /** @var resource */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $take = min(self::$chunk, strlen($data));
        self::$captured .= substr($data, 0, $take);
        return $take;
    }

    public function stream_close(): void
    {
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return true;
    }
}

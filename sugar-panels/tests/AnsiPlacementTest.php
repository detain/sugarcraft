<?php

declare(strict_types=1);

namespace SugarCraft\Panels\Tests;

use SugarCraft\Panels\{Node, SugarPanels};
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;
use SugarCraft\Panels\Tests\Support\ReadsFrames;

/**
 * ANSI-aware content placement: escape sequences ride with the grapheme they
 * style (zero width), placement/truncation is measured by visible columns, and
 * an open style never bleeds past the content region.
 */
final class AnsiPlacementTest extends TestCase
{
    use ReadsFrames;
    private SugarPanels $panels;

    protected function setUp(): void
    {
        $this->panels = SugarPanels::new();
    }

    /** Strip every ANSI sequence (CSI/OSC/two-byte) so visible text can be asserted. */
    private static function strip(string $s): string
    {
        return Ansi::strip($s);
    }

    /**
     * What a live emulator would NEVER see: everything from a string run left
     * unterminated (OSC/DCS/SOS/PM/APC) to the end of the frame, because the
     * emulator is still in string state and eats those bytes as payload.
     *
     * This is the independent oracle the recovery is measured against, so it is
     * deliberately neither {@see Ansi::strip()} (which reports what is invisible,
     * not what is eaten) nor the library's own scanner (the code under test).
     * A run closed by ST (`ESC \`) or — OSC only — by BEL is consumed and
     * scanning resumes after the terminator; a stray ESC cancels the run and the
     * ESC is re-read fresh, the polarity escapeAt documents.
     */
    private static function swallowedTail(string $frame): string
    {
        $len = \strlen($frame);
        $i   = 0;
        while ($i + 1 < $len) {
            if ($frame[$i] !== "\x1b" || !\str_contains(']PX^_', $frame[$i + 1])) {
                $i++;
                continue;
            }
            $intro = $frame[$i + 1];
            $j     = $i + 2;
            while (true) {
                if ($j >= $len) {
                    return \substr($frame, $i); // no terminator ever arrived
                }
                if ($frame[$j] === "\x1b") {
                    if (($frame[$j + 1] ?? '') === '\\') {
                        break; // ST closes the run
                    }
                    $i = $j;
                    continue 2; // stray ESC cancels; the ESC rescans fresh
                }
                if ($intro === ']' && $frame[$j] === "\x07") {
                    break; // BEL closes an OSC (xterm)
                }
                $j++;
            }
            $i = $j + (($frame[$j] ?? '') === "\x07" ? 1 : 2);
        }

        return '';
    }

    /**
     * Assert no SGR style is left dangling: if the output carries any SGR
     * sequence, the LAST one must be a reset, so color can't bleed past the
     * content (the reset may sit before trailing pad spaces — that is correct,
     * the pad is intentionally unstyled).
     */
    private function assertNoDanglingStyle(string $out): void
    {
        if (preg_match_all('/\e\[[0-9;]*m/', $out, $m) > 0) {
            $last = end($m[0]);
            $this->assertTrue(
                $last === "\e[0m" || $last === "\e[m",
                'expected the final SGR to be a reset, got: ' . bin2hex($last),
            );
        }
    }

    private function renderLine(string $line, int $w, int $h = 1): string
    {
        return self::body($this->panels->render(Node::leaf($line)->withBorder(false), $w, $h));
    }

    public function testEscapesDoNotConsumeColumns(): void
    {
        // \e[1m and \e[0m are zero-width: 'AB' + 3 pad = exactly 5 visible cells.
        $out = $this->renderLine("\e[1mAB\e[0m", 5);

        $this->assertSame('AB   ', self::strip($out));
        $this->assertSame(5, Width::string($out));
        $this->assertStringContainsString("\e[1mA", $out); // escape rides with 'A'
    }

    public function testStyledLinePreservesVisibleWidth(): void
    {
        $out = $this->renderLine("\e[7mSEL\e[0m", 10);

        $this->assertSame('SEL       ', self::strip($out));
        $this->assertSame(10, Width::string($out));
    }

    public function testEscapesSurviveInOrder(): void
    {
        $out = $this->renderLine("\e[31mR\e[32mG\e[34mB\e[0m", 8);

        $posR = strpos($out, "\e[31m");
        $posG = strpos($out, "\e[32m");
        $posB = strpos($out, "\e[34m");
        $this->assertNotFalse($posR);
        $this->assertNotFalse($posG);
        $this->assertNotFalse($posB);
        $this->assertTrue($posR < $posG && $posG < $posB, 'color escapes kept their source order');
        $this->assertSame('RGB     ', self::strip($out));
    }

    public function testFittingReverseSpanKeepsItsReset(): void
    {
        $out = $this->renderLine("\e[7mSEL\e[0m", 6);

        $this->assertStringContainsString("\e[7mS", $out); // reverse opens on first cell
        $this->assertStringContainsString("\e[0m", $out);  // and is reset
        $this->assertSame('SEL   ', self::strip($out));
    }

    public function testClippedReverseSpanIsNotLeaked(): void
    {
        // Open reverse, NO reset, content wider than the region. Truncation must
        // close the span so color never bleeds into the border / next row.
        $out = $this->renderLine("\e[7mLONGTEXT", 4);

        $this->assertSame('LONG', self::strip($out));   // truncated by visible columns
        $this->assertSame(4, Width::string($out));
        $this->assertNoDanglingStyle($out);     // reset appended → no bleed
    }

    public function testUnbalancedStyleThatFitsIsClosed(): void
    {
        // A style opened but never reset by the source — even though it fits —
        // is terminated so it can't leak past the content region.
        $out = $this->renderLine("\e[1mBOLD", 8);

        $this->assertSame('BOLD    ', self::strip($out));
        $this->assertNoDanglingStyle($out);
    }

    public function testTruncated256ColorSpanIsClosed(): void
    {
        // 38;5;0 is a 256-color selector (fg = index 0), NOT a reset — the
        // trailing 0 must not be mistaken for one, so the clipped span still
        // gets a reset.
        $out = $this->renderLine("\e[38;5;0mDARKLONG", 4);

        $this->assertSame('DARK', self::strip($out));
        $this->assertNoDanglingStyle($out);
    }

    public function testTruncatedTruecolorSpanIsClosed(): void
    {
        // 38;2;r;g;b truecolor selector — five params consumed, style open.
        $out = $this->renderLine("\e[38;2;10;20;30mRGBLONG", 3);

        $this->assertSame('RGB', self::strip($out));
        $this->assertNoDanglingStyle($out);
    }

    public function testPlainContentIsByteIdenticalToSimplePlacement(): void
    {
        // Regression: unstyled content places one grapheme per cell + padding,
        // exactly as before the ANSI rework.
        $out = $this->renderLine('Hi', 5);

        $this->assertSame('Hi   ', $out);
    }

    public function testWideGraphemesKeepTheirTwoColumns(): void
    {
        // Two wide (CJK) graphemes = 4 visible columns + 2 pad = 6.
        $out = $this->renderLine('世界', 6);

        $this->assertSame(6, Width::string($out));
        $this->assertStringContainsString('世界', $out);
        $this->assertSame('世界  ', self::strip($out));
    }

    public function testWideGraphemeTruncatesOnCellBoundary(): void
    {
        // A wide grapheme that would overflow the last column is dropped whole
        // (no half-glyph), leaving the row exactly the region width.
        $out = $this->renderLine('A世B', 2);

        // 'A' (1) fits; '世' (2) would overflow col 2 → dropped; pad to width 2.
        $this->assertSame('A ', self::strip($out));
        $this->assertSame(2, Width::string($out));
    }

    public function testStyledWordSplitPreservesEscapesAndWidth(): void
    {
        // A single oversized styled word (no spaces) wraps on visible columns
        // and keeps its escapes attached.
        $out = $this->renderLine("\e[1mABCDEFGH\e[0m", 4, 3);
        $rows = explode("\n", $out);

        $this->assertSame('ABCD', rtrim(self::strip($rows[0])));
        $this->assertSame('EFGH', rtrim(self::strip($rows[1])));
        $this->assertStringContainsString("\e[1mA", $rows[0]); // bold rides with 'A'
        $this->assertStringEndsWith("\e[0m", $rows[0]);        // first chunk closed
    }

    public function testPlainWordSplitStillWraps(): void
    {
        $out = $this->renderLine('ABCDEFGH', 4, 3);
        $rows = explode("\n", $out);

        $this->assertSame('ABCD', rtrim(self::strip($rows[0])));
        $this->assertSame('EFGH', rtrim(self::strip($rows[1])));
    }

    /**
     * A DCS/SOS/PM/APC string is one escape run (m7).
     *
     * Parsing those as two-byte escapes turned the payload into painted text and
     * lost the real content that followed the terminator.
     */
    public function testStringTerminatedEscapesAreConsumedWhole(): void
    {
        foreach (['P', 'X', '^', '_'] as $intro) {
            $panels = \SugarCraft\Panels\SugarPanels::new();
            $frame = self::body($panels->render(
                \SugarCraft\Panels\Node::leaf("\x1b{$intro}1q42;43\x1b\\Z")->withBorder(false),
                6,
                1,
            ));
            $visible = \trim(\SugarCraft\Core\Util\Ansi::strip($frame));
            self::assertSame('Z', $visible, "introducer {$intro} lost or invented content");
            self::assertStringNotContainsString('q42', $visible);
        }
    }

    public function testOscSequenceIsZeroWidth(): void
    {
        // An OSC sequence (set window title) consumes no columns.
        $out = $this->renderLine("\e]0;title\x07X", 3);

        $this->assertSame('X  ', self::strip($out));
        $this->assertSame(3, Width::string($out));
        $this->assertStringContainsString("\e]0;title\x07", $out);
    }

    public function testOscSequenceWithStringTerminator(): void
    {
        // OSC terminated by ST (ESC \) instead of BEL.
        $out = $this->renderLine("\e]8;;https://x\e\\Y", 3);

        $this->assertSame('Y  ', self::strip($out));
    }

    public function testTwoByteEscapeIsGrouped(): void
    {
        // A non-CSI/OSC escape (ESC + one byte) is consumed as a two-byte
        // sequence and rides with the next grapheme.
        $out = $this->renderLine("\eMX", 3);

        $this->assertSame('X  ', self::strip($out));
        $this->assertStringContainsString("\eM", $out);
    }

    public function testZeroWidthGraphemeFoldsIntoPreviousCell(): void
    {
        // A zero-width space between A and B consumes no column and rides on A's
        // cell, so the visible width is just 'A' + 'B' + padding.
        $out = $this->renderLine("A\u{200b}B", 5);

        $this->assertSame(5, Width::string($out));
        $this->assertStringContainsString("A\u{200b}", $out);
    }

    public function testLeadingZeroWidthGraphemeIsCarried(): void
    {
        // A leading zero-width grapheme (no base yet) is carried onto the first
        // visible cell.
        $out = $this->renderLine("\u{200b}AB", 5);

        $this->assertSame(5, Width::string($out));
        $this->assertStringContainsString("\u{200b}A", $out);
    }

    public function testWideGraphemeWiderThanRegionIsDropped(): void
    {
        // A 2-column grapheme cannot fit a 1-column region — it is dropped whole
        // and the cell is padded, keeping the region exactly 1 visible column.
        $out = $this->renderLine('世', 1);

        $this->assertSame(' ', self::strip($out));
        $this->assertSame(1, Width::string($out));
    }

    public function testCsiNonSgrSequenceIsPreservedZeroWidth(): void
    {
        // A non-SGR CSI sequence (erase-in-line) is grouped zero-width and does
        // not flip the style-open state.
        $out = $this->renderLine("\e[2KX", 3);

        $this->assertSame('X  ', self::strip($out));
        $this->assertStringContainsString("\e[2K", $out);
    }

    public function testEmptyParamsResetClosesStyle(): void
    {
        // ESC[m (no params) is a reset, same as ESC[0m.
        $out = $this->renderLine("\e[7mX\e[m", 3);

        $this->assertSame('X  ', self::strip($out));
        $this->assertNoDanglingStyle($out);
    }

    public function testStrayEscapeBeforeMultibyteDoesNotSplitTheGrapheme(): void
    {
        // A bare ESC (not CSI/OSC) before a multi-byte grapheme must consume only
        // the ESC — never the grapheme's lead byte — so the grapheme stays whole
        // and a following visible char still renders.
        $out = $this->renderLine("\x1b好X", 6);

        $this->assertStringContainsString('好', $out);  // grapheme bytes intact
        $this->assertStringContainsString('X', $out);
        // Sanity: a real 2-byte escape (ASCII final byte) is still consumed whole.
        $out2 = $this->renderLine("\eMY", 4);
        $this->assertStringContainsString("\eM", $out2);
        $this->assertStringContainsString('Y', $out2);
    }

    public function testPanelsFactoryHelpersDelegateToNode(): void
    {
        $b = SugarPanels::new();
        $this->assertSame(Node::LEAF, $b->leaf('x')->kind);
        $this->assertSame(Node::HORIZONTAL, $b->horizontal($b->leaf('a'), $b->leaf('b'))->kind);
        $this->assertSame(Node::VERTICAL, $b->vertical($b->leaf('a'), $b->leaf('b'))->kind);
        $this->assertSame(Node::NOBORDER, $b->noBorder($b->leaf('a'))->kind);
    }

    public function testStyledLineInsideBorderedBoxDoesNotLeakIntoBorder(): void
    {
        // End-to-end: a reverse-video body line in a bordered leaf. The right
        // border cell must stay an unstyled box character (no color bleed).
        $layout = Node::leaf("\e[7mhighlighted")->withBorder(true)->withMinWidth(8)->withMinHeight(1);
        $out = self::body($this->panels->render($layout, 12, 3));

        // The reset appears before the row's right border glyph on the body row.
        $this->assertStringContainsString("\e[0m", $out);
        $body = explode("\n", $out)[1] ?? '';
        $this->assertStringEndsWith('│', self::strip($body)); // right border intact
    }

    // -------------------------------------------------------------------------
    // Divergence classes vs the Ansi::strip oracle (sugar-panels-008)
    // -------------------------------------------------------------------------

    /**
     * The paint path and sugar-core's strip oracle must consume the same bytes.
     * Each divergence class renders, and the body's stripped text is compared
     * against what the oracle leaves when run over the ORIGINAL content line —
     * if escapeAt ever eats (or spares) a byte the oracle disagrees with, the
     * painted row sits a column off the model and the diff stale-paints.
     */
    public function testPainterAndStripOracleAgreeOnEveryDivergenceClass(): void
    {
        $classes = [
            // ESC + Fs final (0x60-0x7e): lone ESC to the oracle, so 'c' is text.
            'ESC c (RIS)' => "\x1bcX",
            // ESC + intermediate (SCS "ESC ( 0"): '(' is 0x28 — outside the Fe
            // band — so the oracle leaves the whole "( 0" as text.
            'SCS select default charachset' => "\x1b( 0X",
            // ESC + control follower: not an escape at all; ESC M (0x4D) is.
            'ESC M (RI)' => "\x1bMX",
            // Stray ESC inside a string sequence: cancels it, then rescans.
            'OSC broken by a stray ESC' => "\x1b]0;pay\x1bloadX",
            // Unterminated string sequence: swallowed (see the polarity pin).
            'unterminated OSC' => "\x1b]0;neverclosed tail",
        ];

        foreach ($classes as $label => $content) {
            $width = 24;
            // Fresh renderer per class: a shared instance takes the diff path on
            // the second render, and a delta carries only changed cells.
            $body = self::body(SugarPanels::new()->render(Node::leaf($content)->withBorder(false), $width, 1));

            $this->assertSame(
                \str_pad(self::strip($content), $width, ' '),
                \substr(self::strip($body), 0, $width),
                "painter/strip placement desync: {$label}",
            );
            $this->assertSame(Width::string($content), \strlen(\rtrim(self::strip($body))), "width oracle must measure the painted body: {$label}");
        }
    }

    public function testUnterminatedStringSequenceSwallowsItsRemainder(): void
    {
        // -018 polarity pin: a string run that never meets BEL/ST is consumed to
        // end of input — the same discard Ansi::strip performs and the only
        // polarity under which grid, oracle and screen agree. Painting the
        // remainder would leave the ESC introducer riding in cell 0, so the
        // oracle reads 0 visible columns while the grid claims a cell per byte.
        $content = "\x1b]0;neverclosed tailX";

        $body = self::body($this->panels->render(Node::leaf($content)->withBorder(false), 30, 1));

        $this->assertSame(\str_repeat(' ', 30), substr(self::strip($body), 0, 30));
        $this->assertSame(0, Width::string($content), 'the oracle must agree: nothing after an unterminated OSC is visible');
    }

    public function testCanAndSubCancelAcsiRunMidSequence(): void
    {
        // -008 class 3: CAN/SUB cancel a CSI inclusive (ECMA-48 §5.4), exactly as
        // stripCsi does; without the arm the real final byte (0x40-0x7e) is
        // swallowed through as part of the run. Reached via the private scanner
        // because Sanitize strips CAN/SUB from node content — the arm is grammar
        // hygiene for every other byte source the scanner may see.
        $reflection = new \ReflectionMethod($this->panels, 'escapeAt');
        $reflection->setAccessible(true);

        $run = "\x1b[3\x18X"; // CSI params, CAN cancels, 'X' would have been the final
        $this->assertSame("\x1b[3\x18", $reflection->invoke($this->panels, $run, 0));
        $run = "\x1b[3\x1aX"; // SUB variant
        $this->assertSame("\x1b[3\x1a", $reflection->invoke($this->panels, $run, 0));
        $run = "\x1b[3\x1bX"; // a stray ESC cancels EXCLUSIVE — the ESC rescans fresh
        $this->assertSame("\x1b[3", $reflection->invoke($this->panels, $run, 0));
    }

    public function testDiffRoundTripIsStableAcrossEscapedContent(): void
    {
        // Same-grammar guarantee end-to-end: a first frame with a styled line,
        // then a delta to a mutated line. Re-applying the delta's changed cells
        // over the previous body must reproduce the new full frame byte-for-byte,
        // so a grammar desync cannot silently re-home or stale-paint either cell.
        $panels = SugarPanels::new();
        $first = self::body($panels->render(Node::leaf("\x1bcAB")->withBorder(false), 6, 1));
        $secondFull = self::body(SugarPanels::new()->render(Node::leaf("\x1bcAX")->withBorder(false), 6, 1));
        $delta = self::body($panels->render(Node::leaf("\x1bcAX")->withBorder(false), 6, 1));

        $this->assertNotSame($first, $secondFull, 'the two scenes differ (otherwise the round trip proves nothing)');
        // The changed cell is 'B'->'X' at visible column 3 (bytes: ESC,c,A,B — the
        // lone ESC rides with 'c'), so the delta must address exactly that cell.
        $this->assertStringContainsString("\x1b[1;3HX", $delta);
        $rebuilt = substr_replace($first, 'X', 3, 1); // bytes: ESC,c,A,B — 'B' is byte 3
        $this->assertSame($secondFull, $rebuilt);
        $this->assertSame('cAX   ', self::strip($rebuilt));
    }

    public function testATitleOfOnlyZeroWidthGlyphsLeaksNoPhantomColumn(): void
    {
        // A title is painted onto the top border row through drawBorder, not the
        // content path. A lone combining mark (no base to fuse with) is one
        // zero-width grapheme; if the title loop wrote it into a cell on its own,
        // bufferFromGrid would charge that slot width 1 (a non-empty cell) while
        // the terminal paints 0 columns there — a grid/screen desync, and the mark
        // would also overwrite the border dash it sat on. The loop now folds it
        // like placeLine does: with no base cell to carry onto it is dropped, so
        // the border stays whole and the row paints exactly its declared width.
        $node  = Node::leaf('x')->withBorder(true)->withTitle("\u{0301}");
        $frame = self::body($this->panels->render($node, 8, 3));
        $top   = \explode("\n", $frame)[0];

        // ╭ + six interior dashes + ╮ — the title contributed no visible column.
        $this->assertSame("╭──────╮", self::strip($top));
        // Model (8-cell row) and terminal (painted visible width) agree exactly.
        $this->assertSame(8, Width::string(self::strip($top)));
    }

    // -- Unterminated string-introducer recovery (sugar-panels-009) ----------

    public function testUnterminatedStringRunIsEmittedClosedWithST(): void
    {
        // A trusted payload whose terminal report got truncated must not leave
        // the emulator in string state: the run rides out with the ST its input
        // never carried.
        $bad   = "\x1b]8;;http://unterminated";
        $frame = self::body($this->panels->render(Node::leaf("run $bad")->withBorder(false), 24, 1));

        $this->assertStringContainsString($bad . "\x1b\\", $frame, 'the frame must end the run with ST');
        $this->assertSame('', self::swallowedTail($frame), 'nothing may be left in string state');
        // Closed, not dropped: the swallow polarity above keeps the whole payload.
        $this->assertStringContainsString($bad, $frame);
        $this->assertSame(1, \substr_count($frame, $bad), 'the run is emitted exactly once');
    }

    public function testEveryStringIntroducerFamilyIsClosed(): void
    {
        // OSC (ESC ]) closes on BEL or ST; DCS (ESC P), SOS (ESC X), PM (ESC ^)
        // and APC (ESC _) run to ST only. Truncated, each one would eat the rest
        // of the physical row.
        foreach ([']', 'P', 'X', '^', '_'] as $intro) {
            $frame = self::body($this->panels->render(Node::leaf("q \x1b{$intro}0;never")->withBorder(false), 24, 1));

            $this->assertStringContainsString(
                "\x1b{$intro}0;never\x1b\\",
                $frame,
                "ESC {$intro} must be emitted closed with ST",
            );
            $this->assertSame('', self::swallowedTail($frame), "ESC {$intro} left the emulator in string state");
        }
    }

    public function testUnterminatedRunDoesNotSwallowTheRestOfThePhysicalRow(): void
    {
        // The finding's scenario: a truncated introducer in one pane, with the
        // row divider and a neighboring pane sitting AFTER it in the same
        // physical row. Unclosed, the emulator eats every one of those bytes
        // while the grid believes them painted. Since the sp-S02 default flip
        // the container ships frameless, so this row is the frame's first.
        $bad  = "\x1b]8;;http://unterminated";
        $tree = Node::horizontal(
            Node::leaf("L $bad")->withBorder(false),
            Node::leaf('RIGHT')->withBorder(false),
        );
        $raw   = $this->panels->render($tree, 24, 3);
        $frame = self::body($raw);

        $this->assertSame('', self::swallowedTail($frame), 'the row tail must survive the run');
        // Not vacuous: the run really is on the wire, so the slice below reads
        // the bytes that follow it rather than an absent sequence.
        $this->assertStringContainsString($bad, $frame);
        $tail = \substr($frame, \strpos($frame, $bad) + \strlen($bad));
        $this->assertStringStartsWith("\x1b\\", $tail, 'the ST precedes everything the row carries after it');
        $this->assertStringContainsString('│', $tail, 'the shared border column is emitted after the ST');
        $this->assertStringContainsString('RIGHT', $tail, 'the neighboring pane is emitted after the ST');

        // And the physical row reads as the grid claims it: 24 cells wide.
        $row0 = self::rowsOf($raw, strip: true)[0];
        $this->assertSame(24, Width::string($row0), 'row 0 must be the viewport width in cells');
        $this->assertSame('L          │RIGHT       ', $row0);
    }

    public function testRecoveryHoldsOnDeltaFramesAndLeavesNoGhostCells(): void
    {
        // The diff cache skips unchanged cells, which is only honest while the
        // grid and the screen agree. Frame 1 must therefore reach the screen
        // whole, and the recovery must apply to the delta path too — not just to
        // the full repaint that opens a scene.
        $bad    = "\x1b]8;;http://unterminated";
        $panels = SugarPanels::new();
        $first  = self::body($panels->render(Node::leaf("L $bad")->withBorder(true), 24, 3));

        $this->assertSame('', self::swallowedTail($first), 'frame 1 leaves no run open');
        $this->assertStringContainsString('╰', $first, 'the bottom border survives frame 1');

        // Same size, same structure, and the cell carrying the run changes: the
        // delta re-paints exactly that cell, closed.
        $delta = self::body($panels->render(Node::leaf("L $bad!")->withBorder(true), 24, 3));

        $this->assertStringContainsString($bad . "!\x1b\\", $delta, 'a delta must close its run too');
        $this->assertSame('', self::swallowedTail($delta), 'a delta must leave no run open');
        $this->assertLessThan(\strlen($first), \strlen($delta), 'the second frame is a delta, not a repaint');
        // The untouched border cells are NOT re-sent, and that is safe only
        // because frame 1 emitted them where the terminal could see them.
        $this->assertStringNotContainsString('╰', $delta, 'unchanged cells stay out of the delta');
    }
}

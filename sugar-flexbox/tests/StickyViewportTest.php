<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Flexbox\Scrollbar;
use SugarCraft\Flexbox\Viewport;

final class StickyViewportTest extends TestCase
{

    // ---- withStickyHeader coercion ------------------------------------

    public function testWithStickyHeaderRejectsNegative(): void
    {
        // The name always promised this; FBX-30 delivers it. A negative
        // sticky count is an argument bug, not geometry — it REFUSES by
        // name and value instead of quietly clamping to 0. Zero still
        // means 'no sticky region' (testWithStickyHeaderZeroIsNoOp).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Viewport::withStickyHeader() needs a row count >= 0; got -5');
        Viewport::fromContent("one\ntwo\nthree", 20, 4)->withStickyHeader(-5);
    }

    public function testWithStickyHeaderZeroIsNoOp(): void
    {
        $vp = Viewport::fromContent("line1\nline2\nline3", 20, 3)->withStickyHeader(0);
        $this->assertStringContainsString('line1', $vp->view());
    }

    // ---- withStickyFooter coercion --------------------------------------

    public function testWithStickyFooterRejectsNegative(): void
    {
        // FBX-30: same refusal law on the footer door.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Viewport::withStickyFooter() needs a row count >= 0; got -5');
        Viewport::fromContent("one\ntwo\nthree", 20, 4)->withStickyFooter(-5);
    }

    public function testWithStickyFooterZeroIsNoOp(): void
    {
        $vp = Viewport::fromContent("line1\nline2\nline3", 20, 3)->withStickyFooter(0);
        $this->assertStringContainsString('line3', $vp->view());
    }

    // ---- Sticky header rendering ---------------------------------------

    public function testStickyHeaderAlwaysShowsFirstNLines(): void
    {
        // Use content that exceeds viewport height so scrolling is possible.
        $content = "header1\nheader2\nscrollable1\nscrollable2\nscrollable3\nfooter1";
        // stickyHeader=2, stickyFooter=1, viewport height=6, content has 6 lines
        $vp = Viewport::fromContent($content, 20, 6)
            ->withStickyHeader(2)
            ->withStickyFooter(1)
            ->withYOffset(0);

        $view = $vp->view();
        $lines = explode("\n", $view);

        // First 2 lines are the sticky header, always visible.
        $this->assertSame('header1', trim($lines[0]));
        $this->assertSame('header2', trim($lines[1]));
    }

    public function testStickyHeaderVisibleRegardlessOfScrollOffset(): void
    {
        // Use 50 lines so there's plenty to scroll through.
        $lines = [];
        for ($i = 0; $i < 50; $i++) {
            $lines[] = "line{$i}";
        }
        $content = implode("\n", $lines);

        // stickyHeader=2, stickyFooter=1, viewport height=6
        $vp = Viewport::fromContent($content, 20, 50)
            ->withStickyHeader(2)
            ->withStickyFooter(1);

        // Scroll well past the header content — header should still be at top.
        $scrolled = $vp->withYOffset(20);
        $view = $scrolled->view();
        $resultLines = explode("\n", $view);

        $this->assertSame('line0', trim($resultLines[0]));
        $this->assertSame('line1', trim($resultLines[1]));
    }

    // ---- Sticky footer rendering --------------------------------------

    public function testStickyFooterAlwaysShowsLastMLines(): void
    {
        $content = "header1\nmiddle1\nmiddle2\nmiddle3\nmiddle4\nfooter1";
        // stickyHeader=1, stickyFooter=1, viewport height=6, content has 6 lines
        $vp = Viewport::fromContent($content, 20, 6)
            ->withStickyHeader(1)
            ->withStickyFooter(1)
            ->withYOffset(0);

        $view = $vp->view();
        $lines = explode("\n", $view);
        $lastLine = trim($lines[count($lines) - 1]);

        $this->assertSame('footer1', $lastLine);
    }

    public function testStickyFooterVisibleRegardlessOfScrollOffset(): void
    {
        // 50 lines so there's plenty to scroll through.
        $lines = [];
        for ($i = 0; $i < 50; $i++) {
            $lines[] = "line{$i}";
        }
        $content = implode("\n", $lines);

        $vp = Viewport::fromContent($content, 20, 50)
            ->withStickyHeader(1)
            ->withStickyFooter(1);

        // Scroll way down — footer should still be at the bottom.
        $scrolled = $vp->withYOffset(40);
        $view = $scrolled->view();
        $resultLines = explode("\n", $view);
        $lastLine = trim($resultLines[count($resultLines) - 1]);

        $this->assertSame('line49', $lastLine);
    }

    // ---- Combined sticky header + footer ------------------------------

    public function testStickyHeaderAndFooterBothRendered(): void
    {
        $content = "H1\nH2\nscroll1\nscroll2\nscroll3\nF1";
        $vp = Viewport::fromContent($content, 20, 6)
            ->withStickyHeader(2)
            ->withStickyFooter(1)
            ->withYOffset(0);

        $view = $vp->view();
        $lines = explode("\n", $view);

        // Top: sticky header.
        $this->assertSame('H1', trim($lines[0]));
        $this->assertSame('H2', trim($lines[1]));
        // Bottom: sticky footer.
        $this->assertSame('F1', trim($lines[count($lines) - 1]));
    }

    public function testStickyHeaderAndFooterWithScrollOffset(): void
    {
        $content = "H1\nH2\nM1\nM2\nM3\nF1";
        $vp = Viewport::fromContent($content, 20, 6)
            ->withStickyHeader(2)
            ->withStickyFooter(1);

        $scrolled = $vp->withYOffset(1);
        $view = $scrolled->view();
        $lines = explode("\n", $view);

        // Header stays at top; footer stays at bottom.
        $this->assertSame('H1', trim($lines[0]));
        $this->assertSame('F1', trim($lines[count($lines) - 1]));
    }

    // ---- Fall-through when no sticky regions --------------------------

    public function testViewFallsThroughToInnerWhenNoStickyRegions(): void
    {
        $vp = Viewport::fromContent("line1\nline2\nline3", 20, 3)
            ->withStickyHeader(0)
            ->withStickyFooter(0);

        $this->assertStringContainsString('line1', $vp->view());
        $this->assertStringContainsString('line3', $vp->view());
    }

    // ---- Immutability -------------------------------------------------

    public function testStickyHeaderReturnsNewInstance(): void
    {
        $a = Viewport::fromContent("line1\nline2", 20, 3);
        $b = $a->withStickyHeader(1);
        $this->assertNotSame($a, $b);
    }

    public function testStickyFooterReturnsNewInstance(): void
    {
        $a = Viewport::fromContent("line1\nline2", 20, 3);
        $b = $a->withStickyFooter(1);
        $this->assertNotSame($a, $b);
    }

    // ---- Navigation preserves sticky state ----------------------------

    public function testLineUpPreservesStickyHeader(): void
    {
        $lines = [];
        for ($i = 0; $i < 20; $i++) {
            $lines[] = "line{$i}";
        }
        $content = implode("\n", $lines);

        $vp = Viewport::fromContent($content, 20, 10)
            ->withStickyHeader(2)
            ->withStickyFooter(1);

        $scrolled = $vp->withYOffset(5)->lineUp(1);
        $view = $scrolled->view();
        $resultLines = explode("\n", $view);

        $this->assertSame('line0', trim($resultLines[0]));
        $this->assertSame('line1', trim($resultLines[1]));
    }

    public function testLineDownPreservesStickyFooter(): void
    {
        $lines = [];
        for ($i = 0; $i < 20; $i++) {
            $lines[] = "line{$i}";
        }
        $content = implode("\n", $lines);

        $vp = Viewport::fromContent($content, 20, 10)
            ->withStickyHeader(1)
            ->withStickyFooter(1);

        $scrolled = $vp->withYOffset(0)->lineDown(5);
        $view = $scrolled->view();
        $resultLines = explode("\n", $view);

        $this->assertSame('line19', trim($resultLines[count($resultLines) - 1]));
    }

    // ---- Clamping when sticky regions exceed viewport height ----------

    public function testStickyHeaderClampedToViewportHeight(): void
    {
        // stickyHeader=5, stickyFooter=1, height=6 → header clamped to 5 (6-1=5)
        $vp = Viewport::fromContent("1\n2\n3\n4\n5\n6", 20, 6)
            ->withStickyHeader(5)
            ->withStickyFooter(1);

        $view = $vp->view();
        $lines = explode("\n", $view);
        $this->assertCount(6, $lines);
    }

    public function testStickyFooterClampedToViewportHeight(): void
    {
        // stickyHeader=1, stickyFooter=5, height=6 → footer clamped to 5 (6-1=5)
        $vp = Viewport::fromContent("1\n2\n3\n4\n5\n6", 20, 6)
            ->withStickyHeader(1)
            ->withStickyFooter(5);

        $view = $vp->view();
        $lines = explode("\n", $view);
        $this->assertCount(6, $lines);
    }

    /**
     * Sticky + scrollbar geometry: the content was padded
     * to the FULL width and paintScrollbar then appended its column — every
     * sticky row overflowed by one cell (21 wide at a request of 20), pushing
     * the terminal's last column into wrap. The scrollbar column must be
     * reserved BEFORE padding.
     */
    public function testStickyWithScrollbarNeverExceedsRequestedWidth(): void
    {
        $vp = Viewport::fromContent(\implode("\n", \range(1, 50)), 20, 6)
            ->withStickyHeader(1)
            ->withVerticalScrollbar(\SugarCraft\Flexbox\Scrollbar::vertical());

        $lines = \explode("\n", $vp->view());
        $this->assertCount(6, $lines);
        foreach ($lines as $line) {
            $this->assertSame(20, \SugarCraft\Core\Util\Width::string($line), 'sticky+scrollbar rows must be exactly the requested width');
        }
    }

    public function testShortDocumentNeverDuplicatesBetweenHeaderAndFooter(): void
    {
        // With sticky regions on a one-line document, the old footer clamp
        // ignored the document length and repeated the same line as header
        // AND footer — the screen reader read it twice.
        // FBX-44 addendum: a one-line document in a six-row box has nothing
        // scrolled out, so the frame is the PLAIN streaming frame — the dedup
        // law holds, now with the blank band gone too.
        $content = 'only line';
        $v = Viewport::fromContent($content, 20, 6)
            ->withStickyHeader(1)
            ->withStickyFooter(1);
        $view = $v->view();
        $this->assertSame(1, substr_count($view, 'only line'));
        $this->assertSame(
            Viewport::fromContent($content, 20, 6)->view(),
            $view,
            'a fitting document renders the plain streaming frame (finding-052)'
        );
    }

    public function testMiddleWindowStopsBeforeFooterRegion(): void
    {
        // The middle slice was bounded only by the scrollable HEIGHT, never
        // by the rows that remain before the footer region starts, so the
        // last line rendered in BOTH regions — breaking the absolute claim
        // in the feature list ("a row can never appear in both regions").
        // FBX-44 moved fitting documents onto the plain face, so the law is
        // pinned where it still binds: a document that actually scrolls.
        $content = implode("\n", ['h1', 'h2', 'm1', 'm2', 'm3', 'm4', 'm5', 'm6', 'f1', 'f2']);
        $v = Viewport::fromContent($content, 20, 6)
            ->withStickyHeader(2)
            ->withStickyFooter(2)
            ->withYOffset(4); // scrolled to the end

        $view = $v->view();
        $lines = explode("\n", $view);
        $this->assertCount(6, $lines);
        foreach (['h1', 'h2', 'm1', 'm2', 'm3', 'm4', 'm5', 'm6', 'f1', 'f2'] as $label) {
            $this->assertLessThanOrEqual(1, substr_count($view, $label), "{$label} appears in at most one region");
        }
        $this->assertStringContainsString('h1', $lines[0]);
        // The footer region owns the bottom rows; the 2-row middle window
        // stopped before f1's index (rows 6..7 = m5, m6 — not the footer).
        $this->assertStringContainsString('f2', $lines[5]);
        $this->assertStringNotContainsString('f1', $lines[2]);
        $this->assertStringNotContainsString('f1', $lines[3]);
    }

    public function testFittingDocumentWithStickyFooterRendersThePlainFrame(): void
    {
        // finding-052 verbatim: a 5-line doc in a 10-row frame with
        // footer 1 painted lines 1-4, FIVE blanks, then line 5 —
        // 'always visible at bottom' honoured literally, which reads as
        // corruption. Nothing is scrolled out, so the plain streaming
        // frame rules; the sticky region stays armed for growth.
        $content = "l1\nl2\nl3\nl4\nl5";
        $sticky = Viewport::fromContent($content, 20, 10)->withStickyFooter(1);
        $plain = Viewport::fromContent($content, 20, 10);
        $this->assertSame($plain->view(), $sticky->view());
        $this->assertSame(['l1', 'l2', 'l3', 'l4', 'l5'], array_map('trim', explode("\n", $sticky->view())));
    }

    public function testStickyRegionsStayArmedWhenTheDocumentGrowsPastTheBox(): void
    {
        // The fallback is per-document, not per-config: once content
        // exceeds the frame, the sticky face returns at every offset.
        $grown = Viewport::fromContent("a\nb", 20, 4)
            ->withStickyFooter(1)
            ->withContent("a\nb\nc\nd\ne");

        foreach ([0, 1] as $offset) {
            $lines = explode("\n", $grown->withYOffset($offset)->view());
            $this->assertSame('e', trim($lines[count($lines) - 1]), "footer pinned at offset {$offset}");
        }
    }

    public function testFooterOnlyStickyWindowNeverReachesIntoFooterRows(): void
    {
        // Same defect without any header: 4 lines in a 5-row frame with
        // footer 3 let the 2-row middle window slice rows 0..1 while the
        // footer re-rendered rows 1..3 — l2 appeared twice.
        // FBX-44 addendum: this doc fits the frame, so the whole output is
        // now the plain streaming face — the dedup law survives, and the
        // plain identity names the face that answered it.
        $v = Viewport::fromContent("l1\nl2\nl3\nl4", 20, 5)
            ->withStickyFooter(3);
        $view = $v->view();
        foreach (['l1', 'l2', 'l3', 'l4'] as $label) {
            $this->assertSame(1, substr_count($view, $label), "{$label} rendered exactly once");
        }
        $this->assertSame(Viewport::fromContent("l1\nl2\nl3\nl4", 20, 5)->view(), $view);
    }

    public function testStickyTruncatesOverlongLinesToViewportWidth(): void
    {
        // Content wider than the viewport escaped the sticky frame (the
        // base view() clamps only when no scrollbar is shown and the
        // offset is zero); every painted row must be exactly `width` cells.
        $wide = str_repeat('0123456789', 10);
        $v = Viewport::fromContent($wide, 10, 3)->withStickyHeader(1);
        $lines = explode("\n", $v->view());
        foreach ($lines as $i => $line) {
            $this->assertSame(10, \SugarCraft\Core\Util\Width::string($line), "row $i");
        }
        $this->assertStringStartsWith('0123456789', $lines[0]);
    }

    /**
     * FBX-S03 (finding-004): the reservation used to make a wide rune
     * PAINT; the door now refuses it at ingress instead (the README's
     * one-cell promise wins over the reservation's tolerance). Before the
     * door this pin was red — nothing threw.
     */
    public function testWideScrollbarRuneIsRefusedAtTheRuneDoor(): void
    {
        $content = implode("\n", array_map(
            static fn (int $n): string => 'line ' . $n,
            range(1, 20),
        ));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('scrollbar thumb rune');
        Viewport::fromContent($content, 10, 5)
            ->withStickyHeader(1)
            ->withScrollbar()
            ->withScrollbarRunes("\u{6771}", '│');
    }

    public function testWithSizeRejectsNegativeDimensions(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Viewport::fromContent('x', 20, 5)->withSize(40, -1);
    }

    // ---- withVerticalScrollbar accepts THIS lib's wrapper (shadowing trap) --

    public function testStickyPathPaintsTheSameScrollbarColumnAsThePlainPath(): void
    {
        // The old sticky substitution read only raw runes and ignored the
        // attached component, so one call produced two different scrollbars
        // (two in truth: the plain path painted the component's column,
        // the sticky path its own).
        $content = implode("\n", array_map(
            static fn (int $n): string => 'line ' . $n,
            range(1, 30),
        ));
        $plain = Viewport::fromContent($content, 20, 6)
            ->withVerticalScrollbar(Scrollbar::vertical());
        $sticky = $plain->withStickyHeader(1);

        $plainColumn = array_map(
            static fn (string $l): string => mb_substr($l, -1, null, 'UTF-8'),
            explode("\n", $plain->view()),
        );
        $stickyColumn = array_map(
            static fn (string $l): string => mb_substr($l, -1, null, 'UTF-8'),
            explode("\n", $sticky->view()),
        );

        $this->assertSame($plainColumn, $stickyColumn, 'one scrollbar, both paths');
        $this->assertContains('█', $stickyColumn, 'the component thumb rides the sticky frame');
        $this->assertContains('▲', $stickyColumn, 'the component arrows ride the sticky frame');
    }

    /**
     * FBX-S03 (finding-004): the component path slices its rendered column
     * one codepoint per row, so a CJK thumb carried through
     * withVerticalScrollbar mis-painted the sticky frame. The rune door
     * refuses it at the bar itself, before the viewport ever sees it.
     */
    public function testStickyWideThumbIsRefusedAtTheComponentDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('scrollbar thumb rune');
        Scrollbar::vertical()->withThumbChar("\u{6771}");
    }

    public function testTheViewportAcceptsItsOwnScrollbarWrapper(): void
    {
        // The documented companion is sugar-flexbox's own Scrollbar; the
        // parameter historically type-hinted the shadowing widgets import,
        // so the honest example threw a TypeError at the delegate boundary.
        $vp = Viewport::fromContent(\implode("\n", \range(1, 20)), 20, 6)
            ->withScrollbar()
            ->withVerticalScrollbar(Scrollbar::vertical());

        $again = $vp->withVerticalScrollbar(Scrollbar::horizontal());
        $this->assertNotSame($vp, $again, 'attaching a scrollbar stays immutable');

        $view = $again->view();
        $this->assertNotSame('', $view, 'a wrapped scrollbar must still render a frame');
        $this->assertSame(
            20,
            \SugarCraft\Core\Util\Width::string(\explode("\n", $view)[0]),
            'the scrollbar column stays inside the requested width',
        );
    }

    // ---- FBX-02: horizontal offset must slice EVERY sticky region -----

    /** Five 20-cell lines; digits ride both ends so every window offset
     *  paints bytes identifying WHICH line (and which cells) it shows. */
    private static function horizontalContent(): string
    {
        return implode("\n", array_map(
            static fn (int $i): string => sprintf('%d%s%d', $i, str_repeat('-', 17), $i),
            range(0, 4),
        ));
    }

    public function testStickyOffsetZeroPaintsLeadingWindows(): void
    {
        $vp = Viewport::fromContent(self::horizontalContent(), 10, 4)
            ->withStickyHeader(1)
            ->withStickyFooter(1);
        $this->assertSame(
            "0---------\n1---------\n2---------\n4---------",
            $vp->view(),
        );
        $this->assertTrue($vp->atLeftmost());
        $this->assertSame(0, $vp->xOffset());
    }

    public function testStickyMidOffsetDropsLeftCellsFromEveryRegion(): void
    {
        $vp = Viewport::fromContent(self::horizontalContent(), 10, 4)
            ->withStickyHeader(1)
            ->withStickyFooter(1)
            ->withXOffset(9);
        // Header, middle AND footer all shift by 9 cells — pre-fix the
        // sticky frame kept painting column zero at any offset.
        $this->assertSame(
            "---------0\n---------1\n---------2\n---------4",
            $vp->view(),
        );
        foreach (explode("\n", $vp->view()) as $i => $line) {
            $this->assertSame(10, \SugarCraft\Core\Util\Width::string($line), "row $i");
        }
    }

    public function testStickyRightmostOffsetPinsTailWindowsAndQueryState(): void
    {
        $vp = Viewport::fromContent(self::horizontalContent(), 10, 4)
            ->withStickyHeader(1)
            ->withStickyFooter(1)
            ->scrollRight(10);
        $this->assertSame(
            "---------0\n---------1\n---------2\n---------4",
            $vp->view(),
            'the tail windows are the rightmost pixels',
        );
        $this->assertSame(9, $vp->xOffset(), 'offset clamps to maxXOffset');
        $this->assertTrue($vp->atRightmost(), 'content wider than the viewport, scrolled fully right');
        $this->assertFalse($vp->atLeftmost());
        $this->assertSame(1.0, $vp->horizontalScrollPercent());
    }

    public function testStickyQueryStateAgreesWithPaintedPixelsMidScroll(): void
    {
        $mid = Viewport::fromContent(self::horizontalContent(), 10, 4)
            ->withStickyHeader(1)
            ->withStickyFooter(1)
            ->withXOffset(5);
        $this->assertFalse($mid->atLeftmost());
        $this->assertFalse($mid->atRightmost());
        $this->assertEqualsWithDelta(5 / 9, $mid->horizontalScrollPercent(), 0.0001);
        $edge = $mid->withXOffset(9);
        // The first painted row is header line 0 starting exactly at cell 9.
        $this->assertSame('---------0', explode("\n", $edge->view())[0]);
    }

    public function testStickyHeaderOnlyAndFooterOnlySliceToo(): void
    {
        // FBX-S32 (finding-050) moved ONE byte of this pin: the header-only
        // frame scrolls, its bottom row shows line 3 and line 4 still sits
        // below it, so the default more-content hint reserves that row's last
        // cell. The footer-only twin is unchanged because its footer region
        // paints the document's tail — nothing remains below, nothing marks.
        $headerOnly = Viewport::fromContent(self::horizontalContent(), 10, 4)
            ->withStickyHeader(1)
            ->withXOffset(9);
        $this->assertSame(
            "---------0\n---------1\n---------2\n---------…",
            $headerOnly->view(),
        );
        foreach (explode("\n", $headerOnly->view()) as $i => $line) {
            $this->assertSame(10, \SugarCraft\Core\Util\Width::string($line), "row $i");
        }

        $footerOnly = Viewport::fromContent(self::horizontalContent(), 10, 3)
            ->withStickyFooter(1)
            ->withXOffset(9);
        $this->assertSame(
            "---------0\n---------1\n---------4",
            $footerOnly->view(),
        );
    }

    public function testNonStickyPathDropsLeftCellsThenClampsToWidth(): void
    {
        // FBX-43 (golden moved, disclosed): the plain path used to return
        // the delegate's unclamped 16-cell row here; it now drops the left
        // cells exactly as before and THEN clamps to width() like the
        // sticky and scrollbar faces.
        $vp = Viewport::fromContent('0123456789abcdefghij', 10, 1)->withXOffset(4);
        $this->assertSame('456789abcd', $vp->view());
    }

    /** @return array<string, array{Viewport}> */
    public static function faces(): array
    {
        $doc = "short\n" . str_repeat('w', 40) . "\n日本語日本語\n\n\x1b[31mred\x1b[0m line";
        $base = Viewport::fromContent($doc, 12, 4);
        return [
            'plain'            => [$base],
            'plain x-scrolled' => [$base->withXOffset(2)],
            'plain y-scrolled' => [$base->withYOffset(1)],
            'sticky'           => [Viewport::fromContent($doc . "\nx\ny\nz", 12, 4)->withStickyHeader(1)],
            'scrollbar'        => [$base->showScrollbar(true)],
            'narrow plain'     => [Viewport::fromContent($doc, 3, 4)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('faces')]
    public function testEveryRowIsExactlyWidthCells(Viewport $vp): void
    {
        $this->assertNotSame('', $vp->view());
        foreach (explode("\n", $vp->view()) as $i => $row) {
            $this->assertSame(
                $vp->width(),
                \SugarCraft\Core\Util\Width::string($row),
                "row {$i} is not width() cells: " . json_encode($row),
            );
        }
    }

    public function testPlainRowCountStaysStreaming(): void
    {
        // Widths unify; the row COUNT does not (a 1-line doc paints 1 row).
        $this->assertCount(1, explode("\n", Viewport::fromContent('hi', 6, 5)->view()));
        $this->assertSame('hi    ', Viewport::fromContent('hi', 6, 5)->view());
    }

    // ---- FBX-S32: height-stable armed chrome (finding-050) -------------

    public function testArmedChromeIsHeightStableFromTheFirstFrame(): void
    {
        // The chrome pop: an armed pane used to paint ONE row for an empty or
        // short document and grow to `height` rows as content arrived, so the
        // same box jumped under a host that streamed lines in. The armed face
        // now pads to the frame — the track/thumb column exists from the
        // first row of chrome, whatever the document holds.
        $armed = Viewport::new(10, 4)->showScrollbar();
        $rows = explode("\n", $armed->view());
        $this->assertCount(4, $rows, 'an armed empty document still paints the column at full height');
        $this->assertSame(4, $armed->renderedLineCount(), 'the query mirrors the paint on the armed face');
        foreach ($rows as $i => $row) {
            $this->assertSame(10, \SugarCraft\Core\Util\Width::string($row), "row $i");
        }

        // The before/after byte pin the seat asks for: growing the SAME box
        // from empty to a full-height document moves the BODY cells only; the
        // chrome column is already there, row for row, in both frames.
        $grown = $armed->withContent("l1\nl2\nl3\nl4");
        $before = explode("\n", $armed->view());
        $after = explode("\n", $grown->view());
        $this->assertCount(count($before), $after, 'no chrome pop: the row count is the frame height in both');
        $this->assertSame(
            array_map(static fn (string $r): string => mb_substr($r, -1, 1, 'UTF-8'), $before),
            array_map(static fn (string $r): string => mb_substr($r, -1, 1, 'UTF-8'), $after),
            'the chrome column is the same shape before and after content arrives',
        );
    }

    public function testBarOffFacesKeepTheStreamingRowCount(): void
    {
        // The pad belongs to the armed face alone: bar-off, a 1-line document
        // in a 5-row frame still paints 1 row and answers 1 (the FBX-43
        // streaming law StickyViewportTest::testPlainRowCountStaysStreaming
        // pins, and the renderedLineCount mirror below).
        $this->assertCount(1, explode("\n", Viewport::fromContent('hi', 6, 5)->showScrollbar(false)->view()));
        $this->assertSame(1, Viewport::fromContent('hi', 6, 5)->showScrollbar(false)->renderedLineCount());
    }

    // ---- FBX-S32: the default more-content hint (finding-050) ----------

    public function testOverflowFrameMarksItsBottomRowAndFittingFramesDoNot(): void
    {
        // Polarity 1 — overflow: line 5 sits below the 4-row window, so the
        // bottom row reserves its last cell for the hint.
        $overflow = Viewport::fromContent("l1\nl2\nl3\nl4\nl5", 10, 4);
        $rows = explode("\n", $overflow->view());
        $this->assertSame('l4' . str_repeat(' ', 7) . '…', $rows[3]);
        $this->assertStringNotContainsString('…', $rows[0], 'the hint is the bottom row, not every row');

        // Polarity 2 — a fitting document has nothing below it: byte-identical
        // to the pre-hint frame (the acceptance's "existing frames unchanged
        // when no overflow"), which the opt-out pin below also proves.
        $fits = Viewport::fromContent("l1\nl2\nl3", 10, 4);
        $this->assertSame(
            "l1        \nl2        \nl3        ",
            $fits->view(),
        );

        // Polarity 3 — scrolled to the last line, the hint releases the cell.
        $bottom = $overflow->gotoBottom();
        $this->assertStringNotContainsString('…', $bottom->view(), 'the last page needs no "more" signal');
    }

    public function testHintReservesACellSoEveryRowStillMeasuresWidth(): void
    {
        // Reserve, not steal: the marked row's body clamps to width-1 before
        // the hint lands, so the row-width law holds even when the bottom
        // line is wider than the frame.
        $content = implode("\n", array_map(
            static fn (int $n): string => str_repeat('x', 20) . $n,
            range(1, 6),
        ));
        $vp = Viewport::fromContent($content, 10, 4);
        foreach (explode("\n", $vp->view()) as $i => $row) {
            $this->assertSame(10, \SugarCraft\Core\Util\Width::string($row), "row $i");
        }
        $rows = explode("\n", $vp->view());
        $this->assertSame('xxxxxxxxx…', $rows[3], 'one content cell gives way to the hint, never a second one');
    }

    public function testStickyFooterOwnedTailIsNeverMarked(): void
    {
        // The footer region paints the document's last line, so a sticky
        // frame with a footer has nothing "below" its bottom row even while
        // the middle window still has rows to show.
        $vp = Viewport::fromContent("l1\nl2\nl3\nl4\nl5", 10, 4)
            ->withStickyHeader(1)
            ->withStickyFooter(1);
        $this->assertStringNotContainsString('…', $vp->view());
    }

    // ---- renderedLineCount: the emitted-row query (FBX-S31, finding-049) --

    #[\PHPUnit\Framework\Attributes\DataProvider('faces')]
    public function testRenderedLineCountMatchesThePaintedRows(Viewport $vp): void
    {
        // The query is the PAINT's row count, not the delegate's window
        // notion — pinned against every face so neither render law can
        // drift from the other without going red here.
        $this->assertSame(
            count(explode("\n", $vp->view())),
            $vp->renderedLineCount(),
        );
    }

    public function testRenderedLineCountAnswersHeightOnTheScrollingStickyFace(): void
    {
        $content = implode("\n", array_map(static fn (int $i): string => "line{$i}", range(1, 30)));
        $vp = Viewport::fromContent($content, 20, 6)
            ->withStickyHeader(1)
            ->withStickyFooter(1);

        foreach ([0, 10, 24] as $offset) {
            $scrolled = $vp->withYOffset($offset);
            $this->assertSame(6, $scrolled->renderedLineCount(), "sticky face at offset {$offset}");
            $this->assertCount(6, explode("\n", $scrolled->view()));
        }
    }

    public function testRenderedLineCountFollowsTheStreamingFallbackWhenStickyIsArmed(): void
    {
        // A fitting document with regions armed renders the plain frame
        // (finding-052), so the query answers the streaming count, not
        // height — the FACE decides the rows, the query only reports.
        $v = Viewport::fromContent("l1\nl2\nl3", 20, 10)->withStickyHeader(1);
        $this->assertSame(3, $v->renderedLineCount());
        $this->assertCount(3, explode("\n", $v->view()));
    }
}

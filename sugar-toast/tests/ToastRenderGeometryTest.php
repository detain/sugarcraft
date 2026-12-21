<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\{Ansi, Width};
use SugarCraft\Toast\{Action, AlertTypeDefinition, AlertTypeRegistry, Position, Toast, ToastType};

/**
 * Frame-geometry pins for the round-2026-09-30 render audit (findings C2,
 * M3, M4, M5). Every expectation here is exact-row/zero-based — the audit
 * showed contains-string pins were keeping four placement defects alive
 * under a green suite.
 *
 * The composite model under test: background fills a viewport-wide frame;
 * each alert box is its own (possibly narrower) buffer blitted at its
 * position, so the canvas survives beyond maxWidth, right of narrow boxes,
 * and bottom stacks never grow the frame past the viewport.
 */
final class ToastRenderGeometryTest extends TestCase
{
    /** 24-row reference canvas so every 9-position landing is distinct. */
    private const BG24 = "line\n";

    /**
     * The audit's 9-position table: (x, y) of the box's ╭ corner for a
     * 50-wide × 3-row box on an 80×24 viewport. Pre-fix, xOffset was always
     * 0 (every box glued to the left edge).
     *
     * @return array<string, array{Position, int, int}>
     */
    public static function positionLandings(): array
    {
        return [
            'TopLeft' => [Position::TopLeft, 0, 0],
            'TopCenter' => [Position::TopCenter, 15, 0],
            'TopRight' => [Position::TopRight, 30, 0],
            'MiddleLeft' => [Position::MiddleLeft, 0, 10],
            'MiddleCenter' => [Position::MiddleCenter, 15, 10],
            'MiddleRight' => [Position::MiddleRight, 30, 10],
            'BottomLeft' => [Position::BottomLeft, 0, 21],
            'BottomCenter' => [Position::BottomCenter, 15, 21],
            'BottomRight' => [Position::BottomRight, 30, 21],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('positionLandings')]
    public function testEachPositionLandsTheBoxOnItsOwnCell(Position $position, int $x, int $y): void
    {
        $rows = $this->rows($position);

        $tops = [];
        foreach ($rows as $i => $row) {
            $col = \strpos($row, '╭');
            if ($col !== false) {
                $tops[$i] = $col;
            }
        }

        $this->assertSame([$y => $x], $tops, "{$position->name}: exactly one box top, at ({$x},{$y})");
        // The box must be whole inside the frame: base row carries ╰.
        $this->assertStringContainsString('╰', $rows[$y + 2]);
    }

    public function testAllNineLandingsAreDistinct(): void
    {
        $seen = [];
        foreach (self::positionLandings() as $name => [$position, , ]) {
            foreach ($this->rows($position) as $i => $row) {
                $col = \strpos($row, '╭');
                if ($col !== false) {
                    $seen["{$i}:{$col}"][] = $name;
                }
            }
        }

        $this->assertCount(9, $seen, 'the 9 positions must occupy 9 distinct anchor cells');
        foreach ($seen as $anchor => $names) {
            $this->assertCount(1, $names, "anchor {$anchor} claimed by multiple positions: " . \implode(',', $names));
        }
    }

    public function testBackgroundBeyondMaxWidthSurvives(): void
    {
        // Audit C2: maxWidth 50 used to CLIP THE FRAME itself, so a 60-char
        // background row lost cells 50-59 and the emitted rows were narrower
        // than the viewport. Now only the box is capped; the frame is wide.
        $bg = \str_repeat(\str_repeat('0123456789', 6) . "\n", 12);
        $rows = $this->clean(Toast::new(50)->alert(ToastType::Info, 'msg')->view($bg, 80, 12));

        // Row 0 is the box top border (cols 0-49); the band right of the box
        // keeps the background's second '0123456789' run.
        $border = '╭' . \str_repeat('─', 48) . '╮';
        $this->assertStringStartsWith($border, $rows[0]);
        $this->assertSame('0123456789', \substr($rows[0], \strlen($border), 10));

        // A background row below the 3-row box is byte-exact.
        $this->assertSame(\str_repeat('0123456789', 6), $rows[3]);
    }

    public function testCanvasRightOfNarrowBoxSurvives(): void
    {
        // Audit M5: the alert buffer used to be viewport-wide, so its blank
        // cells right of a narrow box were blitted OVER the background.
        $bg = \str_repeat(\str_repeat('B', 30) . "\n", 12);
        $rows = $this->clean(
            Toast::new(50)->withMinWidth(10)->alert(ToastType::Info, 'Hi')->view($bg, 40, 12)
        );

        // Box occupies cells 0-9 (minWidth 10); background 'B' survives from
        // cell 10 through its 30th cell, then frame padding.
        $this->assertSame('│', \substr($rows[1], 0, 3), 'box left border (cells 0-9: │ ℹ space H i 4sp │)');
        $this->assertSame('│', \substr($rows[1], 13, 3), 'box right border closes cell 9');
        $this->assertSame(\str_repeat('B', 20), \substr($rows[1], 16, 20), 'canvas cells 10-29 keep their background');
        $this->assertSame(\str_repeat('B', 30), $rows[4], 'rows below the box keep their background');
    }

    public function testBottomToastStaysInsideTheViewport(): void
    {
        // Audit M3: the sizing pass passed (cumulative − height) where the
        // placement pass wanted plain cumulative, inflating the frame so a
        // single bottom toast emitted BELOW the caller's content.
        $rows = $this->clean(
            Toast::new(50)->withPosition(Position::BottomCenter)
                ->alert(ToastType::Info, 'one')->view(self::bg(12), 80, 12)
        );

        $this->assertCount(12, $rows, 'a 3-row bottom toast must not grow a 12-row frame');
        $this->assertSame('line', $rows[8], 'first row under the box is still background');
        $this->assertStringContainsString('╭', $rows[9]);
        $this->assertStringStartsWith('line', $rows[9]);
        $this->assertStringEndsWith('╮', $rows[9]);
        $this->assertStringEndsWith('╯', $rows[11], 'box base sits flush on the last row');
    }

    public function testBottomStacksUpwardInsideTheFrame(): void
    {
        $toast = Toast::new(50)->withPosition(Position::BottomCenter);
        foreach (['x1', 'x2', 'x3'] as $message) {
            $toast = $toast->alert(ToastType::Info, $message);
        }
        $rows = $this->clean($toast->view(self::bg(24), 80, 24));

        $this->assertCount(24, $rows, 'three stacked bottom toasts must stay inside the 24-row viewport');
        $tops = [];
        $bases = [];
        foreach ($rows as $i => $row) {
            if (\str_contains($row, '╭')) {
                $tops[] = $i;
            }
            if (\str_contains($row, '╰')) {
                $bases[] = $i;
            }
        }
        // Queue order stacks UPWARD from the base row: first alert lowest.
        $this->assertSame([15, 18, 21], $tops, 'box tops stack upward, 3 rows apart');
        $this->assertSame(23, \max($bases), 'the lowest box base is flush with the viewport floor');
        $this->assertSame('line', $rows[12], 'canvas above the stack is untouched background');
    }

    public function testBoxIsCappedByViewportNotJustMaxWidth(): void
    {
        // maxWidth 100 on a 40-wide viewport: the box shrinks to the frame
        // instead of overflowing it (resolveWidth's capWidth parameter).
        $rows = $this->clean(
            Toast::new(100)->alert(ToastType::Info, 'msg')->view(self::bg(12), 40, 12)
        );

        $this->assertSame('╭' . \str_repeat('─', 38) . '╮', $rows[0]);
    }

    /**
     * finding 035 (sugar-toast-STEP-20): fit-content budgets the REAL
     * per-alert icon cells. An 8-cell custom prefix (the definition door's
     * MAX_PREFIX_CELLS) on a short message must grow the box and keep its
     * glyph when the viewport has room — the drop law fires only when the
     * frame genuinely cannot fit icon + one content cell.
     */
    public function testFitContentBoxKeepsWideCustomPrefixGlyph(): void
    {
        $toast = Toast::new(40)
            ->withTypeRegistry(AlertTypeRegistry::new()->with(
                AlertTypeDefinition::new('deploy', 'DEPLOY!!')
            ))
            ->withMinWidth(10);

        $rows = $this->clean($toast->alert('deploy', 'hi')->view('', 60, 6));
        $this->assertStringContainsString('DEPLOY!!', $rows[1], 'fit-content grows around the 8-cell prefix');
        $this->assertStringContainsString('hi', $rows[1], 'the message keeps its cell next to the wide prefix');
        // message 2 + prefix 8 + space 1 + borders/padding 4 = 15 cells.
        $this->assertSame('╭' . \str_repeat('─', 13) . '╮', $rows[0], 'the box is exactly as wide as its budget');

        // The narrow-viewport degrade law still drops gracefully: cap 10
        // leaves inner 8 < icon 9 + one content cell.
        $narrow = $this->clean($toast->alert('deploy', 'hi')->view('', 10, 6));
        $this->assertStringNotContainsString('DEPLOY!!', $narrow[1], 'a viewport that cannot fit the glyph still degrades');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function straddleWidths(): array
    {
        return ['width 78' => [78], 'width 79' => [79], 'width 80' => [80]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('straddleWidths')]
    public function testWideGlyphStraddlingTheLastColumnNeverOverhangsTheViewport(int $width): void
    {
        // Finding sugar-toast-005: with exactly one column left, scanLine
        // planted the gw=2 cell and skipped its continuation — the grid held
        // $width cells but toAnsi() painted the full 2-cell glyph, so the
        // physical line measured $width + 1. The walker now applies
        // sugar-cellbuffer's own boundary law (Buffer::fromString's straddle
        // arm: "reserve one column and drop the glyph") with a blank
        // substitute, so view() round-trips through the engine it feeds.
        // Both backgrounds pin the parity: 40×'漢' straddles at 79, and
        // 'a'+40×'漢' straddles at 78 and 80. The box must be queued — with
        // an empty queue view() echoes the background verbatim and never
        // reaches scanLine.
        $toast = Toast::new()->alert(ToastType::Info, 'msg');
        foreach ([\str_repeat('漢', 40), 'a' . \str_repeat('漢', 40)] as $bgLine) {
            $rows = $this->clean($toast->view(\str_repeat($bgLine . "\n", 4), $width, 4));

            foreach ($rows as $i => $row) {
                $this->assertLessThanOrEqual(
                    $width,
                    Width::string($row),
                    "row {$i} of a wide background overhangs the {$width}-cell viewport (measured " . Width::string($row) . ')'
                );
            }
        }
    }

    public function testWideGlyphControlEndingInSingleWidthStaysByteCorrect(): void
    {
        // The finding's control: '…漢a' ends on a single-width cluster, so
        // the straddle guard must not touch the ordinary path — the row
        // comes back byte-exact at its full 79 cells.
        $bgLine = \str_repeat('漢', 39) . 'a';
        $rows = $this->clean(
            Toast::new()->alert(ToastType::Info, 'msg')->view(\str_repeat($bgLine . "\n", 4), 79, 4)
        );

        // Row 3 is below the 3-row TopLeft box: pure background scan.
        $this->assertSame($bgLine, $rows[3], 'the …漢a control survives the guard byte-correct');
        $this->assertSame(79, Width::string($rows[3]), 'the control fills the viewport exactly');
    }

    public function testSingleOverTallBoxGrowsTheFrameByDefault(): void
    {
        // sugar-toast-006, the PUBLISHED growth rule: fold-to-fit arms for
        // multi-box stacks only — one over-tall box GROWS the frame. Pinned
        // as the default (maxBoxHeight null) byte-behavior the opt-in door
        // must not silently replace.
        $msg = \str_repeat('disk failure ', 60);
        $rows = $this->clean(Toast::new(24)->alert(ToastType::Error, $msg)->view('', 24, 8));
        $this->assertGreaterThan(8, \count($rows), 'an 8-row viewport emits a taller frame for one over-tall box (growth rule)');
    }

    public function testMaxBoxHeightCeilingsTheOverTallBox(): void
    {
        // sugar-toast-006: the opt-in ceiling keeps the header band and
        // replaces the tail with ONE '+N hidden' fold row in the stack-fold
        // grammar, so the frame stops at the ceiling.
        $msg = \str_repeat('disk failure ', 60);
        $toast = Toast::new(24)->withPosition(Position::TopLeft)->alert(ToastType::Error, $msg);
        $grown = \count($this->clean($toast->view('', 24, 8)));
        $rows = $this->clean($toast->withMaxBoxHeight(8)->view('', 24, 8));

        $this->assertCount(8, $rows, 'the ceiling holds the frame at 8 rows');
        $this->assertLessThan($grown, \count($rows));
        $this->assertStringStartsWith('╭', $rows[0], 'the header band is kept');
        $this->assertMatchesRegularExpression('/\+\d+ hidden/', $rows[7], 'the tail is one +N hidden fold row');
        $this->assertSame($grown - 7, (int) preg_replace('/.*\+(\d+) hidden.*/', '$1', $rows[7]), 'N counts exactly the rows clipped away');
    }

    public function testMaxBoxHeightRefusesDegenerateCeilings(): void
    {
        // Fail-loud law: a clipped box is a kept row plus the fold row at
        // minimum, so 1/0/negatives throw (the withMaxConcurrent idiom).
        foreach ([1, 0, -3] as $rows) {
            $thrown = null;
            try {
                Toast::new()->withMaxBoxHeight($rows);
            } catch (\InvalidArgumentException $e) {
                $thrown = $e->getMessage();
            }
            $this->assertNotNull($thrown, "ceiling {$rows} must be refused");
            $this->assertStringContainsString('minimum ceiling is 2', $thrown);
        }
        $this->assertNull(Toast::new()->withMaxBoxHeight(null)->maxBoxHeight(), 'null = the documented default (no ceiling)');
        $this->assertSame(2, Toast::new()->withMaxBoxHeight(2)->maxBoxHeight(), 'the edge ceiling 2 is accepted');
    }

    public function testMaxBoxHeightNeverLeavesAPhantomActionRect(): void
    {
        // sugar-toast-STEP-08 MAJOR: the withMaxBoxHeight() clip keeps the
        // box's TOP rows and buries its tail, where the action band lives.
        // The layout() invariant ("pixels and the hit-test can never
        // disagree") demands actionRects()/actionAt() drop a button the clip
        // removed — a rect over a buried button is a phantom hit target on
        // message text. No earlier maxBoxHeight test carried an Action, so
        // the suite could not see the desync; this does, in both directions.
        $retry = Action::new('Retry', static function () {});
        $msg = \str_repeat('disk failure ', 60);
        $toast = Toast::new(24)
            ->withPosition(Position::TopLeft)
            ->alert(ToastType::Error, $msg, actions: [$retry]);

        // (1) The ceiling cuts into the band: [Retry] is painted on NO row,
        // so no rect may exist and actionAt() must be null everywhere.
        $clipped = $toast->withMaxBoxHeight(6);
        $clippedRows = $this->clean($clipped->view('', 24, 8));
        $this->assertSame(
            [],
            $this->paintedActionRows($clippedRows),
            'a ceiling that cuts into the button band paints no [Retry] row'
        );
        $this->assertSame([], $clipped->actionRects('', 24, 8), 'the buried band emits no rects');
        $this->assertNoPhantomActionTargets($clipped, $clippedRows, 24);

        // (2) The ceiling sits above the band (the box fits, no clip): the
        // button IS painted, so exactly one rect lands on that row and
        // actionAt() dispatches it there — the other half of "only where
        // painted".
        $shown = $toast->withMaxBoxHeight(43);
        $shownRows = $this->clean($shown->view('', 24, 8));
        $painted = $this->paintedActionRows($shownRows);
        $this->assertCount(1, $painted, 'the un-clipped band paints its one [Retry] row');
        $rects = $shown->actionRects('', 24, 8);
        $this->assertCount(1, $rects, 'a painted button yields exactly one rect');
        $this->assertSame($painted[0], $rects[0]['row'], 'the rect sits on the painted row');
        $this->assertSame(
            $retry,
            $shown->actionAt($rects[0]['col'], $rects[0]['row'], '', 24, 8),
            'actionAt() dispatches the button where it is painted'
        );
        $this->assertNoPhantomActionTargets($shown, $shownRows, 24);
    }

    /**
     * Frame rows whose stripped text carries a painted [Retry] button.
     *
     * @param list<string> $rows clean() output
     * @return list<int>
     */
    private function paintedActionRows(array $rows): array
    {
        $painted = [];
        foreach ($rows as $i => $row) {
            if (\str_contains($row, '[Retry]')) {
                $painted[] = $i;
            }
        }

        return $painted;
    }

    /**
     * Sweep every frame cell: actionAt() must never return an Action on a row
     * that does not paint its button — the phantom the clip used to create.
     *
     * @param list<string> $rows clean() output
     */
    private function assertNoPhantomActionTargets(Toast $toast, array $rows, int $width): void
    {
        $painted = $this->paintedActionRows($rows);
        foreach ($rows as $r => $row) {
            for ($c = 0; $c < $width; $c++) {
                $hit = $toast->actionAt($c, $r, '', $width, 8);
                if ($hit !== null) {
                    $this->assertContains(
                        $r,
                        $painted,
                        "actionAt(col={$c},row={$r}) returned '{$hit->label}' but row {$r} paints no button (phantom hit target)"
                    );
                }
            }
        }
    }

    public function testPlaceBoxesTakesTheActiveAlertsListFromItsCaller(): void
    {
        // sugar-toast-031, structural pin (the $envCtx house idiom): the
        // render path computes activeAlerts() ONCE per pass and threads the
        // list in — placeBoxes() takes it as a REQUIRED parameter, so a
        // second array_filter inside the pass is structurally impossible.
        $params = (new \ReflectionMethod(Toast::class, 'placeBoxes'))->getParameters();
        $this->assertCount(4, $params, 'placeBoxes(viewportWidth, budget, envCtx, active)');
        $this->assertSame('active', $params[3]->getName());
        $this->assertFalse($params[3]->isOptional(), 'the active list is a required thread-through, not an optional recompute');
    }

    /**
     * @return list<string> stripped, padded box-top scan rows of one alert
     */
    private function rows(Position $position): array
    {
        return $this->clean(
            Toast::new(50)->withPosition($position)->alert(ToastType::Info, 'm')->view(self::bg(24), 80, 24)
        );
    }

    /**
     * @return list<string>
     */
    private function clean(string $view): array
    {
        $rows = \explode("\n", $view);
        if ($rows !== [] && \end($rows) === '') {
            unset($rows[\count($rows) - 1]);
            $rows = \array_values($rows);
        }

        return \array_map(static fn (string $row): string => \rtrim(Ansi::strip($row), ' '), $rows);
    }

    private static function bg(int $rows): string
    {
        return \str_repeat(self::BG24, $rows);
    }
}

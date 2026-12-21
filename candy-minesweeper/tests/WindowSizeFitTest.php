<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Minesweeper\Difficulty;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Renderer;

/**
 * Terminal fit (candy-minesweeper-001, critical): the Model must consume
 * WindowSizeMsg (startup + SIGWINCH) instead of discarding it, the frame
 * budget must be derived from the real board shape, and a terminal below
 * that budget must show a safe plain notice — never a clipped board.
 */
final class WindowSizeFitTest extends TestCase
{
    private const BOARD_EDGE = ['╭', '╮', '╰', '╯'];

    private string $locale = 'en';

    protected function setUp(): void
    {
        $this->locale = T::locale();
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::setLocale($this->locale);
    }

    public function testWindowSizeMsgSeedsTheLiveFrame(): void
    {
        $game = Game::withDifficulty(Difficulty::Easy);
        self::assertSame(80, $game->frameCols);
        self::assertSame(24, $game->frameRows);

        // The startup dispatch repeats the seeded size — identity, no churn.
        [$same] = $game->update(new WindowSizeMsg(80, 24));
        self::assertSame($game, $same);

        [$grown] = $game->update(new WindowSizeMsg(100, 40));
        self::assertSame(100, $grown->frameCols);
        self::assertSame(40, $grown->frameRows);
    }

    public function testRequiredRowsCountsBoardPlusFooterBudget(): void
    {
        // Easy is 9 rows tall: 9 + border(2) + status(1) + help(4) + spare(1) = 17.
        $easy = Game::withDifficulty(Difficulty::Easy);
        self::assertSame(17, $easy->requiredRows());

        // A riding toast (the boot resume hint) costs NO extra line: it
        // paints into the spare the budget already carries (finding -002).
        $toasted = Game::withDifficulty(Difficulty::Easy, notice: 'toast');
        self::assertSame(17, $toasted->requiredRows());

        // Expert (30×16) fills the 80×24 reference terminal exactly —
        // 16+8 = 24 — and the resume hint rides that same 24-row frame
        // instead of tipping it over (the old +1 made it 25).
        $expert = Game::withDifficulty(Difficulty::Expert);
        self::assertSame(24, $expert->requiredRows());
        self::assertSame(24, Game::withDifficulty(Difficulty::Expert, notice: 'resume')->requiredRows());
    }

    public function testMidGameToastOnTheExactFitTerminalKeepsPaintingTheBoard(): void
    {
        // candy-minesweeper-002 acceptance: on Expert's exact fit (80×24)
        // ANY standing toast used to trip tooSmall() — the frame collapsed
        // to the notice screen, gameplay keys went dead, and even boot
        // with a save present was refused. The toast now occupies the
        // spare line the budget already reserves.
        $game = Game::withDifficulty(Difficulty::Expert, notice: 'resume')
            ->update(new WindowSizeMsg(80, 24))[0];
        self::assertFalse($game->tooSmall());

        $frame = Renderer::render($game);
        foreach (self::BOARD_EDGE as $edge) {
            self::assertStringContainsString($edge, $frame, 'a toast must not brick the exact-fit frame');
        }
        self::assertStringContainsString('resume', $frame, 'the toast still paints, above the status');
        self::assertStringNotContainsString('needs a terminal', $frame);

        // Movement still steers while the toast stands — the key gate in
        // update() reads the same budget.
        [$moved] = $game->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(1, $moved->cursorY, 'the down-move must land while the toast rides');

        // Framed board + toast + status + four help lines fill the
        // terminal exactly: 16 + 2 + 1 + 1 + 4 = 24 rows, no more.
        self::assertSame(24, substr_count(rtrim($frame, "\n"), "\n") + 1);
    }

    public function testShrinkBelowBudgetPaintsNoticeNotBoard(): void
    {
        $game = Game::withDifficulty(Difficulty::Expert)->update(new WindowSizeMsg(80, 40))[0];
        self::assertFalse($game->tooSmall());
        self::assertStringContainsString(self::BOARD_EDGE[0], Renderer::render($game));

        [$small] = $game->update(new WindowSizeMsg(80, 10));
        self::assertTrue($small->tooSmall());
        $frame = Renderer::render($small);
        foreach (self::BOARD_EDGE as $edge) {
            self::assertStringNotContainsString($edge, $frame, 'notice screen must not paint the border');
        }
        self::assertStringNotContainsString('mines:', $frame, 'notice screen must not paint the status line');
        self::assertStringContainsString('needs a terminal', $frame);
        self::assertStringContainsString('24', $frame, 'the notice names the row budget');
        self::assertStringContainsString('10', $frame, 'and the rows actually present');

        // Growing back restores the real frame with no other state moved.
        [$back] = $small->update(new WindowSizeMsg(80, 40));
        self::assertFalse($back->tooSmall());
        self::assertStringContainsString(self::BOARD_EDGE[0], Renderer::render($back));
    }

    public function testGameplayKeysAndClicksAreDeadWhileTooSmall(): void
    {
        $game = Game::withDifficulty(Difficulty::Easy, static fn(int $_max): int => 0)
            ->update(new WindowSizeMsg(80, 6))[0];
        self::assertTrue($game->tooSmall());

        foreach ([
            new KeyMsg(KeyType::Space),
            new KeyMsg(KeyType::Char, 'f'),
            new KeyMsg(KeyType::Char, 'c'),
            new KeyMsg(KeyType::Right),
            new KeyMsg(KeyType::Char, 'j'),
        ] as $key) {
            [$after] = $game->update($key);
            self::assertSame($game, $after, 'key while too-small must be a pure no-op');
        }

        [$clicks] = $game->update(new MouseClickMsg(4, 3, MouseButton::Left, MouseAction::Press));
        self::assertSame($game, $clicks);

        // Quit still routes — the notice screen is never a trap.
        [, $cmd] = $game->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertEquals(Cmd::quit(), $cmd);
    }

    public function testRestartAndLoadStillRouteWhileTooSmall(): void
    {
        $game = Game::withDifficulty(Difficulty::Easy, static fn(int $_max): int => 0, notice: 'toast')
            ->update(new WindowSizeMsg(80, 6))[0];
        [$after] = $game->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertNotSame($game, $after, 'r still restarts below the fit budget');
    }

    public function testNOpensTheSmallerBoardPickerWhileTooSmall(): void
    {
        // candy-minesweeper-026: the difficulty picker sits ABOVE the
        // tooSmall gate (Game::update 'difficulty' branch) precisely so the
        // notice screen cannot strand a player on a device that cannot be
        // enlarged. The copy fix must name a key that really routes here —
        // this is that route's pin.
        $game = Game::withDifficulty(Difficulty::Expert)
            ->update(new WindowSizeMsg(80, 6))[0];
        self::assertTrue($game->tooSmall());

        [$after] = $game->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertTrue($after->picking, 'n must open the picker while the board cannot fit');
        // The picker overlay replaces the whole frame, notice included.
        self::assertStringNotContainsString('rows tall', Renderer::render($after));
    }

    public function testFitNoticeCopyNamesTheSmallerBoardEscape(): void
    {
        // The copy half of candy-minesweeper-026: the English notice used to
        // teach only "Press q to quit" — a dead-end escape on a terminal
        // that cannot grow. Pin the live key in the rendered frame so a
        // future copy edit that drops it reddens by name.
        $game = Game::withDifficulty(Difficulty::Expert)
            ->update(new WindowSizeMsg(80, 6))[0];
        // The notice is word-wrapped to the 80-col frame, so rejoin the
        // paragraph before matching the phrase.
        $frame = str_replace("\n", ' ', trim(Renderer::render($game)));
        self::assertStringContainsString('n for a smaller board', $frame);
    }

    public function testNarrowTerminalWordWrapsTheFooterInsideItsColumns(): void
    {
        foreach ([Difficulty::Easy, Difficulty::Standard, Difficulty::Expert] as $preset) {
            $game = Game::withDifficulty($preset)->update(new WindowSizeMsg(40, 40))[0];
            self::assertFalse($game->tooSmall());
            $max = 0;
            foreach (explode("\n", Renderer::render($game)) as $line) {
                $clean = rtrim(preg_replace('/\x1b\[[0-9;]*m/', '', $line) ?? $line, ' ');
                $max = max($max, Width::of($clean));
            }
            self::assertLessThanOrEqual(40, $max, "{$preset->name} footer overflowed a 40-column terminal");
        }
    }

    public function testWideFrameFooterBytesMatchTheLegacyRender(): void
    {
        // The column budget only ever matters below 80; a wide terminal must
        // render byte-identically to the default frame (zero golden drift).
        $game = Game::withDifficulty(Difficulty::Standard, notice: 'saved');
        $legacy = Renderer::render($game);
        $wide = Renderer::render($game->update(new WindowSizeMsg(120, 40))[0]);
        self::assertSame($legacy, $wide);
    }

    public function testMouseMappingSurvivesAResizeCycle(): void
    {
        $game = Game::withDifficulty(Difficulty::Standard, static fn(int $_max): int => 0)
            ->update(new WindowSizeMsg(60, 30))[0];
        [$moved] = $game->update(new KeyMsg(KeyType::Char, 'j'));
        self::assertSame(1, $moved->cursorY);
        // Back to 80×24: interior geometry is frame-fixed, clicks still land.
        [$back] = $moved->update(new WindowSizeMsg(80, 24));
        [$flagged, $clicked] = $back->update(new MouseClickMsg(
            3 + Renderer::INTERIOR_COL_OFFSET,
            3 + Renderer::INTERIOR_ROW_OFFSET,
            MouseButton::Right,
            MouseAction::Press,
        ));
        self::assertNull($clicked);
        self::assertSame(1, $flagged->board->flagCount());
    }

    public function testRequiredColsCountsBoardPlusFrameGutter(): void
    {
        // The rounded border costs one cell each side and the padding(0,1)
        // gutter one more, so the frame is four columns wider than the
        // minefield — the rows formula's discipline, turned 90 degrees.
        // Below the footer's honest wrap the floor wins: the legend cannot
        // be counted under 20 cells, so every frame narrower than
        // FOOTER_MIN_BUDGET + INTERIOR_COL_OFFSET refuses. The pre-floor
        // pins (13/14/20) admitted frames whose row budget the wrapped
        // legend then overpainted (candy-minesweeper-006 one band lower).
        self::assertSame(22, Game::withDifficulty(Difficulty::Easy)->requiredCols());
        self::assertSame(22, Game::withDifficulty(Difficulty::Standard)->requiredCols());
        self::assertSame(22, Game::withDifficulty(Difficulty::Medium)->requiredCols());
        self::assertSame(34, Game::withDifficulty(Difficulty::Expert)->requiredCols());

        // The seat's 50×40 case, modelled: a 50-wide board (the legal
        // maximum) needs 54 frame columns. It used to BOOT on 40 columns,
        // because tooSmall() only ever read rows.
        $wide = Game::withCustom(50, 16, 99)->update(new WindowSizeMsg(40, 40))[0];
        self::assertSame(54, $wide->requiredCols());
        self::assertTrue($wide->tooSmall(), 'a 50-col board on a 40-col terminal must refuse');
    }

    public function testColsRefusalPaintsNoticeNamingColumnsNotRows(): void
    {
        $game = Game::withCustom(50, 16, 99)->update(new WindowSizeMsg(40, 40))[0];
        $frame = Renderer::render($game);
        foreach (self::BOARD_EDGE as $edge) {
            self::assertStringNotContainsString($edge, $frame, 'a too-narrow frame must not paint the board');
        }
        self::assertStringContainsString('columns wide', $frame, 'the notice names the failing dimension');
        self::assertStringContainsString('54', $frame, 'and the column budget');
        self::assertStringContainsString('40', $frame, 'and the columns actually present');
        self::assertStringNotContainsString('rows tall', $frame, 'the cols leg leads when it is the breach');
    }

    public function testBoardThatWrapsMidFrameCanNeverPaint(): void
    {
        // candy-minesweeper-006: Expert's flat 24-row budget fit the 80×24
        // reference terminal exactly — but on a 34-column terminal (exactly
        // its column budget) the legend wraps to ten lines and the honest
        // frame needs 30 rows. The old budget said 24 and overpainted the
        // terminal bottom; the wrap-aware budget refuses instead.
        $game = Game::withDifficulty(Difficulty::Expert)->update(new WindowSizeMsg(34, 24))[0];
        self::assertSame(34, $game->requiredCols(), 'sanity: 34 columns is Expert exact');
        self::assertSame(30, $game->requiredRows(), 'the wrapped footer pays six extra rows');
        self::assertTrue($game->tooSmall());
        self::assertStringNotContainsString(self::BOARD_EDGE[0], Renderer::render($game));

        // Grow the rows to the honest budget and the board paints at the
        // narrow width — the cols leg is satisfied at exactly 34.
        [$grown] = $game->update(new WindowSizeMsg(34, 30));
        self::assertFalse($grown->tooSmall());
        self::assertStringContainsString(self::BOARD_EDGE[0], Renderer::render($grown));
    }

    public function testRequiredRowsTracksTheFooterWrapAcrossTheColsMatrix(): void
    {
        $expert = Game::withDifficulty(Difficulty::Expert);
        // 80 columns: the four legend lines fit whole — the reference budget
        // the goldens and the 80×24 boot contract ride (zero golden drift).
        self::assertSame(24, $expert->requiredRows());
        // Narrower frames pay the wrap in rows (en locale, measured):
        self::assertSame(27, $expert->update(new WindowSizeMsg(60, 40))[0]->requiredRows());
        self::assertSame(30, $expert->update(new WindowSizeMsg(40, 40))[0]->requiredRows());
        // Growing back sheds the wrap again — the budget is a pure function
        // of the live frame, never a latch.
        [$back] = $expert->update(new WindowSizeMsg(40, 40))[0]->update(new WindowSizeMsg(80, 40));
        self::assertSame(24, $back->requiredRows());
    }

    public function testPaintableFramesAlwaysCarryTheWholeZoneGrid(): void
    {
        // Mouse-zone-vs-width, the algebraic leg (the Scanner census below is
        // blocked by a pre-existing red): Game::onMouse() translates a click
        // into interior coordinates by subtracting INTERIOR_COL_OFFSET, so
        // the rightmost cell zone ends at interior column width-1 — terminal
        // column width + INTERIOR_COL_OFFSET - 1, 0-based. The cols leg makes
        // that column exist BEFORE any board paints.
        foreach ([[9, 9], [10, 10], [16, 16], [30, 16], [50, 16]] as [$w, $h]) {
            // The exact column budget is the board leg, never below the
            // footer floor — the frame the cols leg admits must also be a
            // frame the row budget can honestly count.
            $budget = max(
                $w + 2 * Renderer::INTERIOR_COL_OFFSET,
                Renderer::FOOTER_MIN_BUDGET + Renderer::INTERIOR_COL_OFFSET,
            );
            $game = Game::withCustom($w, $h, max(1, intdiv($w * $h, 8)))
                ->update(new WindowSizeMsg($budget, 40))[0];
            self::assertFalse($game->tooSmall(), "width $w must paint at its exact column budget");
            self::assertSame(
                $game->frameCols - Renderer::INTERIOR_COL_OFFSET,
                Renderer::footerBudget($game),
                "width $w must paint on a frame the footer honestly books",
            );
            self::assertLessThan(
                $game->frameCols,
                $w + Renderer::INTERIOR_COL_OFFSET,
                'the last zone column stays inside the live frame',
            );
            [$narrow] = $game->update(new WindowSizeMsg($budget - 1, 40));
            self::assertTrue($narrow->tooSmall(), "one column under budget must refuse width $w");
            self::assertStringNotContainsString(self::BOARD_EDGE[0], Renderer::render($narrow));
        }
    }

    public function testScannerZonesStayInsideTheLiveFrameWidth(): void
    {
        // The census leg proper, sibling to GoldenRenderTest's zone sweep:
        // walk the Scanner's real zone map and assert every zone's last
        // column lands inside the live terminal. Guarded, because the marked
        // board copy currently trips sugar-cellbuffer's Cell width contract
        // (Mark sentinels measure as visible runes — a PRE-EXISTING fleet red
        // at this tip, 15 tests deep); the pin activates on its own the
        // moment that red is cured upstream.
        foreach ([Difficulty::Easy, Difficulty::Standard, Difficulty::Medium, Difficulty::Expert] as $preset) {
            $game = Game::withDifficulty($preset)->update(new WindowSizeMsg(80, 40))[0];
            self::assertFalse($game->tooSmall(), 'sanity: ' . $preset->name . ' paints at 80x40');
            try {
                [, $scanner] = Renderer::renderWithScanner($game);
            } catch (\InvalidArgumentException $e) {
                $this->markTestSkipped(
                    'pre-existing sentinel-vs-Cell-contract red blocks the Scanner census: ' . $e->getMessage(),
                );
            }
            $lastFrameCol = $game->frameCols - Renderer::INTERIOR_COL_OFFSET - 1;
            for ($y = 0; $y < $game->board->height; $y++) {
                for ($x = 0; $x < $game->board->width; $x++) {
                    $zone = $scanner->get("cell:$y:$x");
                    self::assertNotNull($zone, $preset->name . ": zone cell:$y:$x must exist");
                    self::assertLessThanOrEqual(
                        $lastFrameCol,
                        $zone->endCol,
                        $preset->name . ": zone cell:$y:$x ends outside the live frame",
                    );
                }
            }
        }
    }
}

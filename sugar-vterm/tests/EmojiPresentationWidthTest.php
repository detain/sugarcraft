<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Vterm\Screen\Screen;
use SugarCraft\Vterm\Terminal as RendererTerminal;
use SugarCraft\Vterm\Terminal\Terminal as EmulatorTerminal;

/**
 * VS16 / VS15 presentation selectors on BOTH engines.
 *
 * sugar-core's Width::string() scores an Extended_Pictographic base followed
 * by U+FE0F as 2 cells and by U+FE0E as 1 (mirrors charmbracelet/x/ansi
 * StringWidth). The grid must lay the cluster out at that width, or every
 * pane that measured with Width paints its right border a cell off. The
 * rune stream delivers the base before its selector, so each engine widens
 * the already-printed cell when VS16 arrives.
 *
 * Each case runs on the emulator (Handler\ScreenHandler) and the renderer
 * (Parser\CsiHandlerImpl, what candy-vcr replays through) and asserts the
 * same grid and cursor on both.
 */
final class EmojiPresentationWidthTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function engines(): array
    {
        return ['emulator' => ['emulator'], 'renderer' => ['renderer']];
    }

    /**
     * Feed `$bytes` into a fresh `$cols`x`$rows` engine and return the grid
     * encoded per cell (continuation halves as '·', marks appended to their
     * base) plus the cursor as [row, col].
     *
     * @return array{0: list<list<string>>, 1: array{0: int, 1: int}}
     */
    private static function feedEngine(string $engine, string $bytes, int $cols = 6, int $rows = 2): array
    {
        if ($engine === 'emulator') {
            $term = EmulatorTerminal::new($cols, $rows);
            $term->feed($bytes);
            $screen = $term->screen();
            $cursor = [$term->cursor()->row, $term->cursor()->col];
        } else {
            $term = RendererTerminal::new($cols, $rows);
            $term->feed($bytes);
            $screen = Screen::fromBuffer($term->snapshot()->grid);
            $cursor = [$term->cursor()->row, $term->cursor()->col];
        }
        $grid = [];
        for ($r = 0; $r < $rows; $r++) {
            $line = [];
            for ($c = 0; $c < $cols; $c++) {
                $cell = $screen->cell($r, $c);
                $line[] = $cell->continuation ? '·' : $cell->grapheme . $cell->combining;
            }
            $grid[] = $line;
        }
        return [$grid, $cursor];
    }

    #[DataProvider('engines')]
    public function testWarningSignWithVs16TakesTwoCells(string $engine): void
    {
        [$grid, $cursor] = self::feedEngine($engine, "\u{26A0}\u{FE0F}X");

        self::assertSame(["\u{26A0}\u{FE0F}", '·', 'X', ' ', ' ', ' '], $grid[0]);
        self::assertSame([0, 3], $cursor);
        self::assertSame(2, Width::string("\u{26A0}\u{FE0F}"), 'grid agrees with sugar-core Width');
    }

    #[DataProvider('engines')]
    public function testCursorSitsAfterTheWidenedClusterBeforeTheNextGlyph(string $engine): void
    {
        [$grid, $cursor] = self::feedEngine($engine, "a\u{2714}\u{FE0F}");

        self::assertSame(['a', "\u{2714}\u{FE0F}", '·', ' ', ' ', ' '], $grid[0]);
        self::assertSame([0, 3], $cursor);
    }

    #[DataProvider('engines')]
    public function testWarningSignWithVs15StaysOneCell(string $engine): void
    {
        [$grid, $cursor] = self::feedEngine($engine, "\u{26A0}\u{FE0E}X");

        self::assertSame(["\u{26A0}\u{FE0E}", 'X', ' ', ' ', ' ', ' '], $grid[0]);
        self::assertSame([0, 2], $cursor);
    }

    #[DataProvider('engines')]
    public function testKeycapStaysOneCellBecauseItsBaseIsNotPictographic(string $engine): void
    {
        [$grid, $cursor] = self::feedEngine($engine, "1\u{FE0F}\u{20E3}X");

        self::assertSame(["1\u{FE0F}\u{20E3}", 'X', ' ', ' ', ' ', ' '], $grid[0]);
        self::assertSame([0, 2], $cursor);
    }

    #[DataProvider('engines')]
    public function testHeartWithVs16EndingExactlyAtTheMarginArmsThePhantomCell(string $engine): void
    {
        [$grid, $cursor] = self::feedEngine($engine, "abcd\u{2764}\u{FE0F}");

        self::assertSame(['a', 'b', 'c', 'd', "\u{2764}\u{FE0F}", '·'], $grid[0]);
        self::assertSame([0, 5], $cursor, 'parked on the last column, not past it');

        [$grid] = self::feedEngine($engine, "abcd\u{2764}\u{FE0F}X");
        self::assertSame(['X', ' ', ' ', ' ', ' ', ' '], $grid[1], 'the next glyph takes the deferred wrap');
    }

    #[DataProvider('engines')]
    public function testHeartWithVs16OnTheLastColumnWrapsLikeAnyWideGlyph(string $engine): void
    {
        [$grid, $cursor] = self::feedEngine($engine, "abcde\u{2764}\u{FE0F}X");

        self::assertSame(['a', 'b', 'c', 'd', 'e', ' '], $grid[0], 'the narrow placement is blanked');
        self::assertSame(["\u{2764}\u{FE0F}", '·', 'X', ' ', ' ', ' '], $grid[1]);
        self::assertSame([1, 3], $cursor);
    }

    #[DataProvider('engines')]
    public function testHeartWithVs16OnTheLastColumnStaysNarrowWithAutowrapOff(string $engine): void
    {
        [$grid, $cursor] = self::feedEngine($engine, "\x1b[?7labcde\u{2764}\u{FE0F}");

        self::assertSame(['a', 'b', 'c', 'd', 'e', "\u{2764}\u{FE0F}"], $grid[0]);
        self::assertSame(['', '', '', '', '', ''], array_map('trim', $grid[1]));
        self::assertSame([0, 5], $cursor);
    }

    #[DataProvider('engines')]
    public function testWideningOverAnOldWidePairBlanksItsOrphanedTail(string $engine): void
    {
        // 漢 at columns 1-2; ⚠ printed at column 0 then widened claims column
        // 1, so the old pair's tail at column 2 must not survive as a ghost.
        [$grid, $cursor] = self::feedEngine($engine, "_漢\x1b[1;1H\u{26A0}\u{FE0F}");

        self::assertSame(["\u{26A0}\u{FE0F}", '·', ' ', ' ', ' ', ' '], $grid[0]);
        self::assertSame([0, 2], $cursor);
    }

    #[DataProvider('engines')]
    public function testAlreadyWideEmojiIsNotWidenedAgain(string $engine): void
    {
        // U+1F600 is wide by default; a VS16 after it lands on the
        // continuation column and the grid geometry stays one pair.
        [$grid, $cursor] = self::feedEngine($engine, "\u{1F600}\u{FE0F}X");

        self::assertSame('·', $grid[0][1]);
        self::assertSame('X', $grid[0][2]);
        self::assertSame([0, 3], $cursor);
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Markdown\Render\SectionStream;
use SugarCraft\Markdown\Render\WrappedTable;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;
use SugarCraft\Style\Style;

/**
 * `withTableColumnWrap()` fits a table into the wrap width by folding each
 * cell inside its own column, so no text is lost and no row is wider than
 * the pane.
 */
final class TableColumnWrapTest extends TestCase
{
    private const TABLE = "| Option | When to use it | Cost |\n|---|---|---:|\n"
        . "| `inline` | Small helpers that only one caller needs, and that nobody will want to test on their own | 1 |\n"
        . "| **service** | Shared **behavior such as greeting, 日本語の挨拶, or cafe\u{301}s** with [a link that is long enough](http://example.com/a/b) combining marks | 12 |\n"
        . "| queue | Slow work | 340 |\n";

    private static function renderer(?int $width, string $theme = 'plain'): Renderer
    {
        return (new Renderer(Theme::byName($theme), $width))->withTableColumnWrap();
    }

    /** @return iterable<string, array{int}> */
    public static function widths(): iterable
    {
        foreach ([24, 40, 52, 92, 120] as $width) {
            yield "$width columns" => [$width];
        }
    }

    #[DataProvider('widths')]
    public function testEveryRowFitsAndKeepsItsColumnRules(int $width): void
    {
        foreach (['plain', 'ansi', 'dracula'] as $theme) {
            $rows = explode("\n", self::renderer($width, $theme)->render(self::TABLE));
            $rules = null;
            foreach ($rows as $row) {
                $this->assertSame($width, Width::string($row), "$theme: every row is exactly the pane width");
                $text = Ansi::strip($row);
                if (!str_starts_with($text, '│')) {
                    continue;
                }
                $at = [];
                foreach (explode('│', str_replace('┼', '│', $text)) as $part) {
                    $at[] = ($at === [] ? 0 : end($at) + 1) + Width::string($part);
                }
                $rules ??= $at;
                $this->assertSame($rules, $at, "$theme: the rules stay in their columns");
            }
        }
    }

    #[DataProvider('widths')]
    public function testNoCellTextIsLost(int $width): void
    {
        $columns = [];
        foreach (explode("\n", Ansi::strip(self::renderer($width, 'ansi')->render(self::TABLE))) as $row) {
            if (str_starts_with($row, '│') && !str_contains($row, '┼')) {
                foreach (\array_slice(explode('│', $row), 1, 3) as $i => $cell) {
                    $columns[$i] = ($columns[$i] ?? '') . $cell;
                }
            }
        }
        $squash = static fn (string $text): string => (string) preg_replace('/\s+/u', '', $text);

        $this->assertSame('Optioninlineservicequeue', $squash($columns[0]));
        $this->assertSame(
            $squash("When to use it Small helpers that only one caller needs, and that nobody will want to test on their own "
                . "Shared behavior such as greeting, 日本語の挨拶, or cafe\u{301}s with a link that is long enough (http://example.com/a/b) combining marks Slow work"),
            $squash($columns[1]),
        );
        $this->assertSame('Cost112340', $squash($columns[2]));
    }

    public function testBytesAtFortyColumns(): void
    {
        $this->assertSame(
            "╭──────────────────────────────────────╮\n"
            . "│ Option  │ When to use it      │ Cost │\n"
            . "│─────────┼─────────────────────┼──────│\n"
            . "│ inline  │ Small helpers that  │    1 │\n"
            . "│         │ only one caller     │      │\n"
            . "│         │ needs, and that     │      │\n"
            . "│         │ nobody will want to │      │\n"
            . "│         │ test on their own   │      │\n"
            . "│ service │ Shared behavior     │   12 │\n"
            . "│         │ such as greeting,   │      │\n"
            . "│         │ 日本語の挨拶, or    │      │\n"
            . "│         │ cafe\u{301}s with \x1b]8;;http://example.com/a/b\x1b\\a link\x1b]8;;\x1b\\   │      │\n"
            . "│         │ \x1b]8;;http://example.com/a/b\x1b\\that is long enough\x1b]8;;\x1b\\ │      │\n"
            . "│         │ (http://example.com │      │\n"
            . "│         │ /a/b) combining     │      │\n"
            . "│         │ marks               │      │\n"
            . "│ queue   │ Slow work           │  340 │\n"
            . "╰──────────────────────────────────────╯",
            self::renderer(40)->render(self::TABLE),
        );
    }

    /** Styling and a link that cross a cut are closed before the rule and opened again after it. */
    public function testAStyledRunAcrossACutStopsAtTheRule(): void
    {
        $this->assertSame(
            "╭────────────────╮\n"
            . "│ k │ v          │\n"
            . "│───┼────────────│\n"
            . "│ a │ \x1b[1m日本 cafe\u{301}\x1b[0m  │\n"
            . "│   │ \x1b[1mx\x1b[0m          │\n"
            . "╰────────────────╯",
            self::renderer(18, 'ansi')->render("| k | v |\n|---|---|\n| a | **日本 cafe\u{301} x** |\n"),
        );

        $rows = explode("\n", self::renderer(20, 'ansi')->render("| k | v |\n|---|---|\n| a | [one two three four](http://e.x) |\n"));
        foreach ($rows as $row) {
            $this->assertSame(0, substr_count($row, "\x1b]8;") % 2, 'every row closes the link it opens');
        }
        $this->assertSame(2, substr_count(implode('', $rows), "\x1b]8;;http://e.x\x1b\\"), 'one link over two rows');
    }

    /** The theme's cell style colors every line of a cell, and its box parts take no room. */
    public function testTheCellStyleStaysOnEveryLineOfAStyledRun(): void
    {
        $cell = Style::new()->foreground(Color::ansi(1));
        foreach ([$cell, $cell->padding(1, 2)] as $style) {
            $theme = new Theme(...['tableCell' => $style] + get_object_vars(Theme::ansi()));

            $this->assertSame(
                "╭────────────────╮\n"
                . "│ k │ v          │\n"
                . "│───┼────────────│\n"
                . "│ \x1b[31ma\x1b[0m │ \x1b[31m\x1b[1mbold words\x1b[0m\x1b[0m │\n"
                . "│   │ \x1b[31m\x1b[1mthat wrap\x1b[0m\x1b[0m  │\n"
                . "╰────────────────╯",
                (new Renderer($theme, 18))->withTableColumnWrap()->render("| k | v |\n|---|---|\n| a | **bold words that wrap** |\n"),
            );
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function styledCellWidths(): iterable
    {
        $red = "\x1b[31m";
        yield 'wrapped' => [22, "│ {$red}k\x1b[0m │ {$red}a \x1b[1mbold\x1b[0m{$red} then\x1b[0m    │\n"
            . "│   │ {$red}plain words\x1b[0m    │\n"];
        yield 'on one line' => [40, "│ {$red}k\x1b[0m │ {$red}a \x1b[1mbold\x1b[0m{$red} then plain words\x1b[0m │\n"];
    }

    /** The bold run ends in a reset, which ends the color around it too. */
    #[DataProvider('styledCellWidths')]
    public function testTheCellStyleGoesOnBehindAStyledRun(int $width, string $row): void
    {
        $theme = new Theme(...['tableCell' => Style::new()->foreground(Color::ansi(1))] + get_object_vars(Theme::ansi()));
        $markdown = "| h | i |\n|---|---|\n| k | a **bold** then plain words |\n";

        $this->assertStringContainsString($row, (new Renderer($theme, $width))->withTableColumnWrap()->render($markdown));
        if ($width === 40) {
            $this->assertStringContainsString($row, (new Renderer($theme, $width))->render($markdown), 'without the option too');
        }
    }

    public function testAWideCharacterThatDoesNotFitMovesDownWhole(): void
    {
        // Two columns of three cells: each holds one wide character per line.
        $this->assertSame(
            "╭───────────╮\n"
            . "│ 日  │ e\u{301}e\u{301}e\u{301} │\n"
            . "│ 本  │ e\u{301}   │\n"
            . "│─────┼─────│\n"
            . "│ 語  │ x   │\n"
            . "╰───────────╯",
            self::renderer(13)->render("| 日本 | e\u{301}e\u{301}e\u{301}e\u{301} |\n|---|---|\n| 語 | x |\n"),
        );
    }

    public function testATableInsideAQuoteOrAListFitsToo(): void
    {
        $quote = (string) preg_replace('/^/m', '> ', rtrim(self::TABLE));
        $list = "1. item\n\n" . preg_replace('/^/m', '   ', rtrim(self::TABLE));
        foreach ([$quote, $list] as $markdown) {
            foreach (explode("\n", self::renderer(50)->render($markdown)) as $row) {
                $this->assertLessThanOrEqual(50, Width::string($row), $row);
            }
        }
    }

    public function testATableThatFitsIsUntouched(): void
    {
        $markdown = "| a | b |\n|---|--:|\n| one | 2 |\n| t | 33 |\n";

        $this->assertSame((new Renderer(Theme::ansi(), 60))->render($markdown), self::renderer(60, 'ansi')->render($markdown));
    }

    public function testWithoutAWrapWidthTheOptionDoesNothing(): void
    {
        $this->assertSame((new Renderer(Theme::plain()))->render(self::TABLE), self::renderer(null)->render(self::TABLE));
    }

    public function testTheOptionIsOffByDefaultAndWinsOverTheClippingBudget(): void
    {
        $this->assertFalse((new Renderer())->tableColumnWrap);
        $this->assertFalse(self::renderer(40)->withTableColumnWrap(false)->tableColumnWrap);
        $this->assertSame(
            self::renderer(40)->render(self::TABLE),
            self::renderer(40)->withTableWrap()->withTableColumnBudget()->render(self::TABLE),
        );
    }

    /**
     * A streaming table is rendered again as each piece arrives. Once a column
     * has reached its share, a longer cell must only add lines below: the
     * rows already on screen stay where they are.
     */
    public function testFinishedRowsStayPutWhileALaterRowGrows(): void
    {
        $head = "| Option | When to use it | Cost |\n|---|---|---:|\n"
            . "| inline | Small helpers that only one caller needs, and nothing else | 100 |\n";
        $renderer = self::renderer(52, 'ansi');
        $finished = \array_slice(explode("\n", $renderer->render($head)), 0, -1);

        $row = '| svc | Shared **behavior** such as a greeting that several commands need and a queue does not';
        for ($cut = 3; $cut <= \strlen($row); $cut++) {
            $rows = explode("\n", $renderer->render($head . substr($row, 0, $cut)));
            $this->assertSame($finished, \array_slice($rows, 0, \count($finished)), 'after ' . substr($row, 0, $cut));
        }
    }

    /**
     * The work half of the above, through the stream a reply arrives by: each
     * chunk costs the cell and the row it changed, however long the table is.
     */
    public function testAGrowingTableRedrawsOnlyTheRowThatChanged(): void
    {
        $long = str_repeat('Shared **behavior** with `code`, 日本語 and [a link](http://e.x), ', 20);
        $work = [];
        foreach ([5, 40] as $count) {
            $renderer = self::renderer(52, 'dracula');
            $stream = new SectionStream($renderer);
            // What finish() would answer now, as a frame of a growing reply asks it.
            $frame = static fn (): string => implode('', (clone $stream)->finish());

            $table = "| Option | When to use it | Cost |\n|---|---|---:|\n";
            for ($i = 0; $i < $count; $i++) {
                $table .= "| **row $i** | $i $long | `$i` |\n";
            }
            $stream->push($table);
            $frame();
            $tables = (new \ReflectionProperty(Renderer::class, 'wrappedTable'))->getValue($renderer);
            $this->assertInstanceOf(WrappedTable::class, $tables, 'the renderer of the stream keeps the table parts');
            $this->assertSame($count + 1, $tables->rowsDrawn(), 'every row once, and the header');

            $before = [$tables->rowsDrawn(), $tables->computed()];
            $frame();
            $this->assertSame($before, [$tables->rowsDrawn(), $tables->computed()], 'nothing changed, nothing drawn');

            foreach (['| **new** | gro', 'wing', ' `cell` |'] as $chunk) {
                [$rows, $computed] = [$tables->rowsDrawn(), $tables->computed()];
                $table .= $chunk;
                $stream->push($chunk);
                $this->assertSame($renderer->render($table), rtrim($frame(), "\n"));
                $this->assertSame(1, $tables->rowsDrawn() - $rows, "one row of $count after '$chunk'");
                $work[$count][] = $tables->computed() - $computed;
            }
        }

        $this->assertSame($work[5], $work[40], 'the finished rows cost nothing');
        // The row, and of its cells only the changed ones: measured, then wrapped.
        $this->assertLessThanOrEqual(8, max($work[40]));
    }

    /**
     * Whenever one cell per column (more where a wide character needs it)
     * fits, the grid is drawn, as wide as the pane if the text would fill it;
     * and a table is never wider than the pane.
     */
    public function testTheGridIsDrawnWheneverItFitsAndNothingIsEverWiderThanThePane(): void
    {
        // Text, and the narrowest column it can be wrapped into.
        $kinds = [['plain words here', 1], ['日本 語', 2], ['✓', 1], ['é', 1], ["e\u{301}t\u{e9}", 1], ['x', 1], ['**日** b', 2], ['👍🏽 ok', 2]];
        for ($columns = 1; $columns <= 14; $columns++) {
            foreach ([0, 5] as $shift) {
                $cells = $floors = $naturals = [];
                for ($i = 0; $i < $columns; $i++) {
                    [$cells[], $floors[]] = $kinds[($i * 3 + $shift) % \count($kinds)];
                    $naturals[] = Width::string(str_replace('**', '', end($cells)));
                }
                $row = '| ' . implode(' | ', $cells) . " |\n";
                $markdown = $row . str_repeat('|---', $columns) . "|\n" . $row;
                $frame = 3 * $columns + 1;
                $least = $frame + array_sum($floors);
                $most = $frame + array_sum($naturals);
                foreach ([...range(max(1, $least - 3), $least + 15), $most - 1, $most, $most + 1] as $width) {
                    $lines = explode("\n", self::renderer($width)->render($markdown));
                    $widths = array_unique(array_map(Width::string(...), $lines));
                    if ($width < $least) {
                        $this->assertStringNotContainsString('│', implode('', $lines));
                        $this->assertLessThanOrEqual(max(2, $width), max($widths), "$columns columns at $width: $row");

                        continue;
                    }
                    $this->assertSame([min($most, $width)], $widths, "$columns columns at $width: $row");
                }
            }
        }
    }

    public function testMoreColumnsThanThePaneCanHoldListEachRow(): void
    {
        $names = array_map(static fn (int $i): string => "Col $i", range(1, 9));
        $head = '| ' . implode(' | ', $names) . " |\n" . str_repeat('|---', 9) . "|\n";
        $renderer = self::renderer(20);

        $this->assertSame(
            implode("\n", array_map(static fn (string $name): string => "$name:", $names)),
            $renderer->render($head),
            'before the first row has arrived',
        );

        $row = "| one | **two words** that go on for a while | 3 | | 5 | 6 | 7 | 8 | 9 |\n";
        $record = ['Col 1: one', 'Col 2: two words', 'that go on for a', 'while', 'Col 3: 3', 'Col 4:', 'Col 5: 5', 'Col 6: 6', 'Col 7: 7', 'Col 8: 8', 'Col 9: 9'];
        $this->assertSame(
            [...$record, str_repeat('─', 20), ...$record],
            array_map(rtrim(...), explode("\n", Ansi::strip($renderer->render($head . $row . $row)))),
        );
    }

    /** A listed row keeps its style across a fold, and a later row costs only itself. */
    public function testAListedTableIsStyledAndRedrawsOnlyTheRowThatChanged(): void
    {
        $theme = Theme::byName('ansi')->with('tableHeader', Style::new()->bold())->with('tableCell', Style::new()->foreground(Color::ansi(2)));
        $renderer = (new Renderer($theme, 12))->withTableColumnWrap();
        $table = str_repeat('| h ', 6) . "|\n" . str_repeat('|---', 6) . "|\n" . str_repeat("| some **bold** words | b | c | d | e | f |\n", 3);
        $rows = explode("\n", $renderer->render($table));

        $this->assertSame("\x1b[1mh:\x1b[0m \x1b[32msome \x1b[1mbold\x1b[0m\x1b[32m\x1b[0m", $rows[0]);
        $this->assertSame("\x1b[32mwords\x1b[0m", $rows[1]);

        $tables = (new \ReflectionProperty(Renderer::class, 'wrappedTable'))->getValue($renderer);
        $this->assertInstanceOf(WrappedTable::class, $tables);
        $drawn = $tables->rowsDrawn();
        $renderer->render($table . "| new | b | c | d | e | f |\n");
        $this->assertSame(1, $tables->rowsDrawn() - $drawn);
    }

    /**
     * The finished rows are kept by what they were drawn from. The alignment
     * is part of that: while a table arrives, `---` is a whole delimiter cell
     * until its colon does.
     */
    public function testAKeptRowIsDrawnAgainWhenItsColumnsAlignmentChanges(): void
    {
        $renderer = self::renderer(30);
        $rows = [];
        foreach (['---', '---:', ':---:', '---'] as $delimiter) {
            $rendered = explode("\n", $renderer->render("| Name | Cost |\n|---|$delimiter|\n| a long enough name to be folded | 1 |\n"));
            $rows[] = $rendered[3];
        }

        $this->assertStringEndsWith('│ 1    │', $rows[0]);
        $this->assertStringEndsWith('│    1 │', $rows[1]);
        $this->assertStringEndsWith('│  1   │', $rows[2]);
        $this->assertSame($rows[0], $rows[3]);
    }
}

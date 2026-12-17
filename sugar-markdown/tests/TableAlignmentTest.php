<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;

/**
 * GFM table column alignment (sugar-markdown-004 / smd-S05).
 *
 * `renderTable()` now reads league's per-column `TableCell::getAlign()`
 * directive and bakes right/center padding into the cell text before the
 * sugar-style Table is built — that renderer aligns every column left, so a
 * `---:` / `:---:` marker has to reach the grid as literal spaces. The pad
 * reuses the SAME display-width arithmetic as `Table::align()`
 * (`Width::padLeft` / `Width::padCenter`, ANSI-skipping, odd centering gap
 * to the right), so a styled run keeps its bytes and the pad lands outside
 * the SGR sequence.
 *
 * The load-bearing legs are the two families of byte pins below:
 *  - PIN_*   — an aligned table renders with the directive honored;
 *  - BYTES_* — a document with NO right/center column renders byte-for-byte
 *    as it did at the pre-fix tip (the no-golden-churn proof; no fixture or
 *    test in the suite carries a `:---`/`---:` marker, so the goldens are
 *    untouched by construction — GoldenRenderTest re-runs them anyway).
 *
 * Mutation self-check: force the alignment read to null and every PIN_*
 * reddens (falls back to left) while every BYTES_* stays green.
 */
final class TableAlignmentTest extends TestCase
{
    private const PIN_RIGHT = "╭──────────╮\n│ a  │   b │\n│────┼─────│\n│ x  │   3 │\n│ yy │ 120 │\n╰──────────╯";

    private const PIN_ACCEPTANCE = "╭────────╮\n│ a │ b  │\n│───┼────│\n│ x │ yy │\n╰────────╯";

    private const PIN_ACCEPTANCE_OBS = "╭───────────╮\n│   a │  b  │\n│─────┼─────│\n│ xxx │ yyy │\n╰───────────╯";

    private const PIN_MIXED = "╭──────────────────────────────╮\n│ L    │     C     │         R │\n│──────┼───────────┼───────────│\n│ aaaa │     b     │         c │\n│ i    │ jjjjjjjjj │ kkkkkkkkk │\n╰──────────────────────────────╯";

    private const PIN_CENTER_ODD = "╭──────────╮\n│  a   │ b │\n│──────┼───│\n│ wxyz │ q │\n╰──────────╯";

    private const PIN_WIDE = "╭──────────────╮\n│ name   │ qty │\n│────────┼─────│\n│ 中文字 │   1 │\n│ ab     │ 222 │\n╰──────────────╯";

    private const PIN_STYLED = "╭───────────╮\n│ a     │ b │\n│───────┼───│\n│ \x1b[1mbold\x1b[0m  │ \x1b[1mx\x1b[0m │\n│ plain │ y │\n╰───────────╯";

    private const PIN_LINKED = "╭─────────────────────────╮\n│ a                  │  b │\n│────────────────────┼────│\n│ \x1b]8;;https://ex.com\x1b\\\x1b[4m\x1b[94mx\x1b[0m\x1b]8;;\x1b\\ (https://ex.com) │  y │\n│ plain              │ yy │\n╰─────────────────────────╯";

    private const PIN_WRAP_RIGHT = "╭────────────────────────────╮\n│ w                   │    n │\n│─────────────────────┼──────│\n│ alpha bravo charlie │    1 │\n│ dx                  │ 2222 │\n╰────────────────────────────╯";

    private const PIN_BUDGET_RIGHT = "╭─────────────────────╮\n│ w              │  n │\n│────────────────┼────│\n│ alpha bravo ch │  1 │\n│ dx             │ 22 │\n╰─────────────────────╯";

    private const BYTES_PLAIN_DEFAULT = "╭──────────────╮\n│ Name   │ Qty │\n│────────┼─────│\n│ widget │ 3   │\n│ thing  │ 12  │\n╰──────────────╯";

    private const BYTES_PLAIN_PLAIN_60 = "╭──────────────╮\n│ Name   │ Qty │\n│────────┼─────│\n│ widget │ 3   │\n│ thing  │ 12  │\n╰──────────────╯";

    private const BYTES_PLAIN_WRAP_60 = "╭──────────────╮\n│ Name   │ Qty │\n│────────┼─────│\n│ widget │ 3   │\n│ thing  │ 12  │\n╰──────────────╯";

    private const BYTES_PLAIN_BUDGET_60 = "╭──────────────╮\n│ Name   │ Qty │\n│────────┼─────│\n│ widget │ 3   │\n│ thing  │ 12  │\n╰──────────────╯";

    private const BYTES_STYLED_DEFAULT = "╭─────────────────────────────╮\n│ a                  │ b      │\n│────────────────────┼────────│\n│ \x1b[1mbold\x1b[0m               │ \x1b[38;2;255;95;135mcode\x1b[0m   │\n│ \x1b]8;;https://ex.com\x1b\\\x1b[4m\x1b[94mx\x1b[0m\x1b]8;;\x1b\\ (https://ex.com) │ 中文字 │\n╰─────────────────────────────╯";

    private const BYTES_STYLED_PLAIN_60 = "╭─────────────────────────────╮\n│ a                  │ b      │\n│────────────────────┼────────│\n│ bold               │ code   │\n│ \x1b]8;;https://ex.com\x1b\\x\x1b]8;;\x1b\\ (https://ex.com) │ 中文字 │\n╰─────────────────────────────╯";

    private const BYTES_STYLED_WRAP_60 = "╭─────────────────────────────╮\n│ a                  │ b      │\n│────────────────────┼────────│\n│ bold               │ code   │\n│ \x1b]8;;https://ex.com\x1b\\x\x1b]8;;\x1b\\ (https://ex.com) │ 中文字 │\n╰─────────────────────────────╯";

    private const BYTES_STYLED_BUDGET_60 = "╭─────────────────────────────╮\n│ a                  │ b      │\n│────────────────────┼────────│\n│ bold               │ code   │\n│ \x1b]8;;https://ex.com\x1b\\x\x1b]8;;\x1b\\ (https://ex.com) │ 中文字 │\n╰─────────────────────────────╯";

    private const BYTES_LEFTMARKERS_DEFAULT = "╭────────╮\n│ a │ b  │\n│───┼────│\n│ x │ yy │\n╰────────╯";

    private const BYTES_LEFTMARKERS_PLAIN_60 = "╭────────╮\n│ a │ b  │\n│───┼────│\n│ x │ yy │\n╰────────╯";

    private const BYTES_LEFTMARKERS_WRAP_60 = "╭────────╮\n│ a │ b  │\n│───┼────│\n│ x │ yy │\n╰────────╯";

    private const BYTES_LEFTMARKERS_BUDGET_60 = "╭────────╮\n│ a │ b  │\n│───┼────│\n│ x │ yy │\n╰────────╯";

    private const BYTES_RAGGED_DEFAULT = "╭───────────╮\n│ a │ b │ c │\n│───┼───┼───│\n│ 1 │   │   │\n│ 2 │ 3 │   │\n╰───────────╯";

    private const BYTES_RAGGED_PLAIN_60 = "╭───────────╮\n│ a │ b │ c │\n│───┼───┼───│\n│ 1 │   │   │\n│ 2 │ 3 │   │\n╰───────────╯";

    private const BYTES_RAGGED_WRAP_60 = "╭───────────╮\n│ a │ b │ c │\n│───┼───┼───│\n│ 1 │   │   │\n│ 2 │ 3 │   │\n╰───────────╯";

    private const BYTES_RAGGED_BUDGET_60 = "╭───────────╮\n│ a │ b │ c │\n│───┼───┼───│\n│ 1 │   │   │\n│ 2 │ 3 │   │\n╰───────────╯";

    private const BYTES_WIDE3_DEFAULT = "╭─────────────────────────────────────────────────────────────────────╮\n│ A                         │ B            │ C                        │\n│───────────────────────────┼──────────────┼──────────────────────────│\n│ alpha bravo charlie delta │ echo foxtrot │ golf hotel india juliett │\n╰─────────────────────────────────────────────────────────────────────╯";

    private const BYTES_WIDE3_PLAIN_60 = "╭─────────────────────────────────────────────────────────────────────╮\n│ A                         │ B            │ C                        │\n│───────────────────────────┼──────────────┼──────────────────────────│\n│ alpha bravo charlie delta │ echo foxtrot │ golf hotel india juliett │\n╰─────────────────────────────────────────────────────────────────────╯";

    private const BYTES_WIDE3_WRAP_60 = "╭─────────────────────────────────────────────────────────────────────╮\n│ A                         │ B            │ C                        │\n│───────────────────────────┼──────────────┼──────────────────────────│\n│ alpha bravo charlie delta │ echo foxtrot │ golf hotel india juliett │\n╰─────────────────────────────────────────────────────────────────────╯";

    private const BYTES_WIDE3_BUDGET_60 = "╭────────────────────────────────────────────────────────╮\n│ A                    │ B         │ C                   │\n│──────────────────────┼───────────┼─────────────────────│\n│ alpha bravo charlie  │ echo foxt │ golf hotel india ju │\n╰────────────────────────────────────────────────────────╯";


    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function unalignedCorpus(): array
    {
        $corpora = [
            'plain' => "| Name | Qty |\n|------|-----|\n| widget | 3 |\n| thing | 12 |\n",
            'styled' => "| a | b |\n| - | - |\n| **bold** | `code` |\n| [x](https://ex.com) | 中文字 |\n",
            'leftmarkers' => "| a | b |\n|:--|:--|\n| x | yy |\n",
            'ragged' => "| a | b | c |\n| - | - | - |\n| 1 |\n| 2 | 3 |\n",
            'wide3' => "| A | B | C |\n| - | - | - |\n| alpha bravo charlie delta | echo foxtrot | golf hotel india juliett |\n",
        ];
        $modes = ['default', 'plain_60', 'wrap_60', 'budget_60'];
        $suffix = ['default' => 'DEFAULT', 'plain_60' => 'PLAIN_60', 'wrap_60' => 'WRAP_60', 'budget_60' => 'BUDGET_60'];
        $rows = [];
        foreach ($corpora as $name => $md) {
            foreach ($modes as $mode) {
                $key = 'BYTES_' . strtoupper($name) . '_' . $suffix[$mode];
                $rows[$name . '-' . $mode] = [$mode, $md, constant(self::class . '::' . $key)];
            }
        }
        return $rows;
    }

    private function rendererFor(string $mode): Renderer
    {
        return match ($mode) {
            'default' => Renderer::ansi(),
            'plain_60' => new Renderer(Theme::plain(), 60),
            'wrap_60' => (new Renderer(Theme::plain(), 60))->tableWrap(true),
            'budget_60' => (new Renderer(Theme::plain(), 60))->tableWrap(true)->tableColumnBudget(true),
        };
    }

    public function testRightAlignedColumnIsPaddedRight(): void
    {
        $rendered = Renderer::ansi()->render("| a | b |\n|---|---:|\n| x | 3 |\n| yy | 120 |\n");
        $this->assertSame(self::PIN_RIGHT, $rendered);
    }

    public function testAcceptanceProbePinsRightAndCenter(): void
    {
        // The register's probe: `| a | b |` with `---:`/`:---:`.
        $rendered = Renderer::ansi()->render("| a | b |\n|---:|:---:|\n|x|yy|\n");
        $this->assertSame(self::PIN_ACCEPTANCE, $rendered);
        // The minimal probe's byte shape is pad-invariant (column a is
        // 1-wide; a 1-in-2 center gap and a 1-in-2 right gap both land one
        // space left), so the pin alone cannot distinguish honored from
        // ignored. This second leg widens both columns to 3, where `a`
        // right-pads to "  a" and `b` centers to " b " — each directive
        // observable, and the leg reddens under the alignment-read
        // mutation.
        $observable = Renderer::ansi()->render("| a | b |\n|---:|:---:|\n| xxx | yyy |\n");
        $this->assertSame(self::PIN_ACCEPTANCE_OBS, $observable);
    }

    public function testMixedLeftCenterRightColumns(): void
    {
        $rendered = Renderer::ansi()->render("| L | C | R |\n|:--|:-:|--:|\n| aaaa | b | c |\n| i | jjjjjjjjj | kkkkkkkkk |\n");
        $this->assertSame(self::PIN_MIXED, $rendered);
    }

    public function testCenterOddGapGoesRight(): void
    {
        // Mirrors Table::align(): the leftover column of an odd centering
        // gap lands on the right, so a 4-wide cell in a 5-wide column reads
        // " wxyz " not " wxyz".
        $rendered = Renderer::ansi()->render("| a | b |\n|:-:|:-:|\n| wxyz | q |\n");
        $this->assertSame(self::PIN_CENTER_ODD, $rendered);
    }

    public function testWideGlyphColumnPadsOnDisplayWidth(): void
    {
        // `中文字` is 6 display cells (strlen 9); the right-aligned qty
        // column pads to the widest DISPLAY width, never strlen.
        $rendered = Renderer::ansi()->render("| name | qty |\n|:-----|---:|\n| 中文字 | 1 |\n| ab | 222 |\n");
        $this->assertSame(self::PIN_WIDE, $rendered);
    }

    public function testStyledCellAlignmentKeepsAnsiBytes(): void
    {
        // The pad spaces sit OUTSIDE the SGR run: `**x**` keeps its
        // \x1b[1m … \x1b[0m bytes intact, with the left pad in front.
        $rendered = Renderer::ansi()->render("| a | b |\n|:--|--:|\n| **bold** | **x** |\n| plain | y |\n");
        $this->assertSame(self::PIN_STYLED, $rendered);
        $this->assertStringContainsString("\x1b[1mx\x1b[0m", $rendered, 'styled run survives alignment padding');
    }

    public function testLinkedCellAlignmentKeepsOscBytes(): void
    {
        // The OSC-8 hyperlink cell carries ESC-\\ terminators — the pad
        // must count them at width 0 and leave the bytes intact.
        $rendered = Renderer::ansi()->render("| a | b |\n|:--|--:|\n| [x](https://ex.com) | y |\n| plain | yy |\n");
        $this->assertSame(self::PIN_LINKED, $rendered);
    }

    public function testWrapPathPadsMultiLineBody(): void
    {
        // tableWrap can hand a multi-line body to the grid; each physical
        // line is padded, so the right column stays flush.
        $rendered = (new Renderer(Theme::plain(), 24))->tableWrap(true)
            ->render("| w | n |\n|----|---:|\n| alpha bravo charlie | 1 |\n| dx | 2222 |\n");
        $this->assertSame(self::PIN_WRAP_RIGHT, $rendered);
    }

    public function testBudgetPathComposesWithAlignment(): void
    {
        // Budget clips first, then alignment pads within the clipped width.
        $rendered = (new Renderer(Theme::plain(), 24))->tableWrap(true)->tableColumnBudget(true)
            ->render("| w | n |\n|----|---:|\n| alpha bravo charlie | 1 |\n| dx | 2222 |\n");
        $this->assertSame(self::PIN_BUDGET_RIGHT, $rendered);
    }

    #[DataProvider('unalignedCorpus')]
    public function testUnalignedDocumentsAreByteIdentical(string $mode, string $md, string $expected): void
    {
        // The no-golden-churn proof: a document with no right/center column
        // renders exactly as it did before the fix (these literals were
        // captured at the pre-fix tip, 3fa4d568e5).
        $this->assertSame($expected, $this->rendererFor($mode)->render($md));
    }
}

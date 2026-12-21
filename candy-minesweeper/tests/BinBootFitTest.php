<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Minesweeper\Tests\Support\PtyLaunch;

/**
 * Boot-fit contract (candy-minesweeper-001, critical) on the REAL binary,
 * under a `script -qec` pty of a known size. The refusal must come before
 * the alt screen is entered: a too-small launch exits 1 with a plain
 * message and paints no frame; a fitting launch boots and quits cleanly.
 */
final class BinBootFitTest extends TestCase
{
    public function testTooSmallTerminalRefusesBootWithPlainExitOne(): void
    {
        // Easy needs 17 rows on 80 columns; on the 60-column pty the footer
        // wraps and the honest budget is 20 (candy-minesweeper-006).
        // 12 offered → refuse BEFORE the alt screen.
        [$code, $output] = PtyLaunch::run(['--easy'], 12, 60);
        self::assertSame(1, $code, 'output was: ' . PtyLaunch::printable($output));
        self::assertStringContainsString('needs a terminal', $output);
        self::assertStringContainsString('20', $output, 'the refusal quotes the wrap-aware row budget');
        self::assertStringNotContainsString("\x1b[?1049h", $output, 'refusal must not enter the alt screen');

        // The same refusal on an 80-column pty quotes the un-wrapped 17.
        [$code80, $output80] = PtyLaunch::run(['--easy'], 12, 80);
        self::assertSame(1, $code80, 'output was: ' . PtyLaunch::printable($output80));
        self::assertStringContainsString('17', $output80);
    }

    public function testTooNarrowTerminalRefusesBootOnTheColsLeg(): void
    {
        // candy-minesweeper-005: a 50-column board needs 54 frame columns
        // (border + gutter, both sides). The rows-only gate booted it on a
        // 40-column terminal, the minefield wrapped, and the mouse zones
        // desynced from the painted cells. Now: an honest translated
        // refusal naming the column budget, before any paint.
        [$code, $output] = PtyLaunch::run(['50', '16', '99'], 40, 40);
        self::assertSame(1, $code, 'output was: ' . PtyLaunch::printable($output));
        self::assertStringContainsString('columns wide', $output);
        self::assertStringContainsString('54', $output);
        self::assertStringNotContainsString("\x1b[?1049h", $output, 'refusal must not enter the alt screen');
    }

    public function testExpertBootsOnTheExactTwoDimensionalFit(): void
    {
        // Expert (30×16) at its exact 34-column budget wraps the legend to
        // ten lines — the honest row budget is then 30. 34×30 must boot;
        // 34×24 (the old flat number) must not.
        [$code, $output] = PtyLaunch::run(['--expert'], 30, 34, 'q');
        self::assertStringNotContainsString('needs a terminal', $output, PtyLaunch::printable($output));
        self::assertStringContainsString("\x1b[?1049h", $output, 'the admitted boot must enter the alt screen');
        self::assertSame(0, $code, 'output was: ' . PtyLaunch::printable($output));

        [$code2, $output2] = PtyLaunch::run(['--expert'], 24, 34);
        self::assertSame(1, $code2, 'output was: ' . PtyLaunch::printable($output2));
        self::assertStringContainsString('needs a terminal', $output2);
        self::assertStringContainsString('30', $output2, 'the wrapped row budget is what refuses');
        self::assertStringNotContainsString('columns wide', $output2, 'the cols leg is satisfied at 34');
    }

    public function testFramesBelowTheFooterFloorRefuseBootOnTheColsLeg(): void
    {
        // STEP-05 fix (major 1): the 20-cell legend budget plus the 2-cell
        // indent is the narrowest frame whose row budget can be trusted,
        // so requiredCols() floors there and the boot gate refuses what the
        // footer cannot measure. Pre-fix, --easy at 13x29 was NOT refused:
        // it entered the alt screen and the wrapped legend reflowed the
        // frame past 46 rows on a 29-row terminal — the -006 overpaint one
        // band lower. Now the cols leg answers first, naming the floor.
        [$code, $output] = PtyLaunch::run(['--easy'], 29, 13);
        self::assertSame(1, $code, 'output was: ' . PtyLaunch::printable($output));
        self::assertStringContainsString('columns wide', $output);
        self::assertStringContainsString('22', $output, 'the refusal quotes the honest-measurement floor');
        self::assertStringNotContainsString("\x1b[?1049h", $output, 'refusal must not enter the alt screen');

        // One column under the floor still refuses; the floor itself boots.
        [$code21, $output21] = PtyLaunch::run(['--easy'], 40, 21);
        self::assertSame(1, $code21, 'output was: ' . PtyLaunch::printable($output21));
        self::assertStringContainsString('columns wide', $output21);

        [$code22, $output22] = PtyLaunch::run(['--easy'], 40, 22, 'q');
        self::assertStringNotContainsString('needs a terminal', $output22, PtyLaunch::printable($output22));
        self::assertStringNotContainsString('columns wide', $output22, PtyLaunch::printable($output22));
        self::assertStringContainsString("\x1b[?1049h", $output22, 'the admitted boot must enter the alt screen');
        self::assertSame(0, $code22, 'output was: ' . PtyLaunch::printable($output22));
    }

    public function testFittingTerminalBootsAndQuits(): void
    {
        [$code, $output] = PtyLaunch::run(['--easy'], 30, 80, 'q');
        self::assertStringNotContainsString('needs a terminal', $output);
        self::assertStringContainsString("\x1b[?1049h", $output, 'fitting boot must enter the alt screen');
        self::assertSame(0, $code, 'output was: ' . PtyLaunch::printable($output));
    }

    public function testExpertWithASavePresentBootsOnTheExactFitTerminal(): void
    {
        // candy-minesweeper-002 at the boot seam: a present savefile arms
        // the resume toast, the toast used to add +1 to requiredRows(), and
        // the gate at bin's head refused Expert-with-save on the 80×24
        // reference terminal (25 > 24) even though the toast rides the
        // spare line the budget already carries.
        $dir = sys_get_temp_dir() . '/msw-bootfit-' . uniqid('s', true);
        $slot = $dir . '/candy-minesweeper';
        mkdir($slot, 0700, true);
        // The boot gate only checks is_file() — 'L', the payload's only
        // reader, is never pressed in this leg — so a minimal envelope in
        // the documented shape (v = 1, Game's private SAVE_VERSION) arms
        // the hint honestly without driving the save API through a window.
        file_put_contents($slot . '/savegame.json', '{"v":1,"board":"","cursorX":0,"cursorY":0,"elapsed":0}');
        try {
            [$code, $output] = PtyLaunch::run(['--expert'], 24, 80, 'q', ['XDG_CONFIG_HOME' => $dir]);
            self::assertStringNotContainsString('needs a terminal', $output,
                'Expert-with-save must not be refused at boot: ' . PtyLaunch::printable($output));
            self::assertStringContainsString("\x1b[?1049h", $output, 'the admitted boot must enter the alt screen');
            self::assertSame(0, $code, 'output was: ' . PtyLaunch::printable($output));
        } finally {
            @unlink($slot . '/savegame.json');
            @rmdir($slot);
            @rmdir($dir);
        }
    }
}

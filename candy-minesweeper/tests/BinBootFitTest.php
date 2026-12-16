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
        // Easy needs 17 rows; 12 offered → refuse BEFORE the alt screen.
        [$code, $output] = PtyLaunch::run(['--easy'], 12, 60);
        self::assertSame(1, $code, 'output was: ' . PtyLaunch::printable($output));
        self::assertStringContainsString('needs a terminal', $output);
        self::assertStringContainsString('17', $output);
        self::assertStringNotContainsString("\x1b[?1049h", $output, 'refusal must not enter the alt screen');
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

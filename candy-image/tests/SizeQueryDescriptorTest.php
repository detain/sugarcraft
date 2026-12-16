<?php

/**
 * Structural pin for how the viewer sizes its viewport.
 *
 * The app used to read terminal geometry through a raw winsize ioctl on
 * descriptor 1 behind its own stream_isatty() gate. The old pin's whole
 * subject was the descriptor literal: casting a PHP stream constant to int
 * yields its RESOURCE ID, not its file descriptor, and the std streams'
 * resource ids are not their descriptors — a query built on the cast asked
 * the kernel about the wrong stream (the family recorded in candy-gifview's
 * CALIBER LEARNINGS). P4-3e retired the hand-rolled ioctl onto the
 * never-throwing sugar-core Tty facade, so that discipline now lives — and
 * is pinned — inside sugar-core. What stays app-side: the probe must ride
 * the facade (no FFI/ioctl failure can reach exit 255 through this frame,
 * the IMG-01 lesson), the deleted SizeIoctl::query must stay uncalled, and
 * the gate/catch topology of the rung must survive refactors.
 */

declare(strict_types=1);

namespace SugarCraft\CandyImage\Tests;

use PHPUnit\Framework\TestCase;

final class SizeQueryDescriptorTest extends TestCase
{
    private const BIN = __DIR__ . '/../bin/candy-image';
    private const CLI = __DIR__ . '/../src/Cli.php';

    /** @return array<string, string> label => source text */
    private static function scanTargets(): array
    {
        $bin = file_get_contents(self::BIN);
        self::assertIsString($bin, 'the bin must exist next to the app');
        $cli = file_get_contents(self::CLI);
        self::assertIsString($cli, 'Cli.php must exist');

        return ['bin/candy-image' => $bin, 'src/Cli.php' => $cli];
    }

    public function testTheSizeProbeRidesTheTtyFacade(): void
    {
        $cli = (self::scanTargets())['src/Cli.php'];

        // P4-3e: the facade owns the descriptor literal and the fd trap.
        $this->assertStringContainsString('new Tty(', $cli, 'viewportCells() must probe through SugarCraft\Core\Util\Tty');
        $this->assertStringNotContainsString('queryWinsize', $cli, 'the hand-rolled winsize query is retired; the facade owns geometry');
        $this->assertStringNotContainsString('posix_isatty', $cli, 'the gate stays core PHP — no ext-posix symbol in the app');
    }

    public function testTheDeletedSizeIoctlQueryIsNotCalled(): void
    {
        $cli = (self::scanTargets())['src/Cli.php'];

        // sugar-pty PTY-40 deleted SizeIoctl::query(); a call left behind fails silently.
        $this->assertStringNotContainsString('SizeIoctl::query', $cli);
    }

    public function testTheTtyGateWrapsTheQuery(): void
    {
        $cli = (self::scanTargets())['src/Cli.php'];

        // candy-image-014: the facade is built on the CALLER'S stream
        // ($stdout threaded through viewportCells), never on the
        // process-global STDOUT. The signature default keeps the bin path
        // reading STDOUT exactly as before.
        $this->assertMatchesRegularExpression(
            '/public static function viewportCells\(\$stream = \\\\STDOUT/',
            $cli,
            'the ladder must default to STDOUT for direct callers while accepting an injected stream',
        );
        $this->assertMatchesRegularExpression(
            '/new Tty\(\$stream\)[\s\S]{0,200}->isTty\(\)[\s\S]{0,200}->size\(\)/',
            $cli,
            'the size read must sit inside the isTty branch of a facade built on the threaded stream',
        );
    }

    public function testTheQueryIsGuardedByAThrowableCatch(): void
    {
        // IMG-01 (candy-image-001): the retired raw query threw by contract
        // (fd-not-tty, rc!=0) and the FFI loader threw before it on Windows
        // and FFI-less builds. Raw, each one exited 255 through this frame
        // and breached the documented 0/1/2 table. The Tty facade answers
        // without throwing, but the belt stays: a probe death must still
        // fall through the ladder, never reach 255 from this rung either.
        $cli = (self::scanTargets())['src/Cli.php'];

        $this->assertMatchesRegularExpression(
            '/try \{[\s\S]{0,40}new Tty\([\s\S]{0,400}\} catch \((\\\\)Throwable\)/',
            $cli,
            'the size probe must sit inside a try whose catch swallows \\Throwable and falls through the ladder',
        );
    }

    public function testTheBinDelegatesEverythingToCli(): void
    {
        $bin = (self::scanTargets())['bin/candy-image'];

        $this->assertStringContainsString('SugarCraft\\CandyImage\\Cli::main($argv ?? [], STDOUT, STDERR)', $bin);
        $this->assertStringNotContainsString('fromFile', $bin, 'the bin stays a shim: no logic outside Cli');
        $this->assertStringContainsString('cannot find composer autoload.php', $bin);
        // IMG-13 (candy-image-018): the environment locale is wired at startup
        // — one line above main, the gifview twin's shape.
        $this->assertStringContainsString('T::setLocale(', $bin);
        $this->assertStringContainsString('T::detect()', $bin);
    }

    /**
     * A German environment must not crash or half-translate: with no de.php
     * shipped yet, the lookup falls back to 'en' and the bytes are the
     * silent-env bytes (the wiring's tolerance, pinned end-to-end).
     */
    public function testAGermanEnvironmentFallsBackToEnglishByteIdentically(): void
    {
        $help = static function (array $env): string {
            $process = proc_open(
                [PHP_BINARY, self::BIN, '--help'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__),
                $env,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process));

            return $out;
        };

        $base = $help(['PATH' => '/usr/bin:/bin']);
        $german = $help(['PATH' => '/usr/bin:/bin', 'LANG' => 'de_DE.UTF-8', 'LC_ALL' => 'de_DE.UTF-8']);

        self::assertStringContainsString('usage: candy-image', $base);
        self::assertSame($base, $german, 'without lang/de.php the detected locale must resolve to the English catalog, byte for byte');
    }

    /**
     * Execute the IMG-01 env rung as a real child: stdout is a pipe, so the
     * ioctl throws, the catch falls through to COLUMNS/LINES, and the render
     * box must come from the environment — measured shape: an 8x8 source in
     * ascii fills width and derives rows as width/2, so COLUMNS=40 yields
     * exactly 40-column rows (the fixed [60,24] fallback would be 60x30).
     */
    public function testTheEnvRungSizesTheChildRender(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to mint the fixture.');
        }

        $png = sys_get_temp_dir() . '/candy-image-test-' . bin2hex(random_bytes(8)) . '.png';
        $im = imagecreatetruecolor(8, 8);
        self::assertIsObject($im);
        imagepng($im, $png);
        imagedestroy($im);

        try {
            $process = proc_open(
                [PHP_BINARY, self::BIN, '--format=ascii', $png],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__),
                ['PATH' => '/usr/bin:/bin', 'COLUMNS' => '40', 'LINES' => '10'],
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $rc = proc_close($process);

            self::assertSame(0, $rc, "child stderr: {$err}");
            $rows = preg_split('/\R/', rtrim($out, "\n"));
            self::assertIsArray($rows);
            self::assertNotSame([], $rows);
            $widths = array_map('strlen', $rows);
            self::assertSame(40, max($widths), 'COLUMNS=40 must serve the render width (fallback would be 60)');
            self::assertCount(20, $rows, 'the env-sized box measures 40x20 for this aspect (fallback 60x30)');
        } finally {
            @unlink($png);
        }
    }
}

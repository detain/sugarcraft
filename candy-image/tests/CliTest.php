<?php

/**
 * Behavioural pins for the candy-image front end — usage/help exits,
 * the flag grammar (values, formats, scale, size box), the refusal surface
 * (chafa by design, screen-passthrough by unwired app-surface dial), the
 * Dial flags (--symbols / --canvas / --work),
 * and the terminal-detection dump. The blocking render path is pinned in
 * RenderSmokeTest; the blocking animation loop never runs here — the $play
 * seam returns the wired Player.
 */

declare(strict_types=1);

namespace SugarCraft\CandyImage\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Decoder;
use SugarCraft\CandyImage\Cli;
use SugarCraft\Core\Util\Tty;
use SugarCraft\Core\Util\Tty\Kernel32Interface;
use SugarCraft\Image\Detect;
use SugarCraft\Image\Mosaic;
use SugarCraft\Image\Renderer\SymbolMapRenderer;

final class CliTest extends TestCase
{
    /** @var list<string> */
    private array $artifacts = [];

    protected function tearDown(): void
    {
        // --passthrough mutates a process-global in sugar-image; leave the
        // base's documented default (enabled) for every later test.
        Detect::setAutoPassthrough(true);

        foreach ($this->artifacts as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->artifacts = [];
    }

    /**
     * One-component temp fixture path, created exclusively (candy-image-012:
     * the old tempnam()+suffix shape created a second file per run and
     * orphaned the zero-byte base — the canonical single-name form from
     * examples/candy-image.php, registered for tearDown before anything else).
     */
    private function uniqueTempPath(string $suffix): string
    {
        $path = sys_get_temp_dir() . '/candy-image-test-' . bin2hex(random_bytes(8)) . $suffix;
        $handle = fopen($path, 'x');
        self::assertIsResource($handle, "fixture path {$path} must be creatable exclusively");
        fclose($handle);
        $this->artifacts[] = $path;

        return $path;
    }

    /** @return array{resource, resource} fresh in-memory out/err pair */
    private static function pipes(): array
    {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        return [$stdout, $stderr];
    }

    /** @param resource $stream */
    private static function drain($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** @param list<string> $args */
    private static function drive(array $args, ?\Closure $play = null, ?\Closure $decode = null, ?\Closure $ttySize = null): array
    {
        [$stdout, $stderr] = self::pipes();
        $exit = Cli::main(array_merge(['candy-image'], $args), $stdout, $stderr, $play, $decode, $ttySize);

        return [$exit, self::drain($stdout), self::drain($stderr)];
    }

    public function testHelpExitsZeroWithUsageOnStdout(): void
    {
        [$exit, $out, $err] = self::drive(['--help']);

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('usage:', $out);
        $this->assertStringContainsString('candy-image', $out);
        $this->assertSame('', $err);

        // STEP-07 (candy-image-005): the usage alternation must carry the
        // whole FORMATS roster. Derived from the const (the VALUE_ROSTER
        // parity arm below is the precedent), so a future roster edit moves
        // this pin with it instead of leaving the help surface lagging.
        $formats = (new \ReflectionClass(Cli::class))->getConstant('FORMATS');
        $this->assertIsArray($formats);
        $this->assertStringContainsString('[--format=' . implode('|', $formats) . ']', $out);
    }

    public function testShortHelpFlagExitsZero(): void
    {
        [$exit, $out] = self::drive(['-h']);

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('usage:', $out);
    }

    public function testVersionExitsZeroWithNamedVersion(): void
    {
        [$exit, $out, $err] = self::drive(['--version']);

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertSame('candy-image ' . Cli::runningVersion() . "\n", $out);
        $this->assertSame('', $err);
    }

    public function testRunningVersionFollowsComposerMetadataNotTheFrozenConstant(): void
    {
        // IMG-28 (candy-image-050): a frozen constant turns composer installs
        // and git clones into liars the day a real tag ships. STEP-15
        // (candy-image-009) retires the sibling fragility: the expectation is
        // DERIVED from the same registry entry the implementation reads
        // (Cli::installedVersion consults getPrettyVersion of this package),
        // so shipping a tag moves both sides together instead of reddening
        // the suite. The pin is a wiring proof: drop the metadata arm, consult
        // another package, or mangle the answer, and derived != reported.
        // The frozen-constant arm keeps its own literal pins in VersionTest
        // (withPharPath('') and the junk-stamp fallback) — that is where the
        // compiled answer IS the thing under test.
        $registry = \Composer\InstalledVersions::getPrettyVersion('sugarcraft/candy-image');

        $this->assertIsString($registry, 'this package must be known to its own install metadata');
        $this->assertSame($registry, Cli::runningVersion());
    }

    public function testMissingFileExitsUsageWithHelpOnStderr(): void
    {
        [$exit, $out, $err] = self::drive([]);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('usage:', $err);
        $this->assertSame('', $out);
    }

    public function testUnknownFlagExitsUsageNamingTheFlag(): void
    {
        [$exit, , $err] = self::drive(['--colors=1']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('unknown option --colors', $err);
    }

    public function testProbeFlagIsRefusedAsUnknownOnThisBase(): void
    {
        // Kept --probe off the surface. The probe-free seam is
        // Mosaic::fromModeString(mode, probe: false) via Detect::fromEnv;
        // it reports an unconfirmed Kitty claim and no DA1 sixel, so
        // mapping --probe=off onto it would change the auto() protocol
        // choice rather than skip a probe.
        [, , $err] = self::drive(['--probe=off', 'x.png']);

        $this->assertStringContainsString('unknown option --probe', $err);
    }

    public function testValuelessFlagExitsUsage(): void
    {
        [$exit, , $err] = self::drive(['--format']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString("invalid value '' for --format", $err);
    }

    public function testUnknownFormatExitsUsage(): void
    {
        [$exit, , $err] = self::drive(['--format=svg', 'x.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString("unknown render format 'svg'", $err);
    }

    public function testChafaFormatIsRefusedByDesign(): void
    {
        [$exit, , $err] = self::drive(['--format=chafa', 'x.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('chafa', $err);
        $this->assertStringContainsString('chafa-independent', $err);
    }

    public function testSymbolsSelectorIsAcceptedAndValidated(): void
    {
        // Chafa's tag-selector grammar now reaches the library.
        // A missing file still exits INPUT — proof the flag itself parsed.
        [$exit, , $err] = self::drive(['--symbols=braille', '/nonexistent.png']);
        $this->assertSame(Cli::EXIT_INPUT, $exit, $err);

        [$exit, , $err] = self::drive(['--symbols=block+braille-legacy', '/nonexistent.png']);
        $this->assertSame(Cli::EXIT_INPUT, $exit, $err);

        [$exit, , $err] = self::drive(['--symbols=notaclass', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('unknown symbol class', $err);

        [$exit, , $err] = self::drive(['--symbols', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString("invalid value '' for --symbols", $err);
    }

    public function testSymbolsFormatIsAWiredRenderer(): void
    {
        [$exit, , $err] = self::drive(['--format=symbols', '/nonexistent.png']);

        $this->assertSame(Cli::EXIT_INPUT, $exit, 'the format is known, the file is not: ' . $err);
        $this->assertStringNotContainsString('unknown render format', $err);
    }

    public function testCanvasFlagAcceptsTheFourRungsAndRefusesOthers(): void
    {
        foreach (['truecolor', 'ansi256', 'ansi16', 'fgbg'] as $mode) {
            [$exit] = self::drive(['--canvas=' . $mode, '/nonexistent.png']);
            $this->assertSame(Cli::EXIT_INPUT, $exit, $mode);
        }

        [$exit, , $err] = self::drive(['--canvas=mono', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString("invalid value 'mono' for --canvas", $err);
    }

    public function testWorkFlagAcceptsChafaIntegersOnly(): void
    {
        // Rev-w10-2 M3: chafa's --work is G_OPTION_ARG_INT 1..9
        // (chicle-options.c:2420); the bare-float sugar-image dial spelling
        // is gone — it was what inverted the polarity at the cheap end.
        foreach (['1', '5', '9'] as $value) {
            [$exit] = self::drive(['--work=' . $value, '/nonexistent.png']);
            $this->assertSame(Cli::EXIT_INPUT, $exit, $value);
        }

        foreach (['0', '10', 'abc', '-1', '0.5', '0.75', '1.5'] as $value) {
            [$exit] = self::drive(['--work=' . $value, 'x.png']);
            $this->assertSame(Cli::EXIT_USAGE, $exit, $value);
        }
    }

    public function testTheWorkDialCarriesChafasExactNormalization(): void
    {
        // Rev-w10-2 M3: exact parity with chafa.c:570,
        // (n - 1) / 8.0f — every step is a dyadic rational, so float
        // equality is exact (no epsilon). Polarity: 1 is the CHEAPEST
        // (0.0), 9 the most exhaustive (1.0).
        $table = [
            '1' => 0.0,
            '2' => 0.125,
            '3' => 0.25,
            '4' => 0.375,
            '5' => 0.5,
            '6' => 0.625,
            '7' => 0.75,
            '8' => 0.875,
            '9' => 1.0,
        ];
        foreach ($table as $raw => $factor) {
            // PHP casts numeric-string array keys to int — spell the dial back.
            $this->assertSame($factor, Cli::workDialToFactor((string) $raw), '--work=' . $raw);
        }

        // Monotonicity: successive steps strictly increase, so the
        // pre-fix 1 -> 1.0 / 1.5 -> 0.15 collapse is structurally
        // impossible — decimals never parse at all.
        $previous = null;
        foreach ($table as $factor) {
            if ($previous !== null) {
                $this->assertGreaterThan($previous, $factor);
            }
            $previous = $factor;
        }
        $this->assertNull(Cli::workDialToFactor('1.5'), 'the non-integer collapse spelling is refused');
        $this->assertNull(Cli::workDialToFactor("9\n"), 'a newline-tailed dial is refused (\\z, candy-image-034)');

        // The endpoints land on the renderer's documented rungs.
        $this->assertSame(1, SymbolMapRenderer::candidateLimit(Cli::workDialToFactor('1')));
        $this->assertTrue(SymbolMapRenderer::isExhaustiveWorkFactor(Cli::workDialToFactor('9')));
        // chafa's step 7 lands on 0.75 → raw int 8 → EXHAUSTIVE (the old
        // /10 mapping answered 0.7 → 7 → non-exhaustive: this pin reds it).
        $this->assertTrue(SymbolMapRenderer::isExhaustiveWorkFactor(Cli::workDialToFactor('7')));
        $this->assertFalse(SymbolMapRenderer::isExhaustiveWorkFactor(Cli::workDialToFactor('6')));
    }

    public function testScreenPassthroughStaysRefusedThoughS71Landed(): void
    {
        [$exit, , $err] = self::drive(['--passthrough=screen', 'x.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('--passthrough=screen is not supported by this viewer', $err);
        $this->assertStringContainsString('applied automatically by detection', $err);
    }

    public function testTmuxPassthroughIsRefusedWithoutAForceSeam(): void
    {
        [$exit, , $err] = self::drive(['--passthrough=tmux', 'x.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('not supported by this viewer', $err);
    }

    public function testPassthroughNoneDisablesTheTransactionForItsRunOnly(): void
    {
        // m19 — the decision applies during the run (observed via the dump
        // surface) and the process-global is restored when main() returns.
        Detect::setAutoPassthrough(true);
        [$exit, $out] = self::drive(['--dump-detect', '--passthrough=none']);

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('tmux-transaction: disabled', $out);
        $this->assertTrue(Detect::autoPassthrough(), 'a completed run must restore the ambient default');
    }

    public function testPassthroughAutoEnablesTheTransactionForItsRunOnly(): void
    {
        Detect::setAutoPassthrough(false);
        [$exit, $out] = self::drive(['--dump-detect', '--passthrough=auto']);

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('tmux-transaction: enabled', $out);
        $this->assertFalse(Detect::autoPassthrough(), 'restoration goes both ways — a pre-existing disabled state must come back');
    }

    public function testBackToBackRunsNeverBleedThePassthroughDecision(): void
    {
        Detect::setAutoPassthrough(true);
        self::drive(['--dump-detect', '--passthrough=none']);
        $this->assertTrue(Detect::autoPassthrough());

        Detect::setAutoPassthrough(false);
        self::drive(['--dump-detect', '--passthrough=auto']);
        $this->assertFalse(Detect::autoPassthrough(), 'each run starts from the ambient setting, never the previous override');
    }



    public function testSecondPositionalExitsUsage(): void
    {
        [$exit, , $err] = self::drive(['a.png', 'b.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString("unexpected argument 'b.png'", $err);
    }

    public function testPoliteIsAcceptedAsANoOp(): void
    {
        // chicle accepts --polite (on|off); SC renders inline synchronously,
        // so the flag must parse cleanly and change nothing.
        foreach (['--polite', '--polite=on', '--polite=off', '--polite='] as $spelling) {
            [$exit, , $err] = self::drive([$spelling]);

            $this->assertSame(Cli::EXIT_USAGE, $exit, $spelling);
            $this->assertStringContainsString('usage:', $err, $spelling);
            $this->assertStringNotContainsString('unknown option', $err, $spelling);
        }
    }

    public function testPoliteWithJunkValueIsRefused(): void
    {
        // n1 — the accept-all no-op must not swallow a typo'd value silently.
        [$exit, , $err] = self::drive(['--polite=jam']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString("invalid value 'jam' for --polite", $err);
    }

    public function testWidthRejectsNonPositiveAndFractionalValues(): void
    {
        foreach (['0', 'abc', '-4', '8.5', "12\n"] as $raw) {
            [$exit, , $err] = self::drive(['--width=' . $raw, 'x.png']);

            $this->assertSame(Cli::EXIT_USAGE, $exit, $raw);
            $this->assertStringContainsString('invalid value', $err, $raw);
        }

        // candy-image-034: $ matched before a trailing newline, so a
        // shell-mangled --height=9\n parsed where the docblock promised
        // refusal; \z closes the hole on every numeric leg.
        [$exit, , $err] = self::drive(['--height=' . "9\n", 'x.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('invalid value', $err);
    }

    public function testSizeBoxMustBeAPositivePairAndConflictsWithExplicitLegs(): void
    {
        [$exit, , $err] = self::drive(['--size=40x12', 'x.png']);
        $this->assertNotSame(Cli::EXIT_USAGE, $exit, 'a valid box parses through to the render path');
        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertNotSame('', $err, 'the missing file is reported by the decode stage');

        foreach (['40', '0x12', '12x0', 'axb', "40x12\n"] as $raw) {
            [$exit, , $err] = self::drive(['--size=' . $raw, 'x.png']);

            $this->assertSame(Cli::EXIT_USAGE, $exit, $raw);
            $this->assertStringContainsString('invalid value', $err, $raw);
        }

        [$exit, , $err] = self::drive(['--width=40', '--size=40x12', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('invalid value', $err);

        [$exit, , $err] = self::drive(['--size=40x12', '--height=8', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('invalid value', $err);
    }

    /**
     * candy-image-030: the per-leg 100,000 cap alone admitted boxes that
     * render for multiple minutes. The product ceiling refuses them as a
     * named usage error instead; in-bounds boxes keep their budget.
     * candy-image-002 re-derived that ceiling from a wall-clock budget to
     * MAX_CELL_PRODUCT (5,000,000 cells, ~9 s on the measured ascii rate),
     * down from the old 25,000,000 which sat ON the multi-minute-freeze
     * box it was meant to refuse — so the refusal now names 5,000,000.
     */
    public function testOversizedBoxProductIsRefusedAsTooLarge(): void
    {
        foreach (['--size=5000x5000', '--size=50000x500'] as $raw) {
            [$exit, $out, $err] = self::drive([$raw, 'x.png']);

            $this->assertSame(Cli::EXIT_USAGE, $exit, $raw);
            $this->assertStringContainsString('box too large', $err, $raw);
            $this->assertStringContainsString('5,000,000', $err, $raw);
            $this->assertSame('', $out, $raw);
        }

        // The explicit-leg spelling reaches the same guard as --size.
        [$exit, , $err] = self::drive(['--width=5000', '--height=5000', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('box too large', $err);

        // Boundary (re-derived): 4,998,000 cells is in bounds (bad value,
        // not too large); the ceiling itself is the first refusal.
        [$exit, , $err] = self::drive(['--size=2499x2000', 'x.png']);
        $this->assertSame(Cli::EXIT_INPUT, $exit, '2499x2000 = 4,998,000 parses through');
        $this->assertStringNotContainsString('box too large', $err);

        [$exit, , $err] = self::drive(['--size=2500x2000', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit, '2500x2000 = 5,000,000 reaches the ceiling');
        $this->assertStringContainsString('box too large', $err);

        // candy-image-001 (STEP-01) disclosed flip: a lone leg is NOT
        // "not a product" — the unset leg rides the aspect derivation,
        // whose worst case is a 1:1 box, so --width=100000 describes a
        // 10,000,000,000-cell box and the guard refuses it too. The old
        // arm pinned the bypass (measured hang class) as law.
        [$exit, , $err] = self::drive(['--width=100000', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('box too large', $err);
    }

    /**
     * candy-image-002: every oversized-box refusal — the cell-product
     * guard, the Sixel pixel-canvas leg, the animate decoder-grid leg —
     * converges on ONE app-side rc=1 cli.box_too_large line. Before this
     * step the two protocol legs leaked the library's own wording at
     * rc=2 (sixel.canvas_too_large InvalidArgumentException,
     * decoder.grid_too_large RuntimeException); the boundary table below
     * pins each leg at/below/above its ceiling and the byte-shape of the
     * refusal (rc=1, 'box too large', nothing on stdout) across both
     * entry paths.
     */
    public function testOversizedBoxRefusalsConvergeOnOneRc1Shape(): void
    {
        // --- Product guard entry (cell arithmetic, file never opened).
        // below: 4,998,000 parses through to the missing-file refusal.
        [$exit, , $err] = self::drive(['--size=2499x2000', 'x.png']);
        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertStringNotContainsString('box too large', $err);

        // at: the ceiling itself refuses (exclusive bound).
        [$exit, $out, $err] = self::drive(['--size=2500x2000', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('box too large', $err);
        $this->assertStringContainsString('5,000,000', $err);
        $this->assertSame('', $out);

        // above: same shape.
        [$exit, , $err] = self::drive(['--size=2501x2000', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('box too large', $err);

        // --- Sixel pixel-canvas entry. The renderer's canvas is cells ×
        // font pixels (defaults 10×20 on an unprobed Capability), so the
        // 50,000,000-pixel source ceiling lands at 250,000 CELLS — far
        // under the 5,000,000 product guard. 800x400 = 320,000 cells
        // used to sail past the product guard into the renderer and
        // leak sixel.canvas_too_large at rc=2.
        if (extension_loaded('gd')) {
            $png = $this->uniqueTempPath('.png');
            $im = \imagecreatetruecolor(16, 16);
            \imagefilledrectangle($im, 0, 0, 15, 15, \imagecolorallocate($im, 20, 90, 160));
            \imagepng($im, $png);
            \imagedestroy($im);

            [$exit, $out, $err] = self::drive(['--format=sixel', '--size=800x400', $png]);
            $this->assertSame(Cli::EXIT_USAGE, $exit, 'the sixel canvas refusal is a usage error, not a leaked library exception');
            $this->assertStringContainsString('box too large', $err);
            $this->assertStringContainsString('250,000', $err, 'the refusal names the sixel leg\'s own effective ceiling');
            $this->assertStringContainsString('320,000', $err, 'and the box that reached it');
            $this->assertStringNotContainsString('sixel.canvas_too_large', $err, 'library wording must not surface');
            $this->assertStringNotContainsString('canvas', $err);
            $this->assertSame('', $out);

            // below: a small sixel box still renders its bytes.
            [$exit, $out] = self::drive(['--format=sixel', '--size=100x100', $png]);
            $this->assertSame(Cli::EXIT_OK, $exit);
            $this->assertStringContainsString("\x1bP", $out, 'a passing sixel render still emits DCS bytes');
        }

        // --- Animate decoder-grid entry. The decoder caps its cell grid
        // at 100,000 (strict >, mirrored by the app-side pre-refusal);
        // a box over it used to leak decoder.grid_too_large at rc=2.
        // The $play seam exempts the loop; the guard must still fire
        // because it consults the DECODER's ceiling, not the loop.
        [$exit, $out, $err] = self::drive(
            ['--animate', '--size=401x250', '/nonexistent/candy-image-absent.gif'],
            static fn (mixed $player): int => 0,
        );
        $this->assertSame(Cli::EXIT_USAGE, $exit, '100,250 cells reaches the decoder grid ceiling and refuses app-side');
        $this->assertStringContainsString('box too large', $err);
        $this->assertStringContainsString('100,000', $err, 'the refusal names the decoder\'s own ceiling');
        $this->assertStringNotContainsString('grid', $err, 'decoder wording must not surface');
        $this->assertSame('', $out);

        if (extension_loaded('gd')) {
            $gif = $this->uniqueTempPath('.gif');
            $im = \imagecreatetruecolor(8, 8);
            \imagegif($im, $gif);
            \imagedestroy($im);

            // at: 100,000 cells is exactly what the decoder decodes (its
            // bound is strict >), so the pre-refusal must not shadow it.
            [$exit, , $err] = self::drive(
                ['--animate', '--size=400x250', $gif],
                static fn (mixed $player): int => 0,
            );
            $this->assertSame(Cli::EXIT_OK, $exit, 'the decoder\'s own at-boundary box still plays: ' . $err);
            $this->assertStringNotContainsString('box too large', $err);

            // The $decode seam replaces the decoder, so the app-side
            // grid pre-refusal must not shadow it: the same over-grid
            // box reaches the seam (same doctrine as the $play terminal
            // exemption). What the seam then answers is the seam's own
            // business — this arm delegates to the real decoder, which
            // keeps its rc=2 grid refusal, so the pin is that the
            // refusal is the DECODER's, not the app's.
            $seen = null;
            [$exit, , $err] = self::drive(
                ['--animate', '--size=401x250', $gif],
                static fn (mixed $player): int => 0,
                static function (string $path, int $cellsW, int $cellsH) use (&$seen): array {
                    $seen = [$cellsW, $cellsH];

                    return Decoder::decode($path, $cellsW, $cellsH);
                },
            );
            $this->assertSame(Cli::EXIT_INPUT, $exit, 'the seam runs; its own decoder error is what exits, not an app-side rc=1');
            $this->assertStringNotContainsString('box too large', $err, 'the app pre-refusal must not fire in front of a seam decode');
            $this->assertSame([401, 250], $seen, 'the seam received the over-grid box');
        }
    }

    /**
     * candy-image-001 (STEP-01): the product ceiling now binds every
     * spelling of the box, not only explicit argv pairs. The measured
     * hang case (--format=ascii --width=6000, a 36M-cell worst-case
     * aspect box that burned 25 s of CPU at zero output) refuses
     * app-side with the named message, and the env rung feeds the same
     * discipline: an over-MAX_CELL_DIM leg answers null and downgrades
     * to the next rung instead of saturating to PHP_INT_MAX, and an
     * in-cap env pair reaching the product ceiling refuses like argv.
     */
    public function testSingleLegAndEnvLegsReachTheProductCeiling(): void
    {
        // The former hang: a single leg, worst-case 1:1 aspect box. The
        // refusal lands before the file is even opened, so 'x.png'
        // standing for nothing is fine.
        [$exit, $out, $err] = self::drive(['--format=ascii', '--width=6000', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit, '--width=6000 measured a 25 s zero-byte hang before the guard bound the aspect leg');
        $this->assertStringContainsString('box too large', $err);
        $this->assertStringContainsString('36,000,000', $err, 'the refusal names the worst-case product it bounded');
        $this->assertSame('', $out);

        $stashed = $this->stashColumnsLines();
        try {
            // A lone --height rides the viewport width (the piped-run
            // fallback is 60 columns), so the guard must NOT fire —
            // bounding is per active derivation, not blanket.
            [$exit, , $err] = self::drive(['--height=6000', 'x.png']);
            $this->assertSame(Cli::EXIT_INPUT, $exit, 'a lone height leg rides the viewport width, not a 1:1 box');
            $this->assertStringNotContainsString('box too large', $err);

            // In-cap env pair reaching the product ceiling: the ladder
            // answers [5000, 5000] (rows-1 allowance) and the still
            // guard's worst-case height is the width — 25,000,000 cells.
            putenv('COLUMNS=5000');
            putenv('LINES=5001');
            [$exit, , $err] = self::drive(['--format=ascii', 'x.png']);
            $this->assertSame(Cli::EXIT_USAGE, $exit, 'the env rung feeds the same product guard as argv');
            $this->assertStringContainsString('box too large', $err);

            // Over-cap env legs answer null like junk ones: the ladder
            // downgrades to the fixed fallback instead of feeding a
            // 400,000-column box to the render.
            putenv('COLUMNS=400000');
            putenv('LINES=400000');
            $this->assertSame(
                [Cli::FALLBACK_CELLS_W, Cli::FALLBACK_CELLS_H],
                Cli::viewportCells(),
                'an over-MAX_CELL_DIM COLUMNS must fall to the next rung',
            );

            // The saturating digit run from the finding (PHP-002): the
            // old rung read 99999999999999999999 as PHP_INT_MAX.
            putenv('COLUMNS=99999999999999999999');
            putenv('LINES=99999999999999999999');
            $this->assertSame(
                [Cli::FALLBACK_CELLS_W, Cli::FALLBACK_CELLS_H],
                Cli::viewportCells(),
                'a saturating env run must not size a box at PHP_INT_MAX',
            );
        } finally {
            $this->restoreColumnsLines($stashed);
        }
    }

    public function testScaleAcceptsEverySpellingCaseInsensitively(): void
    {
        foreach (['fit', 'shrink', 'FILL', 'stretch', 'none', 'Crop'] as $raw) {
            [$exit, , $err] = self::drive(['--scale=' . $raw]);

            $this->assertSame(Cli::EXIT_USAGE, $exit, $raw);
            $this->assertStringNotContainsString('invalid value', $err, $raw);
        }
    }

    public function testScaleRejectsUnknownSpellings(): void
    {
        [$exit, , $err] = self::drive(['--scale=contain', 'x.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString("invalid value 'contain' for --scale", $err);
    }

    public function testDumpDetectExitsZeroWithTheStructuredReport(): void
    {
        [$exit, $out, $err] = self::drive(['--dump-detect']);

        $this->assertSame(Cli::EXIT_OK, $exit, $err);
        $this->assertSame('', $err);
        foreach (['terminal detection dump', 'env: TERM=', 'term-db: chain=', 'detect: sixel=', 'detect: summary=', 'cell-px:', 'default-fg:', 'da1-reply:', 'auto: protocol=', 'tmux-transaction:', 'palette:'] as $line) {
            $this->assertStringContainsString($line, $out);
        }
    }

    public function testDumpDetectHonoursThePassthroughDecisionItPrints(): void
    {
        [$exit, $out] = self::drive(['--dump-detect', '--passthrough=none']);

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('tmux-transaction: disabled', $out);
    }

    public function testMissingFileExitsInputWithTheDecoderError(): void
    {
        $ghost = sys_get_temp_dir() . '/candy-image-definitely-absent.png';
        $this->assertFileDoesNotExist($ghost);

        [$exit, $out, $err] = self::drive([$ghost]);

        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertNotSame('', $err, 'the decode error must be named on stderr');
        $this->assertSame('', $out);
    }

    /**
     * candy-image-031: a directory argument is refused as "not a regular
     * file", not disguised as a typo. Both decode legs (still and
     * --animate) share the one app-side precheck, upstream of the lib's
     * file_not_found wording.
     */
    public function testDirectoryArgumentIsRefusedAsNotARegularFile(): void
    {
        $dir = sys_get_temp_dir();

        [$exit, $out, $err] = self::drive([$dir]);

        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertStringContainsString('not a regular file: ' . $dir, $err);
        $this->assertStringNotContainsString('File not found', $err, 'a directory must not be misreported as a typo');
        $this->assertSame('', $out);

        [$animateExit, , $animateErr] = self::drive(['--animate', $dir]);

        $this->assertSame(Cli::EXIT_INPUT, $animateExit);
        $this->assertStringContainsString('not a regular file: ' . $dir, $animateErr);
    }

    public function testUndecodableFileExitsInput(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to reach the decode refusal path.');
        }

        $path = $this->uniqueTempPath('.png');
        file_put_contents($path, 'this is not an image');

        [$exit, $out, $err] = self::drive([$path]);

        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertNotSame('', $err);
        $this->assertSame('', $out, 'a failed decode must never paint a partial frame first');
    }

    public function testAnimateMissingFileExitsInput(): void
    {
        [$exit, $out, $err] = self::drive(['--animate', '/nonexistent/candy-image-absent.gif'], static fn (mixed $player): int => 0);

        $this->assertSame(Cli::EXIT_INPUT, $exit, 'the $play seam replaces the interactive loop, so no-terminal refusal must not shadow decode errors');
        $this->assertStringContainsString('no such file', strtolower($err));
        $this->assertSame('', $out, 'a failed animate decode must never paint a partial frame first');
    }

    /**
     * IMG-18 (candy-image-028): an exception outside the library's
     * declared input vocabulary must name its class on stderr — not blame
     * the user's file — and still keep the run inside the 0/1/2 contract.
     */
    public function testInternalFaultOnTheAnimationPassIsNamedNotBlamed(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('the seam probe needs gd to mint a real GIF.');
        }

        $gif = $this->uniqueTempPath('.gif');
        $im = \imagecreatetruecolor(8, 8);
        \imagegif($im, $gif);
        \imagedestroy($im);

        [$exit, $out, $err] = self::drive(['--animate', $gif], static function (mixed $player): int {
            throw new \LogicException('seam-internal-fault-probe');
        });

        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertSame('', $out, 'an internal fault is reported, never painted');
        $this->assertStringContainsString('internal fault', $err);
        $this->assertStringContainsString('LogicException: seam-internal-fault-probe', $err, 'the class name is the point — a bare message would still read as input trouble');
    }

    /**
     * P4-3e: the animate decode rides an injectable seam mirroring the
     * candy-gifview idiom. The seam receives the file and the resolved box
     * exactly once, and its frames feed the Player unchanged; null — every
     * legacy caller, including the whole animate suite above — keeps the
     * library decoder byte-for-byte.
     */
    public function testTheDecodeSeamReceivesTheBoxAndItsFrames(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('the seam probe needs gd to mint a real GIF.');
        }

        $gif = $this->uniqueTempPath('.gif');
        $im = \imagecreatetruecolor(8, 8);
        \imagegif($im, $gif);
        \imagedestroy($im);

        $seen = [];
        [$exit] = self::drive(
            ['--animate', '--size=40x12', $gif],
            static fn (mixed $player): int => 0,
            static function (string $path, int $cellsW, int $cellsH) use (&$seen): array {
                $seen[] = [$path, $cellsW, $cellsH];

                return Decoder::decode($path, $cellsW, $cellsH);
            },
        );

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertCount(1, $seen, 'the seam fires exactly once for the animate entry');
        $this->assertSame([$gif, 40, 12], $seen[0], 'the seam receives the file and the resolved box');
    }

    /**
     * candy-image-008 (STEP-14): the zero-frames refusal is a real user
     * path — a file that decodes without error but yields no frames — and
     * no arm before this one ever made the seam answer []. The promise
     * pinned here: EXIT_INPUT (== 2; the plan's "exit code 1" misnumbers
     * the constant, verified against Cli.php:122), the cli.no_frames line
     * on stderr naming the file, and stdout left empty. LangTest only
     * proves the key exists — this is the behavior pin, and deleting the
     * $frames === [] branch in animate() reddens exactly this arm.
     */
    public function testAnimateZeroFramesSeamRefusesWithInputExitAndNoPaint(): void
    {
        [$exit, $out, $err] = self::drive(
            ['--animate', '/nonexistent/candy-image-zero-frames.gif'],
            static fn (mixed $player): int => 0,
            static fn (string $path, int $cellsW, int $cellsH): array => [],
        );

        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertStringContainsString('no animation frames', $err, 'the refusal is the cli.no_frames line, not a decoder error');
        $this->assertStringContainsString('candy-image-zero-frames.gif', $err, 'the line must name the file that produced nothing');
        $this->assertSame('', $out, 'a zero-frames refusal must never paint a partial frame first');
    }

    /**
     * IMG-18 (candy-image-028/033): the still-render block must carry the
     * narrowed vocabulary catch plus the companion — no in-process trigger
     * for the companion is known today (sugar-image declares only the two
     * caught classes), so this arm is documented-unreachable and pinned
     * structurally rather than behaviourally.
     */
    public function testStillRenderCarriesTheInternalFaultCompanionArm(): void
    {
        $source = (string) \file_get_contents(__DIR__ . '/../src/Cli.php');

        $this->assertMatchesRegularExpression(
            '/catch \(\\\\InvalidArgumentException \| \\\\RuntimeException \$e\) \{[^}]*return self::EXIT_INPUT;\s*\} catch \(\\\\Throwable \$e\) \{\s*(?:\/\/[^\n]*\n\s*)*return self::internalFault\(\$e, \$stderr\);/',
            $source,
            'some lane must hold the narrow catch immediately adjacent to its internal-fault companion'
        );

        // Proximity arithmetic, not regex: without it a still-lane deletion
        // can lean on the animate lane's companion and pass a lazy scan.
        $render = (int) \strpos($source, '$bytes = $mosaic->render(');
        $animate = (int) \strpos($source, 'private static function animate');
        $this->assertGreaterThan(0, $render);
        $this->assertGreaterThan($render, $animate);

        $stillFault = (int) \strpos($source, 'internalFault($e, $stderr)', $render);
        $this->assertLessThan(1100, $stillFault - $render, 'the still-render companion must sit inside its own catch block, not a later function');

        $animateFault = (int) \strpos($source, 'internalFault($e, $stderr)', $animate);
        $this->assertLessThan(2200, $animateFault - $animate, 'the animate lane must widen past RuntimeException-only and carry the same companion — the Player/Renderer constructors inside it speak InvalidArgumentException too');

        $animateBody = \substr($source, $animate, $animateFault - $animate);
        $this->assertStringContainsString('catch (\\InvalidArgumentException | \\RuntimeException $e)', $animateBody, 'animate must not regress to the RuntimeException-only catch that left InvalidArgumentException fatals on the table');
    }

    public function testAnimateWithRenderDialsIsRefusedNamingEach(): void
    {
        [$exit, , $err] = self::drive(['--animate', '--work=9', '--format=half', '/nonexistent/candy-image-absent.gif']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('--animate cannot be combined', $err, 'the refusal must name itself (candy-image-044: "ignores" lied — the run refuses)');
        $this->assertStringContainsString('--animate', $err);
        $this->assertStringContainsString('--work', $err);
        $this->assertStringContainsString('--format', $err);
    }

    public function testAnimateWithViewportBoxIsHonoredNotRefused(): void
    {
        [$exit, , $err] = self::drive(['--animate', '--size=40x12', '/nonexistent/candy-image-absent.gif'], static fn (mixed $player): int => 0);

        $this->assertSame(Cli::EXIT_INPUT, $exit, 'the box dials steer the animation path, so they must not join the refusal');
        $this->assertStringNotContainsString('cannot be combined', $err);
    }

    /**
     * candy-image-004: with both standard streams redirected there is nobody
     * to steer the alternate-screen player — the pump spins CPU forever
     * (timeout 4 previously produced rc=124). The CLI route must refuse with
     * exit 1 instead. Runs as a child because the refusal reads the process's
     * own STDIN/STDOUT, which a pipe-open harness can shape but an in-process
     * test cannot.
     */
    public function testAnimateWithoutATerminalIsRefusedInsteadOfSpinning(): void
    {
        $cmd = [\PHP_BINARY, __DIR__ . '/../bin/candy-image', '--animate', '/nonexistent/candy-image-absent.gif'];
        $proc = \proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__));
        $this->assertIsResource($proc);
        \fclose($pipes[0]); // stdin reads EOF — a redirected pipe, not a terminal

        foreach ([1, 2] as $i) {
            \stream_set_timeout($pipes[$i], 10);
        }
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        $status = \proc_get_status($proc);
        if ($status['running']) {
            \proc_terminate($proc); // spinning-player regression guard: never hang the suite
        }
        $rc = \proc_close($proc);

        $this->assertSame(Cli::EXIT_USAGE, $rc, 'a pipe-bound --animate must refuse promptly, never spin (stdout was: ' . $out . ')');
        $this->assertStringContainsString('--animate', $err);
        $this->assertStringContainsString('terminal', $err);
    }

    public function testDumpDetectCannotEmitRawControlBytesFromHostileEnv(): void
    {
        $term = getenv('TERM');
        $colorterm = getenv('COLORTERM');
        putenv("TERM=\x1b]8;;http://evil\x07xterm-weird");
        putenv("COLORTERM=truecolor\x0a\x1b[31mfake");

        try {
            [$exit, $out] = self::drive(['--dump-detect']);
        } finally {
            putenv($term === false ? 'TERM' : "TERM=$term");
            putenv($colorterm === false ? 'COLORTERM' : "COLORTERM=$colorterm");
        }

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('env: TERM=', $out, 'the field label survives the sweep');
        $this->assertStringNotContainsString("\x1b", $out, 'a hostile TERM must never emit a raw escape');
        $this->assertStringNotContainsString("\x07", $out, 'a forged OSC bell must die at the write choke');
    }

    public function testRefusalsSanitizeHostileArgvBytes(): void
    {
        [$exit, , $err] = self::drive(["--format=svg\x1b]8;;http://evil\x07", 'x.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('unknown render format', $err);
        $this->assertStringNotContainsString("\x1b", $err, 'the echoed value must not carry raw escapes');
        $this->assertStringNotContainsString("\x07", $err);
    }

    public function testCellDimensionsAreCappedAtTheDocumentedCeiling(): void
    {
        // m18 — arbitrary digits used to sail past the parser into the
        // unclamped renderers, where the memory fatal exited 255 and broke
        // the documented exit-code contract.
        // candy-image-001 (STEP-01) disclosed flip: a LONE MAX_CELL_DIM leg
        // is no longer a valid box — the unset leg rides the worst-case
        // 1:1 aspect derivation, so --width=100000 describes a
        // 10,000,000,000-cell product. The DIM-edge-validity intent is
        // kept by spelling the partner leg small enough to fit.
        [$exit] = self::drive(['--width=' . Cli::MAX_CELL_DIM, '--height=1', '/nonexistent/candy-image-absent.png']);
        $this->assertSame(Cli::EXIT_INPUT, $exit, 'the ceiling itself stays a valid box leg (100,000 x 1 rides under the product guard)');

        [$exit, , $err] = self::drive(['--width=' . Cli::MAX_CELL_DIM, '/nonexistent/candy-image-absent.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit, 'a lone 100,000 leg is a 1e10-cell worst-case box and the product guard names it');
        $this->assertStringContainsString('box too large', $err);

        [$exit, , $err] = self::drive(['--width=' . (Cli::MAX_CELL_DIM + 1), '/nonexistent/candy-image-absent.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('invalid value', $err);

        [$exit, , $err] = self::drive(['--width=99999999999999999999', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit, 'saturating digit runs must refuse as usage, not fatal at 255');
        $this->assertStringContainsString('invalid value', $err);

        [$exit, , $err] = self::drive(['--size=200000x12', 'x.png']);
        $this->assertSame(Cli::EXIT_USAGE, $exit);
        $this->assertStringContainsString('invalid value', $err);
    }

    /**
     * IMG-01 (candy-image-001) — the viewport ladder below the guarded size
     * ioctl. The phpunit run always pipes STDOUT, so the ioctl arm cannot be
     * entered in-process; what IS reachable is every rung the throw falls
     * through to, which is the exact rescue path Windows/FFI-less/BSD hosts
     * take when the query throws before this fix turned them into exit 255.
     *
     * @return array{string|false, string|false}
     */
    private function stashColumnsLines(): array
    {
        $stashed = [getenv('COLUMNS'), getenv('LINES')];
        putenv('COLUMNS');
        putenv('LINES');

        return $stashed;
    }

    /** @param array{string|false, string|false} $stashed */
    private function restoreColumnsLines(array $stashed): void
    {
        [$columns, $lines] = $stashed;
        putenv($columns === false ? 'COLUMNS' : 'COLUMNS=' . $columns);
        putenv($lines === false ? 'LINES' : 'LINES=' . $lines);
    }

    public function testViewportFallsBackToFixedCellsWhenNoSignalExists(): void
    {
        $stashed = $this->stashColumnsLines();
        try {
            // Pipe STDOUT (phpunit), no env: rung 3 of the ladder.
            $this->assertSame(
                [Cli::FALLBACK_CELLS_W, Cli::FALLBACK_CELLS_H],
                Cli::viewportCells(),
                'the documented 60x24 fallback answers when neither ioctl nor env speaks',
            );
        } finally {
            $this->restoreColumnsLines($stashed);
        }
    }

    public function testViewportPrefersColumnsLinesOverTheFixedFallback(): void
    {
        $stashed = $this->stashColumnsLines();
        putenv('COLUMNS=123');
        putenv('LINES=45');
        try {
            // The rows-1 status allowance is the animate path's contract on
            // every live-geometry rung, env-derived included.
            $this->assertSame([123, 44], Cli::viewportCells());
        } finally {
            $this->restoreColumnsLines($stashed);
        }
    }

    public function testViewportIgnoresHalfAColumnsLinesPair(): void
    {
        $stashed = $this->stashColumnsLines();
        putenv('COLUMNS=123');
        putenv('LINES=0');
        try {
            $this->assertSame(
                [Cli::FALLBACK_CELLS_W, Cli::FALLBACK_CELLS_H],
                Cli::viewportCells(),
                'a zero or missing leg means the pair speaks nothing — never a half-trusted box',
            );
        } finally {
            $this->restoreColumnsLines($stashed);
        }
    }

    public function testTheTtySizeProbeKeepsEveryRungInsideTheLadder(): void
    {
        $stashed = $this->stashColumnsLines();
        try {
            // The facade replaces the raw query the old seat stood on (it
            // threw by contract on fd-not-tty and died deeper on Windows and
            // FFI-less hosts — the exit-255 family). The app must no longer
            // call it at all, and must probe through the Tty facade instead.
            $src = (string) \file_get_contents(__DIR__ . '/../src/Cli.php');
            $this->assertStringContainsString('new Tty(', $src, 'viewportCells() must probe through SugarCraft\Core\Util\Tty');
            $this->assertStringNotContainsString('PosixBackend::queryWinsize', $src, 'the raw throwing query must stay out of the app surface');

            // The facade answers a piped handle without throwing...
            $tty = new Tty(\STDOUT);
            $this->assertFalse($tty->isTty(), 'piped phpunit STDOUT is not a tty');

            // ...and the app surface never lets a probe death escape: cells
            // land finite on the fallback rung.
            $cells = Cli::viewportCells();
            $this->assertGreaterThan(0, $cells[0]);
            $this->assertGreaterThan(0, $cells[1]);

            // A full main() run exits in {0,1,2} — never 255 — with the
            // ladder answering for the box.
            [$exit] = self::drive(['/nonexistent/candy-image-absent.png']);
            $this->assertContains($exit, [Cli::EXIT_OK, Cli::EXIT_USAGE, Cli::EXIT_INPUT]);
        } finally {
            $this->restoreColumnsLines($stashed);
        }
    }

    /**
     * candy-image-014 (STEP-11): the tty rung of the viewport ladder must
     * consult the stream the caller handed main(), not the process-global
     * STDOUT — an embedded host (candy-code pane, this suite) whose real
     * STDOUT is redirected otherwise sizes the box from a stream it never
     * chose. The $ttySize seam replaces exactly that rung and is handed the
     * injected stream, so the coupling is pinned in-process without a real
     * console.
     */
    public function testViewportCellsSeamRidesTheInjectedStreamNotProcessGlobal(): void
    {
        $stashed = $this->stashColumnsLines();
        try {
            [$stdout, $stderr] = self::pipes();
            $handed = null;
            $cells = Cli::viewportCells(
                $stdout,
                static function ($stream) use (&$handed): array {
                    $handed = $stream;

                    return ['cols' => 97, 'rows' => 31];
                },
            );

            $this->assertSame([97, 30], $cells, 'the seam rung applies the rows-1 status allowance');
            $this->assertIsResource($handed);
            $this->assertSame(
                'php://memory',
                stream_get_meta_data($handed)['uri'],
                'the probe must be handed the caller stream, not the process STDOUT',
            );

            // A seam that answers "no tty speaks here" falls through the
            // ladder exactly like a cold facade probe would: env rung first.
            $this->assertSame(
                [Cli::FALLBACK_CELLS_W, Cli::FALLBACK_CELLS_H],
                Cli::viewportCells($stdout, static fn ($stream): ?array => null),
                'a null seam answer must not short-circuit the ladder',
            );

            putenv('COLUMNS=123');
            putenv('LINES=45');
            $this->assertSame(
                [123, 44],
                Cli::viewportCells($stdout, static fn ($stream): ?array => null),
                'the env rung still answers under the seam',
            );

            fclose($stderr);
        } finally {
            $this->restoreColumnsLines($stashed);
        }
    }

    /**
     * candy-image-014 end-to-end: the sized rung must reach main()'s box
     * guard through the injected stream. A fake console of 5000x5001 feeds
     * the still-path product guard (worst-case 25,000,000 cells ≥
     * MAX_CELL_PRODUCT) the same way the env pair did in
     * testBoxGuardBoundsEveryDerivation — while process STDOUT (piped
     * phpunit) says nothing of the kind, proving the derivation rode the
     * seam, not the process global.
     */
    public function testMainSizingFollowsTheInjectedStdoutStream(): void
    {
        $stashed = $this->stashColumnsLines();
        try {
            $handed = null;
            [$exit, , $err] = self::drive(
                ['--format=ascii', 'x.png'],
                null,
                null,
                static function ($stream) use (&$handed): array {
                    $handed = $stream;

                    return ['cols' => 5000, 'rows' => 5001];
                },
            );

            $this->assertSame(Cli::EXIT_USAGE, $exit, $err);
            $this->assertStringContainsString('box too large', $err, 'the tty rung must feed the product guard through main()');
            $this->assertIsResource($handed);
            $this->assertSame(
                'php://memory',
                stream_get_meta_data($handed)['uri'],
                'the derivation rode the injected stream, not process STDOUT',
            );

            // Without the seam the same drive falls to the fixed fallback
            // (60x24): no refusal, and the run dies on the missing file —
            // the documented ladder is unflipped for hosts that inject no
            // size source.
            [$exit, , $err2] = self::drive(['--format=ascii', 'x.png']);
            $this->assertSame(Cli::EXIT_INPUT, $exit);
            $this->assertStringNotContainsString('box too large', $err2);
        } finally {
            $this->restoreColumnsLines($stashed);
        }
    }

    /**
     * A userland stream whose writes are always accepted, but only half at
     * a time: the loop drives every payload to a deterministic 1-byte
     * shortfall with zero warnings — the delivery-accounting contract
     * without a pipe-buffer race.
     */
    private static function halfDeliveringStream()
    {
        $definition = <<<'PHP'
            final class CandyImageHalfWriter
            {
                public $context;

                public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
                {
                    return true;
                }

                public function stream_write(string $data): int
                {
                    return (int) floor(strlen($data) / 2);
                }

                public function stream_close(): void
                {
                }
            }
            PHP;
        if (!class_exists('CandyImageHalfWriter', false)) {
            eval($definition);
        }

        $unique = 'cimg-half-' . bin2hex(random_bytes(4));
        $registered = stream_wrapper_register($unique, 'CandyImageHalfWriter');
        self::assertTrue($registered);
        $stream = fopen($unique . '://render', 'w');
        self::assertIsResource($stream);

        return $stream;
    }

    public function testStillRenderWithShortDeliveryExitsDeliveryFailure(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to mint the fixture.');
        }

        $path = $this->uniqueTempPath('.png');
        $im = imagecreatetruecolor(16, 8);
        imagefilledrectangle($im, 0, 0, 15, 7, imagecolorallocate($im, 10, 120, 200));
        imagepng($im, $path);

        [, $stderr] = self::pipes();
        $exit = Cli::main(['candy-image', '--format=ascii', $path], self::halfDeliveringStream(), $stderr);

        $this->assertSame(Cli::EXIT_INPUT, $exit, 'a render that does not fully land must not exit 0');
        $this->assertStringContainsString('write failed', self::drain($stderr));
    }

    public function testDumpDetectWithShortDeliveryExitsDeliveryFailure(): void
    {
        [, $stderr] = self::pipes();
        $exit = Cli::main(['candy-image', '--dump-detect'], self::halfDeliveringStream(), $stderr);

        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString('write failed', $err);
        $this->assertLessThanOrEqual(1, substr_count($err, 'write failed'), 'once the reader is gone the dump stops stacking shortfalls');
    }

    /**
     * The candy-image-011 repro: a huge render piped to a reader that stops
     * early. PHP ignores SIGPIPE, so the child learns about the closed
     * reader only through the delivery accounting — exit 2 with
     * 'write failed' on stderr. If the machine finishes the whole payload
     * into the pipe before the reader closes, there is nothing to fail and
     * the test skips.
     */
    public function testRenderIntoEarlyClosedPipeExitsNonzero(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to mint the fixture.');
        }

        $path = $this->uniqueTempPath('.png');
        $im = imagecreatetruecolor(64, 48);
        imagefilledrectangle($im, 0, 0, 63, 47, imagecolorallocate($im, 200, 30, 90));
        imagepng($im, $path);

        $proc = proc_open(
            [\PHP_BINARY, __DIR__ . '/../bin/candy-image', '--format=ascii', '--size=2000x1500', $path],
            ['1' => ['pipe', 'w'], '2' => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__),
        );
        self::assertIsResource($proc);

        // Close the read end while the payload is still in flight.
        $seen = (string) stream_get_contents($pipes[1], 4096);
        fclose($pipes[1]);

        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status = proc_get_status($proc);
        if ($status['running']) {
            proc_terminate($proc);
        }
        $rc = proc_close($proc);

        if ($rc === 0) {
            $this->markTestSkipped('the whole payload was delivered before the reader closed; nothing to fail on this run');
        }

        $this->assertSame(Cli::EXIT_INPUT, $rc, 'truncated delivery must exit 2 — stderr was: ' . $stderr . ' — stdout prefix was: ' . $seen);
        $this->assertStringContainsString('write failed', $stderr);
    }

    /**
     * IMG-14 (candy-image-023): the arm-selection predicate is the whole
     * Linux/macOS safety story, so its truth table is pinned in-process.
     */
    public function testConsoleCodepageIsArmedOnlyOnWindowsConsoles(): void
    {
        $this->assertTrue(Cli::shouldArmConsoleCodepage(true, true));
        $this->assertFalse(Cli::shouldArmConsoleCodepage(true, false), 'redirected output has no console codepage to arm');
        $this->assertFalse(Cli::shouldArmConsoleCodepage(false, true), 'POSIX consoles do not speak CP65001');
        $this->assertFalse(Cli::shouldArmConsoleCodepage(false, false));
    }

    /**
     * IMG-14: the capture/arm/restore sequence, driven through a fake
     * seam so it is exercised on every host (same injection style as
     * sugar-core's own WindowsBackend tests).
     */
    public function testCodepageArmCapturesPreviousPageAndRestoresIt(): void
    {
        $seen = [];
        $kernel32 = $this->createMock(Kernel32Interface::class);
        $kernel32->method('getConsoleOutputCP')->willReturnCallback(static function () use (&$seen): int {
            $seen[] = 'get';

            return 850;
        });
        $kernel32->method('setConsoleOutputCP')->willReturnCallback(static function (int $cp) use (&$seen): bool {
            $seen[] = $cp;

            return true;
        });

        $restore = $this->armConsoleCodepage($kernel32);
        $this->assertNotNull($restore, 'a successful arm must hand back a restore closure');
        $this->assertSame(['get', 65001], $seen, 'the arm must read the previous page before switching to UTF-8');

        $restore();
        $this->assertSame(['get', 65001, 850], $seen, 'restore must put back exactly the captured page');
    }

    public function testFailedCodepageArmReportsUnarmedAndNeverClaimsARestore(): void
    {
        $kernel32 = $this->createMock(Kernel32Interface::class);
        $kernel32->method('getConsoleOutputCP')->willReturn(437);
        $kernel32->expects($this->once())->method('setConsoleOutputCP')->willReturn(false);

        $this->assertNull($this->armConsoleCodepage($kernel32), 'a refused arm has nothing to undo — reporting a restore closure would promise a page switch that never happened');
    }

    /**
     * IMG-14: on this (non-Windows) host the gated helper must short-circuit
     * to null without resolving the Kernel32 seam at all.
     */
    public function testWindowsGateShortCircuitsOffWindows(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('this arm pins the non-Windows short circuit');
        }

        $method = new \ReflectionMethod(Cli::class, 'armWindowsOutputCodepage');
        $method->setAccessible(true);

        $this->assertNull($method->invoke(null));
    }

    /**
     * IMG-14 structural: the still-write block must actually consult the
     * gate and restore in a finally — the behavioural arms above prove
     * the pieces, this pins their wiring into main().
     */
    public function testStillRenderPathWiresTheCodepageArmAroundTheWrites(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../src/Cli.php');

        $this->assertMatchesRegularExpression(
            // candy-image-014: the arm now rides the caller's $stdout — the
            // threaded arg is part of the pinned shape, so a regression to a
            // process-global STDOUT read cannot slip past this wiring pin.
            '/armWindowsOutputCodepage\(\$stdout\);\s*try\s*\{.*?writePayload\(\$stdout, \$bytes\).*?finally\s*\{\s*if \(\$restoreCodepage !== null\)/s',
            $source,
            'the payload writes must sit between the stream-threaded arm and its finally-restore'
        );
        $this->assertMatchesRegularExpression(
            '/if \(!self::shouldArmConsoleCodepage\(\\\\PHP_OS_FAMILY === \'Windows\'[^\n]*\n\s*return null;/s',
            $source,
            'the gated helper must return null the moment the predicate refuses'
        );
    }

    /**
     * IMG-15 (candy-image-025): the env line must carry the whole roster
     * the chain consults, with absent/empty distinguished.
     */
    public function testDumpDetectPrintsTheFullEvidenceTable(): void
    {
        putenv('WEZTERM_EXECUTABLE=/probe/wezterm-bin');
        putenv('LC_TERMINAL=');

        try {
            [$exit, $out] = self::drive(['--dump-detect']);
        } finally {
            putenv('WEZTERM_EXECUTABLE');
            putenv('LC_TERMINAL');
        }

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('env: TERM=', $out);
        $this->assertStringContainsString('TERM_PROGRAM=', $out, 'emulator-family evidence must travel with the diagnostic');
        $this->assertStringContainsString('TMUX=', $out);
        $this->assertStringContainsString('ComSpec=', $out);
        $this->assertStringContainsString('WEZTERM_EXECUTABLE=/probe/wezterm-bin', $out, 'a present variable must print its value verbatim');
        $this->assertStringContainsString('LC_TERMINAL=(empty)', $out, 'set-but-empty must not blur into unset');
        $this->assertMatchesRegularExpression('/env: [^\n]*(\(?unset\)?|\(?empty\)?)/', $out, 'absent roster entries must be visible as (unset)');
    }

    /**
     * IMG-15 (candy-image-032): a silently-echoing terminal leaves the
     * DA1 reply as '' — that must not read as an answer.
     */
    public function testDumpDetectReadsASilentDa1EchoAsNone(): void
    {
        $reply = new \ReflectionProperty(Detect::class, 'lastDa1Reply');
        $reply->setAccessible(true);
        $reply->setValue(null, '');

        try {
            [$exit, $out] = self::drive(['--dump-detect']);
        } finally {
            Detect::reset();
        }

        $this->assertSame(Cli::EXIT_OK, $exit);
        $this->assertStringContainsString('da1-reply: (none)', $out, 'an empty echo is not an answer');
    }

    /**
     * STEP-12 (candy-image-006/012): the three --dump-detect detection legs
     * (TermDb::matchChain, Detect::probe, Mosaic::auto) ran bare while the
     * Mosaic::diagnose below them was guarded — a throw from any of them
     * escaped main() and the process died with 255, a code the documented
     * 0/1/2 table does not promise. Each leg now carries the still-render
     * catch shape: the declared input vocabulary is named on stderr and
     * exits 2. The legs ride private test seams (the Detect::lastDa1Reply
     * reflection idiom) so exactly one layer can be made to throw; the
     * markers pair names the line the refusing leg must NOT print and the
     * line the leg before it must still have printed.
     */
    public function testDumpDetectRefusesAThrowingDetectionLegInsideTheExitContract(): void
    {
        $markers = [
            'termDbLegSeam' => ['term-db: chain=', 'env: TERM='],
            'probeLegSeam' => ['detect: sixel=', 'term-db: chain='],
            'autoLegSeam' => ['auto: protocol=', 'da1-reply:'],
        ];

        foreach ($markers as $seam => [$absent, $present]) {
            $prop = new \ReflectionProperty(Cli::class, $seam);
            $prop->setAccessible(true);
            $prop->setValue(null, static fn (): never => throw new \RuntimeException('dump-detect-leg-boom-' . $seam));

            try {
                [$exit, $out, $err] = self::drive(['--dump-detect']);
            } finally {
                $prop->setValue(null, null);
            }

            $this->assertSame(Cli::EXIT_INPUT, $exit, $seam . ': a throwing leg must exit 2, never escape as 255');
            $this->assertStringContainsString('dump-detect-leg-boom-' . $seam, $err, $seam . ': the refusal must be named on stderr');
            $this->assertStringContainsString($present, $out, $seam . ': every leg before the refusing one must still have printed');
            $this->assertStringNotContainsString($absent, $out, $seam . ': the run must stop at the refusing leg');
        }
    }

    /**
     * STEP-12 companion: a throw outside the layers' declared vocabulary is
     * library drift, not user input — internalFault names its class and the
     * exit code stays inside the contract.
     */
    public function testDumpDetectNamesTheClassForAThrowableDetectionLeg(): void
    {
        $prop = new \ReflectionProperty(Cli::class, 'probeLegSeam');
        $prop->setAccessible(true);
        $prop->setValue(null, static fn (): never => throw new \LogicException('dump-detect-throwable-probe'));

        try {
            [$exit, , $err] = self::drive(['--dump-detect']);
        } finally {
            $prop->setValue(null, null);
        }

        $this->assertSame(Cli::EXIT_INPUT, $exit);
        $this->assertStringContainsString('internal fault — LogicException: dump-detect-throwable-probe', $err, 'drift must name its class instead of exiting 255');
    }

    /**
     * Argv validation of --format is probe-free: Mosaic::fromModeString($raw,
     * probe: false), so the auto() memo stays unset after the argv pass and
     * --passthrough is applied before any terminal probe runs. The file is
     * missing, so the run stops after validation and nothing renders.
     */
    public function testFormatValidationDoesNotRunTheTerminalProbe(): void
    {
        $memo = new \ReflectionProperty(Mosaic::class, 'autoMemo');
        $memo->setAccessible(true);

        Mosaic::resetAutoMemo();
        try {
            [$exit, , $err] = self::drive(['--format=auto', '--passthrough=none', '/nonexistent/candy-image-probe.png']);

            $this->assertNotSame(Cli::EXIT_USAGE, $exit, 'explicit --format=auto must pass argv validation: ' . $err);
            $this->assertStringNotContainsString('unknown render format', $err, 'explicit --format=auto must be accepted');
            $this->assertNull($memo->getValue(), 'argv validation must not run the auto() probe before --passthrough is applied');
        } finally {
            Mosaic::resetAutoMemo();
        }
    }

    /**
     * candy-image-007 (STEP-13): with a non-tty output stream the auto ladder
     * resolves to the text tier WITHOUT probing — a redirected run gets
     * symbols bytes, never a sixel/kitty envelope. The cold memo is the
     * mutation-sensitive half: delete the gate and auto() probes, fills the
     * memo, and this arm reddens on the null check even when the protocol
     * choice happens to land on symbols anyway.
     */
    public function testAutoResolvesToTextTierWithoutProbingOnNonTtyStdout(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to mint the fixture.');
        }

        $png = $this->uniqueTempPath('.png');
        $im = \imagecreatetruecolor(16, 16);
        \imagefilledrectangle($im, 0, 0, 15, 15, \imagecolorallocate($im, 20, 90, 160));
        \imagepng($im, $png);
        \imagedestroy($im);

        $memo = new \ReflectionProperty(Mosaic::class, 'autoMemo');
        $memo->setAccessible(true);

        Mosaic::resetAutoMemo();
        try {
            [$exit, $out, $err] = self::drive(['--format=auto', '--size=40x10', $png]);

            $this->assertSame(Cli::EXIT_OK, $exit, 'a non-tty auto render must succeed: ' . $err);
            $this->assertNotSame('', $out, 'the text tier must still paint the image');
            $this->assertStringNotContainsString("\x1bP", $out, 'sixel DCS bytes must never reach a redirected stream');
            $this->assertStringNotContainsString("\x1b_G", $out, 'Kitty APC bytes must never reach a redirected stream');
            $this->assertNull($memo->getValue(), 'the non-tty leg must not run the auto() probe at all');
        } finally {
            Mosaic::resetAutoMemo();
        }
    }

    /**
     * STEP-13 acceptance shape: `php bin/candy-image photo.png > out` — the
     * real bin with a piped stdout (a pipe is not a tty), envelope-free bytes
     * and rc 0. Modeled on the candy-image-011 subprocess arm.
     */
    public function testRedirectedBinRunEmitsNoEnvelope(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to mint the fixture.');
        }

        $png = $this->uniqueTempPath('.png');
        $im = \imagecreatetruecolor(16, 16);
        \imagefilledrectangle($im, 0, 0, 15, 15, \imagecolorallocate($im, 200, 30, 90));
        \imagepng($im, $png);
        \imagedestroy($im);

        $proc = proc_open(
            [\PHP_BINARY, __DIR__ . '/../bin/candy-image', '--size=40x10', $png],
            ['1' => ['pipe', 'w'], '2' => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__),
        );
        self::assertIsResource($proc);

        $bytes = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $rc = proc_close($proc);

        $this->assertSame(Cli::EXIT_OK, $rc, 'the piped run must exit 0 — stderr was: ' . $stderr);
        $this->assertNotSame('', $bytes, 'the redirected run must still paint');
        $this->assertStringNotContainsString("\x1bP", $bytes, 'no sixel envelope in redirected bytes');
        $this->assertStringNotContainsString("\x1b_G", $bytes, 'no Kitty envelope in redirected bytes');
    }

    /**
     * P4-3e (disclosed widening): unknown single-dash spellings stopped
     * being file names. The retired loop only looked at '--' tokens, so a
     * bare '-x' silently became the image path; the sugar-cli spec refuses
     * it as grammar, and the viewer answers with its own bad_flag line.
     */
    public function testUnknownSingleDashSpellingIsRefusedAsGrammar(): void
    {
        [$exit, , $err] = self::drive(['-x', 'a.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit, 'the spec must refuse -x as an unknown option: ' . $err);
        $this->assertStringContainsString('unknown option --x', $err, $err);
        $this->assertStringNotContainsString('a.png', $err, 'the refusal names the grammar, not the file');
    }

    /**
     * P4-3e: lone '-' is NOT widened — the probe proves sugar-cli keeps it
     * as a positional argument, so the viewer still accepts the
     * stdin-convention filename spelling and fails on the missing input,
     * exactly as the retired loop did.
     */
    public function testLoneDashRemainsAFileNameSpelling(): void
    {
        [$exit, , $err] = self::drive(['-']);

        $this->assertSame(Cli::EXIT_INPUT, $exit, 'lone - must reach the file path leg: ' . $err);
        $this->assertStringNotContainsString('unknown option', $err, $err);
    }

    /**
     * P4-3e: candy-image deliberately does NOT take gifview's end-of-options
     * hatch. A bare '--' keeps the empty-flag refusal it printed under the
     * hand-rolled loop — before the file leg, and wherever it appears.
     */
    public function testBareDoubleDashKeepsTheEmptyFlagRefusal(): void
    {
        [$exit, , $err] = self::drive(['--']);

        $this->assertSame(Cli::EXIT_USAGE, $exit, $err);
        $this->assertStringContainsString('unknown option -- (see --help)', $err, $err);

        [$exit, , $err] = self::drive(['a.png', '--']);

        $this->assertSame(Cli::EXIT_USAGE, $exit, $err);
        $this->assertStringContainsString('unknown option -- (see --help)', $err, $err);
    }

    /**
     * P4-3e: sugar-cli happily takes the next bare word as a value flag's
     * space-form value, but the old contract refused bare spellings at the
     * flag's own token. The semantic walk refuses at that position, which
     * is earlier than any positional event the consumption would provoke —
     * so '--format sixel a.png' still answers with the empty-value line and
     * the consumed value never reaches output.
     */
    public function testSpaceFormValueNeverReachesTheRenderLeg(): void
    {
        [$exit, , $err] = self::drive(['--format', 'sixel', 'a.png']);

        $this->assertSame(Cli::EXIT_USAGE, $exit, $err);
        $this->assertStringContainsString("invalid value '' for --format", $err, $err);
        $this->assertStringNotContainsString('a.png', $err, 'the refusal must fire before any file leg');
    }

    /**
     * P4-3e: the parser hands an attached-empty '--format=' through as the
     * empty string (no EmptyValue error), so the semantic walk owns the
     * refusal — same bytes the retired loop printed.
     */
    public function testAttachedEmptyValueIsRefusedByTheSemanticWalk(): void
    {
        [$exit, , $err] = self::drive(['--format=']);

        $this->assertSame(Cli::EXIT_USAGE, $exit, $err);
        $this->assertStringContainsString("invalid value '' for --format", $err, $err);
    }

    /**
     * P4-3e: --polite's value slot reaches the walk with dash-shaped tails
     * intact (the parser keeps attached text verbatim); the accepted roster
     * is still exactly empty/on/off, case-folded, and the message names the
     * raw spelling.
     */
    public function testPoliteDashShapeTailIsStillRefusedWithItsRawSpelling(): void
    {
        [$exit, , $err] = self::drive(['--polite=--on']);

        $this->assertSame(Cli::EXIT_USAGE, $exit, $err);
        $this->assertStringContainsString("invalid value '--on' for --polite", $err, $err);
    }

    /**
     * P4-3e guard doctrine (gifview's): the accepted vocabulary is derived
     * from the spec declaration itself — a flag added to the walk without
     * the spec (or the reverse) reddens this before any user finds it.
     */
    public function testTheSpecRosterMatchesTheSemanticVocabulary(): void
    {
        $roster = (new \ReflectionClass(Cli::class))->getConstant('VALUE_ROSTER');
        $this->assertIsArray($roster);

        $this->assertSame(
            [...$roster, 'polite', 'help', 'version', 'dump-detect', 'animate'],
            Cli::optionRoster(),
            'the parser roster and the semantic walk must name the same flags',
        );
    }

    private function armConsoleCodepage(Kernel32Interface $kernel32): ?callable
    {
        $method = new \ReflectionMethod(Cli::class, 'armConsoleCodepage');
        $method->setAccessible(true);

        /** @var null|callable():void $restore */
        $restore = $method->invoke(null, $kernel32);

        return $restore;
    }
}

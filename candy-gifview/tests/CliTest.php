<?php

declare(strict_types=1);

namespace SugarCraft\GifView\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Renderer;
use SugarCraft\Core\I18n\T;
use SugarCraft\GifView\Cli;
use SugarCraft\Releases\PharVersion;

/**
 * Behavioural pins for the viewer front end: usage/help exits, decode-failure
 * exits, and the argv → Player wiring (preset selection). The blocking Program
 * loop is never entered — the $play seam returns the constructed Player.
 */
final class CliTest extends TestCase
{
    /** @var list<string> */
    private array $artifacts = [];

    protected function tearDown(): void
    {
        foreach ($this->artifacts as $path) {
            // A FIFO is neither is_file() nor a directory, so the bare
            // is_file() leg never unlinks the fifo fixture below and each
            // run leaked one /tmp entry on hosts where posix_mkfifo works.
            if (is_file($path) || @filetype($path) === 'fifo') {
                @unlink($path);
            }
        }
        $this->artifacts = [];
    }

    /**
     * @return array{resource, resource} fresh in-memory out/err pair
     */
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

    #[DataProvider('helpFlags')]
    public function testHelpExitsZeroWithUsageOnStdout(string $flag): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $flag], $stdout, $stderr);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('usage:', self::drain($stdout));
        $this->assertStringContainsString('candy-gifview', self::drain($stdout));
        $this->assertSame('', self::drain($stderr));
    }

    /** @return array<string, array{string}> */
    public static function helpFlags(): array
    {
        return ['--help' => ['--help'], '-h' => ['-h']];
    }

    public function testMissingArgumentExitsOneWithUsageOnStderr(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('usage:', self::drain($stderr));
        $this->assertSame('', self::drain($stdout));
    }

    public function testMissingFileExitsOneWithDecoderError(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '/nonexistent/candy-gifview-test-absent.gif'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        // The decoder's own wording (a sugar-animation library string) may change;
        // "no such file" is the fragment the CLI contract keeps stable.
        $this->assertStringContainsString('no such file', self::drain($stderr));
        $this->assertSame('', self::drain($stdout));
    }

    public function testTheVersionResolverFallsBackOffAnyNonPharPath(): void
    {
        // The reader is the vendored sugar-releases PharVersion; the fallback
        // is the app's own CURRENT. No archive, a missing path, and an
        // existing-but-not-a-phar file all answer with it — never a throw
        // (corrupt archives must not crash --version).
        $this->assertSame(Cli::CURRENT, Cli::runningVersion());
        $this->assertSame(Cli::CURRENT, PharVersion::new(Cli::TAG_PREFIX, Cli::CURRENT)
            ->withPharPath('/definitely/not/a/phar/' . \uniqid('sc_gifview_', true))
            ->current());

        $plain = (string) tempnam(sys_get_temp_dir(), 'sc_gifview_notphar_');
        $this->artifacts[] = $plain;
        \file_put_contents($plain, 'not a phar at all');

        $this->assertSame(Cli::CURRENT, PharVersion::new(Cli::TAG_PREFIX, Cli::CURRENT)
            ->withPharPath($plain)
            ->current());
    }

    #[DataProvider('presetTokens')]
    public function testWiredPlayerCarriesRequestedPreset(array $extraArgs, string $expectedPreset): void
    {
        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();

        $seen = null;
        $exit = Cli::main(
            array_merge(['candy-gifview', $gif], $extraArgs),
            $stdout,
            $stderr,
            static function (Player $player) use (&$seen): int {
                $seen = $player;

                return 0;
            },
        );

        $this->assertSame(0, $exit, self::drain($stderr));
        $this->assertInstanceOf(Player::class, $seen);
        $this->assertSame($expectedPreset, $seen->preset);
        $this->assertNotEmpty($seen->frames, 'the fixture GIF must decode to at least one frame');
        $this->assertInstanceOf(Renderer::class, $seen->renderer);
    }

    /** @return array<string, array{list<string>, string}> */
    public static function presetTokens(): array
    {
        return [
            'default is solid'  => [[], Renderer::PRESET_SOLID],
            'density'           => [['density'], Renderer::PRESET_DENSITY],
        ];
    }

    /**
     * The preset slot accepts exactly the two documented presets; a third
     * spelling is a refusal, never a silent fall back to solid.
     */
    public function testUnknownPresetIsRefusedLoudly(): void
    {
        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $gif, 'wat'], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString("unknown preset 'wat'", $err);
        $this->assertStringContainsString('usage:', $err);
        $this->assertSame('', self::drain($stdout));
    }

    /**
     * Only the double-dash spellings are options; -fps=10 must refuse as an
     * unknown option instead of being swallowed as a file path.
     */
    public function testSingleDashLongOptionsAreRefused(): void
    {
        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $gif, '-fps=10'], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('unknown option --fps', self::drain($stderr));
    }

    /**
     * The lone `-` (stdin convention) is not special to this front end —
     * it keeps its exemption from the dash-refusal hatch, rides the
     * positional arm, and must be reported as the unopenable path it is
     * (gifview-019).
     */
    public function testTheLoneDashIsRefusedAsAPathNotSwallowed(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '-'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString("could not play '-'", $err,
            'the dash rides the positional arm and fails honestly as a path');
        $this->assertStringNotContainsString('unknown option', $err,
            'the dash-only token never enters the flag-refusal hatch');
        $this->assertSame('', self::drain($stdout));
    }

    /**
     * The standalone `--` ends option parsing (gifview-021): what follows is
     * positional, so files literally named -foo.gif are reachable and flag
     * spellings after the hatch are ordinary paths.
     */
    public function testTheEndOfOptionsHatchMakesLaterTokensPositional(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '--', '-foo.gif'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString("could not play '-foo.gif'", $err,
            'the escaped name reaches the intake as an ordinary path');
        $this->assertStringNotContainsString('unknown option', $err);

        [$stdout2, $stderr2] = self::pipes();
        $exit2 = Cli::main(['candy-gifview', '--', '--watch'], $stdout2, $stderr2);

        $this->assertSame(1, $exit2);
        $err2 = self::drain($stderr2);
        $this->assertStringContainsString("could not play '--watch'", $err2,
            'even flag-shaped tokens after the hatch are paths');
        $this->assertStringNotContainsString('takes no value', $err2);
        $this->assertSame('', self::drain($stdout));
        $this->assertSame('', self::drain($stdout2));
    }

    /**
     * gifview-23: `--lang=CODE` decides the locale BEFORE the first message
     * formats — the hatch for hosts whose LC_* never exists (native Windows
     * cmd). The T registry is process-global, so every arm restores the
     * boot locale in a finally block.
     */
    public function testTheLangFlagLocalisesTheUsageLine(): void
    {
        $saved = T::locale();
        try {
            [$stdout, $stderr] = self::pipes();

            $exit = Cli::main(['candy-gifview', '--lang=de', '--help'], $stdout, $stderr);

            $this->assertSame(0, $exit, self::drain($stderr));
            $out = self::drain($stdout);
            $this->assertStringContainsString('Aufruf:', $out, 'the German usage line must answer');
            $this->assertStringContainsString('--lang=CODE', $out, 'the usage roster names the hatch itself');
            $this->assertStringNotContainsString('usage: candy-gifview', $out, 'English may not leak past the hatch');
            $this->assertSame('', self::drain($stderr));
        } finally {
            T::setLocale($saved);
        }
    }

    public function testTheLastLangFlagWins(): void
    {
        $saved = T::locale();
        try {
            [$stdout, $stderr] = self::pipes();

            $exit = Cli::main(['candy-gifview', '--lang=de', '--lang=tr', '--help'], $stdout, $stderr);

            $this->assertSame(0, $exit, self::drain($stderr));
            $this->assertStringContainsString('Kullanım:', self::drain($stdout),
                'repeats compose last-write-wins, like the rate slot');
        } finally {
            T::setLocale($saved);
        }
    }

    public function testAnUnknownLangCodeRefusesWithAPlainEnglishLine(): void
    {
        $saved = T::locale();
        try {
            [$stdout, $stderr] = self::pipes();

            $exit = Cli::main(['candy-gifview', '--lang=xx', 'whatever.gif'], $stdout, $stderr);

            $this->assertSame(1, $exit);
            $err = self::drain($stderr);
            $this->assertStringContainsString("unknown locale 'xx'", $err, 'the refused code is named');
            $this->assertStringContainsString('available:', $err, 'the roster names the alternatives');
            $this->assertStringContainsString(' zh-cn)', $err);
            $this->assertSame($saved, T::locale(), 'a refused code never flips the registry');
            $this->assertSame('', self::drain($stdout));
        } finally {
            T::setLocale($saved);
        }
    }

    public function testAnEmptyLangCodeIsRefusedByTheSameRosterArm(): void
    {
        $saved = T::locale();
        try {
            [$stdout, $stderr] = self::pipes();

            $exit = Cli::main(['candy-gifview', '--lang=', 'whatever.gif'], $stdout, $stderr);

            $this->assertSame(1, $exit);
            $this->assertStringContainsString("unknown locale ''", self::drain($stderr));
            $this->assertSame($saved, T::locale());
        } finally {
            T::setLocale($saved);
        }
    }

    public function testAHostileLangCodeIsChokedBeforeItIsEchoed(): void
    {
        $saved = T::locale();
        try {
            [$stdout, $stderr] = self::pipes();

            // ESC would redraw the terminal from inside a quoted error line.
            $exit = Cli::main(['candy-gifview', "--lang=\x1b[2J", 'x.gif'], $stdout, $stderr);

            $this->assertSame(1, $exit);
            $err = self::drain($stderr);
            $this->assertStringNotContainsString("\x1b", $err, 'the refusal passes the printable() choke');
            $this->assertStringContainsString('unknown locale', $err);
        } finally {
            T::setLocale($saved);
        }
    }

    public function testBareLangRefusesNamingTheAttachmentRule(): void
    {
        // The pre-scan only consumes `--lang=`; a bare --lang reaches the
        // loop and rides the shared bare-value-flag arm — the refusal
        // names the attachment rule instead of quoting an empty value the
        // user never gave (STEP-14 flipped this arm too; disclosed here).
        // sugar-cli would consume the next token as a space-form value,
        // but the semantic pass refuses the bare flag at its own position
        // first, so exit code and position are preserved.
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '--lang', 'whatever.gif'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('needs its value attached', self::drain($stderr));
    }

    public function testSpaceFormValueFlagsKeepTheLegacyRefusal(): void
    {
        // Decision pin: `--fps 10` is still refused at the flag's position,
        // exactly like the hand-rolled loop; sugar-cli's space-form
        // consumption is overridden by the pass. The refusal now names the
        // attachment rule instead of claiming an empty received value the
        // user never gave.
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', 'x.gif', '--fps', '10'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('needs its value attached', self::drain($stderr));
        $this->assertSame('', self::drain($stdout));
    }

    public function testHelpWinsAgainstALaterFault(): void
    {
        // The decision scan mirrors the old loop's immediate return: the
        // FIRST interesting token decides, so help precedes a later fault.
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '--help', '--bogus'], $stdout, $stderr);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('usage:', self::drain($stdout));
        $this->assertSame('', self::drain($stderr));
    }

    public function testFaultWinsAgainstALaterHelp(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '--bogus', '--help'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('unknown option', self::drain($stderr));
        $this->assertSame('', self::drain($stdout));
    }

    public function testTheEarliestSemanticFaultWinsTheOrderingRace(): void
    {
        // candy-gifview-006: every other refusal fixture carries exactly ONE
        // fault, so a semanticPass mutation that reports the LAST refusal
        // instead of the first survives the whole suite. Two live faults in
        // one argv, in BOTH orders, pin the first-return arbitration itself:
        // the complaint must name the earlier token, and the later fault
        // must go unreported. The reversed arm keeps the pin positional —
        // an always-name-fps mutation cannot pass it.
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', 'x.gif', '--fps=0', '--duration=-2'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString("invalid value '0' for --fps", $err, 'the earlier fault owns the complaint');
        $this->assertStringNotContainsString('--duration', $err, 'the later fault must stay unreported');
        $this->assertSame('', self::drain($stdout));

        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', 'x.gif', '--duration=-2', '--fps=0'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString("invalid value '-2' for --duration", $err, 'the race follows position, not flag identity');
        $this->assertStringNotContainsString('--fps', $err, 'the later fault must stay unreported');
        $this->assertSame('', self::drain($stdout));
    }

    public function testTheLangPreScanWinsAgainstAnEarlierPositionalFault(): void
    {
        // candy-gifview-006: the documented precedence is that `--lang=CODE`
        // is resolved BEFORE anything prints (gifview-23), so an unknown
        // locale answers even when a positionally earlier fault competes.
        // The bad preset 'wat' at position 1 would win the usort arbitration
        // if the pre-scan were demoted behind it — the unknown-locale line
        // must still own stderr and the preset refusal must stay unheard.
        $saved = T::locale();
        try {
            [$stdout, $stderr] = self::pipes();

            $exit = Cli::main(['candy-gifview', 'x.gif', 'wat', '--lang=xx'], $stdout, $stderr);

            $this->assertSame(1, $exit);
            $err = self::drain($stderr);
            $this->assertStringContainsString("unknown locale 'xx'", $err, 'the pre-scan answers first, whatever the positions');
            $this->assertStringNotContainsString('unknown preset', $err, 'the earlier positional fault must stay unheard');
            $this->assertSame($saved, T::locale(), 'a refused code never flips the registry');
            $this->assertSame('', self::drain($stdout));
        } finally {
            T::setLocale($saved);
        }
    }

    public function testHatchPositionalsClimbTheSameLadder(): void
    {
        // Post-hatch tokens are paths (gifview-021); the third one is one
        // too many even when the second is a legitimate preset.
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', 'a.gif', '--', 'solid', 'c'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString("unexpected argument 'c'", self::drain($stderr));
    }

    public function testLangAfterTheEndOfOptionsHatchIsAnOrdinaryPath(): void
    {
        $saved = T::locale();
        try {
            [$stdout, $stderr] = self::pipes();

            $exit = Cli::main(['candy-gifview', '--', '--lang=de'], $stdout, $stderr);

            $this->assertSame(1, $exit);
            $this->assertStringContainsString("could not play '--lang=de'", self::drain($stderr));
            $this->assertSame($saved, T::locale(), 'the hatch keeps its promise: no flag past it');
        } finally {
            T::setLocale($saved);
        }
    }

    /**
     * `--=x` (empty option name) must get its own message instead of the
     * degenerate `unknown option --` echo (gifview-021).
     */
    public function testTheEmptyOptionNameGetsItsOwnRefusal(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '--=x'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString('missing option name', $err);
        $this->assertStringNotContainsString('unknown option --', $err,
            'the degenerate empty-flag echo is dead');
        $this->assertStringContainsString('usage:', $err, 'the usage banner still follows');
        $this->assertSame('', self::drain($stdout));
    }

    public function testMissingFileIsWrappedInTheAppCannotPlayLine(): void
    {
        [$stdout, $stderr] = self::pipes();
        $path = '/nonexistent/candy-gifview-wrap-absent.gif';

        $exit = Cli::main(['candy-gifview', $path], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString('could not play', $err, 'the CLI speaks in its own brand');
        $this->assertStringContainsString($path, $err, 'the refused path is echoed back');
        $this->assertStringContainsString('no such file', $err, 'the engine reason survives the wrap');
        $this->assertSame('', self::drain($stdout));
    }

    /**
     * gifview-16: a character device is not a file — the is_file() gate
     * ahead of the open refuses it with the engine's own wording, never a
     * blocking read and never a slurp.
     */
    public function testADevicePathIsRefusedByTheIsFileGate(): void
    {
        if (!\file_exists('/dev/null')) {
            $this->markTestSkipped('/dev/null is absent on this host; nothing to refuse.');
        }

        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', '/dev/null'], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString('no such file', $err, 'the engine refusal wording is kept');
        $this->assertStringContainsString('/dev/null', $err);
    }

    /**
     * gifview-16: a FIFO is neither a regular file nor openable for a
     * bounded read — it must die at the same is_file() gate, not block on
     * a writer-less open.
     */
    public function testAFifoIsRefusedByTheIsFileGate(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            $this->markTestSkipped('no posix_mkfifo on this host; pin would be vacuous.');
        }

        $path = \tempnam(sys_get_temp_dir(), 'sc_gifview_fifo_');
        $this->assertIsString($path);
        $this->assertTrue(@unlink($path), 'tempnam file must be removable before mkfifo');
        if (!@posix_mkfifo($path, 0600)) {
            $this->markTestSkipped('posix_mkfifo refused on this host/filesystem.');
        }
        $this->artifacts[] = $path;

        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $path], $stdout, $stderr);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no such file', self::drain($stderr));
    }

    /**
     * The size gate is the BOUNDED READ, not a filesize() promise (gifview-16):
     * the intake must derive at most MAX_INPUT_BYTES + 1 bytes and decide on
     * the length seen — a check-then-read ladder lets a growing file slip
     * past, and a filesize() the host cannot express (32-bit over 2 GiB)
     * used to skip the gate open. Token-pin on the real source: reverting
     * to the old filesize()/readFile() shapes reddens here even when a
     * lucky host makes the behavioural arms agree.
     */
    public function testTheIntakeGatesOnTheBoundedReadNotOnFilesize(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/Cli.php');
        $start = strpos($src, 'private static function decodeFrames(');
        $this->assertIsInt($start, 'decodeFrames() moved or renamed — update the pin');
        $body = substr($src, $start);
        $braceEnd = strpos($body, "\n    }");
        $this->assertIsInt($braceEnd);
        $body = substr($body, 0, $braceEnd);

        $this->assertStringContainsString(
            'stream_get_contents($handle, self::MAX_INPUT_BYTES + 1)',
            $body,
            'the intake lost its bounded read — the cap must ride the read itself',
        );
        $this->assertStringContainsString('strlen($bytes) > self::MAX_INPUT_BYTES', $body,
            'the refusal must decide on the length actually read');
        $this->assertStringNotContainsString('filesize', $body,
            'a filesize() pre-check is the fail-open ladder gifview-16 retired');
        $this->assertStringNotContainsString('Decoder::readFile', $body,
            'readFile() check-then-reads internally — the bounded read belongs here');
        $this->assertStringContainsString("Lang::t('decoder.no_file'", $body,
            'non-regular paths keep the engine is_file() refusal wording');
    }

    public function testAnEmptyFrameListIsRefusedLoudly(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(
            ['candy-gifview', 'empty.gif'],
            $stdout,
            $stderr,
            null,
            static fn (string $p, int $w, int $h): array => [[], null],
        );

        $this->assertSame(1, $exit, 'a zero-frame intake never opens the TUI');
        $err = self::drain($stderr);
        $this->assertStringContainsString('no frames to play', $err);
        $this->assertStringContainsString('empty.gif', $err);
        $this->assertSame('', self::drain($stdout));
    }

    public function testDurationOnASingleFrameAnimationIsRefused(): void
    {
        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $gif, '--duration=2'], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit, 'the engine deadline can never elapse on one frame — refuse instead');
        $this->assertStringContainsString('needs at least two frames', self::drain($stderr));
    }

    public function testOversizedFilesAreRefusedBeforeTheyAreBuffered(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sc_gifview_big_') . '.gif';
        $this->artifacts[] = $path;
        $handle = fopen($path, 'a');
        $this->assertIsResource($handle);
        $this->assertTrue(ftruncate($handle, Cli::MAX_INPUT_BYTES + 1), 'sparse 64 MiB+1 file');
        fclose($handle);

        [$stdout, $stderr] = self::pipes();
        $exit = Cli::main(['candy-gifview', $path], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit, self::drain($stderr));
        $err = self::drain($stderr);
        $this->assertStringContainsString('intake cap', $err);
        $this->assertStringContainsString('could not play', $err);
        $this->assertSame('', self::drain($stdout));
    }

    public function testViewportCellsUsesTheDocumentedFallbackOffATty(): void
    {
        // The escape hatch would legitimately override the probe, so this
        // pin needs the environment silent — capture, clear, restore.
        $savedColumns = \getenv('COLUMNS');
        $savedLines = \getenv('LINES');
        \putenv('COLUMNS');
        \putenv('LINES');

        try {
            [$cellsW, $cellsH] = Cli::viewportCells();

            if (!\is_resource(\STDOUT) || !stream_isatty(STDOUT)) {
                // phpunit/CI runs are piped — the deterministic branch.
                $this->assertSame(Cli::FALLBACK_CELLS_W, $cellsW);
                $this->assertSame(Cli::FALLBACK_CELLS_H, $cellsH);

                return;
            }

            // Interactive run: sized from the real terminal, status line reserved.
            $this->assertGreaterThan(0, $cellsW);
            $this->assertGreaterThan(0, $cellsH);
        } finally {
            \putenv($savedColumns === false ? 'COLUMNS' : "COLUMNS=$savedColumns");
            \putenv($savedLines === false ? 'LINES' : "LINES=$savedLines");
        }
    }

    public function testVersionFlagsPrintCurrentAheadOfTheGdPreflight(): void
    {
        // Outside an archive the answer is CURRENT verbatim — and it must be
        // printed before the capability refusal can possibly fire: even an
        // image-hostile host has to be able to ask for its version.
        foreach (['--version', '-v'] as $flag) {
            [$stdout, $stderr] = self::pipes();
            $exit = Cli::main(['candy-gifview', $flag], $stdout, $stderr);

            $this->assertSame(0, $exit, self::drain($stderr));
            $this->assertSame("candy-gifview 0.1.0\n", self::drain($stdout), $flag);
            $this->assertSame('', self::drain($stderr), $flag);
        }

        // The ordering itself is the contract; on a gd-equipped host the
        // in-process arms above cannot prove precedence, so pin the layout.
        $src = (string) file_get_contents(__DIR__ . '/../src/Cli.php');
        $this->assertLessThan(
            strpos($src, "if (!\\extension_loaded('gd')) {"),
            strpos($src, "token === '--version'"),
            "the --version arm drifted behind the gd preflight — archives must answer it everywhere",
        );
    }

    private function gifFixture(): string
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to decode the fixture GIF.');
        }

        $path = tempnam(sys_get_temp_dir(), 'sc_gifview_cli_') . '.gif';
        $this->artifacts[] = $path;

        $im = imagecreatetruecolor(4, 4);
        imagefill($im, 0, 0, imagecolorallocate($im, 10, 20, 30));
        imagegif($im, $path);
        imagedestroy($im);
        $this->assertGreaterThan(0, filesize($path), 'GD wrote an empty GIF');

        return $path;
    }

    /**
     * Repeat a single-frame GD GIF's frame block n times, prepending a fresh
     * Graphics Control Extension to each copy (GD's imagegif output carries
     * no GCE, so the repeated blocks would otherwise share one delay). The
     * header is 13 bytes plus the global colour table when present; the
     * frame block spans header-end to the final 0x3B trailer.
     */
    private static function assembleGif(string $single, int $n): string
    {
        $flags = ord($single[10]);
        $headerEnd = 13 + (($flags & 0x80) !== 0 ? 3 * (2 << ($flags & 7)) : 0);
        $trailerAt = strrpos($single, ';');
        self::assertIsInt($trailerAt, 'GD output must end its block chain with the 0x3B trailer');

        $block = substr($single, $headerEnd, $trailerAt - $headerEnd);
        $gce = "\x21\xF9\x04\x04" . pack('v', 4) . "\x00\x00";

        return substr($single, 0, $headerEnd) . str_repeat($gce . $block, $n) . "\x3B";
    }

    /** A fixture GIF decoded to exactly $n frames (n=1 is the bare GD file). */
    private function gifFixtureFrames(int $n): string
    {
        $single = $this->gifFixture();
        if ($n === 1) {
            return $single;
        }

        $path = tempnam(sys_get_temp_dir(), 'sc_gifview_multi_') . '.gif';
        $this->artifacts[] = $path;
        file_put_contents($path, self::assembleGif((string) file_get_contents($single), $n));

        return $path;
    }

    /**
     * E-09 seam probe: run main() with the given extra argv through the
     * $play seam and return the wired Player (failing on non-zero exit).
     *
     * @param list<string> $args flags/positions after the script name, the
     *        GIF path placeholder {gif} substituted with the fixture.
     */
    private function wiredPlayer(array $args, int $frames = 1): Player
    {
        $gif = $this->gifFixtureFrames($frames);
        [$stdout, $stderr] = self::pipes();

        $seen = null;
        $exit = Cli::main(
            array_merge(
                ['candy-gifview'],
                array_map(static fn (string $a): string => str_replace('{gif}', $gif, $a), $args),
            ),
            $stdout,
            $stderr,
            static function (Player $player) use (&$seen): int {
                $seen = $player;

                return 0;
            },
        );

        $this->assertSame(0, $exit, self::drain($stderr));

        return $seen;
    }

    public function testE09FpsFlagWiresTheFixedCadence(): void
    {
        $player = $this->wiredPlayer(['{gif}', '--fps=24']);
        $this->assertSame(24.0, $player->fixedFps);
        $this->assertNull($player->maxSeconds);
    }

    public function testE09SpeedMultiplierAnchorsOnTheDecodedNominalRate(): void
    {
        // sugar-animation exposes no per-frame multiplier (only the
        // fixed-cadence seam), so --speed scales the GIF's own nominal fps
        // derived from the decoded frames. Literal-pinned (gifview-009 — the
        // old assert re-implemented nominalFps() inline and could never
        // disagree with it): the bare GD single-frame fixture carries no GCE
        // and decodes at the engine default delay of 10 cs, so
        // nominal = 1 / (10/100) = 10.0 fps, doubled by --speed=2 → 20.0.
        $player = $this->wiredPlayer(['{gif}', '--speed=2']);
        $this->assertSame(20.0, $player->fixedFps);

        // assembleGif stamps every added GCE with delay 4 cs, so the
        // two-frame fixture answers nominal = 2 / ((4+4)/100) = 25.0 fps,
        // doubled → 50.0. A /100 → /1000 mutation in nominalFps() reddens
        // both literals 10x over; the readable constant-comparison failure
        // is the point.
        $player = $this->wiredPlayer(['{gif}', '--speed=2'], 2);
        $this->assertSame(50.0, $player->fixedFps);
    }

    /**
     * gifview-17: the min(Player::MAX_FPS) on the composed rate arm is a
     * live contract, not decoration. Deleting the min() lets a hostile
     * --fps through to the model — this pin reddens on that mutation.
     */
    public function testAStratosphericFpsClampsAtThePlayerCeiling(): void
    {
        $player = $this->wiredPlayer(['{gif}', '--fps=1000000']);
        $this->assertSame(Player::MAX_FPS, $player->fixedFps,
            'the rate-slot clamp is dead — --fps reached the model unbounded');
    }

    public function testTheCeilingClampsTheComposedFpsTimesSpeedPath(): void
    {
        // --fps seeds the rate slot, --speed multiplies it: 10 × 20000
        // overshoots Player::MAX_FPS, and the SAME min() must catch the
        // composed value, not just the direct --fps spelling.
        $player = $this->wiredPlayer(['{gif}', '--fps=10', '--speed=20000']);
        $this->assertSame(Player::MAX_FPS, $player->fixedFps,
            'the composed path escaped the ceiling');
    }

    public function testE09SpeedMaxSaturatesAtThePlayerCeiling(): void
    {
        $player = $this->wiredPlayer(['{gif}', '--speed=max']);
        $this->assertSame(Player::MAX_FPS, $player->fixedFps,
            'the max latch shares the ceiling constant with the clamp arms');
    }

    public function testE09SpeedFpsSuffixIsAnAbsoluteRate(): void
    {
        $player = $this->wiredPlayer(['{gif}', '--speed=5fps']);
        $this->assertSame(5.0, $player->fixedFps);
    }

    public function testE09DurationWiresTheModelDeadline(): void
    {
        // Two frames: --duration on a single-frame file is a loud refusal
        // (the engine deadline can never elapse), not a wiring question.
        $player = $this->wiredPlayer(['{gif}', '--duration=3.5'], 2);
        $this->assertSame(3.5, $player->maxSeconds);
        $this->assertNull($player->fixedFps, 'duration alone keeps the GIF cadence');
    }

    public function testE09FlagsAndPositionalsMixInAnyOrder(): void
    {
        $player = $this->wiredPlayer(['--fps=10', '--duration=2', '{gif}', 'density'], 2);
        $this->assertSame(10.0, $player->fixedFps);
        $this->assertSame(2.0, $player->maxSeconds);
        $this->assertSame(Renderer::PRESET_DENSITY, $player->preset);
    }

    /** @return array<string, array{string, string}> */
    // The cadence arg is the PollingWatcher backoff closure. Called
    // at wiring time (the wiring tick is a pure baseline, so the quiet streak
    // is still zero) it answers the attempt-1 delay: the FLOOR.
    public function testWatchIntervalWiresThePlayerCadence(): void
    {
        $this->assertSame(0.5, ($this->wiredPlayer(['{gif}', '--watch', '--watch-interval=0.5'])->watchInterval)());

        // Order is irrelevant: the parse collects, the post-loop guard only
        // checks the pairing — a cadence token before --watch is legal.
        $this->assertSame(2.0, ($this->wiredPlayer(['{gif}', '--watch-interval=2', '--watch'])->watchInterval)());

        // Bare --watch rides the WATCH_POLL const as its floor; quiet
        // probes double it toward the 1 s ceiling.
        $this->assertSame(Player::WATCH_POLL_SECONDS, ($this->wiredPlayer(['{gif}', '--watch'])->watchInterval)());
    }

    public function testWatchIntervalWithoutWatchIsRefusedLoudly(): void
    {
        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $gif, '--watch-interval=0.5'], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--watch-interval needs --watch', self::drain($stderr));
        $this->assertSame('', self::drain($stdout), 'refusals never write to stdout');
    }

    public static function refusalCases(): array
    {
        return [
            'unknown flag'  => ['--bogus=now', 'unknown option'],
            'zero fps'      => ['--fps=0', 'invalid value'],
            'word speed'    => ['--speed=lots', 'invalid value'],
            'empty value'   => ['--duration=', 'invalid value'],
            'negative time' => ['--duration=-2', 'invalid value'],
            // gifview-18: the bare flags' `=`-form with an EMPTY value is a
            // value-claim too — the old hole let `--watch=` silently arm the
            // watcher (exit 0 through the play seam). It refuses like every
            // other `=`-form now; flipping the guard back reddens these.
            'watch armed by empty value' => ['--watch=', 'takes no value'],
            'paused armed by empty value' => ['--paused=', 'takes no value'],
            // --watch-interval shares the value-taking refusal grammar
            // (bare and `=`-empty forms ride the shared gate).
            'zero interval' => ['--watch-interval=0', 'invalid value'],
            'negative interval' => ['--watch-interval=-2', 'invalid value'],
            'word interval' => ['--watch-interval=soon', 'invalid value'],
            'empty interval' => ['--watch-interval=', 'invalid value'],
            'bare interval' => ['--watch-interval', 'invalid value'],
        ];
    }

    #[DataProvider('refusalCases')]
    public function testE09RefusalsExitOneWithTheNamedComplaintOnStderr(string $flag, string $needle): void
    {
        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $gif, $flag], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString($needle, self::drain($stderr));
        $this->assertSame('', self::drain($stdout), 'refusals never write to stdout');
    }

    public function testE09ThirdPositionalIsRefused(): void
    {
        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(['candy-gifview', $gif, 'density', 'wat'], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('unexpected argument', self::drain($stderr));
    }

    public function testE09NoFlagsLeaveThePlayerUntouched(): void
    {
        $player = $this->wiredPlayer(['{gif}']);
        $this->assertNull($player->fixedFps);
        $this->assertNull($player->maxSeconds);
    }

    /**
     * The outer belt constant is a documented promise: the README "Limits"
     * section names 4096 and the whole animation is materialised below it.
     * The engine window (Decoder::MAX_FRAMES) truncates long files before
     * this belt can fire — the truncation pin below proves the honest
     * end-to-end shape.
     */
    public function testTheFrameCeilingIsTheDocumentedConstant(): void
    {
        $this->assertSame(4_096, Cli::MAX_FRAMES);
    }

    /**
     * The byte-guard ceiling is a documented promise: the README "Limits"
     * section quotes `Cli::MAX_INPUT_BYTES` as 64 MiB. Pin the value and the
     * quote together so either side drifting alone goes red here — change
     * both, or neither.
     */
    public function testTheInputByteCeilingIsTheDocumentedConstant(): void
    {
        $this->assertSame(
            64 * 1024 * 1024,
            Cli::MAX_INPUT_BYTES,
            'The README "Limits" quotes 64 MiB for this constant — change both, or neither.'
        );
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        $this->assertStringContainsString('(`Cli::MAX_INPUT_BYTES`, 64 MiB)', $readme);
    }

    /**
     * The resident-cell ceiling is likewise a documented promise: the README
     * "Limits" section names `Cli::MAX_RESIDENT_CELLS` and quotes "6 million
     * frame cells" (the two wrap across lines in the sentence, so pin them as
     * separate fragments). Change both, or neither.
     */
    public function testTheResidentCellCeilingIsTheDocumentedConstant(): void
    {
        $this->assertSame(
            6_000_000,
            Cli::MAX_RESIDENT_CELLS,
            'The README "Limits" quotes 6 million frame cells for this constant — change both, or neither.'
        );
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        $this->assertStringContainsString('(`Cli::MAX_RESIDENT_CELLS`', $readme);
        $this->assertStringContainsString('6 million frame cells', $readme);
    }

    /**
     * The inner total-cell gate belongs to sugar-animation: the README quotes
     * the symbol and relays its refusal wording honestly, but this repository
     * must not own the value. Pin the DOCUMENTED status — the constant still
     * exists upstream and the README still names it — and nothing more. The
     * value assertions live in the animation library's own suite, so a
     * re-value there only surfaces here if the README quote is left stale.
     */
    public function testTheEngineTotalCellGateIsDocumentedNotRepinned(): void
    {
        $this->assertTrue(
            (new \ReflectionClass(Decoder::class))->hasConstant('MAX_TOTAL_CELLS'),
            'sugar-animation must keep shipping the total-cell gate the README quotes.'
        );
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        $this->assertStringContainsString('(`Decoder::MAX_TOTAL_CELLS`)', $readme);
    }

    /**
     * refuseOverCaps() refuses one frame past the cap on the materialised
     * walk. Driven directly with lists: the cap logic is value-generic,
     * only the count matters. (The one-pass meta decode hands the intake a
     * list, not a generator — candy-gifview-STEP-36.)
     */
    public function testRefuseOverCapsRefusesOneFramePastTheCap(): void
    {
        $check = new \ReflectionMethod(Cli::class, 'refuseOverCaps');
        $check->setAccessible(true);

        $five = array_fill(0, 5, new \stdClass());

        $this->assertCount(5, $check->invoke(null, $five, 5, 16), 'at the cap the walk succeeds');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('exceeds the 4-frame intake cap');
        $check->invoke(null, $five, 4, 16);
    }

    /**
     * The resident-memory gate is frames × viewport cells, refused
     * fail-loud on the materialised walk: five frames at 1,000 cells pass
     * the budget's line, five at 3M cells cross it and the walk is refused.
     */
    public function testRefuseOverCapsEnforcesTheResidentCellBudget(): void
    {
        $check = new \ReflectionMethod(Cli::class, 'refuseOverCaps');
        $check->setAccessible(true);

        $five = array_fill(0, 5, new \stdClass());

        $this->assertCount(5, $check->invoke(null, $five, 10, 1_000), 'a small grid never trips the budget');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('resident budget');
        $check->invoke(null, $five, 10, 3_000_000);
    }

    /**
     * End-to-end shape of the engine window: a 257-frame GIF plays its
     * first Decoder::MAX_FRAMES frames and the viewer says so on stderr —
     * the truncation is disclosed, never silent.
     */
    public function testTheEngineWindowTruncatesWithAnHonestNotice(): void
    {
        $gif = $this->gifFixtureFrames(257);
        [$stdout, $stderr] = self::pipes();

        $seen = null;
        $exit = Cli::main(['candy-gifview', $gif], $stdout, $stderr,
            static function (Player $player) use (&$seen): int {
                $seen = $player;

                return 0;
            });

        $this->assertSame(0, $exit, self::drain($stderr));
        $this->assertCount(Decoder::MAX_FRAMES, $seen->frames);
        $this->assertStringContainsString('showing the first 256 frames', self::drain($stderr));
        $this->assertSame('', self::drain($stdout));
    }

    /**
     * --paused starts the Player frozen (Space steps it by hand); the
     * default stays running, and a value with the bare flag refuses.
     */
    public function testPausedWiresThePlayerAndRefusesAValue(): void
    {
        $this->assertTrue($this->wiredPlayer(['{gif}', '--paused'])->paused);
        $this->assertFalse($this->wiredPlayer(['{gif}'])->paused, 'default is playing');

        $gif = $this->gifFixture();
        [$stdout, $stderr] = self::pipes();
        $exit = Cli::main(['candy-gifview', $gif, '--paused=5'], $stdout, $stderr,
            static fn (Player $p): int => 0);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--paused takes no value', self::drain($stderr));
    }

    /**
     * Structural pins for the two launch-path affordances that cannot be
     * driven in-process (the real Program loop): the loading line is keyed
     * and emitted, and a signal stop re-encodes as the shell idiom 128+N.
     */
    public function testTheLaunchPathCarriesTheLoadingLineAndSignalExit(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/Cli.php');

        $this->assertStringContainsString("\$program->stopSignal()", $src);
        $this->assertStringContainsString('128 + $signal', $src);
        $this->assertStringContainsString("Lang::t('cli.decoding'", $src);
        $this->assertStringContainsString("Lang::t('cli.truncated'", $src);
    }

    /**
     * Security m11: a raw \Error escaping the hand-rolled GIF walk (the
     * Decoder's documented contract is RuntimeException, but the walk is
     * byte-driven) must exit 1 with the message on stderr, not fatal
     * mid-launch. The $decode seam is the throwing fixture.
     */
    public function testRawErrorFromTheIntakeExitsOneLoudly(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(
            ['candy-gifview', 'synthetic.gif'],
            $stdout,
            $stderr,
            null,
            static fn (string $p, int $w, int $h): array => throw new \Error('simulated walk failure'),
        );

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('simulated walk failure', self::drain($stderr));
        $this->assertSame('', self::drain($stdout));
    }

    /**
     * gifview-006/007: the loop-count audit rides the intake, so the exact
     * RuntimeException('not a GIF') shape that Decoder::loopCount throws for
     * bytes shorter than 13 or with a non-GIF signature is rescued through
     * the same exit-1 channel as decode failures — one localized line, never
     * a raw stack trace. (Before the fix this throw ran in main(), OUTSIDE
     * any catch: measured exit 255 with the library string as final word.)
     */
    public function testNotAGifThrowFromTheAuditedIntakeExitsOneLoudly(): void
    {
        [$stdout, $stderr] = self::pipes();

        $exit = Cli::main(
            ['candy-gifview', 'junk.bin'],
            $stdout,
            $stderr,
            static fn (Player $p): int => self::fail('the play seam must never run after an intake throw'),
            static fn (string $p, int $w, int $h): array => throw new \RuntimeException('sugar-animation: not a GIF'),
        );

        $this->assertSame(1, $exit);
        $err = self::drain($stderr);
        $this->assertStringContainsString('could not play', $err, 'the CLI speaks in its own brand');
        $this->assertStringContainsString('not a GIF', $err, 'the audit reason survives the wrap');
        $this->assertSame(1, substr_count($err, "\n"), 'exactly one line — no stack trace relay');
        $this->assertStringNotContainsString('stack trace', strtolower($err));
        $this->assertSame('', self::drain($stdout));
    }

    /**
     * Structural laws behind gifview-007 and its STEP-36 one-walk rider:
     * the raw intake bytes are a secret of decodeFrames() alone, and main()
     * must bind withLoops() from the audited tuple and never hold a $bytes
     * reference — otherwise a forever-looping animation parks up to
     * MAX_INPUT_BYTES of dead RAM again. The loop count is no longer a
     * second walk of those bytes at all: Decoder::loopCount() keeps ZERO
     * call sites here, and the one-pass meta decode exactly one — a
     * re-appearing loopCount() site would re-open the two-walk ritual
     * candy-gifview-STEP-36 retired.
     */
    public function testTheAuditedTupleReleasesTheRawBytes(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/Cli.php');

        $this->assertSame(
            0,
            substr_count($src, 'Decoder::loopCount('),
            'the loop count rides the single meta walk — a re-appearing loopCount() call site pays a second walk of the buffer',
        );
        $this->assertSame(
            1,
            substr_count($src, 'Decoder::decodeBytesWithMeta('),
            'the intake answers frames and loop policy from exactly one meta walk',
        );

        $mainStart = strpos($src, 'public static function main(');
        $mainEnd = strpos($src, "\n    /**", $mainStart);
        self::assertIsInt($mainStart);
        self::assertIsInt($mainEnd);
        $main = substr($src, $mainStart, $mainEnd - $mainStart);

        $this->assertStringNotContainsString('$bytes', $main, 'raw intake bytes must die at the tuple destructure');
        $this->assertStringContainsString('[$frames, $loops] = $decode(', $main, 'main consumes the audited tuple');
        $this->assertStringContainsString('$player->withLoops($loops)', $main, 'the loops bind from the tuple, not from bytes');
    }

    /**
     * Structural pin for the rescue-catch widening: both decode sites catch
     * \Throwable, and a re-narrowed `catch (\RuntimeException` anywhere in
     * the front end reddens this fail-loud.
     */
    public function testBothDecodeRescueCatchesStayWidenedToThrowable(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/Cli.php');

        $this->assertStringNotContainsString(
            'catch (\RuntimeException',
            $src,
            'a narrow catch re-lets a raw \Error escape the launch/watch path',
        );
        $this->assertSame(
            3,
            substr_count($src, 'catch (\Throwable'),
            'the launch rescue, the watch-reload rescue, and the viewport probe belt'
                . ' are the three sites that must catch \Throwable',
        );
    }
}

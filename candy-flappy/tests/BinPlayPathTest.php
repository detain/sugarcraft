<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Tripwires on the bin's play-path tail (flappy-70 onward). The bin is the
 * one file whose regressions are invisible to every other suite: it is not
 * autoloaded by any Model test. flappy-29 (finding -032) established this
 * file as the deterministic source-pin seam — the repo precedent from the
 * renderer source-pin tests — instead of a full-pty play smoke, which the
 * finding itself lists as a follow-up candidate.
 *
 * STEP-39 (flappy-039 / TEST-002): the signal-death leg became a BEHAVIOUR
 * pin — the bin is drivable headless into a pipe through the documented
 * force rung, so its 128+signo exit law can be measured, not just
 * text-scanned (mutation receipt: dead-branched guard `if (false &&
 * $signal !== null)` kept the pinned bytes while the run exited 0, and the
 * source-scan stayed green at base). The remaining legs stay honest
 * source-scans: the ack gate and the migration order cannot be reached
 * deterministically headless until the flappy-29 follow-up full-pty play
 * smoke lands, and that follow-up is what keeps them here.
 */
final class BinPlayPathTest extends TestCase
{
    private const BIN = __DIR__ . '/../bin/candy-flappy';
    private const EXAMPLE = __DIR__ . '/../examples/play.php';

    public function testTheSettledNewBestGetsAPlainAck(): void
    {
        // flappy-70 (finding -070): a settling quit banks the record but
        // tears the alt screen down in the same tick — the exit site must
        // state the result in plain text after the restore.
        $src = (string) file_get_contents(self::BIN);

        // The settle leg captures the returned model: the banked run's
        // new-record flag is what the ack reads.
        self::assertStringContainsString('$final = $final->settleOnExit();', $src);
        // The ack itself, brand-prefixed like every other CLI line — the
        // brand now rides inside the bin.new_best value (STEP-17: the ack is
        // catalogued, so the pin anchors on the call, not the English bytes).
        self::assertStringContainsString("Lang::t('bin.new_best', ['score' => \$final->score])", $src);
        // Gate law: a crashed board keeps its in-band banner silent-out; the
        // ack is for clean settling exits only.
        self::assertMatchesRegularExpression(
            '/\$final->newRecord && \$final->crashed === false/',
            $src,
            'the ack must stay gated on a non-crashed new record',
        );
        // Order law: the ack prints before the signal-death exit leg, so a
        // Ctrl+C that banked still says so before 128+signo closes the run.
        self::assertLessThan(
            (int) strpos($src, '$program->stopSignal()'),
            (int) strpos($src, "'bin.new_best'"),
            'the ack must precede the signal exit leg',
        );
    }

    public function testASignalDeathExitsConventionallyNotCleanly(): void
    {
        // flappy-29 (finding -032): a run stopped by a signal must leave the
        // shell through 128+signo, the conventional shape, never a bare
        // exit 0 that would hide the death. STEP-39 (flappy-039 / TEST-002)
        // turns the text pin into a behaviour pin: the bin is drivable
        // headless into a pipe through the documented CLICOLOR_FORCE rung
        // (the same door BinNoTtyPreflightTest uses), so the exit code can
        // be measured. Mutation receipt: dead-branching the guard
        // (`if (false && $signal !== null)`) kept the old two string pins
        // green while a SIGINT run exited 0 — the text never had teeth.
        // The legs that stay source-scans (the new-best ack gate, the
        // migration order) are the ones the flappy-29 follow-up full-pty
        // play smoke would reach deterministically; until it lands they
        // remain honest scans, not behaviour claims.
        if (trim((string) shell_exec(PHP_BINARY . ' -r ' . escapeshellarg('echo extension_loaded("pcntl") ? "y" : "n";'))) !== 'y') {
            self::markTestSkipped('without pcntl the child cannot catch SIGINT — the 128+signo leg never runs');
        }

        $home = sys_get_temp_dir() . '/flappy-signal-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($home, 0o700, true), 'fixture HOME must be creatable');
        $proc = proc_open(
            [PHP_BINARY, self::BIN],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            [
                'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
                'HOME' => $home,
                'TERM' => 'xterm-256color',
                // The documented force rung: play into the pipe on purpose,
                // past the -01 stdout preflight, so the run reaches Program.
                'CLICOLOR_FORCE' => '1',
            ],
        );
        self::assertIsResource($proc, 'the bin must be launchable');
        stream_set_blocking($pipes[1], false);

        // Wait for the first painted frame before signalling: a death
        // during boot would not exercise the run()'s-return tail at all.
        $deadline = microtime(true) + 10.0;
        $painted = '';
        while (microtime(true) < $deadline) {
            $painted .= (string) fread($pipes[1], 65536);
            if ($painted !== '') {
                break;
            }
            usleep(20000);
        }
        self::assertNotSame('', $painted, 'the forced run must reach its first frame before the signal');

        proc_terminate($proc, 2); // SIGINT
        fclose($pipes[0]);
        while (microtime(true) < $deadline && (proc_get_status($proc)['running'] ?? false)) {
            // Keep draining while it tears down: a full stdout pipe could
            // otherwise stall the restore leg.
            fread($pipes[1], 65536);
            usleep(20000);
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        self::assertSame(
            128 + 2,
            $exit,
            'a SIGINT-killed run must exit 130, not 0. stdout=' . strlen($stdout) . ' bytes, stderr=[' . $stderr . ']',
        );

        // Sweep the fixture HOME the settle tail may have written to.
        foreach (glob($home . '/.candy-flappy/*') ?: [] as $deep) {
            @unlink($deep);
        }
        @rmdir($home . '/.candy-flappy');
        @rmdir($home);
    }

    public function testTheLegacyMigrationRunsBeforeTheFirstGame(): void
    {
        // flappy-29: the rename migration (flappy-02's side leg) must
        // precede construction, or the first launch on a renamed machine
        // would write fresh scores where the old dir still stands.
        $src = (string) file_get_contents(self::BIN);

        self::assertStringContainsString('LegacyPaths::migrate(', $src);
        self::assertLessThan(
            (int) strpos($src, 'Game::start()'),
            (int) strpos($src, 'LegacyPaths::migrate('),
            'migration must run before the first Game exists',
        );
    }

    public function testThePipedStdoutPreflightIsStreamBased(): void
    {
        // flappy-29: post-01 the TTY question is answered by stream_isatty
        // on the actual STDOUT stream (posix_isatty can disagree with the
        // C runtime on redirected streams); the refusal seam depends on it.
        $src = (string) file_get_contents(self::BIN);

        self::assertStringContainsString('stream_isatty(STDOUT)', $src);
    }

    public function testTheExampleThreadsTheUsersKeyTableLikeTheBin(): void
    {
        // candy-flappy-STEP-15 (finding -017): the example used to boot
        // Game::start() with no bindings, so a rebound keys.json silently
        // changed the bin but not the example — the same file, two answers.
        // Pin the example legs of that parity seam: the warn-and-fallback
        // load (RuntimeException, per the STEP-06/07 loader ruling) and the
        // bindings riding into Game::start().
        $src = (string) file_get_contents(self::EXAMPLE);

        self::assertStringContainsString('Keymap::load($keySlot, Keymap::table())', $src);
        self::assertStringContainsString('catch (\RuntimeException $e)', $src);
        self::assertStringContainsString("Lang::t('bin.keys_ignored'", $src);
        self::assertStringContainsString('Game::start(bindings: $bindings)', $src);
        // Order law (shared with the bin): the load must precede the first
        // Game, or the shipped table would win the race. The needle is the
        // call form, not `Game::start(` — the comment above the load names
        // the fail-closed throw and would match first.
        self::assertLessThan(
            (int) strpos($src, 'Game::start(bindings:'),
            (int) strpos($src, 'Keymap::load('),
            'the key table must load before the first Game exists',
        );
    }
}

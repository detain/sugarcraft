<?php

declare(strict_types=1);

namespace SugarCraft\Tools\Tests;

require_once __DIR__ . '/_bootstrap.php';

use PHPUnit\Framework\TestCase;

/**
 * The guard for `scripts/paratest-worker-prelude.php`, the auto_prepend_file
 * `paratest.sh` lands on every ParaTest worker so the worker loop reads its
 * commands through a private handle on fd 0 and re-asserts blocking mode
 * before every read — the fix for suites whose tests flip STDIN non-blocking
 * or whose bootstrap closes it, which under the stock wrapper end a worker
 * with "Exit Code: 0(OK)" blamed on the NEXT file in the queue.
 *
 * WHY THIS ARM EXISTED AT ALL. Before this file the prelude had zero
 * behavioral coverage anywhere: strip the `stream_set_blocking()` line or the
 * private-handle line and every suite still went green — until the day a
 * real test mangled fd 0 again and the failure resurfaced as the exact
 * misattributed WorkerCrashedException the prelude exists to prevent. The
 * ScriptsShellHygieneTest roster row for paratest.sh used to imply a guard
 * that only drove paratest-conservation.php; this file is the missing pin.
 *
 * THE FIXTURE VENDOR IS FAKE ON PURPOSE, and that is not a shortcut — it is
 * what makes the hazards deterministic. The prelude needs only three symbols
 * from brianium/paratest 7.4.x (Composer\InstalledVersions, and the
 * WrapperRunner ApplicationForWrapperWorker / WrapperWorker pair); a stub
 * autoload standing where the candidate search looks (three levels over the
 * wrapper's bin dir) supplies them, and its runTest() reproduces the two
 * fd-0 hazards — O_NONBLOCK and fclose(STDIN) — at the exact moment the real
 * tests did. The tools-guards job runs these files with a phpunit PHAR and
 * NO lib vendor at all, so a drive against the real paratest classes could
 * never run there; the byte-exact protocol (one path per line in, one status
 * byte per dispatch out, "EXIT\n" sentinel, constructor wiring) lives in the
 * prelude's own bytes, and the stub pins it everywhere. What the stub cannot
 * certify — that real 7.4.9 declares these symbols with this shape — is the
 * prelude's own version refusal, pinned below.
 *
 * @internal
 */
final class ParatestWorkerPreludeTest extends TestCase
{
    use TmpTree;

    /** @var list<string> */
    private const ARGV = ['phpunit', '--no-configuration', '--do-not-cache-result', '--no-logging', '--no-coverage', '--no-output'];

    protected function setUp(): void
    {
        $this->tmpDir = $this->makeTmpTree('paratest_prelude_');
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '') {
            $this->removeDir($this->tmpDir);
        }
    }

    public function testThePreludeIsInertInAnyOtherPhpProcess(): void
    {
        // The paratest PARENT and every test's own `php` child load this file
        // too (it is a repo-wide auto_prepend candidate); only the wrapper
        // may run the loop. If the guard at the top of the prelude is dropped,
        // the loop starts here and this output changes or the child dies.
        $inline = $this->execPrelude(['-r', 'echo "ran";']);
        $this->assertSame(0, $inline['exit'], 'output: ' . $inline['out']);
        $this->assertSame('ran', $inline['out'], 'a plain -r child must see the prelude return at once');

        $plain = $this->tmpDir . '/plain.php';
        \file_put_contents($plain, "<?php\necho \"ran-plain\";\n");
        $script = $this->execPrelude([$plain]);
        $this->assertSame(0, $script['exit'], 'output: ' . $script['out']);
        $this->assertSame('ran-plain', $script['out'], 'a script not named phpunit-wrapper.php must run untouched');
    }

    public function testTheWorkerLoopSurvivesTestsThatMangleStdin(): void
    {
        $vb = $this->fakeVendor();
        // Command one flips fd 0 non-blocking, command two closes the STDIN
        // handle — the two documented breakers, back to back. The reads
        // between them go through the private handle with blocking re-asserted.
        $run = $this->driveWorker($vb, ["NONBLOCK\n", "CLOSESTDIN\n", "EXIT\n"]);

        $this->assertSame(0, $run['exit'], 'stderr: ' . $run['stderr']);
        $this->assertSame(
            '00',
            $run['status'],
            'both commands must dispatch: without the blocking re-assert the read after NONBLOCK '
            . 'returns false on the empty pipe and the worker exits 0 with one byte; without the '
            . 'private handle the read after CLOSESTDIN fails the same way',
        );
        $this->assertSame("NONBLOCK\nCLOSESTDIN\nEND\n", $run['calls'], 'trim("\\n") and the EXIT sentinel end the loop');
        $this->assertStringNotContainsString('STOCK-WRAPPER-RAN', $run['stderr'], 'the prelude replaces the wrapper body, it does not run before it');

        $ctor = \json_decode($run['ctor'], true);
        $this->assertIsArray($ctor);
        $this->assertSame(self::ARGV, $ctor['argv'], 'the unserialized phpunit-argv reaches the application positionally');
        $this->assertSame($run['progressPath'], $ctor['progress']);
        $this->assertSame($run['unexpectedPath'], $ctor['unexpected']);
        $this->assertSame($run['testresultPath'], $ctor['testresult']);
        $this->assertNull($ctor['teamcity']);
        $this->assertNull($ctor['testdox']);
        $this->assertFalse($ctor['color']);
        $this->assertNull($ctor['columns']);
    }

    public function testEachCommandYieldsExactlyOneStatusByteAndEofEndsTheLoop(): void
    {
        $vb = $this->fakeVendor();
        $run = $this->driveWorker($vb, ["PASS\n", "FAIL\n", "EXIT\n"]);
        $this->assertSame(0, $run['exit'], 'stderr: ' . $run['stderr']);
        $this->assertSame(
            '01',
            $run['status'],
            'the parent counts the status file SIZE against dispatched files and reads each byte as '
            . 'the exit code — one byte per command, value = that run\'s code',
        );
        $this->assertSame("PASS\nFAIL\nEND\n", $run['calls']);

        $vbEof = $this->fakeVendor();
        $eof = $this->driveWorker($vbEof, ["PASS\n"]); // stdin closes with no EXIT sentinel
        $this->assertSame(0, $eof['exit'], 'stderr: ' . $eof['stderr']);
        $this->assertSame('0', $eof['status'], 'EOF on the command pipe is a clean end, not a crash');
        $this->assertSame("PASS\nEND\n", $eof['calls'], 'the end() flush runs on the EOF path too');
    }

    public function testAWorkerThatRunsOutOfMemoryNamesTheFileAndWhatItHeldBefore(): void
    {
        $run = $this->driveWorker($this->fakeVendor(), ["PASS\n", "FILLMEMORY\n"]);
        $this->assertSame(255, $run['exit']);
        $this->assertSame('0', $run['status']);
        $this->assertMatchesRegularExpression('/died in FILLMEMORY; this worker held \d+ MB before that file/', $run['stderr']);

        $well = $this->driveWorker($this->fakeVendor(), ["PASS\n", "EXIT\n"]);
        $this->assertStringNotContainsString('died in', $well['stderr']);
    }

    public function testItRefusesAForeignParatestVersionAndAnUnwritableStatusFile(): void
    {
        $vb8 = $this->fakeVendor('8.0.0');
        $foreign = $this->execPrelude([
            $vb8 . '/vendor/brianium/paratest/bin/phpunit-wrapper.php',
            '--status-file=' . $this->tmpDir . '/s8',
        ]);
        $this->assertSame(1, $foreign['exit'], 'output: ' . $foreign['out']);
        $this->assertStringContainsString('written for brianium/paratest 7.4.x, found 8.0.0', $foreign['out'], 'the prelude refuses to guess against an API it does not mirror');

        $vb = $this->fakeVendor();
        $unwritable = $this->execPrelude([
            $vb . '/vendor/brianium/paratest/bin/phpunit-wrapper.php',
            '--status-file=' . $this->tmpDir . '/absent-dir/status',
        ]);
        $this->assertSame(1, $unwritable['exit'], 'output: ' . $unwritable['out']);
        $this->assertStringContainsString('cannot open the status file', $unwritable['out']);
    }

    // -----------------------------------------------------------------
    // Instruments
    // -----------------------------------------------------------------

    /**
     * A throwaway `vendor/` shaped so the prelude's autoloader candidate
     * search lands on it, carrying the three paratest symbols the prelude
     * touches. Each call builds a FRESH tree: the stub appends its call log
     * inside the vendor dir, so drives must not share one.
     */
    private function fakeVendor(string $paratestVersion = '7.4.9.0'): string
    {
        $vb = $this->tmpDir . '/vb-' . \bin2hex(\random_bytes(4));
        \mkdir($vb . '/vendor/brianium/paratest/bin', 0777, true);
        \file_put_contents($vb . '/vendor/autoload.php', \str_replace(
            '@VERSION@',
            $paratestVersion,
            <<<'PHP'
                <?php
                namespace Composer {
                    class InstalledVersions
                    {
                        public static function getVersion(string $package): ?string
                        {
                            return '@VERSION@';
                        }
                    }
                }
                namespace ParaTest\WrapperRunner {
                    class WrapperWorker
                    {
                        public const COMMAND_EXIT = "EXIT\n";
                    }
                    class ApplicationForWrapperWorker
                    {
                        public function __construct($argv, $progress, $unexpected, $testresult, $teamcity, $testdox, $color, $columns)
                        {
                            \file_put_contents(__DIR__ . '/ctor.json', \json_encode(\compact('argv', 'progress', 'unexpected', 'testresult', 'teamcity', 'testdox', 'color', 'columns')));
                        }

                        public function runTest(string $path): int
                        {
                            \file_put_contents(__DIR__ . '/calls.log', $path . "\n", \FILE_APPEND);
                            if (\str_contains($path, 'NONBLOCK')) {
                                \stream_set_blocking(\STDIN, false);
                            }
                            if (\str_contains($path, 'CLOSESTDIN')) {
                                \fclose(\STDIN);
                            }
                            if (\str_contains($path, 'FILLMEMORY')) {
                                \ini_set('memory_limit', '16M');
                                \str_repeat('x', 32 << 20);
                            }

                            return \str_contains($path, 'FAIL') ? 1 : 0;
                        }

                        public function end(): void
                        {
                            \file_put_contents(__DIR__ . '/calls.log', "END\n", \FILE_APPEND);
                        }
                    }
                }
                PHP,
        ));
        \file_put_contents($vb . '/vendor/brianium/paratest/bin/phpunit-wrapper.php', "<?php\n\\fwrite(\\STDERR, \"STOCK-WRAPPER-RAN\\n\");\n");

        return $vb;
    }

    /**
     * Drive one worker through the real prelude: spawn it, feed the command
     * lines one at a time, and wait for each dispatch's status byte before
     * writing the next — the parent's own pacing, which is what leaves the
     * pipe empty (and the O_NONBLOCK hazard live) between commands.
     *
     * @param list<string> $writes
     *
     * @return array{exit: int, stderr: string, status: string, calls: string, ctor: string, progressPath: string, unexpectedPath: string, testresultPath: string}
     */
    private function driveWorker(string $vb, array $writes): array
    {
        $io = $this->tmpDir . '/io-' . \bin2hex(\random_bytes(4));
        \mkdir($io, 0777, true);
        $status = $io . '/status';
        $cmd = [
            \PHP_BINARY,
            '-d', 'auto_prepend_file=' . \dirname(__DIR__, 2) . '/scripts/paratest-worker-prelude.php',
            $vb . '/vendor/brianium/paratest/bin/phpunit-wrapper.php',
            '--status-file=' . $status,
            '--progress-file=' . $io . '/progress',
            '--unexpected-output-file=' . $io . '/unexpected',
            '--testresult-file=' . $io . '/testresult',
            '--phpunit-argv=' . \serialize(self::ARGV),
        ];
        $pipes = [];
        $proc = \proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $io);
        $this->assertIsResource($proc);
        $dispatched = 0;
        foreach ($writes as $line) {
            \fwrite($pipes[0], $line);
            if ($line !== "EXIT\n") {
                $dispatched++;
                $this->awaitStatusBytes($status, $dispatched, $proc);
            }
        }
        \fclose($pipes[0]);
        \fclose($pipes[1]);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[2]);
        $exit = \proc_close($proc);

        return [
            'exit' => $exit,
            'stderr' => $stderr,
            'status' => \is_file($status) ? (string) \file_get_contents($status) : '',
            'calls' => \is_file($vb . '/vendor/calls.log') ? (string) \file_get_contents($vb . '/vendor/calls.log') : '',
            'ctor' => \is_file($vb . '/vendor/ctor.json') ? (string) \file_get_contents($vb . '/vendor/ctor.json') : '',
            'progressPath' => $io . '/progress',
            'unexpectedPath' => $io . '/unexpected',
            'testresultPath' => $io . '/testresult',
        ];
    }

    /**
     * @param resource $proc
     */
    private function awaitStatusBytes(string $status, int $n, $proc): void
    {
        $deadline = \microtime(true) + 20.0;
        while (\microtime(true) < $deadline) {
            if (\is_file($status)) {
                \clearstatcache(true, $status);
                if (\filesize($status) >= $n) {
                    return;
                }
            }
            if (!\proc_get_status($proc)['running']) {
                return; // an early death surfaces as the short status bytes, asserted by the caller
            }
            \usleep(2000);
        }
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit: int, out: string}
     */
    private function execPrelude(array $args): array
    {
        $cmd = \escapeshellarg(\PHP_BINARY)
            . ' -d auto_prepend_file=' . \escapeshellarg(\dirname(__DIR__, 2) . '/scripts/paratest-worker-prelude.php')
            . ' ' . \implode(' ', \array_map('escapeshellarg', $args)) . ' < /dev/null 2>&1';
        $lines = [];
        $exitCode = 0;
        \exec($cmd, $lines, $exitCode);

        return ['exit' => $exitCode, 'out' => \implode("\n", $lines)];
    }
}

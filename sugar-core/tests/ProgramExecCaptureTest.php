<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Lang;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Recorder;
use SugarCraft\Core\Renderer;
use SugarCraft\Core\Util\Proc\WindowsPipes;
use SugarCraft\Core\Writer;

/**
 * A model with no behaviour of its own — the exec-capture and recorder
 * wiring under test never reaches into it.
 */
final class ExecCaptureNullModel implements Model
{
    use \SugarCraft\Core\SubscriptionCapable;

    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * @return array{0:Model, 1:?Cmd}
     */
    public function update(Msg $msg): array
    {
        return [$this, null];
    }

    public function view(): string
    {
        return 'exec-capture';
    }
}

/**
 * sc-06 / sugar-core-002 + sugar-core-018: the exec capture loop carries a
 * per-stream byte cap, a wall deadline, and a transient-select retry in ONE
 * loop shape; both write twins treat stream_select() failure as transient
 * and record FLUSHED bytes only.
 *
 * The private legs are driven through reflection deliberately: the deadline
 * and cap are injectable parameters so the proof is bounded-time on the
 * real kernel machinery (pipes, socketpairs) rather than mocked streams —
 * flushed-byte truth is measured against what the kernel actually accepted.
 */
final class ProgramExecCaptureTest extends TestCase
{
    /**
     * @param list<mixed> $args
     */
    private function invokeStatic(string $class, string $method, array $args): mixed
    {
        $m = new \ReflectionMethod($class, $method);
        $m->setAccessible(true);
        return $m->invokeArgs(null, $args);
    }

    /**
     * @return array{0:resource, 1:resource, 2:resource, 3:resource} proc, stdout, stderr, (stdout pipe mirror handled by drain)
     */
    private function spawn(array $argv): array
    {
        $proc = proc_open(
            $argv,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc);
        $this->assertIsResource($pipes[1]);
        $this->assertIsResource($pipes[2]);
        return [$proc, $pipes[1], $pipes[2]];
    }

    /**
     * Skip where a socket write is never short. Windows takes a whole send()
     * into an unread loopback peer whenever any buffer space is free, whatever
     * SO_SNDBUF says (measured: a 64 KiB-chunk loop stops at ~448 KiB, yet one
     * 2 MiB fwrite() is taken whole), so no prefix-only acceptance can be staged.
     */
    private static function requireShortSocketWrites(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('a Windows loopback socket takes a whole send() at once, so a short write cannot be staged');
        }
    }

    /**
     * @param resource|null $peer out-param: the reader end of the pair
     */
    private function cappedSocketPair(&$peer)
    {
        $sockets = stream_socket_pair(\SugarCraft\Core\Tests\Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        [$writer, $peer] = $sockets;
        if (defined('SO_SNDBUF') && function_exists('socket_import_stream')) {
            $socket = @socket_import_stream($writer);
            if ($socket !== false) {
                @socket_set_option($socket, SOL_SOCKET, SO_SNDBUF, 4096);
            }
        }
        $this->assertNotFalse(stream_set_blocking($writer, false));
        return $writer;
    }

    private function drainAll($sock, int $limit, float $timeout = 5.0): string
    {
        $this->assertNotFalse(stream_set_blocking($sock, false));
        $got   = '';
        $start = microtime(true);
        while (strlen($got) < $limit && (microtime(true) - $start) < $timeout) {
            $chunk = fread($sock, 65536);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                $r      = [$sock];
                $w      = $e = null;
                $ready  = @stream_select($r, $w, $e, 0, 50000);
                if ($ready === false || $ready === 0) {
                    break; // drained (or select cannot watch this handle)
                }
                continue;
            }
            $got .= $chunk;
        }
        return $got;
    }

    // ─── drainCapturedPipes: healthy capture ───────────────────────────────

    public function testDrainCapturesBothStreamsConcurrently(): void
    {
        [$proc, $out, $err] = $this->spawn(['sh', '-c', 'printf out; printf err >&2']);
        [$stdout, $stderr, $timedOut] = $this->invokeStatic(
            Program::class,
            'drainCapturedPipes',
            ['stdoutPipe' => $out, 'stderrPipe' => $err, 'running' => WindowsPipes::runningProbe($proc)],
        );
        $this->assertSame('out', $stdout);
        $this->assertSame('err', $stderr);
        $this->assertFalse($timedOut);
        proc_close($proc);
    }

    // ─── 002 leg: running byte cap → truncate-with-marker ─────────────────

    public function testDrainTruncatesEachStreamWithMarkerAndStillCompletes(): void
    {
        [$proc, $out, $err] = $this->spawn([
            'sh',
            '-c',
            'head -c 300000 /dev/zero | tr "\\0" a; head -c 300000 /dev/zero | tr "\\0" b >&2',
        ]);
        $cap   = 1024;
        $t0    = microtime(true);
        [$stdout, $stderr, $timedOut] = $this->invokeStatic(
            Program::class,
            'drainCapturedPipes',
            [$out, $err, 15.0, $cap, null, WindowsPipes::runningProbe($proc)],
        );
        $marker = "\n...[capture truncated at {$cap} bytes]";
        $this->assertSame(str_repeat('a', $cap) . $marker, $stdout);
        $this->assertSame(str_repeat('b', $cap) . $marker, $stderr);
        $this->assertFalse($timedOut); // draining past the cap never blocks the child
        $this->assertLessThan(10.0, microtime(true) - $t0);
        proc_close($proc);
    }

    // ─── 002 leg: wall deadline bounds the wait ────────────────────────────

    public function testDrainDeadlineStopsWaitingOnANeverEndingChild(): void
    {
        [$proc, $out, $err] = $this->spawn(['sh', '-c', 'exec sleep 30']);
        $t0                 = microtime(true);
        [$stdout, $stderr, $timedOut] = $this->invokeStatic(
            Program::class,
            'drainCapturedPipes',
            ['stdoutPipe' => $out, 'stderrPipe' => $err, 'deadlineSeconds' => 0.3, 'running' => WindowsPipes::runningProbe($proc)],
        );
        $elapsed = microtime(true) - $t0;
        $this->assertTrue($timedOut);
        $this->assertSame('', $stdout);
        $this->assertSame('', $stderr);
        $this->assertGreaterThanOrEqual(0.2, $elapsed); // waited at least one tick past the 0.3 deadline check
        $this->assertLessThan(5.0, $elapsed);           // and never near the child's real 30s life
        proc_terminate($proc);
        proc_close($proc);
    }

    public function testTerminateAndReapIsBoundedAndCompletes(): void
    {
        [$proc] = $this->spawn(['sh', '-c', 'trap "" TERM; sleep 30; echo']);
        $t0     = microtime(true);
        // Trapped SIGTERM → the bound passes, SIGKILL escalates, the grace
        // tick reaps it. The reap completing is the whole point of the arm.
        $this->assertTrue($this->invokeStatic(Program::class, 'terminateAndReap', [$proc, 0.4]));
        $this->assertLessThan(5.0, microtime(true) - $t0);
    }

    /** @return iterable<string, array{string}> shell lines that print the pid of a process they start */
    public static function commandsThatLeaveAProcessBehind(): iterable
    {
        yield 'a shell waiting for its command' => ['sleep 300 & echo $!; wait'];
        yield 'one whose shell is gone' => ['sleep 300 & echo $!'];
        yield 'one that writes elsewhere' => ['sleep 300 >/dev/null 2>&1 & echo $!; wait'];
        yield 'one two shells down' => ['sh -c "sleep 300 & echo \\$!; wait"; :'];
        yield 'one that ignores the polite signal' => ['trap "" TERM; sleep 300 & echo $!; wait'];
    }

    /** @dataProvider commandsThatLeaveAProcessBehind */
    public function testATimeoutEndsEverythingTheExecStarted(string $line): void
    {
        self::requireProc();
        [$exit, $stdout, , $error] = $this->execCaptured($line, 0.5);
        $pid = (int) $stdout;
        $this->assertGreaterThan(1, $pid, 'the line prints the pid of what it started');
        try {
            $this->assertSame(-1, $exit);
            $this->assertInstanceOf(\RuntimeException::class, $error);
            $this->assertTrue(self::ends($pid), 'a process the exec started outlived its timeout');
        } finally {
            if (!self::ended($pid)) {
                posix_kill($pid, 9);
            }
        }
    }

    /** The last sweep must see what the command started after the first one. */
    public function testATimeoutEndsWhatTheCommandStartsOnTheWayOut(): void
    {
        self::requireProc();
        $file = sys_get_temp_dir() . '/sc-exec-late-' . bin2hex(random_bytes(6));
        // It lives through SIGTERM, on which it starts a process that holds no
        // pipe: only its living parent leads to it.
        $line = 'trap \'test -s "$F" || { sleep 300 >/dev/null 2>&1 & echo $! >"$F"; }\' TERM; while :; do sleep 0.05; done';
        try {
            $this->execCaptured('F=' . escapeshellarg($file) . '; ' . $line, 0.5);
            $pid = (int) @file_get_contents($file);
            $this->assertGreaterThan(1, $pid, 'the command starts one more process on SIGTERM');
            $ended = self::ends($pid);
            if (!$ended) {
                posix_kill($pid, 9);
            }
            $this->assertTrue($ended, 'a process started after the first sweep outlived the timeout');
        } finally {
            @unlink($file);
        }
    }

    /** It has the mark like everything the command started, but it let go of the pipes and its starter is gone. */
    public function testADetachedDaemonOutlivesTheTimeout(): void
    {
        self::requireProc();
        [, $stdout, , $error] = $this->execCaptured('(setsid sleep 300 >/dev/null 2>&1 & echo $!); sleep 300', 0.5);
        $pid = (int) $stdout;
        $this->assertGreaterThan(1, $pid);
        $ended = self::ended($pid);
        if (!$ended) {
            posix_kill($pid, 9);
        }

        $this->assertInstanceOf(\RuntimeException::class, $error, 'the command timed out');
        $this->assertFalse($ended, 'a daemon is meant to outlive the command that started it');
    }

    /** The mark is for finding a child again; the program's own environment stays as it was. */
    public function testTheMarkIsInTheChildsEnvironmentOnly(): void
    {
        self::requireProc();
        [, $stdout] = $this->execCaptured('env', 30.0);

        $this->assertSame(1, preg_match_all('/^SUGARCRAFT_EXEC_[0-9a-f]{16}=1$/m', $stdout));
        $this->assertSame([], preg_grep('/^SUGARCRAFT_EXEC_/', array_keys(getenv())));
    }

    /** It may ask on the terminal (fzf, a password prompt), which only the foreground group can read. */
    public function testACapturedChildStaysInTheGroupThatHasTheTerminal(): void
    {
        self::requireProc();
        [$exit, $stdout] = $this->execCaptured('exec cat /proc/self/stat', 30.0);

        $this->assertSame(0, $exit);
        $fields = explode(' ', substr($stdout, (int) strrpos($stdout, ')') + 2));
        $this->assertSame([posix_getpgrp(), posix_getsid(0)], [(int) $fields[2], (int) $fields[3]]);
    }

    /** @return array{0: int, 1: string, 2: string, 3: ?\Throwable} exit, stdout, stderr, error */
    private function execCaptured(string $line, float $seconds): array
    {
        $program = new Program(new ExecCaptureNullModel(), new ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            hideCursor: false,
            input: fopen('/dev/null', 'r'),
            output: fopen('php://memory', 'w+'),
            loop: new StreamSelectLoop(),
        ));
        (new \ReflectionProperty($program, 'execWaitSeconds'))->setValue($program, $seconds);
        $result = null;
        $request = Cmd::execShell($line, true, static function (int $exit, string $stdout, string $stderr, ?\Throwable $error) use (&$result): ?Msg {
            $result = [$exit, $stdout, $stderr, $error];

            return null;
        })();
        (new \ReflectionMethod($program, 'runExec'))->invoke($program, $request);
        $this->assertIsArray($result);

        return $result;
    }

    private static function requireProc(): void
    {
        if (!is_dir('/proc/self/fd') || !function_exists('posix_kill')) {
            self::markTestSkipped('needs /proc and ext-posix');
        }
    }

    /** Whether $pid ends; bounded, because a killed process takes a moment to go. */
    private static function ends(int $pid): bool
    {
        for ($i = 0; $i < 1000 && !self::ended($pid); $i++) {
            usleep(5000);
        }

        return self::ended($pid);
    }

    private static function ended(int $pid): bool
    {
        $stat = (string) @file_get_contents("/proc/{$pid}/stat");

        return $stat === '' || $stat[(int) strrpos($stat, ')') + 2] === 'Z';
    }

    // ─── 002 leg: select-false is transient, not "abandon the drain" ──────

    public function testDrainSelectFalseArmRetriesInsideTheDeadline(): void
    {
        $src  = (string) file_get_contents(dirname(__DIR__) . '/src/Program.php');
        $this->assertSame(
            1,
            preg_match(
                '/if \(@stream_select\(\$read, \$write, \$except, 1\) === false\) \{[^{}]*?usleep\(2000\);\s*continue;/',
                $src,
            ),
            'the drain loop must retry a transient select failure inside the deadline',
        );
        // The retry arm must not smuggle back the old single-strike exit.
        preg_match(
            '/if \(@stream_select\(\$read, \$write, \$except, 1\) === false\) \{(?<arm>[^{}]*?)continue;/',
            $src,
            $m,
        );
        $this->assertArrayHasKey('arm', $m);
        $this->assertStringNotContainsString('break', $m['arm']);
    }

    // ─── 018 legs: write twins — resume, retry-shape, deadline ────────────

    public function testWriteAllResumesShortWritesAtTheFwriteOffset(): void
    {
        self::requireShortSocketWrites();
        $sockets = stream_socket_pair(\SugarCraft\Core\Tests\Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        [$writer, $peer] = $sockets;
        if (function_exists('socket_import_stream')) {
            $sock = @socket_import_stream($writer);
            if ($sock !== false) {
                @socket_set_option($sock, SOL_SOCKET, SO_SNDBUF, 4096);
            }
        }
        $this->assertNotFalse(stream_set_blocking($writer, false));

        // A child drains the other end into a file, so short-write rounds
        // genuinely occur (an 8 KiB buffer cannot take a 4 MiB burst in one
        // go) AND the accepted bytes can be verified byte-for-byte after
        // the loop completes.
        $dump = sys_get_temp_dir() . '/sc06-sockdump-' . bin2hex(random_bytes(6)) . '.bin';
        // No shell in between: proc_terminate() reaches the direct child only,
        // and an orphaned `cat` never ends by itself. It inherits both ends of
        // the pair, so it waits for an end of file that it is itself holding off.
        $kid  = proc_open(
            ['cat'],
            [0 => $peer, 1 => ['file', $dump, 'w'], 2 => ['file', '/dev/null', 'w']],
            $kidPipes,
        );
        $this->assertIsResource($kid);
        fclose($peer);

        $payload = bin2hex(random_bytes(2 * 1024 * 1024)); // 4 MiB of unique bytes
        $t0      = microtime(true);
        try {
            $flushed = $this->invokeStatic(Writer::class, 'writeAll', [$writer, $payload, 10.0]);

            // Bounded wait for the reader child to consume the rest of the buffer.
            $deadline = microtime(true) + 10.0;
            do {
                usleep(5000);
                clearstatcache(true, $dump);
            } while (microtime(true) < $deadline && filesize($dump) < $flushed);
        } finally {
            proc_terminate($kid);
            proc_close($kid);
            $bytes = (string) @file_get_contents($dump);
            unlink($dump);
        }

        // A non-blocking send cannot take a 4 MiB burst in one syscall into
        // a socket buffer two-to-fifty orders smaller, so multiple fwrite
        // rounds ran; the mutation probe (rewrite-from-zero) reddens the
        // byte-exact comparison below.
        $this->assertSame(strlen($payload), $flushed);
        $this->assertSame(strlen($payload), strlen($bytes), 'the reader got everything');
        $this->assertTrue(
            $payload === $bytes,
            'kernel-accepted bytes must be the exact continuation — a re-sent prefix means the loop restarted from offset 0',
        );
        $this->assertNoProcessHoldsThePeerOf($writer);
        $this->assertLessThan(30.0, microtime(true) - $t0);
    }

    /**
     * The other end of $socket reports end of file as soon as no process has
     * it open any more, so a child (or a child's child) that outlived its test
     * shows up here, with no process list to search and no time to wait.
     *
     * @param resource $socket
     */
    private function assertNoProcessHoldsThePeerOf($socket): void
    {
        $read = [$socket];
        $write = $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 0), 'a process of this test is still running');
        $this->assertSame('', (string) fread($socket, 1));
        $this->assertTrue(feof($socket));
    }

    public function testWriteTwinsRetrySelectFalseInsteadOfDroppingTheTail(): void
    {
        foreach ([
            ['Writer.php', '/if \(@stream_select\(\$r, \$w, \$e, 1\) === false\) \{\s*if \(\+\+\$selectFalse > self::MAX_SELECT_FALSE_RETRY\) \{/'],
        ] as [$file, $pattern]) {
            $src = (string) file_get_contents(dirname(__DIR__) . '/src/' . $file);
            $this->assertSame(
                1,
                preg_match($pattern, $src),
                "{$file}: stream_select false must enter a bounded retry, not a bare break/return",
            );
        }
    }

    // ─── 018 legs: recorder tee = FLUSHED bytes only ──────────────────────

    private function teeRecorder(array &$log): Recorder
    {
        $log = [];
        return new class ($log) implements Recorder {
            /** @param list<string> $log shared by reference with the test */
            public function __construct(private array &$log)
            {
            }

            public function recordResize(int $cols, int $rows): void
            {
            }

            public function recordInputBytes(string $bytes): void
            {
            }

            public function recordOutput(string $bytes): void
            {
                $this->log[] = $bytes;
            }

            public function recordQuit(): void
            {
            }

            public function close(): void
            {
            }
        };
    }

    public function testWriteOutputRecordsTheFlushedPrefixOfACappedStream(): void
    {
        self::requireShortSocketWrites();
        $peer    = null;
        $writer  = $this->cappedSocketPair($peer);
        $memory  = fopen('php://memory', 'r');
        $program = new Program(
            new ExecCaptureNullModel(),
            new ProgramOptions(
                useAltScreen: false,
                catchInterrupts: false,
                hideCursor: false,
                input: $memory,
                output: $writer,
                loop: new StreamSelectLoop(),
            ),
        );
        $log = [];
        $program->setRecorder($this->teeRecorder($log));

        $payload = bin2hex(random_bytes(131072));
        $m       = new \ReflectionMethod($program, 'writeOutput');
        $m->setAccessible(true);
        $m->invoke($program, $payload, 0.5);

        $recorded = implode('', $log);
        $this->assertNotSame('', $recorded);
        $this->assertLessThan(strlen($payload), strlen($recorded), 'the socket cap must bite before the payload ends');
        $this->assertSame(
            strlen($this->drainAll($peer, strlen($payload))),
            strlen($recorded),
            'the recorder must claim exactly the bytes the kernel accepted — no ghost tail',
        );
        $this->assertStringStartsWith($recorded, $payload);
    }

    public function testWriteOutputRecordsTheWholeChunkOnAFullFlush(): void
    {
        $out     = fopen('php://memory', 'w+');
        $program = new Program(
            new ExecCaptureNullModel(),
            new ProgramOptions(
                useAltScreen: false,
                catchInterrupts: false,
                hideCursor: false,
                input: fopen('php://memory', 'r'),
                output: $out,
                loop: new StreamSelectLoop(),
            ),
        );
        $log = [];
        $program->setRecorder($this->teeRecorder($log));

        $m = new \ReflectionMethod($program, 'writeOutput');
        $m->setAccessible(true);
        $m->invoke($program, "\x1b[2Jframe", 0.5);

        $this->assertSame(["\x1b[2Jframe"], $log);
        rewind($out);
        $this->assertSame("\x1b[2Jframe", stream_get_contents($out));
    }

    public function testRendererEmitRecordsFlushedBytesOnly(): void
    {
        // Renderer emits through the shared Writer; the recorder tee lives there,
        // so the claim "tee records only flushed bytes" is pinned on Writer.
        $renderer = (string) file_get_contents(dirname(__DIR__) . '/src/Renderer.php');
        $writerSrc = (string) file_get_contents(dirname(__DIR__) . '/src/Writer.php');
        $this->assertStringContainsString('$this->writer->write($bytes);', $renderer);
        $this->assertSame(
            1,
            preg_match(
                '/\$flushed = self::writeAll\(\$this->stream, \$bytes, \$deadline\);(?<body>.*?)recordOutput\(/s',
                $writerSrc,
                $m,
            ),
            'the synchronous write must capture the flushed count from writeAll before recording',
        );
        $this->assertStringContainsString('$flushed', $m['body']);
        $this->assertStringNotContainsString(
            'recordOutput($bytes)',
            str_replace("\n", ' ', preg_replace('/^\s*\/\/.*$/m', '', $writerSrc) ?? $writerSrc),
            'no seat may tee the requested bytes as if they were written',
        );
    }

    /**
     * Behavioral twin of the source pin above: a standalone Renderer routes its
     * recorder through its own Writer, so the tee holds exactly the bytes that
     * reached the stream, frame after frame (diff frames included).
     */
    public function testRendererTeesEveryFrameItWritesToTheRecorder(): void
    {
        $out      = fopen('php://memory', 'w+');
        $renderer = new Renderer($out, synchronized: false);
        $log      = [];
        $renderer->setRecorder($this->teeRecorder($log));

        $renderer->render("first\nframe");
        $renderer->render("first\nsecond");

        rewind($out);
        $written = (string) stream_get_contents($out);
        $this->assertNotSame('', $written);
        $this->assertGreaterThan(1, count($log), 'both frames reached the tee');
        $this->assertSame($written, implode('', $log));
    }

    // ─── 002 leg: structured failure message renders ──────────────────────

    public function testExecDeadlineMessageCarriesCommandDeadlineAndBytes(): void
    {
        $msg = Lang::t('program.exec_deadline_exceeded', [
            'cmd'     => 'sleep 30',
            'seconds' => Program::EXEC_WAIT_DEADLINE_SECONDS,
            'bytes'   => 17,
        ]);
        $this->assertStringContainsString('sleep 30', $msg);
        $this->assertStringContainsString('120', $msg);
        $this->assertStringContainsString('17', $msg);
    }

    // ─── sc-13 / sugar-core-011: Windows capture leg ──────────────────────

    public function testWindowsFallbackReadsBothStreamsNotSilentEmpty(): void
    {
        [$proc, $out, $err] = $this->spawn(['sh', '-c', 'printf out; printf err >&2']);
        [$stdout, $stderr, $timedOut] = $this->invokeStatic(
            Program::class,
            'drainCapturedPipes',
            [$out, $err, 5.0, 4096, true], // $onWindows=true drives the CRT leg
        );
        $this->assertSame('out', $stdout);
        $this->assertSame('err', $stderr);
        $this->assertFalse($timedOut);
        proc_close($proc);
    }

    public function testWindowsFallbackTruncatesWithMarkerPastCap(): void
    {
        // Small-stderr child by design: a child overflowing the unread
        // stderr pipe while stdout is still being read is the documented
        // sequential-read deadlock this leg carries (see docblock + README
        // Windows caveat) — asserting it would be testing the hazard, not
        // the cure.
        [$proc, $out, $err] = $this->spawn([
            'sh', '-c',
            'head -c 300000 /dev/zero | tr "\\0" a; printf e >&2',
        ]);
        $cap   = 1024;
        [$stdout, $stderr, $timedOut] = $this->invokeStatic(
            Program::class,
            'drainCapturedPipes',
            [$out, $err, 15.0, $cap, true],
        );
        $marker = "\n...[capture truncated at {$cap} bytes]";
        $this->assertSame(str_repeat('a', $cap) . $marker, $stdout);
        $this->assertSame('e', $stderr);
        $this->assertFalse($timedOut);
        proc_close($proc);
    }

    public function testWindowsGuardIsPlatformScopedNotStreamScoped(): void
    {
        $proc = proc_open(
            ['sh', '-c', 'true'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc);
        // Without the override the PLATFORM decides: off Windows the override
        // must be what opens the CRT leg, and its absence must keep the POSIX
        // loop (the $timedOut arm proves the select path ran: a never-ending
        // child times out there but is simply read to EOF on the blocking leg).
        $this->assertSame(\DIRECTORY_SEPARATOR === '\\', $this->invokeStatic(
            Program::class, 'streamSelectUnsupported', [$pipes[1], $pipes[2], null],
        ));
        $this->assertTrue($this->invokeStatic(
            Program::class, 'streamSelectUnsupported', [$pipes[1], $pipes[2], true],
        ));
        $this->assertFalse($this->invokeStatic(
            Program::class, 'streamSelectUnsupported', [null, null, true],
        )); // nothing to read — no notice, no fallback
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }

    public function testWindowsDegradationNoticeLocalizes(): void
    {
        $msg = Lang::t('program.exec_select_unsupported');
        $this->assertNotSame('program.exec_select_unsupported', $msg);
        $this->assertStringContainsStringIgnoringCase('stream-select', $msg);
    }

    public function testWindowsLegGatesSourceShape(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/Program.php');
        $this->assertSame(
            1,
            preg_match(
                '/streamSelectUnsupported\(\$stdoutPipe, \$stderrPipe, \$onWindows\)\) \{(?<arm>.*?)return \[\$stdout, \$stderr, false\];/s',
                $src,
                $m,
            ),
            'the unsupported-platform arm must exist inside drainCapturedPipes',
        );
        $this->assertStringContainsString('fwrite(STDERR, Lang::t(', $m['arm']);
        $this->assertStringContainsString('blockingReadCapped($stdoutPipe', $m['arm']);
        // The blocking leg must keep draining past the cap, never stop
        // reading (that would re-create the child-parks-on-full-pipe bug).
        $this->assertSame(
            1,
            preg_match(
                '/private static function blockingReadCapped.*?if \(\$truncated\) \{\s*continue;/s',
                $src,
            ),
            'blockingReadCapped must keep draining past the cap',
        );
    }
}

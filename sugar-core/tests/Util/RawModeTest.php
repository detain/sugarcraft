<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util;

use SugarCraft\Core\Util\RawMode;
use PHPUnit\Framework\TestCase;

/**
 * RawMode exercised against non-tty streams. CI has no controlling
 * terminal, so every assertion here verifies the guard: enable()/
 * disable() must be safe no-ops (never shell out, never throw) when
 * the stream is not a TTY.
 */
final class RawModeTest extends TestCase
{
    public function testEnableIsNoOpOnNonTty(): void
    {
        $r = fopen('php://memory', 'r+');
        $this->assertNotFalse($r);
        try {
            RawMode::enable($r);
            $this->addToAssertionCount(1);
        } finally {
            fclose($r);
        }
    }

    public function testDisableIsNoOpOnNonTty(): void
    {
        $r = fopen('php://memory', 'r+');
        $this->assertNotFalse($r);
        try {
            RawMode::disable($r);
            $this->addToAssertionCount(1);
        } finally {
            fclose($r);
        }
    }

    public function testToggleIsIdempotentOnNonTty(): void
    {
        $r = fopen('php://memory', 'r+');
        $this->assertNotFalse($r);
        try {
            RawMode::enable($r);
            RawMode::enable($r);
            RawMode::disable($r);
            RawMode::disable($r);
            // No exception thrown and the stream is untouched.
            $this->assertIsResource($r);
        } finally {
            fclose($r);
        }
    }

    public function testEnableDoesNotShellOutOnNonTty(): void
    {
        // If RawMode shelled out for a non-tty stream it would clobber
        // the controlling terminal of the test runner. We can't observe
        // the absence of a shell_exec directly, but we can confirm the
        // guard short-circuits: a closed/invalid stream is treated as
        // "not a tty" by TtyDetect and the call is a no-op.
        $r = fopen('php://temp', 'r+');
        $this->assertNotFalse($r);
        RawMode::enable($r);
        RawMode::disable($r);
        $this->assertIsResource($r);
        fclose($r);
    }
    public function testEnableRecipeCarriesIxonAndHoldsIsigBack(): void
    {
        // The guard tests above can never observe the recipe string (CI has
        // no controlling terminal), so pin the source window of enable().
        // -ixon MUST be switched off: prompt libraries bind Ctrl+S (XOFF)
        // for forward search, and a discipline that swallows it freezes
        // output instead. -isig MUST stay enabled: consumers arm SIGINT as
        // their cancel channel by design; clearing ISIG would turn their
        // Ctrl+C into a byte. Abort-chord prompts run the full -isig
        // recipe themselves.
        $method = new \ReflectionMethod(RawMode::class, 'enable');
        $lines = file($method->getFileName());
        $this->assertIsArray($lines);
        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));
        $this->assertStringContainsString('-icanon -echo -ixon', $body);
        $this->assertStringNotContainsString('-isig', $body);
    }
    public function testDevicePathRefusesAnonymousKernelObjects(): void
    {
        // A pipe is a descriptor with no re-openable path: readlink
        // answers pipe:[N], which stty -F can never target. The seam
        // must say null so enable() throws instead of shell-exec'ing
        // against the inherited controlling terminal — the original
        // wrong-fd defect (sugar-core-054).
        $pair = @stream_socket_pair(\SugarCraft\Core\Tests\Support\LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            self::markTestSkipped('stream_socket_pair unavailable');
        }
        try {
            self::assertNull(RawMode::devicePath($pair[0]));
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function testDevicePathResolvesARealTerminal(): void
    {
        if (\DIRECTORY_SEPARATOR !== '/' || !is_readable('/dev/ptmx')) {
            self::markTestSkipped('/dev/ptmx is not available');
        }
        $master = fopen('/dev/ptmx', 'r+b');
        if ($master === false) {
            self::markTestSkipped('cannot open /dev/ptmx');
        }
        try {
            self::assertTrue(stream_isatty($master));
            self::assertSame('/dev/ptmx', RawMode::devicePath($master));
        } finally {
            fclose($master);
        }
    }

    public function testNestedEnableDisableRefcountsToTheOuterLayer(): void
    {
        // sugar-core-089: the documented nesting contract is
        // last-disable-wins. The outermost enable owns the snapshot, an
        // inner enable shares it, and the inner disable must NOT un-raw
        // the outer layer. Driven on a /dev/ptmx handle — a real tty
        // stream, the same fixture as testDevicePathResolvesARealTerminal
        // — with the stty seam recording every command, so the pin
        // asserts the exact child sequence: one `-g` read for the outer
        // enable, none for the inner, and no restore until the outer
        // disable consumes the entry.
        if (\DIRECTORY_SEPARATOR !== '/' || !is_readable('/dev/ptmx')) {
            self::markTestSkipped('/dev/ptmx is not available');
        }
        $master = fopen('/dev/ptmx', 'r+b');
        if ($master === false) {
            self::markTestSkipped('cannot open /dev/ptmx');
        }
        $seen = [];
        RawMode::armOsForTesting('Linux');
        RawMode::armSttySeamForTesting(static function (string $command) use (&$seen): array {
            $seen[] = $command;
            if (\str_contains($command, "'-g'")) {
                return ['SNAP-OUTER-COOKED', 0];
            }

            return ['', 0];
        });
        $saved = new \ReflectionProperty(RawMode::class, 'savedSnapshots');
        $depth = new \ReflectionProperty(RawMode::class, 'nestDepth');
        try {
            RawMode::enable($master);
            RawMode::enable($master);
            self::assertSame(
                ['SNAP-OUTER-COOKED'],
                \array_values($saved->getValue()),
                'the inner enable must share the outer snapshot, not overwrite it with the raw reading'
            );
            self::assertSame(['/dev/ptmx' => 2], $depth->getValue(), 'the inner enable must count, not re-snapshot');

            $seen = [];
            RawMode::disable($master);
            self::assertSame([], $seen, 'an inner disable restores nothing — it must not un-raw the outer layer');
            self::assertSame(['/dev/ptmx' => 1], $depth->getValue());

            RawMode::disable($master);
            self::assertSame(
                ["stty -F '/dev/ptmx' 'SNAP-OUTER-COOKED' 2>/dev/null"],
                $seen,
                'only the outermost disable consumes the entry and restores the outer snapshot'
            );
            self::assertSame([], $saved->getValue());
            self::assertSame([], $depth->getValue());

            // Past the balance, a disable still touches nothing — the
            // no-matching-enable contract predates the refcount.
            $seen = [];
            RawMode::disable($master);
            self::assertSame([], $seen, 'a disable with no live enable must issue no stty');

            // And a fresh enable after the cycle reads the device again:
            // the refcount reset did not strand a phantom snapshot.
            $seen = [];
            RawMode::enable($master);
            self::assertSame(
                [
                    "stty -F '/dev/ptmx' '-g' 2>/dev/null",
                    "stty -F '/dev/ptmx' '-icanon' '-echo' '-ixon' 'min' '1' 'time' '0' 2>/dev/null",
                ],
                $seen,
                'a new outer enable re-reads the snapshot'
            );
        } finally {
            fclose($master);
            RawMode::resetForTesting();
        }
    }

    public function testEnableDisableRoundTripOnARealTerminalRestoresTheExactSnapshot(): void
    {
        $result = $this->runPtyProbe('roundtrip');
        if (!\is_array($result) || isset($result['error'])) {
            self::markTestSkipped('live pty probe unavailable: ' . \json_encode($result));
        }
        self::assertSame(0, $result['preset_status'], 'could not preset -ixon on the probe pty');
        self::assertSame(0, $result['before_status']);
        self::assertSame($result['before'], $result['verify'], 'stty -g reads are not consistent on this pty');
        self::assertSame(0, $result['mid_status']);
        self::assertSame(0, $result['after_status']);
        // GNU stty -g renders settings as hex bit-columns: field 0 is
        // iflag (IXON = 0x400) and field 3 is lflag (ICANON = 0x02).
        // Numeric form is the only stable read across platforms/locales.
        $beforeIflag = \hexdec(\explode(':', $result['before'])[0] ?? 'ff');
        self::assertSame(0, $beforeIflag & 0x400, 'preset -ixon did not reach the device');
        $midLflag = \hexdec(\explode(':', $result['mid'])[3] ?? 'ff');
        self::assertSame(0, $midLflag & 0x02, 'raw mode never reached the device (ICANON still set)');


        self::assertSame($result['before'], $result['after'], 'disable() must restore the exact enable() snapshot');
        // The preset is not part of any sane-default set: an `stty sane`
        // regression re-enables ixon, a no-op restore leaves -icanon.
        $afterIflag = \hexdec(\explode(':', $result['after'])[0] ?? 'ff');
        self::assertSame(0, $afterIflag & 0x400, 'sane-style reset re-enabled IXON');
    }

    public function testEnableThrowsNamedErrorWhenSttyIsMissing(): void
    {
        // The old shell_exec discarded the exit status and the
        // 2>/dev/null redirect hid the shell's "command not found", so
        // a host without stty silently "enabled" raw mode while
        // changing nothing. Now the failure is loud and named.
        $result = $this->runPtyProbe('hostile');
        if (!\is_array($result) || !isset($result['threw'])) {
            self::markTestSkipped('live pty probe unavailable: ' . \json_encode($result));
        }
        self::assertSame(\RuntimeException::class, $result['threw']);
        self::assertStringContainsString('stty', $result['message']);
        // 127 = command-not-found: the status arm of stty() must be the
        // one that fires, not the empty-output coincidence.
        self::assertStringContainsString('127', $result['message']);
    }

    public function testSourceNeverShellsOutToSane(): void
    {
        // `stty sane` is the destroyed-user-termios defect itself (the
        // prose may name it to forbid it; no argument position may
        // carry it). The Windows no-op guard must be present — sc-02's
        // story owns the real console path.
        $source = file_get_contents((new \ReflectionClass(RawMode::class))->getFileName());
        self::assertIsString($source);
        self::assertDoesNotMatchRegularExpression('/[\x27"]sane[\x27"]/', $source);
        self::assertStringContainsString("PHP_OS_FAMILY === 'Windows'", $source);
    }

    public function testShutdownBackstopRestoresNothingInAForkedChild(): void
    {
        // A forked child runs the parent's shutdown queue; restoring the
        // snapshot there would flip the parent's shared tty back to cooked.
        // The device is a path that cannot exist, so a real restore is a no-op.
        $property = new \ReflectionProperty(RawMode::class, 'savedSnapshots');
        $device = '/nonexistent/sugarcraft-rawmode-probe';
        $property->setValue(null, [$device => 'snapshot-probe']);
        try {
            $restore = new \ReflectionMethod(RawMode::class, 'restoreAtShutdown');
            $restore->invoke(null, \getmypid() + 1);
            self::assertArrayHasKey($device, $property->getValue(), 'a foreign pid must not consume the snapshot');

            $restore->invoke(null, \getmypid());
            self::assertArrayNotHasKey($device, $property->getValue(), 'the installing pid restores and consumes it');
        } finally {
            $property->setValue(null, []);
        }
    }

    public function testSttyRetriesTheBsdDeviceFlagAfterGnuRejection(): void
    {
        // sugar-core-084: BSD/macOS stty(1) documents the device flag
        // lowercase (`-f file`) and carries no `-F` (man-page derivation,
        // no BSD hardware claim). A host that rejects the GNU spelling
        // must be retried with the BSD one instead of throwing. Stubbed
        // runner + Darwin claim: the retry leg cannot execute on this
        // GNU box, where `stty -f` is a guaranteed second failure.
        $seen = [];
        RawMode::armOsForTesting('Darwin');
        RawMode::armSttySeamForTesting(static function (string $command) use (&$seen): array {
            $seen[] = $command;
            if (\str_starts_with($command, 'stty -F ')) {
                return ['', 1]; // stty: illegal option -- F
            }

            return ['5f:7:bf:1200:3:1c:7f:15:4:0:1:0:1d:0:1:0:0:0', 0];
        });
        try {
            $stty = new \ReflectionMethod(RawMode::class, 'stty');
            $answer = $stty->invoke(null, '/dev/pts/7', '-g', true);
            self::assertSame([
                "stty -F '/dev/pts/7' '-g' 2>/dev/null",
                "stty -f '/dev/pts/7' '-g' 2>/dev/null",
            ], $seen, 'GNU flag first, BSD retry second — one command per spelling');
            self::assertSame('5f:7:bf:1200:3:1c:7f:15:4:0:1:0:1d:0:1:0:0:0', $answer);
        } finally {
            RawMode::resetForTesting();
        }
    }

    public function testSttyGivesTheBsdRetryAnEmptyAnswerUnderTheGnuFlag(): void
    {
        // A `-g` read that exits 0 but answers nothing is no answer: the
        // BSD spelling must still get its turn before the empty throws.
        $seen = [];
        RawMode::armOsForTesting('Darwin');
        RawMode::armSttySeamForTesting(static function (string $command) use (&$seen): array {
            $seen[] = $command;

            return \str_starts_with($command, 'stty -F ') ? ['', 0] : ['snapshot-under-bsd', 0];
        });
        try {
            $stty = new \ReflectionMethod(RawMode::class, 'stty');
            self::assertSame('snapshot-under-bsd', $stty->invoke(null, '/dev/pts/7', '-g', true));
            self::assertCount(2, $seen);
        } finally {
            RawMode::resetForTesting();
        }
    }

    public function testSttyThrowsWhenBothDeviceFlagsFail(): void
    {
        // The failure stays loud and named after the retry: a host with
        // no working stty must throw, never half-apply (sugar-core-054).
        $seen = [];
        RawMode::armOsForTesting('Darwin');
        RawMode::armSttySeamForTesting(static function (string $command) use (&$seen): array {
            $seen[] = $command;

            return ['', 1];
        });
        try {
            $stty = new \ReflectionMethod(RawMode::class, 'stty');
            $this->expectException(\RuntimeException::class);
            $stty->invoke(null, '/dev/pts/7', '-g', true);
        } finally {
            RawMode::resetForTesting();
            self::assertSame([
                "stty -F '/dev/pts/7' '-g' 2>/dev/null",
                "stty -f '/dev/pts/7' '-g' 2>/dev/null",
            ], $seen, 'both spellings get their turn before the throw');
        }
    }

    public function testLinuxHostsNeverIssueTheBsdDeviceFlag(): void
    {
        // GNU stty rejects `-f` outright (measured on this box: "invalid
        // argument '-f'"), so a Linux host must run exactly the one GNU
        // command it ran before sugar-core-084 — the Linux path stays
        // byte-identical, failure legs included.
        $seen = [];
        RawMode::armOsForTesting('Linux');
        RawMode::armSttySeamForTesting(static function (string $command) use (&$seen): array {
            $seen[] = $command;

            return ['', 1]; // even a failing first leg must not retry
        });
        try {
            $stty = new \ReflectionMethod(RawMode::class, 'stty');
            try {
                $stty->invoke(null, '/dev/pts/7', '-icanon -echo -ixon min 1 time 0');
                self::fail('a failing stty must throw');
            } catch (\RuntimeException) {
                // expected: the named failure, not a silent half-apply
            }
            self::assertSame(
                ["stty -F '/dev/pts/7' '-icanon' '-echo' '-ixon' 'min' '1' 'time' '0' 2>/dev/null"],
                $seen,
                'no -f command may ever be issued on a Linux host'
            );
        } finally {
            RawMode::resetForTesting();
        }
    }

    public function testShutdownBackstopRestoresThroughTheBsdFlagToo(): void
    {
        // The backstop carries the same probe order: when the GNU flag
        // is rejected the snapshot is re-sent with the BSD spelling, and
        // on Linux it issues the single pre-sugar-core-084 command.
        $seen = [];
        RawMode::armOsForTesting('Darwin');
        RawMode::armSttySeamForTesting(static function (string $command) use (&$seen): array {
            $seen[] = $command;

            return \str_starts_with($command, 'stty -F ') ? ['', 1] : ['', 0];
        });
        $property = new \ReflectionProperty(RawMode::class, 'savedSnapshots');
        $property->setValue(null, ['/dev/probe-bsd' => 'iflag 4023b oflag 4']);
        try {
            $restore = new \ReflectionMethod(RawMode::class, 'restoreAtShutdown');
            $restore->invoke(null, \getmypid());
            self::assertSame([
                "stty -F '/dev/probe-bsd' 'iflag 4023b oflag 4' 2>/dev/null",
                "stty -f '/dev/probe-bsd' 'iflag 4023b oflag 4' 2>/dev/null",
            ], $seen);
            self::assertSame([], $property->getValue(), 'the backstop consumes the snapshot it restores');
        } finally {
            RawMode::resetForTesting();
        }
    }

    public function testEnableDisableWalksTheBsdFlagFallbackOnALiveTerminal(): void
    {
        // The stubbed pins prove the command order; this leg proves the
        // order survives a real stty process on a real tty discipline:
        // a shim stty earlier on PATH rejects -F and rewrites -f to the
        // GNU spelling, the OS seam claims Darwin, and raw mode must
        // still land on the pty slave and come back exactly.
        $result = $this->runPtyProbe('bsdshim');
        if (!\is_array($result) || isset($result['error'])) {
            self::markTestSkipped('live pty probe unavailable: ' . \json_encode($result));
        }
        if (isset($result['threw'])) {
            self::fail('the flag fallback threw: ' . \json_encode($result));
        }
        self::assertSame(0, $result['before_status'], 'shim -g read failed on the probe pty');
        self::assertSame(0, $result['mid_status']);
        self::assertSame(0, $result['after_status']);
        // GNU stty -g renders settings as hex bit-columns; field 3 is
        // lflag (ICANON = 0x02) — same reading as the roundtrip leg.
        $midLflag = \hexdec(\explode(':', (string) $result['mid'])[3] ?? 'ff');
        self::assertSame(0, $midLflag & 0x02, 'the -f fallback never reached the device (ICANON still set)');
        self::assertSame($result['before'], $result['after'], 'disable() must restore the exact snapshot through the fallback');
    }

    /** @return array<string, mixed>|null */
    private function runPtyProbe(string $mode): ?array
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return null;
        }
        $statusCheck = [];
        $foundStatus = -1;
        \exec('command -v script 2>/dev/null', $statusCheck, $foundStatus);
        if ($foundStatus !== 0 || $statusCheck === []) {
            return null;
        }
        $inner = \sprintf(
            'php %s %s',
            \escapeshellarg(__DIR__ . '/raw_mode_pty_probe.php'),
            \escapeshellarg($mode)
        );
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];
        $process = \proc_open(
            ['script', '-q', '-e', '-c', $inner, '/dev/null'],
            $descriptors,
            $pipes,
            \dirname(__DIR__, 2)
        );
        if (!\is_resource($process)) {
            return null;
        }
        try {
            $stdout = (string) \stream_get_contents($pipes[1]);
        } finally {
            \fclose($pipes[1]);
            \proc_close($process);
        }
        foreach (\explode("\n", $stdout) as $line) {
            $decoded = \json_decode($line, true);
            if (\is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }
}

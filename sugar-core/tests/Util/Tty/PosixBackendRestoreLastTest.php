<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util\Tty;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Tty\PosixBackend;
use SugarCraft\Pty\Posix\PosixPtySystem;

/**
 * {@see PosixBackend::restoreLast()} really does take a terminal back to the
 * state it snapshotted.
 *
 * ## WHAT THIS FILE USED TO ASSERT, AND WHY IT CHANGED
 *
 * WHAT IT SAID: two tests, described as verifying that `restoreLast()` uses a
 * Termios snapshot rather than an `stty -g` shell-out.
 *
 *   - `testRestoreLastRoundTripsViaPtyMaster()` opened a pty, applied raw mode
 *     to the MASTER, called `restoreLast()`, and then asserted that
 *     `isAtty()` was unchanged. `isAtty()` is a property of the device; it is
 *     true before and after anything. `restoreLast()` never touched that
 *     master at all -- it reads descriptor 0. The test passed identically
 *     before and after the round in which that descriptor was moved from 1 to
 *     0, which is the plainest possible demonstration that it did not observe
 *     the thing it was named for.
 *   - `testRestoreLastNoOpWithoutTtyStdin()` ended `assertTrue(true)`. Its
 *     comment claimed it verified that no shell-out was attempted; nothing in
 *     it could observe a shell-out, or anything else. It passed against a
 *     deleted method body.
 *
 * WHAT IS TRUE NOW: which DESCRIPTOR the snapshot comes from is pinned next
 * door by {@see PosixBackendRestoreLastDescriptorTest}, with descriptors 0 and
 * 1 arranged both ways round a terminal. What no test in this tree observed
 * was the ROUND TRIP -- that the second call re-applies what the first one
 * saved. This file is that, and nothing else.
 *
 * WHY THE FILE STILL EARNS ITS PLACE rather than being deleted: its subject
 * was never covered elsewhere, only its two bodies were empty. The sibling
 * file answers "which descriptor"; this one answers "and then what".
 *
 * ## What is NOT claimed any more
 *
 * The old "no `stty -g` shell-out is attempted" is gone, in both tests,
 * because nothing here can see a shell-out and writing that sentence over a
 * test that cannot is how the previous pair came to be trusted. What IS
 * observable is the effect, and the effect is what is asserted.
 *
 * The two legs added by sugar-core-107 ride the same probe harness:
 * overlapping instances on descriptor 0 must restore the terminal clean,
 * and a raw enable must seed the rescue slot so the first restoreLast()
 * already restores the pre-raw state. Both need a terminal on descriptor 0
 * and two live PosixBackend instances, which only a child process can
 * arrange for this class — hence probe modes, not in-process drives.
 */
final class PosixBackendRestoreLastTest extends TestCase
{
    private const PROBE = __DIR__ . '/restore_last_round_trip_probe.php';

    /** @var list<string> */
    private array $artifacts = [];

    /** @var list<\SugarCraft\Pty\Contract\MasterPty> */
    private array $masters = [];

    /** @var list<resource> */
    private array $handles = [];

    protected function setUp(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('PosixBackend is POSIX-only.');
        }
        if (!is_readable('/dev/ptmx') || !is_writable('/dev/ptmx')) {
            self::markTestSkipped('/dev/ptmx is unreadable/unwritable on this host.');
        }
        if (!\extension_loaded('ffi')) {
            self::markTestSkipped('ext-ffi is required for a termios snapshot.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->handles as $handle) {
            if (\is_resource($handle)) {
                fclose($handle);
            }
        }
        $this->handles = [];

        foreach ($this->masters as $master) {
            $master->close();
        }
        $this->masters = [];

        // Exact-path deletes only; /tmp is shared with sibling lanes' suites.
        foreach ($this->artifacts as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->artifacts = [];
    }

    /**
     * THE ROUND TRIP. Snapshot a cooked terminal, make it raw through
     * sugar-pty directly, and the second `restoreLast()` must put it back.
     *
     * The middle step deliberately does NOT go through `PosixBackend`: if the
     * same code both made the change and undid it, a pair of no-ops would
     * satisfy the assertion. `state_after_raw` is the control that says the
     * terminal really moved, and it is asserted before the restore is.
     */
    public function testTheSecondCallReAppliesWhatTheFirstOneSnapshotted(): void
    {
        $result = $this->runProbe('round-trip', withTerminalOnDescriptorZero: true);

        self::assertTrue($result['isatty_0'], 'descriptor 0 was not the terminal; the probe read something else');
        self::assertFalse($result['state_initial'], 'setup: the fixture terminal was already raw');
        self::assertTrue($result['snapshot_after_first'], 'the first call took no snapshot to restore');

        // The control: the terminal genuinely moved between the two calls.
        self::assertTrue($result['state_after_raw'], 'the terminal never became raw, so the restore proves nothing');

        self::assertFalse(
            $result['state_after_restore'],
            'the second restoreLast() did not put the terminal back; the snapshot was taken and '
                . 'never applied',
        );
        self::assertFalse(
            $result['snapshot_after_second'],
            'the snapshot survived being applied, so a third call would re-apply a stale one',
        );
    }

    /**
     * sugar-core-107: two instances overlapping on descriptor 0 must
     * restore the terminal CLEAN. The inner enable captures the
     * already-raw world; pre-fix its restore re-applied that raw
     * capture, and an outer-then-inner teardown left the terminal stuck
     * raw after every consumer believed it was clean. The cure mirrors
     * WindowsBackend's first-writer-wins leg: the second enable adopts
     * the outer snapshot, so every restore in the overlap applies the
     * true original.
     */
    public function testOverlappingInstancesOnDescriptorZeroRestoreClean(): void
    {
        $result = $this->runProbe('overlap-restore', withTerminalOnDescriptorZero: true);

        self::assertTrue($result['isatty_0'], 'descriptor 0 was not the terminal; the overlap did not happen on the rescue device');
        self::assertFalse($result['state_initial'], 'setup: the fixture terminal was already raw');
        self::assertTrue($result['state_after_outer_enable'], 'the outer enable did not reach the device');
        self::assertTrue(
            $result['snapshot_after_outer_enable'],
            'the enable must seed the rescue slot first-writer-wins, mirroring WindowsBackend::enableRawMode()',
        );
        self::assertTrue($result['state_after_inner_enable'], 'the inner enable did not keep the device raw');

        // The finding's order: outer restores first, then the inner
        // instance. This last row is the stranding the fix kills.
        self::assertFalse($result['state_after_outer_restore'], 'the outer restore did not take the terminal back');
        self::assertFalse(
            $result['state_after_inner_restore'],
            'the inner restore re-applied its raw capture and stranded the terminal in raw mode (sugar-core-107)',
        );
        self::assertTrue(
            $result['snapshot_after_both'],
            'the rescue slot belongs to restoreLast(); an instance restore must not drop the original it holds',
        );
    }

    /**
     * sugar-core-107 coherence leg: with a live raw session, the FIRST
     * restoreLast() call lands on the restore branch seeded by the
     * enable. Pre-fix it took the save branch and "saved" the raw mode
     * it was meant to undo — the same inconsistency sc-40 closed on the
     * Windows side (finding sugar-core-059).
     */
    public function testRestoreLastAfterARawEnableReplaysTheSeededOriginal(): void
    {
        $result = $this->runProbe('seeded-rescue', withTerminalOnDescriptorZero: true);

        self::assertTrue($result['isatty_0'], 'descriptor 0 was not the terminal; the rescue read something else');
        self::assertFalse($result['state_initial'], 'setup: the fixture terminal was already raw');
        self::assertTrue($result['state_after_raw'], 'the enable did not reach the device');
        self::assertFalse(
            $result['state_after_rescue'],
            'the first restoreLast() under a live raw session took the save branch instead of replaying the seeded original (sugar-core-107)',
        );
        self::assertFalse($result['snapshot_after_rescue'], 'a fired rescue clears its slot');
        self::assertFalse($result['state_final'], 'the instance teardown after the rescue must not move the device back to raw');
    }

    /**
     * With no terminal on descriptor 0, BOTH calls are the first call.
     *
     * The sibling file already pins that no snapshot is taken there. What it
     * does not cover is the SECOND call: with `$rescueSnapshot` still null,
     * the method must take the snapshot branch again rather than reaching the
     * apply branch with nothing in it. A body that swapped the two conditions
     * would still pass a single-call test.
     *
     * The round-trip test above is this one's known positive -- "no snapshot"
     * is also what a deleted method body produces, and the two run against
     * the same probe.
     */
    public function testTwoCallsWithoutATerminalOnDescriptorZeroTakeNoSnapshotAndDoNotThrow(): void
    {
        $result = $this->runProbe('no-tty-twice', withTerminalOnDescriptorZero: false);

        self::assertFalse($result['isatty_0'], 'descriptor 0 was a terminal; this fixture cannot discriminate');
        self::assertFalse($result['snapshot_after_first'], 'a snapshot was taken from a pipe');
        self::assertFalse($result['snapshot_after_second'], 'the second call produced a snapshot from a pipe');
    }

    /**
     * WHICH VERB the second call uses on the snapshot, pinned with no
     * terminal at all — the rescue-path twin of
     * {@see PosixBackendInjectedTermiosTest::testRestoreReplaysTheSavedSnapshot()}.
     *
     * WHY AN INJECTION PIN AND NOT ONLY THE REAL-PTY PROBE ABOVE: on the FFI
     * backend `apply()` and `restore()` are one and the same syscall, so the
     * pty round trip cannot tell the two spellings apart; they differ exactly
     * on the `stty` fallback, whose `apply()` opens `if (!$this->raw) {
     * return; }` — and a `current()` snapshot is never raw (the table is in
     * `PosixBackend::restore()`'s doc-block). A real-pty stty fixture cannot
     * reach this branch either, because `SttyTermios::runStty()` gives the
     * stty grandchild a pipe on fd 0, so `-F /dev/fd/0` from inside a probe
     * child names the pipe, not the terminal — a sugar-pty property, measured
     * while writing this test, and out of this file's scope. The spy is the
     * honest deterministic seam: it records WHICH method `restoreLast()`
     * called on the injected snapshot. `apply()` there is the bug this commit
     * fixes; only `restore()` is correct on both backends.
     */
    public function testTheSecondCallRestoresTheRescueSnapshotInsteadOfApplyingIt(): void
    {
        $property = (new \ReflectionClass(PosixBackend::class))->getProperty('rescueSnapshot');
        $previous = $property->getValue();
        $spy      = new RescueSpyTermios();
        $property->setValue(null, $spy);

        try {
            PosixBackend::restoreLast();
        } finally {
            $property->setValue(null, $previous);
        }

        self::assertSame(
            1,
            $spy->restoreCalls,
            'the second restoreLast() must call restore() on the snapshot — apply() on a '
                . 'SttyTermios snapshot is a silent no-op, which left stty-fallback hosts stuck in raw mode',
        );
        self::assertSame(
            0,
            $spy->applyCalls,
            'the second restoreLast() must not call apply() on the snapshot',
        );
        self::assertNull(
            $property->getValue(),
            'the snapshot must be cleared after being replayed, or a third call re-applies a stale one',
        );
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Read every given pipe to EOF without letting either starve the other.
     *
     * @param  array<int, resource> $pipes
     * @return array{0:string, 1:string} stdout, stderr in that order
     */
    private function drain(array $pipes): array
    {
        $buffers = [1 => '', 2 => ''];
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        while ($pipes !== []) {
            $read   = array_values($pipes);
            $write  = null;
            $except = null;
            // A timeout rather than a block, so a child that neither writes
            // nor exits fails the test on proc_close()'s status instead of
            // hanging the suite forever.
            if (@stream_select($read, $write, $except, 5) === false) {
                break;
            }
            if ($read === []) {
                break;
            }
            foreach ($read as $ready) {
                $key = array_search($ready, $pipes, true);
                if ($key === false) {
                    continue;
                }
                $chunk = fread($ready, 8192);
                if ($chunk === false || $chunk === '') {
                    if (feof($ready)) {
                        fclose($ready);
                        unset($pipes[$key]);
                    }
                    continue;
                }
                $buffers[$key] .= $chunk;
            }
        }

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return [$buffers[1], $buffers[2]];
    }

    private function runProbe(string $mode, bool $withTerminalOnDescriptorZero): array
    {
        self::assertFileExists(self::PROBE);

        $pair      = (new PosixPtySystem())->open();
        $this->masters[] = $pair->master();
        $slavePath = $pair->slave()->path();

        $slave = fopen($slavePath, 'r+');
        if ($slave === false) {
            self::markTestSkipped('could not open the pty slave path ' . $slavePath);
        }
        $this->handles[] = $slave;

        $resultFile = tempnam(sys_get_temp_dir(), 'sc_core_r54a_roundtrip_' . $mode . '_');
        self::assertIsString($resultFile);
        $this->artifacts[] = $resultFile;

        $spec = $withTerminalOnDescriptorZero
            ? [0 => $slave, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']]
            : [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        $process = proc_open(
            [\PHP_BINARY, self::PROBE, $mode, $slavePath, $resultFile],
            $spec,
            $pipes,
        );
        self::assertIsResource($process, 'could not start the probe child');

        if (isset($pipes[0])) {
            fclose($pipes[0]);
        }

        // BOTH output pipes are drained together. Reading one to EOF while
        // the other goes unread is a deadlock with a delay fuse on it: the
        // child blocks once it has filled the unread pipe's buffer, and the
        // parent is blocked waiting for an EOF that the stalled child will
        // never send. It cannot bite today because this probe writes nothing
        // to stdout -- which is exactly the problem, because the first
        // var_dump() someone adds while debugging this test is what arms it,
        // and the symptom is a hung suite rather than a failed assertion.
        [$stdout, $stderr] = $this->drain([1 => $pipes[1], 2 => $pipes[2]]);
        unset($stdout);

        $exit = proc_close($process);

        self::assertSame(0, $exit, "the probe child did not finish.\nstderr: " . $stderr);

        $raw = file_get_contents($resultFile);
        self::assertIsString($raw);
        self::assertNotSame('', $raw, 'the probe child wrote no results; stderr: ' . $stderr);

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, 'the probe child wrote something that is not JSON: ' . $raw);
        self::assertSame('PROBE-RAN', $decoded['control'] ?? null, 'the probe body did not run to the end');

        // THE CHILD'S INSTRUMENT, not just its output. Every raw/not-raw row
        // the child reports is a claim about what its flag matcher did NOT
        // see, and a matcher that matched nothing would answer "not raw"
        // forever -- which the restore assertion would then pass for free.
        // The child computes this from a synthetic reading carrying the
        // ECHO-lookalike trap, so it is a fact about the matcher rather than
        // about the host's stty. See SttyReading for what the trap is and for
        // the mutation that proved the previous substring form asserted
        // nothing.
        self::assertTrue(
            $decoded['matcher_discriminates'] ?? null,
            'the probe child\'s raw-mode matcher cannot tell a cleared ECHO from the '
                . 'ECHO-prefixed flags that look like one, so none of its state rows are evidence',
        );

        return $decoded;
    }
}

/**
 * Records WHICH verb the rescue path uses on the snapshot it holds.
 *
 * Mirrors the shape of `SpyTermios` in {@see PosixBackendInjectedTermiosTest}
 * — same idea, different file, so the two never load-order against each
 * other under `--filter`. Only apply()/restore() counting matters here; the
 * remaining contract members are inert because `restoreLast()`'s second-call
 * branch touches nothing else before clearing the static.
 */
final class RescueSpyTermios implements \SugarCraft\Pty\Contract\Termios
{
    public int $applyCalls = 0;

    public int $restoreCalls = 0;

    public function current(): \SugarCraft\Pty\Contract\Termios
    {
        return $this;
    }

    public function makeRaw(): \SugarCraft\Pty\Contract\Termios
    {
        return $this;
    }

    public function apply(int $when = self::TCSANOW): void
    {
        $this->applyCalls++;
    }

    public function restore(): void
    {
        $this->restoreCalls++;
    }

    public function isAtty(): bool
    {
        return false;
    }
}

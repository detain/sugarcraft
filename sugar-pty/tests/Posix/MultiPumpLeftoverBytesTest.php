<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Recorder;
use SugarCraft\Pty\Posix\MultiPump;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\PumpOptions;

use function bin2hex;
use function fclose;
use function fopen;
use function fread;
use function is_executable;
use function is_file;
use function posix_mkfifo;
use function random_bytes;
use function strlen;
use function stream_set_blocking;
use function sys_get_temp_dir;
use function unlink;

/**
 * The byte ledger of {@see MultiPump} (plan row P1-8-REST).
 *
 * Before this row the multiplexer counted master reads in a PRIVATE field
 * that only the deadline exception leaked, and the back-pressure leftovers
 * parked in each session's pendingSink were invisible from outside. Three
 * additive accessors — readBytes(), pendingBytes() and droppedBytes() —
 * expose the same conservation law the pump siblings already publish:
 * recorded bytes = delivered + dropped, with leftovers owed while a stalled
 * sink is being awaited. These pins establish the arithmetic on the sync
 * path; PumpDroppedBytesTest keeps the ReactPump half.
 *
 * PTY-gated and self-bounded: every loop carries its own wall-clock budget
 * so an unexpected stall fails fast long before the HangWatchdog bites, and
 * no loop or timer is ever armed (the shared loop stays residue-free).
 */
final class MultiPumpLeftoverBytesTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    /** Flood size that guarantees the 64 KiB pipe fills under a stalled reader. */
    private const FLOOD_BYTES = 400_000;

    /** Hard ceiling on the leftover-driving tick loop (seconds). */
    private const LOOP_BUDGET_SEC = 3.0;

    /** @var list<string> */
    private array $fifos = [];

    protected function tearDown(): void
    {
        foreach ($this->fifos as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->fifos = [];
        parent::tearDown();
    }

    public function testTheLedgerAgreesWithTheRecorderOnACleanRun(): void
    {
        $this->requireShell();
        $pair = (new PosixPtySystem())->open(80, 24);
        $stdout = fopen('php://temp', 'r+');
        $this->assertIsResource($stdout);

        try {
            $child = $pair->slave()->spawn(['/bin/sh', '-c', 'printf hello']);
            $ledger = new MultiPumpByteLedger();
            $pump = new MultiPump();
            $pump->add($pair->master(), $stdout, $child, (new PumpOptions())->withRecorder($ledger));

            $pump->run();

            // The recorder and the public counter watched the very same
            // master reads — equality here is the accessor being honest.
            self::assertGreaterThan(0, $pump->readBytes());
            self::assertSame($ledger->outputBytes, $pump->readBytes(), 'readBytes() must mirror every recorded master read');
            self::assertSame(0, $pump->pendingBytes(), 'nothing is owed once the session is done');
            self::assertSame(0, $pump->droppedBytes(), 'a live sink must never lose bytes');
        } finally {
            $pair->master()->close();
            fclose($stdout);
        }
    }

    public function testPendingBytesCountsTheBackPressureLeftovers(): void
    {
        $this->requireShell();
        [$sink, $reader] = $this->stalledPipe();
        $pair = (new PosixPtySystem())->open(80, 24);
        $child = null;

        try {
            // A flood that outruns the 64 KiB pipe while nobody drains it:
            // writes go short, the remainder parks in the session ledger.
            $child = $pair->slave()->spawn([
                '/bin/sh', '-c', 'head -c ' . self::FLOOD_BYTES . ' /dev/zero | tr "\\0" a; sleep 30',
            ]);
            $pump = new MultiPump();
            $id = $pump->add($pair->master(), $sink, $child);

            // Self-bounded: the pump deadline caps total pump time and the
            // wall budget caps the loop, so an unexpected stall fails fast
            // long before the HangWatchdog would ever bite.
            $deadline = microtime(true) + self::LOOP_BUDGET_SEC;
            while (
                $pump->pendingBytes() === 0
                && !$pump->allDone()
                && microtime(true) < $deadline
            ) {
                $pump->tick();
            }

            self::assertGreaterThan(0, $pump->pendingBytes(), 'a stalled sink must park leftovers the accessor can count');
            self::assertSame(
                $pump->pendingBytes($id),
                $pump->pendingBytes(),
                'with one session the per-id count must equal the total'
            );

            // Everything read is either sitting in the pipe, owed in the
            // session, or dropped — the counters cannot double-count a byte.
            $delivered = strlen($this->drain($reader));
            self::assertSame(
                $pump->readBytes(),
                $delivered + $pump->pendingBytes() + $pump->droppedBytes(),
                'read bytes must split exactly into delivered + owed + dropped'
            );
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(9);
                $child->wait();
            }
            $pair->master()->close();
            fclose($sink);
            fclose($reader);
        }
    }

    public function testPendingBytesRefusesAnUnregisteredId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MultiPump())->pendingBytes(999);
    }

    public function testDroppedBytesCountsTheChunksANonexistentReaderRefused(): void
    {
        $this->requireShell();
        [$sink, $reader] = $this->stalledPipe();
        fclose($reader); // every write to the pipe now answers EPIPE
        $pair = (new PosixPtySystem())->open(80, 24);
        $child = null;

        try {
            $child = $pair->slave()->spawn(['/bin/sh', '-c', 'printf hello']);
            $ledger = new MultiPumpByteLedger();
            $pump = new MultiPump();
            $pump->add($pair->master(), $sink, $child, (new PumpOptions())->withRecorder($ledger));

            $pump->run();

            // The sink is dead from the first chunk: nothing was delivered,
            // so the whole lifetime count must have landed in droppedBytes().
            self::assertGreaterThan(0, $pump->droppedBytes(), 'an EPIPE write must count the refused chunk as dropped');
            self::assertSame($ledger->outputBytes, $pump->droppedBytes(), 'every recorded read died at the sink');
            self::assertSame(0, $pump->pendingBytes(), 'a torn-down session owes nothing');
        } finally {
            if ($child !== null && !$child->exited()) {
                $child->kill(9);
                $child->wait();
            }
            $pair->master()->close();
            fclose($sink);
        }
    }

    private function requireShell(): void
    {
        $this->requireBasePtyCapability();
        if (!is_executable('/bin/sh')) {
            $this->markTestSkipped('no /bin/sh available');
        }
    }

    /**
     * A FIFO with no reader draining it, plus the handle that keeps it from
     * EOFing. The write end is non-blocking so a full pipe answers short
     * writes (leftovers) instead of parking the test inside fwrite().
     *
     * @return array{0: resource, 1: resource}
     */
    private function stalledPipe(): array
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo unavailable');
        }
        $path = sys_get_temp_dir() . '/sugar-pty-left-' . bin2hex(random_bytes(6));
        if (!@posix_mkfifo($path, 0600)) {
            $this->markTestSkipped('mkfifo failed: ' . (error_get_last()['message'] ?? 'unknown'));
        }
        $this->fifos[] = $path;
        // Open the read side first (O_RDONLY open on a FIFO blocks until a
        // writer arrives) and the write side second, exactly like the
        // stalled-sink harness in PumpDroppedBytesTest.
        $reader = @fopen($path, 'r+'); // r+ never blocks and holds a reader
        $this->assertIsResource($reader);
        $sink = @fopen($path, 'w');
        $this->assertIsResource($sink);
        $this->assertTrue(stream_set_blocking($sink, false), 'stalled sink must be non-blocking');
        return [$sink, $reader];
    }

    /**
     * Pull everything the pipe accepted so far; the r+ reader never EOFs.
     */
    private function drain($reader): string
    {
        stream_set_blocking($reader, false);
        $buffer = '';
        while (false !== ($chunk = fread($reader, 65536))) {
            $buffer .= $chunk;
            if ($chunk === '') {
                break;
            }
        }
        return $buffer;
    }
}

/**
 * Counts output bytes the way the pump's Recorder contract allows an
 * observer to — deliberately distinct in name and shape from the counting
 * recorder in PumpDroppedBytesTest (no cross-file class collision, no
 * one-token helper drift).
 */
final class MultiPumpByteLedger implements Recorder
{
    public int $outputBytes = 0;

    public function recordResize(int $columns, int $rows): void
    {
    }

    public function recordInputBytes(string $bytes): void
    {
    }

    public function recordOutput(string $bytes): void
    {
        $this->outputBytes += strlen($bytes);
    }

    public function recordQuit(): void
    {
    }

    public function close(): void
    {
    }
}

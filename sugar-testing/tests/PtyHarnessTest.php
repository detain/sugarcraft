<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Testing\PtyHarness;

/**
 * @covers \SugarCraft\Testing\PtyHarness
 *
 * The live arms run only where the honest gate passes (ext-ffi, ext-pcntl,
 * a working /dev/ptmx); elsewhere they skip with the NAMED reason, which is
 * the same contract the candy-top/candy-files suites rely on.
 */
final class PtyHarnessTest extends TestCase
{
    public function testUnavailableEitherIsSilentOrNamesAReason(): void
    {
        $why = PtyHarness::unavailable();

        $this->assertTrue(
            $why === null || (is_string($why) && $why !== ''),
            'unavailable() must be null (capable) or a non-empty named reason',
        );
    }

    public function testUnavailableDoesNotHardRequireExtPosix(): void
    {
        // The reconciled signal truth: kills go through Child::kill (Libc FFI),
        // so a host without ext-posix must not be refused outright.
        $reason = extension_loaded('posix') ? '' : PtyHarness::unavailable();

        $this->assertStringNotContainsString('posix', $reason,
            'the capability gate must not name ext-posix as a hard need');
    }

    public function testEchoRoundTripReadsTheNeedleAndReapsClean(): void
    {
        $this->requirePty();

        $run = PtyHarness::start([PHP_BINARY, '-r', 'echo "hello-harness\\n";']);
        $this->assertGreaterThan(0, $run->pid());
        $this->assertTrue($run->readUntil('hello-harness', 15.0), 'the echo lands on the pty; ' . $run->liveState());
        $this->assertSame(0, $run->reap(10.0));
        $this->assertStringContainsString('exited code 0', $run->liveState());
        $this->assertStringContainsString('hello-harness', $run->output());
    }

    public function testWriteFlowsToTheChildAndReadUntilCountCountsFrames(): void
    {
        $this->requirePty();

        $run = PtyHarness::start([
            PHP_BINARY, '-r',
            'while (($l = fgets(STDIN)) !== false) { echo "> " . $l; }',
        ]);
        $run->write("one\ntwo\n");
        $this->assertTrue($run->readUntilCount("\n", 2, 15.0), 'two program echoes (a canonical tty adds more); ' . $run->liveState());
        $this->assertTrue($run->readUntil('> two', 5.0), 'the second echo arrives; ' . $run->liveState());
        $run->reap(10.0);
    }

    public function testReadUntilCountDrainsTheTailAfterAQuickExit(): void
    {
        $this->requirePty();

        // The child is gone before the count is complete: the exit arm must
        // flush the pty buffer (drainUntilQuiet) or the frames read as missing.
        $run = PtyHarness::start([PHP_BINARY, '-r', 'echo "a\\nb\\nc\\n";']);
        $this->assertTrue($run->readUntilCount("\n", 3, 15.0), 'the tail flushes after exit; ' . $run->liveState());
        $run->reap(10.0);
    }

    public function testDrainUntilQuietReturnsOnAQuietStream(): void
    {
        $this->requirePty();

        $run = PtyHarness::start([PHP_BINARY, '-r', 'echo "quiet-tail\\n"; usleep(200000);']);
        $this->assertTrue($run->readUntil('quiet-tail', 15.0));
        $run->drainUntilQuiet();
        $this->assertStringContainsString('quiet-tail', $run->output());
        $this->assertSame(0, $run->reap(10.0));
    }

    public function testSignalTerminatesALiveChildThroughTheContractKill(): void
    {
        $this->requirePty();

        $run = PtyHarness::start([PHP_BINARY, '-r', 'sleep(30);']);
        $run->signal(Child::SIGTERM);
        $code = $run->reap(10.0);
        $this->assertNotNull($code, 'a SIGTERM child is reaped under the deadline: ' . $run->liveState());
        $this->assertSame(128 + Child::SIGTERM, $code, 'signal death reports under the 128+sig convention');
    }

    public function testReapBoundsAnOverrunWithNullAndAKill(): void
    {
        $this->requirePty();

        $run = PtyHarness::start([PHP_BINARY, '-r', 'sleep(30);']);
        $this->assertNull($run->reap(0.5), 'a child that ignores a short deadline is SIGKILLed and reports null');
    }

    private function requirePty(): void
    {
        $why = PtyHarness::unavailable();
        if ($why !== null) {
            self::markTestSkipped('live-pty tests unavailable: ' . $why);
        }
    }
}

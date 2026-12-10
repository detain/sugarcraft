<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Git\Platform;

/**
 * Behavior pins for the Platform seam after the P4-6a unification: the
 * bounded killer steps run atop sugar-async ChildRun, and the POSIX path
 * walk defers to the shared Locator law. runBounded is deliberately private
 * (the killers are the only consumer), so the pins enter through reflection
 * exactly as the class's own contract expects — what is pinned is the ANSWER
 * shape (bool, bounded, never throws), not the call path.
 *
 * The Windows-shaped resolveSpawnProgram/findExecutable simulation legs live
 * in ProcessTest and ride untouched: the Windows branch of findExecutable
 * stays app-local BY CHOICE (fixed .exe/.cmd/.bat/.com order and host-
 * independent join — Locator derives both from the host it runs on).
 */
final class PlatformChildRunTest extends TestCase
{
    /** @param non-empty-list<string> $argv */
    private function bounded(array $argv, float $bound = 10.0): bool
    {
        $method = new \ReflectionMethod(Platform::class, 'runBounded');
        $method->setAccessible(true);

        return $method->invoke(null, $argv, $bound);
    }

    public function testZeroExitAnswersTrue(): void
    {
        $this->assertTrue($this->bounded(['true']));
    }

    public function testNonZeroExitAnswersFalse(): void
    {
        $this->assertFalse($this->bounded(['false']));
    }

    public function testExplicitFailureCodeAnswersFalse(): void
    {
        $this->assertFalse($this->bounded(['sh', '-c', 'exit 3']));
    }

    public function testAChildIgnoringTerminateIsStillKilledWithinTheBound(): void
    {
        // The boundedness improvement the library ladder brings: a child
        // that traps SIGTERM used to sit out proc_close's mercy; now the
        // TERM window expires, KILL lands, and the answer is a quiet false.
        $start = microtime(true);
        $answer = $this->bounded(['sh', '-c', 'trap "" TERM; sleep 30'], 0.2);
        $wall = microtime(true) - $start;

        $this->assertFalse($answer);
        $this->assertLessThan(8.0, $wall, 'the kill rung must land, not hang');
    }

    public function testQuietChildSeesImmediateEndOfInput(): void
    {
        // cat with no stdin input must NOT wait for a terminal — the null
        // payload closes the pipe at once, so cat exits 0 on immediate EOF.
        $this->assertTrue($this->bounded(['sh', '-c', 'cat'], 5.0));
    }

    public function testUnspawnableProgramAnswersFalseWithoutThrowing(): void
    {
        // The killers' contract: a failed probe is a silent absence, never
        // an exception surfacing through a teardown path.
        $this->assertFalse($this->bounded(['/nonexistent/dir/candy-git-probe']));
    }

    public function testPosixWalkDefersThroughTheSharedLocatorLaw(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('the POSIX delegation lane is host-POSIX; '
                . 'the Windows walk stays app-local by design');
        }

        // A real host binary resolves through the delegated walk...
        $this->assertNotNull(Platform::posix()->findExecutable('sh'));
        // ...an absent name is null on any list, and the empty-name and
        // separator-as-name rules are Locator's own contract.
        $this->assertNull(Platform::posix()->findExecutable('definitely-not-a-binary-xyz'));
        $this->assertNull(Platform::posix()->findExecutable(''));
    }

    public function testEmptyPathListAnswersNullWithoutWalking(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX delegation lane only');
        }

        // The pre-delegation '' guard: an explicitly empty list is answered
        // null at the seam, before Locator and before any directory touch.
        // (Passed as the $path argument directly — no environment tampering,
        // no contamination for sibling tests in the same shard.)
        $this->assertNull(Platform::posix()->findExecutable('sh', ''));
    }
}

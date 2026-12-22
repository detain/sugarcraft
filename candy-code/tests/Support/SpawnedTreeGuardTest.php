<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\SpawnedTreeGuard;

/** The guard kills what it still holds when it goes away, and nothing else. */
final class SpawnedTreeGuardTest extends TestCase
{
    /** @var resource */
    private $child;

    private int $pid;

    protected function setUp(): void
    {
        if (!\function_exists('posix_kill')) {
            self::markTestSkipped('needs ext-posix');
        }
        $child = proc_open(['sleep', '300'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($child);
        $this->child = $child;
        $this->pid = proc_get_status($child)['pid'];
    }

    protected function tearDown(): void
    {
        if (isset($this->child)) {
            proc_terminate($this->child, 9);
            proc_close($this->child);
        }
    }

    public function testAHeldChildDiesWithTheGuard(): void
    {
        $guard = new SpawnedTreeGuard();
        self::assertFalse($guard->held());
        $guard->hold($this->pid);
        self::assertTrue($guard->held());

        unset($guard);

        self::assertFalse($this->isRunning());
    }

    public function testAReleasedChildLivesOn(): void
    {
        $guard = new SpawnedTreeGuard();
        $guard->hold($this->pid);
        $guard->release();

        unset($guard);

        self::assertTrue($this->isRunning());
    }

    /** A forked sibling's copy of the guard ends with the fork; the command is still the parent's. */
    public function testAnotherProcessesCopyKillsNothing(): void
    {
        $guard = new SpawnedTreeGuard();
        $guard->hold($this->pid);
        (new \ReflectionProperty($guard, 'ownerPid'))->setValue($guard, getmypid() + 1);

        unset($guard);

        self::assertTrue($this->isRunning());
    }

    private function isRunning(): bool
    {
        $stat = @file_get_contents("/proc/{$this->pid}/stat");

        return $stat !== false && !str_contains($stat, ') Z ');
    }
}

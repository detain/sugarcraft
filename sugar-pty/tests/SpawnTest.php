<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Posix\PosixChild;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\PtyException;
use SugarCraft\Pty\Spawn;

final class SpawnTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    private function requirePtySyscalls(): void
    {
        $this->requireBasePtyCapability();
        if (!\is_executable('/bin/true') || !\is_executable('/bin/false')) {
            $this->markTestSkipped('/bin/true and /bin/false are required for spawn tests.');
        }
    }

    public function testSpawnTrueReturnsZeroExit(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $child = $pair->slave()->spawn(['/bin/true']);
            $this->assertInstanceOf(PosixChild::class, $child);
            $this->assertGreaterThan(0, $child->pid, 'pid should be a real process id');
            $this->assertSame(0, $child->wait());
            $this->assertTrue($child->exited());
            $this->assertSame(0, $child->exitCode());
        } finally {
            $pty->close();
        }
    }

    public function testSpawnFalseReturnsNonZeroExit(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $child = $pair->slave()->spawn(['/bin/false']);
            $exit = $child->wait();
            $this->assertNotSame(0, $exit, '/bin/false must report a non-zero exit code');
            $this->assertSame(1, $exit, '/bin/false convention is exit 1');
        } finally {
            $pty->close();
        }
    }

    public function testWaitIsIdempotent(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $child = $pair->slave()->spawn(['/bin/true']);
            $first  = $child->wait();
            $second = $child->wait();
            $third  = $child->wait();
            $this->assertSame($first, $second);
            $this->assertSame($second, $third);
        } finally {
            $pty->close();
        }
    }

    public function testExitedFlipsOnceChildTerminates(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            // Sleep just long enough that the child is reliably running
            // when exited() is first polled, but short enough not to
            // bloat the test runtime — 50 ms is a comfortable margin.
            $child = $pair->slave()->spawn(['/bin/sh', '-c', 'sleep 0.05']);
            $child->wait();
            $this->assertTrue($child->exited());
            $this->assertNotNull($child->exitCode());
        } finally {
            $pty->close();
        }
    }

    public function testSpawnInheritsCustomEnv(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            // /bin/sh -c 'exit ${MY_CODE:-7}' propagates a custom env
            // var into the exit code so we can observe env passing
            // without needing to read PTY output (PR4 territory).
            $child = $pair->slave()->spawn(
                ['/bin/sh', '-c', 'exit ${MY_CODE:-7}'],
                ['MY_CODE' => '3'],
            );
            $this->assertSame(3, $child->wait());
        } finally {
            $pty->close();
        }
    }

    public function testSpawnWithEmptyCmdRejects(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $this->expectException(\InvalidArgumentException::class);
            $pair->slave()->spawn([]);
        } finally {
            $pty->close();
        }
    }

    public function testSpawnOnClosedPtyThrows(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        $pty->close();

        $this->expectException(PtyException::class);
        $pair->slave()->spawn(['/bin/true']);
    }

    public function testChildRejectsNonResource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PosixChild(123, 'not-a-resource');
    }

    public function testSpawnHelperIsNotInstantiable(): void
    {
        $reflection = new \ReflectionClass(Spawn::class);
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate(), 'Spawn must not be instantiable');
    }

    public function testSpawnRunsChildInRequestedCwd(): void
    {
        $this->requirePtySyscalls();

        // /bin/pwd (the external binary, not the shell builtin) reads the
        // child's ACTUAL working directory — a null-cwd regression would
        // leave the child in the parent's cwd, and $PWD inherited through
        // the env could not be trusted to say otherwise.
        $dir = \realpath(\sys_get_temp_dir());
        $this->assertNotFalse($dir);

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $child = $pair->slave()->spawn(
                ['/bin/sh', '-c', 'test "$(/bin/pwd)" = ' . \escapeshellarg($dir)],
                cwd: $dir,
            );
            $this->assertSame(0, $child->wait(), 'child must run with its cwd at the requested directory');
        } finally {
            $pty->close();
        }
    }

    public function testSpawnRefusesNonExistentCwd(): void
    {
        $this->requirePtySyscalls();

        $missing = \sys_get_temp_dir() . '/sugar-pty-no-such-dir-' . \uniqid('', true);

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $this->expectException(PtyException::class);
            $this->expectExceptionMessageMatches('/working directory.*does not exist or is not a directory/');
            $pair->slave()->spawn(['/bin/true'], cwd: $missing);
        } finally {
            $pty->close();
        }
    }

    public function testCwdRefusalHappensBeforeGeometryIsTouched(): void
    {
        $this->requirePtySyscalls();

        // The refusal must be the FIRST thing the spawn does: a caller whose
        // cwd was rejected must not also find the pair resized (the geometry
        // write is a side effect on shared state, and a refused call is no
        // call at all).
        $pair = (new PosixPtySystem())->open(cols: 120, rows: 50);
        $pty = $pair->master();
        try {
            try {
                $pair->slave()->spawn(['/bin/true'], cols: 90, cwd: '/definitely/not/here-' . \uniqid('', true));
                $this->fail('expected the named cwd refusal');
            } catch (PtyException) {
                // expected
            }
            $size = $pty->size();
            $this->assertSame(120, $size['cols'], 'a refused spawn must not have resized the pair');
            $this->assertSame(50, $size['rows']);
        } finally {
            $pty->close();
        }
    }
}

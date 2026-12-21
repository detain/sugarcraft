<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use ReflectionMethod;
use SugarCraft\Core\WorkerPool;

/**
 * M07 (sugar-core-043): createWorkerScript() tempnams into the SHARED system
 * temp dir, and the only unlink lives in releaseWorkerAfterReap() — a parent
 * SIGKILLed or aborted mid-flight never runs it and strands its script there
 * forever. The cure is an age-bounded (~24h) opportunistic sweep on create.
 * These pins drive the real createWorkerScript() and hold its two edges: an
 * ancient stranded script is removed by a fresh create, a young sibling
 * survives it.
 */
final class WorkerPoolScriptSweepTest extends TestCase
{
    private StreamSelectLoop $loop;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function testFreshCreateRemovesAnAncientStrandedScript(): void
    {
        $stale = $this->seedScript(25 * 3600);

        $this->createScript();

        $this->assertFileDoesNotExist(
            $stale,
            'a script past the 24h sweep bound must be removed by a fresh create'
        );
    }

    public function testFreshCreateSparesAYoungSibling(): void
    {
        $young = $this->seedScript(60);

        $this->createScript();

        $this->assertFileExists(
            $young,
            'a young sc_worker_* may belong to a concurrent pool and must survive the sweep'
        );
    }

    private function createScript(): string
    {
        $pool = new WorkerPool($this->loop, 1);
        $write = new ReflectionMethod($pool, 'createWorkerScript');
        $script = $write->invoke($pool);
        $this->assertIsString($script, 'createWorkerScript() must write the child script');
        $this->paths[] = $script;

        return $script;
    }

    /** Seed a file carrying the pool's own tempnam prefix at the given age. */
    private function seedScript(int $ageSeconds): string
    {
        $path = sys_get_temp_dir() . '/sc_worker_' . bin2hex(random_bytes(6));
        $this->paths[] = $path;
        $this->assertNotFalse(file_put_contents($path, '<?php'));
        $this->assertTrue(touch($path, time() - $ageSeconds));
        // The sweep stats these paths in THIS process; drop the cached stat
        // the seeding above left behind so it sees the back-dated mtime.
        clearstatcache();

        return $path;
    }
}

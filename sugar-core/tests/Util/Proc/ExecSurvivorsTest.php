<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util\Proc;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Proc\ExecSurvivors;

/** That a whole exec ends is tested in ProgramExecCaptureTest; this is about what must be left alone. */
final class ExecSurvivorsTest extends TestCase
{
    /** @var list<resource> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!is_dir('/proc/self/fd') || !\function_exists('posix_kill')) {
            self::markTestSkipped('needs /proc and ext-posix');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            proc_terminate($child, 9);
            proc_close($child);
        }
    }

    public function testNoProcessOfAnotherExecIsFoundOrSignaled(): void
    {
        [$mine, $pipes] = $this->start(['sleep', '300']);
        [$other] = $this->start(['sleep', '300']);
        $survivors = new ExecSurvivors($mine, $pipes);

        self::assertSame([], $survivors->find(childReaped: false), 'the child itself is the caller\'s to end');
        $survivors->signal(9, childReaped: false);
        self::assertTrue(proc_get_status($this->children[1])['running'], "{$other} belongs to someone else");
        self::assertTrue(proc_get_status($this->children[0])['running']);
    }

    /** After the wait the number may name any process, so nothing is followed from it. */
    public function testTheChildrenOfAReapedPidAreNotFollowed(): void
    {
        [$shell, $pipes] = $this->start(['sh', '-c', 'sleep 300 >/dev/null 2>&1 & echo $!; wait']);
        $sleep = (int) fgets($pipes[1]);

        self::assertSame([$sleep], (new ExecSurvivors($shell, []))->find(childReaped: false));
        self::assertSame([], (new ExecSurvivors($shell, []))->find(childReaped: true));
        $survivors = new ExecSurvivors($shell, []);
        $survivors->find(childReaped: false);
        self::assertSame([$sleep], $survivors->find(childReaped: true), 'one found before is known by its start time');
        $survivors->signal(9, childReaped: false);
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: array<int, resource>}
     */
    private function start(array $argv): array
    {
        $child = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        $this->children[] = $child;

        return [proc_get_status($child)['pid'], $pipes];
    }
}

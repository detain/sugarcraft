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
        [$mine, $pipes, $mark] = $this->start(['sleep', '300']);
        [$other] = $this->start(['sleep', '300']);
        $survivors = new ExecSurvivors($mine, $pipes, $mark);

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

        self::assertSame([$sleep], (new ExecSurvivors($shell, [], ''))->find(childReaped: false));
        self::assertSame([], (new ExecSurvivors($shell, [], ''))->find(childReaped: true));
        $survivors = new ExecSurvivors($shell, [], '');
        $survivors->find(childReaped: false);
        self::assertSame([$sleep], $survivors->find(childReaped: true), 'one found before is known by its start time');
        $survivors->signal(9, childReaped: false);
    }

    /**
     * What `ssh` does with the master of a shared connection: a process that ran
     * before gets the exec's output pipe, and may start others that inherit it.
     */
    public function testAnOlderProcessThatGotThePipeAndWhatItStartsAreLeftAlone(): void
    {
        [$older, $itsPipes] = $this->start(['sh', '-c', 'read go; sleep 300 & echo $! >&2; wait']);
        // The exec writes to the same pipe, and leaves a process of its own behind.
        [$shell, $pipes, $mark] = $this->start(['sh', '-c', 'exec >"$0"; sleep 300 & echo $! >&2', "/proc/{$older}/fd/1"]);
        $orphan = (int) fgets($pipes[2]);
        fwrite($itsPipes[0], "go\n");
        $younger = (int) fgets($itsPipes[2]);
        try {
            while (proc_get_status($this->children[1])['running']) {
                usleep(1000);
            }
            foreach ([$older, $orphan, $younger] as $pid) {
                self::assertSame(readlink("/proc/{$older}/fd/1"), readlink("/proc/{$pid}/fd/1"), 'all three hold the pipe');
            }
            $survivors = new ExecSurvivors($shell, [$itsPipes[1]], $mark);

            self::assertSame([$orphan], $survivors->find(childReaped: true));
            $survivors->kill(childReaped: true);
            self::assertTrue(self::ends($orphan));
            self::assertTrue(proc_get_status($this->children[0])['running'], 'it ran before the exec');
            self::assertFalse(self::ended($younger), 'the exec did not start it');
        } finally {
            foreach ([$orphan, $younger] as $pid) {
                self::ended($pid) || posix_kill($pid, 9);
            }
        }
    }

    /** One that starts processes faster than /proc can be read. */
    public function testNothingStartedDuringTheKillEscapes(): void
    {
        $list = (string) tempnam(sys_get_temp_dir(), 'exec_survivors_');
        [$shell] = $this->start(['sh', '-c', '(i=0; while [ $i -lt 3000 ]; do sleep 60 >/dev/null 2>&1 & echo $! >>"$0"; i=$((i+1)); done) & wait', $list]);
        while ((int) @filesize($list) < 100) {
            usleep(1000);
            clearstatcache(true, $list);
        }

        (new ExecSurvivors($shell, [], ''))->kill(childReaped: false);
        proc_terminate($this->children[0], 9);
        while (proc_get_status($this->children[0])['running']) {
            usleep(1000);
        }
        $left = array_map(intval(...), file($list) ?: []);
        unlink($list);
        for ($i = 0; $i < 1000 && $left !== []; $i++) {
            usleep(5000);
            $left = array_filter($left, static fn (int $pid): bool => !self::ended($pid));
        }
        foreach ($left as $pid) {
            posix_kill($pid, 9);
        }

        self::assertSame([], array_values($left));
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

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: array<int, resource>, 2: string}
     */
    private function start(array $argv): array
    {
        [$child, $mark] = ExecSurvivors::mark(static function () use ($argv, &$pipes) {
            return proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        });
        self::assertIsResource($child);
        $this->children[] = $child;

        return [proc_get_status($child)['pid'], $pipes, $mark];
    }
}

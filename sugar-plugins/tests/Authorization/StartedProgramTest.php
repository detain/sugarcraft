<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\StartedProgram;
use SugarCraft\Plugins\Tests\Support\Scratch;

/** Signals only programs that this test, or a process it starts, has started. */
final class StartedProgramTest extends TestCase
{
    private string $dir;

    /** @var list<resource> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!\function_exists('posix_kill') || !\is_dir('/proc/self')) {
            self::markTestSkipped('needs ext-posix and /proc');
        }
        $this->dir = Scratch::dir('program');
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            \proc_terminate($child, 9);
            \proc_close($child);
        }
        Scratch::remove($this->dir);
    }

    /** @return array{0: resource, 1: int} */
    private function sleeper(): array
    {
        $child = \proc_open(['/bin/sleep', '300'], [], $pipes);
        self::assertIsResource($child);
        $this->children[] = $child;

        return [$child, \proc_get_status($child)['pid']];
    }

    public function testEndsTheProgramItWasGiven(): void
    {
        [$child, $pid] = $this->sleeper();
        $program = StartedProgram::track($pid, true);
        $program->kill();

        self::assertTrue(self::soon(static fn (): bool => !\proc_get_status($child)['running']));
        $program->finished();
        $program->kill();
    }

    public function testAStrangerWithTheSameIdIsLeftAlone(): void
    {
        [$child, $pid] = $this->sleeper();
        $program = StartedProgram::track($pid, true);
        // The id now belongs to a process that started at another time.
        (new \ReflectionProperty($program, 'started'))->setValue($copy = $this->withoutValues($program), '1');
        $copy->kill();
        $copy->finished();
        \usleep(20_000);
        self::assertTrue(\proc_get_status($child)['running']);

        $program->kill();
        self::assertTrue(self::soon(static fn (): bool => !\proc_get_status($child)['running']), 'the test can tell');
        $program->finished();
    }

    public function testWithoutProcOnlyAChildIsSignalled(): void
    {
        // Somebody else's process: its parent is a shell, not this process.
        $shell = \proc_open(['/bin/sh', '-c', 'sleep 300 & echo $!; read -r line; kill $!'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        self::assertIsResource($shell);
        try {
            $stranger = (int) \fgets($pipes[1]);
            self::assertGreaterThan(1, $stranger);
            $program = StartedProgram::track($stranger, true, $this->dir);
            $program->kill();
            $program->finished();
            // Time for a signal to take effect, if there was one.
            \usleep(20_000);
            self::assertDoesNotMatchRegularExpression('/\) [ZX] /', (string) @\file_get_contents("/proc/{$stranger}/stat") ?: ') X ');
        } finally {
            \fclose($pipes[0]);
            \fclose($pipes[1]);
            \proc_close($shell);
        }

        foreach ([['/bin/sleep', '300'], ['/usr/bin/setsid', '/bin/sleep', '300']] as $argv) {
            if (!\is_executable($argv[0])) {
                continue;
            }
            $child = \proc_open($argv, [], $none);
            self::assertIsResource($child);
            $this->children[] = $child;
            $program = StartedProgram::track(\proc_get_status($child)['pid'], true, $this->dir);
            $program->kill();
            self::assertTrue(self::soon(static fn (): bool => !\proc_get_status($child)['running']), $argv[0]);
            $program->finished();
        }
    }

    private function withoutValues(StartedProgram $program): StartedProgram
    {
        $class = new \ReflectionClass(StartedProgram::class);
        $copy = $class->newInstanceWithoutConstructor();
        foreach (['pid', 'leadsGroup', 'owner', 'proc'] as $name) {
            $class->getProperty($name)->setValue($copy, $class->getProperty($name)->getValue($program));
        }

        return $copy;
    }

    /** @return iterable<string, array{string}> */
    public static function ends(): iterable
    {
        yield 'exit' => ['exit(0);'];
        yield 'an uncaught error' => ["ini_set('display_errors', '0'); throw new Error('x');"];
        yield 'a fatal error' => ["ini_set('display_errors', '0'); ini_set('memory_limit', '8M'); str_repeat('x', 99999999);"];
        yield 'the end of the loop' => ['$loop->stop();'];
    }

    #[DataProvider('ends')]
    public function testAProgramDoesNotOutliveTheBot(string $end): void
    {
        $pid = $this->bot("if (is_file(\$argv[2])) { {$end} }");

        self::assertTrue(self::soon(static fn (): bool => !\posix_kill($pid, 0)));
    }

    public function testAForkOfTheBotDoesNotEndItsPrograms(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs ext-pcntl');
        }
        $this->bot(
            'if (is_file($argv[2])) { $fork = pcntl_fork(); if ($fork === 0) { exit(0); } pcntl_waitpid($fork, $status);'
            . ' usleep(20000); $stat = file_get_contents("/proc/" . trim(file_get_contents($argv[2])) . "/stat");'
            . ' file_put_contents($argv[3], preg_match("/\) Z /", $stat) ? "killed" : "alive"); exit(0); }',
        );

        self::assertSame('alive', \file_get_contents($this->dir . '/result'));
    }

    /** Runs a process with a lookup that hangs, lets it end as $check says, and answers the program's pid. */
    private function bot(string $check): int
    {
        $script = Scratch::put($this->dir . '/lookup', "#!/bin/sh\necho \$\$ > '{$this->dir}/new'\nmv '{$this->dir}/new' '{$this->dir}/pid'\nexec sleep 300\n");
        \chmod($script, 0700);
        $autoload = \var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $bot = Scratch::put($this->dir . '/bot.php', "<?php
            require {$autoload};
            \$loop = new React\\EventLoop\\StreamSelectLoop();
            (new SugarCraft\\Plugins\\Authorization\\CommandAuthorizer([\$argv[1]], 60.0, \$loop))->authorize(
                new SugarCraft\\Plugins\\Authorization\\PersonIdentity('msteams', 't', 'u', 'jane@example.com'), null);
            \$loop->addPeriodicTimer(0.005, function () use (\$loop, \$argv) { {$check} });
            \$loop->run();
        ");
        $process = \proc_open([\PHP_BINARY, $bot, $script, $this->dir . '/pid', $this->dir . '/result'], [
            1 => ['file', $this->dir . '/out', 'w'], 2 => ['file', $this->dir . '/out', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        \proc_close($process);
        $pid = (int) @\file_get_contents($this->dir . '/pid');
        self::assertGreaterThan(1, $pid, (string) \file_get_contents($this->dir . '/out'));

        return $pid;
    }

    /** @param \Closure(): bool $done */
    private static function soon(\Closure $done): bool
    {
        for ($i = 0; $i < 7500 && !$done(); $i++) {
            \usleep(2000);
        }

        return $done();
    }
}

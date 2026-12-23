<?php

declare(strict_types=1);

namespace SugarCraft\Tools\Tests;

require_once __DIR__ . '/_bootstrap.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guard for `scripts/suite-tmpdir.sh`: `scripts/paratest.sh` and
 * `scripts/parallel-tests.sh` run a suite in a temporary directory of the run's
 * own and leave nothing of it, however the run ends.
 *
 * Both real scripts run here, in a throwaway repository with a lib whose
 * phpunit and paratest are one stub: it writes down the TMPDIR it was given,
 * leaves the kinds of litter tests leave and a process nobody ends, and then
 * ends as the case asks.
 *
 * @internal
 */
final class SuiteTempDirTest extends TestCase
{
    use TmpTree;

    private string $repo = '';
    private string $temp = '';

    protected function setUp(): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('the scripts need nproc, timeout and /proc/loadavg');
        }
        $this->tmpDir = $this->makeTmpTree('suite_tmpdir_');
        $this->repo = $this->tmpDir . '/repo';
        $this->temp = $this->tmpDir . '/t';
        \mkdir($this->temp);
        \mkdir($this->repo . '/scripts', 0o755, true);
        \mkdir($this->repo . '/stub/vendor/bin', 0o755, true);
        \mkdir($this->repo . '/stub/tests', 0o755, true);
        \mkdir($this->tmpDir . '/outside');
        \file_put_contents($this->tmpDir . '/outside/keep', 'kept');

        foreach (['paratest.sh', 'paratest-lpt-config.php', 'parallel-tests.sh', 'parallel-tests-make-shards.php', 'suite-tmpdir.sh'] as $script) {
            \copy(\dirname(__DIR__, 2) . '/scripts/' . $script, $this->repo . '/scripts/' . $script);
        }
        \file_put_contents($this->repo . '/stub/composer.json', '{"autoload-dev":{"psr-4":{"Stub\\\\Tests\\\\":"tests/"}}}');
        \file_put_contents($this->repo . '/stub/tests/OneTest.php', "<?php\n");
        \file_put_contents($this->repo . '/stub/vendor/autoload.php', "<?php\n");
        \file_put_contents(
            $this->repo . '/stub/phpunit.xml',
            '<phpunit><testsuites><testsuite name="s"><file>tests/OneTest.php</file></testsuite></testsuites></phpunit>',
        );
        \file_put_contents($this->repo . '/durations.tsv', "stub/tests/OneTest.php\t1.0\t1\n");

        $stub = <<<'PHP'
            #!/usr/bin/env php
            <?php
            $dir = sys_get_temp_dir();
            $top = getenv('STUB_TOP');
            mkdir($dir . '/shut/deep', 0755, true);
            touch($dir . '/shut/deep/file');
            chmod($dir . '/shut', 0);
            symlink($top . '/outside', $dir . '/link');
            file_put_contents($top . '/seen', json_encode(['dir' => $dir, 'env' => getenv('TMPDIR'), 'pid' => getmypid()]));
            // A command of candy-code: a session of its own, deaf to TERM, and
            // started with the sandbox the suite's bootstrap makes as its TMPDIR.
            mkdir($dir . '/sandbox');
            $own = 'trap "" TERM HUP INT; echo $$ > "$0.new"; mv "$0.new" "$0"; while :; do sleep 0.05; mkdir -p "$TMPDIR"; done';
            exec('TMPDIR=' . $dir . '/sandbox setsid sh -c ' . escapeshellarg($own) . ' ' . $top . '/own >/dev/null 2>&1 &');
            while (!is_file($top . '/own')) {
                usleep(10_000);
            }
            if (getenv('STUB_END') === 'wait') {
                rename($top . '/seen', $top . '/ready');
                for ($i = 0; $i < 600; $i++) {
                    usleep(100_000);
                }
            }
            if (getenv('STUB_END') === 'link') {
                rename($dir, $top . '/moved');
                symlink($top . '/outside', $dir);
            }
            exit((int) getenv('STUB_EXIT'));

            PHP;
        foreach (['paratest', 'phpunit'] as $bin) {
            \file_put_contents($this->repo . '/stub/vendor/bin/' . $bin, $stub);
            \chmod($this->repo . '/stub/vendor/bin/' . $bin, 0o755);
        }
        \exec('git init -q ' . \escapeshellarg($this->repo) . ' 2>&1', $out, $exit);
        $this->assertSame(0, $exit, \implode("\n", $out));
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '') {
            // What a red test left running, and what it left shut, would stop the removal.
            if (\is_file($this->tmpDir . '/own')) {
                \exec('kill -9 ' . (int) \file_get_contents($this->tmpDir . '/own') . ' 2>/dev/null');
            }
            \exec('find ' . \escapeshellarg($this->tmpDir) . ' -type d ! -perm -700 -exec chmod u+rwx {} \; 2>/dev/null');
            $this->removeDir($this->tmpDir);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        yield 'paratest.sh' => ['paratest.sh'];
        yield 'parallel-tests.sh' => ['parallel-tests.sh'];
    }

    #[DataProvider('scripts')]
    public function testARunGetsADirectoryOfItsOwnAndLeavesNothing(string $script): void
    {
        $run = $this->finish($this->start($script));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertRanInADirectoryOfItsOwn('seen');
        $this->assertNothingIsLeft($run['output']);
    }

    #[DataProvider('scripts')]
    public function testAFailedRunKeepsItsExitStatusAndLeavesNothing(string $script): void
    {
        $run = $this->finish($this->start($script, ['STUB_EXIT' => '1']));

        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertRanInADirectoryOfItsOwn('seen');
        $this->assertNothingIsLeft($run['output']);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function signals(): iterable
    {
        foreach (self::scripts() as $name => [$script]) {
            yield $name . ', the terminal closed' => [$script, 1, 129];
            yield $name . ', Ctrl-C' => [$script, 2, 130];
            yield $name . ', TERM' => [$script, 15, 143];
        }
    }

    /** The signal goes to the script alone: timeout(1) has a process group of its own, which a Ctrl-C does not reach. */
    #[DataProvider('signals')]
    public function testAnInterruptedRunEndsItsTestsAndLeavesNothing(string $script, int $signal, int $exit): void
    {
        $proc = $this->start($script, ['STUB_END' => 'wait']);
        $pid = $this->awaitReady($proc);
        \proc_terminate($proc[0], $signal);
        $run = $this->finish($proc);

        $this->assertSame($exit, $run['exit'], $run['output']);
        $this->assertDirectoryDoesNotExist('/proc/' . $pid, 'the tests outlived the run');
        $this->assertNothingIsLeft($run['output']);
    }

    /** Only what was started with this run's directory goes: not what has the directory above it, or names it elsewhere. */
    public function testProcessesOfOthersAreLeftAlone(): void
    {
        $proc = $this->start('paratest.sh', ['STUB_END' => 'wait']);
        $this->awaitReady($proc);
        $dir = $this->seen('ready')['env'];
        $others = [];
        foreach ([['TMPDIR' => $this->temp], ['TMPDIR' => $dir . 'x'], ['TMPDIR' => '/tmp', 'NOTE' => 'TMPDIR=' . $dir]] as $env) {
            $other = \proc_open(['sleep', '60'], [], $pipes, null, $env + \getenv());
            $this->assertIsResource($other);
            $others[] = $other;
        }
        try {
            \proc_terminate($proc[0], 15);
            $run = $this->finish($proc);
            $this->assertSame(143, $run['exit'], $run['output']);
            foreach ($others as $n => $other) {
                $this->assertTrue(\proc_get_status($other)['running'], "process {$n} of somebody else was killed");
            }
        } finally {
            foreach ($others as $other) {
                \proc_terminate($other, 9);
                \proc_close($other);
            }
        }
    }

    #[DataProvider('scripts')]
    public function testALinkInPlaceOfTheDirectoryIsLeftAlone(string $script): void
    {
        $run = $this->finish($this->start($script, ['STUB_END' => 'link']));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('could not remove ' . $this->temp . '/sctest.', $run['output']);
        $this->assertFileExists($this->tmpDir . '/outside/keep');
        $this->assertFileExists($this->tmpDir . '/moved/link/keep');
        $this->assertDirectoryDoesNotExist('/proc/' . (int) \file_get_contents($this->tmpDir . '/own'));
    }

    public function testATmpdirThatIsNoDirectoryFallsBackToTmp(): void
    {
        $run = $this->finish($this->start('paratest.sh', ['TMPDIR' => $this->tmpDir . '/outside/keep']));

        $this->assertSame(0, $run['exit'], $run['output']);
        $seen = $this->seen('seen');
        $this->assertMatchesRegularExpression('#^/tmp/sctest\.[A-Za-z0-9]{6}$#', $seen['env']);
        $this->assertDirectoryDoesNotExist($seen['env']);
    }

    private function assertRanInADirectoryOfItsOwn(string $file): void
    {
        $seen = $this->seen($file);
        $this->assertMatchesRegularExpression('#^' . \preg_quote($this->temp, '#') . '/sctest\.[A-Za-z0-9]{6}$#', $seen['env']);
        $this->assertSame($seen['env'], $seen['dir'], 'the tests resolve their temporary directory somewhere else');
    }

    private function assertNothingIsLeft(string $output): void
    {
        $this->assertSame(['.', '..'], \scandir($this->temp), $output);
        $this->assertDirectoryDoesNotExist('/proc/' . (int) \file_get_contents($this->tmpDir . '/own'), 'a process with a session of its own outlived the run');
        $this->assertSame('kept', \file_get_contents($this->tmpDir . '/outside/keep'), 'the removal followed a link out of the directory');
    }

    /** @return array{dir: string, env: string, pid: int} */
    private function seen(string $file): array
    {
        $this->assertFileExists($this->tmpDir . '/' . $file);

        return \json_decode((string) \file_get_contents($this->tmpDir . '/' . $file), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{resource, string}
     */
    private function start(string $script, array $env = []): array
    {
        $args = $script === 'paratest.sh' ? ['-p', '1', '--durations', 'none'] : ['1', '--durations', $this->repo . '/durations.tsv'];
        $log = $this->tmpDir . '/console';
        $proc = \proc_open(
            ['bash', $this->repo . '/scripts/' . $script, ...$args, '--lib', 'stub', '--out', $this->tmpDir . '/out'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
            $pipes,
            $this->repo,
            $env + ['TMPDIR' => $this->temp, 'STUB_TOP' => $this->tmpDir, 'STUB_EXIT' => '0'] + \getenv(),
        );
        $this->assertIsResource($proc);

        return [$proc, $log];
    }

    /** @param array{resource, string} $proc */
    private function awaitReady(array $proc): int
    {
        $deadline = \microtime(true) + 30.0;
        while (!\is_file($this->tmpDir . '/ready')) {
            if (\microtime(true) > $deadline || !\proc_get_status($proc[0])['running']) {
                \proc_terminate($proc[0]);
                $this->fail('the stub never ran: ' . \file_get_contents($proc[1]));
            }
            \usleep(20_000);
        }

        return $this->seen('ready')['pid'];
    }

    /**
     * @param array{resource, string} $proc
     *
     * @return array{exit: int, output: string}
     */
    private function finish(array $proc): array
    {
        $deadline = \microtime(true) + 60.0;
        do {
            $status = \proc_get_status($proc[0]);
            if ($status['running'] && \microtime(true) > $deadline) {
                \proc_terminate($proc[0], 9);
                $this->fail('the script did not end: ' . \file_get_contents($proc[1]));
            }
            \usleep(20_000);
        } while ($status['running']);
        \proc_close($proc[0]);

        return ['exit' => $status['exitcode'], 'output' => (string) \file_get_contents($proc[1])];
    }
}

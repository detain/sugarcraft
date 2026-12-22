<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Session\SessionLock;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunEntry;
use SugarCraft\Code\Workflows\WorkflowRunNumbers;
use SugarCraft\Code\Workflows\WorkflowRunRetention;

/**
 * Which runs a record directory keeps, what goes with a run that is deleted,
 * and that a run's number is never given out a second time.
 */
final class WorkflowRunRetentionTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $config;

    private string $dir;

    protected function setUp(): void
    {
        $this->config = sys_get_temp_dir() . '/candy_code_wf_keep_' . uniqid('', true);
        $this->dir = $this->config . '/workflows/.running';
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->config, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($this->config);
    }

    public function testARunStaysForSevenDaysAndThenOnlyWhileTheCountHasRoom(): void
    {
        $this->plan('plan-0000000a-1', 9);
        $this->plan('plan-0000000a-2', 8);
        $this->plan('plan-0000000a-3', 6);
        $this->plan('plan-0000000a-4', 0);

        self::assertSame([], $this->prune(keep: 4), 'there is room for all of them');
        self::assertSame(['plan-0000000a-1'], $this->prune(keep: 3), 'the oldest goes first');
        self::assertSame(['plan-0000000a-2'], $this->prune(keep: 0), 'no limit deletes a run of the last seven days');
    }

    public function testTheSizeCeilingDeletesOnlyRunsPastTheirSevenDays(): void
    {
        $this->plan('plan-0000000a-1', 9, bytes: 1000);
        $this->plan('plan-0000000a-2', 8, bytes: 10);
        $this->plan('plan-0000000a-3', 1, bytes: 1000);

        self::assertSame(['plan-0000000a-1'], $this->prune(keep: 100, maxBytes: 1500));
        self::assertSame(['plan-0000000a-2'], $this->prune(keep: 100, maxBytes: 100));
    }

    public function testARunSomebodyStillNeedsStaysHoweverOld(): void
    {
        $lock = SessionLock::acquire($this->config . '/' . SessionLock::DIRECTORY, 'open-session');
        self::assertNotNull($lock);
        $this->plan('plan-0000000a-1', 30, session: 'open-session');
        $this->plan('plan-0000000a-2', 30, session: 'closed-session');
        $this->plan('plan-0000000a-3', 30, session: 'mine');
        $this->plan('plan-0000000a-4', 30);
        $this->plan('plan-0000000a-5', 30);
        $this->saved('review-0000000b', 30);
        $this->saved('review-0000000c', 30);
        $this->saved('review-0000000d', 30);
        file_put_contents($this->dir . '/review.json', json_encode(['workflowId' => 'review-0000000c', 'status' => 'paused']));

        $pruned = $this->prune(keep: 0, current: 'plan-0000000a-5', session: 'mine', live: ['plan-0000000a-4']);

        $lock->release();
        sort($pruned);
        self::assertSame(['plan-0000000a-2', 'review-0000000b', 'review-0000000d'], $pruned);
        self::assertFileExists($this->dir . '/review.json');
        self::assertFileDoesNotExist($this->dir . '/review-0000000b' . WorkflowProgressJournal::SUFFIX);
    }

    public function testEverythingARunWroteGoesWithItAndSoDoLocksNobodyOwns(): void
    {
        $this->plan('plan-0000000a-2', 9);
        foreach (['.json', '.report.md', '.stages/1-a.txt', '.items/1.json'] as $file) {
            @mkdir(\dirname($this->dir . '/plan-0000000a-2' . $file), 0o700, true);
            file_put_contents($this->dir . '/plan-0000000a-2' . $file, '{}');
        }
        touch($this->dir . '/plan-0000000a-2.json', self::NOW - 9 * 86_400);
        $transcripts = SubAgentTranscriptLog::directoryFor('plan-0000000a-2', (string) SubAgentTranscriptLog::defaultRoot());
        @mkdir($transcripts, 0o700, true);
        file_put_contents($transcripts . '/a-1.jsonl', '{}');
        $this->plan('plan-0000000a-3', 0);
        foreach (['.plan-0000000a-2.plan.lock', '.plan-0000000a-3.plan.lock', '.plan-0000000c-7.json.lock', '.review.json.lock'] as $lock) {
            touch($this->dir . '/' . $lock);
        }

        self::assertSame(['plan-0000000a-2'], $this->prune(keep: 0));

        self::assertSame([], glob($this->dir . '/plan-0000000a-2*'));
        self::assertDirectoryDoesNotExist($transcripts);
        self::assertSame(
            ['.plan-0000000a-3.plan.lock', '.review.json.lock'],
            array_values(array_filter(scandir($this->dir) ?: [], static fn (string $name): bool => str_ends_with($name, '.lock') && !str_contains($name, 'run-numbers'))),
        );
        $numbers = WorkflowRunNumbers::in($this->dir);
        self::assertTrue($numbers->wasPruned('plan-0000000a-2'));
        self::assertFalse($numbers->wasPruned('plan-0000000a-3'), 'that one is there');
        self::assertFalse($numbers->wasPruned('plan-0000000a-4'), 'and that one never was');
        self::assertSame(8, $numbers->next('0000000c'), 'the lock file was the last word on number 7');
        self::assertSame(4, $numbers->next('0000000a'));
    }

    /** Files of versions that kept no count, and a count somebody damaged. */
    #[DataProvider('evidence')]
    public function testTheCountStartsAfterEverythingOnDisk(string $path, string $contents, int $expected): void
    {
        @mkdir(\dirname($this->config . '/' . $path), 0o700, true);
        file_put_contents($this->config . '/' . $path, $contents);

        self::assertSame($expected, WorkflowRunNumbers::in($this->dir)->next('0000000a'));
        self::assertSame($expected + 1, WorkflowRunNumbers::in($this->dir)->next('0000000a'));
        self::assertSame(1, WorkflowRunNumbers::in($this->dir)->next('0000000b'));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function evidence(): iterable
    {
        $running = 'workflows/.running/';
        yield 'a record' => [$running . 'plan-0000000a-12.json', '{}', 13];
        yield 'a lock file' => [$running . '.plan-0000000a-9.plan.lock', '', 10];
        yield 'transcripts' => ['subagents/plan-0000000a-4/a-1.jsonl', '{}', 5];
        yield 'a damaged count' => [$running . WorkflowRunNumbers::FILE, '{"plan-0000000a": "x"', 1];
        yield 'the count' => [$running . WorkflowRunNumbers::FILE, '{"plan-0000000a": 40}', 41];
    }

    public function testTwoProcessesNeverGetOneNumber(): void
    {
        $code = 'require $argv[1]; $n = SugarCraft\Code\Workflows\WorkflowRunNumbers::in($argv[2]);'
            . 'for ($i = 0; $i < 20; $i++) { echo $n->next("0000000a"), "\n"; }';
        $children = $pipes = [];
        foreach ([0, 1] as $i) {
            $child = proc_open([PHP_BINARY, '-r', $code, '--', \dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php', $this->dir], [1 => ['pipe', 'w']], $out);
            self::assertIsResource($child);
            $children[$i] = $child;
            $pipes[$i] = $out[1];
        }
        $numbers = [];
        foreach ($children as $i => $child) {
            array_push($numbers, ...explode("\n", trim((string) stream_get_contents($pipes[$i]))));
            fclose($pipes[$i]);
            self::assertSame(0, proc_close($child));
        }
        sort($numbers, SORT_NUMERIC);

        self::assertSame(array_map('strval', range(1, 40)), $numbers);
    }

    public function testTheCatalogSaysWhichRunsASessionStarted(): void
    {
        $this->plan('plan-0000000a-1', 2, session: 's-1');
        $this->saved('review-0000000b', 1, session: 's-1');
        $this->saved('review-0000000c', 1, session: 's-2');
        $this->saved('review-0000000d', 1);

        $runs = WorkflowRunCatalog::in($this->dir)->ofSession('s-1');

        self::assertSame(['review-0000000b', 'plan-0000000a-1'], array_map(static fn (WorkflowRunEntry $run): string => $run->id, $runs));
        self::assertSame(['review', ''], array_map(static fn (WorkflowRunEntry $run): string => $run->name, $runs));
        self::assertSame([false, true], array_map(static fn (WorkflowRunEntry $run): bool => $run->isPlanRun(), $runs));
        self::assertCount(4, WorkflowRunCatalog::in($this->dir)->runs());
    }

    /**
     * @param list<string> $live
     * @return list<string>
     */
    private function prune(int $keep, int $maxBytes = PHP_INT_MAX, string $current = '', ?string $session = null, array $live = []): array
    {
        return WorkflowRunRetention::in(
            $this->dir,
            $keep,
            static fn (string $runId): bool => \in_array($runId, $live, true),
            $maxBytes,
            static fn (): int => self::NOW,
        )->prune($current, $session);
    }

    private function plan(string $runId, int $daysOld, ?string $session = null, int $bytes = 0): void
    {
        $this->write($runId . '.plan', ['plan' => str_repeat('x', $bytes), 'session' => $session], $daysOld);
    }

    private function saved(string $runId, int $daysOld, ?string $session = null): void
    {
        $this->write($runId . WorkflowProgressJournal::SUFFIX, ['e' => 'run', 'run' => $runId, 'name' => 'review', 'stages' => [], 'session' => $session], $daysOld);
    }

    /** @param array<string, mixed> $line */
    private function write(string $name, array $line, int $daysOld): void
    {
        file_put_contents($this->dir . '/' . $name, json_encode($line) . "\n");
        touch($this->dir . '/' . $name, self::NOW - $daysOld * 86_400);
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Diagnostics\NoticeSink;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Session\SessionLock;
use SugarCraft\Code\Workflows\ItemJournal;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRecordFacts;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunEntry;
use SugarCraft\Code\Workflows\WorkflowRunLease;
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
        Bootstrap::useConfigPath(null);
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
        foreach (['.json', ItemJournal::SUFFIX, '.report.md', '.stages/1-a.txt', '.items/1.json'] as $file) {
            @mkdir(\dirname($this->dir . '/plan-0000000a-2' . $file), 0o700, true);
            file_put_contents($this->dir . '/plan-0000000a-2' . $file, '{"status":"completed"}');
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

    /** @param array<string, mixed>|string $record */
    #[DataProvider('records')]
    public function testAPauseSomebodyMayResumeStaysAndSoDoesARecordNobodyCanRead(string $file, array|string $record, bool $kept): void
    {
        $run = str_starts_with($file, 'plan-') ? 'plan-0000000a-1' : 'review-0000000b';
        $run === 'plan-0000000a-1' ? $this->plan($run, 30) : $this->saved($run, 30);
        $this->write($file, [], 30);
        file_put_contents($this->dir . '/' . $file, is_string($record) ? $record : json_encode($record));
        touch($this->dir . '/' . $file, self::NOW - 30 * 86_400);

        self::assertSame($kept ? [] : [$run], $this->prune(keep: 0));
        self::assertFileExists($this->dir . ($kept ? '/' . $file : ''));
    }

    /** @return iterable<string, array{string, array<string, mixed>|string, bool}> */
    public static function records(): iterable
    {
        $plan = 'plan-0000000a-1.json';
        yield 'paused, or stopped at its budget' => [$plan, ['status' => 'paused', 'pausedCleanly' => true, 'pid' => 1], true];
        yield 'paused by a version that signed nothing' => [$plan, ['status' => 'paused'], true];
        yield 'killed under an older version' => [$plan, ['status' => 'paused', 'pid' => 999_999_999], false];
        yield 'killed' => [$plan, ['status' => 'running', 'pid' => 999_999_999], false];
        yield 'completed' => [$plan, ['status' => 'completed', 'pausedCleanly' => true], false];
        yield 'cut short' => [$plan, '{"status": "comp', true];
        yield 'empty' => [$plan, '', true];
        yield 'a saved workflow\'s, damaged' => ['review.json', '{"workflowId": "rev', true];
        yield 'another workflow\'s, damaged' => ['review-all.json', '{"workflowId": "rev', false];
    }

    /** A killed run counts like a failed one, whichever kind of workflow it ran. */
    public function testAKilledRunOfASavedWorkflowGoesWithItsRecord(): void
    {
        $this->saved('review-0000000b', 30);
        $this->saved('build-0000000c', 6);
        foreach (['review' => 'review-0000000b', 'build' => 'build-0000000c'] as $name => $run) {
            $this->write($name . '.json', ['workflowId' => $run, 'status' => 'running', 'pid' => 999_999_999], 30);
            $this->write($name . ItemJournal::SUFFIX, ['base' => 'x'], 30);
        }

        self::assertSame([], $this->prune(keep: 2), 'there is room');
        self::assertSame(['review-0000000b'], $this->prune(keep: 0));
        self::assertFileDoesNotExist($this->dir . '/review.json');
        self::assertFileDoesNotExist($this->dir . '/review' . ItemJournal::SUFFIX, 'and with what its items added to it');
        self::assertFileExists($this->dir . '/build.json', 'it is not seven days old');
        self::assertFileExists($this->dir . '/build' . ItemJournal::SUFFIX);
        self::assertSame([], glob($this->dir . '/*' . WorkflowRunLease::SUFFIX));
        $numbers = WorkflowRunNumbers::in($this->dir);
        self::assertSame([true, false, false], array_map($numbers->wasPruned(...), ['review-0000000b', 'build-0000000c', 'review-0000000e']));
    }

    /**
     * The start of a run prunes with the engine's own word on which run has a
     * process: one without a lease has only its record, named for its workflow.
     */
    public function testAStartKeepsARunItsRecordSaysIsDrivenAndAResumeOfAPrunedOneSaysSo(): void
    {
        $pid = posix_getppid();
        $old = (int) ((self::NOW - time()) / 86_400) + 30;
        foreach (['review-0000000b' => $pid, 'build-0000000c' => 999_999_999] as $run => $writer) {
            $name = substr($run, 0, -9);
            $this->write($run . WorkflowProgressJournal::SUFFIX, ['e' => 'run', 'run' => $run, 'name' => $name, 'stages' => []], $old);
            $this->write($name . '.json', ['workflowId' => $run, 'status' => 'running', 'pid' => $writer, 'pidStartedAt' => BackgroundSupervisor::procStartTime($writer)], $old);
        }
        file_put_contents($this->config . '/config.json', '{"workflow.keepRuns": 0}');
        Bootstrap::useConfigPath($this->config . '/config.json');
        $registry = new WorkflowRegistry($this->config . '/workflows');
        $registry->register($registry->fromYamlString("name: now\nstages:\n  - {name: a, type: command, command: ['true']}\n"));
        $engine = new WorkflowEngine($registry, new AgentWorkerPool(1));

        self::assertTrue($engine->run('now')->isSuccess());

        self::assertFileExists($this->dir . '/review-0000000b' . WorkflowProgressJournal::SUFFIX);
        self::assertFileDoesNotExist($this->dir . '/build-0000000c' . WorkflowProgressJournal::SUFFIX);
        $this->expectException(WorkflowNotRunningException::class);
        $this->expectExceptionMessage('Run build-0000000c was pruned');
        $engine->resume('build-0000000c');
    }

    /** One that changed must not be answered from memory, however alike the file looks. */
    public function testARecordThatChangedIsReadAgain(): void
    {
        $file = $this->dir . '/plan-0000000a-1.json';
        $write = static function (string $path, string $status): void {
            file_put_contents($path, json_encode(['status' => $status]));
            touch($path, self::NOW - 86_400);
        };
        $status = static fn (?int $now = null): mixed => WorkflowRecordFacts::of($file, $now)['status'] ?? null;
        $later = time() + 60;

        $write($file, 'paused');
        self::assertSame('paused', $status());
        $write($file, 'failed');
        self::assertSame('failed', $status(), 'written twice in one second');

        self::assertSame('failed', $status($later));
        link($file, $file . '.old');
        $write($file . '.new', 'paused');
        rename($file . '.new', $file);
        self::assertSame('paused', $status($later), 'another file took its place');

        // File times come from a clock that may be some milliseconds late.
        $next = time() + 1.05;
        while (microtime(true) < $next) {
            $none = $except = null;
            $write_ = [STDERR];
            stream_select($none, $write_, $except, 0, 1_000);
        }
        $write($file, 'failed');
        self::assertSame('failed', $status(), 'written in place, with its time set back');
    }

    /** A resume holds its record's lease before it has the run's own. */
    public function testASavedRunSomebodyBeginsToResumeStays(): void
    {
        $this->saved('review-0000000b', 30);
        $this->write('review.json', ['workflowId' => 'review-0000000b', 'status' => 'running', 'pid' => 999_999_999], 30);
        $lease = WorkflowRunLease::pathFor($this->dir, 'review');
        // The parent of this one is alive and is not this one.
        file_put_contents($lease, json_encode(['runId' => 'review', 'pid' => posix_getppid()]));

        self::assertSame([], $this->prune(keep: 0));
        self::assertFileExists($this->dir . '/review.json');
        self::assertFileExists($lease);
        self::assertFileDoesNotExist(WorkflowRunLease::pathFor($this->dir, 'review-0000000b'), 'its own was given back');

        unlink($lease);
        WorkflowRunLease::acquire($this->dir, 'review');
        self::assertSame([], $this->prune(keep: 0), 'nor one this process resumes');
        self::assertTrue(WorkflowRunLease::isHeldHere($this->dir, 'review'), 'which keeps its lease');

        WorkflowRunLease::release($this->dir, 'review');
        self::assertSame(['review-0000000b'], $this->prune(keep: 0));
    }

    /** A plan run whose stored plan is gone is known by its record alone. */
    public function testARunKnownByItsRecordAloneIsJudgedLikeTheOthers(): void
    {
        $this->write('plan-0000000a-1.json', ['status' => 'completed'], 30);
        $this->write('plan-0000000a-2.json', ['status' => 'paused', 'pausedCleanly' => true], 30);
        $this->write('plan-0000000a-3.json', ['status' => 'completed'], 1);

        self::assertSame(['plan-0000000a-1'], $this->prune(keep: 0));
        self::assertTrue(WorkflowRunNumbers::in($this->dir)->wasPruned('plan-0000000a-1'));
    }

    /** Its session may be open, and nobody can tell. */
    #[DataProvider('unreadableOrigins')]
    public function testARunThatDoesNotSayWhichSessionStartedItStays(string $file, string $contents, bool $kept): void
    {
        $run = str_starts_with($file, 'plan-') ? 'plan-0000000a-1' : 'review-0000000b';
        file_put_contents($this->dir . '/' . $file, $contents);
        touch($this->dir . '/' . $file, self::NOW - 30 * 86_400);

        self::assertSame(!$kept, WorkflowRunCatalog::in($this->dir)->run($run)->sessionKnown);
        self::assertSame($kept ? [] : [$run], $this->prune(keep: 0));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function unreadableOrigins(): iterable
    {
        $journal = 'review-0000000b' . WorkflowProgressJournal::SUFFIX;
        yield 'a plan cut short' => ['plan-0000000a-1.plan', '{"plan": "na', true];
        yield 'an empty plan' => ['plan-0000000a-1.plan', '', true];
        yield 'a plan from before sessions were named' => ['plan-0000000a-1.plan', '{"plan": "name: a"}', false];
        yield 'a journal cut short' => [$journal, '{"e":"run","sess', true];
        yield 'an empty journal' => [$journal, '', true];
        yield 'a journal that begins with another line' => [$journal, '{"e":"stage","name":"s"}' . "\n", false];
    }

    /** A record can be megabytes long, so it is not read to keep a run there is room for, nor twice. */
    public function testNoRecordIsReadWhileThereIsRoomAndEachOnlyOnce(): void
    {
        foreach ([1, 2, 3] as $number) {
            $this->plan('plan-0000000a-' . $number, 30 - $number);
            $this->write('plan-0000000a-' . $number . '.json', ['status' => 'paused', 'pausedCleanly' => true], 30 - $number);
        }
        $before = WorkflowRecordFacts::decoded();

        self::assertSame([], $this->prune(keep: 3));
        self::assertSame($before, WorkflowRecordFacts::decoded(), 'there is room');

        foreach ([1, 2, 3] as $number) {
            // As if the files had been there for a while.
            WorkflowRecordFacts::of($this->dir . '/plan-0000000a-' . $number . '.json', time() + 60);
        }
        self::assertSame([], $this->prune(keep: 0));
        self::assertSame([], $this->prune(keep: 0));
        self::assertSame($before + 3, WorkflowRecordFacts::decoded());
    }

    /** Sizing the runs takes a while: one resumed meanwhile must not lose its files. */
    #[DataProvider('resumes')]
    public function testARunResumedWhileTheOthersWereJudgedIsKept(\Closure $resume): void
    {
        $this->plan('plan-0000000a-1', 40);
        $this->plan('plan-0000000a-2', 30, session: 'closed-for-now');
        touch($this->dir . '/.plan-0000000a-2.plan.lock');
        $asked = [];
        $live = false;
        $session = null;
        $judge = function (string $runId) use (&$asked, &$live, &$session, $resume): bool {
            $asked[] = $runId;
            // Asked a second time, the older run is about to be deleted: both have been judged.
            if ($asked === ['plan-0000000a-1', 'plan-0000000a-2', 'plan-0000000a-1']) {
                touch($this->dir . '/.plan-0000000c-7.plan.lock');
                $done = $resume($this->dir, 'plan-0000000a-2');
                $live = $done === true;
                $session = $done;
            }

            return $live && $runId === 'plan-0000000a-2';
        };

        $pruned = WorkflowRunRetention::in($this->dir, 0, $judge, PHP_INT_MAX, static fn (): int => self::NOW)->prune('');

        if ($session instanceof SessionLock) {
            $session->release();
        }
        self::assertSame(['plan-0000000a-1', 'plan-0000000a-2', 'plan-0000000a-1', 'plan-0000000a-2'], $asked);
        self::assertSame(['plan-0000000a-1'], $pruned);
        self::assertFileExists($this->dir . '/.plan-0000000a-2.plan.lock', 'the lock of a run that stayed');
        self::assertFileExists($this->dir . '/.plan-0000000c-7.plan.lock', 'a number that nobody wrote down');
        self::assertFileExists($this->dir . '/plan-0000000a-2.plan');
        self::assertFileDoesNotExist($this->dir . '/plan-0000000a-1' . WorkflowRunLease::SUFFIX);
    }

    /** @return iterable<string, array{\Closure(string, string): mixed}> */
    public static function resumes(): iterable
    {
        yield 'a process took its lease' => [static function (string $dir, string $runId): void {
            // The parent of this one is alive and is not this one.
            file_put_contents(WorkflowRunLease::pathFor($dir, $runId), json_encode(['runId' => $runId, 'pid' => posix_getppid()]));
        }];
        yield 'it wrote its plan again' => [static function (string $dir, string $runId): void {
            touch($dir . '/' . $runId . '.plan', self::NOW);
        }];
        yield 'it was paused' => [static function (string $dir, string $runId): void {
            file_put_contents($dir . '/' . $runId . '.json', '{"status":"paused","pausedCleanly":true}');
            touch($dir . '/' . $runId . '.json', self::NOW - 30 * 86_400);
        }];
        yield 'its lease cannot be taken' => [static function (string $dir, string $runId): void {
            symlink('/nonexistent', WorkflowRunLease::pathFor($dir, $runId));
        }];
        yield 'only the engine can tell that it is driven' => [static fn (string $dir, string $runId): bool => true];
        yield 'the session that started it was opened' => [static fn (string $dir, string $runId): ?SessionLock => SessionLock::acquire(\dirname($dir, 2) . '/' . SessionLock::DIRECTORY, 'closed-for-now')];
    }

    public function testARunThatCannotBeReadInFullStaysAndTheOthersStillGo(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root reads every directory');
        }
        $this->plan('plan-0000000a-1', 40);
        $this->plan('plan-0000000a-2', 30);
        $transcripts = SubAgentTranscriptLog::directoryFor('plan-0000000a-2', (string) SubAgentTranscriptLog::defaultRoot());
        @mkdir($transcripts, 0o700, true);
        chmod($transcripts, 0);
        try {
            self::assertSame(['plan-0000000a-1'], $this->prune(keep: 0));
        } finally {
            chmod($transcripts, 0o700);
            rmdir($transcripts);
        }
        self::assertFileExists($this->dir . '/plan-0000000a-2.plan');
    }

    /** One that found its workflow's name taken has a record of its own name. */
    public function testASavedWorkflowsRunWithARecordOfItsOwnIsJudgedByIt(): void
    {
        foreach ([1 => ['status' => 'paused', 'pausedCleanly' => true], 2 => ['status' => 'running', 'pid' => 0], 3 => ['workflowPath' => 'review'], 4 => ['status' => 'running']] as $n => $record) {
            $this->saved('review-0000000' . $n, 40);
            $this->write("review-0000000{$n}.json", $record + ['workflowId' => 'review-0000000' . $n], 40);
            touch($this->dir . "/.review-0000000{$n}.json.lock");
        }
        file_put_contents($this->dir . '/review-00000004.json', '{');
        touch($this->dir . '/review-00000004.json', self::NOW - 40 * 86_400);
        touch($this->dir . '/.review-00000005.json.lock');
        touch($this->dir . '/.review-00000006.json.lock');
        WorkflowRunLease::acquire($this->dir, 'review-00000006');

        self::assertSame(['review-00000002'], $this->prune(keep: 0), 'a pause and what cannot be read stay');

        $left = array_map(basename(...), glob($this->dir . '/{,.}review-*', GLOB_BRACE) ?: []);
        self::assertSame([], preg_grep('/0000000[25]/', $left), 'and a lock whose run is over goes');
        self::assertCount(3 * 3 + 2, $left);
        self::assertFileExists($this->dir . '/.review-00000006.json.lock', 'a run about to write its first record');
        self::assertFalse(WorkflowRunNumbers::in($this->dir)->wasPruned('review-00000005'), 'it ended by itself');
        self::assertTrue(WorkflowRunNumbers::in($this->dir)->wasPruned('review-00000002'));
    }

    public function testASavedWorkflowsRunIsDrivenWhenTheProcessItsOwnRecordNamesIsAlive(): void
    {
        $record = ['workflowId' => 'review-00000001', 'status' => 'running', 'pid' => getmypid(), 'pidStartedAt' => BackgroundSupervisor::procStartTime((int) getmypid())];
        file_put_contents($this->dir . '/review-00000001.json', json_encode($record));
        file_put_contents($this->dir . '/review.json', json_encode(['workflowId' => 'review-00000002', 'status' => 'paused', 'pausedCleanly' => true]));

        self::assertTrue(WorkflowEngine::isDriven($this->dir, 'review-00000001', 'review'));
        self::assertFalse(WorkflowEngine::isDriven($this->dir, 'review-00000002', 'review'));
    }

    #[DataProvider('settings')]
    public function testSettingsNobodyCanReadDeleteNothingAndSaySo(string $config, int $pruned, string $notice): void
    {
        for ($i = 1; $i <= WorkflowRunRetention::KEEP_RUNS + 5; $i++) {
            $this->plan('plan-0000000a-' . $i, 30);
        }
        file_put_contents($this->config . '/config.json', $config);
        Bootstrap::useConfigPath($this->config . '/config.json');
        $sink = NoticeSink::new();
        $sink->arm(false);
        $log = ini_set('error_log', $this->config . '/error.log');

        try {
            $gone = RuntimeNoticeSink::using($sink, fn (): array => WorkflowRunRetention::configured($this->dir, static fn (): bool => false, static fn (): int => self::NOW)->prune(''));
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertCount($pruned, $gone);
        $told = implode("\n", $sink->drain());
        $notice === '' ? self::assertSame('', $told) : self::assertStringContainsString($notice, $told);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function settings(): iterable
    {
        yield 'nothing said' => ['{}', 5, ''];
        yield 'a limit' => ['{"workflow.keepRuns": 5000}', 0, ''];
        yield 'a lower limit' => ['{"workflow.keepRuns": 90}', 15, ''];
        yield 'a stray comma' => ['{"workflow.keepRuns": 5000,}', 0, 'config.json cannot be read as settings'];
        yield 'an empty file' => ['', 5, ''];
        yield 'a file of blank lines' => ["\n  \n", 5, ''];
        yield 'a string' => ['{"workflow.keepRuns": "5000"}', 0, '"workflow.keepRuns" is "5000"'];
        yield 'below zero' => ['{"workflow.keepRuns": -1}', 0, '"workflow.keepRuns" is -1'];
        yield 'null' => ['{"workflow.keepRuns": null}', 0, '"workflow.keepRuns" is null'];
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

    /** Waiting for the counter fails no start, on a host so busy that nobody gets it for a while. */
    public function testAPlanRunStartsWithoutTheCounterWhenItCannotBeLocked(): void
    {
        $engine = $this->plans();
        $first = $engine->claimPlanRun('p');
        $plan = substr($first, 0, -1);
        self::assertSame($plan . '1', $first);
        file_put_contents($this->dir . '/' . $plan . '4.json', '{}');
        file_put_contents($this->dir . '/' . WorkflowRunNumbers::FILE, json_encode([substr($plan, 0, -1) => 6]));
        // A lock nobody can take, without the seconds of waiting for one.
        unlink($this->dir . '/.' . WorkflowRunNumbers::FILE . '.lock');
        mkdir($this->dir . '/.' . WorkflowRunNumbers::FILE . '.lock');

        self::assertSame([$plan . '7', $plan . '8'], [$engine->claimPlanRun('p'), $engine->claimPlanRun('p')], 'after what is on disk and what was counted');
        self::assertFileExists($this->dir . '/' . $plan . '7.plan');
    }

    /** With thousands of transcripts that takes long, and every start waits for the lock. */
    public function testTheDirectoriesAreListedBeforeTheCounterIsLocked(): void
    {
        $files = new class {
            /** @var list<string> */
            public static array $asked = [];

            /** @var ?resource */
            public $context = null;

            /** @return array<string, int> */
            public function url_stat(): array
            {
                return ['mode' => 0o040700];
            }

            public function dir_opendir(): bool
            {
                self::$asked[] = 'list';

                return true;
            }

            public function dir_readdir(): false
            {
                return false;
            }

            public function dir_closedir(): bool
            {
                return true;
            }

            public function stream_open(): bool
            {
                self::$asked[] = 'lock';

                return false;
            }
        };
        stream_wrapper_register('counted-runs', $files::class);
        $refused = null;
        try {
            WorkflowRunNumbers::in('counted-runs://config/workflows/.running')->next('0000000a');
        } catch (\RuntimeException $e) {
            $refused = $e;
        } finally {
            stream_wrapper_unregister('counted-runs');
        }
        self::assertNotNull($refused, 'this lock cannot be taken');
        self::assertSame(['list', 'list', 'list', 'lock'], $files::$asked);
    }

    public function testTwoProcessesNeverGetOneNumber(): void
    {
        $code = 'require $argv[1]; SugarCraft\Code\Cli\Bootstrap::useConfigPath($argv[2] . "/config.json");'
            . '$e = new SugarCraft\Code\Workflows\WorkflowEngine(new SugarCraft\Code\Workflows\WorkflowRegistry($argv[2] . "/workflows"), new SugarCraft\Code\Agents\AgentWorkerPool(1));'
            . 'for ($i = 0; $i < 20; $i++) { echo substr(strrchr($e->claimPlanRun("p"), "-"), 1), "\n"; }';
        $children = $pipes = [];
        foreach ([0, 1] as $i) {
            $child = proc_open([PHP_BINARY, '-r', $code, '--', \dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php', $this->config], [1 => ['pipe', 'w']], $out);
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

    private function plans(): WorkflowEngine
    {
        Bootstrap::useConfigPath($this->config . '/config.json');

        return new WorkflowEngine(new WorkflowRegistry($this->config . '/workflows'), new AgentWorkerPool(1));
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

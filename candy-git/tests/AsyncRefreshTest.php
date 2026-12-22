<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\Await;
use SugarCraft\Git\App;
use SugarCraft\Git\BranchesLoaded;
use SugarCraft\Git\Git;
use SugarCraft\Git\LogLoaded;
use SugarCraft\Git\Platform;
use SugarCraft\Git\Process;
use SugarCraft\Git\RefreshFailed;
use SugarCraft\Git\StatusLoaded;

/**
 * P4-6a (L3b): the async refresh lane end to end. The keystone is PARITY —
 * every promise-shaped read must return rows byte-identical to its
 * synchronous twin, because both lanes now share one argv builder and one
 * parser by construction. The App arms are driven directly (update() is the
 * pure model half of TEA; no program run needed).
 */
final class AsyncRefreshTest extends TestCase
{
    /** @var list<string> */
    private array $scratch = [];

    protected function tearDown(): void
    {
        foreach ($this->scratch as $path) {
            Process::run(['rm', '-rf', $path], null, 10.0);
        }

        $this->scratch = [];
    }

    public function testThePromiseLanesReturnByteIdenticalRowsToTheirSyncTwins(): void
    {
        if (Platform::new()->isWindows()) {
            self::markTestSkipped('launchRead is only async on POSIX; parity here targets the launch arm');
        }

        $repo = $this->fixtureRepo();
        $git = new Git($repo);

        self::assertSame($git->status(), Await::until($git->statusPromise(), 15.0));
        self::assertSame($git->branches(), Await::until($git->branchesPromise(), 15.0));
        self::assertSame($git->log(5), Await::until($git->logPromise(5), 15.0));
    }

    public function testTheLogPromiseResolvesEmptyOnARepoWithoutCommits(): void
    {
        if (Platform::new()->isWindows()) {
            self::markTestSkipped('launchRead is only async on POSIX');
        }

        $dir = $this->tempDir('bare-init');
        self::assertSame(0, Process::run(['git', 'init', '-b', 'main', $dir], null, 15.0)['exit']);

        $git = new Git($dir);

        self::assertSame([], Await::until($git->logPromise(5), 15.0));
    }

    public function testRefreshAsyncHandsBackThreePromisedLanesAndBumpsTheGeneration(): void
    {
        if (Platform::new()->isWindows()) {
            self::markTestSkipped('launchRead is only async on POSIX');
        }

        $app = new App(new Git($this->fixtureRepo()));

        [$next, $command] = $app->refreshAsync();

        self::assertSame(1, $next->refreshGeneration);
        self::assertNotNull($command);
        // Lanes resolve against the same git; the model is already ahead of
        // them: arrivals for generation 1 apply, generation 0 is stale.
        [$applied,] = $next->update(new StatusLoaded([['branch_summary' => 'main']], 1));
        self::assertSame('main', $applied->branchSummary);
    }

    public function testTheFixtureDriverKeepsTheSynchronousFrontDoor(): void
    {
        $app = new App(new FixtureGit(
            [['branch_summary' => 'main'], ['index_status' => ' ', 'work_status' => 'M', 'path' => 'a.txt']],
            [['name' => 'main', 'sha' => 'abc', 'current' => true, 'remote' => false, 'ahead' => null, 'behind' => null, 'gone' => false]],
            [['sha' => 'abc', 'subject' => 'init', 'author' => 't', 'ago' => 'now']],
        ));

        [$next, $command] = $app->refreshAsync();

        self::assertNull($command);
        self::assertSame([['index_status' => ' ', 'work_status' => 'M', 'path' => 'a.txt']], $next->status);
        self::assertSame('main', $next->branchSummary);
    }

    public function testStaleGenerationArrivalsAreDropped(): void
    {
        $app = new App(new FixtureGit([], [], []), refreshGeneration: 1);

        [$next,] = $app->update(new BranchesLoaded([['name' => 'ghost']], 0));

        self::assertSame($app, $next, 'a superseded generation must not touch the model');
    }

    public function testStatusArrivalSplitsSummaryAndClampsTheCursor(): void
    {
        $app = new App(new FixtureGit([], [], []), statusCursor: 5, refreshGeneration: 1);

        [$next,] = $app->update(new StatusLoaded(
            [['branch_summary' => 'main'], ['index_status' => ' ', 'work_status' => 'M', 'path' => 'a.txt']],
            1,
        ));

        self::assertSame('main', $next->branchSummary);
        self::assertSame([['index_status' => ' ', 'work_status' => 'M', 'path' => 'a.txt']], $next->status);
        self::assertSame(0, $next->statusCursor, 'cursor 5 against one row clamps to 0');
    }

    public function testTheBannerClearsOnlyWhenEveryLaneReportedClean(): void
    {
        $app = $this->refreshingAppWithError();

        [$one,] = $app->update(new StatusLoaded([['branch_summary' => 'main']], 1));
        self::assertSame('boom', $one->error, 'one clean lane must not wipe the banner');

        [$two,] = $one->update(new BranchesLoaded([], 1));
        self::assertSame('boom', $two->error);

        [$three,] = $two->update(new LogLoaded([], 1));
        self::assertNull($three->error, 'the third clean arrival completes the trio');
    }

    public function testAFailedLaneKeepsTheBannerUpEvenAfterLaterCleanArrivals(): void
    {
        $app = $this->refreshingAppWithError();

        [$failed,] = $app->update(new RefreshFailed('lock held', 1));
        self::assertSame('lock held', $failed->error);

        [$after,] = $failed->update(new StatusLoaded([['branch_summary' => 'main']], 1));
        [$after,] = $after->update(new BranchesLoaded([], 1));
        [$after,] = $after->update(new LogLoaded([], 1));

        self::assertSame('lock held', $after->error, 'a failed generation never self-heals the banner');
    }

    private function refreshingAppWithError(): App
    {
        return new App(new FixtureGit([], [], []), error: 'boom', refreshGeneration: 1);
    }

    /**
     * A committed temp repo with one dirty file — enough to give every lane
     * real rows to parse.
     */
    private function fixtureRepo(): string
    {
        $dir = $this->tempDir('repo');
        foreach ([
            ['git', 'init', '-b', 'main', $dir],
            ['git', '-C', $dir, 'config', 'user.email', 'p4-6a@example.invalid'],
            ['git', '-C', $dir, 'config', 'user.name', 'P4-6a'],
        ] as $argv) {
            self::assertSame(0, Process::run($argv, null, 15.0)['exit']);
        }

        file_put_contents($dir . '/a.txt', "one\n");
        // An old commit: the rows carry its relative age, and "0 seconds ago"
        // turned into "1 second ago" between the two reads that must agree.
        foreach ([['git', '-C', $dir, 'add', 'a.txt'], ['git', '-C', $dir, 'commit', '-m', 'init', '--date=2020-01-01T00:00:00Z']] as $argv) {
            self::assertSame(0, Process::run($argv, null, 15.0)['exit']);
        }

        file_put_contents($dir . '/a.txt', "two\n");

        return $dir;
    }

    private function tempDir(string $tag): string
    {
        $base = sys_get_temp_dir() . '/p46a-' . $tag . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
        self::assertSame(0, Process::run(['mkdir', '-p', $base], null, 10.0)['exit']);
        $this->scratch[] = $base;

        return $base;
    }
}

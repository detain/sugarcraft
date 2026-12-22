<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\FinishedWorktree;
use SugarCraft\Code\Agents\WorktreeFootprint;
use SugarCraft\Code\Agents\WorktreeManager;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Workspace\GitRunner;

/**
 * Roadmap 4.9, the manager's half of isolated runs: a tree is released only
 * when it holds no work (removed with its branch), kept when it holds
 * uncommitted changes or commits of its own, and never when it is named; the
 * registry merges concurrent writers instead of letting the last one win; a
 * relative base is the repository's, not the process's working directory.
 */
final class WorktreeManagerReleaseTest extends TestCase
{
    private string $root;

    private string $repo;

    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        if (!GitRunner::available()) {
            self::markTestSkipped('needs a git executable');
        }
        foreach (['CANDY_CODE_WORKTREES_DIR', 'CANDY_CODE_WORKTREES_DIR'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/sc-wt-rel-' . bin2hex(random_bytes(5));
        $this->repo = $this->root . '/repo';
        mkdir($this->repo, 0o700, true);
        $git = GitRunner::new($this->repo);
        self::assertTrue($git->run('init', '-q', '-b', 'main')['ok']);
        file_put_contents($this->repo . '/a.txt', "one\n");
        self::assertTrue($git->run('add', 'a.txt')['ok']);
        self::assertTrue($git->run('commit', '-q', '-m', 'initial')['ok']);
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        if (isset($this->root) && is_dir($this->root)) {
            exec('rm -rf ' . escapeshellarg($this->root) . ' 2>&1');
        }
    }

    public function testAnUnusedTreeIsReleasedWithItsBranch(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('idle');
        $branch = $manager->branchOf('idle');
        $this->assertNotNull($branch);

        $this->assertFalse($manager->hasWork('idle'));
        $this->assertTrue($manager->releaseIfUnused('idle'));

        $this->assertDirectoryDoesNotExist($path);
        $this->assertNull($manager->branchOf('idle'));
        $this->assertSame('', trim(GitRunner::new($this->repo)->run('branch', '--list', $branch)['stdout']));
    }

    public function testATreeWithUncommittedChangesIsKept(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('dirty');
        file_put_contents($path . '/new.txt', "x\n");

        $this->assertTrue($manager->hasWork('dirty'));
        $this->assertFalse($manager->releaseIfUnused('dirty'));
        $this->assertFileExists($path . '/new.txt');
    }

    public function testATreeWhoseBranchHasItsOwnCommitsIsKept(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('committed');
        file_put_contents($path . '/b.txt', "b\n");
        $git = GitRunner::new($path);
        $this->assertTrue($git->run('add', 'b.txt')['ok']);
        $this->assertTrue($git->run('commit', '-q', '-m', 'agent work')['ok']);

        $this->assertFalse($manager->worktreeHasUncommittedDiff($path), 'clean status');
        $this->assertTrue($manager->hasWork('committed'), 'but a commit past its start');
        $this->assertFalse($manager->releaseIfUnused('committed'));
        $this->assertDirectoryExists($path);
    }

    public function testANamedTreeIsNeverReleased(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('session');
        $manager->markWorktreeNamed('session');

        $this->assertFalse($manager->releaseIfUnused('session'));
        $this->assertDirectoryExists($path);
    }

    public function testAFinishedTreeGoesAndItsUntrackedFilesMoveToTheScratchDirectory(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('done');
        $branch = (string) $manager->branchOf('done');
        $this->commit($path, 'feature.txt', "feature\n");
        // Landed as another commit with the same patch, on a main that moved on.
        $this->commit($this->repo, 'other.txt', "other\n");
        self::assertTrue(GitRunner::new($this->repo)->run('cherry-pick', $branch)['ok']);
        mkdir($path . '/.review/deep dir', 0o700, true);
        file_put_contents($path . '/.review/deep dir/verdict é.md', 'clean');
        file_put_contents($path . '/notes.txt', 'n');

        $this->assertFalse($manager->releaseIfUnused('done'), 'a run that may go on keeps its tree');
        $this->assertTrue($manager->releaseIfFinished('done'));

        $this->assertDirectoryDoesNotExist($path);
        $this->assertSame('', trim(GitRunner::new($this->repo)->run('branch', '--list', $branch)['stdout']));
        $kept = $manager->scratchPath('done') . '/' . FinishedWorktree::SET_ASIDE_DIR;
        $this->assertStringEqualsFile($kept . '/.review/deep dir/verdict é.md', 'clean');
        $this->assertStringEqualsFile($kept . '/notes.txt', 'n');
    }

    /** @return iterable<string, array{\Closure(self, string): void}> */
    public static function workThatKeepsATree(): iterable
    {
        yield 'a commit that has not landed' => [static fn (self $t, string $path) => $t->commit($path, 'own.txt', "own\n")];
        yield 'a modified tracked file' => [static fn (self $t, string $path) => file_put_contents($path . '/a.txt', "two\n")];
        yield 'a staged file' => [static function (self $t, string $path): void {
            file_put_contents($path . '/s.txt', 's');
            GitRunner::new($path)->run('add', 's.txt');
        }];
        yield 'a deleted tracked file' => [static fn (self $t, string $path) => unlink($path . '/a.txt')];
        yield 'an untracked file over the size limit' => [static fn (self $t, string $path) => file_put_contents($path . '/big.bin', str_repeat('x', FinishedWorktree::MAX_FILE_BYTES + 1))];
        yield 'untracked files over the limit together' => [static function (self $t, string $path): void {
            for ($i = 0; $i <= 10; $i++) {
                file_put_contents($path . '/part' . $i, str_repeat('x', FinishedWorktree::MAX_FILE_BYTES));
            }
        }];
        yield 'an untracked repository' => [static function (self $t, string $path): void {
            mkdir($path . '/nested');
            GitRunner::new($path . '/nested')->run('init', '-q');
            file_put_contents($path . '/nested/f', 'x');
        }];
        yield 'a nested worktree git does not show' => [static function (self $t, string $path): void {
            mkdir($path . '/trees');
            file_put_contents($path . '/trees/.gitignore', "*\n");
            self::assertTrue(GitRunner::new($path)->run('worktree', 'add', '-q', '-b', 'inner', $path . '/trees/inner')['ok']);
        }];
        yield 'commits on its branch behind a detached HEAD' => [static function (self $t, string $path): void {
            $t->commit($path, 'own.txt', "own\n");
            self::assertTrue(GitRunner::new($path)->run('checkout', '-q', '--detach', 'HEAD~1')['ok']);
        }];
        yield 'a locked worktree' => [static function (self $t, string $path): void {
            file_put_contents($path . '/notes.txt', 'n');
            GitRunner::new($path)->run('worktree', 'lock', $path);
        }];
        yield 'commits left on the branch the run switched away from' => [static function (self $t, string $path): void {
            $t->commit($path, 'own.txt', "own\n");
            GitRunner::new($path)->run('checkout', '-q', '-b', 'elsewhere', 'main');
            file_put_contents($path . '/notes.txt', 'n');
        }];
        yield 'a default branch that cannot be named' => [static function (self $t, string $path): void {
            $t->commit($path, 'own.txt', "own\n");
            self::assertTrue(GitRunner::new($t->repo)->run('merge', '-q', '--no-edit', (string) WorktreeManager::new($t->repo)->branchOf('busy'))['ok']);
            GitRunner::new($t->repo)->run('branch', 'master');
        }];
        yield 'a merge commit' => [static function (self $t, string $path): void {
            $t->commit($t->repo, 'other.txt', "other\n");
            self::assertTrue(GitRunner::new($path)->run('merge', '-q', '--no-ff', '--no-commit', 'main')['ok']);
            $t->commit($path, 'resolution.txt', "by hand\n");
        }];
    }

    /**
     * @dataProvider workThatKeepsATree
     *
     * @param \Closure(self, string): void $work
     */
    public function testAFinishedRunsTreeStaysWhenItHoldsWorkOrThatCannotBeTold(\Closure $work): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('busy');
        // Something of its own, so the tree starts a branch that differs.
        $this->commit($this->repo, 'later.txt', "later\n");
        $work($this, $path);
        $before = $this->listing($path);

        $this->assertFalse($manager->releaseIfFinished('busy'));

        $this->assertSame($before, $this->listing($path), 'nothing was moved out of a tree that stays');
        $this->assertNotNull($manager->branchOf('busy'));

        $this->backdate('busy', ['run' => null]);
        $this->assertSame(0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30), 'and the sweep judges it the same way');
        $this->assertSame($before, $this->listing($path));
    }

    public function testFilesThatCannotBeMovedKeepTheTree(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('stuck');
        file_put_contents($path . '/notes.txt', 'n');
        mkdir($manager->scratchBasePath());
        touch($manager->scratchBasePath() . '/stuck');

        $this->assertFalse($manager->releaseIfFinished('stuck'));
        $this->assertFileExists($path . '/notes.txt');
    }

    public function testAnotherWorktreeInsideItIsWork(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('outer');
        $inner = WorktreeManager::new($path)->createWorktree('inner');
        file_put_contents($inner . '/a.txt', "unsaved\n");
        $this->assertFalse($manager->worktreeHasUncommittedDiff($path), 'the worktree base ignores itself, so git status shows nothing');

        $this->assertTrue($manager->hasWork('outer'));
        $this->assertFalse($manager->releaseIfUnused('outer'));
        $this->assertStringEqualsFile($inner . '/a.txt', "unsaved\n");
    }

    public function testTheSweepTakesAStaleSettledTreeAndKeepsItsFiles(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('settled');
        file_put_contents($path . '/notes.txt', 'n');
        symlink('gone', $path . '/dangling');
        touch($path . '/notes.txt', time() - 90 * 86400);
        $manager->markSettled('settled');
        $this->backdate('settled');

        $this->assertSame(1, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));

        $this->assertDirectoryDoesNotExist($path);
        $kept = $manager->scratchBasePath() . '/settled/' . FinishedWorktree::SET_ASIDE_DIR;
        $this->assertStringEqualsFile($kept . '/notes.txt', 'n', 'the scratch sweep that follows counts from the move, not from the file');
        $this->assertSame('gone', readlink($kept . '/dangling'));
    }

    public function testTheSweepLeavesATreeWhoseRunIsAliveOrUnknown(): void
    {
        $manager = WorktreeManager::new($this->repo);
        foreach (['live', 'unknown', 'dead'] as $id) {
            file_put_contents($manager->createWorktree($id) . '/notes.txt', 'n');
        }
        $manager->markRunning('live');
        $this->backdate('live');
        $this->backdate('unknown');
        // This process's number with another start time: a recycled pid.
        $this->backdate('dead', ['run' => ['pid' => getmypid(), 'start' => 1]]);

        $removed = WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30);

        $this->assertDirectoryExists($manager->worktreePath('live'));
        $this->assertDirectoryExists($manager->worktreePath('unknown'), 'an entry that never recorded its run says nothing about it');
        if (\SugarCraft\Code\Support\ProcessTree::available()) {
            $this->assertSame(1, $removed);
        }

        // Unused as well, a live run's tree stays.
        unlink($manager->worktreePath('live') . '/notes.txt');
        WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30);
        $this->assertDirectoryExists($manager->worktreePath('live'));
    }

    public function testAKeptTreeIsMeasuredAndTheLaunchNamesTheDirectoryOnceTheyAreLarge(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('kept');
        file_put_contents($path . '/data.bin', random_bytes(64 * 1024));
        $manager->markSettled('kept');
        $this->assertGreaterThanOrEqual(64 * 1024, $manager->keptBytes());

        LaunchNotices::reset();
        try {
            LaunchContext::noteKeptWorktrees($manager);
            $this->assertSame([], LaunchNotices::rows());

            $this->backdate('kept', ['bytes' => 6 * 1024 ** 3]);
            LaunchContext::noteKeptWorktrees(WorktreeManager::new($this->repo));
            $rows = json_encode(LaunchNotices::rows(), \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
            $this->assertStringContainsString($manager->basePath(), $rows);
            $this->assertStringContainsString('6.0 GB', $rows);
        } finally {
            LaunchNotices::reset();
        }
    }

    public function testTheMeasuredSizeFollowsNoLinksAndStopsAtItsEntryLimit(): void
    {
        $outside = $this->root . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/big.bin', random_bytes(512 * 1024));
        $tree = $this->root . '/tree';
        mkdir($tree . '/sub', 0o700, true);
        file_put_contents($tree . '/sub/small.bin', random_bytes(8 * 1024));
        symlink($outside, $tree . '/link');

        $size = WorktreeFootprint::measure($tree);

        $this->assertGreaterThanOrEqual(8 * 1024, $size);
        $this->assertLessThan(512 * 1024, $size);
        $this->assertSame(0, WorktreeFootprint::measure($tree, 0));
        $this->assertSame(0, WorktreeFootprint::measure($this->root . '/absent'));
    }

    private function commit(string $tree, string $file, string $content): void
    {
        file_put_contents($tree . '/' . $file, $content);
        $git = GitRunner::new($tree);
        self::assertTrue($git->run('add', $file)['ok']);
        self::assertTrue($git->run('commit', '-q', '-m', 'add ' . $file)['ok']);
    }

    /** @return list<string> every path under $tree, git's own files left out */
    private function listing(string $tree): array
    {
        $paths = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($files as $file) {
            $paths[] = $file->getPathname();
        }
        sort($paths);

        return $paths;
    }

    /** @param array<string, mixed> $fields */
    private function backdate(string $id, array $fields = []): void
    {
        $file = $this->repo . '/.candy-code/worktrees/.registry.json';
        $registry = json_decode((string) file_get_contents($file), true, 16, \JSON_THROW_ON_ERROR);
        $registry[$id] = [...$registry[$id], 'createdAt' => (new \DateTimeImmutable('-60 days'))->format(\DateTimeImmutable::ATOM), ...$fields];
        file_put_contents($file, json_encode($registry, \JSON_THROW_ON_ERROR));
    }

    public function testTwoManagersLoadedTogetherKeepEachOthersEntries(): void
    {
        // Two forked members hold the registry as it stood when they loaded.
        $first = WorktreeManager::new($this->repo);
        $second = WorktreeManager::new($this->repo);

        $first->createWorktree('member-a');
        $second->createWorktree('member-b');

        $this->assertSame(['member-a', 'member-b'], array_keys(WorktreeManager::new($this->repo)->listWorktrees()));

        $first->removeWorktree('member-a');
        $this->assertSame(['member-b'], array_keys(WorktreeManager::new($this->repo)->listWorktrees()), 'a removal drops only its own entry');
    }

    public function testARelativeBaseIsTheRepositorysNotTheWorkingDirectorys(): void
    {
        $elsewhere = $this->root . '/elsewhere';
        mkdir($elsewhere);
        $cwd = getcwd();
        chdir($elsewhere);
        try {
            $path = WorktreeManager::new($this->repo)->createWorktree('anchored');
        } finally {
            chdir((string) $cwd);
        }

        $this->assertStringStartsWith($this->repo . '/.candy-code/worktrees/', $path);
        $this->assertDirectoryExists($path);
        $this->assertDirectoryDoesNotExist($elsewhere . '/.candy-code');
        $this->assertFileExists($this->repo . '/.candy-code/worktrees/.gitignore');
    }

    public function testAnIsolatedRunsScratchOutlivesItsUnusedTreeAndIsNamed(): void
    {
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = \SugarCraft\Code\Agents\WorktreeIsolation::enter($manager, 'reviewer', 'rev1', null);
        $this->assertNotNull($worktree);
        $scratch = $worktree['scratch'];
        $this->assertIsString($scratch);
        $this->assertDirectoryExists($scratch);
        $this->assertStringStartsNotWith(realpath($worktree['path']) . '/', $scratch, 'scratch sits beside the tree, not in it');
        file_put_contents($scratch . '/verdict.md', "VERDICT: ok\n");

        [$note] = \SugarCraft\Code\Agents\WorktreeIsolation::leave($manager, $worktree, 'reviewer');

        $this->assertDirectoryDoesNotExist($worktree['path'], 'a tree with no work is still removed');
        $this->assertFileExists($scratch . '/verdict.md', 'the verdict survives the tree');
        $this->assertStringContainsString($scratch, $note);
    }

    public function testAnEmptyScratchDirectoryLeavesWithItsTree(): void
    {
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = \SugarCraft\Code\Agents\WorktreeIsolation::enter($manager, 'reviewer', 'rev2', null);
        $this->assertNotNull($worktree);

        [$note] = \SugarCraft\Code\Agents\WorktreeIsolation::leave($manager, $worktree, 'reviewer');

        $this->assertSame('', $note);
        $this->assertDirectoryDoesNotExist((string) $worktree['scratch']);
    }

    public function testAStaleScratchDirectoryIsSweptWithTheStaleTrees(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $scratch = $manager->scratchPath('old-run');
        file_put_contents($scratch . '/notes.md', 'x');
        touch($scratch . '/notes.md', time() - 90 * 86400);
        touch($scratch, time() - 90 * 86400);
        $fresh = $manager->scratchPath('new-run');

        $manager->cleanupStaleWorktrees(30);

        $this->assertDirectoryDoesNotExist($scratch);
        $this->assertDirectoryExists($fresh);
    }

    public function testTheParentCanReadAScratchBaseOutsideTheProject(): void
    {
        $outside = $this->root . '/elsewhere';
        mkdir($outside);
        putenv('CANDY_CODE_WORKTREES_DIR=' . $outside);

        $this->assertContains(
            $outside . '/' . WorktreeManager::SCRATCH_DIR,
            \SugarCraft\Code\Cli\LaunchContext::harnessReadRoots($this->repo, null),
            'a scratch base outside the root is listed as a read-only root, before any run creates it',
        );

        putenv('CANDY_CODE_WORKTREES_DIR');
        mkdir($this->repo . '/.candy-code/worktrees', 0o700, true);
        $this->assertNotContains(
            WorktreeManager::new($this->repo)->scratchBasePath(),
            \SugarCraft\Code\Cli\LaunchContext::harnessReadRoots($this->repo, null),
            'the default in-project base is already inside the jail',
        );
    }

    public function testAScratchIdMustBeOnePlainName(): void
    {
        $manager = WorktreeManager::new($this->repo);
        foreach (['', '.', '..', '.hidden', 'a/b', 'a\\b', "a\0b", '../x'] as $id) {
            try {
                $manager->scratchPath($id);
                $this->fail('accepted scratch id ' . json_encode($id));
            } catch (\InvalidArgumentException) {
                $this->assertFalse($manager->releaseScratchIfEmpty($id), 'release refuses ' . json_encode($id) . ' too');
            }
        }
        $this->assertStringEndsWith('/.scratch/subagent_1', $manager->scratchPath('subagent_1'));
    }

    public function testAStaleScratchWhoseWorktreeIsStillRegisteredIsKept(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $manager->createWorktree('kept');
        file_put_contents($manager->worktreePath('kept') . '/dirty.txt', "work\n");
        $scratch = $manager->scratchPath('kept');
        file_put_contents($scratch . '/notes.md', 'x');
        touch($scratch . '/notes.md', time() - 90 * 86400);
        touch($scratch, time() - 90 * 86400);

        $manager->cleanupStaleWorktrees(30);

        $this->assertFileExists($scratch . '/notes.md', 'the kept tree\'s resume still finds its notes');
    }
}

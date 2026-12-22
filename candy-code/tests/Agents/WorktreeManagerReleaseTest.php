<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\ScratchSessions;
use SugarCraft\Code\Agents\SetAsideFiles;
use SugarCraft\Code\Agents\WorktreeConfig;
use SugarCraft\Code\Agents\WorktreeFootprint;
use SugarCraft\Code\Agents\WorktreeIsolation;
use SugarCraft\Code\Agents\WorktreeManager;
use SugarCraft\Code\Agents\WorktreeRunEnd;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Tests\Support\DiscardsErrorLogTrait;
use SugarCraft\Code\Workspace\GitRunner;

/**
 * Roadmap 4.9, the manager's half of isolated runs: a tree is released only
 * when nothing was made in it, kept with everything in it otherwise, and never
 * when it is named; the sweep takes a stale one only without losing a file; the
 * registry merges concurrent writers instead of letting the last one win; a
 * relative base is the repository's, not the process's working directory.
 */
final class WorktreeManagerReleaseTest extends TestCase
{
    use DiscardsErrorLogTrait;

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
        file_put_contents($this->repo . '/.gitignore', "/build/\nvendor/\nnode_modules/\n*.log\n.env\n/.candy-code/\n");
        self::assertTrue($git->run('add', 'a.txt', '.gitignore')['ok']);
        self::assertTrue($git->run('commit', '-q', '-m', 'initial')['ok']);
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        if (isset($this->root) && is_dir($this->root)) {
            exec('chmod -R u+rwx ' . escapeshellarg($this->root) . ' 2>&1; rm -rf ' . escapeshellarg($this->root) . ' 2>&1');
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

    /**
     * What a run can leave that exists nowhere else.
     *
     * @return iterable<string, array{\Closure(self, string): void, string}>
     */
    public static function whatARunCanMake(): iterable
    {
        $write = static fn (string $file): \Closure => static function (self $t, string $path) use ($file): void {
            is_dir(\dirname($path . '/' . $file)) || mkdir(\dirname($path . '/' . $file), 0o700, true);
            file_put_contents($path . '/' . $file, 'the only copy');
        };

        $git = static fn (string $path, string ...$arguments): array => GitRunner::new($path)->run(...$arguments);

        yield 'an untracked file' => [$write('notes.txt'), '1 untracked file: notes.txt'];
        yield 'a modified tracked file' => [$write('a.txt'), '1 changed tracked file: a.txt'];
        yield 'a staged file' => [static function (self $t, string $path) use ($write): void {
            $write('s.txt')($t, $path);
            GitRunner::new($path)->run('add', 's.txt');
        }, '1 changed tracked file: s.txt'];
        yield 'a deleted tracked file' => [static fn (self $t, string $path) => unlink($path . '/a.txt'), '1 changed tracked file: a.txt'];
        yield 'an ignored file' => [$write('run.log'), '1 ignored file: run.log'];
        yield 'files in an ignored directory' => [$write('build/deep/report.md'), '1 ignored file: build/deep/report.md'];
        yield 'an ignored file like the checkout\'s, with other bytes' => [$write('.env'), '1 ignored file: .env'];
        yield 'a directory called vendor nobody installed' => [$write('vendor/mine/Source.php'), '1 ignored file: vendor/mine/Source.php'];
        yield 'a cache name inside an ignored directory' => [$write('build/node_modules/note.md'), '1 ignored file: build/node_modules/note.md'];
        yield 'what a run nested in it left in its scratch directory' => [$write('.candy-code/worktrees/.scratch/inner/verdict.md'), '1 ignored file: .candy-code/worktrees/.scratch/inner/verdict.md'];
        yield 'a file git was told not to look at' => [static function (self $t, string $path) use ($write): void {
            GitRunner::new($path)->run('update-index', '--assume-unchanged', 'a.txt');
            $write('a.txt')($t, $path);
        }, '1 changed tracked file: a.txt'];
        yield 'an untracked file the configuration hides' => [static function (self $t, string $path) use ($write): void {
            GitRunner::new($path)->run('config', 'status.showUntrackedFiles', 'no');
            $write('notes.txt')($t, $path);
        }, '1 untracked file: notes.txt'];
        foreach (['nested' => 'an untracked repository', 'node_modules/pkg' => 'a repository in a cache directory', 'build/x' => 'a repository in an ignored directory'] as $at => $label) {
            yield $label => [static function (self $t, string $path) use ($at): void {
                mkdir($path . '/' . $at, 0o700, true);
                GitRunner::new($path . '/' . $at)->run('init', '-q');
            }, 'nested git repositor'];
        }
        yield 'a commit left behind where git records no history' => [static function (self $t, string $path) use ($git): void {
            self::assertTrue($git($path, 'checkout', '-q', '--detach')['ok']);
            $t->commit($path, 'own.txt', "own\n");
            self::assertTrue($git($path, 'checkout', '-q', (string) WorktreeManager::new($t->repo)->branchOf('busy'))['ok']);
        }, 'commits made since it was created'];
        yield 'the only copy of a file, which the checkout reaches through a link' => [static function (self $t, string $path) use ($write): void {
            $write('build/only.md')($t, $path);
            symlink($path . '/build', $t->repo . '/build');
        }, '1 ignored file: build/only.md'];
        yield 'a directory nobody may read' => [static function (self $t, string $path) use ($write): void {
            if (posix_geteuid() === 0) {
                self::markTestSkipped('root reads everything');
            }
            $write('data/db')($t, $path);
            chmod($path . '/data', 0);
        }, 'something that could not be checked'];
        yield 'an ignored directory nobody may read' => [static function (self $t, string $path) use ($write): void {
            if (posix_geteuid() === 0) {
                self::markTestSkipped('root reads everything');
            }
            $write('build/deep/db')($t, $path);
            chmod($path . '/build/deep', 0);
        }, 'something that could not be checked'];
        yield 'a commit' => [static fn (self $t, string $path) => $t->commit($path, 'own.txt', "own\n"), 'commits made since it was created'];
        yield 'a commit reset away again' => [static function (self $t, string $path): void {
            $t->commit($path, 'own.txt', "own\n");
            self::assertTrue(GitRunner::new($path)->run('reset', '-q', '--hard', 'HEAD~1')['ok']);
        }, 'commits made since it was created'];
        yield 'commits on its branch behind a detached HEAD' => [static function (self $t, string $path): void {
            $t->commit($path, 'own.txt', "own\n");
            self::assertTrue(GitRunner::new($path)->run('checkout', '-q', '--detach', 'HEAD~1')['ok']);
        }, 'commits made since it was created'];
        yield 'a nested worktree git does not show' => [static function (self $t, string $path): void {
            mkdir($path . '/trees');
            file_put_contents($path . '/trees/.gitignore', "*\n");
            self::assertTrue(GitRunner::new($path)->run('worktree', 'add', '-q', '-b', 'inner', $path . '/trees/inner')['ok']);
        }, 'another worktree inside it'];
        yield 'a lock' => [static fn (self $t, string $path) => GitRunner::new($path)->run('worktree', 'lock', $path), 'a lock'];
        $underway = 'a git operation that is not finished, or refs of its own';
        yield 'edits a stopped rebase put aside' => [static function (self $t, string $path) use ($git): void {
            file_put_contents($path . '/a.txt', "hours of work\n");
            self::assertTrue($git($path, '-c', 'rebase.autoStash=true', '-c', 'sequence.editor=sed -i 1ibreak', 'rebase', '-i', 'HEAD')['ok']);
            self::assertSame('', trim($git($path, 'status', '--porcelain')['stdout']), 'nothing shows in the status');
        }, $underway];
        yield 'patches a stopped am holds' => [static function (self $t, string $path) use ($git): void {
            file_put_contents($path . '/../../patch', "From 0 Mon Sep 17 00:00:00 2001\nFrom: a <a@a>\nDate: Mon, 1 Dec 2026 00:00:00 +0000\nSubject: p\n\n---\ndiff --git a/none b/none\n--- a/none\n+++ b/none\n@@ -1 +1 @@\n-x\n+y\n--\n");
            self::assertFalse($git($path, 'am', $path . '/../../patch')['ok']);
        }, $underway];
        foreach (['MERGE_HEAD', 'MERGE_AUTOSTASH', 'CHERRY_PICK_HEAD', 'REVERT_HEAD', 'BISECT_LOG', 'sequencer'] as $trace) {
            yield 'an operation git notes in ' . $trace => [static function (self $t, string $path) use ($git, $trace): void {
                file_put_contents(trim($git($path, 'rev-parse', '--absolute-git-dir')['stdout']) . '/' . $trace, trim($git($path, 'rev-parse', 'HEAD')['stdout']) . "\n");
            }, $underway];
        }
        yield 'a commit only a ref of the tree holds' => [static function (self $t, string $path) use ($git): void {
            $commit = trim($git($path, 'commit-tree', '-m', 'kept', 'HEAD^{tree}')['stdout']);
            self::assertTrue($git($path, 'update-ref', 'refs/worktree/kept', $commit)['ok']);
        }, $underway];
        yield 'no branch to look at' => [static function (self $t, string $path): void {
            self::assertTrue(GitRunner::new($path)->run('checkout', '-q', '-b', 'renamed')['ok']);
            self::assertTrue(GitRunner::new($path)->run('branch', '-D', (string) WorktreeManager::new($t->repo)->branchOf('busy'))['ok']);
        }, 'something that could not be checked'];
    }

    /**
     * @dataProvider whatARunCanMake
     *
     * @param \Closure(self, string): void $work
     */
    public function testATreeAnythingWasMadeInStaysAtTheEndOfItsRunAndSaysWhat(\Closure $work, string $named): void
    {
        file_put_contents($this->repo . '/.env', 'the checkout\'s');
        self::assertTrue(GitRunner::new($this->repo)->run('config', 'core.logAllRefUpdates', 'false')['ok']);
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = WorktreeIsolation::enter($manager, 'coder', 'busy', null);
        self::assertNotNull($worktree);
        $path = $worktree['path'];
        $work($this, $path);
        $before = $this->listing($path);
        $this->assertStringContainsString($named, implode('; ', $this->inspected($manager, 'busy')), 'seen at the first look');

        [$note, $kept] = WorktreeIsolation::leave($manager, $worktree, 'coder', WorktreeRunEnd::Finished);

        $this->assertSame('busy', $kept);
        $this->assertSame($before, $this->listing($path));
        $this->assertStringContainsString($path, $note);
        $this->assertStringContainsString($named, $note);
        $this->assertNotNull($manager->branchOf('busy'));

        // However old it is, a run that stopped short keeps all of it.
        $this->backdate('busy', ['end' => WorktreeRunEnd::Stopped->value]);
        $this->assertSame(0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));
        $this->assertSame($before, $this->listing($path));
    }

    public function testWhatACommandBuildsAgainDoesNotKeepATreeAndIsNamed(): void
    {
        file_put_contents($this->repo . '/.env', "TOKEN=x\n");
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = WorktreeIsolation::enter($manager, 'coder', 'clean', null);
        self::assertNotNull($worktree);
        $path = $worktree['path'];
        mkdir($path . '/vendor/composer', 0o700, true);
        file_put_contents($path . '/vendor/autoload.php', '<?php');
        mkdir($path . '/node_modules/pkg', 0o700, true);
        file_put_contents($path . '/node_modules/pkg/index.js', 'x');
        // As `.worktreeinclude` copies it: the checkout holds the same bytes.
        copy($this->repo . '/.env', $path . '/.env');
        // An unused tree nested in this one leaves only this package's own files.
        $inner = WorktreeManager::new($path);
        $inner->createWorktree('inner');
        $this->assertTrue($inner->releaseIfUnused('inner'));

        [$note, $kept] = WorktreeIsolation::leave($manager, $worktree, 'coder');

        $this->assertNull($kept, $note);
        $this->assertDirectoryDoesNotExist($path);
        $this->assertStringContainsString('node_modules, vendor', $note);
        $this->assertStringNotContainsString('.env', $note);
    }

    /** A run that was killed did not end, so nobody was told at its end what is in the tree. */
    public function testAResumeIsToldWhatWentWithATreeThatHeldNothingElse(): void
    {
        $manager = WorktreeManager::new($this->repo);
        foreach (['patched' => "node_modules, sub\x01\xff/node_modules", 'clean' => ''] as $id => $gone) {
            [$worktree] = WorktreeIsolation::enter($manager, 'coder', $id, null);
            self::assertNotNull($worktree);
            $this->assertSame('', $worktree['gone']);
            foreach (array_filter(explode(', ', $gone)) as $name) {
                mkdir($worktree['path'] . '/' . $name, 0o700, true);
                file_put_contents($worktree['path'] . '/' . $name . '/p.js', 'patched');
            }
            $this->backdate($id, ['runs' => []]);
        }

        $this->assertSame(2, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));

        $this->assertSame(['patched'], array_values(array_diff((array) scandir($manager->setAsideBasePath()), ['.', '..'])), 'nothing to say about the other');
        [$again, $why] = WorktreeIsolation::enter(WorktreeManager::new($this->repo), 'coder', 'other', 'patched');
        $this->assertNotNull($again, $why);
        $this->assertSame($manager->basePath() . '/patched', $again['path']);
        $this->assertStringContainsString('again: node_modules, sub', $again['gone']);
        $this->assertTrue(mb_check_encoding($again['gone'], 'UTF-8'));

        [$then] = WorktreeIsolation::enter(WorktreeManager::new($this->repo), 'coder', 'other', 'patched');
        $this->assertSame('', $then['gone'] ?? null, 'said once');
    }

    public function testWhatIsStillInATreeWhoseCleanUpWasCutOffIsNotCalledGone(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('half');
        mkdir($path . '/node_modules');
        self::assertTrue(SetAsideFiles::move($path, [], $manager->setAsideBasePath() . '/half', 'b', 't', ['node_modules', 'vendor']));

        [$again] = WorktreeIsolation::enter($manager, 'coder', 'other', 'half');

        $this->assertStringContainsString('again: vendor.', $again['gone'] ?? '');
    }

    public function testABranchGoesOnlyWhenAnotherRefHoldsItsCommits(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $git = GitRunner::new($this->repo);
        $exists = static fn (string $branch): bool => $git->run('rev-parse', '--verify', '--quiet', 'refs/heads/' . $branch)['ok'];

        // The one place the commit was on is gone by the time the run ends.
        self::assertTrue($git->run('checkout', '-q', '-b', 'topic')['ok']);
        $this->commit($this->repo, 'topic.txt', "topic\n");
        $manager->createWorktree('last');
        $last = (string) $manager->branchOf('last');
        self::assertTrue($git->run('checkout', '-q', 'main')['ok']);
        self::assertTrue($git->run('branch', '-D', 'topic')['ok']);

        $this->assertTrue($manager->releaseIfUnused('last'));
        $this->assertTrue($exists($last), 'its branch is the last one that holds the commit');
    }

    /**
     * How a run's commits can have reached the default branch, and whether
     * the branch that holds the originals may go with the tree.
     *
     * @return iterable<string, array{\Closure(self, string): void, bool, bool}>
     */
    public static function landings(): iterable
    {
        $merge = static fn (self $t, string $branch) => self::assertTrue(GitRunner::new($t->repo)->run('merge', '-q', '--no-edit', $branch)['ok']);

        yield 'merged' => [$merge, true, true];
        yield 'squashed into one commit with the same files' => [static function (self $t, string $branch): void {
            self::assertTrue(GitRunner::new($t->repo)->run('merge', '-q', '--squash', $branch)['ok']);
            self::assertTrue(GitRunner::new($t->repo)->run('commit', '-q', '-m', 'squashed')['ok']);
        }, true, false];
        yield 'applied as an equal patch to a file that differs elsewhere' => [static function (self $t, string $branch): void {
            file_put_contents($t->repo . '/long.txt', "changed\n" . $t->long());
            self::assertTrue(GitRunner::new($t->repo)->run('commit', '-q', '-a', '-m', 'on the checkout')['ok']);
            self::assertTrue(GitRunner::new($t->repo)->run('cherry-pick', $branch . '~1', $branch)['ok']);
        }, true, false];
        yield 'rewritten on the way' => [static function (self $t, string $branch): void {
            $t->commit($t->repo, 'long.txt', $t->long() . "end, in other words\n");
        }, false, false];
        yield 'not at all' => [static fn () => null, false, false];
        yield 'on one of two possible default branches' => [static function (self $t, string $branch) use ($merge): void {
            $merge($t, $branch);
            GitRunner::new($t->repo)->run('branch', 'master');
        }, false, false];
    }

    /**
     * @dataProvider landings
     *
     * @param \Closure(self, string): void $land
     */
    public function testTheSweepTakesAStaleFinishedTreeOnceItsCommitsLanded(\Closure $land, bool $landed, bool $branchGoes): void
    {
        $this->commit($this->repo, 'long.txt', $this->long());
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('settled');
        $branch = (string) $manager->branchOf('settled');
        $this->commit($path, 'long.txt', $this->long() . "end\n");
        $this->commit($path, 'own.txt', "own\n");
        $this->commit($this->repo, 'other.txt', "other\n");
        $land($this, $branch);
        $before = $this->listing($path);
        $manager->markEnded('settled', WorktreeRunEnd::Finished);

        $this->backdate('settled', ['endedAt' => date(\DATE_ATOM)]);
        $this->assertSame(0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30), 'the period counts from the end of the run');
        foreach ([WorktreeRunEnd::Stopped->value, WorktreeRunEnd::Continuing->value, null] as $end) {
            $this->backdate('settled', ['end' => $end]);
            $this->assertSame(0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30), 'only a finished run gives its tree up');
        }
        $this->backdate('settled', ['end' => WorktreeRunEnd::Finished->value]);
        $this->assertSame($landed ? 1 : 0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));

        $this->assertSame($landed, !is_dir($path));
        $this->assertSame($branchGoes, !GitRunner::new($this->repo)->run('rev-parse', '--verify', '--quiet', 'refs/heads/' . $branch)['ok']);
        if (!$landed) {
            $this->assertSame($before, $this->listing($path));
        }
    }

    private function long(): string
    {
        return implode("\n", range(1, 40)) . "\n";
    }

    public function testWhatTheSweepSetsAsideNeverExpiresIsCountedAndComesBackWithAResume(): void
    {
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = WorktreeIsolation::enter($manager, 'coder', 'settled', null);
        self::assertNotNull($worktree);
        $path = $worktree['path'];
        $branch = (string) $manager->branchOf('settled');
        $this->commit($path, 'own.txt', "own\n");
        self::assertTrue(GitRunner::new($this->repo)->run('merge', '-q', $branch)['ok']);
        $this->commit($this->repo, 'later.txt', "later\n");
        mkdir($path . '/build/deep dir', 0o700, true);
        file_put_contents($path . '/build/deep dir/verdict é.md', 'clean');
        file_put_contents($path . '/notes.txt', 'n');
        symlink('gone', $path . '/dangling');
        mkdir($path . '/node_modules');
        file_put_contents($path . '/node_modules/x.js', 'x');
        [$note] = WorktreeIsolation::leave($manager, $worktree, 'coder', WorktreeRunEnd::Finished);
        $this->assertStringContainsString('Not kept when this tree is cleaned up later, because a command can build it again: node_modules.', $note);
        $this->backdate('settled');

        $this->assertSame(1, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));

        $this->assertDirectoryDoesNotExist($path);
        $scratch = $manager->basePath() . '/.set-aside/settled';
        $aside = $scratch . '/' . SetAsideFiles::DIRECTORY;
        $this->assertFileDoesNotExist($manager->scratchBasePath() . '/settled', 'an earlier version deletes what is in there by its age');
        $this->assertStringEqualsFile($aside . '/build/deep dir/verdict é.md', 'clean');
        $this->assertStringEqualsFile($aside . '/notes.txt', 'n');
        $this->assertSame('gone', readlink($aside . '/dangling'));
        $this->assertDirectoryDoesNotExist($aside . '/node_modules');
        $this->assertSame(['node_modules'], SetAsideFiles::note($scratch)['rebuildable'] ?? null);
        $this->assertGreaterThanOrEqual(6, WorktreeManager::new($this->repo)->keptBytes());

        // Years later.
        // `-h`, so the link's own time is old too: one young entry would keep the directory anyway.
        exec('find ' . escapeshellarg($scratch) . ' -depth -exec touch -h -d 2001-01-01 {} + 2>&1', $output, $failed);
        self::assertSame(0, $failed);
        WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30);
        $this->assertFileExists($aside . '/notes.txt');

        [$again, $why] = WorktreeIsolation::enter(WorktreeManager::new($this->repo), 'coder', 'other-run', 'settled');
        self::assertNotNull($again, $why);
        $this->assertSame([$path, $worktree['scratch']], [$again['path'], $again['scratch']]);
        $this->assertStringContainsString('again: node_modules.', $again['gone']);
        $this->assertStringEqualsFile($path . '/build/deep dir/verdict é.md', 'clean');
        $this->assertStringEqualsFile($path . '/notes.txt', 'n');
        $this->assertSame('gone', readlink($path . '/dangling'));
        $this->assertStringEqualsFile($path . '/own.txt', "own\n");
        $this->assertFileDoesNotExist($path . '/later.txt', 'it stands on the commit it stood on');
        $this->assertDirectoryDoesNotExist($scratch);
        $this->assertSame($branch, WorktreeManager::new($this->repo)->branchOf('settled'));
    }

    /** @return iterable<string, array{\Closure(self, string): void}> */
    public static function whatCannotBeSetAside(): iterable
    {
        yield 'a file over the size limit' => [static fn (self $t, string $path) => file_put_contents($path . '/big.bin', str_repeat('x', SetAsideFiles::MAX_FILE_BYTES + 1))];
        yield 'an ignored file over the size limit' => [static fn (self $t, string $path) => file_put_contents($path . '/big.log', str_repeat('x', SetAsideFiles::MAX_FILE_BYTES + 1))];
        yield 'files over the limit together' => [static function (self $t, string $path): void {
            for ($i = 0; $i <= 10; $i++) {
                file_put_contents($path . '/part' . $i, str_repeat('x', SetAsideFiles::MAX_FILE_BYTES));
            }
        }];
        yield 'a repository' => [static function (self $t, string $path): void {
            mkdir($path . '/build/repo', 0o700, true);
            GitRunner::new($path . '/build/repo')->run('init', '-q', '--bare');
        }];
        yield 'a modified tracked file' => [static fn (self $t, string $path) => file_put_contents($path . '/a.txt', "two\n")];
        yield 'a directory for the files that cannot be made' => [static function (self $t, string $path): void {
            file_put_contents($path . '/notes.txt', 'n');
            mkdir(\dirname($path) . '/.set-aside');
            touch(\dirname($path) . '/.set-aside/stuck');
        }];
        yield 'a process working in it' => [static function (self $t, string $path): void {
            if (!\SugarCraft\Code\Support\ProcessTree::available()) {
                self::markTestSkipped('needs /proc');
            }
            file_put_contents($path . '/notes.txt', 'n');
            $process = proc_open(['sleep', '60'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, $path);
            self::assertIsResource($process);
            $t->process = $process;
        }];
        yield 'a branch that switched' => [static function (self $t, string $path): void {
            GitRunner::new($path)->run('checkout', '-q', '-b', 'elsewhere');
            file_put_contents($path . '/notes.txt', 'n');
        }];
        yield 'an amended commit' => [static function (self $t, string $path): void {
            $t->commit($path, 'own.txt', "draft\n");
            file_put_contents($path . '/own.txt', "own\n");
            self::assertTrue(GitRunner::new($path)->run('commit', '-q', '-a', '--amend', '-m', 'own')['ok']);
            self::assertTrue(GitRunner::new($t->repo)->run('merge', '-q', (string) WorktreeManager::new($t->repo)->branchOf('stuck'))['ok']);
        }];
    }

    /** @var resource|null */
    public mixed $process = null;

    /**
     * @dataProvider whatCannotBeSetAside
     *
     * @param \Closure(self, string): void $work
     */
    public function testAFinishedTreeStaysWholeWhenNotAllOfItCanBeSetAside(\Closure $work): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('stuck');
        $work($this, $path);
        $before = $this->listing($path);
        $manager->markEnded('stuck', WorktreeRunEnd::Finished);
        $this->backdate('stuck');

        self::withErrorLogDiscarded(fn () => $this->assertSame(0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30)));
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        $this->assertSame($before, $this->listing($path));
        $this->assertNotNull($manager->branchOf('stuck'));
        $this->assertDirectoryDoesNotExist($manager->setAsideBasePath() . '/stuck');
    }

    public function testFilesAnEarlierVersionPutIntoTheScratchDirectoryStayAndCount(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('early');
        file_put_contents($path . '/notes.txt', 'notes');
        $tip = trim(GitRunner::new($path)->run('rev-parse', 'HEAD')['stdout']);
        $scratch = $manager->scratchPath('early');
        self::assertTrue(SetAsideFiles::move($path, ['notes.txt'], $scratch, (string) $manager->branchOf('early'), $tip));
        self::assertTrue($manager->releaseIfUnused('early'));
        exec('find ' . escapeshellarg($scratch) . ' -depth -exec touch -h -d 2001-01-01 {} + 2>&1', $output, $failed);
        self::assertSame(0, $failed);

        $later = WorktreeManager::new($this->repo);
        $later->cleanupStaleWorktrees(30);

        $this->assertSame(5, $later->keptBytes());
        $this->assertSame($path, $later->reopen('early'));
        $this->assertStringEqualsFile($path . '/notes.txt', 'notes');
    }

    public function testTheNoteAboutATreeNothingWasKeptFromExpires(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('plain');
        $branch = (string) $manager->branchOf('plain');
        $this->commit($path, 'own.txt', "own\n");
        self::assertTrue(GitRunner::new($this->repo)->run('merge', '-q', $branch)['ok']);
        $manager->markEnded('plain', WorktreeRunEnd::Finished);
        $this->backdate('plain');
        $sweep = fn (): int => WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30);
        $this->assertSame(1, $sweep());
        $note = $manager->setAsideBasePath() . '/plain/worktree-files.json';

        $sweep();
        $this->assertFileExists($note, 'a resume makes the tree again from it');

        touch($note, time() - 60 * 86400);
        $sweep();
        $this->assertDirectoryDoesNotExist(\dirname($note));
    }

    public function testATreeGitRefusesToRemoveStaysWithItsEntryAndItsFiles(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('refused');
        file_put_contents($path . '/notes.txt', 'the only copy');

        self::withErrorLogDiscarded(function () use ($manager): void {
            try {
                $manager->removeWorktree('refused');
            } catch (\RuntimeException $refusal) {
                $this->assertStringContainsString('still on disk', $refusal->getMessage());

                return;
            }
            $this->fail('a removal git refused was reported as done');
        });

        $this->assertStringEqualsFile($path . '/notes.txt', 'the only copy');
        $this->assertNotNull($manager->branchOf('refused'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['.set-aside'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['.scratch'], 'where they were put first')]
    public function testASweepThatDiedHalfwayLosesNothingAndIsPutRight(string $where): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('half');
        foreach (['one.txt', 'two.txt'] as $file) {
            file_put_contents($path . '/' . $file, $file);
        }
        // Killed after the first file moved.
        self::assertTrue(SetAsideFiles::move($path, ['one.txt'], $manager->basePath() . '/' . $where . '/half', 'b', 't'));

        [$again, $why] = WorktreeIsolation::enter($manager, 'coder', 'other', 'half');

        $this->assertNotNull($again, $why);
        $this->assertStringEqualsFile($path . '/one.txt', 'one.txt');
        $this->assertStringEqualsFile($path . '/two.txt', 'two.txt');
        $this->assertFalse(SetAsideFiles::holds($manager->basePath() . '/' . $where . '/half'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['.set-aside'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['.scratch'], 'where they were put first')]
    public function testARunWhoseFilesCannotComeBackIsRefusedAndToldWhereTheyAre(string $where): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('lost');
        file_put_contents($path . '/notes.txt', 'n');
        $scratch = $manager->basePath() . '/' . $where . '/lost';
        self::assertTrue(SetAsideFiles::move($path, ['notes.txt'], $scratch, 'agent-lost', str_repeat('0', 40)));
        self::assertTrue($manager->releaseIfUnused('lost'));

        $worktree = $why = null;
        self::withErrorLogDiscarded(static function () use ($manager, &$worktree, &$why): void {
            [$worktree, $why] = WorktreeIsolation::enter($manager, 'coder', 'other', 'lost');
        });

        $this->assertNull($worktree);
        $this->assertStringContainsString($scratch . '/' . SetAsideFiles::DIRECTORY . ':', $why);
        $this->assertStringEqualsFile($scratch . '/' . SetAsideFiles::DIRECTORY . '/notes.txt', 'n');
        $this->assertSame([], $manager->listWorktrees(), 'and no empty tree was started instead');
    }

    public function testATreeAnotherProcessWorksInStaysAtTheEndOfItsRun(): void
    {
        if (!\SugarCraft\Code\Support\ProcessTree::available()) {
            self::markTestSkipped('needs /proc');
        }
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = WorktreeIsolation::enter($manager, 'coder', 'served', null);
        self::assertNotNull($worktree);
        $process = proc_open(['sleep', '60'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $pipes, $worktree['path']);
        self::assertIsResource($process);
        $this->process = $process;

        [$note] = WorktreeIsolation::leave($manager, $worktree, 'coder', WorktreeRunEnd::Finished);

        $this->assertStringContainsString('another process working in it', $note);
        $this->assertFileExists($worktree['path'] . '/a.txt');

        proc_terminate($process);
        proc_close($process);
        $this->process = null;
        $this->assertTrue($manager->releaseIfUnused($worktree['id']));
    }

    /**
     * A file written between the check and the deletion, by a process that
     * knows the tree by its path or by where it stands.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function lateWrites(): iterable
    {
        yield 'in the tree itself' => ['worktree move', '.leaving/busy/late.log'];
        yield 'at the path it had' => ['worktree move', 'busy/late.log'];
        yield 'at the path it had, below a new directory' => ['worktree move', 'busy/reports/late.log'];
        yield 'at the path it had, while it is deleted' => ['worktree remove', 'busy/late.log'];
    }

    /** @dataProvider lateWrites */
    public function testAFileWrittenWhileItsTreeIsReleasedIsKeptAndSaidToBe(string $during, string $file): void
    {
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = WorktreeIsolation::enter($manager, 'coder', 'busy', null);
        self::assertNotNull($worktree);
        $late = $manager->basePath() . '/' . $file;

        $note = $this->duringGit($during, sprintf('mkdir -p %s; echo late > %s', escapeshellarg(\dirname($late)), escapeshellarg($late)), static fn (): string => WorktreeIsolation::leave($manager, $worktree, 'coder', WorktreeRunEnd::Finished)[0]);

        $this->assertStringEqualsFile($worktree['path'] . '/' . substr($file, (int) strpos($file, 'busy/') + 5), "late\n");
        $this->assertStringContainsString($worktree['path'], $note);
        if ($during === 'worktree move') {
            $this->assertFileExists($worktree['path'] . '/a.txt', 'the whole tree is back');
            $this->assertNotNull($manager->branchOf('busy'));
            $this->assertStringContainsString('late.log', implode(' ', $manager->release('busy')['held']));
        }
    }

    /** Two versions of one file cannot both have its name, so neither is touched and the note says where they are. */
    public function testATreeThatCannotGoBackIsSaidToBeWhereItIs(): void
    {
        $manager = WorktreeManager::new($this->repo);
        [$worktree] = WorktreeIsolation::enter($manager, 'coder', 'busy', null);
        self::assertNotNull($worktree);
        $path = $worktree['path'];
        $aside = $manager->basePath() . '/.leaving/busy';

        $note = $this->duringGit('worktree move', sprintf('mkdir %1$s; echo late > %1$s/a.txt', escapeshellarg($path)), static fn (): string => WorktreeIsolation::leave($manager, $worktree, 'coder', WorktreeRunEnd::Finished)[0]);

        $this->assertStringEqualsFile($path . '/a.txt', "late\n");
        $this->assertStringEqualsFile($aside . '/a.txt', "one\n");
        $this->assertStringContainsString($aside, $note);
        $this->assertStringContainsString($aside, WorktreeIsolation::enter($manager, 'coder', 'other', 'busy')[1]);
    }

    /** What appears after the sweep set the other files aside is somebody's work. */
    public function testAFileWrittenWhileAStaleTreeIsSweptKeepsItWithEverythingInIt(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('busy');
        file_put_contents($path . '/notes.txt', 'n');
        $manager->markEnded('busy', WorktreeRunEnd::Finished);
        $this->backdate('busy');

        $removed = $this->duringGit('worktree move', 'echo late > ' . escapeshellarg($manager->basePath() . '/.leaving/busy/late.log'), fn (): int => WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));

        $this->assertSame(0, $removed);
        $this->assertStringEqualsFile($path . '/late.log', "late\n");
        $this->assertStringEqualsFile($path . '/notes.txt', 'n');
        $this->assertDirectoryDoesNotExist($manager->setAsideBasePath() . '/busy');
    }

    /** Git goes on deleting when the process that asked it to is killed, so it has to hold the lock itself. */
    public function testTheGitCallThatDeletesATreeHoldsItsLock(): void
    {
        if (!is_dir('/proc/self/fd')) {
            self::markTestSkipped('needs /proc');
        }
        $manager = WorktreeManager::new($this->repo);
        $manager->createWorktree('busy');
        $seen = $this->root . '/descriptors';

        $this->assertTrue($this->duringGit('worktree remove', 'ls -l /proc/$$/fd > ' . escapeshellarg($seen), static fn (): bool => $manager->releaseIfUnused('busy')));

        $this->assertStringContainsString('/.locks/busy', (string) file_get_contents($seen));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function deletedBeforeTheKill(): iterable
    {
        yield 'nothing' => [[]];
        yield 'a file' => [['a.txt']];
        yield 'the link to the repository too' => [['a.txt', '.git']];
    }

    /**
     * @param list<string> $deleted
     *
     * @dataProvider deletedBeforeTheKill
     */
    public function testATreeWhoseRemovalWasKilledIsPutRight(array $deleted): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('busy');
        $kill = function () use ($manager, $path, $deleted): void {
            $aside = $manager->basePath() . '/.leaving/busy';
            is_dir(\dirname($aside)) || mkdir(\dirname($aside));
            self::assertTrue(GitRunner::new($this->repo)->run('worktree', 'move', $path, $aside)['ok']);
            foreach ($deleted as $file) {
                unlink($aside . '/' . $file);
            }
        };

        $kill();
        $this->assertArrayHasKey('busy', WorktreeManager::new($this->repo)->listWorktrees(), 'it is not forgotten');
        $this->assertSame($path, WorktreeManager::new($this->repo)->reopen('busy'));
        $this->assertStringEqualsFile($path . '/a.txt', "one\n");
        $this->assertSame('', trim(GitRunner::new($path)->run('status', '--porcelain')['stdout']));

        $kill();
        $this->backdate('busy', ['runs' => []]);
        $this->assertSame(1, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));
        $this->assertDirectoryDoesNotExist($path);
        $this->assertDirectoryDoesNotExist($manager->basePath() . '/.leaving/busy');
    }

    public function testATreeKilledBeforeGitNotedItsMoveIsPutBack(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('busy');
        mkdir($manager->basePath() . '/.leaving');
        self::assertTrue(rename($path, $manager->basePath() . '/.leaving/busy'));

        $this->assertSame($path, $manager->reopen('busy'));

        $this->assertStringEqualsFile($path . '/a.txt', "one\n");
        $this->assertStringContainsString($path . "\n", GitRunner::new($this->repo)->run('worktree', 'list', '--porcelain')['stdout']);
    }

    public function testFilesThatComeBackNeverReplaceOnesThatAreThere(): void
    {
        $tree = $this->root . '/tree';
        $scratch = $this->root . '/scratch';
        mkdir($tree);
        mkdir($scratch);
        foreach (['one.txt', 'two.txt'] as $file) {
            file_put_contents($tree . '/' . $file, 'old');
        }
        self::assertTrue(SetAsideFiles::move($tree, ['one.txt', 'two.txt'], $scratch, 'b', 't'));
        file_put_contents($tree . '/one.txt', 'new');

        $this->assertFalse(SetAsideFiles::restore($tree, $scratch));

        $this->assertStringEqualsFile($tree . '/one.txt', 'new');
        $this->assertStringEqualsFile($tree . '/two.txt', 'old');
        $this->assertStringEqualsFile($scratch . '/' . SetAsideFiles::DIRECTORY . '/one.txt', 'old');
    }

    /** A release deletes the lock file with the tree, under whoever waits for it. */
    public function testALockIsTheOneOthersFind(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $manager->createWorktree('turns');
        $file = $manager->basePath() . '/.locks/turns';
        is_dir(\dirname($file)) || mkdir(\dirname($file));
        $process = proc_open(
            [\PHP_BINARY, '-r', '$l = fopen($argv[1], "c"); flock($l, LOCK_EX); echo "held\n"; usleep(200000); unlink($argv[1]);', $file],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->process = $process;
        self::assertSame("held\n", fgets($pipes[1]));

        $lock = (new \ReflectionMethod($manager, 'lockTree'))->invoke($manager, 'turns');

        self::assertIsResource($lock);
        clearstatcache();
        $this->assertFileExists($file);
        $this->assertSame(fstat($lock)['ino'] ?? null, fileinode($file));
        fclose($lock);
    }

    public function testScratchFilesStayWhileTheirSessionIsOpenAndExpireByTheNewest(): void
    {
        $manager = WorktreeManager::new($this->repo, new WorktreeConfig(worktreeCleanupPeriodDays: 3));
        $scratch = $manager->scratchForRun('done');
        mkdir($scratch . '/sub');
        file_put_contents($scratch . '/sub/new.md', 'n');
        file_put_contents($scratch . '/old.md', 'o');
        $age = static function (int $newestDays) use ($scratch): void {
            touch($scratch . '/old.md', time() - 90 * 86_400);
            touch($scratch . '/sub/new.md', time() - $newestDays * 86_400);
            touch($scratch . '/sub', time() - 90 * 86_400);
            touch($scratch, time() - 90 * 86_400);
        };

        $age(60);
        $manager->cleanupStaleWorktrees();
        $this->assertFileExists($scratch . '/old.md', 'this session is still open');

        $record = $manager->scratchBasePath() . '/' . ScratchSessions::DIRECTORY . '/done';
        $closed = json_encode([['pid' => getmypid(), 'start' => 1]], \JSON_THROW_ON_ERROR);
        file_put_contents($record, $closed);
        $age(2);
        $this->assertSame(['old.md', 'sub/new.md'], $manager->scratchLeft('done')['files']);
        $this->assertSame((new \DateTimeImmutable('+1 day'))->format('Y-m-d'), $manager->scratchLeft('done')['expires']->format('Y-m-d'));
        $manager->cleanupStaleWorktrees();
        $this->assertFileExists($scratch . '/old.md', 'the newest file is not old enough');

        $age(4);
        $manager->cleanupStaleWorktrees();
        $this->assertDirectoryDoesNotExist($scratch);
        $this->assertFileDoesNotExist($record);
    }

    /** A daemon runs what a session handed it, and is gone long before that session. */
    public function testScratchFilesOfADaemonBelongToTheSessionThatStartedIt(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $sessions = ScratchSessions::current();
        $handed = json_encode($sessions, \JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"sessions":' . $handed, (new \SugarCraft\Code\Background\BackgroundSupervisor())->buildSessionDaemonCode('/s', '/b', '/t', 'id', 'task', '/w', 'p', 'm', 5));
        $process = proc_open(
            [\PHP_BINARY, '-r', sprintf(
                'require %s; SugarCraft\Code\Background\BackgroundSessionRunner::main(["sessions" => json_decode($argv[1], true)]); SugarCraft\Code\Agents\WorktreeManager::new($argv[2])->scratchForRun("daemon");',
                var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            ), $handed, $this->repo],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $errors = stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $errors);

        $this->assertSame($sessions, ScratchSessions::open($manager->scratchBasePath() . '/' . ScratchSessions::DIRECTORY . '/daemon'), 'the daemon itself is gone');
    }

    /** Whoever holds a tree's lock decides alone: a sweep passes it by and a resume waits, then says why it could not start. */
    public function testReleaseAndResumeOfOneTreeTakeTurns(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('turns');
        $this->backdate('turns');
        $manager->setLockWaitSecondsForTesting(0.05);
        mkdir($manager->basePath() . '/.locks');
        $lock = fopen($manager->basePath() . '/.locks/turns', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, \LOCK_EX));

        [$worktree, $why] = WorktreeIsolation::enter($manager, 'coder', 'other', 'turns');
        $this->assertNull($worktree);
        $this->assertStringContainsString('another process holds it', $why);
        $this->assertFalse($manager->releaseIfUnused('turns'));
        self::withErrorLogDiscarded(fn () => $this->assertSame(0, $manager->cleanupStaleWorktrees(30)));
        $this->assertDirectoryExists($path);

        fclose($lock);
        [$worktree, $why] = WorktreeIsolation::enter($manager, 'coder', 'other', 'turns');
        $this->assertNotNull($worktree, $why);
        $this->assertSame(0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30), 'the run that went on in it is noted');
        $this->assertDirectoryExists($path);
    }

    public function testARegistryThatCannotBeWrittenStaysAsItWas(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('kept');
        file_put_contents($path . '/notes.txt', 'n');
        $manager->markEnded('kept', WorktreeRunEnd::Finished);
        $registry = $manager->basePath() . '/.registry.json';
        $before = (string) file_get_contents($registry);
        $code = sprintf(
            'require %s; try { SugarCraft\Code\Agents\WorktreeManager::new($argv[1])->markRunning("kept"); echo "written"; } catch (RuntimeException) { echo "refused"; }',
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
        );

        // No file may grow, as on a full disk.
        $process = proc_open(
            ['sh', '-c', 'trap "" XFSZ; ulimit -f 0; exec "$0" -d opcache.enable_cli=0 -r "$1" "$2"', \PHP_BINARY, $code, $this->repo],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $said = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertSame('refused', $said, (string) $errors);
        $this->assertStringEqualsFile($registry, $before);
        $this->assertSame(['.registry.json', '.registry.json.lock'], array_values(preg_grep('/registry/', scandir($manager->basePath()) ?: []) ?: []));
        $this->assertSame($path, WorktreeManager::new($this->repo)->reopen('kept'));
    }

    public function testATreeTheRegistryDoesNotNameIsNotReplacedByAnEmptyOne(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('lost');
        file_put_contents($path . '/notes.txt', 'n');
        file_put_contents($manager->basePath() . '/.registry.json', '');

        [$worktree, $why] = WorktreeIsolation::enter(WorktreeManager::new($this->repo), 'coder', 'fresh', 'lost');

        $this->assertNull($worktree);
        $this->assertStringContainsString($path, $why);
        $this->assertStringEqualsFile($path . '/notes.txt', 'n');
    }

    /** @return iterable<string, array{string}> */
    public static function registriesThatNameNothing(): iterable
    {
        yield 'empty' => [''];
        yield 'cut off' => ['{"kept": {"branch": "worktree-ke'];
        yield 'not a list' => ['null'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('registriesThatNameNothing')]
    public function testADamagedListOfWorktreesIsNeverWrittenOver(string $content): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('kept');
        $scratch = $manager->scratchPath('kept');
        file_put_contents($scratch . '/notes.md', 'n');
        self::assertTrue(touch($scratch . '/notes.md', time() - 60 * 86400) && touch($scratch, time() - 60 * 86400));
        $registry = $manager->basePath() . '/.registry.json';
        file_put_contents($registry, $content);

        [$worktree, $why] = WorktreeIsolation::enter(WorktreeManager::new($this->repo), 'coder', 'fresh', null);

        $this->assertNull($worktree);
        $this->assertStringContainsString($registry . ' is empty or damaged', $why);
        $this->assertDirectoryDoesNotExist($manager->basePath() . '/fresh', 'no tree is made that could not be listed');
        try {
            $manager->markEnded('kept', WorktreeRunEnd::Finished);
            $this->fail('a list without the entries was saved');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString($registry, $failure->getMessage());
        }
        $this->assertStringEqualsFile($registry, $content);

        WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30);
        $this->assertDirectoryExists($path);
        $this->assertFileExists($scratch . '/notes.md', 'its tree is still there');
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

    public function testATreeALiveProcessRunsInStaysAlsoForTheOneThatMadeIt(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('shared');
        // Another session in the same tree: this test's parent process.
        $other = ['pid' => posix_getppid(), 'start' => \SugarCraft\Code\Support\Daemonize::startTime(posix_getppid())];
        $this->backdate('shared', ['runs' => [$other]]);
        $manager->markRunning('shared');

        $this->assertSame(0, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));
        $this->assertFalse($manager->releaseIfUnused('shared'), 'its creator ends first');
        $this->assertDirectoryExists($path);

        // The other one's number now belongs to a later process.
        $this->backdate('shared', ['runs' => [['pid' => $other['pid'], 'start' => 1]]]);
        if (\SugarCraft\Code\Support\ProcessTree::available()) {
            $this->assertSame(1, WorktreeManager::new($this->repo)->cleanupStaleWorktrees(30));
        }
    }

    public function testAKeptTreeIsMeasuredAndTheLaunchNamesTheDirectoryOnceTheyAreLarge(): void
    {
        $manager = WorktreeManager::new($this->repo);
        $path = $manager->createWorktree('kept');
        file_put_contents($path . '/data.bin', random_bytes(64 * 1024));
        $manager->markEnded('kept', WorktreeRunEnd::Finished);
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

    /** @return list<string> */
    private function inspected(WorktreeManager $manager, string $id): array
    {
        return (new \ReflectionMethod($manager, 'inspect'))->invoke($manager, $id)->reasonsToKeep();
    }

    /**
     * Run $act with $script happening as part of the first git call that
     * names $during: before git deletes, after it did anything else.
     *
     * @template T
     *
     * @param \Closure(): T $act
     *
     * @return T
     */
    private function duringGit(string $during, string $script, \Closure $act): mixed
    {
        $git = \SugarCraft\Code\Support\ProcessContainment::locateOnPath('git');
        $bin = $this->root . '/bin';
        mkdir($bin);
        $once = sprintf('case "$*" in *%s*) if mkdir %s 2>/dev/null; then %s; fi;; esac', escapeshellarg($during), escapeshellarg($bin . '/once'), $script);
        $call = escapeshellarg($git) . ' "$@"';
        file_put_contents($bin . '/git', "#!/bin/sh\n" . ($during === 'worktree remove' ? "$once\nexec $call\n" : "$call\ncode=\$?\n$once\nexit \$code\n"));
        chmod($bin . '/git', 0o755);
        $before = getenv('PATH');
        putenv('PATH=' . $bin . ':' . $before);
        try {
            $result = $act();
        } finally {
            putenv($before === false ? 'PATH' : 'PATH=' . $before);
        }
        self::assertDirectoryExists($bin . '/once', 'the git call never came');

        return $result;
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
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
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
        $old = (new \DateTimeImmutable('-60 days'))->format(\DateTimeImmutable::ATOM);
        $registry[$id] = [...$registry[$id], 'createdAt' => $old, 'endedAt' => $old, ...$fields];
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
        $this->assertStringContainsString($scratch . ': verdict.md.', $note);
        $this->assertStringContainsString('deleted after ' . (new \DateTimeImmutable('+7 days'))->format('Y-m-d') . ' (unless', $note);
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
        $this->assertContains($outside . '/.set-aside', \SugarCraft\Code\Cli\LaunchContext::harnessReadRoots($this->repo, null));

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

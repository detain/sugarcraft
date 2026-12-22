<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workspace;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Support\ForkedWork;
use SugarCraft\Code\Tests\Support\AwaitsForkedWorkTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Code\Tests\Support\SavedRestoreTrait;
use SugarCraft\Code\Workspace\CheckpointDiff;
use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * Item 3.A-1: per-turn workspace snapshots inside a git work tree — the
 * stash-shaped commit, the untracked half and its limits, the pinning ref,
 * the refusals, and the restore/diff primitives 3.A-2 builds `/rewind
 * --files` on.
 *
 * @see WorkspaceCheckpointer
 */
final class WorkspaceCheckpointerTest extends TestCase
{
    use AwaitsForkedWorkTrait;
    use SavedRestoreTrait;
    use HomeSandboxTrait;

    private string $tmp;

    private string $repo;

    protected function setUp(): void
    {
        if (!GitRunner::available()) {
            self::markTestSkipped('git is not installed');
        }
        $this->tmp = (string) realpath(sys_get_temp_dir()) . '/sc_wscp_' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0o700, true);
        $this->useHomeSandbox($this->tmp . '/home');
        WorkspaceCheckpointer::forgetDisabled();

        $this->repo = $this->tmp . '/repo';
        mkdir($this->repo, 0o700, true);
        $this->gitIn($this->repo, 'init', '-q');
        // Git for Windows sets core.autocrlf=true system-wide; a restore would
        // then hand back CRLF for the LF bytes this fixture recorded.
        $this->gitIn($this->repo, 'config', 'core.autocrlf', 'false');
        file_put_contents($this->repo . '/tracked.txt', "original\n");
        file_put_contents($this->repo . '/doomed.txt', "keep me\n");
        $this->gitIn($this->repo, 'add', '.');
        $this->gitIn($this->repo, 'commit', '-q', '-m', 'base');
    }

    protected function tearDown(): void
    {
        GitRunner::observeSpawnsForTesting(null);
        WorkspaceCheckpointer::forgetDisabled();
        $this->restoreHomeSandbox();
        self::rmrf($this->tmp);
    }

    public function testTheChildsSnapshotIsTheOneThisProcessWouldTakeAndRunsNoGitHere(): void
    {
        $this->requireFork();
        file_put_contents($this->repo . '/tracked.txt', "edited\n");
        file_put_contents($this->repo . '/staged.txt', "staged\n");
        $this->gitIn($this->repo, 'add', 'staged.txt');
        file_put_contents($this->repo . '/fresh.txt', "untracked\n");
        unlink($this->repo . '/doomed.txt');
        $here = WorkspaceCheckpointer::new($this->repo)->capture('sess-here', 0);
        self::assertSame('captured', $here['status'], (string) ($here['reason'] ?? ''));

        $spawns = 0;
        GitRunner::observeSpawnsForTesting(static function () use (&$spawns): void {
            ++$spawns;
        });
        $there = self::outcome(WorkspaceCheckpointer::new($this->repo)->captureAsync('sess-there', 0));

        self::assertSame(0, $spawns, 'the process that waits starts no git');
        $shape = static fn (array $w): array => array_diff_key($w, ['sha' => 1, 'ref' => 1]);
        self::assertSame($shape($here), $shape($there));
        foreach (['', '^1', '^2', '^3'] as $part) {
            self::assertSame(
                $this->gitIn($this->repo, 'rev-parse', $here['sha'] . $part . '^{tree}'),
                $this->gitIn($this->repo, 'rev-parse', $there['sha'] . $part . '^{tree}'),
                'the same content at ' . ($part === '' ? 'the work tree' : 'parent ' . $part),
            );
        }
        self::assertSame($there['sha'], $this->gitIn($this->repo, 'rev-parse', $there['ref']));
    }

    public function testSnapshotsOfOneDirectoryTakeTurns(): void
    {
        $this->requireFork();
        file_put_contents($this->repo . '/tracked.txt', "edited\n");

        $outcomes = [];
        foreach (['sess-a', 'sess-b', 'sess-c'] as $session) {
            WorkspaceCheckpointer::new($this->repo)->captureAsync($session, 0)->then(static function (array $workspace) use (&$outcomes): void {
                $outcomes[] = $workspace['status'] . ' ' . ($workspace['reason'] ?? $workspace['ref']);
            });
            self::assertLessThanOrEqual(1, ForkedWork::pending(), 'git does not wait for the index lock, so the second would fail on it');
        }
        self::awaitForkedWork();

        self::assertSame([
            'captured refs/candy-code/checkpoints/sess-a/0',
            'captured refs/candy-code/checkpoints/sess-b/0',
            'captured refs/candy-code/checkpoints/sess-c/0',
        ], $outcomes);
    }

    public function testAChildOutOfTimeSwitchesTheDirectoryOffForTheProcessThatAsked(): void
    {
        $this->requireFork();

        $late = self::outcome(WorkspaceCheckpointer::new($this->repo)->withCaptureBudget(0.001)->captureAsync('sess', 0));
        self::assertSame('failed', $late['status']);
        self::assertArrayNotHasKey('timedOut', $late, 'the stored shape');

        $next = self::outcome(WorkspaceCheckpointer::new($this->repo)->captureAsync('sess', 1));
        self::assertSame('refused', $next['status']);
        self::assertStringStartsWith('checkpoints are off for this directory', $next['reason']);
    }

    public function testACancelledSnapshotLeavesTheRepositoryUsable(): void
    {
        $this->requireFork();
        file_put_contents($this->repo . '/tracked.txt', "edited\n");
        $turn = CancellationSource::new();
        $promise = WorkspaceCheckpointer::new($this->repo)->captureAsync('sess', 0, $turn);
        $turn->cancel();

        $cancelled = self::outcome($promise);

        self::assertSame('failed', $cancelled['status']);
        self::assertSame('the turn was cancelled before the snapshot was complete', $cancelled['reason']);
        self::assertSame(0, ForkedWork::pending());
        self::assertFileDoesNotExist($this->repo . '/.git/index.lock');
        self::assertSame('captured', self::outcome(WorkspaceCheckpointer::new($this->repo)->captureAsync('sess', 1))['status'], 'a cancel does not switch the directory off');
    }

    public function testADirtyTreeIsRecordedAsAStashShapedCommitPinnedUnderAPrivateRef(): void
    {
        file_put_contents($this->repo . '/tracked.txt', "edited\n");
        file_put_contents($this->repo . '/staged.txt', "staged\n");
        $this->gitIn($this->repo, 'add', 'staged.txt');
        file_put_contents($this->repo . '/fresh.txt', "untracked\n");
        $statusBefore = $this->gitIn($this->repo, 'status', '--porcelain');

        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 3);

        self::assertSame('captured', $workspace['status'], (string) ($workspace['reason'] ?? ''));
        self::assertSame('repo', $workspace['kind']);
        self::assertSame('stash', $workspace['layout']);
        self::assertSame('refs/candy-code/checkpoints/sess-a/3', $workspace['ref']);
        self::assertSame(HostFs::slashed($this->repo), HostFs::slashed($workspace['workTree']));
        self::assertSame(1, $workspace['untracked']);
        self::assertSame($this->gitIn($this->repo, 'rev-parse', 'HEAD'), $workspace['base']);
        self::assertSame($workspace['sha'], $this->gitIn($this->repo, 'rev-parse', $workspace['ref']), 'the ref pins the snapshot');

        // Three parents, the way `git stash -u` lays them out: HEAD, the
        // index, the untracked files.
        $parents = explode(' ', $this->gitIn($this->repo, 'show', '-s', '--format=%P', $workspace['sha']));
        self::assertCount(3, $parents);
        self::assertSame($workspace['base'], $parents[0]);
        self::assertSame("edited\n", $this->gitIn($this->repo, 'show', $workspace['sha'] . ':tracked.txt') . "\n");
        self::assertSame('staged', $this->gitIn($this->repo, 'show', $parents[1] . ':staged.txt'), 'the index commit holds what was staged');
        self::assertSame('untracked', $this->gitIn($this->repo, 'show', $parents[2] . ':fresh.txt'));

        // Nothing the user can see moved.
        self::assertSame($statusBefore, $this->gitIn($this->repo, 'status', '--porcelain'));
        self::assertSame('', $this->gitIn($this->repo, 'stash', 'list'));
    }

    public function testTheSnapshotIsOneGitStashApplyUnderstands(): void
    {
        file_put_contents($this->repo . '/tracked.txt', "edited\n");
        file_put_contents($this->repo . '/fresh.txt', "untracked\n");
        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);

        $this->gitIn($this->repo, 'reset', '-q', '--hard');
        unlink($this->repo . '/fresh.txt');
        $this->gitIn($this->repo, 'stash', 'apply', '-q', $workspace['sha']);

        self::assertSame("edited\n", file_get_contents($this->repo . '/tracked.txt'));
        self::assertSame("untracked\n", file_get_contents($this->repo . '/fresh.txt'));
    }

    public function testACleanTreeRecordsHeadItself(): void
    {
        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);

        self::assertSame('captured', $workspace['status']);
        self::assertSame('head', $workspace['layout']);
        self::assertSame($workspace['base'], $workspace['sha']);
    }

    public function testAFileWrittenAgainWithTheSameContentIsNoFailure(): void
    {
        // Long before the index was written, so git asks the file's times.
        self::assertTrue(touch($this->repo . '/tracked.txt', 1_000_000_000));

        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);

        self::assertSame('captured', $workspace['status'], (string) ($workspace['reason'] ?? ''));
        self::assertSame('head', $workspace['layout']);
    }

    public function testAnEditOfTheSameSizeInTheSecondTheIndexWasWrittenIsSeen(): void
    {
        // An edit within the second leaves the change time alone too, which a
        // test cannot set.
        $this->gitIn($this->repo, 'config', 'core.trustctime', 'false');
        $second = 1_000_000_000;
        self::assertTrue(touch($this->repo . '/tracked.txt', $second));
        $this->gitIn($this->repo, 'update-index', '--refresh');
        $checkpointer = WorkspaceCheckpointer::new($this->repo);
        $workspace = $checkpointer->capture('sess-a', 0);
        file_put_contents($this->repo . '/tracked.txt', "ORIGINAL\n");
        self::assertTrue(touch($this->repo . '/tracked.txt', $second));
        self::assertTrue(touch($this->repo . '/.git/index', $second));

        self::assertSame([['M', 'tracked.txt']], $checkpointer->changes($workspace));
    }

    public function testAskingManySnapshotsForAFileTakesNoMoreGitCallsThanAskingTwo(): void
    {
        $checkpointer = WorkspaceCheckpointer::new($this->repo);
        file_put_contents($this->repo . '/local.cfg', "old\n");
        $first = $checkpointer->capture('sess-a', 0);
        $others = [];
        for ($i = 1; $i <= 12; $i++) {
            file_put_contents($this->repo . '/local.cfg', "{$i}\n");
            file_put_contents($this->repo . '/tracked.txt', "turn {$i}\n");
            $others[] = $checkpointer->capture('sess-a', $i);
        }
        file_put_contents($this->repo . '/.git/info/exclude', "local.cfg\n");
        $saved = $checkpointer->capture('sess-a', 13);

        // An edit that none of them holds, so that every one is asked.
        file_put_contents($this->repo . '/local.cfg', "by hand\n");
        $restore = static fn (array $asked): array => $checkpointer->restore($first, $saved, $asked);
        self::assertSame('changed', $restore($others)['status']);
        $two = $this->gitCallsOf(static fn (): array => $restore(\array_slice($others, 0, 2)));
        self::assertSame($two, $this->gitCallsOf(static fn (): array => $restore($others)));
        self::assertSame("by hand\n", file_get_contents($this->repo . '/local.cfg'));

        file_put_contents($this->repo . '/local.cfg', "7\n");
        if (\DIRECTORY_SEPARATOR === '/') {
            chmod($this->repo . '/local.cfg', 0o755);
            self::assertSame('changed', $restore($others)['status'], 'the mode is part of what a snapshot must hold');
            chmod($this->repo . '/local.cfg', 0o644);
        }
        self::assertSame('changed', $restore([...\array_slice($others, 0, 6), ...\array_slice($others, 7)])['status']);

        self::assertSame('restored', $restore($others)['status'], 'one in the middle holds it');
        self::assertSame("old\n", file_get_contents($this->repo . '/local.cfg'));
        file_put_contents($this->repo . '/local.cfg', "12\n");
        self::assertSame('restored', $restore($others)['status'], 'the last one asked holds it');
    }

    /** @param \Closure(): mixed $work */
    private function gitCallsOf(\Closure $work): int
    {
        $log = $this->tmp . '/git-calls';
        $before = getenv('GIT_TRACE');
        putenv('GIT_TRACE=' . $log);
        try {
            $work();
        } finally {
            putenv($before === false ? 'GIT_TRACE' : 'GIT_TRACE=' . $before);
        }
        $calls = substr_count((string) file_get_contents($log), 'trace: built-in: git ');
        self::assertGreaterThan(0, $calls);
        unlink($log);

        return $calls;
    }

    public function testAnUnbornBranchIsRecordedAsOneParentlessSnapshot(): void
    {
        $fresh = $this->tmp . '/fresh';
        mkdir($fresh);
        $this->gitIn($fresh, 'init', '-q');
        file_put_contents($fresh . '/a.txt', "a\n");

        $workspace = WorkspaceCheckpointer::new($fresh)->capture('sess-a', 0);

        self::assertSame('captured', $workspace['status'], (string) ($workspace['reason'] ?? ''));
        self::assertSame('snapshot', $workspace['layout']);
        self::assertNull($workspace['base']);
        self::assertSame('a', $this->gitIn($fresh, 'show', $workspace['sha'] . ':a.txt'));
    }

    public function testLargeExcludedAndNestedUntrackedFilesAreLeftOutAndCounted(): void
    {
        file_put_contents($this->repo . '/big.txt', str_repeat('x', WorkspaceCheckpointer::MAX_UNTRACKED_FILE_BYTES + 1));
        file_put_contents($this->repo . '/photo.png', 'png');
        file_put_contents($this->repo . '/.env.local', 'SECRET=1');
        mkdir($this->repo . '/node_modules/pkg', 0o700, true);
        file_put_contents($this->repo . '/node_modules/pkg/index.js', 'x');
        mkdir($this->repo . '/nested');
        $this->gitIn($this->repo . '/nested', 'init', '-q');
        file_put_contents($this->repo . '/nested/inner.txt', 'inner');
        file_put_contents($this->repo . '/ok.txt', 'ok');

        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);

        self::assertSame('captured', $workspace['status']);
        self::assertSame(1, $workspace['untracked'], 'only ok.txt');
        // The pattern list never reaches git's listing; the size and nested
        // repository limits are the ones counted as skipped.
        self::assertSame(2, $workspace['skipped']);
        $untracked = explode(' ', $this->gitIn($this->repo, 'show', '-s', '--format=%P', $workspace['sha']))[2];
        self::assertSame('ok.txt', $this->gitIn($this->repo, 'ls-tree', '-r', '--name-only', $untracked));
    }

    public function testRestorePutsTheFilesBackAndLeavesWhatItNeverRecordedAlone(): void
    {
        file_put_contents($this->repo . '/tracked.txt', "turn-start\n");
        file_put_contents($this->repo . '/notes.txt', "mine\n");
        $checkpointer = WorkspaceCheckpointer::new($this->repo);
        $workspace = $checkpointer->capture('sess-a', 0);
        self::assertSame([], $checkpointer->changes($workspace), 'nothing to restore right after the capture');

        // What a turn does: edit, delete, create — plus a big file no
        // snapshot would hold.
        file_put_contents($this->repo . '/tracked.txt', "agent edit\n");
        unlink($this->repo . '/doomed.txt');
        unlink($this->repo . '/notes.txt');
        mkdir($this->repo . '/gen/deep', 0o700, true);
        file_put_contents($this->repo . '/gen/deep/new.txt', "created\n");
        file_put_contents($this->repo . '/huge.bin.txt', str_repeat('y', WorkspaceCheckpointer::MAX_UNTRACKED_FILE_BYTES + 1));

        $changes = $checkpointer->changes($workspace);
        self::assertIsArray($changes);
        self::assertEqualsCanonicalizing(
            [['D', 'doomed.txt'], ['A', 'gen/deep/new.txt'], ['D', 'notes.txt'], ['M', 'tracked.txt']],
            $changes,
        );

        $result = self::restore($checkpointer, $workspace);

        self::assertSame('restored', $result['status'], $result['reason']);
        self::assertSame(3, $result['written']);
        self::assertSame(1, $result['deleted']);
        self::assertSame("turn-start\n", file_get_contents($this->repo . '/tracked.txt'));
        self::assertSame("keep me\n", file_get_contents($this->repo . '/doomed.txt'));
        self::assertSame("mine\n", file_get_contents($this->repo . '/notes.txt'));
        self::assertFileDoesNotExist($this->repo . '/gen/deep/new.txt');
        self::assertDirectoryDoesNotExist($this->repo . '/gen', 'directories the deletion emptied go too');
        self::assertFileExists($this->repo . '/huge.bin.txt', 'a file no snapshot could hold is never deleted');
        self::assertSame([], $checkpointer->changes($workspace));
        self::assertSame(
            ' M tracked.txt',
            explode("\n", $this->gitIn($this->repo, 'status', '--porcelain', '--untracked-files=no'))[0],
            'the index is the checkpoint\'s again',
        );

        self::assertSame('unchanged', self::restore($checkpointer, $workspace)['status']);
    }

    public function testRestoreBringsTheStagedStateBack(): void
    {
        file_put_contents($this->repo . '/staged.txt', "staged\n");
        $this->gitIn($this->repo, 'add', 'staged.txt');
        $checkpointer = WorkspaceCheckpointer::new($this->repo);
        $workspace = $checkpointer->capture('sess-a', 0);

        $this->gitIn($this->repo, 'rm', '-q', '--cached', 'staged.txt');
        file_put_contents($this->repo . '/staged.txt', "changed\n");

        self::assertSame('restored', self::restore($checkpointer, $workspace)['status']);
        self::assertSame("staged\n", file_get_contents($this->repo . '/staged.txt'));
        self::assertSame('A  staged.txt', $this->gitIn($this->repo, 'status', '--porcelain', 'staged.txt'));
    }

    public function testASnapshotOfAnotherDirectoryIsNeitherRestoredNorCompared(): void
    {
        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);
        file_put_contents($this->repo . '/tracked.txt', "owner edit\n");
        file_put_contents($this->repo . '/owner.txt', "owner file\n");

        $beta = $this->tmp . '/beta';
        $plain = $this->tmp . '/plain';
        mkdir($beta);
        mkdir($plain);
        $this->gitIn($beta, 'init', '-q');
        mkdir($this->repo . '/own');
        $this->gitIn($this->repo . '/own', 'init', '-q');
        foreach ([$beta, $plain, $this->repo . '/own'] as $root) {
            $other = WorkspaceCheckpointer::new($root)->withShadowBase($this->tmp . '/shadow');
            self::assertStringContainsString('not of this project', (string) $other->refusalOf($workspace), $root);
            self::assertSame('refused', self::restore($other, $workspace)['status'], $root);
            self::assertIsString($other->changes($workspace), $root);
            self::assertIsString($other->trees($workspace), $root);
        }
        self::assertSame("owner edit\n", file_get_contents($this->repo . '/tracked.txt'));
        self::assertFileExists($this->repo . '/owner.txt');

        // And the other way round: a shadow of a directory that is not this one.
        $shadow = WorkspaceCheckpointer::new($plain)->withShadowBase($this->tmp . '/shadow')->capture('sess-a', 1);
        self::assertSame('shadow', $shadow['kind']);
        self::assertStringContainsString('not of this project', (string) WorkspaceCheckpointer::new($beta)->refusalOf($shadow));
        $this->gitIn($plain, 'init', '-q');
        self::assertNull(WorkspaceCheckpointer::new($plain)->refusalOf($shadow), 'the directory is the same one after it became a repository');
    }

    public function testAnotherSpellingOfTheDirectoryIsTheSameProject(): void
    {
        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);
        symlink($this->repo, $this->tmp . '/link');
        file_put_contents($this->repo . '/tracked.txt', "edited\n");

        $linked = WorkspaceCheckpointer::new($this->tmp . '/link');
        self::assertNull($linked->refusalOf($workspace));
        self::assertNull($linked->refusalOf(['workTree' => $this->tmp . '/link/../link'] + $workspace));
        self::assertSame('restored', self::restore($linked, $workspace)['status']);
        self::assertSame("original\n", file_get_contents($this->repo . '/tracked.txt'));
    }

    public function testAnOldSnapshotThatDoesNotSayWhatItIsOfIsRefused(): void
    {
        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);
        file_put_contents($this->repo . '/tracked.txt', "edited\n");
        foreach (['workTree', 'kind'] as $key) {
            $old = array_diff_key($workspace, [$key => true]);
            $result = self::restore(WorkspaceCheckpointer::new($this->repo), $old);
            self::assertSame('refused', $result['status'], $key);
            self::assertStringContainsString('does not say which directory', $result['reason']);
        }
        self::assertSame("edited\n", file_get_contents($this->repo . '/tracked.txt'));
    }

    public function testBelowTheTopOfARepositoryOnlyTheRootsOwnFilesAreTouched(): void
    {
        // A name a pathspec would read as a pattern, beside one it would match.
        $sub = $this->repo . '/su[b]';
        mkdir($sub);
        mkdir($this->repo . '/sub');
        file_put_contents($sub . '/a.txt', "a\n");
        file_put_contents($this->repo . '/sub/a.txt', "beside\n");
        $this->gitIn($this->repo, 'add', '.');
        $this->gitIn($this->repo, 'commit', '-q', '-m', 'sub');

        $checkpointer = WorkspaceCheckpointer::new($sub);
        $workspace = $checkpointer->capture('sess-a', 0);
        self::assertSame('captured', $workspace['status']);

        // Somebody else's work beside the root: nothing for this project to undo.
        file_put_contents($this->repo . '/tracked.txt', "elsewhere\n");
        file_put_contents($this->repo . '/sub/a.txt', "elsewhere\n");
        file_put_contents($this->repo . '/fresh.txt', "elsewhere\n");
        $this->gitIn($this->repo, 'add', 'tracked.txt', 'fresh.txt');
        self::assertSame([], $checkpointer->changes($workspace));
        self::assertSame('unchanged', self::restore($checkpointer, $workspace)['status']);

        unlink($sub . '/a.txt');
        file_put_contents($sub . '/new.txt', "new\n");
        $this->gitIn($this->repo, 'add', '-A', ':(literal)su[b]');
        self::assertEqualsCanonicalizing([['D', 'su[b]/a.txt'], ['A', 'su[b]/new.txt']], $checkpointer->changes($workspace));
        $diff = CheckpointDiff::of($checkpointer, $workspace);
        self::assertInstanceOf(CheckpointDiff::class, $diff);
        self::assertStringNotContainsString('elsewhere', $diff->patch);
        $later = $checkpointer->capture('sess-a', 1);
        $turn = CheckpointDiff::between($checkpointer, $workspace, $later);
        self::assertInstanceOf(CheckpointDiff::class, $turn);
        self::assertSame($diff->patch, $turn->patch);

        $result = self::restore($checkpointer, $workspace);
        self::assertSame(['restored', 1, 1], [$result['status'], $result['written'], $result['deleted']], $result['reason']);
        self::assertSame("a\n", file_get_contents($sub . '/a.txt'));
        self::assertFileDoesNotExist($sub . '/new.txt');
        foreach (['tracked.txt', 'sub/a.txt', 'fresh.txt'] as $beside) {
            self::assertSame("elsewhere\n", file_get_contents($this->repo . '/' . $beside));
        }
        self::assertSame("A  fresh.txt\n M sub/a.txt\nM  tracked.txt", rtrim($this->gitIn($this->repo, 'status', '--porcelain')), 'what was staged beside it still is');
    }

    public function testEmptyingANestedRootKeepsItsDirectory(): void
    {
        $sub = $this->repo . '/sub';
        mkdir($sub);
        $checkpointer = WorkspaceCheckpointer::new($sub);
        $workspace = $checkpointer->capture('sess-a', 0);
        mkdir($sub . '/deep');
        file_put_contents($sub . '/deep/new.txt', "new\n");

        self::assertSame(1, self::restore($checkpointer, $workspace)['deleted']);
        self::assertDirectoryDoesNotExist($sub . '/deep');
        self::assertDirectoryExists($sub);
    }

    public function testRestoreIsRefusedOnceHeadHasMoved(): void
    {
        file_put_contents($this->repo . '/tracked.txt', "edited\n");
        $checkpointer = WorkspaceCheckpointer::new($this->repo);
        $workspace = $checkpointer->capture('sess-a', 0);
        $this->gitIn($this->repo, 'commit', '-q', '-am', 'moved on');

        $result = self::restore($checkpointer, $workspace);

        self::assertSame('refused', $result['status']);
        self::assertStringContainsString('HEAD has moved', $result['reason']);
        self::assertIsString($checkpointer->changes($workspace));
    }

    public function testANonCaptureOutcomeIsRefusedWithItsReason(): void
    {
        $result = self::restore(WorkspaceCheckpointer::new($this->repo), ['status' => 'refused', 'reason' => 'git is not installed']);

        self::assertSame('refused', $result['status']);
        self::assertStringContainsString('git is not installed', $result['reason']);
    }

    public function testTheHomeDirectoryAndItsPersonalFoldersAreRefused(): void
    {
        $home = $this->tmp . '/home';
        mkdir($home . '/Downloads', 0o700, true);
        mkdir($home . '/work', 0o700, true);

        self::assertStringContainsString('home directory', (string) WorkspaceCheckpointer::refusalFor($home));
        self::assertStringContainsString('contains the home directory', (string) WorkspaceCheckpointer::refusalFor($this->tmp));
        self::assertStringContainsString('~/Downloads', (string) WorkspaceCheckpointer::refusalFor($home . '/Downloads'));
        self::assertNull(WorkspaceCheckpointer::refusalFor($home . '/work'));
        self::assertNull(WorkspaceCheckpointer::refusalFor($this->repo));

        $workspace = WorkspaceCheckpointer::new($home)->capture('sess-a', 0);
        self::assertSame('refused', $workspace['status']);
    }

    public function testADotfilesRepositoryAtHomeIsRefusedFromASubdirectory(): void
    {
        $home = $this->tmp . '/home';
        $this->gitIn($home, 'init', '-q');
        mkdir($home . '/proj', 0o700, true);

        $workspace = WorkspaceCheckpointer::new($home . '/proj')->capture('sess-a', 0);

        self::assertSame('refused', $workspace['status']);
        self::assertStringContainsString('home directory', $workspace['reason']);
    }

    public function testAnInheritedGitDirDoesNotRedirectTheSnapshot(): void
    {
        $other = $this->tmp . '/other';
        mkdir($other);
        $this->gitIn($other, 'init', '-q');
        putenv('GIT_DIR=' . $other . '/.git');
        try {
            file_put_contents($this->repo . '/tracked.txt', "edited\n");
            $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);
        } finally {
            putenv('GIT_DIR');
        }

        self::assertSame('captured', $workspace['status']);
        self::assertSame(HostFs::slashed($this->repo . '/.git'), HostFs::slashed($workspace['gitDir']));
        self::assertSame('', $this->gitIn($other, 'for-each-ref'));
    }

    public function testAnExhaustedBudgetFailsAndSwitchesTheDirectoryOff(): void
    {
        $first = WorkspaceCheckpointer::new($this->repo)->withCaptureBudget(0.000001)->capture('sess-a', 0);
        self::assertSame('failed', $first['status']);
        self::assertArrayNotHasKey('timedOut', $first);

        $second = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 1);
        self::assertSame('refused', $second['status']);
        self::assertStringContainsString('checkpoints are off for this directory', $second['reason']);
    }

    public function testRefNamesStayValidForAnySessionId(): void
    {
        self::assertSame('refs/candy-code/checkpoints/abc-123_x/7', WorkspaceCheckpointer::refFor('abc-123_x', 7));
        $odd = WorkspaceCheckpointer::refFor('a b/../c.lock', 2);
        self::assertMatchesRegularExpression('#^refs/candy-code/checkpoints/x[0-9a-f]{40}/2$#', $odd);
        $this->gitIn($this->repo, 'check-ref-format', $odd);
    }

    public function testDropAndCopyRefsFollowTheirSnapshots(): void
    {
        file_put_contents($this->repo . '/tracked.txt', "edited\n");
        $workspace = WorkspaceCheckpointer::new($this->repo)->capture('sess-a', 0);
        $copy = WorkspaceCheckpointer::refFor('sess-b', 0);

        WorkspaceCheckpointer::copyRefs([[$workspace, $copy]]);
        self::assertSame($workspace['sha'], $this->gitIn($this->repo, 'rev-parse', $copy));

        WorkspaceCheckpointer::dropRefs([$workspace, ['status' => 'refused', 'reason' => 'x']]);
        self::assertSame($copy, $this->gitIn($this->repo, 'for-each-ref', '--format=%(refname)', 'refs/candy-code/'));
    }

    private function gitIn(string $dir, string ...$args): string
    {
        // argv-form: on Windows escapeshellarg() blanks `%`, which turned
        // `--format=%P` into an invalid format.
        $argv = ['git', '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgSign=false', '-C', $dir, ...$args];
        $proc = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($proc, implode(' ', $argv));
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($proc);
        // Line by line, right-trimmed, as exec() hands them back.
        $out = implode("\n", array_map('rtrim', explode("\n", rtrim(str_replace("\r\n", "\n", $out), "\n"))));
        self::assertSame(0, $code, implode(' ', $argv) . "\n" . $out);

        return $out;
    }

    private function requireFork(): void
    {
        if (!ForkedWork::available()) {
            self::markTestSkipped('this PHP cannot fork');
        }
    }

    /**
     * @param PromiseInterface<array<string, mixed>> $promise
     * @return array<string, mixed>
     */
    private static function outcome(PromiseInterface $promise): array
    {
        $outcome = null;
        $promise->then(static function (array $workspace) use (&$outcome): void {
            $outcome = $workspace;
        });
        self::awaitForkedWork();
        self::assertIsArray($outcome);

        return $outcome;
    }

    private static function rmrf(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::rmrf($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}

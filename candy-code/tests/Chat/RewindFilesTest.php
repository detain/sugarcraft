<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Support\CheckpointedRepoTrait;
use SugarCraft\Code\Workspace\UnrecordedFiles;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * Item 3.A-2: `/rewind [n] --chat|--files|--both` — the scope words, the
 * file restore offered only when it would change something, the refusal
 * once HEAD has moved, and the home-directory refusal.
 *
 * @see Chat::handleRewindCommand()
 */
final class RewindFilesTest extends TestCase
{
    use CheckpointedRepoTrait;

    protected function setUp(): void
    {
        $this->setUpCheckpointedRepo();
    }

    protected function tearDown(): void
    {
        $this->tearDownCheckpointedRepo();
    }

    public function testAConversationRewindLeavesTheFilesAndOffersThemOnlyWhenTheyDiffer(): void
    {
        $chat = $this->oneTurn("edited by the turn\n");

        $rewound = $this->send('/rewind', $chat);

        self::assertSame([], self::conversation($rewound));
        self::assertSame('first', $rewound->inputBuf);
        self::assertSame("edited by the turn\n", $this->file('file.txt'), '--chat is the default and touches no file');
        self::assertStringContainsString('1 file differs from that checkpoint — `/rewind --files` puts it back too', self::reply($rewound));

        // The offered command: right after the rewind, --files counts from
        // the checkpoint the conversation is at.
        $restored = $this->send('/rewind --files', $rewound);
        self::assertSame("base\n", $this->file('file.txt'));
        self::assertSame([], self::conversation($restored), 'the conversation is left as it is');
        self::assertStringStartsWith('Restored the files to checkpoint 0: 1 rewritten, 0 deleted.', self::reply($restored));
    }

    public function testNoOfferWhenTheFilesAlreadyMatch(): void
    {
        $chat = $this->oneTurn("base\n");

        $reply = self::reply($this->send('/rewind', $chat));

        self::assertStringStartsWith('Rewound', $reply);
        self::assertStringNotContainsString('--files', $reply);
    }

    public function testBothRestoresTheConversationAndTheFilesInEitherWordOrder(): void
    {
        $chat = $this->oneTurn("edited\n");

        $rewound = $this->send('/rewind --both 1', $chat);

        self::assertSame([], self::conversation($rewound));
        self::assertSame("base\n", $this->file('file.txt'));
        self::assertStringContainsString('Restored the files: 1 rewritten, 0 deleted.', self::reply($rewound));
    }

    public function testFilesAloneTouchesNoCheckpointRow(): void
    {
        $chat = $this->oneTurn("edited\n");

        $restored = $this->send('/rewind --files', $chat);

        self::assertSame("base\n", $this->file('file.txt'));
        self::assertSame(['first', 'one'], self::conversation($restored));
        self::assertCount(1, $this->store->listCheckpoints('undo-session'));
        self::assertSame([], $this->store->redoStack('undo-session'));
        self::assertStringEndsWith('/redo puts them back as they were, until you send another prompt.', self::reply($restored));

        self::assertSame(
            'The files already match checkpoint 0; nothing was restored.',
            self::reply($this->send('/rewind --files', $restored)),
        );
    }

    public function testRedoBringsBackWhatAFilesRewindOverwroteAndDeleted(): void
    {
        $chat = $this->oneTurn("edited\n");
        file_put_contents($this->repo . '/file.txt', "my own edit\n");
        file_put_contents($this->repo . '/mine.txt', "my own file\n");

        $restored = $this->send('/rewind --files', $chat);
        self::assertSame("base\n", $this->file('file.txt'));
        self::assertNull($this->file('mine.txt'));

        $back = $this->send('/redo', $restored);
        self::assertSame("my own edit\n", $this->file('file.txt'));
        self::assertSame("my own file\n", $this->file('mine.txt'));
        self::assertStringStartsWith('Put the files back as they were before the last restore: 2 rewritten, 0 deleted.', self::reply($back));
        self::assertSame(['first', 'one'], self::conversation($back), 'the conversation never moved');
        self::assertNull($this->store->keptFiles('undo-session'));
        self::assertStringStartsWith('Nothing to redo', self::reply($this->send('/redo', $back)));
        self::assertCount(1, explode("\n", trim($this->gitAt('for-each-ref', '--format=%(refname)', 'refs/candy-code'))), 'and nothing stays pinned for it');
    }

    public function testRedoNeverOverwritesWorkDoneAfterAFilesRewind(): void
    {
        $restored = $this->send('/rewind --files', $this->oneTurn("edited\n"));
        file_put_contents($this->repo . '/file.txt', "work since\n");

        $kept = $this->send('/redo', $restored);

        self::assertSame("work since\n", $this->file('file.txt'));
        self::assertStringStartsWith('Nothing was put back: the files have changed', self::reply($kept));
        file_put_contents($this->repo . '/file.txt', "base\n");
        $this->send('/redo', $kept);
        self::assertSame("edited\n", $this->file('file.txt'), 'still there once nothing is in its way');
    }

    public function testAConversationRewindAndThenAFilesOneAreRedoneInTurn(): void
    {
        $rewound = $this->send('/rewind', $this->oneTurn("edited\n"));
        $restored = $this->send('/rewind --files', $rewound);

        $files = $this->send('/redo', $restored);
        self::assertSame("edited\n", $this->file('file.txt'));
        self::assertSame([], self::conversation($files));
        self::assertStringEndsWith('/redo again to go further.', self::reply($files));

        $all = $this->send('/redo', $files);
        self::assertSame(['first', 'one'], self::conversation($all));
        self::assertSame("edited\n", $this->file('file.txt'));
    }

    public function testAFurtherRewindKeepsTheEditsMadeSinceTheFirst(): void
    {
        $this->turnCheckpoint([], 'first');
        file_put_contents($this->repo . '/file.txt', "one\n");
        $transcript = [['role' => 'user', 'content' => 'first'], ['role' => 'assistant', 'content' => 'one']];
        $this->turnCheckpoint($transcript, 'second');
        file_put_contents($this->repo . '/file.txt', "two\n");
        $chat = $this->chatAt('', [Message::user('first'), Message::assistant('one'), Message::user('second'), Message::assistant('two')]);

        $once = $this->send('/rewind --both', $chat);
        file_put_contents($this->repo . '/file.txt', "by hand\n");
        $twice = $this->send('/rewind --both', $once);
        self::assertSame("base\n", $this->file('file.txt'));

        $this->send('/redo', $twice);
        self::assertSame("by hand\n", $this->file('file.txt'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fileRestores(): iterable
    {
        yield 'files' => ['/rewind --files'];
        yield 'both' => ['/rewind --both'];
        yield 'undo' => ['/undo'];
    }

    /**
     * @dataProvider fileRestores
     */
    public function testFilesThatCannotBeSavedFirstAreNotOverwritten(string $command): void
    {
        $chat = $this->oneTurn("edited\n");
        // Whatever stops the snapshot: here its ref, which a directory is in the way of.
        $ref = $this->repo . '/.git/' . WorkspaceCheckpointer::refFor('undo-session', 1);
        mkdir($ref . '/blocker', 0o700, true);
        touch($ref . '/blocker/file');

        $this->assertRefusedUnsaved($command, $chat);
        self::assertSame("edited\n", $this->file('file.txt'));
    }

    /**
     * @dataProvider fileRestores
     */
    public function testAMergeConflictOrALostSnapshotRefusesTheWholeFileRestore(string $command): void
    {
        file_put_contents($this->repo . '/file.txt', "stashed\n");
        $this->gitAt('stash', 'push', '-q');
        file_put_contents($this->repo . '/file.txt', "committed\n");
        file_put_contents($this->repo . '/other.txt', "base\n");
        $this->gitAt('add', '.');
        $this->gitAt('commit', '-q', '-m', 'other');
        $chat = $this->oneTurn("committed\n");
        exec('git -C ' . escapeshellarg($this->repo) . ' stash pop 2>&1', $output);
        $conflict = (string) $this->file('file.txt');
        self::assertStringContainsString('<<<<<<<', $conflict, implode("\n", $output));
        file_put_contents($this->repo . '/other.txt', "work since\n");

        $this->assertRefusedUnsaved($command, $chat);
        self::assertSame($conflict, $this->file('file.txt'));
        self::assertSame("work since\n", $this->file('other.txt'));

        // A capture that ran out of time turns snapshots off for the directory.
        $this->gitAt('add', 'file.txt');
        WorkspaceCheckpointer::new($this->repo)->withCaptureBudget(0.001)->capture('undo-session', 9);
        $this->assertRefusedUnsaved($command, $chat);
        self::assertSame("work since\n", $this->file('other.txt'));
    }

    /**
     * @dataProvider fileRestores
     */
    public function testADirectoryReplacedByALinkIsPutBackOnlyWhenTheLinkIsSaved(string $command): void
    {
        mkdir($this->repo . '/lib');
        file_put_contents($this->repo . '/lib/a.txt', "a\n");
        $this->gitAt('add', '.');
        $this->gitAt('commit', '-q', '-m', 'lib');
        $chat = $this->oneTurn("edited\n");
        rename($this->repo . '/lib', $this->tmp . '/elsewhere');
        symlink($this->tmp . '/elsewhere', $this->repo . '/lib');
        file_put_contents($this->tmp . '/elsewhere/a.txt', "theirs\n");

        $answered = $this->send($command, $chat);

        // Which of the two depends on git's own `stash create`; never in between.
        if (is_link($this->repo . '/lib')) {
            self::assertStringContainsString('could not be saved first', self::reply($answered));
            self::assertSame("edited\n", $this->file('file.txt'));
        } else {
            self::assertSame("a\n", $this->file('lib/a.txt'));
            $this->send('/redo', $answered);
            self::assertTrue(is_link($this->repo . '/lib'));
        }
        self::assertSame("theirs\n", file_get_contents($this->tmp . '/elsewhere/a.txt'), 'nothing is written through the link');
    }

    /**
     * @dataProvider fileRestores
     */
    public function testAFileTheSnapshotsLeaveOutByNowIsSavedAndComesBack(string $command): void
    {
        file_put_contents($this->repo . '/local.cfg', "old\n");
        file_put_contents($this->repo . '/data.csv', "a,b,c\n");
        file_put_contents($this->repo . '/cache', "a file\n");
        $chat = $this->oneTurn("edited\n");
        file_put_contents($this->repo . '/.gitignore', "local.cfg\nsecret\n*.db\n");
        file_put_contents($this->repo . '/local.cfg', "my settings\n");
        file_put_contents($this->repo . '/secret', "mine\n");
        $grown = str_repeat("1,2,3\n", 500_000);
        file_put_contents($this->repo . '/data.csv', $grown);
        unlink($this->repo . '/cache');
        mkdir($this->repo . '/cache/deep', 0o700, true);
        file_put_contents($this->repo . '/cache/deep/users.db', "rows\n");

        $snapshot = $this->store->checkpointWorkspaces('undo-session')[0];
        self::assertIsArray($snapshot);
        $announced = $this->store->workspaceCheckpointer($this->repo)->changes($snapshot);
        self::assertIsArray($announced);
        self::assertSame(['A' => 2, 'D' => 1, 'M' => 3], self::statuses($announced), 'the dialog counts what the restore does');
        self::assertStringContainsString("\nM local.cfg\n", self::reply($this->send('/diff --print', $chat)), 'changed, not deleted');

        $restored = $this->send($command, $chat);
        self::assertSame("old\n", $this->file('local.cfg'));
        self::assertSame("a,b,c\n", $this->file('data.csv'));
        self::assertSame("a file\n", $this->file('cache'));
        self::assertStringContainsString('4 rewritten, 2 deleted', self::reply($restored), 'the file in the directory\'s place counts');

        $back = $this->send('/redo', $restored);
        self::assertSame("my settings\n", $this->file('local.cfg'));
        self::assertSame($grown, $this->file('data.csv'));
        self::assertSame("rows\n", $this->file('cache/deep/users.db'));
        self::assertSame("edited\n", $this->file('file.txt'));
        self::assertSame("mine\n", $this->file('secret'), 'no snapshot holds it, so no redo deletes it');
        self::assertStringContainsString('5 rewritten, 1 deleted', self::reply($back));
    }

    /**
     * @dataProvider fileRestores
     */
    public function testWhatCannotBeSavedInTheWayIsNamedAndNothingMoves(string $command): void
    {
        file_put_contents($this->repo . '/image', "small\n");
        file_put_contents($this->repo . '/tool', "a file\n");
        $chat = $this->oneTurn("edited\n");
        $grown = fopen($this->repo . '/image', 'r+b');
        self::assertIsResource($grown);
        ftruncate($grown, UnrecordedFiles::MAX_BYTES + 1);
        fclose($grown);

        $refused = $this->send($command, $chat);
        self::assertStringContainsString('in the way and cannot be saved first: image (more than the 1,000 files or 50 MB that are saved for one restore)', self::reply($refused));
        self::assertSame("edited\n", $this->file('file.txt'));
        self::assertSame(UnrecordedFiles::MAX_BYTES + 1, filesize($this->repo . '/image'));

        // And a clone where the checkpoint has a file.
        file_put_contents($this->repo . '/image', "small\n");
        unlink($this->repo . '/tool');
        mkdir($this->repo . '/tool');
        exec('git -C ' . escapeshellarg($this->repo . '/tool') . ' init -q 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        file_put_contents($this->repo . '/tool/work.txt', "work\n");

        $refused = $this->send($command, $chat);
        self::assertStringContainsString('in the way and cannot be saved first: tool.', self::reply($refused), 'no limit was the reason');
        self::assertSame(['first', 'one'], self::conversation($refused));
        self::assertSame("edited\n", $this->file('file.txt'));
        self::assertSame("work\n", $this->file('tool/work.txt'));
        self::assertNull($this->store->keptFiles('undo-session'));
        self::assertSame([], $this->store->redoStack('undo-session'));
    }

    public function testMoreFilesThanAreSavedForOneRestoreIsSaidToBeTheReason(): void
    {
        file_put_contents($this->repo . '/cache', "a file\n");
        file_put_contents($this->repo . '/.git/info/exclude', "*.tmp\n");
        $chat = $this->oneTurn("edited\n");
        unlink($this->repo . '/cache');
        mkdir($this->repo . '/cache');
        for ($i = 0; $i <= UnrecordedFiles::MAX_FILES; $i++) {
            touch($this->repo . '/cache/' . $i . '.tmp');
        }

        $refused = $this->send('/rewind --files', $chat);
        self::assertStringContainsString('cannot be saved first: cache (more than the 1,000 files', self::reply($refused));
        self::assertSame("edited\n", $this->file('file.txt'));

        unlink($this->repo . '/cache/0.tmp');
        $this->send('/rewind --files', $chat);
        self::assertSame("a file\n", $this->file('cache'), 'exactly that many are');
    }

    /**
     * @dataProvider fileRestores
     */
    public function testAFileGitIsToldNotToWatchIsNeverOverwritten(string $command): void
    {
        $chat = $this->oneTurn("committed since\n");
        $this->gitAt('add', 'file.txt');
        $this->gitAt('update-index', '--assume-unchanged', 'file.txt');
        file_put_contents($this->repo . '/file.txt', "unseen edit\n");

        $refused = $this->send($command, $chat);

        self::assertStringContainsString('cannot be saved first: file.txt', self::reply($refused));
        self::assertSame("unseen edit\n", $this->file('file.txt'));
        self::assertSame(['first', 'one'], self::conversation($refused));
    }

    /**
     * @dataProvider fileRestores
     */
    public function testFilesGitIsToldNotToWatchStaySoAndRedoStillWorks(string $command): void
    {
        foreach (['skipped.php', 'assumed.php', 'both.php'] as $name) {
            file_put_contents($this->repo . '/' . $name, "shared\n");
        }
        $this->gitAt('add', '.');
        $this->gitAt('commit', '-q', '-m', 'settings');
        $this->gitAt('update-index', '--skip-worktree', 'skipped.php', 'both.php');
        $this->gitAt('update-index', '--assume-unchanged', 'assumed.php', 'both.php');
        foreach (['skipped.php', 'assumed.php', 'both.php'] as $name) {
            file_put_contents($this->repo . '/' . $name, "my password\n");
        }
        $flags = $this->gitAt('ls-files', '-v');
        self::assertSame("h assumed.php\ns both.php\nH file.txt\nS skipped.php", $flags);

        $restored = $this->send($command, $this->oneTurn("edited\n"));
        self::assertSame("base\n", $this->file('file.txt'), self::reply($restored));
        self::assertSame($flags, $this->gitAt('ls-files', '-v'));
        self::assertSame('', $this->gitAt('status', '--porcelain'), 'nothing a commit would pick up');

        $this->send('/redo', $restored);
        self::assertSame("edited\n", $this->file('file.txt'));
        self::assertSame($flags, $this->gitAt('ls-files', '-v'));
        self::assertSame("my password\n", $this->file('both.php'));
    }

    public function testRedoLeavesWhatIsInItsWay(): void
    {
        file_put_contents($this->repo . '/notes', "old\n");
        $this->turnCheckpoint([], 'first');
        unlink($this->repo . '/notes');
        mkdir($this->repo . '/notes');
        file_put_contents($this->repo . '/notes/one.txt', "one\n");
        $restored = $this->send('/rewind --files', $this->chatAt('', [Message::user('first')]));
        self::assertSame("old\n", $this->file('notes'));

        file_put_contents($this->repo . '/notes', "newer\n");
        self::assertStringStartsWith('Nothing was put back', self::reply($this->send('/redo', $restored)));
        self::assertSame("newer\n", $this->file('notes'));

        file_put_contents($this->repo . '/notes', "old\n");
        file_put_contents($this->repo . '/unrelated.txt', "since\n");
        $this->send('/redo', $restored);
        self::assertSame("one\n", $this->file('notes/one.txt'));
        self::assertSame("since\n", $this->file('unrelated.txt'), 'a file neither snapshot holds stays');
    }

    public function testRedoGoesBackThroughAnUndoBeforeTheFilesRewindThatCameFirst(): void
    {
        $chat = $this->twoTurnsOnTwoFiles();

        $files = $this->send('/rewind 2 --files', $chat);
        self::assertSame([null, null], [$this->file('b.txt'), $this->file('c.txt')]);
        file_put_contents($this->repo . '/c.txt', "my own\n");
        $undone = $this->send('/undo', $files);
        self::assertSame(['b1' . "\n", null], [$this->file('b.txt'), $this->file('c.txt')]);

        $redone = $this->send('/redo', $undone);
        self::assertSame([null, "my own\n"], [$this->file('b.txt'), $this->file('c.txt')]);
        self::assertSame(['first', 'one', 'second', 'two'], self::conversation($redone));
        self::assertStringEndsWith('/redo again to go further.', self::reply($redone));

        self::assertStringStartsWith('Nothing was put back', self::reply($this->send('/redo', $redone)));
        self::assertSame([null, "my own\n"], [$this->file('b.txt'), $this->file('c.txt')], 'an edit is never overwritten');
    }

    public function testRedoAfterAFilesRewindAndAnUndoEndsWhereItAllBegan(): void
    {
        $this->turnCheckpoint([], 'first');
        file_put_contents($this->repo . '/b.txt', "b1\n");
        $this->turnCheckpoint([['role' => 'user', 'content' => 'first'], ['role' => 'assistant', 'content' => 'one']], 'second');
        $chat = $this->chatAt('', [Message::user('first'), Message::assistant('one'), Message::user('second'), Message::assistant('two')]);
        $chat = $this->send('/undo', $this->send('/rewind 2 --files', $chat));
        self::assertSame("b1\n", $this->file('b.txt'), 'what the files rewind saved, but not because it was put back');

        $chat = $this->send('/redo', $chat);
        self::assertSame(['first', 'one', 'second', 'two'], self::conversation($chat));
        self::assertNull($this->file('b.txt'), 'as the files rewind left it');
        $chat = $this->send('/redo', $chat);

        self::assertStringStartsWith('Put the files back', self::reply($chat));
        self::assertSame("b1\n", $this->file('b.txt'));
        self::assertStringStartsWith('Nothing to redo', self::reply($this->send('/redo', $chat)));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function newlyIgnored(): iterable
    {
        yield 'ignored, conversation only' => ['/rewind --chat', '.gitignore', false];
        yield 'ignored, undo' => ['/undo', '.gitignore', false];
        yield 'excluded, conversation only' => ['/rewind --chat', '.git/info/exclude', false];
        yield 'excluded, undo' => ['/undo', '.git/info/exclude', false];
        yield 'committed, conversation only' => ['/rewind --chat', '.gitignore', true];
    }

    /**
     * @dataProvider newlyIgnored
     */
    public function testRedoKeepsAFileThatBecameIgnoredSinceTheCheckpoint(string $command, string $rules, bool $committed): void
    {
        file_put_contents($this->repo . '/local.cfg', "mine\n");
        $chat = $this->oneTurn("base\n");
        file_put_contents($this->repo . '/' . $rules, "local.cfg\n");
        if ($committed) {
            $this->gitAt('add', '.gitignore');
            $this->gitAt('commit', '-q', '-m', 'ignore it');
        }

        $rewound = $this->send($command, $chat);
        self::assertSame([], self::conversation($rewound), self::reply($rewound));
        self::assertSame("mine\n", $this->file('local.cfg'));

        $redone = $this->send('/redo', $rewound);
        self::assertSame("mine\n", $this->file('local.cfg'));
        self::assertSame("local.cfg\n", $this->file($rules));
        self::assertSame(['first', 'one'], self::conversation($redone));
        self::assertDoesNotMatchRegularExpression('/[1-9]\d* deleted/', self::reply($redone));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function overlookedByTheMiddleCheckpoint(): iterable
    {
        yield 'its ignore file' => ['.gitignore', 'local.cfg'];
        yield 'an ignore file further down' => ['conf/.gitignore', 'conf/local.cfg'];
        yield 'the exclude list' => ['.git/info/exclude', 'local.cfg'];
        yield 'a name git could read as a pattern' => ['.gitignore', ':(x)*.cfg'];
        yield 'the patterns no snapshot takes' => ['', 'debug.log'];
    }

    /**
     * @dataProvider overlookedByTheMiddleCheckpoint
     */
    public function testAFileACheckpointIgnoresIsNotCreatedSinceIt(string $rules, string $file): void
    {
        mkdir($this->repo . '/conf');
        file_put_contents($this->repo . '/' . $file, "old\n");
        if ($rules === '') {
            // Tracked, so the first checkpoint holds it all the same.
            $this->gitAt('add', '-f', $file);
        }
        $this->turnCheckpoint([], 'first');
        if ($rules === '') {
            $this->gitAt('rm', '-q', '--cached', $file);
        } else {
            file_put_contents($this->repo . '/' . $rules, basename($file) . "\n");
        }
        file_put_contents($this->repo . '/' . $file, "new\n");
        file_put_contents($this->repo . '/file.txt', "one\n");
        $this->turnCheckpoint([['role' => 'user', 'content' => 'first'], ['role' => 'assistant', 'content' => 'one']], 'second');
        file_put_contents($this->repo . '/file.txt', "two\n");
        file_put_contents($this->repo . '/made.txt', "by the turn\n");
        $chat = $this->chatAt('', [Message::user('first'), Message::assistant('one'), Message::user('second'), Message::assistant('two')]);

        $first = $this->send('/rewind 2 --both', $chat);
        self::assertSame("old\n", $this->file($file));
        self::assertNull($this->file('made.txt'));

        $second = $this->send('/redo', $first);
        self::assertSame("one\n", $this->file('file.txt'));
        self::assertSame("old\n", $this->file($file), 'the checkpoint never looked at it, so it cannot say it was not there');

        $tip = $this->send('/redo', $second);
        self::assertSame("two\n", $this->file('file.txt'));
        self::assertSame("by the turn\n", $this->file('made.txt'));
        self::assertSame("new\n", $this->file($file), 'the first checkpoint still holds what this wrote over');
        self::assertSame(['first', 'one', 'second', 'two'], self::conversation($tip));
    }

    public function testRedoStepsOverAFileAnEarlierCheckpointOverlookedAndTheTipHolds(): void
    {
        file_put_contents($this->repo . '/debug.log', "one\n");
        $this->turnCheckpoint([], 'first');
        $this->gitAt('add', '-f', 'debug.log');
        $this->turnCheckpoint([['role' => 'user', 'content' => 'first'], ['role' => 'assistant', 'content' => 'one']], 'second');
        file_put_contents($this->repo . '/debug.log', "two\n");
        $chat = $this->chatAt('', [Message::user('first'), Message::assistant('one'), Message::user('second'), Message::assistant('two')]);

        $chat = $this->send('/rewind 2 --both', $chat);
        self::assertSame("two\n", $this->file('debug.log'), 'it was there then, unrecorded');
        $chat = $this->send('/redo', $chat);
        self::assertSame("one\n", $this->file('debug.log'), self::reply($chat));
        $this->send('/redo', $chat);
        self::assertSame("two\n", $this->file('debug.log'));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function deletionsOfTrackedFiles(): iterable
    {
        foreach (['/undo', '/rewind 1 --files'] as $command) {
            yield 'an image, ' . $command => [$command, 'logo.png', 'rm', ''];
            yield 'staged, ' . $command => [$command, 'logo.png', 'git rm', ''];
            yield 'renamed, ' . $command => [$command, 'logo.png', 'git mv', ''];
            yield 'build output, ' . $command => [$command, 'dist/app.js', 'rm', ''];
            yield 'ignored by the project, ' . $command => [$command, 'local.cfg', 'rm', "*.cfg\n"];
        }
    }

    /**
     * @dataProvider deletionsOfTrackedFiles
     */
    public function testRedoDeletesAgainATrackedFileThatAPatternMatches(string $command, string $file, string $how, string $ignore): void
    {
        $this->commitTracked($file, $ignore);
        $chat = $this->oneTurn("edited\n");
        $this->deleteTracked($file, $how);

        $restored = $this->send($command, $chat);
        self::assertSame("tracked\n", $this->file($file), self::reply($restored));

        $redone = $this->send('/redo', $restored);
        self::assertNull($this->file($file), self::reply($redone));
        self::assertSame("edited\n", $this->file('file.txt'));
        self::assertSame($how === 'git mv' ? "tracked\n" : null, $this->file('brand.png'));
    }

    /**
     * @testWith ["rm"]
     *           ["git rm"]
     */
    public function testRedoToACheckpointDeletesATrackedFileThatWasGoneThen(string $how): void
    {
        $this->commitTracked('logo.png', '');
        $this->turnCheckpoint([], 'first');
        $this->deleteTracked('logo.png', $how);
        file_put_contents($this->repo . '/file.txt', "one\n");
        $this->turnCheckpoint([['role' => 'user', 'content' => 'first'], ['role' => 'assistant', 'content' => 'one']], 'second');
        file_put_contents($this->repo . '/file.txt', "two\n");
        $chat = $this->chatAt('', [Message::user('first'), Message::assistant('one'), Message::user('second'), Message::assistant('two')]);

        $first = $this->send('/rewind 2 --both', $chat);
        self::assertSame("tracked\n", $this->file('logo.png'));
        $second = $this->send('/redo', $first);
        self::assertSame("one\n", $this->file('file.txt'));
        self::assertNull($this->file('logo.png'), self::reply($second));
        $this->send('/redo', $second);
        self::assertSame("two\n", $this->file('file.txt'));
        self::assertNull($this->file('logo.png'));
    }

    public function testAnEditOfAFileTheMiddleCheckpointIgnoresIsNotOverwrittenByRedo(): void
    {
        file_put_contents($this->repo . '/local.cfg', "old\n");
        $this->turnCheckpoint([], 'first');
        file_put_contents($this->repo . '/.gitignore', "local.cfg\n");
        file_put_contents($this->repo . '/local.cfg', "new\n");
        $this->turnCheckpoint([['role' => 'user', 'content' => 'first'], ['role' => 'assistant', 'content' => 'one']], 'second');
        $chat = $this->chatAt('', [Message::user('first'), Message::assistant('one'), Message::user('second'), Message::assistant('two')]);
        $second = $this->send('/redo', $this->send('/rewind 2 --both', $chat));
        file_put_contents($this->repo . '/local.cfg', "by hand\n");

        $tip = $this->send('/redo', $second);

        self::assertSame("by hand\n", $this->file('local.cfg'));
        self::assertStringContainsString('The files were left as they are', self::reply($tip));
    }

    public function testAnIgnoredFileWhereACheckpointNeedsADirectoryIsSavedAndComesBack(): void
    {
        mkdir($this->repo . '/cache');
        file_put_contents($this->repo . '/cache/kept.txt', "kept\n");
        file_put_contents($this->repo . '/.gitignore', "/cache\n");
        $this->gitAt('add', '-f', 'cache/kept.txt', '.gitignore');
        $chat = $this->oneTurn("edited\n");
        unlink($this->repo . '/cache/kept.txt');
        rmdir($this->repo . '/cache');
        file_put_contents($this->repo . '/cache', "a file by now\n");

        $restored = $this->send('/rewind --files', $chat);
        self::assertSame("kept\n", $this->file('cache/kept.txt'), self::reply($restored));

        $this->send('/redo', $restored);
        self::assertSame("a file by now\n", $this->file('cache'));
    }

    public function testAMovedSubmoduleIsNeitherCountedNorInTheWayOfRedo(): void
    {
        $sub = $this->repo . '/sub';
        mkdir($sub);
        $commit = static function (string $content) use ($sub): void {
            file_put_contents($sub . '/s.txt', $content);
            exec('cd ' . escapeshellarg($sub) . ' && git init -q 2>&1 && git add . 2>&1 && git -c user.name=t -c user.email=t@example.invalid -c commit.gpgSign=false commit -q -m s 2>&1', $output, $exit);
            self::assertSame(0, $exit, implode("\n", $output));
        };
        $commit("one\n");
        $this->gitAt('add', 'sub');
        $this->gitAt('commit', '-q', '-m', 'sub');
        $chat = $this->oneTurn("edited\n");
        $commit("two\n");

        $restored = $this->send('/rewind --files', $chat);
        self::assertStringStartsWith('Restored the files to checkpoint 0: 1 rewritten, 0 deleted.', self::reply($restored));
        self::assertSame("two\n", $this->file('sub/s.txt'));

        self::assertStringStartsWith('Put the files back', self::reply($this->send('/redo', $restored)));
        self::assertSame("edited\n", $this->file('file.txt'));
    }

    public function testARedoThatHadToLeaveTheFilesKeepsWhatTheyWere(): void
    {
        $undone = $this->send('/undo', $this->oneTurn("edited\n"));
        file_put_contents($this->repo . '/file.txt', "work since\n");

        $redone = $this->send('/redo', $undone);
        self::assertSame(['first', 'one'], self::conversation($redone));
        self::assertStringContainsString('The files were left as they are', self::reply($redone));
        self::assertSame("work since\n", $this->file('file.txt'));

        file_put_contents($this->repo . '/file.txt', "base\n");
        $this->send('/redo', $redone);
        self::assertSame("edited\n", $this->file('file.txt'));
    }

    public function testAVersionThatDoesNotKnowKeptFilesSeesNoRedoStackInThem(): void
    {
        $this->send('/rewind --files', $this->oneTurn("edited\n"));
        self::assertNotNull($this->store->keptFiles('undo-session'));

        $marks = (new \PDO('sqlite:' . $this->tmp . '/db/session.db'))->query('SELECT undone FROM checkpoints ORDER BY "index"');
        self::assertNotFalse($marks);
        self::assertSame([0, -1], array_map(intval(...), $marks->fetchAll(\PDO::FETCH_COLUMN)), 'above zero is that version\'s redo stack, zero its live rows');
    }

    public function testTheNextPromptForgetsTheFilesARestoreOverwrote(): void
    {
        $this->send('/rewind --files', $this->oneTurn("edited\n"));
        self::assertNotNull($this->store->keptFiles('undo-session'));

        $this->turnCheckpoint([], 'next');

        self::assertNull($this->store->keptFiles('undo-session'));
    }

    public function testInASessionANewerVersionSavedNoFileMovesEither(): void
    {
        $rewound = $this->send('/rewind --both', $this->oneTurn("edited\n"));
        self::assertSame("base\n", $this->file('file.txt'));
        self::assertCount(2, $this->store->redoStack('undo-session'));
        $changed = $this->store->pdo()->exec("UPDATE checkpoints SET state_data = replace(replace(state_data, '\"__cpv\":2,', '\"__cpv\":9,'), '\"__cpv\":1,', '\"__cpv\":9,')");
        self::assertGreaterThan(0, $changed);
        $this->store = new EnhancedSessionStore($this->tmp . '/db/session.db');

        self::assertStringContainsString(Lang::t('session.saved_by_newer'), self::reply($this->send('/redo', $rewound)));
        self::assertSame("base\n", $this->file('file.txt'));

        file_put_contents($this->repo . '/file.txt', "mine\n");
        self::assertStringContainsString(Lang::t('session.saved_by_newer'), self::reply($this->send('/rewind --files', $rewound)));
        self::assertSame("mine\n", $this->file('file.txt'));
        self::assertNull($this->store->keptFiles('undo-session'));
    }

    public function testASnapshotOfAnotherProjectMovesNoFile(): void
    {
        $other = $this->tmp . '/other';
        mkdir($other);
        file_put_contents($other . '/theirs.txt', "before\n");
        exec('git -C ' . escapeshellarg($other) . ' init -q 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        $index = $this->store->saveCheckpoint('undo-session', ['messages' => [], 'messagesPrecedePrompt' => true, 'inputBuf' => 'first']);
        self::assertSame('captured', $this->store->captureWorkspace('undo-session', $index, $other)['status']);
        file_put_contents($other . '/theirs.txt', "after\n");
        file_put_contents($other . '/new.txt', "new\n");
        $chat = $this->chatAt('', [Message::user('first'), Message::assistant('one')]);

        foreach (['/rewind --files', '/rewind --both', '/undo', '/diff --print'] as $command) {
            $reply = self::reply($this->send($command, $chat));
            self::assertStringContainsString('not of this project', $reply, $command);
        }
        self::assertSame("after\n", file_get_contents($other . '/theirs.txt'));
        self::assertFileExists($other . '/new.txt');
        self::assertSame([], self::conversation($this->send('/rewind', $chat)), 'the conversation still rewinds');
    }

    public function testAMovedHeadRefusesAFileRewindAndChangesNothing(): void
    {
        $chat = $this->oneTurn("committed by the turn\n");
        $this->gitAt('commit', '-q', '-am', 'the turn committed');

        foreach (['/rewind --both', '/undo'] as $command) {
            $refused = $this->send($command, $chat);

            self::assertStringStartsWith('Nothing was rewound: the files cannot be restored to checkpoint 0 — HEAD has moved', self::reply($refused), $command);
            self::assertSame(['first', 'one'], self::conversation($refused), $command);
            self::assertSame("committed by the turn\n", $this->file('file.txt'), $command);
            self::assertSame([], $this->store->redoStack('undo-session'), $command . ' set nothing aside');
        }

        self::assertStringStartsWith('Nothing was restored: HEAD has moved', self::reply($this->send('/rewind --files', $chat)));

        // The conversation alone still rewinds, and offers nothing it could not do.
        $rewound = $this->send('/rewind --chat', $chat);
        self::assertSame([], self::conversation($rewound));
        self::assertStringNotContainsString('--files', self::reply($rewound));
    }

    public function testAProjectInTheHomeDirectoryHasNoFilesToRestore(): void
    {
        $home = (string) getenv('HOME');
        file_put_contents($home . '/notes.txt', "mine\n");
        $index = $this->store->saveCheckpoint('undo-session', ['messages' => [], 'messagesPrecedePrompt' => true, 'inputBuf' => 'first']);
        $workspace = $this->store->captureWorkspace('undo-session', $index, $home);
        self::assertSame('refused', $workspace['status']);

        $reply = self::reply($this->send('/rewind --files', [Message::user('first')]));

        self::assertSame('Nothing was restored: checkpoint 0 has no file snapshot — no snapshot was taken for that checkpoint (checkpoints are not taken in the home directory).', $reply);
        self::assertSame("mine\n", file_get_contents($home . '/notes.txt'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badArguments(): iterable
    {
        yield 'two scopes' => ['/rewind --files --chat'];
        yield 'two counts' => ['/rewind 2 3'];
        yield 'unknown flag' => ['/rewind --all'];
        yield 'zero' => ['/rewind 0 --files'];
        yield 'word' => ['/rewind last'];
    }

    /**
     * @dataProvider badArguments
     */
    public function testAnythingElseIsUsageAndRewindsNothing(string $command): void
    {
        $chat = $this->oneTurn("edited\n");

        $answered = $this->send($command, $chat);

        self::assertStringStartsWith('Usage: /rewind [n] [--chat|--files|--both]', self::reply($answered));
        self::assertSame(['first', 'one'], self::conversation($answered));
        self::assertSame("edited\n", $this->file('file.txt'));
    }

    private function assertRefusedUnsaved(string $command, Chat $chat): void
    {
        $refused = $this->send($command, $chat);

        self::assertStringContainsString('the files as they are now could not be saved first', self::reply($refused), $command);
        self::assertSame(['first', 'one'], self::conversation($refused), $command);
        self::assertNull($this->store->keptFiles('undo-session'), $command);
        self::assertSame([], $this->store->redoStack('undo-session'), $command);
    }

    /**
     * @param list<array{0: string, 1: string}> $changes
     * @return array<string, int>
     */
    private static function statuses(array $changes): array
    {
        $counts = array_count_values(array_column($changes, 0));
        ksort($counts);

        return $counts;
    }

    private function commitTracked(string $file, string $ignore): void
    {
        if (str_contains($file, '/')) {
            mkdir($this->repo . '/' . \dirname($file));
        }
        file_put_contents($this->repo . '/' . $file, "tracked\n");
        file_put_contents($this->repo . '/.gitignore', $ignore);
        $this->gitAt('add', '-f', $file, '.gitignore');
        $this->gitAt('commit', '-q', '-m', 'tracked');
    }

    private function deleteTracked(string $file, string $how): void
    {
        match ($how) {
            'rm' => unlink($this->repo . '/' . $file),
            'git rm' => $this->gitAt('rm', '-q', $file),
            default => $this->gitAt('mv', $file, 'brand.png'),
        };
    }

    private function twoTurnsOnTwoFiles(): Chat
    {
        $this->turnCheckpoint([], 'first');
        file_put_contents($this->repo . '/b.txt', "b1\n");
        $this->turnCheckpoint([['role' => 'user', 'content' => 'first'], ['role' => 'assistant', 'content' => 'one']], 'second');
        file_put_contents($this->repo . '/b.txt', "b2\n");
        file_put_contents($this->repo . '/c.txt', "c1\n");

        return $this->chatAt('', [Message::user('first'), Message::assistant('one'), Message::user('second'), Message::assistant('two')]);
    }

    /** One turn that left file.txt as $after. */
    private function oneTurn(string $after): Chat
    {
        $this->turnCheckpoint([], 'first');
        file_put_contents($this->repo . '/file.txt', $after);

        return $this->chatAt('', [Message::user('first'), Message::assistant('one')]);
    }
}

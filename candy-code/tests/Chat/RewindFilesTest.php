<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tests\Support\CheckpointedRepoTrait;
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

    public function testFilesThatCannotBeSavedFirstAreNotOverwritten(): void
    {
        $chat = $this->oneTurn("edited\n");
        // Whatever stops the snapshot: here its ref, which a directory is in the way of.
        $ref = $this->repo . '/.git/' . WorkspaceCheckpointer::refFor('undo-session', 1);
        mkdir($ref . '/blocker', 0o700, true);
        touch($ref . '/blocker/file');

        $refused = $this->send('/rewind --files', $chat);

        self::assertStringStartsWith('Nothing was restored: the files as they are now could not be saved first', self::reply($refused));
        self::assertSame("edited\n", $this->file('file.txt'));
        self::assertNull($this->store->keptFiles('undo-session'));
    }

    public function testTheNextPromptForgetsTheFilesARestoreOverwrote(): void
    {
        $this->send('/rewind --files', $this->oneTurn("edited\n"));
        self::assertNotNull($this->store->keptFiles('undo-session'));

        $this->turnCheckpoint([], 'next');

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

    /** One turn that left file.txt as $after. */
    private function oneTurn(string $after): Chat
    {
        $this->turnCheckpoint([], 'first');
        file_put_contents($this->repo . '/file.txt', $after);

        return $this->chatAt('', [Message::user('first'), Message::assistant('one')]);
    }
}

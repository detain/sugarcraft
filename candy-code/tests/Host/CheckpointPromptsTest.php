<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\CheckpointPrompts;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;

/** Which prompt each `/rewind` checkpoint belongs to, whatever else the transcript holds. */
final class CheckpointPromptsTest extends TestCase
{
    private string $database;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->database = \sys_get_temp_dir() . '/crush-checkpoint-prompts-' . \bin2hex(\random_bytes(6)) . '.db';
        $this->store = new EnhancedSessionStore($this->database);
        $this->store->createSession('s1', 'test', 'model');
    }

    protected function tearDown(): void
    {
        unset($this->store);
        foreach (\glob($this->database . '*') ?: [] as $file) {
            \unlink($file);
        }
    }

    public function testThePromptIsTheLastRowTheUserWrote(): void
    {
        $prompt = Message::user('fix it');
        $rows = [Message::notice('a hook note'), Message::user('/status')->withUiOnly(), $prompt, Message::notice('a reminder')];

        self::assertSame($prompt, CheckpointPrompts::promptOf(...$rows));
        self::assertNull(CheckpointPrompts::promptOf(Message::notice('only a note')));
        self::assertNull(CheckpointPrompts::promptOf());
    }

    public function testTheSamePromptSentTwiceKeepsItsTwoCheckpointsApart(): void
    {
        $history = [];
        foreach (['again', 'again', 'other'] as $text) {
            $history = $this->sent($history, $text);
        }

        $found = CheckpointPrompts::of($this->store, 's1', $history);

        self::assertSame(['other', 'again', 'again'], \array_column($found, 'prompt'));
        self::assertSame([1, 2, 3], \array_column($found, 'steps'));
        self::assertSame([$this->id($history[4]), $this->id($history[2]), $this->id($history[0])], \array_column($found, 'messageId'));
        self::assertTrue(CheckpointPrompts::isNewest($this->store, 's1', $this->id($history[4])));
        self::assertFalse(CheckpointPrompts::isNewest($this->store, 's1', $this->id($history[2])));
    }

    public function testAPromptThatWasCompactedAwayLeavesTheOthersWhereTheyWere(): void
    {
        $history = [];
        foreach (['one', 'two', 'three'] as $text) {
            $history = $this->sent($history, $text);
        }
        // The first two turns folded into a summary, a shell result added.
        $history = [Message::assistant('what happened so far'), $history[4], $history[5], Message::user("$ ls\nREADME.md")];

        $found = CheckpointPrompts::of($this->store, 's1', $history);

        self::assertSame(['three'], \array_column($found, 'prompt'));
        self::assertSame([1], \array_column($found, 'steps'));
    }

    public function testNamingThePromptsReadsNoCheckpointsConversation(): void
    {
        $history = $this->reloaded($this->sent($this->sent([], 'one'), 'two'));
        $before = CheckpointPrompts::of($this->store, 's1', $history);
        self::assertCount(2, $before);
        // Nothing left to read but the names: a state that was looked at now matches nothing.
        $this->sql('UPDATE checkpoints SET state_data = \'{}\'');

        self::assertSame($before, CheckpointPrompts::of(new EnhancedSessionStore($this->database), 's1', $history));
    }

    public function testACheckpointFromBeforeTheColumnIsReadOncePerProcess(): void
    {
        $history = $this->reloaded($this->sent($this->sent([], 'one'), 'two'));
        // One that names its prompt in its state only, one from before that.
        $this->sql('ALTER TABLE checkpoints DROP COLUMN prompt_id');
        $this->sql('UPDATE checkpoints SET state_data = \'{"messages":[],"inputBuf":"one"}\' WHERE "index" = 0');

        $store = new EnhancedSessionStore($this->database);
        $found = CheckpointPrompts::of($store, 's1', $history);
        self::assertSame([$this->id($history[2]), $this->id($history[0])], \array_column($found, 'messageId'));
        $this->sql('UPDATE checkpoints SET state_data = \'{}\'');
        self::assertSame($found, CheckpointPrompts::of($store, 's1', $history));
    }

    public function testABranchKeepsTheNamesOfItsCheckpoints(): void
    {
        $history = $this->sent([], 'one');
        $branch = $this->store->forkSession('s1');

        self::assertSame($this->store->checkpointPrompts('s1'), $this->store->checkpointPrompts($branch));
        self::assertSame($this->id($history[0]), $this->store->checkpointPrompts($branch)[0]['promptId']);
    }

    public function testARestoredTranscriptKeepsTheNamesOfItsPrompts(): void
    {
        $history = $this->sent($this->sent([], 'one'), 'two');
        $state = $this->store->listCheckpoints('s1', 1)[0]['state_data'];

        $restored = CheckpointPrompts::reidentified([Message::user('one'), Message::assistant('done')], $state);

        self::assertSame($this->id($history[0]), $restored[0]->id);
        self::assertNull($restored[1]->id);
        // A state from before prompts were named changes nothing.
        self::assertNull(CheckpointPrompts::reidentified([Message::user('one')], [])[0]->id);
    }

    /**
     * $history after a turn for $text, its checkpoint saved as a dispatch saves it.
     *
     * @param list<Message> $history
     * @return list<Message>
     */
    private function sent(array $history, string $text): array
    {
        $prompt = Message::user($text);
        $this->store->saveCheckpoint('s1', CheckpointPrompts::stamp($this->store, 's1', ['messages' => $history, 'inputBuf' => $text], $prompt));

        return [...$history, $prompt, Message::assistant('done')];
    }

    /**
     * $history as another process has it: each row carries its own identity.
     *
     * @param list<Message> $history
     * @return list<Message>
     */
    private function reloaded(array $history): array
    {
        return \array_map(fn (Message $row): Message => $row->withIdentity(...$this->store->assignIdentity('s1', $row)), $history);
    }

    private function sql(string $statement): void
    {
        (new \PDO('sqlite:' . $this->database))->exec($statement);
    }

    private function id(Message $row): string
    {
        return $this->store->identityOf($row)[0] ?? 'unnamed';
    }
}

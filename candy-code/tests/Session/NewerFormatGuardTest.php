<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\CheckpointPacker;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\NewerFormatGuard;
use SugarCraft\Code\Tests\Support\ReadsStoredSessionRowsTrait;

/**
 * This build, on a session saved in an envelope version it does not know.
 *
 * @see NewerFormatGuard
 */
final class NewerFormatGuardTest extends TestCase
{
    use ReadsStoredSessionRowsTrait;

    private string $dbPath;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/cc_newer_' . bin2hex(random_bytes(6)) . '.db';
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s', 'openai', 'gpt');
        $rows = [Message::user('hidden', 1)->withUiOnly(), Message::user('shown', 2)];
        $store->saveContextLedger('s', ContextLedger::new());
        $store->saveCheckpoint('s', ['messages' => [$rows[0]]]);
        $store->saveCheckpoint('s', ['messages' => $rows]);
        $store->restoreCheckpoint('s', 1, ['messages' => $rows]);
        $store->saveTranscript('s', $rows);
        $store = null;
        $this->store = new EnhancedSessionStore($this->dbPath);
    }

    protected function tearDown(): void
    {
        unset($this->store);
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            @unlink($this->dbPath . $suffix);
        }
    }

    /** @return iterable<string, array{list<string>, \Closure(EnhancedSessionStore): mixed}> */
    public static function writes(): iterable
    {
        $writes = [
            'an autosave' => static fn (EnhancedSessionStore $s): mixed => $s->saveTranscript('s', [Message::user('typed', 3)]),
            'an autosave after opening it' => static function (EnhancedSessionStore $s): void {
                $s->saveTranscript('s', [...$s->loadTranscriptMessages('s', TranscriptStore::reviveRow(...)), Message::user('typed', 3)]);
            },
            'a checkpoint' => static fn (EnhancedSessionStore $s): mixed => $s->saveCheckpoint('s', ['messages' => [Message::user('typed', 3)]]),
            'a rewind' => static fn (EnhancedSessionStore $s): mixed => $s->restoreCheckpoint('s', 0),
            'a redo' => static fn (EnhancedSessionStore $s): mixed => $s->redoCheckpoint('s'),
            'the files a restore overwrites' => static fn (EnhancedSessionStore $s): mixed => $s->keepFiles('s', ['messages' => []], '/nowhere', []),
            'a branch' => static fn (EnhancedSessionStore $s): mixed => $s->forkSession('s'),
        ];
        foreach ($writes as $name => $write) {
            yield $name . ', all of it newer' => [['session_transcripts', 'checkpoints'], $write];
            yield $name . ', the transcript newer' => [['session_transcripts'], $write];
            yield $name . ', the checkpoints newer' => [['checkpoints'], $write];
        }
    }

    /**
     * @param list<string>                            $newer
     * @param \Closure(EnhancedSessionStore): mixed $write
     */
    #[DataProvider('writes')]
    public function testItWritesNothingOverMessagesItCannotRead(array $newer, \Closure $write): void
    {
        $this->makeNewer(...$newer);
        $before = $this->contents();

        self::assertSame(Lang::t('session.saved_by_newer'), $this->refusal(fn (): mixed => $write($this->store)));

        self::assertFalse($this->store->saveContextLedger('s', ContextLedger::new()));
        self::assertSame(0, $this->store->packSession('s'));
        self::assertSame([], CheckpointPacker::new($this->store->pdo())->sessions());
        self::assertSame(0, $this->store->pruneEmptySessions(null, -10));
        self::assertSame($before, $this->contents());
    }

    public function testItShowsTheNoticeInPlaceOfTheMessages(): void
    {
        $this->makeNewer('session_transcripts', 'checkpoints');

        $notice = Lang::t('session.saved_by_newer');
        $opened = $this->store->loadTranscriptMessages('s', TranscriptStore::reviveRow(...));
        self::assertSame([$notice], array_map(static fn (Message $m): string => $m->content, $opened));
        self::assertSame([$notice], array_column($this->store->checkpoint('s', 0)['messages'] ?? [], 'content'));
    }

    public function testAReadableTranscriptBesideAnUnreadableCheckpointEndsWithTheNotice(): void
    {
        $this->makeNewer('checkpoints');

        $opened = $this->store->loadTranscriptMessages('s', TranscriptStore::reviveRow(...));
        self::assertSame(['hidden', 'shown', Lang::t('session.saved_by_newer')], array_map(static fn (Message $m): string => $m->content, $opened));
    }

    public function testASessionSavedByANewerBuildAfterThisOneSavedItIsHeldToo(): void
    {
        $this->store->saveTranscript('s', [Message::user('mine', 3)]);
        $other = new EnhancedSessionStore($this->dbPath);
        $other->pdo()->exec("UPDATE session_transcripts SET state_data = replace(state_data, '\"__cpv\":2,', '\"__cpv\":3,')");
        $other->pdo()->exec("UPDATE session_transcripts SET state_data = replace(state_data, '\"__cpv\":1,', '\"__cpv\":3,')");
        $before = $this->contents();

        self::assertSame(
            Lang::t('session.saved_by_newer'),
            $this->refusal(fn (): mixed => $this->store->saveTranscript('s', [Message::user('mine', 3), Message::user('typed', 4)])),
        );
        self::assertSame($before, $this->contents());
    }

    /** Left here, saved by a newer build, and opened here again: one store object for both visits. */
    public function testASessionReopenedAfterANewerBuildSavedItIsHeldForEveryWrite(): void
    {
        $this->store->saveTranscript('s', [Message::user('mine', 3)]);
        self::assertTrue($this->store->saveContextLedger('s', ContextLedger::new()));
        $this->store->saveCheckpoint('s', ['messages' => [Message::user('mine', 3)]]);
        $other = new EnhancedSessionStore($this->dbPath);
        $other->pdo()->exec("UPDATE session_transcripts SET state_data = replace(replace(state_data, '\"__cpv\":2,', '\"__cpv\":3,'), '\"__cpv\":1,', '\"__cpv\":3,')");
        $before = $this->contents();

        $opened = $this->store->loadTranscriptMessages('s', TranscriptStore::reviveRow(...));
        self::assertSame([Lang::t('session.saved_by_newer')], array_map(static fn (Message $m): string => $m->content, $opened));
        self::assertFalse($this->store->saveContextLedger('s', ContextLedger::new()));
        self::assertSame(Lang::t('session.saved_by_newer'), $this->refusal(fn (): mixed => $this->store->saveCheckpoint('s', ['messages' => $opened])));
        self::assertSame($before, $this->contents());
    }

    /** The bodies this process replaced may be named again, in a way it cannot read. */
    public function testLeavingASessionANewerBuildSavedDeletesNoBodies(): void
    {
        $this->store->saveTranscript('s', [Message::user('first', 3)]);
        $this->store->saveTranscript('s', [Message::user('second', 3)]);
        $other = new EnhancedSessionStore($this->dbPath);
        $other->pdo()->exec("UPDATE session_transcripts SET state_data = replace(replace(replace(state_data, '\"__cpv\":2,', '\"__cpv\":3,'), '\"__cpv\":1,', '\"__cpv\":3,'), '\"__cpm\":', '\"__cpx\":')");
        $before = $this->contents();

        $this->store->collectReplacedBodies('s');
        self::assertSame($before, $this->contents());
    }

    /** Kept files are dropped again when the restore they were kept for does not happen, or once /redo put them back. */
    public function testForgettingKeptFilesDeletesNoBodiesOfASessionANewerBuildSaved(): void
    {
        $this->store->saveTranscript('s', [Message::user('first', 3)]);
        $other = new EnhancedSessionStore($this->dbPath);
        $other->pdo()->exec("UPDATE session_transcripts SET state_data = replace(replace(replace(state_data, '\"__cpv\":2,', '\"__cpv\":3,'), '\"__cpv\":1,', '\"__cpv\":3,'), '\"__cpm\":', '\"__cpx\":')");
        $before = $this->contents();

        $this->store->dropKeptFiles('s', 99);
        self::assertSame($before, $this->contents());
    }

    public function testATextThatLooksLikeAVersionIsNone(): void
    {
        $this->store->saveCheckpoint('s', ['inputBuf' => '"__cpv":9,']);
        self::assertFalse(NewerFormatGuard::new($this->store->pdo())->holds('s'));
    }

    /** @param \Closure(): mixed $write */
    private function refusal(\Closure $write): ?string
    {
        try {
            $write();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function makeNewer(string ...$tables): void
    {
        foreach ($tables as $table) {
            $changed = $this->store->pdo()->exec("UPDATE {$table} SET state_data = replace(state_data, '\"__cpv\":2,', '\"__cpv\":3,')");
            self::assertGreaterThan(0, $changed);
        }
        self::assertTrue(NewerFormatGuard::new($this->store->pdo())->holds('s'));
    }
}

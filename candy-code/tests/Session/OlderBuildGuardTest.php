<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\OlderBuildGuard;
use SugarCraft\Code\Tests\Support\WritesOldEnvelopesTrait;

/**
 * What a build that knows only envelopes of version 1 can do to a session it
 * cannot read. Its statements are spelled out here, because the guard has to
 * hold against them and not against this build's own code.
 *
 * @see OlderBuildGuard
 */
final class OlderBuildGuardTest extends TestCase
{
    use WritesOldEnvelopesTrait;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->store = new EnhancedSessionStore(':memory:');
        $this->store->createSession('s', 'openai', 'gpt');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function olderWrites(): iterable
    {
        $v1 = '{"__cpv":1,"__cpm":[],"__cps":{"messages":null}}';
        yield 'an autosave' => ['INSERT OR REPLACE INTO session_transcripts (session_id, state_data) VALUES (?, ?)', ['s', $v1]];
        yield 'a checkpoint' => ['INSERT INTO checkpoints (session_id, "index", state_data) VALUES (?, 9, ?)', ['s', $v1]];
        yield 'a checkpoint without a history' => ['INSERT INTO checkpoints (session_id, "index", state_data) VALUES (?, 9, ?)', ['s', '{"inputBuf":""}']];
        yield 'a pruning ledger' => [
            'INSERT INTO context_ledgers (session_id, ledger_json) VALUES (?, ?) ON CONFLICT(session_id) DO UPDATE SET ledger_json = excluded.ledger_json',
            ['s', '{"prunes":[]}'],
        ];
    }

    /** @param list<string> $params */
    #[DataProvider('olderWrites')]
    public function testAnOlderBuildCannotWriteOverMessagesItCannotRead(string $sql, array $params): void
    {
        $this->saveUnreadable();
        $before = $this->contents();

        try {
            $this->store->pdo()->prepare($sql)->execute($params);
            self::fail('The write was let through.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('saved by a newer version of candy-code', $e->getMessage());
        }

        self::assertSame($before, $this->contents());
    }

    /** @param list<string> $params */
    #[DataProvider('olderWrites')]
    public function testASessionAnOlderBuildCanReadStaysOpenToIt(string $sql, array $params): void
    {
        $this->store->saveCheckpoint('s', ['messages' => [Message::user('a', 1)]]);
        $this->store->saveContextLedger('s', ContextLedger::new());
        $this->store->createSession('other', 'openai', 'gpt');
        $this->saveUnreadable('other');

        $stmt = $this->store->pdo()->prepare($sql);
        self::assertTrue($stmt->execute($params));
        self::assertSame(1, $stmt->rowCount());
    }

    /**
     * What `/rewind`, `/undo` (a rewind by one step) and `/redo` run in the
     * build before this guard, each inside one transaction, where the target
     * has no ledger, or one that is short enough to be copied as it is.
     *
     * @return iterable<string, array{bool, bool, list<array{string, list<int|string>}>}>
     */
    public static function olderStepsAlongTheRedoStack(): iterable
    {
        $undo = static fn (int $index): array => ['
                UPDATE checkpoints SET undone = ? WHERE session_id = ? AND "index" >= ? AND undone = ?
            ', [1, 's', $index, 0]];
        $ledger = ['
            INSERT INTO context_ledgers (session_id, ledger_json, updated_at) VALUES (?, ?, ?)
            ON CONFLICT(session_id) DO UPDATE SET ledger_json = excluded.ledger_json, updated_at = excluded.updated_at
        ', ['s', '{"__cpw":2,"prunes":[]}', '2026-01-01 00:00:00']];
        $redo = [
            ['
                    UPDATE checkpoints SET undone = ? WHERE session_id = ? AND undone = ? AND "index" < ?
                ', [0, 's', 1, 2]],
            // The third row is the state redo returned to, the fourth body its last reply.
            ['DELETE FROM checkpoints WHERE id = ?', [3]],
            ['DELETE FROM checkpoint_blobs WHERE session_id = ? AND id NOT IN (1,2,3)', ['s']],
        ];
        foreach ([true, false] as $withLedger) {
            $name = $withLedger ? ', a short ledger' : ', no ledger';
            yield 'undo' . $name => [$withLedger, false, [$undo(1), ...($withLedger ? [$ledger] : [])]];
            yield 'rewind further back' . $name => [$withLedger, true, [$undo(0), ...($withLedger ? [$ledger] : [])]];
            yield 'redo' . $name => [$withLedger, true, [$redo[0], ...($withLedger ? [$ledger] : []), $redo[1], $redo[2]]];
        }
    }

    /** @param list<array{string, list<int|string>}> $steps */
    #[DataProvider('olderStepsAlongTheRedoStack')]
    public function testAnOlderBuildCannotMoveAlongTheRedoStack(bool $withLedger, bool $rewound, array $steps): void
    {
        if ($withLedger) {
            $this->store->saveContextLedger('s', ContextLedger::new());
        }
        $rows = [Message::user('hidden', 1)->withUiOnly(), Message::user('shown', 2)];
        $this->store->saveCheckpoint('s', ['messages' => $rows]);
        $this->store->saveCheckpoint('s', ['messages' => [...$rows, Message::user('more', 3)]]);
        $last = [...$rows, Message::user('more', 3), Message::assistant('the last reply', 4)];
        $this->store->saveTranscript('s', $rows);
        if ($rewound) {
            $this->store->restoreCheckpoint('s', 1, ['messages' => $last]);
        }
        $before = $this->contents();

        $pdo = $this->store->pdo();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            foreach ($steps as [$sql, $params]) {
                $pdo->prepare($sql)->execute($params);
            }
            $pdo->exec('COMMIT');
            self::fail('The steps were let through.');
        } catch (\PDOException $e) {
            $pdo->exec('ROLLBACK');
            self::assertStringContainsString('saved by a newer version of candy-code', $e->getMessage());
        }

        self::assertSame($before, $this->contents());
        if ($rewound) {
            $redone = $this->store->redoCheckpoint('s');
            self::assertSame(['hidden', 'shown', 'more', 'the last reply'], array_column($redone['state']['messages'] ?? [], 'content'));
        }
    }

    public function testACheckpointAloneHoldsAnOlderBuildBack(): void
    {
        // The turn's checkpoint is written before the transcript is.
        $this->store->saveCheckpoint('s', ['messages' => [Message::user('a', 1)->withUiOnly()]]);

        $this->expectException(\PDOException::class);
        self::writeOldTranscript($this->store, 's', [Message::user('typed there', 2)]);
    }

    public function testAnOlderBuildCannotCopyTheMessageIdsOfAnotherSession(): void
    {
        $this->saveUnreadable();
        $this->store->createSession('branch', 'openai', 'gpt');

        $this->expectException(\PDOException::class);
        $this->store->pdo()->exec("INSERT INTO session_transcripts (session_id, state_data) SELECT 'branch', state_data FROM session_transcripts");
    }

    public function testAnOlderBuildCannotRestoreTheNamesOfLedgerPiecesAsALedger(): void
    {
        $this->expectException(\PDOException::class);
        $this->store->pdo()->exec("INSERT INTO context_ledgers (session_id, ledger_json) VALUES ('s', '{\"__clp\":[1,2]}')");
    }

    public function testAnOlderBuildShowsTheNoticeAndDoesNotTakeTheSessionForAnEmptyOne(): void
    {
        $this->saveUnreadable();

        $payloads = $this->store->pdo()->query('SELECT state_data FROM session_transcripts UNION ALL SELECT state_data FROM checkpoints')->fetchAll(PDO::FETCH_COLUMN);
        self::assertCount(2, $payloads);
        foreach ($payloads as $payload) {
            // Where such a build looks for the messages of a payload it does
            // not take for an envelope.
            $rows = json_decode($payload, true)['messages'];
            self::assertSame([Lang::t('session.saved_by_newer')], array_column($rows, 'content'));
            self::assertArrayNotHasKey('uiOnly', $rows[0]);
        }
        foreach ([$this->store->loadTranscript('s'), $this->store->checkpoint('s', 0)['messages']] as $own) {
            self::assertSame(['hidden', 'shown'], array_column($own, 'content'));
        }
    }

    public function testThisBuildGoesOnWritingWhateverTheSessionHeld(): void
    {
        self::writeOldCheckpoint($this->store, 's', 0, [Message::user('old', 1)], ledger: '{"prunes":[]}');
        $this->store->pdo()->exec("INSERT INTO context_ledgers (session_id, ledger_json) VALUES ('s', '{\"prunes\":[]}')");
        $this->saveUnreadable();
        $this->store->saveCheckpoint('s', ['inputBuf' => 'no history']);

        // Rows an older build wrote are copied after rows it cannot read.
        $branch = $this->store->forkSession('s');
        self::assertCount(3, $this->store->listCheckpoints($branch));
        self::assertSame(['inputBuf' => 'no history'], $this->store->checkpoint($branch, 2));
        self::assertNotNull($this->store->loadContextLedger($branch));

        // A cleared conversation has no flags left to keep.
        $this->store->saveTranscript('s', []);
        self::assertSame([], $this->store->loadTranscript('s'));
        self::assertNotNull($this->store->restoreCheckpoint('s', 0, ['messages' => []]));
        self::assertTrue($this->store->saveContextLedger('s', ContextLedger::new()));
    }

    private function saveUnreadable(string $sessionId = 's'): void
    {
        $rows = [Message::user('hidden', 1)->withUiOnly(), Message::user('shown', 2)];
        $this->store->saveContextLedger($sessionId, ContextLedger::new());
        $this->store->saveTranscript($sessionId, $rows);
        $this->store->saveCheckpoint($sessionId, ['messages' => $rows]);
    }

    /** @return list<list<array<string, mixed>>> */
    private function contents(): array
    {
        return array_map(
            fn (string $table): array => $this->store->pdo()->query("SELECT * FROM {$table}")->fetchAll(PDO::FETCH_ASSOC),
            ['session_transcripts', 'checkpoints', 'context_ledgers', 'checkpoint_blobs'],
        );
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionSearchIndex;

/**
 * A transcript save works only on the rows that changed since the last save
 * this process committed: an unchanged re-save writes nothing, an append
 * works on the new row, and an edit works from the edited row on. The record
 * that makes this possible is thrown away whenever the database may have
 * moved under it, and what an incremental save writes is byte-for-byte what
 * a full save of the same rows writes.
 */
final class IncrementalTranscriptSaveTest extends TestCase
{
    private string $dir;

    private string $dbPath;

    /** @var \ArrayObject<int, array{0: int, 1: bool}> */
    private \ArrayObject $saves;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cc_incremental_save_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->dbPath = $this->dir . '/s.db';
        $this->saves = new \ArrayObject();
        $saves = $this->saves;
        EnhancedSessionStore::observeTranscriptSavesForTesting(static function (int $rows, bool $wrote) use ($saves): void {
            $saves[] = [$rows, $wrote];
        });
    }

    protected function tearDown(): void
    {
        EnhancedSessionStore::observeTranscriptSavesForTesting(null);
        EnhancedSessionStore::observeFingerprintsForTesting(null);
        SessionSearchIndex::observeHashesForTesting(null);
        // Known names only, no directory walker.
        foreach (['s.db', 's.db-wal', 's.db-shm', 's.db-journal'] as $name) {
            @unlink($this->dir . '/' . $name);
        }
        @rmdir($this->dir);
    }

    /** @return list<Message> */
    private function history(int $count): array
    {
        $messages = [];
        for ($i = 0; $i < $count; $i++) {
            $messages[] = $i % 2 === 0
                ? Message::user("question {$i} about routine matters", 1)
                : Message::assistant("answer {$i} about routine matters", 1);
        }

        return $messages;
    }

    /** The one save the observer saw since the last call, as [rows, wrote]. */
    private function lastSave(): array
    {
        $saves = $this->saves->getArrayCopy();
        $this->saves->exchangeArray([]);
        self::assertCount(1, $saves, 'one save, one report');

        return $saves[0];
    }

    private function stateData(EnhancedSessionStore $store, string $sessionId = 's1'): string
    {
        $stmt = $store->pdo()->prepare('SELECT state_data FROM session_transcripts WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $data = $stmt->fetchColumn();
        $stmt->closeCursor();

        return (string) $data;
    }

    /** @return array<string, string> message id => hash, as the search index holds it */
    private function indexedRows(EnhancedSessionStore $store): array
    {
        $rows = $store->pdo()->query("SELECT message_id, hash FROM session_message_rows WHERE session_id = 's1' ORDER BY message_id")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('strval', $rows);
    }

    /** A commit through another connection: what another process's write looks like to the store. */
    private function commitElsewhere(): void
    {
        $other = new \PDO('sqlite:' . $this->dbPath);
        $other->exec('CREATE TABLE IF NOT EXISTS elsewhere (x INTEGER)');
        $other->exec('INSERT INTO elsewhere (x) VALUES (1)');
    }

    /**
     * Another process deleting a blob — of a session this store never saw —
     * which is what moves the blob epoch every store checks its interned ids
     * against.
     */
    private function deleteBlobElsewhere(): void
    {
        $other = new \PDO('sqlite:' . $this->dbPath);
        $other->exec("INSERT INTO checkpoint_blobs (session_id, hash, payload) VALUES ('elsewhere', 'h', 'p')");
        $other->exec("DELETE FROM checkpoint_blobs WHERE session_id = 'elsewhere'");
    }

    /** @param list<Message> $messages */
    private function assertLoadsAs(array $messages, EnhancedSessionStore $store): void
    {
        $rows = (new EnhancedSessionStore($this->dbPath))->loadTranscript('s1') ?? [];
        self::assertSame(
            array_map(static fn(Message $m): string => $m->content, $messages),
            array_map(static fn(array $row): string => (string) $row['content'], $rows),
            'the transcript reloads as exactly these rows',
        );
        foreach ($messages as $i => $message) {
            self::assertSame($store->identityOf($message), [$rows[$i]['id'], $rows[$i]['ref']], "row {$i} keeps the identity the store gave it");
        }
    }

    public function testAnUnchangedReSaveOfALongHistoryWritesNothingAndWorksOnNoRow(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(3000);
        $store->saveTranscript('s1', $messages);
        self::assertSame([3000, true], $this->lastSave(), 'the first save works on every row');

        // On the store's own connection, so data_version does not move but
        // total_changes() does: the save has to read the envelope back to
        // know nothing it wrote was touched.
        $store->pdo()->exec("UPDATE sessions SET updated_at = '2020-01-01 00:00:00' WHERE id = 's1'");
        $store->pdo()->exec("UPDATE session_transcripts SET updated_at = '2020-01-01 00:00:00' WHERE session_id = 's1'");
        $blobs = (int) $store->pdo()->query('SELECT COUNT(*) FROM checkpoint_blobs')->fetchColumn();
        $hashes = new \ArrayObject(['n' => 0]);
        SessionSearchIndex::observeHashesForTesting(static function () use ($hashes): void {
            $hashes['n']++;
        });

        $store->saveTranscript('s1', $messages);
        $store->saveTranscript('s1', array_values($messages));

        self::assertSame([[0, false], [0, false]], $this->saves->getArrayCopy(), 'no row is worked on and nothing is written');
        self::assertSame(0, $hashes['n'], 'no body is hashed for the index');
        self::assertSame($blobs, (int) $store->pdo()->query('SELECT COUNT(*) FROM checkpoint_blobs')->fetchColumn());
        self::assertSame(
            ['2020-01-01 00:00:00', '2020-01-01 00:00:00'],
            [
                $store->pdo()->query("SELECT updated_at FROM sessions WHERE id = 's1'")->fetchColumn(),
                $store->pdo()->query("SELECT updated_at FROM session_transcripts WHERE session_id = 's1'")->fetchColumn(),
            ],
            'an unchanged re-save is not the session being used: neither row is touched',
        );
    }

    public function testReSavingTheSameArrayRowsWritesNothing(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $store->saveTranscript('s1', $this->history(50));
        $rows = (new EnhancedSessionStore($this->dbPath))->loadTranscript('s1') ?? [];

        $reader = new EnhancedSessionStore($this->dbPath);
        $reader->saveTranscript('s1', $rows);
        $this->saves->exchangeArray([]);
        $reader->saveTranscript('s1', $rows);
        // An equal array decoded afresh is the same row too.
        $reader->saveTranscript('s1', json_decode((string) json_encode($rows), true));

        self::assertSame([[0, false], [0, false]], $this->saves->getArrayCopy());
    }

    public function testAnAppendWorksOnlyOnTheNewRow(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(3000);
        $store->saveTranscript('s1', $messages);
        $this->lastSave();

        $hashes = new \ArrayObject(['n' => 0]);
        SessionSearchIndex::observeHashesForTesting(static function () use ($hashes): void {
            $hashes['n']++;
        });
        $messages[] = Message::assistant('a closing narwhal remark', 1);
        $store->saveTranscript('s1', $messages);

        self::assertSame([1, true], $this->lastSave(), 'only the appended row is worked on');
        self::assertSame(1, $hashes['n'], 'and only its body is hashed for the index');
        $this->assertLoadsAs($messages, $store);
        $index = SessionSearchIndex::new($store->pdo());
        self::assertSame(['s1'], array_column($index->search('narwhal') ?? [], 'session_id'));
    }

    public function testEditsAndDeletionsMidHistoryPersistExactlyAsAFullSaveWould(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(60);
        $messages[20] = Message::user('the original walrus prose', 1);
        $messages[30] = Message::assistant('a doomed narwhal aside', 1);
        $store->saveTranscript('s1', $messages);
        $this->lastSave();

        $messages[10] = $messages[10]->withContent('the edited dugong prose');
        $messages[20] = $messages[20]->withContent('the edited manatee prose');
        array_splice($messages, 30, 1);
        $messages[] = Message::assistant('a fresh orca remark', 1);
        $store->saveTranscript('s1', $messages);

        self::assertSame([count($messages) - 10, true], $this->lastSave(), 'work starts at the first edited row');
        $this->assertLoadsAs($messages, $store);
        $index = SessionSearchIndex::new($store->pdo());
        foreach (['dugong', 'manatee', 'orca'] as $word) {
            self::assertSame(['s1'], array_column($index->search($word) ?? [], 'session_id'), "{$word} is searchable");
        }
        foreach (['walrus', 'narwhal'] as $word) {
            self::assertSame([], $index->search($word) ?? [], "{$word} left the index");
        }

        $incremental = $this->stateData($store);
        $indexed = $this->indexedRows($store);
        self::assertCount(count($messages), $indexed);

        // Another connection's commit that deleted a blob throws the record
        // away, so the same rows are now saved in full: the bytes must not
        // differ.
        $this->deleteBlobElsewhere();
        $store->saveTranscript('s1', $messages);
        self::assertSame([count($messages), true], $this->lastSave(), 'a moved blob epoch means a full save');
        self::assertSame($incremental, $this->stateData($store), 'the incremental envelope is the full envelope');
        self::assertSame($indexed, $this->indexedRows($store), 'and the index rows are the same');
    }

    /**
     * In a fleet every background run commits to the same file, so nearly
     * every save sees `data_version` moved by a write to ANOTHER session.
     * That alone must not cost a full save: the record holds while this
     * session's envelope is the one it wrote and no blob was deleted.
     */
    public function testAnotherSessionsCommitKeepsTheSaveIncremental(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(60);
        $store->saveTranscript('s1', $messages);
        $this->lastSave();

        $other = new EnhancedSessionStore($this->dbPath);
        $other->createSession('s2', 'p', 'm');
        $other->saveTranscript('s2', [Message::user('a background run talks about zebras', 1)]);
        $this->lastSave();

        $store->saveTranscript('s1', $messages);
        self::assertSame([0, false], $this->lastSave(), 'an unchanged re-save still writes nothing');

        $other->saveTranscript('s2', [Message::user('a background run talks about zebras', 1), Message::assistant('and giraffes', 1)]);
        $this->lastSave();
        $hashes = 0;
        SessionSearchIndex::observeHashesForTesting(static function () use (&$hashes): void {
            $hashes++;
        });
        $messages[] = Message::assistant('a fresh okapi remark', 1);
        $store->saveTranscript('s1', $messages);

        self::assertSame([1, true], $this->lastSave(), 'an append after another session\'s commit works on the new row only');
        self::assertSame(1, $hashes, 'and the search index hashes only the new body');
        $this->assertLoadsAs($messages, $store);
        $index = SessionSearchIndex::new($store->pdo());
        self::assertSame(['s1'], array_column($index->search('okapi') ?? [], 'session_id'));
        self::assertSame(['s2'], array_column($index->search('giraffes') ?? [], 'session_id'));
    }

    public function testAForeignBlobDeletionForcesAFullSave(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(30);
        $store->saveTranscript('s1', $messages);
        $this->lastSave();

        $this->deleteBlobElsewhere();
        $messages[] = Message::assistant('one more', 1);
        $store->saveTranscript('s1', $messages);

        self::assertSame([31, true], $this->lastSave(), 'interned ids may name a deleted blob, so every row is interned again');
        $this->assertLoadsAs($messages, $store);
    }

    /**
     * The store's own checkpoint GC deletes blobs on every turn past the
     * retention limit; its own deletes must not read as another process's
     * once a foreign commit lands too.
     */
    public function testOwnBlobDeletesDoNotForceTheNextSaveFull(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(10);
        $store->saveTranscript('s1', $messages);
        $this->lastSave();
        for ($turn = 0; $turn < 3; $turn++) {
            $store->saveCheckpoint('s1', ['messages' => [Message::user("checkpointed {$turn}", 1)]]);
        }
        self::assertSame(3, $store->stripSessionCheckpoints('s1'));
        self::assertGreaterThan(0, (int) $store->pdo()->query("SELECT value FROM store_epochs WHERE name = 'blobs'")->fetchColumn(), 'precondition: the strip deleted blobs');
        $other = new EnhancedSessionStore($this->dbPath);
        $other->createSession('s2', 'p', 'm');
        $other->saveTranscript('s2', [Message::user('elsewhere', 1)]);
        $this->lastSave();

        $messages[] = Message::assistant('the next reply', 1);
        $store->saveTranscript('s1', $messages);

        self::assertSame([1, true], $this->lastSave());
        $this->assertLoadsAs($messages, $store);
    }

    public function testAnotherProcessesWriteIsPickedUp(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $ours = $this->history(40);
        $store->saveTranscript('s1', $ours);
        $this->lastSave();

        $theirs = [Message::user('their own words', 1)];
        (new EnhancedSessionStore($this->dbPath))->saveTranscript('s1', $theirs);
        $this->lastSave();

        $store->saveTranscript('s1', $ours);

        self::assertSame([40, true], $this->lastSave(), 'the unchanged list is written again, in full');
        $this->assertLoadsAs($ours, $store);
    }

    public function testARolledBackSaveIsPickedUpAndTheNextSaveWritesInFull(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $before = $this->history(40);
        $store->saveTranscript('s1', $before);
        $this->lastSave();

        $after = $before;
        $after[] = Message::assistant('the reply that rolled back', 1);
        $this->interruptNextWrite();
        $caught = null;
        try {
            $store->saveTranscript('s1', $after);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        self::assertSame('interrupted', $caught?->getMessage(), 'the interrupted save raises');
        $this->assertLoadsAs($before, $store);

        $saves = $this->saves;
        EnhancedSessionStore::observeTranscriptSavesForTesting(static function (int $rows, bool $wrote) use ($saves): void {
            $saves[] = [$rows, $wrote];
        });
        $store->saveTranscript('s1', $after);
        self::assertSame([41, true], $this->lastSave(), 'no record survives the rollback, so the retry is a full save');
        $this->assertLoadsAs($after, $store);
    }

    public function testAnInterruptedWriteLeavesThePreviousTranscriptReadable(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $before = $this->history(40);
        $store->saveTranscript('s1', $before);
        $this->lastSave();

        $seen = new \ArrayObject();
        $dbPath = $this->dbPath;
        // Fired after the envelope row is replaced and before the commit: a
        // reader opened at that moment sees the old transcript whole, and
        // when the save dies there the old transcript is what stays.
        EnhancedSessionStore::observeTranscriptSavesForTesting(static function () use ($seen, $dbPath): void {
            $seen['rows'] = count((new EnhancedSessionStore($dbPath))->loadTranscript('s1') ?? []);
            throw new \RuntimeException('interrupted');
        });
        $after = array_slice($before, 0, 25);
        $caught = null;
        try {
            $store->saveTranscript('s1', $after);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        self::assertSame('interrupted', $caught?->getMessage(), 'the interrupted save raises');

        self::assertSame(40, $seen['rows'], 'mid-write, another reader sees the previous transcript');
        $this->assertLoadsAs($before, $store);
        $index = SessionSearchIndex::new($store->pdo());
        self::assertSame(['s1'], array_column($index->search('question 38') ?? [], 'session_id'), 'and the index rolled back with it');
    }

    public function testANewHighWaterMarkIsWrittenEvenWhenTheRowsDidNotChange(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(10);
        $store->saveTranscript('s1', $messages);
        $this->lastSave();

        // A host naming a row before its save: the ref is spent now, and the
        // stored mark must say so even though the transcript rows are equal.
        [, $ref] = $store->assignIdentity('s1', Message::user('not saved yet', 1));
        $store->saveTranscript('s1', $messages);

        self::assertSame([0, true], $this->lastSave());
        $state = json_decode($this->stateData($store), true);
        self::assertSame($ref + 1, $state['__cps']['nextRef']);
    }

    public function testAMutableObjectRowIsNeverTrustedFromTheRecord(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $row = new class implements \JsonSerializable {
            public string $content = 'first words';

            public function jsonSerialize(): array
            {
                return ['role' => 'user', 'content' => $this->content];
            }
        };
        $store->saveTranscript('s1', [Message::user('kept', 1), $row]);
        $this->lastSave();

        $row->content = 'second words';
        $store->saveTranscript('s1', [Message::user('kept', 1), $row]);

        self::assertSame([2, true], $this->lastSave());
        $rows = (new EnhancedSessionStore($this->dbPath))->loadTranscript('s1') ?? [];
        self::assertSame('second words', $rows[1]['content'] ?? null);
    }

    public function testADeletedSessionDropsTheRecord(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(10);
        $store->saveTranscript('s1', $messages);
        $this->lastSave();

        $store->deleteSession('s1');
        $store->createSession('s1', 'p', 'm');
        $store->saveTranscript('s1', $messages);

        self::assertSame([10, true], $this->lastSave(), 'the re-created session is written in full');
        $this->assertLoadsAs($messages, $store);
    }

    /**
     * A session opened from disk — a resume, a tab, a restart — is kept as
     * the store's last save of it, so the first save after the open works
     * on the new rows only, as every later one does, and the search index
     * hashes only their bodies. It used to re-intern and re-index the whole
     * history: a quarter second at 4,000 rows. The file it leaves loads as
     * exactly the rows the history holds, identities included.
     */
    public function testTheFirstSaveAfterOpeningASessionWorksOnlyOnTheNewRows(): void
    {
        $writer = new EnhancedSessionStore($this->dbPath);
        $writer->createSession('s1', 'p', 'm');
        $original = $this->history(2000);
        $original[7] = Message::user('an early pangolin question', 1);
        $writer->saveTranscript('s1', $original);
        $this->lastSave();

        $store = new EnhancedSessionStore($this->dbPath);
        $opened = $store->loadTranscriptMessages('s1', TranscriptStore::reviveRow(...));
        self::assertCount(2000, $opened);

        // A fleet commits between the open and the first save.
        $this->commitElsewhere();
        $store->saveTranscript('s1', $opened);
        self::assertSame([0, false], $this->lastSave(), 'saving the history as opened writes nothing');

        $hashes = 0;
        SessionSearchIndex::observeHashesForTesting(static function () use (&$hashes): void {
            $hashes++;
        });
        $messages = [...$opened, Message::user('a new tapir question', 1)];
        $store->saveTranscript('s1', $messages);

        self::assertSame([1, true], $this->lastSave(), 'only the new row is worked on');
        self::assertSame(1, $hashes, 'and only its body is hashed for the index');

        $reloaded = (new EnhancedSessionStore($this->dbPath))->loadTranscript('s1') ?? [];
        self::assertCount(2001, $reloaded);
        foreach ($opened as $i => $message) {
            self::assertSame([$message->id, $message->ref, $message->content], [$reloaded[$i]['id'], $reloaded[$i]['ref'], $reloaded[$i]['content']], "row {$i} reloads as opened");
        }
        self::assertSame($store->identityOf($messages[2000]), [$reloaded[2000]['id'], $reloaded[2000]['ref']], 'the new row keeps the identity it was given');
        self::assertSame(2001, $reloaded[2000]['ref'], 'from past the stored high-water mark');
        self::assertCount(2001, $this->indexedRows($store));
        $index = SessionSearchIndex::new($store->pdo());
        foreach (['pangolin', 'tapir'] as $word) {
            self::assertSame(['s1'], array_column($index->search($word) ?? [], 'session_id'), "{$word} is searchable");
        }
    }

    /**
     * What the open kept is only as good as the file it read. A write to the
     * same session's transcript since, a row the stored transcript cannot
     * describe as revived, or an index that lags the transcript each send
     * the first save back to the full path — and the index catches up.
     */
    public function testTheFirstSaveAfterOpeningFallsBackToFullWhenTheOpenCannotVouch(): void
    {
        $seed = function (string $sessionId, array $messages): void {
            $writer = new EnhancedSessionStore($this->dbPath);
            $writer->createSession($sessionId, 'p', 'm');
            $writer->saveTranscript($sessionId, $messages);
            $this->saves->exchangeArray([]);
        };
        $open = function (string $sessionId): array {
            $store = new EnhancedSessionStore($this->dbPath);

            return [$store, $store->loadTranscriptMessages($sessionId, TranscriptStore::reviveRow(...))];
        };

        // Another connection writes this very session after the open.
        $seed('moved', $this->history(40));
        [$store, $opened] = $open('moved');
        (new EnhancedSessionStore($this->dbPath))->saveTranscript('moved', [...$opened, Message::user('written elsewhere', 1)]);
        $this->saves->exchangeArray([]);
        $store->saveTranscript('moved', [...$opened, Message::user('written here', 1)]);
        self::assertSame([41, true], $this->lastSave(), 'a transcript moved under the open is written in full');
        $rows = (new EnhancedSessionStore($this->dbPath))->loadTranscript('moved') ?? [];
        self::assertSame('written here', $rows[40]['content'] ?? null);

        // A tool call still running when the session was saved: reviving
        // heals the row, so the stored one no longer describes it.
        $seed('healed', [...$this->history(10), Message::toolRunning(new \SugarCraft\Code\ToolCall('Bash', ['command' => 'ls'], 'p1'), 1)]);
        [$store, $opened] = $open('healed');
        $store->saveTranscript('healed', [...$opened, Message::user('after the heal', 1)]);
        self::assertSame([12, true], $this->lastSave(), 'a healed row is written in full');

        // Even when the heal keeps the stored row's identity: the stored
        // row is still the pending one, not the row the caller holds.
        $seed('kept', [...$this->history(10), Message::toolRunning(new \SugarCraft\Code\ToolCall('Bash', ['command' => 'ls'], 'p1'), 1)]);
        $store = new EnhancedSessionStore($this->dbPath);
        $opened = $store->loadTranscriptMessages('kept', static fn (array $row): Message => TranscriptStore::reviveRow($row)->withIdentity($row['id'], $row['ref']));
        self::assertNull($opened[10]->pendingToolCallId);
        self::assertNotNull($opened[10]->id);
        $store->saveTranscript('kept', [...$opened, Message::user('after the heal', 1)]);
        self::assertSame([12, true], $this->lastSave(), 'a healed row that kept its identity is written in full');

        // The index lags the transcript: a row saved while it could not sync.
        $seed('s1', $this->history(30));
        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $missing = (int) $pdo->query("SELECT MAX(id) FROM session_message_rows WHERE session_id = 's1'")->fetchColumn();
        $pdo->exec("DELETE FROM session_messages_fts WHERE rowid = {$missing}");
        $pdo->exec("DELETE FROM session_message_rows WHERE id = {$missing}");
        unset($pdo);
        [$store, $opened] = $open('s1');
        $hashes = 0;
        SessionSearchIndex::observeHashesForTesting(static function () use (&$hashes): void {
            $hashes++;
        });
        $store->saveTranscript('s1', [...$opened, Message::user('a late quokka', 1)]);
        self::assertSame([1, true], $this->lastSave(), 'the transcript itself still saves as a delta');
        self::assertGreaterThan(1, $hashes, 'but the index syncs the whole set');
        self::assertCount(31, $this->indexedRows($store), 'and holds every row again');
    }

    /**
     * The first prompt after a resume checkpoints the whole history, whose
     * bodies the open just read from the very rows a checkpoint names. It
     * used to encode and hash every one of them again: over a second at
     * 31,000 rows, between Enter and the request.
     */
    public function testTheFirstCheckpointAfterOpeningEncodesOnlyTheNewRow(): void
    {
        $writer = new EnhancedSessionStore($this->dbPath);
        $writer->createSession('s1', 'p', 'm');
        $writer->saveTranscript('s1', $this->history(1000));

        $store = new EnhancedSessionStore($this->dbPath);
        $opened = $store->loadTranscriptMessages('s1', TranscriptStore::reviveRow(...));
        $encoded = 0;
        EnhancedSessionStore::observeFingerprintsForTesting(static function () use (&$encoded): void {
            $encoded++;
        });
        $history = [...$opened, Message::user('the first prompt', 1)];
        $index = $store->saveCheckpoint('s1', ['messages' => $history, 'inputBuffer' => '']);

        self::assertSame(1, $encoded, 'only the new row is encoded');
        self::assertSame(1001, (int) $store->pdo()->query('SELECT COUNT(*) FROM checkpoint_blobs')->fetchColumn(), 'and only it is stored');
        $rows = (new EnhancedSessionStore($this->dbPath))->checkpoint('s1', $index)['messages'] ?? [];
        self::assertEquals(json_decode((string) json_encode($history), true), $rows, 'every row comes back as it was, identity included');
    }

    /**
     * The ids the open kept stand only while the bodies do: another process
     * deleting one of them between the open and the prompt sends the
     * checkpoint back to encoding, and it still reads back whole.
     */
    public function testACheckpointAfterOpeningSurvivesABodyDeletedElsewhere(): void
    {
        $writer = new EnhancedSessionStore($this->dbPath);
        $writer->createSession('s1', 'p', 'm');
        $writer->saveTranscript('s1', $this->history(20));

        $store = new EnhancedSessionStore($this->dbPath);
        $opened = $store->loadTranscriptMessages('s1', TranscriptStore::reviveRow(...));
        $other = new \PDO('sqlite:' . $this->dbPath);
        $other->exec('DELETE FROM checkpoint_blobs WHERE id = (SELECT MIN(id) + 4 FROM checkpoint_blobs)');
        unset($other);
        $index = $store->saveCheckpoint('s1', ['messages' => $opened]);

        $rows = (new EnhancedSessionStore($this->dbPath))->checkpoint('s1', $index)['messages'] ?? null;
        self::assertIsArray($rows, 'the checkpoint is readable');
        self::assertSame(array_map(static fn (Message $m): string => $m->content, $opened), array_column($rows, 'content'));
    }

    /**
     * A save that rolled back took the bodies it inserted with it, so the
     * ids it remembered for its rows must go too.
     */
    public function testARolledBackSaveForgetsTheIdsItGaveItsRows(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $messages = $this->history(5);
        $this->interruptNextWrite();
        $thrown = null;
        try {
            $store->saveTranscript('s1', $messages);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'the interrupted save must throw');
        EnhancedSessionStore::observeTranscriptSavesForTesting(null);
        $index = $store->saveCheckpoint('s1', ['messages' => $messages]);

        self::assertCount(5, $store->checkpoint('s1', $index)['messages'] ?? []);
    }

    /**
     * A resumed session whose first row counts an earlier launch's warnings:
     * this launch adds its own row at the end, so the first save works on
     * that row alone. Raising the old count rewrote row 0 and sent the save
     * through the whole history.
     */
    public function testTheFirstSaveAfterAResumeWithWarningsWorksOnOneRow(): void
    {
        $writer = new EnhancedSessionStore($this->dbPath);
        $writer->createSession('s1', 'p', 'm');
        $writer->saveTranscript('s1', (new Chat(history: []))->withLaunchNotices(['a', 'b'])->withLaunchNotices(['c'])->history);
        $first = $writer->loadTranscriptMessages('s1', TranscriptStore::reviveRow(...));
        $writer->saveTranscript('s1', [...$first, ...$this->history(500)]);
        $this->saves->exchangeArray([]);

        $store = new EnhancedSessionStore($this->dbPath);
        $opened = $store->loadTranscriptMessages('s1', TranscriptStore::reviveRow(...));
        $chat = (new Chat(history: $opened))->withLaunchNotices(['a', 'b'])->withLaunchNotices(['c']);
        $store->saveTranscript('s1', $chat->history);

        self::assertSame([1, true], $this->lastSave());
        self::assertCount(502, $chat->history);
        self::assertSame($opened[0], $chat->history[0], 'the stored row is left alone');
        self::assertSame($opened[0]->content, $chat->history[501]->content, 'the count is this launch\'s own');
    }

    /**
     * Closing a session drops the bodies its own saves replaced and nothing
     * names: a call's running row, a rewritten history. A body a checkpoint
     * still names stays, and so does one an earlier version left behind.
     */
    public function testClosingASessionDropsTheBodiesItReplacedAndNoOthers(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $store->pdo()->exec("INSERT INTO checkpoint_blobs (session_id, hash, payload) VALUES ('s1', 'left-behind', '{}')");
        $history = $this->history(4);
        $store->saveTranscript('s1', $history);
        $kept = $store->saveCheckpoint('s1', ['messages' => $history]);
        $running = Message::toolRunning(new \SugarCraft\Code\ToolCall('Bash', ['command' => 'ls'], 'c1'), 1);
        $store->saveTranscript('s1', [...$history, $running]);
        $done = [...\array_slice($history, 0, 3), Message::assistant('rewritten', 1), $running->withToolResults([new \SugarCraft\Code\ToolResult('Bash', 'out', null, 'c1')])];
        $store->saveTranscript('s1', $done);
        $count = static fn (): int => (int) $store->pdo()->query('SELECT COUNT(*) FROM checkpoint_blobs')->fetchColumn();
        self::assertSame(8, $count());

        TranscriptStore::new($store)->close('s1');

        self::assertSame(7, $count(), 'the running row is gone; the rewritten one is in the checkpoint');
        self::assertCount(4, $store->checkpoint('s1', $kept)['messages'] ?? []);
        self::assertCount(5, (new EnhancedSessionStore($this->dbPath))->loadTranscript('s1') ?? []);
        // The session can be saved on, from what is still interned.
        $store->saveTranscript('s1', [...$done, $running, Message::user('more', 1)]);
        self::assertCount(7, (new EnhancedSessionStore($this->dbPath))->loadTranscript('s1') ?? []);
    }

    /** A writer that goes away with its session open does the same, after its last save. */
    public function testAWriterThatEndsDropsTheReplacedBodies(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $history = $this->history(3);
        $writer = new \SugarCraft\Code\Session\DebouncedTranscriptWriter(3600.0);
        $writer->schedule($store, 's1', [...$history, Message::assistant('half a rep', 1)]);
        $writer->flush();
        $writer->schedule($store, 's1', [...$history, Message::assistant('half a reply', 1)]);

        unset($writer);

        self::assertSame(4, (int) $store->pdo()->query('SELECT COUNT(*) FROM checkpoint_blobs')->fetchColumn());
        self::assertSame('half a reply', ($store->loadTranscript('s1') ?? [])[3]['content'] ?? null);
    }

    private function interruptNextWrite(): void
    {
        EnhancedSessionStore::observeTranscriptSavesForTesting(static function (int $rows, bool $wrote): void {
            if ($wrote) {
                throw new \RuntimeException('interrupted');
            }
        });
    }
}

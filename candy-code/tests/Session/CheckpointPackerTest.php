<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\CheckpointPacker;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\OlderBuildGuard;
use SugarCraft\Code\Tests\Support\WritesOldEnvelopesTrait;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;

/**
 * Packing an old session keeps one stored body per message and changes
 * nothing anybody can read back: every checkpoint, the transcript, a branch
 * and the ledgers are the same before and after.
 */
final class CheckpointPackerTest extends TestCase
{
    use WritesOldEnvelopesTrait;

    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/cc_packer_' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            @unlink($this->dbPath . $suffix);
        }
    }

    /**
     * A session as an older version left it: the same ten messages stored
     * plain, then hidden by a compaction, then with their ids, plus bodies
     * nothing names.
     *
     * @return array{0: EnhancedSessionStore, 1: list<Message>}
     */
    private function oldSession(): array
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('old', 'p', 'm');
        $rows = [];
        for ($i = 0; $i < 9; $i++) {
            $rows[] = Message::assistant("reply {$i} é \u{2028} </tag>", 1)->withStepId('s_a_' . $i);
        }
        $rows[] = Message::toolRunning(new ToolCall('Bash', ['command' => 'ls'], 'c1'), 1)
            ->withToolResults([new ToolResult('Bash', 'out', null, 'c1')]);
        $hidden = array_map(static fn (Message $m): Message => $m->withUiOnly(), $rows);
        $named = [];
        foreach ($hidden as $i => $row) {
            $named[] = $row->withIdentity('m_old_' . ($i + 1), $i + 1);
        }
        // An empty object: decoded loosely it would come back as a list.
        $loose = ['role' => 'user', 'content' => 'loose', 'opts' => new \stdClass(), 'uiOnly' => true];
        self::writeOldCheckpoint($store, 'old', 0, [...$rows, $loose], ['inputBuffer' => 'a', 'empty' => new \stdClass()], self::ledger(300));
        self::writeOldCheckpoint($store, 'old', 1, [...$rows, ['role' => 'user', 'content' => 'odd', 'uiOnly' => 'maybe']], ['inputBuffer' => 'b'], self::ledger(310));
        self::writeOldCheckpoint($store, 'old', 2, $hidden, [], self::ledger(3));
        self::writeOldTranscript($store, 'old', $named);
        self::storeOldBodies($store, 'old', [Message::user('nobody names me', 1), Message::user('nor me', 1)]);

        return [$store, $named];
    }

    private static function ledger(int $entries): string
    {
        $refs = [];
        for ($i = 0; $i < $entries; $i++) {
            $refs['call-' . $i . str_repeat('x', 40)] = $i;
        }

        return EnhancedSessionStore::encodeJson(['prunes' => [], 'refs' => $refs, 'nextRef' => $entries]);
    }

    /** @return array<string, mixed> everything a reader can get out of the session */
    private static function read(EnhancedSessionStore $store, string $sessionId): array
    {
        return [
            'checkpoints' => array_map(static fn (array $c): mixed => $c['state_data'], $store->listCheckpoints($sessionId)),
            'transcript' => $store->loadTranscript($sessionId),
        ];
    }

    private static function bodies(EnhancedSessionStore $store): int
    {
        return (int) $store->pdo()->query("SELECT COUNT(*) FROM checkpoint_blobs WHERE session_id = 'old'")->fetchColumn();
    }

    public function testPackingKeepsOneBodyPerMessageAndEverythingReadable(): void
    {
        [$store] = $this->oldSession();
        self::assertSame(34, self::bodies($store));
        $before = self::read($store, 'old');
        self::assertCount(3, $before['checkpoints']);
        $census = CheckpointPacker::new($store->pdo())->census();
        self::assertSame(22, $census['count']);

        self::assertSame($census['count'], $store->packSession('old'), 'what the census counts is what goes');

        self::assertSame(12, self::bodies($store));
        self::assertSame(['count' => 0, 'bytes' => 0], CheckpointPacker::new($store->pdo())->census());
        foreach ([$store, new EnhancedSessionStore($this->dbPath)] as $reader) {
            self::assertEquals($before, self::read($reader, 'old'));
        }
        self::assertStringContainsString('"empty":{}', (string) $store->pdo()->query('SELECT state_data FROM checkpoints WHERE "index" = 0')->fetchColumn());
        self::assertSame(1, (int) $store->pdo()->query("SELECT COUNT(*) FROM checkpoint_blobs WHERE payload LIKE '%\"opts\":{}%'")->fetchColumn());

        self::assertSame(0, $store->packSession('old'), 'a second run finds nothing to do');
        self::assertEquals($before, self::read($store, 'old'));
    }

    public function testAPackedSessionBranchesRewindsAndSavesOn(): void
    {
        [$store, $named] = $this->oldSession();
        $before = self::read($store, 'old');
        $store->packSession('old');

        self::assertEquals($before, self::read($store, $store->forkSession('old')));

        $other = new EnhancedSessionStore($this->dbPath);
        $opened = $other->loadTranscriptMessages('old', TranscriptStore::reviveRow(...));
        self::assertSame(json_encode($named), json_encode($opened));
        $other->saveTranscript('old', [...$opened, Message::user('next', 1)]);
        self::assertSame(13, self::bodies($store), 'the next save adds the next row only');

        self::assertNotNull($other->restoreCheckpoint('old', 1));
        self::assertSame(
            OlderBuildGuard::marked(self::ledger(310)),
            (string) $other->pdo()->query("SELECT ledger_json FROM context_ledgers WHERE session_id = 'old'")->fetchColumn(),
            'the ledger comes back byte for byte',
        );
    }

    /** A process that has the session open while it is packed goes on from the packed rows. */
    public function testASessionOpenElsewhereSurvivesThePacking(): void
    {
        [$store] = $this->oldSession();
        $live = new EnhancedSessionStore($this->dbPath);
        $opened = $live->loadTranscriptMessages('old', TranscriptStore::reviveRow(...));

        $store->packSession('old');
        $history = [...$opened, Message::user('typed meanwhile', 1)];
        $index = $live->saveCheckpoint('old', ['messages' => $history]);
        $live->saveTranscript('old', $history);

        $reader = new EnhancedSessionStore($this->dbPath);
        self::assertEquals(json_decode((string) json_encode($history), true), $reader->checkpoint('old', $index)['messages'] ?? null);
        self::assertCount(11, $reader->loadTranscript('old') ?? []);
    }

    /** A list that names a missing body cannot be read, and is not made to look as if it could. */
    public function testAnUnreadableCheckpointStaysUnreadable(): void
    {
        [$store] = $this->oldSession();
        $store->pdo()->exec('DELETE FROM checkpoint_blobs WHERE id = (SELECT MIN(id) FROM checkpoint_blobs)');
        self::assertNull($store->checkpoint('old', 0));
        $hidden = $store->checkpoint('old', 2);
        self::assertNotNull($hidden);

        $store->packSession('old');

        self::assertNull($store->checkpoint('old', 0));
        self::assertEquals($hidden, $store->checkpoint('old', 2));
    }
}

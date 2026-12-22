<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\RowFlags;

/**
 * A row's flags and identity are stored beside its body, so a row that is
 * only marked — hidden from the model by a compaction, given its step or its
 * id — is still the same stored message. What is read back is exactly what
 * was saved, from envelopes of either version.
 */
final class RowFlagsTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/cc_row_flags_' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            @unlink($this->dbPath . $suffix);
        }
    }

    /** @return list<mixed> rows that between them use every flag, alone and in runs */
    private static function rows(): array
    {
        return [
            Message::user('plain', 1),
            Message::notice('app row', 1),
            Message::notice('app row 2', 1)->withIdentity('m_s_9', 9),
            Message::user('q', 1)->withIdentity('m_s_10', 10),
            Message::assistant('step', 1)->withStepId('s_a_1')->withUserVisible(false)->withIdentity('m_s_11', 11),
            Message::assistant('step more', 1)->withStepId('s_a_1')->withUiOnly()->withIdentity('m_s_13', 13),
            Message::assistant('next step', 1)->withStepId('s_a_2'),
            ['role' => 'user', 'content' => 'array row', 'id' => 'odd', 'ref' => 4],
            ['role' => 'user', 'content' => 'id only', 'id' => 'just-an-id'],
            ['role' => 'user', 'content' => 'ref only', 'ref' => 7],
            ['role' => 'user', 'content' => 'foreign flag', 'uiOnly' => 'yes', 'id' => 12],
            'not a row',
            Message::assistant('later step', 1)->withStepId('s_a_4'),
            Message::assistant('far step', 1)->withStepId('s_a_44'),
            Message::assistant('back a step', 1)->withStepId('s_a_3'),
            Message::assistant('no number', 1)->withStepId('live'),
            Message::assistant('no number again', 1)->withStepId('live'),
            Message::assistant('padded', 1)->withStepId('s_a_07'),
            Message::assistant('padded next', 1)->withStepId('s_a_8'),
            ['role' => 'user', 'content' => 'leading zero', 'id' => 'm_s_008', 'ref' => 8],
        ];
    }

    /** @param list<mixed> $rows */
    private static function decoded(array $rows): array
    {
        return json_decode((string) json_encode($rows), true);
    }

    private function envelope(EnhancedSessionStore $store, string $table, string $sessionId): array
    {
        $stmt = $store->pdo()->prepare("SELECT state_data FROM {$table} WHERE session_id = ?");
        $stmt->execute([$sessionId]);

        return json_decode((string) $stmt->fetchColumn(), true);
    }

    public function testEveryRowComesBackFromItsBodyAndItsFlags(): void
    {
        $rows = self::rows();
        $flags = RowFlags::new();
        foreach ($rows as $row) {
            $flags->append($row);
        }
        $bodies = self::decoded(array_map(RowFlags::bodyOf(...), $rows));
        $stored = RowFlags::fromEncoded(json_decode((string) json_encode($flags->encoded()), true), \count($rows));

        self::assertNotNull($stored);
        self::assertEquals(self::decoded($rows), $stored->apply($bodies));
        self::assertArrayNotHasKey('uiOnly', $bodies[1], 'the body itself is unmarked');
        self::assertSame(12, $bodies[10]['id'], 'a row that cannot be split is stored whole');
    }

    public function testCuttingBackAndAppendingEqualsAFreshRecord(): void
    {
        $rows = self::rows();
        for ($cut = 0; $cut <= \count($rows); $cut++) {
            $edited = RowFlags::new();
            foreach ($rows as $row) {
                $edited->append($row);
            }
            $edited->truncate($cut);
            $fresh = RowFlags::new();
            foreach (\array_slice($rows, 0, $cut) as $row) {
                $fresh->append($row);
            }
            self::assertSame($fresh->encoded(), $edited->encoded(), "cut at {$cut}");
            foreach (array_reverse($rows) as $row) {
                $edited->append($row);
                $fresh->append($row);
            }
            self::assertSame($fresh->encoded(), $edited->encoded(), "extended from {$cut}");
        }
    }

    /** A long history numbered in order is one run, so an envelope does not repeat 30,000 ids. */
    public function testConsecutiveIdentitiesAreOneRun(): void
    {
        $flags = RowFlags::new();
        for ($i = 1; $i <= 1000; $i++) {
            $flags->append(Message::user("m{$i}", 1)->withIdentity("m_s_{$i}", $i));
        }

        self::assertSame(['identities' => [[0, 1000, 'm_s_', 1]]], $flags->encoded());
    }

    /** Nor does it spell out the id of every step. */
    public function testTheStepsOfATurnAreOneRun(): void
    {
        $flags = RowFlags::new();
        foreach ([1, 1, 1, 2, 2, 4] as $n) {
            $flags->append(Message::assistant('x', 1)->withStepId("s_ab12cd34_{$n}"));
        }

        self::assertSame(['steps' => [[0, 6, 's_ab12cd34_', 1, '000102']]], $flags->encoded());
    }

    public function testFlagsThatDoNotFitTheListAreRefused(): void
    {
        foreach ([
            ['uiOnly' => [[0, 1_000_000_000]]],
            ['uiOnly' => [[-1, 1]]],
            ['steps' => [[0, 1, 5]]],
            ['steps' => [[0, 2, 's_', 1, '0']]],
            ['steps' => [[0, 2, 's_', 1, '0x']]],
            ['ids' => [[3, 'x']]],
            ['unknown' => [[0, 1]]],
            ['uiOnly' => 'all'],
        ] as $encoded) {
            self::assertNull(RowFlags::fromEncoded($encoded, 3), (string) json_encode($encoded));
        }
    }

    public function testMarkingSavedRowsStoresNoBodyAgain(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        $store->createSession('s1', 'p', 'm');
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = Message::assistant("reply {$i}", 1);
        }
        $store->saveTranscript('s1', $rows);
        $store->saveCheckpoint('s1', ['messages' => $rows]);

        $marked = array_map(static fn (Message $m): Message => $m->withUiOnly()->withStepId('s_a_1'), $rows);
        $store->saveTranscript('s1', $marked);
        $store->saveCheckpoint('s1', ['messages' => $marked]);

        self::assertSame(100, (int) $store->pdo()->query('SELECT COUNT(*) FROM checkpoint_blobs')->fetchColumn());
        self::assertSame([null, true], [
            $store->checkpoint('s1', 0)['messages'][5]['uiOnly'] ?? null,
            $store->checkpoint('s1', 1)['messages'][5]['uiOnly'] ?? null,
        ], 'each checkpoint keeps the marks of its own time');
        self::assertSame('s_a_1', $store->loadTranscript('s1')[99]['stepId'] ?? null);
    }

    /**
     * Rows as every earlier version wrote them — whole bodies, a version 1
     * envelope — read back the same as new ones, through a resume, a rewind
     * and a branch, and new saves go on from them.
     */
    public function testEnvelopesWrittenBeforeTheSplitReadTheSame(): void
    {
        $messages = array_values(array_filter(self::rows(), static fn (mixed $r): bool => $r instanceof Message));
        $store = new EnhancedSessionStore($this->dbPath);
        foreach (['old', 'new'] as $id) {
            $store->createSession($id, 'p', 'm');
        }
        $ids = [];
        $insert = $store->pdo()->prepare('INSERT INTO checkpoint_blobs (session_id, hash, payload) VALUES (?, ?, ?)');
        foreach ($messages as $message) {
            $payload = (string) json_encode($message);
            $insert->execute(['old', hash('sha256', $payload), $payload]);
            $ids[] = (int) $store->pdo()->lastInsertId();
        }
        $identities = [];
        foreach ($messages as $i => $message) {
            if ($message->id === null) {
                $identities[$i] = ['m_s_' . (20 + $i), 20 + $i];
            }
        }
        $v1 = static fn (array $state): string => (string) json_encode(['__cpv' => 1, '__cpm' => $ids, '__cps' => $state]);
        $store->pdo()->prepare('INSERT INTO checkpoints (session_id, "index", state_data, created_at) VALUES (?, 0, ?, ?)')
            ->execute(['old', $v1(['messages' => null, 'inputBuffer' => 'x']), '2026-01-01 00:00:00']);
        $store->pdo()->prepare('INSERT INTO session_transcripts (session_id, state_data) VALUES (?, ?)')
            ->execute(['old', $v1(['v' => 2, 'nextRef' => 60, 'identities' => $identities, 'messages' => null])]);

        $store->saveCheckpoint('new', ['messages' => $messages, 'inputBuffer' => 'x']);
        self::assertSame(2, $this->envelope($store, 'checkpoints', 'new')['__cpv']);
        self::assertEquals($store->checkpoint('new', 0), $store->checkpoint('old', 0));

        $branch = $store->forkSession('old');
        self::assertEquals($store->checkpoint('old', 0), $store->checkpoint($branch, 0));
        self::assertEquals($store->loadTranscript('old'), $store->loadTranscript($branch));
        $newBranch = $store->forkSession('new');
        self::assertEquals($store->checkpoint('new', 0), $store->checkpoint($newBranch, 0));

        // The stored bodies carry flags of their own; a row whose marks have
        // changed since still reuses them and reads back with the new marks.
        $reader = new EnhancedSessionStore($this->dbPath);
        $opened = $reader->loadTranscriptMessages('old', TranscriptStore::reviveRow(...));
        self::assertSame([$opened[1]->uiOnly, $opened[4]->stepId, $opened[4]->userVisible, $opened[0]->id], [true, 's_a_1', false, 'm_s_20']);
        $saved = [...$opened, Message::user('new', 1)];
        $reader->saveTranscript('old', $saved);
        $reader->saveCheckpoint('old', ['messages' => $saved]);
        self::assertSame(\count($messages) + 1, (int) $store->pdo()->query("SELECT COUNT(*) FROM checkpoint_blobs WHERE session_id = 'old'")->fetchColumn());
        $again = (new EnhancedSessionStore($this->dbPath))->loadTranscriptMessages('old', TranscriptStore::reviveRow(...));
        foreach ($opened as $i => $message) {
            self::assertSame(json_encode($message), json_encode($again[$i]), "row {$i}");
        }

        self::assertNotNull($reader->restoreCheckpoint('old', 0));
        self::assertCount(\count($messages), $reader->loadTranscript('old') === null ? [] : \array_slice($reader->loadTranscript('old'), 0, \count($messages)));
        self::assertEquals(self::decoded($opened), self::decoded(\array_slice($again, 0, \count($opened))));
    }

    /** A session of nothing but app-written rows still counts as empty when their marks are beside the bodies. */
    public function testASessionOfNoticesOnlyIsStillPrunedAsEmpty(): void
    {
        $store = new EnhancedSessionStore($this->dbPath);
        foreach (['notices', 'talked'] as $id) {
            $store->createSession($id, 'p', 'm');
        }
        $notices = (new Chat())->withLaunchNotices(['a', 'b'])->history;
        $store->saveTranscript('notices', $notices);
        $store->saveTranscript('talked', [...$notices, Message::user('hello', 1)]);
        self::assertSame(2, $this->envelope($store, 'session_transcripts', 'notices')['__cpv']);

        $store->pdo()->exec("UPDATE sessions SET created_at = '2020-01-01 00:00:00', updated_at = '2020-01-01 00:00:00'");
        $store->pruneEmptySessions();

        self::assertNull($store->session('notices'));
        self::assertNotNull($store->session('talked'));
    }
}

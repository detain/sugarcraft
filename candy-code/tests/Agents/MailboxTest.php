<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Mailbox;
use SugarCraft\Code\Agents\TeamMessage;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;
use SugarCraft\Code\Tests\Support\SlicesDeclaredMethodsTrait;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * Tests for Mailbox — append-only JSON-lines inter-teammate messaging.
 */
final class MailboxTest extends TestCase
{
    use ReapsForkedChildrenTrait;
    use SlicesDeclaredMethodsTrait;

    private string $basePath;

    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/mailbox_test_' . uniqid((string) getmypid(), true);
    }

    protected function tearDown(): void
    {
        // FIRST: the forked sender below writes into $this->basePath, and an
        // abort at the per-test time limit reaches only this process
        // (pcntl_alarm() is not inherited across fork()). Reaping before the
        // delete keeps a survivor from writing into a tree that is going away.
        $this->reapTrackedForkedChildren();

        $this->recursiveDelete($this->basePath);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostileIds(): array
    {
        return ['traversal' => ['../escape'], 'dotdot' => ['..'], 'slash' => ['a/b'], 'empty' => [''], 'nul' => ["a\0b"], 'absolute' => ['/etc']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileIds')]
    public function testHostileIdsAreRefusedOnEveryEntryPointAndTouchNothing(string $id): void
    {
        $mailbox = new Mailbox($this->basePath);
        $msg = new TeamMessage('m1', 'a', 'b', 'idle', [], new \DateTimeImmutable());
        $calls = [
            static fn () => $mailbox->send('a', $id, $msg),
            static fn () => $mailbox->markRead($id, 'm1'),
            static fn () => iterator_to_array($mailbox->receive($id)),
            static fn () => $mailbox->peek($id),
            static fn () => $mailbox->unreadCount($id),
            static fn () => $mailbox->inboxSize($id),
        ];
        foreach ($calls as $n => $call) {
            try {
                $call();
                $this->fail("entry point #{$n} accepted hostile id");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertDirectoryDoesNotExist($this->basePath);
        $this->assertFileDoesNotExist(dirname($this->basePath) . '/escape');
    }

    public function testMarkReadRefusesAMultiLineMessageId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Mailbox($this->basePath))->markRead('teammate-b', "m1\nm2");
    }

    // -------------------------------------------------------------------------
    // send
    // -------------------------------------------------------------------------

    /**
     * Roadmap P-D1: a mailbox holds what the user told a sub-agent, so it is
     * owner-only — the directory 0700 and its files 0600, whatever the umask.
     */
    public function testInboxesAreOwnerOnlyAndSizedWithoutAScan(): void
    {
        $mailbox = new Mailbox($this->basePath);
        $this->assertSame(0, $mailbox->inboxSize('teammate-b'), 'no inbox, no bytes');

        $previous = umask(0o022);
        try {
            $mailbox->send('teammate-a', 'teammate-b', new TeamMessage('msg-1', 'teammate-a', 'teammate-b', 'idle', [], new \DateTimeImmutable()));
            $mailbox->markRead('teammate-b', 'msg-1');
            $restored = umask();
        } finally {
            umask($previous);
        }

        $dir = $this->basePath . '/teammate-b';
        HostFs::assertModeBits(0o700, $dir);
        foreach (['inbox.jsonl', 'inbox.jsonl.read_markers'] as $file) {
            HostFs::assertModeBits(0o600, $dir . '/' . $file, $file);
        }
        clearstatcache();
        $this->assertSame(filesize($dir . '/inbox.jsonl'), $mailbox->inboxSize('teammate-b'));
        $this->assertSame(0o022, $restored, 'the process umask is restored after each write');
    }

    public function testSendMessageAppearsInRecipientInbox(): void
    {
        $mailbox = new Mailbox($this->basePath);

        $message = new TeamMessage(
            id: 'msg-1',
            fromTeammateId: 'teammate-a',
            toTeammateId: 'teammate-b',
            type: 'task_result',
            payload: ['task_id' => 'task-42', 'result' => 'done'],
            sentAt: new \DateTimeImmutable('2026-01-01T10:00:00Z'),
        );

        $mailbox->send('teammate-a', 'teammate-b', $message);

        // Verify inbox file was created
        $inboxPath = $this->basePath . '/teammate-b/inbox.jsonl';
        $this->assertFileExists($inboxPath);

        // Verify content
        $content = file_get_contents($inboxPath);
        $data = json_decode(trim($content), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('msg-1', $data['id']);
        $this->assertSame('teammate-a', $data['fromTeammateId']);
        $this->assertSame('teammate-b', $data['toTeammateId']);
        $this->assertSame('task_result', $data['type']);
        $this->assertSame(['task_id' => 'task-42', 'result' => 'done'], $data['payload']);
    }

    public function testSendMessageCreatesDirectoryForNewRecipient(): void
    {
        $mailbox = new Mailbox($this->basePath);

        $message = new TeamMessage(
            id: 'msg-new',
            fromTeammateId: 'lead',
            toTeammateId: 'newcomer',
            type: 'task_assigned',
            payload: ['task_id' => 'task-1'],
            sentAt: new \DateTimeImmutable(),
        );

        $mailbox->send('lead', 'newcomer', $message);

        $inboxPath = $this->basePath . '/newcomer/inbox.jsonl';
        $this->assertFileExists($inboxPath);

        $content = file_get_contents($inboxPath);
        $data = json_decode(trim($content), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('msg-new', $data['id']);
    }

    // -------------------------------------------------------------------------
    // receive
    // -------------------------------------------------------------------------

    public function testReceiveMessageYieldsFromInbox(): void
    {
        $mailbox = new Mailbox($this->basePath);

        // Pre-populate inbox directly to test receive in isolation
        $inboxPath = $this->basePath . '/teammate-b/inbox.jsonl';
        mkdir(dirname($inboxPath), 0755, true);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-1',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-b',
            'type' => 'task_result',
            'payload' => ['task_id' => 'task-42'],
            'sentAt' => '2026-01-01T10:00:00+00:00',
            'read' => false,
        ]) . "\n");
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-2',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-b',
            'type' => 'task_result',
            'payload' => ['task_id' => 'task-43'],
            'sentAt' => '2026-01-01T11:00:00+00:00',
            'read' => false,
        ]) . "\n", FILE_APPEND);

        $messages = iterator_to_array($mailbox->receive('teammate-b'));

        $this->assertCount(2, $messages);
        $this->assertSame('msg-1', $messages[0]->id);
        $this->assertSame('msg-2', $messages[1]->id);
        $this->assertSame('teammate-a', $messages[0]->fromTeammateId);
        $this->assertSame('task_result', $messages[0]->type);
        $this->assertFalse($messages[0]->read);
    }

    public function testReceiveMessageYieldsEmptyWhenInboxDoesNotExist(): void
    {
        $mailbox = new Mailbox($this->basePath);

        $messages = iterator_to_array($mailbox->receive('nonexistent'));

        $this->assertCount(0, $messages);
    }

    public function testReceiveMessageSkipsMalformedLines(): void
    {
        $mailbox = new Mailbox($this->basePath);

        // Pre-populate inbox with a malformed line in the middle
        $inboxPath = $this->basePath . '/teammate-c/inbox.jsonl';
        mkdir(dirname($inboxPath), 0755, true);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-good-1',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-c',
            'type' => 'idle',
            'payload' => [],
            'sentAt' => '2026-01-01T10:00:00+00:00',
            'read' => false,
        ]) . "\n");
        file_put_contents($inboxPath, "NOT VALID JSON\n", FILE_APPEND);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-good-2',
            'fromTeammateId' => 'teammate-b',
            'toTeammateId' => 'teammate-c',
            'type' => 'error',
            'payload' => ['error' => 'boom'],
            'sentAt' => '2026-01-01T12:00:00+00:00',
            'read' => false,
        ]) . "\n", FILE_APPEND);

        $messages = iterator_to_array($mailbox->receive('teammate-c'));

        $this->assertCount(2, $messages);
        $this->assertSame('msg-good-1', $messages[0]->id);
        $this->assertSame('msg-good-2', $messages[1]->id);
    }

    /**
     * Audit M1: these lines ALL decode as valid JSON but are not messages.
     * Pre-fix, string-offset access on a scalar (or `TeamMessage(id: null,…)`)
     * threw a TypeError that `catch (\Exception)` never saw — one such line
     * killed every teammate's processing for the session's remaining life.
     *
     * @return array<string, array{0: string}>
     */
    public static function decodableNonMessageLines(): array
    {
        return [
            'integer' => ['123'],
            'string' => ['"abc"'],
            'null' => ['null'],
            'empty-list' => ['[]'],
            'scalar-typed-object' => ['{"id": 7, "fromTeammateId": "a", "toTeammateId": "b", "type": "idle", "payload": [], "sentAt": "2026-01-01T10:00:00+00:00"}'],
            'missing-fields' => ['{"id": "x"}'],
            'null-payload' => ['{"id": "x", "fromTeammateId": "a", "toTeammateId": "b", "type": "idle", "payload": null, "sentAt": "2026-01-01T10:00:00+00:00"}'],
            'garbage-sentAt' => ['{"id": "x", "fromTeammateId": "a", "toTeammateId": "b", "type": "idle", "payload": [], "sentAt": "not-a-date"}'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('decodableNonMessageLines')]
    public function testReceiveSkipsDecodableWrongShapeLinesWithoutCrashing(string $badLine): void
    {
        $mailbox = new Mailbox($this->basePath);
        $inboxPath = $this->basePath . '/teammate-m1/inbox.jsonl';
        mkdir(dirname($inboxPath), 0750, true);

        $good = static fn(string $id): string => json_encode([
            'id' => $id,
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-m1',
            'type' => 'idle',
            'payload' => [],
            'sentAt' => '2026-01-01T10:00:00+00:00',
            'read' => false,
        ]);

        file_put_contents($inboxPath, $good('m1-before') . "\n" . $badLine . "\n" . $good('m1-after') . "\n");

        // generator->current() would throw pre-fix on seeking past the bad line.
        $messages = iterator_to_array($mailbox->receive('teammate-m1'));

        $this->assertCount(2, $messages);
        $this->assertSame(['m1-before', 'm1-after'], array_map(static fn($m): string => $m->id, $messages));
    }

    // -------------------------------------------------------------------------
    // peek
    // -------------------------------------------------------------------------

    public function testPeekUnreadReturnsMessagesWithoutMarkingRead(): void
    {
        $mailbox = new Mailbox($this->basePath);

        // Pre-populate inbox
        $inboxPath = $this->basePath . '/teammate-d/inbox.jsonl';
        mkdir(dirname($inboxPath), 0755, true);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-peek-1',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-d',
            'type' => 'task_assigned',
            'payload' => [],
            'sentAt' => '2026-01-01T10:00:00+00:00',
            'read' => false,
        ]) . "\n");
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-peek-2',
            'fromTeammateId' => 'teammate-b',
            'toTeammateId' => 'teammate-d',
            'type' => 'task_assigned',
            'payload' => [],
            'sentAt' => '2026-01-01T11:00:00+00:00',
            'read' => false,
        ]) . "\n", FILE_APPEND);

        $messages = $mailbox->peek('teammate-d');

        $this->assertCount(2, $messages);
        $this->assertFalse($messages[0]->read);
        $this->assertFalse($messages[1]->read);

        // Verify messages are still unread in the file
        $stillUnread = $mailbox->unreadCount('teammate-d');
        $this->assertSame(2, $stillUnread);
    }

    // -------------------------------------------------------------------------
    // markRead
    // -------------------------------------------------------------------------

    public function testMarkReadMessageMarkedAsRead(): void
    {
        $mailbox = new Mailbox($this->basePath);

        // Pre-populate inbox
        $inboxPath = $this->basePath . '/teammate-e/inbox.jsonl';
        mkdir(dirname($inboxPath), 0755, true);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-read-1',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-e',
            'type' => 'task_result',
            'payload' => [],
            'sentAt' => '2026-01-01T10:00:00+00:00',
            'read' => false,
        ]) . "\n");
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-read-2',
            'fromTeammateId' => 'teammate-b',
            'toTeammateId' => 'teammate-e',
            'type' => 'task_result',
            'payload' => [],
            'sentAt' => '2026-01-01T11:00:00+00:00',
            'read' => false,
        ]) . "\n", FILE_APPEND);

        $mailbox->markRead('teammate-e', 'msg-read-1');

        // Verify unread count decreased
        $this->assertSame(1, $mailbox->unreadCount('teammate-e'));

        // Verify correct message is marked read
        $messages = $mailbox->peek('teammate-e');
        $this->assertTrue($messages[0]->read);
        $this->assertFalse($messages[1]->read);
    }

    public function testMarkReadNoOpWhenMessageNotFound(): void
    {
        $mailbox = new Mailbox($this->basePath);

        // Pre-populate with one message
        $inboxPath = $this->basePath . '/teammate-f/inbox.jsonl';
        mkdir(dirname($inboxPath), 0755, true);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-actual',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-f',
            'type' => 'idle',
            'payload' => [],
            'sentAt' => '2026-01-01T10:00:00+00:00',
            'read' => false,
        ]) . "\n");

        // Try to mark a non-existent message as read
        $mailbox->markRead('teammate-f', 'msg-does-not-exist');

        // Original message should still be unread
        $this->assertSame(1, $mailbox->unreadCount('teammate-f'));
    }

    // -------------------------------------------------------------------------
    // getUnreadCount
    // -------------------------------------------------------------------------

    public function testGetUnreadCountReturnsCorrectCount(): void
    {
        $mailbox = new Mailbox($this->basePath);

        // Pre-populate with 3 messages, 1 already read
        $inboxPath = $this->basePath . '/teammate-g/inbox.jsonl';
        mkdir(dirname($inboxPath), 0755, true);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-unread-1',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-g',
            'type' => 'idle',
            'payload' => [],
            'sentAt' => '2026-01-01T10:00:00+00:00',
            'read' => false,
        ]) . "\n");
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-read',
            'fromTeammateId' => 'teammate-a',
            'toTeammateId' => 'teammate-g',
            'type' => 'idle',
            'payload' => [],
            'sentAt' => '2026-01-01T11:00:00+00:00',
            'read' => true,
        ]) . "\n", FILE_APPEND);
        file_put_contents($inboxPath, json_encode([
            'id' => 'msg-unread-2',
            'fromTeammateId' => 'teammate-b',
            'toTeammateId' => 'teammate-g',
            'type' => 'error',
            'payload' => [],
            'sentAt' => '2026-01-01T12:00:00+00:00',
            'read' => false,
        ]) . "\n", FILE_APPEND);

        $this->assertSame(2, $mailbox->unreadCount('teammate-g'));
    }

    public function testGetUnreadCountReturnsZeroWhenInboxEmpty(): void
    {
        $mailbox = new Mailbox($this->basePath);

        $this->assertSame(0, $mailbox->unreadCount('empty-inbox'));
    }

    // -------------------------------------------------------------------------
    // read-marker parsing (cc-120: incremental tail, shared lock, rebuild on shrink)
    // -------------------------------------------------------------------------

    public function testMarkerStateStaysCorrectAsTheMarkerFileGrowsAcrossPasses(): void
    {
        $mailbox = new Mailbox($this->basePath);
        $this->seedInboxLines('teammate-inc', ['i1', 'i2', 'i3']);

        $mailbox->markRead('teammate-inc', 'i1');
        $this->assertSame(['i1'], $this->readMarkerIds($mailbox, 'teammate-inc'));

        $mailbox->markRead('teammate-inc', 'i2');
        $this->assertSame(['i1', 'i2'], $this->readMarkerIds($mailbox, 'teammate-inc'));

        // A duplicate marker (re-delivery, retried settle) must stay idempotent
        // through the tail cache — the same id arriving again re-adds nothing.
        $mailbox->markRead('teammate-inc', 'i1');
        $this->assertSame(['i1', 'i2'], $this->readMarkerIds($mailbox, 'teammate-inc'));

        $mailbox->markRead('teammate-inc', 'i3');
        $this->assertSame(['i1', 'i2', 'i3'], $this->readMarkerIds($mailbox, 'teammate-inc'));
        $this->assertSame(0, $mailbox->unreadCount('teammate-inc'));
    }

    public function testAReplacedSmallerMarkerFileIsRebuiltNotTailed(): void
    {
        $mailbox = new Mailbox($this->basePath);
        $this->seedInboxLines('teammate-shrink', ['s1', 's2']);
        $markersPath = $this->basePath . '/teammate-shrink/inbox.jsonl.read_markers';

        $mailbox->markRead('teammate-shrink', 's1');
        $mailbox->markRead('teammate-shrink', 's2');
        $this->assertSame(['s1', 's2'], $this->readMarkerIds($mailbox, 'teammate-shrink'));

        // Rotation stands-in: the file is now SHORTER than the consumed offset.
        // A cache that only tailed would keep serving the stale s1 marker —
        // the shrink check must discard and rebuild from byte 0.
        file_put_contents($markersPath, "s2\n");
        $this->assertSame(['s2'], $this->readMarkerIds($mailbox, 'teammate-shrink'));
        $this->assertSame(1, $mailbox->unreadCount('teammate-shrink'));
    }

    public function testATornTrailingMarkerIsOnlyCountedOnceItsLineCompletes(): void
    {
        $mailbox = new Mailbox($this->basePath);
        $this->seedInboxLines('teammate-torn', ['t1', 't2']);
        $markersPath = $this->basePath . '/teammate-torn/inbox.jsonl.read_markers';

        // The torn tail is what a writer crashing mid-append leaves behind.
        // Consuming it (the pre-fix fgets loop did) would mark an id read
        // that was never fully written — t2 is only trusted after its newline.
        file_put_contents($markersPath, "t1\nt2");
        $this->assertSame(['t1'], $this->readMarkerIds($mailbox, 'teammate-torn'));

        file_put_contents($markersPath, "\n", FILE_APPEND);
        $this->assertSame(['t1', 't2'], $this->readMarkerIds($mailbox, 'teammate-torn'));
    }

    public function testTheMarkerLoadConsumesOnlyAppendedBytesUnderASharedLock(): void
    {
        $source = file(__DIR__ . '/../../src/Agents/Mailbox.php');
        // Census law: name the file whose line numbers the slice reads.
        self::assertSame((string) realpath(__DIR__ . '/../../src/Agents/Mailbox.php'), (new \ReflectionMethod(Mailbox::class, 'loadReadMarkers'))->getFileName(), 'the sliced lines come from a different file than the source array');
        $method = new \ReflectionMethod(Mailbox::class, 'loadReadMarkers');
        $body = self::declaredSlice($source, 'loadReadMarkers', $method->getStartLine(), $method->getEndLine());

        // Structural floor of cc-120: steady-state passes must tail from the
        // cached offset under LOCK_SH and stop at the last newline. Re-wiring
        // this back to an unguarded whole-file fgets scan — the shape that
        // cost O(all-markers-ever) per receive() — reddens here first.
        foreach (["fseek(\$handle, \$entry['offset'])", 'LOCK_SH', 'strrpos($tail, "' . '\n' . '")'] as $needle) {
            $this->assertStringContainsString($needle, $body, 'loadReadMarkers lost ' . $needle);
        }
        $this->assertStringNotContainsString('fgets(', $body, 'loadReadMarkers regressed to a full-file fgets scan');
    }

    /**
     * Seed a teammate inbox with one well-formed JSON line per id.
     *
     * @param list<string> $ids
     */
    private function seedInboxLines(string $teammateId, array $ids): void
    {
        $inboxPath = $this->basePath . '/' . $teammateId . '/inbox.jsonl';
        mkdir(dirname($inboxPath), 0755, true);
        foreach ($ids as $id) {
            file_put_contents($inboxPath, json_encode([
                'id' => $id,
                'fromTeammateId' => 'teammate-a',
                'toTeammateId' => $teammateId,
                'type' => 'idle',
                'payload' => [],
                'sentAt' => '2026-01-01T10:00:00+00:00',
                'read' => false,
            ]) . "\n", FILE_APPEND);
        }
    }

    /**
     * Ids receive() currently reports as read, in inbox order — the observable
     * face of the marker cache.
     *
     * @return list<string>
     */
    private function readMarkerIds(Mailbox $mailbox, string $teammateId): array
    {
        $read = [];
        foreach ($mailbox->receive($teammateId) as $message) {
            if ($message->read) {
                $read[] = $message->id;
            }
        }

        return $read;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Recursively delete a directory and its contents.
     */
    private function recursiveDelete(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }

        if (is_dir($path)) {
            $items = array_diff(scandir($path), ['.', '..']);
            foreach ($items as $item) {
                $this->recursiveDelete($path . '/' . $item);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
}

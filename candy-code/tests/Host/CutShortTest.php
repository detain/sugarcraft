<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Commands\BangShell;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Host\CutShort;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Session\SessionLock;

/**
 * A killed process leaves a message nobody answers and a `!` command whose
 * output never comes. Opening the session says so, once, and says it of
 * nothing else.
 */
final class CutShortTest extends TestCase
{
    private string $dir;

    private EnhancedSessionStore $store;

    private string $child = 'none';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy-cut-short-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        $this->store->createSession('s', 'p', 'm');
    }

    protected function tearDown(): void
    {
        unset($this->store);
        $locks = $this->dir . '/' . SessionLock::DIRECTORY;
        foreach (['s', $this->child] as $session) {
            @unlink(SessionLock::pathFor($locks, $session));
        }
        @rmdir($locks);
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->dir . '/session.db' . $suffix);
        }
        self::assertTrue(@rmdir($this->dir), 'nothing is left behind');
    }

    public function testACommandThatWasKilledIsNamedOnceAndForGood(): void
    {
        $this->saved([self::said('hello'), Message::assistant('hi'), self::running('make all')]);

        $opened = $this->opened();
        self::assertCount(4, $opened);
        self::assertStringContainsString('make all', $opened[2]->content);
        self::assertStringContainsString('command above was cut off', $opened[3]->content);
        self::assertSame(Role::System, $opened[3]->role);
        self::assertTrue($opened[3]->uiOnly, 'the model is not told');
        self::assertTrue(CutShort::ends($opened));

        TranscriptStore::new($this->store)->save('s', $opened);
        self::assertCount(4, $this->opened(), 'not named a second time');

        TranscriptStore::new($this->store)->save('s', [...$opened, self::said('go on'), Message::assistant('ok')]);
        self::assertCount(6, $this->opened());
        self::assertFalse(CutShort::ends($this->opened()));
    }

    public function testReadingNamesNothing(): void
    {
        $this->saved([self::running('make all')]);
        self::assertCount(1, TranscriptStore::new($this->store)->load('s'), 'a one-off read may be of a session at work');
    }

    /** @param \Closure(self): void $recorded what the log holds */
    #[DataProvider('unansweredMessages')]
    public function testAMessageNobodyAnsweredIsNamed(\Closure $recorded): void
    {
        $this->saved([self::said('one'), Message::assistant('answer'), self::said('two')]);
        $recorded($this);

        $opened = $this->opened();
        self::assertCount(4, $opened);
        self::assertStringContainsString('message above was not answered', $opened[3]->content);
    }

    /** @return iterable<string, array{\Closure(self): void}> */
    public static function unansweredMessages(): iterable
    {
        yield 'killed in its turn' => [static function (self $t): void {
            $t->event(SessionEvent::MESSAGE_CREATED, ['messageId' => 'm_s_3', 'ref' => 3]);
            $t->event(SessionEvent::TURN_STARTED);
        }];
        yield 'killed before its turn began' => [static function (self $t): void {
            $t->event(SessionEvent::TURN_COMPLETED);
            $t->event(SessionEvent::MESSAGE_CREATED, ['messageId' => 'm_s_3', 'ref' => 3]);
        }];
        yield 'killed before it was announced' => [static function (self $t): void {
            $t->event(SessionEvent::MESSAGE_CREATED, ['messageId' => 'm_s_1', 'ref' => 1]);
            $t->event(SessionEvent::TURN_COMPLETED);
        }];
        yield 'killed before anything was announced' => [static function (self $t): void {
            $transcripts = TranscriptStore::new($t->store);
            $transcripts->save('s', $transcripts->load('s'), ['key']);
        }];
    }

    /**
     * @param list<Message> $rows
     * @param \Closure(self): void $recorded
     */
    #[DataProvider('settledTranscripts')]
    public function testNothingElseIsNamed(array $rows, \Closure $recorded): void
    {
        $this->saved($rows);
        $recorded($this);
        self::assertCount(\count($rows), $this->opened());
    }

    /** @return iterable<string, array{list<Message>, \Closure(self): void}> */
    public static function settledTranscripts(): iterable
    {
        $nothing = static function (): void {};
        $stopped = static function (self $t): void {
            $t->event(SessionEvent::MESSAGE_CREATED, ['messageId' => 'm_s_1', 'ref' => 1]);
            $t->event(SessionEvent::TURN_STARTED);
            $t->event(SessionEvent::TURN_COMPLETED);
        };

        yield 'an empty one' => [[], $nothing];
        yield 'an answered message' => [[self::said('one'), Message::assistant('answer')], $nothing];
        yield 'a command whose output came' => [
            [self::running('true'), BangShell::row('true', ['exitCode' => 0, 'output' => '', 'timedOut' => false])],
            $nothing,
        ];
        yield 'a message whose turn was stopped' => [[self::said('one')], $stopped];
        yield 'a stopped message that a rewind made the last again' => [[self::said('one')], static function (self $t) use ($stopped): void {
            $stopped($t);
            $t->event(SessionEvent::MESSAGE_CREATED, ['messageId' => 'm_s_2', 'ref' => 2]);
            $t->event(SessionEvent::TURN_STARTED);
        }];
        yield 'a message copied into a session of its own' => [[self::said('one')], $nothing];
        yield 'rows of an older build' => [
            [Message::notice('Running `make` — its output joins the conversation when it finishes.')],
            $nothing,
        ];
        yield 'a message of an older build' => [[Message::user('one')], static function (self $t): void {
            $t->event(SessionEvent::MESSAGE_CREATED, ['messageId' => 'm_s_1', 'ref' => 1]);
        }];
        yield 'a text the harness wrote' => [
            [Message::user('seed')->withOrigin(RowOrigin::Harness)],
            static fn (self $t): int => $t->event(SessionEvent::MESSAGE_CREATED, ['messageId' => 'm_s_1', 'ref' => 1]),
        ];
    }

    public function testASessionAtWorkElsewhereIsLeftAlone(): void
    {
        $this->saved([self::running('make all')]);
        $lock = $this->store->lockSession('s');
        self::assertNotNull($lock);
        self::assertCount(2, $this->opened(), 'the lock of this process itself is no obstacle');

        file_put_contents(SessionLock::pathFor($this->dir . '/' . SessionLock::DIRECTORY, 's'), "1\n");
        self::assertTrue(CutShort::underWay($this->store, 's'));
        self::assertCount(1, $this->opened(), 'another process holds it, and its command may still run');
        $lock->release();
        self::assertCount(2, $this->opened());
    }

    public function testACopyOfASessionIsNotToldThatItWasCutOff(): void
    {
        $this->saved([self::running('make all')]);
        $this->child = $this->store->forkSession('s');
        self::assertCount(1, TranscriptStore::new($this->store)->open($this->child));
    }

    public function testASubAgentAtWorkIsLeftAlone(): void
    {
        $this->child = $child = $this->store->createChildSession('s', SessionKind::Subagent, 'explore', 'c1', 'p', 'm');
        TranscriptStore::new($this->store)->save($child, [self::running('make all')]);
        self::assertTrue($this->store->markSubAgentStatus($child, 'running'));
        self::assertCount(1, TranscriptStore::new($this->store)->open($child));
        self::assertTrue($this->store->markSubAgentStatus($child, 'interrupted'));
        self::assertCount(2, TranscriptStore::new($this->store)->open($child));
    }

    private static function said(string $text): Message
    {
        return Message::user($text)->withOrigin(RowOrigin::Person);
    }

    private static function running(string $command): Message
    {
        return TurnController::new()->bangRunningRow($command);
    }

    /** @param list<Message> $rows */
    private function saved(array $rows): void
    {
        TranscriptStore::new($this->store)->save('s', $rows);
    }

    /** @param array<string, mixed> $payload */
    private function event(string $type, array $payload = []): int
    {
        return $this->store->appendSessionEvent('s', $type, $payload);
    }

    /** @return list<Message> as the next process reads it */
    private function opened(): array
    {
        return TranscriptStore::new(new EnhancedSessionStore($this->dir . '/session.db'))->open('s');
    }
}

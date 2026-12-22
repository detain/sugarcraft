<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SendReceipts;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\ReceivedSends;

final class ReceivedSendsTest extends TestCase
{
    public function testAKeyIsWrittenInTheSaveOfItsMessageOrNotAtAll(): void
    {
        $store = new EnhancedSessionStore(':memory:');
        $store->createSession('s', 'p', 'm');
        $history = [Message::user('one')];
        $store->saveTranscript('s', $history, ['k1']);
        self::assertSame(['k1'], $store->receivedSends('s', ['k1', 'k2']));

        $store->saveTranscript('s', $history, ['k2']);
        self::assertSame(['k2', 'k1'], $store->receivedSends('s', ['k2', 'k1']), 'also where the transcript itself did not change');

        $pdo = (new \ReflectionProperty(EnhancedSessionStore::class, 'pdo'))->getValue($store);
        self::assertInstanceOf(\PDO::class, $pdo);
        $pdo->exec("CREATE TRIGGER refuse BEFORE INSERT ON received_sends BEGIN SELECT RAISE(ABORT, 'full'); END");
        try {
            $store->saveTranscript('s', [...$history, Message::user('two')], ['k3']);
            self::fail('the save went through without its key');
        } catch (\PDOException) {
        }
        $pdo->exec('DROP TRIGGER refuse');
        self::assertCount(1, $store->loadTranscript('s') ?? [], 'nor is the message there without its key');
    }

    public function testTheKeysGoWithTheirSessionAndDoNotComeBackWithADeletedOne(): void
    {
        $store = new EnhancedSessionStore(':memory:');
        $store->createSession('s', 'p', 'm');
        $store->saveTranscript('s', [Message::user('one')], ['k1']);
        $store->deleteSession('s');
        $store->saveTranscript('s', [Message::user('one')], ['k1']);
        self::assertSame([], $store->receivedSends('s', ['k1']));
    }

    public function testAnOldKeyIsForgottenWhenANewOneIsWritten(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE sessions (id TEXT PRIMARY KEY)');
        $now = 1_000_000;
        $sends = ReceivedSends::new($pdo, static function () use (&$now): int {
            return $now;
        });
        $sends->createTable();
        $sends->record('s', ['old']);
        $now += ReceivedSends::KEEP_SECONDS;
        $sends->record('s', ['new']);
        self::assertSame(['old', 'new'], $sends->among('s', ['old', 'new']));
        $now++;
        $sends->record('s', ['newer']);
        self::assertSame(['new', 'newer'], $sends->among('s', ['old', 'new', 'newer']));
        self::assertSame([], $sends->among('other', ['new']));
    }

    public function testAKeyIsHeldFromItsArrivalToItsSave(): void
    {
        $receipts = SendReceipts::new();
        $receipts->arrive('k1');
        self::assertTrue($receipts->holds('k1', true));
        self::assertFalse($receipts->holds('k1', false), 'the session took up nothing: it was refused');
        self::assertSame([], $receipts->unsaved());

        $receipts->arrived();
        $receipts->took('k2');
        $receipts->took(null);
        self::assertSame(['k1', 'k2'], $receipts->unsaved());
        self::assertTrue($receipts->holds('k1', false));
        $receipts->saved();
        self::assertSame([], $receipts->unsaved());
        self::assertFalse($receipts->holds('k2', true));
    }
}

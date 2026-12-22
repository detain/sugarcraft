<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionLock;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * `session.received`: what a client asks a restarted server before it dares to
 * send a message again. Whatever another process reads from the database is
 * what a restart leaves, so every state is read back through a second store.
 */
final class SessionReceivedTest extends TestCase
{
    private ProtocolFixture $fixture;

    private WireClient $client;

    private string $sessionId;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
        $this->client = $this->fixture->client();
        $this->sessionId = $this->fixture->session($this->client);
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    public function testEveryServerHasABootIdOfItsOwn(): void
    {
        $other = ProtocolFixture::new();
        try {
            $boots = [];
            foreach ([$this->fixture, $this->fixture, $other] as $n => $fixture) {
                $boots[] = WireClient::open($fixture->dispatcher, 'boot-' . $n)->hello()['server']['boot'];
            }
            self::assertSame($boots[0], $boots[1]);
            self::assertNotSame($boots[1], $boots[2]);
            self::assertNotSame('', $boots[0]);
        } finally {
            $other->tearDown();
        }
    }

    public function testAMessageIsStoredWithItsKeyAndAWaitingOneIsHeldUntilItGoesOut(): void
    {
        self::assertSame('started', $this->send('first', 'k1')['admitted']);
        self::assertSame(['k1'], $this->afterARestart(['k1']), 'the key is on disk while the turn runs');
        self::assertSame('queued', $this->send('second', 'k2')['admitted']);

        self::assertSame(['stored' => ['k1'], 'held' => ['k2'], 'interrupted' => false], $this->ask(['k1', 'k2', 'never']));
        self::assertSame(['k1'], $this->afterARestart(['k1', 'k2']), 'the queue dies with the process, and nobody claims otherwise');

        $this->fixture->backend->settle(Message::assistant('done'));
        $this->fixture->run();
        self::assertSame(['first', 'second'], $this->fixture->backend->sent);
        self::assertSame(['stored' => ['k1', 'k2'], 'held' => []], \array_slice($this->ask(['k1', 'k2']), 0, 2));
        self::assertSame(['k1', 'k2'], $this->afterARestart(['k1', 'k2']));
    }

    public function testASteerIsStoredOnceTheTurnReadIt(): void
    {
        $this->send('first', 'k1');
        $steer = $this->send('look here too', 'k2', 'steer');
        self::assertSame(['k2'], $this->ask(['k2'])['held']);

        $this->fixture->backend->cancellation()?->acknowledgeSteer($steer['steerId'], 2);
        $this->fixture->backend->step(new StepStarted(2, 10));
        $this->fixture->run(0.08);
        self::assertSame(['k2'], $this->ask(['k2'])['stored']);
        self::assertSame(['k2'], $this->afterARestart(['k2']));
    }

    public function testACommandThatRanIsStoredAndARefusedMessageIsNot(): void
    {
        self::assertSame('handled', $this->send('/help', 'help')['admitted']);
        self::assertSame(['help'], $this->afterARestart(['help']));

        $refused = $this->client->request('session.send', ['sessionId' => $this->sessionId, 'text' => '/no-such-command', 'idempotencyKey' => 'typo']);
        self::assertSame('refused', $refused['error']['data']['kind'] ?? null);
        self::assertSame(['stored' => [], 'held' => [], 'interrupted' => false], $this->ask(['typo']));

        self::assertSame('handled', $this->send('!true', 'bang')['admitted']);
        self::assertSame(['bang'], $this->afterARestart(['bang']), 'on disk before the command has ended');
        $host = $this->fixture->hub->get($this->sessionId);
        self::assertNotNull($host);
        for ($turn = 0; $turn < 100 && $host->isBusy(); $turn++) {
            $this->fixture->run(0.05);
        }
        self::assertFalse($host->isBusy());
    }

    public function testAskingOpensNothingAndNamesATurnThatWasCutOff(): void
    {
        $this->send('first', 'k1');
        $this->fixture->backend->settle(Message::assistant('done'));
        $this->fixture->run();
        $this->client->call('session.close', ['sessionId' => $this->sessionId]);

        self::assertSame(['stored' => ['k1'], 'held' => [], 'interrupted' => false], $this->ask(['k1', 'k2']));
        $this->fixture->store->appendSessionEvent($this->sessionId, SessionEvent::TURN_STARTED, ['turnId' => 't9'], 1);
        self::assertTrue($this->ask([])['interrupted']);
        self::assertNull($this->fixture->hub->get($this->sessionId));
    }

    public function testWhatNoTurnTellsIsReadOffTheEndOfTheTranscript(): void
    {
        self::assertSame('handled', $this->send('!true', 'bang')['admitted']);
        $host = $this->fixture->hub->get($this->sessionId);
        self::assertNotNull($host);
        $cut = $host->history();
        self::assertFalse($this->ask(['bang'])['interrupted'], 'it runs');
        for ($turn = 0; $turn < 100 && $host->isBusy(); $turn++) {
            $this->fixture->run(0.05);
        }
        self::assertFalse($this->ask(['bang'])['interrupted'], 'its output came');

        // The state a kill leaves behind while the command runs.
        $this->client->call('session.close', ['sessionId' => $this->sessionId]);
        $transcripts = TranscriptStore::new($this->fixture->store);
        $transcripts->save($this->sessionId, $cut);
        self::assertSame(['stored' => ['bang'], 'held' => [], 'interrupted' => true], $this->ask(['bang']));
        self::assertNull($this->fixture->hub->get($this->sessionId));

        // Somebody else holds the session, whose command it may be.
        $lock = $this->fixture->store->lockSession($this->sessionId);
        self::assertNotNull($lock);
        \file_put_contents(SessionLock::pathFor($this->fixture->dir . '/' . SessionLock::DIRECTORY, $this->sessionId), "1\n");
        self::assertFalse($this->ask(['bang'])['interrupted']);
        $lock->release();

        $messages = $this->client->call('session.get', ['sessionId' => $this->sessionId])['messages'];
        self::assertStringContainsString('command above was cut off', $messages[\count($messages) - 1]['content']);
        self::assertTrue($this->ask(['bang'])['interrupted'], 'said as well once the session is open');
        $this->send('go on', 'k2');
        self::assertFalse($this->ask(['bang'])['interrupted']);
        $this->fixture->backend->settle(Message::assistant('ok'));
        $this->fixture->run();
        self::assertFalse($this->ask(['bang'])['interrupted']);
    }

    /** @return array<string, mixed> */
    private function send(string $text, string $key, string $delivery = 'queue'): array
    {
        return $this->client->call('session.send', ['sessionId' => $this->sessionId, 'text' => $text, 'delivery' => $delivery, 'idempotencyKey' => $key]);
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, mixed>
     */
    private function ask(array $keys): array
    {
        return $this->client->call('session.received', ['sessionId' => $this->sessionId, 'keys' => $keys]);
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private function afterARestart(array $keys): array
    {
        return (new EnhancedSessionStore($this->fixture->dir . '/session.db'))->receivedSends($this->sessionId, $keys);
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * ISS-056: a built-in or `!bang` that ran in the host was answered as a
 * refusal (-32009) and its transcript rows emitted no event, so a driver saw
 * silence where the session had actually answered. The admission now reads
 * `handled`, and every row the command saved is announced as the
 * `message.created` a client renders — with the busy/idle window of a bang
 * marked in `session.status`.
 */
final class CommandRowsReachDriversTest extends TestCase
{
    private ProtocolFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    /** The last durable event $client heard. */
    private function lastSeq(WireClient $client): int
    {
        return \max(\array_map(static fn (array $event): int => (int) ($event['seq'] ?? 0), $client->events()));
    }

    /** @return array{WireClient, string} a subscribed client and its session id */
    private function subscribed(): array
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->clear();

        return [$client, $sessionId];
    }

    public function testABuiltInThatRanHereIsAdmittedAndItsRowsAreAnnounced(): void
    {
        [$client, $sessionId] = $this->subscribed();

        $sent = $client->call('session.send', ['sessionId' => $sessionId, 'text' => '/notices']);

        self::assertSame('handled', $sent['admitted'], 'a command that ran here was admitted, not refused');

        $created = $client->events(SessionEvent::MESSAGE_CREATED);
        self::assertCount(2, $created, 'the echo and the report each announce their row');
        self::assertSame('/notices', $created[0]['data']['content']);
        self::assertSame('user', $created[0]['data']['kind']);
        self::assertNotSame('', $created[1]['data']['content']);
        self::assertSame('assistant', $created[1]['data']['kind']);
        foreach ($created as $event) {
            self::assertSame($sessionId, $event['sessionId']);
            self::assertIsInt($event['data']['ref']);
            self::assertNotSame('', $event['data']['messageId']);
        }
    }

    public function testABangIsAdmittedItsWindowIsMarkedAndItsResultLands(): void
    {
        [$client, $sessionId] = $this->subscribed();

        $sent = $client->call('session.send', ['sessionId' => $sessionId, 'text' => '!echo admitted-here']);
        self::assertSame('handled', $sent['admitted']);

        $settled = false;
        for ($tick = 0; $tick < 400; $tick++) {
            $this->fixture->run(0.05);
            $rows = $client->events(SessionEvent::MESSAGE_CREATED);
            if (\count($rows) >= 2 && str_contains((string) $rows[1]['data']['content'], 'admitted-here')) {
                $settled = true;
                break;
            }
        }
        self::assertTrue($settled, 'the bang result never landed as an announced row');

        $rows = $client->events(SessionEvent::MESSAGE_CREATED);
        self::assertSame('notice', $rows[0]['data']['kind'], 'the running notice is a system row');
        self::assertSame('user', $rows[1]['data']['kind'], 'the result row is the user-role row the model reads');

        $types = \array_map(static fn (array $e): string => (string) $e['type'] . ':' . (string) ($e['data']['status'] ?? ''), $client->events());
        $busy = \array_search('session.status:busy', $types, true);
        $idle = \array_search('session.status:idle', $types, true);
        self::assertIsInt($busy, 'the bang marked the session busy without a turn to say so');
        self::assertIsInt($idle, 'and idle once the result landed');
        self::assertLessThan($idle, $busy, 'busy precedes idle');
    }

    public function testEachRowSaysWhetherItIsAPromptThatCanBeRewound(): void
    {
        [$client, $sessionId] = $this->subscribed();

        $this->turn($client, $sessionId, 'first prompt', 'first reply');
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => '/rewind 1 nonsense']);
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => '/rewind --to nobody']);
        $this->bang($client, $sessionId, 'echo from-the-shell');

        $flags = [];
        foreach ($client->events(SessionEvent::MESSAGE_CREATED) as $event) {
            if ($event['data']['role'] !== 'system') {
                $flags[] = [$event['data']['role'], $event['data']['uiOnly'] ?? false, $event['data']['error'] ?? false, $event['data']['checkpoint'] ?? false];
            }
        }
        self::assertSame([
            ['user', false, false, true],
            // A command's echo and its answer are nobody's prompt.
            ['user', true, false, false],
            ['assistant', true, false, false],
            // A refusal keeps its verdict.
            ['user', true, false, false],
            ['assistant', true, true, false],
            // A shell result is a row the model reads, yet no turn was sent for it.
            ['user', false, false, false],
        ], $flags);
    }

    public function testARewindNamedByItsPromptIsNotMovedByTheRowsInBetween(): void
    {
        [$client, $sessionId] = $this->subscribed();

        $this->turn($client, $sessionId, 'first prompt', 'first reply');
        $this->turn($client, $sessionId, 'second prompt', 'second reply');
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => '/tokens']);
        $this->bang($client, $sessionId, 'echo from-the-shell');
        $this->turn($client, $sessionId, 'third prompt', 'third reply');

        // A reload names the same rows the events did.
        $announced = $this->rewindable($client->events(SessionEvent::MESSAGE_CREATED));
        self::assertSame(['first prompt', 'second prompt', 'third prompt'], \array_keys($announced));
        self::assertSame($announced, $this->rewindableInSnapshot($client, $sessionId));

        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'rewind', 'args' => '--to ' . $announced['second prompt'] . ' --chat']);
        // What is left can still be rewound, under the names it had.
        self::assertSame(['first prompt' => $announced['first prompt']], $this->rewindableInSnapshot($client, $sessionId));
        self::assertSame(['first prompt'], $this->prompts($client, $sessionId));

        // So can what a redo brings back.
        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'redo']);
        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'redo']);
        self::assertSame($announced, $this->rewindableInSnapshot($client, $sessionId));

        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'rewind', 'args' => '--to ' . $announced['first prompt']]);
        self::assertSame([], $this->prompts($client, $sessionId));
    }

    public function testACheckpointThatNamesNoPromptIsMatchedByTheDraftItKept(): void
    {
        [$client, $sessionId] = $this->subscribed();
        $this->turn($client, $sessionId, 'first prompt', 'first reply');
        $this->turn($client, $sessionId, 'second prompt', 'second reply');

        // As an earlier release saved them.
        $pdo = new \PDO('sqlite:' . $this->fixture->dir . '/session.db');
        $pdo->exec("UPDATE checkpoints SET state_data = REPLACE(REPLACE(state_data, 'promptRows', 'x1'), 'promptRow', 'x2')");

        self::assertSame(['first prompt', 'second prompt'], \array_keys($this->rewindableInSnapshot($client, $sessionId)));
    }

    public function testBranchAndHandoffSayWhichSessionTheyCreated(): void
    {
        [$client, $sessionId] = $this->subscribed();
        $this->turn($client, $sessionId, 'first', 'one');

        $branch = $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'branch']);
        self::assertSame(['switch-session'], $branch['effects']);
        $branched = $branch['effectData']['sessionId'];
        self::assertSame($sessionId, $this->summary($client, $branched)['parentId']);

        // The handoff answers at once and opens its session when the summary is written.
        $handoff = $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'handoff']);
        self::assertArrayNotHasKey('effectData', $handoff);
        $this->fixture->run(0.08);
        $landed = \array_values(\array_filter(\array_column(\array_column($client->events('message.created'), 'data'), 'createdSessionId')));
        self::assertCount(1, $landed);
        self::assertSame($sessionId, $this->summary($client, $landed[0])['parentId']);
        self::assertSame($this->summary($client, $sessionId)['cwd'], $this->summary($client, $landed[0])['cwd'], 'it goes on in the same directory');

        $announced = \array_column(\array_column($client->events('session.created'), 'data'), 'id');
        self::assertContains($branched, $announced, 'every client\'s list hears of the new session');
        self::assertContains($landed[0], $announced);
    }

    public function testAHandoffThatOpenedNoSessionSaysSoOnItsRow(): void
    {
        [$client, $sessionId] = $this->subscribed();
        $this->turn($client, $sessionId, 'first', 'one');
        $client->clear();
        (new \PDO('sqlite:' . $this->fixture->dir . '/session.db'))
            ->exec("CREATE TRIGGER no_more_sessions BEFORE INSERT ON sessions BEGIN SELECT RAISE(ABORT, 'full'); END");
        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'handoff']);
        $this->fixture->run(0.08);

        $reports = \array_values(\array_filter(\array_column($client->events('message.created'), 'data'), static fn (array $row): bool => \array_key_exists('createdSessionId', $row)));
        self::assertCount(1, $reports);
        self::assertNull($reports[0]['createdSessionId']);
        self::assertTrue($reports[0]['error']);
    }

    public function testEveryClientHearsThatACommandReplacedTheRowsItHolds(): void
    {
        [$client, $sessionId] = $this->subscribed();
        $other = $this->fixture->client('other');
        $other->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->turn($client, $sessionId, 'first', 'one');
        $this->turn($client, $sessionId, 'second', 'two');
        $since = $this->lastSeq($other);
        $client->clear();
        $other->clear();

        foreach (['undo', 'redo', 'rewind', 'compact', 'clear'] as $name) {
            $client->call('command.exec', ['sessionId' => $sessionId, 'name' => $name]);
        }
        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'notices']);

        $expected = ['rewind', 'rewind', 'rewind', 'compact', 'clear'];
        foreach ([$client, $other] as $follower) {
            self::assertSame($expected, \array_column(\array_column($follower->events(SessionEvent::TRANSCRIPT_REWRITTEN), 'data'), 'reason'));
        }
        // One that was away replays the same from where it stopped.
        $away = $this->fixture->client('away');
        $away->call('session.subscribe', ['sessionId' => $sessionId, 'afterSeq' => $since]);
        $this->fixture->run();
        self::assertCount(5, $away->events(SessionEvent::TRANSCRIPT_REWRITTEN));
    }

    public function testARewriteIsAnnouncedAfterTheRowsOfTheCommandThatDidIt(): void
    {
        [$client, $sessionId] = $this->subscribed();
        $this->turn($client, $sessionId, 'first', 'one');
        $client->clear();

        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'undo']);

        $types = \array_column($client->events(), 'type');
        $rewritten = \array_search(SessionEvent::TRANSCRIPT_REWRITTEN, $types, true);
        self::assertIsInt($rewritten);
        self::assertNotContains(SessionEvent::MESSAGE_CREATED, \array_slice($types, $rewritten), 'a snapshot taken on hearing it has every row');
    }

    public function testARewindHandsBackThePromptItTookAway(): void
    {
        [$client, $sessionId] = $this->subscribed();
        $this->turn($client, $sessionId, 'first', 'one');
        $this->turn($client, $sessionId, 'second', 'two');

        $undone = $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'undo']);
        self::assertSame(['restore-checkpoint'], $undone['effects']);
        self::assertSame(['draft' => 'second'], $undone['effectData']);
        self::assertArrayNotHasKey('effectData', $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'status']));
    }

    /** @return array<string, mixed> */
    private function summary(WireClient $client, string $sessionId): array
    {
        return \array_column($client->call('session.list')['items'], null, 'id')[$sessionId];
    }

    private function turn(WireClient $client, string $sessionId, string $prompt, string $reply): void
    {
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => $prompt]);
        $this->fixture->backend->settle(Message::assistant($reply));
        $this->fixture->run();
    }

    private function bang(WireClient $client, string $sessionId, string $command): void
    {
        $before = \count($client->events(SessionEvent::MESSAGE_CREATED));
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => '!' . $command]);
        // The running notice, then the result.
        for ($tick = 0; $tick < 400 && \count($client->events(SessionEvent::MESSAGE_CREATED)) < $before + 2; $tick++) {
            $this->fixture->run(0.05);
        }
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, string> the text of each prompt a rewind can go back to => its row's id
     */
    private function rewindable(array $events): array
    {
        $found = [];
        foreach ($events as $event) {
            if (($event['data']['checkpoint'] ?? false) === true) {
                $found[$event['data']['content']] = $event['data']['messageId'];
            }
        }

        return $found;
    }

    /** @return array<string, string> the same, as a client that loads the session now is told it */
    private function rewindableInSnapshot(WireClient $client, string $sessionId): array
    {
        $rows = $client->call('session.get', ['sessionId' => $sessionId])['messages'];

        return \array_column(\array_filter($rows, static fn (array $row): bool => ($row['checkpoint'] ?? false) === true), 'id', 'content');
    }

    /** @return list<string> */
    private function prompts(WireClient $client, string $sessionId): array
    {
        $rows = $client->call('session.get', ['sessionId' => $sessionId])['messages'];

        return \array_values(\array_column(\array_filter($rows, static fn (array $row): bool => $row['role'] === 'user' && ($row['uiOnly'] ?? false) === false), 'content'));
    }
}

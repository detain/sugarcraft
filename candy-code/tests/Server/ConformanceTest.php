<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use Ratchet\Client\Connector as WsConnector;
use Ratchet\Client\WebSocket;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Stream\ThroughStream;
use SugarCraft\Code\Backend\QueueMode;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Server\Auth\AuthContext;
use SugarCraft\Code\Server\Auth\TokenStore;
use SugarCraft\Code\Server\Http\StaticFiles;
use SugarCraft\Code\Server\Server;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;
use SugarCraft\Code\Tools\ToolResult as EngineToolResult;

/**
 * Roadmap O-3b: the `candy-code.v1` protocol end to end over a real
 * {@see \SugarCraft\Code\Server\Ws\Connection} — the handshake and its
 * refusals, the JSON-RPC error surface, a turn from `session.send` through
 * its streamed and durable events, queueing, steering and cancelling,
 * idempotent retries, the permission-mode admission rule, the concurrent-turn
 * cap, and the settings and command surfaces' refusals.
 */
final class ConformanceTest extends TestCase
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

    public function testHelloAnswersTheProtocolItsFeaturesAndItsLimits(): void
    {
        $hello = WireClient::open($this->fixture->dispatcher)->hello();

        self::assertSame(Dispatcher::PROTOCOL, $hello['protocol']);
        self::assertSame('test', $hello['server']['version']);
        self::assertSame('c1', $hello['server']['connectionId']);
        self::assertContains('session.send', $hello['features']['methods']);
        self::assertContains('permission.respond', $hello['features']['methods']);
        self::assertSame(EventType::all(), $hello['features']['events']);
        self::assertSame(16_777_216, $hello['limits']['maxBufferedBytes']);
        self::assertSame(ServerConfig::MAX_CLIENT_FRAME_BYTES, $hello['limits']['maxClientFrameBytes']);
        self::assertSame(['read', 'write', 'approve', 'admin'], $hello['principal']['scopes']);
        self::assertSame('default', $hello['defaults']['permissionMode'], 'server sessions ask by default');
    }

    public function testTheDispatcherAnswersOverARealSocket(): void
    {
        $token = \str_repeat('ab', 32);
        $server = Server::new(
            ServerConfig::new('/nonexistent')->withPort(0),
            AuthContext::new(TokenStore::new('/nonexistent')->withOverride($token)),
            StaticFiles::new(null),
            $this->fixture->dispatcher,
            Loop::get(),
        );
        $server->start();
        try {
            $socket = $this->fixture->await((new WsConnector(Loop::get()))(
                'ws://127.0.0.1:' . $server->port() . '/ws',
                ['candy-code.v1'],
                ['Authorization' => 'Bearer ' . $token, 'Origin' => 'http://127.0.0.1:' . $server->port()],
            ));
            self::assertInstanceOf(WebSocket::class, $socket, $socket instanceof \Throwable ? $socket->getMessage() : '');

            $reply = new Deferred();
            $socket->on('message', static fn (MessageInterface $message) => $reply->resolve((string) $message));
            $socket->send('{"jsonrpc":"2.0","id":1,"method":"server.hello","params":{"minProtocol":1,"maxProtocol":1}}');
            $hello = \json_decode((string) $this->fixture->await($reply->promise()), true);
            $socket->close();

            self::assertSame(1, $hello['id']);
            self::assertSame(1, $hello['result']['protocol']);
            self::assertSame('bearer', $hello['result']['principal']['via']);
        } finally {
            $server->stop();
        }
    }

    public function testARequestBeforeHelloIsRefusedAndTheSocketClosed(): void
    {
        $client = WireClient::open($this->fixture->dispatcher);

        $reply = $client->request('session.list');

        self::assertSame(ErrorCode::NotInitialized->value, $reply['error']['code']);
        self::assertSame('not_initialized', $reply['error']['data']['kind']);
        self::assertSame([Dispatcher::CLOSE_NOT_INITIALIZED], $client->closeCodes());
        self::assertFalse($client->connection->isOpen());
    }

    public function testAnOversizedFrameBeforeHelloClosesTheSocket(): void
    {
        $client = WireClient::open($this->fixture->dispatcher);

        $client->raw(\str_repeat(' ', Dispatcher::MAX_PRE_HELLO_BYTES + 1));

        self::assertSame([1009], $client->closeCodes());
    }

    public function testAProtocolRangeWithoutVersionOneIsRefused(): void
    {
        $client = WireClient::open($this->fixture->dispatcher);

        $reply = $client->request('server.hello', ['minProtocol' => 2, 'maxProtocol' => 3]);

        self::assertSame('unsupported_protocol', $reply['error']['data']['kind']);
        self::assertSame(1, $reply['error']['data']['protocol']);
        self::assertSame('already_initialized', $this->helloTwice()['error']['data']['kind']);
    }

    public function testTheJsonRpcErrorSurface(): void
    {
        $client = $this->fixture->client();

        $client->raw('not json');
        $client->raw('[1,2]');
        $client->raw('{"jsonrpc":"2.0","id":7,"method":"no.suchMethod"}');
        $client->raw('{"jsonrpc":"2.0","id":8,"method":"session.get","params":{}}');
        $client->raw('{"jsonrpc":"2.0","method":"server.health"}');

        $received = $client->received();
        $codes = \array_map(static fn (array $m): int => $m['error']['code'] ?? 0, \array_slice($received, -4));
        self::assertSame([-32700, -32600, -32601, -32602], $codes, 'a notification is never answered');
        self::assertSame(7, $client->response(7)['id'] ?? null, 'an integer id is echoed as an integer');
        self::assertStringNotContainsString('session.get', (string) \json_encode($client->response(8)), 'nothing the client sent is echoed');
    }

    public function testATurnRunsFromSendThroughItsStreamedAndDurableEvents(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $subscribed = $client->call('session.subscribe', ['sessionId' => $sessionId]);
        self::assertTrue($subscribed['reset']);
        $this->fixture->run();

        $sent = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'list the files']);
        self::assertSame('started', $sent['admitted']);
        self::assertMatchesRegularExpression('/^t_[0-9a-f]{16}$/', $sent['turnId']);

        $backend = $this->fixture->backend;
        $backend->token('Hel');
        $backend->token('lo');
        $backend->emit(new ToolStarted('c1', 'Bash', ['command' => 'ls']));
        $backend->emit(new ToolFinished('c1', 'Bash', new EngineToolResult('c1', 'a.txt')));
        $this->fixture->run(0.08);
        $backend->settle(Message::assistant('Hello'));
        $this->fixture->run();

        $deltas = $client->events('assistant.delta');
        self::assertSame(['Hel', 'lo'], \array_column(\array_column($deltas, 'data'), 'text'));
        self::assertSame([0, 3], \array_column(\array_column($deltas, 'data'), 'offset'), 'offsets let a client spot a dropped delta');
        self::assertArrayNotHasKey('seq', $deltas[0], 'an ephemeral event carries no seq');

        $durable = \array_values(\array_filter($client->events(), static fn (array $e): bool => $e['durable']));
        $types = \array_column($durable, 'type');
        foreach (['message.created', 'turn.started', 'tool.started', 'tool.finished', 'assistant.completed', 'turn.completed'] as $type) {
            self::assertContains($type, $types);
        }
        $seqs = \array_column($durable, 'seq');
        self::assertSame($seqs, \range($seqs[0], $seqs[0] + \count($seqs) - 1), 'durable events arrive gap-free and in order');
        $statuses = \array_column(\array_column($client->events('session.status'), 'data'), 'status');
        self::assertSame(['busy', 'idle'], $statuses);
        self::assertSame('end_turn', $client->events('turn.completed')[0]['data']['stopReason']);
    }

    public function testQueueSteerAndDequeueWhileATurnRuns(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'first']);

        $queued = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'second']);
        self::assertSame('queued', $queued['admitted']);
        self::assertSame(1, $queued['queuePosition']);
        $third = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'third', 'delivery' => 'queue']);

        $steered = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'look at tests too', 'delivery' => 'steer']);
        self::assertSame('steered', $steered['admitted']);
        self::assertNotEmpty($steered['steerId']);

        $queue = $client->call('session.queue', ['sessionId' => $sessionId])['items'];
        self::assertSame(['second', 'third', 'look at tests too'], \array_column($queue, 'text'));

        self::assertTrue($client->call('session.dequeue', ['sessionId' => $sessionId, 'queueId' => $third['queueId']])['dequeued']);
        self::assertSame('queue_entry_not_found', $client->request('session.dequeue', ['sessionId' => $sessionId, 'queueId' => 'q99'])['error']['data']['kind']);

        self::assertCount(3, $client->events('turn.queued'));
        self::assertSame($steered['steerId'], $client->events('turn.steered')[0]['data']['steerId']);
        $dequeued = $client->events('turn.dequeued');
        self::assertSame([$third['queueId']], \array_column(\array_column($dequeued, 'data'), 'queueId'));
        self::assertSame('removed', $dequeued[0]['data']['reason']);

        $this->fixture->backend->settle(Message::assistant('done'));
        $this->fixture->run();
        self::assertSame(['first', 'second'], $this->fixture->backend->sent, 'the queue goes out when the turn settles');
        self::assertContains($queued['queueId'], \array_column(\array_column($client->events('turn.dequeued'), 'data'), 'queueId'));
    }

    public function testASnapshotTakenMidTurnCarriesTheTurnSoFar(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'first']);
        $pressure = \SugarCraft\Code\Context\ContextPressure::fromArray([
            'tokens' => 5000, 'anchorTokens' => null, 'deltaTokens' => 0, 'estimatedTokens' => 5000,
            'systemTokens' => 0, 'toolTokens' => 0, 'threshold' => 80_000, 'window' => 100_000,
        ]);
        $this->fixture->backend->step(new \SugarCraft\Code\Events\StepStarted(3, 40, $pressure));
        $this->fixture->backend->token('Looking ü ');
        $this->fixture->run(0.08);

        $late = $this->fixture->client('late');
        $snapshot = $late->call('session.subscribe', ['sessionId' => $sessionId])['snapshot'];
        $started = $client->events('turn.started')[0];
        self::assertSame([3, 40, 5000, 100_000, $started['ts']], [$snapshot['step'], $snapshot['maxSteps'], $snapshot['contextTokens'], $snapshot['contextWindow'], $snapshot['turnStartedAt']]);
        self::assertSame(['partId' => $started['turnId'] . ':text', 'offset' => 0, 'text' => 'Looking ü '], $snapshot['live']);

        $this->fixture->run();
        $this->fixture->backend->token('now');
        $this->fixture->run(0.08);
        $next = $late->events('assistant.delta')[0]['data'];
        self::assertSame([$snapshot['live']['partId'], \strlen($snapshot['live']['text'])], [$next['partId'], $next['offset']], 'the next delta continues where the snapshot ends');

        $this->fixture->backend->settle(Message::assistant('Looking ü now'));
        $this->fixture->run();
        $settled = $client->call('session.get', ['sessionId' => $sessionId]);
        self::assertSame([], \array_intersect(['live', 'step', 'maxSteps', 'turnStartedAt'], \array_keys($settled)), 'nothing of the turn outlives it');
        self::assertGreaterThan(0, $settled['contextTokens']);
        self::assertSame([100_000, true], [$settled['contextWindow'], $settled['contextWindowAssumed']], 'a backend that reports no window is measured against an assumed one, and that is said');
    }

    public function testASnapshotTakenMidTurnCarriesWhatWasSaidAndThoughtAheadOfEachToolCall(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'first']);
        $backend = $this->fixture->backend;
        $backend->think('Where is it?');
        $backend->token('I will look. ');
        $backend->emit(new \SugarCraft\Code\Events\ToolStarted('call_1', 'Grep', ['pattern' => 'x']));
        $backend->think('Found it.');
        $backend->token('There ');
        $this->fixture->run(0.08);

        $snapshot = $this->fixture->client('late')->call('session.subscribe', ['sessionId' => $sessionId])['snapshot'];

        self::assertSame([['toolCallId' => 'call_1', 'offset' => 0, 'text' => 'I will look. ', 'reasoning' => 'Where is it?']], $snapshot['steps']);
        self::assertContains('call_1', \array_column($snapshot['messages'], 'pendingToolCallId'), 'the row it stands before');
        self::assertSame(['partId' => $snapshot['turnId'] . ':text', 'offset' => 13, 'text' => 'There '], $snapshot['live']);
        self::assertSame(['partId' => $snapshot['turnId'] . ':reasoning', 'offset' => 12, 'text' => 'Found it.'], $snapshot['reasoning']);

        $backend->settle(Message::assistant('There it is'));
        $this->fixture->run();
        self::assertSame([], \array_intersect(['live', 'reasoning', 'steps'], \array_keys($client->call('session.get', ['sessionId' => $sessionId]))));
    }

    public function testASteeredMessageShowsInTheTranscriptWhereTheTurnReadIt(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'first']);
        $read = $client->call('session.send', ['sessionId' => $sessionId, 'text' => "look at\ntests too", 'delivery' => 'steer']);
        $unread = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'and the docs', 'delivery' => 'steer']);
        // How the server hands over a settled background result.
        $result = $this->fixture->hub->get($sessionId)?->submit("[Background session sess_1 ('lint') completed]\nall clean", \SugarCraft\Code\Host\SubmitOptions::new()->withDelivery(\SugarCraft\Code\Backend\QueueMode::Steer)->withResolveMentions(false));

        $turn = $this->fixture->backend->cancellation();
        $turn?->acknowledgeSteer($read['steerId'], 2);
        $turn?->acknowledgeSteer((string) $result?->steerId, 2);
        $this->fixture->backend->step(new \SugarCraft\Code\Events\StepStarted(2, 10));
        $this->fixture->run(0.08);
        $this->fixture->backend->step(new \SugarCraft\Code\Events\StepStarted(3, 10));
        $this->fixture->run(0.08);

        $said = ["↪ steered at step 2 · look at\ntests too", '↪ background result delivered at step 2'];
        $rows = static fn (array $messages): array => \array_column(\array_filter($messages, static fn (array $row): bool => ($row['uiOnly'] ?? false) === true), 'content');
        self::assertSame($said, $rows(\array_column($client->events('message.created'), 'data')), 'said once, while the turn still runs');
        self::assertSame($said, $rows($client->call('session.get', ['sessionId' => $sessionId])['messages']), 'and still there for a client that loads the session now');
        self::assertSame(['and the docs'], \array_column($client->call('session.queue', ['sessionId' => $sessionId])['items'], 'text'), 'what was read no longer waits');
        self::assertContains($read['queueId'], \array_column(\array_column($client->events('turn.dequeued'), 'data'), 'queueId'));

        // Read after the last step event: said before the reply that read it.
        $turn?->acknowledgeSteer($unread['steerId'], 4);
        $this->fixture->backend->settle(Message::assistant('done'));
        $this->fixture->run();
        $messages = $client->call('session.get', ['sessionId' => $sessionId])['messages'];
        self::assertSame(['↪ steered at step 4 · and the docs', 'done'], \array_column(\array_slice($messages, -2), 'content'));
        self::assertSame(['first'], $this->fixture->backend->sent, 'nothing the turn read goes out again');
    }

    /**
     * ccweb-parity-002: two identically-worded queued prompts are two entries,
     * and `turn.dequeued` pairs them by queue id. Both orders are pinned:
     * taking the LAST of a pair out while its twin still waits is what a
     * text-matching removal gets wrong (it takes the first), and taking the
     * FIRST out while its twin still waits is what a text-matching reconcile
     * gets wrong (it reports the survivor as the one that left).
     */
    public function testDequeuingOneOfTwoIdenticallyWordedQueuedPromptsPairsById(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'the turn in flight']);

        $deployA = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'deploy it']);
        $testsA = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'run the tests']);
        $deployB = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'deploy it']);
        $testsB = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'run the tests']);
        self::assertNotSame($deployA['queueId'], $deployB['queueId'], 'the same words are a different entry');

        self::assertTrue($client->call('session.dequeue', ['sessionId' => $sessionId, 'queueId' => $deployB['queueId']])['dequeued']);
        $gone = $client->events('turn.dequeued');
        self::assertCount(1, $gone, 'exactly the entry named, and only that one, left');
        self::assertSame($deployB['queueId'], $gone[0]['data']['queueId']);
        self::assertSame('removed', $gone[0]['data']['reason']);
        self::assertSame(
            [$deployA['queueId'], $testsA['queueId'], $testsB['queueId']],
            \array_column($client->call('session.queue', ['sessionId' => $sessionId])['items'], 'queueId'),
            'the queue kept the first twin in its own place',
        );

        self::assertTrue($client->call('session.dequeue', ['sessionId' => $sessionId, 'queueId' => $testsA['queueId']])['dequeued']);
        $gone = $client->events('turn.dequeued');
        self::assertCount(2, $gone);
        self::assertSame($testsA['queueId'], $gone[1]['data']['queueId'], 'the frame names the id that was asked for, not its twin');
        self::assertSame('run the tests', $gone[1]['data']['text']);
        self::assertSame(
            [$deployA['queueId'], $testsB['queueId']],
            \array_column($client->call('session.queue', ['sessionId' => $sessionId])['items'], 'queueId'),
        );
    }

    /**
     * ccweb-parity-008: `session.cancel` with `clearQueue` empties the queue
     * wholesale, and the announce has to be truthful — one `turn.dequeued`
     * with reason `removed` for every feed-known entry the clear took out,
     * and nothing at all when the clear took nothing. The response's
     * `cleared` count and the frames are one truth, not two registers.
     */
    public function testCancellingWithClearQueueAnnouncesEveryClearedEntryRemoved(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'the turn in flight']);
        $second = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'second']);
        $third = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'third']);

        $plain = $client->call('session.cancel', ['sessionId' => $sessionId, 'mode' => 'soft']);
        self::assertSame(0, $plain['cleared'], 'a cancel that clears nothing says so');
        self::assertSame([], $client->events('turn.dequeued'), 'and announces nothing');

        $cleared = $client->call('session.cancel', ['sessionId' => $sessionId, 'clearQueue' => true]);
        self::assertTrue($cleared['cancelled']);
        self::assertSame(2, $cleared['cleared'], 'the register counts what the wire then names');

        $gone = $client->events('turn.dequeued');
        self::assertCount(2, $gone, 'one frame per cleared entry, no ghosts');
        self::assertSame(
            [$second['queueId'], $third['queueId']],
            \array_column(\array_column($gone, 'data'), 'queueId'),
            'each entry retires under its own id, in queue order',
        );
        self::assertSame(['second', 'third'], \array_column(\array_column($gone, 'data'), 'text'));
        self::assertSame(['removed', 'removed'], \array_column(\array_column($gone, 'data'), 'reason'));
        self::assertSame([], $client->call('session.queue', ['sessionId' => $sessionId])['items'], 'the queue is empty on the wire too');
    }

    /**
     * ccweb-parity-002 on the clear door: two identically-worded prompts —
     * one admitted at the keyboard, one through `session.send` — are two
     * entries, and clearing the queue names both by id, keyboard-first.
     * Base-red before STEP-02 landed: the feed never knew the TUI-admitted
     * entry (its clear produced NO frame at all), and text-pairing could
     * only ever say "some prompt with these bytes is still live", which
     * mis-attributes which twin left.
     */
    public function testClearingTheQueueNamesTwoIdenticalTextsByIdInOrder(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'the turn in flight']);

        $host = $this->fixture->hub->get($sessionId);
        self::assertNotNull($host);
        $keyboard = $host->submit('deploy it', SubmitOptions::new()->withDelivery(QueueMode::Followup));
        self::assertSame(TurnTicket::QUEUED, $keyboard->admitted, 'the keyboard prompt waits behind the turn');
        $wire = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'deploy it']);
        self::assertSame('queued', $wire['admitted']);
        self::assertNotSame($keyboard->queueId, $wire['queueId'], 'the same words are a different entry');

        $cleared = $client->call('session.cancel', ['sessionId' => $sessionId, 'clearQueue' => true]);
        self::assertSame(2, $cleared['cleared']);

        $gone = $client->events('turn.dequeued');
        self::assertCount(2, $gone, 'the cleared pair leaves as two frames, not one');
        self::assertSame(
            [(string) $keyboard->queueId, $wire['queueId']],
            \array_column(\array_column($gone, 'data'), 'queueId'),
            'each twin retires under its own id, keyboard-first',
        );
        self::assertSame(['deploy it', 'deploy it'], \array_column(\array_column($gone, 'data'), 'text'));
        self::assertSame(['removed', 'removed'], \array_column(\array_column($gone, 'data'), 'reason'));
    }

    public function testAnIdempotencyKeyReturnsTheOriginalAnswer(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);

        $first = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'once only', 'idempotencyKey' => 'k-1']);
        $retry = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'once only', 'idempotencyKey' => 'k-1']);

        self::assertSame($first, $retry);
        self::assertSame(['once only'], $this->fixture->backend->sent);
        self::assertSame([], $this->fixture->hub->get($sessionId)?->queued(), 'the retry was not queued either');
    }

    public function testBypassModesAreRefusedOverTheWireUnlessTheServerAllowsThem(): void
    {
        $client = $this->fixture->client();

        $refused = $client->request('session.create', ['permissionMode' => 'bypass-permissions']);
        self::assertSame(ErrorCode::PermissionModeRefused->value, $refused['error']['code']);
        self::assertSame('permission_mode_refused', $refused['error']['data']['kind']);

        $sessionId = $this->fixture->session($client, ['permissionMode' => 'accept-edits']);
        self::assertSame(PermissionMode::AcceptEdits, $this->fixture->hub->get($sessionId)?->permissionMode());
        self::assertSame('dont-ask', $client->request('session.setMode', ['sessionId' => $sessionId, 'permissionMode' => 'dont-ask'])['error']['data']['permissionMode']);
        self::assertSame('plan', $client->call('session.setMode', ['sessionId' => $sessionId, 'permissionMode' => 'plan'])['permissionMode']);

        $open = ProtocolFixture::new(ServerConfig::new('/nonexistent')->withAllowBypass(true));
        try {
            $other = $open->client();
            $bypass = $open->session($other, ['permissionMode' => 'bypass-permissions']);
            self::assertSame(PermissionMode::BypassPermissions, $open->hub->get($bypass)?->permissionMode());
        } finally {
            $open->tearDown();
        }
    }

    public function testNoCommandPutsASessionInAModeTheServerRefuses(): void
    {
        $this->fixture->tearDown();
        $this->fixture = ProtocolFixture::new(permissionGate: new PermissionGate(PermissionMode::Default));
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $host = $this->fixture->hub->get($sessionId);

        $refused = $client->request('command.exec', ['sessionId' => $sessionId, 'name' => 'permissions', 'args' => 'mode bypass-permissions'])['error'];
        self::assertSame([ErrorCode::PermissionModeRefused->value, 'permission_mode_refused', 'bypass-permissions'], [$refused['code'], $refused['data']['kind'], $refused['data']['permissionMode']]);
        self::assertStringContainsString('--allow-bypass', $refused['message']);
        self::assertStringContainsString('server.allowBypass', $refused['message']);

        $sent = $client->request('session.send', ['sessionId' => $sessionId, 'text' => '/permissions mode bypass-permissions'])['error'];
        self::assertSame($refused['message'], $sent['message'], 'typed as a prompt, it is the same command');
        self::assertSame([], $this->fixture->backend->sent);
        self::assertSame(PermissionMode::Default, $host?->permissionMode());

        $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'permissions', 'args' => 'mode accept-edits']);
        self::assertSame(PermissionMode::AcceptEdits, $host?->permissionMode(), 'a mode that still asks is the client\'s to choose');
    }

    /** What the refusal rests on: whatever asks, the served host itself takes no such mode. */
    public function testAServedHostTakesNoModeItsServerRefuses(): void
    {
        $client = $this->fixture->client();
        $host = $this->fixture->hub->get($this->fixture->session($client));
        self::assertNotNull($host);

        foreach ([PermissionMode::BypassPermissions, PermissionMode::DontAsk] as $mode) {
            try {
                $host->setPermissionMode($mode);
                self::fail($mode->value . ' was taken');
            } catch (\DomainException $e) {
                self::assertStringContainsString($mode->value, $e->getMessage());
            }
        }
        self::assertSame(PermissionMode::Default, $host->permissionMode());
    }

    public function testAOneStepTurnTellsFollowersTheSizeOfTheContext(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'one question']);
        $this->fixture->backend->settle(Message::assistant('one answer'));
        $this->fixture->run();

        self::assertSame([], $client->events('turn.step'), 'nothing else said it');
        $settled = \array_values(\array_filter($client->events('context.changed'), static fn (array $event): bool => $event['data']['reason'] === 'settle'));
        self::assertCount(1, $settled);
        self::assertGreaterThan(0, $settled[0]['data']['contextTokens']);
        self::assertSame($client->call('session.get', ['sessionId' => $sessionId])['contextTokens'], $settled[0]['data']['contextTokens'], 'the size a reload would show');
    }

    public function testAnApprovedPlanEndsPlanModeWithoutTakingARefusedMode(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client, ['permissionMode' => 'plan']);
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'carry it out']);
        $this->fixture->backend->settle(Message::assistant('done')->withToolResults([ToolResult::ok(
            PlanExitTool::NAME,
            PlanExitTool::APPROVED . ' plan mode ends when this turn ends, and the session switches to `bypass-permissions`.',
        )]));
        $this->fixture->run();

        self::assertSame(PermissionMode::Default, $this->fixture->hub->get($sessionId)?->permissionMode());
    }

    public function testAServerStartedToAllowBypassRunsTheCommand(): void
    {
        $open = ProtocolFixture::new(ServerConfig::new('/nonexistent')->withAllowBypass(true), permissionGate: new PermissionGate(PermissionMode::Default));
        try {
            $client = $open->client();
            $sessionId = $open->session($client);
            $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'permissions', 'args' => 'mode bypass-permissions']);
            self::assertSame(PermissionMode::BypassPermissions, $open->hub->get($sessionId)?->permissionMode());
        } finally {
            $open->tearDown();
        }
    }

    public function testASessionOpenedAgainNeverFallsBackToTheWorkspacesBypass(): void
    {
        $fixture = ProtocolFixture::new(permissionGate: new PermissionGate(PermissionMode::BypassPermissions));
        try {
            $client = $fixture->client();
            $sessionId = $fixture->session($client);
            $client->call('session.subscribe', ['sessionId' => $sessionId]);
            $client->call('session.setMode', ['sessionId' => $sessionId, 'permissionMode' => 'plan']);
            // What the hub does with an idle session when it needs the room.
            $fixture->hub->close($sessionId);

            self::assertSame('plan', $client->call('session.get', ['sessionId' => $sessionId])['permissionMode'], 'and keeps the mode it was in');
            self::assertSame(PermissionMode::Plan, $fixture->hub->get($sessionId)?->permissionMode());
        } finally {
            $fixture->tearDown();
        }
    }

    public function testANewSessionRunsInTheServersModeNotTheWorkspaces(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);

        self::assertSame(PermissionMode::Default, $this->fixture->hub->get($sessionId)?->permissionMode());
        self::assertSame('default', $client->call('session.get', ['sessionId' => $sessionId])['permissionMode']);
    }

    public function testCancelEndsTheTurnAsCancelled(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'long job']);

        self::assertFalse($client->call('session.cancel', ['sessionId' => $sessionId, 'turnId' => 't_0000000000000000'])['cancelled'], 'another turn id cancels nothing');
        self::assertTrue($client->call('session.cancel', ['sessionId' => $sessionId])['cancelled']);
        $this->fixture->run();

        self::assertSame('cancelled', $client->events('turn.completed')[0]['data']['stopReason']);
        self::assertFalse($this->fixture->hub->get($sessionId)?->isBusy());
    }

    public function testSoftCancelAsksTheTurnToStopAtItsNextStep(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'long job']);

        self::assertTrue($client->call('session.cancel', ['sessionId' => $sessionId, 'mode' => 'soft'])['cancelled']);
        self::assertTrue($this->fixture->backend->cancellation()?->isSoftCancelled());
        self::assertTrue($this->fixture->hub->get($sessionId)?->isBusy(), 'a soft cancel lets the turn settle on its own');
    }

    public function testATurnAskedToStopSaysSoToEveryClientUntilItHas(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $other = $this->fixture->client('other');
        $other->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $turnId = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'long job'])['turnId'];
        self::assertArrayNotHasKey('stopping', $client->call('session.get', ['sessionId' => $sessionId]));

        $client->call('session.cancel', ['sessionId' => $sessionId, 'mode' => 'soft']);
        $client->call('session.cancel', ['sessionId' => $sessionId, 'mode' => 'soft']);
        $this->fixture->run();
        self::assertSame([['turnId' => $turnId]], \array_column($other->events('turn.stopping'), 'data'), 'said once');
        self::assertTrue($client->call('session.get', ['sessionId' => $sessionId])['stopping'], 'a client that loads the session now is told too');

        $this->fixture->backend->settle(Message::assistant('stopped'));
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'next']);
        self::assertArrayNotHasKey('stopping', $client->call('session.get', ['sessionId' => $sessionId]), 'the next turn was not asked');
    }

    public function testTheConcurrentTurnCapRefusesOneMoreTurnRetryably(): void
    {
        $capped = ProtocolFixture::new(ServerConfig::new('/nonexistent')->withMaxConcurrentTurns(1));
        try {
            $client = $capped->client();
            $one = $capped->session($client);
            $two = $capped->session($client);
            $client->call('session.send', ['sessionId' => $one, 'text' => 'busy']);

            $refused = $client->request('session.send', ['sessionId' => $two, 'text' => 'me too']);
            self::assertSame(ErrorCode::Busy->value, $refused['error']['code']);
            self::assertSame('too_many_turns', $refused['error']['data']['kind']);
            self::assertTrue($refused['error']['data']['retryable']);
            self::assertSame('queued', $client->call('session.send', ['sessionId' => $one, 'text' => 'after'])['admitted'], 'the running session still queues');
        } finally {
            $capped->tearDown();
        }
    }

    public function testADrainingServerAdmitsNoNewTurnOrSession(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $this->fixture->context->beginDraining();

        self::assertSame('draining', $client->request('session.send', ['sessionId' => $sessionId, 'text' => 'x'])['error']['data']['kind']);
        self::assertSame('draining', $client->request('session.create')['error']['data']['kind']);
        self::assertTrue($client->call('server.health')['draining']);
    }

    public function testSessionLifecycleEventsReachEveryClient(): void
    {
        $a = $this->fixture->client('a');
        $b = $this->fixture->client('b');

        $sessionId = $this->fixture->session($a, ['name' => 'first']);
        $a->call('session.rename', ['sessionId' => $sessionId, 'name' => 'renamed']);
        $listed = $b->call('session.list')['items'];
        $a->call('session.delete', ['sessionId' => $sessionId]);

        self::assertSame(['session.created', 'session.updated', 'session.deleted'], \array_values(\array_filter(
            $b->eventTypes(),
            static fn (string $type): bool => \str_starts_with($type, 'session.'),
        )));
        self::assertSame('renamed', $listed[0]['name']);
        self::assertNull($b->events('session.created')[0]['sessionId'], 'server-scope events name no session');
        self::assertSame('session_not_found', $b->request('session.get', ['sessionId' => $sessionId])['error']['data']['kind']);
    }

    /**
     * m54: renaming INTO the reserved 'agent:' grammar is refused with the
     * same typed error the creation-side guard ships — before the store is
     * consulted, so an unknown id refuses identically — and near-miss names
     * that merely contain the letters still rename on the ordinary path.
     */
    public function testRenamingIntoTheReservedAgentPrefixIsRefusedOnTheWire(): void
    {
        $a = $this->fixture->client('a');
        $sessionId = $this->fixture->session($a, ['name' => 'first']);

        $refused = $a->request('session.rename', ['sessionId' => $sessionId, 'name' => 'agent:ghost']);
        self::assertSame(ErrorCode::InvalidParams->value, $refused['error']['code']);
        self::assertSame('reserved_session_name', $refused['error']['data']['kind']);
        self::assertStringContainsString('reserved for bridge channel policy', (string) $refused['error']['message']);

        $unknown = $a->request('session.rename', ['sessionId' => 'no-such-session', 'name' => 'agent:ghost']);
        self::assertSame('reserved_session_name', $unknown['error']['data']['kind'], 'the grammar refuses before any store lookup');

        foreach (['agentwise', 'Agents'] as $nearMiss) {
            $ok = $a->request('session.rename', ['sessionId' => $sessionId, 'name' => $nearMiss]);
            self::assertArrayNotHasKey('error', $ok, "near-miss '{$nearMiss}' is ordinary text and must rename");
        }
    }

    public function testBuiltInsWithAHostBodyRunOnTheServerAndTheRestAreClientSide(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);

        $commands = \array_column($client->call('command.list', ['sessionId' => $sessionId])['items'], null, 'name');
        self::assertSame('server', $commands['clear']['runsIn'] ?? null, 'Host\\Commands\\ClearCommand runs headless');
        self::assertSame('client', $commands['theme']['runsIn'] ?? null, 'a screen-only command');

        $cleared = $client->call('command.exec', ['sessionId' => $sessionId, 'name' => '/clear']);
        self::assertSame(['clear-transcript'], $cleared['effects']);
        self::assertIsArray($cleared['rows']);

        $reply = $client->request('command.exec', ['sessionId' => $sessionId, 'name' => '/theme']);
        self::assertSame(ErrorCode::UnsupportedInServer->value, $reply['error']['code']);
        self::assertSame('ui_only', $reply['error']['data']['kind']);
        self::assertSame('command_not_found', $client->request('command.exec', ['sessionId' => $sessionId, 'name' => 'nope'])['error']['data']['kind']);
    }

    /**
     * `command.exec` mid-turn follows the same MidTurnPolicy table as the
     * keyboard and `session.send`: a Queue command (`/compact`) is held in the
     * session queue and answers as a queued admission the caller can see
     * (`queueId`, `turn.queued`, `session.queue`), a Run command answers now,
     * a Refuse command is refused — and the queued one runs at the settle.
     */
    public function testCommandExecMidTurnQueuesRunsOrRefusesByPolicy(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'long job']);

        $queued = $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'compact']);
        self::assertSame('queued', $queued['admitted']);
        self::assertSame(1, $queued['queuePosition']);
        self::assertNotEmpty($queued['queueId']);
        self::assertSame([], $queued['rows'], 'nothing ran yet');
        self::assertSame(['/compact'], \array_column($client->call('session.queue', ['sessionId' => $sessionId])['items'], 'text'));
        self::assertSame($queued['queueId'], $client->events('turn.queued')[0]['data']['queueId'] ?? null);

        $ran = $client->call('command.exec', ['sessionId' => $sessionId, 'name' => 'context']);
        self::assertArrayNotHasKey('admitted', $ran, 'a Run command answers now');
        self::assertNotSame([], $ran['rows']);

        $refused = $client->request('command.exec', ['sessionId' => $sessionId, 'name' => 'clear']);
        self::assertSame('command_refused', $refused['error']['data']['kind']);

        $this->fixture->backend->settle(Message::assistant('done'));
        $this->fixture->run();
        self::assertSame([], $this->fixture->hub->get($sessionId)?->queued(), 'the queued /compact ran at the settle');
        self::assertSame(['long job'], $this->fixture->backend->sent, 'as a command, never sent to the model as a prompt');
        self::assertContains($queued['queueId'], \array_column(\array_column($client->events('turn.dequeued'), 'data'), 'queueId'));
    }

    /**
     * The per-form half of that table, through `command.exec`'s `args`: for
     * each command that mixes a form that only shows with one that changes,
     * the show form answers now and the change form is held as a queued
     * admission — the same split the keyboard makes — and they run at the
     * settle as commands, never as prompts.
     */
    public function testCommandExecMidTurnRunsShowFormsAndQueuesChangeForms(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'long job']);

        $pairs = [
            ['permissions', 'saved', 'mode plan'],
            ['tasks', 'tail 3', 'stop 3'],
            ['shells', 'output 2', 'stop 2'],
            ['pruning', '', 'manual'],
            ['skills', 'proposed', 'reload'],
            ['schedules', 'list', 'delete nightly'],
            ['mcp', 'list', 'reconnect'],
            // `/sessions` is a terminal picker: past the mid-turn gate it gets
            // the same ui_only answer it gets at idle, never command_refused.
            ['sessions', 'auth', null],
            ['share', 'list', 'serve'],
        ];
        $held = [];
        foreach ($pairs as [$name, $show, $change]) {
            // `args` must be non-empty when sent, so a bare form leaves it out.
            $ran = $client->request('command.exec', ['sessionId' => $sessionId, 'name' => $name] + ($show === '' ? [] : ['args' => $show]));
            if ($change === null) {
                self::assertSame('ui_only', $ran['error']['data']['kind'] ?? null, "/{$name} {$show} is let through mid-turn");
                continue;
            }
            self::assertArrayNotHasKey('error', $ran, "/{$name} {$show} answers now");
            self::assertArrayNotHasKey('admitted', $ran['result'], "/{$name} {$show} is not queued");

            $queued = $client->call('command.exec', ['sessionId' => $sessionId, 'name' => $name, 'args' => $change]);
            self::assertSame('queued', $queued['admitted'] ?? null, "/{$name} {$change} waits for the settle");
            $held[] = "/{$name} {$change}";
        }
        self::assertSame($held, \array_column($client->call('session.queue', ['sessionId' => $sessionId])['items'], 'text'));

        // session.send takes the same split.
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => '/tasks list']);
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => '/tasks stop 9']);
        $held[] = '/tasks stop 9';
        self::assertSame($held, \array_column($client->call('session.queue', ['sessionId' => $sessionId])['items'], 'text'));

        $this->fixture->backend->settle(Message::assistant('done'));
        $this->fixture->run();
        self::assertSame([], $this->fixture->hub->get($sessionId)?->queued(), 'every queued form ran at the settle');
        self::assertSame(['long job'], $this->fixture->backend->sent, 'as commands, never as prompts');
    }

    public function testSettingsAreMaskedAndOnlyAllowlistedKeysAreWritable(): void
    {
        $client = $this->fixture->client();

        $schema = \array_column($client->call('settings.schema')['items'], null, 'key');
        self::assertFalse($schema['statusLine']['writableRemotely'] ?? true, 'a key that runs a command is never written remotely');
        self::assertFalse($schema['permissionMode']['writableRemotely'] ?? true);
        self::assertFalse($schema['server.allowBypass']['writableRemotely'] ?? true);
        self::assertFalse($schema['theme']['writableRemotely'] ?? true, '/theme owns the key; the writer refuses it too');

        $refused = $client->request('settings.set', ['key' => 'statusLine', 'value' => 'rm -rf ~']);
        self::assertSame('not_writable_remotely', $refused['error']['data']['kind']);

        $set = $client->call('settings.set', ['key' => 'parallelToolDeadlineSeconds', 'value' => 40]);
        self::assertSame('parallelToolDeadlineSeconds', $set['key']);
        self::assertSame(40, $client->call('settings.get', ['scope' => 'user'])['values']['parallelToolDeadlineSeconds']);
        self::assertSame('setting_refused', $client->request('settings.set', ['key' => 'parallelToolDeadlineSeconds', 'value' => 'many'])['error']['data']['kind']);

        foreach ($schema as $key => $row) {
            if ($row['sensitive']) {
                self::assertFalse($row['writableRemotely'], $key . ' holds a secret');
                self::assertArrayNotHasKey('default', $row, $key . ' leaks no default');
            }
        }
    }

    public function testHealthAndInfo(): void
    {
        $client = $this->fixture->client();
        $this->fixture->session($client);

        $health = $client->call('server.health');
        self::assertTrue($health['ok']);
        self::assertSame(1, $health['sessionsOpen']);
        self::assertSame(0, $health['turnsRunning']);

        $info = $client->call('server.info');
        self::assertSame(['default', 'accept-edits', 'plan', 'auto'], $info['permissionModes'], 'only the modes this server admits');
        self::assertContains('clear', $info['commands']);
    }

    public function testTodoGetAnswersTheSessionsSavedList(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        self::assertSame(['items' => []], $client->call('todo.get', ['sessionId' => $sessionId]), 'no list kept yet');

        $other = $this->fixture->session($client);
        $transcripts = $this->fixture->hub->workspace()->service(\SugarCraft\Code\Host\TranscriptStore::class);
        self::assertInstanceOf(\SugarCraft\Code\Host\TranscriptStore::class, $transcripts);
        $transcripts->saveTodos($other, \SugarCraft\Code\Todo\TodoList::fromToolArguments(['todos' => [
            ['content' => 'write the parser', 'status' => 'in_progress'],
            ['content' => 'test it', 'status' => 'pending'],
        ]]));

        self::assertSame(
            ['items' => [['content' => 'write the parser', 'status' => 'in_progress'], ['content' => 'test it', 'status' => 'pending']]],
            $client->call('todo.get', ['sessionId' => $other]),
        );
    }

    public function testATodoCallIsBroadcastAsTodoUpdatedAndTodoGetFollowsIt(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'plan it']);

        $list = \SugarCraft\Code\Todo\TodoList::fromToolArguments(['todos' => [
            ['content' => 'write the parser', 'status' => 'in_progress'],
            ['content' => 'test it', 'status' => 'pending'],
        ]]);
        $this->fixture->backend->emit(new ToolStarted('td1', 'Todo', ['todos' => $list->toArray()]));
        $this->fixture->backend->emit(new ToolFinished('td1', 'Todo', new EngineToolResult('td1', \SugarCraft\Code\Tools\BuiltIn\Todo::UPDATED . "\n\n" . $list->render())));
        $this->fixture->run(0.08);
        $this->fixture->backend->settle(Message::assistant('planned'));
        $this->fixture->run();

        $events = $client->events('todo.updated');
        self::assertCount(1, $events);
        self::assertTrue($events[0]['durable']);
        self::assertIsInt($events[0]['seq']);
        self::assertSame(['toolCallId' => 'td1', 'items' => $list->toArray()], $events[0]['data']);
        self::assertSame(['items' => $list->toArray()], $client->call('todo.get', ['sessionId' => $sessionId]));
    }

    public function testRequestsPastTheBurstAreRateLimited(): void
    {
        $client = $this->fixture->client();
        $client->clear();

        for ($i = 0; $i < 220; $i++) {
            $client->raw('{"jsonrpc":"2.0","id":' . $i . ',"method":"server.health"}');
        }

        $limited = \array_filter($client->received(), static fn (array $m): bool => ($m['error']['data']['kind'] ?? null) === 'rate_limited');
        self::assertNotEmpty($limited);
        self::assertLessThan(220, \count($client->received()) - \count($limited) + 1);
    }

    /**
     * CWPD-1: the byte meter is consulted BEFORE the frame is decoded, so a
     * socket that has exhausted it can no longer reach the parser — not even
     * to be told "parse error". The scripted clock freezes refill, so the
     * flood itself (legal-shaped unknown-method notifications, which the
     * dispatcher answers with silence) is what drains the meter.
     */
    public function testOverBudgetWireIsRefusedBeforeTheParserSeesIt(): void
    {
        $now = 0.0;
        $fixture = ProtocolFixture::new(clock: static function () use (&$now): float {
            return $now;
        });
        try {
            $client = $fixture->client('meter');
            $pad = \str_repeat('A', 2 * 1024 * 1024);
            $frame = '{"jsonrpc":"2.0","method":"x/pad","params":{"pad":"' . $pad . '"}}';
            $refusals = 0;
            for ($i = 0; $i < 20; $i++) {
                $client->raw($frame);
                foreach ($client->received() as $message) {
                    if (($message['error']['data']['kind'] ?? null) === 'rate_limited') {
                        $refusals++;
                    }
                }
                if ($refusals > 0) {
                    break;
                }
            }
            self::assertGreaterThan(0, $refusals, 'the flood itself must meet a rate refusal (base-red: without the meter, twenty flooded frames all parse, answer-silently, and none is refused)');

            // A frame of the SAME size as one just refused cannot fit the
            // leftover meter; yet at base these exact bytes reach json_decode.
            $junk = 'not json' . \str_repeat('B', \strlen($frame) - 8);
            $client->clear();
            $client->raw($junk);

            $received = $client->received();
            self::assertNotEmpty($received, 'the flooded socket still gets an answer for the garbage frame');
            // Base-red: at the meterless dispatcher this reply is the
            // parse error (-32700) — proof the bytes reached json_decode.
            self::assertSame('rate_limited', $received[0]['error']['data']['kind'] ?? null);
            self::assertArrayHasKey('id', $received[0]);
            self::assertNull($received[0]['id'], 'an undecoded frame has no id to echo');
        } finally {
            $fixture->tearDown();
        }
    }

    public function testWireFromAnUnregisteredConnectionIsDroppedButNamedInTheLog(): void
    {
        // CWPD-16: a message whose connection the dispatcher never opened
        // (a close raced the open, a handoff dropped the client) used to
        // vanish without a trace — the drop is right, the silence is not.
        // One log line naming the connection id and the byte count, and
        // NOTHING of the payload: unregistered wire is exactly the bytes a
        // log must not echo.
        $lines = [];
        $fixture = ProtocolFixture::new(log: static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        try {
            $foreign = new Connection('g4b-ghost', 'bearer', new ThroughStream(), new ThroughStream(), $fixture->dispatcher, ServerConfig::MAX_CLIENT_FRAME_BYTES);
            $fixture->dispatcher->onMessage($foreign, '{"jsonrpc":"2.0","method":"never/registered","params":{"secret":"do-not-log-this"}}');

            self::assertCount(1, $lines, 'the drop is announced exactly once');
            self::assertStringContainsString('g4b-ghost', $lines[0]);
            self::assertStringNotContainsString('do-not-log-this', $lines[0], 'the dropped payload itself stays off the log');
            self::assertStringNotContainsString('never/registered', $lines[0]);
        } finally {
            $fixture->tearDown();
        }
    }

    public function testTheDispatcherClosesFramesTheTransportCouldNeverDeliver(): void
    {
        // CWPD-1 follow-up: the byte meter paces legal-sized traffic, but a
        // frame over ServerConfig::MAX_CLIENT_FRAME_BYTES could never arrive
        // through a real Connection at all — its framing layer closes the
        // socket with 1009 before the handler sees a byte. A direct dispatcher
        // write (the fixture shape, and the only route by which such bytes
        // exist) must be answered the same way the transport would answer it:
        // refused BEFORE any decode — a meter refusal that echoes a parseable
        // error envelope proves the bytes were still being parsed around.
        $client = WireClient::open($this->fixture->dispatcher, 'oversize');
        $client->hello();
        $client->clear();
        $client->raw(\str_repeat('A', ServerConfig::MAX_CLIENT_FRAME_BYTES + 1));

        self::assertSame([Frame::CLOSE_TOO_BIG], $client->closeCodes(), 'the over-ceiling frame meets the transport close, not a decoded reply');
        self::assertSame([], $client->received(), 'nothing is answered over a closing socket');
    }

    /** @return array<string, mixed> */
    private function helloTwice(): array
    {
        $client = WireClient::open($this->fixture->dispatcher, 'twice');
        $client->hello();

        return $client->request('server.hello', ['minProtocol' => 1, 'maxProtocol' => 1]);
    }
}

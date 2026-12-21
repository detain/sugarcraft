<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\Loop;
use React\Stream\CompositeStream;
use React\Stream\ThroughStream;
use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\EventEnvelope;
use SugarCraft\Code\Protocol\EventType;

/**
 * ccweb-parity-007 (STEP-07): a `server.overflow` notice must not leave the
 * attach a "live" pane on a subscription the server has already declared
 * dead. The web client heals by re-issuing `session.subscribe` WITHOUT
 * `afterSeq` and applying the reset snapshot (connection.ts handleServerEvent
 * → session.ts resubscribe/subscribe(fresh)); this pins the host's twin:
 * receive() sees the notice mid-stream, the fresh subscribe goes out, and the
 * snapshot lands through the same adoptSnapshot()/pageOlder() walk a
 * hello-resume reset takes.
 */
final class RemoteSessionHostOverflowTest extends TestCase
{
    /** @var list<RemoteSessionHost> */
    private array $hosts = [];

    protected function tearDown(): void
    {
        foreach ($this->hosts as $host) {
            $host->close();
        }
        $this->hosts = [];
    }

    private function frame(string $payload): string
    {
        return (new Frame($payload, true, Frame::OP_TEXT))->getContents();
    }

    /**
     * A host attached to `session-1` over a scripted socket: it starts on a
     * stale one-row snapshot at seq 2, and the socket answers every request
     * the host writes — `session.subscribe` with the reset snapshot,
     * `session.get` with the single older page. The requests land in
     * $requests in wire order.
     *
     * @param list<array<string, mixed>> $requests
     * @return array{0: RemoteSessionHost, 1: ThroughStream} the host and the stream to emit server frames into
     */
    private function scriptedHost(array &$requests): array
    {
        $in = new ThroughStream();
        $out = new ThroughStream();
        $host = RemoteSessionHost::overStream(new CompositeStream($in, $out));
        $this->hosts[] = $host;
        foreach (['sessionId' => 'session-1', 'hello' => ['protocol' => 1]] as $property => $value) {
            (new \ReflectionProperty($host, $property))->setValue($host, $value);
        }
        (new \ReflectionProperty($host, 'snapshot'))->setValue($host, [
            'messages' => [['role' => 'user', 'content' => 'stale row']],
        ]);
        (new \ReflectionProperty($host, 'lastSeq'))->setValue($host, 2);

        $out->on('data', function (string $bytes) use ($in, &$requests): void {
            $frame = new Frame();
            $frame->addBuffer($bytes);
            $request = \json_decode((string) $frame->getPayload(), true);
            if (!\is_array($request)) {
                return;
            }
            $requests[] = $request;
            $result = match ((string) ($request['method'] ?? '')) {
                'session.subscribe' => [
                    'snapshot' => [
                        'messages' => [['role' => 'assistant', 'content' => 'fresh reply']],
                        'totalMessages' => 2,
                        'oldestIndex' => 2,
                        'hasMoreOlder' => true,
                    ],
                    'throughSeq' => 7,
                    'reset' => true,
                ],
                'session.get' => [
                    'messages' => [['role' => 'user', 'content' => 'older prompt']],
                    'totalMessages' => 1,
                    'oldestIndex' => 0,
                    'hasMoreOlder' => false,
                ],
                default => [],
            };
            $reply = ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result];
            Loop::futureTick(static function () use ($in, $reply): void {
                $in->emit('data', [(new Frame((string) \json_encode($reply), true, Frame::OP_TEXT))->getContents()]);
            });
        });

        return [$host, $in];
    }

    private function overflowFrame(array $data): string
    {
        return $this->frame((string) \json_encode(EventEnvelope::server(EventType::SERVER_OVERFLOW, $data)->notification()));
    }

    /** Drain the loop: every futureTick chain completes, then the guard stops it. */
    private function pump(float $seconds = 0.25): void
    {
        $guard = Loop::addTimer($seconds, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($guard);
    }

    /** A durable event mid-stream, so the cursor is observably ahead of its stale start. */
    private function durableFrame(int $seq): string
    {
        return $this->frame((string) \json_encode([
            'jsonrpc' => '2.0',
            'method' => EventEnvelope::METHOD,
            'params' => [
                'sessionId' => 'session-1',
                'seq' => $seq,
                'type' => 'turn.completed',
                'ts' => 1,
                'durable' => true,
                'data' => new \stdClass(),
            ],
        ]));
    }

    public function testAnOverflowNamingThisSessionReissuesAFreshSubscribeAndAdoptsTheSnapshot(): void
    {
        $requests = [];
        [$host, $in] = $this->scriptedHost($requests);
        $heard = [];
        $host->onEvent(static function (array $envelope) use (&$heard): void {
            $heard[] = $envelope;
        });

        // Mid-stream: one durable event advances the cursor, then the server
        // declares this session's feed shed — the subscription is dead.
        $in->emit('data', [$this->durableFrame(4)]);
        $in->emit('data', [$this->overflowFrame([
            'sessionId' => 'session-1',
            'dropped' => 2,
            'action' => 'resubscribe',
        ])]);
        $this->pump();

        $methods = \array_map(static fn (array $r): string => (string) ($r['method'] ?? ''), $requests);
        self::assertSame(['session.subscribe', 'session.get'], $methods, 'the notice re-issues the subscription, then stitches the older pages');
        $subscribe = (array) ($requests[0]['params'] ?? []);
        self::assertSame('session-1', $subscribe['sessionId']);
        self::assertArrayNotHasKey('afterSeq', $subscribe, 'the re-issue is unscoped — a replay from the cursor cannot heal what was shed');
        self::assertSame(RemoteSessionHost::SNAPSHOT_PAGE_ROWS, $subscribe['snapshotLimit'], 'the fresh window rides the page cap, as attach sends it');

        self::assertSame(7, $host->lastSeq(), 'the cursor sits on the reset snapshot, not the stale stream');
        self::assertSame(
            ['older prompt', 'fresh reply'],
            \array_map(static fn (Message $m): string => (string) $m->content, $host->history()),
            'the snapshot was adopted and stitched through the existing walk',
        );
        self::assertArrayNotHasKey('hasMoreOlder', $host->snapshot(), 'a fully-stitched reset snapshot carries no paging meta');
        self::assertSame(
            ['turn.completed', EventType::SERVER_OVERFLOW],
            \array_map(static fn (array $e): string => (string) ($e['type'] ?? ''), $heard),
            'the listeners still heard both frames; the heal did not swallow the notice',
        );
    }

    public function testAServerScopeOverflowWithoutASessionIdHealsThisSession(): void
    {
        // The socket outbox's shape: `dropped` counted, no session named —
        // every followed session pays, and this client follows one.
        $requests = [];
        [$host, $in] = $this->scriptedHost($requests);

        $in->emit('data', [$this->overflowFrame(['dropped' => 5, 'action' => 'resubscribe'])]);
        $this->pump();

        self::assertSame('session.subscribe', (string) ($requests[0]['method'] ?? ''), 'the unnamed notice is answered too');
        self::assertArrayNotHasKey('afterSeq', (array) ($requests[0]['params'] ?? []));
        self::assertSame(7, $host->lastSeq(), 'the reset snapshot was adopted');
    }

    public function testTheHostLostArmHealsTheSameWay(): void
    {
        $requests = [];
        [$host, $in] = $this->scriptedHost($requests);

        $in->emit('data', [$this->overflowFrame([
            'sessionId' => 'session-1',
            'dropped' => 0,
            'action' => 'host-lost',
        ])]);
        $this->pump();

        self::assertSame('session.subscribe', (string) ($requests[0]['method'] ?? ''), 'a dead host is the same recovery, a different sentence');
        self::assertSame(7, $host->lastSeq());
    }

    public function testAnOverflowNamingAnotherSessionIsIgnored(): void
    {
        $requests = [];
        [$host, $in] = $this->scriptedHost($requests);

        $in->emit('data', [$this->durableFrame(4)]);
        $in->emit('data', [$this->overflowFrame([
            'sessionId' => 'other-9',
            'dropped' => 3,
            'action' => 'resubscribe',
        ])]);
        $this->pump();

        self::assertSame([], $requests, 'a notice for a session this client does not follow is not its to heal');
        self::assertSame(4, $host->lastSeq(), 'the cursor stayed on this session stream');
        self::assertSame(
            ['stale row'],
            \array_map(static fn (Message $m): string => (string) $m->content, $host->history()),
            'the transcript stayed untouched',
        );
    }

    public function testAnOverflowBeforeAnySessionIsAttachedHealsNothing(): void
    {
        $requests = [];
        [$host, $in] = $this->scriptedHost($requests);
        (new \ReflectionProperty($host, 'sessionId'))->setValue($host, null);

        $in->emit('data', [$this->overflowFrame(['dropped' => 1, 'action' => 'resubscribe'])]);
        $this->pump();

        self::assertSame([], $requests, 'there is no subscription to re-issue before open() has chosen one');
    }
}

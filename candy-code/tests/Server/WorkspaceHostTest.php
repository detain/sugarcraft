<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\ConnectionTarget;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Server\Workspace\WorkspaceHostClient;
use SugarCraft\Code\Server\Workspace\WorkspaceHostProcess;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Support\OpcacheFlags;
use SugarCraft\Code\Support\UnixSocketPath;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * Roadmap O-7: multi-root `serve` — one workspace-host CHILD PROCESS per
 * project root behind the {@see Gateway}, because `Cli\Bootstrap`'s statics
 * make one process serve one root.
 *
 * These run real children (`php -r` → {@see WorkspaceHostProcess::main()}),
 * each with its own sandboxed HOME and the offline echo provider, and talk to
 * them through the gateway exactly as a browser would: the gateway's own
 * `workspace.*` methods, requests routed by `root` and by the sessions a host
 * answered for, a real turn forked inside a workspace host with its events
 * relayed back (tagged with their `root`), the per-client replay shield, a
 * killed host announced as `server.overflow` and restarted on the next
 * request, and closing one.
 */
final class WorkspaceHostTest extends TestCase
{
    use HomeSandboxTrait;

    private ProtocolFixture $fixture;

    private Gateway $gateway;

    private string $other;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('workspace hosts run forked turns: needs ext-pcntl and ext-posix');
        }
        $this->fixture = ProtocolFixture::new();
        $this->other = $this->fixture->dir . '/other';
        $home = $this->fixture->dir . '/home';
        \mkdir($this->other, 0o700, true);
        \mkdir($home, 0o700, true);
        $this->other = (string) \realpath($this->other);

        $this->gateway = Gateway::new(
            $this->fixture->dispatcher,
            ServerConfig::new($this->fixture->dir)->withRoot($this->fixture->root),
            'test',
            Loop::get(),
            $this->fixture->dir . '/run',
            ['HOME' => $home, 'CANDY_CODE_PROVIDER' => 'echo'],
        );
        $this->gateway->start();
    }

    protected function tearDown(): void
    {
        $this->gateway->stop('test over');
        LaunchContext::useConfigPath(null);
        LaunchContext::usePermissionMode(null);
        LaunchContext::useRestricted(false);
        LaunchContext::useModel(null);
        LaunchContext::useMaxCost(null);
        LaunchContext::useMaxTurns(null);
        $this->fixture->tearDown();
    }

    public function testTheGatewaysOwnMethodsNeedHelloAndListThePrimaryRoot(): void
    {
        $client = WireClient::open($this->gateway);
        $early = $client->request('workspace.list');
        self::assertSame(ErrorCode::NotInitialized->value, $early['error']['code']);

        $client->hello();
        $items = $client->call('workspace.list')['items'];

        self::assertCount(1, $items);
        self::assertSame((string) \realpath($this->fixture->root), $items[0]['root']);
        self::assertTrue($items[0]['primary']);
        self::assertSame('root_not_found', $client->request('workspace.open', ['root' => $this->fixture->dir . '/nope'])['error']['data']['kind']);
    }

    /** Regression: PHP cut the path of the host's socket, and it had no room of its own. */
    public function testAHostIsReachedBelowAStateDirectoryWithALongPath(): void
    {
        $short = '/tmp/wsl' . \bin2hex(\random_bytes(3));
        \mkdir($short, 0o700);
        UnixSocketPath::pinShortRootForTesting($short);
        $gateway = $this->gateway;
        $this->gateway = Gateway::new(
            $this->fixture->dispatcher,
            ServerConfig::new($this->fixture->dir)->withRoot($this->fixture->root),
            'test',
            Loop::get(),
            // What PHP leaves of the path is this directory itself.
            \str_pad($this->fixture->dir . '/', UnixSocketPath::limit(), 'r'),
            ['HOME' => $this->fixture->dir . '/home', 'CANDY_CODE_PROVIDER' => 'echo'],
        );
        try {
            $this->gateway->start();
            $opened = $this->call($this->client(), 'workspace.open', ['root' => $this->other]);
            self::assertIsInt($opened['pid']);
        } finally {
            $this->gateway->stop('test over');
            $this->gateway = $gateway;
            UnixSocketPath::pinShortRootForTesting(null);
            ProtocolFixture::removeTree($short);
        }
    }

    public function testARequestWithoutAnotherRootIsTheServersOwn(): void
    {
        $client = $this->client();

        $created = $client->call('session.create', ['root' => $this->fixture->root]);

        self::assertTrue($this->fixture->hub->isOpen($created['id']), 'the primary root\'s dispatcher answered');
        self::assertNull($this->gateway->rootOf($created['id']));
        self::assertSame([], $this->gateway->hostRoots(), 'no workspace host was started');
    }

    public function testAnotherRootRunsInItsOwnProcessAndATurnStreamsBackThroughTheGateway(): void
    {
        $client = $this->client();
        $opened = $this->call($client, 'workspace.open', ['root' => $this->other]);
        self::assertFalse($opened['primary']);
        self::assertIsInt($opened['pid']);
        self::assertNotSame(\getmypid(), $opened['pid'], 'the root runs in a child process');

        $created = $this->call($client, 'session.create', ['root' => $this->other]);
        $sessionId = (string) $created['id'];
        self::assertSame($this->other, $created['root']);
        self::assertSame($this->other, $this->gateway->rootOf($sessionId));
        self::assertFalse($this->fixture->hub->isOpen($sessionId), 'the primary root never saw it');

        $listed = $this->call($client, 'session.list', ['root' => $this->other]);
        self::assertContains($sessionId, \array_column($listed['items'], 'id'));

        $subscribed = $this->call($client, 'session.subscribe', ['sessionId' => $sessionId]);
        self::assertTrue($subscribed['reset']);
        $sent = $this->call($client, 'session.send', ['sessionId' => $sessionId, 'text' => 'hello from the gateway']);
        self::assertSame('started', $sent['admitted']);

        self::assertTrue($this->runUntil(static fn (): bool => $client->events('turn.completed') !== [], 30.0), 'the turn in the workspace host never completed');
        $completed = $client->events('turn.completed')[0];
        self::assertSame($sessionId, $completed['sessionId']);
        self::assertSame($this->other, $completed['root'], 'a relayed event names its root');
        self::assertSame('end_turn', $completed['data']['stopReason']);
        self::assertNotSame([], $client->events('assistant.completed'));

        $listing = \array_column($this->call($client, 'workspace.list')['items'], 'root');
        self::assertSame([(string) \realpath($this->fixture->root), $this->other], $listing);
    }

    /** The host is a PHP process of its own: it need not compile everything again. */
    public function testAWorkspaceHostRunsWithTheCompiledFileCache(): void
    {
        $home = $this->useHomeSandbox($this->fixture->dir . '/home-opcache');
        $saved = \getenv(OpcacheFlags::OPCACHE_OPT_OUT_ENV);
        \putenv(OpcacheFlags::OPCACHE_OPT_OUT_ENV);
        try {
            $flags = OpcacheFlags::forChild();
            if ($flags === [] || !\is_readable('/proc/self/cmdline')) {
                self::markTestSkipped('no opcache, or no /proc, on this host');
            }
            $opened = $this->call($this->client(), 'workspace.open', ['root' => $this->other]);
            $line = \str_replace("\0", ' ', (string) \file_get_contents('/proc/' . $opened['pid'] . '/cmdline'));
            $open = \array_map(static fn (string $fd): string => (string) @\readlink($fd), \glob('/proc/' . $opened['pid'] . '/fd/*') ?: []);
        } finally {
            \putenv(OpcacheFlags::OPCACHE_OPT_OUT_ENV . ($saved === false ? '' : '=' . $saved));
            $this->restoreHomeSandbox();
        }

        self::assertStringContainsString($home, \implode(' ', $flags));
        self::assertCount(1, \preg_grep('~/cache/opcache/[^/]+/in-use$~D', $open) ?: [], 'so that nobody deletes it');
        self::assertStringContainsString(\implode(' ', $flags) . ' -d display_errors=stderr -r ', $line);
    }

    public function testASecondSubscriberDoesNotReplayTheFirstOnesEventsToIt(): void
    {
        $a = $this->client('a');
        $sessionId = (string) $this->call($a, 'session.create', ['root' => $this->other])['id'];
        $this->call($a, 'session.subscribe', ['sessionId' => $sessionId]);
        $this->call($a, 'session.send', ['sessionId' => $sessionId, 'text' => 'one']);
        self::assertTrue($this->runUntil(static fn (): bool => $a->events('turn.completed') !== [], 30.0));

        $b = $this->client('b');
        $this->call($b, 'session.subscribe', ['sessionId' => $sessionId, 'afterSeq' => 0]);
        self::assertTrue($this->runUntil(static fn (): bool => $b->events('turn.completed') !== [], 10.0), 'the replay from seq 0 reached the new subscriber');
        $this->fixture->run(0.2);

        $seqs = \array_values(\array_filter(\array_column($a->events(), 'seq'), 'is_int'));
        self::assertSame($seqs, \array_values(\array_unique($seqs)), 'the first subscriber saw no durable event twice');
    }

    public function testAKilledHostIsAnnouncedAndTheNextRequestStartsAFreshOne(): void
    {
        $client = $this->client();
        $sessionId = (string) $this->call($client, 'session.create', ['root' => $this->other])['id'];
        $this->call($client, 'session.subscribe', ['sessionId' => $sessionId]);
        $pid = $this->gateway->host($this->other)?->pid();
        self::assertIsInt($pid);
        if (\is_dir('/proc/self/fd')) {
            self::assertStringStartsWith('socket:', (string) \readlink('/proc/' . $pid . '/fd/0'), 'its token came over nothing another process can open');
        }

        \posix_kill($pid, 9);
        self::assertTrue($this->runUntil(fn (): bool => $this->gateway->host($this->other) === null, 10.0), 'the gateway never noticed the host died');
        $overflow = $client->events('server.overflow');
        self::assertCount(1, $overflow);
        self::assertSame(['sessionId' => $sessionId, 'dropped' => 0, 'action' => 'host-lost'], $overflow[0]['data']);

        $again = $this->call($client, 'session.subscribe', ['sessionId' => $sessionId]);
        self::assertTrue($again['reset'], 'the session came back from its store in a fresh host');
        self::assertNotSame($pid, $this->gateway->host($this->other)?->pid());
    }

    public function testTheOverflowAnnounceKeepsAnAllDecimalSessionIdAString(): void
    {
        // R5-m2 (W7 ledger): PHP casts all-decimal string array keys to int,
        // so `Gateway::lost()` reads such a sessionId back as an int and the
        // wire would carry a JSON number without the (string) cast (fix at
        // ffffcce37). Real ids are hex, so the coercion only ever exercised
        // itself by collision luck (~0.35% of runs) — plant the canonical
        // integer-shaped key instead of waiting for the dice.
        $client = $this->client();
        $this->call($client, 'workspace.open', ['root' => $this->other]);
        $pid = $this->gateway->host($this->other)?->pid();
        self::assertIsInt($pid);

        $plantId = '1421987654321';
        $roots = new \ReflectionProperty(Gateway::class, 'sessionRoots');
        $subs = new \ReflectionProperty(Gateway::class, 'subscribers');
        $sessionRoots = $roots->getValue($this->gateway);
        $subscribers = $subs->getValue($this->gateway);
        $sessionRoots[$plantId] = $this->other;
        $subscribers[$plantId] = [$client->connection->id() => new ConnectionTarget($client->connection, $this->fixture->dispatcher)];
        $roots->setValue($this->gateway, $sessionRoots);
        $subs->setValue($this->gateway, $subscribers);

        \posix_kill($pid, 9);
        self::assertTrue($this->runUntil(fn (): bool => $this->gateway->host($this->other) === null, 10.0), 'the gateway never noticed the host died');
        $overflow = $client->events('server.overflow');
        self::assertCount(1, $overflow);
        self::assertSame(
            ['sessionId' => $plantId, 'dropped' => 0, 'action' => 'host-lost'],
            $overflow[0]['data'],
            'the integer-cast key must land on the wire as the subscribed string',
        );
    }

    public function testASessionRootRowSurvivesAHostLossSoAByIdRequestStillRoutes(): void
    {
        $client = $this->client();
        $sessionId = (string) $this->call($client, 'session.create', ['root' => $this->other])['id'];
        $this->call($client, 'session.subscribe', ['sessionId' => $sessionId]);
        \posix_kill((int) $this->gateway->host($this->other)?->pid(), 9);
        self::assertTrue($this->runUntil(fn (): bool => $this->gateway->host($this->other) === null, 10.0));

        self::assertSame($this->other, $this->gateway->rootOf($sessionId));
    }

    public function testTheSessionRootCapEvictsOnlyTheOldestIdleRow(): void
    {
        $this->capSessionRoots(3);
        foreach (['a', 'b', 'c'] as $id) {
            $this->bind($id, '/idle');
        }
        $this->gateway->rootOf('a'); // touch: now b is the oldest
        $this->bind('d', '/idle');

        self::assertNull($this->gateway->rootOf('b'));
        self::assertSame('/idle', $this->gateway->rootOf('a'));
        self::assertSame('/idle', $this->gateway->rootOf('c'));
        self::assertSame('/idle', $this->gateway->rootOf('d'));
    }

    public function testARowWithALiveSubscriberIsNeverEvicted(): void
    {
        $client = $this->client();
        $this->capSessionRoots(2);
        $subs = new \ReflectionProperty(Gateway::class, 'subscribers');
        $subs->setValue($this->gateway, ['old' => [$client->connection->id() => $client->connection]]);
        $this->bind('old', '/idle');
        $this->bind('x', '/idle');
        $this->bind('y', '/idle');

        self::assertSame('/idle', $this->gateway->rootOf('old'));
        self::assertNull($this->gateway->rootOf('x'));
        self::assertSame('/idle', $this->gateway->rootOf('y'));
    }

    private function capSessionRoots(int $max): void
    {
        (new \ReflectionProperty(Gateway::class, 'maxSessionRoots'))->setValue($this->gateway, $max);
    }

    private function bind(string $sessionId, string $root): void
    {
        (new \ReflectionMethod(Gateway::class, 'bindSession'))->invoke($this->gateway, $sessionId, $root);
    }

    public function testClosingAWorkspaceStopsItsHost(): void
    {
        $client = $this->client();
        $this->call($client, 'workspace.open', ['root' => $this->other]);
        $pid = $this->gateway->host($this->other)?->pid();
        self::assertIsInt($pid);

        self::assertTrue($this->call($client, 'workspace.close', ['root' => $this->other])['closed']);

        self::assertSame([], $this->gateway->hostRoots());
        self::assertFalse(\posix_kill($pid, 0), 'the child was reaped');
        self::assertSame('primary_root', $client->request('workspace.close', ['root' => $this->fixture->root])['error']['data']['kind']);
    }

    /**
     * Regression (b57c0588fd): the rejection arm of workspace.close's
     * server.health probe calls $this->send(), so it must not be a static
     * closure. A static one threw "Using $this when not in object context"
     * inside the promise chain and the client was never answered.
     */
    public function testARejectedHealthProbeOnCloseAnswersWorkspaceFailed(): void
    {
        // A host with no child whose RPC is already closed, so server.health rejects.
        $rpc = (new \ReflectionClass(RemoteSessionHost::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(RemoteSessionHost::class, 'open'))->setValue($rpc, false);
        (new \ReflectionProperty(RemoteSessionHost::class, 'closeReason'))->setValue($rpc, 'host connection lost');
        $hostClass = new \ReflectionClass(WorkspaceHostClient::class);
        $host = $hostClass->newInstanceWithoutConstructor();
        $hostClass->getProperty('running')->setValue($host, true);
        \Closure::bind(function () use ($rpc): void {
            $this->rpc = $rpc;
        }, $host, WorkspaceHostClient::class)();
        (new \ReflectionProperty(Gateway::class, 'hosts'))->setValue($this->gateway, [$this->other => $host]);

        $client = $this->client();
        $client->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => 'close-1', 'method' => 'workspace.close', 'params' => ['root' => $this->other]]));
        self::assertTrue($this->runUntil(static fn (): bool => $client->response('close-1') !== null, 5.0), 'workspace.close was never answered');

        $reply = (array) $client->response('close-1');
        self::assertSame('workspace_failed', $reply['error']['data']['kind'] ?? null, (string) \json_encode($reply));
        self::assertStringContainsString('host connection lost', (string) ($reply['error']['message'] ?? ''));
        self::assertSame([$this->other], $this->gateway->hostRoots(), 'a failed probe does not retire the host');
    }

    public function testTheSpawnLineCarriesTheServersSessionSettings(): void
    {
        $config = ServerConfig::new('/state')->withMaxOpenSessions(3)->withMaxConcurrentTurns(2)->withAskTimeoutSeconds(9.5)->withAllowBypass(true);
        $settings = WorkspaceHostProcess::settingsFor($config, '/r', '/s.sock', 'tok', 'v1');

        $back = WorkspaceHostProcess::configFrom($settings);

        self::assertSame('/r', $back->root);
        self::assertSame(3, $back->maxOpenSessions);
        self::assertSame(2, $back->maxConcurrentTurns);
        self::assertSame(9.5, $back->askTimeoutSeconds);
        self::assertTrue($back->allowBypass);
        self::assertSame($config->permissionMode, $back->permissionMode);
    }

    /** The other project's sessions are the server's: its `--config` file and its other flags hold for them. */
    public function testAHostTakesOverTheCommandLineOfTheServer(): void
    {
        $config = $this->fixture->dir . '/server.json';
        \file_put_contents($config, '{"permissionMode": "plan", "permissionRules": [{"pattern": "Bash(only-here *)", "action": "deny"}]}');
        LaunchContext::useConfigPath($config);
        LaunchContext::usePermissionMode('accept-edits');
        LaunchContext::useRestricted(true);
        LaunchContext::useModel('typed-model');
        LaunchContext::useMaxCost('2.50');
        LaunchContext::useMaxTurns('7');
        $settings = WorkspaceHostProcess::settingsFor(ServerConfig::new('/state'), '/r', '/s.sock', 'tok', 'v1');
        self::assertSame(['config' => $config, 'restricted' => true, 'model' => 'typed-model', 'maxCost' => '2.50', 'maxTurns' => '7', 'permissionMode' => 'accept-edits'], $settings['launch']);

        $client = $this->client();
        $sessionId = (string) $this->call($client, 'session.create', ['root' => $this->other])['id'];
        $rules = $this->call($client, 'permission.rules', ['sessionId' => $sessionId]);

        self::assertStringContainsString('only-here', (string) \json_encode($rules));
    }

    public function testWithoutTheConfigFileOfTheServerNoHostStarts(): void
    {
        LaunchContext::useConfigPath($this->fixture->dir . '/gone.json');
        $client = $this->client();

        $client->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => 'open-1', 'method' => 'workspace.open', 'params' => ['root' => $this->other]]));
        self::assertTrue($this->runUntil(static fn (): bool => $client->response('open-1') !== null, 5.0));

        self::assertStringContainsString('gone.json, which the session that started this was launched with (--config), cannot be read', (string) \json_encode($client->response('open-1'), \JSON_UNESCAPED_SLASHES));
        self::assertSame([], $this->gateway->hostRoots());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function client(string $id = 'c1'): WireClient
    {
        $client = WireClient::open($this->gateway, $id);
        $client->hello();

        return $client;
    }

    /**
     * A call that may be answered later (it waits on a child): run the loop
     * until its response arrives.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function call(WireClient $client, string $method, array $params = []): array
    {
        $client->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => $id = 'w' . \bin2hex(\random_bytes(4)), 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params]));
        self::assertTrue($this->runUntil(static fn (): bool => $client->response($id) !== null, 40.0), $method . ' was never answered');
        $response = (array) $client->response($id);
        self::assertArrayHasKey('result', $response, $method . ' failed: ' . \json_encode($response));

        return (array) $response['result'];
    }

    private function runUntil(\Closure $condition, float $timeout = 10.0): bool
    {
        $deadline = \microtime(true) + $timeout;
        while (!$condition()) {
            if (\microtime(true) >= $deadline) {
                return false;
            }
            $this->fixture->run(0.02);
        }

        return true;
    }
}

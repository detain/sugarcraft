<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use Ratchet\Client\Connector as WsConnector;
use Ratchet\Client\WebSocket;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\EventLoop\Loop;
use React\Http\Browser;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\Serve;
use SugarCraft\Code\Server\Auth\AuthContext;
use SugarCraft\Code\Server\Auth\TokenStore;
use SugarCraft\Code\Server\Http\DirectClient;
use SugarCraft\Code\Server\Server;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;

/**
 * Who can browse the filesystem through a server started with no flags, over
 * real sockets: a program on this machine that signed in, and nobody else —
 * not a page of another site using the owner's browser, not a name re-pointed
 * at 127.0.0.1, not somebody behind a proxy the server was not told about.
 *
 * Every attempt here carries the owner token, so what refuses it is the rule
 * under test and not a missing credential.
 */
final class DirBrowseReachTest extends TestCase
{
    private const OWNER_TOKEN = 'feedfacefeedfacefeedfacefeedfacefeedfacefeedfacefeedfacefeedface';

    private ProtocolFixture $fixture;

    private Gateway $gateway;

    private Server $server;

    private int $port;

    /**
     * @param list<string>         $flags
     * @param array<string, mixed> $user the user's settings
     */
    private function serve(array $flags = [], array $user = []): void
    {
        $config = Serve::config(ArgvParser::parse(['candy-code', 'serve', '--port', '0', ...$flags]), [], $user);
        $this->fixture = ProtocolFixture::new($config);
        $config = $config->withRoot($this->fixture->root)->withStateDir($this->fixture->dir . '/state');
        $this->gateway = Gateway::new($this->fixture->dispatcher, $config, 'test', Loop::get(), $this->fixture->dir . '/run');
        $this->server = Server::new(
            $config,
            AuthContext::new(TokenStore::new('/nonexistent')->withOverride(self::OWNER_TOKEN)),
            null,
            $this->gateway,
            Loop::get(),
        );
        $this->server->start();
        $this->port = (int) $this->server->port();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        $this->gateway->stop('test over');
        $timer = Loop::addTimer(0.05, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($timer);
        $this->fixture->tearDown();
    }

    public function testAClientOnThisMachineBrowsesTheWholeFilesystem(): void
    {
        $this->serve();
        $socket = $this->connected();

        self::assertSame(['enabled' => true, 'root' => '/', 'reason' => null], $this->hello($socket)['features']['dirBrowse']);
        $listing = $this->call($socket, 'fs.listDirs', ['path' => $this->fixture->dir])['result'] ?? [];
        self::assertContains('project', \array_column($listing['entries'] ?? [], 'name'));
        $opened = $this->call($socket, 'workspace.open', ['root' => $this->fixture->root, 'browse' => true]);
        self::assertTrue($opened['result']['primary'] ?? null);
        $socket->close();
    }

    public function testAPageOfAnotherSiteCannotOpenASocket(): void
    {
        $this->serve();
        $origins = [
            'https://evil.example',
            'null',
            // Another program of this machine that serves pages is another site too.
            'http://127.0.0.1:' . ($this->port === 65535 ? 1024 : $this->port + 1),
            'http://localhost',
            'http://localhost:' . $this->port,
        ];
        foreach ($origins as $origin) {
            self::assertStringContainsString('403', $this->refusal(['Origin' => $origin]), $origin);
        }
        foreach (['evil.example', 'evil.example:' . $this->port, '127.0.0.1.nip.io:' . $this->port] as $host) {
            // What a page sends after its own name was re-pointed at 127.0.0.1.
            self::assertStringContainsString('421', $this->refusal(['Host' => $host, 'Origin' => 'http://' . $host]), $host);
        }
    }

    /** A page can make the browser send plain requests anywhere; none of them is a listing. */
    public function testNoPlainRequestAnswersIt(): void
    {
        $this->serve();
        $browser = (new Browser())->withRejectErrorResponse(false)->withTimeout(5.0);
        $url = 'http://127.0.0.1:' . $this->port;
        $headers = ['Authorization' => 'Bearer ' . self::OWNER_TOKEN, 'Content-Type' => 'application/json', 'Origin' => $url];
        $body = (string) \json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'fs.listDirs', 'params' => ['path' => $this->fixture->dir]]);
        foreach (['/ws', '/api/fs.listDirs', '/api/rpc'] as $path) {
            foreach ([$browser->get($url . $path, $headers), $browser->post($url . $path, $headers, $body)] as $request) {
                $response = $this->settle($request);
                self::assertStringNotContainsString('entries', (string) $response->getBody(), $path);
                self::assertGreaterThanOrEqual(400, $response->getStatusCode(), $path);
            }
        }
    }

    public function testAForwardedConnectionIsNotLocal(): void
    {
        $this->serve();
        foreach (DirectClient::FORWARDING_HEADERS as $header) {
            $this->assertRefused([$header => '203.0.113.9'], $header);
        }
    }

    /**
     * Every way to ask or not, on a server only this machine can reach and on
     * one with a name of its own.
     *
     * @return iterable<string, array{list<string>, array<string, mixed>, bool}>
     */
    public static function waysToAsk(): iterable
    {
        foreach (['no flag' => [], '--allow' => ['--allow-dir-browse'], '--no' => ['--no-dir-browse']] as $flag => $flags) {
            foreach (['unset' => [], 'true' => ['server.dirBrowse' => true], 'false' => ['server.dirBrowse' => false]] as $setting => $user) {
                foreach (['no root', 'root by flag', 'root by setting'] as $root) {
                    foreach (['local' => [], 'reachable' => ['--allowed-host', 'dev.example.com']] as $server => $more) {
                        yield "$flag, setting $setting, $root, $server" => [
                            [...$flags, ...$more, ...($root === 'root by flag' ? ['--browse-root', '{named}'] : [])],
                            [...$user, ...($root === 'root by setting' ? ['server.browseRoot' => '{named}'] : [])],
                            $server === 'local',
                        ];
                    }
                }
            }
        }
    }

    /**
     * Who may browse what: a direct client of a local server the whole
     * filesystem, asked for or not, everybody else the home directory and only
     * where it was asked for; a named root holds for all.
     *
     * @param list<string>         $flags
     * @param array<string, mixed> $user
     *
     * @dataProvider waysToAsk
     */
    public function testWhatEachClientMayBrowse(array $flags, array $user, bool $local): void
    {
        $named = (string) \realpath(\sys_get_temp_dir());
        $put = static fn (mixed $value): mixed => $value === '{named}' ? $named : $value;
        $asked = match (true) {
            \in_array('--no-dir-browse', $flags, true) => false,
            \in_array('--allow-dir-browse', $flags, true) => true,
            default => $user['server.dirBrowse'] ?? null,
        };
        $root = \in_array('{named}', [...$flags, ...$user], true) ? $named : null;
        $home = (string) \realpath((string) \getenv('HOME'));
        self::assertNotSame('/', $home);

        $this->serve(\array_map($put, $flags), \array_map($put, $user));
        $expected = $local ? [
            'a program here' => [[], $asked === false ? null : $root ?? '/'],
            'a proxy' => [['X-Forwarded-For' => '203.0.113.9'], $asked === true ? $root ?? $home : null],
        ] : [
            'a program here' => [[], $asked === true ? $root ?? $home : null],
            'another host' => [['Host' => 'dev.example.com', 'Origin' => 'https://dev.example.com', 'X-Forwarded-For' => '203.0.113.9'], $asked === true ? $root ?? $home : null],
        ];
        foreach ($expected as $who => [$headers, $sees]) {
            $socket = $this->connected($headers);
            $feature = $this->hello($socket)['features']['dirBrowse'];
            self::assertSame([$sees !== null, $sees], [$feature['enabled'], $feature['root']], $who);
            $outside = $this->call($socket, 'fs.listDirs', ['path' => '/']);
            self::assertSame(match ($sees) {
                null => 'dir_browse_disabled',
                '/' => null,
                default => 'outside_browse_root',
            }, $outside['error']['data']['kind'] ?? null, $who);
            $socket->close();
        }
    }

    public function testAskedForWithARootAForwardedConnectionBrowsesThatRoot(): void
    {
        $root = (string) \realpath(\sys_get_temp_dir());
        $this->serve(['--allow-dir-browse', '--browse-root', $root]);
        $socket = $this->connected(['X-Forwarded-For' => '203.0.113.9']);

        self::assertSame(['enabled' => true, 'root' => $root, 'reason' => null], $this->hello($socket)['features']['dirBrowse']);
        self::assertSame('outside_browse_root', $this->call($socket, 'fs.listDirs', ['path' => '/'])['error']['data']['kind'] ?? null);
        $socket->close();
    }

    /** @param array<string, string> $headers */
    private function assertRefused(array $headers, string $what): void
    {
        $socket = $this->connected($headers);
        $feature = $this->hello($socket)['features']['dirBrowse'];
        self::assertSame([false, null], [$feature['enabled'], $feature['root']], $what);
        self::assertStringContainsString('server.dirBrowse', $feature['reason'] ?? '', 'what turns it on: ' . $what);
        self::assertSame('dir_browse_disabled', $this->call($socket, 'fs.listDirs')['error']['data']['kind'] ?? null, $what);
        $opened = $this->call($socket, 'workspace.open', ['root' => $this->fixture->root, 'browse' => true]);
        self::assertSame('dir_browse_disabled', $opened['error']['data']['kind'] ?? null, $what);
        $socket->close();
    }

    /** @param array<string, string> $headers */
    private function connected(array $headers = []): WebSocket
    {
        $socket = $this->connect($headers);
        self::assertInstanceOf(WebSocket::class, $socket, $socket instanceof \Throwable ? $socket->getMessage() : '');

        return $socket;
    }

    /** @param array<string, string> $headers */
    private function refusal(array $headers): string
    {
        $result = $this->connect($headers);
        if ($result instanceof WebSocket) {
            $result->close();
            self::fail('the upgrade was accepted: ' . \json_encode($headers));
        }

        return $result->getMessage();
    }

    /** @param array<string, string> $headers */
    private function connect(array $headers): WebSocket|\Throwable
    {
        $headers += ['Origin' => 'http://127.0.0.1:' . $this->port, 'Authorization' => 'Bearer ' . self::OWNER_TOKEN];

        return $this->settle((new WsConnector(Loop::get()))('ws://127.0.0.1:' . $this->port . '/ws', [ServerConfig::SUBPROTOCOL], $headers));
    }

    /** @return array<string, mixed> */
    private function hello(WebSocket $socket): array
    {
        return $this->call($socket, 'server.hello', ['minProtocol' => 1, 'maxProtocol' => 1, 'client' => ['name' => 'test', 'version' => '1', 'platform' => 'test']])['result'] ?? [];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> the response with this call's id
     */
    private function call(WebSocket $socket, string $method, array $params = []): array
    {
        $id = $method . '-' . \bin2hex(\random_bytes(3));
        $answer = new Deferred();
        $listener = static function (MessageInterface $message) use ($id, $answer): void {
            $decoded = (array) \json_decode((string) $message, true);
            if (($decoded['id'] ?? null) === $id) {
                $answer->resolve($decoded);
            }
        };
        $socket->on('message', $listener);
        $socket->send((string) \json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params]));
        $response = $this->settle($answer->promise());
        $socket->removeListener('message', $listener);
        self::assertIsArray($response, $method);

        return $response;
    }

    /** Run the shared loop until $promise settles: its value, or the Throwable it rejected with. */
    private function settle(PromiseInterface $promise): mixed
    {
        $done = false;
        $result = null;
        $finish = static function (mixed $value) use (&$done, &$result): void {
            $done = true;
            $result = $value;
            Loop::stop();
        };
        $promise->then($finish, $finish);
        if (!$done) {
            $timer = Loop::addTimer(10.0, static fn () => Loop::stop());
            Loop::run();
            Loop::cancelTimer($timer);
        }
        self::assertTrue($done, 'the transport did not answer');

        return $result;
    }
}

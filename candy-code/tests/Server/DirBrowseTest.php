<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Stream\ThroughStream;
use SugarCraft\Code\Host\InProcessPeer;
use SugarCraft\Code\Protocol\DirBrowseAccess;
use SugarCraft\Code\Protocol\Methods\ServerMethods;
use SugarCraft\Code\Protocol\Schema\MethodSchemas;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\Code\Server\Ws\ProtocolPendingHandler;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryReads;
use SugarCraft\Code\Support\ForkedWork;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\AwaitsForkedWorkTrait;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Code\Tests\Support\HostProc;

/**
 * The web UI's new-session directory picker. Off, `fs.listDirs` and a
 * browse-rooted `workspace.open` refuse and `server.hello` says so; on, it
 * lists directory names under the browse root and nothing outside it, and a
 * session can be started in a picked root. Who may reach it over a real socket
 * is {@see DirBrowseReachTest}'s.
 */
final class DirBrowseTest extends TestCase
{
    use AwaitsForkedWorkTrait;

    private ?ProtocolFixture $fixture = null;

    private ?Gateway $gateway = null;

    protected function tearDown(): void
    {
        $this->gateway?->stop('test over');
        $this->fixture?->tearDown();
        if ($this->base !== '') {
            ProtocolFixture::removeTree($this->base);
        }
    }

    private string $tmp = '';

    private string $base = '';

    private function serve(bool $browse): WireClient
    {
        // Answers are read in the next statement, but where a test waits for a child.
        ForkedWork::inlineForTesting(true);
        // The browse root is the temp directory, so it holds both the picker's
        // tree and the fixture's own project root.
        $this->tmp = (string) \realpath(\sys_get_temp_dir());
        $this->base = $this->tmp . '/crush-dirbrowse-' . \bin2hex(\random_bytes(6));
        \mkdir($this->base . '/projects/app/.git', 0o700, true);
        \mkdir($this->base . '/projects/notes', 0o700, true);
        \mkdir($this->base . '/projects/.cache', 0o700, true);
        \file_put_contents($this->base . '/projects/secret.txt', 'never listed');

        $config = ServerConfig::new($this->base . '/state');
        if ($browse) {
            $config = $config->withDirBrowse(true)->withBrowseRoot($this->tmp);
        }
        $this->fixture = ProtocolFixture::new($config);
        $home = $this->base . '/home';
        \mkdir($home, 0o700, true);
        $this->gateway = Gateway::new(
            $this->fixture->dispatcher,
            $config->withRoot($this->fixture->root),
            'test',
            Loop::get(),
            $this->fixture->dir . '/run',
            ['HOME' => $home, 'CANDY_CODE_PROVIDER' => 'echo'],
        );
        $this->gateway->start();
        $client = WireClient::open($this->gateway, 'c1');
        $client->hello();

        return $client;
    }

    public function testOffItRefusesAndTheHelloSaysSo(): void
    {
        $client = $this->serve(false);

        $hello = WireClient::open($this->gateway, 'c2')->hello();
        self::assertSame(['enabled' => false, 'root' => null, 'reason' => null], $hello['features']['dirBrowse']);

        $refused = $client->request('fs.listDirs');
        self::assertSame('dir_browse_disabled', $refused['error']['data']['kind']);
        self::assertStringContainsString('--allow-dir-browse', $refused['error']['message']);
        self::assertSame('dir_browse_disabled', $client->request('workspace.open', ['root' => $this->fixture->root, 'browse' => true])['error']['data']['kind']);
    }

    /** A viewer reads what it was shared, not where the owner's projects live. */
    public function testAReadOnlyClientIsRefusedAndNotToldTheRoot(): void
    {
        $this->serve(true);
        foreach ([[['read'], 'forbidden'], [['read', 'write'], 'owner_only']] as $i => [$scopes, $kind]) {
            $viewer = WireClient::open($this->gateway, 'v' . $i, 'viewer', $scopes, 'tok' . $i);
            self::assertSame(['enabled' => false, 'root' => null, 'reason' => null], $viewer->hello()['features']['dirBrowse'], \implode('+', $scopes));

            $refused = $viewer->request('fs.listDirs', ['path' => $this->base]);
            self::assertSame($kind, $refused['error']['data']['kind'] ?? null, \implode('+', $scopes));
            self::assertStringNotContainsString($this->tmp, (string) \json_encode($refused));
        }
    }

    /**
     * On only because the server looked local, the picker answers neither a
     * socket that is not known to come from this machine nor a server whose
     * configuration has since stopped saying so.
     */
    public function testWhatNobodyAskedForNeedsADirectConnection(): void
    {
        $config = ServerConfig::new('/x')->withDirBrowse(true, localOnly: true)->withBrowseRoot((string) \realpath(\sys_get_temp_dir()));
        $peer = static fn (bool $direct, string $principal = 'cookie'): Connection => new Connection('c', $principal, new ThroughStream(), new ThroughStream(), new ProtocolPendingHandler(), 1024, direct: $direct);

        self::assertTrue(DirBrowseAccess::allows($config, $peer(true)));
        self::assertFalse(DirBrowseAccess::allows($config, $peer(false)), 'a forwarded or unknown socket');
        self::assertFalse(DirBrowseAccess::allows($config, $peer(true, 'viewer')));
        self::assertFalse(DirBrowseAccess::allows($config, InProcessPeer::new()), 'a chat bundle speaks for people elsewhere');
        self::assertFalse(DirBrowseAccess::allows($config->withAllowedHosts(['dev.example.com']), $peer(true)));
        self::assertTrue(DirBrowseAccess::allows($config->withDirBrowse(true), $peer(false)), 'asked for, it is for every owner client');
        self::assertFalse(DirBrowseAccess::allows($config->withDirBrowse(false), $peer(true)));
    }

    /** One on a network share whose server is gone, say. */
    public function testADirectoryThatDoesNotAnswerIsRefusedAsSlowWhileOthersAreListed(): void
    {
        $client = $this->serve(true);
        $dead = $this->base . '/projects/app';
        ForkedWork::inlineForTesting(false);
        DirectoryReads::beforeLookForTesting(static function (string $path) use ($dead): void {
            while ($path === $dead) {
                \sleep(60);
            }
        });
        try {
            self::assertSame(['missing' => true], $client->request('fs.listDirs', ['path' => $dead]), 'not waited for');
            self::assertSame(['app', 'notes'], \array_column($client->call('fs.listDirs', ['path' => $this->base . '/projects'])['entries'], 'name'));
            try {
                $client->call('fs.listDirs', ['path' => $dead]);
                self::fail('it was listed');
            } catch (\LogicException $e) {
                self::assertStringContainsString('dir_slow', $e->getMessage());
            }
            self::awaitForkedWork();
        } finally {
            DirectoryReads::beforeLookForTesting(null);
        }
    }

    public function testItListsDirectoryNamesUnderTheBrowseRoot(): void
    {
        $client = $this->serve(true);
        $root = $this->tmp;

        $hello = WireClient::open($this->gateway, 'c2')->hello();
        self::assertSame(['enabled' => true, 'root' => $root, 'reason' => null], $hello['features']['dirBrowse']);
        $schema = MethodSchemas::result(ServerMethods::HELLO);
        self::assertNotNull($schema);
        self::assertSame([], ProtocolSchema::errors($hello, $schema, ServerMethods::HELLO));

        $top = $client->call('fs.listDirs');
        self::assertSame($root, $top['root']);
        self::assertSame($root, $top['path']);
        self::assertNull($top['parent']);

        $name = \basename($this->base);
        $listing = $client->call('fs.listDirs', ['path' => $name . '/projects']);
        self::assertSame(HostFs::slashed($this->base . '/projects'), HostFs::slashed($listing['path']));
        self::assertSame(HostFs::slashed($this->base), HostFs::slashed($listing['parent']));
        self::assertSame(['app', 'notes'], \array_column($listing['entries'], 'name'), 'no file, no dot-dir');
        self::assertSame([true, false], \array_column($listing['entries'], 'project'));
        self::assertStringNotContainsString('secret.txt', (string) \json_encode($listing));
        self::assertSame(['notes'], \array_column($client->call('fs.listDirs', ['path' => $this->base . '/projects', 'filter' => ' NOT '])['entries'], 'name'));
        self::assertSame(-32602, $client->request('fs.listDirs', ['filter' => \str_repeat('x', DirectoryBrowser::MAX_FILTER_LENGTH + 1)])['error']['code'] ?? null);
        $resultSchema = MethodSchemas::result('fs.listDirs');
        self::assertNotNull($resultSchema);
        self::assertSame([], ProtocolSchema::errors($listing, $resultSchema, 'fs.listDirs'));

        self::assertSame(['.cache', 'app', 'notes'], \array_column($client->call('fs.listDirs', ['path' => $this->base . '/projects', 'showHidden' => true])['entries'], 'name'));
    }

    public function testNothingOutsideTheBrowseRoot(): void
    {
        $client = $this->serve(true);
        // An absolute directory outside the root that EXISTS on this host: a
        // missing one is (rightly) dir_not_found before it is out of bounds.
        $outside = HostProc::windows() ? (string) (\getenv('SystemRoot') ?: 'C:\\Windows') : '/etc';

        foreach (['..', $outside, $this->base . '/projects/../../..'] as $path) {
            $refused = $client->request('fs.listDirs', ['path' => $path]);
            self::assertSame('outside_browse_root', $refused['error']['data']['kind'] ?? null, $path);
        }
        self::assertSame('dir_not_found', $client->request('fs.listDirs', ['path' => $this->base . '/projects/nope'])['error']['data']['kind']);
        self::assertSame('outside_browse_root', $client->request('workspace.open', ['root' => $outside, 'browse' => true])['error']['data']['kind']);
    }

    public function testPickingTheServersOwnRootIsThePrimaryWorkspace(): void
    {
        $client = $this->serve(true);

        $opened = $client->call('workspace.open', ['root' => $this->fixture->root, 'browse' => true]);
        self::assertTrue($opened['primary']);
        $created = $client->call('session.create', ['root' => $this->fixture->root]);
        self::assertTrue($this->fixture->hub->isOpen($created['id']), 'the server\'s own dispatcher answered');
        self::assertSame([], $this->gateway->hostRoots());
    }

    public function testASessionStartsInAPickedRoot(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('workspace hosts run forked turns: needs ext-pcntl and ext-posix');
        }
        $client = $this->serve(true);
        $picked = $this->base . '/projects/notes';

        $opened = $this->await($client, 'workspace.open', ['root' => $picked, 'browse' => true]);
        self::assertFalse($opened['primary']);
        self::assertSame($picked, $opened['root']);

        $created = $this->await($client, 'session.create', ['root' => $picked]);
        self::assertSame($picked, $created['root']);
        self::assertSame($picked, $this->gateway->rootOf($created['id']));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function await(WireClient $client, string $method, array $params): array
    {
        $id = 'w' . \bin2hex(\random_bytes(4));
        $client->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]));
        $deadline = \microtime(true) + 40.0;
        while ($client->response($id) === null && \microtime(true) < $deadline) {
            $this->fixture?->run(0.02);
        }
        $response = (array) $client->response($id);
        self::assertArrayHasKey('result', $response, $method . ' failed: ' . \json_encode($response));

        return (array) $response['result'];
    }
}

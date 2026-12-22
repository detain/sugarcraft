<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\Schema\MethodSchemas;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Server\Workspace\RecentDirectories;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * `workspace.recent`: where the web UI's directory picker opens, read from the
 * sessions every candy-code of this user stored.
 */
final class WorkspaceRecentTest extends TestCase
{
    private ProtocolFixture $fixture;

    private string $base;

    private ?Gateway $gateway = null;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
        $this->base = (string) \realpath($this->fixture->dir);
        foreach (['alpha', 'beta', 'gamma'] as $name) {
            \mkdir($this->base . '/work/' . $name, 0o700, true);
        }
    }

    protected function tearDown(): void
    {
        $this->gateway?->stop('test over');
        $this->fixture->tearDown();
    }

    public function testTheNewestDirectoryComesFirstAndEachIsNamedOnce(): void
    {
        $this->session('a1', '/work/alpha', '2026-12-01 08:00:00');
        $this->session('b1', '/work/beta', '2026-12-03 08:00:00');
        $this->session('a2', '/work/alpha', '2026-12-05 08:00:00');
        $this->session('b2', '/work/beta', '2026-12-02 08:00:00', 'branch');

        $answer = $this->client($this->base)->call('workspace.recent');

        self::assertSame([
            ['root' => $this->base . '/work/alpha', 'name' => 'alpha', 'lastUsedAt' => '2026-12-05 08:00:00', 'sessions' => 2, 'exists' => true, 'primary' => false, 'running' => false],
            ['root' => $this->base . '/work/beta', 'name' => 'beta', 'lastUsedAt' => '2026-12-03 08:00:00', 'sessions' => 2, 'exists' => true, 'primary' => false, 'running' => false],
        ], $answer['items']);
        $schema = MethodSchemas::result('workspace.recent');
        self::assertNotNull($schema);
        self::assertSame([], ProtocolSchema::errors($answer, $schema, 'workspace.recent'));
    }

    public function testRunsOfAgentsAndRowsWithNoDirectoryAreNotUses(): void
    {
        $this->session('main', '/work/alpha', '2026-12-01 08:00:00');
        $this->session('bg', '/work/beta', '2026-12-04 08:00:00', 'background');
        $child = $this->fixture->store->createChildSession('main', SessionKind::Subagent, 'explore', null, 'p', 'm', 'child');
        $this->update($child, $this->base . '/work/gamma', '2026-12-05 08:00:00', 'subagent');
        $this->fixture->store->createSession('nowhere', 'p', 'm');

        $items = $this->client($this->base)->call('workspace.recent')['items'];

        self::assertSame([['alpha', 1]], \array_map(static fn (array $item): array => [$item['name'], $item['sessions']], $items));
    }

    public function testADirectoryThatIsGoneIsListedAsGone(): void
    {
        $this->session('gone', '/work/deleted', '2026-12-09 08:00:00');
        $this->session('here', '/work/alpha', '2026-12-01 08:00:00');

        $items = $this->client($this->base)->call('workspace.recent')['items'];

        self::assertSame([$this->base . '/work/deleted' => false, $this->base . '/work/alpha' => true], \array_column($items, 'exists', 'root'));
    }

    public function testNothingOutsideTheBrowseRootIsNamed(): void
    {
        \mkdir($this->base . '/elsewhere');
        \symlink($this->base . '/elsewhere', $this->base . '/work/way-out');
        \symlink($this->base . '/work/alpha', $this->base . '/work/same');
        $this->session('out', '/elsewhere', '2026-12-09 08:00:00');
        $this->session('out-gone', '/no-such-place', '2026-12-08 08:00:00');
        $this->session('sibling', '/work-other', '2026-12-08 08:00:00');
        $this->session('link', '/work/way-out', '2026-12-07 08:00:00');
        $this->session('one', '/work/alpha', '2026-12-06 08:00:00');
        $this->session('other-spelling', '/work/same', '2026-12-05 08:00:00');

        $items = $this->client($this->base . '/work')->call('workspace.recent')['items'];

        self::assertSame([$this->base . '/work/alpha' => 2], \array_column($items, 'sessions', 'root'));
    }

    public function testItSaysWhichOneIsTheServersOwnAndStopsAtTheLimit(): void
    {
        $own = (string) \realpath($this->fixture->root);
        $this->session('own', \substr($own, \strlen($this->base)), '2026-12-01 08:00:00');
        $this->session('a', '/work/alpha', '2026-12-03 08:00:00');
        $this->session('b', '/work/beta', '2026-12-02 08:00:00');
        $client = $this->client($this->base);

        $items = $client->call('workspace.recent')['items'];
        self::assertSame([$own => true], \array_filter(\array_column($items, 'primary', 'root')));
        self::assertSame([$own => true], \array_filter(\array_column($items, 'running', 'root')));
        self::assertSame(['alpha', 'beta'], \array_column($client->call('workspace.recent', ['limit' => 2])['items'], 'name'));
        foreach ([0, RecentDirectories::MAX_LIMIT + 1, 'ten'] as $limit) {
            self::assertSame(ErrorCode::InvalidParams->value, $client->request('workspace.recent', ['limit' => $limit])['error']['code'] ?? null);
        }
    }

    public function testItIsRefusedWhereThePickerIs(): void
    {
        $this->session('a', '/work/alpha', '2026-12-03 08:00:00');

        $off = $this->client(null)->request('workspace.recent');
        self::assertSame('dir_browse_disabled', $off['error']['data']['kind'] ?? null);
        self::assertStringNotContainsString('alpha', (string) \json_encode($off));

        $reader = WireClient::open($this->gateway($this->base), 'reader', scopes: ['read']);
        $reader->hello();
        self::assertSame(ErrorCode::Forbidden->value, $reader->request('workspace.recent')['error']['code'] ?? null);
    }

    private function session(string $id, string $below, string $at, string $kind = 'main'): void
    {
        $this->fixture->store->createSession($id, 'p', 'm', cwd: $this->base . $below);
        $this->update($id, $this->base . $below, $at, $kind);
    }

    private function update(string $id, string $cwd, string $at, string $kind): void
    {
        $this->fixture->store->pdo()->prepare('UPDATE sessions SET cwd = ?, updated_at = ?, kind = ? WHERE id = ?')->execute([$cwd, $at, $kind, $id]);
    }

    private function client(?string $browseRoot): WireClient
    {
        $client = WireClient::open($this->gateway($browseRoot), 'owner');
        $client->hello();

        return $client;
    }

    private function gateway(?string $browseRoot): Gateway
    {
        $this->gateway?->stop('another one is started');
        $config = ServerConfig::new($this->base)->withRoot($this->fixture->root);
        if ($browseRoot !== null) {
            $config = $config->withDirBrowse(true)->withBrowseRoot($browseRoot);
        }

        return $this->gateway = Gateway::new($this->fixture->dispatcher, $config, 'test', Loop::get(), $this->base . '/run');
    }
}

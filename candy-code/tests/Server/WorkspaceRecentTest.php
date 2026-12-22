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
use SugarCraft\Code\Support\Directories\DirectoryReads;
use SugarCraft\Code\Support\Directories\DirectorySlots;
use SugarCraft\Code\Support\ForkedWork;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\AwaitsForkedWorkTrait;

/**
 * `workspace.recent`: where the web UI's directory picker opens, read from the
 * sessions every candy-code of this user stored.
 */
final class WorkspaceRecentTest extends TestCase
{
    use AwaitsForkedWorkTrait;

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
        DirectoryReads::beforeLookForTesting(null);
        self::awaitDirectoryReads();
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

    /** A project on a network share whose server is gone: nothing about it is answered, ever. */
    public function testADirectoryThatDoesNotAnswerKeepsNobodyWaiting(): void
    {
        $dead = $this->base . '/work/beta';
        DirectoryReads::beforeLookForTesting(static function (string $path) use ($dead): void {
            while ($path === $dead) {
                \sleep(60);
            }
        });
        $this->session('a', '/work/alpha', '2026-12-05 08:00:00');
        $this->session('b', '/work/beta', '2026-12-04 08:00:00');
        $this->session('c', '/work/gamma', '2026-12-03 08:00:00');
        $client = $this->client($this->base);

        $others = 0;
        $recent = $client->withTick(function () use ($client, &$others): void {
            $others += isset($client->request('server.health')['result']) ? 1 : 0;
        })->call('workspace.recent');

        self::assertSame(
            [$this->base . '/work/alpha' => true, $dead => null, $this->base . '/work/gamma' => true],
            \array_column($recent['items'], 'exists', 'root'),
        );
        self::awaitForkedWork();
        self::assertGreaterThan(0, $others, 'other requests are answered while the directory is waited for');
        $schema = MethodSchemas::result('workspace.recent');
        self::assertNotNull($schema);
        self::assertSame([], ProtocolSchema::errors($recent, $schema, 'workspace.recent'));
    }

    /** The same for what looks at one directory: opening it, naming it as a request's root or through a session. */
    public function testARequestThatNeedsADirectoryThatDoesNotAnswerIsRefusedAsSlow(): void
    {
        $dead = $this->base . '/work/beta';
        $this->session('b', '/work/beta', '2026-12-04 08:00:00');
        DirectoryReads::beforeLookForTesting(static function (string $path) use ($dead): void {
            while ($path === $dead) {
                \sleep(60);
            }
        });
        $client = $this->client($this->base);
        $requests = [
            ['workspace.open', ['root' => $dead, 'browse' => true]],
            ['workspace.open', ['root' => $dead]],
            ['session.list', ['root' => $dead]],
            ['session.get', ['sessionId' => 'b']],
        ];
        $kinds = \array_map(static fn (array $request): ?string => $client->request(...$request)['error']['data']['kind'] ?? null, $requests);
        self::assertSame(\array_fill(0, \count($requests), null), $kinds, 'none is answered yet, and none is waited for');
        self::assertArrayHasKey('result', $client->request('server.health'));
        // The stored row answers for itself, once the directory is given up on.
        $client->call('session.rename', ['sessionId' => 'b', 'name' => 'still there']);

        $kinds = [];
        foreach ($client->received() as $message) {
            $kinds[] = $message['error']['data']['kind'] ?? null;
        }
        self::assertCount(\count($requests), \array_keys($kinds, 'dir_slow', true));
        self::awaitForkedWork();
    }

    /** Every request can name a directory nobody named before, and each would be a process. */
    public function testManyUnknownRootsAtOnceStartAFewChildrenAndTheRestIsToldToTryAgain(): void
    {
        DirectoryReads::beforeLookForTesting(static function (): void {
            for (;;) {
                \sleep(60);
            }
        });
        $client = $this->client($this->base);
        $started = ForkedWork::started();
        $kinds = [];
        for ($i = 0; $i < 300; ++$i) {
            $answer = $client->request('session.list', ['root' => $this->base . '/work/' . $i]);
            $kinds[] = $answer['error']['data']['kind'] ?? null;
            if (isset($answer['error'])) {
                self::assertSame(ErrorCode::Busy->value, $answer['error']['code']);
            }
        }

        self::assertSame(DirectorySlots::MAX_PER_CLIENT, ForkedWork::started() - $started);
        self::assertCount(300 - DirectorySlots::MAX_PER_CLIENT - DirectorySlots::MAX_WAITING_PER_CLIENT, \array_keys($kinds, 'dirs_busy', true));
        self::assertArrayHasKey('result', $client->request('server.health'));
        DirectoryReads::beforeLookForTesting(null);
        self::awaitDirectoryReads();
        self::assertSame([], ForkedWork::live());
    }

    /** Nor does one that may not have the answer: it is refused by what it asked for, before anything is looked at. */
    public function testAClientWithoutTheRightStartsNoChild(): void
    {
        $this->session('b', '/work/beta', '2026-12-04 08:00:00');
        $gateway = $this->gateway($this->base);
        $viewer = WireClient::open($gateway, 'viewer', 'viewer', ['read'], 'token');
        $viewer->hello();
        $pinned = WireClient::open($gateway, 'pinned', 'viewer', ['read'], 'token-2', ['a']);
        $pinned->hello();
        $stranger = WireClient::open($gateway, 'stranger');
        $started = ForkedWork::started();
        $there = $this->base . '/work/alpha';

        $answers = [];
        foreach ([$there, $there . '/not-there'] as $root) {
            $answers[] = [
                $viewer->request('session.list', ['root' => $root])['error'] ?? null,
                $viewer->request('session.create', ['root' => $root])['error'] ?? null,
                $viewer->request('workspace.open', ['root' => $root])['error'] ?? null,
            ];
        }
        self::assertSame($answers[0], $answers[1], 'nor does the answer say whether it is there');
        self::assertSame(\array_fill(0, 3, ErrorCode::Forbidden->value), \array_column($answers[0], 'code'));
        self::assertSame('viewer_session_denied', $pinned->request('session.get', ['sessionId' => 'b'])['error']['data']['kind'] ?? null);
        self::assertSame(ErrorCode::NotInitialized->value, $stranger->request('session.list', ['root' => $there])['error']['code'] ?? null);

        self::assertSame(0, ForkedWork::started() - $started);
    }

    /** It is told no directory, so neither the one that is slow nor the one it has to wait for. */
    public function testAViewerIsNotToldWhichDirectoryIsBusyOrSlow(): void
    {
        DirectoryReads::beforeLookForTesting(static function (): void {
            for (;;) {
                \sleep(60);
            }
        });
        $gateway = $this->gateway($this->base);
        $viewer = WireClient::open($gateway, 'viewer', 'viewer', ['read'], 'token');
        $viewer->hello();
        $owner = WireClient::open($gateway, 'owner');
        $owner->hello();
        $viewer->clear();
        $asked = DirectorySlots::MAX_PER_CLIENT + DirectorySlots::MAX_WAITING_PER_CLIENT + 2;
        for ($i = 0; $i < $asked; ++$i) {
            $this->session('s' . $i, '/work/the secret/project-' . $i, '2026-12-04 08:00:00');
            $viewer->request('session.get', ['sessionId' => 's' . $i]);
        }
        self::assertCount(2, $viewer->received(), 'told at once that there are too many');
        $owner->request('session.get', ['sessionId' => 's0']);
        self::awaitDirectoryReads();

        $said = \array_column(\array_column($viewer->received(), 'error'), 'data');
        self::assertCount($asked, $said);
        self::assertEqualsCanonicalizing(['dirs_busy', 'dir_slow'], \array_unique(\array_column($said, 'kind')));
        $all = (string) \json_encode($viewer->received(), \JSON_UNESCAPED_SLASHES);
        foreach ([$this->base, 'the secret', 'project-'] as $hidden) {
            self::assertStringNotContainsString($hidden, $all);
        }
        self::assertStringContainsString($this->base . '/work/the secret/project-0', (string) \json_encode($owner->received(), \JSON_UNESCAPED_SLASHES), 'the owner reads which');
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

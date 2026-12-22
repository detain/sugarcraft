<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\Schema\MethodSchemas;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\StoredTranscript;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;

/**
 * Two project directories behind one {@see Gateway}, whose processes share one
 * session database — as every candy-code of one user does. The other multi-root
 * tests give the workspace host a HOME of its own, so the two sides never see
 * each other's rows and nothing there can tell "this process listed it" from
 * "this process's project owns it".
 *
 * The law here: a session runs in the process of the directory its row names,
 * whoever listed it, before and after a restart; and when it cannot run there,
 * the caller is told and it runs nowhere.
 */
final class WorkspaceSharedStoreTest extends TestCase
{
    private ProtocolFixture $fixture;

    private Gateway $gateway;

    private string $alpha;

    private string $beta;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('workspace hosts run forked turns: needs ext-pcntl and ext-posix');
        }
        $this->fixture = ProtocolFixture::new(database: 'home/.candy-code/session.db');
        $this->alpha = (string) \realpath($this->fixture->root);
        \mkdir($this->fixture->dir . '/beta', 0o700);
        $this->beta = (string) \realpath($this->fixture->dir . '/beta');
        $this->gateway = $this->gateway();
    }

    protected function tearDown(): void
    {
        $this->gateway->stop('test over');
        $this->fixture->tearDown();
    }

    public function testListingAnotherDirectoryNeitherClaimsNorAnswersTheServersOwnSessions(): void
    {
        $client = $this->client();
        $alpha = (string) $client->call('session.create')['id'];
        $child = $this->fixture->store->createChildSession($alpha, SessionKind::Subagent, 'explore', null, 'p', 'm', 'alpha child');
        $beta = (string) $this->call($client, 'session.create', ['root' => $this->beta])['id'];

        $listed = $this->call($client, 'session.list', ['root' => $this->beta])['items'];

        self::assertSame([[$beta, $this->beta, $this->beta]], \array_map(static fn (array $row): array => [$row['id'], $row['cwd'], $row['root']], $listed));
        self::assertNull($this->gateway->rootOf($alpha));
        self::assertNull($this->gateway->rootOf($child));
        self::assertSame($alpha, $this->call($client, 'session.get', ['sessionId' => $alpha])['sessionId']);

        $everything = \array_column($this->call($client, 'session.list')['items'], 'cwd', 'id');
        self::assertSame($this->alpha, \realpath((string) $everything[$alpha]));
        self::assertSame($this->beta, $everything[$beta], 'the server\'s own listing covers every directory, and says which');
    }

    public function testAfterARestartASessionOpensInItsOwnDirectorysProcess(): void
    {
        $beta = (string) $this->call($this->client(), 'session.create', ['root' => $this->beta])['id'];
        $this->gateway->stop('restart');
        $this->gateway = $this->gateway();
        $client = $this->client('after');

        $snapshot = $this->call($client, 'session.get', ['sessionId' => $beta]);

        self::assertSame($this->beta, $snapshot['root']);
        self::assertSame([$this->beta], $this->gateway->hostRoots());
        self::assertFalse($this->fixture->hub->isOpen($beta), 'the server\'s own process never opened it');

        // The process that has it is the one a turn runs in, too.
        $this->call($client, 'session.subscribe', ['sessionId' => $beta]);
        $this->call($client, 'session.send', ['sessionId' => $beta, 'text' => 'hello']);
        self::assertTrue($this->runUntil(static fn (): bool => $client->events('turn.completed') !== [], 30.0));
        self::assertSame($this->beta, $client->events('turn.completed')[0]['root']);
        self::assertSame([], $this->fixture->backend->sent, 'no turn reached the server\'s own project');
    }

    public function testASessionWhoseDirectoryIsGoneCanBeReadAndRunsNowhere(): void
    {
        $gone = $this->fixture->dir . '/gone';
        $this->fixture->store->createSession('orphan', 'p', 'm', name: 'orphan', cwd: $gone);
        $this->fixture->store->saveTranscript('orphan', [
            Message::user('list the files')->jsonSerialize(),
            Message::assistant('Listing.')->withToolCalls([new ToolCall('Bash', ['command' => 'ls'], 'call-1')])->withToolResults([new ToolResult('Bash', "a.txt\nb.txt", null, 'call-1')])->jsonSerialize(),
            Message::assistant('Two files.')->jsonSerialize(),
        ]);
        $client = $this->client();

        $subscribed = $client->call('session.subscribe', ['sessionId' => 'orphan']);
        self::assertTrue($subscribed['reset']);
        $snapshot = $subscribed['snapshot'];
        self::assertSame(['reason' => StoredTranscript::ROOT_MISSING, 'root' => $gone], $snapshot['readOnly']);
        self::assertSame('idle', $snapshot['status']);
        self::assertSame(['list the files', 'Listing.', 'Two files.'], \array_column($snapshot['messages'], 'content'));
        self::assertSame($snapshot, $client->call('session.get', ['sessionId' => 'orphan']));
        self::assertSame([], ProtocolSchema::errors($subscribed, MethodSchemas::result('session.subscribe')));
        $newest = $client->call('session.get', ['sessionId' => 'orphan', 'limit' => 1]);
        self::assertSame(['Two files.'], \array_column($newest['messages'], 'content'));
        self::assertTrue($newest['hasMoreOlder']);
        self::assertSame("a.txt\nb.txt", $client->call('tool.output', ['sessionId' => 'orphan', 'toolCallId' => 'call-1'])['content']);
        // Naming the server's own directory does not make it that one's either.
        self::assertArrayHasKey('readOnly', $client->call('session.get', ['sessionId' => 'orphan', 'root' => $this->alpha]));

        foreach (['session.send' => ['text' => 'edit the project'], 'command.exec' => ['name' => 'clear'], 'session.setMode' => ['permissionMode' => 'plan']] as $method => $params) {
            $error = $client->request($method, ['sessionId' => 'orphan', ...$params])['error'];
            self::assertSame(ErrorCode::NotFound->value, $error['code'], $method);
            self::assertSame(['kind' => 'session_root_missing', 'root' => $gone], $error['data'], $method);
        }
        $forced = $client->request('session.send', ['sessionId' => 'orphan', 'text' => 'edit', 'root' => $this->alpha])['error'];
        self::assertSame('session_root_missing', $forced['data']['kind']);
        self::assertFalse($this->fixture->hub->isOpen('orphan'));
        self::assertSame([], $this->gateway->hostRoots());

        // What needs only the row still works, so it can be kept or cleared away.
        self::assertSame('kept', $client->call('session.rename', ['sessionId' => 'orphan', 'name' => 'kept'])['name']);
        self::assertSame('markdown', $client->call('session.export', ['sessionId' => 'orphan'])['format']);
        self::assertContains('orphan', $client->call('session.delete', ['sessionId' => 'orphan'])['deleted']);
    }

    public function testASessionSeenWhileItsDirectoryStoodIsStillReadOnceItIsGone(): void
    {
        $client = $this->client();
        $beta = (string) $this->call($client, 'session.create', ['root' => $this->beta])['id'];
        self::assertTrue($this->call($client, 'workspace.close', ['root' => $this->beta])['closed']);
        \rmdir($this->beta);

        self::assertSame(['reason' => StoredTranscript::ROOT_MISSING, 'root' => $this->beta], $this->call($client, 'session.get', ['sessionId' => $beta])['readOnly']);
        self::assertSame([], $this->gateway->hostRoots());
    }

    public function testAnotherDirectorysSessionIsNeverRunByTheServersOwnProcess(): void
    {
        $this->fixture->store->createSession('b1', 'p', 'm', cwd: $this->beta);

        $error = $this->client()->request('session.get', ['sessionId' => 'b1', 'root' => $this->alpha])['error'];

        self::assertSame(ErrorCode::Conflict->value, $error['code']);
        self::assertSame(['kind' => 'session_elsewhere', 'root' => $this->beta], $error['data']);
        self::assertFalse($this->fixture->hub->isOpen('b1'));
    }

    public function testAProcessThatCannotStartIsReportedAndNothingRunsInstead(): void
    {
        $this->fixture->store->createSession('b1', 'p', 'm', cwd: $this->beta);
        $this->gateway->stop();
        // A file where the hosts' run directory belongs: no host can start.
        \file_put_contents($this->fixture->dir . '/blocked', '');
        $this->gateway = $this->gateway('blocked/run');
        $client = $this->client();

        $client->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => 'q', 'method' => 'session.send', 'params' => ['sessionId' => 'b1', 'text' => 'hi']]));
        self::assertTrue($this->runUntil(static fn (): bool => $client->response('q') !== null, 40.0));

        $error = $client->response('q')['error'] ?? null;
        self::assertSame('workspace_failed', $error['data']['kind'] ?? null, (string) \json_encode($error));
        self::assertStringContainsString($this->beta, $error['message']);
        self::assertFalse($this->fixture->hub->isOpen('b1'));
        self::assertSame([], $this->fixture->backend->sent);
    }

    public function testMethodsThatNeedOnlyTheRowDoNotStartAProcess(): void
    {
        $this->fixture->store->createSession('b1', 'p', 'm', name: 'old', cwd: $this->beta);
        $client = $this->client();

        self::assertTrue($client->call('session.archive', ['sessionId' => 'b1'])['archived']);
        self::assertTrue($client->call('session.pin', ['sessionId' => 'b1', 'pinned' => true])['pinned']);
        $fork = $client->call('session.fork', ['sessionId' => 'b1']);
        self::assertSame($this->beta, $fork['cwd'], 'a branch belongs where its source does');

        self::assertSame([], $this->gateway->hostRoots());
    }

    public function testTheLongestIdleHostMakesRoomForAnotherDirectory(): void
    {
        [$gamma, $delta] = $this->houseOfTwo();
        $client = $this->client();
        $this->fixture->store->createSession('b1', 'p', 'm', cwd: $this->beta);
        $this->fixture->store->createSession('g1', 'p', 'm', cwd: $gamma);
        $this->fixture->store->createSession('d1', 'p', 'm', cwd: $delta);
        $this->call($client, 'session.get', ['sessionId' => 'b1']);
        $this->call($client, 'session.get', ['sessionId' => 'g1']);
        $this->call($client, 'session.get', ['sessionId' => 'b1']);

        self::assertSame($delta, $this->call($client, 'session.get', ['sessionId' => 'd1'])['root']);

        self::assertSame([$this->beta, $delta], $this->gateway->hostRoots(), 'gamma was used longest ago');
        self::assertSame($gamma, $this->call($client, 'session.get', ['sessionId' => 'g1'])['root'], 'and starts again when it is needed');
        self::assertSame([$delta, $gamma], $this->gateway->hostRoots());
    }

    public function testDirectoriesOpenedTogetherEachStopAHostOfTheirOwn(): void
    {
        [$gamma, $delta] = $this->houseOfTwo();
        \mkdir($this->fixture->dir . '/epsilon', 0o700);
        $epsilon = (string) \realpath($this->fixture->dir . '/epsilon');
        $client = $this->client();
        $this->call($client, 'workspace.open', ['root' => $this->beta]);
        $this->call($client, 'workspace.open', ['root' => $gamma]);

        foreach (['d' => $delta, 'e' => $epsilon] as $id => $root) {
            $client->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'workspace.open', 'params' => ['root' => $root]]));
        }
        self::assertTrue($this->runUntil(static fn (): bool => $client->response('d') !== null && $client->response('e') !== null, 40.0));

        self::assertArrayHasKey('result', (array) $client->response('d'));
        self::assertArrayHasKey('result', (array) $client->response('e'));
        $roots = $this->gateway->hostRoots();
        \sort($roots);
        self::assertSame([$delta, $epsilon], $roots);
    }

    public function testAHostThatIsFollowedOrHasWorkIsNotStoppedForAnother(): void
    {
        [$gamma, $delta] = $this->houseOfTwo();
        $client = $this->client();
        $followed = (string) $this->call($client, 'session.create', ['root' => $this->beta])['id'];
        $this->call($client, 'session.subscribe', ['sessionId' => $followed]);
        // Nobody follows this one, and its loop would end with its process.
        $looping = (string) $this->call($client, 'session.create', ['root' => $gamma])['id'];
        $this->call($client, 'command.exec', ['sessionId' => $looping, 'name' => 'loop', 'args' => '1h look again']);
        $refused = $this->refusal($client, 'workspace.open', ['root' => $delta]);

        self::assertSame('too_many_workspaces', $refused['data']['kind']);
        self::assertSame(2, $refused['data']['limit'], 'a client can say how many in its own words');
        self::assertSame([$this->beta, $gamma], $this->gateway->hostRoots());

        // What the refusal asks for works.
        $this->call($client, 'workspace.close', ['root' => $this->beta]);
        self::assertTrue($this->call($client, 'workspace.open', ['root' => $delta])['running']);
    }

    public function testAHostThatRenamesAnotherDirectorysSessionDoesNotTakeItOver(): void
    {
        \mkdir($this->fixture->dir . '/gamma', 0o700);
        $gamma = (string) \realpath($this->fixture->dir . '/gamma');
        $this->fixture->store->createSession('g1', 'p', 'm', cwd: $gamma);
        $client = $this->client();

        $this->call($client, 'session.rename', ['sessionId' => 'g1', 'name' => 'named by beta', 'root' => $this->beta]);
        self::assertTrue($this->runUntil(static fn (): bool => $client->events('session.updated') !== []));

        self::assertNotSame($this->beta, $this->gateway->rootOf('g1'));
        self::assertSame($gamma, $this->call($client, 'session.get', ['sessionId' => 'g1'])['root']);
    }

    public function testASessionImportedIntoADirectoryBelongsToIt(): void
    {
        $line = (string) \json_encode(['type' => 'user', 'message' => ['role' => 'user', 'content' => 'imported']]);

        $imported = $this->client()->call('session.import', ['content' => $line . "\n"]);

        self::assertSame($this->alpha, \realpath((string) $imported['cwd']));
    }

    public function testFilesAndNotesOfASessionAreThoseOfItsOwnDirectory(): void
    {
        \file_put_contents($this->alpha . '/here.txt', "alpha\n");
        \file_put_contents($this->beta . '/there.txt', "beta\n");
        $client = $this->client();
        $beta = (string) $this->call($client, 'session.create', ['root' => $this->beta])['id'];

        self::assertSame(['there.txt'], $this->call($client, 'fs.search', ['sessionId' => $beta])['matches']);
        self::assertSame("beta\n", $this->call($client, 'files.read', ['sessionId' => $beta, 'path' => 'there.txt'])['content']);

        $added = $this->call($client, 'memory.add', ['sessionId' => $beta, 'content' => 'beta uses pnpm', 'scope' => 'project']);
        self::assertSame('repo', $added['source']);
        self::assertDirectoryExists($this->beta . '/.candy-code/memory');
        self::assertDirectoryDoesNotExist($this->alpha . '/.candy-code/memory', 'the note went into the project on screen');
        self::assertSame(['beta uses pnpm'], \array_column($this->call($client, 'memory.list', ['sessionId' => $beta, 'scope' => 'project'])['items'], 'content'));
        $this->call($client, 'memory.edit', ['sessionId' => $beta, 'id' => $added['id'], 'content' => 'beta uses npm']);
        self::assertSame(['beta uses npm'], \array_column($this->call($client, 'memory.search', ['sessionId' => $beta, 'query' => 'npm'])['items'], 'content'));
        self::assertTrue($this->call($client, 'memory.delete', ['sessionId' => $beta, 'id' => $added['id']])['deleted']);
    }

    public function testAProjectQuestionForASessionOfNoSuchDirectoryIsNotAnsweredFromTheServersOwn(): void
    {
        \file_put_contents($this->alpha . '/here.txt', "alpha\n");
        $gone = $this->fixture->dir . '/gone';
        $this->fixture->store->createSession('orphan', 'p', 'm', cwd: $gone);
        $this->fixture->store->createSession('b1', 'p', 'm', cwd: $this->beta);
        $questions = [
            'fs.search' => [],
            'files.read' => ['path' => 'here.txt'],
            'files.changed' => [],
            'files.diff' => [],
            'memory.list' => [],
            'memory.search' => ['query' => 'x'],
            'memory.add' => ['content' => 'lost'],
            'memory.edit' => ['id' => 'x', 'content' => 'lost'],
            'memory.delete' => ['id' => 'x'],
            'memory.log' => [],
            'memory.undo' => [],
        ];
        $client = $this->client();
        $viewer = WireClient::open($this->gateway, 'v', 'viewer', ['read'], 'tok-v');
        $viewer->hello();
        // Past the gateway, which would have sent it to its own directory.
        $direct = $this->fixture->client('direct');
        foreach ($questions as $method => $params) {
            self::assertSame(['kind' => 'session_root_missing', 'root' => $gone], $client->request($method, ['sessionId' => 'orphan', ...$params])['error']['data'] ?? null, $method);
            self::assertSame(['kind' => 'session_elsewhere', 'root' => $this->beta], $direct->request($method, ['sessionId' => 'b1', ...$params])['error']['data'] ?? null, $method);
            self::assertSame(['kind' => 'session_not_found'], $client->request($method, ['sessionId' => 'never-was', ...$params])['error']['data'] ?? null, $method);
        }
        self::assertSame(['kind' => 'session_root_missing'], $viewer->request('fs.search', ['sessionId' => 'orphan'])['error']['data'] ?? null);
        self::assertSame(['here.txt'], $client->call('fs.search')['matches'], 'a question that names no session is about the server\'s own project');
    }

    public function testAViewerNeitherStartsADirectorysProcessNorLearnsItsPath(): void
    {
        $this->fixture->store->createSession('b1', 'p', 'm', cwd: $this->beta);
        $this->fixture->store->createSession('orphan', 'p', 'm', cwd: $this->fixture->dir . '/gone');
        $viewer = WireClient::open($this->gateway, 'v', 'viewer', ['read', 'write'], 'tok-v');
        $viewer->hello();

        $refused = $viewer->request('session.get', ['sessionId' => 'b1'])['error'];
        self::assertSame(ErrorCode::Forbidden->value, $refused['code']);
        self::assertSame([], $this->gateway->hostRoots());

        $viewer->clear();
        self::assertSame([null], \array_values(\array_unique(\array_column($viewer->call('session.list')['items'], 'cwd'))));
        self::assertNull($viewer->call('session.rename', ['sessionId' => 'b1', 'name' => 'seen'])['cwd']);
        self::assertSame(['reason' => StoredTranscript::ROOT_MISSING], $viewer->call('session.get', ['sessionId' => 'orphan'])['readOnly']);
        self::assertSame(['kind' => 'session_root_missing'], $viewer->request('session.cancel', ['sessionId' => 'orphan'])['error']['data']);
        self::assertNotSame([], $viewer->events('session.updated'));

        // Relayed by a running host, which answers its gateway as the owner.
        $this->call($this->client('owner'), 'workspace.open', ['root' => $this->beta]);
        self::assertNull($this->call($viewer, 'session.rename', ['sessionId' => 'b1', 'name' => 'again'])['cwd']);
        foreach ($viewer->events('session.updated') as $event) {
            self::assertNull($event['data']['cwd']);
        }

        $viewer->clear();
        $subscribed = $this->call($viewer, 'session.subscribe', ['sessionId' => 'b1']);
        self::assertTrue($subscribed['reset']);
        $this->call($viewer, 'session.list', ['root' => $this->beta]);
        $viewer->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => 'none', 'method' => 'tool.output', 'params' => ['sessionId' => 'b1', 'toolCallId' => 'x']]));
        $owner = $this->client('turns');
        $this->call($owner, 'session.subscribe', ['sessionId' => 'b1']);
        $this->call($owner, 'session.send', ['sessionId' => 'b1', 'text' => 'hello']);
        self::assertTrue($this->runUntil(static fn (): bool => $viewer->events('turn.completed') !== [] && $viewer->response('none') !== null, 30.0));
        self::assertSame($this->beta, $owner->events('turn.completed')[0]['root'], 'the owner is told');
        foreach ($viewer->events() as $event) {
            self::assertArrayNotHasKey('root', $event, $event['type']);
        }
        self::assertStringNotContainsString($this->beta, (string) \json_encode($subscribed));

        // Nor from anything else a viewer may ask that directory's process.
        $answered = [];
        foreach (Dispatcher::methods()->all() as $spec) {
            if ($spec->scope !== Scope::Read) {
                continue;
            }
            $frame = ['jsonrpc' => '2.0', 'id' => 'sweep-' . $spec->name, 'method' => $spec->name, 'params' => ['sessionId' => 'b1']];
            $viewer->raw((string) \json_encode($frame));
            self::assertTrue($this->runUntil(static fn (): bool => $viewer->response($frame['id']) !== null, 30.0), $spec->name);
            $answer = (string) \json_encode($viewer->response($frame['id']), \JSON_UNESCAPED_SLASHES);
            if (\str_contains($answer, $this->beta)) {
                $answered[$spec->name] = \mb_substr($answer, (int) \strpos($answer, $this->beta) - 80, 200);
            }
        }
        self::assertSame([], $answered);
        self::assertSame(['matches', 'truncated'], \array_keys((array) $viewer->response('sweep-fs.search')['result']));
        self::assertStringContainsString('"path":".candy-code/settings.local.json"', (string) \json_encode($viewer->response('sweep-settings.get'), \JSON_UNESCAPED_SLASHES));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * Room for two hosts, so the limit is met without eight processes.
     *
     * @return array{string, string} two more project directories
     */
    private function houseOfTwo(): array
    {
        (new \ReflectionProperty(Gateway::class, 'maxHosts'))->setValue($this->gateway, 2);
        \mkdir($this->fixture->dir . '/gamma', 0o700);
        \mkdir($this->fixture->dir . '/delta', 0o700);

        return [(string) \realpath($this->fixture->dir . '/gamma'), (string) \realpath($this->fixture->dir . '/delta')];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> the error $method was refused with
     */
    private function refusal(WireClient $client, string $method, array $params): array
    {
        $client->raw((string) \json_encode(['jsonrpc' => '2.0', 'id' => $id = 'r' . \bin2hex(\random_bytes(4)), 'method' => $method, 'params' => $params]));
        self::assertTrue($this->runUntil(static fn (): bool => $client->response($id) !== null, 40.0), $method . ' was never answered');

        return (array) ((array) $client->response($id))['error'];
    }

    /** A gateway over the fixture's server; a second one is what a restart leaves: no memory of any session. */
    private function gateway(string $runDir = 'run'): Gateway
    {
        $gateway = Gateway::new(
            $this->fixture->dispatcher,
            ServerConfig::new($this->fixture->dir)->withRoot($this->fixture->root),
            'test',
            Loop::get(),
            $this->fixture->dir . '/' . $runDir,
            ['HOME' => $this->fixture->dir . '/home', 'CANDY_CODE_PROVIDER' => 'echo'],
        );
        $gateway->start();

        return $gateway;
    }

    private function client(string $id = 'c1'): WireClient
    {
        $client = WireClient::open($this->gateway, $id);
        $client->hello();

        return $client;
    }

    /**
     * A call that may wait on a child process: run the loop until it answers.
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

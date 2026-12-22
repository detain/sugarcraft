<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * The browser's panels show background runs, schedules, workflows and agents,
 * which belong to a project, beside a session that may be another project's.
 * They name that session, and are answered from its directory or not at all.
 */
final class ProjectPanelsAcrossRootsTest extends TestCase
{
    private ProtocolFixture $fixture;

    private ?Gateway $gateway = null;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new(supervisor: new BackgroundSupervisor(), database: 'home/.candy-code/session.db');
    }

    protected function tearDown(): void
    {
        $this->gateway?->stop('test over');
        $this->fixture->tearDown();
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function projectMethods(): array
    {
        return [
            'agents.list' => ['agents.list', []],
            'bg.list' => ['bg.list', []],
            'bg.output' => ['bg.output', ['bgId' => 'b']],
            'bg.spawn' => ['bg.spawn', ['task' => 'go']],
            'bg.stop' => ['bg.stop', ['bgId' => 'b']],
            'schedules.list' => ['schedules.list', []],
            'schedules.set' => ['schedules.set', ['action' => 'enable', 'name' => 'x']],
            'workflow.list' => ['workflow.list', []],
            'workflow.pause' => ['workflow.pause', ['workflowId' => 'x']],
            'workflow.status' => ['workflow.status', ['workflowId' => 'x']],
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('projectMethods')]
    public function testASessionWhoseDirectoryIsGoneIsNotAnsweredWithThisProjectsRows(string $method, array $params): void
    {
        $this->fixture->store->createSession('orphan', 'p', 'm', name: 'orphan', cwd: $this->fixture->dir . '/gone');

        self::assertSame('session_root_missing', $this->fixture->client()->request($method, ['sessionId' => 'orphan', ...$params])['error']['data']['kind']);
    }

    public function testASessionOfAnotherProjectIsAnsweredFromThatProject(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('a workspace host needs ext-pcntl and ext-posix');
        }
        $beta = $this->beta();
        file_put_contents($this->fixture->dir . '/home/.candy-code/schedules.json', (string) json_encode(['version' => 1, 'schedules' => [
            ['name' => 'alphas', 'every' => 60, 'prompt' => 'p', 'root' => $this->fixture->root, 'nextDue' => 4_000_000_000],
            ['name' => 'betas', 'every' => 60, 'prompt' => 'p', 'root' => $beta, 'nextDue' => 4_000_000_000],
        ]]));
        $client = $this->greeted('owner');
        $session = (string) $this->call($client, 'session.create', ['root' => $beta])['result']['id'];

        $answer = $this->call($client, 'schedules.list', ['sessionId' => $session])['result'];
        self::assertSame([['betas'], 1], [array_column($answer['items'], 'name'), $answer['elsewhere']]);
        self::assertSame([], $this->call($client, 'bg.list', ['sessionId' => $session])['result']['items']);

        // The host answers its gateway as the owner: it cannot narrow the project to one session.
        $pinned = WireClient::open($this->gateway(), 'pinned', 'viewer', [Scope::Read->value], viewerSessions: [$session]);
        $pinned->hello();
        foreach (['schedules.list', 'bg.list'] as $method) {
            self::assertSame('viewer_session_denied', $this->call($pinned, $method, ['sessionId' => $session])['error']['data']['kind'] ?? null, $method);
        }
        self::assertArrayHasKey('result', $this->call($pinned, 'agents.subtree', ['sessionId' => $session]));
    }

    /** The events reach every client, whatever it may see; the list answers who asks for the project. */
    public function testTheEventsOfARunNameNoDirectory(): void
    {
        $client = $this->fixture->client();
        $supervisor = $this->fixture->context->background()?->supervisor();
        self::assertNotNull($supervisor);
        $tags = [WorkflowRunProjection::WORKFLOW_TAG, WorkflowRunProjection::JOURNAL_TAG_PREFIX . '/private/plan.progress.jsonl'];
        $supervisor->addSession(new BackgroundSession('sess_1', 'n', $this->agent(), 't', '/private', tags: $tags, status: BackgroundSessionStatus::Completed));
        $supervisor->addSession(new BackgroundSession('sess_2', 'n', $this->agent(), 't', '/private', tags: $tags, status: BackgroundSessionStatus::Running));
        $this->fixture->context->background()?->poll();
        $this->fixture->run();

        $events = [...$client->events('bg.started'), ...$client->events('bg.completed')];
        self::assertNotSame([], $events);
        self::assertStringNotContainsString('/private', (string) json_encode($events, \JSON_UNESCAPED_SLASHES));
        $row = $client->call('bg.list')['items'][0];
        self::assertSame(['/private', [WorkflowRunProjection::WORKFLOW_TAG]], [$row['workingDirectory'], $row['tags']]);
    }

    private function agent(): Agent
    {
        return new Agent(name: 'coder', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false);
    }

    private function beta(): string
    {
        mkdir($this->fixture->dir . '/beta', 0o700);

        return (string) realpath($this->fixture->dir . '/beta');
    }

    private function gateway(): Gateway
    {
        if ($this->gateway === null) {
            $this->gateway = Gateway::new(
                $this->fixture->dispatcher,
                ServerConfig::new($this->fixture->dir)->withRoot($this->fixture->root),
                'test',
                Loop::get(),
                $this->fixture->dir . '/run',
                ['HOME' => $this->fixture->dir . '/home', 'CANDY_CODE_PROVIDER' => 'echo'],
            );
            $this->gateway->start();
        }

        return $this->gateway;
    }

    private function greeted(string $id): WireClient
    {
        $client = WireClient::open($this->gateway(), $id);
        $client->hello();

        return $client;
    }

    /**
     * The answer to a request another process may answer.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function call(WireClient $client, string $method, array $params): array
    {
        $id = 'w' . bin2hex(random_bytes(4));
        $client->raw((string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]));
        $deadline = microtime(true) + 40.0;
        while ($client->response($id) === null && microtime(true) < $deadline) {
            $this->fixture->run(0.02);
        }

        return (array) $client->response($id);
    }
}

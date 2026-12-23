<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\ServerContext;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * A viewer token pinned to a session gets that session's background runs,
 * events and schedules only ({@see ClientSight}), in the server's own project
 * too, and changes nothing beyond it whatever scope it carries.
 */
final class PinnedViewerTest extends TestCase
{
    private const OWN = 'sess_20261222000000_aaaaaaa1';
    private const OF_ANOTHER = 'sess_20261222000000_aaaaaaa2';
    private const NOBODYS = 'sess_20261222000000_aaaaaaa3';

    private string $directory;

    private ProtocolFixture $fixture;

    private BackgroundSupervisor $supervisor;

    private ScheduleRegistry $schedules;

    private Dispatcher $dispatcher;

    private WireClient $owner;

    private string $session;

    private string $other;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/cc_pinned_' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/workflows', 0o700, true);
        $this->supervisor = new BackgroundSupervisor(tempRoot: $this->directory);
        $this->fixture = ProtocolFixture::new(
            supervisor: $this->supervisor,
            workflows: new WorkflowEngine(new WorkflowRegistry($this->directory . '/workflows'), new AgentWorkerPool(1)),
        );
        $root = $this->fixture->root;
        $this->schedules = ScheduleRegistry::atPath($this->fixture->dir . '/schedules.json', $root);
        // Not due: a poll would start a background session for it.
        $this->schedules->add(new Schedule('nightly', 86_400, 'run the suite', nextDue: time() + 86_400, root: $root));
        $workspace = $this->fixture->hub->workspace()->withService(ScheduleRegistry::class, $this->schedules);
        $this->dispatcher = Dispatcher::new(ServerContext::new(SessionHub::new($workspace), ServerConfig::new($this->fixture->dir)->withRoot($root), 'test', Loop::get()));
        $this->owner = $this->client('owner', 'bearer', null);
        $this->session = $this->fixture->session($this->owner);
        $this->other = $this->fixture->session($this->owner);
        $this->background(self::OWN, $this->session);
        $this->background(self::OF_ANOTHER, $this->other);
        $this->background(self::NOBODYS, null);
        $this->schedules->add(new Schedule('loop-1', 900, 'write tests', persisted: false, sessionId: $this->session));
        $this->schedules->add(new Schedule('loop-2', 900, 'their tests', persisted: false, sessionId: $this->other));
    }

    protected function tearDown(): void
    {
        $this->dispatcher->stop('test over');
        $this->fixture->tearDown();
        ProtocolFixture::removeTree($this->directory);
    }

    public function testItSeesTheBackgroundRunsOfItsSessionOnly(): void
    {
        $pinned = $this->pinned([Scope::Read]);

        foreach ([[], ['sessionId' => $this->session]] as $named) {
            self::assertSame([self::OWN], array_column($pinned->call('bg.list', $named)['items'], 'bgId'));
            self::assertSame(self::OWN, $pinned->call('bg.output', [...$named, 'bgId' => self::OWN])['bgId']);
            foreach ([self::OF_ANOTHER, self::NOBODYS] as $bgId) {
                self::assertSame('bg_not_found', self::refusedAs($pinned, 'bg.output', [...$named, 'bgId' => $bgId]));
            }
        }
        self::assertCount(3, $this->client('viewer', 'viewer', [Scope::Read])->call('bg.list')['items'], 'a viewer of everything sees them all');
        self::assertCount(3, $this->owner->call('bg.list')['items']);
    }

    public function testItHearsOfTheBackgroundRunsOfItsSessionOnly(): void
    {
        $pinned = $this->pinned([Scope::Read]);
        $events = $this->dispatcher->context()->background();
        self::assertNotNull($events);
        $events->poll();
        foreach ([[self::OWN, $this->session], [self::OF_ANOTHER, $this->other], [self::NOBODYS, null]] as [$id, $parent]) {
            $this->background($id, $parent, BackgroundSessionStatus::Stopped);
        }
        $events->poll();

        $heard = static fn (WireClient $client): array => array_values(array_map(
            static fn (array $event): array => [$event['type'], $event['data']['bgId']],
            array_filter($client->events(), static fn (array $event): bool => str_starts_with($event['type'], 'bg.')),
        ));
        self::assertSame([['bg.started', self::OWN], ['bg.status', self::OWN], ['bg.completed', self::OWN]], $heard($pinned));
        self::assertCount(9, $heard($this->owner));
    }

    /** Whether a pinned token may ever carry the write scope is the grant's business; it would change nothing of others. */
    public function testWithWriteScopeItStopsAndStartsNothingBeyondItsSession(): void
    {
        $pinned = $this->pinned([Scope::Read, Scope::Write]);

        self::assertSame('bg_not_found', self::refusedAs($pinned, 'bg.stop', ['bgId' => self::OF_ANOTHER]));
        self::assertSame('bg_not_found', self::refusedAs($pinned, 'bg.inject', ['bgId' => self::NOBODYS, 'sessionId' => $this->session]));
        self::assertSame('viewer_session_denied', self::refusedAs($pinned, 'bg.inject', ['bgId' => self::OWN, 'sessionId' => $this->other]));
        self::assertSame('viewer_session_denied', self::refusedAs($pinned, 'bg.spawn', ['task' => 'look around']));
        self::assertSame('viewer_session_denied', self::refusedAs($pinned, 'bg.spawn', ['task' => 'look around', 'sessionId' => $this->other]));
        foreach (['workflow.status', 'workflow.pause'] as $method) {
            self::assertSame('viewer_session_denied', self::refusedAs($pinned, $method, ['workflowId' => 'plan-0000000a-1']), $method);
            self::assertNotSame('viewer_session_denied', self::refusedAs($pinned, $method, ['workflowId' => 'plan-0000000a-1', 'sessionId' => $this->session]), $method);
        }
        self::assertFalse($this->supervisor->session(self::OF_ANOTHER)?->isSettled());
    }

    public function testSchedulesAreChangedByAWriterAndAddedByNobodyPinned(): void
    {
        $add = ['action' => 'add', 'name' => 'hourly', 'interval' => '1h', 'prompt' => 'look around', 'sessionId' => $this->session];
        $names = fn (): array => array_map(static fn (Schedule $row): string => $row->name, array_values($this->schedules->all()));
        $before = $names();

        $reader = $this->client('viewer', 'viewer', [Scope::Read]);
        self::assertSame(-32003, $reader->request('schedules.set', $add)['error']['code'], 'reading is not changing');
        $pinned = $this->pinned([Scope::Read]);
        self::assertSame(-32003, $pinned->request('schedules.set', $add)['error']['code']);
        self::assertSame(['loop-1'], array_column($pinned->call('schedules.list', ['sessionId' => $this->session])['items'], 'name'));

        $writer = $this->pinned([Scope::Read, Scope::Write], 'pinned-writer');
        self::assertSame('viewer_session_denied', self::refusedAs($writer, 'schedules.set', $add), 'a new row is the whole project\'s');
        foreach (['nightly', 'loop-2'] as $name) {
            foreach (['disable', 'delete'] as $action) {
                self::assertSame('schedule_not_found', self::refusedAs($writer, 'schedules.set', ['action' => $action, 'name' => $name, 'sessionId' => $this->session]));
            }
        }
        self::assertSame($before, $names());
        self::assertTrue($this->schedules->get('nightly')?->enabled);
        self::assertSame([], $writer->call('schedules.set', ['action' => 'delete', 'name' => 'loop-1', 'sessionId' => $this->session])['items'], 'a loop of its session is its own');

        $this->owner->call('schedules.set', $add);
        self::assertContains('hourly', $names(), 'a writer that is not pinned adds one');
    }

    public function testTheWholeLedgerIsToItThatOfItsSessions(): void
    {
        foreach ([[$this->session, 5], [$this->session, 6], [$this->other, 100]] as [$sessionId, $tokens]) {
            self::assertTrue($this->fixture->store->appendUsageRecord($sessionId, Usage::new($tokens, 0.5), 'model-of-' . $sessionId));
        }
        $all = static fn (WireClient $client, array $with = []): array => $client->call('usage.rollup', ['scope' => 'all'] + $with);

        $pinned = $this->pinned([Scope::Read]);
        foreach ([[], ['sessionId' => $this->session], ['days' => 7], ['sessions' => [$this->session, $this->other]]] as $with) {
            $told = $all($pinned, $with);
            self::assertSame([2, 11], [$told['totals']['calls'], $told['totals']['totalTokens']]);
            self::assertSame(['model-of-' . $this->session], array_column($told['models'], 'model'));
            self::assertSame(['model-of-' . $this->session], array_column($told['days'], 'model'));
        }
        self::assertSame(0, $all($pinned, ['sessions' => [$this->other]])['totals']['calls'], 'what a client asks for takes away, and adds nothing');

        self::assertSame(111, $all($this->client('two', 'viewer', [Scope::Read], [$this->session, $this->other]))['totals']['totalTokens']);
        self::assertSame(111, $all($this->client('every', 'viewer', [Scope::Read]))['totals']['totalTokens']);
        self::assertSame(111, $all($this->owner)['totals']['totalTokens']);
        self::assertSame(11, $all($this->owner, ['sessions' => [$this->session]])['totals']['totalTokens'], 'as a gateway asks for its pinned client');
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @param list<Scope> $scopes */
    private function pinned(array $scopes, string $id = 'pinned'): WireClient
    {
        return $this->client($id, 'viewer', $scopes, [$this->session]);
    }

    /**
     * @param list<Scope>|null $scopes
     * @param list<string>|null $sessions
     */
    private function client(string $id, string $principal, ?array $scopes, ?array $sessions = null): WireClient
    {
        $client = WireClient::open(
            $this->dispatcher,
            $id,
            $principal,
            $scopes === null ? null : array_map(static fn (Scope $scope): string => $scope->value, $scopes),
            viewerSessions: $sessions,
        );
        $client->hello();

        return $client;
    }

    /** @param array<string, mixed> $params */
    private static function refusedAs(WireClient $client, string $method, array $params): ?string
    {
        return $client->request($method, $params)['error']['data']['kind'] ?? null;
    }

    private function background(string $id, ?string $parent, BackgroundSessionStatus $status = BackgroundSessionStatus::Running): void
    {
        $this->supervisor->addSession(new BackgroundSession(
            id: $id,
            name: 'Port it',
            agent: new Agent(name: 'coder', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: 'port it',
            workingDirectory: $this->fixture->root,
            status: $status,
            tags: $parent === null ? [] : [BackgroundSession::PARENT_TAG_PREFIX . $parent],
        ));
    }
}

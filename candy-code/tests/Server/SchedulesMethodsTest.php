<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\ServerContext;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * `schedules.list` and `schedules.set`: the rows of schedules.json a client of
 * one project may see, as data, and the changes `/schedules` makes to them.
 */
final class SchedulesMethodsTest extends TestCase
{
    private ProtocolFixture $fixture;

    private ScheduleRegistry $registry;

    private Dispatcher $dispatcher;

    private WireClient $client;

    private string $file;

    private string $session;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
        $root = $this->fixture->root;
        mkdir($this->fixture->dir . '/other');
        $this->file = $this->fixture->dir . '/schedules.json';
        file_put_contents($this->file, (string) json_encode(['version' => 1, 'schedules' => [
            ['name' => 'nightly', 'every' => 86_400, 'prompt' => 'run the suite', 'root' => $root, 'nextDue' => 4_000_000_000],
            ['name' => 'ping', 'every' => 60, 'prompt' => 'check on things', 'root' => $root, 'enabled' => false, 'kind' => Schedule::KIND_HEARTBEAT, 'nextDue' => 4_000_000_000],
            ['name' => 'secret-job', 'every' => 60, 'prompt' => 'their business', 'root' => $this->fixture->dir . '/other', 'nextDue' => 4_000_000_000],
            ['name' => 'homeless', 'every' => 60, 'prompt' => 'whose is this', 'nextDue' => 4_000_000_000],
        ]]));
        $this->registry = ScheduleRegistry::atPath($this->file, $root);
        $hub = SessionHub::new($this->fixture->hub->workspace()->withService(ScheduleRegistry::class, $this->registry));
        $this->dispatcher = Dispatcher::new(ServerContext::new($hub, ServerConfig::new($this->fixture->dir)->withRoot($root), 'test', Loop::get()));
        $this->client = WireClient::open($this->dispatcher, 'owner');
        $this->client->hello();
        $this->session = $this->fixture->session($this->client);
    }

    protected function tearDown(): void
    {
        $this->dispatcher->stop('test over');
        $this->fixture->tearDown();
    }

    public function testTheListHoldsTheRowsOfThisProjectAndOnlyCountsTheOthers(): void
    {
        $this->registry->add(new Schedule('loop-1', 900, 'write tests', persisted: false, sessionId: $this->session));
        $this->registry->add(new Schedule('loop-2', 900, 'somebody else', persisted: false, sessionId: 'other'));

        $answer = $this->client->call('schedules.list', ['sessionId' => $this->session]);

        $rows = array_column($answer['items'], null, 'name');
        self::assertSame(['nightly', 'ping', 'homeless', 'loop-1'], array_keys($rows));
        self::assertSame(['task', 'heartbeat', 'task', 'loop'], array_column($rows, 'kind'));
        self::assertSame([true, false, true, true], array_column($rows, 'enabled'));
        self::assertSame([86_400, 4_000_000_000, 'run the suite', null, null], [$rows['nightly']['everySeconds'], $rows['nightly']['nextDue'], $rows['nightly']['prompt'], $rows['nightly']['last'], $rows['nightly']['busy']]);
        self::assertSame([false, ''], [$rows['homeless']['bound'], $rows['homeless']['prompt']], 'nobody can say whose prompt it is');
        self::assertSame([1, 1], [$answer['elsewhere'], $answer['problems']]);
        $wire = (string) json_encode($answer, \JSON_UNESCAPED_SLASHES);
        foreach (['their business', 'secret-job', 'somebody else', $this->fixture->dir] as $foreign) {
            self::assertStringNotContainsString($foreign, $wire);
        }
        self::assertSame(['nightly', 'ping', 'homeless'], array_column($this->client->call('schedules.list')['items'], 'name'), 'a loop belongs to a session');
    }

    public function testARowSaysWhatItsLastFireDidAndWhichRunIsStillGoing(): void
    {
        $this->registry->load();
        $this->registry->noteNextDue('nightly', 1);
        $this->registry->persist();
        $this->registry->fireDue(100, static fn (): string => 'bg_1');

        $row = $this->client->call('schedules.list')['items'][0];

        self::assertSame([['action' => 'fired', 'at' => 100], ['bgId' => 'bg_1', 'since' => 100]], [$row['last'], $row['busy']]);
    }

    /** A panel reads the list again and again; the command it used before wrote its rows into the conversation. */
    public function testReadingTheListLeavesTheConversationAlone(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $before = $this->client->call('session.get', ['sessionId' => $this->session])['messages'];
        $this->client->clear();

        $this->client->call('schedules.list', ['sessionId' => $this->session]);
        $this->client->call('schedules.set', ['sessionId' => $this->session, 'action' => 'disable', 'name' => 'nightly']);
        $this->fixture->run();

        self::assertSame([], $this->client->events('message.created'));
        self::assertSame($before, $this->client->call('session.get', ['sessionId' => $this->session])['messages']);
    }

    public function testRowsAreDisabledEnabledDeletedAndAdded(): void
    {
        $answer = $this->client->call('schedules.set', ['action' => 'disable', 'name' => 'nightly']);
        self::assertFalse($answer['items'][0]['enabled']);
        self::assertStringContainsString('nightly', $answer['message']);
        self::assertFalse($this->onDisk()['nightly']['enabled']);

        self::assertTrue($this->client->call('schedules.set', ['action' => 'enable', 'name' => 'nightly'])['items'][0]['enabled']);
        $this->client->call('schedules.set', ['action' => 'delete', 'name' => 'nightly']);
        self::assertArrayNotHasKey('nightly', $this->onDisk());

        $answer = $this->client->call('schedules.set', ['sessionId' => $this->session, 'action' => 'add', 'name' => 'hourly', 'interval' => '1h', 'prompt' => 'look around', 'heartbeat' => true]);
        self::assertSame([3600, 'look around', 'heartbeat'], [$answer['items'][2]['everySeconds'], $answer['items'][2]['prompt'], $answer['items'][2]['kind']]);
        self::assertSame(realpath($this->fixture->root), $this->onDisk()['hourly']['root']);
    }

    public function testARowOfAnotherProjectOrSessionCannotBeChanged(): void
    {
        $this->registry->add(new Schedule('loop-2', 900, 'somebody else', persisted: false, sessionId: 'other'));

        foreach (['secret-job', 'loop-2', 'nobody'] as $name) {
            foreach (['enable', 'disable', 'delete'] as $action) {
                self::assertSame('schedule_not_found', $this->refusal($this->client, ['sessionId' => $this->session, 'action' => $action, 'name' => $name]), "$action $name");
            }
        }
        self::assertArrayHasKey('secret-job', $this->onDisk());
        self::assertNotNull($this->registry->get('loop-2'));
    }

    public function testWhatTheCommandRefusesIsRefusedHereToo(): void
    {
        $add = ['action' => 'add', 'name' => 'hourly', 'interval' => '1h', 'prompt' => 'look around'];
        foreach ([['interval' => '15x'], ['interval' => '1s'], ['prompt' => ' '], ['name' => '../x'], ['name' => 'nightly'], ['permissionMode' => 'bypass-permissions']] as $bad) {
            self::assertSame('schedule_refused', $this->refusal($this->client, [...$add, ...$bad]), (string) json_encode($bad));
        }
        self::assertSame(['nightly', 'ping', 'secret-job', 'homeless'], array_keys($this->onDisk()));
    }

    public function testAViewerReadsButChangesNothingAndAPinnedOneSeesOnlyItsSessionsLoops(): void
    {
        $this->registry->add(new Schedule('loop-1', 900, 'write tests', persisted: false, sessionId: $this->session));
        $viewer = WireClient::open($this->dispatcher, 'viewer', 'viewer', [Scope::Read->value]);
        $viewer->hello();
        $pinned = WireClient::open($this->dispatcher, 'pinned', 'viewer', [Scope::Read->value], viewerSessions: [$this->session]);
        $pinned->hello();

        self::assertCount(4, $viewer->call('schedules.list', ['sessionId' => $this->session])['items']);
        self::assertSame(-32003, $viewer->request('schedules.set', ['action' => 'disable', 'name' => 'nightly'])['error']['code']);
        $answer = $pinned->call('schedules.list', ['sessionId' => $this->session]);
        self::assertSame([['loop-1'], 0, 0], [array_column($answer['items'], 'name'), $answer['elsewhere'], $answer['problems']]);
        self::assertSame([], $pinned->call('schedules.list')['items']);
    }

    /** With its directory gone there is no process of its own to ask, and this one would answer with this project's rows. */
    public function testASessionOfAnotherDirectoryIsNotAnsweredWithThisProjectsRows(): void
    {
        $this->fixture->store->createSession('orphan', 'p', 'm', name: 'orphan', cwd: $this->fixture->dir . '/gone');

        self::assertSame('session_root_missing', $this->client->request('schedules.list', ['sessionId' => 'orphan'])['error']['data']['kind']);
        self::assertSame('session_root_missing', $this->refusal($this->client, ['sessionId' => 'orphan', 'action' => 'disable', 'name' => 'nightly']));
    }

    /** @param array<string, mixed> $params */
    private function refusal(WireClient $client, array $params): mixed
    {
        return $client->request('schedules.set', $params)['error']['data']['kind'] ?? null;
    }

    /** @return array<string, array<string, mixed>> the file's rows by name */
    private function onDisk(): array
    {
        return array_column(json_decode((string) file_get_contents($this->file), true)['schedules'], null, 'name');
    }
}

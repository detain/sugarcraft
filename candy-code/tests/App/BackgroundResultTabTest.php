<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\App\Tabs\CloseTabMsg;
use SugarCraft\Code\App\Tabs\OpenTabMsg;
use SugarCraft\Code\App\Tabs\TabScopedMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;

/**
 * The result of a background run goes to the conversation that started it,
 * also when another tab is in front: only the front tab polls.
 */
final class BackgroundResultTabTest extends TestCase
{
    private BackgroundSupervisor $supervisor;

    protected function setUp(): void
    {
        $this->supervisor = new BackgroundSupervisor();
    }

    public function testTheTabThatStartedARunGetsItsResultWhileAnotherIsInFront(): void
    {
        $app = $this->twoTabs();
        $this->supervisor->addSession(self::job('r1', BackgroundSessionStatus::Running, 'one'));
        $app = $this->tick($app);
        self::assertSame(['r1' => 'running'], $this->parked($app)->backgroundStatuses());
        self::assertSame([], $app->chat?->backgroundStatuses());

        $this->supervisor->addSession(self::job('r1', BackgroundSessionStatus::Completed, 'one'));
        $app = $this->tick($app);

        self::assertTrue($this->parked($app)->inFlight, 'its turn starts behind the front tab');
        self::assertStringContainsString('the answer of r1', self::text($this->parked($app)));
        self::assertFalse($app->chat?->inFlight);
        self::assertStringNotContainsString('r1', self::text($app->chat));

        $once = self::text($this->parked($app));
        self::assertSame($once, self::text($this->parked($this->tick($app))), 'told once');
    }

    /** The run can end before the tab that started it was ever told that it runs. */
    public function testARunThatEndedBeforeTheFirstPollIsStillItsOwnTabs(): void
    {
        $app = $this->twoTabs();
        $this->supervisor->addSession(self::job('r1', BackgroundSessionStatus::Completed, 'one'));

        $app = $this->tick($app);

        self::assertStringContainsString('the answer of r1', self::text($this->parked($app)));
        self::assertStringNotContainsString('r1', self::text($app->chat));
    }

    public function testTheFrontTabHearsOfItsOwnRunsAndOfThoseNobodyElseHolds(): void
    {
        $app = $this->twoTabs();
        foreach (['mine' => 'two', 'closed' => 'a conversation of no tab', 'nobodys' => null] as $id => $parent) {
            $this->supervisor->addSession(self::job($id, BackgroundSessionStatus::Running, $parent));
        }

        $app = $this->tick($app);

        self::assertSame(['mine', 'closed', 'nobodys'], array_keys($app->chat?->backgroundStatuses() ?? []));
        self::assertSame([], $this->parked($app)->backgroundStatuses());
    }

    public function testARunOfAClosedTabIsTheFrontTabsAgain(): void
    {
        $app = $this->twoTabs();
        $this->supervisor->addSession(self::job('r1', BackgroundSessionStatus::Running, 'one'));
        $app = $this->tick($app);
        [$app] = $app->update(new CloseTabMsg('tab-1'));
        self::assertNull($app->deck?->model('tab-1'));
        $app = $this->tick($app);

        $this->supervisor->addSession(self::job('r1', BackgroundSessionStatus::Completed, 'one'));

        self::assertStringContainsString('the answer of r1', self::text($this->tick($app)->chat));
    }

    /** Stopped by the user from another tab: said, with no turn, as in the tab that stopped it. */
    public function testARunStoppedFromTheFrontTabStartsNoTurnBehindIt(): void
    {
        $app = $this->twoTabs();
        $this->supervisor->addSession(self::job('r1', BackgroundSessionStatus::Running, 'one'));
        $app = $this->tick($app);
        $this->supervisor->addSession(self::job('r1', BackgroundSessionStatus::Stopped, 'one'));
        $this->supervisor->markAnnounced('r1');

        $app = $this->tick($app);

        self::assertFalse($this->parked($app)->inFlight);
        self::assertSame(['r1' => 'stopped'], $this->parked($app)->backgroundStatuses());
        self::assertStringContainsString('is now stopped', self::text($this->parked($app)));
    }

    /** Conversation "one" behind, "two" in front. */
    private function twoTabs(): App
    {
        $chat = fn (string $id): Chat => new Chat(backend: new EchoBackend(), backgroundSupervisor: $this->supervisor, currentSessionId: $id);
        $app = App::new(new EchoProvider(), 'test-model')
            ->withChat($chat('one'))
            ->withTabFactory(static fn (?string $sessionId): Chat => $chat((string) $sessionId));
        [$app] = $app->update(new WindowSizeMsg(100, 30));
        [$app] = $app->update(new OpenTabMsg('two', 'two'));
        self::assertSame('tab-2', $app->deck?->activeKey());

        return $app;
    }

    /** One poll of the front tab, with what the shell hands on. */
    private function tick(App $app): App
    {
        [$app, $cmd] = $app->update(new BackgroundTickMsg());
        foreach (self::handedOn($cmd) as $msg) {
            [$app] = $app->update($msg);
        }

        return $app;
    }

    /** @return list<TabScopedMsg> */
    private static function handedOn(?\Closure $cmd): array
    {
        $msg = $cmd === null ? null : $cmd();
        if ($msg instanceof BatchMsg) {
            return array_merge(...array_map(self::handedOn(...), array_values($msg->cmds)));
        }

        return $msg instanceof TabScopedMsg && $msg->inner() instanceof BackgroundTickMsg ? [$msg] : [];
    }

    private function parked(App $app): Chat
    {
        $chat = $app->deck?->model('tab-1');
        self::assertInstanceOf(Chat::class, $chat);

        return $chat;
    }

    private static function text(?Chat $chat): string
    {
        return implode("\n", array_map(static fn (Message $message): string => $message->content, $chat->history ?? []));
    }

    private static function job(string $id, BackgroundSessionStatus $status, ?string $parent): BackgroundSession
    {
        return (new BackgroundSession(
            id: $id,
            name: "job {$id}",
            agent: new Agent(name: 'coder', description: '', prompt: '', model: 'test-model', provider: 'test', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'some work',
            workingDirectory: '/tmp',
            tags: $parent === null ? [] : [BackgroundSession::PARENT_TAG_PREFIX . $parent],
        ))->withOutput($status === BackgroundSessionStatus::Running ? '' : "the answer of {$id}\n")->withStatus($status);
    }
}

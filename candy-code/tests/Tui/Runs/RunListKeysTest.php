<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Runs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tui\Runs\RunListPane;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/** The run list from the keyboard and the mouse, through the shell as a terminal drives it. */
final class RunListKeysTest extends TestCase
{
    /** @var \ArrayObject<int, mixed> */
    private \ArrayObject $inbox;

    protected function setUp(): void
    {
        $this->inbox = new \ArrayObject();
        self::forgetTheFrame();
    }

    protected function tearDown(): void
    {
        self::forgetTheFrame();
    }

    public function testDownOnABlankPromptOpensTheListMidTurnAndShowsIt(): void
    {
        $app = $this->app();
        $this->assertStringContainsString('agents: ', self::plain($app));

        $open = self::press($app, KeyType::Down);

        $this->assertSame('r1', $open->runList?->runId);
        $this->assertTrue($open->chat?->inFlight);
        $frame = self::plain($open);
        $this->assertStringContainsString('▸ ⠋ explore', $frame);
        $this->assertStringContainsString('reviewer', $frame);
        $this->assertStringNotContainsString('agents: ', $frame, 'the strip gives its place to the list');
        $this->assertGreaterThan(strpos($frame, '> '), strpos($frame, '▸ ⠋ explore'), 'below the input box');
    }

    public function testDownWithoutRunsDoesNothing(): void
    {
        $app = $this->app(0);

        $this->assertNull(self::press($app, KeyType::Down)->runList);
        $this->assertNull(self::press($app, KeyType::Down, alt: true)->runList);
    }

    public function testDownIsTheHistorysUntilTheBlankPromptIsReached(): void
    {
        $recalled = self::press($this->app(), KeyType::Up);
        $this->assertSame('go', $recalled->chat?->inputBuf);

        $blank = self::press($recalled, KeyType::Down);
        $this->assertSame('', $blank->chat?->inputBuf);
        $this->assertNull($blank->runList, 'the press that ends the walk stops at the prompt');
        $this->assertNotNull(self::press($blank, KeyType::Down)->runList, 'the next one opens the list');
    }

    public function testDownInADraftKeepsItsMeaning(): void
    {
        foreach (['one line', ' ', "two\nlines", '/', '/he'] as $draft) {
            $app = $this->app();
            $app = $app->withChat($app->chat?->withDraft($draft, \strlen($draft)));
            $next = self::press($app, KeyType::Down);
            $this->assertNull($next->runList, json_encode($draft) . ' keeps the key');
            $this->assertSame($draft, $next->chat?->inputBuf);
        }
    }

    public function testAltDownOpensTheListOverADraftAndLeavesItAlone(): void
    {
        $app = $this->app();
        $app = $app->withChat($app->chat?->withDraft('half a thought', 4));

        $open = self::press($app, KeyType::Down, alt: true);
        $this->assertSame('r1', $open->runList?->runId);
        $this->assertSame('r1', self::press($open, KeyType::Down, alt: true)->runList?->runId);
        $this->assertNull(self::press($open, KeyType::Up, alt: true)->runList);
        $this->assertSame(['half a thought', 4], self::press($open, KeyType::Escape)->chat?->draft());
    }

    public function testDownGoesRoundAndUpLeavesFromTheFirstRow(): void
    {
        $at = self::press($this->app(), KeyType::Down);
        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            $seen[] = $at->runList?->runId;
            $at = self::press($at, KeyType::Down);
        }
        $this->assertSame(['r1', 'r2', 'r3', 'r1'], $seen);

        $back = self::press($at, KeyType::Up);
        $this->assertSame('r1', $back->runList?->runId);
        $out = self::press($back, KeyType::Up);
        $this->assertNull($out->runList, 'from the first row up is the prompt');
        $this->assertSame('', $out->chat?->inputBuf);
        $this->assertSame('go', self::press($out, KeyType::Up)->chat?->inputBuf, 'where ↑ is the history again');
    }

    public function testEnterOpensTheRunAndEscapeReturnsToTheMainChatFromTheListOverIt(): void
    {
        $view = self::press(self::press(self::press($this->app(), KeyType::Down), KeyType::Down), KeyType::Enter);
        $this->assertSame('r2', $view->agentViewTarget);
        $this->assertNull($view->runList);

        $list = self::press($view, KeyType::Down);
        $this->assertSame('r1', $list->runList?->runId, 'the list opens over an agent\'s view too');
        $this->assertSame('r2', $list->agentViewTarget);

        $main = self::press($list, KeyType::Escape);
        $this->assertNull($main->runList);
        $this->assertNull($main->agentViewTarget);
        $this->assertTrue(self::press($main, KeyType::Escape)->chat?->inFlight, 'and was no half of a cancel');
    }

    public function testAnotherKeyClosesTheListAndLandsInTheInput(): void
    {
        [$typed] = self::press($this->app(), KeyType::Down)->update(new KeyMsg(KeyType::Char, 'h'));

        $this->assertNull($typed->runList);
        $this->assertSame('h', $typed->chat?->inputBuf);
    }

    public function testCStopsOnlyTheSelectedRunAndXTakesAFinishedOneOff(): void
    {
        $token = new CancellationSource();
        $app = $this->app(token: $token);
        $second = self::press(self::press($app, KeyType::Down), KeyType::Down);

        [$stopped] = $second->update(new KeyMsg(KeyType::Char, 'c'));
        $this->assertSame(['call_2'], $token->takeToolCancels());
        $this->assertFalse($token->isSoftCancelled(), 'the turn itself carries on');
        $this->assertSame('r2', $stopped->runList?->runId);

        $app->chat?->agentLive()->apply(self::finished('r2'));
        [$left] = $stopped->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertSame(['r1', 'r3'], array_map(static fn ($entry): string => $entry->state->id, $left->runEntries()));
        $this->assertSame([], $token->takeToolCancels());
        $this->assertSame('r3', self::press($left, KeyType::Enter)->agentViewTarget, 'the run in its place is selected');
    }

    public function testAListWhoseLastRunLeftIsClosedForGood(): void
    {
        $app = $this->app(1);
        $app->chat?->agentLive()->apply(self::finished('r1'));
        [$gone] = self::press($app, KeyType::Down)->update(new KeyMsg(KeyType::Char, 'x'));

        $this->assertNull($gone->runList);
        $gone->chat?->agentLive()->apply(self::started(2));
        $this->assertStringContainsString('agents: ', self::plain($gone), 'the next run does not open it');
    }

    /** The prompt has the keys; the list waits for its answer. */
    public function testAPermissionPromptTakesTheKeysAndTheListIsStillThereAfterwards(): void
    {
        $list = self::press($this->app(), KeyType::Down);
        $arguments = ['command' => 'make install'];
        $this->inbox[] = [1, new ToolStarted('call_9', 'Bash', $arguments)];
        $this->inbox[] = [1, new PermissionAsked(new PendingAsk(
            PendingAsk::askId('call_9', 'Bash', $arguments), 'call_9', 'Bash', $arguments, 'needs approval', 'gate', 'default',
            [PermissionReply::Once->value, PermissionReply::Reject->value], ['tool' => 'Bash'], static function (): void {
            },
        ))];
        $asked = $list;
        for ($i = 0; $i < 3; $i++) {
            [$asked] = $asked->update(new ToolEventPumpMsg());
        }
        $this->assertNotNull($asked->chat?->pendingPermission(), 'fixture: the prompt is up');

        $down = self::press($asked, KeyType::Down);
        $this->assertSame('r1', $down->runList?->runId, 'an arrow does not move the list behind it');
        $answered = self::press($down, KeyType::Escape);
        $this->assertNull($answered->chat?->pendingPermission());
        $this->assertSame('r1', $answered->runList?->runId);
        $this->assertSame('r2', self::press($answered, KeyType::Down)->runList?->runId);
    }

    public function testARowOpensWithAClickAndTheWheelMovesWithoutGoingRound(): void
    {
        $open = self::press($this->app(), KeyType::Down);
        self::plain($open);
        $zone = Chat::zoneAt(...self::cellOf('r2'));
        $this->assertSame(RunListPane::ZONE_PREFIX . 'r2', $zone?->id);

        [$x, $y] = self::cellOf('r1');
        $wheeled = $open;
        $at = [];
        foreach ([MouseButton::WheelUp, MouseButton::WheelDown, MouseButton::WheelDown, MouseButton::WheelDown] as $button) {
            $wheeled = self::told($wheeled, new MouseWheelMsg($x, $y, $button, MouseAction::Press));
            $at[] = $wheeled->runList?->runId;
        }
        $this->assertSame(['r1', 'r2', 'r3', 'r3'], $at);

        [$x, $y] = self::cellOf('r2');
        $clicked = self::told(self::told($open, new MouseClickMsg($x, $y, MouseButton::Left, MouseAction::Press)), new MouseReleaseMsg($x, $y, MouseButton::Left, MouseAction::Release));
        $this->assertSame('r2', $clicked->agentViewTarget);
        $this->assertNull($clicked->runList);
    }

    /** @return array{0: int, 1: int} a cell of the row of run $id, as the terminal reports it */
    private static function cellOf(string $id): array
    {
        $zone = Renderer::scanner()->get(RunListPane::ZONE_PREFIX . $id);
        self::assertNotNull($zone, "the row of {$id} is on screen");
        [$col, $row] = Renderer::zoneOrigin();

        return [$zone->startCol + $col + 3, $zone->startRow + $row];
    }

    private static function press(App $app, KeyType $key, bool $alt = false): App
    {
        return self::told($app, new KeyMsg($key, alt: $alt));
    }

    private static function told(App $app, Msg $msg): App
    {
        [$next, $cmd] = $app->update($msg);
        $answer = $cmd instanceof \Closure ? $cmd() : null;

        return $answer instanceof Msg ? $next->update($answer)[0] : $next;
    }

    private function app(int $runs = 3, ?CancellationSource $token = null): App
    {
        $history = [Message::user('go')];
        for ($i = 1; $i <= $runs; $i++) {
            $history[] = Message::toolRunning(new ToolCall('Task', [], "call_{$i}"));
        }
        $chat = new Chat(history: $history, backend: new EchoBackend(), inFlight: true, generation: 1, inFlightCancellation: $token ?? new CancellationSource(), liveToolEvents: $this->inbox);
        for ($i = 1; $i <= $runs; $i++) {
            $chat->agentLive()->apply(self::started($i));
        }

        return App::new($this->createMock(ProviderInterface::class), 'm')->withChat($chat)->update(new WindowSizeMsg(100, 24))[0];
    }

    private static function started(int $i): SubAgentActivity
    {
        return new SubAgentActivity(SubAgentActivity::OP_STARTED, "r{$i}", ['', 'explore', 'reviewer', 'coder'][$i], "task {$i}", 1, '', parentCallId: "call_{$i}");
    }

    private static function finished(string $id): SubAgentActivity
    {
        return new SubAgentActivity(SubAgentActivity::OP_FINISHED, $id, 'explore', '', 2, 'done', parentCallId: 'call_1', outcome: SubAgentActivity::OUTCOME_COMPLETE);
    }

    private static function plain(App $app): string
    {
        $view = $app->view();

        return Ansi::strip(\is_string($view) ? $view : $view->body);
    }

    private static function forgetTheFrame(): void
    {
        Renderer::setAgentView(null);
        Renderer::clearZones();
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Runs;

use PHPUnit\Framework\Attributes\DataProvider;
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
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Lang;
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
use SugarCraft\Core\Msg\PasteMsg;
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
        $same = self::press(self::press($list, KeyType::Down), KeyType::Enter);
        $this->assertSame([null, 'r2'], [$same->runList, $same->agentViewTarget], 'also on the row of the run on screen');

        $main = self::press($list, KeyType::Escape);
        $this->assertNull($main->runList);
        $this->assertNull($main->agentViewTarget);
        $this->assertTrue(self::press($main, KeyType::Escape)->chat?->inFlight, 'and was no half of a cancel');
    }

    /**
     * Each Escape closes one thing, and the press after the last is no press
     * for the turn: not its soft stop, nor the first half of its cancel.
     *
     * @param list<string> $open what is opened, the last one on top
     */
    #[DataProvider('closedByEscape')]
    public function testEscapeOnePressTooManyLeavesTheTurnGoing(array $open, int $presses): void
    {
        $token = new CancellationSource();
        $app = $this->app(token: $token, stepping: true);
        foreach ($open as $what) {
            $app = match ($what) {
                'view' => $app->openAgentView('r2'),
                'list' => self::press($app, KeyType::Down, alt: true),
                'prompt' => $this->asked($app),
                'help' => self::type($app, '?'),
                'palette' => self::told($app, new KeyMsg(KeyType::Char, 'p', ctrl: true)),
                default => $app->withChat($app->chat?->withDraft($what, \strlen($what))),
            };
        }
        $still = static fn (App $at): array => array_keys(array_filter([
            'view' => $at->agentViewTarget !== null, 'list' => $at->runList !== null, 'prompt' => $at->chat?->pendingPermission() !== null,
            'help' => $at->chat?->keyHelp() !== null, 'palette' => $at->chat?->palette() !== null, 'popup' => $at->chat?->ownsEscape() === true,
        ]));
        for ($i = 0; $i < $presses; $i++) {
            $this->assertNotSame([], $still($app), "press {$i} has something to close");
            $app = self::press($app, KeyType::Escape);
        }
        $this->assertSame([], $still($app));

        $app = self::press(self::press($app, KeyType::Escape), KeyType::Escape);

        $this->assertSame([false, false, true], [$token->isSoftCancelled(), $token->isCancelled(), $app->chat?->inFlight]);
        $this->assertSame([], $token->takeToolCancels());
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function closedByEscape(): iterable
    {
        yield 'the list' => [['list'], 1];
        yield 'a view' => [['view'], 1];
        yield 'the list over a view' => [['view', 'list'], 1];
        foreach (['a prompt' => 'prompt', 'the keys' => 'help', 'the palette' => 'palette', 'the commands' => '/he'] as $name => $over) {
            yield "{$name} over a view" => [['view', $over], 2];
            // Those that are typed for take the list's place.
            yield "{$name} over the list" => [['list', $over], $over === 'prompt' ? 2 : 1];
            yield "{$name} over the list over a view" => [['view', 'list', $over], 2];
        }
    }

    public function testAnotherKeyClosesTheListAndLandsInTheInput(): void
    {
        [$typed] = self::press($this->app(), KeyType::Down)->update(new KeyMsg(KeyType::Char, 'h'));

        $this->assertNull($typed->runList);
        $this->assertSame('h', $typed->chat?->inputBuf);
    }

    /** One ↓ too many at the end of the history, and then a message is typed. */
    #[\PHPUnit\Framework\Attributes\TestWith(['can you look'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['x marks it'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['7 days'])]
    public function testWhatIsTypedOverTheListGoesWholeIntoTheBoxAndTouchesNoRun(string $message): void
    {
        $token = new CancellationSource();
        $app = $this->app(token: $token);
        $app->chat?->agentLive()->apply(self::finished('r1'));
        foreach ([null, 'r2'] as $view) {
            $list = self::press($view === null ? $app : $app->openAgentView($view), KeyType::Down);
            $this->assertNotNull($list->runList);
            $typed = self::type($list, $message);

            $this->assertSame([null, $message, $view], [$typed->runList, $typed->chat?->inputBuf, $typed->agentViewTarget]);
            $this->assertCount(3, $typed->runEntries());
        }
        $this->assertSame([], $token->takeToolCancels());

        [$pasted] = self::press($app, KeyType::Down)->update(new PasteMsg('copied'));
        $this->assertSame([null, 'copied'], [$pasted->runList, $pasted->chat?->inputBuf]);
    }

    public function testTheBarSaysThatEscapeGoesBackWhileTheListOrAViewIsOpen(): void
    {
        $app = $this->app();
        $bar = static fn (App $app): string => implode("\n", \array_slice(explode("\n", self::plain($app)), -3));
        $this->assertStringContainsString(Lang::t('tui.status.esc_esc_cancel'), $bar($app));

        foreach ([self::press($app, KeyType::Down), $app->openAgentView('r1'), $this->idle($app->openAgentView('r1'))] as $open) {
            $this->assertStringContainsString(Lang::t('tui.status.esc_goes_back'), $bar($open));
            $this->assertStringNotContainsString(Lang::t('tui.status.esc_esc_cancel'), $bar($open));
        }
    }

    public function testTheLeaderEndsWithTheNextKeyWhoeverTakesIt(): void
    {
        $token = new CancellationSource();
        $app = $this->app(token: $token);
        $list = self::press($app, KeyType::Down);

        $typed = self::type(self::ctrlX($list), 'hi c');
        $this->assertSame([null, 'hi c', false], [$typed->runList, $typed->chat?->inputBuf, $typed->agentViewLeader]);

        $moved = self::press(self::ctrlX($list), KeyType::Down);
        $this->assertSame(['r2', false], [$moved->runList?->runId, $moved->agentViewLeader]);
        $this->assertSame('c', self::type($moved, 'c')->chat?->inputBuf);

        // The leader of a view, and then a key that would open the list over it.
        $dropped = self::press(self::ctrlX($app->openAgentView('r2')), KeyType::Down);
        $this->assertSame([null, false], [$dropped->runList, $dropped->agentViewLeader]);

        // A prompt that comes up after it takes the next key.
        $asked = $this->asked(self::ctrlX($app->openAgentView('r2')));
        $answered = self::press($asked, KeyType::Escape);
        $this->assertNull($answered->chat?->pendingPermission());
        $this->assertSame('c', self::type($answered, 'c')->chat?->inputBuf);
        $this->assertSame([], $token->takeToolCancels());
    }

    public function testTheStopChordAsksFirstAndTheDismissChordTakesAFinishedOneOff(): void
    {
        $token = new CancellationSource();
        $app = $this->app(token: $token);
        $second = self::press(self::press($app, KeyType::Down), KeyType::Down);

        $asked = self::type(self::ctrlX($second), 'c');
        $this->assertSame([], $token->takeToolCancels());
        $this->assertStringContainsString(Lang::t('tui.runs.stop_arm', ['name' => 'reviewer']), self::plain($asked));
        $elsewhere = self::press(self::press($asked, KeyType::Down), KeyType::Up);
        $this->assertNull($elsewhere->pendingChipCancel, 'another key takes the question back');
        self::type(self::ctrlX($elsewhere), 'c');
        self::type(self::ctrlX($asked), 'x');
        $this->assertSame([], $token->takeToolCancels(), 'and a running one is never dismissed');

        $stopped = self::type(self::ctrlX($asked), 'c');
        $this->assertSame(['call_2'], $token->takeToolCancels());
        $this->assertFalse($token->isSoftCancelled(), 'the turn itself carries on');
        $this->assertSame('r2', $stopped->runList?->runId);

        $app->chat?->agentLive()->apply(self::finished('r2'));
        $this->assertSame(Lang::t('tui.app.bg_agent.finished', ['names' => 'explore']), self::type(self::ctrlX($stopped), 'c')->status);
        $left = self::type(self::ctrlX($stopped), 'x');
        $this->assertSame(['r1', 'r3'], array_map(static fn ($entry): string => $entry->state->id, $left->runEntries()));
        $this->assertSame([], $token->takeToolCancels());
        $this->assertSame('r3', self::press($left, KeyType::Enter)->agentViewTarget, 'the run in its place is selected');
    }

    public function testAListWhoseLastRunLeftIsClosedForGood(): void
    {
        $app = $this->app(1);
        $app->chat?->agentLive()->apply(self::finished('r1'));
        $gone = self::type(self::ctrlX(self::press($app, KeyType::Down)), 'x');

        $this->assertNull($gone->runList);
        $gone->chat?->agentLive()->apply(self::started(2));
        $this->assertStringContainsString('agents: ', self::plain($gone), 'the next run does not open it');
    }

    /** The prompt has the keys; the list waits for its answer. */
    public function testAPermissionPromptTakesTheKeysAndTheListIsStillThereAfterwards(): void
    {
        $asked = $this->asked(self::press($this->app(), KeyType::Down));

        $down = self::press($asked, KeyType::Down);
        $this->assertSame('r1', $down->runList?->runId, 'an arrow does not move the list behind it');
        $answered = self::press($down, KeyType::Escape);
        $this->assertNull($answered->chat?->pendingPermission());
        $this->assertSame('r1', $answered->runList?->runId);
        $this->assertSame('r2', self::press($answered, KeyType::Down)->runList?->runId);
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('asks')]
    public function testWhatIsAskedOverAnOpenRunIsShownAndItsAnswerLeavesTheRunOpen(string $tool, array $arguments, string $shown): void
    {
        $asked = $this->asked(self::press(self::press($this->app(), KeyType::Down), KeyType::Enter), $tool, $arguments);
        $this->assertStringContainsString($shown, self::plain($asked));

        $answered = self::press($asked, KeyType::Escape);
        $this->assertNull($answered->chat?->pendingPermission());
        $this->assertSame('r1', $answered->agentViewTarget, 'the Escape was the answer, not the way back');
        $this->assertNull(self::press($answered, KeyType::Escape)->agentViewTarget);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function asks(): iterable
    {
        yield 'a permission' => ['Bash', ['command' => 'make install'], 'make install'];
        yield 'a question' => ['AskUser', ['description' => 'Which color?', 'question' => 'Which color?', 'options' => ['red', 'green']], 'Which color?'];
    }

    private function idle(App $app): App
    {
        $chat = new Chat(history: [Message::user('go')], backend: new EchoBackend(), liveToolEvents: $this->inbox);

        return $app->withChat($chat->withSize(100, 24));
    }

    /**
     * $asked with a prompt up.
     *
     * @param array<string, mixed> $arguments
     */
    private function asked(App $asked, string $tool = 'Bash', array $arguments = ['command' => 'make install']): App
    {
        $this->inbox[] = [1, new ToolStarted('call_9', $tool, $arguments)];
        $this->inbox[] = [1, new PermissionAsked(new PendingAsk(
            PendingAsk::askId('call_9', $tool, $arguments), 'call_9', $tool, $arguments, 'needs approval', 'gate', 'default',
            [PermissionReply::Once->value, PermissionReply::Reject->value], ['tool' => $tool], static function (): void {
            },
        ))];
        for ($i = 0; $i < 3; $i++) {
            [$asked] = $asked->update(new ToolEventPumpMsg());
        }
        $this->assertNotNull($asked->chat?->pendingPermission(), 'fixture: the prompt is up');

        return $asked;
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

    private static function ctrlX(App $app): App
    {
        return self::told($app, new KeyMsg(KeyType::Char, 'x', ctrl: true));
    }

    private static function type(App $app, string $text): App
    {
        foreach (str_split($text) as $char) {
            $app = self::told($app, $char === ' ' ? new KeyMsg(KeyType::Space, ' ') : new KeyMsg(KeyType::Char, $char));
        }

        return $app;
    }

    private static function told(App $app, Msg $msg): App
    {
        [$next, $cmd] = $app->update($msg);
        $answer = $cmd instanceof \Closure ? $cmd() : null;

        return $answer instanceof Msg ? $next->update($answer)[0] : $next;
    }

    private function app(int $runs = 3, ?CancellationSource $token = null, bool $stepping = false): App
    {
        $history = [Message::user('go')];
        for ($i = 1; $i <= $runs; $i++) {
            $history[] = Message::toolRunning(new ToolCall('Task', [], "call_{$i}"));
        }
        $chat = new Chat(history: $history, backend: new EchoBackend(), inFlight: true, generation: 1, inFlightCancellation: $token ?? new CancellationSource(), liveToolEvents: $this->inbox, liveStep: $stepping ? new StepStarted(2, 1000) : null, liveStepGeneration: $stepping ? 1 : -1);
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

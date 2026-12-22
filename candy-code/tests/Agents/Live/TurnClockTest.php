<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\TurnClock;
use SugarCraft\Code\Agents\Live\TurnWait;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\DockPaneMsg;
use SugarCraft\Code\App\PermissionReplyMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Context\HistoryMemo;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\TokenDelta;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\AskOrigin;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * The turn's own figures count the time the turn worked: not the idle time
 * before it, and not the time a prompt waited for the user. While one does,
 * the frame says so instead of claiming the model is thinking.
 */
final class TurnClockTest extends TestCase
{
    private float $now = 1000.0;

    /** @var \ArrayObject<int, array{0: int, 1: object}> */
    private \ArrayObject $inbox;

    protected function setUp(): void
    {
        $this->inbox = new \ArrayObject();
        AgentLiveRegistry::of($this->inbox, fn (): float => $this->now);
    }

    public function testATurnAfterAnIdleGapStartsAtZeroWithNoStallWarning(): void
    {
        [$chat] = $this->turn()->update(new AssistantMsg(Message::assistant('done'), 1));
        self::assertFalse($chat->inFlight, 'fixture: the first turn ended');
        self::assertNull($chat->turnClock()->startedAt());

        $this->now += 180.0;
        foreach (['n', 'e', 'x', 't'] as $key) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, $key));
        }
        [$chat] = $chat->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($chat->inFlight, 'fixture: the second one runs');

        $frame = self::frame($chat);
        self::assertStringContainsString(Lang::t('tui.chat.assistant_thinking'), $frame);
        self::assertStringNotContainsString('3:0', $frame, 'the idle time is not the turn\'s');
        self::assertStringNotContainsString('no tokens', $frame);

        self::assertStringContainsString(Lang::t('tui.chat.assistant_thinking') . ' · 0:05', self::frame($this->pump($chat, 5.0)));
    }

    public function testAWaitForTheUserStopsBothFiguresAndTheyGoOnAfterIt(): void
    {
        $chat = $this->ask($this->pump($this->turn(), 20.0));
        $waiting = self::frame($chat);
        self::assertStringContainsString(Lang::t('tui.status.waiting_for_answer'), $waiting);
        self::assertStringNotContainsString('thinking', $waiting, 'nobody is');
        self::assertStringNotContainsString(Lang::t('tui.tool.running', ['call' => '']), $waiting, 'nor does the call it asks about run');
        self::assertStringContainsString('waiting for you: ', $waiting);

        $chat = $this->pump($chat, 180.0);
        self::assertStringNotContainsString('no tokens', self::frame($chat));

        [$chat] = $chat->update(new PermissionReplyMsg(PermissionReply::Once));
        self::assertNull($chat->pendingPermission(), 'fixture: answered');
        $resumed = self::frame($this->pump($chat, 4.0));
        self::assertStringContainsString(Lang::t('tui.chat.assistant_thinking') . ' · 0:24', $resumed);
        self::assertStringNotContainsString('no tokens', $resumed);

    }

    /** A long test run is not a silent model; a model that says nothing after it is. */
    public function testOnlyTheModelsOwnSilenceRaisesTheStallWarning(): void
    {
        $chat = $this->turn();
        $this->inbox[] = [1, new ToolStarted('call_1', 'Bash', ['command' => 'make test'])];
        $chat = $this->pump($chat, 1.0);
        for ($i = 0; $i < 30; ++$i) {
            $chat = $this->pump($chat, 10.0);
            self::assertStringNotContainsString('no tokens', self::frame($chat));
        }
        self::assertStringContainsString(Lang::t('tui.chat.assistant_thinking') . ' · 5:01', self::frame($chat), 'the turn\'s time is still the turn\'s');

        $this->inbox[] = [1, new ToolFinished('call_1', 'Bash', new ToolResult('call_1', 'ok'))];
        $chat = $this->pump($chat, 0.0);
        self::assertStringNotContainsString('no tokens', self::frame($this->pump($chat, 59.0)));
        self::assertStringContainsString('no tokens for 1:01', self::frame($this->pump($chat, 2.0)), 'counted from the end of the tool');
    }

    /** A tick walks no rows: a turn can be thousands long. Two tabs do not undo each other's answer. */
    public function testATickDoesNotWalkTheTurnsRowsAgain(): void
    {
        $chat = $this->turn();
        $this->inbox[] = [1, new ToolStarted('call_1', 'Bash', ['command' => 'make test'])];
        $chat = $this->pump($chat, 1.0);
        $firstInbox = $this->inbox;
        $this->setUp();
        $other = $this->pump($this->turn(), 1.0);
        $firstClock = $chat->turnClock();

        $computed = HistoryMemo::computed();
        for ($i = 0; $i < 50; ++$i) {
            $firstClock->observe($chat);
            $other->turnClock()->observe($other);
        }
        self::assertSame($computed, HistoryMemo::computed());
        self::assertSame(TurnWait::Work, $firstClock->wait());
        self::assertSame(TurnWait::Model, $other->turnClock()->wait());

        $firstInbox[] = [1, new ToolFinished('call_1', 'Bash', new ToolResult('call_1', 'ok'))];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertSame(TurnWait::Model, $chat->turnClock()->wait(), 'a changed row is seen');
    }

    /** Neither a `!` command nor a foreground workflow is a model that went quiet. */
    public function testACommandThatHoldsTheTurnIsNotASilentModel(): void
    {
        $chat = (new Chat(backend: new EchoBackend(), liveToolEvents: $this->inbox))->withSize(160, 60)->withDraft('!sleep 90', 9);
        [$bang] = $chat->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($bang->inFlight, 'fixture: the command holds the turn');

        $workflow = new Chat(history: [Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: 1, liveToolEvents: $this->inbox, workflowTurnInFlight: true);
        foreach (['bang' => $bang, 'workflow' => $workflow->withSize(160, 60)] as $what => $chat) {
            $chat = $this->pump($this->pump($chat, 0.0), 75.0);
            self::assertStringNotContainsString('no tokens', self::frame($chat), $what);
            self::assertSame(TurnWait::Work, $chat->turnClock()->wait(), $what);
        }
    }

    public function testASubAgentAtWorkIsNotASilentModel(): void
    {
        $chat = $this->delegate($this->turn(), 'a');
        self::assertSame(TurnWait::Work, $chat->turnClock()->wait());
        self::assertStringNotContainsString('no tokens', self::frame($this->pump($chat, 400.0)));
    }

    /** Two sub-agents, one asks: the other works on, so the turn does too. */
    public function testAPromptThatLeavesASubAgentWorkingDoesNotStopTheTurn(): void
    {
        $chat = $this->pump($this->delegate($this->delegate($this->turn(), 'a'), 'b'), 5.0);
        $chat = $this->openPrompt($chat, 'nested_1', 'Bash', ['command' => 'ls'], new AskOrigin('run_a', 'explore', 'task_a'));
        $chat = $this->pump($chat, 13.0);

        self::assertStringContainsString(Lang::t('tui.chat.assistant_thinking') . ' · 0:18', self::frame($chat));
        self::assertStringContainsString(Lang::t('tui.status.waiting_for_answer') . ' · ' . Lang::t('tui.status.esc_rejects'), self::bar($chat));

        // The other one ends: now everything waits for the answer.
        $this->inbox[] = [1, $this->beat('finished', 'b', 2)];
        $this->inbox[] = [1, new ToolFinished('task_b', 'Task', new ToolResult('task_b', 'done'))];
        $chat = $this->pump($this->pump($chat, 0.0), 0.0);
        $chat = $this->pump($chat, 60.0);
        self::assertSame(TurnWait::User, $chat->turnClock()->wait());
        self::assertStringNotContainsString(Lang::t('tui.chat.assistant_thinking'), self::frame($chat));

        [$chat] = $chat->update(new PermissionReplyMsg(PermissionReply::Once));
        self::assertStringContainsString(Lang::t('tui.chat.assistant_thinking') . ' · 0:20', self::frame($this->pump($chat, 2.0)), 'the minute was the user\'s');
    }

    /** A lone sub-agent's question names no origin; it is still the only one at work. */
    public function testALoneSubAgentThatAsksStopsTheTurn(): void
    {
        $chat = $this->openPrompt($this->delegate($this->turn(), 'a'), 'nested_1', 'Bash', ['command' => 'ls']);
        self::assertSame(TurnWait::User, $chat->turnClock()->wait());
    }

    /** A run waiting for the run it delegated to is not at work itself. */
    public function testANestedSubAgentThatAsksStopsTheTurn(): void
    {
        $chat = $this->delegate($this->turn(), 'a');
        $this->inbox[] = [1, new SubAgentActivity('started', 'run_deep', 'explore', '', 1, '', parentCallId: 'inner', parentAgentId: 'run_a')];
        $chat = $this->pump($chat, 0.0);
        $chat = $this->openPrompt($chat, 'nested_2', 'Bash', ['command' => 'ls'], new AskOrigin('run_deep', 'explore', 'inner'));
        self::assertSame(TurnWait::User, $chat->turnClock()->wait());
    }

    public function testATokenEndsTheSilenceAndNotTheTurn(): void
    {
        $chat = $this->pump($this->turn(), 50.0);
        $this->inbox[] = [1, new TokenDelta('Here')];
        $chat = $this->pump($chat, 0.0);

        self::assertSame(1000.0, $chat->turnClock()->startedAt());
        self::assertSame(1050.0, $chat->turnClock()->silentSince());
    }

    /** A queued prompt is sent in the update that ends the turn before it: its clock is its own. */
    public function testTheNextPromptRestartsTheClockAndAToolStepDoesNot(): void
    {
        $clock = TurnClock::of(new \stdClass());
        $prompt = Message::user('one');
        $chat = fn (Message ...$history): Chat => new Chat(history: $history, backend: new EchoBackend(), inFlight: true, liveToolEvents: $this->inbox);

        $clock->observe($chat($prompt), 1);
        $this->now = 1030.0;
        $clock->observe($chat($prompt, Message::assistant('step')), 2);
        self::assertSame(1000.0, $clock->startedAt(), 'the same prompt, one step on');

        $clock->observe($chat($prompt, Message::assistant('done'), Message::user('two')), 3);
        self::assertSame(1030.0, $clock->startedAt());
    }

    public function testTwoChatsHaveAClockEach(): void
    {
        $first = $this->turn();
        $second = new Chat(backend: new EchoBackend());

        self::assertSame($first->turnClock(), $first->withSize(90, 20)->turnClock(), 'every clone shares it');
        self::assertNotSame($first->turnClock(), $second->turnClock());
    }

    /** The bar names what Escape does in the prompt that is up, at each of its stages. */
    public function testTheStatusRowSaysWhatEscapeDoesInThePrompt(): void
    {
        $permission = $this->ask($this->turn());
        self::assertStringContainsString(Lang::t('tui.status.esc_rejects'), self::bar($permission));
        self::assertStringNotContainsString(Lang::t('tui.status.esc_esc_cancel'), self::bar($permission));

        [$note] = $permission->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertStringContainsString(Lang::t('tui.status.esc_back'), self::bar($note));
        [$back] = $note->update(new KeyMsg(KeyType::Escape));
        self::assertNotNull($back->pendingPermission(), 'and it does');

        [$rejected] = $back->update(new KeyMsg(KeyType::Escape));
        self::assertNull($rejected->pendingPermission(), 'as here');

        $this->setUp();
        $question = $this->ask($this->turn(), AskUserTool::NAME, ['question' => 'Which one?', 'choices' => ['a', 'b']]);
        self::assertNotNull($question->pendingPermission()?->pendingAsk?->question(), 'fixture: a question of the model\'s');
        self::assertStringContainsString(Lang::t('tui.status.waiting_for_answer') . ' · ' . Lang::t('tui.status.esc_declines'), self::bar($question));
    }

    /**
     * The hint holds wherever the focus is: a docked pane has no key of its
     * own while a prompt is open.
     */
    public function testEscapeReachesThePromptFromAFocusedSidePane(): void
    {
        foreach ([Pane::Tasks, Pane::Context] as $pane) {
            $this->setUp();
            [$app] = App::new($this->createMock(ProviderInterface::class), 'test-model')->withChat($this->ask($this->turn()))->update(new WindowSizeMsg(160, 60));
            [$app] = $app->update(new DockPaneMsg('left', $pane->value));
            $app = $app->withPane($pane);
            $press = static function (KeyMsg $key) use (&$app): void {
                [$app] = $app->update($key);
            };

            $press(new KeyMsg(KeyType::Char, 'r'));
            self::assertSame(PermissionPromptStage::WritingNote, $app->chat?->permissionStage(), 'fixture: the note is open');
            $press(new KeyMsg(KeyType::Char, 'a'));
            $press(new KeyMsg(KeyType::Char, ' '));
            $press(new KeyMsg(KeyType::Char, 'b'));
            self::assertStringContainsString('a b', Ansi::strip($app->view()->body), 'a space is part of the note');
            $press(new KeyMsg(KeyType::Escape));
            self::assertSame(PermissionPromptStage::Armed, $app->chat->permissionStage(), 'back to the question');
            self::assertSame($pane, $app->pane, 'and the focus stays');

            $press(new KeyMsg(KeyType::Char, 'e'));
            self::assertSame(PermissionPromptStage::EditingScope, $app->chat->permissionStage(), 'fixture: the scope is open');
            $press(new KeyMsg(KeyType::Escape));
            self::assertSame(PermissionPromptStage::Armed, $app->chat->permissionStage());

            $press(new KeyMsg(KeyType::Char, 'z'));
            self::assertSame(PermissionPromptStage::Disarmed, $app->chat->permissionStage(), 'fixture: a stray key disarmed it');
            $press(new KeyMsg(KeyType::Enter));
            self::assertSame(PermissionPromptStage::Armed, $app->chat->permissionStage(), 'Enter arms it again and opens no palette');
            self::assertNull($app->chat->palette());
            $press(new KeyMsg(KeyType::Escape));
            self::assertNull($app->chat->pendingPermission(), 'rejected');

            $press(new KeyMsg(KeyType::Escape));
            self::assertSame(Pane::Chat, $app->pane, 'with no prompt, Escape goes back to the chat as before');
        }
    }

    /**
     * The full-pane agents view covers the chat, and the prompt is in the
     * chat: while one is open the chat is in front, and then the view is back.
     */
    public function testAPromptIsShownAndAnsweredOverTheAgentsView(): void
    {
        $question = ['question' => 'Which one?', 'choices' => ['a', 'b']];
        foreach ([[120, 40], [80, 24]] as [$cols, $rows]) {
            foreach (['Bash' => [['command' => 'make install'], 'make install'], AskUserTool::NAME => [$question, 'Which one?']] as $tool => [$arguments, $shown]) {
                $this->setUp();
                [$app] = App::new($this->createMock(ProviderInterface::class), 'test-model')->withChat($this->turn())->update(new WindowSizeMsg($cols, $rows));
                $app = $app->withPane(Pane::Agents);
                $where = "{$tool} at {$cols}x{$rows}";
                $view = Ansi::strip($app->view()->body);
                self::assertStringNotContainsString(Lang::t('tui.chat.assistant_thinking'), $view, 'fixture: the agents view covers the chat');

                $app = $app->withChat($this->ask($app->chat, $tool, $arguments));
                $frame = Ansi::strip($app->view()->body);
                self::assertStringContainsString($shown, $frame, $where);
                self::assertStringContainsString(Lang::t('tui.status.waiting_for_answer'), $frame, $where);

                [$app] = $app->update(new KeyMsg(KeyType::Escape));
                self::assertNull($app->chat?->pendingPermission(), "{$where}: the first Escape answers");
                self::assertSame(Pane::Agents, $app->pane, 'the focus never moved');
                self::assertStringNotContainsString(Lang::t('tui.chat.assistant_thinking'), Ansi::strip($app->view()->body), 'the agents view is back');
            }
        }
    }

    private function turn(): Chat
    {
        $chat = (new Chat(history: [Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: 1, liveToolEvents: $this->inbox))->withSize(160, 60);

        return $this->pump($chat, 0.0);
    }

    private function pump(Chat $chat, float $after): Chat
    {
        $this->now += $after;
        [$chat] = $chat->update(new ToolEventPumpMsg());

        return $chat;
    }

    /** @param array<string, mixed> $arguments */
    private function ask(Chat $chat, string $tool = 'Bash', array $arguments = ['command' => 'ls']): Chat
    {
        $this->inbox[] = [1, new ToolStarted('call_1', $tool, $arguments)];

        return $this->openPrompt($chat, 'call_1', $tool, $arguments);
    }

    /** $chat with the prompt open for call $callId, which $origin's run made when one is given. */
    private function openPrompt(Chat $chat, string $callId, string $tool, array $arguments, ?AskOrigin $origin = null): Chat
    {
        $this->inbox[] = [1, new PermissionAsked(new PendingAsk(
            PendingAsk::askId($callId, $tool, $arguments),
            $callId,
            $tool,
            $arguments,
            'needs approval',
            $tool === AskUserTool::NAME ? PendingAsk::TOOL_SOURCE_PREFIX . $tool : 'gate',
            'default',
            [PermissionReply::Once->value, PermissionReply::Always->value, PermissionReply::Reject->value],
            ['tool' => $tool],
            static function (): void {
            },
            $origin,
        ))];
        for ($i = 0; $i < 3; ++$i) {
            $chat = $this->pump($chat, 0.0);
        }
        self::assertNotNull($chat->pendingPermission(), 'fixture: the prompt is open');

        return $chat;
    }

    /** $chat with a Task call `task_$id` and its run `run_$id` going. */
    private function delegate(Chat $chat, string $id): Chat
    {
        $this->inbox[] = [1, new ToolStarted('task_' . $id, 'Task', ['agent' => 'explore', 'description' => 'look'])];
        $this->inbox[] = [1, $this->beat('started', $id, 1)];

        return $this->pump($this->pump($chat, 0.0), 0.0);
    }

    private function beat(string $op, string $id, int $seq): SubAgentActivity
    {
        return new SubAgentActivity($op, 'run_' . $id, 'explore', '', $seq, '', parentCallId: 'task_' . $id);
    }

    private static function frame(Chat $chat): string
    {
        return Ansi::strip(Renderer::render($chat));
    }

    private static function bar(Chat $chat): string
    {
        $rows = explode("\n", self::frame($chat));

        return (string) end($rows);
    }
}

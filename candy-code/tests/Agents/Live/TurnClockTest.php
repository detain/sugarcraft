<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\TurnClock;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\PermissionReplyMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\TokenDelta;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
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

        self::assertStringContainsString('1:04 · no tokens for 1:04', self::frame($this->pump($chat, 40.0)), 'silence on either side of the wait adds up');
    }

    public function testATokenEndsTheSilenceAndNotTheTurn(): void
    {
        $chat = $this->pump($this->turn(), 50.0);
        $this->inbox[] = [1, new TokenDelta('Here')];
        $chat = $this->pump($chat, 0.0);

        self::assertSame(1000.0, $chat->turnClock()->startedAt());
        self::assertSame(1050.0, $chat->turnClock()->lastTokenAt());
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
        $this->inbox[] = [1, new PermissionAsked(new PendingAsk(
            PendingAsk::askId('call_1', $tool, $arguments),
            'call_1',
            $tool,
            $arguments,
            'needs approval',
            $tool === AskUserTool::NAME ? PendingAsk::TOOL_SOURCE_PREFIX . $tool : 'gate',
            'default',
            [PermissionReply::Once->value, PermissionReply::Reject->value],
            ['tool' => $tool],
            static function (): void {
            },
        ))];
        for ($i = 0; $i < 3; ++$i) {
            $chat = $this->pump($chat, 0.0);
        }
        self::assertNotNull($chat->pendingPermission(), 'fixture: the prompt is open');

        return $chat;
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

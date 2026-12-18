<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Permissions\PermissionScrollKeys;
use SugarCraft\Code\Tools\ToolCall as EngineToolCall;
use SugarCraft\Code\Tui\PermissionModal\PermissionModalView;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;

/**
 * The permission modal's scroll keys: `↑`/`↓` scroll its body and never
 * disarm the prompt, and `PgUp`/`PgDn` and the wheel scroll it only while the
 * body overflows — otherwise they stay the transcript's.
 */
final class PermissionScrollKeysTest extends TestCase
{
    private const WHEEL = 3;

    public function testTheArrowsMoveOneRowAndClampAtBothEnds(): void
    {
        $view = new PermissionModalView([], 5, 4);

        self::assertSame(1, self::next(new KeyMsg(KeyType::Down), 0, $view));
        self::assertSame(0, self::next(new KeyMsg(KeyType::Up), 0, $view), 'never above the top');
        self::assertSame(5, self::next(new KeyMsg(KeyType::Down), 5, $view), 'never past the end');
        self::assertSame(0, self::next(new KeyMsg(KeyType::Up), 0, new PermissionModalView([])), 'a body that fits still takes the arrows, as a no-op');
    }

    public function testPagesAndTheWheelScrollOnlyAnOverflowingBody(): void
    {
        $view = new PermissionModalView([], 20, 4);

        self::assertSame(4, self::next(new KeyMsg(KeyType::PageDown), 0, $view));
        self::assertSame(2, self::next(new KeyMsg(KeyType::PageUp), 6, $view));
        self::assertSame(3, self::next(new MouseWheelMsg(1, 1, MouseButton::WheelDown, MouseAction::Press), 0, $view));

        $fits = new PermissionModalView([]);
        self::assertNull(self::next(new KeyMsg(KeyType::PageUp), 0, $fits), 'PgUp stays the transcript\'s');
        self::assertNull(self::next(new MouseWheelMsg(1, 1, MouseButton::WheelUp, MouseAction::Press), 0, $fits), 'and so does the wheel');
    }

    public function testTheDraftBoxKeepsTheArrowsAndChordsAreNotScrollKeys(): void
    {
        $view = new PermissionModalView([], 5, 4);

        self::assertNull(PermissionScrollKeys::next(new KeyMsg(KeyType::Up), PermissionPromptStage::WritingNote, 0, $view, self::WHEEL));
        self::assertNull(PermissionScrollKeys::next(new KeyMsg(KeyType::Down), PermissionPromptStage::EditingScope, 0, $view, self::WHEEL));
        self::assertSame(4, PermissionScrollKeys::next(new KeyMsg(KeyType::PageDown), PermissionPromptStage::WritingNote, 0, $view, self::WHEEL), 'pages still scroll while a note is typed');
        self::assertNull(self::next(new KeyMsg(KeyType::Down, ctrl: true), 0, $view));
        self::assertNull(self::next(new KeyMsg(KeyType::Char, 'y'), 0, $view));
    }

    public function testAtALivePromptTheArrowsScrollAndNeverDisarm(): void
    {
        [$full] = $this->asking(implode("\n", array_fill(0, 40, 'why not')))->update(new KeyMsg(KeyType::Char, 'v'));

        [$down] = $full->update(new KeyMsg(KeyType::Down));
        [$paged] = $down->update(new KeyMsg(KeyType::PageDown));
        [$back] = $paged->update(new KeyMsg(KeyType::Up));

        self::assertSame(1, $down->permissionScroll());
        self::assertGreaterThan(1, $paged->permissionScroll());
        self::assertSame($paged->permissionScroll() - 1, $back->permissionScroll());
        foreach ([$down, $paged, $back] as $chat) {
            self::assertSame(PermissionPromptStage::Armed, $chat->permissionStage(), 'scrolling never disarms');
            self::assertNotNull($chat->pendingPermission(), 'and answers nothing');
        }

        [$collapsed] = $back->update(new KeyMsg(KeyType::Char, 'v'));
        self::assertSame(0, $collapsed->permissionScroll(), '`v` starts the new view at its top');
    }

    /**
     * The scroll belongs to the question on screen, not to the chat: when the
     * first prompt is answered and a queued second one takes its place, the
     * new question must start at its first line. A stale offset left over from
     * the scrolled question would silently hide the second question's lead.
     */
    public function testAFreshQuestionStartsAtTheTopAgain(): void
    {
        $inbox = new \ArrayObject();
        $chat = (new Chat(
            history: [Message::user('go')],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
            liveToolEvents: $inbox,
        ))->withSize(80, 12);

        $inbox[] = [1, new PermissionAsked(self::bashAsk('call_s1', implode("\n", array_fill(0, 40, 'why not'))))];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertNotNull($chat->pendingPermission(), 'fixture: the first question is up');

        [$chat] = $chat->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $chat->permissionScroll(), 'the first question gets scrolled');

        $inbox[] = [1, new PermissionAsked(self::bashAsk('call_s2', 'And now?'))];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertNotNull($chat->pendingPermission(), 'questions wait their turn');

        [$answered] = $chat->update(new KeyMsg(KeyType::Char, 'y'));
        [$drained] = $answered->update(new ToolEventPumpMsg());

        self::assertNotNull($drained->pendingPermission(), 'the second question takes the stage once the first is answered');
        self::assertSame(0, $drained->permissionScroll(), 'a fresh question opens at its first line');
    }

    public function testAPromptThatFitsLeavesPageUpToTheTranscript(): void
    {
        $chat = $this->asking('Run it?', 200);
        $chat->view();

        [$paged] = $chat->update(new KeyMsg(KeyType::PageUp));
        [$arrow] = $chat->update(new KeyMsg(KeyType::Up));

        self::assertGreaterThan(0, $paged->scrollOffset(), 'reading the transcript while deciding is legitimate');
        self::assertSame(0, $paged->permissionScroll());
        self::assertSame(PermissionPromptStage::Armed, $arrow->permissionStage(), 'an arrow no longer disarms the prompt');
    }

    // ---- harness ----------------------------------------------------------

    private static function next(KeyMsg|MouseWheelMsg $msg, int $scroll, PermissionModalView $view): ?int
    {
        return PermissionScrollKeys::next($msg, PermissionPromptStage::Armed, $scroll, $view, self::WHEEL);
    }

    private function asking(string $prompt, int $transcriptRows = 0): Chat
    {
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(
                new EngineToolCall('call_s', 'Bash', ['command' => 'make clean']),
                HookResult::ask($prompt)->withAskedBy([PermissionGateHook::NAME]),
                'default',
            ),
            static function (): void {
            },
        );
        self::assertNotNull($ask);
        $history = [Message::user('go')];
        for ($i = 0; $i < $transcriptRows; $i++) {
            $history[] = Message::assistant("transcript row {$i}");
        }
        $inbox = new \ArrayObject();
        $chat = (new Chat(
            history: $history,
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
            liveToolEvents: $inbox,
        ))->withSize(80, 24);
        $inbox[] = [1, new PermissionAsked($ask)];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertNotNull($chat->pendingPermission(), 'fixture: the modal must be up');

        return $chat;
    }

    /**
     * The same armed Bash request the `asking` fixture builds, addressable by
     * tool-call id so a test can queue two of them.
     */
    private static function bashAsk(string $id, string $prompt): PendingAsk
    {
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(
                new EngineToolCall($id, 'Bash', ['command' => 'make clean']),
                HookResult::ask($prompt)->withAskedBy([PermissionGateHook::NAME]),
                'default',
            ),
            static function (): void {
            },
        );
        self::assertNotNull($ask);

        return $ask;
    }
}

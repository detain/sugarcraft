<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Attachments\MentionIndex;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Session\DraftJournal;
use SugarCraft\Code\Session\PromptHistory;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * G-14: Ctrl+C interrupts / clears, Ctrl+C Ctrl+C quits, and a dirty draft is
 * journaled so a ^C never silently eats it.
 */
final class CtrlCDraftSurvivesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ctrlc-draft-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function ctrlC(): KeyMsg
    {
        return new KeyMsg(KeyType::Char, 'c', ctrl: true);
    }

    private function chat(string $draft): Chat
    {
        return new Chat(inputBuf: $draft, promptHistory: new PromptHistory($this->dir . '/history.jsonl'));
    }

    public function testFirstCtrlCClearsAndJournalsTheDraftWithoutQuitting(): void
    {
        [$next, $cmd] = $this->chat('half written thought')->update($this->ctrlC());

        $this->assertNull($cmd, 'first press does not quit');
        $this->assertSame('', $next->inputBuf);
        $this->assertSame(['half written thought'], (new PromptHistory($this->dir . '/history.jsonl'))->entries());
        $this->assertSame(20, (new DraftJournal($this->dir . '/unsent_draft.json'))->take());
    }

    public function testSecondCtrlCWithinTheWindowQuits(): void
    {
        [$next] = $this->chat('draft')->update($this->ctrlC());
        [, $cmd] = $next->update($this->ctrlC());

        $this->assertNotNull($cmd, 'the double press quits');
    }

    public function testAnExpiredArmDoesNotQuit(): void
    {
        $chat = new Chat(lastCtrlCAt: microtime(true) - Chat::CTRL_C_QUIT_WINDOW_SECONDS - 5);

        [, $cmd] = $chat->update($this->ctrlC());

        $this->assertNull($cmd, 'a stale first press is just a new first press');
    }

    public function testEmptyIdleBoxArmsWithANotice(): void
    {
        [$next, $cmd] = (new Chat())->update($this->ctrlC());

        $this->assertNull($cmd);
        $this->assertNotSame([], $next->history);
    }

    /** @return iterable<string, array{string, list<KeyMsg>}> */
    public static function overTheTurn(): iterable
    {
        yield 'a plain draft' => ['hello', []];
        yield 'the "/" popup' => ['/mod', []];
        yield 'the whole command list' => ['/', []];
        yield 'the "@" popup' => ['@cha', []];
        yield 'the palette' => ['', [new KeyMsg(KeyType::Char, 'p', ctrl: true)]];
        yield 'the key reference' => ['', [new KeyMsg(KeyType::Char, '?')]];
    }

    /**
     * An open popup has its own use for Escape, so the stop must not depend on
     * one: the stamp is set, and the next press quits.
     *
     * @param list<KeyMsg> $open
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('overTheTurn')]
    public function testOnePressStopsTheRunningTurnWhateverIsOpenOverIt(string $draft, array $open): void
    {
        mkdir($this->dir . '/root');
        touch($this->dir . '/root/Chat.php');
        MentionIndex::forget();
        $turn = CancellationSource::new();
        $chat = new Chat(inputBuf: $draft, backend: new EchoBackend(), projectRoot: $this->dir . '/root', inFlight: true, inFlightCancellation: $turn);
        foreach ($open as $key) {
            [$chat] = $chat->update($key);
        }
        try {
            $this->assertSame($draft === '@cha', $chat->mentionPopupOpen(), 'fixture');
            $this->assertSame(str_starts_with($draft, '/'), $chat->slashMenuOwnsTab(), 'fixture');
            $this->assertSame($open !== [], $chat->palette() !== null || $chat->keyHelp() !== null, 'fixture');

            [$stopped, $cmd] = $chat->update($this->ctrlC());

            $this->assertNull($cmd, 'it does not quit');
            $this->assertTrue($turn->token()->isCancelled());
            $this->assertFalse($stopped->inFlight);
            $this->assertSame($draft, $stopped->inputBuf);
            $this->assertNotNull($stopped->update($this->ctrlC())[1], 'the second press quits');
        } finally {
            MentionIndex::forget();
            unlink($this->dir . '/root/Chat.php');
            rmdir($this->dir . '/root');
        }
    }

    public function testOnePressAtAnOpenQuestionRefusesItAndStopsTheTurn(): void
    {
        $turn = CancellationSource::new();
        $inbox = new \ArrayObject();
        $ask = new PendingAsk(PendingAsk::askId('c9', 'Bash', ['command' => 'ls']), 'c9', 'Bash', ['command' => 'ls'], 'r', 'gate', 'default', ['once', 'reject'], [], static function (): void {
        });
        $inbox[] = [3, new PermissionAsked($ask)];
        [$asking] = (new Chat(backend: new EchoBackend(), inFlight: true, generation: 3, liveToolEvents: $inbox, inFlightCancellation: $turn))
            ->update(new ToolEventPumpMsg());
        $this->assertNotNull($asking->pendingPermission(), 'fixture');

        [$stopped] = $asking->update($this->ctrlC());

        $this->assertSame(PermissionReply::Reject, $ask->resolution()?->reply);
        $this->assertNull($stopped->pendingPermission());
        $this->assertTrue($turn->token()->isCancelled());
        $this->assertFalse($stopped->inFlight);
    }

    /** The scope editor borrows the box, so a stop from inside it has to hand the draft back. */
    public function testAPressInTheScopeEditorStopsTheTurnAndPutsTheDraftBack(): void
    {
        $turn = CancellationSource::new();
        [$editing, $ask] = $this->editingAScope('my long draft', $turn);

        [$stopped, $cmd] = $editing->update($this->ctrlC());

        $this->assertNull($cmd, 'it does not quit');
        $this->assertTrue($turn->token()->isCancelled());
        $this->assertSame(PermissionReply::Reject, $ask->resolution()?->reply);
        $this->assertSame('my long draft', $stopped->inputBuf);
        $this->assertNotNull($stopped->update($this->ctrlC())[1], 'the second press quits');
        $this->assertSame(['my long draft'], (new PromptHistory($this->dir . '/history.jsonl'))->entries());
    }

    public function testQuittingFromTheScopeEditorJournalsTheDraftAndNotTheScope(): void
    {
        [$editing] = $this->editingAScope('my long draft', CancellationSource::new());

        $this->assertNotNull($editing->update(new KeyMsg(KeyType::Char, "\x03"))[1]);

        $this->assertSame(['my long draft'], (new PromptHistory($this->dir . '/history.jsonl'))->entries());
    }

    /** The `#` note is not filed until its row is confirmed, so until then it is a draft. */
    public function testANoteWaitingForItsConfirmRowSurvivesTheQuit(): void
    {
        [$asking] = $this->chat('# always run the linter')->update(new KeyMsg(KeyType::Enter));
        $this->assertSame('', $asking->inputBuf, 'fixture');
        file_put_contents($this->dir . '/history.jsonl', '');

        [$cleared, $cmd] = $asking->update($this->ctrlC());

        $this->assertNull($cmd);
        $this->assertSame('', $cleared->inputBuf);
        $this->assertSame(['# always run the linter'], (new PromptHistory($this->dir . '/history.jsonl'))->entries());
        $this->assertSame('', $cleared->update(new KeyMsg(KeyType::Escape))[0]->inputBuf, 'the confirm row is gone with it');
    }

    /** @return array{0: Chat, 1: PendingAsk} */
    private function editingAScope(string $draft, CancellationSource $turn): array
    {
        $arguments = ['command' => 'git status -s'];
        $ask = new PendingAsk(PendingAsk::askId('c9', 'Bash', $arguments), 'c9', 'Bash', $arguments, 'Allow Bash to run?', 'gate', 'default', ['once', 'always', 'reject'], ['tool' => 'Bash', 'pattern' => 'Bash(git status *)'], static function (): void {
        });
        $inbox = new \ArrayObject([[3, new PermissionAsked($ask)]]);
        [$asking] = (new Chat(inputBuf: $draft, backend: new EchoBackend(), promptHistory: new PromptHistory($this->dir . '/history.jsonl'), inFlight: true, generation: 3, liveToolEvents: $inbox, inFlightCancellation: $turn))
            ->update(new ToolEventPumpMsg());
        [$editing] = $asking->update(new KeyMsg(KeyType::Char, 'e'));
        $this->assertSame(PermissionPromptStage::EditingScope, $editing->permissionStage(), 'fixture');
        $this->assertNotSame($draft, $editing->inputBuf, 'fixture');

        return [$editing, $ask];
    }

    public function testRawSyntheticCtrlCStillQuitsAtOnceAndJournalsTheDraft(): void
    {
        [, $cmd] = $this->chat('unsent')->update(new KeyMsg(KeyType::Char, "\x03"));

        $this->assertNotNull($cmd);
        $this->assertSame(6, (new DraftJournal($this->dir . '/unsent_draft.json'))->take());
        $this->assertSame(['unsent'], (new PromptHistory($this->dir . '/history.jsonl'))->entries());
    }

    public function testJournalTakeConsumesTheMarker(): void
    {
        $j = new DraftJournal($this->dir . '/unsent_draft.json');
        $this->assertNull($j->take());
        $j->mark(12);
        $this->assertSame(12, $j->take());
        $this->assertNull($j->take(), 'shown once');
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\AgentMessageSentMsg;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Attachments\MentionIndex;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolCall;

/**
 * Roadmap P-D2: with an Agent View open, the input box is that agent's
 * composer — `Enter` puts the draft in the run's mailbox (signed as the
 * user's), idle or mid-turn, and never reaches the main model.
 */
final class AgentComposerTest extends TestCase
{
    private const COLS = 100;
    private const ROWS = 26;

    private string $session;

    /** @var list<string> */
    private array $logs = [];

    protected function setUp(): void
    {
        Renderer::setAgentView(null);
        $this->session = 'composer-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        Renderer::setAgentView(null);
        foreach ($this->logs as $log) {
            @unlink($log);
            @rmdir(\dirname($log));
        }
    }

    public function testEnterSendsTheDraftToTheRunsMailboxNotTheMainModel(): void
    {
        // P-AGENT.b: the view owns its composer, so the draft is typed inside it.
        $app = $this->typed($this->app()->openAgentView('run-2'), 'also check the remember-me cookie');

        [$sent, $cmd] = $app->update(new KeyMsg(KeyType::Enter));

        $this->assertSame('', $sent->chat?->inputBuf, 'the draft was taken');
        $this->assertTrue($sent->chat?->inFlight, 'the main turn runs on');
        $this->assertSame($app->chat?->history, $sent->chat?->history, 'and the main transcript is untouched: nothing was steered in');

        $inbox = AgentInbox::forSession($this->session);
        $this->assertNotNull($inbox);
        $mail = $inbox->drain('run-2');
        $this->assertCount(1, $mail);
        $this->assertSame('also check the remember-me cookie', $mail[0]->text);
        $this->assertTrue($mail[0]->isFromUser(), 'it carries the user\'s authority — the signature verified');
        $this->assertSame([], $inbox->drain('run-1'), 'and only that run got it');

        $this->assertInstanceOf(\Closure::class, $cmd);
        $answer = $cmd();
        $this->assertInstanceOf(AgentMessageSentMsg::class, $answer);
        $this->assertSame(AgentMessageSentMsg::QUEUED, $answer->status);
        $this->assertSame($mail[0]->msgId, $answer->msgId);
    }

    public function testTheMailboxReceivesTheExpandedPasteNeverTheChipMarker(): void
    {
        // ISS-051 (review fix): the mailbox is an egress like submit — the run
        // must read the paste, not the marker.
        $payload = implode("\n", array_map(
            static fn (int $line): string => "hunk body line {$line}",
            range(1, 12),
        ));
        $app = $this->app();
        $chat = $app->chat;
        $this->assertNotNull($chat);
        [$chipped] = $chat->update(new PasteMsg($payload));
        $this->assertStringContainsString('[Pasted text', $chipped->inputBuf, 'fixture: the big paste collapsed to a chip');

        [$sent] = $app->openAgentView('run-2')->withChat($chipped)->update(new KeyMsg(KeyType::Enter));

        $inbox = AgentInbox::forSession($this->session);
        $this->assertNotNull($inbox);
        $mail = $inbox->drain('run-2');
        $this->assertCount(1, $mail);
        $this->assertSame($payload, $mail[0]->text, 'the run reads the paste, never the marker');
        $this->assertStringNotContainsString('[Pasted text', $mail[0]->text);
        $this->assertSame('', $sent->chat?->inputBuf, 'and the composer took the draft');
    }

    public function testTheViewShowsTheMessageQueuedUntilTheRunLogsItDelivered(): void
    {
        $app = $this->typed($this->app()->openAgentView('run-2'), 'also check the cookie');
        [$sent, $cmd] = $app->update(new KeyMsg(KeyType::Enter));
        $answer = $cmd();
        $this->assertInstanceOf(AgentMessageSentMsg::class, $answer);
        [$recorded] = $sent->update($answer);

        $frame = self::plain($recorded);
        $this->assertStringContainsString('you → explore · also check the cookie', $frame);
        $this->assertStringContainsString('⧗ queued', $frame);

        // The run reads it at its next step boundary and logs it.
        SubAgentTranscriptLog::at($this->logs[1])->append(SubAgentTranscriptLog::T_INBOX, [
            'msgId' => $answer->msgId,
            'from' => AgentMessage::FROM_USER,
            'mode' => 'steer',
            'text' => 'also check the cookie',
            'step' => 3,
        ]);
        [$ticked] = $recorded->update(new \SugarCraft\Code\App\OpenAgentViewMsg('run-2'));
        $frame = self::plain($ticked);
        $this->assertStringNotContainsString('⧗ queued', $frame, 'the queued row gives way to the run\'s own');
        $this->assertStringContainsString('also check the cookie', $frame, 'which shows where it was read');
    }

    public function testAnEmptyBoxNamesTheAgentItSendsTo(): void
    {
        $open = $this->app()->openAgentView('run-2');
        $this->assertStringContainsString('message explore…', self::plain($open));

        $this->assertStringNotContainsString('message explore…', self::plain($this->app()), 'the main view\'s box is the main chat\'s');
    }

    /** The row of a `Workflow` tool call is no agent: the box says so before a word is typed. */
    public function testTheBoxOfAWorkflowRowSaysThatNobodyReadsItAndKeepsWhatIsTyped(): void
    {
        $app = $this->app();
        $app->chat?->agentLive()->apply(new SubAgentActivity(
            SubAgentActivity::OP_STARTED, 'workflow-4711-call_2', 'workflow', 'release', 1, '',
            parentCallId: 'call_2',
        ));
        $view = $app->openAgentView('workflow-4711-call_2');

        $this->assertStringContainsString('no message to workflow: a message goes to one step', self::plain($view));

        [$sent, $cmd] = $this->typed($view, 'hurry up')->update(new KeyMsg(KeyType::Enter));
        $this->assertSame('hurry up', $sent->chat?->inputBuf);
        $this->assertInstanceOf(\Closure::class, $cmd);
        $answer = $cmd();
        $this->assertInstanceOf(AgentMessageSentMsg::class, $answer);
        $this->assertSame(AgentMessageSentMsg::FAILED, $answer->status);
        $this->assertSame([], AgentInbox::forSession($this->session)?->drain('workflow-4711-call_2'));

        // A broadcast from an agent's view passes the workflow by.
        $all = $app->openAgentView('run-1')->consumeShellCmd(new \SugarCraft\Code\Tui\Commands\GroupInputCmd())[0];
        $this->assertTrue($all->agentBroadcast);
        $this->assertSame(['run-1', 'run-2'], $all->agentComposerTargets());
    }

    public function testTheBoxOfAFinishedRunSaysWhetherAMessageGoesOnWithIt(): void
    {
        $app = $this->app()->openAgentView('run-2');
        $end = static fn (string $id, ?string $resumeId): SubAgentActivity => new SubAgentActivity(
            SubAgentActivity::OP_FINISHED, $id, 'explore', 'a task', 2, '', parentCallId: 'call_1', resumeId: $resumeId,
        );
        $app->chat?->agentLive()->apply($end('run-1', null));
        $app->chat?->agentLive()->apply($end('run-2', 'resume-2'));

        $this->assertStringContainsString('message explore… (it has finished; this continues it)', self::plain($app));
        $this->assertStringContainsString('no message to explore: it has finished', self::plain($app->openAgentView('run-1')));
    }

    public function testEveryPaintedLineFitsTheTerminal(): void
    {
        $app = $this->app()->openAgentView('run-2');
        [$narrow] = $app->update(new WindowSizeMsg(24, self::ROWS));
        $view = $narrow->view();
        foreach (explode("\n", Ansi::strip(\is_string($view) ? $view : $view->body)) as $line) {
            $this->assertLessThanOrEqual(24, Width::of(self::stripZones($line)));
        }
    }

    public function testACommandStillRunsAsACommand(): void
    {
        $app = $this->typed($this->app()->openAgentView('run-2'), '/keys');

        $this->assertNull($app->dispatchKey(new KeyMsg(KeyType::Enter)), 'the composer leaves a /command to the chat');
    }

    public function testAnEmptyDraftSendsNothing(): void
    {
        $app = $this->app()->openAgentView('run-2');

        $this->assertNull($app->dispatchKey(new KeyMsg(KeyType::Enter)));
    }

    public function testARunThisSessionDoesNotKnowKeepsTheDraft(): void
    {
        $app = $this->typed($this->app()->openAgentView('no-such-run'), 'hello?');

        [$kept, $cmd] = $app->update(new KeyMsg(KeyType::Enter));

        $this->assertSame('hello?', $kept->chat?->inputBuf, 'nothing was sent, so the draft stays for another try');
        $answer = $cmd();
        $this->assertInstanceOf(AgentMessageSentMsg::class, $answer);
        $this->assertSame(AgentMessageSentMsg::FAILED, $answer->status);
        $this->assertStringContainsString('✗', \SugarCraft\Code\Tui\Runs\SentRows::badge($answer));
    }

    public function testWithoutASessionThereIsNoMailboxToWriteTo(): void
    {
        $chat = $this->app()->chat;
        $this->assertNotNull($chat);
        $sessionless = new Chat(history: $chat->history, backend: new EchoBackend(), inFlight: true, generation: 1, inputBuf: 'hi');
        $sessionless->agentLive()->apply(self::started('run-2', null));

        [, $cmd] = $sessionless->update(new AgentControlMsg(AgentControlMsg::MESSAGE, ['run-2']));
        $answer = $cmd();
        $this->assertInstanceOf(AgentMessageSentMsg::class, $answer);
        $this->assertSame(AgentMessageSentMsg::FAILED, $answer->status);
        $this->assertSame('this session keeps no agent mailboxes', $answer->detail);
    }

    /** Enter and Escape are the popup's while one is open; the view gets them back after it. */
    public function testEnterAndEscapeAnswerAnOpenMentionPopupBeforeTheView(): void
    {
        $root = sys_get_temp_dir() . '/candy_code_composer_' . bin2hex(random_bytes(5));
        mkdir($root);
        touch($root . '/notes.md');
        MentionIndex::forget();
        try {
            $app = $this->typed($this->app($root)->openAgentView('run-2'), 'look at @not');
            $this->assertTrue($app->chat?->mentionPopupOpen(), 'fixture: the popup is up');

            [$picked] = $app->update(new KeyMsg(KeyType::Enter));
            $this->assertSame('look at @notes.md ', $picked->chat?->inputBuf);
            $this->assertSame([], AgentInbox::forSession($this->session)?->drain('run-2'), 'nothing half typed was sent');
            [$sent] = $picked->update(new KeyMsg(KeyType::Enter));
            $this->assertSame('', $sent->chat?->inputBuf);
            $this->assertSame(['look at @notes.md'], array_map(static fn ($mail): string => $mail->text, AgentInbox::forSession($this->session)?->drain('run-2') ?? []));

            [$closed] = $app->update(new KeyMsg(KeyType::Escape));
            $this->assertSame('run-2', $closed->agentViewTarget, 'the view stays');
            $this->assertFalse($closed->chat?->mentionPopupOpen());
            $this->assertSame('look at @not', $closed->chat?->inputBuf);
            $this->assertNull(self::pressed($closed, KeyType::Escape)->agentViewTarget, 'the next one leaves');
        } finally {
            MentionIndex::forget();
            unlink($root . '/notes.md');
            rmdir($root);
        }
    }

    public function testEnterAndEscapeAnswerTheCommandPopupBeforeTheView(): void
    {
        $app = $this->typed($this->app()->openAgentView('run-2'), '/hel');

        $closed = self::pressed($app, KeyType::Escape);

        $this->assertSame('run-2', $closed->agentViewTarget);
        $this->assertSame([], $closed->chat?->slashMenuMatches());
        $this->assertNull(self::pressed($closed, KeyType::Escape)->agentViewTarget);
    }

    public function testEnterAndEscapeAnswerTheHistorySearchBeforeTheView(): void
    {
        // In the view the chord is the broadcast's, so the search is one that was up when a click opened the run.
        [$app] = $this->app()->update(new KeyMsg(KeyType::Char, 'g', ctrl: true));
        $app = $app->openAgentView('run-2');
        $this->assertNotNull($app->chat?->historySearch(), 'fixture: the search is up');

        $closed = self::pressed($app, KeyType::Escape);
        $this->assertSame('run-2', $closed->agentViewTarget);
        $this->assertNull($closed->chat?->historySearch());

        $picked = self::pressed($app, KeyType::Enter);
        $this->assertSame('run-2', $picked->agentViewTarget);
        $this->assertSame('audit everything', $picked->chat?->inputBuf);
        $this->assertSame([], AgentInbox::forSession($this->session)?->drain('run-2'));
    }

    private static function pressed(App $app, KeyType $key): App
    {
        [$next, $cmd] = $app->update(new KeyMsg($key));
        $msg = $cmd instanceof \Closure ? $cmd() : null;

        return $msg instanceof \SugarCraft\Core\Msg ? $next->update($msg)[0] : $next;
    }

    private function app(string $projectRoot = ''): App
    {
        $chat = (new Chat(
            history: [Message::user('audit everything'), Message::toolRunning(new ToolCall('Task', [], 'call_1'))],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
            projectRoot: $projectRoot === '' ? null : $projectRoot,
        ))->withCurrentSessionId($this->session)->withSize(self::COLS, self::ROWS);

        foreach (['run-1', 'run-2'] as $id) {
            $log = SubAgentTranscriptLog::forRun($this->session, $id);
            $log->user('look at the session layer');
            $this->logs[] = $log->path();
            $chat->agentLive()->apply(self::started($id, $log->path()));
        }

        [$app] = App::new($this->createMock(ProviderInterface::class), 'm')
            ->withChat($chat)
            ->update(new WindowSizeMsg(self::COLS, self::ROWS));

        return $app;
    }

    private function typed(App $app, string $draft): App
    {
        $chat = $app->chat;
        $this->assertNotNull($chat);
        foreach (mb_str_split($draft) as $rune) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, $rune));
        }
        $this->assertInstanceOf(Chat::class, $chat);

        return $app->withChat($chat);
    }

    private static function started(string $id, ?string $log): SubAgentActivity
    {
        return new SubAgentActivity(
            SubAgentActivity::OP_STARTED,
            $id,
            'explore',
            'a task',
            1,
            '',
            parentCallId: 'call_1',
            transcriptLog: $log,
        );
    }

    private static function plain(App $app): string
    {
        $view = $app->view();

        return self::stripZones(Ansi::strip(\is_string($view) ? $view : $view->body));
    }

    private static function stripZones(string $text): string
    {
        return (string) preg_replace('/\x{E000}[^\x{E001}]*\x{E001}|[\x{E000}-\x{F8FF}]/u', '', $text);
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Backend;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\PendingClientCall;
use SugarCraft\Code\Backend\QueueMode;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookInterface;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Hooks\ScriptHook;
use SugarCraft\Code\Host\ClientTools\ClientToolRegistry;
use SugarCraft\Code\Host\ClientTools\ClientToolSpec;
use SugarCraft\Code\Host\EventLog;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Host\TurnRunner;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Protocol\SessionFeed;
use SugarCraft\Code\Role;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\ToolResult as EngineToolResult;
use SugarCraft\Code\Usage;

/**
 * Roadmap O-2g: {@see SessionHost} drives a session without a screen through
 * the same {@see TurnController} and {@see \SugarCraft\Code\Host\TurnRunner}
 * the TUI uses — admission, queueing, dispatch, the durable story in the
 * event log, cancel, and the queue released when a turn settles.
 */
final class SessionHostTest extends TestCase
{
    use HomeSandboxTrait;

    private string $dir;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/crush-session-host-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        $this->store->createSession('s', 'p', 'm');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
            foreach (glob($sub . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($sub);
        }
        @rmdir($this->dir);
    }

    public function testAnIdlePromptStartsATurnAndItsReplyLands(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);

        $ticket = $host->submit('hello', SubmitOptions::new()->withIdempotencyKey('k1'));

        self::assertSame(TurnTicket::STARTED, $ticket->admitted);
        self::assertSame('k1', $ticket->idempotencyKey);
        self::assertNotNull($ticket->turnId);
        self::assertTrue($host->isBusy());
        self::assertSame(['hello'], self::texts($backend->sent));

        $backend->settle(Message::assistant('hi there'));

        self::assertFalse($host->isBusy());
        self::assertSame(['hello', 'hi there'], self::texts($host->history()));
        self::assertSame(['hello', 'hi there'], self::texts(TranscriptStore::new($this->store)->load('s')), 'saved');
    }

    public function testTheDurableStoryStartsWithThePromptsMessageCreated(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);
        $heard = [];
        $detach = $host->onEvent(static function (SessionEvent $event) use (&$heard): void {
            $heard[] = $event->type;
        });

        $ticket = $host->submit('ship it');
        ($backend->emit)(new ToolStarted('c1', 'Bash', ['command' => 'ls']));
        self::assertSame(1, $host->pump(), 'a live event folds on the host\'s tick');
        ($backend->emit)(new ToolFinished('c1', 'Bash', new EngineToolResult('c1', 'a.txt')));
        $backend->settle(Message::assistant('done'));
        $detach();

        $types = array_map(static fn (array $row): string => $row['type'], EventLog::new($this->store)->since('s'));
        self::assertSame(
            [TurnController::MESSAGE_CREATED, 'turn.started', 'tool.started', 'tool.finished', 'assistant.completed', 'turn.completed'],
            $types,
        );
        $created = EventLog::new($this->store)->since('s')[0]['payload'];
        self::assertSame($ticket->messageId, $created['messageId']);
        self::assertContains('turn.started', $heard);
        self::assertContains('turn.completed', $heard);
        self::assertSame('a.txt', $host->history()[1]->content, 'the placeholder was replaced by the finished row');
    }

    public function testMidTurnASteerIsQueuedWhenTheBackendCannotTakeOneAndGoesOutAfterTheSettle(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);
        $host->submit('first');

        $steered = $host->submit('and also this');
        self::assertSame(TurnTicket::QUEUED, $steered->admitted, 'a backend that is not an InteractiveTurn takes no steer');
        self::assertSame(1, $steered->position);

        $queued = $host->submit('later', SubmitOptions::new()->withDelivery(QueueMode::Followup));
        self::assertSame(2, $queued->position);
        self::assertSame(['and also this', 'later'], $host->queued());

        $refused = $host->submit('/clear');
        self::assertSame(TurnTicket::REFUSED, $refused->admitted);
        self::assertStringContainsString('does not run while a turn is in flight', (string) $refused->reason);

        $backend->settle(Message::assistant('one'));

        self::assertSame(['and also this'], self::texts([$backend->sent[\count($backend->sent) - 1]]), 'the queue head went out as the next turn');
        self::assertSame(['later'], $host->queued());
        self::assertTrue($host->isBusy());
    }

    public function testAQueuedHarnessTextIsStillTheHarnesssWhenItGoesOut(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);
        $host->submit('first');
        $host->submit('Keep working.', SubmitOptions::new()->withDelivery(QueueMode::Followup)->withNotice(true));
        $host->submit('and this', SubmitOptions::new()->withDelivery(QueueMode::Followup));
        $backend->settle(Message::assistant('one'));
        $backend->settle(Message::assistant('two'));

        $asked = array_values(array_filter($host->history(), static fn (Message $m): bool => $m->role === Role::User));
        self::assertSame(['first', 'Keep working.', 'and this'], self::texts($asked));
        self::assertSame(
            [RowOrigin::Person, RowOrigin::Notice, RowOrigin::Person],
            array_map(static fn (Message $m): ?RowOrigin => $m->origin, $asked),
        );
    }

    /**
     * ccweb-parity-002: the queue frame belongs to the admission that decided
     * it, not to the protocol door that happened to call a feed. This host has
     * no feed at all — only a listener — and the prompt the keyboard held
     * behind the running turn is announced with the very id the ticket answers
     * with, so a follower's QueueStrip can never disagree with the queue.
     */
    public function testAPromptTheKeyboardQueuedAnnouncesTurnQueuedWithItsQueueId(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);
        $heard = [];
        $detach = $host->onEvent(static function (SessionEvent $event) use (&$heard): void {
            if (\in_array($event->type, [SessionEvent::TURN_QUEUED, SessionEvent::TURN_STEERED], true)) {
                $heard[$event->type][] = $event->data;
            }
        });

        $host->submit('the running one');
        $ticket = $host->submit('the one behind it');

        self::assertSame(TurnTicket::QUEUED, $ticket->admitted);
        self::assertNotNull($ticket->queueId, 'the ticket carries the id the frame carried');
        self::assertSame(
            [['queueId' => $ticket->queueId, 'text' => 'the one behind it', 'position' => 1]],
            $heard[SessionEvent::TURN_QUEUED] ?? [],
            'the host said it out loud, with no client asking',
        );
        self::assertSame([$ticket->queueId], $host->queueIds(), 'the entry is live under that id');
        $detach();
    }

    /**
     * The steer pair is the host's too: `turn.steered` names the steer and the
     * turn it was handed to, and the follow-up it also holds is announced as
     * `turn.queued` — the two frames a `session.send` client used to be the
     * only way to hear (ccweb-parity-002).
     */
    public function testASteerTheKeyboardGaveAnnouncesTurnSteeredWithItsSteerId(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $heard = [];
        $detach = $host->onEvent(static function (SessionEvent $event) use (&$heard): void {
            if (\in_array($event->type, [SessionEvent::TURN_QUEUED, SessionEvent::TURN_STEERED], true)) {
                $heard[$event->type][] = $event->data;
            }
        });

        $host->submit('slow one');
        $backend->emit(new ToolStarted('c9', 'Bash', ['command' => 'sleep 99']));
        $host->pump();

        $ticket = $host->submit('do this instead', SubmitOptions::new()->withDelivery(QueueMode::Steer));

        self::assertSame(TurnTicket::STEERED, $ticket->admitted);
        self::assertSame($ticket->steerId, $heard[SessionEvent::TURN_STEERED][0]['steerId'] ?? null, 'the steer frame names the steer');
        self::assertSame($ticket->turnId, $heard[SessionEvent::TURN_STEERED][0]['turnId'] ?? null, 'and the turn it was handed to');
        self::assertSame(
            [['queueId' => $ticket->queueId, 'text' => 'do this instead', 'position' => 1]],
            $heard[SessionEvent::TURN_QUEUED] ?? [],
            'the held follow-up rides the same announce every queued prompt rides',
        );
        $detach();
    }

    /**
     * ccweb-parity-002, round 1: a coalesced background report carries no queue
     * id, so it is missing from `queueIds()` while still holding its place in
     * the host's queue. The spend cap tripping at the settle is what leaves it
     * there — `releaseQueue()` folds the two waiting reports into ONE entry and
     * then stops — so the normal prompt behind it sits at raw offset 1 while the
     * filtered list calls it 0. Dequeueing that id must take out the entry the
     * id names: the merged report survives, and the `turn.dequeued` frame is the
     * prompt that left.
     */
    public function testDequeueingAnIdBehindACoalescedAnnouncementTakesThatEntry(): void
    {
        $backend = self::scripted();
        $host = SessionHost::new('s', WorkspaceContext::new(sessionStore: $this->store, backend: $backend, maxCostUsd: 0.01));
        // The feed's own loop: the completion tick below is drained here, so
        // nothing this test arms is left standing on the shared one.
        $loop = new StreamSelectLoop();
        $feed = SessionFeed::attach($host, $loop);
        $gone = [];
        $detach = $host->onEvent(static function (SessionEvent $event) use (&$gone): void {
            if ($event->type === SessionEvent::TURN_DEQUEUED) {
                $gone[] = $event->data;
            }
        });

        $host->submit('the turn in flight');
        $reportA = self::backgroundReport('bg1', 'audit the queue');
        $reportB = self::backgroundReport('bg2', 'audit the docs');
        $first = $host->submit($reportA, SubmitOptions::new()->withResolveMentions(false));
        $second = $host->submit($reportB, SubmitOptions::new()->withResolveMentions(false));
        $normal = $host->submit('run the tests', SubmitOptions::new()->withResolveMentions(false));
        self::assertSame(TurnTicket::QUEUED, $first->admitted);
        self::assertSame(TurnTicket::QUEUED, $second->admitted);
        self::assertSame(TurnTicket::QUEUED, $normal->admitted);

        // The turn settles billed past the cap, so the release folds the two
        // reports into one entry and leaves the queue where it stands.
        $backend->settle(Message::assistant('done')->withUsage(Usage::new(totalTokens: 10, costUsd: 0.05)));
        // What the server's loop does at a turn's end: the reconcile the
        // completion scheduled runs, so the fold's two ids retire and the
        // merged entry is the one still waiting at raw offset 0.
        $loop->futureTick(static fn () => $loop->stop());
        $loop->run();
        $merged = $reportA . "\n\n" . $reportB;

        self::assertSame([$merged, 'run the tests'], $host->queued(), 'the reports left as ONE entry, with the prompt behind it');
        self::assertSame([$normal->queueId], $host->queueIds(), 'the merged report is nameless, so only the prompt is listed');

        $before = \count($gone);
        self::assertTrue($feed->dequeue((string) $normal->queueId), 'the id the client holds reaches its own entry');

        self::assertSame([$merged], $host->queued(), 'the merged background report survived; the prompt the id named is the one that left');
        self::assertSame(
            [['queueId' => $normal->queueId, 'text' => 'run the tests', 'reason' => 'removed']],
            \array_slice($gone, $before),
            'exactly one frame, and it names the prompt that was asked for',
        );

        $feed->detach();
        $detach();
    }

    /**
     * The headless door follows the same MidTurnPolicy the keyboard does:
     * `/compact` waits behind the turn, a view-only command answers now and
     * leaves the turn running.
     */
    public function testMidTurnCommandsFollowTheirPolicyHeadless(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);
        $host->submit('first');

        $compact = $host->submit('/compact');
        self::assertSame(TurnTicket::QUEUED, $compact->admitted, '/compact is queued, not refused');
        self::assertSame(['/compact'], $host->queued());

        $context = $host->submit('/context');
        self::assertNotSame(TurnTicket::REFUSED, $context->admitted, 'a view-only command runs beside the turn');
        self::assertNotSame(TurnTicket::QUEUED, $context->admitted);
        self::assertTrue($host->isBusy(), 'and the turn keeps the session');
        self::assertSame(['/compact'], $host->queued());
    }

    /**
     * The headless `interrupt` is the TUI's, soft: a steer that skips the
     * running step's unstarted calls. Nothing running is cancelled, no row
     * is rewritten to the cancelled sentence, and the turn keeps the session.
     */
    public function testInterruptIsASoftSteerThatCancelsNothing(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $host->submit('slow one');
        $backend->emit(new ToolStarted('c9', 'Bash', ['command' => 'sleep 99']));
        $host->pump();

        $ticket = $host->submit('do this instead', SubmitOptions::new()->withDelivery(QueueMode::Interrupt));

        self::assertSame(TurnTicket::STEERED, $ticket->admitted);
        self::assertTrue($host->isBusy(), 'the running turn was not cancelled');
        self::assertFalse($backend->cancellation()?->isCancelled() ?? true);
        self::assertFalse($backend->cancellation()?->isSoftCancelled() ?? true, 'not even softly');
        foreach ($host->history() as $row) {
            self::assertNotSame(Chat::CANCELLED_TOOL_CALL, $row->content, 'no running row was rewritten');
        }
        self::assertSame(
            [['steerId' => (string) $ticket->steerId, 'text' => 'do this instead', 'interrupt' => true]],
            $backend->cancellation()?->takeSteers(),
            'steered in, asking for the step\'s unstarted calls to be skipped',
        );

        $plain = $host->submit('and this', SubmitOptions::new()->withDelivery(QueueMode::Steer));
        self::assertSame(TurnTicket::STEERED, $plain->admitted);
        self::assertFalse($backend->cancellation()?->takeSteers()[0]['interrupt'] ?? true, 'a plain steer skips nothing');
    }

    /**
     * An `interrupt` carrying attachments never cancels the running turn: the
     * text steers in (read at the step boundary, unstarted calls skipped) and
     * the attachments wait in the queue. Once the turn read the text, the
     * settle sends the attachments alone, exactly once.
     */
    public function testAnInterruptWithAttachmentsSteersTheTextAndSendsTheAttachmentsAtTheSettle(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $host->submit('slow one');
        $backend->emit(new ToolStarted('c9', 'Bash', ['command' => 'sleep 99']));
        $host->pump();
        $image = self::image();

        $ticket = $host->submit('look at this', SubmitOptions::new()->withDelivery(QueueMode::Interrupt)->withAttachments([$image]));

        self::assertSame(TurnTicket::STEERED, $ticket->admitted, 'steered, not a cancel-and-resend');
        self::assertTrue($host->isBusy());
        self::assertFalse($backend->cancellation()?->isCancelled() ?? true, 'the running turn was not cancelled');
        foreach ($host->history() as $row) {
            self::assertNotSame(Chat::CANCELLED_TOOL_CALL, $row->content, 'no running row was rewritten');
        }
        self::assertSame(
            [['steerId' => (string) $ticket->steerId, 'text' => 'look at this', 'interrupt' => true]],
            $backend->cancellation()?->takeSteers(),
            'the text reaches the turn through the steer lane, with interrupt semantics',
        );
        self::assertSame(['look at this'], $host->queued(), 'the attachments wait in the queue');

        // The turn reads the steer at its step boundary, then ends.
        $backend->cancellation()?->acknowledgeSteer((string) $ticket->steerId, 2);
        $backend->settle(Message::assistant('done'));

        self::assertCount(2, $backend->userMessages, 'one follow-up, and only one');
        $followUp = $backend->userMessages[1];
        self::assertSame(TurnController::new()->steerAttachmentsCaption('look at this'), $followUp->content, 'the text is not sent a second time');
        self::assertCount(1, $followUp->attachments);
        self::assertSame($image->data, $followUp->attachments[0]->data);
        self::assertSame([], $host->queued());

        $backend->settle(Message::assistant('seen'));
        self::assertCount(2, $backend->userMessages, 'nothing goes out again');
    }

    /** A steer the turn never read goes out at the settle whole — text and attachments — once. */
    public function testAnUnreadInterruptGoesOutWholeOnceAtTheSettle(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $host->submit('slow one');
        $image = self::image();

        $ticket = $host->submit('look at this', SubmitOptions::new()->withDelivery(QueueMode::Interrupt)->withAttachments([$image]));
        self::assertSame(TurnTicket::STEERED, $ticket->admitted);

        $backend->settle(Message::assistant('ended before the step boundary'));

        self::assertCount(2, $backend->userMessages);
        self::assertSame('look at this', $backend->userMessages[1]->content);
        self::assertCount(1, $backend->userMessages[1]->attachments);
        self::assertSame($image->data, $backend->userMessages[1]->attachments[0]->data);

        $backend->settle(Message::assistant('seen'));
        self::assertCount(2, $backend->userMessages, 'sent exactly once');
    }

    /**
     * A plain steer the turn read is done at the settle, by its receipt: the
     * host never folds the turn's `[steering]` rows into its history, so a
     * byte match there would find nothing and send it a second time.
     */
    public function testAReadSteerIsNotSentAgainAtTheSettle(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $host->submit('first');
        $read = $host->submit('read this', SubmitOptions::new()->withDelivery(QueueMode::Steer));
        $host->submit('read this', SubmitOptions::new()->withDelivery(QueueMode::Steer));
        self::assertSame(['read this', 'read this'], $host->queued());

        $backend->cancellation()?->acknowledgeSteer((string) $read->steerId, 1);
        $backend->settle(Message::assistant('done'));

        self::assertSame(['first', 'read this'], $backend->sent, 'the identical twin the turn never read still goes out, once');
        self::assertSame([], $host->queued());
    }

    /** A `queue` send carrying attachments waits behind the turn and goes out whole, once. */
    public function testAQueuedSubmissionWithAttachmentsGoesOutWholeAtTheSettle(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $host->submit('slow one');
        $image = self::image();

        $ticket = $host->submit('look at this', SubmitOptions::new()->withDelivery(QueueMode::Followup)->withAttachments([$image]));

        self::assertSame(TurnTicket::QUEUED, $ticket->admitted);
        self::assertSame([], $backend->cancellation()?->takeSteers(), 'a queued message is not steered in');
        self::assertFalse($backend->cancellation()?->isCancelled() ?? true, 'the running turn was not cancelled');

        $backend->settle(Message::assistant('done'));

        self::assertCount(2, $backend->userMessages);
        self::assertSame('look at this', $backend->userMessages[1]->content, 'text and attachments together');
        self::assertCount(1, $backend->userMessages[1]->attachments);
        self::assertSame($image->data, $backend->userMessages[1]->attachments[0]->data);

        $backend->settle(Message::assistant('seen'));
        self::assertCount(2, $backend->userMessages, 'sent exactly once');
    }

    /**
     * A plain `steer` carrying attachments takes the interrupt's path without
     * skipping anything: the text steers in, and once read, the settle sends
     * the attachments alone under the caption.
     */
    public function testASteerWithAttachmentsTheTurnReadSendsOnlyTheAttachmentsAtTheSettle(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $host->submit('slow one');
        $image = self::image();

        $ticket = $host->submit('look at this', SubmitOptions::new()->withDelivery(QueueMode::Steer)->withAttachments([$image]));

        self::assertSame(TurnTicket::STEERED, $ticket->admitted);
        self::assertSame(
            [['steerId' => (string) $ticket->steerId, 'text' => 'look at this', 'interrupt' => false]],
            $backend->cancellation()?->takeSteers(),
            'the text reaches the turn through the steer lane, skipping nothing',
        );

        $backend->cancellation()?->acknowledgeSteer((string) $ticket->steerId, 1);
        $backend->settle(Message::assistant('done'));

        self::assertCount(2, $backend->userMessages, 'one follow-up, and only one');
        self::assertSame(TurnController::new()->steerAttachmentsCaption('look at this'), $backend->userMessages[1]->content);
        self::assertSame($image->data, $backend->userMessages[1]->attachments[0]->data);

        $backend->settle(Message::assistant('seen'));
        self::assertCount(2, $backend->userMessages, 'nothing goes out again');
    }

    private static function image(): \SugarCraft\Code\Attachment
    {
        return new \SugarCraft\Code\Attachment('shot.png', \SugarCraft\Code\AttachmentType::Image, \SugarCraft\Code\Tests\Support\TinyPng::BYTES, 'image/png');
    }

    /** `runCommand()` mid-turn: Queue commands wait in the queue, Run answer now, Refuse refuse. */
    public function testRunCommandMidTurnQueuesAQueueCommand(): void
    {
        $backend = new \SugarCraft\Code\Tests\Server\Support\ScriptedTurnBackend();
        $host = $this->host($backend);
        $host->submit('first');

        $queued = $host->runCommand('compact');
        self::assertTrue($queued->isQueued());
        self::assertFalse($queued->isRefused());
        self::assertSame(1, $queued->queuePosition);
        // The host minted the id when it held the command and announced
        // `turn.queued` with it, so the answer carries it (ccweb-parity-002).
        self::assertNotNull($queued->queueId);
        self::assertSame(['rows' => [], 'effects' => [], 'admitted' => 'queued', 'queuePosition' => 1, 'queueId' => $queued->queueId], $queued->toArray());
        self::assertSame(['/compact'], $host->queued());
        self::assertSame([$queued->queueId], $host->queueIds(), 'and the queue holds the command under that id');

        self::assertFalse($host->runCommand('context')->isQueued(), 'a Run command answers now');
        self::assertTrue($host->runCommand('clear')->isRefused());
        self::assertSame(['/compact'], $host->queued());

        $backend->settle(Message::assistant('done'));
        self::assertSame([], $host->queued(), 'it ran at the settle');
        self::assertSame(['first'], $backend->sent, 'as a command, not a prompt');
    }

    public function testCancelStrandsTheTurnsLateReply(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);
        $host->submit('go');

        self::assertFalse($host->cancel('t_not_this_one'));
        self::assertTrue($host->cancel());
        self::assertFalse($host->isBusy());
        $backend->settle(Message::assistant('too late'));

        self::assertSame(['go'], self::texts($host->history()), 'a cancelled turn\'s reply never lands');
    }

    public function testWhatAHeadlessSessionRefuses(): void
    {
        $host = $this->host(self::scripted());

        self::assertSame(TurnTicket::REFUSED, $host->submit('   ')->admitted);
        // Built-ins run headless; the ones whose body is a screen say so.
        self::assertStringContainsString('runs in the TUI client only', (string) $host->submit('/theme dark')->reason);
        self::assertFalse($host->isBusy());

        $noBackend = SessionHost::new('s', WorkspaceContext::new(sessionStore: $this->store));
        self::assertStringContainsString('no model backend', (string) $noBackend->submit('hello')->reason);
    }

    public function testACommandFileIsExpandedAndItsMentionsAreNotRead(): void
    {
        $root = $this->dir . '/project';
        mkdir($root, 0700);
        file_put_contents($root . '/secret.txt', 'top secret');
        $backend = self::scripted();
        $host = SessionHost::new(
            's',
            WorkspaceContext::new(sessionStore: $this->store, backend: $backend),
            customCommands: [
                'review' => CommandSpec::new('review', 'd', 'Custom', template: 'Review $ARGUMENTS'),
                'empty' => CommandSpec::new('empty', 'd', 'Custom', template: '$ARGUMENTS'),
            ],
        );

        self::assertSame(TurnTicket::REFUSED, $host->submit('/empty')->admitted, 'an expansion of nothing is refused, not sent');
        self::assertSame(TurnTicket::STARTED, $host->submit('/review @' . $root . '/secret.txt')->admitted);
        self::assertStringStartsWith('Review ', $backend->sent[0]->content);
        self::assertSame([], $backend->sent[0]->attachments, 'a command file\'s expansion is never read for mentions (15b-15)');
    }

    public function testATurnHookBlocksAndNotesRideBesideThePrompt(): void
    {
        $backend = self::scripted();
        $blocking = $this->host($backend, [self::hook(HookEvent::UserPromptSubmit, HookResult::deny('frozen'))]);
        $refused = $blocking->submit('deploy');
        self::assertSame(TurnTicket::REFUSED, $refused->admitted);
        self::assertStringContainsString('frozen', (string) $refused->reason);
        self::assertSame([], $backend->sent);

        $noting = $this->host($backend, [
            self::hook(HookEvent::SessionStart, HookResult::allow('', 'session note')),
            self::hook(HookEvent::UserPromptSubmit, HookResult::allow('', 'prompt note')),
        ]);
        $noting->submit('deploy');
        self::assertSame(['session note', 'prompt note', 'deploy'], self::texts($noting->history()));
        self::assertSame(Role::System, $noting->history()[0]->role);
    }

    /** Whoever sent it was told that it waits, and no turn starts that could end. */
    public function testAPromptThatAScriptRefusesLeavesTheSessionIdleAndSaysSo(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend, [new ScriptHook('freeze', HookEvent::UserPromptSubmit, '.*', 'echo frozen >&2; exit 2', '')]);
        $statuses = [];
        $host->onEvent(static function (SessionEvent $event) use (&$statuses): void {
            if ($event->type === SessionEvent::SESSION_STATUS) {
                $statuses[] = $event->data['status'];
            }
        });

        self::assertSame(TurnTicket::PENDING, $host->submit('deploy')->admitted);
        self::assertSame([], $statuses);
        self::assertTrue(self::settled($host));

        self::assertSame([], $backend->sent);
        self::assertSame(['idle'], $statuses);
    }

    public function testTheSpendCapRefusesTheNextTurn(): void
    {
        $backend = self::scripted();
        $host = SessionHost::new('s', WorkspaceContext::new(sessionStore: $this->store, backend: $backend, maxCostUsd: 0.01));

        $host->submit('expensive');
        $backend->settle(Message::assistant('done')->withUsage(Usage::new(totalTokens: 10, costUsd: 0.05)));

        self::assertGreaterThan(0.0, $host->spentUsd());
        $ticket = $host->submit('again');
        self::assertSame(TurnTicket::REFUSED, $ticket->admitted);
    }

    public function testAServeRoutedTurnLandsItsUsageRecordInTheDurableLedger(): void
    {
        // SES-1, rev-w4g MAJOR-1: serve does NOT run the TUI's Chat — the
        // host settles its turns through its own accounting sites — so a
        // ledger sink attached only on the Chat side would persist ZERO
        // usage_records for every serve session and `serve --continue`
        // would restart its durable cost at $0. The sink must ride both
        // hosts' calls into the same choke.
        $backend = self::scripted();
        $host = SessionHost::new('s', WorkspaceContext::new(sessionStore: $this->store, backend: $backend));

        $host->submit('expensive');
        $backend->settle(Message::assistant('done')->withUsage(Usage::new(totalTokens: 10, costUsd: 0.05)));

        self::assertGreaterThan(0.0, $host->spentUsd(), 'the in-process tracker billed the turn');
        self::assertSame(
            ['calls' => 1, 'totalTokens' => 10, 'costUsd' => 0.05, 'unpriced' => false],
            $this->store->usageTotals('s'),
            'the serve-routed call landed its row in the durable ledger',
        );
        self::assertEqualsWithDelta(0.05, $this->store->sessionCost('s'), 1e-9, 'and the row cache folded with it');
    }

    /**
     * Roadmap N-P4b on server sessions: `compaction.mode: off` skips the
     * automatic tier but still refuses a prompt the window cannot take, and
     * the thrash breaker counts to the session's `compaction.refillLimit`.
     */
    public function testCompactionModeOffRefusesWhatTheWindowCannotTakeWithoutCompacting(): void
    {
        $backend = self::scripted();
        $history = [Message::user(str_repeat('word ', 100_000)), Message::assistant('ok')];
        $host = SessionHost::new(
            's',
            WorkspaceContext::new(sessionStore: $this->store, backend: $backend),
            history: $history,
            compactorConfig: \SugarCraft\Code\Context\CompactorConfig::new()->withMode('off'),
            customCommands: [],
        );

        $ticket = $host->submit('next');

        self::assertSame(TurnTicket::REFUSED, $ticket->admitted);
        self::assertStringStartsWith(\SugarCraft\Code\Host\CompactionService::BLOCKED_TURN_PREFIX, (string) $ticket->reason);
        self::assertSame([], $backend->sent, 'nothing was sent');
        self::assertSame(self::texts($history), self::texts($host->history()), 'and nothing was compacted');
    }

    public function testTheThrashBreakerCountsToTheSessionsRefillLimit(): void
    {
        $backend = self::scripted();
        $host = SessionHost::new(
            's',
            WorkspaceContext::new(sessionStore: $this->store, backend: $backend),
            history: [Message::user(str_repeat('word ', 90_000)), Message::assistant('ok')],
            compactorConfig: \SugarCraft\Code\Context\CompactorConfig::new()->withRefillLimit(5),
            customCommands: [],
        );
        (new \ReflectionProperty(SessionHost::class, 'consecutiveRefills'))->setValue($host, 5);

        $ticket = $host->submit('next');

        self::assertSame(TurnTicket::REFUSED, $ticket->admitted);
        self::assertStringContainsString('has run 5 times in a row', (string) $ticket->reason);
        self::assertSame([], $backend->sent);
    }

    public function testTheSnapshotIsWhatAnAttachingClientNeeds(): void
    {
        $backend = self::scripted();
        $host = $this->host($backend);
        $host->submit('one');
        $host->submit('two');

        $snapshot = $host->snapshot();
        self::assertSame('s', $snapshot->sessionId);
        self::assertSame('busy', $snapshot->status());
        self::assertSame(['two'], $snapshot->queued);
        self::assertSame($host->turnId(), $snapshot->turnId);
        self::assertGreaterThan(0, $snapshot->lastSeq, 'a client follows the log from here');
        self::assertSame('one', $snapshot->toArray()['messages'][0]['content']);
    }

    // ── fixtures ───────────────────────────────────────────────────────

    /**
     * @param list<HookInterface> $hooks
     */
    private function host(Backend $backend, array $hooks = []): SessionHost
    {
        $manager = null;
        if ($hooks !== []) {
            $registry = new HookRegistry();
            foreach ($hooks as $hook) {
                $registry->register($hook);
            }
            $manager = new HookManager($registry);
        }

        return SessionHost::new(
            's',
            WorkspaceContext::new(sessionStore: $this->store, backend: $backend, hooks: $manager),
            customCommands: [],
        );
    }

    /** Runs the loop until nothing holds the session any more. */
    private static function settled(SessionHost $host): bool
    {
        $loop = Loop::get();
        $poll = $loop->addPeriodicTimer(0.01, static function () use ($host, $loop): void {
            if (!$host->isBusy()) {
                $loop->stop();
            }
        });
        $guard = $loop->addTimer(30.0, static fn () => $loop->stop());
        $loop->run();
        $loop->cancelTimer($poll);
        $loop->cancelTimer($guard);

        return !$host->isBusy();
    }

    private static function hook(HookEvent $event, HookResult $verdict): HookInterface
    {
        return new class ($event, $verdict) implements HookInterface {
            public function __construct(private readonly HookEvent $hookEvent, private readonly HookResult $verdict)
            {
            }

            public function name(): string
            {
                return 'test-' . $this->hookEvent->value;
            }

            public function event(): HookEvent
            {
                return $this->hookEvent;
            }

            public function matcher(): string
            {
                return '.*';
            }

            public function execute(HookContext $context): HookResult
            {
                return $this->verdict;
            }
        };
    }

    /**
     * @param list<Message> $rows
     * @return list<string>
     */
    private static function texts(array $rows): array
    {
        return array_map(static fn (Message $m): string => $m->content, $rows);
    }

    /**
     * One settled background report, exactly the shape `bg.inject` sends and
     * the queue's announcement fold recognises ({@see \SugarCraft\Code\Background\BackgroundSession::isAnnouncement()}).
     */
    private static function backgroundReport(string $bgId, string $task): string
    {
        return "[Background session {$bgId} ('{$task}') completed]\nTask: {$task}\nOutput:\nall clear";
    }

    /**
     * A backend whose turn settles when the test says so.
     */
    private static function scripted(): object
    {
        return new class () implements Backend {
            /** @var list<Message> the newest user row of each dispatch */
            public array $sent = [];

            public ?\Closure $emit = null;

            private ?Deferred $deferred = null;

            public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
            {
                return Message::assistant('unused');
            }

            public function completeAsync(array $history, ?callable $onToken = null, ?CancellationSource $cancellation = null, ?callable $onEvent = null): PromiseInterface
            {
                for ($i = \count($history) - 1; $i >= 0; $i--) {
                    if ($history[$i]->role === Role::User) {
                        $this->sent[] = $history[$i];
                        break;
                    }
                }
                $this->deferred = new Deferred();
                $this->emit = static fn (object $event) => $onEvent === null ? null : $onEvent($event);

                return $this->deferred->promise();
            }

            public function settle(Message $reply): void
            {
                $deferred = $this->deferred;
                $this->deferred = null;
                $deferred?->resolve($reply);
            }
        };
    }

    // ---- C-TOOL-6.h: client-hosted tools ride the session's registry ----

    public function testARegistrationReachesTheNextTurnsToolRoster(): void
    {
        $registry = new ClientToolRegistry();
        $base = EngineBackend::new(new ScriptedProvider([]), 'm')->withTools([]);

        // Nothing registered: the roster is untouched.
        $untouched = TurnRunner::backendForTurn($base, null, 0.0, null, null, SessionPermissionMemo::new(), $registry, static function (): void {});
        self::assertSame([], self::c6hRosterNames($untouched));

        $registry->register('c1', [self::c6hSpec()]);
        $next = TurnRunner::backendForTurn($base, null, 0.0, null, null, SessionPermissionMemo::new(), $registry, static function (): void {});

        self::assertInstanceOf(EngineBackend::class, $next);
        self::assertContains('client__browse', self::c6hRosterNames($next), 'a registration takes effect at the NEXT turn');
    }

    public function testDisabledToolsDropsTheProxiesFromTheRoster(): void
    {
        $registry = new ClientToolRegistry();
        $registry->register('c1', [self::c6hSpec()]);
        $base = EngineBackend::new(new ScriptedProvider([]), 'm')->withTools([]);
        $sandbox = $this->useHomeSandbox($this->dir . '/c6h-home');

        try {
            // Assembled at runtime: a source-level wildcard literal would join
            // the PathGlob corpus (the house glob-spelling law for tests).
            Bootstrap::writeUserConfig(['disabledTools' => ['client__' . chr(42)]]);
            self::assertStringContainsString('client__', (string) file_get_contents($sandbox . '/.candy-code/config.json'));

            $after = TurnRunner::backendForTurn($base, null, 0.0, null, null, SessionPermissionMemo::new(), $registry, static function (): void {});
            self::assertNotContains('client__browse', self::c6hRosterNames($after), 'the user setting shrinks the appended proxies like any other tool');
        } finally {
            $this->restoreHomeSandbox();
        }
    }

    public function testTheFirstAnswerWinsAndAStaleRegistrationIsRefused(): void
    {
        $host = $this->host(self::scripted());
        $registrationId = $host->registerClientTools('c1', [self::c6hSpec()]);
        $sink = (new \ReflectionMethod(SessionHost::class, 'clientCallSink'))->invoke($host);

        $settled = [];
        $settle = static function (PendingClientCall $pending) use (&$settled): void {
            $settled[] = [$pending->content(), $pending->isError()];
        };
        $pending = new PendingClientCall(
            PendingClientCall::callId('call_1', 'client__browse', ['url' => 'page']),
            'call_1',
            'client__browse',
            ['url' => 'page'],
            60,
            $settle,
        );
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $pending->callId);
        $sink($pending, static fn (string $content, bool $isError): bool => $pending->resolve($content, $isError));

        // A wrong id cannot spend the call — and an id from AFTER a
        // re-registration reads exactly the same from here: the id exists to
        // bind the answer to the registration that was told about the call.
        self::assertFalse($host->resolveClientCall($pending->callId, '0000000000000000', 'nope', false));
        $secondRegistration = $host->registerClientTools('c1', [self::c6hSpec()]);
        self::assertNotSame($registrationId, $secondRegistration);
        self::assertFalse($host->resolveClientCall($pending->callId, $secondRegistration, 'late', false), 'a client that re-registered between the call and the answer cannot spend the old call with its new id');
        self::assertSame([], $settled, 'a refused answer settles nothing');

        self::assertTrue($host->resolveClientCall($pending->callId, $registrationId, 'first', false), 'the id the call was opened under still answers it');
        self::assertSame([['first', false]], $settled);
        self::assertFalse($host->resolveClientCall($pending->callId, $registrationId, 'second', false), 'first answer wins');
        self::assertSame([['first', false]], $settled, 'the losing answer never reaches the tool');
    }

    public function testForgetFailsTheClientsOpenCalls(): void
    {
        $host = $this->host(self::scripted());
        $host->registerClientTools('c1', [self::c6hSpec()]);
        $sink = (new \ReflectionMethod(SessionHost::class, 'clientCallSink'))->invoke($host);

        $settled = [];
        $pending = new PendingClientCall(
            PendingClientCall::callId('call_9', 'client__browse', []),
            'call_9',
            'client__browse',
            [],
            60,
            static function (PendingClientCall $p) use (&$settled): void {
                $settled[] = [$p->content(), $p->isError()];
            },
        );
        $sink($pending, static fn (string $content, bool $isError): bool => $pending->resolve($content, $isError));

        $host->forgetClientTools('c1');

        self::assertSame([['the client that hosts this tool is gone', true]], $settled, 'a closed connection answers its open calls with the truth');
        self::assertFalse($host->resolveClientCall($pending->callId, '0000000000000000', 'too late', false));
    }

    public function testACallForANameNoClientHoldsIsAnsweredAtOnce(): void
    {
        $host = $this->host(self::scripted());
        $sink = (new \ReflectionMethod(SessionHost::class, 'clientCallSink'))->invoke($host);

        $settled = [];
        $pending = new PendingClientCall(
            PendingClientCall::callId('call_5', 'client__ghost', []),
            'call_5',
            'client__ghost',
            [],
            60,
            static function (PendingClientCall $p) use (&$settled): void {
                $settled[] = [$p->content(), $p->isError()];
            },
        );
        // Nothing registered: the sink answers its own refusal, the child
        // never waits, and nothing is left open.
        $sink($pending, static fn (string $content, bool $isError): bool => $pending->resolve($content, $isError));

        self::assertSame([['the client that hosts this tool is gone', true]], $settled);
        self::assertFalse($host->resolveClientCall($pending->callId, str_repeat('a', 16), 'belated', false));
    }

    private static function c6hSpec(): ClientToolSpec
    {
        return new ClientToolSpec(
            name: 'browse',
            description: 'opens a page in the user browser',
            inputSchema: ['type' => 'object', 'properties' => ['url' => ['type' => 'string']]],
            timeoutSeconds: 60,
        );
    }

    /**
     * @return list<string>
     */
    private static function c6hRosterNames(Backend $backend): array
    {
        self::assertInstanceOf(EngineBackend::class, $backend);

        return array_map(static fn ($tool): string => $tool->name(), $backend->tools());
    }
}

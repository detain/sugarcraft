<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\SocketSteerInbox;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tui\Pane;

/**
 * Roadmap 1.C-3 at the keyboard (decision D6): Enter while a turn runs
 * STEERS it — the message goes into the running turn through its handle —
 * and Tab queues the draft for after it. A steer the turn never read is sent
 * as the next prompt when it settles; one it read is not sent twice.
 */
final class EnterWhileBusySteersTest extends TestCase
{
    protected function tearDown(): void
    {
        TuiRenderer::setSize(200, 60);
    }

    public function testEnterMidTurnSteersTheRunningTurn(): void
    {
        $token = new CancellationSource();

        [$next, $cmd] = $this->busy($token, 'check the fixtures first')->update(new KeyMsg(KeyType::Enter));

        $this->assertNull($cmd, 'nothing is dispatched: the turn in flight takes it');
        $this->assertTrue($next->inFlight);
        $this->assertSame('', $next->inputBuf);
        $this->assertSame(['check the fixtures first'], array_column($token->takeSteers(), 'text'));
        $this->assertSame(['check the fixtures first'], $next->queuedPrompts(), 'held as the fallback');
        $notice = $next->history[array_key_last($next->history)];
        $this->assertTrue($notice->uiOnly);
        $this->assertStringStartsWith('Steering — the agent reads this after the current tool calls finish', $notice->content);
        $this->assertFalse($token->isSoftCancelled(), 'a steer stops nothing');
    }

    public function testATurnThatCannotTakeASteerQueuesItInstead(): void
    {
        $token = new CancellationSource();
        $chat = (new Chat(history: [Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: 1, inFlightCancellation: $token, inputBuf: 'later'))
            ->withSize(120, 20);

        [$next] = $chat->update(new KeyMsg(KeyType::Enter));

        $this->assertSame([], $token->takeSteers(), 'not an engine turn: nothing to steer into');
        $this->assertSame(['later'], $next->queuedPrompts());
        $this->assertStringStartsWith('Queued (1 waiting)', $next->history[array_key_last($next->history)]->content);

        $stopping = new CancellationSource();
        $stopping->cancelSoft();
        [$refused] = $this->busy($stopping, 'too late')->update(new KeyMsg(KeyType::Enter));
        $this->assertSame([], $stopping->takeSteers(), 'a turn already stopping has no next step');
        $this->assertSame(['too late'], $refused->queuedPrompts());
    }

    public function testTheQueuedPromptCarriesTheExpandedChipPayload(): void
    {
        // ISS-051 (review fix): the queue is a draft egress exactly like submit.
        $chip = '[Pasted text #3 +2 lines]';
        $payload = "ship the notes\nboth of them";
        $token = new CancellationSource();
        $chat = (new Chat(
            history: [Message::user('go')],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
            inFlightCancellation: $token,
            inputBuf: $chip,
            pasteChips: [$chip => $payload],
        ))->withSize(120, 20);

        [$next] = $chat->update(new KeyMsg(KeyType::Enter));

        $this->assertSame([], $token->takeSteers(), 'fixture: the turn cannot take a steer, so Enter queues');
        $this->assertSame([$payload], $next->queuedPrompts(), 'the queue holds the paste, not the marker');
    }

    public function testTabMidTurnQueuesWithoutSteeringAndTheShellYieldsIt(): void
    {
        $token = new CancellationSource();
        $chat = $this->busy($token, 'then update the docs');

        $app = App::new(new ScriptedProvider([]), 'm')->withChat($chat)->withPane(Pane::Chat);
        [$after] = $app->update(new KeyMsg(KeyType::Tab));

        $this->assertSame(Pane::Chat, $after->pane, 'the shell yielded Tab instead of cycling focus');
        $this->assertSame(['then update the docs'], $after->chat->queuedPrompts());
        $this->assertSame([], $token->takeSteers());

        // Not mid-turn, Tab is the focus cycle again.
        $this->assertFalse((new Chat(inputBuf: 'idle draft'))->queueOwnsTab());
    }

    public function testASteerTheTurnReadIsNotSentAgainButOneItMissedIs(): void
    {
        $settled = $this->settled(['read it', 'missed it'], [
            Message::user('go'),
            Message::user(SocketSteerInbox::content('read it'))->withUserVisible(false),
            Message::assistant('done'),
        ]);

        [$next] = self::release($settled);

        $this->assertSame([], $next->queuedPrompts(), 'the delivered steer is dropped and the missed one went out');
        $this->assertTrue($next->inFlight, 'the missed steer started the next turn');
        $this->assertSame(1, count(array_filter(
            $next->history,
            static fn (Message $m): bool => $m->content === 'missed it' && $m->userVisible,
        )), 'sent as an ordinary prompt');
        $this->assertSame([], array_filter(
            $next->history,
            static fn (Message $m): bool => $m->content === 'read it' && $m->userVisible,
        ), 'never as a second prompt');
    }

    public function testOnlyTheJustSettledTurnsSteersCount(): void
    {
        // The same words were steered into an EARLIER turn; queued now, they
        // are a new message and must still go out.
        $settled = $this->settled(['again'], [
            Message::user('first'),
            Message::user(SocketSteerInbox::content('again'))->withUserVisible(false),
            Message::assistant('one'),
            Message::user('second'),
            Message::assistant('two'),
        ]);

        [$next] = self::release($settled);

        $this->assertTrue($next->inFlight);
        $this->assertSame('again', $next->history[array_key_last(array_filter($next->history, static fn (Message $m): bool => $m->userVisible && $m->role->value === 'user'))]->content);
    }

    /**
     * The owner's report: "1 queued" stayed up for the rest of a long turn
     * after the turn had read the steer. The child's receipt is read on the
     * next step event: the entry leaves the count and the outbox, the
     * transcript gains a UI-only `↪ steered at step N` row with the whole
     * message, and the settle does not send it again.
     */
    public function testAnAcknowledgedSteerLeavesTheQueueBeforeTheTurnSettles(): void
    {
        $token = new CancellationSource();
        $long = 'check the fixtures first, and ' . str_repeat('keep going ', 10) . 'until the end';
        [$steered] = $this->busy($token, $long, liveToolEvents: $inbox = new \ArrayObject())->update(new KeyMsg(KeyType::Enter));
        [$steer] = $token->takeSteers();
        $this->assertSame([$long], $steered->queuedPrompts(), 'waiting until the turn reads it');
        $this->assertSame(1, \count($steered->queuedEntries()));

        $token->acknowledgeSteer($steer['steerId'], 3);
        $inbox[] = [1, new \SugarCraft\Code\Events\StepStarted(3, 50)];
        [$read] = $steered->update(new \SugarCraft\Code\App\ToolEventPumpMsg());

        $this->assertTrue($read->inFlight);
        $this->assertSame([], $read->queuedPrompts(), 'the count drops as soon as the turn read it');
        $this->assertSame([], $read->queuedEntries(), 'and the outbox row is gone');
        $row = $read->history[array_key_last($read->history)];
        $this->assertTrue($row->uiOnly, 'shown, never sent: the model has its own [steering] row');
        $this->assertSame('user', $row->role->value);
        $this->assertStringContainsString('steered at step 3', $row->content);
        $this->assertStringContainsString($long, $row->content, 'the whole message, not a 60-character excerpt');

        // The settle folds the turn's hidden [steering] row in: nothing is re-sent.
        $settledHistory = [...$read->history, Message::user(SocketSteerInbox::content($long))->withUserVisible(false), Message::assistant('done')];
        [$next] = self::release(new Chat(history: $settledHistory, backend: new EchoBackend(), queuedPrompts: (new \ReflectionProperty(Chat::class, 'queuedPrompts'))->getValue($read)));
        $this->assertFalse($next->inFlight, 'the delivered steer did not start a second turn');
        $this->assertSame([], $next->queuedPrompts());
    }

    /** Receipts match by steer id: two identical steers, one read, leave one waiting. */
    public function testTwoIdenticalSteersOneReadLeaveOneWaiting(): void
    {
        $token = new CancellationSource();
        $inbox = new \ArrayObject();
        [$one] = $this->busy($token, 'same words', liveToolEvents: $inbox)->update(new KeyMsg(KeyType::Enter));
        [$typed] = $one->update(new \SugarCraft\Core\Msg\PasteMsg('same words'));
        [$two] = $typed->update(new KeyMsg(KeyType::Enter));
        [$first] = $token->takeSteers();

        $token->acknowledgeSteer($first['steerId'], 2);
        $inbox[] = [1, new \SugarCraft\Code\Events\StepStarted(2, 50)];
        [$after] = $two->update(new \SugarCraft\Code\App\ToolEventPumpMsg());

        $this->assertSame(['same words'], $after->queuedPrompts(), 'the second is still waiting');
        $this->assertNotNull($after->queuedEntries()[0]->steerId);
        $this->assertNotSame($first['steerId'], $after->queuedEntries()[0]->steerId, 'and it is the second one');
    }

    /**
     * The outbox: one row per waiting entry above the input, labelled by kind
     * in the theme's info/warning tones (never the grey notice tone), the
     * text muted and italic, capped at three rows plus `+N more`, and never
     * wider than the pane.
     */
    public function testTheOutboxShowsEachWaitingEntryDistinctlyAndFitsThePane(): void
    {
        $theme = (new Chat())->theme();
        $entries = [
            \SugarCraft\Code\Chat\QueuedPrompt::new('run the tests')->withSteerId('st_1'),
            \SugarCraft\Code\Chat\QueuedPrompt::new('then the docs'),
            \SugarCraft\Code\Chat\QueuedPrompt::new('/compact')->withKind(\SugarCraft\Code\Chat\QueuedPrompt::COMMAND),
            \SugarCraft\Code\Chat\QueuedPrompt::new('fourth'),
            \SugarCraft\Code\Chat\QueuedPrompt::new('fifth'),
        ];

        $block = \SugarCraft\Code\Tui\Outbox::render($entries, 80, $theme);
        $rows = explode("\n", $block);
        $this->assertCount(4, $rows, 'three rows, then one +N more row');
        $this->assertStringContainsString(
            \SugarCraft\Style\Style::new()->foreground($theme->shellInfo)->bold()->render('↪ steering › '),
            $rows[0],
        );
        $this->assertStringContainsString(
            \SugarCraft\Style\Style::new()->foreground($theme->shellWarning)->bold()->render('⧗ queued › '),
            $rows[1],
        );
        $this->assertStringContainsString(
            \SugarCraft\Style\Style::new()->foreground($theme->shellMuted)->italic()->render('then the docs'),
            $rows[1],
        );
        $this->assertStringContainsString('+2 more', $rows[3]);
        $this->assertNotEquals($theme->systemLabel, $theme->shellInfo, 'fixture: a steer row must not take the notice tone');

        $long = [\SugarCraft\Code\Chat\QueuedPrompt::new(str_repeat('wide ', 80))->withSteerId('st_9')];
        foreach ([1, 5, 12, 20, 40, 79] as $cols) {
            foreach (explode("\n", \SugarCraft\Code\Tui\Outbox::render($long, $cols, $theme)) as $row) {
                $this->assertLessThanOrEqual($cols, \SugarCraft\Core\Util\Width::string(\SugarCraft\Core\Util\Ansi::strip($row)), "an outbox row fits {$cols} columns");
            }
        }
        $this->assertSame('', \SugarCraft\Code\Tui\Outbox::render([], 80, $theme), 'nothing waiting draws nothing');
    }

    /** The frame paints the outbox right above the input while entries wait. */
    public function testTheFramePaintsTheOutboxAboveTheInput(): void
    {
        TuiRenderer::setSize(100, 30);
        $token = new CancellationSource();
        [$steered] = $this->busy($token, 'look at the fixtures')->update(new KeyMsg(KeyType::Enter));

        $frame = \SugarCraft\Core\Util\Ansi::strip(\SugarCraft\Code\Renderer::render($steered));
        $this->assertStringContainsString('↪ steering › look at the fixtures', $frame);
    }

    /**
     * Leftover of the paste fix: a one-line `# ` paste over 2 KB sent mid-turn
     * is stored expanded, so its release could not see the chip any more and
     * offered it as a quick-add note. The entry carries the flag; released,
     * it goes out as a turn.
     */
    public function testAQueuedPasteIsSentAsATurnNotOfferedAsANote(): void
    {
        $paste = '# Heading of a long pasted document ' . str_repeat('lorem ipsum ', 300);
        $this->assertGreaterThan(2048, \strlen($paste));
        $chat = (new Chat(
            history: [Message::user('go')],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
        ))->withSize(120, 20);
        [$pasted] = $chat->update(new \SugarCraft\Core\Msg\PasteMsg($paste));
        $this->assertNotSame($paste, $pasted->inputBuf, 'fixture: a paste this long sits under a chip');
        [$queued] = $pasted->update(new KeyMsg(KeyType::Enter));
        $this->assertTrue($queued->queuedEntries()[0]->fromPaste, 'the entry remembers it was a paste');

        $held = (new \ReflectionProperty(Chat::class, 'queuedPrompts'))->getValue($queued);
        [$next] = self::release((new Chat(history: [Message::user('go'), Message::assistant('done')], backend: new EchoBackend(), queuedPrompts: $held))->withSize(120, 20));
        $this->assertTrue($next->inFlight, 'released as a turn');
        $this->assertNull((new \ReflectionProperty(Chat::class, 'pendingQuickAdd'))->getValue($next), 'never offered as a note');
    }

    private function busy(CancellationSource $token, string $draft, ?\ArrayObject $liveToolEvents = null): Chat
    {
        return (new Chat(
            history: [Message::user('go')],
            backend: EngineBackend::new(new ScriptedProvider([]), 'm'),
            inFlight: true,
            generation: 1,
            inFlightCancellation: $token,
            inputBuf: $draft,
            liveToolEvents: $liveToolEvents,
        ))->withSize(120, 20);
    }

    /**
     * @param list<string>  $queue
     * @param list<Message> $history
     */
    private function settled(array $queue, array $history): Chat
    {
        return (new Chat(history: $history, backend: new EchoBackend(), queuedPrompts: $queue))->withSize(120, 20);
    }

    /** @return array{0: Chat, 1: mixed} */
    private static function release(Chat $chat): array
    {
        $method = new \ReflectionMethod(Chat::class, 'releaseQueuedPrompts');

        return $method->invoke(null, [$chat, null]);
    }
}

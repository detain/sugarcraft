<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Context\HarnessRow;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Events\SpendCapBreached;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Events\UsageUpdated;
use SugarCraft\Code\Host\Commands\CommandEffect;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Providers\ProviderFailureKind;
use SugarCraft\Code\Providers\WorkerFailureException;
use SugarCraft\Code\Role;
use SugarCraft\Code\Tools\ToolResult as EngineToolResult;
use SugarCraft\Code\Usage;

use function React\Promise\reject;
use function React\Promise\resolve;
use SugarCraft\Async\CancellationSource;

/**
 * The {@see \SugarCraft\Code\Backend} of a TUI attached to a running
 * `candy-code serve` (roadmap O-8a, Appendix O §4.9): a turn is the SERVER's
 * turn on the attached session, and what the Chat sees of it is the server's
 * event stream projected back onto the callbacks it would get from a local
 * engine turn.
 *
 * WHAT A TURN IS. {@see completeInteractive()} sends the history's last user
 * row as `session.send` (queued behind whatever another client is running, as
 * the server decides) and follows that turn's events by `turnId`:
 *
 *  - `assistant.delta` / `reasoning.delta` → `$onToken` / `$onReasoning`;
 *  - `tool.started` / `tool.finished` → {@see ToolStarted} / {@see ToolFinished};
 *  - `permission.requested` → {@see PermissionAsked}, whose {@see PendingAsk}
 *    answers with `permission.respond` — so the attached TUI's approval modal
 *    is one more client of the server's first-answer-wins question, and an
 *    answer given anywhere else settles it here as {@see PermissionResolved};
 *  - `subagent.*`, `spend_cap.breached` → their engine events;
 *  - `turn.step` / `usage.updated` → `$onStep`;
 *  - `assistant.completed` + `turn.completed` → the reply (an error or a
 *    cancellation on the server rejects).
 *
 * Esc-Esc ({@see CancellationSource::cancel()}) becomes a hard
 * `session.cancel`, a soft cancel the soft one; a steer is not taken — Chat
 * then sends it as the next prompt, which is where a server turn that could
 * not read it would put it too.
 *
 * WHAT IT REFUSES. A one-shot completion ({@see completeAsync()},
 * {@see complete()}) — a title, a summary, a commit message — has no method on
 * the wire: the server titles and compacts its own sessions. It rejects with
 * {@see ONE_SHOT_REFUSAL} rather than starting a turn the user never asked for.
 *
 * WHAT ELSE LANDS IN IT (C-SES-7.f). The class carries a second inbox beside
 * the turn it is running: a listener that lives as long as the backend
 * watches the attached session for turns it did NOT start — another client's —
 * and folds their `assistant.delta` streams by `turnId` so a foreign turn's
 * bytes can never interleave with this window's own; the rows a
 * `command.exec` reply carries queue beside it ({@see queueRemoteExec()}).
 * {@see \SugarCraft\Code\Chat} drains both through `RemoteFeedPumpMsg` ticks
 * (and directly on an exec answer); {@see drainRemoteFeed()} and
 * {@see takeRemoteResults()} are that drain.
 */
final class RemoteBackend implements InteractiveTurn, ObservesReasoning
{
    /** Why a one-shot completion is refused on an attached session. */
    public const ONE_SHOT_REFUSAL = 'this terminal is attached to a candy-code server: only turns run over the attachment, and the server titles and compacts its own sessions';

    /** How often a running turn checks for a soft cancel to pass on. */
    public const SOFT_CANCEL_POLL_SECONDS = 0.1;

    /** How often an attached window drains the foreign-turn feed (C-SES-7.f). */
    public const FEED_PUMP_SECONDS = 0.5;

    /**
     * How many user `message.created` rows the feed remembers while waiting
     * for the `turn.started` that names one. A foreign turn is announced by
     * messageId before that; sixty-four is headroom no honest server uses,
     * and the cap is what keeps a long-lived window from growing without
     * bound if announcements and starts ever drift apart.
     */
    public const FEED_PROMPTS_MAX = 64;

    /** The turn the CURRENT {@see runTurn()} owns, mirrored for the feed listener. */
    private ?string $feedOwnTurnId = null;

    /** Its queue id, likewise — the `turn.dequeued`/`sent` edge arms adoption. */
    private ?string $feedOwnQueueId = null;

    /** True between "the server took our queued prompt" and its `turn.started`. */
    private bool $feedOwnStartPending = false;

    /**
     * Foreign turns by `turnId` — the interleaving guard of C-SES-7.f: every
     * delta is keyed by the turn that produced it, so nothing of another
     * client's turn can ride into this window's running one.
     *
     * @var array<string, array{prompt: string, text: string, offset: int, reply: ?string, done: bool, error: ?string}>
     */
    private array $feedForeign = [];

    /** @var array<string, string> messageId => row content, see FEED_PROMPTS_MAX. */
    private array $feedPrompts = [];

    /**
     * `command.exec` answers rebuilt into {@see CommandResult}s, waiting for
     * the pump that applies them exactly like the local host-command path.
     *
     * @var list<CommandResult>
     */
    private array $feedResults = [];

    /** @var list<int> the Chat generations whose command has been answered ({@see execute()}) */
    private array $landedCommands = [];

    /** The turn a command of this window started, until {@see completeInteractive()} follows it. */
    private ?AdoptableTurn $adopted = null;

    /** @var PromiseInterface<mixed>|null settles when a move to another session is over; null when none is under way */
    private ?PromiseInterface $moving = null;

    private function __construct(
        private readonly RemoteSessionHost $host,
        private readonly LoopInterface $loop,
    ) {
        // C-SES-7.f: the foreign-turn watcher. The listener of a TURN rides
        // runTurn() and detaches with it; this one lives as long as the
        // backend, and its only job is to notice turns this window did not
        // start. This window's own events pass through here too, and the
        // turnId guards inside drop them: they are the per-turn listener's
        // business, and double-projecting them would duplicate rows.
        $host->onEvent(function (array $envelope): void {
            $this->observeForeignTurn($envelope);
        });
    }

    public static function new(RemoteSessionHost $host, ?LoopInterface $loop = null): self
    {
        return new self($host, $loop ?? Loop::get());
    }

    public function host(): RemoteSessionHost
    {
        return $this->host;
    }

    /**
     * Queue one `command.exec` answer (C-SES-7.f): the wire rows and the
     * effects the wire can replay. The pump applies it through the same
     * {@see \SugarCraft\Code\Chat::applyCommandResult()} the local
     * host-command path uses, so an executed `/compact` reads identically in
     * the window whether or not it ran there.
     *
     * A command the server queued behind a turn it is running (`admitted:
     * "queued"`, its mid-turn policy is Queue) carries no rows yet; it gets
     * the notice the keyboard writes when it queues one locally, naming
     * $typed, so the window does not answer the Enter with silence.
     *
     * @param array<string, mixed> $answer the `command.exec` result frame
     */
    public function queueRemoteExec(array $answer, string $typed = ''): void
    {
        $result = self::wireResult($answer);
        if (($answer['admitted'] ?? null) === 'queued') {
            $result = $result->withRows(Message::notice(\SugarCraft\Code\Host\TurnController::new()->commandQueuedNotice(
                \max(1, (int) ($answer['queuePosition'] ?? 1)),
                $typed,
            )));
        }
        $this->feedResults[] = $result;
    }

    /**
     * Run the server's command `/$name $args`, typed as $typed. What it did
     * waits in {@see takeRemoteResults()} when this resolves; a refusal waits
     * there as an error row, and the promise never rejects.
     *
     * A command that starts a turn (`/init`) starts it for this window: the
     * next {@see completeInteractive()} with its prompt follows that turn, and
     * gets its questions and its cancel, instead of sending the prompt again.
     *
     * One that holds the session for a workflow run (`/workflow run --wait`)
     * holds this window as well, by an effect that follows the run: $onQuestion
     * gets what its agents ask.
     *
     * $cancellation and $generation belong to the Chat turn the command
     * occupies; without them it ran beside another turn. Cancelled before the
     * answer, the command has still run, but the window stays where it is and
     * a turn or run it started is stopped.
     *
     * @param (\Closure(object): void)|null $onQuestion
     *
     * @return PromiseInterface<null>
     */
    public function execute(string $name, string $args, string $typed, ?CancellationSource $cancellation = null, ?int $generation = null, ?\Closure $onQuestion = null): PromiseInterface
    {
        $listener = AdoptableTurn::listen($this->host);
        $land = function () use ($generation): null {
            if ($generation !== null) {
                $this->landedCommands[] = $generation;
            }

            return null;
        };

        return $this->host->call(
            'command.exec',
            ['sessionId' => (string) $this->host->sessionId(), 'name' => $name] + ($args === '' ? [] : ['args' => $args]),
        )->then(
            fn (array $answer): PromiseInterface => $this->landRemoteExec($answer, $typed, $cancellation, $listener, $onQuestion),
            function (\Throwable $error) use ($listener, $typed, $name): null {
                $listener->take();
                $this->queueRemoteResult(CommandResult::errorReply(
                    $typed,
                    Lang::t('host.command.exec_failed', ['name' => $name, 'error' => $error->getMessage()]),
                ));

                return null;
            },
        )->then($land);
    }

    /**
     * {@see queueRemoteExec()}, after following what the command did: the
     * session it opened (`/branch`), where this window writes from now on, as a
     * local one does, or the turn it started. A server that will not open the
     * session leaves the window where it is, and a row says so.
     *
     * @param array<string, mixed> $answer the `command.exec` result frame
     * @param (\Closure(object): void)|null $onQuestion {@see execute()}
     *
     * @return PromiseInterface<null> never rejects
     */
    public function landRemoteExec(array $answer, string $typed, ?CancellationSource $cancellation = null, ?AdoptableTurn $listener = null, ?\Closure $onQuestion = null): PromiseInterface
    {
        $data = \is_array($answer['effectData'] ?? null) ? $answer['effectData'] : [];
        $cancelled = $cancellation?->isCancelled() === true;
        if (\is_array($answer['turn'] ?? null) && $listener !== null && $cancellation !== null) {
            $listener->admitted($answer['turn'], (string) ($data['prompt'] ?? ''));
            $this->adopt($listener);
            if ($cancelled) {
                $this->abandonAdopted();
                unset($answer['turn']);
            }
        } elseif ($listener !== null && $cancellation !== null && $onQuestion !== null && \in_array(CommandEffectKind::OccupyTurn->value, (array) ($answer['effects'] ?? []), true)) {
            $listener->asRun();
            $this->adopt($listener);
            if ($cancelled) {
                $this->abandonAdopted();
            } else {
                $this->queueRemoteResult(self::wireResult($answer)->withEffect(CommandEffect::occupyTurn(
                    fn (): PromiseInterface => $this->followRun($listener, $cancellation, $onQuestion),
                    $cancellation,
                )));

                return resolve(null);
            }
        } else {
            // Beside a running turn there is no slot to follow it in: it is
            // drawn like any turn this window did not start.
            unset($answer['turn']);
            $listener?->take();
        }

        $opened = !$cancelled && \in_array(CommandEffectKind::SwitchSession->value, (array) ($answer['effects'] ?? []), true)
            && \is_string($data['sessionId'] ?? null) ? $data['sessionId'] : '';
        if ($opened === '') {
            if ($cancelled) {
                unset($answer['effects']);
            }
            $this->queueRemoteExec($answer, $typed);

            return resolve(null);
        }

        return $this->moving = $this->host->follow($opened)->then(
            function () use ($answer, $typed): null {
                $this->moving = null;
                // What was heard of the session left behind is not this one's.
                $this->feedForeign = [];
                $this->feedPrompts = [];
                $this->queueRemoteExec($answer, $typed);

                return null;
            },
            function (\Throwable $error) use ($answer, $typed): null {
                $this->moving = null;
                unset($answer['effects']);
                $this->queueRemoteExec($answer, $typed);
                $this->queueRemoteResult(CommandResult::new()->withRows(Message::notice($error->getMessage())));

                return null;
            },
        );
    }

    /**
     * Follow the run $listener heard start until its report is here. A cancel
     * is passed on and the run still followed, since its report comes after it;
     * only its questions are no longer this window's.
     *
     * @param \Closure(object): void $onQuestion
     *
     * @return PromiseInterface<Message>
     */
    private function followRun(AdoptableTurn $listener, CancellationSource $cancellation, \Closure $onQuestion): PromiseInterface
    {
        if ($this->adopted === $listener) {
            $this->adopted = null;
        }

        return $this->runTurn($listener, '', false, null, $cancellation, $onQuestion, null, null);
    }

    /**
     * Treat the turn $listener was given as this window's from here on: its
     * events are kept for {@see completeInteractive()}, not drawn as another
     * client's.
     */
    private function adopt(AdoptableTurn $listener): void
    {
        $this->adopted?->take();
        $this->adopted = $listener;
        $turnId = $listener->turnId();
        $this->feedOwnTurnId = $turnId;
        $this->feedOwnQueueId = \is_string($listener->admission()['queueId'] ?? null) ? $listener->admission()['queueId'] : null;
        $this->feedOwnStartPending = $turnId === null && $this->feedOwnQueueId === null && !$listener->isRun();
        if ($turnId !== null) {
            unset($this->feedForeign[$turnId]);
        }
    }

    /** Stop the turn a command of this window started, which the window no longer wants. */
    public function abandonAdopted(): void
    {
        $turn = $this->adopted;
        if ($turn === null) {
            return;
        }
        $this->adopted = null;
        $turn->take();
        $this->feedOwnStartPending = false;
        if ($this->host->isOpen()) {
            $queueId = $turn->admission()['queueId'] ?? null;
            ($turn->turnId() === null && \is_string($queueId)
                ? $this->host->call('session.dequeue', ['sessionId' => (string) $this->host->sessionId(), 'queueId' => $queueId])
                : $this->host->cancel($turn->turnId()))->then(null, static function (): void {
                    // It was over already.
                });
        }
    }

    /**
     * The Chat generations whose command has been answered since the last call.
     *
     * @return list<int>
     */
    public function takeLandedCommands(): array
    {
        $landed = $this->landedCommands;
        $this->landedCommands = [];

        return $landed;
    }

    /**
     * Queue a pre-built result — the shape a dispatch refusal takes when the
     * window's own `command.exec` promise rejected: an echo plus the error
     * row, built by the caller while its context is still fresh.
     */
    public function queueRemoteResult(CommandResult $result): void
    {
        $this->feedResults[] = $result;
    }

    /**
     * Take everything queued by the two `queueRemote*` methods, oldest first.
     *
     * @return list<CommandResult>
     */
    public function takeRemoteResults(): array
    {
        $results = $this->feedResults;
        $this->feedResults = [];

        return $results;
    }

    /** Whether a pump tick would fold anything (keeps the subscription idle-cheap). */
    public function remoteFeedPending(): bool
    {
        if ($this->feedResults !== []) {
            return true;
        }
        foreach ($this->feedForeign as $entry) {
            if ($entry['done'] === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fold the foreign turns that have COMPLETED (C-SES-7.f): a user row for
     * the prompt the other client sent, then the reply as the server's
     * `assistant.completed` carried it (or as its deltas streamed it, when
     * the completed frame never came). A turn still running is left in the
     * inbox — folding a live turn row-by-row would put the window in exactly
     * the interleaving the design forbids, and it lands whole one `turn.completed` later.
     *
     * @return list<Message>
     */
    public function drainRemoteFeed(): array
    {
        $rows = [];
        foreach ($this->feedForeign as $turnId => $entry) {
            if ($entry['done'] !== true) {
                continue;
            }
            unset($this->feedForeign[$turnId]);
            if ($entry['error'] !== null) {
                // The server's own failure row: its transcript will show the
                // same to anyone who re-snapshots, this window just sees it
                // without re-attaching.
                $rows[] = Message::notice($entry['error']);

                continue;
            }
            if ($entry['prompt'] !== '') {
                $rows[] = Message::user($entry['prompt']);
            }
            $content = $entry['reply'] ?? $entry['text'];
            if ($content !== '') {
                $rows[] = Message::assistant($content);
            }
        }

        return $rows;
    }

    /**
     * The persistent listener's body (C-SES-7.f). See the constructor for
     * what it is for; the guards that drop this window's OWN events are the
     * law of the whole method — a delta that belongs to a turn runTurn() is
     * projecting is the per-turn listener's, twice-projected here it would
     * fold as foreign on top of the live render.
     */
    private function observeForeignTurn(array $envelope): void
    {
        $sessionId = $this->host->sessionId();
        if ($sessionId === null || ($envelope['sessionId'] ?? null) !== $sessionId) {
            return;
        }
        $type = (string) ($envelope['type'] ?? '');
        $data = \is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        $eventTurn = \is_string($envelope['turnId'] ?? null) ? $envelope['turnId'] : null;

        switch ($type) {
            case SessionEvent::MESSAGE_CREATED:
                // The prompt text a later `turn.started` will name by
                // messageId. Only the user-visible rows are announced this
                // way; ours pass through too and age out at the cap.
                if (($data['role'] ?? null) === 'user' && isset($data['messageId'], $data['content'])) {
                    $this->rememberForeignPrompt((string) $data['messageId'], (string) $data['content']);
                }

                return;

            case SessionEvent::TURN_DEQUEUED:
                // Our queued prompt became the turn this names, or, where it
                // names none, the one the next `turn.started` does (the same
                // edge runTurn()'s own admission logic reads).
                if ($this->feedOwnQueueId !== null
                    && ($data['queueId'] ?? null) === $this->feedOwnQueueId
                    && ($data['reason'] ?? 'sent') === 'sent'
                ) {
                    $this->feedOwnTurnId = $eventTurn;
                    $this->feedOwnStartPending = $eventTurn === null;
                    unset($this->feedForeign[$eventTurn ?? '']);
                }

                return;

            case SessionEvent::TURN_STARTED:
                if ($eventTurn === null || $eventTurn === $this->feedOwnTurnId) {
                    return;
                }
                if ($this->feedOwnStartPending && $this->feedOwnTurnId === null) {
                    $this->feedOwnTurnId = $eventTurn;
                    $this->feedOwnStartPending = false;
                    // Anything the window had been treating as foreign under
                    // this id is this window's own turn, started: drop it.
                    unset($this->feedForeign[$eventTurn]);

                    return;
                }
                $messageId = \is_string($data['messageId'] ?? null) ? $data['messageId'] : '';
                $this->feedForeign[$eventTurn] = [
                    'prompt' => $this->feedPrompts[$messageId] ?? '',
                    'text' => '',
                    'offset' => 0,
                    'reply' => null,
                    'done' => false,
                    'error' => null,
                ];
                unset($this->feedPrompts[$messageId]);

                return;

            default:
                if ($eventTurn === null || $eventTurn === $this->feedOwnTurnId
                    || !isset($this->feedForeign[$eventTurn])
                ) {
                    // Everything of our own turn, every session-level event,
                    // and every frame for a turn the window never saw start.
                    return;
                }
                if ($type === SessionEvent::ASSISTANT_DELTA) {
                    // The same offset-dedup law the per-turn projection
                    // enforces — a replayed chunk must not double-append.
                    $chunk = (string) ($data['text'] ?? '');
                    $entry = $this->feedForeign[$eventTurn];
                    $offset = \is_int($data['offset'] ?? null) ? $data['offset'] : $entry['offset'];
                    if ($chunk === '' || $offset < $entry['offset']) {
                        return;
                    }
                    $this->feedForeign[$eventTurn]['offset'] = $offset + \strlen($chunk);
                    $this->feedForeign[$eventTurn]['text'] .= $chunk;

                    return;
                }
                if ($type === SessionEvent::ASSISTANT_COMPLETED) {
                    // Canonical over streamed — the same precedence the
                    // settled reply of a turn takes in $handle.
                    $this->feedForeign[$eventTurn]['reply'] = (string) ($data['content'] ?? '');

                    return;
                }
                if ($type === SessionEvent::TURN_COMPLETED) {
                    $this->feedForeign[$eventTurn]['done'] = true;
                    if (($data['stopReason'] ?? null) === SessionEvent::STOP_ERROR) {
                        $this->feedForeign[$eventTurn]['error'] = \is_string($data['error'] ?? null) && $data['error'] !== ''
                            ? $data['error']
                            : 'the turn failed on the server';
                    }

                    return;
                }

                return; // the window folds a foreign turn's ROWS, not its tool traffic
        }
    }

    private function rememberForeignPrompt(string $messageId, string $content): void
    {
        if ($messageId === '' || isset($this->feedPrompts[$messageId])) {
            return;
        }
        if (\count($this->feedPrompts) >= self::FEED_PROMPTS_MAX) {
            unset($this->feedPrompts[\array_key_first($this->feedPrompts)]);
        }
        $this->feedPrompts[$messageId] = $content;
    }

    /**
     * Rebuild a `command.exec` answer into the shape the local path produces
     * (C-SES-7.f). The wire carries rows whole and effects only as KIND
     * strings, so the two payload-free kinds — clearing the transcript and
     * opening the title editor — are replayed here, and the two whose data
     * comes beside them in `effectData`: the move to another session, and the
     * prompt of a turn the command started; the rest
     * mutated the server's transcript, and the snapshot or the next durable
     * event carries their visible result.
     *
     * @param array<string, mixed> $answer
     */
    private static function wireResult(array $answer): CommandResult
    {
        $result = CommandResult::new();
        foreach ((array) ($answer['rows'] ?? []) as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $role = Role::tryFrom((string) ($row['role'] ?? ''));
            if ($role === null) {
                continue;
            }
            $content = (string) ($row['content'] ?? '');
            $message = match ($role) {
                Role::User => Message::user($content),
                Role::Assistant => Message::assistant($content),
                Role::System => Message::notice($content),
            };
            if (($row['uiOnly'] ?? false) === true) {
                $message = $message->withUiOnly();
            }
            $result = $result->withRows($message);
        }
        foreach ((array) ($answer['effects'] ?? []) as $effect) {
            $kind = \is_string($effect) ? CommandEffectKind::tryFrom($effect) : null;
            if ($kind === CommandEffectKind::ClearTranscript) {
                $result = $result->withEffect(CommandEffect::clearTranscript());
            } elseif ($kind === CommandEffectKind::OpenTitleEditor) {
                $result = $result->withEffect(CommandEffect::openTitleEditor());
            } elseif ($kind === CommandEffectKind::SwitchSession && \is_string($answer['effectData']['sessionId'] ?? null)) {
                $result = $result->withEffect(CommandEffect::switchSession($answer['effectData']['sessionId']));
            } elseif ($kind === CommandEffectKind::SubmitPrompt && isset($answer['turn']) && \is_string($answer['effectData']['prompt'] ?? null)) {
                $result = $result->withEffect(CommandEffect::submitPrompt($answer['effectData']['prompt']));
            }
        }

        return $result;
    }

    public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null, ?callable $onReasoning = null): Message
    {
        throw new \RuntimeException(self::ONE_SHOT_REFUSAL);
    }

    public function completeAsync(array $history, ?callable $onToken = null, ?CancellationSource $cancellation = null, ?callable $onEvent = null, ?callable $onReasoning = null): PromiseInterface
    {
        return reject(new \RuntimeException(self::ONE_SHOT_REFUSAL));
    }

    public function completeInteractive(array $history, ?callable $onToken = null, ?CancellationSource $cancellation = null, ?callable $onEvent = null, ?callable $onReasoning = null, ?callable $onStep = null): PromiseInterface
    {
        $text = null;
        $notice = false;
        for ($i = \count($history) - 1; $i >= 0; $i--) {
            if ($history[$i] instanceof Message && $history[$i]->role === Role::User) {
                $text = $history[$i]->content;
                $notice = HarnessRow::isNotice($history[$i]);
                break;
            }
        }
        if ($text === null || \trim($text) === '') {
            return reject(new \RuntimeException('there is no prompt to send to the server'));
        }
        if (!$this->host->isOpen()) {
            return reject(new \RuntimeException($this->host->closeReason() ?? 'not connected to the server'));
        }
        if ($cancellation?->isCancelled() === true) {
            return reject(new \RuntimeException('cancelled'));
        }
        if ($this->moving !== null) {
            // It would go to the session this window is leaving.
            return $this->moving->then(fn (): PromiseInterface => $this->completeInteractive($history, $onToken, $cancellation, $onEvent, $onReasoning, $onStep));
        }
        $adopted = $this->adopted;
        $this->adopted = null;
        if ($adopted !== null && $adopted->prompt() !== $text) {
            // Another prompt came first: that turn is drawn when it is over.
            $this->feedOwnTurnId = null;
            foreach ($adopted->take() as $envelope) {
                $this->observeForeignTurn($envelope);
            }
            $adopted = null;
        }

        return $this->runTurn(
            $adopted,
            $text,
            $notice,
            $onToken === null ? null : \Closure::fromCallable($onToken),
            $cancellation,
            $onEvent === null ? null : \Closure::fromCallable($onEvent),
            $onReasoning === null ? null : \Closure::fromCallable($onReasoning),
            $onStep === null ? null : \Closure::fromCallable($onStep),
        );
    }

    /**
     * Send $text and follow the turn it starts (or the one it is queued for)
     * to its end; $adopted is that turn when a command started it already, and
     * then nothing is sent. See the class doc-block for the projection.
     *
     * Events are BUFFERED until `session.send` answers: the server writes a
     * turn's first durable events before the answer that names it, so the
     * turn id is learnt after events that carry it may already be here.
     */
    private function runTurn(
        ?AdoptableTurn $adopted,
        string $text,
        bool $notice,
        ?\Closure $onToken,
        ?CancellationSource $cancellation,
        ?\Closure $onEvent,
        ?\Closure $onReasoning,
        ?\Closure $onStep,
    ): PromiseInterface {
        $host = $this->host;
        $loop = $this->loop;
        $sessionId = (string) $host->sessionId();
        $deferred = new Deferred();
        $run = $adopted?->isRun() === true ? new FollowedRun() : null;

        $settled = false;
        $admitted = false;
        $turnId = null;
        $queueId = null;
        $takeNextStart = false;
        /** @var list<array<string, mixed>> $buffer */
        $buffer = [];
        $offsets = ['text' => 0, 'reasoning' => 0];
        $reply = ['content' => null, 'reasoning' => null, 'usage' => null, 'lengthStopped' => false, 'stepsTruncated' => false];
        $streamed = '';
        /** @var array<string, PendingAsk> $asks */
        $asks = [];
        /** @var array<string, PermissionResolved> $answeredElsewhere */
        $answeredElsewhere = [];
        /** @var array<string, array<string, mixed>> $frames the questions as the server put them, to be put once more */
        $frames = [];
        /** @var (\Closure(array<string, mixed>): void)|null $put */
        $put = null;
        $cut = CutAnswers::new();
        $softSent = false;
        $detachEvents = null;
        $detachClose = null;
        $detachResume = null;
        $detachCancel = null;
        $softTimer = null;

        // C-SES-7.f: this turn's identity, mirrored to the backend for the
        // persistent foreign-turn listener. The listener cannot tell "our
        // turn, admitted three frames ago" from a stranger without it, and
        // the closures below are static — so they are bound to the
        // properties by reference, the only non-$this handle they share.
        $mirrorOwn = &$this->feedOwnTurnId;
        $mirrorQueue = &$this->feedOwnQueueId;
        $mirrorPending = &$this->feedOwnStartPending;
        $mirrorForeign = &$this->feedForeign;

        $cancelRequested = false;
        // Stop OUR turn, or take OUR prompt out of the queue — never the turn
        // another client is running. Before the admission names either, this
        // does nothing; the admission then calls it again.
        $withdraw = static function () use ($host, $run, &$turnId, &$queueId): void {
            if (!$host->isOpen()) {
                return;
            }
            if ($turnId !== null || $run !== null) {
                $host->cancel($turnId)->then(null, static function (): void {
                });
            } elseif ($queueId !== null) {
                $host->call('session.dequeue', ['sessionId' => (string) $host->sessionId(), 'queueId' => $queueId])->then(null, static function (): void {
                });
            }
        };

        $finish = static function (?Message $message, ?\Throwable $error) use (&$settled, &$detachEvents, &$detachClose, &$detachResume, &$detachCancel, &$softTimer, &$asks, &$mirrorOwn, &$mirrorQueue, &$mirrorPending, $loop, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;
            // C-SES-7.f: with the turn over, the feed listener goes back to
            // knowing nothing about which turn is ours — the next runTurn
            // names a new one, and until then every start it hears is
            // someone else's.
            $mirrorOwn = null;
            $mirrorQueue = null;
            $mirrorPending = false;
            foreach ([$detachEvents, $detachClose, $detachResume, $detachCancel] as $detach) {
                if ($detach instanceof \Closure) {
                    $detach();
                }
            }
            if ($softTimer instanceof TimerInterface) {
                $loop->cancelTimer($softTimer);
            }
            // A question still open when the turn is over has nobody left to
            // ask: its modal comes down as `cancelled`, and nothing is sent.
            foreach ($asks as $ask) {
                if (!$ask->isSettled()) {
                    $ask->cancel('the turn ended');
                }
            }
            if ($error !== null) {
                $deferred->reject($error);
            } else {
                $deferred->resolve($message);
            }
        };

        /** @var array<string, true> $stops the answers that end what asked */
        $stops = [];
        $settleAsk = static function (PermissionResolved $resolution) use ($host, $cancellation, &$stops, &$asks, &$answeredElsewhere, &$frames, &$put, $cut, $onEvent): void {
            $elsewhere = $answeredElsewhere[$resolution->askId] ?? null;
            $ask = $asks[$resolution->askId] ?? null;
            $key = \bin2hex(\random_bytes(12));
            if (!$resolution->cancelled && StopAtRefusal::holds($cancellation)) {
                $stops[$resolution->askId] = true;
                // From here on the server refuses what is not to be shown: a question
                // that still comes is of a closing stage, and its refusal ends only that.
                StopAtRefusal::lift($cancellation);
            }
            if ($elsewhere === null && $host->isReconnecting() && !$resolution->cancelled) {
                // Whether it still can count is known only once the server is back.
                $cut->owe($resolution, $key);
                $onEvent?->__invoke(LateAnswer::unsent($resolution, $ask->tool ?? ''));

                return;
            }
            if ($elsewhere !== null || !$host->isOpen()) {
                $onEvent?->__invoke($elsewhere ?? $resolution->withNotice(''));

                return;
            }
            // Cancelled here (the turn ended, the user walked away) is a
            // refusal there: the server's turn is still waiting on it.
            $sent = $host->answerPermission(
                $resolution->askId,
                $resolution->cancelled ? PermissionReply::Reject : ($resolution->reply ?? PermissionReply::Reject),
                $resolution->note,
                $resolution->scope,
                $resolution->byUser,
                $resolution->save,
                $resolution->pattern,
                $key,
                stop: isset($stops[$resolution->askId]),
            );
            if ($resolution->cancelled) {
                $sent->then(null, static function (): void {
                    // The turn is gone on both sides: nothing was decided.
                });
                $onEvent?->__invoke($resolution);

                return;
            }
            // Settled is what the server says it is: the first answer of any
            // client counts, and this one may not have been it.
            $sent->then(
                static function (array $result) use ($resolution, $ask, $onEvent): void {
                    $onEvent?->__invoke(LateAnswer::counted($resolution, $ask, $result));
                },
                static function (\Throwable $error) use ($resolution, $ask, $key, $onEvent, &$frames, &$put, $cut): void {
                    if (!$error instanceof RpcError) {
                        $cut->owe($resolution, $key);
                    }
                    $onEvent?->__invoke(LateAnswer::refused($resolution, $ask->tool ?? '', $error));
                    // Nothing was decided: the question is still open there, so it comes up here again.
                    if ($error instanceof RpcError && $error->kind === 'scope_refused' && isset($frames[$resolution->askId])) {
                        $put?->__invoke($frames[$resolution->askId]);
                    }
                },
            );
        };

        $put = static function (array $data) use ($run, $cancellation, &$asks, &$frames, $settleAsk, $onEvent): void {
            $ask = PendingAsk::fromFrame([...$data, 'suggestions' => $data['options'] ?? []], $settleAsk);
            if ($ask === null) {
                return;
            }
            $frames[$ask->askId] = $data;
            $asks[$ask->askId] = $ask->keepOnServer();
            if ($onEvent === null) {
                $ask->reply(PermissionReply::Reject, 'no approver is attached to this terminal');

                return;
            }
            if ($run !== null && $cancellation?->isCancelled() === true) {
                // The window is free again, and a closing stage still asks: refused
                // at once, as a run of this process is, or the session would wait.
                $ask->reply(PermissionReply::Reject, 'the turn this question belonged to was abandoned');

                return;
            }
            $onEvent(new PermissionAsked($ask));
        };

        // Back after a cut. A question that is still open is put again; one
        // that is closed is asked about with the very answer that was cut off,
        // which the server recognizes and does not act on a second time.
        $reconcile = static function (array $open, bool $reset) use ($host, $run, $finish, &$stops, &$asks, &$answeredElsewhere, $cut, $put, $onEvent): void {
            $open = \array_column($open, null, 'askId');
            foreach ($cut->take() as $askId => [$given, $key]) {
                $tool = $asks[$askId]->tool ?? '';
                if (isset($open[$askId])) {
                    $onEvent?->__invoke(LateAnswer::lost($given, $tool));
                    $put($open[$askId]);

                    continue;
                }
                $host->answerPermission($askId, $given->reply ?? PermissionReply::Reject, $given->note, $given->scope, $given->byUser, $given->save, $given->pattern, $key, isset($stops[$askId]))->then(
                    static function (array $result) use ($given, $tool, &$asks, $onEvent): void {
                        $onEvent?->__invoke(LateAnswer::arrived(LateAnswer::counted($given, $asks[$given->askId] ?? null, $result), $tool));
                    },
                    static function (\Throwable $error) use ($given, $key, $tool, $cut, $onEvent): void {
                        if (!$error instanceof RpcError) {
                            $cut->owe($given, $key); // cut once more: asked again after that

                            return;
                        }
                        $onEvent?->__invoke(LateAnswer::closed($given, $tool, $error, $cut->settlementOf($given->askId)));
                    },
                );
            }
            if (!$reset) {
                return; // the replay that follows says what else happened
            }
            foreach ($asks as $askId => $ask) {
                if (!$ask->isSettled() && !isset($open[$askId])) {
                    $answeredElsewhere[$askId] = LateAnswer::closedUnseen($askId, $ask->tool);
                    $ask->cancel();
                }
            }
            foreach ($cut->isTurnRunning() ? \array_diff_key($open, $asks) : [] as $data) {
                $put($data);
            }
            if ($run?->endedUnheard($host->snapshot(), $host->history()) === true) {
                $finish($run->report(), null);
            }
        };

        $handle = static function (array $envelope) use (
            &$turnId,
            &$queueId,
            &$takeNextStart,
            &$offsets,
            &$reply,
            &$streamed,
            &$asks,
            &$answeredElsewhere,
            $cut,
            &$mirrorOwn,
            &$mirrorPending,
            &$mirrorForeign,
            $finish,
            $put,
            $onToken,
            $onReasoning,
            $onEvent,
            $onStep,
            $cancellation,
            $run,
        ): void {
            $type = (string) ($envelope['type'] ?? '');
            $data = \is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
            $eventTurn = \is_string($envelope['turnId'] ?? null) ? $envelope['turnId'] : null;

            if ($type === SessionEvent::PERMISSION_RESOLVED) {
                $cut->heard((string) ($data['askId'] ?? ''), $data);
            }

            if ($run !== null) {
                // It has no turn id, and no turn runs beside it.
                if ($run->hear($type, $data)) {
                    $finish($run->report(), null);

                    return;
                }
                if (!$run->isAbout($type)) {
                    return;
                }
            } elseif ($turnId === null) {
                // Which turn is ours, when the admission did not say.
                if ($type === SessionEvent::TURN_DEQUEUED && $queueId !== null && ($data['queueId'] ?? null) === $queueId) {
                    if (($data['reason'] ?? 'sent') !== 'sent') {
                        $finish(null, new \RuntimeException('the queued prompt was removed on the server before it ran'));

                        return;
                    }
                    if ($eventTurn === null) {
                        $takeNextStart = true;
                        $mirrorPending = true;

                        return;
                    }
                    // Said after the turn's own `turn.started`, and names it.
                    $turnId = $eventTurn;
                    $mirrorOwn = $eventTurn;
                    unset($mirrorForeign[$eventTurn]);

                    return;
                }
                if ($type === SessionEvent::TURN_STARTED && $takeNextStart && $eventTurn !== null) {
                    $turnId = $eventTurn;
                    $takeNextStart = false;
                    $mirrorOwn = $eventTurn;
                    $mirrorPending = false;
                    unset($mirrorForeign[$eventTurn]);
                }

                return;
            }
            if ($eventTurn !== $turnId) {
                return;
            }
            $cut->turnRuns();

            switch ($type) {
                case SessionEvent::ASSISTANT_DELTA:
                case SessionEvent::REASONING_DELTA:
                    $key = $type === SessionEvent::ASSISTANT_DELTA ? 'text' : 'reasoning';
                    $chunk = (string) ($data['text'] ?? '');
                    $offset = \is_int($data['offset'] ?? null) ? $data['offset'] : $offsets[$key];
                    if ($chunk === '' || $offset < $offsets[$key]) {
                        return; // a repeat: these bytes were already shown
                    }
                    $offsets[$key] = $offset + \strlen($chunk);
                    if ($key === 'text') {
                        $streamed .= $chunk;
                        $onToken?->__invoke($chunk);
                    } else {
                        $onReasoning?->__invoke($chunk);
                    }

                    return;

                case SessionEvent::TOOL_STARTED:
                    $onEvent?->__invoke(new ToolStarted(
                        (string) ($data['toolCallId'] ?? ''),
                        (string) ($data['name'] ?? ''),
                        \is_array($data['arguments'] ?? null) ? $data['arguments'] : [],
                    ));

                    return;

                case SessionEvent::TOOL_FINISHED:
                    $callId = (string) ($data['toolCallId'] ?? '');
                    $denial = null;
                    if (\is_array($data['denial'] ?? null)) {
                        foreach (DenialKind::cases() as $case) {
                            if ($case->name === ($data['denial']['kind'] ?? null)) {
                                $denial = $case;
                            }
                        }
                    }
                    $onEvent?->__invoke(new ToolFinished($callId, (string) ($data['name'] ?? ''), new EngineToolResult(
                        toolCallId: $callId,
                        content: (string) ($data['content'] ?? ''),
                        isError: ($data['isError'] ?? false) === true,
                        durationMs: \is_int($data['durationMs'] ?? null) ? $data['durationMs'] : null,
                        diff: \is_string($data['diff'] ?? null) ? $data['diff'] : null,
                        denial: $denial,
                    )));

                    return;

                case SessionEvent::PERMISSION_REQUESTED:
                    if (!isset($asks[(string) ($data['askId'] ?? '')])) {
                        $put->__invoke($data);
                    }

                    return;

                case SessionEvent::PERMISSION_RESOLVED:
                    $askId = (string) ($data['askId'] ?? '');
                    $ask = $asks[$askId] ?? null;
                    if ($ask === null || $ask->isSettled()) {
                        return;
                    }
                    // Answered by another client (or timed out on the
                    // server): settled here as it was there, sending nothing.
                    $settled = LateAnswer::settlement($askId, $ask->tool, $data);
                    $answeredElsewhere[$askId] = $settled;
                    if ($settled->reply === null) {
                        $ask->cancel($settled->note);
                    } else {
                        $ask->reply($settled->reply, $settled->note, $settled->scope, $settled->byUser);
                    }

                    return;

                case SessionEvent::SUBAGENT_STARTED:
                case SessionEvent::SUBAGENT_PROGRESS:
                case SessionEvent::SUBAGENT_FINISHED:
                    $activity = SubAgentActivity::fromArray($data);
                    if ($activity !== null) {
                        $onEvent?->__invoke($activity);
                    }

                    return;

                case SessionEvent::SPEND_CAP_BREACHED:
                    $onEvent?->__invoke(new SpendCapBreached((int) ($data['calls'] ?? 0), (float) ($data['spent'] ?? 0.0), (float) ($data['cap'] ?? 0.0), (bool) ($data['unpriced'] ?? false)));

                    return;

                case SessionEvent::TURN_STEP:
                    $step = StepStarted::fromArray($data);
                    if ($step !== null) {
                        $onStep?->__invoke($step);
                    }

                    return;

                case SessionEvent::USAGE_UPDATED:
                    $usage = UsageUpdated::fromArray($data);
                    if ($usage !== null) {
                        $onStep?->__invoke($usage);
                    }

                    return;

                case SessionEvent::ASSISTANT_COMPLETED:
                    $reply = [
                        'content' => (string) ($data['content'] ?? ''),
                        'reasoning' => \is_string($data['reasoning'] ?? null) ? $data['reasoning'] : null,
                        'usage' => Usage::fromArray($data['usage'] ?? null),
                        'lengthStopped' => ($data['lengthStopped'] ?? false) === true,
                        'stepsTruncated' => ($data['stepsTruncated'] ?? false) === true,
                    ];

                    return;

                case SessionEvent::TURN_COMPLETED:
                    $stop = (string) ($data['stopReason'] ?? SessionEvent::STOP_END_TURN);
                    if ($stop === SessionEvent::STOP_ERROR) {
                        $finish(null, new WorkerFailureException(
                            \is_string($data['error'] ?? null) && $data['error'] !== '' ? $data['error'] : 'the turn failed on the server',
                            \is_string($data['errorKind'] ?? null) ? ProviderFailureKind::tryFrom($data['errorKind']) : null,
                        ));

                        return;
                    }
                    if ($stop === SessionEvent::STOP_CANCELLED && ($reply['content'] === null || $cancellation?->isCancelled() === true)) {
                        $finish(null, new \RuntimeException($cancellation?->isCancelled() === true ? 'cancelled' : 'the turn was cancelled on the server'));

                        return;
                    }
                    $message = Message::assistant($reply['content'] ?? $streamed, reasoning: $reply['reasoning'])
                        ->withUsage($reply['usage'])
                        ->withLengthStopped($reply['lengthStopped'])
                        ->withStepsTruncated($reply['stepsTruncated']);
                    $finish($message, null);

                    return;
            }
        };

        // Heard from now on: anything that arrives before the admission names
        // the turn waits in $buffer.
        $detachEvents = $host->onEvent(static function (array $envelope) use ($sessionId, &$admitted, &$buffer, $handle): void {
            if (($envelope['sessionId'] ?? null) !== $sessionId) {
                return;
            }
            if (!$admitted) {
                $buffer[] = $envelope;

                return;
            }
            $handle($envelope);
        });
        $detachClose = $host->onClose(static function (string $reason) use ($finish): void {
            $finish(null, new \RuntimeException('lost the server: ' . $reason));
        });

        $detachResume = $host->onResumed($reconcile);

        if ($cancellation !== null) {
            // onCancel() hands back a Subscription; wrapping it as a closure
            // here keeps every detach handle one uniform shape for $finish.
            $cancelSubscription = $cancellation->onCancel(static function () use ($withdraw, &$cancelRequested, $finish, $run, &$asks): void {
                $cancelRequested = true;
                $withdraw();
                if ($run !== null) {
                    foreach ($asks as $ask) {
                        if (!$ask->isSettled()) {
                            $ask->cancel('the run was cancelled');
                        }
                    }

                    return;
                }
                $finish(null, new \RuntimeException('cancelled'));
            });
            $detachCancel = static function () use ($cancelSubscription): void {
                $cancelSubscription->unsubscribe();
            };
            $softTimer = $loop->addPeriodicTimer(self::SOFT_CANCEL_POLL_SECONDS, static function () use ($cancellation, $host, $run, &$turnId, &$softSent, &$softTimer, $loop): void {
                if ($softSent || !$cancellation->isSoftCancelled() || $cancellation->isCancelled() || ($turnId === null && $run === null)) {
                    return;
                }
                $softSent = true;
                if ($softTimer instanceof TimerInterface) {
                    $loop->cancelTimer($softTimer);
                }
                $host->cancel($turnId, 'soft')->then(null, static function (): void {
                });
            });
        }

        $admit = static function (array $admission) use (&$admitted, &$buffer, &$turnId, &$queueId, &$takeNextStart, &$settled, &$cancelRequested, &$mirrorOwn, &$mirrorQueue, &$mirrorPending, &$mirrorForeign, $withdraw, $handle, $finish, $run): void {
            if ($settled) {
                // Cancelled before the server said what it did with the
                // prompt: undo exactly that, now that it is known.
                if ($cancelRequested) {
                    $turnId = \is_string($admission['turnId'] ?? null) ? $admission['turnId'] : null;
                    $queueId = \is_string($admission['queueId'] ?? null) ? $admission['queueId'] : null;
                    $withdraw();
                }

                return;
            }
            switch ($run === null ? $admission['admitted'] ?? null : 'run') {
                case 'run':
                    break;
                case 'started':
                    $turnId = \is_string($admission['turnId'] ?? null) ? $admission['turnId'] : null;
                    $takeNextStart = $turnId === null;
                    break;
                case 'queued':
                    $queueId = \is_string($admission['queueId'] ?? null) ? $admission['queueId'] : null;
                    $takeNextStart = $queueId === null;
                    break;
                case 'pending':
                    $takeNextStart = true;
                    break;
                default:
                    $finish(null, new \RuntimeException(\sprintf('the server did not run the prompt (%s)', (string) ($admission['admitted'] ?? 'no admission'))));

                    return;
            }
            // C-SES-7.f: tell the persistent feed listener what the
            // admission decided, so it stops treating this window's own
            // turn as foreign — including any frames it filed as a
            // stranger's before the admission named the turn id.
            $mirrorOwn = $turnId;
            $mirrorQueue = $queueId;
            $mirrorPending = $takeNextStart;
            if ($turnId !== null) {
                unset($mirrorForeign[$turnId]);
            }
            $admitted = true;
            $held = $buffer;
            $buffer = [];
            foreach ($held as $envelope) {
                $handle($envelope);
            }
        };
        if ($adopted !== null) {
            $buffer = $adopted->take();
            $admit($adopted->admission());

            return $deferred->promise();
        }

        $host->submit($text, notice: $notice)->then(
            $admit,
            static function (\Throwable $e) use ($finish): void {
                $finish(null, new \RuntimeException('the server refused the prompt: ' . $e->getMessage(), 0, $e));
            },
        );

        return $deferred->promise();
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Server\ErrorLog;
use SugarCraft\McpClient\Protocol\JsonRpc;

/**
 * One open session's events, fanned out to the clients subscribed to it
 * (roadmap O-3b, Appendix O §6.4–§6.8).
 *
 * ONE LISTENER PER HOST. The feed hears the host ({@see SessionHost::onEvent()})
 * once, however many clients follow it, and hands each subscriber its copy
 * through that client's {@see \SugarCraft\Code\Server\Ws\Outbox} — so the
 * turn never waits on a socket. A durable event reached the log before the
 * feed heard it (the runner logs first), which is what makes replay exact.
 *
 * SUBSCRIBE BEFORE SNAPSHOT (§6.8). {@see subscribe()} registers the client
 * FIRST and buffers what it hears while the client is caught up — from a
 * snapshot, or by paging the log up to the seq it was given, a page per loop
 * tick — then flushes the buffer, skipping any seq already sent, and goes
 * live. Nothing is missed in the gap and nothing arrives twice.
 *
 * WHAT ONLY A DRIVER KNOWS is announced here, through the host's own
 * log-then-broadcast path ({@see SessionHost::announce()}): the session's
 * status (`idle` / `busy` / `waiting_permission`) and a queued prompt's
 * leaving (`turn.dequeued`). What the HOST itself knows it says for itself, at
 * the admission that decided it — a prompt held behind the running turn
 * (`turn.queued`, with the queue id minted there) and a steer handed to the
 * running turn (`turn.steered`) — so the terminal's own keyboard is never
 * quieter than a client's `session.send` (ccweb-parity-002). This feed's queue
 * map is DERIVED from those frames: the feed is a follower of them like any
 * other, and the id is what pairs a leaving with the prompt that went. A
 * derived event is announced only after the event that caused it reached every
 * subscriber, so the order a client sees is the order of cause and effect.
 *
 * Also here: the per-question answer timeout (`server.askTimeoutSeconds`),
 * a delta's `partId` / `offset` (so a client can spot a dropped one), the
 * narration tail, and the live sub-agent tree (`agents.subtree`) — a bounded
 * window: finished runs retire and the cap trims the rest, with the snapshot
 * naming how many trimmed rows are still unfinished (a late terminal beat
 * retracts its row from that count).
 *
 * NARRATION (Appendix O §6.9, roadmap O-6a). A subscriber hears an
 * `assistant.narration` tail at most every 2 s instead of the deltas when it
 * subscribed with `mode: "narration"`, when it said (`client.viewing` with
 * `narrate`) that the session is a glanced-at pane rather than the one in
 * front, or when its outbox is past the soft watermark and the session is not
 * in front. The tail names the byte `offset` it starts at, so a pane brought
 * to the front is handed the tail at once ({@see catchUp()}) and the deltas
 * that follow continue it without a gap.
 *
 * EVERY EVENT IS ALSO OFFERED TO THE SERVER ($onHeard), which turns the few
 * that matter beyond the session's own followers — a question put, a
 * question settled, a status change — into server-scope events every client
 * hears at once (the cross-session approvals drawer, the sidebar).
 *
 * MUTABLE ON PURPOSE: the live state of one session's fan-out.
 */
final class SessionFeed
{
    /** Appendix O §6.9: at most this many subscribers per session. */
    public const MAX_SUBSCRIBERS = 50;

    /** Appendix O §6.9: a narration subscription hears the tail at most this often. */
    public const NARRATION_INTERVAL_SECONDS = 2.0;

    /** Appendix O §6.9: the narration tail's size. */
    public const NARRATION_TAIL_BYTES = 4096;

    public const MODE_FULL = 'full';
    public const MODE_NARRATION = 'narration';

    public const STATUS_IDLE = 'idle';
    public const STATUS_BUSY = 'busy';
    public const STATUS_WAITING = 'waiting_permission';

    private const DELTA_TYPES = [SessionEvent::ASSISTANT_DELTA, SessionEvent::REASONING_DELTA];

    /**
     * @var array<string, array{client: Client, mode: string, live: bool, buffer: list<EventEnvelope>, bytes: int, lastSent: int, stale: bool}>
     */
    private array $subscribers = [];

    private ?\Closure $detach = null;

    private string $status;

    /**
     * The prompts this feed has heard `turn.queued` for, keyed by queue id in
     * the order they arrived. Derived from the frames, never minted here: the
     * host's admission issues them (ccweb-parity-002), so this is what a
     * follower holds however the session's prompts were admitted.
     *
     * @var array<string, string> queue id => the text it was queued with
     */
    private array $queue = [];

    /** @var array<string, TimerInterface> */
    private array $askTimers = [];

    /**
     * The live sub-agent tree, keyed by run id.
     *
     * A row retires when its terminal beat arrives; runs that never report
     * one (a worker lost to a crash) are bounded by {@see MAX_SUBAGENT_ROWS}.
     * The Agents tab does not read this map — {@see AgentsMethods} folds the
     * durable started/finished pair from the log itself — so retiring a row
     * here costs a client nothing it could not still learn.
     *
     * @var array<string, array<string, mixed>> sub-agent id => its latest activity
     */
    private array $subagents = [];

    /**
     * Live rows the cap evicted that have not since reported a terminal
     * beat; a snapshot names them once the cap fires. A late finish
     * retracts its row (ccweb-parity-010), so `subagentsDropped` reads as
     * "still unfinished", not "ever trimmed".
     */
    private int $subagentsDropped = 0;

    /**
     * The ids counted by {@see $subagentsDropped}: a terminal beat for one
     * of these proves the run finished after its row was trimmed, so the
     * eviction was not a loss after all and the ghost count retracts.
     * Bounded by the tree's own cap — an id forgotten here stays counted.
     *
     * @var array<string, true>
     */
    private array $subagentsEvicted = [];

    /** A run's identity fields a later beat leaves empty, kept from an earlier one. */
    private const SUBAGENT_STICKY_FIELDS = ['task', 'description', 'name', 'parentCallId', 'model'];

    /**
     * CWPD-2: the ceiling on live rows the tree keeps. Every row rides every
     * snapshot, so runs that never report a terminal beat would otherwise
     * grow the snapshot until `Dispatcher::answer()` refuses it as too
     * large — a session permanently unopenable. Trimmed in first-seen order.
     */
    private const MAX_SUBAGENT_ROWS = 256;

    /**
     * CWPD-8: how many envelopes a subscriber may accumulate while its
     * catch-up is still in flight. Past this the client is too slow to ever
     * catch up honestly — it is sent a `server.overflow` naming the drop
     * (the Gateway outbox watermark and the dispatcher's pending-notice
     * overflow use the same shape), the subscription is marked stale, and
     * it ends when catch-up completes. A resubscribe (fresh snapshot) is the
     * only way back; no gap repair is attempted, by design.
     */
    private const MAX_PRELIVE_BUFFER = 2048;

    /**
     * The same ceiling in bytes: a count cap alone lets 2048 fat frames (a
     * tool result is up to megabytes) pin gigabytes per stalled subscriber.
     * Whichever cap trips first marks the subscriber stale. Sized to the
     * Gateway outbox's soft watermark — the house per-client budget.
     */
    public const MAX_PRELIVE_BYTES = 1_048_576;

    /** @var array<string, int> delta type => bytes streamed into the current part */
    private array $offsets = [];

    private string $narrationTail = '';

    private ?string $narrationTurnId = null;

    private float $narratedAt = 0.0;

    private bool $hearing = false;

    /** @var list<SessionEvent> events heard while one was being handled */
    private array $deferred = [];

    /**
     * @param (\Closure(SessionEvent): void)|null $onHeard
     * @param (\Closure(string): void)|null $log told a fan-out fault that was swallowed to keep the listener
     */
    private function __construct(
        private readonly SessionHost $host,
        private readonly LoopInterface $loop,
        private readonly float $askTimeoutSeconds,
        private readonly \Closure $clock,
        private readonly ?\Closure $onHeard,
        private readonly ?\Closure $log = null,
    ) {
        $this->status = $host->isBusy() ? self::STATUS_BUSY : self::STATUS_IDLE;
    }

    /**
     * A feed over $host, listening from now on.
     *
     * @param float $askTimeoutSeconds 0 waits for an answer forever (§6.7)
     * @param (\Closure(): float)|null $clock
     * @param (\Closure(SessionEvent): void)|null $onHeard told every event once its subscribers have it
     * @param (\Closure(string): void)|null $log sink for swallowed fan-out faults (§6.4; silence would hide a broken feed)
     */
    public static function attach(SessionHost $host, LoopInterface $loop, float $askTimeoutSeconds = 0.0, ?\Closure $clock = null, ?\Closure $onHeard = null, ?\Closure $log = null): self
    {
        $feed = new self($host, $loop, \max(0.0, $askTimeoutSeconds), $clock ?? static fn (): float => \microtime(true), $onHeard, $log);
        $feed->detach = $host->onEvent($feed->hear(...));

        return $feed;
    }

    public function host(): SessionHost
    {
        return $this->host;
    }

    public function sessionId(): string
    {
        return $this->host->sessionId();
    }

    /** The session's status as last announced. */
    public function status(): string
    {
        return $this->status;
    }

    /** Stop listening; every subscriber is dropped. */
    public function detach(): void
    {
        if ($this->detach !== null) {
            ($this->detach)();
            $this->detach = null;
        }
        foreach ($this->askTimers as $timer) {
            $this->loop->cancelTimer($timer);
        }
        $this->askTimers = [];
        $this->subscribers = [];
    }

    public function isSubscribed(Client $client): bool
    {
        return isset($this->subscribers[$client->id()]);
    }

    public function subscriberCount(): int
    {
        return \count($this->subscribers);
    }

    /** Whether $client follows this session and hears it as narration right now. */
    public function isNarratedFor(Client $client): bool
    {
        return isset($this->subscribers[$client->id()]) && $this->narrates($client->id());
    }

    /**
     * Hand $client the reply streamed so far — its tail, at the byte offset it
     * starts — now, unthrottled. Called when a pane comes to the front: the
     * deltas that follow continue exactly where the tail ends.
     *
     * @return bool whether there was anything to hand
     */
    public function catchUp(Client $client): bool
    {
        $subscriber = $this->subscribers[$client->id()] ?? null;
        $envelope = $this->narration();
        if ($subscriber === null || !$subscriber['live'] || $envelope === null) {
            return false;
        }
        // ccweb-parity-011: the tail rides the durable lane, not the shed-able
        // ephemeral one — an overflowing outbox drops ephemerals outright, so a
        // pane brought to the front on a congested socket would get no tail and
        // open a mid-part gap the docblock above promises it never does. One
        // frame of at most NARRATION_TAIL_BYTES per foreground flip: bounded by
        // construction, and a genuinely saturated socket takes the 1013 close
        // (Outbox's header) rather than the delivery lying silently.
        $client->emit($envelope, mustArrive: true);

        return true;
    }

    /**
     * Subscribe $client (Appendix O §6.8) and say how it catches up: from
     * the events after $afterSeq (`{fromSeq, throughSeq}`, then the replay
     * pages and the live stream), or — with no cursor, or one the log can no
     * longer serve — from a snapshot (`{reset: true, snapshot, throughSeq}`).
     * Either way the questions still open ride along (`pendingAsks`), so a
     * client that reconnects mid-question can answer it whatever its cursor.
     * $snapshotLimit pages the reset snapshot to its newest rows (ISS-058);
     * the meta it adds says how the client fetches the rest.
     *
     * @return array<string, mixed>
     *
     * @throws RpcError busy, when the session already has its maximum of subscribers
     */
    public function subscribe(Client $client, ?int $afterSeq, string $mode = self::MODE_FULL, ?int $snapshotLimit = null): array
    {
        if (!isset($this->subscribers[$client->id()]) && \count($this->subscribers) >= self::MAX_SUBSCRIBERS) {
            throw RpcError::of(ErrorCode::Busy, \sprintf('session %s already has %d subscribers', $this->sessionId(), self::MAX_SUBSCRIBERS), 'too_many_subscribers');
        }

        // Registered before anything is read: what happens from here on is
        // buffered, and flushed after the catch-up.
        $this->subscribers[$client->id()] = ['client' => $client, 'mode' => $mode, 'live' => false, 'buffer' => [], 'bytes' => 0, 'lastSent' => 0, 'stale' => false];

        $log = $this->host->events();
        $through = $log?->latestSeq($this->sessionId()) ?? 0;
        $pending = \array_map(self::askSummary(...), $this->host->pendingAsks());

        if ($afterSeq === null || $log === null || !$log->isReplayable($this->sessionId(), $afterSeq)) {
            $this->subscribers[$client->id()]['lastSent'] = $through;
            $this->loop->futureTick(fn () => $this->goLive($client->id()));

            return ['reset' => true, 'snapshot' => $this->snapshot($snapshotLimit), 'throughSeq' => $through, 'pendingAsks' => $pending];
        }

        $this->subscribers[$client->id()]['lastSent'] = $afterSeq;
        $this->loop->futureTick(fn () => $this->replayPage($client->id(), $afterSeq, $through));

        return ['fromSeq' => $afterSeq + 1, 'throughSeq' => $through, 'pendingAsks' => $pending];
    }

    public function unsubscribe(Client $client): bool
    {
        if (!isset($this->subscribers[$client->id()])) {
            return false;
        }
        unset($this->subscribers[$client->id()]);

        return true;
    }

    /**
     * What a client needs to draw the session from nothing: the host's
     * snapshot plus the facts the protocol keeps (§6.8 "snapshot contents").
     * $limit/$beforeIndex page the `messages` window (ISS-058,
     * {@see SessionSnapshot::pagedArray()}); null answers the whole transcript.
     *
     * @return array<string, mixed>
     */
    public function snapshot(?int $limit = null, ?int $beforeIndex = null): array
    {
        $snapshot = $this->host->snapshot()->pagedArray($limit, $beforeIndex);
        $snapshot['status'] = $this->status;
        $snapshot['permissionMode'] = $this->host->permissionMode()?->value;
        $snapshot['pendingAsks'] = \array_map(self::askSummary(...), $this->host->pendingAsks());
        $snapshot['queue'] = $this->queueEntries();
        $snapshot['subagents'] = \array_values($this->subagents);
        if ($this->subagentsDropped > 0) {
            // Named only while a trimmed row is still unfinished: an
            // untrimmed (or fully retracted) snapshot stays byte-identical
            // to the one every client holds today.
            $snapshot['subagentsDropped'] = $this->subagentsDropped;
        }

        return $snapshot;
    }

    /**
     * The prompts waiting behind the running turn, each with its id.
     *
     * @return list<array{queueId: string, text: string, position: int}>
     */
    public function queueEntries(): array
    {
        $this->reconcileQueue();
        $entries = [];
        $position = 0;
        foreach ($this->queue as $queueId => $text) {
            $entries[] = ['queueId' => (string) $queueId, 'text' => $text, 'position' => ++$position];
        }

        return $entries;
    }

    /**
     * Take the queued prompt $queueId out of the queue.
     *
     * @return bool false when no queued prompt has that id
     */
    public function dequeue(string $queueId): bool
    {
        $this->reconcileQueue();
        if (!isset($this->queue[$queueId])) {
            return false;
        }
        // Paired by id: the host's queue is the only thing that can say WHICH
        // of two identical prompts this entry is, and the raw offset of that
        // id's own entry is where removeQueued reaches it. Never an offset
        // into queueIds(): that list drops the coalesced announcements, so its
        // index points at a different entry whenever one of those waits ahead
        // (ccweb-parity-002).
        $at = $this->host->queueIndexOf($queueId);
        if ($at === null) {
            // Nothing in the host's queue is this id: say so and touch nothing,
            // rather than answer `dequeued: true` for a prompt still waiting.
            return false;
        }
        $this->host->removeQueued($at);
        $this->reconcileQueue('removed');

        return true;
    }

    /**
     * The live sub-agent tree: the latest activity of every delegated run
     * this feed has heard of.
     *
     * @return list<array<string, mixed>>
     */
    public function subagents(): array
    {
        return \array_values($this->subagents);
    }

    /** Evicted rows still unfinished; 0 while the cap never fired or every eviction has since finished. */
    public function subagentsDropped(): int
    {
        return $this->subagentsDropped;
    }

    /**
     * A question in the shape `permission.requested` carries it.
     *
     * @return array<string, mixed>
     */
    public static function askSummary(PendingAsk $ask): array
    {
        $choices = $ask->choices();

        return [
            'askId' => $ask->askId,
            'toolCallId' => $ask->toolCallId,
            'tool' => $ask->tool,
            'arguments' => $ask->arguments === [] ? new \stdClass() : $ask->arguments,
            'reason' => $ask->reason,
            'source' => $ask->source,
            'mode' => $ask->mode,
            'options' => $ask->suggestions,
            'alwaysScope' => $ask->alwaysScope === [] ? new \stdClass() : $ask->alwaysScope,
            // The server-computed diff (real line numbers), absent
            // when the call has no previewable outcome.
        ] + ($ask->diff === null ? [] : ['diff' => $ask->diff])
            // C-WEB-7.d: AskUser's own choices, read off the typed accessor so
            // a hook's ask about an AskUser call carries none; absent for
            // every other ask, which stays byte-identical.
            + ($choices === [] ? [] : ['choices' => $choices]);
    }

    // ── hearing ────────────────────────────────────────────────────────

    /**
     * One event from the host. Re-entrant by deferral: an event announced
     * while another is being handled (a derived status) waits until the first
     * reached every subscriber. Never throws — the runner drops a listener
     * that does.
     */
    private function hear(SessionEvent $event): void
    {
        if ($this->hearing) {
            $this->deferred[] = $event;

            return;
        }

        $this->hearing = true;
        try {
            $this->handle($event);
            $this->offer($event);
            while ($this->deferred !== []) {
                $deferred = \array_shift($this->deferred);
                $this->handle($deferred);
                $this->offer($deferred);
            }
        } catch (\Throwable $fault) {
            // A fan-out fault must never cost the session its listener; the
            // client recovers what it missed by replay. The fault itself is
            // disclosed — a silently broken feed is worse than a logged one.
            if ($this->log !== null) {
                ($this->log)(ErrorLog::line($fault, \sprintf('session %s fan-out dropped', $this->host->sessionId())));
            }
            $this->deferred = [];
        } finally {
            $this->hearing = false;
        }
    }

    private function handle(SessionEvent $event): void
    {
        $envelope = EventEnvelope::fromSessionEvent($event);
        if (\in_array($event->type, self::DELTA_TYPES, true)) {
            $text = (string) ($event->data['text'] ?? '');
            $offset = $this->offsets[$event->type] ?? 0;
            $this->offsets[$event->type] = $offset + \strlen($text);
            $envelope = $envelope->withData([
                'partId' => ($event->turnId ?? 'turn') . ($event->type === SessionEvent::REASONING_DELTA ? ':reasoning' : ':text'),
                'offset' => $offset,
            ]);
        }

        foreach (\array_keys($this->subscribers) as $clientId) {
            if (!isset($this->subscribers[$clientId])) {
                continue;
            }
            if (!$this->subscribers[$clientId]['live']) {
                if ($this->subscribers[$clientId]['stale']) {
                    continue; // already told to resubscribe — nothing left to hoard
                }
                $this->subscribers[$clientId]['buffer'][] = $envelope;
                $this->subscribers[$clientId]['bytes'] += $this->envelopeBytes($envelope);
                if (
                    \count($this->subscribers[$clientId]['buffer']) > self::MAX_PRELIVE_BUFFER
                    || $this->subscribers[$clientId]['bytes'] > self::MAX_PRELIVE_BYTES
                ) {
                    $this->markStale($clientId);
                }

                continue;
            }
            $this->deliver($clientId, $envelope);
        }

        $this->derive($event);
    }

    /** Offer $event to the server, which may tell every client about it. */
    private function offer(SessionEvent $event): void
    {
        if ($this->onHeard === null) {
            return;
        }
        try {
            ($this->onHeard)($event);
        } catch (\Throwable) {
            // A broadcast fault is the server's; the session's own followers
            // already have the event.
        }
    }

    /** The status, queue, timers and side tables an event implies. */
    private function derive(SessionEvent $event): void
    {
        switch ($event->type) {
            case SessionEvent::TURN_QUEUED:
                // Learn only ids the host actually holds: admitToQueue pushes
                // the entry before it announces, so a real frame always finds
                // it live, and a hand-announced one (a frame for a prompt the
                // host never queued) must not become map state — otherwise the
                // next reconcile would fabricate a turn.dequeued for it.
                $queueId = $event->data['queueId'] ?? null;
                if (\is_string($queueId) && \in_array($queueId, $this->host->queueIds(), true)) {
                    $this->queue[$queueId] = (string) ($event->data['text'] ?? '');
                }
                break;

            case SessionEvent::MESSAGE_CREATED:
                // The row that says the running turn has read a steered
                // message: it stops waiting now, not when the turn ends.
                if (($event->data['uiOnly'] ?? false) === true) {
                    $this->reconcileQueue();
                }
                break;

            case SessionEvent::TURN_STARTED:
                $this->offsets = [];
                $this->narrationTail = '';
                $this->narrationTurnId = $event->turnId;
                $this->reconcileQueue();
                $this->setStatus(self::STATUS_BUSY);
                break;

            case SessionEvent::PERMISSION_REQUESTED:
                $this->setStatus(self::STATUS_WAITING);
                $askId = $event->data['askId'] ?? null;
                if (\is_string($askId)) {
                    $this->armAskTimeout($askId);
                }
                break;

            case SessionEvent::PERMISSION_RESOLVED:
                $askId = $event->data['askId'] ?? null;
                if (\is_string($askId) && isset($this->askTimers[$askId])) {
                    $this->loop->cancelTimer($this->askTimers[$askId]);
                    unset($this->askTimers[$askId]);
                }
                if ($this->host->pendingAsks() === [] && $this->status === self::STATUS_WAITING) {
                    $this->setStatus($this->host->isBusy() ? self::STATUS_BUSY : self::STATUS_IDLE);
                }
                break;

            case SessionEvent::TURN_COMPLETED:
                $this->setStatus(self::STATUS_IDLE);
                // The host releases its queue after the turn's end is logged;
                // a queued prompt that goes out then is a new turn.started.
                $this->loop->futureTick(function (): void {
                    $this->reconcileQueue();
                    if ($this->host->isBusy() && $this->status === self::STATUS_IDLE) {
                        $this->setStatus(self::STATUS_BUSY);
                    }
                });
                break;

            case SessionEvent::SUBAGENT_STARTED:
            case SessionEvent::SUBAGENT_PROGRESS:
            case SessionEvent::SUBAGENT_FINISHED:
                $id = $event->data['id'] ?? null;
                if (\is_string($id) || \is_int($id)) {
                    $key = (string) $id;
                    if ($event->type === SessionEvent::SUBAGENT_FINISHED) {
                        // CWPD-2: a terminal beat retires the live row. The
                        // run's story stays durable — the Agents tab folds
                        // it from the log, a path that never reads this map.
                        unset($this->subagents[$key]);
                        // ccweb-parity-010: the beat may be late — the cap
                        // already evicted this run's row and counted it. It
                        // finished after all, so retract the ghost instead
                        // of letting the snapshot keep naming it unfinished.
                        if (isset($this->subagentsEvicted[$key])) {
                            unset($this->subagentsEvicted[$key]);
                            --$this->subagentsDropped;
                        }
                        break;
                    }
                    // A progress beat names no task (only `started` carries
                    // it) and may leave the other identity fields empty, so
                    // the run keeps what its earlier beats said: a snapshot's
                    // tree then shows what each run was asked to do.
                    $data = $event->data;
                    $previous = $this->subagents[$key] ?? [];
                    foreach (self::SUBAGENT_STICKY_FIELDS as $field) {
                        if (($data[$field] ?? '') === '' && \is_string($previous[$field] ?? null) && $previous[$field] !== '') {
                            $data[$field] = $previous[$field];
                        }
                    }
                    $this->subagents[$key] = $data;
                    while (\count($this->subagents) > self::MAX_SUBAGENT_ROWS) {
                        $evicted = (string) \array_key_first($this->subagents);
                        unset($this->subagents[$evicted]);
                        $this->subagentsEvicted[$evicted] = true;
                        ++$this->subagentsDropped;
                    }
                    // The retraction ledger rides the tree's own cap, so a
                    // long crash-streak cannot grow it unbounded: past the
                    // cap an eviction stays counted even if its finish
                    // arrives after the ledger forgot the id — the exact
                    // honesty a late beat was invented to restore.
                    while (\count($this->subagentsEvicted) > self::MAX_SUBAGENT_ROWS) {
                        unset($this->subagentsEvicted[(string) \array_key_first($this->subagentsEvicted)]);
                    }
                }
                break;

            case SessionEvent::ASSISTANT_DELTA:
                $this->narrate((string) ($event->data['text'] ?? ''), $event->turnId);
                break;

            case SessionEvent::ASSISTANT_COMPLETED:
            case SessionEvent::TOOL_STARTED:
                // A client freezes the text streamed so far into a row at a
                // tool call and lands the reply as one: the next tail starts
                // after either, never repeating what is already a row.
                $this->narrationTail = '';
                break;
        }
    }

    private function setStatus(string $status): void
    {
        if ($status === $this->status) {
            return;
        }
        $this->status = $status;
        $this->announce(SessionEvent::SESSION_STATUS, ['status' => $status]);
    }

    /**
     * Queued prompts that have left the host's queue — sent as a turn, or
     * removed — become `turn.dequeued`, with $reason.
     */
    public function reconcileQueue(string $reason = 'sent'): void
    {
        if ($this->queue === []) {
            return;
        }
        $live = $this->host->queueIds();
        $kept = [];
        $gone = [];
        foreach ($this->queue as $queueId => $text) {
            // BY ID, never by text. Text can only ever say "some prompt with
            // these bytes is still live", so dequeuing one of two
            // identically-worded queued prompts retired the wrong entry: the
            // survivor's id was reported as the one that left, and the host
            // dropped the prompt nobody asked it to (ccweb-parity-002).
            if (\in_array((string) $queueId, $live, true)) {
                $kept[$queueId] = $text;

                continue;
            }
            $gone[] = ['queueId' => (string) $queueId, 'text' => $text];
        }
        $this->queue = $kept;
        foreach ($gone as $entry) {
            $this->announce(SessionEvent::TURN_DEQUEUED, ['queueId' => $entry['queueId'], 'text' => $entry['text'], 'reason' => $reason]);
        }
    }

    private function armAskTimeout(string $askId): void
    {
        if ($this->askTimeoutSeconds <= 0.0 || isset($this->askTimers[$askId])) {
            return;
        }
        $seconds = $this->askTimeoutSeconds;
        $this->askTimers[$askId] = $this->loop->addTimer($seconds, function () use ($askId, $seconds): void {
            unset($this->askTimers[$askId]);
            try {
                $this->host->answer($askId, PermissionReply::Reject, \sprintf('timed out after %s s', \rtrim(\rtrim(\sprintf('%.3f', $seconds), '0'), '.')));
            } catch (\Throwable $fault) {
                // A Loop callback must not unwind Loop::run(): the ask stays
                // unanswered, its timer is already spent, the cause is logged.
                if ($this->log !== null) {
                    ($this->log)(ErrorLog::line($fault, \sprintf('session %s ask timeout %s', $this->host->sessionId(), $askId)));
                }
            }
        });
    }

    /** Keep the reply's tail, and hand it to narration subscribers at most every 2 s. */
    private function narrate(string $text, ?string $turnId): void
    {
        $this->narrationTail = \substr($this->narrationTail . $text, -self::NARRATION_TAIL_BYTES);
        $this->narrationTurnId = $turnId ?? $this->narrationTurnId;
        $now = ($this->clock)();
        if ($now - $this->narratedAt < self::NARRATION_INTERVAL_SECONDS) {
            return;
        }
        $this->narratedAt = $now;
        $envelope = $this->narration();
        if ($envelope === null) {
            return;
        }
        foreach (\array_keys($this->subscribers) as $clientId) {
            if ($this->subscribers[$clientId]['live'] && $this->narrates($clientId)) {
                $this->subscribers[$clientId]['client']->emit($envelope, false, $this->sessionId() . '|narration');
            }
        }
    }

    /**
     * The tail as an `assistant.narration`: at most {@see NARRATION_TAIL_BYTES},
     * starting on a character boundary, with the byte `offset` into the part
     * where it starts. Null when nothing has streamed since the last row.
     */
    private function narration(): ?EventEnvelope
    {
        // The byte cut may have split a character: drop its continuation bytes.
        $tail = (string) \preg_replace('/^[\x80-\xBF]+/', '', $this->narrationTail);
        if ($tail === '') {
            return null;
        }
        $turnId = $this->narrationTurnId;

        return EventEnvelope::ephemeral($this->sessionId(), EventType::ASSISTANT_NARRATION, [
            'partId' => ($turnId ?? 'turn') . ':text',
            'tail' => $tail,
            'offset' => \max(0, ($this->offsets[SessionEvent::ASSISTANT_DELTA] ?? 0) - \strlen($tail)),
        ], $turnId);
    }

    private function announce(string $type, array $data): void
    {
        $this->host->announce(SessionEvent::new($type, $data, $this->sessionId(), $this->host->turnId()));
    }

    // ── delivery ───────────────────────────────────────────────────────

    /** Whether $clientId gets narration instead of deltas right now. */
    private ?EventEnvelope $frameOf = null;
    private string $frameText = '';

    private function narrates(string $clientId): bool
    {
        $subscriber = $this->subscribers[$clientId];

        return $subscriber['mode'] === self::MODE_NARRATION
            || $subscriber['client']->wantsNarration($this->sessionId())
            || ($subscriber['client']->isBackedUp() && !$subscriber['client']->isForeground($this->sessionId()));
    }

    /** The wire frame of $envelope, encoded once however many subscribers receive it. */
    private function frame(EventEnvelope $envelope): string
    {
        if ($this->frameOf !== $envelope) {
            $this->frameOf = $envelope;
            $this->frameText = JsonRpc::encode($envelope->notification());
        }

        return $this->frameText;
    }

    private function deliver(string $clientId, EventEnvelope $envelope): void
    {
        $client = $this->subscribers[$clientId]['client'];

        if ($envelope->isNumbered()) {
            if ($envelope->seq <= $this->subscribers[$clientId]['lastSent']) {
                return;
            }
            $this->subscribers[$clientId]['lastSent'] = (int) $envelope->seq;
            $client->emit($envelope, true, null, fn (): string => $this->frame($envelope));

            return;
        }

        if ($envelope->durable) {
            // A store that keeps no log numbers nothing; the event must still arrive.
            $client->emit($envelope, true, null, fn (): string => $this->frame($envelope));

            return;
        }

        if (\in_array($envelope->type, self::DELTA_TYPES, true)) {
            if ($this->narrates($clientId)) {
                return;
            }
            $client->emit($envelope, false, $this->sessionId() . '|' . $envelope->type . '|' . ($envelope->turnId ?? ''));

            return;
        }

        $client->emit($envelope);
    }

    /** One replay page (§6.8 step 4), then the next on a later tick, then live. */
    private function replayPage(string $clientId, int $afterSeq, int $throughSeq): void
    {
        if (!isset($this->subscribers[$clientId])) {
            return;
        }
        $log = $this->host->events();
        $rows = $log === null || $afterSeq >= $throughSeq
            ? []
            : $log->store()->sessionEvents($this->sessionId(), $afterSeq, \SugarCraft\Code\Host\EventLog::PAGE_SIZE, $throughSeq);

        $last = $afterSeq;
        foreach ($rows as $row) {
            $this->deliver($clientId, EventEnvelope::fromLogRow($this->sessionId(), $row));
            $last = $row['seq'];
        }

        if ($rows !== [] && $last < $throughSeq) {
            $this->loop->futureTick(fn () => $this->replayPage($clientId, $last, $throughSeq));

            return;
        }

        $this->goLive($clientId);
    }

    /** Wire size of an envelope, for the pre-live byte budget (unencodable counts as a coarse floor). */
    private function envelopeBytes(EventEnvelope $envelope): int
    {
        $json = \json_encode($envelope->toArray(), \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json === false ? 1024 : \strlen($json);
    }

    /**
     * CWPD-8: the pre-live buffer ran past its cap. Tell the client what it
     * missed and that only a resubscribe repairs the gap, empty the hoard,
     * and let {@see goLive()} end the subscription once catch-up completes.
     */
    private function markStale(string $clientId): void
    {
        $dropped = \count($this->subscribers[$clientId]['buffer']);
        $this->subscribers[$clientId]['buffer'] = [];
        $this->subscribers[$clientId]['bytes'] = 0;
        $this->subscribers[$clientId]['stale'] = true;
        $this->subscribers[$clientId]['client']->emit(EventEnvelope::server(
            EventType::SERVER_OVERFLOW,
            ['sessionId' => $this->sessionId(), 'dropped' => $dropped, 'action' => 'resubscribe'],
        ), true);
    }

    /** §6.8 steps 5–6: flush what was heard meanwhile, deduped by seq, and go live. */
    private function goLive(string $clientId): void
    {
        if (!isset($this->subscribers[$clientId])) {
            return;
        }
        if ($this->subscribers[$clientId]['stale']) {
            // The buffer blew past the cap during catch-up: the client was
            // told to resubscribe, so this subscription ends here instead of
            // flushing a tail it can no longer trust.
            unset($this->subscribers[$clientId]);

            return;
        }
        $buffer = $this->subscribers[$clientId]['buffer'];
        $this->subscribers[$clientId]['buffer'] = [];
        $this->subscribers[$clientId]['bytes'] = 0;
        $this->subscribers[$clientId]['live'] = true;
        foreach ($buffer as $envelope) {
            if (isset($this->subscribers[$clientId])) {
                $this->deliver($clientId, $envelope);
            }
        }
    }
}

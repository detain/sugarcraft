<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Backend\ChildChannel;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Background\BackgroundPermissionRelay;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Background\ScheduleSpawner;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Automation\WebhookDispatcher;
use SugarCraft\Code\Automation\WebhookEvent;
use SugarCraft\Code\Permissions\PermissionReply;

/**
 * A host's view of its workspace's background (`/bg`) sessions as events
 * (roadmap O-4b, Appendix O §4.6): `bg.started`, `bg.status` and
 * `bg.completed`, handed to whoever the host says ({@see new()}'s $emit — the
 * server broadcasts them to every client).
 *
 * BOOT RE-ADOPTS ({@see boot()}). A `/bg` daemon outlives whatever spawned it,
 * so a server that starts may find daemons an earlier server — or a TUI of the
 * same project — left running. {@see BackgroundSupervisor::reconnect()} adopts
 * them from the per-uid session index (roadmap 4.3-3); this is the server's
 * caller of it, the TUI's being `Bootstrap::chat()`. Each adopted session is
 * recorded at {@see BackgroundSupervisor::ADOPTED_STATUS}, a status no session
 * has, so the first {@see poll()} always reports it — including the answer of
 * one that finished while nothing was watching.
 *
 * ONE PATH TO AN EVENT: A STATUS DIFF. {@see poll()} ticks the supervisor (that
 * is what settles a daemon that has exited and flips a silent one to
 * `stalled`), then compares each session's status with the last one it
 * reported — the same diff `Chat::pumpBackgroundSessions()` runs for the TUI.
 * Not the supervisor's listener: the workspace's supervisor is built before
 * any host exists, and {@see BackgroundSupervisor::withListener()} answers a
 * CLONE whose session table would part from the one `bg.*` methods read. A
 * diff also cannot double-report: whatever moved a session — a tick, a
 * `bg.stop`, a reap — the next poll sees the new status exactly once.
 *
 * A session stays known after it settles, so `bg.list` still lists it and
 * `bg.output` / `bg.inject` can reach its answer; the supervisor itself only
 * enumerates active ones.
 *
 * THE RESULT GOES TO ITS AGENT, LIKE THE TUI'S. A settled session a
 * conversation started ({@see BackgroundSession::parentSessionId()}) is
 * handed to that conversation's agent by the host's delivery closure
 * ({@see new()}'s $deliver) at the end of the poll that reported its
 * `bg.completed`: into the running turn at its next step boundary, or as a
 * new turn when none runs. Every result waiting for the same conversation
 * goes in ONE submission, so several runs that settle together reach the
 * agent together, not one turn each. A
 * conversation that is not open, or a server at its turn limit, is tried
 * again on every poll. Each result is delivered once: the record that kept
 * it for a later launch is released only once it was handed over
 * ({@see BackgroundSupervisor::markAnnounced()}), and `bg.inject` refuses to
 * send it to a conversation it already reached. A conversation can turn the
 * delivery off ({@see setAutoDelivery()}); its results then wait for
 * `bg.inject`, as every result did before.
 *
 * MUTABLE ON PURPOSE, like the server context that holds it: it is the live
 * record of what one host has already told its clients.
 */
final class BackgroundEvents
{
    /** A session this host spawned, or one it re-adopted at boot. */
    public const STARTED = 'bg.started';

    /** A known session's status changed. */
    public const STATUS = 'bg.status';

    /** A session settled: completed, failed, stopped or timed out. */
    public const COMPLETED = 'bg.completed';

    /**
     * How often a host polls — the TUI's own background poll interval, so a
     * session settles as promptly in a browser as in a terminal.
     */
    public const POLL_SECONDS = 2.0;

    /** @var array<string, string> bgId => the status last reported */
    private array $reported = [];

    /** @var array<string, true> the sessions {@see boot()} re-adopted */
    private array $adopted = [];

    /** @var array<string, string> relayed askId => the bgId that asked, while open (ISS-004) */
    private array $asks = [];

    /** @var array<string, string> settled relayed askId => the reply word, `cancelled`, or `timed_out` */
    private array $answeredAsks = [];

    /**
     * @var array<string, string> relayed askId => the token of the asking the
     * memos currently describe (F2). The askId is a content hash, so an
     * identical replayed call re-uses it; when the file's newest line for an
     * id carries a different token, that is a NEW question wearing a known
     * id, and the memos are purged so it announces afresh — whose answer may
     * then only be a row echoing the new token.
     */
    private array $askTokens = [];

    /** The `answeredAsks` marker for a question its session settled without answering. */
    private const CANCELLED_REPLY = 'cancelled';

    /**
     * The `answeredAsks` marker for a question its daemon closed by running
     * out of its window (F4). Like `cancelled` it refuses late answers as
     * `unknown` — the poll is over — but it is not echoed on the wire: the
     * settled event carries the same `cancelled: true` shape the schema
     * knows, because a window that expired is exactly "settled without an
     * answer". The marker exists so `permission.respond` cannot mistake it
     * for an answerable question.
     */
    private const TIMED_OUT_REPLY = 'timed_out';

    private bool $booted = false;

    /** @var array<string, string> bgId => the conversation its result waits to be delivered into */
    private array $pendingDelivery = [];

    /** @var array<string, array<string, true>> bgId => the conversations its result reached */
    private array $delivered = [];

    /** @var array<string, true> the conversations that turned automatic delivery off */
    private array $manualDelivery = [];

    /**
     * @param \Closure(string, array<string, mixed>): void $emit
     * @param (\Closure(list<BackgroundSession>, string): ?bool)|null $deliver
     * @param (\Closure(PendingAsk, string): bool)|null $granted
     * @param (\Closure(string): bool)|null $isOpen
     */
    private function __construct(
        private readonly BackgroundSupervisor $supervisor,
        private readonly ?string $root,
        private readonly \Closure $emit,
        private readonly ?ScheduleRegistry $schedules = null,
        private readonly ?AgentManager $agentManager = null,
        private readonly ?WebhookDispatcher $webhooks = null,
        private readonly ?\Closure $deliver = null,
        private readonly ?\Closure $granted = null,
        private readonly ?\Closure $isOpen = null,
    ) {
    }

    /**
     * @param string|null $root the project whose orphaned sessions {@see boot()} adopts; null adopts none
     * @param \Closure(string, array<string, mixed>): void $emit given each event's type and data
     * @param ScheduleRegistry|null $schedules the AUT-1 roster this host fires
     *        persisted rows from on every poll (the row lock arbitrates with
     *        any other host); null runs no clock, as before
     * @param WebhookDispatcher|null $webhooks C-AGT-5.f's launch-time
     *        `webhooksOut` dispatcher (a WorkspaceContext service); null
     *        keeps schedule verdicts off the wire to the outside
     * @param (\Closure(list<BackgroundSession>, string): ?bool)|null $deliver
     *        hands settled sessions' results, together, to the agent of the
     *        conversation named: true when they were handed over, false when it was refused and will
     *        not be tried again, null when it cannot be tried now (the
     *        conversation is not open, no turn may start yet) and should be
     *        tried at the next poll. Null delivers nothing on its own.
     * @param (\Closure(PendingAsk, string): bool)|null $granted
     *        whether what the conversation named has allowed for its session
     *        answers a question of one of its runs; null asks every time
     * @param (\Closure(string): bool)|null $isOpen
     *        whether the conversation named is open here, so that it can
     *        remember an `always` to a question of one of its runs
     */
    public static function new(
        BackgroundSupervisor $supervisor,
        ?string $root,
        \Closure $emit,
        ?ScheduleRegistry $schedules = null,
        ?AgentManager $agentManager = null,
        ?WebhookDispatcher $webhooks = null,
        ?\Closure $deliver = null,
        ?\Closure $granted = null,
        ?\Closure $isOpen = null,
    ): self {
        return new self($supervisor, $root, $emit, $schedules, $agentManager, $webhooks, $deliver, $granted, $isOpen);
    }

    public function supervisor(): BackgroundSupervisor
    {
        return $this->supervisor;
    }

    /**
     * Re-adopt the daemons an earlier process left running for this root.
     * Once per host: a second call adopts nothing.
     *
     * @return list<string> the adopted session ids
     */
    public function boot(): array
    {
        if ($this->booted) {
            return [];
        }
        $this->booted = true;

        $adopted = [];
        foreach (\array_keys($this->supervisor->reconnect($this->root)) as $id) {
            $id = (string) $id;
            $adopted[] = $id;
            $this->adopted[$id] = true;
            $this->reported[$id] ??= BackgroundSupervisor::ADOPTED_STATUS;
        }

        return $adopted;
    }

    /** Whether {@see boot()} has run. */
    public function isBooted(): bool
    {
        return $this->booted;
    }

    /**
     * Report a session this host just spawned now, rather than at the next
     * poll. A session already known is left to the poll.
     */
    public function track(BackgroundSession $session): void
    {
        if (!isset($this->reported[$session->id])) {
            $this->report($session, null);
        }
    }

    /**
     * One poll: tick the supervisor, then report every session whose status
     * moved since the last report.
     *
     * @return int how many events were emitted
     */
    public function poll(): int
    {
        // AUT-1 FIRST: the clock runs even while nothing is being watched —
        // an idle serve with a due row must fire, and the session its fire
        // spawns turns this poll's own diff into `bg.started`.
        $this->pumpSchedules();
        if ($this->reported === [] && !$this->supervisor->hasActiveSessions()) {
            return 0;
        }
        // poll() also lists a session adopted since the last poll that this
        // tick settled: neither active nor reported, it would never be told.
        $sessions = $this->sessions();
        if ($this->supervisor->hasActiveSessions()) {
            $sessions = $this->supervisor->poll(\array_map('strval', \array_keys($this->reported)));
            \ksort($sessions, \SORT_STRING);
        }

        $emitted = 0;
        foreach ($sessions as $session) {
            if (($this->reported[$session->id] ?? null) !== $session->status->value) {
                $emitted += $this->report($session, $this->reported[$session->id] ?? null);
            }
        }
        $emitted += $this->pollAsks();
        // What settled now, and what its conversation could not take before.
        $this->deliverPending();

        return $emitted;
    }

    /**
     * Turn the automatic delivery of background results into conversation
     * $sessionId on or off (on unless turned off). Held for as long as this
     * host runs. Turning it off leaves a result already waiting for the
     * conversation to `bg.inject`; turning it back on delivers what settles
     * from then on.
     */
    public function setAutoDelivery(string $sessionId, bool $enabled): void
    {
        if ($enabled) {
            unset($this->manualDelivery[$sessionId]);

            return;
        }
        $this->manualDelivery[$sessionId] = true;
        foreach ($this->pendingDelivery as $bgId => $target) {
            if ($target === $sessionId) {
                $this->release((string) $bgId);
            }
        }
    }

    /** Whether background results go to conversation $sessionId's agent on their own. */
    public function autoDelivers(string $sessionId): bool
    {
        return !isset($this->manualDelivery[$sessionId]);
    }

    /** Whether $bgId's result already reached conversation $sessionId. */
    public function wasDelivered(string $bgId, string $sessionId): bool
    {
        return isset($this->delivered[$bgId][$sessionId]);
    }

    /**
     * Record that $bgId's result reached conversation $sessionId by hand
     * (`bg.inject`): an automatic delivery still waiting for it is dropped,
     * so the agent does not read it twice.
     */
    public function recordDelivery(string $bgId, string $sessionId): void
    {
        $this->delivered[$bgId][$sessionId] = true;
        if (($this->pendingDelivery[$bgId] ?? null) === $sessionId) {
            $this->release($bgId);
        }
    }

    /**
     * Try once to hand the waiting results to their conversations, every
     * result for one conversation in one submission. A batch is left waiting
     * when the closure cannot try now; otherwise the records that kept its
     * results are released, whether they were handed over or refused.
     */
    private function deliverPending(): void
    {
        $batches = [];
        foreach ($this->pendingDelivery as $bgId => $target) {
            $session = $this->supervisor->session((string) $bgId);
            if ($session === null || $this->deliver === null) {
                $this->release((string) $bgId);
                continue;
            }
            $batches[$target][] = $session;
        }
        foreach ($batches as $target => $sessions) {
            $target = (string) $target;
            $delivered = ($this->deliver)($sessions, $target);
            if ($delivered === null) {
                continue;
            }
            foreach ($sessions as $session) {
                if ($delivered) {
                    $this->delivered[$session->id][$target] = true;
                }
                $this->release($session->id);
            }
        }
    }

    /** Stop waiting to deliver $bgId and release the record that kept its result. */
    private function release(string $bgId): void
    {
        unset($this->pendingDelivery[$bgId]);
        $this->supervisor->markAnnounced($bgId);
    }

    /**
     * Evaluate the persisted AUT-1 rows once (the serve half of the clock):
     * reload if the file moved, fire due rows behind their per-row locks, and
     * retire fired markers whose daemons settled. A fired session is already
     * in the active set when {@see poll()} diffs it, so it announces itself as
     * an ordinary `bg.started` — no schedule-specific event type exists, and
     * none is minted here (the Protocol/ fence stays whole).
     *
     * Spawn REFUSALS no longer die with the pump. This side has no transcript
     * to announce into, and none is faked: but since C-AGT-5.b {@see
     * ScheduleRegistry::fireDue()} RECORDS every decision it makes (fired,
     * error, or the shape of each skip) on the row's name, so `/schedules
     * list` on the serve host shows the last outcome beside each row — the
     * quiet path became a legible one without an event being minted. An
     * error'd row still advances and will retry next period; the recorded
     * error says why the last attempt did not land.
     *
     * C-AGT-5.f: when the launch registered the optional `webhooksOut`
     * dispatcher, the fired/error verdicts also ride out as `schedule.fired`
     * deliveries — that is webhook EGRESS on the workspace service, not a
     * minted wire event, so the paragraph above stands and the Protocol/
     * fence stays whole. Skips stay quiet on both surfaces.
     */
    private function pumpSchedules(): void
    {
        if ($this->schedules === null) {
            return;
        }
        $this->schedules->reloadIfChanged();
        // C-AGT-5.f: the fire verdicts ride out to `webhooksOut` subscribers
        // as `schedule.fired` — the same two rows the TUI's pump announces
        // (`fired` as `launched`, `error` as `spawn_failed`); skips stay
        // quiet there too. The client-facing `bg.*` event set is unchanged.
        // A launch answers when its daemon authenticates, so the verdicts arrive
        // on the loop after this pump: the webhook verdicts ride the settle.
        $this->schedules->fireDue(
            time(),
            ScheduleSpawner::closure($this->supervisor, $this->agentManager, $this->root ?? ''),
        )->then(function (array $results): void {
            foreach ($results as $result) {
                if ($this->webhooks === null) {
                    continue;
                }
                if ($result['action'] === 'fired' || $result['action'] === 'error') {
                    $this->webhooks->dispatch(WebhookEvent::scheduleFired(
                        (string) ($result['sessionId'] ?? ''),
                        (string) $result['name'],
                        $result['action'] === 'fired' ? 'launched' : 'spawn_failed',
                    ));
                }
            }
        });
        foreach ($this->schedules->firedNames() as $name) {
            $sessionId = $this->schedules->busySession($name);
            $session = $sessionId === null ? null : $this->supervisor->session($sessionId);
            if ($session === null || $session->isSettled()) {
                $this->schedules->clearFired($name);
            }
        }
    }

    /**
     * Every session this host knows: the supervisor's active ones and the
     * settled ones already reported, oldest first (ids begin with their
     * spawn time).
     *
     * @return array<string, BackgroundSession>
     */
    public function sessions(): array
    {
        $sessions = $this->supervisor->activeSessions();
        foreach (\array_keys($this->reported) as $id) {
            $id = (string) $id;
            if (!isset($sessions[$id])) {
                $session = $this->supervisor->session($id);
                if ($session !== null) {
                    $sessions[$id] = $session;
                }
            }
        }
        \ksort($sessions, \SORT_STRING);

        return $sessions;
    }

    /** @return array<string, string> bgId => the status last reported ({@see BackgroundSupervisor::ADOPTED_STATUS} until the first poll) */
    public function reported(): array
    {
        return $this->reported;
    }

    /**
     * A session as the protocol shows it — in `bg.list`, `bg.spawn`'s answer
     * and the `bg.started` / `bg.completed` events. Never the output itself:
     * that can be large, and `bg.output` reads it from an offset.
     *
     * @return array<string, mixed>
     */
    public function summary(BackgroundSession $session): array
    {
        return [
            'bgId' => $session->id,
            'name' => $session->name,
            'task' => $session->task,
            'status' => $session->status->value,
            'agent' => $session->agent->name,
            'model' => $session->agent->model,
            // The journal's place is a private path, and nothing a client can use.
            'tags' => \array_values(\array_filter(\array_map('strval', $session->tags), static fn (string $tag): bool => !\str_starts_with($tag, WorkflowRunProjection::JOURNAL_TAG_PREFIX))),
            'workingDirectory' => $session->workingDirectory,
            'createdAt' => $session->createdAt->format(\DATE_ATOM),
            'completedAt' => $session->completedAt?->format(\DATE_ATOM),
            'tokensUsed' => $session->tokensUsed,
            'costUsd' => $session->costUsd,
            // S1 (docs-fix-1023): the spend figure's companion bit, on the
            // SAME present-only-when-true law {@see SessionSnapshot::shape()}
            // states for the transcript snapshot — a priced row serialises
            // byte-for-byte as before, and a client reads
            // `row['spendUnpriced'] ?? false` tolerantly. Without it the
            // web's background panel could never mark a bg cost as the
            // lower bound it is.
            ...($session->spendUnpriced ? ['spendUnpriced' => true] : []),
            'error' => $session->error,
            'outputBytes' => \strlen($session->output),
            'forkedSessionId' => $session->forkedSessionId(),
            'adopted' => isset($this->adopted[$session->id]),
        ];
    }

    /**
     * {@see summary()} without the directory: these events reach every client,
     * whatever project it may see, and `bg.list` says it to those who ask.
     *
     * @return array<string, mixed>
     */
    private function announced(BackgroundSession $session): array
    {
        return \array_diff_key($this->summary($session), ['workingDirectory' => true]);
    }

    /** @return int how many events were emitted */
    private function report(BackgroundSession $session, ?string $previous): int
    {
        $status = $session->status->value;
        $this->reported[$session->id] = $status;

        if ($previous === null || $previous === BackgroundSupervisor::ADOPTED_STATUS) {
            ($this->emit)(self::STARTED, $this->announced($session));
        } else {
            ($this->emit)(self::STATUS, ['bgId' => $session->id, 'status' => $status, 'previous' => $previous]);
        }
        if (!$session->isSettled()) {
            return 1;
        }
        ($this->emit)(self::COMPLETED, $this->announced($session));
        $target = $session->parentSessionId();
        if ($this->deliver !== null && $target !== null && $this->autoDelivers($target)
            // A run the person stopped is not announced, as in the TUI.
            && $session->status !== BackgroundSessionStatus::Stopped
        ) {
            // The record keeps the result ({@see \SugarCraft\Code\Background\SettledRecord})
            // until the conversation's agent has it, so a host that dies first
            // leaves it for the next launch to announce.
            // Delivered at the end of the poll, beside every other result
            // waiting for the same conversation.
            $this->pendingDelivery[$session->id] = $target;
        } else {
            // The event is this host's hand-off: the record that kept the
            // result for a later launch is no longer needed.
            $this->supervisor->markAnnounced($session->id);
        }
        $emitted = 2 + $this->cancelAsksFor($session->id);

        return $emitted;
    }

    /**
     * The relayed permission questions of the active sessions (ISS-004).
     *
     * A daemon with no relay never creates the file, so the scan costs one
     * stat per session per poll for every deployment that does not use it.
     * Discovery is content-based, not timer-based: a question written and
     * answered between two polls still lands in `permission.pending` for a
     * client that looks, and a client that was watching gets both events at
     * the next poll.
     *
     * The answer file is consulted BEFORE a question is announced (F3): a
     * server that restarts finds its memos empty, and without that read it
     * would re-broadcast a question a human already answered — whose answer
     * a client could then post again, a duplicate row on a record already
     * settled. The row that names the asking (id AND token) settles it in
     * the memo silently, exactly as the answer did on the server that lived
     * through it. And the ask file is read for closures (F4): a question its
     * daemon timed out gets its one `permission.settled` here, so no client
     * is left holding a question nobody is polling any more.
     *
     * @return int how many ask events (`permission.asked` / `permission.settled`) were emitted
     */
    public function pollAsks(): int
    {
        $emitted = 0;
        foreach ($this->sessions() as $session) {
            if ($session->isSettled()) {
                continue;
            }
            foreach ($this->supervisor->permissionAsks($session->id) as $ask) {
                $askId = (string) $ask['askId'];
                $token = (string) ($ask['askToken'] ?? '');
                if (($this->askTokens[$askId] ?? '') !== $token) {
                    // F2: a re-issued asking is a new question, whatever the
                    // memos think they already know about its id.
                    unset($this->asks[$askId], $this->answeredAsks[$askId]);
                    $this->askTokens[$askId] = $token;
                }
                if (!isset($this->answeredAsks[$askId]) && $this->isGranted($session, $ask)) {
                    $emitted += $this->answerAsk($session->id, $askId, BackgroundPermissionRelay::REPLY_ONCE, '', $token)['status'] === 'answered' ? 1 : 0;
                }
                if (isset($this->asks[$askId]) || isset($this->answeredAsks[$askId])) {
                    continue;
                }
                $filed = $this->fileAnswer($session->id, $askId, $token);
                if ($filed !== null) {
                    $this->answeredAsks[$askId] = $filed;
                    continue;
                }
                $this->asks[$askId] = $session->id;
                $emitted += $this->emitAsk($session->id, $ask);
            }
            foreach ($this->supervisor->permissionSettledAskIds($session->id) as $askId) {
                if (($this->asks[$askId] ?? null) !== $session->id || isset($this->answeredAsks[$askId])) {
                    continue;
                }
                unset($this->asks[$askId]);
                $this->answeredAsks[$askId] = self::TIMED_OUT_REPLY;
                ($this->emit)(EventType::PERMISSION_SETTLED, [
                    'sessionId' => $session->id,
                    'bgId' => $session->id,
                    'askId' => $askId,
                    'cancelled' => true,
                ]);
                ++$emitted;
            }
        }

        return $emitted;
    }

    /**
     * Whether an `always` given in the conversation that started $session
     * answers $row: the same rule as for a question of its own turn.
     *
     * @param array<string, mixed> $row
     */
    private function isGranted(BackgroundSession $session, array $row): bool
    {
        $parent = $this->conversationOf($session->id);
        if ($this->granted === null || $parent === null) {
            return false;
        }
        $ask = BackgroundPermissionRelay::question($row, static function (): void {});

        return $ask !== null && ($this->granted)($ask, $parent);
    }

    /**
     * The conversation what is allowed for the run $bgId is allowed for too:
     * the one that started it. Null for a run of none, and for one in another
     * directory, such as a worktree, where the same words name other files.
     */
    public function conversationOf(string $bgId): ?string
    {
        $run = $this->supervisor->session($bgId);

        return $run?->worksIn($this->root) === true ? $run->parentSessionId() : null;
    }

    /** The open question $askId of the run $bgId, as its asking $askToken put it; null when that is not open. */
    public function question(string $bgId, string $askId, string $askToken): ?PendingAsk
    {
        foreach ($this->supervisor->permissionAsks($bgId) as $row) {
            if (($row['askId'] ?? null) === $askId && (string) ($row['askToken'] ?? '') === $askToken) {
                return BackgroundPermissionRelay::question($row, static function (): void {});
            }
        }

        return null;
    }

    /**
     * The reply a recorded answer row gives to exactly this asking — the
     * row's `askToken` echoing the open ask line's — or null when the file
     * holds no answer to it. This is F3's memory and F2's stale-row door in
     * one read; both sides of a mixed-version channel match on the same
     * tokenless pairing the daemon itself polls on.
     */
    private function fileAnswer(string $sessionId, string $askId, string $askToken): ?string
    {
        foreach ($this->supervisor->permissionAnswers($sessionId) as $row) {
            if (($row['askId'] ?? null) === $askId && (string) ($row['askToken'] ?? '') === $askToken) {
                return (string) $row['reply'];
            }
        }

        return null;
    }

    /**
     * Every relayed question still open across the active sessions, in the
     * shape `permission.pending` lists them — read from the files, so it is
     * correct between polls, not only at them.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingAsks(): array
    {
        $items = [];
        foreach ($this->sessions() as $session) {
            if ($session->isSettled()) {
                continue;
            }
            foreach ($this->supervisor->permissionAsks($session->id) as $ask) {
                $askId = (string) $ask['askId'];
                if (isset($this->answeredAsks[$askId])) {
                    continue;
                }
                // F3: an answer on the record closes the question for this
                // read too, before any poll has seeded the memo — a restart
                // must not list an answered question as pending. (A settled
                // question never reaches here: the open-row reader already
                // dropped it on its settle line, F4.)
                if ($this->fileAnswer($session->id, $askId, (string) ($ask['askToken'] ?? '')) !== null) {
                    continue;
                }
                $items[] = ['sessionId' => $session->id, 'bgId' => $session->id, ...$this->relayRow($session->id, $ask)];
            }
        }

        return $items;
    }

    /**
     * Hand the daemon's server the human's answer to one relayed question
     * (ISS-004). Answers the first valid one for a given asking; the answer
     * file is the record, so a second answer to the same asking reports
     * `already` with the first reply attached rather than overwriting
     * anything — and so does a RESTARTED server that never saw the question,
     * reading the record instead of trusting empty memos (F3). A re-issued
     * identical call is a NEW asking with a fresh token: its memos were
     * purged by that token (F2), and a row answering its predecessor cannot
     * settle it here either, because this method only ever answers what the
     * ask file still holds open.
     *
     * The reply word travels as the human answered it, except an `always` to
     * a question that does not offer one: that lands as `once`, and the row,
     * the settled event and the result all say so. What the wire reports is
     * what the gate applied. $scope and $pattern go with an `always` as they
     * do on a question of an open session ({@see PendingAsk::reply()}); the
     * run remembers it for as long as it lasts.
     *
     * $askToken is the asking the client saw: the answer lands only on that
     * one. Read once and bound here, it closes the gap between a client's
     * click and a daemon's re-issue of the same id (`reissued`), which a token
     * read from the file at write time could not.
     *
     * @return array{status: string, reply?: string} status is `answered`,
     *         `already` (with the winning `reply`), `reissued`, or `unknown`
     */
    public function answerAsk(string $bgId, string $askId, string $reply, string $note, string $askToken, bool $byUser = false, string $scope = '', string $pattern = ''): array
    {
        if ($reply === BackgroundPermissionRelay::REPLY_ALWAYS && $this->question($bgId, $askId, $askToken)?->offers(PermissionReply::Always) !== true) {
            $reply = BackgroundPermissionRelay::REPLY_ONCE;
        }
        if ($reply !== BackgroundPermissionRelay::REPLY_ALWAYS) {
            $scope = $pattern = '';
        }
        $settled = $this->answeredAsks[$askId] ?? null;
        if ($settled === self::CANCELLED_REPLY || $settled === self::TIMED_OUT_REPLY) {
            // Dead questions answer nothing: cancelled died with its session,
            // timed-out with its window — nobody is polling an answer any more.
            return ['status' => 'unknown'];
        }
        $session = $this->supervisor->session($bgId);
        if ($session === null || $session->isSettled()) {
            return ['status' => 'unknown'];
        }
        $openToken = null;
        foreach ($this->supervisor->permissionAsks($bgId) as $row) {
            if (($row['askId'] ?? null) === $askId) {
                $openToken = (string) ($row['askToken'] ?? '');
                break;
            }
        }
        if ($openToken === null) {
            // The ask file no longer holds this question open — it was never
            // asked, its session's channel is gone, or a settle line closed
            // it (F4). An append now reaches no reader, whichever of the
            // memos happens to still name it.
            return ['status' => 'unknown'];
        }
        if ($openToken !== $askToken) {
            // The client answered an asking the daemon has since replaced.
            return ['status' => 'reissued'];
        }
        if (($this->askTokens[$askId] ?? '') !== $openToken) {
            // F2: the memos speak for an earlier asking of this id. A fresh
            // asking answers anew, whatever the old answer was.
            unset($this->asks[$askId], $this->answeredAsks[$askId]);
            $this->askTokens[$askId] = $openToken;
            $settled = null;
        }
        if ($settled !== null) {
            return ['status' => 'already', 'reply' => $settled];
        }
        $filed = $this->fileAnswer($bgId, $askId, $openToken);
        if ($filed !== null) {
            // F3: answered before this server looked — the record IS the
            // memo, and re-answering would only append a duplicate row on a
            // question its human has already settled.
            $this->answeredAsks[$askId] = $filed;

            return ['status' => 'already', 'reply' => $filed];
        }
        $this->asks[$askId] = $bgId;
        // Bound to the asking the client saw: a re-issue landing in between
        // is a new question this answer was never given for.
        if (!$this->supervisor->answerPermissionAsk($bgId, $askId, $reply, $note, $askToken, $byUser, $scope, $pattern)) {
            return ['status' => 'unknown'];
        }

        unset($this->asks[$askId]);
        $this->answeredAsks[$askId] = $reply;
        ($this->emit)(EventType::PERMISSION_SETTLED, [
            'sessionId' => $bgId,
            'bgId' => $bgId,
            'askId' => $askId,
            'reply' => $reply,
            'note' => ChildChannel::clipNote($note),
        ]);

        return ['status' => 'answered', 'reply' => $reply];
    }

    /** @return int how many `permission.settled` (cancelled) events were emitted */
    private function cancelAsksFor(string $bgId): int
    {
        $emitted = 0;
        foreach ($this->asks as $askId => $ownerId) {
            if ($ownerId !== $bgId) {
                continue;
            }
            unset($this->asks[$askId]);
            $this->answeredAsks[$askId] = self::CANCELLED_REPLY;
            ($this->emit)(EventType::PERMISSION_SETTLED, [
                'sessionId' => $bgId,
                'bgId' => $bgId,
                'askId' => $askId,
                'cancelled' => true,
            ]);
            ++$emitted;
        }

        return $emitted;
    }

    /**
     * A relayed ask row as the wire sees it: an empty argument map must ride
     * as `{}`, not `[]` — the same object shape {@see SessionFeed::askSummary()}
     * gives a hosted session's question, so one client renders both.
     * `runOnly` says that nobody but the run can remember an `always` to it.
     *
     * @param array<string, mixed> $ask
     * @return array<string, mixed>
     */
    private function relayRow(string $bgId, array $ask): array
    {
        $parent = $this->conversationOf($bgId);
        $ask = $this->supervisor->session($bgId)?->askShown($ask) ?? $ask;
        if (\in_array(BackgroundPermissionRelay::REPLY_ALWAYS, (array) ($ask['options'] ?? []), true)
            && ($parent === null || $this->isOpen === null || !($this->isOpen)($parent))) {
            $ask['runOnly'] = true;
        }
        $arguments = $ask['arguments'] ?? [];
        $ask['arguments'] = $arguments === [] ? new \stdClass() : $arguments;
        $askedAt = \is_string($ask['requestedAt'] ?? null) ? \strtotime($ask['requestedAt']) : false;
        if ($askedAt !== false) {
            $ask['askedAt'] = $askedAt;
        }

        return $ask;
    }

    /**
     * One relayed question as the broadcast that announces it: the session-scope
     * ask data with the background id wearing the `sessionId` name, so every
     * client can answer it with `permission.respond` exactly as it would an
     * open session's question.
     *
     * @param array<string, mixed> $ask
     */
    private function emitAsk(string $bgId, array $ask): int
    {
        ($this->emit)(EventType::PERMISSION_ASKED, ['sessionId' => $bgId, 'bgId' => $bgId, ...$this->relayRow($bgId, $ask)]);

        return 1;
    }
}

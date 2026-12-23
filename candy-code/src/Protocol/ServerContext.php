<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use SugarCraft\Code\Backend\PendingClientCall;
use SugarCraft\Code\Host\BackgroundEvents;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Host\SessionDirectory;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Host\ServedMcpLogins;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Server\ErrorLog;
use SugarCraft\Code\Server\Push\PushSubscriptionStore;
use SugarCraft\Code\Server\Push\VapidKeys;
use SugarCraft\Code\Server\Push\WebPushSender;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Workspace\PrStatusCache;

/**
 * What every `candy-code.v1` method reaches: the workspace's
 * {@see SessionHub}, the server's {@see ServerConfig}, the clients connected
 * now, one {@see SessionFeed} per open session, and the server's own state —
 * its version, its uptime, whether it is draining.
 *
 * SESSIONS ARE DRIVEN THROUGH THE HUB (Appendix O §4.3). A method never builds
 * a {@see SessionHost} itself: {@see host()} opens one through the hub, which
 * holds the same flock lock a TUI takes, so a session open in a terminal is
 * refused here (`conflict` / `session_locked`) rather than written by two.
 *
 * WHAT EVERY CLIENT HEARS AT ONCE (roadmap O-6a). A session's own events
 * reach only the clients following it, but three things matter to every
 * client — the sidebar's status dots, the approvals drawer, the tab title —
 * so a feed offers each event it hears here ({@see heard()}): a question put
 * becomes a server-scope `permission.asked`, its settling `permission.settled`,
 * and a status change a `session.updated` carrying the session's summary.
 * A client watching one session learns of a question in another the moment
 * it is put, not at the next `server.tick`.
 *
 * MUTABLE ON PURPOSE: the live registry of one server's clients and feeds.
 */
final class ServerContext
{
    /** C-WEB-5.d: the two payload kinds the push triggers emit (data, not prose — the notification text lives in `serve.push.notify_*`). */
    public const PUSH_KIND_QUESTION = 'question';

    public const PUSH_KIND_FINISHED = 'finished';

    /** @var array<string, Client> */
    private array $clients = [];

    /** @var array<string, SessionFeed> */
    private array $feeds = [];

    /** @var array<string, array<string, SessionFollower>> session whose host was closed => who follows it on */
    private array $followers = [];

    private bool $draining = false;

    private ?BackgroundEvents $background = null;

    private bool $backgroundResolved = false;

    private ?HostRuns $runs = null;

    /**
     * C-AGT-5.f: the launch's `webhooksOut` dispatcher, resolved once from
     * the workspace service table on the first heard session event (like
     * {@see background()}'s laziness). Null is dark — no setting, no egress.
     */
    private ?\SugarCraft\Code\Automation\WebhookDispatcher $outboundWebhooks = null;

    private bool $outboundWebhooksResolved = false;

    /**
     * code-chat P1 step 5 (GAP-3): the plugin-channel registry, resolved once
     * from the workspace service table on the first heard session event (the
     * same laziness as {@see $outboundWebhooks}). Null is dark — no channel
     * booted, no subscriber delivery.
     */
    private ?\SugarCraft\Code\Channels\ChannelRegistry $channelRegistry = null;

    private bool $channelRegistryResolved = false;

    /**
     * C-AGT-5.f: per-session turn bookkeeping for the outbound
     * `turn.completed` delivery — the served event stream does not carry a
     * turn's duration or tool-call total (TURN_STARTED gives the start,
     * TURN_COMPLETED only a stop reason), so the feed listener counts
     * `tool.started` events between them, the same window the TUI's settle
     * re-derives from its transcript.
     *
     * @var array<string, array{startedMs: int, tools: int}>
     */
    private array $webhookTurns = [];

    /**
     * C-WEB-5.d: the Web Push trio — rows, sender, and the VAPID pair behind
     * it. Resolved once from the launch's state dir on first use (the same
     * laziness as {@see $outboundWebhooks}); tests inject the first two
     * through {@see new()}. A server that never sees a subscription mints no
     * key and dials nothing.
     */
    private ?VapidKeys $pushVapid = null;

    /** @var (\Closure(?float): void)|null */
    private ?\Closure $shutdown = null;

    private readonly float $startedAt;

    /** Random, and another one in every process: how a client tells a restarted server from a broken line. */
    private readonly string $bootId;

    /** Whole-second stamp of the last loop advance (C-AGT-1.b), null until the first. */
    private ?int $loopTickAt = null;

    /**
     * @param \Closure(): float          $clock
     * @param (\Closure(string): void)|null $log the server's log sink; internal failures reach the client as codes only, the cause comes here (ISS-057)
     */
    private function __construct(
        private readonly SessionHub $hub,
        private readonly ServerConfig $config,
        private readonly string $version,
        private readonly LoopInterface $loop,
        private readonly \Closure $clock,
        private readonly ?\Closure $log = null,
        private ?PushSubscriptionStore $pushStore = null,
        private ?WebPushSender $pushSender = null,
    ) {
        $this->startedAt = ($this->clock)();
        $this->bootId = \bin2hex(\random_bytes(8));

        // ISS-004: the host-side `/bg` (and `/fork`) spawn through this same
        // supervisor and name no mode of their own — bg.spawn carries the
        // admitted mode on every call, and this default makes the slash
        // command's path spawn in it too. A mode the launch would not admit
        // (constructible only around problems(), never through a real boot)
        // downgrades to `default`, whose asks the daemon's no-terminal
        // approver refuses: fail closed, never into the daemon's documented
        // bypass default. A local TUI builds no ServerContext at all, so its
        // supervisor keeps the pre-ISS-004 daemon default untouched.
        $admitted = $config->admitsPermissionMode($config->permissionMode)
            ? $config->permissionMode
            : PermissionMode::Default;
        $hub->workspace()->backgroundSupervisor?->setSpawnPermissionMode($admitted);
    }

    /**
     * @param (\Closure(): float)|null       $clock
     * @param (\Closure(string): void)|null  $log
     * @param PushSubscriptionStore|null     $pushStore C-WEB-5.d test seam: the subscription rows to notify from; null opens the launch's own state dir
     * @param WebPushSender|null             $pushSender C-WEB-5.d test seam: the sender the triggers use; null builds one over the state dir's VAPID pair
     */
    public static function new(
        SessionHub $hub,
        ServerConfig $config,
        string $version = 'dev',
        ?LoopInterface $loop = null,
        ?\Closure $clock = null,
        ?\Closure $log = null,
        ?PushSubscriptionStore $pushStore = null,
        ?WebPushSender $pushSender = null,
    ): self {
        return new self($hub, $config, $version, $loop ?? Loop::get(), $clock ?? static fn (): float => \microtime(true), $log, $pushStore, $pushSender);
    }

    public function hub(): SessionHub
    {
        return $this->hub;
    }

    /**
     * One swallowed internal failure, rendered for the server log (ISS-057).
     * Callers that hide the cause from the client — the `-32099` arm of the
     * dispatcher — owe it a line here; without a sink the failure stays
     * exactly as silent as it was before.
     */
    public function logError(\Throwable $e, string $prefix = 'internal error'): void
    {
        if ($this->log === null) {
            return;
        }
        ($this->log)(ErrorLog::line($e, $prefix));
    }

    /**
     * One already-rendered audit line for the server log: the
     * caller composed the facts — a human keystroke is recorded by its shape
     * (method, session, shell, client, principal, byte count) and never by
     * its bytes. Without a sink the line falls exactly as silent as an
     * unlogged error does under {@see logError()}.
     */
    public function logLine(string $line): void
    {
        if ($this->log === null) {
            return;
        }
        ($this->log)($line);
    }

    public function config(): ServerConfig
    {
        return $this->config;
    }

    public function version(): string
    {
        return $this->version;
    }

    public function loop(): LoopInterface
    {
        return $this->loop;
    }

    /** @return \Closure(): float */
    public function clock(): \Closure
    {
        return $this->clock;
    }

    public function uptimeSeconds(): int
    {
        return (int) (($this->clock)() - $this->startedAt);
    }

    /** The workspace's session store when it keeps metadata, else null. */
    public function store(): ?EnhancedSessionStore
    {
        $store = $this->hub->workspace()->sessionStore;

        return $store instanceof EnhancedSessionStore ? $store : null;
    }

    /**
     * The workspace's background sessions as `bg.*` events broadcast to every
     * client (roadmap O-4b), built on first use; null when the workspace
     * supervises none. The {@see Dispatcher} boots it — re-adopting what an
     * earlier server left running — and polls it.
     */
    public function background(): ?BackgroundEvents
    {
        if (!$this->backgroundResolved) {
            $this->backgroundResolved = true;
            $workspace = $this->hub->workspace();
            if ($workspace->backgroundSupervisor !== null) {
                $this->background = BackgroundEvents::new(
                    $workspace->backgroundSupervisor,
                    $workspace->root,
                    function (string $type, array $data): void {
                        $this->broadcast(EventEnvelope::server($type, $data));
                    },
                    // AUT-1: `serve` is a cron HOST. The same row a TUI's pump
                    // eyes rides this poll too; the per-row file lock decides
                    // which process fires it, so two hosts on one home get one
                    // fire. Fired sessions are ordinary daemons, so their
                    // `bg.started` rows come from this poll's own status diff.
                    $workspace->service(\SugarCraft\Code\Background\ScheduleRegistry::class),
                    $workspace->agentManager,
                    // C-AGT-5.f: the schedule verdicts this pump makes reach
                    // `webhooksOut` subscribers through the same dispatcher
                    // the TUI's pump uses — one queue per launch.
                    $workspace->service(\SugarCraft\Code\Automation\WebhookDispatcher::class),
                    $this->deliverBackgroundResult(...),
                    fn (PendingAsk $ask, string $sessionId): bool => $this->hub->get($sessionId)?->isGranted($ask) === true,
                    fn (string $sessionId): bool => $this->hub->get($sessionId) !== null,
                );
            }
        }

        return $this->background;
    }

    /** What this server's sessions run outside their turns: background agents, `/bg` sessions, workflows and their steps. */
    public function runs(): HostRuns
    {
        return $this->runs ??= HostRuns::new($this->hub->workspace(), function (string $sessionId, array $progress): bool {
            $host = $this->hub->get($sessionId);
            $host?->announce(SessionEvent::new(SessionEvent::WORKFLOW_PROGRESS, $progress, $sessionId));

            return $host !== null;
        }, fn (string $sessionId): ?SessionHost => $this->hub->get($sessionId));
    }

    /**
     * Hand settled $sessions' results, as one message, to the agent of open
     * conversation $sessionId, the way the TUI hands them to its own:
     * steered into the running turn, read at its next step boundary and
     * held as a follow-up until then, or sent as a new turn when none runs —
     * admitted like
     * `bg.inject` with `delivery: "steer"`, `@path` tokens left as text.
     *
     * @return bool|null true once admitted, false when the conversation
     *         refused it (a spend cap, a hook), null when it cannot be tried
     *         now: the conversation is not open, the server is draining, or
     *         it is at its concurrent-turn limit
     *
     * @param list<\SugarCraft\Code\Background\BackgroundSession> $sessions
     */
    private function deliverBackgroundResult(array $sessions, string $sessionId): ?bool
    {
        $host = $this->hub->get($sessionId);
        if ($host === null || $this->draining) {
            return null;
        }
        if (!$host->takesBackgroundResults()) {
            return false;
        }
        $supervisor = $this->hub->workspace()->backgroundSupervisor;
        try {
            \SugarCraft\Code\Protocol\Methods\TurnMethods::admitOn($this, $host, \implode("\n\n", \array_map(
                static fn (\SugarCraft\Code\Background\BackgroundSession $session): string => $session->announcement(
                    stillRunning: $supervisor?->runningCountFor($sessionId),
                ),
                $sessions,
            )), \SugarCraft\Code\Backend\QueueMode::Steer, null, false, notice: true);
        } catch (RpcError $e) {
            return $e->kind === 'too_many_turns' ? null : false;
        } catch (\Throwable $e) {
            // Refused for good: a submission that throws now throws next poll too.
            $this->logError($e, 'background result delivery failed');

            return false;
        }

        return true;
    }

    // ── lifecycle ──────────────────────────────────────────────────────

    /**
     * What `server.shutdown` (and a drain) calls: the serve loop's own stop.
     *
     * @param \Closure(?float): void $shutdown given the drain seconds the client asked for
     */
    public function onShutdown(\Closure $shutdown): void
    {
        $this->shutdown = $shutdown;
    }

    /** @return bool whether anything was asked to stop */
    public function shutdown(?float $drainSeconds = null): bool
    {
        if ($this->shutdown === null) {
            return false;
        }
        ($this->shutdown)($drainSeconds);

        return true;
    }

    /** From now on no new turn or session is admitted. */
    public function beginDraining(): void
    {
        $this->draining = true;
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    // ── clients ────────────────────────────────────────────────────────

    public function addClient(Client $client): void
    {
        $this->clients[$client->id()] = $client;
    }

    public function removeClient(Client $client): void
    {
        unset($this->clients[$client->id()]);
        foreach ($this->feeds as $feed) {
            $feed->unsubscribe($client);
        }
        foreach (\array_keys($this->followers) as $sessionId) {
            $this->unfollow((string) $sessionId, $client);
        }
        // A registration belongs to the connection that made it —
        // the moment the socket is gone the tools are gone with it, and any
        // call already opened against them fails at once instead of waiting
        // out its deadline. Swept over every open host, not just served ones:
        // a client may have registered against a session it never subscribed.
        foreach ($this->hub->openSessionIds() as $sessionId) {
            $this->hub->get($sessionId)?->forgetClientTools($client->id());
        }
    }

    /** @return list<Client> */
    public function clients(): array
    {
        return \array_values($this->clients);
    }

    /**
     * A server-scope event to every client that said hello and may hear it
     * ({@see ClientSight::hears()}). Session lifecycle events must arrive;
     * ticks and notices may be shed under backpressure.
     */
    public function broadcast(EventEnvelope $event, bool $mustArrive = true): void
    {
        $parentOf = fn (string $bgId): ?string => $this->background?->supervisor()->session($bgId)?->parentSessionId();
        foreach ($this->clients as $client) {
            if (!$client->isInitialized() || !ClientSight::of($client)->hears($event, $parentOf)) {
                continue;
            }
            $client->emit($event, $mustArrive);
        }
    }

    public function bootId(): string
    {
        return $this->bootId;
    }

    // ── sessions ───────────────────────────────────────────────────────

    /**
     * The open host of $sessionId, opening it (and taking its lock) when the
     * hub does not hold it yet.
     *
     * A session started in another directory is refused rather than run here:
     * this process holds the settings, trust answers and permission rules of
     * its own root alone. The serve gateway routes such a session to its own
     * directory's process first, so the refusal is what a caller that came
     * round the gateway sees.
     *
     * @throws RpcError not_found for a session the store has never seen, or
     *                  one whose directory is gone (session_root_missing);
     *                  conflict / session_elsewhere for another directory's,
     *                  session_locked when another process has it open
     */
    public function host(string $sessionId): SessionHost
    {
        $open = $this->hub->get($sessionId);
        if ($open !== null) {
            return $this->hub->open($sessionId);
        }

        $store = $this->hub->workspace()->sessionStore;
        $row = $store?->session($sessionId);
        if ($store !== null && $row === null) {
            throw RpcError::notFound(\sprintf('no session %s', $sessionId), 'session_not_found');
        }
        $elsewhere = SessionProject::refusal(SessionDirectory::of($row), $this->hub->workspace()->root);
        if ($elsewhere !== null) {
            throw $elsewhere;
        }

        try {
            return $this->hub->open($sessionId);
        } catch (\RuntimeException $e) {
            throw RpcError::of(ErrorCode::Conflict, $e->getMessage(), 'session_locked');
        }
    }

    /** The feed of $host, attached on first use and re-attached if the hub replaced the host. */
    public function feedFor(SessionHost $host): SessionFeed
    {
        $sessionId = $host->sessionId();
        $feed = $this->feeds[$sessionId] ?? null;
        if ($feed !== null && $feed->host() === $host) {
            return $feed;
        }
        $followers = ($feed?->followers() ?? []) + ($this->followers[$sessionId] ?? []);
        unset($this->followers[$sessionId]);
        $feed?->detach();
        $host->refusePermissionModes($this->config->permissionModeRefusal(...));
        // A session the server opens runs in the server's mode (`default`
        // unless the operator chose otherwise), whatever the workspace gate
        // says — until a client sets its own, which a host the hub closed
        // for room and opened again keeps.
        // Never one the server refuses, not even its own misconfigured one.
        $mode = $feed?->host()->permissionMode() ?? $this->config->permissionMode;
        $host->setPermissionMode($this->config->admitsPermissionMode($mode) ? $mode : PermissionMode::Default);

        // C-WEB-1.a: a served `/model` or `/rename` changes what the session
        // summary reports without a status transition, so the feed's status
        // lane never announces it. Bind the host's summary-change hook to the
        // same server-scope broadcast a rename already rides from
        // `session.rename` — bound HERE, wherever the feed attaches, so a host
        // the hub re-opened (a fresh object for a session id the feed held) is
        // never left silent again.
        $host->onSummaryChanged(function () use ($sessionId): void {
            $this->broadcast(EventEnvelope::server(EventType::SESSION_UPDATED, $this->summaryOf($sessionId)));
        });

        // When the engine calls a client__* tool, the host opens a
        // pending call and hands it here; the announcement rides the feed the
        // very same line below attaches, so every subscriber of THIS session
        // hears it and only a client whose current registration matches
        // answers (tools.client.result names the registrationId). Bound here,
        // like the summary lane, so a hub-reopened host is never left mute.
        $host->onClientCall(function (PendingClientCall $pending, string $clientKey, string $registrationId) use ($host, $sessionId): void {
            $nowMs = (int) \floor(($this->clock)() * 1000);
            $host->announce(SessionEvent::new(SessionEvent::TOOL_CLIENT_CALL, [
                'callId' => $pending->callId,
                'registrationId' => $registrationId,
                'name' => $pending->name,
                'arguments' => $pending->arguments,
                'deadlineAt' => $nowMs + $pending->deadlineSeconds * 1000,
            ], $sessionId, null, $nowMs));
        });

        $feed = $this->feeds[$sessionId] = SessionFeed::attach(
            $host,
            $this->loop,
            $this->config->askTimeoutSeconds,
            $this->clock,
            function (SessionEvent $event) use ($sessionId): void {
                $this->heard($sessionId, $event);
                // C-AGT-5.f: the SAME stream, mirrored to `webhooksOut`
                // subscribers. Read at the feed, not in `heard()`: `heard()`
                // switches only on the types the client protocol cares
                // about, while the outbound contract (docs/SERVER.md) names
                // turn.completed and permission.asked among the events an
                // operator may subscribe to — `heard()` began switching on
                // turn.completed only at C-WEB-5.d, for the push trigger.
                $this->announceOutbound($sessionId, $event);
                // code-chat P1 step 5 (GAP-3): the third call of this feed —
                // the text-carrying in-process seam for plugin subscriber
                // channels. Zero new protocol methods or events: the envelope
                // is the one the wire already carries, and the JSON law is
                // enforced at delivery inside the registry.
                $this->feedSubscribers($sessionId, $event);
            },
            // CWPD-9: the feed swallows fan-out faults to keep its listener;
            // the cause still reaches the server log through this sink.
            $this->log,
        );
        $feed->resume($followers);

        return $feed;
    }

    /**
     * Mirror one served session event onto the launch's outbound
     * webhook dispatcher (dark without `webhooksOut`). Bookkeeping is
     * deliberately minimal — a start stamp and a tool counter per session —
     * because the dispatcher's own queue, retries and signing are the
     * delivery story; this method only decides WHAT happened, WHEN.
     */
    private function announceOutbound(string $sessionId, SessionEvent $event): void
    {
        if (!$this->outboundWebhooksResolved) {
            $this->outboundWebhooksResolved = true;
            $this->outboundWebhooks = $this->hub->workspace()
                ->service(\SugarCraft\Code\Automation\WebhookDispatcher::class);
        }
        $dispatcher = $this->outboundWebhooks;
        if ($dispatcher === null) {
            return;
        }

        switch ($event->type) {
            case SessionEvent::TURN_STARTED:
                // A serve host runs one turn at a time per session, so a
                // per-session stamp is the whole window; a second start
                // before a completed one simply re-marks the window.
                $this->webhookTurns[$sessionId] = ['startedMs' => $event->ts, 'tools' => 0];
                break;

            case SessionEvent::TOOL_STARTED:
                if (isset($this->webhookTurns[$sessionId])) {
                    ++$this->webhookTurns[$sessionId]['tools'];
                }
                break;

            case SessionEvent::PERMISSION_REQUESTED:
                $dispatcher->dispatch(\SugarCraft\Code\Automation\WebhookEvent::permissionAsked(
                    $sessionId,
                    (string) ($event->data['tool'] ?? ''),
                ));
                break;

            case SessionEvent::TURN_COMPLETED:
                $turn = $this->webhookTurns[$sessionId] ?? null;
                unset($this->webhookTurns[$sessionId]);
                $dispatcher->dispatch(\SugarCraft\Code\Automation\WebhookEvent::turnCompleted(
                    $sessionId,
                    // Milliseconds on the wire, seconds in the payload — the
                    // WebhookEvent contract speaks seconds. A completed turn
                    // with no start stamp (a feed attached mid-turn) reports
                    // 0 honestly rather than guessing.
                    $turn === null ? 0.0 : \max(0.0, (float) ($event->ts - $turn['startedMs']) / 1000.0),
                    $turn['tools'] ?? 0,
                ));
                break;
        }
    }

    /**
     * code-chat P1 step 5 (GAP-3): deliver one served session event to the
     * trusted plugin subscriber channels, text-carrying envelopes included.
     * The registry's handleEvent enforces the JSON round-trip law BEFORE any
     * delivery and refuses (with a fault line) what cannot serialize; dark
     * when no registry booted. This seam adds zero new protocol methods or
     * events — the wire protocol is untouched (gen-protocol-schema --check
     * stays green by construction).
     */
    private function feedSubscribers(string $sessionId, SessionEvent $event): void
    {
        if (!$this->channelRegistryResolved) {
            $this->channelRegistryResolved = true;
            $service = $this->hub->workspace()
                ->service(\SugarCraft\Code\Channels\ChannelRegistry::class);
            $this->channelRegistry = $service instanceof \SugarCraft\Code\Channels\ChannelRegistry
                ? $service
                : null;
        }
        $this->channelRegistry?->handleEvent($sessionId, $event, $this->log);
    }

    /**
     * A session as `session.list` and the `session.*` events describe it.
     *
     * The spend pair is read from ONE source per state (SES-1/SES-2): an
     * OPEN session reports its live in-process tracker, a closed one falls
     * back to the store's cached `cost_usd`/`cost_unpriced` — the same
     * figures the ledger folds onto the row inside its own write transaction,
     * so no query re-SUMs `usage_records` per list page. `snippet` rides only
     * on a row the hub read through the ranked body search; every other
     * summary carries null, exactly like SessionRow's own law.
     *
     * @param array<string, mixed> $row a `sessions` row
     * @return array<string, mixed>
     */
    public function summary(array $row): array
    {
        $id = (string) ($row['id'] ?? '');
        $host = $this->hub->get($id);
        // C-WEB-1.a: a served `/model` rewires the live session and never
        // touches the store row (W7a-2 keeps the provider axis unpersisted on
        // both surfaces), so the OPEN host's override names what is actually
        // answering; a closed host has no override, and the row is the whole
        // truth again — next launch resolves the saved choice through the
        // launch's own layers, exactly as the terminal's does.
        $override = $host?->modelOverride();

        return [
            'id' => $id,
            'name' => $row['name'] ?? null,
            'provider' => ($override['provider'] ?? '') !== '' ? $override['provider'] : ($row['provider'] ?? null),
            'model' => ($override['model'] ?? '') !== '' ? $override['model'] : ($row['model'] ?? null),
            // Dials of the open host's engine; a closed one has none to read.
            ...Methods\ModelMethods::dials($host?->activeBackend()),
            // C-AGT-4.c: the served /agent use choice, read off the open host
            // — the same override-only, never-persisted shape as the pair
            // above. No host, no override: null is the default-agent state.
            'agent' => $host?->primaryAgentOverride(),
            'kind' => $row['kind'] ?? null,
            'parentId' => $row['parent_id'] ?? null,
            'cwd' => $row['cwd'] ?? null,
            'createdAt' => $row['created_at'] ?? null,
            'updatedAt' => $row['last_activity'] ?? ($row['updated_at'] ?? null),
            'turns' => isset($row['turns']) ? (int) $row['turns'] : null,
            'preview' => $row['last_preview'] ?? null,
            'snippet' => $row['bodySnippet'] ?? null,
            // C-WEB-4.f: the branch-at-session-start from the row; the row is
            // the whole truth here — nothing on this path calls git.
            'branch' => $row['git_branch'] ?? null,
            // C-AGT-6.e (R13): the PR/CI read-out for the web's chips. This
            // call only registers the watch and answers what the cache's last
            // off-summary refresh stored (null until then) — the gh run never
            // happens on this path, per the step's non-blocking law.
            'pr' => PrStatusCache::observe(
                $row['git_branch'] ?? null,
                // The branch is the row's, so the checkout asked about is too.
                $row['cwd'] ?? $this->hub->workspace()->root,
                $this->loop,
            ),
            'open' => $host !== null,
            'status' => $host === null ? 'closed' : $this->feedFor($host)->status(),
            'permissionMode' => $host?->permissionMode()?->value,
            'spentUsd' => $host !== null
                ? $host->spentUsd()
                : (isset($row['cost_usd']) && \is_numeric($row['cost_usd']) ? (float) $row['cost_usd'] : null),
            'spendUnpriced' => (int) ($row['cost_unpriced'] ?? 0) !== 0,
            // C-SES-7.e: the archive tray state lives on the row; the
            // incognito state lives on the open host (a closed one left no
            // trace — that is the point).
            'archived' => ($row['archived_at'] ?? null) !== null,
            'ephemeral' => $host?->isEphemeral() === true,
            // The pin flag rides the row. Read with SessionRow's own law: the ranked/search paths hand a bool through
            // SessionRow::toArray(), the raw store paths the int column.
            'pinned' => (int) ($row['pinned'] ?? 0) !== 0,
        ];
    }

    /**
     * The summary of $sessionId, read from the store (a bare row when it keeps none).
     *
     * @return array<string, mixed>
     */
    public function summaryOf(string $sessionId): array
    {
        $row = $this->hub->workspace()->sessionStore?->session($sessionId) ?? ['id' => $sessionId];
        if (($row['name'] ?? null) === null) {
            // C-SES-7.e: an incognito session has no store row at all, and a
            // name given to `session.create {ephemeral:true}` rides the open
            // host instead; for every other session this answers null and
            // leaves the row as it was.
            $row['name'] = $this->hub->get($sessionId)?->ephemeralName();
        }

        return $this->summary($row);
    }

    /**
     * One event a session's feed heard, made server-scope when every client
     * should know of it — whether or not it follows the session.
     */
    private function heard(string $sessionId, SessionEvent $event): void
    {
        switch ($event->type) {
            case SessionEvent::PERMISSION_REQUESTED:
                $this->broadcast(EventEnvelope::server(EventType::PERMISSION_ASKED, ['sessionId' => $sessionId, ...$event->data]));
                $this->pushNotify($sessionId, self::PUSH_KIND_QUESTION);
                break;

            case SessionEvent::TURN_COMPLETED:
                $this->pushNotify($sessionId, self::PUSH_KIND_FINISHED);
                break;

            case SessionEvent::PERMISSION_RESOLVED:
                $this->broadcast(EventEnvelope::server(EventType::PERMISSION_SETTLED, \array_filter([
                    'sessionId' => $sessionId,
                    'askId' => $event->data['askId'] ?? null,
                    'reply' => $event->data['reply'] ?? null,
                    'cancelled' => $event->data['cancelled'] ?? null,
                ], static fn (mixed $value): bool => $value !== null)));
                break;

            case SessionEvent::SESSION_STATUS:
                $this->broadcast(EventEnvelope::server(EventType::SESSION_UPDATED, $this->summaryOf($sessionId)));
                break;

            case SessionEvent::MESSAGE_CREATED:
                $created = $event->data['createdSessionId'] ?? null;
                if (\is_string($created)) {
                    $this->broadcast(EventEnvelope::server(EventType::SESSION_CREATED, $this->summaryOf($created)));
                }
                break;
        }
    }

    /**
     * The launch's push rows: the injected seam if one exists, else
     * `push.json` opened over the serve state dir (0700 owner-only, re-
     * verified by {@see PrivateRetainedDir} on every read and write).
     */
    public function pushStore(): PushSubscriptionStore
    {
        return $this->pushStore ??= PushSubscriptionStore::forStateDir($this->config->stateDir);
    }

    /** The sender the triggers dial through: the injected seam, or the state dir's minted-once VAPID pair. */
    public function pushSender(): WebPushSender
    {
        return $this->pushSender ??= WebPushSender::new($this->pushVapidKeys());
    }

    /** The VAPID pair behind the sender and `push.vapidKey`, minted once per process. */
    public function pushVapidKeys(): VapidKeys
    {
        return $this->pushVapid ??= VapidKeys::new($this->config->stateDir);
    }

    /** @return string the base64url 65-octet public point the browser passes to PushManager.subscribe() */
    public function pushVapidPublicKey(): string
    {
        return $this->pushVapidKeys()->publicKeyBase64Url();
    }

    /**
     * C-WEB-5.d: one redacted Web Push notification per qualifying event.
     *
     * THE FOLLOWED-SESSION LAW: push answers absence, not redundancy — a
     * session any client is actively following is on screen already, so the
     * feed's subscriber count gates every send. THE SEND IS NEVER SYNC: the
     * sender hands back a promise the loop settles; this method starts the
     * dial and returns. A delivery whose push service says the subscription
     * is gone (404/410) drops its row — the browser re-subscribes through
     * `push.subscribe` if it still cares. Payloads are the design's redacted
     * generic text; the session title rides only for rows whose owner opted
     * in at subscribe time.
     */
    private function pushNotify(string $sessionId, string $kind): void
    {
        $entries = $this->pushStore()->entries();
        if ($entries === []) {
            return;
        }

        $feed = $this->feeds[$sessionId] ?? null;
        if ($feed !== null && $feed->subscriberCount() > 0) {
            return;
        }

        $body = Lang::t($kind === self::PUSH_KIND_QUESTION ? 'serve.push.notify_question' : 'serve.push.notify_completed');
        $title = null;
        foreach ($entries as $entry) {
            if ($entry['withName']) {
                $title = (string) ($this->summaryOf($sessionId)['name'] ?? '');
                $title = $title === '' ? null : $title;
                break;
            }
        }

        $sender = $this->pushSender();
        foreach ($entries as $entry) {
            $payload = (string) \json_encode(\array_filter([
                'kind' => $kind,
                'body' => $body,
                'sessionId' => $sessionId,
                'title' => $entry['withName'] ? $title : null,
            ], static fn (mixed $value): bool => $value !== null));
            $endpoint = $entry['subscription']->endpoint;
            $principal = $entry['principal'];
            $sender->send($entry['subscription'], $payload)->then(
                function (int $status) use ($endpoint, $principal): void {
                    if (WebPushSender::subscriptionIsGone($status)) {
                        $this->pushStore()->remove($endpoint, $principal);
                    }
                },
                function (\Throwable $problem): void {
                    // A push failure costs a notification, never the event
                    // that earned it: the cause reaches the server log.
                    $this->logError($problem, 'web push delivery failed');
                },
            );
        }
    }

    /** The feed of an open session, without opening anything. */
    public function feed(string $sessionId): ?SessionFeed
    {
        $host = $this->hub->get($sessionId);

        return $host === null ? null : $this->feedFor($host);
    }

    /**
     * The feeds $client follows, without opening or attaching anything.
     *
     * @return list<SessionFeed>
     */
    public function followedBy(Client $client): array
    {
        $followed = [];
        foreach ($this->feeds as $feed) {
            if ($feed->isSubscribed($client)) {
                $followed[] = $feed;
            }
        }

        return $followed;
    }

    /** @return list<string> the sessions $client follows, those that are closed at the moment last */
    public function sessionsFollowedBy(Client $client): array
    {
        $ids = \array_map(static fn (SessionFeed $feed): string => $feed->sessionId(), $this->followedBy($client));
        foreach ($this->followers as $sessionId => $followers) {
            if (isset($followers[$client->id()])) {
                $ids[] = (string) $sessionId;
            }
        }

        return $ids;
    }

    /** @return bool whether $client followed $sessionId, open or closed */
    public function unfollow(string $sessionId, Client $client): bool
    {
        $waits = isset($this->followers[$sessionId][$client->id()]);
        unset($this->followers[$sessionId][$client->id()]);
        if (($this->followers[$sessionId] ?? null) === []) {
            unset($this->followers[$sessionId]);
        }

        // Not feed(): that of a host closed a moment ago still stands, and hands its followers on.
        return (($this->feeds[$sessionId] ?? null)?->unsubscribe($client) ?? false) || $waits;
    }

    /**
     * The host of $sessionId was closed, and the session is still there: whoever follows it
     * hears it again once it is opened, which may be for one of them. An incognito session
     * is never opened again.
     */
    public function hostClosed(string $sessionId): void
    {
        $feed = $this->feeds[$sessionId] ?? null;
        if ($feed === null) {
            return;
        }
        $followers = $feed->host()->isEphemeral() ? [] : $feed->followers();
        $this->dropFeed($sessionId);
        if ($followers !== []) {
            $this->followers[$sessionId] = $followers;
        }
    }

    /** Forget $sessionId's feed and whoever follows it. */
    public function dropFeed(string $sessionId): void
    {
        unset($this->followers[$sessionId]);
        ($this->feeds[$sessionId] ?? null)?->detach();
        unset($this->feeds[$sessionId]);
        // C-WEB-1.a: the summary hook lives exactly as long as the feed that
        // bound it — a host released from following announces nothing, the
        // same silence its missing status lane keeps.
        $this->hub->get($sessionId)?->onSummaryChanged(null);
        // Same lifetime for the client-call relay — with no feed
        // there is no subscriber to ask, and the engine's own deadline is the
        // answer path again (the pending call settles as an error on expiry).
        $this->hub->get($sessionId)?->onClientCall(null);
        // CWPD-10: same lifetime for the C-AGT-5.f outbound webhook turn
        // stamp. TURN_COMPLETED is the only other place the row clears, and a
        // host dropped mid-turn never emits one — without this unset the
        // ledger grows one row per dropped-mid-turn session, forever.
        unset($this->webhookTurns[$sessionId]);
    }

    /** Detach every feed (the server is stopping). */
    public function dropFeeds(): void
    {
        foreach (\array_keys($this->feeds) as $sessionId) {
            $this->dropFeed((string) $sessionId);
        }
        $this->followers = [];
    }

    /** How many open sessions have a turn in flight. */
    public function turnsRunning(): int
    {
        $running = 0;
        foreach ($this->hub->openSessionIds() as $sessionId) {
            if ($this->hub->get($sessionId)?->isBusy() === true) {
                $running++;
            }
        }

        return $running;
    }

    /**
     * What this process keeps going beside its turns: running background
     * agents and workflows, whose results it delivers, and what ends with it:
     * running background shells and the `/loop`s of its open sessions.
     */
    public function backgroundRunning(): int
    {
        $workspace = $this->hub->workspace();
        $running = $workspace->backgroundSupervisor === null ? 0 : \count($workspace->backgroundSupervisor->liveSessions());
        $schedules = $workspace->service(\SugarCraft\Code\Background\ScheduleRegistry::class);
        if ($schedules instanceof \SugarCraft\Code\Background\ScheduleRegistry) {
            foreach ($schedules->all() as $schedule) {
                if ($schedule->sessionId !== null && $schedule->enabled && $this->hub->isOpen($schedule->sessionId)) {
                    $running++;
                }
            }
        }
        $shells = $workspace->service(\SugarCraft\Code\Background\BackgroundShellRegistry::class);
        if ($shells instanceof \SugarCraft\Code\Background\BackgroundShellRegistry) {
            foreach ($shells->ids() as $id) {
                if (($shells->status($id)['state'] ?? null) === 'running') {
                    $running++;
                }
            }
        }

        return $running;
    }

    /**
     * Fold every running turn's live events (the host's tick). Also notices a
     * host the hub evicted, and ends its feed.
     *
     * C-AGT-1.b adds the served `/loop` advance: every OPEN host gets its
     * {@see \SugarCraft\Code\Host\SessionHost::tick()} — not only busy ones,
     * because an idle session is exactly when a due loop wants to run. The
     * whole sweep rides this pump's own clock at most once per wall-second
     * ($loopTickAt), so a fast caller cannot spin loops faster than their
     * cadence; no per-row timer is ever minted (E646). The TUI pump is
     * unchanged — this path exists only because a served session has no Chat
     * instance to run {@see \SugarCraft\Code\Chat::pumpSchedules()}.
     */
    public function pump(): void
    {
        $now = (int) (($this->clock)());
        $fireLoops = $now !== $this->loopTickAt;
        if ($fireLoops) {
            $this->loopTickAt = $now;
        }
        // A background launch's handshake and a stop's rungs advance only when their
        // supervisor is ticked. Driving them here, at this pump's 50 ms cadence rather
        // than the 2 s background poll, answers bg.spawn and bg.stop promptly; a stop
        // left to the poll would let its acknowledgement window lapse before the first
        // read and escalate a graceful stop to SIGTERM.
        $supervisor = $this->background()?->supervisor();
        $supervisor?->advanceSpawns();
        $supervisor?->advanceStops();
        foreach ($this->hub->openSessionIds() as $sessionId) {
            $host = $this->hub->get($sessionId);
            if ($host === null) {
                continue;
            }
            if ($fireLoops) {
                $host->tick($now);
            }
            if ($host->isBusy()) {
                $this->feedFor($host);
                $host->pump();
            }
        }
        foreach (\array_keys($this->feeds) as $sessionId) {
            if (!$this->hub->isOpen((string) $sessionId)) {
                $this->hostClosed((string) $sessionId);
            }
        }
        // C-MCP-4.c: served-login beats — rows Chat would print on its own
        // subscription ride this pump instead. A row whose session closed
        // mid-login has nowhere to go and is dropped; the watch still ends on
        // the child's final beat, and children self-exit after their own wait
        // bound, so no watch lives forever.
        foreach (ServedMcpLogins::pollDue() as [$sessionId, $row]) {
            $this->hub->get($sessionId)?->appendNotice($row);
        }
    }
}

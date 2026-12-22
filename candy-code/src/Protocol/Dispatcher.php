<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;
use Ratchet\RFC6455\Messaging\Frame;
use SugarCraft\Code\Host\BackgroundEvents;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Protocol\Methods\AgentsMethods;
use SugarCraft\Code\Protocol\Methods\BgMethods;
use SugarCraft\Code\Protocol\Methods\CheckpointMethods;
use SugarCraft\Code\Protocol\Methods\ClientToolMethods;
use SugarCraft\Code\Protocol\Methods\CommandMethods;
use SugarCraft\Code\Protocol\Methods\ContextMethods;
use SugarCraft\Code\Protocol\Methods\FilesMethods;
use SugarCraft\Code\Protocol\Methods\FsMethods;
use SugarCraft\Code\Protocol\Methods\McpMethods;
use SugarCraft\Code\Protocol\Methods\MemoryMethods;
use SugarCraft\Code\Protocol\Methods\ModelMethods;
use SugarCraft\Code\Protocol\Methods\PermissionMethods;
use SugarCraft\Code\Protocol\Methods\PushMethods;
use SugarCraft\Code\Protocol\Methods\ServerMethods;
use SugarCraft\Code\Protocol\Methods\SchedulesMethods;
use SugarCraft\Code\Protocol\Methods\SessionMethods;
use SugarCraft\Code\Protocol\Methods\SessionTreeMethods;
use SugarCraft\Code\Protocol\Methods\SettingsMethods;
use SugarCraft\Code\Protocol\Methods\ShellsMethods;
use SugarCraft\Code\Protocol\Methods\TodoMethods;
use SugarCraft\Code\Protocol\Methods\TokenMethods;
use SugarCraft\Code\Protocol\Methods\WorkflowMethods;
use SugarCraft\Code\Protocol\Methods\WorkspaceMethods;
use SugarCraft\Code\Protocol\Methods\MediaMethods;
use SugarCraft\Code\Protocol\Methods\ToolMethods;
use SugarCraft\Code\Protocol\Methods\TurnMethods;
use SugarCraft\Code\Protocol\Methods\UsageMethods;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\Code\Server\Ws\MessageHandler;
use SugarCraft\Code\Server\Ws\Outbox;
use SugarCraft\McpClient\Protocol\JsonRpc;
use SugarCraft\ServeProtocol\Protocol;

/**
 * The `candy-code.v1` protocol (roadmap O-3b, Appendix O §6): the
 * {@see MessageHandler} the WebSocket transport hands every message to.
 *
 * WHAT A MESSAGE GOES THROUGH, in order:
 *  1. before `server.hello`, a message over {@see MAX_PRE_HELLO_BYTES} closes
 *     the socket (1009), and any request other than the hello is answered
 *     `-32002 not_initialized` and closed with {@see CLOSE_NOT_INITIALIZED};
 *  2. a message over `ServerConfig::MAX_CLIENT_FRAME_BYTES` closes the socket
 *     (1009) — no real Connection can even deliver one (CWPD-1);
 *  3. the client's send-byte meter (burst = one ceiling frame, 8 MiB/s refill)
 *     refuses over-budget wire with `-32011 rate_limited` BEFORE the decode,
 *     so undecoded bytes never reach the parser (CWPD-1);
 *  4. the JSON-RPC 2.0 decode ({@see JsonRpc}): depth-capped, id kept as sent;
 *  5. the client's request budget (50/s, burst 200) — `-32011 rate_limited`;
 *  6. the method's existence (`-32601`), the scope it needs (`-32003`), and
 *     its params against the published schema (`-32602`, naming the field);
 *  7. an `idempotencyKey` on a side-effecting method: a retry gets the
 *     original answer (5 min, 1,000 per principal — {@see IdempotencyCache});
 *  8. the method, whose {@see RpcError} becomes the error object and whose
 *     any other failure becomes `-32099 internal` without its message. A
 *     method may answer with a promise (a launch that waits on its daemon):
 *     the answer goes out when it settles, and a retry of an in-flight
 *     idempotent call shares that promise rather than starting a second run.
 * A notification (no `id`) runs the same way and is never answered.
 *
 * EVENTS GO OUT THROUGH EACH CLIENT'S {@see Outbox}, never straight onto the
 * socket — that is what keeps a slow client from stalling a turn (§6.9).
 *
 * THE HOST'S TICK. While the dispatcher runs, every {@see PUMP_INTERVAL_SECONDS}
 * each running turn's live events are folded ({@see ServerContext::pump()}) —
 * how a permission question reaches a client while the child waits on it —
 * and every {@see TICK_INTERVAL_SECONDS} a `server.tick` tells clients the
 * server is alive.
 *
 * BACKGROUND SESSIONS AT BOOT (roadmap O-4b). {@see start()} re-adopts the
 * `/bg` daemons an earlier server or TUI of this root left running
 * ({@see BackgroundEvents::boot()}, the server's caller of
 * `BackgroundSupervisor::reconnect()`), and from then on polls the
 * workspace's supervisor every {@see BackgroundEvents::POLL_SECONDS} for the
 * `bg.*` events.
 */
final class Dispatcher implements MessageHandler
{
    /** The protocol major this dispatcher speaks. */
    public const PROTOCOL = ServerConfig::PROTOCOL_MAJOR;

    /** Appendix O §6.2: frames before the hello are capped. */
    public const MAX_PRE_HELLO_BYTES = 65_536;

    /** Appendix O §6.1: requests a client may have in flight. */
    public const MAX_INFLIGHT = 64;

    /** Appendix O §6.1: the largest message this server sends. */
    public const MAX_SERVER_FRAME_BYTES = Protocol::MAX_SERVER_FRAME_BYTES;

    /**
     * The bytes a result frame adds around its value when the id is null:
     * `{"jsonrpc":"2.0","id":null,"result":` plus the closing brace. The in-process door
     * measures a result by this rather than building the frame.
     */
    private const FRAME_OVERHEAD_BYTES = 37;

    /** Appendix O §6.2: `limits.tickIntervalMs`. */
    public const TICK_INTERVAL_SECONDS = 15.0;

    /** How often running turns' live events are folded. */
    public const PUMP_INTERVAL_SECONDS = 0.05;

    /** How often a drain looks whether the running turns have settled. */
    public const DRAIN_POLL_SECONDS = 0.1;

    /** Appendix O §6.2: the close code for a client that skipped the hello. */
    public const CLOSE_NOT_INITIALIZED = 4002;

    /**
     * The legacy bucket every credential was kept under before viewer grants
     * existed (D-9, reviews-1103). Owner-class doors (bearer, subprotocol,
     * ticket, cookie) still answer from this stable slot; each viewer grant
     * hashes to a bucket of its own so a cached answer can never replay across
     * principals.
     */
    private const OWNER = 'owner';

    /** @var array<string, Client> */
    private array $clients = [];

    /**
     * Idempotent calls whose answer is still a pending promise, keyed as the
     * cache keys them. A retry that lands before the first settles joins it.
     *
     * @var array<string, PromiseInterface<mixed>>
     */
    private array $inFlight = [];

    private ?TimerInterface $pumpTimer = null;

    private ?TimerInterface $tickTimer = null;

    private ?TimerInterface $drainTimer = null;

    private ?TimerInterface $backgroundTimer = null;

    private bool $stopped = false;

    private function __construct(
        private readonly ServerContext $context,
        private readonly MethodRegistry $methods,
        private readonly IdempotencyCache $idempotency,
    ) {
    }

    /**
     * A dispatcher over $context answering every method of the v1 roster
     * ({@see methods()}), or $methods when given.
     */
    public static function new(ServerContext $context, ?MethodRegistry $methods = null, ?IdempotencyCache $idempotency = null): self
    {
        return new self($context, $methods ?? self::methods(), $idempotency ?? IdempotencyCache::new($context->clock()));
    }

    /** The v1 method roster, one class per namespace. */
    public static function methods(): MethodRegistry
    {
        $registry = MethodRegistry::new();
        ServerMethods::register($registry);
        SessionMethods::register($registry);
        SessionTreeMethods::register($registry);
        TurnMethods::register($registry);
        PermissionMethods::register($registry);
        CommandMethods::register($registry);
        ModelMethods::register($registry);
        McpMethods::register($registry);
        SettingsMethods::register($registry);
        MemoryMethods::register($registry);
        TokenMethods::register($registry);
        ContextMethods::register($registry);
        AgentsMethods::register($registry);
        BgMethods::register($registry);
        SchedulesMethods::register($registry);
        ShellsMethods::register($registry);
        CheckpointMethods::register($registry);
        FilesMethods::register($registry);
        FsMethods::register($registry);
        ToolMethods::register($registry);
        ClientToolMethods::register($registry);
        MediaMethods::register($registry);
        TodoMethods::register($registry);
        WorkspaceMethods::register($registry);
        WorkflowMethods::register($registry);
        UsageMethods::register($registry);
        PushMethods::register($registry);

        return $registry;
    }

    public function context(): ServerContext
    {
        return $this->context;
    }

    public function registry(): MethodRegistry
    {
        return $this->methods;
    }

    /**
     * Arm the host tick and the liveness tick, re-adopt the background
     * sessions an earlier process left running, and arm their poll.
     * Idempotent.
     */
    public function start(): void
    {
        if ($this->stopped) {
            return;
        }
        $loop = $this->context->loop();
        $this->pumpTimer ??= $loop->addPeriodicTimer(self::PUMP_INTERVAL_SECONDS, fn () => $this->guarded('pump tick', fn () => $this->context->pump()));
        $background = $this->context->background();
        if ($this->backgroundTimer === null) {
            $background?->boot();
            $runs = $this->context->runs();
            $this->backgroundTimer = $loop->addPeriodicTimer(BackgroundEvents::POLL_SECONDS, function () use ($background, $runs): void {
                $this->guarded('background poll', static fn () => $background?->poll());
                // After it: what settled a session just now also ends its run.
                $this->guarded('run poll', static fn () => $runs->poll());
            });
        }
        $this->tickTimer ??= $loop->addPeriodicTimer(self::TICK_INTERVAL_SECONDS, fn () => $this->guarded('server tick', function (): void {
            $this->context->broadcast(EventEnvelope::server(EventType::SERVER_TICK, [
                'now' => (int) \floor(($this->context->clock())() * 1000),
                'turnsRunning' => $this->context->turnsRunning(),
            ]), false);
        }));
    }

    /**
     * A Loop-registered callback must never unwind `Loop::run()`: one throw
     * would end the daemon for every client. The cause goes to the server log
     * and this tick's work is dropped; the timer stays armed for the next one.
     *
     * @param \Closure(): mixed $body the work; whatever it returns is dropped
     */
    private function guarded(string $where, \Closure $body): void
    {
        try {
            $body();
        } catch (\Throwable $e) {
            try {
                $this->context->logError($e, $where . ' failed');
            } catch (\Throwable) {
                // A failing log sink must not take the loop down either.
            }
        }
    }

    /**
     * Drain before stopping (carried from W6 to O-3b; `server.drainSeconds`):
     * from now on no turn or session is admitted (`draining`), every client
     * is told the server is going and for how long (`server.shutdown` with
     * `graceSeconds`), and $then runs once the turns in flight have settled —
     * or when $seconds have passed, whichever is first. With nothing running,
     * or $seconds at 0, $then runs now. Calling it again while a drain waits
     * cuts the wait short. The turns still running when $then runs are the
     * caller's to cancel.
     *
     * @param \Closure(bool): void $then told whether every turn settled in time
     */
    public function drain(float $seconds, \Closure $then, string $reason = 'server shutting down'): void
    {
        if ($this->drainTimer !== null) {
            $this->context->loop()->cancelTimer($this->drainTimer);
            $this->drainTimer = null;
            $then($this->context->turnsRunning() === 0);

            return;
        }

        $this->context->beginDraining();
        if ($seconds <= 0.0 || $this->context->turnsRunning() === 0) {
            $then(true);

            return;
        }

        $this->context->broadcast(EventEnvelope::server(EventType::SERVER_SHUTDOWN, ['reason' => $reason, 'graceSeconds' => $seconds]), false);
        $clock = $this->context->clock();
        $deadline = $clock() + $seconds;
        $this->drainTimer = $this->context->loop()->addPeriodicTimer(self::DRAIN_POLL_SECONDS, fn () => $this->guarded('drain poll', function () use ($then, $clock, $deadline): void {
            $idle = $this->context->turnsRunning() === 0;
            if (!$idle && $clock() < $deadline) {
                return;
            }
            if ($this->drainTimer !== null) {
                $this->context->loop()->cancelTimer($this->drainTimer);
                $this->drainTimer = null;
            }
            $then($idle);
        }));
    }

    /** Whether a drain is waiting on running turns. */
    public function isDraining(): bool
    {
        return $this->drainTimer !== null;
    }

    /**
     * Tell every client the server is going (`server.shutdown`), then cancel
     * the ticks and detach every feed. The sockets are the transport's to close.
     */
    public function stop(string $reason = 'server shutting down', float $graceSeconds = 0.0): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->context->broadcast(EventEnvelope::server(EventType::SERVER_SHUTDOWN, ['reason' => $reason, 'graceSeconds' => $graceSeconds]), false);
        $loop = $this->context->loop();
        foreach ([$this->pumpTimer, $this->tickTimer, $this->drainTimer, $this->backgroundTimer] as $timer) {
            if ($timer !== null) {
                $loop->cancelTimer($timer);
            }
        }
        $this->backgroundTimer = null;
        $this->pumpTimer = null;
        $this->tickTimer = null;
        $this->drainTimer = null;
        $this->context->dropFeeds();
    }

    // ── MessageHandler ─────────────────────────────────────────────────

    public function onOpen(Connection $connection): void
    {
        $outbox = Outbox::for(
            $connection,
            $this->context->loop(),
            static fn (int $dropped): string => JsonRpc::encode(EventEnvelope::server(EventType::SERVER_OVERFLOW, [
                'dropped' => $dropped,
                'action' => 'resubscribe',
            ])->notification()),
        );
        $client = new Client($connection, $outbox, $connection->scopes() ?? Scope::owner(), $this->context->clock(), root: $this->root());
        $this->clients[$connection->id()] = $client;
        $this->context->addClient($client);
        $this->start();
    }

    /** The registered connection's {@see Outbox}; null once it has closed. */
    public function outboxFor(Connection $connection): ?Outbox
    {
        return ($this->clients[$connection->id()] ?? null)?->outbox();
    }

    public function onMessage(Connection $connection, string $payload): void
    {
        $client = $this->clients[$connection->id()] ?? null;
        if ($client === null) {
            // CWPD-16: the drop stays (a client that is gone has nothing to
            // answer), but it is no longer silent — one line naming the
            // connection and the size. The payload is deliberately NOT in
            // it: unregistered wire is precisely what a log must echo least.
            $this->context->logLine(\sprintf('wire from unregistered connection %s dropped (%d bytes)', $connection->id(), \strlen($payload)));

            return;
        }

        if (!$client->isInitialized() && \strlen($payload) > self::MAX_PRE_HELLO_BYTES) {
            $connection->close(Frame::CLOSE_TOO_BIG, 'send server.hello first');

            return;
        }

        if (\strlen($payload) > ServerConfig::MAX_CLIENT_FRAME_BYTES) {
            // CWPD-1: a frame this big could never arrive through a real
            // Connection (its framing layer closes the socket on the same
            // ceiling first), so anything handing us one directly is refused
            // the same way — before a single byte is decoded, and before the
            // meter spends budget on bytes the transport itself rejects.
            $connection->close(Frame::CLOSE_TOO_BIG, 'the frame exceeds the transport ceiling');

            return;
        }

        if (!$client->admitBytes(\strlen($payload))) {
            // Refused before the parse (CWPD-1): the meter never saw an id,
            // so the answer carries a null one — the shape JsonRpc::decode
            // refusals already use.
            $client->send(JsonRpc::error(null, RpcError::of(ErrorCode::RateLimited, 'send rate exceeded', null, ['retryAfterMs' => 1000])->toLibrary()));

            return;
        }

        $decoded = JsonRpc::decode($payload);
        if (\is_array($decoded)) {
            [$error, $id] = $decoded;
            $client->send(JsonRpc::error($id, $error));

            return;
        }
        $request = Request::fromLibrary($decoded);

        if (!$client->admit()) {
            if ($request->hasId) {
                $client->send(JsonRpc::error($request->id, RpcError::of(ErrorCode::RateLimited, 'too many requests', null, ['retryAfterMs' => 1000])->toLibrary()));
            }

            return;
        }

        if (!$client->isInitialized() && $request->method !== ServerMethods::HELLO) {
            if ($request->hasId) {
                $client->send(JsonRpc::error($request->id, RpcError::of(ErrorCode::NotInitialized, 'send server.hello first')->toLibrary()));
            }
            $client->outbox()->flush();
            $connection->close(self::CLOSE_NOT_INITIALIZED, 'not initialized');

            return;
        }

        $this->call($client, $request);
    }

    public function onClose(Connection $connection, int $code): void
    {
        $client = $this->clients[$connection->id()] ?? null;
        unset($this->clients[$connection->id()]);
        if ($client !== null) {
            $client->outbox()->discard();
            $this->context->removeClient($client);
        }
    }

    // ── calls ──────────────────────────────────────────────────────────

    /**
     * Which idempotency bucket a call answers from (D-9, reviews-1103): the
     * legacy owner slot for owner-class doors, a per-grant hash for viewers.
     * Keying every principal under OWNER let a viewer that presented the same
     * idempotency key collect the owner's cached answer for a side-effecting
     * method — the bucket is derived, never client-supplied.
     */
    private function idempotencyBucket(Client $client): string
    {
        return \hash('sha256', $client->tokenId() ?? self::OWNER);
    }

    /**
     * A credential died (`token.revoke`, or a rotation when $tokenId is null):
     * drop the answers its bucket held. Null forgets every bucket, the owner's
     * included.
     */
    public function forgetCredential(?string $tokenId): void
    {
        if ($tokenId === null) {
            $this->idempotency->forgetAll();

            return;
        }
        $this->idempotency->forgetPrincipal(\hash('sha256', $tokenId));
    }

    /**
     * The in-process door (PL-5c): runs $method with $params through every gate the wire
     * runs for a request (the hello gate, the method and its scope, the published params
     * schema, the viewer session pin, the idempotency cache) and returns the handler's
     * answer as the wire carries it. The rate meters are not spent, because the caller is
     * the host itself. A handler that answers with a promise gets a promise back, settled
     * with that same answer or with the refusal the wire would send.
     *
     * The answer's value is encoded and decoded again by {@see wireAnswer()}: invalid UTF-8
     * is substituted and a result past {@see MAX_SERVER_FRAME_BYTES} is refused `too_large`,
     * so a caller holds the values a wire client decodes. No JSON-RPC frame is built.
     *
     * A refusal throws the RpcError the wire would answer with, carrying the same code,
     * kind and data. Any other failure is logged the way the wire logs it and surfaces as
     * `internal` without its message.
     *
     * Text that is not UTF-8 is refused as `parse_error` before any gate runs, the same
     * answer the wire gives: JsonRpc::decode refuses the whole frame, so the wire never
     * hands the handler bytes the in-process door would have to substitute.
     *
     * @param array<string, mixed> $params
     * @return mixed|PromiseInterface<mixed>
     * @throws RpcError
     */
    public function invoke(Client $client, string $method, array $params): mixed
    {
        self::assertUtf8($params);

        $request = new Request(null, false, $method, $params);
        try {
            if (!$client->isInitialized() && $method !== ServerMethods::HELLO) {
                throw RpcError::of(ErrorCode::NotInitialized, 'send server.hello first');
            }

            $result = $this->run($client, $request);
            if (!$result instanceof PromiseInterface) {
                return self::wireAnswer($this->seenBy($client, $request, $result));
            }
        } catch (RpcError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logFailure($client, $request, $e);

            throw RpcError::of(ErrorCode::Internal, 'internal error');
        }

        return $result->then(
            fn (mixed $answer): mixed => self::wireAnswer($this->seenBy($client, $request, $answer)),
            function (mixed $e) use ($client, $request): never {
                $e = $e instanceof \Throwable ? $e : new \RuntimeException('rejected');
                if ($e instanceof RpcError) {
                    throw $e;
                }
                $this->logFailure($client, $request, $e);

                throw RpcError::of(ErrorCode::Internal, 'internal error');
            },
        );
    }

    /**
     * Every string the params carry, keys included, must be UTF-8. The wire's decode
     * refuses a non-UTF-8 frame as a whole, so this walks the same values.
     *
     * @throws RpcError
     */
    private static function assertUtf8(mixed $value): void
    {
        if (\is_string($value)) {
            if (\preg_match('//u', $value) !== 1) {
                throw RpcError::of(ErrorCode::ParseError, 'parse error');
            }

            return;
        }

        if (\is_array($value)) {
            foreach ($value as $key => $child) {
                if (\is_string($key)) {
                    self::assertUtf8($key);
                }
                self::assertUtf8($child);
            }
        }
    }

    private function call(Client $client, Request $request): void
    {
        try {
            $result = $this->run($client, $request);
        } catch (\Throwable $e) {
            $this->refuse($client, $request, $e);

            return;
        }

        if (!$result instanceof PromiseInterface) {
            $this->answerOrRefuse($client, $request, $result);

            return;
        }

        $result->then(
            fn (mixed $answer) => $this->answerOrRefuse($client, $request, $answer),
            fn (mixed $e) => $this->refuse($client, $request, $e instanceof \Throwable ? $e : new \RuntimeException('rejected')),
        );
    }

    /** Answers a settled result; a result the wire cannot carry is refused like a handler failure. */
    private function answerOrRefuse(Client $client, Request $request, mixed $answer): void
    {
        try {
            $this->answer($client, $request, $answer);
        } catch (\Throwable $e) {
            $this->refuse($client, $request, $e);
        }
    }

    /** The wire's answer to a failed call: an RpcError as itself, anything else as `internal`, logged. */
    private function refuse(Client $client, Request $request, \Throwable $e): void
    {
        if ($e instanceof RpcError) {
            if ($request->hasId) {
                $client->send(JsonRpc::error($request->id, ClientSight::of($client)->refusal($e, $this->root())->toLibrary()));
            }

            return;
        }

        $this->logFailure($client, $request, $e);
        if ($request->hasId) {
            $client->send(JsonRpc::error($request->id, RpcError::of(ErrorCode::Internal, 'internal error')->toLibrary()));
        }
    }

    /**
     * The gates and the handler, shared by the wire and the in-process door: returns the
     * handler's result (a promise when the handler answers later), the remembered answer of
     * an idempotent retry, or the still-pending answer of one, or throws.
     *
     * @return mixed|PromiseInterface<mixed>
     */
    private function run(Client $client, Request $request): mixed
    {
        $spec = $this->methods->get($request->method)
            ?? throw RpcError::of(ErrorCode::MethodNotFound, \sprintf('method not found: %s', \substr($request->method, 0, 64)));
        $call = new CallContext($client, $request, $this->context, $this->methods);
        $call->requireScope($spec->scope);
        ClientSight::of($client)->assertMayCall($spec->name);

        // The published schema is the contract (O-3c): params that break
        // it never reach the method. The errors name paths, never values.
        $invalid = ProtocolSchema::paramErrors($spec->name, $request->params);
        if ($invalid !== []) {
            throw RpcError::of(ErrorCode::InvalidParams, 'invalid params: ' . $invalid[0], 'invalid_params', ['errors' => \array_slice($invalid, 0, 8)]);
        }

        $params = Params::of($request->params);
        // D-13 (reviews-1103 G4-G): a grant pinned to sessions never
        // answers for another one — and the pin fires BEFORE the
        // idempotency cache, so replaying a pinned session's key from an
        // unpinned session cannot smuggle the cached answer past the gate.
        // A refusal, unlike a success, is never remembered.
        $viewerSessions = $client->viewerSessions();

        if ($viewerSessions !== null && $client->principal() === 'viewer') {
            $sessionId = $request->params['sessionId'] ?? null;

            if (\is_string($sessionId) && !\in_array($sessionId, $viewerSessions, true)) {
                throw RpcError::of(
                    ErrorCode::Forbidden,
                    Lang::t('cli.serve.tokens.session_denied'),
                    'viewer_session_denied',
                );
            }
        }

        $key = $spec->sideEffects ? $params->optionalString('idempotencyKey', IdempotencyCache::MAX_KEY_LENGTH) : null;
        $bucket = $this->idempotencyBucket($client);

        if ($key === null) {
            return ($spec->handler)($call, $params);
        }

        $remembered = $this->idempotency->get($bucket, $spec->name, $key);
        if ($remembered !== null) {
            return $remembered['answer'];
        }

        $slot = $bucket . "\0" . $spec->name . "\0" . $key;
        if (isset($this->inFlight[$slot])) {
            return $this->inFlight[$slot];
        }

        $result = ($spec->handler)($call, $params);
        if (!$result instanceof PromiseInterface) {
            $this->idempotency->put($bucket, $spec->name, $key, $result);

            return $result;
        }

        // Only a success is remembered, and only once it has settled: a refusal
        // leaves the key free for the sender's retry, exactly as a sync refusal does.
        $settled = false;
        $shared = $result->then(
            function (mixed $answer) use ($bucket, $spec, $key, $slot, &$settled): mixed {
                $settled = true;
                unset($this->inFlight[$slot]);
                $this->idempotency->put($bucket, $spec->name, $key, $answer);

                return $answer;
            },
            function (mixed $e) use ($slot, &$settled): never {
                $settled = true;
                unset($this->inFlight[$slot]);

                throw $e instanceof \Throwable ? $e : new \RuntimeException('rejected');
            },
        );
        if (!$settled) {
            $this->inFlight[$slot] = $shared;
        }

        return $shared;
    }

    /**
     * The message may carry a path, a prompt or a secret: the client gets the code and
     * the kind, never the text — but the cause goes to the server's log, which is where
     * SERVER.md promised it (ISS-057). Session + connection + a per-dispatch token ride
     * the line so two sessions' failures are separable in server.log (S-O28).
     */
    private function logFailure(Client $client, Request $request, \Throwable $e): void
    {
        $sessionId = $request->params['sessionId'] ?? null;
        $this->context->logError($e, \sprintf(
            '[session=%s conn=%s err=%s] %s failed',
            \is_string($sessionId) && $sessionId !== '' ? \substr(\preg_replace('/[^A-Za-z0-9_.:-]/', '?', $sessionId) ?? '', 0, 64) : '-',
            $client->id(),
            \bin2hex(\random_bytes(4)),
            $request->method,
        ));
    }

    /**
     * $result as $client may read it. Taken out here and not in the methods,
     * so a remembered answer stays whole and no method can forget to ask.
     */
    private function seenBy(Client $client, Request $request, mixed $result): mixed
    {
        return ClientSight::of($client)->answer($request->method, $result, $this->root());
    }

    /** The project this server answers for. */
    private function root(): string
    {
        return $this->context->config()->root ?? $this->context->hub()->workspace()->root;
    }

    private function answer(Client $client, Request $request, mixed $result): void
    {
        if (!$request->hasId) {
            return;
        }
        $text = JsonRpc::result($request->id, $this->seenBy($client, $request, $result));
        if (\strlen($text) > self::MAX_SERVER_FRAME_BYTES) {
            $text = JsonRpc::error($request->id, self::tooLarge()->toLibrary());
        }
        $client->send($text);
    }

    /**
     * A result as the in-process door hands it on: its value encoded under the wire's
     * flags (so invalid UTF-8 is substituted, as JsonRpc::encode does), refused `too_large`
     * when the frame the wire would send for it would pass the ceiling, then decoded back so
     * a caller holds the values a wire client decodes. Nothing is framed here.
     *
     * @throws RpcError
     */
    public static function wireAnswer(mixed $result): mixed
    {
        $text = JsonRpc::encodeValue($result, JsonRpc::MAX_DEPTH_VALUE);
        if (\strlen($text) + self::FRAME_OVERHEAD_BYTES > self::MAX_SERVER_FRAME_BYTES) {
            throw self::tooLarge();
        }

        // The bundle's wire client decodes the whole frame at JsonRpc::MAX_DEPTH. The value sits
        // inside the frame's envelope, and PHP counts the envelope's own level too, so decoding
        // the bare value at MAX_DEPTH - 1 accepts exactly the nesting the frame does. Deeper, the
        // wire client drops the frame undecoded.
        try {
            return \json_decode($text, true, JsonRpc::MAX_DEPTH - 1, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::tooDeep();
        }
    }

    /** The refusal an answer the wire client cannot decode gets, in-process only: the wire drops such a frame. */
    private static function tooDeep(): RpcError
    {
        return RpcError::of(
            ErrorCode::Internal,
            \sprintf('the answer nests deeper than %d levels; ask for less', JsonRpc::MAX_DEPTH - 2),
            'too_deep',
        );
    }

    /** The refusal an answer past the frame ceiling gets, on the wire and in-process alike. */
    private static function tooLarge(): RpcError
    {
        return RpcError::of(
            ErrorCode::Internal,
            \sprintf('the answer is larger than %d bytes; ask for less', self::MAX_SERVER_FRAME_BYTES),
            'too_large',
        );
    }
}

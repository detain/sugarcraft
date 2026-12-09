<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Client;

use Closure;
use LogicException;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\Backoff;
use SugarCraft\Async\CallbackSubscription;
use SugarCraft\Async\CancellationToken;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\Subscription;
use SugarCraft\WsRpc\ConnectionClosedException;
use SugarCraft\WsRpc\Protocol\JsonRpc;
use SugarCraft\WsRpc\Protocol\Request;
use SugarCraft\WsRpc\Protocol\RpcError;
use SugarCraft\WsRpc\Protocol\RpcResponse;
use SugarCraft\WsRpc\ReconnectInProgressException;
use SugarCraft\WsRpc\RequestTimedOutException;
use SugarCraft\WsRpc\Transport\TransportInterface;
use SugarCraft\WsRpc\Transport\WebSocketTransport;
use SugarCraft\WsRpc\TransportException;
use SugarCraft\WsRpc\WsUrl;
use Throwable;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * JSON-RPC 2.0 client over a pluggable WebSocket transport.
 *
 * Build one of three ways:
 * - {@see connect()} dials a ws/wss URL once; the returned promise settles
 *   with a ready client (or the handshake failure).
 * - {@see reconnecting()} returns an idle client that dials on {@see open()}
 *   and, whenever the wire drops without a user-initiated {@see close()},
 *   re-dials on the {@see Backoff} schedule from ClientOptions.
 * - {@see withTransport()} wraps an already-built {@see TransportInterface}
 *   (the seam hermetic tests and exotic transports use).
 *
 * Ids are assigned from a per-client monotonic sequence that never resets —
 * not across reconnects — so a straggler reply from a dead connection can
 * never alias a fresh call ({@see RequestIdSequence}). Pending calls do NOT
 * survive a reconnect: a broken wire is a clean cut, every in-flight promise
 * rejects with ConnectionClosedException, and callers retry deliberately.
 * A lost wire and a lost write are different events though — when the
 * transport throws on ONE frame (a socket write failure), only the calls that
 * frame carried reject, with TransportException; the connection and every
 * other pending promise stay alive.
 *
 * Cancellation: pass a sugar-async {@see CancellationToken} to
 * {@see request()}. Firing it rejects the promise and (unless
 * ClientOptions::withCancelMethod(null)) sends the configured cancel
 * notification so the server can stop work.
 */
final class RpcClient
{
    private const STATE_NEW = 'new';
    private const STATE_OPEN = 'open';
    private const STATE_RECONNECTING = 'reconnecting';
    private const STATE_CLOSED = 'closed';

    private readonly ClientOptions $options;
    private readonly LoopInterface $loop;
    private readonly PendingCalls $pending;
    private readonly RequestIdSequence $ids;

    /** @var array<int, array{method: string, handler: Closure}> */
    private array $handlers = [];

    /** @var array<int, Closure(string, array): void> */
    private array $notificationListeners = [];

    /** @var array<int, array{method: string, callback: Closure}> */
    private array $methodNotificationListeners = [];

    /** @var list<Closure(): void> */
    private array $openListeners = [];

    /** @var list<Closure(int, string, bool): void> */
    private array $closeListeners = [];

    /** @var list<array{frame: string, ids: list<int|string>}> */
    private array $outbox = [];

    private int $outboxBytes = 0;

    private ?TransportInterface $transport;

    /** @var (Closure(): TransportInterface)|null */
    private ?Closure $transportFactory;

    private readonly bool $allowReconnect;

    private string $state = self::STATE_NEW;

    private bool $userClosed = false;

    private int $retryCount = 0;

    private ?TimerInterface $reconnectTimer = null;

    private ?Deferred $openDeferred = null;

    private ?Throwable $lastConnectError = null;

    /**
     * @param  (Closure(): TransportInterface)|null  $transportFactory
     */
    private function __construct(
        ?TransportInterface $transport,
        ?Closure $transportFactory,
        bool $allowReconnect,
        ?ClientOptions $options,
        ?LoopInterface $loop,
    ) {
        $this->transport = $transport;
        $this->transportFactory = $transportFactory;
        $this->allowReconnect = $allowReconnect;
        $this->options = $options ?? ClientOptions::new();
        $this->loop = $loop ?? \React\EventLoop\Loop::get();
        $this->pending = new PendingCalls();
        $this->ids = new RequestIdSequence();
    }

    /**
     * Wrap a transport the caller already controls (tests inject an
     * InMemoryTransport here; exotic stacks can bring their own).
     */
    public static function withTransport(
        TransportInterface $transport,
        ?ClientOptions $options = null,
        ?LoopInterface $loop = null,
    ): self {
        return new self($transport, null, false, $options, $loop);
    }

    /**
     * Dial once. Resolves with a connected client; rejects with
     * {@see TransportException}/{@see \SugarCraft\WsRpc\HandshakeException}/
     * {@see ConnectionClosedException}.
     */
    public static function connect(
        string|WsUrl $url,
        ?\SugarCraft\WsRpc\Transport\TransportConfig $transportConfig = null,
        ?ClientOptions $options = null,
        ?LoopInterface $loop = null,
    ): PromiseInterface {
        $url = $url instanceof WsUrl ? $url : WsUrl::parse($url);

        $client = new self(
            null,
            static fn (): TransportInterface => WebSocketTransport::open($url, $transportConfig, $loop),
            false,
            $options,
            $loop,
        );

        return $client->open()->then(static fn (): self => $client);
    }

    /**
     * An idle client with a reconnect schedule; call {@see open()} to start.
     * The options MUST carry a backoff — reconnecting without a policy is
     * an accidental busy-loop, so it refuses loudly instead.
     */
    public static function reconnecting(
        string|WsUrl $url,
        ?\SugarCraft\WsRpc\Transport\TransportConfig $transportConfig = null,
        ?ClientOptions $options = null,
        ?LoopInterface $loop = null,
    ): self {
        $url = $url instanceof WsUrl ? $url : WsUrl::parse($url);
        $resolved = $options ?? ClientOptions::new();

        if ($resolved->backoff() === null) {
            throw new LogicException(
                'RpcClient::reconnecting() needs ClientOptions::withBackoff(); '
                . 'a reconnect loop without a policy is a busy-loop waiting to happen.',
            );
        }

        return new self(
            null,
            static fn (): TransportInterface => WebSocketTransport::open($url, $transportConfig, $loop),
            true,
            $resolved,
            $loop,
        );
    }

    /**
     * Dial (factory clients) or connect (injected transport) and start
     * serving. Resolves when the connection is usable; idempotent while a
     * connect is already in flight.
     */
    public function open(): PromiseInterface
    {
        if ($this->state === self::STATE_OPEN) {
            return resolve(null);
        }

        if ($this->state === self::STATE_CLOSED) {
            return reject(new ConnectionClosedException('The client is closed.'));
        }

        if ($this->openDeferred !== null) {
            return $this->openDeferred->promise();
        }

        $this->openDeferred = new Deferred();
        $opening = $this->openDeferred->promise();
        $this->attemptOpen();

        return $opening;
    }

    /**
     * Send a request and await its response.
     *
     * @param  array<string, mixed>|list<mixed>|\stdClass  $params
     * @return PromiseInterface<CallResult>  resolves with the id/payload
     *                                  pair the server answered (the id is
     *                                  the correlation key — it is never
     *                                  reused for this client's lifetime);
     *                                  rejects with RpcError (server said
     *                                  no), RequestTimedOutException (opt-in
     *                                  timeout), OperationCancelledException
     *                                  (token fired), or
     *                                  ConnectionClosedException /
     *                                  ReconnectInProgressException (wire
     *                                  state refused the call); TransportException
     *                                  (this frame's write failed — the
     *                                  connection and other calls survive)
     */
    public function request(
        string $method,
        array|\stdClass $params = [],
        ?CancellationToken $token = null,
    ): PromiseInterface {
        if ($this->state === self::STATE_RECONNECTING) {
            return reject(new ReconnectInProgressException(
                'The connection dropped and is re-dialing; this call was not sent.',
            ));
        }

        if ($this->state === self::STATE_CLOSED) {
            return reject(new ConnectionClosedException('The client is closed.'));
        }

        if ($this->state === self::STATE_NEW) {
            return reject(new LogicException('The client has not been opened yet; call open() first.'));
        }

        if ($token !== null && $token->isCancelled()) {
            return reject(new OperationCancelledException(
                'Request ' . $method . ' was cancelled before it was sent.',
            ));
        }

        $id = $this->ids->next();
        $deferred = new Deferred();

        // Cleanup handles shared with the settle callback; assigned after
        // register() but before any event could deliver.
        $cancelSubscription = null;
        $timeoutTimer = null;

        $this->pending->register($id, function (?Throwable $error, mixed $result) use (
            $deferred,
            $id,
            &$cancelSubscription,
            &$timeoutTimer,
        ): void {
            if ($cancelSubscription !== null) {
                $cancelSubscription->unsubscribe();
                $cancelSubscription = null;
            }

            if ($timeoutTimer !== null) {
                $this->loop->cancelTimer($timeoutTimer);
                $timeoutTimer = null;
            }

            if ($error === null) {
                $deferred->resolve(new CallResult($id, $result));

                return;
            }

            $deferred->reject($error);
        });

        if ($token !== null) {
            $cancelSubscription = $token->onCancel(function () use ($id): void {
                $cancelMethod = $this->options->cancelMethod();

                if ($cancelMethod !== null) {
                    try {
                        $this->sendFrame(JsonRpc::encodeNotification($cancelMethod, ['id' => $id]));
                    } catch (\JsonException $e) {
                        $this->log('error', 'Cancel notification for ' . $id . ' could not be encoded: ' . $e->getMessage());
                    }
                }

                $this->pending->fail(
                    $id,
                    new OperationCancelledException('Request ' . $id . ' was cancelled.'),
                );
            });
        }

        $timeout = $this->options->requestTimeout();

        if ($timeout !== null) {
            $timeoutTimer = $this->loop->addTimer($timeout, function () use ($id, $timeout): void {
                $this->pending->fail($id, new RequestTimedOutException($id, $timeout));
            });
        }

        try {
            $this->sendFrame(JsonRpc::encodeRequest($method, $params, $id), [$id]);
        } catch (\JsonException $e) {
            $this->pending->fail($id, RpcError::invalidParams('Request params are not JSON-encodable: ' . $e->getMessage()));
        }

        return $deferred->promise();
    }

    /**
     * Fire-and-forget notification. False means it was dropped, refused by a
     * failed write, or queued behind congestion while the outbox was
     * accepting it; an outbox that
     * overflows drops the newest frame and logs loudly (there is no promise
     * to fail for a notification — the log is the loud half).
     */
    public function notify(string $method, array|\stdClass $params = []): bool
    {
        if ($this->state !== self::STATE_OPEN) {
            $this->log('warning', 'Dropped notification ' . $method . ' on a ' . $this->state . ' client.');

            return false;
        }

        try {
            return $this->sendFrame(JsonRpc::encodeNotification($method, $params));
        } catch (\JsonException $e) {
            $this->log('error', 'Notification ' . $method . ' could not be encoded: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Send all the given calls as one JSON-RPC batch and await all their
     * responses together. Batch legs are NOT individually cancellable (the
     * spec gives no per-leg cancel story for batches, and a half-cancelled
     * batch is a lie); the whole call fails if the wire dies before the
     * server answers every id. A server-side error on ONE leg is an answer,
     * not a batch failure — it arrives as an errored entry. The returned
     * {@see BatchResults} carries the assigned ids in submission order, so
     * position N of the batch maps to resultAt(N).
     *
     * @param  list<BatchCall>  $calls
     * @return PromiseInterface<BatchResults>
     */
    public function batch(array $calls): PromiseInterface
    {
        if ($this->state === self::STATE_RECONNECTING) {
            return reject(new ReconnectInProgressException(
                'The connection dropped and is re-dialing; this batch was not sent.',
            ));
        }

        if ($this->state === self::STATE_CLOSED) {
            return reject(new ConnectionClosedException('The client is closed.'));
        }

        if ($this->state === self::STATE_NEW) {
            return reject(new LogicException('The client has not been opened yet; call open() first.'));
        }

        if ($calls === []) {
            return reject(new LogicException('batch() needs at least one call.'));
        }

        $deferred = new Deferred();
        $expected = \count($calls);
        $entries = [];
        $done = false;

        $ids = [];

        foreach ($calls as $index => $call) {
            if (!$call instanceof BatchCall) {
                return reject(new LogicException(
                    'batch() entry ' . $index . ' is not a BatchCall.',
                ));
            }

            $ids[] = $this->ids->next();
        }

        $finish = static function (?Throwable $error) use (
            $deferred,
            &$entries,
            &$done,
            $expected,
            $ids,
        ): void {
            if ($done) {
                return;
            }

            if ($error !== null) {
                $done = true;
                $deferred->reject($error);

                return;
            }

            if (\count($entries) < $expected) {
                return;
            }

            $done = true;
            $deferred->resolve(BatchResults::from(array_values($entries), $ids));
        };

        foreach ($ids as $position => $id) {
            $this->pending->register($id, static function (?Throwable $error, mixed $result) use (
                $id,
                &$entries,
                $finish,
            ): void {
                if ($error instanceof RpcError) {
                    // A server-side "no" on one leg is an ANSWER, not a
                    // batch failure: it lands as an error entry so the
                    // other legs keep their delivered results.
                    $entries[$id] = RpcResponse::failure($id, $error);
                    $finish(null);

                    return;
                }

                if ($error !== null) {
                    $finish($error);

                    return;
                }

                $entries[$id] = RpcResponse::ok($id, $result);
                $finish(null);
            });
        }

        $frames = [];

        try {
            foreach ($ids as $index => $id) {
                $frames[] = JsonRpc::encodeRequest($calls[$index]->method, $calls[$index]->params, $id);
            }
        } catch (\JsonException $e) {
            foreach ($ids as $id) {
                // Fail whole: nothing was on the wire, so there are no
                // answers to report. The first fail() settles the batch
                // promise with $e; the rest are slot cleanup.
                $this->pending->fail($id, $e);
            }

            return $deferred->promise();
        }

        // A failed write rejects only this batch's slots; the connection and
        // every other pending call survive.
        $this->sendFrame(JsonRpc::encodeBatch($frames), $ids);

        return $deferred->promise();
    }

    /**
     * Register a handler for server-initiated requests. The first handler
     * registered for a method answers it; a second registration for the
     * same method is refused (a silently-shadowed handler is the kind of
     * bug that costs a day at 3am).
     *
     * The handler receives the incoming {@see Request} and answers with a
     * value (encoded as the result), a {@see PromiseInterface} settled with
     * a value, or by throwing an {@see RpcError} (sent back verbatim). Any
     * other Throwable answers -32603 with the message and logs.
     */
    public function handle(string $method, callable $handler): Subscription
    {
        foreach ($this->handlers as $entry) {
            if ($entry['method'] === $method) {
                throw new LogicException('A handler for ' . $method . ' is already registered.');
            }
        }

        $key = \count($this->handlers) === 0 ? 0 : (int) array_key_last($this->handlers) + 1;
        $this->handlers[$key] = ['method' => $method, 'handler' => Closure::fromCallable($handler)];

        return CallbackSubscription::of(function () use ($key): void {
            unset($this->handlers[$key]);
        });
    }

    /**
     * Observe every server-initiated notification (method, params).
     */
    public function onNotification(callable $listener): Subscription
    {
        $key = \count($this->notificationListeners) === 0 ? 0 : (int) array_key_last($this->notificationListeners) + 1;
        $this->notificationListeners[$key] = Closure::fromCallable($listener);

        return CallbackSubscription::of(function () use ($key): void {
            unset($this->notificationListeners[$key]);
        });
    }

    /**
     * Observe notifications for one method only.
     */
    public function onNotificationFor(string $method, callable $callback): Subscription
    {
        $key = \count($this->methodNotificationListeners) === 0 ? 0 : (int) array_key_last($this->methodNotificationListeners) + 1;
        $this->methodNotificationListeners[$key] = ['method' => $method, 'callback' => Closure::fromCallable($callback)];

        return CallbackSubscription::of(function () use ($key): void {
            unset($this->methodNotificationListeners[$key]);
        });
    }

    /**
     * Fire on every successful (re)connect. If the client is already open,
     * the listener runs once immediately.
     */
    public function onOpen(callable $listener): Subscription
    {
        $closure = Closure::fromCallable($listener);
        $this->openListeners[] = $closure;

        if ($this->state === self::STATE_OPEN) {
            $closure();
        }

        return CallbackSubscription::of(function () use ($closure): void {
            foreach ($this->openListeners as $index => $candidate) {
                if ($candidate === $closure) {
                    unset($this->openListeners[$index]);
                }
            }
        });
    }

    /**
     * Fire on every connection loss — including the ones that will be
     * retried. (code, reason, wasClean).
     */
    public function onClose(callable $listener): Subscription
    {
        $closure = Closure::fromCallable($listener);
        $this->closeListeners[] = $closure;

        return CallbackSubscription::of(function () use ($closure): void {
            foreach ($this->closeListeners as $index => $candidate) {
                if ($candidate === $closure) {
                    unset($this->closeListeners[$index]);
                }
            }
        });
    }

    public function pending(): int
    {
        return $this->pending->count();
    }

    public function isOpen(): bool
    {
        return $this->state === self::STATE_OPEN;
    }

    public function localSubprotocol(): ?string
    {
        return $this->transport?->localSubprotocol();
    }

    /**
     * Close deliberately: stop any reconnect loop, fail every pending call,
     * send a CLOSE frame. onClose listeners still fire (from the transport
     * event) so callers see the transition.
     */
    public function close(int $code = \SugarCraft\WsRpc\Transport\Frame::CLOSE_NORMAL, string $reason = ''): void
    {
        if ($this->state === self::STATE_CLOSED) {
            return;
        }

        $this->userClosed = true;
        $this->state = self::STATE_CLOSED;

        if ($this->reconnectTimer !== null) {
            $this->loop->cancelTimer($this->reconnectTimer);
            $this->reconnectTimer = null;
        }

        $this->pending->failAll(new ConnectionClosedException(
            'The client was closed.',
            $code,
            $reason,
            true,
        ));

        $deferred = $this->openDeferred;
        $this->openDeferred = null;
        $deferred?->reject(new ConnectionClosedException('The client was closed during connect.'));

        $this->transport?->close($code, $reason);
    }

    // ---------------------------------------------------------------- internals

    private function attemptOpen(): void
    {
        if ($this->state === self::STATE_CLOSED) {
            return;
        }

        $transport = $this->transport ?? ($this->transportFactory)();

        try {
            $promise = $transport->connect();
        } catch (Throwable $e) {
            $promise = reject($e);
        }

        $promise->then(
            function () use ($transport): void {
                if ($this->state === self::STATE_CLOSED) {
                    // The user closed us mid-dial; do not keep their socket.
                    $transport->close(\SugarCraft\WsRpc\Transport\Frame::CLOSE_GOING_AWAY, 'Client closed during connect');

                    return;
                }

                $this->transport = $transport;
                $this->wireTransport($transport);
                $this->state = self::STATE_OPEN;
                $this->retryCount = 0;
                $this->lastConnectError = null;

                $deferred = $this->openDeferred;
                $this->openDeferred = null;

                foreach ($this->openListeners as $listener) {
                    $listener();
                }

                $this->flushOutbox();
                $deferred?->resolve(null);
            },
            function (Throwable $error): void {
                $this->lastConnectError = $error;

                if ($this->state === self::STATE_CLOSED) {
                    return;
                }

                if ($this->allowReconnect) {
                    $this->state = self::STATE_RECONNECTING;
                    $this->scheduleRetry();

                    return;
                }

                $this->state = self::STATE_CLOSED;
                $deferred = $this->openDeferred;
                $this->openDeferred = null;
                $deferred?->reject($error);
            },
        );
    }

    /**
     * Wait per policy and retry the dial; gives up (CLOSED) once the backoff
     * refuses another attempt, keeping openDeferred's caller honest about
     * why.
     */
    private function scheduleRetry(): void
    {
        $backoff = $this->options->backoff();

        if ($backoff === null || !$backoff->allows($this->retryCount + 1)) {
            $this->state = self::STATE_CLOSED;
            $this->log('error', 'Reconnect gave up after ' . $this->retryCount . ' attempt(s).');

            $deferred = $this->openDeferred;
            $this->openDeferred = null;
            $deferred?->reject($this->lastConnectError ?? new ConnectionClosedException(
                'Reconnect attempts were exhausted.',
            ));

            return;
        }

        $this->retryCount++;
        $seconds = $backoff->secondsForAttempt($this->retryCount);
        $this->log('info', 'Reconnect attempt ' . $this->retryCount . ' in ' . $seconds . 's');

        $this->reconnectTimer = $this->loop->addTimer($seconds, function (): void {
            $this->reconnectTimer = null;
            $this->attemptOpen();
        });
    }

    private function wireTransport(TransportInterface $transport): void
    {
        $transport->onData(function (string $text): void {
            $this->onText($text);
        });

        $transport->onClose(function (int $code, string $reason, bool $wasClean): void {
            $this->onTransportClosed($code, $reason, $wasClean);
        });

        $transport->onDrain(function (): void {
            $this->flushOutbox();
        });
    }

    private function onTransportClosed(int $code, string $reason, bool $wasClean): void
    {
        // Whatever wire died is gone; pending calls belong to it, not to the
        // next dial.
        $this->transport = null;

        $this->pending->failAll(new ConnectionClosedException(
            'The WebSocket connection closed (code ' . $code . ').',
            $code,
            $reason,
            $wasClean,
        ));

        foreach ($this->closeListeners as $listener) {
            $listener($code, $reason, $wasClean);
        }

        if ($this->userClosed || $this->state === self::STATE_CLOSED) {
            return;
        }

        if (!$this->allowReconnect) {
            $this->state = self::STATE_CLOSED;

            return;
        }

        $this->state = self::STATE_RECONNECTING;
        $this->scheduleRetry();
    }

    private function onText(string $text): void
    {
        $inbound = JsonRpc::decode($text);

        if ($inbound->isError()) {
            $this->log('warning', 'Malformed inbound frame: ' . $inbound->protocolError()->getMessage());

            if ($this->options->replyToMalformed()) {
                try {
                    $this->sendFrame(JsonRpc::encodeError($inbound->echoId, $inbound->protocolError()));
                } catch (\JsonException $e) {
                    $this->log('error', 'Protocol error reply could not be encoded: ' . $e->getMessage());
                }
            }

            return;
        }

        if ($inbound->isResponses()) {
            foreach ($inbound->responseList() as $response) {
                $this->deliverResponse($response);
            }

            return;
        }

        foreach ($inbound->requestList() as $request) {
            if ($request->isNotification()) {
                $this->fireNotifications($request);

                continue;
            }

            $this->dispatchRequest($request);
        }
    }

    private function deliverResponse(RpcResponse $response): void
    {
        if ($response->id() === null) {
            $this->log('warning', 'Response with a null id ignored.');

            return;
        }

        if ($response->isError()) {
            $delivered = $this->pending->fail($response->id(), $response->error());

            if (!$delivered) {
                $this->log('debug', 'Error response for unknown or settled id ' . $response->key() . '.');
            }

            return;
        }

        if (!$this->pending->settle($response->id(), $response->result())) {
            $this->log('debug', 'Response for unknown or settled id ' . $response->key() . '.');
        }
    }

    private function dispatchRequest(Request $request): void
    {
        $method = $request->method();
        $id = $request->id();

        if ($id === null) {
            $this->log('warning', 'Request for ' . $method . ' arrived without an id; cannot answer.');

            return;
        }

        $handler = null;

        foreach ($this->handlers as $entry) {
            if ($entry['method'] === $method) {
                $handler = $entry['handler'];

                break;
            }
        }

        if ($handler === null) {
            $this->sendFrameSafe(JsonRpc::encodeError($id, RpcError::methodNotFound($method)), 'method-not-found reply');

            return;
        }

        try {
            $outcome = $handler($request);
        } catch (RpcError $error) {
            $this->sendFrameSafe(JsonRpc::encodeError($id, $error), 'handler error reply');

            return;
        } catch (Throwable $e) {
            $this->log('error', 'Handler for ' . $method . ' threw ' . get_class($e) . ': ' . $e->getMessage());
            $this->sendFrameSafe(
                JsonRpc::encodeError($id, RpcError::internal($e->getMessage(), $e)),
                'handler internal error reply',
            );

            return;
        }

        $this->deliverHandlerResult($id, $outcome);
    }

    private function deliverHandlerResult(int|string $id, mixed $outcome): void
    {
        if ($outcome instanceof PromiseInterface) {
            $outcome->then(
                function (mixed $value) use ($id): void {
                    $this->replyResult($id, $value);
                },
                function (mixed $error) use ($id): void {
                    if ($error instanceof RpcError) {
                        $this->sendFrameSafe(JsonRpc::encodeError($id, $error), 'handler error reply');

                        return;
                    }

                    $message = $error instanceof Throwable ? $error->getMessage() : 'handler rejected with a non-Throwable';
                    $this->log('error', 'Handler promise for id ' . $id . ' rejected: ' . $message);
                    $this->sendFrameSafe(
                        JsonRpc::encodeError($id, RpcError::internal($message)),
                        'handler internal error reply',
                    );
                },
            );

            return;
        }

        $this->replyResult($id, $outcome);
    }

    private function replyResult(int|string $id, mixed $value): void
    {
        try {
            $this->sendFrame(JsonRpc::encodeResult($id, $value));
        } catch (\JsonException $e) {
            $this->log('error', 'Handler result for id ' . $id . ' is not JSON-encodable: ' . $e->getMessage());

            try {
                $this->sendFrame(JsonRpc::encodeError(
                    $id,
                    RpcError::internal('Handler result is not JSON-encodable: ' . $e->getMessage()),
                ));
            } catch (\JsonException $again) {
                $this->log('error', 'Even the error reply for id ' . $id . ' failed to encode.');
            }
        }
    }

    private function sendFrameSafe(string $frame, string $what): void
    {
        try {
            $this->sendFrame($frame);
        } catch (\JsonException $e) {
            $this->log('error', $what . ' could not be encoded: ' . $e->getMessage());
        }
    }

    private function fireNotifications(Request $request): void
    {
        foreach ($this->methodNotificationListeners as $entry) {
            if ($entry['method'] !== $request->method()) {
                continue;
            }

            try {
                ($entry['callback'])($request->params());
            } catch (Throwable $e) {
                $this->log('error', 'Notification listener for ' . $request->method() . ' threw: ' . $e->getMessage());
            }
        }

        foreach ($this->notificationListeners as $listener) {
            try {
                $listener($request->method(), $request->params());
            } catch (Throwable $e) {
                $this->log('error', 'Notification listener threw: ' . $e->getMessage());
            }
        }
    }

    /**
     * Hand a frame to the transport; on refusal (congestion) queue it under
     * the outbox cap. Overflow drops the NEWEST frame and logs — the only
     * way to stay bounded without a silent memory leak.
     *
     * $ids names the pending slots the frame carries (empty for replies and
     * notifications). A transport THROW on a send is a per-frame write
     * failure, not a dead wire: only $ids reject, the connection stays
     * open, and every other pending call keeps its answer. The method never
     * throws; the bool reports whether the frame went out.
     *
     * @param list<int|string> $ids
     */
    private function sendFrame(string $text, array $ids = []): bool
    {
        $transport = $this->transport;

        if ($transport === null || $this->state !== self::STATE_OPEN) {
            $this->log('warning', 'Dropped a frame (' . strlen($text) . ' bytes) on a ' . $this->state . ' client.');

            return false;
        }

        if ($this->outbox === []) {
            try {
                if ($transport->send($text)) {
                    return true;
                }
            } catch (Throwable $e) {
                $this->failOwned($ids, $e);
                $this->log('error', 'Write failed on a ' . strlen($text) . '-byte frame — the addressed calls were rejected and the connection stays open: ' . $e->getMessage());

                return false;
            }
        }

        if (!$this->queueOutbox($text, $ids)) {
            return false;
        }

        $this->flushOutbox();

        return $this->outbox === [];
    }

    /**
     * @param list<int|string> $ids
     */
    private function queueOutbox(string $text, array $ids): bool
    {
        if ($this->outboxBytes + strlen($text) > $this->options->maxOutboxBytes()) {
            $this->log(
                'error',
                'Outbox is full (' . $this->outboxBytes . ' of ' . $this->options->maxOutboxBytes()
                . ' bytes); dropping a ' . strlen($text) . '-byte frame.',
            );

            // Loud strand, per the pinned overflow law: the frame never
            // reaches the wire, and its calls stay pending until close() or
            // their opt-in timeout fails them — a drop is not a write
            // failure, so nothing is rejected here.
            return false;
        }

        $this->outbox[] = ['frame' => $text, 'ids' => $ids];
        $this->outboxBytes += strlen($text);

        return true;
    }

    /**
     * Push queued frames in FIFO order. A congested refusal stops the walk
     * (the caller retries on drain); a transport THROW rejects only the ids
     * that frame owns, drops it, and the walk CONTINUES — one bad write
     * must not strand the rest of the queue, and it must never escape into
     * the drain listener.
     */
    private function flushOutbox(): void
    {
        $transport = $this->transport;

        if ($transport === null || $this->state !== self::STATE_OPEN) {
            return;
        }

        while ($this->outbox !== []) {
            $entry = $this->outbox[0];

            try {
                if (!$transport->send($entry['frame'])) {
                    return;
                }
            } catch (Throwable $e) {
                array_shift($this->outbox);
                $this->outboxBytes -= strlen($entry['frame']);
                $this->failOwned($entry['ids'], $e);
                $this->log('error', 'Outbox flush failed for a ' . strlen($entry['frame']) . '-byte frame — the addressed calls were rejected; the connection stays open: ' . $e->getMessage());

                continue;
            }

            array_shift($this->outbox);
            $this->outboxBytes -= strlen($entry['frame']);
        }
    }

    /**
     * Fail exactly the slots a frame owns — the unit of per-call isolation.
     *
     * @param list<int|string> $ids
     */
    private function failOwned(array $ids, Throwable $error): void
    {
        foreach ($ids as $id) {
            $this->pending->fail($id, $error);
        }
    }

    private function log(string $level, string $message): void
    {
        try {
            ($this->options->logger())($level, $message, []);
        } catch (Throwable $e) {
            // A broken sink must never take the client down mid-frame;
            // error_log is the last-resort echo so it is never silent.
            error_log('[ws-rpc logger-failure] ' . $e->getMessage());
        }
    }
}

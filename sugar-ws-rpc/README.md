# SugarWsRpc

JSON-RPC 2.0 over WebSocket — a **client** library. Connection lifecycle
(`ws://`/`wss://` with subprotocol negotiation), requests and responses keyed
by ids, batching, server-initiated requests and notifications, cancellation
propagation, reconnect with backoff, and a pluggable transport so everything
above the socket is testable hermetically.

> Original work. There is no upstream port, so no `Mirrors charmbracelet/...`
> citation applies.

This package deliberately contains no server and no game protocol logic: the
server side lives in `candy-code/src/Server`, and channel bundles that keep
their own serve bridges may adopt this client later.

## Install

```shell
composer require sugarcraft/sugar-ws-rpc
```

Requires PHP 8.3+ and `ext-mbstring`; rides `sugarcraft/sugar-async`
(cancellation tokens, backoff), `react/event-loop` + `react/promise`
(the fleet's loop and promise currencies), and `guzzlehttp/psr7` as the
PSR-17 factory provider that `ratchet/rfc6455`'s virtual
`psr/http-factory-implementation` requirement needs to resolve.
`ext-openssl` is needed for `wss://`.

## Quickstart

```php
use SugarCraft\WsRpc\Client\RpcClient;
use SugarCraft\WsRpc\Protocol\{JsonRpc, Request};
use SugarCraft\WsRpc\Transport\InMemoryTransport;

$transport = new InMemoryTransport('demo.v1');   // any TransportInterface
$client    = RpcClient::withTransport($transport);
$client->open();
$transport->openConnection();                     // the "server" is up

$client->handle('echo', static fn (Request $r): array => $r->params());

$pending = $client->request('sum', ['a' => 2, 'b' => 3]);
$transport->pushText(JsonRpc::encodeResult(1, 5)); // answer id 1

$pending->then(static function ($call): void {
    printf("request id %s resolved with payload %s\n", $call->id(), $call->payload());
});
```

Run the shipped, self-contained version with `php examples/quickstart.php`.
For a real endpoint, use the dialing factories instead:

```php
RpcClient::connect('wss://example.com/ws', $config, $options, $loop)
    ->then(static function (RpcClient $client): void { /* ... */ });
```

## URLs

`WsUrl::parse()` accepts `ws://` and `wss://` only, applies the default ports
80/443, lowercases the host, strips the fragment, and refuses userinfo
loudly — put credentials in a header via
`TransportConfig::withHeaders(['Authorization' => 'Bearer …'])`. IPv6 hosts
must be bracketed (`ws://[::1]:8090/ws`); the parsed `host()` is the bare
literal, `hostAuthority()` re-brackets it and never carries a port, and
`authority()` omits the scheme-default port.

## Transport configuration

| Setting | Default | Notes |
| --- | --- | --- |
| `withSubprotocols([...])` | `[]` | offered in the handshake; a server echo of anything not offered is refused |
| `withHeaders([...])` | `[]` | extra handshake headers; token names, no CR/LF in values |
| `withConnectTimeout(?float)` | `null` → 10 s | wall clock for the TCP dial + handshake only |
| `withTlsVerify(bool)` | `true` | `verify_peer`/`verify_peer_name`/SNI for `wss://` |
| `withMaxMessageBytes(int)` | 4 MiB | hard cap 64 MiB; oversize inbound closes 1009 |
| `withPingInterval(?float)` / `withPongTimeout(float)` | `null` / 10 s | keepalive; a missed pong closes the connection |

## The client

- `RpcClient::connect(url, ?config, ?options, ?loop): PromiseInterface<RpcClient>`
  dials a real `WebSocketTransport`.
- `RpcClient::withTransport($transport, $options, $loop)` drives any injected
  transport (hermetic tests, custom stacks). `open()` resolves once the
  connection is up.
- `RpcClient::reconnecting(url, $config, $options, $loop)` requires
  `ClientOptions::withBackoff(...)` (throws a `LogicException` without it)
  and re-dials on unclean drops.

### Requests and correlation

`request(method, params, ?cancellationToken)` resolves with a **`CallResult`**
— the `id` the server answered plus the payload. Ids are monotonic for the
lifetime of the client and are never reused across reconnects, so a reply can
always be tied to the call that earned it. A server error answer rejects with
the decoded `RpcError` (`code()`, `standardCode()`, `data`). Per fleet
doctrine there is **no** implicit wall-clock deadline on a call: opt in with
`ClientOptions::withRequestTimeout(seconds)`, which rejects with
`RequestTimedOutException` (the slot is freed; a later reply is logged and
ignored).

`notify(method, params): bool` returns `true` when the frame flushed straight
through an idle outbox.

### Batching

```php
$client->batch([BatchCall::of('a'), BatchCall::of('b', ['x' => 1])])
    ->then(static function (BatchResults $r): void {
        $r->ids();          // assigned ids in submission order
        $r->resultAt(0);    // position N ⇄ ids()[N]
        $r->errorForAt(1);  // a server-side 'no' is an ANSWER, not a batch failure
    });
```

The whole promise rejects only when the wire itself dies (or the batch could
not be encoded).

### Cancellation

Pass a `SugarCraft\Async\CancellationToken` (from a `CancellationSource`).
When it fires, the client sends the configured cancel notification —
default method `$/cancelRequest` with `{"id": <request id>}`, overridable or
disabled (`withCancelMethod(null)` = local-reject only) — and rejects the call
with `OperationCancelledException`. Already-cancelled tokens never hit the
wire.

### Server-initiated traffic

- `handle(method, callable(Request): mixed|PromiseInterface): Subscription`
  answers inbound requests. First registration wins; a duplicate throws. An
  `RpcError` from the handler becomes its error reply, any other throwable
  becomes an `InternalError` reply (and is logged), and an unknown method is
  answered `-32601` automatically.
- `onNotificationFor(method, cb)` fires **before** the global
  `onNotification((method, params), cb)` listeners.
- `onOpen` / `onClose((code, reason, wasClean))` observe the connection.

### Reconnect policy

With a configured `Backoff` (sugar-async), an unclean close schedules re-dials
on the event loop: calls during the blackout reject loudly with
`ReconnectInProgressException` — nothing is silently queued. A successful
reconnect restarts the growth schedule; exhausting the attempts budget closes
the client for good and shouts through the logger
(`Reconnect gave up after N attempt(s).`). Pending calls fail exactly once
with a `ConnectionClosedException` carrying `closeCode`/`closeReason`/`wasClean`.
`Backoff::allows(n)` is the strict sibling law (`n < attempts`).

### Congestion contract

`TransportInterface::send(text): bool` — `true` means the bytes were
**accepted** (the transport owns them); `false` means **refused** and the
caller keeps them. `WebSocketTransport` writes own-or-refuse; must-send
control frames (close echoes, keepalive pings, auto pongs) bypass refusal
through an internal queue. `RpcClient` keeps the matching half: an outbox
that preserves FIFO order across refusals and `onDrain`, dropping only the
newest frame (loudly: `Outbox is full`) when `maxOutboxBytes` is exceeded.

### Close codes

Echoable client codes are 1000/1001/1003/1008–1013 and 4000–4999; anything
else is remapped to 1011. Inbound codes 1005/1006/1015 and other wire-illegal
values are protocol violations (1002). This is a text-only protocol: inbound
BINARY closes 1003, malformed UTF-8 closes 1007, oversize messages close
1009. Close reasons are truncated to the spec's 123-byte budget.

## API map

| Namespace | Contents |
| --- | --- |
| `SugarCraft\WsRpc` | `WsUrl`, `TransportException`, `HandshakeException`, `ConnectionClosedException`, `ReconnectInProgressException`, `RequestTimedOutException` |
| `…\Protocol` | `JsonRpc` codec, `Request`, `RpcResponse`, `Inbound`, `RpcError`, `ErrorCode` |
| `…\Transport` | `TransportInterface`, `TransportConfig`, `WebSocketTransport`, `InMemoryTransport`, `Handshake`, `HandshakeOutcome`, `Frame`, `FrameDecoder`, `FrameMachine` |
| `…\Client` | `RpcClient`, `ClientOptions`, `CallResult`, `BatchCall`, `BatchResults`, `PendingCalls`, `RequestIdSequence` |

## Testing

The whole stack above the OS socket is testable without one:
`InMemoryTransport` scripts the server side, and
`WebSocketTransport::forStream()` adopts an already-connected stream, so the
suite runs real frame I/O over `stream_socket_pair()` with an injected fake
loop — zero TCP, zero timing flake surface. See `tests/Support/FakeEventLoop`.

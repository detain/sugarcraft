# sugar-ws-rpc — Caliber Learnings

## Accumulated Learnings

- **Congestion is own-or-refuse.** `TransportInterface::send()` returning
  `false` must mean the bytes were *refused* — the transport neither took nor
  recorded them. A transport that queues internally AND returns `false`
  double-sends once the caller's outbox retries. Must-send control frames
  (close echoes, keepalive pings, auto pongs) bypass refusal through a private
  `queueControl()`; only the text path refuses. The matching client law: the
  outbox owns refused frames in FIFO order, drops only the NEWEST when
  `maxOutboxBytes` is exceeded, and says so loudly.
- **Ids are correlation.** `request()` resolves a `CallResult(id, payload)`,
  never a bare payload, and ids are monotonic for the client's lifetime —
  never reset across reconnects — so a stale reply from a dead connection can
  never alias a live one. `BatchResults` carries the assigned ids in
  submission order; position `N` maps to `resultAt(N)`.
- **A per-leg server "no" is an answer, not a batch failure.** Batching
  rejects the whole promise only when the wire dies or the frame cannot be
  encoded; an `RpcError` leg arrives as an errored entry.
- **InMemoryTransport is a two-step open.** `connect()` only yields a pending
  promise; `openConnection()` resolves it and fires `onOpen`. Script both
  halves deliberately in tests.
- **react/event-loop currency.** `Timer` has a public constructor
  `($interval, $callback, $periodic)` and no static `create()`. The
  `TimerInterface` lives at `React\EventLoop\TimerInterface` — the
  `Timer\` sub-namespace holds only the concrete class; type-hinting the
  phantom `Timer\TimerInterface` passes `php -l` and TypeErrors the first
  time an `addTimer()` result is stored.
- **`Backoff::allows(n)` is strict (`n < attempts`).** An attempts budget of
  1 schedules *zero* retries; tests pin the boundary honestly.
- **Outbound frames are always masked**, payload bytes never appear verbatim
  on the wire: assert the unmasked frame *headers* (`\x81\xff` = 64-bit
  length form) or unmask structurally. A single big write rarely congests a
  `stream_socket_pair` (kernel wmem auto-tuning); hammer 64 KiB frames until
  the first refusal, and flush until quiet before probing the drained stream.
- **Capture every rejection.** React promises that reject with no
  `then(null, …)` handler print unhandled-rejection noise into the test
  output; `connect()` on a dead transport *rejects*, it does not throw.
  Likewise a `Deferred` stored on a property can be nulled by a synchronous
  settle path — capture `promise()` before triggering the work.
- **`is_list()` never landed** in PHP; `array_is_list()` is the fleet
  spelling (php -l cannot catch this; the example runtime did).
- PHP array keys normalize numeric strings: `PendingCalls::ids()` returns
  `int` for `"7"`-style ids, so order tests use non-numeric ids.
- Base exception classes that get subclasses must not be `final`
  (`TransportException` / `HandshakeException`).
- Value objects here use a private constructor + `::new()` and immutable
  `with*()` through a `mutate()` with a `KEEP` sentinel so nullable fields are
  clearable to null; `Inbound`/`HandshakeOutcome` expose public readonly
  *properties*, `RpcResponse` has both props and accessors.
- **Error replies decode as `KIND_RESPONSES`** (`responseList()[0]->error()`);
  `isError()` is only for protocol-level malformed inbound. A parse-error
  reply carries `"id":null`, which the response-id rule refuses as `-32600`
  on decode — assert the raw wire substring `"code":-32700` there.
- `array_map` preserves unset-key holes — wrap `array_values()` when a fake
  loop's timer list must compare equal to a literal list.
- `WebSocketTransport::forStream()` starts its connect deadline immediately
  (default 10 s), canceled at the handshake; `runDue()` in the fake loop must
  re-queue not-yet-due timers, not drop them.
- **Docs are pinned to disk truth.** A review that names methods absent from
  the tree is false-to-disk vocabulary — grep before fixing; a lane with
  zero commits cannot have been reviewed from its own commits.
- Silent write misses are real: verify EVERY write with `wc -l`/grep;
  compressed-ledger "landed/pending" claims go stale in both directions —
  re-grep fresh before re-editing.

# sugar-async

> Formerly published as `sugarcraft/candy-async` (renamed 2026-10). <!-- @rename-keep -->

Shared async utilities for SugarCraft — cancellation tokens, subscriptions, disposable timer handles, fan-in combinators, and a bounded cache-aside store — built on ReactPHP.

## Overview

`sugar-async` provides the foundational async vocabulary used across the SugarCraft TUI ecosystem:

- **Cancellation tokens** — `CancellationSource` / `CancellationToken` /
  `Cancellable` for coordinated cancellation across async operations
- **Subscriptions** — `Subscription` handles from `onCancel()` / `debounce()` /
  `throttle()` and `Subscriptions::compose()` for managing lifecycles in
  Model–Update–View apps
- **Suspension** — `Suspended` value-object for commands paused across update
  cycles
- **AsyncOps** — static helpers: `withTimeout`, `withDeadline`, `cancellable`,
  `singleFlight`, `retry`, `retryBounded`, `nap`, `reconnect`, `drain`, `all`,
  `race`, `pendingNotice`, `boundWait`, `debounce`, `throttle`, `deferred`, and
  `setLogSink`
- **File watching** — `Watcher` / `PollingWatcher`: a stat-polling file-change
  primitive with a bounded exponential backoff that resets on change, coalesced
  bursts, a first scan that baselines without firing an event, and loop or
  manual-tick drive modes
- **AsyncCache** — loop-free async cache-aside (needs no event loop: arms no
  timers): monotonic TTL, in-flight loader coalescing, optional
  serve-stale-on-error, and an optional entry bound with introspection

Eighteen packages build on this vocabulary today — sugar-dashboard,
sugar-forms, sugar-image, sugar-mcp-client, sugar-ssh-server, sugar-video,
sugar-vterm, sugar-ws-rpc, candy-code, candy-codetime, candy-files,
candy-gifview, candy-git, candy-git-server, candy-mail, candy-mdview,
candy-scriptui, and candy-sql — with the full upstream-to-port mapping in
[`docs/MATCHUPS.md`](../docs/MATCHUPS.md).

**Terms used in this README.** *Spent handle* — a subscription that is done
and whose `unsubscribe()` is a no-op. *Answers null* — a suppressed or
superseded call resolves to `null`: a quiet hand-off, not an error. *Slot
frees on settle* — a coalescing (single-flight) entry is released when its
promise settles, so the next call may start a fresh flight. *Drain* — run the
event loop to quiescence; tests assert scheduled state, never wall-clock.
*Arm* — schedule a timer on the event loop; an armed timer fires once its
deadline passes. *Seam* — a deliberate injection point where a caller or a test
substitutes its own behavior, such as a `loop:`, `clock:` or `now:` parameter.
*Rung* — one step of the kill ladder: signal, bounded wait, escalate, reap.
*Leg* — one implementation branch of a shared contract, such as a future
inotify leg beside the polling one. *Abandonable* — of a wait: able to be given
up by the caller, which ends the wait and leaves the inner operation running.

### Why async in a terminal app

A TUI cannot block: blocking is a frozen screen. Every render tick needs the
event loop free, so slow work (HTTP, DNS, subprocesses, deferred queries) must
run as promises that settle *between* frames. This library is the shared
vocabulary for that pattern — timeouts you can see as values, cancellation you
can hand to a worker, and coalescing so an impatient user mashing a key causes
exactly one request.

### When NOT to use it

- Plain CLI scripts that run once and exit — a synchronous `usleep` loop is simpler.
- CPU-bound work: a promise never moves computation off the current thread; a hung
  blocking call inside a "deferred" still blocks the loop.
- Anywhere `react/event-loop` is not the driving loop (an external scheduler such as
  Revolt) — every timer here is armed on a `LoopInterface`.

## Requirements

- PHP 8.3+
- `react/event-loop: ^1.6`
- `react/promise: ^3.3`
- `sugarcraft/sugar-core` (shared `Lang` base class; this lib's message catalogue is English-literals-by-design, see LangTest)

## Installation

```bash
composer require sugarcraft/sugar-async
```

The library requires `sugarcraft/sugar-core` under a `dev-master` constraint —
this package ships on the monorepo's dev track. A fresh project on default
`minimum-stability: stable` may therefore fail to resolve the require; add
`"minimum-stability": "dev"` with `"prefer-stable": true` to the consuming root
project (or pin an explicit dev constraint on the sibling packages) so composer
may pick the branch.

## Cancellation

`CancellationSource` owns the mutable cancellation flag. It exposes a read-only
`CancellationToken` to consumers. When `cancel()` is called:

1. The flag is flipped (idempotent)
2. All callbacks registered via `onCancel()` fire in registration order, exactly once

For type-hints the rule is short: accept `?CancellationToken` in operations that
may be cancelled, and reach for the `Cancellable` interface when you hold the
firing side — the `isCancelled()`/`cancel()`/`onCancel()` triad every handle in
this package implements — so generic teardown code can cancel work it did not
create.

This pattern propagates cancellation from the owner. The boundary is
trigger-restricted by convention, not by visibility: `notifyCancellation()` and
`fireCallbacks()` carry only an `@internal` marker and are public, so a consumer
holding the token *can* fire it — do not hand tokens to untrusted code. Two
further guarantees:

- `onCancel()` returns a `Subscription`: unsubscribe before the token fires and the
  callback never runs; the library's own wrappers (`cancellable`, `retry`) drop
  their registrations the moment the operation settles, so long-lived tokens do not
  accumulate closures.
- A callback that throws is **logged, never propagated** — teardown paths cannot
  surprise the canceller. "Logged" means `error_log()` by default: under the
  default PHP configuration the line lands on stderr, where a stray interleaved
  line may corrupt an in-progress render — so
  `AsyncOps::setLogSink($callable)` exists to redirect those notices into
  the host's own diagnostics instead, and `setLogSink(null)` restores the
  default. The hook-failure sites are the cancellation callbacks
  (`CancellationToken`), the `retry` `onRetry:` and `pendingNotice` hooks
  (`AsyncOps`), the disposal pass behind
  `Subscriptions::unsubscribe()`, and the `ForkChannel` frame and close
  handlers (a throwing frame handler additionally closes the channel, so no
  half-delivered frame stream survives it).
  `CancellationToken::none()` is a shared never-cancelled
  sentinel for "no token here" plumbing: its `onCancel()` hands back an
  already-spent handle and nothing is ever retained.
- Registering after cancellation: calling `onCancel()` on an already-cancelled
  token fires the callback immediately — synchronously, before the call
  returns — and the handle is born spent, so nothing is retained for a
  cancellation that has already happened. A callback that throws on this
  immediate path is logged through the same seam as `cancel()` — registration
  cannot surface what cancellation contains.

### Source-side channels

Beyond the hard flag, a source carries a polled mailbox surface for one
long-running loop that checks in at its own boundaries: a soft stop, named
cancel requests for the loop's running units, and a mid-turn steer queue.
None of it fires a callback and none of it stops the loop by itself — the
loop that polls the source decides; the source only records what was asked.

- Soft boundary stop: `cancelSoft()` asks the work to stop at its next
  boundary; `isSoftCancelled()` reads the ask. A hard `cancel()` subsumes
  the soft channel — once the work is killed outright, every boundary is a
  stop boundary — while `cancelSoft()` alone never marks the source
  cancelled, so a hard cancel can still arrive and win.
- Named unit cancels: `cancelTool($callId)` and `cancelAgent($agentId,
  $callId)` queue a stop request for one running tool call or one running
  delegated agent. Queue-once per id: a repeat request for the same id
  costs nothing, and an empty id on either side is ignored. The loop drains
  each queue with `takeToolCancels()` / `takeAgentCancels()` — oldest first
  and exactly once, the take empties the queue; agent entries carry the
  call id they were raised on, for reporting. `isToolCancelled($callId)` /
  `isAgentCancelled($agentId)` stay true after the drain, so a stop raised
  mid-step also covers the calls that step is about to launch.
- Steer mailbox: `steer($text, $interrupt, $notice)` queues a mid-turn note and
  returns its fresh id (`st_1`, `st_2`, … never reused), or `null` when
  there is nothing to steer into — blank text, or a stop already asked for:
  a note a winding-down turn will never reach is dropped rather than
  silently ignored. `takeSteers()` drains in arrival order, exactly once;
  the `$interrupt` flag rides the drained entry as a hint only the loop
  interprets. The loop receipts delivery with `acknowledgeSteer($steerId,
  $step)`, and `acknowledgedSteers()` maps each delivered id to the step
  that answered it.

The surface is shaped after a turn-polling agent loop — stop at a tool
boundary, cancel one running call, steer the turn in flight — but any
polled loop can use it. Every law above is pinned beside the class in
`tests/CancellationSourcePatternTest.php`.

### Cancellation cookbook

Unregistration exists and is the discipline every long-lived consumer needs:
`onCancel()` hands back a `Subscription`, and `AsyncOps::cancellable()` is the
extract-and-dispose idiom the library's own wrappers use.

```php
use SugarCraft\Async\{AsyncOps, CancellationSource};
use React\Promise\Deferred;

$source = CancellationSource::new();
$token = $source->token();
$fired = [];

// Drop-the-registration: keep the handle onCancel() returns and
// unsubscribe() before the token fires — the hook never runs, and the
// token never accumulates a closure it will never call.
$dropped = $token->onCancel(static function () use (&$fired): void {
    $fired[] = 'dropped-hook';
});
$dropped->unsubscribe();

// Extract-and-dispose: cancellable() ties a promise's lifetime to the
// token; a cancel() on the source rejects the guard with an
// OperationCancelledException carrying the label.
$work = (new Deferred())->promise();
$guarded = AsyncOps::cancellable(promise: $work, token: $token, label: 'checkout');
$guarded->then(null, static function (\Throwable $e) use (&$fired): void {
    $fired[] = $e::class;
});

$token->onCancel(static function () use (&$fired): void {
    $fired[] = 'kept-hook';
});
$source->cancel();

// The dropped registration never ran; the kept hook and the guard's
// rejection did.
echo implode("\n", $fired), "\n";
```

Cancellation is not an error. Happy paths resolve; catch cancellation as its own
arm, not as a failed request:

```php
use SugarCraft\Async\{AsyncOps, CancellationSource, OperationCancelledException};
use React\Promise\Deferred;

$source = CancellationSource::new();
// A genuinely pending operation: the guard stays unsettled until the token fires.
$guarded = AsyncOps::cancellable(
    promise: (new Deferred())->promise(),
    token: $source->token(),
);
$source->cancel();

$guarded->then(
    static function (mixed $value): void {
        echo "resolved: ", var_export($value, true), "\n";
    },
    static function (\Throwable $e): void {
        // The cancel arm is ordinary control flow, not a failure report.
        echo $e instanceof OperationCancelledException ? "cancelled cleanly\n" : "real failure: {$e->getMessage()}\n";
    },
);
```

In a TUI, `Ctrl-C` maps to this: flip the token, do not print a stack trace. A
sketch with `pcntl_signal`:

```php
use SugarCraft\Async\CancellationSource;

$source = CancellationSource::new();

// In a loop-driving program with ext-pcntl, map Ctrl-C to the token:
//   pcntl_async_signals(true);
//   pcntl_signal(SIGINT, static function () use ($source): void { $source->cancel(); });
// A SIGINT-triggered cancel() is ordinary teardown, not an error report:
// downstream catch arms see OperationCancelledException, never a stack trace.
echo $source->token()->isCancelled() ? "cancelled\n" : "awaiting Ctrl-C\n";
```

Without ext-pcntl the mapping is the same: route your host's interrupt event to
`$source->cancel()`.

## Subscriptions

`Subscription` is the disposal handle returned by `onCancel()`, `debounce()`,
and `throttle()`.
`Subscriptions::compose()` disposes multiple subscriptions atomically;
`Subscriptions::of()` mints one from any cleanup closure, so hand-owned
resources join the composite without a producer that hands out handles:

```php
use SugarCraft\Async\{CancellationSource, Subscriptions};

$source = CancellationSource::new();

// Two real handles: a token registration and a self-minted resource owner.
$composite = Subscriptions::compose(
    $source->token()->onCancel(static function (): void {
        echo "worker told to stop\n";
    }),
    Subscriptions::of(static function (): void {
        echo "socket closed\n"; // stand-in for fclose($socket) / removeListener(...)
    }),
);

$composite->unsubscribe(); // cleanup runs once; the registration is dropped
$source->cancel();         // the dropped callback can no longer run — this is the leak guard
```

For handles that arrive over time the composite doubles as a running
tracker: `Subscriptions::new()` starts empty, `add()` collects each handle as
a producer hands it out, and one final `unsubscribe()` disposes everything
collected. An `add()` onto an already-unsubscribed composite disposes the
incoming member immediately — the tracker never keeps a subscription for a
disposal that already happened.

### Handles and introspection

Every stateful surface reports its own lifecycle through bare accessors —
no state to parse, just ask:

- `Subscription` (the interface every handle implements): `unsubscribe()`
  disposes once and is then a no-op; `isActive()` reports whether it still
  has disposal left to do.
- `CallbackSubscription` (the concrete `Subscription` those handles are):
  `of($onDispose)` mints a handle over one removal closure that runs at most once
  from `unsubscribe()`, and `settled()` is a born-inactive handle for a registration
  that already fired. `CancellationToken::onCancel()` and `Subscriptions::of()` hand
  these out, and a caller that mints a handle directly names this class — ordinary
  consumers still type against the `Subscription` interface.
- `CancellationSource`: the firing side — `token()` hands out the consumer's
  read-only view, `onCancel()` registers directly on that token, and
  `isCancelled()`/`cancel()` mirror the triad so generic teardown code needs
  only the `Cancellable` interface.
- `Debounced`: `isActive()` reports whether the handle still responds to
  `unsubscribe()`; `isPending()` whether a burst is scheduled to fire;
  `flush()` resolves the pending burst immediately and returns its
  `PromiseInterface`.
- `Throttled`: `isActive()` as above; `isPending()` whether a trailing call
  is queued for the window edge; `flush()` runs that queued call now and ends
  the cooldown, returning the fire's promise (the same one the suppressed call
  answers on) or null when nothing was pending.
- `Subscriptions` (the composite): `count()` and `isEmpty()` reflect the
  live members — the composite is `Countable` — while `isActive()` asks
  whether the composite itself is still unsubscribable, and `add()`,
  `of()`/`compose()`/`new()` build and collect handles.

## Suspension

`Suspended` represents a paused command as data: it carries a `resume` callable
and an optional opaque `state`. It is a container, not a scheduler: nothing in
this library stores the handle or resumes it for you. A hosting runtime *may*
adopt it as a storable command value, in three steps:

1. Store the `Suspended` in the model as the command value.
2. Call `resume()` when the subscription fires or the model decides to
   continue.
3. Dispatch the `Cmd` that comes back.

Effects that span multiple update cycles (animations, debounced input, async
handlers) therefore never execute eagerly: an effect runs when — and only
when — the runtime resumes it, once per resume. `resume()` **returns** the paused Cmd closure (or
`null` if there is nothing to resume); dispatching it is the caller's job. The
handle is **fire-once**: the resumed latch flips on the first call, so a
second `resume()` always returns `null` — even when the first call handed back a
live closure that was never dispatched. A handle shared across two schedulers
can therefore never double-fire its command. In code:

```php
use SugarCraft\Async\Suspended;

$suspended = new Suspended(
    static fn (): \Closure => static fn (): string => 'continue-msg',
    'carry-me',
);
$cmd = $suspended->resume();          // ?Closure — the paused command as data
$msg = $cmd !== null ? $cmd() : null; // 'continue-msg' when dispatched
echo $msg, "\n";
```

## AsyncOps

`withTimeout`, `withDeadline`, `cancellable`, `retry`, `all`, `race`,
`pendingNotice`, and `boundWait` are stateless helpers; `debounce` and `throttle`
return **invokable `Subscription` handles** that retain timer/cooldown state;
`singleFlight` returns a stateful coalescing closure. Where a helper takes a
`LoopInterface`, its trailing `loop:` is optional: passing `null`, or omitting
it, binds the shared `Loop::get()`.

Abandonment triage — what each wrapper does to the inner operation when the
wait ends, and what happens when the caller cancels the wrapper:

| Wrapper | When the wait ends on its own | When the caller cancels the wrapper |
|---|---|---|
| `withTimeout` | The inner runs on untouched — the timeout rejects the wait and ends nothing else. | The wrapper releases the timer and rejects with `OperationCancelledException`; the inner keeps running. |
| `withDeadline` | At expiry the wrapper cancels the inner and fires the `onTimeout` hook best-effort, then rejects with `TimeoutException`. | The wrapper runs the same full teardown: the inner is cancelled, the hook fires best-effort, and the wait rejects with `OperationCancelledException`. |
| `cancellable` | Whichever side settles first wins; a late inner result after the token fires is dropped. | The wrapper fires the `onCancel` hook and the inner's `cancel()` best-effort, unsubscribes its token registration, and rejects with `OperationCancelledException`. |
| `retry` | A token fired between attempts stops the cycle with `OperationCancelledException`; a token fired during an attempt cancels the in-flight attempt and — when the driver ignores that abort — rejects immediately instead of waiting for it. | The wrapper stops the cycle, cancels the last dispatched attempt best-effort, releases every backoff timer, and drops its registration on the caller's token. |
| `singleFlight` | One flight per key settles for every joined caller. | The join is not abandonable by design — wrap the join in `cancellable()` when the wait itself must be abandonable. |
| `debounce` / `throttle` | A superseded or suppressed call resolves `null` — nothing failed; with `trailing: true` the last suppressed call still fires. | `unsubscribe()` drops the pending burst and any queued trailing call, each resolving `null`. |
| `all` / `race` | The fan-in mirrors its members: `all()` waits for every one, `race()` settles with the first to finish; members are never cancelled. | The fan-in has no cancel path of its own — cancel the member promises directly. |
| `pendingNotice` | The notice fires after N seconds and the wait continues — a slow operation is announced, never interrupted. | The wrapper releases the notice timer and rejects with `OperationCancelledException`. |
| `boundWait` | At expiry the wrapper rejects with a `TimeoutException` whose message names `(still pending)` while the inner keeps running. | The wrapper releases the wait timer and rejects with `OperationCancelledException`. |

- `withTimeout(promise, seconds, loop:, label:)` — rejects with `TimeoutException`
  after N seconds. The inner operation is NOT cancelled and keeps running to
  completion. The timeout timer is armed before the inner's settle handlers attach,
  so an already-settled inner cancels it in the same synchronous pass — no timer is
  left holding the loop. Cancelling the *wrapper* abandons the wait: the timer is
  released and the wrapper rejects with `OperationCancelledException` (the inner
  keeps running — this is a wait-abandonment, not an operation cancel).
- `withDeadline(promise, seconds, loop:, onTimeout:, label:)` — the variant that
  stops the work: rejects after N seconds AND `cancel()`s the inner, with an optional
  `onTimeout` abort hook (fired once, errors swallowed) for server-side kills the
  driver's own cancellation cannot perform. Best-effort in the literal sense: a
  throwing hook and a throwing inner `cancel()` are both caught silently, so a
  failed server-side kill is *unobservable* here — the rejection is the timeout,
  never a receipt that the abort worked. A bounded I/O ceiling — not a blanket
  per-request wall-clock killer.
  Both wrappers take the promise first and the loop as a trailing optional
  parameter (`loop:` omitted → shared `Loop::get()`). The historical
  loop-first positional form is removed: passing the loop first is a `TypeError`.
- `cancellable(promise, token:, onCancel:, label:)` — the returned promise rejects
  immediately with `OperationCancelledException` when the token fires, a late inner
  result is dropped, and an optional `onCancel` hook fires at most once as a
  best-effort abort of the underlying work — likewise silently fault-tolerant: if
  the hook or the inner `cancel()` throws, nothing propagates and you cannot tell
  the abort failed. Passing `null` for `token:` returns the inner promise
  UNWRAPPED — no registration, no overhead. The wrapper unsubscribes its own
  token registration the moment the operation settles OR is abandoned, so a hung
  driver cannot accumulate dead closures on a long-lived token.
- `singleFlight(keyFn, worker)` — coalescing callable: concurrent calls with the
  same key share ONE worker invocation and the same promise; the slot frees on
  settle (success, failure, or synchronous throw). The partition is the key
  string alone — the flight is not scoped by caller: any concurrent call whose
  `keyFn` yields the same key joins the same flight, whoever made it. A worker
  that consults per-caller authorization (identity, permission set) MUST fold
  that identity into the key, or a lower-privilege caller rides a
  higher-privilege caller's fetch. The shared flight is deliberately
  not caller-abandonable — wrap the returned promise with `AsyncOps::cancellable()`
  to give callers an exit without stranding followers.
- `retry(operation, attempts: 3, baseBackoffSeconds: 0.1, token:, maxTotalSeconds:, jitter: 0.0, now:, onRetry:, backoff:, loop:)`
  — runs the operation up to `attempts` times **in total** with exponential backoff
  (the default schedule doubles per failure; no per-attempt timeout — wrap with
  `withTimeout`). `baseBackoffSeconds:` and `jitter:` are shorthand for that
  schedule; `backoff:` hands the whole `Backoff` in and replaces both.
  - `token:` — cancellation is checked before each attempt and honored mid-backoff:
    the pending backoff timer is cancelled and the promise rejects with
    `OperationCancelledException`. Abandoning the returned promise stops the cycle
    the same way (the internal stop source fires; the last dispatched attempt is
    cancelled best-effort).
  - `maxTotalSeconds:` — monotonic budget across all attempts. A backoff that would
    overrun the budget is clamped to the remaining time; when the budget is spent,
    retry rejects with a distinct `TimeoutException` ("Retry budget of N exhausted
    after attempt M …") whose `getPrevious()` carries the last failure.
  - `jitter:` — any value above `0.0` arms **full jitter** on the default
    schedule: each delay becomes a uniform draw over `[0, ceiling]`, so fleets
    of clients stop retrying in lockstep (thundering herd). `0.0` (default)
    waits the exact ceiling ladder. The magnitude is not read — full jitter has
    no fraction to scale — and this replaces the old band law
    `[backoff, backoff × (1 + jitter)]`, which kept every client *above* its
    ceiling and so decorrelated nothing: a herd one doubling apart still lands
    together. There is no band option; the choice lives on the schedule object
    (`Backoff::withJitter()`, injectable draw source), not behind a flag.
  - `onRetry:` — advisory progress hook
    `(int $attempt, float $delaySeconds, ?\Throwable $failure)` fired when each
    backoff is scheduled (spinner copy, metrics) — the same three arguments
    `reconnect()`'s hook takes, so one listener serves both verbs. A closure
    declaring only the first two keeps working: PHP never hands a callable more
    arguments than it declares. Hook errors are logged via `error_log()` —
    stderr by default, see the callback note above — and never propagated.
  - `backoff:` — the wait schedule to arm: cap, growth factor, server hint and
    jitter law all live there, and `Retry::retry()` reads
    `min($backoff->forAttempt($n), MAX_BACKOFF_SECONDS)` off it exactly as
    `Retry::reconnect()` does. Its own `withAttempts()` can shorten the cycle
    below `attempts:`; it cannot lengthen it.
- `debounce(fn, seconds, loop:, source:)` → `Debounced` — only the last call in a
  burst fires. Each call returns a promise: the scheduled call resolves with the
  result (rejects if the work throws), superseded calls resolve `null`. `flush()`
  returns that PromiseInterface and runs the pending burst immediately — give it
  the same `->then(null, fn($e) => …)` rejection handler any promise here needs
  (see the unhandled-rejection note below), or a rejecting burst dies silently on
  the discard pile; `unsubscribe()` drops it (its promise
  resolves `null`) and spends the handle — later calls answer `null` without
  arming timers. A `source:` cancels the handle alongside its pending burst.
- `throttle(fn, seconds, loop:, trailing: false)` → `Throttled` — fires at most
  once per window. Suppressed calls resolve `null` (they are visible in the
  promise chain, not silently ignored). With `trailing: true` the LAST suppressed
  call fires at window end (earlier suppressed ones stay superseded to `null`),
  and that trailing fire consumes a fresh window — the once-per-window cap holds
  at every edge, not only at the first. `flush()` runs a queued trailing call
  immediately and ends the cooldown, returning the fire's promise — the same
  one the suppressed call answers on — or null when nothing was pending, in
  which case it starts nothing; give it a rejection handler like any promise
  here. `unsubscribe()` drops any queued trailing call — its promise resolves
  `null`.
- `all(promises)` / `race(promises)` — fan-in with keys preserved: `all` resolves
  a keyed list (`[]` resolves immediately) and rejects with the first error;
  `race` settles with the first outcome — on empty input it THROWS
  `InvalidArgumentException` synchronously at the call site (no promise is ever
  produced to carry a rejection; a race nobody entered has no answer to give).
- `pendingNotice(promise, seconds, onPending, loop:)` — pure notice combinator:
  if the promise is still pending after N seconds the REQUIRED advisory hook
  runs once ("Still waiting on login…") and the wait continues; the inner is
  never cancelled by this helper, and a hook that throws is logged, never
  propagated.
- `boundWait(promise, seconds, loop:, label:)` — bounded wait that stops the
  waiting, not the work: if the promise is still pending after N seconds the
  derived promise rejects with a `TimeoutException` naming the abandonment
  ("… (still pending)") while the inner keeps running — bounded-wait
  semantics for user-paced actions: the wait lifts at N seconds, the inner is
  never killed — this library puts no blanket wall-clock timeout on
  operations whose pace belongs to the user.
  The former `onPending()` shim is removed; call `pendingNotice()` or
  `boundWait()` directly.

Both failure modes surface as `RuntimeException` subclasses — `TimeoutException`
for timeouts (with structured `seconds()` / `label()` fields),
`OperationCancelledException` for cancellation — so existing
`catch (\RuntimeException $e)` sites keep working unchanged.

Exception messages are **not sanitized**: a `label:` you pass is woven verbatim
into the rejection text (`Operation "<label>" timed out …`), and a budget
exhaustion in `retry` re-quotes the last inner failure's `getMessage()` in full.
The message is assembled by this library, but its pieces may originate from
untrusted input — pass it through your display sanitizer (`Sanitize::untrusted()`
in `sugar-core`, or an equivalent for your surface) before painting it into a
frame, a terminal title, or a log line an attacker-controlled input could reach.

### Child processes: `ChildRun` and the `ChildPump` builder

`ChildRun` runs one child argv (never through a shell) with a deadline and a
per-stream byte cap, and returns a `ChildResult`:

- `run()` blocks the caller and returns the result.
- `launch($loop)` returns a promise of the result and never blocks the loop: output
  is read by stream callbacks, the deadline is a timer, and the exit is checked by
  a short periodic poll.

A child past its deadline is killed (SIGTERM, a grace period, SIGKILL) and reported
as `TIMED_OUT`. `run()` uses the sugar-core `BoundedShutdown` ladder; `launch()` runs
the same rungs on loop timers with the same budgets. Defaults: 10 seconds, 8 MiB per stream.

`withIdleTimeout($seconds)` is an opt-in silence budget. A child that writes nothing to
either stream for that long is killed through the same ladder and reported as
`TIMED_OUT`, the same status as the deadline. It is off by default, and a closed-output
child that lingers is cut at the budget too.

`withCancellation($token)` takes the `CancellationToken` of a `CancellationSource`.
Cancelling the source kills the child through the same ladder, reaps it, and reports
`CANCELLED`. A token that is already cancelled spawns nothing. `run()` is blocking, so it
only observes a cancel raised from its own callbacks (`withOnChunk()`, `withOnSpawn()`,
or a signal handler); `launch()` observes a cancel from anywhere on the loop.

`withStdin()` feeds a payload. On POSIX it goes through a non-blocking pipe. On the
Windows runtime, which cannot give a non-blocking stdin pipe, a non-empty payload is
staged to a private temp file that the child reads as its stdin; the file is removed
once the child is reaped. A null or empty payload gives the child an immediate EOF on
every runtime. When that staging fails — a temp directory that is full or unwritable —
no child is started and `run()` throws `StdinStagingException` (`launch()` rejects its
promise with it). It is a `RuntimeException`, so a caller that treats every refused
start alike keeps working; its own type lets a Windows caller tell a temp-directory
fault apart from a process limit, and `tempDir()` names the directory that refused the
file.

`withHeartbeat($seconds, $onBeat)` is a liveness hook, not a budget. `$onBeat` runs at
most every `$seconds` for as long as the child runs, so a watchdog can be fed through a
silent child. Unlike `withIdleTimeout()`, a beat that returns never ends the run. A beat
that throws does: the child is killed through the same ladder and reaped, then `run()`
rethrows the exception and `launch()` rejects its promise with it. `run()` beats while
it reads the pipes and while it waits for an exit after the output closes; `launch()`
beats on a loop timer until the run settles. `ChildPump::withHeartbeat()` is the same
knob on the builder.

`withSetsidWrapped(true)` and `withGroupLeader(true)` are for a child started behind a
containment wrapper, a `setsid` prefix the caller adds to the argv. The first declares
the wrapper, so the launch path falls back to the child's pid as its process group when
the group was never read while the child lived. The second takes the group id from the
pid at spawn, while the child is certainly alive, so the kill rungs signal the right
group. Leave both false for an unwrapped child: it shares this process's group, and a
group kill would signal this process.

`withKillGrace($terminateSeconds, $killSeconds)` sets the kill ladder's two graces: the
wait after SIGTERM before SIGKILL, and the wait after SIGKILL. The defaults are
`BoundedShutdown`'s, one second each; `run()` and `launch()` both use them.
`withOnKill($fn)` is a `run()`-only seam: `$fn` is told the child's pid once, before the
ladder's first signal, so a caller can reach what the ladder cannot (on Windows, a
`taskkill /T` walk of the child's tree). The ladder still runs after it, and still runs
when it throws.

Beyond the timeout and cap knobs: `ChildRun::new($argv)` runs an argv, while the
sibling factory `ChildRun::commandLine($line)` runs a raw shell string — the form a
command had before it was wrapped in an argv, through `/bin/sh -c` on POSIX and
`cmd.exe` on Windows, where an argv's per-element escaping is not what `cmd.exe`
reads. `withCwd($dir)` runs the child in a directory and `withEnv($env)` gives it a
whole environment (either null to inherit this process's). `withGroupPid($pid)`
declares the process group a child started behind a containment wrapper leads, so
every kill rung signals the group and the wrapper's descendants die with it; read the
id with `Containment::groupId()` while the child is alive. `withExitGrace($seconds)`
is the post-exit drain: how long `run()` and `launch()` keep reading after the child's
exit is seen when a grandchild still holds the output pipes, bounded by silence and
then abandoned. Null removes the grace, so a held pipe runs to the deadline and the
result is `TIMED_OUT`.

`ChildPump::new($pipes)` is the builder under `ChildRun`, usable on its own over pipes
you opened: `withDeadline()`, `withCap()`, `withOnChunk()` (live feed),
`withStdin($pipe, $bytes)`, `withHeartbeat($seconds, $fn)`, `withReap($fn)` (runs once
after the last read, even on a throw), then `pump()`. The static
`ChildPump::drain(...)` remains for callers that predate the builder.

```php
use SugarCraft\Async\ChildRun;

$r = ChildRun::new([PHP_BINARY, '-r', 'echo strtoupper(stream_get_contents(STDIN));'])
    ->withTimeout(5.0)
    ->withMaxBytes(1_048_576)
    ->withStdin('hello')
    ->run();

echo $r->stdout;            // HELLO
echo $r->succeeded() ? "ok\n" : "failed\n";
```

**`ChildResult`: reading what came back.** `run()` returns a `ChildResult` and
`launch()` resolves a promise to one. Its public fields are `stdout`, `stderr`,
`exitCode` (null when the child could not be reaped), `status`, `droppedBytes` and
`droppedStderrBytes`, plus `signal` (the number a signal death's `-1` stands for, or
null when none was observed) and `abandonedPipes`. `status` is one of four constants —
`EXITED`, `TIMED_OUT`, `PIPE_FAILED`, `CANCELLED` — and the predicates read it back:
`succeeded()` (exited on its own with `exitCode` 0; never a timeout or a pipe failure),
`timedOut()`, `cancelled()`, `abandonedPipes()`, and `truncated()`. The 8 MiB-per-stream
cap is why `truncated()` exists: bytes the cap refuses are counted in `droppedBytes`
(both streams together) and `droppedStderrBytes` (the stderr part alone), and a result
is `truncated()` exactly when `droppedBytes > 0` — so a caller discarding a capped
`git diff` can tell "empty because empty" from "empty because capped".

**Containment: the shared kill ladder.** `Containment` is the process-group ladder the
kill above is built from, promoted to the library so every runner shares one —
candy-code's `ProcessContainment` delegates its group work here. A wrapped child (a
`setsid` session leader) IS its group leader, so a group kill reaches the wrapper and
every descendant it forked; an unwrapped child shares this process's group, so the group
is targeted only when the kernel says the child leads one (`groupId()`, measured while
the child is alive, never tracked in a flag). On a `proc_open` child you own:
`terminate($process, $signal)` signals it (the group when it leads one, else the direct
child); `terminateBounded($process, $groupPid)` runs the full TERM → bounded poll → KILL
→ bounded poll → reap ladder, blocks the caller and returns the exit status;
`terminateBoundedAsync($loop, $process, $groupPid, $then)` runs the same rungs on loop
timers without blocking, handing the status (or null when the child cannot be reaped yet)
to `$then`. Pass the `$groupPid` you read at spawn so a rung that fires after the child
died still reaches the group.

```php
use SugarCraft\Async\Containment;

// A child you own through proc_open, killed on the shared ladder.
$child = proc_open([PHP_BINARY, '-r', 'sleep(30);'], [], $pipes);
$group = Containment::groupId($child);                    // null: an unwrapped child leads no group
$exit  = Containment::terminateBounded($child, $group);  // TERM -> poll -> KILL -> reap, returns the status
echo $exit === null ? "not reaped\n" : "ended\n";
```

### Backoff, bounded retry, reconnect, and pipe draining

**Unit map: the whole Retry/Backoff family speaks ONE public unit — seconds, as
a float.** `Backoff::new($baseSeconds, $factor, $capSeconds)`, `ceiling($n)`,
`forAttempt($n)`, `serverHint($seconds)`, `Retry::bounded()`'s budget,
`Retry::nap()`'s debt, and the delay every `onRetry` hook delivers are all
seconds. Milliseconds and microseconds live only in private internals (the
`usleep()` slice arithmetic); a caller that reads its own settings in ms
converts at its own edge. `Backoff::new(2.0)` waits two seconds — there is no
ms/µs-shaped public knob left to misread.

`Backoff::new()` is an immutable wait schedule, and every knob is a setter that
hands back a new instance: `withJitter()` arms full jitter, optionally over an
injected draw source; `withoutJitter()` returns the plain ladder, which is the
state `new()` starts in; `serverHint($seconds)` records the delay the far side
asked for — a parsed `Retry-After`, say — and while a hint stands,
`forAttempt()` returns it untouched, un-jittered and uncapped;
`withAttempts($n)` caps the total tries, `null` (the default) retrying forever.
The per-attempt readout is `ceiling($n)` — the deterministic ceiling in
seconds after the n-th failure, 0.0 for n < 1 — and `forAttempt($n)`, the wait
actually owed, also seconds: the server hint when one is set, else the
ceiling, drawn down by full jitter when enabled.

**Which law applies where: all of them, everywhere.** Every seat that waits
arms a delay read from `forAttempt($n)` — `Retry::retry()`,
`Retry::reconnect()`, `Retry::bounded()`, and the `Poll`/`PollingWatcher`
ladders — so the cap, the server hint, and full jitter are live for a provider
retry exactly as they are for a redial. `retry()`'s `baseBackoffSeconds:` and
`jitter:` are only a shorthand for `Backoff::new($base, 2.0, MAX_BACKOFF_SECONDS)`
plus `withJitter()`; pass `backoff:` and that object wins outright. Nothing in
the family grows a delay by hand any more, and there is no second jitter law
to pick between (the band jitter `retry()` used to carry is retired — see the
`jitter:` bullet above). The ladder is not unbounded: it plateaus at
`MAX_BACKOFF_SECONDS` (3600 s). A `forAttempt($n)` past that ceiling is clamped to it,
and reported to `onRetry` clamped, so a long outage settles into hourly redials rather
than a timer days out — past that horizon a wait is no longer a long wait but a
silently-stuck cycle (`StreamSelectLoop` clamps one tick to ~2.56 h; `ext-uv` casts a
float interval toward an int), and the doubling itself outlives every real outage.
`AsyncOps` forwards
to the engines behind it:

- `retryBounded(operation, shouldRetry, budgetSeconds, backoff)` → `Retry::bounded()`;
  blocking, result-driven, every wait clamped to the remaining budget.
- `nap(owedSeconds)` → `Retry::nap()`; a sleep that is re-armed after EINTR.
- `reconnect(dial, backoff, token:, loop:, onRetry:)` → `Retry::reconnect()`;
  redials until success or cancellation; success ends the cycle.
- `drain(pipes, deadline, maxBytes, clock:, stopAtCap:, discard:, running:)` → `ChildPump::drain()`;
  one select loop over all pipes, returning a `DrainResult`. The optional knobs
  are named args — positional access past `maxBytes` is not the documented
  shape. On Windows, proc_open pipes can't be made
  non-blocking and `select()` reports them ready while empty, so the pump polls
  each pipe's readable byte count instead (`WindowsPipes`). Windows can't report
  a pipe's EOF either, so pass `running: WindowsPipes::runningProbe($proc)`. The
  drain then ends when the child exits; without the probe it ends at the deadline.

```php
use SugarCraft\Async\{AsyncOps, Backoff};

$tries = 0;
$result = AsyncOps::retryBounded(
    static function () use (&$tries): int { return ++$tries; },
    static fn (int $n): bool => $n < 3,
    budgetSeconds: 1.0,
    backoff: Backoff::new(0.001, 1.0)->withoutJitter(),
);
echo $result, "\n";
```

### Argument guards

Bad arguments are refused **synchronously at the call site** with an
`InvalidArgumentException` — no promise is ever produced to carry the error, so
these throws escape a bare `->then()` chain. Guards verified by tests:

- `withTimeout`, `withDeadline`, `pendingNotice`, `boundWait`, `debounce`, and
  `throttle` refuse a seconds value that is not positive and finite.
- `retry` refuses `attempts < 1`, a `baseBackoffSeconds` that is not positive
  and finite, a `maxTotalSeconds` that is not positive and finite (when set),
  and a `jitter:` that is negative or not finite — jitter is the one guard here
  that admits `0.0`, because `0.0` is its default and means "no jitter".
- `race` refuses empty input; `singleFlight` refuses a key function that
  returns `''`.
- `AsyncCache` refuses a `ttlSeconds` that is not positive and finite
  (constructor and `withTtl()`), an empty key passed to `fetch()`, and a
  `maxEntries` below 1 (when set).

One deliberate exception: a loader that returns a non-promise is NOT a
synchronous throw — it lands as a rejected `fetch()` promise (the message names
the returned type), the flight slot is freed, and the next call retries. A
loader that throws synchronously takes the same failed-load path.

```php
use SugarCraft\Async\AsyncOps;
use function React\Promise\resolve;

$promise = AsyncOps::withTimeout(
    promise: resolve('fast'),        // already settled: no timer is left armed
    seconds: 5.0,
    label: 'login',
);
$promise->then(static fn (mixed $v): string => (string) $v);
```

### Waiting, polling, rate gates, and forked tasks

The loop-side primitives that used to be hand-rolled in each app:

| Primitive | Use it for |
|---|---|
| `AsyncOps::deferred(\Closure $fn)` | Run a step on the next loop tick, off the caller's stack; a throw rejects the promise. |
| `Await::until($promise, $seconds)` | Drive the loop until a promise settles: returns its value, rethrows its rejection, or throws `TimeoutException` (never a silent `null`). Refuses to nest inside another `Await`. |
| `Poll::until($fn, $backoff, $token)` | Call `$fn` until it answers non-null, spacing attempts by the `Backoff` ladder; the attempt cap of the backoff bounds it. |
| `SynchronousLoop::new($sleeper)` | A blocking `LoopInterface` for synchronous callers: `run()` pauses on the calling thread through `$sleeper` for each timer `Poll::until` arms, so a plain loop can wait on a poll. Only the timer surface is implemented; the other `LoopInterface` methods throw. |
| `Notifier::new($loop, $maxWaiters)` | `wait($seconds)` resolves on the next `notify()`. A notify with no waiter is kept as one pending signal, so a wake-up between two waits is not lost. At most `$maxWaiters` waits park at once (default `Notifier::DEFAULT_MAX_WAITERS`, 1024) and the next is refused with `OverflowException`, because a waiter nobody settles is retained forever — `maxWaiters: null` lifts the ceiling and takes that leak on the caller's head, with `waiting()` as its only readout (`waiting()` counts the waits parked on a notify). |
| `RateGate::new($seconds, $clock)` | Loop-free `allow(): bool`, true at most once per interval; denied calls do not move the window. `seconds()` reads the configured spacing; `reset()` forgets the last allowance so the next `allow()` answers true. |
| `Semaphore::new($permits, $loop, $maxWaiters)` | Counting async gate: `acquire($label)` resolves on the next tick when a permit is free, queues FIFO otherwise; `release()` wakes exactly one waiter, `tryAcquire()` takes an open permit synchronously, and `with($use)` releases on every outcome (return, rejection, or a factory throw). Cancelling a waiter removes it and rejects it with `OperationCancelledException` — a cancelled waiter never strands the next one, and leaving the queue costs one unset, never a rebuild of the waiters behind it. Back-pressure: at most `$maxWaiters` waiters park behind the permits (default `Semaphore::DEFAULT_MAX_WAITERS`, 1024) and the next is refused with `OverflowException` before it is retained, because a burst against a saturated gate otherwise queues for the life of the gate — `maxWaiters: null` lifts the ceiling and takes that accumulation on the caller's head, with `waiting()` as its only readout. An acquire that finds a permit free never joins the queue and is never refused. Introspectors: `held()` (permits taken now), `waiting()` (waiters queued behind them), `permits()` (the configured count). |
| `TaskPool::new($limit, $loop, $maxQueue)` | Bounded-concurrency pool: `submit($factory)` runs up to `$limit` tasks at once and queues the rest FIFO; slot handoff is synchronous at settle, so no run ever exceeds the cap. Cancelling a submission rejects its future immediately — a queued entry never starts, and cancelling a started one abandons only the caller's view while the task drains its slot normally. Back-pressure: at most `$maxQueue` submissions wait for a slot (default `TaskPool::DEFAULT_MAX_QUEUE`, 1024) and the next is refused with `OverflowException` before its factory or Deferred is retained — `maxQueue: null` lifts the ceiling and takes that accumulation on the caller's head, with `queued()` as its only readout. Introspectors: `running()` (tasks executing now), `queued()` (submissions waiting for a slot), `limit()` (the configured cap). |
| `LoopDeadline::arm($loop, $seconds, $onFire)` | One-shot deadline on the loop; `fired()` and `disarm()`. |
| `ForkChannel::pair()` and `ForkedTask::run(...)` | A length-prefixed frame channel over a socket pair, and a forked child whose frames reach the parent loop. Settles with the child's exit status; a token or deadline kills the child with SIGKILL. Needs ext-pcntl and ext-posix. Send-timeout knob: `send($frame, $timeoutSeconds)` puts a wall-clock budget on the whole write — when a reader-less peer wedges the socket buffer the bound closes the channel and throws `TimeoutException` (which carries the bound on `seconds()`); without the argument the write waits on the kernel forever, as it always has. Frame and close handlers that throw are logged and the channel closes, never escaping the loop tick. |

`AsyncOps` keeps its public names, now forwarding to `Timeouts` (`withTimeout`, `withDeadline`), `Pending` (`pendingNotice`, `boundWait`), and `Retry` (`retry`). `AsyncCache` evicts the least-recently-stored entry when `maxEntries` is exceeded and exposes `generation()`, an epoch advanced by `invalidate()` and `clear()`.

### Framing readers

Two loop-agnostic incremental readers turn raw byte chunks into protocol units;
neither touches a loop, a clock or a socket, so they sit under the pumps rather
than beside them.

- `JsonLines\Reader` splits a byte stream on newlines. `feed()` returns the
  complete lines received so far — a trailing `\r` stays the caller's business —
  and retains the unfinished tail, never re-scanning it. A byte cap drops
  over-long lines instead of throwing: on by default at 4 MiB
  (`Reader::DEFAULT_MAX_LINE_BYTES`), unbounded only via an explicit `null`, and
  counted by `takeOversized()`.
- `SseReader` frames Server-Sent Events the same incremental way. `feed()` and
  `end()` return `event`/`data` pairs, blank lines dispatch, comment lines keep
  connections warm, and unknown fields like `id:` are ignored per the port's own
  contract. A lone `\r` at a chunk edge is held until the next byte decides
  whether it was half of a CRLF pair. The same drop-not-throw cap guards the
  framing lines, on by default at 4 MiB with `null` as the explicit unbounded
  opt-in.

Both moved here or were introduced here in 2026-12; `sugar-mcp-client`'s
`JsonLines::reader()` factory now mints the async-home reader.

## AsyncCache

`AsyncCache` is a generic, loop-free cache-aside primitive — loop-free meaning
it arms **no timers** itself: freshness is judged against a monotonic clock
(`hrtime`) at read time, and any
per-load timeout stays the caller's concern (compose with `withDeadline`).

- `AsyncCache::new(ttlSeconds: 60.0, serveStaleOnError: false, clock: null, maxEntries: null)`
  — entry point; `ttlSeconds` must be a positive finite number; `clock` is a
  monotonic-seconds seam for tests (no sleeping at TTL boundaries); `maxEntries`
  caps stored values — beyond it, adoption evicts the least-recently-stored entry, in amortized O(1) per eviction.
  Nothing reaps expired entries on a timer, and with no `maxEntries` cap nothing
  evicts them at all: an expired entry stays in the store until `invalidate()`,
  `clear()`, or a later `fetch()` on the same key replaces it, so memory follows
  caller key discipline.
- `fetch(string $key, callable $loader)` — fresh hit resolves immediately; a load
  already in flight for the key is joined (ONE loader run serves all concurrent
  callers); otherwise the loader starts a flight whose result is stored and
  returned. Coalescing is keyed on the string alone — callers are not
  partitioned: the cache does not know *which* caller asked, so a load started
  for one caller answers every caller that
  shares the key. If the backing load is per-caller authorized, fold the caller
  identity into the key. The loader MUST return a `PromiseInterface` — anything
  else fails the load with an explicit `InvalidArgumentException` naming the
  returned type; a loader that throws synchronously counts as a failed load.
  Either way the flight slot is freed, so the next call retries.
- Cancelling what `fetch()` returns is a **silent no-op**: the wrapper has no
  canceller, so the in-flight load is not interrupted, runs to completion, and
  its value is adopted (and served to later callers) exactly as if nobody had
  cancelled. Treat the returned promise as read-only; cancellation of the
  underlying work belongs to the loader's own promise, and even then the
  shared flight settles for every caller that joined it.
- `withTtl()` / `withServeStaleOnError()` / `withMaxEntries()` — return new handles
  viewing the SAME store (configuration is immutable; the data is shared).
- `peek()` / `has()` / `isFresh()` / `invalidate()` / `clear()` — last-known-value
  reads for render paths that must never block, TTL probe, and scoped drops. A
  cached `null` is *present*: `has()` returns true for it, which is how a
  cached null is disambiguated from a key that was never stored.
- `count()` / `keys()` / `isLoaded($key)` / `ageSeconds($key)` / `maxEntries()` /
  `ttlSeconds()` / `servesStaleOnError()` — introspection: stored-entry census
  (fresh and stale alike), stored keys in insertion order, in-flight-or-fresh
  loading indicator for spinners, monotonic age of a stored value (`null` when
  never stored), and the three configuration reads (entry cap, TTL, stale
  policy).
- `serveStaleOnError` — on a failed load with an existing (expired) entry, the
  caller resolves with the stale value WITHOUT re-stamping its age, so a blip
  cannot mark the key fresh and polling keeps retrying every tick. Read that as
  *freshness suspended, never extended*: the answer's real-world validity is
  bounded by the last successful load, and a failing authority does not renew
  it. Wrong trade for data whose freshness IS the authorization — permission
  tables, revocation lists, session stores — where serving yesterday's grant
  fails open; keep the flag off there and let the load reject. A load superseded
  by `invalidate()`/`clear()` still answers its own callers but is never adopted.

```php
use SugarCraft\Async\AsyncCache;
use React\Promise\PromiseInterface;
use function React\Promise\resolve;

final class FakeClock
{
    public function __construct(private float $now = 1000.0)
    {
    }

    public function __invoke(): float
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}

$clock = new FakeClock();
$cache = AsyncCache::new(ttlSeconds: 10.0, clock: $clock);

// A real loader would hit the network; resolve() keeps the demo loop-free.
$cache->fetch('weather', static fn (): PromiseInterface => resolve('sunny'))->then(
    static function (mixed $value): void {
        echo "loaded: $value\n";
    },
);
$cache->fetch('weather', static fn (): PromiseInterface => resolve('ignored'))->then(
    static function (mixed $value): void {
        echo "served from cache: $value\n";   // fresh hit: loader not re-run
    },
);
```

## File watching

`PollingWatcher` (the `Watcher` contract) polls files with `stat()` on a
schedule that stays snappy while files change and backs off while they do
not. It is the general home for "tell me when this path changes" that host
apps previously hand-rolled; candy-code's `SettingsFileWatch` predates it and
stays where it is.

```php
use SugarCraft\Async\PollingWatcher;
use SugarCraft\Async\SynchronousLoop;

$watcher = PollingWatcher::new(minSeconds: 0.5, maxSeconds: 30.0, loop: SynchronousLoop::new());
$watcher->on('config/app.json', function (string $path, ?array $signature): void {
    // $signature is [device, inode, mtime, size] for a present file, null
    // for an absent one; at most one call per path per detected generation.
});
$watcher->watch();  // baselines now (the current state is never an event),
                    // then arms one loop timer at a time, self-rearming.
                    // Omit `loop:` to ride the shared React loop in an app.
$watcher->stop();   // disposal, not pause: ticks after this refuse loudly.
```

The laws, pinned by the suite:

- **Bounded growth, reset on change.** The delay is this library's shared
  `Backoff` ceiling: `$minSeconds` for the first and every post-change
  generation, multiplied by `factor` per quiet generation, capped at
  `$maxSeconds`. `currentDelaySeconds()` exposes the next wait.
- **Coalescing.** A burst of writes between two generations delivers one
  callback with the newest fingerprint — never a parade of intermediates.
- **Absence is a state.** Watching a path that does not exist is watching
  for its creation; creation and deletion both fire, each with the
  post-change signature. The first scan is a baseline and never an event.
- **Device + inode, not just mtime + size.** An atomic rename-onto-target
  republish can land inside the same clock second with the same byte
  length; the fingerprint catches it. The cache drop is scoped per path
  (a hot poll never flushes the global stat cache).
- **Two drive modes, one law.** `watch()` lets the event loop tick; a host
  that already owns a cadence can call `tick()` itself and never arm a
  timer. `stop()` is disposal, not pause — ticks after it refuse loudly,
  and an attached `CancellationSource` cancels into the same path.
  `isWatching()` is the read-back that tells live from disposed: true once
  `watch()` has taken its baseline and until `stop()`.
- **Opt-in per watcher.** No global timers; this is a filesystem cadence
  ceiling, bounded by construction.

The contract is also the documented extension seam for an inotify leg:
sugar-async carries no FFI (sugar-core owns that layer) and no inotify
binding exists in this repo today, so a future `InotifyWatcher` would
implement `Watcher` push-driven while keeping the three observable laws
above identical.

## Caveats

- **State does not survive `pcntl_fork`.** Every stateful surface in this
  library is per-process: a `singleFlight` closure's in-flight map, an
  `AsyncCache` store and its coalesced flights, a `Debounced` handle's pending
  burst, a `Throttled` handle's cooldown and queued trailing call, and a
  `CancellationSource`'s registered callbacks. Sharing one of these across a
  fork boundary is unsafe: promises settled in one process never propagate to
  the other — the parent's flight slot leaks waiting on a child's completion,
  and a callback registered before the fork fires in whichever process
  cancels. Mint these objects after forking, in the process that will use
  them.

## Development

Install dependencies and run the suite from this directory:

```sh
composer install && vendor/bin/phpunit
```

In a monorepo checkout that bare install resolves sibling `sugarcraft/*` packages from
their Packagist `dev-master` copies, and a later `composer update` can silently re-point
the suite at those instead of the tree you are editing — see
[`../CONTRIBUTING.md`](../CONTRIBUTING.md) for the linked-vs-published vendor rule, and
restore development wiring with `php scripts/refresh-deps.php --mode=linked
--libs=sugar-async` (`--status` reports which mode each lib is in).

The examples under [`examples/`](examples/) are runnable demos of the public
surface (`php examples/async-operations.php` and friends), not stubs.

## Testing

The suite runs on `StreamSelectLoop` and never sleeps past a test bound. A
green run intentionally prints a few `sugar-async: cancellation callback
failed:` and `sugar-async: subscription disposal failed:` lines — these are
throw-logged probes pinning the hook-failure invariant, not breakage. For
the two timer handles, `isPending()` is the obvious assertion seam for drain
tests — assert scheduled state, never wall-clock. Two rules learned the hard
way:

- **Arm-time clock staleness.** Under ext-uv, deadlines are computed against a
  clock refreshed once per loop iteration, so a timer armed after a long
  synchronous idle is already overdue. `sugar-testing`'s
  `LoopPin::pinStableClock()` (called from `tests/bootstrap.php`) keeps that
  impossible. When you add a `retry`-shaped test that arms its first timer after
  synchronous setup, keep that idle below the armed bound. If it cannot stay
  below it, size the guard pin lower than the armed bound by at least the
  largest delay armed after it, so the stale-clock overshoot cannot reach the
  pin first.
- **`ProgramSimulator` does not drive timers.** It pumps stdin only; promises
  waiting on `Loop::get()` never settle under it. For async TUI flows, run a real
  loop with a guard stop-timer, or resolve fixtures synchronously:

```php
use function React\Promise\resolve;

$loop = new \React\EventLoop\StreamSelectLoop();
$guard = $loop->addTimer(1.0, static function () use ($loop): void {
    $loop->stop();
});
resolve('x')->then(static function () use ($loop, $guard): void {
    $loop->cancelTimer($guard);
    $loop->stop();
});
$loop->run();
```

## Troubleshooting

- **A rejected promise exits 0 with no message.** ReactPHP does not print
  unhandled rejections. In examples and tests, always attach a rejection
  handler (`.then(null, ...)`) or an `otherwise()` arm.
- **A timeout that never fires.** The loop must actually run: `Loop::run()` (or
  your host program's loop) drives every timer this library arms.
- **`composer` resolves an old `candy-async`.** <!-- @rename-keep historical package name in a rename-troubleshooting bullet --> The package was renamed to
  `sugarcraft/sugar-async` in the 2026-10 rename; `class_alias` shims were never
  shipped — update use statements.
- Issues: <https://github.com/detain/sugarcraft/issues>

## License

MIT

## Credits and inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.

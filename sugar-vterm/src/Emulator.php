<?php

declare(strict_types=1);

namespace SugarCraft\Vterm;

use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Stream\ReadableStreamInterface;
use SugarCraft\Async\CancellationToken;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Cursor\Cursor;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\Vterm\Handler\OscHandler;
use SugarCraft\Vterm\Handler\ScreenHandler;
use SugarCraft\Vterm\Mode\Mode;
use SugarCraft\Vterm\Msg\FocusInMsg;
use SugarCraft\Vterm\Msg\FocusOutMsg;
use SugarCraft\Vterm\Screen\Screen;
use SugarCraft\Vterm\Screen\Scrollback;
use SugarCraft\Vterm\Sgr\Sgr;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Canonical full-featured terminal emulator.
 *
 * Role-namespaced 2026-12-23: the old `SugarCraft\Vterm\Terminal\Terminal`
 * FQN stays loadable through the class_alias shim in
 * `src/Terminal/Terminal.php` for one major, so consumers written against
 * either name reach this same class.
 *
 * Holds a {@see Parser} and a {@see ScreenHandler} that owns the
 * Buffer, Cursor, Sgr pen, and Mode. `feed()` drives bytes through the
 * parser; accessors return the handler's current state.
 * `feedAsync()`/`feedStream()` are the ReactPHP entry points for the same
 * machine — they deliver the terminal→host reply channel as promise
 * values instead of requiring the caller to poll `replies()`.
 */
final class Emulator
{
    /**
     * Intake ceiling for facade-created grids. A terminal's dimensions are
     * routinely derived from a peer's XTWINOPS/window-size reports — hostile
     * or runaway input must not turn `new Emulator(100000, 100000)` into a
     * multi-gigabyte eager grid. 4096 per axis is far past any real display
     * (the widest hardware mode here is ~4x the largest consumer in the
     * fleet); the low-level {@see Buffer} keeps its `>= 1` guard untouched
     * so engine internals are unaffected, and an injected pre-built Buffer
     * intentionally bypasses the ceiling (the caller already paid for it).
     */
    public const MAX_COLS = 4096;
    public const MAX_ROWS = 4096;

    /**
     * Intake ceiling for the scrollback ring. {@see Scrollback} allocates
     * its slot storage lazily, so the size argument is a worst-case bound,
     * not an upfront commitment from caller-supplied input. One million
     * rows still bounds a fully-used ring's footprint well below any
     * consumer's working set.
     */
    public const MAX_SCROLLBACK = 1_000_000;

    private Parser $parser;
    private ScreenHandler $handler;
    private int $scrollbackSize;

    /**
     * The positional order is the {@see self::new()} order:
     * `scrollbackSize` sits third so the factory is a plain forwarder and
     * `new Emulator(80, 24, 5000)` means the same call as
     * `Emulator::new(80, 24, 5000)`. The two lists are pinned against each
     * other by name and position in
     * `FactoryErgonomicsTest::testConstructorOrderMatchesFactoryOrder`;
     * reordering either one alone re-opens the TypeError trap.
     */
    public function __construct(
        int $cols,
        int $rows,
        int $scrollbackSize = 1000,
        ?Buffer $buffer = null,
        ?Cursor $cursor = null,
        ?Mode $mode = null,
        ?\Closure $onFocusEvent = null,
    ) {
        if ($cols > self::MAX_COLS || $rows > self::MAX_ROWS) {
            throw new \InvalidArgumentException('cols and rows must be <= MAX_COLS/MAX_ROWS (' . self::MAX_COLS . '/' . self::MAX_ROWS . ')');
        }
        if ($scrollbackSize > self::MAX_SCROLLBACK) {
            throw new \InvalidArgumentException('scrollbackSize must be <= MAX_SCROLLBACK (' . self::MAX_SCROLLBACK . ')');
        }
        $this->scrollbackSize = $scrollbackSize;
        $this->handler = new ScreenHandler(
            buffer: $buffer ?? new Buffer($cols, $rows),
            cursor: $cursor,
            sgr: Sgr::empty(),
            mode: $mode,
            scrollback: new Scrollback($scrollbackSize),
            onFocusEvent: $onFocusEvent,
        );
        // 64 KiB string-buffer cap bounds OSC/DCS payload memory. The value
        // equals sugar-ansi-parser's Parser default (65536) today; the ceiling
        // is pinned explicitly via the shared
        // \SugarCraft\Vterm\Renderer::MAX_STRING_BUFFER so this security bound
        // survives any future change to the parser's default.
        // The handler is the parser's sink AND a SubparamsAwareHandler, so the
        // colon continuation flags SGR needs arrive by push — no late-bound
        // back-reference to this parser is wired anywhere.
        $this->parser = new Parser($this->handler, maxStringBuffer: Renderer::MAX_STRING_BUFFER);
    }

    /**
     * Canonical factory — mirrors the constructor params directly (same
     * names, same order, all optional and defaulted): focus-event wiring and
     * a pre-set DEC mode (or injected buffer/cursor) never require positional
     * fillers.
     */
    public static function new(
        int $cols = 80,
        int $rows = 24,
        ?int $scrollbackSize = null,
        ?Buffer $buffer = null,
        ?Cursor $cursor = null,
        ?Mode $mode = null,
        ?\Closure $onFocusEvent = null,
    ): self {
        return new self(
            $cols,
            $rows,
            $scrollbackSize ?? 1000,
            $buffer,
            $cursor,
            $mode,
            $onFocusEvent,
        );
    }

    /**
     * One-shot latch for the {@see self::create()} deprecation notice —
     * once per process, mirroring the house pattern in
     * sugar-style's SolverFactory (static bool + env-gated trigger_error);
     * the test pins re-arm it via ReflectionProperty.
     */
    private static bool $createNoticeEmitted = false;

    /**
     * The house debug flag: `SUGAR_VTERM_DEBUG` set to any value other than
     * empty or "0" opts the process in. Read per call — `create()` is a
     * boot-time factory, not a hot path, so there is nothing to memoize.
     */
    private static function debugFlagSet(): bool
    {
        $value = \getenv('SUGAR_VTERM_DEBUG');

        return $value !== false && $value !== '' && $value !== '0';
    }

    /**
     * Legacy factory kept for source compatibility — the name is the
     * forbidden `create()` spelling (AGENTS.md: factories are `::new()`).
     *
     * @deprecated use `Emulator::new()` instead. Every call still behaves
     *     identically (the delegation below is the whole body). With
     *     `SUGAR_VTERM_DEBUG` set (non-empty, not "0") the first call per
     *     process emits a one-shot E_USER_DEPRECATED naming `new()` as the
     *     live alternative; the default run stays silent so hosts that
     *     escalate warnings (PHPUnit `failOnWarning`) never trip on it.
     *     REMOVED-IN: 2.0.0.
     */
    public static function create(int $cols = 80, int $rows = 24): self
    {
        if (!self::$createNoticeEmitted && self::debugFlagSet()) {
            self::$createNoticeEmitted = true;
            \trigger_error(
                'SugarCraft\Vterm\Terminal\Terminal::create() is deprecated; use Terminal::new()'
                . ' instead (removal in 2.0). This notice fires once per process.',
                \E_USER_DEPRECATED,
            );
        }

        return self::new($cols, $rows);
    }

    /**
     * Drive bytes through the parser.
     *
     * Backwards-compatible query→reply channel: when
     * `$respond` is given, the full queue of terminal→host answers —
     * DA1/DA2, DECRPM, CPR, XTWINOPS … — produced by this feed (plus any
     * earlier ones still queued) is handed to it in request order as the
     * raw bytes a real terminal would write back to the application's
     * tty. Without a callback the answers queue for {@see replies()}
     * draining. `feed()` returns the chaining `$this` — one return shape
     * on both façades (SV-04); the previous `void` had its (absent) value
     * ignored by every caller, so returning `$this` is source-compatible.
     * The undrained queue is a
     * drop-oldest ring; {@see replyOverflowCount()} tells a host whether
     * any answer was evicted before it could drain it.
     *
     * Mirrors charmbracelet/x/vt's `Emulator.Read()` io.Pipe semantics in
     * pull form (x/vt emulator.go L265-281).
     *
     * @param (callable(string): void)|null $respond
     */
    public function feed(string $bytes, ?callable $respond = null): self
    {
        $this->parser->feed($bytes);
        if ($respond !== null) {
            foreach ($this->handler->replies as $reply) {
                $respond($reply);
            }
            $this->handler->replies = [];
        }

        return $this;
    }

    /**
     * Feed captured program output: every newline is expanded to `\r\n`
     * before the bytes reach {@see self::feed()}, applying the README's
     * "Captured-stream gotcha (ONLCR)" normalisation for you. Existing
     * `\r\n` pairs and lone `\r` are collapsed to one break first, so a
     * capture with mixed terminators lands consistently. The transform is
     * idempotent — already-CRLF bytes pass through untouched — which makes
     * it safe over streams a producer may have pre-expanded. The `$respond`
     * query→reply channel behaves exactly as in {@see self::feed()}.
     *
     * @param (callable(string): void)|null $respond
     */
    public function feedCaptured(string $bytes, ?callable $respond = null): self
    {
        return $this->feed(self::expandNewlines($bytes), $respond);
    }

    /**
     * Expand every newline shape to `\r\n` in one pass: collapse `\r\n`
     * pairs, then lone `\r`, then re-expand every remaining `\n`.
     */
    private static function expandNewlines(string $bytes): string
    {
        return str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $bytes);
    }

    /**
     * Drain the queued terminal→host replies (DA1/DA2, DECRPM, CPR,
     * XTWINOPS, DECRQSS setting answers, OSC 4/10/11/12 color queries …)
     * in request order. OSC 52 reads are the lone exception: they are
     * recorded in the clipboard event log, never answered here — emitting
     * the clipboard reply is the host's duty, see
     * {@see self::clipboardEvents()}.
     *
     * @return list<string>
     */
    public function replies(): array
    {
        $pending = $this->handler->replies;
        $this->handler->replies = [];
        return $pending;
    }

    /**
     * Replies evicted by the ring ceilings since construction: nonzero means
     * answers were dropped before any drain saw them.
     */
    public function replyOverflowCount(): int
    {
        return $this->handler->replyOverflowCount();
    }

    /**
     * Async form of {@see feed()}: parse `$bytes` and resolve with the
     * terminal→host answer bytes this feed produced (plus any earlier ones
     * still queued), concatenated in request order — exactly the byte
     * stream `$respond` would have received from {@see feed()}, delivered
     * as the promise value instead of a callback.
     *
     * The parser is pure CPU work with no I/O wait, so the promise is
     * already resolved on return; the async win is composability (the
     * reply channel joins promise pipelines without a callback) and one
     * honest type for callers that must handle replies either way.
     * Mirrors charmbracelet/x/vt `Emulator.Read()` io.Pipe semantics in
     * future form (x/vt emulator.go L265-281).
     *
     * @return PromiseInterface<string>
     */
    public function feedAsync(string $bytes): PromiseInterface
    {
        $this->parser->feed($bytes);
        return resolve($this->drainReplyBytes());
    }

    /**
     * Pump a stream of terminal input through the parser as it arrives.
     *
     * Each `data` event feeds the parser incrementally — no chunking or
     * buffering is imposed, so a sequence split across two events parses
     * exactly as one feed would. On `end` the parser is {@see flush()}ed
     * so an unterminated trailing OSC/DCS still dispatches, then the
     * promise settles. Reply-channel semantics follow {@see feed()}:
     * with `$respond` given, every answer byte string is handed to it the
     * moment its sequence dispatches and the promise resolves with the
     * (empty) remainder; without it, answers queue normally and the
     * promise resolves with all of them concatenated, the caller's
     * single drain for the whole session.
     *
     * A stream that is already closed or ended when attached yields a
     * rejected promise; a stream that `close`s without ever signalling
     * `end` (truncated/aborted input) rejects too, because silently
     * resolving on half-read input would hide a real transport failure.
     * Listeners remove themselves once settled, so a late `data` on a
     * closed pump cannot re-enter the parser — and that holds even when
     * the caller's `$respond` throws: the pump rejects its promise with
     * the callback's error and detaches before the exception surfaces to
     * the emitter (on the `data` route it re-throws for parity with the
     * sync `feed($bytes, $respond)` contract, where a throwing callback
     * bubbles to whoever wrote the bytes). On that data-route failure the
     * replies spliced out of the queue but not yet handed over are DROPPED
     * with the dead pump — unlike sync `feed()`, which leaves its queue
     * intact for a later retry, a rejected promise is the caller's notice
     * and a resurrected answer on a dead stream would be a phantom.
     *
     * Cancellation is cooperative and immediate: pass a sugar-async
     * {@see CancellationToken} (owned by the caller's
     * {@see \SugarCraft\Async\CancellationSource}) as `$cancellation` and the
     * caller can abort mid-stream — the moment `cancel()` is reached the pump
     * detaches every stream listener and rejects the promise with
     * {@see OperationCancelledException}, so a late `data` write can no longer
     * re-enter the parser. This closes the reviewer-agreed gap where the only
     * way to stop a pump was to end the promise's *consumer*, leaving the data
     * listener attached until the stream itself ended or errored.
     *
     * The race is single-shot: whichever of `end`/`error`/`close`/cancel
     * arrives first owns the one settlement (the same settle-once latch the
     * failure paths use), and cancellation is idempotent — a `cancel()` that
     * arrives after the pump already settled is a no-op. A token already
     * cancelled at registration is not an exception: its `onCancel` fires
     * synchronously inside `feedStream` itself, so the returned promise is
     * born rejected and the pump never reads a byte.
     * The pump never closes or pauses `$input` (the stream belongs to the
     * caller), it only stops listening. Mirrors the token-cooperative bridge the
     * sugar-async consumers use (`CancellableQuery::wrap()`): `null` leaves
     * today's behaviour byte-identical (the pre-existing `end`/`error`/`close`
     * settlement paths are untouched); a non-null token rejects promptly with an
     * {@see OperationCancelledException} (a `\RuntimeException` subclass, so
     * callers already catching stream rejections catch a cancel unchanged).
     * The pump unsubscribes its cancellation callback when it settles (the
     * sugar-async {@see \SugarCraft\Async\Subscription} seam), so a token
     * reused across pumps retains nothing after each pump ends.
     *
     * @param (callable(string): void)|null $respond
     *
     * @return PromiseInterface<string>
     */
    public function feedStream(
        ReadableStreamInterface $input,
        ?callable $respond = null,
        ?CancellationToken $cancellation = null,
    ): PromiseInterface {
        if (!$input->isReadable()) {
            return reject(new \RuntimeException('Cannot pump a terminal input stream that is not readable (already ended or closed).'));
        }
        /** @var Deferred<string> $deferred */
        $deferred = new Deferred();
        /** @var array<string, callable> $listeners */
        $listeners = [];
        /** @var bool $settled single-settlement latch, by-ref'd into every listener */
        $settled = false;
        /** @var \SugarCraft\Async\Subscription|null $cancelSubscription by-ref'd so $detach drops the token registration too */
        $cancelSubscription = null;
        $detach = static function () use ($input, &$listeners, &$cancelSubscription): void {
            foreach ($listeners as $event => $listener) {
                $input->removeListener($event, $listener);
            }
            $listeners = [];
            // A settlement without this leaves the cancel closure registered
            // for the token's lifetime — sugar-async documents the duty on
            // onCancel's returned handle; every settle path runs $detach.
            if ($cancelSubscription !== null) {
                $cancelSubscription->unsubscribe();
                $cancelSubscription = null;
            }
        };
        $listeners['data'] = function (string $chunk) use ($respond, $deferred, $detach, &$settled): void {
            if ($settled) {
                return; // defense in depth: a settled pump never re-enters the parser.
            }
            try {
                $this->parser->feed($chunk);
                if ($respond === null) {
                    return;
                }
                // Clear-by-slice BEFORE delivering: a callback that throws
                // mid-loop must not leave already-delivered replies queued
                // for duplicate delivery on the next chunk (an early review finding).
                $pending = $this->handler->replies;
                $this->handler->replies = [];
                foreach ($pending as $reply) {
                    $respond($reply);
                }
            } catch (\Throwable $error) {
                // Anything the callee throws — parser internals (a follow-up
                // review finding) or the caller's own $respond — settles the
                // pump exactly once: reject, detach, then re-throw for
                // parity with the sync feed($bytes, $respond) contract,
                // where the exception bubbles to whoever wrote the bytes.
                // Replies spliced out but never handed over are dropped
                // with the dead pump — the rejection is the caller's
                // notice; a half-dead pump must not re-deliver them.
                $settled = true;
                $detach();
                $deferred->reject($error);
                throw $error;
            }
        };
        $listeners['error'] = function (\Throwable $error) use ($deferred, $detach, &$settled): void {
            if ($settled) {
                return;
            }
            $settled = true;
            $detach();
            $deferred->reject($error);
        };
        $listeners['end'] = function () use ($respond, $deferred, $detach, &$settled): void {
            if ($settled) {
                return;
            }
            $settled = true;
            $tail = '';
            try {
                $this->parser->flush();
                $tail = $this->drainReplyBytes();
                if ($respond !== null && $tail !== '') {
                    $respond($tail);
                    $tail = '';
                }
            } catch (\Throwable $error) {
                // A throwing $respond must still settle and detach: leaving
                // the promise pending with live listeners on a dead pump
                // would hang the caller forever (an early review finding).
                $detach();
                $deferred->reject($error);

                return;
            }
            $detach();
            $deferred->resolve($tail);
        };
        // React emits `close` after every `end` and after an abort; only
        // the one that finds us unsettled matters (end wins when both come).
        $listeners['close'] = function () use ($deferred, $detach, &$settled): void {
            if ($settled) {
                return;
            }
            $settled = true;
            $detach();
            $deferred->reject(new \RuntimeException('Terminal input stream closed before signalling end-of-stream.'));
        };
        foreach ($listeners as $event => $listener) {
            $input->on($event, $listener);
        }
        if ($cancellation !== null) {
            // Cooperative abort: on `cancel()` the pump detaches exactly as the
            // natural settle paths do, then rejects with the sugar-async
            // cancellation signal, so a caller holding a CancellationSource can
            // stop the pump mid-stream instead of only ending its consumer.
            // Registered AFTER the listeners attach so an already-cancelled token
            // — whose onCancel fires synchronously — still has live listeners to
            // remove. Guarded by the same $settled latch the failure paths use,
            // so a cancel racing end/error/close loses cleanly: exactly one
            // settlement, and a reject-after-settle is ignored regardless.
            $cancelSubscription = $cancellation->onCancel(static function () use ($deferred, $detach, &$settled): void {
                if ($settled) {
                    return;
                }
                $settled = true;
                $detach();
                $deferred->reject(new OperationCancelledException(
                    'Terminal input stream pump cancelled by its CancellationToken.',
                ));
            });
        }
        return $deferred->promise();
    }

    /**
     * Force any in-flight string sequence (OSC/DCS/SOS/PM/APC) to
     * dispatch with its current payload and reset to ground. Useful at
     * end-of-stream when you can't wait for a real terminator byte.
     */
    public function flush(): void
    {
        $this->parser->flush();
    }

    /**
     * Consume the whole reply queue as one concatenated byte string,
     * in request order — the delivery shape shared by the async feeds.
     */
    private function drainReplyBytes(): string
    {
        $bytes = implode('', $this->handler->replies);
        $this->handler->replies = [];
        return $bytes;
    }

    /**
     * Full-screen snapshot.  Rebuilds a detached copy of the grid on every
     * call — O(rows × cols) array wrappers (cells are shared readonly
     * objects; the copy separates on write) — so a poll loop that only
     * needs one row should use {@see rowCells()} instead.
     */
    public function screen(): Screen
    {
        return Screen::fromBuffer($this->handler->buffer, $this->handler->scrollback);
    }

    /**
     * Read one live cell without rebuilding the screen snapshot.
     *
     * Out-of-range coordinates return an empty cell, the Buffer policy.
     */
    public function cellAt(int $row, int $col): Cell
    {
        return $this->handler->buffer->cell($row, $col);
    }

    /**
     * Read one live row by value without rebuilding the screen snapshot:
     * streaming consumers (site-map diffs, scrollback pumps) never pay
     * the full-screen rebuild of {@see screen()}.
     *
     * @return array<int, Cell>
     */
    public function rowCells(int $row): array
    {
        return $this->handler->buffer->row($row);
    }

    /**
     * The LIVE mutable grid — a borrow, not a snapshot. It is the very
     * Buffer the handler writes into: mutating it directly changes the
     * frame underneath every later cellAt()/rowCells()/screen() read
     * (screen() rebuilds from this same buffer per call). Take a
     * {@see \SugarCraft\Vterm\Snapshot} — its `of()` accepts this façade
     * — for a frozen copy. Same borrow contract as the root facade's
     * {@see \SugarCraft\Vterm\Renderer::grid()} (SV-04 parity).
     */
    public function grid(): Buffer
    {
        return $this->handler->buffer;
    }

    public function cursor(): Cursor
    {
        return $this->handler->cursor;
    }

    /**
     * True while a DECAWM deferred wrap is armed: a glyph has landed in
     * the last column and the cursor is parked there until the next
     * graphic print consumes it (mirrors xterm `_wrapnext` / charmbracelet
     * x/vt `Emulator.atPhantom`).
     */
    public function isWrapPending(): bool
    {
        return $this->handler->wrapPending;
    }

    public function mode(): Mode
    {
        return $this->handler->mode;
    }

    public function windowTitle(): ?string
    {
        return $this->handler->windowTitle;
    }

    /**
     * The window title with control bytes neutralized — the safe form for
     * display or onward propagation ({@see OscHandler::sanitizeControl()}).
     * {@see self::windowTitle()} keeps the stored-verbatim contract.
     */
    public function windowTitleSanitized(): ?string
    {
        $title = $this->handler->windowTitle;
        return $title === null ? null : OscHandler::sanitizeControl($title);
    }

    /** @return array<int, \SugarCraft\Vterm\Color\Color> Indexed palette overrides set via OSC 4. */
    public function palette(): array
    {
        return $this->handler->palette;
    }

    /**
     * Clipboard events recorded from OSC 52 sequences — DRAIN semantics.
     *
     * Each entry: `['kind' => 'write'|'read', 'selection' => string, 'payload' => string]`
     * (`payload` is base64-encoded content for writes; absent for reads).
     *
     * Like {@see self::replies()}, this returns the accumulated events and
     * clears the log; a second read returns `[]` until more OSC 52 traffic
     * arrives. The log is a bounded ring (drop-oldest past 1024 entries):
     * a hostile program can arm OSC 52 itself, so backlog is capped rather
     * than grown. Consumers needing every event live should poll after each
     * feed. Payload and selection fields are UNTRUSTED remote output.
     *
     * `read` entries are requests, not deliveries: this library never
     * answers an OSC 52 query itself (it owns no output channel) — emitting
     * `OSC 52 ; p ; <base64> ST` back to the requesting program is the
     * consumer's duty on the host it mirrors. The palette and default-color
     * queries (`OSC 4`/`10`/`11`/`12`) are the exception: those replies are
     * answered by the emulator itself on the reply ring — see
     * {@see self::replies()}.
     *
     * @return list<array{kind: string, selection: string, payload?: string}>
     */
    public function clipboardEvents(): array
    {
        $events = $this->handler->clipboardEvents;
        $this->handler->clipboardEvents = [];

        return $events;
    }

    /**
     * Focus events recorded while DECSET 1004 was active (CSI I / CSI O).
     *
     * Each entry is a {@see FocusInMsg} or {@see FocusOutMsg}, oldest first.
     *
     * DRAIN semantics, mirroring {@see self::replies()} and
     * {@see self::clipboardEvents()}: the read returns the backlog and
     * clears it. The log is a bounded ring (drop-oldest past 1024 entries).
     * Consumers wanting live notification instead of draining this list pass
     * an `onFocusEvent` callback to the constructor.
     *
     * @return list<FocusInMsg|FocusOutMsg>
     */
    public function focusEvents(): array
    {
        $events = $this->handler->focusEvents;
        $this->handler->focusEvents = [];

        return $events;
    }

    /**
     * Number of bell characters (BEL 0x07) the stream has produced.
     *
     * Emulator path only: the renderer facade discards BEL inside
     * sugar-ansi-parser's HandlerAdapter before any sink can count it.
     * The counter is monotonic for the terminal's lifetime and is NOT
     * cleared by RIS — a bell is a cue about the stream, not screen
     * state. BEL characters that terminate an OSC string are routed to
     * the OSC dispatcher and do not count.
     */
    public function bells(): int
    {
        return $this->handler->bells;
    }

    public function resize(int $cols, int $rows): void
    {
        if ($cols < 1 || $rows < 1) {
            throw new \InvalidArgumentException('cols and rows must be >= 1');
        }
        if ($cols > self::MAX_COLS || $rows > self::MAX_ROWS) {
            throw new \InvalidArgumentException('cols and rows must be <= MAX_COLS/MAX_ROWS (' . self::MAX_COLS . '/' . self::MAX_ROWS . ')');
        }
        // Resize both screens: the saved alt-state buffer must follow the
        // active one, or leaving DEC 1049 later would restore a stale-size
        // grid into a resized terminal (real terminals resize both).
        $this->handler->resizeBuffers($cols, $rows);
    }

    /**
     * Live grid width, read straight from the handler's buffer — the
     * current value after a {@see self::resize()}, not the constructor
     * echo, and without the O(rows × cols) rebuild a screen() costs.
     */
    public function cols(): int
    {
        return $this->handler->buffer->cols;
    }

    /** Live grid height; same direct-read contract as {@see self::cols()}. */
    public function rows(): int
    {
        return $this->handler->buffer->rows;
    }

    /**
     * Snapshot clone (w4-vt deep-clone semantics): a fresh Parser starts in
     * Ground, so any in-flight string sequence (partial OSC/DCS payload,
     * partial UTF-8 rune) is intentionally dropped — the clone captures
     * committed state only. ScreenHandler::__clone() deep-copies the mutable
     * Buffer/Scrollback (and the saved alt-state buffer) so the clone can
     * never write through into this terminal's grid.
     * The alt-screen saved slots ride that deep copy.
     */
    public function __clone(): void
    {
        // The handler's colon flags arrive by push (SubparamsAwareHandler), so
        // the clone needs no re-attach dance: constructing the clone's own
        // Parser over the cloned handler means the clone's SGR dispatches read
        // the clone's flags — the stale-back-reference this re-attach once
        // patched simply cannot occur any more.
        $this->handler = clone $this->handler;
        $this->parser = new Parser($this->handler, maxStringBuffer: Renderer::MAX_STRING_BUFFER);
    }

    /** @internal */
    public function withBuffer(Buffer $buf): self
    {
        $clone = clone $this;
        $clone->handler->buffer = $buf;
        return $clone;
    }

    /** @internal */
    public function withCursor(Cursor $cursor): self
    {
        $clone = clone $this;
        $clone->handler->cursor = $cursor;
        return $clone;
    }

    /** @internal */
    public function withMode(Mode $mode): self
    {
        $clone = clone $this;
        $clone->handler->mode = $mode;
        return $clone;
    }

    /** @internal */
    public function withWindowTitle(?string $title): self
    {
        $clone = clone $this;
        $clone->handler->windowTitle = $title;
        return $clone;
    }

    /**
     * Replace the active tab stops with explicit column indices.
     *
     * Pass column numbers (0-based). Negative entries are dropped and
     * duplicates collapse into the keyed table; entries at or past the
     * CURRENT grid width are dropped at set time, mirroring the
     * constructor's {@see \SugarCraft\Vterm\Handler\TabHandler::defaults()}
     * law that no stop lives outside the grid.
     * {@see \SugarCraft\Vterm\Handler\ScreenHandler::resizeBuffers()}
     * re-trims on a SHRINK, so a stop never revives after a later
     * widening. To clear all tab stops pass an empty array.
     *
     * @param list<int> $cols
     */
    public function withTabStops(array $cols): self
    {
        $clone = clone $this;
        $stops = [];
        $width = $this->handler->buffer->cols;
        foreach ($cols as $c) {
            $i = (int) $c;
            if ($i >= 0 && $i < $width) {
                $stops[$i] = true;
            }
        }
        $clone->handler->tabStops = $stops;
        return $clone;
    }

    /**
     * Return a new Emulator with a different scrollback buffer size.
     *
     * The ring is always swapped for a fresh {@see Scrollback} of the
     * requested capacity (identity is not stable across the swap), but the
     * last min(count, size) rows are carried over into it, oldest-first: a
     * SHRINK trims to the most recent `size` rows, a GROW keeps everything
     * held. The original terminal keeps its own ring untouched —
     * {@see self::__clone()} deep-copies it before the swap. Pinned by
     * {@see \SugarCraft\Vterm\Tests\Screen\ScrollbackTest::testWithScrollbackSizeCarriesRecentHistory()}
     * and its shrink siblings.
     */
    public function withScrollbackSize(int $size): self
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('scrollbackSize must be >= 1');
        }
        if ($size > self::MAX_SCROLLBACK) {
            throw new \InvalidArgumentException('scrollbackSize must be <= MAX_SCROLLBACK (' . self::MAX_SCROLLBACK . ')');
        }
        $clone = clone $this;
        $clone->scrollbackSize = $size;
        $old = $clone->handler->scrollback;
        $ring = new Scrollback($size);
        // Carry the most recent min(count, size) rows across the swap.
        // at() is O(1) per row and walks oldest→newest, which is exactly
        // push order, so the rebuilt ring keeps the same ordering law the
        // old one had; a shrink drops the oldest front rows, never the
        // tail. The null arm mirrors all()'s loud-safe sparse-slot guard.
        $skip = max(0, $old->count() - $size);
        $total = $old->count();
        for ($i = $skip; $i < $total; $i++) {
            $row = $old->at($i);
            if ($row !== null) {
                $ring->push($row);
            }
        }
        $clone->handler->scrollback = $ring;
        return $clone;
    }

    /**
     * Return a new Emulator reporting the given nominal cell pixel size
     * in XTWINOPS 14t/16t replies. The emulator renders no font, so the
     * classic 8×16 defaults are advisory; mosaic's `probeFontSize()` only
     * consumes them as cell/window ratios.
     */
    public function withCellPixels(int $widthPx, int $heightPx): self
    {
        if ($widthPx < 1 || $heightPx < 1) {
            throw new \InvalidArgumentException('cell pixel size must be >= 1');
        }
        $clone = clone $this;
        $clone->handler->cellWidthPx = $widthPx;
        $clone->handler->cellHeightPx = $heightPx;
        return $clone;
    }

    /**
     * Install (or clear, with null) a DCS passthrough sink. The parser has
     * already consumed the DCS string through ST when the sink fires; a
     * string returned from the sink is queued as a terminal reply, and with
     * no sink installed the silent drop stays byte-identical to history.
     */
    public function attachOnDcs(?\Closure $onDcs): self
    {
        $this->handler->onDcs = $onDcs;

        return $this;
    }

    /**
     * Programmatically enter the alternate screen buffer (DEC 1049 mode).
     * Saves the main screen buffer, cursor, and SGR state.
     */
    public function enableAltScreen(): void
    {
        $this->handler->enterAltScreen();
    }

    /**
     * Programmatically leave the alternate screen buffer.
     * Restores the main screen buffer, cursor, and SGR state.
     */
    public function disableAltScreen(): void
    {
        $this->handler->leaveAltScreen();
    }

    /**
     * Returns true if the alternate screen buffer is currently active.
     */
    public function isAltScreen(): bool
    {
        return $this->handler->mode->isAltScreen();
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Log;

use SugarCraft\Log\Lang;
use SugarCraft\Log\Formatter\TextFormatter;
use SugarCraft\Log\PartsOrder;
use SugarCraft\Log\Support\Stdio;
use SugarCraft\ColorProfile\Probe;
use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Style\Style;

/**
 * Minimal colorful leveled logger.
 * Mirrors charmbracelet/log's Logger API.
 *
 * Output deviation: unlike charmbracelet/log (which writes everything to
 * os.Stderr), this logger writes EVERY level to its main stream — STDOUT by
 * default — chosen for pipe-and-file ergonomics: all levels land on one stream, severe records optionally split. Packagist-era consumers outside this tree may treat it as the contract. Route
 * severe records elsewhere with the `errorStream` knob: levels at or above
 * `errorStreamAt` (default {@see Level::Error}) go to the error stream,
 * everything else to the main stream.
 *
 * Color destination gate: ANSI styling is delivered only to destinations
 * that can render it. When a record's target stream is not a terminal, a
 * {@see TextFormatter} is transparently swapped for its plain (useColors:
 * false) mirror, so log files never bake SGR bytes. A non-empty
 * `CLICOLOR_FORCE` other than `0` overrides the gate; JSON and logfmt formatters emit no ANSI anyway and
 * pass through untouched.
 *
 * Hooks: {@see Hook\HookRegistry} callbacks fire only when records pass
 * through a {@see PsrBridge}; the core Logger::log() path does not dispatch
 * hooks (deliberate — the emit path stays synchronous and allocation-light).
 */
final class Logger
{
    use Mutable;

    /** Alias of the formatter-owned default ([SL-33] one literal, one owner). */
    public const DEFAULT_FORMAT = TextFormatter::DEFAULT_TIME_FORMAT;

    private Formatter $formatter;
    private Level $minLevel;
    private bool $reportTimestamp;
    private ?string $timeFormat;
    private bool $reportCaller;
    private ?string $prefix;
    /** @var array<string,mixed> */
    private array $fields;
    /** @var resource */
    private mixed $stream;
    /** @var resource|null Secondary stream for records at/above $errorStreamAt. */
    private mixed $errorStream = null;
    /** Threshold for routing a record to $errorStream (null = never route). */
    private ?Level $errorStreamAt = null;

    /** Styles for text-formatter level coloring. */
    private Styles $styles;

    /** Whether colors are enabled based on terminal capabilities. */
    private bool $useColors;

    /**
     * Plain mirror (useColors:false) of the current TextFormatter, built once
     * per formatter identity and reused — the C2 destination gate hands file
     * and pipe targets this instead of the styled formatter.
     */
    private ?Formatter $plainVariant = null;
    private ?TextFormatter $plainSource = null;

    /** Parts order for text formatter. */
    private ?PartsOrder $partsOrder;

    /** Size-rotation policy ({@see Rotator}); null means never rotate. */
    private ?Rotator $rotation;

    /** Path behind the main stream when THIS logger opened it (rotation may close/reopen); null for caller resources. */
    private ?string $streamPath = null;

    /** Path behind the error stream when THIS logger opened it; null for caller resources or no error stream. */
    private ?string $errorStreamPath = null;

    /**
     * [sugar-log-003] Latch for the lazy-reopen notice: set when a revive
     * attempt has already announced its failure, cleared when a revive
     * succeeds. Bounds the notice to one line per outage so a long reopen
     * failure cannot flood STDERR, while the [M8] per-record loss notices
     * keep firing (a lost record must always be announced).
     */
    private bool $reopenNoticeSent = false;

    /**
     * [sugar-log-031] Ids of streams that currently hold a torn (newline-less)
     * record fragment: the next record written to that stream leads with a
     * resync newline so the fragment can never fuse with a fresh record
     * mid-line. A completed write clears the entry; an entry whose stream
     * closed before the next write is inert — a recycled id could only ever
     * cost one harmless leading newline, never a merge.
     *
     * @var array<int, true>
     */
    private array $tornStreams = [];

    /**
     * @param Formatter|null $formatter Output formatter (defaults to TextFormatter).
     *                                   A supplied TextFormatter is adopted with the
     *                                   logger's presentation knobs winning:
     *                                   timestamp, time format, caller reporting,
     *                                   styles, and parts order are re-seeded from
     *                                   this logger [PHP-02]. Non-text formatters
     *                                   carry none of that state and are adopted as-is.
     * @param Level|null     $level     Minimum level to emit (defaults to Info).
     * @param string|null    $prefix    Prepended string on every line.
     * @param bool           $reportTimestamp Show a timestamp (main stream).
     * @param string|null    $timeFormat  PHP date format string (default: Y/m/d H:i:s).
     * @param bool           $reportCaller Show file:line of log call site.
     * @param resource|string|null $stream Main output stream (default STDOUT). A
     *                                   string is a file path, opened append-mode.
     * @param resource|string|null $errorStream Secondary stream: records at or
     *                                   above $errorStreamAt are written here instead
     *                                   of $stream (e.g. STDERR, or a log path).
     * @param Level|null     $errorStreamAt Routing threshold; defaults to
     *                                   {@see Level::Error} when $errorStream is given.
     * @param Rotator|null   $rotation    Size rotation applied to path-opened streams (SL-ROT-1);
     *                                   null keeps the write-forever-without-rotating behavior.
     *
     * The $reportTimestamp/$timeFormat/$reportCaller flags shape the library's
     * own TextFormatter (the default, and any formatter a later setReport*()
     * rebuild produces). A custom $formatter ignores them — pass your own
     * flags to JsonFormatter/LogfmtFormatter/etc.
     *
     * @throws \InvalidArgumentException If either stream is neither a writable resource nor an openable path.
     */
    public function __construct(
        ?Formatter $formatter = null,
        ?Level $level = null,
        ?string $prefix = null,
        bool $reportTimestamp = true,
        ?string $timeFormat = null,
        bool $reportCaller = false,
        mixed $stream = null,
        ?PartsOrder $partsOrder = null,
        mixed $errorStream = null,
        ?Level $errorStreamAt = null,
        ?Rotator $rotation = null,
    ) {
        // Probe-driven color decision: disable colors when terminal cannot render them
        $useColors = Probe::colorProfile()->allowsColor();

        // [SL-35] Independent snapshot, not the shared singleton.
        $this->styles = Styles::snapshot();
        $this->useColors = $useColors;
        $this->partsOrder = $partsOrder ?? PartsOrder::new();

        $this->reportTimestamp = $reportTimestamp;
        $this->timeFormat = $timeFormat;
        $this->reportCaller = $reportCaller;

        $this->formatter = $formatter === null ? new TextFormatter(
            $reportTimestamp,
            $timeFormat,
            $reportCaller,
            $useColors,
            $this->styles,
            $this->partsOrder,
        ) : $this->reseedTextFormatter($formatter); // [PHP-02] same adopt seam
                                                     // as withFormatter()
        $this->minLevel = $level ?? Level::Info;
        $this->prefix = $prefix;
        $this->fields = [];
        $this->rotation = $rotation;
        [$this->stream, $this->streamPath] = self::requireStream($stream ?? Stdio::out());

        if ($errorStream === null) {
            $this->errorStream = null;
            $this->errorStreamAt = null;
        } else {
            [$this->errorStream, $this->errorStreamPath] = self::requireStream($errorStream);
            $this->errorStreamAt = $errorStreamAt ?? Level::Error;
        }
    }

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    /**
     * Named-argument constructor — charm's option funcs rendered with PHP's
     * named args: `Logger::new(prefix: 'svc', level: Level::Warn)`.
     *
     * Forwards every argument to {@see __construct()} unchanged (the list IS
     * the constructor's; a hand-copied twin can silently drift out of it).
     */
    public static function new(mixed ...$args): self
    {
        return new self(...$args);
    }

    // -------------------------------------------------------------------------
    // Instance methods
    //
    // The static / global-default facade lives on the sibling {@see Log} class
    // (`Log::debug(...)`, `Log::setLogger(...)`). PHP doesn't allow static and
    // instance methods to share a name on a single class, so the convenience
    // surface is split across two classes.
    // -------------------------------------------------------------------------

    public function log(Level $level, string $message, array $context = []): void
    {
        $this->emit($level, $message, $context, false);
    }

    /**
     * Unlike the level methods, this bypasses the minimum-level filter —
     * but it does not print bare: the Info level label still renders.
     */
    public function print(string $message, array $context = []): void
    {
        $this->emit(Level::Info, $message, $context, true);
    }

    /**
     * Internal emit path — optionally bypasses the level filter.
     *
     * @param Level $level         Log level.
     * @param string $message      Message to emit.
     * @param array  $context       Context key-value pairs.
     * @param bool   $bypassFilter  If true, ignore minLevel and always emit.
     */
    private function emit(Level $level, string $message, array $context, bool $bypassFilter): void
    {
        if (!$bypassFilter && $level->value < $this->minLevel->value) {
            return;
        }

        // Merge child fields with call-site context. array_replace, not
        // array_merge: the latter renumbers integer-ish string keys, so a
        // persistent field "2" lands at 0, the context key "2" cannot shadow
        // it, and the JSON object degrades into a renumbered array.
        // array_replace keeps every key verbatim and lets the right-hand
        // context win — the last-write-wins shadowing law withError promises.
        // [sugar-log-005]
        $merged = \array_replace($this->fields, $context);

        $caller = $this->reportCaller ? CallerFormatter::find() : null;
        $time = new \DateTimeImmutable();

        // [sugar-log-001]/[sugar-log-003] Dead-handle revive: a derived
        // logger (withPrefix() and friends clone the object) shares the
        // parent's path-opened handle, and a rotation by EITHER logger
        // closes it; a reopen that fails at rotation time leaves the same
        // dead handle behind. Every write attempt revives a dead
        // path-opened stream from its recorded path, so one logger's
        // rotation — or one transiently unopenable file — never silently
        // costs a sibling its records. Caller-managed resources report no
        // path and are never reopened here (closing them would be a lie).
        $this->reviveStreams();

        $target = $this->stream;
        if ($this->errorStream !== null && $level->value >= ($this->errorStreamAt ?? Level::Error)->value) {
            // [N5] The setter normalizes the threshold, so the ?? arm keeps
            // the documented default honest even if the invariant were ever
            // broken by a future path: routing must never silently widen to
            // "everything at Info and above".
            $target = $this->errorStream;
        }

        // SL-ROT-1: the bound is checked before the record that trips it is
        // written, so the rotating generation closes at >= maxBytes and the
        // new line lands in the fresh file.
        if ($this->rotation !== null) {
            $target = $this->rotateIfNeeded($target);
        }

        // C2 destination gate: ANSI never bakes into file/pipe output. A
        // TextFormatter aimed at a destination that cannot render styling is
        // swapped for its cached plain mirror; a forcing CLICOLOR_FORCE opts back in.
        $formatter = $this->formatter;
        if ($formatter instanceof TextFormatter && !ColorGate::allowsColor($target)) {
            $formatter = $this->plainMirrorOf($formatter);
        }

        $line = $formatter->format($level, $message, $merged, $time, $caller, $this->prefix);

        $this->writeRecord($target, $line);

        if ($level === Level::Fatal) {
            // [SEC-01] Sweep + flatten the raw caller message before it enters
            // the exception text: an uncaught fatal prints this string through
            // PHP's error output, where surviving ESC/OSC bytes could move the
            // cursor, set the window title, or forge extra lines.
            $swept = \str_replace(["\n", "\r", "\t"], ' ', Sanitize::untrusted($message));

            // [PHP-01] Typed throw: the PsrBridge detects the fatal signal by
            // instanceof, not by message equality. RuntimeException subclass
            // keeps every pre-existing catcher's contract.
            throw new FatalLoggedException(Lang::t('logger.fatal', ['message' => $swept]));
        }
    }

    /**
     * Best-effort single write of a formatted record.
     *
     * [M8] A discarded fwrite() result used to swallow lost records whole:
     * a closed handle, a broken pipe, or a short write simply vanished. A
     * failed write is retried once after flushing buffered bytes; if it
     * still cannot land, the loss is announced on STDERR as a sanitized
     * one-line internal notice. Logging never escalates I/O failure by
     * throwing — callers inside catch blocks must not gain new exceptions.
     *
     * [sugar-log-031] A double short write leaves a record's tail without
     * its newline; the next record to the same stream is then led by a
     * resync newline, keeping every line independently parseable.
     */
    private function writeRecord(mixed $target, string $line): void
    {
        if (!\is_resource($target)) {
            // [m15] requireStream() validated the handle at assignment time;
            // the host may have closed it since. Degrade to a notice.
            $this->reportWriteFailure('stream is no longer a valid resource', $line);

            return;
        }

        // [sugar-log-031] Line atomicity: if a previous write to this very
        // stream came back short, terminate the orphaned fragment before
        // fresh bytes land, or logfmt/JSON readers merge two records into
        // one line. The marker byte leads the payload but stays out of the
        // failure excerpt, so the announced notice is byte-unchanged.
        $id = (int) $target;
        $payload = isset($this->tornStreams[$id]) ? "\n" . $line : $line;
        unset($this->tornStreams[$id]);

        $written = @\fwrite($target, $payload);
        if ($written === \strlen($payload)) {
            return;
        }

        @\fflush($target);
        $rest = $written === false ? $payload : \substr($payload, $written);
        $again = @\fwrite($target, $rest);
        if ($again === \strlen($rest)) {
            return;
        }

        if (false !== $written || false !== $again) {
            // Bytes landed without their newline — this stream is now torn.
            // Nothing accepted means nothing landed, so there is no
            // fragment to resync and the stream stays unmarked.
            $this->tornStreams[$id] = true;
        }

        $this->reportWriteFailure(
            $written === false && $again === false ? 'stream rejected the write' : 'partial write only',
            $line,
        );
    }

    /**
     * Announce a dropped record on STDERR — the logger's own error channel —
     * without throwing. Control bytes and line breaks are swept so a hostile
     * message riding inside the record cannot forge extra notice lines.
     */
    private function reportWriteFailure(string $why, string $line): void
    {
        // [PORT-01] Stdio::err() is SAPI-safe: under php-fpm \STDERR is not
        // even defined, so the bare constant read in the old guard crashed
        // the very path built to report failures.
        $stderr = Stdio::err();
        if (null === $stderr) {
            return;
        }

        $excerpt = \str_replace(["\n", "\r", "\t"], ' ', Sanitize::untrusted($line));
        @\fwrite($stderr, '[sugar-log] log write failed: ' . $why . ': ' . $excerpt . "\n");
    }

    /**
     * Push buffered bytes out to both destinations.
     *
     * PHP buffers file-stream writes, so a process killed with SIGKILL (or
     * any hard-exit path that skips shutdown) loses whatever still sits in
     * the buffer. Call flush() on critical paths before exiting.
     */
    public function flush(): void
    {
        if (\is_resource($this->stream)) {
            @\fflush($this->stream);
        }
        if ($this->errorStream !== null && \is_resource($this->errorStream)) {
            @\fflush($this->errorStream);
        }
    }

    public function debug(string $message, array $context = []): void
    {
        $this->log(Level::Debug, $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->log(Level::Info, $message, $context);
    }

    public function warn(string $message, array $context = []): void
    {
        $this->log(Level::Warn, $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log(Level::Error, $message, $context);
    }

    public function fatal(string $message, array $context = []): void
    {
        $this->log(Level::Fatal, $message, $context);
    }

    /**
     * Cached useColors:false mirror of $source. Rebuilt only when the Logger's
     * formatter identity changes (a new withFormatter() value or a set*()
     * rebuild of the TextFormatter),
     * so the gate costs one identity compare per emit.
     */
    private function plainMirrorOf(TextFormatter $source): Formatter
    {
        if ($this->plainSource !== $source || $this->plainVariant === null) {
            $this->plainVariant = $source->withUseColors(false);
            $this->plainSource = $source;
        }

        return $this->plainVariant;
    }

    /**
     * Whether a message at $level would be emitted under the current minLevel.
     *
     * Lets callers (and the sprintf-formatting `*f` helpers below) skip
     * building an expensive message that would only be discarded by the level
     * filter. Mirrors the guard in {@see emit()}.
     */
    public function enabled(Level $level): bool
    {
        return $level->value >= $this->minLevel->value;
    }

    // Formatted variants. Each guards on enabled() BEFORE sprintf so a
    // filtered-out call never pays the formatting cost (nor triggers argument
    // side effects such as __toString()). `printf` is intentionally excluded —
    // like `print`, it bypasses the level filter and must always render.
    //
    // [M14] Slot two is `mixed`: an array there is context (the historic
    // behavior), anything else is the first sprintf argument — so
    // infof('count %d', 7) formats the way the name promises instead of
    // TypeError-ing. Context alongside real arguments:
    // infof('count %d', ['id' => 1], 7).
    public function debugf(string $format, mixed $context = [], mixed ...$args): void
    {
        if (!$this->enabled(Level::Debug)) {
            return;
        }
        self::parseFormatted($context, $args);
        $this->debug(\sprintf($format, ...$args), $context);
    }

    public function infof(string $format, mixed $context = [], mixed ...$args): void
    {
        if (!$this->enabled(Level::Info)) {
            return;
        }
        self::parseFormatted($context, $args);
        $this->info(\sprintf($format, ...$args), $context);
    }

    public function warnf(string $format, mixed $context = [], mixed ...$args): void
    {
        if (!$this->enabled(Level::Warn)) {
            return;
        }
        self::parseFormatted($context, $args);
        $this->warn(\sprintf($format, ...$args), $context);
    }

    public function errorf(string $format, mixed $context = [], mixed ...$args): void
    {
        if (!$this->enabled(Level::Error)) {
            return;
        }
        self::parseFormatted($context, $args);
        $this->error(\sprintf($format, ...$args), $context);
    }

    public function fatalf(string $format, mixed $context = [], mixed ...$args): void
    {
        if (!$this->enabled(Level::Fatal)) {
            return;
        }
        self::parseFormatted($context, $args);
        $this->fatal(\sprintf($format, ...$args), $context);
    }

    public function printf(string $format, mixed $context = [], mixed ...$args): void
    {
        self::parseFormatted($context, $args);
        $this->print(\sprintf($format, ...$args), $context);
    }

    /**
     * Shared slot-two parse for the formatted helpers (see [M14] above):
     * non-array context becomes the first sprintf argument.
     *
     * @param mixed       $context
     * @param list<mixed> $args
     */
    private static function parseFormatted(mixed &$context, array &$args): void
    {
        if (!\is_array($context)) {
            \array_unshift($args, $context);
            $context = [];
        }
    }

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /** Create a child logger with additional persistent fields. */
    public function with(array $fields): self
    {
        // Same key-preservation law as emit(): a lone with(['5' => ...])
        // must survive under 5, never renumbered to 0. [sugar-log-005]
        return $this->mutate(['fields' => \array_replace($this->fields, $fields)]);
    }

    /**
     * Create a child logger carrying $err under the house-named `err` field
     * (parity with charm's WithError).
     *
     * A string passes through unchanged — the Quick Start's hand-passed
     * `['err' => 'underheated']` shape is exactly what this writes. A
     * Throwable renders as `Class: message`, because the value coercion
     * layer never digs messages out of objects. The field name is a
     * convention, not a RecordKeys::RESERVED envelope name, so claim() leaves
     * it verbatim; and like any persistent field a same-named key in the
     * record's own context hides it at write time (last-write wins). The
     * parent is untouched; this returns a child.
     */
    public function withError(string|\Throwable $err): self
    {
        $value = $err instanceof \Throwable
            ? \get_class($err) . ': ' . $err->getMessage()
            : $err;

        return $this->with(['err' => $value]);
    }

    /**
     * Child logger carrying $prefix on every line.
     *
     * The only spelling for this option: the in-place setPrefix() twin was
     * removed (SL-API-1, 2026-12-10, owner answer I — the ruling retired
     * five setters, not every in-place twin: setStyles() and setRotation()
     * survived it). Where the setter
     * accepted null to clear, this wither takes the prefix string; the no-
     * prefix state is the constructor's (`prefix:` named arg), and to drop a
     * prefix mid-flight you install a prefixless child built from the same
     * knobs.
     *
     * [sugar-log-001] The child shares this logger's stream handle; a
     * rotation by either side closes it, and each side's next write revives
     * its own handle from the path, so neither logger loses records to the
     * other's rotation.
     */
    public function withPrefix(string $prefix): self
    {
        return $this->mutate(['prefix' => $prefix]);
    }

    /**
     * Child logger rendering through $formatter (a plain TextFormatter is
     * re-seeded with this logger's presentation knobs, see the adopt seam).
     *
     * The only spelling for this option: the in-place setFormatter() twin was
     * removed (P3-5, one spelling per option), so swapping the formatter of a
     * logger already shared by reference means installing the child, e.g.
     * `Log::setLogger(Log::logger()->withFormatter($f))`.
     */
    public function withFormatter(Formatter $formatter): self
    {
        return $this->mutate(['formatter' => self::reseedTextFormatter($formatter)]);
    }

    /**
     * Child logger whose threshold is $level.
     *
     * The only spelling for this option: the in-place setMinLevel() twin was
     * removed (P3-5, one spelling per option). Read it back with {@see level()}.
     */
    public function withMinLevel(Level $level): self
    {
        return $this->mutate(['minLevel' => $level]);
    }

    /**
     * Child logger rendering its text line in $partsOrder.
     *
     * The only spelling for this option: the in-place setPartsOrder() twin
     * was removed (SL-API-1, 2026-12-10, owner answer I — the ruling
     * retired five setters, not every in-place twin: setStyles() and
     * setRotation() survived it). A live
     * TextFormatter is rewired through its immutable wither, exactly as the
     * retired setter did; other formatter types carry no parts order.
     */
    public function withPartsOrder(PartsOrder $partsOrder): self
    {
        $changes = ['partsOrder' => $partsOrder];
        if ($this->formatter instanceof TextFormatter) {
            $changes['formatter'] = $this->formatter->withPartsOrder($partsOrder);
        }
        return $this->mutate($changes);
    }

    /**
     * [PHP-02] Adopt-seam re-seed. A bare `new TextFormatter()` carries default
     * presentation state — handing it to a Logger that had caller reporting, a
     * custom time format, styles, or parts order configured silently lost all
     * of it (the inverse of setStyles()/withPartsOrder(), which rewire the live
     * formatter). When the incoming formatter is a TextFormatter, the logger's
     * presentation knobs win. Non-text formatters (Json, Logfmt) carry none of
     * this state and are adopted untouched; on those the Logger-side knobs
     * simply do not apply (the constructor note says the same).
     *
     * Color is formatter-owned [sugar-log-004]: useColors is deliberately NOT
     * in the re-seed list, so an explicit choice survives adoption and every
     * setReport*() rewiring that routes through this seam. The Logger-side
     * probe bool seeds only the default formatter built at construction; the
     * C2 destination gate still degrades styled output to plain mirrors for
     * destinations that cannot render ANSI.
     */
    private function reseedTextFormatter(Formatter $formatter): Formatter
    {
        if (!$formatter instanceof TextFormatter) {
            return $formatter;
        }

        return $formatter
            ->withReportTimestamp($this->reportTimestamp)
            ->withTimeFormat($this->timeFormat)
            ->withReportCaller($this->reportCaller)
            ->withStyles($this->styles)
            ->withPartsOrder($this->partsOrder);
    }

    public function setReportCaller(bool $on): void
    {
        $this->reportCaller = $on;
        // Only rewire TextFormatter; leave non-text formatters (Json, Logfmt)
        // untouched. [sugar-log-004] Rewiring goes through the adopt seam
        // instead of minting a fresh TextFormatter from $this->useColors: the
        // construction-time probe bool used to override an explicitly adopted
        // color choice (a useColors:false formatter flipped back ON here).
        if ($this->formatter instanceof TextFormatter) {
            $this->formatter = $this->reseedTextFormatter($this->formatter);
        }
    }

    public function setReportTimestamp(bool $on): void
    {
        $this->reportTimestamp = $on;
        // Only rewire TextFormatter; leave non-text formatters (Json, Logfmt)
        // untouched — [sugar-log-004] same seam as setReportCaller(), so the
        // live formatter's own color choice survives the toggle.
        if ($this->formatter instanceof TextFormatter) {
            $this->formatter = $this->reseedTextFormatter($this->formatter);
        }
    }

    /**
     * Child logger with a changed timestamp format (parity with charm's
     * WithTimeFormat).
     *
     * The only spelling for this option: the in-place setTimeFormat() twin
     * was removed (SL-API-1, 2026-12-10, owner answer I — one spelling per
     * option for the five knobs that ruling retired; setStyles() and
     * setRotation() survived it). null reverts to the active formatter's
     * default. A live TextFormatter is re-seeded through its immutable
     * wither, so its class
     * and every other formatter option survive; Json/Logfmt resolve their
     * format at construction and keep it. The Logger-side value is retained
     * either way and flows into any TextFormatter adopted later through the
     * adopt seam. To change this on a logger already shared by reference,
     * install the child: `Log::setLogger(Log::logger()->withTimeFormat($f))`.
     */
    public function withTimeFormat(?string $timeFormat): self
    {
        $changes = ['timeFormat' => $timeFormat];
        if ($this->formatter instanceof TextFormatter) {
            $changes['formatter'] = $this->formatter->withTimeFormat($timeFormat);
        }
        return $this->mutate($changes);
    }

    /**
     * Create a child logger with a different main output stream (the error
     * stream, if any, is kept).
     *
     * The only spelling for this option: the in-place setOutput() twin was
     * removed (SL-API-1, 2026-12-10, owner answer I — the ruling retired
     * five setters, not every in-place twin: setStyles() and setRotation()
     * survived it).
     *
     * @param resource|string $stream A stream resource or a file path (opened append-mode).
     * @throws \InvalidArgumentException If $stream is not a resource.
     */
    public function withOutput(mixed $stream): self
    {
        [$childStream, $childPath] = self::requireStream($stream);
        return $this->mutate(['stream' => $childStream, 'streamPath' => $childPath]);
    }

    /**
     * Create a child logger routing severe records to a second stream.
     *
     * The only spelling for this option: the in-place setErrorStream() twin
     * was removed (SL-API-1, 2026-12-10, owner answer I — the ruling
     * retired five setters, not every in-place twin: setStyles() and
     * setRotation() survived it).
     *
     * Records whose level is at or above $errorStreamAt go to this stream
     * instead of the main one; pass null to disable routing again.
     *
     * @param resource|string|null $stream A resource, a file path (opened
     *                                      append-mode), or null to disable.
     * @throws \InvalidArgumentException If a non-null $stream is not a resource.
     */
    public function withErrorStream(mixed $stream, ?Level $errorStreamAt = null): self
    {
        if ($stream === null) {
            return $this->mutate([
                'errorStream' => null,
                'errorStreamAt' => null,
                'errorStreamPath' => null,
            ]);
        }
        [$childStream, $childPath] = self::requireStream($stream);
        return $this->mutate([
            'errorStream' => $childStream,
            'errorStreamPath' => $childPath,
            'errorStreamAt' => $errorStreamAt ?? Level::Error,
        ]);
    }

    /**
     * Styles object for text-formatter styling.
     *
     * A logger built without styles owns an independent snapshot
     * ({@see Styles::snapshot()}), so mutating what logger->styles() returns
     * changes THIS logger only. The process-wide shared instance stays
     * opt-in: whoever passes {@see Styles::shared()} to setStyles() rides
     * (and recolors) the singleton.
     */
    public function styles(): Styles
    {
        return $this->styles;
    }

    /**
     * Child logger rendering its text line with $styles [sugar-log-070].
     *
     * The clone form of the styling knob, born in the sanctioned mutate()
     * shape: a live TextFormatter is rewired through the formatter's own
     * immutable wither, exactly as {@see setStyles()} does in place, so the
     * child carries the new styles and THIS logger is left untouched.
     * Non-text formatters (Json, Logfmt) carry no styles and stay as they
     * are; the Logger-side value is retained either way and flows into any
     * TextFormatter adopted later through the re-seed seam.
     *
     * setStyles() stays for process-knob use: recoloring a logger already
     * handed out by reference, or riding the shared singleton
     * ({@see Styles::shared()}) — see {@see styles()} for the snapshot
     * contract. To restyle a child instead, use this wither.
     */
    public function withStyles(Styles $styles): self
    {
        $changes = ['styles' => $styles];
        if ($this->formatter instanceof TextFormatter) {
            $changes['formatter'] = $this->formatter->withStyles($styles);
        }

        return $this->mutate($changes);
    }

    /**
     * The formatter currently rendering records. A bare `TextFormatter`
     * handed to the constructor or withFormatter() comes back re-seeded with
     * this logger's caller/timestamp/time-format state (SL-14 adopt seam),
     * so the returned object is the one actually on the write path.
     */
    public function formatter(): Formatter
    {
        return $this->formatter;
    }

    /**
     * Minimum level this logger writes. Named for the constructor parameter
     * (`level:`), not `withMinLevel()` — the ctor noun is the source of truth.
     */
    public function level(): Level
    {
        return $this->minLevel;
    }

    /** Prefix string, or null when none is set. */
    public function prefix(): ?string
    {
        return $this->prefix;
    }

    /**
     * Main output stream (mixed: resource or sink accepted by the ctor).
     * Errors at/above the withErrorStream() threshold go to that secondary
     * stream instead; this accessor returns the primary one.
     */
    public function output(): mixed
    {
        return $this->stream;
    }

    /** The rotation policy in force, or null when this logger never rotates. */
    public function rotation(): ?Rotator
    {
        return $this->rotation;
    }

    /**
     * Create a child logger carrying a rotation policy (SL-ROT-1).
     *
     * Rotation only ever applies to streams the Logger opened from a path;
     * a caller-managed resource stream is written untouched, because closing
     * and reopening someone else's handle would be a lie.
     */
    public function withRotation(Rotator $rotation): self
    {
        return $this->mutate(['rotation' => $rotation]);
    }

    /**
     * Single rebuild seam for the with*() family [sugar-log-006]: clone,
     * then apply the named changes. This overrides the trait default because
     * Logger carries state the constructor never sees — persistent fields,
     * path ownership for rotation ([sugar-log-001]'s shared-handle revive),
     * the torn-stream ledger and the plain-mirror cache — so a
     * `new self(...get_object_vars())` splat would silently drop it; the
     * clone keeps every byte the wither does not name, handle included.
     *
     * @param array<string, mixed> $changes Property name => new value
     */
    private function mutate(array $changes): self
    {
        $child = clone $this;
        foreach ($changes as $property => $value) {
            $child->$property = $value;
        }

        return $child;
    }

    /**
     * Install a rotation policy in place. {@see withRotation()} is the clone
     * form and carries the semantics.
     *
     * Dated exemption [sugar-log-007, 2026-12-20]: this in-place twin survives
     * the SL-API-1 ruling (2026-12-10, owner answer I). That ruling retired the
     * five clone-pairable setters — setPrefix, setPartsOrder, setTimeFormat,
     * setOutput, setErrorStream — and never touched rotation; the library docs
     * have listed setRotation() among the surviving process knobs since it
     * landed. The in-place form is how a policy is installed on a logger
     * already shared by reference — the same use that keeps
     * {@see setStyles()} alive.
     */
    public function setRotation(Rotator $rotation): void
    {
        $this->rotation = $rotation;
    }

    /**
     * Restyle this logger in place. The process-knob spelling: it repaints a
     * logger already handed out by reference, and is how the shared
     * singleton ({@see Styles::shared()}) is ridden — see {@see styles()}
     * for the snapshot contract. {@see withStyles()} is the clone form.
     */
    public function setStyles(Styles $styles): void
    {
        $this->styles = $styles;
        if ($this->formatter instanceof TextFormatter) {
            $this->formatter = $this->formatter->withStyles($styles);
        }
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Boundary guard: an output must be a stream resource before it is stored.
     *
     * The path travels with the handle: a stream THIS logger opened from a
     * path string is Logger-owned (rotation may close and reopen it), while
     * a caller-managed resource is never closed, so it reports no path.
     *
     * @return array{0:resource,1:?string} [validated handle, path it was opened from or null]
     * @throws \InvalidArgumentException If $stream is neither a writable resource nor an
     *                                    openable path, or names a non-regular file (a
     *                                    symlink, FIFO or device).
     */
    private static function requireStream(mixed $stream): array
    {
        if (\is_resource($stream)) {
            // [L-030] A read-mode handle survives construction only to fail
            // every write; house [M1] fail-fast refuses non-writable modes at
            // assignment. An unreadable mode string fails closed.
            $meta = @\stream_get_meta_data($stream);
            $mode = \is_array($meta) ? (string) ($meta['mode'] ?? '') : '';
            if ($mode === '' || \strpbrk($mode, 'waxc+') === false) {
                throw new \InvalidArgumentException(Lang::t('logger.unwritable_stream'));
            }

            return [$stream, null];
        }
        if (\is_string($stream) && $stream !== '') {
            // [L-042] Path arm mirrors LogReader::openNoFollow: lstat (never
            // stat) so a planted symlink is refused instead of appended
            // through; the residual TOCTOU is the same disclosed gap as the
            // read side (fopen has no O_NOFOLLOW). Stream URLs (php://...)
            // have no url_stat, so a false lstat falls through to the plain
            // open door below.
            \clearstatcache(true, $stream);
            $stat = @\lstat($stream);
            if ($stat !== false && !self::isRegularMode((int) $stat['mode'])) {
                throw new \InvalidArgumentException(Lang::t('logger.unwritable_path', ['path' => $stream]));
            }
            // Path arm: append mode so a logger never truncates an existing
            // log. Each assignment opens its own handle; path-opened handles
            // are ours to rotate through (caller resources never are).
            $opened = @\fopen($stream, 'a');
            if (\is_resource($opened)) {
                if ($stat !== false && !self::isRegularMode((int) (\fstat($opened)['mode'] ?? 0))) {
                    \fclose($opened);

                    throw new \InvalidArgumentException(Lang::t('logger.unwritable_path', ['path' => $stream]));
                }

                return [$opened, $stream];
            }
            throw new \InvalidArgumentException(Lang::t('logger.unopenable_stream', ['path' => $stream]));
        }
        throw new \InvalidArgumentException(Lang::t('logger.invalid_stream'));
    }

    /**
     * File-type half of an lstat mode: regular files only, symlinks, FIFOs
     * and devices refused (mirrors LogReader::openNoFollow, [L-042]).
     */
    private static function isRegularMode(int $mode): bool
    {
        return ($mode & 0o170000) === 0o100000;
    }

    /**
     * [sugar-log-001, sugar-log-003] Revive pass, run at the top of every
     * emit: a path-opened stream whose handle died (a sibling logger's
     * rotation closed the shared resource, or a rotation-time reopen failed)
     * is reopened from its recorded path before the record routes. The
     * reopen is per-logger — each revived logger owns its fresh handle — and
     * retried on every write, so a failed reopen is a transient outage, not
     * a permanent one.
     */
    private function reviveStreams(): void
    {
        if ($this->streamPath !== null && !\is_resource($this->stream)) {
            $this->stream = $this->reviveHandle($this->stream, $this->streamPath);
        }

        if ($this->errorStreamPath !== null && !\is_resource($this->errorStream)) {
            $this->errorStream = $this->reviveHandle($this->errorStream, $this->errorStreamPath);
        }
    }

    /**
     * Reopen $path append-mode. Success clears the notice latch so the next
     * outage can speak again; failure keeps the dead handle in place (the
     * writeRecord guard then announces the lost record, [M8]) and announces
     * the reopen failure at most once per outage — a bounded cadence, never
     * a silent permanent swallow and never a flood.
     */
    private function reviveHandle(mixed $dead, string $path): mixed
    {
        $reopened = @\fopen($path, 'a');

        if (\is_resource($reopened)) {
            $this->reopenNoticeSent = false;

            return $reopened;
        }

        if (!$this->reopenNoticeSent) {
            $this->reopenNoticeSent = true;
            $this->reportReopenFailure($path);
        }

        return $dead;
    }

    /**
     * Announce a failed revive on stderr. Same shape rule as
     * reportRotationFailure(): plain English, control-byte swept, never
     * thrown, never lang-catalogued.
     */
    private function reportReopenFailure(string $path): void
    {
        $stderr = Stdio::err();

        if ($stderr === null) {
            return;
        }

        $safe = \str_replace(["\n", "\r", "\t"], ' ', Sanitize::untrusted($path));
        @\fwrite($stderr, '[sugar-log] log reopen failed: \'' . $safe . '\' (each lost record is announced separately)' . "\n");
    }

    /**
     * Rotate the stream's backing file when the policy says it is big enough.
     *
     * Runs BEFORE the record that trips the bound (SL-ROT-1): the finished
     * generation may overshoot maxBytes by one record, and the tripping
     * record lands in the fresh file. Failures are announced on stderr and
     * never escalate — logging must not crash the process ([M8] law).
     *
     * @return mixed the (possibly reopened) handle to write through
     */
    private function rotateIfNeeded(mixed $target): mixed
    {
        $rotation = $this->rotation;
        $path = match (true) {
            $target === $this->stream => $this->streamPath,
            $this->errorStream !== null && $target === $this->errorStream => $this->errorStreamPath,
            default => null,
        };

        if ($path === null || $rotation === null || !\is_resource($target)) {
            return $target;
        }

        // [sugar-log-003 precision duty] Flush BEFORE the size stat: fstat
        // reads the on-disk file, so a stat taken while bytes still sit in
        // the stream's userspace buffer under-reads the generation and
        // rotation fires late by exactly the buffered bytes.
        @\fflush($target);
        $size = (int) (\fstat($target)['size'] ?? 0);

        if (!$rotation->shouldRotate($size)) {
            return $target;
        }

        @\fclose($target);

        try {
            $rotation->rotate($path);
        } catch (\RuntimeException $failure) {
            $this->reportRotationFailure($failure->getMessage());
        }

        $reopened = @\fopen($path, 'a');

        if (!\is_resource($reopened)) {
            // The old handle is gone; announce it and let the next write
            // through this target report the loss via writeRecord's guard.
            // The outage is transient from here: every later emit re-opens
            // the path through reviveStreams() [sugar-log-003].
            $this->reportRotationFailure('cannot reopen \'' . $path . '\' after rotation');
            return $target;
        }

        if ($path === $this->streamPath) {
            $this->stream = $reopened;
        } else {
            $this->errorStream = $reopened;
        }

        return $reopened;
    }

    /**
     * Announce a rotation failure on stderr. Mirrors reportWriteFailure()
     * ([m15]): a plain English notice, never lang-catalogued, never thrown.
     */
    private function reportRotationFailure(string $why): void
    {
        $stderr = Stdio::err();

        if ($stderr === null) {
            return;
        }

        @\fwrite($stderr, '[sugar-log] log rotation failed: ' . $why . "\n");
    }
}

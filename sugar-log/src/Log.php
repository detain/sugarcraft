<?php

declare(strict_types=1);

namespace SugarCraft\Log;

use SugarCraft\ColorProfile\Probe;
use SugarCraft\Log\Support\Stdio;

/**
 * Static facade over a process-wide default {@see Logger}.
 *
 * `Log::debug('hi')` is equivalent to `Log::logger()->debug('hi')`.
 * Swap the default logger with `Log::setLogger($custom)` (handy for tests).
 *
 * Lives in its own class because PHP can't have static and instance methods
 * sharing a name on `Logger` itself.
 *
 * Mirrors charmbracelet/log's package-level functions (Default/SetLogger and
 * the log verbs); the formatted `*f()` proxies mirror the instance helpers.
 */
final class Log
{
    private static ?Logger $default = null;

    /**
     * Handler chained ahead of OUR panic wrapper (never our own wrapper —
     * re-install replaces, it does not stack). Null until first install.
     */
    private static mixed $panicPrevious = null;

    /** Monotonic install epoch; stale shutdown hooks self-retire (m5). */
    private static int $panicEpoch = 0;

    /**
     * True while an install owns the exception-handler chain, even when the
     * captured foreign handler is null (PHP's builtin) — null alone cannot
     * tell "first install" from "re-install over a builtin default", and
     * confusing them would chain our own previous wrapper (double reports).
     */
    private static bool $panicInstalled = false;

    /**
     * Count of set_exception_handler() pushes since uninstall; every push
     * (capture-noop and wrapper) has exactly one restorable slot, so
     * removePanicHandler() pops this many to land on the foreign chain.
     */
    private static int $panicPushes = 0;

    /**
     * Get (or lazily create) the process-wide default logger.
     *
     * Mirrors charmbracelet/log.Default. Named `logger()` rather than
     * `default()` (banned by the fleet factory rule) or `new()` (it returns
     * the one shared instance, it does not build one); it is the bare
     * accessor that pairs with {@see setLogger()}.
     */
    public static function logger(): Logger
    {
        return self::$default ??= Logger::new();
    }

    /** Replace the process-wide default logger. */
    public static function setLogger(Logger $logger): void
    {
        self::$default = $logger;
    }

    /** Reset the default logger so the next call rebuilds it. */
    public static function reset(): void
    {
        self::$default = null;
    }

    /**
     * Move the shared logger's threshold to $level in one call and return the
     * logger now installed on the facade.
     *
     * The one-call spelling of `Log::setLogger(Log::logger()->withMinLevel($l))`:
     * the facade exists to spare callers the read-derive-reinstall ceremony, and
     * charm's package-level threshold knob is a single call too. The child comes
     * off the same immutable wither, so a logger another component still holds a
     * reference to keeps its own threshold — only the facade's slot moves.
     *
     * Mirrors charmbracelet/log.SetLevel.
     */
    public static function withMinLevel(Level $level): Logger
    {
        $child = self::logger()->withMinLevel($level);
        self::setLogger($child);

        return $child;
    }

    /**
     * Re-point the shared logger's main output at $stream in one call and return
     * the logger now installed on the facade.
     *
     * The one-call spelling of `Log::setLogger(Log::logger()->withOutput($s))`.
     * $stream accepts what {@see Logger::withOutput()} accepts — a writable
     * stream resource or a non-empty file path (opened append-mode) — and the
     * severe-record error stream, if one is routed, is kept.
     *
     * Mirrors charmbracelet/log.SetOutput.
     *
     * @throws \InvalidArgumentException If $stream is not a writable resource
     *                                   or a path that could be opened.
     */
    public static function withOutput(mixed $stream): Logger
    {
        $child = self::logger()->withOutput($stream);
        self::setLogger($child);

        return $child;
    }

    public static function debug(string $message, array $context = []): void
    {
        self::logger()->log(Level::Debug, $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::logger()->log(Level::Info, $message, $context);
    }

    public static function warn(string $message, array $context = []): void
    {
        self::logger()->log(Level::Warn, $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::logger()->log(Level::Error, $message, $context);
    }

    public static function fatal(string $message, array $context = []): void
    {
        self::logger()->log(Level::Fatal, $message, $context);
    }

    /** Always print, ignoring level filters. */
    public static function print(string $message, array $context = []): void
    {
        self::logger()->print($message, $context);
    }

    /**
     * Formatted proxies mirroring the {@see Logger} `*f` helpers — same
     * sprintf semantics, same context-slot heuristic, same failure posture
     * (fatalf writes the record, then throws RuntimeException).
     */
    public static function debugf(string $format, mixed $context = [], mixed ...$args): void
    {
        self::logger()->debugf($format, $context, ...$args);
    }

    public static function infof(string $format, mixed $context = [], mixed ...$args): void
    {
        self::logger()->infof($format, $context, ...$args);
    }

    public static function warnf(string $format, mixed $context = [], mixed ...$args): void
    {
        self::logger()->warnf($format, $context, ...$args);
    }

    public static function errorf(string $format, mixed $context = [], mixed ...$args): void
    {
        self::logger()->errorf($format, $context, ...$args);
    }

    public static function fatalf(string $format, mixed $context = [], mixed ...$args): void
    {
        self::logger()->fatalf($format, $context, ...$args);
    }

    /**
     * Default for the panic banner: whether it is rendered with SGR styling.
     *
     * The process-global handler never sees the construction-time color probe,
     * so it re-implements the destination decision with the fleet's detection
     * precedence (sugar-colorprofile: `CLICOLOR_FORCE` outranks `NO_COLOR`).
     * m-05: `NO_COLOR=1` must suppress the styled banner even when STDERR is a
     * real TTY — {@see ColorGate} alone cannot express that (it checks only
     * whether the destination can render). The isatty answer is a parameter
     * because {@see \stream_isatty()} cannot be faked under a piped test runner.
     */
    private static function panicFormatterPrefersColor(bool $stderrIsTty): bool
    {
        if (Probe::isForceColor()) {
            return true;
        }

        return $stderrIsTty && !Probe::isNoColor();
    }

    /**
     * Install a panic handler that catches uncaught exceptions and
     * renders them as a styled panic report.
     *
     * On an uncaught exception:
     *  - Restores the terminal from altscreen mode
     *  - Shows the cursor
     *  - Prints a banner with the exception class + message (styled only
     *    when the formatter selected at install time is a pretty one)
     *  - Prints the backtrace with file paths and line numbers
     *  - Collapses repeated stack frames
     *  - Appends a short report footer with filing guidance
     *
     * The shutdown function additionally catches fatal errors (E_ERROR,
     * E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR) that the
     * exception handler cannot catch.
     *
     * Mirrors ratatui ecosystem's `color_eyre` handler.
     *
     * The report goes to STDERR. When $formatter is omitted it is chosen
     * ONCE, at install time, from the terminal's capability:
     * {@see PanicFormatter::pretty()} when STDERR is a TTY (or under
     * a forcing CLICOLOR_FORCE), {@see PanicFormatter::plain()} otherwise. NO_COLOR
     * suppresses pretty() even on a real TTY (m-05). The decision is not
     * re-evaluated per report: a pretty handler installed while STDERR is a
     * TTY still bakes ANSI into a report captured to a file after a later
     * redirect — pass {@see PanicFormatter::plain()} explicitly as $formatter
     * to keep such a destination ANSI-free (m-09).
     *
     * Re-installing REPLACES the previously installed handler and its
     * shutdown hook (one panic reporter per process at a time); the chained
     * "previous" handler captured at install time still runs afterwards.
     *
     * $showLocals/$redactPaths configure the DEFAULT-chosen formatter only —
     * a formatter you build yourself has already made those decisions.
     * Passing both an explicit $formatter and non-default knobs therefore
     * throws: a silently dropped $redactPaths is a privacy failure, not a
     * styling preference, and this API refuses the trap instead of quietly
     * honoring the wrong half of the call.
     *
     * @param PanicFormatter|null $formatter  Omitted: chosen at install time by STDERR capability
     *                                        (never revisited per report, m-09); a NO_COLOR
     *                                        environment suppresses pretty() unless
     *                                        CLICOLOR_FORCE overrides (m-05).
     * @param bool                $showLocals Include local variables in backtrace;
     *                                        applies only to the default-chosen formatter
     *                                        (throws when combined with an explicit one).
     * @param list<string>        $redactPaths Paths to redact from backtrace; same
     *                                        default-formatter-only rule as $showLocals.
     *
     * @throws \InvalidArgumentException If an explicit $formatter is passed together with
     *                                  non-default $showLocals/$redactPaths (they would be
     *                                  silently ignored).
     */
    public static function installPanicHandler(
        ?PanicFormatter $formatter = null,
        bool $showLocals = false,
        array $redactPaths = [],
    ): void {
        if (null !== $formatter && ($showLocals || [] !== $redactPaths)) {
            throw new \InvalidArgumentException(
                'installPanicHandler(): $showLocals/$redactPaths configure only the'
                . ' formatter chosen by default — set them on the PanicFormatter you'
                . ' pass instead of alongside it (silently dropped redaction is the'
                . ' failure mode this refuses)'
            );
        }

        // [PORT-01] SAPI-safe STDERR (php-fpm never defines the constant).
        $panicStderr = Stdio::err();
        $formatter ??= self::panicFormatterPrefersColor(
            null !== $panicStderr && \stream_isatty($panicStderr)
        )
            ? PanicFormatter::pretty($showLocals, $redactPaths)
            : PanicFormatter::plain($showLocals, $redactPaths);

        // set_exception_handler() returns the previously registered handler, but
        // only when we call it. On the FIRST install we register a no-op purely
        // to capture what was registered before us; on RE-install we reuse the
        // foreign handler captured then, so our own earlier wrapper is replaced
        // instead of chained to (which would print a second report per
        // exception — m5). $panicInstalled makes re-install-over-builtin-null
        // distinguishable from a first install whose foreign handler is null.
        if (!self::$panicInstalled) {
            $previousHandler = \set_exception_handler(static function (): void {});
            ++self::$panicPushes;
            self::$panicPrevious = $previousHandler;
            self::$panicInstalled = true;
        } else {
            $previousHandler = self::$panicPrevious;
        }

        // Now register the real handler with the captured previous handler.
        \set_exception_handler(static function (\Throwable $e) use ($formatter, $previousHandler): void {
            self::restoreTerminal();
            $report = $formatter->format($e);
            // [N7] Exotic hosts can lose STDERR entirely; a fwrite to an
            // unavailable stream would raise during panic reporting — exactly
            // when only safe code is allowed to run. [PORT-01] SAPI-safe.
            $bannerStderr = Stdio::err();
            if (null !== $bannerStderr) {
                @\fwrite($bannerStderr, "\n{$report}\n");
            }

            // Chain to previous handler if one was registered.
            if ($previousHandler !== null) {
                $previousHandler($e);
            }
        });
        ++self::$panicPushes;

        // Register shutdown function for fatal errors. PHP offers no way to
        // unregister one, so each hook checks the install epoch and self-retires
        // when a later installPanicHandler() has replaced it (m5).
        $holder = new \ArrayObject(['epoch' => ++self::$panicEpoch]);
        register_shutdown_function(static function () use ($holder, $formatter): void {
            if ($holder['epoch'] !== self::$panicEpoch) {
                return;
            }
            $err = error_get_last();
            if ($err !== null && \in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                self::restoreTerminal();
                $msg = sprintf('%s: %s in %s on line %d', self::fatalTypeName($err['type']), $err['message'], $err['file'], $err['line']);
                // [PORT-01] SAPI-safe: re-resolve at emit time, the install-time
                // handle may be gone.
                $fatalStderr = Stdio::err();
                if (null !== $fatalStderr) {
                    @\fwrite($fatalStderr, "\n{$formatter->format(new \ErrorException($msg))}\n");
                }
            }
        });
    }

    /**
     * Uninstall the handler registered by {@see self::installPanicHandler()},
     * restoring the exception handling that existed before the FIRST install
     * (PHP's builtin default when there was none). PHP cannot unregister the
     * companion shutdown hook, so the install epoch is advanced and every
     * registered hook self-retires. Idempotent: with nothing installed this
     * is a no-op — it never pops a handler sugar-log does not own.
     * {@see self::reset()} deliberately does NOT uninstall the panic
     * handler; this method is its counterpart (install is process-lifetime
     * state like the shared logger's output destination, and must be undoable
     * without one).
     */
    public static function removePanicHandler(): void
    {
        for ($remaining = self::$panicPushes; $remaining > 0; --$remaining) {
            \restore_exception_handler();
        }
        self::$panicPushes = 0;
        self::$panicPrevious = null;
        self::$panicInstalled = false;
        ++self::$panicEpoch;
    }

    /**
     * Restore the terminal to a usable state: exit altscreen and show cursor.
     *
     * Called automatically by the panic handler but also safe to call
     * directly during normal shutdown.
     *
     * @param bool $force Emit the ANSI sequences even when stderr is not a detected
     *                    TTY — the escape hatch for callers that know their stderr is
     *                    a terminal where probing misleads them, and for tests pinning
     *                    the exact wire bytes through a captured pipe. Writing to a
     *                    non-terminal sink under $force is harmless escape noise.
     */
    public static function restoreTerminal(bool $force = false): void
    {
        // Guard: only emit ANSI codes when running in a real TTY.
        // fwrite to a closed or non-TTY stream can cause warnings.
        // stream_isatty() is core PHP — no ext-posix dependency.
        // [PORT-01] SAPI-safe: Stdio::err() never touches an undefined constant.
        $terminalStderr = Stdio::err();
        if (null === $terminalStderr || (!$force && !\stream_isatty($terminalStderr))) {
            return;
        }

        // [SL-30] The altscreen toggle is a capability, not a given: TERM=dumb
        // declares no alternate screen, so the 1049 DECSET is noise there. The
        // cursor-show below is universal and stays unconditional — it is the
        // byte that actually un-breaks a hidden cursor. Unset TERM keeps the
        // historical behavior (emit both).
        $term = \getenv('TERM');
        if ('dumb' !== (false === $term ? '' : $term)) {
            // Exit altscreen mode (SGR 1049).
            \fwrite($terminalStderr, "\x1b[?1049l");
        }
        // Show cursor.
        \fwrite($terminalStderr, "\x1b[?25h");
        \fflush($terminalStderr);

        // Attempt TTY state restore if available.
        if (class_exists(\SugarCraft\Core\Util\Tty::class)) {
            try {
                \SugarCraft\Core\Util\Tty::restoreLast();
            } catch (\Throwable) {
                // Best-effort.
            }
        }
    }

    private static function fatalTypeName(int $type): string
    {
        return match ($type) {
            E_ERROR      => Lang::t('log.fatal_error'),
            E_PARSE      => Lang::t('log.fatal_parse'),
            E_CORE_ERROR => Lang::t('log.fatal_core'),
            E_COMPILE_ERROR => Lang::t('log.fatal_compile'),
            E_USER_ERROR => Lang::t('log.fatal_user'),
            default      => Lang::t('log.fatal_shutdown'),
        };
    }
}

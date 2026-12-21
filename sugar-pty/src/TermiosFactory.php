<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Pty\Contract\Termios;
use SugarCraft\Pty\Posix\PosixTermios;
use SugarCraft\Pty\Posix\SttyTermios;
use SugarCraft\Pty\Support\OpenFlags;

/**
 * Factory that opens a Termios for the given fd.
 *
 * Tries PosixTermios (FFI) first. On Throwable or when
 * SUGARCRAFT_TERMIOS=stty is set, falls back to SttyTermios.
 *
 * Every fallback is logged via error_log, numbered with a per-process
 * count and carrying the reason PosixTermios failed.
 *
 * isAtty() honesty: neither backend returns a silent false floor when
 * ext-posix is absent — PosixTermios answers through the libc isatty(3)
 * handle it already holds, SttyTermios probes `stty size`. A false from
 * a factory-returned Termios therefore means the fd is genuinely not a
 * terminal (or the probe itself failed), never "we could not look".
 *
 * The open(2) flags this class used to publish moved to
 * {@see \SugarCraft\Pty\Support\OpenFlags} (sugar-pty-014): they qualify
 * a syscall, not a backend choice. The members left here forward to that
 * home for one release and are deprecated.
 *
 * @see portable-pty.Termios
 */
final class TermiosFactory
{
    private const PREFERRED = 'PosixTermios';
    private const FALLBACK = 'SttyTermios';

    /**
     * FFI→stty fallbacks taken in this process. It replaced a log-once
     * boolean: in a long-running process (an FPM worker, a REPL) only the
     * FIRST fallback was ever logged, so a mid-session degradation was
     * silent. Each fallback is now logged with its ordinal, which keeps the
     * events distinguishable without a per-call flood guard -- the factory
     * runs once per opened termios, not per byte.
     */
    private static int $fallbackCount = 0;

    /**
     * Deprecated alias of {@see \SugarCraft\Pty\Support\OpenFlags::O_RDWR}.
     *
     * @deprecated 2026-12-21 (sugar-pty-014) — `open(2)` flags are not this
     *     factory's category. Read `O_RDWR` from
     *     {@see \SugarCraft\Pty\Support\OpenFlags::O_RDWR}; this const is a
     *     forwarding alias with no value of its own, removed after one release.
     */
    public const O_RDWR = OpenFlags::O_RDWR;

    private function __construct() {}

    /**
     * Deprecated alias of {@see \SugarCraft\Pty\Support\OpenFlags::oNoCtty()}.
     *
     * @deprecated 2026-12-21 (sugar-pty-014) — call
     *     {@see \SugarCraft\Pty\Support\OpenFlags::oNoCtty()}; the value and
     *     its per-family rationale live there. This forwarder is removed after
     *     one release.
     */
    public static function oNoCtty(): int
    {
        return OpenFlags::oNoCtty();
    }

    /**
     * Deprecated alias of {@see \SugarCraft\Pty\Support\OpenFlags::oNoCttyFor()}.
     *
     * @deprecated 2026-12-21 (sugar-pty-014) — call
     *     {@see \SugarCraft\Pty\Support\OpenFlags::oNoCttyFor()}.
     */
    public static function oNoCttyFor(string $family): int
    {
        return OpenFlags::oNoCttyFor($family);
    }

    /**
     * Open a Termios for the given fd.
     *
     * `$fd` is the raw OS descriptor — take it from
     * {@see \SugarCraft\Pty\Contract\MasterPty::fd()}. Casting a PHP
     * stream resource to int yields the resource ID, not the fd, and
     * the resulting ioctls would silently target the wrong file.
     *
     * Tries PosixTermios (FFI) first. On Throwable or when
     * SUGARCRAFT_TERMIOS=stty is set, falls back to SttyTermios.
     *
     * Every fallback is logged (see {@see fallbackCount()}); the forced
     * `SUGARCRAFT_TERMIOS=stty` path is a choice, not a fallback, and is
     * neither logged nor counted.
     */
    public static function open(int $fd): Termios
    {
        if (\getenv('SUGARCRAFT_TERMIOS') === 'stty') {
            return new SttyTermios($fd);
        }

        try {
            return new PosixTermios($fd);
        } catch (\Throwable $e) {
            self::$fallbackCount++;
            \error_log(\sprintf(
                '[TermiosFactory] PosixTermios unavailable for fd=%d (fallback #%d in this process): %s; using stty fallback',
                $fd,
                self::$fallbackCount,
                $e->getMessage(),
            ));
            return new SttyTermios($fd);
        }
    }

    /**
     * How many FFI→stty fallbacks {@see open()} has taken in this process.
     * A diagnostic for long-running hosts: a non-zero, growing value means
     * termios is degrading mid-session, not merely at startup.
     */
    public static function fallbackCount(): int
    {
        return self::$fallbackCount;
    }

    /**
     * Return which backend is in use for the given fd.
     *
     * Returns 'PosixTermios' or 'SttyTermios'.
     */
    public static function which(int $fd): string
    {
        if (\getenv('SUGARCRAFT_TERMIOS') === 'stty') {
            return self::FALLBACK;
        }

        try {
            new PosixTermios($fd);
            return self::PREFERRED;
        } catch (\Throwable) {
            return self::FALLBACK;
        }
    }
}

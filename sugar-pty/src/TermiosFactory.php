<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Pty\Contract\Termios;
use SugarCraft\Pty\Posix\PosixTermios;
use SugarCraft\Pty\Posix\SttyTermios;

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

    /** `O_RDWR` flag — value is identical on Linux and macOS. */
    public const O_RDWR = 0x0002;

    private function __construct() {}

    /**
     * Platform-specific `O_NOCTTY` flag for `posix_openpt()` / `open()`.
     *
     * Per-family numbers come from {@see oNoCttyFor()}: Linux 0o400,
     * macOS 0x20000, and FreeBSD's 0o200 for every host the 'BSD'
     * family bucket answers for; unmapped families throw. The no-ctty
     * guarantee below therefore holds where the number is correct for
     * the host — see the BSD disclosure on {@see oNoCttyFor()}. Where
     * it is, this flag prevents the PTY from becoming the process's
     * controlling terminal when `setsid()` + `TIOCSCTTY` are called
     * explicitly via `ControllingTerminal::claim()`.
     *
     * @see ControllingTerminal::claim()
     * @see oNoCttyFor()
     */
    public static function oNoCtty(): int
    {
        return self::oNoCttyFor(\PHP_OS_FAMILY);
    }

    /**
     * Per-family O_NOCTTY (PTY-27, sugar-pty-026). These numbers are
     * NOT portable: Linux 0o400, the BSD leg's 0o200, Darwin 0x20000,
     * Solaris 0x10000. The old ternary gave every unmapped family the
     * Linux octal — on a FreeBSD host 0o400 is O_NOFOLLOW, so the
     * "prevent a stray ctty" flag would instead have silently changed
     * symlink semantics on the PTY master open. Unmapped families now
     * throw rather than mis-open.
     *
     * The 'BSD' leg is FreeBSD-scoped (sugar-pty-008): 0o200 is
     * value-correct from FreeBSD's `fcntl.h` (it collides with nothing
     * there) but transcribed, not measured — UNEXERCISED until a BSD
     * CI seat exists, the same disclosure class as the FreeBSD legs of
     * {@see SizeIoctl::requestsFor()} and ControllingTerminal's
     * TIOCSCTTY map. It is not portable inside the family it keys on:
     * NetBSD's O_NOCTTY is 0o400, so this leg hands a NetBSD host a
     * value that is not O_NOCTTY there, and OpenBSD and DragonFly are
     * unvalidated. What bounds the conflation is the open path, not
     * this map: every FFI open runs through {@see Libc::bsdLibraryPath()},
     * which refuses OpenBSD, NetBSD and DragonFly by name
     * (sugar-pty-007), so FreeBSD is the only BSD that consumes this
     * flag today. A per-OS value set is the forward fix once a BSD CI
     * seat can measure it.
     *
     * @throws PtyException for unmapped families
     */
    public static function oNoCttyFor(string $family): int
    {
        return match ($family) {
            'Linux' => 0o400,
            'Darwin' => 0x20000,
            'BSD' => 0o200,
            default => throw new PtyException(
                "sugar-pty has no validated O_NOCTTY for platform family '{$family}'",
            ),
        };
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

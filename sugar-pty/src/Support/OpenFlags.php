<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Support;

use SugarCraft\Pty\PtyException;

/**
 * The `open(2)` flags sugar-pty hands to libc.
 *
 * These belong with the syscall they qualify. They used to sit on
 * {@see \SugarCraft\Pty\TermiosFactory}, whose advertised job is choosing
 * between the FFI and `stty` termios backends — so a caller looking up how
 * a PTY master is opened had to read a backend chooser to learn the access
 * mode (sugar-pty-014). The factory keeps deprecated forwarding members for
 * one release; new callers, and sugar-pty itself, reach this class.
 *
 * A final static holder: the values are ABI facts, so there is nothing to
 * instantiate. Only `O_RDWR` is a plain number — `O_NOCTTY` is not portable
 * and is answered per platform family by {@see oNoCttyFor()}.
 */
final class OpenFlags
{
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
     * {@see \SugarCraft\Pty\SizeIoctl::requestsFor()} and ControllingTerminal's
     * TIOCSCTTY map. It is not portable inside the family it keys on:
     * NetBSD's O_NOCTTY is 0o400, so this leg hands a NetBSD host a
     * value that is not O_NOCTTY there, and OpenBSD and DragonFly are
     * unvalidated. What bounds the conflation is the open path, not
     * this map: every FFI open runs through {@see \SugarCraft\Pty\Libc::bsdLibraryPath()},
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
}

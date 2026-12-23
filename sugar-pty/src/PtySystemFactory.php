<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Pty\Contract\PtySystem;
use SugarCraft\Pty\Exception\UnsupportedPlatformException;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Windows\ConPtySystem;
use SugarCraft\Pty\Windows\Kernel32ConPty;

/**
 * Resolves a host-appropriate {@see PtySystem} implementation. Lets
 * application code stay DI-friendly without hard-coding the backend
 * at the call site.
 *
 * Linux / macOS / BSD → {@see PosixPtySystem}. Solaris is refused at
 * factory entry with {@see UnsupportedPlatformException::forSolarisUnavailable()}
 * (sugar-pty-006): PTY-27's per-family maps carry no Solaris soname,
 * winsize/TIOCSCTTY request numbers or O_NOCTTY flag, so the old shared
 * POSIX arm only deferred that truth to the first libc bind — an
 * unmapped host now hears it at construction instead.
 * Windows → {@see ConPtySystem} (needs Windows 10 1809+ and PHP 8.4+
 * with the ffi extension; the availability refusal arrives at
 * `$system->open()`, not here).
 *
 * The factory is dependency-free — no FFI handles allocated, no
 * `/dev/ptmx` probe — so constructing it is cheap enough to call from
 * tests and bootstrappers alike. The actual PTY syscalls only run
 * when a caller invokes `$system->open()`. On Windows the ConPTY FFI
 * load is likewise deferred into `open()`, which is why this file may
 * name {@see Kernel32ConPty} only through its static `supported()`
 * probe (which gates on the OS family before touching FFI at all).
 *
 * Backend selection is controlled by `SUGARCRAFT_PTY_BACKEND`:
 * `posix-ffi` (default on POSIX; on a Windows host it throws
 * {@see UnsupportedPlatformException} naming `auto` as the forgiving mode —
 * the pin must never be answered with ConPTY semantics), `conpty` (forces the
 * Windows ConPTY backend; on a non-Windows host it throws
 * {@see UnsupportedPlatformException} naming the probe's reason), `auto`
 * (same as unset / default behaviour). Any other value, including the
 * never-implemented `sidecar` and `pecl` names that earlier releases
 * reserved, throws \InvalidArgumentException. Both hard pins refuse their
 * contradicting platform symmetrically.
 *
 * Design antecedent: charmbracelet/x/xpty's platform split between its
 * `UnixPty` and `ConPty` legs. xpty resolves that choice inside its own
 * open path and records no symbol of this name, so this factory is the
 * resolution layer sugar-pty adds on top of the split — not a mirror.
 */
final class PtySystemFactory
{
    private const VALID_BACKENDS = ['posix-ffi', 'conpty', 'auto'];

    /**
     * Default factory entry point. Respects `SUGARCRAFT_PTY_BACKEND`
     * when set, otherwise falls back to platform-appropriate behaviour.
     *
     * @throws UnsupportedPlatformException when a pinned backend
     *     (`posix-ffi`, `conpty`) contradicts the host platform, or the
     *     host itself is Solaris (named refusal, sugar-pty-006).
     * @throws \InvalidArgumentException    on an unrecognised value.
     */
    public static function new(): PtySystem
    {
        $backend = \getenv('SUGARCRAFT_PTY_BACKEND');

        if ($backend === false || $backend === '' || $backend === 'auto') {
            return self::forPlatform(\PHP_OS_FAMILY);
        }

        return self::resolveFor($backend, \PHP_OS_FAMILY);
    }

    /**
     * Explicit-platform variant of {@see new()} for tests: resolves a
     * pinned backend name against a platform string (PHP `PHP_OS_FAMILY`
     * values) without touching the environment or the host OS family.
     *
     * @throws UnsupportedPlatformException when the pin and the platform
     *     contradict each other in either direction, or the platform has
     *     no backend at all ('Solaris' is refused by name, sugar-pty-006).
     * @throws \InvalidArgumentException    on an unrecognised value.
     */
    public static function resolveFor(string $backend, string $platform): PtySystem
    {
        if ($backend === 'auto') {
            return self::forPlatform($platform);
        }

        if ($backend === 'posix-ffi') {
            // The pin means POSIX; a silent ConPTY answer would let an
            // operator believe FFI semantics held while Windows bindings
            // answered. Refuse the contradiction, symmetric with conpty.
            if ($platform === 'Windows') {
                throw UnsupportedPlatformException::forPosixFfiUnavailable($platform);
            }

            return self::forPlatform($platform);
        }

        if ($backend === 'conpty') {
            if ($platform === 'Windows') {
                return new ConPtySystem();
            }

            $reason = Kernel32ConPty::supported()
                ?? 'the availability probe found no reason, yet this host is not Windows';

            throw UnsupportedPlatformException::forConPtyUnavailable($reason);
        }

        throw new \InvalidArgumentException(\sprintf(
            'Unknown SUGARCRAFT_PTY_BACKEND value %s. Recognised values: %s.',
            \var_export($backend, true),
            \implode(', ', self::VALID_BACKENDS),
        ));
    }

    /**
     * Explicit-platform variant for tests: returns the implementation
     * the factory would pick for the given `$platform` string (matches
     * PHP's `PHP_OS_FAMILY` values: 'Linux', 'Darwin', 'BSD', 'Solaris',
     * 'Windows', 'Unknown').
     *
     * @throws UnsupportedPlatformException for 'Solaris' by name
     *     (sugar-pty-006) and for any family outside both backends.
     */
    public static function forPlatform(string $platform): PtySystem
    {
        return match ($platform) {
            'Linux', 'Darwin', 'BSD' => new PosixPtySystem(),
            'Solaris' => throw UnsupportedPlatformException::forSolarisUnavailable(),
            'Windows' => new ConPtySystem(),
            default => throw UnsupportedPlatformException::forPosixOnly($platform),
        };
    }

    private function __construct() {}
}

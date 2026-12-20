<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Exception;

use SugarCraft\Pty\Lang;
use SugarCraft\Pty\PtyException;

/**
 * Raised when {@see \SugarCraft\Pty\PtySystemFactory::new()} can
 * not return a PTY system for the current host — today that means a
 * platform outside both backends (neither of the POSIX families nor
 * Windows), a Solaris host (refused by name since sugar-pty-006, not
 * ridden into a first-libc-use explosion), or a Windows host the
 * ConPTY probe refuses.
 *
 * The two POSIX/ConPTY families are covered; the message keeps a
 * pointer at the issue tracker so users on any remaining platform can
 * upvote / request the work without needing to read the source.
 *
 * Every message in this family speaks through a cataloged `platform.*`
 * key (sugar-pty-006, i18n every-or-none): the refusals are exactly the
 * operator-actionable throw class PTY-25 says gets keys, so none of them
 * stays raw English while another is translated.
 *
 * Extends {@see PtyException} so callers that already catch the
 * generic sugar-pty error type don't miss it.
 */
final class UnsupportedPlatformException extends PtyException
{
    public static function forPosixOnly(string $detectedPlatform): self
    {
        return new self(Lang::t('platform.no_backend', [
            'platform' => $detectedPlatform,
        ]));
    }

    /**
     * Raised when the Windows ConPTY backend is asked for on a host where it
     * cannot work, carrying the reason the availability probe found.
     *
     * ## Why the reason is in the message and not in a code
     *
     * There are four distinct ways to land here — not Windows, PHP below the
     * FFI floor this package requires on Windows, ext-ffi absent, or a Windows
     * old enough to have no `CreatePseudoConsole` export (pre-1809) — and the
     * four have four different fixes. "Windows ConPTY is not available" tells a
     * user none of them, and the upgrade-one-thing reflex sends someone with a
     * missing extension to upgrade PHP. {@see \SugarCraft\Pty\Windows\ConPtyApi::supported()}
     * already knows which one it is; this factory is where that knowledge becomes
     * a sentence.
     *
     * The wording deliberately does NOT point at the issue tracker the way
     * {@see forPosixOnly()} does: by the time this fires, the ConPTY primitives
     * exist in this package, and the remaining work is a platform binding the
     * caller's own host is missing, not a feature request.
     */
    /**
     * Raised when the POSIX pty backend is hard-pinned on a host it cannot
     * bind. Mirrors {@see forConPtyUnavailable()}: the forgiving mode is
     * `auto`, and a pin that says POSIX must never be quietly answered
     * with ConPTY (no `fd()`/`stream()`, `kill(2)` collapse) just because
     * the host happens to be Windows — operators believing FFI semantics
     * held was the exact failure this symmetric refusal removes (PTY-15).
     */
    public static function forPosixFfiUnavailable(string $detectedPlatform): self
    {
        return new self(Lang::t('platform.posix_ffi_unavailable', [
            'platform' => $detectedPlatform,
        ]));
    }

    public static function forConPtyUnavailable(string $reason): self
    {
        return new self(Lang::t('platform.conpty_unavailable', [
            'reason' => $reason,
        ]));
    }

    /**
     * Raised when the factory is asked for a PTY system on a Solaris host
     * (sugar-pty-006). Solaris used to ride the generic POSIX arm: the
     * construction succeeded silently and the failure only surfaced at the
     * first libc use, where PTY-27's per-family maps refuse the unmapped
     * soname, winsize and TIOCSCTTY request numbers and O_NOCTTY flag.
     * Naming the platform at factory entry turns that deep explosion into
     * an honest early refusal; the issue-tracker pointer stays, because
     * unlike the ConPTY refusals the Solaris bindings genuinely do not
     * exist yet.
     */
    public static function forSolarisUnavailable(): self
    {
        return new self(Lang::t('platform.solaris_unavailable'));
    }
}

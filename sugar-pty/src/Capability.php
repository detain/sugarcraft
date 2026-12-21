<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Pty\Contract\PtySystem;

/**
 * The capability alphabet the PTY backends answer with.
 *
 * WHY THIS EXISTS. Every {@see PtySystem} ships a free-form `capabilities()`
 * map, and the two shipped backends do NOT emit the same keys: POSIX answers
 * `pty` / `termios` / `signal`, ConPTY answers `conpty` /
 * `controllingTerminal` / `signals` / `fd`. A caller probing that map has to
 * invent a default for every key it reads, and the two defaults this library
 * taught were contradictory — the README said `?? false`, candy-code's
 * `Support\PtyBackend` said `?? true`. Neither was wrong: on POSIX the
 * absence of `controllingTerminal` means the historical true, while ConPTY
 * answers the same key `false`. Guessing it the other way round is what
 * refused every pty-backed run on Windows (LANE-CC win smoke red,
 * 2026-11-11). This enum moves every default into the library, so the
 * question "does this backend do X?" has one answer per key and a caller
 * cannot get it wrong by omission.
 *
 * The case values are the keys AS EMITTED, frozen: `capabilities()` stays the
 * raw view for BC, so `signal` (POSIX's spelling) and `signals` (ConPTY's)
 * are two cases rather than one renamed key. Renaming either map breaks
 * every existing reader, and an alphabet that did not cover what is actually
 * on the wire would be a third spelling to memorise. The set-equality pin in
 * `tests/Contract/InterfacesTest.php` is what keeps this list from drifting
 * behind the maps.
 *
 * No charmbracelet upstream: the cases are the union of this package's own
 * two capability maps — there is no upstream symbol that enumerates them.
 *
 * @see PtySystem::capabilities() — the raw per-backend view
 * @see Posix\PosixPtySystem::supports()
 * @see Windows\ConPtySystem::supports()
 */
enum Capability: string
{
    /** A pseudo-terminal pair is allocated at all. ConPTY omits the key because its map names the Windows mechanism instead — it is still a pty, so the fallback says true. */
    case Pty = 'pty';

    /** Line-discipline (termios) control is available. POSIX's map answers true; there is no termios on Windows, so the fallback says false. */
    case Termios = 'termios';

    /** Signal delivery works — POSIX's spelling. See {@see self::Signals} for ConPTY's. */
    case Signal = 'signal';

    /** The backend is a ConPTY pseudo console. True only for {@see \SugarCraft\Pty\Windows\ConPtySystem}. */
    case ConPty = 'conpty';

    /** A child can be given a controlling terminal (`TIOCSCTTY`). POSIX can and its map simply never says so; ConPTY cannot and says so out loud. */
    case ControllingTerminal = 'controllingTerminal';

    /** Signal semantics — ConPTY's spelling of {@see self::Signal}. POSIX's map never names it, and POSIX does deliver signals. */
    case Signals = 'signals';

    /** The master exposes a real OS file descriptor. A POSIX master has one; `ConPtyMasterPty::fd()` throws and ConPTY's map answers false. */
    case Fd = 'fd';

    /**
     * The honest answer for a backend whose raw map omits this key.
     *
     * This is the default that used to live in each caller's head, and the
     * only place it may now live. It is per key rather than per backend: a
     * backend with an opinion states it in `capabilities()` and is never
     * asked twice, and the fallback carries the rest. `controllingTerminal`,
     * `signals` and `fd` are true because the POSIX backend genuinely does
     * all three without naming them; `termios`, `signal` and `conpty` are
     * false because the mechanism they name is not there.
     */
    public function fallback(): bool
    {
        return match ($this) {
            self::Pty,
            self::ControllingTerminal,
            self::Signals,
            self::Fd => true,
            self::Termios,
            self::Signal,
            self::ConPty => false,
        };
    }

    /**
     * Ask any {@see PtySystem} whether it supports this capability.
     *
     * The contract-typed route, and the one a consumer that holds a
     * `PtySystem` (rather than a named backend) uses: it reads the raw map
     * every implementation must have, so it also answers honestly for a
     * backend that predates {@see self::readFrom()} — a test stub, or a
     * third-party implementation.
     */
    public function ask(PtySystem $system): bool
    {
        return $this->readFrom($system->capabilities());
    }

    /**
     * Merge one raw capability map with this key's fallback.
     *
     * The whole merge law in one place, and it is not `??`: a key that IS
     * present answers even when its answer is `false`, and only an absent
     * key falls back to {@see self::fallback()}.
     *
     * @param array<string, bool> $capabilities
     */
    public function readFrom(array $capabilities): bool
    {
        return \array_key_exists($this->value, $capabilities)
            ? (bool) $capabilities[$this->value]
            : $this->fallback();
    }
}

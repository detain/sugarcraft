<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Contract;

/**
 * Factory for opening master/slave PTY pairs and reporting platform
 * capabilities.
 *
 * @see portable-pty.PtySystem
 */
interface PtySystem
{
    /**
     * Open a fresh master/slave PTY pair.
     *
     * @see creack/pty.Open()
     * @see portable-pty.PtySystem.open()
     */
    public function open(int $cols = 80, int $rows = 24): PtyPair;

    /**
     * Return platform capability flags — the RAW per-backend view.
     *
     * The two shipped maps are deliberately disjoint (POSIX answers
     * `pty` / `termios` / `signal`, ConPTY answers `conpty` /
     * `controllingTerminal` / `signals` / `fd`) and that stays true for BC:
     * every key either map emits is a case of
     * {@see \SugarCraft\Pty\Capability}, which is where the alphabet lives.
     *
     * Ask a capability through that enum —
     * `\SugarCraft\Pty\Capability::ask($system)` — rather than indexing
     * this map with a guessed `?? true` / `?? false`. The two spellings of
     * "absent" disagreed across consumers (the README taught `?? false`,
     * candy-code's `Support\PtyBackend` needed `?? true`), and the wrong
     * guess on `controllingTerminal` refused every pty-backed run on
     * Windows; {@see \SugarCraft\Pty\Capability::fallback()} now owns that
     * default.
     *
     * `supports(Capability): bool` is implemented by both shipped backends
     * and is NOT declared here on purpose: an interface method is required,
     * so adding it would fatal every in-tree stub that implements this
     * contract (sugar-pty's PtyLimiter fakes, sugar-ssh-server's transport
     * fakes, candy-code's PtyBackend test double). Widening the contract is
     * a breaking change for its implementers, not an additive one — pin
     * `Capability::ask()` as the contract-typed route until a lane takes the
     * break deliberately.
     *
     * @return array<string, bool>
     */
    public function capabilities(): array;
}

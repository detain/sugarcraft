<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Contract;

/**
 * The master end of a PTY pair — used by the host to read output from
 * and send input to the child process connected to the slave end.
 *
 * @see creack/pty.Pty
 * @see portable-pty.MasterPty
 */
interface MasterPty
{
    /**
     * Read up to $len bytes from the master.
     *
     * Returns null on timeout, empty string on EOF, bytes otherwise.
     *
     * Timeout contract: the default is a FINITE 0.05s bound so the bare
     * one-argument shape can never hang a caller. With a finite $timeout the
     * wait is bounded by an internal select. With $timeout = null NO mode
     * control happens — the read inherits the stream's current blocking mode,
     * which only stream_set_blocking on {@see stream()} (or
     * {@see setBlocking()}) changes and which a freshly opened master defaults to
     * BLOCKING. Passing null therefore requires the caller to have armed
     * non-blocking mode itself, or to accept an unbounded wait.
     *
     * Return taxonomy: non-empty string = data; '' = confirmed EOF (every
     * slave closed); null = nothing this instant (timeout elapsed or
     * would-block). Quiet and gone are never conflated.
     *
     * Reading the master is an `*os.File` read on the Go side — creack/pty
     * exports no package-level read function — and portable-pty hands the
     * reader out instead of exposing a read method.
     *
     * @see creack/pty.Open()
     * @see portable-pty.MasterPty.try_clone_reader()
     */
    public function read(int $len = 8192, ?float $timeout = 0.05): ?string;

    /**
     * Write bytes to the master.
     *
     * Returns the number of bytes written (may be less than strlen in
     * non-blocking mode under back-pressure).
     *
     * Writing the master is an `*os.File` write on the Go side — creack/pty
     * exports no package-level write function — and portable-pty gives the
     * writer up through `take_writer()`.
     *
     * @see creack/pty.Open()
     * @see portable-pty.MasterPty.take_writer()
     */
    public function write(string $bytes): int;

    /**
     * Request the slave's terminal be resized to $cols x $rows.
     *
     * Backend-neutral on purpose: how the new geometry reaches the
     * terminal is the implementation's business — the POSIX master
     * applies an ioctl on the master fd, the ConPTY master forwards a
     * pseudo-console resize — so callers must not assume either.
     * Per-platform geometry windows differ: ConPTY accepts 1..32767
     * per dimension via
     * {@see \SugarCraft\Pty\Windows\Kernel32ConPty::checkGeometry()},
     * POSIX packs 0..65535 into the unsigned shorts of struct winsize
     * ({@see \SugarCraft\Pty\SizeIoctl::pack()},
     * src/SizeIoctl.php:122-141); both refuse an out-of-window
     * request rather than ship a wrapped value.
     *
     * @see creack/pty.Setsize()
     * @see portable-pty.MasterPty.resize()
     */
    public function resize(int $cols, int $rows): void;

    /**
     * Read the current terminal size as this master understands it.
     *
     * Backend-neutral: the contract promises the geometry, not the
     * mechanism — the POSIX side queries TIOCGWINSZ on the master fd.
     * ConPTY: cache-only, no external-resize re-query — the answer is
     * the geometry seeded at construction and refreshed by
     * {@see resize()}, because GetPseudoConsoleSize is not bound; a
     * resize the console host performed on its own is invisible here,
     * and xpix/ypix are always 0. What a master can report stays
     * inside the same per-platform windows as {@see resize()}: ConPTY
     * 1..32767, POSIX 0..65535 (src/SizeIoctl.php:122-141).
     *
     * @return array{rows: int, cols: int, xpix: int, ypix: int}
     * @see creack/pty.GetsizeFull()
     */
    public function size(): array;

    /**
     * Return a PHP stream resource wrapping the master fd.
     *
     * @return resource
     * @see creack/pty.Open()
     */
    public function stream(): mixed;

    /**
     * Toggle blocking mode on the master without exposing the stream.
     *
     * The lever the since-deleted `Pty` facade carried;
     * it was only ever reachable on the contract through
     * `stream_set_blocking($master->stream(), ...)`, which made the
     * sanctioned path bypass the type. POSIX arms flip the fd; ConPTY
     * has no blocking mode at all, so its arm throws with the same
     * posture as {@see stream()} and {@see fd()} — poll
     * `read($len, $timeout)` there.
     *
     * @throws PtyException when the flip cannot be applied (POSIX) or the
     *         backend has no such mode (ConPTY)
     */
    public function setBlocking(bool $blocking): void;

    /**
     * Close the master fd. Idempotent. Closing is the `*os.File` leg of
     * the handle creack/pty hands back; the package exports no close
     * function.
     *
     * @see creack/pty.Open()
     */
    public function close(): void;

    /**
     * True if {@see close()} has already run on this master.
     *
     * Surfaced on the contract (not just implementations) so signal
     * handlers and supervisors can guard `resize()` / `write()` calls
     * against a torn-down session without forcing a concrete-class
     * dependency.
     */
    public function isClosed(): bool;

    /**
     * Return the raw POSIX file descriptor number.
     *
     * This is exposed on the contract so callers do not need to cast
     * to {@see PosixMasterPty} to access the underlying fd — a common
     * need when wiring FFI-level integrations.
     *
     * ConPtyMasterPty throws: Win32 pipe handles are not file
     * descriptors, and it has thrown since the backend shipped — the
     * throw is the contract's answer for that backend, not a gap.
     */
    public function fd(): int;
}

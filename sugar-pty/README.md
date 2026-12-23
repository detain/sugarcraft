# sugar-pty

[![Tests](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![Coverage](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-pty)](https://codecov.io/gh/detain/sugarcraft)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

sugar-pty — pseudo-terminal primitives for PHP 8.3+, the building blocks for
driving child processes inside terminal UIs. It opens a master/slave PTY pair
and spawns a child with its stdio wired to the slave. Bytes are pumped between
the host and the child in both directions. Host resizes are forwarded into the
child via `TIOCSWINSZ`. At the pump layer the bytes are opaque — interpreting
them is always opt-in: `Expect` matches needles, `PtyInputDecoder` decodes
key/mouse events off the master. SGR-state inspection retired to the fleet
canonical: sugar-vterm's `Sgr::applyParams`.

**Status**: Linux + macOS + FreeBSD (the BSD leg is header-transcribed and
never exercised by CI — see below) + Windows ConPTY through
`Windows\ConPtySystem` (FFI — Windows 10 1809 or newer, PHP 8.4 or newer;
see Backend selection).
BSD is accepted by `PtySystemFactory::forPlatform()` and routes to the same
`PosixPtySystem` path; Solaris is refused there by name (sugar-pty-006) — the
per-family maps carry no Solaris bindings, so construction says so instead of
leaving the first libc use to find out. As of PTY-27 the FFI primitives carry
per-family maps — Linux measured by the full CI suite, macOS measured on
runners at the integration tier only: `pty-matrix.yml`'s macos-15 cell drives
real openpty + spawn + controlling-terminal legs there, while its shell legs
(including the one resize leg) skip on the `/usr/bin/*` paths the suite
hardcodes, so the Darwin `stty` size fallback is measured off-CI and
sugar-pty's own full-suite macOS seat is pending a dated re-admission (see the
rationale beside `MACOS_LIBS` in `scripts/affected-libs.php`). FreeBSD is
value-correct from its public headers (`sys/sys/ttycom.h` for the winsize
pair, which is Darwin's, and `fcntl.h` for `O_NOCTTY`) but never
exercised by CI — and every unmapped family (Solaris included) throws
at the constant, soname, or flag lookup rather than issuing Linux
numbers on alien kernels. Within the BSD family the libc soname seam
branches per `PHP_OS` (sugar-pty-007): FreeBSD gets the soname
candidates, while OpenBSD, NetBSD and DragonFly are refused by name —
their base libc is named per release, so a candidate set would be a
guess — and `SUGARCRAFT_LIBC` is the supported path there. Treat the
FreeBSD leg as field-test-only until a BSD CI seat exists.

## Install

```sh
composer require sugarcraft/sugar-pty
```

Requires PHP 8.3+ with `ext-ffi`. `ext-pcntl` is optional — the lib
polls `waitpid()` when pcntl is absent and `SignalForwarder` degrades
to a no-op. `ext-posix` is optional too — `Child::kill()` signals
through `Libc::kill()`, which uses `posix_kill()` when it is loaded and
libc `kill(2)` over FFI otherwise.

Heads-up for the first run: distro-packaged PHP often ships
`ffi.enable=0` in `php.ini`, and sugar-pty then throws `PtyException:
Failed to load libc` the moment it binds — the
[ext-ffi section under Known limitations](#ext-ffi-is-required--and-distro-php-often-ships-it-switched-off)
carries the fix and a one-line check for what your PHP actually answered.

From a clone of the monorepo instead of a composer require:
`cd sugar-pty && composer install && vendor/bin/phpunit`. Vendor-mode
heads-up (the root AGENTS.md gotcha): a bare install resolves sibling
`sugarcraft/*` packages from Packagist copies, and a later `composer
update` can swap in-tree symlinks for those copies — restore the linked
development wiring with `php ../scripts/refresh-deps.php --mode=linked`
(`--status` reports which mode each lib is in).

### Runtime requirements

Beyond the install above, three runtime facts are not carried by
`composer require` and cannot be probed from `composer.json`:

- **PHP 8.3+ with `ext-ffi`** is the floor; `ext-pcntl` and `ext-posix`
  are optional (see above).
- **Windows ConPTY needs PHP 8.4 or newer.** The kernel32 FFI binding is
  gated on `ConPtyApi::MIN_PHP_VERSION_ID = 80400`:
  `Kernel32ConPty::supported()` reports the refusal on an older PHP
  instead of letting the first binding attempt fail. The same probe
  requires `kernel32.dll` to export `CreatePseudoConsole` — the Windows
  10 1809 floor.
- **`stty(1)` is an external binary the lib shells out to** on two
  fallback paths. `TermiosFactory::open()` selects `SttyTermios` when
  ext-ffi is unavailable (the target fd is handed to `stty` as the
  child's stdin), and `SizeIoctl` runs `stty -f /dev/fd/<n>` to set or
  read the window size when the Darwin fixed-arg ioctl cdef fails —
  macOS 15 libSystem has no `tcsetwinsize`/`tcgetwinsize` yet, so the
  shell-out is the fix. The primary FFI paths need no external binary;
  only these fallbacks do.

## Quickstart

Contract-first — resolve the backend through the factory so tests can
inject a stub `PtySystem` without touching libc (and so the POSIX and
ConPTY backends swap under one call-site):

```php
use SugarCraft\Pty\PtySystemFactory;

$system = PtySystemFactory::new();       // PosixPtySystem on POSIX, ConPtySystem on Windows (open() refuses below Win10 1809 / PHP 8.4)
$pair   = $system->open(100, 30);        // cols × rows — winsize applied at open
$master = $pair->master();

// Environment warning: a non-null $env REPLACES the entire parent
// environment (proc_open 5th-arg semantics). Passing ['TERM' => …]
// alone leaves the child with no PATH, HOME or LANG. Env::inherited()
// spreads the parent env AND scrubs secret-shaped keys (see Security);
// pass it the overrides you mean to add. (env: null inherits the parent
// env wholesale — including any secrets in it, with no scrub.)
$env   = \SugarCraft\Pty\Env::inherited(['TERM' => 'xterm-256color']);
$child = $pair->slave()->spawn(
    ['/bin/bash', '-c', 'echo $TERM; uname -s; date'],
    $env,
    100, 30,                              // cols × rows
    controllingTerminal: true,            // Ctrl+C / job control for interactive children
);

$out = '';
// Drain until read() returns '' (EOF) — NOT until exited() first flips.
// A child that has just exited can still have bytes sitting in the
// master's kernel buffer; stopping at exited() intermittently truncates
// the tail. EOF arrives when every slave fd has closed and the buffer
// is drained.
while (true) {
    $chunk = $master->read(4096, 0.05);   // 50 ms timeout
    if ($chunk === null) {
        continue;                         // timeout — child may still be producing
    }
    if ($chunk === '') {
        break;                            // EOF
    }
    $out .= $chunk;
}
$exit = $child->wait();
$master->close();

echo $out;
```

That loop is the raw material; `Drain::untilEof()` packages it with an
honest stop reason. A byte cap and a wall-clock budget bound the wait,
and the return names why the drain ended — `Quiet` (confirmed EOF),
`Deadline` (budget lapsed) or `Capped` (ceiling hit) — instead of
leaving every consumer to hand-roll the taxonomy:

```php
use SugarCraft\Pty\Drain;
use SugarCraft\Pty\DrainOutcome;

$out = '';
switch (Drain::untilEof($master, capBytes: 1_000_000, budgetSec: 30.0, bytes: $out)) {
    case DrainOutcome::Quiet:
        break;                              // EOF confirmed — $out holds the whole tail
    case DrainOutcome::Deadline:
    case DrainOutcome::Capped:
        $child->kill(SIGKILL);              // bytes may still be in flight — stop the producer
        break;
}
$exit = $child->wait();
$master->close();
```

A child that never stops writing still needs the reap guard: bound the
drain, then break on `$child->exited()` with one final tail read if you
write the loop yourself — that is the shape
[`examples/spawn-bash.php`](examples/spawn-bash.php) demonstrates.
Production code should wrap the drain and reap in `try/finally` so
`$master->close()` runs even when a throw escapes the loop.

### Legacy facade (removed)

The `SugarCraft\Pty\Pty` facade (`Pty::open()` → `$pty->spawn()`) has
been deleted: it was a pure delegation to `PosixPtySystem`, and its last
in-tree callers were migrated. `Pty::open($cols, $rows)` is
`(new PosixPtySystem())->open($cols, $rows)` (or `PtySystemFactory::new()`
for the host backend), `$pty->spawn(...)` is `$pair->slave()->spawn(...)`,
and the read/write/resize/size/stream/close calls live on
`$pair->master()`. The old `SugarCraft\Pty\Child` base class has been
folded into `Posix\PosixChild`, which a POSIX spawn returns; type against
`Contract\Child`.
(`PtySystemFactory::default()` — the old name of `::new()` — has already
been deleted too: it carried no behaviour of its own and its last live
callers were migrated in-tree, so `::new()` is the single factory entry
point.)

Rename bookkeeping: this package was formerly published as
`sugarcraft/candy-pty` (renamed 2026-10). <!-- @rename-keep -->

## API at a glance

Names below: `$system` is a `Contract\PtySystem` from
`PtySystemFactory::new()`, `$pair` is what `$system->open()` returns,
`$master`/`$child` are its `master()`/spawn results.

Names below are relative to `SugarCraft\Pty`: contracts in `SugarCraft\Pty\Contract`,
POSIX machinery in `SugarCraft\Pty\Posix`, the Windows backend in
`SugarCraft\Pty\Windows`, input codecs in `SugarCraft\Pty\Input` (the former `SugarCraft\Pty\Output` SGR codecs were retired onto sugar-vterm's canonical `Sgr::applyParams` — see the `AnsiOutputParser` + `SgrHandler` section below) *(dated 2026-12-11 DOCS-1: dead-namespace cure — src/Output no longer exists; the canonical walk lives at sugar-vterm/src/Sgr/Sgr.php `applyParams`)*,
exceptions at the package root.

| Call | What it does |
|---|---|
| `$system->open(int $cols=80, int $rows=24): PtyPair` (`PtySystemFactory::new()`) | The canonical path: on Darwin `openpty()` first (single call), falling back to the quartet — `posix_openpt + grantpt + unlockpt + ptsname_r` — on -1; on Linux the same quartet is used directly. The master fd is `FD_CLOEXEC` (children never inherit it, so closing it delivers the hangup) and the requested winsize is applied at open best-effort — a refused ioctl surfaces as 0×0 until the next resize rather than failing the open. Returns a `PtyPair` exposing `master()` and `slave()`: on the contract path `master()` is a `PosixMasterPty` (`fd()` / `isClosed()`; the portable slave path is `$pair->slave()->path()` — `Contract\SlavePty::path()`, which ConPTY answers with a `conpty:` URI — the master object carries none, and `slavePath()` exists only on the concrete `PosixPtyPair`, so contract-first code must not call it), while the low-level `Master` value object (readonly fd + slavePath) is what `PosixSlavePty::spawn()` hands the low-level `Spawn::proc()` helper. A `0 x 0` request is kernel-legal and yields an actual 0x0 geometry until something resizes it — children that query the size then see zeros, so pass real dimensions (or `resize()` once known). |
| `$pair->slave()->spawn(array $cmd, ?array $env, ?int $cols=null, ?int $rows=null, bool $controllingTerminal=false, ?string $cwd=null): Child` | Same `$env` replace-vs-null semantics. Window size is a property of the pty, not of the controlling-terminal relationship, so an explicit `$cols`/`$rows` is applied on every spawn (before it, throwing with no child on failure, then re-asserted best-effort after it for macOS) — like `creack/pty.StartWithSize()`. Omit both to keep the size the pair was opened or last resized with (`creack/pty.Start()`, portable-pty `spawn_command()`); pass one to keep the other half. `$cwd` is the child's working directory: null inherits the parent's (the historical hard-null `proc_open` slot; `CreateProcessW` lpCurrentDirectory on ConPTY), and a path that is not an existing directory refuses with a `PtyException` before any side effect — no geometry write, no job, no child. The child never holds the slave beyond fds 0–2, per platform: on Linux the parent holds **no** slave handle at all (the pair carries the path; each `spawn()` opens the slave `O_CLOEXEC` itself and dup2s it into the stdio slots), on Darwin the parent additionally holds a winsize-anchor slave fd marked `FD_CLOEXEC` (best-effort — an anchor it cannot mark is dropped rather than leaked into children). |
| `$master->read(int $len=8192, ?float $timeout=0.05): ?string` | `null` on timeout (idle), `''` on confirmed EOF, bytes otherwise. EINTR-safe. The default is finite on purpose — pass `null` explicitly for a mode-governed blocking read that parks until data or EOF arrives. |
| `$master->write(string $bytes): int` | Returns bytes written. |
| `$master->setBlocking(bool $blocking): void` | Toggles non-blocking mode on the master — a contract member since PTY-13, so the lever no longer requires reaching through `stream()`; `PosixMasterPty` flips the `php://fd/` resource and `ConPtyMasterPty` throws (no POSIX blocking mode exists there — poll `read($len, $timeout)`). The pumps save and restore this mode around their own temporary flips, so your setting stands outside a `PosixPump`/`ReactPump` run. |
| `$master->resize(int $cols, int $rows): void` | TIOCSWINSZ on the master fd. |
| `$master->size(): array{rows,cols,xpix,ypix}` | TIOCGWINSZ readback. |
| `$master->fd(): int` | The raw OS descriptor, for direct `ioctl`/FFI use. Throws `PtyException` once the master is closed — probe with `isClosed()` first when a soft answer beats an exception. |
| `$master->isClosed(): bool` | Soft close state; never throws. |
| `Drain::untilEof(MasterPty $master, int $capBytes, float $budgetSec, string &$bytes): DrainOutcome` | The packaged drain-to-EOF loop: read until `''` (confirmed EOF), bounded by a byte cap and a wall-clock budget, returning the honest stop reason (`Quiet` / `Deadline` / `Capped`) instead of throwing on a merely slow child — `Expect::expectEof()` stays the test-oriented throwing shape. Collected bytes land in `$bytes`, which the call resets first. |
| `$system->capabilities(): array` | The RAW per-backend view, unchanged for BC: POSIX answers `pty` / `termios` / `signal`; ConPTY answers `conpty` / `controllingTerminal` / `signals` / `fd`. The maps stay disjoint, but they are no longer alphabet-free — every key either map emits is a case of `Capability`, so read this map through `Capability::ask()`, never with a guessed `?? true` / `?? false`. |
| `Capability::ask($system): bool` / `$system->supports(Capability): bool` | The capability question, answered once in the library: the backend's own map wins (a `false` there IS an answer), and a key it omits falls back to `Capability::fallback()` — so `controllingTerminal` is **true for POSIX** (its map never names the key; absence means the historical true) and **false for ConPTY** (which states it). That default used to be each caller's guess, and the two guesses the fleet carried disagreed: openers that hard-wired `true` refused every pty-backed run on Windows. `supports()` lives on the two shipped backends, not on the `PtySystem` contract — a required interface method would fatal every stub that implements it — so a contract-typed caller uses `Capability::ask($system)`. |
| `SignalForwarder::pcntlReady(): bool` | False without ext-pcntl; `attachSigwinch()` / `attachSigwinchToFd()` / `attachSigchld()` / `forwardSignalsTo()` then decline (return false) instead of failing, so check this before wiring signals. |
| `SignalForwarder::forwardableSignals(): array` | The terminal roster INT / TERM / HUP / TSTP / QUIT as signo ints, computed from `defined()` — Windows PHP lacks several of them and the list simply comes back shorter (or empty). |
| `SignalForwarder::forwardSignalsTo(callable $deliver, ?array $signals = null, bool $async = true): bool` | Arms the roster (or a roster subset) so the host's terminal signals reach a `$deliver($signo)` callback — the `signal.Notify` fan-in a Go host writes around its child, generalized here to the terminal roster. Out-of-roster signs refuse the whole call with zero installs; a refused install rolls back what this call armed. |
| `SignalForwarder::drainResizes(): int` | Runs the resize work the `SIGWINCH` handler queued — at most ONE work unit per call, so a storm coalesces instead of spawning. Returns `0` or `1`. `dispatch()` and every pump tick call this for you (sugar-pty-009). |
| `SignalForwarder::resizePending(): bool` | A `SIGWINCH` arrived and its resize work has not run yet. |
| `SignalForwarder::resizeWorkUnits(): int` | Cumulative work units run since the last full `reset()`. The handler never moves it — the counted seam a storm pin reads. |
| `SignalForwarder::resizeFailures(): array` | Named resize failures keyed by leg (`sizeProvider` / `apply` / `onResize` / `drain`), each with its first message and how often it failed. This is what the old silent `catch (\Throwable)` in the resize handler owed. |
| `$master->stream(): resource` | Cached `php://fd/` wrapper around the master fd for direct PHP-stream use. |
| `$master->close(): void` | Idempotent. `fclose`s the `stream()` wrapper if one was materialised, then always `close(2)`s the original master fd via FFI. Throws `PtyException` if that `close(2)` fails (on either path) or if the `fclose` failed — in the latter case only after the master fd itself was released. |
| `$child->pid(): int` | OS process id. Contract-typed children (`Contract\Child`) declare the *method* only. The `public readonly int $pid` *property* exists on the concrete `PosixChild`/`PosixProcess` classes, but do not rely on it behind a contract type — calling `$child->pid` on a `Contract\Child` fatals. `ConPtyChild` keeps its pid private and answers `->pid` through a `__get` bridge, so accessor and property spelling agree on every concretive. |
| `$child->wait(): int` | Waits via `waitpid` FFI (sub-ms) first, falls back to 10ms `proc_get_status` poll. Returns exit code (signal death = 128+signal). Idempotent. |
| `$child->exited(): bool` | Non-blocking probe. |
| `$child->kill(int $signal): void` | `Libc::kill()` (posix_kill when ext-posix is loaded, FFI `kill(2)` otherwise). A no-op once the child is reaped; throws `PtyException` when signalling a live child fails. |
| `ControllingTerminal::claim(int $fd): void` | Calls `setsid()` + `ioctl(TIOCSCTTY)` to claim `$fd` as the session's controlling terminal. Used internally by the `controllingTerminal: true` shim path; callable directly from FFI-heavy contexts that want the same effect without the PHP shim. Throws `PtyException` on failure. |

> The winsize and cloexec cells above are deliberate mini-essays —
> design rationale for each lives in [`docs/CONCEPTS.md`](docs/CONCEPTS.md).

## Non-PTY processes

For child processes that don't need a PTY (e.g. a sub-step in a
spinner overlay), `PosixProcess` shares the same lifecycle
(`pid/exited/wait/exitCode/kill`) but binds stdin to `/dev/null`
and lets you capture stdout/stderr into in-memory buffers:

```php
use SugarCraft\Pty\Posix\PosixProcess;

$proc = PosixProcess::spawn(
    ['/bin/sh', '-c', 'echo out; echo err >&2'],
    env: null,
    captureStdout: true,
    captureStderr: true,
);
$exit = $proc->wait();
echo $proc->stdoutBytes();   // "out\n"
echo $proc->stderrBytes();   // "err\n"
```

When a capture flag is `false`, the corresponding stream is
inherited from the parent's `STDOUT` / `STDERR` and the
matching `*Bytes()` accessor returns `''`.

## Resize forwarding

```php
use SugarCraft\Pty\SignalForwarder;
use SugarCraft\Core\Util\Tty;

$hostTty = new Tty(STDIN);                // instance — size() is NOT static
SignalForwarder::attachSigwinch(
    $master,                              // the Contract\MasterPty from your open
    fn () => $hostTty->size(),            // returns ['cols' => N, 'rows' => N]
);
// Every host SIGWINCH now flags a resize, and the next drain applies
// $master->resize($cols, $rows) — see "Where the resize runs" below.
```

For callers that hold a raw `/dev/tty` fd (no `MasterPty` object),
`attachSigwinchToFd()` calls `TIOCSWINSZ` directly on the fd:

```php
use SugarCraft\Pty\SignalForwarder;
use SugarCraft\Pty\Libc;
use SugarCraft\Pty\Support\OpenFlags;
use SugarCraft\Core\Util\Tty;

$ttyFd    = Libc::lib()->open('/dev/tty', OpenFlags::O_RDWR);
$hostTty  = new Tty(\fopen('/dev/tty', 'r+'));     // Tty takes a stream resource, not the int fd
SignalForwarder::attachSigwinchToFd(
    $ttyFd,
    fn () => $hostTty->size(),
    fn (int $cols, int $rows) => null,     // optional post-resize callback
);
```

Both methods default to `pcntl_async_signals(true)` so handlers
fire between PHP opcodes; pass `async: false` if your event loop
polls signals itself — then call `SignalForwarder::dispatch()` on
a tick, which runs `pcntl_signal_dispatch()` and the resize drain.
Dispatching `pcntl_signal_dispatch()` alone only raises the flag;
`SignalForwarder::drainResizes()` is what applies the work.

### Where the resize runs (sugar-pty-009)

The handler never resizes. It raises one dirty flag and returns, and
`SignalForwarder::drainResizes()` performs the work — reading the size,
writing `TIOCSWINSZ`, calling your `$onResize` — at most **one resize
work unit per call**, however many signals arrived since the last one.
`SignalForwarder::dispatch()` is `pcntl_signal_dispatch()` followed by
that drain, and every pump-family loop (`PosixPump`, `ReactPump`,
`MultiPump`, `StreamPump`) drains at the head of its tick, so a host
driving a pump needs no extra wiring.

That indirection is the storm defence: on arm64 Darwin the fixed-arg
`ioctl` cdef always fails and falls through to a `stty(1)` `proc_open`,
so an inline handler turned a window drag — dozens of `SIGWINCH`es per
second — into a process-spawn storm on the signal-delivery stack. With
the work deferred, a 60-signal drag is one flag and one apply, and the
size is read after the terminal settled instead of racing it.

Nothing about a failed resize disappears either. Each leg is recorded
under its own name and count in `SignalForwarder::resizeFailures()`
(`sizeProvider`, `apply`, `onResize`, `drain`) and warned about **once**
per leg;
`$onResize` is skipped when the apply itself failed, and
`SignalForwarder::resizePending()` says whether a queued resize is still
waiting for its drain.

Caveats for the raw-fd form: the snippet above's `open(2)` fd is **not**
`O_CLOEXEC`, so it leaks into any child the process later spawns
(including the `stty` helpers the Darwin resize fallback runs) and
nothing in the lib ever closes it — `Libc::lib()->close($ttyFd)`
yourself when you detach. Signal handlers are process-global: a
second `attachSigwinchToFd()`/`attachSigwinch()` silently replaces
the first, so attach once per process.

## Wire rules (child output is not what the child wrote)

The master stream you read is the **cooked slave line discipline's
output**, not the child's raw `write(2)` bytes. Five rules fall out of
that, and each one has cost someone an afternoon:

- **Echo comes back.** In cooked mode the slave echoes every keystroke
  you write into the master — so a `write("ls\n")` shows up in the
  read stream as `ls` again before the command output. Anything that
  diffs or counts master reads must expect the echo.
- **ONLCR maps `\n` to `\r\n` on output.** Cooked mode translates
  every newline the child emits. Match `\r` (or prompt text) in
  expect needles — a needle containing a bare `\n` never matches
  child output on a cooked slave. `cfmakeraw()` clears `OPOST`, and
  then bare `\n` flows through verbatim: switching to raw mode
  changes the wire format.
- **Enter is `\r`.** Terminals send `\r` for Enter and cooked mode
  may translate it on input (ICRNL); send `\r` to mean Enter.
- **Line buffering.** Cooked output is flushed per line (or when the
  child flushes); a child printing without a trailing newline can
  hold those bytes in its stdio buffer indefinitely.
- **Geometry is delivered, not polled.** The child learns the window size
  from the winsize struct plus the SIGWINCH the kernel fires when a
  `TIOCSWINSZ` lands on its controlling terminal; a caching TUI that
  never re-reads its size will drift. The host's own SIGWINCH is not
  relayed to the child — a pump never receives signals (PTY-17/18 law),
  so you install the handler yourself: `SignalForwarder::attachSigwinch($master, ...)`
  reads the host size and applies it to the master, which is what fires
  the child's SIGWINCH (see the resize recipe), and the child must
  handle SIGWINCH (and the apply lands on the pump tick that drains it).

Accessibility note: assistive tooling consuming PTY output sees this
cooked stream — echo on, CRLFs present. Decide and document which
side performs the raw-mode switch; there is no single right answer.

## Session automation and pools

### `Expect` — scripted automation over a master

Immutable expect-style helper wrapping a `MasterPty`. `Expect::on($master, $readChunk = 4096, ?Recorder $recorder = null, ?LoopInterface $loop = null)`
binds an instance (the loop is needed only by `expectAsync()`); `send()` / `sendLine($line, $eol = "\n")` write to
the master immediately (side effect — the returned instance carries no
extra state). The matchers block (default timeout 5 s) until the byte
stream yields them, returning a new instance that exposes the matched
`$lastMatch` and the `$before` text:

| Call | Waits for |
|---|---|
| `expect(string $needle, float $timeoutSec = 5.0)` | literal substring |
| `expectAny(array $needles, float $timeoutSec = 5.0)` | first of the needles |
| `expectPattern(string $regex, float $timeoutSec = 5.0)` | PCRE match |
| `expectEof(float $timeoutSec = 5.0)` | master EOF |

Timeouts raise `ExpectTimeoutException`; EOF before a content match
raises `ExpectEofException`. Fresh instances retain at most the last
1 MiB of input (`DEFAULT_MAX_BUFFER`) — a chatty child cannot grow the
buffer without limit; pass `maxBuffer: null` to opt out into unbounded
capture. `withMaxBuffer(?int)` /
`withSearchWindow(?int)` bound retained input on chatty long-running
sessions (buffer growth and needle window respectively). A send whose
bytes the master refuses to accept for the whole `SEND_STALL_BUDGET_SEC`
(0.1 s no-progress window — every accepted byte restarts it) raises
`RuntimeException` instead of spinning.

`expectAsync(string|array $needle, float $timeoutSec = 5.0, bool $isPattern = false, ?ExitWatchable $child = null)`
is the non-blocking form. Bind a loop with `Expect::on($master, loop: $loop)`
and it returns a `React\Promise\PromiseInterface` that resolves with the
matched text (the needle, or the substring a pattern matched). It rejects with
`ExpectTimeoutException` on timeout, and with `ExpectEofException` on master
EOF or when `$child` exits without a match (after a 0.1 s drain of its last
output). Bytes arrive through `$loop->addReadStream()` on the master's
stream, the timeout is a one-shot timer, and the exit comes from the child's
`onExit()`, which rides the loop's SIGCHLD. No periodic timer is armed on any
loop: where SIGCHLD cannot be delivered (no ext-pcntl, or a loop that refuses
signals) the child's exit is not watched, and the wait ends on the master's
EOF (a PTY master reads EOF once the child's side closes) or the timeout. An Expect without a loop throws
`InvalidArgumentException`, and a master with no stream (ConPTY) throws
`RuntimeException`, both synchronously.

```php
Expect::on($master, loop: $loop)
    ->expectAsync('login: ', 5.0, child: $child)
    ->then(fn (string $prompt) => $master->write("alice\n"));
```

`Expect::session(int $maxBytes = Expect::DEFAULT_MAX_BUFFER, ?float $deadline = null, ?Child $child = null, ?Closure $heartbeat = null, ?Closure $onChunk = null)`
returns an `ExpectSession`, which is the leg a scripted dialog runs on. It holds
the read cursor, the session-wide byte totals, the wall deadline, the child and
the two callbacks, and `window()` takes none of them back: `$session->window()`
with no arguments at all is a complete step, and
`$session->window(2.0, '/# $/')` is the same step with a length and a match.
Each call advances the cursor the session itself holds, so no step of a script
can replay bytes an earlier step reported or spend the cap twice — the carry is
the session's, not the caller's.

```php
$session = Expect::on($master)
    ->session(maxBytes: 64_000, deadline: $wall, child: $child);

$login = $session->window(2.0, '/login: /');
$master->write("alice\n");
$prompt = $session->window(2.0, '/# $/');

echo $session->retained(), ' bytes kept, ', $session->dropped(), ' refused';
```

`$session->cursor()` is the `Expect` the next window runs on, for a leg that
takes an `Expect` rather than a session; `$session->retained()` and
`->dropped()` are the totals as they stand after every window run so far.

`collectWindow(float $windowSeconds, float $deadline, int $maxBytes, int $retained = 0, int $dropped = 0, ?string $regex = null, ?Child $child = null, ?Closure $heartbeat = null, ?Closure $onChunk = null)`
is the low-level leg under it, and the non-throwing alternative for scripted
steps that must always yield a result row. It returns an `ExpectWindow`
(`output`, `matched`, `childExited`, `wallHit`, `next`, and the session
`retained`/`dropped` totals). `Expect` is readonly, so this leg cannot advance
itself: `$w->next` is the same master with the consumed buffer cleared, and
reusing the instance that made the window reports those bytes a second time.
That is the carry an `ExpectSession` keeps for you; run this leg directly only
when you are keeping your own cursor and your own totals across the windows.
It ends on the first of a regex match, a child exit, the window length, or the
absolute wall `$deadline` (each read is clamped to it). The one read past the
deadline is the short drain after a child exit, which runs to the later of the
deadline and 0.1 s past the exit, so a last frame painted as the deadline passes is
still read and matched. A window the deadline closes on a live child waits up to
0.1 s more for an exit and, if one comes, runs that same drain. Master EOF (`eof` is set)
stops the reads; it ends the window only when no `$child` is passed, and with a
child the window keeps waiting for that child's exit or a match, up to the window
length and the deadline. An invalid regex throws `\InvalidArgumentException`. The
window transcript is a byte prefix of the child's stream: bytes are kept as the child
wrote them, up to `$maxBytes`, and bytes past the cap are counted as dropped. A
codepoint that fits whole within the cap is kept whole. A codepoint torn at the cap
edge is cut back to its first byte, so the transcript stays a prefix, and after that
cut every later byte is refused, in that window and in every later window of the
session. The transcript is not validated as UTF-8: a sequence the child tore
itself, or one split by a read that ends exactly on the cap, is kept as written.

### `PtyLimiter` — a concurrency ceiling, not a handle cache

Formerly named `PtyPool`: it was renamed because it pools nothing —
every `acquire()` opens a fresh pair — and only limits how many are open.
The rename shipped with its residue on 2026-12-21: the exhaustion type is now
`LimiterExhaustedException`, and the old `PoolExhaustedException` spelling stays
loadable for one release cycle as a dated deprecated `class_alias` — the very
same class, so an existing `catch (PoolExhaustedException)` still catches what
`acquire()` throws. It goes when that window closes.

`new(?PtySystem = null, int $maxSize = self::DEFAULT_MAX_SIZE)` —
`DEFAULT_MAX_SIZE` is 50 and a `maxSize < 1` throws
`\InvalidArgumentException`. A null `$system` resolves through
`PtySystemFactory::new()`, so `SUGARCRAFT_PTY_BACKEND` and the platform
default (ConPTY on Windows) are honoured; an explicit `$system` always
wins and never consults the factory. `acquire($cols = 80, $rows = 24): PtyPair`
opens a *fresh* pair (PTY pairs are 1:1 with their slave path and
cannot be reused once a child has been spawned against the slave —
and `open()` costs tens of microseconds anyway once the FFI bindings
are warm in the process — a cold factory build is costlier), throwing
`LimiterExhaustedException` past the cap
(the old `PoolExhaustedException` name resolves to this same class until the
alias window closes); `release(PtyPair)` closes the
master and frees the slot; `inFlight()` / `available()` /
`totalAcquired()` report; `drain()` closes every outstanding pair.
In-flight slots are weak references, so a pair abandoned *without*
`release()` stops occupying a slot once collected (dead slots are swept
at the head of every bookkeeping call, and the pool sweeps again on
destruct). Since PTY-38 the sweep also closes the master fd of a
pool-created POSIX pair that is *fully* abandoned — both pair and
master unreachable — guarded by a readlink so a recycled descriptor
number is never reaped. Ownership law: a caller who still holds the
master holds the close obligation; for non-POSIX backends the
`release()` / `drain()` contract is unchanged.

### `PtyInputDecoder` — key/mouse events straight off the master

Feeds master reads through sugar-input's `EscapeDecoder`:
`new(MasterPty $master, EscapeDecoder $decoder = new EscapeDecoder(), int $readChunk = 8192)`
(the decoder parameter is non-nullable with a `new` default — omit it to get a fresh
`EscapeDecoder`; passing `decoder: null` raises a `TypeError`),
`readEvents(float $timeout = 0.05): list<Event>` returns after one
packet or one timeout (partial escape sequences buffer across calls) —
an empty result is **ambiguous**, it means both "nothing yet" and "the
stream ended". `isEof(): bool` is the ONLY end-of-stream signal: it
latches once a read observed master EOF (`''`) and is cleared only by
`reset()`, so a mux loop must poll it to tell wait-more from stop.
`readEventsBlocking(?float $timeout = null)` keeps reading until it
has events — a **null timeout blocks indefinitely**; pass a budget in
request paths. `remainder()` exposes un-decoded trailing bytes,
`reset()` drops the partial-sequence buffer.

### `AnsiOutputParser` + `SgrHandler` — retired (plan P3-1c-pty)

The SGR walk under `src/Output/` (`AnsiOutputParser`, `SgrHandler`,
`SgrState`) was a copy of sugar-vterm's canonical `Sgr::applyParams` and
was removed after folding onto it: a 69-case parity probe showed the
canonical walk agrees on every non-divergence family, and the four
residual families (SGR 21's arm, out-of-range `38;5;n` and `38;2;r;g;b`
clamp-vs-ignore, unknown extended-kind consumption) were pty-local
choices on code with zero production consumers inside or outside the
library. Consumers that need SGR-state inspection use sugar-vterm's
`Sgr::applyParams` (a require-dev sibling of this lib, not a runtime
dependency); `PtyInputDecoder::isEof()` remains the latched end-of-stream
pattern for input decoding.

### `SignalForwarder::attachSigchld` — push-style reaping (opt-in)

`attachSigchld(callable $reaper, bool $async = true): bool` routes
`SIGCHLD` to your reaper callback (returns `false` without
`ext-pcntl`; the handler never propagates throws). Note the pumps in
this lib deliberately do **not** use it — they poll `exited()` —
because signal dispositions are process-global and `ext-pcntl` is
optional. Use it when you own the process's signal handling and want
exit notifications without a poll timer.

### `SignalForwarder::forwardSignalsTo` — host-to-child terminal signals (opt-in)

`forwardSignalsTo(callable $deliver, ?array $signals = null, bool $async = true): bool`
arms the terminal roster — `SIGINT`, `SIGTERM`, `SIGHUP`, `SIGTSTP`,
`SIGQUIT`, the set this lib picks as the signals a terminal session
forwards (the recorded upstream `signal.Notify` example arms SIGWINCH
alone) — so each arriving signo reaches your
`$deliver($signo)` callback (returns `false` without `ext-pcntl`; the
handler never propagates throws). The roster is computed by
`SignalForwarder::forwardableSignals()` from `defined()`, because
Windows PHP lacks several of these and the list simply comes back
shorter. `$signals` narrows the arm to a subset; any out-of-roster
signo refuses the **whole** call with zero installs (SIGWINCH and
SIGCHLD belong to `attachSigwinch` / `attachSigchld`, and a
half-forwarded set would lie about the rest), and a refused install
midway rolls back everything this call armed — rollback or none.
The intended `$deliver` body is `$child->kill($signo)`:
`Contract\Child::kill` accepts any signo, and its post-reap guard makes
a late forward a no-op on an already-reaped child. Two honest caveats:
the kernel already sends `SIGHUP` to the child's session when the
master closes, so forwarding the *host's* `SIGHUP` is a caller
judgement, and stopping children with `SIGTSTP` under a running pump is
visible to your consumer — both are why the subset parameter exists.
As with every attach here, re-attaching replaces this class's own
handler and `reset()` restores `SIG_DFL`.

```php
use SugarCraft\Pty\SignalForwarder;

$ok = SignalForwarder::forwardSignalsTo(
    static function (int $signo) use ($child): void {
        $child->kill($signo);  // late forwards are no-ops once reaped
    },
    async: false,
);
```

### `TerminationPolicy` — bounded teardown of a child

An immutable description of how a child is ended: a first signal
(SIGHUP by default, the signal a PTY session gets when its terminal goes
away), a grace period, SIGKILL, a window to confirm it, and whether each
signal reaches the child's whole process group (on by default). `apply()`
blocks for at most the two budgets; `applyAsync()` runs the same ladder on
loop timers and returns a `PromiseInterface<bool>`. Neither reimplements the
ladder: they run sugar-core's `BoundedShutdown::escalate()` and
`escalateAsync()`.

**Reaching the program under the shell takes the master.** Group reach
signals the group the child leads, and for a plain `proc_open()` child or a
shell with job control off, that group is where the work lives. A job-
controlled shell (`bash -i`, `bash -m`) is different: it runs each job in its
OWN process group, so the foreground `npm` or editor is not a member of the
shell's group at all and no rung of the ladder aimed at the shell can reach
it. Pass the session's master and the policy reads the terminal's foreground
group off it with `ioctl(TIOCGPGRP)`, signals that group on every rung, and
refuses to report the child gone while it still holds a live member. The
SIGKILL rung is what makes this worth having: a job can trap SIGHUP, it
cannot trap SIGKILL. When the shell itself does die on the first rung — a
job whose ignore is set inside a `( ... )` subshell leaves the shell its own
default disposition — the kernel clears the terminal's foreground
association with it, and the next read answers zero. That zero releases
nothing: the policy still owes the group it saw, and answers `false` rather
than report a teardown complete over a job running on at init's table.

Without a master the policy cannot see the foreground group, so `true`
answers for the child's own group and nothing more — it is not a claim that
the program under the shell died. The foreground leg carries a validated
request number on Linux only; other families read no foreground group and
keep the child-group semantics.

```php
use SugarCraft\Pty\TerminationPolicy;

$policy = TerminationPolicy::new()
    ->withGraceSeconds(0.5)       // SIGHUP, then 0.5 s before SIGKILL
    ->withKillGraceSeconds(1.0);  // window to confirm the SIGKILL landed

// $master is the session's master: it is what lets the foreground job be seen.
$gone = $policy->apply($child, $master);
$policy->applyAsync($child, $loop, $master)->then(fn (bool $gone) => null);
```

Both apply methods type their child on the `Contract\Child` interface, not
on `PosixChild`, so a Windows ConPTY child can take a teardown policy too
(the ConPTY arm simply has no foreground group to read).

Kill on drop is opt-in. `PosixChild::withKillOnDrop(?TerminationPolicy)`
returns a second handle on the same child that runs the policy (the default
one when none is given) if it is destroyed while the child still runs, then
reaps the child. The receiver keeps the default drop, which reaps an exited
child and leaves a running one alone.

Keep the result: it is the new handle, not a flag set on `$child`. A bare
`$child->withKillOnDrop();` statement drops that handle at once, which
tears the still-running child down while `$child` lives on. A pending
`onExit()` or `waitAsync()` on the handle does not keep it alive, so the
drop still runs and the pending callback then gets the exit status.

```php
$child = $child->withKillOnDrop(TerminationPolicy::new()->withGraceSeconds(0.5));
unset($child);                    // SIGHUP, up to 0.5 s, SIGKILL, reap
```

## Recording sessions (Recorder tap)

`PumpOptions` accepts an optional `SugarCraft\Core\Recorder`.
(`SugarCraft\Vcr\Recorder` itself lives in **sugarcraft/candy-vcr**,
a *dev-only* dependency of this package: apps copying the example
below must `composer require sugarcraft/candy-vcr` first.)
When set, `PosixPump` tees stdin bytes (`recordInputBytes`) as they
are delivered to the master — bytes parked behind a full master are
recorded when they land, not when they were read — and master-read
chunks (`recordOutput`) on the iteration that reads them. Null = zero
overhead.

```php
use SugarCraft\Pty\Posix\PosixPump;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Vcr\Recorder;

$recorder = Recorder::open('/tmp/session.cas');
$opts     = (new PumpOptions())->withRecorder($recorder);
$exit     = (new PosixPump())->run(
    master:       $master,
    stdinStream:  STDIN,
    stdoutStream: STDOUT,
    child:        $child,
    opts:         $opts,
);
$recorder->recordQuit();
$recorder->close();
// /tmp/session.cas can now be walked via SugarCraft\Vcr\Format\JsonlFormat
// or driven through SugarCraft\Vcr\Player::play() against a sugar-core Program.
```

Resize events still need a separate `SignalForwarder` callback that
chains into `$recorder->recordResize($cols, $rows)` — the pump
itself stays clear of SIGWINCH detection so it can be reused for
non-interactive recordings.

### StreamPump — pump plain streams (pipes, FIFOs, sockets)

`SugarCraft\Pty\Posix\StreamPump` is the stream-generic sibling of
`PosixPump`: no `MasterPty` required. It selects over any set of streams with
the same EINTR/deadline discipline (signals are dispatched and the wait resumed
against the original deadline, never mistaken for end-of-output). It never
spawns, kills, or closes anything; a deadline or stop is an exit condition and
the caller owns the child.

```php
use SugarCraft\Pty\Posix\StreamPump;

$reason = StreamPump::new()
    ->withSource($stdout, fn (string $c) => $out .= $c)
    ->withSource($stderr, fn (string $c) => $err .= $c)
    ->withSource($fifo, fn (string $c) => $pty->write($c), endsOnEof: false)
    ->withTimeout(30.0)
    ->withShouldStop(fn () => $child->exited())
    ->run();   // StreamPump::EOF | STOPPED | EXPIRED | SELECT_FAILED

$sent = StreamPump::writeStream($pipe, $bytes, 5.0); // bounded, non-blocking write leg
```

## Multi-pump

`MultiPump` demuxes multiple PTY sessions from a single
`stream_select` loop — a split-pane viewer, parallel test harness,
or tmux-style supervisor use-case:

```php
use SugarCraft\Pty\Env;
use SugarCraft\Pty\PtySystemFactory;
use SugarCraft\Pty\Posix\MultiPump;

$system = PtySystemFactory::new();
$mp     = new MultiPump();

// Register two shells and tee each master to stdout with a prefix.
foreach ([0, 1] as $idx) {
    $pair   = $system->open(80, 24);
    $prefix = "[session-{$idx}] ";
    $sink   = fopen('php://memory', 'w+b');

    $child = $pair->slave()->spawn(
        ['/bin/bash', '-i'],
        Env::inherited(['TERM' => 'xterm-256color']),  // scrub-law inherit
        80, 24,
        controllingTerminal: true,
    );

    $mp->add($pair->master(), $sink, $child);
}

// Drive the multiplexer until every session exits.
while (!$mp->allDone()) {
    $drained = $mp->tick();
    if ($drained > 0) {
        // Drain each per-session sink, tag with prefix, print.
    }
}
```

See [`examples/multi-pump.php`](examples/multi-pump.php) for the full
interactive demo — two shells teed to stdout with per-session prefixes,
quit on Ctrl-C.

**API surface.** `add(MasterPty $master, resource $stdoutSink, ?Child $child = null, ?PumpOptions $opts = null): int` registers a session and returns its id; `tick(): int` pumps one round (bytes drained); `allDone(): bool` reports that every session has exited or EOF'd; `run(?int $pumpDeadlineUs = null, ?float $exitDeadlineSec = null): array` drives everything to completion in one blocking call and returns the session-id → exit-code map (`examples/multi-pump.php` sizes the fleet with `size()` and lets you watch it drain). With neither bound it runs until every session is done, so a live, silent child pins it. `$pumpDeadlineUs` returns the partial map on expiry and a later `run()` resumes; `$exitDeadlineSec` throws `SugarCraft\Pty\Exception\PumpDeadlineExceededException` if a session is still not done when it lapses, leaving every session registered and every child alive for the caller to kill, reap and `remove()`; `size(): int` counts registered sessions; `has(int $id): bool` answers membership; `remove(int $id): bool` unregisters (false for unknown ids). `runAsync()` is the promise form — see [Async](#async-reactphp).

## Async (ReactPHP)

Every blocking primitive has an event-loop counterpart, so a ReactPHP
application can drive PTY sessions without stalling its loop:

- **`ReactPump`** — the async `PosixPump`. Registers the PTY master
  (and optional host stdin) with the loop via `addReadStream()`;
  returns a promise that resolves with the sync pump's exit-code
  contract (exit code / `0` no-child / `-1` still-running-at-teardown).
- **`PosixChild::onExit($loop, $fn)`** — runs `$fn` once with the exit
  status when the child exits, woken by `SIGCHLD` through the loop's own
  `addSignal()`; the child is not polled on a timer. Returns a closure that
  detaches `$fn` if it has not run yet.
- **`PosixChild::waitAsync()`** — promise-returning `wait()`, built on
  `onExit()`; cancelling the promise detaches its listener only.
- **`MultiPump::runAsync()`** — promise-returning `run()`. One
  `ReactPump` per session; resolves with the session-id → exit-code map
  once every child exits / every master EOFs.

```php
use React\EventLoop\Loop;
use SugarCraft\Pty\Env;
use SugarCraft\Pty\Posix\ReactPump;
use SugarCraft\Pty\PtySystemFactory;
use SugarCraft\Pty\PumpOptions;

$pair  = PtySystemFactory::new()->open(80, 24);
$child = $pair->slave()->spawn(['/usr/bin/top'], Env::inherited(['TERM' => 'xterm-256color']), 80, 24);

$pump = new ReactPump();                     // Loop::get() by default; injectable
$pump->start(
    $pair->master(),
    stdinStream:  STDIN,                     // optional — forwarded to the child
    stdoutStream: STDOUT,                    // optional — receives child output
    child: $child,
    opts:  new PumpOptions(),
    onData: fn (string $bytes) => null,      // optional tap on every output chunk
)->then(function (int $exit) use ($pair): void {
    echo "child exited: {$exit}\n";
    $pair->master()->close();
});

// Meanwhile the loop stays free for timers, sockets, other sessions…
$child->waitAsync()->then(fn (int $code) => error_log("reaped: {$code}"));

Loop::run();
```

`ReactPump::stop()` detaches every loop registration (read/write
streams + timers) and resolves the pending promise — nothing leaks
into the loop. All loop-accepting APIs take an optional
`LoopInterface` so tests and multi-loop apps can inject their own.

`onExit()` and `waitAsync()` detect the exit through `SIGCHLD`, registered
with the loop's `addSignal()` so the loop multiplexes it with every other
listener; each wakeup probes only this child (`waitpid(pid, WNOHANG)`).
They fall back to a periodic `exited()` probe (15 ms by default) only where
`SIGCHLD` cannot be delivered: no `ext-pcntl`, a loop without signal
support, a second loop while another loop holds `onExit()` listeners
(`SIGCHLD` has one process-wide handler, so only one loop at a time gets
signal delivery), or a `SIGCHLD` handler the loop does not own (one
installed with `pcntl_signal()` directly, such as
`SignalForwarder::attachSigchld()`, or `SIG_IGN`), which the loop's listener
would otherwise replace. A handler installed after `onExit()` silences the
loop's listener. `SignalForwarder::attachSigchld()`, `SignalForwarder::reset()`
and every later `onExit()` or `waitAsync()` call compare the `SIGCHLD`
disposition with the one each pending listener armed under and switch a
displaced one to the fallback probe at once; a once-a-second re-check of the
disposition (it never
probes the child) catches a bare `pcntl_signal()`, so that exit is still
reported, up to about a second late. The handler is put back when the
listener goes. Install such a handler before calling `onExit()` to avoid the
delay.
`ReactPump` still polls `exited()` at its `selectTimeoutUs` cadence.

The blocking APIs (`PosixPump::run()`, `Child::wait()`,
`MultiPump::run()`) are unchanged — the async layer is purely
additive.

## Pump back-pressure

When the master accepts only part of a stdin chunk (the child is not
reading fast enough), `PosixPump` parks the remainder, stops reading
stdin, and watches the master for writability until the remainder
drains — so input is never reordered, never grows without bound, and
is delivered even after stdin has hit EOF. VEOF is sent only behind
the last data byte. While a remainder is still draining after stdin
EOF, every successful write restarts the `stdinEofGraceSec` window: the
grace is "this long with no progress", not a cut-off mid-delivery.

The output side has a bound too. After the pump loop exits, `PosixPump`
drains the master's tail and delivers any bytes STDOUT still owes within
`flushDeadlineSec`. STDOUT is switched to non-blocking for that drain and
switched back afterwards, so a reader that has stopped reading cannot
hold `run()` past the deadline. Bytes still undelivered at the deadline,
or refused by a write error such as EPIPE, are dropped and counted:
`PosixPump::droppedBytes()` and `ReactPump::droppedBytes()` report the
count for the last run. `MultiPump::readBytes()` and
`MultiPump::droppedBytes()` carry the same accounting over the pump's
lifetime rather than the last run. Every byte read from the master is
either delivered or counted, so with a recorder attached, recorded output
equals delivered plus dropped.

## Draining a live child, and the exit deadline

The stdin-EOF grace measures how long the child has been **silent**, not
how long it has been since the EOF. Every chunk read from the master, and
every chunk a back-pressured STDOUT takes, restarts the window. The pump
never gives up while bytes are waiting in the master, and the grace cannot
lapse while STDOUT still owes bytes: a stalled reader is back-pressure, not
silence. A child that is still writing (`seq 100000` with stdin on
`/dev/null`) is therefore never cut off mid-output and left blocked on a
full PTY with nobody reading it. A silent child (`sleep 5` ignoring VEOF)
still ends the run at the grace with `-1`, so a supervisor can enforce
kill-on-stdin-EOF. `ReactPump` restarts its grace timer the same way.

A child that never stops writing (`yes`) keeps such a run going until it
exits, STDOUT hits EPIPE, or a caller bound fires. A supervisor that must
end the session at the grace however chatty the child is turns the policy
off with `PumpOptions::withOutputRestartsEofGrace(false)`: the grace then
runs from the EOF and only stdin progress restarts it.
`PumpOptions::sshDefault()` does this, so `sugar-ssh-server` keeps its
kill-on-stdin-EOF policy.

A caller that wants the child's whole run (a recorder, a batch job, a
test) passes `PosixPump::run()` an exit deadline in seconds as its sixth
argument (`exitDeadlineSec:`). The stdin-EOF grace then no longer
ends the run while the child is alive: the master is drained until the
child exits. If the child is still alive when the deadline lapses, the produced tail is flushed, the
stream modes are restored, and `run()` throws
`SugarCraft\Pty\Exception\PumpDeadlineExceededException` (deadline,
elapsed seconds, bytes read, whether the child is still running). The pump
never kills the child. The caller kills and reaps it, so a stall fails
with a name instead of hanging:

```php
use SugarCraft\Pty\Exception\PumpDeadlineExceededException;

try {
    $exit = (new PosixPump())->run(
        master: $master,
        stdinStream: $stdin,
        stdoutStream: $stdout,
        child: $child,
        opts: $opts,
        exitDeadlineSec: 30.0,
    );
} catch (PumpDeadlineExceededException $e) {
    $child->kill(SIGKILL);
    $child->wait();
    throw $e;
}
```

## Pump callbacks

`PumpOptions` exposes three optional callbacks covering the pump loop
lifecycle, plus a `sshDefault()` preset for SSH sessions and a `withPumpDeadlineUs(?int)` wall-clock bound — the pump
raises NO blanket I/O timeout; on expiry the run resolves with the
still-running code (`-1` for `ReactPump`/`PosixPump` semantics),
leaving the child and PTY for the caller to reap:

| Callback | Fires when | Use for |
|---|---|---|
| `onIdle` | idle tick — every `stream_select` timeout | Keepalive pings, polling housekeeping, any periodic task |
| `onResize` | the pump *observes* `MasterPty::size()` differing from the last-known size on an idle tick — polled between reads, never signalled | React to a resize the consumer's `SignalForwarder` already applied; the pump itself never writes TIOCSWINSZ |
| `onChildExit` | child process exits | Resource cleanup, notification |

`PumpOptions::sshDefault(): self` — SSH-session preset. The values
(`chunkBytes`, `selectTimeoutUs`, `flushDeadlineSec`, `stdinEofGraceSec`,
`veof`) that `InProcessTransport` previously hardcoded have since become the
class defaults, so every numeric field is the stock default. The one
difference is `outputRestartsEofGrace = false`: the stdin-EOF grace runs from
the EOF, so a child that keeps printing after the client closed its input is
still handed back at the grace for the transport to kill (see "Draining a
live child" above). Use it for call sites that mean "pump an interactive SSH
session", including outside the `sugar-ssh-server` transport layer:

```php
$opts = PumpOptions::sshDefault()->withOnIdle(fn () => error_log('alive'));
```

**`onIdle` vs `onResize`:** These are independent hooks.
`onIdle` fires on *every* idle tick (no I/O ready). `onResize`
fires only when `MasterPty::size()` differs from the last known size —
a **polled size-diff observer**, not a signal hook: the SIGWINCH itself
is consumed by the consumer's own `SignalForwarder` wiring, and the
pump merely notices the resulting size change between reads. Two
consequences: a session that opened at 0×0 (a refused ioctl at open)
never fires it until a real size is established, and `MultiPump`'s sync
`tick()` does not deliver it at all (its idle arm fires `onIdle` like
the other pumps; `runAsync()` per-session ReactPumps
observe size changes and do fire it).
Do not conflate them: if you were passing `onResize(0, 0)` as a fake
idle tick, migrate to `onIdle`.

Naming ledger (PTY-18): this hook was called `onSigwinch` — a name that
promised a signal it never receives (the consumer's `SignalForwarder`
consumes the signal; the pump only observes the result).
The deprecated `withOnSigwinch()` setter and the constructor's
`$onSigwinch` parameter have been removed; use `withOnResize()` /
`onResize:`. The deprecated `keepalive` hook (`withKeepalive()`, the
constructor's `$keepalive` parameter) is gone too: it fired beside
`onIdle` on the same idle ticks, so register the heartbeat with
`withOnIdle()`.

```php
use SugarCraft\Pty\Posix\PosixPump;
use SugarCraft\Pty\PumpOptions;

$opts = (new PumpOptions())
    ->withOnIdle(fn () => error_log('still alive'))        // every ~50 ms
    ->withOnResize(fn (int $cols, int $rows) => null)   // on dimension change
    ->withOnChildExit(fn (int $code) => error_log("exited $code"));

(new PosixPump())->run(
    master: $master,
    stdinStream: STDIN,
    stdoutStream: STDOUT,
    child: $child,
    opts: $opts,
);
```

## Examples

- [`examples/spawn-bash.php`](examples/spawn-bash.php) — The simplest end-to-end slice: `PtySystemFactory::new()->open()` → `$pair->slave()->spawn(['bash', ...])` → drain master → reap. Start here. (Interactive — manual.)
- [`examples/pump-output.php`](examples/pump-output.php) — Long-running counter; demonstrates non-blocking read with timeout, line-by-line pumping. (Executed by CI.)
- [`examples/resize-forwarding.php`](examples/resize-forwarding.php) — Wire `SignalForwarder` to deliver host SIGWINCH into the child PTY's TIOCSWINSZ; observe the child's `tput cols / lines` flip mid-stream. (This is the `attachSigwinch()` object form with a size-provider closure; the raw `open(2)`-fd variant is the snippet above the Caveats paragraph in [Resize forwarding](#resize-forwarding).) (Interactive — manual.)
- [`examples/multi-pump.php`](examples/multi-pump.php) — Multiplex several PTY sessions through one `MultiPump` tick loop with per-session prefixes. (Executed by CI.)
- [`examples/expect-login.php`](examples/expect-login.php) — `Expect` round-trip: send a token through the master, match it inside a bounded timeout, tear the child down with an explicit kill + wait, then close the master. (Executed by CI.)

## Internationalization

User-facing exception strings route through `Lang::t()` (`src/Lang.php`,
catalog `lang/en.php`, NINETEEN key namespaces — `child.*`,
`close.*`, `ctty.*`, `expect.*`, `libc.*`, `master.*`, `multi.*`,
`open.*`, `platform.*`, `process.*`, `pump.*`, `read.*`, `resize.*`, `size.*`,
`spawn.*`, `stream.*`, `termination.*`, `windows.*`, `write.*`,
97 keys total). The catalog is currently
English-only — `lang/` ships `en.php` and nothing else. Lookup is
exact key → base language → `en` → the raw key, so an untranslated
string still renders English rather than throwing. Contributing a
locale means adding `lang/<code>.php` with the same key tree — no code
changes elsewhere. Documented boundary (PTY-25): a throw site gets a key
iff a console operator can ever see it — a runtime failure of the PTY,
libc or session machinery. Pure programmer-misuse guards
(`InvalidArgumentException` from `PumpOptions`/`Expect` constructors,
arity/value validation) stay raw English on purpose: they mark bugs in
calling code, not operator-actionable conditions, and giving them keys
would widen the translation surface for zero user benefit.

## Library lookup

Defaults: `libc.so.6` on Linux, `/usr/lib/libSystem.B.dylib` on macOS,
the first existing soname candidate on FreeBSD. OpenBSD, NetBSD and
DragonFly are refused by name — their base libc is named per release, so
there is no candidate set to try (sugar-pty-007). Override via the
`SUGARCRAFT_LIBC` env var for unusual setups (musl, Alpine, custom
sysroots) and on those three BSDs. The override is gated: it must be an
absolute path whose `realpath()` is a regular file inside a system
library directory (`/lib`, `/usr/lib`, `/usr/local/lib`) — a
`/var/tmp/evil-libc.so`-shaped value throws (sugar-pty-038). The gate is
a footgun guard, not a trust boundary: whoever controls your process env
can reach the loader's own preload path just as easily.

## Environment variables

Every environment variable this package reads, in one place. The table is
CHECKED, not proof-read: `tests/EnvRosterTest.php` token-scans `src/`, `bin/`
and `tests/` and reds in both directions — a variable read with no row here,
and a row here nothing reads.

| Variable | Read by | Effect |
|---|---|---|
| `SUGARCRAFT_LIBC` | `Libc` | Path to the C library to bind FFI against, instead of the per-family default (`libc.so.6` on Linux, `/usr/lib/libSystem.B.dylib` on macOS, first existing soname candidate on FreeBSD; OpenBSD/NetBSD/DragonFly and every other unmapped family throw). The value is gated to an absolute regular file whose `realpath()` sits in `/lib`, `/usr/lib`, or `/usr/local/lib` — a footgun guard, not a trust boundary. Also tried FIRST (dlopen+dlsym-proven to export `openpty`) by the `@internal` `libutil()` test surface, through the same gate, before falling back to `libutil.so.1`. For musl, Alpine and custom sysroots. |
| `SUGARCRAFT_PTY_BACKEND` | `PtySystemFactory::new()` | Which PTY backend to build: unset / `auto`, `posix-ffi`, `conpty`. `conpty` resolves `Windows\ConPtySystem` on Windows and, on any other host, throws `UnsupportedPlatformException` naming the availability probe's reason. `posix-ffi` resolves `PosixPtySystem` on the POSIX families and, on a Windows host, throws symmetrically — both hard pins refuse their contradicting platform; only `auto` forgives. Unrecognised values, including the never-implemented `sidecar` and `pecl` names earlier releases reserved, throw `\InvalidArgumentException`. See [Backend selection](#backend-selection). |
| `SUGARCRAFT_TERMIOS` | `TermiosFactory` | `stty` forces the subprocess termios backend instead of the FFI one. Anything else leaves the platform default in place. |
| `SUGAR_PTY_HANG_BUDGET` | `tests/Support/HangWatchdog` | Seconds a single test may run before the suite's own watchdog turns a wedged test into a named failure plus a forensic bundle. Built-in budget: `DEFAULT_BUDGET_SEC = 90.0` s — set well clear of the slowest legitimate leg (`ControllingTerminalTest::testCtrlCDeliversSigintToControllingChild`, which asserts its own elapsed time under 8.5 s) so a slow CI box widens the margin rather than eating it; it is a HANG detector, not a performance budget. On overrun the watchdog (a separate process, `tests/Support/hang-watchdog.php`) SIGKILLs the runner and dumps forensics. `0` opts the watchdog out entirely; unset uses the built-in budget. **Test suite only** — it configures nothing in `src/`, and it is here because a contributor chasing a hang needs to find it. |
| `SUGAR_PTY_SHIM_AUTOLOAD` | `bin/pty-shim` (written by `Spawn::proc`) | Autoloader hand-off for `controllingTerminal: true` children: the shim `require`s this path before claiming the ctty. **Package-internal, not a user knob** — `Spawn` stages the variable around the child's spawn and scrubs inherited or caller-supplied values in both env modes; the hand-off is deliberately NOT an argv slot, so the token cannot be forged into a command position. |
| `SUGAR_PTY_DEBUG_ARGV` | `Argv` | Opt-in debug rendering of spawn-failure messages: with it set (non-empty, not `0`), exception messages interpolate the FULL command line instead of `"program" (+N args redacted)`. Off by default because argv routinely carries secrets and every throwable logger on earth would copy them. A debugging convenience at the operator's own console — not a user-facing feature, and not safe to set in service environments. |

`SUGARCRAFT_LIBC` and `SUGARCRAFT_TERMIOS` are also read by the test suite,
which sets and restores them around the cases that exercise each branch.

The legacy-compat import of `CANDY_PTY_`-prefixed variables lives in
`tests/bootstrap.php` only, with a deprecation warning, and covers only
the test-only `SUGAR_PTY_HANG_BUDGET`. The three `src/` knobs
(`SUGARCRAFT_LIBC`, `SUGARCRAFT_PTY_BACKEND`, `SUGARCRAFT_TERMIOS`) have
no legacy prefix at all — a stale `CANDY_PTY_LIBC` is inert in <!-- @rename-keep -->
production.

## Compared to node-pty / creack/pty / portable-pty

Cross-ecosystem parity table for the dominant PTY libraries in Go,
Rust, and Node.js. The goal is "as good as `creack/pty` on Linux and
macOS" — not a kitchen-sink reimplementation. This table is deliberately honest
about gaps: foreground-job control and worker-thread
support are flagged as planned-or-missing rather than papered over.

| Feature | sugar-pty | creack/pty (Go) | portable-pty (Rust) | node-pty (Node.js) |
|---|---|---|---|---|
| Open / close PTY pair | ✅ `PtySystemFactory::new()->open()` | ✅ `pty.Open()` | ✅ `native_pty_system().openpty()` | ✅ `pty.spawn()` |
| Master read | ✅ `MasterPty::read($len, $timeout)` | ✅ `Pty.Read([]byte)` | ✅ `MasterPty::try_clone_reader()` | ✅ `pty.onData()` |
| Master write | ✅ `MasterPty::write($bytes)` | ✅ `Pty.Write([]byte)` | ✅ `MasterPty::take_writer()` | ✅ `pty.write()` |
| Resize (TIOCSWINSZ) | ✅ `MasterPty::resize($cols, $rows)` | ✅ `pty.Setsize()` | ✅ `MasterPty::resize()` | ✅ `pty.resize()` |
| Get size (TIOCGWINSZ) | ✅ `MasterPty::size()` | ✅ `pty.GetsizeFull()` | ✅ `MasterPty::get_size()` | ⚠️ via `cols`/`rows` props |
| Slave device path | ✅ `SlavePty::path()` | ✅ `Pty.Name()` | ✅ `SlavePty::as_raw_fd()` | ❌ hidden |
| Child spawn on slave | ✅ `SlavePty::spawn($cmd, $env, ...)` | ✅ `pty.Start(cmd)` | ✅ `SlavePty::spawn_command()` | ✅ `pty.spawn(file, args)` |
| Working directory (cwd) | ✅ `spawn(cwd: …)` → `proc_open` slot / `CreateProcessW` lpCurrentDirectory | ✅ via `exec.Cmd.Dir` | ✅ `CommandBuilder::cwd()` | ✅ `pty.spawn(…, {cwd})` |
| Controlling terminal (TIOCSCTTY) | ✅ opt-in via `controllingTerminal: true` | ✅ implicit in `Start()` | ✅ implicit in `spawn_command()` | ✅ implicit |
| Termios raw mode | ✅ `Termios::makeRaw()` (FFI + stty fallback) | ✅ via `golang.org/x/term` | ✅ `Termios` in `nix` crate | ⚠️ caller's responsibility |
| Termios get / restore | ✅ `Termios::current()` / `restore()` | ✅ `term.MakeRaw()` / `Restore()` | ✅ `Termios::set_termios()` | ❌ caller's responsibility |
| SIGWINCH forwarding | ✅ `SignalForwarder::attachSigwinch()` | ✅ `pty.InheritSize()` | ⚠️ caller wires signal handler | ✅ implicit |
| Exit code retrieval | ✅ `Child::wait()` / `exitCode()` | ✅ `cmd.Wait()` / `ProcessState` | ✅ `Child::wait()` | ✅ `pty.onExit()` |
| Signal injection (SIGINT/TERM/KILL) | ✅ `Child::kill($signal)` | ✅ `cmd.Process.Signal()` | ✅ `Child::kill()` | ✅ `pty.kill(signal)` |
| EOF / VEOF handling | ✅ `PosixPump` writes VEOF on stdin EOF | ⚠️ caller drives termios | ⚠️ caller drives termios | ⚠️ caller writes `\x04` |
| Non-blocking master I/O | ✅ `setBlocking(false)` + `stream_select` | ✅ `os.File` non-blocking | ✅ `set_nonblocking()` | ✅ event-driven |
| Byte pump abstraction | ✅ `PosixPump::run()` w/ EOF grace + `onIdle` hook | ❌ caller copies bytes | ❌ caller copies bytes | ✅ libuv-driven |
| Async / threaded operation | ⚠️ single-loop pump only (ReactPHP-friendly) | ✅ goroutines built-in | ✅ thread / async runtime | ✅ libuv worker thread |
| Windows ConPTY | ✅ `Windows\ConPtySystem` (FFI; Win10 1809+ / PHP 8.4+; no ctty/signals/streams — see Known limitations) | ❌ Linux/macOS only | ✅ `ConPtySystem` | ✅ `winpty` / ConPTY |
| Dependency-free DI seam | ✅ `Contract\PtySystem` interface | ❌ concrete `*Pty` only | ✅ `PtySystem` trait | ❌ concrete bindings |

Legend: ✅ shipping today · ⚠️ partial / opt-in / caller-driven · ❌ not
implemented. Method names cite real PTY primitives — see
`docs/CONCEPTS.md` for the design rationale behind each row.

## Controlling terminal (Ctrl+C, job control)

Pass `controllingTerminal: true` to `spawn()` when you need
`Ctrl+C` typed at the master to deliver `SIGINT` to the child —
required for interactive shells (`bash -i`), editors (`vim`,
`less`), and anything else that uses tty-driven job control.

```php
$system = PtySystemFactory::new();
$pair   = $system->open();
$child  = $pair->slave()->spawn(
    ['/bin/bash', '-i'],
    env: \SugarCraft\Pty\Env::inherited(['TERM' => 'xterm-256color']),  // scrub-law inherit
    controllingTerminal: true,    // claim slave as the child's ctty
);
$pair->master()->write("\x03");  // Ctrl+C → SIGINT to the child
```

Routes the spawn through `bin/pty-shim.php`, which does
`setsid()` + `ioctl(0, TIOCSCTTY, 0)` + `pcntl_exec()` between
`proc_open` and the actual cmd. The `setsid()` + `ioctl(TIOCSCTTY)` logic
is also available directly as `ControllingTerminal::claim(int $fd)` —
usable from FFI-heavy contexts that want the same effect without the
shim overhead. Requires `ext-pcntl`. Costs a fork-exec of the shim per spawn (an
unmeasured single-digit-to-low-double-digit millisecond estimate — not
a benchmarked figure) — opt-in because non-interactive spawns (`echo`,
`tput`, `bash -c '…'`) don't benefit.

## Architecture

### Backend selection

`PtySystemFactory::new()` respects the `SUGARCRAFT_PTY_BACKEND`
environment variable to select which PTY backend to use:

| Value | Behaviour |
|---|---|
| _(unset)_ / `auto` | Platform-appropriate default — `posix-ffi` on the POSIX families, `conpty` on Windows |
| `posix-ffi` | `PosixPtySystem` — FFI into libc `posix_openpt` etc. (Linux / macOS). This is a hard pin: selecting it on a Windows host throws `UnsupportedPlatformException` naming `auto` as the forgiving mode — a POSIX pin is never quietly answered with ConPTY semantics (no `fd()`/`stream()`, `kill(2)` collapse — see [Known limitations](#known-limitations)), mirroring the way `conpty` throws on a POSIX host. FFI-backed: distro PHP with `ffi.enable=0` fails at first bind — see [Install](#install). |
| `conpty` | `Windows\ConPtySystem` — FFI into the kernel32 pseudo-console APIs (Windows 10 1809+ / PHP 8.4+). On a non-Windows host it throws `UnsupportedPlatformException` naming the probe's reason; the FFI load itself is deferred to `open()`. FFI-backed: same `ffi.enable` dependency. |

Unrecognised values throw `\InvalidArgumentException` naming the
valid options. That includes `sidecar` and `pecl`: earlier releases
reserved both names and threw `UnsupportedPlatformException` for them,
but neither backend was ever built and both were removed.

The termios backend follows a similar pattern via `SUGARCRAFT_TERMIOS`
— see [Termios backends](#termios-backends).

### Termios backends

`TermiosFactory` picks between two implementations of the
`Contract\Termios` interface for a given fd:

- **`PosixTermios`** — FFI `tcgetattr`/`tcsetattr`/`cfmakeraw` against
  libc. Full-fidelity attribute snapshots; `makeRaw()` builds from the
  real current attributes (fetching them first if the instance has not
  seen a `current()` yet).
- **`SttyTermios`** — the `stty(1)` shell-out fallback. Mode strings,
  not structs: it reads the current setting string, derives the raw
  string from it, and `restore()` puts the captured string back —
  which is why `restore()` throws when nothing was captured, rather
  than silently doing nothing.

Selection order: `SUGARCRAFT_TERMIOS=stty` forces the subprocess
backend outright (a choice, not a fallback); otherwise `PosixTermios`
is attempted and any `Throwable` is logged with its ordinal and reason
before falling back to `SttyTermios`. `TermiosFactory::fallbackCount()`
reports how many times FFI was refused in the process.

That is the factory's whole job: it chooses a backend for a fd. The
`open(2)` flags the PTY opens pass to libc — `OpenFlags::O_RDWR`, and the
per-family `OpenFlags::oNoCtty()` — live on
[`Support\OpenFlags`](src/Support/OpenFlags.php), not here; the members
of the same names still readable on `TermiosFactory` are deprecated
forwards to that home and are removed after one release (sugar-pty-014).

### Platform behaviour — `openpty` vs quartet

On macOS (Darwin), `PosixPtySystem::openPtyMaster()` attempts `openpty(3)`
first — a single libc call that opens both master and slave and returns
both file descriptors. If it returns -1 (symbol unavailable on a given
Darwin build), the code falls back to the standard POSIX quartet:
`posix_openpt + grantpt + unlockpt + ptsname_r`.

On Linux, the quartet is used directly. The `openpty` symbol on Linux
lives in `libutil.so.1` rather than `libc.so.6` — which is why
`Libc::libutil()` exists — but no production path calls it: the
Darwin-first `openpty()` attempt rides the plain `lib()` cdef and is
exercised on macOS, while Linux opens through the quartet without ever
touching the symbol. `Libc::libutil()` is a test-only helper (its only
callers are in `tests/LibcExtendedTest.php`), so the Darwin-first path
is not normally exercised on Linux.

This behaviour is internal to `PosixPtySystem` and requires no consumer
action — `$system->open()` abstracts it away completely.

### Library layout

The library is organised by family: `src/Contract/` (pure interfaces),
`src/Posix/` (Linux/macOS implementation), `src/Windows/` (ConPTY
implementation), `src/Input/` (`PtyInputDecoder`),
`src/Concerns/` (`LibcAccess`),
`src/Exception/`, plus the top-level factory, pump-options and
support classes. The contract/implementation split is the organising
principle.

### Contract interfaces (`src/Contract/`) — pure signatures, no logic

| Contract | Counterpart primitive | POSIX implementation |
|---|---|---|
| `PtySystem` | `portable-pty.PtySystem` | `PosixPtySystem` |
| `PtyPair` | `portable-pty.PtyPair` | `PosixPtyPair` |
| `MasterPty` | `creack/pty.Pty` / `portable-pty.MasterPty` | `PosixMasterPty` |
| `SlavePty` | `creack/pty.Pty` / `portable-pty.SlavePty` | `PosixSlavePty` |
| `Child` | `portable-pty.Child` (Go: os/exec `*exec.Cmd`) | `PosixChild` |
| `Process` | `portable-pty.Child` (non-PTY spawn; original shape) | `PosixProcess` |
| `Termios` | `portable-pty.Termios` | `PosixTermios` / `SttyTermios` |
| `Pump` | `sugar-ssh-server.InProcessTransport` | `PosixPump` |

### POSIX implementation (`src/Posix/`) — implementation layer

The `Posix*` classes implement the contracts above using Linux/macOS syscalls:
FFI into libc for `posix_openpt/grantpt/unlockpt/ptsname_r`, `proc_open`
for child spawning, `ioctl(TIOCSWINSZ/TIOCGWINSZ)` for resize, and
`FFI::cdef()` tcgetattr/tcsetattr/cfmakeraw for termios. The factory
`TermiosFactory` selects `PosixTermios` (FFI) when `ext-ffi` is available
and falls back to `SttyTermios` (shell-out `stty`) otherwise. Every
fallback is logged via `error_log` with its ordinal and the FFI failure
reason (not just the first one per process), and
`TermiosFactory::fallbackCount()` reports the running total.

## Shared foundations

sugar-pty builds on sugar-core for shared primitives and sugar-input for
input decoding; output escape-sequence inspection is consumer-side, not a
sugar-pty dependency:

- **[sugar-core](https://github.com/detain/sugarcraft/tree/master/sugar-core)** — consumed at three named sites in `src/`. `PumpOptions::withRecorder()` (`src/PumpOptions.php`) types the pump recorder on sugar-core's `SugarCraft\Core\Recorder` interface — the concrete recorder ships with candy-vcr, the interface type ships with sugar-core. `SignalForwarder::attachSigwinch()` documents its `$sizeProvider` as a thin wrapper over sugar-core's `Util\Tty` instance `size()` — `(new Tty(STDIN))->size()`. `TerminationPolicy` (`src/TerminationPolicy.php`) runs sugar-core's `Util\Proc\BoundedShutdown`: `escalate()` / `escalateAsync()` carry the terminate-then-kill ladder, and its grace constants are the policy defaults.
- **[sugar-input](https://github.com/detain/sugarcraft/tree/master/sugar-input)** — `EscapeDecoder` consumes raw bytes from the PTY master and emits keyboard/mouse/osc events. The pty-read loop feeds `MasterPty::read()` chunks through this
lib's `PtyInputDecoder`, which drives `EscapeDecoder`; there is no
private arrow-key or Ctrl-key buffering.
- **[sugar-ansi-parser](https://github.com/detain/sugarcraft/tree/master/sugar-ansi-parser)** — no longer a sugar-pty dependency (2026-12-11: the require was pruned as unreferenced by `src/`). `Parser` remains the canonical ANSI output-inspection layer in the ecosystem; consumers that need cursor-position reports, SGR state, or OSC strings depend on `sugarcraft/sugar-ansi-parser` themselves rather than through this package. PTY output that only needs pass-through to the terminal skips the parser entirely.

## Used by

Twelve sibling packages require this lib (re-derived from the fleet's
composer manifests — the manifests are the oracle, not this list):

- **Runtime requires:** `candy-ansi-inspect`, `candy-code`,
  `candy-scriptui`, `candy-vcr`, `sugar-core`, `sugar-ssh-server`.
- **Dev requires** (test harnesses): `candy-files`, `candy-gifview`,
  `candy-top`, `sugar-animation`, `sugar-dashboard`, `sugar-quickpick`.

## Security and trust boundaries

- **`SUGARCRAFT_LIBC` is a code-execution surface.** Naming the C
  library to bind replaces which machine code your process calls. `Libc`
  refuses anything that is not an absolute path whose `realpath()` is a
  regular file inside a system library directory (`/lib`, `/usr/lib`,
  `/usr/local/lib`) — the earlier basename-substring check passed
  `evil-libc.so`-shaped files from anywhere writable (sugar-pty-038).
  The gate is fail-closed at load (see the SECURITY block in
  `src/Libc.php`), but it is a **footgun guard, not a trust boundary**:
  an attacker who already controls the process env can LD_PRELOAD
  through the loader itself. Treat the variable as operator-only: never
  accept it from untrusted config or child input.
- **Spawns take argv arrays** (proc_open list form) — no shell is
  invoked, so there is no shell-injection surface; the controlling-
  terminal shim `pcntl_exec()`s the argv verbatim.
- **`env: null` hands the child your entire environment** — API keys,
  tokens and paths included. The replace-semantics footgun documented
  in the Quickstart has this mirror image: scrub the parent env before a
  child sees it. `Env::inherited()` spreads the parent environment minus
  every secret-shaped key (its deny default — `PASS`/`SECRET`/`TOKEN`/
  `KEY`/`PASSWORD`/`API`/`CRED`/`AUTH`/`PRIV`, matched anywhere in a name —
  over-strip rather than leak) and merges the overrides you pass; a scrubbed
  key cannot be opted back in through them. `Env::without()` drops named
  variables on top of that scrub. A child that genuinely must receive a
  credential passes `env:` to `spawn()` directly and owns the consequence.
  A Windows allowlist
  snapshotted with `Windows\EnvBlock::fromProcess()` is not the whole
  parent env: the encoder refuses `=` in a variable name, so the snapshot
  drops the per-drive current-directory pseudo-vars Windows carries
  (`=C:` → `C:\Users\…`), and a child spawned under a replace-env block
  built from it loses drive-relative path resolution. Re-add the ones a
  child genuinely needs by hand — they are dropped on purpose, since
  refusing the whole snapshot over one marker would be worse
  (sugar-pty-044).
- **PTY bytes are untrusted input.** Child output can carry escape
  sequences targeting whatever terminal displays it. The lib is a
  pass-through by design and does not sanitize; when output goes
  anywhere besides a terminal you control, inspect SGR state with
  sugar-vterm's `Sgr::applyParams` (inspection without consumption) or
  route through sugar-core's `Sanitize` before rendering.

## Known limitations

### Abandoned masters leak their descriptor (by design)

Neither
`PosixMasterPty` nor `ConPtyMasterPty` carries a destructor: dropping
the last reference without `close()` leaves the fd (or the pseudo-
console handle set) alive until process exit, and no SIGHUP cascade
reaches the child. That is deliberate — consumers legitimately hand
the raw master fd to children (php://fd inheritance, setsid wiring),
so a GC-triggered close would yank a descriptor a live child still
owns: a worse hazard than the leak. The one automatic rescue is pool
ownership (PTY-38): `PtyLimiter` closes POSIX masters that are *fully*
abandoned. Everywhere else, `close()` stays the contract.

### Windows ConPTY caveats

`Windows\ConPtySystem` ships as the Windows
backend (Windows 10 1809+, PHP 8.4+, ext-ffi), but the pseudo console is
not a PTY: `capabilities()` reports `controllingTerminal`, `signals` and
`fd` as false, `Child::kill()` collapses every signal into one
`TerminateJobObject` (exit surfaces as `128 + signal` by convention),
`MasterPty::stream()` and `fd()` throw; and teardown containment is
asymmetric by design — an abandoned ConPTY child is TREE-KILLED at
destructor time (closing the job fires `KILL_ON_JOB_CLOSE`), while an
abandoned POSIX `proc_open` child is ORPHANED (it keeps running).
`$env` now follows the unified law on every backend: `null` inherits
the parent, an EMPTY array is an EMPTY environment — PTY-20 closed the
old empty-array full-parent inversion, so `spawn($cmd, [])` builds a
zero-entry block with `CREATE_UNICODE_ENVIRONMENT` instead of a NULL
`lpEnvironment`.
So `PosixPump`, `ReactPump` and
`MultiPump` stay POSIX-only and ConPTY masters are pumped by polling
`read($len, $timeout)` — and `size()` answers the cached geometry with
`xpix`/`ypix` always 0 (there is no pixel query to bind). The Windows CI
cells therefore run only `tests\Windows\` on every PHP matrix cell — the
rest of the suite is POSIX-pinned (libc FFI, `/dev/ptmx`, signals) and
cannot pass on a Windows cell; `tests\Windows` carries the ConPTY
primitives and adapter arms, and its live legs skip below PHP 8.4.
The live legs (spawn, explicit environment, resize, exit code) were
first measured green on Windows 11 / PHP 8.4.27 on 2026-11-13. Until
then no live spawn had ever worked: the attribute call, the pipe-end
wiring, the creation flags, the std-handle inheritance and the Unicode
environment flag were each wrong (see `CALIBER_LEARNINGS.md`). A
pseudoconsole child is not given `CREATE_NO_WINDOW` (that flag detaches
it from the console), and `ConPtyMasterPty::close()` releases its pipe
ends before `ClosePseudoConsole`, which on hosts before Windows 11 24H2
blocks until the output pipe drains.

### ext-ffi is required — and distro PHP often ships it switched off

Whether `ext-ffi` loads at all is php.ini policy; sugar-pty binds libc
lazily — `Libc::lib()` builds the FFI handle on first use, and
`FFI::cdef()` resolves symbols at that call, not at script startup. The
`ffi.enable` *directive* is what gets in the way, and sugar-pty refuses to
silently degrade: when FFI is unavailable it throws `PtyException: Failed to
load libc` at first bind rather than falling back. Many Linux distributions
ship PHP with `ffi.enable=0` in `php.ini` — a security hardening measure — and
that is what trips the throw. (PHP's compiled-in default is `1`, while the
bundled `php.ini-development`/`php.ini-production` templates set `preload`.)
To fix: set `ffi.enable=1` in `php.ini` and restart the web server or
PHP-FPM pool, or inline at process start: `php -d ffi.enable=1
your-script.php`. `ffi.enable` is `PHP_INI_SYSTEM` — `ini_set()` at runtime
has no effect. Two traps worth naming: PHP 8.3 accepts only `0`, `1` and
`preload` (8.4 adds `lazy`), and an unrecognised string such as `peer`
casts to `0` — silently disabling FFI and reproducing the exact failure
this section fixes. And `preload` is not "a safer `1`": it is designed for
FFI against libraries baked into a custom PHP build via the
`ffi.preload` / `ffi.preload_user` directives, and how it treats a runtime
`dlopen` of an arbitrary path like `libc.so.6` varies with the build (it
happened to be accepted on the distro build this was tested on; that is
incidental, not documented behavior). sugar-pty binds libc with a runtime
`FFI::cdef()`, so its
supported setting is `ffi.enable=1` — not `preload`, whose behavior sugar-pty
does not rely on. Verify what your PHP actually answered:

```sh
php -r 'try { FFI::cdef("int getpid(void);"); echo "FFI cdef OK\n"; }
         catch (Throwable $e) { echo "FFI unavailable: ", $e->getMessage(), "\n"; }'
```

### `/dev/ptmx` access is required

Every `PosixPtySystem::open()` asks the
kernel for a new PTY master via `posix_openpt()`, which needs a readable and
writable `/dev/ptmx` with a mounted `devpts` behind it. Minimal or locked-down
containers (scratch/distroless images, sandboxes with a read-only or masked
`/dev`, hosts where `/dev/ptmx` is `0600 root:root`) fail with
`PtyException: posix_openpt() failed (rc=-1, errno=...)` — typically
`2 (No such file or directory)` when the node is missing or `13 (Permission
denied)` when it is inaccessible. Remediation, in order of preference:
ensure `devpts` is mounted (`mount -t devpts devpts /dev/pts`; Docker and
Podman do this by default unless `/dev` is overridden), fix the node's
permissions (`chmod 666 /dev/ptmx` — the standard mode on Linux), or as a
last resort run the container privileged. The test suite skips PTY tests
automatically on such hosts rather than failing.

### Darwin arm64 sizes shell out to `stty` in BOTH directions

On macOS
arm64 the real libc `ioctl` is variadic — varargs go on the stack while a
fixed-arg FFI cdef puts the winsize pointer in a register — so
`ioctl(TIOCSWINSZ)` fails there, and `ioctl(TIOCGWINSZ)` fails too (the
read-side breakage was measured in CI: `rc=-1` on a fd that
`posix_isatty()` had just accepted). `SizeIoctl` therefore keeps an
`stty(1)` fallback for each direction: SET runs
`stty -f /dev/fd/<fd> rows R cols C`; GET runs `stty -f /dev/fd/<fd> -a`
and parses the **BSD** word order (`43 rows` / `137 columns` — a
GNU-ordered answer must not parse, and a pinned test proves it doesn't).
Three consequences worth knowing: the fd the child opens is a `dup()`
alias, because the master itself is `FD_CLOEXEC` and a raw fd name would
resolve to nothing inside `stty(1)`; reads are **never cached** — every
`size()` re-queries, so a read-after-resize is ground truth (pixel
fields report 0 via the fallback — ioctl carries them, `stty -a` output
is rows/cols only); and every SET runs `stty` on call — earlier builds
rate-limited identical resizes within a 20 ms window, but that
pre-execution cache laundered a FAILED resize into a silent success,
so it was removed for correctness. Expect resize
and size reads on Darwin arm64 to cost milliseconds, not microseconds.
Both fallbacks retire once macOS ships POSIX 2024 `tcsetwinsize` /
`tcgetwinsize` (macOS 15's libSystem exports neither).

## License

MIT — see [LICENSE](LICENSE).

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.

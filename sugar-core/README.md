<img src=".assets/icon.png" alt="sugar-core" width="160" align="right">

# SugarCraft Core

> Formerly published as `sugarcraft/candy-core` (renamed 2026-10). <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-core)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-core)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-core?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-core)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

```sh
composer require sugarcraft/sugar-core
```

sugar-core — the MVC-style Model–Update–View TUI runtime for PHP 8.3+: every app is a
`Model`, an `update()` that folds messages into new state, and a `view()`
that renders it. An event loop drives the whole thing: subscriptions,
commands, and a full-screen diffing renderer.

```php
use SugarCraft\Core\{Cmd, KeyType, Model, Msg, Program, Subscriptions};
use SugarCraft\Core\Msg\KeyMsg;

final class Counter implements Model
{
    public function __construct(public readonly int $count = 0) {}
    public function init(): ?\Closure { return null; }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg) {
            return match (true) {
                $msg->type === KeyType::Char && $msg->rune === 'q' => [$this, Cmd::quit()],
                $msg->type === KeyType::Up    => [new self($this->count + 1), null],
                $msg->type === KeyType::Down  => [new self($this->count - 1), null],
                default => [$this, null],
            };
        }
        return [$this, null];
    }

    public function view(): string { return "count: $this->count\n(↑/↓ to change, q to quit)"; }

    // Model::subscriptions() is part of the contract — return null when
    // the model needs none (or `use SubscriptionCapable;` to get that
    // default for free).
    public function subscriptions(): ?Subscriptions { return null; }
}

(new Program(new Counter()))->run();
```

## The runtime loop

Three rules carry through to every program:

1. **Model is immutable.** `update()` returns a *new* Model, never
   mutates the receiver. This buys you snapshot debugging, time
   travel, undo — all for free.
2. **Cmds run async.** `update()` decides what should happen; the
   runtime applies the resulting Cmd. A Cmd is a closure returning
   a Msg.
3. **view() is pure.** Same Model in → same string out. Side
   effects (writing to disk, hitting an HTTP endpoint, blinking the
   cursor) all live in Cmds, never in `view()`.

Once you've internalised the loop, every other SugarCraft feature is
just a richer Msg or a more interesting Cmd.

```text
   Msg ──► update(Model, Msg) ──► [ new Model , ?Cmd ]
           ▲                        │            │
           │            new Model   │            │ ?Cmd runs async
           │                        ▼            ▼
           │                 view(new Model)       Cmd
           │                        │              settles as
           │                        ▼              a fresh Msg
           │               renderer ──► stdout     │
           │                (changed rows only)    │
           └───────────────────────────────────────┘
```

### The renderer owns stdout

Everything on screen is produced by one diffing pass; printing directly
from `update()` or `view()` will be overwritten on the next frame. The two ways to surface
debug info from inside a running program:

1. **Log to a file.** Tail the file from another terminal:
   ```php
   error_log('counter is now ' . $count . "\n", 3, '/tmp/candy.log');
   ```
   ```sh
   $ tail -f /tmp/candy.log
   ```
2. **Use `Cmd::println()`.** Lines emitted via `Cmd::println()`
   print *above* the program region (alt-screen and inline mode
   both honor this) — perfect for "I got here" prints during
   development.

## Alt-screen vs inline mode

The shipped default is **neither**: `useAltScreen: false` and
`inlineMode: false` paint over the current screen with the diff renderer.

Pass `useAltScreen: true` to `ProgramOptions` and the
runtime takes over the alt-screen — the user's previous content is
preserved underneath, and `Cmd::quit()` restores it. Best for
fullscreen TUIs.

Pass `useAltScreen: false` + `inlineMode: true` for a program that
shares scrollback with the surrounding shell. A save/restore pair
brackets the region: the first frame emits `ESC 7` (save cursor) before
its lines, and every repaint after that emits `ESC 8` (restore cursor)
plus an erase-to-end-of-screen **before** drawing the new frame — so
preceding shell output stays visible. Pair with `Cmd::println()` to
emit lines that scroll above the program region.

A typical CandyScriptui prompt (`gum input`-style) uses inline mode;
a fullscreen filter (`gum filter`-style) uses alt-screen.

## Mouse support — cell-motion vs all-motion

Pass `MouseMode::CellMotion` (only emit motion events while a
button is held) or `MouseMode::AllMotion` (emit every motion event
including bare-cursor moves) to `ProgramOptions`. Pick:

- **`CellMotion`** when the model only cares about clicks + drags
  (most apps). Fewer Msgs flow through `update()`, lighter on the
  parser, plays nicely with terminal copy/paste because the user
  can hold Shift to bypass mouse capture.
- **`AllMotion`** when the model reacts to hover state (tooltips,
  fancy cursor effects, drag-preview overlays). Trade: every
  motion event lands in `update()`, so enable it only while a
  hover-sensitive view is up (`View->mouseMode`) instead of
  process-wide.

`MouseMsg` carries a `MouseAction` enum (`Press` / `Release` /
`Motion`) and 1-based `$x` / `$y` coordinates — SGR (CSI ?1006) mouse
reporting is 1-based on the wire and the decoder passes those numbers
through unchanged (`ESC[<0;10;20M` decodes to `x=10, y=20`), so the
stored convention *is* the wire convention. Legacy X10 byte-mode reports
are not decoded as mouse events at all. The wheel is not an
action: wheel events arrive as `Press` with `MouseButton::WheelUp` /
`MouseButton::WheelDown`. The four `MouseClickMsg` / `MouseReleaseMsg` /
`MouseMotionMsg` / `MouseWheelMsg` subclasses let you match by class
when that's more convenient.

`examples/mouse.php` is a runnable demonstrator.

## ProgramOptions

`ProgramOptions` is a 27-parameter value object (`readonly` promoted
properties). Pass it as `Program`'s second argument:

```php
use SugarCraft\Core\{MouseMode, Program, ProgramOptions};

$program = new Program(
    new Counter(),
    new ProgramOptions(framerate: 60.0, useAltScreen: true, mouseMode: MouseMode::CellMotion),
);
$program->run();
```

One knob worth knowing by name: `catchPanics` (default `true`) gates whether
`setupTerminal()` auto-arms the terminal-release shutdown backstop described
under **Status → Terminal recovery**. Set it to `false` only when you take
ownership of terminal restoration on bailout paths yourself; the explicit
pre-arm `Program::armTerminalRelease()` remains honored regardless of the flag.

`escapeDelay` (default `0.05` seconds, `withEscapeDelay()` on the builder) is
the settling window after a lone ESC byte before it is reported as the
standalone Escape key. Raise it for slow SSH or multiplexer links that split
escape sequences; lower it for a snappier Esc. `0` disables the window, and a
negative or non-finite value is refused with `\InvalidArgumentException`.

For code that assembles options incrementally there is
`SugarCraft\Core\ProgramOptions\ProgramOptionsBuilder` — a fluent mirror
of the same 27 options (`withFramerate()`, `withUseAltScreen()`,
`withMouseMode()`, `withInlineMode()`, `withEscapeDelay()`, …; the two
deprecated double-negative aliases `withWithoutRenderer()` and
`withWithoutSignalHandler()` are kept for BC only); `build()` returns the
`ProgramOptions` and performs no validation beyond the types:

```php
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions\ProgramOptionsBuilder;

$opts = (new ProgramOptionsBuilder())
    ->withUseAltScreen(true)
    ->withFramerate(60.0)
    ->withCellDiffRenderer(true)
    ->build();

(new Program(new Counter(), $opts))->run();
```

## Requirements

- PHP 8.3+ (`ext-ffi` is required on Windows for raw console input)
- `mbstring` — **required, and declared as `ext-mbstring` in `composer.json`.**
  Escape decoding and clipboard paths call `mb_*` functions on hot paths.
- `intl` — **required, and declared as `ext-intl` in `composer.json`.** `Width`'s grapheme
  segmentation is built on ICU via `grapheme_extract()`. Without it every width measure falls
  back to per-codepoint counting, which is self-consistent but wrong for any cluster — a
  skin-toned emoji measures 4 cells instead of 2 — and the cell-budget invariants the TUI
  renderers rely on stop holding.
- `pcntl` — **suggested, not required, and declared as `ext-pcntl` in `composer.json`.** The
  graceful signal surface is POSIX-only; without it SIGWINCH resize and the
  SIGINT/SIGTERM/SIGHUP stop path silently degrade (they are never *wrong*, just absent —
  the Ctrl-Z suspend/resume path is the loud exception: it refuses on the
  `ExceptionMsg` channel, see **Terminal and platform capabilities** below).
- `FFI` extension (required on Windows for raw TTY support)
- `react/event-loop` ^1.6 (Composer)
- `react/promise` ^3.3 (Composer) — the promise surface `Cmd` results and
  worker dispatch (`WorkerCmd::run`) hand back.
- `sugarcraft/sugar-ansi-parser` `dev-master` — a hard require, not optional. `Renderer` builds an
  `AnsiTokenizer` in its constructor for the cell-diff path, so pruning it as unused fails the
  default render path with a class-not-found error. It has no dependencies of its own, so it adds
  no cycle.
- `sugarcraft/sugar-pty` `dev-master` (the spelling this lib's committed manifest uses) — the runtime's raw-mode/termios backend.
  - The two libs hard-require each other (sugar-pty consumes core's primitives); CI injects
    the path-repo closure so the cycle resolves inside the monorepo, and standalone installs
    take both from Packagist.
  - The sugar-pty interface `SugarCraft\Pty\Contract\Termios` therefore appears in a public
    constructor type: `ProgramOptions::$termios` is typed `?Termios` (imported at
    `src/ProgramOptions.php:8`).
  - There is no `SugarCraft\Core\Util\Tty\Termios` — core's own `src/Util/Tty/` tree
    provides the raw-mode backends (`PosixBackend`, `WindowsBackend`), and the Termios
    contract lives on the sugar-pty side.
- Windows 10 version 1809+ (for `ENABLE_VIRTUAL_TERMINAL_PROCESSING`)

> Install note: sibling `sugarcraft/*` packages track `@dev` and the monorepo sets
> `minimum-stability: dev` with `prefer-stable: true`. A consumer pinning stable releases
> only should mirror that pair in its own root manifest or install fails to resolve.

## Terminal and platform capabilities

What the runtime can do depends on two axes: whether `ext-pcntl` is present,
and which backend the platform is. This section is the single place the
degradation legs are stated together (the code's own guards carry the
per-site detail; findings sugar-core-028/031/034 are the audit trail).

**`ext-pcntl` gates the signal surface — most of it silently.** When pcntl
is absent (`function_exists('pcntl_signal')` false — always true on native
Windows, and true on a POSIX build configured `--disable-pcntl`), these
behave as follows. Nothing throws on the legs below; the capability is
simply not there. Ctrl-Z suspend is the one loud refusal — see its row:

| Capability | With pcntl | Without pcntl |
| --- | --- | --- |
| `Tty::onResize()` | installs a SIGWINCH handler, returns `true` | returns `false`; the caller keeps a fixed-size view until it re-queries |
| `Tty::drainSignals()` | returns the dispatched bitmask | returns `false` — the documented sentinel (it is a public poll surface with no in-lib caller; the working delivery is the handler `onResize()` installs, dispatched by async signals or the tick's `pcntl_signal_dispatch()`) |
| Ctrl-Z suspend / resume (`SIGTSTP`/`SIGCONT`, gated together with the `posix_getpid()`/`posix_kill()` pair the stop itself raises with) | full stop-and-restore cycle | **refused loudly, before the terminal is touched** — `suspendProgram()` dispatches an `ExceptionMsg` naming the missing capability and returns without stashing or tearing down, because running half the cycle would tell the model it suspended when it never stopped |
| graceful SIGINT/SIGTERM/SIGHUP teardown | `installSignalHandlers()` routes them to `stopProgram()`, so `run()`'s `finally` restores the terminal | the program relies on the stdin byte reader for Ctrl-C; a `kill` (default disposition) can still land mid-frame — the same stranding pcntl closes, reachable only by signals nobody routed |

`installProgramSignal()` also never *guesses* a predecessor: on pcntl builds
without `pcntl_signal_get_handler()` the prior handler is recorded as `null`
and left in place at restore rather than overwritten with a fabricated
`SIG_DFL` (RUN-13), so the library cannot clobber a signal answer it never
read.

**Windows is not a degraded POSIX; it is a different backend.** `Tty` picks
`WindowsBackend` for a native `\` process (unless WSL is detected, which is
a Linux kernel and takes the POSIX path) and `PosixBackend` under WSL,
Mintty, Cygwin, and Git-Bash. The `who`-based size fabrication that once
lived in `PosixBackend::size()`'s fallback is gone — a failed `stty` read
now yields the documented `LAST_RESORT_SIZE` rather than three digits
scraped off an unrelated session (sugar-core-058). The Windows raw-mode
restore path carries a panic rescue seeded before the first mode change
(sugar-core-059). The `exec`-capture difference on Windows — `stream_select()`
cannot watch `proc_open()` pipes, so the two streams are polled through
`Util\Proc\WindowsPipes` instead — is detailed in **Composing Cmds** below;
it is called out here so the Windows story lives in one place.

`Tty::openTty()` answers null on Windows unless stdout or stderr is a
console. A CI step, a service or a scheduled task has a console too, one
nobody sees, and CONIN$ and CONOUT$ open there; a program that took it would
wait for a key forever. Redirecting stdin and one output of a program started
at a prompt keeps its terminal, as `/dev/tty` does on POSIX; redirecting both
outputs gives it up. One case is not detected: a task or service that leaves
stdout or stderr alone has the hidden console there, Windows has no reliable
sign that nobody sees it, and the program waits. Redirect both outputs of such
a job (`> log 2>&1`).

**Four stream-watch legs ride one Windows line: `select()` only takes
sockets.** When `ext-uv` is absent, `Loop::get()` returns
`StreamSelectLoop`, whose stream watches run through `select()` — and on
Windows that syscall accepts socket descriptors only. A `proc_open()`
pipe or a console handle is reported readable or writable whether or not
it holds or accepts a byte, and `stream_set_blocking($pipe, false)`
answers false and leaves the pipe blocking, so the read or write that
follows parks the whole loop (all measured on Windows 11;
`Util\Proc\WindowsPipes` carries the numbers). Where each leg goes:

- **`exec` capture** — the watcher is never armed; both pipes are polled
  through `Util\Proc\WindowsPipes`, detailed in **Composing Cmds** below.
- **`WorkerPool` stderr tail** — the watcher is never armed;
  `pollWorkerOnWindows()` drains stderr on the worker poll tick instead.
- **`Program` input** — a Windows *console* is routed to a record poll
  (`Program::pollConsole()`) before the watcher is ever armed, also when the
  caller passes in STDIN or the input side of `Tty::openTty()`; redirected
  (pipe) input still takes the watch, and between feeders the loop parks
  in the read — the `@` on `stream_set_blocking` there admits exactly
  that.
- **`Writer` write pump** — the one leg with no Windows alternative: the
  queued backlog drain is a write watch (`Writer::startWatching()`), so
  on a full Windows pipe the pump's `fwrite()` parks the loop, the very
  stall queued mode exists to avoid.

`ext-uv` is no rescue: its `ExtUvLoop` watches these streams through
libuv's `uv_poll_init_socket`, which on Windows likewise takes socket
handles only — and a stream it cannot watch silently never fires, which
degrades worse than `select()`'s false readiness. On POSIX either
backend watches pipes and files for real, and the watcher-callback
shapes Windows cannot run are pinned there by `WindowsSocketLegsPinTest`
(findings sugar-core-016 is the audit trail). What `ext-uv` changes for
a Windows program is timer scheduling, not watchability — see the
**Timing notes** under **Architecture**.

## Environment variables

Every environment variable sugar-core reads, who reads it, and what
happens when it is unset. Apps may of course read their own; this is the
library's full surface.

| Variable | Read by | When unset |
| --- | --- | --- |
| `TERM` | `Util\ColorProfile::detect()` | falls through to the `Ascii` tier |
| `COLORTERM` | `Util\ColorProfile::detect()` | no early TrueColor bail |
| `TERM_PROGRAM` | `Util\ColorProfile::detect()`, `Util\Tty\EnvDetect` (mintty), `Util\Clipboard` (backend plan) | no known-terminal match |
| `NO_COLOR` | `Util\ColorProfile::detect()` | colour stays enabled; a force variable (`FORCE_COLOR`, `CLICOLOR_FORCE`) outranks it when sugar-colorprofile is installed |
| `CLICOLOR` | `Util\ColorProfile::detect()` (`CLICOLOR=0` opts out of colour) | no opt-out signal |
| `CLICOLOR_FORCE` | `Util\ColorProfile::detect()` | no force (truthy = non-empty and not `0`; `false` is truthy, matching the chain's grammar) |
| `FORCE_COLOR` | `Util\ColorProfile::detect()` | no force |
| `WT_SESSION` | `Util\ColorProfile::detect()` | not Windows Terminal |
| `CI` | `Util\ColorProfile::detect()` | not treated as CI |
| `GITHUB_ACTIONS` | `Util\ColorProfile::detect()` | not treated as CI |
| `GITLAB_CI` | `Util\ColorProfile::detect()` | not treated as CI |
| `BUILDKITE` | `Util\ColorProfile::detect()` | not treated as CI |
| `WSL_DISTRO_NAME` | `Util\Tty\EnvDetect` (WSL id), `Util\Open` (opener choice) | not WSL by this signal |
| `WSL_INTEROP` | `Util\Tty\EnvDetect` (WSL id), `Util\Open` (opener choice) | not WSL by this signal |
| `MSYSTEM` | `Util\Tty\EnvDetect` (MSYS2 id) | not MSYS2 |
| `MINTTY_SHORTCUT` | `Util\Tty\EnvDetect` (mintty id) | not mintty by this signal |
| `OSTYPE` | `Util\Tty\EnvDetect` (`cygwin` id) | not Cygwin |

**`ColorProfile::detect()` delegation (CP-22).** `sugar-colorprofile` is the
colour-detection SSOT. When it is installed, `Util\ColorProfile::detect()`
delegates to its `DetectionChain` (guarded by `class_exists`, no `require`
cycle; `sugar-colorprofile` is a `suggest`). Without it there is no local
ladder (P1-10a deleted it): every terminal answers `Ascii`, and the
`Util\ColorProfile` enum is `@deprecated`. With the chain installed, its
answers differ from the old ladder in four corners, on a terminal (or with
`$stdout` null, which assumes one):
`TERM=dumb` is `Ascii` (was `NoTty`), `FORCE_COLOR=1` is `Ansi`
(was `TrueColor`), `CI=true` without `TERM` is `Ascii` (was `Ansi`), and a
force variable now outranks `NO_COLOR`: `NO_COLOR=1 FORCE_COLOR=1` is `Ansi`
(was `Ascii`) and `NO_COLOR=1 CLICOLOR_FORCE=1` is `TrueColor` (was `Ascii`).
On a non-terminal stream with no force variable, `detect()` answers `NoTty`
before the chain runs, so the four corners do not apply there: `TERM=dumb`
redirected to a file stays `NoTty`, and a force variable is the only way a
pipe gets escape bytes. The old ladder let `NO_COLOR` win.
The chain's order is the house order
(`CLICOLOR_FORCE`/`FORCE_COLOR` are active overrides, `NO_COLOR` a passive
preference), so a child process that inherits `FORCE_COLOR=1` gets colour even
when the parent exported `NO_COLOR=1`. This is declared here, not only in the
sugar-cli README.
`SugarCraft\Colorprofile\ColorProfile::fromCore()` / `toCore()` bridge the
two enums. Tests that depend on an answer must pin the env explicitly.
| `PATH` | `Util\Executable\Locator` (the search path `locate()` walks, after any `$extraPath` argument) | empty — nothing is found unless the caller passed `$extraPath` |
| `PATHEXT` | `Util\Executable\Locator` (Windows extensions; POSIX never reads it) | `DEFAULT_WINDOWS_EXTENSIONS` = `.COM`, `.EXE`, `.BAT`, `.CMD` |
| `COLUMNS` | `Util\Tty\PosixBackend` (size fallback when stdout is not a tty) | ignored (read as 0) — next fallback wins |
| `LINES` | `Util\Tty\PosixBackend` (same shape as `COLUMNS`) | ignored (read as 0) — next fallback wins |
| `HOME` | `WorkerPool` (worker environment seed; platform-aware floor — Windows walks `USERPROFILE` → `TEMP` → `TMP`, else PHP's temp dir) | `/tmp` on POSIX; on Windows the first non-empty of the three, else `sys_get_temp_dir()` |
| `VISUAL` | `Util\Editor` (discovery: explicit override → `VISUAL` → `EDITOR` → platform default) | falls to `EDITOR` |
| `EDITOR` | `Util\Editor` | falls to the platform default editor |
| `TMPDIR` | PHP's `sys_get_temp_dir()`, consumed by `Util\Editor`'s temp-file scaffold | system temp (`/tmp`) |
| `LC_ALL` | `I18n\T::detect()` (chain `LC_ALL` → `LC_MESSAGES` → `LANG`; `$_SERVER` first, then `getenv()`; `''`, `C` and `POSIX` are treated as unusable and fall through) | falls to `LC_MESSAGES` |
| `LC_MESSAGES` | `I18n\T::detect()` (`''`/`C`/`POSIX` unusable here too) | falls to `LANG` |
| `LANG` | `I18n\T::detect()` (`LANG=C` is common in minimal, screen-reader and CI shells — it is unusable, not "use English") | locale `en` |
| `TMUX` | `Util\Clipboard` (backend plan) | not inside tmux |
| `DISPLAY` | `Util\Clipboard` (X11 backend plan) | no X11 clipboard candidate |
| `WAYLAND_DISPLAY` | `Util\Clipboard` (Wayland backend plan) | no Wayland clipboard candidate |

**`ColorProfile::fromEnvironment(array $env, bool $isTty, ?bool $override = null)`**
is the pure form of that negotiation. It reads no `getenv()`, no stream and
runs no probe, so `[]` is hermetic and the same arguments always answer the
same. `detect()` is `fromEnvironment()` fed the process environment and the
stdout stream. `$override` is an explicit caller decision such as a `--color`
flag: `true` forces `TrueColor`, `false` forces colour off (`Ascii` on a
terminal, `NoTty` otherwise), and both outrank the environment.

**Text helpers.** `Util\Format::iecBytes(int)` renders binary sizes
(`4.0 KiB`, `1.0 MiB`). `Util\Width::truncateEllipsis($s, $n, '...')` clips
to a cell budget with an ellipsis that counts against it.
`Util\Width::wrapWords($s, $n, breakWords: true)` returns the wrapped lines
as a list, for callers that place each line themselves. `breakWords: false`
leaves an over-wide word whole on its own line.

### Color-profile detection order

`ColorProfile::detect()` delegates to sugar-colorprofile's `DetectionChain`
when that package is installed. The chain's decision order (force variables,
`NO_COLOR`, `CLICOLOR`, `TERM=dumb`, `COLORTERM`, `TERM_PROGRAM`,
`WT_SESSION`, `TERM`) is documented on the class, in
`sugar-colorprofile/src/DetectionChain.php`.

Without sugar-colorprofile there is no local ladder. A non-terminal stdout
answers `NoTty` (no escape bytes) unless a force variable is set, and a
terminal answers `Ascii`: colour off, decoration kept. Install
`sugar-colorprofile` to get environment negotiation. This is a declared
behaviour change from the removed fallback ladder (P1-10a).

Colour note: the runtime's own renderer emits SGR unconditionally —
`ColorProfile` tells *your* code which tier the terminal supports, but it
is not a suppression switch inside the renderer. If your app must honor
`NO_COLOR` end-to-end, consult `ColorProfile::detect()` and emit plain
text yourself; there is no automatic downgrade.

Completeness boundary: colour detection decides **colour only**. The terminal
control sequences the runtime emits — alt-screen `?1049h`, cursor
save/restore, synchronized output (DEC 2026), mouse and focus tracking,
bracketed paste — are gated on `ProgramOptions`, never on colour detection: a
`TERM=dumb` program or a non-tty stdout still receives every one of them
once `setupTerminal()` runs. There is no plain-text degraded path in the
runtime, inline mode included. (The same scope applies to the terminal
recovery backstop under **Status** — it is control machinery, not colour.)

Where the detected profile goes: `detect()` is only the read half. During
startup `run()` dispatches the answer once as a `ColorProfileMsg` (right
after `WindowSizeMsg` and `EnvMsg`; an explicit `ProgramOptions` profile
wins over auto-detection), and a model that cares about the tier reacts to
that message in `update()`. Applying it is three classes' work:
`Color::toFg()` / `toBg()` / `toUnderline()` take a profile and quantise a
24-bit pick down to its tier; `Util\Palettes` holds raw-hex single-source
theme schemes that consumers key by name and swap per tier; and inside the
renderer `SgrState` carries the running attribute set so each emitted line
is only the delta from the last. None of this downgrades the renderer's own
output — see the Colour note above.

## Security and the trust boundary

This runtime sits between an adversarial terminal and your `update()`, and it
owns the untrusted-input contract for the whole SugarCraft fleet. The short
version: **what comes off the keyboard is transformed before your model sees
it**, and the knobs are explicit.

**Paste is sanitized by default.** A bracketed-paste envelope (`CSI 200~` …
`CSI 201~`) is collected raw, then its payload passes through
`Sanitize::untrustedForMarkedFrames()` before surfacing as a `PasteMsg`
(`src/InputReader.php`). That strips every escape sequence — including C1
controls in both their raw 8-bit and UTF-8-encoded forms — and sweeps the
zone sentinels (below). Two bounds keep a broken terminal from wedging the
pump: a paste larger than `InputReader::MAX_PASTE_BYTES` (1 MiB) surfaces in
chunks instead of being buffered forever, and an envelope whose end marker
never arrives is force-closed after `InputReader::PASTE_IDLE_TIMEOUT` (1 s)
of input silence so the keyboard comes back. Opting out is a deliberate act:
`ProgramOptions::$sanitizePaste = false` (or the `InputReader` constructor
parameter) ships raw bytes and puts containment in your hands.

Plain-text and automation consumers should read the disclosure half: a
`PasteMsg` is not guaranteed to be byte-identical to what was typed. The
default is chosen for terminal safety, not paste fidelity — zero-width and
bidi override characters survive precisely so real text round-trips through
editors, while escapes and marker bytes do not.

**Piped stdin ends the program.** When the input stream reaches EOF (`echo | app`,
`app < /dev/null`, cron, CI) the `Program` quits cleanly through the cooperative
quit path (exit 0) instead of idling on its render timer. A program driven by
timers, sockets, or subscriptions that must outlive the pipe passes
`ProgramOptions(exitOnStdinEof: false)` (builder: `withExitOnStdinEof(false)`);
the dead stdin watcher is still dropped so the loop does not spin.

**The marker arena.** Mouse zones and image overlays ride the Unicode
Private Use Area: `U+E000`/`U+E001` are the zone open/close sentinels
(declared by sugar-mouse's `Mark`/`Scan`), image cell markers start at
`U+E002`, and the whole reservation runs `U+E000`–`U+F8FF`. Hostile pasted
text can carry those codepoints as ordinary valid UTF-8 that a plain escape
strip passes right through, which is why the marked-frames variant sweeps
them — un-swept, a model reply composed from pasted text could forge click
targets or desynchronise the renderer's marker parse.

**Spawn discipline.** Every process launch from user-supplied data uses
`proc_open()`'s argv form: `Util\Open` never interpolates a URL into a shell
command line, and `Util\Executable\Locator`'s capability probes pass array
argv too. Shell quoting appears only in fixed lookup probes (`where`,
`command -v`), never around user data.

`Sanitize` is public API for a reason — reuse it wherever untrusted strings
enter your app: `controlChars()` (C0 stripped, ESC among them; newline/CR/tab
map to spaces), `cellValue()` (glyph replacement and UTF-8 repair for cell
grids), `untrusted()` (full escape strip), `untrustedForMarkedFrames()`
(`untrusted()` plus the sentinel sweep), `untrustedForDisplay()` (adds CR
line-end normalisation and renders bidi/zero-width characters as visible
`<U+XXXX>` markers), and `visibleControls()` (renders every control inert).

## Architecture

- **`Model`** — your app implements `init()`, `update(Msg)`, `view()`, `subscriptions()`. `view()` returns `string|View`: a plain string is the whole frame (auto-wrapped); a `View` struct carries the frame body plus declarative extras — cursor position, window title, progress-bar state (OSC 9;4), default fg/bg (OSC 10/11), mouse mode, focus reporting, bracketed paste, images — each emitted only when it changes.
- **`Msg`** — marker interface for events. Built-ins: `KeyMsg`, `WindowSizeMsg`, `QuitMsg`
  (the full catalogue is indexed under [Message catalogue](#message-catalogue)).
- **`Cmd`** — `Closure(): ?Msg`. Async work whose result is dispatched as a Msg. Helpers in `Cmd::quit()`, `Cmd::batch()`, `Cmd::send()`.
- **`Program`** — orchestrator. Sets up TTY, runs the ReactPHP event loop, dispatches Msgs, drives renders at the configured framerate. A frame is armed when the view turns dirty, not polled, so an idle program does no render work; `framerate` is the ceiling on how often a frame is painted.
- **`InputReader`** — stateful byte-stream parser; handles split escape sequences across reads.
- **`Renderer`** — line-diff full-screen renderer by default (repaints only changed rows inside a DEC 2026 synchronized-output update); pass `cellDiffRenderer: true` for the per-cell "cursed" diff. Both are implemented; there is no plain full-repaint mode. `synchronizedOutput: false` drops the DEC 2026 wrap for a terminal that never advertised it (dumb terminals would print the raw sequences).
- **`Util/`** — `Ansi`, `Color`, `ColorProfile`, `Width`, `Tty`, `TtyDetect`, `RawMode`, `Sanitize`, `Open` foundation utilities, shared with SugarStyle. `RawMode::enable($stream)` / `RawMode::disable($stream)` is the portable `stty`-based raw-mode toggle for the controlling terminal — a safe no-op on non-tty streams.
- **`KeyBindings`** (in `Keys/`) — immutable action→chords key registry. Named actions each own a set of lowercase chords (`q`, `ctrl+s`, `shift+tab`, parsed and canonicalized by `parseChord()`, which throws on a typo); `matches(Msg, id)` answers "does this press actuate that action" (press-only, case-folded, whole-chord: a bare `s` does not fire on Ctrl+S, and shift is folded off printable characters; both space wire shapes normalize to `space`; on a legacy terminal `ctrl+h`, `ctrl+i`, `ctrl+j`, `ctrl+m` and `ctrl+[` never fire, because those bytes decode as `backspace`, `tab`, `enter` and `escape` with ctrl unset, so bind the named key when the app must work everywhere; **behavior change in P2-1:** matching used to fold every modifier away, so a bare token also fired under Ctrl, Alt or Shift, and a caller that relied on that fold, such as Shift+Left answering `left`, must now bind the chord or fall back to the bare token itself, as candy-tetris's `Bindings::actuates()` does), `actionFor(Msg)` returns the first matching action, `bind(id, keys, help)` and `withOverride(id, ...tokens)` / `withOverrides(map)` return a new registry, `fromFile(path, base)` folds a JSON user-override file on (a missing, empty or whitespace-only file is no overrides; a malformed one, or one naming an action a non-empty base does not declare, throws and applies nothing), and `label(id)` renders the display column from the same map. The runtime does **not** consult it: `Program`/`Renderer` dispatch raw keys to the model, so the registry is consumer-side — an app that wants action indirection and remap-safe help builds its dispatch on it, and one map then serves both. (Wiring it into the runtime itself is an open design question, not a defect.) sugar-widgets `Key\KeyView` and `Help::fullView($bindings)` render help generated from the registry.
- **`Writer`** — the ordered byte sink `Program`, its `Renderer` and each `WorkerPool` worker's stdin write through. Unattached it writes synchronously (bounded by a deadline). Attached to a loop (`Program` does this for the life of `run()`) it never blocks: bytes the stream refuses wait in one ordered backlog that drains on writability, and `isSaturated()` tells the producer to hold the next frame. A queued frame is never superseded. Non-frame output (`Cmd::raw()`, `Cmd::println()`) has no hold, so once the backlog reaches the 8 MiB threshold `Program` drops those bytes and surfaces one `ExceptionMsg`; the backlog therefore stays near the threshold instead of growing with output volume, and reporting re-arms once it drains. The backlog is discarded only on a dead stream, on `release()`, or when a `detach()`/`flush()` misses its deadline (teardown bytes can be lost then). The one blocking exception is `detach()`/`flush()` itself: they wait synchronously for up to 30 s when the reader has stalled, so `Program` runs them only on the exec, suspend and `releaseTerminal()` paths, where the terminal must change hands before the loop continues.
- **`Semaphore`** (in `Util/`) — bounded-concurrency permit pool over ReactPHP promises: `Semaphore::new(6)->run(fn() => fetch($url))` caps in-flight work, parks the rest FIFO, and returns each permit when its promise settles. Share one pool across every component touching the same scarce resource, and `close()` it when the owner is retired so parked waiters fail (with `SemaphoreClosedException`) instead of pending. `map($items, $fn, $loop)` is the ordered, cancellable batch form on the same permits: results keep input order, and cancelling the batch stops further items. Distinct from `WorkerPool` (subprocess concurrency) — see its docblock.
- **`LruMap`** (in `Util/`) — fixed-capacity least-recently-used map: `get()` promotes, `peek()` reads without disturbing recency, `put()` evicts the longest-unused entry past the cap, `evictions()` reports how often that happened, and an optional `maxCapacity` growth guard caps `resize()`. Iterates most-recently-used first; `keys()` is the string-safe key view. `withTtl($seconds)` returns a snapshot whose entries expire that long after their last `put()`, except that entries already held when `withTtl()` is called are stamped as freshly written at that moment, so their lifetime restarts there; later `put()` calls restart it again. Expiry is not counted in `evictions()`.
- **`Util\Proc\BoundedShutdown`** — the child teardown ladder (SIGTERM, bounded wait, literal signal 9, bounded wait, then the reap). `terminateBounded()` and `escalate()` run it on a blocking poll; `terminateBoundedAsync($loop, ...)` and `escalateAsync($loop, ...)` run the same rungs on loop timers, so a wedged child costs the loop nothing while it waits. The async reap reports the exit status captured from the poll that saw the exit. A child that survives signal 9 within its budget is never reaped with a blocking `proc_close()`: `reapWhenExited($loop, ...)` polls it on a loop timer and reaps it the tick it is gone, so the loop stays live for the whole wait.
- **`LockFile`** (in `Util/`) — cross-process advisory lock with a bounded wait and a stale-holder sweep. `tryAcquire($s)` blocks, `tryAcquireAsync($loop, $s)` returns a promise for the same attempt on a ReactPHP loop timer, and `acquire($s)` throws on timeout.
- **`Sanitize`** (in `Util/`) — the fleet's untrusted-string vocabulary; the contract and the method-by-method list live in [Security and the trust boundary](#security-and-the-trust-boundary).
- **`Subscription`** — value object: id, Kind, params, produce closure.
- **`Subscriptions`** — immutable collection with `withTick()`, `withKey()`, `withSignal()`, `withCustom()`, `all()`, `has()`.
- **`Kind`** — pure enum: Tick (periodic timer, `seconds` required) / Key (polling timer, `interval` defaulting to 0.1 s — see Subscriptions) / Signal (handlers for the requested signals) / Custom (periodic timer, `interval` defaulting to 1.0 s).
- **`SubscriptionCapable`** — trait providing the default `subscriptions(): null`.
- **`RevisionCapable`** — optional interface for view memoization (P1-16): `revision(): int|string|null`. It is a companion to `Model`, not a method on it, because PHP interfaces cannot carry a default and existing models must stay unchanged; a model that does not implement it behaves exactly as before. `Program` reads the revision on every frame. When it equals the revision the previous frame was rendered under, and the active model is the same class, `view()` is not called and the previous rendered value is painted again, so the bytes match a fresh `view()` with unchanged output. A `null` revision (or a model without the interface) calls `view()` every frame, and a throw from `view()` leaves no memo behind. Headless mode (`withoutRenderer`) honors the same memo, since no paint is needed to skip `view()`. A push or pop delivered as `ScreenStackPushedMsg` / `ScreenStackPoppedMsg` clears the memo, so the newly active screen gets a fresh `view()`; a root that changes its stack through any other path (a `SuspendMsg` stash, a direct `withScreens()` route) gets no such clear, so it must bump its revision for the change to show. The model owns the invalidation: bump the revision whenever `view()` would produce different output, including when the view depends on terminal size. Distinct instances of one class in the same program must not report the same revision for different output.

**Timing notes.** On a libuv-backed loop (`ExtUvLoop`, picked automatically when
`ext-uv` is installed) a timer's deadline is computed against a clock refreshed
once per loop iteration, so a timer armed after long blocking work in a callback
fires early by that much; keep callbacks short — the notes on `Program::run()`
carry the measured numbers and the safe paths. A PHPUnit process runs the loop
in short bursts with long synchronous gaps, which is the same hazard writ large:
a safety timer can fire instantly. Suites that arm real timers should pin a
clock-fresh loop from `tests/bootstrap.php` with sugar-testing's
`SugarCraft\Testing\LoopPin::pinStableClock()`.
### Composition primitives

- **`ScreenStack`** — immutable stack with `push()` / `pop()` / `current()` / `breadcrumb()` / `isEmpty()` / `count()` <!-- @rename-keep: stack-API method names, not the legacy binary -->. `replaceCurrentModel($model)` swaps the active screen's model in place (title and hooks preserved) — this is how `Program` persists a pushed screen's `update()` result, so non-root screens fold state too; an empty stack returns unchanged.
- **`Screen`** — value object: `model`, optional `title`, `onEnter` closure, `onExit` closure.
- **`ScreenStackCapable`** — interface: `screens(): ScreenStack`. Implement to activate screen-stack routing.
- **`RootModelWithScreenStack`** — concrete root model owning a `ScreenStack`; routes `ScreenStackPushedMsg` / `ScreenStackPoppedMsg` internally, delegates `view()` to the active screen.
- **`PushScreenCmd`** / **`PopScreenCmd`** (in `SugarCraft\Core\Cmd`) — Cmd factories that emit `ScreenStackPushedMsg` / `ScreenStackPoppedMsg`.
- **`ScreenStackPushedMsg`** / **`ScreenStackPoppedMsg`** — infrastructure messages dispatched through the loop; always handled by the root model, never by the active screen.
- **`Component`** — interface extending `Model`; adds `onMount(): ?Closure` (fired when mounted into a `Composite`) and `onUnmount(): ?Closure` (fired when removed). Return a `Cmd` to run immediately or `null` for no-op.
- **`Composite`** — `Model` that manages a list of child `Component`s. Tracks `pendingCmds` and drains them during reconcile, calling child `onMount()`/`onUnmount()` Cmds synchronously. Composites NEST: `drainPendingCmds()` walks the whole child tree, so a lifecycle Cmd queued by a grandchild reaches the runtime too — nested queues are honored, not swallowed. Children are reconciled by *presence*: a child that stays in the list keeps its state; adding or removing triggers lifecycle events. Reordering alone does not re-run lifecycle, and `withChildren()` merges (existing children survive; same-id entries are replaced) while carrying the pending queue forward.
- **`Panes` / `Pane` / `Rect`** — split-region bookkeeping for apps that manage multiple viewports. A `Rect` is a HARD partition (sc-17): `Pane::view()` clips the model's content to `height` rows and every row to `width` visible, ANSI-aware cells — overflow is discarded, so a pane can never bleed into a sibling. A `View`-returning model inside a pane keeps only its clipped body: cursor/title/progress/colors/mouse-mode/paste/images extras are dropped at composition (only the root frame's View is consumed — see `Pane::view`).
- **`WorkerPool`** — bounded-concurrency pool (default 4 workers) for offloading CPU-bound tasks to subprocesses. Tasks are class callables — `[Foo::class, 'bar']` or an invokable object — and the child bootstraps the SAME autoloader the parent hands it via argv, so library classes resolve in the subprocess; a plain string task name is refused at the door (the old global-function channel silently `function_exists`-missed in the child), and a `Closure` cannot cross the process boundary, so dispatching one rejects with the named reason. Thrown and returned library exceptions round-trip as the REAL class; results carrying disallowed classes reject with `worker.incomplete_result`. Outstanding work is capped (`maxOutstandingJobs`, default 1024, 0 disables) — past the cap `dispatch()` refuses synchronously instead of growing unbounded. Child lifetime is owned by the pool: stdin closes politely, then a bounded grace, SIGTERM, and SIGKILL with the whole pool reaped on ONE shared ladder; a wedged child delays shutdown by seconds, never forever, and its stderr tail (last 4 KiB) rides the rejection message.
- **`WorkerCmd`** — `Cmd` factory: `WorkerCmd::run($pool, $task)` dispatches a task to the pool and yields exactly one message per outcome — a `WorkerResultMsg` on success, an `ExceptionMsg` on failure (verified single-channel: the resolve arm never carries an error). `$task` is a class callable (`[Foo::class, 'bar']` or an invokable object); a string name is refused by the pool and a `Closure` is rejected with a named `LogicException` before any subprocess spawns.
- **`WorkerResultMsg`** — result `Msg` carrying `$result`, `$error`, and `$workerId` from a pool worker.

## Subscriptions

Subscription reconciliation lets a Model declare recurring timers and
signal handlers (ticks, polled input, signals) without managing them
manually. After each
`update()` cycle the runtime diffs the returned `Subscriptions` set against
the active one — new subscriptions start, dropped ones cancel, and a
subscription that keeps its id but changes its params or produce closure
is RETUNED: the stale arm is cancelled and the new one armed (the identity
rule is id + a params/producer signature, not the id alone; hand-built
subscriptions are validated at arm time — a bad rate key is a named
refusal, and a duplicate id inside one set refuses with
`program.subscription_duplicate_id`).

One cadence caveat worth stating plainly: `Kind::Key` is **not** how key
presses arrive. Keystrokes reach `update()` through the input reader the
moment they are parsed, subscription or not; a `withKey()` subscription
arms a polling timer whose beat defaults to 0.1 s and is tuned per
subscription through `withKey($id, $produce, $intervalSeconds)` — the
interval is the shipped seam (there is no event-driven fan-out; that
redesign is owner-gated). `withCustom()` arms its timer at `interval`
seconds, defaulting to 1.0 s.

```php
use SugarCraft\Core\{Model, Msg, Program, Subscriptions};

/** App-local message — sugar-core ships no TickMsg; the produce closure
 *  returns whatever Msg your update() understands. */
final class TickMsg implements Msg {}

final class Clock implements Model
{
    public function __construct(public readonly int $ticks = 0) {}

    public function init(): ?\Closure { return null; }

    public function update(Msg $msg): array
    {
        if ($msg instanceof TickMsg) {
            return [new self($this->ticks + 1), null];
        }
        return [$this, null];
    }

    public function view(): string { return "ticks: $this->ticks\n"; }

    public function subscriptions(): ?Subscriptions
    {
        return (new Subscriptions())->withTick('clock-tick', 1.0, static fn (): Msg => new TickMsg());
    }
}

(new Program(new Clock()))->run();
```

The `SubscriptionCapable` trait satisfies `Model::subscriptions()` with a null
default — use it in Models that don't need subscriptions:

```php
use SugarCraft\Core\{Model, SubscriptionCapable};

final class StaticModel implements Model
{
    use SubscriptionCapable;
    // ... init()/update()/view() still required; no subscriptions() needed
}
```

Two reconciliation facts are worth knowing (both pinned by tests):

- **Ids are the identity.** A subscription is stable while its `id` is
  present across cycles. Changing the closure or interval *under the same
  id* keeps the originally-started timer — to change cadence or producer,
  use a different id. Duplicate ids in one `Subscriptions` collapse to the
  first entry.
- **`SubscribeCmd` is transient.** Its `SubscriptionsMsg` reconciles the
  given set immediately, but the next `update()` cycle re-diffs against
  `Model::subscriptions()`, which cancels anything the model itself does
  not declare. For durable subscriptions, return them from
  `subscriptions()`; use `SubscribeCmd` only for one-shot or
  model-declared-parity sets.

## Screen / ScreenStack

Modal and sub-screen workflows use an immutable `ScreenStack` owned by a
`ScreenStackCapable` root model. The `Program` routes `init()` / `update()` /
`view()` to the active screen's model, writes the screen's next model back
into the stack, and keeps infrastructure messages
(`ScreenStackPushedMsg` / `ScreenStackPoppedMsg`) on the root model.

```php
use SugarCraft\Core\{Cmd, KeyType, Model, Msg, Program, Screen, ScreenStack, ScreenStackCapable, Subscriptions, SubscriptionCapable};
use SugarCraft\Core\Cmd\{PushScreenCmd, PopScreenCmd};
use SugarCraft\Core\Msg\{KeyMsg, ScreenStackPushedMsg, ScreenStackPoppedMsg};

final class DetailScreen implements Model
{
    public function __construct(public readonly string $id) {}
    public function init(): ?\Closure { return null; }
    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg && $msg->rune === 'b') {
            return [$this, new PopScreenCmd()];
        }
        return [$this, null];
    }
    public function view(): string { return "Detail: {$this->id}\n(press b to go back)\n"; }
    public function subscriptions(): ?Subscriptions { return null; }
}

// Minimal root: the base layer is a plain string; the active screen (if
// any) replaces it. Infrastructure push/pop messages rebuild the stack.
final class App implements Model, ScreenStackCapable
{
    use SubscriptionCapable;

    public function __construct(public ScreenStack $screens = new ScreenStack()) {}
    public function screens(): ScreenStack { return $this->screens; }
    public function init(): ?\Closure { return null; }

    public function update(Msg $msg): array
    {
        if ($msg instanceof ScreenStackPushedMsg) {
            return [new self($this->screens->push($msg->screen)), null];
        }
        if ($msg instanceof ScreenStackPoppedMsg) {
            return [new self($this->screens->pop()), null];
        }
        if ($this->screens->isEmpty() && $msg instanceof KeyMsg && $msg->rune === 'n') {
            return [$this, new PushScreenCmd(new Screen(new DetailScreen('item-1'), title: 'Item 1'))];
        }
        return [$this, null];
    }

    public function view(): string
    {
        return $this->screens->isEmpty()
            ? "Push a screen with n\n"
            : (string) $this->screens->current()->model->view();
    }
}

(new Program(new App()))->run();
```

`sugar-core` also ships `RootModelWithScreenStack`, a ready-made root model
with this exact routing pre-implemented — extend-free to use, with
`pushedIds` / `poppedIds` tracking for tests.

`examples/screen-stack.php` is a runnable demo showing 3-deep push / pop.

## Viewport fit

The runtime paints whatever `view()` returns. It does **not** clip the
ROOT frame to the terminal — a frame wider than the viewport soft-wraps
and shifts every following row, which is why border-alignment defects
surface so often across TUI apps. (Within composed panes the picture
differs: `Pane`/`Rect` are a hard partition — `Pane::view()` clips each
pane to its `Rect` row-and-cell budget, ANSI-aware, and discards
overflow, sc-17. Read "size your own frames" as a ROOT-model rule; a pane
clips for you, but it also silently trims you.) Read `WindowSizeMsg`
(plain cell counts `$cols` / `$rows` arrive at startup and on every
resize), size your content
to it, and truncate with `Util\Width::truncateAnsi()` so SGR bytes survive
the cut.

## Demos

### Counter Model

![counter](.vhs/counter.gif)

### Timer

![timer](.vhs/timer.gif)

## Status

- **Foundation utilities**: 🟢 complete.
- **Runtime**: 🟢
  - **Event loop + rendering**: Program loop with mouse (cell-motion + all-motion + SGR 1006), focus / blur, bracketed paste, and function keys F1–F35 reachable (legacy SS3 covers F1–F4 and CSI `~` covers F1–F24; the Kitty PUA functional-key range extends to F35 — the F36–F63 enum cases exist for upstream value-space parity but carry no decoder input path). The cell-diff "cursed" renderer and inline-mode rendering, declarative `View` struct, with synchronized output (DEC 2026) wrapping **every** renderer frame in every mode; Unicode mode (DEC 2027) is a separate `unicodeMode` startup option, not a cell-diff feature.
  - **Cmd surface**: `Suspend` / `Interrupt` / `Exec` / `Sequence` / `Every` / `Printf` / `Raw` and more — full factory index under **Composing Cmds**. A resume is deliberately not a Cmd: SIGCONT dispatches a `ResumeMsg` from the runtime.
  - **Program control methods**: `wait()` is a pure status query that returns immediately with `!$this->running` — `run()` itself is the blocking call in PHP, so there is nothing left to wait on. `kill()` hard-stops synchronously (loop down, terminal torn down, the model is *not* notified — unlike `quit()`, which routes through `QuitMsg` and lets the model react). `releaseTerminal()` hands the tty back in cooked/line-buffered state so an `$EDITOR`-style external command can run without fighting the renderer for raw-mode keys; `restoreTerminal()` completes that handoff — re-entering alt screen / raw mode / mouse / paste / focus exactly as startup did, then triggering a full repaint on the next tick.
  - **Upstream levers not ported** (dated 2026-11-13): bubbletea's `WithReporter` metrics hook and `WithSignalHandler` handler-replacement option have no sugar-core counterpart — signal installation is the built-in SIGINT/SIGTERM/SIGHUP/SIGWINCH/SIGTSTP/SIGCONT set behind `withoutSignalHandler`, and observability rides the injected logger. `Program.Techo` is likewise unported: raw side-channel output outside the diff state is intentionally the `Cmd::raw()` + `Program::forceRepaint()` pair.
- **Terminal recovery**: 🟢 `setupTerminal()` arms a one-shot shutdown backstop. `run()`'s `finally` restores the terminal on every path it can see; a `die()`, `exit()` or zend bailout that skips pending `finally` blocks still lands on the registered shutdown function, so the library that entered the alt screen is the library that leaves it and consumers do not need to write their own `bin` guard. The hook holds a `WeakReference` and compares the install pid at fire time — finished Programs are never pinned alive by the shutdown queue, and a forked child exiting never releases the parent's terminal. The arming is gated on `catchPanics` (`ProgramOptions`, default `true`): constructing with `catchPanics: false` — the debugger-owner case that does its own state capture — registers no hook, though an explicit `Program::armTerminalRelease()` before the run is a considered opt-in and is honored either way.

## Companion libraries

**SugarCraft Core** (the `sugarcraft/sugar-core` package) is the foundation library —
the rest of the SugarCraft stack builds on it. From the same monorepo:

- **SugarStyle** — declarative styling + layout.
- **SugarWidgets** — prebuilt terminal components.
- **SugarForms** — multi-page form library.
- **SugarCharts** — sparkline / bar / line / heatmap / OHLC.
- **CandyScriptui** — composer-installable CLI (`gum`-style subcommands).
- **SugarMarkdown** — Markdown → ANSI renderer.
- **SugarMouse** — mouse-zone tracker.
- **SugarSpring** — spring physics + Newtonian projectile sim.
- **SugarCli** — opinionated CLI presentation helpers.
- **CandyCodeshot** — code → SVG screenshot.
- **SugarSshServer** — SSH server middleware framework.
- **CandyAnsiInspect** — ANSI escape-sequence inspector.

See the matchup table in [docs/MATCHUPS.md](https://github.com/detain/sugarcraft/blob/master/docs/MATCHUPS.md) for status,
package names, and namespace mappings.

## Localization (i18n)

sugar-core ships a tiny zero-dep translation registry that the rest of
the SugarCraft monorepo plugs into. Every library owns a **namespace**
(`core`, `charts`, `prompt`, …) and a `lang/<locale>.php` file per
locale — call sites look strings up by fully-qualified key.

```php
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Lang;

T::setLocale(T::detect());   // 'en' / 'fr' / 'de' — LC_ALL → LC_MESSAGES → LANG
echo Lang::t('color.invalid_hex', ['hex' => '#zz']);
// => "invalid hex color: #zz"
```

The catalogue attaches to the shared registry **lazily**: the first call
through a library's `Lang` facade registers its `lang/` directory. A
fully-qualified `T::t('core.color.invalid_hex', …)` in a process that has
not registered `core` yet returns the key unchanged — the lookup chain
(exact locale → base language → `en` → raw key) ends at the raw key
instead of throwing, so an unregistered namespace fails silently. Prefer
the facade: each library exposes exactly that thin `Lang::t($key,
$params)` wrapper with its namespace baked in, so call sites stay short:

```php
use SugarCraft\Core\Lang;

throw new \InvalidArgumentException(
    Lang::t('color.invalid_hex', ['hex' => $hex])
);
```

Scope of the registry: it translates **validation and user-facing refusal
messages** — the strings the library routes through `Lang::t()` (indexed in
`lang/en.php`). Low-level programming errors (`\InvalidArgumentException`
for bad internal arguments, `LogicException` for protocol misuse) stay raw
SPL strings by design: they mark developer bugs, not product copy, and
translating them would promise a level of coverage the registry does not target.

### Throwing and catching in sugar-core

`src/Exception` carries two lineages, and the split is a catch-behavior
decision, not a naming one. The domain lineage descends from
`SugarCraft\Core\Exception\Exception` (`Exception`, `RenderException`,
`TerminalException`); the SPL-shaped mirrors — `RuntimeException`,
`InvalidArgumentException`, `ProgramException`, `SemaphoreClosedException` —
extend their SPL counterparts directly, because promoting a runtime-faulting
type out of that tree silently drops it from every caller's existing
`catch (\RuntimeException)`. So `instanceof` the core `Exception` names a
*domain-classified* fault, not "some sugar-core error": to catch anything a
sugar-core call may raise, write the SPL catch idiom or `\Throwable`. Every
concrete family class carries `fromKey(string $key, array $params = [])`,
the i18n constructor above (`Lang::t()` for the message); the base
`Exception` is built with its plain constructor. Because messages come from
the registry, they change with the locale — discriminate by type, never by
message text.

### Adding a new locale

1.  Copy `sugar-core/lang/en.php` to `sugar-core/lang/<locale>.php`
    (e.g. `fr.php`).
2.  Translate the values, keeping keys and `{placeholders}` intact.
3.  Set the locale at app startup with `T::setLocale('fr')` or
    `T::setLocale(T::detect())`.

Lookup chain: **exact locale → base language → `en` → raw key**. So a
single `fr.php` automatically serves `fr-fr`, `fr-ca`, `fr-be`, etc. —
only add a regional file (e.g. `pt-br.php`) when the wording genuinely
diverges from the base language. A key missing from your locale file falls
back to the English value, so partial locales surface as mixed-language
text, never a fatal error; `tests/I18n/LocaleKeyParityTest.php` fails the build when
a shipped locale drifts from the `en` key set.

See [`LOCALES.md`](https://github.com/detain/sugarcraft/blob/master/LOCALES.md)
in the SugarCraft monorepo for the recommended set of codes plus a list
of every base language a contributor can target.

### Application-level overrides

Apps can ship their own translations of any library's strings without
patching upstream:

```php
T::overrideNamespace('charts', '/etc/myapp/lang/charts');
```

See the [`SugarCraft\Core\I18n\T`](src/I18n/T.php) docblock for the
full API surface (`register`, `translate`, `setLocale`, `locale`,
`detect`, `overrideNamespace`, `charset`, `t`, `reset`).

## Composing Cmds

The runtime ships several Cmd combinators. The cheat-sheet below
maps common orchestration needs to the PHP combinators:

| Need | Use |
|---|---|
| Run several Cmds in one batch, in order | `Cmd::batch(...$cmds)` |
| Run several Cmds one-after-the-other | `Cmd::sequence(...$cmds)` |
| Schedule a Msg in N seconds | `Cmd::tick($seconds, fn () => $msg)` |
| Schedule a Msg in N seconds, cancellable | `$handle = Cmd::cancellableTick($seconds, fn () => $msg)`; return `$handle->cmd()`; `$handle->cancel()` drops it |
| Bound an async wait | `Cmd::promise($factory, timeoutSeconds: 5.0)` (a timed-out promise dispatches `ExceptionMsg`) |
| Offload a CPU-bound task to a worker pool | `Cmd::worker($pool, [Heavy::class, 'compute'])` → `WorkerResultMsg` |
| Re-read the terminal size | `Cmd::windowSize()` → `WindowSizeMsg` built from the live size |
| Schedule a Msg on every wall-clock multiple of N seconds | `Cmd::every($seconds, fn () => $msg)` |
| Dispatch a Msg right away | `Cmd::send($msg)` |
| Quit the program | `Cmd::quit()` |
| Hard-kill (after `quit` failed) | `$program->kill()` (from outside the loop) |
| Print text above the program region | `Cmd::println($s)` / `Cmd::printf($fmt, ...)` |
| Drop bytes onto the wire | `Cmd::raw($bytes)` |
| Suspend on Ctrl+Z, resume on SIGCONT | `Cmd::suspend()` (returns to a `ResumeMsg`) |
| Run an external program (`$EDITOR`) | `Cmd::exec($command, captureOutput: false, onComplete: fn (int $exit, string $out, string $err, ?\Throwable $error): ?Msg)` → `ExecMsg` — or name the trust at the call site: `Cmd::execArgv($list, ...)` never touches a shell (use it whenever args carry user input), `Cmd::execShell($line, ...)` runs `$line` via `/bin/sh -c` and is for program-authored lines only. A throwing `onComplete` is routed to the exception handler and the default `ExecMsg` still dispatches; exec failure messages name the child by redacted label (program basename + arg count), never the full command line, so inline credentials cannot leak into logs. |
| Offload to a worker subprocess | `WorkerCmd::run($pool, $task)` (`callable|string $task`) → `WorkerResultMsg` |
| Replace the subscription set for this cycle | `new SubscribeCmd($subscriptions)` |

`init()` returns a Cmd (or null) to fire once at startup — for the active
model only: a screen pushed later is *not* re-inited; initialise it in the
`Screen`'s `onEnter` or in its first `update()` instead. `update()`
returns `[Model, ?Cmd]` — the runtime applies the Cmd, dispatches
its Msg, and feeds the result back into `update()`.

**Exec capture and output recording.** A `Cmd::exec()` with
`captureOutput: true` drains the child's stdout/stderr interleaved under a
per-stream byte cap (1 MiB each — overflow is truncated with an ASCII
`...[capture truncated at N bytes]` marker inside the captured text, which
is deliberately not localized) and a 120-second wall-clock deadline for the
whole wait. If the pipes never reach EOF (typically a grandchild holding the
inherited write ends open), the child is terminated (SIGTERM, escalating to
SIGKILL) and reaped inside a bounded window. On Linux the processes it started
end with it. `Util\Proc\ExecSurvivors` finds them by parentage, or, when their
parent is gone, by a mark in the environment they inherited together with a
capture pipe they hold; the child stays in the terminal's foreground group and
can still prompt there. A process that ran before the exec is never signaled,
even one the child passed its output to (an ssh master, a tmux server).
Elsewhere only the child is signaled. The `ExecMsg`
carries a `RuntimeException` with the localized
`program.exec_deadline_exceeded` message — the TUI never freezes there.
Both that message and `program.proc_open_failed` name the child through a
redacted label (program basename + argument count, capped at 80 chars),
never the full command line: exec failures land in `ExecMsg->error` and from
there into logs and crash transcripts, where an inline credential (a
`--password=...` token, say) must not be reproduced. Put secrets in the
child's environment or a config file, not in its argv.
On Windows, `stream_select()` cannot watch `proc_open()` pipes at all, so
the capture polls both pipes through `Util\Proc\WindowsPipes` (reads sized
by `fstat()`, which never block) until the child exits, interleaved and
under the same byte cap and wall deadline — a never-ending child times out
and is reaped exactly as on POSIX, and a child overflowing one stream
cannot deadlock against the other. Only a caller that supplies no liveness
probe still gets the old fallback: a localized notice on stderr and two
sequential blocking reads, whose deadline a blocked CRT read cannot preempt
(that fallback is tested on any OS through the code path's platform
override).
Terminal writes in both the renderer and the program loop are short-write
safe and bounded the same way: a stalled output stream drops the frame tail
after a 30-second writability wait, and the `Recorder` tee (the candy-vcr
cassette hook) receives only the **flushed** prefix — what a recording
claims is always what actually reached the wire.

The `examples/` directory has runnable demos for each pattern:
[`counter`](examples/counter.php) (basic), [`simple`](examples/simple.php)
(minimal quit-on-key), [`timer`](examples/timer.php)
(tick scheduling), [`realtime`](examples/realtime.php) (self-rescheduling
tick), [`sequence`](examples/sequence.php) (`Cmd::sequence`),
[`send-msg`](examples/send-msg.php) (custom Msg + `Cmd::tick`),
[`tabs`](examples/tabs.php) (state-driven view selection),
[`views`](examples/views.php) (multi-view switcher),
[`splash`](examples/splash.php) (animated splash → main view),
[`suspend`](examples/suspend.php) (`Cmd::suspend` + `ResumeMsg`),
[`altscreen-toggle`](examples/altscreen-toggle.php),
[`panes`](examples/panes.php),
[`screen-stack`](examples/screen-stack.php),
[`mouse`](examples/mouse.php), [`focus-blur`](examples/focus-blur.php),
[`window-size`](examples/window-size.php), [`print-key`](examples/print-key.php),
[`set-window-title`](examples/set-window-title.php), and
[`prevent-quit`](examples/prevent-quit.php).

### Complete Cmd factory index

Every `public static` factory on `Cmd` (47 as of this writing), by family —
the discovery index so capability checks do not need a grep of
`src/Cmd.php`. The cheat-sheet above stays the start-here view.

**Lifecycle / control**
- `quit()` — end the program.
- `suspend()` — release the terminal, re-raise SIGTSTP on the process group; SIGCONT restores and dispatches a `ResumeMsg`.
- `interrupt()` — cooperative stop with the same teardown as Ctrl-C; the exit code does NOT distinguish it from `quit()` (only an OS signal sets `stopSignal()`), the difference is the missing cassette quit-marker.

**Composition / scheduling**
- `batch(...$cmds)` — run in order, back-to-back on the next tick, each returned Msg dispatched independently; `null` entries dropped; a `TickHandle` from `cancellableTick()` is a legal member (batch issues its `cmd()`).
- `sequence(...$cmds)` — run one after another, ordered (a mode request lands before the colour-dependent render that follows).
- `tick($seconds, $produce)` — fire `$produce` once after a delay.
- `cancellableTick($seconds, $produce)` — like `tick()`, but returns a `TickHandle`; `cmd()` gives the Cmd to return, `cancel()` drops the tick whether or not it is armed yet. Cancelling after it fired is a no-op.
- `windowSize()` — dispatch a `WindowSizeMsg` with the Program's current size (honours `ProgramOptions::$windowSize`).
- `every($seconds, $produce)` — fire on wall-clock multiples of `$seconds` (synchronised animations).
- `send($msg)` — dispatch a Msg right away.
- `promise($factory, timeoutSeconds: null)` — run an async closure off the loop; its resolved Msg is dispatched on settle (wraps `AsyncCmd`). With `timeoutSeconds`, a promise still pending at the deadline is rejected with a timeout error and dispatches `ExceptionMsg`.
- `worker($pool, $task)` — offload a serializable callable to a `WorkerPool` subprocess (the side door to `WorkerCmd::run()`); the result arrives as `WorkerResultMsg`, every failure path as `ExceptionMsg`. A loop-less `new WorkerPool()` binds the shared `Loop::get()` — the loop a default `Program` drives.

**Output**
- `println($text)` / `printf($fmt, ...$args)` — print above the program region (inline-mode logging without disturbing the view).
- `raw($bytes)` — drop raw bytes on the wire; the diff state is *not* invalidated (cursor-area-neutral effects; call `Renderer::reset()` if you clobber the painted region).
- `exec($command, captureOutput:, onComplete:)` — run an external program (`$EDITOR`); a string runs via the shell, an argv list does not.

**Terminal queries (the reply surfaces as a Msg)**
- `requestCursorPosition()` → `CursorPositionMsg`
- `requestForegroundColor()` → `ForegroundColorMsg` (OSC 10)
- `requestBackgroundColor()` → `BackgroundColorMsg` (OSC 11; pair with `BackgroundColorMsg::isDark()`)
- `requestCursorColor()` → `CursorColorMsg` (OSC 12)
- `requestTerminalVersion()` → `TerminalVersionMsg` (XTVERSION DCS reply)
- `requestMode($mode, $private = true)` → `ModeReportMsg` (`$private`: DEC private modes; false for ANSI)
- `requestKittyKeyboard()` → `KeyboardEnhancementsMsg`

**Clipboard / title / cwd / progress (OSC)**
- `setClipboard($text, $selection = 'c')` — OSC 52 copy (`c` clipboard, `p` X11 primary, `s` secondary).
- `readClipboard($selection = 'c')` → `ClipboardMsg` with the decoded text.
- `setWindowTitle($title, $icon = false)` — OSC 2; `$icon: true` emits OSC 0 (icon + title).
- `setWorkingDirectory($path, $host = '')` — OSC 7 (iTerm2/Terminal.app/WezTerm new-tab "same cwd").
- `setProgressBar($state, $percent = 0)` — OSC 9;4; `$percent` clamped 0–100, meaningful for Normal/Error/Warning; `ProgressBarState::Remove` clears it.

**Kitty keyboard protocol**
- `pushKittyKeyboard($flags)` — push a flag layer (REPORT_EVENT_TYPES / REPORT_ALTERNATES / REPORT_ALL_AS_ESC / REPORT_ASSOCIATED).
- `popKittyKeyboard($n = 1)` — pop `$n` flag layers.

**Screen / cursor / scroll**
- `enterAltScreen()` (`CSI ?1049h`) / `exitAltScreen()` (`CSI ?1049l`)
- `clearScreen()` — erase everything and home the cursor.
- `showCursor()` / `hideCursor()` (`CSI ?25h` / `CSI ?25l`)
- `scrollUp($n = 1)` / `scrollDown($n = 1)` — scroll the active region.

**Wire-mode toggles**
- `enableMouseCellMotion()` (button-only motion, SGR encoding) / `enableMouseAllMotion()` (every move) / `disableMouse()` (clears both; safe when nothing is active)
- `enableReportFocus()` / `disableReportFocus()` (focus-in/out reporting)
- `enableBracketedPaste()` / `disableBracketedPaste()` (bracketed paste mode)

**Default-colour overrides**
- `setForegroundColor($r, $g, $b)` / `setBackgroundColor($r, $g, $b)` — OSC 10/11; persist for the rest of the program (terminals do not auto-restore on exit). Components outside 0..255 throw a named `InvalidArgumentException` rather than widen the `rgb:` bytes.
- `resetForegroundColor()` / `resetBackgroundColor()` — OSC 110/111, back to the user's profile defaults.

Not `Cmd` factories but the remaining two rows of the cheat-sheet:
`WorkerCmd::run($pool, $task)` (offload to a worker subprocess →
`WorkerResultMsg` — the same call `Cmd::worker()` wraps) and
`new SubscribeCmd($subscriptions)` (replace the subscription set for
this cycle).

## Message catalogue

Every shipped message implements the `Msg` marker interface. The
marker itself — and the orchestration messages below — live at the
**root** namespace `SugarCraft\Core\`; terminal and event traffic lives
under `SugarCraft\Core\Msg\`. Addressed messages implement
`ComponentAddressedMsg` (also root) so a `Composite` can route by child
address. Import accordingly: `use SugarCraft\Core\Msg\KeyMsg;` for the
first group, `use SugarCraft\Core\BatchMsg;` for the second — the
`use SugarCraft\Core\Msg\BatchMsg;` spelling is a fatal error.

**Under `SugarCraft\Core\Msg\`:**

| Group | Classes |
|---|---|
| Keyboard | `KeyMsg`, `KeyPressMsg`, `KeyReleaseMsg`, `KeyRepeatMsg`, `LineFeedMsg` (a line feed byte: a plain Enter to every handler, and Ctrl+J to one that asks) |
| Mouse | `MouseMsg`, `MouseClickMsg`, `MouseReleaseMsg`, `MouseMotionMsg`, `MouseWheelMsg` |
| Paste | `PasteMsg`, `PasteStartMsg`, `PasteEndMsg` |
| Lifecycle | `QuitMsg`, `SuspendMsg`, `ResumeMsg`, `InterruptMsg` |
| Terminal | `WindowSizeMsg` (`$cols`/`$rows`), `CursorPositionMsg`, `BackgroundColorMsg`, `ForegroundColorMsg`, `CursorColorMsg`, `ColorProfileMsg`, `TerminalVersionMsg`, `ModeReportMsg`, `KeyboardEnhancementsMsg`, `ClipboardMsg` |
| Focus | `FocusGainedMsg`, `BlurMsg` — with `CSI ?1004h` enabled the reader emits these two on ESC `[I` (focus in) and ESC `[O` (focus out). `FocusLostMsg` exists and shares `BlurMsg`'s docblock, but it has no sugar-core producer — a handler coded to `instanceof FocusLostMsg` never fires from live input, so check `BlurMsg` |
| Screen stack | `ScreenStackPushedMsg`, `ScreenStackPoppedMsg` |
| Async | `ExceptionMsg`, `ExecMsg`, `EnvMsg`, `SubscriptionsMsg`, `WorkerResultMsg` |

**At the root namespace `SugarCraft\Core\`** (no `Msg\` path segment):

| Group | Classes |
|---|---|
| Output / sequencing | `PrintMsg`, `RawMsg` (stdout side-channel: the Program intercepts it and writes the bytes verbatim without disturbing the renderer's diff state), `BatchMsg`, `SequenceMsg` |
| Composition | `AddComponentMsg`, `RemoveComponentMsg` — both implement `ComponentAddressedMsg` |
| Internal requests | `TickRequest` (`@internal` request shape — no BC promise, do not construct in user code), `ExecRequest` (the `Cmd::exec` request the Program intercepts) |

## Tutorial — building a shopping list

Every SugarCraft program is three things: a **Model** (the state), an
**update** (state transitions), and a **view** (a string). Here's a
shopping list that walks through all three.

```php
use SugarCraft\Core\{Cmd, KeyType, Model, Msg, Program, Subscriptions};
use SugarCraft\Core\Msg\KeyMsg;

final class ShoppingList implements Model
{
    /** @param list<string> $items @param array<int,bool> $bought */
    public function __construct(
        public readonly array $items,
        public readonly array $bought = [],
        public readonly int $cursor = 0,
    ) {}

    // 1. init() runs once at startup. Return a Cmd or null.
    public function init(): ?\Closure { return null; }

    // 2. update() takes a Msg and returns [newModel, ?Cmd].
    public function update(Msg $msg): array
    {
        if (!$msg instanceof KeyMsg) {
            return [$this, null];
        }
        return match (true) {
            $msg->type === KeyType::Char && $msg->rune === 'q'
                => [$this, Cmd::quit()],
            $msg->type === KeyType::Up
                => [new self($this->items, $this->bought, max(0, $this->cursor - 1)), null],
            $msg->type === KeyType::Down
                => [new self($this->items, $this->bought, min(count($this->items) - 1, $this->cursor + 1)), null],
            $msg->type === KeyType::Space => [
                new self(
                    $this->items,
                    [...$this->bought, $this->cursor => !($this->bought[$this->cursor] ?? false)],
                    $this->cursor,
                ),
                null,
            ],
            default => [$this, null],
        };
    }

    // 3. view() renders the current state. Pure function — no side effects.
    public function view(): string
    {
        $lines = ["Shopping list:\n"];
        foreach ($this->items as $i => $name) {
            $cursor = $i === $this->cursor ? '>' : ' ';
            $check  = ($this->bought[$i] ?? false) ? '[x]' : '[ ]';
            $lines[] = "  $cursor $check $name";
        }
        $lines[] = "\n(↑/↓ to move, space to toggle, q to quit)";
        return implode("\n", $lines);
    }

    public function subscriptions(): ?Subscriptions { return null; }
}

(new Program(new ShoppingList(['eggs', 'milk', 'bread', 'candy'])))->run();
```

## Debugging tips

An uncaught exception thrown from `update()` or `view()` reaches the
program's exception handler (default: rethrow), which means a raw PHP
stack trace with local paths lands on the recovered screen — informative
for the developer, alarming for the user. Install `withExceptionHandler()`
if you want to log it and resume (or show a friendlier frame) instead.

Other gotchas:

- **Don't return `null` from `Model::view()`.** The contract is
  `string|View` — null fails the return type. Return `''` for an empty
  frame. (In a `View`, a null optional field means "unchanged from the
  last frame", never "clear it".)
- **Don't block the main thread** in `update()` or `view()` — the
  runtime won't pump frames while you're sleeping. Long work goes
  in a Cmd that emits a Msg when it finishes.
- **Test the Model in isolation.** Drive `update()` with scripted
  Msgs in PHPUnit; the runtime is irrelevant for state-machine
  testing. (See `sugar-core/tests/ProgramTest.php` for the pattern.)
- **Keep `view()` deterministic.** The line-diff (and especially the
  cell-diff, `cellDiffRenderer: true`) renderer skips unchanged rows
  only when the frame is byte-stable — randomised or time-dependent
  output defeats the diff and repaints everything every frame.

## Program helpers

### withLogger

Inject a PSR-3-shaped logger to receive runtime lifecycle events.
The default is the library's own `SugarCraft\Core\Util\NullLogger` (a
silent sink — sugar-core does not depend on `psr/log`); any object
exposing `info()` / `error()` / `warning()` is accepted, and missing
methods are skipped:

```php
use SugarCraft\Core\Program;
use SugarCraft\Core\Util\NullLogger;

$program = (new Program(new Counter()))
    ->withLogger(new NullLogger());   // immutable — returns new instance
```

### withExceptionHandler

Register a callable that fires when an uncaught exception escapes `update()` or `view()`. It also receives whether the failure is a rejected `AsyncCmd` promise, and the message whose `update()` threw (null for any other failure). Default re-throws:

```php
use SugarCraft\Core\Program;

$program = (new Program(new Counter()))
    ->withExceptionHandler(fn (\Throwable $t) => error_log($t->getMessage()));
```

### withFrameDiffHook

Register a per-frame diff hook: a read-only observer that runs after every frame the renderer paints. It receives the body the previous frame painted and the body this frame painted. The previous body is `null` before the first paint and after a reset such as `forceRepaint()`. Both bodies are the ones after image markers are resolved, which is what the text renderer diffed. Equal bodies mean the text grid did not change. The body does not include the cursor or the image layer, so a cursor move, or an image whose pixels change behind an unchanged marker, can alter the screen while the bodies stay equal. The hook is not called in headless mode (`withoutRenderer`). A throw goes to the exception handler. Do not write to the terminal from the hook.

```php
use SugarCraft\Core\Program;

$program = (new Program(new Counter()))
    ->withFrameDiffHook(function (?string $previous, string $current): void {
        if ($previous !== $current) {
            // the screen changed this frame
        }
    });
```

### lastFrameDuration and lastLoopLag

`lastFrameDuration()` is the seconds the most recent frame took, `view()` plus
the paint. `lastLoopLag()` is how late the most recent frame timer fired: other
work holding the event loop, such as a long `update()` or a blocking callback.
Read together they tell a slow view apart from a busy loop. Both are 0.0 before
the first frame:

```php
use SugarCraft\Core\Program;

$program = new Program(new Counter());
$program->run();
echo $program->lastFrameDuration();  // 0.0 before first render, >0 after
echo $program->lastLoopLag();        // 0.0 until a frame timer fires
echo $program->lastViewDuration();   // the view() share of the last frame
echo $program->renderedFrames();     // frames finished so far
var_dump($program->lastBlockingWork()); // ['kind' => 'update', 'label' => 'KeyMsg', 'seconds' => …] or null
```

`lastBlockingWork()` names the slowest `update()` (by the message's short class
name) or Cmd (by the short name of the class whose code built it) that ran
between the two frame timers before the last one fired, so a reader of a high
`lastLoopLag()` can say what held the loop.

A frame slower than half the frame interval paces the next one: it waits at
least `Program::FRAME_BACKOFF_FACTOR` (1.0) times the slow frame's duration
after it ends, capped at `Program::FRAME_BACKOFF_CAP_SECONDS` (0.25 s), so input,
timers and queued messages get loop time between paints without a lone slow
frame freezing the screen for as long again. The cap answers the spike, not a
slow run: when two finished frames in a row each outlast the cap itself the
backoff keeps its full proportional share. A frame between the interval and the
cap is already fully backed off, so a typing frame of a few tens of
milliseconds just before a spike leaves that spike capped. A 3 s view that only ever held 0.25 s
back would leave the loop about ninety-two percent busy while it updated every
other frame, and the backlog would grow faster than it drains — the exact shape
the backoff exists to prevent. Faster views keep the configured framerate.

## ProgressReporter

The `ProgressReporter` interface reports ongoing operation progress. It is
a shared vocabulary shipped by the foundation; as of today no monorepo
package consumes it — apps (or future library releases) adopt it directly:

```php
use SugarCraft\Core\ProgressReporter;

// The interface ships with the lib — consumer code type-hints it and
// calls the one contract method, report($current, $total, $label),
// where $current is a 0-based step index and $label is optional.
function report_stage(ProgressReporter $reporter, int $done, int $total): void
{
    $reporter->report($done, $total, 'downloading');
}
```

Default implementations:

```php
use SugarCraft\Core\Progress\CallbackProgressReporter;
use SugarCraft\Core\Progress\SilentProgressReporter;

// Callback — fires a closure with ($current, $total, $label)
$reporter = CallbackProgressReporter::new(
    fn (int $current, int $total, ?string $label) => printf("%d/%d %s\n", $current, $total, $label ?? '')
);
$reporter->report(3, 10, 'downloading');

// Silent — no-op (assertable via spy in tests)
$reporter = new SilentProgressReporter();
```

## UndoActionType

Typed enum for apps that want structured undo routing instead of
string-prefix detection (`str_starts_with($desc, 'delete ')` patterns):

```php
use SugarCraft\Core\Undo\UndoActionType;
use SugarCraft\Core\Undo\UndoAction;

// Both ship with the lib: UndoActionType is a string enum with the
// cases Delete, Move, Rename, Copy, Insert, Modify and Custom, and
// UndoAction is the readonly value object pairing a type with its
// payload and display label.

$action = UndoAction::new(UndoActionType::Delete, ['path' => '/tmp/foo'], 'delete foo');
echo $action->type->value;   // 'delete'
echo $action->label;          // 'delete foo'
```

## UndoStack, ArmedAction, Interpolate, PathJail

Four small primitives for the undo, confirmation, config-expansion and
containment logic that the monorepo's apps currently carry copies of.

```php
use SugarCraft\Core\Undo\UndoStack;
use SugarCraft\Core\Undo\ArmedAction;
use SugarCraft\Core\Config\Interpolate;
use SugarCraft\Core\Util\PathJail;

// Immutable undo/redo history. push() clears redo; the oldest entries drop at the limit.
$stack = UndoStack::new(limit: 50)->push($action);
['entry' => $undone, 'stack' => $stack] = $stack->undo();

// A destructive action waiting for one keystroke. `y` confirms, and so does
// the locale's affirmative word; anything else cancels.
$armed = ArmedAction::new('delete', 'Delete 2 files?', ['paths' => $paths], localeAffirmative: 'j');
$armed->confirms($key);

// ${VAR} and ${VAR:-default} inside a config value. Pass a lookup to avoid the environment.
Interpolate::expand('https://${HOST:-localhost}/mcp');

// Containment. resolve() refuses a dangling leaf and an empty path. resolveForCreate()
// also refuses a `..` that follows a symlink and every new path on Windows, and
// resolveDir() never accepts a missing path. The PathJail class docblock lists
// every refusal per method. Pass an overflow hook to resolve() to admit paths
// outside the root that the application vouches for.
PathJail::resolve($root, 'notes/today.md');        // ?string
PathJail::resolveForCreate($root, 'new/dir/x.md'); // ?string
```

## Atomic durable JSON files (`Util\AtomicJsonFile`)

Usage: `AtomicJsonFile::new($file)->write($data)` serialises to a temp inode,
`fsync`s, then `rename()`s, so a reader never sees a half-written file;
concurrent processes serialise on an exclusive `flock()` held on the hidden
`.<basename>.lock` sidecar beside the target (see the Operator notes below).
The pattern exists for sibling libs that persist token and history stores
across processes. Not to be confused with `Util\Semaphore` (in-process
promise permits) — the two share no code. The temp inode's mode is
umask-derived, not a fixed `0600`: the temp file inherits the process umask
(for example 0644 at umask 022, 0664 at 002, 0666 at 000, and 0600 only
under a protective 077). Token/history stores must opt in with
`withPermissions(0600)`, which chmods the temp inode before the first
payload byte so the published file is private from birth. The factory is
`AtomicJsonFile::new(string $path, ?string $baseDir = null)`; `path()` is a
zero-argument instance getter.

Operator notes:

- **Stale `.lock` sidecar.** The lock lives in a hidden dot-sidecar beside
  the file — `<dirname>/.<basename>.lock` (`state.json` →
  `.state.json.lock`). If a process
  is `SIGKILL`ed while holding it, the sidecar can outlive its flock lease;
  on a multi-uid host the residue may even belong to another user, and
  every later write fails until an operator removes the stale `.lock`
  (the flock itself auto-releases when the owning process is gone — the
  unlink is purely cosmetic hygiene, safe to `rm` when `flock -n` proves
  nobody holds it).
- **Publish permissions.** Resulting file modes derive from the process
  umask (opt-in `withPermissions()` tightens them explicitly); a
  world-readable umask publishes world-readable state files.

## Renamed packages

When a package in this monorepo is renamed, apps should keep working for users who still set old env vars or have data in old directories. Two shims in `SugarCraft\Core\Util` cover that:

- `LegacyEnv::import(['SUGARCRUSH_' => 'CANDY_CODE_'])` <!-- @rename-keep --> — copies every env var set under a pre-rename prefix onto the new prefix, never overwriting a var the user already set under the new name, and returns the imported old names (sorted) so the app can print a deprecation notice. Call it at the very top of `bin/<app>`, right after the autoloader.
- `LegacyPaths::migrate($oldDir, $newDir)` — one-time atomic move of a pre-rename data/config directory (parents created 0700); returns a human-readable notice, and never merges when the new path already exists.

Every line that spells an old name must carry the `@rename-keep` marker, or the monorepo's `tools/check-rename-residue.php` (repo root, not this lib) will flag it.

## Testing

```sh
cd sugar-core && composer install && vendor/bin/phpunit
```

## Credits & inspiration

Port lineage where cited: the `Mirrors charmbracelet/...` docblocks in `src/` are
checkable fidelity contracts — where the implementation diverges on purpose, the
divergence is stated next to its cite — while everything no cite claims is native
PHP design, and `docs/MATCHUPS.md` tabulates the lib-level mapping. Read the
cites as the contract: no cite, no fidelity promise.


<img src=".assets/icon.png" alt="sugar-readline" width="160" align="right">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-readline)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-readline)
[![Packagist Channel](https://img.shields.io/badge/packagist-dev--master-blue)](https://packagist.org/packages/sugarcraft/sugar-readline)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarReadline

sugar-readline — an interactive line-editing prompt library for terminal UIs on PHP 8.3+.

Status: the full surface is covered by the test suite and runnable examples, and
`Readline::interactive()` has since 2026-11 carried the raw-mode ritual a host needs — what remains
before a 🟢 readiness badge is a real in-repo consumer; the docs/MATCHUPS.md row (🟡) records the
open G5 adoption call.

## Features

- **TextPrompt** — single-line input with validation, autocomplete, hidden/password mode, char limit, default value, placeholder hint, history navigation, and an optional display-width viewport
- **SelectionPrompt** — filtered list with type-to-filter, cursor navigation and pagination
- **MultiSelectPrompt** — filtered multi-choice with min/max enforcement and FIFO rollover at the cap
- **Dynamic choice lists** — `withChoices($choices, $preserveCursor = true)` on both list prompts replaces the options at runtime and re-applies the active filter; `$preserveCursor` decides whether the cursor stays put (clamped to what survives) or homes to the start
- **ConfirmationPrompt** — Yes/No with customizable labels (`withConfirmLabel()` / `withCancelLabel()`): choose with arrows/Tab/Space or pick directly with `y`/`n` (one keystroke to set), commit with Enter
- **TextareaPrompt** — multi-line text input with line/column cursor and optional max-line cap; Enter submits and Shift+Enter, Alt+Enter or Ctrl+J break lines
- **Immutable state** — every input-handling method returns a new instance and `view()` returns the ANSI string; the answer rides a per-shape accessor (`value()`/`selectedValue()`/`selectedValues()`/`result()`), and the `Readline` pump owns all terminal writes
- **Vim keybindings** — `ViMode` (Insert/Normal, plus a motion-only Visual scaffold) maps keys through `VimKeyHandler` in `sugar-forms` — shared with the sugar-forms widgets — with text objects (`ci"`, `di(`, `da{`, `yiw`) and a working unnamed register (`x`/`dd`/`yy`/text-object yanks feed `p`)
- **NO_COLOR respected** — when the `NO_COLOR` environment variable is set to a non-empty value, every decoration (color and style alike) falls away and prompts print as plain text; the caret is the one surface whose state is style-only (a reverse-video cell), so it strips to an invisible space and `withCursorStyle()` cannot recover it (`Ansi::wrap` short-circuits on `NO_COLOR` first), while glyph-only surfaces — the `❯` list cursor, the `◉`/`○` marks, the `[Yes]`/`[No]` brackets, the mask runs — stay operable because they are characters, not decoration
- **Translated chrome** — filter bar, page footer, Yes/No, the search indicator and the default validation message ride a `lang/` catalog (namespace `readline`); your labels, choices and validator messages stay opaque (see Internationalization)
- **Capability gating** — the pump probes the terminal before it speaks: dumb or unrecognized surfaces get plain-text frames with no private-mode pushes, a Windows console with no `TERM` at all is judged by its host's own environment before it is demoted, and non-TTY sinks keep escape frames because they *are* the recording (full discipline under Terminal mode)

### Upstream parity notes (2026-12-21)

- **Non-templated view.** promptkit renders each prompt through a
  host-replaceable Go `text/template` (`Template`/`ResultTemplate`); here
  frame composition is deliberately fixed — hosts restyle through the
  `Styles` slots and relabel through the `lang/` catalog, but cannot
  rearrange the frame. This is a deliberate simplification, not an
  oversight: `view()` is stateless and the goldens are byte-pinned, so a
  fixed chrome is what keeps them honest. It mirrors, in the opposite
  direction, how the vi/emacs modes record their beyond-upstream additions
  (`src/Mode/ViMode.php`, `src/Mode/EmacsMode.php`).
- **No per-rune input filter — upstream either.** The parity hypothesis
  that promptkit offers a per-rune keystroke filter (a `SetFilter`
  equivalent, so unwanted characters never enter the buffer) was checked
  against the antecedent's source on 2026-12-21 and is false: textinput
  exposes no rune filter, and submit-time validation is its only rejection
  layer — exactly as here. There is no divergence to close; the validator
  stays the semantic layer. A digits-only host wraps `handleChar()` itself
  today; an opt-in `withRuneFilter` (applied in `handleChar` AND
  `insertPastedText`, paste running the same law, with pins) would be a
  beyond-upstream feature and needs its own funded step.

## Install

```bash
composer require sugarcraft/sugar-readline:dev-master
```

No tagged release exists yet, so `dev-master` is the only resolvable
constraint — the versionless form fails Packagist's default stability
filter. Working from a checkout of this library? Run `composer install`
inside `sugar-readline/` before executing the `examples/` scripts; they
boot from `vendor/autoload.php`. The three demos: `examples/basic.php`
(scripted walkthrough of every prompt form, pipe-safe),
`examples/multi-select.php` (multi-choice with min/max enforcement) and
`examples/interactive.php` (a live TTY loop through `Readline::interactive()`).

## Quick start

Each prompt is a pure state machine: feed it key characters and it returns a
new prompt. `Readline` is the terminal loop that does the feeding — it reads
keypresses through `sugar-input`'s `InputDriver`, repaints the prompt's
`view()` after every change, and returns a typed `ReadlineResult` once the prompt
is submitted or aborted: `submitted`, `aborted`, `stopped` (the one-shot `stop()`
latch), `value` (the answer) and `prompt` (the final state machine). `run()`
and `interactive()` share one output polarity: omitting the output argument
paints to STDOUT, pass your own stream handle to paint elsewhere, or an
explicit `null` to advance state without writing anything (the headless shape
the tests use). Each `run()`
starts its repaint series from row 0 of the display — never write to the output
stream while a run is in flight; between `run()`s you own the lines freely.
On a live
terminal, reach for `Readline::interactive()` instead of `run()`: it wraps
the loop with the raw-mode flip and restore the key chords need (see
"Terminal mode" below).

```php
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;

$result = Readline::interactive(TextPrompt::new('Enter your name: '));

if ($result->submitted) {
    echo $result->value . "\n";
}
```

You can also drive the state machine directly without a terminal — the shape
the tests use:

```php
$prompt = TextPrompt::new('> ');
$prompt = $prompt->handleChar('h')->handleChar('i');
$prompt = $prompt->handleKey(\SugarCraft\Readline\Key::Enter);
$prompt->value();  // 'hi'
```

That direct shape is also the screen-reader- and CI-friendly path: prompts
never emit cursor escapes themselves — only `Readline`'s repaint loop does —
so a host that feeds keys and renders `view()` through its own output channel
gets identical state without the cursor traffic.

### Text prompt

```php
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;

$result = Readline::fromStdin()->run(
    TextPrompt::new('Enter your name: ')
        ->withDefault('Anonymous')
        ->withCompletions(['Alice', 'Bob', 'Carol']),
    STDOUT
);
echo $result->value;  // 'Alice' after typing + Tab + Enter
```

The remaining prompt surface is all fluent — every setter returns a new
instance:

- `withValidator(callable)` gates `submit()` on a rule that can say why.
  Return `true` (or any truthy non-string) to accept; return a non-empty
  string to reject and paint **that string** as the error row (sanitized,
  cell-clipped to the display width); return `false`, `''` or `null` to
  reject with the default `Invalid input`. Rejection still never travels by
  throwing — but a throwing validator is now caught: its exception is
  contained as a default-message rejection instead of escaping `submit()`,
  `handleKey()` and `run()`.
- `withCharLimit(int)` caps the buffer. Limit and default are
  order-independent: whichever of `withDefault()` and `withCharLimit()`
  runs last enforces the clamp (`withMaxLines()` behaves the same way on
  the textarea).
- `withPlaceholder(string)` paints a dim hint on the caret row while the
  buffer is empty (promptkit parity): typing hides it, clear-to-empty
  re-shows it, and it never enters `value()`, the char-limit clamp, the
  completion prefix or an undo frame. Unlike the autosuggest and
  completion echoes, a hidden prompt still paints it — the hint is host
  wording, not buffered input, and a password field is exactly where an
  expected-format hint belongs.
- `withHidden()` masks input (for secrets) and disables history pushes and
  completion echoes. The masked frame renders one glyph per typed character
  (`*` by default; `withMask()` or the setter's nullable `$mask` argument
  changes the glyph — toggling hidden off keeps the configured glyph), so
  assistive output perceives the length of what is typed but never its
  content. When even a growing mask run is unwanted, drive the prompt
  through the pure state-machine API and render whatever subset you choose.
- `withAutoSuggest(bool)` proposes the most recent matching history entry as
  a dim row under the prompt. It is on by default whenever history is
  attached — the setter's practical use is turning it off — and the proposal
  scans up to `AUTOSUGGEST_SCAN_WINDOW` (200) most-recent entries on each
  repaint.
- `withUndoManager(manager)` attaches an `UndoManager`: an immutable bounded
  (512-state) snapshot stack fed automatically as you type and edit, driven
  by Ctrl+Z/Ctrl+Y (or vi `u` in normal mode).

### Selection prompt

Type to filter the list as you go; Backspace edits the filter and Ctrl+U
clears it. Space acts on the row under the cursor: in SelectionPrompt it is
a second Enter, submitting the row under the cursor; in MultiSelectPrompt
it toggles the mark.
Space never joins the filter — it is a bound key, so a filter containing a
space is unreachable and typing one acts on the row under the cursor
instead. While the filter matches nothing, the list renders `(no matches)`
and Enter/Space are refused until Backspace restores a match:

The same gesture answers to the mouse: clicking a painted row acts on that
row — the mouse form of Space. A pump-driven host opts the routing in with
`withMouseFrameTop()` (the absolute row where the frame starts; without it
the pump keeps its handler-only behavior); a host composing its own frame
calls `handleMouseRow()` with the frame-relative row directly, and the wheel
steps the cursor through `handleMouseScroll()`. Rows publish a
`readline:row:<ordinal>` zone id via `rowZoneId()` for hit-test layers —
ids only; sentinel bytes belong to the composition step.

```php
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\SelectionPrompt;

$result = Readline::fromStdin()->run(
    SelectionPrompt::new('Choose a fruit:', ['Apple', 'Banana', 'Cherry', 'Date']),
    STDOUT
);
echo $result->value;      // 'Banana' after typing 'an' + Enter
```

### Multi-select prompt

```php
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\MultiSelectPrompt;

$result = Readline::fromStdin()->run(
    MultiSelectPrompt::new('Pick:', ['A', 'B', 'C'])
        ->withMinSelections(1),
    STDOUT
);
print_r($result->value);  // ['A', 'B'] after Space + navigation + Enter
```

`withChoices()` resets the marks: they are indexed by the old choice list,
so a swapped-in set starts unmarked.

### Textarea prompt

```php
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextareaPrompt;

$result = Readline::fromStdin()->run(
    TextareaPrompt::new('Describe:')->withMaxLines(5),
    STDOUT
);
print_r($result->prompt->lines());  // edited multi-line text
```

`TextareaPrompt::new()` takes only the label — a textarea has no choices.
Keyboard contract: **Enter submits**, **Shift+Enter**, **Alt+Enter** and
**Ctrl+J** insert a new line, **Ctrl+U** kills the text before the cursor
on the current line only, Up/Down move between lines, Escape/Ctrl+C abort.
The pump negotiates
modified-key reporting for the life of the prompt — the kitty keyboard
protocol's disambiguate flag, pushed on start and popped on teardown, TTY
output only — so terminals that honor it deliver the break chords as distinct
frames. Where the terminal ignores the push, or the output is not a TTY,
Shift+Enter and Ctrl+J degrade to bare 0x0A/0x0D — indistinguishable from
Enter — and submit. When a `maxLines` cap is reached, further line breaks are
refused with the max-lines notice — not in silence — and the text accumulates
on the line under the cursor.

### Confirmation prompt

```php
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\ConfirmationPrompt;

$result = Readline::fromStdin()->run(
    ConfirmationPrompt::new('Delete file?'),
    STDOUT
);
echo $result->value ? 'yes' : 'no';  // 'yes' or 'no'
```

`run()` resolves the Yes/No answer into `$result->value` through the prompt's
`result()` accessor: the example prints `yes` for a committed Yes, `no` for a
No or an abort. Undecided is not No — `result()` returns `null` until the run
reaches a terminal state.

`ConfirmationPrompt::withHint(string)` paints a hint row (e.g. "Press
Enter to confirm") under the Yes/No choice.
`ConfirmationPrompt::withAutoSubmit(bool $on = true)` is the immediate-answer
opt-in: when armed, a `y` or `n` press selects and submits in one keystroke
(the gum reflex), while arrows and the Space/Tab toggle remain browse-only.
The feature defaults off, so the Enter-to-commit contract above is shipped
behavior.

### Custom key handlers

`onKey()` registers additional handlers; it **adds** to the keymap rather
than replacing it, and registering the same key twice keeps the latest
handler for that key. `ctrl_c` still aborts the prompt itself.

A handler announces through `printAbove()`, never a bare `echo` or `print`.
The pump remembers how many rows its last frame painted and climbs that many
rows to redraw, so a raw write from a handler — which lands *below* the frame
— is overwritten by the next repaint, one row lower than it started.
`printAbove()` writes the notice above the frame and repaints the frame
underneath, so the notice stays legible. It clamps the bookkeeping of the
running object, so handlers reach that object through a by-reference holder:
the fluent chain hands back a clone at every step, and only the instance
handed to `run()` is live.

```php
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;

$live = null;
$readline = Readline::fromStdin()
    ->onKey('ctrl_c', fn($event) => $live->printAbove("aborted"))
    ->onKey('ctrl_u', fn($event) => $live->printAbove("cleared"));
$live = $readline;

$result = $readline->run(TextPrompt::new('> '), STDOUT);

echo $result->value;
```

`onMouse()`, `onFocus()` and `onPaste()` register the same way for mouse
reporting, focus in/out, and bracketed paste. The bracketed-paste enable is
gated on the **output** stream being a tty, so a program with piped stdin
behind a tty stdout may still receive pastes as raw bytes. On the genuine
bracketed path — a `PasteEvent` framed by `ESC[200~` / `ESC[201~` — the
content is inserted as **literal text**: `TextPrompt` and `TextareaPrompt`
expose `insertPastedText(string)`, which strips every control byte except
TAB before inserting — the textarea additionally keeps LF and honors
embedded newlines as line breaks — so a bracketed paste payload can
neither forge a submit nor replay editor commands. A raw-fallback delivery has no
such framing: its bytes take the ordinary key path as they arrive, so a
pasted CR or LF submits exactly as if it had been typed. TAB survives on
**both** surfaces, so a host relying on the strip to vet a secret or URL
field must still reject tabs itself.

### Terminal classification

Escape traffic is gated, not assumed. Before `run()` pushes a DEC private
mode or paints a cursor-up frame, the output sink is classified, and only a
sink that can act on CSIs gets them:

1. **`TERM=dumb` wins outright.** The operator's own verdict outranks every
   signal below it, so a session inside Windows Terminal with `TERM=dumb`
   still rides plain frames.
2. **No `TERM` at all — ask the console host.** Stock PHP has no `TERM` on
   Windows: conhost, Windows Terminal, `cmd` and PowerShell all leave it
   unset. A non-empty `WT_SESSION`, `ConEmuTermName` or `TERM_PROGRAM`
   attests to a real terminal, and the surface is capable. Without an
   attestation the unset `TERM` is treated as dumb.
3. **A named family is capable.** `xterm`, `screen`, `tmux`, `vt100`,
   `vt220`, `linux`, `rxvt`, `konsole`, `alacritty`, `kitty`, `foot`,
   `wezterm`, `contour`, `iterm` and `msterm` match as substrings, so the
   usual suffixed spellings (`xterm-256color`, `tmux-256color`) land on the
   capable side. Simple terminal is the exception: `st` is only two
   characters, and as a substring it trusted any `TERM` containing "st" —
   `notusethis`, `test`, `xst`. It now matches by equality or the anchored
   `st-` prefix (`st`, `st-16color`), which is the over-trust direction the
   gate exists to close.
4. **Anything else is `unknown`** — plain frames, no pushes.

`TERM=ansi` falls in that last bucket on purpose, whatever the termcap
convention implies. It denotes a baseline ECMA-48 interpreter — the
historical ANSI.SYS-style driver, and in practice `screen -T ansi`, a
misconfigured SSH `SetEnv`, or a minimal VM console — and DEC private modes
are undefined there: `ESC[?2004h` and `ESC[>1u` come back printed as
garbage on the prompt. Nothing is pushed to it, which is the same
input-safety story the paste framing above tells.

Step 2 is a `getenv` consult, never a platform test. The pump carries exactly
one platform branch — the remediation *copy* in `rawRemediation()` — and
`tests/ReadlineInteractiveTest.php` pins that the mechanism stays
`PHP_OS_FAMILY`-free, so capability is read from the environment the console
host set rather than from the OS the process happens to run on. The
behavioural arms of all of this are pinned on a real pts in
`tests/ReadlineDumbTerminalTest.php`.

### Untrusted content

Prompt material routinely derives from data the program did not author —
completion candidates from the filesystem, choices fetched over the
network, git branch names, history left by an earlier session. Every
emission choke runs that content through `Ansi::sanitize()`: C0 control
bytes and DEL are stripped (CR included; TAB and LF survive because they
have legitimate display roles), so hostile text cannot inject escape
sequences into the frame a prompt paints.

The guarantee is **display-only**. Values returned by `value()`,
`selectedValue()` / `selectedValues()` and entries pushed into history
keep their raw bytes — the library sanitizes what *it* renders, not what
it hands back. Printing a prompt's result somewhere else is the host's
responsibility: sanitize or re-encode it before you emit it.

### Long lines and repaint

`view()` returns one logical row; painting that row wider than the terminal
makes it wrap and the cursor-up repaint maths desyncs (the classic
staircase). `TextPrompt::withDisplayWidth($cells)` bounds the editable
region to a window around the cursor (clipped ends marked `…`, cell-width
aware; `0` renders the row unbounded). Only one of the width's three states can adopt: `null` (the default,
restored by `withDisplayWidth(null)`) means *not given yet* and is the only
value `run()` fills in; a positive cell count is an explicit bound and `0`
an explicit unbounded choice — neither is ever overwritten.
When adoption fires, it reads `COLUMNS` first if that carries a positive
integer (the lever a headless or CI harness pulls); failing that, and if the
output stream is a real TTY, it probes `TIOCGWINSZ` (via sugar-core `Tty`)
and adopts the terminal's own columns. `bash` leaves `COLUMNS` unset (zsh
exports it), so the TTY probe is what covers ordinary interactive use; when
neither source answers, nothing is adopted and the host may probe the size
itself (e.g. `stty size`) and pass it to `withDisplayWidth()`.
The same adoption exists vertically: the list prompts (`SelectionPrompt`,
`MultiSelectPrompt`) and `TextareaPrompt` accept `withViewportRows($rows)`
/ `viewportRows()`, and an unset state adopts the terminal's row count the
same way — `LINES` first, then the `TIOCGWINSZ` probe of the output stream.
Choices-per-page shrink to fit (label, filter bar and page footer stay
visible); the textarea windows its lines around the cursor with `…`
indicator rows. On tiny terminals (under 5 rows) the indicators are gated
off and a page floors at one choice — the frame never renders empty, but
it may exceed such a screen by a row or two; size the terminal up or pass
`withViewportRows(0)` to opt out.
Mid-session resizes follow the *adopted* bounds: when the driver yields a
sugar-input `ResizeEvent`, the fit re-runs against the new frame and the
next frame is a full repaint from a cleared display (a width or height the
caller pinned explicitly is never moved). A plain `StreamInputDriver`
reports only bytes, so it never resizes; to get live reflow your input
source must emit `ResizeEvent` (sugar-input's `SignalResizeDriver` detects
SIGWINCH but carries no key bytes, so it is a resize source to merge, not a
standalone driver).
Multi-line textarea output and wrapped labels can still exceed the window:
the bound covers the editable region and the choice list, not the label —
long labels are the host's layout responsibility, bounded width or not.

## Terminal mode (raw vs cooked)

`run()` never touches termios — the library deliberately leaves terminal
settings to the host program. `Readline::interactive()` carries the flip for
the common case, and since the 2026-12 hand-off the flip itself is
delegated to sugar-core's `Util\Tty` façade: the device state is captured
inside the backend, raw mode is applied around `run()`, and the terminal is
handed back on every exit path — the `finally` plus a shutdown backstop for
hard exits — guarded by `stream_isatty(STDIN)` so piped and CI hosts never
touch the terminal at all. On a **cooked** TTY the line discipline consumes
Enter, Backspace, and Ctrl+ combinations, so arrow keys and multi-key chords
cannot reach the prompt — which is why the quick start uses `interactive()`.
Hosts that own their loop compose the same flip through the façade:

```php
use SugarCraft\Core\Util\Tty;
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextPrompt;

$tty = stream_isatty(STDIN) ? new Tty(STDIN) : null;
$tty?->enableRawMode();
try {
    $result = Readline::fromStdin()->run(TextPrompt::new('> '), STDOUT);
} finally {
    $tty?->restore();
}
```

The `stream_isatty(STDIN)` guard is load-bearing, not ceremony: the flip
belongs on a terminal device and nowhere else. Piped or socket input (tests,
scripted drives, CI) has no line discipline to fight — bytes arrive as
written, and constructing a flip for a non-TTY would only error or, worse,
mask the EOF honesty the pump promises. The façade carries the guard inside
`enableRawMode()` as well, but hosts should keep theirs: it is what makes
the `finally` unconditional.

Raw mode flips two independent line-discipline flags, and the two chords
the prompt reclaims have two separate causes. Ctrl+C dies as SIGINT before
any restore could run because signal generation is on; raw mode clears
`ISIG`, so 0x03 arrives as an ordinary byte and the prompt aborts (an
`aborted` result, value left empty). Ctrl+S freezes output as an XOFF stop
because flow control is on; raw mode clears `IXON`, so 0x13 arrives as an
ordinary byte and reaches forward history search. `interactive()` already
carries both flips: it runs the full raw mode of sugar-core's `Tty` façade
— libc `cfmakeraw` where FFI is available, `stty raw -echo` where it is
not — and both spellings turn `ISIG` and `IXON` off. That is this
library's long-standing reading of "raw" (the old hand-rolled `-isig`
recipe did the same, and full termios raw is what the flagship TUIs run).
Sugar-core's lightweight `Util\RawMode` stty helper is a different raw
path on purpose: it clears `IXON` but deliberately keeps `ISIG` enabled,
so Ctrl+C stays a SIGINT cancel channel there.

Full raw also clears `OPOST`, so nothing expands a bare LF into CR+LF at the
device layer any more. The painter emits its own CR before every line feed
on TTY sinks, which keeps the terminal wire byte-identical to the old
cooked-ONLCR regime; non-TTY sinks (log files, capture streams) receive
exactly what the code writes, as always.

On native Windows the same façade routes to the kernel32 console backend,
so `interactive()` gets a real raw flip there too — arrows and Ctrl chords
arrive instead of being eaten by the console line discipline. There is no
stty on Windows, so when the restore does fail the notice names `stty sane`
only on a POSIX device and tells a Windows console user to restart their
shell; that phrase is a non-translatable `{cmd}` slot filled at the call site
(see Internationalization). It is the library's only platform branch, and it
is copy rather than behavior — the flip itself still carries none, and
platform routing stays the façade's job (this closes the
library's old cooked-degradation corner; hosts that need console chords *inside their own*
flip out-of-tree can still drive `Readline::run()` directly, and
`interactive()` remains the guarded example of the contract). The capability
classifier reasons the same way: it reads the console host's own environment
(`WT_SESSION`, `ConEmuTermName`, `TERM_PROGRAM`) where `TERM` is absent, so a
Windows Terminal session gets the rich path — bracketed paste and kitty
disambiguation included — with no OS test in the pump (see *Terminal
classification*).

The snapshot-and-replay detail that made the old recipe fussy — GNU `stty`
prints `-g` snapshots as dense single tokens (`-icanon`) while BSD/macOS
prints space-separated pairs (`-icanon on`) — still matters, but only
inside the stty *fallback* that sugar-pty's termios layer keeps for boxes
without FFI: the fallback sends the saved snapshot back as ONE argv token
via `proc_open` so neither spelling can be re-tokenized by a second shell,
and `sugar-pty/tests/Support/SttyTermiosRealPtyTest.php` pins the round
trip on the real device. Where FFI is available the snapshot never touches
a shell at all.

## Input driver

`Readline` accepts an optional `SugarCraft\Input\InputDriver` to control where input comes from. `new Readline()` and `Readline::fromStdin()` both open `php://stdin` themselves — with that default pump the loop also detects a true EOF (see below). For testing, inject a driver over a fixture stream:

```php
// Testing: inject a fake stream (socket pair or pipe — the driver polls
// the stream, so non-selectable php://memory is not a good fixture here)
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
fwrite($pair[1], "hello\x0d");   // \x0d = Enter
fclose($pair[1]);
$readline = new Readline(new SugarCraft\Input\Driver\StreamInputDriver($pair[0]));
$result = $readline->run(TextPrompt::new('> '));
// $result->value === 'hello'
```

An injected driver answers "no event yet" and "stream ended" with the same
`read() === null`: the `InputDriver` contract cannot distinguish them. The
loop therefore keeps idling until the prompt ends or `stop()` is called. To
finish a fixture run, close or drain the stream and arm `stop()` from your
test when it runs dry.

## Key bindings

Bindings fire from both spellings: raw control bytes off a live stream and
symbolic key names (`Key::` constants or plain strings like `'ctrl_a'`) are
normalized to one canonical language at the choke point. The `Key` class
lists the primary bindings; it is not an exhaustive enumeration of every
sequence a terminal can send.

- `Key::Left` / `Key::Right` — move cursor (text input); Ctrl+B / Ctrl+F alias them on `TextPrompt`
- `Key::Up` / `Key::Down` — navigate selection list / history / textarea line; also Ctrl+P / Ctrl+N on every text and list surface
- `Key::Home` / `Key::End` — jump within the current line / list; also Ctrl+A / Ctrl+E on every text and list surface
- `Key::Enter` — submits: the row under the cursor on SelectionPrompt, the
  highlighted answer on ConfirmationPrompt, the buffer on the text prompts.
  In the textarea, Shift+Enter, Alt+Enter and Ctrl+J break a line instead;
  those arrive as distinct chords only on terminals that honor the pump's
  kitty-protocol push, and plain Enter submits where the wire never
  distinguishes them. On single-line prompts Alt+Enter submits like Enter
  (readline's accept-line law for the chord).
- `Key::Space` — a second Enter in SelectionPrompt (submits the row under the cursor); toggles the mark in MultiSelectPrompt; toggles Yes/No in ConfirmationPrompt; inserts a literal space in text inputs
- `Key::Tab` — autocompletes on the text prompts and toggles the confirmation
  value. The first press extends the buffer to the longest common prefix;
  further presses cycle the matches. `Key::ShiftTab` walks the cycle
  backwards. On an empty buffer the first press paints a bounded preview of
  the candidates instead of committing one — press Tab again to enter the
  ring.
- `y` / `n` (any case) — set Yes/No directly in ConfirmationPrompt (Enter still commits); there the Left/Right arrows alias to the same one-keystroke Yes/No picks
- `ConfirmationPrompt::withAutoSubmit()` arms the immediate-answer reflex: y/n then **selects and submits** in one press (arrows and the Space/Tab toggle stay browse-only); off by default, so the Enter-to-commit contract above is the shipped behavior
- `Key::Backspace` / `Key::Delete` — delete characters. Ctrl+H erases
  before the cursor; both the BS 0x08 and DEL 0x7F spellings bind to
  Backspace. Ctrl+D deletes under the cursor, and on an empty buffer aborts
  (GNU `delete-char-or-eof`).
- `Key::CtrlU` / `Key::CtrlK` — delete to start / end of line; Ctrl+W deletes the previous word
- `Key::CtrlR` / `Key::CtrlS` — reverse / forward incremental history
  search. Ctrl+S needs `IXON` cleared (see *Terminal mode* above —
  `interactive()` does it): without it the discipline intercepts 0x13 as
  an XOFF stop-output request instead of opening the search, and Ctrl+Q
  (XON) unfreezes output.
- Ctrl+Z / Ctrl+Y — undo / redo the last edit run (a run of consecutive typing collapses into one undo step)
- Ctrl+L — `Readline` clears the screen and repaints the prompt
- `Key::PageUp` / `Key::PageDown` — jump the selection list by one page
- `Key::Escape` / `Key::CtrlC` — abort. Each surface keeps its exception:
  - On a real tty the Ctrl+C chord requires `ISIG` cleared (see *Terminal
    mode* above — `interactive()` does it); with signal generation still
    on, 0x03 raises SIGINT before the prompt sees it.
  - Inside an attached `EmacsMode`, Escape is the meta prefix instead
    (a second Escape cancels it); use Ctrl+C to abort there.
  - Inside an attached `ViMode`, Escape only switches submodes (insert to
    normal, visual to normal) and never aborts; Ctrl+C aborts from every
    submode, and bare `Q` additionally aborts from normal mode.
  - While a history search is active, Ctrl+C is reclaimed: it cancels back
    to the pre-search line rather than aborting.

Every `Ctrl+letter` shown has a matching `Key::` constant, `Key::CtrlA` through
`Key::CtrlZ`, and the canonical string spelling `'ctrl_a'` through `'ctrl_z'`
is what `Key::normalize()` turns a raw control byte into. Four control bytes
normalize to a named key instead: 0x08 (Ctrl+H) to `Key::Backspace`, 0x09
(Ctrl+I) to `Key::Tab`, and 0x0A and 0x0D (Ctrl+J and Ctrl+M) to `Key::Enter`.

Ctrl+[ is an ESC on every terminal and behaves as `esc`, not as Ctrl+C.

## Editing modes (Vi vs Emacs)

`TextPrompt` uses a dual-engine architecture. The prompt itself owns the
buffer, cursor, history, and rendering; an optional **mode** object attached
via `withMode()` owns the key-to-operation mapping:

```php
use SugarCraft\Readline\Mode\EmacsMode;
use SugarCraft\Readline\Mode\ViMode;

$prompt = TextPrompt::new('> ')->withMode(new EmacsMode()); // readline bindings
$prompt = TextPrompt::new('> ')->withMode(new ViMode());    // modal vi bindings
```

Every key fed to `TextPrompt::handleKey()` is delegated to the attached
`Mode\ModeInterface` implementation. Two carve-outs: while an incremental
search is active, the search consumes keys before the mode is consulted;
and a plain character the mode does not claim is inserted without going
through its `handleKey()`.

While the mode is *claiming* characters (`consumesCharacters()` — an armed
Emacs meta prefix, or Vi outside insert mode), typed characters are routed
through the mode too, so `Ctrl+W` never lands in the buffer while the prefix
waits.

The mode calls back into `handleKeyDirect()` (the mode-bypassing entry
point — using `handleKey()` would recurse) to turn a key into prompt
operations, then re-attaches itself so its own state survives the prompt's
immutable cloning.

- **`EmacsMode`** implements the classic readline chords — Ctrl+A/E (line
  start/end), Ctrl+B/F (char motion), Alt+B/F/D (word motion/delete, via the
  Escape prefix or a Kitty-style `alt_b`), Ctrl+W (delete word before),
  Ctrl+T (transpose), Ctrl+P/N (history), Ctrl+R/Ctrl+S (incremental
  search), Ctrl+K/U (kill to end/start). Ctrl+L reaches the mode as a
  no-op: screen clearing is the `Readline` pump's job. Escape arms the meta
  prefix; a second Escape cancels it. While the prefix is armed, an unbound
  key is *not* swallowed — it is dispatched as if Escape had never been typed
  (so Ctrl+C aborts, Enter submits, and plain characters insert even between
  the prefix and its binding); only bound Alt+B/F/D consume the keystroke, and
  unbound Kitty `alt_x` chords (which never armed a prefix) stay no-ops. The
  mode never aborts the prompt on its own — Escape only arms the prefix, while
  Ctrl+C still falls through to the prompt's abort binding; leave it detached
  if Escape-quit is what you want.
- **`ViMode`** is a modal state machine: it starts in insert mode, Escape
  moves to normal, and `V` opens a line-wise visual mode (a motion-only
  scaffold — selection is not yet rendered or operated on; plain `v` is
  deliberately unbound). Pending motions like `dd`/`yy`/`cc` are supported.
  In normal mode, `j`/`k` walk history, `x` cuts the char under the cursor,
  `D` cuts to end-of-line, `p` puts the unnamed register, `u` undoes the
  last edit, Enter submits the line, and space moves right. Ctrl+R and
  Ctrl+S start incremental search in every submode, insert included. On a
  hidden prompt the unnamed register never captures the secret text — the
  same posture undo frames already take. `viMode()` reports the current
  submode as the public `ViModeState` enum. Vi bindings are not hardcoded:
  normal and visual keys are mapped through sugar-forms' `VimKeyHandler`,
  which returns a `VimAction` enum case that ViMode then executes as
  TextPrompt operations. New vi bindings therefore belong in
  sugar-forms (`VimAction` + `VimKeyHandler`), not in ViMode's branching.
  In normal mode the cursor rests **on** the last character (vi semantics), so
  `$` and Escape-at-end land on — not after — the final char.

  Normal mode supports **vi text objects**: an operator (`c` change, `d`
  delete, `y` yank) followed by a scope (`i` inner / `a` around) and a
  target — quotes (`"` `'` `` ` ``), brackets (`(` `)` `b`, `[` `]`,
  `{` `}` `B`, `<` `>`), or `w` for the word under the cursor. So `ci"`
  retypes a quoted string, `da{` deletes braces and contents, `diw`/`daw`
  delete a word (aw takes the trailing space), `yi(` copies the parenthesised
  text into the unnamed register and moves the cursor to its start.
  Resolution lives in sugar-forms
  (`TextObject::resolve()` via `VimKeyHandler::handleTextObject()`):
  innermost bracket pair wins, cursor-on-delimiter counts as inside,
  quotes pair up left-to-right (a cursor before a quoted region jumps
  forward to it), and unmatched/absent delimiters are a silent no-op
  (where vim would beep).
  Escape cancels a half-typed sequence. Simplifications vs vim: `a"` does not
  absorb trailing whitespace, escaped quotes are not special, and the
  unnamed register is a single slot (no named registers, no
  linewise/charwise distinction on put). `dd`, `cc` and `yy` store the
  affected line in the register before acting; `p` pastes register contents
  as literal text after the cursor — pasted control characters never
  replay as commands.

With no mode attached, `TextPrompt` still carries the default GNU-readline
movement chords (Ctrl+A/E/B/F/P/N) plus arrows, Home/End, space,
Ctrl+U/K/W/D/H/R/S, Ctrl+Z/Ctrl+Y undo/redo, Ctrl+L screen clear (via
`Readline`), Tab completion with match cycling, and Escape/Ctrl+C abort.
Attached modes carry their own state: `mode()` returns the `ModeInterface`
object (or null), and the vi submode string sits one hop behind it at
`mode()?->viMode()` — an accessor only `ViMode` defines (`EmacsMode` has no
submodes). By default `view()` never paints that state, so the prompt
renders identically across vi submodes; pass `withModeIndicator()` to make
`view()` append a dim bottom row reading `--NORMAL--`, `--VISUAL--` or
`--INSERT--` under a `ViMode`. Hosts that want a custom status line can
still read the submode and paint it themselves.

### Incremental history search

With a history attached (`withHistory()`), Ctrl+R enters reverse
incremental search and Ctrl+S forward search, in any mode. Ctrl+S only
arrives at all on a terminal with flow control switched off: without
`IXON` cleared — `interactive()` does it — 0x13 stops the output instead
of opening the search (see *Key bindings*, Ctrl+R/Ctrl+S, for the recovery
chord). Typed characters
refine the query, repeated Ctrl+R/Ctrl+S steps through older/newer matches,
Enter accepts the match into the buffer (without submitting), and
Escape/Ctrl+G cancels back to the original line — and so does Ctrl+C while a
search is active: it cancels the search, not the prompt, and only the next
keypress can abort. The prompt renders a ``(reverse-i-search)`query': match``
indicator, switching to ``(failed reverse-i-search)`query': match`` when
nothing matches (including empty history). On a
hidden prompt the line masks query and match alike, in the same idiom.

The direction you pass is a `SearchDirection` (`Reverse` for Ctrl+R,
`Forward` for Ctrl+S) — that enum is the polarity's home, and the
`TextPrompt::SEARCH_REVERSE` / `SEARCH_FORWARD` constants are deprecated
aliases of its cases: they are the cases themselves, so an existing
comparison keeps working, and they leave with the `v2.0.0` major rather than
breaking the stable baseline mid-1.x.

## History

Prompts start with **no** history attached: navigation and Ctrl+R do nothing
until you pass a store via `withHistory()`. `InMemoryHistory` keeps entries
for the process lifetime; `FileHistory` persists them across processes.
`new FileHistory($filePath, $maxHistory, $tempDir, $deferWrites)` takes the
file to persist to, an entry cap (default: `FileHistory::DEFAULT_MAX_HISTORY`
— the shell-history norm of 1000 entries; `0` = unlimited, see the warning
below), the directory for rewrite temp files, and a flag deferring writes to
batch `flush()` (the
paragraphs below spell out the durability contract): the file is created
(or tightened, if it exists) at mode `0600`, loaded on construction, and
flushed at the latest on destruction. With `$deferWrites = true`, pushes
queue in memory until `flush()` batch-writes them — queued entries are lost
if the process dies before any flush runs (e.g. SIGKILL), so call `flush()`
at each submit if the history must survive a hard kill. Any cap — the default
or one you pass — bounds the **file** too: a bounded store keeps the file within
2x the cap, rewriting it whole (merging anything another process appended in
between) once the file has grown a whole eviction window past the cap.

**Warning:** `0` means unlimited: the append-only history file then grows
forever (the bounded read window caps a single row, not the total) and every
open re-reads the whole file. That is why the default is the shell-history
norm of 1000 entries — the unlimited shape is an explicit opt-in.

Two write-path prerequisites: every store call stages a temp file beside the
history and renames it over the target, so the history **directory** must be
writable. If it cannot host a temp file — a read-only mount, or a cross-device
boundary where the staging directory and the target live on different
filesystems — the first append throws `RuntimeException` rather than leaving a
partial file. The `$tempDir`
argument overrides where that temp file is staged (default: `dirname($path)`)
— point it inside the history's own filesystem when `/tmp` is elsewhere. A
`$tempDir` that does not exist or cannot be written is refused at construction
with `InvalidArgumentException`: PHP's `tempnam()` would otherwise silently
fall back to the system temp dir, and every swap would degrade to the
cross-filesystem copy rung described below. And
the sidecar `<path>.lock` persists by design: it is never written to (only
its inode is `flock`ed) and never unlinked, because an unlink/rename rotation
would reintroduce the very race the lock closes.

History is a trust boundary of its own: the file records what was typed, so
it can contain secrets. The constructor therefore insists on `0600` — a
pre-existing file whose mode cannot be tightened (typically foreign-owned) is
refused loudly rather than loaded and appended under someone else's
permissions. Keep the history in a private directory: `0600` protects the
**content**, not the filename listing, so the mere name of the file is
visible to anyone who can read its directory.

The bounded full rewrite makes the file self-describing: it stamps
`#sugar-readline-history/v2` as the first line. Every decoder skips the
marker, and the append paths never add one — a markerless file decodes
identically, so a store simply gains the marker at its first full rewrite.
Entries are stored one per line with backslash escapes (`\\`, `\n`, `\r`)
applied at the write choke and undone on load — a value that somehow
contains a raw newline survives a save/reload round-trip as **one** entry
instead of splitting into two. A history file written before the escaping
format existed can therefore have a literal `\n` two-character sequence
decoded into a real newline on the first load — the one decode trade-off the
escape format introduces. An **unterminated final line** — a fragment left
by a crash mid-write — is likewise not decoded as an entry: readers drop it,
and the next rewrite truncates the file back to the last terminated line. A
history path that is a **symlink** is
refused loudly at construction and again under the write lock: without the
check, an attacker-planted link turns every append (and the `0600` chmod)
against, say, `~/.bashrc`.

Dedup is stricter than the base `HistoryInterface` minimum: `FileHistory`
skips a line equal to **any** entry already retained (including ones loaded
from disk) — zsh `HIST_IGNORE_ALL_DUPS` style — while plain
`InMemoryHistory` collapses only **adjacent** duplicates (`HIST_IGNORE_DUPS`).
All writers serialize on a sidecar `<file>.lock` (`flock` exclusive, held
across read-write-rename), so two processes pushing at once never lose an
entry, and a write that cannot happen throws rather than dropping the line.

**Note:** that throw guarantee covers `push()` and explicit `flush()` calls
only. The automatic flush in `__destruct` cannot throw usefully: it degrades
to an `error_log` line, and with `deferWrites` any entries still queued are
lost at exit.

**Note:** the `0600` promise on Windows rides `icacls` — PHP's `chmod` there
maps only the read-only bit and returns true regardless. When `icacls`
cannot run, the store logs a one-time disclosure that permissions are
advisory on that host. Swap contention: when renaming over the destination
is refused — a transient AV/indexer hold on Windows, or a `tempDir` on a
different filesystem (EXDEV) — the writer retries once and then copies the
content onto the target under the still-held sidecar lock. The copy cannot
interleave with other writers, but it is not rename-atomic: a reader landing
mid-copy can briefly see a mixed old/new file.

The writers `fsync` the content bytes before releasing the lock (where PHP exposes
`fsync`), so a process death cannot leave a half-flushed tail; a crash
straddling the rename swap can roll the file back to the previous version but
never surfaces a torn line — readers drop an unterminated final line.
Reads themselves **degrade, not deny**: on a filesystem where `flock` fails
outright (NFS without lockd, some FUSE/9p/container mounts — an active
writer makes the blocking call *wait*, never fail), `load()` and the
duplicate guard's peek proceed **unlocked** with a one-time `error_log`
disclosure per store, because rename-atomic content is safe to read without
the advisory lock (at worst a stale version). Writers keep the fail-closed
contract: without a usable lock they cannot serialize, so they still throw.

Hidden prompts (`withHidden()`) never push their value: a secret stays out of
both in-memory and on-disk history, and it never enters an attached
`UndoManager` chain either. Incremental history search is the one surface
hidden mode does not suppress — Ctrl+R/Ctrl+S still open a search on a hidden
prompt with a history attached — so the search line masks the typed query
exactly like the buffer, character for character, with the same mask glyph;
what you type as a query never appears in clear text.

## Submit/abort semantics

Each prompt is a state machine with three states: pending, submitted, aborted.

- `submit()` finalizes the prompt; for `MultiSelectPrompt` it only succeeds when `canSubmit()` is true.
- `abort()` discards the prompt; `value()` / `selectedValues()` then return
  empty. Default bindings reach it through `Key::Escape` or `Key::CtrlC`
  (inside an attached `EmacsMode`, Ctrl+C — Escape is the meta prefix there).
  Two exceptions: on a live tty the Ctrl+C chord requires `ISIG` cleared
  (see *Terminal mode* above — `interactive()` does it) — with signals on,
  it is a SIGINT death, not an abort;
  and while an incremental history search is active, these keys cancel the
  search back to the original line, with abort resuming ownership on the
  next keypress.
- `isSubmitted()` / `isAborted()` report status. `currentValue()` (Confirmation) always reflects the current choice, submitted or not. `selectedValue()` (Selection) tracks the cursor while one exists, but returns `null` after an abort and whenever the filter matches no choice — with no cursor to point at, there is no value to report, submitted state or not.
- True end-of-input: when `Readline` owns the stdin pump and the stream
  reaches EOF after the decoder drains, `run()` returns a result with
  neither `submitted` nor `aborted` set, carrying the prompt's last state.
  - The pump is per-`Readline`-instance, **not** per-`run()`: calling
    `run()` again feeds the next prompt from wherever the stream stands —
    `printf 'a\nb\n' | php app.php` drives two successive prompts with `a`
    and `b`. Once EOF is seen it stays seen.
  - Injected drivers report EOF and "nothing yet" identically, so they
    cannot trigger this exit; end those loops by submitting, aborting, or
    `stop()`.
- `stop()` requests the loop exit; it lands within one idle poll interval (capped at 20 ms) **when the driver's read is non-blocking** (`min 1 time 0`, or an injected driver that returns `null` promptly). A driver blocking in `read()` is not interrupted — the stop takes effect on the first pass after it wakes.

## Internationalization

The painted chrome — filter bar, page footer, `(no matches)`, Yes/No labels,
the search indicator, the default validation message — is translated. User
content is not: labels, choices, and your validator's own rejection strings
are opaque strings; translating them is your layer's job. An `examples/`-style
host that wants localized prompts supplies them pre-localized.

- The catalog lives in `lang/en.php` (source of truth, per `LOCALES.md`)
  with the fleet's 16 sibling locales. `SugarCraft\Readline\Lang::t($key)`
  is the internal facade over the shared `SugarCraft\Core\I18n\T` registry,
  namespace `readline`.
- Lookup follows the house law: exact locale → base language (so `fr.php`
  covers `fr-ca`) → `en` → the raw key, which makes a missing translation
  surface visibly instead of rendering blank.
- Switch languages with `T::setLocale('de')` (process-wide) or per call via
  `T::t('readline.confirm.yes', [], 'ja')`. Applications re-theme any string
  with `T::overrideNamespace('readline', $dir)`.
- The two raw-mode recovery notices on STDERR ride the catalog as well
  (`tty.notice_raw_flip_failed`, `tty.notice_raw_restore_failed`). They are
  the library strings that reach the screen without being painted chrome, and
  the recorded English exemption covers the `error_log()` channels only — not
  these. The restore notice's `{cmd}` slot is call-site data, not copy: it is
  `stty sane` on a POSIX device and `restart your shell` on a Windows console,
  so a locale places the token and never re-words it.
- `'confirm.hint'` stays `[y/n]` in every locale: it names the literal keys
  you press, not a word. Chrome that carries counts (the filter bar, the page
  footer) is translated as whole sentences with named
  `{placeholder}` tokens per the `LOCALES.md` plural policy —
  `selection.matches_one`/`matches_other` are chosen at the call site and a
  translation may reorder its tokens, never rename them.
- The vi submode indicator is verbatim copy too (recorded 2026-12-21):
  `--NORMAL--`/`--VISUAL--`/`--INSERT--` name the vi ecosystem states, not
  words, and each is a fixed 10-cell string whose width the row budget is
  pinned against — the indicator row rides the shared `RowFit` clip (sr-S20),
  whose narrow-terminal test asserts `--INSER…` inside an 8-cell bound. A
  length-changing translation would desync exactly that arithmetic.
- The localized-usage story: the `examples/` pass English prompts as plain
  literals (`'Your name: '` and friends) because caller-supplied labels are the
  CORRECT layering — the host that needs a French session passes French
  labels; the library translates only its own chrome.

## API reference

<!-- api:begin -->

Every public symbol of `src/`, class by class. Behavior lives in the
sections above; this is the index. Backtick tokens are method names,
constants, or enum cases; the roster is pinned by
`tests/ReadmeApiRosterTest.php`, so a new public symbol without a row here
goes red.

### `TextPrompt` — single-line text input

| symbol | what it does |
| --- | --- |
| `__construct()` / `new()` | `(string $label)` — required, no default; the static factory mirrors upstream |
| `withDefault()` | initial buffer text; re-clamped by `withCharLimit()` whenever the later setter runs |
| `withPlaceholder()` | dim hint on the caret row while the buffer is empty; display-only — never in `value()` or the char-limit clamp |
| `withCharLimit()` | buffer cap in characters; order-independent against `withDefault()` |
| `withHidden()` | secret mode: masks rendering, never pushes history, never frames undo; optional second `?string $mask` argument sets the mask glyph as it enables |
| `withMask()` | replaces the mask glyph alone (`withHidden(false)` keeps it) |
| `withValidator()` | `callable(string): bool|string`; a string return is painted as the error row (sanitized, clipped) |
| `withCompletions()` | candidate list for Tab |
| `withCompleter()` | lazy candidate source `(string $buffer, int $cursor): list<string>`, consulted per Tab; `null` restores the static list |
| `withHistory()` | attaches a live `HistoryInterface` store — Up/Down and Ctrl+R/Ctrl+S read the same entries the caller pushes |
| `withMode()` | attaches an `EmacsMode`/`ViMode` key-mapping object |
| `withModeIndicator()` | appends a dim bottom row reading `--NORMAL--`/`--VISUAL--`/`--INSERT--` (Vi only) |
| `withUndoManager()` | attaches an undo stack; typing folds into runs, structural edits snapshot |
| `withAutoSuggest()` | inline grey suggestion from history ahead of the cursor |
| `withLabelStyle()` / `withCursorStyle()` / `withErrorStyle()` / `withCompletionStyle()` / `withDimStyle()` | SGR code or `Style` for each chrome slot (collapsed by `Styles::code()`) |
| `withDisplayWidth()` / `displayWidth()` | the width seat of `SizingInterface` |
| `withCursor()` | position the caret (clamped) |
| `cursor()` | caret index, characters |
| `handleKey()` | full dispatch through the attached mode |
| `handleKeyDirect()` | mode-bypassing entry point (what modes call back into) |
| `handleChar()` | printable-character entry (paste-safe, search-aware) |
| `insertPastedText()` | multi-character paste ingestion, control bytes refused |
| `deleteRange()` | structural delete `[start,end)`; snapshots undo |
| `value()` | current buffer text (submitted or not) |
| `submit()` / `abort()` | finalize / discard |
| `startHistorySearch()` | opens incremental search with a `SearchDirection` (a raw `int` polarity still rides, deprecated, until `v2.0.0`) |
| `isSearching()` / `searchQuery()` | search bar state |
| `suggestion()` | current autosuggest completion text |
| `error()` | last validator rejection message (or `null`) |
| `isHidden()` | secret-mode state |
| `isSubmitted()` / `isAborted()` | terminal state |
| `mode()` | the attached mode object (or `null`) |
| `view()` | the painted frame (see *Long lines and repaint*) |
| `SEARCH_REVERSE` / `SEARCH_FORWARD` | direction constants for `startHistorySearch()` — `@deprecated` aliases that ARE the `SearchDirection` cases, documented-deprecated and kept on the public surface until `v2.0.0`; name `SearchDirection::Reverse` / `SearchDirection::Forward` |
| `AUTOSUGGEST_SCAN_WINDOW` | how far back autosuggest scans history |
| `EMACS_MOVEMENT_ALIASES` | the `ctrl_b`-style alias table the movement map carries |

### `TextareaPrompt` — multi-line input

| symbol | what it does |
| --- | --- |
| `__construct()` / `new()` | `(string $label)` — required, no default |
| `withDefault()` | seeds the lines; order-independent against `withMaxLines()` |
| `withPlaceholder()` | dim hint on the caret row while the buffer is a single empty line; display-only |
| `withMaxLines()` | hard line cap; slicing on shrink, caret follows |
| `withLabelStyle()` / `withCursorStyle()` / `withDimStyle()` | chrome style slots |
| `withViewportRows()` / `viewportRows()` | windowed rows; unset adopts `LINES`/TTY |
| `withDisplayWidth()` / `displayWidth()` | the width seat |
| `handleKey()` / `handleChar()` / `insertPastedText()` | same dispatch law as `TextPrompt`; Enter submits, Shift+Enter/Alt+Enter/Ctrl+J break lines |
| `submit()` / `abort()` | finalize / discard |
| `value()` | the joined text |
| `lines()` | the line list |
| `lineCount()` | lines present |
| `cursorLine()` / `cursorCol()` | caret position |
| `isSubmitted()` / `isAborted()` | terminal state |
| `view()` | the painted frame |

### `SelectionPrompt` — one choice from a filtered list

| symbol | what it does |
| --- | --- |
| `__construct()` / `new()` | `(string $label, array<string> $choices)` — both required |
| `submit()` | commits the row under the cursor |
| `selectedValue()` | cursor-following value; `null` after abort or with an empty filter |
| `view()` | the painted frame |

### `MultiSelectPrompt` — marked subset of a list

| symbol | what it does |
| --- | --- |
| `__construct()` / `new()` | `(string $label, array<string> $choices)` — both required |
| `submit()` | commits the marked set; refuses (transient notice) when the filter matches nothing |
| `selectedValues()` | marks in list order |
| `selectionCount()` | marks held |
| `marked()` | index map of marks |
| `withMinSelections()` / `withMaxSelections()` | the selection-count bounds `canSubmit()` enforces |
| `canSubmit()` | `min`/`max` selection gate |
| `view()` | the painted frame |

### `SelectionEngine` — trait behind both list prompts

| symbol | what it does |
| --- | --- |
| `withChoices()` | replaces the choice list |
| `withFilter()` | seeds the filter string |
| `withPageSize()` | choices per page |
| `withViewportRows()` / `viewportRows()` | height seat of `SizingInterface` |
| `withDisplayWidth()` / `displayWidth()` | width seat |
| `withCursorStyle()` / `withLabelStyle()` | chrome style slots |
| `cursor()` | current row index |
| `filteredCount()` / `totalChoices()` | filter width vs whole list |
| `currentPage()` / `totalPages()` / `currentPageItems()` | pagination surface |
| `handleKey()` / `handleChar()` | filter editing + motion dispatch |
| `rowZoneId()` / `itemAtRowZoneId()` / `clickRow()` | mouse row zone contract: publish `readline:row:N` ids, resolve a hit-tested id (foreign, malformed or stale → `null`), aim the cursor (out-of-range is LOUD) |
| `handleMouseRow()` / `handleMouseScroll()` | frame-row click and wheel notch, routed to the surface's own Space delta (submit / toggle / step) |
| `ROW_ZONE_PREFIX` | the `readline:row:` zone-id vocabulary; ids only, never sentinel bytes in the painted frame |
| `abort()` | discard |
| `isSubmitted()` / `isAborted()` | terminal state |

### `ConfirmationPrompt` — Yes/No

| symbol | what it does |
| --- | --- |
| `__construct()` / `new()` | `(string $label, bool $defaultValue = false)` — the label is required; `defaultValue` seeds the initial Yes/No |
| `withConfirmLabel()` / `withCancelLabel()` | replace the Yes/No words |
| `withHint()` | the grey hint line |
| `withAutoSubmit()` | y/n answers submit in one press |
| `withLabelStyle()` / `withSelectedStyle()` | chrome style slots |
| `withDisplayWidth()` / `displayWidth()` | width seat |
| `handleKey()` | letters, arrows, Tab/Space all land here (no `handleChar` — printable keys must reach the mapping) |
| `submit()` / `abort()` | finalize / discard |
| `result()` | `?bool` — true Yes, false No, null undecided |
| `currentValue()` | live Yes/No regardless of submission |
| `isSubmitted()` / `isAborted()` | terminal state |
| `view()` | the painted frame |

### `Readline` — the driving loop

| symbol | what it does |
| --- | --- |
| `__construct()` | `(?SugarCraft\Input\InputDriver $input = null, ?callable $idleSleeper = null, $idlePollStream = null)` — inject a driver for headless use; the sleeper is the idle-backoff test seam (used only when no selectable stream is named); the stream parks the idle wait in `stream_select()` (the owned STDIN pump sets its own) |
| `fromStdin()` | the ordinary-interactive factory |
| `interactive()` | canonical recipe: guarded `Tty` raw-mode flip, run, restore; `$output` carries the same `self::PAINT_DEFAULT` polarity as `run()` — omitted paints STDOUT with a one-time notice, explicit `null` stays headless |
| `run()` | drives one prompt to submit/abort/EOF; `mixed $output = self::PAINT_DEFAULT` (omitted paints STDOUT with a one-time notice, explicit `null` stays headless); returns a `ReadlineResult` |
| `onKey()` / `onMouse()` / `onFocus()` / `onPaste()` | extra event handlers, additive, latest registration wins |
| `printAbove()` | `(string $message)` — the repaint-aware notice channel those handlers announce through: climbs to the top of the live frame, erases it, writes the sanitized notice, and repaints the frame below it, so a mid-run write never stomps the prompt |
| `withMouseFrameTop()` | absolute terminal row of the frame's top; opts the list prompts' own mouse arms into pump routing (null = handler-only, the default) |
| `stop()` | requests loop exit within one idle poll (non-blocking drivers) |
| `isStopped()` | whether a stop is pending |
| `idlePollDelayMicroseconds()` | current adaptive idle backoff |
| `__destruct()` | releases a lazily-owned stdin pump |
| `PAINT_DEFAULT` | the paint-sentinel constant |
| `CAPABLE_ENV_SIGNALS` | console hosts whose environment attests to a real terminal when `TERM` is absent (`WT_SESSION`, `ConEmuTermName`, `TERM_PROGRAM`) |
| `CAPABLE_TERM_FAMILIES` | the `TERM` families escape traffic is gated behind; `st` is matched by name elsewhere, and `ansi` is deliberately not on the list |
| `IDLE_POLL_MIN_MICROSECONDS` / `IDLE_POLL_MAX_MICROSECONDS` | the backoff bounds |
| `IDLE_WAIT_RING_SIZE` | how many most-recent idle-wait rungs the internal observation seam records (bounded ring) |

### `ReadlineResult` — typed `run()` outcome

| symbol | what it does |
| --- | --- |
| `__construct()` | the full record (hosts rarely build it; `fromPrompt()` is the ergonomic path) |
| `fromPrompt()` | `(object $prompt, bool $stopped)` — resolves `value()` / `selectedValues()` / `selectedValue()` / `result()` / null in that order |
| `submitted` / `aborted` / `stopped` | the three exits |
| `value` | the answer (resolution order above) |
| `prompt` | the final prompt object |

### `LineBuffer` — the owned line state

| symbol | what it does |
| --- | --- |
| `LineBuffer::empty()` | an empty line with the caret at home |
| `LineBuffer::of()` | `(string $text, ?int $caret = null)` — wrap a pair, caret clamped; null parks at the end |
| `LineBuffer::text()` / `::caret()` / `::length()` / `::isEmpty()` | the read surfaces (caret and length count characters, not bytes) |
| `LineBuffer::insert()` / `::insertText()` | splice at the caret and advance past the inserted characters |
| `LineBuffer::backspace()` | delete left of the caret; at home returns the same value |
| `LineBuffer::deleteUnder()` | delete the character under the caret; at end-of-line returns the same value |
| `LineBuffer::killBefore()` / `::killAfter()` | Ctrl-U / Ctrl-K: drop everything left / right of the caret |
| `LineBuffer::deleteRange()` | one atomic clamped cut, caret lands at the start; empty or inverted range returns the same value |
| `LineBuffer::caretTo()` / `::move()` | absolute / delta caret motion, clamped; an unmoved caret returns the same value |
| `LineBuffer::wordForwardTarget()` / `::wordBackwardTarget()` | where the `w` / `b` family motions land from the current state |
| `LineBuffer::killWordStart()` | the Ctrl-W cut boundary: delete `[killWordStart, caret)` to kill one word |
| `LineBuffer::wordForwardEnd()` | the Alt-D end bound of a forward word cut |
| `LineBuffer::charCount()` / `::sliceChars()` | UTF-8 character math (mbstring), the library's single home for it |
| `LineBuffer::isWordChar()` | the word law: `[a-zA-Z0-9_\p{L}]` |
| `LineBuffer::wordForwardTargetFrom()` / `::wordBackwardTargetFrom()` | pure walker forms for hosts holding text and caret loosely (modes) |

### Contracts

| symbol | what it does |
| --- | --- |
| `PromptInterface::view()` / `::handleKey()` / `::isSubmitted()` / `::isAborted()` | the four methods `run()` boundary-checks; a missing one throws by name at entry |
| `SizingInterface::displayWidth()` / `::withDisplayWidth()` | the width pair prompts may answer |
| `HistoryInterface::push()` / `::previous()` / `::next()` / `::reset()` / `::clear()` / `::entries()` / `::count()` / `::search()` | the history contract (`previous()`/`next()` bare per the accessor law) |
| `ModeInterface::handleKey()` / `::consumesCharacters()` / `::name()` | the attached-keymap contract |

### History stores

| symbol | what it does |
| --- | --- |
| `InMemoryHistory::__construct()` | `(int $maxHistory = 0)`; negative throws fail-fast |
| `InMemoryHistory::push()` | newest-first insert; adjacent-dup collapse; cap trim + cursor re-clamp |
| `InMemoryHistory::setMaxHistory()` | the live cap, mutated; negative throws |
| `InMemoryHistory::withMaxHistory()` | `@deprecated` one-line forwarder (`REMOVED-IN: 2.0.0`) |
| `InMemoryHistory::previous()` / `next()` | history walking; `getPrevious()` / `getNext()` are the deprecated spellings of the same pair |
| `InMemoryHistory::entries()` / `count()` | newest-first view |
| `InMemoryHistory::search()` | incremental search from a position in a `SearchDirection` |
| `InMemoryHistory::reset()` / `clear()` | cursor rewind / wipe |
| `FileHistory::__construct()` | `(string $filePath, int $maxHistory = self::DEFAULT_MAX_HISTORY, string $tempDir = '', bool $deferWrites = false, ?string $baseDir = null)`; refuses symlinks, un-tightenable files and a missing/unwritable `tempDir` loudly; a `baseDir` confines the path to that jail before anything is touched |
| `FileHistory::tryOpen()` | graceful-degradation entry: returns null instead of throwing when file history is unavailable |
| `FileHistory::path()` | the history file location |
| `FileHistory::droppedOversizedLines()` | rows the last load() pass dropped for exceeding `READ_CHUNK_BYTES` — surfaced, never silent |
| `FileHistory::armWriteSeamForTests()` | test seam replacing the append fast-path `fwrite`; returns the byte count to report, `null` restores the real write (mirrors the rename seam) |
| `READ_CHUNK_BYTES` | the bounded read window `load()` uses; a row that fills the window without a newline is drained whole, dropped, and counted |
| `LOCK_RETRY_DELAY_MICROSECONDS` | the beat the swap ladder waits between its rename attempt and its retry — named, so the ladder test reads one value instead of grepping a spelled digit |
| `FileHistory::push()` | persist-then-swap append |
| `FileHistory::setMaxHistory()` | live cap; shrinking commits a bounded rewrite before memory follows and mirrors the resident dedup set, so an evicted line can be re-run and re-appended |
| `FileHistory::flush()` | drains the deferred queue; throws loudly on refusal |
| `FileHistory::clear()` | file + memory + queue, atomically |
| `FileHistory::__destruct()` | auto-flush best effort; queued entries are lost at exit (README Note) |
| `FileHistory::__clone()` | clones never re-flush the original's queue |
| `FileHistory::FORMAT_HEADER` | the optional `#sugar-readline-history/v2` first line |
| `FileHistory::DEFAULT_MAX_HISTORY` | the shell-history norm (1000) the constructor caps with when the caller names none — `0` remains the explicit unlimited opt-in |
| `FileHistory::armRenameSeamForTests()` | `@internal` swap-ladder test seam |
| `FileHistory::armCopySeamForTests()` | `@internal` test seam for the ladder's copy rung; returns the byte count to report as moved, so a size-capped copy — what a full disk produces mid-copy — can be armed |
| `SearchDirection::Reverse` / `SearchDirection::Forward` | the two walk directions (`cases()`/`from()`/`tryFrom()` are the standard enum API) |
| `SearchHit::new()` | the search result pair |
| `SearchHit::index` / `::entry` | position and text of the hit |

### Modes

| symbol | what it does |
| --- | --- |
| `EmacsMode::__construct()` | default readline chord set |
| `EmacsMode::handleKey()` / `consumesCharacters()` / `name()` | the mode contract (`'emacs'`) |
| `ViMode::__construct()` | modal state machine, starts insert |
| `ViMode::handleKey()` / `consumesCharacters()` / `name()` | the mode contract (`'vi'`) |
| `ViMode::viMode()` | current submode as `ViModeState` |
| `ViMode::register()` | the unnamed register's content (secret-scrubbed on hidden prompts) |
| `ViModeState::Insert` / `Normal` / `Visual` | the public submode enum (`cases()`/`from()`/`tryFrom()` standard) |

### Support classes

| symbol | what it does |
| --- | --- |
| `Key::normalize()` | raw byte/string → canonical `'ctrl_x'`-style spelling |
| `Key` constants | `Up`, `Down`, `Left`, `Right`, `Home`, `End`, `PageUp`, `PageDown`, `Tab`, `Enter`, `ShiftTab`, `ShiftEnter`, `AltEnter`, `Backspace`, `Delete`, `Space`, `Escape`, `CtrlA`, `CtrlB`, `CtrlC`, `CtrlD`, `CtrlE`, `CtrlF`, `CtrlG`, `CtrlH`, `CtrlI`, `CtrlJ`, `CtrlK`, `CtrlL`, `CtrlM`, `CtrlN`, `CtrlO`, `CtrlP`, `CtrlQ`, `CtrlR`, `CtrlS`, `CtrlT`, `CtrlU`, `CtrlV`, `CtrlW`, `CtrlX`, `CtrlY`, `CtrlZ`, `Undo`, `Redo` — the full ctrl letter set |
| `Styles::LABEL` / `CURSOR` / `ERROR` / `COMPLETION` / `SELECTED` / `DIM` | the shared default SGR codes |
| `Styles::code()` | `Style|string` → SGR code; refuses non-collapsible styles loudly |
| `Ansi::sanitize()` | strips control bytes from host-supplied content |
| `Ansi::sanitizeForSingleLine()` | the same sweep, with LF eaten too — a pasted newline must not forge a submit in a one-line prompt |
| `Ansi::wrap()` | paints a code over text |
| `RowFit::row()` | cell-clips a segment run to a width |
| `RowFit::clip()` | single-cell clipping helper |
| `UndoManager::__construct()` | `(array $undoStack = [], array $redoStack = [])` — seed stacks, newest first; there is no cap parameter, the bound is `MAX_STATES` (512) below |
| `UndoManager::push()` | records a frame pair; coalesces typing runs |
| `UndoManager::undo()` / `redo()` | node-chain walk |
| `UndoManager::canUndo()` / `canRedo()` | stack state |
| `UndoManager::MAX_STATES` | the visible-window cap (512) |
| `UndoState::__construct()` | `@internal` cons node (`state`, `older`) |
| `Lang::NAMESPACE` / `Lang::DIR` | the i18n registration constants |

<!-- api:end -->

## Accessor deprecation (2026-10-24)

Per the house bare-accessor convention (`AGENTS.md`: *bare accessors, no `get`*), the history navigation pair `getPrevious()`/`getNext()` was renamed to its bare twins `previous()`/`next()`, and the interface moved with the whole family: `HistoryInterface` now declares only the bare pair (PHP forbids interface method bodies, so the legacy spellings could not ride the contract as default forwarders). `InMemoryHistory` — and `FileHistory` by inheritance — keep the old names as byte-identical one-line BC forwarders, each marked `@deprecated` with `REMOVED-IN: 2.0.0` in its docblock — they will be removed in sugar-readline v2.0.0.

| Namespace | Class | Deprecated | Use instead |
|-----------|-------|------------|-------------|
| `History` | `InMemoryHistory` | `getPrevious()` | `previous()` |
| `History` | `InMemoryHistory` | `getNext()` | `next()` |

Navigation is stateful (each call advances the position cursor), so `tests/AccessorDeprecationTest.php` pins the BC legs as full walks through both spellings, plus forwarder shape, an interface-contract leg, a discovery-first `src/` census, and the README table agreement. Internal call sites in `src/` were switched to the bare forms in the same commit.

## License

MIT

## Credits & inspiration

Design antecedent: [erikgeiser/promptkit](https://github.com/erikgeiser/promptkit); SugarCraft is developed as a native PHP project.

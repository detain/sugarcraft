# SugarInput

> Formerly published as `sugarcraft/candy-input` (renamed 2026-10). <!-- @rename-keep -->

Terminal escape sequence decoder for keyboard (legacy + Kitty progressive keyboard protocol + xterm modifyOtherKeys) and mouse (SGR 1006/1016, urxvt 1015, X10). Provides the `InputDriver` interface and `EscapeDecoder` implementation.

New here? Read [Quickstart](#quickstart), then [Terminal replies](#terminal-replies--drained-not-dropped) if you host a prober, and [Security](#security-decoded-content-is-untrusted) before shipping. Glossary: a *frame* is one wire sequence (`ESC [ 57352 ; 1u`), an *event* is its decoded product, a *reply* is a frame the terminal sends on its own, not in answer to your keystrokes.

## Overview

`sugar-input` is the fleet's byte-level input decoder — it decodes raw TTY bytes into structured `Event` objects that programs can switch on. It is one of two input stacks in SugarCraft: `sugar-readline`, `sugar-pty` and `sugar-table` build on it, while sugar-core's `InputReader` is the sibling path every sugar-core `Program` runs (see [Two decoders in the fleet](#two-decoders-in-the-fleet)). It handles:

- **Plain ASCII keys** — letters, digits, punctuation, control codes (the 0x7F byte **is** `Backspace` — one raw code, no escape sequence)
- **Legacy escape sequences** — F1–F24, arrow keys, Home/End/PgUp/PgDn, Insert, Delete, Tab, Enter, Escape, Backtab (`CSI Z`) — including the **modified** numbered-key family `CSI number ; modifier ~` that terminals really emit: modified forms like `3;2~` (Shift+Delete) and `21;5~` (Ctrl+F10) ship in common terminfo entries, so `3;5~` decodes as Ctrl+Delete rather than vanishing
- **Kitty keyboard protocol** — event frames `CSI code ; mods u` (the `mods` field is the spec's `1 + bitmask`, so a bare press carries `;1` — release via the legacy `0x20` flag or the spec `:event-type` sub-param; event type 2, auto-repeat, deliberately decodes as an ordinary press with `isRepeat` set). Codepoints follow the spec's private-use layout: `57344`–`57454` carry the functional keys (arrows at `57350`–`57353`, the keypad block from `57399`), and codes below `57344` in `u` frames are **text** codepoints — legacy tilde numbers like `11u` are counted drops, not F1. On release the key name gains the `Release` prefix (see [Key names](#key-names-the-complete-vocabulary))
- **xterm modifyOtherKeys** — wrapped keys `CSI 27 ; mods ; keysym ~`, so a modified key with no dedicated sequence is told apart from a plain press
- **Application keypad (DECKPAM)** — SS3 `ESC O p..y` (digits), `Ol` (decimal), `Om` (minus), `OM` (`Enter`), and `Oj`/`Ok`/`On`/`Oo` (multiply/add/separator/divide)
- **SGR mouse 1006 / 1016** — press, release, drag, and scroll (including horizontal wheel) with modifier support (`CSI < b ; x ; y M|m`); 1016 (pixels) frames carry colon sub-parameters and arrive byte-compatible with 1006 — the decoder keeps the first integer of each field, which for 1016 is a **pixel** coordinate. A stateless decoder cannot convert, so `x`/`y` are whatever the reporting mode measures; a host that enabled 1016 knows its own units. Non-numeric mouse parameters are refused, never cast to phantom origin clicks
- **urxvt mouse 1015** — `CSI b ; x ; y M` decimal reports (no `<` introducer, so it never collides with 1006)
- **X10 mouse** — `CSI M` three-byte compressed reports (mode 1000), not printable-key spam; payload bytes outside the printable 7-bit range `0x20..0x7E` are refused with one counted drop — DEL (`0x7F`) included, and likewise the UTF-8 mode-1005 coordinate extension (`≥ 0x80`), which is deliberately not modeled and would otherwise surface forged high-button clicks. A refused frame is still **consumed whole** — all three payload fields, each one byte or one complete UTF-8 codepoint per the mode-1005 law — before the decoder resyncs, so no byte of a broken report leaks as a phantom key
- **Focus events** — DECSET 1004 via `CSI I` / `CSI O`
- **Bracketed paste** — `CSI 200 ~` … `CSI 201 ~` with 1 MiB safety cap (a paste over the cap announces one truncated `PasteEvent`, then **discards** the remaining body bytes until the real terminator — see [Bracketed paste](#bracketed-paste))
- **Terminal replies** — DA1/DA2, DSR/CPR, XTWINOPS, Kitty flags, DECRPM and OSC/DCS/APC/PM strings are drained as `TerminalReplyEvent` — never buffered, never mis-parsed as keys (see below)

## Quickstart

```php
use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Input\Event\KeyEvent;
use SugarCraft\Input\Event\MouseEvent;
use SugarCraft\Input\Event\PasteEvent;
use SugarCraft\Input\Event\FocusEvent;
use SugarCraft\Input\Event\TerminalReplyEvent;

$driver = new StreamInputDriver(STDIN);

// Non-blocking read loop with an idle backoff — never a hot spin:
// read() returns null **both** when more bytes may come and when the stream
// hit EOF. isEof() tells the two apart; hasPending() says the decoder is
// holding a partial sequence.
while (!$driver->isEof()) {
    $event = $driver->read();
    if ($event === null) {
        if (!$driver->hasPending()) {
            usleep(2_000); // nothing buffered — back off before polling again
        }
        continue;
    }

    match (true) {
        $event instanceof KeyEvent  => handleKey($event),
        $event instanceof MouseEvent => handleMouse($event),
        default                     => handleOther($event), // Paste/Focus/Reply/Resize
    };
}
```

Before any of this reaches the decoder, the **host** owns the terminal modes —
see [Terminal setup is the host's duty](#terminal-setup-is-the-hosts-duty).

One termination caveat: `isEof()` means "ended *and* drained", not "ended". If
the stream stops mid-sequence, the held partial keeps `isEof()` false and the
loop above spins on `read() === null` forever. For a bounded shutdown, drain
the stranded partial with `$driver->eofDrainedPartial()` — the purpose-built
EOF hatch: after `read()` has answered null at EOF it discards the remainder as
one counted drop (visible in `droppedStrandedTailCount()`) and answers true
exactly when a partial was stranded there, idempotently, so `isEof()` answers
true. The lower-level `$driver->escapeDecoder()->reset()` clears the remainder
too, but drops it uncounted. Or exit on a grace period of EOF-idle polls.

Two failure channels to plan for: `read()` throws `RuntimeException` on a hard
`stream_select` failure — the stream cannot be polled, so decide whether your
loop treats it as fatal input loss or catches it at a supervisor boundary —
and on the POSIX leg construction throws rather than accept a stream it could
not make non-blocking, because its first read would park the loop (see
[Platforms](#platforms)).

To watch the decoder work on a scripted byte stream, run
`php examples/decode.php` — it feeds labeled frames (plain keys, legacy and
Kitty arrows, a Kitty release, modifyOtherKeys, SGR 1016 pixels, a forged
mouse frame, a DA reply, focus, a bracketed paste) and prints the decoded
events.

## Installation

```sh
composer require sugarcraft/sugar-input:@dev
```

The explicit `:@dev` is needed while the package has no tagged release and
your project's `minimum-stability` is `stable` — it resolves against the
default branch even with no tagged release. Use the plain form once a stable
tag exists.

## Requirements

- PHP `^8.3` (PHPUnit `^10.5` for the suite).
- The decoder itself is pure — no tty, no environment reads — with one
  extension it cannot dodge: Kitty text codepoints materialize through
  `mb_chr()`, so `ext-mbstring` is a hard require (declared). It models
  bytes; everything about the terminal is the host's job — see [Terminal
  setup is the host's duty](#terminal-setup-is-the-hosts-duty).
- `ext-pcntl` (+ `ext-posix` to self-signal in tests) for
  `SignalResizeDriver`; without pcntl, `arm()` returns `false` and detection
  stays off — never a silent half-start.
- No required external binary for the resize driver's dimension probes: the
  shipped ladder is ioctl-first (sugar-core's `Tty`, fork-free) and consults
  `tput` only as a last resort when the tty cannot answer at all. When nothing
  can answer, the probe fails soft and dimensions keep their last known value
  (80×24 until a real answer arrives).
- `evenement`, `react/stream` and `react/event-loop` are hard requires
  (declared): `ReactInputDriver` emits through `evenement` and reads on a
  `React\Stream\ReadableStreamInterface` — create your own stream over the
  loop (`new ReadableResourceStream(STDIN, Loop::get())`) and pass it in;
  the constructor takes no loop argument. `react/event-loop` is the loop
  that stream runs on. The sibling `sugarcraft/sugar-core` is
  hard-required too — the `Lang` facade extends `Core\I18n\Lang`.

### Platforms

POSIX is the primary platform. Windows status per driver:

- `StreamInputDriver` — supported, through two Windows-specific legs
  (neither uses `stream_select`, which reports PHP's non-socket streams
  ready with nothing readable, and neither switches the stream's blocking
  flag — the constructor's "could not make the stream non-blocking"
  refusal is POSIX-only). Both legs are pinned through the
  `StreamInputOptions` seams on any host:
  - *Console stdin* — read as INPUT_RECORDs (sugar-core's
    `WindowsConsoleInput`), never as a stream. The leg delivers keystrokes
    only when the handle carries `ENABLE_VIRTUAL_TERMINAL_INPUT` — raw mode
    as `WindowsBackend::enableRawMode()` sets it, and setting it is the
    host's duty (see
    [Terminal setup is the host's duty](#terminal-setup-is-the-hosts-duty)).
    With EVTI the console host synthesizes the xterm byte sequences a POSIX
    terminal would send. Without EVTI, printable keys still arrive as their
    `char` value, but characterless keys — arrows, function keys — arrive as
    key-down records with `char == 0`, and the reader has no vk-code
    fallback: those presses decode to **silently nothing**. No phantom key,
    no error, no EOF — the absence is the host's to observe through
    `GetConsoleMode`, the `arm()`-returns-`false` honesty idiom mirrored.
    Pinned by `testWindowsConsoleCharlessRecordsDecodeToSilentlyNothing`.
  - *Piped stdin* — read with fstat-sized reads (sugar-core's
    `WindowsPipes::readAvailable()`) that never park. A Windows pipe whose
    writer is gone keeps reading empty forever and `feof()` only answers
    honestly after a read that could block, so `isEof()` on this leg is an
    inference: once a real chunk has proved the writer existed,
    `StreamInputDriver::PIPE_SOFT_EOF_READS` (100) consecutive empty reads
    latch it — about a second at the backoff pace this contract demands,
    the grace sugar-core's `WindowsPipes::EXIT_DRAIN_GRACE_SECONDS` gives a
    drain after a child exits. A pipe that has never delivered bytes is
    idle, never EOF, and a chunk arriving after a latch revokes it — but a
    loop that already stopped on `isEof()` will not see a writer that comes
    back later than the threshold. All three halves are pinned by the
    soft-EOF tests in `StreamInputDriverTest`.
- `ReactInputDriver` — follows whatever the wrapped `react/stream` resource
  supports (the socket/stream rules of the ReactPHP layer).
- `SignalResizeDriver` — POSIX-only: resize detection rides SIGWINCH, which
  has no Windows equivalent here; `arm()` returns `false` without pcntl.

BSDs follow the POSIX leg. Note that this lib does not currently run
Windows CI legs in the monorepo matrix; the driver contracts above are the
code-side truth until it does.

## API

### EscapeDecoder

```php
$decoder = new EscapeDecoder();                                // pure decoder
$decoder = new EscapeDecoder(new EscapeDecoderOptions(enableKitty: false));  // filtered

// Decode a byte buffer — returns zero or more Events, buffers partial sequences
$events = $decoder->decode($bytes);

// Get unconsumed remainder after decode()
$remainder = $decoder->remainder();

// Resolve a held lone ESC (or a held ESC P as Alt+P) when deferTrailingEscape is on (else [])
$events = $decoder->flushDeferredEscape();

// Observability counters (zeroed by reset() except droppedStrandedTailCount(),
// which is session-stable — the EOF doors discard through that very reset())
$decoder->drainedReplyCount();       // replies surfaced as TerminalReplyEvent
$decoder->droppedUnknownCount();     // sequences consumed or refused with no event
$decoder->discardedPasteBytes();     // bytes dropped past the paste cap
$decoder->droppedStrandedTailCount(); // stranded tails dropped at an EOF door — survives reset()

// Clear every buffer, flag and counter — the documented recovery lever
$decoder->reset();
```

Feed whole reads; do **not** make a policy of feeding the decoder one byte per
`decode()` call. A byte-at-a-time stream makes every bare `ESC` resolve eagerly to the
`Escape` key under the default options (the deferred mode just holds it
forever until flushed). Real reads deliver whole frames; if your reader can
legitimately return 1 byte at a time, enable `deferTrailingEscape` and bound
it with an idle timer. `decode()`'s per-call work is linear in the chunk it
is handed — no leg re-slices the remaining stream per escape — so a giant
blob costs proportional time, never quadratic; the drivers' 8192-byte reads
are the recommended ceiling for latency, not for safety.

Feature groups toggle through `EscapeDecoderOptions` — five `public readonly`
bools (`enableKitty`, `enableFocus`, `enablePaste`, `enableMouse`,
`deferTrailingEscape`); a disabled family's frames become counted drops, so
construct the mix you want (named arguments make that a one-liner). An
existing carrier derives through the immutable `with*()` family —
`withMouse()`, `withKitty()`, `withFocus()`, `withPaste()`,
`withTrailingEscapeDeferral()` — each returning a new instance.

### Input drivers

| Driver | Reads | Notes |
|---|---|---|
| `StreamInputDriver` | any readable stream resource (e.g. `STDIN`) | Non-blocking by contract: on the POSIX leg it takes over the stream's blocking flag on construction and restores it in `__destruct` (the Windows legs never switch it — see [Platforms](#platforms)); anything that is not a resource is refused at the constructor.<br>Each `read()` pulls at most two 8192-byte chunks (a partial frame is retried once) through the internal `EscapeDecoder` and returns events one at a time in order.<br>`isEof()` distinguishes "input ended" from `read()`'s shared idle-`null`.<br>`hasPending()` reports buffered events or a partial sequence.<br>`escapeDecoder()` exposes the owned decoder for `reset()`, `flushDeferredEscape()` and the counters.<br>`eofDrainedPartial(): bool` is the EOF hatch for a partial stranded in the decoder: call it after `read()` answers null at EOF — it discards the remainder as one counted drop so `isEof()` answers true, and answers true itself exactly when a partial was stranded (idempotent). |
| `ReactInputDriver` | a `React\Stream\ReadableStreamInterface` | **pushes** events by `emit('data', Event)` — it is not an `InputDriver`. `isReadable()` follows React's contract (`true` until the stream closes, not "bytes pending"); `pause()` defers emission — already-buffered events flush on `resume()`. Incoming chunks are sliced at 8192 bytes (`MAX_CHUNK_SIZE`) with a lone-trailing-`ESC` carry law so a boundary can never split a sequence's escape byte from its params. `pipe()` forwards the **raw** byte stream, not events — the React "data" event name means one event per emit here, not per chunk. `escapeDecoder()` exposes the owned decoder. |
| `SignalResizeDriver` | `SIGWINCH` | The production producer of `ResizeEvent`. Construction is side-effect free; `arm(): bool` is opt-in: it joins a weak-map fan-out, installs the process-wide handler, enables `pcntl_async_signals()`, probes current dimensions through sugar-core's `Tty` ioctl first, fork-free, and falls back to `tput cols`/`tput lines` only when the tty cannot answer (capability names are refused before any shell-out unless they are a well-formed terminfo name, and stay quoted even after validation), and returns `false` where pcntl is absent.<br>The handler itself only sets a per-instance flag — dimension probes run lazily in `read()`, so a resize-drag storm costs one probe pair, not 2×N forks from signal context.<br>`disarm(): bool` reverses the last `arm()`: when the final armed driver leaves, the SIGWINCH disposition is handed back (see the one-disposition law below). |

One-disposition law: a process holds exactly one `SIGWINCH` handler and
`arm()` takes it. Installing your own `pcntl_signal(SIGWINCH, …)` after an
`arm()` silently blinds every armed driver (and the reverse silently kills
your handler). Responding to resizes needs no handler of your own — poll
`read()`; it returns the fresh dimensions.

Wiring up the two loop-shaped drivers — these snippets are accurate against
the current constructors:

```php
use React\EventLoop\Loop;                    // react/event-loop
use React\Stream\ReadableResourceStream;     // react/stream
use SugarCraft\Input\Driver\ReactInputDriver;
use SugarCraft\Input\Event;

$driver = new ReactInputDriver(new ReadableResourceStream(STDIN, Loop::get()));
$driver->on('data', static function (Event $event): void { /* one decoded event per emit */ });
```

```php
use SugarCraft\Input\Driver\SignalResizeDriver;

$resize = new SignalResizeDriver();  // side-effect free, no arguments in production
if ($resize->arm()) {                 // false without ext-pcntl: degrade, don't crash
    // poll $resize->read() from your loop tick; it returns the fresh dimensions
}
```

`SignalResizeDriver` takes its platform answers — `$commandRunner`,
`$ttyProbe`, `$hasSignals`, `$onWindows` — in one optional
`SignalResizeOptions` carrier, and production construction takes no
arguments. They stay `@internal` test seams, not API (PHP cannot seal a
constructor parameter, so the boundary lives in the carrier's docblocks and
here); as named fields of the carrier, a further seam is a new field rather
than a breaking positional insert. `StreamInputDriver` carries the same
shape for its Windows legs in `StreamInputOptions`.

### Terminal setup is the host's duty

This library never writes to the terminal. It only decodes what it is handed,
which means the bytes it models exist only if the **host** put the terminal into
the right shape first:

- **raw mode, echo off** — in canonical mode the line discipline buffers
  until Enter, converts `\n`, and **echoes** what the "attacker" injected; a TUI
  must disable ICANON/ECHO (via `stty`, termios, or `sugar-pty`) before
  driving a decoder. Arrow keys do not "work" without this step — they are
  waiting in the canonical line buffer.
- **mode negotiation** — DECSET/DECRST for mouse reporting (`?1000`/`?1003`/
  `?1006`), bracketed paste (`?2004`), focus reporting (`?1004`), and the
  Kitty keyboard flags query/enable sequence are the host's writes. The
  decoder is stateless about which modes are on; a disabled
  `EscapeDecoderOptions` family only filters parsing and does not enable or
  disable anything on the wire.

### Bracketed paste

A paste larger than `PasteEvent::MAX_SIZE` (1 MiB) is handled in two phases:
the head is announced exactly once as a `PasteEvent` with `content` clipped
to the cap, `truncated` set, and `truncationNotice()` — a localized one-liner
suitable for showing the user why their paste looks short (`lang/en.php`;
locale resolution follows sugar-core's `I18n\Lang` — English-only today: the
key resolves through sugar-core's fallback and lands on `en`). The remaining body is
**then discarded** — counted by `discardedPasteBytes()` — until the real
`CSI 201 ~` terminator arrives. The overshoot past the cap in the read that crosses
it is counted too, and so is the clip on a paste whose terminator arrives in the
very read that crossed the cap: every byte a truncated `PasteEvent` lost is in the
ledger, whichever pass closed the paste. Overflow bytes are never re-decoded as
keystrokes: an injected 1 MiB+ paste can end up commanding your input loop,
so the cap's force-close must consume, not reinterpret. If the terminator
never comes (an aborted or forged paste), the open episode simply stays
open — every following keystroke is absorbed rather than spoofed, and
`$decoder->reset()` is the documented way back: it discards the open episode
and zeroes buffers, flags and counters, no restart required.

Paste content is not normalized: CRLF from Windows clipboards rides through
verbatim, so split on `"\r\n"` as well as `"\n"` if you consume lines. The
held-back tail of a split `CSI 201~` marker stays in `remainder()` and is
never re-surfaced as its own event.

## Event types

| Event | Key fields |
|---|---|
| `KeyEvent` | `key`, `modifiers`, `raw`, `isRelease()`, `isRepeat` |
| `MouseEvent` | Fields: `x`, `y`, `button`, `action`, `modifiers`.<br>`action` is `press`/`release`/`drag`/`scroll` (refused at the constructor otherwise).<br>`button` is 0/1/2 for left/middle/right press-drag-release.<br>X10/urxvt-1015 releases report button 3 (`MouseEvent::BUTTON_RELEASE`); SGR releases keep the real button and come from the final `m` — an SGR `M` frame with button bits 3 is button-less motion (`drag`), never a release — so match releases on `action`, not the button index.<br>Scroll steps report 96 = scroll-up (wire code 64), 97 = scroll-down (wire code 65), 98 = scroll-left (wire code 66), 99 = scroll-right (wire code 67).<br>`x`/`y` are the units the reporting mode measures: cells under 1000/1006, pixels under 1016. |
| `FocusEvent` | `gained`, `raw` (`?string` — the `CSI I`/`CSI O` frame; null on host-synthesized events) |
| `PasteEvent` | `content`, `truncated`, `truncationNotice(): ?string` |
| `ResizeEvent` | `cols`, `rows` — both must be >= 1, refused at the constructor otherwise — produced by `SignalResizeDriver` (see [Input drivers](#input-drivers)) |
| `TerminalReplyEvent` | `family`, `params` (head-clamped to `MAX_PARAMS`; `paramsDropped` counts every run the event does not hold — cap-excess and digit-law skips alike), `raw`, `body`, `truncated` |

Every event class is also host-constructable: the named factories
`KeyEvent::plain()` / `KeyEvent::named()` and `MouseEvent::scrollUp()` /
`scrollDown()` / `scrollLeft()` / `scrollRight()` cover the common shapes,
and the `MouseEvent::ACTION_*` / `MouseEvent::BUTTON_*` constants make a
direct `MouseEvent` constructor call readable.

Control characters surface as `KeyEvent` pairing a character with the Ctrl
modifier — 0x01 arrives as key `a` with `modifiers` carrying Ctrl, and the
four separators 0x1C–0x1F (FS/GS/RS/US) pair their punctuation twins the same
way: `\`, `]`, `^`, `_` under Ctrl. NUL (0x00) arrives as key `Space` with
Ctrl (keyboards type the byte as Ctrl+Space; the layout's Ctrl+@ twin reaches
the same byte). One vocabulary, stated and enforced: a bare 0x00–0x1F press
never surfaces as a raw control byte in `$key`, so a
`match ($event->key)` arm tests names, never `"\0"`; the wire bytes stay
intact in `raw`. Alt-modified presses of the symbolic control keys share it:
`ESC` + `0x09`/`0x0A`/`0x0D`/`0x7F`/`0x08` decode as
`Tab`/`Enter`/`Enter`/`Backspace`/`Backspace`
(with Alt), never raw bytes — if your code matched on `"\r"`, match on
`'Enter'` with Alt instead. The rest of the 0x00–0x1F block follows the same
law: under Alt a key name is the name the bare wire already gives that byte —
letters keep their character (uppercase arrives lower-cased), `0x01`–`0x1A`
pair the lowercase letters, `0x1C`–`0x1F` pair `\`, `]`, `^`, `_`, and NUL
pairs `Space` — so Alt + `0x01` is key `a` with Alt, never the raw `"\x01"`.
Only the modifier differs, because the prefix is what says so: the bare leg
carries Ctrl, the ESC prefix means Alt. The block's one deliberate exception is
`0x08`, whose Alt form is `Backspace` (the `0x7F` lineage's word) while the
bare byte stays the Ctrl+`h` carrier.

### Key names (the complete vocabulary)

Names are stable strings; the match arms below are the whole space a decoder
can produce. Anything a release carries gains the `Release` prefix, with the
first letter upper-cased where the name begins with an ASCII letter — digits
and punctuation keep their character, so a released `0` arrives as `Release0`,
while a released `a` arrives as `ReleaseA` (`ReleaseArrowUp`, `ReleaseEnter`
are already initial-capital). Compare `isRelease()` rather than parsing the
prefix.

| Family | Names |
|---|---|
| Text | every printable character (`a`… `Z`, digits, punctuation, Unicode runes as the character itself), `Space` (Kitty `32u` only — legacy 0x20 and modifyOtherKeys keysym 32 surface as the literal space character (U+0020)) |
| Editing/whitespace | `Tab`, `Enter`, `Backspace`, `Escape`, `Backtab`, `Insert`, `Delete`, `Home`, `End`, `PageUp`, `PageDown` |
| Arrows | `ArrowUp`, `ArrowDown`, `ArrowLeft`, `ArrowRight` |
| Function | `F1`–`F24` (legacy tilde range), up to `F35` via Kitty — one legacy hole: modified `F3` is structurally unreachable, because `CSI 1;<mods> R` is indistinguishable from a cursor position report and always drains as one (unmodified `F3` still decodes; bubbletea faces the same ambiguity) |
| Keypad | `KP0`–`KP9`, `KPDecimal`, `KPDivide`, `KPMultiply`, `KPSubtract`, `KPAdd`, `KPEnter`, `KPEqual`, `KPSeparator`, `KPBegin`, `KPLeft`, `KPRight`, `KPUp`, `KPDown`, `KPPageUp`, `KPPageDown`, `KPHome`, `KPEnd`, `KPInsert`, `KPDelete` (keypad Enter is the one-name law's exception: legacy DECKPAM `ESC O M` predates the KP vocabulary and surfaces as `Enter`, so match both names) |
| Locks/navigation state | `CapsLock`, `ScrollLock`, `NumLock`, `PrintScreen`, `Pause`, `Menu` |
| Media (Kitty) | `MediaPlay`, `MediaPause`, `MediaPlayPause`, `MediaReverse`, `MediaStop`, `MediaFastForward`, `MediaRewind`, `MediaNext`, `MediaPrev`, `MediaRecord`, `LowerVolume`, `RaiseVolume`, `MuteVolume` |
| Modifier-as-key (Kitty) | `LeftShift`, `RightShift`, `LeftCtrl`, `RightCtrl`, `LeftAlt`, `RightAlt`, `LeftSuper`, `RightSuper`, `LeftHyper`, `RightHyper`, `LeftMeta`, `RightMeta`, `IsoLevel3Shift`, `IsoLevel5Shift` |
| Ctrl-paired | lowercase letter with the Ctrl modifier (`0x01` → `a`+Ctrl) |
| Ctrl-paired symbols | 0x00 → `Space` with Ctrl; 0x1C–0x1F → `\`, `]`, `^`, `_` with Ctrl (no bare control byte ever reaches `$key` — the raw wire byte stays in `raw`) |

Shift+letter is protocol-dependent — code accordingly: legacy terminals send
the capital directly (`Shift+a` → key `"A"`, **no** `SHIFT` bit), the Kitty
protocol sends key `"a"` **with** the `SHIFT` bit; a match arm on that
legacy-capital `"A"` silently stops matching the moment Kitty negotiation
turns on — to handle Shift+letter in both worlds, match
`mb_strtolower($key)` plus `$modifiers->includes(KeyModifier::SHIFT)` for
case-independent comparison.

Modifier state arrives **on events** — read it from
`$event->modifiers->includes(...)`; you do not build masks
(the `KeyModifier` constructor is private):

```php
if ($event->modifiers->includes(KeyModifier::CTRL)) { /* ... */ }
$event->modifiers->value(); // the underlying bitmask, for caching/comparison
$event->modifiers->equals($other); // exact equality between two KeyModifier values
$restored = KeyModifier::fromMask($event->modifiers->value()); // the round-trip partner of value()
```

`fromMask()` rebuilds a `KeyModifier` from a cached `value()` int — the
round-trip partner of `value()` for hosts that persist masks. A mask carrying
bits outside the defined union is refused with an `InvalidArgumentException`,
never silently truncated.

The constants `SHIFT`(1), `ALT`(2), `CTRL`(4), `META`(8), `SUPER`(16),
`HYPER`(32) (plus `CAPS_LOCK`(64), `NUM_LOCK`(128)) are internal **storage
bits** in bubbletea's order — never wire values. The Kitty **wire** layout is a
different map (`Super`=8, `Hyper`=16, `Meta`=32), and the translation lives
exclusively in `KeyModifier::fromKittyInt()`, `fromXtermParam()` and
`fromSgrMouse()`. `fromKittyInt()` reads wire bits 0–5 plus the lock-state
bits 64/128 — which ride only the explicit `:event-type` sub-param form: in
the legacy form wire bit 32 doubles as the release flag (spec `meta` and the
legacy release flag collide at `0x20`), so it is masked off there and never
arrives as `META`. `fromXtermParam()` converts the legacy `1 + bitmask`
field, `fromSgrMouse()` extracts mouse-report bits. `shiftAltCtrl()`
(formerly `all()`, retired)
covers Shift+Alt+Ctrl only — the bits the legacy CSI forms can express — and
the named factories (`none()`, `alt()`, `ctrl()`, `shift()`, `altShift()`,
`ctrlShift()`, `altCtrl()`) exist for producers and tests, not as a public
combining API. The xterm legacy `+8` modifier slot is named `META` in this
library's mapping (the spec calls that bit "meta"; ctlseqs reserves "super"
for different reporting) — treat legacy `;9A` as Meta+ArrowUp and rely on the
Kitty path for true Super.

Modifier-field strictness differs by protocol. The Kitty path de-bases its
1-based field leniently — subtracting the offset under a floor: an empty or
`;0` field lands as modifier-none via `max(0, mods - 1)`. The SS3 `1 ; 0 <final>`,
arrow `1 ; 0 <final>`, tilde `number ; 0 ~` and modifyOtherKeys
`27 ; 0 ; keysym ~` forms refuse a `0` field as a counted drop. The contract
is split by design: `fromXtermParam()` is 1-based and **floors** a
parameter of 1 or less to `none()` — a documented lenient public-entry floor
that never de-bases into `-1` — while malformed wire frames are refused at
the decoder, where the drop counter makes them visible instead of silently
normalizing them away.

Reserved combinations (the legacy wire cannot distinguish these — do not
design keymaps against the distinction): `Ctrl+I` **is** `Tab`, `Ctrl+J`/`Ctrl+M`
**are** `Enter`, `Ctrl+[` **is** `Escape`, `Ctrl+@`/`Ctrl+Space` is NUL (it arrives as
`Space` with Ctrl),
and Alt via the `ESC` prefix collapses with Meta/Escape-then-key on legacy
terminals. The Kitty protocol disambiguates all of them; negotiating it is
the host's duty (above).

## Terminal replies — drained, not dropped

A terminal answers its queries on the **same file descriptor the user types
on**, so unsolicited reply bytes land in the middle of the keystroke stream
(DA = Device Attributes, DSR/CPR = Device Status Report / Cursor Position
Report, XTWINOPS = window-ops query, DECRPM = mode report): a DA1 answer
right after an arrow key, a cursor-position report (`ESC [ row ; col R`)
while the user holds a key, Kitty keyboard flags (`ESC [ ? flags u`).
The decoder recognizes every reply family below, **structurally consumes it**
(so the buffer never stalls and later keystrokes never vanish behind it), and
surfaces it as a `TerminalReplyEvent`:

| `family` | Sequence | Meaning |
|---|---|---|
| `device-attributes` | `CSI ? params c` / `CSI > params c` (`Pm` = the parameter field; bare `CSI params c` drains too) | DA1 / DA2 reply |
| `cursor-position` | `CSI row ; col R` | DSR/CPR report (never a phantom `F3`) |
| `dsr-status` | `CSI 0 n` / `CSI 3 n` (any `CSI … n` final drains) | DSR ok / not-ok reply — every `n`-final frame is drained so an echoed query can never be mis-parsed as a key |
| `window-report` | `CSI params t` (`Pm` = the parameter field) | XTWINOPS geometry/resize report |
| `kitty-flags` | `CSI ? flags u` (including bare `CSI ? u`) | Kitty keyboard flags query/reply |
| `mode-report` | `CSI ? mode ; status $ y` (public `CSI mode ; status $ y` too) | DECRPM mode report |
| `csi-private` | any other complete `CSI ? …` / `CSI > …` | private-mode sequence, drained |
| `string` | `OSC / DCS / APC / PM … ST/BEL` | string replies (color reports, termcap, tmux echo); `body` + `truncated` carry the payload |

The roster is public: `TerminalReplyEvent::FAMILIES` lists every family the
decoder can emit, and `$event->is(TerminalReplyEvent::FAMILY_CURSOR_POSITION)`
checks one without comparing the `family` string by hand.

Hosts that ignore `TerminalReplyEvent` lose nothing — the bytes are consumed
either way, so the input stream stays in sync. Hosts that do care (terminal
probers, nested-TMUX diagnostics) get `params` and the `raw` bytes as drained —
for a `string` reply clipped at the cap, `raw` covers only the drained head and
`body` is the authoritative payload slice.

A drained **CSI** reply frame is capped at the same seam: `raw` keeps its first
`EscapeDecoder::MAX_RAW_RETENTION` bytes (64) and the event rides with `truncated`
set — the tail is consumed but never retained, so a forged whole-blob private CSI
cannot key the library's retained memory off its size. Check `truncated` before
parsing `raw` on any reply you did not ask for.

`string` payloads are bounded by `EscapeDecoder::MAX_STRING_LENGTH` (1 KiB): a
reply longer than that — whether it arrives in one read or across many — is
surfaced exactly once with `truncated` set and `body` clipped to 1 KiB. The
decoder then keeps swallowing the rest of that open OSC/DCS until its
terminator (even a terminator split across the chunk boundary) rather than
resuming key decoding mid-string, which would leak the tail as keystrokes.
That swallowing is bounded by the **abandon budget**
(`EscapeDecoder::MAX_STRING_ABANDON`) — 64 KiB of swallowed payload: a stream
that never terminates the string is abandoned when the budget is spent, so
keystrokes resume.

The abandon counts the still-in-hand body past the boundary as **one** drop
rather than replaying it as a flood of printable keys. A single read that
carries more than the budget can still surface part of that residue as keys
in the same call, so the key count depends on where the reads fell. What
cannot shift with chunk size is the control behavior: one drain, one counted
abandon, keystrokes resuming afterwards.

Between the announce and the real terminator, up to one abandon budget of
further traffic — including genuine keystrokes — is silently absorbed; that
is the deliberate safety direction (a stuck prober swallows keys rather than
a forged string forging them). A pathological reply that terminates only
*after* exceeding the abandon budget is the one documented divergence: bytes
past the budget may already have resumed decoding as keys by the time the
real terminator arrives — which ones, exactly, depends on where the reads
fell — so the guarantee there is "keystrokes always come back", not
"oversized replies stay wholly silent".

### Observability: drained reply vs dropped unknown

Three counters on `EscapeDecoder` tell the silent paths apart:

```php
$decoder->drainedReplyCount();    // replies recognized and surfaced as TerminalReplyEvent
$decoder->droppedUnknownCount();  // sequences consumed or refused with no event (including overflowed CSI)
$decoder->discardedPasteBytes();  // paste body bytes dropped past the 1 MiB cap
```

A rising `drainedReplyCount()` is normal terminal chatter; a rising
`droppedUnknownCount()` means sequences were consumed or refused without
producing an event. That includes genuinely unrecognized sequences — private
CSIs whose lead parameter byte routes nowhere (`<` with mouse reporting off,
`=` with a final that is not a recognized reply, such as `=1A`, `=1q`, `=5~`,
or `=1u` with kitty off, `!`), unmapped SS3 finals, malformed or non-numeric
mouse reports, and Kitty `u`-frames carrying an unnamed codepoint (a
control-range number such as `11u`, or a lone surrogate). It **also** covers
recognized-but-filtered frames — a Kitty event frame when the progressive
protocol is disabled, a disabled family's mouse report, or a stray
`CSI 201~` paste-end marker with no paste open, and the incomplete escape
fragment a `CSI 200~` paste-start marker deletes when it resynchronizes the
parser — one counted drop per stranded fragment, not one per byte.

What never lands in this counter is a complete `?`- or `>`-prefixed private
report: those drain as `TerminalReplyEvent`s. So a non-zero count does not
necessarily mean this terminal sends frames the decoder fails to model. An
incomplete sequence whose buffered tail passes the 128-byte cap is refused
and counted once in `droppedUnknownCount()`; its trailing bytes are swallowed
up to the final byte, or up to a fresh ESC, which starts a new sequence and
is decoded as normal. Those bytes are never counted again. An unterminated
OSC/DCS string that exhausts its 64 KiB abandon budget is also counted once
in `droppedUnknownCount()`, at the abandon. That count covers the abandon
itself, not every byte of the body: a single read that carries more than the
budget can still decode part of its tail as keystrokes in that same call, and
how many bytes those are depends on where the reads fell. A complete sequence
longer than the cap that arrives in a single read is parsed whole and is not
refused for its length: a recognized one drains or decodes as usual, while an
unrecognized final is still counted once in `droppedUnknownCount()`.

`discardedPasteBytes()` is the paste-only counter and never moves for a
sequence. It counts every byte a truncated paste lost — the overshoot past
the cap wherever the read that carries it falls — so one paste body totals
the same however the driver chunked it. `reset()` zeroes the buffers and the
other counters; `droppedStrandedTailCount()` is deliberately left alone —
both EOF doors discard through the very reset() that would erase the
evidence, so it is counted over the decoder's whole session.

### When bytes are refused

Every silent path has a counter, and a host that never reads them tells its
user nothing when keystrokes vanish. Poll at teardown or on a slow tick and
name the family in one line:

```php
$unknown = $decoder->droppedUnknownCount();
$paste   = $decoder->discardedPasteBytes();
if ($unknown > 0 || $paste > 0) {
    $notice = $paste > 0
        ? "input: {$unknown} refused sequence(s), {$paste} paste byte(s) past the cap discarded"
        : "input: {$unknown} refused sequence(s)";
    // surface $notice to your log or status line — never echo it raw
}
```

A rising `drainedReplyCount()` is normal terminal chatter, not a fault; the
other two are the ones that say bytes the user sent never reached your match
arms. `reset()` zeroes all three, so a notice that must survive a decoder
recycle has to be latched by the host, not re-read from a reset decoder.

### Deferred trailing escape (opt-in)

By default a chunk that ends on a bare `ESC` resolves to an `Escape` key
immediately — the historical contract. Slow TTY reads that split a sequence
right after the escape byte then decode its remainder as literal keystrokes
(a split `ESC`+`[1;20R` decodes as `Escape`, `[`, `1`… — and on a real terminal a
cursor-position report can absolutely arrive that way). Apps that bound reads
with their own idle timer can opt into the deferred-escape behavior:

```php
$decoder = new EscapeDecoder(
    options: new EscapeDecoderOptions(deferTrailingEscape: true),
);

$events = $decoder->decode("a\x1b");   // [a]; the ESC stays buffered
$events = $decoder->decode("[1;20R");  // drains as a cursor-position reply
$events = $decoder->flushDeferredEscape(); // timeout → [Escape] if one is pending
```

`flushDeferredEscape()` returns `[Escape]` and clears the buffer when the
pending remainder is exactly one `ESC` and no paste or string episode is open.
One further remainder is productive: exactly `ESC P` flushes an **Alt+P**
`KeyEvent` — the Alt-prefixed `P` the eager path would have emitted, which no
reply lead (`>` or a digit) followed — under the same paste/string guard.
Everything else returns `[]`; call it from an input-idle timer. (A paste body that ends
on a lone `ESC` leaves the same one-byte remainder as its held-back split end
marker; flushing there would invent an Escape and strand the paste, so the
guard is load-bearing.) Caveat: with the option on, a deferred `ESC` followed
by a plain byte in the *next* chunk still decodes as `Alt+char`; flush before
resolving an Escape-only keystroke.

## Documented gaps

Complete-by-design gaps, pinned so the omissions stay deliberate — if one
turns accidental, the matching test fails:

- Parameterized focus forms (`CSI 1;3I`) are dropped, not decoded — matches
  xterm, which never sends them.
- 8-bit C1 controls (`0x80`–`0x9F`) are not treated as sequence starts; they
  surface as raw printable keys. Modern emulators transmit 7-bit CSIs.
- The mouse motion-tracking distinction between modes 1003 and 1005 is a
  host-side mode choice; every `CSI < … M|m` frame decodes identically.

## Security: decoded content is untrusted

Everything this library emits is attacker-writable input. A terminal's input
buffer is not fed only by fingers on keys: any process with permission can
write bytes into the pts slave, a remote `tmux send-keys` session injects
keystrokes, and a paste's own content is whatever the clipboard held. Treat
key names,
`PasteEvent::content`, `TerminalReplyEvent::body` / `params`, and every `raw`
field as hostile bytes:

- Never echo decoded content straight back to the terminal — a crafted paste
  or reply body can carry further escape sequences and command your renderer.
  That includes OSC-8 hyperlinks: echoed content carrying `ESC ] 8 ; … \a`
  becomes a clickable URL in modern emulators, so strip or escape OSC-8 (and
  every other introducer) before display — sugar-core's `Sanitize` surface
  is the fleet's shared tool for this.
- Never interpolate it into shell commands, paths, or logs without your own
  quoting and redaction discipline.
- **Bracketed paste fences are forgeable.** `CSI 200~`/`CSI 201~` are just
  bytes: an attacker who can write the pts can open a paste window, hide
  anything inside it, or close one you did not start. Use paste framing for
  convenience (bulk text without keymap side effects), never as an
  authenticity boundary between "typed" and "pasted".
- **Caps never reinterpret.** A sequence that overflows its cap is refused
  with one counted drop (`droppedUnknownCount()`); paste bytes past the cap
  are discarded and counted by `discardedPasteBytes()` — the paste-only counter
  (see Observability). Neither is ever pushed back into the stream for a second
  parse: an oversized CSI cannot surface as synthesized keys, and an oversized
  paste body cannot masquerade as keystrokes after its announce. The exception
  is an unterminated OSC/DCS past its abandon budget: a single read that
  carries more than the budget can still decode part of its tail as keys.
- The fleet's private-use-area arena (zone sentinels U+E000/U+E001 and the
  image-marker block from U+E002) passes through decoding byte-identical — a
  hostile paste can forge marker bytes. Frame-marked composites should sweep
  with sugar-core's `SugarCraft\Core\Util\Sanitize::untrustedForMarkedFrames()`
  before rendering. (This library deliberately keeps the bytes: it decodes,
  it does not clean — the consumer that renders owns the sweep. sugar-core's
  `InputReader` is an example of a consumer that strips: it runs paste payloads
  through `Sanitize::untrustedForMarkedFrames()` when its paste sanitization
  is on.)

The ceilings are published consts — read-only knowledge for a host sizing its own
buffers, never tunables:

| Cap | Value | Bounds |
|---|---|---|
| `EscapeDecoder::MAX_SEQUENCE_LENGTH` | 128 bytes | an incomplete sequence held in the buffer between `decode()` calls |
| `PasteEvent::MAX_SIZE` | 1 MiB (1048576 bytes) | a bracketed paste body |
| `EscapeDecoder::MAX_STRING_LENGTH` | 1024 bytes | an OSC/DCS/APC/PM string reply payload |
| `EscapeDecoder::MAX_STRING_ABANDON` | 65536 bytes | how far past that payload cap an unterminated string keeps being swallowed before the decoder abandons it and resumes keystrokes |
| `EscapeDecoder::MAX_RAW_RETENTION` | 64 bytes | the `raw` bytes a drained CSI reply event retains |

The decoder's own caps (128-byte partial sequences, 1 MiB paste, 1024-byte
string payloads, a 65536-byte abandon budget and 64-byte reply raw retention)
contain parser resource use; they do not make the content trustworthy.
The fleet-wide contract lives in
[`docs/TRUST-BOUNDARY.md`](https://github.com/detain/sugarcraft/blob/master/docs/TRUST-BOUNDARY.md).

## Two decoders in the fleet

`sugar-input` is the byte-level decoder that `sugar-readline`, `sugar-pty`,
`sugar-table` and the input-facing apps consume. The fleet's other lineage is sugar-core's
`InputReader`: a stateful byte-stream parser that every sugar-core `Program`
runs on its stdin path — `candy-code` included, which carries no reader of its
own. The two are **not** guaranteed to agree on every
exotic frame, and neither patches the other's gaps at runtime. Pick **one** decoder
for a program's whole input path; do not pipe bytes through both. The
private-use-area law differs on purpose (above): this library passes PUA bytes
through, while sugar-core's `InputReader` sweeps them from paste payloads at
its own boundary. Convergence of
the two readers is tracked as a fleet finding, not a promise this README makes.

## License

MIT

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.

The decoding semantics follow [charmbracelet/bubbletea](https://github.com/charmbracelet/bubbletea): each class docblock names its concrete antecedent (`tea.KeyMsg`, `tea.MouseMsg`, `input.Mod`, `tea.PasteMsg`, `tea.WindowSizeMsg`, ...), as do the tests (e.g. the deferred-trailing-ESC strategy). It decodes the same sequences that the kernel and terminal emulators produce.

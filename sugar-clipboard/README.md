# SugarClipboard

Clipboard access for SugarCraft terminal programs. One small, typed API over
OSC 52 — the terminal escape sequence that asks the emulator to set its
clipboard, so a copy works over SSH and inside multiplexers when the terminal
allows it — with terminal-capability gating and a bounded fallback chain to
native clipboard tools (`pbcopy`, `wl-copy`, `xclip`, `tmux load-buffer`, and
friends) when OSC 52 is not credible. Reading goes the other way: `Paste`
plans the image-paste ladder (`pngpaste`, `wl-paste`, `xclip`) that a
screenshot tool's bytes can come back through.

> Original work. There is no upstream port, so no `Mirrors charmbracelet/...`
> citation applies. The lineage this library converges is first-party:
> `sugar-core`'s `Util\Clipboard\Clipboard` fallback ladder, `candy-code`'s
> `Support\SystemClipboard`, and `candy-git-server`'s `Clipboard\Osc52`
> server-side bridge. See [Relation](#relation-to-the-existing-clipboard-code)
> below.

```sh
composer require sugarcraft/sugar-clipboard
```

Requires PHP ≥ 8.3. The package has no runtime dependencies beyond PHP, and it
does not depend on any other SugarCraft package. That zero-dependency posture
is deliberate: `sugar-core`'s clipboard util is planned to become a delegate
to this library, and a `sugar-core` dependency here would invert that edge and
create a cycle.

## Quickstart

```php
use SugarCraft\Clipboard\Clipboard;
use SugarCraft\Clipboard\Fallback;

$clipboard = Clipboard::new();

$outcome = $clipboard->write("copied text\n");

$outcome->bytes();      // the OSC 52 sequence to paint into the terminal
$outcome->succeeded();  // terminal credible, or a native tool accepted
$outcome->via();         // 'osc52', or the tool name, or null
$outcome->clipped();    // true when the payload exceeded a ceiling
```

`write()` always returns the sequence bytes; paint them with
`fwrite(STDOUT, $outcome->bytes())` (or `$outcome->emit()`). Whether the
native fallback chain also ran is decided by the fallback policy and the
terminal detection:

```php
$clipboard = Clipboard::new(
    fallback: Fallback::Always, // belt-and-braces: OSC 52 AND the tool chain
);
```

Reading is a query round-trip: `$clipboard->query()` returns the OSC 52 read
request (`\x1b]52;c;?\x07`) to paint; the terminal answers with another OSC 52
frame, which `Clipboard::parse($frame)` decodes into
`['kind' => 'write', 'selection' => 'c', 'data' => '<base64>']`.
`Clipboard::answer($text)` builds the reply frame body for a terminal or
multiplexer that serves reads.

For image reads, `Paste::plan($osFamily, $environment, $locate)` answers the
ladder — `pngpaste {dest}`, then `wl-paste --no-newline --type image/png`,
then `xclip -selection clipboard -target image/png -out`, whichever the probe
locates. It is a plan only: the caller spawns it, pointing stdout at the
destination file for the arms without `{dest}`. There is deliberately no tmux
arm (tmux buffers carry text) and no Windows arm (a PNG read there needs
inline C# — a shell, which is the one mechanism the argv-only law forbids).

## API

| Type | Role |
|------|------|
| `Clipboard` | immutable façade: `write()`, `sequence()`, `query()`, `parse()`, `answer()` |
| `Osc52` | sequence construction and parsing with caps (static) |
| `Terminal` | OSC 52 capability detection from the environment |
| `Support` | `Accepted` / `Conditional` / `Refused` / `Unknown`; `credible()` is true only for `Accepted` |
| `Chain` | native-tool fallback law: plan, bound, never throw |
| `Paste` | image-paste ladder: plan only — argv rows, two handoff shapes, never a spawn (static) |
| `Attempt` | one fallback outcome: `mechanism()`, `argv()`, `succeeded()` |
| `Outcome` | what `write()` produced: bytes, clipping, support, attempts |
| `Fallback` | `Always` / `WhenUnsupported` (default) / `Never` |
| `Selection` | xterm selection grammar validation (static) |
| `Terminator` | `Bel` (default) or `St` string enum |

All classes are `final`, all state is carried through immutable `with*()`
mutators, and every constructor fails fast on invalid input.

## Caps

OSC 52 rides the same synchronous escape stream as every repaint, so a giant
write stalls the terminal. Two ceilings apply to the OSC 52 leg (the native
tool leg of `write()` always receives the full, unclipped text):

| Ceiling | Default | Lineage |
|---------|---------|---------|
| `Osc52::MAX_CHARS` | 65,536 codepoints | `candy-code` `Chat::OSC52_MAX_CHARS` — measured rate-limit guard |
| `Osc52::MAX_BYTES` | 1,048,576 bytes | `sugar-core` `Ansi::MAX_CLIPBOARD_BYTES` |

Clipping trims to the character ceiling with `mb_substr`, then to the byte
ceiling, then removes any partial UTF-8 sequence left at the cut so the
payload is always valid UTF-8. `Outcome::clipped()` records that the payload
was trimmed; `Outcome::originalBytes()` keeps the untrimmed length.

## Terminator

`Terminator::Bel` (`\x07`) is the default and is byte-identical to every
emitter shipped today (`sugar-core` `Ansi::setClipboard`). `Terminator::St`
(`\x1b\\`) is offered for strict ANSI consumers. `Osc52::parse()` accepts
either, and tolerates the unframed `52;c;<payload>` body form that arrives at
server-side bridges.

## Capability gating

`Terminal::detect()` classifies the environment; `Support::credible()` is
true only for `Accepted`. The order of checks matters:

1. An explicit `withOsc52Support()` override always wins.
2. If STDOUT is not a terminal (in tests: `withStdoutIsTty(false)`), OSC 52 is
   `Refused` — a pipe must never receive escape bytes.
3. `TERM=dumb` and `TERM_PROGRAM=Apple_Terminal` are `Refused`. Apple's
   Terminal ignores OSC 52, and `TERM_PROGRAM` there is far more reliable than
   `TERM`.
4. `TMUX` or `TERM_PROGRAM=tmux` is `Conditional`: with tmux's default
   `set-clipboard` setting, tmux *ignores* the app's OSC 52 write — the
   `tmux load-buffer` chain is the credible route there, though the sequence
   is still painted because it may reach the outer terminal when tmux is
   configured to pass it through.
5. `STY` (GNU screen) is `Conditional` — passthrough support varies.
6. `TERM_PROGRAM` in `iTerm.app`, `WezTerm`, `kitty`, `ghostty`, or a
   non-empty `WT_SESSION` (Windows Terminal), or `TERM` in `xterm-kitty`,
   `alacritty`, `foot`, `foot-direct`, `wezterm`, `contour`, `xterm-ghostty`,
   `wxterm` is `Accepted`.
7. `TERM_PROGRAM=vscode` and an `xterm*` `TERM` are `Conditional` (xterm
   ignores OSC 52 unless `allowWindowOps` is turned on; wezterm inside VS Code
   accepts it, the browser does not).
8. Anything else is `Unknown`, which the fallback law treats as not credible.

`Terminal::reason()` returns the one-line human explanation for logging.

## Fallback chain

`Chain::candidates()` plans argv vectors from the platform and environment;
`Chain::copy()` runs them in order, stopping at the first success, and never
throws. The planning matrix (identical to `sugar-core`'s ladder, which is the
superset of the two shipped clones):

| Condition | Candidates |
|-----------|------------|
| `TMUX` set or `TERM_PROGRAM=tmux` | `tmux load-buffer -w -` then `tmux load-buffer -` (and nothing else) |
| macOS | `pbcopy` |
| Windows | `clip`, then `powershell.exe -NoProfile -NonInteractive -Command 'Set-Clipboard -Value ([Console]::In.ReadToEnd())'` |
| WSL (`WSL_INTEROP`/`WSL_DISTRO_NAME`) | the PowerShell arm first, then any session arms below |
| `WAYLAND_DISPLAY` | `wl-copy` |
| `DISPLAY` | `xclip -selection clipboard`, then `xsel --clipboard --input` |

Binaries are located on `PATH` before any spawn (a missing tool is skipped,
never raised). Every real run is bounded: 1.0 s deadline by default, stdin fed
non-blocking with `stream_select`, stdout/stderr sent to the null device
because `xclip` and `wl-copy` daemonize and would otherwise hold a pipe open,
and a timed-out child gets `proc_terminate` → grace → `SIGKILL` → grace
before `proc_close`. A fast nonzero exit needs no kill, so escalation is
driven only by timeout. There is one `proc_close` on every path. No shell
ever: each candidate is an argv array handed directly to `proc_open`, so
escapeshellarg-grade quoting is honored in its stronger form, and untrusted
payload is carried as data, never as syntax.

Injectable seams keep tests deterministic with zero wall-clock:
`Chain::withRunner()` (receives `(argv, text)`, returns bool, nothing
spawns), `Chain::withPathProbe()` (argv planner), and explicit
`withEnvironment()` everywhere.

## Fallback policy

| Policy | Behavior |
|--------|----------|
| `Fallback::Always` | OSC 52 paints and the chain runs (the law `candy-code` ships: the sequence goes out regardless, because a native-tool failure must not swallow the OSC 52 leg) |
| `Fallback::WhenUnsupported` | default — the chain runs only when `detect()` is not `Accepted`, conserving process spawns |
| `Fallback::Never` | OSC 52 only |

## Relation to the existing clipboard code

This library is the **law home** for OSC 52 sequencing, capability gating, and
the native fallback chain. The three existing implementations are migration
seams; rewiring their consumers is deliberately NOT this step:

- `sugar-core/src/Util/Clipboard/Clipboard.php` becomes a thin delegate to
  this library in a follow-up. Its zero src consumers today make the flip
  low-risk; pin-equivalence is guaranteed by the behavioral tests here.
- `candy-code/src/Support/SystemClipboard.php` and
  `candy-code/src/Chat.php`'s `OSC52_MAX_CHARS`/`cappedOsc52` policy migrate
  onto this API in the consumer step (`CC5-CLIP`), as do
  `ClipboardImage`'s platform-tool legs.
- `candy-git-server/src/Clipboard/Osc52.php` is a *server-side bridge*
  (session clipboard state for forwarded reads/writes over the wire), not an
  emitter. Its `parse`/caps law can adopt this library's primitives; its
  event-buffer state stays in the server.
- `sugar-core` `Ansi::setClipboard()`/`readClipboard()`/
  `normalizeClipboardSelection()` and the `Cmd::setClipboard` /
  `Msg/ClipboardMsg` / `InputReader` reply path converge onto
  `Osc52` + `Selection` when the sugar-core flip lands.

### Seam census (file:line, for the migration steps)

1. `sugar-core/src/Util/Ansi.php:769` `setClipboard()` (BEL frame, base64) · `:790` `readClipboard()` · `:843` `normalizeClipboardSelection()` (grammar regex) · `:33` `MAX_CLIPBOARD_BYTES = 1 MiB`.
2. `sugar-core/src/Util/Clipboard/Clipboard.php` — full fallback ladder: consts `:54-:66`, `copy()` `:87`, `candidates()` `:154`, `plan()` `:173`, `run()` `:273` (escalates on any nonzero exit).
3. `sugar-core/src/Cmd.php:306` `setClipboard()` (`RawMsg` relay).
4. `sugar-core/src/Msg/ClipboardMsg.php` + `sugar-core/src/InputReader.php:1115` — OSC 52 read-reply parsing (queries noted at `:384`).
5. `candy-git-server/src/Clipboard/Osc52.php` — bridge caps `:41` `MAX_EVENTS=1000`, `:49` `MAX_PENDING_BYTES=262_144`; `parse()` `:87`; `buildReadResponse()` `:185` (unframed).
6. `candy-code/src/Support/SystemClipboard.php` — third full clone of the ladder: class `:32`, consts `:35/:37/:39/:41`, `copy()` `:71`, `candidates()` `:93` (divergent matrix: tmux keyed on `getenv('TMUX')` only, Windows `clip` only, no WSL arm — see the finding below), `run()` `:155`, `feed()` `:221`, `waitForExit()` `:261`.
7. `candy-code/src/Support/ClipboardImage.php` — platform image-read chain: class `:32`, `useDirectoryForTesting()` `:237`.
8. `candy-code/src/Chat.php` — imports `:49`/`:53`; `OSC52_MAX_CHARS=65_536` `:665` (rationale docblock beside it); `cappedOsc52()` `:17472` (recognizes only the BEL set shape, `mb_substr` clip, re-encode via `Ansi::setClipboard`); copy path `:12346`/`:12400` (OSC 52 `Cmd` + `SystemClipboard::copy()` side by side).
9. `candy-code` copy-path consumers: `Chat/Handlers/HandlesPointer.php:50/:54/:260`, `HandlesKeys.php:46/:49/:869`, `App.php:136/:4734`, `App/ClipboardImagePastedMsg.php:16`, `Tui/MediaForm/MediaForm.php:468`, `Tui/ComposerVim.php:31`, `Commands/CopyCommand.php:24`, `Commands/KeyBindingRegistry.php:1078` (`chat.paste-image`), plus the `use` lines at `HandlesRunControl.php:49/:53`, `HandlesSessionSurface.php:44/:47`, `HandlesTurnCompletion.php:44/:47`.

**Migration finding:** `candy-code`'s tmux arm keys only on `getenv('TMUX')`,
so a tmux user whose client exports `TERM_PROGRAM=tmux` without `TMUX` in the
scan context gets no `tmux load-buffer` candidate. `sugar-core`'s (and this
library's) plan gates on `TMUX !== '' || TERM_PROGRAM === 'tmux'`. `CC5-CLIP`
should resolve the divergence by adopting this ladder.

## Testing

```sh
cd sugar-clipboard && vendor/bin/phpunit
```

The suite is deterministic by construction: environment maps, `Terminal`
override/tty injection, `Chain::withRunner()` and `Chain::withPathProbe()`
mean no test ever spawns a process or waits on a clock. `tests/PsrAutoloadTest.php`
pins the skeleton's PSR-4 wiring.

Namespace: `SugarCraft\Clipboard\`. Source lives in `src/`, and tests in
`tests/`.

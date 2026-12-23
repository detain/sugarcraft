<img src=".assets/icon.png" alt="candy-gifview" width="160" align="right">

# CandyGifView

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=candy-gifview)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=candy-gifview)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/candy-gifview?label=packagist)](https://packagist.org/packages/sugarcraft/candy-gifview)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->


![VHS recording: candy-gifview playing a synthetic GIF — solid 24-bit blocks, then the ASCII density ramp](.vhs/view.gif)

Terminal GIF viewer for PHP 8.3+ — the command-line front end built on
[`sugarcraft/sugar-animation`](https://github.com/detain/sugarcraft/tree/master/sugar-animation). Point it at a `.gif` on
disk and it decodes via `ext-gd`, sizes the frame grid to your terminal, and
plays the animation in the alternate screen as 24-bit background-colored
blocks or an ASCII luminance ramp. GIF is the only input format it reads.

```bash
composer require sugarcraft/candy-gifview
candy-gifview my-animation.gif         # solid-block preset (default)
candy-gifview my-animation.gif density # ASCII luminance ramp
```

```
candy-gifview [options] <gif> [solid|density]
```

With a project-local install, invoke the binary as `./vendor/bin/candy-gifview`.

A rolling latest phar is published on GitHub Releases under
[`candy-gifview/latest`](https://github.com/detain/sugarcraft/releases/tag/candy-gifview/latest)
as `candy-gifview.phar`. **The channel is FROZEN at the 2026-11-04 build
(commit `f1c90bb34`)**: the sibling-pin CI wave has blocked phar
rebuilds fleet-wide, and rolling builds resume only with the fleet
phar-workflow cure. Until the release page shows an artifact newer than
2026-11-04, prefer `composer require sugarcraft/candy-gifview`.

### Verify the phar

The release carries the sidecars `candy-gifview.phar.sha256`,
`candy-gifview.phar.sha256.sig`, `candy-gifview.phar.minisig`,
`candy-gifview.phar.commit`, and `candy-gifview.phar.pins.json` at the URL
above. Check a download with:

```bash
sha256sum -c candy-gifview.phar.sha256   # integrity
grep -m1 . candy-gifview.phar.commit     # which build you actually hold
```

Compare `.phar.commit` to the commit you expected (the release body names
it). No minisign public key is anchored for this app yet — `.minisig` is
published but there is no trusted key to verify it with (gifview has no
self-update consumer), so `.sha256` plus `.phar.commit` are a disclosure of
what you hold, not a cryptographic attestation of who built it.

The viewer paints with pure SGR background blocks rather than a terminal
graphics protocol (kitty/sixel/iTerm2), so it runs anywhere 24-bit color
works — inline-protocol rendering is a different route, offered by
`sugar-image`.

## Options

| Option                | Meaning                                                          |
|-----------------------|------------------------------------------------------------------|
| `--fps=N`             | Play at a uniform N frames/second instead of the GIF's delays. N positive, fractions accepted (`--fps=12.5`). Values above 100000 fps (`Player::MAX_FPS` in sugar-animation) clamp silently; there is no lower clamp — any positive N is wired as entered, but the scheduler's centisecond tick caps the real rate near 100 fps (see Limits). |
| `--speed=N`           | Play at the GIF's average rate multiplied by N — like `--fps` but relative. N positive, fractions accepted. |
| `--speed=Nfps`        | Play at an absolute rate of N frames/second (shares the rate slot with `--fps`). N positive, fractions accepted. |
| `--speed=max`         | Burn frames as fast as the scheduler's floors allow.              |
| `--duration=N`        | Stop after N seconds of playback time — paused time never accrues: the cap is a schedule deadline in the model, not a wall-clock kill. N positive, fractions accepted. Needs at least two frames: a single-frame file combined with `--duration` is refused. |
| `--watch`             | Reload automatically when the source file changes, via a backoff poll: probes start at a 10 ms floor and grow toward 1 s while the file stays quiet, snapping back on every change. Bare flag — it takes no value. |
| `--watch-interval=N`  | Backoff floor for `--watch` — quiet-file probes double from N seconds toward `max(N, 1 s)` and snap back to the floor on every change; at N ≥ 1 the ceiling is N itself, so the sweep runs at a fixed N-second cadence (default floor 10 ms). The interval gates only the reload sweep — in-play frame timing rides `--fps`/the nominal rate. Refused without `--watch`. |
| `--paused`            | Start paused on the first frame (step with the arrow keys, `Space` resumes). Bare flag — it takes no value. |
| `--lang=CODE`         | Answer in one of the 16 bundled locales regardless of the environment — the hatch for hosts where `LC_*` never exists (native Windows cmd). Resolved before the first message prints; unknown codes refuse with a plain English line naming the roster. |
| `--help` / `-h`       | Print the usage line (localized) and exit 0.                      |
| `--version` / `-v`    | Print the version stamp and exit 0.                               |

The rate spellings above (`--fps=N`, `--speed=N`, `--speed=Nfps`,
`--speed=max`) pace the on-terminal loop. Off a terminal the viewer
writes one burst stream as fast as the scheduler allows and ignores the
requested rate — see Requirements.

The flag grammar is one rule per bullet:

- **Flag order** — flags may appear before or after the positional `<gif>`
  and preset token.
- **Value attachment** — value flags require the attached `--name=value`
  spelling; the space form (`--fps 10`) is refused.
- **Positional order** — the two positionals themselves are ordered: the
  first is the file, the second the preset slot. `candy-gifview my.gif
  density` plays density, while `candy-gifview density my.gif` refuses with
  `unknown preset 'my.gif'` (the refusal always names the token sitting in
  the preset slot).
- **Rate slot (`--fps=N` / the absolute form `--speed=Nfps`)** — the two
  spellings share one slot, so the last of *those* spellings wins.
- **Multiplier (`--speed=N`)** — a second slot: composes onto whatever the
  rate slot holds (the GIF's own nominal rate when the slot is empty), so it
  matters not at all whether the multiplier or the rate flag came first:
  `--fps=10 --speed=2` plays at 20 fps, and so does `--speed=2 --fps=10`.
- **Max latch (`--speed=max`)** — the third slot: once any `--speed=max` has
  been seen it overrides everything else and is never cleared by a later
  flag. Its precedence law is the opposite of the rate slot's — first
  spelling wins, not last — so `--speed=max --speed=2` still burns at the
  ceiling.
- **Composition worked through** — `--fps=10 --speed=2 --speed=3fps` lands
  on 3 × 2 = 6 fps (the `Nfps` form overwrote the rate slot, the multiplier
  composed onto it).
- **Unknown preset token** — a typo like `densiy` is refused with an
  explicit message; the two valid tokens are `solid` and `density`. A third
  positional argument is likewise refused.
- **Stdin (`-`)** — stdin is not read: a bare `-` is treated as an ordinary
  file-path argument and is refused as `could not play '-'`.
- **Hatch (`--`)** — a standalone `--` ends option parsing outright: every
  token after it is an ordinary path, so a GIF literally named `-foo.gif`
  still gets its chance (`-- -foo.gif`).

The loop count stored in the file is honored:

- A count of N means N extra repeats after the first play (N+1 passes in total).
- A count of 0 — or a file with no loop extension — plays forever.
- That forever-default deliberately diverges from libnsgif's single-play answer.

## Keys

| Key                    | Action                           |
|------------------------|----------------------------------|
| `Space`                | Pause / resume                   |
| `←`/Left               | Step back one frame, wrapping    |
| `→`/Right              | Step forward one frame, wrapping |
| `d`                    | Toggle solid ↔ density preset    |
| `q` / `Esc` / `Ctrl+C` | Quit                             |

The key table is fixed in the player model; keys are not rebindable.

## Requirements

- **ext-gd** decodes the GIF (declared in `require` — the platform refuses an
  install without it). The CLI still checks for it
  before touching the file and exits non-zero with a clear message.
- Both presets emit 24-bit truecolor SGR: `solid` paints the cell background
  (`48;2`) with a space glyph, `density` paints the foreground (`38;2`) on a
  ramp character. There is no
  256-color fallback ladder and no `NO_COLOR` / monochrome mode. On a
  terminal without truecolor the blocks degrade (often to default or
  nearby-index color); the `density` preset's character ramp stays
  legible there and is the better choice. On `TERM=dumb` or otherwise
  capability-poor terminals, expect raw escape sequences rather than a
  usable frame.
- The viewer switches to the alternate screen and sizes the viewport through
  sugar-core's never-throwing terminal façade: an explicit `COLUMNS`/`LINES`
  environment pair (positive integers) wins first, otherwise stdout is probed;
  off a terminal (piped output, CI) the viewport falls back to a deterministic
  60×24 cell grid. A probe failure can therefore never surface as a crash —
  the worst answer is the fallback grid.
- Off a terminal the viewer does not refuse: it plays to stdout as a raw
  escape stream — one bounded burst through the decoded window — and
  exits **0 on its own**. Measured: an unbounded-loop GIF (no finite loop
  count) completes off a TTY in a fraction of a second regardless of the
  delays in the file or the `--fps`/`--speed` rates requested, because
  rate options bind on a terminal only and a stream plays as fast as the
  scheduler allows. The repeat-forever case belongs to a real terminal
  (PTY), where the loop is paced and stopped by its quit keys on stdin —
  with stdin at EOF there are no quit keys, so the viewer writes its one
  burst pass and returns. For scripted or CI use, `--duration=N` bounds
  playback by schedule. The `timeout(1)` recipe is PTY-scope guidance:
  run from a terminal, `timeout 5 bin/candy-gifview loop.gif` returns 124
  when the timer ends the never-self-stopping viewer (a signal-stopped
  run itself exits `128 + signum`); the same command with stdin redirected
  from `/dev/null` finishes its burst and returns 0 long before the timer
  can fire.
- **Platforms**: Linux, macOS and WSL2 are supported. Because sizing now goes
  through the façade, sugar-pty's `SUGARCRAFT_LIBC` rescue environment variable
  is no longer load-bearing for the viewer. On hosts with `ffi.enable=0` the
  size probe cannot raise a fatal error: the COLUMNS/LINES hatch or the
  60×24 fallback answers instead.
- GIF transparency is composited against the terminal's own background —
  transparent cells render as whatever color your terminal uses there.

## Limits

- The engine decodes at most 256 frames per animation
  (`Decoder::MAX_FRAMES`); longer files are truncated to the first 256 at
  intake and an explicit notice is printed on stderr. The notice fires
  whenever the decoded list fills the window — a file with exactly 256
  frames also gets it. The count may therefore over-report. Until the
  engine reports the total frames seen, "256 decoded" cannot distinguish a
  full window from a truncated stream — and over-disclosing is the honest
  direction. `Cli::MAX_FRAMES`
  (4096) is only the outer ceiling.
- Rate pacing bottoms out at the scheduler's tick floor: sugar-animation's
  `Player` arms every tick at no less than `MIN_TICK_CS` — 1 centisecond —
  so the real on-terminal frame rate tops out near 100 fps whatever value
  `--fps` wires; above that the player simply takes the shortest legal tick
  and the requested cadence is not held.
- Intake is also bounded by file size (`Cli::MAX_INPUT_BYTES`, 64 MiB): files
  over the cap are refused. The gate is the read itself — at most cap + 1
  bytes are ever pulled and the length actually seen decides — so there is
  no check-then-read window for a growing file to slip through, and a host
  whose stat cannot express the size (32-bit over 2 GiB) fails closed, not
  open. FIFOs and devices are blocked by the `is_file()` gate before any
  open is attempted; the refusal reuses the engine's wording. The other axis is governed by
  the engine's eager preflight: a total-cell budget of 2,000,000 frame cells
  across the whole decoded window (`Decoder::MAX_TOTAL_CELLS`), checked from
  the header before any frame drains. A file over it is refused with the
  engine's wording relayed verbatim — `candy-gifview: could not play
  '<file>': total cell budget exceeded (maximum 2000000 cells)` on stderr,
  exit 1. The app's own resident-cell budget (`Cli::MAX_RESIDENT_CELLS`,
  6 million frame cells for the current viewport) is checked on the walk the
  one-pass intake returns and is defense-in-depth below that gate: any
  well-formed file the engine
  accepts has already passed the smaller 2,000,000-cell ceiling, so the
  6 million figure never binds first. The engine separately bounds the
  requested output grid at 100,000 cells (`Decoder::MAX_CELLS`) and gates the
  source GIF's own canvas at 2 million pixels (`Decoder::MAX_TOTAL_PIXELS`).
- `--watch`: the reload's decode runs synchronously inside the poll tick — a
  large replacement file can stall one tick — and a reload that trips any cap
  above keeps the stale frames rather than blanking the screen.
- Frames are decoded at the launch size: growing the window reveals no
  extra detail — and not even on a `--watch` reload, which re-decodes at the
  frozen launch budget; only a restart re-queries the terminal. Shrinking
  re-clamps the grid and crops the frame.
- Startup decodes before the first frame is painted; a line announcing the
  decode is written to stderr first, so a long wait is at least not silent.
  Quitting restores the terminal's prior contents — the last frame does not
  stay on screen (the viewer runs in the alternate screen).

## Exit codes

| Code | Meaning                                                                |
|------|------------------------------------------------------------------------|
| 0    | `--help`/`--version` printed, or playback ended normally.              |
| 1    | Flag/argument refusal, the ext-gd capability refusal, or a decode failure — the message lands on stderr. |
| 128+N | The loop was stopped by signal N (e.g. 143 for SIGTERM).              |

## Accessibility

- The `density` preset encodes luminance as character-ramp density, not
  through color alone, so it survives color-blindness and poor-color
  terminals.
- Playback can start paused (`--paused`) and is fully steppable by key
  (`←`/`→`) — motion is never mandatory to see content.
- The player's frame rate is bounded by the scheduler's minimum tick
  interval (see `--fps`); `--speed=max` is
  opt-in, never the default.
- All CLI messages are localized into 16 locales. The bin shim calls
  `T::setLocale(T::detect())` before its first message; `T::detect()`
  consults `LC_ALL`, then `LC_MESSAGES`, then `LANG`. Where those variables
  never exist (native Windows cmd), pick the locale explicitly with
  `--lang=CODE` (any position before the `--` hatch; last one wins) or export `LANG=de.UTF-8`
  (`set LANG=de.UTF-8`). The in-app playback chrome (the status line)
  follows the same resolution: `Player` formats it through the engine's
  `player.*` Lang keys on the shared `T` registry, and those ship in all
  16 `sugar-animation` locale files.
- **Reduced motion is not auto-detected**: unlike `sugar-spring` and
  `sugar-toast`, this viewer does not read `REDUCE_MOTION` or
  `PREFERS_REDUCED_MOTION`. Motion-averse users must opt in with `--paused`
  (or step with `←`/`→`). This is a known gap against the fleet convention,
  disclosed here rather than silently ignored. The seam already exists —
  `Player`'s `paused:` constructor argument (which `--paused` feeds) and
  `Probe::reducedMotion()` from `sugar-colorprofile` — so auto-detection
  would be a small opt-in change.

## Architecture

The whole animation engine — `Decoder`, `Frame`, `Renderer`, `Player`, and
the separate `.ansi` art surface (`AnsiArt` / `ArtLibrary` / `ArtLoop`,
which this viewer does not expose) — lives in
[`sugarcraft/sugar-animation`](https://github.com/detain/sugarcraft/tree/master/sugar-animation). This package is only the viewer app; the viewport is sized through sugar-core's never-throwing `Util\Tty` façade, whose ioctl seat in
[`sugarcraft/sugar-pty`](https://github.com/detain/sugarcraft/tree/master/sugar-pty) arrives through sugar-core's own require. The test suite drives a real PTY pair from sugar-pty directly, so that package is also declared in `require-dev`:

| File              | Role                                                                 |
|-------------------|----------------------------------------------------------------------|
| `bin/candy-gifview` | Autoload probe, locale wiring (`T::setLocale(T::detect())` before the first message), and a `Cli::main()` hand-off — deliberately a thin shim. |
| `src/Cli.php`         | Argv parsing, gd preflight, viewport sizing, intake caps, decode-failure exits, Player wiring, Program launch, and signal re-encoding (`stopSignal()` → 128+N). |
| `vendor/sugarcraft/sugar-releases/src/PharVersion.php` (from sugarcraft/sugar-releases, not this package) | Resolves the version stamp, replacing the former hand-copied Version shim: the phar's embedded `metadata['version']` when running from a phar (release `x.y.z` or an honest `dev-<sha>`/`dev-build` stamp), falling back to the compiled `Cli::CURRENT`; the same grammar `tools/build-phar.php` validates every stamp against. |
| `src/Lang.php`    | i18n facade over the shared `T` registry, namespace `gifview` — the localized-refusal surface. The key list is `lang/en.php` and parity is enforced by `tests/LocaleParityTest.php`, so every key ships in all 16 locale files; `cli.no_autoload` exists so the parity census sees the string the bin shim prints before autoload, where translation cannot run. |

Four cross-cutting behaviors of `src/Cli.php` worth knowing before reading
the source:

- The viewport sizing reserves two rows (status line + trailing newline
  guard) and answers in this order: `COLUMNS`/`LINES` environment hatch,
  then sugar-core's never-throwing `Util\Tty` probe on stdout, then the
  fixed 60×24 fallback off a terminal.
- Every interpolated echo — paths, argv tokens, and the relayed engine
  reason (which itself embeds a raw path) — passes a single `printable()`
  control-char choke before it reaches the terminal.
- The decode-failure rescue catches take any `\Throwable`, so a raw engine
  `\Error` still exits 1 loudly, wrapped in one localized
  `could not play` line.
- The `$play` and `$decode` closure seams keep every branch testable
  without entering the blocking loop; the `--watch` change detector is a real
  sugar-async `PollingWatcher` over the real file (which retired the stat
  seam — the watcher is final, so watch tests mutate temp files).

## Test

```bash
composer install
vendor/bin/phpunit
```

`php examples/view.php` is a self-contained hands-on demo: it builds a
synthetic animated GIF in a temporary file (removed on exit) and plays it
through the same CLI entry point, so there is nothing to download.
Two more hands-on tours: `php examples/refusals.php` (every refusal + exit
code, no terminal needed) and `php examples/version-stamp.php` (how a build
stamp becomes the printed version). All three run as bounded children of
`ExampleEncodesTest`, so an example that rots reddens the suite.

## Credits & inspiration

Design antecedent: [`namzug16/gifterm`](https://github.com/namzug16/gifterm). The decode/render/playback layer it mirrors is developed here as [`sugarcraft/sugar-animation`](https://github.com/detain/sugarcraft/tree/master/sugar-animation); SugarCraft is a native PHP project.

<img src=".assets/icon.png" alt="candy-flappy" width="160" align="right">

# candy-flappy

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=candy-flappy)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=candy-flappy)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/candy-flappy?label=packagist)](https://packagist.org/packages/sugarcraft/candy-flappy)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->


![demo](.vhs/play.gif)

candy-flappy — a Flappy-Bird-style terminal game on the SugarCraft stack (PHP 8.3+). The bird's vertical motion is a SugarSpring projectile (gravity + an upward velocity kick on each tap), pipes scroll left at a fixed cell rate, collision is per-cell. Development happens in the [`detain/sugarcraft`](https://github.com/detain/sugarcraft) monorepo; the `sugarcraft/candy-flappy` package on Packagist is a split mirror of this directory — file issues against the monorepo.

*Formerly published as `sugarcraft/honey-flap` (renamed 2026-10). Old high scores migrate automatically.*

## Requirements

PHP **8.3+** and two PHP extensions — **`intl`** and **`mbstring`** — are
hard requirements: `sugar-core`'s cell-width maths depends on them. They are
declared in `composer.json`, so the composer path enforces them directly.
The phar below ships its vendor **frozen** and never consults composer
metadata, so the CLI runs a named launch preflight instead: it prints the
missing extension(s) and exits 2 rather than dying mid-first-frame with an
undefined-function error.

The in-game text is localized through a `lang/` catalog (17 locales;
`lang/en.php` is the source of truth, and the active locale is picked up
from `$LANG`/`$LC_ALL`). The CLI's own surface — usage, the refusal and
warning lines, and the post-exit new-best acknowledgement — rides the same
catalog through the `bin.*` keys (flappy-012/-013). The one deliberate
exception is the autoload bail, printed before any catalog can load: that
line stays fixed English so an installation problem is always parseable.
When your last run banked a new record (and you quit rather than crashed),
the game prints its brand to stdout after exiting the terminal —
`candy-flappy: new best — <score>`, locale-rendered via `bin.new_best`.

## Install & run

```bash
# From a clone of the monorepo (each lib carries its own vendor):
git clone https://github.com/detain/sugarcraft.git
cd sugarcraft/candy-flappy
composer install
./bin/candy-flappy      # or: php examples/play.php — interactive use only, no migration

# Inside another Composer project (pre-1.0: dev branch only):
#   composer require sugarcraft/candy-flappy:@dev
#   vendor/bin/candy-flappy                       # runs the game (composer "bin")

# Standalone executable (the published channel is currently FROZEN — see below):
wget https://github.com/detain/sugarcraft/releases/download/candy-flappy/latest/candy-flappy.phar
php candy-flappy.phar
```

A rolling latest phar is published on the host repository
[`detain/sugarcraft`](https://github.com/detain/sugarcraft) under the GitHub
Releases tag [`candy-flappy/latest`](https://github.com/detain/sugarcraft/releases/tag/candy-flappy/latest)
as `candy-flappy.phar`. Once the freeze below lifts, that artifact is
rebuilt automatically whenever the game's code changes on master. **It is
currently FROZEN at the 2026-11-04 build
(commit `f1c90bb34`)** — the 2026-11-05 sibling-pin CI wave has blocked phar
rebuilds fleet-wide. Until the release page shows an artifact newer than
2026-11-04, prefer the composer/path installs above — the download there is
a stale build, not the fresh one the wording once promised. Local rebuilds
are unaffected: `php -d phar.readonly=0 tools/build-phar.php` still works,
and its clean-published-vendor door fails CLOSED by design.

### Verify the phar

The release carries a `candy-flappy.phar.sha256` sidecar at the tag above;
`.phar.commit` and `.phar.pins.json` provenance sidecars join the set with
the fleet cure's post-freeze builds. Check a download with:

```bash
sha256sum -c candy-flappy.phar.sha256   # integrity
grep -m1 . candy-flappy.phar.commit     # which build you actually hold
```

No minisign public key is anchored for this app (candy-flappy ships no
self-update consumer), so `.sha256` plus `.phar.commit` are a disclosure of
what you hold, not a cryptographic attestation of who built it.

### Command line

`bin/candy-flappy` takes exactly two diagnostic flags; the table also covers
how other invocations behave (the game itself takes no arguments):

| Invocation              | Behavior                                        |
|-------------------------|-------------------------------------------------|
| `--version`             | print the stamped version line, exit 0          |
| `-h` / `--help`         | print usage, exit 0                             |
| unknown argument        | echo sanitised args + usage on stderr, exit 2   |
| killed by a signal      | exit `128 + signo` (the conventional shell code) |

`php examples/play.php` is the bare-`Program` path: it boots the same game and,
since flappy-56, answers `--version`/`--help` and refuses unknown flags like the
bin does; what stays bin-only is the `128 + signo` signal exit and the
pre-rename score migration — the example always exits 0 once its loop returns.

## Keys

| Key                  | Action                                                |
|----------------------|-------------------------------------------------------|
| `Space` / `Enter` / `↑` / `w` (either case) | Flap (the first flap also starts the run)  |
| Mouse click / touch tap | Flap (the first click also starts the run)      |
| `r`                  | Restart — after a crash or mid-flight; a qualifying mid-flight score settles first, landing on the ready card |
| `q` / `Esc` / `Ctrl+C` | Quit                                              |

Other `Ctrl`-combinations do nothing; `Ctrl+C` is the only chord the game
reads. Legacy byte-degradation excepted: on terminals without kitty-protocol
reporting, the control codes arrive as plain bytes indistinguishable from the
keys they collide with — `Ctrl+M`/`Ctrl+J` arrive as Enter and flap, `Ctrl+I`
arrives as Tab, which the game does not bind, and `Ctrl+[` is byte-identical
to `Esc`, so it quits by byte identity. Under kitty-protocol reporting all of
these arrive as distinct chords, which none of the bindings reads.

The board opens on a **ready card**: the bird hovers and the world is frozen
until your first flap, so launching never drops you into the floor. Quitting
or restarting (`q` or `r`) mid-flight with a qualifying score settles it onto
the leaderboard before the board resets — you do not have to die to keep your
best.

### Key bindings

The table above is the shipped default, not a compile-time constant: the
binary reads overrides from `.candy-flappy/keys.json` beside the scores file
(`$XDG_CONFIG_HOME` if set, else `$HOME/.config`). The file is a JSON object
mapping an action id — `flap`, `quit` or `restart` — to a non-empty list of
key tokens:

```json
{ "flap": ["space", "j"], "restart": ["backspace"] }
```

A token is a single character (`"j"`), a key name (`"space"`, `"enter"`,
`"up"`, `"escape"`, …), or a `ctrl+` chord (`"ctrl+c"`), case-folded when the
file loads. An override REPLACES that action's whole list; ids you do not
name keep their shipped binding. A token bound to two actions is refused at
load: dispatch is the fixed chain quit, then restart, then flap, so a shared
key would silently starve the lower action — and one colliding token drops
the file's EVERY override onto the shipped table (the same all-or-nothing
granularity as any other refusal), so bind each key once.

| Edge | What happens |
|------|--------------|
| No file | Byte-identical defaults; the game reads nothing at boot. |
| Malformed file | One stderr warning naming the problem, and the session boots on the shipped table — a bad file costs the session its overrides, not the game. One bad entry discards the whole file rather than applying half a map. |
| Non-regular file at the path | A directory, symlink or socket occupying `keys.json` is refused the same way — `lstat` judges the slot, never follows it. |
| Unknown key name | Refused at load (`"spce"` for `"space"` goes deaf with no on-screen trace, so it is a load-time error instead). |
| Duplicate token across actions | Refused at load naming the token and both actions — a shared key would silently starve the lower arm of the fixed dispatch chain (quit, then restart, then flap). |
| Unknown action id | Deliberately permissive: an id the game never dispatches loads fine and stays inert. |

`Support/Keymap.php` owns the contract (`Keymap::load`, `Keymap::table`,
`Keymap::actuates`), mirrored from candy-tetris. Both entry points read the
file: since candy-flappy-STEP-15 the example runner (`examples/play.php`)
threads the same warn-and-fallback load into `Game::start(bindings:)` the
bin does.

## Terminal requirements

The framed world needs a 62x21 viewport (`Game::MIN_COLS` x `Game::MIN_ROWS`
— the 60x18 world plus the border (two columns, two rows) and one status
row); on a wider, taller terminal the frame stays that size and the surplus
rows are simply unused.

- **Smaller viewport** — a plain "needs a 62x21 terminal" notice replaces the
  board and the world freezes (no ticks burn on an unplayable frame). Resize
  back and the game resumes in place; `r` never snaps the layout away.
- **`TERM=dumb` / no TTY** (`ColorProfile::NoTty`) — candy-flappy refuses to
  play with a plain message instead of spraying escape codes into a terminal
  that cannot render them. A launch whose stdout is not a terminal (pipe,
  redirect, `/dev/null`) is refused by the CLI itself before anything is
  drawn: a two-line message on stderr, exit 1, zero bytes on stdout.
  `--version` / `--help` still answer when piped, and a truthy
  `CLICOLOR_FORCE` / `FORCE_COLOR` plays into the pipe on purpose. A real
  terminal reporting `TERM=dumb` gets the in-band NoTty refusal frame
  instead: the CLI probes the capability once and that single answer gates
  the alternate-screen contract, so a dumb terminal is never switched away
  from its normal screen and its cursor stays visible.
- **ASCII-only terminal** (`ColorProfile::Ascii`, e.g. `NO_COLOR` on a real
  tty) — same layout in plain glyphs: `+--+` borders, `#` pipes, no emoji,
  no color.
- **Color posture** — the detected `ColorProfile` only gates the refusal /
  ASCII branch above. Once the game draws in color, every styled cell emits
  TrueColor SGR: there is no 16/256-color degradation step (flappy never
  calls `Style::setDefaultProfile()`), so a 16- or 256-color terminal shows
  whatever the emulator decides to do with the TrueColor bytes. The status
  hint collapses to a short form so no status line can exceed the window
  width.

The palette is hardcoded light-on-dark, and every ratio below is derived
from the constants in `src/Renderer.php` by `tools/contrast.php` — re-run
that script after a palette edit. Against the dark `#1a1b26` field the
amber bird reads 13.72:1, the green pipes 11.21:1 and the crash pink
5.89:1, while the `·` parallax dots sit at 1.37:1 — decorative scenery,
never information. The `#7d6e98` HINT ink carries both the status hint with
the keyboard instructions and the persistent best-score segment on the live
status row, and sits at 3.71:1 — below the 4.5:1 WCAG small-text line, so
low-vision players may struggle to read either. On white the playfield inks
collapse: the amber bird drops to 1.25:1 — effectively invisible — the
green pipes to 1.52:1 and the crash pink to 2.90:1, while the accent inks
hold up (HINT 4.61:1, DOT 12.44:1). The accents survive a light background,
the playfield colors do not, and no light-background palette is provided.
The remedy on a light terminal is therefore `NO_COLOR`, and it is a
readability rescue rather than a cosmetic opt-out: it selects the ASCII
posture above, which emits no SGR at all and draws every cell in the
terminal's own text color, so the board reads on any background. A dark
terminal theme remains the other remedy; there is no automatic background
probe (an OSC-11 query would be a `sugar-core` capability, not a flappy
edit).

Cell widths are computed by sugar-core's `Width::of`, which counts the
Ambiguous-East-Asian-Width glyphs the board chrome is made of — the `▓`
pipes, the `·` dots, the box-drawing border — as one cell. A terminal
emulator configured for ambiguous-width = 2 renders those same rows wider
than the cells counted (a wall row alone crosses ~124 columns on a 62-cell
frame) and the border desyncs: that is an unsupported posture, and the
structural cure — one fleet-wide width policy — sits elsewhere.

Play happens on the alternate screen (`ProgramOptions(useAltScreen: true)`,
DECSET 1049), so your normal scrollback is restored untouched on exit.

### Assistive technology

The board is a full-canvas continuous repaint on the alternate screen: every
tick redraws the whole playfield, so there is no stable text stream for a
screen reader to follow — the game is played by sight. The refusal and
too-small notices above are the only AT-tractable output, and they are plain,
static, folded copy precisely so. There is no high-contrast posture (the
measured ratios in the color paragraph are the honest answer, not a gap the
code hides), and there is no pause key: a run is live from the first flap to
the crash — an unfocused window freezes the world until focus returns, but
that is the loop standing down, not a control.

## Architecture

| File            | Role                                                                           |
|-----------------|--------------------------------------------------------------------------------|
| `Bird.php`          | Wraps a SugarSpring `Projectile` — gravity pulls it down, `flap()` resets vertical velocity to a fixed kick, and fall speed is capped at terminal velocity. |
| `Pipe.php`          | Single-column pipe pair; the open band is anchored on one center row (`gapY`), so for even gap heights it tilts one row toward the floor (`collides()` anchors `top = gapY - intdiv(h-1,2)`, `bottom = gapY + intdiv(h,2)`). Slides left one cell per tick.     |
| `TickMsg.php`       | Frame-tick message fired by the `game-tick` subscription timer (`Game::TICK_SECONDS`, 1/30 s exactly). |
| `Game.php` (Model)  | Pure-state world: bird + pipes + score + crashed flag. Injects PRNG closure for deterministic gap placements in tests. |
| `Renderer.php`      | Pure view — single playfield walk, ANSI-styled glyphs, rounded border.         |
| `PipeGenerator.php` | Generates pipes with variable gap height — gap shrinks as score increases, raising difficulty. Gap starts at 6 cells, shrinks by 1 every 5 points, floors at 3. |
| `Support/Keymap.php`  | The shipped key table (`Keymap::table`) plus the `keys.json` loader and dispatcher (`Keymap::load`, `Keymap::actuates`): strict about shape and vocabulary — a malformed file or a typo'd key name is a loud refusal the bin folds into a stderr warning and boots the defaults on — permissive about unknown action ids. |
| `Support/Version.php` | App-side consumer façade: carries the `TAG_PREFIX`/`CURRENT` identity, hands the running phar's path to the vendored `sugar-releases` `PharVersion` — the family's single stamp grammar since P3-8c — and so answers `--version` in the bin and the example; `tools/build-phar.php` gates every stamp through the same reader. |
| `Lang.php`          | i18n wrapper over the sugar-core base — every user-visible board and CLI string rides `Lang::t` through the 17-locale `lang/` catalog (exact → base → `en` → raw); the pre-catalogue autoload bail is the sole fixed-English line. |

The PRNG is injected as a `Closure(int $maxInclusive): int` so unit tests can pin the pipe layout to a specific sequence — the standard SugarCraft pattern. Runs are unseeded by design — the player-facing default is `random_int()` and no flag mints a seed, as in the heritage clones — so for a player the board history is the only determinism.

## Difficulty scaling

The pipe gap height adapts to the player's score:

| Score range | Gap height |
|-------------|------------|
| 0–4         | 6 cells    |
| 5–9         | 5 cells    |
| 10–14       | 4 cells    |
| 15+         | 3 cells    |

Gap shrinks by 1 every 5 points, bottoming out at 3 cells to keep the game playable. This is implemented by `PipeGenerator::gapHeightForScore()` and applied automatically when `Game` spawns new pipes via `PipeGenerator::pipe()`. The gap's center row is drawn from the injected PRNG inside `[3 + intdiv(h,2), HEIGHT - 3 - intdiv(h,2)]` (endpoints included), so a gap never touches the floor or ceiling rows.

Tuning is compiled in, deliberately: physics constants, tick rate and gap
bands are NOT configurable (key bindings are the shipped exception — see
Key bindings above). The leaderboard and the difficulty curve are one
coherent game; knobs would let a session claim scores the defaults could not
produce.

Scroll speed and pipe-spawn cadence are frozen by that ruling — classic
Flappy parity: pipes always slide exactly one cell per tick and always join
every `PIPE_EVERY` ticks. The single progressive-difficulty lever is the
shrinking gap; the score-scaled speed and spacing multipliers that research
§5.3 proposed stay deferred (see the shipped/frozen stamp in that section).

## Bird physics & tuning

The bird's vertical motion is a SugarSpring `Projectile` in the Y-down convention (positive velocity = falling). Three constants on `Bird` tune the feel for an 18-row playfield at 30 ticks/sec:

| Constant             | Value        | Role                                                        |
|----------------------|--------------|-------------------------------------------------------------|
| `Bird::FLAP_KICK`    | `-10.0`      | Upward velocity (cells/sec) applied by a flap.              |
| `Bird::GRAVITY`      | `18.0`       | Constant downward acceleration (cells/sec²).                |
| `Bird::TICKS_PER_SEC`| `30`         | Simulation rate baked into the projectile's `deltaTime`.    |
| World scroll         | 1 cell/tick  | Pipes slide left one column per tick — 30 cells/s at 30 ticks/s. |

Fall speed is clamped to `Projectile::TERMINAL_GRAVITY` (53 cells/sec) on
every tick — insurance that caps any pathological velocity state at under
two rows per frame. It never engages in ordinary play: the fastest
reachable fall across the 18-row world (a flap at the ceiling, then free
fall) peaks at √(10² + 2·18·18) ≈ 27.4 cells/sec, under one row per tick,
so the bird can never teleport through a pipe's gap un collision-checked.

The pacing choice is the core game-feel parameter. Upstream flapioca ticks at 5 Hz and slides one cell per tick — 5 cells/s of scroll, a game of patience; candy-flappy runs the same one-column-per-tick rule at 30 ticks/s — 30 cells/s, six times the pace, a game of flappy timing. A pipe joins the world every `Game::PIPE_EVERY` (18) ticks — new pipe at the right edge every 0.6 s, the first one reaching the bird's column about 2.3 s after the first flap (0.6 s to appear, then 52 columns at 30 cells/s). The difficulty curve is tuned against that faster clock: gaps shrink while pipes run, so the pressure comes from both at once.

## Crash rules

The game ends the instant any of three things happen, all handled identically:

- **Floor** — the bird's row reaches `Game::HEIGHT` (row ≥ 18).
- **Top wall** — the bird's row goes above the ceiling (row < 0). A hard flap into the top edge crashes just like the floor.
- **Pipe** — the bird's cell lands outside a pipe's open gap.

## Testing

```bash
composer install
vendor/bin/phpunit
```

### Snapshot tests

Game frame output is pinned via `sugar-testing`'s `assertGoldenAnsi` golden-file
snapshots (`tests/fixtures/*.golden`). Comparison is byte-exact and never
auto-rewrites: a differing golden fails. Any change to the ANSI playfield must be
intentional — to accept a new render, delete the fixture and re-run once with the
create-mode env var (`sugar-testing` only creates a golden when it is missing):

```bash
rm tests/fixtures/render-alive.golden
UPDATE_GOLDENS=1 vendor/bin/phpunit --filter GoldenRenderTest   # recreates
vendor/bin/phpunit --filter GoldenRenderTest                    # must pass with no env
```

## Scoring

Each tick, the score rises by one for every pipe that has just slid past
the bird's column — so surviving is scored, not flapping.

## High scores, config, and environment

On any finish — crash, `q` quit, or `r` restart — a score that earns a slot
on the board is written to `scores.json` under the config dir. The board
holds `Game::MAX_HIGH_SCORES` (10) entries: with a slot still open the run is
simply added; once all ten are full it has to beat the lowest entry to get
in. What the board shows is only the best: the 🏆 shout belongs to a run that
beats the current best, and no surface renders ranks 2-10 — the stored board
is future-facing (built, unreachable as of 2026-12-16, finding -026). The
whole-decade peek is a product follow-on, not shipped: `Game::MAX_HIGH_SCORES`
(:94), the persist-and-trim band (:480-489) and the public `Game::highScores()`
accessor (:366-368) already hold everything a `--scores` flag or an
end-screen board would consume, so the feature needs only a renderer and a
flag leg. The write
runs off the synchronous `update()` path via a `Cmd`, and a failed write never
breaks the game: an in-loop save gives up silently, an end-of-run save prints
one warning line to stderr.
sugar-core's `AtomicJsonFile` publishes the file (flock + temp-and-rename,
`0600` mode), never a bare truncate-write.

The board loads on the next `Game::start()`, and loading is forgiving. A
corrupt, unreadable, or oversized (over `Game::MAX_SCORE_FILE_BYTES`) save is
set aside as `scores.json.corrupt-<timestamp>` and play starts with an empty
board, so a bad file can never brick launch. On read, entries that are not
whole positive scores below `Game::SCORE_CEILING` are dropped. The write path
enforces the same ceiling, so no banked score can ever be dropped by the
next load — the rule bounds the board's declared score space
(reaching 100 000 means ~16.7 hours of flawless play); it is not a claim that
such a run is impossible.

- Save file: `~/.config/.candy-flappy/scores.json` (0600, atomic; a corrupt
  file is quarantined to `scores.json.corrupt-<timestamp>` instead of
  bricking launch).
- Lock sidecar: `.scores.json.lock` sits beside the save file and is
  **expected to persist** — it is `AtomicJsonFile`'s flock anchor, not litter.
  Deleting it after a successful write would race a concurrent instance that
  is already waiting on it, so it stays; the directory (0700) and both files
  (0600) are already mode-correct.
- Config base resolution: `XDG_CONFIG_HOME` if set, else `HOME/.config`. With
  neither set the game refuses to launch rather than guess.
- First-run rename migration (moved out of the intro, flappy-82): the first
  run of `bin/candy-flappy` migrates a pre-rename `.honey-flap` high-score
  directory automatically — the package was `sugarcraft/honey-flap` with
  namespace `SugarCraft\Flap\` until the 2026-10 rename — under the same
  config base the game itself uses. The example runner does not migrate.
- To reset the leaderboard: `rm ~/.config/.candy-flappy/scores.json`.
- Color posture follows `sugar-core`'s `ColorProfile::detect()`:
  `NO_COLOR` forces the ASCII posture — on a light terminal that is the
  readability rescue, not just a color-policy opt-out, because the TrueColor
  palette falls to a measured 1.25:1 bird floor on white while the ASCII
  board emits no color at all (see the color-posture paragraph under
  Terminal requirements); `CLICOLOR_FORCE` / `FORCE_COLOR` can
  force color on where detection would otherwise withhold color (and let the CLI draw into a
  pipe on purpose); a non-TTY stdout is refused by the CLI before launch
  (stderr, exit 1), and a `TERM=dumb` terminal gets the plain refusal screen.

## Dependencies

Runtime: PHP `^8.3`, [`sugarcraft/sugar-core`](https://packagist.org/packages/sugarcraft/sugar-core)
(program loop, messages, `Subscriptions`, `AtomicJsonFile`),
[`sugarcraft/sugar-colorprofile`](https://packagist.org/packages/sugarcraft/sugar-colorprofile)
(the detection chain `sugar-core`'s `ColorProfile::detect()` delegates to — this require is what makes the posture answer color; without it the call falls back to `Ascii`),
[`sugarcraft/sugar-style`](https://packagist.org/packages/sugarcraft/sugar-style)
(the styled-cell renderer), [`sugarcraft/sugar-spring`](https://packagist.org/packages/sugarcraft/sugar-spring)
(spring physics: the bird's flap impulse and gravity ride `Projectile`), and
[`sugarcraft/sugar-releases`](https://packagist.org/packages/sugarcraft/sugar-releases)
(`PharVersion`: the phar-metadata stamp grammar `Support/Version.php` consults and `tools/build-phar.php` gates against).
Development only: PHPUnit `^10` and [`sugarcraft/sugar-testing`](https://packagist.org/packages/sugarcraft/sugar-testing)
(`assertGoldenAnsi`).

## Credits & inspiration

Design antecedent: [kbrgl/flapioca](https://github.com/kbrgl/flapioca); SugarCraft is developed as a native PHP project.

<img src=".assets/icon.png" alt="candy-minesweeper" width="160" align="right">

# CandyMinesweeper

Minesweeper on the [SugarCraft stack](https://sugarcraft.github.io) — the PHP port family of the Charm ecosystem — for PHP 8.3+. Customizable board, iterative flood-fill, win / lose detection, vim-style movement, mouse support, mid-game save / resume, and a 16-locale interface.

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=candy-minesweeper)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=candy-minesweeper)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/candy-minesweeper?label=packagist)](https://packagist.org/packages/sugarcraft/candy-minesweeper)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->


![demo](.vhs/play.gif)

## How to play

**Numbers are the clue**: a revealed cell shows how many of its eight neighbors hide mines — the same rule the in-game help footer teaches on the first line, so a first-timer never has to guess what the digits mean.

**Win**: reveal every cell that is not a mine. Flags are survival notes — the win check counts revealed safe cells only, so a board can be won with zero flags and flagging every mine is neither required nor sufficient on its own.

**Lose**: revealing a mine ends the game on the spot — the board is graded, disclosing the mine you hit and the flags that were wrong. What remains is recovery: `r` to restart the same shape, `n` to pick a new board, or `L` to step back to your last save.

**Flags block reveal**: a flagged cell never opens — `Space`/`Enter` on one is a deliberate no-op, and a cascade stops in front of it too. Clear the marker first: `f` walks flag → `?` → clear, so a flag left on a safe cell costs you nothing but the extra press.

Difficulty presets are available via `Game::withDifficulty()` by passing a `Difficulty` case — `Difficulty::Easy` (9×9, 10 mines), `Difficulty::Standard` (10×10, 12 mines — the shape the CLI defaults to), `Difficulty::Medium` (16×16, 40 mines), `Difficulty::Expert` (30×16, 99 mines). This package is `candy-minesweeper/` inside the [detain/sugarcraft](https://github.com/detain/sugarcraft) monorepo — the badges above and every issue link point at that canonical copy.

> Formerly published as `sugarcraft/candy-mines` (renamed 2026-10); namespace `SugarCraft\Mines\` → `SugarCraft\Minesweeper\`. <!-- @rename-keep -->
> Nothing under the old name ships updates. <!-- @rename-keep -->

## Requirements

PHP 8.3+ with **ext-mbstring** and **ext-intl**. Both are load-bearing: the cell-width math that positions every glyph in the grid rides mbstring, and the locale machinery behind the 16-locale interface rides intl — sugar-core declares both in its own manifest (`composer.json:34-35`), so the **composer path enforces them transitively**: an install on a host that cannot provide them is refused before anything ships. The **phar path is different**: a downloaded `candy-minesweeper.phar` installs nothing through composer, so the binary carries its own boot preflight (`Support\Requirements`) — a missing extension is named on stderr (`candy-minesweeper requires ext-mbstring`) with exit 1 before the first frame paints, never a half-rendered board dying on an undefined function inside frozen vendor code. If the preflight ever fires, `php -m` shows what is missing; on Debian/Ubuntu the packages are `php8.3-mbstring` and `php8.3-intl`.

## Run it

**From a checkout** — the contributor path; per-lib vendor inside the monorepo directory:

```bash
composer install
./bin/candy-minesweeper                          # default 10×10, 12 mines
```

**As a dependency** — the player's path; a project-local install puts the game in your project's `vendor/bin`:

```bash
composer require sugarcraft/candy-minesweeper
./vendor/bin/candy-minesweeper                   # default 10×10, 12 mines
```

**Standalone phar** — zero Composer; one self-contained file:

```bash
wget https://github.com/detain/sugarcraft/releases/download/candy-minesweeper/latest/candy-minesweeper.phar
php candy-minesweeper.phar
```

Every form accepts the same options (spelled with the checkout path — substitute `./vendor/bin/candy-minesweeper`, `php candy-minesweeper.phar`, or your own copy):

```bash
./bin/candy-minesweeper 16 10                    # 16 wide by 10 tall — positional order is COLUMNS then ROWS
./bin/candy-minesweeper [width] [height] [mines] # custom board (validated — the rules are just below)
./bin/candy-minesweeper --easy | --standard | --medium | --expert
./bin/candy-minesweeper --pick                   # open the board picker first (also `-p`)
./bin/candy-minesweeper --version                # print the version and exit (also `-v`)
./bin/candy-minesweeper --help                   # usage (also `-h`)
```

Library use and worked wiring ship as a runnable example: `php examples/play.php`.

The phar is published under the `candy-minesweeper/latest` release tag; its real sidecar set is `candy-minesweeper.phar.sha256`, `candy-minesweeper.phar.sha256.sig`, `candy-minesweeper.phar.minisig` and `candy-minesweeper.phar.minisig.sha256` — the command that works today is `sha256sum -c candy-minesweeper.phar.sha256` (minisig verification ships wired for the self-updating apps only; this app carries no pinned key). **The phar channels are currently FROZEN:** the live `candy-minesweeper/latest` artifact is the build at `f1c90bb34` (2026-11-04), and new publish builds have been blocked fleet-wide since 2026-11-05; the versioned `v*` release train shares the same blockage. Until that blockage is cured, the Composer paths above are the only fresh channel. Once it is cured, builds additionally carry `…phar.commit` and `…phar.pins.json` provenance sidecars, and note that the dev matrix publishes push-AFFECTED apps — not literally every push.

## Arguments

`--pick` (or `-p`) opens the board picker — the same one `n` shows mid-game — as the first frame of the session: `1`–`4` start a preset, `c` opens the custom form, and `q`/`Esc` walk back to the plain 10×10 board underneath. It is opt-in — a bare launch is unchanged — and combining it with a preset flag or positional dimensions is refused (exit 1), because the picker is itself the choice of board.

A preset flag and positional dimensions are mutually exclusive: giving both is refused with exit 1 rather than silently dropping one of them, and giving two preset flags is likewise refused instead of letting the last one win. Any unknown option is refused with exit 1 and the usage text printed on stderr, rather than being ignored.

Custom board arguments are validated through `CustomDifficulty::fromInput()`: each side must be 2–50 and the mine count must leave a safe 3×3 first-click area (`1 ≤ mines ≤ width × height − 9`). Boards of fewer than 10 cells in total (2×2 … 3×3) are refused by a dedicated minimum-area message naming the floor — they pass the side checks but can never satisfy the safe-area cap, and the mine-count blame would name a number the player never typed. Out-of-range values exit with an error rather than starting a broken game. Give only width and (optionally) height and the mine count defaults to `max(1, intdiv(width × height, 8))` — an eighth of the board; the shipped 10×10 default's "12 mines" is that formula's result for 100 cells, not a hand-picked constant.

The board renders in full — there is no scrolling viewport — and the help footer fits 80 columns in every shipped locale (guarded by `FooterWidthGuardTest`); the fit counts glyphs the way the renderer's width math counts them, one cell each, so under an ambiguous-double-width terminal configuration the budgeted lines measured here can still wrap (see the ambiguous-width note under Keys). `Expert` (30×16) fits a standard 80×24 terminal exactly, with zero headroom: the toast channel — the resume hint announced at boot (see Save / resume) and every save/load/restart outcome — rides the single spare line inside that frame, so a standing toast never costs the board its rows. A board that does not fit is never clipped either: the fit is two-dimensional — the column budget is the board width plus the frame's border and gutter (4 cells), never fewer than the 22 columns the footer's wrap needs to be counted honestly, and the row budget counts the footer at its wrapped height on the live columns, so a terminal narrow enough to reflow the legend pays those extra rows in the budget instead of an over-painted frame. Launching below either budget prints a translated refusal naming the dimension that falls short and exits 1, and a mid-game shrink replaces the whole frame with the same notice (movement, reveal and flagging go dead rather than fire blind) until the window grows back. The only motion in the game is the 1 Hz clock tick repainting the status line; there is no way to freeze it. **Reduced motion** (`REDUCE_MOTION` / `PREFERS_REDUCED_MOTION` — the fleet pair sugar-colorprofile's `Probe::reducedMotion()` reads for sugar-spring and sugar-overlay) is honored by nothing in this game and has nothing to honor against: no animation, transition or easing ships in the frame, and neither motion-carrying library is a dependency, so the preference has no timed motion to suppress. Resize-aware viewport fitting is open product work.

## Stats persistence

Stats persistence is opt-in. Set `CANDY_MINESWEEPER_STATS=/path/to/stats.json` and each completed game records its outcome — games, wins, best time — per preset through `DifficultyStats`, surviving across sessions; without the variable the game stays entirely in-memory. Every recorded number has a screen: the in-game status line names the preset and its best time, and the new-game picker (`n`, or `--pick` at launch) puts each preset's games, wins and win-rate on its row — with the variable unset, neither segment appears. Three laws hold of the recorded numbers:

- **The tally follows the board's shape, not how you reached it.** `16 16 40` on the command line matches `Medium` and tallies just like `--medium` would, and the default 10×10/12 board is the `Standard` preset, so default games count too. Only boards whose shape matches no preset are played without recording — best times are per-preset, and a mixed-size bucket would make them meaningless (unmatched games still freeze the end-of-game clock, so `elapsed()` reports the real time).
- **A restored game never sets a best time.** `L` re-anchors the timer from the save file, so restored sessions record games and wins but are ineligible for best times and the `NEW BEST` badge — restarting from a save cannot launder a record run.
- **The clock is wall-clock and there is no pause.** An AFK spell or a suspended laptop inflates a game in progress, and because a best time is a minimum, one inflated first entry shadows a preset's bucket until a genuinely faster run beats it. Parallel instances sharing one file resolve to last-writer-wins: each save is flock-guarded and whole, but an earlier instance's tally can be overwritten — point them at separate paths.

The pre-rename variable `CANDY_MINES_STATS` is still read, with a deprecation warning. <!-- @rename-keep -->

## Keys

| Key                | Action                           |
|--------------------|----------------------------------|
| `↑/↓/←/→` or `hjkl`| Move cursor                      |
| `Home` / `End`   | Jump to the start / end of the row |
| `PgUp` / `PgDn`  | Jump half a board height up / down |
| `Space` / `Enter`  | Reveal cell                      |
| `f`                | Cycle marker: flag → question (`?`) → clear |
| Left-click         | Reveal cell (mouse)              |
| Right-click        | Toggle flag (mouse)              |
| `c` / middle-click / double-left-click | Chord — reveal a number's ring once its flags match exactly (see Chord click below) |
| `S`                | Save the live game to the slot   |
| `L`                | Load the saved game              |
| `r`                | Restart with new mines           |
| `n`                | New game — pick a preset (1-4) or type a custom board (c) |
| `q` / `Esc`  | Quit (asks once on a live, unsaved board — see below)  |
| `Ctrl+C`     | Quit — always immediate (the terminal contract)        |

**Mouse rows have keyboard twins.** Left-click reveals exactly as `Space`/`Enter` does, right-click walks the same `f` cycle (flag → `?` → clear), and middle-click / double-left-click chord exactly as `c` does — the pointers are a shortcut, not a second control surface, so a host that never delivers mouse rows (see the mouse-mode note below) costs the player nothing but the shortcut.

A plain launch plays the classic 10×10/12 board without a pre-launch picker:
the first frame stays one keypress away on any working terminal, while every
other shape — presets and a custom digit form — is one `n` away, live or
after the banner, with no shell round-trip.

**Question marks** (the third marker): `f` walks a cycle — flag → `?` → clear —
and the right-click walks it with the keyboard. `?` is your own memo that "I
suspect a mine here but I don't want to commit a flag". Memos are free and
uncapped: they never count as flags for the mine-count cap, and the `F → ?`
step hands its flag slot back the moment it lands (only the plain→flag step
is ever refused). A `?` never participates in chording — flags are what the
number reads — and revealing a questioned cell retires the memo with it.
On a lost board a questioned *safe* cell keeps its `?` (it spoiled nothing),
while a questioned *mine* is overpainted by the mine-ink `*` disclosure: the board's
final grade outranks your notes.

Ctrl- and Alt-modified letters are inert (only Ctrl+C quits), so editor
muscle-memory cannot restart or save the game by accident. The exceptions are
terminal byte aliases, not chords this game binds: some key combinations are
transmitted as the plain Enter/Escape bytes — Ctrl+J and Ctrl+M (and Alt+J
and Alt+M on emulators that route them as control bytes) arrive as 0x0A/0x0D
and reveal like Space, and Ctrl+[ arrives as 0x1B and quits like Esc. That
folding lives in the terminal's keyboard encoding, ahead of any application —
inherent to raw-mode TTYs, not a bug and not a binding. What the gate
guarantees is the modified-LETTER promise: Ctrl+S, Ctrl+R, Alt+L and the rest
of the editor-reach set steer nothing.

Quitting is never silently lossy: the first `q`/`Esc` on a live board whose
mines are not yet in the savegame slot sets a confirm toast — a second press
quits, any other move clears it. The new-game picker and the custom-board form
answer the same law: the first preset digit or form submit on a live, unsaved
board is refused with that same toast, and the next press starts the board it
names. Finished boards and unspoiled ones exit — and swap — on the first
press, and `Ctrl+C` keeps its instant terminal exit.

Flag placement follows the classic rulebook: once the flags equal the mine
count, another flag is refused (un-flagging stays free, and the room an
un-flag opens is immediately usable). A board that somehow carries more
flags than mines — a hand-restored savegame — reads a negative remaining
counter rather than a false zero, so the impossibility shows before the
wrong-chord detonation does.

**Remapping.** The gameplay keys above are a named table of fourteen actions
(`Keymap::MAP` in `src/Support/Keymap.php`), and users may retune it by
writing `$XDG_CONFIG_HOME/candy-minesweeper/keys.json` (the same directory as
the savegame slot; `CANDY_MINESWEEPER_KEYS_FILE` overrides the path). The
shape is `{"action": ["chords"]}` and the law is REPLACE: an entry swaps that
action's whole chord list, so a retired chord stops working:

```json
{"reveal": ["x"], "flag": ["g"]}
```

An unknown action, a malformed chord, or an unreadable slot means the whole
file is ignored with a loud stderr warning and the defaults stand — a keymap
never half-loads. Three surfaces are fixed on purpose: `S`/`L` stay uppercase
literal gates outside the map (the binding registry folds characters to
lowercase, so an uppercase chord could never arrive through it — dated
decision 2026-12-11), `Ctrl+C` keeps its instant terminal contract, and the
structural typing inside the preset picker and the custom-board form (digits,
`Tab`/`Enter`, `Backspace`) is editing, not a remappable verb.

Mouse support installs SGR cell-tracking (`MouseMode::CellMotion`), so a click
plus drag also reports motion rows, not just button presses. Terminals or
multiplexers that do not honor the mode simply never deliver mouse rows —
the game stays fully playable on the keyboard, and the absence is silent.

Flagged cells render as a bold gold `F`. Once the board is blown, a wrong flag shows as `✗` and missed mines light up in the mine ink — hot pink `0xff5f87` on the dark palette (the count-8 digit's own hue, which `Renderer::ADJ_COLORS`'s legibility record names hot pink, never red) and red `0xbe123c` on the light-console twin — and the `*` glyph carries the grade on either arm. The cursor rides reverse video, and the counts ride on the digit glyphs themselves — never on color: the number palette is reinforcement, so board semantics survive even where adjacent-count hues are hard to distinguish. Hidden cells wear a width-safe colon `:`, which is why an East-Asian-ambiguous-double-width terminal configuration no longer doubles the playfield itself. What those terminals still widen to two cells: the footer separator `·`, the arrow hints, and the rounded border — so the footer's 80-column fit (measured under the renderer's own width model, which counts every glyph one cell — sugar-core `Width::of` deliberately does not apply ambiguous width) can wrap on such configurations; a narrow-ambiguous terminal setting is the advised fix. The color-downgrade boot (NO_COLOR / CLICOLOR=0 / TERM=dumb) additionally switches to the narrow glyph set — wrong-flag `x` and an ASCII `+` border — and the post-mortem legend then teaches exactly the marks that bin paints; a full-color terminal keeps the `✗` dingbat and the rounded border.

## Save / resume

`S` writes the live game to a single save slot; load works at any point — `L` restores even after a win or loss, so you can replay the exact board you saved — while saving is refused once the board is over, leaving your slot untouched with the last live position it held — and that refusal speaks too, answering `S` with `game over — r to restart`. The player's message set for this feature is complete and plain: `game saved`, `save loaded`, and `board restarted` (the `r` toast) for successes; `save failed`, `no save to load`, and `save refused (unreadable or tampered)` for the refusals; the `game over — r to restart` refusal above; and the boot hint `a save is waiting — press L to load it` that greets a returning player on frame one. The slot records the full live mine layout, not just your progress — it is an answer key for the board, so treat the file as private if you sync dotfiles.

The slot is `$XDG_CONFIG_HOME/candy-minesweeper/savegame.json` when `XDG_CONFIG_HOME` is set and `~/.config/candy-minesweeper/savegame.json` otherwise, written mode `0600` through sugar-core's `AtomicJsonFile` (flock sidecar, temp + `fsync` + rename — a crash never yields a half-written save). The payload wraps `Board::layoutString()`'s versioned JSON with cursor position and elapsed time; `Board::fromLayoutString()` re-validates every shape and refuses tampered or foreign-version payloads, so a hand-edited slot degrades to "load refused, game untouched" instead of a corrupt board. With `HOME` unset, or an unreadable slot, save and load stay non-fatal no-ops — announced with one of the failure toasts quoted above, never silent — the game never dies over its save file.

Color degrades gracefully: with `NO_COLOR` set, `CLICOLOR=0`, or `TERM=dumb`, the renderer drops to plain text through sugar-core's color profile — counts stay visible as digits, the board paints its narrow glyph set, and the game remains playable without ANSI styling. Two honest caveats: the cursor's ONLY rendering is reverse video, so on a target that ignores SGR entirely the position marker is invisible — the numbers and marks survive, where you are does not, and a terminal honoring at least reverse video is the practical floor for keyboard play; and the always-on help legend is dim lavender (≈3.7:1 against the dark demo background, below WCAG-AA for body text — that measured ratio is pinned by the dark leg of the palette contrast guard, so the disclosure cannot rot). For both, `NO_COLOR` is the in-house remedy: it paints every line in your terminal's own ink, which is the highest-contrast configuration available — the legend and, on any terminal that honors basic attributes, the cursor included. `FORCE_COLOR` / `CLICOLOR_FORCE` work the other way, asserting color to a host that misdetects as dumb. A light console that declares itself via `COLORFGBG` (a `…;7` background — the classic xterm report) paints darkened twins of every ink instead, each clearing 4.5:1 contrast against white; hosts that never declare light — the overwhelming default — render byte-identically to the dark palette.

**Screen readers.** Board state — the cursor, hidden cells, counts, flags — is conveyed only through the visual frame: this is a cell-grid TUI with no text-dump or announcement mode, so a screen reader sees the status and banner prose but cannot traverse the grid. Keyboard-only play works, and the color-independent semantics above (digits, `F`, `:`, reverse cursor) work without hue, but assistive board access is open product work, not an existing feature this README forgot to mention.

## Language

The interface follows your locale. The binary enables `T::setLocale(T::detect())` before the program starts (`LC_ALL` → `LC_MESSAGES` → `LANG`, `C`/POSIX falling back to English), and every visible string — the mines/flags/remaining/time status line, the win and lose banners, the help footer, the new-game picker and its custom-board form — routes through `Lang::t`. Sixteen locales ship in `lang/` (ar, cs, de, en, es, fr, it, ja, ko, nl, pl, pt, pt-br, ru, tr, zh-cn); the English file is the source of truth and `LocaleParityTest` fails if any locale drifts in key set or order. In right-to-left locales the legend keeps its PHYSICAL vocabulary: the arrows name the arrow keys (up, not "forward"), `hjkl` stays Latin, and the board never mirrors — expect the key tokens to sit inside RTL text as embedded runs, exactly as a bidi-correct terminal renders them.

The sixteen files cover 16 of the 17 codes [`LOCALES.md`](https://github.com/detain/sugarcraft/blob/master/LOCALES.md) recommends — the roster lives at the monorepo root, outside this package, so it is cited by URL and resolves from a standalone install too. `zh-tw` is a deliberate exclusion: the house rule adds a regional file only where the wording genuinely diverges, and at this app's copy scale traditional Chinese does not diverge in wording from the shipped simplified file. No bare `zh` base file ships either, so the chain a `zh-tw` user actually walks is `zh-tw` → `zh` → `en`: Traditional-Chinese readers meet English, never simplified text, until a divergent `zh-tw.php` lands. Value style follows target-language convention: the English toasts and banners are deliberately lowercase while locales that capitalise their sentence-style copy do so in their own files — consistency is per-locale, not cross-locale. Each locale also keeps one grammatical register across its `ui.*` strings (cs and tr use informal imperatives, de impersonal infinitives), so the address a player meets in a toast never shifts from the one in a banner.

## Architecture

Pure-state classes plus the runtime Model, renderer, UI helper, and persistence:

| File                    | Role                                                                                              |
|-------------------------|----------------------------------------------------------------------------------------------------|
| `Cell`                  | Value object — mine / revealed / flagged / adjacent count                                          |
| `Board`                 | The grid + every transition (reveal, flag, flood-fill, chord). Win detection is O(1) via `revealedCount` counter. Serialises to versioned JSON for mid-game save/load. |
| `Game` (Model)          | The TEA model — cursor, key routing, game flow, timer; timer and tally law in the notes below the table |
| `Difficulty`            | Enum of the four presets — dimensions and mine counts, plus `fromDimensions()` shape lookup       |
| `Stats`                 | Immutable difficulty stats — games, wins, best time per preset                                    |
| `DifficultyStats`       | Atomic JSON persistence wrapper — delegates to sugar-core `AtomicJsonFile` (flock sidecar, temp + `fsync` + rename) |
| `Lang`                  | i18n facade — `Lang::t($key, $params)` over sugar-core's `T`, the lookup the Language section rides |
| `TickMsg`               | The 1 Hz clock tick message the status timer subscribes to                                        |
| `vendor/sugarcraft/sugar-releases/src/PharVersion.php` | Resolves the version stamp (the hand-copied `src/Support/Version.php` retired onto this shared class): the phar's embedded `metadata['version']` when running from a phar (release `x.y.z` or an honest `dev-<sha>`/`dev-build` stamp), falling back to the compiled `CURRENT`; the same grammar `tools/build-phar.php` validates every stamp against. |
| `Ui/CustomDifficulty`   | Validated custom board dimensions — rows (2–50), cols (2–50), mines (1 to rows×cols−9), and a minimum 10-cell area rule that refuses sub-10 boards (2×2 … 3×3) by name before any mine logic. Error messages name the violated bound. Throws i18n-aware `InvalidArgumentException` on constraint violation. |
| `Renderer`              | Pure view function. SugarStyle `Style` + `Border::rounded()`                                   |

The `Game` model carries the law behind its terse row: the sub-second timer (`microtime(true)`) advances on screen via the 1 Hz `TickMsg` subscription, armed only by the first successful reveal or chord — flagging and no-op keypresses never start it, and the status time runs without further keypresses. The win/lose transition records the result into `Stats` (boards whose shape matches no preset freeze the clock but tally nothing; save-restored clocks never fold a best time), persisted through `DifficultyStats` when the opt-in stats path is set. `S` / `L` write and restore the single-slot savegame.

The first reveal is always safe — mines are placed only after click 1. The normal rule excludes the clicked cell and its whole 3×3 neighborhood, so the player gets a non-trivial flood-fill on every game; at edges and corners the zone truncates to the cells that exist on the board — 6 or 4 guaranteed-safe cells instead of 9. The fallback rule covers dense boards that cannot afford the full exclusion: only the clicked cell itself is kept mine-free (its neighbors may hold mines), and every requested mine is still placed so win detection stays reachable. Falling into the fallback takes more mines than any CLI or picker game can carry — the −9 cap on custom mine counts always leaves room for the full safe zone — so this is a library-only regime for hand-built boards.

**Chord click** (`c` / middle-click): when a revealed number has exactly the right number of flagged neighbors, chording reveals the neighbors your flags say are clear — the flagged cells stay flagged, and if any of those flags is wrong the chord detonates on it. This follows the classic left+right simultaneous press, tightened against its go-sweep transcription in three ways: the flags must match the number **exactly** (the antecedent swept at `adjFlags >= adjMines`, so over-flagging still fired the sweep — here an over-flagged number is refused with the same toast as an under-flagged one), a revealed zero is not chordable (the antecedent swept at `0 >= 0`, but a zero's flood already cleared its ring, so a chord there could only fake a move), and the chord lives on `c`/middle-click/double-left-click — re-pressing Space/Enter on a satisfied number is a pure no-op here, not the antecedent's re-sweep. **Double-click**: two left presses on the same revealed number within ~300 ms chord — the middle-click gesture for trackpads, most macOS terminals and touch, where a middle button does not reliably exist. The first press still resolves immediately (reveal, or the no-op it always was), so the primary action pays no latency; the window measures from press to press, and the keyboard `c` remains the deterministic path.

**O(1) win detection**: `Board::isWon()` compares `revealedCount` (the number of non-mine cells revealed) against `width × height − mineCount`. Win detection is constant-time regardless of board size — no full-grid scan on every move.

**Save / restore mid-game**: `Board::layoutString()` produces a versioned JSON payload keyed `{v:1, w, h, m, p, e, r, c}` — version, width, height, mine count, mines-placed flag (the deferred first-click placement), exploded flag, revealed count, and the per-cell grid. `Board::fromLayoutString()` rebuilds a fresh, fully-valid `Board` — the mine count and revealed count are recomputed from the reconstructed cell grid rather than trusted from disk (the serialised `r` field is ignored on load), so a hand-edited count cannot desync the O(1) win check. This is the exact format the in-game `S` / `L` save slot uses (see Save / resume above), so sessions suspend and resume for real.

## Demos

### Gameplay

![play](.vhs/play.gif)

### Flagging

![flagging](.vhs/flagging.gif)

## Shared foundations

The minefield renderer builds output via [sugar-cellbuffer](https://github.com/detain/sugarcraft/tree/master/sugar-cellbuffer), and mouse hit-testing via [sugar-mouse](https://github.com/detain/sugarcraft/tree/master/sugar-mouse): the frame sent to the terminal is deliberately built UNMARKED (zone sentinels would leak onto screen and inflate the box), and a throwaway marked copy of the same layout — each cell tagged with `Mark::zone("cell:$row:$col", $glyph)` — feeds `Scanner::hit($x, $y)` so a click maps directly to a cell address. `Renderer::resolveClick()` decodes that hit into `[col, row]`. Snapshot tests via [sugar-testing](https://github.com/detain/sugarcraft/tree/master/sugar-testing) pin canonical game states (first-click safe area, cascade reveal, win overlay). The custom-board form's per-field digit law rides [sugar-forms](https://github.com/detain/sugarcraft/tree/master/sugar-forms) `Validator\Pattern` objects — the shared form vocabulary owns the typing rules (`{1,2}`/`{1,2}`/`{1,3}` digit shapes derived from `CustomForm::MAX_DIGITS`) while the minesweeper renderer keeps its own compact chrome.

## Test

```bash
composer install
vendor/bin/phpunit
```

## Differences from the antecedent

The design antecedent [`maxpaulus43/go-sweep`](https://github.com/maxpaulus43/go-sweep) was transcribed, not cloned — the full parity record lives in `docs/old/repo_map/sugarcraft_candy-minesweeper.md`. The rows that still hold at this commit, updated:

| Aspect | go-sweep | candy-minesweeper |
|---|---|---|
| Language | Go | PHP 8.3+ |
| Framework | Bubble Tea | sugar-core (ReactPHP) |
| First-click safety | TODO comment (unimplemented) | **implemented here** — deferred placement with a 3×3 safe zone (dense-board fallback: clicked cell alone) |
| Win detection | O(n) grid scan | O(1) via `revealedCount` |
| Mine placement | Shuffle all cells upfront | Deferred until first click, safe-zone exclusion |
| Recursion | Recursive `sweep()` | Iterative `floodReveal()` (stack-based) |
| Chord rule | Satisfied at `adjFlags >= adjMines`, revealed zeros chordable, re-pressed sweep key chords | Tightened — exact `===` match, revealed zeros not chordable, chord only on `c`/middle-click (`Board::chord()`) |
| RNG | `rand.New(rand.NewSource(time…))` | Injectable `Closure(int):int` |
| Board representation | Mutating `[][]cell` | Immutable `list<list<Cell>>` |
| Serialization | None | Versioned JSON — the in-game `S` / `L` slot uses exactly this format |
| i18n | None | 16 locales |
| Stats persistence | None | `DifficultyStats` atomic JSON, opted in via `CANDY_MINESWEEPER_STATS` |
| Timers | Integer seconds only | Sub-second via `microtime(true)`, shown by a 1 Hz `TickMsg` |

Added with no transcribed upstream counterpart: the `Standard` 10×10 / 12 plain-boot shape and the `n` new-game picker (presets plus the custom-board form), the versioned save payload above, and light-console color degradation.

## Credits & inspiration

This app is a native PHP project; its design antecedent is the Go minesweeper [`maxpaulus43/go-sweep`](https://github.com/maxpaulus43/go-sweep) (itself part of the Go [Charm](https://github.com/charmbracelet) ecosystem, which shaped SugarCraft's terminal-toolkit ambitions more broadly).

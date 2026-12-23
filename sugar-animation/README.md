<img src=".assets/icon.png" alt="sugar-animation" width="160" align="right">

# SugarAnimation

> Formerly published as `sugarcraft/candy-flip`; renamed 2026-10, with the namespace moving `SugarCraft\Flip\` → `SugarCraft\Animation\`. <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-animation)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-animation)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-animation?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-animation)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->


![Terminal recording of examples/play.php animating a synthetic GIF through both render presets](.vhs/play.gif)

SugarAnimation is an ANSI/GIF animation toolkit on the SugarCraft stack for PHP 8.3+. It decodes a `.gif` on disk via `ext-gd`, downsamples each frame to a configurable cell grid, and renders the animation in 24-bit color — the `solid` preset paints full cells with 24-bit background color (space glyphs), the `density` preset picks ASCII glyphs from a luminance ramp and carries the color as a 24-bit foreground.

Separately, it plays back `.ansi` ANSI-art documents — parse, catalog, and timer-free frame pacing (see [ANSI art playback](#ansi-art-playback-ansiart--artlibrary--artloop) below). `.ansi` playback needs no GD at all.

```bash
composer require sugarcraft/sugar-animation
```

Used by: **candy-gifview** (viewer CLI), **candy-top** (logo `.ansi` playback through `AnsiArt`/`ArtLibrary`/`ArtLoop`), **sugar-image** (bounded GIF ingress via `Decoder::decodeBytes`), **candy-image** (GIF playback CLI through the `Decoder`→`Player`→`Renderer` flow, as in the example below), **candy-vcr** (GIF encoding delegated to the canonical `GifEncoder`/`GifFrame` via `Encode/PhpGifEncoder`), **sugar-dashboard** (time-addressable GIF presenter `Components/Media/AnimationPresenter`), and **sugar-video** (`Decode/GifDecoder` wraps `Decoder::decodeBytes()` to feed frames to the video player).

Want a ready-made viewer command? **candy-gifview** is the CLI front end built on this library, shipped as its own package ([source](https://github.com/detain/sugarcraft/tree/master/candy-gifview)):

```bash
composer require sugarcraft/candy-gifview
```

```bash
candy-gifview my-animation.gif         # solid preset (default)
candy-gifview my-animation.gif density # ASCII luminance ramp
```

## Playing a GIF

The headline GIF→Player flow is a five-line core — decode the file to a cell grid, hand the frames to a `Player`, run it as a program:

```php
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Player;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;

$animation = Decoder::decodeFile('my-animation.gif', cellsW: 60, cellsH: 18);
$player = Player::new($animation->frames());

(new Program($player, new ProgramOptions(useAltScreen: true)))->run();
```

This needs `ext-gd` and a terminal: without a controlling terminal (stdout not a TTY) a run like this is headless-only — it decodes but cannot play — exactly the disclosure `examples/play.php` prints in (it reports the frame count and exits instead of launching the UI). Size `cellsW`/`cellsH` to your surface: the grid is fixed at decode time, resizing clips, it never re-scales. `examples/play.php` models the adaptive shape of that sizing: `Renderer::adaptiveSize(reservedRows: 1)` queries the TTY once and its rows/cols answer both the decode grid and the render budget — on a non-TTY stdout it answers the documented `FALLBACK_ROWS` x `FALLBACK_COLS` box (23x80) instead of throwing.

### Which entry point

Four public doors over one walk, two ingress shapes x two result shapes (sugar-animation-016):

| Door | Ingress | Returns | Status |
|------|---------|---------|--------|
| `Decoder::decodeFile($path, cellsW:, cellsH:)` | path | `DecodedAnimation` — `frames()`, `loopPlays()`, `truncated()`, `stopReason()` | **modern** — the canonical file entry |
| `Decoder::decodeBytes($bytes, cellsW:, cellsH:)` | bytes | `Generator<Frame>`, streamed lazily | **modern** — the canonical bytes entry |
| `Decoder::decodeBytesWithMeta($bytes, cellsW:, cellsH:)` | bytes | `DecodedAnimation` | **modern** — the value twin of `decodeFile()` |
| `Decoder::decode($path, cellsW:, cellsH:)` | path | bare `list<Frame>` | **legacy** — `@deprecated` (2026-12-21), removal at 1.0.0; use `decodeFile()` and `->frames()` |

The doors are defined in terms of each other, never re-implemented: `decodeFile()` is `decodeBytesWithMeta()` over the bytes `readFile()` audited, and `decode()` is `iterator_to_array()` over `decodeBytes()` — `DecodeBytesParityTest` pins those equalities.

## Requirements

- PHP 8.3+ (`declare(strict_types=1)` codebase, sugar-core TEA stack).
- `ext-gd` for the GIF path only. Without it every `Decoder` entry point throws a loud `RuntimeException` ("sugar-animation: …") — the `.ansi` playback side (AnsiArt/ArtLibrary/ArtLoop) never touches GD.
- The cell grid is fixed at decode time: resizing the terminal clips the already-decoded art, it never re-scales. The Player's status overlay is width-clamped to the renderer's column budget — progressively: ASCII arrows below 82 columns, then the hint tail dropped, then the core truncated — so narrow terminals stop wrapping. Playback still looks its best at 82+ columns, where the full arrowed hint fits untouched; headless decoders should size the grid to their host surface with that in mind.

## Player keys

| Key                | Action                              |
|--------------------|-------------------------------------|
| `Space`            | Pause / resume                      |
| `←`                | Step back one frame                 |
| `→`                | Step forward one frame              |
| `d`                | Toggle solid ↔ density preset       |
| `q` / `Esc` / Ctrl+C | Quit                            |

The keys are fixed — there is no rebind API. A host that wants different chords must intercept or synthesize messages before they reach `Player::update()`.

## Terminal support

Both presets always emit 24-bit truecolor SGR (`38;2;…` / `48;2;…`). There is no 256-color fallback ladder and no `NO_COLOR` / monochrome mode: on a terminal without truecolor the cells degrade (often to default colors), and `density` stays legible there — it is the better preset. On `TERM=dumb` or otherwise capability-poor terminals expect raw escape sequences rather than adapted output.

The `.ansi` side has its own fallback: `ArtLibrary` resolves a slug through a depth cascade — the requested depth falls back to its adjacent depth, then the far one — picking a pre-authored variant that matches the detected `ColorProfile` instead of re-coloring at runtime.

## Reduced motion

The library is config-free by default — `Player::new()` and `init()` never read the environment, so autoplay is autoplay unless the host says otherwise. That say-so is `Player::withReducedMotionAutoplayPause()`: the one door that consults the reduced-motion conventions — the `REDUCE_MOTION` / `PREFERS_REDUCED_MOTION` environment variables, the GNOME/GTK `gtk-enable-animations` setting (`$XDG_CONFIG_HOME/gtk-3.0/settings.ini`) and the KDE `kdeglobals` animation keys (`[KDE] AnimationDurationFactor`, `[KDE] animate`) — and starts the `Player` paused when any of them asks for reduced motion: frame 0 on screen, nothing moves until `Space`. Passing `false` opts out explicitly (the environment is not consulted at all), and `Player::reducedMotionRequested()` exposes the probe on its own with hermetic overrides. Auto-pausing every host that never called the door is deliberately not the default — that inversion is an owner call, not a library one. A host that opts out (or a user of a host that never opted in) still has the manual mitigations: construct the `Player` paused (`Player::new($frames, paused: true)`), step manually with `←`/`→`, slow the cadence with `withFixedFps()` below the source frame rate, and bound the run with `playOnce()` / `withMaxSeconds()`.

## Localization

Host-facing refusals and decode errors route through sugar-core `Lang` in the single `sugar-animation: …` voice, with translations shipped for every locale in `lang/` (see the repo's `LOCALES.md`). The line is drawn by audience, not by exception class: developer-facing programmer-error asserts — the `LogicException`s in `Frame.php` (canvas-capture misuse) — stay raw English, because they name a call-site bug a human reads in a stack trace, not a message a terminal shows a user. The Player's one-line status overlay is localized too — counter, preset name, playback state and the hint tail all ride `Lang` keys (`player.*`), which `LangTest`'s key-parity census keeps present in every locale. What is locale-invariant is the key BINDING: `Space` pauses, `d` cycles presets and `q` quits in every locale, and `d` and `q` ride the hint literally in all 16 catalogs — but the space-key label itself is localized (`スペース`, `Пробел`, `Leertaste`, … in 15 of 16; only English keeps `space`). The width clamp itself never moves.

## ANSI art playback (AnsiArt / ArtLibrary / ArtLoop)

`.ansi` art documents (SGR-escaped text, optionally a multi-frame redraw
stream) parse into a cell model — one `AnsiCell` (glyph + canonical resolved
SGR state, accumulated ECMA-48-style across rows and frames like a real
terminal) per codepoint — that hosts paint into any surface, or replay
verbatim via `AnsiArt::sgrText()`. `ArtLibrary` catalogs a directory of
`logo-<slug>[-skinny][-anim]-<16|256|tc>-<WxH>.ansi` files and resolves a slug
at the terminal's detected color depth with a kind/depth cascade (wide form
preferred; the depth leg falls back per the cascade described under
Terminal support). `ArtLoop` is pure pacing math:
no timers, `frameAt(elapsedSeconds)` maps wall-clock offset to frame index.

Three doors answer a host that knows what it wants:

- `pick($slug, $depthTag)` — the cascade resolve, `?AnsiArt`.
- `pickFitting($slug, $depthTag, $maxW, $maxH)` — the same cascade with one
  extra door per rung: the rung's `WxH` (read off its file name, already in
  the index, so a rung that is too big costs no parse) must fit the box. A
  host with a tight layout gets the next rung down instead of art it then
  has to clip itself.
- `entries()` — the catalog as `LibraryEntry` values (`slug`, `path`,
  `depth`, `animated`, `skinny`, `width`, `height`), the same fields the
  cascade keys on.

**Miss polarity.** Every rung's cascade names the other two depths, so a
slug that is in the catalog at all resolves at *every* tag: "right slug,
wrong depth" is not a reachable miss. That leaves one reason per null —
`pick()`'s null means the slug is absent, `randomSlug()`/`pickRandom()`'s
means the catalog holds no cascaded slug at all (an empty or junk-only
directory) — and an unknown depth tag or an out-of-range `$rng` result
throws rather than returning null. `pickFitting()` is the one door with two
reasons; `pick()` is the tell that separates them, since a slug `pick()`
resolves but `pickFitting()` refuses is a design that exists and simply does
not fit. `ArtLibraryTest` pins each kind.

Manifest enrichment is a mint, not a mutation: `withManifest($jsonlPath)`
returns an enriched **copy** and leaves the receiver untouched.
`mergeManifest()` still works — it enriches in place and returns `$this` —
but is `@deprecated` (2026-12-21) as the lib's last observable-aliasing
shape, and removal is a 1.0.0 event. Both keep the same tolerance: an
absent, unreadable, oversize (past 4 MiB) or malformed manifest is skipped
like it was never there.

`AnsiArt::width()` counts codepoints, not painted columns: the model is
codepoint-per-cell with no grapheme clustering and no glyph-width
interpretation, so a wide CJK/emoji glyph occupies two terminal columns but
one cell here (`fromString("漢字漢字")` reports width 4 for an 8-column
picture). Pair each cell with sugar-core `Width` at paint time, or restrict
input to the logo corpus.

```php
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Animation\ArtLibrary;
use SugarCraft\Animation\ArtLoop;

$library   = ArtLibrary::fromDir(__DIR__ . '/logo')             // optional
    ->withManifest(__DIR__ . '/logo/logos.jsonl');              // enriched copy
$depth     = ArtLibrary::profileTag(ColorProfile::detect()); // 'tc' | '256' | '16'
$art       = $library->pick('art-deco-gilt', $depth);       // ?AnsiArt, cascade-resolved
$startedAt = microtime(true);

if ($art !== null && $art->isAnimated()) {
    $loop  = ArtLoop::new($art->frameCount());              // 0.1 s/frame + 2.5 s closing hold
    $frame = $loop->frameAt(microtime(true) - $startedAt);
    echo $art->sgrText($frame);                             // canonical, SGR-safe replay
}
```

Caveat: parsed cells keep C0 control bytes that were not part of an escape sequence as literal glyph data — echoing `$cell->glyph` raw replays them to your terminal (an audible nuisance at best, cursor/log injection at worst). `sgrText()` is the safe reconstruction: it re-emits only the canonical SGR runs and the glyphs. For a self-contained GIF run, `php examples/play.php` builds a tiny synthetic animated GIF with the library's own `GifEncoder`, decodes it through the canonical `Decoder::decodeFile()` on a `Renderer::adaptiveSize()` grid, and plays it end-to-end through both presets.

## GIF encoding (GifEncoder / GifFrame)

`GifEncoder` is the family's pure-PHP GIF89a writer (ported from candy-vcr's
PhpGifEncoder lineage): histogram-quantized per-frame local color tables,
an integer-keyed LZW trie, and the NETSCAPE2.0 looping extension. Output is
host-invariant — palette order is a pure function of the frame's color
multiset (count DESC, RGB ASC), so the same rasters emit the same bytes on
every machine, which is what makes the golden pins safe.

Its headline is **dirty-rect frame differencing**: consecutive frames are
compared at RGB level and only the bounding box of changed pixels ships;
unchanged pixels keep the previous frame's display (disposal NONE). A frame
whose pixels changed nowhere still transmits its delay as a 1×1 rect —
dropping frames would lie about animation timing. The decoded display is
pixel-identical to full-frame encoding (`withDifferencing(false)` is the A/B
reference mode the decode-back tests drive), and the stream is strictly
smaller whenever motion is local.

```php
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;

$gif = GifEncoder::new()
    ->withLoops(0)                                  // 0 = forever, 1 = play once (omits NETSCAPE), n = n plays (n <= 65535)
    ->encode([
        GifFrame::fromGdImage($canvas0, delayMs: 90), // bulk BMP raster read
        GifFrame::new(6, 4, $rowMajorRgb24, 90),      // or feed flat pixels, no GD needed
    ]);
```

The encoder's numeric doors sit inside the format's 16-bit fields:
`GifEncoder::withLoops()` refuses a count above 65535 (65536 used to wrap to
0 — the INFINITE spelling, silently inverting a finite request), and
`GifFrame::new()` refuses a side above 65535 px; both fail loud at the door
instead of shipping a corrupt-but-decodable file.

Per-frame transparency is intentionally not emitted (every GCE says
"opaque"), mirroring the lineage; alpha is stripped at the frame door.
`GifEncoder::isAvailable()` answers whether the GD-backed frame source
(`GifFrame::fromGdImage()`) is usable on this host; the writer itself never
needs GD — frames built with `GifFrame::new()` encode without ext-gd.

## Implementation notes

The decoder is hand-rolled over the GIF89a byte stream — it never loads the whole animation into a `GdImage` at once — and uses PHP's `imagecreatefromstring()` for per-frame in-memory extraction; no temporary files are written. The walk:

1. Parse the Logical Screen Descriptor and Global Color Table (GCT) from the header.
2. Walk the frame stream, extracting each frame's Graphic Control Extension (GCE) delay (a delay of 0 inherits the previous frame's, defaulting to 10cs), disposal method (0–3), and transparent-color index.
3. Extract the per-frame Local Color Table (LCT) when present; fall back to the GCT otherwise.
4. Reassemble a minimal single-frame GIF payload in memory and pass it to `imagecreatefromstring()`.
5. Area-average downsample the resulting `GdImage` to the requested cell grid, skipping fully transparent pixels in the average.

The caps — 256 frames, a 2,000,000-pixel logical screen, a 100,000-cell output grid, and their joint product `Decoder::MAX_TOTAL_CELLS` (2,000,000 cell-samples per decode: grid × frames, so a full-cap 256-frame stream cannot multiply into multi-GB residency) — bound decoding, compositing, and the cost of `decode()`'s eager collect; the header walk also fails loud (`decoder.too_many_frames`) once a stream carries more than 512 frame descriptors, so a flood never pays its full allocation before the cap bites. Worst-case wall time scales with source pixels × frames inside those caps, so hosts guarding latency should wrap the call. On top of the caps, the file entry points (`Decoder::readFile()`, `Decoder::decodeFile()` and the deprecated `Decoder::decode()`, `AnsiArt::fromFile()` — and with it `ArtLibrary`) read at most `Decoder::MAX_INPUT_BYTES` (64 MiB) **+ 1 byte** and refuse on the length actually seen — the gate *is* the bounded read, so a file growing mid-read cannot slip a check-then-read gap and a stat that cannot express the size fails closed rather than open. Bytes you hand in yourself — `Decoder::decodeBytes()`, `AnsiArt::fromString()` — are already resident, but the same ceiling is enforced before the walk, so the line can never be steered around. `AnsiArt::fromString()` additionally holds a document-wide cell budget `AnsiArt::MAX_CELLS` (200,000 cells, counted across every row of every frame, refused mid-walk): .ansi bytes expand into retained cell objects, so the budget is what keeps a small expanding input from becoming a multi-GB grid. The write side carries the mirror: `GifEncoder::MAX_ENCODE_PIXELS` (2,000,000 pixels per frame, refused loud at the `GifFrame::new()` door) states the same line on the encode side — the writer never builds a logical screen the reader above would refuse to play, and each per-frame encode walk (histogram, palette snap, dirty rect, index bytes) stays bounded to a disclosed number.

## Architecture

| File              | Role                                                                                                  |
|-------------------|------------------------------------------------------------------------------------------------------|
| `Decoder`         | Reads the GIF, extracts per-frame GCE delay + disposal + transparency + local color table + image left/top offset, hands each frame to GD via `imagecreatefromstring()`, area-average downsamples the composited canvas to a cell grid, returns a list of `Frame` objects. Compositing handles DISPOSAL_NONE/KEEP (0/1) to leave the canvas, DISPOSAL_BACKGROUND (2) to clear the prior rect, and DISPOSAL_PREVIOUS (3) to restore a canvas snapshot. `loopCount()` inspects the NETSCAPE2.0/ANIMEXTS1.0 loop extension with libnsgif semantics normalized to total playthroughs (raw 0 = infinite, raw N = N+1; no extension = infinite), and `readFile()` exposes the one-read ingress so hosts feed frames and loop inspection from the same audited bytes. `decodeFile()` seals the whole canonical ritual — frames, loop plays, and the walk's stop reason — into a `DecodedAnimation`. `decode()` is the legacy path door (`@deprecated` 2026-12-21, sugar-animation-016): same walk, bare `list<Frame>`; the Which entry point table names the modern doors. |
| `DecodedAnimation`| Value object of one completed walk (`SA-G1`): `frames()`, `loopPlays()` (`null` = forever, same normalization as `loopCount()`, read from the same bytes), `truncated()` and `stopReason()` (`frame-cap` / `undecodable-frame`). Budget refusals stay exceptions — the value only ever describes a walk that ran. Reaching the 256-frame ceiling reports truncation even for an exactly-256 file: the heuristic is stated, not hidden. |
| `Frame`           | Pure value — 2-D RGB grid in cell coordinates with per-frame `$delay` (centiseconds), `$disposal` method (0–3), and `$hasTransparentColor` flag (informational GCE metadata — null cells are the paint truth); optional full-canvas RGBA carried alongside. |
| `Renderer`        | ANSI emitter. Two presets: `solid` (24-bit background-colored spaces) or `density` (luminance ramp with 24-bit foreground). Sizing vocabulary: `Renderer::new()` renders unbounded, `Renderer::new()->withSize($rows, $cols)` fixes the budget, and `Renderer::adaptiveSize(reservedRows:)` queries the TTY through sugar-core's `Tty\PosixBackend::queryWinsize(1)` probe so the art is clipped to the viewport — on a non-TTY stdout (pipe, cron, CI) it answers the documented `Renderer::FALLBACK_ROWS` x `Renderer::FALLBACK_COLS` box (23x80) instead of throwing, so `app \| less` degrades instead of dying. `renderFrame()` bounds output to the rows/cols the renderer was constructed with — resize clips, it never re-scales. |
| `Player`          | SugarCraft Model — index + paused + preset + renderer state, driven by an ABSOLUTE prefix-sum schedule: each tick arms the DISTANCE to the next frame deadline, so slow renders cost lateness, never drift (late ticks skip ahead). Periods are the per-frame GIF delays (centiseconds) floored at 1cs, or a uniform 1/fps override via `withFixedFps()` (rates above the advertised `MAX_FPS` ceiling clamp to it); `withMaxSeconds()` bounds total play time with a model-side deadline (no wall-clock kill) — the total folds every re-anchored segment into a carried elapsed, so periodic pausing, `←`/`→` stepping and a `withFrames()` reload can no longer restart the count and launder the bound. `withLoops()`/`playOnce()` bound playthroughs on the same schedule — the stop rides the tick that crosses the final lap boundary, last frame left displayed, with forced-advance wraps counted through a carried lap counter. `withWatch()` re-runs a host probe every `WATCH_POLL_SECONDS` — chicle's 10 ms re-stat cycle as an event-loop timer, never a sleep — and `withFrames()` rebinds the stream in place on reload: position resets, policy survives. Handles `WindowSizeMsg` by re-clamping the renderer to the new viewport (rows-1 for the status line). |
| `TickMsg`         | Frame-tick message produced by the Cmd.                                                            |
| `WatchMsg`        | Watch-poll message, armed by the Player itself and re-armed after every run (including reloads and failed reads).                                                            |
| `AnsiArt`         | Parsed `.ansi` document — one or more frames of `AnsiCell`s; `fromFile()`/`fromString()` ingress under `Decoder::MAX_INPUT_BYTES` and the document-wide `AnsiArt::MAX_CELLS` cell budget, `sgrText($frame)` the canonical SGR-safe replay, `width()` a codepoint count with no glyph-width interpretation. |
| `AnsiCell`        | One cell of parsed art: glyph + canonical resolved SGR state, accumulated ECMA-48-style across rows and frames like a real terminal. |
| `ArtLibrary`      | Catalog of a directory of depth/skinny/animated `logo-*.ansi` variants; `pick($slug, $depth)` resolves a slug at a depth tag through the kind/depth cascade described under Terminal support, `pickFitting($slug, $depth, $maxW, $maxH)` walks that same cascade keeping only rungs that paint inside the box, and `withManifest($jsonlPath)` attaches `logos.jsonl` enrichment to a copy (`mergeManifest()` is its `@deprecated` in-place alias). A null out of any of them means the slug/catalog is missing, never the depth — the cascade is total; see Miss polarity under ANSI art playback. |
| `LibraryEntry`    | One catalogued variant as `entries()` hands it out: `slug`, `path`, `depth`, `animated`, `skinny` and the file name's own `width`/`height`, with `fits($maxW, $maxH)` — inclusive on both axes — the door `pickFitting()` consults. Read-only record of a directory listing, so it carries no withers. |
| `ArtLoop`         | Pure pacing math — no timers: `frameAt($elapsedSeconds)` maps a wall-clock offset to a frame index (0.1 s/frame plus a 2.5 s closing hold). |
| `GifEncoder`      | Pure-PHP GIF89a writer (`SA-P3-2`): `GifEncoder::new()->withLoops($n)->encode($frames)` returns the complete byte stream — header without GCT, per-frame GCE + descriptor + 256-entry LCT + 8-bit LZW. Dirty-rect differencing ships only the changed bounding box per frame (zero-change frames keep a 1×1 rect so delays survive); `withDifferencing(false)` is the full-frame reference mode. Palette quantization is count DESC / RGB ASC with nearest-neighbor snapping (ties lowest index) — host-invariant, golden-pinned. `withLoops()` refuses counts above 65535: the NETSCAPE loop field is 16-bit. |
| `GifFrame`        | Value object for one encoder input: row-major 0xRRGGBB pixels + `delayMs`. `fromGdImage()` reads the whole raster in one bulk pass; `new()` takes flat pixels so encoding works without ext-gd, and refuses sides above 65535 px — the GIF size fields are 16-bit. |
| `PixelRows`       | `@internal` bulk raster reader via `imagebmp()` (bottom-up + stride undone) — truecolor images come back as 24-bit rows matching the masked `imagecolorat()` value byte-for-byte, and palette images come back as one index byte per pixel, the same integer `imagecolorat()` returns for them; color-table resolution is lazy via `imagecolorsforindex()` inside `colors()`, which is what the color-hungry paths need, while index-keyed paths consume `indexRows()` directly; alpha-carrying canvas paths keep their per-pixel loops on purpose. |

### Public helpers

The three public helpers that were previously discoverable only from source
(sugar-animation-063), with their decided shape:

| Helper | Decision | Contract |
|---|---|---|
| `Decoder::humanBytes(int): string` | documented (public) | Renders a byte count in the refusal-message voice — "64 MiB", not "67108864 bytes": binary units, up to two decimals with trailing zeros trimmed. Hosts formatting their own size errors should reuse it. |
| `Renderer::render(Frame, preset): string` | `@deprecated` (2026-12-21) | Legacy receiver-less door over a shared unconstrained instance; the replacement is `Renderer::new()->renderFrame($frame, $preset)`. Zero callers in-tree outside this lib's own tests; removal scheduled for 1.0.0. |
| `GifEncoder::isAvailable(): bool` | documented (public) | GD probe for the `GifFrame::fromGdImage()` frame source (folded into the encoder paragraph above); pure-PHP encoding via `GifFrame::new()` needs no GD. |

## Test

```bash
composer install
vendor/bin/phpunit
```

## Snapshot tests

Rendering output is pinned via `sugar-testing`'s `assertGoldenAnsi` golden-file
snapshots. Any change to the ANSI cell output must be intentional — the flag is
create-only and never rewrites an existing golden, so to accept a new canonical
render delete `tests/fixtures/<name>.golden` first, then re-run once with
`UPDATE_GOLDENS=1 vendor/bin/phpunit`.

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.

Design antecedent: [`namzug16/gifterm`](https://github.com/namzug16/gifterm). Cadence, `--watch` polling, and the frame-delay inheritance rules follow chicle, a Go GIF viewer for the terminal; loop-extension playthrough semantics follow libnsgif ([`namzug16/libnsgif`](https://github.com/namzug16/libnsgif)), the NetSurf GIF library. The port takes gifterm's animation semantics only: its kitty-graphics passthrough and on-disk frame cache are deliberately unported — the open parity items P10 and P12 in `docs/research/libraries/sugar-animation-research.md` record that scope.

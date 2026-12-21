# sugar-animation Research: ASCII GIF Viewer Libraries

## Context

- **Library**: sugar-animation (SugarCraft port of namzug16/gifterm)
- **Upstream**: https://github.com/namzug16/gifterm
- **Location**: `/home/sites/sugarcraft/sugar-animation/src/`
- **Status**: 🟢 v1 ready (per MATCHUPS.md)
- **PHP version**: >=8.3, requires ext-gd
- **Stack**: Uses SugarCraft's Elm-architecture TUI runtime (sugar-core)

---

## 1. Source Tree Analysis

### Current Architecture (sugar-animation)

| File | Role |
|------|------|
| `Decoder.php` | Parses GIF bytes, extracts frames via hand-rolled GIF89a parser + GD |
| `Frame.php` | Immutable 2D grid of RGB triples in cell coordinates |
| `Renderer.php` | ANSI escape emitter: two presets (solid block / density ramp) |
| `Player.php` | SugarCraft Model — tick-driven frame advance, keyboard input handling |
| `TickMsg.php` | Per-frame animation tick message |
| `Lang.php` | i18n wrapper |

### Limitations at survey time

> **Corrected 2026-12-20 (sugar-animation-STEP-13).** The items below describe the
> original May-era `candy-flip` tree (temp-file decode, point sampling —
> `7970a1250b`, 2026-05-03) and were already stale at this survey's own commit
> (2026-10-16, the rename to `sugar-animation`): the in-memory decode and GCE
> timing landed in `a0acfdf64c` and area downsampling, local color tables and
> transparency in `01de6004ca` (both 2026-05-20), player/renderer adaptive sizing
> from `0922547615` (2026-06-29), with the `Renderer::adaptiveSize()` door named
> by `sugar-animation-STEP-02` (2026-12-17). Each item is now checked against the
> current `src/`: claims false-as-present are marked LANDED with their shipped-code
> cite, claims still true are left standing. §3 and §5 agree with this section —
> every P/R row states its status.

1. ~~**Decoder uses temp files**~~ — **LANDED.** `renderSingleFrame()` no longer
   touches disk: frames decode from in-memory bytes via `imagecreatefromstring()`
   over reconstructed single-frame GIF payloads (`src/Decoder.php:10`, `:813`,
   `:1081`; the in-memory entry is `Decoder::decodeBytes()` at `:343`, and
   `assembleFrameGif()` at `:1065` spells it out — "no temp files needed").

2. ~~**Naive downsampling**~~ — **LANDED.** Point-sampling at cell centers was
   replaced by area-averaged sampling: `CellSampler::sampleCell()` sums every
   source pixel in the cell window and rounds per channel
   (`src/CellSampler.php:146-189`), driven incrementally from the compositing
   walk (`src/Decoder.php:601-611`).

3. **No dithering** — STILL TRUE. The Renderer still emits either solid blocks
   (24-bit color) or the simple luminance-to-ASCII ramp (`src/Renderer.php:13-18`,
   `RAMP` at `:36`). No error-diffusion or ordered dithering. (P4/P8/P9, R4/R8
   stay open.)

4. ~~**GD-only frame extraction**~~ — **LANDED.** The hand-rolled walk reads the
   full GIF89a extension stream, not just `,` (image descriptor) byte offsets:
   - Graphic Control Extensions — delay, disposal method and transparent index
     are parsed per frame (`src/Decoder.php:950-963`) and carried onto `Frame`
     (`:613`).
   - Local color tables — detected from the descriptor packed byte
     (`src/Decoder.php:995-998`) and re-emitted with the frame (`:882-883`).
   - Frame timing/duration — the GCE centisecond delay drives each tick through
     `Player::framePeriod()` (`src/Player.php:781-788`, scheduled at `:335`).

5. **No color palette optimization (render path)** — STILL TRUE for the
   decode→ANSI route: cells are emitted as truecolor with no quantization or
   palette reduction. (The write path grew its own histogram quantization —
   see P11/R11, LANDED.)

6. ~~**Fixed cell size**~~ — **LANDED.** The renderer adapts to the terminal:
   `Renderer::adaptiveSize()` queries the window size via `ioctl(TIOCGWINSZ)` —
   no shell-out to `tput` (`src/Renderer.php:73-79`, `:124`) — with a documented
   non-TTY fallback box of 80×23 (`:44-53`), and the Player re-clamps its
   renderer on every `WindowSizeMsg` (`src/Player.php:424-429`). There is no
   fixed 60×24 default in `src/` any more.

---

## 2. Library Comparison

### 2.1 Frame Extraction Approaches

#### ext-gd (PHP) — Current sugar-animation approach

- `imagecreatefromgif()` returns only first frame
- Requires workarounds: temp-file slicing or hand-rolled byte parsing
- Native PHP, no external dependencies beyond ext-gd

#### libvips (C) — Reference implementation

- **GIF loading**: `VipsImage.gifload()` with `[n=-1]` for all frames
- **Frame access**: Vertical strip model — `n-pages * page-height == height`
- **Per-frame delay**: `vips_image_get_array_int(image, "delay")` returns millisecond array
- **Performance**: 7x faster than ImageMagick for GIF thumbnailing (libvips 8.13 benchmarks)
- **PHP binding**: `php-vips扩展` (deprecated) or shell out to `vips` CLI
- **Key advantage**: Proper animation metadata handling without byte-level parsing

#### aa-lib (C) — Classic ASCII art library

- `aa_render()` converts image buffer to ASCII art
- `aa_renderpalette()` for palette mode
- Supports brightness, gamma, contrast, dithering parameters
- Requires font/terminal context initialization

#### CImg (C++) — Header-only image processing

- `CImg::load_gif_external()` uses ImageMagick/GraphicsMagick externally
- `CImgList` for animation frames
- Template-based, no external library dependency if using internal loaders

#### image crate (Rust) — Used by gifterm, viu, rascii

- `image::open()` with `gif` decoder
- `gif::Decoder` for frame-by-frame access
- Supports frame disposal, transparency, timing
- Async frame decoding for large files

### 2.2 Dithering Algorithms

#### Floyd-Steinberg (Error Diffusion)

```
 X 7/16
 3/16 5/16 1/16
```

- **Best overall quality** for ASCII art (per `makeworld-the-better-one/dither` Go library analysis)
- Serpentine (alternating scan direction) eliminates "worm" artifacts
- **Limitation**: Sequential — cannot be parallelized efficiently
- **Reference**: Floyd & Steinberg 1976

#### Ordered Dithering (Bayer Matrix)

- Pre-computed threshold map tiled across image
- **Fast** — no forward error array, no sequential dependency
- Parallelizable — each pixel independent
- **Good for animation**: patterns don't jitter
- Crosshatch artifacts visible at low color depth
- Bayer 4×4 and 8×8 most common

#### Jarvis-Judice-Ninke (Error Diffusion)

```
 X 7/48 5/48
 3/48 5/48 7/48 5/48 3/48
 1/48 3/48 5/48 3/48 1/48
```

- Smoother output than Floyd-Steinberg
- **Slower** — 3x more pixels affected, divisor 48 not power-of-2
- Good for static images

#### Atkinson Dithering

- Only propagates 75% of error (vs 100% in Floyd-Steinberg)
- Creates brighter output with more contrast in midtones
- Used in original Macintosh HyperScan

#### libvips/cgif (C) — Palette Optimization

- **libimagequant** for high-quality palette quantization
- **Quantizr** (BSD-2 fork) — faster than libimagequant with slightly better quality
- Per-frame palette optimization with caching
- Background thread for encoding to overlap with loading

### 2.3 Playback Control

#### kitty Graphics Protocol (gifterm Rust, viu, gifterm)

- Frames transmitted via `OC=0` (sixel) or `T=t` (temp file transfer)
- GPU-side animation management — process exits immediately
- **No terminal CPU cost after launch**
- Requires kitty-compatible terminal (WezTerm, Konsole partial)
- tmux blocks protocol by default (`allow-passthrough on`)

#### SugarCraft TUI (sugar-animation PHP)

- `Cmd::tick($interval)` schedules frame advance
- All rendering in-process via ANSI escapes
- Process runs for duration of playback
- Full keyboard control (space=pause, arrows=step, d=preset toggle)

#### asciicast2gif/agg (Node.js/Rust)

- Renders asciicast recordings to GIF files
- Not real-time playback — file generation
- Uses gifsicle/giflossy for optimization

### 2.4 Color Handling

#### Truecolor (24-bit) — Most terminals

```php
// Foreground
"\033[38;2;R;G;Bm"
// Background (used by sugar-animation)
"\033[48;2;R;G;Bm"
```

- Full 16.7M colors
- All modern terminals support (except some tmux configs)

#### ANSI 256-color palette

```php
"\033[38;5;N"  // N = 0-255
```

- 216 color cube + 24 grayscale
- Useful for legacy terminal support
- Color fidelity loss vs truecolor

#### ANSI 16-color

```php
"\033[3N"  // foreground
"\033[4N"  // background
```

- Limited to 8 foreground + 8 background
- Only as a fallback

#### Unicode Block Characters (sugar-animation approach)

- `█` (U+2588) — full block, background color fill
- `▄` (U+2584) — lower half block (used by viu for half-block mode)
- `▀` (U+2580) — upper half block
- Better aspect ratio preservation than ASCII

---

## 3. Specific Improvements for sugar-animation

### 3.1 High-Priority Improvements

#### P1: Replace Temp-File Frame Extraction with in-memory GD via StringIO — ✅ LANDED

**Was**: `renderSingleFrame()` wrote the entire GIF to temp file, then GD read it for each frame.
**Shipped**: `imagecreatefromstring()` over reconstructed single-frame GIF bytes, fully in memory (`src/Decoder.php:813`, `:1081`; `assembleFrameGif()` at `:1065`); in-memory entry `Decoder::decodeBytes()` (`:343`).

#### P2: Proper Frame Timing from GIF Metadata — ✅ LANDED

**Was**: All frames displayed at fixed interval (default 0.1s or 0.08s).
**Shipped**: The GCE centisecond delay is parsed per frame (`src/Decoder.php:957-960`), carried on `Frame` (`:613`), and drives each tick via `Player::framePeriod()` (`src/Player.php:781-788`, scheduled at `:335`/`:370`); a zero-delay frame inherits the previous delay and every tick is floored at `MIN_TICK_CS`.

#### P3: Area-Averaged Downsampling — ✅ LANDED

**Was**: Point-sample at cell center.
**Shipped**: `CellSampler::sampleCell()` averages every source pixel in the cell window with per-channel rounding (`src/CellSampler.php:146-189`); the walk re-averages only dirty cells incrementally (`src/Decoder.php:601-611`).

### 3.2 Medium-Priority Improvements

#### P4: Error-Diffusion Dithering for Density Preset — OPEN

**Current**: Simple luminance ramp with no dithering.
**Better**: Floyd-Steinberg serpentine dithering to 2-3 color ramp levels.
**Reference**: `makeworld-the-better-one/dither` Go library, `libcaca` img2txt
**Effort**: Medium (4-6 hours)
**Impact**: Much better grayscale gradient representation

#### P5: Local Color Table Support — ✅ LANDED

**Was**: Only global color table handled.
**Shipped**: The LCT is detected from the image-descriptor packed byte (`src/Decoder.php:995-998`) and re-emitted ahead of the frame data in the reconstructed single-frame GIF (`:882-883`), so GD resolves the frame against its own palette.

#### P6: Transparency Handling — ✅ LANDED

**Was**: Transparent pixels not explicitly handled.
**Shipped**: The GCE transparency flag and index are parsed (`src/Decoder.php:951-953`) and the walk composites onto a truecolor alpha canvas per disposal method (`:460-463` canvas; `DISPOSAL_BACKGROUND` clear, `DISPOSAL_PREVIOUS` snapshot); transparent cells render as the terminal background (`TRANSPARENT_CELL`, `src/Renderer.php:41-42`).

#### P7: Adaptive Cell Size Based on Terminal Dimensions — ✅ LANDED

**Was**: Fixed 60×24 cells at survey time.
**Shipped**: Adaptive to the live terminal — `Renderer::adaptiveSize()` queries the window size via `ioctl(TIOCGWINSZ)`, no `tput` shell-out (`src/Renderer.php:73-79`, `:124`), with a documented non-TTY fallback box of 80×23 (`:44-53`); the Player re-clamps its renderer on every `WindowSizeMsg` (`src/Player.php:424-429`).

### 3.3 Low-Priority / Future Work

#### P8: Floyd-Steinberg for Full-Color Mode — OPEN

Implement serpentine error diffusion for truecolor-to-palette reduction when using a reduced palette.

#### P9: Ordered (Bayer) Dithering — OPEN

- Faster than Floyd-Steinberg
- Better for animation (no temporal jitter)
- Could replace current density ramp entirely

#### P10: kitty/WezTerm Graphics Protocol Support — OPEN

Add fallback output path using terminal graphics protocol for zero-CPU playback.
**Note**: This would make sugar-animation a terminal-dependent feature rather than universal ANSI.
**Status (2026-12-20)**: deliberately unported — gifterm's kitty passthrough is out of scope for the SugarCraft port; see the README `Credits & inspiration` divergence note (sugar-animation-STEP-32).

#### P11: GIF Optimization on Write — ✅ LANDED

Add ability to save downsampled/dithered frames as new GIF.
Uses libvips or cgif for high-quality palette optimization.
**Status (2026-12-20)**: shipped as `GifEncoder` — a pure-PHP GIF89a encoder with histogram-quantized per-frame Local Colour Tables, integer-keyed LZW and dirty-rectangle differencing (`src/GifEncoder.php:8-12`); no libvips/cgif dependency was needed.

#### P12: Frame Cache — OPEN

Cache decoded/downsampled frames to disk (like gifterm's `~/.cache/gifterm/`).
SHA-256 key based on source file hash + cell dimensions.
**Status (2026-12-20)**: deliberately unported — gifterm's frame cache is out of scope for the SugarCraft port; see the README `Credits & inspiration` divergence note (sugar-animation-STEP-32).

---

## 4. Reference Implementations

### 4.1 Go Libraries

#### Zebbeni/ansipx (Go) — Most Comprehensive

- Frame extraction: `image` crate + custom GIF decoder
- Dithering: Floyd-Steinberg, Bayer, ClusteredDot with full options
- Color handling: Truecolor ANSI, 256-color fallback
- Sampling: NearestNeighbor, Bicubic, Bilinear, Lanczos2, Lanczos3, MitchellNetravali
- GIF frame rendering with proper timing
- **URL**: https://github.com/Zebbeni/ansipx
- **License**: MIT
- **Stars**: Active

#### makeworld-the-better-one/dither (Go)

- Dedicated dithering library
- Algorithms: Floyd-Steinberg, Jarvis-Judice-Ninke, Atkinson, Stucki, Burkes, Sierra, Bayer, ClusteredDot
- Serpentine scanning option
- Parallelized ordered dithering
- **URL**: https://github.com/makeworld-the-better-one/dither
- **License**: MIT

#### esimov/gifter (Go) — Old

- termbox-go based
- **Note**: Has flickering issues with non-transparent backgrounds
- Uses `-rb` flag to remove dominant background color
- **URL**: https://github.com/esimov/gifter

### 4.2 Rust Libraries

#### katharostech/cast2gif → asciinema/agg

- asciicast-to-GIF rendering
- Uses Kornel Lesiński's gifski for quality
- **URL**: https://github.com/asciinema/agg

#### nalediym/gifterm (Rust)

- kitty graphics protocol
- Frame caching to `~/.cache/gifterm/`
- WASM-compatible library
- **URL**: https://github.com/nalediym/gifterm

#### viu (Rust)

- Also supports kitty protocol as fallback
- Half-block Unicode mode
- **URL**: https://crates.io/crates/viu

#### rascii (Rust)

- ASCII + color modes
- Lower performance with colored GIFs
- **URL**: https://github.com/mightykho/rascii

### 4.3 C/C++ Libraries

#### libcaca — img2txt

- **Dithering algorithms**: none, ordered2, ordered4, ordered8, random, fstein (Floyd-Steinberg)
- **Output formats**: ansi, caca, utf8, html, html3, irc, bbfr, ps, svg, tga
- **Parameters**: brightness, contrast, gamma
- **URL**: https://github.com/cacalabs/libcaca

#### aa-lib

- **Dithering**: floyd_steinberg, error_distribution, random
- **Parameters**: brightness (0-255), contrast (0-255), gamma (0-1)
- **Rendering modes**: inverse, fast, palette
- **URL**: http://aa-project.sourceforge.net/aalib

#### CImg

- Header-only C++
- `load_gif_external()` via ImageMagick/GraphicsMagick
- `save_gif_external()` for animation export
- **URL**: https://cimg.eu/

### 4.4 PHP Libraries

#### Sybio/GifFrameExtractor

- Pure PHP animated GIF frame extractor
- Extracts frames + durations
- Does NOT require ext-gd
- Uses raw byte parsing (similar to sugar-animation's approach but more complete)
- **URL**: https://github.com/Sybio/GifFrameExtractor
- **Note**: Could replace hand-rolled decoder with this library

---

## 5. Prioritized Recommendations

### Immediate (Next Sprint)

| # | Recommendation | Status | Effort | Impact | Approach |
|---|---------------|--------|--------|--------|----------|
| R1 | **Replace temp-file I/O with imagecreatefromstring()** | ✅ LANDED | Low (1-2h) | High | Reconstruct single-frame GIF bytes in memory, pass to GD |
| R2 | **Add per-frame timing from Graphic Control Extension** | ✅ LANDED | Medium (3-4h) | High | Parse GCE for delay-centiseconds, pass to Player |
| R3 | **Area-averaged downsampling** | ✅ LANDED | Low (2-3h) | Medium | Sum RGB in cell region, divide by pixel count |

### Short-term (1-2 Sprints)

| # | Recommendation | Status | Effort | Impact | Approach |
|---|---------------|--------|--------|--------|----------|
| R4 | **Add Floyd-Steinberg serpentine dithering** | OPEN | Medium (4-6h) | High | Implement or adapt from dither.go |
| R5 | **Local Color Table support** | ✅ LANDED | Medium (4-5h) | Medium | Parse LCT from image descriptors, use per-frame |
| R6 | **Terminal-size adaptive cells** | ✅ LANDED | Low (1-2h) | Medium | ioctl(TIOCGWINSZ) query — `Renderer::adaptiveSize()` (not the `tput` shell-out this row proposed) |

### Medium-term (Following Sprints)

| # | Recommendation | Status | Effort | Impact | Approach |
|---|---------------|--------|--------|--------|----------|
| R7 | **Transparency + disposal method handling** | ✅ LANDED | Medium-High (6-8h) | High | Composite frames per disposal method |
| R8 | **Bayer ordered dithering for animation** | OPEN | Medium (4-5h) | Medium | Pre-computed 8×8 matrix, parallelizable |
| R9 | **Frame caching to disk** | OPEN (deliberately unported — see P12) | Medium (4-5h) | Medium | SHA-256(file+dimensions) → cache file |

### Long-term / exploratory

| # | Recommendation | Status | Effort | Impact | Approach |
|---|---------------|--------|--------|--------|----------|
| R10 | **kitty graphics protocol fallback** | OPEN (deliberately unported — see P10) | High (8-10h) | Medium | Use sixel or temp-file transfer |
| R11 | **GIF write/export** | ✅ LANDED | Medium (5-6h) | Low | Pure-PHP `GifEncoder` — no libvips/cgif needed (see P11) |
| R12 | **Sybio/GifFrameExtractor integration** | OPEN | Low (2-3h) | Medium | Replace hand-rolled decoder with tested library |

---

## 6. Effort Estimates Summary

| Phase | Total Effort | Deliverables |
|-------|-------------|--------------|
| Immediate | ~6-9h | Faster decoder, frame timing, better downsampling |
| Short-term | ~9-13h | Dithering, local palettes, adaptive sizing |
| Medium-term | ~14-18h | Transparency, ordered dither, frame cache |
| Long-term | ~13-16h | kitty protocol, GIF export, library swap |

**Grand Total**: ~42-56 hours

---

## 7. Technical Notes

### GIF89a Byte Stream Reference

```
GIF89a
  [Header: 6 bytes]
  [Logical Screen Descriptor: 7 bytes]
  [Global Color Table: 0-768 bytes]
  [Blocks...]
    [Graphic Control Extension: 8 bytes]
      - disposal method (bits 2-4)
      - user input flag (bit 1)
      - transparency flag (bit 0)
      - delay in centiseconds (2 bytes)
      - transparency index (1 byte)

    [Image Descriptor: 10 bytes]
      - left/top position
      - width/height
      - local color table flag (bit 7)
      - interlace flag (bit 6)

    [Local Color Table: 0-768 bytes]
    [Image Data: LZW compressed]
  [Trailer: 1 byte (0x3B)]
```

### Color Ramp Reference (Density Mode)

Current sugar-animation uses:
```php
private const RAMP = ' .:-=+*#%@';
```

Reference ramp from aa-lib (14 chars):
```
 .',`:;Il!i><~+_-?][}{1)(|\/tfjrxnuvczXYUJCLQ0OZmwqpdbkhao*#MW&8%B@$
```

Reference img2txt (70 chars, full ASCII):
```
 .',^:;Il!i><~+_-?][}{1)(|\/tfjrxnuvczXYUJCLQ0OZmwqpdbkhao*#MW&8%B@$
```

### ANSI Escape Sequences

```php
// Truecolor foreground
"\033[38;2;R;G;Bm"

// Truecolor background
"\033[48;2;R;G;Bm"

// 256-color foreground
"\033[38;5;Nm"

// Reset
"\033[0m"

// Move cursor home (used by ansipx for animation)
"\033[H"

// Clear screen
"\033[2J"
```

---

## 8. Citations

- Floyd-Steinberg dithering: R.W. Floyd, L. Steinberg, "An adaptive algorithm for spatial grey scale," Proceedings of the Society of Information Display 17, 75-77 (1976)
- libvips GIF performance: https://github.com/libvips/libvips/issues/2531
- aa-lib documentation: http://aa-project.sourceforge.net/aalib
- libcaca img2txt: https://github.com/cacalabs/libcaca
- ansipx Go library: https://github.com/Zebbeni/ansipx
- dither Go library: https://github.com/makeworld-the-better-one/dither
- GifFrameExtractor PHP: https://github.com/Sybio/GifFrameExtractor
- kitty graphics protocol: https://sw.kovidgoyal.net/kitty/graphics-protocol/

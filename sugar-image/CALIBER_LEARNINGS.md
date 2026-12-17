# SugarImage — Caliber Learnings

Accumulated patterns and gotchas specific to this library.

- **[ext-gd colorspace]** GD reads PNG as truecolor by default; palette
  PNGs need `imagepalettetotruecolor()` first. Handle in `PixelGrid::fromGd`.
- **[GD alpha and imagecopyresampled]** `imagecopyresampled` applies
  alpha-weighted interpolation during resize — it averages alpha channels
  of neighboring pixels, corrupting transparency information. Even with
  `imagealphablending($dst, false)` set, the interpolation step blends alphas.
  Workaround: ensure source image dimensions match cell dimensions
  (1:1 pixel mapping) so `imagecopyresampled` performs no interpolation.
  Alternatively, use manual nearest-neighbor sampling with `imagecolorat` +
  `imagecolorsforindex` to preserve exact alpha.
- **[HalfBlock transparent pixels]** Alpha=127 (GD fully transparent)
  maps to `null` in the PixelGrid cell tuple; alpha=0 (opaque) maps to `0`
  (non-null). `HalfBlockRenderer` skips SGR codes for `null`-alpha pixels,
  letting the terminal default show through. For a cell where only one
  half is transparent, the renderer emits the opposite half-block glyph
  (`▀` for bottom-transparent, `▄` for top-transparent) with only the
  visible half's SGR codes.
- **[Sixel quantization]** Median-cut produces ≤256 colors per image.
  The protocol limit is 256; if the image has more colors the renderer
  still works but quality may be reduced. `SixelRenderer` accepts a
  `maxColors` constructor parameter (1-256, default 256) for palette
  limiting in terminals with limited color support.
- **[Terminal cell aspect]** Terminal cells are roughly 1:2 (wide:tall).
  The half-block renderer doubles vertical resolution → near-square
  pixels. Sixel/Kitty operate in pixel space; we set cell dimensions
  and the terminal handles scaling.
- **[Kitty chunk size]** Protocol specifies max 4096 bytes per chunk.
  Round down to 4092 to account for base64 padding overhead.
- **[Animated GIFs]** (step 11.04 / PR#660) Animation lives in
  `sugar-image` — not `sugar-animation`. `Animation` is frame-source-agnostic:
  ctor takes `list<ImageSource>` (any grid-backed image, not just GIFs).
  ~~sugar-image does **not** depend on sugar-animation. A future GIF→Mosaic bridge
  (decoding GIF frames into `ImageSource[]`) lives in sugar-animation if needed.~~
  **SUPERSEDED by #18:** `ImageSource::fromAnimatedFile()` now pulls sugar-animation
  in as a `require`-only sibling dep to bridge GIF frames into `ImageSource[]`
  (no `repositories[]` in the lib manifest). See the #18 entry below for the
  frame-layout (offset-list) reconcile / cost-bound hardening and the blocking sugar-animation
  multi-frame decode bug it works around.
- **[pattern:animation-value-object]** `Animation` is an immutable
  readonly value object: `list<ImageSource> $frames` + `list<int> $delaysMs`.
  Construction validates via `Lang::t()` that frames is non-empty and
  `$delaysMs` count matches frame count (mismatch → validation error).
  All state is `readonly`. Mutations return new instances via a private
  `mutate()` helper; public `withFrame()`/`withDelay()` methods are fluent.
  `AnimationDriver` is a `final` class implementing `Model`: it composes
  `Animation` (read-only) + current-frame index + tick counter; uses
  `Cmd::tick()` for per-frame timing; drives a delete+render cycle per
  `View` call (delete prior frame via `Renderer::delete()`, render current
  frame via `Renderer::renderFrame()`, matching the step 07.12 API contract).
  Do not subclass `Animation` — extend via composition instead.
- **[QuarterBlockRenderer 2×2 sub-pixel]** Uses `PixelGrid::fromGdQuarter`
  to scale the GD image to `cellW*2 × cellH*2` pixels, then samples four
  quadrants (ul/ur/ll/lr) per cell. A 4-bit mask (1 bit per quadrant; 1 =
  bright if any RGB channel > 10) indexes a 16-glyph map (░▒▓█ shades).
  All four quadrants share the same source pixel colour — bright quadrants
  render as foreground, dim as background, both via 24-bit ANSI SGR.
  `supportsAlpha()` returns `false` — no transparency blending.

- **[Renderer::delete()]** Each renderer implements
  `Renderer::delete(string $imageId): string` for removing a previously
  rendered image. Kitty uses APC `a=d` (specific id); iTerm2 uses OSC
  1337 Pop (top-of-stack, ignores id); Sixel/HalfBlock/QuarterBlock/Chafa
  return `''` (no delete mechanism). When adding a new renderer, implement
  `delete()` even if it only returns `''` — the interface contract
  requires it.

- **[Kitty virtual-image placement (a=p)]** The Kitty protocol supports
  two-phase rendering: transmit once with a specific image ID and action
  `a=p` to store the PNG data in the terminal, then reference the stored
  copy at arbitrary cell offsets with `a=p` + `i=<id>` + `x=`/`y=` (see
  `KittyOptions::transmit()` then `KittyOptions::place()`). This avoids
  re-transmitting the full image data for multi-instance display. The
  terminal manages the stored image lifetime — no explicit cleanup unless
  `Renderer::delete(id)` is needed.

- **[Kitty zlib compression (f=1)]** Pass `KittyOptions::withCompression(1)`
  to compress the PNG payload with `gzcompress()` before base64-encoding.
  The `f=1`传输 field signals zlib decompression to the terminal. Worthwhile
  for large images on slow links; adds modest CPU overhead on both sides.
  Compression level 1 (fastest) is the Kitty spec minimum and sufficient.

 - Lang class now extends `SugarCraft\Core\I18n\Lang` — `t()` method inherited from base; NAMESPACE and DIR are the only per-lib constants.

 - **[ProcessAsyncRenderer (future)]** A process-based AsyncRenderer that forks
   a child PHP process per render could bypass PHP's single-threaded GIL
   constraint and parallelize encoding across CPU cores. This is a known
   future consideration but not yet implemented. The current SyncAsyncRenderer
   runs on the event loop thread and does not parallelize work.
 - **[AsyncRenderer cancellation (known limitation)]** The current AsyncRenderer
   interface does not support cancellation. If a render is in-flight and the
   caller abandons the promise (e.g., user navigated away), the render
   continues to completion internally. Implementing cancellation would require
   cooperative cancellation tokens passed through the render chain. This is
   a known limitation for long-running renders (large GIFs, high-res images).
 - **[ImageLayer lives here now]** `SugarCraft\Image\ImageLayer` (the turnkey per-frame image-registry helper) was extracted from sugar-core into sugar-image. It reaches back into sugar-core for the runtime overlay-contract via `use SugarCraft\Core\ImageOverlay;` + `use SugarCraft\Core\ImagePlacement;` — those two classes INTENTIONALLY stay in sugar-core (driven by `Program::renderFrame()` / `View::$images`); moving them here would circular-dep against sugar-core, which sugar-image already requires. This one-way `sugar-image → sugar-core` edge is the intended direction.
 - **[placeTracked vs place]** `ImageLayer` has TWO placement accessors on purpose. `place(): string` returns only the marker block and deliberately KEEPS that `string` return — frame-composition callers just concatenate it, and changing its signature would break every one of them. `placeTracked(): PlacedImage` is the additive sibling that also reports the assigned overlay id; it exists for `sugar-gallery`'s `PosterCard::withImage(bytes, id)`, which needs the id the layer allocated (PR #1121 assumed the app owned id allocation, PR #1122 moved allocation into `ImageLayer` and hid it — this closes that gap). `place()` is now a one-line delegate to `placeTracked()`, so the two can never drift. Do NOT tell callers to recover the id via `array_key_last(placements())`: on a dedup hit `??=` returns the existing id and re-assigning an existing key preserves its original insertion position, so `array_key_last` reports the HIGHEST id instead of the one just placed; and the overflow branch returns early without writing a placement, so it reports a stale unrelated id. `count()` pre-flight breaks both ways too. Return type `PlacedImage` lives in sugar-image (NOT sugar-core) to preserve the one-way edge above — same reasoning as `ImagePlacement` staying in sugar-core. It follows the house value-object pattern set by `ImagePlacement` (PR #1130, `4fb6502a`): a `final readonly class`, not an `array{marker, imageId}` shape, and like all 10 sibling readonly VOs in sugar-core/sugar-image it has no `::new()` factory (required-arg VOs are exempt from `[pattern:new-factory-required]`).

## Deferred (audited, specified, deliberately NOT implemented)

_None outstanding — #17 and #18 landed this session; the audit notes below are
kept as design rationale for what shipped._

- **#17 Streaming sixel encode (IMPLEMENTED).** `SixelRenderer::encodeBandStream(
  ImageSource $image, int $width, callable $write, ?int $height = null): void`
  emits the DCS header + full-image median-cut palette in ONE write, then one
  write per 6-row band, then the ST terminator — so a consumer starts writing to
  the TTY while later bands quantize. `render()` is now a thin sink that collects
  the same callbacks and `implode`s them, so streaming and one-shot are provably
  byte-identical (proven against the pre-existing snapshot suite and a 2304-config
  differential harness vs. the old `render()`). Design constraints the audit
  flagged and how they were honoured: (a) the palette is computed from the FULL
  image before any band ships — a private `encodeInto()` decodes the source once,
  keeps ONE `GdImage` open, and feeds a lazy `indexRows()` row generator; (b) the
  generator is a ROLLING WINDOW (reach = 1 for Floyd–Steinberg, 2 for Stucki/
  Atkinson, 0 for None) so band N's downward/forward error diffusion lands on
  band N+1's still-unyielded rows — this replaces the old `buildIndexGrid` +
  `ditheredIndexGrid` full-grid materialisation and drops peak memory ~34MB→24MB
  on the 500×400 corpus while output stays identical; (c) the graphics-newline
  `-` PREFIXES every band after the first and is folded into the band body (never
  emitted as a lone write, never touches the header); (d) tmux passthrough DOES
  have a streaming branch — `TmuxPassthroughDecorator::encodeBandStream()` opens
  `\x1bPtmux;`, ESC-doubles each chunk as it streams, and closes `\x1b\\`,
  byte-equal to `wrap(render())` because a sixel payload is one DCS whose only
  ESC bytes are the introducer and the ST (all interior bytes are printable), so
   per-chunk doubling composes exactly; it throws `LogicException`
   (`tmux.stream_not_sixel`) if the inner renderer is not Sixel — the band stream is
   a sixel-only capability, so unlike the one-shot `render()` (which wraps any
   protocol's final buffer) the streaming path has no meaning for a non-Sixel inner
   and refuses rather than silently buffering.

- **#18 GIF/APNG multi-frame decode (IMPLEMENTED).** New
  `ImageSource::fromAnimatedFile(string $path, int $maxPixels = self::MAX_PIXELS): Animation`
  sniffs the container: GIF87a/89a → `SugarCraft\Animation\Decoder` (**added
  `sugarcraft/sugar-animation` as a `require` line ONLY — no `repositories[]` in the
  committed manifest per the split-repo rule; CI injects the path-repo closure**);
  animated PNG (acTL before IDAT/IEND) → the new `@internal ApngDecoder` (pure-PHP
  fcTL/fdAT walk over the PNG container, zlib-inflate + per-row unfilter, a real
  dispose-op state machine — none keeps the canvas, background clears the frame
  rect, previous restores the pre-frame canvas — plus source/over blend and
   palette+tRNS expansion); a still PNG degrades to a single-frame `Animation`
   with delay `[0]` and a single-frame GIF returns one frame at its GCE delay;
   JPEG/WebP and any other container throw `animation.unsupported_format` (this
   entry point decodes only GIF/APNG animation — still PNG is the lone
   non-animated convenience); GIF frame delays are centiseconds in the GCE so
   they are ×10 to milliseconds. Audit constraint (c) honoured and HARDENED in
   review (PR #1442 round 1): `MAX_PIXELS` is checked PER FRAME
   (`image_source.too_large`) AND in AGGREGATE (`animation.too_many_pixels`), and
   the aggregate is computed from the frames the stream ACTUALLY carries — a
   metadata-only `collectFrames()` runs first and its count is reconciled against
   the `acTL` attestation (`apng.frame_count_mismatch`), because an attacker-authored
   `acTL` under-declaring the count would otherwise shrink the budget while the
   composite loop pays a full canvas per real frame; `Animation::MAX_FRAMES` is also
   enforced before compositing, not only in the constructor after the fact. The
   per-frame inflate is bounded with `gzuncompress($data, $expected)` and must land
   on `strlen() === $expected` (PNG scanline matrices are exact) so an oversized
   stream is refused rather than materialised. The loader caps the file READ at
   `ImageSource::MAX_BYTES` (a pixel budget cannot, because bytes must be resident
   before geometry is inspectable). **sugar-animation GIF walk (resynced upstream in
   `2d5117e1e` — keep the clone in lockstep):** `Flip\Decoder::parseHeader` used to
   skip image data from descriptor+10 (reading the LZW min-code-size byte as a
   sub-block length, no LCT skip); it now skips `$i + 11 + $lctBytes` and throws on a
   GCT or image descriptor truncated by EOF. mosaic's clone kept the OLD walk after
   that fix and the offset-equality gate then refused every valid GIF with full
   255-byte sub-blocks (real encoder output) — GD's tiny fixtures happened to re-sync
   the old walk, so the suite stayed green. `tests/ImageSourceGifFlipWalkParityTest.php`
   now pins the clone against flip's own `parseHeader()` offsets (via reflection) on
   every committed GIF fixture plus encoder-shaped 255-byte-sub-block and LCT GIFs: if
   flip's walk changes again that test goes red first. Remaining flip quirks the clone
   mirrors: blind fixed-8-byte GCE skip, one-byte advance on an unknown block, 256-frame
   slice. flip's `assembleFrameGif()` once wrote a frame's LCT BEFORE its image
   descriptor, so GD rejected every LCT frame; fixed in sugar-animation `9da784a81`, and
   `testGifWithLocalColourTablesPassesLayoutGate` now asserts LCT GIFs decode to every
   frame with the same pixels as a GCT control — no try/catch tolerance left.
      mosaic walks GIF image descriptors TWICE with byte-only structural passes (no
      LZW decode), each returning the ORDERED LIST of descriptor byte offsets:
      `ImageSource::gifHonestDescriptorOffsets()` — the spec-correct walk (skips the
      LCT AND the mandatory LZW min-code-size byte, throws on a truncated or unknown
      block) — and `ImageSource::gifFlipWalkDescriptorOffsets()`, a byte-exact clone of
      flip's own walk. `countGifFrames`/`countGifFramesAsFlipWalks` are thin `count()`
      wrappers kept for tests that assert the count relationship; the production loader
      reconciles the OFFSET LISTS. **The authoritative gate is ORDERED
      OFFSET-LIST EQUALITY run BEFORE flip (round-4 CRITICAL-2)**, not a count compare:
      `$honestOffsets !== $flipOffsets` → `animation.gif_frame_layout_mismatch`. A phantom
      descriptor planted inside a GCE body (reached by flip's blind 8-byte GCE skip) makes
      flip emit a frame the container does not describe — pre-resync it REPLACED a real
      frame at the same count (honest `{33,68,91}` vs flip `{33,56,91}`), post-resync it is
      ADDED (`{33,56,68,91}`). The replacement variant is what a count-only check
      would wave through and emit as authentic; equality refuses both. This SUPERSEDES
      the round-3 stance (count-only reconcile, clone as a loose `[real, real+1]` upper
      bound): demanding equality of the full OFFSET list, not just the count, is sound
      precisely because flip is only trustworthy when it lands on the exact positions a
      correct walk does. When the lists DO agree, `$declared` is simultaneously the honest
      count and flip's materialisation count, so the aggregate cost budget is EXACT, not a
      bound — and the ceiling itself (not a mis-estimate) is what stops the cell-array
      bomb. flip stores one PHP array per cell (~250 bytes, far heavier than a packed RGBA
      buffer), so `MAX_PIXELS` is NOT a memory bound for it; `FLIP_MAX_TOTAL_CELLS` caps
      the aggregate grid at ~100 MB and was recalibrated from 6 M down to 400 k cells in
      round-4 (CRITICAL-1: a legitimately-structured 60-frame 316×316 GIF — 5.99 M cells —
      materialised 1.5 GB / 20 s under the old ceiling). `FLIP_MAX_CELLS` (flip's 100k
      per-frame grid ceiling) is still checked up front so a ~316×316+ GIF gets a mosaic
      message, not flip's untranslated exception. **Decode runs over the ALREADY-VALIDATED
      bytes, never a second open of `$path`** (round-4 HIGH): the logical screen size comes
      from `unpack('vwidth/vheight', substr($bytes, 6, 4))` (not `getimagesize($path)`), and
      flip — whose `Decoder::decode()` still insists on a path and does its own
      `file_get_contents()` — is handed a private, `0600`, unlink-on-exit temp file of those
      bytes via `decodeGifFramesFromBytesSafely()`, so a post-read swap of the original
      path cannot be re-followed to bypass `MAX_BYTES`. That wrapper also arms a throwing
      error handler (flip emits raw GD warnings on corrupt GIFs) and maps any failure to one
      translated `animation.gif_decode_failed`. A post-decode `$declared !== count($flipFrames)`
      reconcile is retained as defence in depth (`animation.gif_frame_count_mismatch`,
      round-1 C2), though equality makes it unreachable in practice.
      **Net product consequence (blocking sibling finding):** because sugar-animation silently
      mis-decodes most real multi-frame GIFs (an ffmpeg 10-frame GIF arrives as ~2), and
      mosaic now refuses whenever flip's walk diverges from the honest one, the animated-GIF
      path is **safe-but-inert** for real-world multi-frame GIFs; full support needs the
      one-byte sugar-animation header-walk fix, which is out of this lib's authority. The APNG
      path is fully functional (pure-PHP decode, no sibling dependency).

    **Sixel DCS-state safety (rounds 1-2):** a sixel payload is exactly one DCS, so a
    half-written stream (a consumer `$write` throwing on a closed pipe, or a GD load
    error mid-band) strands the terminal inside DECGXL and swallows later output;
    `encodeInto()` emits the string terminator from a `finally` when the header reached
    the wire but the terminator did not. The "header delivered" flag is set BEFORE the
    `$write($head)` call, not after — a pty consumer that flushes bytes then dies on the
    FIRST write still triggers the guaranteed terminator (round-2 NEW-3; an orphan ST is
    inert, an open DCS is not). `TmuxPassthroughDecorator::encodeBandStream()` opens the
        `\x1bPtmux;` envelope LAZILY on the first real chunk (early inner failure writes
    nothing) with the same open-before-deliver ordering, and closes it in a `finally`.
    Both keep byte-identity with `render()` on the happy path. `readBoundedRegularFile()`
    stats the PATH first (stat never opens, so it cannot block) and demands `S_IFREG`
    BEFORE `fopen` — round-3 (R3-2) caught that the round-2 version opened the descriptor
    first and only then checked its type, which re-introduced the very FIFO hazard it
    closed: `fopen()` on a writer-less FIFO blocks forever, so a plain fifo path hung
    instead of refusing in microseconds (round-1's `is_file()` had rejected it without
    ever opening). It then re-checks `S_IFREG` on the SAME descriptor it reads to defeat
    the size-based swap (to `/dev/zero`/an endless special file) before a byte is slurped,
    capped at `MAX_BYTES` (round-2 TOCTOU finding); `ApngDecoder::decode()` verifies the
 8-byte signature and
    a hard `HARD_MAX_DIM` ceiling so a direct call cannot decode a non-PNG blob or reach
    `str_repeat()` with a float operand when the pixel budget is disabled.
   `DiskCache::FORMAT_VERSION` was NOT bumped: #17 is byte-identical on every existing
   render path and #18 is purely additive (a new method + a new class + fail-fast
   guards that only turn previously-silent corruption into loud errors), so no
   already-cached bytes change meaning.

## This session's API additions (2026-09, upstream-track PR)

- **[kitty() force factory]** `Mosaic::kitty()` mirrors `iterm2()`/`sixel()` —
  callers previously had to reach through `Mosaic::builder()->withRenderer(new
  KittyRenderer())` for a Kitty pin. `supportedProtocols()` also lists `ascii`
  now (the `ascii()` factory predated the roster; the list had drifted).
- **[fromRgb()]** `ImageSource::fromRgb(string $bytes, int $w, int $h, bool
  $hasAlpha = false)` ingests a raw RGB24/RGBA scanline buffer with no
  container: exact-length + `MAX_PIXELS` guards first, one O(n)
  imagesetpixel pass into a truecolor GD image, then the existing `fromGd()`
  encode. sugar-video's `GraphicsRenderer` switched its raw-frame path from a
  per-frame `toGd()+imagepng` round-trip to this (short/malformed buffers keep
  the old clamping path). RGBA byte alpha 255=opaque maps to GD 0=opaque via
  `intdiv((255-$a)*127, 255)`.
- **[ImageLayer windowing]** The phlix-console-client PosterLoader's
  hand-rolled policy is now first-class: `ImageLayer::digestFor($bytes,$w,$h)`
  (content+cell-footprint window key — same bytes at another size is a
  different terminal allocation), placements register their window digest, and
  `release(int $id): string` / `releaseAllExcept(array $keepIds):
  array<int,string>` return the protocol delete sequences to emit when a
  viewport window moves. The layer takes an OPTIONAL `?Renderer` at
  construction for exactly that; without one the releases still un-register
  and report `''`. Deliberate: releasing KEEPS the content→id dedup (ids are
  content identity; a re-placed image reuses its id and stale scrollback
  markers repaint correctly), matching the documented `removeById()`
  never-reuse semantics. The two indexes split on purpose: WINDOW digests
  (`imageIdForDigest`/`trackedDigests`) describe what is placed NOW, so
  `release()`, `releaseAllExcept()` and `removeById()` forget the freed id's
  digests — otherwise a check-then-place viewport would trust a stale entry
  and skip the re-placement the terminal needs after a scroll-back.
- **[poster conveniences]** `Mosaic::poster()` / `posterAsync()` /
  `posterFile()` fetch-or-load → render at cell size → consult/populate a
  `DiskCache` keyed by `DiskCache::key($url,$w,$h,$protocol)` in ONE call,
  with the SSRF guards (`allowedHosts` seam) passed straight through to
  `ImageSource::fromUrl[Async]()`. Null `$cellH` keys on a `-1` sentinel
  (documented): the aspect-derived height is not stable across image swaps.
  Default scale for posters is `Scale::Fill` when the mosaic has no explicit
  scale — cover-cropping against CELL_ASPECT is what keeps portrait posters
  unsquashed (see the v6 FORMAT_VERSION note).
- **[fromModeString()]** `Mosaic::fromModeString(string $mode): ?self` parses
  `auto|sixel|kitty|iterm2|halfblock|half|ansi|quarterblock|quarter|ascii|
  ansi256|truecolor|chafa` (case-insensitive, trimmed; `ansi256`/`truecolor`
  select the AsciiRenderer tinted accordingly — the client config's mapping).
  Unknown → `null`, never throw, so callers phrase their own error.
- **[Builder no longer defaults to Sixel]** `MosaicBuilder::build()` with no
  renderer auto-detects via the same `Mosaic::auto()` path (and threads a
  builder dither into the auto-resolved SixelRenderer when detection lands
  there). The old silent-Sixel default emitted DCS payloads a non-Sixel
  terminal cannot display. Tests that depend on the detection outcome MUST
  clear the terminal env keys (see MosaicBuilderTest::setUp) — `Detect::probe()`
  reads live env and is NOT cached (`cached()` is the caching wrapper).
- **[auto() restructured]** `Mosaic::auto()` is now one path with two stages:
  `Detect::probe()` is authoritative when it identifies any graphics protocol;
  sugar-colorprofile's `TerminalProbe` runs ONLY as the explicit fallback when
  Detect found none, and its Kitty/ITerm2 hints feed the same
  `fromCapability()` selection (tmux wrap included) instead of a parallel
  hand-rolled construction. Precedence everywhere: kitty → iterm2 → sixel →
  chafa → halfblock. The old palette branches had a latent bug (passed
  `has(Color256)` as `Capability::kitty()`'s `$inTmux` arg) — gone with the
  unification.
- **[Sixel alpha is real]** `SixelRenderer::supportsAlpha()` is now `true` and
  the encoder emits DEC's `#0;2;P` transparent-background register when (and
  only when) the resized canvas contains fully-transparent (GD alpha 127)
  pixels — palette indices then shift to 1..N and hole pixels are simply never
  painted (and diffuse no dither error). Opaque images encode byte-for-byte
  exactly as before, so every pre-existing sixel snapshot stays valid. GD
  averages alpha during `imagecopyresampled`, so only exact-127 counts as a
  hole; blended edge pixels keep their colour deliberately.
- **[Sixel alpha perf note]** The transparency probe (`hasTransparentPixels`)
  is a full `imagecolorat` sweep of the pixel canvas on every render — cheap
  per pixel but the hot sixel path (video frames) pays one extra
  O(pixelW·pixelH) pass even for opaque sources, where it can never
  short-circuit. Deliberate: the background register must be decided before
  median-cut, so folding the probe into the sampling/grid passes cannot
  remove the dependency, and gating on container alpha is blind here because
  GD re-encodes every decoded source as colour-type-6 PNG. The streaming encode
  (#17, now implemented) did NOT eliminate it: the background register and the
  median-cut palette are both header decisions that must be computed from the
  FULL image before the first band ships, so `hasTransparentPixels` stays a
  whole-canvas pre-pass in `encodeInto()`. Band-local hole discovery would
  require deferring the header, which breaks the byte-identical-with-one-shot
  guarantee that #17 is built on.
- **[Roadmap — emitter idiom split, do NOT unify]** `Support\OutputOptimizer`
  (A-01/A-13/A-14) streams a render loop: it sees cells one at a time, holds
  the six-channel pen delta over the row it is writing, and closes rows with a
  scoped restore of the caller's entry style. sugar-cellbuffer's
  `Buffer::toAnsi()` is an independent coalescer over a FINISHED cell grid —
  different mechanism, different lifecycle, no shared state. Chafa likewise
  keeps its printer-side pen delta (`emit_attributes_truecolor`) and its
  grid-side passes separate. Folding one into the other would force either a
  buffering render pass or a pen-state grid walk; the §4.15 dedup pass is the
  place to revisit, not a bugfix lane.
  **A-01 dedup pass verdict (W10):** the run/pen POLICY split above stands —
  but the one piece that was genuinely duplicated three ways, the SGR
  PARAMETER SPELLING of a pen ("38;2;r;g;b" / "38;5;N"), now has a single
  home: sugar-core `Ansi::fgRgbParams()`/`bgRgbParams()`/`fg256Params()`/
  `bg256Params()` (+ `backgroundPenParams()` for the 38;→48; selector
  rewrite). `OutputOptimizer::trueColor()`/`indexed256()` and sugar-cellbuffer's
  `SgrEmitter` compose from it, so a pen value can never be spelled two ways.
  Byte-identical by construction — the frozen mosaic digests are the proof.
- **[blue-noise texture provenance (C-05)]** `OrderedTexture::blueNoise64()`
  embeds Christoph Peters' 64×64 void-and-cluster blue-noise table
  (LDR_RGB1_0.png, https://momentsingraphics.de/BlueNoise.html) released
  under CC0 — the same bytes chafa carries in chafa-noise.c
  (`blue_noise_src`, attribution comment at :22-26). Keep the provenance in
  sync if the table is ever re-rolled: the layout is channel-interleaved
  `[pixel][ch]` with pixel = x + y*64 (gen_mods' NOISE read
  `texture_data[texture_index * channels + ch]`), recentered as
  `(byte - 128) * magnitude` with NTC-2 symmetric rounding, and the Sixel
  renderer scales NOISE magnitude by `NOISE_BIAS_SCALE` (0.1) mirroring
  chafa's `intensity * 0.1f` — unlike ORDERED, it never takes the depth
  ladder (chafa-canvas.c applies the ladder to ORDERED only).
- **[pattern:pen-delta-sgr]** `Support\OutputOptimizer` (A-01) is the SGR
  attribute-reuse idiom from chafa's `emit_attributes_truecolor`
  (chafa-canvas-printer.c:139-215): pen state is keyed on the six SGR channels
  the emitters actually use, and `cell()` prints only the sequences for
  channels that CHANGE — an unchanged pen costs zero control bytes. Blanks
  never waste a sequence: `blank()` copies the previous cell's foreground
  (chafa symbol-table behavior), so a run of spaces behind a colour change
  stays byte-free. Repeat glyph runs are coalesced and flushed BEFORE any
  other byte (SGR, attribute toggle, row end) so interleaving with pen traffic
  stays byte-exact. `finishRow()` closes with a scoped restore of the caller's
  ENTRY style (foreground/background captured at construction) rather than a
  blunt `ESC[0m`, so an app that launched the mosaic blinking/underlined keeps
  its rendition. Byte-identical to the pre-A-02 inline appends by design — do
  not "simplify" the delta into a per-cell reset.
- **[gotcha:kernel-neighborhood-sum]** A diffusion kernel is only correct if
  every source error weight lands on exactly one target offset: audit by
  ROW-NEIGHBORHOOD SUM, not by eye. The shipped Stucki table had its `y+1` row
  literally duplicating the `y+2` row, so the kernel conserved only 32 of 42
  error units — 24% of the diffused error vanished silently and no render
  snapshot caught it (C-01). `DitherKernelTest` now pins conservation per
  kernel (Floyd–Steinberg 16/16, Stucki 42/42, Atkinson 6/8 halved) plus the
  exact offset lists. Two laws when fixing a found defect: (1) grep for SECOND
  copies of the table before editing — the "identical" charts-lib kernel was a
  phantom (one code path already delegated to sugar-image, zero tests);
  (2) an all-green suite does NOT prove a kernel — only the sum invariant does.
- **[gotcha:dither-bias-architecture]** Ordered/blue-noise dithering here is
  an ADDITIVE PRE-QUANTISATION BIAS folded into `loadBase()` (bias added to
  the sample before palette projection), NOT a matrix-threshold dither like
  chafa's. Consequence for reviewers: do not "port" chafa's threshold
  semantics onto it; the bias form was chosen so the existing color distance
  projection stays the sole quantiser (PC-8). The bias magnitude rides the
  depth ladder for ORDERED only (chafa-canvas.c applies the ladder to ORDERED
  noise, never to NOISE/blue-noise — see the provenance entry above).
- **[convention:rec709-saturation]** Saturation/luma mixing uses ITU-R
  Rec.709 coefficients (0.2126/0.7152/0.0722) deliberately. Chafa's
  `boost_saturation_rgb` carries a 0.144 blue coefficient — a typo (its own
  row sums to 1.0 only with 0.0722). We fixed upstream; DO NOT copy the 0.144
  value back in the name of byte parity (B-15 / NTC-1 ruling: adopt upstream
  technique, refuse upstream typos).
- **[gotcha:e12-pixel-cap-law]** E-12 (chafa campaign): the eager pixel caps
  are load-bearing and KEPT — raising one requires measurement, and only
  after E-01's decode clamp (W1). The law behind them: the RESIDENT form of
  an animated stream stays an indexed cell grid under a cell ceiling
  (sugar-animation's `Decoder::MAX_CELLS`, echoed here by
  `ImageSource::FLIP_MAX_CELLS`), never N × W × H × 4 RGBA bytes held for
  the playback lifetime. The ban is on residency, not on conversion: a
  transient single-frame true-colour pass at USE time is E-12-clean — the
  sugar-video `GifDecoder::upscaleToTarget()` shape materialises only the
  current frame inside its braces and destroys every GD allocation before
  returning, so the resident form stays the indexed cell grid. Decode-time
  capture via `AnimationFrame::rgbaBytes()` was ruled out for exactly that
  reason (`hydrate()` holds every frame eagerly). Corollary, the
  single-resample rule: decode at the source's own pixel size so the
  resident grid IS the 1:1 composited frame, and spend the one lossy
  resample at use time in true-colour space — two lossy resamples with an
  invented aspect in the middle is the double-loss this law closes.

- **[Immutability mechanism — the local variant is law]** (SI-45,
  stamping findings sugar-image-052/053): this lib implements the
  AGENTS.md immutable+fluent law with the CLONE-PAIR — `new self(...)` /
  `new static(...)` carrying the explicit promoted-readonly argument
  list — not `sugar-core`'s `Mutable` trait or a private `mutate()`.
  The clone-PAIR preserves the invariant (no wither ever mutates
  `$this`), and the argument list is deliberate: it makes every field's
  fate in every wither visible at the call, which the trait's
  property-swap hides. `return $this` no-op guards inside withers are
  doc-ADJUDICATED idempotence guards (same value → same object is
  observably identical to a copy for these value objects), not
  contract breaks. Do not "converge" this onto the trait in passing
  work; if a future refactor moves a carrier to `Mutable` (the >=7
  positional rule), it moves WHOLE with its tests, never halfway.
  The null-handling audit the same row owes: every nullable-parameter
  wither here (`SixelRenderer::withIntensity/withFlatten/withQuirks`,
  `MosaicBuilder::withResize/withSixelIntensity/withSixelMaxColors`,
  `KittyOptions::withChunkBytes`, `AdaptiveImage::withAsync`,
  `Capability::withCellSize/withDefaultColors/withTerminalFacts`)
  documents its null as a TERMINAL meaning — release-to-default,
  inherit, unknown, or never-polled — and in each case unset and null
  resolve to the same state at use time, so AGENTS.md's own clause
  ("no sentinel where null is itself the meaning") applies exactly:
  this lib carries ZERO `$XSet` sentinels BY DESIGN, and one belongs
  nowhere unless a new wither gains a state where "never passed" and
  "passed null" observably differ.

- **[Two upstreams, one vocabulary]** (SI-44): this lib answers to TWO
  upstreams and its `Mirrors` citations must name the right one.
  `charmbracelet/x/mosaic` (Go) is the **architecture** source: the
  protocol tiers and their ladder (Kitty/Sixel/iTerm2/HalfBlock/
  QuarterBlock/ASCII/Chafa fallback), layered-image management, the
  functional-options picker, and the experimental async image pipeline
  — all mirrored at CONCEPT level, because Go channels/types have no
  class-for-class PHP twin. **chafa** (C; its reusable core is
  historically chicle) is the **pixel-semantics** source: symbol tables
  and tags, canvas modes, dither modes, the PNN quantizer, levels
  stretch, optimization levels, the termdb table, the pixel-map
  reduction, and the iTerm2/quarter-block/sixel wire laws — these are
  restated faithfully, some transcribed verbatim. When a renderer
  cites both, the tier name is mosaic's and the arithmetic is chafa's.
  Classes with NO upstream twin (the whole Detect/Tmux/Passthrough/
  Screen packetizer family, DiskCache, CellGeometry/CellSize, the
  Concerns gates, support binary-locators, AsyncRenderer's pacing) say
  "Mirrors no upstream — SugarCraft addition" plainly: false provenance
  is worse than none, and the roster check is
  `grep -L 'Mirrors\|Upstream equivalent\|Provenance' src/**/*.php`
  which must stay empty for src/. The lib's format sniff additionally
  mirrors the kitty codec roster's ordering (a THIRD name — the kitty
  graphics protocol docs), which is a wire-format source, not an
  architecture source. Test files are exempt: they prove THIS lib's
  contract and citing upstream per-test would be theatre.

- **[Named-threshold roster]** (si-S22, 2026-12-17, finding sugar-image-016):
  every wall-clock threshold this lib's tests arm or print lives on this
  roster; changing one is a deliberate act, so the same commit edits the
  row. The law the roster serves: a timing number is DIAGNOSTIC, never the
  verdict — the verdict is an event (`assertChildReaped()` polling /proc
  until the pid is gone, or the exception the drain raises).
  - `tests/ChafaRendererChildTest.php` — the 3.0s figure in the
    `[si-S22 diagnostic]` lines of the wedge-version and silent-wedge arms.
    It was two `assertLessThan(3.0)` verdicts (~10x margins over the
    200ms/150ms reap ladder) and was demoted to stderr output: on a loaded
    host interpreter boot alone eats 3s while the ladder works perfectly,
    which is the flake class the finding names.
  - `tests/bootstrap.php` — the 5s async safety-timer cap and its ~1s
    LoopPin headroom, self-documented there as "a THRESHOLD, not a
    certainty" with the re-measure recipe; `pinStableClock()` stays the
    FIRST touch of `Loop::get()` in the file (the headroom comment is
    prose above it, never a second call site).
  - `src/Renderer/ChafaRenderer.php` `TERM_GRACE_MS = 1000` — production
    reap-ladder grace; tests override it via `setReapBudgetsForTesting`
    (the wedge arms use 200/150ms), so the roster entry is the default,
    not the fixtures.
  - `tests/ChafaRendererChildTest.php` `assertChildReaped()` 2.0s /proc
    poll deadline — the event-bound itself; it bounds the WAIT for the
    reap event, it does not replace it, so unlike the demoted 3.0s it is
    the verdict's own timeout and stays.

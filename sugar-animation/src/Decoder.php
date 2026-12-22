<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * Decode a GIF — from disk via {@see self::decodeFile()} or in-memory via
 * {@see self::decodeBytes()} (E-07) — into {@see Frame}s, using ext-gd's
 * `imagecreatefromstring()` for in-memory single-frame extraction and
 * a hand-rolled GIF89a parser for per-frame timing.
 *
 * ## Which entry point (sugar-animation-016)
 *
 * Four public doors over ONE walk, two ingress shapes × two result shapes.
 * Pick by what you hold and what you need:
 *
 * | You hold       | You need                                            | Call |
 * |----------------|-----------------------------------------------------|------|
 * | a path on disk | the whole animation as one value: frames, loop plays, stop reason | {@see self::decodeFile()} — the canonical file door |
 * | a path on disk | a bare `list<Frame>` (legacy shape)                 | {@see self::decode()} — `@deprecated`, see its docblock |
 * | bytes in memory | frames streamed lazily, one at a time              | {@see self::decodeBytes()} — the canonical bytes door |
 * | bytes in memory | the whole animation as one value                   | {@see self::decodeBytesWithMeta()} |
 *
 * The doors are defined in terms of each other, never re-implemented:
 * `decodeFile()` is `decodeBytesWithMeta()` over the bytes `readFile()`
 * audited, and the deprecated `decode()` is `iterator_to_array()` over
 * `decodeBytes()` — DecodeBytesParityTest pins those equalities.
 *
 * Parses the GIF Logical Screen Descriptor and Global Color Table (GCT)
 * from the header, then walks the frame stream to:
 *   1. Find each frame's Graphic Control Extension (GCE) delay, disposal,
 *      and transparent-index values.
 *   2. Extract the per-frame local color table when present.
 *   3. Build a single-frame GIF in memory compatible with
 *      `imagecreatefromstring()`.
 *   4. Downsample each frame using the area-average method.
 *
 * Disposal methods are tracked per-frame and passed to {@see Frame}
 * so callers can render correctly when animating.
 *
 * Mirrors namzug16/gifterm (GIF→cell-grid playback walk), namzug16/libnsgif gif.c (loop-extension semantics) and chicle (frame-delay inheritance); the ext-gd implementation is original SugarCraft work (2026-12-21).
 */
final class Decoder
{
    /**
     * Maximum allowed cell-grid product (cellsW * cellsH) to prevent
     * excessive memory allocation from untrusted input.
     *
     * Public so a caller can SIZE ITS REQUEST rather than discover the bound
     * by catching the exception: {@see CellSampler} area-averages in PHP,
     * one `imagecolorat()` per source pixel per cell, so the grid is both the
     * memory and the time budget (MEASURED: a 6-frame GIF at 316×316 ≈ 100k
     * cells costs ~1.1s and ~288MB). sugar-video's graphics modes ask in
     * PIXELS, which for an ordinary 80×24 terminal is ~384k — six times over
     * this line, and a hard failure rather than a slow success.
     */
    public const MAX_CELLS = 100_000;

    /**
     * Maximum GIF logical-screen area in pixels (header width * height).
     *
     * {@see self::MAX_CELLS} bounds only the OUTPUT grid; the compositing canvas
     * and the DISPOSAL_PREVIOUS snapshot are allocated truecolor at the SOURCE
     * screen size, and GD decodes each frame before it is downsampled — so a
     * crafted 65535x65535 header would ask for ~17 GB before any cell cap ever
     * ran. 2,000,000 px (~1414x1414) keeps each canvas at ~8 MB and stays far
     * above any GIF worth playing in a terminal.
     */
    public const MAX_TOTAL_PIXELS = 2_000_000;

    /**
     * Joint budget (SA-D2, -003b/-017): the caps above bound each dimension
     * separately, but residency is their PRODUCT — a 100k-cell grid ×
     * MAX_FRAMES frames is 25.6M cell arrays (~150 B each) materialised by
     * decode()'s eager collect. The walk refuses when
     * cellsW × cellsH × frameCount crosses this line, so the footprint of a
     * file the other caps call valid is a disclosed number, not a surprise.
     * 2,000,000 mirrors the screen-pixel cap and still plays a 256-frame
     * animation full-screen on a 120×60 cell grid.
     */
    public const MAX_TOTAL_CELLS = 2_000_000;

    /**
     * Maximum frames per animation so a pathological file cannot OOM the
     * walk or the composited list. The README documents this line as 256.
     */
    public const MAX_FRAMES = 256;

    /**
     * Upper bound on the bytes the file entry points may ever buffer —
     * {@see self::readFile()} and {@see AnsiArt::fromFile()} read at most
     * this + 1 and decide on the length actually seen (SA-D1, the engine
     * twin of candy-gifview's gifview-16 cure): no check-then-read ladder a
     * growing file can slip, and a stat that cannot express the size fails
     * CLOSED instead of skipping the gate. {@see self::decodeBytes()} and
     * {@see AnsiArt::fromString()} enforce the same ceiling on already
     * resident bytes so a host cannot steer past the cap, but the memory
     * cost there is the caller's own. 64 MiB matches the candy-gifview host
     * gate, so the library refuses no file its flagship viewer would have
     * played. The other caps above bound decoding and compositing once the
     * bytes exist.
     */
    public const MAX_INPUT_BYTES = 64 * 1024 * 1024;

    /**
     * Headroom over {@see self::MAX_FRAMES} the header walk tolerates before
     * it fails loud (SA-D1, -001): the legal path slices a flood down to
     * MAX_FRAMES silently, but a stream carrying more than cap + slack
     * descriptors is a pathological file, and the walk must stop mid-scan
     * instead of appending unboundedly and slicing at the return.
     */
    private const FRAME_WALK_SLACK = 256;

    /**
     * Test seam (sugar-animation-070): counts every entry into
     * {@see self::skipSubBlocks()} — the lib's only sub-block walker — so
     * a pin can SEE how many block walks a public entry point pays.
     * decodeFile() used to walk the bytes twice (frame list, then
     * loopCount() over the same buffer); the one-walk pin in
     * DecodedAnimationTest zeroes this around the call and asserts the
     * count equals what decodeBytes() pays. A wall-clock pin would flake
     * under CI noise; this cannot.
     */
    private static int $subBlockWalkEntries = 0;

    /**
     * Render a byte count the way the refusal messages promise: "64 MiB",
     * not "67108864 bytes" (SA-D1, -053). Binary units, up to two decimals
     * with trailing zeros trimmed.
     *
     * sugar-animation-063 (2026-12-21) doc decision: documented public
     * helper, not @internal — hosts formatting their own size refusals
     * should reuse this exact voice, and the README "Public helpers" table
     * row is its discoverable surface.
     */
    public static function humanBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $magnitude = 0;
        $value = (float) abs($bytes);
        while ($value >= 1024 && $magnitude < count($units) - 1) {
            $value /= 1024;
            $magnitude++;
        }
        $number = $magnitude === 0 || floor($value) === $value
            ? (string) (int) $value
            : rtrim(rtrim(sprintf('%.2f', $value), '0'), '.');

        return ($bytes < 0 ? '-' : '') . $number . ' ' . $units[$magnitude];
    }

    /**
     * Read the GIF logical screen dimensions straight off the header, without
     * walking a single frame (sugar-animation-019).
     *
     * A cheap probe for hosts that only need "how big is it?" before deciding
     * what grid to ask {@see self::decodeBytes()} for — the shape sugar-video's
     * `GifDecoder::gifScreenDims()` and sugar-image's
     * `ImageSource::animatedFramesFromGif()` header read each re-implemented as
     * a private byte-slice. This is the Logical Screen Descriptor ONLY: bytes
     * 6..9, little-endian, exactly the pair {@see self::parseHeader()} starts
     * from. It never enters the block walk, so it reports dimensions for a
     * stream whose frame walk would be refused (a GCT or Image Descriptor
     * truncated by EOF), and it never clips a rect or counts a frame — the
     * structural guarantee DecoderHugeDescriptorTest pins.
     *
     * @return array{width: int, height: int}|null  null when the bytes carry no
     *         readable GIF87a/GIF89a Logical Screen Descriptor (shorter than the
     *         13-byte header, or a signature the container spec does not name).
     *         A zero dimension is a VALID read returned as-is — the crafted
     *         zero-screen refusal stays {@see self::decodeBytes()}'s job, not a
     *         probe's.
     */
    public static function peekDimensions(string $bytes): ?array
    {
        if (strlen($bytes) < 13
            || (substr($bytes, 0, 6) !== 'GIF87a' && substr($bytes, 0, 6) !== 'GIF89a')) {
            return null;
        }

        return [
            'width'  => ord($bytes[6]) | (ord($bytes[7]) << 8),
            'height' => ord($bytes[8]) | (ord($bytes[9]) << 8),
        ];
    }

    /**
     * The scale-to-fit cell grid for a source box: shrink it UNIFORMLY (an
     * aspect-preserving `sqrt` fit) until its cell product fits
     * {@see self::MAX_CELLS}, never below one cell per axis
     * (sugar-animation-019).
     *
     * This is the clamp sugar-video's `GifDecoder::graphicsDecodeGrid()` carried
     * twice in one method, hoisted here so the residency bound lives in ONE
     * place next to the constant it bounds. {@see self::MAX_CELLS} is a
     * residency ceiling, not a presentation choice: {@see CellSampler}
     * area-averages one `imagecolorat()` per source pixel per cell, so a grid
     * over the line is a slow, multi-gigabyte way to fail rather than an
     * instant one.
     *
     * The refusal polarity matches {@see self::decodeBytes()}'s grid gate
     * exactly: the boundary is `w * h > MAX_CELLS` (strictly greater), so a box
     * of exactly {@see self::MAX_CELLS} cells passes through untouched and one
     * cell over is scaled down to a grid decodeBytes() would ACCEPT. A
     * non-positive axis is never over the line (its product is <= 0), so it too
     * passes through verbatim — fitCells() is a fitter, not a gate; the
     * positive-dimension refusal stays decodeBytes()'s. The `max(1, ...)` floor
     * is carried verbatim from the gifview/video math, so a degenerate box that
     * is one cell wide and more than MAX_CELLS tall still lands on one cell per
     * axis rather than being re-squared — the formula is preserved, not
     * re-invented.
     *
     * @return array{0: int, 1: int}  the fitted `[width, height]` cell grid.
     */
    public static function fitCells(int $w, int $h): array
    {
        if ($w * $h > self::MAX_CELLS) {
            $scale = sqrt(self::MAX_CELLS / ($w * $h));
            $w = max(1, (int) floor($w * $scale));
            $h = max(1, (int) floor($h * $scale));
        }

        return [$w, $h];
    }

    /**
     * Decode a GIF file on disk into a list of {@see Frame}s.
     *
     * @deprecated sugar-animation-016 (2026-12-21): the legacy shape — a
     *             bare `list<Frame>` from path ingress — cannot carry the
     *             loop policy or the walk's stop reason, so it reads as a
     *             peer of {@see self::decodeFile()} while being strictly
     *             less of an answer. The replacement is
     *             {@see self::decodeFile()} for path ingress (call
     *             `->frames()` for the identical list) or
     *             {@see self::decodeBytes()} for bytes you already hold;
     *             the class docblock carries the decision table. Behavior
     *             is FROZEN — this stays defined as read-then-decodeBytes
     *             and DecodeBytesParityTest keeps pinning the parity until
     *             removal, scheduled for 1.0.0, the pre-1.0 grace ending
     *             at that release.
     *
     * Path ingress is the legacy shape (E-07): the file is read once here and
     * every frame then arrives through {@see self::decodeBytes()}, so this
     * method and its bytes sibling share exactly one walk and the parity
     * between them is pinned by DecodeBytesParityTest. Sibling libraries that
     * already hold validated bytes (sugar-image's bounded GIF ingress) must
     * call {@see self::decodeBytes()} directly — staging a temp copy of the
     * bytes to satisfy this signature is the TOCTOU hazard class E-07 removes.
     *
     * @return list<Frame>
     */
    public static function decode(string $path, int $cellsW, int $cellsH): array
    {
        return iterator_to_array(self::decodeBytes(self::readFile($path), $cellsW, $cellsH), preserve_keys: false);
    }

    /**
     * The canonical file decode as a single value (SA-G1 -006): frames,
     * loop policy, and the walk's stop reason, captured where the truth
     * lives instead of re-guessed by every consumer. This is the file door
     * the class-level decision table names canonical (sugar-animation-016)
     * — the flagship example and the README headline both run through it.
     *
     * Same ritual {@see self::decode()} already runs — one bounded read,
     * one walk — and the loop count rides the header walk as its byproduct
     * (sugar-animation-070): this is {@see self::decodeBytesWithMeta()}
     * over the bytes {@see self::readFile()} audited. The input gates stay
     * gates: a stream the caps refuse THROWS before any animation exists,
     * exactly as through {@see self::decodeBytes()}; `stopReason()` only
     * ever describes walks that were allowed to run.
     */
    public static function decodeFile(string $path, int $cellsW, int $cellsH, bool $withCanvasRgba = false): DecodedAnimation
    {
        return self::decodeBytesWithMeta(self::readFile($path), $cellsW, $cellsH, $withCanvasRgba);
    }

    /**
     * Read a GIF file on disk into bytes for {@see self::decodeBytes()} and
     * {@see self::loopCount()} — the ingress half of {@see self::decodeFile()}
     * exposed so a host can read once and feed both the frame stream and the
     * loop-count inspection without a second open of the path.
     */
    public static function readFile(string $path): string
    {
        if (is_dir($path)) {
            // -043: a directory is not "no such file" — name the observed shape.
            throw new \RuntimeException(Lang::t('decoder.not_a_file', ['path' => $path]));
        }
        if (is_file($path) === false) {
            throw new \RuntimeException(Lang::t('decoder.no_file', ['path' => $path]));
        }
        // -027 (engine twin of gifview-16): the gate IS the read, not a
        // promise made one syscall earlier. The old ladder — a filesize look,
        // then a whole-file file_get_contents — failed both halves: a file
        // that grew between the two calls slipped past the cap, and a stat
        // that cannot express the size (false on any cleared-cache race) let
        // the check fail OPEN. Here at most MAX_INPUT_BYTES + 1 bytes are
        // ever pulled and the length actually seen decides. The +1 of
        // headroom is the whole point: reading AT the cap could not tell
        // "exactly at the cap" from "grew past it mid-read".
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(Lang::t('decoder.unreadable', ['path' => $path]));
        }
        $bytes = stream_get_contents($handle, self::MAX_INPUT_BYTES + 1);
        fclose($handle);
        if ($bytes === false) {
            // Read refusal is not "not a GIF" — the bytes were never even seen.
            throw new \RuntimeException(Lang::t('decoder.unreadable', ['path' => $path]));
        }
        if (strlen($bytes) > self::MAX_INPUT_BYTES) {
            throw new \RuntimeException(Lang::t('decoder.input_too_large', ['max' => self::humanBytes(self::MAX_INPUT_BYTES)]));
        }

        return $bytes;
    }

    /**
     * E-02: the NETSCAPE2.0 loop extension in GIF bytes, normalised to total
     * playthroughs (mirror of libnsgif's app-extension intake, namzug16/libnsgif gif.c:808 and
     * :862-871 — the block at 0x21 0xFF whose 11-byte identifier is
     * "NETSCAPE2.0" or its Animation Shop twin "ANIMEXTS1.0", carrying the
     * sub-block 0x03 0x01 &lt;lo&gt; &lt;hi&gt;).
     *
     * Semantics follow libnsgif VERBATIM on the raw value: "The value in the
     * source data means repeat N times after the first implied play. A value
     * of zero has the special meaning of loop forever." — so raw 0 is
     * infinite and raw N>0 is N+1 total playthroughs (libnsgif's own
     * `if (loop_max > 0) loop_max++`). NOTE the browser split-brain this
     * sides with: Chrome-family readers treat the raw value as the TOTAL, so
     * a raw 1 loops once-then-stops there but plays twice here; libnsgif,
     * GraphicsMagick and the Netscape spec text all read it as EXTRA repeats,
     * and that is the reading pinned.
     *
     * The value returned here is already the PLAYS count — iterations + 1 in
     * libnsgif's own arithmetic — so it feeds {@see Player::withLoops()}
     * directly; a call site must not increment it again.
     *
     * A stream with NO loop extension reports null = infinite. That is the
     * deliberate divergence from libnsgif's internal `loop_max = 1` seed
     * (namzug16/libnsgif gif.c:1601): chicle and every browser play an unauthored animation
     * forever (chicle-gif-loader.c carries zero loop references — the CLI
     * never consumes the field at all), and an inspection API that answered
     * "play once" for the overwhelmingly common unauthored file would hand
     * hosts a wrong default. Hosts wanting play-once ask for it explicitly
     * via {@see Player::playOnce()}.
     *
     * Multiple loop extensions: LAST wins, matching libnsgif's overwrite on
     * every recognised block. Structural corruption ends the walk where it
     * is and reports what was captured (null when nothing was) — this is an
     * inspection over possibly-unvalidated bytes, so it never warns and
     * never throws on truncation; only a bad signature raises (same gate as
     * {@see self::decodeBytes()}).
     *
     * Kept public for standalone inspection (sugar-animation-070) even
     * though the canonical decodes no longer pay this second walk: the
     * loop count is captured as a byproduct of {@see self::parseHeader()}
     * on the walk that builds the frame list. Both walks recognise blocks
     * through the one {@see self::matchLoopBlock()} seam, so the answers
     * cannot drift — pinned by DecoderLoopCountTest.
     */
    public static function loopCount(string $bytes): ?int
    {
        if (strlen($bytes) < 13
            || (substr($bytes, 0, 6) !== 'GIF87a' && substr($bytes, 0, 6) !== 'GIF89a')) {
            throw new \RuntimeException(Lang::t('decoder.not_gif'));
        }
        $len = strlen($bytes);
        $packed = ord($bytes[10]);
        $hasGct = (bool) ($packed & 0x80);
        $gctBytes = $hasGct ? (1 << (($packed & 0x07) + 1)) * 3 : 0;
        if ($hasGct && 13 + $gctBytes > $len) {
            return null; // GCT runs past EOF: there is no block stream to inspect.
        }

        $loops = null;
        $i = 13 + $gctBytes;
        while ($i < $len) {
            $blockType = ord($bytes[$i]);
            if ($blockType === 0x3B) {
                break; // GIF trailer.
            }
            if ($blockType === 0x21) {
                $label = ord($bytes[$i + 1] ?? '');
                if ($label === 0xF9) {
                    // Honor the declared block length (sugar-animation-024):
                    // real-world encoders always emit the 8-byte `21 F9 04
                    // …00` GCE, but the walk stays declaration-driven so a
                    // crafted length byte cannot desync it from parseHeader().
                    $i = self::skipSubBlocks($bytes, $i + 2, $len);
                    continue;
                }
                if (self::matchLoopBlock($bytes, $i, $loopPlays)) {
                    $loops = $loopPlays;
                }
                $i = self::skipSubBlocks($bytes, $i + 2, $len);
                continue;
            }
            if ($blockType === 0x2C) {
                if ($i + 10 > $len) {
                    break; // Descriptor cut short by EOF — the walk ends here.
                }
                $descPacked = ord($bytes[$i + 9]);
                $lctBytes = (bool) ($descPacked & 0x80) ? (1 << (($descPacked & 0x07) + 1)) * 3 : 0;
                $i = self::skipSubBlocks($bytes, $i + 11 + $lctBytes, $len);
                continue;
            }
            $i++; // Unexpected byte — step forward cautiously (parseHeader parity).
        }

        return $loops;
    }

    /**
     * Does a NETSCAPE2.0/ANIMEXTS1.0 loop extension sit at $i, and what
     * does it play? The one recognizer both block walks share
     * (sugar-animation-070): {@see self::loopCount()}'s standalone
     * inspection and {@see self::parseHeader()}'s byproduct capture call
     * this, so the two walks cannot drift on what a loop block is.
     *
     * @param ?int $plays out: total playthroughs when this returns true —
     *                    null = forever (raw 0), raw N = N+1, the libnsgif
     *                    normalisation documented at {@see self::loopCount()}
     */
    private static function matchLoopBlock(string $bytes, int $i, ?int &$plays): bool
    {
        if (ord($bytes[$i + 1] ?? '') !== 0xFF
            || ord($bytes[$i + 2] ?? '') !== 0x0B
            || !in_array(substr($bytes, $i + 3, 11), ['NETSCAPE2.0', 'ANIMEXTS1.0'], true)
            || ord($bytes[$i + 14] ?? '') !== 0x03
            || ord($bytes[$i + 15] ?? '') !== 0x01) {
            return false;
        }
        $raw = ord($bytes[$i + 16] ?? '') | (ord($bytes[$i + 17] ?? '') << 8);
        $plays = $raw === 0 ? null : $raw + 1;

        return true;
    }

    /**
     * Walk length-prefixed sub-blocks from $j to the 0x00 terminator (or EOF)
     * and return the index of the first byte after it — the skip arithmetic
     * parseHeader() uses, shared so loopCount() cannot desync from the real
     * decoder on any well-formed stream.
     */
    private static function skipSubBlocks(string $bytes, int $j, int $len): int
    {
        self::$subBlockWalkEntries++;

        while ($j < $len) {
            $subLen = ord($bytes[$j]);
            $j++;
            if ($subLen === 0) {
                break;
            }
            if ($j + $subLen > $len) {
                break; // Overrun: treat the truncated tail as end-of-data.
            }
            $j += $subLen;
        }

        return $j;
    }

    /**
     * Decode in-memory GIF bytes into a stream of {@see Frame}s (E-07).
     *
     * The bytes-ingress twin of {@see self::decodeFile()} — no filesystem is
     * touched, so a caller that read the container through its own bounded,
     * single-descriptor ingress (sugar-image's `readBoundedRegularFile`) can
     * hand the very bytes it audited straight in. That closes the cross-open
     * TOCTOU class at the root instead of papering over it with a private
     * temp copy: there is no second open of any attacker-reachable path.
     *
     * Yields lazily: each frame is composited, sampled and emitted before the
     * next is touched, so a consumer that stops early never pays for the rest
     * of the animation (chicle's per-frame `decode_next_frame` shape).
     *
     * @param bool $withCanvasRgba When true, each frame additionally carries
     *                             the pre-downsample composited canvas as
     *                             packed RGBA bytes ({@see Frame::rgbaBytes()})
     *                             — the representation-uniform frame chicle
     *                             loaders emit. Off by default: plain terminal
     *                             playback reads only `$cells`, and holding
     *                             N × W × H × 4 resident is the E-12 memory
     *                             model a player should not pay for.
     *
     * Named arguments are the documented call shape — the cell grid is a
     * positional train of same-typed scalars otherwise, and the sites in
     * the wild (sugar-image included) read clearer with the names on:
     * `Decoder::decodeBytes($bytes, cellsW: 80, cellsH: 24, withCanvasRgba: true)`.
     *
     * @return \Generator<int, Frame>
     */
    public static function decodeBytes(string $bytes, int $cellsW, int $cellsH, bool $withCanvasRgba = false): \Generator
    {
        $header = self::auditBytes($bytes, $cellsW, $cellsH);

        // Every gate ran EAGERLY — at call time, not at first iteration:
        // a generator body would otherwise defer fail-loud input rejection
        // to whichever consumer happens to pull the first frame, and a
        // discarded (never-started) generator would discard the error too.
        // The walk itself stays lazy behind walkBytes().
        return self::walkBytes($bytes, $header, $cellsW, $cellsH, $withCanvasRgba);
    }

    /**
     * The canonical decode from bytes already in hand (sugar-animation-017):
     * the frames, loop policy and stop reason of {@see self::decodeFile()}
     * without the path.
     *
     * Hosts that read the container through their own bounded ingress —
     * candy-gifview's CLI and sugar-video's GifDecoder each carried a
     * private collect+loopCount ritual over `decodeBytes()` — hand the very
     * bytes they audited in and get one answer. The loop count is the
     * header walk's byproduct (sugar-animation-070): a single sub-block
     * walk answers frames AND loop policy, and {@see self::loopCount()}
     * stays public for standalone inspection with its documented isolation.
     *
     * Same eager gates as {@see self::decodeBytes()} — a refusal throws at
     * call time, before any animation exists.
     */
    public static function decodeBytesWithMeta(string $bytes, int $cellsW, int $cellsH, bool $withCanvasRgba = false): DecodedAnimation
    {
        $header = self::auditBytes($bytes, $cellsW, $cellsH);
        $walk = self::walkBytes($bytes, $header, $cellsW, $cellsH, $withCanvasRgba);
        $frames = iterator_to_array($walk, preserve_keys: false);

        return DecodedAnimation::fromWalk($frames, $header['loopCount'], $walk->getReturn());
    }

    /**
     * The eager gate phase every bytes entry point shares
     * (sugar-animation-017): every input refusal runs at call time, and
     * the parsed header — frame list plus the loop-count byproduct
     * (sugar-animation-070) — comes back for the caller that walks it.
     * {@see self::decodeBytes()} hands it to walkBytes() and stays lazy;
     * {@see self::decodeBytesWithMeta()} consumes it whole.
     *
     * @return array{width: int, height: int, hasGct: bool, gctBytes: int, frameInfosSeen: int, loopCount: int<1, max>|null, frameInfos: list<array<string, int|bool>>}
     */
    private static function auditBytes(string $bytes, int $cellsW, int $cellsH): array
    {
        if (extension_loaded('gd') === false) {
            throw new \RuntimeException(Lang::t('decoder.no_gd'));
        }
        // -001b / SA-D1: the size ceiling is the FIRST thing that speaks —
        // already-resident bytes face the same line as the file entry points,
        // so a host cannot steer past the gate by handing bytes in directly,
        // and an oversized stream is named as oversized rather than as a
        // malformed GIF.
        if (strlen($bytes) > self::MAX_INPUT_BYTES) {
            throw new \RuntimeException(Lang::t('decoder.input_too_large', ['max' => self::humanBytes(self::MAX_INPUT_BYTES)]));
        }
        // 13 = signature (6) + Logical Screen Descriptor (7). Anything shorter
        // has no dimensions to speak of — it is not a GIF, and parseHeader()
        // may read its first ten bytes unguarded only because of this gate.
        if (strlen($bytes) < 13
            || (substr($bytes, 0, 6) !== 'GIF87a' && substr($bytes, 0, 6) !== 'GIF89a')) {
            throw new \RuntimeException(Lang::t('decoder.not_gif'));
        }
        if ($cellsW <= 0 || $cellsH <= 0) {
            throw new \RuntimeException(Lang::t('decoder.grid_too_small'));
        }
        if ($cellsW * $cellsH > self::MAX_CELLS) {
            throw new \RuntimeException(Lang::t('decoder.grid_too_large', ['max' => (string) self::MAX_CELLS]));
        }
        $header = self::parseHeader($bytes);

        // Cap the SOURCE canvas as well as the output grid: the compositing
        // canvas and the DISPOSAL_PREVIOUS snapshot are sized from the header's
        // screen dimensions, so the pixel line must fire before them.  Per-frame
        // Image Descriptors do NOT ride on GD's goodwill either: parseHeader()
        // clips every declared rect to the logical screen (fully off-canvas
        // frames are dropped) and assembleFrameGif() re-emits the descriptor it
        // feeds GD with the clipped rect — so the screen gate below bounds every
        // allocation in the decode, whatever a sloppy or crafted file declares
        // per frame (E-01).
        if ($header['width'] * $header['height'] > self::MAX_TOTAL_PIXELS) {
            throw new \RuntimeException(Lang::t('decoder.screen_too_large', ['max' => (string) self::MAX_TOTAL_PIXELS]));
        }

        $screenW = $header['width'];
        $screenH = $header['height'];

        // A zero-dimension logical screen (ord-parsed header bytes make 0 the
        // only impossible-but-craftable value) cannot host a canvas:
        // imagecreatetruecolor() in the walk — and the static fallback renderer —
        // would raise a raw ValueError, breaking the RuntimeException
        // contract this method documents. Reject at the door.
        if ($screenW <= 0 || $screenH <= 0) {
            throw new \RuntimeException(Lang::t('decoder.screen_too_small'));
        }

        // -003b/-017: joint budget on the PRODUCT the individual caps multiply
        // into — checked here, at the eager phase, where it still costs
        // nothing and the consumer never learns what an abandoned generator
        // would have allocated.
        if ($cellsW * $cellsH * count($header['frameInfos']) > self::MAX_TOTAL_CELLS) {
            throw new \RuntimeException(Lang::t('decoder.total_cells_too_large', ['max' => (string) self::MAX_TOTAL_CELLS]));
        }

        return $header;
    }

    /**
     * The compositing/sampling frame stream behind {@see self::decodeBytes()},
     * entered only after every input gate has passed.
     *
     * On completion the generator RETURNS the walk's stop reason — null for
     * a stream that ran to its own end, otherwise a {@see DecodedAnimation}
     * `STOP_*` label (SA-G1 -006). Callers that ignore the return value
     * (`decode()`, every plain consumer) behave exactly as before.
     *
     * @param array{width: int, height: int, hasGct: bool, gctBytes: int, frameInfosSeen: int, loopCount: int|null, frameInfos: list<array<string, int|bool>>} $header
     *
     * @return \Generator<int, Frame>
     */
    private static function walkBytes(string $bytes, array $header, int $cellsW, int $cellsH, bool $withCanvasRgba): \Generator
    {
        $screenW = $header['width'];
        $screenH = $header['height'];

        // Static fallback — when no Image Descriptors were found.
        if ($header['frameInfos'] === []) {
            $info = [
                'offset' => 0,
                'delay' => 10,
                'disposal' => Frame::DISPOSAL_NONE,
                'transparent' => false,
                'transparentIndex' => -1,
                'hasLct' => false,
                'lctBytes' => 0,
                'left' => 0,
                'top' => 0,
                'frameW' => $screenW,
                'frameH' => $screenH,
            ];
            $frame = self::renderSingleFrame($bytes, $info, $header, $cellsW, $cellsH, $withCanvasRgba);
            if ($frame === null) {
                // The container advertised no walkable frames and the
                // single-frame fallback refused to decode — the list hides
                // what the file appeared to hold (SA-G1 -006).
                return DecodedAnimation::STOP_UNDECODABLE_FRAME;
            }
            yield $frame;
            return null;
        }

        // Create a truecolor canvas at logical screen size for compositing.
        $canvas = imagecreatetruecolor($screenW, $screenH);
        imagesavealpha($canvas, true);
        $transparentBg = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparentBg);

        // Snapshot for DISPOSAL_PREVIOUS. -002: the old walk minted a fresh
        // screen-sized GD buffer for EVERY frame, whether or not any frame in
        // the stream ever asked for a restore. A stream that names no
        // disposal 3 pays nothing at all; one that does allocates the buffer
        // ONCE. -067: the unconditional re-copy was the same waste one level
        // down — a snapshot is read only by the restore at the top of the
        // NEXT iteration, keyed on the disposal the snapshotted frame itself
        // declares, so the walk now copies only for those frames.
        $snapshot = self::streamNeedsSnapshot($header['frameInfos'])
            ? self::makeSnapshot($screenW, $screenH, $transparentBg)
            : null;

        $prevInfo = null;
        $sampler = null; // built at the first successful paint — that frame samples the full grid
        $emitted = 0;

        try {
            foreach ($header['frameInfos'] as $index => $info) {
                // SA-D3 -013: canvas writes since the last yield are exactly
                // (a) the previous frame's disposal effect applied below and
                // (b) this frame's composited rect. Track their union; a
                // DISPOSAL_PREVIOUS restore is the full-screen case.
                $restoredFull = false;
                $dirtyX0 = $dirtyY0 = PHP_INT_MAX;
                $dirtyX1 = $dirtyY1 = -1;

                // Before painting frame N, apply frame N-1's disposal.
                if ($prevInfo !== null) {
                    $prevDisposal = $prevInfo['disposal'];
                    if ($prevDisposal === Frame::DISPOSAL_BACKGROUND) {
                        // Clear the previous frame's rect to transparent.
                        $prevLeft = $prevInfo['left'];
                        $prevTop = $prevInfo['top'];
                        $prevW = $prevInfo['frameW'];
                        $prevH = $prevInfo['frameH'];
                        imagefilledrectangle($canvas, $prevLeft, $prevTop, $prevLeft + $prevW - 1, $prevTop + $prevH - 1, $transparentBg);
                        $dirtyX0 = min($dirtyX0, $prevLeft);
                        $dirtyY0 = min($dirtyY0, $prevTop);
                        $dirtyX1 = max($dirtyX1, $prevLeft + $prevW - 1);
                        $dirtyY1 = max($dirtyY1, $prevTop + $prevH - 1);
                    } elseif ($prevDisposal === Frame::DISPOSAL_PREVIOUS && $snapshot !== null) {
                        // Restore to the snapshot taken before the previous frame.
                        imagecopy($canvas, $snapshot, 0, 0, 0, 0, $screenW, $screenH);
                        $restoredFull = true;
                    }
                }

                // Decode this frame's LZW data to a GD image.
                $frameImg = self::decodeFrameImage($bytes, $info, $header);
                if ($frameImg === null) {
                    // -026: a failed frame contributes nothing, so it binds
                    // nothing. The old leg assigned it as prevInfo — the next
                    // iteration then applied a disposal (e.g. a BACKGROUND
                    // rect-clear) for a rect that was never painted, letting
                    // a corrupt frame erase good pixels under it. The canvas
                    // still holds the last successful paint; skip cleanly.
                    continue;
                }

                // Snapshot before painting this frame (for DISPOSAL_PREVIOUS
                // of the next frame) — only when some frame names the restore
                // (-002), only after a successful decode (-026), and only
                // when THIS frame's own declaration is the one the next
                // restore reads back (-067).
                if ($snapshot !== null && self::frameNeedsSnapshot($header['frameInfos'], $index)) {
                    imagecopy($snapshot, $canvas, 0, 0, 0, 0, $screenW, $screenH);
                }

                // Composite the frame onto the canvas at (left, top), honoring transparency.
                $left = $info['left'];
                $top = $info['top'];
                $frameImgW = imagesx($frameImg);
                $frameImgH = imagesy($frameImg);

                // Copy non-transparent pixels from frame to canvas.
                // -003: this used to be four GD calls per SOURCE pixel per
                // frame (colorat + colorsforindex + allocate + setpixel). The
                // palette is stable inside a frame, so a lazily-filled
                // index→packed-truecolor map reduces the inner loop to one
                // lookup + imagesetpixel. Output is byte-identical:
                // imagecolorallocate() on a truecolor canvas returns exactly
                // ($r<<16)|($g<<8)|$b, which is what the map stores.
                //
                // SA-P3-2 (rank-33): the per-pixel imagecolorat() download is
                // gone. An uncompressed BMP emission is one C call for the
                // whole raster, and its payload already has the shape each
                // branch needs — palette data bytes ARE the palette indices
                // (identical to imagecolorat() on a palette image, so the
                // transparent-index skip and the map keys match the old loop
                // exactly), and truecolor data carries the stored low 24
                // bits per pixel verbatim (identical to what the old lazy
                // map resolved through imagecolorsforindex()). The canvas
                // write side is untouched.
                if (imageistruecolor($frameImg)) {
                    $srcRows = PixelRows::colorRows($frameImg);
                    for ($y = 0; $y < $frameImgH; $y++) {
                        $line = $srcRows[$y];
                        for ($x = 0; $x < $frameImgW; $x++) {
                            imagesetpixel($canvas, $left + $x, $top + $y, PixelRows::colorAt($line, $x));
                        }
                    }
                } else {
                    $srcTransparentIndex = imagecolortransparent($frameImg);
                    $srcRows = PixelRows::indexRows($frameImg);
                    $packedMap = [];
                    for ($y = 0; $y < $frameImgH; $y++) {
                        $line = $srcRows[$y];
                        for ($x = 0; $x < $frameImgW; $x++) {
                            $pixelIndex = \ord($line[$x]);
                            if ($srcTransparentIndex >= 0 && $pixelIndex === $srcTransparentIndex) {
                                continue; // Transparent pixel — leave canvas unchanged.
                            }
                            if (!isset($packedMap[$pixelIndex])) {
                                $rgb = imagecolorsforindex($frameImg, $pixelIndex);
                                $packedMap[$pixelIndex] = ($rgb['red'] << 16) | ($rgb['green'] << 8) | $rgb['blue'];
                            }
                            imagesetpixel($canvas, $left + $x, $top + $y, $packedMap[$pixelIndex]);
                        }
                    }
                }
                imagedestroy($frameImg);

                // The composited rect writes the canvas pixels the loop above
                // touched — union it into the dirty rect (SA-D3 -013).
                $dirtyX0 = min($dirtyX0, $left);
                $dirtyY0 = min($dirtyY0, $top);
                $dirtyX1 = max($dirtyX1, $left + $frameImgW - 1);
                $dirtyY1 = max($dirtyY1, $top + $frameImgH - 1);

                // Grab the composited canvas BEFORE downsampling (E-07): the
                // lossless pre-cell representation, chicle-style.
                $rgba = $withCanvasRgba ? self::grabCanvasRgba($canvas, $screenW, $screenH) : null;
                // Geometry travels WITH the buffer as one coherent triple —
                // the Frame construction door (SA-V1 -021) refuses the
                // buffer-less pair, which is what the rgbaWidth docblock has
                // always promised ("0 without capture").
                $capW = $rgba === null ? 0 : $screenW;
                $capH = $rgba === null ? 0 : $screenH;

                // Sample the composited canvas into this frame's cell grid —
                // incrementally: only the cells the canvas writes could have
                // moved are re-averaged, the rest are carried.
                if ($sampler === null) {
                    $sampler = new CellSampler($screenW, $screenH, $cellsW, $cellsH);
                    $sampler->resampleAll($canvas);
                } elseif ($restoredFull) {
                    $sampler->resampleAll($canvas);
                } else {
                    $sampler->resampleRect($canvas, $dirtyX0, $dirtyY0, $dirtyX1, $dirtyY1);
                }

                yield Frame::new($sampler->cells(), $info['delay'], $info['disposal'], hasTransparentColor: $info['transparent'], rgba: $rgba, rgbaWidth: $capW, rgbaHeight: $capH);
                $emitted++;

                $prevInfo = $info;
            }

            return self::walkStopReason($header['frameInfosSeen'], count($header['frameInfos']), $emitted);
        } finally {
            // Runs on normal completion AND on abandonment: a generator that
            // is never fully consumed must not leak its canvases — GD frees
            // them with the generator's destruct, and the explicit destroy
            // keeps the resident peak per-yield bounded on long walks.
            imagedestroy($canvas);
            if ($snapshot !== null) {
                imagedestroy($snapshot);
            }
        }
    }

    /**
     * Why did the walk end before the file's own end? (SA-G1 -006.) The cap
     * answer comes first: a stream that both hit the ceiling and refused a
     * frame was capped above all. Reaching the ceiling is reported even
     * when the slice was an identity — exactly-256 is a documented false
     * positive of the same boundary question, and withholding it would
     * force consumers back to guessing from the count.
     */
    private static function walkStopReason(int $seen, int $listed, int $emitted): ?string
    {
        if ($seen >= self::MAX_FRAMES) {
            return DecodedAnimation::STOP_FRAME_CAP;
        }

        if ($listed > $emitted) {
            return DecodedAnimation::STOP_UNDECODABLE_FRAME;
        }

        return null;
    }

    /**
     * Does this frame stream ever restore via DISPOSAL_PREVIOUS? (SA-D2
     * -002.) The walk allocates its snapshot buffer only when this says
     * true — a stream that never names the restore never pays for one.
     *
     * sugar-animation-046: was public + `@internal` — the same
     * seam-shape smell {@see Renderer::withConstraints()} carries, minus a
     * violating caller. It is now private walk-internal; the budget pin in
     * DecoderCapWiringTest reaches it through the reflection door the
     * sibling parseHeader/assembleFrameGif pins already use, which is the
     * seam discipline sugar-animation-015's restore factory defines:
     * internal wiring is never a public parameter or method.
     *
     * @param list<array<string, int|bool>> $frameInfos
     */
    private static function streamNeedsSnapshot(array $frameInfos): bool
    {
        foreach ($frameInfos as $info) {
            if (($info['disposal'] ?? -1) === Frame::DISPOSAL_PREVIOUS) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the snapshot taken before painting frame $index ever get read
     * back? (sugar-animation-067.)
     *
     * The reader is the DISPOSAL_PREVIOUS restore at the top of the next
     * iteration — and that restore is keyed on the disposal THIS frame
     * declares (walkBytes checks prevInfo, the frame the copy was taken
     * for), not on the next frame's. A frame that names no restore needs
     * no full-screen copy. The one-past-end peek at the already-
     * materialised list answers the companion question — is there a next
     * frame to run the restore at all? Past the tail the peek wraps to
     * the first frame: a looping reel restores the last frame's
     * DISPOSAL_PREVIOUS when the reel restarts, so a last-frame
     * declaration still pays for its copy.
     *
     * @param list<array<string, int|bool>> $frameInfos
     */
    private static function frameNeedsSnapshot(array $frameInfos, int $index): bool
    {
        if (($frameInfos[$index]['disposal'] ?? -1) !== Frame::DISPOSAL_PREVIOUS) {
            return false;
        }

        return ($frameInfos[$index + 1] ?? $frameInfos[0] ?? null) !== null;
    }

    /** Allocate the persistent DISPOSAL_PREVIOUS snapshot buffer (SA-D2 -002). */
    private static function makeSnapshot(int $screenW, int $screenH, int $transparentBg): \GdImage
    {
        $snapshot = imagecreatetruecolor($screenW, $screenH);
        imagesavealpha($snapshot, true);
        imagefill($snapshot, 0, 0, $transparentBg);

        return $snapshot;
    }

    /**
     * Pack a truecolor compositing canvas into RGBA bytes (row-major,
     * width*height*4). GD alpha 0 (opaque) maps to alpha byte 255 and
     * alpha 127 (fully transparent) to 0, linearly in between; the GIF
     * canvas only ever holds the two extremes, but the linear map keeps a
     * semi-transparent pixel honest if one is ever composited.
     *
     * SA-D3 -013: one row-packed chunk per line. The extraction per pixel
     * is what it always was; the old `.= chr()` chain re-allocated the
     * growing string four times per pixel, which at screen scale is the
     * walk's dominant cost next to the sampling itself.
     *
     * SA-P3-2 (rank-33, measured): a bulk raster read is NOT realizable
     * for this canvas on this build. The background is
     * imagecolorallocatealpha(..., 127) and GD stores that alpha byte
     * UNBLENDED — imagecolorat() reads it back as 0x7F000000 — while the
     * only bulk formats that carry truecolor alpha are GD2 (imagegd2()
     * refuses: 'GD2 image support has been disabled' in this PHP) and a
     * raw-pixel API (neither imagegetrawpixels() nor GdImage::getRawPixels
     * exists on PHP 8.3). BMP emission drops the alpha byte, which would
     * silently turn every transparent background pixel into opaque black —
     * a user-visible change — so the per-pixel sweep stays, exactly as
     * -013 left it. The blocked-plan evidence is in the P3-2 lane report.
     */
    private static function grabCanvasRgba(\GdImage $canvas, int $screenW, int $screenH): string
    {
        $format = 'C' . (4 * $screenW);
        $rows = [];
        for ($y = 0; $y < $screenH; $y++) {
            $ints = [];
            for ($x = 0; $x < $screenW; $x++) {
                $pixel = imagecolorat($canvas, $x, $y);
                $a = ($pixel >> 24) & 0x7F;
                $ints[] = ($pixel >> 16) & 0xFF;
                $ints[] = ($pixel >> 8) & 0xFF;
                $ints[] = $pixel & 0xFF;
                $ints[] = intdiv((127 - $a) * 255, 127);
            }
            $rows[] = pack($format, ...$ints);
        }

        return implode('', $rows);
    }

    /**
     * Pack a palette frame image into RGBA bytes — the static-fallback twin
     * of {@see self::grabCanvasRgba()}: the transparent index becomes
     * (0,0,0,0), every other pixel is its palette color at alpha 255.
     *
     * SA-D3 -013: same row packing; the palette is stable inside a frame,
     * so index→RGB resolves through a lazily-filled map — the same trick
     * the compositing loop uses for its packed-color lookup.
     */
    private static function grabPaletteRgba(\GdImage $img): string
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $transparentIndex = imagecolortransparent($img);
        $format = 'C' . (4 * $w);
        $rows = [];

        if (imageistruecolor($img)) {
            // SA-P3-2: a truecolor image never carries a transparent index
            // (the old loop's skip branch was dead here), and the old lazy
            // map resolved imagecolorsforindex()'s channel breakdown of the
            // pixel int — its low 24 stored bits — which is exactly what
            // the BMP color rows emit. Alpha is 255 everywhere, as before.
            foreach (PixelRows::colorRows($img) as $line) {
                $ints = [];
                for ($x = 0; $x < $w; $x++) {
                    $o = 3 * $x;
                    $ints[] = \ord($line[$o + 2]);
                    $ints[] = \ord($line[$o + 1]);
                    $ints[] = \ord($line[$o]);
                    $ints[] = 255;
                }
                $rows[] = pack($format, ...$ints);
            }

            return implode('', $rows);
        }

        // SA-P3-2: the 8-bit uncompressed BMP payload IS the index raster —
        // its bytes match imagecolorat() one-for-one on palette images
        // (probed on this build), so the transparent-index skip and the
        // lazy index→RGB map keep resolving the same quads as -013 left
        // them, with one bulk read per frame instead of one imagecolorat
        // per pixel.
        $rgbMap = [];
        $srcRows = PixelRows::indexRows($img);
        for ($y = 0; $y < $h; $y++) {
            $line = $srcRows[$y];
            $ints = [];
            for ($x = 0; $x < $w; $x++) {
                $index = \ord($line[$x]);
                if ($index === $transparentIndex) {
                    $ints[] = 0;
                    $ints[] = 0;
                    $ints[] = 0;
                    $ints[] = 0;
                    continue;
                }
                if (!isset($rgbMap[$index])) {
                    $rgb = imagecolorsforindex($img, $index);
                    $rgbMap[$index] = [$rgb['red'], $rgb['green'], $rgb['blue']];
                }
                $c = $rgbMap[$index];
                $ints[] = $c[0];
                $ints[] = $c[1];
                $ints[] = $c[2];
                $ints[] = 255;
            }
            $rows[] = pack($format, ...$ints);
        }

        return implode('', $rows);
    }

    /**
     * Decode the LZW image data for a single frame into a GD image.
     * Returns a palette or truecolor GD image at the frame's declared dimensions.
     */
    private static function decodeFrameImage(string $bytes, array $info, array $header): ?\GdImage
    {
        $img = @imagecreatefromstring(self::assembleFrameGif($bytes, $info, $header));
        return $img === false ? null : $img;
    }

    /**
     * Rebuild a standalone single-frame GIF for one Image Descriptor:
     * header slice + GCT + rewritten GCE + descriptor + optional LCT +
     * LZW sub-blocks + trailer — the payload `imagecreatefromstring()` eats.
     *
     * One assembly line for both decode paths (the per-frame decode that
     * feeds the compositing canvas, and the static fallback for
     * descriptor-less files), which previously carried byte-identical
     * copies of this forty-line block.
     *
     * @param array{offset: int, delay: int, disposal: int, transparent: bool, transparentIndex: int, hasLct: bool, lctBytes: int, left: int, top: int, frameW: int, frameH: int} $info
     * @param array{hasGct: bool, gctBytes: int} $header
     */
    private static function assembleFrameGif(string $bytes, array $info, array $header): string
    {
        $offset = $info['offset'];
        $delay = $info['delay'];
        $disposal = $info['disposal'];
        $transparent = $info['transparent'];
        $transparentIndex = $info['transparentIndex'];
        $hasLct = $info['hasLct'];
        $lctBytes = $info['lctBytes'];

        $gifData = '';
        // Header slice (first 13 bytes).
        $gifData .= substr($bytes, 0, 13);
        // Global color table, when the Logical Screen Descriptor declares one.
        if ($header['hasGct']) {
            $gifData .= substr($bytes, 13, $header['gctBytes']);
        }
        // GCE block carrying this frame's parsed timing, disposal and index.
        $delayLo = $delay & 0xFF;
        $delayHi = ($delay >> 8) & 0xFF;
        $disposalByte = ($disposal & 0x07) << 2;
        $transparentByte = $transparent ? 0x01 : 0x00;
        $gifData .= "\x21\xF9\x04"
            . chr($disposalByte | $transparentByte)
            . chr($delayLo) . chr($delayHi)
            . chr($transparent && $transparentIndex >= 0 ? $transparentIndex : 0)
            . "\x00";
        // The Image Descriptor (10 bytes) comes first: its packed byte is what
        // tells the reader an LCT follows, so writing the LCT ahead of it puts
        // palette bytes where GD expects a block introducer: depending on
        // those bytes GD either rejects the frame or decodes it with garbage
        // colors (GIF89a §20-21: descriptor, then LCT, then data).
        if ($offset > 0 && ord($bytes[$offset]) === 0x2C) {
            // E-01: re-emit the descriptor with the CLIPPED rect parseHeader()
            // stored, not the declared bytes — copying them through is how a
            // 65535x65535 frame inside a 4x4 screen reached GD at its declared
            // size.  Unclipped frames rewrite byte-identically to the raw copy
            // (same left/top/w/h, and the packed byte — LCT and interlace
            // flags — is carried verbatim).  A frame whose LZW stride is wider
            // than the clipped rect shears: rows decode against the declared
            // width but fill the narrower canvas.  Real out-of-canvas frames
            // are encoder sloppiness, pixel-fidelity there would need a full
            // LZW re-encode, and provable allocation bounds win that trade.
            $gifData .= "\x2C" . pack('v', $info['left']) . pack('v', $info['top'])
                . pack('v', $info['frameW']) . pack('v', $info['frameH'])
                . $bytes[$offset + 9];
        } else {
            // The static-fallback pseudo-frame (offset 0, screen-sized) has no
            // descriptor of its own to rewrite; its raw head slice behaves as
            // it always has (GD rejects it, the frame list lands empty).
            $gifData .= substr($bytes, $offset, 10);
        }
        if ($hasLct) {
            $gifData .= substr($bytes, $offset + 10, $lctBytes);
        }
        // LZW image data: minimum-code-size byte + sub-blocks + 0x00 terminator.
        $lzwStart = $offset + 10 + ($hasLct ? $lctBytes : 0);
        $imgDataEnd = self::findImageDataEnd($bytes, $lzwStart);
        $gifData .= substr($bytes, $lzwStart, $imgDataEnd - $lzwStart + 1);
        // GIF trailer.
        $gifData .= "\x3B";

        return $gifData;
    }

    /**
     * Parse the GIF header: logical screen dimensions, GCT flag + size,
     * and per-frame info (GCE delay + image descriptor offset + disposal
     * + transparency + image position/size, the rect clipped to the
     * screen — frames entirely outside it are dropped; see E-01 below).
     *
     * The block walk also answers the NETSCAPE loop extension
     * (sugar-animation-070): `loopCount` rides out as a byproduct of the
     * walk the frame list already forces, last-block-wins, so
     * decodeBytesWithMeta() needs no second pass over the bytes.
     *
     * @throws \RuntimeException when the declared GCT or an Image Descriptor
     *                           reaches past EOF (`decoder.truncated`). A
     *                           truncated GCE or sub-block tail stays a
     *                           graceful walk-end, pinned by DecoderTest.
     * @return array{
     *   width: int,
     *   height: int,
     *   hasGct: bool,
     *   gctBytes: int,
     *   frameInfosSeen: int,
     *   loopCount: int<1, max>|null,
     *   frameInfos: list<array{offset: int, delay: int, disposal: int, transparent: bool, transparentIndex: int, hasLct: bool, lctBytes: int, left: int, top: int, frameW: int, frameH: int}>
     * }
     */
    private static function parseHeader(string $bytes): array
    {
        $len = strlen($bytes); // ≥ 13: guaranteed by decode()'s header gate.
        $width  = ord($bytes[6]) | (ord($bytes[7]) << 8);
        $height = ord($bytes[8]) | (ord($bytes[9]) << 8);
        $packed = ord($bytes[10]);
        $hasGct = (bool) ($packed & 0x80);
        $gctSizeExp = $packed & 0x07;
        $gctEntryCount = $hasGct ? (1 << ($gctSizeExp + 1)) : 0;
        $gctBytes = $gctEntryCount * 3;

        // A declared GCT reaching past EOF is not a walkable stream: every
        // frame's palette would resolve against bytes that do not exist.
        if ($hasGct && 13 + $gctBytes > $len) {
            throw new \RuntimeException(Lang::t('decoder.truncated'));
        }

        $frameInfos = [];
        $lastDelay = 10; // Default 100ms (10 centiseconds) per GIF spec.
        $lastDisposal = Frame::DISPOSAL_NONE;
        $lastTransparent = false;
        $lastTransparentIndex = -1;
        $loops = null; // sugar-animation-070: the walk's loop-policy byproduct.

        // Walk the GIF byte stream block-by-block.
        $i = 13 + $gctBytes;
        while ($i < $len) {
            $blockType = ord($bytes[$i] ?? '');
            if ($blockType === 0x3B) {
                // GIF trailer — done.
                break;
            }
            if ($blockType === 0x21) {
                // Extension block. Check label at $i+1, skip block content, handle GCE delay.
                $label = ord($bytes[$i + 1] ?? '');
                if ($label === 0xF9) {
                    // GCE: 0x21 0xF9 0x04 <packed> <delayL> <delayH> <transparent> 0x00
                    $gcePacked = ord($bytes[$i + 3] ?? '');
                    $disposal = ($gcePacked >> 2) & 0x07;
                    $transparent = (bool) ($gcePacked & 0x01);
                    $transparentIndex = ord($bytes[$i + 6] ?? '');
                    // Guard every byte read uniformly: a GIF truncated mid-GCE
                    // must degrade gracefully, not emit "Uninitialized string
                    // offset" warnings (which fail the suite under failOnWarning).
                    $delay = ord($bytes[$i + 4] ?? '') | (ord($bytes[$i + 5] ?? '') << 8);
                    if ($delay > 0) {
                        $lastDelay = $delay;
                    }
                    $lastDisposal = $disposal;
                    $lastTransparent = $transparent;
                    $lastTransparentIndex = $transparentIndex;
                    // Honor the declared length byte instead of assuming the
                    // 8-byte block (sugar-animation-024): skipSubBlocks walks
                    // length byte + data + terminator, which lands on $i + 8
                    // for every well-formed GCE (byte-identical) and stays
                    // synchronized for hostile ones. The field reads above
                    // remain spec-anchored — a crafted block may carry garbage
                    // timing, but the walk never desyncs, and every read is
                    // length-guarded, so the worst outcome is a refused or
                    // truncated frame list, never memory exposure.
                    $i = self::skipSubBlocks($bytes, $i + 2, $len);
                } else {
                    // Skip extension block: read sub-block length bytes until the 0x00 terminator.
                    // sugar-animation-070: capture the NETSCAPE loop count on the
                    // way past — the walk that builds the frame list answers loop
                    // policy too, through the same matchLoopBlock() seam loopCount()
                    // uses, so the canonical decodes never pay a second walk.
                    if (self::matchLoopBlock($bytes, $i, $loopPlays)) {
                        $loops = $loopPlays;
                    }
                    $i = self::skipSubBlocks($bytes, $i + 2, $len);
                }
                continue;
            }
            if ($blockType === 0x2C) {
                // An Image Descriptor cut short by EOF cannot be parsed at
                // all — fail loud with a typed error instead of reading nine
                // bytes off the end of the string (PHP warnings, and under
                // failOnWarning a suite that cannot tell corruption from
                // coincidence).
                if ($i + 10 > $len) {
                    throw new \RuntimeException(Lang::t('decoder.truncated'));
                }
                // Image Descriptor — record its offset and the last-seen GCE values.
                $left   = ord($bytes[$i + 1]) | (ord($bytes[$i + 2]) << 8);
                $top    = ord($bytes[$i + 3]) | (ord($bytes[$i + 4]) << 8);
                $frameW = ord($bytes[$i + 5]) | (ord($bytes[$i + 6]) << 8);
                $frameH = ord($bytes[$i + 7]) | (ord($bytes[$i + 8]) << 8);
                $descPacked = ord($bytes[$i + 9]);
                $hasLct = (bool) ($descPacked & 0x80);
                $lctSizeExp = $descPacked & 0x07;
                $lctEntryCount = $hasLct ? (1 << ($lctSizeExp + 1)) : 0;
                $lctBytes = $lctEntryCount * 3;

                // E-01: a frame may not pretend to be bigger than the canvas it
                // composites onto.  Clip the declared rect to the logical screen
                // exactly as browsers do: the visible part of a partly-off-canvas
                // frame is stored clipped, a frame entirely outside the screen is
                // dropped from the list (its sub-blocks are still consumed below,
                // so the byte walk stays in sync).  Zero-extent declarations clip
                // to nothing and drop the same way.  The clipped dims are what
                // assembleFrameGif() re-emits, which is what makes every GD
                // allocation provably bounded by the MAX_TOTAL_PIXELS header gate
                // instead of merely bounded in practice by GD's own silent clamp.
                $visibleW = min($frameW, $width - $left);
                $visibleH = min($frameH, $height - $top);
                if ($visibleW > 0 && $visibleH > 0) {
                    $frameInfos[] = [
                        'offset' => $i,
                        'delay' => $lastDelay,
                        'disposal' => $lastDisposal,
                        'transparent' => $lastTransparent,
                        'transparentIndex' => $lastTransparentIndex,
                        'hasLct' => $hasLct,
                        'lctBytes' => $lctBytes,
                        'left' => $left,
                        'top' => $top,
                        'frameW' => $visibleW,
                        'frameH' => $visibleH,
                    ];
                    // -001: stop INSIDE the walk once the list is hopelessly
                    // past the cap — the old shape appended unboundedly and
                    // sliced at the return, so a crafted flood paid the full
                    // allocation before the cap ever bit. Within cap + slack
                    // the silent slice below still clips the legal-256 path.
                    if (count($frameInfos) > self::MAX_FRAMES + self::FRAME_WALK_SLACK) {
                        throw new \RuntimeException(Lang::t('decoder.too_many_frames', ['max' => (string) self::MAX_FRAMES]));
                    }
                }
                // Skip image data: the one-byte LZW minimum code size (and the
                // Local Color Table when the descriptor declared one), then the
                // length-prefixed sub-blocks until the block terminator (0x00).
                // Starting at +10 read the min-code byte as a block length and
                // desynchronised the walk on some frame counts (MAX_FRAMES pin
                // test caught it at n=8).
                $i = self::skipSubBlocks($bytes, $i + 11 + $lctBytes, $len);
                continue;
            }
            // Unexpected byte — step forward cautiously.
            $i++;
        }
        // The walk above already refused anything past cap + slack; this
        // slice is the documented silent clip for the (256, 512] range.
        // frameInfosSeen carries the RAW count so the walk can tell a file
        // that hit the ceiling from one that simply had fewer frames
        // (SA-G1 -006); frameInfos stays the capped list everything else
        // consumes.
        return [
            'width' => $width,
            'height' => $height,
            'hasGct' => $hasGct,
            'gctBytes' => $gctBytes,
            'frameInfosSeen' => count($frameInfos),
            'loopCount' => $loops,
            'frameInfos' => array_slice($frameInfos, 0, self::MAX_FRAMES),
        ];
    }

    /**
     * Build a single-frame GIF payload in memory and render it with
     * `imagecreatefromstring()` — no temp files needed.
     *
     * Passes transparent pixels through as null so downsampling can
     * skip them in area-average mode.
     */
    private static function renderSingleFrame(
        string $bytes,
        array $info,
        array $header,
        int $cellsW,
        int $cellsH,
        bool $withCanvasRgba = false,
    ): ?Frame {
        // Build a minimal single-frame GIF in memory:
        //   GIF header (13 bytes) + effective color table + one GCE block
        //   + one Image Descriptor + image data + trailer.
        $img = @imagecreatefromstring(self::assembleFrameGif($bytes, $info, $header));
        if ($img === false) {
            return null;
        }
        // sample() destroys $img — grab the pixels first (E-07).
        $rgba = $withCanvasRgba ? self::grabPaletteRgba($img) : null;
        $rgbaWidth = $withCanvasRgba ? imagesx($img) : 0;
        $rgbaHeight = $withCanvasRgba ? imagesy($img) : 0;
        // sample() destroys $img.
        return self::sample(
            $img,
            $cellsW,
            $cellsH,
            $info['delay'],
            $info['disposal'],
            $info['transparent'],
            $info['transparentIndex'],
            $rgba,
            $rgbaWidth,
            $rgbaHeight,
        );
    }

    /**
     * Area-average downsampling with transparent-pixel awareness.
     */
    private static function sample(
        \GdImage $img,
        int $cellsW,
        int $cellsH,
        int $delay,
        int $disposal,
        bool $transparent,
        int $transparentIndex,
        ?string $rgba = null,
        int $rgbaWidth = 0,
        int $rgbaHeight = 0,
    ): Frame {
        $w = imagesx($img);
        $h = imagesy($img);

        // If the frame has transparency, allocate the transparent color index
        // so we can test individual pixels for transparency.
        $transparentColor = null;
        if ($transparent && $transparentIndex >= 0) {
            $transparentColor = imagecolortransparent($img);
        }

        // Lazy palette index -> packed RGB memo (house idiom, as in the
        // compose path): each index is resolved through the color table at
        // most once per frame, so imagecolorsforindex() calls stay bounded
        // by the ≤256-entry GIF color table instead of the pixel count.
        $packedMap = [];

        $rows = [];
        for ($cy = 0; $cy < $cellsH; $cy++) {
            $row = [];
            for ($cx = 0; $cx < $cellsW; $cx++) {
                $x0 = (int) ($cx * $w / $cellsW);
                $x1 = (int) (($cx + 1) * $w / $cellsW) - 1;
                $y0 = (int) ($cy * $h / $cellsH);
                $y1 = (int) (($cy + 1) * $h / $cellsH) - 1;
                $x1 = max($x0, $x1);
                $y1 = max($y0, $y1);

                $sumR = 0;
                $sumG = 0;
                $sumB = 0;
                $count = 0;
                for ($sy = $y0; $sy <= $y1; $sy++) {
                    for ($sx = $x0; $sx <= $x1; $sx++) {
                        // GIFs decode to a PALETTE image, so imagecolorat()
                        // returns the palette INDEX, not a packed RGB value —
                        // it must be resolved through the color table.
                        $index = imagecolorat($img, $sx, $sy);
                        // A pixel is transparent when it uses the transparent color index.
                        if ($transparent && $index === $transparentColor) {
                            continue; // Skip transparent pixel in average.
                        }
                        if (!isset($packedMap[$index])) {
                            $rgb = imagecolorsforindex($img, $index);
                            $packedMap[$index] = ($rgb['red'] << 16) | ($rgb['green'] << 8) | $rgb['blue'];
                        }
                        $packed = $packedMap[$index];
                        $sumR += ($packed >> 16) & 0xFF;
                        $sumG += ($packed >> 8) & 0xFF;
                        $sumB += $packed & 0xFF;
                        $count++;
                    }
                }
                if ($count > 0) {
                    $row[] = [
                        (int) round($sumR / $count),
                        (int) round($sumG / $count),
                        (int) round($sumB / $count),
                    ];
                } else {
                    // Every pixel was transparent (or none were sampled) —
                    // the cell shows the terminal background.
                    $row[] = null;
                }
            }
            $rows[] = $row;
        }
        imagedestroy($img);
        return Frame::new($rows, $delay, $disposal, hasTransparentColor: $transparent, rgba: $rgba, rgbaWidth: $rgbaWidth, rgbaHeight: $rgbaHeight);
    }

    /**
     * Walk the LZW image data starting at $start (the minimum-code-size
     * byte) and return the index of the 0x00 sub-block terminator.
     *
     * Sub-block lengths are full bytes (1–255) — only 0x00 ends the
     * chain. An earlier version also broke on any length ≥ 0x80, but
     * GIF encoders routinely emit 254-byte sub-blocks, so that truncated
     * the LZW stream and made `imagecreatefromstring()` reject every
     * real frame.
     */
    private static function findImageDataEnd(string $bytes, int $start): int
    {
        // Skip the leading LZW minimum-code-size byte before the sub-blocks.
        $j = $start + 1;
        $len = strlen($bytes);
        while ($j < $len) {
            $subLen = ord($bytes[$j]);
            $j++;
            if ($subLen === 0) {
                break;
            }
            if ($j + $subLen > $len) {
                break; // Would overrun — treat truncated tail as end-of-data.
            }
            $j += $subLen;
        }
        return $j - 1;
    }
}

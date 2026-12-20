<?php

declare(strict_types=1);

namespace SugarCraft\Image\Renderer;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Image\Codec\RawRgba;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\KittyOptions;
use SugarCraft\Image\Lang;
use SugarCraft\Image\Support\GdAvailability;

/**
 * Kitty graphics protocol renderer via chunked APC sequences.
 *
 * Payloads are chunked in RAW BYTES (default 2967 per chunk, see
 * {@see KittyOptions::DEFAULT_CHUNK_BYTES}) and each slice is base64-encoded
 * independently, so every emitted frame — APC introducer, parameters,
 * base64, string terminator — stays within the protocol's 4096-byte cap.
 * (The previous shape sliced a 4092-character BASE64 stream, putting 4101
 * bytes on the wire per data frame: kitty truncates such frames and the
 * image corrupts.) Terminals handle aspect-ratio and scaling.
 *
 * Chunk-boundary note (gzip path): the POST-gzip stream
 * rides the SAME 3-byte-aligned raw slices, so base64 padding can only
 * ever land on the trailing chunk — whose slice is by construction no
 * larger than a full one. Worst-case data frame is therefore
 * 9 + 4·ceil(2967/3) = 3965 bytes: the ≤2 bytes of ceil-to-4 slack never
 * push any frame past the cap, and the 128-byte param reserve in
 * {@see KittyOptions::DEFAULT_CHUNK_BYTES} keeps the widest begin frame
 * (~60B of parameters) clear as well. Pinned for BOTH modes by
 * KittyFrameSizeTest::testEveryFrameOfALargeCompressedTransmissionStaysWithinTheCap.
 */
final class KittyRenderer implements Renderer, IncrementalRenderer
{
    use \SugarCraft\Image\Concerns\RenderValidationTrait;
    use \SugarCraft\Image\Concerns\ResolvesRawPixelsTrait;

    /**
     * Successful `ensurePng()` deflates, keyed by (bytes|declared dims),
     * insertion-ordered and capped at {@see self::PNG_MEMO_MAX} so a
     * long-lived TUI pays a bounded handful of PNG payloads for the repaint
     * fast path — the memo shape {@see ChafaRenderer} keeps for its ANSI
     * (finding 103), one level below the shared decode in
     * {@see \SugarCraft\Image\DecodedImageCache}. Cleared by
     * {@see self::reset()}.
     *
     * @var array<string,string>
     */
    private static array $pngCache = [];

    /** Bound of the encode memo — eight PNG payloads, then FIFO. */
    private const PNG_MEMO_MAX = 8;

    /** Successful deflates performed since the last {@see self::reset()}. */
    private static int $pngEncodes = 0;

    /**
     * Render an image as a Kitty graphics protocol sequence.
     *
     * @param ImageSource $image  Source image (PNG/JPEG/GIF)
     * @param int         $width  Target cell width
     * @param int|null    $height Target cell height (defaults to width/aspect-ratio)
     * @return string              APC sequence to transmit the image
     */
    public function render(ImageSource $image, int $width, ?int $height = null): string
    {
        // Whole-buffer implode over the frame generator — the same
        // twin shape SixelRenderer::render() uses over encodeInto(), so the
        // one-shot and incremental paths share one byte source.
        return implode('', iterator_to_array($this->renderRows($image, $width, $height), false));
    }

    /**
     * Yield the transmission one protocol frame at a time.
     *
     * Units are APC frames — the begin frame, then one data chunk frame per
     * raw-byte slice (base64 encoded as it is handed out, so a paced pump
     * spreads the encode cost), then the transaction-closing frame when the
     * payload was empty. Concatenation reproduces {@see render()} exactly.
     * The PNG normalisation itself is a whole-image step and lands on the
     * first advance; for an already-PNG source that step is the byte borrow.
     */
    public function renderRows(ImageSource $image, int $width, ?int $height = null): \Generator
    {
        $effectiveHeight = $this->prepareRender($image, $width, $height);

        $pngBytes = $this->ensurePng($image);
        $chunkBytes = KittyOptions::DEFAULT_CHUNK_BYTES;
        $total = $pngBytes === '' ? 0 : (int) ceil(strlen($pngBytes) / $chunkBytes);

        yield Ansi::kittyGraphicsBegin([
            // Transmission is always a=T — the same invariant
            // renderWithOptions() states at its own begin frame. An absent
            // `a` is not a no-op: the published Kitty spec defaults it to the
            // transmit-without-display action, so the chunks landed and
            // NOTHING appeared on a spec-conformant terminal. This plain route
            // is what Mosaic::kitty()/auto() hands out, and until now it was
            // the only transmission path in the lib with no `a` byte pin —
            // every a=T pin exercised the options path.
            'a' => 'T',
            'c' => $width,
            'r' => $effectiveHeight,
            // f=100 declares the payload as PNG. An absent `f` means raw
            // RGBA pixels in the Kitty protocol — harmless while this
            // renderer emitted sixel-shaped DCS garbage, mandatory now
            // that the APC frames actually activate the graphics path.
            'f' => 100,
        ]);

        $seen = 0;
        foreach ($this->payloadChunks($pngBytes, $chunkBytes) as $chunk) {
            yield Ansi::kittyGraphicsChunk($chunk, ++$seen < $total);
        }
        if ($total === 0) {
            // The final m=0 data chunk never ran — close the transaction.
            yield Ansi::kittyGraphicsEnd();
        }
    }

    public function name(): string
    {
        return 'kitty';
    }

    /**
     * Render with explicit Kitty protocol options.
     *
     * Chain withUseVirtual(true) on a transmit to store the image
     * with the virtual flag (a=T,U=1), stream its payload in m=1/m=0 data
     * chunks, then composite it under the text with a trailing control-
     * only a=p frame — a=p never carries payload. The trailing
     * frame's U (and an explicit place()'s U) follow withPlacementU();
     * the default keeps both frames byte-identical to the original store+place output.
     *
     * @param KittyOptions $opts  Use {@see KittyOptions::transmit()} for inline
     *                            transmission (a=T), {@see KittyOptions::place()}
     *                            for placing a stored image (control-only a=p,U=1),
     *                            or chain withUseVirtual(true) on transmit for the
     *                            store+place pair above. Use withCompression(1) to
     *                            zlib-compress the PNG payload before base64-
     *                            encoding, signalled as the spec's `o=z` key
     *                            (`f` stays the data format).
     */
    public function renderWithOptions(
        ImageSource $image,
        int $width,
        ?int $height,
        KittyOptions $opts,
    ): string {
        $optsArr   = $opts->toArray();

        if ($opts->isPlace()) {
            // Place is a one-shot control frame — it must NOT open a
            // chunked transmission (nothing would close it). The U
            // value rides the options (default 1 = under text, the value
            // this frame emitted before the seam existed; 0 = over text).
            //
            // The destination goes out on `X=`/`Y=`: those are the spec's
            // cell-coordinate placement keys. This frame used to write the
            // caller's cell numbers on the lowercase `x=`/`y=` pair, which the
            // protocol defines as an offset INTO THE IMAGE DATA measured in
            // pixels — a conforming terminal read a request for column 5, row
            // 10 as "start drawing at pixel 5,10 of the source" and placed the
            // image at the cursor anyway.
            $cells = $opts->placementCells();

            return Ansi::kittyGraphicsControl([
                'a' => 'p',
                'i' => $optsArr['i'],
                'U' => $opts->placementU(),
                'X' => $cells['X'],
                'Y' => $cells['Y'],
                'z' => $optsArr['z'],
            ]);
        }

        $pngBytes  = $this->ensurePng($image);
        $compress  = $opts->isCompressed();
        if ($compress) {
            $z = gzcompress($pngBytes);
            if ($z === false) {
                throw new \RuntimeException(Lang::t('renderer.gzcompress_failed'));
            }
            $payload = $z;
        } else {
            $payload = $pngBytes;
        }
        // Chunk the raw payload — post-compression bytes when zlib is
        // on, PNG bytes otherwise — then base64 each slice. Sizing the
        // base64 string (the old shape) overshot the 4 KiB frame cap;
        // sizing the raw bytes bounds every frame before encoding.
        $chunks    = $this->chunkPayload($payload, $opts->chunkBytes() ?? KittyOptions::DEFAULT_CHUNK_BYTES);
        $total     = count($chunks);
        // One width/height law for every transmitting door: the trait's
        // prepareRender() validates (width<=0 and explicit height<=0 throw
        // the renderer.invalid_* grammar) and derives the auto cell height.
        // This path predated the trait and carried a private copy of the
        // derivation without the guards, so a width<=0 call here transmitted
        // a spec-invalid c=0 frame instead of refusing.
        $effectiveHeight = $this->prepareRender($image, $width, $height);

        // Transmission is always a=T. Virtual mode keeps that and
        // flags the stored image U=1 (composited UNDER the text), then
        // closes with a control-only a=p frame that places it — the
        // two-step shape chafa emits (chafa/chafa-term-db.c:439:
        // "a=T,U=1,q=2,f=...,m=1" store frame + placement). Feeding the
        // payload under a=p (the old shape) was a spec-invalid use of the
        // place action and never carried U= at all.
        $useVirtual = $opts->useVirtual();

        $begin = $this->buildBegin([
            'a' => $optsArr['a'] ?? 'T',
            'U' => $useVirtual ? 1 : null,
            'i' => $optsArr['i'],
            'z' => $optsArr['z'],
            // Compression rides 'o=z' (spec); 'f' keeps its constant data-
            // format meaning and buildBegin emits f=100 for every transmit.
            'o' => $optsArr['o'],
            'q' => 2,
            'c' => $width,
            'r' => $effectiveHeight,
            's' => $optsArr['s'],
            'v' => $optsArr['v'],
        ]);

        $out = $begin;
        foreach ($chunks as $idx => $chunk) {
            $out .= Ansi::kittyGraphicsChunk($chunk, $idx < $total - 1);
        }
        if ($total === 0) {
            // The final m=0 data chunk never ran — close the transaction.
            $out .= Ansi::kittyGraphicsEnd();
        }
        if ($useVirtual) {
            // Placement control frame — attributes only, no payload;
            // by default it composites the just-stored virtual image under
            // the text. U follows the options, so withPlacementU(0)
            // flips this same frame to over-text placement.
            $out .= Ansi::kittyGraphicsControl([
                'a' => 'p',
                'i' => $optsArr['i'],
                'U' => $opts->placementU(),
            ]);
        }

        return $out;
    }

    /** @internal */
    private function buildBegin(array $opts): string
    {
        return Ansi::kittyGraphicsBegin([
            'a' => $opts['a'] ?? 'T',
            'U' => $opts['U'] ?? null,
            'i' => $opts['i'] ?? null,
            'z' => $opts['z'] ?? null,
            'f' => $opts['f'] ?? 100,
            'o' => $opts['o'] ?? null,
            'q' => $opts['q'] ?? 2,
            'c' => $opts['c'] ?? null,
            'r' => $opts['r'] ?? null,
            's' => $opts['s'] ?? null,
            'v' => $opts['v'] ?? null,
            'x' => $opts['x'] ?? null,
            'y' => $opts['y'] ?? null,
        ]);
    }

    public function supportsAlpha(): bool
    {
        return true;
    }

    public function isInline(): bool
    {
        return false;
    }

    /**
     * Remove a previously rendered image by its numeric id.
     *
     * Uses Kitty protocol action 'd' (delete specific image). The id is
     * validated before the int cast the wire builder wants: the file has
     * always documented that `i=0` deletes EVERY image in the terminal
     * store, and a bare (int) cast turns '0', '', 'abc' and every other
     * non-numeric into exactly that clear-all. The gate makes the
     * documented hazard unreachable through this door.
     *
     * The door enforces the whole id-space law, not just its lower bound:
     * {@see assertPositiveId()} is a string-shape check and is blind to the
     * protocol's unsigned-32-bit ceiling, which every transmit pays on its way
     * through the serializer (`renderFrame()` catches it there). A delete frame
     * carries no payload and never reaches that serializer, so the shared
     * {@see \SugarCraft\Image\KittyOptions::assertAddressableId()} has to be
     * called here too — otherwise `delete('4294967296')` would emit a clear for
     * an id the protocol cannot address. The cast round-trip keeps the two
     * checks honest with each other: only a digit string the int cast leaves
     * unchanged is handed to a law written over ints.
     *
     * @throws \InvalidArgumentException unless $imageId is a positive decimal
     *                                   integer inside the protocol's addressable
     *                                   id space (0 excluded, 2^32-1 included)
     */
    public function delete(string $imageId): string
    {
        self::assertPositiveId($imageId);

        if ((string) (int) $imageId !== $imageId) {
            throw new \InvalidArgumentException("Kitty image id must be a positive integer, got '{$imageId}'; the cast to int would rename it");
        }

        KittyOptions::assertAddressableId((int) $imageId);

        return Ansi::kittyGraphicsClear((int) $imageId);
    }

    /**
     * Render a single animation frame with a stable image id.
     *
     * The id is what {@see delete()} later targets, so calling
     * `delete($id)` followed by `renderFrame(..., $id)` yields a clean
     * per-frame redraw on Kitty-capable terminals.
     *
     * Internally calls {@see renderWithOptions()} with
     * {@see \SugarCraft\Image\KittyOptions::transmit($imageId)}.
     *
     * Mirrors charmbracelet/x/mosaic frame-render API (conceptual).
     *
     * The id carries the same positive-only gate {@see present()} and
     * {@see renderRgbFrame()} run: this frame is transmitted under `i=`, and
     * the point of the id is that {@see delete()} can retire it later —
     * which is only true for positive ids. 0 would transmit an invalid
     * reserved-id frame whose delete twin clears the whole store.
     *
     * @throws \InvalidArgumentException when $imageId is not a positive integer
     *                                   (0, negatives) or exceeds the protocol's
     *                                   unsigned-32-bit ceiling (refused by
     *                                   {@see \SugarCraft\Image\KittyOptions::assertAddressableId()}
     *                                   on the way through the serializer)
     */
    public function renderFrame(ImageSource $image, int $width, ?int $height, int $imageId): string
    {
        self::assertPositiveId((string) $imageId);

        return $this->renderWithOptions(
            $image,
            $width,
            $height,
            KittyOptions::transmit($imageId),
        );
    }

    /**
     * Transmit as RAW RGBA (`f=32`) — the GD-free wire format.
     *
     * Per chafa's kitty path (chafa/internal/chafa-kitty-renderer.c
     * sends raw RGBA quads and never encodes PNG): the payload is the
     * flat R,G,B,A byte stream from {@see RawRgba} — supplied directly
     * via `$rgba` (no GD at all) or decoded through GD when omitted.
     * `s`/`v` carry the pixel dimensions; `c`/`r` stay the cell extent,
     * and the payload rides the same raw-byte chunker
     * ({@see KittyOptions::DEFAULT_CHUNK_BYTES}, multiples of 3 keep
     * base64 padding off every non-final chunk even though quads may
     * straddle slice boundaries — the terminal re-concatenates before
     * interpreting pixels).
     *
     * This is an explicit opt-in: {@see render()} and
     * {@see renderWithOptions()} keep emitting their historical f=100
     * PNG frames byte-for-byte. Like {@see renderRgb()} the frame is anonymous
     * and no delete retires it; use {@see renderRgbFrame()} for a frame loop.
     */
    public function renderUncompressed(ImageSource $image, int $width, ?int $height = null, ?string $rgba = null): string
    {
        $effectiveHeight = $this->prepareRender($image, $width, $height);
        $payload         = $this->resolveRgba($image, $rgba);

        return $this->rawTransmission($payload, $image->width, $image->height, $width, $effectiveHeight, null);
    }

    /**
     * Transmit a raw RGBA8 buffer without building a PNG container.
     *
     * The payload is the caller's pixel buffer as-is, so this is the path
     * {@see renderRgb()} takes, and there is no GD decode on the way out.
     *
     * The frame is anonymous: no `i=` names it, so no `delete()` can retire it
     * and a frame loop calling this once per frame grows the terminal's image
     * store by one image each time. Frame loops use {@see renderRgbFrame()}.
     */
    public function renderRgb(string $rgba, int $pixelWidth, int $pixelHeight, int $width, ?int $height = null): string
    {
        $effectiveHeight = $this->prepareRenderFor($pixelWidth, $pixelHeight, $width, $height);
        $payload         = RawRgba::validate($rgba, $pixelWidth, $pixelHeight);

        return $this->rawTransmission($payload, $pixelWidth, $pixelHeight, $width, $effectiveHeight, null);
    }

    /**
     * Transmit a raw RGBA8 buffer under a caller-owned image id.
     *
     * The id-addressed sibling of {@see renderRgb()}: the frame carries `i=`
     * and `q=2`, so a later {@see delete()} with the same id retires it. A
     * frame loop keeps two ids and retires the previous one after drawing the
     * next, the same double buffer {@see present()} runs for ImageSource frames.
     *
     * @throws \InvalidArgumentException when $imageId is not a positive integer,
     *                                   or the buffer is not pixelWidth × pixelHeight × 4 bytes
     */
    public function renderRgbFrame(string $rgba, int $pixelWidth, int $pixelHeight, int $width, ?int $height, int $imageId): string
    {
        // delete() casts ids to int, so a non-positive id would reach Kitty as
        // `i=0` or a negative and retire nothing, or every image.
        self::assertPositiveId((string) $imageId);
        $effectiveHeight = $this->prepareRenderFor($pixelWidth, $pixelHeight, $width, $height);
        $payload         = RawRgba::validate($rgba, $pixelWidth, $pixelHeight);

        return $this->rawTransmission($payload, $pixelWidth, $pixelHeight, $width, $effectiveHeight, $imageId);
    }

    /**
     * Draw `$imageId`, then retire `$prevId` once the new frame is on screen.
     *
     * Both ids ride the protocol's `i=` key, so the delete reaches the image
     * this session placed. Without the id the frame was anonymous and nothing
     * could ever remove it, which is how video frames piled up in the store.
     */
    public function present(ImageSource $image, int $width, ?int $height, string $imageId, ?string $prevId): string
    {
        self::assertPositiveId($imageId);
        if ($prevId !== null) {
            // delete() casts its argument to int, so a malformed id would
            // become 0, and Kitty's `i=0` delete clears every image.
            self::assertPositiveId($prevId);
        }

        $frame = $this->renderFrame($image, $width, $height, (int) $imageId);

        if ($prevId === null || $prevId === $imageId) {
            return $frame;
        }

        return $frame . $this->delete($prevId);
    }

    /**
     * @throws \InvalidArgumentException unless $id is a positive decimal integer
     */
    private static function assertPositiveId(string $id): void
    {
        if (!ctype_digit($id) || $id === '0') {
            throw new \InvalidArgumentException("Kitty image id must be a positive integer, got '{$id}'");
        }
    }

    public function supportsIdDelete(): bool
    {
        return true;
    }

    /**
     * Emit the f=32 transmission of one raw RGBA8 payload. With $imageId null
     * the frame is anonymous and the bytes are the historical renderUncompressed
     * shape; with an id it carries `i=` and `q=2` so later deletes can target it.
     */
    private function rawTransmission(
        string $payload,
        int $pixelWidth,
        int $pixelHeight,
        int $width,
        int $effectiveHeight,
        ?int $imageId,
    ): string {
        $chunks = $this->chunkPayload($payload, KittyOptions::DEFAULT_CHUNK_BYTES);
        $total  = count($chunks);

        // Same a=T invariant as every other transmit in this renderer:
        // raw RGBA under a defaulted action stores the image without
        // ever compositing it.
        $begin = ['a' => 'T'];
        if ($imageId !== null) {
            $begin['i'] = $imageId;
            $begin['q'] = 2;
        }
        $begin += [
            'c' => $width,
            'r' => $effectiveHeight > 0 ? $effectiveHeight : 1,
            'f' => 32,
            's' => $pixelWidth,
            'v' => $pixelHeight,
        ];

        $out = Ansi::kittyGraphicsBegin($begin);
        foreach ($chunks as $idx => $chunk) {
            $out .= Ansi::kittyGraphicsChunk($chunk, $idx < $total - 1);
        }
        if ($total === 0) {
            // Defensive parity with render(): an empty payload never
            // emits m=0, so the transaction must still be closed.
            $out .= Ansi::kittyGraphicsEnd();
        }

        return $out;
    }

    /**
     * Ensure PNG bytes, re-encoding if the source format is not PNG.
     *
     * Uses php://temp to handle GD builds that write to output instead of
     * returning a string from imagepng().
     *
     * @internal
     */
    private function ensurePng(ImageSource $image): string
    {
        // Trust the bytes, not the label: f=100 tells the terminal the payload is PNG.
        if ($image->isPng()) {
            return $image->bytes;
        }

        // GD-absence now costs a translated refusal, not an
        // undefined-function fatal, and the raw f=32 path above is the
        // GD-free alternative for callers that hold pixels directly.
        if (!GdAvailability::available()) {
            throw new \RuntimeException(Lang::t('renderer.gd_unavailable'));
        }

        // Repaint fast path: the deflate below is a pure function of the
        // source bytes, so a pane that hands the same image back every frame
        // is encoded once. The key rides the declared dims to match
        // DecodedImageCache::keyOf()'s shape one level down; the payload
        // never depends on them, so a mislabelled source can only cost a
        // slot, never return a stale encode. The GD refusal stays AHEAD of
        // this lookup: a host without GD answers exactly as it answered
        // before the memo existed, and can never read back a payload it was
        // never able to make.
        $memoKey = self::pngMemoKey($image);
        $cached  = self::$pngCache[$memoKey] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        // The shared decode lives in DecodedImageCache: one GD inflate per
        // distinct byte string, truecolour conversion applied at the store.
        // The handle is shared, so it is only ever read here — imagepng()
        // encodes out of it, nothing paints into it, and it is never
        // destroyed by this consumer (rank 71/76).
        $src = DecodedImageCache::gd($image);

        $tmp = @fopen('php://temp', 'w+b');
        if ($tmp === false) {
            // A stream that will not open is a failed encode, answered with
            // the typed grammar below — not a rewind(false)/fclose(false)
            // TypeError party in the finally, and never an imagepng() whose
            // missing file argument silently means STDOUT.
            throw new \RuntimeException(Lang::t('renderer.gd_encode_failed'));
        }
        try {
            $ok = imagepng($src, $tmp, 9);
            rewind($tmp);
            $bytes = stream_get_contents($tmp);
        } finally {
            fclose($tmp);
        }

        if ($ok === false || $bytes === false || $bytes === '') {
            throw new \RuntimeException(Lang::t('renderer.gd_encode_failed'));
        }

        self::rememberPng($memoKey, $bytes);

        return $bytes;
    }

    /**
     * Key of the encode memo: the source bytes joined to its declared dims,
     * one xxh3 over the pair — the same shape as
     * {@see \SugarCraft\Image\DecodedImageCache::keyOf()} underneath it.
     */
    private static function pngMemoKey(ImageSource $image): string
    {
        return hash('xxh3', $image->bytes . '|' . $image->width . 'x' . $image->height);
    }

    /**
     * Store one successful deflate, evicting oldest-first at the cap.
     *
     * Mirrors {@see ChafaRenderer::rememberRender()}: PHP arrays keep
     * insertion order and a live hit never re-inserts, so "oldest inserted"
     * is a cheap FIFO — good enough for eight payloads, and it bounds the
     * memo at a constant few frames of RAM. Only a finished PNG reaches
     * here; an encode that throws has nothing to hand the next attempt.
     */
    private static function rememberPng(string $key, string $bytes): void
    {
        self::$pngCache[$key] = $bytes;
        self::$pngEncodes++;

        if (count(self::$pngCache) > self::PNG_MEMO_MAX) {
            unset(self::$pngCache[array_key_first(self::$pngCache)]);
        }
    }

    /**
     * Drop the encode memo and zero {@see self::encodes()}.
     *
     * Mirrors {@see ChafaRenderer::reset()}: the memo is process state, so a
     * long-lived host that swaps the GD build (and with it the deflate a
     * payload was made with) out from under itself calls this to start
     * clean — as does a test that must count its own encodes.
     */
    public static function reset(): void
    {
        self::$pngCache   = [];
        self::$pngEncodes = 0;
    }

    /**
     * Successful deflates performed since the last {@see self::reset()}; a
     * memo hit adds nothing. The pin that the repaint path actually
     * short-circuits, in the shape of
     * {@see \SugarCraft\Image\DecodedImageCache::misses()} below it.
     *
     * @internal Test/diagnostic seam.
     */
    public static function encodes(): int
    {
        return self::$pngEncodes;
    }

    /**
     * Split a RAW payload into base64 slices bounded by the frame cap: every
     * resulting data-chunk frame (envelope APC `ESC _ G` + `m=<0|1>` + ';' +
     * ST, 9 bytes) must stay within {@see KittyOptions::MAX_FRAME_BYTES}.
     *
     * Slices are {@see $chunkBytes} raw bytes — a multiple of 3 by the
     * options-boundary normalization — so no intermediate slice carries
     * base64 padding and the receiver's concatenated decode is byte-exact.
     *
     * Mirrors chafa's raw-byte chunking (chafa/internal/chafa-kitty-renderer.c
     * build_image_chunks: 510 raw bytes, 63 under Screen).
     *
     * @return list<string>
     */
    private function chunkPayload(string $payload, int $chunkBytes): array
    {
        return iterator_to_array($this->payloadChunks($payload, $chunkBytes), false);
    }

    /**
     * @return \Generator<int,string> base64 slices of the raw payload
     */
    private function payloadChunks(string $payload, int $chunkBytes): \Generator
    {
        if ($payload === '') {
            return;
        }

        foreach (str_split($payload, $chunkBytes) as $slice) {
            yield base64_encode($slice);
        }
    }
}

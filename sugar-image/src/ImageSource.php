<?php

declare(strict_types=1);

namespace SugarCraft\Image;

use React\Http\Browser;
use React\Promise\PromiseInterface;
use SugarCraft\Animation\Decoder as AnimationDecoder;
use SugarCraft\Animation\Frame as AnimationFrame;

use function React\Promise\reject;
use SugarCraft\Image\Concerns\ForceTrueColor;

/**
 * A decoded image ready for rendering. Stores raw bytes, detected
 * format, and pixel dimensions. Immutable.
 *
 * Mirrors no upstream class — the value object is this library's: bytes +
 * format + geometry, GD-decoded on demand. Its intake roster follows
 * chafa's per-codec loader discipline (see the sniff note below), and its
 * ceilings guard against the class of bombs upstreams never had to survive
 * in-process.
 */
final class ImageSource
{
    /**
     * Default decompression-bomb ceiling: reject images whose declared
     * pixel count (width × height) exceeds this before GD allocates the
     * full buffer. 50 megapixels comfortably covers legitimate posters/
     * screenshots while blocking a 64000×64000 "bomb" that would demand
     * ~12 GiB of truecolor pixel memory. Override per-call via the
     * factory `$maxPixels` argument or {@see self::withMaxPixels()}.
     */
    public const MAX_PIXELS = 50_000_000;

    /**
     * Hard ceiling on the byte size of a file handed to
     * {@see self::fromAnimatedFile()} before any of it is read into memory. The
     * pixel budget cannot bound a decompression/parse bomb on its own because the
     * bytes must be resident before their geometry is inspectable; this caps the
     * read itself. 64 MB is far above any sane terminal-scale animation.
     */
    public const MAX_BYTES = 67_108_864;

    /**
     * PNG deflate level for the internal handoff re-encode in
     * {@see self::fromGd()} (finding 041). These bytes are a container
     * switch — a GD resource becoming an ImageSource — not an artifact:
     * max-deflate (9) made every animation frame pay a full CPU
     * compression pass for size the handoff never consumes. 6 is zlib's
     * own default trade; the value is a named constant so the choice is
     * one line, not a magic number embedded in the match arm.
     */
    private const INTERNAL_PNG_LEVEL = 6;

    /**
     * sugar-animation's internal cell-grid ceiling (its `Decoder::MAX_CELLS`). Exposed
     * here so {@see self::fromAnimatedFile()} can refuse an over-large GIF with a
     * clear mosaic-owned message rather than surfacing flip's exception mid-decode.
     */
    private const FLIP_MAX_CELLS = 100_000;

    /**
     * sugar-animation slices a GIF's frame list to this many, so it can never materialise
     * more. Mirrored by {@see self::gifFlipWalkDescriptorOffsets()} so the predictor's
     * walk halts on the same frame the sibling's slice discards — keeping the two offset
     * lists comparable up to that cap.
     */
    private const FLIP_FRAME_CAP = 256;

    /**
     * Ceiling on the total cell footprint sugar-animation will be asked to build for a
     * GIF (`width × height × frameCount`). flip stores one PHP array per cell — measured
     * at ~250 bytes each, FAR heavier than a packed RGBA buffer — so
     * {@see self::MAX_PIXELS} (tuned for the packed path) alone lets an honest,
     * in-budget GIF hand flip a multi-gigabyte grid: measured — a
     * legitimately-structured 60-frame 316×316 GIF (5.99 M cells) at 1.5 GB / 20 s under
     * the previous 6 M ceiling. 400 k cells caps the sibling decoder's aggregate cost at
     * roughly 100 MB — enough for a real ~20-frame 128×128 GIF, far below an OOM.
     */
    private const FLIP_MAX_TOTAL_CELLS = 400_000;

    /**
     * POSIX file-type mask / regular-file bits for `fstat()['mode']`. Inlined as
     * literals because PHP only exposes the `S_IFMT`/`S_IFREG` constants when
     * ext-pcntl is loaded, which is not guaranteed on every platform.
     */
    private const STAT_TYPE_MASK   = 0170000;
    private const STAT_REGULAR_BIT = 0100000;

    /**
     * How many leading bytes of a JPEG {@see self::exifOrientation()} reads
     * looking for the EXIF APP1 segment. Real encoders place APP1 within the
     * first few kilobytes; the window keeps the read bounded against hostile
     * payloads, at the cost of answering "upright" to an APP1 buried deeper —
     * the same fail-open as every other unreadable-tag path.
     */
    private const EXIF_SCAN_WINDOW = 131_072;

    /**
     * Ceiling on the number of RIFF chunks {@see self::webpCarriesAnimation()}
     * walks before it gives up looking for animation proof. The walk is O(file)
     * otherwise; a 2 GB WebP with a thousand padding chunks must not stall a
     * render-loop ingress. Missing the budget is NOT a refusal (see the walk's
     * documented posture).
     */
    private const MAX_RIFF_CHUNKS = 64;

    /**
     * ISOBMFF `ftyp` major brands with no PHP-side decoder. avif/avis are
     * AVIF; heic/heix/hevx/heim/heis and the HEIF-family container brands
     * mif1/msf1 cover the HEIC/HEVC-still line; 'jxl ' is boxed JPEG-XL.
     * Deliberately EXCLUDES generic video brands (isom/mp41/avc1 …) so a
     * mis-sniffed MP4 keeps today's GD-rejects-it posture instead of a claim
     * this list cannot honour.
     */
    private const EXOTIC_FTYPO_BRANDS = ['avif', 'avis', 'heic', 'heix', 'hevx', 'heim', 'heis', 'mif1', 'msf1', 'jxl '];

    /**
     * @param string $bytes    Raw image bytes (PNG/JPEG/GIF, or any other format
     *                         GD decodes when built via fromString())
     * @param string $format   MIME type: 'image/png', 'image/jpeg', 'image/gif',
     *                         'image/webp', the MIME GD sniffed for another format
     *                         (e.g. 'image/bmp'), or 'application/octet-stream'
     * @param int    $width    Pixel width
     * @param int    $height   Pixel height
     * @param int    $maxPixels  Decompression-bomb ceiling carried forward
     *                           into crop()/resize() re-decodes; <= 0 disables.
     */
    public function __construct(
        public readonly string $bytes,
        public readonly string $format,
        public readonly int $width,
        public readonly int $height,
        public readonly int $maxPixels = self::MAX_PIXELS,
    ) {
        // Zero-side guard: the factories all guarantee ≥1, but this
        // ctor is public — a hand-built 0×N source used to throw deep inside
        // Scale::computeDimensions (its boundary guard). Refuse it at the
        // boundary instead, same InvalidArgumentException family.
        if ($width <= 0 || $height <= 0) {
            throw new \InvalidArgumentException("image source dimensions {$width}x{$height} must be positive");
        }
    }

    /**
     * Reject an image whose declared pixel count exceeds the ceiling.
     *
     * Called with dimensions read from the header (getimagesize) BEFORE any
     * `imagecreatefrom*`, so a decompression bomb is refused before GD ever
     * allocates the pixel buffer. A ceiling of <= 0 disables the check.
     *
     * @throws \InvalidArgumentException  if width × height exceeds $maxPixels
     */
    private static function guardPixelCount(int $width, int $height, int $maxPixels): void
    {
        if ($maxPixels > 0 && $width > 0 && $height > 0 && $width * $height > $maxPixels) {
            throw new \InvalidArgumentException(
                Lang::t('image_source.too_large', [
                    'width'  => $width,
                    'height' => $height,
                    'max'    => $maxPixels,
                ]),
            );
        }
    }

    /**
     * Return a copy with a different decompression-bomb pixel ceiling.
     *
     * Re-validates the header-declared dimensions against the new ceiling so
     * lowering it below the current image size fails fast, and threads the
     * ceiling into subsequent crop()/resize() re-decodes.
     *
     * @throws \InvalidArgumentException  if the current dimensions exceed $maxPixels
     */
    public function withMaxPixels(int $maxPixels): self
    {
        self::guardPixelCount($this->width, $this->height, $maxPixels);

        return new self($this->bytes, $this->format, $this->width, $this->height, $maxPixels);
    }

    /**
     * Load from a file on disk.
     *
     * @throws \InvalidArgumentException  if the file does not exist or is not a supported image
     * @throws \RuntimeException          if ext-gd is not available
     */
    public static function fromFile(string $path, int $maxPixels = self::MAX_PIXELS): self
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException(Lang::t('image_source.file_not_found', ['path' => $path]));
        }

        if (!extension_loaded('gd')) {
            throw new \RuntimeException(Lang::t('image_source.no_gd'));
        }

        // ONE descriptor for the whole read, stat checked on that same handle —
        // the shape fromAnimatedFile() already uses. The previous `file_get_contents`
        // slurped a path of ANY size (a 2 GB junk file was fully read into memory
        // before GD was even asked about it) and then `getimagesize($path)` plus the
        // format-specific `imagecreatefrom*($path)` call opened the same path two
        // more times. Routing every check through the captured string closes both
        // holes: the MAX_BYTES ceiling refuses an oversized read up front (README's
        // Limits row — "oversized files are refused before GD ever sees them" — is
        // now true of this route too), and every leg below sees one immutable byte
        // string.
        $bytes = self::readBoundedRegularFile($path);

        // Decompression-bomb guard: getimagesize() reads only the header, so
        // the oversized image is refused here — and after SI-32 this is not
        // merely a pre-flight for a decode intake was about to do anyway, it
        // IS the dimension verdict: the guarded header numbers below become
        // what the constructed source carries.
        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            throw new \InvalidArgumentException(Lang::t('image_source.unsupported_format', ['path' => $path]));
        }

        // Decompression-bomb guard: reject an oversized declared canvas
        // before it can exhaust memory.
        self::guardPixelCount((int) $info[0], (int) $info[1], $maxPixels);

        $format = match ($info['mime']) {
            'image/png'  => 'image/png',
            'image/jpeg' => 'image/jpeg',
            'image/gif'  => 'image/gif',
            default      => throw new \InvalidArgumentException(
                Lang::t('image_source.unsupported_mime', ['mime' => $info['mime']])
            ),
        };

        // SI-32: the dimensions come from the header that was just parsed —
        // NOT from a full GD decode. The old intake paid a complete pixel
        // allocation (libpng decodes every row before `imagesx()` could
        // answer a two-integer question) and destroyed the resource, only for
        // every renderer to decode the same bytes again at its own door:
        // ≥2 full decodes per display. The law that makes the header
        // authoritative instead of "a hint": libpng/libjpeg/giflib ALLOCATE
        // from the very fields getimagesizefromstring() reports (IHDR, SOFn,
        // Logical Screen Descriptor), so a decode that succeeds can never be
        // larger than what the declared-pixel guard above already measured,
        // and every payload GD manages to decode is also sized by the header
        // parser on this build (both halves pinned by
        // tests/ImageSourceDimsTest.php across the fixture corpus plus
        // adversarial header mutations).
        //
        // What moved, honestly: bytes that carry a real header but a broken
        // body (a truncated PNG, a corrupt JPEG stream) used to be refused
        // HERE with `image_source.gd_load_failed`. They are now accepted at
        // intake — sized, guarded and labelled from the header — and refused
        // the first time a consumer decodes them: crop()/resize()/raw-pixels
        // and every renderer's own `=== false` leg, in that door's existing
        // grammar. A caller that only reads metadata stops paying a decode it
        // can never observe; a caller that paints still gets a typed refusal
        // before it paints garbage. Bytes the header cannot size never get
        // this far: the unsupported_format refusal above is where they always
        // died, and where they still do.
        $width  = (int) $info[0];
        $height = (int) $info[1];

        return new self($bytes, $format, $width, $height, $maxPixels);
    }

    /**
     * Load from raw bytes in memory.
     *
     * Detects the image format from magic bytes and takes the dimensions
     * from the parsed header — no full GD decode at intake (SI-32; the law
     * and the measured evidence are in fromFile()). Also avoids the
     * temp-file overhead of the previous implementation which wrote bytes
     * to disk and re-read via fromFile().
     *
     * The same {@see self::MAX_BYTES} ceiling that bounds the fromFile()
     * read and the URL body bounds these in-memory bytes too, so no intake
     * route hands GD an over-ceiling buffer.
     *
     * @throws \InvalidArgumentException  if the bytes exceed MAX_BYTES or
     *                                     are not a supported image
     * @throws \RuntimeException          if ext-gd is not available
     */
    public static function fromString(string $bytes, int $maxPixels = self::MAX_PIXELS): self
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            // Measured before anything else touches the buffer: the header
            // sniff and the container walk below are exactly what this
            // ceiling exists to keep an over-size payload away from.
            throw new \InvalidArgumentException(Lang::t('image_source.string_too_large', [
                'size' => strlen($bytes),
                'max'  => self::MAX_BYTES,
            ]));
        }

        if (!extension_loaded('gd')) {
            throw new \RuntimeException(Lang::t('image_source.no_gd'));
        }

        // Decompression-bomb guard: read dimensions from the header (no full
        // decode) and reject oversized images BEFORE any pixel buffer is
        // ever allocated. The header is a hint only to a reader who plans to
        // decode; intake does not (SI-32 — see fromFile() for the full law),
        // so after the guard passes these same numbers become the source's
        // dimensions and no allocation happens here at all. Inputs that
        // getimagesizefromstring cannot size are NOT thereby safe — measured
        // on this build, 128 bytes of "\x00\xff" repeat declare no dimensions
        // at all yet libgd materialises a 16256×16256 canvas (264 Mpx) from
        // them. So bytes that name no format AND declare no dimensions are
        // refused below (the structural refusals inside detectImageFormat()
        // still fire first for containers it recognises), and the pixel
        // ceiling holds regardless of the $maxPixels value (disabled
        // ceilings included).
        $info = @getimagesizefromstring($bytes);
        if ($info !== false) {
            self::guardPixelCount((int) $info[0], (int) $info[1], $maxPixels);
        }

        $format = self::detectImageFormat($bytes, $info === false ? null : (string) $info['mime']);

        if ($format === 'application/octet-stream') {
            // No magic named these bytes and no header sized them: whatever GD
            // might conjure from them is exactly the unbounded allocation the
            // pixel ceiling exists to prevent, and it would carry an honest
            // octet-stream label while being anything up to a bomb. Refuse at
            // the boundary — the decode below never runs, so the ceiling holds
            // regardless of the $maxPixels value (disabled ceilings included).
            throw new \InvalidArgumentException(
                Lang::t('image_source.unsupported_format', ['path' => '[memory-bytes]']),
            );
        }

        // SI-32: no validation decode, no palette conversion, no re-guard —
        // intake reads the dimensions the header already declared (the law
        // and the measured evidence for that are written out in fromFile()).
        // The one case the old GD leg used to have an answer for and the
        // header walk does not is a payload the magic list names but the
        // header parser cannot size. Measured on this build, GD cannot
        // decode those bytes either (a container whose dimensions are not
        // parseable is a container with nothing to allocate), so this arm
        // only converts an attempted decode-and-refuse into an immediate
        // refusal — same InvalidArgumentException family the file route has
        // always thrown for unsized bytes, same `[memory-bytes]` label the
        // octet-stream refusal above uses.
        if ($info === false) {
            throw new \InvalidArgumentException(
                Lang::t('image_source.unsupported_format', ['path' => '[memory-bytes]']),
            );
        }

        $width  = (int) $info[0];
        $height = (int) $info[1];

        return new self($bytes, $format, $width, $height, $maxPixels);
    }

    /**
     * The media type of image bytes, by magic number, or null when none of the
     * four vision wires' formats matches: PNG, JPEG, GIF and WebP.
     *
     * A pure label. It never refuses: an animated WebP reports image/webp here,
     * and the refusal belongs to decoding ({@see fromString()}). Callers that
     * only need to tag bytes for a wire use this and nothing else.
     */
    public static function sniffMime(string $bytes): ?string
    {
        // Four signature bytes and a length of eight: the rule detectImageFormat()
        // has always applied, kept so a PNG whose signature tail is damaged keeps
        // its label. The full eight-byte signature is checked by the APNG and
        // still-PNG paths, which decode the stream and refuse a damaged one.
        if (strlen($bytes) >= 8 && str_starts_with($bytes, "\x89PNG")) {
            return 'image/png';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'image/gif';
        }
        // "RIFF" + 4 size bytes + "WEBP".
        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /**
     * Whether a URL names something {@see fromUrl()} may fetch: a non-empty
     * host, and a scheme on the allow-list (compared case-insensitively, since
     * RFC 3986 §3.1 makes schemes case-insensitive).
     *
     * A pure predicate for callers that must decide before they fetch and want
     * no exception. Unlike the fetch path, it also requires a host, so
     * `http:/path` and `https:` are refused. A null allow-list accepts any
     * scheme, the same opt-in the fetch path makes.
     *
     * @param array<string>|null $allowedSchemes
     */
    public static function isFetchableUrl(string $url, ?array $allowedSchemes = ['http', 'https']): bool
    {
        if ($url === '') {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        if ($allowedSchemes === null) {
            return true;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return is_string($scheme) && self::schemeIsAllowed($scheme, $allowedSchemes);
    }

    /**
     * The scheme allow-list rule, shared by {@see isFetchableUrl()} and the fetch
     * path's validateUrlScheme(), so the two cannot disagree on case.
     *
     * @param array<string> $allowedSchemes
     */
    private static function schemeIsAllowed(string $scheme, array $allowedSchemes): bool
    {
        // Case-insensitive, as RFC 3986 §3.1 requires: `HTTPS://` is https.
        return in_array(strtolower($scheme), array_map('strtolower', $allowedSchemes), true);
    }

    /**
     * Detect image MIME type from magic bytes.
     *
     * Mirrors the format detection in fromFile() so fromString() produces
     * identical results for the same image bytes without hitting disk. A
     * format GD decodes but the magic-byte list does not name (BMP, WBMP,
     * AVIF, …) keeps the MIME getimagesizefromstring() reported, or
     * `application/octet-stream` when even that could not identify it — never
     * a guessed `image/png`: the `format` field is what the Kitty/iTerm2
     * renderers and crop()/resize() branch on, so a mislabel would ship
     * non-PNG bytes to a terminal told they are PNG.
     *
     * @param string|null $sniffedMime getimagesizefromstring()'s `mime`, if any
     * @throws UnsupportedFormatException  animated WebP (VP8X ANIM bit or
     *                                    any ANMF chunk) and exotic
     *                                    containers (AVIF/HEIF-family `ftyp`
     *                                    brands, JXL codestream, TIFF) — both
     *                                    refused on structure, before GD sees
     *                                    the bytes
     */
    private static function detectImageFormat(string $bytes, ?string $sniffedMime = null): string
    {
        $named = self::sniffMime($bytes);
        // An animated WebP never gets a label — on hosts whose libwebp demuxes
        // animation to a first frame, GD would decode one happy still from it;
        // refusing on the STRUCTURE (VP8X ANIM bit / ANMF chunk) happens
        // PRE-decode, host-independently.
        if ($named === 'image/webp' && self::webpCarriesAnimation($bytes) === true) {
            throw new UnsupportedFormatException(Lang::t('image_source.anim_webp', [
                'format' => 'RIFF/WEBP with VP8X ANIM or ANMF chunks',
            ]));
        }
        if ($named !== null) {
            return $named;
        }

        // Containers this library cannot decode AT ALL, recognisable by
        // magic bytes alone — refuse them by name instead of letting GD emit a
        // generic "GD failed to load image" corruption accusation.
        // Mirrors chicle's per-codec loader roster: the brands
        // here have no PHP-side decoder and are not ext-gd formats.
        if (($brand = self::exoticFtypBrand($bytes)) !== null) {
            throw new UnsupportedFormatException(Lang::t('image_source.exotic_format', ['brand' => $brand]));
        }
        if (strlen($bytes) >= 2 && $bytes[0] === "\xFF" && $bytes[1] === "\x0A") {
            throw new UnsupportedFormatException(Lang::t('image_source.exotic_format', ['brand' => 'jxl codestream']));
        }
        if (strlen($bytes) >= 4 && (substr($bytes, 0, 4) === "II*\x00" || substr($bytes, 0, 4) === "MM\x00*")) {
            throw new UnsupportedFormatException(Lang::t('image_source.exotic_format', ['brand' => 'tiff']));
        }

        // Not one of the named formats, but getimagesizefromstring() sniffed a
        // MIME for it: those bytes keep the sniffed label, and intake no
        // longer asks GD to second-guess the header (SI-32), so the sniffed
        // MIME is the only name they ever get. Bytes with
        // no name AND no sniffed MIME return the octet-stream sentinel below,
        // which fromString() refuses before GD sees them — an unnamed,
        // unsized canvas is precisely what a headerless decompression bomb
        // declares itself to be.
        if ($sniffedMime !== null && $sniffedMime !== '') {
            return $sniffedMime;
        }

        return 'application/octet-stream';
    }

    /**
     * Pure-PHP RIFF walk proving a WebP carries animation.
     *
     * Animation evidence, either half sufficient: a VP8X chunk whose flags
     * byte has bit 1 (ANIM) set, or any ANMF chunk (a frame the VP8X header
     * may have failed to advertise). Chunk sizes are honoured with the
     * RIFF's even-padding rule, so an oversized or padded chunk cannot desync
     * the walk into accusing an innocent sibling.
     *
     * Fail-safe posture, deliberately mirroring detectImageFormat()'s existing
     * behavior for structures it cannot name: a malformed/truncated container,
     * or a walk that exhausts {@see self::MAX_RIFF_CHUNKS}, returns null — NOT
     * a refusal — and the bytes keep today's fate (the header walk decides
     * their dimensions and the pixel doors decide their decodability, exactly
     * as before this walk existed). Only
     * affirmative animation proof refuses. A static WebP therefore stays
     * accepted byte-for-byte unchanged (the negative-polarity pin).
     *
     * @return bool|null  true = animated (refuse), false = proven static,
     *                    null = not decidable as animated (fail safe)
     */
    private static function webpCarriesAnimation(string $bytes): ?bool
    {
        $size = unpack('V', substr($bytes, 4, 4))[1] ?? 0;
        $end  = min(strlen($bytes), 8 + $size);
        $i    = 12; // first chunk follows 'RIFF' + size + 'WEBP'
        $seen = 0;

        while ($i + 8 <= $end) {
            if (++$seen > self::MAX_RIFF_CHUNKS) {
                return null;
            }
            $tag  = substr($bytes, $i, 4);
            $len  = unpack('V', substr($bytes, $i + 4, 4))[1] ?? 0;
            $data = $i + 8;
            if ($data + $len > $end) {
                return null; // truncated chunk: not decidable, fail safe
            }
            if ($tag === 'ANMF') {
                return true;
            }
            if ($tag === 'VP8X' && $len >= 1 && ((ord($bytes[$data]) & 0x02) !== 0)) {
                return true;
            }
            $i = $data + $len + ($len % 2);
        }

        return $seen > 0 ? false : null; // zero well-formed chunks = not decidable
    }

    /**
     * Major brand of an ISOBMFF `ftyp` box when it names an exotic image
     * codec with no PHP-side decoder, else null.
     *
     * The check is exactly `ftyp` at offset 4 plus a {@see self::EXOTIC_FTYPO_BRANDS}
     * match on the 4-byte major brand at offset 8 — generic video brands
     * (isom/mp41/avc1 …) deliberately stay unlisted so a mis-sniffed MP4 keeps
     * today's GD-rejects-it posture instead of a claim this list cannot honour.
     */
    private static function exoticFtypBrand(string $bytes): ?string
    {
        if (strlen($bytes) < 12 || substr($bytes, 4, 4) !== 'ftyp') {
            return null;
        }
        $brand = substr($bytes, 8, 4);

        return in_array($brand, self::EXOTIC_FTYPO_BRANDS, true) ? rtrim($brand) : null;
    }


    /**
     * True when {@see self::$bytes} carry the PNG signature.
     *
     * Renderers that can pass PNG through verbatim (Kitty `f=100`, iTerm2
     * OSC 1337) check the BYTES, not just {@see self::$format}: a public
     * constructor accepts any label, and a mislabelled payload would otherwise
     * reach the terminal as a silently blank image.
     */
    public function isPng(): bool
    {
        return str_starts_with($this->bytes, "\x89PNG\r\n\x1a\n");
    }

    /**
     * Load from an existing GD image resource.
     *
     * @param \GdImage $resource  Truecolor GD image (palette images are
     *                            automatically converted)
     * @param string   $format    MIME type hint: 'image/png', 'image/jpeg',
     *                            or 'image/gif'. Required because GD cannot
     *                            re-detect format from a resource.
     */
    public static function fromGd(\GdImage $resource, string $format, int $maxPixels = self::MAX_PIXELS): self
    {
        ForceTrueColor::convert($resource);

        $width  = imagesx($resource);
        $height = imagesy($resource);
        self::guardPixelCount($width, $height, $maxPixels);

        // Some GD builds write to output buffer and return bool|int rather
        // than returning the encoded bytes as a string.  Use a temp file to
        // guarantee we get the binary payload regardless of the GD variant.
        $tmp = @fopen('php://temp', 'w+b');
        if ($tmp === false) {
            // Refuse with the encode-failure grammar the match below already
            // speaks: an unopenable stream is that same failure, and the
            // alternative is a rewind(false) TypeError masking it (or a GD
            // call whose missing sink argument silently writes to STDOUT).
            throw new \RuntimeException(Lang::t('image_source.gd_encode_failed', ['mime' => $format]));
        }

        try {
            $ok = match ($format) {
                'image/png'  => imagepng($resource, $tmp, self::INTERNAL_PNG_LEVEL),
                'image/jpeg' => imagejpeg($resource, $tmp, 100),
                'image/gif'  => imagegif($resource, $tmp),
                default      => throw new \InvalidArgumentException(
                    Lang::t('image_source.unsupported_mime', ['mime' => $format])
                ),
            };

            if ($ok === false) {
                throw new \RuntimeException(Lang::t('image_source.gd_encode_failed', ['mime' => $format]));
            }

            rewind($tmp);
            $bytes = stream_get_contents($tmp);
        } finally {
            fclose($tmp);
        }

        if ($bytes === false || $bytes === '') {
            throw new \RuntimeException(Lang::t('image_source.gd_encode_failed', ['mime' => $format]));
        }

        return new self($bytes, $format, $width, $height, $maxPixels);
    }

    /**
     * Ingest a raw RGB24/RGBA scanline buffer with no container format.
     *
     * Decoders that already hold decoded pixels (a video frame, a generator
     * canvas) can hand them straight over instead of paying a container
     * round-trip (`imagepng()` → `fromString()`) per frame. The buffer is
     * framed as a minimal lossless PNG and decoded by GD in C (no
     * per-pixel interpreter work), then encoded once through
     * {@see self::fromGd()}, so the resulting ImageSource is a PNG
     * container identical to what that round-trip would have produced —
     * minus the intermediate encode.
     *
     * `$hasAlpha` selects RGBA (4 bytes/pixel, 255 = opaque); without it the
     * buffer is RGB24 (3 bytes/pixel). Length must match exactly — a short
     * or long buffer is a caller bug and fails loud.
     *
     * @param string $bytes     Raw scanline buffer, row-major, w×h×(3|4) bytes.
     * @param int    $width     Pixel width  (> 0).
     * @param int    $height    Pixel height (> 0).
     * @param bool   $hasAlpha  True for RGBA32, false for RGB24.
     * @param int    $maxPixels Pixel ceiling (same semantics as the other
     *                          ingress factories); a trusted decoder with a
     *                          known-small frame grid may lower it.
     * @throws \RuntimeException          if ext-gd is not available
     * @throws \InvalidArgumentException  if dimensions are non-positive, the
     *                                    buffer length doesn't match w×h×(3|4),
     *                                    or the pixel count exceeds $maxPixels
     */
    public static function fromRgb(string $bytes, int $width, int $height, bool $hasAlpha = false, int $maxPixels = self::MAX_PIXELS): self
    {
        if (!extension_loaded('gd')) {
            throw new \RuntimeException(Lang::t('image_source.no_gd'));
        }

        if ($width <= 0 || $height <= 0) {
            throw new \InvalidArgumentException(Lang::t('image_source.rgb_bad_dimensions', [
                'width'  => $width,
                'height' => $height,
            ]));
        }

        $channels = $hasAlpha ? 4 : 3;
        $expected = $width * $height * $channels;
        if (strlen($bytes) !== $expected) {
            throw new \InvalidArgumentException(Lang::t('image_source.rgb_size_mismatch', [
                'expected' => $expected,
                'actual'   => strlen($bytes),
            ]));
        }

        // Decompression-bomb parity with the container paths: a huge declared
        // canvas is refused before GD allocates the pixel buffer.
        self::guardPixelCount($width, $height, $maxPixels);

        // The payload is wrapped in a minimal PNG container (native RGB(A)
        // byte order, filter zero, no per-pixel work) and handed to GD's C
        // decoder in one pass. The old path paid imagesetpixel — plus
        // imagecolorallocatealpha per translucent pixel — once per pixel in
        // userland (up to 2x MAX_PIXELS = 100M interpreter-to-C calls on a
        // legal frame); the container route pays three O(n) string passes
        // and one decode, and lands bit-identical pixels, proven by the
        // byte-equality parity harness in ImageSourceFromRgbTest.
        $img = @imagecreatefromstring(self::pngFromRawPixels($bytes, $width, $height, $hasAlpha));
        if ($img === false) {
            throw new \RuntimeException(Lang::t('image_source.gd_alloc_failed'));
        }

        if ($hasAlpha) {
            // Preserve what the decode loaded (no blending against the black
            // default) and carry the alpha byte through to the PNG encode in
            // fromGd() — the same two flags the per-pixel loop set.
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }

        try {
            return self::fromGd($img, 'image/png', $maxPixels);
        } finally {
            imagedestroy($img);
        }
    }

    /**
     * Wrap a raw RGB24/RGBA buffer as a minimal valid PNG byte string.
     *
     * PNG stores rows top-to-bottom in RGB(A) order — exactly the caller's
     * byte order — so the whole transform is per-row filter-zero framing,
     * one zlib pass, and four chunk headers. The alpha plane is the only
     * byte that must move: the 0..255 wire alpha is pre-quantized through
     * {@see self::rawRgbAlphaTable()} so GD's own PNG decode reproduces,
     * for every input byte, the GD alpha 0..127 value the legacy per-pixel
     * loop computed — the identity the FromRgb suite pins byte-for-byte.
     * A 32-bit BMP would have needed no table, but this GD ignores the
     * BMP alpha channel entirely (measured: every A decodes opaque); a
     * TGA/BMP reorders to BGR and pays an extra swap pass.
     *
     * Deliberately internal-only: it is NOT a PNG encoder for callers
     * (no metadata, no interlace, no adaptive filtering) and carries the
     * caller's already-validated length — guardPixelCount must have run.
     */
    private static function pngFromRawPixels(string $bytes, int $width, int $height, bool $hasAlpha): string
    {
        if ($hasAlpha) {
            $pixels = $width * $height;
            // C-speed stride table: keep the RGB bytes verbatim, map the
            // whole buffer through the 256-entry alpha table, and re-OR only
            // the alpha lanes. strtr cannot be stride-aware alone; masking
            // makes the collateral damage position-independent.
            $bytes = ($bytes & str_repeat("\xFF\xFF\xFF\x00", $pixels))
                | (strtr($bytes, self::rawIdentityBytes(), self::rawRgbAlphaTable())
                   & str_repeat("\x00\x00\x00\xFF", $pixels));
        }

        $rowLen = $width * ($hasAlpha ? 4 : 3);
        $rows   = "\x00" . implode("\x00", str_split($bytes, $rowLen));

        return "\x89PNG\r\n\x1a\n"
            . self::pngRawChunk('IHDR', pack('N', $width) . pack('N', $height) . chr(8) . chr($hasAlpha ? 6 : 2) . chr(0) . chr(0) . chr(0))
            . self::pngRawChunk('IDAT', gzcompress($rows))
            . self::pngRawChunk('IEND', '');
    }

    /** Frame a payload as length+type+data+crc(type.data) — PNG spec §5.3, the law {@see PngMetadata::chunk()} reads. */
    private static function pngRawChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data) & 0xFFFFFFFF);
    }

    /** 0x00..0xFF — the identity domain of the alpha-prefilter table. */
    private static function rawIdentityBytes(): string
    {
        static $identity = null;
        if ($identity === null) {
            $identity = '';
            for ($i = 0; $i < 256; $i++) {
                $identity .= chr($i);
            }
        }

        return $identity;
    }

    /**
     * Wire-alpha prefilter: for input byte A, the PNG alpha byte whose
     * libgd decode (gdA = 127 - A'/2, verified for all 256 values on this
     * build) reproduces intdiv((255 - A) * 127, 255) — the exact quantizer
     * the legacy fromRgb loop applied. Even A round-trips to itself under
     * either reading; the table is what keeps the ODD bytes honest.
     */
    private static function rawRgbAlphaTable(): string
    {
        static $table = null;
        if ($table === null) {
            $table = '';
            for ($a = 0; $a < 256; $a++) {
                $table .= chr(2 * (127 - intdiv((255 - $a) * 127, 255)));
            }
        }

        return $table;
    }

    /**
     * Decode an animated file into an {@see Animation} of frames + per-frame delays.
     *
     * GD exposes no frame API — `imagecreatefromgif()` returns only the first
     * frame and an APNG decodes as its base image — so animation is decoded by
     * hand through the two container walks this library owns a dependency on:
     *
     *   • GIF  → sugar-animation's pure-PHP LZW decoder ({@see \SugarCraft\Animation\Decoder}),
     *     requested at the GIF's own pixel dimensions so a frame is 1:1 with the
     *     source (no resample loss) and flip's disposal compositing already baked
     *     in. flip speaks centiseconds; this converts to the milliseconds that
     *     {@see Animation} stores.
     *   • APNG → {@see ApngDecoder}, a pure-PHP `fcTL`/`fdAT` walk with the
     *     dispose-op state machine, returning fully composited RGBA frames.
     *
      * A plain (non-animated) PNG is accepted as the degenerate one-frame
      * animation with a zero delay. A single-frame GIF returns one frame carrying
      * its own GCE delay. JPEG/WebP and every other container fail fast — this
      * entry point decodes only GIF and APNG animation (still PNG is the one
      * non-animated convenience).
      *
      * Budgets, all enforced before the expensive work:
      *   • {@see self::MAX_BYTES} bounds the file read itself (a pixel budget
      *     cannot, because bytes are resident before geometry is inspectable).
      *   • MAX_PIXELS is enforced per frame AND in aggregate (frames × total
      *     pixels) so an animation that is small per-frame but huge across frames
      *     — the classic decompression bomb — is refused before it exhausts memory.
      *   • The APNG path also holds the RGBA it keeps (4 bytes per pixel,
      *     whatever the source channels) to {@see PngPixels::MAX_RAW_BYTES}
      *     (64 MiB, 16 Mi pixels) per frame and across all frames, the ceiling
      *     {@see PngPixels::decode()} enforces on a still PNG (the GD still path
      *     of fromFile()/fromString() is not held to it). It is hard: a
      *     non-positive $maxPixels does not lift it, so a 2-frame 5000×5000
      *     APNG is refused rather than ending in a memory_limit fatal.
      *   • The APNG path reconciles its `acTL` attestation against the frames the
      *     stream actually carries, and the GIF path reconciles a structural
      *     descriptor count against the decoder's output, so neither can be fooled
      *     by an under-declared frame count nor a mis-synchronised sibling walk.
     *
     * Detection is about SOURCE decoding only: protocol/terminal selection
     * (kitty → iterm2 → sixel → chafa → halfblock) is unchanged and every frame
     * renders through the normal {@see Renderer\Renderer} pipeline.
     *
     * @param string $path      Filesystem path to a GIF or APNG (or still PNG).
     * @param int    $maxPixels  Per-frame AND aggregate pixel ceiling; ≤ 0 disables
     *                           it, but not the hard APNG RGBA ceiling above
     *                           nor the GIF path's fixed cell ceiling.
     * @throws \InvalidArgumentException  if the file is missing/unreadable, the
     *                                    format is not GIF/APNG/still-PNG, the
     *                                    stream is corrupt, or a declared pixel
     *                                    count or APNG RGBA size exceeds its
     *                                    ceiling
     * @throws \RuntimeException          if ext-gd is not available
     */
    public static function fromAnimatedFile(string $path, int $maxPixels = self::MAX_PIXELS): Animation
    {
        if (!extension_loaded('gd')) {
            throw new \RuntimeException(Lang::t('image_source.no_gd'));
        }
        // Read the source through ONE descriptor and stat that same handle. The old
        // `is_file()` → `filesize()` → `file_get_contents()` sequence on three
        // separate calls left a TOCTOU window: an attacker who swaps `$path` to a
        // FIFO between the check and the read blocks this call indefinitely (the
        // byte ceiling bounds size, not block time). Holding the fd means a later
        // swap cannot affect the already-open regular-file descriptor.
        $bytes = self::readBoundedRegularFile($path);

        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return self::animatedFramesFromGif($path, $bytes, $maxPixels);
        }

        if (ApngDecoder::isAnimatedPng($bytes)) {
            return self::animatedFramesFromApng($bytes, $maxPixels);
        }

        // A still PNG is a valid one-frame animation — feed the normal ingress.
        // Decode from the bytes already read through the single bounded descriptor,
        // NOT by re-opening `$path` via fromFile(): `getimagesize($path)` +
        // `imagecreatefrompng($path)` would re-follow the attacker-reachable path a
        // second time after our read, re-exposing the swap window the ingress closes
        // (the byte-ingress swap-window finding). fromString() produces an identical ImageSource from memory.
        if (strlen($bytes) >= 8 && substr($bytes, 0, 8) === "\x89PNG\r\n\x1a\n") {
            return self::animationFromStillPng($bytes, $maxPixels);
        }

        throw new \InvalidArgumentException(Lang::t('animation.unsupported_format', [
            'format' => self::detectImageFormat($bytes),
        ]));
    }

    /**
     * Turn already-read still-PNG bytes into the degenerate single-frame animation that
     * {@see self::fromAnimatedFile()} returns for a non-animated PNG.
     *
     * Deliberately takes ONLY the bytes (never `$path`): the whole point is
     * that every ingress consumer runs over the content read once through the bounded
     * descriptor. Routing the still-PNG branch through `fromFile($path)` would re-open the
     * caller-supplied path a second time (`getimagesize`/`imagecreatefrompng`) after the
     * audited read, re-exposing the concurrent-swap window; `fromString` has no such open.
     * Structural enforcement: this method has no path parameter to misuse.
     */
    private static function animationFromStillPng(string $bytes, int $maxPixels): Animation
    {
        return new Animation([self::fromString($bytes, $maxPixels)], [0]);
    }

    /**
     * Read up to {@see self::MAX_BYTES} bytes from a *regular* file through a single
     * open descriptor. The size ceiling and the non-regular check run against the
     * SAME fd that is then read, so a concurrent swap of `$path` (to a FIFO, device
     * or endless special file) after the check cannot make this reader block or
     * slurp past the ceiling — the descriptor still refers to the original inode.
     *
     * ACCEPTED RESIDUAL (medium severity): a target that is a regular file at `stat()` but
     * is swapped to a FIFO in the nanoseconds before `fopen()` still blocks the open —
     * POSIX offers no non-blocking `fopen()`/`O_NONBLOCK` path through PHP's stream
     * layer, and any later re-open of `$path` would re-expose the same window. This is
     * why {@see self::animatedFramesFromGif()} decodes from the bytes read HERE and
     * hands sugar-animation those bytes directly through its bytes-ingress
     * decoder (`decodeGifFramesFromBytes`): the attacker-reachable path is opened
     * exactly once on the whole GIF route, so a post-read swap cannot be re-followed
     * at all (the earlier private-temp-copy staging was the mitigation of
     * the sibling's path-only signature, and is gone). Closing the last
     * microsecond needs O_NONBLOCK at the host/loader boundary, out of scope for a
     * pure-PHP library; callers must not point `$path` at attacker-writable directories.
     *
     * @throws \InvalidArgumentException on a missing, non-regular, unreadable, or
     *                                    over-ceiling file
     */
    private static function readBoundedRegularFile(string $path): string
    {
        // Reject anything that is not a regular file BEFORE opening. `stat()` never
        // opens the object, so unlike `fopen()` it cannot block — opening a FIFO that
        // no process has on the write end parks this reader indefinitely (the byte
        // ceiling bounds size, not block time). This is the primary defence against a
        // caller pointing `$path` straight at a fifo / device / socket / directory.
        $preStat = @stat($path);
        if ($preStat === false) {
            throw new \InvalidArgumentException(Lang::t('image_source.file_not_found', ['path' => $path]));
        }
        if (($preStat['mode'] & self::STAT_TYPE_MASK) !== self::STAT_REGULAR_BIT) {
            throw new \InvalidArgumentException(Lang::t('image_source.cannot_read', ['path' => $path]));
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            // Vanished or became unreadable in the tiny window since stat().
            throw new \InvalidArgumentException(Lang::t('image_source.file_not_found', ['path' => $path]));
        }

        try {
            $stat = fstat($handle);
            if ($stat === false || (($stat['mode'] & self::STAT_TYPE_MASK) !== self::STAT_REGULAR_BIT)) {
                // Re-check on the SAME descriptor we are about to read. A swap that
                // lands between the stat() above and fopen() is the residual POSIX
                // race that no userspace check fully closes without O_NONBLOCK; this
                // re-check defeats the size-based variant (swap to /dev/zero or an
                // endless special file) before a single byte is slurped.
                throw new \InvalidArgumentException(Lang::t('image_source.cannot_read', ['path' => $path]));
            }
            if ($stat['size'] > self::MAX_BYTES) {
                throw new \InvalidArgumentException(Lang::t('image_source.file_too_large', [
                    'size' => $stat['size'],
                    'max'  => self::MAX_BYTES,
                ]));
            }

            $bytes = stream_get_contents($handle, self::MAX_BYTES + 1);
            if ($bytes === false) {
                throw new \InvalidArgumentException(Lang::t('image_source.cannot_read', ['path' => $path]));
            }
            if (strlen($bytes) > self::MAX_BYTES) {
                // The file grew past the ceiling between fstat and the read.
                throw new \InvalidArgumentException(Lang::t('image_source.file_too_large', [
                    'size' => strlen($bytes),
                    'max'  => self::MAX_BYTES,
                ]));
            }

            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Decode a GIF via sugar-animation into a validated {@see Animation}.
     *
     * @throws \InvalidArgumentException  on an unreadable header or an over-ceiling
     *                                    per-frame/aggregate pixel count
     */
    private static function animatedFramesFromGif(string $path, string $bytes, int $maxPixels): Animation
    {
        // Read the logical screen size from the ALREADY-VALIDATED bytes, not by
        // re-opening $path: a second `getimagesize($path)` / `decode($path)` would
        // re-read a file an attacker can swap in the window after the bounded read,
        // defeating the single-descriptor ingress. The GIF LSD is a
        // fixed-width LE pair at bytes 6..9; the signature was checked by the caller.
        // A GIF needs the full 13-byte header + logical-screen descriptor before ANY
        // structural walk (both walkers read byte 10), so demand 13, not 10.
        if (strlen($bytes) < 13) {
            throw new \InvalidArgumentException(Lang::t('image_source.unsupported_format', ['path' => $path]));
        }
        $dims = unpack('vwidth/vheight', substr($bytes, 6, 4));
        $w = (int) $dims['width'];
        $h = (int) $dims['height'];

        // A zero-sized logical screen decodes to nothing; refuse before any arithmetic.
        if ($w <= 0 || $h <= 0) {
            throw new \InvalidArgumentException(Lang::t('image_source.unsupported_format', ['path' => $path]));
        }

        // Per-frame ceiling on the logical-screen size, before flip allocates.
        self::guardPixelCount($w, $h, $maxPixels);

        // sugar-animation renders one cell per pixel and caps its cell grid at 100k, so
        // a GIF above ~316×316 is unloadable by it. Fail loud with a mosaic-owned,
        // translated reason instead of leaking flip's untranslated RuntimeException.
        if ($w * $h > self::FLIP_MAX_CELLS) {
            throw new \InvalidArgumentException(Lang::t('animation.gif_too_large_for_flip', [
                'width' => $w,
                'height' => $h,
                'max'   => self::FLIP_MAX_CELLS,
            ]));
        }

        // Two byte-only descriptor-offset walks (no LZW decode):
        //   • $honestOffsets — the spec-correct walk: skips the LCT AND the mandatory LZW
        //                    minimum-code-size byte. This is the container's true frame
        //                    layout (count + positions).
        //   • $flipOffsets   — a mirror of sugar-animation's OWN header walk, reproducing its
        //                    blind fixed-8-byte GCE skip, its one-byte advance on an
        //                    unknown block, and its 256-frame slice (byte-exact parity
        //                    with flip is pinned by ImageSourceGifFlipWalkParityTest).
        //
        // sugar-animation only emits trustworthy pixels when its walk lands on EXACTLY the
        // same descriptor positions a correct walk does. So the authoritative gate is
        // the ORDERED OFFSET LISTS being equal, NOT the counts: a
        // phantom descriptor forged into a GCE region can preserve the frame COUNT while
        // replacing a real frame's bytes (honest `{33,68,91}` vs flip `{33,56,91}`), and
        // a count-only reconcile would ship that phantom frame as authentic. Equality
        // refuses it cheaply, before flip runs. When the lists match, `$declared` is both
        // the honest count AND flip's materialisation count — so the aggregate budget
        // below is exact, not a bound (measured: the ceiling itself becomes the
        // limit only if the budget is the sole stop, which equality guarantees it is not).
        $honestOffsets = self::gifHonestDescriptorOffsets($bytes);
        $flipOffsets   = self::gifFlipWalkDescriptorOffsets($bytes);
        $declared      = count($honestOffsets);

        if ($honestOffsets !== $flipOffsets) {
            // Frame POSITIONS disagree → flip would decode a different (partial or
            // phantom-injected) sequence than the container describes, even when the
            // counts happen to match. The message names the honest
            // frame COUNT whose positions disagreed (not each offset, which would leak
            // raw stream layout). A legitimately >256-frame GIF also lands here: flip
            // slices at FLIP_FRAME_CAP so its list is shorter than the honest one — a
            // conservative-but-correct refusal (flip could never emit those frames).
            throw new \InvalidArgumentException(Lang::t('animation.gif_frame_layout_mismatch', [
                'expected' => count($honestOffsets),
            ]));
        }

        if ($maxPixels > 0 && $w * $h * $declared > $maxPixels) {
            throw new \InvalidArgumentException(Lang::t('animation.too_many_pixels', [
                'frames' => $declared,
                'width'  => $w,
                'height' => $h,
                'total'  => $w * $h * $declared,
                'max'    => $maxPixels,
            ]));
        }

        // flip stores one PHP array per cell — roughly 250 bytes — far heavier than a
        // packed RGBA buffer, so cap the aggregate grid at ~100 MB even for an honest
        // GIF whose packed pixel count sits under {@see self::MAX_PIXELS}. This is a
        // hard ceiling, not a tuning knob: measurement showed flip materialises
        // ~1.5 GB / 20 s on a legitimately-structured 60-frame 316×316 GIF (60 × 99,856
        // cells = 5.99 M) that a 6 M budget waved through, so the budget must sit well
        // under the point where the cell arrays themselves exhaust memory.
        if ($w * $h * $declared > self::FLIP_MAX_TOTAL_CELLS) {
            throw new \InvalidArgumentException(Lang::t('animation.gif_too_many_cells', [
                'frames' => $declared,
                'width'  => $w,
                'height' => $h,
                'max'    => self::FLIP_MAX_TOTAL_CELLS,
            ]));
        }

        // Hand flip the bytes we already validated and bounded: the
        // sibling decoder has no path to re-open, so a post-read swap of the
        // original path cannot be re-followed — the single-descriptor ingress
        // above is the only open of `$path` this route performs, and the earlier
        // temp-copy staging this call replaces was only ever a mitigation of
        // flip's missing bytes-ingress, not a property of the format.
        $flipFrames = self::decodeGifFramesFromBytes($bytes, $w, $h);

        // Defence in depth: the offset lists agreed, so flip's per-frame materialisation
        // must equal the honest count. Never return an animation whose frame count
        // contradicts the container.
        if ($declared !== count($flipFrames)) {
            throw new \InvalidArgumentException(Lang::t('animation.gif_frame_count_mismatch', [
                'expected' => $declared,
                'got'      => count($flipFrames),
            ]));
        }

        $frames  = [];
        $delays  = [];
        foreach ($flipFrames as $frame) {
            $frames[] = self::gifFrameToImageSource($frame, $maxPixels);
            // flip carries the GCE delay in centiseconds; Animation speaks ms.
            $delays[] = $frame->delay * 10;
        }

        return new Animation($frames, $delays);
    }

    /**
     * The byte offsets of every image-descriptor block in a GIF, found by walking the
     * container structure (extension/data sub-blocks) WITHOUT decoding LZW. This is the
     * spec-correct walk: it skips the local colour table AND the mandatory LZW
     * minimum-code-size byte before following the image-data sub-blocks, and — unlike the
     * sibling header walk — follows a GCE by its declared sub-block length and throws on
     * an unknown block. The offsets (not just the count) let the
     * loader reconcile frame POSITIONS against sugar-animation's walk, so a phantom
     * descriptor that happens to preserve the frame count cannot masquerade as a valid
     * frame (worked example: `{33,68,91}` vs flip's `{33,56,91}`).
     *
     * @return list<int>
     *
     * @throws \InvalidArgumentException on a structurally corrupt container
     */
    private static function gifHonestDescriptorOffsets(string $bytes): array
    {
        $len = strlen($bytes);
        // A stream shorter than the 13-byte header + LSD carries no descriptor to
        // record; short-circuit before reading byte 10 (matches the flip-walk clone's
        // own len<13 guard, so neither walker can emit a raw out-of-range warning).
        if ($len < 13) {
            return [];
        }
        $i = 13; // past header (6) + logical screen descriptor (7)
        $gct = ord($bytes[10]);
        if (($gct & 0x80) !== 0) {
            $i += 3 * (2 << ($gct & 0x07)); // global colour table
        }

        $offsets = [];
        while ($i < $len) {
            $block = ord($bytes[$i]);
            if ($block === 0x3B) {
                break; // trailer
            }
            if ($block === 0x21) {
                // Extension: label byte, then length-prefixed sub-blocks to a 0 terminator.
                $i += 2;
                $i = self::skipGifSubBlocks($bytes, $i, $len);
                continue;
            }
            if ($block === 0x2C) {
                // Image descriptor: 4 shorts + packed (9 bytes) at i+1. Record the
                // DESCRIPTOR-START offset — the same coordinate the flip-walk clone
                // records — so the two ordered lists are directly comparable.
                $offsets[] = $i;
                if ($i + 10 > $len) {
                    throw new \InvalidArgumentException(Lang::t('image_source.unsupported_format', ['path' => 'GIF']));
                }
                $packed = ord($bytes[$i + 9]);
                $j = $i + 10;
                if (($packed & 0x80) !== 0) {
                    $j += 3 * (2 << ($packed & 0x07)); // local colour table
                }
                ++$j; // LZW minimum code size
                $j = self::skipGifSubBlocks($bytes, $j, $len);
                $i = $j;
                if (count($offsets) > Animation::MAX_FRAMES) {
                    throw new \InvalidArgumentException(Lang::t('animation.too_many_frames', [
                        'max'   => Animation::MAX_FRAMES,
                        'count' => count($offsets),
                    ]));
                }
                continue;
            }
            // Unknown block type — cannot trust the rest of the stream.
            throw new \InvalidArgumentException(Lang::t('image_source.unsupported_format', ['path' => 'GIF']));
        }

        return $offsets;
    }

    /**
     * Advance past a run of length-prefixed GIF sub-blocks terminated by a 0 byte.
     */
    private static function skipGifSubBlocks(string $bytes, int $i, int $len): int
    {
        while ($i < $len) {
            $sub = ord($bytes[$i]);
            ++$i;
            if ($sub === 0) {
                return $i;
            }
            $i += $sub;
        }

        return $i;
    }

    /**
     * The exact image-descriptor byte offsets sugar-animation's header walk lands on — a
     * byte-only clone of `SugarCraft\Animation\Decoder::parseHeader()` as of flip's walk
     * resync (`2d5117e1e`). Since that fix flip skips image data correctly (LCT sized
     * from the descriptor's packed byte, then the LZW minimum-code-size byte, then the
     * sub-blocks), and it throws on a global colour table or an image descriptor that
     * runs past EOF. The quirks that remain — and that this clone must reproduce — are:
     * a Graphics Control Extension is skipped by a BLIND fixed 8 bytes whatever its
     * declared sub-block length, an unrecognised block byte advances one byte instead
     * of failing, a sub-block length overrunning EOF ends the walk, and frameInfos are
     * sliced to {@see self::FLIP_FRAME_CAP}.
     *
     * Load-bearing role: the ORDERED OFFSET LIST is reconciled against the
     * honest {@see self::gifHonestDescriptorOffsets()}. sugar-animation only emits trustworthy
     * pixels when its walk lands on exactly the same descriptor positions a spec-correct
     * walk does. A phantom descriptor that preserves the frame COUNT while shifting a
     * POSITION (honest `{33,68,91}` vs flip `{33,56,91}`, reachable
     * through the blind GCE skip) makes the lists differ, so the animation is refused —
     * BEFORE flip runs — instead of emitting the phantom frame as if authentic. Once the
     * two lists are equal, flip's frame count necessarily equals the honest count, so the
     * aggregate cost budget computed downstream from that count is EXACT, not merely an
     * upper bound.
     *
     * Keep the walk byte-exact with the sibling: a clone that drifts from flip makes the
     * gate refuse valid GIFs (an earlier revision kept flip's pre-resync `+10` image-data
     * skip and rejected every real encoder's 255-byte sub-block output) or, worse, accept
     * a layout flip actually walks differently. `ImageSourceGifFlipWalkParityTest` pins
     * this clone against flip's real decode output.
     *
     * @return list<int>
     *
     * @throws \InvalidArgumentException where flip's own walk throws (a colour table or
     *                                   image descriptor truncated by EOF)
     */
    private static function gifFlipWalkDescriptorOffsets(string $bytes): array
    {
        $len = strlen($bytes);
        $offsets = [];
        if ($len < 13) {
            return $offsets;
        }

        $packed = ord($bytes[10]);
        $gctBytes = ($packed & 0x80) !== 0 ? 3 * (1 << (($packed & 0x07) + 1)) : 0;
        if ($gctBytes > 0 && 13 + $gctBytes > $len) {
            // flip: `decoder.truncated` on a GCT reaching past EOF.
            throw new \InvalidArgumentException(Lang::t('image_source.unsupported_format', ['path' => 'GIF']));
        }
        $i = 13 + $gctBytes;

        while ($i < $len) {
            $blockType = ord($bytes[$i]);
            if ($blockType === 0x3B) {
                break; // trailer
            }
            if ($blockType === 0x21) {
                $label = $i + 1 < $len ? ord($bytes[$i + 1]) : 0;
                if ($label === 0xF9) {
                    $i += 8; // flip treats a GCE as a fixed 8-byte block
                } else {
                    $i = self::flipSkipSubBlocks($bytes, $i + 2, $len);
                }
                continue;
            }
            if ($blockType === 0x2C) {
                if ($i + 10 > $len) {
                    // flip: `decoder.truncated` on a descriptor cut short by EOF.
                    throw new \InvalidArgumentException(Lang::t('image_source.unsupported_format', ['path' => 'GIF']));
                }
                $offsets[] = $i;
                $descPacked = ord($bytes[$i + 9]);
                $lctBytes = ($descPacked & 0x80) !== 0 ? 3 * (1 << (($descPacked & 0x07) + 1)) : 0;
                // Image data: past the LCT and the LZW minimum-code-size byte.
                $i = self::flipSkipSubBlocks($bytes, $i + 11 + $lctBytes, $len);
                if (count($offsets) >= self::FLIP_FRAME_CAP) {
                    break; // flip slices frameInfos to FLIP_FRAME_CAP
                }
                continue;
            }
            ++$i; // flip advances one byte on an unexpected block type
        }

        return $offsets;
    }

    /**
     * sugar-animation's sub-block walk: read a length byte, stop on 0 or on a length that
     * would run past the end. Returns the offset of the byte after the last block.
     */
    private static function flipSkipSubBlocks(string $bytes, int $j, int $len): int
    {
        while ($j < $len) {
            $subLen = ord($bytes[$j]);
            ++$j;
            if ($subLen === 0) {
                break;
            }
            if ($j + $subLen > $len) {
                break;
            }
            $j += $subLen;
        }

        return $j;
    }

    /**
     * Drive sugar-animation's decoder over the ALREADY-VALIDATED bytes — the
     * Bytes-ingress twin of its path decode — under a temporary error
     * handler so a corrupt GIF (which trips GD/`imagecreatefromstring`
     * warnings inside the sibling) and any foreign exception surface as one
     * clean, translated fail-fast rather than warning text sprayed across a
     * terminal or an untranslated RuntimeException.
     *
     * There is deliberately NO path parameter: this method structurally cannot
     * re-open anything. The previous route staged the bytes into a private
     * 0600 temp file because `Decoder::decode()` spoke only path-ingress
     * — a mitigation of the cross-open TOCTOU that sugar-animation's
     * `Decoder::decodeBytes()` removes at the root: the sibling now decodes
     * the exact string this loader read once through the bounded descriptor,
     * and no second open of any name happens anywhere on the GIF route.
     *
     * Frames are requested with `$withCanvasRgba` so {@see self::gifFrameToImageSource()}
     * consumes the lossless packed pixels instead of re-walking the cell grid.
     *
     * @return list<AnimationFrame>
     */
    private static function decodeGifFramesFromBytes(string $bytes, int $w, int $h): array
    {
        $handler = static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        };

        set_error_handler($handler);
        try {
            /** @var list<AnimationFrame> $frames */
            $frames = iterator_to_array(AnimationDecoder::decodeBytes($bytes, $w, $h, true), preserve_keys: false);

            return $frames;
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(Lang::t('animation.gif_decode_failed', [
                'reason' => $e->getMessage(),
            ]));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Convert one sugar-animation frame to an RGBA PNG-backed {@see ImageSource}.
     *
     * The frame's packed pre-downsample canvas ({@see AnimationFrame::rgbaBytes()},
     * sized by its own `->rgbaWidth`/`->rgbaHeight` props) rides straight into `fromRgb()` —
     * the cell-grid re-walk that used to rebuild these bytes triple-traversed the
     * pixel data (canvas → cell arrays → string) and made the sibling's 100k-cell
     * budget this loader's ceiling for no added fidelity at the 1:1 grid this call
     * asks for. Null-cell transparency and alpha 255/opaque encode identically in
     * both representations (pinned by ImageSourceGifBytesIngressTest).
     */
    private static function gifFrameToImageSource(AnimationFrame $frame, int $maxPixels): self
    {
        return self::fromRgb($frame->rgbaBytes(), $frame->rgbaWidth, $frame->rgbaHeight, true, $maxPixels);
    }

    /**
     * Decode an APNG via {@see ApngDecoder} into a validated {@see Animation}.
     */
    private static function animatedFramesFromApng(string $bytes, int $maxPixels): Animation
    {
        // ApngDecoder::decode enforces per-frame AND aggregate MAX_PIXELS, and the
        // PngPixels::MAX_RAW_BYTES ceiling on the RGBA it keeps, from the cheap
        // headers before inflating any pixel data.
        $decoded = ApngDecoder::decode($bytes, $maxPixels);

        $frames = [];
        $delays = [];
        foreach ($decoded as $frame) {
            $frames[] = self::fromRgb($frame['rgba'], $frame['width'], $frame['height'], true, $maxPixels);
            $delays[] = $frame['delayMs'];
        }

        return new Animation($frames, $delays);
    }

    /**
     * Load from a remote URL synchronously.
     *
     * Fetches the bytes with PHP stream wrappers (`file_get_contents`), so
     * any scheme PHP supports works — `http`, `https`, `file`, `data`.
     * Redirects are followed. This blocks the calling thread; for the
     * event loop use {@see ImageSource::fromUrlAsync()} instead.
     *
     * Security (scheme): the initial scheme is validated against
     * $allowedSchemes, and every redirect hop is re-validated against the SAME
     * list (redirects are followed manually with `max_redirects: 0`), so a 3xx
     * to `file://`, `gopher://`, or another disallowed scheme cannot smuggle
     * past the allow-list.
     *
     * Security (host / SSRF): for http(s) each hop's host — the initial URL
     * AND every redirect target — is resolved to its A/AAAA addresses and
     * rejected BEFORE the fetch if ANY resolved IP is private, loopback,
     * link-local, or reserved (RFC-1918, `127.0.0.0/8`, `169.254.0.0/16` incl.
     * the `169.254.169.254` cloud-metadata IP, `::1`, `fc00::/7`, `fe80::/10`,
     * CGNAT `100.64.0.0/10`, …). Checking ALL resolved addresses defeats the
     * static multi-record DNS-rebinding case; it does NOT pin the connection —
     * the fetch re-resolves the name afterwards, so a TTL-0 round-robin zone
     * answering public at check time and private at connect time is a
     * disclosed TOCTOU residual (see the KNOWN RESIDUAL block on
     * {@see self::guardHostNotPrivate()}). Deployments that legitimately need
     * a specific internal host pass it in $allowedHosts to bypass the
     * deny-list for that host only.
     *
     * Loop residents (finding 105): this is a SYNCHRONOUS fetch — the stream
     * read blocks the process, so a caller already running on a ReactPHP (or
     * any) event loop must not call it there; use the non-blocking sibling
     * {@see self::fromUrlAsync()}, which fetches the same contract on the
     * loop instead of freezing it.
     *
     * Redirect credentials (finding 101): Authorization, Proxy-Authorization
     * and Cookie ride only hops that stay on the same authority; a redirect
     * that changes scheme, host, or port sheds them (RFC 9110 §15.5.3) while
     * every other header — order and casing included — carries on.
     *
     * @param string $url     Absolute URL (http/https/file/data).
     * @param array<string,string>|list<string> $headers  Optional request
     *               headers, either associative ('Authorization' => 'Bearer x')
     *               or pre-formatted lines ('Authorization: Bearer x').
     * @param array<string>|null $allowedSchemes  Enforced on the initial URL
     *               AND on every redirect target; null opts out of validation.
     * @param int $maxPixels  Decompression-bomb ceiling; see {@see self::MAX_PIXELS}.
     * @param array<string>|null $allowedHosts  Hosts permitted to bypass the
     *               private/reserved-IP deny-list (opt-in seam for trusted
     *               internal endpoints), matched case-insensitively on every
     *               hop. null (default) allow-lists nothing, so every private
     *               host is blocked.
     * @throws \InvalidArgumentException  if the URL cannot be fetched, a header
     *                                    contains CR/LF, a redirect targets a
     *                                    disallowed scheme, the host resolves to
     *                                    a private/reserved IP, or the payload is
     *                                    not a supported image
     * @throws \RuntimeException          if ext-gd is not available
     */
    public static function fromUrl(
        string $url,
        ?array $headers = null,
        ?array $allowedSchemes = ['http', 'https'],
        int $maxPixels = self::MAX_PIXELS,
        ?array $allowedHosts = null,
    ): self {
        self::validateUrlScheme($url, $allowedSchemes);
        return self::fromString(
            self::fetchUrlSync($url, $headers, $allowedSchemes, $allowedHosts),
            $maxPixels,
        );
    }

    /**
     * @param array<string>|null $allowedSchemes  null skips validation (opt-in to insecure)
     * @throws \InvalidArgumentException  if scheme is not in the allowed list
     */
    private static function validateUrlScheme(string $url, ?array $allowedSchemes): void
    {
        if ($allowedSchemes === null) {
            return;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            throw new \InvalidArgumentException(
                Lang::t('image_source.url_invalid_scheme', ['scheme' => 'unknown', 'allowed' => implode(', ', $allowedSchemes)])
            );
        }
        if (!self::schemeIsAllowed($scheme, $allowedSchemes)) {
            throw new \InvalidArgumentException(
                Lang::t('image_source.url_invalid_scheme', ['scheme' => $scheme, 'allowed' => implode(', ', $allowedSchemes)])
            );
        }
    }

    /**
     * Cloud/link-local metadata endpoints that must never be reachable via a
     * fetched URL — an SSRF here leaks IAM credentials. Rejected explicitly in
     * addition to the range checks, since some PHP builds classify these
     * inconsistently under FILTER_FLAG_NO_RES_RANGE.
     */
    private const METADATA_IPS = ['169.254.169.254', 'fd00:ec2::254'];

    /**
     * Test-only override for host → IP resolution.
     *
     * Lets the SSRF / DNS-rebinding guards be exercised deterministically
     * without real DNS. Production code leaves this null and resolves via
     * dns_get_record()/gethostbyname(). Receives the bracket-stripped,
     * lower-cased host and returns a list of IP strings.
     *
     * @var (callable(string): list<string>)|null
     * @internal
     */
    private static $hostResolver = null;

    /**
     * @internal Test seam ONLY — override host resolution so SSRF guards can be
     *           verified without touching the network. Pass null to restore
     *           real DNS resolution. Never call from production code.
     */
    public static function overrideHostResolver(?callable $resolver): void
    {
        self::$hostResolver = $resolver;
    }

    /**
     * Reject a URL whose host resolves to a private, loopback, link-local, or
     * reserved IP (SSRF / cloud-metadata defense).
     *
     * Only http(s) URLs carry a remote host worth guarding; other schemes
     * (file://, data://) are governed by the scheme allow-list. The host is
     * resolved to ALL of its A/AAAA addresses and rejected if ANY is
     * non-public — this defeats the static multi-record DNS-rebinding case
     * where a public name resolves to `169.254.169.254` or an RFC-1918
     * address. A host named in $allowedHosts bypasses the check: the opt-in
     * seam for deployments that must reach a specific internal host.
     *
     * KNOWN RESIDUAL — check-time guard, connect-time TOCTOU (decision:
     * DISCLOSE, do not pin). This resolves and judges the
     * name, then the caller fetches the NAME again, so a TTL-0 round-robin
     * zone can answer public here and private at connect time. Closing it
     * means pinning the connection to a validated IP: for the sync path a
     * URL→IP rewrite plus Host header and `ssl.peer_name` per scheme/port/
     * IPv6 edge case, for the async path surgery on a possibly caller-
     * injected Browser. Both were judged invasive for a pre-1.0 port and
     * declined; deployments needing a connect-time guarantee must front the
     * fetch with a proxy or name a trusted gateway in $allowedHosts. The
     * fail-closed below (unresolvable host) shows the rebinding CATEGORY is
     * understood — only this re-resolution window stays open. Declared
     * boundary pinned in tests/ImageSourceSsrfTest.php's class docblock.
     *
     * @param array<string>|null $allowedHosts  Hosts permitted to bypass the
     *              private-IP deny-list; matched case-insensitively against the
     *              URL host. null allow-lists nothing.
     * @throws \InvalidArgumentException  if the host resolves to a blocked
     *              address or cannot be resolved at all
     */
    private static function guardHostNotPrivate(string $url, ?array $allowedHosts): void
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            return;
        }
        $scheme = strtolower($scheme);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            // http(s) with no host is malformed; let the fetch surface it.
            return;
        }

        $host = self::normalizeHost($host);

        if ($allowedHosts !== null) {
            foreach ($allowedHosts as $allowed) {
                if (strcasecmp($host, self::normalizeHost($allowed)) === 0) {
                    return;
                }
            }
        }

        $ips = self::resolveHost($host);
        if ($ips === []) {
            // Fail closed: a host we cannot resolve might rebind to an internal
            // address between this check and the fetch.
            throw new \InvalidArgumentException(
                Lang::t('image_source.url_host_unresolved', ['host' => $host]),
            );
        }

        foreach ($ips as $ip) {
            if (self::isPrivateOrReservedIp($ip)) {
                throw new \InvalidArgumentException(
                    Lang::t('image_source.url_host_blocked', ['host' => $host, 'ip' => $ip]),
                );
            }
        }
    }

    /** Strip IPv6 brackets and lower-case a host for comparison/resolution. */
    private static function normalizeHost(string $host): string
    {
        $host = trim($host);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        return strtolower($host);
    }

    /**
     * Resolve a host to its list of IP addresses (both IPv4 and IPv6).
     *
     * A literal IP resolves to itself. A hostname is looked up via
     * dns_get_record() for A and AAAA records, falling back to gethostbyname()
     * for IPv4. The {@see self::$hostResolver} test seam, when set,
     * short-circuits the DNS calls.
     *
     * @return list<string>
     */
    private static function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        if (self::$hostResolver !== null) {
            return array_values(array_unique((self::$hostResolver)($host)));
        }

        $ips = [];

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (isset($rec['ip'])) {
                    $ips[] = $rec['ip'];
                } elseif (isset($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $v4 = gethostbyname($host); // returns the input unchanged on failure
            if ($v4 !== $host && filter_var($v4, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $v4;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Whether an IP is private, loopback, link-local, or otherwise reserved
     * (i.e. NOT a routable public address) and therefore an SSRF risk.
     *
     * Combines explicit range checks (so the security-critical ranges are
     * covered regardless of PHP-version quirks in FILTER_FLAG_NO_RES_RANGE,
     * and CGNAT `100.64.0.0/10` which that flag misses) with a final
     * filter_var() catch-all. Embedded-IPv4 families — IPv4-mapped
     * `::ffff:a.b.c.d`, NAT64 `64:ff9b::/96`, 6to4 `2002::/16` and Teredo
     * `2001::/32` — are unwrapped and re-checked (finding 102; see
     * {@see self::embeddedV4Candidates()}) so none can smuggle a private
     * IPv4 past the guard behind a public-looking v6 shell.
     */
    private static function isPrivateOrReservedIp(string $ip): bool
    {
        if (in_array($ip, self::METADATA_IPS, true)) {
            return true;
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true; // unparseable → treat as unsafe
        }

        if (strlen($packed) === 4) {
            $b = array_values(unpack('C4', $packed));

            // 0.0.0.0/8, 10/8, loopback 127/8, link-local 169.254/16,
            // 172.16/12, 192.168/16, CGNAT 100.64/10, reserved 240/4+broadcast.
            $blockedV4 = ($b[0] === 0)
                || ($b[0] === 10)
                || ($b[0] === 127)
                || ($b[0] === 169 && $b[1] === 254)
                || ($b[0] === 172 && $b[1] >= 16 && $b[1] <= 31)
                || ($b[0] === 192 && $b[1] === 168)
                || ($b[0] === 100 && $b[1] >= 64 && $b[1] <= 127)
                || ($b[0] >= 240);
            if ($blockedV4) {
                return true;
            }
        }

        if (strlen($packed) === 16) {
            // :: unspecified and ::1 loopback.
            if ($packed === str_repeat("\0", 16) || $packed === str_repeat("\0", 15) . "\1") {
                return true;
            }

            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            // fc00::/7 unique-local (top 7 bits 1111110) and fe80::/10
            // link-local (top 10 bits 1111111010).
            if (($b0 & 0xFE) === 0xFC || ($b0 === 0xFE && ($b1 & 0xC0) === 0x80)) {
                return true;
            }

            // Embedded-IPv4 families: an address that a translator or
            // 6to4 router resolves down to a v4 is refused when THAT v4
            // is private — the loopback spelled ::ffff:7f00:1 is just
            // one of the spellings (finding 102). Each candidate below
            // re-runs the full battery.
            foreach (self::embeddedV4Candidates($packed) as $inner) {
                if (self::isPrivateOrReservedIp($inner)) {
                    return true;
                }
            }
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false;
    }

    /**
     * Dotted-IPv4 candidates smuggled inside a packed IPv6 address, per
     * the four families whose translators route on them (finding 102):
     * IPv4-mapped `::ffff:a.b.c.d` (bytes 12-15), NAT64 well-known
     * `64:ff9b::/96` (bytes 12-15), 6to4 `2002::/16` (bytes 2-5 — the
     * embedded address is part of the prefix itself) and Teredo
     * `2001::/32` (bytes 12-15, checked BOTH raw and RFC 4364-decoded:
     * the RFC obfuscates the client field as `server ^ ~client`, a real
     * attacker spells it that way, while the raw leg models the naive
     * `2001::7f00:1` text). No other /prefix is unwrapped: a v6 address
     * from an unrelated range carries no routing promise this guard has
     * to honour, and `::`/`::1`/ULA/link-local keep their existing
     * verdicts untouched.
     *
     * @return list<string> dotted quads to re-check
     */
    private static function embeddedV4Candidates(string $packed): array
    {
        $out = [];

        // ::ffff:a.b.c.d — leading zeros + the ffff marker.
        if (str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xFF\xFF")) {
            $out[] = substr($packed, 12, 4);
        }

        // 64:ff9b::/96 — well-known NAT64 prefix (its first hextet is
        // 0x0064 on the wire), full v4 in the tail.
        if (str_starts_with($packed, "\x00\x64\xFF\x9B") && substr($packed, 4, 8) === str_repeat("\0", 8)) {
            $out[] = substr($packed, 12, 4);
        }

        // 2002::/16 — 6to4, embedded v4 immediately after the 2002.
        if (str_starts_with($packed, "\x20\x02")) {
            $out[] = substr($packed, 2, 4);
        }

        // 2001::/32 — Teredo: raw tail AND the one's-complement decode.
        if (str_starts_with($packed, "\x20\x01\x00\x00")) {
            $raw = substr($packed, 12, 4);
            $out[] = $raw;
            $decoded = substr($packed, 0, 4) ^ ~$raw;
            if ($decoded !== $raw) {
                $out[] = $decoded;
            }
        }

        return array_values(array_unique(array_map(
            static fn (string $b): string => inet_ntop($b) ?? '0.0.0.0',
            $out,
        )));
    }

    /**
     * Load from a remote URL asynchronously on the ReactPHP event loop.
     *
     * Resolves with a decoded {@see ImageSource}; rejects on transport error,
     * a non-2xx response, a payload that is not a supported image, or a request
     * header containing CR/LF. The GD decode runs in the success callback, so
     * the returned image is ready to render immediately.
     *
     * Requires `react/http` (a suggested dependency). When no $browser is
     * supplied and the package is not installed, the returned promise rejects
     * with a clear instruction rather than fataling.
     *
     * Security (host / SSRF): mirrors the synchronous {@see self::fromUrl()}.
     * The same manual hop walk also carries the same credential law
     * (finding 101): Authorization, Proxy-Authorization and Cookie replay to
     * next hops only while the authority is unchanged, and shed on any
     * cross-authority redirect — RFC 9110 §15.5.3, both twins.
     * `React\Http\Browser` follows 3xx redirects INTERNALLY by default, which
     * would chase a `Location` into `169.254.169.254` (cloud metadata) or an
     * RFC-1918 host WITHOUT re-checking it — the async SSRF hole left open by
     * the sync-only guard. The Browser's built-in follower is therefore
     * disabled here and redirects are followed by hand, running
     * {@see self::guardHostNotPrivate()} on the initial URL AND every redirect
     * hop (each host's full record set judged at guard time; the connect-time
     * TOCTOU residual documented on that method applies to this path too)
     * before the request goes out. A host in $allowedHosts bypasses the
     * deny-list, matching the sync path's opt-in seam.
     *
     * @param string $url     Absolute http(s) URL.
     * @param array<string,string> $headers  Optional request headers. Must be
     *               associative ('Authorization' => 'Bearer x') — unlike the
     *               synchronous {@see ImageSource::fromUrl()}, the async path
     *               hands the caller's map to Browser::get() as-is instead of
     *               flattening it into the `Name: value` lines a stream context
     *               wants. It does run the SAME typed CR/LF refusal first
     *               ({@see self::guardHeadersNoCrlf()}, finding 069), so a
     *               newline-bearing header rejects with
     *               `image_source.header_crlf` rather than react's transport
     *               error.
     * @param Browser|null $browser  Optional pre-configured ReactPHP Browser
     *               (e.g. with a shared connector/timeout); when omitted one is
     *               created on the default loop carrying the same
     *               {@see self::FETCH_TIMEOUT_SECONDS} per-request timeout as
     *               the sync path. An injected Browser keeps its own timeout —
     *               it is not rewritten. Its redirect handling is overridden
     *               regardless, so per-hop host-guarding holds.
     * @param array<string>|null $allowedHosts  Hosts permitted to bypass the
     *               private/reserved-IP deny-list, matched case-insensitively
     *               on the initial URL AND every redirect hop. null (default)
     *               allow-lists nothing, so every private host is blocked.
     * @return PromiseInterface<self>
     */
    public static function fromUrlAsync(
        string $url,
        ?array $headers = null,
        ?Browser $browser = null,
        ?array $allowedSchemes = ['http', 'https'],
        int $maxPixels = self::MAX_PIXELS,
        ?array $allowedHosts = null,
    ): PromiseInterface {
        // Validate the initial scheme synchronously (unchanged contract); the
        // recursive fetch re-validates the scheme AND host-guards every hop.
        self::validateUrlScheme($url, $allowedSchemes);

        $boundedDefault = $browser === null;
        if ($browser === null) {
            if (!class_exists(Browser::class)) {
                return reject(new \RuntimeException(Lang::t('image_source.url_http_missing')));
            }
            // Timeout parity with the sync fetch: the
            // default Browser is armed with FETCH_TIMEOUT_SECONDS. An injected
            // Browser is used exactly as the caller configured it — their
            // connector/timeout choice is theirs, only redirects are overridden.
            //
            // Transport ceiling (finding 043): the default client is also
            // armed with a response buffer of MAX_BYTES + 1 — the biggest
            // payload this class's contract can ever accept, plus the same
            // surplus discriminator byte the sync read uses. Before this, the
            // default Browser carried react's 16 MiB buffer for small replies
            // but no ceiling tied to OUR documented limit: the byte ceiling
            // only ran AFTER react had buffered the whole body, so a hostile
            // host streaming hundreds of megabytes was fully materialised in
            // memory before the refusal that could have spared it. A class
            // that refuses > MAX_BYTES must not build itself a client that
            // buffers unboundedly to reach the refusal. Injected Browsers
            // stay untouched: capping a caller-supplied client remains the
            // caller's job ("their choice is theirs" is still true — only
            // what WE construct is bounded).
            $browser = (new Browser())->withTimeout(self::FETCH_TIMEOUT_SECONDS)
                ->withResponseBuffer(self::MAX_BYTES + 1);
        }

        // Disable the Browser's built-in redirect follower: it would chase a
        // 3xx Location internally, bypassing guardHostNotPrivate() on the
        // redirect target (the async SSRF hole). We follow by hand below,
        // host-guarding each hop before it is fetched.
        $browser = $browser->withFollowRedirects(false);

        return self::fetchUrlAsyncGuarded(
            $browser,
            $url,
            $headers,
            $allowedSchemes,
            $allowedHosts,
            $maxPixels,
            0,
            $boundedDefault,
        );
    }

    /**
     * Recursively fetch $url on the event loop, host-guarding every hop and
     * following redirects by hand — the async mirror of {@see self::fetchUrlSync()}.
     *
     * The caller has disabled the Browser's internal redirect follower, so a
     * 3xx resolves here with its `Location` intact: each hop re-validates the
     * scheme, runs the private/reserved-IP deny-list on the resolved host, and
     * only then follows — up to {@see self::MAX_REDIRECTS} hops. A pre-flight
     * guard failure rejects the returned promise rather than throwing.
     *
     * @param array<string,string>|null $headers
     * @param array<string>|null $allowedSchemes  Re-validated on every hop.
     * @param array<string>|null $allowedHosts    Bypass the deny-list for these
     *                                    hosts; re-checked on every hop.
     * @param bool $boundedDefault  True when the caller passed no Browser and
     *                                    fromUrlAsync() constructed the bounded
     *                                    default (transport ceiling + its typed
     *                                    translation); an injected Browser keeps
     *                                    the caller's own buffering contract.
     * @return PromiseInterface<self>
     */
    private static function fetchUrlAsyncGuarded(
        Browser $browser,
        string $url,
        ?array $headers,
        ?array $allowedSchemes,
        ?array $allowedHosts,
        int $maxPixels,
        int $hop,
        bool $boundedDefault = false,
    ): PromiseInterface {
        // SSRF / cloud-metadata guard BEFORE the request goes out — on the
        // initial URL AND every redirect target — so an http://169.254.169.254/
        // hop is refused, not requested. Fail closed as a rejected promise.
        try {
            self::validateUrlScheme($url, $allowedSchemes);
            self::guardHostNotPrivate($url, $allowedHosts);
            self::guardHeadersNoCrlf($headers);
        } catch (\Throwable $e) {
            return reject($e);
        }

        return $browser->get($url, $headers ?? [])->then(
            static function ($response) use ($browser, $url, $headers, $allowedSchemes, $allowedHosts, $maxPixels, $hop, $boundedDefault): mixed {
                $status = $response->getStatusCode();

                if ($status >= 300 && $status < 400) {
                    if ($hop >= self::MAX_REDIRECTS) {
                        throw new \InvalidArgumentException(
                            Lang::t('image_source.too_many_redirects', ['url' => self::redactUrl($url)]),
                        );
                    }
                    $location = $response->getHeaderLine('Location');
                    if ($location === '') {
                        throw new \InvalidArgumentException(
                            Lang::t('image_source.redirect_no_location', ['url' => self::redactUrl($url)]),
                        );
                    }
                    $next = self::resolveRedirectUrl($url, $location);

                    // Recurse — the next hop re-guards scheme + host before it
                    // is fetched, and sheds the caller's origin-scoped
                    // credentials if the authority changed (RFC 9110 §15.5.3,
                    // the same law fetchUrlSync() applies per hop). Returning
                    // a promise chains it into this one.
                    return self::fetchUrlAsyncGuarded(
                        $browser,
                        $next,
                        self::stripCredentialsForHop($headers, $url, $next),
                        $allowedSchemes,
                        $allowedHosts,
                        $maxPixels,
                        $hop + 1,
                        $boundedDefault,
                    );
                }

                // The default Browser rejects 4xx/5xx itself, but a caller may
                // inject one with withRejectErrorResponse(false); guard the
                // status here so the "rejects on non-2xx" contract always holds
                // rather than feeding an error page to the GD decoder.
                if ($status < 200 || $status >= 300) {
                    throw new \RuntimeException(
                        Lang::t('image_source.url_bad_status', ['status' => $status]),
                    );
                }

                // Same byte ceiling as the sync route. For the DEFAULT client
                // this is now the second net, not the only one: the transport
                // ceiling armed at construction stops an over-size body from
                // being buffered at all (rejected below, translated to the same
                // typed refusal). For a caller-INJECTED Browser the honest limit
                // still stands — react buffers whatever that client delivers
                // before we see it, so this guard bounds what the lib ACCEPTS
                // (and what ever reaches GD), not what the socket delivered;
                // capping a caller-supplied client remains the caller's job,
                // since this class must not rebuild one.
                return self::fromString(
                    self::guardFetchedBytes((string) $response->getBody(), $url),
                    $maxPixels,
                );
            },
            // Transport-ceiling trip for the default client (finding 043):
            // react's Transaction rejects with an OverflowException when the
            // advertised Content-Length (before any body bytes move) or the
            // growing buffer (at maximumSize + 1 bytes, mid-stream) passes the
            // ceiling we armed — keep the documented failure story identical to
            // every other over-size route: a typed url_too_large
            // InvalidArgumentException naming OUR limit, not a vendor
            // exception class leaking. Guarded on $boundedDefault so a caller
            // who configured their own buffer size keeps THEIR error, whatever
            // it is. The mid-stream leg also proves the ceiling pre-empts
            // materialisation: the buffer is cleared and the stream closed at
            // the cap, so a gigabyte of hostile bytes never lands in memory.
            static function (\Throwable $e) use ($url, $boundedDefault): never {
                if (
                    $boundedDefault
                    && $e instanceof \OverflowException
                    && preg_match('#body size(?: of \d+ bytes)? exceeds maximum#', $e->getMessage()) === 1
                ) {
                    throw new \InvalidArgumentException(Lang::t('image_source.url_too_large', [
                        'url' => self::redactUrl($url),
                        'max' => self::MAX_BYTES,
                    ]));
                }

                throw $e;
            },
        );
    }

    /** Maximum redirect hops followed by {@see self::fetchUrlSync()}. */
    private const MAX_REDIRECTS = 5;

    /**
     * Default per-request fetch timeout in seconds, shared by the sync stream
     * context and the default-constructed async Browser —
     * the async path previously fell back to react's 60s default_socket_timeout
     * unless the caller injected a configured Browser).
     */
    private const FETCH_TIMEOUT_SECONDS = 30.0;

    /**
     * Fetch raw bytes from a URL synchronously via PHP stream wrappers.
     *
     * SSRF hardening: redirects are followed MANUALLY (`max_redirects: 0`) so
     * each hop's scheme is re-validated against $allowedSchemes. The native
     * `follow_location` would honour a 3xx into `file://`/`gopher://` without
     * re-checking, letting an attacker-controlled redirect escape the caller's
     * allow-list; following by hand closes that hole.
     *
     * @param array<string,string>|list<string>|null $headers
     * @param array<string>|null $allowedSchemes  Re-validated on every hop.
     * @param array<string>|null $allowedHosts    Bypass the private-IP deny-list
     *                                    for these hosts; re-checked on every hop.
     * @throws \InvalidArgumentException  if the fetch fails, a redirect targets
     *                                    a disallowed scheme, the host resolves
     *                                    to a private/reserved IP, the redirect
     *                                    chain is too long, or the response is
     *                                    empty
     */
    private static function fetchUrlSync(
        string $url,
        ?array $headers,
        ?array $allowedSchemes = null,
        ?array $allowedHosts = null,
    ): string {
        // Hop-carried header state: the caller's set rides same-authority
        // chains untouched, but every redirect recomputes the NEXT hop's
        // copy through the RFC 9110 §15.5.3 credential strip (see
        // {@see self::stripCredentialsForHop()}), so the stream context
        // below is formatted fresh per hop.
        $hopHeaders = $headers;
        $current    = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $headerLines = ($hopHeaders !== null && $hopHeaders !== []) ? self::formatHeaders($hopHeaders) : null;

            // Re-validate the scheme on every hop — the initial URL and each
            // redirect target — so a 3xx cannot smuggle a disallowed scheme in.
            self::validateUrlScheme($current, $allowedSchemes);

            // SSRF / cloud-metadata guard: resolve the host and reject any hop
            // whose host maps to a private, loopback, link-local, or reserved
            // address — on the initial URL AND every redirect target — unless
            // it is explicitly allow-listed. Runs BEFORE file_get_contents(),
            // so a 3xx to http://169.254.169.254/ is refused, not requested.
            self::guardHostNotPrivate($current, $allowedHosts);

            $http = [
                'method'          => 'GET',
                'timeout'         => self::FETCH_TIMEOUT_SECONDS,
                'follow_location' => 0,
                'max_redirects'   => 0,
                // Read 3xx/4xx bodies+headers instead of returning false, so we
                // can inspect the status line and follow redirects ourselves.
                'ignore_errors'   => true,
            ];
            if ($headerLines !== null) {
                $http['header'] = $headerLines;
            }

            $context = stream_context_create(['http' => $http]);

            error_clear_last();
            // Reset before the call: the HTTP wrapper overwrites this magic
            // local for http(s), but a non-HTTP hop (file://, data://) leaves
            // it untouched — clearing it stops a prior hop's status/headers
            // from leaking into this one.
            $http_response_header = null;
            // Hard byte ceiling on the download itself: the read stops after
            // MAX_BYTES+1 bytes, so an oversized body never lands in memory, and
            // the surplus byte is the discriminator (see guardFetchedBytes). This
            // is the same 64 MiB law fromFile() enforces, applied to the wire.
            $bytes = @file_get_contents($current, false, $context, 0, self::MAX_BYTES + 1);
            // $http_response_header is populated in local scope by the HTTP
            // wrapper; stays null for non-HTTP schemes (file://, data://).
            $responseHeaders = $http_response_header;

            if ($bytes === false) {
                $reason = error_get_last()['message'] ?? null;
                throw new \InvalidArgumentException(
                    Lang::t('image_source.url_fetch_failed', ['url' => self::redactUrl($current)])
                    // The wrapper quotes the URL it tried inside its own text,
                    // so that half is redacted too (finding 002).
                    . ($reason !== null ? ' (' . self::redactReasonText($reason) . ')' : ''),
                );
            }

            $status = $responseHeaders !== null ? self::parseHttpStatus($responseHeaders) : null;

            // Non-HTTP scheme (or a wrapper that reports no status): the bytes
            // ARE the payload.
            if ($status === null) {
                if ($bytes === '') {
                    throw new \InvalidArgumentException(
                        Lang::t('image_source.url_fetch_failed', ['url' => self::redactUrl($current)]),
                    );
                }

                return self::guardFetchedBytes($bytes, $current);
            }

            if ($status >= 300 && $status < 400) {
                $location = self::headerValue((array) $responseHeaders, 'Location');
                if ($location === null || $location === '') {
                    throw new \InvalidArgumentException(
                        Lang::t('image_source.redirect_no_location', ['url' => self::redactUrl($current)]),
                    );
                }
                $next = self::resolveRedirectUrl($current, $location);

                // The redirect target is attacker-chosen text: if it names a
                // DIFFERENT authority, the origin-scoped credential headers
                // shed there instead of riding along (see the helper's law).
                $hopHeaders = self::stripCredentialsForHop($hopHeaders, $current, $next);
                $current    = $next;
                continue;
            }

            if ($status < 200 || $status >= 300) {
                throw new \InvalidArgumentException(
                    Lang::t('image_source.url_bad_status', ['status' => $status]),
                );
            }

            if ($bytes === '') {
                throw new \InvalidArgumentException(
                    Lang::t('image_source.url_fetch_failed', ['url' => self::redactUrl($current)]),
                );
            }

            return self::guardFetchedBytes($bytes, $current);
        }

        throw new \InvalidArgumentException(
            Lang::t('image_source.too_many_redirects', ['url' => self::redactUrl($url)]),
        );
    }

    /**
     * Refuse a download that ran past the byte ceiling, and hand back the payload.
     *
     * The fetch caps each read at {@see MAX_BYTES} + 1 bytes, so a body longer
     * than the ceiling is detected by the surplus byte rather than by trusting a
     * server-supplied Content-Length (which a hostile host can under-report).
     */
    private static function guardFetchedBytes(string $bytes, string $url): string
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(
                Lang::t('image_source.url_too_large', ['url' => self::redactUrl($url), 'max' => self::MAX_BYTES]),
            );
        }

        return $bytes;
    }

    /** Longest path a redacted URL keeps in a message; the tail is dropped. */
    private const URL_PATH_DISPLAY_LIMIT = 96;

    /** Longest stream-wrapper failure text a message keeps. */
    private const REASON_DISPLAY_LIMIT = 160;

    /**
     * The display form of a URL for an exception message (finding sugar-image-002).
     *
     * WHY: a fetch failure names the URL it failed on, and that message is what
     * lands in logs, stderr and TUI transcripts. URLs legitimately carry
     * basic-auth userinfo (`https://user:token@host`), and every redirect
     * target that reaches a message is attacker-chosen text, so the verbatim
     * wire form must never be the displayed form. The host survives: it is what
     * a reader needs to diagnose the failure, and it is the shape the host-only
     * guards already use — `url_host_blocked` and `url_host_unresolved` name
     * the host, never the authority's credential half.
     *
     * Two legs: {@see self::stripUrlUserinfo()} removes the credential half, and
     * the path is then truncated at {@see self::URL_PATH_DISPLAY_LIMIT}, which
     * caps both a signed-token-bearing path and an unbounded hostile `Location`.
     * Both fetch twins route every `url` message param through here.
     */
    private static function redactUrl(string $url): string
    {
        $redacted = self::stripUrlUserinfo($url);

        $afterScheme = strpos($redacted, '://');
        $pathAt      = strpos($redacted, '/', $afterScheme === false ? 0 : $afterScheme + 3);
        $keep        = $pathAt === false ? 0 : $pathAt + self::URL_PATH_DISPLAY_LIMIT;
        if ($keep === 0 || strlen($redacted) <= $keep) {
            return $redacted;
        }

        return substr($redacted, 0, $keep) . '…';
    }

    /**
     * Strip the userinfo credential half from any URL-bearing text.
     *
     * RFC 3986 §3.2.1 forbids `/` in userinfo, so an authority ends at the
     * next slash and its credential half is everything up to the LAST `@`
     * inside it: a hostile `a@b@host` sheds both, while an `@` that sits in the
     * path (and so is not a credential) is left alone. The replace is global —
     * text quoting more than one URL has each of them stripped.
     */
    private static function stripUrlUserinfo(string $text): string
    {
        return preg_replace('#(://)[^/]*@#', '$1', $text) ?? $text;
    }

    /**
     * The stream wrapper's own failure text, made safe to display.
     *
     * PHP quotes the URL it tried inside this message, so it carries the same
     * credential risk as the `url` param — and PHP's redaction there is not
     * trusted to do the job: it spells the credential `...@` (keeping the `@`)
     * and, when the path holds an `@`, parses the authority wrongly and drops
     * the host the reader needs. So only the credential half is stripped here
     * and the whole line is bounded, since the URL being named may be an
     * attacker-chosen `Location` of any length.
     */
    private static function redactReasonText(string $reason): string
    {
        $safe = self::stripUrlUserinfo($reason);

        return strlen($safe) <= self::REASON_DISPLAY_LIMIT
            ? $safe
            : substr($safe, 0, self::REASON_DISPLAY_LIMIT) . '…';
    }

    /**
     * Origin-scoped header names that must not ride a cross-authority
     * redirect: the credential-bearing trio of RFC 9110 §15.5.3
     * (Authorization, Proxy-Authorization) and RFC 6265's stateful Cookie.
     */
    private const CREDENTIAL_HEADERS = ['authorization', 'proxy-authorization', 'cookie'];

    /**
     * The RFC 9110 §15.5.3 carry-strip, applied by BOTH fetch twins on every
     * redirect hop (finding sugar-image-101).
     *
     * A caller hands its Authorization/Cookie headers to ONE origin; the
     * redirect Location that moves the chain to another is attacker-chosen
     * text, so echoing the bearer token (or session cookie) to the new
     * authority is a credential leak the caller never authorised. Same-
     * authority hops keep replaying the headers verbatim — internal CDNs
     * redirect constantly behind one origin and the auth story there is the
     * whole point. Both accepted input shapes (associative map and
     * pre-formatted 'Name: value' lines) are shed in place; everything else
     * about the set — order, casing, the non-credential entries — rides on.
     *
     * @param array<string,string>|list<string>|null $headers
     * @return array<string,string>|list<string>|null
     */
    private static function stripCredentialsForHop(?array $headers, string $from, string $to): ?array
    {
        if ($headers === null || $headers === []) {
            return $headers;
        }

        $origin = self::authorityOf($from);
        if ($origin !== null && $origin === self::authorityOf($to)) {
            return $headers; // same authority: replay is the contract
        }

        $names = self::CREDENTIAL_HEADERS;

        if (array_is_list($headers)) {
            return array_values(array_filter(
                $headers,
                static function ($line) use ($names): bool {
                    $name = strtolower(trim(explode(':', (string) $line, 2)[0]));

                    return !in_array($name, $names, true);
                },
            ));
        }

        return array_filter(
            $headers,
            static fn ($value, $key): bool => !in_array(strtolower((string) $key), $names, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Lowercased 'scheme://host[:port]' origin tuple with the scheme's
     * DEFAULT port folded away (http:80, https:443), so semantically equal
     * authorities compare equal; IPv6 brackets are kept as written on both
     * sides of any realistic comparison. Null for URLs without a host part
     * (file://, data://) — a hop involving such a leg is never "the same
     * authority", so credentials shed, which is the safe direction.
     */
    private static function authorityOf(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host   = strtolower($parts['host']);
        $port   = isset($parts['port']) ? (int) $parts['port'] : null;

        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme . '://' . $host . ($port === null ? '' : ':' . $port);
    }

    /**
     * Extract the numeric HTTP status from a raw response-header list.
     *
     * @param list<string> $headers  The $http_response_header value.
     * @return int|null  The last status line's code, or null if none present.
     */
    private static function parseHttpStatus(array $headers): ?int
    {
        $status = null;
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return $status;
    }

    /**
     * Case-insensitively read the last value of a header from a raw list.
     *
     * @param list<string> $headers
     */
    private static function headerValue(array $headers, string $name): ?string
    {
        $needle = strtolower($name) . ':';
        $value  = null;
        foreach ($headers as $line) {
            if (str_starts_with(strtolower($line), $needle)) {
                $value = trim(substr($line, strlen($needle)));
            }
        }

        return $value;
    }

    /**
     * Resolve a (possibly relative) redirect Location against the base URL.
     *
     * Handles absolute URLs, scheme-relative (`//host/…`), absolute paths
     * (`/…`), and document-relative paths so the resolved target can be
     * scheme-re-validated before the next hop.
     */
    private static function resolveRedirectUrl(string $base, string $location): string
    {
        $location = trim($location);

        // Absolute URL carrying its own scheme.
        if (parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        $parts = parse_url($base);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return $location;
        }
        $origin = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');

        // Scheme-relative: //host/path
        if (str_starts_with($location, '//')) {
            return $parts['scheme'] . ':' . $location;
        }
        // Absolute path.
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        // Document-relative path.
        $path = $parts['path'] ?? '/';
        $slash = strrpos($path, '/');
        $dir = $slash === false ? '/' : substr($path, 0, $slash + 1);

        return $origin . $dir . $location;
    }

    /**
     * Normalise headers into the `Name: value` line list a stream context wants.
     *
     * Accepts an associative map ('Authorization' => 'Bearer x') or an already
     * formatted list ('Authorization: Bearer x'); both round-trip correctly.
     *
     * @param array<string,string>|list<string> $headers
     * @return list<string>
     * @throws \InvalidArgumentException  if a header contains CR or LF (request
     *                                    splitting / header injection)
     */
    private static function formatHeaders(array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $line = is_int($name) ? (string) $value : $name . ': ' . $value;
            if (preg_match('/[\r\n]/', $line) === 1) {
                throw new \InvalidArgumentException(Lang::t('image_source.header_crlf'));
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Run the async caller's header set through the sync path's typed CR/LF
     * refusal (finding sugar-image-069) — error-contract parity, same
     * `image_source.header_crlf` lang key, both twins.
     *
     * A CR or LF in a header name or value is request splitting: it lets the
     * caller (or a value the caller took from hostile input) append header
     * lines to the wire request. `fetchUrlSync()` has always refused it here;
     * the async path used to forward the caller's array verbatim and lean on
     * react's own newline-count check in `Io/ClientRequestStream`. That vendor
     * guard fails closed today, but it is internal to react — one refactor from
     * silently weakening — and its error contract is a transport rejection
     * reading `Unable to send request with invalid request headers`, not the
     * lib's typed refusal.
     *
     * The verdict is the whole point of calling {@see self::formatHeaders()}
     * rather than copying its body: the two twins cannot drift. The line list
     * it builds is deliberately discarded, because `Browser::get()` takes a
     * header MAP — handing it the formatted `Name: value` lines would send a
     * header literally named `0`. The caller's own array still rides to react
     * unchanged.
     *
     * @param array<string,string>|list<string>|null $headers
     * @throws \InvalidArgumentException  if a header contains CR or LF
     */
    private static function guardHeadersNoCrlf(?array $headers): void
    {
        if ($headers === null || $headers === []) {
            return;
        }

        self::formatHeaders($headers);
    }

    /**
     * Aspect ratio as a float (width / height).
     *
     * Every ImageSource is constructed through the positive-dimension door, so
     * the denominator is never zero and the quotient is always finite — the
     * old `$height === 0 ? 1.0` arm was unreachable and is gone (its guard
     * `:127`/`:606` predate it and still make it so).
     */
    public function aspectRatio(): float
    {
        return $this->width / $this->height;
    }

    /**
     * Return a new ImageSource cropped to the given pixel region.
     * The crop region must be fully within the source image bounds.
     *
     * @param int $x  Left offset in pixels
     * @param int $y  Top offset in pixels
     * @param int $w  Crop width in pixels
     * @param int $h  Crop height in pixels
     * @throws \InvalidArgumentException  if crop region is outside image bounds
     */
    public function crop(int $x, int $y, int $w, int $h): self
    {
        if ($x < 0 || $y < 0 || $w <= 0 || $h <= 0
            || $x + $w > $this->width || $y + $h > $this->height
        ) {
            throw new \InvalidArgumentException(
                "Crop region [$x,$y {$w}×{$h}] is outside image bounds "
                . "{$this->width}×{$this->height}"
            );
        }

        // Read-only use of the shared decode: imagecrop() returns a new image,
        // so the cached handle is never destroyed here (rank 71, decode once).
        $src = DecodedImageCache::gd($this);

        $cropped = imagecrop($src, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
        if ($cropped === false) {
            throw new \RuntimeException(Lang::t('image_source.crop_failed'));
        }

        try {
            return $this->fromGd($cropped, $this->reencodeFormat(), $this->maxPixels);
        } finally {
            imagedestroy($cropped);
        }
    }

    /**
     * Return a new ImageSource resized to the given pixel dimensions
     * using bicubic (high-quality) resampling.
     *
     * @param int $w  Target width in pixels (must be > 0)
     * @param int $h  Target height in pixels (must be > 0)
     * @throws \InvalidArgumentException  if dimensions are not positive, or w × h
     *                                    exceeds the carried maxPixels ceiling
     */
    public function resize(int $w, int $h): self
    {
        if ($w <= 0 || $h <= 0) {
            throw new \InvalidArgumentException("Resize dimensions must be positive, got {$w}×{$h}");
        }

        // Bound the PEAK, not just the result: the destination canvas is allocated
        // below, so the ceiling must be checked before imagecreatetruecolor() —
        // fromGd()'s own guard only fires after that allocation already happened.
        self::guardPixelCount($w, $h, $this->maxPixels);

        // Shared decode (rank 71): the source handle is read, never destroyed.
        $src = DecodedImageCache::gd($this);

        $dst = imagecreatetruecolor($w, $h);
        if ($dst === false) {
            throw new \RuntimeException(Lang::t('image_source.gd_create_failed'));
        }

        // Preserve alpha channel for PNG.
        imagesavealpha($dst, true);
        imagealphablending($dst, false);

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $this->width, $this->height);

        try {
            return $this->fromGd($dst, $this->reencodeFormat(), $this->maxPixels);
        } finally {
            imagedestroy($dst);
        }
    }

    /**
     * The image rotated clockwise by a multiple of 90 degrees.
     *
     * Quarter turns are rearrangements, not resamplings: GD moves the pixels
     * exactly, so a lossless PNG stays lossless. The 0-degree case returns the
     * same instance untouched (no re-encode), the same identity law
     * {@see self::oriented()} depends on.
     *
     * @throws \InvalidArgumentException  if $degrees is not a multiple of 90
     * @throws \RuntimeException  if GD refuses the rotation or the re-encode
     */
    public function rotate(int $degrees): self
    {
        // Normalize into [0, 360): -90 is 270, 450 is 90. GD measures angles
        // counter-clockwise, so the clockwise turn this method promises is
        // 360 minus whatever GD is asked to rotate by.
        $clockwise = (($degrees % 360) + 360) % 360;
        if ($clockwise % 90 !== 0) {
            throw new \InvalidArgumentException("Rotation must be a multiple of 90 degrees, got {$degrees}");
        }
        if ($clockwise === 0) {
            return $this;
        }

        // Read-only use of the shared decode (rank 71): imagerotate() returns
        // a fresh image, so the cached handle is never touched or destroyed.
        $src = DecodedImageCache::gd($this);
        $transparent = imagecolorallocatealpha($src, 0, 0, 0, 127);
        if ($transparent === false) {
            throw new \RuntimeException(Lang::t('image_source.rotate_failed'));
        }

        $rotated = imagerotate($src, 360 - $clockwise, $transparent);
        if ($rotated === false) {
            throw new \RuntimeException(Lang::t('image_source.rotate_failed'));
        }

        try {
            return $this->fromGd($rotated, $this->reencodeFormat(), $this->maxPixels);
        } finally {
            imagedestroy($rotated);
        }
    }

    /**
     * The image mirrored left-to-right. Pixels move exactly; dimensions stay.
     *
     * @throws \RuntimeException  if GD refuses the flip or the re-encode
     */
    public function flipHorizontally(): self
    {
        return $this->flipped(IMG_FLIP_HORIZONTAL);
    }

    /**
     * The image mirrored top-to-bottom. Pixels move exactly; dimensions stay.
     *
     * @throws \RuntimeException  if GD refuses the flip or the re-encode
     */
    public function flipVertically(): self
    {
        return $this->flipped(IMG_FLIP_VERTICAL);
    }

    /**
     * Flip a private copy of the decoded pixels.
     *
     * imageflip() mutates the handle it is given, and the decode behind a
     * source is process-shared through DecodedImageCache — flipping it in
     * place would flip every other consumer's view too. The full-canvas
     * imagecrop() is the same read-only copy move crop() already makes.
     */
    private function flipped(int $mode): self
    {
        $src = DecodedImageCache::gd($this);
        $copy = imagecrop($src, ['x' => 0, 'y' => 0, 'width' => $this->width, 'height' => $this->height]);
        if ($copy === false) {
            throw new \RuntimeException(Lang::t('image_source.flip_failed'));
        }

        if (imageflip($copy, $mode) === false) {
            imagedestroy($copy);
            throw new \RuntimeException(Lang::t('image_source.flip_failed'));
        }

        try {
            return $this->fromGd($copy, $this->reencodeFormat(), $this->maxPixels);
        } finally {
            imagedestroy($copy);
        }
    }

    /**
     * The EXIF orientation tag (TIFF tag 274) carried by these JPEG bytes, or
     * 1 whenever the answer is "upright as stored".
     *
     * Cameras record pixels in sensor order and park the display instruction
     * in this tag, so a phone portrait often arrives as sideways landscape
     * bytes. The tag lives in the APP1 segment, which real encoders place
     * right after the SOI marker; only the first
     * {@see self::EXIF_SCAN_WINDOW} bytes are read. Every failure mode — no
     * ext-exif loaded, a non-JPEG source, corrupt or absent APP1, a tag
     * outside the documented 1–8 range, an APP1 past the scan window —
     * answers 1: this read never throws and never invents a rotation it
     * cannot justify.
     */
    public function exifOrientation(): int
    {
        if ($this->format !== 'image/jpeg' || $this->bytes === '' || !function_exists('exif_read_data')) {
            return 1;
        }

        // data:// keeps the bytes in memory instead of touching disk or
        // asking the caller for a writable temp path; base64 wraps the
        // binary payload so the URL survives it. The @-suppression matches
        // the fail-open contract: a corrupt APP1 makes ext-exif emit
        // warnings, and the answer stays 1.
        $head = substr($this->bytes, 0, self::EXIF_SCAN_WINDOW);
        /** @var array<string, mixed>|false $read */
        $read = @exif_read_data('data://image/jpeg;base64,' . base64_encode($head));

        return self::extractOrientation($read);
    }

    /**
     * Pull tag 274 out of an exif_read_data() result, accepting both the
     * integer and the digit-string spelling some builds return.
     *
     * @param array<string, mixed>|false $read
     */
    private static function extractOrientation(array|false $read): int
    {
        if ($read === false || !isset($read['Orientation'])) {
            return 1;
        }

        $tag = $read['Orientation'];
        if (is_string($tag) && $tag !== '' && ctype_digit($tag)) {
            $tag = (int) $tag;
        }

        return is_int($tag) && $tag >= 1 && $tag <= 8 ? $tag : 1;
    }

    /**
     * The image rearranged so its pixels stand the way its EXIF tag says the
     * picture is meant to be seen, per the standard tag-274 correction table
     * (TIFF 6.0 §21.4.1 — the same mapping mainstream image tooling applies).
     *
     * Nothing to correct (orientation 1, absent, or unreadable) returns the
     * SAME instance: no re-encode, byte-identical. Nothing in the decode or
     * render path calls this implicitly — a renderer that wants display
     * orientation asks for it explicitly, because auto-correcting raw bytes
     * would double-rotate against every consumer that already oriented.
     */
    public function oriented(): self
    {
        return match ($this->exifOrientation()) {
            2 => $this->flipHorizontally(),
            3 => $this->rotate(180),
            4 => $this->flipVertically(),
            // 5 is a transpose and 7 a transverse; GD ships neither, but both
            // are exactly one quarter turn plus one mirror.
            5 => $this->rotate(270)->flipVertically(),
            6 => $this->rotate(90),
            7 => $this->rotate(90)->flipVertically(),
            8 => $this->rotate(270),
            default => $this,
        };
    }

    /**
     * The container crop()/resize()/rotate()/flips re-encode into: the
     * source's own format when
     * {@see self::fromGd()} can write it, PNG otherwise (a BMP/WebP/AVIF source
     * decodes through GD but cannot be written back by fromGd()).
     */
    private function reencodeFormat(): string
    {
        return in_array($this->format, ['image/png', 'image/jpeg', 'image/gif'], true)
            ? $this->format
            : 'image/png';
    }
}

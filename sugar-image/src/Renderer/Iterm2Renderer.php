<?php

declare(strict_types=1);

namespace SugarCraft\Image\Renderer;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Image\Codec\RawRgba;
use SugarCraft\Image\Codec\TiffUncompressed;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Lang;
use SugarCraft\Image\Support\GdAvailability;

/**
 * iTerm2 / WezTerm inline image renderer via OSC 1337.
 *
 * Encodes the image as base64 PNG and emits a single OSC 1337
 * sequence. Terminals that support this protocol render the image
 * inline without any pixel-space manipulation on our side — they
 * handle aspect-ratio and scaling themselves.
 *
 * Adds {@see renderTiff()}: chafa's GD-free container (an
 * uncompressed single-strip TIFF) selectable with an explicit raw-RGBA
 * buffer, so transmission works without imagepng() entirely.
 *
 * Mirrors chafa's iTerm2 renderer for the wire law (its internal iTerm2
 * path: OSC 1337 chunks and container handling); the GD-based encode and
 * this suite's chunk-size discipline are the library's own.
 * charmbracelet/x/mosaic's iTerm2 strategy is the same lineage.
 */
final class Iterm2Renderer implements Renderer
{
    use \SugarCraft\Image\Concerns\RenderValidationTrait;
    use \SugarCraft\Image\Concerns\ResolvesRawPixelsTrait;
    use \SugarCraft\Image\Concerns\ImageSourceRgbFallback;

    /**
     * Successful `ensurePng()` deflates, keyed by (bytes|declared dims),
     * insertion-ordered and capped at {@see self::PNG_MEMO_MAX} — the memo
     * shape {@see ChafaRenderer} keeps for its ANSI (finding 103), one level
     * below the shared decode in {@see \SugarCraft\Image\DecodedImageCache},
     * and the twin of the one in {@see KittyRenderer}. Cleared by
     * {@see self::reset()}.
     *
     * @var array<string,string>
     */
    private static array $pngCache = [];

    /** Bound of the encode memo — eight PNG payloads, then FIFO. */
    private const PNG_MEMO_MAX = 8;

    /** Successful deflates performed since the last {@see self::reset()}. */
    private static int $pngEncodes = 0;

    public function render(ImageSource $image, int $width, ?int $height = null): string
    {
        $effectiveHeight = $this->prepareRender($image, $width, $height);

        $pngBytes = $this->ensurePng($image);

        $base64 = base64_encode($pngBytes);

        return Ansi::iterm2InlineImage($base64, [
            'width'               => $width,
            'height'              => $effectiveHeight,
            'preserveAspectRatio' => true,
        ]);
    }

    /**
     * Ensure PNG bytes, re-encoding if the source is not already PNG.
     *
     * Use the stored bytes directly if they really are PNG (checked by
     * signature, not by the format label), otherwise re-encode.
     *
     * @internal
     */
    private function ensurePng(ImageSource $image): string
    {
        if ($image->isPng()) {
            return $image->bytes;
        }

        // Without GD the re-encode is impossible — refuse cleanly
        // (and see renderTiff() for the raw-buffer way around it).
        if (!GdAvailability::available()) {
            throw new \RuntimeException(Lang::t('renderer.gd_unavailable'));
        }

        // Repaint fast path: the deflate below is a pure function of the
        // source bytes, so a pane that hands the same image back every frame
        // is encoded once. The key rides the declared dims to match
        // DecodedImageCache::keyOf()'s shape one level down; the payload
        // never depends on them, so a mislabelled source can only cost a
        // slot, never return a stale encode. The GD refusal stays AHEAD of
        // this lookup, as it does in KittyRenderer::ensurePng().
        $memoKey = self::pngMemoKey($image);
        $cached  = self::$pngCache[$memoKey] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        // The shared decode lives in DecodedImageCache: one GD inflate per
        // distinct byte string, truecolour applied at the store. The
        // handle is shared — imagepng() encodes out of it, nothing paints
        // into it, and this consumer must NOT destroy it (rank 71/76).
        $img = DecodedImageCache::gd($image);
        $ok = false;
        $pngBytes = '';
        // imagepng() with no path writes to STDOUT and returns bool —
        // capture the bytes via an output buffer instead (otherwise the
        // raw PNG is dumped to the terminal and the image is empty).
        // The buffer discard belongs in a finally, not in the straight
        // line: an encode that THROWS mid-capture (a memory exhaustion
        // inside the deflate, say) would otherwise leave the buffer open
        // on the stack, where PHP flushes its half-PNG fragment into the
        // caller's stream at shutdown — a corrupt frame as an output
        // side effect of an error. Discard always; hand the exception
        // back unchanged. (A shared-handle reap used to ride an outer
        // finally here; the cache owns the handle now, so no outer
        // frame remains.)
        ob_start();
        try {
            $ok = imagepng($img);
            $pngBytes = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if ($ok === false || $pngBytes === '') {
            throw new \RuntimeException(Lang::t('renderer.gd_encode_failed'));
        }

        self::rememberPng($memoKey, $pngBytes);

        return $pngBytes;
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
     * is a cheap FIFO. Only a finished PNG reaches here; an encode that
     * throws has nothing to hand the next attempt.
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
     * long-lived host that swaps the GD build out from under itself calls
     * this to start clean — as does a test that must count its own encodes.
     */
    public static function reset(): void
    {
        self::$pngCache   = [];
        self::$pngEncodes = 0;
    }

    /**
     * Successful deflates performed since the last {@see self::reset()}; a
     * memo hit adds nothing.
     *
     * @internal Test/diagnostic seam.
     */
    public static function encodes(): int
    {
        return self::$pngEncodes;
    }

    public function name(): string
    {
        return 'iterm2';
    }

    /**
     * Raw RGBA straight to an uncompressed TIFF, with no PNG container.
     *
     * Same inline-image envelope as {@see renderTiff()}; the only difference
     * is where the pixels come from.
     */
    public function renderRgb(string $rgba, int $pixelWidth, int $pixelHeight, int $width, ?int $height = null): string
    {
        $effectiveHeight = $this->prepareRenderFor($pixelWidth, $pixelHeight, $width, $height);
        $tiffBytes       = TiffUncompressed::encode(RawRgba::validate($rgba, $pixelWidth, $pixelHeight), $pixelWidth, $pixelHeight);

        return Ansi::iterm2InlineImage(base64_encode($tiffBytes), [
            'type'                => 'tiff',
            'width'               => $width,
            'height'              => $effectiveHeight,
            'preserveAspectRatio' => true,
        ]);
    }

    /**
     * Transmit as an uncompressed TIFF (`type=tiff`) — the GD-free wire format.
     *
     * Per chafa's iTerm2 path (chafa/internal/chafa-iterm2-renderer.c
     * wraps raw RGBA8_UNASSOCIATED quads in an 11-entry IFD TIFF and never
     * calls an image library): the payload comes from `$rgba` directly —
     * no GD — or from a GD decode when omitted. iTerm2 composites on the
     * terminal's own background color when the stream carries
     * unassociated alpha (chafa-iterm2-renderer.c:266-275 notes the two
     * valid alpha paths); flatten against a background BEFORE encoding if
     * that is not the desired look.
     *
     * {@see render()} keeps its historical base64-PNG envelope byte-for-
     * byte; this is the explicit opt-in sibling.
     */
    public function renderTiff(ImageSource $image, int $width, ?int $height = null, ?string $rgba = null): string
    {
        $effectiveHeight = $this->prepareRender($image, $width, $height);
        $tiffBytes       = TiffUncompressed::encode($this->resolveRgba($image, $rgba), $image->width, $image->height);

        return Ansi::iterm2InlineImage(base64_encode($tiffBytes), [
            'type'                => 'tiff',
            'width'               => $width,
            'height'              => $effectiveHeight,
            'preserveAspectRatio' => true,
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
     * Remove the most recently displayed iTerm2 / WezTerm image.
     *
     * iTerm2 does not support deleting by image id — "Pop" removes the
     * topmost image from the stack. The `$imageId` parameter is accepted
     * for interface compatibility but has no effect.
     */
    public function delete(string $imageId): string
    {
        return Ansi::iterm2Delete();
    }
}

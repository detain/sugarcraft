<?php

declare(strict_types=1);

namespace SugarCraft\Code\Media;

use SugarCraft\Code\Lang;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\ImageTooLargeException;
use SugarCraft\Image\PngPixels;

/**
 * One image admitted into a generation request (crush-media W4.1).
 *
 * The ingress boundary between "a file/bytes the user chose" and "a wire
 * `init_images` entry": validation happens HERE, once, and everything past
 * this point is a trusted immutable value — base64 of the EXACT source
 * bytes (no re-encode in v1, plan §W4.1 microstep 3), plus the geometry
 * read by sugar-image's {@see ImageSource} (its decompression-bomb pixel
 * ceiling applies; the byte ceiling is enforced here because
 * `ImageSource::fromFile()` reads before it validates).
 *
 * URLs are refused by ruling (crush_media SSRF ledger, plan W4.1): the
 * ingress accepts LOCAL paths or in-memory bytes only. A `data:` URI is
 * refused by the same door — the wire field carries raw base64, never a
 * URI, and accepting the scheme shape would train users to expect it.
 *
 * Fail-fast: every refusal is an \InvalidArgumentException naming what was
 * refused; callers land it as a form status, never a partial slot.
 */
final readonly class ImageIngress
{
    /**
     * The one refusal sentence for every remote-URL shape. Literal English
     * per the STORE_UNAVAILABLE precedent: it names a ruling, not a locale
     * string, and it must read identically in every log.
     */
    public const URL_REFUSAL = 'image sources must be local files — URLs and data: URIs are never fetched (crush-media W4.1)';

    /** Extensions the picker offers; mirrors ImageSource's accepted mimes (§2.6 v1 ceiling — webp is NOT one of them). */
    public const EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif'];

    private function __construct(
        /** Display path — the real file for {@see self::fromPath()}, an origin label for bytes. */
        public readonly string $path,
        /** The exact source bytes, sent as-is (no v1 re-encode). */
        public readonly string $bytes,
        /** Raw base64 of {@see self::$bytes} — the wire `init_images` entry, never a data: URI. */
        public readonly string $base64,
        public readonly int $width,
        public readonly int $height,
        /** Canonical mime from ImageSource (`image/png`, `image/jpeg`, `image/gif`). */
        public readonly string $mime,
        public readonly string $sha1,
    ) {
    }

    /**
     * Admit a local file.
     *
     * @throws \InvalidArgumentException on a URL/data-URI shape, a missing or
     *         unreadable file, an over-cap byte size, or any ImageSource
     *         refusal (unsupported format, decompression-bomb pixels)
     * @param \Closure(string, int, int): void|null $vetGeometry Called with the
     *        base name, width and height read from the image header, after the
     *        header is sized and BEFORE the body is decoded; it refuses by
     *        throwing. A caller with its own pixel ceiling checks it here, so
     *        the GD decode below never runs on an image over it.
     * @throws \RuntimeException when ext-gd is unavailable, a header-valid
     *         file's pixel data fails to decode (ImageSource gd_load_failed),
     *         or a PNG's body fails {@see PngPixels::verify()} (a corrupt or
     *         truncated body, or one too large to check to its end)
     */
    public static function fromPath(string $path, int $maxBytes = ImageSource::MAX_BYTES, ?\Closure $vetGeometry = null): self
    {
        $candidate = trim($path);
        if (self::looksRemote($candidate)) {
            throw new \InvalidArgumentException(self::URL_REFUSAL);
        }

        // The byte ceiling must land BEFORE the read: fromFile() slurps the
        // whole file with no cap of its own (MAX_BYTES only guards its
        // animated sibling).
        $size = @filesize($candidate);
        if ($size !== false && $size > $maxBytes) {
            throw new \InvalidArgumentException(
                'image file is ' . $size . ' bytes, over the ' . $maxBytes . '-byte ceiling',
            );
        }

        $source = ImageSource::fromFile($candidate);

        return self::hydrate($candidate, $source, false, $vetGeometry);
    }

    /**
     * Admit bytes already in memory (the clipboard paste of W4.2). The
     * origin string is a label only — it never touches the filesystem.
     *
     * @param \Closure(string, int, int): void|null $vetGeometry as for
     *        {@see self::fromPath()}: run on the header geometry before the decode
     * @throws \InvalidArgumentException on an over-cap size or an unsupported/corrupt image,
     *         a PNG whose body {@see PngPixels::verify()} refuses included
     * @throws \RuntimeException when ext-gd is unavailable
     */
    public static function fromBytes(string $bytes, string $origin, int $maxBytes = ImageSource::MAX_BYTES, ?\Closure $vetGeometry = null): self
    {
        if (\strlen($bytes) > $maxBytes) {
            throw new \InvalidArgumentException(
                'image bytes from ' . $origin . ' are ' . \strlen($bytes) . ' bytes, over the ' . $maxBytes . '-byte ceiling',
            );
        }

        $source = ImageSource::fromString($bytes);

        return self::hydrate($origin, $source, true, $vetGeometry);
    }

    /** Base name of the origin path — what the form's source rows show. */
    public function name(): string
    {
        return basename($this->path);
    }

    /** "WxH" — the geometry cell of a source row. */
    public function dimensions(): string
    {
        return $this->width . '×' . $this->height;
    }

    /** @param \Closure(string, int, int): void|null $vetGeometry */
    private static function hydrate(string $pathOrOrigin, ImageSource $source, bool $fromBytes = false, ?\Closure $vetGeometry = null): self
    {
        // ImageSource read the geometry from the header alone, so a caller's
        // own ceiling is checked here, before imagecreatefromstring() below
        // allocates the whole canvas.
        if ($vetGeometry !== null) {
            $vetGeometry(basename($pathOrOrigin), $source->width, $source->height);
        }

        // sugar-image SI-32 sizes intake from the header alone, so a file with
        // a valid header and a broken body is no longer refused by
        // ImageSource. This is the form's door: an unreadable image must never
        // occupy a slot, so the body is checked once here (the declared-pixel
        // guard already bounded the allocation) and refused with the
        // renderers' own message. Exception classes keep the pre-SI-32 split:
        // the in-memory door refused with InvalidArgumentException, the file
        // door with RuntimeException.
        $message = Lang::t('media.ingress.decode_failed');
        $refuse = static fn (string $why, ?\Throwable $previous = null): \Throwable => $fromBytes
            ? new \InvalidArgumentException($why, 0, $previous)
            : new \RuntimeException($why, 0, $previous);

        // A PNG is held to the attach paths' rule (owner, 2026-12-08): a valid
        // signature over a corrupt or truncated body is refused like a damaged
        // signature, so it goes through PngPixels::verify() as well as GD.
        // libpng alone would admit a bad ancillary-chunk CRC or an IDAT that
        // inflates past the image ("Too much image data" is only a warning).
        // Over the verify's ceilings is not damage; a body the budget cut
        // short was never read to its end, so it is refused, not admitted.
        if ($source->format === 'image/png') {
            try {
                PngPixels::verify($source->bytes);
            } catch (ImageTooLargeException $tooLarge) {
                if (!$tooLarge->bodyChecked) {
                    throw $refuse($tooLarge->getMessage(), $tooLarge);
                }
            } catch (\InvalidArgumentException $damaged) {
                throw $refuse($message, $damaged);
            }
        }

        if (@imagecreatefromstring($source->bytes) === false) {
            throw $refuse($message);
        }

        return new self(
            $pathOrOrigin,
            $source->bytes,
            base64_encode($source->bytes),
            $source->width,
            $source->height,
            $source->format,
            sha1($source->bytes),
        );
    }

    /**
     * Any `[scheme]://` shape plus the `data:` prefix. Deliberately wider
     * than the schemes we would fear: the door is "not a local path", not
     * "not http".
     */
    private static function looksRemote(string $candidate): bool
    {
        if ($candidate === '') {
            return false;
        }

        return str_starts_with(strtolower($candidate), 'data:')
            || preg_match('#^[a-z][a-z0-9+.\-]*://#i', $candidate) === 1;
    }
}

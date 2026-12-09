<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

/**
 * Real, tiny PNG bytes for tests that need an image an attach path accepts.
 *
 * WHY IT IS SHARED. Every PNG attach path (an `@file` mention, Read,
 * session.send, an MCP image part, the tool-result wires and
 * UserMessage::images()) checks a PNG end to end through
 * `FileMentions::attachableImageMime()` and sugar-image's
 * `PngPixels::verify()`. The suites used to stand a PNG in with the 8-byte
 * signature and filler, which those paths now refuse as a corrupt body. One
 * helper keeps those suites testing what they tested, on bytes that really
 * are a PNG.
 *
 * Every image here is a 1×1 RGBA pixel: {@see BYTES}, or {@see RED} where
 * a test needs a second image whose bytes differ. {@see tagged()} and
 * {@see ofSize()} vary the bytes with a private ancillary chunk (`prVt`),
 * which a PNG reader skips, so two images can differ and a size-boundary
 * test can land on an exact byte count.
 */
final class TinyPng
{
    /** A 70-byte 1×1 RGBA PNG: signature, IHDR, one IDAT, IEND. */
    public const BYTES = "\x89\x50\x4e\x47\x0d\x0a\x1a\x0a\x00\x00\x00\x0d\x49\x48\x44\x52\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\x0d\x49\x44\x41\x54\x78\xda\x63\xfc\xcf\xc0\x50\x0f\x00\x04\x85\x01\x80\x84\xa9\x8c\x21\x00\x00\x00\x00\x49\x45\x4e\x44\xae\x42\x60\x82";

    /** A second 70-byte 1×1 RGBA PNG, one opaque red pixel: for two images that differ. */
    public const RED = "\x89\x50\x4e\x47\x0d\x0a\x1a\x0a\x00\x00\x00\x0d\x49\x48\x44\x52\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\x0d\x49\x44\x41\x54\x78\xda\x63\xf8\xcf\xc0\xf0\x1f\x00\x05\x00\x01\xff\x56\xc7\x2f\x0d\x00\x00\x00\x00\x49\x45\x4e\x44\xae\x42\x60\x82";

    /** Bytes a `prVt` chunk adds around its payload: length, type and CRC. */
    private const CHUNK_OVERHEAD = 12;

    /** The 1×1 PNG. */
    public static function bytes(): string
    {
        return self::BYTES;
    }

    /** The 1×1 PNG carrying $tag in a private chunk, so tagged images differ. */
    public static function tagged(string $tag): string
    {
        return self::withChunk('prVt', $tag);
    }

    /**
     * A valid PNG exactly $size bytes long: the 1×1 image padded with a
     * private chunk of $fill. The smallest is the bare image plus 12 bytes.
     */
    public static function ofSize(int $size, string $fill = 'x'): string
    {
        $pad = $size - strlen(self::BYTES) - self::CHUNK_OVERHEAD;
        if ($pad < 0) {
            throw new \InvalidArgumentException(sprintf('a padded PNG is at least %d bytes', strlen(self::BYTES) + self::CHUNK_OVERHEAD));
        }

        return self::withChunk('prVt', substr(str_repeat($fill, intdiv($pad, max(1, strlen($fill))) + 1), 0, $pad));
    }

    /**
     * A PNG whose signature and every CRC are intact but whose image data is
     * cut short: the zlib stream ends before the declared scanlines do.
     */
    public static function corruptBody(): string
    {
        $data = (string) gzcompress(str_repeat("\x00", 64));

        return substr(self::BYTES, 0, 33)
            . self::chunk('IDAT', substr($data, 0, 4))
            . self::chunk('IEND', '');
    }

    /**
     * A valid 9000×9000 gray PNG of about 80 KB: 81 Mpx is past sugar-image's
     * 50 Mpx verify ceiling and its 81 MB of image data past the 64 MiB
     * budget, so the verify cuts the body short. Not damaged, but refused as
     * too large to check. Built once per process.
     */
    public static function tooLargeToCheck(): string
    {
        static $png = null;
        if ($png === null) {
            $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
            if ($deflate === false) {
                throw new \RuntimeException('deflate_init failed');
            }
            $row = str_repeat("\x00", 9001);
            $idat = '';
            for ($y = 0; $y < 9000; $y++) {
                $idat .= deflate_add($deflate, $row, $y === 8999 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            }
            $png = substr(self::BYTES, 0, 8)
                . self::chunk('IHDR', pack('NNCCCCC', 9000, 9000, 8, 0, 0, 0, 0))
                . self::chunk('IDAT', $idat)
                . self::chunk('IEND', '');
        }

        return $png;
    }

    /** $type with $data inserted before the IEND chunk. */
    private static function withChunk(string $type, string $data): string
    {
        return substr(self::BYTES, 0, -12) . self::chunk($type, $data) . substr(self::BYTES, -12);
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}

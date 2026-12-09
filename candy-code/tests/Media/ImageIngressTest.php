<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Media;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Media\ImageIngress;
use SugarCraft\Code\Tests\Support\TinyPng;
use SugarCraft\Image\ImageSource;

/**
 * Plan W4.1 gates for the ingress boundary: every accepted fixture yields the
 * raw base64 of the EXACT source bytes (no re-encode), plus the geometry and
 * sha1 the source rows display; every refused shape (remote URL, data: URI,
 * over-cap bytes, corrupt file, missing file) throws InvalidArgumentException
 * naming the refusal before any state lands. The URL door is the SSRF ruling
 * on record — wider than http: ANY `[scheme]://` and the `data:` prefix are
 * refused, and a path that merely starts with a letter-plus-colon without the
 * `//` stays a candidate local path.
 */
final class ImageIngressTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/img';

    public function testFromPathAdmitsEverySupportedFixtureWithExactByteRoundTrip(): void
    {
        foreach (['tiny.png' => 'image/png', 'tiny.jpg' => 'image/jpeg', 'tiny.gif' => 'image/gif'] as $file => $mime) {
            $path = self::FIXTURES . '/' . $file;
            $ingress = ImageIngress::fromPath($path);

            self::assertSame($mime, $ingress->mime, $file);
            self::assertSame(4, $ingress->width, $file);
            self::assertSame(3, $ingress->height, $file);
            self::assertSame(file_get_contents($path), $ingress->bytes, $file);
            self::assertSame(
                base64_encode((string) file_get_contents($path)),
                $ingress->base64,
                $file . ' wire entry is raw base64 of the source bytes, never a data: URI',
            );
            self::assertSame(sha1((string) file_get_contents($path)), $ingress->sha1, $file);
            self::assertSame($file, $ingress->name(), $file);
            self::assertSame('4×3', $ingress->dimensions(), $file);
        }
    }

    public function testRemoteUrlShapesAreRefusedByTheSsrfDoor(): void
    {
        foreach ([
            'https://example.com/x.png',
            'http://example.com/x.png',
            'ftp://example.com/x.png',
            'file:///etc/passwd',
            'DATA:IMAGE/PNG;base64,AAAA',
            '  https://padded.example.com/x.png  ',
        ] as $candidate) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage(ImageIngress::URL_REFUSAL);

            ImageIngress::fromPath($candidate);
        }
    }

    public function testOversizedFileIsRefusedBeforeTheBytesAreReadIntoASlot(): void
    {
        $path = self::FIXTURES . '/tiny.png';
        $size = (int) filesize($path);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('over the ' . (string) ($size - 1) . '-byte ceiling');

        ImageIngress::fromPath($path, $size - 1);
    }

    public function testMissingFileIsRefusedByImageSource(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ImageIngress::fromPath(self::FIXTURES . '/no-such-file.png');
    }

    public function testCorruptFileWithRightMagicButBrokenStreamIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        ImageIngress::fromPath(self::FIXTURES . '/corrupt.png');
    }

    /**
     * A PNG whose signature is whole but whose body is damaged is refused on
     * both doors, even where GD would load it: libpng drops an ancillary
     * chunk with a bad CRC and still decodes the picture. The attach paths
     * refuse the same bytes (owner, 2026-12-08), so this door does too.
     */
    public function testAPngWithADamagedBodyIsRefusedEvenWhereGdLoadsIt(): void
    {
        $damaged = TinyPng::tagged('x');
        $crcEnd = \strlen($damaged) - 13; // last CRC byte of prVt, before IEND
        $damaged[$crcEnd] = \chr(\ord($damaged[$crcEnd]) ^ 0x01);
        self::assertInstanceOf(\GdImage::class, @imagecreatefromstring($damaged), 'GD alone would admit it');
        self::assertSame('image/png', ImageIngress::fromBytes(TinyPng::tagged('x'), 'ok.png')->mime, 'the intact copy is admitted');

        foreach ([$damaged, TinyPng::corruptBody()] as $bytes) {
            try {
                ImageIngress::fromBytes($bytes, 'clip.png');
                self::fail('the bytes door must refuse a damaged PNG body');
            } catch (InvalidArgumentException $error) {
                self::assertSame(Lang::t('media.ingress.decode_failed'), $error->getMessage());
            }

            $path = tempnam(sys_get_temp_dir(), 'ingress');
            self::assertNotFalse($path);
            $caught = null;
            try {
                file_put_contents($path, $bytes);
                ImageIngress::fromPath($path);
            } catch (\RuntimeException $error) {
                $caught = $error;
            } finally {
                @unlink($path);
            }
            self::assertNotNull($caught, 'the path door must refuse a damaged PNG body');
            self::assertSame(Lang::t('media.ingress.decode_failed'), $caught->getMessage());
        }
    }

    /**
     * The geometry check runs on the header ImageSource read and BEFORE the
     * GD decode: it sees the name and size, and its refusal is what lands
     * for a broken body, not the decode failure behind it.
     */
    public function testVetGeometrySeesTheHeaderSizeBeforeTheDecode(): void
    {
        $seen = [];
        $vet = static function (string $name, int $width, int $height) use (&$seen): void {
            $seen[] = [$name, $width, $height];
        };
        ImageIngress::fromPath(self::FIXTURES . '/tiny.png', vetGeometry: $vet);
        ImageIngress::fromBytes((string) file_get_contents(self::FIXTURES . '/tiny.png'), 'clip.png', vetGeometry: $vet);
        self::assertSame([['tiny.png', 4, 3], ['clip.png', 4, 3]], $seen);

        $refuse = static function (): void {
            throw new InvalidArgumentException('vetted out');
        };
        foreach ([
            static fn () => ImageIngress::fromPath(self::FIXTURES . '/corrupt.png', vetGeometry: $refuse),
            static fn () => ImageIngress::fromBytes((string) file_get_contents(self::FIXTURES . '/corrupt.png'), 'c.png', vetGeometry: $refuse),
        ] as $admit) {
            try {
                $admit();
                self::fail('the geometry check must refuse');
            } catch (InvalidArgumentException $error) {
                self::assertSame('vetted out', $error->getMessage(), 'the check ran before the decode that would fail');
            }
        }
    }

    public function testFromBytesAdmitsInMemoryBytesWithOriginAsLabelOnly(): void
    {
        $bytes = (string) file_get_contents(self::FIXTURES . '/tiny.png');
        $ingress = ImageIngress::fromBytes($bytes, 'clipboard.png');

        self::assertSame('clipboard.png', $ingress->path);
        self::assertSame('clipboard.png', $ingress->name());
        self::assertSame(base64_encode($bytes), $ingress->base64);
        self::assertSame(4, $ingress->width);
        self::assertSame(3, $ingress->height);
    }

    public function testFromBytesRefusesNonImageAndOversizedInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('over the 8-byte ceiling');

        ImageIngress::fromBytes('not an image at all', 'clipboard.png', 8);
    }

    public function testFromBytesRefusesGarbageUnderTheCap(): void
    {
        // Headerless bytes are refused by the format gate before GD allocates
        // (UnsupportedFormatException extends InvalidArgumentException); fromFile
        // still fails through its RuntimeException — the two entry shapes and
        // both polarities are pinned.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported image format:');

        ImageIngress::fromBytes(str_repeat("\x00", 32), 'clipboard.png');
    }

    public function testTheExtensionPaletteMirrorsTheAcceptedMimes(): void
    {
        self::assertSame(['png', 'jpg', 'jpeg', 'gif'], ImageIngress::EXTENSIONS);
        // The ceiling claim in the docblock: webp is NOT admitted in v1.
        self::assertNotContains('webp', ImageIngress::EXTENSIONS);
    }

    public function testTheByteCeilingDefaultIsImageSources(): void
    {
        $reflection = new \ReflectionMethod(ImageIngress::class, 'fromPath');
        $parameters = $reflection->getParameters();

        self::assertSame(ImageSource::MAX_BYTES, $parameters[1]->getDefaultValue());
    }

    public function testTheByteCeilingIsSettledBeforeTheFullReadInBothEntryShapes(): void
    {
        // R10-m1 structural pin (house pattern: MediaStoreTest's chmod-before-
        // rename slice): the whole point of the ceiling is that no unbounded
        // read happens first. fromPath must stat before fromFile slurps the
        // disk, fromBytes must measure before fromString decodes — a future
        // reorder keeps every functional test green, so the ORDER is pinned.
        $src = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Media/ImageIngress.php');

        $fromPath = strpos($src, 'public static function fromPath');
        $fromBytes = strpos($src, 'public static function fromBytes');
        self::assertIsInt($fromPath, 'ImageIngress no longer declares fromPath() — update this pin, do not delete it.');
        self::assertIsInt($fromBytes, 'ImageIngress no longer declares fromBytes() — update this pin, do not delete it.');

        $stat = strpos($src, '@filesize($candidate)', $fromPath);
        $slurp = strpos($src, 'ImageSource::fromFile($candidate)', $fromPath);
        self::assertIsInt($stat, 'fromPath() no longer pre-sizes via @filesize($candidate)');
        self::assertIsInt($slurp, 'fromPath() no longer reads via ImageSource::fromFile($candidate)');
        self::assertLessThan($slurp, $stat, 'the size ceiling must land BEFORE the whole-file read');
        self::assertLessThan($fromBytes, $slurp, 'the fromPath read drifted out of its own method');

        $measure = strpos($src, '\strlen($bytes) > $maxBytes', $fromBytes);
        $decode = strpos($src, 'ImageSource::fromString($bytes)', $fromBytes);
        self::assertIsInt($measure, 'fromBytes() no longer guards via strlen($bytes) > $maxBytes');
        self::assertIsInt($decode, 'fromBytes() no longer decodes via ImageSource::fromString($bytes)');
        self::assertLessThan($decode, $measure, 'the byte ceiling must land BEFORE the decode');
    }
}

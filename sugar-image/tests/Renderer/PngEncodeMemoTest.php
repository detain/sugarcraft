<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Renderer\Iterm2Renderer;
use SugarCraft\Image\Renderer\KittyRenderer;
use SugarCraft\Testing\Graphics\KittyStream;

/**
 * The bytes→payload encode memo (finding 103, the level below the decode cache).
 *
 * {@see \SugarCraft\Image\DecodedImageCache} made one GD inflate answer every
 * repaint of a byte string, but the deflate on top of it still ran once per
 * render: a pane that hands the same JPEG back every frame paid
 * `imagepng()` every frame. Both PNG-emitting renderers now carry the
 * bounded FIFO memo ChafaRenderer keeps for its ANSI, keyed on bytes|dims.
 *
 * Two laws are pinned here. The memo must be a SHORTCUT and not a second
 * code path — a warm render answers with the exact bytes of the cold encode
 * it replaced — and a source that is already PNG never enters it at all,
 * since `f=100` / OSC 1337 pass those bytes through untouched.
 */
final class PngEncodeMemoTest extends TestCase
{
    private const PNG_FIXTURE = __DIR__ . '/../fixtures/8x4_red.png';

    protected function setUp(): void
    {
        // Both memos are process-wide statics; every count below must be
        // this test's own, not the process's.
        KittyRenderer::reset();
        Iterm2Renderer::reset();
    }

    public function testTheKittyRepaintOfOneJpegPaysOneDeflate(): void
    {
        $renderer = new KittyRenderer();
        $image    = self::jpeg(8, 200, 50, 50);

        $cold = $renderer->render($image, 8, 4);
        $warm = $renderer->render($image, 8, 4);

        self::assertSame(1, KittyRenderer::encodes(), 'the repaint of identical bytes must not re-deflate');
        self::assertSame($cold, $warm, 'a memo hit answers with the exact payload it replaced');

        // Clearing the memo and paying again must land on the same answer —
        // otherwise the memo is a different encode, not a skipped one.
        KittyRenderer::reset();
        self::assertSame($cold, $renderer->render($image, 8, 4), 'the cold re-encode is byte-identical to the memo hit');
        self::assertSame(1, KittyRenderer::encodes(), 'a cleared memo pays exactly one deflate again');
    }

    public function testTheIterm2RepaintOfOneJpegPaysOneDeflate(): void
    {
        $renderer = new Iterm2Renderer();
        $image    = self::jpeg(8, 123, 45, 67);

        $cold = $renderer->render($image, 8, 4);
        $warm = $renderer->render($image, 8, 4);

        self::assertSame(1, Iterm2Renderer::encodes(), 'the repaint of identical bytes must not re-deflate');
        self::assertSame($cold, $warm, 'a memo hit answers with the exact payload it replaced');
    }

    public function testANativePngSourceIsHandedThroughByteForByte(): void
    {
        $bytes = (string) file_get_contents(self::PNG_FIXTURE);
        $image = ImageSource::fromFile(self::PNG_FIXTURE);

        $kittyPayload = KittyStream::decode((new KittyRenderer())->render($image, 8, 4))->png();
        $iterm2Out    = (new Iterm2Renderer())->render($image, 8, 4);

        self::assertSame($bytes, $kittyPayload, 'the f=100 passthrough must transmit the file bytes verbatim');
        self::assertStringContainsString(':' . base64_encode($bytes) . "\x07", $iterm2Out, 'the OSC 1337 payload must be the file bytes verbatim');
        self::assertSame(
            0,
            KittyRenderer::encodes() + Iterm2Renderer::encodes(),
            'a source that is already PNG never reaches the deflate, so it never enters the memo',
        );
    }

    public function testTheMemoEvictsOldestFirstPastItsCap(): void
    {
        $renderer = new KittyRenderer();

        // Nine distinct sources through an eight-slot memo: the cap is a
        // bound, not a suggestion.
        for ($n = 0; $n < 9; $n++) {
            $renderer->render(self::jpeg(8 + $n, 20, 30, 40), 8, 4);
        }

        $cache = new \ReflectionProperty(KittyRenderer::class, 'pngCache');
        $cache->setAccessible(true);
        self::assertCount(8, $cache->getValue(), 'the cap is the contract: eight payloads, not nine');
        self::assertSame(9, KittyRenderer::encodes(), 'every distinct source paid its own deflate');

        $renderer->render(self::jpeg(8, 20, 30, 40), 8, 4);
        self::assertSame(10, KittyRenderer::encodes(), 'the oldest slot was evicted, so that key re-encodes');
        $renderer->render(self::jpeg(8, 20, 30, 40), 8, 4);
        self::assertSame(10, KittyRenderer::encodes(), 'and the fresh slot answers the repaint for free');
    }

    /**
     * A solid-fill JPEG of the requested width. Width (not just colour) is
     * what makes the bytes distinct, so a slot-counting test cannot be
     * quietly defeated by two fills that happen to compress alike.
     */
    private static function jpeg(int $width, int $r, int $g, int $b): ImageSource
    {
        $img = imagecreatetruecolor($width, 4);
        imagefilledrectangle($img, 0, 0, $width, 4, (int) imagecolorallocate($img, $r, $g, $b));
        ob_start();
        imagejpeg($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return ImageSource::fromString($bytes);
    }
}

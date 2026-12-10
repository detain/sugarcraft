<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Encode;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Encode\TapeToGif;

use function getimagesize;

/**
 * P4-9a: Set Margin/Padding/MarginFill reach the GIF output end to end.
 *
 * Twin tapes — one bare, one framed — must land exactly 2*(margin+padding)
 * pixels wider and taller, and the framed compile must stay quiet: the trio
 * previously rode the 'accepted, not enforced' band, so any warning naming
 * them now means the directive fell off the pipeline again.
 */
final class GifCanvasInsetTest extends TestCase
{
    private const MARGIN = 6;
    private const PADDING = 4;

    private string $dir;

    protected function setUp(): void
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('ext/gd not available');
        }
        $this->dir = sys_get_temp_dir() . '/candy-vcr-t2g-inset-' . bin2hex(random_bytes(4));
        if (!mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            self::fail("Failed to create temp dir: {$this->dir}");
        }
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($this->dir . '/' . $entry);
            }
        }
        @rmdir($this->dir);
    }

    public function testTheFramedGifGrowsByExactlyTwiceTheCombinedBand(): void
    {
        $plain = $this->renderTape('plain', '');
        $framed = $this->renderTape('framed', 'Set Margin ' . self::MARGIN . "\nSet Padding " . self::PADDING . "\nSet MarginFill #ff0000\n");

        $growth = 2 * (self::MARGIN + self::PADDING);
        [$plainW, $plainH] = $this->frameDims($plain);
        [$framedW, $framedH] = $this->frameDims($framed);

        $this->assertSame($plainW + $growth, $framedW, 'the canvas grows by the bands on both edges');
        $this->assertSame($plainH + $growth, $framedH, 'the canvas grows by the bands on both edges');
    }

    public function testTheFramedCompileCarriesNoUnenforcedInsetWarnings(): void
    {
        $pipeline = TapeToGif::new(['encoder' => 'php']);
        $pipeline->render(
            $this->writeTape('quiet', "Set Margin 5\nSet Padding 2\n"),
            $this->dir . '/quiet.gif',
            ['encoder' => 'php'],
        );

        $joined = implode("\n", $pipeline->warnings());
        $this->assertStringNotContainsString('not enforced', $joined, 'Padding/Margin/MarginFill are enforced now');
        $this->assertStringNotContainsString('MarginFill', $joined, 'the fill key must not be reported as a problem');
    }

    public function testBareTapesKeepStableDimsAcrossRuns(): void
    {
        [$firstW, $firstH] = $this->frameDims($this->renderTape('stable-a', ''));
        [$secondW, $secondH] = $this->frameDims($this->renderTape('stable-b', ''));

        $this::assertSame([$firstW, $firstH], [$secondW, $secondH], 'the zero-inset canvas must not wobble');
    }

    private function renderTape(string $name, string $extraDirectives): string
    {
        $pipeline = TapeToGif::new(['encoder' => 'php']);
        $tapePath = $this->writeTape($name, $extraDirectives);

        return $pipeline->render($tapePath, $this->dir . '/' . $name . '.gif', ['encoder' => 'php']);
    }

    private function writeTape(string $name, string $extraDirectives): string
    {
        $tapePath = $this->dir . '/' . $name . '.tape';
        $body = 'Set Width 240' . "\n" . 'Set Height 120' . "\n" . $extraDirectives . 'Type "hi"' . "\n" . 'Enter' . "\n";
        if (file_put_contents($tapePath, $body) === false) {
            self::fail("Failed to write tape: {$tapePath}");
        }

        return $tapePath;
    }

    /**
     * @return array{int, int}
     */
    private function frameDims(string $gifPath): array
    {
        $dims = getimagesize($gifPath);
        if ($dims === false) {
            self::fail("GIF unreadable at {$gifPath}");
        }

        return [$dims[0], $dims[1]];
    }
}

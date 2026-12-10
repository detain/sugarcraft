<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Encode;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Cassette;
use SugarCraft\Vcr\CassetteHeader;
use SugarCraft\Vcr\Encode\TapeToGif;
use SugarCraft\Vcr\Event;
use SugarCraft\Vcr\EventKind;
use SugarCraft\Vcr\Format\JsonlFormat;

/**
 * P4-9a: the cassette → GIF bridge.
 *
 * renderCassette() decompiles a recorded cassette back into tape source and
 * replays it through render(). The pins cover the door (a .tape is refused
 * and named), the header-carried framing (pixel dims survive the round-trip,
 * a PTY-shaped cassette without them falls to the documented default canvas),
 * the sibling-name law, temp hygiene, and the shell/exec strip that keeps a
 * recording from being re-executed at export time.
 */
final class CassetteToGifTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('ext/gd not available');
        }
        $this->dir = sys_get_temp_dir() . '/candy-vcr-c2g-' . bin2hex(random_bytes(4));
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

    public function testCassetteExportsToGifThroughTheBridge(): void
    {
        $cassettePath = $this->writeCassette('clip.jsonl', $this->dimensionedCassette());
        $gifPath = $this->dir . '/clip-out.gif';

        $pipeline = TapeToGif::new(['encoder' => 'php']);
        $written = $pipeline->renderCassette($cassettePath, $gifPath, ['encoder' => 'php']);

        $this->assertSame($gifPath, $written);
        $this->assertFileExists($gifPath);
        $dims = getimagesize($gifPath);
        $this->assertIsArray($dims);
        // The recorded 80x24 grid at the default 22px font paints a
        // 1040x1056 canvas — the recording, not stale pixel dims, is the truth.
        self::assertSame([1040, 1056], [(int) $dims[0], (int) $dims[1]], 'the recorded grid governs the canvas, not the pixel dims');
    }

    public function testTapeSourceIsRefusedAtTheCassetteDoor(): void
    {
        $tapePath = $this->dir . '/not-a-cassette.tape';
        file_put_contents($tapePath, "Type \"hi\"\nEnter\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/go through render\(\)/');

        TapeToGif::new(['encoder' => 'php'])->renderCassette($tapePath, $this->dir . '/never.gif', ['encoder' => 'php']);
    }

    public function testAbsentOutputPeelsTheContainerExtensionToGif(): void
    {
        $cassettePath = $this->writeCassette('share.cas', $this->dimensionedCassette());

        $written = TapeToGif::new(['encoder' => 'php'])
            ->renderCassette($cassettePath, null, ['encoder' => 'php']);

        $this->assertSame($this->dir . '/share.gif', $written);
        $this->assertFileExists($written);
    }

    public function testExportLeavesNoTempResidue(): void
    {
        $cassettePath = $this->writeCassette('tidy.jsonl', $this->dimensionedCassette());
        $pattern = sys_get_temp_dir() . '/candy-vcr-*';
        $before = glob($pattern) ?: [];

        TapeToGif::new(['encoder' => 'php'])->renderCassette($cassettePath, $this->dir . '/tidy.gif', ['encoder' => 'php']);
        $after = glob($pattern) ?: [];

        self::assertSame($before, $after, 'the export must not leak temp files');
    }

    public function testShellAndExecOptionsCannotChangeTheExport(): void
    {
        // A cassette has already run: the export replays recorded bytes, so
        // the tape-only compile knobs must be inert — proven behaviorally,
        // byte for byte, on the deterministic php-encoder output.
        $cassettePath = $this->writeCassette('exec.jsonl', $this->dimensionedCassette());

        $plain = TapeToGif::new(['encoder' => 'php'])
            ->renderCassette($cassettePath, $this->dir . '/exec-a.gif', ['encoder' => 'php']);
        $withShell = TapeToGif::new(['encoder' => 'php'])->renderCassette($cassettePath, $this->dir . '/exec-b.gif', [
            'encoder' => 'php',
            'shell' => 'bash',
            'exec' => true,
        ]);

        $this->assertSame(md5_file($plain), md5_file($withShell), 'shell/exec must not alter a cassette export');
    }

    public function testTheRecordedGridSizesTheCanvasWithoutPixelDims(): void
    {
        // Recorder cassettes carry no pixel dims (widthPx null): the
        // recorded grid alone sizes the canvas — 40x10 cells at 13x44 => 520x440.
        $header = new CassetteHeader(
            version: CassetteHeader::CURRENT_VERSION,
            createdAt: '2026-12-10T00:00:00+00:00',
            cols: 40,
            rows: 10,
            runtime: 'SugarCraft/Vcr',
        );
        $cassette = new Cassette($header, [
            new Event(t: 0.0, kind: EventKind::Output, payload: ['b' => 'x']),
        ]);
        $cassettePath = $this->writeCassette('pty.jsonl', $cassette);

        $written = TapeToGif::new(['encoder' => 'php'])
            ->renderCassette($cassettePath, $this->dir . '/pty.gif', ['encoder' => 'php']);

        $dims = getimagesize($written);
        $this->assertIsArray($dims);
        self::assertSame([520, 440], [(int) $dims[0], (int) $dims[1]], 'the recorded grid alone must size the canvas');
    }

    private function dimensionedCassette(): Cassette
    {
        $header = new CassetteHeader(
            version: CassetteHeader::CURRENT_VERSION,
            createdAt: '2026-12-10T00:00:00+00:00',
            cols: 80,
            rows: 24,
            runtime: 'SugarCraft/Vcr',
            widthPx: 240,
            heightPx: 120,
        );

        return new Cassette($header, [
            new Event(t: 0.0, kind: EventKind::Output, payload: ['b' => 'x']),
        ]);
    }

    private function writeCassette(string $name, Cassette $cassette): string
    {
        $path = $this->dir . '/' . $name;
        (new JsonlFormat())->write($cassette, $path);

        return $path;
    }
}

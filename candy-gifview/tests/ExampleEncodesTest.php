<?php

declare(strict_types=1);

namespace SugarCraft\GifView\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;

/**
 * P3-2c: the demo GIF is built by sugar-animation's GifEncoder now, not by
 * stitching GD's imagegif() output through header surgery. This suite pins
 * the contract the swap relies on:
 *
 *  - the encoder's stream round-trips through the viewer's own intake path
 *    (Decoder::decodeBytes) pixel-exact at a 1:1 grid,
 *  - the authored NETSCAPE 0 loop block decodes to the same forever answer
 *    the old missing-block stream gave (loopCount returns null; the Player
 *    treats null as infinite),
 *  - frame delays ride centiseconds (100 ms frames decode as 10 ticks, 250
 *    ms as 25 — the second arm pins that nothing passes by default),
 *  - whole-frame and dirty-rect streams decode to identical displays (the
 *    encoder's headline differencing law, re-proven over this app's
 *    palette-quantized demo content),
 *  - the example source still shapes through the encoder (a regression back
 *    to GD surgery reddens the source-shape pin).
 */
final class ExampleEncodesTest extends TestCase
{
    private const SIDE = 64;

    public function testTheEncoderStreamRoundTripsPixelExactThroughTheViewerIntake(): void
    {
        $bytes = $this->demoGif();

        $this->assertSame('GIF89a', substr($bytes, 0, 6));

        $frames = iterator_to_array(Decoder::decodeBytes($bytes, self::SIDE, self::SIDE), false);

        $this->assertCount(4, $frames);
        foreach ($frames as $phase => $frame) {
            $this->assertSame(
                $this->demoCells($phase),
                $frame->cells,
                "phase {$phase} decodes cell-for-cell to the painted grid",
            );
        }
    }

    public function testTheAuthoredLoopZeroAnswersTheSameForeverAsTheMissingBlock(): void
    {
        $authored = GifEncoder::new()->withLoops(0)->withDifferencing(false)->encode($this->demoFrames());
        $absent = GifEncoder::new()->withLoops(1)->withDifferencing(false)->encode($this->demoFrames());

        // withLoops(0) emits the NETSCAPE block with a count of 0; the
        // decoder folds that to its own 'forever' answer, and withLoops(1)
        // omits the block entirely — both reach the Player's infinite
        // default, matching the old example's no-loop-block build.
        $this->assertNull(Decoder::loopCount($authored));
        $this->assertNull(Decoder::loopCount($absent));
    }

    public function testFrameDelaysRideCentisecondsNotMilliseconds(): void
    {
        $demo = iterator_to_array(
            Decoder::decodeBytes($this->demoGif(), self::SIDE, self::SIDE),
            false,
        );
        $this->assertSame(10, $demo[0]->delay, 'the 100 ms demo cadence decodes as 10 ticks');

        $slow = GifEncoder::new()->withLoops(1)->withDifferencing(false)->encode($this->demoFrames(250));
        $decoded = iterator_to_array(Decoder::decodeBytes($slow, self::SIDE, self::SIDE), false);

        $this->assertSame(25, $decoded[0]->delay, '250 ms is 25 centiseconds, not 2 and not 250');
    }

    public function testWholeFrameAndDifferencedStreamsDecodeToTheSameDisplay(): void
    {
        $whole = GifEncoder::new()->withLoops(0)->withDifferencing(false)->encode($this->demoFrames());
        $differenced = GifEncoder::new()->withLoops(0)->encode($this->demoFrames());

        $a = iterator_to_array(Decoder::decodeBytes($whole, self::SIDE, self::SIDE), false);
        $b = iterator_to_array(Decoder::decodeBytes($differenced, self::SIDE, self::SIDE), false);

        $this->assertCount(4, $b);
        foreach ($a as $phase => $frame) {
            $this->assertSame($frame->cells, $b[$phase]->cells, "phase {$phase} display survives differencing");
            $this->assertSame($frame->delay, $b[$phase]->delay);
        }
    }

    public function testTheExampleSourceBuildsThroughTheEncoderNotGdSurgery(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../examples/view.php');

        $this->assertStringContainsString(
            'GifEncoder::new()->withLoops(0)->withDifferencing(false)->encode(',
            $source,
        );
        $this->assertStringContainsString('GifFrame::new(', $source);
        $this->assertStringNotContainsString('imagegif', $source, 'the GD-slice build must stay retired');
        $this->assertStringNotContainsString('imagecreate', $source);
    }

    /**
     * candy-gifview-007: `examples/refusals.php` drives the live four-argument
     * `Cli::main()` seam (argv, stdout, stderr, play) and was never run by
     * anything — a signature migration could rot it silently. Run it as a
     * bounded child (timeout(1) wrapper, stdin /dev/null, no tty anywhere, so
     * the tour takes the burst path and the play seam is never needed for
     * real playback) and pin exit 0 plus one refusal line from each of the
     * two live refusal arms. The source-shape assert pins the 4-arg call
     * itself: dropping or retyping the play parameter reddens here (a
     * removed positional parameter alone would still run, so the runtime arm
     * cannot see it — the shape pin can).
     */
    public function testTheRefusalsTourRunsBoundedOffTtyAndPrintsEveryRefusal(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../examples/refusals.php');
        $this->assertStringContainsString(
            'Cli::main($argv, $stdout, $stderr, static fn (): int => 0)',
            $source,
            'the example must keep driving the four-argument play seam the tour is built on',
        );

        [$code, $out, $err] = $this->runBoundedExample('refusals.php');

        $this->assertSame(0, $code, 'the refusal tour must exit 0 off-tty; stderr: ' . $err);
        $this->assertStringContainsString(
            "unknown preset 'densiy'",
            $out,
            'the preset refusal line of the tour is missing from its output',
        );
        $this->assertStringContainsString(
            "could not play '/nonexistent/clip.gif'",
            $out,
            'the missing-file refusal line of the tour is missing from its output',
        );
    }

    /**
     * candy-gifview-007: `examples/version-stamp.php` exercises
     * `PharVersion::normalizeStamp`/`isStampable` against `Cli::TAG_PREFIX`
     * and prints the running-version pair; nothing ran it. Same bounded-child
     * shape as the refusals arm — exit 0, and the stamp table must still show
     * the refusal row (`stampable=no`) and the running-version line. The
     * printed version value itself is deliberately unpinned: `Cli::CURRENT`
     * bumps on release and VersionTest owns that number.
     */
    public function testTheVersionStampTourRunsBoundedAndPrintsItsStampTable(): void
    {
        [$code, $out, $err] = $this->runBoundedExample('version-stamp.php');

        $this->assertSame(0, $code, 'the stamp tour must exit 0; stderr: ' . $err);
        $this->assertStringContainsString(
            'stampable=no',
            $out,
            'the not-a-version refusal row is missing from the stamp table',
        );
        $this->assertStringContainsString(
            'running version:',
            $out,
            'the running-version line is missing from the stamp tour',
        );
    }

    /**
     * Run one example file as a bounded child: `timeout 15 php <abs path>`,
     * stdin from /dev/null, stdout/stderr captured through pipes drained
     * before the close (a full 64 KiB stderr pipe would deadlock it
     * otherwise — same law as VersionTest::stampArchive). The locale
     * variables are nulled for the child so the refusal strings the needles
     * pin stay the `lang/en.php` bytes regardless of the host language.
     *
     * @return array{0:int,1:string,2:string} [exit code, stdout, stderr]
     */
    private function runBoundedExample(string $name): array
    {
        if (\PHP_OS_FAMILY === 'Windows' || \DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('the timeout(1) wrapper is a POSIX tool here.');
        }
        if (!\function_exists('proc_open') || !is_executable('/usr/bin/timeout')) {
            $this->markTestSkipped('proc_open() or the timeout(1) wrapper is unavailable.');
        }

        $script = realpath(__DIR__ . '/../examples/' . $name);
        $this->assertIsString($script, "examples/{$name} must exist to run under the suite");

        $process = proc_open(
            ['timeout', '15', \PHP_BINARY, $script],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            ['LANG' => null, 'LC_ALL' => null, 'LC_MESSAGES' => null],
        );
        $this->assertIsResource($process, "could not start the examples/{$name} child");

        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);

        $this->assertIsString($out);
        $this->assertIsString($err);

        return [$code, $out, $err];
    }

    /**
     * @return list<GifFrame>
     */
    private function demoFrames(int $delayMs = 100): array
    {
        $frames = [];
        for ($phase = 0; $phase < 4; ++$phase) {
            $frames[] = GifFrame::new(self::SIDE, self::SIDE, $this->grid($phase), $delayMs);
        }

        return $frames;
    }

    private function demoGif(): string
    {
        return GifEncoder::new()->withLoops(0)->withDifferencing(false)->encode($this->demoFrames());
    }

    /**
     * @return list<int>
     */
    private function grid(int $phase): array
    {
        $pixels = [];
        for ($y = 0; $y < self::SIDE; ++$y) {
            for ($x = 0; $x < self::SIDE; ++$x) {
                $index = ((intdiv($x, 8) + $phase) % 8) + intdiv($y, 8) * 8;
                $r = (int) (255 * ($index % 8) / 7);
                $g = (int) (255 * intdiv($index, 8) / 7);
                $b = (int) (255 * (($index % 8 + intdiv($index, 8)) % 8) / 7);
                $pixels[] = ($r << 16) | ($g << 8) | $b;
            }
        }

        return $pixels;
    }

    /**
     * @return list<list<array{0:int,1:int,2:int}|null>>
     */
    private function demoCells(int $phase): array
    {
        $cells = [];
        for ($y = 0; $y < self::SIDE; ++$y) {
            $row = [];
            for ($x = 0; $x < self::SIDE; ++$x) {
                $index = ((intdiv($x, 8) + $phase) % 8) + intdiv($y, 8) * 8;
                $row[] = [
                    (int) (255 * ($index % 8) / 7),
                    (int) (255 * intdiv($index, 8) / 7),
                    (int) (255 * (($index % 8 + intdiv($index, 8)) % 8) / 7),
                ];
            }
            $cells[] = $row;
        }

        return $cells;
    }
}

<?php

declare(strict_types=1);

/**
 * Build a tiny synthetic animated GIF in /tmp, then play it through the
 * candy-gifview CLI (Cli::main, the same entry point bin/candy-gifview
 * uses). Keeps the demo self-contained — no binary GIFs in-repo. The
 * temporary file is removed again on shutdown.
 *
 * The byte source is sugar-animation's GifEncoder — per-frame local
 * color tables, host-invariant palette ordering and integer-keyed LZW —
 * replacing the old build that rastered a GD canvas and spliced its GIF
 * output together with header surgery.
 * The loop count is now AUTHORED as a NETSCAPE 0 block; the decoder answers
 * the authored zero with the same forever playback the old missing-block
 * stream produced (null from {@see Decoder::loopCount()}, which the Player
 * treats as infinite). Whole-frame rects ({@see GifEncoder::withDifferencing()})
 * keep the demo's output seek-friendly; the dirty-rect differencing is the
 * encoder's own default and stays exercised by sugar-animation's suite.
 *
 * Any extra arguments are passed to the CLI. Stdin at end of file ends
 * playback at once, and --duration times the run only when stdin is a
 * terminal, so a timed run goes under a pseudo-terminal. The wrapper
 * spelling is OS-family specific because script(1) differs:
 *
 *   php examples/view.php
 *   GNU util-linux script(1):
 *     COLUMNS=80 LINES=24 script -qfec 'php examples/view.php --duration=1' /dev/null
 *   BSD/macOS script(1):
 *     COLUMNS=80 LINES=24 script -q /dev/null php examples/view.php --duration=1
 *
 * Native Windows ships no script(1) at all; everywhere else, a plain
 * `php examples/view.php --duration=1` inside an already-sized terminal
 * (80x24, say) runs the timed demo without any wrapper.
 */
require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;
use SugarCraft\GifView\Cli;

if (extension_loaded('gd') === false) {
    // Encoding needs no GD, but the PLAY half below decodes through the
    // app's GD-backed intake — the refusal stays for the same reason the
    // pre-encoder rewrite example needed its GD writer.
    fwrite(STDERR, "candy-gifview example: ext-gd is required\n");
    exit(1);
}

$path = (string) tempnam(sys_get_temp_dir(), 'sc_gifview_demo_');
register_shutdown_function(static function () use ($path): void {
    @unlink($path);
});

/**
 * Row-major RGB24 raster for phase $phase: an 8x8 grid of color blocks,
 * sliding horizontally — the same 64-color pattern the earlier GD build
 * painted, now expressed as plain ints instead of the old GD-canvas
 * round-trip.
 *
 * @return list<int> 4096 packed 0xRRGGBB values
 */
$grid = static function (int $phase): array {
    $pixels = [];
    for ($y = 0; $y < 64; ++$y) {
        for ($x = 0; $x < 64; ++$x) {
            $index = ((intdiv($x, 8) + $phase) % 8) + intdiv($y, 8) * 8;
            $r = (int) (255 * ($index % 8) / 7);
            $g = (int) (255 * intdiv($index, 8) / 7);
            $b = (int) (255 * (($index % 8 + intdiv($index, 8)) % 8) / 7);
            $pixels[] = ($r << 16) | ($g << 8) | $b;
        }
    }

    return $pixels;
};

// Four frames, 100 ms apart, delays authored through GifFrame so the
// decoder sees them on the Graphic Control Extensions the encoder emits.
$frames = [];
for ($phase = 0; $phase < 4; ++$phase) {
    $frames[] = GifFrame::new(64, 64, $grid($phase), 100);
}

$gif = GifEncoder::new()->withLoops(0)->withDifferencing(false)->encode($frames);
file_put_contents($path, $gif);

exit(Cli::main(array_merge(['candy-gifview', $path], array_slice($argv, 1)), STDOUT, STDERR));

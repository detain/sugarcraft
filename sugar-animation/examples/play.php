<?php

declare(strict_types=1);

/**
 * Build a tiny synthetic ANIMATED GIF in /tmp with the library's own
 * GifEncoder — three frames, a coloured band sliding left-to-right
 * (red, green, blue) across a black field — decode it through the
 * canonical file entry point, and hand the frames to Player. Keeps the
 * demo self-contained: no binary GIFs in-repo, nothing downloaded, and
 * no byte surgery — the shipped encoder is the point of the example
 * (sugar-animation-050).
 *
 *   php examples/play.php
 *
 * Without a controlling terminal (CI probes) it decodes the GIF and
 * prints a one-line summary instead of launching the interactive UI.
 * The decode grid comes from Renderer::adaptiveSize(), which answers its
 * documented 23x80 fallback box on exactly that non-TTY shape
 * (sugar-animation-056).
 */
require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Renderer;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;

if (extension_loaded('gd') === false) {
    fwrite(STDERR, "sugar-animation example: ext-gd is required\n");
    exit(1);
}

// Per-run unique name + shutdown cleanup: the old fixed shared path let two
// runs clobber each other's bytes and left the demo GIF in tmp forever.
$path = sys_get_temp_dir() . '/sugar-animation-demo-' . getmypid() . '-' . bin2hex(random_bytes(6)) . '.gif';
file_put_contents($path, build_demo_gif());
register_shutdown_function(static function () use ($path): void {
    @unlink($path);
});

// The adaptive leg the README recommends: one TTY query sizes BOTH the
// decode grid and the render budget — the grid is fixed at decode time
// (resizing clips), so it must be asked before the walk. reservedRows: 1
// mirrors the Player's own status-line law. adaptiveSize() never answers
// unconstrained — the ?? belts below only name the documented fallback
// axes for the shape the constructor could carry.
$renderer = Renderer::adaptiveSize(reservedRows: 1);
$animation = Decoder::decodeFile(
    $path,
    cellsW: $renderer->cols() ?? Renderer::FALLBACK_COLS,
    cellsH: $renderer->rows() ?? Renderer::FALLBACK_ROWS,
);

if (!stream_isatty(STDOUT)) {
    fwrite(STDOUT, sprintf("decoded %d frame(s)\n", count($animation->frames())));
    exit(0);
}

$player = Player::new($animation->frames(), renderer: $renderer);

(new Program($player, new ProgramOptions(useAltScreen: true)))->run();

/**
 * Paint one GD frame per band colour, snapshot each through
 * GifFrame::fromGdImage(), and let GifEncoder assemble the GIF89a
 * stream — per-frame palettes, LZW, and the NETSCAPE looping extension
 * included. The encoder's default loop count is 0 = forever, the
 * spelling the old hand-spliced bytes carried by hand. GD's
 * imagegif() only ever writes a single-frame GIF; this lib ships an
 * encoder precisely so callers never splice bytes around that limit.
 */
function build_demo_gif(): string
{
    $bandColours = [[255, 0, 0], [0, 255, 0], [0, 0, 255]];
    $frames = [];

    foreach ($bandColours as $k => [$r, $g, $b]) {
        $im = imagecreate(120, 60);
        imagecolorallocate($im, 0, 0, 0);           // index 0: black field
        $ink = imagecolorallocate($im, $r, $g, $b);  // index 1: band colour
        imagefilledrectangle($im, $k * 40, 0, $k * 40 + 39, 59, $ink);
        // 200 ms per frame — the delay the old GCE carried as \x14 ticks.
        $frames[] = GifFrame::fromGdImage($im, delayMs: 200);
        imagedestroy($im);
    }

    return GifEncoder::new()->encode($frames);
}

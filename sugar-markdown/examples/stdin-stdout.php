<?php

declare(strict_types=1);

/**
 * Pipe demo — render Markdown read from stdin to stdout.
 *
 *   $ cat README.md | php examples/stdin-stdout.php
 *
 * The theme comes from the environment ladder — `NO_COLOR` wins, then
 * `GLAMOUR_STYLE` names a stock or bundled theme, else `ansi` — and
 * `--theme` overrides the whole ladder for one run:
 *
 *   $ cat docs/x.md | php examples/stdin-stdout.php --theme=dracula
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;

$themeName = null;
foreach ($argv as $arg) {
    if (preg_match('/^--theme=(.+)$/', $arg, $m)) {
        $themeName = $m[1];
    }
}
if ($themeName === null) {
    // No --theme: honour the environment ladder. NO_COLOR wins over
    // everything, GLAMOUR_STYLE selects a theme, ansi answers otherwise
    // (sugar-markdown-021).
    $theme = Theme::fromEnvironment();
} else {
    // --theme overrides the ladder. Theme::resolve is the single name
    // door: stock byName() first, then the catalog with the bundled slugs
    // (solarized, monokai, github) that byName() does not know.
    $theme = Theme::resolve($themeName);
    if ($theme === null) {
        fwrite(STDERR, "unknown theme '{$themeName}'; using ansi\n");
        $theme = Theme::ansi();
    }
}

// Bounded read: a pipe can carry any size, and the renderer's cost grows
// with what it is given. Past the cap the demo refuses rather than stalling.
const MAX_INPUT_BYTES = 1048576;
$markdown = (string) stream_get_contents(STDIN, MAX_INPUT_BYTES + 1);
if (strlen($markdown) > MAX_INPUT_BYTES) {
    fwrite(STDERR, 'input exceeds ' . MAX_INPUT_BYTES . " bytes; refusing to render\n");
    exit(2);
}
echo (new Renderer($theme))->render($markdown);
echo "\n";

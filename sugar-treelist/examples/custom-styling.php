<?php

declare(strict_types=1);

/**
 * SugarTreelist — custom Prefixer and Suffixer demo.
 *
 * Run: php examples/custom-styling.php
 *
 * Pattern note: prefix()/suffix() returns must be plain text — the Model
 * sweeps control/ANSI bytes and zone sentinels and drops any line break from
 * them before they enter the row, so style through the Model's setters, not
 * through escape sequences here.
 *
 * Reservation note: initPrefixer()/initSuffixer() must declare the cell width
 * your widest emission can carry. Measure it with Width::string() — the same
 * oracle the Model budgets with — because a hand-typed constant desyncs, and
 * neither side of the ambiguous boundary is guessable from the shape. ★ is
 * East-Asian-Ambiguous: this oracle prices it 1 cell, a host that
 * double-charges ambiguous glyphs paints 2. ✦ and ◉ are NOT ambiguous
 * (EAW=Neutral, 1 cell here) — and sitting outside that class buys nothing,
 * since ☰ is EAW=Neutral too yet still costs 2 cells under this very measure.
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\TreeList\{Model, Prefixer, Suffixer};
use SugarCraft\Core\Util\Width;

class StarsPrefixer implements Prefixer {
    public function initPrefixer(
        \Stringable $value, int $currentIndex, int $cursorIndex,
        int $lineOffset, int $width, int $height, int $totalItems
    ): int {
        return Width::string('★  '); // measured, never hand-computed: 3 cells
                                     // under this oracle. ★ is EAW=A, so a host
                                     // that double-charges ambiguous glyphs
                                     // paints 4 where 3 was reserved, and the
                                     // row clamp eats the difference.
    }
    public function prefix(int $currentLine, int $totalLines): string {
        return $currentLine === 0 ? '★  ' : '✦  ';
    }
}

class CursorMarker implements Suffixer {
    private int $itemIndex = 0;
    private int $cursorIndex = 0;
    private int $markerWidth = 0; // measured at init from the widest emission

    public function initSuffixer(
        \Stringable $value, int $currentIndex, int $cursorIndex,
        int $lineOffset, int $width, int $height
    ): int {
        $this->itemIndex   = $currentIndex;
        $this->cursorIndex = $cursorIndex;
        $this->markerWidth = Width::string(' ◉ '); // the width you can emit
        return $this->markerWidth;
    }

    public function suffix(int $currentLine, int $totalLines): string {
        if ($this->itemIndex === $this->cursorIndex && $currentLine === 0) {
            return ' ◉ ';
        }
        return ''; // empty suffix = no padding on this line
    }
}

// Custom-gutter demo: plain new() — Model::tree() would install the Default
// pair this example replaces. (withTreeDefaults() exists for mid-chain use.)
$model = Model::new()
    ->withViewport(80, 25)
    ->withPrefixer(new StarsPrefixer())
    ->withSuffixer(new CursorMarker());

$items = [
    'File: main.php',
    'File: utils.php',
    'File: config.yaml',
    'Directory: src/',
    'Directory: tests/',
];

// Every with*() returns a NEW Model — rebind or the step is lost.
// The batch array door takes plain strings; one clone for the whole set.
$model = $model->withItemsFromArray($items);

echo "=== Custom Prefixer (★) + Suffixer (◉) ===\n";
echo $model->view();

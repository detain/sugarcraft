<?php

declare(strict_types=1);

/**
 * BarChart — vertical and horizontal modes side by side.
 *
 *   php examples/bar.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Charts\BarChart\Bar;
use SugarCraft\Charts\BarChart\BarChart;
use SugarCraft\Charts\Support\ColorLadder;
use SugarCraft\Core\Util\Color;
use SugarCraft\Style\Style;

/**
 * Section headers route through sugar-style wrapped in the lib's own
 * ColorLadder guard, so NO_COLOR=1 (or CLICOLOR=0) emits them as plain
 * text instead of raw SGR — the ladder the README documents governs
 * every emitter, examples included (sugar-charts-041).
 */
$heading = static fn (string $text): string => ColorLadder::guard(
    Style::new()->fg(Color::parse('cyan'))->render($text)
);

$bars = [
    new Bar('Mon', 12),
    new Bar('Tue', 18),
    new Bar('Wed',  9),
    new Bar('Thu', 22),
    new Bar('Fri', 30),
    new Bar('Sat', 14),
    new Bar('Sun',  7),
];

echo $heading('Vertical (default)') . "\n";
echo BarChart::new($bars, 30, 10)->withShowLabels(true)->view() . "\n\n";

echo $heading('Horizontal') . "\n";
echo BarChart::new($bars, 30, 10)
    ->withHorizontal(true)
    ->withShowLabels(true)
    ->view() . "\n";

<?php

declare(strict_types=1);

/**
 * Theme roles — the role→Style registry and the injectable darkness seam.
 *
 *   php examples/theme-roles.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Style\Style;
use SugarCraft\Style\Theme;

// A caller that already knows the polarity (OSC-11 probe, host setting,
// stored preference) picks the palette without touching the environment.
$theme = Theme::for(isDark: true);

// Bind semantic roles once; widgets read them by name instead of each
// re-implementing the theme glue. The role vocabulary is the 13 slot
// names — the same words the typed colour doors speak — and an
// off-roster name refuses at the write, so typos store no orphans.
$theme = $theme
    ->withStyle('primary', Style::new()->bold(true)->foreground($theme->primary))
    ->withStyle('muted', Style::new()->foreground($theme->muted));

$hero = $theme->style('primary') ?? Style::new();
$aside = $theme->style('muted') ?? Style::new();

echo $hero->render('Theme roles') . "\n";
echo $aside->render('Bindings keep widgets free of palette knowledge.') . "\n";

// style() is the lenient value read; hasStyle() is the existence door.
echo 'muted bound: ' . var_export($theme->hasStyle('muted'), true) . "\n";
echo 'cursor bound: ' . var_export($theme->hasStyle('cursor'), true) . "\n";

// Removal is copy-on-write: the original theme keeps its bindings.
$stripped = $theme->withStyle('muted', null);
echo 'muted on the original: ' . var_export($theme->hasStyle('muted'), true) . "\n";
echo 'muted after removal:   ' . var_export($stripped->hasStyle('muted'), true) . "\n";

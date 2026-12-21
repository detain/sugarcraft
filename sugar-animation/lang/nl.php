<?php

/**
 * Dutch translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: bestand niet gevonden: {path}',
    'decoder.no_gd'              => 'sugar-animation: installeer de GD-image-extensie (ext-gd) om GIFs te decoderen - .ansi-kunstafspeling heeft het niet nodig',
    'decoder.not_gif'            => 'sugar-animation: geen GIF-bestand',
    'decoder.unreadable'         => 'sugar-animation: kan bestand niet lezen: {path}',
    'decoder.input_too_large'    => 'sugar-animation: bestand te groot (maximaal {max})',
    'decoder.not_a_file' => 'sugar-animation: geen bestand: {path}',
    'decoder.too_many_frames' => 'sugar-animation: te veel frames (maximaal {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: totale cel-budget overschreden (maximaal {max} cellen)',
    'decoder.grid_too_large'     => 'sugar-animation: celraster te groot (maximaal {max} cellen)',
    'decoder.grid_too_small'     => 'sugar-animation: afmetingen van celraster moeten positief zijn',
    'decoder.truncated'          => 'sugar-animation: afgebroken GIF',
    'decoder.screen_too_large'   => 'sugar-animation: GIF-schermafmetingen overschrijden maximum ({max} pixels)',
    'decoder.screen_too_small'   => 'sugar-animation: GIF-schermafmetingen moeten positief zijn',
    'artlibrary.not_a_directory' => 'sugar-animation: is geen map: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: kan map niet oplijsten: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: kan kunstbestand niet lezen: {path}',
    'ansiart.read_failed'        => 'sugar-animation: lezen van kunstbestand mislukt: {path}',
    'player.status' => 'Kader {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Spatie pauze   {arrows} Stap   d Voorkeuze   q Afsluiten',
    'player.no_frames' => '(geen frames)',
    'player.quit_hint' => 'q Afsluiten',
    'player.playing' => 'speelt af',
    'player.paused' => 'gepauzeerd',
    'player.preset.solid' => 'Vlak',
    'player.preset.density' => 'Dichtheid',
    'ansiart.too_large' => 'sugar-animation: .ansi-invoer te groot (maximaal {max})',
    'ansiart.height_mismatch' => 'sugar-animation: herbetekeningkader declareert {declared} rijen maar tekent {painted}',
];

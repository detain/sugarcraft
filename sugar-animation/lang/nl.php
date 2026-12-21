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

    'ansiart.empty' => 'sugar-animation: lege bytestring, niets te ontleden',
    'ansiart.split_failed' => 'sugar-animation: framesplitsing mislukt (PCRE-fout)',
    'ansiart.no_renderable' => 'sugar-animation: geen renderbare cellen gevonden in de bytestring',
    'ansiart.too_many_cells' => 'sugar-animation: te veel cellen (maximaal {max} cellen)',
    'ansiart.frame_out_of_range' => 'sugar-animation: frame {frame} buiten bereik 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount moet >= 1 zijn, gekregen {value}',
    'artloop.cycle_overflow' => 'sugar-animation: ArtLoop-cyclus loopt over naar een niet-eindige duur (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: ArtLoop-cyclus zou nooit voortgang maken (frameSeconds en pauseSeconds zijn nul)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds moet eindig zijn, gekregen {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds moet >= 0 zijn, gekregen {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} moet eindig zijn, gekregen {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} moet >= 0 zijn, gekregen {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary onbekende dieptetag \'{tag}\' (verwacht tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng moet een int in 0..{max} teruggeven',
    'player.poll_interval' => 'sugar-animation: Player::{method}() vereist een positief eindig poll-interval (seconden) of null, gekregen {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() vereist een positief eindig poll-interval (seconden) of null; de vertraging-closure gaf {value} terug.',
    'player.start_index' => 'sugar-animation: Player-startindex {index} buiten bereik voor {count} frame(s)',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() vereist een positieve eindige fps, gekregen {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() vereist een positief eindig aantal seconden, gekregen {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() vereist null of een aantal afspelens >= 1, gekregen {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() vereist een niet-negatief aantal lussen (0 = oneindig), gekregen {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() vereist een aantal lussen niet groter dan {max} (het NETSCAPE-veld is 16-bits; 0 = oneindig), gekregen {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() vereist minstens één frame.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() frame {index} is {width}x{height}, maar elk frame moet overeenkomen met het eerste frame ({first}x{second}).',
];

<?php

/**
 * Czech translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: soubor nenalezen: {path}',
    'decoder.no_gd'              => 'sugar-animation: nainstalujte rozšíření GD (ext-gd) pro dekódování GIF - přehrávání .ansi umění ho nepotřebuje',
    'decoder.not_gif'            => 'sugar-animation: není soubor GIF',
    'decoder.unreadable'         => 'sugar-animation: soubor nelze přečíst: {path}',
    'decoder.input_too_large'    => 'sugar-animation: soubor je příliš velký (nejvýše {max})',
    'decoder.not_a_file' => 'sugar-animation: nejedná se o soubor: {path}',
    'decoder.too_many_frames' => 'sugar-animation: příliš mnoho snímků (nejvýše {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: celkový rozpočet buněk překročen (nejvýše {max} buněk)',
    'decoder.grid_too_large'     => 'sugar-animation: mřížka buněk je příliš velká (nejvýše {max} buněk)',
    'decoder.grid_too_small'     => 'sugar-animation: rozměry mřížky buněk musí být kladné',
    'decoder.truncated'          => 'sugar-animation: zkrácený soubor GIF',
    'decoder.screen_too_large'   => 'sugar-animation: rozměry obrazovky GIF překračují maximum ({max} pixelů)',
    'decoder.screen_too_small'   => 'sugar-animation: rozměry obrazovky GIF musí být kladné',
    'artlibrary.not_a_directory' => 'sugar-animation: není adresář: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: adresář nelze vypsat: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: soubor umění nelze přečíst: {path}',
    'ansiart.read_failed'        => 'sugar-animation: přečtení souboru umění selhalo: {path}',
    'player.status' => 'Snímek {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Mezera pauza   {arrows} Krok   d Předvolba   q Konec',
    'player.no_frames' => '(žádné snímky)',
    'player.quit_hint' => 'q Konec',
    'player.playing' => 'přehrává',
    'player.paused' => 'pozastaveno',
    'player.preset.solid' => 'Plný',
    'player.preset.density' => 'Hustota',
    'ansiart.too_large' => 'sugar-animation: vstup .ansi je příliš velký (maximálně {max})',
    'ansiart.height_mismatch' => 'sugar-animation: rámec překreslení deklaruje {declared} řádků, ale vykresluje {painted}',
];

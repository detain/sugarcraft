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

    'ansiart.empty' => 'sugar-animation: prázdný řetězec bajtů, nic ke zpracování',
    'ansiart.split_failed' => 'sugar-animation: rozdělení rámců selhalo (chyba PCRE)',
    'ansiart.no_renderable' => 'sugar-animation: v řetězci bajtů nenalezeny žádné vykreslitelné buňky',
    'ansiart.too_many_cells' => 'sugar-animation: příliš mnoho buněk (maximálně {max} buněk)',
    'ansiart.frame_out_of_range' => 'sugar-animation: rámec {frame} mimo rozsah 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount musí být >= 1, získáno {value}',
    'artloop.cycle_overflow' => 'sugar-animation: cyklus ArtLoop přeteče do nekonečné délky trvání (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: cyklus ArtLoop by se nikdy neposunul (frameSeconds i pauseSeconds jsou nula)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds musí být konečný, získáno {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds musí být >= 0, získáno {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} musí být konečný, získáno {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} musí být >= 0, získáno {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary neznámá značka hloubky \'{tag}\' (očekáváno tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng musí vrátit int v rozsahu 0..{max}',
    'player.poll_interval' => 'sugar-animation: Player::{method}() vyžaduje kladnou konečnou periodu dotazu (sekundy) nebo null, získáno {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() vyžaduje kladnou konečnou periodu dotazu (sekundy) nebo null; closure zdržení vrátila {value}.',
    'player.start_index' => 'sugar-animation: startovní index Playeru {index} mimo rozsah pro {count} rámců',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() vyžaduje kladné konečné fps, získáno {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() vyžaduje kladný konečný počet sekund, získáno {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() vyžaduje null nebo počet přehrávání >= 1, získáno {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() vyžaduje nezáporný počet smyček (0 = nekonečno), získáno {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() vyžaduje počet smyček nejvýše {max} (pole NETSCAPE je 16bitové; 0 = nekonečno), získáno {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() vyžaduje alespoň jeden rámec.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() rámec {index} je {width}x{height}, ale každý rámec musí odpovídat prvnímu ({first}x{second}).',
];

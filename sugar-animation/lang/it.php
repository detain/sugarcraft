<?php

/**
 * Italian translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: file non trovato: {path}',
    'decoder.no_gd'              => 'sugar-animation: installa l\'estensione GD (ext-gd) per decodificare i GIF - la riproduzione di arte .ansi non la necessita',
    'decoder.not_gif'            => 'sugar-animation: non è un GIF',
    'decoder.unreadable'         => 'sugar-animation: impossibile leggere il file: {path}',
    'decoder.input_too_large'    => 'sugar-animation: file troppo grande (massimo {max})',
    'decoder.not_a_file' => 'sugar-animation: non è un file: {path}',
    'decoder.too_many_frames' => 'sugar-animation: troppi frame (massimo {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: budget totale di celle superato (massimo {max} celle)',
    'decoder.grid_too_large'     => 'sugar-animation: griglia di celle troppo grande (massimo {max} celle)',
    'decoder.grid_too_small'     => 'sugar-animation: le dimensioni della griglia devono essere positive',
    'decoder.truncated'          => 'sugar-animation: GIF troncato',
    'decoder.screen_too_large'   => 'sugar-animation: le dimensioni dello schermo del GIF superano il massimo ({max} pixel)',
    'decoder.screen_too_small'   => 'sugar-animation: le dimensioni dello schermo GIF devono essere positive',
    'artlibrary.not_a_directory' => 'sugar-animation: non è una directory: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: impossibile elencare la directory: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: impossibile leggere il file d\'arte: {path}',
    'ansiart.read_failed'        => 'sugar-animation: lettura del file d\'arte fallita: {path}',
    'player.status' => 'Fotogramma {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Spazio pausa   {arrows} Passo   d Predefiniti   q Esci',
    'player.no_frames' => '(nessun fotogramma)',
    'player.quit_hint' => 'q Esci',
    'player.playing' => 'riproduzione',
    'player.paused' => 'in pausa',
    'player.preset.solid' => 'Pieno',
    'player.preset.density' => 'Densità',
    'ansiart.too_large' => 'sugar-animation: input .ansi troppo grande (massimo {max})',
    'ansiart.height_mismatch' => 'sugar-animation: il frame di ridisegno dichiara {declared} righe ma ne dipinge {painted}',
];

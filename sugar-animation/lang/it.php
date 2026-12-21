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

    'ansiart.empty' => 'sugar-animation: stringa di byte vuota, nulla da analizzare',
    'ansiart.split_failed' => 'sugar-animation: divisione dei frame fallita (errore PCRE)',
    'ansiart.no_renderable' => 'sugar-animation: nessuna cella renderizzabile trovata nella stringa di byte',
    'ansiart.too_many_cells' => 'sugar-animation: troppe celle (massimo {max} celle)',
    'ansiart.frame_out_of_range' => 'sugar-animation: frame {frame} fuori intervallo 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount deve essere >= 1, ricevuto {value}',
    'artloop.cycle_overflow' => 'sugar-animation: il ciclo ArtLoop tracima in una durata non finita (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: il ciclo ArtLoop non avanzerebbe mai (frameSeconds e pauseSeconds entrambi zero)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds deve essere finito, ricevuto {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds deve essere >= 0, ricevuto {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} deve essere finito, ricevuto {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} deve essere >= 0, ricevuto {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary tag di profondità sconosciuto \'{tag}\' (atteso tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng deve restituire un int in 0..{max}',
    'player.poll_interval' => 'sugar-animation: Player::{method}() richiede un intervallo di sondaggio positivo e finito (secondi) o null, ricevuto {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() richiede un intervallo di sondaggio positivo e finito (secondi) o null; la closure di ritardo ha restituito {value}.',
    'player.start_index' => 'sugar-animation: indice iniziale Player {index} fuori intervallo per {count} frame',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() richiede fps positivi e finiti, ricevuto {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() richiede un numero di secondi positivo e finito, ricevuto {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() richiede null o un numero di riproduzioni >= 1, ricevuto {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() richiede un numero di cicli non negativo (0 = infinito), ricevuto {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() richiede un numero di cicli non superiore a {max} (il campo NETSCAPE è a 16 bit; 0 = infinito), ricevuto {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() richiede almeno un frame.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() il frame {index} è {width}x{height}, ma ogni frame deve corrispondere al primo ({first}x{second}).',
];

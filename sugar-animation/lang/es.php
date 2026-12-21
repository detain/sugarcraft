<?php

/**
 * Spanish translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: archivo no encontrado: {path}',
    'decoder.no_gd'              => 'sugar-animation: instala la extensión GD (ext-gd) para decodificar GIF; la reproducción de arte .ansi no la necesita',
    'decoder.not_gif'            => 'sugar-animation: no es un GIF',
    'decoder.unreadable'         => 'sugar-animation: no se puede leer el archivo: {path}',
    'decoder.input_too_large'    => 'sugar-animation: archivo demasiado grande (máximo {max})',
    'decoder.not_a_file' => 'sugar-animation: no es un archivo: {path}',
    'decoder.too_many_frames' => 'sugar-animation: demasiados fotogramas (máximo {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: presupuesto total de celdas superado (máximo {max} celdas)',
    'decoder.grid_too_large'     => 'sugar-animation: cuadrícula de celdas demasiado grande (máximo {max} celdas)',
    'decoder.grid_too_small'     => 'sugar-animation: las dimensiones de la cuadrícula deben ser positivas',
    'decoder.truncated'          => 'sugar-animation: GIF truncado',
    'decoder.screen_too_large'   => 'sugar-animation: las dimensiones de pantalla del GIF exceden el máximo ({max} píxeles)',
    'decoder.screen_too_small'   => 'sugar-animation: las dimensiones de pantalla GIF deben ser positivas',
    'artlibrary.not_a_directory' => 'sugar-animation: no es un directorio: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: no se puede listar el directorio: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: no se puede leer el archivo de arte: {path}',
    'ansiart.read_failed'        => 'sugar-animation: fallo al leer el archivo de arte: {path}',
    'player.status' => 'Cuadro {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Espacio pausa   {arrows} Paso   d Preajuste   q Salir',
    'player.no_frames' => '(sin cuadros)',
    'player.quit_hint' => 'q Salir',
    'player.playing' => 'reproduciendo',
    'player.paused' => 'en pausa',
    'player.preset.solid' => 'Sólido',
    'player.preset.density' => 'Densidad',
    'ansiart.too_large' => 'sugar-animation: entrada .ansi demasiado grande (máximo {max})',
    'ansiart.height_mismatch' => 'sugar-animation: el marco de redibujado declara {declared} filas pero pinta {painted}',

    'ansiart.empty' => 'sugar-animation: cadena de bytes vacía, nada que analizar',
    'ansiart.split_failed' => 'sugar-animation: fallo al dividir los fotogramas (error de PCRE)',
    'ansiart.no_renderable' => 'sugar-animation: no se encontraron células renderizables en la cadena de bytes',
    'ansiart.too_many_cells' => 'sugar-animation: demasiadas células (máximo {max} células)',
    'ansiart.frame_out_of_range' => 'sugar-animation: fotograma {frame} fuera de rango 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount debe ser >= 1, se recibió {value}',
    'artloop.cycle_overflow' => 'sugar-animation: el ciclo de ArtLoop desborda a una duración no finita (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: el ciclo de ArtLoop nunca avanzaría (frameSeconds y pauseSeconds son cero)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds debe ser finito, se recibió {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds debe ser >= 0, se recibió {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} debe ser finito, se recibió {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} debe ser >= 0, se recibió {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary etiqueta de profundidad desconocida \'{tag}\' (se esperaba tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng debe devolver un int en 0..{max}',
    'player.poll_interval' => 'sugar-animation: Player::{method}() requiere un intervalo de sondeo positivo y finito (segundos) o null, se recibió {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() requiere un intervalo de sondeo positivo y finito (segundos) o null; la closure de retardo devolvió {value}.',
    'player.start_index' => 'sugar-animation: índice inicial de Player {index} fuera de rango para {count} fotogramas',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() requiere unos fps positivos y finitos, se recibió {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() requiere un número de segundos positivo y finito, se recibió {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() requiere null o un número de reproducciones >= 1, se recibió {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() requiere un número de bucles no negativo (0 = infinito), se recibió {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() requiere un número de bucles no mayor que {max} (el campo NETSCAPE es de 16 bits; 0 = infinito), se recibió {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() requiere al menos un fotograma.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() el fotograma {index} es {width}x{height}, pero cada fotograma debe coincidir con el primero ({first}x{second}).',
];

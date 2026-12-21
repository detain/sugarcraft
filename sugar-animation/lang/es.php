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
];

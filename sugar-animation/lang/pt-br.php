<?php

/**
 * Brazilian Portuguese translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: arquivo não encontrado: {path}',
    'decoder.no_gd'              => 'sugar-animation: instale a extensão GD (ext-gd) para decodificar GIFs - a reprodução de arte .ansi não precisa dela',
    'decoder.not_gif'            => 'sugar-animation: não é um GIF',
    'decoder.unreadable'         => 'sugar-animation: não é possível ler o arquivo: {path}',
    'decoder.input_too_large'    => 'sugar-animation: arquivo grande demais (máximo {max})',
    'decoder.not_a_file' => 'sugar-animation: não é um arquivo: {path}',
    'decoder.too_many_frames' => 'sugar-animation: muitos quadros (máximo {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: orçamento total de células excedido (máximo {max} células)',
    'decoder.grid_too_large'     => 'sugar-animation: grade de células grande demais (máximo {max} células)',
    'decoder.grid_too_small'     => 'sugar-animation: as dimensões da grade devem ser positivas',
    'decoder.truncated'          => 'sugar-animation: GIF truncado',
    'decoder.screen_too_large'   => 'sugar-animation: as dimensões da tela do GIF excedem o máximo ({max} pixels)',
    'decoder.screen_too_small'   => 'sugar-animation: as dimensões de tela GIF devem ser positivas',
    'artlibrary.not_a_directory' => 'sugar-animation: não é um diretório: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: não é possível listar o diretório: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: não é possível ler o arquivo de arte: {path}',
    'ansiart.read_failed'        => 'sugar-animation: falha ao ler o arquivo de arte: {path}',
    'player.status' => 'Quadro {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Espaço pausa   {arrows} Passo   d Predefinição   q Sair',
    'player.no_frames' => '(sem quadros)',
    'player.quit_hint' => 'q Sair',
    'player.playing' => 'reproduzindo',
    'player.paused' => 'em pausa',
    'player.preset.solid' => 'Sólido',
    'player.preset.density' => 'Densidade',
    'ansiart.too_large' => 'sugar-animation: entrada .ansi grande demais (máximo {max})',
    'ansiart.height_mismatch' => 'sugar-animation: o quadro de redesenho declara {declared} linhas mas pinta {painted}',
];

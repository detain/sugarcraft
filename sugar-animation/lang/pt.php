<?php

/**
 * Portuguese translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: ficheiro não encontrado: {path}',
    'decoder.no_gd'              => 'sugar-animation: instale a extensão GD (ext-gd) para decodificar GIFs - a reprodução de arte .ansi não precisa dela',
    'decoder.not_gif'            => 'sugar-animation: não é um GIF',
    'decoder.unreadable'         => 'sugar-animation: não é possível ler o ficheiro: {path}',
    'decoder.input_too_large'    => 'sugar-animation: ficheiro demasiado grande (máximo {max})',
    'decoder.not_a_file' => 'sugar-animation: não é um ficheiro: {path}',
    'decoder.too_many_frames' => 'sugar-animation: demasiados fotogramas (máximo {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: orçamento total de células excedido (máximo {max} células)',
    'decoder.grid_too_large'     => 'sugar-animation: grelha de células grande demais (máximo {max} células)',
    'decoder.grid_too_small'     => 'sugar-animation: as dimensões da grelha devem ser positivas',
    'decoder.truncated'          => 'sugar-animation: GIF truncado',
    'decoder.screen_too_large'   => 'sugar-animation: as dimensões da tela do GIF excedem o máximo ({max} pixels)',
    'decoder.screen_too_small'   => 'sugar-animation: as dimensões de tela GIF devem ser positivas',
    'artlibrary.not_a_directory' => 'sugar-animation: não é um diretório: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: não é possível listar o diretório: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: não é possível ler o ficheiro de arte: {path}',
    'ansiart.read_failed'        => 'sugar-animation: falha ao ler o ficheiro de arte: {path}',
    'player.status' => 'Quadro {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Espaço pausa   {arrows} Passo   d Predefinição   q Sair',
    'player.no_frames' => '(sem quadros)',
    'player.quit_hint' => 'q Sair',
    'player.playing' => 'a reproduzir',
    'player.paused' => 'em pausa',
    'player.preset.solid' => 'Sólido',
    'player.preset.density' => 'Densidade',
    'ansiart.too_large' => 'sugar-animation: entrada .ansi demasiado grande (máximo {max})',
    'ansiart.height_mismatch' => 'sugar-animation: a moldura de redesenho declara {declared} linhas mas pinta {painted}',

    'ansiart.empty' => 'sugar-animation: sequência de bytes vazia, nada para analisar',
    'ansiart.split_failed' => 'sugar-animation: falha na divisão de quadros (erro de PCRE)',
    'ansiart.no_renderable' => 'sugar-animation: nenhuma célula renderizável encontrada na sequência de bytes',
    'ansiart.too_many_cells' => 'sugar-animation: células demais (máximo {max} células)',
    'ansiart.frame_out_of_range' => 'sugar-animation: quadro {frame} fora do intervalo 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount deve ser >= 1, obtido {value}',
    'artloop.cycle_overflow' => 'sugar-animation: o ciclo do ArtLoop transborda para uma duração não finita (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: o ciclo do ArtLoop nunca avançaria (frameSeconds e pauseSeconds ambos zero)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds deve ser finito, obtido {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds deve ser >= 0, obtido {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} deve ser finito, obtido {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} deve ser >= 0, obtido {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary etiqueta de profundidade desconhecida \'{tag}\' (esperado tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng deve devolver um int em 0..{max}',
    'player.poll_interval' => 'sugar-animation: Player::{method}() exige um intervalo de consulta positivo e finito (segundos) ou null, obtido {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() exige um intervalo de consulta positivo e finito (segundos) ou null; a closure de atraso devolveu {value}.',
    'player.start_index' => 'sugar-animation: índice inicial do Player {index} fora do intervalo para {count} quadro(s)',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() exige fps positivo e finito, obtido {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() exige um número de segundos positivo e finito, obtido {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() exige null ou um número de reproduções >= 1, obtido {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() exige uma contagem de ciclos não negativa (0 = infinito), obtido {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() exige uma contagem de ciclos não maior que {max} (o campo NETSCAPE é de 16 bits; 0 = infinito), obtido {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() exige pelo menos um quadro.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() o quadro {index} é {width}x{height}, mas cada quadro deve corresponder ao primeiro ({first}x{second}).',
];

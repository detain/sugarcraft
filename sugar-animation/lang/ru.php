<?php

/**
 * Russian translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: файл не найден: {path}',
    'decoder.no_gd'              => 'sugar-animation: установите расширение GD (ext-gd) для декодирования GIF — воспроизведение .ansi-арта он не требует',
    'decoder.not_gif'            => 'sugar-animation: не GIF-файл',
    'decoder.unreadable'         => 'sugar-animation: не удаётся прочитать файл: {path}',
    'decoder.input_too_large'    => 'sugar-animation: файл слишком большой (максимум {max})',
    'decoder.not_a_file' => 'sugar-animation: это не файл: {path}',
    'decoder.too_many_frames' => 'sugar-animation: слишком много кадров (максимум {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: общий лимит ячеек превышен (максимум {max} ячеек)',
    'decoder.grid_too_large'     => 'sugar-animation: сетка ячеек слишком большая (максимум {max} ячеек)',
    'decoder.grid_too_small'     => 'sugar-animation: размеры сетки ячеек должны быть положительными',
    'decoder.truncated'          => 'sugar-animation: усечённый GIF',
    'decoder.screen_too_large'   => 'sugar-animation: размеры экрана GIF превышают максимум ({max} пикселей)',
    'decoder.screen_too_small'   => 'sugar-animation: размеры экрана GIF должны быть положительными',
    'artlibrary.not_a_directory' => 'sugar-animation: это не каталог: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: не удаётся получить список каталога: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: не удаётся прочитать файл арта: {path}',
    'ansiart.read_failed'        => 'sugar-animation: сбой чтения файла арта: {path}',
    'player.status' => 'Кадр {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Пробел пауза   {arrows} Шаг   d Пресет   q Выход',
    'player.no_frames' => '(нет кадров)',
    'player.quit_hint' => 'q Выход',
    'player.playing' => 'воспроизведение',
    'player.paused' => 'пауза',
    'player.preset.solid' => 'Сплошной',
    'player.preset.density' => 'Плотность',
    'ansiart.too_large' => 'sugar-animation: входные данные .ansi слишком велики (максимум {max})',
    'ansiart.height_mismatch' => 'sugar-animation: кадр перерисовки объявляет {declared} строк, но рисует {painted}',

    'ansiart.empty' => 'sugar-animation: пустая байтовая строка, нечего разбирать',
    'ansiart.split_failed' => 'sugar-animation: не удалось разделить кадры (ошибка PCRE)',
    'ansiart.no_renderable' => 'sugar-animation: в байтовой строке не найдено отрисовываемых ячеек',
    'ansiart.too_many_cells' => 'sugar-animation: слишком много ячеек (максимум {max} ячеек)',
    'ansiart.frame_out_of_range' => 'sugar-animation: кадр {frame} вне диапазона 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount должен быть >= 1, получено {value}',
    'artloop.cycle_overflow' => 'sugar-animation: цикл ArtLoop переполняется в неконечную длительность (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: цикл ArtLoop никогда не продвигался бы (frameSeconds и pauseSeconds равны нулю)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds должен быть конечным, получено {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds должен быть >= 0, получено {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} должен быть конечным, получено {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} должен быть >= 0, получено {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary неизвестная метка глубины \'{tag}\' (ожидалось tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng должен вернуть int в диапазоне 0..{max}',
    'player.poll_interval' => 'sugar-animation: Player::{method}() требует положительный конечный интервал опроса (секунды) или null, получено {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() требует положительный конечный интервал опроса (секунды) или null; замыкание задержки вернуло {value}.',
    'player.start_index' => 'sugar-animation: начальный индекс Player {index} вне диапазона для {count} кадров',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() требует положительное конечное значение fps, получено {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() требует положительное конечное число секунд, получено {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() требует null или число повторов >= 1, получено {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() требует неотрицательное число циклов (0 = бесконечно), получено {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() требует число циклов не более {max} (поле NETSCAPE 16-битное; 0 = бесконечно), получено {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() требует хотя бы один кадр.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() кадр {index} имеет {width}x{height}, но каждый кадр должен совпадать с первым ({first}x{second}).',
];

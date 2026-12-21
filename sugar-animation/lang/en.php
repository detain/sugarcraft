<?php

/**
 * English (default) translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: no such file: {path}',
    'decoder.no_gd'              => 'sugar-animation: install the GD image extension (ext-gd) to decode GIFs - .ansi art playback does not need it',
    'decoder.not_gif'            => 'sugar-animation: not a GIF',
    'decoder.unreadable'         => 'sugar-animation: cannot read file: {path}',
    'decoder.input_too_large'    => 'sugar-animation: file is too large (maximum {max})',
    'decoder.not_a_file' => 'sugar-animation: not a file: {path}',
    'decoder.too_many_frames' => 'sugar-animation: too many frames (maximum {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: total cell budget exceeded (maximum {max} cells)',
    'decoder.grid_too_large'     => 'sugar-animation: cell grid too large (maximum {max} cells)',
    'decoder.grid_too_small'     => 'sugar-animation: cell grid dimensions must be positive',
    'decoder.truncated'          => 'sugar-animation: truncated GIF',
    'decoder.screen_too_large'   => 'sugar-animation: GIF screen dimensions exceed maximum ({max} pixels)',
    'decoder.screen_too_small'   => 'sugar-animation: GIF screen dimensions must be positive',
    'artlibrary.not_a_directory' => 'sugar-animation: not a directory: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: cannot list directory: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: cannot read art file: {path}',
    'ansiart.read_failed'        => 'sugar-animation: failed to read art file: {path}',
    'player.status' => 'frame {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'space pause   {arrows} step   d preset   q quit',
    'player.no_frames' => '(no frames)',
    'player.quit_hint' => 'q quit',
    'player.playing' => 'playing',
    'player.paused' => 'paused',
    'player.preset.solid' => 'solid',
    'player.preset.density' => 'density',
    'ansiart.too_large' => 'sugar-animation: .ansi input too large (maximum {max})',
    'ansiart.height_mismatch' => 'sugar-animation: redraw frame declares {declared} rows but paints {painted}',

    'ansiart.empty' => 'sugar-animation: empty byte string, nothing to parse',
    'ansiart.split_failed' => 'sugar-animation: frame split failed (PCRE error)',
    'ansiart.no_renderable' => 'sugar-animation: no renderable cells found in byte string',
    'ansiart.too_many_cells' => 'sugar-animation: too many cells (maximum {max} cells)',
    'ansiart.frame_out_of_range' => 'sugar-animation: frame {frame} out of range 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount must be >= 1, got {value}',
    'artloop.cycle_overflow' => 'sugar-animation: ArtLoop cycle overflows to a non-finite duration (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: ArtLoop cycle would never advance (frameSeconds and pauseSeconds both zero)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds must be finite, got {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds must be >= 0, got {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} must be finite, got {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} must be >= 0, got {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary unknown depth tag \'{tag}\' (expected tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng must return an int in 0..{max}',
    'player.poll_interval' => 'sugar-animation: Player::{method}() requires a positive finite poll interval (seconds) or null, got {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() requires a positive finite poll interval (seconds) or null; the delay closure returned {value}.',
    'player.start_index' => 'sugar-animation: Player start index {index} out of range for {count} frame(s)',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() requires a positive finite fps, got {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() requires a positive finite number of seconds, got {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() requires null or a play count >= 1, got {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() requires a non-negative loop count (0 = infinite), got {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() requires a loop count no greater than {max} (the NETSCAPE field is 16-bit; 0 = infinite), got {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() requires at least one frame.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() frame {index} is {width}x{height}, but every frame must match the first frame ({first}x{second}).',
];

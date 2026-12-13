<?php

declare(strict_types=1);

return [
    // Input validation
    'input.invalid_arrow' => 'Invalid arrow direction: {dir}',
    'input.ticks_factory_required' => 'ticks() requires a tick factory: the harness cannot guess your lib tick class, and the harness TickMsg matches nothing in models that ship their own; pass factory: static fn (int $i, float $s) => new YourTickMsg($s)',
    'input.key_not_single_cluster' => 'key() takes exactly one grapheme cluster, got: {chars}',

    // Golden file operations
    'golden.write_failed' => 'Failed to write golden file {path}: {reason}',
    'golden.read_failed' => 'Failed to read golden file {path}: {reason}',
    'golden.exists' => 'Golden file already exists at {path}; use GoldenFile::update() to re-baseline deliberately',
    'golden.untrusted_link' => 'Golden path {path} is a symbolic link; refusing to read or write through it',
    'golden.path_traversal' => 'Golden path escapes the fixtures directory: {path}',

    // Tape recorder operations
    'tape.write_failed' => 'Failed to write tape file {path}: {reason}',
    'tape.forbidden_substitution' => 'VHS rewrites double-brace key tokens inside quoted Type content, so caller text must never carry a double-open-brace or double-close-brace sequence — a tape could otherwise steer keys the demo never pressed (refused value: {value})',
    'tape.untrusted_link' => 'Refusing to write a tape through a symlink: {path}',
    'tape.header_conflict' => 'header() was already emitted with a different set — emitted: {emitted}; attempted: {attempted}',
    'tape.bad_sleep' => 'sleep() needs a finite non-negative delay, got: {seconds}',
    'tape.bad_typing_speed' => 'header() typingSpeed needs a finite non-negative delay, got: {seconds}',
    'tape.parse_unterminated' => 'Tape line opens a quoted value that never closes: {line}',
    'tape.parse_trailing' => 'Tape line carries content after the closing quote: {line}',
    'tape.parse_bad_escape' => 'Tape line carries an escape the recorder never emits: {line}',
    // SugarCraft\Testing\Concerns\TemporaryDirectoryTrait
    'concerns.scratch_create_failed' => 'TemporaryDirectoryTrait: could not create scratch directory {path}',
    'concerns.link_detected' => 'TemporaryDirectoryTrait: refusing to wipe {path} — the scratch path itself is a symlink',
    'concerns.outside_temp' => 'TemporaryDirectoryTrait: refusing to wipe {path} — it does not resolve inside {root}',
    'concerns.opendir_failed' => 'TemporaryDirectoryTrait: cannot open {path} for cleanup',
    // SugarCraft\Testing\Snapshot\Assertions
    'assertions.row_not_utf8' => 'assertCellGrid(): row {row} is not valid UTF-8; a raw-byte row cannot address cells.',

    // ProgramSimulator errors
    'simulator.cmd_loop_overflow' => 'Cmd message loop exceeded {max} cycles',
    'simulator.pump_overflow' => 'pump() exceeded {max} queue iterations — a Batch/Sequence/TickRequest producer is re-enqueueing forever without ever reaching an update leg',
    'simulator.configure_after_send' => 'configure (with*) must happen before the first addMsgs(): this handle already carries sent messages, and a with*() clone would silently lose them — configure a fresh handle, or addMsgs() on the configured one',
    'simulator.exec_unsupported' => 'The simulator cannot dispatch an ExecRequest: exec suspends the process onto a real terminal, and the simulator has none',
    'simulator.window_size_unarmed' => 'The simulator cannot resolve Cmd::windowSize(): arm a size with withWindowSize() first, the way Program reports its own terminal size',
    'simulator.batch_member_not_closure' => '{class} carries a non-closure member ({type}); batch members must be Closures here, exactly as production scheduleCmd() types them',
    'simulator.tick_delay_invalid' => 'A scheduled tick needs a finite non-negative delay to place it on the virtual clock; got {seconds}',
    'simulator.tick_overflow' => 'Tick drain exceeded {max} fired ticks — a tick whose produced message re-arms a tick forever never reaches a sent message',
    'simulator.frame_cap_invalid' => 'Frame cap must be at least 1; got {max}',

    'clock.start_invalid' => 'VirtualClock::new() needs a finite start instant, got: {seconds}',
    'clock.advance_invalid' => 'Virtual time movement needs a finite non-negative number of seconds, got: {seconds}',
    'clock.advance_to_past' => 'VirtualClock refuses to move backwards: now is {now}, requested {requested} — a model has already reacted to the skipped time',

    // Graphics decoders (SugarCraft\Testing\Graphics)
    'graphics.detect.unknown_protocol' => 'Stream does not introduce a recognized graphics protocol (Sixel/Kitty/iTerm2)',
    'graphics.gd.unavailable' => 'The GD extension is required to materialize this image',
    'graphics.grid.degenerate_raster' => 'A PixelGrid with zero width or zero height has no pixels to rasterize — refusing to materialize a misleading 1x1 canvas',
    'graphics.image_too_large' => 'Image declares {width}x{height} pixels, exceeding the {max}-pixel decode budget',
    'graphics.payload_not_image' => 'The decoded payload is not a readable image',
    'graphics.grid.ragged_rows' => 'Pixel grid row {row} has {got} cells but the first row declared {expected}',
    'graphics.iterm2.non_numeric_parameter' => 'iTerm2 argument "{key}" must be a non-negative integer, got "{value}"',
    'graphics.kitty.non_numeric_parameter' => 'Kitty control parameter "{key}" must be an integer, got "{value}"',

    'graphics.sixel.missing_dcs_header' => 'Sixel stream is missing its DCS header (ESC P)',
    'graphics.sixel.unterminated' => 'Sixel stream is missing its ST terminator (ESC \\)',
    'graphics.sixel.missing_introducer_q' => 'Sixel DCS is missing the "q" color-space introducer',
    'graphics.sixel.missing_raster_declaration' => 'Sixel stream is missing its raster size declaration (")',
    'graphics.sixel.bad_raster' => 'Sixel raster declaration has a non-positive width or height',
    'graphics.sixel.bad_color_introducer' => 'Sixel color introducer (#) is malformed (bad register number or truncated color)',
    'graphics.sixel.unknown_color_space' => 'Sixel color space model {model} is not supported (expected RGB)',
    'graphics.sixel.undefined_color' => 'Sixel selects undefined color register {index}',
    'graphics.sixel.rle_missing_count' => 'Sixel repeat introducer (!) is missing its repeat count',
    'graphics.sixel.rle_missing_data' => 'Sixel repeat introducer (!) is missing its data character',
    'graphics.sixel.unexpected_char' => 'Sixel stream has unexpected character "{char}"',
    'graphics.sixel.color_not_selected' => 'Sixel data appeared before a color register was selected',
    'graphics.sixel.rle_oversize' => 'Sixel run exceeds the declared raster width of {width}',
    'graphics.sixel.raster_overflow' => 'Sixel band overruns the declared raster height of {height}',
    'graphics.sixel.raster_too_large' => 'Sixel declares a {width}x{height} raster, exceeding the {max}-cell decode budget',
    'graphics.sixel.number_overflow' => 'Sixel numeric literal "{value}" is longer than {max} digits',
    'graphics.sixel.color_component_out_of_range' => 'Sixel color component {value} exceeds the 0..100 percent range',

    'graphics.kitty.missing_begin' => 'Kitty stream has no graphics transmit (ESC P q or ESC _ G)',
    'graphics.kitty.unterminated_begin' => 'Kitty transmit header is not closed by ST (ESC \\)',
    'graphics.kitty.missing_end' => 'Kitty transmit is missing its m=0 end marker',
    'graphics.kitty.bad_chunk' => 'Kitty data chunk is malformed (expected m=<0|1>,<base64>)',
    'graphics.kitty.chunk_after_end' => 'Kitty chunk follows an m=0 (final) chunk — only the last chunk of a transmission may carry m=0',
    'graphics.kitty.chunk_alignment' => 'Kitty intermediate chunk carries {len} characters — chunk boundaries must fall on unpadded 4-character base64 quanta',
    'graphics.kitty.invalid_base64' => 'Kitty payload is not valid base64',
    'graphics.kitty.decompress_failed' => 'Kitty zlib payload failed to inflate',
    'graphics.kitty.decompress_too_large' => 'Kitty o=z payload inflates beyond the {max}-byte decode budget',
    'graphics.kitty.no_payload' => 'Kitty image {id} carries no payload data',
    'graphics.kitty.payload_not_image' => 'Kitty payload does not decode to a readable image',
    'graphics.kitty.unterminated_apc' => 'Kitty APC transmit is not closed by ST or BEL',
    'graphics.kitty.bad_parameter' => 'Kitty control parameter "{token}" is not a key=value pair',

    'graphics.iterm2.missing_osc' => 'iTerm2 stream is missing its OSC 1337 introducer',
    'graphics.iterm2.unterminated' => 'iTerm2 sequence is missing its BEL or ST terminator',
    'graphics.iterm2.missing_separator' => 'iTerm2 File= sequence is missing the ":" data separator',
    'graphics.iterm2.invalid_base64' => 'iTerm2 payload is not valid base64',
    'graphics.iterm2.no_payload' => 'iTerm2 sequence carries no image payload data',
    'graphics.iterm2.payload_not_image' => 'iTerm2 payload does not decode to a readable image',
    'graphics.iterm2.bad_parameter' => 'iTerm2 argument "{token}" is not a key=value pair',
];

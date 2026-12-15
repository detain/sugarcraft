<?php

declare(strict_types=1);

/**
 * English (default) translations for sugar-log.
 *
 * @return array<string, string>
 */
return [
    'logger.fatal' => 'fatal log: {message}',
    'logger.invalid_stream' => 'stream must be a valid resource',
    'logger.unwritable_stream' => 'stream is not writable',
    'logger.unwritable_path' => "log path '{path}' is not a regular file",
    'psrbridge.not_string' => 'Log level must be one of the PSR-3 LogLevel constants; got {got}',
    'psrbridge.unknown_level' => 'Unknown log level \'{level}\'; expected one of the PSR-3 LogLevel constants',
    'parts.unknown' => 'unknown log line part(s): {parts}',
    'parts.duplicate' => 'duplicate log line part(s): {parts}',
    'log.fatal_error' => 'Fatal error',
    'log.fatal_parse' => 'Parse error',
    'log.fatal_core' => 'Core error',
    'log.fatal_compile' => 'Compile error',
    'log.fatal_user' => 'User error',
    'log.fatal_shutdown' => 'Shutdown error',
    'logger.unopenable_stream' => 'cannot open log file \'{path}\'',
    'reader.negative_count' => 'tail count must be zero or more; got {count}',
    'reader.unreadable' => 'cannot read log file \'{path}\'',
    'rotator.non_positive_bytes' => 'rotation byte bound must be greater than zero; got {value}',
    'rotator.negative_keep' => 'rotated generations to keep must be zero or more; got {value}',
    'rotator.rotate_failed' => 'cannot rotate log file \'{path}\'',
    'viewer.not_positive' => '{name} must be greater than zero; got {value}',
    'window.growth_too_small' => '{name} must be 2 or more; got {value}',
];

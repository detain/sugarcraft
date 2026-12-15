<?php

/**
 * Czech translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'fatální log: {message}',
    'logger.invalid_stream' => 'stream musí být platný zdroj',
    'logger.unwritable_stream' => 'stream není zapisovatelný',
    'logger.unwritable_path' => "cesta k protokolu '{path}' není běžný soubor",
    'psrbridge.not_string' => 'Úroveň protokolu musí být jedna z konstant PSR-3 LogLevel; zadáno {got}',
    'psrbridge.unknown_level' => 'Neznámá úroveň protokolu \'{level}\'; očekávána jedna z konstant PSR-3 LogLevel',
    'parts.unknown' => 'neznámé části řádku protokolu: {parts}',
    'parts.duplicate' => 'duplicitní části řádku protokolu: {parts}',
    'log.fatal_error' => 'Závažná chyba',
    'log.fatal_parse' => 'Chyba analýzy',
    'log.fatal_core' => 'Chyba jádra',
    'log.fatal_compile' => 'Chyba kompilace',
    'log.fatal_user' => 'Uživatelská chyba',
    'log.fatal_shutdown' => 'Chyba ukončení',
    'logger.unopenable_stream' => 'nelze otevřít soubor protokolu \'{path}\'',
    'reader.negative_count' => 'počet řádků musí být nula nebo více; zadáno {count}',
    'reader.unreadable' => 'nelze číst soubor protokolu \'{path}\'',
    'rotator.non_positive_bytes' => 'limit rotace v bajtech musí být větší než 0; zadáno {value}',
    'rotator.negative_keep' => 'počet zachovaných generací rotace musí být 0 nebo více; zadáno {value}',
    'rotator.rotate_failed' => 'nelze rotovat soubor protokolu \'{path}\'',
    'viewer.not_positive' => '{name} musí být větší než nula; zadáno {value}',
    'window.growth_too_small' => '{name} musí být 2 nebo více; zadáno {value}',
];

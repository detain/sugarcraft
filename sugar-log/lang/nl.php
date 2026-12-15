<?php

/**
 * Dutch translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'fataal log: {message}',
    'logger.invalid_stream' => 'De stream moet een geldige bron zijn',
    'logger.unwritable_stream' => 'De stream is niet schrijfbaar',
    'logger.unwritable_path' => "Het logpad '{path}' is geen gewoon bestand",
    'psrbridge.not_string' => 'Het logniveau moet een van de PSR-3 LogLevel-constanten zijn; gekregen {got}',
    'psrbridge.unknown_level' => 'Onbekend logniveau \'{level}\'; verwacht een van de PSR-3 LogLevel-constanten',
    'parts.unknown' => 'onbekende logregelonderdelen: {parts}',
    'parts.duplicate' => 'dubbele logregelonderdelen: {parts}',
    'log.fatal_error' => 'Fatale fout',
    'log.fatal_parse' => 'Parseerfout',
    'log.fatal_core' => 'Corefout',
    'log.fatal_compile' => 'Compileerfout',
    'log.fatal_user' => 'Gebruikersfout',
    'log.fatal_shutdown' => 'Stopfout',
    'logger.unopenable_stream' => 'logbestand \'{path}\' kan niet geopend worden',
    'reader.negative_count' => 'aantal regels moet nul of meer zijn; ontvangen {count}',
    'reader.unreadable' => 'logbestand \'{path}\' kan niet gelezen worden',
    'rotator.non_positive_bytes' => 'de rotatiegrens in bytes moet groter dan nul zijn; ontvangen {value}',
    'rotator.negative_keep' => 'te bewaren rotatiegeneraties moeten nul of meer zijn; ontvangen {value}',
    'rotator.rotate_failed' => 'logbestand \'{path}\' kan niet geroteerd worden',
    'viewer.not_positive' => '{name} moet groter dan nul zijn; ontvangen {value}',
    'window.growth_too_small' => '{name} moet 2 of meer zijn; ontvangen {value}',
];

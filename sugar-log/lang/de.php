<?php

/**
 * German translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'Fatales Protokoll: {message}',
    'logger.invalid_stream' => 'Der Stream muss eine gültige Ressource sein',
    'logger.unwritable_stream' => 'Der Stream ist nicht beschreibbar',
    'logger.unwritable_path' => "Der Protokollpfad '{path}' ist keine reguläre Datei",
    'psrbridge.not_string' => 'Die Protokollstufe muss eine der PSR-3-LogLevel-Konstanten sein; erhalten {got}',
    'psrbridge.unknown_level' => 'Unbekannte Protokollstufe „{level}“; erwartet wurde eine der PSR-3-LogLevel-Konstanten',
    'parts.unknown' => 'unbekannte Protokollzeilen-Teile: {parts}',
    'parts.duplicate' => 'doppelte Protokollzeilen-Teile: {parts}',
    'log.fatal_error' => 'Schwerwiegender Fehler',
    'log.fatal_parse' => 'Parse-Fehler',
    'log.fatal_core' => 'Core-Fehler',
    'log.fatal_compile' => 'Compile-Fehler',
    'log.fatal_user' => 'Benutzerfehler',
    'log.fatal_shutdown' => 'Shutdown-Fehler',
    'logger.unopenable_stream' => 'Protokolldatei \'{path}\' kann nicht geöffnet werden',
    'reader.negative_count' => 'Zeilenanzahl muss null oder mehr sein; erhalten {count}',
    'reader.unreadable' => 'Protokolldatei \'{path}\' kann nicht gelesen werden',
    'rotator.non_positive_bytes' => 'Rotations-Begrenzung in Byte muss größer als null sein; erhalten {value}',
    'rotator.negative_keep' => 'Anzahl der bei der Rotation zu behaltenden Generationen muss 0 oder größer sein; erhalten {value}',
    'rotator.rotate_failed' => 'Protokolldatei \'{path}\' kann nicht rotiert werden',
    'viewer.not_positive' => '{name} muss größer als null sein; erhalten {value}',
    'window.growth_too_small' => '{name} muss 2 oder größer sein; erhalten {value}',
];

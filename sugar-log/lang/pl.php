<?php

/**
 * Polish translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'log śmiertelny: {message}',
    'logger.invalid_stream' => 'Strumień musi być prawidłowym zasobem',
    'logger.unwritable_stream' => 'Strumień nie jest zapisywalny',
    'logger.unwritable_path' => "Ścieżka logu '{path}' nie jest zwykłym plikiem",
    'psrbridge.not_string' => 'Poziom logowania musi być jedną ze stałych PSR-3 LogLevel; otrzymano {got}',
    'psrbridge.unknown_level' => 'Nieznany poziom logowania \'{level}\'; oczekiwano jednej ze stałych PSR-3 LogLevel',
    'parts.unknown' => 'nieznane części linii logowania: {parts}',
    'parts.duplicate' => 'zduplikowane części linii logowania: {parts}',
    'log.fatal_error' => 'Błąd krytyczny',
    'log.fatal_parse' => 'Błąd parsowania',
    'log.fatal_core' => 'Błąd rdzenia',
    'log.fatal_compile' => 'Błąd kompilacji',
    'log.fatal_user' => 'Błąd użytkownika',
    'log.fatal_shutdown' => 'Błąd zamykania',
    'logger.unopenable_stream' => 'nie można otworzyć pliku dziennika \'{path}\'',
    'reader.negative_count' => 'liczba wierszy musi wynosić zero lub więcej; otrzymano {count}',
    'reader.unreadable' => 'nie można odczytać pliku dziennika \'{path}\'',
    'rotator.non_positive_bytes' => 'limit bajtów rotacji musi być większy od zera; otrzymano {value}',
    'rotator.negative_keep' => 'liczba pokoleń rotacji do zachowania musi wynosić co najmniej zero; otrzymano {value}',
    'rotator.rotate_failed' => 'nie można wykonać rotacji pliku dziennika \'{path}\'',
    'viewer.not_positive' => '{name} musi być większe od zera; otrzymano {value}',
    'window.growth_too_small' => '{name} musi wynosić co najmniej 2; otrzymano {value}',
];

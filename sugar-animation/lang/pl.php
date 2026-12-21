<?php

/**
 * Polish translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: nie znaleziono pliku: {path}',
    'decoder.no_gd'              => 'sugar-animation: zainstaluj rozszerzenie GD (ext-gd) aby dekodować GIF-y - odtwarzanie sztuki .ansi go nie wymaga',
    'decoder.not_gif'            => 'sugar-animation: to nie jest plik GIF',
    'decoder.unreadable'         => 'sugar-animation: nie można odczytać pliku: {path}',
    'decoder.input_too_large'    => 'sugar-animation: plik jest zbyt duży (maksymalnie {max})',
    'decoder.not_a_file' => 'sugar-animation: to nie jest plik: {path}',
    'decoder.too_many_frames' => 'sugar-animation: zbyt wiele klatek (maksymalnie {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: łączny limit komórek przekroczony (maksymalnie {max} komórek)',
    'decoder.grid_too_large'     => 'sugar-animation: siatka komórek zbyt duża (maksymalnie {max} komórek)',
    'decoder.grid_too_small'     => 'sugar-animation: wymiary siatki komórek muszą być dodatnie',
    'decoder.truncated'          => 'sugar-animation: skrócony plik GIF',
    'decoder.screen_too_large'   => 'sugar-animation: wymiary ekranu GIF przekraczają maksimum ({max} pikseli)',
    'decoder.screen_too_small'   => 'sugar-animation: wymiary ekranu GIF muszą być dodatnie',
    'artlibrary.not_a_directory' => 'sugar-animation: to nie katalog: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: nie można wyświetlić zawartości katalogu: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: nie można odczytać pliku sztuki: {path}',
    'ansiart.read_failed'        => 'sugar-animation: odczyt pliku sztuki nie powiódł się: {path}',
    'player.status' => 'Klatka {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Spacja pauza   {arrows} Krok   d Preset   q Wyjdź',
    'player.no_frames' => '(brak klatek)',
    'player.quit_hint' => 'q Wyjdź',
    'player.playing' => 'odtwarza',
    'player.paused' => 'wstrzymana',
    'player.preset.solid' => 'Pełny',
    'player.preset.density' => 'Gęstość',
    'ansiart.too_large' => 'sugar-animation: dane wejściowe .ansi są zbyt duże (maksymalnie {max})',
    'ansiart.height_mismatch' => 'sugar-animation: klatka przemalowania deklaruje {declared} wierszy, ale rysuje {painted}',

    'ansiart.empty' => 'sugar-animation: pusty ciąg bajtów, nie ma czego analizować',
    'ansiart.split_failed' => 'sugar-animation: podział klatek nie powiódł się (błąd PCRE)',
    'ansiart.no_renderable' => 'sugar-animation: nie znaleziono renderowalnych komórek w ciągu bajtów',
    'ansiart.too_many_cells' => 'sugar-animation: zbyt wiele komórek (maksymalnie {max} komórek)',
    'ansiart.frame_out_of_range' => 'sugar-animation: klatka {frame} poza zakresem 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount musi być >= 1, otrzymano {value}',
    'artloop.cycle_overflow' => 'sugar-animation: cykl ArtLoop przelewa się do nieskończonego czasu trwania (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: cykl ArtLoop nigdy by się nie posunął (frameSeconds i pauseSeconds wynoszą zero)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds musi być skończone, otrzymano {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds musi być >= 0, otrzymano {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} musi być skończone, otrzymano {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} musi być >= 0, otrzymano {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary nieznana etykieta głębi \'{tag}\' (oczekiwano tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng musi zwrócić int w zakresie 0..{max}',
    'player.poll_interval' => 'sugar-animation: Player::{method}() wymaga dodatniego skończonego interwału odpytywania (sekundy) lub null, otrzymano {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() wymaga dodatniego skończonego interwału odpytywania (sekundy) lub null; domknięcie opóźnienia zwróciło {value}.',
    'player.start_index' => 'sugar-animation: indeks początkowy Player {index} poza zakresem dla {count} klatek',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() wymaga dodatniego skończonego fps, otrzymano {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() wymaga dodatniej skończonej liczby sekund, otrzymano {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() wymaga null lub liczby odtworzeń >= 1, otrzymano {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() wymaga nieujemnej liczby pętli (0 = nieskończoność), otrzymano {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() wymaga liczby pętli nie większej niż {max} (pole NETSCAPE ma 16 bitów; 0 = nieskończoność), otrzymano {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() wymaga co najmniej jednej klatki.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() klatka {index} ma {width}x{height}, ale każda klatka musi pasować do pierwszej ({first}x{second}).',
];

<?php

/**
 * Polish translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: nierozpoznana flaga '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: nieoczekiwany argument '{arg}' - można podać co najwyżej jeden plik wejściowy",
    'cli.unknown_theme'         => "candy-codeshot: nieznany motyw '{name}'. Znane: dark, light, dracula, tokyo-night, nord lub ścieżka do pliku motywu JSON",
    'cli.theme_file_unreadable' => "candy-codeshot: plik motywu '{path}' nie mógł zostać odczytany jako prawidłowy motyw JSON",
    'cli.theme_not_regular_file'  => "candy-codeshot: ścieżka motywu '{path}' nie jest zwykłym plikiem",
    'cli.theme_too_large'         => "candy-codeshot: plik motywu '{path}' przekracza limit {limit} bajtów; wczytanie odrzucone",
    'cli.theme_no_recognized_keys' => "candy-codeshot: plik motywu '{path}' nie zawierał żadnego klucza rozpoznawanego przez oba formaty motywów — renderowanie z wbudowanymi wartościami domyślnymi",
    'cli.unknown_window_style'  => "candy-codeshot: nieznany styl okna '{style}'. Znane: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: nieznany format '{format}'. Znane: svg, png",
    'cli.gd_required'           => 'candy-codeshot: ext-gd jest wymagany do wyjścia PNG',
    'cli.gd_image_failed'       => 'candy-codeshot: nie udało się utworzyć obrazu',
    'cli.gd_write_failed'       => 'candy-codeshot: nie udało się zapisać pliku PNG',
    'cli.font_not_found'        => "candy-codeshot: nie znaleziono pliku czcionki: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' nie jest prawidłowym plikiem czcionki (oczekiwano TTF, OTF, WOFF lub WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: nieprawidłowy format podświetlenia '{format}'. Użyj start:koniec (np. 3:7) lub start:koniec:#kolor (np. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: nie można odczytać danych wejściowych z pliku '{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot: nie można odczytać danych ze stdin',
    'cli.input_too_large'       => 'candy-codeshot: dane wejściowe przekraczają limit {limit}; odczyt odrzucony',
    'cli.path_outside_cwd'      => "candy-codeshot: ścieżka '{path}' jest poza bieżącym katalogiem roboczym (użyj --unsafe-paths, aby zezwolić)",
    'cli.write_failed'          => "candy-codeshot: nie można zapisać do '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} wymaga wartości",
    'cli.bad_number'            => "candy-codeshot: {option} oczekuje liczby całkowitej nieujemnej, otrzymano '{value}'",
    'cli.png_ignores'           => "candy-codeshot: wyjście PNG ignoruje opcje tylko-SVG: {options} (użyj --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot: odrzucono podświetlenie '{spec}': {reason}",
    'cli.format_mismatch'       => "candy-codeshot: format wyjściowy '{format}' nie pasuje do rozszerzenia '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - renderuje kod lub wyjście terminala do zrzutu SVG albo PNG

Użycie:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Wartości flag są osobnymi argumentami: "--theme dracula", a nie "--theme=dracula"
(postać "=" jest odrzucana jako nierozpoznana flaga).

Opcje:
  --theme <nazwa|plik>    Nazwa motywu (dark, light, dracula, tokyo-night, nord) lub plik motywu JSON (domyślnie: dark)
  --padding <n>           Margines wokół treści (domyślnie: 24)
  --no-window             Ukryj wystrój okna (sygnalizator, pasek tytułu)
  --no-shadow             Wyłącz cień
  --no-border             Ukryj ramkę
  --line-numbers          Pokaż numery linii
  --border-radius <n>     Promień rogów (domyślnie: 8; tylko SVG)
  --window-style <styl>   Styl okna: macos, windows-terminal, iterm, hyper, none (domyślnie: macos)
  --ligatures             Włącz ligatury (font-variant-ligatures: normal; tylko SVG)
  --font <ścieżka>        Ścieżka do pliku czcionki TTF/OTF/WOFF/WOFF2 do osadzenia w SVG (tylko SVG)
  --unsafe-paths          Zezwól na ścieżki wejścia/--font/--output/--theme poza CWD
  --highlight <start:koniec[:kolor]>
                          Podświetl linie start:koniec z opcjonalnym kolorem (domyślny kolor: kolor podświetlenia motywu; tylko SVG)
  --format <svg|png>      Format wyjściowy (domyślnie: svg; png wymaga ext-gd)
  -t, --type <język>      Wymuś język podświetlania składni (domyślnie: nazwa pliku, shebang, treść)
  -o, --output <ścieżka>  Zapisz wyjście do pliku zamiast na stdout
  -h, --help              Pokaż ten komunikat pomocy
  -v, --version           Wypisz wersję i zakończ

Uwagi:
  Ścieżki wejścia, --font, --output i --theme muszą pozostać w bieżącym katalogu roboczym,
  chyba że podano --unsafe-paths. Wyjście PNG ignoruje opcje tylko-SVG i zgłasza
  każdą odrzuconą opcję na stderr. PNG bez pliku --output jest odrzucany,
  gdy stdout jest terminalem; interaktywne odczytywanie stdin wyświetla
  powiadomienie i czeka na Ctrl-D.
  Pojedyncze "-" oznacza stdin (to i tak domyślny tryb bez pliku); pojedyncze "--" kończy
  przetwarzanie opcji, a każdy następny token jest argumentem. Wartości theme i window-style są
  porównywane bez względu na wielkość liter i podkreślenia ("Tokyo_Night" i "tokyo-night" wybierają ten sam motyw).

Kody wyjścia:
  0  sukces
  1  błąd I/O (nieczytelne wejście, niezapisywalne wyjście, brakujący autoload)
  2  błąd użycia lub wejścia (zła flaga, brak wartości, błędny numer, nieznany motyw/format/styl, odrzucona ścieżka lub czcionka, odrzucone podświetlenie, katalog jako wejście, za duże wejście, brak ext-gd, odmowa PNG do terminala, odrzucenie podczas renderowania)

Przykłady:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: ścieżka wejściowa "{path}" jest katalogiem - podaj plik albo prześlij przez stdin',
    'cli.png_to_tty'            => 'candy-codeshot: odmowa zapisu surowych bajtów PNG na terminal (użyj --output <plik.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: czytam ze stdin - podaj plik lub prześlij dane (Ctrl-D kończy)',
    'cli.render_failed'         => 'candy-codeshot: renderowanie nie powiodło się: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: wyjście {format} jest zbyt duże ({width} x {height} = {pixels} pikseli; limit {cap}). Zmniejsz treść, margines lub liczbę linii.',
    'cli.font_too_large'        => 'candy-codeshot: plik czcionki zbyt duży do osadzenia: {size} bajtów przekracza limit {cap} ({path})',
];

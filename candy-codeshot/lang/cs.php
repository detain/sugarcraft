<?php

/**
 * Czech translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: neznámý příznak '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: neočekávaný argument '{arg}' - jako vstup lze zadat nejvýše jeden soubor",
    'cli.unknown_theme'         => "candy-codeshot: neznámé téma '{name}'. Známá: dark, light, dracula, tokyo-night, nord, nebo cesta k souboru tématu JSON",
    'cli.theme_file_unreadable' => "candy-codeshot: soubor tématu '{path}' nelze přečíst jako platné téma JSON",
    'cli.theme_not_regular_file'  => "candy-codeshot: cesta motivu '{path}' není normální soubor",
    'cli.theme_too_large'         => "candy-codeshot: soubor motivu '{path}' překračuje limit {limit} bajtů; načtení zamítnuto",
    'cli.theme_no_recognized_keys' => "candy-codeshot: soubor tématu '{path}' neobsahuje žádný klíč, který by rozpoznal některý formát témat — kreslení s vestavěnými výchozími hodnotami",
    'cli.unknown_window_style'  => "candy-codeshot: neznámý styl okna '{style}'. Známé: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: neznámý formát '{format}'. Známé: svg, png",
    'cli.gd_required'           => 'candy-codeshot: ext-gd je vyžadován pro výstup PNG',
    'cli.gd_image_failed'       => 'candy-codeshot: obrázek se nepodařilo vytvořit',
    'cli.gd_write_failed'       => 'candy-codeshot: soubor PNG se nepodařilo zapsat',
    'cli.font_not_found'        => "candy-codeshot: soubor písma nenalezen: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' není platný soubor písma (očekáváno TTF, OTF, WOFF nebo WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: neplatný formát zvýraznění '{format}'. Použijte start:konec (např. 3:7) nebo start:konec:#barva (např. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: nelze číst vstup ze souboru '{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot: nelze číst ze stdinu',
    'cli.input_too_large'       => 'candy-codeshot: vstup překračuje limit {limit}; čtení zamítnuto',
    'cli.path_outside_cwd'      => "candy-codeshot: cesta '{path}' je mimo aktuální pracovní adresář (povolte pomocí --unsafe-paths)",
    'cli.write_failed'          => "candy-codeshot: nelze zapisovat do '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} vyžaduje hodnotu",
    'cli.bad_number'            => "candy-codeshot: {option} očekává nezáporné celé číslo, obdrženo '{value}'",
    'cli.png_ignores'           => "candy-codeshot: výstup PNG ignoruje pouze-SVG volby: {options} (použijte --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot: zvýraznění '{spec}' zamítnuto: {reason}",
    'cli.format_mismatch'       => "candy-codeshot: formát výstupu '{format}' neodpovídá příponě souboru '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - vykreslí kód nebo terminálový výstup do SVG či PNG screenshotu

Použití:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Hodnoty příznaků jsou samostatné argumenty: "--theme dracula", ne "--theme=dracula"
(tvar "=" je odmítnut jako neznámý příznak).

Volby:
  --theme <název|soubor>  Název tématu (dark, light, dracula, tokyo-night, nord) nebo soubor tématu JSON (výchozí: dark)
  --padding <n>           odsazení kolem obsahu (výchozí: 24)
  --no-window             Skrýt výzdobu okna (světla, titulek)
  --no-shadow             Vypnout stín
  --no-border             Skrýt rámeček
  --line-numbers          Zobrazit čísla řádků
  --border-radius <n>     Poloměr rohů (výchozí: 8; pouze SVG)
  --window-style <styl>   Styl okna: macos, windows-terminal, iterm, hyper, none (výchozí: macos)
  --ligatures             Povolit ligatury (font-variant-ligatures: normal; pouze SVG)
  --font <cesta>          Cesta ke souboru písma TTF/OTF/WOFF/WOFF2 pro vložení do SVG (pouze SVG)
  --unsafe-paths          Povolit cesty vstupu/--font/--output/--theme mimo CWD
  --highlight <start:konec[:barva]>
                          Zvýraznit řádky start:konec s volitelnou barvou (výchozí barva: zvýrazňovací barva tématu; pouze SVG)
  --format <svg|png>      Formát výstupu (výchozí: svg; png vyžaduje ext-gd)
  -t, --type <jazyk>      Vynutit jazyk zvýraznění syntaxe (výchozí: název souboru, shebang, obsah)
  -o, --output <cesta>    Zapsat výstup do souboru místo na stdout
  -h, --help              Zobrazit tuto nápovědu
  -v, --version           Vypsat verzi a skončit

Poznámky:
  Cesty vstupu, --font, --output a --theme musí zůstat uvnitř aktuálního pracovního adresáře,
  pokud není zadáno --unsafe-paths. Výstup PNG ignoruje výše uvedené pouze-SVG
  volby a každou vynechanou volbu oznámí na stderr. PNG bez souboru
  --output je odmítnuto, když je stdout terminál; interaktivní čtení ze
  stdin zobrazí oznámení a čeká na Ctrl-D.
  Samotné „-“ značí stdin (bez souboru tak jako tak výchozí); samotné „--“ ukončuje zpracování voleb a
  každý další token je operand. Hodnoty theme a window-style se porovnávají bez rozdílu
  velikosti písmen a podtržení („Tokyo_Night“ i „tokyo-night“ volí stejné téma).

Návratové kódy:
  0  úspěch
  1  chyba I/O (nečitelný vstup, nezapisovatelný výstup, chybějící autoload)
  2  chyba použití nebo vstupu (neznámý příznak, chybějící hodnota, neplatné číslo, neznámé téma/formát/styl, zamítnutá cesta nebo písmo, zamítnuté zvýraznění, adresář jako vstup, vstup nad limit, chybějící ext-gd, zamítnut výstup PNG do terminálu, zamítnutí při vykreslování)

Příklady:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: vstupní cesta "{path}" je adresář - zadejte soubor, nebo vstup převeďte přes stdin',
    'cli.png_to_tty'            => 'candy-codeshot: odmítám zapisovat surová PNG data do terminálu (použijte --output <soubor.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: čtu ze stdin - zadejte soubor nebo převeďte vstup (Ctrl-D ukončí)',
    'cli.render_failed'         => 'candy-codeshot: vykreslení selhalo: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: výstup {format} je příliš velký ({width} x {height} = {pixels} pixelů; limit {cap}). Zmenšte obsah, odsazení nebo počet řádků.',
    'cli.font_too_large'        => 'candy-codeshot: font je příliš velký na vložení: {size} bytů překračuje limit {cap} ({path})',
];

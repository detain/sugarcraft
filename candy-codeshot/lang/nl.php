<?php

/**
 * Dutch translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: onbekende vlag '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: onverwacht argument '{arg}' - maximaal één invoerbestand",
    'cli.unknown_theme'         => "candy-codeshot: onbekend thema '{name}'. Bekend: dark, light, dracula, tokyo-night, nord of een pad naar een JSON-themabestand",
    'cli.theme_file_unreadable' => "candy-codeshot: temabestand '{path}' kon niet als geldig JSON-thema worden gelezen",
    'cli.theme_not_regular_file'  => "candy-codeshot: het themapad '{path}' is geen regulier bestand",
    'cli.theme_too_large'         => "candy-codeshot: het themabestand '{path}' overschrijdt de limiet van {limit} bytes; laden geweigerd",
    'cli.theme_no_recognized_keys' => "candy-codeshot: temabestand '{path}' bevatte geen sleutels die een van beide themadialekten herkent — weergave met ingebouwde standaardwaarden",
    'cli.unknown_window_style'  => "candy-codeshot: onbekende vensterstijl '{style}'. Bekend: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: onbekend formaat '{format}'. Bekend: svg, png",
    'cli.gd_required'           => 'candy-codeshot: ext-gd is vereist voor PNG-uitvoer',
    'cli.gd_image_failed'       => 'candy-codeshot: de afbeelding kon niet worden gemaakt',
    'cli.gd_write_failed'       => 'candy-codeshot: de PNG kon niet worden geschreven',
    'cli.font_not_found'        => "candy-codeshot: lettertypebestand niet gevonden: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' is geen geldig lettertypebestand (verwacht TTF, OTF, WOFF of WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: ongeldig markeringformaat '{format}'. Gebruik begin:einde (bijv. 3:7) of begin:einde:#kleur (bijv. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: kan invoer uit '{path}' niet lezen",
    'cli.read_failed_stdin'     => 'candy-codeshot: kan stdin niet lezen',
    'cli.input_too_large'       => 'candy-codeshot: invoer overschrijdt de limiet van {limit}; lezen geweigerd',
    'cli.path_outside_cwd'      => "candy-codeshot: pad '{path}' valt buiten de huidige werkmap (gebruik --unsafe-paths om dit toe te staan)",
    'cli.write_failed'          => "candy-codeshot: kan niet schrijven naar '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} vereist een waarde",
    'cli.bad_number'            => "candy-codeshot: {option} verwacht een niet-negatief geheel getal, gekregen '{value}'",
    'cli.png_ignores'           => "candy-codeshot: PNG-uitvoer negeert SVG-only-opties: {options} (gebruik --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot: markering '{spec}' geweigerd: {reason}",
    'cli.format_mismatch'       => "candy-codeshot: uitvoerformaat '{format}' komt niet overeen met de extensie van '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - render code of terminaluitvoer als SVG- of PNG-screenshot

Gebruik:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Vlagwaarden zijn aparte argumenten: "--theme dracula", niet "--theme=dracula"
(de "=" vorm wordt geweigerd als onbekende vlag).

Opties:
  --theme <naam|bestand>  Themanaam (dark, light, dracula, tokyo-night, nord) of een JSON-bestand met een thema (standaard: dark)
  --padding <n>           Ruimte rond de inhoud (standaard: 24)
  --no-window             Verberg vensterchroom (verkeerslichten, titelbalk)
  --no-shadow             slagschad uitschakelen
  --no-border             Verberg kader
  --line-numbers          Laat regelnummers zien
  --border-radius <n>     Hoekradius (standaard: 8; alleen SVG)
  --window-style <stijl>  Vensterstijl: macos, windows-terminal, iterm, hyper, none (standaard: macos)
  --ligatures             Ligaturen inschakelen (font-variant-ligatures: normal; alleen SVG)
  --font <pad>            Pad naar een TTF/OTF/WOFF/WOFF2-lettertypebestand om in de SVG te bedden (alleen SVG)
  --unsafe-paths          Invoer-/--font-/--output-/--theme-paden buiten de CWD toestaan
  --highlight <begin:einde[:kleur]>
                          Markeer regels begin:einde met optionele kleur (standaardkleur: de markeerkleur van het thema; alleen SVG)
  --format <svg|png>      Uitvoerformaat (standaard: svg; png vereist ext-gd)
  -t, --type <taal>       Taal voor syntaxismarkering afdwingen (standaard: bestandsnaam, shebang, inhoud)
  -o, --output <pad>      Uitvoer naar bestand schrijven in plaats van stdout
  -h, --help              Dit help-bericht tonen
  -v, --version           Versie tonen en afsluiten

Opmerkingen:
  Invoer-, --font-, --output- en --theme-paden moeten binnen de huidige werkmap blijven, tenzij
  --unsafe-paths wordt gegeven. PNG-uitvoer negeert de SVG-only-opties hierboven
  en meldt elke weggelaten optie op stderr. PNG zonder --output-bestand
  wordt geweigerd als stdout een terminal is; interactief stdin lezen
  toont een melding en wacht op Ctrl-D.
  Een los "-" staat voor stdin (zonder bestand al de standaard); een los "--" beeindigt de
  optie-analyse, elk volgend token is een operand. De waarden van theme en window-style worden zonder
  onderscheid van hoofd-/kleurletters en liggende streepjes vergeleken ("Tokyo_Night" en "tokyo-night"
  kiezen hetzelfde thema).

Exitcodes:
  0  succes
  1  I/O-fout (onleesbare invoer, niet-schrijfbare uitvoer, ontbrekende autoload)
  2  gebruiksfout of invoerfout (onbekende vlag, ontbrekende waarde, ongeldig getal, onbekend thema/format/stijl, geweigerd pad of lettertype, geweigerde markering, map als invoer, te grote invoer, ext-gd ontbreekt, PNG naar terminal geweigerd, weigering tijdens het renderen)

Voorbeelden:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: invoerpad "{path}" is een map - geef een bestand op of pipe via stdin',
    'cli.png_to_tty'            => 'candy-codeshot: weigert ruwe PNG-bytes naar een terminal te schrijven (gebruik --output <bestand.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: leest van stdin - geef een bestand op of pipe de invoer (Ctrl-D om te beëindigen)',
    'cli.render_failed'         => 'candy-codeshot: renderen mislukt: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: {format}-uitvoer te groot ({width} x {height} = {pixels} pixels; limiet {cap}). Verklein inhoud, opvulling of aantal regels.',
    'cli.font_too_large'        => 'candy-codeshot: lettertypebestand te groot om in te bedden: {size} bytes overschrijden de limiet van {cap} ({path})',
];

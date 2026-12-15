<?php

/**
 * German translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: unbekanntes Flag '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: unerwartetes Argument '{arg}' - höchstens eine Eingabedatei möglich",
    'cli.unknown_theme'         => "candy-codeshot: unbekanntes Theme '{name}'. Bekannt: dark, light, dracula, tokyo-night, nord oder ein Pfad zu einer JSON-Theme-Datei",
    'cli.theme_file_unreadable' => "candy-codeshot: die Theme-Datei '{path}' konnte nicht als gültiges JSON-Thema gelesen werden",
    'cli.theme_not_regular_file'  => "candy-codeshot: der Theme-Pfad '{path}' ist keine reguläre Datei",
    'cli.theme_too_large'         => "candy-codeshot: die Theme-Datei '{path}' überschreitet das Limit von {limit} Bytes; Laden verweigert",
    'cli.theme_no_recognized_keys' => "candy-codeshot: die Theme-Datei '{path}' enthält von keinem Theme-Format ein erkanntes Schlüsselwort — Darstellung mit integrierten Standardwerten",
    'cli.unknown_window_style'  => "candy-codeshot: unbekannter Fensterstil '{style}'. Bekannt: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: unbekanntes Format '{format}'. Bekannt: svg, png",
    'cli.gd_required'           => 'candy-codeshot: ext-gd wird für PNG-Ausgabe benötigt',
    'cli.gd_image_failed'       => 'candy-codeshot: Das Bild konnte nicht erstellt werden',
    'cli.gd_write_failed'       => 'candy-codeshot: Die PNG-Datei konnte nicht geschrieben werden',
    'cli.font_not_found'        => "candy-codeshot: Schriftdatei nicht gefunden: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' ist keine gültige Schriftdatei (erwartet TTF, OTF, WOFF oder WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: ungültiges Highlight-Format '{format}'. Format start:end (z. B. 3:7) oder start:end:#farbe (z. B. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: Eingabe aus '{path}' konnte nicht gelesen werden",
    'cli.read_failed_stdin'     => 'candy-codeshot: Eingabe von stdin konnte nicht gelesen werden',
    'cli.input_too_large'       => 'candy-codeshot: Eingabe überschreitet das Limit von {limit}; Lesen verweigert',
    'cli.path_outside_cwd'      => "candy-codeshot: Pfad '{path}' liegt außerhalb des aktuellen Arbeitsverzeichnisses (mit --unsafe-paths erlauben)",
    'cli.write_failed'          => "candy-codeshot: Schreiben fehlgeschlagen '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} erwartet einen Wert",
    'cli.bad_number'            => "candy-codeshot: {option} erwartet eine nicht-negative Ganzzahl, erhalten '{value}'",
    'cli.png_ignores'           => "candy-codeshot: PNG-Ausgabe ignoriert SVG-only-Optionen: {options} (bitte --format svg verwenden)",
    'cli.highlight_rejected'    => "candy-codeshot: Highlight '{spec}' abgelehnt: {reason}",
    'cli.format_mismatch'       => "candy-codeshot: Ausgabeformat '{format}' passt nicht zur Erweiterung von '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - Code oder Terminal-Ausgabe als SVG- oder PNG-Screenshot rendern

Aufruf:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Flag-Werte sind eigene Argumente: "--theme dracula", nicht "--theme=dracula"
(die Schreibweise mit "=" wird als unbekanntes Flag abgelehnt).

Optionen:
  --theme <name>          Theme-Name (dark, light, dracula, tokyo-night, nord) oder eine JSON-Theme-Datei (Standard: dark)
  --padding <n>           Abstand um den Inhalt (Standard: 24)
  --no-window             Fensterchrome ausblenden (Ampel, Titelleiste)
  --no-shadow             Schlagschatten deaktivieren
  --no-border             Rahmen ausblenden
  --line-numbers          Zeilennummern im Gutter anzeigen
  --border-radius <n>     Eckenradius (Standard: 8; nur SVG)
  --window-style <stil>   Fensterstil: macos, windows-terminal, iterm, hyper, none (Standard: macos)
  --ligatures             Ligaturen aktivieren (font-variant-ligatures: normal; nur SVG)
  --font <pfad>           Pfad zu einer TTF/OTF/WOFF/WOFF2-Schriftdatei zum Einbetten ins SVG (nur SVG)
  --unsafe-paths          Eingabe-/--font-/--output-/--theme-Pfade außerhalb des CWD erlauben
  --highlight <start:end[:farbe]>
                          Zeilen start:end mit optionaler Farbe hervorheben (Standardfarbe: die Highlight-Farbe des Themas; nur SVG)
  --format <svg|png>      Ausgabeformat (Standard: svg; png benötigt ext-gd)
  -t, --type <sprache>    Sprache für Syntax-Highlighting erzwingen (Standard: Dateiname, Shebang, Inhalt)
  -o, --output <pfad>     Ausgabe in Datei statt nach stdout schreiben
  -h, --help              Diese Hilfe anzeigen
  -v, --version           Version anzeigen und beenden

Hinweise:
  Eingabe-, --font-, --output- und --theme-Pfade müssen innerhalb des aktuellen Arbeitsverzeichnisses
  bleiben, außer --unsafe-paths wird angegeben. PNG-Ausgabe ignoriert die genannten
  SVG-only-Optionen und meldet jede verworfene Option auf stderr. PNG ohne
  --output-Datei wird abgelehnt, wenn stdout ein Terminal ist; interaktives
  stdin-Lesen zeigt einen Hinweis und wartet auf Ctrl-D.
  Ein einzelnes "-" steht für stdin (ohne Datei ohnehin die Voreinstellung); ein einzelnes "--" beendet
  die Optionsauswertung, jedes Token danach ist ein Operand. Theme- und window-style-Werte werden ohne
  Unterschied aus Groß-/Kleinschreibung und Unterstrichen verglichen ("Tokyo_Night" und "tokyo-night"
  wählen dasselbe Theme).

Exit-Codes:
  0  Erfolg
  1  E/A-Fehler (unlesbare Eingabe, nicht schreibbare Ausgabe, fehlender Autoload)
  2  Benutzungs- oder Eingabefehler (ungültiger Flag, fehlender Wert, ungültige Zahl, unbekanntes Thema/Format/Stil, abgelehnter Pfad oder Font, abgelehnte Hervorhebung, Verzeichnis als Eingabe, verwerflich große Eingabe, fehlende ext-gd, abgelehntes PNG-ins-Terminal, Ablehnung während des Renderns)

Beispiele:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: Eingabepfad "{path}" ist ein Verzeichnis - bitte eine Datei übergeben oder die Eingabe über stdin weiterleiten',
    'cli.png_to_tty'            => 'candy-codeshot: rohe PNG-Daten werden nicht auf ein Terminal geschrieben (--output <Datei.png> verwenden)',
    'cli.stdin_tty'             => 'candy-codeshot: lese von stdin - Datei übergeben oder die Eingabe über stdin lesen (Strg-D beendet)',
    'cli.render_failed'         => 'candy-codeshot: Rendern fehlgeschlagen: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: {format}-Ausgabe zu groß ({width} x {height} = {pixels} Pixel; Grenze {cap}). Inhalt, Padding oder Zeilenanzahl reduzieren.',
    'cli.font_too_large'        => 'candy-codeshot: Schriftdatei zu groß zum Einbetten: {size} Bytes überschreiten das {cap}-Limit ({path})',
];

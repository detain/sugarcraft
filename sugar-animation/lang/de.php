<?php

/**
 * German translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: Datei nicht gefunden: {path}',
    'decoder.no_gd'              => 'sugar-animation: GD-Erweiterung (ext-gd) zum Dekodieren von GIFs installieren - für .ansi-Kunstwiedergabe nicht benötigt',
    'decoder.not_gif'            => 'sugar-animation: keine GIF-Datei',
    'decoder.unreadable'         => 'sugar-animation: Datei kann nicht gelesen werden: {path}',
    'decoder.input_too_large'    => 'sugar-animation: Datei zu groß (maximal {max})',
    'decoder.not_a_file' => 'sugar-animation: keine Datei: {path}',
    'decoder.too_many_frames' => 'sugar-animation: zu viele Bilder (maximal {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: gesamte Zellgrenze überschritten (maximal {max} Zellen)',
    'decoder.grid_too_large'     => 'sugar-animation: Zellraster zu groß (maximal {max} Zellen)',
    'decoder.grid_too_small'     => 'sugar-animation: Zellraster-Abmessungen müssen positiv sein',
    'decoder.truncated'          => 'sugar-animation: unvollständige GIF-Datei',
    'decoder.screen_too_large'   => 'sugar-animation: GIF-Bildschirmabmessungen überschreiten Maximum ({max} Pixel)',
    'decoder.screen_too_small'   => 'sugar-animation: GIF-Bildschirmabmessungen müssen positiv sein',
    'artlibrary.not_a_directory' => 'sugar-animation: kein Verzeichnis: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: Verzeichnis kann nicht aufgelistet werden: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: Kunstdatei kann nicht gelesen werden: {path}',
    'ansiart.read_failed'        => 'sugar-animation: Fehler beim Lesen der Kunstdatei: {path}',
    'player.status' => 'Bild {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Leertaste Pause   {arrows} Schritt   d Preset   q Beenden',
    'player.no_frames' => '(keine Bilder)',
    'player.quit_hint' => 'q Beenden',
    'player.playing' => 'läuft',
    'player.paused' => 'pausiert',
    'player.preset.solid' => 'Fläche',
    'player.preset.density' => 'Dichte',
    'ansiart.too_large' => 'sugar-animation: .ansi-Eingabe zu groß (maximal {max})',
    'ansiart.height_mismatch' => 'sugar-animation: Neuzeichnungsrahmen deklariert {declared} Zeilen, zeichnet aber {painted}',
];

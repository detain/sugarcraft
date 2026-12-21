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

    'ansiart.empty' => 'sugar-animation: leere Byte-Kette, nichts zu analysieren',
    'ansiart.split_failed' => 'sugar-animation: Rahmen-Trennung fehlgeschlagen (PCRE-Fehler)',
    'ansiart.no_renderable' => 'sugar-animation: keine darstellbaren Zellen in der Byte-Kette gefunden',
    'ansiart.too_many_cells' => 'sugar-animation: zu viele Zellen (maximal {max} Zellen)',
    'ansiart.frame_out_of_range' => 'sugar-animation: Rahmen {frame} außerhalb des Bereichs 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount muss >= 1 sein, erhalten: {value}',
    'artloop.cycle_overflow' => 'sugar-animation: ArtLoop-Zyklus überläuft in eine nicht endliche Dauer (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: ArtLoop-Zyklus würde nie voranschreiten (frameSeconds und pauseSeconds beide null)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds muss endlich sein, erhalten: {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds muss >= 0 sein, erhalten: {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} muss endlich sein, erhalten: {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} muss >= 0 sein, erhalten: {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary unbekanntes Tiefen-Kennzeichen \'{tag}\' (erwartet tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng muss eine int in 0..{max} zurückgeben',
    'player.poll_interval' => 'sugar-animation: Player::{method}() erfordert ein positives endliches Abfrageintervall (Sekunden) oder null, erhalten: {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() erfordert ein positives endliches Abfrageintervall (Sekunden) oder null; die Verzögerungs-Closure gab {value} zurück.',
    'player.start_index' => 'sugar-animation: Player-Startindex {index} außerhalb des Bereichs für {count} Rahmen',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() erfordert ein positives endliches fps, erhalten {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() erfordert eine positive endliche Sekundenanzahl, erhalten {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() erfordert null oder eine Wiedergabeanzahl >= 1, erhalten {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() erfordert eine nicht negative Schleifenzahl (0 = unendlich), erhalten {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() erfordert eine Schleifenzahl höchstens {max} (das NETSCAPE-Feld ist 16 Bit; 0 = unendlich), erhalten {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() erfordert mindestens einen Rahmen.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() Rahmen {index} ist {width}x{height}, aber jeder Rahmen muss zum ersten Rahmen ({first}x{second}) passen.',
];

<?php

/**
 * Czech translations for sugar-markdown.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'theme.read_failed'            => 'nelze číst soubor tématu: {path}',
    'theme.file_too_large'         => 'soubor tématu překračuje strop {bytes} bajtů: {path}',
    'theme.json_invalid'           => 'neplatný JSON v souboru motivu',
    'theme.json_object'            => 'téma JSON musí dekódovat do objektu',
    'theme.bad_color'              => 'neplatné zadání barvy: {spec}',
    'renderer.unknown_style'       => 'neznámý standardní styl: {name} — {styles}',
    'renderer.stream_invalid'      => 'write() vyžaduje zdroj proudu',
    'renderer.stream_not_writable' => 'write() vyžaduje zapisovatelný proud; obdržen režim "{mode}"',
    'renderer.write_failed'        => 'zápis {bytes} bajtů do výstupního proudu selhal',
    'renderer.chunk_invalid'       => 'části stream() musí být řetězce',
    'sink.closed'                  => 'sink je uzavřen',
    'sink.parent_missing'          => 'výstupní adresář neexistuje: {dir}',
    'sink.path_unwritable'         => 'výstupní cesta není zapisovatelná: {path}',
    'sink.open_failed'             => 'nelze otevřít výstupní cestu: {path}',
    'sink.flush_failed'            => 'vyprázdnění výstupního proudu selhalo',
    'writer.feed_after_close'      => 'feed() volán po close() — writer je dokončen',
    'blockstack.pop_empty' => 'zásobník bloků je prázdný',
    'theme.mapper_not_style' => 'Theme::mapStyles() očekává, že mapper vrátí Style, obdrželi jsme {type}',
    'theme.with_slot_not_style' => 'Theme::with(): „{slot}“ není pole Style; platná pole: {slots}',
    'theme.marker_format_invalid' => 'Theme::orderedListMarkerFormat „{format}“ není použitelný formát sprintf pro jedno celé číslo: {error}',
    'fold.marker' => '▸ sbaleno',
    'glamour.value_too_large' => 'theme {key} překračuje maximum {limit}',
];

<?php

/**
 * Brazilian Portuguese translations for sugar-gallery.
 *
 * Key set/order pinned identical to en.php by tests/LocaleParityTest.php.
 * The VALUES are a PARTIAL Brazilian voice, not a byte-for-byte copy of
 * lang/pt.php: 'grid.empty' carries the Brazilian '(sem pôsteres)' where
 * European Portuguese keeps '(sem cartazes)', and 'rail.empty' mirrors
 * each file's own 'grid.empty' (sg-S22 unified the rail's empty-state label
 * with the grid's poster noun); 'card.failed' is identical across the two
 * because European pt already uses the same wording there. Complete
 * the voice when a translator lands it; keep the key
 * set. (sugar-core's T treats a regional file as its own locale, so any key
 * left pt-shaped here silently reads as European Portuguese.)
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'rail.empty' => '(sem pôsteres)',
    'card.failed' => '(indisponível)',
    'grid.empty' => '(sem pôsteres)',
];

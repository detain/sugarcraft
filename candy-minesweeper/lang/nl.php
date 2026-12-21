<?php

/**
 * Dutch translations for candy-minesweeper.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'board.too_small' => 'Bord is te klein',
    'board.minecount_out_of_range' => 'aantal mijnen buiten bereik',
    'board.rows_shape_mismatch' => 'roosterdata komt niet overeen met het {width}×{height}-bord',
    'custom.min_rows' => 'rijen moeten minimaal 2 zijn',
    'custom.min_cols' => 'kolommen moeten minimaal 2 zijn',
    'custom.max_rows' => 'rijen mogen maximaal 50 zijn',
    'custom.max_cols' => 'kolommen mogen maximaal 50 zijn',
    'custom.min_mines' => 'minimaal 1 mijn vereist',
    'custom.max_mines' => 'te veel mijnen — laat een veilig startgebied over',
    'custom.min_area'            => 'een eigen bord heeft minstens 10 vakjes nodig (rijen × kolommen)',
    'custom.label' => '{width}×{height} · {mines} mijnen',
    'ui.status' => 'mijnen: {mines}  ·  vlaggen: {flags}  ·  over: {remaining}  ·  tijd: {time}',
    'ui.status_stats' => '{preset}  ·  vlaggen: {flags}  ·  over: {remaining}  ·  tijd: {time}  ·  beste: {best}',
    'ui.preset_easy' => 'makkelijk',
    'ui.preset_standard' => 'standaard',
    'ui.preset_medium' => 'gemiddeld',
    'ui.preset_expert' => 'expert',
    'ui.boom' => '💥 boem — druk op r om opnieuw te starten · n voor ander bord',
    'ui.cleared' => '★ gewonnen — druk op r om opnieuw te spelen · n voor ander bord',
    'ui.help_rules' => 'elk cijfer = mijnen eromheen · markeer de mijnen · onthul alles om te winnen',
    'ui.help_moves' => '↑ ↓ ← → / hjkl  bewegen  ·  spatie / enter  onthullen',
    'ui.help_board' => 'klik links  onthullen · f / klik rechts  vlaggen/? · c / middelklik  rondom',
    'ui.help_loss' => '{mark} vlag verkeerd · * mijn gemist',
    'ui.help_session' => 'r  herstart · n  nieuw · S  opslaan · L  laden · q / Esc / Ctrl+C  afsluiten',
    'ui.saved' => 'Spel opgeslagen',
    'ui.restarted' => 'Bord opnieuw gestart',
    'ui.loaded' => 'Spel geladen',
    'ui.no_save' => 'Geen opgeslagen spel om te laden',
    'ui.load_refused' => 'Opslag geweigerd (onleesbaar of gemanipuleerd)',
    'ui.save_failed' => 'Opslaan mislukt',
    'ui.chord_not_ready' => 'midden-klik vraagt vlaggen gelijk aan het getal',
    'ui.confirm_quit' => 'druk opnieuw op q om te stoppen — het spel is niet opgeslagen',
    'ui.resume' => 'Er wacht een opgeslagen spel — druk op L om het te laden',
    'ui.game_over' => 'Spel voorbij — druk op r om opnieuw te starten',
    'ui.flags_full' => 'Alle vlaggen geplaatst',
    'ui.new_best' => 'NIEUW RECORD',
    'ui.beat_best' => '{prev} → NIEUW RECORD',
    'ui.picker_title' => 'kies een bord',
    'ui.picker_custom' => 'aangepast',
    'ui.picker_hint' => '1-4 starten · c aangepast bord · q / Esc terug',
    'ui.picker_tally' => '{games} gespeeld · {wins} gewonnen · {rate}%',
    'ui.form_width' => 'breedte',
    'ui.form_height' => 'hoogte',
    'ui.form_mines' => 'mijnen',
    'ui.form_hint' => 'typ cijfers · Tab volgende · Enter bij mijnen start · Esc terug',
    'ui.fit_notice' => 'candy-minesweeper heeft een terminal van {need} regels nodig; deze heeft {have}. Vergroot het venster — het spel hervat zodra het past. Druk op q om te stoppen, of druk op n voor een kleiner bord.',
    'ui.fit_notice_cols' => 'candy-minesweeper heeft een terminal van {need} kolommen nodig; deze heeft {have}. Vergroot het venster — het spel hervat zodra het past. Druk op q om te stoppen, of druk op n voor een kleiner bord.',
];

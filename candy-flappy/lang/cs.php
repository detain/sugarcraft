<?php

/**
 * Czech translations for candy-flappy. Keys mirror en.php exactly;
 * {placeholder} tokens, key names and separators are contract (LocaleParityTest).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'ui.score'               => 'skóre: {score}',
    'ui.best'                => ' rekord: {best}',
    'ui.new_best'            => ' 🏆 NOVÝ REKORD: {best}',
    'ui.plain_new_best'      => ' NOVY REKORD: {best}',
    'ui.crash_full'          => '💥 {why} — stiskněte r znovu · q konec',
    'ui.crash_short'         => '💥 {why} — r znovu · q konec',
    'ui.crash_floor'         => 'r znovu · q konec',
    'ui.crash_cause_floor'   => '💥 {why} · r znovu',
    'ui.ready_full'          => 'pro start stiskněte mezerník/⏎/↑/w · q konec',
    'ui.ready_short'         => 'mezerník startuje · q konec',
    'ui.live_full'           => 'mezerník/⏎/↑/w mává · r znovu · q konec',
    'ui.live_short'          => 'mezerník mává · q konec',
    'ui.plain_crash_full'    => 'x {why} - stisknete r znovu - q konec',
    'ui.plain_crash_short'   => 'x {why} - r znovu - q konec',
    'ui.plain_crash_floor'   => 'r znovu - q konec',
    'ui.plain_crash_cause_floor' => 'x {why} - r znovu',
    'ui.why_splat'            => 'plác',
    'ui.why_ceiling'          => 'náraz do stropu',
    'ui.why_ground'           => 'náraz do země',
    'ui.why_pipe'             => 'náraz do potrubí',
    'ui.plain_why_splat'      => 'plac',
    'ui.plain_why_ceiling'    => 'naraz do stropu',
    'ui.plain_why_ground'     => 'naraz do zeme',
    'ui.plain_why_pipe'       => 'naraz do potrubi',
    'ui.plain_ready_full'    => 'pro start stisknete mezernik/Enter/up/w . q konec',
    'ui.plain_ready_short'   => 'mezernik startuje . q konec',
    'ui.plain_live_full'     => 'mezernik/Enter/up/w mava . r znovu . q konec',
    'ui.plain_live_short'    => 'mezernik mava . q konec',
    'ui.quit_hint' => 'stiskněte q pro ukončení.',
    'ui.quarantine'           => '⚠ Předchozí tabulku nejlepších výsledků se nepodařilo přečíst — archivováno jako {file}',
    'ui.plain_quarantine'     => 'x Předchozí tabulku nejlepších výsledků se nepodařilo přečíst - archivováno jako {file}',
    'notty.line1'            => 'candy-flappy potřebuje terminál, který umí vykreslit jeho výstup.',
    'notty.line2'            => 'stdout není interaktivní terminál nebo byl zjištěn TERM=dumb.',
    'size.notice'            => 'candy-flappy potřebuje terminál {need}; tento má {have}.',
    'size.resume'            => 'Změňte velikost okna a hra pokračuje přesně tady.',
    'config.no_dir'          => 'nelze najít umístění vaší konfigurace — nastavte $HOME nebo $XDG_CONFIG_HOME na místo, kde vaše konfigurace je.',
    'config.problem'         => '{detail} v {path}',
    'bin.usage'              => "candy-flappy — Flappy-Bird podobná hra pro terminál\n\nUsage:\n  candy-flappy            Play\n  candy-flappy --version  Print the version\n  candy-flappy -h, --help Show this help\n\nmezerník/Enter/nahoru/w = máchnout · r = restart · q/Esc = konec — potřebuje terminál 62x21",
    'bin.unknown_argument'   => 'candy-flappy: neznámý argument: {arg}',
    'bin.missing_extensions' => 'candy-flappy: chybějící rozšíření PHP: {list}',
    'bin.no_tty'             => "candy-flappy: tato hra potřebuje na stdout interaktivní terminal.\nSpusťte ji v okně terminalu, nebo nastavením FORCE_COLOR=1 záměrně kreslete do roury.",
    'bin.keys_ignored'       => 'candy-flappy: ignorován nečitelný soubor kláves: {problem}',
    'bin.new_best'           => 'candy-flappy: nové rekordní skóre — {score}',
];

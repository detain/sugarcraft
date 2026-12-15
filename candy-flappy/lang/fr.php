<?php

/**
 * French translations for candy-flappy. Keys mirror en.php exactly;
 * {placeholder} tokens, key names and separators are contract (LocaleParityTest).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'ui.score'               => 'score : {score}',
    'ui.best'                => ' record : {best}',
    'ui.new_best'            => ' 🏆 NOUVEAU RECORD : {best}',
    'ui.plain_new_best'      => ' NOUVEAU RECORD : {best}',
    'ui.crash_full'          => '💥 {why} — appuyez sur r pour rejouer · q pour quitter',
    'ui.crash_short'         => '💥 {why} — r rejouer · q quitter',
    'ui.crash_floor'         => 'r rejouer · q quitter',
    'ui.crash_cause_floor'   => '💥 {why} · r rejouer',
    'ui.ready_full'          => 'espace/⏎/↑/w pour démarrer · q quitter',
    'ui.ready_short'         => 'espace pour démarrer · q quitter',
    'ui.live_full'           => 'espace/⏎/↑/w battement · r rejouer · q quitter',
    'ui.live_short'          => 'espace bat l’aile · q quitter',
    'ui.plain_crash_full'    => 'x {why} - appuyez sur r pour rejouer - q pour quitter',
    'ui.plain_crash_short'   => 'x {why} - r rejouer - q quitter',
    'ui.plain_crash_floor'   => 'r rejouer - q quitter',
    'ui.plain_crash_cause_floor' => 'x {why} - r rejouer',
    'ui.why_splat'            => 'splat',
    'ui.why_ceiling'          => 'touché le plafond',
    'ui.why_ground'           => 'touché le sol',
    'ui.why_pipe'             => 'touché un tuyau',
    'ui.plain_why_splat'      => 'splat',
    'ui.plain_why_ceiling'    => 'touché le plafond',
    'ui.plain_why_ground'     => 'touché le sol',
    'ui.plain_why_pipe'       => 'touché un tuyau',
    'ui.plain_ready_full'    => 'espace/Enter/up/w pour demarrer . q quitter',
    'ui.plain_ready_short'   => 'espace pour demarrer . q quitter',
    'ui.plain_live_full'     => 'espace/Enter/up/w battement . r rejouer . q quitter',
    'ui.plain_live_short'    => 'espace bat l\'aile . q quitter',
    'ui.quit_hint' => 'appuyez sur q pour quitter.',
    'ui.quarantine'           => '⚠ L’ancien classement était illisible — archivé sous {file}',
    'ui.plain_quarantine'     => 'x L’ancien classement était illisible - archivé sous {file}',
    'notty.line1'            => 'candy-flappy a besoin d’un terminal capable de restituer sa sortie.',
    'notty.line2'            => 'stdout n’est pas un terminal interactif ou TERM=dumb a été détecté.',
    'size.notice'            => 'candy-flappy exige un terminal {need} ; celui-ci fait {have}.',
    'size.resume'            => 'Redimensionnez la fenêtre et le jeu reprend ici même.',
    'config.no_dir'          => 'impossible de trouver l’emplacement de votre configuration — définissez $HOME ou $XDG_CONFIG_HOME là où vit votre configuration.',
    'config.problem'         => '{detail} dans {path}',
    'bin.usage'              => "candy-flappy — un jeu de type Flappy Bird pour le terminal\n\nUsage:\n  candy-flappy            Play\n  candy-flappy --version  Print the version\n  candy-flappy -h, --help Show this help\n\nespace/Entrée/haut/w = battre des ailes · r = relancer · q/Esc = quitter — nécessite un terminal de 62x21",
    'bin.unknown_argument'   => 'candy-flappy: argument inconnu : {arg}',
    'bin.missing_extensions' => 'candy-flappy: extension(s) PHP manquante(s) : {list}',
    'bin.no_tty'             => "candy-flappy: ce jeu a besoin d'un terminal interactif sur stdout.\nLancez-le dans une fenêtre de terminal, ou définissez FORCE_COLOR=1 pour dessiner volontairement dans un tube.",
    'bin.keys_ignored'       => 'candy-flappy: fichier des touches ignoré : {problem}',
    'bin.new_best'           => 'candy-flappy: nouveau record — {score}',
];

<?php

/**
 * French translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation : fichier introuvable : {path}',
    'decoder.no_gd'              => 'sugar-animation : installez l\'extension image GD (ext-gd) pour décoder les GIF ; la lecture d\'art .ansi n\'en a pas besoin',
    'decoder.not_gif'            => 'sugar-animation : ce n\'est pas un GIF',
    'decoder.unreadable'         => 'sugar-animation : fichier illisible : {path}',
    'decoder.input_too_large'    => 'sugar-animation : fichier trop volumineux ({max} au maximum)',
    'decoder.not_a_file' => 'sugar-animation : n’est pas un fichier : {path}',
    'decoder.too_many_frames' => 'sugar-animation : nombre d’images trop élevé ({max} au maximum)',
    'decoder.total_cells_too_large' => 'sugar-animation : budget total de cellules dépassé ({max} cellules au maximum)',
    'decoder.grid_too_large'     => 'sugar-animation : grille de cellules trop grande (maximum {max} cellules)',
    'decoder.grid_too_small'     => 'sugar-animation : les dimensions de la grille de cellules doivent être positives',
    'decoder.truncated'          => 'sugar-animation : GIF tronqué',
    'decoder.screen_too_large'   => 'sugar-animation : les dimensions d\'écran du GIF dépassent le maximum ({max} pixels)',
    'decoder.screen_too_small'   => 'sugar-animation : les dimensions d\'écran GIF doivent être positives',
    'artlibrary.not_a_directory' => 'sugar-animation : n\'est pas un répertoire : {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation : impossible de lister le répertoire : {dir}',
    'ansiart.cannot_read'        => 'sugar-animation : impossible de lire le fichier d\'art : {path}',
    'ansiart.read_failed'        => 'sugar-animation : échec de la lecture du fichier d\'art : {path}',
    'player.status' => 'Image {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Espace pause   {arrows} Pas   d Préréglage   q Quitter',
    'player.no_frames' => '(aucune image)',
    'player.quit_hint' => 'q Quitter',
    'player.playing' => 'lecture',
    'player.paused' => 'en pause',
    'player.preset.solid' => 'Plein',
    'player.preset.density' => 'Densité',
    'ansiart.too_large' => 'sugar-animation : entrée .ansi trop volumineuse (maximum {max})',
    'ansiart.height_mismatch' => 'sugar-animation : la trame de redessin déclare {declared} lignes mais en dessine {painted}',

    'ansiart.empty' => 'sugar-animation : chaîne d\'octets vide, rien à analyser',
    'ansiart.split_failed' => 'sugar-animation : division des trames échouée (erreur PCRE)',
    'ansiart.no_renderable' => 'sugar-animation : aucune cellule rendable trouvée dans la chaîne d\'octets',
    'ansiart.too_many_cells' => 'sugar-animation : trop de cellules (maximum {max} cellules)',
    'ansiart.frame_out_of_range' => 'sugar-animation : trame {frame} hors plage 0..{max}',
    'artloop.frame_count' => 'sugar-animation : ArtLoop frameCount doit être >= 1, valeur reçue : {value}',
    'artloop.cycle_overflow' => 'sugar-animation : le cycle ArtLoop déborde vers une durée non finie (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation : le cycle ArtLoop n\'avancerait jamais (frameSeconds et pauseSeconds à zéro)',
    'artloop.elapsed_finite' => 'sugar-animation : ArtLoop elapsedSeconds doit être fini, valeur reçue : {value}',
    'artloop.elapsed_negative' => 'sugar-animation : ArtLoop elapsedSeconds doit être >= 0, valeur reçue : {value}',
    'artloop.duration_finite' => 'sugar-animation : ArtLoop {name} doit être fini, valeur reçue : {value}',
    'artloop.duration_negative' => 'sugar-animation : ArtLoop {name} doit être >= 0, valeur reçue : {value}',
    'artlibrary.unknown_depth' => 'sugar-animation : ArtLibrary étiquette de profondeur inconnue \'{tag}\' (attendu tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation : ArtLibrary rng doit renvoyer un int dans 0..{max}',
    'player.poll_interval' => 'sugar-animation : Player::{method}() exige un intervalle de sondage positif fini (secondes) ou null, valeur reçue : {value}.',
    'player.poll_delay' => 'sugar-animation : Player::withWatch() exige un intervalle de sondage positif fini (secondes) ou null ; la closure de délai a renvoyé {value}.',
    'player.start_index' => 'sugar-animation : index de départ Player {index} hors plage pour {count} trame(s)',
    'player.fixed_fps' => 'sugar-animation : Player::withFixedFps() exige des fps positifs finis, valeur reçue : {value}',
    'player.max_seconds' => 'sugar-animation : Player::withMaxSeconds() exige un nombre de secondes positif fini, valeur reçue : {value}',
    'player.loops' => 'sugar-animation : Player::withLoops() exige null ou un nombre de lectures >= 1, valeur reçue : {value}',
    'gifencoder.loops_negative' => 'sugar-animation : GifEncoder::withLoops() exige un nombre de boucles non négatif (0 = infini), valeur reçue : {value}.',
    'gifencoder.loops_max' => 'sugar-animation : GifEncoder::withLoops() exige un nombre de boucles au plus égal à {max} (le champ NETSCAPE est 16 bits ; 0 = infini), valeur reçue : {value}.',
    'gifencoder.no_frames' => 'sugar-animation : GifEncoder::encode() exige au moins une trame.',
    'gifencoder.frame_mismatch' => 'sugar-animation : GifEncoder::encode() la trame {index} est {width}x{height}, mais chaque trame doit correspondre à la première ({first}x{second}).',
];

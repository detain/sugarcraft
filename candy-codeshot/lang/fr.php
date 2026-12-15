<?php

/**
 * French translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot : indicateur non reconnu '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot : argument inattendu '{arg}' - un seul fichier d'entrée au maximum",
    'cli.unknown_theme'         => "candy-codeshot : thème inconnu '{name}'. Connus : dark, light, dracula, tokyo-night, nord, ou un chemin vers un fichier de thème JSON",
    'cli.theme_file_unreadable' => "candy-codeshot: le fichier de thème « {path} » n'a pas pu être lu comme un thème JSON valide",
    'cli.theme_not_regular_file'  => "candy-codeshot: le chemin du thème '{path}' n'est pas un fichier régulier",
    'cli.theme_too_large'         => "candy-codeshot: le fichier de thème '{path}' dépasse la limite de {limit} octets; chargement refusé",
    'cli.theme_no_recognized_keys' => "candy-codeshot: le fichier de thème « {path} » ne contenait aucune clé reconnue par les deux dialectes de thème — rendu avec les valeurs par défaut intégrées",
    'cli.unknown_window_style'  => "candy-codeshot : style de fenêtre inconnu '{style}'. Connus : macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot : format inconnu '{format}'. Connus : svg, png",
    'cli.gd_required'           => 'candy-codeshot : ext-gd est requis pour la sortie PNG',
    'cli.gd_image_failed'       => "candy-codeshot : impossible de créer l'image",
    'cli.gd_write_failed'       => "candy-codeshot : impossible d'écrire le fichier PNG",
    'cli.font_not_found'        => "candy-codeshot : fichier de police introuvable : '{path}'",
    'cli.font_invalid'          => "candy-codeshot : '{path}' n'est pas un fichier de police valide (attendu TTF, OTF, WOFF ou WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot : format de surbrillance invalide '{format}'. Utiliser debut:fin (ex. 3:7) ou debut:fin:#couleur (ex. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot : impossible de lire la donnée depuis '{path}'",
    'cli.read_failed_stdin'     => "candy-codeshot : impossible de lire l'entrée standard",
    'cli.input_too_large'       => "candy-codeshot : l'entrée dépasse la limite de {limit} ; lecture refusée",
    'cli.path_outside_cwd'      => "candy-codeshot : le chemin '{path}' est hors du répertoire de travail courant (utiliser --unsafe-paths pour autoriser)",
    'cli.write_failed'          => "candy-codeshot : impossible d'écrire '{path}'",
    'cli.missing_value'         => "candy-codeshot : {option} nécessite une valeur",
    'cli.bad_number'            => "candy-codeshot : {option} attend un entier non négatif, reçu '{value}'",
    'cli.png_ignores'           => "candy-codeshot : la sortie PNG ignore les options SVG uniquement : {options} (utiliser --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot : surbrillance '{spec}' refusée : {reason}",
    'cli.format_mismatch'       => "candy-codeshot : le format de sortie '{format}' ne correspond pas à l'extension de '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - rendre du code ou une sortie de terminal en capture SVG ou PNG

Utilisation :
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Les valeurs des indicateurs sont des arguments séparés : "--theme dracula", pas "--theme=dracula"
(la forme "=" est refusée comme indicateur non reconnu).

Options :
  --theme <nom|fichier>   Nom du thème (dark, light, dracula, tokyo-night, nord) ou un fichier de thème JSON (défaut : dark)
  --padding <n>           Marge autour du contenu (défaut : 24)
  --no-window             Masquer la fenêtre (feux, barre de titre)
  --no-shadow             Désactiver l'ombre portée
  --no-border             Masquer la bordure
  --line-numbers          Afficher les numéros de ligne
  --border-radius <n>     Rayon des coins (défaut : 8 ; SVG uniquement)
  --window-style <style>  Style de fenêtre : macos, windows-terminal, iterm, hyper, none (défaut : macos)
  --ligatures             Activer les ligatures (font-variant-ligatures: normal ; SVG uniquement)
  --font <chemin>         Chemin d'un fichier de police TTF/OTF/WOFF/WOFF2 à intégrer dans le SVG (SVG uniquement)
  --unsafe-paths          Autoriser les chemins entrée/--font/--output/--theme hors du répertoire courant
  --highlight <debut:fin[:couleur]>
                          Surbrillance des lignes debut:fin avec couleur optionnelle (couleur par défaut : la couleur de surbrillance du thème ; SVG uniquement)
  --format <svg|png>      Format de sortie (défaut : svg ; png requiert ext-gd)
  -t, --type <langue>     Force la langue de la coloration syntaxique (défaut : nom de fichier, shebang, contenu)
  -o, --output <chemin>   Écrire la sortie dans un fichier au lieu de stdout
  -h, --help              Afficher ce message d'aide
  -v, --version           Afficher la version et quitter

Remarques :
  Les chemins d'entrée, de --font, de --output et de --theme doivent rester dans le répertoire de travail
  courant, sauf avec --unsafe-paths. La sortie PNG ignore les options SVG uniquement
  ci-dessus et annonce chaque option ignorée sur stderr. PNG sans fichier
  --output est refusé quand stdout est un terminal ; la lecture interactive
  de stdin affiche un avis et attend Ctrl-D.
  Un « - » seul désigne stdin (déjà le défaut sans fichier) ; « -- » termine l'analyse des options et
  tout jeton suivant est un opérande. Les valeurs de thème et de style de fenêtre sont comparées sans
  distinction de casse ni de soulignement (« Tokyo_Night » et « tokyo-night » choisissent le même thème).

Codes de sortie :
  0  succès
  1  échec d'E/S (entrée illisible, sortie non inscriptible, autoload manquant)
  2  erreur d'utilisation ou d'entrée (option inconnue, valeur manquante, nombre invalide, thème/format/style inconnu, chemin ou police refusé, surlignage refusé, répertoire en entrée, entrée trop volumineuse, ext-gd manquant, PNG vers terminal refusé, refus pendant le rendu)

Exemples :
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: le chemin d\'entrée "{path}" est un répertoire - indiquez un fichier ou transmettez par stdin',
    'cli.png_to_tty'            => 'candy-codeshot: refus d\'écrire des octets PNG bruts sur un terminal (utilisez --output <fichier.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: lecture depuis stdin - indiquez un fichier ou transmettez l\'entrée (Ctrl-D pour terminer)',
    'cli.render_failed'         => 'candy-codeshot: échec du rendu: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: sortie {format} trop grande ({width} x {height} = {pixels} pixels; limite {cap}). Réduisez le contenu, la marge ou le nombre de lignes.',
    'cli.font_too_large'        => 'candy-codeshot: fichier de police trop volumineux pour l\'intégration: {size} octets dépassent la limite {cap} ({path})',
];

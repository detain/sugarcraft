<?php

/**
 * French translations for candy-ssh-launcher.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'launcher.exec_failed'     => 'échec de l\'exécution de {bin}',
    'launcher.transport_not_executable' => 'binaire de transport introuvable ou non exécutable : {bin}',
    'launcher.transport_dropped' => 'candy-ssh-launcher: endpoint {endpoint}: le transport personnalisé ignore {legs}',
    'config.not_found'         => 'Configuration wishlist introuvable : {path}',
    'config.json_top_level'    => 'wishlist json : la valeur de premier niveau doit être un tableau',
    'config.json_entry_object' => 'wishlist json : chaque entrée doit être un objet',
    'config.yaml_continuation' => "wishlist yaml : continuation avant tout bloc '- name:'",
    'config.yaml_unparseable'  => 'wishlist yaml : ligne non analysable {line} : {found}',
    'config.yaml_block_mapping' => 'wishlist yaml : mappage en bloc sous `{field}:` à la ligne {line} : {found} — ce champ doit être une liste d\'entrées `- value`',
    'config.yaml_unterminated_quote' => 'wishlist yaml : guillemet non fermé dans la valeur : {found}',
    'config.entry_missing_field' => 'entrée de la wishlist #{index} : champ obligatoire manquant : {field}',
    'config.unknown_key' => 'champ inconnu `{key}` ignoré — clé non documentée',
    'config.unknown_key_nearmiss' => 'champ inconnu `{key}` ignoré — vouliez-vous dire `{field}` ?',
    'config.duplicate_name' => "wishlist : nom d'endpoint dupliqué `{name}` — toutes les lignes sont chargées ; les noms sont des identifiants",
    'config.field_not_scalar'  => 'entrée wishlist : le champ [{field}] doit être un scalaire, obtenu {type}',
    'config.too_large'          => 'le fichier de configuration dépasse la limite de {limit} octets : {path}',
    'config.list_too_long'      => 'entrée de la liste : le champ [{field}] contient plus des {limit} éléments autorisés par le chargeur',
    'config.field_not_list'       => 'entrée de la liste : le champ [{field}] doit être une liste de valeurs, pas une table clé-valeur',
    'config.encoding_utf16'       => '{path} est encodé en UTF-16 — ré-enregistrez la configuration en UTF-8',
    'config.unreadable'       => 'impossible de lire la configuration wishlist : {path}',
    'config.home_unset'       => 'impossible de développer ~ sans $HOME : {path}',
    'config.yaml_inline_flow' => 'wishlist yaml : collection de flux en ligne non prise en charge : {value} (utilisez une liste imbriquée)',

    // endpoint security
    'endpoint.option_injection' => 'endpoint wishlist : le champ [{field}] a une valeur non sûre commençant par un tiret [{value}]',
    'endpoint.host_empty' => "l'endpoint `{name}` a un hôte vide — une ligne sélectionnable a besoin d'un nom d'hôte",
    'endpoint.name_empty' => "l'endpoint a un nom vide — une ligne sélectionnable exige un nom",
    'endpoint.option_empty' => "l'endpoint `{name}` a une entrée d'option vide — une valeur -o vide est refusée",
    'endpoint.port_invalid'     => 'endpoint wishlist [{host}] : port invalide [{port}] — doit être un entier de 1 à 65535',


    // bin/candy-ssh-launcher
    'cli.usage'         => "Usage : candy-ssh-launcher [--config <chemin>] [--ssh <chemin>] [--from-ssh-config] [--list] [-h|--help] [-v|--version] [--] [endpoint]\nTouches : les flèches déplacent (j/k sont des lettres du filtre et ne déplacent jamais), la frappe filtre, Enter connecte, Ctrl+U vide la ligne, Ctrl+W supprime un mot, Ctrl+H efface en arrière, Esc annule\nCodes de sortie : 0 lancé ou listé, 1 configuration absente ou cassée ou binaire refusé, 2 option ou argument inconnu ou pas de terminal, 3 endpoint refusé au lancement, 130 annulé\nPas de terminal interactif ? --list affiche tous les endpoints, et un endpoint nommé exactement se lance quand même.\nUn -- seul termine l'analyse des options ; tout ce qui suit est ignoré — nommez l'endpoint avant.",
    'cli.unknown_arg'   => 'candy-ssh-launcher : argument inconnu : {arg}',
    'cli.no_config'     => 'candy-ssh-launcher : aucune configuration trouvée. Créez ~/.config/wishlist.yml (voir le démarrage rapide du README) ou passez --config <chemin>.',
    'cli.error'         => 'candy-ssh-launcher : {message}',
    'cli.cancelled'     => 'candy-ssh-launcher : annulé.',
    'cli.ssh_not_executable' => 'candy-ssh-launcher : binaire ssh introuvable ou non exécutable : {bin} — passez --ssh <chemin> si ssh se trouve ailleurs',
    'cli.missing_value'  => 'candy-ssh-launcher : {arg} nécessite une valeur',
    'cli.duplicate_arg'   => 'candy-ssh-launcher: {arg} donné deux fois — la dernière valeur l’emporterait en silence',
    'cli.unexpected_value' => 'candy-ssh-launcher: {arg} n’accepte pas de valeur',
    'cli.no_endpoints'   => 'candy-ssh-launcher : aucun endpoint dans {path}',
    'cli.not_a_terminal' => 'le sélecteur nécessite un terminal interactif : stdin et stdout doivent être des TTY. Utilisez --list pour une sortie lisible par machine.',
    'cli.config_unowned'   => 'candy-ssh-launcher : configuration refusée, appartenant à un autre utilisateur : {path} — la configuration est une entrée de confiance ; voir Sécurité dans le README.',
    'cli.config_writable'  => 'candy-ssh-launcher : configuration refusée, modifiable par le groupe ou par tous : {path} — resserrez-la en 0644 ou 0600, ou transmettez-la explicitement via --config.',
    'cli.project_local'    => 'candy-ssh-launcher : wishlist locale au projet utilisée : {path}',
    'cli.unsafe_option_notice' => 'candy-ssh-launcher: le point de terminaison demande -o {option} — {effect}',
    'cli.unsafe_option_effect_strict_host_key_checking' => 'la vérification des clés d\'hôte est dégradée — la clé du serveur peut rester non vérifiée',
    'cli.unsafe_option_effect_user_known_hosts_file' => 'la base de confiance des hôtes connus de l\'utilisateur est détournée',
    'cli.unsafe_option_effect_global_known_hosts_file' => 'la base de confiance système est détournée',
    'cli.unsafe_option_effect_log_level' => 'les avertissements ssh sont masqués',
    'cli.unsafe_option_effect_identity_agent' => 'l\'authentification est déléguée à une autre socket d\'agent',
    'cli.unsafe_option_effect_certificate_file' => 'un certificat d\'authentification supplémentaire est proposé',
    'cli.ssh_config_source'  => 'candy-ssh-launcher : import des endpoints depuis la configuration ssh : {path}',
    'cli.ssh_config_missing' => 'candy-ssh-launcher : pas de configuration ssh dans {path} — passez --config <path> avec --from-ssh-config pour nommer un autre fichier',
    'cli.config_is_ssh_config' => 'candy-ssh-launcher : {path} ressemble à une configuration OpenSSH, pas à un fichier wishlist — importez-la avec --from-ssh-config (éventuellement avec --config <path>)',

    // picker chrome
    'picker.title'       => '── wishlist ──',
    'picker.filter'      => 'filtre : ',
    'picker.no_matches'  => '  (aucune correspondance — Retour arrière ou Esc)',
    'picker.help'        => '↑/↓ sélection · Entrée connexion · Échap quitter · taper pour filtrer',
    'picker.help_keys'   => '⌫ effacer · Ctrl+U/W vider · PgUp/PgDn page · Début/Fin sauter',
    'picker.count'       => '  ({shown} sur {total})',
];

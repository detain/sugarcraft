<?php

/**
 * French translations for candy-sql.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.no_file' => 'fichier SQLite introuvable : {path}',
    'complete.in_literal' => 'rien à compléter dans une chaîne ou un commentaire',
    'complete.nothing' => 'rien à compléter — tapez le début d\'un mot-clé',
    'complete.none_keyword' => 'aucun mot-clé ne complète "{word}"',
    'complete.none_table' => 'aucune table ne complète "{word}"',
    'complete.none_column' => 'aucune colonne ne complète "{word}"',
    'complete.none_qualified' => 'aucune colonne de {qualifier} ne complète "{word}"',
    'complete.list' => '{count} complètent "{word}" : {list}{more}',
    'complete.done' => 'complété {word} → {insert}',
    'complete.inserted' => 'inséré {insert}',
    'edit.refuse_readonly' => 'session en lecture seule — l\'édition est désactivée',
    'edit.refuse_no_table' => 'ouvrez d\'abord l\'aperçu d\'une table — les résultats de requête ne s\'éditent pas sur place',
    'edit.refuse_no_rows' => 'aucune ligne sous le curseur',
    'edit.refuse_no_pk' => 'cette table n\'a pas de clé primaire — les lignes ne peuvent pas être adressées en sécurité ; écrivez l\'instruction dans le volet requête',
    'edit.refuse_pk_hidden' => 'la clé primaire de cette ligne est NULL ou un substitut binaire — elle ne peut pas être adressée',
    'edit.refuse_binary' => 'les cellules binaires ou volumineuses ne sont pas modifiables ici — utilisez une instruction dans le volet requête',
    'edit.refuse_schema' => 'impossible de lire le schéma de {table} — édition refusée',
    'edit.prompt_cell' => 'modifier {table}.{column} = {value}  (entrée aperçu · ctrl+n NULL · échap annule)',
    'edit.prompt_insert' => 'nouvelle ligne dans {table} — {column} ({type}) [{n}/{total}] = {value}  (entrée suivant · vide = DEFAULT · ctrl+n NULL · échap annule)',
    'edit.prompt_confirm' => '{sql}  (entrée valide · échap annule)',
    'edit.cancelled' => 'édition annulée',
    'edit.unchanged' => 'valeur inchangée — rien d\'écrit',
    'edit.done_update' => '1 ligne mise à jour dans {table}',
    'edit.done_insert' => '1 ligne insérée dans {table}',
    'edit.done_delete' => '1 ligne supprimée de {table}',
    'edit.none_changed' => 'aucune ligne modifiée — la valeur y était déjà ou la ligne a disparu ; aperçu actualisé',
    'edit.failed' => 'échec de l\'écriture — annulée, rien n\'a changé : {reason}',
    'edit.too_many' => 'refusé : l\'instruction toucherait {count} lignes — annulée, rien n\'a changé',
    'ui.title.tables' => ' tables ',
    'ui.title.rows' => ' lignes ',
    'ui.title.query' => ' requête ',
    'ui.title.admin' => ' admin ',
    'ui.title.explain' => ' plan ',
    'ui.help.query' => 'tab  changer de volet  ·  ctrl+r / ctrl+e / ctrl+entrée  exécuter  ·  entrée  nouvelle ligne  ·  ↑/↓  historique  ·  échap / ctrl+c  annuler la requête  ·  ctrl+c  quitter à l’inactivité',
    'ui.help.rows' => 'tab  changer de volet  ·  j/k  ligne  ·  h/l  cellule  ·  e  modifier  ·  o  nouvelle ligne  ·  D  supprimer  ·  y  copier  ·  x  exporter  ·  q / échap  quitter',
    'ui.help.browse' => 'tab  changer de volet  ·  entrée  charger la table  ·  x  exporter  ·  i  importer  ·  q / échap  quitter',
    'ui.help.empty' => 'tab  changer de volet  ·  q / échap  quitter',
    'param.prompt' => 'espace réservé {index}/{total} ({label}) - saisir la valeur, Entrée lie (vide = NULL), Échap annule',
    'param.line' => 'paramètre {label} ({index}/{total}) = {value} · vide = NULL · Entrée suivante · Échap annule',
    'param.cancel' => 'saisie du paramètre annulée - requête non exécutée',
    'param.mixed' => 'mélanger ? et :name non pris en charge - choisissez un style',
    'help.title' => 'aide clavier — panneau {pane}',
    'help.close' => 'appuyez sur une touche pour fermer',
    'help.cycle' => 'changer de panneau',
    'help.list_cursor' => 'déplacer le curseur de liste',
    'help.editor_cursor' => 'déplacer le curseur de l’éditeur',
    'help.cell_cursor' => 'déplacer le curseur de cellule',
    'help.page_browse' => 'paginer l’aperçu de la table par fenêtres de 100 lignes',
    'help.edit_cell' => 'modifier la cellule sous le curseur',
    'help.insert_row' => 'insérer une ligne',
    'help.delete_row' => 'supprimer la ligne sous le curseur',
    'help.yank_cell' => 'copier la cellule dans le presse-papiers',
    'help.load_table' => 'charger la table surlignée',
    'help.newline' => 'nouvelle ligne dans l’éditeur',
    'help.run' => 'exécuter la requête',
    'help.fav_add' => 'enregistrer dans les favoris',
    'help.fav_remove' => 'retirer des favoris',
    'help.backspace' => 'supprimer le dernier caractère',
    'help.file_line' => 'ouvrir la ligne export / import',
    'help.history_trend' => 'lire la tendance de l’historique',
    'help.tx' => 'contrôle des transactions (:tx)',
    'help.param_prompt' => 'demande chaque paramètre lié',
    'help.overlay' => 'cette aide clavier',
    'help.quit' => 'annuler l’exécution / quitter selon le panneau',
    'help.cancel_quit' => 'annuler la requête en cours, sinon quitter',
    'help.ad_pause' => 'suspendre/reprendre l’actualisation',
    'help.ad_reset' => 'rafraîchir les données (vider le cache)',
    'help.ad_rows' => 'naviguer dans les lignes',
    'help.ad_edit' => 'modifier la variable sélectionnée',
    'help.ad_rw_filter' => 'basculer le filtre lecture/écriture',
    'help.ad_search' => 'cibler le champ de recherche',
    'help.ad_sleeping_filter' => 'masquer les endormies',
    'help.ad_background_filter' => 'masquer les tâches de fond',
    'help.ad_info_filter' => 'ignorer les infos complètes',
    'help.ad_kill' => 'armer le kill connexion/requête',
    'help.ad_detail_tabs' => 'activer les onglets de détail ; Tab / 1 - 3 changent, Esc quitte',
    'help.ad_confirm' => 'déclencher l’action armée (sinon annuler)',
    'help.ad_stage' => 'préparer le commit (PerfSchema)',
    'help.ad_units' => 'basculer le format des unités (Rapports)',
    'help.ad_csv' => 'construire le CSV en mémoire de page (Rapports)',
    'help.ad_alerts' => 'rejeter toutes les alertes (Tableau de bord)',
    'help.ad_debug' => 'vider le journal / couloir d’erreurs (Débogage)',
    'help.ad_pages' => 'changer de page d’administration',
    'yank.refuse_no_cell' => 'aucune cellule sous le curseur',
    'yank.osc52' => 'cellule copiée dans le presse-papiers - le terminal peut ignorer OSC 52',
    'yank.plain' => 'pas d’OSC 52 dans ce terminal - texte de la cellule : {text}',
    'yank.plain_null' => 'pas d’OSC 52 dans ce terminal - la cellule est NULL',
    'yank.too_big' => 'la cellule fait {bytes} octets - au-delà de la limite OSC 52',
    'ui.help.result' => 'tab  changer de volet  ·  j/k  ligne  ·  h/l  cellule  ·  y  copier  ·  x  exporter  ·  q / échap  quitter',
    'ui.help.admin' => '1-{count}  choisir la page  ·  j/k  naviguer  ·  p  pause  ·  r  réinitialiser  ·  tab  changer de volet  ·  q  retour  ·  échap  annuler dialogue ou requête',
    'ui.no_tables' => '(aucune table)',
    'ui.no_match' => '(aucune correspondance)',
    'ui.loading' => 'chargement…',
    'ui.empty' => '(vide)',
    'ui.admin_unavailable' => 'page d\'administration indisponible : {reason}',
    'ui.error' => 'erreur : {message}',
    'io.prompt_export' => 'vers CSV → {path}  (entrée écrit · échap annule)',
    'io.prompt_replace' => 'REMPLACER {path} ?  (entrée confirme · échap annule)',
    'io.prompt_import_path' => 'importer CSV ← {path}  (entrée · échap annule)',
    'io.prompt_import_table' => 'import de {source} → table {table}  (entrée · échap annule)',
    'bar.tables' => 'Tables : {count}',
    'bar.cycle' => 'Tab:changer',
    'bar.navigate' => '↑↓:naviguer',
    'bar.load' => 'Entrée:charger',
    'bar.run' => 'Ctrl+R:exécuter',
    'bar.select' => '1-{count}:choisir',
    'bar.nav' => 'j/k:nav',
    'bar.quit' => 'q:quitter',
    'bar.paused' => '[EN PAUSE]',
    'bar.tx' => '[TX]',
    'picker.title' => 'connexions enregistrées',
    'picker.help' => '[↑↓/j/k] choisir   [Entrée] connecter   [q] annuler',
    'result.empty' => '(jeu de résultats vide)',
    'explain.no_plan' => '(aucun plan de requête — la requête n\'a renvoyé aucune ligne)',
    'explain.title' => ' PLAN DE REQUÊTE ',
    'status.live_refresh_off' => 'actualisation en direct de l\'admin désactivée — ssl-mode vérifié TLS (transport synchrone uniquement)',
    'status.async_failed' => 'La commande asynchrone a échoué : {message}',
    'status.file_cancelled' => 'ligne de fichier annulée',
    'status.path_required' => 'un chemin est requis — échap annule',
    'status.no_such_file' => 'fichier introuvable — continuez à saisir ou échap annule',
    'status.table_required' => 'nommez la table cible — échap annule',
    'status.export_failed' => 'échec de l\'export : {message}',
    'status.exported' => '{count} lignes exportées vers {path}',
    'status.export_nothing' => 'rien à exporter — exécutez une requête ou choisissez une table d\'abord',
    'status.import_failed' => 'échec de l\'import : {message}',
    'status.imported' => '{path} importé dans {table}',
    'status.history' => 'historique {pos}/{count}',
    'status.conn_lost' => 'connexion perdue ; réessayez',
    'status.destructive' => '⚠ instruction destructive — ctrl+r à nouveau (sans modification) pour confirmer',
    'status.running' => 'exécution de la requête…',
    'status.explain_failed' => 'échec d\'EXPLAIN : {message}',
    'status.explain_plan' => 'plan d\'exécution — toute requête ou aperçu de table le remplace',
    'status.end_of_table' => 'fin de la table — pas d\'autre page',
    'status.first_page' => 'déjà à la première page',
    'status.nothing_to_save' => 'rien à enregistrer',
    'status.saved' => 'enregistré ({count})',
    'status.removed' => 'supprimé ({count})',
    'status.affected_one' => '1 ligne modifiée',
    'status.affected' => '{count} lignes modifiées',
    'status.row_one' => '1 ligne',
    'status.rows' => '{count} lignes',
    'status.page' => 'page {page} (lignes {first}–{last})',
    'editor.placeholder' => '-- saisissez du SQL, ctrl+r pour exécuter --',
    'err.async_query_unsupported' => 'Ce pilote ne prend pas en charge les requêtes asynchrones',
    'err.async_browse_unsupported' => 'Navigation asynchrone non prise en charge par ce pilote',
    'dash.title' => 'Tableau de bord des performances',
    'dash.fetching' => 'Récupération des métriques du serveur...',
    'dash.back_hint' => 'Appuyez sur [q] pour revenir à la vue des tables',
    'dash.recent_queries' => 'Requêtes récentes',
    'dash.no_queries' => '(aucune requête pour l\'instant)',
    'dash.header_pg' => 'Tableau de bord des performances{status} | PostgreSQL {version}{uptime}',
    'dash.header_mysql' => 'Tableau de bord des performances{status} | MySQL {version} | Disponibilité : {uptime}',
    'dash.uptime_segment' => ' | Disponibilité : {uptime}',
    'pane.process_list' => 'Liste des processus',
    'pane.variables' => 'Variables',
    'pane.status' => 'Statut',
    'pane.query_stats' => 'Statistiques des requêtes',
    'pane.dashboard' => 'Tableau de bord',
    'pane.table_stats' => 'Statistiques des tables',
    'pane.perf_schema' => 'Performance Schema',
    'pane.debug' => 'Débogage',
    'page.no_data' => 'Aucune donnée disponible pour l\'instant.',
    'page.error' => 'Erreur : {message}',
    'page.loading' => 'Chargement…',
    'page.fetching' => 'Récupération des données du serveur.',
    'debug.title' => 'Journal de débogage',
    'debug.entries' => ' ({count} entrées)',
    'debug.errors_only' => '[erreurs seulement]',
    'debug.empty' => '(aucune entrée de journal)',
    'debug.more' => '↑ {count} entrées de plus',
    'debug.help' => '[j/k] nav  [f] erreurs seules  [c] effacer  [q] retour',
    'reports.cannot_access' => 'Impossible d\'accéder aux rapports de performance : {message}',
    'reports.title' => 'Rapports de performance',
    'reports.categories' => 'Catégories',
    'reports.no_data' => '(aucune donnée)',
    'reports.loading' => 'Chargement des rapports…',
    'reports.loading_one' => 'Chargement de {caption}…',
    'reports.no_data_for' => 'Aucune donnée disponible pour {caption}',
    'reports.help' => '[j/k] lignes  [h/l] catégorie  [[]/[]] rapport  [,/.] colonne  [c] unité  [r] actualiser  [x] exporter  [q] retour',
    'reports.unavailable' => 'Rapports de performance indisponibles',
    'reports.ensure' => 'Assurez-vous d\'utiliser MySQL 5.6.6+ avec performance_schema=enabled et le schéma sys installé.',
    'conn.kill_cancelled' => 'Kill annulé',
    'conn.none_selected' => 'Aucune connexion sélectionnée',
    'conn.refuse_background' => 'Refus de tuer un thread d\'arrière-plan',
    'conn.verb_kill_query' => 'Kill de la requête',
    'conn.verb_kill' => 'Kill',
    'conn.sent' => '{verb} envoyé à la connexion {id}',
    'conn.failed' => '{verb} a échoué pour la connexion {id}',
    'conn.confirm_verb_query' => 'Annuler la requête en cours sur',
    'conn.confirm_verb_kill' => 'KILL',
    'conn.confirm' => '{verb} connexion {id} ({user}@{host}) ?  [y] confirmer   [autre touche] annuler',
    'conn.help_empty' => '[j/k] nav  [f] filtre  [r] actualiser',
    'conn.help_full' => '[j/k] nav  [K] kill  [X] kill de requête  [f] filtre  [r] actualiser',
    'conn.help_tabs' => '[tab/1-3] onglet de détail  [esc] terminé',
    'conn.footer_rows' => '{total} connexions',
    'conn.tab_details' => 'Détails',
    'conn.tab_attributes' => 'Attributs',
    'conn.tab_mdl' => 'MDL',
    'conn.detail_none' => 'Aucune donnée {tab} pour le thread {id}',
    'conn.detail_pending' => 'Thread {id} : appuyez sur [enter] pour charger {tab}',
    'conn.vars_fail' => 'Impossible de récupérer les variables du serveur',
    'vars.load_fail' => 'Impossible de charger les variables : {message}',
    'vars.unknown_error' => 'Erreur inconnue',
    'vars.not_dynamic' => 'Erreur 1238 : \'{name}\' n\'est pas dynamique — appuyez sur [p] pour PERSIST_ONLY',
    'vars.new_value' => 'nouvelle valeur > ',
    'vars.edit_head' => 'Modifier ({mode}) {name} (actuel : {current})',
    'vars.scope_explain' => 'GLOBAL = exécution seulement (perdu au redémarrage) · PERSIST = exécution + fichier de configuration · PERSIST_ONLY = fichier de configuration seulement (appliqué au prochain redémarrage)',
    'vars.edit_help' => 'Saisissez la nouvelle valeur, [p] changer de mode, [Entrée] confirmer, [Échap] annuler',
    'reports.back' => '[q] retour',
    'err.dsn_empty' => 'Le DSN ne peut pas être vide',
    'err.dsn_no_separator' => 'DSN invalide : séparateur "://" manquant',
    'err.driver_unsupported' => 'Pilote non pris en charge : {driver}',
    'err.dsn_sqlite_invalid' => 'DSN SQLite invalide',
    'err.dsn_parse_failed' => 'DSN invalide : échec de parse_url()',
    'err.dsn_no_host' => 'DSN invalide : hôte manquant',
    'err.driver_choose' => 'Pilote non pris en charge : {driver} — choisissez parmi {list}',
    'err.args_missing' => 'Arguments requis manquants : passez --driver et --db (ou utilisez --dsn)',
    'err.opt_needs_value' => 'L\'option --{name} nécessite une valeur',
    'err.opt_unknown' => 'Option inconnue : --{name}',
    'err.csv_not_found' => 'Fichier CSV introuvable : {path}',
    'err.csv_unreadable' => 'Le fichier CSV \'{path}\' est illisible : vérifiez qu\'il existe et qu\'il est lisible',
    'err.csv_no_headers' => 'Impossible de lire les en-têtes CSV de : {path}',
    'err.csv_no_columns' => 'Le fichier CSV n\'a aucune colonne : {path}',
    'err.dest_unwritable' => 'Impossible d\'ouvrir la destination \'{path}\' en écriture : vérifiez que le répertoire existe et est accessible en écriture',
    'err.export_buffer' => 'Le tampon d\'export n\'a pas pu être créé',
    'err.csv_partial' => 'L\'export CSV de {table} a écrit {written} lignes sur {expected} — la table a changé pendant l\'export ou le pilote a ignoré la fenêtre de pagination ; refus de présenter un fichier partiel comme complet',
    'err.sql_partial' => 'Le dump SQL de {table} a écrit {written} lignes sur {expected} — la table a changé pendant le dump ou le pilote a ignoré la fenêtre de pagination ; refus de présenter un fichier partiel comme complet',
    'err.table_unreadable' => 'Table introuvable ou illisible : {table} ({message})',
    'err.dml_no_prepare' => 'cette connexion ne peut pas exécuter d\'instructions préparées',
    'err.dml_refused' => 'le serveur a refusé l\'instruction',
    'alert.connection_critical' => 'Utilisation des connexions critique',
    'alert.connection_elevated' => 'Utilisation des connexions élevée',
    'alert.aborted_elevated' => 'Taux de connexions interrompues élevé',
    'alert.thread_elevated' => 'Nombre de threads en cours élevé',
    'alert.slow_query_time' => 'Durée de requête lente fixée à {seconds}s',
    'alert.connections_at' => 'Connexions à {pct}% du maximum ({connected}/{max})',
    'alert.connection_error_one' => '{count} erreur de connexion détectée',
    'alert.connection_error_other' => '{count} erreurs de connexion détectées',
    'alert.threshold_ratio_connection_warning' => 'Le seuil d’avertissement de connexion doit être compris entre 0.0 et 1.0',
    'alert.threshold_ratio_connection_critical' => 'Le seuil critique de connexion doit être compris entre 0.0 et 1.0',
    'alert.threshold_ratio_thread_running' => 'Le seuil de threads en cours doit être compris entre 0.0 et 1.0',
    'alert.threshold_aborted_rate' => 'Le seuil du taux d’interruption doit être >= 0.0',
    'alert.threshold_slow_query' => 'Le seuil de requête lente doit être >= 0.0',
    'alert.threshold_connection_errors' => 'Le seuil d’erreurs de connexion doit être >= 0',
    'history.err_mkdir' => 'Impossible de créer le répertoire d’historique : {dir}',
    'history.err_chmod' => 'Impossible de sécuriser le fichier d’historique : {path} (mode {mode})',
    'history.err_unusable' => 'Le stockage de l’historique est inutilisable : {error} — supprimez le fichier d’historique ou corrigez ses permissions.',
    'query.cancelled' => 'Requête asynchrone annulée',
    'tx.unknown' => 'Commande inconnue {command} — :tx démarre, valide ou annule une transaction',
    'tx.async_refusal' => ':tx est épinglé à une connexion asynchrone ; une instruction avec des espaces réservés ne peut pas l\'emprunter. Validez ou annulez d\'abord la transaction, ou exécutez l\'instruction liée sans :tx asynchrone ouvert.',
    'tx.already_open' => 'Une transaction est déjà ouverte — :tx commit ou :tx rollback',
    'tx.no_tx' => 'Aucune transaction ouverte — :tx en démarre une',
    'tx.opened' => 'Transaction démarrée — les instructions y sont groupées jusqu’à :tx commit ou :tx rollback',
    'tx.committed' => 'Transaction validée',
    'tx.rolled_back' => 'Transaction annulée',
    'tx.arm_rollback' => 'ROLLBACK rejette toutes les modifications depuis BEGIN — appuyez de nouveau sur la touche d’exécution pour confirmer',
    'tx.failed' => 'Échec de la commande de transaction : {message}',
    'history.none' => 'Rien à lire — l’historique d’état n’enregistre que les sessions de la famille MySQL (option --history)',
    'history.empty' => 'Aucun échantillon sur les {minutes} dernières minutes — la tendance en exige au moins deux',
    'history.unreadable' => 'Magasin d’historique illisible : {message}',
    'history.status' => 'Tendance de l’historique — {samples} lignes sur les {minutes} dernières minutes',
    'query.timed_out' => 'La requête asynchrone a expiré après {seconds}s',
    'reports.err_meta_missing' => 'Fichier de métadonnées de rapports introuvable : {path}',
    'reports.err_meta_read' => 'Échec de lecture du fichier de métadonnées de rapports : {path}',
    'reports.err_not_in_catalog' => 'Rapport introuvable dans le catalogue : {name}',
    'reports.err_view_unavailable' => 'Vue indisponible sur ce serveur : {name}',
    'reports.err_loading' => 'Erreur lors du chargement du rapport : {error}',
    'variables.err_meta_missing' => 'Fichier de métadonnées de variables introuvable : {path}',
    'variables.err_meta_read' => 'Échec de lecture du fichier de métadonnées de variables : {path}',
    'resilience.statement_timeout_default' => 'Délai d’exécution de l’instruction dépassé',
    'resilience.statement_timeout_after' => 'Délai d’exécution de l’instruction dépassé après {seconds} s',
    'variables.err_prepare' => 'Impossible de préparer l’instruction sur cette connexion',
    'variables.err_not_editable' => 'Variable non modifiable',
    'variables.err_persist_mariadb' => 'La persistance nécessite MariaDB 11.1+ — ce serveur n’implémente pas SET PERSIST.',
    'variables.err_persist_mysql' => 'La persistance nécessite MySQL 8.0.16+ — ce serveur n’implémente pas SET PERSIST.',
    'conn.err_empty_user_mysql' => 'ReactMysqlConnection : nom d’utilisateur vide — refus de se connecter à MySQL avec l’identité supposée « root » ; indiquez un utilisateur explicite',
    'conn.err_empty_user_pg' => 'ReactPostgresConnection : nom d’utilisateur vide — refus de se connecter à PostgreSQL avec l’identité supposée « postgres » ; indiquez un utilisateur explicite',
    'conn.err_sslmode_unrecognised' => 'ReactPostgresConnection : sslmode « {mode} » non reconnu ; valeurs attendues : {allowed} — ignorer silencieusement une faute de frappe dégraderait vers « prefer », qui admet le texte clair',
    'store.err_read' => 'Impossible de lire le fichier de connexions : {path} (supprimez-le ou corrigez ses permissions)',
    'store.err_json' => 'Le fichier de connexions n’est pas du JSON valide ({error}) : {path}',
    'store.err_shape' => 'Le fichier de connexions doit être un objet JSON avec une table « connections » : {path}',
    'store.err_connections_type' => 'La valeur « connections » doit être un objet JSON nom -> paramètres : {path}',
    'store.err_unknown' => 'Connexion inconnue \'{name}\' — connexions enregistrées : {saved}',
    'store.none' => '(aucune)',
    'store.err_pass_env_unset' => 'La connexion \'{name}\' lit son mot de passe depuis ${var} — exportez-le avant de vous connecter',
    'store.err_mkdir' => 'Impossible de créer le répertoire des connexions : {dir}',
    'store.err_write' => 'Impossible d’écrire le fichier de connexions : {path}',
    'store.err_replace' => 'Impossible de remplacer le fichier de connexions : {path}',
    'store.err_entry_type' => 'La connexion \'{name}\' doit correspondre à un objet JSON de paramètres',
    'store.err_plaintext_pass' => 'La connexion \'{name}\' stocke un \'pass\' en clair — connections.json ne contient jamais de secrets : remplacez-le par "pass-env": "VAR_NAME"',
    'store.err_unknown_setting' => 'La connexion \'{name}\' a un paramètre inconnu \'{field}\' — autorisés : {allowed}',
    'store.err_setting_type' => 'Le paramètre \'{field}\' de la connexion \'{name}\' doit être une chaîne ou un nombre',
    'store.err_setting_empty' => 'Le paramètre \'{field}\' de la connexion \'{name}\' ne doit pas être vide',
    'store.err_needs_driver' => 'La connexion \'{name}\' nécessite un \'driver\'',
    'store.err_driver' => 'La connexion \'{name}\' utilise un pilote non pris en charge \'{driver}\' — choisissez parmi : {allowed}',
    'store.err_port' => 'Le paramètre \'port\' de la connexion \'{name}\' doit être un nombre',
    'store.err_pass_env' => 'Le paramètre \'pass-env\' de la connexion \'{name}\' doit être un nom de variable d’environnement',
    'store.err_name' => 'Nom de connexion invalide \'{name}\' — utilisez lettres, chiffres, point, tiret ou tiret bas (1-64 caractères)',
    'store.err_secure' => 'Impossible de sécuriser {path} (mode {mode})',
    'db.err_dsn_semicolon' => 'L’hôte et le nom de la base ne doivent pas contenir \';\' — c’est le séparateur d’options du DSN PDO',
    'db.err_unknown_pg_ssl' => 'ssl-mode PostgreSQL inconnu : {mode}',
    'db.err_unknown_mysql_ssl' => 'ssl-mode MySQL inconnu : {mode}',
    'db.err_pg_driver' => 'Impossible de se connecter à un pilote non PostgreSQL avec le connecteur PostgreSQL',
    'db.err_mysql_driver' => 'Le connecteur MySQL n’accepte que le pilote mysql (reçu \'{driver}\')',
    'db.err_reconnect' => 'Échec de la reconnexion après une erreur de connexion : {error}',
    'db.err_quote_no_connection' => 'Impossible d’échapper sans connexion',
    'dml.err_key_required' => 'une clé de ligne est requise : instruction pouvant toucher plus d’une ligne refusée',
    'dml.err_key_null' => 'la colonne clé {column} est NULL : la ligne ne peut pas être adressée',
    'dml.err_empty_table' => 'le nom de la table ne doit pas être vide',
    'dml.err_empty_column' => 'le nom de la colonne ne doit pas être vide',
    'dml.err_empty_key_column' => 'le nom de la colonne clé ne doit pas être vide',
    'status.already_saved' => 'déjà enregistré ({count})',
    'status.not_in_favorites' => 'absent des favoris ({count})',
    'status.gtid_mariadb' => 'GTID_MODE n’est pas disponible : MariaDB n’a pas de variable gtid_mode.',
    'status.gtid_version' => 'GTID_MODE nécessite MySQL 5.7.6 ou plus récent (le serveur est {version}).',
    'caption.blocks_hit' => 'Blocs en cache',
    'caption.blocks_read' => 'Blocs lus',
    'caption.buffer_pool_read_reqs' => 'Requêtes de lecture du buffer pool',
    'caption.buffer_pool_usage' => 'Utilisation du buffer pool',
    'caption.buffer_pool_write_reqs' => 'Requêtes d’écriture du buffer pool',
    'caption.bytes_in' => 'Octets reçus',
    'caption.bytes_out' => 'Octets envoyés',
    'caption.cache_hit_rate' => 'Taux de succès du cache',
    'caption.commits' => 'Validations',
    'caption.connections' => 'Connexions',
    'caption.deadlocks' => 'Interblocages',
    'caption.disk_reads_not_from_pool' => 'Lectures disque (hors pool)',
    'caption.disk_write_requests' => 'Requêtes d’écriture disque',
    'caption.doublewrite_writes' => 'Écritures doublewrite',
    'caption.innodb_disk_reads' => 'Lectures disque InnoDB',
    'caption.innodb_disk_writes' => 'Écritures disque InnoDB',
    'caption.insert_buffer' => 'Tampon d’insertion',
    'caption.pages_created' => 'Pages créées',
    'caption.pages_flushed' => 'Pages vidées',
    'caption.pages_read' => 'Pages lues',
    'caption.read_ahead' => 'Lecture anticipée',
    'caption.redo_log_bytes_written' => 'Octets écrits dans le redo log',
    'caption.redo_log_writes' => 'Écritures du redo log',
    'caption.rollbacks' => 'Annulations',
    'caption.row_lock_time' => 'Durée de verrouillage de lignes',
    'caption.row_lock_waits' => 'Attentes de verrous de lignes',
    'caption.shared_buffers' => 'Tampons partagés',
    'caption.sql_statements' => 'Instructions SQL',
    'caption.table_open_cache' => 'Cache des tables ouvertes',
    'caption.temp_bytes' => 'Octets temporaires',
    'caption.temp_files' => 'Fichiers temporaires',
    'caption.transactions' => 'Transactions',
    'caption.tuples_fetched' => 'Tuples récupérés',
    'caption.tuples_returned' => 'Tuples retournés',
    'caption.traffic' => 'Trafic',
    'caption.key_efficiency' => 'Efficacité des clés',
    'caption.selects_per_second' => 'Selects par seconde',
    'caption.innodb_buffer_usage' => 'Utilisation du tampon InnoDB',
    'caption.innodb_reads_per_second' => 'Lectures InnoDB par seconde',
    'caption.innodb_writes_per_second' => 'Écritures InnoDB par seconde',
    'widget.tip.bytes_in' => 'Trafic entrant : {Bytes_received} octets au total',
    'widget.tip.bytes_out' => 'Trafic sortant : {Bytes_sent} octets au total',
    'widget.tip.client_connections' => 'Connexions clientes : {Threads_connected}',
    'widget.tip.connections_level' => 'Niveau de connexions par rapport à max_connections',
    'widget.tip.table_open_cache' => 'Taux de succès du cache des tables ouvertes',
    'widget.tip.sql_statements' => 'Débits d’instructions SQL : select / insert / update / delete / create / alter / drop',
    'widget.tip.buffer_pool_usage' => 'Pourcentage d’utilisation du buffer pool InnoDB (en octets)',
    'widget.tip.buffer_pool_read_reqs' => 'Requêtes de lecture du buffer pool InnoDB par seconde',
    'widget.tip.buffer_pool_write_reqs' => 'Requêtes d’écriture du buffer pool InnoDB par seconde',
    'widget.tip.disk_reads_not_from_pool' => 'Lectures du buffer pool InnoDB depuis le disque par seconde',
    'widget.tip.innodb_disk_writes' => 'Octets de données InnoDB écrits sur disque par seconde',
    'widget.tip.disk_write_requests' => 'Requêtes d’écriture du fichier de données InnoDB par seconde',
    'widget.tip.innodb_disk_reads' => 'Octets de données InnoDB lus depuis le disque par seconde',
    'widget.tip.row_lock_waits' => 'Attentes de verrous de lignes InnoDB par seconde',
    'widget.tip.row_lock_time' => 'Durée de verrouillage de lignes InnoDB par seconde (millisecondes)',
    'widget.tip.pages_flushed' => 'Pages InnoDB vidées par seconde',
    'widget.tip.pages_created' => 'Pages InnoDB créées par seconde',
    'widget.tip.pages_read' => 'Pages InnoDB lues par seconde',
    'widget.tip.insert_buffer' => 'Taille du tampon d’insertion InnoDB (pages)',
    'widget.tip.read_ahead' => 'Lecture anticipée du buffer pool InnoDB par seconde',
    'widget.tip.redo_log_bytes_written' => 'Octets écrits dans le redo log InnoDB par seconde',
    'widget.tip.redo_log_writes' => 'Écritures du redo log InnoDB par seconde',
    'widget.tip.doublewrite_writes' => 'Écritures doublewrite InnoDB par seconde',
    'widget.tip.alter_rate' => 'Débit de commandes ALTER (tous les Com_alter_*)',
    'widget.tip.create_rate' => 'Débit de commandes CREATE (tous les Com_create_*)',
    'widget.tip.drop_rate' => 'Débit de commandes DROP (tous les Com_drop_*)',
    'widget.tip.select_rate' => 'Débit de SELECT',
    'widget.tip.insert_rate' => 'Débit d’INSERT',
    'widget.tip.update_rate' => 'Débit d’UPDATE',
    'widget.tip.delete_rate' => 'Débit de DELETE',
    'widget.tip.tuples_fetched_total' => 'Lignes récupérées de la BD : {tup_fetched} au total',
    'widget.tip.tuples_fetched_rate' => 'Débit de récupération de lignes',
    'widget.tip.tuples_returned_total' => 'Lignes retournées au client : {tup_returned} au total',
    'widget.tip.tuples_returned_rate' => 'Débit de retour de lignes',
    'widget.tip.blocks_read_total' => 'Blocs disque lus : {blks_read} au total',
    'widget.tip.blocks_hit_total' => 'Succès du cache tampon : {blks_hit} au total',
    'widget.tip.active_backends' => 'Backends actifs : {numbackends}',
    'widget.tip.transaction_rates' => 'Débits de transactions : validations / annulations',
    'widget.tip.commit_rate' => 'Débit de validation des transactions',
    'widget.tip.rollback_rate' => 'Débit d’annulation des transactions',
    'widget.tip.tuple_insert_rate' => 'Débit d’insertion de tuples',
    'widget.tip.tuple_update_rate' => 'Débit de mise à jour de tuples',
    'widget.tip.tuple_delete_rate' => 'Débit de suppression de tuples',
    'widget.tip.deadlock_rate' => 'Débit d’interblocages',
    'widget.tip.shared_buffers' => 'Configuration shared_buffers de PostgreSQL (taille du buffer pool)',
    'widget.tip.cache_hit_rate' => 'Taux de succès du cache tampon : blks_hit / (blks_hit + blks_read)',
    'widget.tip.temp_files' => 'Débit de création de fichiers temporaires',
    'widget.tip.temp_bytes' => 'Octets écrits dans les fichiers temporaires par seconde',
    'dash.data_written' => 'données écrites {kb} ko/s',
    'dash.writes_ops' => 'écritures {n} ops/s',
    'dash.log_written' => 'journal écrit {kb} ko/s',
    'dash.read_reqs' => 'requêtes de lecture {n} pages/s',
    'dash.write_reqs' => 'requêtes d’écriture {n} pages/s',
    'dash.disk_reads' => 'lectures disque {n} /s',
    'metrics.busy_proxy' => 'proxy d’activité {pct}%',
    'metrics.cpu_load' => 'charge CPU {load}',
    'metrics.no_samples' => 'pas encore d’échantillons',
    'metrics.connections_count' => '{count} connexions',
    'metrics.traffic_rate' => '{kb} kb/s',
    'metrics.server_metrics' => 'Métriques du serveur',
    'explain.query_block' => 'BLOC DE REQUÊTE #{id} (coût : {cost})',
    'variables.footer_tree' => '[j/k] arbre',
    'variables.footer_rows' => '[j/k] lignes',
    'variables.footer_categories' => '[c] catégories',
    'variables.footer_edit' => '[Enter/e] modifier (dynamique)',
    'variables.footer_rw_filter' => '[w] filtre rw',
    'variables.footer_search' => '[s] rechercher',
    'variables.footer_back' => '[q] retour',
    'srv.title' => 'État du serveur',
    'srv.features' => 'Fonctionnalités',
    'srv.stored_programs' => 'Programmes stockés',
    'srv.directories' => 'Répertoires',
    'srv.data_directory' => 'Répertoire de données',
    'srv.temp_directory' => 'Répertoire temporaire',
    'srv.log_directory' => 'Répertoire des journaux',
    'srv.pid_file' => 'Fichier PID',
    'srv.tls_active' => 'TLS actif',
    'srv.tls_cipher' => 'Chiffrement TLS',
    'srv.tls_version' => 'Version TLS',
    'srv.ssl_support' => 'Prise en charge SSL',
    'srv.ssl_ca' => 'CA SSL',
    'srv.ssl_cert' => 'Certificat SSL',
    'srv.ssl_key' => 'Clé SSL',
    'srv.tls_secure' => 'TLS / connexion sécurisée',
    'srv.replication' => 'Réplication',
    'srv.repl_denied' => 'Privilèges insuffisants (REPLICATION CLIENT)',
    'srv.repl_error' => 'Erreur d’accès à l’état de la réplication',
    'srv.not_configured' => 'Non configuré',
    'srv.channel' => 'Canal',
    'srv.source_host' => 'Hôte source',
    'srv.source_port' => 'Port source',
    'srv.replica_io' => 'IO du réplica en cours',
    'srv.replica_sql' => 'SQL du réplica en cours',
    'srv.seconds_behind' => 'Secondes de retard sur la source',
    'srv.relay_log_file' => 'Fichier de relay log',
    'srv.relay_pos' => 'Position relay',
    'srv.repl_channel_title' => 'Réplication › {channel}',
    'srv.default' => 'Par défaut',
    'srv.firewall' => 'Pare-feu',
    'srv.mysql_firewall' => 'Pare-feu MySQL',
    'srv.caught_up' => '0 s (à jour)',
    'srv.host' => 'Hôte',
    'srv.socket' => 'Socket',
    'srv.port' => 'Port',
    'srv.version' => 'Version',
    'srv.uptime' => 'Durée de fonctionnement',
    'srv.running_since' => 'En fonctionnement depuis',
    'srv.unknown' => 'Inconnu',
    'srv.server_information' => 'Informations sur le serveur',
    'perf.tab_easy_setup' => 'Configuration facile',
    'perf.tab_instruments' => 'Instruments',
    'perf.tab_consumers' => 'Consommateurs',
    'perf.tab_actors' => 'Acteurs',
    'perf.tab_objects' => 'Objets',
    'perf.tab_threads' => 'Threads',
    'perf.tab_options' => 'Options',
    'perf.title' => 'Performance Schema',
    'perf.read_only' => '[LECTURE SEULE]',
    'perf.nothing_to_commit' => 'Rien à valider',
    'perf.commit_planning_failed' => 'Échec de la planification de la validation : {error}',
    'perf.err_prepare' => 'Échec de la préparation de l’instruction : {sql}',
    'perf.committed_one' => '{count} instruction validée',
    'perf.committed_other' => '{count} instructions validées',
    'perf.applied_one' => '{label} appliqué — {count} instruction',
    'perf.applied_other' => '{label} appliqué — {count} instructions',
    'perf.commit_failed' => '{label} a échoué à l’instruction {position} sur {total} : {error} — les instructions précédentes ont été appliquées, l’état du serveur est partiel.',
    'perf.err_access_denied' => 'Accès refusé : privilèges requis manquants',
    'perf.err_not_enabled' => 'Performance Schema n’est pas activé',
    'perf.err_cannot_connect' => 'Impossible de se connecter à la base de données',
    'perf.state_fully' => 'Entièrement activé',
    'perf.state_default' => 'Configuration par défaut',
    'perf.state_custom' => 'Configuration personnalisée',
    'perf.state_disabled' => 'Désactivé',
    'perf.state_unknown' => 'Inconnu',
    'perf.current_state' => 'État actuel : {state}',
    'perf.readonly_note' => '(Mode lecture seule - aucun privilège de modification)',
    'perf.keys_hint' => 'Touche "[" Activer Performance Schema complet   Touche "]" Désactiver   Touche "." Rétablir les valeurs par défaut',
    'perf.default_instruments' => 'Instruments par défaut : stage/%, statement/%, wait/%',
    'perf.default_consumers' => 'Consommateurs par défaut : events_statements_history, events_waits_history, etc.',
    'perf.none_instruments' => '(aucun instrument disponible)',
    'perf.none_consumers' => '(aucun consommateur disponible)',
    'perf.none_actors' => '(aucun acteur configuré)',
    'perf.none_objects' => '(aucune règle d’objet configurée)',
    'perf.none_threads' => '(aucun thread disponible)',
    'perf.total_instruments_one' => 'Total : {count} instrument',
    'perf.total_instruments_other' => 'Total : {count} instruments',
    'perf.total_consumers_one' => 'Total : {count} consommateur',
    'perf.total_consumers_other' => 'Total : {count} consommateurs',
    'perf.total_actors_one' => 'Total : {count} acteur',
    'perf.total_actors_other' => 'Total : {count} acteurs',
    'perf.total_objects_one' => 'Total : {count} règle d’objet',
    'perf.total_objects_other' => 'Total : {count} règles d’objet',
    'perf.total_threads_one' => 'Total : {count} thread',
    'perf.total_threads_other' => 'Total : {count} threads',
    'perf.col_thread_id' => 'ID du thread',
    'perf.col_name' => 'Nom',
    'perf.col_type' => 'Type',
    'perf.col_user' => 'Utilisateur',
    'perf.timer_options' => 'Options du minuteur',
    'perf.none_timers' => '(aucun minuteur disponible - lecture seule)',
    'perf.col_timer_name' => 'Nom du minuteur',
    'perf.col_implementation' => 'Implémentation',
    'perf.col_scale_factor' => 'Facteur d’échelle',
    'perf.timer_readonly_note' => 'La configuration du minuteur est en lecture seule (déterminée par la version du serveur)',
    'perf.footer_nav' => '[j/k] naviguer  [Space] basculer',
    'perf.footer_actions' => '  [c] préparer la validation ([y] exécuter)  [r] annuler',
    'perf.footer_back' => '  [q] retour',
    'perf.pending_one' => 'En attente : {count} modification',
    'perf.pending_other' => 'En attente : {count} modifications',
    'cli.err_not_tty' => 'ce lanceur pilote un terminal interactif et refuse d’émettre de l’ANSI vers un tube (sortie 2) — exécutez-le dans un pty (p. ex. script -qec \'candy-sql app.sqlite\' /dev/null) ou effectuez un rendu sans interface depuis le code de la bibliothèque (ResultTable::renderPlain()).',
    'cli.history_disabled' => 'enregistrement de l’historique DÉSACTIVÉ ({path}) : {error}',
    'cli.tls_sync' => 'ssl-mode \'{mode}\' exige un TLS vérifié — le transport d’administration ReactPHP ne peut pas l’honorer ; l’actualisation en direct de l’administration est donc DÉSACTIVÉE et les requêtes/chargements de tables s’exécutent de façon synchrone sur la connexion TLS.',
    'cli.no_connection_selected' => 'aucune connexion sélectionnée — indiquez un chemin, un DSN ou --connect=<name>',
    'cli.usage_line' => 'UTILISATION : candy-sql [OPTIONS] [path-or-dsn]',
    'cli.usage_help_line' => '       candy-sql --help   # pour les informations d’utilisation complètes',
    'cli.tip_saved_connections' => '       Astuce : enregistrez des connexions nommées dans {path} et lancez avec --connect=<name>.',
    'help.summary' => 'candy-sql - Client SQL pour terminal compatible SQLite, MySQL et PostgreSQL',
    'help.usage' => 'UTILISATION
  candy-sql [OPTIONS] [path-or-dsn]',
    'help.arguments' => 'ARGUMENTS
  path-or-dsn
    Chemin du fichier de base SQLite, p. ex. : app.sqlite
    Ou une chaîne DSN, p. ex. :  mysql://user:pass@localhost:3306/dbname

  Sans aucun argument : dans un terminal interactif disposant de
  connexions enregistrées, un sélecteur les propose ; sinon une courte
  ligne d\'utilisation est affichée et le processus se termine avec le
  statut 2 (appel incorrect) — lancez --help pour cet écran complet.',
    'help.options' => 'OPTIONS
  --help, -h
    Afficher cet écran d\'aide.

  --version, -V
    Afficher le numéro de version.

  --connect=<name>
    Se connecter à l\'entrée nommée du fichier des connexions enregistrées
    ($XDG_CONFIG_HOME/candy-sql/connections.json, par défaut
    $HOME/.config/candy-sql/connections.json). Ne peut pas être combiné
    avec des arguments de connexion explicites. Les mots de passe ne sont
    jamais stockés sur disque : une entrée désigne son secret via
    "pass-env" et la variable est lue au moment de la connexion.
    Voir CONNEXIONS ENREGISTRÉES ci-dessous.',
    'help.option_dsn' => '  --dsn=<dsn>
    Chaîne de connexion DSN complète.
    Format : <driver>://<user>:<pass>@<host>:<port>/<dbname>[?ssl-mode=<mode>]
    Exemples :
      mysql://root:secret@localhost:3306/mydb?ssl-mode=require
      pgsql://postgres:pass@db.example.com:5432/production
      sqlite:///var/data/app.sqlite
      sqlite://:memory:',
    'help.option_params' => '  --driver=<driver>
  --db=<dbname>
  --host=<host>
  --port=<port>
  --user=<user>
  --pass=<pass>
  --ssl-mode=<mode>
    Paramètres de connexion individuels (tous sauf --driver et --db sont facultatifs).
    --driver doit valoir : sqlite, mysql ou pgsql
    --ssl-mode vaut "prefer" par défaut pour MySQL. "require" et "verify_*"
    imposent TLS avec vérification du certificat du serveur ; la confiance
    dans l\'AC doit être configurée côté serveur ou via my.cnf (voir README).
    Dans ces modes vérifiés, le transport ReactPHP, capable de texte clair,
    est refusé — les requêtes s\'exécutent de façon synchrone sur la connexion
    TLS et l\'actualisation en direct de l\'administration est désactivée
    (un avis au démarrage et la ligne d\'état de l\'application le signalent).
    Préférez CANDY_SQL_PASS à --pass= pour que le mot de passe n\'apparaisse
    pas dans la ligne de commande du processus (visible avec ps).',
    'help.examples' => 'EXEMPLES
  # SQLite (par défaut — chemin simple ou DSN)
  candy-sql app.sqlite
  candy-sql sqlite:///var/data/app.sqlite
  candy-sql sqlite://:memory:

  # MySQL via DSN
  candy-sql mysql://root:secret@localhost:3306/mydb
  candy-sql --dsn=mysql://root:secret@localhost:3306/mydb

  # MySQL via des options individuelles
  CANDY_SQL_PASS=secret candy-sql --driver=mysql --host=localhost --port=3306 --user=root --db=mydb

  # PostgreSQL
  candy-sql pgsql://postgres:pass@db.example.com:5432/mydb
  candy-sql --driver=pgsql --host=db.example.com --port=5432 --user=postgres --pass=pass --db=mydb',
    'help.saved_intro' => 'CONNEXIONS ENREGISTRÉES
  Listez une fois les serveurs nommés, connectez-vous-y pour toujours :

    $HOME/.config/candy-sql/connections.json  (dossier 0700, fichier 0600)',
    'help.saved_fields' => '  Champs : driver (sqlite|mysql|pgsql), host, port, user, db, ssl-mode,
  pass-env. Tout autre champ est refusé, et un champ "pass" en clair
  est toujours refusé — faites plutôt pointer pass-env vers une variable.
  Un lancement sans argument dans un terminal interactif présente ces
  entrées sous forme de sélecteur ; --connect=<name> en ouvre une directement.',
    'help.editing' => 'ÉDITION
  Le volet Rows d\'un aperçu TABLE est une grille modifiable : h/l (ou ←/→)
  déplacent le curseur de cellule, et trois raccourcis modifient les données —
  chacun affiche l\'instruction exacte dans la ligne d\'état et n\'écrit rien
  tant que Entrée n\'a pas confirmé :

    e   modifier la cellule sous le curseur (Ctrl+N met NULL)
    o   insérer une ligne (Entrée parcourt les colonnes ; une saisie vide
        laisse la colonne à son DEFAULT, Ctrl+N stocke NULL)
    D   supprimer la ligne sous le curseur

  Les lignes sont adressées uniquement par leur PRIMARY KEY complète : une
  table sans clé primaire, une clé NULL/binaire, une cellule binaire et tout
  résultat de requête sont refusés avec une ligne d\'état explicite. Les
  valeurs sont des paramètres liés ; chaque écriture s\'exécute dans une
  transaction annulée sauf si exactement une ligne a été touchée (un UPDATE
  qui écrit la valeur déjà présente est signalé comme sans changement).
  Échap annule une ligne d\'édition ouverte.',
    'help.editing_readonly' => '  --read-only
    Désactive les raccourcis d\'édition pour la session. Cela protège d\'un
    faux pas ; cela ne filtre pas les instructions du volet Query — pour une
    garantie ferme, connectez-vous avec un utilisateur de base en lecture seule.',
    'help.history' => 'HISTORIQUE
  Par défaut, chaque instantané d\'interrogation d\'administration est
  enregistré dans $HOME/.candy-sql/history.db (dossier 0700 / fichier 0600)
  comme piste d\'audit hors ligne. Les pages Dashboard et Reports de
  l\'application ne lisent pas ce fichier — elles interrogent le serveur en direct.',
    'help.history_flags' => '  --no-history
    Désactive entièrement l\'enregistrement (rien n\'est écrit sur le disque).

  --history=<path>
    Stocke les instantanés dans <path> au lieu de l\'emplacement par défaut.',
    'help.keyboard' => 'RACCOURCIS CLAVIER (TUI)
  Tab          Faire circuler le focus entre les volets (Tables → Rows → Query → Admin)
  ↑ / ↓        Naviguer dans les lignes de la liste (ou j/k) — dans le volet Tables,
               le déplacement est local ; il ne charge jamais d\'aperçu
  /            (Volet Tables) ouvrir une ligne de filtre en direct sur les noms de
               tables ; les lettres l\'allongent, ↑/↓ déplacent le curseur, Entrée valide
               et charge, Retour arrière corrige, Échap abandonne et efface
  Enter        Charger les lignes de la table sélectionnée
  Space        Charger les lignes de la table sélectionnée (alias de Enter)
  PgDn / PgUp  (Volet Tables/Rows, sur un aperçu de table) paginer l\'aperçu par
               fenêtres de 100 lignes — le plafond de navigation est devenu une taille de page
  Ctrl+Enter   Exécuter la requête courante
  Ctrl+R       Exécuter la requête courante
  Ctrl+E       Exécuter la requête courante
  EXPLAIN …    (Éditeur Query, mot-clé initial) un EXPLAIN saisi passe par
               ExplainView : le volet Rows affiche l\'arbre du plan en couleurs,
               et non la grille plate du fournisseur — et tout modificateur ANALYZE
               est SUPPRIMÉ, l\'inspecteur n\'exécute jamais ce qu\'il inspecte
  e / o / D    (Volet Rows, aperçu de table) modifier la cellule / insérer une
               ligne / supprimer la ligne — voir ÉDITION ; h/l déplacent le curseur de cellule
  Ctrl+Space   Compléter au curseur (éditeur Query) : mots-clés SQL, noms de tables
               après FROM/JOIN/INTO/UPDATE et colonnes selon le contexte
               (WHERE/SELECT/ORDER BY, qualifiées `alias.` / `table.`, la liste
               INSERT INTO t (...)) d\'après le schéma chargé. Un seul candidat est
               complété, un préfixe commun avance, sinon la ligne d\'état liste les candidats
  Ctrl+F       Ajouter la requête courante à la liste des favoris (état de session
               uniquement — aucun volet ne la parcourt, et elle n\'est pas persistée)
  Ctrl+Shift+F Retirer la requête courante de la liste des favoris
  1-8          Aller à un volet d\'administration (uniquement quand le volet Admin a le focus)
  q            Quitter depuis les volets Tables/Rows ; revient à Tables depuis Admin
  x            (Tables/Rows, résultat en direct) exporter les lignes courantes vers un
               chemin CSV — refus d\'écraser armé jusqu\'à confirmation par Entrée
  i            (Tables/Rows) importer un fichier CSV dans une table nommée
  Ctrl+S       Exporter le résultat/aperçu en direct en CSV depuis n\'importe quel volet
  Esc          Quitter depuis les volets Tables/Rows ; ferme une boîte de dialogue Admin ouverte
  Backspace    Supprimer le caractère avant le curseur (éditeur Query)',
    'help.see_also' => 'VOIR AUSSI
  https://github.com/sugarcraft/candy-sql',
];

<?php

/**
 * French translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'impossible d\'ouvrir php://stderr',
    'logger.cannot_open_target'      => 'impossible d\'ouvrir la cible du journal : {target}',
    'logger.invalid_target'          => 'La cible du logger doit être un chemin, une ressource ou null',
    'bubbletea.bad_factory'          => 'La fabrique BubbleTea doit retourner un objet avec une méthode run() ; reçu : {got}',
    'middleware.cannot_open_stream'   => 'Impossible d\'ouvrir {target}',
    'middleware.stream_not_resource'  => '{target} doit être une ressource',
    'bubbletea.requires_host_sshd'    => 'Le middleware BubbleTea ne fonctionne que sous HostSshdTransport — InProcessTransport pompe des octets entre le stdio du superviseur et un master sugar-pty, donc monter un Program en ligne entre en collision avec la pompe. Passez soit Server::withTransport(new HostSshdTransport()) pour monter le Program sur le stdio du superviseur, soit migrez vers le middleware Spawn avec un script wrapper (voir la doc de la classe BubbleTea).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() exige une ressource stdin valide',
    'transport.bad_stdout'            => 'InProcessTransport runChild() exige une ressource stdout valide',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() exige une ressource stdout bloquante ; un flux non bloquant tronque silencieusement la sortie du pump',
    'spawn.no_transport'              => 'Le middleware Spawn exige un InProcessTransport — définissez Server::withTransport(new InProcessTransport()) ou utilisez BubbleTea sous HostSshd',
    'spawn.bad_factory_return'        => 'La fabrique Spawn doit retourner un tableau avec les clés cmd + env facultatif ; obtenu {got}',
    'spawn.bad_cmd'                   => 'Le cmd de la fabrique Spawn doit être une liste non vide de chaînes argv',
    'spawn.bad_env'                   => 'Le env de la fabrique Spawn doit être un tableau de valeurs de type chaîne',
    'transport.async_timeout'         => 'L\'opération asynchrone a expiré après {timeout} secondes',
    'keepalive.invalid_interval'      => 'L\'intervalle keepalive doit être d\'au moins 1 seconde',
    'ratelimit.exceeded'              => 'Limite de requêtes dépassée. Réessayez plus tard.',
    'ratelimit.unavailable_denying'   => 'Limitateur de débit indisponible, connexion refusée : {why}',
    'ratelimit.degraded_allowing'     => 'Limitateur de débit dégradé, connexion autorisée (fail-open) : {why}',
    'ratelimit.state_lost'            => 'Impossible d\'enregistrer l\'état du limitateur (cette mise à jour est perdue) : {why}',
    'auth.unauthorized'               => 'Non autorisé. ({reason})',
    'passwordauth.permission_denied'  => 'Permission refusée.',
    'certificateauth.required'        => 'Certificat requis mais aucun présenté.',
    'certificateauth.rejected'        => 'Certificat refusé.',
    'certificateauth.env_missing'     => 'Aucun certificat client dans l’environnement (recherché : {vars}) ; l’authentification par certificat n’a rien vérifié.',
    'keyboardinteractive.auth_failed' => 'Échec de l’authentification.',
    'keyboardinteractive.input_visible' => 'Ce terminal n\'est pas masqué : tout ce que vous tapez ici est affiché.',
    'channel.exec_refused'            => 'Requête Exec refusée : {program}',
    'channel.env_dropped' => 'Les variables d’environnement du pair ont dépassé le budget accepté et ont été ignorées.',
    'transport.pty_outside_loop' => 'pty() appelé en dehors de la boucle de pompage active',
    'transport.channel_outside_loop' => 'écriture du canal keepalive en dehors de la boucle de pompage active',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() ne peut pas armer un battement sur un transport dépourvu de la couture KeepaliveArming (HostSshdTransport en est un) ; configurez à la place ClientAliveInterval/ServerAliveInterval de sshd',
    'keyboardinteractive.bad_challenge' => 'Le défi {index} doit être une chaîne de prompt ou un tableau avec une clé "prompt" de type chaîne ; obtenu : {got}.',
    'auth.reject_user' => 'utilisateur non autorisé : {name}',
    'auth.reject_key' => 'clé non autorisée : {fingerprint}',
    'auth.reject_unpaired' => 'clé non associée à l’utilisateur demandé : {fingerprint} comme {name}',
    'auth.reject_validation' => 'échec de la validation de la clé : {fingerprint}',
    'auth.allowlist_unsupported' => 'La liste autorisée contient une entrée d’un type non pris en charge : {type} — ignorée, ne peut jamais correspondre',
    'authmethods.bad_list' => 'La liste AuthMethods dans Context doit être une liste de valeurs de type chaîne',
    'middleware.async_auth_failed' => 'échec d’authentification : {why}',
];

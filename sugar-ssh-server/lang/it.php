<?php

/**
 * Italian translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'impossibile aprire php://stderr',
    'logger.cannot_open_target'      => 'impossibile aprire la destinazione del log: {target}',
    'logger.invalid_target'          => 'La destinazione del logger deve essere un percorso, una risorsa o null',
    'bubbletea.bad_factory'          => 'La fabbrica BubbleTea deve restituire un oggetto con un metodo run(); ottenuto: {got}',
    'middleware.cannot_open_stream'   => 'cannot open {target}',
    'middleware.stream_not_resource'  => '{target} must be a resource',
    'bubbletea.requires_host_sshd'    => 'BubbleTea middleware only works under HostSshdTransport — InProcessTransport pumps bytes between supervisor stdio and a sugar-pty master, so mounting a Program inline collides with the pump. Either pass Server::withTransport(new HostSshdTransport()) to mount the Program on the supervisor stdio, or migrate to Spawn middleware with a wrapper script (see the BubbleTea class doc).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() requires a valid stdin resource',
    'transport.bad_stdout'            => 'InProcessTransport runChild() requires a valid stdout resource',
    'spawn.no_transport'              => 'Spawn middleware requires an InProcessTransport — set Server::withTransport(new InProcessTransport()) or use BubbleTea under HostSshd',
    'spawn.bad_factory_return'        => 'Spawn factory must return an array with cmd + optional env keys; got {got}',
    'spawn.bad_cmd'                   => 'Spawn factory cmd must be a non-empty list of argv strings',
    'transport.async_timeout'         => 'Async operation timed out after {timeout} seconds',
    'keepalive.invalid_interval'      => 'Keepalive interval must be at least 1 second',
    'ratelimit.exceeded'              => 'Limite di richieste superato. Riprova più tardi.',
    'ratelimit.unavailable_denying'   => 'Limitatore di frequenza non disponibile, connessione rifiutata: {why}',
    'ratelimit.degraded_allowing'     => 'Limitatore di frequenza degradato, connessione consentita (fail-open): {why}',
    'ratelimit.state_lost'            => 'Impossibile salvare lo stato del limitatore (questo aggiornamento è perduto): {why}',
    'auth.unauthorized'               => 'Non autorizzato. ({reason})',
    'passwordauth.permission_denied'  => 'Permesso negato.',
    'certificateauth.required'        => 'Certificato richiesto ma nessuno presentato.',
    'certificateauth.rejected'        => 'Certificato rifiutato.',
    'certificateauth.env_missing'     => 'Nessun certificato client nell’ambiente (ricercati: {vars}); l’autenticazione con certificato non ha verificato nulla.',
    'keyboardinteractive.auth_failed' => 'Autenticazione non riuscita.',
    'keyboardinteractive.input_visible' => 'Questo terminale non è disattivato: tutto ciò che digiti qui verrà visualizzato.',
    'channel.exec_refused'            => 'Exec request refused: {program}',
    'channel.env_dropped' => 'Le variabili d’ambiente del peer hanno superato il budget accettato e sono state scartate.',
    'transport.pty_outside_loop' => 'pty() chiamato fuori dal ciclo di pump attivo',
    'transport.channel_outside_loop' => 'scrittura sul canale keepalive fuori dal ciclo di pump attivo',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() non può armare un beat su un trasporto privo della cucitura KeepaliveArming (HostSshdTransport è uno); configurare invece ClientAliveInterval/ServerAliveInterval di sshd',
    'keyboardinteractive.bad_challenge' => 'La challenge {index} deve essere una stringa prompt o un array con una chiave "prompt" di tipo stringa; ottenuto: {got}.',
    'auth.reject_user' => 'utente non consentito: {name}',
    'auth.reject_key' => 'chiave non consentita: {fingerprint}',
    'auth.reject_unpaired' => 'chiave non abbinata all’utente richiesto: {fingerprint} come {name}',
    'auth.reject_validation' => 'convalida della chiave fallita: {fingerprint}',
    'auth.allowlist_unsupported' => 'L’allowlist contiene una voce di un tipo non supportato: {type} — saltata, non potrà mai corrispondere',
    'middleware.async_auth_failed' => 'autenticazione fallita: {why}',
];

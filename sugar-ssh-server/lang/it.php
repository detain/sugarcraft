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
    'middleware.cannot_open_stream'   => 'Impossibile aprire {target}',
    'middleware.stream_not_resource'  => '{target} deve essere una risorsa',
    'bubbletea.requires_host_sshd'    => 'Il middleware BubbleTea funziona solo sotto HostSshdTransport — InProcessTransport pompa byte tra lo stdio del supervisore e un master sugar-pty, quindi montare un Program in linea collide con la pompa. Passate Server::withTransport(new HostSshdTransport()) per montare il Program sullo stdio del supervisore, oppure migrate al middleware Spawn con uno script wrapper (vedere il doc della classe BubbleTea).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() richiede una risorsa stdin valida',
    'transport.bad_stdout'            => 'InProcessTransport runChild() richiede una risorsa stdout valida',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() richiede una risorsa stdout bloccante; un flusso non bloccante tronca silenziosamente gli output del pump',
    'spawn.no_transport'              => 'Il middleware Spawn richiede un InProcessTransport — impostare Server::withTransport(new InProcessTransport()) o usare BubbleTea sotto HostSshd',
    'spawn.bad_factory_return'        => 'La factory Spawn deve restituire un array con le chiavi cmd + env opzionale; ottenuto {got}',
    'spawn.bad_cmd'                   => 'Il cmd della factory Spawn deve essere un elenco non vuoto di stringhe argv',
    'spawn.bad_env'                   => 'Il env della factory Spawn deve essere un array di valori stringa',
    'transport.async_timeout'         => 'L\'operazione asincrona è scaduta dopo {timeout} secondi',
    'keepalive.invalid_interval'      => 'L\'intervallo keepalive deve essere almeno 1 secondo',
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
    'channel.exec_refused'            => 'Richiesta Exec rifiutata: {program}',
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
    'authmethods.bad_list' => 'L’elenco AuthMethods in Context deve essere un elenco di valori stringa',
    'middleware.async_auth_failed' => 'autenticazione fallita: {why}',
];

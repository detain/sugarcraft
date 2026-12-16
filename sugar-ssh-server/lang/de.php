<?php

/**
 * German translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'php://stderr konnte nicht geöffnet werden',
    'logger.cannot_open_target'      => 'Log-Ziel konnte nicht geöffnet werden: {target}',
    'logger.invalid_target'          => 'Logger-Ziel muss Pfad, Ressource oder null sein',
    'bubbletea.bad_factory'          => 'BubbleTea-Fabrik muss ein Objekt mit einer run()-Methode zurückgeben; erhalten: {got}',
    'middleware.cannot_open_stream'   => 'Kann {target} nicht öffnen',
    'middleware.stream_not_resource'  => '{target} muss eine Ressource sein',
    'bubbletea.requires_host_sshd'    => 'Das BubbleTea-Middleware funktioniert nur unter HostSshdTransport — InProcessTransport pumpt Bytes zwischen Supervisor-stdio und einem sugar-pty-Master, daher kollidiert das direkte Einhängen eines Program mit dem Pumpen. Übergeben Sie entweder Server::withTransport(new HostSshdTransport()), um das Programm am Supervisor-stdio einzuhängen, oder wechseln Sie zu Spawn-Middleware mit einem Wrapper-Skript (siehe die BubbleTea-Klassendoku).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() benötigt eine gültige stdin-Ressource',
    'transport.bad_stdout'            => 'InProcessTransport runChild() benötigt eine gültige stdout-Ressource',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() benötigt eine blockierende stdout-Ressource; ein nicht blockierender Stream kürzt die Pump-Ausgabe stillschweigend',
    'spawn.no_transport'              => 'Spawn-Middleware erfordert einen InProcessTransport — setzen Sie Server::withTransport(new InProcessTransport()) oder verwenden Sie BubbleTea unter HostSshd',
    'spawn.bad_factory_return'        => 'Die Spawn-Fabrik muss ein Array mit dem Schlüssel cmd plus optionalem env zurückgeben; erhalten {got}',
    'spawn.bad_cmd'                   => 'Der cmd-Wert der Spawn-Fabrik muss eine nicht leere Liste von argv-Zeichenketten sein',
    'spawn.bad_env'                   => 'Der env-Wert der Spawn-Fabrik muss ein Array von Zeichenketten sein',
    'transport.async_timeout'         => 'Asynchroner Vorgang nach {timeout} Sekunden abgelaufen',
    'keepalive.invalid_interval'      => 'Das Keepalive-Intervall muss mindestens 1 Sekunde betragen',
    'ratelimit.exceeded'              => 'Ratenlimit überschritten. Versuchen Sie es später erneut.',
    'ratelimit.unavailable_denying'   => 'Ratenbegrenzer nicht verfügbar, Verbindung wird abgelehnt: {why}',
    'ratelimit.degraded_allowing'     => 'Ratenbegrenzer degradiert, Verbindung wird zugelassen (fail-open): {why}',
    'ratelimit.state_lost'            => 'Zustand des Ratenbegrenzers konnte nicht gespeichert werden (diese Aktualisierung ist verloren): {why}',
    'auth.unauthorized'               => 'Nicht autorisiert. ({reason})',
    'passwordauth.permission_denied'  => 'Zugriff verweigert.',
    'certificateauth.required'        => 'Zertifikat erforderlich, aber keines vorgelegt.',
    'certificateauth.rejected'        => 'Zertifikat abgelehnt.',
    'certificateauth.env_missing'     => 'Kein Client-Zertifikat in der Umgebung (gesucht: {vars}); die Zertifikatsprüfung hat nichts kontrolliert.',
    'keyboardinteractive.auth_failed' => 'Authentifizierung fehlgeschlagen.',
    'keyboardinteractive.input_visible' => 'Dieses Terminal ist nicht stummgeschaltet: Alles, was Sie hier eingeben, wird zurückgegeben.',
    'channel.exec_refused'            => 'Exec-Anfrage abgelehnt: {program}',
    'channel.env_dropped' => 'Umgebungsvariablen vom Peer haben das akzeptierte Budget überschritten und wurden verworfen.',
    'transport.pty_outside_loop' => 'pty() wurde außerhalb einer aktiven Pump-Schleife aufgerufen',
    'transport.channel_outside_loop' => 'Keepalive-Kanal-Schreibvorgang außerhalb einer aktiven Pump-Schleife',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() kann auf einem Transport ohne KeepaliveArming-Naht keinen Beat scharf stellen (HostSshdTransport ist einer); konfigurieren Sie stattdessen ClientAliveInterval/ServerAliveInterval von sshd',
    'keyboardinteractive.bad_challenge' => 'Challenge {index} muss eine Prompt-Zeichenkette oder ein Array mit einem Zeichenketten-Schlüssel "prompt" sein; erhalten: {got}.',
    'auth.reject_user' => 'Benutzer nicht erlaubt: {name}',
    'auth.reject_key' => 'Schlüssel nicht erlaubt: {fingerprint}',
    'auth.reject_unpaired' => 'Schlüssel nicht dem angeforderten Benutzer zugeordnet: {fingerprint} als {name}',
    'auth.reject_validation' => 'Schlüsselüberprüfung fehlgeschlagen: {fingerprint}',
    'auth.allowlist_unsupported' => 'Die Allowlist enthält einen Eintrag eines nicht unterstützten Typs: {type} — übersprungen, kann nie übereinstimmen',
    'authmethods.bad_list' => 'Die AuthMethods-Liste im Context muss eine Liste von Zeichenkettenwerten sein',
    'middleware.async_auth_failed' => 'Authentifizierung fehlgeschlagen: {why}',
];

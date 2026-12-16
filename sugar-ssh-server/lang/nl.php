<?php

/**
 * Dutch translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'kan php://stderr niet openen',
    'logger.cannot_open_target'      => 'kan logbestemming niet openen: {target}',
    'logger.invalid_target'          => 'Loggerbestemming moet een pad, resource of null zijn',
    'bubbletea.bad_factory'          => 'BubbleTea-fabriek moet een object met run()-methode retourneren; gekregen: {got}',
    'middleware.cannot_open_stream'   => 'Kan {target} niet openen',
    'middleware.stream_not_resource'  => '{target} moet een bron zijn',
    'bubbletea.requires_host_sshd'    => 'De BubbleTea-middleware werkt alleen onder HostSshdTransport — InProcessTransport pompt bytes tussen de supervisor-stdio en een sugar-pty-master, dus een Program inline monteren botst met de pomp. Geef ofwel Server::withTransport(new HostSshdTransport()) om het Program op de supervisor-stdio te monteren, of migreer naar Spawn-middleware met een wrapper-script (zie de BubbleTea-klasse-doc).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() vereist een geldige stdin-bron',
    'transport.bad_stdout'            => 'InProcessTransport runChild() vereist een geldige stdout-bron',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() vereist een blokkerende stdout-bron; een niet-blokkerende stroom verkort de pump-uitvoer stilzwijgend',
    'spawn.no_transport'              => 'Spawn-middleware vereist een InProcessTransport — stel Server::withTransport(new InProcessTransport()) in of gebruik BubbleTea onder HostSshd',
    'spawn.bad_factory_return'        => 'De Spawn-factory moet een array met cmd + optionele env-sleutels teruggeven; gekregen {got}',
    'spawn.bad_cmd'                   => 'De cmd van de Spawn-factory moet een niet-lege lijst van argv-tekenreeksen zijn',
    'spawn.bad_env'                   => 'De env van de Spawn-factory moet een array van tekenreeksen zijn',
    'transport.async_timeout'         => 'Asynchrone bewerking time-out na {timeout} seconden',
    'keepalive.invalid_interval'      => 'Het keepalive-interval moet minimaal 1 seconde zijn',
    'ratelimit.exceeded'              => 'Snelheidslimiet overschreden. Probeer het later opnieuw.',
    'ratelimit.unavailable_denying'   => 'Snelheidsbegrenzer niet beschikbaar, verbinding geweigerd: {why}',
    'ratelimit.degraded_allowing'     => 'Snelheidsbegrenzer gedegradeerd, verbinding toegestaan (fail-open): {why}',
    'ratelimit.state_lost'            => 'Kon de staat van de snelheidsbegrenzer niet opslaan (deze update gaat verloren): {why}',
    'auth.unauthorized'               => 'Niet geautoriseerd. ({reason})',
    'passwordauth.permission_denied'  => 'Toegang geweigerd.',
    'certificateauth.required'        => 'Certificaat vereist maar niet aangeboden.',
    'certificateauth.rejected'        => 'Certificaat geweigerd.',
    'certificateauth.env_missing'     => 'Geen cliëntcertificaat in de omgeving (gezocht: {vars}); certificaatauthenticatie heeft niets gecontroleerd.',
    'keyboardinteractive.auth_failed' => 'Verificatie mislukt.',
    'keyboardinteractive.input_visible' => 'Deze terminal is niet gedempt: alles wat u hier typt wordt teruggegeven.',
    'channel.exec_refused'            => 'Exec-verzoek geweigerd: {program}',
    'channel.env_dropped' => 'Omgevingsvariabelen van de peer overschreden het geaccepteerde budget en zijn verworpen.',
    'transport.pty_outside_loop' => 'pty() aangeroepen buiten een actieve pump-loop',
    'transport.channel_outside_loop' => 'schrijven naar keepalive-kanaal buiten een actieve pump-loop',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() kan geen beat wapenen op een transport zonder de KeepaliveArming-naad (HostSshdTransport is er een); configureer in plaats daarvan ClientAliveInterval/ServerAliveInterval van sshd',
    'keyboardinteractive.bad_challenge' => 'Challenge {index} moet een prompt-tekenreeks of een array met een tekenreeissleutel "prompt" zijn; gekregen: {got}.',
    'auth.reject_user' => 'gebruiker niet toegestaan: {name}',
    'auth.reject_key' => 'sleutel niet toegestaan: {fingerprint}',
    'auth.reject_unpaired' => 'sleutel niet gekoppeld aan de gevraagde gebruiker: {fingerprint} als {name}',
    'auth.reject_validation' => 'validatie van sleutel mislukt: {fingerprint}',
    'auth.allowlist_unsupported' => 'De toegestane lijst bevat een item van een niet-ondersteund type: {type} — overgeslagen, kan nooit overeenkomen',
    'authmethods.bad_list' => 'De AuthMethods-lijst in Context moet een lijst van tekenreeksen zijn',
    'middleware.async_auth_failed' => 'authenticatie mislukt: {why}',
];

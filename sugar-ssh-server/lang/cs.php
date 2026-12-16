<?php

/**
 * Czech translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'nelze otevřít php://stderr',
    'logger.cannot_open_target'      => 'nelze otevřít cíl logu: {target}',
    'logger.invalid_target'          => 'Cíl loggeru musí být cesta, prostředek nebo null',
    'bubbletea.bad_factory'          => 'BubbleTea factory musí vracet objekt s metodou run(); obdrženo: {got}',
    'middleware.cannot_open_stream'   => 'Nelze otevřít {target}',
    'middleware.stream_not_resource'  => '{target} musí být zdroj',
    'bubbletea.requires_host_sshd'    => 'Middleware BubbleTea funguje pouze pod HostSshdTransport — InProcessTransport pumpuje bajty mezi stdio supervizora a master sugar-pty, takže nasazení Program napřímo koliduje s pumpou. Buď předejte Server::withTransport(new HostSshdTransport()) pro nasazení Program na stdio supervizora, nebo přejděte na middleware Spawn se skriptem wrapper (viz dokumentace třídy BubbleTea).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() vyžaduje platný zdroj stdin',
    'transport.bad_stdout'            => 'InProcessTransport runChild() vyžaduje platný zdroj stdout',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() vyžaduje blokující zdroj stdout; neblokující tok tichě zkracuje výstup pump',
    'spawn.no_transport'              => 'Middleware Spawn vyžaduje InProcessTransport — nastavte Server::withTransport(new InProcessTransport()) nebo použijte BubbleTea pod HostSshd',
    'spawn.bad_factory_return'        => 'Factory Spawn musí vrátit pole s klíči cmd + volitelným env; získáno {got}',
    'spawn.bad_cmd'                   => 'cmd factory Spawn musí být neprázdný seznam argv řetězců',
    'spawn.bad_env'                   => 'env factory Spawn musí být pole řetězcových hodnot',
    'transport.async_timeout'         => 'Asynchronní operace po {timeout} sekundách vypršela',
    'keepalive.invalid_interval'      => 'Interval keepalive musí být alespoň 1 sekunda',
    'ratelimit.exceeded'              => 'Překročen limit požadavků. Zkuste to znovu později.',
    'ratelimit.unavailable_denying'   => 'Omezovačí požadavků není dostupný, spojení je odmítnuto: {why}',
    'ratelimit.degraded_allowing'     => 'Omezovačí požadavků je degradováno, spojení je povoleno (fail-open): {why}',
    'ratelimit.state_lost'            => 'Stav omezovačí požadavků se nepodařilo uložit (tato změna je ztracena): {why}',
    'auth.unauthorized'               => 'Neoprávněno. ({reason})',
    'passwordauth.permission_denied'  => 'Oprávnění zamítnuto.',
    'certificateauth.required'        => 'Vyžadován certifikát, ale nebyl předložen.',
    'certificateauth.rejected'        => 'Certifikát zamítnut.',
    'certificateauth.env_missing'     => 'V prostředí není žádný klientský certifikát (hledáno: {vars}); ověření certifikátem nic nezkontrolovalo.',
    'keyboardinteractive.auth_failed' => 'Ověření selhalo.',
    'keyboardinteractive.input_visible' => 'Tento terminál není ztišen: vše, co zde napíšete, se zobrazí zpět.',
    'channel.exec_refused'            => 'Požadavek Exec zamítnut: {program}',
    'channel.env_dropped' => 'Položky prostředí od protějšku překročily přijatý limit a byly zahozeny.',
    'transport.pty_outside_loop' => 'pty() zavoláno mimo aktivní pumpovací smyčku',
    'transport.channel_outside_loop' => 'zápis do keepalive kanálu mimo aktivní pumpovací smyčku',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() nemůže nastavit beat na transportu, který neobsahuje šev KeepaliveArming (HostSshdTransport je jeden); nastavte místo toho ClientAliveInterval/ServerAliveInterval sshd',
    'keyboardinteractive.bad_challenge' => 'Výzva {index} musí být řetězec promptu nebo pole s řetězcovým klíčem "prompt"; získáno: {got}.',
    'auth.reject_user' => 'uživatel není povolen: {name}',
    'auth.reject_key' => 'klíč není povolen: {fingerprint}',
    'auth.reject_unpaired' => 'klíč nenále¹í požadovanému uživateli: {fingerprint} jako {name}',
    'auth.reject_validation' => 'ověření klíče selhalo: {fingerprint}',
    'auth.allowlist_unsupported' => 'Seznam povolených obsahuje položku nepodporovaného typu: {type} — přeskočeno, nikdy se nemůže shodovat',
    'authmethods.bad_list' => 'Seznam AuthMethods v Context musí být seznam řetězcových hodnot',
    'middleware.async_auth_failed' => 'ověřené selhalo: {why}',
];

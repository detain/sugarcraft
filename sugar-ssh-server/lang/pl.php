<?php

/**
 * Polish translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'nie można otworzyć php://stderr',
    'logger.cannot_open_target'      => 'nie można otworzyć celu logowania: {target}',
    'logger.invalid_target'          => 'Cel loggera musi być ścieżką, zasobem lub null',
    'bubbletea.bad_factory'          => 'Fabryka BubbleTea musi zwracać obiekt z metodą run(); otrzymano: {got}',
    'middleware.cannot_open_stream'   => 'Nie można otworzyć {target}',
    'middleware.stream_not_resource'  => '{target} musi być zasobem',
    'bubbletea.requires_host_sshd'    => 'Oprogramowanie pośredniczące BubbleTea działa tylko pod HostSshdTransport — InProcessTransport pompuje bajty między stdio nadzorcy a masterem sugar-pty, więc montowanie Program w linii koliduje z pompą. Albo przekaż Server::withTransport(new HostSshdTransport()), aby zamontować Program na stdio nadzorcy, albo migruj do oprogramowania Spawn ze skryptem opakowującym (zob. dokumentację klasy BubbleTea).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() wymaga prawidłowego zasobu stdin',
    'transport.bad_stdout'            => 'InProcessTransport runChild() wymaga prawidłowego zasobu stdout',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() wymaga blokującego zasobu stdout; nieblokujący strumień po cichu ucina wyjście pump',
    'spawn.no_transport'              => 'Oprogramowanie pośredniczące Spawn wymaga InProcessTransport — ustaw Server::withTransport(new InProcessTransport()) lub użyj BubbleTea pod HostSshd',
    'spawn.bad_factory_return'        => 'Fabryka Spawn musi zwrócić tablicę z kluczami cmd + opcjonalnym env; otrzymano {got}',
    'spawn.bad_cmd'                   => 'cmd fabryki Spawn musi być niepustą listą ciągów argv',
    'spawn.bad_env'                   => 'env fabryki Spawn musi być tablicą wartości tekstowych',
    'transport.async_timeout'         => 'Operacja asynchronowa przekroczyła limit czasu po {timeout} sekundach',
    'keepalive.invalid_interval'      => 'Interwał keepalive musi wynosić co najmniej 1 sekundę',
    'ratelimit.exceeded'              => 'Przekroczono limit żądań. Spróbuj ponownie później.',
    'ratelimit.unavailable_denying'   => 'Ogranicznik żądań niedostępny, połączenie odrzucone: {why}',
    'ratelimit.degraded_allowing'     => 'Ogranicznik żądań w stanie degradacji, połączenie dozwolone (fail-open): {why}',
    'ratelimit.state_lost'            => 'Nie udało się zapisać stanu ogranicznika (ta aktualizacja jest utracona): {why}',
    'auth.unauthorized'               => 'Brak autoryzacji. ({reason})',
    'passwordauth.permission_denied'  => 'Odmowa dostępu.',
    'certificateauth.required'        => 'Wymagany certyfikat, ale nie został przedstawiony.',
    'certificateauth.rejected'        => 'Certyfikat odrzucony.',
    'certificateauth.env_missing'     => 'Brak certyfikatu klienta w środowisku (szukano: {vars}); uwierzytelnianie certyfikatem niczego nie zweryfikowało.',
    'keyboardinteractive.auth_failed' => 'Uwierzytelnianie nie powiodło się.',
    'keyboardinteractive.input_visible' => 'Ten terminal nie jest wyciszony: wszystko, co tutaj wpiszesz, zostanie wyświetlone.',
    'channel.exec_refused'            => 'Żądanie Exec odrzucone: {program}',
    'channel.env_dropped' => 'Zmienne środowiska od partnera przekroczyły akceptowany limit i zostały odrzucone.',
    'transport.pty_outside_loop' => 'pty() wywołane poza aktywną pętlą pompy',
    'transport.channel_outside_loop' => 'zapis do kanału keepalive poza aktywną pętlą pompy',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() nie może uzbroić taktu na transporcie bez szwu KeepaliveArming (HostSshdTransport nim jest); skonfiguruj zamiast tego ClientAliveInterval/ServerAliveInterval demona sshd',
    'keyboardinteractive.bad_challenge' => 'Wyzwanie {index} musi być ciągiem promptu lub tablicą z kluczem "prompt" typu string; otrzymano: {got}.',
    'auth.reject_user' => 'użytkownik niedozwolony: {name}',
    'auth.reject_key' => 'klucz niedozwolony: {fingerprint}',
    'auth.reject_unpaired' => 'klucz nie jest sparowany żadanym użytkownikiem: {fingerprint} jako {name}',
    'auth.reject_validation' => 'walidacja klucza nie powiodła się: {fingerprint}',
    'auth.allowlist_unsupported' => 'Lista dozwolona zawiera wpis nieobsługiwanego typu: {type} — pominięty, nigdy nie będzie pasować',
    'authmethods.bad_list' => 'Lista AuthMethods w Context musi być listą wartości tekstowych',
    'middleware.async_auth_failed' => 'uwierzytelnianie nie powiodło się: {why}',
];

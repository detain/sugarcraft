<?php

/**
 * Russian translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'невозможно открыть php://stderr',
    'logger.cannot_open_target'      => 'невозможно открыть цель лога: {target}',
    'logger.invalid_target'          => 'Цель логгера должна быть путём, ресурсом или null',
    'bubbletea.bad_factory'          => 'Фабрика BubbleTea должна возвращать объект с методом run(); получено: {got}',
    'middleware.cannot_open_stream'   => 'Не удалось открыть {target}',
    'middleware.stream_not_resource'  => '{target} должен быть ресурсом',
    'bubbletea.requires_host_sshd'    => 'Мост BubbleTea работает только под HostSshdTransport — InProcessTransport перекачивает байты между stdio супервизора и мастером sugar-pty, поэтому монтирование Program напрямую конфликтует с перекачкой. Либо передайте Server::withTransport(new HostSshdTransport()), чтобы смонтировать Program на stdio супервизора, либо перейдите на мост Spawn со скриптом-обёрткой (см. документацию класса BubbleTea).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() требует корректного ресурса stdin',
    'transport.bad_stdout'            => 'InProcessTransport runChild() требует корректного ресурса stdout',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() требует блокирующего ресурса stdout; неблокирующий поток молча обрезает вывод pump',
    'spawn.no_transport'              => 'Мост Spawn требует InProcessTransport — задайте Server::withTransport(new InProcessTransport()) или используйте BubbleTea под HostSshd',
    'spawn.bad_factory_return'        => 'Фабрика Spawn должна вернуть массив с ключами cmd + необязательным env; получено {got}',
    'spawn.bad_cmd'                   => 'cmd фабрики Spawn должен быть непустым списком строк argv',
    'spawn.bad_env'                   => 'env фабрики Spawn должен быть массивом строковых значений',
    'transport.async_timeout'         => 'Асинхронная операция завершилась по таймауту после {timeout} секунд',
    'keepalive.invalid_interval'      => 'Интервал keepalive должен быть не менее 1 секунды',
    'ratelimit.exceeded'              => 'Превышен лимит запросов. Повторите попытку позже.',
    'ratelimit.unavailable_denying'   => 'Ограничитель запросов недоступен, соединение отклонено: {why}',
    'ratelimit.degraded_allowing'     => 'Ограничитель запросов деградирован, соединение разрешено (fail-open): {why}',
    'ratelimit.state_lost'            => 'Не удалось сохранить состояние ограничителя (это обновление потеряно): {why}',
    'auth.unauthorized'               => 'Не авторизовано. ({reason})',
    'passwordauth.permission_denied'  => 'Доступ запрещён.',
    'certificateauth.required'        => 'Требуется сертификат, но он не был представлен.',
    'certificateauth.rejected'        => 'Сертификат отклонён.',
    'certificateauth.env_missing'     => 'В окружении нет сертификата клиента (искали: {vars}); аутентификация по сертификату ничего не проверила.',
    'keyboardinteractive.auth_failed' => 'Ошибка аутентификации.',
    'keyboardinteractive.input_visible' => 'Этот терминал не отключён: всё, что вы здесь наберёте, будет отображено.',
    'channel.exec_refused'            => 'Запрос Exec отклонён: {program}',
    'channel.env_dropped' => 'Переменные окружения от пира превысили допустимый лимит и были отброшены.',
    'transport.pty_outside_loop' => 'pty() вызван вне активного цикла накачки',
    'transport.channel_outside_loop' => 'запись в канал keepalive вне активного цикла накачки',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() не может вооружить сигнал на транспорте без шва KeepaliveArming (HostSshdTransport — такой); настройте вместо этого ClientAliveInterval/ServerAliveInterval в sshd',
    'keyboardinteractive.bad_challenge' => 'Вызов {index} должен быть строкой запроса или массивом со строковым ключом "prompt"; получено: {got}.',
    'auth.reject_user' => 'пользователь не разрешён: {name}',
    'auth.reject_key' => 'ключ не разрешён: {fingerprint}',
    'auth.reject_unpaired' => 'ключ не связан с запрошенным пользователем: {fingerprint} как {name}',
    'auth.reject_validation' => 'проверка ключа не удалась: {fingerprint}',
    'auth.allowlist_unsupported' => 'Список разрешённых содержит запись неподдерживаемого типа: {type} — пропущена, никогда не сможет совпасть',
    'authmethods.bad_list' => 'Список AuthMethods в Context должен быть списком строковых значений',
    'middleware.async_auth_failed' => 'ошибка аутентификации: {why}',
];

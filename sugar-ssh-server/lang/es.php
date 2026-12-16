<?php

/**
 * Spanish translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'no se puede abrir php://stderr',
    'logger.cannot_open_target'      => 'no se puede abrir el destino del log: {target}',
    'logger.invalid_target'          => 'El destino del logger debe ser ruta, recurso o null',
    'bubbletea.bad_factory'          => 'La fábrica de BubbleTea debe devolver un objeto con un método run(); obtenido: {got}',
    'middleware.cannot_open_stream'   => 'No se puede abrir {target}',
    'middleware.stream_not_resource'  => '{target} debe ser un recurso',
    'bubbletea.requires_host_sshd'    => 'El middleware BubbleTea solo funciona bajo HostSshdTransport — InProcessTransport bombea bytes entre el stdio del supervisor y un master sugar-pty, por lo que montar un Program en línea colisiona con el bombeo. O bien pase Server::withTransport(new HostSshdTransport()) para montar el Program en el stdio del supervisor, o migre a un middleware Spawn con un script envoltorio (consulte la documentación de la clase BubbleTea).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() requiere un recurso stdin válido',
    'transport.bad_stdout'            => 'InProcessTransport runChild() requiere un recurso stdout válido',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() requiere un recurso stdout bloqueante; un flujo no bloqueante trunca en silencio la salida del pump',
    'spawn.no_transport'              => 'El middleware Spawn requiere un InProcessTransport — configure Server::withTransport(new InProcessTransport()) o use BubbleTea bajo HostSshd',
    'spawn.bad_factory_return'        => 'La fábrica de Spawn debe devolver un array con las claves cmd + env opcional; se obtuvo {got}',
    'spawn.bad_cmd'                   => 'El cmd de la fábrica de Spawn debe ser una lista no vacía de cadenas argv',
    'spawn.bad_env'                   => 'El env de la fábrica de Spawn debe ser un array de valores de cadena',
    'transport.async_timeout'         => 'La operación asíncrona superó el tiempo de espera tras {timeout} segundos',
    'keepalive.invalid_interval'      => 'El intervalo de keepalive debe ser al menos 1 segundo',
    'ratelimit.exceeded'              => 'Límite de peticiones superado. Inténtelo de nuevo más tarde.',
    'ratelimit.unavailable_denying'   => 'Limitador de tasa no disponible, conexión denegada: {why}',
    'ratelimit.degraded_allowing'     => 'Limitador de tasa degradado, conexión permitida (fail-open): {why}',
    'ratelimit.state_lost'            => 'No se pudo guardar el estado del limitador (esta actualización se pierde): {why}',
    'auth.unauthorized'               => 'No autorizado. ({reason})',
    'passwordauth.permission_denied'  => 'Permiso denegado.',
    'certificateauth.required'        => 'Se requiere certificado pero no se presentó ninguno.',
    'certificateauth.rejected'        => 'Certificado rechazado.',
    'certificateauth.env_missing'     => 'No hay certificado de cliente en el entorno (buscado: {vars}); la autenticación por certificado no comprobó nada.',
    'keyboardinteractive.auth_failed' => 'Autenticación fallida.',
    'keyboardinteractive.input_visible' => 'Esta terminal no está silenciada: todo lo que escriba aquí se mostrará.',
    'channel.exec_refused'            => 'Solicitud Exec rechazada: {program}',
    'channel.env_dropped' => 'Las variables de entorno del par excedieron el presupuesto aceptado y se descartaron.',
    'transport.pty_outside_loop' => 'pty() llamado fuera del bucle activo de bombeo',
    'transport.channel_outside_loop' => 'escritura al canal de keepalive fuera del bucle activo de bombeo',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() no puede armar un ritmo en un transporte sin la costura KeepaliveArming (HostSshdTransport es uno); configure en su lugar ClientAliveInterval/ServerAliveInterval de sshd',
    'keyboardinteractive.bad_challenge' => 'El desafío {index} debe ser una cadena de prompt o un array con una clave "prompt" de tipo cadena; se obtuvo: {got}.',
    'auth.reject_user' => 'usuario no permitido: {name}',
    'auth.reject_key' => 'clave no permitida: {fingerprint}',
    'auth.reject_unpaired' => 'la clave no está asociada al usuario solicitado: {fingerprint} como {name}',
    'auth.reject_validation' => 'falló la validación de la clave: {fingerprint}',
    'auth.allowlist_unsupported' => 'La lista permitida contiene una entrada de un tipo no admitido: {type} — omitida, nunca podrá coincidir',
    'authmethods.bad_list' => 'La lista de AuthMethods en Context debe ser una lista de valores de cadena',
    'middleware.async_auth_failed' => 'autenticación fallida: {why}',
];

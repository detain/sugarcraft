<?php

/**
 * Brazilian Portuguese translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'não é possível abrir php://stderr',
    'logger.cannot_open_target'      => 'não é possível abrir o destino do log: {target}',
    'logger.invalid_target'          => 'O destino do logger deve ser um caminho, recurso ou null',
    'bubbletea.bad_factory'          => 'A fábrica de BubbleTea deve retornar um objeto com um método run(); obtido: {got}',
    'middleware.cannot_open_stream'   => 'Não foi possível abrir {target}',
    'middleware.stream_not_resource'  => '{target} precisa ser um recurso',
    'bubbletea.requires_host_sshd'    => 'O middleware BubbleTea só funciona sob HostSshdTransport — InProcessTransport movimenta bytes entre o stdio do supervisor e um master sugar-pty, então montar um Program em linha colide com o bombeamento. Passe Server::withTransport(new HostSshdTransport()) para montar o Program no stdio do supervisor, ou migre para o middleware Spawn com um script invólucro (veja a documentação da classe BubbleTea).',
    'transport.bad_stdin'             => 'InProcessTransport runChild() precisa de um recurso stdin válido',
    'transport.bad_stdout'            => 'InProcessTransport runChild() precisa de um recurso stdout válido',
    'transport.nonblocking_stdout' => 'InProcessTransport runChild() precisa de um recurso stdout bloqueante; um fluxo não bloqueante trunca silenciosamente a saída do pump',
    'spawn.no_transport'              => 'O middleware Spawn precisa de um InProcessTransport — configure Server::withTransport(new InProcessTransport()) ou use BubbleTea sob HostSshd',
    'spawn.bad_factory_return'        => 'A fábrica do Spawn precisa retornar um array com as chaves cmd + env opcional; obtido {got}',
    'spawn.bad_cmd'                   => 'O cmd da fábrica do Spawn deve ser uma lista não vazia de strings argv',
    'spawn.bad_env'                   => 'O env da fábrica do Spawn deve ser um array de valores de string',
    'transport.async_timeout'         => 'Operação assíncrona expirou depois de {timeout} segundos',
    'keepalive.invalid_interval'      => 'O intervalo de keepalive deve ser de no mínimo 1 segundo',
    'ratelimit.exceeded'              => 'Limite de requisições excedido. Tente novamente mais tarde.',
    'ratelimit.unavailable_denying'   => 'Limitador de taxa indisponível, conexão recusada: {why}',
    'ratelimit.degraded_allowing'     => 'Limitador de taxa degradado, conexão permitida (falha aberta): {why}',
    'ratelimit.state_lost'            => 'Não foi possível salvar o estado do limitador (esta atualização será perdida): {why}',
    'auth.unauthorized'               => 'Não autorizado. ({reason})',
    'passwordauth.permission_denied'  => 'Permissão negada.',
    'certificateauth.required'        => 'Certificado necessário, mas nenhum apresentado.',
    'certificateauth.rejected'        => 'Certificado rejeitado.',
    'certificateauth.env_missing'     => 'Nenhum certificado de cliente no ambiente (procurado: {vars}); a autenticação por certificado não verificou nada.',
    'keyboardinteractive.auth_failed' => 'Falha na autenticação.',
    'keyboardinteractive.input_visible' => 'Este terminal não está silenciado: tudo o que você digitar aqui será exibido.',
    'channel.exec_refused'            => 'Solicitação Exec recusada: {program}',
    'channel.env_dropped' => 'As variáveis de ambiente do par excederam o orçamento aceito e foram descartadas.',
    'transport.pty_outside_loop' => 'pty() chamado fora do ciclo de bombeamento ativo',
    'transport.channel_outside_loop' => 'escrita no canal de keepalive fora do ciclo de bombeamento ativo',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() não pode armar um pulso em um transporte sem a costura KeepaliveArming (HostSshdTransport é um); configure em vez disso ClientAliveInterval/ServerAliveInterval do sshd',
    'keyboardinteractive.bad_challenge' => 'O desafio {index} deve ser uma string de prompt ou um array com uma chave "prompt" de string; obtido: {got}.',
    'auth.reject_user' => 'usuário não permitido: {name}',
    'auth.reject_key' => 'chave não permitida: {fingerprint}',
    'auth.reject_unpaired' => 'chave não associada ao usuário solicitado: {fingerprint} como {name}',
    'auth.reject_validation' => 'falha na validação da chave: {fingerprint}',
    'auth.allowlist_unsupported' => 'A lista permitida contém uma entrada de um tipo não suportado: {type} — ignorada, nunca poderá corresponder',
    'authmethods.bad_list' => 'A lista do AuthMethods no Context deve ser uma lista de valores de string',
    'middleware.async_auth_failed' => 'autenticação falhou: {why}',
];

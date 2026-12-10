<?php

/**
 * Portuguese translations for candy-git-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'user.invalid_ssh_key'     => 'Formato de chave SSH pública inválido',
    'repo.create_dir_failed'   => 'Falha ao criar o diretório do repositório: {path}',
    'repo.git_init_failed'     => 'git init falhou: {output}',
    'repo.visibility_marker_unwritable' => 'Falha ao gravar marcador de visibilidade: {file}',
    'config.not_found'         => 'Ficheiro de configuração não encontrado: {path}',
    'config.read_failed'       => 'Falha ao ler a configuração: {path}',
    'ssh.user_cannot_create'   => 'O utilizador {viewer} não pode criar repositórios',
    'ssh.invalid_repo_name'    => 'Nome de repositório inválido: {name}',

    // bin/candy-git-server — banner + status output
    'cli.banner'               => 'CandyGitServer v{version}',
    'cli.repos_header'         => 'Repositórios:',
    'cli.repo_listing_plain'   => '  {name}',
    'cli.repo_listing_public'  => '  {name} (público)',

    // bin/candy-git-server — init
    'cli.already_initialized'  => 'Já inicializado: {path}',
    'cli.initializing'         => 'A inicializar o diretório de dados do CandyGitServer: {path}',
    'cli.done'                 => 'Concluído.',
    'cli.next_steps'           => 'Próximos passos:',
    'cli.next_step_1' => '  1. Criar o primeiro admin: candy-git-server init {path} --admin <name> --admin-password-stdin',

    'cli.next_step_2'          => '  2. Crie um repositório: candy-git-server repo create <nome> {path} (adicione --public para publicá-lo para leitura anônima)',

    'cli.next_step_3'          => '  3. Atenda via smart HTTP: candy-git-server serve --http --repo-root {path}/repositories',
    // bin/candy-git-server — user
    'cli.usage_user_root'      => 'Uso: candy-git-server user add|key|list|token|remove|deactivate',
    'cli.usage_user_add'       => 'Uso: candy-git-server user add <username> [data-path] [--password <pw>|-] [--admin|--read]',
    'cli.usage_user_token' => 'Usage: candy-git-server user token <username> [ttl-seconds] [data-path] emitir uma assinatura de token de proxy HTTP',
'cli.usage_user_key'       => 'Uso: candy-git-server user key <username> [key-file]',    'cli.usage_user_remove' => 'Uso: candy-git-server user remove <username> [data-path]',
    'cli.usage_user_deactivate' => 'Uso: candy-git-server user deactivate <username> [data-path]',
    'cli.user_removed' => "Usuário '{username}' removido de {path}",
    'cli.user_deactivated' => "Usuário '{username}' desativado (ativo: {active})",
    'cli.user_already_deactivated_note' => "O usuário '{username}' já estava inativo; nada mudou além de republicar a linha.",
    'cli.user_created'         => "Utilizador '{username}' criado (admin: {admin})",
    // S21: least-privilege `user add` flags (finding 036).
    'cli.user_add_flags_conflict' => '--admin e --read são mutuamente exclusivos.',
    'cli.user_password_stored' => 'Senha armazenada como hash.',
    'cli.user_add_no_password' => 'aviso: \'{username}\' ainda não tem senha nem chave SSH; o push HTTP e o SSH recusá-lo-ão até que \'user key\' ou uma --password exista',
    'cli.user_key_hint'        => "Use 'candy-git-server user key {username} <key-file|->' para adicionar uma chave SSH pública.",
    'cli.user_key_read_failed' => 'Falha ao ler a chave de: {file}',
    'cli.user_key_added'       => "Chave adicionada para o utilizador '{username}'",
    'cli.user_keys_header'     => 'Chaves autorizadas:',
    'cli.user_key_entry'       => '  {prefix}...',
    'cli.user_list_empty'      => "Utilizadores:\n  (Nenhum utilizador registado. Use 'candy-git-server user add <username>')",
    'cli.user_list_header' => "Utilizadores ({path}):",

    // bin/candy-git-server — repo
    'cli.usage_repo_root'      => 'Uso: candy-git-server repo list|create|info|collaborator|mirror|push-access',
    'cli.usage_repo_create'    => 'Uso: candy-git-server repo create <name>',
'cli.usage_repo_info'      => 'Uso: candy-git-server repo info <name>',
    'cli.usage_repo_collaborator' => 'Uso: candy-git-server repo collaborator <name> add|remove <user> [data-path]',
    'cli.usage_repo_mirror' => 'Uso: candy-git-server repo mirror <name> <url>|--clear [data-path]',
    'cli.usage_repo_push_access' => 'Uso: candy-git-server repo push-access <name> allow|deny [data-path]',
    'cli.repo_info_plane' => 'Colaboradores:{collaborators}
Espelho:      {mirror}
Destaque:   {highlight}
Última tentativa de espelho: {mirror_last_try}',
    'cli.repo_collaborator_added' => "Repositório '{name}': colaborador '{user}' adicionado (estado atual: {plane})",
    'cli.repo_collaborator_removed' => "Repositório '{name}': colaborador '{user}' removido (estado atual: {plane})",
    'cli.repo_mirror_set' => "Repositório '{name}': espelhando o upstream {url} (no próximo tick)",
    'cli.repo_mirror_cleared' => "Repositório '{name}': espelho do upstream limpo",
    'cli.repo_mirror_refused' => 'Espelho do upstream recusado: {why}',
    'cli.repo_push_access_set' => "Repositório '{name}': push sem acesso de escrita agora é {value}",
    'cli.no_repos'             => 'Ainda não há repositórios.',
    'cli.repo_listing_none'    => '  (ainda sem repositórios)',
    'cli.repo_invalid_name'    => 'Nome de repositório inválido: {name} (use apenas alfanumérico, ponto, sublinhado, hífen, não deve começar com ponto ou hífen)',
    'cli.repo_created'         => "Repositório '{name}' criado em {path}",
    'cli.repo_exists' => "O repositório '{name}' já existe em {path}",
    'cli.repo_not_found'       => 'Repositório não encontrado: {name}',
    'cli.repo_info'            => "Nome:         {name}\nDescrição:  {description}\nPúblico:       {is_public}\nPrivado:      {is_private}\nPermitir push:   {allow_push}\nCaminho:         {path}\nBranches:     {branches}\nTags:         {tags}",
    'cli.bool_yes'             => 'sim',
    'cli.bool_no'              => 'não',
    'cli.none_value'           => '(nenhum)',

    // bin/candy-git-server — help / unknown
    'cli.unknown_command'      => "Comando desconhecido: {cmd}\n  Execute 'candy-git-server help' para obter ajuda.",
    'cli.help' => "CandyGitServer — servidor Git auto-hospedável\n\nUtilização:\n  candy-git-server <comando> [opções]\n\nComandos:\n  serve --http --repo-root DIR [--http-port N] [--http-host H] [--config F]          Servir repositórios por HTTP inteligente\n  serve --ssh [--config F]                                                           Servir repositórios via Git-SSH (ForceCommand do sshd do anfitrião)\n  init [data-path] [--admin NAME [--admin-password-stdin | --key-file F]] [--force]  Inicializar um diretório de dados (cria opcionalmente o primeiro admin)\n  user add <username> [data-path] [--password [-]] [--admin|--read]                  Criar um utilizador (privilégio mínimo exceto com --admin)\n  user key <username> <file>                                                         Adicionar uma chave pública SSH (- lê STDIN)\n  user list                                                                          Listar utilizadores\n  user token <username> [ttl]                                                        Emitir uma assinatura de token de proxy HTTP\n  user remove <username> [data-path]                                                 Remover um utilizador\n  user deactivate <username> [data-path]                                             Desativar um utilizador\n  repo list [data-path]                                                              Listar repositórios\n  repo create <name> [data-path]                                                     Criar um repositório\n  repo info <name> [data-path]                                                       Mostrar informações do repositório\n  repo collaborator <name> add|remove <user>                                         Gerir colaboradores do repositório\n  repo mirror <name> <url>|--clear                                                   Definir ou limpar o upstream do espelho\n  repo push-access <name> allow|deny                                                 Permitir ou negar push sem permissão de escrita\n  help, --help, -h                                                                   Mostrar esta ajuda\n  version, --version, -v                                                             Mostrar a versão\n\nAmbiente:\n  CANDY_GIT_SERVER_DATA_PATH        Diretório de dados (predefinição: /tmp/candy-git-server)\n  CANDY_GIT_SERVER_LANG             Catálogo de tradução (predefinição: en)\n  CANDY_GIT_SERVER_BOOTSTRAP_ADMIN  Nome do primeiro admin, respeitado apenas pelo init\n\nExemplos:\n  candy-git-server init ~/candy-git-server-data --admin alice --admin-password-stdin\n  candy-git-server serve --http --repo-root ~/candy-git-server-data/repositories\n  candy-git-server repo create my-project\n  candy-git-server user key alice ~/.ssh/id_ed25519.pub",
    'user.ssh_key_too_short' => 'blob de chave pública SSH curto demais para {type}: {len} < {min} caracteres base64',
    'config.parse_failed'   => 'Configuração YAML inválida: {error}',
    'config.invalid_user_trust_mode' => 'http.user_trust_mode "{mode}" inválido: esperado off, proxy ou token',
    'config.tls_not_supported' => 'http.tls_key_path/tls_cert_path estão definidos, mas nenhum listener HTTPS está conectado ainda; defini-los NÃO ativa TLS. Remova-os até o TLS ser suportado.',
    'jobs.invalid_schedule' => 'Agendamento de tarefa inválido "{schedule}": {reason}',
    'cli.option_needs_value' => 'a opção {option} exige um valor',
    'cli.serve_http_needs_repo_root' => 'serve --http exige --repo-root DIR (o diretório cujos subdiretórios são atendidos)',
    'cli.serve_repo_root_not_dir' => '--repo-root não é um diretório: {path}',
    'cli.serve_http_port_range' => '--http-port fora de faixa: {port}',
    'cli.serve_http_port_not_a_number' => 'serve --http: --http-port deve ser um número, recebido: {port}',
    'cli.serve_http_flag_unsupported' => 'A opção {flag} não é suportada por serve --http (o listener corre em primeiro plano; demonize com um supervisor).',
    'cli.serve_http_unknown_flag' => 'Opção desconhecida para serve --http: {flag}',
    'cli.serve_ssh_positional_unsupported' => 'serve --ssh não aceita um argumento posicional: {arg}',
    'cli.serve_ssh_unknown_flag' => 'Bandeira desconhecida para serve --ssh: {flag}',
    'cli.port_deprecated'      => 'Nota: --port está obsoleto; use --http-port (alias mantido por compatibilidade).',
    'cli.serve_http_banner' => 'listener smart-HTTP em {addr} ({repos} repositórios, {published} públicos, {users} contas; leitura anônima={anon}; o push também é atendido — recusas de hooks viajam in-band)',

// bin/candy-git-server — Step 17: remaining CLI refusals
    'cli.init_temp_open_failed' => 'init: não foi possível abrir a configuração temporária em {tmp}',
    'cli.init_publish_failed' => 'init: não foi possível publicar a configuração em {data}/config.yaml',
    'cli.warn_tmp_data_path' => 'aviso: o caminho de dados {path} está no diretório temporário do sistema; utilizadores locais podem enumerá-lo e limpadores de temp podem apagá-lo — defina CANDY_GIT_SERVER_DATA_PATH para implantações reais',
    'cli.init_foreign_owner' => 'init: recusa adotar {path} pertencente ao uid {uid}; execute como esse utilizador ou escolha um caminho de dados próprio',
    'cli.repo_root_unreadable' => 'serve: não é possível ler a raiz de repositórios {path}',
    'cli.token_no_config' => 'token: nenhuma configuração legível em {data}/config.yaml — execute init ou passe um caminho de dados',
    'cli.token_no_secret' => 'token: http.auth_secret não está configurado para este caminho de dados; defina-o na seção http: do config.yaml antes de emitir tokens',
    'cli.token_ttl_capped' => 'token: o TTL solicitado de {ttl}s excede o teto de {max}s configurado em {key}; reduza o TTL ou eleve essa chave no config.yaml',
    'cli.password_flag_empty' => '--password requer um valor não vazio',
    'cli.password_argv_exposed' => 'aviso: a senha passada na linha de comando fica visível em ps /proc/pid/cmdline durante o bcrypt; --password sem valor a lê do STDIN',
    'cli.username_invalid' => 'Nome de usuário inválido: \'{username}\' (letras, dígitos, ponto, sublinhado, hífen; não apenas pontos)',
    'cli.user_exists' => 'O usuário \'{username}\' já existe em {path}',
    'cli.user_not_found' => 'Nenhum usuário \'{username}\' em {path} — execute primeiro \'candy-git-server user add {username}\'.',
    'cli.init_admin_created' => 'Conta de administrador \'{username}\' criada.',
    'cli.init_admin_exists' => 'init: já existe uma conta de administrador em {path}; não será adicionada outra (--force substitui \'{username}\')',
    'cli.init_admin_needs_name' => 'init: --admin requer um nome de conta',
    'cli.init_key_invalid' => 'init: chave SSH inválida em {file}: {why}',
    'cli.serve_no_admin_hint' => 'nota: não existe nenhuma conta de administrador em {path}; crie a primeira com \'candy-git-server init {path} --admin <nome> --admin-password-stdin\'',
    'ssh.user_deactivated' => 'O utilizador {user} está desativado',
    'ssh.auth_failed' => 'Falha de autenticação para {user}',
    'ssh.unknown_command' => 'Comando desconhecido: {cmd}',
    'ssh.shell_not_served' => 'serve --ssh não serve shells interativos; o caminho TUI ainda não está construído (consulte o README, Lacunas conhecidas)',
    'ssh.repo_not_found' => 'Repositório não encontrado: {name}',
    'ssh.repo_created' => 'Novo repositório criado: {name}',
    'cli.serve_unwired' => '\'serve\' recusa-se a iniciar: os listeners ssh e git incorporados ainda não estão ligados, só \'serve --http\' e \'serve --ssh\' funcionam (consulte o README, Lacunas conhecidas)',
    'cli.user_persisted_to' => 'Guardado em {path}',
];

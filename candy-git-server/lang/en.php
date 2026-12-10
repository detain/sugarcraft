<?php

/**
 * English (default) translations for candy-git-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'user.invalid_ssh_key'     => 'Invalid SSH public key format',
    'user.ssh_key_too_short'   => 'SSH public key blob too short for {type}: {len} < {min} base64 chars',
    'repo.create_dir_failed'   => 'Failed to create repo directory: {path}',
    'repo.git_init_failed'     => 'git init failed: {output}',
    'repo.visibility_marker_unwritable' => 'Failed to write visibility marker: {file}',
    'config.not_found'         => 'Config file not found: {path}',
    'config.read_failed'       => 'Failed to read config: {path}',
    'config.parse_failed'      => 'Invalid YAML config: {error}',
    'config.invalid_user_trust_mode' => 'Invalid http.user_trust_mode "{mode}": expected off, proxy, or token',
    'config.tls_not_supported' => 'http.tls_key_path/tls_cert_path are set but no HTTPS listener is wired yet; setting them does NOT enable TLS. Remove them until TLS is supported.',
    'jobs.invalid_schedule'    => 'Invalid job schedule "{schedule}": {reason}',
    'ssh.user_cannot_create'   => 'User {viewer} cannot create repos',
    'ssh.invalid_repo_name'    => 'Invalid repo name: {name}',

    // bin/candy-git-server — banner + status output
    'cli.banner'               => 'CandyGitServer v{version}',
    'cli.repos_header'         => 'Repositories:',
    'cli.repo_listing_plain'   => '  {name}',
    'cli.repo_listing_public'  => '  {name} (public)',

    // bin/candy-git-server — init
    'cli.already_initialized'  => 'Already initialized: {path}',
    'cli.initializing'         => 'Initializing CandyGitServer data directory: {path}',
    'cli.done'                 => 'Done.',
    'cli.next_steps'           => 'Next steps:',
    'cli.next_step_1' => '  1. Create the first admin: candy-git-server init {path} --admin <name> --admin-password-stdin',

    'cli.next_step_2'          => '  2. Create a repository: candy-git-server repo create <name> {path} (add --public to publish it for anonymous read)',

    'cli.next_step_3'          => '  3. Serve over smart HTTP: candy-git-server serve --http --repo-root {path}/repositories',
    // bin/candy-git-server — user
    'cli.usage_user_root'      => 'Usage: candy-git-server user add|key|list|token|remove|deactivate',
    'cli.usage_user_add'       => 'Usage: candy-git-server user add <username> [data-path] [--password <pw>|-] [--admin|--read]',
    'cli.usage_user_token' => 'Usage: candy-git-server user token <username> [ttl-seconds] [data-path] mint an HTTP proxy token signature',
'cli.usage_user_key'       => 'Usage: candy-git-server user key <username> [key-file]',    'cli.usage_user_remove' => 'Usage: candy-git-server user remove <username> [data-path]',
    'cli.usage_user_deactivate' => 'Usage: candy-git-server user deactivate <username> [data-path]',
    'cli.user_removed' => "User '{username}' removed from {path}",
    'cli.user_deactivated' => "User '{username}' deactivated (active: {active})",
    'cli.user_already_deactivated_note' => "User '{username}' was already inactive; nothing changed beyond re-publishing the row.",
    'cli.user_created'         => "User '{username}' created (admin: {admin})",
    // S21: least-privilege `user add` flags (finding 036).
    'cli.user_add_flags_conflict' => '--admin and --read are mutually exclusive.',
    'cli.user_password_stored' => 'Password stored as a hash.',
    'cli.user_add_no_password' => 'warning: \'{username}\' has no password and no SSH key yet; HTTP push and SSH sessions will refuse it until \'user key\' or a --password lands',
    'cli.user_key_hint'        => "Use 'candy-git-server user key {username} <key-file|->' to add an SSH public key.",
    'cli.user_key_read_failed' => 'Failed to read key from: {file}',
    'cli.user_key_added'       => "Key added for user '{username}'",
    'cli.user_keys_header'     => 'Authorized keys:',
    'cli.user_key_entry'       => '  {prefix}...',
    'cli.user_list_empty'      => "Users:\n  (No users registered. Use 'candy-git-server user add <username>')",
    'cli.user_list_header' => "Users ({path}):",

    // bin/candy-git-server — repo
    'cli.usage_repo_root'      => 'Usage: candy-git-server repo list|create|info|collaborator|mirror|push-access',
    'cli.usage_repo_create'    => 'Usage: candy-git-server repo create <name>',
'cli.usage_repo_info'      => 'Usage: candy-git-server repo info <name>',
    'cli.usage_repo_collaborator' => 'Usage: candy-git-server repo collaborator <name> add|remove <user> [data-path]',
    'cli.usage_repo_mirror' => 'Usage: candy-git-server repo mirror <name> <url>|--clear [data-path]',
    'cli.usage_repo_push_access' => 'Usage: candy-git-server repo push-access <name> allow|deny [data-path]',
    'cli.repo_info_plane' => 'Collaborators:{collaborators}
Mirror:      {mirror}
Highlight:   {highlight}
Last mirror attempt: {mirror_last_try}',
    'cli.repo_collaborator_added' => "Repo '{name}': collaborator '{user}' added (plane now: {plane})",
    'cli.repo_collaborator_removed' => "Repo '{name}': collaborator '{user}' removed (plane now: {plane})",
    'cli.repo_mirror_set' => "Repo '{name}': mirroring upstream {url} (due on the next schedule tick)",
    'cli.repo_mirror_cleared' => "Repo '{name}': mirror upstream cleared",
    'cli.repo_mirror_refused' => 'Mirror upstream refused: {why}',
    'cli.repo_push_access_set' => "Repo '{name}': push-without-write-access is now {value}",
    'cli.no_repos'             => 'No repositories yet.',
    'cli.repo_listing_none'    => '  (no repositories yet)',
    'cli.repo_invalid_name'    => 'Invalid repo name: {name} (use only alphanumeric, dot, underscore, hyphen; must not start with a dot or hyphen)',
    'cli.repo_created'         => "Repository '{name}' created at {path}",
    'cli.repo_exists' => "Repository '{name}' already exists at {path}",
    'cli.repo_not_found'       => 'Repository not found: {name}',
    'cli.repo_info'            => "Name:         {name}\nDescription:  {description}\nPublic:       {is_public}\nPrivate:      {is_private}\nAllow push:   {allow_push}\nPath:         {path}\nBranches:     {branches}\nTags:         {tags}",
    'cli.bool_yes'             => 'yes',
    'cli.bool_no'              => 'no',
    'cli.none_value'           => '(none)',

    // bin/candy-git-server — help / unknown
    'cli.unknown_command'      => "Unknown command: {cmd}\n  Run 'candy-git-server help' for usage.",
    'cli.help' => "CandyGitServer — Self-hostable Git Server\n\nUsage:\n  candy-git-server <command> [options]\n\nCommands:\n  serve --http --repo-root DIR [--http-port N] [--http-host H] [--config F]          Serve repositories over smart HTTP\n  serve --ssh [--config F]                                                           Serve repositories over Git-over-SSH (host sshd ForceCommand)\n  init [data-path] [--admin NAME [--admin-password-stdin | --key-file F]] [--force]  Initialize a data directory (optionally create the first admin)\n  user add <username> [data-path] [--password [-]] [--admin|--read]                  Create a user (least privilege unless --admin)\n  user key <username> <file>                                                         Add an SSH public key (- reads STDIN)\n  user list                                                                          List users\n  user token <username> [ttl]                                                        Mint an HTTP proxy token signature\n  user remove <username> [data-path]                                                 Remove a user\n  user deactivate <username> [data-path]                                             Deactivate a user\n  repo list [data-path]                                                              List repositories\n  repo create <name> [data-path]                                                     Create a repository\n  repo info <name> [data-path]                                                       Show repository info\n  repo collaborator <name> add|remove <user>                                         Manage repository collaborators\n  repo mirror <name> <url>|--clear                                                   Set or clear the mirror upstream\n  repo push-access <name> allow|deny                                                 Allow or deny push without write access\n  help, --help, -h                                                                   Show this help\n  version, --version, -v                                                             Show version\n\nEnvironment:\n  CANDY_GIT_SERVER_DATA_PATH        Data directory (default: /tmp/candy-git-server)\n  CANDY_GIT_SERVER_LANG             Translation catalogue (default: en)\n  CANDY_GIT_SERVER_BOOTSTRAP_ADMIN  First admin name, honoured by init only\n\nExamples:\n  candy-git-server init ~/candy-git-server-data --admin alice --admin-password-stdin\n  candy-git-server serve --http --repo-root ~/candy-git-server-data/repositories\n  candy-git-server repo create my-project\n  candy-git-server user key alice ~/.ssh/id_ed25519.pub",
    'cli.option_needs_value' => 'Option {option} requires a value',
    'cli.serve_http_needs_repo_root' => 'serve --http requires --repo-root DIR (the directory whose subdirectories are served)',
    'cli.serve_repo_root_not_dir' => '--repo-root is not a directory: {path}',
    'cli.serve_http_port_range' => '--http-port out of range: {port}',
    'cli.serve_http_port_not_a_number' => 'serve --http: --http-port must be a number, got {port}',
    'cli.serve_http_flag_unsupported' => 'Flag {flag} is not supported by serve --http (the listener runs in the foreground; daemonize with a supervisor).',
    'cli.serve_http_unknown_flag' => 'Unknown flag for serve --http: {flag}',
    'cli.serve_ssh_positional_unsupported' => 'serve --ssh does not accept a positional argument: {arg}',
    'cli.serve_ssh_unknown_flag' => 'Unknown flag for serve --ssh: {flag}',
    'cli.port_deprecated'      => 'Note: --port is deprecated; use --http-port instead (alias held for compatibility).',
    'cli.serve_http_banner' => 'smart-HTTP listener on {addr} ({repos} repos, {published} published; {users} accounts; anonymous-read={anon}; push is served too — hook declines ride in-band)',

// bin/candy-git-server — Step 17: remaining CLI refusals
    'cli.init_temp_open_failed' => 'init: cannot open temp config at {tmp}',
    'cli.init_publish_failed' => 'init: cannot publish config at {data}/config.yaml',
    'cli.warn_tmp_data_path' => 'warning: data path {path} sits in the system temp directory; local users can enumerate it and tmp cleaners can delete it — set CANDY_GIT_SERVER_DATA_PATH for real deployments',
    'cli.init_foreign_owner' => 'init: refusing to adopt {path} owned by uid {uid}; run as that user or choose a data path you own',
    'cli.repo_root_unreadable' => 'serve: cannot read repository root {path}',
    'cli.token_no_config' => 'token: no readable config at {data}/config.yaml — run init or pass a data-path',
    'cli.token_no_secret' => 'token: http.auth_secret is not configured for this data path; set it under the http: section of config.yaml before minting tokens',
    'cli.token_ttl_capped' => 'token: requested TTL {ttl}s exceeds the ceiling {max}s configured under {key}; lower the TTL or raise that key in config.yaml',
    'cli.password_flag_empty' => '--password requires a non-empty value',
    'cli.password_argv_exposed' => 'warning: the password passed on the command line is visible in process listings (ps /proc/pid/cmdline) while bcrypt runs; --password with no value reads it from STDIN instead',
    'cli.username_invalid' => 'Invalid username: \'{username}\' (letters, digits, dot, underscore, hyphen; not all dots)',
    'cli.user_exists' => 'User \'{username}\' already exists in {path}',
    'cli.user_not_found' => 'No such user \'{username}\' in {path} — run \'candy-git-server user add {username}\' first.',
    'cli.init_admin_created' => 'Admin account \'{username}\' created.',
    'cli.init_admin_exists' => 'init: an admin account already exists in {path}; not adding another (--force replaces \'{username}\')',
    'cli.init_admin_needs_name' => 'init: --admin requires an account name',
    'cli.init_key_invalid' => 'init: invalid SSH key in {file}: {why}',
    'cli.serve_no_admin_hint' => 'note: no admin account exists in {path}; create the first one with \'candy-git-server init {path} --admin <name> --admin-password-stdin\'',
    'ssh.user_deactivated' => 'User {user} is deactivated',
    'ssh.auth_failed' => 'Authentication failed for {user}',
    'ssh.unknown_command' => 'Unknown command: {cmd}',
    'ssh.shell_not_served' => 'serve --ssh does not serve interactive shells; the TUI path is not built yet (see the README, Known gaps)',
    'ssh.repo_not_found' => 'Repository not found: {name}',
    'ssh.repo_created' => 'Created new repository: {name}',
    'cli.serve_unwired' => '\'serve\' refuses to start: the embedded ssh and git listeners are not wired yet; only \'serve --http\' and \'serve --ssh\' run (see the README, Known gaps)',
    'cli.user_persisted_to' => 'Persisted to {path}',
];

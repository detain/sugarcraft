<img src=".assets/icon.png" alt="candy-git-server" width="160" align="right">

> Formerly published as `sugarcraft/candy-serve` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Serve\` → `SugarCraft\GitServer\`. <!-- @rename-keep -->
> Env compatibility: `CANDY_SERVE_*` exports are still honored via `LegacyEnv` (deprecated, stderr-noticed). <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=candy-git-server)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=candy-git-server)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/candy-git-server?label=packagist)](https://packagist.org/packages/sugarcraft/candy-git-server)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# CandyGitServer

candy-git-server — a self-hostable Git server, for PHP 8.3+. The
smart-HTTP transport (clone, fetch, push, LFS) runs as a real service via
`serve --http`, and git-over-SSH is served by `serve --ssh`, a
`ForceCommand` dispatcher that rides the host sshd; the git-daemon transport
remains a library awaiting host wiring.

## Overview

This package is a PHP port of pieces of the charmbracelet/soft-serve Go
project. The domain classes are real and individually tested, and the
**smart-HTTP transport is a running service**: `serve --http` starts a
listener that real `git clone`, `git fetch`, and `git push` succeed
against, with LFS batch and object routes alongside — and the e2e suite
drives the launched `bin/candy-git-server` process itself over a live
socket (`tests/HttpSmartProtocol/BinServeLiveE2ETest.php`), covering
anonymous clone, authenticated push, fail-closed refusal, and graceful
SIGTERM shutdown. The SSH transport ships as `serve --ssh`: a
`ForceCommand` dispatcher that binds no socket and rides the host sshd's
already-authenticated connection. The default `serve` still refuses, and so
do `--daemon`/`--pid-file`:

```console
$ candy-git-server serve
candy-git-server: 'serve' refuses to start: the embedded ssh and git listeners are not wired yet; only 'serve --http' and 'serve --ssh' run (see the README, Known gaps)
$ echo $?
1
```

The bare command refuses loudly (non-zero exit, honest stderr) rather than
printing a startup banner while serving nothing — no embedded ssh or
git-daemon listener ships; the SSH path is the `serve --ssh` dispatcher,
which binds nothing and rides the host's sshd instead (SSH Access below).
On the live listener
push is served: authorization runs before a single ref byte or pack body
is touched, and hook declines ride back in-band in the report-status
stream. The live HTTP listener forks one worker per connection by default
(`http.worker_per_request`, on unless set false; needs `ext-pcntl`): each
worker serves its connection to completion and exits, so one wedged request
cannot delay its neighbours. Two S07-vocabulary integers size the pool:
`http.worker_max_workers` (default 64, bounds 1..1024) caps how many workers
run at once, and `http.worker_ceiling_seconds` (default 300, bounds 1..86400)
bounds each worker's life from BOTH sides — the worker's own alarm and the
pool's parent-side TERM→KILL escalation — so a wedged handler, even one
deaf to signals, is terminated, not tolerated.
With the knob off, or on a host without pcntl,
connections are served serially and the bin names that trade-off on stderr
at startup. Every served request spawns bounded, reaped `git` children.

**What is implemented:**

- `Config` — YAML config loader (symfony/yaml) with typed accessors
- `Repo` — bare-repository model: init (Git at `<path>/.git`), refs,
  branches/tags, file reads, mirror metadata, visibility
- `User`, `AccessControl`, `Visibility` — user model (passwords stored
  only as `password_hash` digests), per-repo permission checks,
  visibility enum
- `UserStore` — accounts persist atomically in `<data_path>/users.json`
  (temp-file + rename, mode `0600`, corrupt store refuses to load)
- `Git\PktLine` — the single pkt-line codec (spec `%04x` ASCII-hex length
  prefixes, `0000` flush, tolerant decode); it replaced four ad-hoc
  binary-framed emitters
- `Git\StatelessRpc` — spawns the real `git upload-pack/receive-pack
  --stateless-rpc` children the HTTP read path delegates to (bounded
  stdin write + bounded drain on one deadline, cap refusal, TERM→KILL
  reap per spawn)
- `Git\UploadPack`, `Git\ReceivePack` — authorize, then delegate to the
  real `git upload-pack` / `git receive-pack` over a bounded stdio pump
  (`Git\StdioPipe`); the SSH `ForceCommand` dispatch path uses these
- `Git\GitDaemon` — git-daemon protocol class: read-only by design,
  answers the `git-upload-pack` advertisement via a real
  `git upload-pack --advertise-refs` child and refuses `git-receive-pack`
  outright. No shipped entrypoint constructs it (library-level), and
  completing a fetch over `git://` is open work (Known gaps)
- `HttpSmartProtocol\Server` — request router for the Git smart-HTTP
  clone/fetch/push flow and the LFS batch + object APIs, all behind the
  same access-control gates
- `HttpSmartProtocol\HttpListener` — the HTTP/1.1 socket server that
  hosts that router, started only by `serve --http`
- `SSH\SSHServer` — the `ForceCommand` git-shell gate for host sshd, wired
  to the shipped `serve --ssh` entrypoint (parses one
  `git-upload-pack`/`git-receive-pack` request and dispatches; does **not**
  implement the SSH wire protocol)
- `LFS\LFSHandler` + `LocalStorageBackend` — LFS batch API + object store
- `Jobs\Schedule`, `Jobs\MirrorPuller` — `@every`/alias schedules and
  mirror-pull job logic
- `Stats`, `StatsServer` — counters + JSON/Prometheus stats endpoint class
- `Support\Version` — phar build-stamp resolver
- `bin/candy-git-server` — CLI: `serve` (refuses), `serve --http
  --repo-root DIR` (starts the smart-HTTP listener), `serve --ssh
  [--config path]` (serves one `ForceCommand`'d git command over the host
  sshd's already-authenticated connection), `init [data-path]`
  (writes a config skeleton; `--admin NAME` also mints the first admin),
  `repo create|list|info|collaborator|mirror|push-access` (`--public` marks a
  repo public via an on-disk visibility marker — anonymous serving
  additionally requires the `git.allow_anonymous_read` lever, default off),
  `user add|key|list|token|remove|deactivate` (persisted accounts, hashed
  passwords, expiring proxy-token minting), `help`, `version`

**What does not exist:** any TUI (there is no terminal UI of any kind); a
listener on `:23232`/`:9418` by default (`serve --http` binds only
the address you pass it); a git-daemon transport that completes fetches
(advertisement only) or takes pushes (refused by design); an embedded SSH
server of its own (the shipped `serve --ssh` dispatcher rides *your* sshd —
the `Match`/`ForceCommand` recipe lives in the SSH Access section below).
`Clipboard/Osc52.php` is a standalone OSC 52 encoder with zero consumers —
it was written for a TUI that was never built.

## Architecture (actual files)

```
candy-git-server/
├── bin/candy-git-server            CLI (serve refuses; serve --http listens; repo/init work)
├── src/
│   ├── Config.php                  YAML config loader (symfony/yaml)
│   ├── Repo.php                    Bare Git repo (init at <path>/.git, refs, metadata)
│   ├── Visibility.php              Repo visibility enum (public/collaborator-only/private)
│   ├── User.php                    User model + SSH public-key matching (no persistence)
│   │   ├── UserStore.php             Accounts persisted to <data_path>/users.json (atomic writes)
│   ├── AccessControl.php           Permissions (admin/read/write)
│   ├── Stats.php                   Counters (connections, packs, LFS)
│   ├── StatsServer.php             JSON + Prometheus stats endpoint class (needs a host to start it)
│   ├── Lang.php                    i18n strings
│   ├── Jobs/
│   │   ├── Schedule.php            "@every 10m"-style job schedules
│   │   └── MirrorPuller.php        Mirror-pull background job
│   ├── SSH/
│   │   └── SSHServer.php           ForceCommand git-shell gate (no SSH wire protocol)
│   ├── Git/
│   │   ├── GitDaemon.php           Socket daemon class (un-assembled; see Known gaps)
│   │   ├── PktLine.php             The pkt-line codec (spec framing, flush, tolerant decode)
│   │   ├── StatelessRpc.php        git --stateless-rpc children for the HTTP read path
│   │   ├── StdioPipe.php           Bounded client<->git-child stdio pump (daemon path)
│   │   ├── UploadPack.php          git-upload-pack handler (daemon/CGI shape)
│   │   └── ReceivePack.php         git-receive-pack handler (daemon/CGI shape)
│   ├── HttpSmartProtocol/
│   │   ├── HttpListener.php        HTTP/1.1 socket server (serve --http hosts the router)
│   │   └── Server.php              Smart-HTTP + LFS router (clone, fetch, push and LFS live)
│   ├── Clipboard/
│   │   └── Osc52.php               OSC 52 encoder (orphan: no TUI consumes it)
│   ├── LFS/
│   │   ├── LFSHandler.php          Git LFS batch API
│   │   ├── LocalStorageBackend.php aa/bb/oid object store
│   │   └── LFSStorageBackendInterface.php
│   └── Support/
│       ├── BoundedCommand.php      argv-only subprocess runner: caps, deadline, reaping
│       └── Version.php             Phar build-stamp resolver
├── examples/                       config.php, repo.php (library usage)
├── tools/build-phar.php            phar build script
└── tests/
```

## Install

```bash
git clone https://github.com/sugarcraft/candy-git-server
cd candy-git-server
composer install
bin/candy-git-server help
```

The shipped single-file build (rebuilt and published on every push to
master) needs only PHP:

```bash
curl -LO https://github.com/detain/sugarcraft/releases/download/candy-git-server/latest/candy-git-server.phar
chmod +x candy-git-server.phar
php candy-git-server.phar serve --http --repo-root /srv/git/repositories
```

Both the read and the push paths delegate to the **system `git` binary**
(tested against git 2.43): advertisement, negotiation, pack building, the
receive-pack relay child and its post-receive hooks all run through it.
Without a `git` on `PATH`, `serve --http` starts but every request answers
500 and the protocol pins skip loudly.

The `ext-sockets` entry in `require` is a hard floor, not a formality:
`Git\GitDaemon`'s blocking listen path calls `socket_create()` directly,
and a missing socket extension is an undefined-function fatal at the call,
not a refusal the class can answer with — there is no load-time guard that
would let it live in `suggest`. (The opt-in async daemon mode and the
smart-HTTP listener bind through core `stream_socket_server` and never
touch ext-sockets; it is the blocking daemon seat that pins the require.)

## Quickstart (init to clone)

A verified end-to-end run on one machine. The data path is the one
argument every local command takes (default `CANDY_GIT_SERVER_DATA_PATH`,
else `sys_get_temp_dir()/candy-git-server` with a warning).

```bash
D=/var/lib/candy-git-server

# 1. initialize the data directory and mint the first admin; the password
#    is read from STDIN, never argv (or pass --key-file ~/.ssh/id_ed25519.pub)
printf '%s\n' 'correct horse battery staple' |
    candy-git-server init "$D" --admin alice --admin-password-stdin

# 2. add a least-privilege account (non-admin unless --admin is passed)
printf '%s\n' 'hunter2hunter2' | candy-git-server user add bob "$D" --password

# 3. create a repository (private by default; --public marks it public)
candy-git-server repo create myrepo "$D"

# 4. serve it; --config makes the data path dirname(F) so users.json is read
candy-git-server serve --http --repo-root "$D/repositories" --config "$D/config.yaml"

# 5. from another shell: clone and push over smart HTTP (Basic auth)
git clone http://alice@localhost:23232/myrepo.git
```

`init --admin` refuses when an admin already exists (add `--force` to
replace the named account), and `CANDY_GIT_SERVER_BOOTSTRAP_ADMIN=<name>`
does the same as `--admin <name>` for `init` only. `serve --http` prints a
one-line hint when the store holds no active admin. A `--password` with no
value reads STDIN; a password-less, key-less account is warned about on
stderr because it authenticates nothing.

| `serve --http` flag | Meaning | Default |
|---|---|---|
| `--repo-root DIR` | directory whose subdirectories are served (required) | none |
| `--http-port N` | listen port (`--port` is a deprecated alias) | `23232` |
| `--http-host H` | listen host | `127.0.0.1` |
| `--config F` | YAML config; its directory is the data path | defaults applied |
| `--daemon`, `--pid-file`, `--verbose` | refused (foreground only) | n/a |

| Exit code | Meaning |
|---|---|
| `0` | success; for `serve --http`, graceful SIGINT/SIGTERM shutdown (needs ext-pcntl) |
| `1` | any refusal: bad flag, bind failure, unknown user or repo, existing admin, corrupt store, bare `serve` |

## Configuration

Create `config.yaml` in your data directory (`candy-git-server init`
emits a skeleton). The census below is authoritative: which keys
`Config` actually parses, and which shipped code path consults each
one. GS-004 deleted the knobs that were parsed but consumed by nothing
(`ssh.*`, `lfs.ssh_enabled`, `http.listen_addr`) instead of holding
them for a wiring that never landed: a leftover entry is now silently
ignored, exactly like `db:`.

| Key | Parsed by `Config` | Consumed by |
|---|---|---|
| `name` | yes | the example script only — identity string |
| `log_format` | yes | the HTTP access-log line shape: `text` (default, daemon-style) or `json` (one JSON object per line); off-roster values refuse at load, an explicitly empty value falls back to `text` |
| `git.listen_addr` | yes | `GitDaemon::serve()`/`serveAsync()` bind |
| `git.max_timeout` | yes | smart-HTTP stateless git-child deadline |
| `git.idle_timeout` | yes | `GitDaemon` idle connection timer |
| `git.max_connections` | yes | `GitDaemon` capacity (newcomers refused past the cap — established transfers are never evicted) |
| `git.allow_anonymous_read` | yes | the anonymous-read lever (default off) |
| `git.mirror_allow_git_protocol` | yes | `Jobs\MirrorPuller`'s opt-in to pull mirrors over unauthenticated `git://` (default off; a pull under it warns on stderr) |
| `http.public_url` | yes | LFS batch hrefs |
| `http.tls_key_path`, `http.tls_cert_path` | yes | validation only — either one set refuses at load (`config.tls_not_supported`); the lib never terminates TLS |
| `http.max_pack_bytes` | yes | the single request-body cap (pack POST + LFS object PUT) |
| `http.user_trust_mode`, `http.trusted_proxies`, `http.auth_secret` | yes | header identity trust modes (see HTTP Smart Protocol below and Deployment → Trust modes); `trusted_proxies` accepts exact IPv4/IPv6 addresses or CIDR ranges, given as a YAML list or a comma-separated string |
| `http.token_max_ttl` | yes | proxy-token TTL ceiling, enforced at BOTH mint (the CLI refuses past it) and verify |
| `http.auth_max_attempts`, `http.auth_refill_seconds` | yes | the `AuthAttemptBudget` failed-proof burst and bucket refill behind the 429-before-bcrypt gate |
| `http.worker_per_request` | yes | `serve --http` fork-per-connection posture; off (or no `ext-pcntl`) degrades to the serial loop and the bin names it on stderr |
| `http.worker_max_workers`, `http.worker_ceiling_seconds` | yes | the `WorkerFork` pool `serve --http` builds: concurrent-worker cap and wedged-worker deadline |
| `lfs.enabled` | yes | the LFS route gate |
| `jobs.mirror_pull` | yes | `Jobs\MirrorPuller` schedule |
| `stats.listen_addr` | yes | `StatsServer` bind (hostless `:PORT` resolves to loopback) |
| `stats.persist_path` | yes | opt-in counter history file; empty (default) = volatile, zeroed on every restart |
| `stats.flush_interval_seconds` | yes | cadence of the persist flush, integer 1-86400 (default 60); `'30s'`, `true`, `0`, `90000` are refused |
| `db` | **no** | `Config` has no database concept; a `db:` block in the YAML is silently ignored |

```yaml
name: "My Git Server"
git:
  listen_addr: ":9418"           # GitDaemon bind (class-level daemon)
  allow_anonymous_read: false    # anonymous-read lever, default off
http:
  public_url: "http://localhost:23232"
  max_pack_bytes: 268435456
lfs:
  enabled: true
jobs:
  mirror_pull: "@every 10m"
stats:
  listen_addr: ":23233"          # hostless bind stays on loopback
```

Config files are parsed with [symfony/yaml](https://symfony.com/doc/current/components/yaml.html),
so the practical YAML subset its parser implements is supported (nested
block mappings and sequences, flow collections, scalars, comments).
Quote values that start with a YAML reserved indicator — listen
addresses like `":23232"` and schedules like `"@every 10m"`.

## Run

The default `serve` still refuses with exit 1 (see Overview). Two things
run for real: the local-data CLI pieces, and the opt-in smart-HTTP read
listener:

```bash
# clone, fetch, push (auth-gated) and LFS all ride this one listener
candy-git-server serve --http --repo-root /var/lib/candy-git-server/repositories \
    --http-port 23232
git clone http://localhost:23232/myrepo.git
```

The `http://` above is loopback-only advice: credentials ride HTTP Basic,
so anything past a trusted segment belongs behind the TLS-terminating
proxy described under Deployment.

`serve --http` flags: `--repo-root DIR` (required; every bare dir and every
`<dir>/.git` under it is registered under its basename), `--http-port N`
(default `23232`), `--http-host H` (default `127.0.0.1`), `--config F`
(the YAML config, defaults applied when absent). `--port` is accepted as a deprecated alias of `--http-port` (a notice lands on stderr); `--daemon`, `--pid-file` and `--verbose` are refused on this path — the listener always stays in the foreground. Exit codes: `1` for a
flag or bind error, `0` after SIGINT/SIGTERM shutdown (the graceful exit
requires ext-pcntl — without it the terminal's default signal action kills
the process and the shell sees 130/143). Anonymous reads
are served only when `git.allow_anonymous_read: true` is configured
(default off — fail-closed); unauthenticated requests for gated content
answer 401 with a `WWW-Authenticate: Basic` challenge so git prompts for
credentials. Push requires an account with write access — accounts the CLI
creates are least-privilege by default: `user add` without flags mints a
non-admin, `--admin` raises a global admin (passes every check) and
`--read` states the default out loud (the two are mutually exclusive), so
the collaborator-only and `allowPush` scoping rides the repo's persisted
metadata for non-admin accounts. Accounts and the anonymous-read lever are
taken from the config file: `--config F` makes the data path `dirname(F)`
and `users.json` is read from there; without `--config` the default data
path applies (`CANDY_GIT_SERVER_DATA_PATH`, else
`sys_get_temp_dir()/candy-git-server`), so serving an initialized tree
without `--config` starts a listener with zero accounts and the lever
off. The CLI pieces that work without any listener operate on the local
data directory:

```bash
candy-git-server init /var/lib/candy-git-server   # writes config skeleton + dirs (add --admin NAME for the first admin)
candy-git-server repo create myrepo /var/lib/candy-git-server   # creates myrepo/.git bare
candy-git-server repo list /var/lib/candy-git-server
candy-git-server repo info myrepo /var/lib/candy-git-server
```

`init` lays the data plane down with explicit modes, never a umask-roll:
the data directory itself and the `ssh/` and `tmp/` seats are `0700`, the
`repositories/` and `hooks/` seats are group-readable at most (`0750`),
and `config.yaml` lands `0600` before its first payload byte. Re-running
`init` on an already-initialized tree re-asserts those directory modes,
so a plane an older, looser build left behind tightens on the next init
(GS-015). `S24FsHygieneTest` pins this roster against the bin's
`bin_plane_mode_law()` so the paragraph and the code cannot drift apart.

`repo create` makes repos PRIVATE by default; pass `--public` to mark a
repo public (this writes a visibility marker inside the git dir; every
path that resolves a repo — the `serve --http --repo-root` scan and both
embedded transports — consults the marker and defaults to PRIVATE when it
is absent, so directory presence alone never publishes). Anonymous access
additionally requires `git.allow_anonymous_read: true` in config (default
off) — both are required. The
data path resolves as: explicit argument → `CANDY_GIT_SERVER_DATA_PATH`
→ `sys_get_temp_dir()/candy-git-server`; the `/tmp` default is a
convenience for trials, not a deploy location — set a real data path in
production. CLI message locale comes from `CANDY_GIT_SERVER_LANG`
(unknown values fall through to English).

## SSH Access (the `serve --ssh` dispatcher)

The SSH transport ships as `bin/candy-git-server serve --ssh`: a
`ForceCommand` dispatcher, not a daemon. It binds no socket and runs no
event loop — the repo hosts no SSH server and does not implement the SSH
wire protocol. Your own sshd authenticates the connection and routes one
forced command into a foreground child over inherited STDIN/STDOUT; the
child reads the identity sshd exports (`SSH_USER`, or `USER` as fallback,
`SSH_ORIGINAL_COMMAND`, and the presented key from `SSH_AUTH_INFO_0` with
`ExposeAuthInfo` — the README recipe names it), then hands
`(stream, username, command, publicKey)` to `SSH\SSHServer::handleConnection()`,
which parses a single `git-upload-pack`/`git-receive-pack <repo>` request,
validates the repo name and the key against a `User`, and dispatches to
`Git\UploadPack`/`Git\ReceivePack` — the real git services over a bounded
stdio pump. An interactive shell (an empty `SSH_ORIGINAL_COMMAND`) is
refused, never served: the binary is a git gate, not a login shell (see
Known gaps). Once your sshd is wired as below, clone and push both work
end-to-end over the dispatcher.

One connection per process, by design: `serve --ssh` calls
`SSH\SSHServer::handleConnection()` exactly once and the child exits with
its return code. There is no accept loop and nothing requeued behind the
first request — the process's STDIN/STDOUT *is* the one connection sshd
handed it, so a second git request over an already-served connection is
never accepted; the client reconnects and sshd routes it to a fresh
child. That is not a concurrency ceiling: sshd spawns an independent
ForceCommand child per session, so N simultaneous clones are N
processes, and the knobs that bound them are sshd's own — `MaxSessions`
(default 10) caps how many sessions a multiplexing client
(`ControlMaster`) may open on one TCP connection, and `MaxStartups` caps
concurrent unauthenticated connections. Nothing in this dispatcher
serialises one client against another beyond what sshd already does. The
bounded-child discipline is what `tests/BinServeSshTest.php` pins: each
leg spawns a fresh child and observes it exit — at an argv refusal, a
refused shell, an auth failure or a refused route, never after a served
request. The one-request-then-exit happy path itself is pinned at the
`SSHServer` level in `tests/SSH/ServeSshHappyPathTest.php`.

Wire it with a `Match` block in sshd config:

```text
# /etc/ssh/sshd_config (drop-in)
Match User git
    ForceCommand /srv/candy-git-server/bin/candy-git-server serve --ssh
    ExposeAuthInfo yes
```

Read the trust boundary before you set `ExposeAuthInfo yes`: the key
exported in `SSH_AUTH_INFO_0` is a **real capability grant**, not a hint.
sshd mints it from the key that passed the host's own public-key
authentication, and the ForceCommand child inherits it as an ordinary
environment variable — inside the dispatcher, `(SSH_USER,
SSH_AUTH_INFO_0)` IS the identity, and anything that can place a
byte sequence in that variable matching an account's stored key
authenticates AS that account. That makes two things the operator owns:
the data path holding the account store must not be readable by other
local users who share the box (a stolen account key plus a settable
environment is the whole credential), and `ExposeAuthInfo` belongs only
under a ForceCommand'd account whose environment sshd itself controls.
Nothing in the dispatcher re-derives the key from the live connection;
the env export is the single credential channel on this path (pinned by
`tests/SSH/SSHServerTest.php`).

Accounts and their keys live in the server's own store, not in anyone's
`authorized_keys` — sshd's account authentication stays yours to arrange;
the git-layer key check consults what `user add`/`user key` persisted:

```console
$ candy-git-server --config /srv/candy-git-server/config.yaml user add alice
$ candy-git-server --config /srv/candy-git-server/config.yaml user key alice alice_keys.pub
```

One behavior to know before you wire it: an authenticated **admin**
pushing to a repo that is not in the jail yet does not get a refusal —
the dispatcher CREATES the repo inside the configured jail, as a
PRIVATE repo (the same marker-defaults-to-private posture as
`repo create`; pinned by `tests/SSH/SSHServerTest.php`).

### See also — SSH middleware (sugar-ssh-server)

For a general SSH middleware/session framework (middleware chain, `ForceCommand`
supervisor, `Session`, transports), see the sibling
[`sugar-ssh-server`](../sugar-ssh-server). Both run under host sshd; neither implements the
SSH wire protocol itself. Their auth models differ deliberately: candy-git-server
does its own SSH public-key matching (`SSH\SSHServer` + `User`), while sugar-ssh-server trusts
sshd and allowlists by username + key fingerprint.

## HTTP Smart Protocol (clone, fetch, push and LFS live behind `serve --http`)

`HttpSmartProtocol\Server` routes the Git smart-HTTP flow and the LFS
batch API; `HttpSmartProtocol\HttpListener` feeds it real sockets when you
run `serve --http`:

1. Client GETs `/repo.git/info/refs?service=git-upload-pack` — a codec-
   framed `# service=` header + flush, then the advertisement bytes of
   `git upload-pack --stateless-rpc --advertise-refs` themselves
2. Client POSTs `/repo.git/git-upload-pack` — the body is fed to
   `git upload-pack --stateless-rpc`; the pack comes back side-banded
3. For push: Client POSTs `/repo.git/git-receive-pack` — after the write
   gate, the body is relayed to a `git receive-pack --stateless-rpc`
   child; oversized bodies answer 413, stalls answer 504, and hook
   declines ride back in-band in the report-status stream

Routes are matched by their final segment: `/alice/repo.git/...` and
`/repo.git/...` reach the same registered repo (`Server::findRepo` falls
back to the basename) — an owner prefix is namespacing sugar, not an
identity boundary.

Both advertisement routes are gated **before** a single ref byte is
built: `git-upload-pack` requires `canRead` (anonymous passes only for
public repos AND only while `git.allow_anonymous_read` is on — default
off), `git-receive-pack` requires `canWrite` (fail-closed false
for anonymous callers, so the old unauthenticated receive-pack
advertisement hole is gone). Authentication uses HTTP Basic auth or the
paired `X-CandyGitServer-User` + `X-CandyGitServer-User-Sig` headers; the
header path is governed by `http.user_trust_mode`, which selects exactly
one of three postures — it is not a stack of settings to enable all at
once. `off` (the default) ignores the identity headers entirely. `proxy`
trusts `X-CandyGitServer-User` only from peers matching
`http.trusted_proxies`. `token` trusts it only with an unexpired
`X-CandyGitServer-User-Sig` HMAC verified against `http.auth_secret`,
regardless of source address. Deactivated accounts cannot authenticate
on either path. Each `trusted_proxies` entry is an exact IPv4/IPv6
address or a CIDR range (`10.0.0.0/8`, `fd00::/8`), written as a YAML
list or a single comma-separated string; peers outside every entry keep
the anonymous posture — which under `proxy` mode means mysteriously
unsigned requests, not an error. Passwords are stored only as
`password_hash` digests (cleartext never
touches disk), unauthenticated requests for gated content receive a real
401 + `WWW-Authenticate` challenge, and proxy tokens carry an expiry
(`user token` mints the `<expiry-unix>.<hex-hmac>` value the
`X-CandyGitServer-User-Sig` header carries). A `Server` built without an
injected identity matrix answers its posture on its own; passing
`AccessControl::instance()` opts an embedder into the process-global
shared posture that the daemon and SSH transports consult (see
Deployment). Each request is logged
one-per-line to stderr for operators.

## Git Protocol (daemon class only — not assembled)

`Git\GitDaemon` is a class, not a service: nothing in the shipped CLI or
composer scripts constructs it, and it serves the **advertisement only**
— completing a fetch past the advertisement (want/have negotiation and
pack transfer over `git://`) is open work, and pushes are refused at
dispatch by design. The descriptions below document the class surface for
whoever wires it, not a promise of working `git://` clones.

**Class behavior:**
- Repository resolution is marker-honest: registered instances first, then
  a disk fallback under `<data_path>/repositories` that carries the on-disk
  visibility marker — an unregistered directory is fail-closed PRIVATE,
  never public-by-existence
- Runs synchronously in the calling process — no fork-per-connection
  accept loop, but each served request spawns bounded, reaped `git`
  children; daemonize with systemd/supervisord if you host it
- Listens on `git.listen_addr` from `config.yaml` (default `:9418`)
- Writes a PID file only when `serve()`/`serveAsync()` is passed one
  (the argument defaults to the empty string = no PID file is written)
- Handles `SIGTERM`, `SIGINT` (graceful shutdown) and `SIGHUP`
- Cleans up PID file and closes all connections on exit

**Signal handling:**
- `SIGTERM` / `SIGINT` — graceful shutdown (closes connections, removes PID file)
- `SIGHUP` — **also shutdown** (`registerSignalHandlers()` routes all
  three signals to one `handleSignal()`; config reload is not implemented)

### Async daemon mode (ReactPHP, opt-in, library-level)

`serve()` runs a classic blocking `socket_select()` loop. `serveAsync()` is
the opt-in [ReactPHP](https://reactphp.org/) path: connections are accepted
and read through the event loop, so a host application could run the Git
daemon alongside timers, HTTP servers, and other sockets on one loop.

```php
use React\EventLoop\Loop;
use SugarCraft\GitServer\Config;
use SugarCraft\GitServer\Git\GitDaemon;

$daemon = new GitDaemon(Config::load('/var/lib/candy-git-server/config.yaml'));
// A fresh Repo handle is PRIVATE by default (fail-closed): a repo only
// serves the world when the operator says so, right here.
$repos = [Repo::new('demo', '/var/lib/candy-git-server/repositories/demo')->withPublic(true)];
$daemon->registerRepos($repos);

// Returns a promise that resolves with exit code 0 on graceful stop.
$promise = $daemon->serveAsync();           // global loop, or pass your own
echo $daemon->listenAddress(), "\n";        // actual bound addr (port 0 = ephemeral)

Loop::addTimer(3600, fn () => $daemon->shutdown());  // graceful stop from loop code
Loop::run();
```

Both modes share the same protocol code; `shutdown()` (or a
`SIGTERM`/`SIGINT`) tears down every loop registration — server stream,
per-client streams, housekeeping timer — unsubscribes sugar-async
`Subscriptions`, closes connections, and removes the PID file. The
per-request work is spawning a real `git upload-pack --advertise-refs`
child through `Git\StdioPipe` (bounded pump, TERM→KILL reap); requests
past the pre-auth byte cap or deadline are closed, and capacity refusal
kicks the NEWCOMER, never an established transfer.

LFS batches have the same split: `LFSHandler::handleBatch()` is the
synchronous path, `handleBatchAsync()` resolves the identical response
via the loop with at most `concurrentTransfers` objects in flight
(bounded by a sugar-core `SugarCraft\Core\Util\Semaphore`, ordered by `Semaphore::map()`). Note that per-object
storage inspection is still synchronous file I/O inside its loop tick —
the async path bounds *scheduling*, it does not make `file_get_contents`
asynchronous.

## Git LFS over HTTP (class-level)

The smart-HTTP router implements the [Git LFS batch API](https://github.com/git-lfs/git-lfs/blob/main/docs/api/batch.md)
plus basic object transfer when `lfs.enabled` is true (reachable through
`serve --http`; the routes are pinned end-to-end at router level against
recording backends). Real clients send them under the repository route
with the `.git` suffix (`/{repo}.git/info/lfs/objects/batch`); repo
lookup strips the suffix, so the table's bare spelling and the `.git`
form address the same routes:

| Route | Method | Purpose |
|---|---|---|
| `/{repo}/info/lfs/objects/batch` | POST | Batch API — advertises download/upload/verify actions |
| `/{repo}/info/lfs/objects/{oid}` | GET | Download an object |
| `/{repo}/info/lfs/objects/{oid}` | PUT | Upload an object |
| `/{repo}/info/lfs/objects/{oid}/verify` | POST | Post-upload integrity check — exists, size, and stored bytes re-hashed |

Rules enforced at the HTTP boundary:

- OIDs must be full lowercase SHA-256 hex (64 chars) — anything else is a 400.
- Downloads (and `download` batches) require read access; uploads,
  verifies, and `upload` batches require write access — the same auth
  (Basic or `X-CandyGitServer-User`) as the pack endpoints.
- Uploads are capped by `http.max_pack_bytes` (413 when exceeded) and the
  body's SHA-256 must match the OID (422 on mismatch); downloads refuse an
  oversize object before it is read; `verify` re-hashes the STORED bytes
  (422 sends the client's re-upload, closing the poisoned-object window);
  and the default storage backend publishes atomically (temp + `0600` +
  fsync + rename, no residue on failure) — durability is that class's
  policy, not this layer's law; see Custom storage backends below.
- Batch requests validate every entry before touching storage: 64-hex
  oids, sizes within the cap, operations from `{download, upload}`, and a
  transfer list that must include `basic` — malformed entries answer with
  per-object 400 errors, never storage probes.
- TLS keys in config (`http.tls_key_path`/`http.tls_cert_path`) are
  refused at load (`config.tls_not_supported`) — HTTPS termination is
  out of scope for the class.

Objects are stored by default via `LFS\LocalStorageBackend` under
`<data_path>/lfs/` using the standard `aa/bb/oid` fan-out layout, and the
storage class itself re-checks the 64-hex oid shape — a direct embedder
cannot hand it a path fragment either.

**Custom storage backends.** The swap point is one argument on
`LFSHandler`: its `$storageBackend` constructor parameter (null builds
the default) or `withStorageBackend()`, which forwards every other
setting. The interface contract is the six verbs and their
`RuntimeException` promises; the atomic publish, `0600`/`0750` modes,
fsync-before-rename durability, and oid containment described above are
the DEFAULT class's policy, which a custom backend inherits only by
implementing. Only the HTTP router gates oid shape before a backend
call, so a custom implementation must treat oids as untrusted input.
The `@note` on `LFSStorageBackendInterface` is the authority on that
boundary.

## Mirrors

A repo becomes a mirror by giving it an upstream pull URL:

```php
use SugarCraft\GitServer\Jobs\MirrorPuller;
use SugarCraft\GitServer\Repo;

$mirror = Repo::new('linux', '/var/lib/candy-git-server/repositories/linux')
    ->withMirrorFrom('https://github.com/torvalds/linux.git');

$puller = new MirrorPuller($config);   // parses jobs.mirror_pull
$puller->registerRepo($mirror);

// Async daemon: pull due mirrors on the event loop every interval.
$puller->attach($loop);

// Blocking host / cron: pull due mirrors right now.
$puller->runOnce();
```

Each due mirror is refreshed with
`git -C <path> fetch --prune <url> '+refs/*:refs/*'` (the full-mirror
refspec, so refs deleted upstream prune locally). The `jobs.mirror_pull`
schedule accepts `@every <duration>` with Go-style durations (`30s`,
`10m`, `8h`, `1h30m`) and the aliases `@hourly`, `@daily`, `@midnight`,
`@weekly`, `@monthly`, `@yearly`/`@annually` — full cron expressions are
not supported and throw. Aliases are interval shorthand, not wall-clock
anchors: `@daily` means every 24 h measured from when the schedule was
attached (`@midnight` is the same interval), and every job is due on its
first pass. Failed pulls are logged and re-attempted on the next
interval. As with everything server-shaped, no scheduler host ships:
you call `runOnce()` (cron) or `attach()` (your loop).

## Stats endpoint (class-level)

`StatsServer` serves the shared `Stats` counters as JSON — and as
Prometheus exposition text at `GET /metrics` — when a host starts it on
`stats.listen_addr`:

```php
use SugarCraft\GitServer\StatsServer;

$stats = new StatsServer($config);   // reads stats.listen_addr
$stats->start($loop);                // ReactPHP loop only
```

```console
$ curl -s localhost:23233/stats
{"uptime_seconds":42.1,"connections":7,"pack_uploads":1,"pack_downloads":4,
  "lfs_batch_requests":2,"lfs_object_downloads":2,"lfs_object_uploads":1}
```

`/`, `/stats` and `/stats.json` all answer the same JSON document;
`GET /metrics` serves the same six counters as Prometheus exposition text
(`gitserver_connections_total`, `gitserver_pack_uploads_total`,
`gitserver_pack_downloads_total`, `gitserver_lfs_batch_requests_total`,
`gitserver_lfs_object_downloads_total`, `gitserver_lfs_object_uploads_total`;
`text/plain; version=0.0.4; charset=utf-8`), rendered by the sugar-metrics plane behind
`Stats`.

The endpoint is **unauthenticated**: whatever host starts it publishes
every counter to any client that can reach the address. The safety floor
is the bind: a hostless `stats.listen_addr` like the default `":23233"`
resolves to loopback (`127.0.0.1`), never the wildcard — setting an
explicit non-loopback host is what makes the counters network-visible.

Counters are recorded by the Git daemon class (both modes), the smart-HTTP
class, and the LFS handler into the shared `Stats::instance()`
(injectable per-object via `setStats()` for tests/hosts). The stats
server itself runs only on a ReactPHP loop — there is deliberately no
blocking mode, since a blocking stats listener would starve the servers
it reports on; hosts running only the blocking `GitDaemon::serve()`
loop simply don't get a stats endpoint.

### Stats persistence

By default counters are volatile: every restart zeroes them. Set
`stats.persist_path` to keep history across restarts. When set, `serve
--http` hydrates the shared `Stats` from the file at boot and flushes
every `stats.flush_interval_seconds` (the interval is anchored at boot,
so nothing is written until a full interval has passed), plus one last
merge on SIGINT/SIGTERM before the loop exits. Every write is a
per-counter **monotonic merge**: the file's higher value wins and pulls
the live counter up, so neither a restart nor a second worker process
flushing to the same file can move history backwards. Writes are atomic
(`AtomicWriter`); a failed flush is dropped rather than crashing the
server, and a corrupt or foreign file floors at zero and heals on the
first write. Snapshot keys are unchanged and `uptime` stays per-process.

When `stats.persist_path` is set, the Prometheus textfile sibling
`<persist>.prom` is flushed alongside the JSON file, ready for a
node_exporter textfile collector; volatile instances render the same
exposition into a per-pid `candy-git-server-stats-<pid>.prom` path under
the system temp dir.

## OSC 52 Clipboard

`Clipboard/Osc52.php` is a standalone OSC 52 escape-sequence encoder
(system/primary/secondary selections). **No TUI consumes it** — there is
no terminal interface in this package. The class is kept because a future
front end would want it; it does nothing today.

## Repo Permissions

Visibility is a single `SugarCraft\GitServer\Visibility` enum on `Repo`
(replacing the old paired `isPublic`/`private` booleans; the boolean
accessors remain as BC delegates):

- **`Visibility::Public`** — readable without credentials only while
  `git.allow_anonymous_read` is on (default off; with the lever down,
  anonymous callers are refused as for any other repo); authenticated
  collaborators can push, and `allowPush` widens push to ANY
  authenticated user — never to anonymous ones (`canWrite` refuses a null
  identity unconditionally)
- **`Visibility::CollaboratorOnly`** — not readable anonymously; only
  collaborators and admins
- **`Visibility::Private`** — only collaborators and admins can read or
  push

```php
$repo = Repo::new('secret', $path)->withVisibility(Visibility::Private);
$repo->isPrivate();        // true
$repo->isPublic;           // false (BC readonly property)
$repo->isVisiblePublic();  // false
```

Collaborator lists persist in the repo's metadata plane (`repo collaborator
<name> add|remove <user>`), and so do accounts: `user add`/`user key` persist through `UserStore` into
`<data_path>/users.json`, and `serve --http` loads every stored account
at launch.

## Deployment

`serve --http` is one foreground process. Its threat model has one
load-bearing fact: **credentials travel as HTTP Basic** — base64, not
encrypted — and the library never terminates TLS (`http.tls_key_path`
and `http.tls_cert_path` refuse at config load, by design). The CLI
default bind (`127.0.0.1`) keeps an untended start loopback-only, but
that is a default, not a safety net: treat `http://` remotes as fit for
loopback and nothing else. Any deployment where the client is beyond
loopback or a trusted segment needs a TLS-terminating reverse proxy in
front — the proxy is simultaneously the missing TLS story, the identity
layer for `proxy` trust mode, and the reason the header-strip mandate
below exists. Point `http.public_url` at the `https://` origin so LFS
batch hrefs never downgrade a client to cleartext.

### Ports

The defaults are `23232` for `serve --http` (`--http-port`), `23233`
for `stats.listen_addr`, and `9418` for `git.listen_addr`. GS-004
deleted the dead `ssh.*` scaffold that held the `23231` slot — nothing
binds or defaults to it any more. The 232xx pair is deliberate,
not an accident of copy-paste: upstream soft-serve uses `8022`/`8080`,
which read like privileged-era ports but are not — and a PHP server
dropping privileges does better with defaults that cannot collide with
anything a host already runs. Do not copy upstream tutorials' port
numbers verbatim; here `23232` is the HTTP slot.

### systemd

`serve --http` has **no reload path**: it arms only SIGINT and SIGTERM
(when pcntl is loaded), so SIGHUP keeps its default disposition and
KILLS the process. `systemctl reload` therefore has nothing sane to
send — write no `ExecReload=` (the `ExecReload=/bin/kill -HUP
$MAINPID` habit from other services stops this server), and treat a
config change as a full restart. (The `GitDaemon` class, once you host
it yourself, routes all three signals into its shutdown handler —
SIGHUP stops it too; see the Git Protocol section.)

```ini
[Unit]
Description=candy-git-server smart-HTTP listener
After=network.target

[Service]
Type=simple
User=candygit
ExecStart=/usr/local/bin/candy-git-server serve --http \
    --repo-root /var/lib/candy-git-server/repositories \
    --http-port 23232 \
    --config /var/lib/candy-git-server/config.yaml
Restart=on-failure
# no ExecReload: SIGHUP terminates (see above); change config => restart

[Install]
WantedBy=multi-user.target
```

Containers: the image needs `ext-sockets` — the declared hard
requirement: the daemon's blocking `serve()` binds through it, while
the HTTP and stats listeners use plain streams — and `ext-pcntl` for
the graceful SIGTERM stop shown above; minimal images such as
`php:8.3-cli` ship neither, and without pcntl a supervisor's stop
signal lands as the default-termination 130/143 exit instead of the
clean 0.

### nginx (TLS termination + git-friendly sizing)

```nginx
server {
    listen 443 ssl;
    server_name git.example.com;
    ssl_certificate     /etc/letsencrypt/live/git.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/git.example.com/privkey.pem;

    # Must be >= http.max_pack_bytes (default 256 MiB) or nginx 413s
    # the push before the server's own cap ever sees it.
    client_max_body_size 256m;

    location / {
        proxy_pass http://127.0.0.1:23232;
        proxy_set_header Host $host;

        # The client must never assert its own identity: a header named
        # in proxy_set_header REPLACES whatever arrived. Under `off` or
        # `token` modes, blank the pair outright; under `proxy` mode,
        # set it to the value YOUR auth layer resolved instead.
        proxy_set_header X-CandyGitServer-User     "";
        proxy_set_header X-CandyGitServer-User-Sig "";
    }
}
```

### Caddy

```caddy
git.example.com {
    reverse_proxy 127.0.0.1:23232 {
        # '-' prefix drops incoming copies of the identity headers.
        header_up -X-CandyGitServer-User
        header_up -X-CandyGitServer-User-Sig
    }
}
```

Caddy sends no body-size limit of its own, so `http.max_pack_bytes`
remains the single cap; under nginx remember the `client_max_body_size`
pairing above.

### Trust modes and their threat models

`http.user_trust_mode` picks exactly one posture. What each one means
to an operator who might route around it:

| mode | Who may assert an identity via headers | The attack that works anyway |
|---|---|---|
| `off` (default) | nobody — Basic auth only | header forgery gains nothing; nothing to strip |
| `proxy` | any peer whose source IP matches a `trusted_proxies` entry | any host that can APPEAR as a listed IP (spoofing on a shared segment, or simply a client talking to the listener directly on it) may claim any username — the proxy must be the only route in, and it must replace the identity headers, never pass them |
| `token` | anyone who can produce a valid unexpired HMAC — i.e. whoever holds `http.auth_secret` | a weak or leaked secret is a forge-every-identity skeleton key; mint it at full strength: `php -r "echo bin2hex(random_bytes(32));"` (the recipe the init skeleton's own comment carries) |

`proxy` mode refuses everything while `http.trusted_proxies` matches
nothing, so list the proxy's exact address or the whole CIDR it can
come from (`10.0.0.0/8`, `fd00::/8`; YAML list or comma-string, IPv4
and IPv6 alike — an entry is an exact address or a CIDR, and
cross-family entries simply never match). When embedding the `Server`
class directly: an instance built without an injected matrix keeps its
own posture, while passing `AccessControl::instance()` shares one
process-wide posture with the daemon and SSH transports — choose
deliberately, the two worlds are not interchangeable.

## Known gaps — open work

Re-derived 2026-11-03 against the live tree, after the review-driven
repair pass. Fixed and covered by pins since the earlier audit: pkt-line
framing through one codec, the unauthenticated receive-pack advertisement,
the `isActive` skip, push wired over smart-HTTP with authorization ahead
of the body, plaintext passwords replaced by `password_hash` digests,
replayable proxy tokens replaced by expiring HMACs (with a mint command),
401 + `WWW-Authenticate` challenges, LFS batch validation parity and
atomic size-capped object storage, persisted accounts and repo
visibility, the daemon's blocking loop / capacity newcomer refusal /
pre-auth
caps, SSH services delegating to real git, argv-only bounded subprocesses
everywhere, and the extension manifest. What remains open:

1. **git:// completes nothing past the advertisement.** `GitDaemon`
   answers `git-upload-pack` advertisement via a real git child and
   refuses `git-receive-pack` outright; want/have negotiation and pack
   transfer over `git://` (stateless-rpc relay per connection) is open
   work.
2. **No embedded SSH listener.** The `serve --ssh` `ForceCommand`
   dispatcher ships and its sshd wiring recipe (and account key
   provisioning through `user add`/`user key`) is documented in the SSH
   Access section above; what does not ship is a listener of our own —
   nothing binds an SSH port (GS-004 deleted the dead `ssh.*` config
   scaffold that was its only trace), the repo hosts no sshd, and an
   interactive shell request (no `SSH_ORIGINAL_COMMAND`) is refused
   rather than served.
3. **No process manager.** `serve --http` is one foreground process:
   `Jobs\MirrorPuller` has no built-in host (call `runOnce()` from cron
   or `attach()` to your loop), and `StatsServer` does not start with the
   listener.
4. **Keys held without a server-side reader.** GS-004 deleted the dead
   set — every `ssh.*` key, `lfs.ssh_enabled`, and `http.listen_addr` —
   so a leftover entry in an older `config.yaml` is now ignored, exactly
   like the unparsed `db:` block (`Config` has no database concept).
   What remains parsed-but-server-unread is `name` alone: an identity
   string that reaches the example script and whatever host wiring
   displays it. The Configuration table above is
   the authoritative census. Live keys worth knowing:
   `log_format` (HTTP access-log shape, `text` or `json`),
   `git.allow_anonymous_read` (default false), `git.max_timeout`
   (stateless child deadline), `git.listen_addr`/`git.idle_timeout`/
   `git.max_connections` (daemon bind, idle timer, capacity),
   `http.max_pack_bytes` (the single request-body cap shared by socket
   and router), `http.public_url` (LFS hrefs), `http.user_trust_mode` +
   `http.trusted_proxies` + `http.auth_secret` (header identity),
   `lfs.enabled`, `jobs.mirror_pull`, `stats.listen_addr`.
5. **No TLS termination.** `http.tls_key_path`/`http.tls_cert_path`
   refuse at config load (`config.tls_not_supported`) by design —
   terminate HTTPS in a reverse proxy (the recipe and its mandates live
   under Deployment).
6. **`SIGHUP` shuts down instead of reloading** — the `GitDaemon` class
   routes all three signals into one shutdown handler, and
   `serve --http` never arms SIGHUP at all, so it dies by the default
   disposition. There is no reload path anywhere in this library;
   restart to pick up config.
7. **Locale coverage.** English is the reference; all 17 catalogues
   (including `zh-tw`) carry the same keys and placeholders, enforced by
   `tests/LangLocaleSelectionTest.php`. The translations are
   machine-assisted and have not had native-speaker review.
8. **Collaborator grants are CLI-managed, but ACL scoping is per repo.**
   `user add` creates least-privilege accounts and a global admin only
   comes from `--admin` or `init --admin`; `repo collaborator <name>
   add|remove <user>` edits the persisted collaborator list, `repo
   push-access` and `repo mirror` persist the other metadata. There is no
   team or group model — grants are per user per repo.

## Shared foundations

The sugar-async `Subscriptions` machinery is wired into `GitDaemon` for
graceful shutdown registration (present and tested at class level; it
becomes load-bearing only once a host runs the daemon).

## License

MIT

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem (soft-serve); SugarCraft is developed as a native PHP project.

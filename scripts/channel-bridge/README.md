# candy-code channel bridge (P0)

A single long-running PHP process that connects `candy-code serve` to chat
platforms. It is an **external consumer** of the product's own WS protocol
(`candy-code.v1`) — exactly what `candy-code attach` speaks. No candy-code
source changes; nothing here is imported by the library.

```
human ⇄ Discord (gateway WSS v10)      ┐
human ⇄ Teams (Bot Framework webhook)  ┼── Bridge ── ServeBridge ──(WS)── candy-code serve
                                       ┘
```

## Run

```sh
php candy-code/bin/candy-code serve --detach          # the server, as ever
printf '%s' "<bot token>" | php scripts/channel-bridge/bridge.php creds set discord default
cp scripts/channel-bridge/config.sample.json scripts/channel-bridge/config.json
$EDITOR scripts/channel-bridge/config.json            # flip discord.enabled
php scripts/channel-bridge/bridge.php --config=scripts/channel-bridge/config.json
```

Verify after any edit: `php scripts/channel-bridge/selfcheck.php` (fixture +
unit lanes always; a live-serve lane when a serve is reachable).

## State and logs

The daemon's mutable state lives **outside the checkout** by default, under
`~/.channel-bridge/` — a long-running bridge dirties no `git status` and two
clones never contend on one sidecar (tooling-STEP-21):

| File | Default | Hygiene |
|------|---------|---------|
| log | `~/.channel-bridge/bridge.log` | one JSON object per line, no transcript text; rotates in-process at 8 MiB keeping four generations (`bridge.log.1` … `.4`), tunable with config `logMaxBytes` / `logKeep` |
| sidecar | `~/.channel-bridge/bridge.sqlite` (+ `-wal`/`-shm`) | an hourly sweep trims the dedupe ledger to `policy.dedupeKeepDays` (7) and stale bindings / reply-address rows to `policy.bindingKeepDays` (90) |

Config `log` / `db` override either location (`~` expands; a relative value
anchors at the config file's directory). Repo-local state stays gitignored
as the belt for a pre-move `config.json`. **Unit-file posture:** no systemd
unit ships with the bundle — run `php …/bridge.php --config=…` under
whatever supervisor you prefer; a user unit works out of the box now that
state rides `$HOME` rather than a worktree. With `logKeep: 0` the in-process
rotator is off; if you prefer logrotate, use `copytruncate`, because the
daemon holds the log handle open.

## The three doors

| Door | File | Law |
|------|------|-----|
| config | `config.json` | enablement + policy only — **never** credentials |
| credentials | `~/.candy-code/channels.json` | 0600, temp+rename atomic write, refuses group/world bits or a foreign `version`; shape `{version:1, platforms:{discord:{accounts:{name:{token}}}, msteams:{accounts:{name:{appId,appPassword,tenantId}}}}}` (ruling D4; P1 reuses it) |
| serve | `~/.candy-code/server.json` + token | the product's discovery record: `isLive()` (pid + start-time) gates every use — a stale record is a corpse, not a door. The bridge dials `wss://…/ws` with subprotocol `candy-code.auth.<token>` and follows sessions with a durable cursor stored in the state sidecar (`~/.channel-bridge/bridge.sqlite` by default) |

## Discord bot setup

1. <https://discord.com/developers/applications> → New Application → **Bot**.
2. Reset token → `printf '%s' "<token>" | bridge.php creds set discord default`
   (secret rides stdin, never argv).
3. **Privileged Gateway Intents**: enable *Message Content Intent*. Without
   it the bridge still runs but guild text is invisible (mentions only);
   it logs `discord_intents_degraded` when the gateway refuses 4013/4014
   and retries without the intent. DM text always works.
4. Invite with scopes `bot applications.commands`, permissions: View
   Channels, Send Messages, Send Messages in Threads, Embed Links, Read
   Message History, Add Reactions.
5. Commands: the bridge PUTs `/new /stop /approve /queue` on boot —
   guild-scoped (instant) when `discord.guilds` lists guild ids, global
   otherwise (Discord caches global rosters up to an hour). The `/word`
   text fallback works from the first message either way.
6. Policy in config: `dmPolicy` (`allowlist`|`open`|`disabled`) +
   `allowUsers` for DMs; `guilds.<id>.allowChannels` +
   `requireMention` per guild; `respondWithoutMention` to talk in any
   allowed channel unprompted. `dmScope` picks the session collapse ladder
   (`main` | `per-peer` | `per-channel-peer` | `per-account-channel-peer`).
   Group/threads: one thread = one session (its channel id is the key).

## Teams app registration

1. Azure portal → App registration → note **Application (client) id** and
   **Directory (tenant) id**; create a client secret.
2. `printf '%s' '{"appId":"…","appPassword":"…","tenantId":"…"}' | bridge.php creds set msteams default`
3. Bot Framework (or Teams App Studio) → set the **messaging endpoint** to
   your tunnel URL + `/api/messages` (see Tunnel law below).
4. In Microsoft Teams admin center allow the app; test in a personal DM
   first. Group chats are **blocked by default** (`groupPolicy`); open
   specific conversations through `allowGroups`.
5. Inbound activities are JWT-validated against Microsoft's published keys
   (issuer set, audience = your appId, kid-cached 1 h). A request that
   fails validation is answered `401` and never becomes a prompt.
   `allowUnsignedEmulator: true` accepts unsigned tokens from the local
   emulator — off unless you know why.

## Tunnel law

The bridge binds `127.0.0.1:3978` by default. **Public reachability is the
operator's job** (cloudflared / frp / caddy / tailscale funnel — pick one):
point the Teams messaging endpoint at `https://<your-host>/api/messages`.
Do not expose the bridge directly; TLS and the port mapping belong to the
tunnel. Discord needs no inbound port at all (outbound WSS only).

## Token scopes

- Discord: the bot token sees everything the app is invited to — invite it
  only where you want prompts, keep `guilds`/`allowChannels` tight.
- Teams: the client secret mints Connector tokens scoped
  `api.botframework.com` only. Nothing else.
- serve token: full write authority over the candy-code server (it can
  create sessions and answer permissions). It lives in the state dir or
  `CANDY_CODE_SERVER_TOKEN`; treat both as root-equivalent. Set
  `policy.approvers` to bind who may answer approval asks over channels. With
  approvers named, an answer from anyone else is ignored: the ask stays open,
  and that person is told once that it is not theirs. An answer that carries no
  user id is ignored the same way, with or without approvers named.

## What the bridge does with your words

Inbound text is **untrusted input**: it is neutralized with the product's
own `PromptFence::escape` before it reaches the model (fence tags become
inert text), and configured `policy.secrets` are redacted in both
directions. A `!` line is redacted but not escaped, because the host gives it
to a shell. Outbound model text is chunked per platform (2000 chars /
17 lines on Discord) and posted with `allowed_mentions.parse=[]` so model
output can never ping humans. Approval buttons/cards resolve through
`permission.respond` — first valid answer wins, so double presses are
harmless, and answered asks are retired in-channel.

An approval message shows the whole call, one line per argument, with
nothing in it live. If the call does not fit one message, or can't be shown
as it is (a redacted secret, for example), the message says so and offers
only *Deny*: allow it in the session itself. `/approve <askId> once|always`
follows the same rule. "Always" is on offer only when the server offers it,
together with what it covers. If the platform refuses the card, the same
text comes as a plain message with the `/approve` line, after a rate limit
once its time is up. An ask that did not arrive where you answer it is shown
there first; answer it again then. `/approve` from another conversation is
refused, and a question of the agent can only be declined.

## Sessions and recovery

The state sidecar (`~/.channel-bridge/bridge.sqlite` by default) maps
`<platform>:<account>:<channel-or-thread-id>` → session
id and stores the durable cursor + the last reply address per session. A
crash or serve restart resumes each followed session from its stored seq:
replayed events advance the cursor but are NOT re-posted to the channel,
while still-open permission asks come back through `pendingAsks` and are
re-presented. SIGTERM stops accepting, closes the socket, and exits —
cursors are already on disk.

## Files

```
bridge.php            daemon entrypoint (+ `creds` helper)
selfcheck.php         offline fixture + unit battery and the live-serve lane
config.sample.json    copy → config.json, edit, run
src/                  ChannelBridge\ classes (autoload.php pulls candy-code's vendor)
```

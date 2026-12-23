# candy-msteams

Microsoft Teams channel bundle for `candy-code serve`. A Teams personal chat,
group chat or channel conversation becomes a served session: Microsoft posts
activities to your serve over a webhook, the bundle validates the Bot
Framework token itself, and replies go back through the activity's
`serviceUrl`. Policy lives in the user-tier `channels.msteams` settings;
credentials live only in the 0600 channels store.

This guide is written from the code. Anything the code cannot confirm (Azure
portal labels, tenant policy, Teams client behaviour) is marked
**verify in your tenant**.

Original work: this bundle has no upstream port, so it carries no `Mirrors charmbracelet/...`
citation. It is a channel plugin for `candy-code serve` and sits outside the 42 + 22 package matrix
in `docs/MATCHUPS.md`.

## Contents

1. [Requirements](#requirements)
2. [Azure Bot resource: single-tenant or multi-tenant](#azure-bot-resource-single-tenant-or-multi-tenant)
3. [App registration: app id and client secret](#app-registration-app-id-and-client-secret)
4. [Messaging endpoint](#messaging-endpoint)
5. [Credentials store](#credentials-store)
6. [Enable the channel](#enable-the-channel)
7. [Teams app manifest](#teams-app-manifest)
8. [Resource-specific consent (RSC) for channels and groups](#resource-specific-consent-rsc-for-channels-and-groups)
9. [Allowed IDs: aadObjectId vs 29:… ids](#allowed-ids-aadobjectid-vs-29-ids)
10. [Access, groups and mentions](#access-groups-and-mentions)
11. [Pairing and approvers](#pairing-and-approvers)
12. [Access control](#access-control)
13. [Commands](#commands)
14. [Streaming replies](#streaming-replies)
15. [Proactive notify](#proactive-notify)
16. [Local testing with a tunnel](#local-testing-with-a-tunnel)
17. [Language](#language)
18. [Settings reference](#settings-reference)
19. [Troubleshooting](#troubleshooting)

## Requirements

- PHP 8.3+ and a candy-code build that ships the `channels.msteams` settings
  reader. The bundle refuses to start (with a log line) on an older host — the
  host logs the refusal at load, since the contract check lives in candy-code's
  `BundleChannelLoader`, not in this bundle's boot path.
- An Azure subscription where you can create a Bot resource and an app
  registration (verify in your tenant: the portal flow changes over time).
- A public HTTPS address that reaches your serve's `/channels/msteams/…`
  path (a reverse proxy or a tunnel, see [Local testing](#local-testing-with-a-tunnel)).

## Azure Bot resource: single-tenant or multi-tenant

Either registration type works. The bundle keeps two tenant values apart:

- **`tenantId`** is always your **Directory (tenant) ID** GUID. It is the
  tenant floor: an inbound activity whose conversation tenant differs from it
  is refused before anything reads it (`msteams_tenant_refused`).
- **`authTenant`** (optional) is the authority the bot token is minted against
  (`login.microsoftonline.com/<authTenant>/oauth2/v2.0/token`). When it is
  absent the authority is `tenantId`.

Pick the row that matches how the bot was registered:

| Registration | Where it is made | `tenantId` | `authTenant` |
| --- | --- | --- | --- |
| Single-tenant Azure Bot | Azure portal, Azure Bot resource, type *Single Tenant* | your directory GUID | omit |
| Multi-tenant | Teams Developer Portal (Tools → Bot management), or an Azure Bot of type *Multi Tenant* | your directory GUID | `botframework.com` |

Bot Framework expects a multi-tenant bot's outbound token from the shared
`botframework.com` authority and refuses one minted in your own directory, so
such a bot without `authTenant` receives messages but every reply fails. The
Entra app registration's **Supported account types** says which you have:
*Multiple organizations* is multi-tenant. (The rule is Microsoft's; confirm
with a test message in your tenant.)

The Teams Developer Portal route needs no Azure subscription: *New bot*
creates the app registration and the Bot Framework registration together,
with the Microsoft Teams channel already on. Set the endpoint under
*Configure* and create the secret under *Client secrets*.

`tenantId` must be the directory GUID (8-4-4-4-12 hex). The bundle refuses to
start on `common`, `organizations`, a domain name, or any other non-GUID
value, and the channel boots no account when the tenant is empty (the log
names `no_usable_accounts`). `authTenant` accepts only a directory GUID or
`botframework.com`; anything else also refuses the start.

## App registration: app id and client secret

The Bot resource has an app registration behind it. You need:

- **Application (client) ID**: the `appId`. The bundle requires the inbound
  JWT `aud` to equal this value, and it is also the bot's identity in
  Teams (`28:<appId>` in member lists).
- **Client secret**: the `appPassword`. The bundle sends it in a
  client-credentials exchange (`client_id` + `client_secret`, scope
  `api.botframework.com/.default`). **Certificates are not supported by this
  bundle**: there is no certificate field in the store and no certificate
  grant in the token code. Create a client secret, and rotate it by writing a
  new value into the store.

## Messaging endpoint

Set the bot's messaging endpoint to:

```
https://<your-public-host>/channels/msteams/api/messages
```

The path is `/channels/msteams` followed by `transport.webhookPath`
(default `/api/messages`). The serve's `/channels/` mount hands the whole
request to the bundle, which answers `404` for any other path and `405` for
anything but `POST`. The endpoint must be HTTPS; Microsoft will not post to plain HTTP.

Request bodies over **1 MiB** are refused with `413` before any parsing (log
`channels.msteams.webhook_body_too_large`, size only). The v1 posture is
"no inline attachment bytes": media arrives as URLs the bundle fetches, so a
post big enough to trip this cap is not something Teams sends in normal use.

## Credentials store

Credentials live in `~/.candy-code/channels.json` (the trusted config
directory). This bundle ships no command that writes the Teams triple, so
create the file yourself:

```json
{
  "version": 1,
  "platforms": {
    "msteams": {
      "accounts": {
        "default": {
          "appId": "<application (client) id>",
          "appPassword": "<client secret value>",
          "tenantId": "<directory (tenant) id>",
          "authTenant": "botframework.com"
        }
      }
    }
  }
}
```

Drop the `authTenant` line for a single-tenant bot (see
[the table above](#azure-bot-resource-single-tenant-or-multi-tenant)).

Then `chmod 600 ~/.candy-code/channels.json`. The bundle refuses a store that
any other user can read, and writes its own pairing data back through a
0600 rename. The three required values are all-or-nothing per account: a
partial triple is treated as no account, and `authTenant` alone never
completes one.

Environment fallback, default account only, store wins:
`MSTEAMS_APP_ID`, `MSTEAMS_APP_PASSWORD`, `MSTEAMS_TENANT_ID`, plus the
optional `MSTEAMS_AUTH_TENANT`. Prefer the store.

Additional accounts go under `accounts.<name>` in the same store, and may
override policy under `channels.msteams.accounts.<name>` in settings.

## Enable the channel

Policy goes in the **user** config, `~/.candy-code/config.json`, under
the key `channels.msteams`, written in one piece with its dot. The project tier cannot set it: a checked-out repository
cannot widen a channel's reach. The bundle is dark until `enabled` is `true`.

```json
{
  "channels.msteams": {
    "enabled": true,
    "access": { "dmPolicy": "pairing" },
    "approvals": { "approvers": ["<aadObjectId of an approver>"] }
  }
}
```

Restart `candy-code serve` after editing (settings are read when the channel
starts). The start log names the posture
(`channels.msteams: disabled posture, nothing started` when off).

## Teams app manifest

Build a Teams app package (`manifest.json`, a 192×192 colour icon `color.png`,
a 32×32 outline icon `outline.png`, zipped together). The parts that matter here:

- `id` and `botId`: both your **application (client) id**.
- `bots`: one entry with `"scopes": ["personal", "team", "groupchat"]`. These
  are the three places the bundle serves: personal chats, group chats and
  team channels.
- `commandLists` (optional): the text commands are typed as messages, so
  this only adds autocomplete in the compose box. Example entries: `help`,
  `status`, `cost`, `new`, `stop`, `model`, `queue`, `approve`, `pair`.
- `permissions` and `validDomains`: see the next section. Use the current
  manifest schema version (verify in your tenant).

Sideload the package for yourself or publish it to your org's app catalogue
(verify in your tenant: the admin path depends on your Teams policies).

## Resource-specific consent (RSC) for channels and groups

Personal chats need no RSC. For **team channels and group chats** the bundle
expects to read conversation messages that do not mention the bot only when
the app holds the RSC permission `ChannelMessage.Read.Group` (verify in your
tenant that the permission is granted in the manifest and by an admin).

If that consent is **not** granted, set `groups.degraded` to `true`. The
bundle then forces mention-only in every group (`degraded` is the declared
posture, docs/SPEC.md §8.3 in the code's comments), so it does not depend on the consent
being present. The bundle does not use any other RSC permission in the code
paths reviewed here; anything beyond that is a verify-in-your-tenant item.

Media from Microsoft Graph (SharePoint or OneDrive links) is **not**
fetched: those attachments are refused with a note in the prompt, because
they need delegated consent this bundle does not request.

## Allowed IDs: aadObjectId vs 29:… ids

`access.allowFrom`, `groups.rows.<conversationId>.allowFrom`,
`approvals.approvers` and the pairing store all compare the same thing: the
sender's id, read as `from.aadObjectId` when the activity carries it, and
`from.id` otherwise.

- **`aadObjectId`** (a GUID) is the stable Entra object id. Prefer it.
- **`29:…`** is the Bot Framework user id. It is what `from.id` carries when
  no `aadObjectId` is present. It is specific to this bot, so the same person
  has a different `29:` id for each bot.

The easiest way to find an id is the pairing list. A user who DMs the bot
with pairing on gets a code, and an approver running `/pair` in a direct
message sees `<CODE> — user <id>`. That `<id>` is exactly the value the
allowlists compare. With `dmPolicy: "allowlist"`, put it in `access.allowFrom`
to admit that user without pairing. Under `dmPolicy: "pairing"`, `access.allowFrom`
is not consulted; only paired users pass.

## Access, groups and mentions

- **Direct messages** follow `access.dmPolicy`: `pairing` (default), `allowlist`
  (pairing store plus `access.allowFrom`), `open`, `disabled`, or `directory`: everybody
  whom [access control](#access-control) lets in, and nobody while that is off.
- **Group chats and channels are blocked by default.** A conversation is
  served only when it has a `groups.rows.<conversationId>` row, or when
  `groups.groupPolicy` is `open`. The `conversationId` is the `conversation.id`
  on the activity (`19:…@thread.v2` style for channels and group chats).
  If you @-mention the bot in a conversation it does not serve, it answers
  **once** with that conversation's full id — copy that into a
  `groups.rows` key. The reveal is once per conversation per process; a
  non-mention blocked message is never answered. With access control on, the id
  goes to the log instead (`msteams_group_not_enabled`).
- Per row: `policy: "disabled"` closes it; `requireMention` (default `true`)
  decides whether a plain message needs an @mention; `allowFrom` (new, see
  below) restricts who may prompt.
- `access.ignoreOtherMentions` (default `true`) drops messages that mention
  somebody other than the bot.
- `access.allowBots` (default `"mentions"`) decides whether another bot's
  messages count. It is a **string setting**, compared exactly and
  case-sensitively: `"true"` admits other bots, `"mentions"` admits a bot only
  when its message also mentions us, `"false"` refuses bots. The bot never
  answers its own messages. Quote the value: an unquoted JSON `true` arrives
  as the string `"1"`, matches none of the accepted spellings, and falls to
  the strictest reading — no bot is ever counted, not even on a mention.

Example: one channel, mention-only, and only two people may prompt there.

```json
{
  "channels.msteams": {
    "enabled": true,
    "groups": {
      "groupPolicy": "allowlist",
      "degraded": false,
      "rows": {
        "19:<channel-thread-id>@thread.v2": {
          "policy": "allowlist",
          "requireMention": true,
          "allowFrom": ["<aadObjectId A>", "<aadObjectId B>"]
        }
      }
    }
  }
}
```

`allowFrom` on a group row: unset or an empty list means anyone in the
conversation may prompt, as before. A non-empty list means only those ids may
prompt there, including commands and card answers. Commands from anyone else
get no reply.

## Pairing and approvers

With `dmPolicy: "pairing"`, an unpaired person who DMs the bot gets a notice
with an 8-character code (valid one hour, at most three pending at a time,
one reminder per hour). Nothing they write reaches the model until paired.

An **approver** pairs them, in a direct message with the bot:

```
/pair            list pending codes and the user ids they belong to
/pair approve <CODE>
```

`/pair` answers only approvers, and an empty `approvals.approvers` roster answers
nobody. In a group, `/pair` names no code and tells you to use a direct message.

With a roster, only the people on it can answer a tool approval. An answer by
anyone else, from the card or with `/approve`, is ignored: the request stays
open for an approver, and the person is told once that it is not theirs.

An approval shows the whole call or does not offer to allow it. If the call is
too long for one message, or a secret was taken out of it, the prompt says so
and offers only Deny: allow it in the session itself. *Always* appears only with
what it covers. Letters that could pass for others are written as `\uXXXX`,
and that includes the Turkish `ı` and short words made only of letters that look
Latin, such as the Russian `как` or the Greek `και`.
`/approve` follows the same rule, and an ask you have not
been shown where you write is shown there first; send the line again to answer it.

## Access control

Everything above decides whom the bot answers. Whoever gets an answer can use everything the bot
can. `authorization` changes that: the bot asks your own user directory about each person, and every
message, command and click runs under the rights of whoever sent it.

- [docs/ACCESS.md](docs/ACCESS.md): how to set it up, step by step
- [docs/SECURITY.md](docs/SECURITY.md): what it doesn't protect against
- [Access control for chat users](https://github.com/detain/sugarcraft/blob/master/sugar-plugins/docs/AUTHORIZATION.md): all settings

It is off by default, and nothing changes while it is.

## Commands

Typed as messages (a leading `@bot` mention is stripped first).

| Command | What it does |
| --- | --- |
| `/help` | Lists the commands. |
| `/new` | Starts a fresh session for this conversation. |
| `/stop` | Cancels the running turn. |
| `/status` | Session id, state, queue mode, queued prompts, and approvals awaiting an answer. The model line appears only if the host reports one. |
| `/cost` | Spend the host reports for this session, or `Cost: not reported.` |
| `/queue <text>` | Queues a prompt behind the running turn. |
| `/model [name]` | Runs the session's `/model` command. |
| `/approve <askId> [once\|always\|deny]` | Answers a tool approval in chat. |
| `/pair` | Pairing, approvers only. |
| `/whoami` | Who the bot takes you for and what you may do. Only with [access control](#access-control). |

In a group, commands follow the same door as prompts: the conversation must be
served, and `requireMention` applies.

With access control, everybody who is let in may use `/help`, `/whoami` and `/status`, and `/stop` for an answer to
themselves. The others need to be listed in one of the person's profiles, and so does `stop` for stopping what runs
for somebody else.

## Streaming replies

`streamReplies` (default `false`) posts `working…` when a prompt is admitted,
then edits that message in place with the elapsed seconds, at most once every
two seconds, and finally replaces it with the reply. Long replies are chunked
as before; the first chunk replaces the placeholder, the rest post as new
messages. If an edit is refused, the reply posts as a new message instead. A
turn that ends without a reply edits the placeholder to `No reply was produced.`
The placeholder belongs to the message that opened it: what a command somebody
else sends meanwhile answers is a message of its own.

With it off (the default), each reply is one or more posts, as before.

The output of a `!` line, and the answer to a command that had to wait, arrive
the same way and are visible to everyone in the conversation. Output longer than
40 lines or 4000 characters is cut, with a note.

## Proactive notify

`MsTeamsChannel::notifyConversation(array $conversationRef, string $text)`
posts into a conversation the bot has already served. The reply address is
the one the bot stored on its last inbound there. The caller's `serviceUrl` is
ignored. An unseen conversation is refused. The text gets the same redaction
and chunking as a reply.

The host call site for background-job completion is **not** part of this
bundle. It needs a candy-code host change to call this method.

## Local testing with a tunnel

1. Run `candy-code serve` locally with `channels.msteams.enabled: true`.
2. Start a tunnel to the serve's HTTP port (any HTTPS tunnel tool). Point the
   bot's messaging endpoint at `https://<tunnel-host>/channels/msteams/api/messages`.
   The tunnel is HTTPS, so no insecure flag is needed for Microsoft's own
   traffic.
3. Keep `transport.insecureLoopbackProxy` **off** unless you are faking
   Microsoft's endpoints on loopback. That flag only lets an `http://` loopback
   proxy stand in for `transport.authBaseUrl`, `transport.jwksUrl` or a
   `serviceUrl`. It never applies to the tunnel. An offline signing-key roster
   can instead be given as a `file:///` path in `transport.jwksUrl`.

Note that a reverse proxy or tunnel makes every request arrive from the proxy's
address. The webhook limiter is per remote address (see troubleshooting).

## Language

The bundle owns its catalog. Delivered chat copy routes through `Lang::t()`
over the `channels.msteams.*` key family in `lang/`, a plugin-owned catalog
loaded through `SugarCraft\Plugins\Lang`, mirrored across all twelve locales and
checked by `tests/I18n/LangParityTest`.

The group reveal notice, the approver pairing replies, the approval card and
expiry text, the `[skipped: ...]` media notes and the refused-prompt notice are
catalog keys too. `tests/I18n/UserFacingLiteralGuardTest` keeps them there: it
token-scans `MsTeamsAccount.php`, `ConversationRouter.php` and `AccessDoor.php` and fails on a
prose literal that is not inside a `->log->` call, the `NoSessionIdException`
constructor, or the `RuntimeException` rejection of `deliver` and
`notifyConversation` in `MsTeamsAccount.php` (host-facing, never shown in chat).

Boot and log lines are deliberately content-free English: event names and
account labels, never message bodies or secrets.

## Settings reference

All keys live under `channels.msteams` in `~/.candy-code/config.json` (user
tier only). Defaults are what the code uses when a key is absent. Note before
auditing this table against the source: the `approvals.*` presentation gate —
`enabled`, `target`, `sessionFilter`, `agentFilter` — is honored by the shared
plugin core (`SugarCraft\Plugins\Bridge\ConversationRouterCore` in
`sugar-plugins`), which this bundle hands its `approvals` config to at boot;
`target`, `sessionFilter` and `agentFilter` have no reader inside this
bundle's `src/` at all, while `approvals.approvers` is read here as well as
re-checked in the core on every answer. `approvals.ttlMinutes` runs the other
way: its only reader is this bundle (`MsTeamsAccount::approvalTtlSeconds()`),
and the core never reads the key — it contributes only the clamp ceiling
(`AskExpiry::ASK_EXPIRY_SECONDS`) the card window self-limits to. These are
live settings, not dead keys — grepping only the bundle misses the first
group, grepping only the core misses `ttlMinutes`.

| Key | Default | Notes |
| --- | --- | --- |
| `enabled` | `false` | Must be exactly `true`. |
| `access.dmPolicy` | `pairing` | `pairing`, `allowlist`, `open`, `disabled`, `directory` (whom access control lets in; nobody while it is off). |
| `access.dmScope` | `per-peer` | `main`, `per-peer`, `per-channel-peer`, `per-account-channel-peer`. With `main` all DM senders share one session, and a late answer or an approval goes to whoever wrote last: only for people who may read all of it. |
| `access.allowFrom` | `[]` | Ids allowed in DMs (see above). |
| `access.allowBots` | `mentions` | Strings, matched exactly: `"mentions"`, `"true"`, `"false"`. A JSON boolean is not read — `true` arrives as `"1"` and refuses all bots. |
| `access.ignoreOtherMentions` | `true` | |
| `access.respondWithoutMention` | `false` | Plain DM-style prompts in a served group without a mention. |
| `access.botName` | `bot` | Name stripped from own mentions. |
| `groups.groupPolicy` | `allowlist` | `open` serves every group. |
| `groups.degraded` | `false` | Set `true` when RSC `ChannelMessage.Read.Group` is not granted. |
| `groups.rows.<conversationId>.policy` | `allowlist` | `disabled` closes the row. |
| `groups.rows.<conversationId>.requireMention` | `true` | |
| `groups.rows.<conversationId>.allowFrom` | unset | **New.** Per-user list for one group; unset or empty means anyone. |
| `streamReplies` | `false` | **New.** Progressive `working…` placeholder. |
| `ambient.enabled` | `false` | Exactly `true`: the next prompt in a served group carries the messages the bot was not addressed in. |
| `ambient.maxMessages` / `maxChars` / `maxAgeSeconds` | `20` / `500` / `3600` | How many messages, how much of each, and how old. Kept in memory only. |
| `threadContext.enabled` | `false` | Exactly `true`: a prompt in a channel thread carries the thread's earlier replies. Needs the Graph application permission `ChannelMessage.Read.All` with admin consent. |
| `outbound.typing` | `true` | |
| `outbound.textChunkLimit` | `3800` | Integer. Values below 100, or a non-integer, fall back to the default `3800`. |
| `outbound.maxLinesPerMessage` | `40` | |
| `media.maxMb` | `100` | Per-attachment cap. |
| `approvals.enabled` | `true` | `false` leaves `/approve <askId>` as the only answer path. |
| `approvals.target` | `both` | `dm`, `channel`, or `both`. |
| `approvals.approvers` | `[]` | Who may answer approvals and pairings. Empty: anyone may answer approve-once or deny; `always` needs a named approver; nobody can approve a pairing. |
| `approvals.ttlMinutes` | `30` | Clamped to the core's ask expiry. |
| `approvals.sessionFilter` / `agentFilter` | empty | Regex doors on which asks are presented. |
| `authorization` | off | Access control: `enabled`, `authorizer`, `identity`, `cacheSeconds`, `onRefused`, `rooms`, `profiles`, `defaultProfile`, `assign`. See [Access control for chat users](https://github.com/detain/sugarcraft/blob/master/sugar-plugins/docs/AUTHORIZATION.md). An error in it keeps the channel from starting, also while `enabled` is `false`. |
| `queue.mode` | `steer` | `steer`, `interrupt`, `collect`, `queue`. |
| `queue.debounceMs` / `queue.maxPending` | `500` / `20` | For `collect`. |
| `transport.webhookPath` | `/api/messages` | Under `/channels/msteams`. |
| `transport.authBaseUrl` | `https://login.microsoftonline.com` | Override needs https, or loopback with the opt-in below. |
| `transport.jwksUrl` | `https://login.botframework.com/v1/.well-known/keys` | Override needs https, loopback with the opt-in, or `file:///`. |
| `transport.insecureLoopbackProxy` | `false` | Allows `http://` for a loopback host only. |
| `accounts.<name>` | none | Per-account overrides, written flat: `dmPolicy`, `allowFrom`, `groupPolicy`, `groups` (the rows themselves), `ambient`, … The approvers can't differ by account: `approvals.approvers` is one list for the whole channel. `authorization` in an account keeps the channel from starting. |

A key nothing reads, at the top or inside a section or an account, is named once
at start as `channels.msteams.unknown_setting` in the channel log, without its value.
A message with other people's words in front of it (`ambient`, `threadContext`)
carries the lowest right to approve among all of them; the bot's own thread
replies count as nobody's. What begins like a command (`!…`, `/…`, `mcp auth …`)
goes to the host alone and as it was typed: what the others said waits for the
next message, and a file that was skipped is named in the chat instead of in the
text.

### Environment overrides

Two transport values can also come from the process environment, and they
**beat** the settings rows — a stray unit-file or container-env value
outranks the file on disk, deliberately, because these two exist for
deployment-time plumbing (a proxy sidecar, an air-gapped mirror), not for
per-conversation behaviour:

| Env var | Overrides setting | Same floor |
| --- | --- | --- |
| `MSTEAMS_AUTH_BASE` | `transport.authBaseUrl` | https, or loopback `http://` with `insecureLoopbackProxy`. |
| `MSTEAMS_JWKS_URL` | `transport.jwksUrl` | https, loopback with the opt-in, or a `file:///` path. |

The `file:///` roster form is for offline mirrors and test/dev (a blocking
roster GET inside the synchronous webhook door would otherwise stall a loop
that is, by construction, not running). Treat that file the way you would
treat Microsoft's signing keys: whoever writes it signs what the webhook
accepts. The auth base carries the app password on the wire and therefore
accepts no `file:` scheme.

## Troubleshooting

**Microsoft shows 401 on the messaging endpoint.** The bundle answers 401 for
a missing bearer or a token it refuses (log `channels.msteams.webhook_unauthorized`
with `why` set to `no bearer` or `token refused`). For a refused token, check:

- The token's audience must equal the **application (client) id** in the
  store. A bot with a different app id, or a store written with the wrong
  value, gets a 401 on every message.
- The issuer must be `https://api.botframework.com` or `https://botframework.com`.
- Token expiry applies, with a 60-second clock leeway.
- If the signing keys cannot be fetched, the log says
  `channels.msteams.jwks_roster_unavailable`. That is a network problem on
  the serve host, not a forged token. A cold `https://` roster is never
  fetched on the request path: every activity that arrives while the roster
  is cold is refused, one background dial is armed on the loop's next tick,
  and later asks see the populated roster — so a run of refusals at boot is
  the expected shape of a warming bundle, not a forged token. When that dial
  fails it logs `channels.msteams.jwks_roster_fetch_failed`; grep for that
  name for the fetch itself, while `jwks_roster_unavailable` names the 401
  it caused. The bundle keeps a 60-second negative cache after a failed
  fetch (`Jwt::ROSTER_FAILURE_SECONDS`) and refreshes known keys every
  5 minutes (`Jwt::ROSTER_REFRESH_SECONDS`). A `file:///` roster is a local
  read that stays inline, so it never refuses on a cold start.

**The bot receives messages but never replies.** Check, in order:

- The start log: `channels.msteams.no_usable_accounts` or
  `channels.msteams.account_without_credentials` means the store triple is
  missing or partial.
- `msteams_tenant_refused` means the conversation's tenant is not the
  configured `tenantId`. Use the same directory as the Bot resource.
- Messages arrive but every reply fails with `msteams_token_error` or a 401
  from the service URL: a multi-tenant registration is minting its token in
  your directory. Add `"authTenant": "botframework.com"` to the account.
- `channels.msteams ... tenantId is not a directory GUID ... refusing to start`
  means the stored or env `tenantId` is `common`, `organizations`, a domain, or
  malformed. Replace it with the Directory (tenant) ID GUID.
- `channels.msteams.serve_connected`: the in-process hello landed; the faces route
  through the serve from there on.
- `channels.msteams.serve_dial_failed`: the in-process hello to the serve was
  refused. The bundle redials on a ladder (0.25 s doubling, capped at 30 s).
- `channels.msteams.serve_giveup`: 60 hellos in a row were refused, so the bundle
  stopped redialling. Fix the serve side, then restart `candy-code serve`. A
  session is not created until the hello lands.
- `channels.msteams.serve_lost`: a landed serve session closed with the bundle's
  shutdown (`reason: disposed`). The bridge is in-process, so there is no
  half-open drop to observe: a landed hello stays live until dispose.
- The service URL. Replies go to the activity's `serviceUrl`, which must be
  HTTPS on a Bot Framework host (`botframework.com`, `smba.trafficmanager.net`,
  `msg.teams.microsoft.com`). Other hosts are refused before any token is sent
  (`msteams serviceUrl refused`).
- Bot token problems appear as `msteams_token_failed` or `msteams_token_error`:
  the client secret is wrong, expired, or belongs to another app.
- In a group, the conversation needs a `groups.rows` entry (or `groupPolicy: open`)
  and, by default, an @mention.

**429 errors.** There are two different sources.

- **Inbound (the webhook):** more than 30 requests in a burst, refilled at 30 a
  minute, per remote address. The bucket key is the `REMOTE_ADDR` server
  parameter the host hands the request (`getServerParams()['REMOTE_ADDR']`) —
  an identity supplied by the transport, never one read from the activity
  payload. Tenant scoping is a separate axis — the activity's conversation
  tenant is checked against the configured `tenantId`, never against a bucket
  key. The bundle parses no `X-Forwarded-For` or `Forwarded` header
  anywhere: the ship posture is a direct connection or a TLS-terminating
  tunnel. The refusal logs the bare event
  `channels.msteams.webhook_rate_limited` — the log entry carries no
  parameters — and answers the caller with an HTTP 429 whose `Retry-After`
  header is derived from the bucket's own outstanding debt (debt divided by
  the refill rate, rounded up, at least 1 and at most 60 seconds) instead of a
  stamped constant: with the built-in budget, a request shed the instant a
  burst drains the bucket waits the full 2 seconds one token needs to refill,
  a bucket already partway refilled waits proportionally less, and a slower
  refill setting would honestly wait longer. Behind a tunnel or reverse proxy
  every caller shares the proxy's address, so one busy chat can throttle the
  rest.
- **Outbound (Teams throttling the bot):** a `429` from Bot Framework is retried
  twice, honouring `Retry-After` up to 30 seconds (log `msteams_429`). After
  the last retry that chunk is not delivered, and the failure is logged as
  `deliver_failed`.

**Approval cards do not appear.** Check `approvals.enabled`, `approvals.target`
(a `dm` target hides cards in channels), and `approvals.sessionFilter` /
`agentFilter` — the gate that honors them is the shared `sugar-plugins` router
core (see Settings reference above). The same-chat fallback
`/approve <askId> once|always|deny` works whenever the ask is open.

**`/cost` says not reported.** The host sent no spend figure for the session.
The bundle does not estimate one.

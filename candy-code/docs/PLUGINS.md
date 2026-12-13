# Plugin bundles

A **plugin bundle** is a directory of Claude-format extension content —
skills, slash commands and agent presets in one folder, shipped and installed
as a unit. candy-code **reads** bundles. It does not install registries,
resolve dependencies, or run anything a bundle ships beyond the content its
existing loaders already understand. That reader-first boundary is the whole
page in one sentence. One surface a bundle may carry is still never executed:
its MCP declaration is declined for auto-start, by design and not pending
work. Two others — hooks, and in-process **channels** declared as manifest
entrypoints — do run, but only from bundles **you** have trusted by name. That
gate is documented below; what remains declined is, too.

## What a bundle is

A directory is a bundle exactly when it carries a manifest:

```
my-bundle/
├── .claude-plugin/plugin.json     (a bare plugin.json at the root is accepted too)
├── skills/<name>/SKILL.md         → the skill loaders
├── commands/<name>.md             → the slash-command pipeline
├── agents/<name>.md               → the agent-preset registry
├── hooks/…                        → registered only from bundles trusted by name
├── .mcp.json                      → DECLINED for auto-start, offered for import
└── plugin.json "entrypoints"      → channel/subscriber PHP, trust-gated
```

The manifest needs a `name`; `version` and `description` are shown where
displayed. A directory with no manifest is not a bundle and is passed over
quietly — that is what a `git` checkout of anything looks like from here. A
manifest that exists but will not parse is reported by name at launch: the
difference between "not a bundle" and "broken install" deserves a line.

## Where bundles come from

Three roots are scanned, and each bundle carries the tier its root implies:

| Root | Tier | Trust |
|---|---|---|
| `<project>/.candy-code/bundles/` | `project` | confined to the checkout, exactly like a cloned `.claude/skills` tree |
| `~/.candy-code/bundles/` | `user` | the destination `candy-code bundles install` writes to; a bundle directory may be a symlink into home, but its manifest must resolve inside that bundle (see below) |
| every `pluginPaths` entry | `user` | the operator's explicit word: a listed path is trusted as given, and may be either one bundle or a container of bundles |

A bundle whose path resolves outside the tree it was found in (a project
symlink pointing at someone else's home, say) is refused, named, and reported
through the same launch-refusal channel as every other project-tier escape.

A bundle's manifest is held to the same rule wherever the bundle sits. A
`.claude-plugin/plugin.json` (or bare `plugin.json`) that is a symbolic link
resolving outside its bundle directory refuses that bundle: discovery skips it
and reports a launch warning naming the link, and `candy-code bundles install`
names the same link and installs nothing. A link inside a bundle that points
back into the bundle is still fine.

`pluginPaths` lives in your user config and is user-tier only — a checked-out
repository cannot add to it. See [SETTINGS.md](SETTINGS.md).

## What each surface does

Bundles **map onto the existing loaders** rather than opening a parallel
plugin system, and a bundle's content lands at every loader's **lowest
precedence seat**: a plain `.claude/skills`, `.claude/commands` or
`.claude/agents` directory always beats a bundle's same-named entry, per tier.
For slash commands the beat is no longer a shadow: bundle rows are namespaced
`<bundle>:<cmd>`, so two bundles shipping the same file both
survive, and the flat spelling is admitted only while no other row claims it.

- **Skills** (`skills/<name>/SKILL.md`) load through the same discovery as
  every foreign skill and appear badged `[bundle]` in the skill listing, with
  their own colour token so a bundled skill is never mistaken for a native
  one.
- **Slash commands** (`commands/<name>.md`) ride the foreign-command
  discovery that already backs `.claude/commands` — same frontmatter and
  `$ARGUMENTS` rules; rows are named `/<bundle>:<cmd>` with the flat
  `/<cmd>` kept only while unclaimed, so a `review.md` arriving in a second
  bundle replaces nothing. The `` !`cmd` `` form expands to a refusal instead
  of a shell, see the declined surfaces below and [COMMANDS.md](COMMANDS.md).
- **Agent presets** (`agents/<name>.md`) register like any other foreign
  preset; the file format is the Claude one by definition. A bundle preset
  loses a name collision to any plain foreign directory, then to the project
  tier as usual.

Everything the [precedence section of SKILLS.md](SKILLS.md) says about
shadowing applies per-surface; the bundle badge is how you tell which side of
a shadow you are looking at.

## Channels, subscribers, and trust-gated hooks

A bundle's `plugin.json` may name PHP files under an `entrypoints` key,
grouped by kind. Nothing is ever globbed or sniffed: a file that no manifest
names, by kind, cannot load. The kinds that run today:

- **`channel`** — a class implementing `ChannelInterface`: it is loaded
  in-process, `start()`ed with a small context (its bundle and channel name,
  the project root, the event loop, a log-line writer), and `dispose()`d when
  a serve process shuts down. A channel that also implements
  `AcceptsHttpRequests` receives HTTP requests under `/channels/<name>/…` —
  the one URL namespace plugin channels live in, deliberately outside
  `/api/`. The **channel owns its own signature verification and rate
  limiting** for those routes: candy-code hands it the request and nothing
  more, the same doctrine the built-in webhook receiver follows. An unknown
  name under the prefix answers 404; after shutdown the surface answers 503.
- **`subscriber`** — a channel that also implements
  `SubscribesToSessionEvents` is fed every event of every session the process
  serves, including message text and streaming deltas: a richer view than the
  content-free `webhooksOut` envelope, by design. An envelope that cannot
  survive a JSON round-trip is refused at the door rather than delivered
  lossy.

Two refusals are structural, not configurable. A named class that fails to
instantiate, or is not a channel, is refused with a logged reason; and a
channel name that collides with a built-in or with another accepted bundle is
**refused, never overridden** — names are unique across the registry, and the
`candy-code` and `builtin` bundle namespaces are reserved against plugins.

All of this sits behind one setting: `trustedBundleChannels`, a list of bundle
names read **only from your own user-tier config file** — a checked-out
project can never add to it, and it applies at the next launch
([SETTINGS.md](SETTINGS.md)). Safe mode answers the empty list before any
file is read at all, so `--safe-mode` loads zero plugin code by construction.

Naming a bundle is necessary, not sufficient. Even for a trusted bundle:

1. **First sight is quarantine, keyed by path.** An entrypoint *path* never
   seen before is *listed* at launch and loaded only at the **next** launch,
   so a manifest that adds a new entrypoint under a trusted name cannot smuggle
   new code in silently. The seen-ledger lives in `~/.candy-code/channels.json`,
   mode 0600, and records paths only, never bytes. A rewrite of a file at a path
   already on the ledger is not listed again and loads without a quarantine
   stop. Who can make one depends on how it is written. An in-place write by
   another account needs group write on the file itself. A replace-by-rename by
   another account is refused by the owner check (item 2) when the posix
   extension is available, and loads only without it, from a directory another
   account can write (group-writable, or owned by that account). A rewrite by
   your own account loads everywhere. That gap is open.
2. **The bytes must be private.** The file and its directory must be
   not world-writable and, when the posix extension is available, owned by
   your account, or the entry is refused. A trusted name records who consented;
   it says nothing about the file being intact.
3. **Only a user-tier copy can use the name.** Trust is never inherited by a
   project-tier bundle (one under `<repo>/.candy-code/bundles`). A project copy
   that carries a trusted name has its channel and hook content refused, and
   the launch says so; its commands, skills and agents still load, as they do
   for any project bundle. When a user-tier and a project-tier bundle share a
   name, the user-tier copy is the one that loads and the project copy is
   skipped with a warning, trusted or not. The skipped copy's commands, skills,
   agents and hooks do not load either, so a user-tier copy that lacks one of
   them hides it; to keep the project copy's content, move that copy under a
   different name.

**Bundle hooks ride the same gate.** A user-tier bundle named in
`trustedBundleChannels` gets its `hooks/` files registered through the
ordinary hook pipeline — same containment and private-bytes checks, and a
broken hook file refuses *itself* with a notice while the launch continues.
Unlike channels, hook files are not entry-quarantined in this first phase:
the typed, user-tier name list *is* the consent. Everything else about hooks
is still declined, exactly as before, for every bundle you have not named.
One list gates both surfaces, so the audit you do before adding a name is
the whole decision: that bundle can run code in-process and react to every
session event. The notices at launch exist to keep that decision visible.

### Worked example: the `sugarcraft/candy-discord` bundle

The reference bundle shipped in this repository — source at `candy-discord/`,
installed at `~/.candy-code/bundles/candy-discord` — declares one `channel`
entrypoint. Installing it exercises every rule above:

1. Place (or `bundles install`) the directory at `~/.candy-code/bundles/candy-discord`,
   add `"candy-discord"` to `trustedBundleChannels`, and launch once — the
   entrypoint is *listed*, not loaded. The second launch loads it.
2. The channel stays dark until `channels.discord` says otherwise: it is a
   user-tier Map (`enabled`, intent, DM/guild gates, queue mode, chunk and
   media caps, approval posture, slash deploy, per-account overrides — see
   [SETTINGS.md](SETTINGS.md)). Endpoint overrides are https/wss-gated:
    `transport.insecureLoopbackProxy` (default false) admits plaintext http/ws
    for a **loopback** host only — a local-proxy debugging aid, and with it on
    the bot token rides those requests in plaintext; non-loopback hosts stay
    https/wss regardless. The bot token never lives in settings: it
   lives in `~/.candy-code/channels.json` under `platforms.discord.accounts`,
   mode 0600, with `DISCORD_BOT_TOKEN` honored for the default account only.
    Guild traffic is gated by `guilds.groupPolicy` — default `allowlist`:
    nothing is served in a guild until a row names that guild. Endpoint env
    overrides (`DISCORD_API_URL`, `DISCORD_GATEWAY_URL`) are documented in the
    bundle README.
3. It calls the serve it runs inside through the host services the host
   injects, in process. No socket is dialled to the serve and no discovery
   record is read, so there is no new server surface, and
   `gen-protocol-schema --check` stays clean by construction. Chunking,
   redaction, and prompt-fencing happen in the bundle, never in a model loop.
4. Unpaired DM senders receive an expiring pairing code (8 glyphs, one
   hour, at most three pending); an approver answers `/pair grant <code>`
   (or the text spelling; `/pair approve` is a deprecated alias), which writes the allowlist into the same 0600
   store. Codes are registered as redaction secrets, so they never echo into
   transcripts or logs.
5. Approvals surface as message buttons only for the configured approvers;
   the roster check runs server-side in the bundle's router, and the button
   list is a courtesy filter. `approvals.approvers` is EMPTY by default: with
    no roster, any paired user who can speak in the ask's own conversation may
    answer `once` or `deny` (`always` is refused until a roster exists), and
    the bundle logs one content-free `approvals_open_roster` warning at
    startup — set the list to gate who may answer. With `approvals.enabled` false (or where a
   button cannot render) the ask falls back to a same-chat `/approve <id>
   [once|always|deny]` line — never a silent bypass. A channel bundle's
   approval contract carries the three universal verdicts (allow-once /
   allow-always / deny); rule-saving and deny-with-reason are TUI-only
   today. The full chat command table lives in the bundle README.

### Worked example: the `sugarcraft/candy-msteams` bundle

`candy-msteams/` ships beside it with the same single `channel` entrypoint —
but Teams is the INVERSE transport: Microsoft POSTs at the daemon instead of
the bot dialing out. Everything above still rules the install (first launch
lists, second loads, dark until enabled); what differs is trust and plumbing:

1. Inbound is the Bot Framework webhook, mounted at
   `/channels/msteams/api/messages` (`transport.webhookPath` renames the
   tail). Bot Framework JWT validation TERMINATES inside the bundle — the
   daemon router never speaks Bot Framework — and a refused bearer costs a
   401 that names nothing beyond `unauthorized`.
2. The Azure Bot triple (`appId`, `appPassword`, `tenantId`) rides the same
   0600 `channels.json` store, with an optional `authTenant` token authority
   (`botframework.com` for a multi-tenant registration); `MSTEAMS_APP_ID`,
   `MSTEAMS_APP_PASSWORD`, `MSTEAMS_TENANT_ID` and `MSTEAMS_AUTH_TENANT` are
   honored for the default account only.
3. Outbound posts activities to the stored `serviceUrl` conversation
   reference over https-only plumbing (the loopback opt-in included), and
   replies expire — the bridge's durable state is keyed by the session
   grammar in its own sidecar, never by the live request.
4. DM pairing re-states the shared law — 8 glyphs, one hour, at most three
   pending, codes redacted everywhere but their one notice and an approver's
   direct-message `/pair list`. `/pair list` and `/pair approve` need the
   approver roster (an empty roster answers nobody), and a group or channel
   `/pair list` names no code and asks for a direct message. Group chats and
   channel posts are BLOCKED by default: nothing in a group is served until
   a `groups` policy row names that conversation.
5. Approvals are adaptive cards with the same universal `/approve <id>
   once|always|deny` fallback; the approver roster is enforced server-side
   on both the card-invoke path and the text path — the in-card list is
   display only.
6. Graph-hosted media and file consent are a deferred phase: v1
   reads platform-hosted attachment bytes only and refuses a Graph url
   loudly rather than silently. `teams-meetings` is a separate plugin, not
   part of this bundle.

For development, Teams cannot reach a laptop: expose the webhook with
`devtunnel service http --port <port>`, an `ngrok http <port>`, or a
Tailscale Funnel URL, and point the Azure Bot's messaging endpoint at the
public https address plus the `/channels/msteams/api/messages` path. The
channel answers inside Microsoft's webhook timeout because the model's
answer never rides the request — the fast 200 is the whole contract.

## The declined surfaces

A bundle may ship things candy-code will not run. The first two declines fire
**once per session at launch**, naming the bundles affected, as ordinary
system rows in the transcript:

- **Hooks from bundles you have not trusted.** Their hook content is never
  registered — neither the `hooks/` directory, nor a `hooks` path declared in
  the manifest, nor an **inline `hooks` object** inside `plugin.json` (the
  declined-surface reader answers with the manifest path — `hooksPaths()`
  names where the hooks ride inside it — while the decline notice names the
  affected bundles). A user-tier bundle named in `trustedBundleChannels` reverses
  this for its `hooks/` files, through the gate described above; inline
  `plugin.json` hook manifests remain refused on every path, as their shape
  is not the accepted one yet. Lifecycle hooks execute arbitrary programs at
  every session event; the hooks that do run are declared in the project's
  own `hooks.yaml` under [HOOKS.md](HOOKS.md) trust, or come from a bundle
  you trusted by name — never smuggled in by a third-party folder.
- **`.mcp.json` — and its manifest twins.** A bundle's MCP declarations are
  never auto-started: neither a shipped `.mcp.json`, nor the manifest's
  `mcp`/`mcpServers` keys as path strings, nor an **inline `mcpServers`
  object** inside `plugin.json` (the declined-surface reader answers with
  the manifest path — `mcpFile()` names where that declaration lives —
  while the decline notice names the affected bundles).
  The only file `candy-code` starts servers from is the project root's
  `.mcp.json`, behind its trust gate ([MCP.md](MCP.md)). If you want a
  bundle's servers, read the file yourself and import deliberately:

  ```bash
  candy-code mcp import claude <path-to-bundle>/.mcp.json
  ```

  which prints a config block and writes nothing, exactly as it does for any
  other foreign MCP file.
- **Shell forms.** A `` !`cmd` `` inside a bundle's command file is refused at
  expansion — in the transcript, not by a launch notice. The tier the bundle
  happens to install under decides nothing, and `trustedProjectCommands` does
  not unlock it either (the [COMMANDS.md](COMMANDS.md) tier table
  carries the row). A per-origin opt-in is the planned follow-up. If those
  surfaces are unacceptable to you, the
  bundle is a stranger; deleting its directory takes it all back.
- **Script tools.** A bundle cannot contribute script tools at all: there is
  no bundle-side surface for them. A script tool is declared only by the
  person's own account directory (the ruling declined bundles
  explicitly), so its trust is the same subject the rest of the user tier
  has. No decline notice exists for this one because the surface does not.

## User script tools

A script tool is one small JSON file in the user tier's `tools/` directory
under `~/.candy-code` — the shape, the validation rules and the `user__`
prefix live in [PERMISSIONS.md](PERMISSIONS.md) and the tool list at launch.
What matters from the plugin side:

- every tool it declares reaches the model under the wire name
  `user__<name>`, and `user__*` is write-classed — it asks wherever a
  judgement is made ([PERMISSIONS.md](PERMISSIONS.md));
- the directory is read ONCE at launch; adding or editing a file takes
  effect at the next start, like the MCP roster;
- the project tier has no script-tool surface — a `tools/` directory inside a
  repository is never read, which is the same law that keeps a bundle's
  `.mcp.json` from auto-starting;
- bundles run their commands, skills and agents always; their hooks and
  channel/subscriber entrypoints only when a user-tier bundle is named in
  `trustedBundleChannels` (a project-tier copy of that name is refused); and
  MCP servers only through a declaration you imported deliberately.

## Installing and listing

```bash
candy-code bundles list                   # every bundle this directory sees,
                                          # per-surface counts and both declines
candy-code bundles install <path>         # copy a bundle directory into
                                          # ~/.candy-code/bundles/
candy-code bundles install <git-url>      # depth-one clone into the same place
candy-code bundles install <plugin>@<marketplace>
                                          # gated install from an added marketplace
candy-code bundles install <src> --project
                                          # into <root>/.candy-code/bundles/ instead, where <root>
                                          # is --root or the repository the directory is in
candy-code bundles marketplace add <path|git-url>
                                          # pin a marketplace catalog under ~/.candy-code/
candy-code bundles marketplace list       # the added rows and their pins
candy-code bundles marketplace remove <name>
candy-code bundles marketplace update [name]
                                          # re-clone, diff, move the pin
candy-code bundles update [bundle]        # re-install recorded bundles from their rows
candy-code bundles search <query>         # every catalog entry matching a needle
candy-code bundles recommend              # entries the project's own files point at
```

`list` answers without a provider, an API key or a terminal, and
`--output-format json` emits the machine document. `install` refuses anything
without a manifest, never overwrites (an existing name is an error, not a
backup prompt), and names the installed bundle after its manifest `name` when
it has one — a name beginning with a dot is refused, because discovery's glob
never sees a dot-named directory and an invisible install is worse than none.
Both arms land content-only trees: the copy skips every `.git` directory and
the clone sheds its own before the rename. A git clone runs as a bounded,
non-interactive child: `--depth 1`,
no tags, terminal prompts and askpass disabled, killed with its process group
if it overstays. Its destination is the bundle root the verb resolves: the user
root, `~/.candy-code/bundles/<name>`, by default, or the project root,
`<root>/.candy-code/bundles/<name>`, under `--project` (the clone's scratch
sits in that same root). Either way the name cannot traverse out of it.

Scope is kept exclusive. `install` also refuses a name that is already held in
the other tier (`cli.bundles.install.other_tier`), so one name never sits in
both the user and the project tier. `--project` refuses a launch directory that
is the home directory itself (`cli.bundles.install.project_is_home`), because
that directory names the user root and the install would silently land there
instead of in a project.

## Marketplaces

A marketplace is a directory whose `.claude-plugin/marketplace.json` names
itself and lists plugins, each with a source: a path strictly inside the
checkout, a `github` `owner/repo`, or a plain `https` git URL.
`bundles marketplace add` clones or opens such a source, reads the catalog,
resolves a full 40-hex commit for it, and writes one registry row under
`~/.candy-code/marketplaces.json`; remote checkouts land beside it under
`~/.candy-code/marketplaces/<name>/` with the `.git` stripped. A source with
no resolvable commit is refused outright — a marketplace nobody can pin is a
catalog every install from it would silently drift on.

That pin is the install gate. `bundles install demo@marketplace` only runs if
`marketplace` is a registered row with a pinned commit and an entry named
`demo`; otherwise it refuses with the sentence naming why. A gated install
stages exactly like a direct one (path copy or depth-one clone, both
content-only), then writes a provenance record
(`<bundle>/.candy-code-source.json`) naming the marketplace, the entry and
the commit — the row `bundles update` later refreshes against.

`bundles marketplace update` re-clones the row's source into a scratch beside
the old checkout, prints which plugins arrived and left the catalog, swaps
the checkout by rename, and only then moves the pin. If the catalog renamed
itself the update refuses — the registry name is the identity every install
record keys on. Local-path rows answer "update it in place" and do nothing
else. `bundles update` (with or without a bundle name) re-installs each
recorded bundle from its row: the old tree moves aside, the fresh tree lands
under the name, and the aside copy is removed last and without ever following
a link, so no upstream tree can aim a removal at your home directory. A
bundle whose upstream renamed itself is refused rather than re-keyed, and
bundles installed from a bare path or URL simply carry no record — the scan
answers that they were left alone.

`bundles update` keeps each bundle in the tier it occupies: a `--project`
bundle is re-installed into its project root, never moved to the user root. It
walks the owned home's bundle root and the project root (`--root`, else the
repository the working directory is in). Named, it refuses with `cli.bundles.update.ambiguous` when
the name sits in both tiers, and leaves both copies untouched. A project-tier
bundle that carries a marketplace record is refused by name
(`cli.bundles.update.no_home`) when this process has no owned home, because its
pin is recorded in the user registry; nothing is changed.

`bundles search <query>` and `bundles recommend` read the same catalogs and
write nothing: the first matches name, source, description, category and
keywords; the second scores catalog keywords against the signal words of the
project files sitting in the working directory (a `package.json` points at
the JavaScript-family keywords, a `Dockerfile` at the container family), and
never names an entry whose bundle is already installed. Both answer to
`--output-format json`.

And a booting `candy-code` in a project whose files match an added
marketplace's catalog prints one line — `Bundles matching this project:
name@marketplace, …` — once per project per marketplace pin; nothing is
installed. The once-per-pin stamp lives as the `launchRecommendations` key
inside `~/.candy-code/marketplaces.json`; the registry loader ignores it and
any later marketplace add/remove/repin drops it, re-arming exactly one fresh
row. Nothing is ever fetched to build it.

`marketplace remove` retires the row; its checkout directory stays on disk,
because deleting trees is not what a remove verb is for.

## See also

- [SKILLS.md](SKILLS.md) — discovery roots and precedence for skill content
- [COMMANDS.md](COMMANDS.md) — the slash-command file format bundles reuse
- [MCP.md](MCP.md) — what `.mcp.json` is, and what trusting one means
- [HOOKS.md](HOOKS.md) — the hook system trusted bundles join through the gate
- [SETTINGS.md](SETTINGS.md) — the `pluginPaths` key

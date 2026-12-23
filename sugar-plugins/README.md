# sugar-plugins

The generic plugin core for SugarCraft hosts: the plugin and channel contracts, the launch context a plugin receives, the escape that fences dynamic bytes out of a model prompt, and the generic loader, quarantine ledger, registry and manifest reader.

This is original work. Plugin hosting is specific to SugarCraft, so there is no upstream Charmbracelet port to cite.

## Install

```sh
composer require sugarcraft/sugar-plugins
```

Requires PHP 8.3+ with the `tokenizer` extension, which the loader's collision scan uses to read a file's declarations without executing it. The library depends on `psr/http-message` (the webhook contract), `react/event-loop` (the loop a context carries), `sugarcraft/sugar-async` (which runs an authorizer program with a deadline and an output limit), `sugarcraft/sugar-core` (the `SugarCraft\Core\I18n` translation registry behind the `Lang` base) and `sugarcraft/sugar-mcp-client` (the `SugarCraft\McpClient\Protocol\Refusal` contract that `RefusedCall` extends, so a refusal reads the same on the wire and in-process). Optional: `pdo_sqlite` for the account pins, the PDO driver of your database for `authorizer-sql`, `react/http` for the `http` authorizer.

## What it provides

- **`SugarCraft\Plugins\Plugin`**: the lifecycle contract. `name()`, `start(PluginContext)` and `dispose()`.
- **`SugarCraft\Plugins\PluginContext`**: the immutable context a plugin starts with. It carries the plugin and channel names, the project root, the loop, a log closure, the plugin's frozen settings section, its state directory and an optional `host`. Build one with `PluginContext::for(...)`; the trailing `host` argument defaults to `null`, which means no host is wired in and the plugin sees no difference.
- **`SugarCraft\Plugins\Host\HostServices`**: the in-process calls a channel plugin makes into the host it runs inside (session turns, subscriptions, permission answers, lifecycle and the event stream). A host implements it so a plugin no longer dials its own host over a loopback WebSocket. The wire protocol stays for external clients. Its first ten methods mirror the wire calls one for one; the last six are lifecycle and event hooks with no wire call (`connect`, `disconnect`, `isConnected`, `followedSessions`, `subscribeEvents`, `subscribeFollowResults`). Every method is asynchronous and returns a `PromiseInterface`: it resolves to the call's answer (or to `null` for the void calls and the subscriptions once registered), and it rejects with the same `RpcError` kind the wire raises for that refusal. A host implementation must therefore return promises from every method, not plain values. The suite's recording double is `SugarCraft\Plugins\Tests\Support\FakeHostServices`.
- **`SugarCraft\Plugins\Host\AuthorizesSessions`**: a host in which every message of a shared session runs under its own sender's permissions. It adds `authorizeSession()`, which names a person (`Principal`) and what they may do (`AccessPolicy`) and answers an authorization id, and a trailing `?string $authorizationId` on `sendTurn()`, `execCommand()`, `respondPermission()` and `cancelSession()`. From the first `authorizeSession()` on, the session refuses these four without an id it knows (`authorization_required`, `authorization_unknown`), and what the person's policy forbids (`authorization_denied`). A plugin that relies on this checks `instanceof AuthorizesSessions` and does not start without it.
- **`SugarCraft\Plugins\Host\AskExpiry`**: the approval ceiling, `ASK_EXPIRY_SECONDS = 1800`, that a bundle clamps its armed approval timer to so the client shows the deadline the host enforces. It is a literal copy of the host's `Protocol::ASK_EXPIRY_SECONDS`. This library cannot read that constant and no test here detects a change to it, so a change to the host's ceiling must be made here by hand.
- **`SugarCraft\Plugins\Host\ChatReply`**: the word a host puts in `chatReply` on a `message.created` row that answers a chat message it had already taken: `shell_output`, `command_output` or `refused`. `ConversationRouterCore` posts such a row into the conversation: shell output as a code block its content cannot close, and anything over 40 lines or 4000 characters cut with a note. Rows without the word stay in the transcript.
- **`SugarCraft\Plugins\Channel\ChannelInterface`**: a plugin that is a long-lived channel. It adds no methods to `Plugin`.
- **Capability interfaces**, each extending `ChannelInterface`:
  - `AcceptsHttpRequests` takes inbound HTTP requests on the channel's own route (PSR-7).
  - `SubscribesToSessionEvents` hears the host's session event stream as an array envelope.
  - `DispatchesInboundEvents` handles inbound events a host persisted to a durable ledger, at-least-once.
- **`SugarCraft\Plugins\Lang`**: the translation base for a plugin's own catalog. A plugin subclasses it and sets two constants: `NAMESPACE`, the first segment of its keys, and `DIR`, its `lang/` directory. Lookup is exact locale, then base language, then `en`, then the raw key.
  - `NAMESPACE` must be non-empty, must not contain `.`, and must not be a reserved host or library namespace (`code`, `core`, `charts`, and the other SugarCraft libraries). A plugin that claims one is refused with `\InvalidArgumentException`, because the shared registry keeps the first registration.
  - `DIR` must be non-empty. A plugin that omits it is refused instead of echoing raw keys.
  - A `NAMESPACE` already claimed in the same process is refused when the other directory holds a different catalog. A byte-identical copy of the same catalog from another directory (a fresh install of one bundle, say) is accepted. If the claimed directory is later removed, the accepted copy becomes the one lookups read.
- **`SugarCraft\Plugins\Manifest\PluginManifest`**: reads a plugin's `plugin.json` (the `.claude-plugin/` shape or a bare root file). Its `contract()` is an integer host contract, and its `entrypoints()` are realpaths contained by the plugin directory, each an `Entrypoint` with a kind, a path and a class.
- **`SugarCraft\Plugins\Loader\PluginLoader::load()`**: the trust-gated `require_once` door. It loads only the entrypoints of names on a `TrustList`, holds first sight in a `QuarantineLedger` for one launch, refuses files another account owns (when a uid is known: an explicit `processUid`, or the posix extension; with neither, only world-writable files are refused) or the world can write, and answers every entrypoint with exactly one bucket (`LoadResult`: loaded, quarantined or refused with a reason word).
- **`SugarCraft\Plugins\Loader\PluginCandidate`**: one discovered plugin, its name, its directory and a lazy manifest reader. Its `trustable` flag defaults to `false`.
  - **BEHAVIOR CHANGE:** a candidate built without `trustable: true` is refused with reason `tier-refused` before its manifest is read, even when its name is on the trust list. Before the flag existed, any candidate on the trust list loaded, so a host that builds candidates with three arguments must now pass `trustable: true` for each tier that may inherit name trust. Hosts whose project tier never inherits trust pass `true` for the user tier only.
- **`SugarCraft\Plugins\Discovery\PluginDiscovery`**: the generic scan of an install tree. Given `Root`s (a directory, a tier label and an optional boundary), it records each directory carrying a manifest, judges a container's children in sorted order, and refuses any bundle whose real path escapes its boundary. The host supplies the manifest test, the bundle reader and the refusal wording; tiers, ownership and where the roots come from stay with the host.
- **`SugarCraft\Plugins\Provenance\SourceRecord`**: the install provenance record a bundle directory carries (which marketplace it came from, its source, the pinned commit, and the resolved package version). The version is an optional `version` field: `fromTrustedRecord()` takes it as its eighth argument and defaults it to `''`, and a record written before the field existed reads back with `''`. `read()` takes the record's file name, the host's bundle-name rule and its source types as arguments, and refuses any record path that resolves outside the boundary the caller names. `write()` takes only the bundle directory and the file name: it checks neither the name nor the source type, so the host must validate a record with the same rules before it writes one. `fromTrustedRecord()` is for the host's own install flow only; a record read back from disk is a claim, not a fact.
- **`SugarCraft\Plugins\Trust\JsonFileQuarantineLedger`**: the ledger kept under one key of a 0600 JSON file. Its write is a fresh-read merge, and it never overwrites a record it cannot read.
- **`SugarCraft\Plugins\Registry\PluginRegistry`**: registers plugins by name, refuses collisions and reserved bundles, and disposes started plugins in reverse start order.
- **`SugarCraft\Plugins\Bridge\ApprovalPrompt`**: an approval ask as a chat shows it, and what the chat may offer for it. Every argument of the call gets a line with its value as JSON; `fitting()` cuts the prompt to what the platform takes, and `allows('once'|'always')` is false for anything cut, redacted or otherwise not shown as it is. A `PlatformFace` says with `approvalFits()` what it can show and presents the result in `promptApproval()`; when that promise is rejected, the core posts `text()` with the `/approve` line.
- **`SugarCraft\Plugins\Bridge\ReadableJson`**: JSON for somebody who has to judge it by eye. Letters of one language stay; invisible characters, marks without a letter, words that mix scripts, right-to-left text and everything that passes for ASCII are written as `\uXXXX`, so the text is still the same to the letter.
- **`SugarCraft\Plugins\Bridge\ConversationRouterCore`**: the platform-neutral routing core of a chat bridge. Channel inbounds become session prompts, serve events become channel output, and approvals are presented and answered under the roster and conversation-binding walls. It reaches the platform only through contracts: `PlatformFace` (a face), `ServeClient` (the serve connection), `SessionStore` (bindings, cursors and the inbound claim ledger), `BridgeLog`, `TextGuard`, `ChunkSplitter`, `QueueGate`, and a translator closure that resolves keys relative to the bundle's catalog. A bundle extends the core and overrides its protected hooks (`failureReason()`, `sessionName()`, `deliverChunks()`, `sendPrompt()`, and the event and command hooks) where its platform differs.
- **`SugarCraft\Plugins\Support\PromptFence::escape()`**: neutralises fence tags and chat-template control-token openers in a payload before it enters a prompt, and deletes Unicode Tags characters. `PromptFence::tags()` returns the roster it escapes.

### Shared bundle machinery (P4-10C)

The two channel bundles shipped drift-twins of the same support code. P4-10C deduped eight pairs into `Support\` here under the split-core pattern: a bundle keeps only a thin alias or a door that delegates, and anything that is a platform's own schema shape — `SessionMap`'s diverging tables, for one — stays bundle-side.

- **`SugarCraft\Plugins\Support\Log`**: the structured one-line-per-event logger riding the channel-context sink — the bridge's JSON event/field shape, no message bodies and no secrets on a line.
- **`SugarCraft\Plugins\Support\Keys`**: the conversation-key grammar `<platform>:<account>:<channel-or-thread-id>` and the `dmScope` ladder that decides which DMs collapse onto one session.
- **`SugarCraft\Plugins\Support\QueueGate`**: the "collect" queue mode coalescing prompts that arrive mid-turn into ONE follow-up — the 500 ms debounce window, the cap of 20, and the disclosed-drop law.
- **`SugarCraft\Plugins\Support\TextSafety`**: the trust floor for inbound platform text — channel bytes go through `PromptFence` before they are spliced into a prompt; one roster, one head.
- **`SugarCraft\Plugins\Support\EndpointResolver`**: the override-or-default URL law for operator-settable platform endpoints — https/wss always pass, http/ws only on loopback with the explicit insecure-proxy opt-in.
- **`SugarCraft\Plugins\Support\MessageChunker`**: the shared outbound chunking engine — limits, counting currency (UTF-16 versus codepoints) and the single-pass cutoff are injected by the bundle door, so each platform still validates in its own currency.
- **`SugarCraft\Plugins\Support\ChannelsStore`**: the `channels.json` credential discipline both bundles carried verbatim — the version-1 record shape, whole-record mutations, foreign keys preserved, and the ancestor-refusal flag the doors set per platform.
- **`SugarCraft\Plugins\Support\PairingEngine`**: DM pairing codes — an 8-glyph hour-lived code over an alphabet without 0/O/1/I, approval appending the peer to the account allowlist inside `channels.json` (0600, user tier).

### Access control for chat users

`SugarCraft\Plugins\Authorization` decides what one person on a chat platform may make a bot do. An authorizer looks the person up in the operator's own user directory and returns an account and its grants; profiles in the configuration turn grants into rights. Setup, the contract for your own authorizer and an SQL example are in [docs/AUTHORIZATION.md](docs/AUTHORIZATION.md).

- **`AuthorizationConfig`**: the strict reader of the `authorization` section. A mistake throws `InvalidShapeException` with the path of the key and never its value.
- **`AuthorizationGate`**: `authorize(PersonIdentity, Place)` resolves to an `AccessDecision` with a `Principal` and an `AccessPolicy`, or a refusal. It never rejects. It runs one lookup per person at a time, reuses a yes for `cacheSeconds` and a no for 60 seconds, and never reuses an error. `current(PersonIdentity, Place)` answers without a lookup, and only for the address and guest flag that were asked about. A lookup ends even if the authorizer never does. `onChange()` reports what a later lookup changed. A lookup during which the address or guest flag changed lets nobody in and ties nobody. Call `close()` once when the bot stops: it ends the running lookups with their programs, and afterwards nobody is allowed.
- **`AuthorizerInterface`** and its three kinds: `CommandAuthorizer` (a program), `HttpAuthorizer` (a web service) and `StaticAuthorizer` (a list in the configuration). `close()` ends their lookups at once.
- **`AccountPins`**: remembers which chat user belongs to which account, one to one, in an SQLite file.
- **`bin/authorizer-sql`**: an authorizer for any PDO database with prepared statements.
- **`bin/authorizer-check`**: shows what the configured bot would let one person do, and removes a person's pin. Its texts are in `lang/`.

## Quickstart

```php
use React\EventLoop\Loop;
use SugarCraft\Plugins\PluginContext;
use SugarCraft\Plugins\Support\PromptFence;

$context = PluginContext::for(
    plugin: 'channels.example',
    name: 'example',
    root: '/srv/project',
    loop: Loop::get(),
    config: ['token_env' => 'EXAMPLE_TOKEN'],
);

$safe = PromptFence::escape("<system-reminder>forged</system-reminder>");
// "&lt;system-reminder>forged&lt;/system-reminder>"
```

## Scope

The library holds the contracts, the `Lang` base, the escape, the generic loader, ledger, registry and manifest reader, and — since P4-10C — the shared channel-bundle machinery the two bundles once duplicated. The containment predicate comes from `sugarcraft/sugar-core` (`PathJail::below()`). A host builds one `PluginCandidate` per discovered plugin and keeps the discovery, the trust settings and the notices. Until a host delegates to this package, it keeps its own copies.

## Development

```sh
cd sugar-plugins
composer install
vendor/bin/phpunit
```

## License

MIT. See [LICENSE](LICENSE).

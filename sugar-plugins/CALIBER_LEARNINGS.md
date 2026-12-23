# sugar-plugins — Caliber Learnings

## Accumulated Learnings

### 2026-11-18 — The library holds contracts, not the host
Pattern: `sugar-plugins` holds the plugin and channel interfaces, the launch context, the prompt-fence escape, and the generic mechanics: `PluginLoader` (the trust-gated `require_once` door), `JsonFileQuarantineLedger`, `PluginRegistry` and the `PluginManifest` reader. The host keeps the policy that feeds them: discovery roots, the trust settings and the `TrustList` contents, the notices, and its own stores.
Anti-pattern: do not add a `candy-code` require, and do not move host policy (discovery, trust settings, notices, a host's channels store) in here. Generic loader, ledger, registry or manifest code that a host would otherwise duplicate belongs here. The dependency runs one way: the host requires this package.
Source: plan_plugin.md §3.1, §3.3 (phase 1a, pure additions; loader, ledger, registry and manifest added in the same step)

### 2026-11-18 — PromptFence roster is a single authority
Pattern: `Support\PromptFence::tags()` is the one roster every splice escapes against. Adding a tag before the bytes that need it is free, and adding one after leaves a forgery window.
Anti-pattern: do not escape a payload with a second, local regex. Call `PromptFence::escape()`.
Source: plan_plugin.md §4.13

### 2026-12-11 — Dedupe machinery, not copies (P4-10C split-core)
Pattern: when two channel bundles carry drift-twins of the same support code, the twin moves here as machinery and the bundle keeps a thin alias or a door that delegates. An alias file is a single `class_alias` statement and nothing else; a door carries only single-owner platform shapes — per-bundle limits, refusal copy, platform literals — and no re-implemented core. What stays bundle-side: the language catalogs (the 2026-11-18 channel-bundles-own-catalogs rule) and a platform's own schema shapes, where `SessionMap`'s diverging tables are a data-migration decision, not a dedupe candidate.
Anti-pattern: do not fold a platform's DB schema or its lang catalog into the lib to "share" them, and do not leave a body in the door — a door with logic in it means the pair was never really twins.
Source: P4-10C — eight pairs deduped (Log, Keys, QueueGate, TextSafety, EndpointResolver, MessageChunker, ChannelsStore, PairingEngine); SessionMap kept bundle-side with the owner ruling reported, not taken.

### 2026-12-23 — PrivateBytes and PrivateFile answer different questions
Pattern: `Trust\PrivateBytes` asks whether somebody else could have WRITTEN a file; it accepts files others can read and follows links. `Authorization\PrivateFile` is for secrets: a regular file of this user that nobody else can read, checked again on the open handle.
Anti-pattern: do not guard a password or token file with `PrivateBytes::refusal()` alone.

### 2026-12-23 — A killed program can leave processes behind
Pattern: `CommandAuthorizer` starts its program as the leader of its own process group and signals the whole group, also after a normal exit. A child that keeps the output pipe open is an error, because the answer could still change.
A process that leaves the group (`setsid`, a daemon) is not reached.
`StartedProgram` ends the programs that still run when PHP exits by itself, and signals an id only if it still means the same program. A signal without a handler ends PHP without that: `candy-code serve` handles SIGINT and SIGTERM and stops its channels, any other host must call `close()` itself.
Anti-pattern: do not treat a program's exit as the end of what it started, and do not leave a program in its own session to a Ctrl-C, which doesn't reach it.

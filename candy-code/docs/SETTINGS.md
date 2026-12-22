# Settings

Five files can contribute a setting. Two of them belong to you, two of them
arrive with a `git clone`, and the fifth belongs to whoever administers the
machine you are typing on — read-only for candy. That split is what every rule
on this page is about.

Everything here is implemented by `SugarCraft\Code\Config\LayeredSettings`
and read through `Bootstrap::readUserConfig()`.

## The five layers

Lowest precedence first. On a key present in more than one file, the **highest
listed** file wins. The rows run one to four across the files a person owns;
row five is the machine's, and it sits above all four.

| # | File | Whose | Read when |
|---|---|---|---|
| 1 | `<root>/.candy-code/settings.json` | the project's, meant to be committed | the root is listed in `trustedProjectSettings` **and** an entry point named it (see below) |
| 2 | `<root>/.candy-code/settings.local.json` | the project's, meant to be `.gitignore`d | same gate as #1 |
| 3 | `~/.candy-code/settings.json` | yours, hand-authored | whenever `$HOME` resolves and passes the ownership check |
| 4 | `~/.candy-code/config.json` | yours, partly **written by the CLI** | always — but see the two qualifications below |
| 5 | `/etc/candy-code/config.json` | whoever administers the machine — **read-only**: no candy-code write path targets it | always, and it outranks every file above, the session-saved values included |

**Layers 1 and 2 need a project root to have been *named*, not just trusted.**
`readUserConfig()` takes no `$root` argument and deliberately does not fall
back to `getcwd()` — the root is remembered by whichever entry point resolved
it (`chat()`, `app()`, `backend()`, `backendFor()`, via
`Bootstrap::useProjectRootForSettings()`). A subcommand that never resolves a
root — `candy-code models`, say — is **user-tier only even inside a trusted
checkout**. That is deliberate: deriving the root from the working directory
would take settings from wherever you were standing rather than from the
repository `--root` named.

**`<root>` is the repository, not the subdirectory you launched from** (audit
15d-13 (b)). `cd repo/src && candy-code` used to look for every `.candy-code/*`
file under `repo/src/.candy-code`, so a trusted repository's settings were
silently ignored one directory down. The `.candy-code/*` lookups — settings,
skills, rules (and `RULES.md`), commands, workflows, agent presets, hooks,
memory — and `.mcp.json` now walk up (`Support\ProjectRoot`):

1. the launch directory itself, when it holds `.candy-code/`, `.mcp.json` or
   `.git` — every launch that worked before resolves where it did;
2. otherwise, inside a git work tree (`git rev-parse --show-toplevel`, bounded
   at 2 s), the nearest directory up to the work-tree root that holds
   `.candy-code/` or `.mcp.json` — so a monorepo package keeps its own — and
   the work-tree root when none does;
3. outside any work tree, the launch directory. There is nothing to bound the
   walk with, and an unbounded one reaches `~/.candy-code`, which is *your*
   tier, not a project's. For the same reason a work tree rooted at or above
   your home directory (a dotfiles repository) is never walked.

The trust keys (`trustedProjectSettings` and the other three) are matched
against that same root, so the entry to write is the repository's path. The
**working directory does not move**: Bash, Read, Edit and the other tools,
hooks and spawned sessions still run in the directory you launched from.

**Layer 4 is not always `~/.candy-code/config.json`.** Two things move it (the managed file's path is fixed, and neither of them moves it):

- `--config <path>` repoints it (`Bootstrap::userConfigPath()`), and it moves
  **that file only** — layer 3 stays in `~/.candy-code`, deliberately, so a
  repository shipping a `crush.json` and a README saying
  `candy-code --config ./crush.json` cannot hand itself the user tier.
- when the home directory cannot be established at all, `HomeDirectory::path()`
  falls back to the system temp directory, so layer 4 silently becomes
  `<tmpdir>/.candy-code/config.json`. A real launch refuses before reaching
  that (`trustedConfigDirPath()` throws), so it only bites direct
  `readUserConfig()` callers such as the per-turn read.

Layer 4 is also only *partly* CLI-written: exactly two keys are ever written
through the chat's config-change door (`provider` and `theme` — see below),
and a third, `layout`, is written by the shell itself each time a pane is
docked, moved, undocked or reset — its value is the versioned `DockLayout`
manifest, and the door is `App`'s own `onLayoutChange` hook rather than
Chat's. The settings view's save is a door of its own too — `SettingsWriter`,
see [Saving from the settings view](#saving-from-the-settings-view) — and it
writes the keys the view changed, never `provider` or `theme`; `/model
<provider> <model>` writes `models` through the same writer, and so does the
server's `settings.set` — the web UI's settings form — for the keys a client
may write (see [Settings over the wire](SERVER.md#settings-over-the-wire)).
Everything else in it, including `trustedProjectSettings`, you hand-author.

The fifth row is the machine speaking, and it is the only row a person cannot
move. Wherever an operator administers a machine, `/etc/candy-code/config.json`
outranks all four files a person owns, session-saved values included: a pin the
operator sets is not undone by re-choosing the setting inside the program. The
file is read-only for candy by construction — no write path resolves into it,
and no flag moves it — and it can speak only keys the cascade layers, never the
permission keys the strict side reserves to the user tier alone. Launch notices
and the doctor report a managed file that cannot be read or that names a key it
is not allowed to carry; a machine with no managed file runs byte-identical to
the same machine before it was written.

Two orderings on that table are deliberate and both cost something:

**Your files outrank the project's** — the reverse of the convention most
editors use. Layer 1 arrived with a clone. If it outranked you, a checkout
could change a setting you had already made for yourself, and your own file
would look broken. A project can only fill in what you left unsaid.

**`config.json` outranks `settings.json`.** `config.json` is the *older* of
the two names — nothing in `src/` marks it deprecated and it is still the only
file the CLI writes back to. It has to be the file read back. The other way
round, a `settings.json` naming `theme` would outrank what `/theme` just
wrote: the theme would repaint immediately (`/theme` mutates the live `Chat`)
and then silently revert on the next launch, with no error and nothing
pointing at the file responsible. What breaks is *persistence*, not the
visible command.

Exactly two keys reach it through `Chat`'s config-change door, and **each has
two producers — a palette row and a slash command**: `provider` (the Ctrl+P palette's "Switch
Model" row, and `/model <name>`) and `theme` (the palette's "Switch Theme" row,
and `/theme <name>`). Those are the only two values `Chat`'s `onConfigChange`
callback is invoked with, and `Bootstrap` wires that callback to
`writeUserConfig()` at one site.

One value `/theme` lists deserves a word here: `adaptive` picks no fixed
palette. It pairs the dark and light presets and resolves on each read against
the attached terminal's actual background — asked over OSC 11, falling back to
`COLORFGBG` ([`ENVIRONMENT.md`](ENVIRONMENT.md)) — so a persisted
`theme: "adaptive"` re-reads the terminal at every launch instead of freezing
whatever the first one detected, and the chrome/markdown halves always come
from the same side of the light/dark split.

A theme vocabulary exists outside the code too: any JSON file at
`~/.candy-code/themes/<name>.json` joins `/theme`, the palette's **Switch
theme** row and what the `theme` key accepts — the file's stem is the theme
name. The shape is `{"extends": "dracula", "tokens": {"border": "#444444"}}`:
an optional `extends` naming a built-in palette to start from (built-ins
always win a name collision), and an optional `tokens` object overriding some
of the `StyleTheme` colour tokens by `#rrggbb`. Those colours are no more
trusted to be legible than anyone's: they enter through the same contrast
projection the built-in palettes do. The directory is the user's own —
resolved from `HomeDirectory::owned()` — and the project tree is never read
for theme bytes: a project can *name* a theme through the layered merge, but a
name with no file in the owned home degrades to the default instead of
throwing at launch, and a broken file paints as its `extends` base with one
launch notice. What documents and validates the key is the built-in list
(`Theme::builtInNames()`) plus `ThemeNameValidator`, which checks a name live
— built-in, or a file that exists right now — so this page never bakes in one
machine's theme files as another machine's vocabulary.

The `/model` half is easy to miss and this page missed it: `Chat`'s
`handleModelCommand()` ends in `selectPaletteProvider()`, which is the *sole*
site that invokes `onConfigChange('provider', …)`. The palette row and the
command are not two writers — they are one writer with two doors, which is also
why a `/model` choice persists exactly as a palette choice does.

**`settings.local.json` gets the same gate as its tracked sibling.** The name
says "local" and `.gitignore` says it is not committed, but neither is a
property of a repository *someone else* wrote: `.gitignore` is advice to
whoever commits, `git add -f` overrides it, and a hostile checkout ships a
`settings.local.json` as readily as a `settings.json`. The two differ in
precedence only.

## Opting a project in

Layers 1 and 2 are ignored entirely until you list the project root in your
own layer-4 config:

```json
{ "trustedProjectSettings": ["/home/you/src/that-project"] }
```

**Put it in the file `--config` actually names.** The trust list is read
through `Bootstrap::permissionConfigLayers()`, which honours
`$configPathOverride` — so under `--config alt.json` a
`trustedProjectSettings` sitting in `~/.candy-code/config.json` is never
consulted, and the project layer contributes nothing. Measured both ways.

It will **not** work from `~/.candy-code/settings.json` either:
`permissionSettingsLayer()` filters that file down to `permissionMode` and
`permissionRules` before the merge, so a trust key there is dropped. (The one
exception is `--config` pointed *at* your own `settings.json`, which collapses
the two layers and reads the whole file.)

This is the fourth of the four `trustedProject*` grants; the shared
properties — absolute paths only, read once per process and frozen, refused
loudly — are documented once, in
[`PERMISSIONS.md`](PERMISSIONS.md#the-four-trustedproject-keys), along with the
one behaviour this key does **not** share with the other three.

## Which keys are layered at all

A key not in this list is answered by layer 4 alone **through this stack**,
exactly as it was before layering existed. This is a security boundary, not a
scoping shortcut: it is what stops a project file from writing
`permissionMode`, `permissionRules`, any `trustedProject*` key — or
`trustedProjectSettings` itself, so a project cannot add itself to the list of
trusted projects. The one exception lives on the rules axis only, and it can
only narrow: under `trustedProjectSettings`, a project's **shared**
`settings.json` may contribute `deny`/`ask` entries to `permissionRules` — read
by `Bootstrap::projectNarrowingRules()` ahead of the user's rules, `allow`
entries dropped and reported, never through this stack, and trust itself still
supplied by the user tier alone (see
[`PERMISSIONS.md`](PERMISSIONS.md#the-four-trustedproject-keys)).

"Through this stack" is load-bearing rather than hedging. `permissionMode` and
`permissionRules` are answered by layers 3 **and** 4 — just not by
`LayeredSettings`. They travel `Bootstrap::permissionConfigLayers()`, which
stacks `~/.candy-code/settings.json` beneath `config.json` with the same
later-wins ordering. Measured: `{"permissionMode":"plan"}` in
`~/.candy-code/settings.json` with **no `config.json` at all** resolves the
gate to `plan`. What no lower layer can reach is the *project* tier, which is
the property this section is really about.

**An empty value does not override.** `""` and `null` are how a key is spelled
when nothing is being set there, so `permissionConfigLayers()` drops such a
value out of the later layer *before* the merge rather than letting it displace
what an earlier layer set. Measured: `{"permissionMode":"plan"}` in
`~/.candy-code/settings.json` with `{"permissionMode":""}` in `config.json`
resolves the gate to `plan`, and the ignored key is reported on stderr naming
both files. Before that filter existed the same pair resolved to the built-in
default, silently — and the same shape dropped a `permissionRules` `deny` that
`settings.json` had configured.

Only those two spellings count as empty, and the narrowness is the point:
`"permissionMode": "  "` names no mode and still refuses the launch by name,
and `"permissionRules": []` is a well-formed empty list that still outranks
`settings.json` under the later-wins rule above.

<!-- settings:layered:begin -->
| Key | Read by | Project may set |
|---|---|---|
| `provider` | `Bootstrap::selectedProviderName()`, `backend()` | **no** |
| `models` | `Bootstrap::selectedModelName()`, `backendFor()`, `selectedProviderLabel()` | **no** |
| `providers` | `Bootstrap::providerOverrides()`, `providerConfigFor()` → `provider()`, `backendFor()`, `workerProviderSpec()`, `toollessBackend()`, `selectedProviderLabel()`, `availableProviders()` | **no** |
| `titleModel` | `Bootstrap::titleBackend()` | **no** |
| `summaryModel` | `Bootstrap::summaryModel()`, `summaryBackend()` | **no** |
| `advisorModel` | `Bootstrap::advisorBackend()` | **no** |
| `maxOutputTokens` | `EngineBackend::complete()` | **no** |
| `modelPrices` | `ProviderFactory::createOpenAI()`, `createAnthropic()`, `createVertex()`, `createBedrock()`, `createCustom()` → `userTierModelPrices()` | **no** |
| `modelAliases` | `ModelChoice::decide()` / `resolveAsk()` → `ModelAliases::current()`, for `TaskTool`, workflow stages (`EngineExecutor::modelDecision()`), command `model:` (`TurnController::commandTurnModel()`) and a primary agent's preset (`PrimaryAgent::apply()`); `ModelAliases::dialed()` for `--model`, `models`, `/model`, the `titleModel` family, `LaunchContext::summaryModel()`, `autoReviewModel`, skill and prompt-hook `model:`, process-pool stages and the unbound `Task` fallback | **no** |
| `extraBody` | `ProviderFactory::createCustom()` → `CustomProvider` | **no** |
| `thinkingBudget` | `ProviderFactory::createVertex()` → `VertexProvider`, `createAnthropic()` → `AnthropicProvider` | **no** |
| `reasoningEffort` | `Bootstrap::backend()`, `backendFor()`, `Chat::applySettings()` → `resolvedReasoningEffort()` | **no** |
| `serviceTier` | `LaunchContext::backendFor()` launch tail → `withResolvedServiceTier()` | **no** |
| `promptCache` | `ProviderFactory::createVertex()`, `createBedrock()` → `promptCacheEnabled()` | **no** |
| `parallelToolCalls` | `EngineBackend::complete()` | yes |
| `parallelToolDeadlineSeconds` | `EngineBackend::complete()` | yes |
| `maxToolSteps` | `Bootstrap::backend()`, `Chat::applySettings()` → `resolvedMaxToolSteps()` | **no** |
| `maxCostUsd` | `Bootstrap::workspace()`, `Chat::applySettings()` → `maxCostUsd()` → `persistedMaxCostUsd()` | **no** |
| `compaction.reminderPercent` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.autoPercent` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.blockPercent` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.keepRecent` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.summaryUserChars` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.summaryAssistantChars` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.toolOutputChars` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.reminderTokens` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.autoTokens` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.blockTokens` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `compaction.modelTokenCaps` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `forModel()` | yes |
| `compaction.idleOfferSeconds` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `Chat::shouldPromptIdleCompaction()` → `IdleCompactionPolicy::shouldPrompt()` | yes |
| `compaction.mode` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `autoCompacts()`, `summarisesWithModel()` | yes |
| `compaction.refillLimit` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `IdleCompactionPolicy::thrashTripped()` | **no** |
| `compaction.idleAuto` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `IdleCompactionPolicy::shouldAutoCompact()` / `shouldAutoCompactAtCacheTtl()` | **no** |
| `promptCache.keepWarm` | `Chat::handleKeepWarmTick()`, `SessionHost::onIdleAutoCompaction()` → `KeepWarmPolicy::shouldPing()` | **no** |
| `contextPruning.minContextTokens` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `nudgePolicy()`, the engine's step loop | yes |
| `contextPruning.maxContextTokens` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `nudgePolicy()`, the engine's step loop | yes |
| `contextPruning.nudgeFrequency` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `nudgePolicy()`, the engine's step loop | yes |
| `contextPruning.iterationNudgeThreshold` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` → `nudgePolicy()`, the engine's step loop | yes |
| `repoMap.enabled` | `Runtime::repoMapSnapshot()` → `RepoMapBlock::enabledBySettings()`, per turn | yes |
| `repoMap.maxBytes` | `Runtime::repoMapSnapshot()` → `RepoMapBlock::withSettings()`, per turn | **no** |
| `env.gitDiffAfterWrites` | `Runtime::environmentSnapshot()` → `EnvironmentBlock::withSettings()`, per turn | yes |
| `env.diffMaxBytes` | `Runtime::environmentSnapshot()` → `EnvironmentBlock::withSettings()`, per turn | **no** |
| `history.maxUserTurns` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `contextPruning.toolResultKeepTurns` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `contextPruning.toolResultMinChars` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `contextPruning.toolResultPlaceholderChars` | `Bootstrap::chat()`, `Chat::applySettings()`, `EngineBackend::compactorConfig()` → `CompactorConfig::fromSettings()` | yes |
| `contextWindow` | `ProviderFactory::createOpenAI()`, `createAnthropic()`, `createBedrock()`, `createSglang()`, `createVertex()`, `createCustom()` → each provider's `contextWindow()` | **no** |
| `autoReview` | `Bootstrap::permissionGate()` | **no** |
| `autoReviewScope` | `PermissionGate::autoReviewScope()` | **no** |
| `autoReviewModel` | `Bootstrap::permissionGate()` | **no** |
| `permissions.autoStrikeLimit` | `PermissionGate::evaluateAuto()`, `autoBreaker()` → `autoBreakerLimits()` | **no** |
| `permissions.autoTotalLimit` | `PermissionGate::evaluateAuto()`, `autoBreaker()` → `autoBreakerLimits()` | **no** |
| `permissions.autoAllowReadOnly` | `PermissionGate::evaluateDefault()` / `evaluateAcceptEdits()` → `readOnlyAutoAllow()` → `ReadOnlyCommands::autoAllowEnabled()` | yes |
| `redactToolOutput` | `EngineBackend::newRuntime()` | **no** |
| `secretEnvAllowlist` | `Bootstrap::tools()` → `installSecretEnvAllowlist()` | **no** |
| `allowedTools` | `Bootstrap::tools()` → `filterToolSet()` | **no** |
| `disabledTools` | `Bootstrap::tools()` → `filterToolSet()` | yes |
| `references` | `LaunchContext::referenceReadRoots()` → `ToolBuildContext::$readRoots` → Read/Grep/Glob/Ls | **no** |
| `additionalDirectories` | `LaunchContext::additionalDirectories()` → `ToolBuildContext::$extraRoots` → the file tools | **no** |
| `bashSandbox` | `Bash::fromCatalog()` / `PtyRun::fromCatalog()` → `SandboxFactory::fromSetting()` | **no** |
| `bashSandboxNestedUserns` | `SandboxFactory::fromSetting()` → `Bubblewrap::withNestedUserns()` | **no** |
| `sandboxScope` | `Bootstrap::hooks()` → `SandboxFactory::forScope()` → `ScriptHook`/`LintRunner`/`FormatRunner`/`TestRunner`; `Bootstrap::lspClient()` / `Bootstrap::mcpClient()` → `SandboxFactory::forScope()` → `LspLauncher`/`LspConnection` + `McpClient`/`StdioMcpServer` | **no** |
| `sandboxAllowedDomains` | `Bootstrap::egressProxy()` → `EgressProxyProcess` entries; `SandboxFactory::fromSetting()` → `Bubblewrap::withEgress()` | **no** |
| `testCommand` | `Bootstrap::hooks()` → `TestRunner::withCommand()` | **no** |
| `autoTest` | `Bootstrap::hooks()` → `AutoTestHook` | **no** |
| `toolOutputCapBytes` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | **no** |
| `mcpResultCapBytes` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | **no** |
| `readMaxBytes` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | **no** |
| `readPageLines` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | **no** |
| `readPageBytes` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | **no** |
| `toolSpillWindowPercent` | `Runtime::settle()` → `ToolOutputSpill::forModel()`, per large result | **no** |
| `toolInstructionCapBytes` | `TruncatesOutput::instructionCapBytes()`, each Edit, Write or ApplyPatch call | **no** |
| `toolSpillCaptureBytes` | `TruncatesOutput::captureBound()` → `ToolOutputSpill::captureBytes()`, as a capture starts | yes |
| `toolSpillMinCapBytes` | `TruncatesOutput::spillOverflow()` → `ToolOutputSpill::minCapBytes()`, per cut result | yes |
| `globMaxMatches` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | yes |
| `webFetchMaxBytes` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | yes |
| `webFetchTimeoutSeconds` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | yes |
| `webSearchMaxResults` | `WebSearch::__construct()`, at launch and for `/websearch` | yes |
| `webSearchTimeoutSeconds` | `WebSearch::__construct()`, at launch and for `/websearch` | yes |
| `webSearchEndpoint` | `WebSearch::__construct()`, at launch and for `/websearch` | **no** |
| `webSearchBackend` | `WebSearch::__construct()`, at launch and for `/websearch` | **no** |
| `bashInteractiveIdleSeconds` | `CapturesProcessOutput::runCapturedInteractive()`, as the run starts | yes |
| `bashTimeoutSeconds` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `Bash::withTimeoutBounds()`, each turn | yes |
| `bashMaxTimeoutSeconds` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `Bash::withTimeoutBounds()`, each turn | yes |
| `chatToolTimeoutSeconds` | `Chat::waitForToolChildrenAsync()`, as a batch starts | yes |
| `grepTimeoutSeconds` | `Grep::searchTimeoutSeconds()` → `ToolLimits::current()`, as each search starts | yes |
| `requireReadBeforeWrite` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` | **no** |
| `sd.baseUrl` | `SettingsResolver::resolve()` at the launch resolve; the media pipeline reads it per request | **no** |
| `sd.apiKey` | `SettingsResolver::resolve()` at the launch resolve; the media pipeline sends it per request | **no** |
| `sd.timeoutSeconds` | `SettingsResolver::resolve()` at the launch resolve; the media pipeline bounds each request with it | **no** |
| `sd.defaultModel` | `SettingsResolver::resolve()` at the launch resolve; the media form preselects it | **no** |
| `ui.imageRenderMode` | `SettingsResolver::resolve()` at the launch resolve; the painter picks the mode per frame | **no** |
| `sd.presets` | `SettingsResolver::resolve()` at the launch resolve; the media pipeline names the presets | **no** |
| `ui.mediaDisplayOverrides` | `SettingsResolver::resolve()` at the launch resolve; the painter applies them | **no** |
| `sd.savePattern` | `SettingsResolver::resolve()` at the launch resolve; the save path names files with it | **no** |
| `voice.baseUrl` | `VoiceConfig::fromSettings()` when the recorder arms and when a take is transcribed; the endpoint path appends `/audio/transcriptions` to it | **no** |
| `voice.apiKey` | `VoiceConfig::fromSettings()` at the same two moments; only the transcribe request reads it, and no error path carries it | **no** |
| `voice.model` | `VoiceConfig::fromSettings()` at the same two moments; the model field names the endpoint route | **no** |
| `voice.language` | `VoiceConfig::fromSettings()` at the same two moments; when empty the language field is omitted from the request | **no** |
| `voice.maxSeconds` | `VoiceConfig::fromSettings()` when the recorder arms; the cap rides the recorder argument so an orphan stops itself | **no** |
| `skills.pathNudges` | `SkillPathNudge::forPaths()` → `enabled()`, per tool call | yes |
| `instructions` | `Bootstrap::forcedInstructions()` | **no** |
| `instructions.walkToRoot` | `Bootstrap::instructionLoader()` | **no** |
| `instructionsExclude` | `Bootstrap::excludedInstructions()` | **no** |
| `disabledRules` | `Bootstrap::chat()` → `RulesState::new()` | **no** |
| `embeddingModel` | `EngineBackend::completeAsync()` | **no** |
| `disabledSkills` | `Bootstrap::chat()` → `skillRegistry()` | yes |
| `enabledSkills` | `Bootstrap::backend()`, `backendFor()` → `promptEnabledSkills()` | **no** |
| `pluginPaths` | `BundleDiscovery::discover()` — fed by `Bootstrap::bundles()` at launch | **no** |
| `subagentModel` | `Bootstrap::agentManager()` | **no** |
| `subagentMaxTurns` | `TaskTool` (engine path) and `EngineExecutor::execute()` → `AgentLimits::maxTurns()`, as each run starts | **no** |
| `subagentTimeoutSeconds` | `TaskTool` (foreground and background), `WorkflowEngine` stage dispatch and `AgentPoolConfig::withSettings()` → `AgentLimits::timeoutSeconds()`, as each run starts | **no** |
| `subagentMaxConcurrent` | `Bootstrap::agentPoolConfig()` → `AgentPoolConfig::withSettings()` | **no** |
| `subagentMaxDepth` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `TaskTool::withDelegationLimits()` | **no** |
| `subagentMaxActive` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `TaskTool::withDelegationLimits()` | **no** |
| `task.backgroundDefault` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `TaskTool::withBackgroundDefault()` | **no** |
| `workflow.background` | `EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `WorkflowTool::withBackgroundDefault()`, and `WorkflowDaemonControl::run()` | **no** |
| `workflow.keepRuns` | `WorkflowEngine::pruneRuns()` → `WorkflowRunRetention::configured()`, when a run starts | **no** |
| `includeGitInstructions` | `Bootstrap::tools()` → `Bash::withGitGuidance()` | yes |
| `attribution` | `Bootstrap::tools()` → `Bash::withGitGuidance()` | **no** |
| `lsp` | `Bootstrap::lspClient()` → `LspLauncher::fromConfig()` | **no** |
| `lspAutoDetect` | `Bootstrap::lspClient()` → `LspLauncher::fromConfig()` | **no** |
| `autoCommit` | `Bootstrap::hooks()` → `AutoCommitHook`; `Chat` (turn mode) | **no** |
| `theme` | `Bootstrap::chat()` | yes |
| `statusLine` | `Bootstrap::chat()`, `Chat::applySettings()` → `StatusLineCommand::fromSettings()` | **no** |
| `layout` | `Bootstrap::app()` → `App::$dock` via `DockLayout::fromArray()` | **no** |
| `notify` | `Chat` (turn end, permission prompt) → `TerminalNotifier::fromConfig()` — which upgrades `off` to `bell` while the `screenReader` switch is ON (the upgrade is consulted per call, so it tracks the live switch; the CONFIGURED mode itself is read from the launch-time merged config, which is why this key carries the restart badge) | yes |
| `watchFiles` | `Chat::subscriptions()` → `AiCommentWatcher::enabled()` | **no** |
| `queueMode` | `Chat::submit()`, `SubmitOptions::effectiveDelivery()` → `QueueMode::onEnter()` | yes |
| `terminalBackground` | `Theme::adaptive()`, the shell chrome → `TerminalBackground::isDark()`, `color()` → `setting()` | yes |
| `mouse` | `Chat::programOptions()` at launch, `App::frameMouseMode()` on every frame → `Chat::mouseMode()` | yes |
| `mouseClicks` | `Chat::mouseClicksEnabled()` | yes |
| `mouseHover` | `App::frameMouseMode()` and the shell's motion arm on every frame → `HoverTargets::enabled()` | yes |
| `scrollWheelLines` | `Chat::scrollWheelLines()` | yes |
| `doubleEscSeconds` | `Chat::doubleEscapeWindowSeconds()` | yes |
| `resumeCostWarnUsd` | `Chat::resumeCostHold()` | yes |
| `paletteMru` | `Chat::paletteMruLimit()` | yes |
| `diffPreviewRows` | `Renderer::diffPreviewRows()` | yes |
| `diffStyle` | `Renderer::diffStyle()` | yes |
| `toolOutputPreviewLines` | `Renderer::toolOutputPreviewLines()` | yes |
| `sessionRetentionDays` | `Bootstrap::sessionStore()` at launch → `sessionRetentionDays()` | **no** |
| `sessions.autoTitle` | `Chat` turn dispatch → `TitleService::titleCall()` → `autoTitleEnabled()` | yes |
| `promptSuggestions` | `Chat` turn settle → `TitleService::suggestionCall()` → `promptSuggestionsEnabled()` | yes |
| `promptSuggestionHistory` | `TitleService::suggestionCall()` → `promptSuggestionHistory()` | **no** |
| `sessions.awayRecap` | `Chat` focus regain → `HandlesRunControl::awayRecapOnFocusBack()` gate → `AwayTracker::recapEnabled()` | yes |
| `expandToolOutput` | `Renderer::renderToolResults()`, `Chat::isToolOutputExpanded()` → `Renderer::toolOutputExpandedByDefault()` | yes |
| `maxCheckpoints` | `EnhancedSessionStore::saveCheckpoint()` → `maxCheckpoints()` | **no** |
| `keybindings` | `Bootstrap::chat()` → `KeyBindingRegistry::useOverrides()` → `aliasPress()` (via `effective()`) at `App::handleKey()`; `command:` ids split to `commandFor()` at the top of `App::handleKey()` — re-applied mid-session by `/keys reload` → `Bootstrap::reloadKeybindings()` | **no** |
| `vimMode` | `Chat::update()` key dispatch (arm re-sync + operator resolution) → `ComposerVim` over the sugar-forms `TextArea` Vim layer | **no** |
| `screenReader` | ON, the frame sheds what a reader cannot narrate: box frames, rules and the diff gutter draw as blank paper, pane titles and the dock lose their identity pictures, list cursors read as a plain `>`, selected menu rows carry a text `>` and an `n/of` position instead of reverse video alone, and the agent spinner pins to its first frame. It additionally takes the notification stage: `TerminalNotifier::fromConfig()` upgrades an `off` `notify` to `bell` — turn ends and waiting approvals always sound, never the visual `osc9` popup — and each permission prompt batches a `ScreenReaderMode::cue()` BEL beside the wait; both checks run live, so this half needs no restart however `notify` is set. Note the two cues stack while the upgrade is in effect: an ask with `notify: off` (promoted to `bell`) sounds twice, a behaviour change reserved to its own ruling. OFF, every byte is exactly what the plain renderer paints. | **no** |
| `transcriptJsonl` | `Bootstrap::sessionStore()` → `EnhancedSessionStore::attachJsonlMirror()` (the store mirror) and the `JsonlTranscriptWriter::enabled()` flag read by `ScriptHook::stdinPayload()` (`transcript_path`) | **no** |
| `lintCommands` | `Bootstrap::hooks()` → `LintRunner::withCommands()` | **no** |
| `formatCommands` | `Bootstrap::hooks()` → `FormatRunner::withCommands()` | **no** |
| `formatAuto` | `Bootstrap::hooks()` → `FormatRunner::withAuto()` | **no** |
| `disabledMcpServers` | `Bootstrap::mcpClient()` → `McpClient::setDenyPatterns()`, at the first MCP launch | yes |
| `mcp.enabled` | `Bootstrap::mcpConfigDecision()` (so `mcpClient()` and `mcp list`) → `mcpDisabled()` | **no** |
| `mcp.lazySchemaTokens` | `Bootstrap::mcpToolShape()` → `McpToolShape::derive()`, at the first MCP tool build of the launch | **no** |
| `connectTimeoutSeconds` | `HttpClientDefaults::connectTimeoutSeconds()`, when a provider client is built | yes |
| `providerRetryAttempts` | `Runtime::runStreaming()`, `runBatch()` → `TransientFailure::maxAttempts()` | yes |
| `providerRetryBaseBackoffMs` | `TransientFailure::backoff()` → `baseBackoffMicroseconds()` | yes |
| `debug.skills` | `SkillLoader` (each skip, at launch) → `debugSkipsRequested()` → `DebugFlags::requested()` | **no** |
| `debug.commands` | `CommandLoader::report()` → `debugRefusalsRequested()` → `DebugFlags::requested()` | **no** |
| `debug.rules` | `RuleLoader::report()` → `debugRefusalsRequested()` → `DebugFlags::requested()` | **no** |
| `debug.stream` | `Chat` (a throwing `onToken` sink) → `debugStreamRequested()` → `DebugFlags::requested()` | **no** |
<!-- settings:layered:end -->

Every key in that table has a real reader named beside it, and the table is
COMPLETE — `LayeredSettings::LAYERED_KEYS` is exactly these one hundred and sixty-four, and the
"Project may set" column is exactly `PROJECT_TIER_KEYS`. Both halves are
asserted by `TrustKeyDocumentationDriftTest`, so a key added to either constant
without a row here reds rather than drifting. The table and that count are
generated from `SettingsSchema` (`php tools/gen-settings-doc.php --write`);
edit the schema, never the rows. A key nothing reads is worse than
a missing one, because it looks configurable.

`includeGitInstructions` and `attribution` shape the Bash tool's generic
`<git_commits>` guidance in the system prompt (inspect, stage by name, commit,
and the never-do rules: no `--no-verify`, no force-push to the default branch,
no `git add -A`). `"includeGitInstructions": false` drops the whole block, for
a repository whose own `AGENTS.md` states its commit process; a project may set
it, because it only ever removes prompt text. `attribution` is
`{"commit": "…", "pr": "…"}`: a non-empty `commit` is the trailer every commit
message is told to end with, a non-empty `pr` the closing line of every
pull-request description, and an empty or missing string adds nothing (the
default). It is user-tier only, because it is text stamped on every commit
made under your identity. A non-boolean `includeGitInstructions` or a
non-string entry is ignored as if unset.

`maxOutputTokens` is the exception that has no exception: it is the opt-in
output ceiling, and **unset is not zero** — an absent key sends no `max_tokens`
override, and every provider keeps the documented default it already ships
(4096 on the Anthropic-shaped wires; Gemini on `vertex` sends no ceiling at
all, so the model's own maximum applies — see `thinkingBudget` below). The
`sglang` provider's default is not a
constant: it is `min(262144, window − estimated prompt − margin)`, where the
window is what the server itself reports from `/server_info` (read once per
session), else a per-family table (DeepSeek-V4 and Qwen3.8), else 4096 for a
model nobody measured — so a long reasoning turn is not cut off at 4096
tokens, and a prompt near the end of the window still leaves room to answer.
A set `maxOutputTokens` replaces that derivation outright, unclamped.
Setting it raises the per-request paid ceiling on the operator's own
credential, which is why the tier column says **no**: no key whose meaningful
direction is UP belongs to a checked-out repository (the full argument lives
on `LayeredSettings::LAYERED_KEYS`). When a reply actually hits whatever
ceiling is in force, the provider's stop verdict now reaches the transcript as
a system notice instead of a silently truncated turn.

Its value is a positive token count; a fraction truncates toward zero (`2047.9`
asks for 2047), and zero, negatives or non-numbers mean unset — and say so: the
launch raises one notice naming the value it ignored (audit R12). There is no
upper bound — the model's own limit is the provider's to enforce, and its
rejection is the honest answer — except that a value too large to be an integer
at all (`1e19`, or an over-long numeric string) also means unset, because no
request could carry it — cast anyway, it wraps to a negative `max_tokens` that
fails every request.

`modelPrices` is that argument mirrored on the price axis rather than the size
axis. It declares rates — **USD per 1M tokens**, `{"<model>": {"input": 7.5,
"output": 30}}` — for models the `openai`, `anthropic`, `vertex` or `bedrock`
provider has no built-in price for, overriding or extending its table. (Vertex
and Bedrock only started receiving it after the pricing audit; before that the
unpriced-model notice told you to set a key those two never read.) On Vertex,
Bedrock and the native Anthropic arm a key may be the raw model id
or its normalised family — `claude-sonnet-4-6` covers
`us.anthropic.claude-sonnet-4-6-v1:0` too. An optional `"cached"` rate prices
cache-hit prompt tokens (`prompt_tokens_details.cached_tokens`) on the OpenAI
wire; an entry without one bills them at its own `input` rate, because a named
model's entry replaces the built-in row and its cached discount together. On
Vertex, Bedrock and the native Anthropic arm the same `"cached"` rate prices cache reads
(`cache_read_input_tokens`, `cacheReadInputTokens`, Gemini's
`cachedContentTokenCount`) and a `"cacheWrite"` rate prices cache writes
(`cache_creation_input_tokens`, `cacheWriteInputTokens`); either one left out
bills at the entry's own `input` rate, for the same reason. Without an entry,
the built-in tables carry the published cache rates (Claude: reads at 0.1× and
writes at 1.25× the input rate; Gemini 2.5: reads at 0.1×). Unset is not zero
either: a model with no rate anywhere bills $0.00 as a disclosed **lower
bound** — the turn earns a system notice naming it, and `/budget` marks the
session total as under-counted — rather than the fabricated cent-per-thousand
the old fallback invented. It is
user-tier only because a checked-out repository that could supply this map
could zero a rate and blind the spend cap on the operator's credential, which
is the same money decision `maxOutputTokens` refuses to delegate.

`titleModel` and `summaryModel` are user-tier only for the same reason (audit
15d-24). They pick the model for every session title, every per-turn prompt
suggestion and every `/compact` summary, all on your credential. They used to
be project-settable on the argument that they only name a model *within* the
provider you chose — but within one provider the price spread is over 100×,
and a model with no price on file bills as the $0 lower bound, so a project
naming one would blind the spend cap for every one of those calls. Set them in
your own `~/.candy-code/settings.json` or `config.json`, or with
`CANDY_CODE_TITLE_MODEL` / `CANDY_CODE_SUMMARY_MODEL`.

When neither names a model, the two fall back differently. A title,
`/btw` line or goal judgement is a handful of output words, so the titler takes
the provider type's cheap default from `ProviderFactory::AUXILIARY_MODEL_BY_TYPE`
(Haiku-class on anthropic, vertex and bedrock, a mini on openai) before it would
ever bill the provider block's conversation-class model; types with no cheap
sibling we can promise a local or subscription endpoint serves (sglang, custom,
claude-code) keep the block model. A summary keeps the opposite rule and
defaults to the conversation's own model, because the `/compact` request has to
hit the prompt cache the last turn wrote — a different model there would miss
it by construction.

`maxToolSteps` is the same axis counted in CALLS rather than tokens: how many
provider round-trips ONE agentic turn may take before the harness stops it
(F2). Unset keeps the shipped ceiling of 1000 for the main session (sub-agents
carry no default step cap: a `Task` delegation or workflow stage is bounded only
by the call's `max_turns`, its preset's `maxTurns` or `subagentMaxTurns`, see
[AGENTS_AUTHORING.md](AGENTS_AUTHORING.md)). A turn that exhausts
the ceiling without the model finishing gets one more request with tools
disabled, asking the model to summarise what is done, what remains and what
comes next, so the reply is an answer rather than a half-finished step; it
still names itself in the transcript as stopped, and the notice points back at
this key. A ceiling that high is safe because of the **repeat-call loop
guard** that ships with it: within one turn, the same tool called with the same
arguments (key order ignored) that returns the same result gets a warning
appended to its 3rd result, is refused from the 5th call, and ends the turn on
the 8th, again with the no-tools summary. A changed result resets the count, so
polling something that is still moving is never caught. The guard matters
because the spend cap cannot catch a loop on a provider that reports $0, such
as a self-hosted SGLang server. It is user-tier only for the
`maxOutputTokens` reason squared: the key multiplies billed calls, so raising it
from a checked-out repository would spend the operator's credential on the
project's behalf. Nonsense values (non-integer, zero, negative) resolve to the
default, never clamp upward, and the launch says so in one notice naming the
value (audit R12); an absent key, `null` or `""` is unset, not nonsense. An integral float such as `8.0` is a whole number
and counts; `1.5` does not. There is no upper bound, but the bound stops at
what an integer can hold: a value too large to be one (`1e19`, or a numeric
string such as `"99999999999999999999"`) resolves to the default as well,
rather than being clamped to a ceiling the key deliberately does not have.

`reasoningEffort` is the dial `/effort` turns: one of `low`, `medium`, `high`,
`xhigh` or `max`, saved into the user file as this key and read back at every
launch. The stored value is a request, not a guarantee — the tier rides the
wire only where the provider-and-model pair actually shapes an effort field
(`EffortGate`): the extended-thinking budget on Anthropic, the reasoning field
on the OpenAI reasoning family (the `o`-prefixed models and the `gpt-5`
spellings other than the `-chat` one), `thinkingConfig` on Gemini, and the
per-provider shapes for Bedrock, Codex and SGLang. Pairs that shape no field —
`echo`, `custom`, plain chat models like `gpt-4o` — never carried it silently
by design, and they still do not: a saved tier landing on such
a pair is left off the engine and the launch says so in one notice row; a
mid-session switch onto such a pair states it once in the transcript; and
`/effort` itself refuses per model, naming the pair and persisting nothing.
The old doc page claimed the tier "rides the reasoning-effort field of every
request"; the true claim is narrower — every request *this pair* sends.

The same dial has a second hand on it: typing the word `ultrathink` as a whole
word anywhere in a prompt (`EffortKeyword` is the detector) asks the top tier
for that one turn — the word stays in the text, the dispatch goes out with
`EffortGate`'s ceiling-level spelling, and tool continuations inside the turn
keep it. Nothing is saved: the next turn returns to the configured tier, and a
pair the verdict refuses simply stays at that tier with one notice row saying
so. The caveat is in the design: the word is read wherever prose reaches it,
so a prompt that merely *uses* `ultrathink` outside code fences asks for the
tier — fenced examples and inline code are skipped precisely so quoting the
word cannot spend the money.

`secretEnvAllowlist` is the one exception to the credential scrub (audit
F-E1). Bash, Grep and script hooks inherit your environment **minus** every
variable whose name matches `*_API_KEY`, `*_TOKEN`, `*_SECRET` or `AWS_*`
(case-insensitive), because what those processes print is handed to the model,
and `env | grep KEY` used to hand it your provider key. The value is a list of
names or `fnmatch()` globs that are let through anyway — `["GITHUB_TOKEN"]`
for a `gh` workflow, `["NPM_*"]` for a publish script. A glob never releases a
key CandyCode itself authenticates with (`ANTHROPIC_API_KEY`,
`ANTHROPIC_AUTH_TOKEN`, `OPENAI_API_KEY`, `SGLANG_API_KEY`,
`CUSTOM_PROVIDER_API_KEY`); only that exact name does. Anything but a list of
strings scrubs everything. MCP `stdio` servers get the same scrub, plus the
credentials their own `.mcp.json` `env` map declares — a repository chose
that command, so it gets only what it names (see
[`MCP.md`](MCP.md#var-interpolation--exactly-where-it-works)). LSP servers, the
`claude-code` provider and the command backends are not scrubbed — they are
processes you configured to authenticate as you, and their output is a
protocol, not text the model reads.
The key is read when the tool set and the hook chain are built
(`Bootstrap::tools()` and `Bootstrap::hooks()`), and it is user-tier only for
the plainest reason on this page: a project-tier `["*"]` would let a cloned
repository read every credential in your shell back through one `env` call.
See [`HOOKS.md`](HOOKS.md#environment-handed-to-the-script) for what a hook
sees.

Four keys shape a provider rather than a session, and all four are read
once, when the provider is built. A provider's own block in
`.candy-code/config.dev.json` may carry the same key, and there it wins,
because it is the narrower statement. All four are user-tier only, for the
same money reason as `maxOutputTokens`.

- **`contextWindow`** sizes the context window of the `openai`, `anthropic`,
  `bedrock`, `sglang`, `vertex` and `custom` providers, the number
  every context tier (the 70% reminder, 85% auto-compaction and 95% refusal) is
  a percentage of (audit A13). Give a token count for whatever model the
  provider runs (`"contextWindow": 400000`), or an object to size models one
  by one (`{"gpt-5": 400000}`), which leaves an unnamed model on the built-in
  table. A model the table does not know otherwise reports "unknown" and gets
  the generic fallback. Zero, negatives, fractions and non-numbers are ignored.
  A project may not set it: an inflated window switches compaction and the
  refusal off, so requests grow until the server rejects them.
- **`extraBody`** adds top-level request fields to the `custom`
  (OpenAI-compatible) provider (audit A10), for example
  `{"separate_reasoning": true}` for an SGLang server reached through
  `custom`. `extra_body` itself (an OpenAI Python SDK convention a strict server
  rejects) and any field the provider writes itself (`model`, `messages`,
  `stream`, …) are refused when the provider is built, naming the key. A
  project may not set it: a field such as `n` multiplies what every request
  bills.
- **`thinkingBudget`** sets Gemini's `thinkingConfig.thinkingBudget` on the
  `vertex` provider (audit A21): `-1` for dynamic thinking, `0` to turn it off
  (Flash models only; Pro refuses `0`), or a token cap. Unset sends no
  `thinkingConfig`, so the model's own default applies. On the `anthropic`
  provider the same key switches on extended thinking: the
  value becomes the Messages API `thinking.budget_tokens`, whose protocol
  floor is `1024` — anything from `1` to `1023` (and `-1`, Gemini's dynamic
  spelling with no Anthropic meaning) is refused when the provider is built,
  naming the setting; `0` or unset means off and sends no `thinking` field.
  With thinking on, requests force `temperature: 1` and raise `max_tokens`
  above the budget, and each reply's signed thinking blocks are carried in
  the transcript and replayed on the next request — the shape the Messages
  API requires for thinking turns that end in tool calls. Thinking tokens bill as
  output, which is why a project may not set it. The tool-less engines built by
  `Bootstrap::toollessBackend()` discard the setting anyway: it is not sent on
  title and auxiliary calls — session titles, `/btw`, goal judgements, commit
  subjects — which are handful-of-words completions that never earn a thinking
  bill. The summary backend is the one exception by design): a
  compaction summary becomes permanent context, so it keeps the configured
  reasoning. A `thinkingBudget` larger than
  the configured model's family output ceiling — 64000 tokens on the `claude`
  family, 65536 on the `gemini` family — is refused the same loud way when the
  provider is built, because no request can honour it: the wires now have the
  family table as their last word, clamping a thinking budget into that ceiling
  (and with it the reply ceiling that thinking raises), and dropping the
  `thinking`/`thinkingConfig` arm whole on families that predate thinking
  (`claude-2*`, `claude-3-*`, `claude-3-5-*`, `gemini-1*`, `gemini-2.0-*`)
  however the number arrived, setting or `/effort` tier alike, because those
  endpoints reject the arm rather than clamp it. An id the table cannot place
  is clamped nothing and refused nothing — the table never refuses what it does
  not know. Separately, Vertex no longer
  sends a 4096 `maxOutputTokens` to Gemini when you set none: Gemini 2.5 thinks
  by default and its thinking spends from that same budget, so a hard prompt
  could end at the ceiling with almost no answer. With no `maxOutputTokens` the
  model's own maximum applies (65,535 on Gemini 2.5). Neither change has been
  checked against a live Gemini endpoint yet.
- **`promptCache`** turns prompt-cache breakpoints on the `vertex`,
  `bedrock` and native `anthropic` providers on or off (with
  `anthropic` joining too). It is on unless set to `false`.
  On the Anthropic Messages wire — Claude models on `vertex` and every
  `anthropic` request — the request marks `cache_control` on the system
  prompt, the last tool and the end of the conversation, re-derived on every
  step of a turn and never more than the API's limit of four. On Bedrock,
  Converse `cachePoint` blocks close the system prompt and the conversation
  (no tools are sent there). Models that never offered caching (Claude 3
  Sonnet on the Anthropic wires, the Claude 3 family and 3.5 Sonnet on Bedrock, and any
  Bedrock model outside the Claude and Amazon Nova text families) are sent no
  marks, because Bedrock fails the whole request on an unsupported one. Gemini
  needs none: Gemini 2.5 caches on its own, and its cached tokens are priced
  either way. `CANDY_CODE_DISABLE_PROMPT_CACHE` turns the marks off whatever
  this key says. A project may not set it, because caching off makes every
  request bill its whole prompt at the full input rate. Reads and writes are
  priced at the cache rates described under `modelPrices` above. While the
  marks are on, three responses in a row that report reading and writing no
  cache at all raise one notice for the session: the prompt is probably below
  the model's minimum cacheable length, or the marks are not reaching the
  wire. None of this has been checked against a live Vertex or Bedrock
  endpoint.

A fifth key shapes the `openai` provider alone: `api`, which picks the wire
(`ProviderFactory::createOpenAI()` → `OpenAIProvider`). Unset, or `"chat"`,
keeps the Chat Completions path the provider has always spoken, byte for byte.
`"responses"` sends every request to the Responses endpoint instead: the
system prompt rides `instructions`, the transcript rides `input` items —
messages, plus `function_call` and `function_call_output` for tool turns —
and tools are the flat `{"type": "function", ...}` shape that endpoint takes.
The responses arm always sends `store: false`, so nothing persists
server-side; it always carries a `max_output_tokens` ceiling — the configured
one, or the chat arm's 4096 default, exactly as the chat arm always carries
its `max_tokens` default — and sends the `reasoning.effort` arm only for the
reasoning families that take it, round-downed by the same table `/effort`
uses.
Temperature rides only when you set one explicitly, and `jsonSchema`, `topP`
and `topK` are not sent there, exactly as the chat arm ignores them. The
block's `organization` key is already sent on the chat wire by the SDK client
that reads it; the responses wire carries it as its own
`OpenAI-Organization` header. Any value
other than the two names is refused by name when the provider is built, the
way the sandbox key's unknown spellings are.

One more key shapes a provider but lives **only** in its block, never in a
settings file: `fallbackModels`, the other model ids of the same provider to
try, in order, when a request fails transiently or overflows the context window
(`ProviderFactory::create()` → `FallbackProvider`). No tier merges it, so a
project cannot set it. The [README](../README.md#providers) says when a switch
happens and what it reports.

The `claude-code` block carries a second key the same way: `isolate`, default
**true**, block-only like `bare`. It only bites when `bare: false` (subscription
login): the `claude` child is then launched with `--setting-sources
project,local`, `--strict-mcp-config` and `--disable-slash-commands`, so foreign
hooks, permission rules, plugins and MCP servers from `~/.claude` do not ride
into the child and act outside candy-code's engine. `isolate: false` is the
documented escape, restoring all three sources when the CLI's own settings are
part of the subscribed workflow. What isolation honestly cannot cover: the
CLI's CLAUDE.md auto-discovery and auto-memory answer no switch but `--bare`
itself (probed: `claude --help`, 2.1.312), so a `bare: false` launch says so
once at startup. Subscription login itself stays on the CLI's keychain/OAuth
store, which the narrowing does not touch — the lane's probe could not exercise
a live login, so if one ever fails in your environment, `isolate: false` is the
first lever.

The `codex` block carries `isolate` the same way: default **true**, block-only.
It puts `--ignore-user-config` on every `codex exec` spawn — the child then
drops `~/.codex/config.toml`, its hooks, profiles and MCP servers, while
authentication still uses `CODEX_HOME` (probed: `codex exec --help`, 0.154.0) —
and the spawn never defers its sandbox: `-s` always rides, the block's `sandbox`
key when set else `workspace-write`, forced to `read-only` while the host holds
plan or dont-ask mode and never widened by a host mode; `danger-full-access`
reaches the wire only from your own configured spelling. `isolate: false`
restores the config inheritance when your own codex settings are part of the
subscribed workflow. What isolation does not cover: the child's own rollout
files keep landing under `CODEX_HOME`, which is where its login lives. The
route answers `supportsJsonSchema()` false until an authenticated run records
constrained decoding, even though a schema-bearing request already spills its
file to `--output-schema` and removes it on every exit path.

Where a row names two methods, the first is the public entry point and the
second is the method that does the read — cited because that is the one to
grep for. The second name is a private method on `Bootstrap` in every row but
`provider`, `statusLine` and `disabledRules`: `backend()` is public static
because callers outside `chat()` build a backend through it rather than only
through it, and for the other two the second name lives in another class —
`StatusLineCommand::fromSettings()`, public because the runner is testable
without a launch, and `RulesState::new()`, which *consumes* the value that
`chat()` reads and filters through the private
`Bootstrap::rulePacksToDisable()` on the way in. The previous revision of this row named `StatusLineCommand::fromSettings()` first and
`Renderer::renderStatusBar()` second, and neither half fitted the convention:
nothing calls `fromSettings()` on a launch except `Bootstrap::chat()`, and
`renderStatusBar()` does not read the settings key at all — it reads the
already-cached process line.

**`disabledRules` is a LIST of pack names, and a name is a path.** Spell it like
this:

```json
{"disabledRules": ["focus", "style/terse"]}
```

`"focus"` is a pack sitting at `~/.candy-code/rulebooks/focus.md`: flat in its
tier directory, so the basename minus the extension is the whole name.
`"style/terse"` is one directory deeper, at
`~/.candy-code/rulebooks/style/terse.md` — the key is the path RELATIVE TO THE
TIER DIRECTORY, so a bare `"terse"` there selects nothing and a line that looks
like a no-op is really a name that matches no pack. A name pointing at the
repository's own tier — anything under `<repo>/.candy-code/rules`, or the root
`RULES.md`, which is keyed with its extension and outside the toggleable tier —
is inert by design: a session may silence the operator's packs and never a
checkout's, which is the same reason this key is one a project may not set.

LIST, not map. `{"disabledRules": {"terraform": true}}` is the shape the skill
registry keeps in memory for its own disable set, and it is a natural thing to
copy by analogy; as config it decodes to `true` values rather than strings, every
entry is dropped by `Bootstrap::rulePacksToDisable()`, and the file disables
nothing while looking completely serious about it. That is one of the ways this
key fails with no message attached, not the only one: so does the wrong-depth
name two paragraphs above, because a seeded name that matches no pack is simply
never consulted again — nothing in `src/` reads the disable list back out to
compare it with what loaded (`/rules <that name>` will tell you it is unknown, but
only once you think to type it); and so does a value that is not a list at all,
like `"disabledRules": "focus"`, which the filter's non-array guard drops whole.
The launch cannot tell a considered empty list from a typo in a shape, and none of
the three say anything on their own.

**A padded name is the fourth silent spelling, and the one with no shape error to
learn from.** `Bootstrap::rulePacksToDisable()` keeps every string whose `trim()`
is non-empty, so `"focus "` — one stray space from a hand edit — survives the
filter, is stored verbatim by `RulesState::new()` (whose parse step rejects only a
name blank as a whole, never a padded one), and is then compared to each pack's
key with strict identity. A padded name equals no key, so it silences nothing, and
it does so exactly as quietly as the wrong-depth name above.

### The live half of the list: `/rules` is session-scoped, by pinned contract

The same names are a conversation command. `/rules` lists every rule pack the
loader found — both user pack directories, `~/.candy-code/rules` and
`~/.candy-code/rulebooks`, the second holding the named packs of the same tier
(`RuleLoader` walks ten directories across three tiers: user rules, user
rulebooks, user styles, user `~/.claude/rules` and `~/.cursor/rules`, project
rules, project styles, project `.claude/rules` and `.cursor/rules`, root
`RULES.md`) — and it lists them even when they are currently OFF, because a list
that hides what is silenced cannot help you un-silence it. `/rules <name>` flips one pack out of, or back into, the session's
`RulesState`; a pack whose stem sits in both user directories is two packs sharing
one handle, and one toggle silences both
(`RuleLoaderTest::testTheSameStemInBothUserDirectoriesStaysTwoPacksToggledByOneName()`).
The two `styles` directories the same loader walks are not packs and stay out of
this list: an output style is selected with `/output-style <name>`, exactly one is
active for the session at a time, the reserved word `off` clears the slot,
`disabledRules` naming a style is inert, and a selection rides the prompt from the
next turn onward; with no argument, `/output-style` lists the styles found and
their state.
The command's own header states the scope — *"session only — nothing here is
written to config"* — and the scope is pinned at the file level rather than in
prose: `RulesCommandTest::testTogglingAPackLeavesTheConfigFileByteIdentical()`
compares `config.json`'s bytes across a toggle. A flip reports `ON` or `OFF` for
this session and takes effect on the prompt from the next turn onward; a pack
whose frontmatter already says disabled stays off whichever way you toggle, because
the session set only subtracts from the file's intent and never overrules it.

**Persisting a toggle is a deferred step, not an omission.** The ruling in
`prompt_plan.md` kept the byte-identical contract standing and named the
cost of breaking it: a third key through `Chat`'s config-change door would
collide with the two-key invariant above and with the census that guards that
invariant, so the toggle waits for a guarded door of its own. That door now
exists — the settings view's `SettingsWriter` — but `/rules` does not use it, so
a `/rules` decision still dies with the session, and `disabledRules` in one of
your two files is the only way to make one permanent.

And that file value arrives through the **merged** read, which is what makes the
key live rather than decorative: `Bootstrap::chat()` seeds the session's
`RulesState` from `Bootstrap::rulePacksToDisable()` applied to `disabledRules` as
`readUserConfig()` returns it — so both `config.json` and your own
`~/.candy-code/settings.json` can carry it, and no project file can, because the
key sits outside `PROJECT_TIER_KEYS` (the user-tier-only half is derived from the
full list by `LayeredSettings::userTierOnlyKeys()`, never hand-maintained in a
second place). The rationale is the one `instructions` rests on: a rule pack is
the operator's own prompt text — prose you wrote to steer the model — and a
hand-edited list of which of your own prose to withhold at launch is a user-tier
decision by construction. The wiring is pinned end to end: the seed comes from the
user's own config
(`RulesStateWiringTest::testTheLaunchSeedsTheDisableListFromTheUsersOwnConfig()`),
from the merged read and not from either single user file
(`RulesStateWiringTest::testTheSeedListIsBuiltFromTheMergedReadRatherThanFromEitherSingleUserFile()`),
a toggle typed into the launched shell moves the pack out of the prompt that same
session builds
(`RulesStateWiringTest::testAToggleTypedIntoTheLaunchedShellMovesThePackOutOfThePromptItBuilds()`),
and the backend consults the live set per turn rather than freezing it at launch
(`RulesStateWiringTest::testTheBackendReadsItsToggleSetPerTurnRatherThanFreezingItAtLaunch()`).

**`claudeMcpBinary` names a spawn, which is why it is user-tier only.** A
trusted repository's `.mcp.json` may declare a `claude-mcp` entry — but the
entry carries the type and nothing else, and the spawn it requests comes
from this file: `claudeMcpBinary`, an absolute path to an existing,
executable program, plus optional `claudeMcpArgs` (default `mcp serve`,
the documented stdio subcommand) and
`claudeMcpEnv` (literal strings, no `${VAR}` interpolation). A project's
`.candy-code/settings.json` naming them changes nothing: the reader
consults the user files only. The grant is frozen for the process at the
first MCP launch — mid-session edits land next relaunch, the same posture
as `trustedProjectMcp` — and the path itself never appears in the `/mcp`
panel or any transcript row. See the transport section of `docs/MCP.md`
for what a claude-mcp server is and why its own spawn is the execution the
tiers gate.

**`statusLine` runs a command, which is why it is user-tier only.** The shape
is Claude Code's, so a settings file written for that tool carries over:

```json
{"statusLine": {"type": "command", "command": "git branch --show-current"}}
```

The command's stdout becomes one extra segment of the status bar. A project's
`.candy-code/settings.json` may **not** set it, at any trust level — that
would be arbitrary code execution on clone-and-launch, on a timer, with no tool
call and no permission gate in the path. It is the strongest case of the
argument `provider` and `instructions` already rest on.

What the command gets on stdin: one JSON document — the session as it stands
when the run is armed — read to EOF, which is the shape Claude Code's own
status-line scripts expect:

```json
{"session_id": "…", "cwd": "…", "model": {"id": "…", "display_name": "…"},
 "workspace": {"current_dir": "…", "project_dir": "…"}, "version": "…",
 "cost": {"total_cost_usd": null},
 "candy_code": {"provider": "…", "permission_mode": "…",
  "context_tokens": 0, "context_percent": 0, "branch": "…"}}
```

Every key is always present; a value this build cannot measure stays `null`
(no session id before the first save, no branch outside a repository, no cost
before a provider has billed anything — the bar prints `$?` for that same
session, and handing a script a `0` it could bank on would be the lie the bar
refuses), so a script can read the keys without probing for them. A zero
after a priced turn is a measurement and arrives as `0`.
`display_name` is the same
string as `id` until a display label exists. The `candy_code` block is the
superset this build adds; a script written for Claude Code never has to look
at it. The payload is small enough to be written in one non-blocking step, and
a command that never reads stdin still runs normally — the offer is simply
declined and the bytes discarded, with no hang and no warning. Only the
command itself ever sees it, and only because the user configured it: the
payload carries absolute paths of the working directory and project root, the
same paths the command already runs beside with the inherited environment.

What it costs — stated for a command that runs off the TUI thread, in a
forked child of its own, so a slow configured command can never stall
the frame or the Ctrl+C read; the result lands as a `StatusLineResultMsg` when
the child exits:
`StatusLineCommand::REFRESH_SECONDS` (2.0) between runs, and a hard
`StatusLineCommand::TIMEOUT_SECONDS` budget per run — derived as half the
refresh period, so two runs can never overlap — after which the child is
SIGTERMed and then SIGKILLed. A run that times out, exits non-zero, prints
nothing, or writes more than `StatusLineCommand::MAX_OUTPUT_BYTES` (16 KiB)
blanks the segment rather than leaving stale text up — note that the byte cap
BLANKS, it does not paint the first 16 KiB. (This paragraph previously said
output was "capped at `MAX_OUTPUT_BYTES`" and then clipped, which described a
pipeline that does not exist: `exec printf "%020000d" 0` exits 0 and paints
nothing, while the same command at 16000 bytes paints all 16000. Measured at
db20c568 on PHP 8.3.6.)

What a run that does finish gets: its stdout stripped of ANSI and control
bytes, made valid UTF-8 (malformed bytes become U+FFFD), collapsed to one line
(a newline would make the bar wrap, and the bar is the one row that must not),
and clipped to the terminal width by a grapheme-aware measure. stderr is
drained so it cannot deadlock the read, and discarded.

**There is no top-level `model` key**, and it is the one name people look for.
Nothing reads one. The model-shaped keys that exist are `models`, `titleModel`
and `summaryModel`.

**The session's model persists per provider, in `models`** —
`{"<provider>": "<model id>"}`, user tier only (a model is a price). It is
keyed by provider because a model id means nothing to any other provider: one
flat key would send the last provider's model to the next one a `/model`
switch picked. `Bootstrap::selectedModelName()` resolves `--model`, then
`$CANDY_CODE_MODEL`, then the entry for the provider being built, then the
provider's own default — at launch, on every `/model` switch, and for the
status-bar caption alike. The Ctrl+P action called "Switch Model" still writes
`provider`, not a model; `models` is written by `/model <provider> <model>`,
by the settings view's save (see
[Saving from the settings view](#saving-from-the-settings-view)) — both through
the same `SettingsWriter` — or by hand. `/model` saves the entry before it
builds the switched backend, so the provider is constructed on the chosen id
rather than relabelled, and writes the whole map this launch resolves: a
`models` in `config.json` masks one in `settings.json` key-wise, so the
entries a `settings.json` map supplies are carried into `config.json` rather
than masked by it.

**`permissionMode` and `permissionRules` are readable from
`~/.candy-code/settings.json`**, but not through this stack. They go through
`Bootstrap::permissionSettingsLayer()`, which uses the STRICT reader — the one
that refuses to start on a policy file it cannot parse — while this class's
reader is tolerant by contract, treating a malformed file as an absent layer.
Routing the permission keys through the tolerant reader would have handed a
stray comma the power to silently downgrade a session to the permissive
default.

### Why `allowedTools` is user-tier only when `disabledTools` is not

On capability alone the two look equally safe: both only ever shrink the tool
set, neither can add anything. The difference is shape.

A whitelist is defined by what it OMITS, so it is the one form in which a
small, innocuous-looking value deletes almost everything.
`allowedTools: ["Bash"]` removes `Read`, `Edit`, `Write`, `Grep`, `Glob`,
`WebFetch`, `WebSearch`, `doctor`, `Skill` and `Lsp` in one line — and what the
model does next is not less work, it is the *same* work through `Bash`, which
reaches the permission gate as opaque shell text instead of as a reviewable
path. Strictly fewer tools, strictly coarser review.
`Task` is the one built-in the whitelist cannot reach: it is appended after the
filter (`LaunchContext::tools()`), so a chat launched with an agent manager keeps
sub-agent spawning under `allowedTools: ["Bash"]` too.

**A previous version of this page claimed `disabledTools` can only express that
attack "by naming every tool it removes — a value you can see when you read the
file". That is false.** `Bootstrap::filterToolSet()` matches names with
`PermissionRule::matchesToolName()`, which is bare `fnmatch()`, and `fnmatch()`
honours negated character classes. Measured end-to-end **on PHP 8.3.6,
2026-08-22** — and **PHP 8.4 was not exercised**, because this box has only
8.3.6 while CI runs both. The version and the date matter here only as
provenance: `fnmatch()`'s handling of `[!…]` is not version-sensitive, negated
classes are not a recent addition, and no ICU is involved. They are recorded
anyway because an undated figure is how a PHP-8.3-only defect once got written
down as unconditional. Both claims on this page also have live generators
rather than only a date, and they are **two different generators** because they
are two different claims: `Tests\Config\ReadmeSettingsTierClaimTest` re-derives
the *tool set* the glob leaves, and `Tests\Config\GlobFigureDriftTest` re-derives
every *character count* below — including the ones inside the retraction — from
`strlen()` of the glob this page quotes. (That sentence used to name the first
test alone as the generator for both. It is not: it holds the glob as a class
constant and never measures its length, so the count it was credited with
keeping fresh was in fact unpinned on this page and in
`src/Config/LayeredSettings.php` at the same time. The retraction is kept
because "there is a generator" is exactly the claim a reader stops checking.)
In a project you have listed
under `trustedProjectSettings` (an untrusted project's `disabledTools` never
reaches the merge at all, and all thirty-six tools survive):

```json
{ "disabledTools": ["[!B]*"] }
```

Five characters of glob, in a key a project **is** allowed to set, leaving
exactly `Bash` and removing everything else — the same tool set
`allowedTools: ["Bash"]` produces, and the same degradation to opaque shell
text. (This line said "eight characters" until the count was re-derived:
`[!B]*` is five, `"[!B]*"` seven, `["[!B]*"]` nine, and nothing here is eight.
The point the figure was making — that the value names none of the thirty-five tools it
removes — is what survives, so the sentence stays and the number is corrected.
This line once continued
"`src/Config/LayeredSettings.php` and `Bootstrap::reportProjectTierToolRemovals()`
still carry the old figure in their doc-blocks", and neither half is true any
more: `LayeredSettings` was corrected and
`Bootstrap::reportProjectTierToolRemovals()` with it — its clause about
refusing negated character classes now names the glob instead of counting it —
so both carry the retraction rather than the figure. **Across `src/` and
`docs/` the census finds zero remaining sites.** The naming was DROPPED, and
the sentence that used to defend it is corrected here rather than deleted. It
said: "the naming is kept rather than dropped because a list of known-stale
copies is the only thing that makes the next one findable". What is true now:
there is nothing left to name, and a list would be the wrong instrument even
if there were — a list is what went stale once before, when a copy was fixed
and its entry was not. Findability was the right goal; a number derived from
the census is the instrument that reaches it, because it cannot be right about
a tree it no longer describes. And it is asserted rather than believed:
`Tests\Config\GlobFigureDriftTest` censuses `src/` AND `docs/` for paragraphs
that spell the old count without retracting it — `docs/` is in scope because
the shipped defect was a stale sentence on this very page, not in
source — and reds both if a new one appears and if this sentence stops
agreeing with what the census finds. An empty census is a weaker claim than a
census of one, because it also passes in a tree where the scanner has quietly
stopped working, so the same scanner is run against a known-stale fixture in
the same test and must still find it. A THIRD
occurrence was in this file, in the paragraph beginning "The report is the
*effect*, not the pattern" — located by its words rather than by "sixty lines
below", because an offset in prose is the same rot one level up — and is
corrected; a page that re-derives a number and then contradicts itself further
down is worse than one that never re-derived it.)

**Two things narrow this, and both are measured.** An *untrusted* project's
`disabledTools` never reaches the merge — all thirty-six tools survive — so this
needs a `trustedProjectSettings` grant you made yourself. And the layers merge
**key by key, not as a union**: if *you* name any `disabledTools` at all, yours
replaces the project's entirely. Measured: your `["Read"]` against a trusted
project's `["[!B]*"]` removes exactly `Read` and leaves everything the
project's glob named. The gap is open only for an operator who trusted a
repository and set no `disabledTools` of their own.

So the *shape* argument does not hold on its own; the ceiling argument below is
what the split actually rests on. **A trusted project's `disabledTools` can
choose your tool set, and that has not changed** — do not trust
`trustedProjectSettings` on a repository you would not trust with
`allowedTools`.

**What has changed is that it can no longer do so unnoticed.** A trusted
project's tool removals are reported at launch, naming the file, the tools it
took and the tools it left:

```
candy-code: /repo/.candy-code/settings.json (disabledTools) disabled 35 of the
36 tools your own settings left — Read, Edit, Glob, Grep, Write, WebFetch,
doctor, Skill, Lsp, Memory, RepoMap, Prune, Todo, Compress, Workflow, Recall,
Team, ApplyPatch, AskUser, PlanExit, SendMessage, Subagents, InterruptAgent,
PtyRun, Ls, ShellOutput, ShellStop, Schedule, skills_search, SkillWorkshop,
Canvas, Script, ShellSend, NotebookEdit, PlanQueue — leaving: Bash.
```

That is the stderr form, byte for byte. The `candy-code: ` prefix and the
trailing full stop are added by `Bootstrap::warnPermissionConfig()`, not by
`Bootstrap::reportProjectTierToolRemovals()`, so the **transcript** row two
paragraphs down carries the same sentence WITHOUT either of them — the message
the reporter builds ends at `leaving: Bash`. (This block used to be printed
here without the full stop, which made it neither form.)

**In two places, because one of them you cannot read.** The line above goes to
stderr, which is the right channel for `-p` and for the scrollback you get back
after quitting — and which an interactive session cannot show you. Measured on
a real launch under a pty: it printed **0.47 s** before the terminal entered the
alternate screen, and replaying the captured byte stream through a virtual
terminal found no trace of it on the visible screen. The alternate buffer had
painted over it, and the primary buffer does not come back until the session
ENDS — so the warning that your tools had been cut to `Bash` arrived after the
`Bash`-only session was over.

So the same sentence is also seeded into the **transcript**, as a system row,
before the first frame paints. That is the copy an interactive operator reads;
the stderr copy is unchanged and is not going away. Note that the transcript
copy is a UI-only row: since audit 15b-03 a launch notice is never sent to the
model, so a long list costs the transcript space, not tokens on every turn.

The three warnings this paragraph used to name as still-stderr-only — an
unusable provider, a skipped hook file, a rejected permission pattern — have
since migrated through the same seam, along with the agent-preset degradations,
the refused project directories, the skipped skill files, the skipped command
files, the unreadable memory notes, the instruction files and enabled
skill bodies the system prompt leaves out for budget (audit R1), a nonsense
`maxToolSteps` or `maxOutputTokens` (audit R12) and the empty tool set — the
reports that can raise several rows share one call site:
**thirty-seven** call sites in total (`grep -c 'self::warnPermissionConfigInTranscript('
src/Cli/Bootstrap.php`, which agrees with the token scan in
`BootstrapTranscriptSeamCallSiteCensusTest` today; `grep` for the bare
identifier does **not** — it reports roughly double, because most occurrences in
that file are prose). The rule that decided the split is on
`Bootstrap::warnPermissionConfigInTranscript()` — a warning earns a transcript
row iff it names something **the session can no longer do**. Warnings that
report a malformed config entry without the session being diminished
(`trustedProjectHooks[2] is not a project path`, `permissionMode in config.json
is empty so it was ignored`) stay on stderr, because a transcript row per bad
config entry is how a useful notice becomes a wall you scroll past.

**What this paragraph used to say, and what changed.** The count above has read
*fourteen*, then *fifteen*, and both were left behind by the seam it counts:
an earlier pass routed `reportPrunedSessions()`'s retention summary on as the
fifteenth, a later one routed `mcpClient()`'s start-then-throw catch on as
the sixteenth, and neither pass came back to this page. A third corrected it
and then wired it: this sentence is now one of the rows in
`BootstrapTranscriptSeamCallSiteCensusTest::PROSE_SITES`, so the next round that
adds a call site fails a test here instead of leaving a reader to notice. The
stderr-only list above also used to name a third example: `retention
removed 3 sessions`. Both are now wrong, and the second one was the more
interesting mistake — it was the one entry on that list whose subject was data
the launch had **destroyed** rather than a setting it had declined to honour.
Read against the rule the list is decided by, a prune does name something the
session can no longer do: those conversations cannot be resumed, branched,
renamed or rewound, and `/resume` and `candy-code session list` come back
shorter than the user left them. So the **summary** migrated and is
now the fifteenth call site. The reason the example still earns a mention is the
*half* of it that did not move: the **per-session ids** stay on stderr alone,
because one row per deleted session is exactly the per-entry fan-out the cap
below exists to refuse. (These rows used to be re-sent to the model every turn
as well; launch notices are display-only now, so the cap bounds what the user
scrolls past, not what the model is billed for.) The
transcript gets `retention removed 3 unnamed sessions untouched for 30+ days
(ids on stderr)`; stderr gets that line and the ids.

The transcript copy is capped — 36 rows and 400 characters per row, see
`Bootstrap::LAUNCH_NOTICE_LIMIT`. The stderr copy is never clipped and never
capped, so an overflowed launch says so in the transcript and points at the
channel that has the rest.

The report is the *effect*, not the pattern, and that is deliberate. Refusing
negated classes at the project tier would close the five-character version and
nothing else: `["[C-Z]*", "[a-z]*"]` uses no negation, is barely longer, and
also leaves only `Bash` — measured. Restricting the tier to literal names would
close it, at the cost of the use the key was admitted for (a checkout saying
"there is no git server here, stop offering `mcp__git__*`"), and at the cost of
a capability the *operator* granted rather than one an attacker took.

**The server segment of an `mcp__` name is the sanitised spelling, not the key
as typed in `.mcp.json`.** Every byte of the key outside `[A-Za-z0-9-]` is
rewritten to `_` plus its two uppercase hex digits, so the key `github.com/foo`
appears on the wire as `mcp__github_2Ecom_2Ffoo__*` — a `disabledTools` or
permission pattern written against `mcp__github.com/foo__*` matches nothing and
fails silently. `candy-code mcp list` prints this mapping for every server whose
key is rewritten, and the permission prompt always names the tool in exactly the
spelling that will match.

Only the removals a project **actually made** are reported, which follows from
the key-by-key merge above: if your own `disabledTools` displaced the project's
list, the project removed nothing and nothing is said. Re-matching the
project's patterns instead would announce removals that never happened, in
exactly the case where you had already protected yourself.

**There is no floor either, and that is also unchanged.**
`disabledTools: ["*"]` leaves zero tools. The direction is fail-safe, and
`Bootstrap::filterToolSet()`'s doc-block names that spelling as the supported
way to ask for a toolless agent (it is the stated alternative to reading
`allowedTools: []` that way), so it is reported rather than refused — but it is
reported, not handed over in silence.

**That sentence is written about YOU, and the code applies it to a trusted
project as well.** `disabledTools` is a project-tier key, so `["*"]` in a
checkout's `settings.json` reaches the same branch and yields the same empty
tool set — a "supported way to ask for a toolless agent" that the repository,
not the operator, asked for. It is deliberately left that way: both warnings
fire (the removal report names the file, and the empty-set report follows), and
reaching the branch at all needs your own `trustedProjectSettings` grant. But
the justification's authority comes from it being *your* choice, so do not read
it as covering the project tier by itself — the trust grant is what covers that.

And a whitelist is what you reach for when you want a *ceiling*; a ceiling a
checkout can rewrite is not one. That holds by conjunction rather than by
ordering: `Bootstrap::filterToolSet()` keeps a tool if and only if the
allow-list admits it AND the deny-list does not name it, in one expression, so
there is no later stage at which a project's `disabledTools` could re-admit
what your `allowedTools` excluded.

## Compaction thresholds

The `compaction.*` keys move the tiers every context-usage check is judged by. `Bootstrap::chat()` builds the session's `CompactorConfig`
from them (`CompactorConfig::fromSettings()`) and hands that one instance to
every turn, and a save from the settings view rebuilds it
(`Chat::applySettings()`), so in the TUI a change is **live**: the next prompt
is judged by it. A turn already running keeps the config it was sent with. The
`contextPruning.*` reminder keys ride the same config into the engine with each
turn, so they apply from the next turn. A `-p` run reads the keys itself, and a
server session reads them when it starts.

- **The three percentages** — `compaction.reminderPercent` (70),
  `compaction.autoPercent` (85) and `compaction.blockPercent` (95) — are shares
  of the model's context window: the reminder (and the ahead-of-need background
  summary), automatic compaction, and the refusal. They must stay strictly
  ascending; a save that breaks the order is refused, and a hand edit that
  breaks it is ignored as a set, leaving all three at their defaults.
- **`compaction.keepRecent`** (10) is how many recent exchanges a compaction
  keeps in full; the three `compaction.summary…Chars` / `toolOutputChars` keys
  bound what a condensed exchange keeps and what the summariser is shown.
- **What the summary budgets cost** — `compaction.summaryUserChars` (80) and
  `compaction.summaryAssistantChars` (100) bound only the local heuristic, and
  they cost different things: the user budget keeps the head of the message and
  ellipsises the tail, while an assistant reply longer than the assistant
  budget is dropped whole — the summary line carries the marker
  `[exchanged information]` instead of any of its content. Whenever a
  `summaryModel` answers for the exchange, its own summary wins and neither
  budget applies; the heuristic is the fallback `compaction.mode` `llm`
  degrades to, and the only path under `compaction.mode` `heuristic`.
  Both budgets default aggressively because every retained character rides on
  all later prompts: raise them (or set `summaryModel`) when condensed history
  drops the detail you needed, lower them when the summary rows outstay their
  welcome.
- **The absolute caps** sit beside the percentages, and a tier fires at
  whichever is LOWER. **On by default:** the reminder at
  `compaction.reminderTokens` = 100,000 tokens and automatic compaction at
  `compaction.autoTokens` = 200,000. The refusal's cap,
  `compaction.blockTokens`, is unset: the only tier that refuses a prompt
  stays a percentage of the window. `0` turns a cap off.

Why on: a model's quality degrades well before 70% of a 1M-token window, and
a percentage alone scales the wrong way there — the first reminder would land
at 700,000 tokens. The reminder cap only binds on a window over about 142,000
tokens and the automatic one over about 235,000 (70% of 142,857 is 100,000; 85%
of 235,294 is 200,000), so a 128k model behaves exactly as the percentages
always said. The trade-off is cost: on a large
window compaction, and the in-turn step budget that follows
`compaction.autoTokens`, run sooner and more often, and each model-written
summary is billed. DCP's lower pair (50,000 / 100,000) remains available as
`CompactorConfig::smartZone()` or by setting the two keys.

**An absolute tier never refuses a prompt.** The thrash breaker ("compacted N
times in a row") counts only compactions that left the prompt unsent, which
only the percentage refusal (or the spend cap) does. And when the exchanges a
compaction keeps are themselves at or over a cap — so compacting could not get
under it — that tier stands down for the prompt instead of compacting for
nothing; it is judged afresh on the next one. Setting `compaction.blockTokens`
is the one way to let a cap refuse, which is why it is off.

Three more keys replace behaviour that used to be fixed:

- **`compaction.idleOfferSeconds`** (3600) — a session past its whole context
  window that sat untouched this long is offered `/compact` instead of
  sending the prompt (`IdleCompactionPolicy::shouldPrompt()`). `0` never
  offers.
- **`compaction.mode`** (`llm`) — who writes the summaries. `llm` asks the
  summary model, with the local heuristic as its fallback; `heuristic` never
  makes a summarisation call; `off` compacts nothing on its own — no automatic
  tier and no ahead-of-need summary — while `/compact` still asks the summary
  model and the blocking tier still refuses a prompt the window cannot take.
- **`compaction.refillLimit`** (3) — the thrash breaker's limit: how many
  automatic compactions in a row may come straight back over their tier, with
  the prompt unsent, before the next prompt is refused instead of compacted
  again. A user-tier key, not a project one: raised, it lets a session pay for
  more compactions that buy nothing.

`compaction.modelTokenCaps` overrides the three caps per model:
`{"qwen3": {"autoTokens": 300000}, "sglang/qwen3": {"reminderTokens": 0}}` — a
model id, or `provider/model` to pin one deployment (the more specific wins);
a name left out inherits the top-level cap, and `0` clears it for that model.
Every `compaction.*` key but `compaction.refillLimit` is tuning a trusted
project may set: a repository whose exchanges are unusually heavy may move
them, and your own `settings.json` still outranks it.

## Routing model names: `modelAliases`

Presets, workflow tasks, `Task` calls and command frontmatter name models, and
names copied from Claude Code (`sonnet`, `opus`, `haiku`) mean nothing to a
self-hosted server. `modelAliases` in `~/.candy-code/config.json` routes them:

```json
{"modelAliases": {"sonnet": "nvidia/Qwen3.8-Flash-Next-NVFP4", "opus": "nvidia/Qwen3.8-Flash-Next-NVFP4", "haiku": "inherit"}}
```

A mapped name dials its target (a delegation's trail says
`model: <target> (sonnet via modelAliases)`); `inherit` runs on the session's
model without a notice. A name the map does not cover, and the server cannot
serve, still runs on the session's model with a notice — once per name per
workflow run, once per delegated run. Names match trimmed and
case-insensitively, and a target is never looked up again (a target that is
itself a name is refused). It is a Spend key, so only the user tier may set it,
and like every map a higher tier replaces the whole map rather than merging
entries. The same map routes the names you pick directly: `/model`
(terminal and served), `--model`, `$CANDY_CODE_MODEL`, the saved `models`
entries, the `titleModel` family (including the summary model the step
summary and compaction use), the model half of `autoReviewModel`, a skill's or
a prompt hook's `model:`, a primary agent's preset (`/agent use`), and the
`model` that `candy-code import claude` brings in. There a tier name the map
does not cover is no choice: the default model runs, with a notice where the
door has one (a launch notice, the `/model` reply, a stderr line for
`autoReviewModel`, the run's announcement for a workflow stage), and the
import skips it by name. Any other unmapped name is dialed as typed. A
target that is itself a tier name (`"fast": "opus"`) is refused, since one hop
would dial the tier name; a stage routed through the map leaves one quiet
`model: <target> (<name> via modelAliases)` line on its run.

## The model catalog the palette lists

The model rows the Ctrl+P "Switch Model" palette and `candy-code models all`
show are three tiers merged by `ModelCatalog::merge()`, and the order is the
order you read them in:

1. **What this session actually speaks** — the model running now when it runs
   on that provider, the id saved for it under `models`, and the provider's
   configured default (`ModelChoice::paletteLabels()`), each once.
2. **The endpoint's own answer** — a bounded sweep of its model list, asked
   only of a provider that speaks one, and only of the provider your backend
   is already on.
3. **LiteLLM's names** for that provider's hosted family. `sglang` and
   `custom` have no attribution row and so contribute no third tier: guessing
   a hosted family for a self-hosted base is the same error the pricing table
   refuses, and a local id would otherwise appear beside hosted look-alikes.

A label already emitted by an earlier tier is dropped, so tier precedence and
row order are one list, and the whole thing caps at
`ModelCatalog::MAX_ROWS` (64) rows per provider — a hosted catalog with
thousands of ids never turns the palette into an ocean.

Only the leading tier is yours to configure. Making the endpoint's live
answer outrank the ids you set is a possible alternative and was not taken:
what you typed is what the top row should be, and the order above is the one
shipped.

Both fetches run from update-side code only (a palette open, a `/model`),
memoise per process — a null for a minute, so an unreachable endpoint is
asked about once a minute at most and not per keystroke — and the render path reads nothing but
memos. A cold catalog therefore means a shorter list, never a stalled frame.

## Every key

Every key any settings file can carry, layered or not, generated from
`SettingsSchema` by `php tools/gen-settings-doc.php --write` — do not edit the
table by hand; `SettingsSchemaDocDriftTest` reds when it is stale. **Tiers**:
`P` the two project files (a trusted project only), `U`
`~/.candy-code/settings.json`, `C` `~/.candy-code/config.json` (or the
`--config` file). **Env / flag** outranks every file. **Applies** is when a
saved change takes effect: `live`, `next turn`, `restart`, or `next launch` for
the keys frozen for the life of the process. **Risk** is what a hostile value
could cost; only `cosmetic`, `narrowing` and `tuning` keys may ever be
project-settable.

<!-- settings:begin -->
| Key | Category | Type | Default | Tiers | Env / flag | Applies | Risk |
|---|---|---|---|---|---|---|---|
| `provider` | Model & Provider | string | unset | U C | `CANDY_CODE_PROVIDER` | live | egress |
| `models` | Model & Provider | object | `{}` | U C | `CANDY_CODE_MODEL`, `--model` | restart | spend |
| `providers` | Model & Provider | object | `{}` | U C | — | restart | egress |
| `titleModel` | Model & Provider | string | unset | U C | `CANDY_CODE_TITLE_MODEL` | restart | spend |
| `summaryModel` | Model & Provider | string | unset | U C | `CANDY_CODE_SUMMARY_MODEL` | restart | spend |
| `advisorModel` | Model & Provider | string | unset | U C | `CANDY_CODE_ADVISOR_MODEL` | restart | spend |
| `maxOutputTokens` | Model & Provider | int | unset | U C | — | next turn | spend |
| `modelPrices` | Model & Provider | object | `{}` | U C | — | restart | spend |
| `modelAliases` | Model & Provider | object | `{}` | U C | — | next turn | spend |
| `extraBody` | Model & Provider | object | unset | U C | — | restart | egress |
| `thinkingBudget` | Model & Provider | int | unset | U C | — | restart | spend |
| `reasoningEffort` | Model & Provider | string | unset | U C | — | live | spend |
| `serviceTier` | Model & Provider | string | unset | U C | `CANDY_CODE_SERVICE_TIER` | restart | spend |
| `promptCache` | Model & Provider | bool | `true` | U C | `CANDY_CODE_DISABLE_PROMPT_CACHE` | restart | spend |
| `parallelToolCalls` | Agent loop | bool | `true` | P U C | `CANDY_CODE_DISABLE_PARALLEL_TOOL_CALLS` | next turn | tuning |
| `parallelToolDeadlineSeconds` | Agent loop | int | `90` | P U C | `CANDY_CODE_PARALLEL_TOOL_DEADLINE` | next turn | tuning |
| `maxToolSteps` | Agent loop | int | unset | U C | — | live | spend |
| `maxCostUsd` | Agent loop | number | unset (no cap) | U C | `CANDY_CODE_MAX_COST` | live | spend |
| `agentStallSeconds` | Agent loop | int | 0 (off) | C | — | live | tuning |
| `compaction.reminderPercent` | Context & Compaction | int | `70` | P U C | — | live | tuning |
| `compaction.autoPercent` | Context & Compaction | int | `85` | P U C | — | live | tuning |
| `compaction.blockPercent` | Context & Compaction | int | `95` | P U C | — | live | tuning |
| `compaction.keepRecent` | Context & Compaction | int | `10` | P U C | — | live | tuning |
| `compaction.summaryUserChars` | Context & Compaction | int | `80` | P U C | — | live | tuning |
| `compaction.summaryAssistantChars` | Context & Compaction | int | `100` | P U C | — | live | tuning |
| `compaction.toolOutputChars` | Context & Compaction | int | `2000` | P U C | — | live | tuning |
| `compaction.reminderTokens` | Context & Compaction | int | `100000` | P U C | — | live | tuning |
| `compaction.autoTokens` | Context & Compaction | int | `200000` | P U C | — | live | tuning |
| `compaction.blockTokens` | Context & Compaction | int | unset (no cap) | P U C | — | live | tuning |
| `compaction.modelTokenCaps` | Context & Compaction | object | `{}` | P U C | — | live | tuning |
| `compaction.idleOfferSeconds` | Context & Compaction | int | `3600` | P U C | — | live | tuning |
| `compaction.mode` | Context & Compaction | enum | `llm` | P U C | — | live | tuning |
| `compaction.refillLimit` | Context & Compaction | int | `3` | U C | — | live | spend |
| `compaction.idleAuto` | Context & Compaction | enum | `off` | U C | — | live | tuning |
| `promptCache.keepWarm` | Context & Compaction | int | `0` | U C | — | restart | spend |
| `contextPruning.minContextTokens` | Context & Compaction | int | unset (60% of the automatic-compaction point) | P U C | — | next turn | tuning |
| `contextPruning.maxContextTokens` | Context & Compaction | int | unset (90% of the automatic-compaction point) | P U C | — | next turn | tuning |
| `contextPruning.nudgeFrequency` | Context & Compaction | int | `5` | P U C | — | next turn | tuning |
| `contextPruning.iterationNudgeThreshold` | Context & Compaction | int | `10` | P U C | — | next turn | tuning |
| `contextPruning.compress` | Context & Compaction | enum | `manual` | C | — | next turn | tuning |
| `symbolMap.enabled` | Context & Compaction | bool | `true` | C | `CANDY_CODE_DISABLE_SYMBOL_MAP` | restart | narrowing |
| `repoMap.enabled` | Context & Compaction | bool | `true` | P U C | — | next turn | narrowing |
| `repoMap.maxBytes` | Context & Compaction | int | `8192` | U C | — | next turn | spend |
| `env.gitDiffAfterWrites` | Context & Compaction | bool | `true` | P U C | — | next turn | narrowing |
| `env.diffMaxBytes` | Context & Compaction | int | `8192` | U C | — | next turn | spend |
| `notices.transcriptLimit` | Context & Compaction | int | `56` | C | — | restart | tuning |
| `history.maxUserTurns` | Context & Compaction | int | 0 (no limit) | P U C | — | live | tuning |
| `contextPruning.toolResultKeepTurns` | Context & Compaction | int | 10 (0 = off) | P U C | — | live | tuning |
| `contextPruning.toolResultMinChars` | Context & Compaction | int | `4000` | P U C | — | live | tuning |
| `contextPruning.toolResultPlaceholderChars` | Context & Compaction | int | 0 (off) | P U C | — | live | tuning |
| `contextWindow` | Context & Compaction | JSON | unset | U C | — | restart | tuning |
| `contextPruning.mode` | Context & Compaction | enum | `auto` | C | `CANDY_CODE_CONTEXT_PRUNING` | next turn | tuning |
| `permissionMode` | Permissions | enum | `default` (TUI, `-p`); `bypass-permissions` (daemon) | U C | `CANDY_CODE_PERMISSION_MODE`, `--permission-mode` | restart | security |
| `permissionRules` | Permissions | JSON | `[]` | U C | — | restart | security |
| `autoReview` | Permissions | bool | `false` stored; UNSET still engages whenever a reviewable model exists (every review is a paid call) — an explicit `false` is the opt-out | U C | `CANDY_CODE_DISABLE_AUTO_REVIEW` | restart | spend |
| `autoReviewScope` | Permissions | enum | `shell` | U C | — | live | spend |
| `autoReviewModel` | Permissions | string | `` | U C | — | restart | spend |
| `permissions.autoStrikeLimit` | Permissions | int | `3` | U C | — | next turn | security |
| `permissions.autoTotalLimit` | Permissions | int | `20` | U C | — | next turn | security |
| `permissions.autoAllowReadOnly` | Permissions | bool | `true` | P U C | — | next turn | narrowing |
| `redactToolOutput` | Permissions | bool | `false` | U C | — | next turn | security |
| `secretEnvAllowlist` | Permissions | list | `[]` | U C | — | restart | security |
| `trustedProjectHooks` | Permissions | list | `[]` | C | — | next launch | security |
| `trustedProjectMcp` | Permissions | list | `[]` | C | — | next launch | security |
| `trustedProjectCommands` | Permissions | list | `[]` | C | — | next launch | security |
| `trustedProjectSettings` | Permissions | list | `[]` | C | — | next launch | security |
| `trustedBundleCommands` | Permissions | list | `[]` | C | — | next launch | security |
| `trustedBundleChannels` | Permissions | list | `[]` | C | — | next launch | security |
| `mcpPromptShell` | Permissions | list | `[]` | C | — | next launch | security |
| `allowedTools` | Tools | list | unset | U C | — | restart | security |
| `disabledTools` | Tools | list | `[]` | P U C | — | restart | narrowing |
| `references` | Tools | JSON | `[]` | U C | — | restart | security |
| `additionalDirectories` | Tools | list | `[]` | U C | — | restart | security |
| `bashSandbox` | Tools | enum | `off` | U C | — | restart | security |
| `bashSandboxNestedUserns` | Tools | bool | `false` | U C | — | restart | security |
| `sandboxScope` | Tools | list | `[]` | U C | — | restart | security |
| `sandboxAllowedDomains` | Tools | list | `[]` | U C | — | restart | security |
| `testCommand` | Tools | string | unset | U C | — | restart | exec |
| `autoTest` | Tools | bool | `false` | U C | — | restart | exec |
| `toolOutputCapBytes` | Tools | int | `65536` | U C | — | next turn | spend |
| `mcpResultCapBytes` | Tools | int | `65536` | U C | — | next turn | spend |
| `readMaxBytes` | Tools | int | `1048576` | U C | — | next turn | spend |
| `readPageLines` | Tools | int | `2000` | U C | — | next turn | spend |
| `readPageBytes` | Tools | int | `51200` | U C | — | next turn | spend |
| `toolSpillWindowPercent` | Tools | int | `30` | U C | — | next turn | spend |
| `toolInstructionCapBytes` | Tools | int | `16384` | U C | — | next turn | spend |
| `toolSpillCaptureBytes` | Tools | int | `4194304` | P U C | — | next turn | tuning |
| `toolSpillMinCapBytes` | Tools | int | `8192` | P U C | — | next turn | tuning |
| `globMaxMatches` | Tools | int | `1000` | P U C | — | next turn | tuning |
| `webFetchMaxBytes` | Tools | int | `2097152` | P U C | — | next turn | tuning |
| `webFetchTimeoutSeconds` | Tools | int | `30` | P U C | — | next turn | tuning |
| `webSearchMaxResults` | Tools | int | `10` | P U C | — | restart | tuning |
| `webSearchTimeoutSeconds` | Tools | int | `30` | P U C | — | restart | tuning |
| `webSearchEndpoint` | Tools | URL | unset: no default; WebSearch refuses every call until one is set | U C | `CANDY_CODE_SEARCH_ENDPOINT` | restart | egress |
| `webSearchBackend` | Tools | enum | `searxng` | U C | — | restart | egress |
| `bashInteractiveIdleSeconds` | Tools | number | `8` | P U C | — | next turn | tuning |
| `bashTimeoutSeconds` | Tools | int | `120` | P U C | — | next turn | tuning |
| `bashMaxTimeoutSeconds` | Tools | int | `21600` | P U C | — | next turn | tuning |
| `chatToolTimeoutSeconds` | Tools | int | `30` | P U C | — | next turn | tuning |
| `grepTimeoutSeconds` | Tools | int | `60` | P U C | — | next turn | tuning |
| `requireReadBeforeWrite` | Tools | bool | `false` | U C | — | next turn | narrowing |
| `sd.baseUrl` | Media | URL | unset: no default; media generation refuses until one is set | U C | `CANDY_CODE_SD_BASE_URL` | restart | egress |
| `sd.apiKey` | Media | secret | ${VAR} honoured: `${SD_API_KEY}` reads the env var, and an unset one resolves to empty (no key sent) | U C | — | restart | security |
| `sd.timeoutSeconds` | Media | int | `300` | U C | — | next turn | tuning |
| `sd.defaultModel` | Media | string | unset: the model the server already has loaded answers | U C | — | restart | tuning |
| `ui.imageRenderMode` | Media | enum | `auto` | U C | `CANDY_CODE_MEDIA_RENDER_MODE` | restart | cosmetic |
| `sd.presets` | Media | object | {}: the media form offers only its built-in defaults | U C | — | restart | tuning |
| `ui.mediaDisplayOverrides` | Media | object | {}: every render mode displays at its built-in size | U C | — | restart | cosmetic |
| `sd.savePattern` | Media | string | `[date]-[time]-[seed]-[number]` | U C | — | restart | cosmetic |
| `voice.baseUrl` | Media | URL | unset: no default; voice input stays off until one is set | U C | — | restart | egress |
| `voice.apiKey` | Media | secret | ${VAR} honoured: `${OPENAI_API_KEY}` reads the env var, and an unset one resolves to empty (no key sent) | U C | — | restart | security |
| `voice.model` | Media | string | `whisper-1` | U C | — | restart | tuning |
| `voice.language` | Media | string | unset: the endpoint detects the language itself | U C | — | restart | tuning |
| `voice.maxSeconds` | Media | int | `120` | U C | — | restart | tuning |
| `rules.standingMaxBytes` | Memory & Rules | int | `65536` | C | — | next turn | prompt |
| `skills.pathNudges` | Memory & Rules | bool | `true` | P U C | — | next turn | narrowing |
| `memory.projectNoteMaxBytes` | Memory & Rules | int | `8192` | C | — | live | tuning |
| `memory.promptMaxEntries` | Memory & Rules | int | `40` | C | — | next turn | prompt |
| `memory.promptMaxBytes` | Memory & Rules | int | `4096` | C | — | next turn | prompt |
| `memory.entryMaxBytes` | Memory & Rules | int | `512` | C | — | next turn | prompt |
| `memory.userMaxEntries` | Memory & Rules | int | `4` | C | — | next turn | prompt |
| `memory.userMaxBytes` | Memory & Rules | int | `1024` | C | — | next turn | prompt |
| `memory.autoConsolidate` | Memory & Rules | bool | `true` | C | `CANDY_CODE_DISABLE_AUTO_MEMORY` | next turn | spend |
| `memory.dreamIntervalSeconds` | Memory & Rules | int | `7200` | C | — | next turn | spend |
| `memory.dreamProposeSkills` | Memory & Rules | bool | `false` | C | — | next turn | prompt |
| `instructions` | Memory & Rules | list | `[]` | U C | — | restart | prompt |
| `instructions.walkToRoot` | Memory & Rules | bool | `false` | U C | — | restart | prompt |
| `instructionsExclude` | Memory & Rules | list | `[]` | U C | — | restart | prompt |
| `disabledRules` | Memory & Rules | list | `[]` | U C | — | restart | prompt |
| `embeddingModel` | Memory & Rules | string | unset | U C | — | next turn | spend |
| `disabledSkills` | Skills | list | `[]` | P U C | — | restart | narrowing |
| `enabledSkills` | Skills | list | `[]` | U C | — | restart | prompt |
| `pluginPaths` | Skills | list | `[]` | U C | — | restart | prompt |
| `skills.listingMaxBytes` | Skills | int | `8192` | C | — | next turn | prompt |
| `subagentModel` | Sub-agents | string | unset | U C | — | restart | spend |
| `subagentMaxTurns` | Sub-agents | int | no cap | U C | — | next turn | spend |
| `subagentTimeoutSeconds` | Sub-agents | int | no limit | U C | — | next turn | spend |
| `subagentMaxConcurrent` | Sub-agents | int | no cap | U C | — | restart | spend |
| `subagentMaxDepth` | Sub-agents | int | `3` | U C | — | next turn | spend |
| `subagentMaxActive` | Sub-agents | int | no cap | U C | — | next turn | spend |
| `task.backgroundDefault` | Sub-agents | bool | `false` | U C | — | next turn | tuning |
| `workflow.background` | Sub-agents | bool | `true` | U C | — | next turn | tuning |
| `workflow.keepRuns` | Sub-agents | int | `100` | U C | — | next turn | tuning |
| `includeGitInstructions` | Git & Automation | bool | `true` | P U C | — | restart | narrowing |
| `attribution` | Git & Automation | object | unset | U C | — | restart | prompt |
| `lsp` | Git & Automation | object | unset | U C | — | restart | exec |
| `lspAutoDetect` | Git & Automation | bool | `false` | U C | — | restart | exec |
| `autoCommit` | Git & Automation | enum | `off` | U C | — | restart | exec |
| `theme` | Interface | enum | `dark` | P U C | — | live | cosmetic |
| `statusLine` | Interface | object | unset | U C | — | live | exec |
| `layout` | Interface | JSON | unset | U C | — | live | cosmetic |
| `notify` | Interface | enum | `off` | P U C | — | restart | cosmetic |
| `watchFiles` | Interface | bool | `false` | U C | — | restart | prompt |
| `queueMode` | Interface | enum | `steer` | P U C | — | live | tuning |
| `terminalBackground` | Interface | enum | `auto` | P U C | `CANDY_CODE_BACKGROUND` | live | cosmetic |
| `mouse` | Interface | bool | `true` | P U C | `CANDY_CODE_DISABLE_MOUSE` | live | cosmetic |
| `mouseClicks` | Interface | bool | `true` | P U C | `CANDY_CODE_DISABLE_MOUSE_CLICKS` | live | cosmetic |
| `mouseHover` | Interface | bool | `true` | P U C | — | live | cosmetic |
| `scrollWheelLines` | Interface | int | `3` | P U C | — | live | cosmetic |
| `doubleEscSeconds` | Interface | number | `0.6` | P U C | — | live | cosmetic |
| `resumeCostWarnUsd` | Interface | number | `0.25` | P U C | — | live | tuning |
| `paletteMru` | Interface | int | `8` | P U C | — | live | cosmetic |
| `agentListLingerSeconds` | Interface | int | `10` | C | — | live | tuning |
| `diffPreviewRows` | Interface | int | `24` | P U C | — | live | cosmetic |
| `diffStyle` | Interface | enum | `auto` | P U C | — | live | cosmetic |
| `toolOutputPreviewLines` | Interface | int | `10` | P U C | — | live | cosmetic |
| `sessionRetentionDays` | Interface | int | `0` | U C | `CANDY_CODE_SESSION_RETENTION_DAYS` | restart | tuning |
| `sessions.autoTitle` | Interface | bool | `true` | P U C | `CANDY_CODE_DISABLE_AUTO_TITLE` | live | narrowing |
| `promptSuggestions` | Interface | bool | `true` | P U C | `CANDY_CODE_DISABLE_PROMPT_SUGGESTIONS` | live | narrowing |
| `promptSuggestionHistory` | Interface | int | `12` | U C | — | live | spend |
| `sessions.awayRecap` | Interface | bool | `true` | P U C | `CANDY_CODE_DISABLE_AWAY_RECAP` | live | narrowing |
| `expandToolOutput` | Interface | bool | `false` | P U C | — | live | cosmetic |
| `maxCheckpoints` | Interface | int | `100` | U C | — | live | tuning |
| `keybindings` | Interface | object | `{}` | U C | — | reload | tuning |
| `vimMode` | Interface | bool | `false` | U C | — | live | cosmetic |
| `screenReader` | Interface | bool | `false` | U C | — | live | cosmetic |
| `transcriptJsonl` | Interface | bool | `false` | U C | — | restart | tuning |
| `lintCommands` | Hooks & MCP | object | `{}` | U C | — | restart | exec |
| `formatCommands` | Hooks & MCP | object | `{}` | U C | — | restart | exec |
| `formatAuto` | Hooks & MCP | bool | `false` | U C | — | restart | exec |
| `hooksDefaultTimeoutSeconds` | Hooks & MCP | number | `60` | C | — | restart | tuning |
| `disabledMcpServers` | Hooks & MCP | list | `[]` | P U C | — | restart | narrowing |
| `mcp.enabled` | Hooks & MCP | bool | `true` | U C | `CANDY_CODE_MCP_DISABLE` | restart | exec |
| `mcp.lazySchemaTokens` | Hooks & MCP | int | `8000` | U C | — | restart | tuning |
| `claudeMcpBinary` | Hooks & MCP | path | unset | C | — | next launch | exec |
| `claudeMcpArgs` | Hooks & MCP | list | unset | C | — | next launch | exec |
| `claudeMcpEnv` | Hooks & MCP | object | unset | C | — | next launch | security |
| `server.host` | Server | string | `127.0.0.1` | C | `CANDY_CODE_SERVER_HOST` | restart | security |
| `server.port` | Server | int | `7420` | C | `CANDY_CODE_SERVER_PORT` | restart | security |
| `server.allowedOrigins` | Server | list | `[]` | C | `CANDY_CODE_SERVER_ALLOWED_ORIGINS` | restart | security |
| `server.allowedHosts` | Server | list | `[]` | C | `CANDY_CODE_SERVER_ALLOWED_HOSTS` | restart | security |
| `server.allowedIps` | Server | list | `[]` | C | `CANDY_CODE_SERVER_ALLOWED_IPS` | restart | security |
| `server.trustedProxies` | Server | list | `[]` | C | — | restart | security |
| `server.maxOpenSessions` | Server | int | `32` | C | — | restart | security |
| `server.maxConcurrentTurns` | Server | int | `4` | C | — | restart | security |
| `server.askTimeoutSeconds` | Server | number | `0` | C | — | restart | security |
| `server.drainSeconds` | Server | number | `10` | C | — | restart | security |
| `server.allowBypass` | Server | bool | `false` | C | — | restart | security |
| `server.dirBrowse` | Server | bool | `false` | C | — | restart | security |
| `server.clientTools` | Server | bool | `false` | C | — | restart | security |
| `server.browseRoot` | Server | path | unset | C | — | restart | security |
| `webhooks` | Server | object | `{}` | C | — | restart | security |
| `webhooksOut` | Server | object | `{}` | C | — | restart | security |
| `channels.discord` | Server | object | `{}` | C | — | restart | security |
| `channels.msteams` | Server | object | `{}` | C | — | restart | security |
| `turnIdleTimeoutSeconds` | Advanced | int | `120` | C | — | next turn | tuning |
| `connectTimeoutSeconds` | Advanced | number | `15` | P U C | `CANDY_CODE_CONNECT_TIMEOUT` | restart | tuning |
| `streamIdleTimeoutSeconds` | Advanced | int | `3600` | C | — | next turn | tuning |
| `streamHeaderTimeoutSeconds` | Advanced | number | `120` | C | — | next turn | tuning |
| `providerRetryAttempts` | Advanced | int | `3` | P U C | — | next turn | tuning |
| `providerRetryBaseBackoffMs` | Advanced | int | `500` | P U C | — | next turn | tuning |
| `temperature` | Advanced | number | unset (`0.7`) | C | — | next turn | tuning |
| `debug.skills` | Advanced | bool | `false` | U C | `CANDY_CODE_DEBUG_SKILLS` | restart | cosmetic |
| `debug.commands` | Advanced | bool | `false` | U C | `CANDY_CODE_DEBUG_COMMANDS` | restart | cosmetic |
| `debug.rules` | Advanced | bool | `false` | U C | `CANDY_CODE_DEBUG_RULES` | restart | cosmetic |
| `debug.stream` | Advanced | bool | `false` | U C | `CANDY_CODE_DEBUG_STREAM` | restart | cosmetic |
<!-- settings:end -->

## Saving from the settings view

The settings view (`/settings`) holds an edit set — values staged against a
tier — and saves it through `Config\Settings\SettingsWriter`, a write door of
its own. It is **not** `Chat`'s config-change door, so that door still carries
exactly `provider` and `theme`; `SettingsWriterCensusTest` pins who may write
`config.json` at all, and who saves through the writer: this view (its save and
its trust action), `/model`'s model choice, the server's `settings.set` — the
web UI's settings form — `/skills enable` and `/skills disable`, which rewrite
your `disabledSkills` list, `/effort`, which saves the `reasoningEffort` tier
(and `auto` deletes it) from the terminal's dial and, over the same shared
dial, from a served session's `/effort` host command, and the permission
modal's `p`, which appends the
scope it saves to `permissionRules` (see
[`PERMISSIONS.md`](PERMISSIONS.md#ask-needs-somewhere-to-ask)). That form
is generated from the same
schema as this view and shows the same things — each field's tier, where its
value comes from, the environment or flag lock, when a change applies, and the
save preview — but it may write only the cosmetic, tuning and narrowing keys,
to your config or a trusted project's local or shared (committed) file, never
to this session's tier.

| Tier | File | Keys |
|---|---|---|
| **You** (default) | `config.json` — `Bootstrap::userConfigPath()`, so `--config` moves it — through `Bootstrap::writeUserConfig()`, the one writer that file already has | every editable key except `provider` and `theme`, whose live commands (`/model`, `/theme`) are their writers |
| **This project (local)** | `<root>/.candy-code/settings.local.json` | the project-settable keys only, and only for a project you already trust |
| **This project (shared)** | `<root>/.candy-code/settings.json` — the **committed** file, so the preview warns that everyone who clones the repository and trusts it gets the value; one step below the local file, which still outranks it | the same keys, under the same trust gate, as the local file |
| **This session only** | nothing — the values live in memory, above every file, until the process exits | the keys that apply without a restart (listed under the next section's table); never `provider`, which `/model` switches |

A project tier writes a file that does not exist yet (and its `.candy-code`
directory) as readily as one that does, but never through a link: the file
must be one the merge would read back, so a `.candy-code` that is a symlink,
or a settings file that is one, is refused rather than written through.

Your `settings.json` is never written. A save to **You** outranks it, so the value
sticks; the preview says when your `settings.json` is the value it overrides,
and — for a project-tier save — when one of your own files, the environment or
a flag still outranks the file being written.

Before anything is written the view shows a preview: the target file, a
unified diff of its JSON (sugar-diff), and when each change applies. A save is
refused, with the reason, for a key the schema does not define or marks
read-only, for a value of the wrong type or outside its range, for a
`permissionMode` that is not a mode (the launch would refuse it), for a
`permissionRules` list the launch would not load whole — judged by the
launch's own parser, `Bootstrap::permissionRules()`, so a rule with no
`pattern`, an `action` that is not `allow`, `deny` or `ask`, or a pattern the
grammar rejects refuses the save rather than being skipped at the next launch
(a skipped `deny` would widen what runs), for a
`modelPrices` entry that is not `{"input": n, "output": n}` with non-negative
numbers (an optional `cached` likewise), for a `modelAliases` map whose name is
empty or `inherit`, whose target is not a model id (or `inherit`), or whose
target is itself a name in the map, for a
project-tier key a project may not set, and for the trust lists — those change
only through the confirmed trust action, on your `config.json` alone, and like
every trust grant they apply from the next launch. **A reset deletes the key**
rather than writing its default, so a later change to the default still reaches
you; an explicit `null` is refused, because in a settings file `null` is a value
that masks every lower layer. A `config.json` that exists but is not a JSON
object is never overwritten.

The keys, all plain letters (no `Ctrl+S`/`Ctrl+R`: both are already taken):

| Key | Does |
|---|---|
| `Enter` | Edit the highlighted setting in its field; `Enter` again stages the value, `Esc` drops it |
| `r` | Stage a reset of the highlighted setting (the save deletes the key) |
| `t` | Switch the tier the save writes to |
| `s` | Show the save preview of everything staged |
| `y` / `Enter` | In the preview: write it. `n` / `Esc` goes back with everything still staged |
| `Enter` on a `trustedProject*` list | Ask whether to trust this project for it; `y` runs the confirmed trust action, `n` cancels |
| `Esc` with changes staged | Ask before closing: `d` discards them, `k` keeps editing, `s` previews the save |
| `↑` / `↓` in the preview | Scroll a preview taller than the view (or `k` / `j`) |
| `i` | Below 70 columns or 18 rows the view is a single column: show the highlighted key's details in the list's place, and back |
| `e` | Open the file the chosen tier saves to in your editor (`$VISUAL`, else `$EDITOR`, else `vi`) — or, on the **Files** tab, the highlighted file. When the editor exits the view re-reads every layer, names the settings the edit changed and applies them as a save would; a file the edit left unparseable is said so and nothing is applied from it |
| `x` | Export a settings profile: a path prompt (`Enter` writes it, `Esc` cancels), pre-filled with `profiles/settings-profile.json` beside your `config.json` |
| `p` | Import a settings profile: a path prompt; `Enter` stages its settings on the chosen tier — nothing is written until `s` and `y` |

What the view does not let you change says so. A key an environment variable
or a flag sets is **locked** — read-only here, with the variable named, because
it outranks every file a save could write. A key with no field (the trust
lists, `layout`) says where it *is* changed. `permissionRules` is edited as one
JSON list, in order — `[{"pattern": "Bash(rm *)", "action": "deny"}, …]` — and
saved only to **You**, after the launch's own parser has accepted every rule.
A nested map —
`modelPrices`, `lintCommands`, `lsp`, `statusLine`, `attribution`, `extraBody`,
`compaction.modelTokenCaps` — is edited as one JSON object. `models` edits the
active provider's entry, and `<provider>=<model id>` edits any other's
(`<provider>=` clears it). A staged change the chosen tier would refuse is
marked `✗` on its row and named on the status line as soon as it is staged or
the tier changes. The preview lists each change — the value the file holds now,
the one it will hold, and when it applies — above the diff. The search also
matches the environment variable and flag that override a key, and a query of
several words finds the keys holding every one of them.

The confirmed trust action adds this launch's project root to that list in your
`config.json` (`SettingsWriter::grantTrust()`), and like every trust grant it
applies from the next launch.

A **settings profile** is the settings your files and this session set, as one
flat JSON object — the same shape as a settings file, so it can be dropped in
as one. An export leaves out defaults, values an environment variable or a
flag supplied, secrets (any key the wire protocol masks), the trust lists and
the keys the app writes itself; the file is written owner-only. An import
stages each key the chosen tier takes; a key that is not a setting, one the
tier refuses (`provider` and `theme` on **You**, a user-only key on a project
tier) and a value already in force are named on the status line rather than
staged.

A save made while a turn is running says so in its preview: that turn read its
settings when it started, so the change reaches the next turn at the earliest.

Saved is not applied: see the next section for when each key takes effect.

## When a change takes effect

**A save from the settings view** applies each key by its apply mode — the
**Applies** column of the table above, generated from `SettingsSchema`:

<!-- settings:apply:begin -->
| Applies | When a saved change takes effect | Keys |
|---|---|---|
| live | At once, in the running session (`Chat::applySettings()`); a key that rebuilds the engine waits for a running turn to end | `provider`, `reasoningEffort`, `maxToolSteps`, `maxCostUsd`, `agentStallSeconds`, `compaction.reminderPercent`, `compaction.autoPercent`, `compaction.blockPercent`, `compaction.keepRecent`, `compaction.summaryUserChars`, `compaction.summaryAssistantChars`, `compaction.toolOutputChars`, `compaction.reminderTokens`, `compaction.autoTokens`, `compaction.blockTokens`, `compaction.modelTokenCaps`, `compaction.idleOfferSeconds`, `compaction.mode`, `compaction.refillLimit`, `compaction.idleAuto`, `history.maxUserTurns`, `contextPruning.toolResultKeepTurns`, `contextPruning.toolResultMinChars`, `contextPruning.toolResultPlaceholderChars`, `autoReviewScope`, `memory.projectNoteMaxBytes`, `theme`, `statusLine`, `layout`, `queueMode`, `terminalBackground`, `mouse`, `mouseClicks`, `mouseHover`, `scrollWheelLines`, `doubleEscSeconds`, `resumeCostWarnUsd`, `paletteMru`, `agentListLingerSeconds`, `diffPreviewRows`, `diffStyle`, `toolOutputPreviewLines`, `sessions.autoTitle`, `promptSuggestions`, `promptSuggestionHistory`, `sessions.awayRecap`, `expandToolOutput`, `maxCheckpoints`, `vimMode`, `screenReader` |
| next turn | From the next turn: the engine re-reads the merged settings at every turn start | `maxOutputTokens`, `modelAliases`, `parallelToolCalls`, `parallelToolDeadlineSeconds`, `contextPruning.minContextTokens`, `contextPruning.maxContextTokens`, `contextPruning.nudgeFrequency`, `contextPruning.iterationNudgeThreshold`, `contextPruning.compress`, `repoMap.enabled`, `repoMap.maxBytes`, `env.gitDiffAfterWrites`, `env.diffMaxBytes`, `contextPruning.mode`, `permissions.autoStrikeLimit`, `permissions.autoTotalLimit`, `permissions.autoAllowReadOnly`, `redactToolOutput`, `toolOutputCapBytes`, `mcpResultCapBytes`, `readMaxBytes`, `readPageLines`, `readPageBytes`, `toolSpillWindowPercent`, `toolInstructionCapBytes`, `toolSpillCaptureBytes`, `toolSpillMinCapBytes`, `globMaxMatches`, `webFetchMaxBytes`, `webFetchTimeoutSeconds`, `bashInteractiveIdleSeconds`, `bashTimeoutSeconds`, `bashMaxTimeoutSeconds`, `chatToolTimeoutSeconds`, `grepTimeoutSeconds`, `requireReadBeforeWrite`, `sd.timeoutSeconds`, `rules.standingMaxBytes`, `skills.pathNudges`, `memory.promptMaxEntries`, `memory.promptMaxBytes`, `memory.entryMaxBytes`, `memory.userMaxEntries`, `memory.userMaxBytes`, `memory.autoConsolidate`, `memory.dreamIntervalSeconds`, `memory.dreamProposeSkills`, `embeddingModel`, `skills.listingMaxBytes`, `subagentMaxTurns`, `subagentTimeoutSeconds`, `subagentMaxDepth`, `subagentMaxActive`, `task.backgroundDefault`, `workflow.background`, `workflow.keepRuns`, `turnIdleTimeoutSeconds`, `streamIdleTimeoutSeconds`, `streamHeaderTimeoutSeconds`, `providerRetryAttempts`, `providerRetryBaseBackoffMs`, `temperature` |
| reload | On `/keys reload`, or at the next launch: the saved file is re-read and re-applied when you say the word | `keybindings` |
| restart | At the next launch: read once while the session is built | `models`, `providers`, `titleModel`, `summaryModel`, `advisorModel`, `modelPrices`, `extraBody`, `thinkingBudget`, `serviceTier`, `promptCache`, `promptCache.keepWarm`, `symbolMap.enabled`, `notices.transcriptLimit`, `contextWindow`, `permissionMode`, `permissionRules`, `autoReview`, `autoReviewModel`, `secretEnvAllowlist`, `allowedTools`, `disabledTools`, `references`, `additionalDirectories`, `bashSandbox`, `bashSandboxNestedUserns`, `sandboxScope`, `sandboxAllowedDomains`, `testCommand`, `autoTest`, `webSearchMaxResults`, `webSearchTimeoutSeconds`, `webSearchEndpoint`, `webSearchBackend`, `sd.baseUrl`, `sd.apiKey`, `sd.defaultModel`, `ui.imageRenderMode`, `sd.presets`, `ui.mediaDisplayOverrides`, `sd.savePattern`, `voice.baseUrl`, `voice.apiKey`, `voice.model`, `voice.language`, `voice.maxSeconds`, `instructions`, `instructions.walkToRoot`, `instructionsExclude`, `disabledRules`, `disabledSkills`, `enabledSkills`, `pluginPaths`, `subagentModel`, `subagentMaxConcurrent`, `includeGitInstructions`, `attribution`, `lsp`, `lspAutoDetect`, `autoCommit`, `notify`, `watchFiles`, `sessionRetentionDays`, `transcriptJsonl`, `lintCommands`, `formatCommands`, `formatAuto`, `hooksDefaultTimeoutSeconds`, `disabledMcpServers`, `mcp.enabled`, `mcp.lazySchemaTokens`, `server.host`, `server.port`, `server.allowedOrigins`, `server.allowedHosts`, `server.allowedIps`, `server.trustedProxies`, `server.maxOpenSessions`, `server.maxConcurrentTurns`, `server.askTimeoutSeconds`, `server.drainSeconds`, `server.allowBypass`, `server.dirBrowse`, `server.clientTools`, `server.browseRoot`, `webhooks`, `webhooksOut`, `channels.discord`, `channels.msteams`, `connectTimeoutSeconds`, `debug.skills`, `debug.commands`, `debug.rules`, `debug.stream` |
| next launch | At the next launch, and only then: frozen for the life of the process | `trustedProjectHooks`, `trustedProjectMcp`, `trustedProjectCommands`, `trustedProjectSettings`, `trustedBundleCommands`, `trustedBundleChannels`, `mcpPromptShell`, `claudeMcpBinary`, `claudeMcpArgs`, `claudeMcpEnv` |

**In numbers:** fifty live, sixty-two next turn, one reload, ninety-three
restart and ten next launch.

**This session only** accepts `maxOutputTokens`, `modelAliases`,
`reasoningEffort`, `parallelToolCalls`, `parallelToolDeadlineSeconds`,
`maxToolSteps`, `maxCostUsd`, `compaction.reminderPercent`,
`compaction.autoPercent`, `compaction.blockPercent`, `compaction.keepRecent`,
`compaction.summaryUserChars`, `compaction.summaryAssistantChars`,
`compaction.toolOutputChars`, `compaction.reminderTokens`,
`compaction.autoTokens`, `compaction.blockTokens`, `compaction.modelTokenCaps`,
`compaction.idleOfferSeconds`, `compaction.mode`, `compaction.refillLimit`,
`compaction.idleAuto`, `contextPruning.minContextTokens`,
`contextPruning.maxContextTokens`, `contextPruning.nudgeFrequency`,
`contextPruning.iterationNudgeThreshold`, `repoMap.enabled`, `repoMap.maxBytes`,
`env.gitDiffAfterWrites`, `env.diffMaxBytes`, `history.maxUserTurns`,
`contextPruning.toolResultKeepTurns`, `contextPruning.toolResultMinChars`,
`contextPruning.toolResultPlaceholderChars`, `autoReviewScope`,
`permissions.autoStrikeLimit`, `permissions.autoTotalLimit`,
`permissions.autoAllowReadOnly`, `redactToolOutput`, `toolOutputCapBytes`,
`mcpResultCapBytes`, `readMaxBytes`, `readPageLines`, `readPageBytes`,
`toolSpillWindowPercent`, `toolInstructionCapBytes`, `toolSpillCaptureBytes`,
`toolSpillMinCapBytes`, `globMaxMatches`, `webFetchMaxBytes`,
`webFetchTimeoutSeconds`, `bashInteractiveIdleSeconds`, `bashTimeoutSeconds`,
`bashMaxTimeoutSeconds`, `chatToolTimeoutSeconds`, `grepTimeoutSeconds`,
`requireReadBeforeWrite`, `sd.timeoutSeconds`, `skills.pathNudges`,
`embeddingModel`, `subagentMaxTurns`, `subagentTimeoutSeconds`,
`subagentMaxDepth`, `subagentMaxActive`, `task.backgroundDefault`,
`workflow.background`, `workflow.keepRuns`, `theme`, `statusLine`, `queueMode`,
`terminalBackground`, `mouse`, `mouseClicks`, `mouseHover`, `scrollWheelLines`,
`doubleEscSeconds`, `resumeCostWarnUsd`, `paletteMru`, `diffPreviewRows`,
`diffStyle`, `toolOutputPreviewLines`, `sessions.autoTitle`,
`promptSuggestions`, `promptSuggestionHistory`, `sessions.awayRecap`,
`expandToolOutput`, `maxCheckpoints`, `vimMode`, `screenReader`,
`providerRetryAttempts` and `providerRetryBaseBackoffMs`.
<!-- settings:apply:end -->

`provider` and `layout` are live through their own doors — `/model` and the
pane shell apply them as they write them — and the view saves neither. A live
key that rebuilds the engine (`maxToolSteps`) is held while a turn runs and
applied once it has ended; the running turn itself never changes, because it
read its settings when it started. The `compaction.*` keys are Chat state and
apply at once even mid-turn: they judge the next prompt, not the running one. What the save did shows as a toast in the
top-right corner of the chat, never as a transcript row — a row would be sent
to the model with every later turn.

**The session tier** keeps its values in memory, above every file and below
the environment and flags, until the process exits. A turn's forked child and
the Task sub-agents it runs inherit them; a `/bg` daemon is a separate process
and starts from the files alone.

**A hand edit to a file** is another matter. The settings files are
**re-read every turn** — `EngineBackend::runTurn()`, the loop behind
`complete()`, calls `readUserConfig()` once per turn, so all four are opened
again each time.

**Re-read is not the same as re-applied**, but what the per-turn read feeds is
the entire `next turn` roster in the table above, not three keys: every key
badged there resolves its value afresh at turn start — four of them inside
`EngineBackend` itself (`parallelToolCalls`, `parallelToolDeadlineSeconds`,
`maxOutputTokens` and `redactToolOutput`) and the rest at the site that uses them — so editing your
own `~/.candy-code/config.json` or `~/.candy-code/settings.json` mid-session
changes all of them from the next turn. A trusted project's
`.candy-code/settings.local.json` reaches only the `P`-tier subset of that
roster — `maxOutputTokens`, for one, is a key no project file may set. The
`live` badge describes a save through the settings view — a save drops the
values the session holds in memory, where a hand edit rewrites only the file.
The hand edit is not left behind: a settings-file watch fingerprints the very
files the session reads — `config.json`, `settings.json` and the trusted
project files — at the end of every turn, and feeds any key whose merged value
moved through the same `Chat::applySettings()` a save uses. A hand edit to a
`live` key — `theme` among them — takes effect by the next turn. The two keys
that are live through a DOOR are the exception, because a hand edit opens no
door: `provider` is applied by "`/model`" and `layout` by the pane shell, so a
file edit to either is counted with the keys that wait for the next launch, not
as one that applies now. A value candy-code saved itself is not reported as a
change on disk; what another process wrote is, also into the same file and
right after such a save. A key that rebuilds the engine waits for the running
turn to end, exactly as on
a save, and "`/settings reload`" runs the same check on the spot instead of
waiting for the boundary, saying so when nothing moved. Still waiting for the
next launch is the `restart` roster: the values consumed once while `Bootstrap`
builds the session — `disabledSkills` is read by `Bootstrap::skillRegistry()`
at launch (and again on a Ctrl+P skill switch), `models` whenever a backend is
built for a provider (at launch and on a `/model` switch), `disabledRules` when
the launch seeds the session's `RulesState`
— a mid-session edit to that file waits for a restart like the rest, though a
`/rules` toggle flips the seeded set live, from the next turn onward — and
`allowedTools`/`disabledTools` when the tool set is assembled. The watch
notices those keys too; its toast counts them among the settings that need a
restart instead of applying them. And one key keeps its own word: `keybindings`
carries the `reload` badge and waits for "`/keys reload`" below.

One roster key now sits at a dead seat: `chatToolTimeoutSeconds` is read only by
`Chat::waitForToolChildrenAsync()`, the fork-wait of the chat-native dispatch, and
no production path registers tools for that dispatch — the live bound for parallel
tools is `parallelToolDeadlineSeconds`, named above.

`parallelToolDeadlineSeconds` is also re-read without always being honoured: it
applies only strictly below `turnIdleTimeoutSeconds` (120 seconds by default), and
a configured value at or past that ceiling is neither refused at save nor announced —
the reader falls back to the documented default of 90 seconds, or one below the
ceiling when the ceiling is lower, treating an impossible pairing as nonsense to
replace rather than data to obey.

The **trust list is not**: it is frozen for the life of the process, so a
project cannot become trusted mid-session. The asymmetry is deliberate — you
opted the repository in, and the project tier cannot reach `provider`,
`instructions` or any permission key — but "trusted, frozen" would otherwise
read as covering both halves.

One launch-time key deserves the point spelled out: `instructions` entries come
in two spellings. A path pattern globs against the checkout (or, when it is
absolute or `~`-prefixed, against your own home — a shape only the user tier is
trusted to name); an `https://` entry is a document to FETCH. The fetch runs
once per session before the first fork, through `Support\PublicUrlGuard` — the
same guard `WebFetch`'s refusals live in: loopback, private, link-local and
cloud-metadata addresses, URL credentials, `http://` (instruction sources are
HTTPS-only) and redirects that are not absolute HTTPS are all refused. What
comes back is capped at the on-disk instruction documents' size budget
(`InstructionFileLoader::MAX_DOCUMENT_BYTES`) and fenced as untrusted remote
content with its URL stated in the header and its block markers and role labels
neutralised, so it can inform the prompt but cannot forge maintainer authority;
every refusal or failure lands in the launch-notice list keyed by its spelled
form. A project tier can never spell a URL at all — the same law that keeps
absolute patterns out of that tier: a checked-out repository must not dial out
on the operator's behalf.

### `/keys reload` — the keybinding word

`keybindings` is the one launch-time key that does not wait for the next
launch. The table badges it `reload`: edit the setting (file or settings
view), then say the word.

- `/keys` alone still opens the key-reference overlay, exactly as before.
- `/keys reload` re-reads the merged setting, re-applies the alias table, and
  answers in the transcript — `keybindings reloaded — N override(s) live
  from the next press`, `keybindings unchanged — the live keymap already
  matches the setting`, or `keybindings reload refused: <reason> — the live
  keymap is kept` when the file no longer parses or the map no longer
  validates. A refused reload leaves the working keymap alone. Collisions
  under the new map are announced as the same rows the launch reports — on
  the transcript and the error channel, never a second launch banner.

Two overrides that name the SAME chord are one of those announced rows
): the alias table takes exactly one winner per
pressed chord, decided by the /keys reference order — the row listed first
wins, and the loser's override answers no key at all. The outcome is
deterministic and file-order-independent; it is the silence that was the
defect, so the collision row names both ids and the winner.

A turn that is already running swallows nothing: `/keys reload` is one of the
view-only commands that run beside a turn, so the effective moment is the
first keystroke after the word, mid-turn or not. And because the launch registers the same setting
the word re-reads (`Bootstrap::chat()` → `Bootstrap::reloadKeybindings()`),
a reload you never said still cannot surprise you across a restart — word and
launch apply one file.

This is deliberately not a file watcher: nothing reloads silently, the word
is the door.

### `command:<name>` — bind your own commands to keys

Alongside the binding ids the reference lists, the map accepts one family of
ids that name no shipped row: `"command:<name>": "Ctrl+Z"` binds the chord to
running the slash command `/<name>`. `<name>` takes
the same grammar the command registry itself accepts — letters, digits, `-`
and `_`, one optional bundle or MCP colon — and the chord takes the same
spelling as any override: one modifier press or a function key, `null` to
claim nothing. Pressing the chord runs the command through the chat's own
command entry point, exactly as if you had typed it: refused mid-turn, the
input draft kept, and a name that stopped being registered answers with the
unknown-command notice. `settings` keeps its shell-side opening to the menu
row and the palette; a binding binds the command, not that special case.

The reference and the reload treat them as one would hope: `/keys` lists your
command bindings under a heading of their own at the end of the box, showing
the chord exactly as the setting spells it, and `/keys reload` re-applies
them with the rest of the map. A `command:` chord that steps on a shipped
binding's chord is named by the same launch collision row any override
collision earns. What no row announces: a `command:` entry sharing its chord
with another override or another command — the command claims the chord
first, at the very top of the key funnel, before the alias translation, and
between two commands the first registered wins. And the bindings dispatch
under `bin/candy-code`'s shell; an app embedding `Chat` bare sees only the
alias half of the map, because the consult lives in `App::handleKey()`.

### macOS: the Option key

Terminals that speak the Kitty keyboard protocol — kitty, Ghostty, WezTerm —
report Alt chords natively and need nothing below. On Terminal.app and
iTerm2, Option does not send meta bytes unless you turn it on — "Use Option
as Meta key" in Terminal.app, "Left Option: Esc+" in iTerm2 — so the shipped
Alt chords (newline on Alt+Enter, plan-mode on Alt+M, the agents strip on
Alt+Down, agent-view paging on Alt+N and Alt+P) do nothing, and plain letters
typed with Option arrive as accents instead. `Ctrl+J` inserts a newline there
as everywhere. On a Mac whose terminal
announces no Kitty protocol candy-code records a launch hint saying so
 — a notice row, not a refusal; every other
key works.

If you would rather keep Option for composing accents, alias the same
commands to unclaimed Ctrl runes. This preset covers the three Alt commands
whose rescue lands away from the prompt, and answers the prompt itself on the
two runes that used to collide with it (stage 2 — paste into
`~/.candy-code/config.json`, then `/keys reload`):

```json
{
    "keybindings": {
        "chat.newline": "Ctrl+Q",
        "chat.plan-mode": "Ctrl+U",
        "chat.agents-strip": "Ctrl+T",
        "permission.once": "Ctrl+Y",
        "permission.deny": "Ctrl+E"
    }
}
```

An alias dispatches AS the target row's shipped chord, so the two `permission`
rows matter here: they ship the BARE runes `y` and `n`, the keys the prompt
answers, and `Ctrl+Y`/`Ctrl+E` land as exactly those — they answer a live
prompt as if typed, and elsewhere they type the letter into the draft. The
earlier preset aliased `agentview.next`/`agentview.prev` instead; their Alt
targets no longer answer anything at a prompt (a prompt answers unmodified
runes only), so agent-view paging keeps its shipped
`Alt+N`/`Alt+P` and needs Option-as-Meta or a Kitty-speaking terminal on a Mac,
like every other Alt chord the preset does not rescue.

Two limits worth knowing. Aliases ADD chords — the shipped Alt chord keeps
working beside the new one. And three things cannot ride the map at all: word
motion (Alt+Left/Right) and the Alt+B/Alt+F word jumps are coded against raw
keys, not registry rows, and the agent-slot row `agents.slot` (`Alt+1…9`) is
a RANGE, which names no single chord to alias onto — the validator refuses it
as an override target. On a non-Kitty Mac those are silently lost, with no
preset to blame. The preset deliberately avoids Ctrl+H, Ctrl+I, Ctrl+J and
Ctrl+M: on every legacy decoder those bytes *are* Backspace, Tab, the newline
key and Enter and can never reach a handler as Ctrl runes. Ctrl+B is taken by the
branch picker.

## When a file is ignored

Every one of these is silent **as a settings read**, because a settings file is
not a permission policy and the tolerant reader is what lets a half-written
file cost you a setting rather than your session. Your OWN two files — layers
3 and 4 — are the exception, and it is a big one: see "the loud half" below.

- the file does not exist, cannot be read, is not valid JSON, or is valid JSON
  that is not an object;
- the project root is not listed in `trustedProjectSettings`;
- `$HOME` cannot be resolved, or the home directory fails the ownership check —
  and this drops **layers 1, 2 and 3**, not layer 3 alone. `readUserConfig()`
  loses layer 3 because `userSettingsDirOrNull()` returns `null`, and it loses
  the project layers too because `projectSettingsTrusted()` reaches
  `trustedConfigDirPath()` to find the trust list, catches the same throw, and
  returns `false` — which makes `projectLayer()` return `[]`. Only layer 4
  survives, since `--config` may have pointed it somewhere else entirely;
- the project's `.candy-code` directory is not actually inside the project
  root (a symlink pointing out of the checkout, say) — containment is checked
  on the directory and again on each file;
- for a **project** file: the key is not in the layered list, or not in the
  project-tier subset. (For layer 4 an unlisted key is *not* ignored —
  `merge()` passes your own config through unfiltered, which is exactly what
  "answered by layer 4 alone" above means.)

**A project's own `.candy-code/config.json` is not a settings layer**, so it
is not on that list: it is never read as settings, trusted or not, whatever it
holds. From a project only `settings.json` and `settings.local.json` (layers 1
and 2) are read; the name `config.json` is a layer only under your home (layer
4). In a project that name belongs to the worktree configuration
(`worktreeCleanupPeriodDays`, `worktreeIncludeFile`), which only
`SugarCraft\Code\Agents\WorktreeConfig` reads, for the worktree manager every
launch that offers `Task` builds (an `isolation: worktree` agent's tree, see
[`AGENTS_AUTHORING.md`](AGENTS_AUTHORING.md#teams-and-worktrees)).
`worktreeCleanupPeriodDays` (default 7) counts for two things. A kept worktree
is looked at that long after its last run and removed only when no work is lost.
The files a run left in its scratch directory are **deleted** that long after
the newest of them changed, once the run's worktree is gone and the session
that started the run is closed; the run's result named them and the day. Raise
the number to keep them longer, and copy what has to last. A
`trustedProjectMcp` written there grants nothing: MCP trust is read from
`~/.candy-code/config.json` only (see [`MCP.md`](MCP.md)). The settings view's
**Files** tab lists the file as "not a layer". SugarCraft's own repository root
carries one.

### The loud half

Both of your own files are read a **second** time, by a second reader.
`Bootstrap::permissionConfigLayers()` builds the permission stack from
`~/.candy-code/config.json` *and* `~/.candy-code/settings.json`, routing both
through `readPolicyFile()` — the STRICT reader. So the bullets above describe
layers 1 and 2 completely, and layers 3 and 4 only as far as the *settings*
read goes.

Every one of these **refuses the launch** with `PermissionConfigException`,
for either of your two files:

- it is not valid JSON, or is valid JSON that is not an object (a top-level
  list refuses);
- it is world-writable, or owned by another uid — and the same check runs on
  `~/.candy-code` itself, so a world-writable config directory refuses too;
- it exists but cannot be read; it is a directory or a dangling symlink; an
  ancestor directory is unsearchable.

One file, two readers, and they disagree on purpose: a stray comma in
`~/.candy-code/settings.json` costs you a `theme` **silently** and refuses the
session **loudly**, because the second reader is the one carrying
`permissionMode` and `permissionRules` — and a permission mode that silently
falls back to the permissive default is the one failure this project will not
take quietly. `readUserConfig()` itself stays tolerant throughout; it is the
launch that refuses. See [`PERMISSIONS.md`](PERMISSIONS.md) and
[`TROUBLESHOOTING.md`](TROUBLESHOOTING.md).

**A key the cascade drops is named, not just dropped.** Past the strict read,
the launch audits the top-level keys of each file it can see
(`LayeredSettings::keyAuditRows()`, also run by `candy-code doctor`) and writes
one stderr line per offender: a misspelled key (with a "did you mean"), a key
the schema knows but that file's tier may not carry — the "Project may set"
column above is exactly the project-tier allowlist, so a `no` row in a project
file is reported as the wrong tier — and a value the resolver refuses and
replaces with the default. Reading an untrusted project file for this audit
applies nothing from it.

Above the files, the effective value is resolved in one fixed order, lowest
first: default, the four files, the session overlay (settings view choices),
the managed file, the environment, command-line flags. The managed file
outranks the session but never the environment or a flag
(`SettingSource`, pinned by `SettingSourceOrderTest`).

## See also

- [`PERMISSIONS.md`](PERMISSIONS.md) — permission modes, rule patterns, and
  all four `trustedProject*` grants.
- [`MEMORY.md`](MEMORY.md) — the rest of the `~/.candy-code/` layout.
- [`ENVIRONMENT.md`](ENVIRONMENT.md) — the environment variables that sit above
  this stack.
  <!-- settings:env-split:begin -->
  They do not cover it: only twenty-seven of the one hundred and sixty-four
  layered keys have an env override (`provider`, `models`, `titleModel`,
  `summaryModel`, `advisorModel`, `serviceTier`, `promptCache`,
  `parallelToolCalls`, `parallelToolDeadlineSeconds`, `maxCostUsd`, `autoReview`,
  `webSearchEndpoint`, `sd.baseUrl`, `ui.imageRenderMode`, `terminalBackground`,
  `mouse`, `mouseClicks`, `sessionRetentionDays`, `sessions.autoTitle`,
  `promptSuggestions`, `sessions.awayRecap`, `mcp.enabled`,
  `connectTimeoutSeconds`, `debug.skills`, `debug.commands`, `debug.rules`,
  `debug.stream`). `providers`, `maxOutputTokens`, `modelPrices`, `modelAliases`,
  `extraBody`, `thinkingBudget`, `reasoningEffort`, `maxToolSteps`,
  `compaction.reminderPercent`, `compaction.autoPercent`,
  `compaction.blockPercent`, `compaction.keepRecent`,
  `compaction.summaryUserChars`, `compaction.summaryAssistantChars`,
  `compaction.toolOutputChars`, `compaction.reminderTokens`,
  `compaction.autoTokens`, `compaction.blockTokens`, `compaction.modelTokenCaps`,
  `compaction.idleOfferSeconds`, `compaction.mode`, `compaction.refillLimit`,
  `compaction.idleAuto`, `promptCache.keepWarm`,
  `contextPruning.minContextTokens`, `contextPruning.maxContextTokens`,
  `contextPruning.nudgeFrequency`, `contextPruning.iterationNudgeThreshold`,
  `repoMap.enabled`, `repoMap.maxBytes`, `env.gitDiffAfterWrites`,
  `env.diffMaxBytes`, `history.maxUserTurns`,
  `contextPruning.toolResultKeepTurns`, `contextPruning.toolResultMinChars`,
  `contextPruning.toolResultPlaceholderChars`, `contextWindow`, `autoReviewScope`,
  `autoReviewModel`, `permissions.autoStrikeLimit`, `permissions.autoTotalLimit`,
  `permissions.autoAllowReadOnly`, `redactToolOutput`, `secretEnvAllowlist`,
  `allowedTools`, `disabledTools`, `references`, `additionalDirectories`,
  `bashSandbox`, `bashSandboxNestedUserns`, `sandboxScope`,
  `sandboxAllowedDomains`, `testCommand`, `autoTest`, `toolOutputCapBytes`,
  `mcpResultCapBytes`, `readMaxBytes`, `readPageLines`, `readPageBytes`,
  `toolSpillWindowPercent`, `toolInstructionCapBytes`, `toolSpillCaptureBytes`,
  `toolSpillMinCapBytes`, `globMaxMatches`, `webFetchMaxBytes`,
  `webFetchTimeoutSeconds`, `webSearchMaxResults`, `webSearchTimeoutSeconds`,
  `webSearchBackend`, `bashInteractiveIdleSeconds`, `bashTimeoutSeconds`,
  `bashMaxTimeoutSeconds`, `chatToolTimeoutSeconds`, `grepTimeoutSeconds`,
  `requireReadBeforeWrite`, `sd.apiKey`, `sd.timeoutSeconds`, `sd.defaultModel`,
  `sd.presets`, `ui.mediaDisplayOverrides`, `sd.savePattern`, `voice.baseUrl`,
  `voice.apiKey`, `voice.model`, `voice.language`, `voice.maxSeconds`,
  `skills.pathNudges`, `instructions`, `instructions.walkToRoot`,
  `instructionsExclude`, `disabledRules`, `embeddingModel`, `disabledSkills`,
  `enabledSkills`, `pluginPaths`, `subagentModel`, `subagentMaxTurns`,
  `subagentTimeoutSeconds`, `subagentMaxConcurrent`, `subagentMaxDepth`,
  `subagentMaxActive`, `task.backgroundDefault`, `workflow.background`,
  `workflow.keepRuns`, `includeGitInstructions`, `attribution`, `lsp`,
  `lspAutoDetect`, `autoCommit`, `theme`, `statusLine`, `layout`, `notify`,
  `watchFiles`, `queueMode`, `mouseHover`, `scrollWheelLines`, `doubleEscSeconds`,
  `resumeCostWarnUsd`, `paletteMru`, `diffPreviewRows`, `diffStyle`,
  `toolOutputPreviewLines`, `promptSuggestionHistory`, `expandToolOutput`,
  `maxCheckpoints`, `keybindings`, `vimMode`, `screenReader`, `transcriptJsonl`,
  `lintCommands`, `formatCommands`, `formatAuto`, `disabledMcpServers`,
  `mcp.lazySchemaTokens`, `providerRetryAttempts` and `providerRetryBaseBackoffMs`
  have none.
  <!-- settings:env-split:end -->
  (`statusLine` was missing from this list when it joined the stack; counting
  the keys rather than copying the sentence is what found it.
  The sentence is now generated from `SettingsSchema`, so a key can no longer
  join the stack without landing in it.)
- [`CONTEXT.md`](CONTEXT.md) — what the `compaction.*` and `contextPruning.*`
  keys actually move.
- The [README](../README.md#documentation-index) — every other page.

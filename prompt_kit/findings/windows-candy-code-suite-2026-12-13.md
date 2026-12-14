# candy-code's full suite on native Windows, 2026-12-13/14

Host: Windows 11 Home 10.0.26300, PHP 8.4.27 NTS x64 (`F:\dev\php84-wintest\php.exe`, FFI on, no pcntl/posix), Git for Windows bash on PATH, Node via nvm4w. Every Linux run of the work below was green: ParaTest on the ssh test box, `CONSERVATION: PASS` at 34,087 tests / 801,302 assertions (pinned at `380d309873`).

Companion report: `prompt_kit/findings/windows-audit-2026-12-13.md`, the product audit that came first.

## What landed

| Commit | Kind | What |
|---|---|---|
| `eba0b225d4` | product | OpenSSL 3 config for VAPID/push keys (`OPENSSL_CONF`, `Support/OpenSslConfig`); `C:\` absolute paths in Bundle; `/`-joined skill keys in SkillLoader |
| `d6727311dd` | tests | `HostProc`/`HostFs` helpers; SSE socket pairs use `STREAM_IPPROTO_IP` (protocol 1 is ICMP under AF_INET); env roster, mode-bit gates |
| `ecb2cb70d2` | product | `ProcessContainment` spawns an npm shim (`codex.cmd`, `claude.cmd`) as `node <script>` (`WindowsShell::npmShimTarget`), so arguments never pass through cmd.exe; worktree and `/export --path` take `C:\`/UNC; `/export`, `/memory export` and `/context` shelf gates compare with one separator |
| `6cfb6c490b` | tests | git, audit-hook, export and provider tests; `HostProc::spawnableSh()`; census row for the shim read |
| `2b7d328c3a` | tests | no-posix fallback scopes (TuiErrorLog, HookContextFiles, SuspendedDelegations, AtomicFileWriter); fork-only AgentResume cases skip; StreamingCommandBackend's POSIX string command goes through `HostProc::sh` |
| `979e22497c` | product | TaskList keeps a live claim on Windows (`windowsProcessAlive` via Kernel32 `OpenProcess`); LeadingCd reads a drive-absolute `cd C:\x` and honors CDPATH |
| `992e9ce505` | tests | SQLite handles released before unlink, hook paths, permission roots |
| `4c09394253` | product | **Grep, LintRunner, FormatRunner and UserScriptTool quote with `PosixShellQuote`**: on Windows `escapeshellarg()` is cmd.exe quoting (`"…"`, no guard on `$(…)`), and these lines run under Git Bash, so a file named `$(id).php` was expanded (measured: `bash -c 'printf %s "$(echo INJECTED)"'` prints `INJECTED`). LSP `file:///C:/…` URIs (RFC 8089); drive-absolute paths in the instruction loader, reference roots and unified-diff headers |
| `380d309873` | tests | `HostFs::slashed()` on 70+ path assertions; ten more SQLite releases; TMP/TEMP exported beside TMPDIR; reasoned NTFS skips (see below) |
| `18c005d5fc` | product | **`` !`cmd` `` substitutions in custom commands spawned a bare `bash`**, which CreateProcess resolves to `System32\bash.exe` (WSL, another system with no view of this one's drives) before PATH; now `ShellInvocation::argv()` (Git Bash on Windows, the same `bash -c` on POSIX). `--exclude-dir` operands quoted with `PosixShellQuote`. Five `['file', '/dev/null', …]` descriptors open `NUL` on Windows, where `/dev/null` is a real `<drive>:\dev\null` file |
| `70f9938dc8` | tests | Quote pins follow the product (`PosixShellQuote` for runner file operands); RFC 8089 decoding in the fake LSP server; read-only git objects chmodded before unlink in two cleanups; `HostProc::devNull()` in TuiErrorLog |
| `44e0019968` | product | **Session locks:** Windows flock is mandatory, so no other handle could read the holder pid under a held lock; `liveLockHolder()` answered "nobody" and `session delete`/rename/pin/archive acted on a session another window had open. The pid is now mirrored to `<id>.lock.pid` on Windows. Settings validators and ACP `session/new` accept drive-absolute paths (every trust root was refused, including the spelling `grantProjectTrust()` writes); the LSP probe finds npm's `.cmd` shim and `.exe` binaries; fish completion quotes with `PosixShellQuote` |
| `3bfd9b7087` | tests | `HostProc::npmShim()`; mode-bit gates; `exec` string launches through `HostProc::phpCommand()`; realpath'd ACP root; shared-loop drain where Windows settles synchronously |
| `03897110a5` | product | **ReadLedger never reported a deleted file on Windows:** its key is the realpath, and once the file is gone the fallback was the raw path, which differs in spelling (`\` vs `/`, or a symlinked parent on any OS), so `staleness()` answered null and the stale-edit refusal saw nothing; the parent's realpath is used now. TestRunner's shell line went to cmd.exe as a string, now `ShellInvocation::argv()`; root-relative `a/` `b/` diff headers under a mixed-separator root; `HomeDirectory::owned()` refuses a drive root |
| `79e3354e2f` | tests | `HostFs::slashed()` on the remaining path pins; Git Bash quoting in the shadow-repo helper and gitconfig fixture; a drive-rooted grep notation; a non-`/proc` impossible directory; the hook-overflow cap grows by a long Windows temp path; reasoned gates below |
| `f69f365c26` | product | **Grep never announced instructions on Windows:** rg and the jail print hit paths with `\`, and the hit prefix was the `/`-joined root, so no hit file was recognized; the governing CLAUDE.md files were never announced, and the gitignore and excluded-dir filters never matched (pointing Grep inside `vendor\x` still hid its hits). Prefix and hit lines compare `/`-spelled on Windows; the excluded-dir rule splits the root on either separator. AudioRecorder opens `NUL` instead of `/dev/null` |
| `1f33c272cc` | tests | 71 `/dev/null` descriptors in 33 files open `HostProc::devNull()`, and ChildStderrCaptureScanner reads that spelling as a discard (self-tested); base env and TMP for spawned CLI and `php -S` children; tasklist liveness in McpToolWiring; reasoned gates below |
| `2076908651` | product | **Process liveness and glob escaping on Windows:** `Daemonize::isSameProcess()` and BackgroundSupervisor's owner and process checks read every pid as gone without posix (attach said no server, `serve --parent-pid` refused a live parent, the IPC reaper treated live owners as dead, a live background session could settle as completed); they ask Kernel32 now. Escaped glob literals matched nothing on Windows, so `[` becomes `[[]` there. **A drive-letter forced-instruction pattern is absolute on Windows** (owner-approved 2026-12-14): a user-tier one loads under the home anchor, a project-tier one is refused as absolute. Capability lookups find `rg.exe`/`fd.exe`/`pdftotext.exe`; a project prettier beside its `.cmd` shim counts as installed; `pdftotext -eol unix`; SessionStore's chmod only where the mode is enforced; Bundle and CLI root operands read `C:\` as absolute; WorkspaceCheckpointer's protected-folder check uses the native separator; sugar-releases' staged message printed a literal `{path}` |
| `14c37f35c8` | product | **Code Mode's tool bridge on Windows.** The fd-3 socketpair cannot reach a Windows child, so every script refused. `ScriptBridgeSocket` is the transport: POSIX keeps the socketpair; Windows listens on 127.0.0.1, the child dials in and presents a 32-byte one-time token written to its stdin (never argv or the environment), and the parent answers `ok` before the child sends anything, so a first frame cannot sit in a stream buffer `stream_select` cannot see. Jailed runs refuse the loopback shape by name (bubblewrap unshares the network). On the loopback shape the child's stdout and stderr go to files in the run's scratch and the parent tails them: a Windows proc pipe reads as ready whether or not it holds data (item 18), so an empty read blocked until the child exited, and a child waiting on its bridge answer never exits. The POSIX pipe path is unchanged |
| `cee9a60749` | tests | Windows pins and reasoned gates across the suite; `ScriptBridgeLoopbackTest` runs the loopback shape on every host; ScriptRunnerTest's raw `fd/3` tests read `$GLOBALS['__script_bridge']`; one test per drive-letter tier in InstructionWalkPastRootTest; `EnvReadScanner` reads `scrubbedEnv` maps as exports, `CANDY_CODE_SCRIPT_BRIDGE` is tabulated on `docs/ENVIRONMENT.md` and excluded from the help screen by name; the prelude's stdin read is an own-process judgement; the suite figure is refreshed to the passing run (34,095 / 801,446) |
| `5f3a7ba451` | product | **Loopback capture drain bounded** (security review of the bridge): the Windows drain read each capture file until empty with no clock check, so a child writing unpaused could outlast its budget. One chunk per file per pass while the child runs; the drain runs to the end only after exit. A capture file past `MAX_CAPTURE_BYTES` (16 MiB) ends the run and terminates the group, with the file's own last 64 KiB kept as the tail. POSIX pipe path unchanged. Test in `ScriptBridgeLoopbackTest` (`d1685f30bc` is the test and figure refresh) |

Before these: `b11b5aca25` ("Windows: make the sugar-core and candy-code suites pass on native Windows") and the commits before it.

## How the numbers below were measured

Every test file that failed in the first full Windows pass (396 files) was rerun one file per process (`phpunit --do-not-fail-on-phpunit-warning <file>`, `CANDY_CODE_MCP_DISABLE=1`). The rerun overlapped batches 3 and 4, so some of their fixes are not reflected: GitCommandHandlers, AuditHook, the provider fakes, the AgentResume and posix-scope tests. Files that passed the first pass were not rerun.

That run found **911 failing tests in 349 files**. The suite has 34,087 tests, so about 2.7% still fail on Windows. For comparison, the first pass after `b11b5aca25` found 1,219.

The rerun output was grouped by the first cause marker in each file's failure text (`F:\dev\sc-tmp\tools\classify.php`; scratch, not committed). This is a heuristic: a file lands in one group even when its tests fail for two reasons, and "other" is what no marker matched. Groups are listed largest first.

## Remaining failures, grouped by cause

| Group | Tests | Files | Kind | Fix |
|---|---:|---:|---|---|
| Expected paths built with `/` while the product answers `realpath()`/`DirectoryIterator`'s `\` | 285 | 108 | test premise (mostly) | wrap expectations in `HostFs::native()` / compare `strtr($p, '\\', '/')`; where the product prints a mixed `C:\…/x` it is a product fix: join with `DIRECTORY_SEPARATOR` or normalize once at the boundary |
| No cause marker matched (see the list) | 229 | 138 | mixed | per-file |
| pcntl / posix / fork not built | 97 | 22 | platform | capability skip where the code path only exists after `pcntl_fork()`; where the product has a no-fork arm, test that arm instead |
| Mode bits / ownership (`0600`/`0700` asserted, `owned()` refusals, world-writable fixtures) | 74 | 29 | platform | `HostFs::requireModeBits()` / `assertModeBits()` gates; ownership needs an ACL-based check, which is product work |
| A POSIX CLI is assumed (`sh`, `printf`, `tmux`, `pdftotext`, `ctags`, `gh`, `$EDITOR`) | 42 | 9 | test premise | resolve via `HostProc::sh()` or skip on absence, as `SkillRequiresGating` needs `sh` on PATH |
| A POSIX string command reaches cmd.exe (`'x' is not recognized…`) | 36 | 9 | test premise | route the fixture through `HostProc::sh()`; the product's string-command shell on Windows is cmd.exe by design |
| bubblewrap sandbox | 30 | 6 | platform (Linux-only) | skip when `bwrap` is absent; these tests assume it |
| Signals / process groups / child pid handshakes | 25 | 6 | platform + product | `WindowsTaskKill` covers tree kill; the TERM-then-KILL grace and pid-report fixtures assume POSIX signals |
| fd-3 bridge socketpair (ScriptRunner, ScriptTool) | 22 | 2 | product | see follow-up 1 |
| Timing (cancellation latency, idle deadlines) | 17 | 6 | product | no SIGKILL: a cancelled child is waited out through the TERM grace (StreamingCommandBackend: 3.5 s against a 1–2 s bound) |
| FIFO (`posix_mkfifo`) | 15 | 2 | platform | interactive background shells need a FIFO; skip, or a named-pipe backend |
| git subprocess (`no usable git on PATH`: the census asks `command -v`) | 13 | 6 | test premise | resolve git through `WindowsShell::locate('git.exe')` on Windows |
| `php -S` stub server never binds (port probe) | 7 | 1 | test premise | inspect the stub's log; Windows binds slower and reports differently |
| Other path-separator mismatches | 7 | 3 | test premise | as the first group |
| AF_UNIX listen (EgressProxy) | 7 | 1 | platform | Windows PHP has no `unix://` transport; the proxy needs a loopback TCP arm |
| `#!/bin/sh` fake spawned directly | 5 | 1 | test premise | `HostProc::spawnableSh()` |

Notes on the large groups:

- **Separators.** These are mostly test premise. The product hands back what the OS gives it, and the tests spell the expected path with `/`. The fix is the `HostFs::native()` pattern used throughout batches 1–4. Where the product itself prints a mixed path (`C:\Users\…\Temp/x`, from `sys_get_temp_dir() . '/'`), a person sees both separators. That is cosmetic, so tests should accept it rather than the product changing its spelling across hundreds of join sites.
- **"Other".** Sampled causes, checked against the rerun output:
  - NonInteractiveRefusalDocument: the test fixture declares `callable $onToken = null`. PHP 8.4 prints a Deprecated notice for that implicit nullable on stdout, ahead of the JSON. It is a one-line test fix (`?callable`), not Windows-specific; the Linux box runs an older PHP and does not see it.
  - CheckpointRefLifecycle: the test's `gitAt()` builds a shell string with `escapeshellarg()`. On Windows that replaces `%` with a space, so `--format=%(refname)` arrives as ` (refname)`. Fix: argv-form `proc_open`.
  - RewindFiles: the expected text is LF and the restored file is CRLF, so git's line-ending conversion is in play on this host.
  - RuntimeNoticeSink (7): the transport pipe behaves differently. Writes are not refused when the pipe is full, and a write after the reader is gone raises nothing the test can measure. Its drain and refusal counting assume POSIX pipe semantics.
  - SelfUpdate: the exec bit, and replacing a running `.phar`.
  - SystemClipboard: expects tmux/xclip routes.
  - LoginKeychain: no `security`/`secret-tool`, so the store answers `missing`.
  - ProcessExecutor (8): the worker handshake/lease, memory pressure via `/proc/meminfo`, and a null stream at line 1199.

### Files per group

#### mixed separators in expected paths: 285 tests, 108 files

`Tools/ToolOutputBudgetTest` (9), `Agents/ProcessExecutorTest` (8), `MCP/GitCommandHandlersProcessTest` (7), `Tools/BuiltIn/GrepInstructionWiringTest` (7), `Chat/EditorCommandTest` (6), `Context/InstructionAliasTest` (6), `Skills/ForeignSkillDiscoveryTest` (6), `StreamingDirectoryListerTest` (6), `Tui/DirectoryPickerTest` (6), `Acp/AcpPromptStreamTest` (5), `Cli/BootstrapHookFileTest` (5), `Cli/SelfUpdateTest` (5), `Context/RuleLoaderTest` (5), `Integration/McpToolWiringTest` (5), `Support/HomeDirectoryTest` (5), `Tools/BuiltIn/LspToolTest` (5), `Tools/UserTools/UserScriptToolTest` (5), `Agents/WorktreeIncludeContainmentTest` (4), `Bundles/BundleDeclinedSurfacesTest` (4), `Cli/BootstrapMcpTrustPinsTest` (4), `Context/InstructionFileLoaderTest` (4), `Context/InstructionVisibilityNoticeTest` (4), `Context/OnTouchInstructionFramingTest` (4), `Context/ProjectReferencesTest` (4), `Diagnostics/TuiErrorLogTest` (4), `LSP/LspInstallerTest` (4), `MCP/StdioMcpUserTierCwdTest` (4), `Skills/SkillDiscoveryTest` (4), `SuiteTempSandboxContractTest` (4), `Support/HookContextFilesTest` (4), `Tools/Sandbox/SeatbeltTest` (4), `Tools/WorktreeJailRoutingTest` (4), `Acp/AcpHandshakeTest` (3), `Agents/SystemPromptMemoTest` (3), `Agents/WorktreeManagerTest` (3), `Agents/WorktreeRemovalReportingTest` (3), `Chat/InstructionQuickAddTest` (3), `Cli/BootstrapProjectTrustGrantTest` (3), `Context/ImportResolverTest` (3), `Context/InstructionBudgetTest` (3), `Permissions/PerPartGrantTest` (3), `Sessions/BackgroundIpcCleanupTest` (3), `Skills/SlashSkillInvocationTest` (3), `Tools/ReadLedgerStalenessTest` (3), `Tools/Sandbox/ScopedRunnerJailTest` (3), `Backend/RemoteBackendTest` (2), `Bundles/MarketplaceRegistryTest` (2), `Channels/MsTeamsBundleWeldTest` (2), `Cli/BootstrapMcpUserScopeTest` (2), `Cli/SessionEndHookTest` (2), `Commands/McpAuthPanelRootTest` (2), `Context/InstructionDiffTurnContextTest` (2), `Context/InstructionFileLoaderMidSessionNoticeTest` (2), `Context/InstructionWalkPastRootTest` (2), `Context/PromptSourceUtf8Test` (2), `Host/Commands/InsightsHostCommandTest` (2), `Host/Commands/SkillsNewTest` (2), `Protocol/ContextInstructionWriteTest` (2), `Protocol/ContextTrustPromptTest` (2), `RuntimeTest` (2), `Server/DirBrowseTest` (2), `Support/ProjectRootTest` (2), `Tools/BuiltIn/BashWindowsSpecTest` (2), `Tools/BuiltIn/EditTest` (2), `Tools/BuiltIn/GitignoreAwarenessTest` (2), `Tools/PathJailSpillAllowTest` (2), `Tools/UndecidableIgnoreRuleNoteTest` (2), `Agents/AgentPresetRegistryTest` (1), `Agents/WorktreeManagerConfigOriginTest` (1), `Backend/StepTopRemindersTest` (1), `Bundles/BundleManifestTest` (1), `Bundles/MarketplaceTest` (1), `Chat/ChatAttachmentsTest` (1), `Cli/BootstrapSubdirectoryLaunchTest` (1), `Cli/BootstrapToolAndPermissionSettingsTest` (1), `Cli/PolicyFreshnessQuarantineTest` (1), `Cli/SubcommandsMcpImportWriteTest` (1), `Cli/UpdateCheckTest` (1), `Commands/CommandLoaderTest` (1), `Commands/CustomCommandDispatchTest` (1), `Commands/ShareLocalExportTest` (1), `Commands/SlashDispatchTest` (1), `Config/ProviderKeyStoreTest` (1), `Context/InstructionFileLoaderContainmentTest` (1), `Context/PersonalInstructionFileTest` (1), `Context/Sections/MaximsSectionTest` (1), `Hooks/BuiltIn/PostEditDiagnosticsHookTest` (1), `Host/Commands/LoopSchedulesCommandTest` (1), `Host/Commands/PlayHostCommandTest` (1), `Integration/BinCandyCodeAutoloadGuardTest` (1), `Integration/RulePathScopingWiringTest` (1), `MCP/ClaudeCodeMcpServerTest` (1), `MCP/McpClientUserMergeTest` (1), `Memory/MemorySearchIndexTest` (1), `Protocol/CommandListSkillRowsTest` (1), `Protocol/ContextTrustTargetsTest` (1), `Server/TokenReloadTest` (1), `Skills/BuiltInSkillsTest` (1), `Skills/ProposedSkillsTest` (1), `Support/AtomicFileWriterOrphanSweepTest` (1), `Support/MediaStoreTest` (1), `Support/ToolOutputSpillTest` (1), `Tools/BuiltIn/ApplyPatchTest` (1), `Tools/BuiltIn/EditMultiEditTest` (1), `Tools/BuiltIn/NotebookEditTest` (1), `Tools/Sandbox/ServerJailTest` (1), `Tools/ToolDescriptionGuidanceTest` (1), `Tools/ToolSecurityTest` (1)

#### other: 229 tests, 138 files

`Media/Voice/AudioRecorderTest` (8), `Diagnostics/RuntimeNoticeSinkTest` (7), `Host/Commands/ShellsCommandTest` (6), `Lint/TestRunnerTest` (6), `Session/CheckpointRefLifecycleTest` (6), `Backend/CommandBackendChildAbandonTest` (5), `Config/ThemeFileTest` (5), `Cli/LoginKeychainTest` (4), `Cli/NonInteractiveRefusalDocumentTest` (4), `Workspace/GhRunnerTest` (4), `Acp/AcpCancelTest` (3), `Attachments/ContextMentionsTest` (3), `Chat/RewindFilesTest` (3), `Commands/CommandSpecScrubbedEnvTest` (3), `Commands/MemoryImportCommandTest` (3), `Commands/RulesCommandTest` (3), `Diagnostics/RuntimeNoticeSinkStderrTest` (3), `Host/Commands/AgentsTreeCommandTest` (3), `Host/SessionHostCommandsTest` (3), `Host/TurnControllerBundleShellTest` (3), `Protocol/ChannelSubscriberFeedTest` (3), `Tools/CapabilityAwareDescriptionTest` (3), `Backend/EngineBackendTest` (2), `Chat/UndoRefusalsTest` (2), `Cli/BootstrapEnsureDirReportTest` (2), `Cli/NonInteractiveMentionsTest` (2), `Config/ReadmeSuiteFigureDriftTest` (2), `Format/FormatAutoTableTest` (2), `Hooks/AuditHookRefusalNoticeTest` (2), `Host/Commands/ReviewHostCommandTest` (2), `Host/ServedProjectCommandTrustTest` (2), `Host/SessionHostMcpSurfaceTest` (2), `LSP/LspLauncherAutoDetectTest` (2), `MCP/StdioMcpServerTest` (2), `Memory/ForeignMemoryImporterTest` (2), `Renderer/StatusLineSegmentTest` (2), `Skills/LearnedSkillsTest` (2), `SuiteChildStdinIsolationTest` (2), `Support/PtyBackendTest` (2), `Tools/BuiltIn/BashMissingRootTest` (2), `Tools/OutputTruncationTest` (2), `Tools/ShellOutputTest` (2), `Tools/UserTools/UserToolLoaderTest` (2), `Workflows/WorkflowLivePaneTest` (2), `Agents/CapabilityCardStoreTest` (1), `Agents/ForeignAgentPresetDirContainmentTest` (1), `Agents/MailboxTest` (1), `Agents/TaskListCasAndCycleTest` (1), `Agents/TaskListTest` (1), `Attachments/McpResourceMentionsTest` (1), `Backend/AutoTestReflectionTest` (1), `Backend/BackendContractWideningTest` (1), `Backend/CommandBackendTest` (1), `Chat/PaletteThemePickerTest` (1), `Chat/ReadOnlySessionTest` (1), `Chat/UndoRedoDiffCommandsTest` (1), `Chat/VoicePushToTalkTest` (1), `ClaudeCodeMcpClientTest` (1), `Cli/ArgvValueConsumptionTest` (1), `Cli/BootstrapStatusLineWiringTest` (1), `Cli/BootstrapUserConfigTest` (1), `Cli/DoctorConfigModeTest` (1), `Cli/DoctorExtensionProbesTest` (1), `Cli/LegacyMigrationTest` (1), `Cli/NonInteractiveBackendErrorExitTest` (1), `Cli/NonInteractiveProviderFailureTest` (1), `Cli/NonInteractiveStdinGraceTest` (1), `Cli/ServeArgsTest` (1), `Cli/SessionImportSubcommandTest` (1), `Cli/SessionLaunchFlagsTest` (1), `Commands/ForeignCommandDiscoveryTest` (1), `Commands/InstructionsCommandTest` (1), `Config/PolicySnapshotTest` (1), `Config/Settings/SettingsSchemaTest` (1), `Config/Settings/Validator/FormsValidatorDelegationTest` (1), `Context/MemoryBlockTest` (1), `Context/RepoMapBlockTest` (1), `Context/SymbolMapBlockTest` (1), `Hooks/AuditLogReaderTest` (1), `Hooks/HookEnvelopeTest` (1), `Hooks/HookGateE2ETest` (1), `Hooks/ScriptHookSystemMessageNoticeTest` (1), `Host/AheadOfNeedSkipRulesTest` (1), `Host/Commands/AgentsCapabilitiesCommandTest` (1), `Host/Commands/HooksLogCommandTest` (1), `Host/Commands/SkillsHistoryUndoTest` (1), `Host/Commands/UndoCommandTest` (1), `Host/ServedRuntimeNoticeDrainTest` (1), `Host/SessionHostTurnSettleWorkTest` (1), `Host/SessionTabsExtractionParityTest` (1), `Host/TranscriptProjectorMediaTest` (1), `Host/TurnControllerTest` (1), `Integration/BinCandyCodeJsonStdoutDiagnosticsTest` (1), `Integration/BinCandyCodeWiringTest` (1), `Integration/ForeignAgentPresetWiringTest` (1), `Integration/ForeignSkillWiringTest` (1), `Integration/PharCompatTest` (1), `MCP/McpClientDispatchPumpTest` (1), `MCP/McpClientTest` (1), `Media/ReelDependencyTest` (1), `Memory/ForeignMemoryImporterContainmentTest` (1), `Memory/MemoryHistoryTest` (1), `Protocol/MediaMethodsTest` (1), `Providers/ClaudeCodeInvocationThrowTest` (1), `Server/AttachResumeTest` (1), `Server/CookieSessionPersistenceTest` (1), `Server/DiscoveryReaderParityTest` (1), `Server/GatewayRecycleLoopClockTest` (1), `Server/TicketsTest` (1), `Server/TokenScopeTest` (1), `Server/TokenStoreFailClosedTest` (1), `SessionSaveLockTest` (1), `Session/SessionLiveLockHolderTest` (1), `Session/TranscriptResumeTest` (1), `Sessions/BackgroundShellWindowsArmTest` (1), `Support/AtomicFileWriterReplaceTest` (1), `Support/AtomicFileWriterTest` (1), `Support/ClassTestFloorCensusTest` (1), `Support/ClipboardImageTest` (1), `Support/CommandLoaderContainmentTest` (1), `Support/DaemonizeTest` (1), `Support/DescriptorInheritanceGuardTest` (1), `Support/FrontmatterCallSitesTest` (1), `Support/InterpolationOpenerTokenTest` (1), `Support/NonBlockingVocabularyTest` (1), `Support/PathJailContainmentTest` (1), `Support/ProcessIdentityParityTest` (1), `Support/RequirementDirectiveProvenanceTest` (1), `Support/SessionRelaunchTest` (1), `Tools/BashToolProgressTest` (1), `Tools/BuiltInToolTest` (1), `Tools/BuiltIn/DoctorBootProbeTest` (1), `Tools/BuiltIn/SkillToolResolutionTest` (1), `Tools/SubagentsToolTest` (1), `Tui/SessionPickerTest` (1), `Tui/Settings/SettingsFilesAndProfilesTest` (1), `Windows/WindowsBashSmokeTest` (1), `Workspace/PrStatusCacheTest` (1)

#### pcntl/posix/fork: 97 tests, 22 files

`Protocol/ShellsInputTest` (12), `Sessions/BackgroundShellInteractiveTest` (9), `Tools/InteractivePromptContainmentTest` (9), `MCP/McpBackgroundCallTest` (8), `Sessions/BackgroundShellRegistryTest` (7), `Support/ProcessContainmentPhpSetsidTest` (6), `Diagnostics/RuntimeNoticeSinkDeliveryTest` (5), `SuiteSkipRosterTest` (5), `Agents/AgentWorkerPoolForkFailureTest` (4), `Chat/HostedRuntimeNoticeWakeTest` (4), `Sessions/BackgroundSessionRunnerTest` (4), `Support/LogTest` (4), `Agents/AgentWorkerPoolTeardownForkTotalTest` (3), `MCP/ClaudeCodeMcpClientForkSafetyTest` (3), `Tools/Sandbox/EgressBridgeTest` (3), `Tools/Sandbox/EgressProxyProcessTest` (3), `Agents/SuspendedDelegationsTest` (2), `Tools/Sandbox/EgressAllowlistModeTest` (2), `BaseSystemPromptTest` (1), `Hooks/AuditHookConcurrentAppendTest` (1), `Hooks/HookLogConcurrentAppendTest` (1), `Tools/BashInteractiveBackgroundTest` (1)

#### mode bits / ownership: 74 tests, 29 files

`Chat/TurnHookAsyncTest` (6), `Cli/SubcommandsSessionLockGateTest` (6), `Acp/AcpPermissionBridgeTest` (5), `Permissions/ReadOnlySedAndLoopsTest` (5), `Acp/AcpSessionLoadTest` (4), `Cli/BatchModeTest` (4), `Session/SessionLockTest` (4), `Cli/BootstrapTrustedHomeOwnershipTest` (3), `Cli/SessionIdPresetTest` (3), `Hooks/HookLogTest` (3), `Support/ToolIpcFilesTest` (3), `Cli/BootstrapPermissionGateTest` (2), `Cli/BootstrapTrustGateSelfGrantTest` (2), `Cli/JsonSchemaEnvelopeTest` (2), `Cli/StreamJsonInputTest` (2), `Context/RuleLoaderContainmentTest` (2), `Permissions/ReadOnlyAwkTest` (2), `Server/StateDirTest` (2), `Session/HousekeepingTest` (2), `Sessions/BackgroundSupervisorTest` (2), `Skills/SkillPathPatternTest` (2), `Bundles/BundleInstallScopeTest` (1), `Cli/BootstrapConfigPathOverrideTest` (1), `Cli/CliLangCatalogueTest` (1), `Cli/DoctorChannelsChecksTest` (1), `Cli/SessionSubcommandsTest` (1), `Cli/UsageSubcommandTest` (1), `Protocol/PermissionAuditMethodTest` (1), `SuiteHomeSandboxContractTest` (1)

#### POSIX CLI absent (sh, printf, tmux, pdftotext, ctags, gh, editor): 42 tests, 9 files

`Hooks/BuiltIn/PostEditLintHookTest` (8), `Skills/SkillRequiresGatingTest` (7), `Support/SystemClipboardTest` (6), `Format/FormatRunnerTest` (5), `Hooks/BuiltIn/PostEditFormatHookTest` (4), `Tools/BuiltIn/ReadPdfTextTest` (4), `Commands/CustomCommandShellAndFileFormsTest` (3), `RepoMap/CtagsSymbolExtractorTest` (3), `Chat/BangShellTest` (2)

#### cmd.exe parses a POSIX string command: 36 tests, 9 files

`Tools/CapturedProcessDeadlineTest` (9), `Agents/AgentTest` (7), `Cli/BinInteractiveTtyGuardTest` (5), `Hooks/BuiltIn/AutoTestHookTest` (5), `Tools/PtyShimAutoloadResolutionTest` (4), `Cli/LspSubcommandTest` (3), `Cli/NonInteractiveUsageLedgerTest` (1), `Providers/PromptStabilityTest` (1), `SuiteChildStdinPrependResidualTest` (1)

#### bubblewrap: 30 tests, 6 files

`Tools/PtyRunToolTest` (8), `Tools/Sandbox/BubblewrapHardeningTest` (8), `Tools/BashSandboxTest` (6), `Support/InteractiveWindowsArmsTest` (4), `Support/InteractiveSpawnCdGuardTest` (3), `Cli/DoctorSandboxProbeTest` (1)

#### signals / process tree: 25 tests, 6 files

`Backend/StreamingCommandBackendTest` (11), `LSP/LspConnectionShutdownTest` (7), `ClaudeCodeMcpClientShutdownTest` (3), `LSP/LspConnectionTest` (2), `Support/WindowsTaskKillTest` (1), `Workflows/WorkflowOrphanedRunTest` (1)

#### fd-3 bridge socketpair (ScriptRunner): 22 tests, 2 files

`Tools/Script/ScriptRunnerTest` (16), `Tools/BuiltIn/ScriptToolTest` (6)

#### timing: 17 tests, 6 files

`Chat/CustomCommandShellAsyncTest` (7), `Agents/EngineExecutorTest` (3), `MCP/ClaudeCodeMcpClientDeadlineTest` (2), `Tools/BuiltIn/BashTimeoutTest` (2), `Tools/BuiltIn/GrepTimeoutTest` (2), `Tools/ToolCapSettingsTest` (1)

#### FIFO: 15 tests, 2 files

`Tools/ShellSendTest` (9), `Tools/BuiltIn/NonRegularFileRefusalTest` (6)

#### git subprocess: 13 tests, 6 files

`Context/EnvironmentBlockTest` (6), `Context/EnvironmentBlockGitTimeoutTest` (3), `Chat/AutoCommitTurnTest` (1), `Context/EnvironmentBlockGitConfigIsolationTest` (1), `Hooks/BuiltIn/AutoCommitHookTest` (1), `Host/Commands/CommitHostCommandTest` (1)

#### stub server/php -S: 7 tests, 1 files

`Cli/WorkflowSubcommandTest` (7)

#### path separator: 7 tests, 3 files

`Permissions/BashPermissionPromptTest` (5), `Server/PermissionFirstWinsTest` (1), `Tools/BuiltIn/WriteTest` (1)

#### AF_UNIX socket: 7 tests, 1 files

`Tools/Sandbox/EgressProxyTest` (7)

#### shebang / sh script: 5 tests, 1 files

`ChatTest` (5)

## Windows-only skip gates

Every gate below skips or narrows a test only on a host that cannot do the thing. On Linux each one runs the full assertion, which is why the Linux figure stays at 34,087 tests with 11 skips. Counts are call sites / files under `candy-code/tests` at `2b7d328c3a`.

### Helper gates (`tests/Support/HostFs.php`, `tests/Support/HostProc.php`)

| Gate | Sites / files | Reason on Windows |
|---|---:|---|
| `HostFs::symlinkOrSkip()` | 240 / 102 | `symlink()` needs SeCreateSymbolicLinkPrivilege (Developer Mode or elevation); without it there is no link to test |
| `HostFs::symlinkIfAble()` | 3 / 2 | same; the caller keeps its non-link half |
| `HostFs::assertModeBits()` | 135 / 65 | POSIX bits are synthetic (`0666` files, `0777` dirs even after `chmod 0600`); asserts the entry exists instead, one assertion either way |
| `HostFs::assertModeString()` | 13 / 9 | same, for `drwx------`-style strings |
| `HostFs::assertReportedModeBits()` | 2 / 3 | same, for a mode the product reports rather than reads |
| `HostFs::requireModeBits()` | 9 / 5 | skips: the test judges a mode (world-writable refusal, repair) that cannot exist |
| `FileMode::enforced()` early returns | 6 / 3 | the world-writable arm of AuditHook and friends is unreachable when modes are synthetic |
| `HostFs::requirePosixIdentity()` | 2 / 2 | no POSIX uid/gid exists |
| `HostFs::shellScript()` | 38 / 3 | a `.sh` fixture runs through Git Bash; skips if `bash.exe` is absent (bare `.sh` opens the editor via the file association) |
| `HostProc::sh()` | 19 / 14 | a POSIX string command goes through `bash -c` instead of cmd.exe; skips without Git Bash |
| `HostProc::spawnable()` | 5 / 4 | wraps a PHP fake in a `.bat` (CreateProcess runs only `.exe`/`.bat`/`.cmd`) |
| `HostProc::spawnableSh()` | 3 / 1 | wraps a `#!/bin/sh` fake in a `.bat` calling Git Bash; skips without it |

### Capability guards inside tests

| Guard | Sites / files | Reason |
|---|---:|---|
| `function_exists('pcntl_fork')` | 177 / 131 | no pcntl on Windows PHP: forked dispatch, fork-safety and child-reap paths do not exist |
| `function_exists('pcntl_waitpid')` | 80 / 63 | same |
| `function_exists('posix_geteuid')` | 39 / 30 | no posix: the product uses its `noposix` / `get_current_user()` scope, and the tests mirror it |
| `function_exists('posix_mkfifo')` | 5 / 3 | no FIFOs |
| `HostProc::windows()` arms | 7 / 5 | provider fakes named by `.bat` path; Windows-only shapes |

Most pcntl/posix guards predate this work: they protect builds without those extensions on any OS. Added in this effort: AgentResumeIpcHonestyTest (3 cases, `collect()`/`runInChild()` only run around a forked child) and the posix-scope derivations in batch 4.

### Explicit skips

| Test | Reason |
|---|---|
| `Cli/SelfUpdateTest.php:1576` | chmod carries no executable bit on NT; the Windows swap leg ends at the documented rename refusal |
| `Support/WindowsTaskKillTest.php:521`, `:908` | needs bash to run the MSYS script |
| `Support/WindowsTaskKillTest.php:1058` | every Windows host has `taskkill`; this leg pins the binary-missing path of a POSIX host |
| `Tools/BuiltIn/GlobTest.php:438` | a path past MAX_PATH is refused while `LongPathsEnabled` is off |
| `Tools/BuiltIn/GrepEngineDifferentialTest.php:204` | `symlink()` refused, so there is no link to name |
| `Windows/WindowsBashSmokeTest.php`, `Windows/WindowsPtyRunSmokeTest.php` | platform arms: each side skips the other OS's leg |
| `Context/EnvironmentBlockTest.php` (4 tests + the filename half of one) | NTFS forbids `<`, `>` in a file or directory name, and git stores a branch as a loose ref file; the 359-byte multi-segment ref passes MAX_PATH |
| `Context/OnTouchInstructionFramingTest.php` (quote in the path) | NTFS forbids `"` in a file name |
| `Context/ImportResolverTest.php` (2), `Context/InstructionFileLoaderTest.php` (forced import out of the checkout) | the `@`-import grammar has no drive-letter form, so `@C:\x` is never an import (follow-up 10) |
| `Tools/ToolOutputBudgetTest.php` (2, conditional) | skips only when the fixture's open fence is longer than the 120-byte clipped head, which a deep TMP causes on any OS (follow-up 9) |
| `Workflows/WorkflowSafetyRailsTest.php` (NUMBER_OF_PROCESSORS probe) | `putenv()` does not change what Windows PHP reads back for `NUMBER_OF_PROCESSORS` (measured) |
| `Tools/BuiltIn/LsTest.php` (case collision) | NTFS is case-insensitive, so two names that differ only in case are one file |
| `Cli/BinInteractiveTtyGuardTest.php` (keyboard under a piped stdin) | the premise is a POSIX controlling terminal (`/dev/tty`) behind a piped stdin, driven through util-linux `script(1)`; a Windows console has neither |
| `Cli/DoctorConfigModeTest.php`, `Cli/BootstrapEnsureDirReportTest.php`, `LSP/LspInstallerTest.php` (3) | `HostFs::requireModeBits()`: the premise is a stored mode (a 0500 parent, a 0640 file, an execute bit) |
| `Context/RuleLoaderTest.php` (case-variant dedupe) | NTFS folds case, so `FOO.md` overwrites `foo.md` and there is nothing to collapse |
| `Tui/DirectoryPickerTest.php` (the tab-name leg only) | NTFS refuses 0x01-0x1F in a name; the C1/PUA leg of the same test still runs |
| `Context/EnvironmentBlockGitTimeoutTest.php` (3) | the stall is a `git` shim planted first on PATH; CreateProcess resolves a bare `git` to `git.exe` only, so a script cannot stand in (follow-up 20) |
| `Tools/BuiltIn/BashWindowsSpecTest.php` (2) | the fake `bash.exe` is a `#!` script, which only a POSIX kernel starts; the real Bash tests spawn the real Git Bash through the same argv |
| `Support/SystemClipboardTest.php` (6) | the fakes are script stubs on PATH, and the Windows tool locator offers only PE images (`is_executable()` is true only for a PE); sugar-clipboard's ChainTest pins the Windows ladder |
| `LSP/LspConnectionShutdownTest.php` (9) | the fake servers trap SIGTERM with `pcntl_signal`, and the EOF control needs it too; no pcntl on Windows PHP |
| `Tools/BuiltIn/GrepInstructionWiringTest.php` (2), `Context/OnTouchInstructionFramingTest.php` (1), conditional | skip only when the open fence is longer than the 120-byte clipped head, as in ToolOutputBudgetTest (follow-up 9) |
| `Tools/Script/ScriptRunnerTest.php` (short write), `Support/DescriptorInheritanceGuardTest.php` (fd-3 identity probe) | Windows does not lower `SO_SNDBUF`, so a 2 MiB write is never short (the POSIX run pins the remainder contract); the identity probe stats `/dev/null` and a Windows `proc_open` takes no descriptor 3 |
| `Cli/SelfUpdateTest.php` (rollback) | pinned to the POSIX swap leg: Windows stages the restore for a detached helper, so live bytes change only after the process exits |

## Product follow-ups

1. **ScriptRunner's fd-3 bridge cannot work on Windows** (ScriptRunnerTest 16, ScriptToolTest 6). The child talks to the parent over `php://fd/3`. Windows children inherit only fds 0–2, and there is no AF_UNIX socketpair.
   - The fix is a loopback TCP listener plus a one-time token passed in the child's environment.
   - The bridge carries tool calls, so this is a security-relevant redesign: bind 127.0.0.1 only, require the token before the first frame, and accept one connection.
2. **No SIGKILL for cancellation.** A cancelled or throwing completion waits out the TERM grace (StreamingCommandBackend: 3.5 s against a 1–2 s bound). Windows needs `WindowsTaskKill` (`taskkill /T /F`) straight away on cancel, rather than a signal that is not delivered.
3. **ProcessExecutor memory pressure reads `/proc/meminfo`.** On Windows this is always "unknown". `GlobalMemoryStatusEx` via FFI, or `wmic`/CIM, would give a real number.
4. **`bash -c` truncation past about 8 KB.** A Git Bash `bash -c <script>` longer than roughly 8–16 KB arrives truncated. The CreateProcess command line itself allows 32,767 chars, so the cut happens later (cmd or the MSYS argument re-parse); where exactly is not pinned down.
   - Any product path that inlines a large script into `bash -c` on Windows (hooks, custom shell commands, `!` bang commands with long heredocs) silently runs a prefix.
   - Feed long scripts through a temp file or stdin. ScriptHookJsonStdoutTest already does this for its 20 KB payload.
5. **Junctions are not symlinks to PHP.** `is_link()` is false and `lstat()` reports a directory for an NTFS junction (`mklink /J`), which needs no privilege.
   - Every "refuse a linked directory" gate (PrivateRetainedDir, LineAppends, HomeDirectory::owned, the path jails' link re-checks) is blind to junctions.
   - The jail still bounds by `realpath()`, which does resolve junctions, so the read gates hold. The "never follow a link" writes do not.
   - The fix is a `WindowsPath::isReparsePoint()` check (FFI `GetFileAttributesW` & `FILE_ATTRIBUTE_REPARSE_POINT`) beside each `is_link()`.
6. **Untested `str_starts_with($p, '/') ? $p : $base . '/' . $p` absolute checks.** These treat `C:\x` as relative and join it under the base, producing `base/C:\x`:
   - `Bundle.php:513`
   - `ReinjectionPlan.php:415`, `:446`
   - `BashEscapeDenyHook.php:573`
   - `GitCommandHandlers.php:1507`
   - `PermissionRule.php:1231`, `:1270`
   - `JailPaths.php:104`
   - `SessionPicker.php:895`
   - `AutoCommitter.php:800`, `:824`

   The permission, jail and escape-deny sites need a security review before they change: making them recognize `C:\` changes what a rule matches. Do not change them blindly.
7. **Ownership checks.** `owned()` and the world-writable refusals have no Windows meaning, because modes are synthetic. They currently pass by construction (`FileMode::enforced()` is false). A real check would read the owner SID and DACL (`GetNamedSecurityInfoW`); until then, the Windows trust model rests on the profile directory's default ACL.
8. **Git's read-only object files.** Checkpoint and rewind cleanup that `unlink`s inside `.git` fails on Windows until each file is chmodded writable (GitCommandHandlersTest now does this in tearDown; CheckpointRefLifecycle and RewindFiles still fail on it). Any product path that deletes a worktree or a checkpoint ref directory by hand needs the same.

9. **The 120-byte clipped instruction head cuts a long open fence.** `TruncatesOutput::INSTRUCTION_HEAD_BYTES` keeps 120 bytes of a rule that no longer fits; when the governing file's path is longer than about 90 bytes, the `<project-instructions path="…">` line is cut before its `">`. The constant is priced into `instructionBodyFloor()` and the section accounting, so widening it is a measured change, not a one-liner. Any OS with a deep project path hits it; Windows hits it in the suite because TMP is deep.
10. **`@`-imports have no drive form.** `ImportResolver` recognizes `@/abs` and `@~/x` but not `@C:\x`, and a guard pins the pattern literal. A Windows user cannot import an absolute file.
11. **WorkspaceCheckpointer follows the system `core.autocrlf`.** Git for Windows sets `core.autocrlf=true` system-wide, so a restore writes CRLF where the snapshot held LF. The test pins `core.autocrlf false` in its fixture repo; the product's shadow repo should do the same.
12. **Mixed separators in displayed paths.** Paths built as `realpath($root) . '/x'` print as `C:\…\root/x` (instruction fences, grep lines, notices). Harmless to Windows, but two spellings of one file can defeat a string-equality dedupe; tests compare through `HostFs::slashed()`.
13. **react/dns probes `wmic`.** `Config::loadWmicBlocking()` passes null to `preg_match_all()` when `wmic` is absent (removed from current Windows), a Deprecated notice that fails 17 files under `failOnDeprecation`. Vendor code: report upstream or pin a nameserver.
14. **A double-forked MSYS child escapes the tree kill.** BackgroundShellRegistryTest's `( trap "" TERM; while :; do sleep 0.05; done ) & exit 0` members outlived every run: after the launching bash exits, the orphan's Windows parent is gone, so `taskkill /T` cannot reach it, and TERM is ignored by design. Fifteen such loops were found alive after the batch-6 reruns and killed by PID. Containment needs a Job Object (`CreateJobObjectW` + `JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE`) around the spawned shell; until then a background shell that daemonizes leaks on Windows.

15. **Bare executable names in a proc_open argv.** CreateProcess searches the application directory and System32 before PATH, so a bare `bash` is WSL's launcher, not Git Bash. CommandSpec was fixed in this pass; any other argv that names `bash`, `sh` or a POSIX tool bare should go through `ShellInvocation`/`WindowsShell::locateRunnable()`.
16. **`/dev/null` descriptors.** `['file', '/dev/null', 'w']` on Windows opens `<drive>:\dev\null` relative to the current drive: it fails when `\dev` is absent and silently creates a real file when it exists. Six product sites now open `NUL` (AudioRecorder in `f69f365c26`); McpLoginFork is fork-only and was left alone. The test descriptors moved to `HostProc::devNull()` in `1f33c272cc`. `F:\dev\null` from earlier runs is stray and can be deleted.
17. **LsTest builds 100,000 files.** It passes on Windows but takes minutes on NTFS; it is a slow file, not a hang.

18. **Empty, closed stdin costs `-p` two seconds on Windows.** `stream_select()` reports every Windows pipe ready, and `fstat()` gives 0 bytes both at EOF and on an empty open pipe, so the first-byte grace cannot tell a closed-empty stdin from a silent writer: it waits the full 2 s and prints the "stdin stayed silent" notice. Piped data is never lost (any byte ends the wait). A non-blocking EOF test needs `PeekNamedPipe` (it fails with `ERROR_BROKEN_PIPE`) through sugar-core's Kernel32 FFI binding. NonInteractiveUsageLedgerTest's one-stderr-line pin fails on it.
19. **A crashed holder leaves `<id>.lock.pid` on Windows.** It is read only while the lock is held, so a stale one is overwritten by the next holder and misleads nothing; `gc` does not count it (it walks `*.lock`).
20. **The git-timeout tests need a PE stand-in on Windows.** A tiny `git.exe` fixture (or a test seam for EnvironmentBlock's git binary) would let the hung-git cutoff run there; the product's tree kill is exercised elsewhere (WindowsTaskKillTest), so this is coverage, not a known bug.
21. **An earlier HookContextFiles run left `F:\proc\self\sc-hook-ctx-impossible`** (empty directories): `/proc/self/...` with a recursive mkdir is creatable on Windows. The test no longer does that; the stray directories still need a manual `rmdir` (a safety check refused the removal from this session).

22. **Windows liveness cannot tell a recycled pid from its owner.** Kernel32 `OpenProcess` answers "running", not "same process" (as signal 0 does under POSIX); `GetProcessTimes` gives a creation time to compare. Not exploited in tests.
23. **sugar-image TermDb empties the symbol set** when both the `windows-console` row (ComSpec, BLOCK|BORDER) and the `TERM=linux` ASCII row match: the intersection drops ASCII, and Doctor prints no classes at all.
24. **`WindowsShell::locate()` prefers an extensionless file over its `.cmd` sibling** (npm installs exactly that pair), and CreateProcess cannot start the extensionless one. `locateRunnable()` may be what `ProcessContainment::locateOnPath()` wants; many callers.
25. **`--continue` matches the stored cwd by exact string.** Another spelling of the same directory (case, `/` vs `\`) would not count as this checkout. Not observed: launches store `getcwd()` themselves.
26. **Launch-notice rows clip two long Windows paths** against the 400-character row limit; the stderr copy stays whole.
27. **sugar-releases has 8 Windows failures of its own** (mode bits and the staged-install leg); outside this pass. Batch 12's Linux run was green for it (178 tests).
28. **An unjailed `Read` of `\\.\NUL` returns an empty success** where plain `NUL` is refused as non-regular. Not investigated.

## Method notes for the next pass

- Always run Windows phpunit with `--do-not-fail-on-phpunit-warning`: the pcntl runner warning is always there.
- Write output to a file, never a pipe: a stray `cat` child holds the pipe open.
- Convert edited files to LF before shipping to Linux. The Windows checkout writes CRLF, and a CRLF test file fails the drift guards.
- Source-scanning guards to respect when touching src:
  - ReadPathCensusTest: every new read sink needs a verdict.
  - ContainedPathInventoryTest: pinned per-file counts of hand-spelled `str_starts_with(…, … . '/')`.
  - GlobDialectDifferentialTest: harvests short `*`/`?` literals.
  - EnvRosterDriftTest: every env var read must be documented.
  - COMPARISON.md: cites line numbers, so edits above a cited line must keep line count.
- `stream_socket_pair()` on Windows needs `STREAM_IPPROTO_IP` as the third argument.

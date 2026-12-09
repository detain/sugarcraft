<?php

declare(strict_types=1);

namespace SugarCraft\Code\MCP;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use SugarCraft\Code\Agents\AgentPreset;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tools\Sandbox\SandboxBackend;
use SugarCraft\McpClient\HttpMcpAuthRequiredException;
use SugarCraft\McpClient\HttpMcpServer;
use SugarCraft\McpClient\SseMcpServer;
use SugarCraft\McpClient\AnswersServerRequests;
use SugarCraft\McpClient\McpPromptProvider;
use SugarCraft\McpClient\McpResourceProvider;
use SugarCraft\McpClient\McpRouter as LibraryMcpRouter;

final class McpClient
{
    // E710 moved the foreign-spelling vocabulary — the TYPE_ALIASES map and
    // normalizeEntry() — into {@see McpForeignTranslate}, the ONE table the
    // `candy-code mcp import` translator and this loader share. The read here
    // is byte-identical to what it was; only the home of the constants moved,
    // so a new foreign spelling can never be taught to one caller and not the
    // other.

    /** @var array<string, McpServer> */
    private array $servers = [];

    /**
     * Names of entries skipped because the config says `enabled: false`
     * (E708). Collected per {@see startServers()} run and reported WITH the
     * build failures rather than dropped in silence — the silent half is what
     * made a disabled opencode server indistinguishable from a running one.
     *
     * @var list<string>
     */
    private array $disabledServers = [];

    /**
     * Names of entries the admission check declined (audit MCP-5) in the last
     * {@see startServers()} run — not started, and not a config error: the
     * caller that supplied the check reports them.
     *
     * @var list<string>
     */
    private array $refusedServers = [];

    /**
     * Per stdio server attempted in the last {@see startServers()} run, the
     * inherited credentials its spawn withheld (item 0.14-b, decision D3).
     * Recorded whether or not the server came up — a server that failed its
     * handshake for want of a token is exactly the one worth naming.
     *
     * @var array<string, list<string>>
     */
    private array $strippedSecretEnv = [];

    private Client $httpClient;

    /**
     * The preset of the agent currently driving this client, if any. When set,
     * listTools()/callTool()/callToolByName() are filtered through McpRouter
     * against `$agentPreset->mcpServers`.
     */
    private ?AgentPreset $agentPreset;

    /**
     * Escape hatch for callers that are genuinely not agent-scoped (e.g.
     * system/admin tooling). Fails CLOSED by default: with no agent preset
     * attached, listTools()/callTool() see and reach nothing at all, so a
     * caller that forgets to call setAgentPreset() is denied rather than
     * silently handed every configured server's every tool.
     */
    private bool $unrestricted;

    /**
     * The setting whose globs become {@see $denyPatterns} at launch (E696):
     * `.mcp.json` server keys, `fnmatch` wildcards.
     */
    public const DENY_SETTINGS_KEY = 'disabledMcpServers';

    /**
     * Server-name pattern => "deny" (E696). Fed at launch from the
     * `disabledMcpServers` setting by
     * {@see \SugarCraft\Code\Cli\Bootstrap::mcpClient()}: a matching
     * server is never started ({@see startServer()}), and the map is applied
     * again on every listing and call, preset-routed or unrestricted, so a map
     * set after the servers came up still hides and refuses them.
     *
     * @var array<string, string>
     */
    private array $denyPatterns;

    /** @var list<string> entries {@see startServers()} skipped for matching a deny pattern */
    private array $deniedServers = [];

    /**
     * ISS-042: http entries whose start() was refused for credentials
     * (401/403), server name => [endpoint URL, HTTP status]. Recorded, never
     * thrown: the runtime class keeps its silent-skip contract for everything
     * that is not an auth refusal, and an auth refusal's silence was the
     * defect. The URL rides because `mcp auth login` keys the credential
     * store by server URL, not by `.mcp.json` name — the notice has to print
     * the argument the operator actually types.
     *
     * @var array<string, array{url: string, status: int}>
     */
    private array $authRequired = [];

    /**
     * Per-server startup state for the current start cycle: starting, ready,
     * failed or auth-required. Keyed by server name, in launch order.
     *
     * @var array<string, string>
     */
    private array $startupStates = [];

    /**
     * Handshakes still in flight, keyed by server name. Each runs in a Fiber
     * that suspends on the library's wait beat, so N servers start side by
     * side without forking and without blocking the caller on the first one.
     *
     * @var array<string, array{fiber: \Fiber, server: McpServer|\SugarCraft\McpClient\McpServer, deadline: float}>
     */
    private array $startups = [];

    /** @var list<string> server names in config order, so {@see $servers} keeps it */
    private array $launchOrder = [];

    /**
     * MCP-1/MCP-2 surface readout: the ONE launch-time pass over the provider
     * servers' rosters, kept for display and command materialization so the
     * `/mcp` panel and the Chat construction never pay a second exchange and
     * no keystroke path ever blocks on a server.
     *
     * This is NOT the roster's source of truth — that stays the live, per-call
     * {@see listResources()}/{@see listPrompts()} round trips, per the
     * READ ON DEMAND law on the capability interfaces. It is a snapshot of
     * bounded resource and prompt rows as of the moment the surface first asked, and
     * nothing that ENFORCES reads it.
     *
     * C-MCP-2.b: the resources leg keeps the bounded ROWS, not a size —
     * `mcp.resources` answers them on the wire while the panel's count rides
     * derived through {@see startedSnapshot()}.
     *
     * @var array<string, array{resources: list<array<mixed>>|null, prompts: list<array<mixed>>|null}>|null
     *      null = never primed; keyed by server name once it has been
     */
    private ?array $surfaceRosters = null;

    /**
     * C-MCP-2.b: rows the surface pass keeps per resource provider. The live
     * {@see listResources()} round trip stays unbounded-by-us (page caps ride
     * the transport); this is only the display snapshot's memory bound.
     */
    private const SURFACE_RESOURCE_ROWS_KEPT = 200;

    /**
     * MCP-7: the raw config entry seen for each server name at `startServers()`
     * time (project and user tiers alike, denied and disabled ones included —
     * this is metadata about the FILE, not an admission record). The lazy-shape
     * decision reads the per-entry `eager` flag from here, so the answer to
     * "did the operator ask for first-class bridges?" comes from the same
     * bytes the client itself loaded, never from a re-read that could have
     * drifted mid-session.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $entriesByName = [];

    /**
     * C-MCP-4.b: server names disabled for the CURRENT process by
     * `/mcp disable <server>` (name => true). Lives beside
     * {@see $denyPatterns} but is NOT one of its entries: the settings map is
     * operator-authored GLOBS frozen at launch, this set is exact names
     * decided mid-session by a human in the loop — which is why consults go by
     * key equality, never through fnmatch, and why the launch-frozen rosters
     * (the cache law on {@see $surfaceRosters} and on the model-facing tool
     * list) are left standing while CALLS are refused. Consulted by
     * {@see isServerAllowed()} and {@see router()}; enforced at the call ladder
     * of {@see callTool()}, {@see readResource()} and {@see prompt()}.
     *
     * Clone semantics are load-bearing: {@see forAgentPreset()} shallow-clones
     * this map, so a preset handle forked BEFORE a `/mcp disable` keeps its
     * pre-disable copy for its whole life — the toggle takes effect from the
     * NEXT turn's fresh fork, the same next-launch stance the credential store
     * documents, one level finer. The memoised launch client
     * ({@see \SugarCraft\Code\Cli\Bootstrap::mcpClient()}) is the ONE object
     * the command mutates, so later turns see the change through it.
     *
     * @var array<string, true>
     */
    private array $sessionDisabled = [];

    /**
     * C-TOOL-4.e: the sandboxScope `mcp` jail installed by
     * {@see setSandbox()} — null means nothing jails (the `mcp` scope is not
     * requested or `bashSandbox` is off), a backend means every stdio server
     * that does not carry the user-tier `"sandbox": false` opt-out spawns
     * behind its prefix.
     */
    private ?SandboxBackend $sandboxJail = null;

    /** The jail's probe verdict — non-null means the jail cannot start. */
    private ?string $sandboxRefusal = null;

    /** The jail's writable root: this launch's trust root. */
    private string $sandboxRoot = '';

    /**
     * Stdio servers whose `"sandbox": false` was ignored (non-user tier).
     *
     * @var list<string>
     */
    private array $sandboxOptOuts = [];

    public function __construct(
        private string $configPath,
        ?Client $httpClient = null,
        ?AgentPreset $agentPreset = null,
        bool $unrestricted = false,
        array $denyPatterns = [],
        private readonly ?McpAuthStore $authStore = null,
        // Audit MCP-5: asked of every entry AFTER it is canonicalised and
        // BEFORE anything is built or spawned — `(string $name, mixed $type,
        // array $entry, string $tierPath): bool`. Evaluated on the bytes this
        // client itself loaded, so there is no window between a check and the
        // start in which `.mcp.json` could change. Null admits everything, as
        // before. MCP-3 appends `$tierPath`: the file that entry was read
        // from, so the grant site can tell its two tiers apart. A 3-param
        // closure still mounts — PHP hands extra arguments to user functions
        // that ignore them.
        private readonly ?\Closure $admit = null,
        // MCP-3: the operator tier file, read after the project file and
        // shadowed by it name for name. Empty string = no user tier for this
        // client. Neither path is re-adjudicated here: containment and trust
        // were decided at the grant site, and an entry that lost its verdict
        // arrives as an empty path, not as a second opinion.
        private readonly string $userConfigPath = '',
    ) {
        // Injectable so tests can supply a MockHandler-backed client; defaults to
        // a real client for production use.
        // MCP-4 (audit re-run F-1): the client-level default refuses redirects
        // too — every http/sse leg inherits the no-egress posture even if a
        // future call site forgets its per-request option (the transports set
        // it per-request as the load-bearing gate; this is the belt).
        $this->httpClient = $httpClient ?? new Client(['timeout' => 30, 'allow_redirects' => false]);
        $this->agentPreset = $agentPreset;
        $this->unrestricted = $unrestricted;
        $this->denyPatterns = $denyPatterns;
    }

    /**
     * Set (or clear) the preset of the agent driving this client, so that
     * subsequent listTools()/callTool()/callToolByName() calls are routed
     * through McpRouter::resolveAllowedTools() against the preset's `mcpServers`
     * allowlist rather than exposing every configured server unconditionally.
     */
    public function setAgentPreset(?AgentPreset $agentPreset): void
    {
        $this->agentPreset = $agentPreset;
    }

    /**
     * C-AGT-3: a copy of this client bound to $agentPreset — the production
     * caller {@see setAgentPreset()} always lacked. The launch client is
     * shared by every roster (TaskTool's engine and the worker-pool grants
     * both run through the one instance), so scoping one agent could never
     * mutate it in place; instead each preset gets its own handle. Started
     * servers travel BY HANDLE: the shallow clone shares the same
     * {@see McpServer} objects (stdio children are never duplicated, and a
     * scoped run talks to the same live server the main agent does), the
     * bookkeeping arrays copy with it, and the router is rebuilt per call
     * ({@see router()} caches nothing), so the clone carries no stale routing
     * state. A clone never starts servers — {@see $admit} and the config
     * paths stay bound to the original for exactly that reason. The preset
     * branch takes precedence over the launch client's `unrestricted` flag:
     * routing checks `agentPreset` first in listTools()/callTool().
     *
     * C-MCP-4.b spells out what that copying means for a mid-session
     * `/mcp disable`: the clone inherits the refusals armed up to fork time,
     * and later toggles on the launch client never reach a handle already
     * forked — the toggle takes effect from the NEXT turn, not the running one.
     */
    public function forAgentPreset(AgentPreset $agentPreset): self
    {
        $scoped = clone $this;
        $scoped->setAgentPreset($agentPreset);

        return $scoped;
    }

    /**
     * MCP-7: the config entries this client read during `startServers()`,
     * keyed by server name, project tier winning each shared name (the
     * shadow-safe record point is inside `startServer()`). Metadata only —
     * the lazy-shape decision's `eager` lookup.
     *
     * @return array<string, array<string, mixed>>
     */
    public function configEntries(): array
    {
        return $this->entriesByName;
    }

    /**
     * Set the global wildcard deny-pattern map (server-name pattern => "deny")
     * forwarded to McpRouter on every routed call, alongside the active agent
     * preset's allowlist, and applied by the unrestricted arm and by
     * {@see startServers()} too.
     *
     * @param array<string, string> $denyPatterns
     */
    public function setDenyPatterns(array $denyPatterns): void
    {
        $this->denyPatterns = $denyPatterns;
    }

    /**
     * Install the `mcp` sandboxScope jail for stdio servers (C-TOOL-4.e).
     *
     * Same BEFORE-the-start posture as {@see self::setDenyPatterns()} (the
     * E696 law): `Bootstrap::mcpClient()` installs this before `startServers()`
     * so no server can be built without the jail decision. A non-null
     * `$refusal` — the probe said the jail cannot start — makes every scoped,
     * non-opted server refuse through {@see self::stdioJailPrefix()} rather
     * than spawn unconfined; nothing ever dials out of the jail-less path
     * because of a broken jail.
     *
     * @param string $writableRoot the trust root: the jail's one writable
     *                             directory, and the fallback spawn cwd
     *                             (the per-server cwd rides the jail's
     *                             `--chdir`, so a user-tier `$HOME` cwd from
     *                             C-MCP-1 survives the jail without making
     *                             `$HOME` writable)
     */
    public function setSandbox(?SandboxBackend $jail, ?string $refusal, string $writableRoot): void
    {
        $this->sandboxJail = $jail;
        $this->sandboxRefusal = $refusal;
        $this->sandboxRoot = $writableRoot;
    }

    /**
     * C-MCP-4.b: refuse CALLS to $server for the rest of this process unless
     * $server was already refused by a launch deny pattern or the active
     * preset — this adds a refusal, it never rescues one. The toggle is exact
     * by name (never a glob), takes effect through
     * {@see isServerAllowed()}/{@see router()} from the next check onward, and
     * is inherited at clone time by preset handles forked after it
     * ({@see forAgentPreset()}). Idempotent.
     */
    public function disableForSession(string $server): void
    {
        $this->sessionDisabled[$server] = true;
    }

    /**
     * C-MCP-4.b: undo {@see disableForSession()} in this process. Only ever
     * lifts a session refusal — a name still matched by a launch deny pattern
     * stays denied, because the settings map is operator-authored and frozen
     * at launch; telling `/mcp enable` it had rescued such a server would be
     * the fabrication. Idempotent.
     */
    public function enableForSession(string $server): void
    {
        unset($this->sessionDisabled[$server]);
    }

    /**
     * C-MCP-4.b: the session refusals currently armed, exact server names.
     *
     * @return list<string>
     */
    public function sessionDisabledServers(): array
    {
        return array_keys($this->sessionDisabled);
    }

    /**
     * C-MCP-4.b: the ONE wording every session refusal carries — the fix is
     * named inside the refusal, because a model told only "not allowed" will
     * not know a human armed it mid-session and how to walk it back.
     */
    private static function sessionRefusalMessage(string $server): string
    {
        return "MCP server $server is disabled for this session (/mcp enable $server)";
    }

    /**
     * Load and start MCP servers from config.
     *
     * EVERY ENTRY IS ATTEMPTED, and every one that comes up is registered, even
     * when an earlier or later entry fails — see {@see startServer()} for the
     * three measured routes by which one bad entry used to disable the whole
     * file, and for why the failures are still reported rather than swallowed.
     *
     * @throws \RuntimeException naming every entry whose CONFIG could not be
     *         built — an unrecognised `type` — AFTER all of them have been
     *         attempted, so the throw no longer decides which servers get to
     *         exist, and (E708) naming SEPARATELY every entry the config
     *         itself disabled (`enabled: false`) and that was therefore not
     *         started — a deliberate skip is reported, not dropped. A server
     *         whose `start()` merely fails is skipped silently,
     *         as it always was; see {@see startServer()} for why those two are
     *         not the same event. A caller that wants the working servers
     *         regardless catches this and carries on — which is what
     *         {@see \SugarCraft\Code\Cli\Bootstrap::mcpClient()} does, and
     *         why that seam is the one place in this package writing both
     *         `error_log()` and the transcript.
     */
    public function startServers(): void
    {
        $configError = null;
        try {
            $this->beginStartup();
        } catch (\RuntimeException $e) {
            $configError = $e;
        }
        $this->startAllBlocking();
        if ($configError !== null) {
            throw $configError;
        }
    }

    /**
     * Launch every configured server WITHOUT waiting for any of them to come
     * up, then return. Each stdio handshake is left suspended on its wait
     * beat; {@see tick()} advances them, and {@see startupStates()} reports
     * where each one stands. A caller that must not stall on a cold `npx`
     * calls this and pumps {@see tick()} from its event loop; a server that
     * is still `starting` simply contributes no tools yet.
     *
     * Config errors are still reported after every entry has been attempted,
     * exactly as {@see startServers()} always did, so this throws the same
     * aggregate — after the valid servers are already launched.
     *
     * @throws \RuntimeException see the config contract on {@see startServers()}
     */
    public function beginStartup(): void
    {
        $tiers = $this->loadConfig();
        $failures = [];
        $this->disabledServers = [];
        $this->refusedServers = [];
        $this->deniedServers = [];
        $this->authRequired = [];
        $this->strippedSecretEnv = [];
        $this->startupStates = [];
        $this->startups = [];
        $this->launchOrder = [];

        // MCP-3: read in tier order (project first) with one rule — a name the
        // first tier declared is not started twice. The shadow test runs
        // BEFORE the shape check, so a shadowed user entry is invisible to
        // every report; the higher tier owns the name, including owning the
        // right to mis-shape it.
        $declaredNames = [];
        foreach ($tiers as $tier) {
            foreach ($tier['servers'] as $name => $serverConfig) {
                if (\in_array($name, $declaredNames, true)) {
                    continue;
                }
                $declaredNames[] = $name;

                // ISS-091: the shape check rides HERE, in the loop, rather than
                // relying on {@see startServer()}'s typed parameters. `declare
                // (strict_types=1)` is in force: a JSON key like `"1"` arrives from
                // json_decode as an INT key (PHP casts numeric-string keys), and a
                // `"mcpServers": {"x": []}` whose value is not an object fails the
                // same way — either would raise a TypeError on the call itself,
                // BEFORE startServer()'s per-entry guard existed, aborting the loop
                // exactly like the old `match` throw did: later servers never
                // started, and the inventory — which reads the file, not the loop —
                // kept listing them, so `mcp list` and the launch disagreed.
                if (!is_string($name) || !is_array($serverConfig)) {
                    $failures[] = sprintf(
                        '%s (entry is %s, not a named server object)',
                        is_string($name) && $name !== '' ? $name : json_encode($name, JSON_PARTIAL_OUTPUT_ON_ERROR),
                        get_debug_type($serverConfig),
                    );

                    continue;
                }

                $failure = $this->startServer($name, $serverConfig, $tier['path']);
                if ($failure !== null) {
                    $failures[] = $failure;
                }
            }
        }

        // AFTER the loop, deliberately: this is the whole fix. The throw used to
        // happen ON the offending entry, so entries after it were never even
        // constructed and the same broken file lost a different set of servers
        // depending purely on key order.
        if ($failures !== []) {
            $disabled = $this->disabledReport();

            throw new \RuntimeException(
                Lang::t('mcp.build_failed', [
                    'count' => count($failures),
                    'failures' => implode('; ', $failures),
                ])
                . ($disabled === '' ? '' : '. ' . $disabled),
            );
        }

        // E708: a purely disabled file still reports. A `false` the reader
        // ignores is the same silent-drop class as an `environment` map read
        // nowhere — the operator configured a decision and deserves to see it
        // honoured, not inferred from a server that quietly never appears.
        $disabled = $this->disabledReport();
        if ($disabled !== '') {
            throw new \RuntimeException($disabled);
        }
    }

    /**
     * Block until no launched server is still `starting`, pumping {@see tick()}
     * as it waits. The synchronous face of the startup state machine, for
     * callers that want the finished server set in hand, as before.
     */
    public function startAllBlocking(): void
    {
        while ($this->startups !== []) {
            $this->tick();
            if ($this->startups !== []) {
                usleep(5000);
            }
        }
    }

    /**
     * Advance every in-flight handshake that can make progress, and return at
     * once. Meant to be called periodically from the event loop.
     *
     * A handshake is resumed only when its stdout has bytes or its own
     * startTimeout has passed, found by ONE zero-timeout select across all of
     * them. Resuming a silent handshake would let the library wait out its
     * read slice in-line, and N silent servers would then serialise into N
     * slices per tick instead of overlapping.
     */
    public function tick(): void
    {
        if ($this->startups === []) {
            return;
        }

        $outputOwner = [];
        $output = [];
        $stdinOwner = [];
        $stdin = [];
        foreach ($this->startups as $name => $startup) {
            if (!$startup['server'] instanceof StdioMcpServer) {
                continue;
            }
            $pipes = $startup['server']->startupPipes();
            foreach ($pipes['output'] as $pipe) {
                $outputOwner[(int) $pipe] = $name;
                $output[] = $pipe;
            }
            if ($pipes['stdin'] !== null) {
                $stdinOwner[(int) $pipes['stdin']] = $name;
                $stdin[] = $pipes['stdin'];
            }
        }

        // Probes use a zero timeout: the point is to learn which handshakes can
        // progress without waiting, not to wait for them.
        $readable = $this->probe($output, $outputOwner, 'read');
        $writable = $this->probe($stdin, $stdinOwner, 'write');

        $now = microtime(true);
        foreach (array_keys($this->startups) as $name) {
            $startup = $this->startups[$name] ?? null;
            if ($startup === null) {
                continue;
            }
            $wantsWrite = isset($writable[$name]) && $this->isSuspendedInWrite($startup['fiber']);
            if (isset($readable[$name]) || $wantsWrite || $now >= $startup['deadline'] || !($startup['server'] instanceof StdioMcpServer)) {
                $this->advanceStartup($name);
            }
        }
    }

    /**
     * The startup state of every server launched or refused in the current
     * start cycle: `starting`, `ready`, `failed` or `auth-required`. Read-only
     * and side-effect free, for the `/mcp` panel. Servers the config disabled,
     * denied or the admission check refused have no row here; they keep their
     * own reports.
     *
     * @return array<string, string>
     */
    public function startupStates(): array
    {
        return $this->startupStates;
    }

    /**
     * Resume one in-flight handshake until it suspends again or finishes, then
     * settle it into its terminal state if it finished.
     */
    private function advanceStartup(string $name): void
    {
        $startup = $this->startups[$name];
        $fiber = $startup['fiber'];
        $server = $startup['server'];

        try {
            $fiber->isStarted() ? $fiber->resume() : $fiber->start();
        } catch (HttpMcpAuthRequiredException $e) {
            // ISS-042: a host that is down is routine, a server merely not
            // logged in has a one-command fix. Recorded here, not in the
            // build-failure aggregate, which is for config only.
            $this->authRequired[$name] = [
                'url' => ($server instanceof HttpMcpServer || $server instanceof SseMcpServer)
                    ? $server->endpoint()
                    : '',
                'status' => $e->status,
                // MCP-4: the transport rides the row; `sse` shares the exception.
                'transport' => $server instanceof SseMcpServer ? 'sse' : 'http',
            ];
            $this->recordStrippedSecretEnv($name, $server);
            $this->settleStartup($name, 'auth-required');

            return;
        } catch (\Throwable) {
            // Silent skip, as it always was: the reason is reported by the
            // log channel of the transport, and the state row says `failed`.
            $this->recordStrippedSecretEnv($name, $server);
            $this->settleStartup($name, 'failed');

            return;
        }

        if ($fiber->isTerminated()) {
            $this->recordStrippedSecretEnv($name, $server);
            $this->servers[$name] = $server;
            $this->settleStartup($name, 'ready');
        }
    }

    /**
     * The names whose pipes are ready for the given direction, from one
     * zero-timeout select over all of them.
     *
     * @param list<resource> $pipes
     * @param array<int, string> $owner pipe id => server name
     * @return array<string, true>
     */
    private function probe(array $pipes, array $owner, string $direction): array
    {
        if ($pipes === []) {
            return [];
        }
        if (\SugarCraft\Code\Support\WindowsPipes::runtimeNeedsIt()) {
            // select() calls an empty proc_open pipe ready on Windows. Read
            // readiness is what fstat says is waiting; the library's own
            // Windows writeLine arm paces stdin, so a write is always offered.
            $ready = $direction === 'read'
                ? array_filter($pipes, static fn($p): bool => \SugarCraft\Code\Support\WindowsPipes::available($p) > 0)
                : $pipes;
        } else {
            $read = $direction === 'read' ? $pipes : [];
            $write = $direction === 'write' ? $pipes : [];
            $except = null;
            if (@stream_select($read, $write, $except, 0) <= 0) {
                return [];
            }
            $ready = $direction === 'read' ? $read : $write;
        }
        $names = [];
        foreach ($ready as $pipe) {
            $names[$owner[(int) $pipe]] = true;
        }

        return $names;
    }

    /**
     * Whether a suspended handshake is parked in the library's write loop, the
     * one place it suspends before touching stdin. Its beat fires before the
     * write, so only a writable stdin can release it; a fiber parked in the read
     * loop must not be resumed on writability, or it would wait out its read
     * slice in-line.
     */
    private function isSuspendedInWrite(\Fiber $fiber): bool
    {
        if (!$fiber->isSuspended()) {
            return false;
        }
        foreach ((new \ReflectionFiber($fiber))->getTrace() as $frame) {
            if (($frame['function'] ?? '') === 'writeLine') {
                return true;
            }
        }

        return false;
    }

    private function settleStartup(string $name, string $state): void
    {
        unset($this->startups[$name]);
        $this->startupStates[$name] = $state;
        if ($state === 'ready') {
            $this->restoreConfigOrder();
        }
    }

    /**
     * Servers finish in whatever order their handshakes do; the tool list
     * built from {@see $servers} must not reshuffle with it.
     */
    private function restoreConfigOrder(): void
    {
        $ordered = [];
        foreach ($this->launchOrder as $name) {
            if (isset($this->servers[$name])) {
                $ordered[$name] = $this->servers[$name];
            }
        }
        foreach ($this->servers as $name => $server) {
            $ordered[$name] ??= $server;
        }
        $this->servers = $ordered;
    }

    /**
     * The entries the admission check refused in the last {@see startServers()}
     * run.
     *
     * @return list<string>
     */
    public function refusedServers(): array
    {
        return $this->refusedServers;
    }

    /**
     * The entries the last {@see startServers()} run did not start because
     * their name matches a deny pattern (E696). Not reported as a failure:
     * the operator's own setting declined them.
     *
     * @return list<string>
     */
    public function deniedServers(): array
    {
        return $this->deniedServers;
    }

    /**
     * The inherited credential-shaped variables each stdio server was started
     * WITHOUT in the last {@see startServers()} run, keyed by server name;
     * servers that lost nothing are absent. Names only, never values. The
     * launch notice reads this: a server needing one declares it in its
     * `env` block (`"GITHUB_TOKEN": "${GITHUB_TOKEN}"`) or the operator lists
     * it in `secretEnvAllowlist`.
     *
     * @return array<string, list<string>>
     */
    public function strippedSecretEnv(): array
    {
        return $this->strippedSecretEnv;
    }

    /**
     * The one-sentence launch notice for {@see strippedSecretEnv()}, or the
     * empty string when no server lost anything.
     */
    public function strippedSecretEnvNotice(): string
    {
        if ($this->strippedSecretEnv === []) {
            return '';
        }

        $parts = [];
        foreach ($this->strippedSecretEnv as $server => $names) {
            $parts[] = sprintf('%s (%s)', $server, implode(', ', $names));
        }

        return Lang::t('mcp.secret_env_stripped', ['servers' => implode('; ', $parts)]);
    }

    /**
     * Names the stdio servers whose `"sandbox": false` opt-out was IGNORED
     * because the entry did not come from the user settings file
     * (C-TOOL-4.e), or the empty string when none was. A project-tier
     * `.mcp.json` must not be able to opt its own server out of the
     * user's jail; the server jails as scoped and the user learns why.
     */
    public function sandboxOptOutNotice(): string
    {
        if ($this->sandboxOptOuts === []) {
            return '';
        }

        return Lang::t('sandbox.mcp.opt_out_ignored', ['servers' => implode(', ', $this->sandboxOptOuts)]);
    }

    /**
     * The http entries the last {@see startServers()} run refused for
     * credentials, name => [endpoint URL, HTTP status] (ISS-042). Empty
     * unless one answered 401/403 during its handshake.
     *
     * @return array<string, array{url: string, status: int}>
     */
    public function authRequired(): array
    {
        return $this->authRequired;
    }

    /**
     * The one-sentence launch notice for {@see authRequired()}, or the empty
     * string when nothing was refused. The row's whole product is the command
     * that fixes it — {@code candy-code mcp auth login <server-url>} — spelled
     * in the shell form docs/MCP.md documents (the in-chat `/mcp auth login`
     * only prints guidance; the browser leg cannot run inside the TUI). The
     * URL, not the `.mcp.json` name, is what the store keys on, so the URL is
     * what the printed argument must be.
     */
    public function authRequiredNotice(): string
    {
        if ($this->authRequired === []) {
            return '';
        }

        $parts = [];
        foreach ($this->authRequired as $server => $row) {
            $target = $row['url'] !== '' ? $row['url'] : $server;
            $parts[] = Lang::t('mcp.auth_required_row', [
                'server' => $server,
                'status' => $row['status'],
                'target' => $target,
            ]);
        }

        return Lang::t('mcp.auth_required', ['servers' => implode('; ', $parts)]);
    }

    /**
     * The one-sentence account of entries skipped for `enabled: false`, or the
     * empty string when nothing was skipped. Deliberately NOT phrased as a
     * build failure — the entry built fine and its own config declined to
     * run; the distinction is why this reads "disabled and skipped" where a
     * malformed entry reads "could not be built".
     */
    private function disabledReport(): string
    {
        if ($this->disabledServers === []) {
            return '';
        }

        // Flat count phrasing on purpose: one sentence shape for every count,
        // so no locale needs its own plural logic (audit providers-004).
        return Lang::t('mcp.disabled_report', [
            'count' => count($this->disabledServers),
            'servers' => implode(', ', $this->disabledServers),
        ]);
    }

    /**
     * Stop all MCP servers.
     */
    public function stopServers(): void
    {
        foreach ($this->startups as $startup) {
            $startup['server']->stop();
        }
        $this->startups = [];
        foreach ($this->servers as $server) {
            $server->stop();
        }
        $this->servers = [];
    }

    /**
     * Pump every STARTED stdio server's stderr once, between exchanges.
     *
     * E440's dispatch side from this angle: the client owns the server set, so
     * a caller that knows no exchange is in flight (the parent between turns)
     * can refresh all diagnostic tails in one call instead of holding server
     * handles. The instanceof narrowing is deliberate — {@see McpServer} does
     * NOT grow a pumpStderr(): a pump needs a real inbound channel behind it.
     * The spawned children carry fd 2; since C-MCP-3.c the SSE transport also
     * carries its persistent GET stream (and the streamable-HTTP arm will
     * carry one when its operator opts in) — those are drained here. The
     * Git arm owns no such channel, and making it answer with a no-op would
     * advertise a capability its transport cannot have.
     *
     * Same per-server contract as {@see StdioMcpServer::pumpStderr()} —
     * bounded, idempotent, never throws on a torn-down server. E699 widens
     * the narrowing to {@see ClaudeCodeMcpServer}, which is the second
     * SPAWNED child this client can own — the law is "only a spawned child
     * has an fd 2", and now exactly two classes qualify. C-MCP-3.c adds the
     * GET-stream elseif: the desk-bearing non-spawn arms, whose "stderr" is
     * the inbound event stream the same law admits.
     */
    public function pumpStderr(): void
    {
        foreach ($this->servers as $server) {
            if ($server instanceof StdioMcpServer || $server instanceof ClaudeCodeMcpServer) {
                $server->pumpStderr();
            } elseif ($server instanceof SseMcpServer || $server instanceof HttpMcpServer) {
                $server->pumpStream();
            }
        }
    }

    /**
     * E698: a LIVENESS READOUT of the servers this client has STARTED, with
     * zero side effects — no exchange, no `proc_open()`, no wire traffic.
     *
     * WHY IT CAN BE HONEST AT ALL: {@see startServer()} registers a server in
     * {@see $servers} ONLY after its `start()` succeeded, and a `start()` that
     * fails is skipped silently. So the map's KEYS are exactly "came up at
     * launch", and its ABSENCES are the silent skip — the pair the `/mcp`
     * panel renders as up-vs-not-up. This method adds the second half the map
     * could not carry before: whether a registered stdio child is STILL alive,
     * which until now nothing outside {@see writeLine()}'s EINTR branch ever
     * asked after launch.
     *
     * The instanceof narrowing is deliberate, same law as {@see pumpStderr()}:
     * {@see McpServer} does NOT grow an isUp(). A transport that has no
     * liveness to report should not be forced to fake one; a class outside
     * the factory's arms answers `transport: 'other'` with `up: null` —
     * unknown, which is the truth, rather than a default that reads as healthy.
     *
     * `tools` counts the START-TIME cache every transport already holds
     * ({@see StdioMcpServer::listTools()}, {@see HttpMcpServer::listTools()},
     * {@see GitMcpServer::listTools()} all return arrays built during the
     * handshake or constructor), so enumerating it costs no traffic.
     *
     * C-MCP-4.b: a row gains `disabled: true` when the server is under a
     * session refusal. It rides beside the real `up`/`tools` counts rather
     * than zeroing them — the refusal is a routing fact, the process is still
     * alive, and the panel shows both truths. Like everything else here, the
     * read is pure bookkeeping: the flag comes from the same map the call
     * ladder consults, and no exchange is entered.
     *
     * @return array<string, array{transport: string, up: bool|null, tools: int, resources?: int, disabled?: bool}>
     */
    public function startedSnapshot(): array
    {
        $rows = [];

        foreach ($this->servers as $name => $server) {
            $rows[$name] = [
                'transport' => match (true) {
                    $server instanceof StdioMcpServer => 'stdio',
                    $server instanceof HttpMcpServer => 'http',
                    $server instanceof SseMcpServer => 'sse',
                    $server instanceof GitMcpServer => 'git',
                    $server instanceof ClaudeCodeMcpServer => ClaudeCodeMcpServer::TYPE,
                    default => 'other',
                },
                'up' => match (true) {
                    $server instanceof StdioMcpServer,
                    $server instanceof HttpMcpServer,
                    $server instanceof SseMcpServer,
                    $server instanceof GitMcpServer,
                    $server instanceof ClaudeCodeMcpServer => $server->isUp(),
                    default => null,
                },
                'tools' => count($server->listTools()),
            ];

            // MCP-1 panel count: derived from the rows remembered by the
            // surface pass ({@see primeSurfaceRosters()}), never a fresh
            // exchange — the zero-traffic property of this readout is
            // unchanged, and C-MCP-2.b's row storage keeps the panel's key an
            // int exactly as before. An absent key means never asked or
            // refused, which is the truth the panel must not paper over by
            // inventing `0`.
            $resources = $this->surfaceRosters[$name]['resources'] ?? null;
            if ($resources !== null) {
                $rows[$name]['resources'] = \count($resources);
            }

            if (isset($this->sessionDisabled[$name])) {
                $rows[$name]['disabled'] = true;
            }
        }

        // ISS-042: a server that refused for credentials never registered, so
        // the loop above cannot see it — yet it is exactly the live-but-down
        // row the panel exists to show (declared, transport known, zero tools,
        // not up). `auth-required` names WHY the human can fix it, riding the
        // panel's undeclared-started sweep (McpPanel renders unknown keys' rows
        // through the same `not up` path), while the notice carries the fix.
        // Placed AFTER the started rows so the map's key order keeps
        // "came up first", and the empty case leaves the map byte-identical
        // to every pre-ISS-042 pin.
        foreach ($this->authRequired as $name => $row) {
            $rows[$name] = [
                'transport' => $row['transport'] ?? 'http',
                'up' => false,
                'tools' => 0,
                'auth-required' => $row['status'],
            ];
        }

        return $rows;
    }

    /**
     * Start a single server, and NEVER let one entry's failure reach the loop
     * that is starting the others.
     *
     * ⚠️ THIS GUARD PROMISED SOMETHING IT DID NOT DELIVER, BY THREE SEPARATE
     * ROUTES, AND ALL THREE WERE MEASURED.
     * WHAT THIS SAID: "A single unreachable/misbehaving server must not abort
     * loading the rest. An unknown type is a config error and is thrown above,
     * before we get here." Both sentences were wrong in effect.
     * WHAT IS TRUE NOW: the `match` is INSIDE the guard and the guard catches
     * `\Throwable`. The three routes, each measured at this tree (PHP 8.3.6,
     * Linux 6.8) by driving `startServers()` over a two-server `.mcp.json` with
     * the offender FIRST and a well-formed server second:
     *
     *   1. `{"tools":[{"name":5}]}` from a `stdio` or `http` peer raised a
     *      `TypeError` out of `McpTool::fromArray()`. Not a `RuntimeException`,
     *      so it escaped: "tools visible: 0". Closed at source too, by
     *      {@see McpTool::tryFromArray()}.
     *   2. `"type": "sse"` threw `RuntimeException: Unknown MCP server type: sse`
     *      from the `default` arm, which sat OUTSIDE the try. "tools visible: 0".
     *      `sse` was not a typo hazard invented for the test — it is a transport
     *      the MCP specification defines, and at measurement time this port had
     *      not implemented it, so the first `.mcp.json` carrying one silently
     *      disabled every OTHER server in the file. (MCP-4 closed the transport
     *      gap: `sse` is now a built arm. The hazard this route measured — an
     *      unknown type escaping the guard — is what the `match`-inside-try
     *      restructure fixed, and the isolation pin keeps an un-built name,
     *      `websocket`, playing the offender role the history names `sse` for.)
     *   3. Anything else a constructor or a `start()` can raise that is not a
     *      `RuntimeException` — an `\Error` from a third party's output, a
     *      `JsonException`, a `ValueError` off a closed pipe.
     *
     * ⚠️ THE ORDER-DEPENDENCE IS WHY THIS READS AS INTERMITTENT. `startServers()`
     * iterates the config map, so servers listed BEFORE the offender had already
     * started and stayed started. The same broken `.mcp.json` therefore lost
     * everything, something, or nothing depending purely on key order.
     *
     * ⚠️ TWO CATCHES, NOT ONE, AND FLATTENING THEM INTO ONE WAS THIS FIX'S FIRST
     * CUT AND ITS FIRST MISTAKE. The original code distinguished the two classes
     * by WHERE the throw came from, and the distinction is principled:
     *
     *   CONFIG ERROR (the `match`): the file is wrong and only a human can fix
     *       it. Reported. `Bootstrap::mcpClient()` catches the report and writes
     *       it to `error_log()` AND the transcript — the one site in that class
     *       that uses both channels — then carries on with fewer tools.
     *   RUNTIME FAILURE (`start()`): the binary is missing, the host is down,
     *       the handshake timed out. Routine, expected, and SKIPPED SILENTLY, as
     *       it always has been.
     *
     * Collapsing both into one aggregate report was green across the MCP suites
     * and red across four rows that pin those two contracts. What was actually
     * wrong was never the reporting — it was that reporting ABORTED THE LOOP.
     * So both catches stay, both keep their old meaning, and the only change is
     * that the config-error report is deferred to {@see startServers()} until
     * every entry has been attempted. The runtime catch also widens from
     * `\RuntimeException` to `\Throwable`, which is route 3.
     *
     * E708 — before anything is constructed, the entry is READ: an
     * `enabled: false` declines to start and is collected for the report, and
     * a foreign `type` name is translated through
     * {@see McpForeignTranslate::TYPE_ALIASES}; the entry itself is
     * canonicalised by {@see McpForeignTranslate::normalizeEntry()} (E710
     * moved both into the shared table the importer calls too). The
     * non-string `type` deliberately rides into {@see buildServer()}'s typed
     * parameter UNtranslated rather than being special-cased here: the `match`
     * raises its TypeError inside the existing guard, where it joins the
     * per-entry report like every other unbuildable shape.
     *
     * @return string|null a description of a CONFIG error, to be reported after
     *         every entry has been attempted; null for a clean start and for a
     *         runtime failure alike
     */
    private function startServer(string $name, array $config, string $tierPath = ''): ?string
    {
        // MCP-7: shadow-safe record point — startServers() only ever calls
        // this for the tier that declared the name (MCP-3), so the entry the
        // lazy-shape decision reads is the entry the launch honours.
        $this->entriesByName[$name] = $config;
        $type = $config['type'] ?? 'stdio';
        if (is_string($type)) {
            $type = McpForeignTranslate::TYPE_ALIASES[$type] ?? $type;
        }

        try {
            $entry = McpForeignTranslate::normalizeEntry($config);
            if ($entry === null) {
                $this->disabledServers[] = $name;

                return null;
            }
            // Before the admission check, so a denied entry is neither
            // started nor recorded as trusted: the operator said no to it.
            if (LibraryMcpRouter::serverDenied($name, $this->denyPatterns)) {
                $this->deniedServers[] = $name;

                return null;
            }
            if ($this->admit !== null && ($this->admit)($name, $type, $entry, $tierPath) !== true) {
                $this->refusedServers[] = $name;

                return null;
            }
            $server = $this->buildServer($name, $type, $entry, $tierPath);
        } catch (\Throwable $e) {
            $this->startupStates[$name] = 'failed';

            return sprintf('%s (%s)', $name, $e->getMessage());
        }

        $this->launch($name, $server, $entry);

        return null;
    }

    /**
     * Start one server's handshake as a Fiber and run it to its first wait.
     *
     * The stdio handshake suspends on the library's wait beat, so this returns
     * with the child spawned and `initialize` written, and {@see tick()} owns
     * the rest. Transports with no beat run to completion on this first resume,
     * which is the old synchronous behaviour for them.
     *
     * @param array<string, mixed> $entry the normalised entry, for its startTimeout
     */
    private function launch(string $name, McpServer|\SugarCraft\McpClient\McpServer $server, array $entry): void
    {
        $this->startupStates[$name] = 'starting';
        $this->launchOrder[] = $name;

        $timeout = is_numeric($entry['startTimeout'] ?? null) && (float) $entry['startTimeout'] > 0.0
            ? (float) $entry['startTimeout']
            : \SugarCraft\McpClient\StdioMcpServer::DEFAULT_START_TIMEOUT_SECONDS;

        $fiber = new \Fiber(static function () use ($server): void {
            if ($server instanceof \SugarCraft\Code\MCP\StdioMcpServer) {
                $server->start(static fn (): mixed => \Fiber::suspend());
            } else {
                $server->start();
            }
        });

        $this->startups[$name] = [
            'fiber' => $fiber,
            'server' => $server,
            // A small grace past the budget: the library computes its own
            // deadline a moment after this one, and must still see it passed.
            'deadline' => microtime(true) + $timeout + 0.05,
        ];

        $this->advanceStartup($name);
    }

    private function recordStrippedSecretEnv(string $name, McpServer|\SugarCraft\McpClient\McpServer $server): void
    {
        if ($server instanceof StdioMcpServer && $server->strippedSecretEnv() !== []) {
            $this->strippedSecretEnv[$name] = $server->strippedSecretEnv();
        }
    }

    /**
     * The bearer seam handed to the HTTP-family transports (P3-7 S5): each
     * transport calls it per request with its own URL. The lazy store
     * resolution stays HERE — E695's posture is preserved byte-for-byte
     * (stdio/git-only configs never touch the auth file), and the library
     * keeps knowing nothing about where a bearer token comes from. Tests
     * pass an explicit store backed by a temp path for hermeticity.
     */
    private function bearerResolver(): \Closure
    {
        return function (string $url): ?\SugarCraft\McpClient\AuthEntry {
            return ($this->authStore ?? McpAuthStore::new())->oauth()->validAuthFor($url);
        };
    }

    /**
     * lib-tool → product-tool conversion for the merged roster (P3-7 S5):
     * the moved HTTP-family transports hand back library rows, while the
     * stdio facade, git, and claude-mcp servers return product rows. One
     * list must reach callers with one shape — the same 5-field fold the
     * {@see StdioMcpServer} facade has always applied to its transport.
     *
     * @param array<int, object> $tools
     * @return array<McpTool>
     */
    private function productTools(array $tools): array
    {
        return array_map(
            static fn (object $tool): McpTool => $tool instanceof \SugarCraft\McpClient\McpTool
                ? new McpTool(
                    $tool->name,
                    $tool->description,
                    $tool->inputSchema,
                    $tool->serverName,
                    // Roadmap 5.11-1 parity: annotations ride through, or a
                    // server's readOnlyHint would never reach the gate.
                    $tool->annotations,
                )
                : $tool,
            $tools,
        );
    }

    /**
     * Construct the {@see McpServer} one `.mcp.json` entry asks for.
     *
     * Split out of {@see startServer()} so that the `default` arm's throw is
     * inside that method's guard rather than beside it — see route 2 there.
     *
     * @param array<string, mixed> $config
     * @param string $tierPath the file this entry was read from ('' when the
     *        launch carries no tier provenance); the `stdio` arm resolves it
     *        into a spawn directory through {@see stdioSpawnCwd()} — C-MCP-1,
     *        so a server never silently runs with the checkout it was launched
     *        from as its view of "here"
     */
    private function buildServer(string $name, string $type, array $config, string $tierPath = ''): McpServer|\SugarCraft\McpClient\McpServer
    {
        return match ($type) {
            // `startTimeout` (seconds) is OPTIONAL and per-server: a locally
            // installed binary answers the handshake in milliseconds, while a
            // cold `npx -y @modelcontextprotocol/server-…` first has to fetch a
            // package tree. Only a positive number is honoured — anything else
            // (a string, 0, a negative) falls back to
            // {@see StdioMcpServer::DEFAULT_START_TIMEOUT_SECONDS}, because a
            // hand-edited config must not be able to turn the bound OFF by
            // accident. It bounds the HANDSHAKE only.
            //
            // `toolTimeout` (seconds, item 0.5, decision D2, bounded-by-
            // default per cl-4 FIX-C) is the per-`tools/call` bound. Unset
            // takes {@see StdioMcpServer::DEFAULT_TOOL_TIMEOUT_SECONDS} — a
            // hung third-party server must cost one call, never the session;
            // slow real work (a build, a crawl) raises the number per entry.
            // Only a positive finite number overrides it — a string, 0 or a
            // negative falls back to the default rather than inventing a
            // zero bound, the same policy `startTimeout` enforces.
            //
            // `cwd` (C-MCP-1) picks where the child starts: an absolute
            // existing directory on the entry wins, otherwise the approving
            // tier decides — never the launch position of the parent. See
            // {@see self::stdioSpawnCwd()} for the rules and the reason.
            'stdio' => new StdioMcpServer(
                name: $name,
                command: $config['command'] ?? '',
                args: $config['args'] ?? [],
                env: $this->resolveEnv($config['env'] ?? []),
                startTimeoutSeconds: is_numeric($config['startTimeout'] ?? null)
                    ? (float) $config['startTimeout']
                    : null,
                toolTimeoutSeconds: self::toolTimeout($config['toolTimeout'] ?? null),
                // C-TOOL-4.e: the jail prefix (empty unless the `mcp` scope jails
                // this server and no user-tier opt-out exempted it) — read here so
                // the Keys census and the factory agree on the spelled key.
                spawnPrefix: $this->stdioJailPrefix($name, $tierPath, $config['sandbox'] ?? null, $this->stdioSpawnCwd($config['cwd'] ?? null, $tierPath)),
                // C-MCP-3: declared capabilities + a default answer desk
                // over the spawn root itself; see the two helpers below.
                cwd: $this->stdioSpawnCwd($config['cwd'] ?? null, $tierPath),
                serverCapabilities: self::stdioClientCapabilities(),
                onServerMessage: (new McpServerRequests(
                    $this->stdioSpawnCwd($config['cwd'] ?? null, $tierPath) ?? '',
                ))->handler(),
            ),
            'http' => new HttpMcpServer(
                name: $name,
                url: $config['url'] ?? '',
                headers: $this->resolveEnv($config['headers'] ?? []),
                httpClient: $this->httpClient,
                // E695: the http arm was the ONLY consumer of the auth store;
                // MCP-4's `sse` arm joins it under the same lazy posture —
                // stdio/git-only configs still never touch
                // ~/.local/share/candy-code/mcp-auth.json. Tests pass
                // an explicit store backed by a temp path for hermeticity.
                bearerResolver: $this->bearerResolver(),
                // ISS-042: `toolTimeout` was stdio-only; an http entry naming
                // 300 got the shared client's fixed 30 s and no way to say
                // otherwise. Same resolver, same positive-finite policy —
                // unset or nonsense takes HttpMcpServer's default, which now
                // equals stdio's 120 rather than the old implicit 30.
                toolTimeoutSeconds: self::toolTimeout($config['toolTimeout'] ?? null)
                    ?? HttpMcpServer::DEFAULT_TOOL_TIMEOUT_SECONDS,
                // C-MCP-3.c: the two desk legs. `stream: true` (http only)
                // opens the opt-in inbound GET channel after the handshake —
                // strict true, any other spelling (absent, a string, 1)
                // stays on the buffered POST default, the same positive-only
                // policy as every other bound here. `cwd` names the root the
                // spawn-time desk advertises for `roots/list` — there is no
                // child to spawn, so it is the same override the stdio arm's
                // desk reads: the entry's directory, or the approving tier's.
                eventStream: ($config['stream'] ?? false) === true,
                onServerMessage: (new McpServerRequests(
                    $this->stdioSpawnCwd($config['cwd'] ?? null, $tierPath) ?? ''
                ))->handler(),
            ),
            // MCP-4: the legacy 2024-11-05 HTTP+SSE transport. Same config
            // shape as `http` (`url`, `headers`, `toolTimeout`) — the wire
            // differs, not the entry. {@see SseMcpServer} carries the
            // security law that makes the arm safe: the stream's `endpoint`
            // event names where requests POST, and the server LOCKS that
            // target to the configured URL's origin, refusing cross-origin
            // publishes before the handshake POSTs anything.
            'sse' => new SseMcpServer(
                name: $name,
                url: $config['url'] ?? '',
                headers: $this->resolveEnv($config['headers'] ?? []),
                httpClient: $this->httpClient,
                bearerResolver: $this->bearerResolver(),
                toolTimeoutSeconds: self::toolTimeout($config['toolTimeout'] ?? null)
                    ?? SseMcpServer::DEFAULT_TOOL_TIMEOUT_SECONDS,
                onServerMessage: (new McpServerRequests(
                    $this->stdioSpawnCwd($config['cwd'] ?? null, $tierPath) ?? ''
                ))->handler(),
            ),
            // `timeout` (seconds per git invocation, hooks included) is
            // OPTIONAL — audit R18. GitCommandHandlers::configuredTimeout()
            // honours only a positive number, like `startTimeout` above, so
            // the config can move the bound but never switch it off.
            'git' => new GitMcpServer(
                name: $name,
                handlers: new GitCommandHandlers(
                    cwd: $config['path'] ?? null,
                    timeoutSeconds: GitCommandHandlers::configuredTimeout($config['timeout'] ?? null),
                ),
            ),
            // E699: the gated transport. Deliberately NOT `new ClaudeCodeMcpServer`
            // with args threaded from $config: the ENTRY carries no spawn keys at
            // all — the repository does not name this binary — and the grant is
            // read from the OPERATOR tier (Bootstrap::claudeMcpGrant(), same file
            // and same once-per-process posture as trustedProjectMcp) inside
            // ClaudeCodeMcpServer::fromGrant(), which throws a config error for
            // every gate failure. A refusal lands in mcpClient()'s existing
            // catch: reported on both channels, degraded-not-refused, exactly
            // like an unknown type.
            //
            // THE BOOTSTRAP CITE IS THE WIREING-LAW REMINDER, not prose:
            // Bootstrap::mcpClient()'s TWO-CONTROLS comment states that
            // STARTING a server is itself the execution the trust tiers gate —
            // PreToolUse sees tool calls and never sees proc_open() — so the
            // double opt-in above is the boundary for the spawn, and the
            // PreToolUse chain stays the boundary only for the CALLS.
            'claude-mcp' => ClaudeCodeMcpServer::fromGrant(
                $name,
                $config,
                Bootstrap::claudeMcpGrant(),
            ),
            default => throw new \RuntimeException("Unknown MCP server type: $type"),
        };
    }

    /**
     * Resolve where a `stdio` entry's child process starts (C-MCP-1).
     *
     * Two inputs, one answer. An explicit directory spelled by the entry wins
     * when it is a string, absolute, and an existing directory — anything else
     * about it is a config error raised for that entry alone, joining the same
     * per-entry aggregate as an unknown type. With no explicit spelling, the
     * tier the entry was read from decides:
     *
     * - The USER tier spawns at the home root. `$userConfigPath` is
     *   {@see \SugarCraft\Code\Cli\McpDecision::mcpUserConfigPath()}'s
     *   composition of the ownership-verified home, `/.candy-code/` and the
     *   file name, so walking two directories up reproduces that home
     *   byte-identically without minting a fresh ownership check here — the
     *   gate already passed when the path was built, and checking again would
     *   let two answers (launch-time home, now-time home) exist for one file.
     * - The PROJECT tier spawns at the directory holding its `.mcp.json` —
     *   the canonical root the trust record is keyed to. A server approved
     *   from `repo/sub` therefore runs at `repo`, the location the entry and
     *   the approval both speak of, not wherever the shell happened to stand.
     * - No tier provenance (the empty project path of a legacy construction,
     *   or a client built outside the tier loader) returns null: the
     *   library's inherited spawn, byte-identical to before this method
     *   existed.
     *
     * The trust record fingerprints `cwd` like any other key — adding it to
     * McpTrustPins::UNPINNED_KEYS would be wrong on purpose: moving where a
     * server runs moves what it loads.
     *
     * C-MCP-3 gives the same answer a second consumer: the default
     * {@see McpServerRequests} built next to this resolution answers
     * `roots/list` with exactly this directory, so a server asking "where
     * is the workspace?" hears the root its entry was approved for, never
     * wherever the parent happened to stand. No tier provenance (null)
     * falls back to the process cwd — the pre-roots meaning, kept honest
     * rather than invented.
     */
    private function stdioSpawnCwd(mixed $explicit, string $tierPath): ?string
    {
        if ($explicit !== null) {
            if (!is_string($explicit) || !self::pathIsAbsolute($explicit) || !is_dir($explicit)) {
                throw new \RuntimeException(sprintf(
                    'MCP cwd (stdio, http and sse arms alike) must be an absolute existing '
                    . 'directory, got %s',
                    is_string($explicit) ? '"' . $explicit . '"' : get_debug_type($explicit),
                ));
            }

            return $explicit;
        }

        if ($tierPath === '') {
            return null;
        }

        return $tierPath === $this->userConfigPath
            ? dirname(dirname($tierPath))
            : dirname($tierPath);
    }

    /**
     * The `mcp` sandboxScope jail prefix for one stdio server (C-TOOL-4.e).
     *
     * The door, per the design:
     *
     * - a spelled `"sandbox": false` opts out ONLY when the entry came from
     *   the user settings file — `$tierPath === $this->userConfigPath` with a
     *   known user path. While a jail is active, a project-tier (or
     *   provenance-less) opt-out is IGNORED, recorded for
     *   {@see self::sandboxOptOutNotice()}, and the server jails as scoped:
     *   a checked-out `.mcp.json` must not reach out of the user's jail.
     * - no jail installed (scope not requested, or `bashSandbox: off`) — the
     *   empty prefix, byte-identical to before the jail existed, and nothing
     *   recorded: with no jail in force no opt-out was ignored, and the
     *   drained notice must never claim a jail that is not there.
     * - a jail that cannot start (`$sandboxRefusal` set) and a server still
     *   in scope: THROW, which lands in the startServer config-error
     *   aggregate — the server is not started and the reason is reported.
     *   Failing closed is the whole point: a broken jail never downgrades
     *   the child to unconfined.
     * - otherwise: the backend's argv with the writable root = the trust
     *   root, and the resolved per-server cwd riding `--chdir` — so a
     *   user-tier `$HOME` cwd (C-MCP-1) survives the jail without `$HOME`
     *   becoming writable.
     *
     * @param mixed  $spelled the raw `sandbox` entry value
     * @param string $cwd     the resolved spawn cwd, null for no override
     *
     * @return list<string>
     */
    private function stdioJailPrefix(string $name, string $tierPath, mixed $spelled, ?string $cwd): array
    {
        if ($spelled === false) {
            if ($this->userConfigPath !== '' && $tierPath === $this->userConfigPath) {
                return [];
            }

            if ($this->sandboxJail !== null && !in_array($name, $this->sandboxOptOuts, true)) {
                $this->sandboxOptOuts[] = $name;
            }
        }

        if ($this->sandboxJail === null) {
            return [];
        }

        if ($this->sandboxRefusal !== null) {
            throw new \RuntimeException(Lang::t('sandbox.mcp.not_started', [
                'server' => $name,
                'mode' => $this->sandboxJail->mode(),
                'name' => $this->sandboxJail->name(),
                'reason' => $this->sandboxRefusal,
                'remedy' => $this->sandboxJail->refusalRemedy(),
            ]));
        }

        return array_values($this->sandboxJail->argv($this->sandboxRoot, chdir: $cwd));
    }

    /**
     * The client capabilities a stdio server may ask against (C-MCP-3):
     * `roots` with a fixed list (listChanged false — we never push a
     * `notifications/roots/list_changed`), and `elicitation` as the empty
     * object the spec's shape requires (the flag is the capability; the
     * answer arrives over the request seam, not the declaration).
     *
     * @return array<string, mixed>
     */
    private static function stdioClientCapabilities(): array
    {
        return [
            'roots' => ['listChanged' => false],
            'elicitation' => new \stdClass(),
        ];
    }

    /**
     * Does this path spelling start at a filesystem root? Written as a
     * character walk, not a pattern: the question has exactly three answers
     * on any supported OS — POSIX root, Windows drive (`C:` + separator), or
     * UNC share (leading backslash).
     */
    private static function pathIsAbsolute(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        if ($path[0] === '/' || $path[0] === '\\') {
            return true;
        }

        return strlen($path) > 2
            && $path[1] === ':'
            && ($path[2] === '\\' || $path[2] === '/');
    }

    /**
     * List available tools, restricted to what the current agent preset (if
     * any) is allowed to see per McpRouter::resolveAllowedTools(). With no
     * preset attached, returns nothing unless $unrestricted was explicitly
     * set at construction time.
     *
     * @return array<McpTool>
     */
    public function listTools(): array
    {
        // E677: mount the idle pump at the dispatch caller. Before any
        // exchange entered through this class begins, every started stdio
        // child gets the bounded between-turns drain its pump documented
        // ({@see pumpStderr()}) — so the servers NOT being called this
        // exchange stop sitting on unread fd 2 while another one is talked
        // to. readResponse() drains only the server in flight; between turns
        // there is no reader at all, and that gap is what this line closes.
        $this->pumpStderr();

        if ($this->agentPreset !== null) {
            return $this->router()->resolveAllowedTools($this->agentPreset);
        }

        if (!$this->unrestricted) {
            return [];
        }

        $tools = [];

        foreach ($this->servers as $name => $server) {
            if (LibraryMcpRouter::serverDenied($name, $this->denyPatterns)) {
                continue;
            }

            $tools = array_merge($tools, $this->productTools($server->listTools()));
        }

        return $tools;
    }

    /**
     * Call a tool on a specific server. Rejected when the current agent
     * preset's `mcpServers` allowlist does not cover $serverName, so a caller
     * cannot bypass listTools() filtering by naming a denied server directly.
     * With no preset attached, rejected unconditionally unless $unrestricted
     * was explicitly set at construction time.
     *
     * @param (\Closure(): void)|null $onWait the caller's wait beat (item 0.4-b)
     * @param McpServerRequests|null $serverRequests per-call server-request
     *        answers (C-MCP-3): pass a set to answer this call's
     *        `elicitation/create` with a real approver (or route its
     *        `notifications/progress` to a live sink) instead of the
     *        build-time defaults. Only transports implementing
     *        {@see AnswersServerRequests} can interleave answers with a
     *        call's reply — on any other transport the parameter is inert
     *        and the plain call proceeds. Hold-discipline (plan §6): while
     *        an answer handler runs, the exchange lock is held, so later
     *        calls to THAT server queue behind it — an elicitation waiting
     *        on a human parks that server's queue, not the session.
     */
    public function callTool(string $serverName, string $toolName, array $args, ?\Closure $onWait = null, ?McpServerRequests $serverRequests = null): array
    {
        $server = $this->servers[$serverName] ?? null;

        if ($server === null) {
            throw new \RuntimeException("Unknown MCP server: $serverName");
        }

        if (isset($this->sessionDisabled[$serverName])) {
            throw new \RuntimeException(self::sessionRefusalMessage($serverName));
        }

        if (!$this->isServerAllowed($serverName)) {
            throw new \RuntimeException("MCP server not allowed for this agent: $serverName");
        }

        // E677: see listTools() — pump idle children before entering an
        // exchange, so a flooding child on ANOTHER server is drained here and
        // this server's own between-turns bytes are already absorbed.
        $this->pumpStderr();

        // The wait beat (item 0.4-b) reaches the stdio transport only: it is
        // the one whose call can legitimately outlast the other transports.
        // `http` carries its own per-call ceiling (ISS-042: the entry's
        // `toolTimeout`, default 120 s like stdio — no longer the shared
        // client's fixed 30 s), and `claude-mcp` speaks through its own client.
        // C-MCP-3: with a per-call answer set attached, the call rides the
        // interleaving seam so an `elicitation/create` mid-call can reach the
        // caller's approver instead of the build-time cancel default.
        if ($serverRequests !== null && $server instanceof AnswersServerRequests) {
            return $server->callToolAnsweringRequests($toolName, $args, $onWait, $serverRequests);
        }

        return $server instanceof StdioMcpServer && $onWait !== null
            ? $server->callTool($toolName, $args, $onWait)
            : $server->callTool($toolName, $args);
    }

    /**
     * Whether $serverName is reachable under the current routing mode: via
     * the active agent preset's allowlist (and any deny patterns), or via the
     * explicit $unrestricted escape hatch when no preset is attached.
     *
     * C-MCP-4.b: a session refusal ({@see disableForSession()}) answers false
     * ahead of both arms — it is a refusal ADDED to whatever the launch
     * routing decided, never a rescue from it.
     */
    private function isServerAllowed(string $serverName): bool
    {
        if (isset($this->sessionDisabled[$serverName])) {
            return false;
        }

        if ($this->agentPreset !== null) {
            return in_array($serverName, $this->router()->resolveAllowedServers($this->agentPreset), true);
        }

        return $this->unrestricted && !LibraryMcpRouter::serverDenied($serverName, $this->denyPatterns);
    }

    /**
     * Call a tool by name across all servers the current agent preset is
     * allowed to see (first match). Tools belonging to servers outside the
     * preset's allowlist are invisible here, not merely unlisted.
     */
    public function callToolByName(string $toolName, array $args): array
    {
        foreach ($this->listTools() as $tool) {
            if ($tool->name !== $toolName) {
                continue;
            }

            // C-MCP-4.b: the unrestricted arm's roster is NOT filtered by the
            // session set (cache law — the roster stands, the CALL is refused),
            // so this direct-to-transport route needs the same refusal the
            // named ladder carries; without it the toggle would leak by name.
            if (isset($this->sessionDisabled[$tool->serverName])) {
                throw new \RuntimeException(self::sessionRefusalMessage($tool->serverName));
            }

            $server = $this->servers[$tool->serverName] ?? null;
            if ($server !== null) {
                return $server->callTool($toolName, $args);
            }
        }

        throw new \RuntimeException("Tool not found: $toolName");
    }

    /**
     * MCP-1 wire half: every allowed provider server's CURRENT resource
     * roster, keyed by server name (resources are addressed by URI, so the
     * server that owns one must travel with it — unlike the flat tool merge).
     *
     * GATE PARITY with {@see listTools()}: the per-server filter is
     * {@see isServerAllowed()} — the very predicate callTool enforces — so a
     * deny pattern or a preset allowlist hides a server's resources exactly
     * as surely as it hides its tools, and with no preset attached nothing
     * is listed unless $unrestricted was explicitly set (fail-closed). The
     * E677 idle pump mounts here too, at the dispatch caller.
     *
     * Servers that do not implement {@see McpResourceProvider} are skipped,
     * not refused — capability absence is ordinary (a git-MCP server has no
     * resources), and naming one directly on read is the loud path.
     *
     * @return array<string, list<array<mixed>>> raw rows per provider server
     */
    public function listResources(): array
    {
        $this->pumpStderr(); // E677, see listTools()

        $resources = [];

        foreach ($this->servers as $name => $server) {
            if (!$this->isServerAllowed($name)) {
                continue;
            }

            if (!$server instanceof McpResourceProvider) {
                continue;
            }

            $resources[$name] = $server->listResources();
        }

        return $resources;
    }

    /**
     * Read one resource from one server. Mirrors callTool's refusal ladder
     * exactly — unknown server, server outside the current gates (a caller
     * cannot bypass listResources() by naming a denied server directly), and
     * then the capability question — before any exchange is entered.
     *
     * @return array<mixed> the raw `result` — untrusted server bytes; framing
     *         for the transcript is the surface's PromptFence job (W3), not
     *         this transport's
     */
    public function readResource(string $serverName, string $uri): array
    {
        $server = $this->servers[$serverName] ?? null;

        if ($server === null) {
            throw new \RuntimeException("Unknown MCP server: $serverName");
        }

        if (isset($this->sessionDisabled[$serverName])) {
            throw new \RuntimeException(self::sessionRefusalMessage($serverName));
        }

        if (!$this->isServerAllowed($serverName)) {
            throw new \RuntimeException("MCP server not allowed for this agent: $serverName");
        }

        if (!$server instanceof McpResourceProvider) {
            throw new \RuntimeException("MCP server does not provide resources: $serverName");
        }

        $this->pumpStderr(); // E677, see listTools()

        return $server->readResource($uri);
    }

    /**
     * MCP-2 wire half: every allowed provider server's CURRENT prompt
     * roster, keyed by server name. Gate parity exactly as documented on
     * {@see listResources()} — same predicate, same skip rules, same
     * fail-closed posture, E677 pump at the dispatch caller.
     *
     * The roster is DATA here: materializing a prompt into a slash command
     * or a Chat turn is the surface lane's decision, never this one's.
     *
     * @return array<string, list<array<mixed>>> raw rows per provider server
     */
    public function listPrompts(): array
    {
        $this->pumpStderr(); // E677, see listTools()

        $prompts = [];

        foreach ($this->servers as $name => $server) {
            if (!$this->isServerAllowed($name)) {
                continue;
            }

            if (!$server instanceof McpPromptProvider) {
                continue;
            }

            $prompts[$name] = $server->listPrompts();
        }

        return $prompts;
    }

    /**
     * Fetch one prompt from one server, call shape only. Mirrors
     * {@see readResource()}'s refusal ladder verbatim — unknown server,
     * server outside the current gates, then the capability question —
     * before any exchange is entered.
     *
     * @param array<string,mixed> $arguments
     * @return array<mixed> the raw `result` — untrusted server bytes, the
     *         surface fences them (PromptFence), this method does not
     */
    public function prompt(string $serverName, string $name, array $arguments = []): array
    {
        $server = $this->servers[$serverName] ?? null;

        if ($server === null) {
            throw new \RuntimeException("Unknown MCP server: $serverName");
        }

        if (isset($this->sessionDisabled[$serverName])) {
            throw new \RuntimeException(self::sessionRefusalMessage($serverName));
        }

        if (!$this->isServerAllowed($serverName)) {
            throw new \RuntimeException("MCP server not allowed for this agent: $serverName");
        }

        if (!$server instanceof McpPromptProvider) {
            throw new \RuntimeException("MCP server does not provide prompts: $serverName");
        }

        $this->pumpStderr(); // E677, see listTools()

        return $server->prompt($name, $arguments);
    }

    /**
     * BC forwarder for the pre-rename accessor name.
     *
     * @deprecated The `get`-prefixed form breaks the house bare-accessor
     *     convention; kept only as a BC forwarder. Use
     *     {@see self::prompt()} instead. REMOVED-IN: 2.0.0.
     */
    public function getPrompt(string $serverName, string $name, array $arguments = []): array { return $this->prompt($serverName, $name, $arguments); }

    /**
     * The launch-time surface pass: bounded resource ROWS and prompt ROWS for
     * every allowed provider server, gathered once and remembered (the
     * {@see $surfaceRosters} contract — display and materialization only,
     * never enforcement). Each server is asked under the same
     * {@see isServerAllowed()} predicate the strict {@see listResources()} and
     * {@see listPrompts()} apply, and each server's refusal — no capability,
     * dead pipe, outlived bound — costs only that server's entry: a roster
     * that erased every other server because one answered -32601 would make
     * the whole feature hostage to the least compliant config.
     *
     * Idempotent: the first caller pays the exchanges, every later reader
     * gets the same snapshot, and a process that never surfaces (a one-shot
     * tool call) never pays at all.
     */
    public function primeSurfaceRosters(): void
    {
        if ($this->surfaceRosters !== null) {
            return;
        }
        $this->pumpStderr(); // E677, see listTools()

        $roster = [];
        foreach ($this->servers as $name => $server) {
            if (!$this->isServerAllowed($name)) {
                continue;
            }

            $entry = ['resources' => null, 'prompts' => null];
            if ($server instanceof McpResourceProvider) {
                try {
                    // C-MCP-2.b: the bounded ROWS, not a size — the panel's
                    // count and the `mcp.resources` wire rows both derive from
                    // this one snapshot; neither pays a second exchange.
                    $entry['resources'] = \array_slice($server->listResources(), 0, self::SURFACE_RESOURCE_ROWS_KEPT);
                } catch (\Throwable) {
                    // Refused or unreachable: the entry keeps no rows at all.
                }
            }
            if ($server instanceof McpPromptProvider) {
                try {
                    $entry['prompts'] = $server->listPrompts();
                } catch (\Throwable) {
                    // Same per-server isolation for the rows.
                }
            }
            $roster[$name] = $entry;
        }
        $this->surfaceRosters = $roster;
    }

    /**
     * The launch-frozen prompt rows the surface layer materializes into
     * commands ({@see \SugarCraft\Code\Commands\McpPromptCommands}). Data,
     * not enforcement — the strict per-call {@see listPrompts()} round trip
     * remains the live answer and keeps its throw-on-refusal gates.
     *
     * @return array<string, list<array<mixed>>> per server that answered
     */
    public function promptsRoster(): array
    {
        $this->primeSurfaceRosters();

        $rows = [];
        foreach ($this->surfaceRosters ?? [] as $name => $entry) {
            if ($entry['prompts'] !== null) {
                $rows[$name] = $entry['prompts'];
            }
        }

        return $rows;
    }

    /**
     * The launch-frozen resource rows the `mcp.resources` wire method answers
     * ({@see \SugarCraft\Code\Protocol\Methods\McpMethods}) — the same one
     * bounded snapshot the panel counts, per allowed provider server that
     * answered. Data, not enforcement, exactly as {@see promptsRoster()}:
     * the strict per-call {@see listResources()} remains the live gate.
     *
     * @return array<string, list<array<mixed>>> per server that answered
     */
    public function resourcesRoster(): array
    {
        $this->primeSurfaceRosters();

        $rows = [];
        foreach ($this->surfaceRosters ?? [] as $name => $entry) {
            if ($entry['resources'] !== null) {
                $rows[$name] = $entry['resources'];
            }
        }

        return $rows;
    }

    /**
     * Build an McpRouter over this client's currently-started servers,
     * forwarding the configured global deny patterns alongside the servers
     * so both halves of McpRouter's enforcement (allowlist + deny patterns)
     * are actually wired through, not just the allowlist.
     *
     * C-MCP-4.b: session refusals ({@see disableForSession()}) are stripped
     * from the server map BEFORE construction, never appended to $denyPatterns
     * — the settings map is fnmatch glob vocabulary, and a session toggle is
     * an exact name that must not gain wildcard reach by riding it. The
     * unrestricted arm consults {@see isServerAllowed()} directly, which
     * refuses the same set; both halves of the predicate see one truth.
     */
    private function router(): McpRouter
    {
        $routable = $this->sessionDisabled === []
            ? $this->servers
            : array_filter($this->servers, fn(string $name): bool => !isset($this->sessionDisabled[$name]), ARRAY_FILTER_USE_KEY);

        return new McpRouter($routable, $this->denyPatterns);
    }

    /**
     * Read the config whose PATHS this method never judged.
     *
     * Containment and trust are decided at the grant site, {@see
     * \SugarCraft\Code\Cli\Bootstrap::mcpConfigDecision()}, which is what put
     * `$configPath` (and since MCP-3 `$userConfigPath`) into this client; an
     * entry that lost its verdict arrives as an EMPTY path, and this method
     * re-reads rather than re-adjudicates. That is {@see
     * \SugarCraft\Core\Util\PathJail}'s house rule stated where the
     * window lives (E40(a)): between the grant's `is_file()` + `within()` and
     * this `file_get_contents()` the bytes under the granted path can change,
     * and nothing here narrows the window, because a co-resident writer that
     * could swap the file after the grant could have written it before it. The
     * residual is a config that names servers nobody approved between two
     * stats — answered by the trust gate upstream, not by a second containment
     * here. The hard-link limit of that grant is qualified at {@see
     * \SugarCraft\Core\Util\PathJail}'s threat-model paragraph.
     *
     * E41 (c) — WHAT SAID: an existing-but-broken config used to answer `[]`
     * three different ways (unreadable, unparseable, wrong shape) and the launch
     * proceeded as if the project had declared nothing. TRUE NOW: only an absent
     * file is "nothing declared"; each of the three broken shapes throws a
     * RuntimeException naming the path, in the SAME wording
     * {@see \SugarCraft\Code\Cli\Bootstrap::mcpServerInventory()} reports for
     * the identical file, so `crush mcp` and the launch can never disagree about
     * whether a config is usable. WHY IT EARNS ITS PLACE: at the launch the throw
     * lands in mcpClient()'s existing catch, which puts the reason on stderr and
     * in the transcript — the alternative was users debugging a silently absent
     * toolset; the inventory arm already refused to stay silent about these
     * three.
     *
     * MCP-3: the E41(c) law now applies PER FILE, and a broken user file throws
     * for the same reason a broken project file always did — naming ITSELF.
     * The project tier is read first and precedence (project wins a shared
     * name) is applied by the walk in {@see startServers()}, not here; this
     * method only reads, in order.
     *
     * @return list<array{path: string, servers: array<array-key, mixed>}>
     */
    private function loadConfig(): array
    {
        $tiers = [];

        // ONE read site for both tiers: the census row for this file counts
        // call SITES, and looping the two paths through the body below keeps
        // the file at exactly one, instead of cloning the (deliberately
        // un-hashed, deliberately instrumented) read.
        foreach ([$this->configPath, $this->userConfigPath] as $tierPath) {
            if ($tierPath === '' || !file_exists($tierPath)) {
                continue;
            }

            $content = @file_get_contents($tierPath);
            if (!is_string($content)) {
                throw new \RuntimeException($tierPath . ' could not be read');
            }

            try {
                $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \RuntimeException(
                    $tierPath . ' is not valid JSON (' . $e->getMessage() . ')',
                    0,
                    $e,
                );
            }

            if (!is_array($data) || !is_array($data['mcpServers'] ?? null)) {
                throw new \RuntimeException($tierPath . ' has no "mcpServers" object');
            }

            $tiers[] = ['path' => $tierPath, 'servers' => $data['mcpServers']];
        }

        return $tiers;
    }

    /**
     * A bounded entry's `toolTimeout` as written, or null for "nothing
     * usable": only a positive, finite JSON number is honoured. Both bounded
     * transports read it (stdio since cl-4, http since ISS-042), and null
     * resolves to each server's own DEFAULT_TOOL_TIMEOUT_SECONDS in its
     * constructor (see buildServer()). The parser reports what the config
     * SAYS; the ceiling policy lives on the servers, one place each.
     */
    public static function toolTimeout(mixed $raw): ?float
    {
        if (!is_int($raw) && !is_float($raw)) {
            return null;
        }

        $seconds = (float) $raw;

        return is_finite($seconds) && $seconds > 0.0 ? $seconds : null;
    }

    /**
     * `${VAR}` and `${VAR:-default}` expansion inside config values.
     *
     * (ISS-093(e)) SUBSTRING occurrences, not only whole-value ones: a URL
     * like `https://$HOST/mcp` is a legitimate config that used to reach the
     * wire with the `${HOST}` braces still in it, because the old form was
     * anchored `^…$` and never even considered a value that merely CONTAINS a
     * reference. A value with no reference passes through byte-identical —
     * including the prose kinds (`$5`, `100${}`) the looser old name
     * characters used to gamble with. NAMES are the shell alphabet
     * (`[A-Za-z_][A-Za-z0-9_]*`) since this rewrite: `${BAD NAME}` cannot be
     * a real variable, so it stays literal instead of expanding to nothing.
     * The value side keeps the old `?:` exactly — an env var set to `0` is
     * falsy and falls to the default, which is what every pin here (and the
     * documented fallback semantics) has always asserted. A PCRE failure on
     * pathological bytes leaves the ORIGINAL value, the honest
     * no-worse-than-before answer this method's whole contract is built on.
     *
     * @param array<string, string> $env
     * @return array<string, string>
     */
    private function resolveEnv(array $env): array
    {
        $resolved = [];

        foreach ($env as $key => $value) {
            if (is_string($value)) {
                $interpolated = preg_replace_callback(
                    '/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}]*))?\}/',
                    static fn (array $m): string => (string) (getenv($m[1]) ?: ($m[2] ?? '')),
                    $value,
                );
                $value = is_string($interpolated) ? $interpolated : $value;
            }

            $resolved[$key] = $value;
        }

        return $resolved;
    }
}

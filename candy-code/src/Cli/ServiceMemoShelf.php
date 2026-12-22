<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Bundles\Bundle;
use SugarCraft\Code\LSP\LspClient;
use SugarCraft\Code\MCP\McpClient;
use SugarCraft\Code\MCP\McpToolShape;
use SugarCraft\Code\Tools\ReadLedger;
use SugarCraft\Code\Tools\Sandbox\EgressProxyProcess;

/**
 * The service-memo shelf: the fifteen launch-scoped memo stores of
 * v4 S1b family B (D22 step L2, plan :250) — MCP clients, tool shapes and
 * launch digests, LSP clients, read ledgers, shell registries and their
 * shutdown-registration flags, the egress-proxy shelf fields, the bundles
 * cache, and the applied-keybindings digest.
 *
 * The shape is the one family A adjudicated at L1 ({@see LaunchOverrides}):
 * a final mutable holder with private, deliberately NOT-static properties,
 * reached from ONE accessor on {@see LaunchContext} behind ONE static slot,
 * with the doors keeping their names while the folds live here.
 * ToolBuildContext was rejected there for the same reason it is rejected
 * here — these stores are in-place registrars with ??= identity semantics,
 * not clone-at-write values; WorkspaceContext's keyring was rejected for
 * the same reason: family B is closed and named, fifteen slots, not a map.
 *
 * WHY THE SINGLE SLOT IS THE FORK-SAFETY CONTRACT, and not an accident.
 * Workers are forked from the parent AFTER it has populated these buckets
 * (that population is the whole reason the stores were process-global): a
 * `pcntl_fork()`ed child inherits this object's memory exactly as it
 * inherited the flat statics before the move — copy-on-write means the
 * child sees the parent's populated state at the fork instant, and the
 * child's later writes (its own pid-keyed bucket entries) stay child-local
 * and never reach the parent, which is byte-for-byte the semantics the
 * per-pid bucketing below depends on. An instance handed to SOME call
 * paths only would NOT have that property; every family-B read and write
 * reaches the shelf through the one slot, so the migration is visibility-
 * equivalent to the statics it replaces. The builders that MEMOISE INTO
 * these shelves (Bootstrap::mcpClient(), lspClient(), mcpToolShape(),
 * bundles()) stay pinned by census in Bootstrap and keep calling the same
 * LaunchContext doors — the population-then-fork order is untouched.
 *
 * Per-pid bucketing is preserved verbatim: the objects stored are
 * singletons by ROOT, a forked child inherits the parent's map, which is
 * why every bucket is keyed by getmypid() and every stop seam acts on
 * THIS pid's bucket and no other.
 *
 * Like family A, the mint is once per process and nothing resets between
 * tests: a test that writes through a door still owes a restore of the
 * same name. {@see LaunchContext::installServiceMemos()} is the
 * root-constructor endgame named at L1: once a root installs a fresh shelf
 * before the builders run, every later door lands on it.
 *
 * @see LaunchContext for the door methods and the shutdown seams.
 */
final class ServiceMemoShelf
{
    /**
     * The MCP clients whose servers are running, keyed FIRST by the pid that
     * started them and then by the {@see mcpConfigMemoKey()} of the decision
     * that built them — the `.mcp.json` path, and since MCP-3 the user tier's
     * path joined ahead of it when a user file is live.
     *
     * MEMOIZED BECAUSE STARTING IS A SIDE EFFECT. One launch calls
     * {@see tools()} at least twice — {@see app()} once for the shell's tool
     * list and once more through {@see chat()} -> {@see backend()} — and a
     * Ctrl+P provider switch calls {@see backendFor()} again. Building a fresh
     * client each time would `proc_open()` every configured stdio server once
     * per call, so a session would accumulate duplicate third-party processes
     * for as long as it ran, and {@see stopMcpServers()} would only ever reach
     * the last set.
     *
     * KEYED BY PATH rather than a single slot: `chat($repoA)` followed by
     * `chat($repoB)` in one process is a supported shape (the tests do it), and
     * a single slot would hand repo B repo A's servers. The path is the
     * CANONICAL one — see {@see mcpClient()}, where four spellings of one root
     * used to make four clients and eight server processes.
     *
     * KEYED BY PID FIRST, because a `pcntl_fork()`ed child inherits this whole
     * map along with the rest of the parent's memory while the PROCESSES in it
     * remain the PARENT's. Two failures came out of a single flat map:
     *
     *  - a child exiting through PHP's normal shutdown ran the inherited hook and
     *    stopped the LIVE session's servers;
     *  - a child that started servers of its OWN — which
     *    {@see \SugarCraft\Code\Background\BackgroundSessionRunner::executeTask()}
     *    does, via `chdir()` -> {@see backend()} -> {@see tools()} — had them in
     *    a map the parent's {@see stopMcpServers()} never iterates, so they
     *    outlived the worker with nothing left to stop them.
     *
     * Both are the same bug: ownership was recorded once for the process that
     * happened to register first, not per client. The pid key IS the ownership
     * record, and {@see stopMcpServers()} stops exactly this pid's bucket.
     *
     * A SIDE EFFECT WORTH NAMING: a child that asks for the root its PARENT
     * already has a client for gets a MISS and starts its own servers. That is
     * correct rather than wasteful — the inherited client's pipes and process
     * handles are the parent's, and two processes taking turns reading one pipe is
     * a corrupted protocol stream, not a shared connection.
     *
     * @var array<int, array<string, McpClient>>
     */
    private array $mcpClients = [];

    /**
     * MCP-7: the frozen bridge/dispatch split per launch config, keyed by pid
     * then by the same {@see mcpConfigMemoKey()} the client memo uses — one
     * shape per client, because a shape's dispatched roster must belong to
     * the client whose `callTool()` runs it. NEVER re-derived mid-session:
     * servers or tools that appear after the first read are adopted next
     * session, the E703-α rule for the model-facing roster made structural.
     * Absence is not memoised (no client yet must not freeze the decision),
     * so a shape appears exactly once per key and every later reader gets
     * that same object.
     *
     * @var array<int, array<string, McpToolShape>>
     */
    private array $mcpToolShapes = [];

    /**
     * E703-α: the bytes each memoised client's config file had AT LAUNCH,
     * keyed by pid, then by the FILE path itself — since MCP-3 one entry per
     * tier, for exactly the tiers that launch was trusted to read. (The client
     * memo keys by the composite decision; these compare per file, because a
     * drift verdict is about a file.)
     *
     * WHY A DIGEST AND NOT A RELOAD: the trusted-roots list is read once per
     * process and frozen (see {@see trustedRootsForThisProcess()} and
     * `docs/MCP.md`), and that freeze is the security property, not an
     * inconvenience — reloading config in-session under a still-valid root
     * grant would let prompt-injected edits to `.mcp.json` reach
     * `proc_open()` with no fresh operator decision. So nothing re-applies the
     * change; this only lets the `/mcp` panel SAY the file has moved since the
     * launch that froze it, instead of the operator discovering it by diffing.
     *
     * Stored at the same instant the client is memoised, so "at launch" means
     * the same bytes the memo key was decided on. A read failure at that
     * instant stores NOTHING — the panel's line is then suppressed, which is
     * silence about the drift, never a claim about it.
     *
     * @var array<int, array<string, array{sha256: string, mtime: int}>>
     */
    private array $mcpConfigDigests = [];

    /**
     * Whether this process IMAGE has registered the shutdown hook that stops the
     * servers in {@see self::$mcpClients}.
     *
     * A PLAIN BOOLEAN IS ENOUGH, and it is worth saying why, because it used to be
     * paired with a `$mcpOwnerPid` guard that made the hook a NO-OP in any forked
     * child — which is what left a worker's own servers with nothing to stop them.
     * The hook is inherited across `pcntl_fork()` along with the rest of memory,
     * and {@see stopMcpServers()} acts on `getmypid()`'s bucket of
     * {@see self::$mcpClients} and no other. So the inherited hook does exactly the
     * right thing in a child — stops what the CHILD started, cannot touch the
     * parent's — and the pid discrimination belongs on the map key, where the
     * ownership actually is, not on the registration.
     *
     * @see registerMcpShutdown() for why there is no other seam.
     */
    private bool $mcpShutdownRegistered = false;

    /**
     * The launch's language servers, per process and per root — see
     * {@see lspClient()}. A null entry is a root with none configured (or none
     * that started), memoised so the config is read once.
     *
     * @var array<int, array<string, ?LspClient>>
     */
    private array $lspClients = [];

    /** Whether {@see stopLspServers()} is already registered to run at exit. */
    private bool $lspShutdownRegistered = false;

    /**
     * The launch's read ledgers, per process and per root — see
     * {@see readLedger()}.
     *
     * @var array<int, array<string, ReadLedger>>
     */
    private array $readLedgers = [];

    /** Whether {@see stopBackgroundShells()} is already registered to run at exit. */
    private bool $shellsShutdownRegistered = false;

    /**
     * @var array<int, array<string, BackgroundShellRegistry>>
     */
    private array $shellRegistries = [];

    /**
     * The launch's egress proxy. Null means "not started":
     * while {@see self::$egressProxyResolved} is false it may still be
     * started; after resolution null is the launch's FINAL answer —
     * `bashSandbox` is not `allowlist`, or this host's jail never reads a
     * socket at all (Darwin's Seatbelt backend).
     */
    private ?EgressProxyProcess $egressProxy = null;

    /** Whether the launch has already read `bashSandbox` for egress purposes. */
    private bool $egressProxyResolved = false;

    /** Pid whose {@see self::$egressProxy} start() belongs to (shutdown law). */
    private int $egressProxyPid = 0;

    /** Whether {@see stopEgressProxy()} is already registered to run at exit. */
    private bool $egressShutdownRegistered = false;

    /** @var array<string, list<Bundle>> the memoized scans, keyed by root|pluginPaths */
    private array $bundlesCache = [];

    /**
     * The canonical hash of the keybinding map the LIVE registry holds
     * (plan_comparison TUI-4a) — the applied-state twin of
     * {@see self::$mcpConfigDigests}. Null means "nothing noted", and the
     * first reload after that applies rather than claiming unchanged.
     */
    private ?string $keybindingsAppliedDigest = null;

    /**
     * Whether $memoKey already sits in this pid's client bucket (a memoised
     * NULL counts — presence is array_key_exists, not truthiness).
     */
    public function hasMcpClient(int $pid, string $memoKey): bool
    {
        return array_key_exists($memoKey, $this->mcpClients[$pid] ?? []);
    }

    /**
     * The client bucket's entry for $memoKey, or null.
     */
    public function mcpClientFor(int $pid, string $memoKey): ?McpClient
    {
        return $this->mcpClients[$pid][$memoKey] ?? null;
    }

    /**
     * Memoise the client built for $memoKey at its build instant — the same
     * moment that stores the config digest (MCP-3), so 'at launch' cannot
     * straddle two versions of the file.
     */
    public function rememberMcpClient(int $pid, string $memoKey, ?McpClient $client): void
    {
        $this->mcpClients[$pid][$memoKey] = $client;
    }

    /**
     * Hand back THIS pid's whole client bucket and drop it — the stop
     * seam's half of {@see stopMcpServers()}'s per-pid rule.
     */
    public function takeMcpClientsBucket(int $pid): array
    {
        $bucket = $this->mcpClients[$pid] ?? [];
        unset($this->mcpClients[$pid]);

        return $bucket;
    }

    /**
     * Drop THIS pid's digest bucket. Same bucket, same lifetime as the
     * client map: once this pid owns no client, a launch digest
     * for it describes no live memo, and the panel must not compare against
     * a fact whose subject is gone. A later mcpClient() stores a fresh
     * digest beside a fresh memo.
     */
    public function dropMcpConfigDigestBucket(int $pid): void
    {
        unset($this->mcpConfigDigests[$pid]);
    }

    /**
     * Whether this pid already holds a derived shape for $memoKey.
     */
    public function hasMcpToolShape(int $pid, string $memoKey): bool
    {
        return array_key_exists($memoKey, $this->mcpToolShapes[$pid] ?? []);
    }

    /**
     * The memoised shape for $memoKey, or null.
     */
    public function mcpToolShapeFor(int $pid, string $memoKey): ?McpToolShape
    {
        return $this->mcpToolShapes[$pid][$memoKey] ?? null;
    }

    /**
     * Memoise the derived shape — the MCP-7 cache law: the roster derives
     * once per config memo key and never re-reads mid-session.
     */
    public function rememberMcpToolShape(int $pid, string $memoKey, ?McpToolShape $shape): void
    {
        $this->mcpToolShapes[$pid][$memoKey] = $shape;
    }

    /**
     * The launch's stored digest bytes for $tierPath, or null when this
     * launch stored none for it.
     */
    public function mcpConfigDigestFor(int $pid, string $tierPath): ?array
    {
        return $this->mcpConfigDigests[$pid][$tierPath] ?? null;
    }

    /**
     * Store the digest beside the client memo it was decided on.
     */
    public function rememberMcpConfigDigest(int $pid, string $path, array $digest): void
    {
        $this->mcpConfigDigests[$pid][$path] = $digest;
    }

    /**
     * Whether $root is already resolved in this pid's LSP bucket — a
     * memoised NULL counts (root with none configured).
     */
    public function hasLspClient(int $pid, string $root): bool
    {
        return array_key_exists($root, $this->lspClients[$pid] ?? []);
    }

    /**
     * The memoised client for $root, or null when none started.
     */
    public function lspClientFor(int $pid, string $root): ?LspClient
    {
        return $this->lspClients[$pid][$root] ?? null;
    }

    /**
     * Memoise the outcome for $root — including the null, so the config is
     * read once per process.
     */
    public function rememberLspClient(int $pid, string $root, ?LspClient $client): void
    {
        $this->lspClients[$pid][$root] = $client;
    }

    /**
     * Hand back THIS pid's whole LSP bucket and drop it.
     */
    public function takeLspClientsBucket(int $pid): array
    {
        $bucket = $this->lspClients[$pid] ?? [];
        unset($this->lspClients[$pid]);

        return $bucket;
    }

    /**
     * Hand back THIS pid's whole shell-registry bucket and drop it — the
     * stop seam's half of {@see stopBackgroundShells()}'s per-pid rule.
     */
    public function takeShellRegistriesBucket(int $pid): array
    {
        $registries = $this->shellRegistries[$pid] ?? [];
        unset($this->shellRegistries[$pid]);

        return $registries;
    }

    /**
     * Every shell registry on the shelf, whichever pid it was built under: a
     * forked agent works on the copy it inherited in its parent's bucket.
     *
     * @return list<BackgroundShellRegistry>
     */
    public function shellRegistries(): array
    {
        return \array_merge([], ...\array_map('array_values', \array_values($this->shellRegistries)));
    }

    /**
     * This pid's ONE ledger for $root; $mint runs only on a miss (the
     * ??= semantics live here so the store stays behind the shelf).
     */
    public function readLedgerFor(int $pid, string $root, \Closure $mint): ReadLedger
    {
        return $this->readLedgers[$pid][$root] ??= $mint();
    }

    /**
     * This pid's ONE shell table for $root; $mint runs only on a miss.
     */
    public function backgroundShellRegistryFor(int $pid, string $root, \Closure $mint): BackgroundShellRegistry
    {
        return $this->shellRegistries[$pid][$root] ??= $mint();
    }

    /**
     * Whether the bundle scan for $key already ran this process.
     */
    public function hasBundlesMemo(string $key): bool
    {
        return isset($this->bundlesCache[$key]);
    }

    /**
     * The memoised bundle list for $key.
     */
    public function bundlesMemo(string $key): ?array
    {
        return $this->bundlesCache[$key] ?? null;
    }

    /**
     * Store and return the scan result — `= $bundles` expression semantics.
     */
    public function rememberBundlesMemo(string $key, array $bundles): array
    {
        return $this->bundlesCache[$key] = $bundles;
    }

    /**
     * The digest of the keybinding map the LIVE registry holds, or null
     * when nothing was noted yet.
     */
    public function keybindingsAppliedDigest(): ?string
    {
        return $this->keybindingsAppliedDigest;
    }

    /**
     * Note the applied keybinding map digest (TUI-4a).
     */
    public function rememberKeybindingsAppliedDigest(?string $digest): void
    {
        $this->keybindingsAppliedDigest = $digest;
    }

    /** Whether this process image has armed the MCP shutdown hook. */
    public function mcpShutdownRegistered(): bool
    {
        return $this->mcpShutdownRegistered;
    }

    /** Note the MCP shutdown hook armed (the once-per-image latch). */
    public function markMcpShutdownRegistered(): void
    {
        $this->mcpShutdownRegistered = true;
    }

    /** Whether this process image has armed the LSP shutdown hook. */
    public function lspShutdownRegistered(): bool
    {
        return $this->lspShutdownRegistered;
    }

    /** Note the LSP shutdown hook armed (the once-per-image latch). */
    public function markLspShutdownRegistered(): void
    {
        $this->lspShutdownRegistered = true;
    }

    /** Whether this process image has armed the background-shells shutdown hook. */
    public function shellsShutdownRegistered(): bool
    {
        return $this->shellsShutdownRegistered;
    }

    /** Note the shells shutdown hook armed (the once-per-image latch). */
    public function markShellsShutdownRegistered(): void
    {
        $this->shellsShutdownRegistered = true;
    }

    /** Whether this process image has armed the egress shutdown hook. */
    public function egressShutdownRegistered(): bool
    {
        return $this->egressShutdownRegistered;
    }

    /** Note the egress shutdown hook armed (the once-per-image latch). */
    public function markEgressShutdownRegistered(): void
    {
        $this->egressShutdownRegistered = true;
    }

    /** The egress-proxy shelf read; null means not started. */
    public function egressProxy(): ?EgressProxyProcess
    {
        return $this->egressProxy;
    }

    /** Whether the launch has resolved its egress answer (null-is-final law). */
    public function egressProxyResolved(): bool
    {
        return $this->egressProxyResolved;
    }

    /** Records the launch's FINAL answer when no relay is asked for. */
    public function markEgressProxyResolved(): void
    {
        $this->egressProxyResolved = true;
    }

    /**
     * Park a started proxy on the shelf and note the owning pid — the pair
     * {@see stopEgressProxy()} acts on.
     */
    public function setEgressProxy(EgressProxyProcess $proxy): void
    {
        $this->egressProxy = $proxy;
        $this->egressProxyPid = getmypid() ?: 0;
        // Parking the handle IS the launch's answer — the next read must see
        // this instance (or, after stopEgressProxy(), the resolved-null it
        // leaves behind), never re-consult the config and double-spawn.
        $this->egressProxyResolved = true;
    }

    /**
     * Read and clear the shelf together when THIS pid owns the proxy;
     * null when it does not (a child inheriting the hook sees a foreign
     * pid and leaves the parent's relay running). The door keeps the
     * stop() call so the shutdown behaviour stays at the seam that owns
     * the process semantics.
     */
    public function detachEgressProxyIfOwned(int $pid): ?EgressProxyProcess
    {
        if ($this->egressProxy === null || $this->egressProxyPid !== $pid) {
            return null;
        }

        $proxy = $this->egressProxy;
        $this->egressProxy = null;
        $this->egressProxyPid = 0;

        return $proxy;
    }

    /**
     * TEST SEAM: put the shelf in a chosen state — a stand-in
     * started proxy, or the launch's final "no proxy" answer, or (null +
     * unresolved) the untouched pre-resolution state. Clears the
     * shutdown-registered flag ONLY when handed a proxy to stand in for, so
     * the next starter re-arms its hook against the stand-in.
     */
    public function useEgressProxyForTesting(?EgressProxyProcess $proxy, bool $resolved = true): void
    {
        $this->egressProxy = $proxy;
        $this->egressProxyResolved = $resolved;
        $this->egressProxyPid = $proxy === null ? 0 : (getmypid() ?: 0);

        if ($proxy !== null) {
            $this->egressShutdownRegistered = false;
        }
    }
}

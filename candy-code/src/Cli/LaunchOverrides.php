<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

/**
 * The launch-override shelf: the fourteen per-launch values the CLI flags
 * register before any object is built (D22, plan :250 family A).
 *
 * This is the dedicated home the program's design settled on. Two in-tree
 * precedents were weighed (cited here deliberately, per the wave brief):
 *
 *  - {@see \SugarCraft\Code\Tools\Catalog\ToolBuildContext} — a
 *    final readonly promoted-prop value object. Rejected as the shape for
 *    THIS state because the launch doors are in-place registrars: their
 *    contract is a void setter that folds '' to null once, at the store
 *    method, and every reader re-reads the LIVE value (the config path
 *    seam runs BEFORE the object graph; SandboxFactory consults
 *    restricted()/safeMode() per construction; CarriesAgentLaunchPreset
 *    consults agentPresetOverride() per tool registration). A pure VO
 *    would force clone-at-every-write and a carrier handle everywhere.
 *
 *  - {@see \SugarCraft\Code\Host\WorkspaceContext} — a type-checked
 *    service() / withService() locator. Borrowed from it the single idea
 *    that fits: a dedicated, type-checked object that owns one family of
 *    state and is reached from ONE composition-root accessor, so a reader
 *    cannot accidentally consult the wrong shelf. Its open keyring is
 *    rejected — family A is closed and named, exactly fifteen slots
 *    (fourteen values plus the process-wide registration seam), and the
 *    point of the split is that "family A" is a TYPE now, not a key map.
 *
 * So: a final mutable holder with private, deliberately NOT-static
 * properties. The fold lives here — in the store method the door calls —
 * never in a caller. LaunchContext keeps static door methods of the same
 * names for the whole wave; they are one-line forwards to the instance
 * returned by {@see LaunchContext::launchOverrides()}. That lazy accessor is
 * today's whole topology: the first door that runs mints the process's one
 * holder, under bin/candy-code exactly as under phpunit — no install runs
 * from either yet. {@see LaunchContext::installLaunchOverrides()} is the
 * root-constructor endgame named below: once the root installs a fresh
 * holder before it applies flags, every later door lands on that holder.
 * Either way the mint is once per process — which keeps the existing
 * 'clear what you set'
 * isolation contract byte-for-byte: state persists for the whole
 * process, nothing resets between tests, and a test that flips one of
 * these doors still owes a restore of the same name.
 *
 * Why the props are NOT static (the honest disclosure): the endgame of
 * D22 is constructor injection through the composition roots
 * (Bootstrap::app()/chat()/backendFor(), fed from the root at
 * bin/candy-code:678). Statics cannot be injected; per-instance state on
 * a named holder can. Family A is the shelf small enough to leave
 * process-global storage first, so the wave proves the seam shape before
 * the families that must stay memoised (B/C/D) are dragged along.
 *
 * @see LaunchContext for the door methods and the test-isolation law.
 */
final class LaunchOverrides
{
    /**
     * The config FILE `--config` named, or null meaning "discover". The raw
     * PATH only: reading it never consults Config, so the seam that re-homes
     * the user store runs before Config is ever constructed.
     */
    private ?string $configPathOverride = null;

    /** Whether the file `--config` named was there when it was registered. */
    private bool $configFileSeen = false;

    /** Whether the user was told that it is gone. */
    private bool $configLossTold = false;

    /**
     * The model `--model` named, or null when no flag was passed.
     */
    private ?string $modelOverride = null;

    /**
     * The agent preset `--agent` named, or null when none was
     * requested. Stored RAW (like {@see self::$modelOverride}): the door
     * never validates the name. An unknown preset is refused LOUD at the
     * one place that consumes it — {@see \SugarCraft\Code\Chat}
     * switchPrimaryAgent() — never silently.
     */
    private ?string $agentPresetOverride = null;

    /**
     * Where `bin/candy-code`'s `TuiErrorLog::install()` sent `error_log()`
     * for this TUI run, or null when it left the operator's own destination
     * in place.
     */
    private ?string $tuiErrorLog = null;

    /**
     * The launch verb's branch: new (the default), continue or resume.
     */
    private string $sessionLaunchMode = 'new';

    /**
     * The resume TARGET (`--resume`'s optional value),
     * or null meaning "no explicit target".
     */
    private ?string $sessionLaunchTarget = null;

    /**
     * The session id `--session-id` named, or null when no explicit resume
     * kickoff was requested (D1 RS-DRIVER). Unlike
     * {@see self::$sessionLaunchTarget} this is NEVER looked up as a prefix:
     * the exact id is all the launch needs to know.
     */
    private ?string $sessionLaunchPresetId = null;

    /**
     * Whether the launch runs incognito (C-SES-7.c): the default mode is
     * NonPersistent, the runtime flag is set before any object graph is
     * built, and the badge + refusal row stay honest about it.
     */
    private bool $incognito = false;

    /**
     * Whether the launch runs restricted: the hard floor that
     * refuses auto-mode, bypass-permissions and writes to permission state.
     */
    private bool $restricted = false;

    /**
     * Whether the launch runs in safe mode: a belt that refuses
     * dangerous tools (rm -rf, sudo, curl-piped-to-shell) BEFORE the
     * permission ruleset decides.
     */
    private bool $safeMode = false;

    /**
     * Where the ↑/↓ prompt history lives, when something other than
     * `~/.candy-code/prompt_history.jsonl` — see pinPromptHistoryPath().
     */
    private ?string $promptHistoryPath = null;

    /**
     * The permission mode `--permission-mode` named, or null when none was
     * requested. Stored RAW (like {@see self::$modelOverride}): the door
     * never validates the spelling.
     */
    private ?string $permissionModeOverride = null;

    /**
     * The per-task cost cap `--max-cost` named, as the RAW STRING the flag
     * carried, or null when no cap was requested. The single numeric parse
     * lives at the consumer; no re-parse or re-validation happens here.
     */
    private ?string $maxCostOverride = null;

    /**
     * The tool-loop bound `--max-turns` named, as the RAW STRING the flag
     * carried, or null when no bound was requested. The single numeric parse
     * lives in AgentManager::withToolLoopBudget().
     */
    private ?string $maxTurnsOverride = null;

    /**
     * Registers the config FILE the user named. Plain set: no fold, no
     * validation — the raw path is all the launch needs to know, and
     * reading it never consults Config.
     */
    public function setConfigPath(?string $path): void
    {
        $this->configPathOverride = $path;
        $this->configFileSeen = $path !== null && is_file($path);
        $this->configLossTold = false;
    }

    /**
     * Registers the model `--model` named. Empty string FOLDS to null here —
     * the one place that decides what "no model" means for this shelf — so
     * every reader and the transcript merge see one coherent answer.
     */
    public function setModel(?string $model): void
    {
        $this->modelOverride = ($model === null || $model === '') ? null : $model;
    }

    /**
     * Registers the agent preset `--agent` named. Folds null and '' to
     * null (the no-request answer) and stores any other spelling RAW,
     * unknown included; validating it is the consumer's job.
     */
    public function setAgentPreset(?string $name): void
    {
        $this->agentPresetOverride = ($name === null || $name === '') ? null : $name;
    }

    /**
     * Registers the TUI's error-log destination. Folds null and '' to null
     * (the no-destination answer) and stores any other spelling RAW, an
     * unwritable path included; validating it is the writer's job.
     */
    public function setTuiErrorLog(?string $destination): void
    {
        $this->tuiErrorLog = ($destination === null || $destination === '') ? null : $destination;
    }

    /**
     * Registers the launch verb. Exactly ONE seam decides the branch: the
     * mode and the target are written together so they can never disagree.
     * A resume with no usable target stays 'resume' with a null target —
     * that launch refuses LOUD, still speaking resume-branch prose.
     */
    public function setSessionLaunch(bool $continue, bool $resume = false, ?string $target = null): void
    {
        $this->sessionLaunchMode = $resume ? 'resume' : ($continue ? 'continue' : 'new');
        $this->sessionLaunchTarget = $resume && $target !== null && $target !== '' ? $target : null;
    }

    /**
     * Registers the exact session id `--session-id` named. Plain set: null
     * clears it back to "no explicit kickoff"; no prefix lookup happens
     * here, because there is nothing to look up (D1 RS-DRIVER).
     */
    public function setSessionLaunchPresetId(?string $sessionId): void
    {
        $this->sessionLaunchPresetId = $sessionId;
    }

    /**
     * Registers whether the launch runs incognito (C-SES-7.c). Plain set.
     */
    public function setIncognito(bool $incognito): void
    {
        $this->incognito = $incognito;
    }

    /**
     * Registers whether the launch runs restricted. Plain set.
     */
    public function setRestricted(bool $restricted): void
    {
        $this->restricted = $restricted;
    }

    /**
     * Registers whether the launch runs in safe mode. Plain set.
     */
    public function setSafeMode(bool $safeMode): void
    {
        $this->safeMode = $safeMode;
    }

    /**
     * Registers the prompt-history file the user pinned. Plain set: null
     * clears the pin, no validation — only a PATH is stored.
     */
    public function setPromptHistoryPath(?string $path): void
    {
        $this->promptHistoryPath = $path;
    }

    /**
     * Registers the permission mode `--permission-mode` named. Empty string
     * folds to null (the "mode unset" answer) and any other spelling is
     * stored RAW; invalid names flow to the one consumer, which refuses
     * them LOUD rather than silently falling back to acceptEdits.
     */
    public function setPermissionMode(?string $mode): void
    {
        $this->permissionModeOverride = ($mode === null || $mode === '') ? null : $mode;
    }

    /**
     * Registers the cost cap `--max-cost` named, as the raw string. Empty
     * string folds to null (the "no cap" answer); any other spelling is
     * stored raw — parse errors belong to the consumer that refuses usage
     * tracking, not to this shelf.
     */
    public function setMaxCost(?string $maxCost): void
    {
        $this->maxCostOverride = ($maxCost === null || $maxCost === '') ? null : $maxCost;
    }

    /**
     * Registers the loop bound `--max-turns` named, as the raw string. Empty
     * string folds to null (the "default budget" answer); any other
     * spelling is stored raw.
     */
    public function setMaxTurns(?string $maxTurns): void
    {
        $this->maxTurnsOverride = ($maxTurns === null || $maxTurns === '') ? null : $maxTurns;
    }

    /** The config FILE `--config` named; null means discover. */
    public function configPathOverride(): ?string
    {
        return $this->configPathOverride;
    }

    /** Whether the file `--config` named was there at the start and is not any more. */
    public function configFileIsGone(): bool
    {
        if (!$this->configFileSeen || $this->configPathOverride === null) {
            return false;
        }
        clearstatcache(true, $this->configPathOverride);

        return !file_exists($this->configPathOverride) && !is_link($this->configPathOverride);
    }

    /** True the first time it is asked: the loss of the file is told once. */
    public function tellsConfigLoss(): bool
    {
        [$told, $this->configLossTold] = [$this->configLossTold, true];

        return !$told;
    }

    /** The model `--model` named; null means no flag was passed. */
    public function modelOverride(): ?string
    {
        return $this->modelOverride;
    }

    /** The agent preset `--agent` named; null means none was requested. */
    public function agentPresetOverride(): ?string
    {
        return $this->agentPresetOverride;
    }

    /** Where `TuiErrorLog::install()` sent `error_log()`; null means the operator's own destination stands. */
    public function tuiErrorLog(): ?string
    {
        return $this->tuiErrorLog;
    }

    /** The launch verb's branch: 'new' (the default), 'continue', or 'resume'. */
    public function sessionLaunchMode(): string
    {
        return $this->sessionLaunchMode;
    }

    /** The resume TARGET (`--resume`'s optional value); null means none. */
    public function sessionLaunchTarget(): ?string
    {
        return $this->sessionLaunchTarget;
    }

    /** The exact session id `--session-id` named; null means no explicit kickoff. */
    public function sessionLaunchPresetId(): ?string
    {
        return $this->sessionLaunchPresetId;
    }

    /** Whether the launch runs incognito (C-SES-7.c). */
    public function incognito(): bool
    {
        return $this->incognito;
    }

    /** Whether the launch runs restricted. */
    public function restricted(): bool
    {
        return $this->restricted;
    }

    /** Whether the launch runs in safe mode. */
    public function safeMode(): bool
    {
        return $this->safeMode;
    }

    /** The prompt-history file pinned via pinPromptHistoryPath(); null means the default. */
    public function promptHistoryPath(): ?string
    {
        return $this->promptHistoryPath;
    }

    /** The permission mode `--permission-mode` named; null means no flag was passed. */
    public function permissionModeOverride(): ?string
    {
        return $this->permissionModeOverride;
    }

    /** The cost cap `--max-cost` named as a raw string; null means no cap was requested. */
    public function maxCostOverride(): ?string
    {
        return $this->maxCostOverride;
    }

    /** The loop bound `--max-turns` named as a raw string; null means no bound was requested. */
    public function maxTurnsOverride(): ?string
    {
        return $this->maxTurnsOverride;
    }
}

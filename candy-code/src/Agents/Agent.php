<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Context\EnvironmentBlock;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Skills\SkillSource;

final readonly class Agent
{
    /**
     * @param ?EnvironmentBlock $environment Session environment snapshot appended to
     *                                       systemPrompt(); null lets systemPrompt()
     *                                       capture one for itself.
     *
     * THE TEN PARAMETERS AFTER `$environment` ARE THE PRESET'S FIELDS, and
     * they are here because {@see fromPreset()} was reading SIX of
     * {@see AgentPreset}'s seventeen and dropping the rest on the floor. A
     * preset is the `.md`+frontmatter file a user or a foreign tool
     * (`.claude/agents/`, `.opencode/agents/`) wrote; every key it declares
     * was declared deliberately, and a bridge that silently keeps six of them
     * is a bridge that makes the other ten look broken rather than unwired.
     *
     * WHAT CARRYING THEM DOES AND DOES NOT BUY, said plainly because the
     * field names imply more than is true today:
     *
     *  - Five of them now change what a delegated run does (roadmap 4.1, 4.3-2, 4.9):
     *    {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool} runs the
     *    sub-agent on `$model` (unless it {@see $inheritsModel}), sends
     *    `$effort` as the request's reasoning effort, and hands
     *    `$permissionMode` to {@see AgentManager::createSubAgent()}, whose
     *    gate — the stricter of it and the session's mode — judges every call
     *    as a second gate, never instead of the session's; `$background` makes
     *    the delegation a background session unless the call says otherwise;
     *    `$isolation` (`worktree`) runs it, and a `/bg` session run as this
     *    agent, in a git worktree of its own ({@see SubAgent::$isolation}).
     *    `memory` selects the agent's own per-agent memory store:
     *    its note index rides the child prompt and the `Memory` tool in a
     *    delegation binds to it; `color` is read by the agents strip and the
     *    dashboard (P-AGENT.a).
     *  - What they buy is that the value has somewhere to put them. Before
     *    this, a consumer that wanted a registered agent's `maxTurns` had to
     *    go back to the registry and re-read the preset, which is only
     *    possible for agents that CAME from a preset — the six built-in
     *    {@see AgentDefinition} templates have no preset to go back to.
     *
     * They are appended after `$environment` rather than grouped with the
     * fields they mirror because every construction site in `src/` and
     * `tests/` uses named arguments; appending keeps all of them compiling
     * untouched, which is the whole reason this is a widening and not a
     * refactor.
     *
     * @param list<string>          $disallowedTools Preset tool denylist; see the note above.
     * @param ?int                  $maxTurns        Preset turn cap, null for uncapped.
     * @param list<string>          $mcpServers      Preset MCP server declarations.
     * @param ?string               $environmentRoot The directory
     *        {@see systemPrompt()}'s last-resort capture is anchored at — the
     *        session's resolved project root (`--root`'s value), or null to
     *        fall back to the process directory exactly as before.
     *
     * WHY A ROOT AND NOT A BLOCK. The block itself is per-session state and
     * belongs attached ({@see withEnvironment()}), which is what
     * `Bootstrap::agentManager()` does for every REGISTERED agent; the fresh
     * per-stage agents a {@see \SugarCraft\Code\Workflows\WorkflowEngine}
     * run builds carry no block precisely so each stage re-renders, and a
     * block passed down that path would change that measured cost. The
     * DIRECTORY, though, is not per-stage state: on a `--root <dir>` run
     * whose process started elsewhere it is fixed for the session, and the
     * last-resort capture used to read the process directory — the same
     * mismatch between the prompt's orientation and the tools' jail that
     * {@see Runtime} closes at its own capture site. This parameter is that
     * one seam carried to the second assembler: same-file plumbing of the
     * root `Bootstrap::chat()` already resolved, never a second resolver. It
     * is absent from `fromArray()`, `fromDefinition()`, `fromPreset()` and
     * `toArray()` for the reason the block is: per-session, not agent config.
     *
     * @param ?Effort $effort The preset's declared reasoning effort, or null
     *        when it declared none (roadmap 4.1-1). NULL IS NOT MEDIUM: a
     *        delegated run sends the declared value as the request's
     *        `reasoning_effort`, and a `medium` default would override the
     *        provider's own per-model default on every sub-agent (Qwen3.8's
     *        template default is `xhigh`).
     * @param bool $inheritsModel Whether `$model` is the session's model by
     *        inheritance — a preset's `model: inherit` (or none), or a
     *        built-in definition, which carries no model of its own — rather
     *        than one the agent named. `Task` follows the session's CURRENT
     *        model for an inheriting agent, so a `/model` switch reaches it,
     *        and pins a named one (roadmap 4.1-1).
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $prompt,
        public string $model,
        public string $provider,
        public array $tools,
        public array $skillNames,
        public array $hooks,
        public bool $isActive,
        public ?EnvironmentBlock $environment = null,
        public array $disallowedTools = [],
        public PermissionMode $permissionMode = PermissionMode::Default,
        public ?int $maxTurns = null,
        public array $mcpServers = [],
        public ?MemoryScope $memory = null,
        public bool $background = false,
        public ?Effort $effort = null,
        public ?Isolation $isolation = null,
        /** Named path patterns a confined run may reach outside its worktree; each {path, mode}. The jail anchors them at the run root and consults them on every resolve — see {@see PathJailConfig::$allowGlobs}. */
        public array $jailAllow = [],
        public ?string $color = null,
        public SkillSource $source = SkillSource::Native,
        public ?string $environmentRoot = null,
        public bool $inheritsModel = false,
        /**
         * The file the agent's preset was read from (ISS-031), copied through
         * {@see fromPreset()} so `/agent` and the roster table can name the
         * exact path behind a name. Absent from `toArray()`/`fromArray()` on
         * the {@see $environmentRoot} contract: the roster is rebuilt from
         * disk every launch, and a persisted path would outlive the checkout
         * that made it.
         */
        public ?string $sourcePath = null,
        /** The preset's wall-clock bound in seconds; null for none (agents carry no default). */
        public ?int $timeout = null,
        /**
         * Whether {@see $jailAllow} may name places outside the project: true
         * for the user's presets and those of a trusted project, decided where
         * the roster is built ({@see \SugarCraft\Code\Cli\Bootstrap::agentRoster()}).
         * False here, and absent from `toArray()`, so nothing but that
         * decision can grant it.
         */
        public bool $jailAllowTrusted = false,
        /** See {@see AgentPreset::$bashPatternsOnly}. */
        public bool $bashPatternsOnly = false,
        /** Whether the lists of the run that starts this agent bind beside its own ({@see \SugarCraft\Code\Workflows\CallPlanLimits}). */
        public bool $heldToStarter = false,
        /** See {@see AgentPreset::$declaresDefaultMode}. */
        public bool $declaresDefaultMode = false,
    ) {}

    /** Whether this agent says which tools it may use; one that does is held to its own lists and to nothing else. */
    public function declaresTools(): bool
    {
        return $this->tools !== [];
    }

    /** Whether any list narrows what this agent may call. */
    public function restrictsTools(): bool
    {
        return $this->declaresTools() || $this->disallowedTools !== [] || $this->mcpServers !== [];
    }

    /**
     * This agent as $parent may start it: unchanged when it says which tools it
     * may use, and else under $parent's lists (scopes included), with the
     * denials of both. Without this, an agent that may only read and delegate
     * could have any command run by naming an agent that declares nothing.
     */
    public function heldTo(?self $parent): self
    {
        if ($parent === null || $this->declaresTools() || !$parent->restrictsTools()) {
            return $this;
        }

        return $this->mutate([
            'tools' => $parent->tools,
            'disallowedTools' => array_values(array_unique([...$this->disallowedTools, ...$parent->disallowedTools])),
            'bashPatternsOnly' => $this->bashPatternsOnly || $parent->bashPatternsOnly,
            // Its own server list stays: what it can reach is narrowed from
            // the parent's tools already.
            'mcpServers' => $this->mcpServers === [] ? $parent->mcpServers : $this->mcpServers,
        ]);
    }

    /**
     * The `jailAllow` patterns a run of this agent gets, with a worktree or
     * without: all of them, or from a project the user does not trust only
     * those that stay inside $root. A checked-out repository must not be able
     * to open the rest of the disk to a run of its own agent. Those carry
     * $root as their bound, since a link can still take a pattern out of it
     * after this check ({@see PathJailConfig::writableBases()}).
     *
     * @param string $root the directory relative patterns are anchored at
     * @return list<array{path: string, mode: string, within?: string}>
     */
    public function openJailAllow(string $root): array
    {
        return $this->jailAllowTrusted ? $this->jailAllow : array_map(
            static fn (array $entry): array => $entry + ['within' => $root],
            array_values(array_filter(
                $this->jailAllow,
                static fn (array $entry): bool => PathJailConfig::staysInside($entry['path'], $root),
            )),
        );
    }

    /**
     * What a run is told when {@see openJailAllow()} left patterns out, or
     * null: a grant the author believes in must not vanish without a word.
     */
    public function jailAllowNote(string $root): ?string
    {
        $dropped = array_diff(array_column($this->jailAllow, 'path'), array_column($this->openJailAllow($root), 'path'));

        return $dropped === [] ? null : sprintf(
            'jailAllow: %s ignored: this preset comes from a project that is not trusted, so it can only name paths inside that project',
            implode(', ', $dropped),
        );
    }

    /**
     * Rebuild an agent from {@see toArray()}'s output.
     *
     * The ten preset-derived keys are read back through their enums'
     * `tryFrom()` with the constructor default as the fallback, so a frame
     * written by an older build — or hand-edited to something the enum does
     * not know — costs that ONE field its stored value rather than the whole
     * agent. `?? ''` before `tryFrom()` because a `null` would be a
     * TypeError, and a missing key must land on the default, not on a throw.
     *
     * BOTH HALVES OF THIS ROUND TRIP ARE A DORMANT SEAM: neither
     * {@see toArray()} nor `fromArray()` has a caller anywhere in `src/`.
     * They are the documented way to persist an agent and are kept for the
     * roster-restoration path {@see fromDefinition()} describes; they are
     * widened here so that path does not silently lose ten fields the day it
     * is wired.
     *
     * `permissionMode` IS GATED HERE TOO, on the frame's own `source`, for the
     * reason {@see fromPreset()}'s doc-block gives at length. Doing it in both
     * constructors makes "a foreign-sourced `Agent` never carries a raised
     * permission mode" a property of the TYPE rather than of one code path —
     * which matters most for a seam that is dormant, because the day it is
     * wired is the day nobody re-reads this file. A frame written by this
     * process cannot carry the escape (`fromPreset()` forced it to Default
     * before `toArray()` ran); a hand-edited or foreign-written one is the
     * case this refuses.
     */
    public static function fromArray(array $data): self
    {
        $source = SkillSource::tryFrom((string) ($data['source'] ?? '')) ?? SkillSource::Native;

        return new self(
            name: $data['name'] ?? '',
            description: $data['description'] ?? '',
            prompt: $data['prompt'] ?? '',
            model: $data['model'] ?? 'claude-sonnet-4-6',
            provider: $data['provider'] ?? 'anthropic',
            tools: $data['tools'] ?? [],
            skillNames: $data['skills'] ?? [],
            hooks: $data['hooks'] ?? [],
            isActive: $data['is_active'] ?? false,
            disallowedTools: $data['disallowed_tools'] ?? [],
            // GATED THE SAME WAY {@see fromPreset()} GATES IT, so the invariant
            // is a property of the TYPE rather than of one constructor. A frame
            // this process wrote cannot carry a raised mode on a foreign source
            // — fromPreset() already forced it to Default before toArray() saw
            // it — so this only bites a frame that was edited by hand or by
            // something else, which is exactly the case worth refusing.
            permissionMode: $source === SkillSource::Native
                ? (PermissionMode::tryFrom((string) ($data['permission_mode'] ?? '')) ?? PermissionMode::Default)
                : PermissionMode::Default,
            maxTurns: isset($data['max_turns']) ? (int) $data['max_turns'] : null,
            timeout: isset($data['timeout']) ? (int) $data['timeout'] : null,
            mcpServers: $data['mcp_servers'] ?? [],
            // Null, not User, for an absent or unknown value: no agent store
            // is a real state. Frames written by earlier builds
            // carry 'user' explicitly, so a suspended run resumed across this
            // change restores the USER tier — disclosed in AgentMemory: that
            // store starts empty, so the resume gains an empty option, not
            // someone else's notes.
            memory: MemoryScope::tryFrom((string) ($data['memory'] ?? '')),
            background: $data['background'] ?? false,
            // Null, not Medium, for an absent or unknown value: no effort is a
            // real state (the provider's own default), see the constructor.
            effort: Effort::tryFrom((string) ($data['effort'] ?? '')),
            isolation: Isolation::tryFrom((string) ($data['isolation'] ?? '')),
            jailAllow: is_array($data['jailAllow'] ?? null) ? array_values(array_filter($data['jailAllow'], static fn (mixed $entry): bool => is_array($entry) && isset($entry['path'], $entry['mode']))) : [],
            color: $data['color'] ?? null,
            source: $source,
            inheritsModel: (bool) ($data['inherits_model'] ?? false),
            bashPatternsOnly: ($data['bash_patterns_only'] ?? false) !== false,
            declaresDefaultMode: ($data['declares_default_mode'] ?? false) !== false,
        );
    }

    /**
     * Build a registrable agent from one of the six built-in
     * {@see AgentDefinition} templates.
     *
     * The definitions carry no provider or model of their own — they are
     * library templates, not a session's configuration — so the run's
     * selected provider/model are supplied by the caller
     * ({@see \SugarCraft\Code\Cli\Bootstrap::agentRoster()}). Without this
     * bridge the templates were a data model with no way into
     * {@see AgentManager::register()}, which takes an Agent.
     *
     * `isActive` defaults to false: on this class, active means *currently
     * doing work* — {@see \SugarCraft\Code\Tui\Components\AgentDashboardPane::agentEntry()}
     * renders it as the literal string "working" — and a template nobody has
     * delegated to yet is not working. {@see AgentManager::active()} derives
     * the live value from running sub-agents.
     *
     * The `$isActive` PARAMETER is therefore an INTENTIONAL DORMANT SEAM with
     * no production caller, exercised only by {@see
     * \SugarCraft\Code\Tests\Agents\AgentTest}. It is kept, not removed,
     * because these two factories are the supported way to reach the
     * constructor's full field set, and the one caller that will need it is
     * roster restoration: a session resumed from disk knows which of its
     * agents were mid-flight when it was suspended, and derivation cannot
     * recover that — the sub-agents it would derive from are gone with the
     * process. Do not delete it to satisfy a coverage tool.
     */
    public static function fromDefinition(
        AgentDefinition $definition,
        string $provider,
        string $model,
        bool $isActive = false,
    ): self {
        return new self(
            name: $definition->name,
            description: $definition->description,
            prompt: $definition->prompt,
            model: $model,
            provider: $provider,
            tools: $definition->defaultTools,
            skillNames: $definition->defaultSkills,
            hooks: [],
            isActive: $isActive,
            // A definition names no model: $model is the session's.
            inheritsModel: true,
        );
    }

    /**
     * Build a registrable agent from a discovered {@see AgentPreset} — the
     * `.md`+frontmatter files {@see AgentPresetRegistry} reads out of
     * `{root}/.candy-code/agents` and `~/.candy-code/agents`, and the
     * foreign `.claude/agents`/`.opencode/agents` imports
     * {@see ForeignAgentPresetRegistry} maps onto the same type.
     *
     * `model: 'inherit'` is AgentPreset's documented "use whatever model the
     * session is on" default, so it resolves to $model rather than being
     * passed through as a literal model name a provider would reject.
     *
     * THIS USED TO READ SIX OF THE PRESET'S SIXTEEN FIELDS. `name`,
     * `description`, `initialPrompt`, `model`, `tools` and `skills` came
     * across; `disallowedTools`, `permissionMode`, `maxTurns`, `mcpServers`,
     * `memory`, `background`, `effort`, `isolation`, `color` and `source`
     * did not, and the doc-block here said they "stay on the preset" — true
     * of where the value lived, misleading about what a caller could reach,
     * since {@see AgentManager} stores the Agent and hands back the Agent.
     * All seventeen are copied now, with ONE gated on provenance — see below.
     *
     * `permissionMode` IS GATED ON `$preset->source`, and it is the only
     * carried field that is. The other fifteen describe an agent; this one
     * decides what an agent is allowed to do without asking, so carrying it
     * unconditionally would let `{projectRoot}/.claude/agents/x.md` — a file
     * that arrives with a `git clone` and is read with no `trustedProject*`
     * opt-in ({@see ForeignAgentPresetRegistry}) — declare
     * `permissionMode: bypass-permissions` and have it land on the roster.
     * MEASURED end-to-end through {@see \SugarCraft\Code\Cli\Bootstrap::agentRoster()}:
     * before the gate a `.claude/agents` preset produced an `Agent` carrying
     * {@see PermissionMode::BypassPermissions}. A non-native preset therefore
     * gets {@see PermissionMode::Default} — the same mode it would have had
     * when this method read six fields — while a NATIVE preset out of
     * `.candy-code/agents` keeps the mode its author wrote, because that tier
     * is candy-code's own configuration rather than somebody else's.
     *
     * WHY HERE AND NOT AT THE READ SITE: the field has no reader outside this
     * class yet ({@see \SugarCraft\Code\Tests\Integration\ForeignAgentPresetWiringTest::testNoSourceFileOutsideAgentReadsAnAgentsPermissionMode()}
     * is the census that says so), so a gate at the read site would have to be
     * remembered by a call site that does not exist yet. Gating on
     * construction makes the escape UNREPRESENTABLE on this path rather than
     * merely unread, which is the stronger of the two bounds and the one the
     * six-field version accidentally had.
     *
     * The remaining fifteen change nothing observable today, because no
     * consumer of a registered Agent reads them yet.
     *
     * The prompt is the preset's `initialPrompt`, which
     * {@see AgentPresetRegistry} fills from a declared `initialPrompt:` key or,
     * failing that, from the file's markdown BODY — the convention Claude Code
     * and opencode both write subagent prompts in. `''` remains the value for
     * a preset that genuinely declares no prompt; the agent then carries only
     * its environment block.
     *
     * `$isActive` is the same intentional dormant seam documented on
     * {@see fromDefinition()}.
     */
    public static function fromPreset(
        AgentPreset $preset,
        string $provider,
        string $model,
        bool $isActive = false,
    ): self {
        return new self(
            name: $preset->name,
            description: $preset->description,
            prompt: $preset->initialPrompt ?? '',
            model: $preset->model === 'inherit' || $preset->model === '' ? $model : $preset->model,
            provider: $provider,
            tools: $preset->tools,
            skillNames: $preset->skills,
            hooks: [],
            isActive: $isActive,
            disallowedTools: $preset->disallowedTools,
            // THE ONE FIELD PROVENANCE GATES. See the doc-block: a foreign
            // preset is repository content that arrived with a clone, and its
            // `permissionMode:` is the only carried field that is a privilege
            // decision rather than a description. Gated on the source the
            // preset already carries, one line above the source it is copied
            // from, so the two cannot drift apart.
            permissionMode: $preset->source === SkillSource::Native
                ? $preset->permissionMode
                : PermissionMode::Default,
            maxTurns: $preset->maxTurns,
            timeout: $preset->timeout,
            mcpServers: $preset->mcpServers,
            memory: $preset->memory,
            background: $preset->background,
            effort: $preset->effort,
            isolation: $preset->isolation,
            jailAllow: $preset->jailAllow,
            color: $preset->color,
            source: $preset->source,
            sourcePath: $preset->sourcePath,
            inheritsModel: $preset->model === 'inherit' || $preset->model === '',
            bashPatternsOnly: $preset->bashPatternsOnly,
            // A foreign file cannot raise its agent, but what it asks to be
            // held to is kept: `plan` there still means "ask first" here.
            declaresDefaultMode: $preset->declaresDefaultMode
                || ($preset->source !== SkillSource::Native && $preset->permissionMode->isStricterThan(PermissionMode::Default)),
        );
    }

    /**
     * The permission mode this agent asks for, or null when it names none and
     * runs in the mode of the session that starts it. Never read as a grant:
     * whoever applies it takes the stricter of it and the session's.
     */
    public function declaredMode(): ?PermissionMode
    {
        return $this->permissionMode === PermissionMode::Default && !$this->declaresDefaultMode ? null : $this->permissionMode;
    }

    /**
     * Serialize the agent's persisted configuration.
     *
     * The environment snapshot is deliberately absent: it is per-session
     * runtime state (cwd, git status, date), not agent config, and writing a
     * stale snapshot back into an agent definition file would outlive the
     * session that captured it.
     *
     * The ten preset-derived fields ARE present, in snake_case like their
     * neighbours and with their enums flattened to `->value`, so the array
     * stays JSON-encodable. `memory`, `effort` and `isolation` are the
     * nullable enums, so they are `?->value` and write `null` rather than a
     * sentinel string — `null` is a distinct state on {@see AgentPreset}
     * (`null` memory means the agent has no per-agent store at all, `null`
     * isolation is not {@see Isolation::None}), and collapsing the two here
     * would make the round trip lossy in the one place it is easiest not to
     * notice.
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'prompt' => $this->prompt,
            'model' => $this->model,
            'provider' => $this->provider,
            'tools' => $this->tools,
            'skills' => $this->skillNames,
            'hooks' => $this->hooks,
            'is_active' => $this->isActive,
            'disallowed_tools' => $this->disallowedTools,
            'permission_mode' => $this->permissionMode->value,
            'max_turns' => $this->maxTurns,
            'timeout' => $this->timeout,
            'mcp_servers' => $this->mcpServers,
            'memory' => $this->memory?->value,
            'background' => $this->background,
            'effort' => $this->effort?->value,
            'isolation' => $this->isolation?->value,
            'jailAllow' => $this->jailAllow,
            'color' => $this->color,
            'source' => $this->source->value,
            'inherits_model' => $this->inheritsModel,
            'bash_patterns_only' => $this->bashPatternsOnly,
            'declares_default_mode' => $this->declaresDefaultMode,
        ];
    }

    public function withName(string $name): self
    {
        return $this->mutate(['name' => $name]);
    }

    public function withActive(bool $isActive): self
    {
        return $this->mutate(['isActive' => $isActive]);
    }

    /** This agent with its `jailAllow` honored outside the project too, or not. */
    public function withJailAllowTrusted(bool $trusted): self
    {
        return $this->mutate(['jailAllowTrusted' => $trusted]);
    }

    /**
     * Attach the session's environment snapshot so systemPrompt() reuses it
     * instead of capturing (and re-shelling to git for) its own.
     */
    public function withEnvironment(?EnvironmentBlock $environment): self
    {
        return $this->mutate(['environment' => $environment]);
    }

    /**
     * Set the directory the last-resort environment capture anchors at — the
     * session's resolved project root. Per-session plumbing like the block
     * itself, which is why `toArray()` does not carry it; pinned in
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::testTheEnvironmentRootSurvivesTheWitherRebuilds()}.
     */
    public function withEnvironmentRoot(?string $environmentRoot): self
    {
        return $this->mutate(['environmentRoot' => $environmentRoot]);
    }

    /**
     * The same agent, pinned to $model — no longer following the session's
     * (roadmap 4.1-1). `Bootstrap::agentManager()` applies the `subagentModel`
     * setting this way to every agent that would otherwise inherit.
     *
     * @throws \InvalidArgumentException for a blank id
     */
    public function withModel(string $model): self
    {
        if (trim($model) === '') {
            throw new \InvalidArgumentException('A model id cannot be empty.');
        }

        return $this->mutate(['model' => $model, 'inheritsModel' => false]);
    }

    /**
     * The same agent with its turn cap replaced; null is uncapped. A
     * delegation's own `max_turns` rides this way onto a run whose executor
     * reads the cap off the agent.
     */
    public function withMaxTurns(?int $maxTurns): self
    {
        return $this->mutate(['maxTurns' => $maxTurns]);
    }

    /**
     * The model this agent DICTATES to a fresh process, or '' when it follows
     * its session instead (ISS-087 — the same inheritance reading
     * {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool::chooseModel()} applies to
     * sub-agents). A background daemon stamps a non-empty answer into
     * `CANDY_CODE_MODEL`; an inheriting agent must leave that variable
     * unexported so the session's own model stays in charge rather than the
     * preset's placeholder.
     */
    public function exportedModel(): string
    {
        if ($this->inheritsModel || trim($this->model) === '' || $this->model === 'inherit') {
            return '';
        }

        return trim($this->model);
    }

    /**
     * Rebuild with the named constructor fields replaced, carrying every other
     * field forward BY NAME — so a field added to the constructor cannot be
     * dropped by a wither that forgot to spell it (each wither used to repeat
     * the full argument list). Every property is constructor-promoted, so
     * get_object_vars() is the field roster, and a misspelled key is an
     * "Unknown named parameter" Error rather than a silent no-op.
     *
     * @param array<string, mixed> $changes
     */
    private function mutate(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /**
     * Build the system prompt for this agent.
     *
     * A subagent needs the same environment orientation the primary thread
     * gets from Runtime::buildSystemPrompt() — cwd, git state, platform,
     * model, date. Without it a subagent asked to "fix the failing test"
     * has no idea which directory or branch it is standing in.
     *
     * Resolution order is caller-supplied block, then the block attached to
     * this agent, then a freshly captured one. The final fallback is what
     * keeps this reachable: the existing callers (ProcessExecutor, App, and
     * WorkflowEngine's unmarked leg) pass no argument, so the block
     * reaches real subagent prompts without those call sites changing.
     * Callers holding a session snapshot should pass it, since capture()
     * shells out to git.
     *
     * P3.S6 - WHY THE PER-STEP WRITE SIGNAL IS NOT WIRED INTO THIS ASSEMBLER,
     * recorded here rather than in a plan document because this is the API the
     * question is about and this is where the next reader lands.
     *
     * READ THE LINE NUMBERS BELOW AS DIRECTIONS, NOT AS FACTS UNDER TEST. This
     * doc-block carries 2 distinct citations of the form file-dot-php-colon-line
     * in 2 occurrences. TWO figures need TWO commands, because one pipeline
     * cannot produce both - the second is the first without its `sort -u`:
     *
     *   distinct:
     *     /usr/bin/grep -oP '[A-Za-z/]+[.]php:[0-9]+(-[0-9]+)?' src/Agents/Agent.php | sort -u | wc -l
     *   occurrences:
     *     /usr/bin/grep -oP '[A-Za-z/]+[.]php:[0-9]+(-[0-9]+)?' src/Agents/Agent.php | wc -l
     *
     * WHAT THIS SAID: "THIRTY distinct ... in FORTY-SIX occurrences", with only
     * the `sort -u` pipeline attached - so the second figure had no generator at
     * all, which is the defect the paragraph is about happening inside the
     * paragraph.
     * WHAT IS TRUE: 2 and 2 - re-measured by the two pipelines above.
     * HOW MEASURED: both commands above, run from `candy-code/`, at
     * `f958ba8e6` - the merge that WROTE the wrong pair - and again at
     * `bb4a311d0`. Identical at both, 31 / 54. So this is not later drift:
     * both figures were wrong the day they were typed, and nothing went red.
     * WHY THE SENTENCE STILL EARNS ITS PLACE: the count IS the argument - it is
     * the measure of how much of this doc-block is unpinned - and it is no
     * longer prose. Section 16.8 rule 2 says ship the generator, not the count;
     * both generators are above, and
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::testTheCitationCensusInThisDocBlockIsDerivedFromTheFileRatherThanWrittenDown()}
     * re-derives both figures from this file, reads this sentence's own two
     * numbers back out of it, and reds naming the new pair. One added citation
     * now costs two two-digit edits here instead of rotting silently.
     * ITS DOMAIN, spelled out because this sentence greps the file it lives in:
     * both commands count the WHOLE of `src/Agents/Agent.php`, and every
     * occurrence is INSIDE this one doc-block - which that test asserts as
     * well, so the day a citation lands outside it the domain claim reds
     * instead of drifting. This file's own name appears above without a
     * colon-line suffix and therefore matches neither pipeline; before this
     * correction that was luck, and now it is checked. `src/Runtime.php` spends
     * twenty lines making exactly this correction for a different grep, in this
     * same phase, and it did not travel here at the time.
     *
     * NOT ONE of the line numbers below is pinned by anything, which is the same argument
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::AGENT_ASSEMBLER_CALL_SITES}
     * makes for keying its roster on the FILE and not on `file:line`. They are
     * given anyway because the argument needs the reader to be able to find the
     * code, and prose that says "somewhere in WorkflowEngine" is not evidence.
     * They will rot: `Runtime.php`'s own citation of this file's
     * `EnvironmentBlock::capture(` call was correct at the base of this branch
     * and stale by its tip, one commit later, without anything going red. So
     * when a number here misses, re-derive it - the claims that are actually
     * under test are the fixture-INDEPENDENT ones, and every one of them is a
     * named test rather than a line number: the subprocess counts, the
     * distinct-prompt count, the roster BY FILE, and
     * `AgentResult::__construct`'s parameter list.
     *
     * P3.S5 wired {@see EnvironmentBlock::withWriteSinceLastRender()} into
     * {@see \SugarCraft\Code\Runtime}'s assembler, which suppresses the two git
     * diff sections on a step that wrote nothing. It reached ONE of
     * `EnvironmentBlock`'s four production construction sites; the other three
     * feed this method, the second assembler prompt_plan.md section 17.2 keeps
     * deliberately separate. The gap
     * was left open on purpose, to be closed or explained rather than to lapse.
     *
     * WHY §17.2 KEEPS THEM SEPARATE - CORRECTED IN PLACE (section 16.8 rule
     * 42), because the reason this sentence used to give is FALSE and it was
     * false before this doc-block was written.
     *
     * WHAT IT SAID: "…because the two order `<env>` oppositely."
     *
     * WHAT IS TRUE: both assemblers put the env block LAST, so their orders are
     * IDENTICAL, not opposite. The whole body of {@see systemPrompt()} below is
     * one ternary that returns the rendered block, or this agent's prompt
     * followed by it - nothing follows the render. `Runtime::buildSystemPrompt()`
     * appends its own `environmentSnapshot()->render()` as the last statement
     * before its `return`, under a comment reading "Volatile content LAST".
     *
     * HOW MEASURED: read both method bodies end to end; both fixtures under
     * `tests/fixtures/prompt/` end with the closing env fence and no trailing
     * newline (`tail -c 30 <fixture> | cat -A`); and
     * {@see \SugarCraft\Code\Tests\RuntimeTest::testBothPromptAssemblersPutTheEnvironmentBlockLastAndAgreeOnTheTail()}
     * now derives it from the two assemblers rather than from the fixtures, so
     * the corrected claim is load-bearing instead of decorative. P3.S1 is the
     * step that made the old reason false, by moving the env block from
     * `Runtime`'s layer 2 to its layer 7; P3.S6 then copied the dead reason
     * into this file.
     *
     * WHY THE CONCLUSION SURVIVES ITS ARGUMENT, and this is the part worth
     * keeping: the two assemblers have DIFFERENT LIFETIMES - `Runtime` memoises
     * one block per turn and replaces it only when the write signal differs,
     * while this method captures a fresh block on every call when none is
     * passed - and the `Runtime` assembler carries FIVE layers this one has
     * none of: a repo map, the project-instruction documents, the memory
     * block, the enabled skills' bodies, and the discovered-skill listing.
     * Those are what unification would have to reconcile. Only §17.2's argument
     * died; its answer did not.
     *
     * ONE OF THE FIVE NOW REACHES SUB-AGENTS ANYWAY, by a different door (lane
     * D): the discovered-skill listing rides every worker prompt because
     * {@see \SugarCraft\Code\Agents\AgentManager} assembles it per member at
     * its own splice points — the manager holds the SkillRegistry this value
     * object cannot see. The wire's `agent.prompt` fallback built from HERE
     * therefore still lacks the layer; it only answers a worker whose resolved
     * prompt was null, which after lane D means the registry had nothing to
     * list. Nothing else about this method changed.
     *
     * IT IS EXPLAINED, AND THE EXPLANATION IS A MEASUREMENT: there IS a
     * repeated-render seam, and it is in `Workflows/WorkflowEngine.php`.
     * Re-derived over this tree rather than reasoned about:
     *
     *   - `WorkflowEngine::executePipelineStage()`'s `foreach ($nestedStages as $nestedStage)`
     *     encloses that stage's `CompleteRequest` render - ONE RENDER PER NESTED
     *     PIPELINE STAGE.
     *   - `WorkflowEngine::executeVerificationStage()` renders TWICE,
     * straight-line (the task agent first, then the
     * verifier), the verifier after the task's sub-agent has already run.
     *   - `WorkflowEngine::runFromWorkflow()`'s
     * `foreach ($workflow->stages as $stageIndex => $stage)` reaches the
     * sequential, pipeline, verification-pair and parallel renders once per stage.
     *   - And this is the LIVE half, unlike the dormant site in the roster
     *     below: `Bootstrap::workflowEngine()` is wired as the
     * `workflowEngine:` argument of `Bootstrap::chat()`'s `new Chat(`, the same
     * construction point as `agentManager:`, so it is reachable from `bin/candy-code`.
     *
     * MEASURED with a logging `git` shim on `PATH`, driving the nested-pipeline
     * shape (a fresh `Agent` per stage, `environment` left null, the process
     * directory inside the GENERATED fixture repository under
     * `vendor/prompt-fixture/`): TWO stages cost TEN git
     * subprocesses and FIVE stages cost TWENTY-FIVE, and in both cases the
     * stages see ONE DISTINCT PROMPT - every render byte-identical, and the two
     * git-diff sections re-sent unchanged on every stage. Driven by
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::testTheWorkflowShapedPipelineReRendersTheSameEnvironmentBlockOncePerStageAndNothingCanTellItNotTo()},
     * which DERIVES the size of the repeated diff tail rather than quoting one,
     * because that size is a property of the repository being rendered and not
     * of this method: on that generated fixture it is 498 of the render's 967
     * bytes, and a brief that reached this step quoted 405 of 864 from a
     * different fixture. GENERATED, NOT COMMITTED, and two earlier sentences in
     * this doc-block called it committed: `git check-ignore -v
     * candy-code/vendor/prompt-fixture/agent-repo` answers with the root
     * ignore rule for `vendor/` at `.gitignore:6`, and
     * `AgentTest::ensureFixtureRepo()` rebuilds the repository from scratch on
     * any run that finds no `.git` under it. The word matters exactly here,
     * because 498 and 967 are numbers taken OFF that repository: "committed"
     * would have promised a reader they could reproduce them by inspecting
     * checked-in bytes, when the only way to reproduce them is to run the
     * suite that builds the repository first. The subprocess counts and the distinct-prompt count
     * are the fixture-independent half, and they are the half that matters.
     *
     * AND THE CALLER IS DRIVEN, NOT ONLY THE SHAPE. That test hand-rolls the
     * per-stage loop, so it pins the assembler and never reaches
     * `WorkflowEngine`; a review proved the gap by applying the hoisted-shared-
     * block wiring described under reason 2 below and watching the whole file
     * stay green. {@see \SugarCraft\Code\Tests\Agents\AgentTest::testARealWorkflowEnginePipelineRendersTheAgentAssemblerOncePerStage()}
     * closes it: it registers a K-stage pipeline on a real {@see \SugarCraft\Code\Workflows\WorkflowEngine}
     * with a mock {@see ExecutorInterface} - in-process, nothing spawned, the
     * parent-side render at `:1174` untouched - and asserts `5 * K` git
     * subprocesses at K = 2 and K = 4. MEASURED under that same hoisted-shared-
     * block mutation: 6 against an expected 10, red.
     *
     * WHY THE DISPOSITION STILL STANDS. The seam is real and it is still not
     * wireable here, and reason 1 - declared scope - is the one the
     * disposition rests on. Reason 2 is a narrower fact and is not decisive
     * on its own.
     *
     *   1. All five repeated-render sites are in
     *      `Workflows/WorkflowEngine.php`, which is not one of P3.S6's four
     *      declared files. This is the whole of the disposition.
     *   2. THE SIGNAL CANNOT BE DERIVED FROM WHAT A STAGE DID - only from what
     *      its worker is structurally incapable of doing.
     *
     *      "Did this stage write?" is answerable, and the answer is a derivable
     *      CONSTANT. A workflow stage's worker cannot execute a tool at all.
     *      `ProcessExecutor`'s live worker script builds its request with
     *      `tools: null` - the parent sends tool NAMES,
     * not tools - and the worker script's completion body is a single
     *      `completeStream()`/`complete()` with NO tool-execution loop after
     *      it. So for stages 2..N of one run the answer is a constant `false`,
     *      not an unknown, and a review demonstrated exactly that: one hoisted
     *      `EnvironmentBlock::capture(...)->withWriteSinceLastRender(false)`
     *      above `executePipelineStage()`'s nested loop, passed into that stage's render,
     * green.
     *
     *      WHY THE DISPOSITION SURVIVES IT ANYWAY: that hoisted line is an
     *      edit to `WorkflowEngine.php`, which reason 1 already puts outside
     *      this step. And it would derive the signal from the WORKER'S
     *      STRUCTURE rather than from what the stage actually DID - correct
     *      only for as long as the worker has no tool loop, and silently wrong
     *      the day it gains one. Deriving it from what the stage did is what
     *      the `AgentResult`/IPC-frame gap blocks: a stage's answer comes back
     *      as an {@see AgentResult}, whose constructor
     *      (`src/Agents/AgentResult.php:15-23`) is exactly `agentId`,
     *      `status`, `output`, `error`, `tokensUsed`, `costUsd`, `startedAt`,
     *      `completedAt` - NO TOOL CALLS - and the worker's own `complete`
     *      frame (the `complete` emission in `ProcessExecutor`'s embedded worker script) carries `output`,
     *      `tokensUsed` and `costUsd` and nothing else. Wiring THAT is a
     *      BUILD-IT-OUT across `WorkflowEngine` + `AgentResult` + the worker
     *      IPC frame, not a one-line mark. It is pinned as a decision by the
     *      same test, which asserts `AgentResult::__construct`'s parameter
     *      list exactly, so the day a tool-call field appears it reds and says
     *      this seam has become wireable from evidence rather than from
     *      structure.
     *
     * So this is escalated to the orchestrator as a declared-scope event - not
     * silently widened, and not silently dropped.
     *
     * BUILD-OUT LANDED (2026-11-11, cc-fix-1111 register M-11, adjudicated
     * option (a): 'thread per-stage write-signal through AgentResult/complete
     * frame OR take the constant-false hoist for tool-less workers' - the
     * SELF-REPORT was taken, not the structural hoist, because reason 2's own
     * objection is exactly that a structure-derived constant is silently wrong
     * the day the structure changes). What is true NOW: AgentResult carries a
     * tri-state `?bool $requestedWrite` the worker itself emits (the live
     * ProcessExecutor worker script reports `false` from inside - one provider
     * call, no tool loop, a write impossible HERE - and the flip point is
     * recorded at the emit as the future tool loop's own execute site;
     * EngineExecutor reports honestly from its in-process ToolFinished record:
     * any consumed tool round is `true`, a whole zero-tool run is a positive
     * `false`; stopped/cancelled/error frames and the simulated worker carry no
     * report at all, which is `null`, which suppresses nothing); WorkflowEngine
     * threads that report as a run-level signal - the first render of a run
     * still pays the full five and is byte-identical to every prompt ever
     * sent, later renders pay three ONLY while every dispatched result so far
     * positively reported no-write, and the two git diff sections are the only
     * bytes withheld - branch, status and log re-poll EVERY render, so the
     * live-polled law this class's own docblock defends is untouched (the
     * register measured the withheld tail at 373ms of a 399ms render; the
     * freshness law 'a model reading a stale git status after its own edits is
     * worse than either cost' is the reason suppression rides the write
     * signal and nothing else). The spawnWorker double render named above was
     * deduped in the same step: the startup frame's agent prompt now carries
     * the request's rendered value, so the two consumers agree BY CONSTRUCTION.
     * The parameter-list pin named above reds exactly as designed and is
     * re-pinned in-step by the same commit that lands the field.
     *
     * THE ROSTER, AND ITS REACHABILITY. The production call sites are derived
     * and pinned, keyed on the file, by
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::testEveryProductionCallSiteOfTheAgentAssemblerIsDerivedAndAccountedFor()},
     * which is the authority for the count; re-derive them with
     * `/usr/bin/grep -rn -- '->systemPrompt(' src/ bin/` and set aside the
     * property reads and the quotations. Today they are:
     *
     *   - LIVE: the two legs of `WorkflowEngine::renderStagePrompt()`, through
     *     which every per-stage render named above reaches this assembler, and
     *     {@see ProcessExecutor::spawnWorker()}, which those stages reach
     *     through `AgentWorkerPool::executeOne()`.
     *   - DORMANT: `App::dispatchSkill()`, whose own docblock says it "has
     *     no production CALLER" (`grep -n 'has no production CALLER' src/App/App.php`).
     *
     * A TASK DELEGATION IS NOT ON THE ROSTER. {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}
     * speaks the agent's own prompt as the delegated transcript's system turn
     * ({@see AgentManager::systemPromptFor()}, no environment block), and the
     * environment block that run reads is the `Runtime` assembler's, rendered
     * by the engine the run is delegated to.
     *
     * THE PATH THAT IS LIVE, every hop re-derived over this tree rather than
     * reasoned about: `bin/candy-code` builds `Bootstrap::app($args->root)`;
     * `Bootstrap::app()` calls `Bootstrap::chat()` (the `Chat` construction
     * lives inside it); `chat()` hands the `Chat` its engine through the
     * `workflowEngine:` argument, built by `Bootstrap::workflowEngine()`;
     * `Chat::workflowRun()` calls `$engine->run($workflowName, $context)`
     * inside the `\Fiber` it opens; and `WorkflowEngine::run()` reaches this
     * assembler through the per-stage renders - `executeStage()`,
     * `executePipelineStage()`, the `executeVerificationStage()` pair, and
     * `executeParallelStage()`. That is why every measurement in this
     * doc-block is taken against `WorkflowEngine`.
     *
     * WHICH RENDERS ARE DRIVEN BY A TEST, AND WHICH ARE CLASSIFIED BY READING.
     * This is stated plainly because the classification is the whole
     * deliverable and a reader is entitled to know how much of it is executed.
     * THREE ARE DRIVEN:
     *
     *   - `ProcessExecutor::spawnWorker()`, by
     *     {@see \SugarCraft\Code\Tests\Agents\AgentTest::testOneDispatchThroughTheProcessExecutorRendersTheAgentPromptTwice()};
     *   - `WorkflowEngine::executePipelineStage()`'s nested-pipeline render, by
     *     {@see \SugarCraft\Code\Tests\Agents\AgentTest::testARealWorkflowEnginePipelineRendersTheAgentAssemblerOncePerStage()};
     *   - `WorkflowEngine::executeStage()`'s plain sequential-stage render reached
     *     from the outer `foreach ($workflow->stages ...)` in `runFromWorkflow()`, by
     *     {@see \SugarCraft\Code\Tests\Agents\AgentTest::testARealWorkflowEngineSequentialStageChainRendersTheAgentAssemblerOncePerStage()}.
     *
     * CLASSIFIED BY READING ONLY - no test enters them, and a wiring applied at
     * any of them would not red anything: `App::dispatchSkill()`, and
     * `executeVerificationStage()`'s straight-line pair plus
     * `executeParallelStage()`'s single environment render (its
     * `$this->environmentPrompt($firstAgent)`, which reaches `systemPrompt()`
     * through `renderStagePrompt()`). Do not
     * read the roster as three-driven-implies-all-covered.
     *
     * Taken ONE AT A TIME each render is once-per-dispatch: each builds one
     * `CompleteRequest` and hands it to one completion, and there is no agentic
     * loop inside a dispatch. The Task delegation's own property - it renders
     * the `Runtime` assembler once per step and never this one - is pinned at
     * one streamed chunk and at twenty by
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::testASubAgentDispatchRendersTheEnvironmentBlockOnceHoweverManyChunksTheProviderStreams()}.
     * Those measure renders reaching ONE dispatch, not renders per workflow
     * run; the per-run property is the WorkflowEngine tests' subject.
     *
     * A NUMBER IN THE OTHER DIRECTION, so this is not read as "the second
     * assembler is cheap". It is the expensive one per call.
     * {@see EnvironmentBlock::render()} is not memoised here the way
     * {@see \SugarCraft\Code\Runtime}'s snapshot is, so the git shell-out is paid
     * on every call: MEASURED with a logging `git` shim on `PATH`, ZERO
     * subprocesses for `EnvironmentBlock::capture()`, FIVE per render, THREE
     * when the write signal is suppressed, and FIFTEEN for three calls on one
     * agent. All four are asserted by
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::testTheAgentAssemblerCostsFiveGitSubprocessesPerRenderAndThreeWithTheDiffSuppressed()}.
     *
     * AND THAT COST LANDS ON THE EVENT LOOP, NOT ONLY ON THE WIRE. Recorded as
     * an OBSERVATION: it is pre-existing, this step did not cause it and is not
     * fixing it, and it is here only because every other number in this
     * doc-block is a count of BYTES or of SUBPROCESSES and a reader could
     * finish it believing the repeated render is merely wasteful. It is also
     * BLOCKING. `Chat::workflowRun()` runs
     * `$engine->run(...)` inside a `\Fiber` it opens itself - on the MAIN loop, not in a child.
     * {@see \SugarCraft\Code\Agents\AgentWorkerPool} does suspend that fiber
     * while it waits on children (`\Fiber::suspend()`,
     * `AgentWorkerPool.php:869`), which is what keeps the TUI alive across the
     * model call - but the PARENT-side render is not inside that wait. At
     * `executePipelineStage()`'s render (and at the sequential, verification-pair
     * and parallel renders) `$agent->systemPrompt()` is evaluated as an argument to the
     * `CompleteRequest` constructor, i.e. fully synchronously, BEFORE
     * `$this->pool->executeOne()` is entered and therefore before any suspend -
     * and {@see EnvironmentBlock::render()}'s five git calls are blocking
     * `proc_open`/`shell_exec`, four and one respectively. `EnvironmentBlock`'s
     * own class doc-block measures a render at hundreds of milliseconds on a large
     * working tree (the bulk of it inside `git diff`, and it explicitly refuses
     * to call any millisecond figure a ceiling). So a K-stage workflow can stall the event loop for roughly K
     * times that, in K separate un-suspendable chunks, on a repository big
     * enough. Not fixed here, and not fixable here: every one of the five
     * render sites is in `Workflows/WorkflowEngine.php`, which reason 1 above
     * already puts outside P3.S6's declared file list.
     *
     * AND ONE DISPATCH RENDERS TWICE, WHICH IS A FINDING AND NOT A FIX.
     * `App::dispatchSkill()` and FOUR of the five `WorkflowEngine` sites
     * (the sequential, nested-pipeline and verification-pair renders) build their `CompleteRequest` with
     * this method AND then {@see ProcessExecutor::spawnWorker()} calls it again
     * for the worker's startup message - TEN subprocesses for one dispatch, two
     * unmemoised renders of a live git section that can disagree with each
     * other. NOT every caller that goes through the worker pool:
     * `Chat::executeAgents()` also goes through the pool and is not one of the
     * eight call sites at all. The PARALLEL stage (`executeParallelStage()`) is a third shape
     * again - `$this->stageSystemPrompt($firstAgent, $environment = $this->environmentPrompt($firstAgent))`
     * renders the environment half once for `$defaultRequest` (through
     * `renderStagePrompt()`, which calls `systemPrompt()` on the stage agent,
     * or on a fresh preset-less copy of a preset-bearing one), the per-task
     * agents built in the `foreach` below it reuse that `$environment` and
     * render nothing, and
     * `AgentWorkerPool::executeAll()` copies `$request->systemPrompt` onto each
     * per-agent request - so N parallel tasks cost N+1 renders, not 2N.
     * {@see \SugarCraft\Code\Skills\SkillFork::agent()}'s docblock says the two consumers "must agree";
     * nothing makes them. Pinned by
     * {@see \SugarCraft\Code\Tests\Agents\AgentTest::testOneDispatchThroughTheProcessExecutorRendersTheAgentPromptTwice()}
     * and escalated rather than repaired: dropping either call site is the
     * removal prompt_plan.md section 1.10 prohibits, and `ProcessExecutor.php`
     * is outside P3.S6's declared file list.
     *
     * ONE PROPOSED WIRING FOR IT, MEASURED AND DECLINED: marking the block
     * `App::dispatchSkill()` attaches with `withWriteSinceLastRender(false)`.
     *
     * TEN-to-EIGHT would be the ASYMMETRIC edit: the
     * `CompleteRequest` built from an unmarked block (five) and the worker's
     * second render from a marked one (three). The dispatchSkill path has no
     * attachment point that produces it. `App/App.php` makes no
     * `withEnvironment(` call itself: `dispatchSkill()` takes its agent from
     * {@see \SugarCraft\Code\Skills\SkillFork::agent()}, whose
     * `return $agent->withEnvironment(EnvironmentBlock::capture(...))` in
     * `Skills/SkillFork.php` is the path's ONE attachment point
     * (`dispatchSkill()` is its only production caller; the Task fork path uses
     * `SkillFork::agentName()` and never this block). BOTH consumers - the
     * request's `systemPrompt:` argument and `ProcessExecutor::spawnWorker()`'s
     * second render - read that one block. So the edit this path
     * actually admits is SYMMETRIC. MEASURED with the same logging-`git`-shim
     * technique against `ProcessExecutor(simulatedWorker: true)`, on the same
     * generated fixture repository, all three shapes side by side:
     *
     *     DEFAULT, one unmarked block feeding both     => 10 subprocesses; consumers agree
     *     ASYMMETRIC, only the SubAgent's agent marked =>  8 subprocesses; consumers DISAGREE
     *     SYMMETRIC, the single SkillFork::agent() attachment =>  6 subprocesses; consumers agree
     *
     * The symmetric edit is 10 -> 6, and the two consumers still render
     * BYTE-FOR-BYTE identical prompts, so consumer disagreement is not a
     * reason to decline it: that is true only of the asymmetric shape, which
     * this path does not offer.
     *
     * WHY IT IS DECLINED. `App::dispatchSkill()` has NO per-step seam - it is one of
     * the once-per-dispatch eight, with no loop around its render - so marking
     * its block `withWriteSinceLastRender(false)` is not a suppression keyed on
     * a step that wrote nothing; it is an UNCONDITIONAL suppression of the two
     * git diff sections on every dispatch this path ever makes. That is a
     * change to the DEFAULT behaviour, which the step text forbids in terms:
     * `writeSinceLastRender` defaults to `true`, and a diff that moves the
     * golden has changed default behaviour and is wrong. It is also a
     * suppression keyed on nothing in the sense reason 2 establishes: the write
     * signal it would spend is one this path cannot derive. And
     * `dispatchSkill()` is dormant besides - its own in-code comment says so - so the six-versus-ten saving is a saving on a path nothing runs.
     *
     * AND THE SECOND PROPOSED WIRING, IN THE OTHER DECLARED FILE - ALSO
     * MEASURED, ALSO DECLINED. `Cli/Bootstrap.php` has an attachment point
     * too. `/usr/bin/grep -rn 'withEnvironment(' src/ bin/` finds exactly TWO
     * production attachment points of an agent's block - `Bootstrap.php`
     * (`$manager->register($agent->withEnvironment(EnvironmentBlock::capture($root, $agent->model)->withSettings($userConfig)))`,
     * inside `Bootstrap::agentManager()`'s roster loop) and `SkillFork.php`
     * (`SkillFork::agent()`, reached from `App::dispatchSkill()` and treated
     * above). Every other hit is this file's own setter declaration or an
     * unrelated same-named setter (`SettingsResolver`, `EditorCommand`,
     * `SettingsSources`) that takes an environment-variable array, not an
     * {@see EnvironmentBlock}.
     *
     * IT IS LIVE AS A CONSTRUCTION POINT, which is why it needs an argued
     * answer rather than a shrug: `Bootstrap::agentManager()` is reached from
     * `bin/candy-code` through the `agentManager:` argument of the
     * `new Chat(` inside `Bootstrap::chat()` - the same construction call whose
     * `workflowEngine:` argument takes the engine. It is also, mechanically, the ONLY place a registered
     * agent's block is built, so it is the only place a mark could be applied
     * to one.
     *
     * IT IS NOT A VIABLE HOME FOR THE WRITE SIGNAL, and the two reasons are
     * measured rather than asserted.
     *
     *   FIRST, IT REACHES NO LIVE RENDER.
     *   `/usr/bin/grep -c 'environment:' src/Workflows/WorkflowEngine.php`
     *   answers ZERO against `/usr/bin/grep -c 'new Agent(' ...` SEVEN: every
     *   one of the five per-stage renders builds a fresh {@see Agent} and
     *   passes no block at all, so each falls through to the last-resort
     *   capture in the method below,
     *   `EnvironmentBlock::capture($this->environmentRoot ?? (string) getcwd(), ...)`.
     *   It anchors at the session root rather than the process directory so a
     *   `--root <dir>` run whose process started elsewhere is told the same
     *   root here as `Runtime` tells it - the orienting-line mismatch that
     *   capture site exists to prevent. The write-signal argument above is
     *   about attaching a BLOCK and is untouched by passing a DIRECTORY: each
     *   stage still captures and renders its own block, at the root the
     *   launch resolved. `ProcessExecutor::spawnWorker()`'s second render
     *   renders the SubAgent's OWN agent, which on the live path is that same
     *   fresh one. And the Task path, the one that does run a registered
     *   agent, never renders its block: it splices the agent's raw prompt
     *   ({@see AgentManager::systemPromptFor()}) and its engine renders the
     *   `Runtime` assembler's block instead. So no live render reads a
     *   registered agent's block, and the mark would have no audience.
     *
     *   SECOND, IT WOULD CHANGE DEFAULT BEHAVIOUR UNCONDITIONALLY, which is
     *   the same ground `App::dispatchSkill()`'s attachment was declined on. A once-per-launch
     *   roster loop has no step to key a per-step signal on; a mark placed
     *   there is spent on every dispatch the launch ever makes. MEASURED with
     *   the same logging-`git`-shim technique, against a throwaway fixture
     *   repository with one modified and one staged file (a scratch repo built
     *   for the measurement, NOT the committed tree - so read the byte figures
     *   as this fixture's and the subprocess figures as the method's):
     *
     *       EnvironmentBlock::capture() alone           => 0 subprocesses
     *       registered agent, block UNMARKED (today)    => 5 subprocesses,  864 bytes
     *       registered agent, block MARKED false        => 3 subprocesses,  450 bytes
     *       fresh Agent, no block (WorkflowEngine)      => 5 subprocesses,  864 bytes
     *
     *   The 0 is worth reading twice: `capture()` shells out to nothing, so
     *   the mark is free AT the attachment point and pays back only where the
     *   block is rendered - which line 4 shows is nowhere a Bootstrap mark can
     *   reach, since the fresh-Agent shape is identical to the unmarked one.
     *   Lines 2 and 3 are NOT byte-identical, 450 against 864: the two git
     *   diff sections are gone. That is a moved default, and a diff that moves
     *   the default is wrong here in the step text's own terms.
     *
     * SO THE HONEST DISPOSITION FOR THE `Bootstrap::agentManager()` ATTACHMENT IS THE ESCALATED ONE.
     * Carrying a real write signal to the renders that actually repeat needs
     * `WorkflowEngine` to pass a block at all (it passes none, measured above),
     * {@see AgentResult}'s constructor to carry what a stage did, and the
     * worker's `complete` IPC frame to report it - the BUILD-IT-OUT named
     * under reason 2, across `WorkflowEngine` + `AgentResult` + the worker IPC
     * frame. The `Bootstrap::agentManager()` attachment is downstream of none of that and cannot
     * substitute for it.
     *
     * THAT BUILD-IT-OUT IS IN PLACE (cc-fix-1111 M-11, BUILD-OUT LANDED
     * paragraph above). The four measured rows measure THIS assembler; on
     * the workflow path `WorkflowEngine` hands a signal-driven block to the
     * renders that repeat, so line 4's fresh-Agent cost is what a run pays
     * ONCE, not what every stage pays.
     *
     * AND WHY THAT DISPOSITION IS RECORDED HERE AND NOT AT THE SITE, since a
     * "do not just add the flag" note in the roster loop is exactly what the
     * next reader of that line wants. It was written, measured, and taken back
     * out: the comment ran 15 lines, and
     * `/usr/bin/grep -rno 'Bootstrap[.]php:[0-9]\+' ../docs | sed 's/.*Bootstrap[.]php://' | awk '$1+0>1462' | wc -l`
     * answers FIFTEEN citations past that line, in FOUR files under
     * `docs/plans/` that this step's file list does not include. Inserting
     * there would have staled every one of them, and staled them in files it
     * may not repair - which is the same defect this paragraph's neighbours
     * were opened to fix. So the site keeps its line number and the argument
     * lives with the API it is about.
     */
    public function systemPrompt(?EnvironmentBlock $environment = null): string
    {
        $rendered = SystemPromptMemo::render(
            $environment ?? $this->environment ?? EnvironmentBlock::capture($this->environmentRoot ?? (string) getcwd(), $this->model),
        );

        return $this->prompt === '' ? $rendered : $this->prompt . "\n\n" . $rendered;
    }
}

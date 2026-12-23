<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Backend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Tools\Tool;

/**
 * Applies a preset to the MAIN chat's backend — undoably.
 *
 * The delegating side has run presets on sub-agent backends since roadmap 4.1;
 * this is the same bundle of narrowings aimed at the top-level loop: the
 * preset's tool grants (through {@see AgentManager::toolsForPrimary()}, so
 * the per-preset MCP dispatcher scoping rides identically), its model unless it
 * says `inherit`, its effort, its permission mode — and its body, which
 * reaches the system prompt as the fenced `<agent-instructions>` section
 * through {@see EngineBackend::withAgentInstructions()}.
 *
 * EVERY APPLICATION IS NARROW-ONLY, and the revert is the other half of that
 * promise: {@see apply()} records the launch slice it is replacing and
 * {@see revert()} restores exactly that slice, so a switch into an agent and
 * back out costs the session nothing it did not already have. The mode in
 * particular NEVER widens: the stricter of the session's mode and the
 * preset's wins while the agent is active — even against a bypass session,
 * where "stricter" bites — because apply is the operator choosing a narrower
 * hat, and the recorded launch gate is restored on revert, not recomputed.
 *
 * WHY A TUPLE RETURN RATHER THAN A MUTATED BACKEND: EngineBackend is
 * immutable-by-convention (`with*()` copies), and the caller needs BOTH the
 * narrowed backend (to keep running with) and the record (to undo with).
 * `apply()` hands back `[PrimaryAgent, EngineBackend]` so neither half can be
 * forgotten, and the record holds no reference to any backend — reverting
 * takes the currently-live one as an argument, which is the shape that stays
 * correct when other `with*()`s (permissions, spend caps) have layered onto it
 * in between.
 *
 * THE COST SAID PLAINLY: switching the primary agent mid-session changes the
 * system prompt, so the provider's prompt cache misses once per switch. That
 * is inherent to carrying instructions at all and is accepted, not engineered
 * around (no LLM request timeouts or cache gymnastics ride on it).
 *
 * The `mode:` key on the preset (which presets are offered where —
 * {@see AgentMode}) is a PRESENTING decision the picker makes before an Agent
 * is ever materialised, so it is not carried here and not read by apply().
 */
final class PrimaryAgent
{
    /** modeSource() stamp a gate narrowed by this path carries. */
    public const GATE_SOURCE = 'agent-preset';

    /**
     * @param list<Tool> $launchTools the session's launch roster, exactly as
     *        {@see EngineBackend::tools()} held it at apply() time
     * @param string $launchModel the session's launch model
     * @param string|float|null $launchEffort the launch request's effort —
     *        the same union
     *        {@see EngineBackend::reasoningEffort()} carries
     * @param ?PermissionGate $launchGate the launch gate object, restored by
     *        identity on revert; null when the launch backend had no gate at
     *        all (a headless deny-everything shape), in which case apply()
     *        never narrows and revert() never invents one
     */
    private function __construct(
        public readonly Agent $agent,
        private readonly array $launchTools,
        private readonly string $launchModel,
        private readonly string|float|null $launchEffort,
        private readonly ?PermissionGate $launchGate,
    ) {}

    /**
     * Apply $agent's preset bundle to $backend and return
     * `[record, narrowedBackend]`.
     *
     * The narrowings, each stated with the condition under which it does
     * NOTHING, which is exactly the condition under which revert() restores
     * an unchanged value:
     *
     *  - tools: `toolsForPrimary()` returns null when the agent declares no
     *    grants and no `mcpServers` — the session roster is then untouched,
     *    the same null-law the sub-agent path keeps, minus any tool its
     *    `disallowedTools` names outright; a non-null list REPLACES
     *    it (it is already an intersection, never a widening — the method
     *    cannot re-add tools the session's own `disabledTools` removed).
     *  - per call: a tool schema cannot say "git commands only", so the
     *    preset's argument-scoped grants and denials ride a
     *    {@see SubAgentGrantHook} on every turn, as they do on a delegated run.
     *  - model: only when the preset did not say `inherit`
     *    ({@see Agent::$inheritsModel}) and {@see ModelChoice::resolveAsk()}
     *    pins its name: a mapped name runs its target, while an unmapped tier
     *    name or a model the server does not serve stays on the session's
     *    model; `withModel()` keeps the RebindsModel-provider behaviour it
     *    has for every other caller.
     *  - effort: only when the preset declared one — null never overwrites
     *    the launch value, because null is "ask nothing", not "medium".
     *  - permission mode: only when a gate exists; the stricter of the
     *    session's mode and the preset's wins (stricterOf), and an unchanged
     *    result means no new gate object is built.
     *  - instructions: the preset body (the Agent's `prompt`) is carried to
     *    the prompt as-is; a body that is only whitespace asks for no section.
     *
     * @return array{0: self, 1: EngineBackend}
     */
    public static function apply(EngineBackend $backend, AgentManager $manager, Agent $agent): array
    {
        $record = new self(
            agent: $agent,
            launchTools: $backend->tools(),
            launchModel: $backend->model(),
            launchEffort: $backend->reasoningEffort(),
            launchGate: $backend->permissionGate(),
        );

        $narrowed = $backend;

        $tools = $manager->toolsForPrimary($agent, $backend->tools());
        if ($tools !== null) {
            $narrowed = $narrowed->withTools($tools);
        }
        if ($agent->tools !== [] || $agent->disallowedTools !== [] || $agent->mcpServers !== []) {
            $narrowed = $narrowed->withPrimaryGrant(new SubAgentGrantHook($manager, new SubAgent('primary', $agent, '')));
        }

        if (!$agent->inheritsModel) {
            // The preset's name runs the ladder the Task door gives the same
            // preset (modelAliases, the tier walk, what the server serves), so
            // a name answers alike by either door; only a pin rebinds.
            $pin = ModelChoice::resolveAsk($backend, $agent->model, sprintf('agent "%s"', $agent->name), ModelAliases::current())->pin;
            if ($pin !== null) {
                $narrowed = $narrowed->withModel($pin);
            }
        }

        if ($agent->effort !== null) {
            $narrowed = $narrowed->withReasoningEffort($agent->effort->value);
        }

        $gate = $narrowed->permissionGate();
        if ($gate !== null) {
            $narrowed = $narrowed->withPermissionGate($record->narrowedGate($gate));
        }

        $instructions = trim($agent->prompt) === '' ? null : $agent->prompt;
        $bashNote = ScopedBashGrant::promptNote($agent, $narrowed->tools());
        if ($bashNote !== null) {
            $instructions = ltrim($instructions . "\n\n" . $bashNote);
        }
        $narrowed = $narrowed->withAgentInstructions($instructions);

        return [$record, $narrowed];
    }

    /**
     * Put a session that leaves the backend $from for $to (a provider or model
     * switch) under the same limits there: its permission gate, whose mode the
     * user may have changed since the launch that $to was built from, and its
     * primary agent, applied anew because the tools, the models and the launch
     * values of $to are its own.
     *
     * A backend the agent cannot run on is refused rather than run without the
     * agent: the session's badge would go on naming limits nothing enforces.
     *
     * @param ?PermissionGate $sessionGate the gate the session judges by, for
     *        a $from that holds none
     * @param ?string $model the model the user chose with the switch; it wins
     *        over the one the agent names
     *
     * @return array{0: ?self, 1: Backend} the record to keep, and $to under the limits
     *
     * @throws \RuntimeException with the reason, in the user's language
     */
    public static function carry(?self $current, Backend $from, Backend $to, ?PermissionGate $sessionGate, ?AgentManager $manager, ?string $model = null): array
    {
        if ($current !== null && ($manager === null || !$to instanceof EngineBackend)) {
            throw new \RuntimeException(Lang::t('host.agents.use_not_held', ['name' => $current->agent->name]));
        }
        if (!$to instanceof EngineBackend) {
            return [null, $to];
        }
        if ($from instanceof EngineBackend) {
            // Without the agent's own narrowing, which is not the session's.
            $sessionGate = ($current?->revert($from) ?? $from)->permissionGate() ?? $sessionGate;
        }
        if ($sessionGate !== null && $to->permissionGate() !== null) {
            $to = $to->withPermissionGate($sessionGate);
        }
        if ($model !== null) {
            $to = $to->withModel($model);
        }
        if ($current === null || $manager === null) {
            return [null, $to];
        }

        try {
            [$record, $narrowed] = self::apply($to, $manager, $current->agent);
        } catch (\RuntimeException | \InvalidArgumentException $refusal) {
            throw new \RuntimeException(Lang::t('host.agents.use_refused', [
                'name' => $current->agent->name,
                'reason' => AgentGrantRefused::reason($refusal),
            ]), previous: $refusal);
        }

        return [$record, $model === null ? $narrowed : $narrowed->withModel($model)];
    }

    /**
     * $backend judged by $gate, the session's gate after a mode switch, or by
     * a stricter one when $current asks for it. The record returned hands
     * $gate back on {@see revert()}, not the one the session was launched with.
     *
     * @return array{0: ?self, 1: EngineBackend}
     */
    public static function regate(?self $current, EngineBackend $backend, PermissionGate $gate): array
    {
        if ($current === null) {
            return [null, $backend->withPermissionGate($gate)];
        }

        return [
            new self($current->agent, $current->launchTools, $current->launchModel, $current->launchEffort, $gate),
            $backend->withPermissionGate($current->narrowedGate($gate)),
        ];
    }

    /** $gate in the stricter of its own mode and the agent's; $gate itself when that is its own. */
    private function narrowedGate(PermissionGate $gate): PermissionGate
    {
        $mode = $gate->mode()->stricterOf($this->agent->declaredMode() ?? $gate->mode());

        return $mode === $gate->mode() ? $gate : $gate->withMode($mode, self::GATE_SOURCE);
    }

    /**
     * Undo {@see apply()} over the backend it produced: restore the recorded
     * launch tools, model, effort and gate, and drop the instructions section.
     *
     * Restores by VALUE, not by diff — a revert of a never-narrowed field
     * re-sets the same value and is a no-op in every observable sense — so no
     * branch here has to remember which narrowings fired, and the "narrow-only,
     * fully undoable" promise cannot depend on that bookkeeping staying exact.
     * The one conditional is the gate: a launch backend with no gate at all
     * stays gate-less (inventing `PermissionGate::default()` on revert would
     * be a widening dressed as an undo).
     */
    public function revert(EngineBackend $applied): EngineBackend
    {
        $restored = $applied
            ->withTools($this->launchTools)
            ->withModel($this->launchModel)
            ->withReasoningEffort($this->launchEffort)
            ->withPrimaryGrant(null)
            ->withAgentInstructions(null);

        if ($this->launchGate !== null) {
            $restored = $restored->withPermissionGate($this->launchGate);
        }

        return $restored;
    }
}

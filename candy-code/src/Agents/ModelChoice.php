<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Backend\EngineBackend;

/**
 * The model ladder: what a bounded run actually dials when someone asked for
 * a model by name. One copy on purpose — {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}
 * consults it for a delegation's `model` parameter and the agent's preset,
 * the workflow engine (through {@see EngineExecutor::modelDecision()}) for a
 * stage's `model:`, and {@see \SugarCraft\Code\Host\TurnController} for a
 * slash command's `model:`, so the same name answers the same way in every
 * door: same session equality, same `modelAliases` routing, same tier-name
 * walk, same "which provider serves what" verdicts.
 *
 * No door refuses on model grounds. A name the session cannot serve runs on
 * the session's model with a notice (a delegation's trail line and result
 * note, one workflow announcement per name per run, a command's notice):
 * a preset copied from Claude Code says `model: sonnet`, and refusing it on a
 * self-hosted server stopped the work for want of a model the session
 * already had. The operator routes such names with `modelAliases`.
 */
final class ModelChoice
{
    /**
     * Claude Code's model TIER names (roadmap 4.1-1). A preset copied from
     * `.claude/agents` routinely says `model: sonnet`; no engine provider
     * serves an id by that name, so unless `modelAliases` maps it, it
     * resolves only where the session's own model is of that tier, and runs
     * on the session's model everywhere else.
     */
    public const ALIASES = ['sonnet', 'opus', 'haiku'];

    private function __construct()
    {
    }

    /**
     * Decide a run's model from the ask, the agent's preset, and the engine
     * it would dial on. An empty or `inherit` ask defers to the agent's own
     * model; WHAT TO SAY about a fallback is the caller's (the decision
     * carries the facts, never a composed sentence).
     *
     * @param ?ModelAliases $aliases the operator's map; null reads the saved one
     */
    public static function decide(EngineBackend $engine, Agent $agent, string $requested, ?ModelAliases $aliases = null, string $origin = 'this Task call'): ModelDecision
    {
        $model = trim($requested);
        if ($model === '' || $model === ModelAliases::INHERIT) {
            if ($agent->inheritsModel || trim($agent->model) === '' || $agent->model === ModelAliases::INHERIT) {
                return ModelDecision::session();
            }
            $model = trim($agent->model);
            $origin = sprintf('agent "%s"', $agent->name);
        }

        return self::resolveAsk($engine, $model, $origin, $aliases ?? ModelAliases::current());
    }

    /**
     * The ladder for a named ask with no agent behind it (a slash command's
     * `model:`), and the body {@see self::decide()} runs once it has a name:
     * session equality, then `modelAliases`, then the tier-name walk, then
     * what the server says it serves.
     */
    public static function resolveAsk(EngineBackend $engine, string $asked, string $origin, ModelAliases $aliases): ModelDecision
    {
        $model = trim($asked);
        $session = $engine->model();
        if ($model === '' || $model === $session) {
            return ModelDecision::session($model, $origin);
        }

        $provider = $engine->provider()->name();
        if (preg_match('/[\s[:cntrl:]]/', $model) === 1) {
            return ModelDecision::fallback($model, $origin, null, 'host.turn.command_model_fallback.not_an_id', $provider);
        }

        $target = $aliases->resolve($model);
        if ($target === ModelAliases::INHERIT) {
            return ModelDecision::session($model, $origin, ModelAliases::INHERIT);
        }
        if ($target !== null) {
            if ($target === $session) {
                return ModelDecision::session($model, $origin, $target);
            }
            if (self::serves($engine, $target)) {
                return ModelDecision::pinned($target, $model, $origin, $target);
            }

            return ModelDecision::fallback($model, $origin, $target, 'host.turn.command_model_fallback.alias_target_not_served', $provider);
        }

        if (\in_array(strtolower($model), self::ALIASES, true)) {
            if (str_contains(strtolower($session), strtolower($model))) {
                return ModelDecision::session($model, $origin);
            }

            return ModelDecision::fallback($model, $origin, null, 'host.turn.command_model_fallback.alias_unanswered', $provider);
        }

        if (self::serves($engine, $model)) {
            return ModelDecision::pinned($model, $model, $origin);
        }

        return ModelDecision::fallback(
            $model,
            $origin,
            null,
            $engine->servedModel() === null ? 'host.turn.command_model_fallback.single_model' : 'host.turn.command_model_fallback.not_served',
            $provider,
        );
    }

    /**
     * Whether the engine can be pinned to this id, judged from what the
     * provider already knows — never a request per decision. A server that
     * reports what it serves answers exactly; a single-model server serves
     * nothing else; any other provider gets the benefit of the doubt (an
     * unknown id then errors at the provider, as an explicit pin always has).
     */
    private static function serves(EngineBackend $engine, string $model): bool
    {
        $served = $engine->servedModel();
        if ($served !== null) {
            return $served === $model;
        }

        return !$engine->servesOneModel();
    }
}

<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook;

/**
 * The tool lists a delegating run is held to, carried to the daemon that runs
 * the delegated work in the background.
 *
 * An agent without a `tools` list of its own inherits its parent's lists
 * ({@see Agent::heldTo()}). In the foreground the parent's engine is at hand;
 * a daemon builds its own from the launch settings, which know nothing of the
 * agent that delegated, so the lists travel with the spawn like the permission
 * mode does.
 */
final class DelegatedGrant
{
    private function __construct()
    {
    }

    /** $engine's lists as one string for the spawn, or '' when it is held to none. */
    public static function pack(EngineBackend $engine): string
    {
        $agent = $engine->agentGrant()?->agent();
        if ($agent === null || !$agent->restrictsTools()) {
            return '';
        }

        return json_encode([
            'agent' => $agent->name,
            'tools' => array_values($agent->tools),
            'disallowedTools' => array_values($agent->disallowedTools),
            'mcpServers' => array_values($agent->mcpServers),
            'bashPatternsOnly' => $agent->bashPatternsOnly,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * $backend held to the lists in $packed: its tools narrowed by name, and
     * every call judged by the whole declaration.
     *
     * @throws \RuntimeException when $packed cannot be read: the run is then
     *         refused, never started without the lists it was sent with
     */
    public static function hold(EngineBackend $backend, AgentManager $manager, string $packed): EngineBackend
    {
        if ($packed === '') {
            return $backend;
        }
        $lists = json_decode($packed, true);
        if (!\is_array($lists) || !\is_string($lists['agent'] ?? null)) {
            throw new \RuntimeException('the tool lists of the agent that delegated this run cannot be read');
        }
        foreach (['tools', 'disallowedTools', 'mcpServers'] as $key) {
            if (!\is_array($lists[$key] ?? null)) {
                throw new \RuntimeException(sprintf('the "%s" list of the agent that delegated this run cannot be read', $key));
            }
        }

        $agent = new Agent(
            name: $lists['agent'],
            description: '',
            prompt: '',
            model: $backend->model(),
            provider: $backend->providerName(),
            tools: $lists['tools'],
            skillNames: [],
            hooks: [],
            isActive: true,
            disallowedTools: $lists['disallowedTools'],
            mcpServers: $lists['mcpServers'],
            bashPatternsOnly: ($lists['bashPatternsOnly'] ?? true) !== false,
        );
        $tools = $manager->toolsForPrimary($agent, $backend->tools());

        return ($tools === null ? $backend : $backend->withTools($tools))
            ->withPrimaryGrant(new SubAgentGrantHook($manager, new SubAgent('delegator', $agent, '')));
    }
}
